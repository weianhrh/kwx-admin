<?php
declare(strict_types=1);

ini_set('display_errors', '0');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
require_once __DIR__ . '/../auth/_common.php';
require_once __DIR__ . '/../lib/phone_blacklist_tools.php';
auth_json_headers();

const KWX_PHONE_PROTECTED_UIDS = [10001, 10107, 10130];
const KWX_PHONE_MAX_BATCH = 50;

function kwx_phone_out(int $code, string $msg, array $data = [], int $status = 200): void
{
    http_response_code($status);
    auth_out($code, $msg, $data);
}

function kwx_phone_read(Database $db, string $sql, array $params = []): array
{
    $result = $db->query($sql, $params);
    if (!is_array($result)) throw new RuntimeException('读取数据库失败');
    return $result;
}

function kwx_phone_write(Database $db, string $sql, array $params = []): int
{
    $result = $db->query($sql, $params, true);
    if ($result === false) throw new RuntimeException('写入数据库失败');
    return (int)$result;
}

function kwx_phone_uid($raw): ?int
{
    if ((!is_string($raw) && !is_int($raw)) || !preg_match('/^[1-9][0-9]{0,9}$/D', (string)$raw)) return null;
    $uid = (int)$raw;
    return $uid <= 2147483647 ? $uid : null;
}

function kwx_phone_user(Database $db, int $uid, bool $lock = false): ?array
{
    $sql = 'SELECT uid, nickname, phone_number FROM users WHERE uid = ? LIMIT 1' . ($lock ? ' FOR UPDATE' : '');
    $rows = kwx_phone_read($db, $sql, [$uid]);
    return $rows[0] ?? null;
}

function kwx_phone_log(Database $db, string $phone, ?int $uid, string $action, string $note, int $operator): void
{
    kwx_phone_write($db,
        'INSERT INTO user_phone_blacklist_log (phone, source_uid, action, note, created_by) VALUES (?, ?, ?, ?, ?)',
        [$phone, $uid, $action, $note, $operator]);
}

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    kwx_phone_out(405, '请求方法不支持', [], 405);
}
$token = $_COOKIE[AUTH_COOKIE] ?? '';
if (!is_string($token) || $token === '' || strlen($token) > 512) {
    kwx_phone_out(1001, '未登录或会话已过期', [], 401);
}

$db = null;
$transaction = false;
try {
    $db = new Database();
    $db->getConnection()->set_charset('utf8mb4');
    // 与后台 api/auth/me.php 保持一致，兼容旧库没有 session_expires 的情况。
    $authSql = 'SELECT id, role_id FROM admin_users WHERE session_token = ?';
    if (auth_has_column($db, 'admin_users', 'session_expires')) {
        $authSql .= ' AND session_expires > NOW()';
    }
    $admin = kwx_phone_read($db, $authSql . ' LIMIT 1', [$token])[0] ?? null;
    if (!$admin) kwx_phone_out(1001, '未登录或会话已过期', [], 401);
    if (!in_array((int)$admin['role_id'], [1, 2], true)) {
        kwx_phone_out(403, '仅平台管理员可查看及管理手机号黑名单', [], 403);
    }
    $operator = (int)$admin['id'];
    $canManage = (int)$admin['role_id'] === 1;
    // 会话令牌和 CSRF 令牌分离；无数据库令牌/密钥泄露，无跨域接口。
    $csrf = hash_hmac('sha256', 'kwx-admin-phone-blacklist-v1', $token);

    if ($method === 'GET') {
        $action = $_GET['action'] ?? 'list';
        if ($action === 'status') {
            $raw = $_GET['uids'] ?? '';
            $items = is_string($raw) ? explode(',', $raw, 51) : [];
            if (!$items || count($items) > 50) kwx_phone_out(400, '每次最多查询 50 个用户', [], 400);
            $uids = [];
            foreach ($items as $item) {
                $uid = kwx_phone_uid($item);
                if ($uid === null) kwx_phone_out(400, 'UID 格式错误', [], 400);
                $uids[$uid] = $uid;
            }
            $uids = array_values($uids);
            $placeholders = kwx_blacklist_placeholders(count($uids));
            $users = kwx_phone_read($db, "SELECT uid, phone_number FROM users WHERE uid IN ($placeholders)", $uids);
            $phones = [];
            foreach ($users as $user) {
                $phone = kwx_blacklist_normalize_phone($user['phone_number']);
                if ($phone !== null) $phones[] = $phone;
            }
            $phones = array_values(array_unique($phones));
            $scope = "source_uid IN ($placeholders)";
            $params = $uids;
            if ($phones) {
                $scope .= ' OR phone IN (' . kwx_blacklist_placeholders(count($phones)) . ')';
                $params = array_merge($params, $phones);
            }
            $rows = kwx_phone_read($db, "SELECT phone, source_uid FROM user_phone_blacklist WHERE $scope", $params);
            $blocked = [];
            $linked = [];
            foreach ($rows as $row) {
                $blocked[$row['phone']] = true;
                if ($row['source_uid'] !== null) $linked[(int)$row['source_uid']][$row['phone']] = true;
            }
            $data = [];
            foreach ($users as $user) {
                $uid = (int)$user['uid'];
                $phone = kwx_blacklist_normalize_phone($user['phone_number']);
                $currentBlocked = $phone !== null && isset($blocked[$phone]);
                $associated = $linked[$uid] ?? [];
                if ($currentBlocked) $associated[$phone] = true;
                $data[] = ['uid' => $uid, 'current_blocked' => $currentBlocked, 'count' => count($associated)];
            }
            kwx_phone_out(0, 'ok', ['users' => $data]);
        }
        if ($action !== 'list') kwx_phone_out(405, '读取仅支持名单与状态查询', [], 405);

        $uid = null;
        $target = null;
        $params = [];
        $conditions = [];
        if (isset($_GET['uid']) && $_GET['uid'] !== '') {
            $uid = kwx_phone_uid($_GET['uid']);
            if ($uid === null) kwx_phone_out(400, 'UID 格式错误', [], 400);
            $target = kwx_phone_user($db, $uid);
            if (!$target) kwx_phone_out(404, '用户不存在', [], 404);
            $phone = kwx_blacklist_normalize_phone($target['phone_number']);
            $conditions[] = $phone === null ? 'b.source_uid = ?' : '(b.source_uid = ? OR b.phone = ?)';
            $params[] = $uid;
            if ($phone !== null) $params[] = $phone;
            $target['canonical_phone'] = $phone;
            $target['protected'] = in_array($uid, KWX_PHONE_PROTECTED_UIDS, true);
            $target['current_blocked'] = $phone !== null && count(kwx_phone_read($db, 'SELECT phone FROM user_phone_blacklist WHERE phone = ?', [$phone])) > 0;
        }
        $q = $_GET['q'] ?? '';
        if (!is_string($q) || strlen($q) > 200) kwx_phone_out(400, '搜索内容格式错误或过长', [], 400);
        $q = trim($q);
        if ($q !== '') {
            // 转义 LIKE 通配符；数字可搜索 UID 或手机号，文字可搜索备注。
            $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q) . '%';
            $normalized = kwx_blacklist_normalize_phone($q);
            $phoneLike = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $normalized ?? $q) . '%';
            $conditions[] = "(b.phone LIKE ? ESCAPE '!' OR CAST(b.source_uid AS CHAR) = ? OR b.note LIKE ? ESCAPE '!')";
            array_push($params, $phoneLike, $q, $like);
        }
        $page = max(1, min(1000000, (int)($_GET['page'] ?? 1)));
        $limit = max(10, min(100, (int)($_GET['limit'] ?? 20)));
        $where = $conditions ? ' WHERE ' . implode(' AND ', $conditions) : '';
        $count = (int)(kwx_phone_read($db, 'SELECT COUNT(*) AS cnt FROM user_phone_blacklist b' . $where, $params)[0]['cnt'] ?? 0);
        $page = min($page, max(1, (int)ceil($count / $limit)));
        $offset = ($page - 1) * $limit;
        // LIMIT/OFFSET are bounded, validated integers; remaining values are bound.
        $rows = kwx_phone_read($db,
            'SELECT b.phone, b.source_uid, b.note, b.created_by, b.created_at, a.username AS operator_name
             FROM user_phone_blacklist b LEFT JOIN admin_users a ON a.id = b.created_by' . $where .
            " ORDER BY b.created_at DESC, b.phone ASC LIMIT $offset, $limit", $params);
        kwx_phone_out(0, 'ok', ['list' => $rows, 'count' => $count, 'page' => $page, 'limit' => $limit,
            'target' => $target, 'can_manage' => $canManage, 'csrf_token' => $canManage ? $csrf : null]);
    }

    if (!$canManage) kwx_phone_out(403, '只有一级管理员可新增或解除全局手机号拉黑', [], 403);
    $provided = $_SERVER['HTTP_X_PHONE_BLACKLIST_CSRF'] ?? '';
    if (strtolower($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') === 'cross-site' ||
        !is_string($provided) || !hash_equals($csrf, $provided)) {
        kwx_phone_out(419, '页面校验已失效，请刷新后重试', [], 419);
    }
    if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') {
        kwx_phone_out(400, '请求格式错误', [], 400);
    }
    $raw = file_get_contents('php://input', false, null, 0, 16385);
    $input = is_string($raw) && strlen($raw) <= 16384 ? json_decode($raw, true) : null;
    if (!is_array($input) || ($input['confirmed'] ?? false) !== true ||
        !in_array($input['action'] ?? '', ['add', 'remove'], true)) {
        kwx_phone_out(400, '缺少有效操作或确认信息', [], 400);
    }

    if ($input['action'] === 'remove') {
        $phone = kwx_blacklist_normalize_phone($input['phone'] ?? null);
        if ($phone === null) kwx_phone_out(400, '手机号格式错误', [], 400);
        $db->beginTransaction();
        $transaction = true;
        $rows = kwx_phone_read($db, 'SELECT phone, source_uid, note FROM user_phone_blacklist WHERE phone = ? FOR UPDATE', [$phone]);
        if (!$rows) {
            $db->rollBack();
            $transaction = false;
            kwx_phone_out(409, '该号码已不在黑名单中，请刷新核对', [], 409);
        }
        $row = $rows[0];
        if (kwx_phone_write($db, 'DELETE FROM user_phone_blacklist WHERE phone = ?', [$phone]) !== 1) {
            throw new RuntimeException('取消拉黑状态变化');
        }
        kwx_phone_log($db, $phone, $row['source_uid'] === null ? null : (int)$row['source_uid'], 'remove', $row['note'], $operator);
        $db->commit();
        $transaction = false;
        kwx_phone_out(0, '已解除该手机号拉黑；未恢复已注销的账号');
    }

    $uid = null;
    if (isset($input['uid']) && $input['uid'] !== '' && $input['uid'] !== null) {
        $uid = kwx_phone_uid($input['uid']);
        if ($uid === null) kwx_phone_out(400, 'UID 格式错误', [], 400);
        if (in_array($uid, KWX_PHONE_PROTECTED_UIDS, true)) kwx_phone_out(403, '该用户为受保护账号，禁止拉黑', [], 403);
    }

    $numbers = $input['phones'] ?? null;
    if (!is_array($numbers) || count($numbers) > KWX_PHONE_MAX_BATCH) {
        kwx_phone_out(400, '每次最多提交 50 个手机号', [], 400);
    }
    $phones = [];
    foreach ($numbers as $key => $item) {
        $phone = kwx_blacklist_normalize_phone($item);
        if ($phone === null) kwx_phone_out(400, '第 ' . ((int)$key + 1) . ' 个手机号格式错误，未执行拉黑', [], 400);
        $phones[] = $phone;
    }
    $note = $input['note'] ?? null;
    if (!is_string($note) || trim($note) === '' || !preg_match('//u', $note) ||
        strlen($note) > 1020 || preg_match_all('/./us', $note) > 255) {
        kwx_phone_out(400, '请填写拉黑原因（最多255字）', [], 400);
    }
    $note = trim($note);

    $db->beginTransaction();
    $transaction = true;
    if ($uid !== null) {
        $target = kwx_phone_user($db, $uid, true);
        if (!$target) {
            $db->rollBack(); $transaction = false;
            kwx_phone_out(404, '用户不存在', [], 404);
        }
        $current = kwx_blacklist_normalize_phone($target['phone_number']);
        // 不信任页面上的历史手机号，始终按操作时数据库中的实际绑定号码处理。
        // 若自页面加载以来绑定发生变化，要求管理员先查看新号码，避免误封。
        if (!array_key_exists('expected_phone', $input) || $input['expected_phone'] !== $current) {
            $db->rollBack(); $transaction = false;
            kwx_phone_out(409, '用户当前绑定手机号已变化，请刷新页面确认后重试', [], 409);
        }
        if ($current !== null) $phones[] = $current;
    }
    $phones = array_values(array_unique($phones));
    if (!$phones || count($phones) > KWX_PHONE_MAX_BATCH) {
        $db->rollBack(); $transaction = false;
        kwx_phone_out(400, '请输入有效手机号（含当前绑定号码每次最多50个）', [], 400);
    }
    // 防止通过独立手机号添加绕过受保护 UID 限制。
    $expr = kwx_blacklist_phone_sql('phone_number');
    $ph = kwx_blacklist_placeholders(count($phones));
    $protectedUsers = kwx_phone_read($db,
        'SELECT uid, phone_number FROM users WHERE uid IN (10001, 10107, 10130) ORDER BY uid FOR UPDATE');
    foreach ($protectedUsers as $match) {
        if (in_array(kwx_blacklist_normalize_phone($match['phone_number']), $phones, true)) {
            $db->rollBack(); $transaction = false;
            kwx_phone_out(403, '本次号码中存在受保护账号绑定的手机号，整批未执行', [], 403);
        }
    }
    $added = 0;
    $duplicates = 0;
    foreach ($phones as $phone) {
        $affected = kwx_phone_write($db,
            'INSERT INTO user_phone_blacklist (phone, source_uid, note, created_by) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE phone = VALUES(phone)',
            [$phone, $uid, $note, $operator]);
        if ($affected > 0) {
            ++$added;
            kwx_phone_log($db, $phone, $uid, 'add', $note, $operator);
        } else {
            ++$duplicates;
        }
    }
    // 每个受影响账号使用独立的高强度随机 token，注销已有 APP 登录态；
    // 不触碰 deleted、余额、订单等数据，且保留原 last_login。
    $revoked = 0;
    // Normalize-and-scan without FOR UPDATE: locking on this non-indexed expression
    // would hold locks on every users row. Then lock only matched UID rows and
    // recheck each actual phone before rotating, in case a binding changed.
    $matches = kwx_phone_read($db, "SELECT uid FROM users WHERE $expr IN ($ph) ORDER BY uid", $phones);
    foreach (array_chunk($matches, 100) as $chunk) {
        $ids = array_map(static function (array $row): int { return (int)$row['uid']; }, $chunk);
        $idPh = kwx_blacklist_placeholders(count($ids));
        $locked = kwx_phone_read($db, "SELECT uid, phone_number FROM users WHERE uid IN ($idPh) ORDER BY uid FOR UPDATE", $ids);
        foreach ($locked as $match) {
            if (!in_array(kwx_blacklist_normalize_phone($match['phone_number']), $phones, true)) continue;
            $revoked += kwx_phone_write($db, 'UPDATE users SET token = ?, last_login = last_login WHERE uid = ?',
                [bin2hex(random_bytes(32)), (int)$match['uid']]);
        }
    }
    $db->commit();
    $transaction = false;
    kwx_phone_out(0, '手机号黑名单已保存', ['added' => $added, 'duplicates' => $duplicates, 'revoked_accounts' => $revoked]);
} catch (Throwable $e) {
    if ($transaction && $db) {
        try { $db->rollBack(); } catch (Throwable $ignored) {}
    }
    // Do not log bound phone, note, token, request body or thrown SQL details.
    error_log('[kwx-phone-blacklist] database/API failure: ' . get_class($e));
    kwx_phone_out(500, '手机号黑名单操作失败，请先确认数据库迁移已执行并刷新核对后再试', [], 500);
}
