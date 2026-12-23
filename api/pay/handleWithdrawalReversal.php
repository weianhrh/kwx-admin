<?php
require_once __DIR__.'/../lib/kwx_guard.php';
if(($_SERVER['REQUEST_METHOD']??'')==='POST') kwxGuardStep($_COOKIE['session_token']??'');

require_once '../Database.php';
require_once '../lib/venue_scope.php';
require_once '../lib/kwx_8899_policy.php';
require_once __DIR__ . '/../lib/voice_room_fee.php';
require_once __DIR__ . '/../lib/kwx_gift_net_settlement.php';

header('Content-Type: application/json; charset=utf-8');
date_default_timezone_set('Asia/Shanghai');

function json_out($code, $msg, $data = [])
{
    echo json_encode([
        'code' => $code,
        'msg' => $msg,
        'data' => $data
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

function remark_amount($remarks, array $labels)
{
    $remarks = (string)$remarks;
    foreach ($labels as $label) {
        $pattern = '/' . preg_quote($label, '/') . '\s*[:：=]\s*([0-9]+(?:\.[0-9]+)?)/u';
        if (preg_match($pattern, $remarks, $match)) {
            return round((float)$match[1], 2);
        }
    }
    return 0.00;
}

function remark_ids($remarks, array $labels)
{
    $remarks = (string)$remarks;
    foreach ($labels as $label) {
        $pattern = '/' . preg_quote($label, '/') . '\s*[:：=]\s*([0-9,，\s]*)/u';
        if (!preg_match($pattern, $remarks, $match)) {
            continue;
        }

        $raw = str_replace('，', ',', $match[1]);
        $ids = [];
        foreach (preg_split('/[,\s]+/', $raw) ?: [] as $part) {
            if ($part !== '' && ctype_digit($part) && (int)$part > 0) {
                $ids[(int)$part] = true;
            }
        }
        return array_keys($ids);
    }
    return [];
}

function restore_refund_ids_for_legacy_record(Database $database, $venueId, $applicationTime, $refundAmount)
{
    if ($refundAmount <= 0 || !$applicationTime) {
        return [];
    }

    // 旧记录未保存退款ID时，只匹配提现申请事务附近被标记为已扣减的退款记录。
    $rows = $database->query(
        "SELECT id, refund_amount
         FROM refund_records
         WHERE reservation_id = ?
           AND is_reduced = 1
           AND updated_at BETWEEN DATE_SUB(?, INTERVAL 2 MINUTE) AND DATE_ADD(?, INTERVAL 10 MINUTE)
         ORDER BY id ASC
         FOR UPDATE",
        [$venueId, $applicationTime, $applicationTime]
    );

    if (!is_array($rows) || !$rows) {
        return [];
    }

    $sum = 0.0;
    $ids = [];
    foreach ($rows as $row) {
        $sum += (float)$row['refund_amount'];
        $ids[] = (int)$row['id'];
    }

    return abs(round($sum, 2) - round($refundAmount, 2)) <= 0.01 ? $ids : [];
}

$database = new Database();

try {
    $sessionToken = $_COOKIE['session_token'] ?? '';
    if (!is_string($sessionToken) || $sessionToken === '') {
        json_out(1001, '用户未登录或会话已过期');
    }

    $expiryColumns = $database->query(
        'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=? LIMIT 1',
        ['admin_users', 'session_expires']
    );
    if (!is_array($expiryColumns)) throw new RuntimeException('读取会话到期配置失败');
    $user = (!$expiryColumns || $database->isValidToken($sessionToken))
        ? $database->getUserBySessionToken($sessionToken) : null;
    if (!$user || empty($user['role_id'])) {
        json_out(1001, '用户未登录或无权访问');
    }

    $roleId = (int)$user['role_id'];
    $action = trim((string)($_POST['action'] ?? ''));
    $requestId = (int)($_POST['id'] ?? 0);
    $reason = trim((string)($_POST['reason'] ?? ''));

    if ($requestId <= 0 || !in_array($action, ['cancel', 'reject'], true)) {
        json_out(1002, '缺少必要参数');
    }

    if ($action === 'cancel' && $roleId !== 3) {
        json_out(1003, '仅加盟商可以取消自己的提现申请');
    }

    if ($action === 'reject' && $roleId !== 1) {
        json_out(1003, '仅平台管理员可以驳回提现申请');
    }

    if ($action === 'reject' && $reason === '') {
        json_out(1004, '请输入驳回原因');
    }

    if ($reason === '') {
        $reason = '加盟商主动取消提现申请';
    }
    if (function_exists('mb_substr')) {
        $reason = mb_substr($reason, 0, 200, 'UTF-8');
    } else {
        $reason = substr($reason, 0, 200);
    }

    $connection = $database->getConnection();
    if (!$connection->begin_transaction()) throw new RuntimeException('启动提现撤销事务失败');

    $rows = $database->query(
        "SELECT id, venue_id, uid, withdrawal_amount, application_time,
                application_status, payout_status, withdrawal_type, remarks
         FROM withdrawal_requests
         WHERE id = ?
         LIMIT 1
         FOR UPDATE",
        [$requestId]
    );

    if (empty($rows)) {
        throw new RuntimeException('提现申请不存在');
    }

    $record = $rows[0];
    $venueId = (int)$record['venue_id'];
    $applicationStatus = (int)$record['application_status'];
    $payoutStatus = (int)$record['payout_status'];

    if ($action === 'cancel') {
        if (!venue_scope_can_access($database, $user, $venueId)) {
            throw new RuntimeException('无权取消该场地的提现申请');
        }
        if ($applicationStatus !== 0 || $payoutStatus !== 0) {
            throw new RuntimeException('仅待处理且未打款的申请可以取消');
        }
    } else {
        if (!in_array($applicationStatus, [0, 1], true) || $payoutStatus !== 0) {
            throw new RuntimeException('该申请已打款、已撤销或当前状态不允许驳回');
        }
    }

    $remarks = (string)($record['remarks'] ?? '');
    $withdrawalType = (($record['withdrawal_type'] ?? '') === 'gift' || strpos($remarks, '礼物提现记录') !== false)
        ? 'gift'
        : 'account';

    $returnedAmount = 0.00;
    $imageIds = [];
    $refundIds = [];
    $releasedVoiceFee = 0.00;
    $restoredGiftNet = 0.00;

    if ($withdrawalType === 'gift') {
        $returnedAmount = round((float)$record['withdrawal_amount'], 2);
        if ($returnedAmount <= 0) {
            throw new RuntimeException('礼物提现退款金额异常');
        }

        $affected = $database->query(
            "UPDATE venues
             SET gift_balance = COALESCE(gift_balance, 0) + ?
             WHERE id = ?",
            [$returnedAmount, $venueId],
            true
        );
        if ($affected === false || (int)$affected !== 1) {
            throw new RuntimeException('退回礼物余额失败');
        }
    } else {
        $returnedAmount = remark_amount($remarks, ['账户余额扣减', '总扣款']);
        if ($returnedAmount <= 0) {
            $returnedAmount = round((float)$record['withdrawal_amount'], 2);
        }
        if ($returnedAmount <= 0) {
            throw new RuntimeException('提现退款金额异常');
        }

        $fundRows = $database->query(
            "SELECT account_balance
             FROM venue_funds
             WHERE venue_id = ?
             LIMIT 1
             FOR UPDATE",
            [$venueId]
        );
        if (empty($fundRows)) {
            throw new RuntimeException('场地资金账户不存在');
        }

        // 余额扣减快照已包含语音房费。撤销只释放本次申请的收费记录，不重复加钱。
        $releasedVoiceFee = kwxVoiceRoomReleaseCharge($database, $venueId, $requestId);
        $voiceFeeInRemarks = remark_amount($remarks, ['语音房费用扣减']);
        if ((int)round($releasedVoiceFee * 100) !== (int)round($voiceFeeInRemarks * 100)) {
            throw new RuntimeException('提现语音房费用与原扣费记录不一致，已停止退款');
        }

        $affected = $database->query(
            "UPDATE venue_funds
             SET account_balance = account_balance + ?
             WHERE venue_id = ?",
            [$returnedAmount, $venueId],
            true
        );
        if ($affected === false || (int)$affected !== 1) {
            throw new RuntimeException('退回场地余额失败');
        }

        // 只恢复本申请真实扣减的两种免扣流水，不能由当前余额推算。
        // 旧申请只有 withdrawal_requests；新申请另有独立金币本金扣减来源。
        $exemptDebits = $database->query(
            "SELECT source_type, amount FROM kwx_8899_fee_exempt_ledger
             WHERE venue_id = ? AND source_type IN ('withdrawal_requests','gift_net_withdrawal')
               AND source_id = ? FOR UPDATE",
            [$venueId, $requestId]
        );
        if (!is_array($exemptDebits)) {
            throw new RuntimeException('查询原提现的免重复扣费金额失败');
        }
        $restoreOtherCents = 0;
        $restoreGiftCents = 0;
        $seenSources = [];
        foreach ($exemptDebits as $debitRow) {
            $sourceType = $debitRow['source_type'];
            $cents = (int)round((float)$debitRow['amount'] * 100);
            if ($cents >= 0 || isset($seenSources[$sourceType])) {
                throw new RuntimeException('原提现的免扣台账流水异常，已停止退款');
            }
            $seenSources[$sourceType] = true;
            if ($sourceType === 'gift_net_withdrawal') $restoreGiftCents = -$cents;
            else $restoreOtherCents = -$cents;
        }
        if ($restoreGiftCents + $restoreOtherCents > (int)round($returnedAmount * 100)) {
            throw new RuntimeException('原提现的免扣台账金额超过实际退回金额');
        }
        // V3 申请写入了两个扣减快照；发现缺失流水则拒绝退款，避免漏恢复/多恢复。
        if (strpos($remarks, '金币净收益扣减=') !== false) {
            if ($restoreGiftCents !== (int)round(remark_amount($remarks, ['金币净收益扣减']) * 100)
                || $restoreOtherCents !== (int)round(remark_amount($remarks, ['其他免扣净收益扣减']) * 100)) {
                throw new RuntimeException('原提现的免扣快照与流水不一致，已停止退款');
            }
        }
        $giftRemainingBefore = kwxGiftNetRemaining($database, $venueId);
        $exemptBefore = kwx8899ExemptBalance($database, $venueId);
        $restoredGiftNet = $restoreGiftCents / 100;
        kwx8899Ledger($database, $venueId, $restoreOtherCents / 100, 'withdrawal_reversal', $requestId);
        kwx8899Ledger($database, $venueId, $restoredGiftNet, 'gift_net_reversal', $requestId);
        if ((int)round(kwxGiftNetRemaining($database, $venueId) * 100) !== (int)round($giftRemainingBefore * 100) + $restoreGiftCents
            || (int)round(kwx8899ExemptBalance($database, $venueId) * 100) !== (int)round($exemptBefore * 100) + $restoreGiftCents + $restoreOtherCents) {
            throw new RuntimeException('退款后的金币及免扣台账复核失败');
        }

        $imageFeeAmount = remark_amount($remarks, ['图传费用扣减', '未结算图传费用', '图传费用']);
        $imageIds = remark_ids($remarks, ['图传IDs', '图传费用IDs']);
        if ($imageFeeAmount > 0 && !$imageIds) {
            throw new RuntimeException('该旧提现记录缺少图传费用明细，无法安全自动撤销，请联系技术处理');
        }

        if ($imageIds) {
            $placeholders = implode(',', array_fill(0, count($imageIds), '?'));
            $params = array_merge($imageIds, [$venueId]);
            $affected = $database->query(
                "UPDATE image_transmission_fee_daily
                 SET is_settlement = 0
                 WHERE id IN ($placeholders)
                   AND reservation_id = ?
                   AND is_settlement = 1",
                $params,
                true
            );
            if ($affected === false || (int)$affected !== count($imageIds)) {
                throw new RuntimeException('恢复图传费用结算状态失败，请刷新后重试');
            }
        }

        $refundAmount = remark_amount($remarks, ['退款扣减']);
        $refundIds = remark_ids($remarks, ['退款IDs', '退款记录IDs']);
        if ($refundAmount > 0 && !$refundIds) {
            $refundIds = restore_refund_ids_for_legacy_record(
                $database,
                $venueId,
                $record['application_time'] ?? '',
                $refundAmount
            );
            if (!$refundIds) {
                throw new RuntimeException('该旧提现记录包含退款扣减，但无法准确识别退款明细，请联系技术处理');
            }
        }

        if ($refundIds) {
            $placeholders = implode(',', array_fill(0, count($refundIds), '?'));
            $params = array_merge($refundIds, [$venueId]);
            $affected = $database->query(
                "UPDATE refund_records
                 SET is_reduced = 0
                 WHERE id IN ($placeholders)
                   AND reservation_id = ?
                   AND is_reduced = 1",
                $params,
                true
            );
            if ($affected === false || (int)$affected !== count($refundIds)) {
                throw new RuntimeException('恢复退款扣减状态失败，请刷新后重试');
            }
        }

        $balanceRows = $database->query(
            "SELECT account_balance FROM venue_funds WHERE venue_id = ? LIMIT 1",
            [$venueId]
        );
        $balanceAfter = round((float)($balanceRows[0]['account_balance'] ?? 0), 2);
        $operatorId = (int)($user['uid'] ?? 0);
        $changeReason = $action === 'cancel' ? '提现申请取消退款' : '提现申请驳回退款';
        $changeRemark = sprintf(
            '提现申请ID=%d，退回金额=%.2f，金币净收益恢复=%.2f，处理原因=%s',
            $requestId,
            $returnedAmount,
            $restoredGiftNet,
            $reason
        );

        $affected = $database->query(
            "INSERT INTO fund_changes (
                venue_id, change_type, change_amount, balance_after_change,
                change_reason, operator_id, remarks
             ) VALUES (?, 'revenue', ?, ?, ?, ?, ?)",
            [$venueId, $returnedAmount, $balanceAfter, $changeReason, $operatorId, $changeRemark],
            true
        );
        if ($affected === false || (int)$affected !== 1 || $connection->warning_count > 0) {
            throw new RuntimeException('写入退款资金流水失败');
        }
    }

    $actionLabel = $action === 'cancel' ? '加盟商取消' : '平台驳回';
    $operatorName = trim((string)($user['username'] ?? $user['uid'] ?? ''));
    $handledAt = date('Y-m-d H:i:s');
    $appendRemark = sprintf(
        "\n提现撤销处理：处理类型=%s，处理原因=%s，处理人=%s，处理时间=%s，退回金额=%.2f，金币净收益恢复=%.2f",
        $actionLabel,
        $reason,
        $operatorName,
        $handledAt,
        $returnedAmount,
        $restoredGiftNet
    );

    $allowedStatusSql = $action === 'cancel' ? 'application_status = 0' : 'application_status IN (0, 1)';
    $affected = $database->query(
        "UPDATE withdrawal_requests
         SET application_status = 3,
             auditor = ?,
             remarks = CONCAT(COALESCE(remarks, ''), ?),
             updated_at = CURRENT_TIMESTAMP
         WHERE id = ?
           AND payout_status = 0
           AND {$allowedStatusSql}",
        [$operatorName, $appendRemark, $requestId],
        true
    );

    if ($affected === false || (int)$affected !== 1 || $connection->warning_count > 0) {
        throw new RuntimeException('提现申请状态或记录保存异常，请刷新后重试');
    }

    if (!$connection->commit()) throw new RuntimeException('提交提现撤销事务失败');

    json_out(0, $action === 'cancel' ? '提现申请已取消，款项已退回' : '提现申请已驳回，款项已退回', [
        'id' => $requestId,
        'venue_id' => $venueId,
        'withdrawal_type' => $withdrawalType,
        'returned_amount' => $returnedAmount,
        'gift_net_restored' => $restoredGiftNet,
        'released_voice_room_fee' => $releasedVoiceFee,
        'restored_image_ids' => $imageIds,
        'restored_refund_ids' => $refundIds
    ]);
} catch (Throwable $e) {
    try {
        $database->rollBack();
    } catch (Throwable $ignore) {
    }

    error_log('提现取消/驳回失败: ' . $e->getMessage());
    json_out(500, $e->getMessage());
} finally {
    if (isset($database)) {
        $database->close();
    }
}
