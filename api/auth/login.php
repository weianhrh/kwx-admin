<?php
declare(strict_types=1);

require_once __DIR__ . '/_common.php';
require_once __DIR__ . '/../lib/kwx_login_lock.php';
auth_json_headers();
auth_handle_options();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    auth_out(1, '请使用 POST 登录');
}

$data = auth_request_data();
$username = trim((string)($data['username'] ?? $data['account'] ?? ''));
$password = trim((string)($data['password'] ?? ''));
$ip = auth_client_ip();
$userAgent = (string)($_SERVER['HTTP_USER_AGENT'] ?? 'unknown');

$redis = auth_redis();
require_once '/www/secure/rc-parts/admin-step-20261225.php';
$step = new AdminLoginStep($redis ? $redis->getNative() : null,'kw',$data);
if ($step->pending()) {
    $username=$step->name();
    $password='';
}
if ($username === '' || (!$step->pending() && $password === '')) {
    auth_out(1, '用户名或密码不能为空');
}


kwx_login_gate($redis,$ip,$username);
$loginLock = new KwxLoginLock($redis, $username, $ip);
$loginLock->check();

$db = new Database();
$rows = $db->query('SELECT * FROM admin_users WHERE username = ? LIMIT 1', [$username]);
if (!is_array($rows)) {
    error_log('[kwx-auth] account lookup unavailable');
    $db->close();
    auth_out(1, '登录服务暂不可用，请稍后再试');
}
$user = $rows[0] ?? null;
if ($user) {
    $loginLock->useIdentity((string)$user['username']);
    $loginLock->check();
}
$dummyHash = '$2y$10$usesomesaltystringforequaldelay123456789012345678901234';
$hash = $user['password'] ?? $dummyHash;
$valid = $step->pending() ? $step->matches($user) : (is_string($hash) && password_verify($password, $hash));

// Incident 2026-12-22: deny sign-in for the two accounts created by the intruder.
if (in_array((int)($user['id'] ?? 0), [213, 214], true)) $valid = false;
if ($user && $valid) {
    $user = kwx_mcn_user_context($db, $user);
    if (!$user) auth_out(1003, '机构已停用或尚未绑定场地');

    require_once __DIR__.'/../lib/kwx_guard.php';
    $loginRow=$user;
    $role=(int)$loginRow['role_id'];
    $verification='';
    if (in_array($role,[1,2],true)) {
        $policy=kwxGuardCall('status',(int)$loginRow['id']);
        if (empty($policy['ok']) || !in_array($policy['state']??'', ['active','pending'],true)) {
            AdminLoginStep::reply('无法确认登录验证状态，请联系管理员。');
        }
        $optional=$role===2 && $policy['state']==='pending';
        if (!$step->pending()) {
            $step->issue($loginRow,$optional);
        } else {
            $skip=$optional && $step->optional() && ($data['action']??'')==='continue';
            if (!$skip) {
                $verification=$data['verification']??'';
                if (!is_string($verification) || !preg_match('/^[0-9]{6}$/D',$verification)) {
                    AdminLoginStep::reply('请填写六位动态码。',[],4601);
                }
            }
        }
    }
    if (kwxGuardLogin(
        $user,
        $verification,
        static function () use ($loginLock, $user): void { try { @include_once __DIR__.'/../lib/kwx_observe.php'; if (function_exists('kwxObserveLogin')) kwxObserveLogin($user,'mfa','main'); } catch (Throwable $ignoredObs) { error_log('[kwx-observe] skipped'); } $loginLock->failure(); },
        static function () use ($loginLock,$step): void { if ($step->pending()) $step->consume(); $loginLock->verified(); }
    )) {
        if($db->query('UPDATE admin_users SET session_token=NULL WHERE id=? AND BINARY password=BINARY ? AND role_id=?',[$user['id'],$user['password'],$user['role_id']],true)===false) kwxGuardFail('error');
    }

    // 同一账号的多个浏览器共用一个有效 Token，避免后登录挤掉先登录。
    // 使用数据库原子更新，避免两个浏览器首次同时登录时互相覆盖 Token。
    $candidateToken = bin2hex(random_bytes(32));
    if (auth_has_column($db, 'admin_users', 'session_expires')) {
        $db->query(
            "UPDATE admin_users
             SET session_token = CASE
                    WHEN session_token IS NULL
                      OR session_token = ''
                      OR session_expires IS NULL
                      OR session_expires <= NOW()
                    THEN ?
                    ELSE session_token
                 END,
                 session_expires = DATE_ADD(NOW(), INTERVAL 30 DAY)
             WHERE id = ? AND BINARY password=BINARY ? AND role_id=?",
            [$candidateToken, (string)$user['id'], $user['password'], $user['role_id']],
            true
        );
    } else {
        $db->query(
            "UPDATE admin_users
             SET session_token = CASE
                    WHEN session_token IS NULL OR session_token = '' THEN ?
                    ELSE session_token
                 END
             WHERE id = ? AND BINARY password=BINARY ? AND role_id=?",
            [$candidateToken, (string)$user['id'], $user['password'], $user['role_id']],
            true
        );
    }

    // 必须重新读取数据库中的最终 Token；并发登录时可能使用的是另一请求先写入的 Token。
    $tokenRows = $db->query(
        'SELECT session_token FROM admin_users WHERE id = ? AND BINARY password=BINARY ? AND role_id=? LIMIT 1',
        [(string)$user['id'], $user['password'], $user['role_id']]
    );
    $token = trim((string)($tokenRows[0]['session_token'] ?? ''));
    if ($token === '') {
        $db->close();
        if ($redis) {
            $redis->close();
        }
        auth_out(1, '登录会话创建失败，请稍后重试');
    }

    auth_set_cookie($token);
    $db->close();
    if ($redis) {
        $redis->close();
    }
    try { @include_once __DIR__.'/../lib/kwx_observe.php'; if (function_exists('kwxObserveLogin')) kwxObserveLogin(($user ?? []),'ok','main'); } catch (Throwable $ignoredObs) { error_log('[kwx-observe] skipped'); }
    error_log(sprintf('[kwx-auth] success admin_id=%d peer=%s', $user['id'], $ip));
    auth_out(0, '登录成功', [
        'access_token' => $token,
        'user' => auth_user_payload($user),
    ]);
}

try { @include_once __DIR__.'/../lib/kwx_observe.php'; if (function_exists('kwxObserveLogin')) kwxObserveLogin(($user ?? []),'password','main'); } catch (Throwable $ignoredObs) { error_log('[kwx-observe] skipped'); }
error_log(sprintf('[kwx-auth] failed admin_id=%d peer=%s', $user['id'] ?? 0, $ip));
$remaining = $loginLock->failure();
$db->close();
if ($redis) {
    $redis->close();
}
auth_out(1, '用户名或密码错误，还可尝试 ' . $remaining . ' 次');
