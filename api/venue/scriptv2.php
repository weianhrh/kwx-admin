<?php
require_once '../Database.php'; // 确保路径正确
require_once dirname(__DIR__) . '/lib/kwx_8899_policy.php';

// api/venue/script.php
$database = new Database();

header('Content-Type: application/json; charset=utf-8');

// 获取传入日期；没有传则默认昨日
$today = isset($_GET['date']) && $_GET['date'] !== ''
    ? $_GET['date']
    : date('Y-m-d', strtotime('-1 day'));

// 临时固定只统计 2 号场地
$venue_id = 2;
// This legacy one-venue script must not overwrite a 70/20/10 daily record.
if (kwx8899Active($today) && kwx8899IsVenue($database, $venue_id)) {
    http_response_code(409);
    exit(json_encode(['code' => 409, 'msg' => '8899 场地新账期请运行 script.php 的 CLI 日结任务'], JSON_UNESCAPED_UNICODE));
}

// 当天开始和结束时间
$dayStart = $today . ' 00:00:00';
$dayEnd   = $today . ' 23:59:59';


/**
 * 设备订单收益
 * 只统计 orders 表，排除能量，排除旧礼物订单
 */
$devicePaymentSql = "
    SELECT COALESCE(SUM(payment_amount), 0) AS total_payment
    FROM orders
    WHERE DATE(end_time) = ?
      AND reservation_id = ?
      AND pays_type != '能量'
      AND (note <> 'gift' OR note IS NULL)
";

$devicePaymentResult = $database->query($devicePaymentSql, [$today, $venue_id]);
$devicePayment = $devicePaymentResult[0]['total_payment'] ?? '0.00';


/**
 * 礼物订单收益
 * gift_orders.payment_amount / 10 * 60%
 * 保留旧脚本的历史口径，但新礼物净收益由 CLI 定时任务进入普通资金余额（含待结算订单），
 * 不得再通过日结重复入账（资金流水或免扣台账均可证明已入账）。
 */
$giftPaymentSql = "
    SELECT COALESCE(SUM(g.payment_amount), 0) AS venue_gift_total
    FROM gift_orders g
    LEFT JOIN kwx_gift_net_settlement_config c ON c.id=1
    WHERE g.reservation_id = ?
      AND g.send_time >= ?
      AND g.send_time <= ?
      AND NOT (c.id IS NOT NULL AND g.id>c.start_after_order_id
          AND g.status='已完成' AND COALESCE(g.pays_type,'')='金币'
          AND COALESCE(g.note,'') IN ('gift','venue_gift'))
      AND NOT EXISTS (
          SELECT 1 FROM fund_changes f
          WHERE f.venue_id = g.reservation_id
            AND f.change_type = 'revenue'
            AND f.source_type = 'GiftNetIncome'
            AND f.source_id = g.id
      )
      AND NOT EXISTS (
          SELECT 1 FROM kwx_8899_fee_exempt_ledger l
          WHERE l.venue_id = g.reservation_id
            AND l.source_type = 'gift_net_income'
            AND l.source_id = g.id
      )
";

$giftPaymentResult = $database->query($giftPaymentSql, [$venue_id, $dayStart, $dayEnd]);
if ($giftPaymentResult === false) {
    // 防重复入账检查失败时不能继续写入日结。
    $database->close();
    http_response_code(500);
    exit(json_encode(['code' => 500, 'msg' => '礼物净收益入账检查失败，日结未变更'], JSON_UNESCAPED_UNICODE));
}
$venueGiftTotal = $giftPaymentResult[0]['venue_gift_total'] ?? '0.00';

// 礼物收益 = 礼物 payment_amount / 10 * 60%
$giftRevenue = ((float)$venueGiftTotal / 10) * 0.6;

// 总收益 = 设备订单收益 + 礼物收益
$totalRevenue = (float)$devicePayment + (float)$giftRevenue;

// 格式化
$devicePaymentFormat = number_format((float)$devicePayment, 2, '.', '');
$venueGiftTotalFormat = number_format((float)$venueGiftTotal, 2, '.', '');
$giftRevenueFormat = number_format((float)$giftRevenue, 2, '.', '');
$totalRevenueFormat = number_format((float)$totalRevenue, 2, '.', '');


// 检查 DailyVenueRevenue 是否已有记录
$checkExist = $database->query(
    "SELECT id FROM DailyVenueRevenue WHERE date = ? AND venue_id = ?",
    [$today, $venue_id]
);

if ($checkExist) {
    // 更新已有记录
    $updateSql = "
        UPDATE DailyVenueRevenue 
        SET total_revenue = ? 
        WHERE date = ? AND venue_id = ?
    ";
    $database->query($updateSql, [$totalRevenueFormat, $today, $venue_id]);
} else {
    // 插入新记录
    $insertSql = "
        INSERT INTO DailyVenueRevenue 
            (venue_id, date, total_revenue) 
        VALUES 
            (?, ?, ?)
    ";
    $database->query($insertSql, [$venue_id, $today, $totalRevenueFormat]);
}

$database->close();

echo json_encode([
    'code' => 0,
    'msg' => '2号场地收入数据已更新',
    'data' => [
        'venue_id' => $venue_id,
        'date' => $today,
        'device_payment' => $devicePaymentFormat,
        'gift_payment_raw' => $venueGiftTotalFormat,
        'gift_revenue' => $giftRevenueFormat,
        'total_revenue' => $totalRevenueFormat
    ]
], JSON_UNESCAPED_UNICODE);
?>
