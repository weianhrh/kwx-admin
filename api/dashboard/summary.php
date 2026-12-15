<?php
declare(strict_types=1);

require_once __DIR__ . '/../auth/_common.php';
require_once __DIR__ . '/../lib/venue_scope.php';
require_once __DIR__ . '/../lib/vehicle_deletion.php';
require_once __DIR__ . '/../promotion/PromotionFeature.php';
require_once __DIR__ . '/../venue/venue_subtitle_search_scope.php';
require_once __DIR__ . '/../RedisHelper.php';
require_once __DIR__ . '/../venue/_pending_image_files.php';
require_once __DIR__ . '/../venue/_voice_room_bg_review.php';

auth_json_headers();
auth_handle_options();

function dashboard_scalar(Database $db, string $sql, array $params, string $field, $default = 0)
{
    $rows = $db->query($sql, $params);
    if (!$rows || !isset($rows[0][$field])) {
        return $default;
    }
    return $rows[0][$field];
}

function dashboard_count_pending_images(Database $db, string $token): int
{
    // 与 getPendingImages.php 共用原图判断：数据库 pending 且本地原图有效才计数。
    // 仅检查数据库对应文件，不扫描目录，不修改审核记录。
    $imageRows = $db->query("SELECT image_url FROM venue_image_reviews WHERE status = 'pending'", []);
    $directoryInfo = kwxPendingImageDirectoryInfo();
    $imageCount = 0;
    if (is_array($imageRows)) {
        foreach ($imageRows as $imageRow) {
            $fileCheck = checkLocalPendingImage(
                $imageRow['image_url'] ?? '',
                $directoryInfo['directory'],
                $directoryInfo['real_directory']
            );
            if ($fileCheck['exists']) {
                $imageCount++;
            }
        }
    }

    try {
        $voiceReviewUser = kwx_voice_bg_user($db, $token);
        if ($voiceReviewUser && kwx_voice_bg_can_direct($voiceReviewUser)) {
            $imageCount += count((new KwXVoiceRoomBgReviewStore())->listPending());
        }
    } catch (Throwable $e) {
        error_log('dashboard voice room background count: ' . $e->getMessage());
    }

    // 图文审核总数还包括场地名称、描述、设备名称/分享名称。
    // 单独累计 Redis 数量；中途异常时与列表保持一致，不保留半截统计。
    $textCount = 0;
    $redis = null;
    try {
        $redis = new RedisHelper();
        $redis->connect();
        $redis->selectDb(3);
        $nativeRedis = method_exists($redis, 'getNative') ? $redis->getNative() : null;

        if (!$nativeRedis) {
            $reflection = new ReflectionClass($redis);
            $property = $reflection->getProperty('redis');
            $property->setAccessible(true);
            $nativeRedis = $property->getValue($redis);
        }

        if ($nativeRedis) {
            foreach (['venue_name_audit_pool', 'venue_description_audit_pool', 'vehicle_name_audit_pool'] as $poolKey) {
                $keys = $nativeRedis->sMembers($poolKey) ?: [];
                foreach ($keys as $key) {
                    $json = $redis->get($key);
                    if (!$json) {
                        continue;
                    }
                    $item = json_decode($json, true);
                    if (is_array($item) && (($item['status'] ?? '') === 'pending')) {
                        $textCount++;
                    }
                }
            }
        }
    } catch (Throwable $e) {
        // 与 getPendingImages.php 一致：Redis 异常时仍保留有效图片数量。
        $textCount = 0;
    } finally {
        if ($redis !== null && method_exists($redis, 'close')) {
            try {
                $redis->close();
            } catch (Throwable $closeError) {
                // 关闭连接失败不改变已经完成的审核计数。
            }
        }
    }

    return $imageCount + $textCount;
}

$token = (string)($_COOKIE[AUTH_COOKIE] ?? '');
if ($token === '') {
    auth_out(1001, '未登录或会话已过期');
}

$db = new Database();
if (auth_has_column($db, 'admin_users', 'session_expires')) {
    $users = $db->query('SELECT * FROM admin_users WHERE session_token = ? AND session_expires > NOW() LIMIT 1', [$token]);
} else {
    $users = $db->query('SELECT * FROM admin_users WHERE session_token = ? LIMIT 1', [$token]);
}

$user = $users[0] ?? null;
if (!$user || empty($user['role_id'])) {
    $db->close();
    auth_clear_cookie();
    auth_out(1001, '未登录或会话已过期');
}

$roleId = (int)$user['role_id'];
$venueId = (int)($user['venue_id'] ?? 0);
$todayStart = date('Y-m-d 00:00:00');
$tomorrowStart = date('Y-m-d 00:00:00', strtotime('+1 day'));

$franchiseVenueName = $user['venue_name'] ?? '未绑定场地';
$franchiseTodayRevenue = '0.00';
$franchiseTodayOrderCount = 0;
$franchiseOnlineDevices = 0;
$franchiseTotalDevices = 0;
$franchiseVenueRows = [];
$franchiseVenueIds = [];
$franchisePromotionPreview = ['visible' => false, 'venues' => []];
$franchiseLeadSearch = ['visible' => false, 'today_total' => 0];

if (in_array($roleId, [3, 4], true)) {
    $franchiseVenueRows = venue_scope_visible_venues($db, $user);
    $franchiseVenueIds = venue_scope_ints(array_column($franchiseVenueRows, 'id'));

    if (count($franchiseVenueRows) === 1) {
        $franchiseVenueName = (string)($franchiseVenueRows[0]['venue_name'] ?? $franchiseVenueName);
    } elseif (count($franchiseVenueRows) > 1) {
        $franchiseVenueName = count($franchiseVenueRows) . ' 个场地';
    }
}

if (in_array($roleId, [3, 4], true) && $franchiseVenueIds) {
    $orderRevenueParams = [$todayStart, $tomorrowStart];
    $orderRevenueWhere = venue_scope_filter_sql('reservation_id', $franchiseVenueIds, $orderRevenueParams);
    $franchiseTodayRevenue = dashboard_scalar($db, "
        SELECT COALESCE(ROUND(SUM(payment_amount), 2), 0) AS total
        FROM orders
        WHERE end_time >= ? AND end_time < ?
          AND pays_type <> '能量'
          {$orderRevenueWhere}
    ", $orderRevenueParams, 'total', '0.00');

    $orderCountParams = [$todayStart, $tomorrowStart];
    $orderCountWhere = venue_scope_filter_sql('reservation_id', $franchiseVenueIds, $orderCountParams);
    $franchiseTodayOrderCount = dashboard_scalar($db, "
        SELECT COUNT(*) AS total
        FROM orders
        WHERE end_time >= ? AND end_time < ?
          {$orderCountWhere}
    ", $orderCountParams, 'total', 0);

    $onlineParams = [];
    $onlineWhere = venue_scope_filter_sql('bind_site', $franchiseVenueIds, $onlineParams);
    $activeVehicle = kwx_vehicle_active_sql();
    $franchiseOnlineDevices = dashboard_scalar($db, "
        SELECT COUNT(*) AS total
        FROM vehicles
        WHERE status = '在线' AND {$activeVehicle}
          {$onlineWhere}
    ", $onlineParams, 'total', 0);

    $deviceParams = [];
    $deviceWhere = venue_scope_filter_sql('bind_site', $franchiseVenueIds, $deviceParams);
    $franchiseTotalDevices = dashboard_scalar($db, "
        SELECT COUNT(*) AS total
        FROM vehicles
        WHERE {$activeVehicle}
          {$deviceWhere}
    ", $deviceParams, 'total', 0);
}

// 3/4 角色只按各自关联的 8899 场地查看推广预估。
if (in_array($roleId, [3, 4], true) && KWX_8899_PROMOTION_UI_VISIBLE && $franchiseVenueIds) {
    try {
        $franchisePromotionPreview = kwx_promotion_preview_for_venues($db, $franchiseVenueIds, $todayStart, $tomorrowStart);
        // 场地方仅开放推广收益入口；场地自身的预估今日收益保持原有角色范围。
        if ($roleId === 4 && $franchisePromotionPreview['visible']) {
            unset($franchisePromotionPreview['total_today_income']);
            foreach ($franchisePromotionPreview['venues'] as &$promotionVenue) {
                unset($promotionVenue['today_income']);
            }
            unset($promotionVenue);
        }
    } catch (Throwable $e) {
        error_log('KWX 8899 promotion preview error: ' . $e->getMessage());
    }
}

// 搜索记录中的用户，按每个关联场地分别去重后求和。
if (in_array($roleId, [3, 4], true) && $franchiseVenueIds
    && venue_scope_has_table($db, 'venue_subtitle_search_records')) {
    $leadVenues = venue_search_eligible_venues($db, $user, $franchiseVenueIds);
    if ($leadVenues) {
        [$leadWhere, $leadParams] = venue_search_record_scope($leadVenues);
        $leadRows = $db->query("
            SELECT r.venue_id, COUNT(DISTINCT r.uid) AS user_total
            FROM venue_subtitle_search_records r
            WHERE r.first_searched_at >= ? AND r.first_searched_at < ?
              AND {$leadWhere}
            GROUP BY r.venue_id
        ", array_merge([$todayStart, $tomorrowStart], $leadParams));
        if (is_array($leadRows)) {
            $franchiseLeadSearch = ['visible' => true, 'today_total' => array_sum(array_map(
                static function (array $row): int { return (int)$row['user_total']; },
                $leadRows
            ))];
        }
    }
}

// 主播后台仅展示订单原金额的 20%，不修改数据库中的订单金额。
if ($roleId === 4) {
    $franchiseTodayRevenue = round((float)$franchiseTodayRevenue * 0.8, 2);
}

$registerCount = dashboard_scalar($db, "
    SELECT COUNT(*) AS total
    FROM users
    WHERE created_at >= ? AND created_at < ?
", [$todayStart, $tomorrowStart], 'total', 0);

$activeUserCount = dashboard_scalar($db, "
    SELECT COUNT(*) AS total
    FROM users
    WHERE last_active_at >= ? AND last_active_at < ?
", [$todayStart, $tomorrowStart], 'total', 0);

$totalRecharge = dashboard_scalar($db, "
    SELECT COALESCE(ROUND(SUM(payer_total), 2), 0) AS total
    FROM RechargeOrders
    WHERE status = '支付成功'
      AND created_at >= ? AND created_at < ?
", [$todayStart, $tomorrowStart], 'total', '0.00');

$orderConsumption = dashboard_scalar($db, "
    SELECT COALESCE(ROUND(SUM(payment_amount), 2), 0) AS total
    FROM orders
    WHERE end_time >= ? AND end_time < ?
      AND pays_type <> '能量'
", [$todayStart, $tomorrowStart], 'total', '0.00');

$giftConsumption = dashboard_scalar($db, "
    SELECT COALESCE(ROUND(SUM(payment_amount) / 10 * 0.6, 2), 0) AS total
    FROM gift_orders
    WHERE send_time >= ? AND send_time < ?
      AND status = '已完成'
", [$todayStart, $tomorrowStart], 'total', '0.00');

$totalUserConsumption = number_format((float)$orderConsumption + (float)$giftConsumption, 2, '.', '');

$dollRevenueToday = dashboard_scalar($db, "
    SELECT COALESCE(ROUND(SUM(payment_amount), 2), 0) AS total
    FROM orders
    WHERE reservation_id = 60
      AND end_time >= ? AND end_time < ?
      AND TRIM(pays_type) = '余额'
      AND TRIM(note) = '娃娃机抓取扣费'
", [$todayStart, $tomorrowStart], 'total', '0.00');

$appleGoldRevenue = dashboard_scalar($db, "
    SELECT COALESCE(ROUND(SUM(p.price), 2), 0) AS total
    FROM apple_iap_orders a
    INNER JOIN iap_gold_products p ON a.product_id = p.product_id
    WHERE a.order_status = 'success'
      AND a.verify_status = 1
      AND COALESCE(a.purchase_date, a.created_at) >= CURDATE()
      AND COALESCE(a.purchase_date, a.created_at) < CURDATE() + INTERVAL 1 DAY
", [], 'total', '0.00');

$appleGoldCount = dashboard_scalar($db, "
    SELECT COUNT(*) AS total
    FROM apple_iap_orders a
    INNER JOIN iap_gold_products p ON a.product_id = p.product_id
    WHERE a.order_status = 'success'
      AND a.verify_status = 1
      AND COALESCE(a.purchase_date, a.created_at) >= CURDATE()
      AND COALESCE(a.purchase_date, a.created_at) < CURDATE() + INTERVAL 1 DAY
", [], 'total', 0);

$androidGoldRevenue = dashboard_scalar($db, "
    SELECT COALESCE(ROUND(SUM(CAST(payer_total AS DECIMAL(10,2))), 2), 0) AS total
    FROM RechargeOrders
    WHERE order_number LIKE '%GO%'
      AND status = '支付成功'
      AND created_at >= CURDATE()
      AND created_at < CURDATE() + INTERVAL 1 DAY
", [], 'total', '0.00');

$androidGoldCount = dashboard_scalar($db, "
    SELECT COUNT(*) AS total
    FROM RechargeOrders
    WHERE order_number LIKE '%GO%'
      AND status = '支付成功'
      AND created_at >= CURDATE()
      AND created_at < CURDATE() + INTERVAL 1 DAY
", [], 'total', 0);

$reportParams = [];
if (in_array($roleId, [1, 2], true)) {
    $reportSql = "
        SELECT (
            SELECT COUNT(*) FROM Reports WHERE status IN ('未处理', '处理中')
        ) + (
            SELECT COUNT(*) FROM voice_reports WHERE status IN ('未处理', '处理中')
        ) AS total
    ";
} else {
    if ($roleId === 3 && $franchiseVenueIds) {
        $reportParams = [];
        $reportDeviceWhere = venue_scope_filter_sql('v.bind_site', $franchiseVenueIds, $reportParams);
        $reportVoiceWhere = venue_scope_filter_sql('handler_uid', $franchiseVenueIds, $reportParams);
        $reportSql = "
            SELECT (
                SELECT COUNT(*)
                FROM Reports r
                INNER JOIN vehicles v ON v.serial_number = r.device_id
                WHERE r.status IN ('未处理', '处理中')
                  {$reportDeviceWhere}
            ) + (
                SELECT COUNT(*)
                FROM voice_reports
                WHERE report_type = 0
                  AND status IN ('未处理', '处理中')
                  {$reportVoiceWhere}
            ) AS total
        ";
    } else {
    $reportSql = "
        SELECT (
            SELECT COUNT(*)
            FROM Reports r
            INNER JOIN vehicles v ON v.serial_number = r.device_id
            WHERE v.bind_site = ? AND r.status IN ('未处理', '处理中')
        ) + (
            SELECT COUNT(*)
            FROM voice_reports
            WHERE report_type = 0 AND handler_uid = ? AND status IN ('未处理', '处理中')
        ) AS total
    ";
    $reportParams = [$venueId, $venueId];
    }
}
$reportCount = dashboard_scalar($db, $reportSql, $reportParams, 'total', 0);

// 提现待办数量必须与提现审批列表保持一致：
// 仅统计未打款且仍处于待处理/已处理状态的申请，排除已取消、已驳回记录。
if (in_array($roleId, [1, 2], true)) {
    $withdrawCount = dashboard_scalar($db, "
        SELECT COUNT(*) AS total
        FROM withdrawal_requests
        WHERE payout_status = 0
          AND application_status IN (0, 1)
    ", [], 'total', 0);
} else {
    if ($roleId === 3 && $franchiseVenueIds) {
        $withdrawParams = [];
        $withdrawWhere = venue_scope_filter_sql('venue_id', $franchiseVenueIds, $withdrawParams);
        $withdrawCount = dashboard_scalar($db, "
            SELECT COUNT(*) AS total
            FROM withdrawal_requests
            WHERE payout_status = 0
              AND application_status IN (0, 1)
              {$withdrawWhere}
        ", $withdrawParams, 'total', 0);
    } else {
        $withdrawCount = dashboard_scalar($db, "
        SELECT COUNT(*) AS total
        FROM withdrawal_requests
        WHERE payout_status = 0
          AND application_status IN (0, 1)
          AND venue_id = ?
        ", [$venueId], 'total', 0);
    }
}

$appealCount = dashboard_scalar($db, "
    SELECT COUNT(*) AS total
    FROM order_appeals
    WHERE status = 0
", [], 'total', 0);

$franchiseCount = 0;
if (in_array($roleId, [1, 2], true)) {
    $franchiseCount = dashboard_scalar($db, "
        SELECT COUNT(*) AS total
        FROM contact_form_submissions
        WHERE status = '未处理'
    ", [], 'total', 0);
}

$pendingImages = in_array($roleId, [1, 2], true) ? dashboard_count_pending_images($db, $token) : 0;

$db->close();

$quickActions = [
    ['title' => '设备管理', 'group' => 'device', 'jump' => '/iframe/link/deviceMgt', 'badge' => 0, 'roles' => [1, 2]],
    ['title' => '场地管理', 'group' => 'map', 'jump' => '/iframe/link/VenuesManagement', 'badge' => 0, 'roles' => [1, 2]],
    ['title' => '用户管理', 'group' => 'user', 'jump' => '/iframe/link/Balancerecharge', 'badge' => 0, 'roles' => [1, 2]],
    ['title' => '订单查询', 'group' => 'order', 'jump' => '/iframe/link/AdminDrivingOrders', 'badge' => 0, 'roles' => [1, 2]],
    ['title' => '消费查询', 'group' => 'finance', 'jump' => '/iframe/link/Comsumquery_v2', 'badge' => 0, 'roles' => [1, 2]],
 
    ['title' => '专区管理', 'group' => 'venue', 'jump' => '/iframe/link/zonemgt', 'badge' => 0, 'roles' => [1, 2]],
    ['title' => '消息管理', 'group' => 'ops', 'jump' => '/iframe/link/MessageMgmt', 'badge' => 0, 'roles' => [1, 2]],
    ['title' => '资费商品', 'group' => 'file', 'jump' => '/iframe/link/pricing_options', 'badge' => 0, 'roles' => [1, 2]],
    ['title' => '数据面板', 'group' => 'chart', 'jump' => '/iframe/link/kb', 'badge' => 0, 'roles' => [1, 2]],
    // 摄像管理 业绩排行 投诉处理 违规查询 
];

$quickActions = array_values(array_filter($quickActions, function ($item) use ($roleId) {
    return in_array($roleId, $item['roles'], true);
}));

auth_out(0, 'ok', [
    'role_id' => $roleId,
    'venue_name' => $user['venue_name'] ?? '酷玩星工作台',
    'metrics' => [
        'registerCount' => (int)$registerCount,
        'activeUserCount' => (int)$activeUserCount,
        'totalRecharge' => (float)$totalRecharge,
        'totalUserConsumption' => (float)$totalUserConsumption,
        'dollRevenueToday' => (float)$dollRevenueToday,
        'todayGoldRechargeRevenue' => (float)$appleGoldRevenue + (float)$androidGoldRevenue,
        'goldRechargeOrderCount' => (int)$appleGoldCount + (int)$androidGoldCount,
        'franchiseVenueCount' => count($franchiseVenueIds),
        'franchiseTodayRevenue' => (float)$franchiseTodayRevenue,
        'franchiseTodayOrderCount' => (int)$franchiseTodayOrderCount,
        'franchiseOnlineDevices' => (int)$franchiseOnlineDevices,
        'franchiseTotalDevices' => (int)$franchiseTotalDevices,
    ],
    'todos' => [
        'appealCount' => (int)$appealCount,
        'reportCount' => (int)$reportCount,
        'withdrawCount' => (int)$withdrawCount,
        'pendingImages' => (int)$pendingImages,
        'franchiseCount' => (int)$franchiseCount,
    ],
    'quickActions' => $quickActions,
    'franchise' => [
        'venue_id' => $franchiseVenueIds[0] ?? $venueId,
        'venue_name' => $franchiseVenueName,
        'venues' => $franchiseVenueRows,
        'promotion_preview' => $franchisePromotionPreview,
        'lead_search' => $franchiseLeadSearch,
        'notices' => [
            ['title' => '运营提醒', 'content' => '请保持车辆电量、网络与视频画面稳定，避免影响玩家远程驾驶体验。', 'date' => date('Y-m-d')],
            ['title' => '结算提示', 'content' => '今日收益按场地订单实时汇总，最终结算以财务审核后的账单为准。', 'date' => date('Y-m-d')],
        ],
    ],
]);
