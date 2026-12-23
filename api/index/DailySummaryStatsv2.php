<?php
require_once '../Database.php'; // Ensure correct path
// api/index/DailySummaryStatsv2.php
// Check for session token in cookie
if (!isset($_COOKIE['session_token'])) {
    header("Location: login.html");
    exit;
}

// Create database connection
$database = new Database();
$session_token = $_COOKIE['session_token'] ?? null;

// Validate session token
if (!$session_token) {
    echo json_encode(['code' => 1001, 'msg' => '用户未登录或会话已过期', 'data' => []]);
    exit;
}

$user = $database->getUserBySessionToken($session_token);

// Validate user and role
if (!$user || !$user['role_id']) {
    echo json_encode(['code' => 1001, 'msg' => '用户未登录或无权访问', 'data' => []]);
    exit;
}

$role_id = $user['role_id'];
$today = date('Y-m-d');
// 当天时间范围
$todayStart = $today . ' 00:00:00';
$todayEnd   = $today . ' 23:59:59';
require_once __DIR__.'/../lib/venue_access_check.php';
$kwxActor=kwxOperator($database);
if (!venue_scope_is_platform_admin($kwxActor)) kwxRequireSite($database,$kwxActor,$kwxActor['venue_id']??0);
$venue_id = ($role_id != 0) ? $user['venue_id'] : null;
$venue_name = null; // Default value

// Get venue name and queue length
$queue_length = 0;
if ($venue_id) {
    $venue_level = 'A';
    $withdraw_ratio = 80;
    
    if ($venue_id) {
        $venueNameSql = "SELECT venue_name, queue_length, venue_level FROM venues WHERE id = ?";
        $venueNameResult = $database->query($venueNameSql, [$venue_id]);
        if ($venueNameResult) {
            $venue_name = $venueNameResult[0]['venue_name'] ?? null;
            $queue_length = $venueNameResult[0]['queue_length'] ?? 0;
    
            $venue_level = strtoupper(trim($venueNameResult[0]['venue_level'] ?? 'A'));
            if (!in_array($venue_level, ['S', 'A', 'B', 'C', 'D'], true)) {
                $venue_level = 'A';
            }
    
            // 当前只启用 A / C
            if ($venue_level === 'C') {
                $withdraw_ratio = 60;
            } else {
                $withdraw_ratio = 80;
            }
        }
    }
    $venueNameResult = $database->query($venueNameSql, [$venue_id]);
    if ($venueNameResult) {
        $venue_name = $venueNameResult[0]['venue_name'] ?? null;
        $queue_length = $venueNameResult[0]['queue_length'] ?? 0;
    }
}

// Order count query
$orderCountSql = "SELECT COUNT(*) AS order_count FROM orders WHERE end_time >= ? AND end_time <= ?" .
    ($venue_id ? " AND reservation_id = ?" : "");

$orderParams = [$todayStart, $todayEnd];
if ($venue_id) {
    $orderParams[] = $venue_id;
}
$orderCount = $database->query($orderCountSql, $orderParams)[0]['order_count'];
// Reservation count query
$reservationCountSql = "SELECT COUNT(*) AS reservation_count FROM Reservations WHERE reservation_time >= ? AND reservation_time <= ?" .
    ($venue_id ? " AND reservation_id = ?" : "");
$reservationParams = [$todayStart, $todayEnd];
if ($venue_id) {
    $reservationParams[] = $venue_id;
}
$reservationCount = $database->query($reservationCountSql, $reservationParams)[0]['reservation_count'];



// 设备/订单收益（排除能量，排除旧礼物订单，避免和 gift_orders 重复计算）
$totalPaymentSql = "SELECT COALESCE(SUM(payment_amount), 0) AS total_payment
                    FROM orders
                    WHERE end_time >= ? AND end_time <= ?
                      AND pays_type != '能量'
                      AND (note <> 'gift' OR note IS NULL)" .
                    ($venue_id ? " AND reservation_id = ?" : "");

$paymentParams = [$todayStart, $todayEnd];
if ($venue_id) {
    $paymentParams[] = $venue_id;
}

$orderTotalPayment = $database->query($totalPaymentSql, $paymentParams)[0]['total_payment'] ?? '0.00';


// 设备收益：和订单收益一致，排除礼物
$devicePaymentRaw = (float)$orderTotalPayment;

// role_id = 4 时，国内设备收益按 80% 返回
if ((int)$role_id === 4) {
    $devicePaymentRaw *= 0.8;
}

$devicePayment = number_format($devicePaymentRaw, 2, '.', '');


// 礼物收益：按原送礼时间过滤；新订单取实际净入账，待入账新订单计0，历史/背包仍按旧口径汇总。
$giftPaymentSql = "SELECT COALESCE(SUM(e.amount), 0) + ROUND(COALESCE(SUM(CASE WHEN e.id IS NOT NULL OR (c.id IS NOT NULL AND g.id > c.start_after_order_id AND g.pays_type = '金币' AND g.note IN ('gift', 'venue_gift') AND g.status = '已完成') THEN 0 ELSE g.payment_amount END), 0) / 10 * 0.6, 2) AS venue_gift_total
                   FROM gift_orders g
                   LEFT JOIN kwx_8899_fee_exempt_ledger e
                         ON e.source_type = 'gift_net_income'
                        AND e.source_id = g.id
                        AND e.venue_id = g.reservation_id
                        AND e.amount > 0
                   LEFT JOIN kwx_gift_net_settlement_config c ON c.id = 1
                   WHERE g.send_time >= ?
                     AND g.send_time <= ?" .
                   ($venue_id ? " AND g.reservation_id = ?" : "");

$giftPaymentParams = [$todayStart, $todayEnd];

if ($venue_id) {
    $giftPaymentParams[] = $venue_id;
}

$venueGiftTotal = $database->query($giftPaymentSql, $giftPaymentParams)[0]['venue_gift_total'] ?? '0.00';

// SQL 已按订单入账记录及历史旧口径汇总，不再重复折算。
$giftPayment = number_format((float)$venueGiftTotal, 2, '.', '');


// 总收益 = 国内设备收益 + 礼物收益
// 这样 role_id=4 时，今日收益里的国内设备部分已经是 80%
$totalPayment = number_format($devicePaymentRaw + (float)$giftPayment, 2, '.', '');
// Report count
$reportCountSql = "SELECT COUNT(r.device_id) AS report_count
                   FROM Reports r
                   JOIN vehicles v ON r.device_id = v.serial_number  
                   WHERE v.bind_site = ? AND (r.status  = '未处理' OR r.status  = '处理中')";
$reportCountResult = $database->query($reportCountSql, [$venue_id]);

// Output data as JSON
echo json_encode([
    'code' => 0,
    'msg' => '',
    'data' => [
        'venue_level' => $venue_level,
        'withdraw_ratio' => $withdraw_ratio,
        'orderCount' => $orderCount,
        'reservationCount' => $reservationCount,
        'venue_id' => $venue_id,
        'venue_name' => $venue_name,
        'queue_length' => 0,
        'totalPayment' => $totalPayment,
        'devicePayment' => $devicePayment,
        'giftPayment' => $giftPayment,
        'reportCount' => $reportCountResult[0]['report_count']
    ]
]);

// Close database connection
$database->close();
?>
