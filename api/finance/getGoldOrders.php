<?php
declare(strict_types=1);

require_once __DIR__ . '/../auth/_common.php';
auth_json_headers();

function kwx_gold_param(string $key): string
{
    $value = $_GET[$key] ?? '';
    if (!is_string($value)) {
        auth_out(1004, '查询参数格式错误');
    }
    return trim($value);
}

function kwx_gold_valid_date(string $date): bool
{
    if ($date === '') return true;
    if (!preg_match('/^[1-9]\d{3}-\d{2}-\d{2}$/D', $date)) return false;
    $value = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    return $value !== false && $value->format('Y-m-d') === $date;
}

// Convert payment minor units to a decimal string without floating-point rounding.
function kwx_gold_decimal($minor, int $places): ?string
{
    if ($minor === null) return null;
    $digits = (string)$minor;
    if (!preg_match('/^\d{1,20}$/D', $digits)) return null;
    $digits = str_pad(ltrim($digits, '0'), $places + 1, '0', STR_PAD_LEFT);
    return substr($digits, 0, -$places) . '.' . substr($digits, -$places);
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    auth_out(1004, '仅支持 GET 查询');
}

$token = $_COOKIE[AUTH_COOKIE] ?? '';
if (!is_string($token) || $token === '' || strlen($token) > 255) {
    auth_out(1001, '用户未登录或会话已过期');
}

$db = null;
try {
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $db = new Database();
    $db->getConnection()->set_charset('utf8mb4');

    // Some KWX installations have session_expires; the supplied 5grc schema does not.
    // Respect expiry when present, and always authorize at the server (role 1/2 only).
    $columns = $db->query(
        "SELECT COLUMN_NAME FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admin_users' AND COLUMN_NAME = 'session_expires'"
    );
    if ($columns === false) throw new RuntimeException('读取会话字段失败');
    $sessionSql = 'SELECT role_id FROM admin_users WHERE session_token = ? AND BINARY session_token = BINARY ?';
    if (!empty($columns)) $sessionSql .= ' AND session_expires > NOW()';
    $sessions = $db->query($sessionSql . ' LIMIT 1', [$token, $token]);
    if ($sessions === false) throw new RuntimeException('验证会话失败');
    if (!$sessions) auth_out(1001, '用户未登录或会话已过期');
    if (!in_array((int)$sessions[0]['role_id'], [1, 2], true)) {
        auth_out(1002, '无权查询金币订单');
    }

    $platform = kwx_gold_param('platform');
    $uid = kwx_gold_param('uid');
    $orderNumber = kwx_gold_param('order_number');
    $status = kwx_gold_param('status');
    $startDate = kwx_gold_param('start_date');
    $endDate = kwx_gold_param('end_date');
    $pageParam = kwx_gold_param('page');
    $sizeParam = kwx_gold_param('page_size');
    $fast = kwx_gold_param('fast') === '1';

    if (!in_array($platform, ['', 'ios', 'android'], true)) auth_out(1004, '平台参数错误');
    if ($uid !== '' && (!preg_match('/^[1-9]\d{0,19}$/D', $uid)
        || (strlen($uid) === 20 && strcmp($uid, '18446744073709551615') > 0))) {
        auth_out(1004, '用户ID格式错误');
    }
    if (strlen($orderNumber) > 128 || strlen($status) > 32) auth_out(1004, '查询参数过长');
    if (!kwx_gold_valid_date($startDate) || !kwx_gold_valid_date($endDate)
        || ($startDate !== '' && $endDate !== '' && $startDate > $endDate)) {
        auth_out(1004, '日期范围错误');
    }
    if (($pageParam !== '' && !preg_match('/^[1-9]\d{0,7}$/D', $pageParam))
        || ($sizeParam !== '' && !preg_match('/^[1-9]\d{0,5}$/D', $sizeParam))) {
        auth_out(1004, '分页参数错误');
    }
    $page = $pageParam === '' ? 1 : (int)$pageParam;
    $pageSize = $sizeParam === '' ? 5 : min(100, (int)$sizeParam);
    $offset = ($page - 1) * $pageSize;
    $queryLimit = $pageSize + 1;

    // Literal-prefix search. Escape LIKE metacharacters so a user-entered % or _ is not a wildcard.
    $orderPrefix = strtr($orderNumber, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
    $selects = [];
    $countSelects = [];
    $params = [];

    // Apple and Android have different order identifiers, status fields and product keys.
    // Build only requested branches; filter before sorting the combined result.
    if ($platform !== 'android') {
        $time = 'COALESCE(a.purchase_date, a.created_at)';
        $where = ' WHERE 1=1';
        if ($uid !== '') {
            $where .= ' AND a.uid = CAST(? AS UNSIGNED)';
            $params[] = $uid;
        }
        if ($orderNumber !== '') {
            $where .= " AND (a.transaction_id LIKE ? ESCAPE '!' OR a.original_transaction_id LIKE ? ESCAPE '!' OR a.purchase_id LIKE ? ESCAPE '!')";
            $params[] = $orderPrefix;
            $params[] = $orderPrefix;
            $params[] = $orderPrefix;
        }
        if ($status !== '') {
            $where .= ' AND a.order_status = ?';
            $params[] = $status;
        }
        if ($startDate !== '') {
            $where .= " AND $time >= ?";
            $params[] = $startDate . ' 00:00:00';
        }
        if ($endDate !== '') {
            $where .= " AND $time <= ?";
            $params[] = $endDate . ' 23:59:59';
        }

        $selects[] = "SELECT
            a.id, a.uid, 'ios' AS platform,
            a.transaction_id AS order_id, a.transaction_id,
            a.original_transaction_id, a.purchase_id,
            a.product_id, p.product_id AS catalog_product_id,
            COALESCE(p.product_name, CONCAT(a.gold_amount, '金币')) AS product_name,
            a.gold_amount, a.bonus_gold, a.total_gold,
            a.order_status AS status, 'apple' AS payment_channel,
            JSON_UNQUOTE(JSON_EXTRACT(a.verify_response_json, '$.price')) AS apple_price_milli,
            JSON_UNQUOTE(JSON_EXTRACT(a.verify_response_json, '$.currency')) AS apple_currency,
            NULL AS android_amount_fen,
            p.price AS reference_price, p.currency AS reference_currency,
            COALESCE(NULLIF(a.environment, ''), CASE WHEN a.order_status = 'sandbox_success' THEN 'Sandbox' ELSE NULL END) AS environment,
            a.verify_status, $time AS sort_time, a.created_at, a.purchase_date,
            CASE WHEN a.verify_status = 1 AND a.order_status IN ('success', 'sandbox_success') THEN a.purchase_date ELSE NULL END AS paid_at,
            NULL AS credited_at, NULL AS merchant_id
          FROM apple_iap_orders a
          LEFT JOIN iap_gold_products p ON p.product_id = a.product_id
          $where";
        $countSelects[] = "SELECT COUNT(*) AS n FROM apple_iap_orders a $where";
    }

    if ($platform !== 'ios') {
        $where = ' WHERE 1=1';
        if ($uid !== '') {
            $where .= ' AND d.uid = CAST(? AS UNSIGNED)';
            $params[] = $uid;
        }
        if ($orderNumber !== '') {
            $where .= " AND (d.order_number LIKE ? ESCAPE '!' OR d.transaction_id LIKE ? ESCAPE '!')";
            $params[] = $orderPrefix;
            $params[] = $orderPrefix;
        }
        if ($status !== '') {
            $where .= ' AND d.status = ?';
            $params[] = $status;
        }
        if ($startDate !== '') {
            $where .= ' AND d.created_at >= ?';
            $params[] = $startDate . ' 00:00:00';
        }
        if ($endDate !== '') {
            $where .= ' AND d.created_at <= ?';
            $params[] = $endDate . ' 23:59:59';
        }

        // Android order fields (amount/name/gold) are snapshots, independent of later product edits.
        $selects[] = "SELECT
            d.id, d.uid, 'android' AS platform,
            CONVERT(d.order_number USING utf8mb4) AS order_id,
            CONVERT(d.transaction_id USING utf8mb4) AS transaction_id,
            NULL AS original_transaction_id, NULL AS purchase_id,
            CAST(d.product_id AS CHAR CHARACTER SET utf8mb4) AS product_id,
            p.product_id AS catalog_product_id, d.product_name,
            d.gold_amount, d.bonus_gold, d.total_gold,
            CAST(d.status AS CHAR CHARACTER SET utf8mb4) AS status,
            CAST(d.payment_channel AS CHAR CHARACTER SET utf8mb4) AS payment_channel,
            NULL AS apple_price_milli, NULL AS apple_currency,
            d.amount_fen AS android_amount_fen,
            p.price AS reference_price, p.currency AS reference_currency,
            NULL AS environment, NULL AS verify_status,
            d.created_at AS sort_time, d.created_at, NULL AS purchase_date,
            d.paid_at, d.credited_at, CONVERT(d.merchant_id USING utf8mb4) AS merchant_id
          FROM android_gold_orders d
          LEFT JOIN iap_gold_products p ON p.id = d.product_id
          $where";
        $countSelects[] = "SELECT COUNT(*) AS n FROM android_gold_orders d $where";
    }

    // Only the first offset+limit rows per platform can participate in the requested page.
    // This keeps the UNION result bounded instead of materializing all historical orders.
    if (count($selects) > 1) {
        $branchLimit = $offset + $queryLimit;
        foreach ($selects as $index => &$select) {
            $select = "SELECT * FROM ($select ORDER BY sort_time DESC, id DESC LIMIT $branchLimit) AS branch_$index";
        }
        unset($select);
    }
    $union = implode(' UNION ALL ', $selects);
    $sql = "SELECT q.*, COALESCE(u.nickname, '') AS nickname
            FROM (SELECT g.* FROM ($union) g
                  ORDER BY g.sort_time DESC, g.platform ASC, g.id DESC
                  LIMIT $queryLimit OFFSET $offset) q
            LEFT JOIN users u ON u.uid = q.uid
            ORDER BY q.sort_time DESC, q.platform ASC, q.id DESC";
    $rows = $db->query($sql, $params);
    if ($rows === false || !is_array($rows)) throw new RuntimeException('金币订单查询失败');

    $hasMore = count($rows) > $pageSize;
    if ($hasMore) $rows = array_slice($rows, 0, $pageSize);

    foreach ($rows as &$row) {
        $row['order_type'] = 'gold';
        // Keep IDs as strings so large transaction/order identifiers are not rounded in JS.
        $row['id'] = (string)$row['id'];
        $row['uid'] = (string)$row['uid'];
        $row['raw_status'] = $row['status'];
        $row['amount'] = null;
        $row['currency'] = null;
        $row['amount_source'] = 'unknown';
        if ($row['platform'] === 'android') {
            $row['amount'] = kwx_gold_decimal($row['android_amount_fen'], 2);
            $row['currency'] = 'CNY';
            $row['amount_source'] = 'android_order';
        } elseif ((int)$row['verify_status'] === 1) {
            // Apple's signed transaction price is in 1/1000 of the given currency unit.
            // No historical verified price? Leave it unknown; catalog price is only a reference.
            $amount = kwx_gold_decimal($row['apple_price_milli'], 3);
            $currency = $row['apple_currency'];
            if ($amount !== null && is_string($currency) && preg_match('/^[A-Z]{3}$/D', $currency)) {
                $row['amount'] = $amount;
                $row['currency'] = $currency;
                $row['amount_source'] = 'apple_verified';
            }
        }
        $row['payment_amount'] = $row['amount'];
        // Never send verification responses, receipt data or app account tokens to the UI.
        unset($row['apple_price_milli'], $row['apple_currency'], $row['android_amount_fen']);
    }
    unset($row);

    // Match the existing order page: fast mode skips a full COUNT.
    $totalCount = $offset + count($rows) + ($hasMore ? 1 : 0);
    if (!$fast) {
        $countUnion = implode(' UNION ALL ', $countSelects);
        $counts = $db->query("SELECT SUM(n) AS n FROM ($countUnion) total", $params);
        if ($counts === false || !isset($counts[0]['n'])) throw new RuntimeException('金币订单计数失败');
        $totalCount = (int)$counts[0]['n'];
    }
    $db->close();
    echo json_encode([
        'code' => 0,
        'msg' => '',
        'order_type' => 'gold',
        'count' => $totalCount,
        'has_more' => $hasMore,
        'page' => $page,
        'page_size' => $pageSize,
        'data' => $rows
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
} catch (Throwable $e) {
    error_log('[kwx-gold-orders] ' . $e->getMessage());
    auth_out(500, '金币订单查询失败，请稍后重试');
}
