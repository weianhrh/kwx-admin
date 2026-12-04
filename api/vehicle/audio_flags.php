<?php
declare(strict_types=1);
require_once __DIR__ . '/../auth/_common.php';
auth_json_headers();

function audioError(int $status, string $msg): void {
    http_response_code($status);
    auth_out($status, $msg);
}

$method = $_SERVER['REQUEST_METHOD'];
if ($method !== 'GET' && $method !== 'POST') audioError(405, '请求方式错误');
$input = $_GET;
if ($method === 'POST') {
    if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') {
        audioError(415, '请使用 JSON 提交');
    }
    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input) || array_diff(array_keys($input), ['serial_number', 'field', 'disabled'])
        || !in_array($input['field'] ?? null, ['is_disable_mic', 'is_disable_horn'], true)
        || !in_array($input['disabled'] ?? null, [0, 1], true)) {
        audioError(400, '音频设置无效');
    }
}
$serial = is_string($input['serial_number'] ?? null) ? trim($input['serial_number']) : '';
if ($serial === '') audioError(400, '缺少设备序列号');
$token = $_COOKIE[AUTH_COOKIE] ?? '';
if (!is_string($token) || $token === '') audioError(401, '请先登录');

try {
    $db = new Database();
    $expires = auth_has_column($db, 'admin_users', 'session_expires') ? ' AND session_expires > NOW()' : '';
    $users = $db->query('SELECT role_id FROM admin_users WHERE session_token = ?' . $expires . ' LIMIT 1', [$token]);
    if ($users === false) throw new RuntimeException('Session lookup failed');
    if (!$users) audioError(401, '登录已过期');
    if (!in_array((int)$users[0]['role_id'], [1, 2], true)) audioError(403, '仅平台管理员可操作');

    $select = 'SELECT id, is_disable_mic, is_disable_horn FROM vehicles WHERE serial_number = ?';
    $rows = $db->query($select . ' LIMIT 2', [$serial]);
    if ($rows === false) throw new RuntimeException('Vehicle lookup failed');
    if (!$rows) audioError(404, '未找到该设备');
    if (count($rows) > 1) audioError(409, '序列号重复，请核对设备');

    if ($method === 'POST') {
        $field = $input['field'];
        $id = $rows[0]['id'];
        $saved = $db->query("UPDATE vehicles SET `$field` = ? WHERE id = ? AND serial_number = ?", [$input['disabled'], $id, $serial], true);
        if ($saved === false) throw new RuntimeException('Vehicle update failed');
        $rows = $db->query($select . ' AND id = ?', [$serial, $id]);
        if ($rows === false) throw new RuntimeException('Vehicle readback failed');
        if (!$rows) audioError(404, '未找到该设备');
    }

    auth_out(0, 'ok', [
        'is_disable_mic' => (int)$rows[0]['is_disable_mic'],
        'is_disable_horn' => (int)$rows[0]['is_disable_horn'],
    ]);
} catch (Throwable $e) {
    error_log('KWX vehicle audio: ' . $e->getMessage());
    audioError(500, '音频状态读写失败，请刷新重试');
}
