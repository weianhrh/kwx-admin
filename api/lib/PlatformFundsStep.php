<?php
declare(strict_types=1);

// Manual platform writes only. Never grant a time-based grace period.
final class PlatformFundsStep {
    private const KWX = true;
    private const HOST = 'open.kwxapp.cn';
    private static function audit($event, $op, $id) {
        error_log(sprintf('[funds-step] op=%s actor=%d result=%s', $op, (int)$id, $event));
    }
    private static function stop($op,$id,$state) {
        $messages=[
            'session'=>'登录已过期，请重新登录',
            'role'=>'仅超级管理员可进行平台调账和退款',
            'request'=>'请从本平台后台重新提交操作',
            'amount'=>'日常赠送金额必须大于零',
            'required'=>'本次操作需输入超级管理员的 6 位动态码，请刷新页面后重试',
            'invalid'=>'动态码错误，请核对当前超管绑定的验证器和手机时间',
            'limited'=>'动态码错误次数过多，请稍后再试',
            'reused'=>'该动态码已经使用，请等待下一组',
            'unprovisioned'=>'当前超级管理员未完成独立动态码绑定',
            'offline'=>'暂时无法完成安全验证，本次操作未执行'
        ];
        if (!isset($messages[$state])) $state='offline';
        self::audit($state,$op,$id);
        $msg=$messages[$state];
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode(['code'=>$state==='session'?1001:($state==='role'?1002:4601),
            'funds_step_rejected'=>true,'success'=>false,'ok'=>false,'msg'=>$msg,'message'=>$msg,'error'=>$msg,'data'=>[]], JSON_UNESCAPED_UNICODE);
        exit;
    }
    private static function actor($db,$token,$op) {
        $sql=self::KWX
            ? 'SELECT id, role_id, 1 AS fresh FROM admin_users WHERE BINARY session_token=BINARY ? LIMIT 2'
            : 'SELECT id, role_id, (session_expires > NOW()) AS fresh FROM admin_users WHERE BINARY session_token=BINARY ? AND (session_expires IS NULL OR session_expires>NOW()) LIMIT 2';
        $rows=$db->query($sql,[$token]);
        if (!is_array($rows) || count($rows)!==1 || (int)$rows[0]['id']<=0) self::stop($op,0,'session');
        $id=(int)$rows[0]['id'];
        if (in_array($id,self::KWX?[213,214,218,219]:[206],true)) self::stop($op,$id,'role');
        return $rows[0];
    }
    public static function enforce(string $op): void {
        $method=$_SERVER['REQUEST_METHOD']??'';
        $policy=($op==='local_gift' && $method==='GET' && ($_GET['gift_policy']??'')==='1');
        if (!$policy && $method!=='POST') self::stop($op,0,'request');
        if (defined('KWX_JOINT_REVIEW')) self::stop($op,0,'role');
        $token=$_COOKIE['session_token']??null;
        if (!is_string($token) || trim($token)==='' || strlen($token)>255) self::stop($op,0,'session');
        $id=0;
        try {
            require_once __DIR__.'/../Database.php';
            $db=new Database();
            $row=self::actor($db,$token,$op);
            $id=(int)$row['id'];
            $role=(int)$row['role_id'];
            // The venue's normal positive gift still uses its existing scope and limits.
            $daily=$op==='local_gift' && in_array($role,[3,4],true);
            if (!$daily && $role!==1) self::stop($op,$id,'role');
            if (!$daily && (int)$row['fresh']!==1) self::stop($op,$id,'session');
            if ($policy) {
                header('Content-Type: application/json; charset=utf-8');
                header('Cache-Control: no-store');
                echo json_encode(['code'=>0,'needs_otp'=>!$daily]);exit;
            }
            if ($daily) {
                $n=$_POST['amount']??null;
                if (!is_string($n) || !is_numeric($n) || !is_finite((float)$n) || (float)$n<=0) self::stop($op,$id,'amount');
                return;
            }
            $origin=strtolower($_SERVER['HTTP_ORIGIN']??'');
            if (($origin!=='' && $origin!=='https://'.self::HOST)
                || strtolower($_SERVER['HTTP_SEC_FETCH_SITE']??'')==='cross-site') self::stop($op,$id,'request');
            $code=$_SERVER[self::KWX?'HTTP_X_KWX_OTP':'HTTP_X_RC_OTP']??'';
            if ($code==='') self::stop($op,$id,'required');
            if (!is_string($code) || !preg_match('/^[0-9]{6}$/D',$code)) self::stop($op,$id,'invalid');
            if (self::KWX) {
                require_once __DIR__.'/kwx_guard.php';
                $r=kwxGuardCall('step',$id,$code);
                if (empty($r['ok']) || ($r['state']??'')!=='active') {
                    $reason=$r['state']??'offline';
                    self::stop($op,$id,$reason==='pending'?'unprovisioned':$reason);
                }
            } else {
                require_once __DIR__.'/../AuthSecurity.php';
                $state=rcAdminOtpCheck($id,$code);
                if ($state!=='verified') self::stop($op,$id,$state);
            }
            $now=self::actor($db,$token,$op);
            if ((int)$now['id']!==$id || (int)$now['role_id']!==1 || (int)$now['fresh']!==1) self::stop($op,$id,'session');
            self::audit('verified',$op,$id);
        } catch (Throwable $e) { self::stop($op,$id,'offline'); }
    }
}
