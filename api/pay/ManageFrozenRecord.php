<?php
declare(strict_types=1);

require_once __DIR__ . '/../Database.php';
require_once __DIR__ . '/../RedisHelper.php';
require_once __DIR__ . '/../lib/kwx_guard.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
date_default_timezone_set('Asia/Shanghai');

function kwxFreezeResponse(int $code, string $msg, array $data = [], int $http = 200): void
{
    http_response_code($http);
    echo json_encode(['code' => $code, 'msg' => $msg, 'data' => $data], JSON_UNESCAPED_UNICODE);
    exit;
}

function kwxFreezeId($value): ?int
{
    if (!is_int($value) && !is_string($value)) return null;
    if (!preg_match('/^[1-9][0-9]{0,9}$/D', (string)$value)) return null;
    $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
    return $id === false ? null : (int)$id;
}

function kwxFreezeMoney($value): ?string
{
    // Only positive, finite amounts at cent precision are eligible for release.
    if (!is_string($value) && !is_int($value) && !is_float($value)) return null;
    if (!is_numeric($value)) return null;
    $num = (float)$value;
    if (!is_finite($num) || $num <= 0 || $num > 999999999999.99) return null;
    $cents = round($num * 100);
    if ($cents < 1 || abs($num * 100 - $cents) > 0.0001) return null;
    return number_format($num, 2, '.', '');
}

function kwxFreezeVersion(int $venueId, int $banId, string $raw): string
{
    return hash('sha256', $venueId . '|' . $banId . '|' . $raw);
}

function kwxFreezeAuditRows(Database $db, int $venueId): ?array
{
    try {
        $rows = $db->query(
            'SELECT request_id, ban_id, admin_user_id, frozen_amount, reason, status, outcome, created_at, completed_at
             FROM kwx_manual_freeze_releases WHERE venue_id = ? ORDER BY id DESC LIMIT 30',
            [$venueId]
        );
        return is_array($rows) ? $rows : null;
    } catch (Throwable $e) {
        error_log('[kwx-freeze-release] audit read unavailable');
        return null;
    }
}

function kwxFreezeBlockedRecords(Database $db, int $venueId): ?array
{
    try {
        $rows = $db->query(
            "SELECT DISTINCT ban_id FROM kwx_manual_freeze_releases
             WHERE venue_id = ? AND status IN ('pending','released')",
            [$venueId]
        );
        if (!is_array($rows)) return null;
        $blocked = [];
        foreach ($rows as $row) $blocked[(int)$row['ban_id']] = true;
        return $blocked;
    } catch (Throwable $e) {
        return null;
    }
}

function kwxFreezeFinishAudit(Database $db, string $requestId, string $status, string $outcome): bool
{
    try {
        $updated = $db->query(
            "UPDATE kwx_manual_freeze_releases SET status = ?, outcome = ?, completed_at = ?
             WHERE request_id = ? AND status = 'pending'",
            [$status, $outcome, date('Y-m-d H:i:s'), $requestId],
            true
        );
        return $updated === 1;
    } catch (Throwable $e) {
        error_log('[kwx-freeze-release] audit completion unavailable request=' . $requestId);
        return false;
    }
}

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    kwxFreezeResponse(405, '不支持该请求方式', [], 405);
}

$redis = null;

try {
    // Reuse the current platform authentication and exact-token guard; never trust role or
    // operator identity supplied by the browser.
    $token = $_COOKIE['session_token'] ?? '';
    $strictUser = kwxGuardUser($token);
    if (!in_array((int)$strictUser['role_id'], [1, 2], true)) {
        kwxFreezeResponse(403, '仅平台管理员可查看或处理冻结明细', [], 403);
    }

    $db = new Database();
    $actor = $db->getUserBySessionToken($token);
    if (!$actor || (int)$actor['id'] !== (int)$strictUser['id']
        || !in_array((int)$actor['role_id'], [1, 2], true)) {
        kwxFreezeResponse(403, '会话无效，请重新登录', [], 403);
    }
    if (!empty($actor['session_expires'])) {
        $expires = strtotime((string)$actor['session_expires']);
        if ($expires === false || $expires <= time()) {
            kwxFreezeResponse(401, '会话已过期，请重新登录', [], 401);
        }
    }
    $actorId = (int)$strictUser['id'];

    if ($method === 'POST') {
        // This financial mutation is only supported from the main admin origin.
        if (($_SERVER['HTTP_ORIGIN'] ?? '') !== 'https://open.kwxapp.cn'
            || (isset($_SERVER['HTTP_SEC_FETCH_SITE']) && $_SERVER['HTTP_SEC_FETCH_SITE'] !== 'same-origin')) {
            kwxFreezeResponse(403, '请求来源无效', [], 403);
        }
        if (!preg_match('/^application\/json(?:\s*;|$)/i', (string)($_SERVER['CONTENT_TYPE'] ?? ''))) {
            kwxFreezeResponse(415, '请求格式无效', [], 415);
        }
        $body = file_get_contents('php://input', false, null, 0, 8193);
        if (!is_string($body) || strlen($body) > 8192) {
            kwxFreezeResponse(400, '请求内容无效', [], 400);
        }
        $input = json_decode($body, true);
        if (!is_array($input)) kwxFreezeResponse(400, '请求内容无效', [], 400);
    } else {
        $input = $_GET;
    }

    $venueId = kwxFreezeId($input['venue_id'] ?? null);
    if ($venueId === null) kwxFreezeResponse(400, '场地参数无效', [], 400);
    $venues = $db->query('SELECT id, venue_name FROM venues WHERE id = ? LIMIT 1', [$venueId]);
    if (!is_array($venues)) kwxFreezeResponse(503, '场地读取失败，请刷新', [], 503);
    if (!$venues) kwxFreezeResponse(404, '场地不存在', [], 404);

    $redis = new RedisHelper();
    $redis->connect();
    $redis->selectDb(1);
    $native = $redis->getNative();

    if ($method === 'GET') {
        $native->setOption(Redis::OPT_SCAN, Redis::SCAN_RETRY);
        $keys = array_unique($redis->scan('venue:' . $venueId . ':frozen:*', 200));
        if (count($keys) > 500) kwxFreezeResponse(503, '该场地冻结记录较多，请联系管理员核对', [], 503);
        $history = kwxFreezeAuditRows($db, $venueId);
        $blocked = kwxFreezeBlockedRecords($db, $venueId);
        $auditAvailable = $history !== null && $blocked !== null;
        $mfaStatus = kwxGuardCall('status', $actorId);
        $mfaReady = ($mfaStatus['state'] ?? '') === 'active';
        $records = [];
        foreach ($keys as $key) {
            if (!preg_match('/^venue:' . $venueId . ':frozen:([1-9][0-9]{0,9})$/D', (string)$key, $matches)) continue;
            $banId = kwxFreezeId($matches[1]);
            if ($banId === null) continue;
            $raw = $redis->get($key);
            if ($raw === false || $raw === null) continue;
            $amount = kwxFreezeMoney($raw);
            $ttl = $redis->ttl($key);
            if ($ttl === -2) continue;
            $meta = $db->query('SELECT id, created_at FROM venue_bans WHERE id = ? AND venue_id = ? LIMIT 1', [$banId, $venueId]);
            if (!is_array($meta)) kwxFreezeResponse(503, '冻结来源核验失败，请刷新', [], 503);
            $note = '';
            if (!$meta) $note = '封禁来源待核对';
            elseif ($amount === null) $note = '冻结金额异常，禁止手动解冻';
            elseif (!$auditAvailable) $note = '手动解冻审计账不可用';
            elseif (isset($blocked[$banId])) $note = '已有已解冻或待核对的操作记录';
            elseif (!$mfaReady) $note = '须先绑定独立验证器，或等待验证服务恢复';
            $records[] = [
                'ban_id' => $banId,
                'amount' => $amount,
                'created_at' => $meta[0]['created_at'] ?? null,
                'expires_at' => is_int($ttl) && $ttl >= 0 ? time() + $ttl : null,
                'no_expiry' => $ttl === -1,
                'can_release' => $note === '',
                'release_note' => $note,
                'record_version' => $note === '' ? kwxFreezeVersion($venueId, $banId, (string)$raw) : null,
            ];
        }
        usort($records, static function (array $a, array $b): int {
            return ($a['expires_at'] ?? PHP_INT_MAX) <=> ($b['expires_at'] ?? PHP_INT_MAX)
                ?: $a['ban_id'] <=> $b['ban_id'];
        });
        kwxFreezeResponse(0, '查询成功', [
            'venue_id' => $venueId,
            'venue_name' => (string)$venues[0]['venue_name'],
            'audit_available' => $auditAvailable,
            'mfa_ready' => $mfaReady,
            'records' => $records,
            'history' => $history ?? [],
        ]);
    }

    $banId = kwxFreezeId($input['ban_id'] ?? null);
    $version = $input['record_version'] ?? null;
    $reason = is_string($input['reason'] ?? null) ? trim($input['reason']) : '';
    if ($banId === null || !is_string($version) || !preg_match('/^[a-f0-9]{64}$/D', $version)
        || !preg_match('/^.{3,200}$/uD', $reason) || preg_match('/[\x00-\x1f\x7f]/', $reason)
        || ($input['confirmed'] ?? null) !== true) {
        kwxFreezeResponse(400, '请选择一笔冻结记录，填写3至200字解冻原因并确认', [], 400);
    }

    // Require the ban record to belong to this exact venue, even for platform admins.
    $meta = $db->query('SELECT id FROM venue_bans WHERE id = ? AND venue_id = ? LIMIT 1', [$banId, $venueId]);
    if (!is_array($meta)) kwxFreezeResponse(503, '封禁来源核验失败', [], 503);
    if (!$meta) kwxFreezeResponse(409, '冻结来源不一致，禁止手动解冻', [], 409);

    $blocked = kwxFreezeBlockedRecords($db, $venueId);
    if ($blocked === null) kwxFreezeResponse(503, '审计账不可用，禁止手动解冻', [], 503);
    if (isset($blocked[$banId])) kwxFreezeResponse(409, '该笔已有解冻或待核对记录，请先核对', [], 409);

    $key = 'venue:' . $venueId . ':frozen:' . $banId;
    $raw = $redis->get($key);
    $ttl = $redis->ttl($key);
    if ($raw === false || $raw === null || $ttl === -2) {
        kwxFreezeResponse(409, '冻结记录已不存在或已到期，请刷新', [], 409);
    }
    $amount = kwxFreezeMoney($raw);
    if ($amount === null || !is_int($ttl) || $ttl < -1
        || !hash_equals(kwxFreezeVersion($venueId, $banId, (string)$raw), $version)) {
        kwxFreezeResponse(409, '冻结记录已变化或金额异常，请刷新核对', [], 409);
    }

    // Manual release is stricter than any observation-only MFA rollout: the independent
    // verification service must confirm active enrollment AND this operation's fresh code.
    $otp = $_SERVER['HTTP_X_KWX_OTP'] ?? '';
    if (!is_string($otp) || !preg_match('/^[0-9]{6}$/D', $otp)) {
        kwxFreezeResponse(4601, '请填写独立验证器的6位动态码');
    }
    $status = kwxGuardCall('status', $actorId);
    if (($status['state'] ?? '') !== 'active') {
        kwxFreezeResponse(4601, '须先绑定独立验证器，或等待验证服务恢复，才能手动解冻');
    }
    $verified = kwxGuardCheck($strictUser, 'step', $otp);
    if (!is_array($verified) || empty($verified['ok']) || ($verified['state'] ?? '') !== 'active') {
        kwxFreezeResponse(4601, '动态码验证未完成，禁止手动解冻');
    }

    // Store the reason, actor and exact amount durably before any Redis modification.
    // A pending row remains available for reconciliation if the Redis or SQL connection fails.
    $requestId = bin2hex(random_bytes(16));
    $inserted = $db->query(
        'INSERT INTO kwx_manual_freeze_releases
         (request_id, venue_id, ban_id, admin_user_id, frozen_amount, ttl_before, reason, status, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [$requestId, $venueId, $banId, $actorId, $amount, $ttl, $reason, 'pending', date('Y-m-d H:i:s')],
        true
    );
    if ($inserted !== 1) kwxFreezeResponse(503, '未能保存审计记录，未执行解冻', [], 503);

    // Compare the exact value again and only release this one server-generated key.
    // A durable audit entry already exists; a separate receipt aids reconciliation if
    // the DB status update cannot be acknowledged after successful release.
    $receipt = 'kwx:manual-freeze-release:receipt:' . $requestId;
    $recordReceipt = 'kwx:manual-freeze-release:record:' . $venueId . ':' . $banId;
    $script = <<<'LUA'
local current = redis.call('GET', KEYS[1])
if not current then return 0 end
if current ~= ARGV[1] then return -1 end
if redis.call('EXISTS', KEYS[2]) == 1 or redis.call('EXISTS', KEYS[3]) == 1 then return -3 end
redis.call('SET', KEYS[2], ARGV[2], 'EX', 7776000)
redis.call('SET', KEYS[3], ARGV[2], 'EX', 7776000)
local removed = redis.call('DEL', KEYS[1])
if removed ~= 1 then
    redis.call('DEL', KEYS[2])
    redis.call('DEL', KEYS[3])
    return 0
end
return 1
LUA;
    try {
        $result = $native->eval($script, [$key, $receipt, $recordReceipt, (string)$raw, $requestId], 3);
    } catch (Throwable $e) {
        error_log('[kwx-freeze-release] pending Redis outcome request=' . $requestId);
        kwxFreezeResponse(409, '结果待核对，请勿重复提交，联系管理员核对审计记录', ['request_id' => $requestId], 409);
    }

    if ($result === 1) {
        if (!kwxFreezeFinishAudit($db, $requestId, 'released', 'manual_release')) {
            kwxFreezeResponse(409, '解冻操作结果待核对，请勿重复提交', ['request_id' => $requestId], 409);
        }
        kwxFreezeResponse(0, '该笔冻结已解除，不增加账户余额', ['request_id' => $requestId, 'amount' => $amount]);
    }
    if ($result === 0 || $result === -1) {
        $outcome = $result === 0 ? 'record_absent_or_expired' : 'record_changed';
        if (!kwxFreezeFinishAudit($db, $requestId, 'not_applied', $outcome)) {
            kwxFreezeResponse(409, '结果待核对，请勿重复提交', ['request_id' => $requestId], 409);
        }
        kwxFreezeResponse(409, '该笔记录已到期或变化，未执行本次解冻，请刷新', ['request_id' => $requestId], 409);
    }
    error_log('[kwx-freeze-release] unexpected result request=' . $requestId);
    kwxFreezeResponse(409, '操作结果待核对，请勿重复提交', ['request_id' => $requestId], 409);
} catch (Throwable $e) {
    // Do not expose SQL, Redis details, credentials or OTPs to the browser.
    error_log('[kwx-freeze-release] operation unavailable');
    kwxFreezeResponse(503, '冻结处理暂不可用，请刷新；如已提交解冻请先核对审计记录', [], 503);
}
