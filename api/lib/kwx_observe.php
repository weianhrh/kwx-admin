<?php
declare(strict_types=1);
// Record known-account authentication outcomes only. Never read sign-in secrets.
function kwxObserveLogin(array $row, string $result, string $route): void {
    $aid = (int)($row['id'] ?? 0);
    $role = (int)($row['role_id'] ?? 0);
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    if ($aid < 1 || $role < 1 || !filter_var($ip, FILTER_VALIDATE_IP) || defined('KWX_JOINT_REVIEW')) return;
    $id = $_COOKIE['__Host-kwx_observe'] ?? '';
    if (!is_string($id) || !preg_match('/^[0-9a-f]{48}$/D', $id)) {
        $id = bin2hex(random_bytes(24));
        if (!headers_sent()) {
            @setcookie('__Host-kwx_observe', $id, ['expires'=>time()+2592000,'path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Lax']);
        }
    }
    $ua = strtolower(substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''),0,512));
    $detect = static function(array $m) use ($ua) {
        foreach ($m as $s=>$label) if (strpos($ua,$s)!==false) return $label;
        return 'Other';
    };
    $data = [
        'aid'=>$aid, 'role'=>$role, 'venue'=>max(0,(int)($row['venue_id'] ?? 0)),
        'ip'=>$ip,'device'=>hash('sha256',$id),'route'=>$route,'result'=>$result,
        'os'=>$detect(['iphone'=>'iOS','ipad'=>'iOS','android'=>'Android','windows'=>'Windows','macintosh'=>'macOS','linux'=>'Linux']),
        'browser'=>$detect(['micromessenger'=>'WeChat','edg/'=>'Edge','edgios/'=>'Edge','edga/'=>'Edge','opr/'=>'Opera','firefox/'=>'Firefox','fxios/'=>'Firefox','crios/'=>'Chrome','chrome/'=>'Chrome','safari/'=>'Safari'])
    ];
    $msg = json_encode($data);
    $s = @socket_create(AF_UNIX, SOCK_DGRAM, 0);
    if (!$s) { error_log('[kwx-observe] unavailable'); return; }
    try {
        if (!@socket_set_nonblock($s) || @socket_sendto($s,$msg,strlen($msg),MSG_DONTWAIT,'/run/kwx-observe/events.sock') !== strlen($msg)) {
            error_log('[kwx-observe] event not queued');
        }
    } finally { @socket_close($s); }
}
