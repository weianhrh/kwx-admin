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

// 身份变更是写操作，必须 POST。避免通过链接或预加载意外修改。
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonOut(1002, '请使用 POST 请求');
}

$uid = filter_var($_POST['uid'] ?? null, FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1, 'max_range' => 2147483647]
]);
$type = $_POST['type'] ?? null;
if ($uid === false) {
    jsonOut(1003, '缺少有效的 uid');
}
if (!in_array($type, ['0', '1'], true)) {
    jsonOut(1005, '只支持设置或取消主播身份');
}
$type = (int)$type;

$info = $database->query(
    "SELECT uid, IFNULL(is_streamer, 0) AS is_streamer, streamer_venue FROM users WHERE uid = ?",
    [$uid]
);

if (!$info) {
    jsonOut(1004, '用户不存在');
}

// 旧管理员身份（2）不属于主播设置功能，不允许转换或取消。
$currentType = (int)$info[0]['is_streamer'];
if (!in_array($currentType, [0, 1], true)) {
    jsonOut(1008, '该用户不是普通用户或主播，不能修改其身份');
}

if ($type === 0) {
    $affected = $database->query(
        "UPDATE users SET is_streamer = 0, streamer_venue = NULL, last_login = last_login
         WHERE uid = ? AND IFNULL(is_streamer, 0) = ?",
        [$uid, $currentType],
        true
    );
} else {
    $affected = $database->query(
        "UPDATE users SET is_streamer = 1, last_login = last_login
         WHERE uid = ? AND IFNULL(is_streamer, 0) = ?",
        [$uid, $currentType],
        true
    );
}

if ($affected === false) {
    jsonOut(1006, '主播身份设置失败');
}

if ($affected === 0) {
    // 已是目标身份时 MySQL 也可能返回 0；重新核对，兼顾重复提交和并发变化。
    $latest = $database->query(
        "SELECT IFNULL(is_streamer, 0) AS is_streamer, streamer_venue FROM users WHERE uid = ?",
        [$uid]
    );
    if (!$latest || (int)$latest[0]['is_streamer'] !== $type
        || ($type === 0 && $latest[0]['streamer_venue'] !== null)) {
        jsonOut(1007, '用户身份已变更，请刷新列表后重试');
    }
}

$data = ['uid' => $uid, 'is_streamer' => $type];
if ($type === 0) $data['streamer_venue'] = null;
jsonOut(0, $type === 1 ? '已设置为主播' : '已取消主播身份，所属场地已清空', $data);
