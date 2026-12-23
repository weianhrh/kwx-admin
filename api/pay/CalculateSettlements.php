<?php
require_once '../Database.php';
require_once '../lib/venue_scope.php';
require_once '../lib/kwx_8899_policy.php';
require_once __DIR__ . '/../lib/voice_room_fee.php';
require_once __DIR__ . '/../lib/mcn_commission_display.php';
require_once __DIR__ . '/../lib/kwx_gift_net_settlement.php';
require_once '../RedisHelper.php';   // ★ 新增

// api/pay/CalculateSettlements.php
function formatTtl($ttl, $mode = 'dhms') {
    $ttl = (int)$ttl;

    if ($ttl === -1) return '无到期';
    if ($ttl === -2) return '不存在';
    if ($ttl <= 0)  return '已到期';

    $days = intdiv($ttl, 86400);
    $ttl %= 86400;
    $hours = intdiv($ttl, 3600);
    $ttl %= 3600;
    $mins = intdiv($ttl, 60);
    $secs = $ttl % 60;

    if ($mode === 'hms') {
        // 可能超过24小时，把天折算进小时
        $totalHours = $days * 24 + $hours;
        return sprintf('%02d:%02d:%02d', $totalHours, $mins, $secs);
    }

    // 默认：Xd Xh Xm Xs（有的单位为0就不显示）
    $parts = [];
    if ($days > 0)  $parts[] = $days . '天';
    if ($hours > 0 || $days > 0) $parts[] = $hours . '小时';
    if ($mins > 0 || $hours > 0 || $days > 0) $parts[] = $mins . '分';
    $parts[] = $secs . '秒';
    return implode('', $parts);
}
$database = new Database();
$session_token = $_COOKIE['session_token'] ?? null;

if (!is_string($session_token) || $session_token === '') {
  echo json_encode(['code'=>1001,'msg'=>'用户未登录或会话已过期','data'=>[]]); exit;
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
  echo json_encode(['code'=>1001,'msg'=>'用户未登录或无权访问','data'=>[]]); exit;
}
$venue_id = venue_scope_resolve_single_id($database, $user, venue_scope_requested_id(array_merge($_GET, $_POST)));
if ($venue_id <= 0) {
  echo json_encode(['code'=>1003,'msg'=>'未绑定或无权访问该场地','data'=>[]], JSON_UNESCAPED_UNICODE); exit;
}
$withdraw_type = $_GET['withdraw_type'] ?? $_POST['withdraw_type'] ?? 'account';
$withdraw_type = ($withdraw_type === 'gift') ? 'gift' : 'account';
// 礼物已并入正式账户。禁止对旧冗余钱包单独报价/提现，避免重复领取。
if ($withdraw_type === 'gift') {
    echo json_encode(['code'=>1008,'msg'=>'金币礼物收益已并入普通资金账户，请在提现申请中办理','data'=>[]], JSON_UNESCAPED_UNICODE);
    exit;
}
// GET 只读。页面先 POST 同步本场地礼物订单，再从一致快照读取报价。
try {
    kwxVoiceRoomBeginRead($database);
} catch (Throwable $e) {
    error_log('提现申请读取快照失败: ' . $e->getMessage());
    echo json_encode(['code' => 500, 'msg' => '暂时无法核对场地余额，请稍后重试。'], JSON_UNESCAPED_UNICODE);
    exit;
}
// 业务金额
$checkedNotSettledSql = "SELECT SUM(total_revenue) AS total_amount FROM DailyVenueRevenue WHERE venue_id=? AND is_checked=1 AND is_settled=0";
$checkedNotSettledAmount = (float)($database->query($checkedNotSettledSql, [$venue_id])[0]['total_amount'] ?? 0);

$notSettledSql = "SELECT SUM(total_revenue) AS total_amount FROM DailyVenueRevenue WHERE venue_id=? AND is_checked=0";
$notSettledAmount = (float)($database->query($notSettledSql, [$venue_id])[0]['total_amount'] ?? 0);

$fundsSql = "SELECT withdrawal_account, account_type, account_balance, account_name FROM venue_funds WHERE venue_id = ?";
$funds = $database->query($fundsSql, [$venue_id]);
// 资金行存在不代表已绑卡；本场地账号为空时仍须独立绑定，不能借用主场地账号。
if (empty($funds) || trim((string)($funds[0]['withdrawal_account'] ?? '')) === '') {
  echo json_encode(['code'=>1002,'msg'=>'请先绑定本场地提现账号','data'=>[],'venue_id'=>$venue_id], JSON_UNESCAPED_UNICODE); exit;
}
$account_balance = (float)$funds[0]['account_balance'];

// withdraw_ratio 表示平台扣除比例，不是加盟商到账比例。
// 未配置时默认平台扣除20%，提现手续费0%，加盟商实际到账80%。
$platformDeductionRate = 0.20;
$withdrawalFeeRate = 0.00;
$configRows = $database->query(
    "SELECT withdraw_ratio, withdrawal_fee_rate
     FROM venue_withdrawal_configs
     WHERE venue_id = ?
     LIMIT 1",
    [$venue_id]
);
if (!empty($configRows)) {
    $platformDeductionRate = max(0, min(1, (float)$configRows[0]['withdraw_ratio'] / 100));
    $withdrawalFeeRate = max(0, min(1, (float)$configRows[0]['withdrawal_fee_rate'] / 100));
}
$actualPayoutRate = max(0, 1 - $platformDeductionRate - $withdrawalFeeRate);

// 账号掩码
$withdrawal_account = $funds[0]['withdrawal_account'];
$masked_account = str_repeat('*', max(0, strlen($withdrawal_account) - 4)) . substr($withdrawal_account, -4);

// ★ 读取 Redis 冻结总额
$redis = new RedisHelper();
$redis->connect();
$redis->selectDb(1);
$frozen_amount = 0.0;
// ✅新增：该venue下冻结的“最短剩余TTL(秒)”（最近一次解冻）
$ttlMin = null;

if (method_exists($redis, 'scan')) {
    $keys = $redis->scan("venue:{$venue_id}:frozen:*", 200);
} else {
    $keys = $redis->getAllKeys("venue:{$venue_id}:frozen:*");
}
foreach ($keys as $k) {
    $v = $redis->get($k);
    if ($v !== false && $v !== null) $frozen_amount += (float)$v;
    //同时返回$venue_id的ttl
    // ✅核心：拿每个冻结key的剩余TTL
    $ttl = $redis->ttl($k);  // -1 永不过期，-2 不存在，>0 剩余秒

    // 只统计 >0 的 TTL，取最小的作为“最近一次解冻”
    if ($ttl > 0) {
        $ttlMin = ($ttlMin === null) ? $ttl : max($ttlMin, $ttl);
    }
    // 如果你想：有任何一个永不过期就直接显示“无到期”
    if ($ttl === -1) {
        $ttlMin = -1;
        break;
    }
    
}
// ✅最终TTL文本
$ttlSeconds = ($ttlMin === null) ? 0 : (int)$ttlMin;   // 没有冻结key时返回0
$ttlText = formatTtl($ttlSeconds);
$redis->close();

// 当前场地未结算图传费用总和，并获取对应的主键ID
$imageFeeSql = "
    SELECT id, image_transmission_fee 
    FROM image_transmission_fee_daily
    WHERE reservation_id = ?
      AND is_settlement = 0
";

$imageFeeRows = $database->query($imageFeeSql, [$venue_id]);

$unsettledImageTransmissionFee = 0.0;
$unsettledImageIds = [];

foreach ($imageFeeRows as $row) {
    $unsettledImageTransmissionFee += (float)$row['image_transmission_fee'];
    $unsettledImageIds[] = (int)$row['id'];  // 收集主键ID
}

// 获取退款金额
$refundSql = "SELECT COALESCE(SUM(refund_amount), 0) AS total_refund
              FROM refund_records
              WHERE reservation_id = ? AND is_reduced != 1";
$totalRefund = (float)($database->query($refundSql, [$venue_id])[0]['total_refund'] ?? 0);
// 获取锁定金额 / 锁定订单数
$lockSql = "SELECT
                COALESCE(SUM(lock_amount), 0) AS total_lock_amount,
                COUNT(*) AS lock_order_count
            FROM order_lock_records
            WHERE venue_id = ? AND status = 1";
$lockRow = $database->query($lockSql, [$venue_id]);
$lockAmount = (float)($lockRow[0]['total_lock_amount'] ?? 0);
$lockOrderCount = (int)($lockRow[0]['lock_order_count'] ?? 0);

try {
    $voiceFees = kwxVoiceRoomFees($database, [$venue_id]);
    $voiceFee = $voiceFees[$venue_id];
} catch (Throwable $e) {
    $database->rollBack();
    error_log('提现申请读取语音房费用失败: ' . $e->getMessage());
    echo json_encode(['code' => 500, 'msg' => '暂时无法核对语音房费用，请稍后重试。'], JSON_UNESCAPED_UNICODE);
    exit;
}
$deductions = $frozen_amount + $totalRefund + $lockAmount + $unsettledImageTransmissionFee + $voiceFee['unsettled_fee'];
$settlement_balance = max(0.0, round($account_balance - $deductions, 2));
try {
    // 账本中金币净收益只统计其收入、实际扣减及原提现撤销的有符号流水。
    $feeExemptBalance = kwx8899ExemptBalance($database, $venue_id);
    $giftNetIncomeTotal = kwxGiftNetRemaining($database, (int)$venue_id);
    $quote = kwxGiftAllocation(
        $account_balance, $feeExemptBalance, $giftNetIncomeTotal,
        $deductions, $settlement_balance, 0, $platformDeductionRate, $withdrawalFeeRate
    );
    $commissionPolicy = kwxMcnCommissionPolicyForVenue($database, (int)$venue_id);
    $quote = kwxMcnCommissionQuote($quote, $settlement_balance,
        $platformDeductionRate, $withdrawalFeeRate, $commissionPolicy);
    $commissionActive = !empty($quote['commission_applied']);
    if ($commissionActive) {
        $actualPayoutRate = max(0.0, 1.0 - $platformDeductionRate - $withdrawalFeeRate - 0.10);
    }
} catch (Throwable $e) {
    $database->rollBack();
    error_log('提现分成额度计算失败: ' . $e->getMessage());
    echo json_encode(['code' => 500, 'msg' => '暂时无法核对场地提现额度，请稍后重试。'], JSON_UNESCAPED_UNICODE);
    exit;
}
$platform_deduction_amount = $quote['technical_fee'];
$withdrawal_fee_amount = $quote['withdrawal_fee'];
$available_balance = $quote['actual_amount'];

// 推广收益只是提现页的账务说明：A 的推广款已从日结扣除，
// B 的已结算推广款已计入 venue_funds.account_balance，不在此处再次加减。
$promotion8899 = null;
if (!kwx8899Stopped() && (int)$user['role_id'] === 3 && kwx8899IsVenue($database, $venue_id)) {
    $today = new DateTimeImmutable('today', new DateTimeZone('Asia/Shanghai'));
    $todayStart = $today->format('Y-m-d 00:00:00');
    $tomorrowStart = $today->modify('+1 day')->format('Y-m-d 00:00:00');

    $creditedRows = $database->query(
        "SELECT COALESCE(SUM(amount), 0) AS amount
         FROM kwx_8899_fee_exempt_ledger
         WHERE venue_id = ? AND source_type = 'promotion_batch'",
        [$venue_id]
    );
    $deductedRows = $database->query(
        "SELECT COALESCE(SUM(l.reward_amount), 0) AS amount
         FROM venue_promotion_reward_logs l
         WHERE l.consumer_venue_id = ? AND l.reward_date >= ?
           AND l.source_type = 'daily_17_snapshot'
           AND l.reward_status IN ('pending', 'settled')
           AND EXISTS (
               SELECT 1 FROM DailyVenueRevenue d
               WHERE d.venue_id = l.consumer_venue_id
                 AND d.date = l.reward_date AND d.is_checked = 1
           )",
        [$venue_id, KWX_8899_CUTOVER_DATE]
    );
    // 与首页预估推广收益相同的订单筛选；今天的金额尚未固化，不计入余额。
    $todayRows = $database->query(
        "SELECT COALESCE(SUM(ROUND(o.payment_amount * 0.10, 2)), 0) AS amount
         FROM orders o
         JOIN users u ON u.uid = o.uid
         JOIN venues p ON p.venue_subtitle = '8899'
           AND p.venue_unique_subtitle IS NOT NULL
           AND p.venue_unique_subtitle <> ''
           AND p.venue_unique_subtitle <> '8899'
           AND p.venue_unique_subtitle = u.invitation_code
         JOIN venues c ON c.id = o.reservation_id AND c.venue_subtitle = '8899'
         WHERE p.id = ? AND o.reservation_id IS NOT NULL AND o.reservation_id > 0
           AND o.reservation_id <> p.id
           AND o.end_time >= ? AND o.end_time < ?
           AND DATE(o.end_time) >= ?
           AND o.status = '已完成' AND COALESCE(o.payment_amount, 0) > 0
           AND (o.pays_type IS NULL OR o.pays_type <> '能量')
           AND (o.note IS NULL OR o.note NOT IN ('gift', '场地礼物'))
           AND NOT EXISTS (SELECT 1 FROM refund_records rr WHERE rr.order_id = o.order_id)",
        [$venue_id, $todayStart, $tomorrowStart, KWX_8899_CUTOVER_DATE]
    );
    // A 场地今天的跨场地订单预计扣款：今日尚未日结核对，单独展示，不能算作已扣金额。
    $todayDeductedRows = $database->query(
        "SELECT COALESCE(SUM(ROUND(o.payment_amount * 0.10, 2)), 0) AS amount
         FROM orders o
         JOIN users u ON u.uid = o.uid
         JOIN venues p ON p.venue_subtitle = '8899'
           AND p.venue_unique_subtitle IS NOT NULL
           AND p.venue_unique_subtitle <> ''
           AND p.venue_unique_subtitle <> '8899'
           AND p.venue_unique_subtitle = u.invitation_code
         JOIN venues c ON c.id = o.reservation_id AND c.venue_subtitle = '8899'
         WHERE c.id = ? AND o.reservation_id IS NOT NULL AND o.reservation_id > 0
           AND o.reservation_id <> p.id
           AND o.end_time >= ? AND o.end_time < ?
           AND DATE(o.end_time) >= ?
           AND o.status = '已完成' AND COALESCE(o.payment_amount, 0) > 0
           AND (o.pays_type IS NULL OR o.pays_type <> '能量')
           AND (o.note IS NULL OR o.note NOT IN ('gift', '场地礼物'))
           AND NOT EXISTS (SELECT 1 FROM refund_records rr WHERE rr.order_id = o.order_id)",
        [$venue_id, $todayStart, $tomorrowStart, KWX_8899_CUTOVER_DATE]
    );
    if ($creditedRows === false || $deductedRows === false
        || $todayRows === false || $todayDeductedRows === false) {
        $promotion8899 = ['visible' => true, 'error' => '推广收益明细暂时无法读取'];
    } else {
        $promotion8899 = [
            'visible' => true,
            'credited_total' => round((float)$creditedRows[0]['amount'], 2),
            'estimated_today' => round((float)$todayRows[0]['amount'], 2),
            'deducted_total' => round((float)$deductedRows[0]['amount'], 2),
            'estimated_deduction_today' => round((float)$todayDeductedRows[0]['amount'], 2),
        ];
    }
}

// 账号掩码
$withdrawal_account = $funds[0]['withdrawal_account'];
$masked_account = str_repeat('*', max(0, strlen($withdrawal_account) - 4)) . substr($withdrawal_account, -4);

$response = [
  'code' => 0,
  'msg'  => '',
  "ttl"  => $ttlText,
  'venue_id' => $venue_id,
  'unsettled_image_transmission_fee' => $unsettledImageTransmissionFee,
  'unsettled_image_ids' => $unsettledImageIds,
  'voice_room_total_fee' => $voiceFee['total_fee'],
  'unsettled_voice_room_fee' => $voiceFee['unsettled_fee'],
  'account_number' => $masked_account,
  'account_pay' => $funds[0]['account_type'],
  'checkedNotSettledAmount' => $checkedNotSettledAmount,
  'notSettledAmount' => $notSettledAmount,
  'gift_net_income_total' => $giftNetIncomeTotal, // 兼容旧字段：本周期剩余未提现金币收益，已包含正式账户
  'gift_net_remaining' => $giftNetIncomeTotal,
  'gift_available' => $quote['gift_available'],
  'other_exempt_available' => $quote['other_exempt_available'],
  'legacy_available' => $quote['legacy_available'],
  'account_balance' => $account_balance,     // 原始余额
  'settlement_balance' => round($settlement_balance, 2), // 扣除冻结/退款等后的结算基数
  'platform_deduction_rate' => $platformDeductionRate,
  'platform_deduction_rate_text' => ($platformDeductionRate * 100) . '%',
  'platform_deduction_amount' => $platform_deduction_amount,
  'withdrawal_fee_rate' => $withdrawalFeeRate,
  'withdrawal_fee_amount' => $withdrawal_fee_amount,
  'actual_payout_rate' => $actualPayoutRate,
  'actual_payout_rate_text' => $feeExemptBalance > 0 ? '分账后金额免重复扣费' : ($actualPayoutRate * 100) . '%',
  'fee_exempt_balance' => $feeExemptBalance,
  'fee_exempt_available' => $quote['exempt_available'],
  'legacy_available_base' => $quote['legacy_available'],
  'frozen_amount' => $frozen_amount,         // ★ 新增
  'lock_amount' => $lockAmount,
  'lock_order_count' => $lockOrderCount,
  'available_balance' => $available_balance, // 扣除平台比例和手续费后的实际可提现金额
  'total_refund' => $totalRefund,           // 新增退款金额
  'account_name' => $funds[0]['account_name']
];
if ($commissionActive && kwxMcnCommissionCanSee($user, $commissionPolicy)) {
    $response['institution_commission_amount'] = $quote['commission_amount'];
}
if ($promotion8899 !== null) {
    $response['promotion_8899'] = $promotion8899;
}
$database->commit();
echo json_encode($response, JSON_UNESCAPED_UNICODE);
$database->close();
