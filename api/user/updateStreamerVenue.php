<?php
require_once '../Database.php';
header('Content-Type: application/json; charset=utf-8');

function jsonOut($code, $msg, $data = null) {
    $resp = ['code' => $code, 'msg' => $msg];
    if ($data !== null) $resp['data'] = $data;
    echo json_encode($resp, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$database = new Database();

$session_token = $_COOKIE['session_token'] ?? null;
if (!$session_token) {
    jsonOut(1001, '用户未登录或会话已过期');
}

$user = $database->getUserBySessionToken($session_token);
if (!$user || !in_array((int)($user['role_id'] ?? 0), [1, 2], true)) {
    jsonOut(1001, '用户未登录或无权访问');
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonOut(1002, '请使用 POST 请求');
}

$idOptions = ['options' => ['min_range' => 1, 'max_range' => 2147483647]];
$uid = filter_var($_POST['uid'] ?? null, FILTER_VALIDATE_INT, $idOptions);
$streamer_venue = filter_var($_POST['streamer_venue'] ?? ($_POST['venue_id'] ?? null), FILTER_VALIDATE_INT, $idOptions);

if ($uid === false) {
    jsonOut(1003, '缺少有效的 uid');
}
if ($streamer_venue === false) {
    jsonOut(1004, '请选择有效场地');
}

$userInfo = $database->query(
    "SELECT uid, IFNULL(is_streamer, 0) AS is_streamer FROM users WHERE uid = ?",
    [$uid]
);

if (!$userInfo) {
    jsonOut(1005, '用户不存在');
}

$currentType = (int)$userInfo[0]['is_streamer'];
if (!in_array($currentType, [1, 2], true)) {
    jsonOut(1006, '请先将该用户设置为主播，普通用户不能分配场地');
}

$venueInfo = $database->query(
    "SELECT id FROM venues WHERE id = ? LIMIT 1",
    [$streamer_venue]
);
if (!$venueInfo) {
    jsonOut(1008, '所选场地不存在');
}

$affected = $database->query(
    "UPDATE users SET streamer_venue = ?, last_login = last_login
     WHERE uid = ? AND is_streamer = ?",
    [$streamer_venue, $uid, $currentType],
    true
);

if ($affected === false) {
    jsonOut(1007, '分配场地失败');
}

if ($affected === 0) {
    // 原场地相同属于正常的重复设置；角色被并发修改时不继续写入。
    $latest = $database->query(
        "SELECT IFNULL(is_streamer, 0) AS is_streamer, streamer_venue FROM users WHERE uid = ?",
        [$uid]
    );
    if (!$latest || (int)$latest[0]['is_streamer'] !== $currentType
        || (int)$latest[0]['streamer_venue'] !== $streamer_venue) {
        jsonOut(1009, '用户身份或场地已变更，请刷新列表后重试');
    }
}

jsonOut(0, '场地分配成功', [
    'uid' => $uid,
    'streamer_venue' => $streamer_venue
]);
