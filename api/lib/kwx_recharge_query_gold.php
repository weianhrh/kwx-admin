<?php
declare(strict_types=1);

/**
 * 财务管理「充值查询」专用金币订单读取。
 * 实收以官方订单表为准，不以商品现价、金币流水或后台人工增加换算。
 * 支付口径与 kwx_recharge_revenue.php 一致；查询订单时额外保留未支付、
 * 已关闭、已退款、沙盒等非实收状态，方便后台核对。
 */

/**
 * Return an AND-clause for existing RechargeOrders queries. Keep historical
 * records, except rows known to mirror a canonical gold order.
 * Matching is by the same UID and exact provider/order/transaction identifier;
 * a canonical pending/refunded/sandbox row must not resurrect a mirror payment.
 */
function kwx_recharge_query_legacy_filter(string $type = 'all', string $alias = 'RechargeOrders'): string
{
    if (!in_array($type, ['all', 'battery', 'gold'], true)
        || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $alias)) {
        throw new InvalidArgumentException('无效的充值查询类型');
    }
    $r = $alias;
    $legacyGold = "($r.order_number LIKE '%GO%')";
    $provider = "COALESCE(NULLIF(TRIM($r.payment_channel), ''), NULLIF(TRIM($r.third_party), ''), '')";
    // Keep normalization and exact mirror matching aligned with kwx_recharge_revenue.php.
    $channel = "CASE LOWER($provider)
        WHEN 'wechat' THEN '微信'
        WHEN 'alipay' THEN '支付宝'
        WHEN 'apple' THEN '苹果IAP'
        WHEN 'appleiap' THEN '苹果IAP'
        WHEN 'apple_iap' THEN '苹果IAP'
        WHEN 'iap' THEN '苹果IAP'
        WHEN '苹果' THEN '苹果IAP'
        ELSE $provider END";
    $noAndroid = "NOT EXISTS (
        SELECT 1 FROM android_gold_orders d2
        WHERE d2.uid = $r.uid
          AND (
            (($r.order_number LIKE 'AG%' OR $r.order_number LIKE 'GO%')
             AND d2.order_number = CONVERT($r.order_number USING ascii) COLLATE ascii_bin
             AND BINARY d2.order_number = BINARY $r.order_number)
            OR (
                (($channel = '微信' AND d2.payment_channel = 'wechat')
                 OR ($channel = '支付宝' AND d2.payment_channel = 'alipay'))
                AND d2.transaction_id IS NOT NULL AND d2.transaction_id <> ''
                AND (
                    (d2.transaction_id = CONVERT($r.transaction_id USING ascii) COLLATE ascii_bin
                     AND BINARY d2.transaction_id = BINARY $r.transaction_id)
                    OR (d2.transaction_id = CONVERT($r.third_trade_no USING ascii) COLLATE ascii_bin
                        AND BINARY d2.transaction_id = BINARY $r.third_trade_no)
                )
            )
          )
    )";
    $noApple = "NOT EXISTS (
        SELECT 1 FROM apple_iap_orders a2
        WHERE a2.uid = $r.uid
          AND $channel = '苹果IAP'
          AND a2.transaction_id <> ''
          AND (
            (a2.transaction_id = $r.order_number AND BINARY a2.transaction_id = BINARY $r.order_number)
            OR (a2.transaction_id = $r.transaction_id AND BINARY a2.transaction_id = BINARY $r.transaction_id)
            OR (a2.transaction_id = $r.third_trade_no AND BINARY a2.transaction_id = BINARY $r.third_trade_no)
          )
    )";
    $sql = " AND $noAndroid AND $noApple";
    if ($type === 'battery') $sql .= " AND NOT $legacyGold";
    if ($type === 'gold') $sql .= " AND $legacyGold";
    return $sql;
}

/** Canonical status filters apply to detail/UID queries; top cards remain cross-status. */
function kwx_recharge_query_gold_status(string $status, string $paid, string $pending, string $refunded): string
{
    switch ($status) {
        case '': return '1=1';
        case 'paid': return $paid;
        case 'pending': return $pending;
        case 'refunded': return $refunded;
        default: throw new InvalidArgumentException('不支持的金币订单状态');
    }
}

function kwx_recharge_query_gold_rows(Database $db, string $sql, array $params): array
{
    $rows = $db->query($sql, $params);
    if (!is_array($rows)) {
        throw new RuntimeException('金币充值订单读取失败');
    }
    return $rows;
}

/**
 * Build bound UID/order-number predicates for a canonical branch.
 * Accept only exact order/transaction identifiers (not wildcard/prefix search).
 */
function kwx_recharge_query_gold_where(string $platform, string $uid, string $orderNumber): array
{
    $params = [];
    $a = $platform === 'apple' ? 'a' : 'd';
    $where = ' WHERE 1=1';
    if ($uid !== '') {
        $where .= " AND $a.uid = CAST(? AS UNSIGNED)";
        $params[] = $uid;
    }
    if ($orderNumber !== '') {
        $fields = $platform === 'apple'
            ? ['a.transaction_id', 'a.original_transaction_id', 'a.purchase_id']
            : ['d.order_number', 'd.transaction_id'];
        $matches = [];
        foreach ($fields as $field) {
            // Android order identifiers are ASCII binary; retain index equality
            // and a binary comparison to rule out lossy ASCII conversion.
            $rhs = $platform === 'apple' ? '?' : 'CONVERT(? USING ascii) COLLATE ascii_bin';
            $matches[] = "($field = $rhs AND BINARY $field = BINARY ?)";
            $params[] = $orderNumber;
            $params[] = $orderNumber;
        }
        $where .= ' AND (' . implode(' OR ', $matches) . ')';
    }
    return [$where, $params];
}

/** One platform's counts/full-scope monetary totals, matching UIDs and bounded details. */
function kwx_recharge_query_gold_branch(Database $db, string $platform, string $uid,
    string $orderNumber, string $status, int $limit, bool $androidRefundReady = false): array
{
    [$where, $params] = kwx_recharge_query_gold_where($platform, $uid, $orderNumber);
    if ($platform === 'apple') {
        $from = 'FROM apple_iap_orders a';
        $catalog = 'LEFT JOIN iap_gold_products p ON p.product_id = a.product_id';
        $id = 'a.id';
        $uidColumn = 'a.uid';
        $envColumn = "UPPER(TRIM(COALESCE(a.environment, '')))";
        $envReceipt = "UPPER(TRIM(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(a.verify_response_json, '$.environment')), '')))";
        $sandbox = "($envColumn = 'SANDBOX' OR $envReceipt = 'SANDBOX' OR a.order_status = 'sandbox_success')";
        $production = "($envColumn = 'PRODUCTION' OR $envReceipt = 'PRODUCTION')";
        $currencyRaw = "UPPER(TRIM(JSON_UNQUOTE(JSON_EXTRACT(a.verify_response_json, '$.currency'))))";
        $currency = "CASE WHEN $currencyRaw REGEXP '^[A-Z]{3}$' THEN $currencyRaw ELSE NULL END";
        $priceRaw = "TRIM(JSON_UNQUOTE(JSON_EXTRACT(a.verify_response_json, '$.price')))";
        $price = "CASE WHEN $priceRaw REGEXP '^[0-9]{1,20}$'
                       THEN CAST(CAST($priceRaw AS DECIMAL(24,0)) / 1000 AS DECIMAL(24,3))
                       ELSE NULL END";
        $paid = "(a.order_status = 'success' AND a.verify_status = 1 AND NOT $sandbox)";
        $pending = "(a.order_status = 'pending' AND NOT $sandbox)";
        $refunded = "(a.order_status = 'refunded')";
        $refundedCountCondition = "($refunded AND NOT $sandbox)";
        $counted = "($paid AND $production AND ($currency) = 'CNY' AND ($price) IS NOT NULL)";
        $pendingAmount = 'NULL';
        // A test purchase has an amount only for reference, never a real payment.
        // For refunded orders, retain the original verified amount, not a new payment.
        $verifiedMoney = "(a.verify_status = 1 AND a.order_status IN ('success','sandbox_success','refunded','revoked'))";
        $payerTotal = "CASE WHEN $verifiedMoney AND ($currency) IS NOT NULL THEN ($price) ELSE NULL END";
        $environment = "CASE WHEN $sandbox THEN 'Sandbox' WHEN $production THEN 'Production' ELSE NULL END";
        $label = "CASE
            WHEN a.order_status IN ('success','sandbox_success') AND a.verify_status <> 1 THEN '校验失败'
            WHEN a.order_status IN ('success','sandbox_success') AND $sandbox THEN '沙盒支付成功'
            WHEN a.order_status = 'success' THEN '支付成功'
            WHEN a.order_status = 'pending' THEN '待支付'
            WHEN a.order_status = 'refunded' THEN '已退款'
            WHEN a.order_status = 'revoked' THEN '已撤销'
            WHEN a.order_status = 'failed' THEN '支付失败'
            WHEN a.order_status = 'closed' THEN '已关闭'
            ELSE '未知状态' END";
        $note = "CASE
            WHEN $sandbox THEN '沙盒测试订单，未计入实收'
            WHEN a.order_status = 'refunded' THEN '已退款，未计入实收'
            WHEN a.order_status = 'revoked' THEN '已撤销，未计入实收'
            WHEN $paid AND NOT $production THEN '正式环境未确认，未计入实收'
            WHEN $paid AND (($price) IS NULL OR ($currency) IS NULL) THEN '缺少有效交易金额或币种，未计入实收'
            WHEN $paid AND ($currency) <> 'CNY' THEN '非人民币交易，未计入实收'
            ELSE '' END";
        $select = "SELECT
            CONCAT('apple_gold_', a.id) AS row_key,
            'apple_gold' AS source, 'gold' AS recharge_type,
            CAST(a.id AS CHAR) AS id, CAST(a.uid AS CHAR) AS uid,
            a.transaction_id AS order_number,
            COALESCE(NULLIF(p.product_name,''), CONCAT(a.total_gold, '金币')) AS product_name,
            CAST(p.id AS CHAR) AS shop_id, '金币充值' AS shop_type,
            CAST(a.gold_amount AS CHAR) AS value, CAST(a.bonus_gold AS CHAR) AS extra_value,
            CAST(a.gold_amount AS CHAR) AS gold_amount, CAST(a.bonus_gold AS CHAR) AS bonus_gold,
            CAST(a.total_gold AS CHAR) AS total_gold,
            $payerTotal AS payer_total, NULL AS order_amount,
            CASE WHEN $verifiedMoney THEN ($currency) ELSE NULL END AS currency,
            $note AS amount_note,
            $label AS status, a.order_status AS raw_status,
            $environment AS environment, a.verify_status AS verify_status,
            a.created_at,
            CASE WHEN $verifiedMoney THEN a.purchase_date ELSE NULL END AS paid_at,
            NULL AS credited_at, NULL AS reservation_id,
            '苹果IAP' AS payment_channel, 'none' AS refund_action";
    } else {
        $from = 'FROM android_gold_orders d';
        // Provider success and local accounting are separate facts. If cleanup is
        // pending, the successful full refund must already be excluded from
        // actual payments and visible under the refunded status filter.
        // Match the source-owned identity; never join a wallet/Apple order ID.
        $confirmed = '1=0';
        if ($androidRefundReady) {
            $from .= " LEFT JOIN kwx_android_gold_refunds gr
                ON gr.android_order_id=d.id AND gr.uid=d.uid
                AND BINARY gr.order_number=BINARY d.order_number
                AND BINARY gr.payment_channel=BINARY d.payment_channel
                AND BINARY gr.transaction_id=BINARY d.transaction_id
                AND gr.status='success'";
            $confirmed = 'gr.android_order_id IS NOT NULL';
        }
        $catalog = 'LEFT JOIN iap_gold_products p ON p.id = d.product_id';
        $id = 'd.id';
        $uidColumn = 'd.uid';
        $paid = "(d.status = 'paid' AND NOT ($confirmed))";
        $pending = "(d.status = 'pending' AND NOT ($confirmed))";
        $refunded = "(d.status = 'refunded' OR ($confirmed))";
        $refundedCountCondition = $refunded;
        $price = 'CAST(d.amount_fen / 100 AS DECIMAL(24,3))';
        $counted = "($paid AND ($price) IS NOT NULL)";
        $pendingAmount = $price;
        $select = "SELECT
            CONCAT('android_gold_', d.id) AS row_key,
            'android_gold' AS source, 'gold' AS recharge_type,
            CAST(d.id AS CHAR) AS id, CAST(d.uid AS CHAR) AS uid,
            d.order_number AS order_number,
            COALESCE(NULLIF(d.product_name,''), NULLIF(p.product_name,''), CONCAT(d.total_gold, '金币')) AS product_name,
            CAST(d.product_id AS CHAR) AS shop_id, '金币充值' AS shop_type,
            CAST(d.gold_amount AS CHAR) AS value, CAST(d.bonus_gold AS CHAR) AS extra_value,
            CAST(d.gold_amount AS CHAR) AS gold_amount, CAST(d.bonus_gold AS CHAR) AS bonus_gold,
            CAST(d.total_gold AS CHAR) AS total_gold,
            CASE WHEN d.status IN ('paid','refunded') OR ($confirmed) THEN $price ELSE NULL END AS payer_total,
            $price AS order_amount, 'CNY' AS currency,
            CASE WHEN $refunded THEN '已退款，未计入实收'
                 WHEN d.status = 'paid' AND d.credited_at IS NULL THEN '支付成功，未确认到账'
                 ELSE '' END AS amount_note,
            CASE WHEN $refunded THEN '已退款'
                 WHEN d.status = 'paid' THEN '支付成功'
                 WHEN d.status = 'pending' THEN '待支付'
                 WHEN d.status = 'closed' THEN '已关闭'
                 ELSE '未知状态' END AS status,
            CAST(d.status AS CHAR) AS raw_status, NULL AS environment, NULL AS verify_status,
            d.created_at,
            CASE WHEN d.status IN ('paid','refunded') OR ($confirmed) THEN d.paid_at ELSE NULL END AS paid_at,
            d.credited_at, NULL AS reservation_id,
            CASE d.payment_channel WHEN 'wechat' THEN '微信' WHEN 'alipay' THEN '支付宝'
                                   ELSE '' END AS payment_channel, 'none' AS refund_action,
            d.payment_channel AS internal_payment_channel, d.merchant_id AS internal_merchant_id,
            d.app_id AS internal_app_id, d.transaction_id AS internal_transaction_id,
            d.amount_fen AS internal_amount_fen";
    }

    $detailCondition = kwx_recharge_query_gold_status($status, $paid, $pending, $refunded);
    $summarySql = "SELECT
        COALESCE(SUM(CASE WHEN $counted THEN ($price) ELSE 0 END), 0) AS paid_total,
        COUNT(CASE WHEN $counted THEN 1 END) AS paid_count,
        COUNT(CASE WHEN $paid AND NOT COALESCE(($counted), 0) THEN 1 END) AS excluded_gold_paid_count,
        COALESCE(SUM(CASE WHEN $pending THEN ($pendingAmount) ELSE 0 END), 0) AS pending_total,
        COUNT(CASE WHEN $pending THEN 1 END) AS pending_count,
        COUNT(CASE WHEN $refundedCountCondition THEN 1 END) AS gold_refunded_count,
        COUNT(CASE WHEN $detailCondition THEN 1 END) AS gold_order_count
        $from $where";
    // Distinct UID scope uses the complete filtered list, not the displayed 10k cap.
    $uidSql = "SELECT DISTINCT $uidColumn AS uid $from $where AND ($detailCondition)";
    $detailSql = "$select $from $catalog $where AND ($detailCondition)
                  ORDER BY " . ($platform === 'apple' ? 'a.created_at' : 'd.created_at') . " DESC, $id DESC LIMIT $limit";

    $summary = kwx_recharge_query_gold_rows($db, $summarySql, $params)[0] ?? null;
    if (!is_array($summary) || !isset($summary['paid_total'], $summary['paid_count'])) {
        throw new RuntimeException('金币充值汇总读取失败');
    }
    $uidRows = kwx_recharge_query_gold_rows($db, $uidSql, $params);
    $details = kwx_recharge_query_gold_rows($db, $detailSql, $params);
    return [
        'summary' => $summary,
        'uids' => array_column($uidRows, 'uid'),
        'rows' => $details
    ];
}

/** Compare unsigned decimal ID strings without a float conversion. Descending. */
function kwx_recharge_query_gold_compare_id(string $a, string $b): int
{
    $a = ltrim($a, '0');
    $b = ltrim($b, '0');
    return (strlen($b) <=> strlen($a)) ?: strcmp($b, $a);
}

/**
 * Gold order list and actual RMB summary. Status filters only details and UID
 * selection; paid/pending summary cards include every order with matching UID
 * and/or order number, just as the existing RechargeOrders top cards do.
 */
function kwx_recharge_query_gold(Database $db, string $uid, string $orderNumber,
    string $status, string $type, int $limit = 10000, bool $androidRefundReady = false): array
{
    if (!in_array($type, ['all','battery','gold'], true)
        || !in_array($status, ['', 'paid', 'pending', 'refunded'], true)
        || $limit < 1 || $limit > 10000
        || ($uid !== '' && !preg_match('/^[1-9][0-9]{0,19}$/D', $uid))
        || strlen($orderNumber) > 512) {
        throw new InvalidArgumentException('金币订单查询参数错误');
    }
    $summary = [
        'paid_total' => 0.0, 'paid_count' => 0, 'pending_total' => 0.0, 'pending_count' => 0,
        'gold_paid_total' => 0.0, 'apple_gold_paid_total' => 0.0, 'android_gold_paid_total' => 0.0,
        'gold_paid_count' => 0, 'excluded_gold_paid_count' => 0, 'gold_order_count' => 0,
        'gold_refunded_count' => 0
    ];
    $rows = [];
    $uids = [];
    if ($type === 'battery') return ['rows' => $rows, 'summary' => $summary, 'uids' => $uids];

    foreach (['apple', 'android'] as $platform) {
        $result = kwx_recharge_query_gold_branch($db, $platform, $uid, $orderNumber, $status, $limit, $androidRefundReady);
        $s = $result['summary'];
        $summary[$platform . '_gold_paid_total'] = (float)$s['paid_total'];
        foreach (['paid_total','pending_total'] as $key) $summary[$key] += (float)$s[$key];
        foreach (['paid_count','pending_count','excluded_gold_paid_count','gold_order_count','gold_refunded_count'] as $key) {
            $summary[$key] += (int)$s[$key];
        }
        $rows = array_merge($rows, $result['rows']);
        foreach ($result['uids'] as $u) {
            // Existing users.uid is an int(11). Keep only usable UIDs for the
            // existing consumer/wallet aggregation; raw order rows retain IDs.
            if ((string)$u !== '' && preg_match('/^[1-9][0-9]{0,9}$/D', (string)$u)
                && (float)$u <= 2147483647) {
                $uids[(int)$u] = (int)$u;
            }
        }
    }
    // Keep raw milli-unit precision until the controller adds legacy amounts
    // and rounds the final display totals once.
    $summary['gold_paid_total'] = $summary['paid_total'];
    $summary['gold_paid_count'] = $summary['paid_count'];

    usort($rows, static function (array $a, array $b): int {
        $byTime = strcmp((string)$b['created_at'], (string)$a['created_at']);
        return $byTime ?: strcmp((string)$a['source'], (string)$b['source'])
            ?: kwx_recharge_query_gold_compare_id((string)$a['id'], (string)$b['id']);
    });
    $rows = array_slice($rows, 0, $limit);
    return ['rows' => $rows, 'summary' => $summary, 'uids' => array_values($uids)];
}
