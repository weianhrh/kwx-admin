<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/kwx_8899_policy.php';

// 临时隐藏推广预估卡片和结算菜单；闭环完成后只需将 false 改为 true。
const KWX_8899_PROMOTION_UI_VISIBLE = false;

/**
 * 仅统计当前账号已绑定且 venue_subtitle=8899 的场地。
 * 二级邀请码取 venue_unique_subtitle；未配置有效邀请码时该场地的推广收益预估为零。
 */
function kwx_promotion_preview_for_venues(Database $db, array $boundVenueIds, string $todayStart, string $tomorrowStart): array
{
    if (kwx8899Stopped()) return ['visible' => false, 'venues' => []];
    $boundVenueIds = array_values(array_unique(array_filter(array_map('intval', $boundVenueIds), static function ($id) {
        return $id > 0;
    })));
    if (!$boundVenueIds) {
        return ['visible' => false, 'venues' => []];
    }

    $boundMarks = implode(',', array_fill(0, count($boundVenueIds), '?'));
    $venues = $db->query(
        "SELECT id, venue_name, venue_unique_subtitle
         FROM venues
         WHERE id IN ({$boundMarks})
           AND venue_subtitle = '8899'
         ORDER BY id ASC",
        $boundVenueIds
    );
    if ($venues === false) {
        throw new RuntimeException('查询 8899 场地失败');
    }
    if (!$venues) {
        return ['visible' => false, 'venues' => []];
    }

    $eligibleIds = array_map('intval', array_column($venues, 'id'));
    $marks = implode(',', array_fill(0, count($eligibleIds), '?'));
    $cutoverDate = KWX_8899_CUTOVER_DATE;

    // 跨场地订单预估 70/20/10；普通订单沿用场地自己的提现配置。
    $driving = $db->query(
        "SELECT o.reservation_id AS venue_id,
                ROUND(COALESCE(SUM(o.payment_amount), 0), 2) AS order_amount,
                ROUND(COALESCE(SUM(CASE WHEN DATE(o.end_time) >= '{$cutoverDate}' AND EXISTS (
                    SELECT 1 FROM venues promotion_venue
                    WHERE promotion_venue.venue_subtitle = '8899'
                      AND promotion_venue.venue_unique_subtitle IS NOT NULL
                      AND TRIM(promotion_venue.venue_unique_subtitle) <> ''
                      AND TRIM(promotion_venue.venue_unique_subtitle) <> '8899'
                      AND promotion_venue.venue_unique_subtitle = u.invitation_code
                      AND promotion_venue.id <> o.reservation_id
                ) THEN ROUND(o.payment_amount * 0.10, 2) ELSE 0 END), 0), 2) AS promotion_deduction
                ,ROUND(COALESCE(SUM(CASE WHEN DATE(o.end_time) >= '{$cutoverDate}' AND EXISTS (
                    SELECT 1 FROM venues promotion_venue
                    WHERE promotion_venue.venue_subtitle = '8899'
                      AND promotion_venue.venue_unique_subtitle = u.invitation_code
                      AND promotion_venue.venue_unique_subtitle NOT IN ('', '8899')
                      AND promotion_venue.id <> o.reservation_id
                ) THEN ROUND(o.payment_amount * 0.20, 2)
                  ELSE ROUND(o.payment_amount * COALESCE(cfg.withdraw_ratio, 20.00) / 100, 2)
                END), 0), 2) AS platform_deduction
         FROM orders o
         LEFT JOIN users u ON u.uid = o.uid
         LEFT JOIN venue_withdrawal_configs cfg ON cfg.venue_id = o.reservation_id
         WHERE o.end_time >= ? AND o.end_time < ?
           AND o.reservation_id IN ({$marks})
           AND o.status = '已完成'
           AND COALESCE(o.payment_amount, 0) > 0
           AND (o.pays_type IS NULL OR o.pays_type <> '能量')
           AND (o.note IS NULL OR o.note NOT IN ('gift', '场地礼物'))
           AND NOT EXISTS (SELECT 1 FROM refund_records rr WHERE rr.order_id = o.order_id)
         GROUP BY o.reservation_id",
        array_merge([$todayStart, $tomorrowStart], $eligibleIds)
    );
    if ($driving === false) {
        throw new RuntimeException('查询预估驾驶收益失败');
    }

    // 礼物净收益按实际入账额；待入账新订单计0，历史/背包仍保留各场地原统计口径。
    $gifts = $db->query(
        "SELECT g.reservation_id AS venue_id,
                COALESCE(SUM(e.amount), 0) + ROUND(COALESCE(SUM(CASE WHEN e.id IS NOT NULL OR (c.id IS NOT NULL AND g.id > c.start_after_order_id AND g.pays_type = '金币' AND g.note IN ('gift', 'venue_gift') AND g.status = '已完成') THEN 0 ELSE g.payment_amount END), 0) / 10 * 0.6, 2) AS gift_income
         FROM gift_orders g
         LEFT JOIN kwx_8899_fee_exempt_ledger e
           ON e.source_type = 'gift_net_income'
          AND e.source_id = g.id
          AND e.venue_id = g.reservation_id
          AND e.amount > 0
         LEFT JOIN kwx_gift_net_settlement_config c ON c.id = 1
         WHERE g.send_time >= ? AND g.send_time < ?
           AND g.reservation_id IN ({$marks})
           AND g.status = '已完成'
         GROUP BY g.reservation_id",
        array_merge([$todayStart, $tomorrowStart], $eligibleIds)
    );
    if ($gifts === false) {
        throw new RuntimeException('查询预估礼物收益失败');
    }

    // 与现有 KWX FreezeInviteRewardDaily.php 的 8899 归因和订单排除条件一致。
    $rewards = $db->query(
        "SELECT promotion_venue.id AS venue_id,
                ROUND(COALESCE(SUM(ROUND(o.payment_amount * 0.10, 2)), 0), 2) AS promotion_income
         FROM orders o
         INNER JOIN users u ON u.uid = o.uid
         INNER JOIN venues promotion_venue
                 ON promotion_venue.venue_subtitle = '8899'
                AND promotion_venue.venue_unique_subtitle IS NOT NULL
                AND TRIM(promotion_venue.venue_unique_subtitle) <> ''
                AND TRIM(promotion_venue.venue_unique_subtitle) <> '8899'
                AND promotion_venue.venue_unique_subtitle = u.invitation_code
         INNER JOIN venues consumer_venue
                 ON consumer_venue.id = o.reservation_id
                AND consumer_venue.venue_subtitle = '8899'
         WHERE o.end_time >= ? AND o.end_time < ?
           AND DATE(o.end_time) >= '{$cutoverDate}'
           AND promotion_venue.id IN ({$marks})
           AND o.reservation_id IS NOT NULL AND o.reservation_id > 0
           AND o.reservation_id <> promotion_venue.id
           AND o.status = '已完成'
           AND COALESCE(o.payment_amount, 0) > 0
           AND (o.pays_type IS NULL OR o.pays_type <> '能量')
           AND (o.note IS NULL OR o.note NOT IN ('gift', '场地礼物'))
           AND NOT EXISTS (SELECT 1 FROM refund_records rr WHERE rr.order_id = o.order_id)
         GROUP BY promotion_venue.id",
        array_merge([$todayStart, $tomorrowStart], $eligibleIds)
    );
    if ($rewards === false) {
        throw new RuntimeException('查询预估推广收益失败');
    }

    $byVenue = static function (array $rows): array {
        $index = [];
        foreach ($rows as $row) {
            $index[(int)$row['venue_id']] = $row;
        }
        return $index;
    };
    $drivingByVenue = $byVenue($driving);
    $giftsByVenue = $byVenue($gifts);
    $rewardsByVenue = $byVenue($rewards);

    $venuePreviews = [];
    $totalPromotion = 0.0;
    $totalTodayIncome = 0.0;
    foreach ($venues as $venue) {
        $id = (int)$venue['id'];
        $orderAmount = (float)($drivingByVenue[$id]['order_amount'] ?? 0);
        $promotionDeduction = (float)($drivingByVenue[$id]['promotion_deduction'] ?? 0);
        $platformDeduction = (float)($drivingByVenue[$id]['platform_deduction'] ?? 0);
        $giftIncome = (float)($giftsByVenue[$id]['gift_income'] ?? 0);
        $promotionIncome = (float)($rewardsByVenue[$id]['promotion_income'] ?? 0);
        $todayIncome = round($orderAmount - $promotionDeduction - $platformDeduction + $giftIncome, 2);
        $totalPromotion += $promotionIncome;
        $totalTodayIncome += $todayIncome;

        $venuePreviews[] = [
            'id' => $id,
            'venue_name' => (string)$venue['venue_name'],
            'promotion_income' => number_format($promotionIncome, 2, '.', ''),
            'today_income' => number_format($todayIncome, 2, '.', ''),
        ];
    }

    return [
        'visible' => true,
        'eligible_venue_count' => count($venuePreviews),
        'total_promotion_income' => number_format($totalPromotion, 2, '.', ''),
        'total_today_income' => number_format($totalTodayIncome, 2, '.', ''),
        'venues' => $venuePreviews,
    ];
}
