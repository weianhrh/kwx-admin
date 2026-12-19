<?php
declare(strict_types=1);

/**
 * Shared successful recharge reporting for dashboard, latest payments and historical totals.
 * Amounts are gross customer payments in RMB (not net Apple settlement).
 * Source of truth for canonical gold orders is their own order table; no catalog price substitution.
 */
function kwx_recharge_time_filter(string $expression, ?string $start, ?string $end, array &$params): string
{
    $sql = '';
    if ($start !== null) {
        $sql .= " AND {$expression} >= ?";
        $params[] = $start;
    }
    if ($end !== null) {
        $sql .= " AND {$expression} < ?";
        $params[] = $end;
    }
    return $sql;
}

/**
 * @return array [normalized union SQL, bound parameters]
 *
 * payer_total: original valid decimal amount (may be non-CNY);
 * payer_total_num: valid RMB amount for aggregation, or NULL if not confirmed;
 * amount_note: exclusion/uncertainty visible to the reporting UI.
 * sort_time: RechargeOrders.created_at (legacy basis), Apple purchase_date,
 *            Android paid_at; gold orders fall back to created_at if absent.
 * Start inclusive, end exclusive. NULL bounds are allowed.
 */
function kwx_recharge_union_sql(?string $start, ?string $end, string $type = 'all', string $channel = 'all'): array
{
    if (!in_array($type, ['all', 'battery', 'gold'], true)) {
        throw new InvalidArgumentException('Invalid recharge type');
    }

    $parts = [];
    $params = [];

    // Existing legacy GO convention is retained. These rows have already been included
    // in historical platform revenue via RechargeOrders; they are reclassified, not added twice.
    $legacyGold = "r.order_number LIKE '%GO%'";
    $legacyProvider = "COALESCE(NULLIF(TRIM(r.payment_channel), ''), NULLIF(TRIM(r.third_party), ''), '')";
    $legacyChannel = "CASE LOWER({$legacyProvider})
        WHEN 'wechat' THEN '微信'
        WHEN 'alipay' THEN '支付宝'
        WHEN 'apple' THEN '苹果IAP'
        WHEN 'appleiap' THEN '苹果IAP'
        WHEN 'apple_iap' THEN '苹果IAP'
        WHEN 'iap' THEN '苹果IAP'
        WHEN '苹果' THEN '苹果IAP'
        ELSE {$legacyProvider}
    END";

    // Ignore canonical mirrors regardless of their current status; otherwise a legacy
    // success row could resurrect a canonical pending/closed/refunded/sandbox order.
    // Match exact same user + prefixed order number or matched provider + transaction ID.
    // Indexed canonical identifier columns are left unconverted; compare binary as well.
    $legacyNoAndroid = "NOT EXISTS (
        SELECT 1 FROM android_gold_orders d2
        WHERE d2.uid = r.uid
          AND (
            ((r.order_number LIKE 'AG%' OR r.order_number LIKE 'GO%')
             AND d2.order_number = CONVERT(r.order_number USING ascii) COLLATE ascii_bin
             AND BINARY d2.order_number = BINARY r.order_number)
            OR (
                (({$legacyChannel} = '微信' AND d2.payment_channel = 'wechat')
                 OR ({$legacyChannel} = '支付宝' AND d2.payment_channel = 'alipay'))
                AND d2.transaction_id IS NOT NULL AND d2.transaction_id <> ''
                AND (
                    (d2.transaction_id = CONVERT(r.transaction_id USING ascii) COLLATE ascii_bin
                     AND BINARY d2.transaction_id = BINARY r.transaction_id)
                    OR (d2.transaction_id = CONVERT(r.third_trade_no USING ascii) COLLATE ascii_bin
                        AND BINARY d2.transaction_id = BINARY r.third_trade_no)
                )
            )
          )
    )";
    $legacyNoApple = "NOT EXISTS (
        SELECT 1 FROM apple_iap_orders a2
        WHERE a2.uid = r.uid
          AND {$legacyChannel} = '苹果IAP'
          AND a2.transaction_id <> ''
          AND (
            (a2.transaction_id = r.order_number AND BINARY a2.transaction_id = BINARY r.order_number)
            OR (a2.transaction_id = r.transaction_id AND BINARY a2.transaction_id = BINARY r.transaction_id)
            OR (a2.transaction_id = r.third_trade_no AND BINARY a2.transaction_id = BINARY r.third_trade_no)
          )
    )";

    // Preserve the valid historical payer_total, never coerce malformed text to zero.
    $legacyPrice = "CASE WHEN TRIM(r.payer_total) REGEXP '^[0-9]{1,18}([.][0-9]{1,12})?$'
                    THEN CAST(TRIM(r.payer_total) AS DECIMAL(30,12)) ELSE NULL END";

    $legacyWhere = " WHERE r.status = '支付成功'
                      AND LOWER({$legacyProvider}) NOT LIKE '%sandbox%'
                      AND {$legacyNoAndroid} AND {$legacyNoApple}";
    if ($type === 'battery') {
        $legacyWhere .= " AND NOT ({$legacyGold})";
    } elseif ($type === 'gold') {
        $legacyWhere .= " AND {$legacyGold}";
    }
    $legacyWhere .= kwx_recharge_time_filter('r.created_at', $start, $end, $params);
    if ($channel !== 'all') {
        $legacyWhere .= " AND ({$legacyChannel}) = ?";
        $params[] = $channel;
    }

    $parts[] = "
        SELECT
            CONCAT('recharge_', r.id) AS row_key,
            r.id AS id,
            r.uid AS uid,
            CONVERT(r.order_number USING utf8mb4) COLLATE utf8mb4_unicode_ci AS order_number,
            CONVERT(r.product_name USING utf8mb4) COLLATE utf8mb4_unicode_ci AS product_name,
            CONCAT(COALESCE(r.value, 0), CASE WHEN {$legacyGold} THEN '金币' ELSE '电池' END) AS value,
            {$legacyPrice} AS payer_total_num,
            {$legacyPrice} AS payer_total,
            'CNY' AS currency,
            CASE WHEN ({$legacyPrice}) IS NULL THEN '缺少有效实付金额，未计入累计' ELSE '' END AS amount_note,
            CONVERT(({$legacyChannel}) USING utf8mb4) COLLATE utf8mb4_unicode_ci AS payment_channel,
            '支付成功' AS status,
            r.created_at AS created_at,
            CONVERT(r.paid_at USING utf8mb4) COLLATE utf8mb4_unicode_ci AS paid_at,
            CASE WHEN {$legacyGold} THEN '金币' ELSE '电池' END AS recharge_type,
            r.created_at AS sort_time
        FROM RechargeOrders r
        {$legacyWhere}
    ";

    if ($type !== 'battery' && in_array($channel, ['all', '苹果IAP'], true)) {
        $appleTime = 'COALESCE(a.purchase_date, a.created_at)';
        $envColumn = "UPPER(TRIM(COALESCE(a.environment, '')))";
        $envReceipt = "UPPER(TRIM(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(a.verify_response_json, '$.environment')), '')))";
        // Either trusted field may identify sandbox. For RMB aggregation require
        // production evidence and do not use catalog price or catalog currency.
        $appleProduction = "({$envColumn} = 'PRODUCTION' OR {$envReceipt} = 'PRODUCTION')";
        $appleCurrencyRaw = "UPPER(TRIM(JSON_UNQUOTE(JSON_EXTRACT(a.verify_response_json, '$.currency'))))";
        $appleCurrency = "CASE WHEN {$appleCurrencyRaw} REGEXP '^[A-Z]{3}$'
                               THEN {$appleCurrencyRaw} ELSE NULL END";
        $applePriceRaw = "TRIM(JSON_UNQUOTE(JSON_EXTRACT(a.verify_response_json, '$.price')))";
        $applePrice = "CASE WHEN {$applePriceRaw} REGEXP '^[0-9]{1,20}$'
                           THEN CAST(CAST({$applePriceRaw} AS DECIMAL(24,0)) / 1000 AS DECIMAL(24,3))
                           ELSE NULL END";
        $appleRmb = "CASE WHEN {$appleProduction} AND ({$appleCurrency}) = 'CNY'
                         THEN ({$applePrice}) ELSE NULL END";
        $appleWhere = " WHERE a.order_status = 'success'
            AND a.verify_status = 1
            AND {$envColumn} <> 'SANDBOX'
            AND {$envReceipt} <> 'SANDBOX'";
        $appleWhere .= kwx_recharge_time_filter($appleTime, $start, $end, $params);

        $parts[] = "
            SELECT
                CONCAT('apple_gold_', a.id) AS row_key,
                a.id AS id,
                a.uid AS uid,
                CONVERT(a.transaction_id USING utf8mb4) COLLATE utf8mb4_unicode_ci AS order_number,
                CONVERT(COALESCE(NULLIF(p.product_name, ''), CONCAT(a.total_gold, '金币')) USING utf8mb4) COLLATE utf8mb4_unicode_ci AS product_name,
                CONCAT(a.total_gold, '金币') AS value,
                {$appleRmb} AS payer_total_num,
                {$applePrice} AS payer_total,
                {$appleCurrency} AS currency,
                CASE
                    WHEN NOT {$appleProduction} THEN '正式环境未确认，未计入累计'
                    WHEN ({$applePrice}) IS NULL OR ({$appleCurrency}) IS NULL THEN '缺少有效交易金额或币种，未计入累计'
                    WHEN ({$appleCurrency}) <> 'CNY' THEN '非人民币交易，未计入累计'
                    ELSE ''
                END AS amount_note,
                '苹果IAP' AS payment_channel,
                '支付成功' AS status,
                a.created_at AS created_at,
                CONVERT({$appleTime} USING utf8mb4) COLLATE utf8mb4_unicode_ci AS paid_at,
                '金币' AS recharge_type,
                {$appleTime} AS sort_time
            FROM apple_iap_orders a
            LEFT JOIN iap_gold_products p ON p.product_id = a.product_id
            {$appleWhere}
        ";
    }

    if ($type !== 'battery' && in_array($channel, ['all', '微信', '支付宝'], true)) {
        $androidTime = 'COALESCE(d.paid_at, d.created_at)';
        $androidPrice = 'CAST(d.amount_fen / 100 AS DECIMAL(24,3))';
        $androidWhere = " WHERE d.status = 'paid'";
        $androidWhere .= kwx_recharge_time_filter($androidTime, $start, $end, $params);
        if ($channel !== 'all') {
            $androidWhere .= ' AND d.payment_channel = ?';
            $params[] = $channel === '微信' ? 'wechat' : 'alipay';
        }

        $parts[] = "
            SELECT
                CONCAT('android_gold_', d.id) AS row_key,
                d.id AS id,
                d.uid AS uid,
                CONVERT(d.order_number USING utf8mb4) COLLATE utf8mb4_unicode_ci AS order_number,
                CONVERT(COALESCE(NULLIF(d.product_name, ''), NULLIF(p.product_name, ''), CONCAT(d.total_gold, '金币')) USING utf8mb4) COLLATE utf8mb4_unicode_ci AS product_name,
                CONCAT(d.total_gold, '金币', CASE WHEN d.credited_at IS NULL THEN '（未确认到账）' ELSE '' END) AS value,
                {$androidPrice} AS payer_total_num,
                {$androidPrice} AS payer_total,
                'CNY' AS currency,
                '' AS amount_note,
                CASE d.payment_channel WHEN 'wechat' THEN '微信' WHEN 'alipay' THEN '支付宝' ELSE '' END AS payment_channel,
                '支付成功' AS status,
                d.created_at AS created_at,
                CONVERT(d.paid_at USING utf8mb4) COLLATE utf8mb4_unicode_ci AS paid_at,
                '金币' AS recharge_type,
                {$androidTime} AS sort_time
            FROM android_gold_orders d
            LEFT JOIN iap_gold_products p ON p.id = d.product_id
            {$androidWhere}
        ";
    }

    return [implode("\nUNION ALL\n", $parts), $params];
}

/** One shared aggregation ensures all reporting pages use the same source and cutoff. */
function kwx_recharge_totals(Database $db, ?string $start, ?string $end, string $type = 'all', string $channel = 'all'): array
{
    [$union, $params] = kwx_recharge_union_sql($start, $end, $type, $channel);
    $sql = "
        SELECT
            COALESCE(ROUND(SUM(t.payer_total_num), 2), 0) AS total,
            COALESCE(ROUND(SUM(CASE WHEN t.recharge_type = '电池' THEN t.payer_total_num ELSE 0 END), 2), 0) AS battery,
            COALESCE(ROUND(SUM(CASE WHEN t.recharge_type = '金币' THEN t.payer_total_num ELSE 0 END), 2), 0) AS gold,
            COUNT(CASE WHEN t.recharge_type = '金币' THEN 1 END) AS gold_count,
            COUNT(CASE WHEN t.payer_total_num IS NULL THEN 1 END) AS excluded_count,
            COUNT(CASE WHEN t.recharge_type = '金币' AND t.payer_total_num IS NULL THEN 1 END) AS gold_excluded_count,
            COUNT(*) AS count
        FROM ({$union}) t
    ";
    $rows = $db->query($sql, $params);
    if ($rows === false || !isset($rows[0]['total'])) {
        throw new RuntimeException('充值收益统计失败');
    }
    return $rows[0];
}
