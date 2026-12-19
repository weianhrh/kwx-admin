<?php
// JSON API. Legacy and Android gold refunds have separate identity and accounting records.
ini_set('display_errors', '0');
ini_set('log_errors', '1');
require_once __DIR__ . '/../Database.php';
require_once __DIR__ . '/../lib/OriginalPaymentRefundPolicy.php';
require_once __DIR__ . '/../lib/kwx_recharge_query_gold.php';
require_once __DIR__ . '/../lib/AndroidGoldRefundService.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private, max-age=0');
header('Pragma: no-cache');

function kwx_inquiry_error(int $code, string $message): void
{
    echo json_encode(['code'=>$code, 'msg'=>$message, 'data'=>[]], JSON_UNESCAPED_UNICODE);
    exit;
}

function kwx_inquiry_param(string $name, string $default = ''): string
{
    $value = $_GET[$name] ?? $default;
    if (!is_string($value)) kwx_inquiry_error(1002, '查询参数格式错误');
    return trim($value);
}

function kwx_inquiry_rows(Database $db, string $sql, array $params = []): array
{
    $rows = $db->query($sql, $params);
    if (!is_array($rows)) throw new RuntimeException('充值查询读取失败');
    return $rows;
}

function kwx_inquiry_money($value): float
{
    return round((float)$value, 2);
}

function kwx_inquiry_legacy_gold(array $row): bool
{
    return stripos((string)($row['order_number'] ?? ''), 'GO') !== false;
}

/** Keep integer-denominated gold out of floating-point RMB arithmetic, including
 * aggregate totals larger than the signed BIGINT individual ledger fields. */
function kwx_inquiry_gold_units($value): ?string
{
    if ($value === null) return null;
    if (!is_string($value) && !is_int($value)) {
        throw new RuntimeException('金币数量格式异常');
    }
    $raw = (string)$value;
    if (!preg_match('/^-?[0-9]+$/D', $raw)) {
        throw new RuntimeException('金币数量格式异常');
    }
    $digits = ltrim(ltrim($raw, '-'), '0');
    if ($digits === '') return '0';
    return ($raw[0] === '-' ? '-' : '') . $digits;
}

/**
 * All recorded gold quantities are raw units, not an RMB asset valuation.
 * A single statement reads current balance, first/last ledger rows (by ID)
 * and exact DECIMAL totals to avoid mixing two snapshots during a payment.
 * Comparing opening + net and the latest row with current balance is only
 * an aggregate reconciliation, not proof of an unbroken historical chain.
 */
function kwx_inquiry_user_balances(Database $db, int $uid, bool $canViewGold): ?array
{
    if (!$canViewGold) {
        return kwx_inquiry_rows($db, 'SELECT wallet FROM users WHERE uid=?', [$uid])[0] ?? null;
    }
    $sql = "SELECT u.wallet, CAST(u.gold_balance AS CHAR) AS gold_balance,
        COALESCE(g.ledger_count,0) AS gold_ledger_count,
        CAST(COALESCE(g.gold_added,0) AS CHAR) AS gold_added,
        CAST(COALESCE(g.gold_deducted,0) AS CHAR) AS gold_deducted,
        CAST(COALESCE(g.gold_gift_consumption,0) AS CHAR) AS gold_gift_consumption,
        CAST(COALESCE(g.gold_recharged,0) AS CHAR) AS gold_recharged,
        CAST(COALESCE(g.gold_manual_net,0) AS CHAR) AS gold_manual_net,
        CAST(first_row.balance_before AS CHAR) AS gold_opening_balance,
        CAST(last_row.balance_after AS CHAR) AS gold_latest_balance,
        CAST(CAST(first_row.balance_before AS DECIMAL(65,0)) + g.gold_net AS CHAR) AS gold_expected_balance,
        CASE WHEN g.ledger_count IS NULL OR u.gold_balance IS NULL
                  OR first_row.balance_before IS NULL OR last_row.balance_after IS NULL THEN NULL
             WHEN CAST(first_row.balance_before AS DECIMAL(65,0)) + g.gold_net = CAST(u.gold_balance AS DECIMAL(65,0))
                  AND last_row.balance_after = u.gold_balance AND g.invalid_row_count = 0 THEN 1
             ELSE 0 END AS gold_balance_check
        FROM users u
        LEFT JOIN (
            SELECT uid, COUNT(*) AS ledger_count, MIN(id) AS first_id, MAX(id) AS last_id,
                SUM(CASE WHEN change_amount > 0 THEN CAST(change_amount AS DECIMAL(65,0)) ELSE 0 END) AS gold_added,
                SUM(CASE WHEN change_amount < 0 THEN -CAST(change_amount AS DECIMAL(65,0)) ELSE 0 END) AS gold_deducted,
                SUM(CASE WHEN change_type='gift_consume' AND change_amount < 0
                         THEN -CAST(change_amount AS DECIMAL(65,0)) ELSE 0 END) AS gold_gift_consumption,
                SUM(CASE WHEN change_type='recharge' AND change_amount > 0
                         THEN CAST(change_amount AS DECIMAL(65,0)) ELSE 0 END) AS gold_recharged,
                SUM(CASE WHEN change_type IN ('admin_add','admin_deduct')
                         THEN CAST(change_amount AS DECIMAL(65,0)) ELSE 0 END) AS gold_manual_net,
                SUM(CAST(change_amount AS DECIMAL(65,0))) AS gold_net,
                COUNT(CASE WHEN CAST(balance_before AS DECIMAL(65,0)) + CAST(change_amount AS DECIMAL(65,0))
                                <> CAST(balance_after AS DECIMAL(65,0)) THEN 1 END) AS invalid_row_count
            FROM gold_balance_changes WHERE uid=? GROUP BY uid
        ) g ON g.uid=u.uid
        LEFT JOIN gold_balance_changes first_row ON first_row.id=g.first_id AND first_row.uid=u.uid
        LEFT JOIN gold_balance_changes last_row ON last_row.id=g.last_id AND last_row.uid=u.uid
        WHERE u.uid=?";
    return kwx_inquiry_rows($db, $sql, [$uid,$uid])[0] ?? null;
}

$sessionToken = $_COOKIE['session_token'] ?? null;
if (!is_string($sessionToken) || trim($sessionToken) === '' || strlen($sessionToken) > 255) {
    kwx_inquiry_error(1001, '用户未登录或会话已过期');
}

$database = null;
try {
    $database = new Database();
    $user = $database->getUserBySessionToken($sessionToken);
    if (!$user || !$user['role_id'] || (isset($user['session_token']) && !hash_equals((string)$user['session_token'], $sessionToken))) {
        kwx_inquiry_error(1001, '用户未登录或无权访问');
    }
    $canViewGold = in_array((int)$user['role_id'], [1, 2], true);
    // New canonical payment information is available only to valid current admin sessions.
    // Do not require an administrator to have a bound APP UID just to read the orders.
    if ($canViewGold) {
        $expires = kwx_inquiry_rows($database,
            "SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
             AND TABLE_NAME='admin_users' AND COLUMN_NAME='session_expires' LIMIT 1");
        $sessionSql = 'SELECT role_id FROM admin_users WHERE session_token=? AND BINARY session_token=BINARY ?';
        if ($expires) $sessionSql .= ' AND session_expires > NOW()';
        $sessions = kwx_inquiry_rows($database, $sessionSql . ' LIMIT 2', [$sessionToken, $sessionToken]);
        if (count($sessions) !== 1 || (int)$sessions[0]['role_id'] !== (int)$user['role_id']) {
            kwx_inquiry_error(1001, '管理员会话已失效，请重新登录');
        }
    }

    $refundDiagnostics = null;
    $refundSchemaReady = false;
    $androidRefundDiagnostics = null;
    $androidRefundSchemaReady = false;
    $androidRefundReady = false;
    if ($canViewGold) {
        $refundSession = OriginalPaymentRefundPolicy::inspectAdmin($database, $sessionToken);
        $refundDiagnostics = OriginalPaymentRefundPolicy::diagnostics($database, $refundSession, $user);
        $refundSchemaReady = (bool)$refundDiagnostics['ready'];

        // Query availability remains independent from whether new actual
        // refunds are enabled. A disabled switch must not hide or reset
        // existing refund records, or permit a duplicate submission.
        $androidRefundSchemaReady = AndroidGoldRefundService::schemaReady($database);
        $refundAdmin = $refundSession['admin'] ?? null;
        $androidRefundReady = $androidRefundSchemaReady && $refundAdmin !== null
            && (int)$refundAdmin['uid'] === (int)($user['uid'] ?? 0)
            && (int)$refundAdmin['role_id'] === (int)($user['role_id'] ?? 0);
        $androidRefundEnabled = $androidRefundReady && OriginalPaymentRefundPolicy::enabled();
        $androidRefundDiagnostics = [
            'ready' => $androidRefundReady,
            'enabled' => $androidRefundEnabled,
            'message' => !$androidRefundSchemaReady
                ? '安卓金币原路退款数据库尚未完整升级，请先执行新版安装SQL；订单查询不受影响。'
                : (!$androidRefundReady
                    ? '当前管理员会话无法操作安卓金币退款，请重新登录或核对绑定UID。'
                    : ($androidRefundEnabled
                        ? '安卓金币原路退款已启用；金额按订单实付，金币余额不足时退款仍办理但不扣金币。'
                        : '安卓金币原路退款已安装，但退款安全开关未开启；已存在的退款仍可核实。'))
        ];
    }

    $uid = kwx_inquiry_param('uid');
    $order_number = kwx_inquiry_param('order_number');
    $status = kwx_inquiry_param('status');
    $type = kwx_inquiry_param('recharge_type', 'all');
    if ($uid !== '' && (!preg_match('/^[0-9]{1,10}$/D', $uid) || (float)$uid <= 0 || (float)$uid > 2147483647)) {
        kwx_inquiry_error(1002, '用户ID格式错误');
    }
    if ($uid !== '') $uid = (string)(int)$uid;
    if (strlen($order_number) > 255) kwx_inquiry_error(1002, '订单编号过长');
    if (!in_array($status, ['', 'paid', 'pending', 'refunded'], true)) {
        kwx_inquiry_error(1002, '不支持的订单状态筛选');
    }
    if (!in_array($type, ['all', 'battery', 'gold'], true)) {
        kwx_inquiry_error(1002, '不支持的充值类型筛选');
    }
    if (!$canViewGold && $type !== 'all') kwx_inquiry_error(1001, '无权查询金币充值分类');
    $goldRequested = $canViewGold && $type !== 'battery';
    $refundedFilterAvailable = $refundSchemaReady || $goldRequested;
    if ($status === 'refunded' && !$refundedFilterAvailable) {
        kwx_inquiry_error(1002, '当前无权查看已退款订单或退款数据表未就绪');
    }
    $limit = 10000;
    $singleUid = $uid !== '' ? (int)$uid : 0;
    // Whole-user balance/consumption is never compared against just one order or one recharge type.
    $canReconcile = $singleUid > 0 && $order_number === '' && $type === 'all';

    // Legacy historical payment rows remain available. Canonical mirrors are excluded so
    // one Apple/Android payment is not counted twice. Refundable original rows retain
    // their original identity and status.
    $base = ['1=1'];
    $params = [];
    if ($uid !== '') {
        $base[] = 'r.uid=?';
        $params[] = $singleUid;
    }
    if ($order_number !== '') {
        $base[] = 'r.order_number=?';
        $params[] = $order_number;
    }
    $legacyBaseWhere = ' WHERE ' . implode(' AND ', $base);
    if ($canViewGold) {
        $legacyBaseWhere .= kwx_recharge_query_legacy_filter($type, 'r');
    }

    // Card totals keep their original cross-status scope: UID/order/type only.
    // Valid RMB amounts follow the shared revenue calculation, never product list prices.
    $legacyPrice = "CASE WHEN TRIM(r.payer_total) REGEXP '^[0-9]{1,18}([.][0-9]{1,12})?$'
                      THEN CAST(TRIM(r.payer_total) AS DECIMAL(30,12)) ELSE NULL END";
    $legacyProvider = "COALESCE(NULLIF(TRIM(r.payment_channel),''),NULLIF(TRIM(r.third_party),''),'')";
    $paid = "r.status='支付成功' AND LOWER($legacyProvider) NOT LIKE '%sandbox%'";
    $legacyGold = "r.order_number LIKE '%GO%'";
    $legacySum = kwx_inquiry_rows($database, "SELECT
        COALESCE(SUM(CASE WHEN $paid THEN ($legacyPrice) ELSE 0 END),0) AS paid_total,
        COUNT(CASE WHEN $paid THEN 1 END) AS paid_count,
        COALESCE(SUM(CASE WHEN r.status='待支付' THEN ($legacyPrice) ELSE 0 END),0) AS pending_total,
        COUNT(CASE WHEN r.status='待支付' THEN 1 END) AS pending_count,
        COALESCE(SUM(CASE WHEN ($paid) AND NOT ($legacyGold) THEN ($legacyPrice) ELSE 0 END),0) AS battery_paid_total,
        COUNT(CASE WHEN ($paid) AND NOT ($legacyGold) AND ($legacyPrice) IS NULL THEN 1 END) AS excluded_battery_paid_count,
        COALESCE(SUM(CASE WHEN ($paid) AND ($legacyGold) THEN ($legacyPrice) ELSE 0 END),0) AS gold_paid_total,
        COUNT(CASE WHEN ($paid) AND ($legacyGold) AND ($legacyPrice) IS NOT NULL THEN 1 END) AS gold_paid_count,
        COUNT(CASE WHEN ($paid) AND ($legacyGold) AND ($legacyPrice) IS NULL THEN 1 END) AS excluded_gold_paid_count
        FROM RechargeOrders r $legacyBaseWhere", $params)[0] ?? [];

    $legacyDetailWhere = $legacyBaseWhere;
    $detailParams = $params;
    if ($status === 'paid') {
        $legacyDetailWhere .= ' AND (' . $paid . ')';
    } elseif ($status === 'pending') {
        $legacyDetailWhere .= ' AND r.status=?';
        $detailParams[] = '待支付';
    } elseif ($status === 'refunded') {
        $legacyDetailWhere .= $refundSchemaReady ? " AND EXISTS (
            SELECT 1 FROM kwx_original_payment_refunds rf
            WHERE rf.recharge_id=r.id AND rf.uid=r.uid AND BINARY rf.order_number=BINARY r.order_number
              AND rf.status='success'
        )" : ' AND 1=0';
    }

    $legacyRows = kwx_inquiry_rows($database, "SELECT r.id,r.uid,r.order_number,r.product_name,r.shop_id,r.shop_type,
        r.value,r.extra_value,r.payer_total,r.status,r.created_at,r.paid_at,r.reservation_id,
        r.payment_channel,r.transaction_id
        FROM RechargeOrders r $legacyDetailWhere
        ORDER BY r.created_at DESC,r.id DESC LIMIT $limit", $detailParams);
    $legacyUids = kwx_inquiry_rows($database, "SELECT DISTINCT r.uid FROM RechargeOrders r $legacyDetailWhere", $detailParams);
    $gold = ['rows'=>[], 'summary'=>[], 'uids'=>[]];
    if ($goldRequested) {
        $gold = kwx_recharge_query_gold($database, $uid, $order_number, $status, $type, $limit, $androidRefundSchemaReady);
    }
    $goldSum = $gold['summary'];
    $rechargeOrderPaidTotal = kwx_inquiry_money($legacySum['paid_total'] ?? 0);
    $applePaid = kwx_inquiry_money($goldSum['apple_gold_paid_total'] ?? 0);
    $androidPaid = kwx_inquiry_money($goldSum['android_gold_paid_total'] ?? 0);
    $totalPaid = kwx_inquiry_money(($legacySum['paid_total'] ?? 0) + ($goldSum['paid_total'] ?? 0));
    $goldPaid = $canViewGold ? kwx_inquiry_money(($legacySum['gold_paid_total'] ?? 0) + ($goldSum['gold_paid_total'] ?? 0)) : 0;
    $batteryPaid = kwx_inquiry_money($legacySum['battery_paid_total'] ?? 0);
    $legacyGoldPaid = kwx_inquiry_money($legacySum['gold_paid_total'] ?? 0);
    $excludedBatteryPaid = (int)($legacySum['excluded_battery_paid_count'] ?? 0);

    // Consumption is computed once per matching user (same historical semantics),
    // not once per returned order. Bound IN lists are chunked for large result sets.
    $userIds = array_map('intval', array_merge(array_column($legacyUids, 'uid'), $gold['uids']));
    if ($singleUid > 0) $userIds[] = $singleUid;
    $userIds = array_values(array_filter(array_unique($userIds), static function ($id) { return $id > 0; }));
    $userConsumptions = [];
    $userWaitingConsumptions = [];
    foreach (array_chunk($userIds, 1000) as $batch) {
        $marks = implode(',', array_fill(0, count($batch), '?'));
        foreach (kwx_inquiry_rows($database, "SELECT uid,SUM(payment_amount) AS total_consumption FROM orders
            WHERE status IN ('已完成','等待驾驶','正在驾驶') AND pays_type NOT IN ('能量','金币')
              AND pays_type IS NOT NULL AND pays_type!='' AND uid IN ($marks) GROUP BY uid", $batch) as $row) {
            $userConsumptions[(int)$row['uid']] = (float)$row['total_consumption'];
        }
        foreach (kwx_inquiry_rows($database, "SELECT user_id AS uid,SUM(pay_money) AS waiting_consumption FROM Reservations
            WHERE order_status='等待驾驶' AND pay_type NOT IN ('能量','金币') AND pay_type IS NOT NULL
              AND pay_type!='' AND user_id IN ($marks) GROUP BY user_id", $batch) as $row) {
            $userWaitingConsumptions[(int)$row['uid']] = (float)$row['waiting_consumption'];
        }
    }

    // Legacy eligibility is only evaluated on RechargeOrders. Android gold
    // has its own service, tables and original merchant verification.
    foreach ($legacyRows as &$row) {
        $row['source'] = 'recharge';
        $row['recharge_type'] = kwx_inquiry_legacy_gold($row) ? 'gold' : 'battery';
        $row['currency'] = 'CNY';
        if ($refundSchemaReady) {
            [$blockReason, $blockMessage] = OriginalPaymentRefundPolicy::eligibility($row);
            $row['refund_action'] = $blockReason === '' ? 'preview' : 'none';
            $row['refund_status'] = '';
            if ($blockReason !== '') {
                $row['refund_block_reason'] = $blockReason;
                $row['refund_block_message'] = $blockMessage;
                $row['refund_reason'] = $blockMessage;
            }
        }
        unset($row['transaction_id']);
    }
    unset($row);
    $results = array_merge($legacyRows, $gold['rows']);
    // The two tables may have overlapping numeric IDs/order numbers. Never conflate
    // identities. Stable ordering is by creation time, source and exact numeric ID.
    usort($results, static function (array $a, array $b): int {
        $cmp = strcmp((string)($b['created_at'] ?? ''), (string)($a['created_at'] ?? ''));
        if ($cmp !== 0) return $cmp;
        $cmp = strcmp((string)$a['source'], (string)$b['source']);
        if ($cmp !== 0) return $cmp;
        $idA = ltrim((string)$a['id'], '0');
        $idB = ltrim((string)$b['id'], '0');
        return strlen($idB) <=> strlen($idA) ?: strcmp($idB, $idA);
    });
    $results = array_slice($results, 0, $limit);

    // Legacy refund data is read only for the original row id, then matched
    // against UID and exact order number. Gold order IDs never inherit it.
    $refundTotal = 0;
    $refundCount = 0;
    $refundWalletDebit = 0;
    if ($refundSchemaReady) {
        $refundById = [];
        $legacyIds = [];
        foreach ($results as $row) {
            if ($row['source'] === 'recharge') $legacyIds[] = $row['id'];
        }
        foreach (array_chunk($legacyIds, 500) as $ids) {
            $marks = implode(',', array_fill(0, count($ids), '?'));
            foreach (kwx_inquiry_rows($database,
                "SELECT recharge_id,uid,order_number,status,accounting_status,accounting_mode,
                 wallet_deducted_fen,wallet_cleanup_status FROM kwx_original_payment_refunds WHERE recharge_id IN ($marks)", $ids) as $rr) {
                $refundById[(string)$rr['recharge_id']] = $rr;
            }
        }
        foreach ($results as &$row) {
            if ($row['source'] !== 'recharge') continue;
            $rr = $refundById[(string)$row['id']] ?? null;
            if (!$rr || (string)$rr['uid'] !== (string)$row['uid'] ||
                (string)$rr['order_number'] !== (string)$row['order_number']) continue;
            $row['refund_status'] = (string)$rr['status'];
            $cleanupStatus = (string)($rr['wallet_cleanup_status'] ?? 'legacy_manual');
            if (($rr['accounting_mode'] ?? '') !== OriginalPaymentRefundPolicy::mode()) $cleanupStatus = 'legacy_manual';
            $row['refund_status_label'] = OriginalPaymentRefundPolicy::label((string)$rr['status'], (string)$rr['accounting_status'], $cleanupStatus);
            $row['accounting_status'] = (string)$rr['accounting_status'];
            $row['wallet_cleanup_status'] = $cleanupStatus;
            $row['wallet_cleanup_status_label'] = OriginalPaymentRefundPolicy::accountingLabel((string)$rr['accounting_status'], $cleanupStatus);
            $row['accounting_status_label'] = $row['wallet_cleanup_status_label'];
            if ($rr['status'] === 'success' && in_array($cleanupStatus, ['deducted','skipped_insufficient','not_applicable'], true)) {
                $row['wallet_debit'] = number_format((int)$rr['wallet_deducted_fen']/100, 2, '.', '');
            }
            $row['refund_action'] = $rr['status'] === 'success' && $cleanupStatus !== 'pending' ? 'none' : 'query';
            unset($row['refund_block_reason'], $row['refund_block_message'], $row['refund_reason']);
        }
        unset($row);
        // Preserve confirmed historical refund totals even if the original order was
        // later deleted (all types). A type filter narrows them to matching legacy rows.
        $refundWhere = ["rf.status='success'"];
        $refundParams = [];
        if ($uid !== '') { $refundWhere[] = 'rf.uid=?'; $refundParams[] = $singleUid; }
        if ($order_number !== '') { $refundWhere[] = 'rf.order_number=?'; $refundParams[] = $order_number; }
        if ($type !== 'all') {
            $refundWhere[] = "EXISTS (SELECT 1 FROM RechargeOrders r WHERE r.id=rf.recharge_id
                AND r.uid=rf.uid AND BINARY r.order_number=BINARY rf.order_number" .
                kwx_recharge_query_legacy_filter($type, 'r') . ')';
        }
        $conditions = implode(' AND ', $refundWhere);
        $refundSummary = kwx_inquiry_rows($database, "SELECT COUNT(*) AS refund_count,COALESCE(SUM(rf.amount_fen),0) AS total_fen
            FROM kwx_original_payment_refunds rf WHERE $conditions", $refundParams)[0] ?? [];
        $refundTotal = (float)($refundSummary['total_fen'] ?? 0) / 100;
        $refundCount = (int)($refundSummary['refund_count'] ?? 0);
        $debitSummary = kwx_inquiry_rows($database, "SELECT COALESCE(SUM(rf.wallet_deducted_fen),0) AS total_fen
            FROM kwx_original_payment_refunds rf WHERE $conditions
            AND rf.wallet_cleanup_status='deducted' AND rf.accounting_mode=?",
            array_merge($refundParams, [OriginalPaymentRefundPolicy::mode()]))[0] ?? [];
        $refundWalletDebit = (float)($debitSummary['total_fen'] ?? 0) / 100;
    }

    // Android refunds are distinct from legacy wallet refunds; only verified
    // cash refunds (status='success') contribute to the original-refund cards.
    // A raw payment status='refunded', without our signed refund audit record,
    // cannot be interpreted as an actual confirmed refund amount.
    $androidRefundTotal = 0;
    $androidRefundCount = 0;
    $androidRefundById = [];
    if ($androidRefundReady && $goldRequested) {
        $androidIds = [];
        foreach ($results as $row) {
            if ($row['source'] === 'android_gold') $androidIds[] = $row['id'];
        }
        foreach (array_chunk($androidIds, 500) as $ids) {
            $marks = implode(',', array_fill(0, count($ids), '?'));
            foreach (kwx_inquiry_rows($database,
                "SELECT android_order_id,uid,order_number,payment_channel,merchant_id,app_id,transaction_id,
                    amount_fen,total_gold,status,gold_cleanup_status,gold_before,gold_after,gold_deducted
                    FROM kwx_android_gold_refunds WHERE android_order_id IN ($marks)", $ids) as $record) {
                $androidRefundById[(string)$record['android_order_id']] = $record;
            }
        }
        // Read the complete matched audit scope rather than the 10k display
        // cap. A transaction-id query is identical to the Android order filter.
        $androidWhere = ["status='success'"];
        $androidParams = [];
        if ($uid !== '') { $androidWhere[] = 'uid=?'; $androidParams[] = $singleUid; }
        if ($order_number !== '') {
            $androidWhere[] = '(BINARY order_number=BINARY ? OR BINARY transaction_id=BINARY ?)';
            $androidParams[] = $order_number;
            $androidParams[] = $order_number;
        }
        $androidSummary = kwx_inquiry_rows($database,
            "SELECT COUNT(*) AS refund_count,COALESCE(SUM(amount_fen),0) AS total_fen
             FROM kwx_android_gold_refunds WHERE " . implode(' AND ', $androidWhere), $androidParams)[0] ?? [];
        $androidRefundTotal = (float)($androidSummary['total_fen'] ?? 0) / 100;
        $androidRefundCount = (int)($androidSummary['refund_count'] ?? 0);
    }

    foreach ($results as &$row) {
        $rowUid = (int)$row['uid'];
        $row['order_consumption'] = $userConsumptions[$rowUid] ?? 0;
        // These are RMB order amounts only; gold movement is separately
        // summarized from the selected user's actual gold ledger.
        $row['total_consumption'] = $row['order_consumption'];
        $row['waiting_consumption'] = $userWaitingConsumptions[$rowUid] ?? 0;
        if ($row['source'] === 'android_gold') {
            $row['refund_action'] = 'none';
            if ($androidRefundReady) {
                $record = $androidRefundById[(string)$row['id']] ?? null;
                if ($record !== null) {
                    // Check the full immutable business identity before
                    // presenting a refund state or offering status queries.
                    $matches = (string)$record['uid'] === (string)$row['uid']
                        && (string)$record['order_number'] === (string)$row['order_number']
                        && (string)$record['payment_channel'] === (string)$row['internal_payment_channel']
                        && (string)$record['merchant_id'] === (string)$row['internal_merchant_id']
                        && (string)$record['app_id'] === (string)$row['internal_app_id']
                        && (string)$record['transaction_id'] === (string)$row['internal_transaction_id']
                        && (string)$record['amount_fen'] === (string)$row['internal_amount_fen']
                        && (string)$record['total_gold'] === (string)$row['total_gold'];
                    if ($matches) {
                        $row['refund_status'] = (string)$record['status'];
                        $row['refund_status_label'] = AndroidGoldRefundService::statusLabel($record);
                        $row['gold_cleanup_status'] = (string)$record['gold_cleanup_status'];
                        $row['gold_cleanup_status_label'] = AndroidGoldRefundService::cleanupLabel($record);
                        $row['accounting_status_label'] = $row['gold_cleanup_status_label'];
                        $row['refund_action'] = AndroidGoldRefundService::canQuery($record) ? 'query' : 'none';
                        if ($record['status'] === 'success') {
                            $row['status'] = '已退款';
                            $row['amount_note'] = '已退款，未计入实收';
                            if (in_array($record['gold_cleanup_status'], ['deducted', 'skipped_insufficient', 'not_applicable'], true)) {
                                $row['gold_debit'] = (string)$record['gold_deducted'];
                                $row['gold_before'] = $record['gold_before'] === null ? null : (string)$record['gold_before'];
                                $row['gold_after'] = $record['gold_after'] === null ? null : (string)$record['gold_after'];
                            }
                        }
                    } else {
                        $row['refund_block_reason'] = 'refund_identity_mismatch';
                        $row['refund_block_message'] = '退款记录与原安卓金币订单身份不一致，请人工核查。';
                    }
                } else {
                    // Preliminary display-only checks. The POST endpoint
                    // revalidates original provider order, amount, merchant,
                    // duplicate guards and current session after confirmation.
                    $rawOrder = [
                        'id'=>$row['id'], 'uid'=>$row['uid'], 'order_number'=>$row['order_number'],
                        'status'=>$row['raw_status'], 'product_id'=>$row['shop_id'], 'product_name'=>$row['product_name'],
                        'payment_channel'=>$row['internal_payment_channel'],
                        'merchant_id'=>$row['internal_merchant_id'], 'app_id'=>$row['internal_app_id'],
                        'transaction_id'=>$row['internal_transaction_id'], 'amount_fen'=>$row['internal_amount_fen'],
                        'gold_amount'=>$row['gold_amount'], 'bonus_gold'=>$row['bonus_gold'],
                        'total_gold'=>$row['total_gold'], 'paid_at'=>$row['paid_at'], 'credited_at'=>$row['credited_at']
                    ];
                    [$blockReason, $blockMessage] = AndroidGoldRefundService::eligibility($rawOrder);
                    if ($blockReason === '' && $row['status'] !== '已退款') {
                        $row['refund_action'] = 'preview';
                    } else {
                        $row['refund_block_reason'] = $blockReason ?: 'refunded';
                        $row['refund_block_message'] = $blockMessage ?: '该订单已退款，请人工核查。';
                    }
                }
                if (isset($row['refund_block_message'])) $row['refund_reason'] = $row['refund_block_message'];
            }
            // Internal identifiers are used only on the server; API data
            // must not contain original merchants, app IDs or trade IDs.
            unset($row['internal_payment_channel'], $row['internal_merchant_id'], $row['internal_app_id'],
                $row['internal_transaction_id'], $row['internal_amount_fen'], $row['transaction_id']);
        } elseif ($row['source'] !== 'recharge') {
            $row['refund_action'] = 'none';
            unset($row['refund_status'], $row['refund_status_label'], $row['refund_block_reason'],
                $row['refund_block_message'], $row['refund_reason'], $row['transaction_id']);
        }
    }
    unset($row);

    $summary = [
        'can_view_gold' => $canViewGold,
        'refunded_filter_available' => $refundedFilterAvailable,
        'paid_total' => $totalPaid,
        // Legacy paid count keeps the historical status-based count; canonical gold
        // count includes verified RMB payments only, excluded cases are separate.
        'paid_count' => (int)($legacySum['paid_count'] ?? 0) + (int)($goldSum['paid_count'] ?? 0),
        'recharge_order_paid_total' => $rechargeOrderPaidTotal,
        'pending_total' => kwx_inquiry_money(($legacySum['pending_total'] ?? 0) + ($goldSum['pending_total'] ?? 0)),
        'pending_count' => (int)($legacySum['pending_count'] ?? 0) + (int)($goldSum['pending_count'] ?? 0),
        'unit_mode' => 'separate_actual_units',
        'battery_paid_total' => $batteryPaid,
        'total_consumption' => kwx_inquiry_money(array_sum($userConsumptions)),
        'order_consumption' => kwx_inquiry_money(array_sum($userConsumptions)),
        'total_waiting_consumption' => array_sum($userWaitingConsumptions)
    ];
    if ($canViewGold) {
        $summary['gold_paid_total'] = $goldPaid;
        $summary['legacy_gold_paid_total'] = $legacyGoldPaid;
        $summary['apple_gold_paid_total'] = $applePaid;
        $summary['android_gold_paid_total'] = $androidPaid;
        // Backward-compatible alias; now actual RMB Apple payment, not a nominal
        // credit conversion from gold_balance_changes.
        $summary['iap_gold_amount'] = $applePaid;
        $summary['gold_paid_count'] = (int)($legacySum['gold_paid_count'] ?? 0) + (int)($goldSum['gold_paid_count'] ?? 0);
        $summary['excluded_gold_paid_count'] = (int)($legacySum['excluded_gold_paid_count'] ?? 0) + (int)($goldSum['excluded_gold_paid_count'] ?? 0);
        $summary['gold_refunded_count'] = (int)($goldSum['gold_refunded_count'] ?? 0);
    }
    if ($refundDiagnostics !== null) $summary['refund_diagnostics'] = $refundDiagnostics;
    if ($canViewGold) {
        $summary['android_gold_refund_ready'] = $androidRefundReady;
        $summary['android_gold_refund_diagnostics'] = $androidRefundDiagnostics;
        $summary['legacy_original_refund_ready'] = $refundSchemaReady;
    }
    if ($refundSchemaReady) {
        $summary['legacy_original_refunded_total'] = $refundTotal;
        $summary['legacy_original_refunded_count'] = $refundCount;
        $summary['original_refund_wallet_debit_net'] = $refundWalletDebit;
    }
    if ($androidRefundReady) {
        $summary['android_gold_refunded_total'] = $androidRefundTotal;
        $summary['android_gold_refunded_count'] = $androidRefundCount;
    }
    if ($refundSchemaReady || $androidRefundReady) {
        // Combined signed/confirmed cash refunds. Android success is excluded
        // from its already-net payment source; wallet debit stays legacy-only.
        $summary['original_refunded_total'] = kwx_inquiry_money($refundTotal + $androidRefundTotal);
        $summary['original_refunded_count'] = $refundCount + $androidRefundCount;
    }

    if ($canReconcile) {
        $wallet = kwx_inquiry_user_balances($database, $singleUid, $canViewGold);
        if ($wallet !== null) {
            $walletBalance = $wallet['wallet'] === null ? null : kwx_inquiry_money($wallet['wallet']);
            $orderConsumption = kwx_inquiry_money($userConsumptions[$singleUid] ?? 0);
            $waitingConsumption = kwx_inquiry_money($userWaitingConsumptions[$singleUid] ?? 0);
            // Do not add gold payments or gold balances to the battery/package
            // order accounting. Known original wallet cleanup remains legacy-only.
            $difference = $walletBalance === null ? null : kwx_inquiry_money(
                $batteryPaid - ($orderConsumption + $waitingConsumption + $walletBalance + $refundWalletDebit));
            $walletCheck = $difference === null || !$refundSchemaReady || $excludedBatteryPaid > 0
                ? null : abs($difference) < 0.01;
            $walletNote = '仅按非金币充值实付、非能量/金币订单消费、待实消、钱包余额和已确认钱包扣减进行参考核对；历史记录或其他余额变动可能造成差额。';
            if (!$refundSchemaReady) $walletNote .= ' 原路退款钱包扣减记录未就绪，核对未确认。';
            if ($excludedBatteryPaid > 0) $walletNote .= ' 部分已支付订单实付金额无法确认，核对未确认。';
            if ($walletBalance === null) $walletNote .= ' 钱包当前余额未记录，核对未确认。';

            $calculation = [
                'unit_mode'=>'separate_actual_units',
                'total_recharge'=>$totalPaid,
                'recharge_order_paid_total'=>$rechargeOrderPaidTotal,
                'battery_paid_total'=>$batteryPaid,
                'total_consumption'=>$orderConsumption,
                'order_consumption'=>$orderConsumption,
                'waiting_consumption'=>$waitingConsumption,
                'wallet_balance'=>$walletBalance,
                'wallet_balance_check'=>$walletCheck,
                'wallet_balance_difference'=>$difference,
                'wallet_balance_check_note'=>$walletNote,
                'wallet_formula'=>'battery_paid_total = order_consumption + waiting_consumption + wallet_balance'
            ];
            if ($refundSchemaReady) {
                $calculation['original_refund_wallet_debit_net'] = $refundWalletDebit;
                $calculation['wallet_formula'] .= ' + original_refund_wallet_debit_net';
            }
            if ($canViewGold) {
                $calculation['legacy_gold_paid_total'] = $legacyGoldPaid;
                $calculation['apple_gold_paid_total'] = $applePaid;
                $calculation['android_gold_paid_total'] = $androidPaid;
                $calculation['gold_paid_total'] = $goldPaid;
                $goldFields = [
                    'gold_balance','gold_added','gold_deducted','gold_gift_consumption','gold_recharged',
                    'gold_manual_net','gold_opening_balance','gold_latest_balance','gold_expected_balance'
                ];
                foreach ($goldFields as $key) {
                    $calculation[$key] = kwx_inquiry_gold_units($wallet[$key] ?? null);
                }
                $calculation['gold_ledger_balance'] = $calculation['gold_latest_balance'];
                $calculation['gold_ledger_count'] = (int)($wallet['gold_ledger_count'] ?? 0);
                $calculation['gold_balance_check'] = $wallet['gold_balance_check'] === null
                    ? null : (bool)$wallet['gold_balance_check'];
                $calculation['gold_balance_check_note'] = '仅核对已有金币流水的汇总、末笔余额及当前余额，不代表历史流水链完整。';
                if ($calculation['gold_ledger_count'] === 0) {
                    $calculation['gold_balance_check'] = null;
                    $calculation['gold_balance_check_note'] = '暂无金币流水记录，无法核对金币余额；当前余额独立显示。';
                } elseif ($calculation['gold_balance'] === null) {
                    $calculation['gold_balance_check'] = null;
                    $calculation['gold_balance_check_note'] = '当前金币余额未记录，无法核对。';
                }
                $calculation['gold_formula'] = 'gold_opening_balance + gold_added - gold_deducted = gold_balance';
            }
            // Summary mirrors only same-unit fields. No combined wallet or
            // converted gold asset field is emitted.
            foreach ($calculation as $key=>$value) $summary[$key] = $value;
            $summary['calculation'] = $calculation;
        }
    }
    echo json_encode(['code'=>0,'msg'=>'查询成功','summary'=>$summary,'data'=>$results], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log('[kwx-recharge-inquiry] ' . $e->getMessage());
    echo json_encode(['code'=>1002, 'msg'=>'充值查询失败，请稍后重试', 'data'=>[]], JSON_UNESCAPED_UNICODE);
} finally {
    if ($database !== null) $database->close();
}
