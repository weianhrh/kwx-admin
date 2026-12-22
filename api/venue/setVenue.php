<?php
// /api/venue/setVenue.php
header('Content-Type: application/json; charset=utf-8');
require_once '../Database.php';
require_once '../lib/venue_scope.php';
require_once '../RedisHelper.php';
require_once './_venue_locks.php';
require_once __DIR__ . '/_description_review.php';
require_once __DIR__ . '/_venue_code_uniqueness.php';

$locks    = new VenueLocks();
$database = new Database();
$redis    = new RedisHelper();
$redis->connect();
$redis->selectDb(3);

// ========== 公共函数 ==========
function loadSensitiveWords($filePath = '../sensitive_words.json') {
    return file_exists($filePath) ? json_decode(file_get_contents($filePath), true) : [];
}
function containsSensitiveWords($text, $words) {
    foreach ($words as $word) {
        if (mb_strpos((string)$text, $word) !== false) {
            return ['pass' => false, 'msg' => "包含敏感词：$word"];
        }
    }
    return ['pass' => true];
}
function getZegoVenueConfig($appId) {
    $configs = ['1847604878', '141962251'];
    $appId = trim((string)$appId);
    return in_array($appId, $configs, true) ? $appId : null;
}
// ================== 直播封禁（Redis TTL）==================
// key: live:ban:venue:{venue_id}
function liveBanKey($venue_id) {
    return "live:ban:venue:" . intval($venue_id);
}

// 读取封禁状态（给本接口内部用；前端建议走单独 getLiveBanStatus.php）
function getLiveBanStatus($redis, $venue_id) {
    $key = liveBanKey($venue_id);
    $ttl = $redis->ttl($key); // -2 不存在，-1 永不过期，其它为秒
    if ($ttl === null) $ttl = -2;

    $payload = $redis->get($key);
    $data = $payload ? json_decode($payload, true) : null;

    return [
        'banned' => ($ttl > 0),
        'ttl'    => $ttl,
        'data'   => $data
    ];
}

// ========== 登录校验 ==========
$session_token = $_COOKIE['session_token'] ?? null;
if (!is_string($session_token) || $session_token === '') {
    echo json_encode(['code' => 1001, 'msg' => '无有效认证信息，请登录', 'data' => []], JSON_UNESCAPED_UNICODE);
    exit;
}

$data = json_decode(file_get_contents('php://input'), true);
$data = is_array($data) ? $data : [];
$quickStatusChange = array_key_exists('expected_venue_status', $data);
$energyGiftRatioChange = array_key_exists('energy_gift_ratio', $data);
$showVoiceGiftChange = array_key_exists('show_voice_gift', $data);
$venueStatusNumberChange = array_key_exists('venue_status_num', $data);

if ($quickStatusChange) {
    require_once __DIR__ . '/../auth/_common.php';

    $quickStatuses = ['营业中', '休息中'];
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
        || stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0
        || count($data) !== 3
        || !isset($data['id'])
        || !in_array($data['expected_venue_status'], $quickStatuses, true)
        || !in_array($data['venue_status'] ?? null, $quickStatuses, true)
        || $data['expected_venue_status'] === $data['venue_status']) {
        auth_out(1006, '无效的营业状态切换请求');
    }
}

// 允许部分更新，不强制要求一定带 venue_name
$sql  = "SELECT id, uid, role_id, venue_id FROM admin_users WHERE session_token = ?";
if (($quickStatusChange || $energyGiftRatioChange || $showVoiceGiftChange || $venueStatusNumberChange) && venue_scope_has_column($database, 'admin_users', 'session_expires')) {
    $sql .= ' AND session_expires > NOW()';
}
$user = $database->query($sql, [$session_token]);
if (!$user) {
    echo json_encode(['code' => 1001, 'msg' => '用户未登录或不存在', 'data' => []], JSON_UNESCAPED_UNICODE);
    $database->close();
    exit;
}

$role_id      = (int)$user[0]['role_id'];
$venue_id     = $data['id'] ?? $user[0]['venue_id'];
$operator_uid = (int)$user[0]['uid'];

if ($quickStatusChange) {
    if ($role_id !== 3) {
        auth_out(1003, '仅加盟商可快捷切换营业状态');
    }
    if (!kwx_mcn_user_context($database, $user[0])) {
        auth_out(1003, '当前机构账号不可用，请联系平台管理员');
    }
}

// 场地赠送比例的修改必须显式指定场地，防止多场地账号误写默认场地。
if (($energyGiftRatioChange || $showVoiceGiftChange) && (!isset($data['id']) || (!is_int($data['id'])
    && !(is_string($data['id']) && ctype_digit($data['id']))))) {
    echo json_encode(['code' => 1002, 'msg' => '缺少场地ID', 'data' => []], JSON_UNESCAPED_UNICODE);
    exit;
}

$venue_id = filter_var($venue_id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$venue_id) {
    echo json_encode(['code' => 1002, 'msg' => '缺少场地ID', 'data' => []], JSON_UNESCAPED_UNICODE);
    exit;
}
if (!venue_scope_can_access($database, $user[0], (int)$venue_id)) {
    echo json_encode(['code' => 1003, 'msg' => '权限不足，无法修改该场地', 'data' => []], JSON_UNESCAPED_UNICODE);
    exit;
}

// 在审核、封禁等可能产生副作用的逻辑前校验比例。
if ($energyGiftRatioChange) {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
        || stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) {
        echo json_encode(['code' => 1006, 'msg' => '请通过 POST JSON 请求修改能量赠送比例', 'data' => []], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (!in_array($role_id, [1, 2, 3], true)
        || ($role_id === 3 && !kwx_mcn_user_context($database, $user[0]))) {
        echo json_encode(['code' => 1003, 'msg' => '无权修改场地能量赠送比例', 'data' => []], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $rawRatio = $data['energy_gift_ratio'];
    if ((!is_int($rawRatio) && !(is_string($rawRatio) && preg_match('/^(?:0|[1-9][0-9]{0,2})$/D', $rawRatio)))
        || (int)$rawRatio < 0 || (int)$rawRatio > 100) {
        echo json_encode(['code' => 1006, 'msg' => '能量赠送比例必须是0～100的整数', 'data' => []], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (!venue_scope_has_column($database, 'venues', 'energy_gift_ratio')) {
        echo json_encode(['code' => 1006, 'msg' => '数据库尚未配置场地能量赠送比例字段，请联系管理员', 'data' => []], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $data['energy_gift_ratio'] = (int)$rawRatio;
}

// 礼物入口开关只允许平台管理员主动提交；在任何可能产生副作用的修改前校验。
if ($showVoiceGiftChange) {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
        || stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) {
        echo json_encode(['code' => 1006, 'msg' => '请通过 POST JSON 请求修改语音房礼物按钮', 'data' => []], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (!in_array($role_id, [1, 2], true)) {
        echo json_encode(['code' => 1003, 'msg' => '仅管理员可修改语音房礼物按钮', 'data' => []], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (!in_array($data['show_voice_gift'], [0, 1, '0', '1'], true)) {
        echo json_encode(['code' => 1006, 'msg' => '语音房礼物按钮仅允许 0(隐藏) 或 1(显示)', 'data' => []], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (!venue_scope_has_column($database, 'venues', 'show_voice_gift')) {
        echo json_encode(['code' => 1006, 'msg' => '数据库尚未配置语音房礼物按钮字段，请联系管理员', 'data' => []], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $data['show_voice_gift'] = (int)$data['show_voice_gift'];
}

$venue_status_num = null;
if ($venueStatusNumberChange) {
    if (!in_array($role_id, [1, 2], true)) {
        echo json_encode(['code' => 1012, 'msg' => '仅 role_id=1 或 2 可修改 venue_status_num', 'data' => []], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (!in_array($data['venue_status_num'], [0, 2, '0', '2'], true)) {
        echo json_encode(['code' => 1013, 'msg' => 'venue_status_num 仅允许 0(关闭) 或 2(语音房)', 'data' => []], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $venue_status_num = (int)$data['venue_status_num'];
    // 手动关播或违规处罚期间不允许借旧字段重新开启语音房。
    if ($venue_status_num === 2) {
        $roomState = $database->query('SELECT is_voice_room_banned FROM venues WHERE id = ?', [$venue_id]);
        if (!$roomState || (int)($roomState[0]['is_voice_room_banned'] ?? 0) !== 0) {
            echo json_encode(['code' => 409, 'msg' => '语音房当前已关播或处于处罚中，请先解除限制', 'data' => []], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }
}

$voiceRoomBgUrl = null;
if (array_key_exists('voice_room_bg_url', $data)) {
    require_once __DIR__ . '/_voice_room_bg_review.php';

    try {
        $backgroundEditor = kwx_voice_bg_user($database, $session_token);
    } catch (Throwable $e) {
        error_log('setVenue voice room background authorization failed: ' . $e->getMessage());
        echo json_encode(['code' => 1500, 'msg' => '暂时无法校验语音房背景图编辑权限'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (!$backgroundEditor || !kwx_voice_bg_can_direct($backgroundEditor)) {
        echo json_encode(['code' => 1014, 'msg' => '当前账号须在场地管理提交语音房背景图审核'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $voiceRoomBgUrl = is_string($data['voice_room_bg_url']) ? trim($data['voice_room_bg_url']) : null;
    if ($voiceRoomBgUrl === null || mb_strlen($voiceRoomBgUrl, 'UTF-8') > 255
        || ($voiceRoomBgUrl !== '' && (
            !preg_match('~^https?://~i', $voiceRoomBgUrl)
            || !parse_url($voiceRoomBgUrl, PHP_URL_HOST)
            || preg_match('/[\x00-\x20\x7f]/', $voiceRoomBgUrl)
            || strpos($voiceRoomBgUrl, '\\') !== false
        ))) {
        echo json_encode(['code' => 1006, 'msg' => '请输入有效的 HTTP 或 HTTPS 图片链接，最多 255 个字符'], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

if (array_key_exists('venue_description', $data)) {
    if (!in_array($role_id, [1, 2, 3, 4], true) || !is_string($data['venue_description'])) {
        descReviewReply(1003, '无权修改描述或描述格式无效');
    }
    lockVenueDescription($database, (int)$venue_id);
}

// 新/改编码与新增场地共用连接级锁，必须在读取旧值之前取得锁。
$venueCodeFields = kwxVenueCodeRules();
$venueCodeRequested = false;
$venueCodeLockHeld = false;
$venueCodeChanges = [];
foreach ($venueCodeFields as $field => $rule) {
    if (!array_key_exists($field, $data)) {
        continue;
    }
    $venueCodeRequested = true;
    if (!in_array($role_id, [1, 2, 3], true)) {
        kwxVenueCodeReply(1003, '权限不足，仅 role_id=1/2/3 可修改' . $rule['label'], $field);
    }
    if (!is_string($data[$field]) && !is_int($data[$field]) && $data[$field] !== null) {
        kwxVenueCodeReply($rule['format_code'], $rule['label'] . '必须是4位纯数字', $field);
    }
}
if ($venueCodeRequested) {
    try {
        kwxVenueCodeAcquire($database);
        $venueCodeLockHeld = true;
    } catch (KwxVenueCodeBusyException $e) {
        kwxVenueCodeReply(409, '其他场地编码正在保存，请稍后重试');
    } catch (Throwable $e) {
        error_log('KWX venue code lock unavailable');
        kwxVenueCodeReply(1500, '暂时无法校验场地编码，请稍后重试');
    }
}

// ========== 获取原始信息 ==========
$venueInfo = $database->query("
    SELECT id, is_banned, venue_name, venue_subtitle, venue_unique_subtitle, venue_description, start_time, venue_status, live_stream_url, show_live_stream, income_30d_lock
    FROM venues WHERE id = ?
", [$venue_id]);

if (!$venueInfo) {
    echo json_encode(['code' => 1004, 'msg' => '未找到场地信息', 'data' => []], JSON_UNESCAPED_UNICODE);
    exit;
}
if ((int)$venueInfo[0]['is_banned'] === 1) {
    echo json_encode(['code' => 1005, 'msg' => '该场地已被封禁，无法修改', 'data' => []], JSON_UNESCAPED_UNICODE);
    exit;
}

// 在名称审核、直播封禁等可能产生副作用前完成查重。
// 只查其他场地；同一场地的两编号允许相同。不改动的历史冲突、空值或未规范值原样保留。
if ($venueCodeRequested) {
    try {
        $plan = kwxVenueCodePrepareChanges($database, $venueInfo[0], $data, (int)$venue_id);
    } catch (Throwable $e) {
        kwxVenueCodeRelease($database);
        $venueCodeLockHeld = false;
        error_log('KWX venue code duplicate check failed');
        kwxVenueCodeReply(1500, '暂时无法校验场地编码，请稍后重试');
    }
    if ($plan['error'] !== null) {
        $error = $plan['error'];
        $conflict = [];
        // 加盟商只获知编码冲突，不泄露其他场地资料。
        if ($error['duplicate'] !== null && in_array($role_id, [1, 2], true)) {
            $conflict = [
                'venue_id' => (int)$error['duplicate']['id'],
                'venue_name' => (string)($error['duplicate']['venue_name'] ?? ''),
            ];
        }
        kwxVenueCodeRelease($database);
        $venueCodeLockHeld = false;
        kwxVenueCodeReply($error['code'], $error['message'], $error['field'], $conflict);
    }
    $venueCodeChanges = $plan['changes'];
    if (!$venueCodeChanges) {
        kwxVenueCodeRelease($database);
        $venueCodeLockHeld = false;
    }
}

$old_venue_name = trim((string)$venueInfo[0]['venue_name']);
$old_desc       = trim((string)($venueInfo[0]['venue_description'] ?? ''));
$words          = loadSensitiveWords();
$is_sensitive   = false;
$pending_review = false;          // 本次是否提交了审核
$pending_fields = [];             // 进入审核的字段：['名称','描述']

// ========== 管理员封禁/解封操作（role_id 1/2）==========
$liveBanChanged = false;
$liveBanInfoForResponse = null;

// 仅管理员可封禁/解封
if (in_array($role_id, [1, 2], true)) {
    // 封禁：前端传 ban_live=1, ban_live_ttl=xxx(秒), ban_reason=xxx(可选)
    if (isset($data['ban_live']) && (int)$data['ban_live'] === 1) {
        $ttl = isset($data['ban_live_ttl']) ? (int)$data['ban_live_ttl'] : 0;
        if ($ttl <= 0) $ttl = 24 * 3600; // 默认 24h

        // 允许的最大封禁时长（防误操作），比如最多 30 天
        $MAX_TTL = 30 * 24 * 3600;
        if ($ttl > $MAX_TTL) $ttl = $MAX_TTL;

        $reason = trim((string)($data['ban_reason'] ?? ''));

        $key = liveBanKey($venue_id);
        $payload = [
            'venue_id'   => (int)$venue_id,
            'by_uid'     => (int)$operator_uid,  // 你要求的封禁人 uid
            'by_role'    => (int)$role_id,
            'reason'     => $reason,
            'ts'         => time(),
            'expire_at'  => time() + $ttl
        ];

        $redis->save($key, json_encode($payload, JSON_UNESCAPED_UNICODE), $ttl);
        // ban 池：方便你以后后台查所有被封禁的 venue
        $redis->getNative()->sAdd('live:ban:pool', (string)$venue_id);
$database->query("UPDATE venues SET show_live_stream = 0 WHERE id = ?", [$venue_id], true);
        $liveBanChanged = true;
        $liveBanInfoForResponse = [
            'banned' => true,
            'ttl'    => $redis->ttl($key),
            'data'   => $payload
        ];
    }

    // 解封：前端传 unban_live=1
    if (isset($data['unban_live']) && (int)$data['unban_live'] === 1) {
        $key = liveBanKey($venue_id);
        $redis->delete($key);
        $redis->getNative()->sRem('live:ban:pool', (string)$venue_id);
$database->query("UPDATE venues SET show_live_stream = 1 WHERE id = ?", [$venue_id], true);
        $liveBanChanged = true;
        $liveBanInfoForResponse = [
            'banned' => false,
            'ttl'    => -2,
            'data'   => null
        ];
    }
}

// ========== role_id=3 被封禁时：禁止修改直播相关字段（防抓包）==========
$banStatus = getLiveBanStatus($redis, $venue_id);
if ((int)$role_id === 3 && $banStatus['banned']) {
    // 只要带了这两项任意一个，就拦截
    if (array_key_exists('live_stream_url', $data) || array_key_exists('show_live_stream', $data)) {
        echo json_encode([
            'code' => 1035,
            'msg'  => '直播功能已被封禁，暂不可修改（请联系管理员）',
            'data' => [
                'ban' => [
                    'ttl'   => $banStatus['ttl'],
                    'until' => date('c', time() + (int)$banStatus['ttl']),
                    'info'  => $banStatus['data']
                ]
            ]
        ], JSON_UNESCAPED_UNICODE);
        $database->close();
        exit;
    }
}
// ===== 名称审核（仅当传了 venue_name 且与旧值不同）=====
if (array_key_exists('venue_name', $data)) {
    $new_venue_name = trim((string)$data['venue_name']);
    if ($new_venue_name !== $old_venue_name) {

        // A) 冷却锁：仅非管理员受限制
        $info = in_array($role_id, [1, 2], true) ? null : $locks->get('name', $venue_id);
        if ($info !== null) {
            echo json_encode([
                'code' => 1020,
                'msg'  => '该场地名称处于' . VenueLocks::LOCK_HOURS . '小时冷却期，暂不可再次修改。解锁时间：' . ($info['until_iso'] ?? ''),
                'data' => ['lock' => $info]
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        // B) 管理员直改：跳过审核池，直接写库（不受锁限制）
        if ($role_id === 1 || $role_id === 2) {
            $updateRes = $database->query(
                "UPDATE venues SET venue_name = ? WHERE id = ?",
                [$new_venue_name, $venue_id],
                true
            );
            if ($updateRes === false) {
                echo json_encode(['code'=>1,'msg'=>'名称更新失败：数据库更新失败'], JSON_UNESCAPED_UNICODE);
                $database->close();
                exit;
            }
            // 可选：仅做审计记录（不会限制管理员）
            // $locks->set('name', $venue_id, '超管直改名称（不受冷却限制）', $operator_uid);

            // 已直接落库，不进入审核池
            $is_sensitive = false;

        } else {
            // C) 普通用户：保持原逻辑（敏感词 + 审核池）
            $check = containsSensitiveWords($new_venue_name, $words);
            $is_sensitive = !$check['pass'];
            
            // ✅ 新增：标记“进入审核：名称”
            $pending_review = true;
            if (!in_array('名称', $pending_fields, true)) $pending_fields[] = '名称';
            
            $auditKey  = "venue_name_audit:$venue_id";
            $auditData = [
                'venue_id'   => (int)$venue_id,
                'venue_name' => $new_venue_name,
                'status'     => 'pending',
                'reason'     => '',
                'timestamp'  => time()
            ];
            $existing     = $redis->get($auditKey);
            $existingData = $existing ? json_decode($existing, true) : null;
            if (!$existingData || $existingData['venue_name'] !== $new_venue_name || $existingData['status'] !== 'pending') {
                $redis->save($auditKey, json_encode($auditData, JSON_UNESCAPED_UNICODE), 86400);
                $redis->getNative()->sAdd('venue_name_audit_pool', $auditKey);
            }
        }
    }
}


// ========== 组装“非敏感字段”动态更新 ==========
$allowed_status = ['营业中','休息中','建设中'];

// 只在前端真的传了这些键时才更新
$updates = [];
$params  = [];

// 仅在明确传入且通过权限/取值校验时更新比例，不影响其它场地设置。
if ($energyGiftRatioChange) {
    $updates[] = 'energy_gift_ratio = ?';
    $params[] = $data['energy_gift_ratio'];
}

// 只在明确提交并通过权限及 0/1 校验时修改；不会影响其他场地配置。
if ($showVoiceGiftChange) {
    $updates[] = 'show_voice_gift = ?';
    $params[] = $data['show_voice_gift'];
}

// 场地编码：仅写入前面持锁校验通过且实际变化的字段。
foreach ($venueCodeChanges as $field => $candidate) {
    $updates[] = $field . ' = ?';
    $params[] = $candidate;
}

// start_time
if (array_key_exists('start_time', $data)) {
    $start_time = trim((string)$data['start_time']);
    $updates[]  = 'start_time = ?';
    $params[]   = $start_time;
}

// venue_status（校验白名单）
$will_check_income = false;
if (array_key_exists('venue_status', $data)) {
    $venue_status = (string)$data['venue_status'];
    if (!in_array($venue_status, $allowed_status, true)) {
        echo json_encode(['code' => 1006, 'msg' => '非法的场地状态', 'data' => []], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $updates[] = 'venue_status = ?';
    $params[]  = $venue_status;

    // 当前端明确要改为“营业中”时：
    // 1. 做 30 天收入锁校验
    // 2. 顺便把 venue_tags 改成“推荐”
    if ($venue_status === '营业中') {
        $will_check_income = true;

        $updates[] = 'venue_tags = ?';
        $params[]  = '推荐';

        // 可选：让接口返回 data 里也能看到 venue_tags
        $data['venue_tags'] = '推荐';
    }
}
// $will_check_income = false;
// if (array_key_exists('venue_status', $data)) {
//     $venue_status = (string)$data['venue_status'];
//     if (!in_array($venue_status, $allowed_status, true)) {
//         echo json_encode(['code' => 1006, 'msg' => '非法的场地状态', 'data' => []], JSON_UNESCAPED_UNICODE);
//         exit;
//     }
//     $updates[] = 'venue_status = ?';
//     $params[]  = $venue_status;

//     // 只有当前端明确要改为“营业中”时才做 30 天收入校验
//     if ($venue_status === '营业中') $will_check_income = true;
// }

// live_stream_url
if (array_key_exists('live_stream_url', $data)) {
    $live_stream_url = trim((string)$data['live_stream_url']);
    $updates[] = 'live_stream_url = ?';
    $params[]  = $live_stream_url;
}

// show_live_stream（0/1）
if (array_key_exists('show_live_stream', $data)) {
    $show_live_stream = (int)$data['show_live_stream'] === 1 ? 1 : 0;
    $updates[] = 'show_live_stream = ?';
    $params[]  = $show_live_stream;
}

// ZEGO AppID：仅 role_id=1/2 可修改，并通过后端白名单校验。
if (array_key_exists('zego_appid', $data)) {
    if (!in_array($role_id, [1, 2], true)) {
        echo json_encode([
            'code' => 1021,
            'msg' => '仅 role_id=1 或 2 可修改 ZEGO 配置',
            'data' => []
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $zegoConfig = getZegoVenueConfig($data['zego_appid']);
    if ($zegoConfig === null) {
        echo json_encode([
            'code' => 1022,
            'msg' => 'ZEGO配置选择无效',
            'data' => []
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $updates[] = 'zego_appid = ?';
    $params[] = $zegoConfig;
}

// venue_room_id：仅管理员可修改
if (array_key_exists('venue_room_id', $data)) {
    if (!in_array($role_id, [1, 2], true)) {
        echo json_encode([
            'code' => 1009,
            'msg'  => '仅管理员可修改 venue_room_id',
            'data' => []
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $venue_room_id_raw = $data['venue_room_id'];

    if ($venue_room_id_raw === null || $venue_room_id_raw === '') {
        $updates[] = 'venue_room_id = NULL';
    } else {
        if (!is_numeric($venue_room_id_raw) || intval($venue_room_id_raw) < 0) {
            echo json_encode([
                'code' => 1010,
                'msg'  => 'venue_room_id 参数非法',
                'data' => []
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $updates[] = 'venue_room_id = ?';
        $params[]  = intval($venue_room_id_raw);
    }
}
// dr_venue_id：仅 role_id=1 / 2 可修改
if (array_key_exists('dr_venue_id', $data)) {
    if (!in_array((int)$role_id, [1, 2], true)) {
        echo json_encode([
            'code' => 1015,
            'msg'  => '仅 role_id=1 或 2 可修改 dr_venue_id',
            'data' => []
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $dr_venue_id_raw = $data['dr_venue_id'];

    // 允许清空，表示未绑定海外场地
    if ($dr_venue_id_raw === null || $dr_venue_id_raw === '') {
        $updates[] = 'dr_venue_id = NULL';
    } else {
        if (!is_numeric($dr_venue_id_raw)) {
            echo json_encode([
                'code' => 1016,
                'msg'  => 'dr_venue_id 参数非法，只能为空或数字',
                'data' => []
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $dr_venue_id = intval($dr_venue_id_raw);

        if ($dr_venue_id < 1 || $dr_venue_id > 9999) {
            echo json_encode([
                'code' => 1017,
                'msg'  => 'dr_venue_id 必须为空，或者在 1~9999 范围内',
                'data' => []
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $updates[] = 'dr_venue_id = ?';
        $params[]  = $dr_venue_id;
    }
}
// venue_status_num：仅前面已通过管理员权限及取值校验的请求。
if ($venueStatusNumberChange) {
    $updates[] = 'venue_status_num = ?';
    $params[]  = $venue_status_num;
}
// voice_room_scene_type：仅 role_id=1 / 2 可修改
if (array_key_exists('voice_room_scene_type', $data)) {
    if (!in_array((int)$role_id, [1, 2], true)) {
        echo json_encode([
            'code' => 1018,
            'msg'  => '仅 role_id=1 或 2 可修改 voice_room_scene_type',
            'data' => []
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $voice_room_scene_type = intval($data['voice_room_scene_type']);

    if (!in_array($voice_room_scene_type, [1, 2], true)) {
        echo json_encode([
            'code' => 1019,
            'msg'  => 'voice_room_scene_type 仅允许 1(室内) 或 2(户外)',
            'data' => []
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $updates[] = 'voice_room_scene_type = ?';
    $params[]  = $voice_room_scene_type;
}
if ($voiceRoomBgUrl !== null) {
    $updates[] = 'voice_room_bg_url = ?';
    $params[] = $voiceRoomBgUrl;
}
// ========== “营业中”收入校验（仅当本次提交真的要改为营业中）==========
// if ($will_check_income && (int)$role_id === 3) {
//     // 是否有过任何实付订单（且非“能量”）
//     $everPaid = $database->query("
//         SELECT 1
//         FROM orders o
//         WHERE o.reservation_id = ?
//           AND o.pays_type != '能量'
//           AND o.payment_amount > 0
//         LIMIT 1
//     ", [$venue_id]);

//     if (!empty($everPaid)) {
//         $checkSql = "
//             SELECT COALESCE(SUM(o.payment_amount), 0) AS total_payment_30d
//             FROM venues v
//             LEFT JOIN orders o
//               ON o.reservation_id = v.id
//              AND o.pays_type != '能量'
//              AND o.payment_amount > 0
//              AND o.end_time >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
//              AND o.end_time <  DATE_ADD(CURDATE(), INTERVAL 1 DAY)
//             WHERE v.id = ?
//             GROUP BY v.id
//         ";
//         $checkRes = $database->query($checkSql, [$venue_id]);
//         $total_payment_30d = (float)($checkRes[0]['total_payment_30d'] ?? 0.0);

//         if ($total_payment_30d == 0.0) {
//             echo json_encode([
//                 'code' => 1010,
//                 'msg'  => '该场地近 30 天没有收入，请联系平台管理员',
//                 'data' => []
//             ], JSON_UNESCAPED_UNICODE);
//             $database->close();
//             exit;
//         }
//     }
// }

// ========== “营业中”收入校验（仅当本次提交真的要改为营业中）==========
// 仅限制 role_id === 3；管理员(1) 及其它角色不受此限制
if ($will_check_income && (int)$role_id === 3) {
    if ((int)($venueInfo[0]['income_30d_lock'] ?? 0) === 1) {
        echo json_encode([
            'code' => 1011,
            'msg'  => '该场地近30天无收入，已被锁定，请联系平台管理员解锁',
            'data' => []
        ], JSON_UNESCAPED_UNICODE);
        $database->close();
        exit;
    }
}

// ========== 执行更新（有字段才更新）==========
if (!empty($updates)) {
    $sql = "UPDATE venues SET " . implode(', ', $updates) . " WHERE id = ?";
    $params[] = $venue_id;
    // 写入时再次原子核对关播/处罚标记，避免校验后至 UPDATE 前状态变化。
    if ($venueStatusNumberChange && $venue_status_num === 2) {
        $sql .= ' AND COALESCE(is_voice_room_banned, 0) = 0';
    }
    if ($quickStatusChange) {
        // 保存时重新核对卡片上的原状态及运营限制。
        $sql .= ' AND venue_status = ? AND COALESCE(is_banned, 0) <> 1';
        $params[] = $data['expected_venue_status'];
        if ($will_check_income) {
            $sql .= ' AND COALESCE(income_30d_lock, 0) <> 1';
        }
    }
    if ($venueCodeLockHeld) {
        try {
            $updateResult = $database->query($sql, $params, true);
        } catch (Throwable $e) {
            error_log('KWX venue code save failed');
            $updateResult = false;
        } finally {
            // 实际写入完成后才释放编码锁。
            kwxVenueCodeRelease($database);
            $venueCodeLockHeld = false;
        }
    } else {
        $updateResult = $database->query($sql, $params, true);
    }

    if ($updateResult === false) {
        echo json_encode([
            'code' => 1,
            'msg'  => '场地信息修改失败，数据库更新失败',
            'data' => []
        ], JSON_UNESCAPED_UNICODE);
        $database->close();
        exit;
    }

    if ($venueStatusNumberChange && $venue_status_num === 2 && $updateResult === 0) {
        $roomState = $database->query('SELECT venue_status_num, is_voice_room_banned FROM venues WHERE id = ?', [$venue_id]);
        if (!$roomState || (int)($roomState[0]['is_voice_room_banned'] ?? 0) !== 0
            || (int)($roomState[0]['venue_status_num'] ?? 0) !== 2) {
            echo json_encode(['code' => 409, 'msg' => '语音房开播限制可能已变更，请刷新后重试', 'data' => []], JSON_UNESCAPED_UNICODE);
            $database->close();
            exit;
        }
    }

    if ($quickStatusChange) {
        if ($updateResult === 0) {
            $rows = $database->query('SELECT venue_status FROM venues WHERE id = ?', [$venue_id]);
            if (($rows[0]['venue_status'] ?? null) !== $venue_status) {
                auth_out(409, '场地状态或运营限制已变更，请刷新页面后重试');
            }
        }
        $database->close();
        auth_out(0, '营业状态已切换', ['venue_status' => $venue_status]);
    }
} // 如果没有任何非敏感字段需要更新，也继续往下返回成功/待审核提示

// 管理员可手动清除 30天收入锁（前端传 unlock_income_30d=1）
if (in_array($role_id, [1, 2], true)&& isset($data['unlock_income_30d']) && (int)$data['unlock_income_30d'] === 1) {
    // 1) 先解锁数据库字段
    $database->query("UPDATE venues SET income_30d_lock = 0 WHERE id = ?", [$venue_id], true);
    $venueInfo[0]['income_30d_lock'] = 0;

    // 2) 写入 Redis 豁免标记（3 天 = 259200 秒）
    $EXPIRE_SECONDS = 3 * 24 * 3600;
    $key = "income30d:unlock:venue:$venue_id";

    $payload = [
        'venue_id'  => (int)$venue_id,
        'by_uid'    => (int)$operator_uid,
        'by_role'   => (int)$role_id,
        'reason'    => 'admin-manual-unlock',
        'ts'        => time(),
        'expire_at' => time() + $EXPIRE_SECONDS
    ];

    // 关键：单个 venue 的“豁免键”用 TTL 控制过期
    $redis->save($key, json_encode($payload, JSON_UNESCAPED_UNICODE), $EXPIRE_SECONDS);

    // 额外维护一个集合，方便计划任务一次拿到所有待豁免 venue_id
    $redis->getNative()->sAdd('income30d:unlock:set', (string)$venue_id);

    // 可选：把剩余 TTL 回给前端查看
    $ttl = $redis->ttl($key);
    $responseData['income30d_unlock'] = [
        'ttl'   => $ttl,
        'until' => date('c', time() + max(0, (int)$ttl))
    ];
}


// ===== 描述审核（仅当传了 venue_description 且与旧值不同）=====
if (array_key_exists('venue_description', $data)) {
    $new_desc = trim((string)$data['venue_description']);
    if ($new_desc !== $old_desc && in_array($role_id, [1, 2], true)) {
        // 管理员直接更新；普通账号仍走原审核流程。
        $updateRes = $database->query(
            'UPDATE venues SET venue_description = ? WHERE id = ?',
            [$new_desc, $venue_id],
            true
        );
        if ($updateRes === false) {
            echo json_encode(['code' => 1, 'msg' => '场地描述保存失败'], JSON_UNESCAPED_UNICODE);
            $database->close();
            exit;
        }
        // 清理旧审核项，避免旧的待审核描述之后覆盖管理员的新描述。
        clearVenueDescriptionAudit($redis, (int)$venue_id);
    } elseif ($new_desc !== $old_desc && in_array($role_id, [3, 4], true)) {
        $check = containsSensitiveWords($new_desc, $words);
        $is_sensitive = $is_sensitive || !$check['pass'];
        // ✅ 新增：标记“进入审核：描述”
        $pending_review = true;
        if (!in_array('描述', $pending_fields, true)) $pending_fields[] = '描述';
        
        $descKey  = "venue_description_audit:$venue_id";
        $descData = [
            'venue_id'          => (int)$venue_id,
            'venue_description' => $new_desc,
            'status'            => 'pending',
            'reason'            => '',
            'timestamp'         => time()
        ];
        $existing     = $redis->get($descKey);
        $existingData = $existing ? json_decode($existing, true) : null;
        if (!$existingData || $existingData['venue_description'] !== $new_desc || $existingData['status'] !== 'pending') {
            $tx = $redis->getNative()->multi();
            $tx->setEx($descKey, 86400, json_encode($descData, JSON_UNESCAPED_UNICODE));
            $tx->sAdd('venue_description_audit_pool', $descKey);
            $result = $tx->exec();
            if (!$result || in_array(false, $result, true)) descReviewReply(500, '描述提交审核失败，请重试');
        }
    }
}

// ========== 统一返回 ==========
if ($role_id === 1 || $role_id === 2) {
    // 管理员：无论是否触发审核标记，都返回成功（你的需求）
    $successCode = 0;
    $successMsg  = '场地信息修改成功';
} else {
    if ($pending_review) {
        $successCode = 1008;
        $successMsg  = '已提交审核：' . implode('、', $pending_fields) . '；其它信息已保存';
    } else {
        $successCode = 0;
        $successMsg  = '场地信息修改成功（名称或描述未变更或无需审核）';
    }
}


// 这里的 data 回显“这次提交的字段”，前端不依赖 locks，这里可不返回；如需兼容可保留
$responseData = $data;
// 附带直播封禁状态（便于前端刷新按钮）
$responseData['live_ban'] = $liveBanChanged
    ? $liveBanInfoForResponse
    : getLiveBanStatus($redis, $venue_id);

// 可选：附带锁查看（不会在此处修改锁）
$responseData['locks'] = [
    'name'  => $locks->get('name',  $venue_id),
    'image' => $locks->get('image', $venue_id),
];

echo json_encode([
    'code' => $successCode,
    'msg'  => $successMsg,
    'data' => $responseData
], JSON_UNESCAPED_UNICODE);

$database->close();
