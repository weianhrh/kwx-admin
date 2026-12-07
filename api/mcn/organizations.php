<?php
declare(strict_types=1);

require_once __DIR__ . '/_common.php';

function kwx_mcn_list_organizations(Database $db): void
{
    $organizations = kwx_mcn_read($db,
        'SELECT mo.id, mo.mcn_name, mo.status, mo.updated_at, au.id AS admin_user_id,
                au.username, au.venue_id AS default_venue_id
         FROM mcn_organizations mo INNER JOIN admin_users au ON au.id = mo.admin_user_id AND au.role_id = 3
         ORDER BY mo.id DESC');

    $bindings = kwx_mcn_read($db,
        'SELECT mo.id AS mcn_id, auv.venue_id, v.venue_name, auv.is_primary
         FROM mcn_organizations mo
         JOIN admin_user_venues auv ON auv.admin_user_id = mo.admin_user_id
         JOIN venues v ON v.id = auv.venue_id ORDER BY mo.id, auv.is_primary DESC, v.id');
    $byOrganization = [];
    foreach ($bindings as $binding) $byOrganization[(int)$binding['mcn_id']][] = $binding;

    foreach ($organizations as &$organization) {
        $venues = $byOrganization[(int)$organization['id']] ?? [];
        if ($venues) {
            $first = $venues[0];
            $validLegacy = in_array((int)$organization['default_venue_id'], array_map('intval', array_column($venues, 'venue_id')), true);
            if ((int)$first['is_primary'] === 1 || !$validLegacy) {
                $organization['default_venue_id'] = (int)$first['venue_id'];
            }
        }
        foreach ($venues as &$venue) $venue['is_primary'] = (int)$venue['venue_id'] === (int)$organization['default_venue_id'] ? 1 : 0;
        unset($venue);
        $organization['venues'] = $venues;
    }
    unset($organization);

    $venues = kwx_mcn_read($db, 'SELECT id, venue_name FROM venues ORDER BY id');
    auth_out(0, 'ok', ['organizations' => $organizations, 'venues' => $venues]);
}

function kwx_mcn_validate_bindings(Database $db, array $input, array $existing): array
{
    $rawIds = $input['venue_ids'] ?? null;
    if (!is_array($rawIds) || !$rawIds) throw new DomainException('请至少绑定一个场地', 1004);
    $ids = [];
    foreach ($rawIds as $rawId) {
        $id = kwx_mcn_positive_id($rawId);
        if (!$id) throw new DomainException('包含无效的场地编号', 1004);
        $ids[$id] = $id;
    }
    ksort($ids);
    $ids = array_values($ids);
    $primary = kwx_mcn_positive_id($input['default_venue_id'] ?? null);
    if (!in_array($primary, $ids, true)) throw new DomainException('默认场地必须属于已选场地', 1004);

    $marks = implode(',', array_fill(0, count($ids), '?'));
    $venues = kwx_mcn_read($db, "SELECT id, venue_name FROM venues WHERE id IN ({$marks}) ORDER BY id FOR UPDATE", $ids);
    if (count($venues) !== count($ids)) throw new DomainException('包含不存在的场地，请刷新后重选', 1004);
    $names = array_column($venues, 'venue_name', 'id');

    // 保留已迁移机构原有的共享绑定。新增的场地遵循机构独占管理规则。
    $newIds = array_values(array_diff($ids, $existing));
    if ($newIds) {
        $newMarks = implode(',', array_fill(0, count($newIds), '?'));
        $conflicts = kwx_mcn_read($db,
            "SELECT mo.mcn_name, auv.venue_id FROM admin_user_venues auv
             JOIN mcn_organizations mo ON mo.admin_user_id = auv.admin_user_id
             WHERE auv.venue_id IN ({$newMarks}) LIMIT 1 FOR UPDATE",
            $newIds);
        if ($conflicts) {
            $conflict = $conflicts[0];
            throw new DomainException('场地 ' . $conflict['venue_id'] . ' 已绑定机构 ' . $conflict['mcn_name'], 409);
        }
    }
    return [$ids, $primary, $names[$primary]];
}

function kwx_mcn_save_organization(Database $db, array $input, bool $create): int
{
    $name = is_string($input['mcn_name'] ?? null) ? trim($input['mcn_name']) : '';
    $username = is_string($input['username'] ?? null) ? trim($input['username']) : '';
    $password = is_string($input['password'] ?? null) ? trim($input['password']) : '';
    if ($name === '' || preg_match('/^.{1,120}$/usD', $name) !== 1) {
        throw new DomainException('请输入有效的机构名称，最多120字', 1004);
    }
    if (($create || $password !== '') && (strlen($password) < 6 || strlen($password) > 72 || strpos($password, "\0") !== false)) {
        throw new DomainException('登录密码需为6至72字节', 1004);
    }

    $organizationId = kwx_mcn_positive_id($input['mcn_id'] ?? null);
    $account = null;
    $oldIds = [];
    if (!$create) {
        $rows = kwx_mcn_read($db,
            'SELECT au.id, au.username FROM mcn_organizations mo
             JOIN admin_users au ON au.id = mo.admin_user_id AND au.role_id = 3 WHERE mo.id = ? FOR UPDATE',
            [$organizationId]);
        $account = $rows[0] ?? null;
        if (!$account) throw new DomainException('机构账号不存在', 404);
        $oldRows = kwx_mcn_read($db, 'SELECT venue_id FROM admin_user_venues WHERE admin_user_id = ? FOR UPDATE', [(int)$account['id']]);
        $oldIds = array_map('intval', array_column($oldRows, 'venue_id'));
    }
    if (($create || $username !== $account['username']) && !preg_match('/^[A-Za-z0-9_@.\-]{3,50}$/D', $username)) {
        throw new DomainException('登录账号需为3至50位字母、数字或常用符号', 1004);
    }

    [$ids, $primary, $venueName] = kwx_mcn_validate_bindings($db, $input, $oldIds);
    $accountId = $account ? (int)$account['id'] : 0;
    $sameName = kwx_mcn_read($db, 'SELECT id FROM admin_users WHERE username = ? AND id <> ? LIMIT 1', [$username, $accountId]);
    if ($sameName) throw new DomainException('登录账号已存在', 409);

    if ($create) {
        $owners = kwx_mcn_read($db,
            'SELECT uid FROM admin_users WHERE venue_id = ? AND role_id = 3 AND uid > 0 ORDER BY id LIMIT 1',
            [$primary]);
        $hash = password_hash($password, PASSWORD_DEFAULT);
        if (!$hash) throw new RuntimeException('生成账号密码失败');
        kwx_mcn_write($db,
            'INSERT INTO admin_users (username,password,role_id,venue_id,venue_name,uid,created_at,updated_at)
             VALUES (?,?,3,?,?,?,NOW(),NOW())',
            [$username, $hash, $primary, $venueName, $owners[0]['uid'] ?? null]);
        $accountId = (int)$db->getConnection()->insert_id;
        kwx_mcn_write($db, 'INSERT INTO mcn_organizations (admin_user_id,mcn_name) VALUES (?,?)', [$accountId, $name]);
        $organizationId = (int)$db->getConnection()->insert_id;
    } else {
        $fields = 'username = ?, venue_id = ?, venue_name = ?, updated_at = NOW()';
        $params = [$username, $primary, $venueName];
        if ($password !== '') {
            $hash = password_hash($password, PASSWORD_DEFAULT);
            if (!$hash) throw new RuntimeException('生成账号密码失败');
            $fields .= ', password = ?, session_token = NULL';
            $params[] = $hash;
        }
        $params[] = $accountId;
        kwx_mcn_write($db, "UPDATE admin_users SET {$fields} WHERE id = ?", $params);
        kwx_mcn_write($db, 'UPDATE mcn_organizations SET mcn_name = ?, updated_at = NOW() WHERE id = ?', [$name, $organizationId]);
    }

    $marks = implode(',', array_fill(0, count($ids), '?'));
    kwx_mcn_write($db,
        "DELETE FROM admin_user_venues WHERE admin_user_id = ? AND venue_id NOT IN ({$marks})",
        array_merge([$accountId], $ids));
    foreach ($ids as $id) {
        kwx_mcn_write($db,
            "INSERT INTO admin_user_venues (admin_user_id,venue_id,relation_type,is_primary) VALUES (?,?,'franchise',?)
             ON DUPLICATE KEY UPDATE is_primary = VALUES(is_primary)",
            [$accountId, $id, $id === $primary ? 1 : 0]);
    }
    return $organizationId;
}

function kwx_mcn_toggle_organization(Database $db, array $input): int
{
    $id = kwx_mcn_positive_id($input['mcn_id'] ?? null);
    $status = $input['status'] ?? null;
    if (!$id || !in_array($status, [0, 1], true)) throw new DomainException('机构或状态参数错误', 1004);
    $rows = kwx_mcn_read($db, 'SELECT admin_user_id FROM mcn_organizations WHERE id = ? FOR UPDATE', [$id]);
    if (!$rows) throw new DomainException('机构不存在', 404);

    kwx_mcn_write($db, 'UPDATE mcn_organizations SET status = ?, updated_at = NOW() WHERE id = ?', [$status, $id]);
    if ($status === 0) {
        kwx_mcn_write($db, 'UPDATE admin_users SET session_token = NULL WHERE id = ?', [(int)$rows[0]['admin_user_id']]);
    }
    return $id;
}

$connection = null;
$transaction = false;
try {
    $db = new Database();
    kwx_mcn_admin($db);
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method === 'GET') kwx_mcn_list_organizations($db);
    if ($method !== 'POST') throw new DomainException('请求方式错误', 405);
    if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) {
        throw new DomainException('请使用JSON提交', 415);
    }
    $input = auth_request_data();
    $action = $input['action'] ?? '';
    if (!in_array($action, ['create', 'update', 'toggle_status'], true)) throw new DomainException('不支持的操作', 1004);

    $connection = $db->getConnection();
    if (!$connection->begin_transaction()) throw new RuntimeException('开启机构保存事务失败');
    $transaction = true;
    $id = $action === 'toggle_status'
        ? kwx_mcn_toggle_organization($db, $input)
        : kwx_mcn_save_organization($db, $input, $action === 'create');
    if (!$connection->commit()) throw new RuntimeException('提交机构保存失败');
    $transaction = false;
    auth_out(0, '机构已保存', ['mcn_id' => $id]);
} catch (Throwable $e) {
    if ($transaction) $connection->rollback();
    kwx_mcn_error($e, 'MCN机构操作');
}
