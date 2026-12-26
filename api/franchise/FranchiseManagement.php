<?php
require_once __DIR__.'/../lib/kwx_guard.php';
if(($_SERVER['REQUEST_METHOD']??'')==='POST' && in_array(($_POST['action']??''),["adduser", "updateuser", "update_user_venues"],true)) kwxGuardStep($_COOKIE['session_token']??'');

session_start();
header('Content-Type: application/json; charset=utf-8');

require_once '../Database.php';
require_once '../lib/venue_scope.php';

function logMessage($message) {
    $logFile = __DIR__ . '/editAupdate.log';
    $timestamp = date('Y-m-d H:i:s');
    @file_put_contents($logFile, "[$timestamp] $message\n", FILE_APPEND);
}

function json_out(int $code, string $msg, array $data = []): void {
    echo json_encode(['code' => $code, 'msg' => $msg, 'data' => $data], JSON_UNESCAPED_UNICODE);
    exit;
}

$database = new Database();
$session_token = $_COOKIE['session_token'] ?? null;

if (!$session_token) {
    json_out(1001, '用户未登录或会话已过期');
}

$user = $database->getUserBySessionToken($session_token);
if (!$user || !isset($user['role_id'])) {
    json_out(1001, '用户未登录或无权访问');
}

$role_id = (int)$user['role_id'];
if (!in_array($role_id, [1, 2], true)) {
    json_out(1003, '无权访问加盟管理');
}

function franchise_request_venue_ids(): array {
    $raw = $_POST['venue_ids'] ?? $_POST['venue_id'] ?? [];
    if (!is_array($raw)) {
        $raw = [$raw];
    }

    $ids = venue_scope_ints($raw);
    $primary = franchise_request_primary_id($ids);

    if ($primary > 0 && !in_array($primary, $ids, true)) {
        array_unshift($ids, $primary);
    }

    if ($primary > 0) {
        $ordered = [$primary];
        foreach ($ids as $id) {
            if ((int)$id !== $primary) {
                $ordered[] = (int)$id;
            }
        }
        return venue_scope_ints($ordered);
    }

    return $ids;
}

function franchise_request_primary_id(array $venueIds = []): int {
    $value = $_POST['primary_venue_id'] ?? $_POST['venue_id'] ?? '';
    if (is_scalar($value) && ctype_digit((string)$value) && (int)$value > 0) {
        return (int)$value;
    }
    return (int)($venueIds[0] ?? 0);
}

function franchise_primary_venue_id(array $venueIds, int $requestedPrimaryId = 0): ?int {
    if ($requestedPrimaryId > 0 && in_array($requestedPrimaryId, $venueIds, true)) {
        return $requestedPrimaryId;
    }
    return $venueIds[0] ?? null;
}

function franchise_venue_name(mysqli $conn, ?int $venueId): ?string {
    if (!$venueId) return null;
    $vs = $conn->prepare("SELECT venue_name FROM venues WHERE id = ? LIMIT 1");
    if (!$vs) return null;
    $vs->bind_param("i", $venueId);
    $vs->execute();
    $res = $vs->get_result();
    $name = null;
    if ($row = $res->fetch_assoc()) {
        $name = $row['venue_name'];
    }
    $vs->close();
    return $name;
}

function franchise_existing_venue_ids(Database $database, array $venueIds): array {
    $venueIds = venue_scope_ints($venueIds);
    if (!$venueIds) return [];

    $params = [];
    $placeholders = implode(',', array_fill(0, count($venueIds), '?'));
    foreach ($venueIds as $id) {
        $params[] = (string)$id;
    }

    $rows = $database->query("SELECT id FROM venues WHERE id IN ($placeholders)", $params) ?: [];
    $exists = [];
    foreach ($rows as $row) {
        $exists[(int)$row['id']] = true;
    }

    $filtered = [];
    foreach ($venueIds as $id) {
        if (isset($exists[(int)$id])) {
            $filtered[] = (int)$id;
        }
    }
    return $filtered;
}

function franchise_order_ids_with_primary(array $venueIds, int $primaryVenueId): array {
    $venueIds = venue_scope_ints($venueIds);
    if (!$venueIds) return [];
    if ($primaryVenueId <= 0 || !in_array($primaryVenueId, $venueIds, true)) {
        $primaryVenueId = (int)$venueIds[0];
    }

    $ordered = [$primaryVenueId];
    foreach ($venueIds as $id) {
        if ((int)$id !== $primaryVenueId) {
            $ordered[] = (int)$id;
        }
    }
    return venue_scope_ints($ordered);
}

class FranchiseSaveError extends RuntimeException {}

function franchise_check_streamer(Database $db, int $role, $uid, array $venues): void {
    if ($role !== 4) throw new FranchiseSaveError('当前仅允许保存主播账号的场地绑定');
    if (count($venues) !== 1 || !is_scalar($uid) || !ctype_digit((string)$uid) || (int)$uid <= 0) {
        throw new FranchiseSaveError('请填写有效的主播UID，并只选择主播所属的一个场地');
    }
    $rows = $db->query('SELECT u.uid FROM users u JOIN venues v ON v.id=u.streamer_venue
        WHERE u.uid=? AND u.deleted=0 AND u.is_streamer=1 AND u.streamer_venue=? AND COALESCE(v.is_banned,0)=0', [$uid, $venues[0]]);
    if ($rows === false) throw new RuntimeException('streamer lookup failed');
    if (count($rows) !== 1) throw new FranchiseSaveError('请核对主播身份、所属场地及场地状态');
}

function franchise_sync_user_venues(Database $database, int $adminUserId, array $venueIds, int $primaryVenueId): void {
    if ($adminUserId <= 0 || count($venueIds) !== 1 || $primaryVenueId !== (int)$venueIds[0]) {
        throw new FranchiseSaveError('主播只能绑定一个有效的所属场地');
    }
    $conn = $database->getConnection();
    $stmt = $conn->prepare('CALL kwx_sync_streamer_venue(?, ?)');
    if (!$stmt) throw new RuntimeException('venue procedure prepare failed', $conn->errno);
    try {
        $stmt->bind_param('ii', $adminUserId, $primaryVenueId);
        if (!$stmt->execute()) throw new RuntimeException('venue procedure failed', $stmt->errno);
    } finally {
        $stmt->close();
    }
    $links = $database->query("SELECT venue_id,is_primary,relation_type FROM admin_user_venues WHERE admin_user_id=?", [$adminUserId]);
    if (!$links || count($links) !== 1 || (int)$links[0]['venue_id'] !== $primaryVenueId
        || (int)$links[0]['is_primary'] !== 1 || $links[0]['relation_type'] !== 'franchise') {
        throw new RuntimeException('venue verification failed');
    }
}

function franchise_update_legacy_primary(Database $database, int $adminUserId, ?int $primaryVenueId): void {
    $conn = $database->getConnection();
    $venueName = franchise_venue_name($conn, $primaryVenueId);
    $stmt = $conn->prepare("UPDATE admin_users SET venue_id = ?, venue_name = ?, updated_at = NOW() WHERE id = ?");
    if (!$stmt) {
        throw new Exception('更新主场地失败: ' . $conn->error);
    }
    $venueIdForBind = $primaryVenueId ?: null;
    $stmt->bind_param("isi", $venueIdForBind, $venueName, $adminUserId);
    if (!$stmt->execute()) {
        $err = $stmt->error;
        $stmt->close();
        throw new Exception('更新主场地失败: ' . $err);
    }
    $stmt->close();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_out(1, '无效请求，仅支持 POST 请求');
}

$action = $_POST['action'] ?? '';

$saving = in_array($action, ['adduser', 'updateuser', 'update_user_venues'], true);
$inTx = false;
try {
    if ($saving) {
        $venueIds = franchise_request_venue_ids();
        if (count($venueIds) !== 1) throw new FranchiseSaveError('主播只能选择一个所属场地');
        $venue_id = (int)$venueIds[0];
        $conn = $database->getConnection();
    }
    if ($action === 'adduser') {
        $username = trim($_POST['username'] ?? '');
        $password = $_POST['password'] ?? '';
        $role     = $_POST['role'] ?? '3';
        $uid      = $_POST['uid'] ?? null;

        if ($username === '' || $password === '') {
            json_out(1, '用户名或密码不能为空');
        }

        franchise_check_streamer($database, (int)$role, $uid, $venueIds);
        $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
        $roleInt = (int)$role;
        $conn = $database->getConnection();
        $venue_name = franchise_venue_name($conn, $venue_id);

        if (!$conn->begin_transaction()) throw new RuntimeException('transaction start failed');
        $inTx = true;
        $insertSql = "INSERT INTO admin_users (
            username, password, role_id, venue_id, venue_name, uid, created_at, updated_at
        ) VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())";

        $stmt = $conn->prepare($insertSql);
        if (!$stmt) {
            throw new Exception("SQL准备失败: " . $conn->error);
        }

        $stmt->bind_param("ssisss", $username, $hashedPassword, $roleInt, $venue_id, $venue_name, $uid);
        if (!$stmt->execute()) {
            throw new RuntimeException('account insert failed', $stmt->errno);
        }

        $newId = (int)$conn->insert_id;
        $stmt->close();
        franchise_sync_user_venues($database, $newId, $venueIds, (int)$venue_id);

        if (!$conn->commit()) throw new RuntimeException('commit failed');
        $inTx = false;
        error_log(sprintf('[kwx-admin] created id=%d by=%d peer=%s', $newId, $user['id'], $_SERVER['REMOTE_ADDR']));
        json_out(0, '添加成功');
    }

    if ($action === 'updateuser' || $action === 'update_user_venues') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id <= 0) throw new FranchiseSaveError('缺少账号ID');
        if (!$conn->begin_transaction()) throw new RuntimeException('transaction start failed');
        $inTx = true;
        $rows = $database->query('SELECT id,username,uid,role_id FROM admin_users WHERE id=? FOR UPDATE', [$id]);
        if (!$rows) throw new FranchiseSaveError('无法读取该账号，请刷新后重试');
        $account = $rows[0];
        if (kwx_mcn_find_organization($database, $id)) throw new FranchiseSaveError('请在MCN机构管理中调整场地');
        if ($action === 'updateuser' && (trim((string)($_POST['username'] ?? '')) !== $account['username']
            || (string)($_POST['uid'] ?? '') !== (string)$account['uid']
            || (string)($_POST['role'] ?? '') !== (string)$account['role_id'] || ($_POST['password'] ?? '') !== '')) {
            throw new FranchiseSaveError('此操作只允许保存场地，不能更改账号、UID、角色或密码');
        }
        franchise_check_streamer($database, (int)$account['role_id'], $account['uid'], $venueIds);
        franchise_update_legacy_primary($database, $id, $venue_id);
        franchise_sync_user_venues($database, $id, $venueIds, $venue_id);
        if (!$conn->commit()) throw new RuntimeException('commit failed');
        $inTx = false;
        json_out(0, '场地绑定已保存');
    }

    if ($action === 'loadingdata') {
        $hasMcn = venue_scope_has_table($database, 'mcn_organizations');
        // Only FranchiseManagement opts in. Other callers (e.g. addDev) retain the existing list.
        $includeMcn = $hasMcn && (($_POST['include_mcn'] ?? '') === '1');
        if ($includeMcn) {
            $query = "SELECT au.id, au.username, au.role_id, au.venue_name, au.venue_id,
                au.uid, au.created_at, au.updated_at,
                mo.id AS mcn_id, mo.mcn_name, mo.status AS mcn_status
                FROM admin_users au
                LEFT JOIN mcn_organizations mo ON mo.admin_user_id = au.id
                ORDER BY au.id DESC";
        } else {
            $scope = $hasMcn
                ? 'WHERE NOT EXISTS (SELECT 1 FROM mcn_organizations mo WHERE mo.admin_user_id = admin_users.id)'
                : '';
            $query = "SELECT
                id, username, role_id, venue_name, venue_id, uid, created_at, updated_at
            FROM admin_users
            {$scope}
            ORDER BY id DESC";
        }

        $stmt = $database->getConnection()->prepare($query);
        if (!$stmt) throw new Exception('SQL准备失败: ' . $database->getConnection()->error);
        $stmt->execute();
        $result = $stmt->get_result();

        $list = [];
        while ($row = $result->fetch_assoc()) {
            $row['venue_ids'] = venue_scope_ints([$row['venue_id'] ?? null]);
            $row['venue_names'] = $row['venue_name'] ?? '';
            $row['primary_venue_id'] = (int)($row['venue_id'] ?? 0);
            $row['primary_venue_name'] = $row['venue_name'] ?? '';
            $row['venues'] = [];
            $list[] = $row;
        }
        $stmt->close();

        if ($list && venue_scope_has_table($database, 'admin_user_venues')) {
            // Match the MCN management view for MCN accounts, while leaving ordinary franchise relations unchanged.
            $relationScope = $includeMcn
                ? "WHERE auv.relation_type = 'franchise' OR EXISTS (SELECT 1 FROM mcn_organizations mo WHERE mo.admin_user_id = auv.admin_user_id)"
                : "WHERE auv.relation_type = 'franchise'";
            $relationRows = $database->query("
                SELECT auv.admin_user_id, auv.venue_id, auv.relation_type, auv.is_primary, v.venue_name
                FROM admin_user_venues auv
                LEFT JOIN venues v ON v.id = auv.venue_id
                {$relationScope}
                ORDER BY auv.admin_user_id ASC, auv.is_primary DESC, auv.venue_id ASC
            ") ?: [];

            $map = [];
            foreach ($relationRows as $rel) {
                $adminUserId = (int)($rel['admin_user_id'] ?? 0);
                $venueId = (int)($rel['venue_id'] ?? 0);
                if ($adminUserId <= 0 || $venueId <= 0) continue;

                if (!isset($map[$adminUserId])) {
                    $map[$adminUserId] = [
                        'ids' => [],
                        'names' => [],
                        'primary_id' => 0,
                        'primary_name' => '',
                        'venues' => [],
                    ];
                }

                $name = $rel['venue_name'] ?: ('场地 ' . $venueId);
                $isPrimary = (int)($rel['is_primary'] ?? 0) === 1;
                $map[$adminUserId]['ids'][] = $venueId;
                $map[$adminUserId]['names'][] = $name;
                $map[$adminUserId]['venues'][] = [
                    'venue_id' => $venueId,
                    'venue_name' => $name,
                    'relation_type' => $rel['relation_type'] ?? 'franchise',
                    'is_primary' => $isPrimary ? 1 : 0,
                ];
                if ($isPrimary || !$map[$adminUserId]['primary_id']) {
                    $map[$adminUserId]['primary_id'] = $venueId;
                    $map[$adminUserId]['primary_name'] = $name;
                }
            }

            foreach ($list as &$row) {
                $id = (int)($row['id'] ?? 0);
                if (!empty($map[$id]['ids'])) {
                    $row['venue_ids'] = $map[$id]['ids'];
                    $row['venue_names'] = implode('、', $map[$id]['names']);
                    $row['primary_venue_id'] = (int)$map[$id]['primary_id'];
                    $row['primary_venue_name'] = $map[$id]['primary_name'];
                    $row['venues'] = $map[$id]['venues'];
                }
            }
            unset($row);
        }

        json_out(200, '数据加载成功', $list);
    }

    if ($action === 'get_venues') {
        $query = "SELECT id, venue_name, venue_status FROM venues ORDER BY id DESC";
        $stmt = $database->getConnection()->prepare($query);
        if (!$stmt) throw new Exception('SQL准备失败: ' . $database->getConnection()->error);
        $stmt->execute();
        $result = $stmt->get_result();

        $list = [];
        while ($row = $result->fetch_assoc()) {
            $list[] = $row;
        }
        $stmt->close();

        json_out(200, '场地数据加载成功', $list);
    }

    if ($action === 'get_role') {
        $query = "SELECT id, role_name FROM roles ORDER BY id ASC";
        $stmt = $database->getConnection()->prepare($query);
        if (!$stmt) throw new Exception('SQL准备失败: ' . $database->getConnection()->error);
        $stmt->execute();
        $result = $stmt->get_result();

        $list = [];
        while ($row = $result->fetch_assoc()) {
            $list[] = $row;
        }
        $stmt->close();

        json_out(200, '角色数据加载成功', $list);
    }

    json_out(1, '无效的 action 参数');
} catch (Throwable $e) {
    if ($inTx) {
        try { $conn->rollback(); } catch (Throwable $ignored) { $conn->close(); }
    }
    if ($e instanceof FranchiseSaveError) json_out(1, $e->getMessage());
    $errno = (int)$e->getCode();
    error_log(sprintf('[kwx-franchise] actor=%d saving=%d line=%d errno=%d', $user['id'], $saving, $e->getLine(), $errno));
    if ($saving && $errno === 1062) json_out(1, '账号或绑定已存在，请刷新列表核对');
    json_out(500, $saving ? '保存失败，请刷新后核对账号和场地绑定' : '读取失败，请稍后重试');
}
