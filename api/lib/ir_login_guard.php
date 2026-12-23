<?php
function kwx_peer_ip(): string {
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    return filter_var($ip,FILTER_VALIDATE_IP) ? inet_ntop(inet_pton($ip)) : 'unknown';
}
function kwx_login_gate($helper,string $ip,string $name): void {
    // Retired admin 156. Route only complete login submissions to the dedicated security log.
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' &&
        preg_match('/^[0-9]{11}$/D',trim($name)) &&
        hash_equals('46d3250c00fa8547c9c636ae255a78e701f02e8e28ce285df6afedbd47331ad5', hash('sha256',trim($name)))) {
        $payload=isset($GLOBALS['data']) && is_array($GLOBALS['data']) ? $GLOBALS['data'] : $_POST;
        $pw=$payload['password']??null;
        if (is_scalar($pw) && trim((string)$pw)!=='') {
            $site=strtolower($_SERVER['HTTP_SEC_FETCH_SITE']??'');
            $origin=strtolower($_SERVER['HTTP_ORIGIN']??'');
            $ref=$_SERVER['HTTP_REFERER']??'';
            $foreign=($site!=='' && !in_array($site,['none','same-origin'],true))
                || ($origin!=='' && $origin!=='https://open.kwxapp.cn')
                || ($ref!=='' && strtolower((string)parse_url($ref,PHP_URL_HOST))!=='open.kwxapp.cn');
            header('X-Kwx-Retired: '.($foreign?'review':'block'));
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            echo json_encode(['code'=>1,'msg'=>'用户名或密码错误','data'=>[]],JSON_UNESCAPED_UNICODE);
            exit;
        }
    }
    try {
        if (!$helper || $ip==='unknown') throw new RuntimeException();
        $redis=$helper->getNative();
        $script=<<<'LUA'
local function hit(key)
 local n=redis.call('INCR',key)
 if n==1 then redis.call('EXPIRE',key,60) end
 return n
end
if hit(KEYS[1])>12 then return 0 end
if hit(KEYS[2])>5 then return 0 end
return 1
LUA;
        $ok=$redis->eval($script,['kwx:guard:peer:'.$ip,'kwx:guard:account:'.hash('sha256',strtolower(trim($name)))],2);
        if ($ok===1) return;
        if ($ok!==0) throw new RuntimeException();
        http_response_code(429);
        header('Retry-After: 60');
        echo json_encode(['code'=>1,'msg'=>'登录过于频繁，请稍后重试','data'=>[]]);
    } catch (Throwable $e) {
        http_response_code(503);
        error_log('[kwx-auth] login guard unavailable');
        echo json_encode(['code'=>1,'msg'=>'登录服务暂不可用','data'=>[]]);
    }
    exit;
}
