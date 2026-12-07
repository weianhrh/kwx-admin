<?php
declare(strict_types=1);

require_once __DIR__ . '/_common.php';

auth_json_headers();
auth_handle_options();

$token = (string)($_COOKIE[AUTH_COOKIE] ?? '');
if ($token === '') {
    auth_out(1001, '未登录或会话已过期');
}

$db = new Database();
if (auth_has_column($db, 'admin_users', 'session_expires')) {
    $rows = $db->query('SELECT * FROM admin_users WHERE session_token = ? AND session_expires > NOW() LIMIT 1', [$token]);
} else {
    $rows = $db->query('SELECT * FROM admin_users WHERE session_token = ? LIMIT 1', [$token]);
}

$user = !empty($rows[0]) ? kwx_mcn_user_context($db, $rows[0]) : null;

if (!$user) {
    $db->close();
    auth_clear_cookie();
    auth_out(1001, '未登录或会话已过期');
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) auth_out(1004, '请使用JSON提交');
    if (($user['account_type'] ?? '') !== 'mcn') auth_out(1003, '仅MCN机构账号可切换工作场地');
    $venueId = venue_scope_requested_id(auth_request_data());
    $selected = null;
    foreach ($user['mcn_venues'] as $venue) {
        if ((int)$venue['id'] === $venueId) {
            $selected = $venue;
            break;
        }
    }
    if (!$selected) auth_out(1003, '该场地未绑定到当前机构');
    kwx_mcn_set_work_venue((int)$user['mcn_id'], $venueId);
    $user['venue_id'] = $venueId;
    $user['venue_name'] = $selected['venue_name'];
}

$db->close();
auth_out(0, 'ok', auth_user_payload($user));

