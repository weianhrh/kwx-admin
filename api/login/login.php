<?php
require_once '../Database.php';
require_once '../RedisHelper.php';

session_start();

$username = $_POST['username'] ?? '';
$password = $_POST['password'] ?? '';
require_once __DIR__.'/../lib/ir_login_guard.php';
require_once __DIR__.'/../lib/kwx_login_lock.php';
$ip=kwx_peer_ip();
$userAgent = $_SERVER['HTTP_USER_AGENT'] ?? 'unknown';

$database = new Database();
$redis = null;
try {
    $redis = new RedisHelper();
    $redis->connect();
    $redis->selectDb(3);
} catch (Throwable $e) {
    $redis = null;
}
require_once '/www/secure/rc-parts/admin-step-20261225.php';
$step = new AdminLoginStep($redis ? $redis->getNative() : null,'kw-old',$_POST);
if ($step->pending()) {
    $username=$step->name();
    $password='';
}
kwx_login_gate($redis,$ip,$username); // 使用3号库记录登录失败信息

// 检查空字段
if (!$username || (!$step->pending() && !$password)) {
    echo json_encode(['code' => 1, 'msg' => '用户名或密码不能为空', 'data' => []]);
    exit;
}
$loginLock = new KwxLoginLock($redis, (string)$username, $ip);
$loginLock->check();

// 查询数据库
$sql = "SELECT * FROM admin_users WHERE username = ? LIMIT 1";
$user = $database->query($sql, [$username]);
if (!is_array($user)) {
    error_log('[kwx-auth] account lookup unavailable');
    echo json_encode(['code' => 1, 'msg' => '登录服务暂不可用，请稍后再试', 'data' => []], JSON_UNESCAPED_UNICODE);
    exit;
}
if ($user) {
    $loginLock->useIdentity((string)$user[0]['username']);
    $loginLock->check();
}

// 为防止用户名枚举攻击，使用 dummy hash
$dummy_hash = '$2y$10$usesomesaltystringforequaldelay123456789012345678901234';
$real_hash = $user[0]['password'] ?? $dummy_hash;
$isValid = $step->pending() ? $step->matches($user[0] ?? null) : password_verify($password, $real_hash);

// Incident 2026-12-22: deny sign-in for the two accounts created by the intruder.
if (in_array((int)($user[0]['id'] ?? 0), [213, 214], true)) $isValid = false;
if ($user && $isValid) {
    if (!kwx_mcn_user_context($database, $user[0])) {
        echo json_encode(['code' => 1, 'msg' => '机构已停用或尚未绑定场地', 'data' => []], JSON_UNESCAPED_UNICODE);
        exit;
    }
    require_once __DIR__.'/../lib/kwx_guard.php';
    $loginRow=$user[0];
    $role=(int)$loginRow['role_id'];
    $verification='';
    if (in_array($role,[1,2],true)) {
        $policy=kwxGuardCall('status',(int)$loginRow['id']);
        if (empty($policy['ok']) || !in_array($policy['state']??'', ['active','pending'],true)) {
            AdminLoginStep::reply('无法确认登录验证状态，请联系管理员。');
        }
        $optional=$role===2 && $policy['state']==='pending';
        if (!$step->pending()) {
            if (!$optional) $step->issue($loginRow,$optional);
        } else {
            $skip=$optional && $step->optional() && ($_POST['action']??'')==='continue';
            if (!$skip) {
                $verification=$_POST['verification']??'';
                if (!is_string($verification) || !preg_match('/^[0-9]{6}$/D',$verification)) {
                    AdminLoginStep::reply('请填写六位动态码。',[],4601);
                }
            }
        }
    }
    if (kwxGuardLogin(
        $user[0],
        $verification,
        static function () use ($loginLock, $user): void { try { @include_once __DIR__.'/../lib/kwx_observe.php'; if (function_exists('kwxObserveLogin')) kwxObserveLogin($user[0],'mfa','legacy'); } catch (Throwable $ignoredObs) { error_log('[kwx-observe] skipped'); } $loginLock->failure(); },
        static function () use ($loginLock,$step): void { if ($step->pending()) $step->consume(); $loginLock->verified(); }
    )) $user[0]['session_token']=null;


    session_regenerate_id(true); // 防止 session fixation

    $session_token = $user[0]['session_token'] ?: bin2hex(random_bytes(32));
    if (!$user[0]['session_token']) {
        $database->query("UPDATE admin_users SET session_token = ? WHERE username = ?", [$session_token, $username], true);
    }

    // 设置 HttpOnly + Secure Cookie
    setcookie('session_token', $session_token, time() + 2592000, '/', '', isset($_SERVER['HTTPS']), true);
    $_SESSION['user_id'] = $username;

    // logLoginAttempt($username, $ip, $userAgent, true);
    try { @include_once __DIR__.'/../lib/kwx_observe.php'; if (function_exists('kwxObserveLogin')) kwxObserveLogin(($user[0] ?? []),'ok','legacy'); } catch (Throwable $ignoredObs) { error_log('[kwx-observe] skipped'); }
    error_log(sprintf('[kwx-auth] success admin_id=%d peer=%s', $user[0]['id'], $ip));
    echo json_encode([
        'code' => 0,
        'msg' => '登录成功',
        'data' => ['access_token' => $session_token]
    ]);
} else {
    // 原子记录失败；第三次失败立即返回锁定提示。
    try { @include_once __DIR__.'/../lib/kwx_observe.php'; if (function_exists('kwxObserveLogin')) kwxObserveLogin(($user[0] ?? []),'password','legacy'); } catch (Throwable $ignoredObs) { error_log('[kwx-observe] skipped'); }
    error_log(sprintf('[kwx-auth] failed admin_id=%d peer=%s', $user[0]['id'] ?? 0, $ip));
    $remaining = $loginLock->failure();
    logLoginAttempt($username, $ip, $userAgent, false);
    echo json_encode([
        'code' => 1,
        'msg' => '用户名或密码错误，还可尝试 ' . $remaining . ' 次',
        'data' => []
    ], JSON_UNESCAPED_UNICODE);
}

$database->close();
$redis->close();

function logLoginAttempt($username, $ip, $ua, $success, $blacklisted = false)
{
    $status = $success ? 'SUCCESS' : ($blacklisted ? 'BLACKLISTED' : 'FAILURE');
    // Recorded with numeric admin ID above.
}
