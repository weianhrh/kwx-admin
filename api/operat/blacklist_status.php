<?php
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../lib/venue_scope.php';

header('Cache-Control: no-store');

$db = new Database();
$user = auth_or_die($db);
if (!venue_scope_is_platform_admin($user)) {
    http_response_code(403);
    json_err('无权查看用户拉黑状态', 1003);
}

$rawUids = $_GET['uids'] ?? '';
$uids = is_string($rawUids) ? explode(',', $rawUids, 51) : [];
if (!$uids || count($uids) > 50) {
    json_err('每次最多查询 50 个用户的拉黑状态', 1002);
}
foreach ($uids as $uid) {
    if (!preg_match('/^[1-9][0-9]{0,19}$/D', $uid)) {
        json_err('请提供正确的用户 UID', 1002);
    }
}
$uids = array_values(array_unique($uids));

$placeholders = implode(', ', array_fill(0, count($uids), 'CAST(? AS UNSIGNED)'));
// 按现有场地查询，历史记录中已删除的场地不参与统计。
$sql = "SELECT DISTINCT v.id, v.venue_name, b.uid
        FROM venues v
        LEFT JOIN venue_user_blacklist b
          ON b.venue_id = v.id AND b.uid IN ($placeholders)
        ORDER BY v.id";

try {
    $rows = $db->query($sql, $uids);
    if ($rows === false) {
        throw new RuntimeException('读取场地拉黑记录失败');
    }
} catch (Throwable $e) {
    error_log('blacklist_status: ' . $e->getMessage());
    http_response_code(500);
    json_err('读取用户拉黑状态失败', 2001);
}

$venues = [];
$blockedByUid = array_fill_keys($uids, []);
foreach ($rows as $row) {
    $venueId = (string)$row['id'];
    $venues[$venueId] = ['id' => $venueId, 'venue_name' => $row['venue_name']];
    if ($row['uid'] !== null) {
        $blockedByUid[(string)$row['uid']][] = $venueId;
    }
}

$venueCount = count($venues);
$statuses = [];
foreach ($uids as $uid) {
    $blockedVenues = $blockedByUid[$uid];
    $statuses[] = [
        'uid' => $uid,
        'blocked_venue_ids' => $blockedVenues,
        'all_venues_blocked' => $venueCount > 0 && count($blockedVenues) === $venueCount,
    ];
}

json_ok(['venues' => array_values($venues), 'users' => $statuses]);
