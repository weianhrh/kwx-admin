<?php
require_once __DIR__.'/../lib/kwx_guard.php';
if(($_SERVER['REQUEST_METHOD']??'')==='POST') kwxGuardStep($_COOKIE['session_token']??'');

require_once '../Database.php';
require_once '../lib/venue_scope.php';
require_once '../lib/kwx_8899_policy.php';
require_once __DIR__ . '/../lib/voice_room_fee.php';
require_once __DIR__ . '/../lib/mcn_commission_display.php';
require_once __DIR__ . '/../lib/kwx_gift_net_settlement.php';
require_once '../RedisHelper.php';   // ★ 新增
// api/pay/ApplyWithdrawal.php
header('Content-Type: application/json; charset=utf-8');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    echo json_encode(['code'=>1003,'msg'=>'仅支持POST提交提现申请','data'=>[]], JSON_UNESCAPED_UNICODE);
    exit;
}
// 新版网页通过同源自定义请求头提交，阻止跨站表单直接提交资金申请。
$requestedWith = strtolower(trim((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')));
$fetchSite = strtolower(trim((string)($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '')));
$origin = trim((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
$originHost = $origin === '' ? '' : parse_url($origin, PHP_URL_HOST);
$originPort = $origin === '' ? null : parse_url($origin, PHP_URL_PORT);
$originAuthority = strtolower((string)$originHost . ($originPort ? ':' . $originPort : ''));
$host = strtolower(trim((string)($_SERVER['HTTP_HOST'] ?? '')));
if ($requestedWith !== 'xmlhttprequest' || in_array($fetchSite, ['cross-site','same-site'], true)
    || ($origin !== '' && ($originAuthority === '' || $originAuthority !== $host))) {
    http_response_code(403);
    echo json_encode(['code'=>1003,'msg'=>'提现请求来源异常，请刷新网页后重试','data'=>[]], JSON_UNESCAPED_UNICODE);
    exit;
}
// 日志记录函数
// 日志记录函数：按年月日生成日志文件
// 日志记录函数：按日期生成日志文件，自动创建 logs 目录
function logMessage_frozen($message) {
    $date = date('Y-m-d');

    $logDir = __DIR__ . '/logs';

    if (!is_dir($logDir)) {
        mkdir($logDir, 0755, true);
    }

    $logFile = $logDir . "/pay_log_{$date}.txt";

    $timestamp = date('Y-m-d H:i:s');
    $logEntry = "[$timestamp] " . implode("\n[$timestamp] ", (array)$message) . "\n";

    return file_put_contents($logFile, $logEntry, FILE_APPEND | LOCK_EX);
}

// 文件日志写入失败时仍返回本次提现在数据库中的真实结果。
function logAccountWithdrawalAudit(array $lines) {
    try {
        if (@logMessage_frozen($lines) === false) {
            error_log('普通提现文件日志写入失败 | ' . $lines[0]);
        }
    } catch (Throwable $ignored) {
        // 某些运行环境会把文件系统警告转成异常。
    }
}

$database = new Database();

// 会话校验
$session_token = $_COOKIE['session_token'] ?? null;
if (!is_string($session_token) || $session_token === '') {
    echo json_encode(['code' => 1001, 'msg' => '用户未登录或会话已过期', 'data' => []]);
    exit;
}
try {
    // 与正式打款接口一致：旧库若确实没有会话到期字段，仍按原 token 认证；
    // 查表失败或已过期则拒绝，不能由于数据库异常放行。
    $expiryColumns = $database->query(
        'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=? LIMIT 1',
        ['admin_users', 'session_expires']
    );
    if (!is_array($expiryColumns)) throw new RuntimeException('读取会话到期配置失败');
    $user = (!$expiryColumns || $database->isValidToken($session_token))
        ? $database->getUserBySessionToken($session_token) : null;
} catch (Throwable $e) {
    error_log('提现会话校验失败: ' . $e->getMessage());
    $user = null;
}
if (!$user || !in_array((int)($user['role_id'] ?? 0), [1,2,3], true)) {
    echo json_encode(['code' => 1001, 'msg' => '用户未登录或无权访问', 'data' => []]);
    exit;
}

$venue_id = venue_scope_resolve_single_id($database, $user, venue_scope_requested_id(array_merge($_GET, $_POST)));
if ($venue_id <= 0) {
    echo json_encode(['code' => 1003, 'msg' => '未绑定或无权访问该场地', 'data' => []], JSON_UNESCAPED_UNICODE);
    exit;
}
$uid      = (int)$user['uid'];
// IR50902: stop before creating an order or reserving funds.
if (in_array((int)$uid, [50902, 50296, 50462], true)) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $notice = "\u{8d26}\u{53f7}\u{98ce}\u{63a7}\u{4e2d}\u{ff0c}\u{6682}\u{505c}\u{6d88}\u{8d39}\u{548c}\u{63d0}\u{73b0}";
    echo json_encode(['code'=>403,'success'=>false,'msg'=>$notice,'message'=>$notice,'data'=>[]],JSON_UNESCAPED_UNICODE);
    exit;
}

$withdraw_type = $_POST['withdraw_type'] ?? $_GET['withdraw_type'] ?? 'account';
$withdraw_type = ($withdraw_type === 'gift') ? 'gift' : 'account';
if ($withdraw_type === 'gift') {
    echo json_encode(['code'=>1008,'msg'=>'金币礼物收益已并入普通资金账户，请在普通提现中办理','data'=>[]], JSON_UNESCAPED_UNICODE);
    exit;
}


$amount = round((float)($_POST['amount'] ?? 0), 2);
if ($amount <= 0) {
    echo json_encode(['code' => 1007, 'msg' => '提现金额必须大于0', 'data' => []], JSON_UNESCAPED_UNICODE);
    exit;
}

// 按场地读取提现配置；未配置时：平台扣除20%，手续费0%。
// withdraw_ratio 字段沿用旧名，实际含义是平台技术服务费扣除比例。
$venue_level = '动态配置';
$withdraw_ratio = 0.20;
$withdrawal_fee_rate = 0.00;
$technical_service_rate = 0.20;

// 兼容先从加盟商提现页进入、尚未打开管理配置页的情况。
$database->query("CREATE TABLE IF NOT EXISTS venue_withdrawal_configs (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    venue_id INT NOT NULL,
    withdraw_ratio DECIMAL(5,2) NOT NULL DEFAULT 20.00,
    withdrawal_fee_rate DECIMAL(5,2) NOT NULL DEFAULT 0.00,
    updated_by INT DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id), UNIQUE KEY uk_venue_id (venue_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4", [], true);

$configResult = $database->query(
    "SELECT withdraw_ratio, withdrawal_fee_rate FROM venue_withdrawal_configs WHERE venue_id = ? LIMIT 1",
    [$venue_id]
);
if (!empty($configResult)) {
    $withdraw_ratio = max(0, min(1, (float)$configResult[0]['withdraw_ratio'] / 100));
    $withdrawal_fee_rate = max(0, min(1, (float)$configResult[0]['withdrawal_fee_rate'] / 100));
    $technical_service_rate = $withdraw_ratio;
}

// 资金账号
$fundsSql = "SELECT withdrawal_account, account_type, account_balance, account_name FROM venue_funds WHERE venue_id = ?";
$fundsResult = $database->query($fundsSql, [$venue_id]);
// 只允许使用本场地已绑定的账号，资金行存在但卡号为空时不能提交提现。
if (empty($fundsResult) || trim((string)($fundsResult[0]['withdrawal_account'] ?? '')) === '') {
    echo json_encode(['code' => 1002, 'msg' => '请先绑定本场地提现账号', 'data' => [], 'venue_id' => $venue_id], JSON_UNESCAPED_UNICODE); exit;
}
$account_pay     = $fundsResult[0]['account_type'];
$account_name    = $fundsResult[0]['account_name'];

// 提现提交前再次同步已完成的新礼物订单（每笔独立事务/idempotent）。
// 同步成功后进入原有提现事务并以资金行锁下的余额为准，避免读旧余额。
// 若有订单入账失败则不继续提交；已提交的合法净收益入账保持有效。
try {
    $giftSync = kwxGiftSyncVenue($database, (int)$venue_id);
    if (($giftSync['status'] ?? '') !== 'complete') {
        echo json_encode(['code'=>1013,'msg'=>'仍有金币礼物收益待核对，请刷新余额后重新确认提现','data'=>[]], JSON_UNESCAPED_UNICODE);
        exit;
    }
} catch (Throwable $e) {
    error_log('提现前金币礼物同步失败: ' . $e->getMessage());
    echo json_encode(['code'=>500,'msg'=>'金币礼物收益暂未核对完成，请刷新页面后重试','data'=>[]], JSON_UNESCAPED_UNICODE);
    exit;
}

// ★ 读取 Redis 冻结总额
$redis = new RedisHelper();
$redis->connect();
$redis->selectDb(1);
$frozen_amount = 0.0;
if (method_exists($redis, 'scan')) {
    $keys = $redis->scan("venue:{$venue_id}:frozen:*", 200);
} else {
    $keys = $redis->getAllKeys("venue:{$venue_id}:frozen:*");
}
foreach ($keys as $k) {
    $v = $redis->get($k);
    if ($v !== false && $v !== null) $frozen_amount += (float)$v;
}
$redis->close();

// 所有余额与费用以本次事务的数据为准，先锁本场地资金行以串行处理申请与撤销。
try {
    // Database 原包装方法不返回 begin/commit 成功标志；资金操作直接检查连接。
    $connection = $database->getConnection();
    if (!$connection->begin_transaction()) throw new RuntimeException('启动提现事务失败');

    $fundsRows = $database->query(
        'SELECT withdrawal_account, account_type, account_name, account_balance
         FROM venue_funds WHERE venue_id = ? FOR UPDATE',
        [$venue_id]
    );
    if (empty($fundsRows) || trim((string)$fundsRows[0]['withdrawal_account']) === '') {
        throw new RuntimeException('本场地提现账号不存在或尚未绑定');
    }
    $account_balance = (float)$fundsRows[0]['account_balance'];
    $account_name = $fundsRows[0]['account_name'];
    $account_pay = $fundsRows[0]['account_type'];

    // 分成由场地绑定机构决定，而非由申请者身份决定，防止其他场地账号绕过。
    // 已结算金币净收益在分摊时免重复扣费，不参与普通资金分成。
    try {
        $commissionPolicy = kwxMcnCommissionPolicyForVenue($database, (int)$venue_id);
    } catch (Throwable $e) {
        error_log('读取场地提现分成配置失败: ' . $e->getMessage());
        throw new RuntimeException('场地提现配置暂不可用，请联系平台');
    }

    $refundRecords = $database->query(
        'SELECT id, refund_amount FROM refund_records
         WHERE reservation_id = ? AND is_reduced != 1 FOR UPDATE',
        [$venue_id]
    );
    $lockRows = $database->query(
        'SELECT lock_amount FROM order_lock_records
         WHERE venue_id = ? AND status = 1 FOR UPDATE',
        [$venue_id]
    );
    $imageFeeRows = $database->query(
        'SELECT id, image_transmission_fee FROM image_transmission_fee_daily
         WHERE reservation_id = ? AND is_settlement = 0 FOR UPDATE',
        [$venue_id]
    );
    if ($refundRecords === false || $lockRows === false || $imageFeeRows === false) {
        throw new RuntimeException('查询场地退款、锁定金额或图传费用失败');
    }

    $refundIds = array_map('intval', array_column($refundRecords, 'id'));
    $totalRefundToDeduct = round(array_sum(array_column($refundRecords, 'refund_amount')), 2);
    $totalLockAmount = round(array_sum(array_column($lockRows, 'lock_amount')), 2);
    $actualImageFeeToDeduct = round(array_sum(array_column($imageFeeRows, 'image_transmission_fee')), 2);
    $unsettled_image_ids = $actualImageFeeToDeduct > 0
        ? array_map('intval', array_column($imageFeeRows, 'id'))
        : [];

    $voiceQuote = kwxVoiceRoomFees($database, [$venue_id])[$venue_id];
    $voiceFee = $voiceQuote['unsettled_fee'];
    // 图传、语音、退款在本次申请时一次扣清；冻结和待复核金额只限制可提额度。
    $otherDebit = round($totalRefundToDeduct + $actualImageFeeToDeduct + $voiceFee, 2);
    $held = round($frozen_amount + $totalLockAmount + $otherDebit, 2);
    $availableBalance = max(0.00, round($account_balance - $held, 2));
    $feeExemptBalance = kwx8899ExemptBalance($database, $venue_id);
    $giftNetRemaining = kwxGiftNetRemaining($database, (int)$venue_id);

    // 沿用旧日志的“基础可提现余额”口径，尚未扣图传费和语音房费。
    $baseForLog = max(0.00, round($account_balance - $frozen_amount - $totalRefundToDeduct - $totalLockAmount, 2));
    $balanceLog = sprintf(
        '账户余额: %.2f, 冻结金额: %.2f, 未减去的退款金额: %.2f, 锁定金额: %.2f, 基础可提现余额: %.2f',
        $account_balance, $frozen_amount, $totalRefundToDeduct, $totalLockAmount, $baseForLog
    );
    $limitLog = sprintf(
        '基础可提现: %.2f, 图传费用: %.2f, 语音房费用: %.2f, 最终可提现（参与结算上限）: %.2f, 申请金额: %.2f',
        $baseForLog, $actualImageFeeToDeduct, $voiceFee, $availableBalance, $amount
    );

    if ((int)round($amount * 100) > (int)round($availableBalance * 100)) {
        $maximumQuote = kwxGiftAllocation(
            $account_balance, $feeExemptBalance, $giftNetRemaining, $held, $availableBalance, 0,
            $technical_service_rate, $withdrawal_fee_rate
        );
        $maximumQuote = kwxMcnCommissionQuote($maximumQuote, $availableBalance,
            $technical_service_rate, $withdrawal_fee_rate, $commissionPolicy);
        $database->rollBack();
        logAccountWithdrawalAudit([
            "场地ID: {$venue_id}, UID: {$uid}, {$balanceLog}",
            "提现金额超过最终可提现额度 | 场地ID: {$venue_id}, UID: {$uid}, {$limitLog}"
        ]);
        echo json_encode([
            'code' => 1008,
            'msg' => '本场地可提现金额已变化，请刷新后重试',
            'data' => [
                'account_balance' => $account_balance,
                'frozen_amount' => round($frozen_amount, 2),
                'total_refund' => $totalRefundToDeduct,
                'lock_amount' => $totalLockAmount,
                'image_fee' => $actualImageFeeToDeduct,
                'voice_room_fee' => $voiceFee,
                'settlement_balance' => $availableBalance,
                'available_balance' => $maximumQuote['actual_amount']
            ]
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $settlementAmount = $amount;
    $displayWithdrawalAmount = round($amount + $actualImageFeeToDeduct + $voiceFee, 2);
    $totalDebit = round($amount + $otherDebit, 2);
    $finalQuote = kwxGiftAllocation(
        $account_balance, $feeExemptBalance, $giftNetRemaining, $held, $amount, $otherDebit,
        $technical_service_rate, $withdrawal_fee_rate
    );
    $finalQuote = kwxMcnCommissionQuote($finalQuote, $settlementAmount,
        $technical_service_rate, $withdrawal_fee_rate, $commissionPolicy);
    // 以统一报价的实际命中结果为准，非80%原配置不分账。
    $commissionActive = !empty($finalQuote['commission_applied']);
    // 在申请阶段提前核验主场地资金账户，避免子场地线下打款后才发现机构收益无法转入。
    // 真实打款登记时仍会在事务内锁行并再次核对。
    if ($commissionActive && $finalQuote['commission_amount'] > 0) {
        $beneficiaryFunds = $database->query(
            'SELECT id, account_balance, withdrawal_account FROM venue_funds WHERE venue_id = ?',
            [(int)$commissionPolicy['beneficiary_venue_id']]
        );
        if (!is_array($beneficiaryFunds) || count($beneficiaryFunds) !== 1
            || $beneficiaryFunds[0]['account_balance'] === null
            || trim((string)$beneficiaryFunds[0]['withdrawal_account']) === '') {
            throw new RuntimeException('机构主场地资金账户未绑定或异常，请联系平台核对后再申请提现');
        }
        $beneficiaryBalance = (float)$beneficiaryFunds[0]['account_balance'];
        $beneficiaryExempt = kwx8899ExemptBalance($database, (int)$commissionPolicy['beneficiary_venue_id']);
        if ($beneficiaryExempt < 0 || $beneficiaryExempt > $beneficiaryBalance
            || $beneficiaryBalance + $finalQuote['commission_amount'] > 99999999.99) {
            throw new RuntimeException('机构主场地资金待核对，请联系平台');
        }
    }
    $technical_service_fee = $finalQuote['technical_fee'];
    $withdrawal_fee = $finalQuote['withdrawal_fee'];
    $actual_amount = $finalQuote['actual_amount'];
    // 普通净收益台账和金币净收益台账各自出账；撤销时按本申请分别恢复。
    $otherExemptSpent = $finalQuote['other_exempt_spent'];
    $giftNetSpent = $finalQuote['gift_spent'];
    $giftNetSettled = $finalQuote['gift_settlement'];
    $giftNetAfter = round($giftNetRemaining - $giftNetSpent, 2);
    if ($giftNetAfter < 0) throw new RuntimeException('金币礼物收益余额异常');

    // 所有普通资金账户提现均核验页面已确认的到账金额（包括纯免扣和机构混合资金）。
    // 新费率或免扣余额变化时整笔回滚，拒绝静默少付或多付；兼容未传该字段的旧调用方。
    $expectedAmount = $_POST['expected_actual_amount'] ?? null;
    if ($expectedAmount !== null) {
        if (!is_scalar($expectedAmount) || !preg_match('/^\d+(?:\.\d{1,2})?$/D', (string)$expectedAmount)
            || (int)round((float)$expectedAmount * 100) !== (int)round($actual_amount * 100)) {
            $database->rollBack();
            echo json_encode(['code' => 1013, 'msg' => '到账金额已变化，请刷新后重新确认。'], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }

    $withdrawal_remark = sprintf(
        '提现配置快照：配置来源=%s，提现比例=%s%%，技术服务费率=%s%%，提现手续费率=%s%%，提现金额=%.2f，图传费用扣减=%.2f，语音房费用扣减=%.2f，参与提现结算金额=%.2f，退款扣减=%.2f，账户余额扣减=%.2f，技术服务费=%.2f，提现手续费=%.2f，实际到账=%.2f，图传IDs=%s，退款IDs=%s，金币净收益结算=%.2f，金币净收益扣减=%.2f，其他免扣净收益扣减=%.2f',
        $venue_level, $withdraw_ratio * 100, $technical_service_rate * 100, $withdrawal_fee_rate * 100,
        $displayWithdrawalAmount, $actualImageFeeToDeduct, $voiceFee, $settlementAmount,
        $totalRefundToDeduct, $totalDebit, $technical_service_fee, $withdrawal_fee, $actual_amount,
        implode(',', $unsettled_image_ids), implode(',', $refundIds), $giftNetSettled, $giftNetSpent, $otherExemptSpent
    );
    $ok = $database->query(
        "INSERT INTO withdrawal_requests (
            account_name, account_type, withdrawal_amount, technical_service_fee,
            withdrawal_fee, actual_amount, application_time, payout_time, application_status,
            venue_id, uid, payout_person, auditor, payout_status, withdrawal_type, remarks
         ) VALUES (?, ?, ?, ?, ?, ?, NOW(), NULL, 0, ?, ?, NULL, NULL, 0, 'account', ?)",
        [
            $account_name, $account_pay, $amount, $technical_service_fee, $withdrawal_fee,
            $actual_amount, $venue_id, $uid, $withdrawal_remark
        ],
        true
    );
    if ($ok !== 1 || $connection->warning_count > 0) {
        throw new RuntimeException('提现申请及扣款快照保存失败');
    }
    $idRows = $database->query('SELECT LAST_INSERT_ID() AS id');
    $withdrawalRequestId = (int)($idRows[0]['id'] ?? 0);
    if ($withdrawalRequestId <= 0) {
        throw new RuntimeException('未取得提现申请ID，已停止出账');
    }
    // 机构10%和提现申请一并入账；任何写入失败都必须回滚整笔，禁止重复转移或漏记。
    // 不写入对加盟商公开的 remarks；管理员及获授权机构按独立台账读取原金额快照。
    if ($commissionActive) {
        try {
            kwxMcnCommissionWrite($database, $commissionPolicy, $withdrawalRequestId, $finalQuote);
        } catch (Throwable $e) {
            error_log('场地提现分成写入失败: ' . $e->getMessage());
            throw new RuntimeException('场地提现结算失败，请稍后重试');
        }
    }
    kwxVoiceRoomRecordCharge($database, $venue_id, $withdrawalRequestId, $voiceQuote);

    $updateBalanceQuery = "UPDATE venue_funds 
                           SET account_balance = account_balance - ?
                           WHERE venue_id = ?
                             AND account_balance >= ?";

    $ok = $database->query($updateBalanceQuery, [
        $totalDebit,
        $venue_id,
        $totalDebit
    ], true);

    if ($ok !== 1) {
        $database->rollBack();
        logMessage_frozen(
            "更新账户余额失败 | 场地ID: {$venue_id}, UID: {$uid}, 评级: {$venue_level}级, " .
            "提现比例: " . ($withdraw_ratio * 100) . "%, 技术服务费率: " . ($technical_service_rate * 100) . "%, " .
            "申请金额: {$amount}, 技术服务费: {$technical_service_fee}, 提现手续费: {$withdrawal_fee}, 实际到账: {$actual_amount}, " .
            "原账户余额: {$account_balance}, 退款扣减: {$totalRefundToDeduct}"
        );

        echo json_encode(['code' => 500, 'msg' => '更新账户余额失败', 'data' => []]);
        exit;
    }

    // 图传费用记录标记为已结算
    if ($actualImageFeeToDeduct > 0 && !empty($unsettled_image_ids)) {
        $placeholders = implode(',', array_fill(0, count($unsettled_image_ids), '?'));

        $updateImageFeeSql = "
            UPDATE image_transmission_fee_daily
            SET is_settlement = 1
            WHERE id IN ($placeholders)
              AND reservation_id = ?
              AND is_settlement = 0
        ";

        $updateParams = array_merge($unsettled_image_ids, [$venue_id]);
        $ok = $database->query($updateImageFeeSql, $updateParams, true);

        if ($ok === false || (int)$ok !== count($unsettled_image_ids)) {
            $database->rollBack();
            logMessage_frozen(
                "图传费用记录更新失败 | 场地ID: {$venue_id}, UID: {$uid}, 扣减金额: {$actualImageFeeToDeduct}, IDs: " . implode(',', $unsettled_image_ids)
            );

            echo json_encode([
                'code' => 1011,
                'msg' => '图传费用记录更新失败',
                'data' => []
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

    }
    // 最新余额
    $newBalanceResult = $database->query("SELECT account_balance FROM venue_funds WHERE venue_id = ?", [$venue_id]);
    if (empty($newBalanceResult)) {
        throw new RuntimeException('读取扣费后的账户余额失败');
    }
    $newBalance = (float)$newBalanceResult[0]['account_balance'];

    // 资金变动台账：记录本次账户实际扣减总额，确保与 venue_funds.account_balance 一致
    $insertChangeQuery = "INSERT INTO fund_changes (
        venue_id, change_type, change_amount, balance_after_change, change_reason, operator_id, remarks
    ) VALUES (?, 'withdrawal', ?, ?, '提现申请出账', ?, ?)";
    $operator_id = $uid;
    $changeRemarks = sprintf(
        '提现申请ID=%d，提现金额=%.2f，图传费用=%.2f，语音房费用=%.2f，退款扣减=%.2f，账户实际扣减=%.2f，金币净收益扣减=%.2f，金币净收益剩余=%.2f',
        $withdrawalRequestId,
        $displayWithdrawalAmount,
        $actualImageFeeToDeduct,
        $voiceFee,
        $totalRefundToDeduct,
        $totalDebit,
        $giftNetSpent,
        $giftNetAfter
    );
    $ok = $database->query(
        $insertChangeQuery,
        [$venue_id, $totalDebit, $newBalance, $operator_id, $changeRemarks],
        true
    );
    if ($ok !== 1 || $connection->warning_count > 0) {
        $database->rollBack();
        logMessage_frozen(
            "插入余额变动记录失败 | 场地ID: {$venue_id}, UID: {$uid}, 评级: {$venue_level}级, " .
            "提现比例: " . ($withdraw_ratio * 100) . "%, 技术服务费率: " . ($technical_service_rate * 100) . "%, " .
            "申请金额: {$amount}, 技术服务费: {$technical_service_fee}, 提现手续费: {$withdrawal_fee}, 实际到账: {$actual_amount}, " .
            "扣款后余额: {$newBalance}"
        );

        echo json_encode(['code' => 500, 'msg' => '插入余额变动记录失败', 'data' => []]);
        exit;
    }

    kwx8899Ledger($database, $venue_id, -$otherExemptSpent, 'withdrawal_requests', $withdrawalRequestId);
    kwx8899Ledger($database, $venue_id, -$giftNetSpent, 'gift_net_withdrawal', $withdrawalRequestId);
    // 余额/台账回读核对，失败一并回滚本次提现。
    if ((int)round(kwxGiftNetRemaining($database, (int)$venue_id) * 100) !== (int)round($giftNetAfter * 100)
        || (int)round($newBalance * 100) !== (int)round(($account_balance - $totalDebit) * 100)
        || (int)round(kwx8899ExemptBalance($database, $venue_id) * 100) !== (int)round(($feeExemptBalance - $otherExemptSpent - $giftNetSpent) * 100)) {
        throw new RuntimeException('提现后金币及免扣台账复核失败');
    }

    // 更新退款记录为已减去
    foreach ($refundRecords as $record) {
        $updateRefundSql = "
            UPDATE refund_records 
            SET is_reduced = 1 
            WHERE id = ? 
              AND is_reduced != 1
        ";

        $ok = $database->query($updateRefundSql, [$record['id']], true);

        if ($ok !== 1) {
            $database->rollBack();

            logMessage_frozen("退款记录更新失败，已回滚 | 场地ID: {$venue_id}, 退款记录ID: {$record['id']}");

            echo json_encode([
                'code' => 1012,
                'msg'  => '退款记录更新失败，请稍后重试',
                'data' => []
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

    }

    $identity = "场地ID: {$venue_id}, UID: {$uid}, 提现申请ID: {$withdrawalRequestId}";
    $feesLog = sprintf(
        '申请金额: %.2f, 技术服务费: %.2f, 提现手续费: %.2f, 实际到账: %.2f',
        $amount, $technical_service_fee, $withdrawal_fee, $actual_amount
    );
    $auditLines = [
        "{$identity}, {$balanceLog}",
        sprintf('提现配置快照 | %s, 配置来源: %s, 提现比例: %s%%, 技术服务费率: %s%%, 提现手续费率: %s%%, %s',
            $identity, $venue_level, $withdraw_ratio * 100, $technical_service_rate * 100, $withdrawal_fee_rate * 100, $feesLog),
        sprintf('提现申请记录插入成功 | %s, %s, 语音房费用扣减: %.2f, 账户实际扣减: %.2f, 扣后余额: %.2f',
            $identity, $feesLog, $voiceFee, $totalDebit, $newBalance),
        "最终可提现校验 | {$identity}, {$limitLog}",
        sprintf('金币收益分摊 | %s, 参与提现: %.2f, 账户扣减: %.2f, 扣后剩余: %.2f', $identity, $giftNetSettled, $giftNetSpent, $giftNetAfter)
    ];
    if ($unsettled_image_ids) {
        $auditLines[] = "图传费用扣减完成 | {$identity}, 扣减金额: {$actualImageFeeToDeduct}, IDs: " . implode(',', $unsettled_image_ids);
    }
    foreach ($refundIds as $refundId) {
        $auditLines[] = "已更新退款记录ID: {$refundId} 为已减去状态。 | {$identity}";
    }
    if (!$connection->commit()) throw new RuntimeException('提交提现事务失败');
    logAccountWithdrawalAudit($auditLines);
    $commissionResponse = $commissionActive && kwxMcnCommissionCanSee($user, $commissionPolicy)
        ? ['institution_commission_amount' => $finalQuote['commission_amount']] : [];
    echo json_encode([
        'code' => 0,
        'msg'  => '提现申请成功',
        'data' => [
            'venue_id'           => $venue_id,
            'account_name'       => $account_name,
            'account_type'       => $account_pay,
            'withdrawal_amount'  => $amount,
            'voice_room_fee'      => $voiceFee,
            'technical_service_fee' => $technical_service_fee,
            'withdrawal_fee'     => $withdrawal_fee,
            'actual_amount'      => $actual_amount,
            'new_balance'        => $newBalance,
            'gift_net_remaining' => $giftNetAfter,
            'gift_net_spent'     => $giftNetSpent,
            'gift_net_settlement'=> $giftNetSettled,
            'venue_level'        => $venue_level,
            'withdraw_ratio'     => $withdraw_ratio,
            'withdraw_ratio_text'=> ($withdraw_ratio * 100) . '%',
            'technical_service_rate' => $technical_service_rate
        ] + $commissionResponse
    ], JSON_UNESCAPED_UNICODE);

} catch (Throwable $e) {
    try {
        $database->rollBack();
    } catch (Exception $ignore) {
    }

    logMessage_frozen(
        "普通提现失败 | 场地ID: {$venue_id}, UID: {$uid}, 错误: " . $e->getMessage()
    );

    echo json_encode([
        'code' => 500,
        'msg'  => '提现申请失败：' . $e->getMessage(),
        'data' => []
    ], JSON_UNESCAPED_UNICODE);
}

$database->close();
?>
