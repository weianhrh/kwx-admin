<?php
require_once '../Database.php';
require_once __DIR__ . '/../lib/venue_scope.php';
require_once __DIR__ . '/../lib/mcn_commission_display.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function respond($code, $msg, $data = []) {
    echo json_encode([
        'code' => $code,
        'msg' => $msg,
        'data' => $data,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$database = new Database();

try {
    $session_token = $_COOKIE['session_token'] ?? null;
    if (!is_string($session_token) || $session_token === '') {
        respond(1001, '用户未登录或会话已过期');
    }

    $user = $database->getUserBySessionToken($session_token);
    if (!$user || empty($user['role_id'])) {
        respond(1001, '用户未登录或无权访问');
    }

    // 与提现报价采用同一个场地授权解析，防止机构切换子场地时仍读取主场地，
    // 普通加盟商也不能通过修改 GET 参数访问未授权的场地。
    $requested_venue_id = venue_scope_requested_id($_GET);
    $venue_id = venue_scope_resolve_single_id($database, $user, $requested_venue_id);
    if ($venue_id <= 0) {
        if ($requested_venue_id > 0) {
            respond(1003, '未绑定或无权访问该场地');
        }
        respond(1002, '当前账号未绑定场地，无法查看流水');
    }

    $page = max(1, (int)($_GET['page'] ?? 1));
    $page_size = (int)($_GET['page_size'] ?? 20);
    $page_size = min(100, max(10, $page_size));
    $offset = ($page - 1) * $page_size;

    $change_type = $_GET['change_type'] ?? '';
    // 专用金币净收益明细：以免重复扣费台账的有符号变动为准。
    // 保持原 gift_net_income 模式和普通资金流水接口兼容，不把提现中金币部分再次记为完整资金支出。
    if ($change_type === 'gift_net_ledger') {
        require_once __DIR__ . '/../lib/kwx_gift_net_settlement.php';
        $expiryColumn = kwxGiftNetRows($database,
            "SELECT COLUMN_NAME FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=? LIMIT 1",
            ['admin_users','session_expires']);
        if (!in_array((int)$user['role_id'], [1,2,3], true)
            || !is_string($session_token) || ($expiryColumn && !$database->isValidToken($session_token))) {
            respond(1001, '用户未登录或无权查看该场地金币收益');
        }
        $page = min(1000000, $page);
        $offset = ($page - 1) * $page_size;
        // 兼容旧版台账可能没有时间字段：取对应业务资金流水的实际写入时间。
        $hasLedgerTime = venue_scope_has_column($database, 'kwx_8899_fee_exempt_ledger', 'created_at');
        $changeDateSql = $hasLedgerTime ? 'e.created_at' : "
            CASE e.source_type
              WHEN 'gift_net_income' THEN
                (SELECT MAX(f.change_date) FROM fund_changes f
                 WHERE f.venue_id=e.venue_id AND f.source_type='GiftNetIncome' AND f.source_id=e.source_id)
              WHEN 'gift_net_withdrawal' THEN w.application_time
              WHEN 'gift_net_reversal' THEN
                (SELECT MAX(f.change_date) FROM fund_changes f
                 WHERE f.venue_id=e.venue_id AND f.change_type='revenue'
                   AND f.change_reason IN ('提现申请取消退款','提现申请驳回退款')
                   AND f.remarks LIKE CONCAT('提现申请ID=',e.source_id,'，%'))
            END";
        $conn = $database->getConnection();
        if (!$conn->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ') || !$conn->begin_transaction()) {
            throw new RuntimeException('读取金币明细一致性快照失败');
        }
        try {
            $giftFilterSql = "e.venue_id=? AND e.source_type IN ('gift_net_income','gift_net_withdrawal','gift_net_reversal')";
            $summary = kwxGiftNetRows($database, "
                SELECT COUNT(*) AS total,
                    COALESCE(SUM(CASE WHEN e.source_type='gift_net_income' THEN e.amount ELSE 0 END),0) AS gift_net_income_total,
                    COALESCE(SUM(CASE WHEN e.source_type='gift_net_withdrawal' THEN -e.amount ELSE 0 END),0) AS gift_net_withdrawal_total,
                    COALESCE(SUM(CASE WHEN e.source_type='gift_net_reversal' THEN e.amount ELSE 0 END),0) AS gift_net_reversal_total,
                    COALESCE(SUM(e.amount),0) AS gift_net_remaining
                FROM kwx_8899_fee_exempt_ledger e WHERE {$giftFilterSql}", [$venue_id]);
            if (count($summary) !== 1
                || (float)($summary[0]['gift_net_remaining'] ?? -1) < 0
                || (float)($summary[0]['gift_net_income_total'] ?? -1) < 0
                || (float)($summary[0]['gift_net_withdrawal_total'] ?? -1) < 0
                || (float)($summary[0]['gift_net_reversal_total'] ?? -1) < 0) {
                throw new RuntimeException('金币收益台账汇总异常');
            }
            $rows = kwxGiftNetRows($database, "
                SELECT e.id, e.venue_id, e.source_type, e.source_id, e.amount AS change_amount,
                    {$changeDateSql} AS change_date, g.payment_amount AS consumed_gold, g.send_time
                FROM kwx_8899_fee_exempt_ledger e
                LEFT JOIN gift_orders g ON e.source_type='gift_net_income'
                    AND g.id=e.source_id AND g.reservation_id=e.venue_id
                LEFT JOIN withdrawal_requests w ON e.source_type IN ('gift_net_withdrawal','gift_net_reversal')
                    AND w.id=e.source_id AND w.venue_id=e.venue_id
                WHERE {$giftFilterSql}
                ORDER BY e.id DESC
                LIMIT {$page_size} OFFSET {$offset}", [$venue_id]);
            if (!$conn->commit()) throw new RuntimeException('读取金币明细提交失败');
        } catch (Throwable $e) {
            $conn->rollback();
            throw $e;
        }
        $total = (int)$summary[0]['total'];
        unset($summary[0]['total']);
        respond(0, 'success', [
            'venue_id' => (int)$venue_id,
            'page' => $page,
            'page_size' => $page_size,
            'total' => $total,
            'summary' => $summary[0],
            'rows' => $rows,
        ]);
    }
    $start_date = $_GET['start_date'] ?? '';
    $end_date = $_GET['end_date'] ?? '';
    $abnormal = $_GET['abnormal'] ?? '';
    $problem_source_sql = "CONVERT(UNHEX('E5AD98E59CA8E997AEE9A298E8AEA2E58D95') USING utf8mb4)";

    $where = ['f.venue_id = ?'];
    $params = [$venue_id];

    // 金币礼物净收益已计入普通账户收入，单独筛选其对应的资金流水。
    if ($change_type === 'gift_net_income') {
        $where[] = "f.change_type = 'revenue'";
        $where[] = 'f.source_type = ?';
        $params[] = 'GiftNetIncome';
    } elseif (in_array($change_type, ['revenue', 'withdrawal'], true)) {
        $where[] = 'f.change_type = ?';
        $params[] = $change_type;
    }

    if ($abnormal === '1') {
        $where[] = "f.source_type = {$problem_source_sql}";
    }

    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $start_date)) {
        $where[] = 'f.change_date >= ?';
        $params[] = $start_date . ' 00:00:00';
    }

    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $end_date)) {
        $where[] = 'f.change_date <= ?';
        $params[] = $end_date . ' 23:59:59';
    }

    $where_sql = implode(' AND ', $where);

    $count_sql = "SELECT COUNT(*) AS total FROM fund_changes f WHERE {$where_sql}";
    $count_result = $database->query($count_sql, $params);
    if ($count_result === false) {
        respond(500, '查询流水总数失败');
    }
    $total = (int)($count_result[0]['total'] ?? 0);

    $summary_sql = "
        SELECT
            COALESCE(SUM(CASE WHEN f.change_type = 'revenue' THEN f.change_amount ELSE 0 END), 0) AS revenue_total,
            COALESCE(SUM(CASE WHEN f.change_type = 'revenue' AND f.source_type = 'GiftNetIncome' THEN f.change_amount ELSE 0 END), 0) AS gift_net_income_total,
            COALESCE(SUM(CASE WHEN f.change_type = 'withdrawal' THEN f.change_amount ELSE 0 END), 0) AS withdrawal_total,
            COALESCE(SUM(CASE WHEN f.source_type = {$problem_source_sql} THEN 1 ELSE 0 END), 0) AS abnormal_total
        FROM fund_changes f
        WHERE {$where_sql}
    ";
    $summary_result = $database->query($summary_sql, $params);
    if ($summary_result === false) {
        respond(500, '查询流水汇总失败');
    }

    $rows_sql = "
        SELECT
            f.id,
            f.venue_id,
            f.change_type,
            f.change_amount,
            f.balance_after_change,
            f.change_date,
            f.change_reason,
            f.operator_id,
            f.remarks,
            f.revenue_date,
            f.source_type,
            f.source_id,
            g.payment_amount AS consumed_gold
        FROM fund_changes f
        LEFT JOIN gift_orders g
          ON f.change_type = 'revenue'
         AND f.source_type = 'GiftNetIncome'
         AND g.id = f.source_id
         AND g.reservation_id = f.venue_id
         AND g.pays_type = '金币'
        WHERE {$where_sql}
        ORDER BY f.change_date DESC, f.id DESC
        LIMIT {$page_size} OFFSET {$offset}
    ";
    $rows = $database->query($rows_sql, $params);
    if ($rows === false) {
        respond(500, '查询流水列表失败');
    }

    // 主场地金额、余额仍照原流水展示；专项归属、来源提现编号仅授权机构与平台管理员可见。
    if (!in_array((int)$user['role_id'], [1, 2], true)) {
        $account = kwxMcnCommissionAccount((string)($user['username'] ?? ''), (int)($user['id'] ?? 0));
        foreach ($rows as &$row) {
            if (($row['source_type'] ?? '') !== 'MCNCommission') continue;
            $visible = false;
            if ((int)$user['role_id'] === 3 && $account !== null && kwxMcnCommissionActive($account)
                && venue_scope_has_table($database, 'kwx_mcn_withdrawal_commissions')) {
                $ownership = $database->query(
                    'SELECT admin_user_id FROM kwx_mcn_withdrawal_commissions WHERE withdrawal_request_id = ?
                     AND admin_user_id = ? AND beneficiary_venue_id = ? LIMIT 1',
                    [(int)$row['source_id'], (int)$user['id'], (int)$venue_id]
                );
                $visible = !empty($ownership);
            }
            if (!$visible) {
                $row['change_reason'] = '收益入账';
                $row['source_type'] = null;
                $row['source_id'] = null;
                $row['remarks'] = null;
            }
        }
        unset($row);
    }

    respond(0, 'success', [
        'venue_id' => (int)$venue_id,
        'page' => $page,
        'page_size' => $page_size,
        'total' => $total,
        'summary' => [
            'revenue_total' => $summary_result[0]['revenue_total'] ?? '0.00',
            // 属于 revenue_total 的子集，不能重复相加。
            'gift_net_income_total' => $summary_result[0]['gift_net_income_total'] ?? '0.00',
            'withdrawal_total' => $summary_result[0]['withdrawal_total'] ?? '0.00',
            'abnormal_total' => (int)($summary_result[0]['abnormal_total'] ?? 0),
        ],
        'rows' => $rows,
    ]);
} catch (Throwable $e) {
    error_log('GetVenueFundChanges error: ' . $e->getMessage());
    respond(500, '服务器异常');
} finally {
    $database->close();
}
