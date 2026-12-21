<?php
declare(strict_types=1);
require_once __DIR__ . '/../auth/_common.php';
require_once __DIR__ . '/../lib/vehicle_deletion.php';
require_once __DIR__ . '/../lib/mcn_scope.php';

function roomRequest(array $app, string $action, string $params, float $deadline): array
{
    if (microtime(true) >= $deadline) return ['error'=>'本轮查询超时'];
    $data = roomAttempt($app, $action, $params);
    if (empty($data['limited'])) return $data;
    if (microtime(true) + 1.2 >= $deadline) return ['error'=>'接口限流，本轮时间不足'];
    usleep(1200000);
    $data = roomAttempt($app, $action, $params);
    if (!empty($data['limited'])) $data['error'] .= '，重试仍受限';
    return $data;
}

function roomAttempt(array $app, string $action, string $params): array
{
    $nonce = bin2hex(random_bytes(8));
    $now = time();
    $query = http_build_query([
        'Action' => $action, 'AppId' => $app['app_id'],
        'Timestamp' => $now, 'SignatureNonce' => $nonce, 'SignatureVersion' => '2.0',
        'Signature' => md5($app['app_id'] . $nonce . $app['server_secret'] . $now),
    ]);
    $ch = curl_init('https://rtc-api.zego.im/?' . $query . $params);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => 4]);
    $data = json_decode((string)curl_exec($ch), true);
    $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $errno = curl_errno($ch);
    curl_close($ch);
    if ($errno) return ['error'=>$errno === CURLE_OPERATION_TIMEDOUT ? 'ZEGO 请求超时' : 'ZEGO 连接失败'];
    $code = (int)($data['Code'] ?? -1);
    if ($http === 429 || in_array($code, [206,207], true)) {
        return ['limited'=>true, 'error'=>$code === 207 ? '房间限流' : '接口限流'];
    }
    if ($http !== 200) return ['error'=>'ZEGO HTTP ' . $http];
    if ($code === -1) return ['error'=>'ZEGO 响应异常'];
    if ($code !== 0) return ['error'=>'ZEGO 错误码 ' . $code];
    return $data;
}

function roomBatch(array $app, array $rooms, float $deadline): array
{
    $params = '';
    foreach ($rooms as $room) {
        $params .= '&RoomId%5B%5D=' . rawurlencode((string)$room);
    }
    $data = roomRequest($app, 'DescribeUserNum', $params, $deadline);
    $result = array_fill_keys($rooms, $data['error'] ?? '未返回房间人数');
    foreach ($data['Data']['UserCountList'] ?? [] as $item) {
        if (isset($item['RoomId']) && is_int($item['UserCount'] ?? null) && $item['UserCount'] >= 0) {
            $result[$item['RoomId']] = $item['UserCount'];
        }
    }
    return $result;
}

// null is reserved for platform staff. An empty venue list grants no access.
function roomVenueScope(Database $db, array $user, array &$venues = []): ?array
{
    if (venue_scope_is_platform_admin($user)) return null;
    if ((int)$user['role_id'] !== 3) auth_out(1003, '无查看权限');
    $context = kwx_mcn_user_context($db, $user);
    if (!$context) auth_out(1003, '机构已停用或未绑定场地');
    foreach ($context['mcn_venues'] ?? [] as $venue) {
        $venues[] = ['id'=>(string)$venue['id'], 'name'=>$venue['venue_name']];
    }
    $ids = isset($context['mcn_id'])
        ? venue_scope_ints(array_column($context['mcn_venues'], 'id'))
        : venue_scope_user_ids($db, $context);
    sort($ids, SORT_NUMERIC);
    return $ids;
}

function roomSnapshot(Database $db, ?array $scope): array
{
    $apps = array_column(require __DIR__ . '/../lib/zego_apps.php', null, 'app_id');
    $params = [];
    $filter = $scope === null ? '' : venue_scope_filter_sql('v.bind_site', $scope, $params);
    $devices = $db->query("SELECT v.name, v.serial_number, v.status, s.id venue_id, s.venue_name, s.zego_appid,
        v.image_device_serial front, f.room_id front_room, f.rtc_user_id front_rtc,
        v.bk_image_device_serial rear, b.room_id rear_room, b.rtc_user_id rear_rtc
        FROM vehicles v
        LEFT JOIN venues s ON CAST(s.id AS CHAR)=v.bind_site
        LEFT JOIN device_information f ON CAST(f.id AS CHAR)=v.image_device_serial
        LEFT JOIN device_information b ON CAST(b.id AS CHAR)=v.bk_image_device_serial
        WHERE v.status IN ('在线','占有') AND " . kwx_vehicle_active_sql('v') . $filter, $params);
    if (!is_array($devices)) throw new RuntimeException('Device query failed');
    $groups = $rows = $cameras = [];
    foreach ($devices as $v) {
        $app = (string)$v['zego_appid'];
        foreach (['front'=>'前置','rear'=>'后置'] as $side=>$label) {
            $camera = trim((string)$v[$side]);
            if ($camera === '0') $camera = '';
            if ($side === 'rear' && !$camera) continue;
            $room = trim((string)$v[$side . '_room']);
            $error = !$camera ? '未绑摄像头' : ($room === '' ? '未绑房间' : (!isset($apps[$app]) ? '应用未配置' : ''));
            if (!$error) $groups[$app][$room] = true;
            $rtc = trim((string)$v[$side . '_rtc']);
            if (!$error && $rtc !== '') $cameras[$app][$room][$rtc] = true;
            $rows[] = ['name'=>$v['name'], 'sn'=>$v['serial_number'], 'status'=>$v['status'],
                'venueId'=>(string)$v['venue_id'], 'venue'=>$v['venue_name'], 'side'=>$label, 'camera'=>$camera, 'room'=>$room,
                'app'=>$app, 'error'=>$error, 'count'=>null];
        }
    }
    $counts = [];
    $deadline = microtime(true) + 20;
    foreach ($groups as $app=>$rooms) {
        $counts[$app] = [];
        foreach (array_chunk(array_keys($rooms), 10) as $batch) {
            if (microtime(true) > $deadline) break 2;
            $counts[$app] += roomBatch($apps[$app], $batch, $deadline);
            usleep(110000);
        }
    }
    $snapshot = roomAudience($rows, $counts);
    checkRoomOrders($db, $snapshot['rows'], $apps, $cameras, $deadline);
    return $snapshot + ['devices'=>count($devices), 'time'=>date('H:i:s'), 'platform'=>$scope === null];
}

function singleViewer(array $response, array $cameras): array
{
    if (isset($response['error'])) return $response;
    $members = $response['Data']['UserList'] ?? null;
    if (!is_array($members)) return ['error'=>'未返回成员列表'];
    // The count and member list are separate snapshots. Never guess after a join or leave.
    if (count($members) !== 2) return ['error'=>'房间人数已变化'];
    $viewers = [];
    foreach ($members as $member) {
        $id = (string)($member['UserId'] ?? '');
        if ($id === '') return ['error'=>'成员 ID 缺失'];
        if (!isset($cameras[$id])) $viewers[] = $member;
    }
    if (count($viewers) !== 1) return ['error'=>'摄像头账号不匹配'];
    return ['uid'=>(string)$viewers[0]['UserId'], 'name'=>$viewers[0]['UserName'] ?? ''];
}

function checkRoomOrders(Database $db, array &$rows, array $apps, array $cameras, float $deadline): void
{
    $serials = [];
    foreach ($rows as $row) {
        if ($row['count'] === 1 && trim((string)$row['sn']) !== '') $serials[] = $row['sn'];
    }
    $orders = false;
    if ($serials) {
        $slots = implode(',', array_fill(0, count($serials), '?'));
        $orders = $db->query("SELECT DISTINCT serial_number FROM orders
            WHERE end_time IS NULL AND status IN ('正在驾驶','进行中') AND serial_number IN ($slots)", $serials);
    }
    $active = is_array($orders) ? array_fill_keys(array_column($orders, 'serial_number'), true) : [];
    $viewers = [];
    foreach ($rows as &$row) {
        if ($row['count'] !== 1) continue;
        if (!is_array($orders) || trim((string)$row['sn']) === '') {
            $row['order'] = 'unknown';
            $row['reason'] = trim((string)$row['sn']) === '' ? '设备序列号缺失' : '设备订单查询异常';
            continue;
        }
        if (isset($active[$row['sn']])) {
            $row['order'] = 'active';
            continue;
        }
        $row['order'] = 'unknown';
        $app = $row['app'];
        $room = $row['room'];
        $key = $app . '/' . $room;
        if (!array_key_exists($key, $viewers)) {
            $viewers[$key] = ['error'=>'摄像头账号未配置'];
            if (isset($cameras[$app][$room])) {
                $response = roomRequest($apps[$app], 'DescribeUserList', '&RoomId=' . rawurlencode($room), $deadline);
                $viewers[$key] = singleViewer($response, $cameras[$app][$room]);
            }
        }
        $viewer = $viewers[$key];
        if (isset($viewer['error'])) {
            $row['reason'] = $viewer['error'];
            continue;
        }
        $uid = $viewer['uid'];
        if (!ctype_digit($uid)) {
            $row['reason'] = '用户 UID 无法识别';
            continue;
        }
        // 换车后订单保留开单车辆序列号，按房间用户和当前车辆所在场地复核。
        $check = $db->query("SELECT u.nickname, EXISTS (
            SELECT 1 FROM orders o WHERE o.uid = u.uid AND o.reservation_id = v.bind_site
            AND o.end_time IS NULL AND o.status IN ('正在驾驶','进行中')
        ) AS consuming
        FROM vehicles v JOIN users u ON u.uid = ?
        WHERE v.serial_number = ? LIMIT 1", [$uid, $row['sn']]);
        if (empty($check)) {
            $row['reason'] = is_array($check) ? '用户或设备未匹配' : '场地订单查询异常';
            continue;
        }
        if ($check[0]['consuming']) {
            $row['order'] = 'active';
            continue;
        }
        $row['order'] = 'missing';
        $row['viewerUid'] = $uid;
        $row['nickname'] = trim((string)$check[0]['nickname']) ?: trim((string)$viewer['name']);
    }
}

function roomAudience(array $rows, array $counts): array
{
    $audience = [];
    $partial = false;
    foreach ($rows as &$row) {
        $raw = $counts[$row['app']][$row['room']] ?? null;
        if ($row['error'] || !is_int($raw)) {
            $partial = true;
            if (!$row['error']) $row['error'] = $raw ?? '本轮查询超时';
            continue;
        }
        $row['count'] = max(0, $raw - 1);
        $audience[$row['app'].'/'.$row['room']] = $row['count'];
    }
    return ['rows'=>$rows, 'totalOnline'=>($partial && !$audience) ? null : array_sum($audience),
        'partial'=>$partial];
}

function kickUnpaidViewer(Database $db, array $target, int $admin, ?array $scope, ?array &$preview = null): string
{
    $apps = array_column(require __DIR__ . '/../lib/zego_apps.php', null, 'app_id');
    $app = $target['app'];
    $room = $target['room'];
    if (!isset($apps[$app])) return '应用无效';

    // Only accept a unique live binding. Never trust the camera identity from the browser.
    $bindings = $db->query("SELECT v.serial_number, v.driver_id, v.bind_site, d.id, d.rtc_user_id
        FROM device_information d
        JOIN vehicles v ON CAST(d.id AS CHAR) IN (v.image_device_serial, v.bk_image_device_serial)
        JOIN venues s ON CAST(s.id AS CHAR)=v.bind_site
        WHERE s.zego_appid=? AND d.room_id=? AND v.status IN ('在线','占有')
        AND " . kwx_vehicle_active_sql('v'), [$app, $room]);
    if ($scope !== null && (!$bindings || count($bindings) !== 1 ||
        !in_array((int)$bindings[0]['bind_site'], $scope, true))) return '设备不在当前账号可操作范围';
    if (!$bindings || count($bindings) !== 1) return '房间绑定不唯一或设备已离线';
    $binding = $bindings[0];
    $rtc = trim((string)$binding['rtc_user_id']);
    if ($rtc === '' || (string)$binding['id'] !== $target['camera']
        || (string)$binding['serial_number'] !== $target['sn']) return '摄像头或设备信息不匹配';

    $response = roomRequest($apps[$app], 'DescribeUserList', '&RoomId=' . rawurlencode($room), microtime(true)+12);
    $viewer = singleViewer($response, [$rtc=>true]);
    if (isset($viewer['error'])) return '未踢出，' . $viewer['error'];
    $uid = $viewer['uid'];
    if ($preview === null && $uid !== ($target['viewerUid'] ?? null)) return '房间用户已变化，已取消踢出';
    // A ZEGO ID may be alphanumeric. Never coerce it to a numeric platform UID.
    $latest = $db->query("SELECT 1 FROM orders WHERE end_time IS NULL
        AND status IN ('正在驾驶','进行中') AND (serial_number = ? OR uid IN (?, ?)) LIMIT 1",
        [$target['sn'], ctype_digit($uid) ? $uid : null, $binding['driver_id'] ?? null]);
    if (!is_array($latest)) return '订单复核失败，已取消踢出';
    if ($latest) return '设备或用户已有进行中订单，已取消踢出';
    if ($preview !== null) {
        $user = ctype_digit($uid) ? $db->query('SELECT nickname FROM users WHERE uid=? LIMIT 1', [$uid]) : [];
        $preview = ['viewerUid'=>$uid, 'nickname'=>$user[0]['nickname'] ?? $viewer['name'], 'matched'=>!empty($user)];
        return '';
    }

    // Do not replay a destructive request when the response is uncertain.
    $result = roomAttempt($apps[$app], 'KickoutUser',
        '&RoomId=' . rawurlencode($room) . '&UserId%5B%5D=' . rawurlencode($uid));
    error_log('room_kick ' . json_encode([$admin, $app, $room, $uid, $result['RequestId'] ?? '', $result['Code'] ?? -1]));
    return ($result['Code'] ?? null) === 0 ? '' : ($result['error'] ?? '踢出结果未确认，请刷新');
}

auth_json_headers();
auth_handle_options();
$token = (string)($_COOKIE[AUTH_COOKIE] ?? '');
if (!$token) auth_out(1001, '请先登录');
try {
    $db = new Database();
    $expiry = auth_has_column($db,'admin_users','session_expires') ? ' AND session_expires > NOW()' : '';
    $users = $db->query('SELECT * FROM admin_users WHERE session_token = ?' . $expiry . ' LIMIT 1', [$token]);
    if (!$users) auth_out(1001, '登录已过期');
    $venues = [];
    $scope = roomVenueScope($db, $users[0], $venues);
    $helper = auth_redis();
    $redis = $helper ? $helper->getNative() : null;
    $key = 'kwx:device:room_counts:v8:' . ($scope === null ? 'platform' : 'venues:' . implode(',', $scope));
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $action = $_SERVER['HTTP_X_ROOM_ACTION'] ?? '';
        if (!in_array($action, ['preview','kick'], true)
            || ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? 'same-origin') !== 'same-origin') {
            auth_out(1003, '请求来源无效');
        }
        $target = json_decode(file_get_contents('php://input'), true);
        $fields = ['app','room','sn','camera'];
        if ($action === 'kick') $fields[] = 'viewerUid';
        foreach ($fields as $field) {
            if (!is_string($target[$field] ?? null) || trim($target[$field]) === '') auth_out(1002, '参数不完整');
        }
        if ($action === 'preview') {
            $preview = [];
            $error = kickUnpaidViewer($db, $target, (int)$users[0]['id'], $scope, $preview);
            auth_out($error === '' ? 0 : 1006, $error ?: 'ok', $preview);
        }
        if (!$redis || !$redis->set($key.':lock', '1', ['nx','ex'=>26])) auth_out(1004, '暂时无法操作，请稍后再试');
        try {
            $error = kickUnpaidViewer($db, $target, (int)$users[0]['id'], $scope);
            $redis->del($key);
        } finally {
            $redis->del($key.':lock');
        }
        auth_out($error === '' ? 0 : 1006, $error ?: '已踢出用户');
    }
    if ($redis) {
        $cached = $redis->get($key);
        if ($cached) auth_out(0, 'ok', ['venues'=>$venues] + json_decode($cached, true));
        if (!$redis->set($key.':lock', '1', ['nx','ex'=>26])) auth_out(1004,'正在更新，请稍后刷新');
    }
    try {
        $data = roomSnapshot($db, $scope);
        if ($redis) $redis->setex($key, 10, json_encode($data));
    } finally {
        if ($redis) $redis->del($key.':lock');
    }
    auth_out(0, 'ok', ['venues'=>$venues] + $data);
} catch (Throwable $e) {
    error_log('room_counts ' . get_class($e) . ' line ' . $e->getLine());
    auth_out(1005, '暂时无法读取房间数据，请稍后刷新');
}
