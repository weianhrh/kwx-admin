<?php
function kwxGuardCall($op,$id=0,$code=''){
    $s=@stream_socket_client('unix:///run/kwx-auth/guard.sock',$errno,$err,1);
    if ($s) {
        stream_set_timeout($s,2);
        $data=json_encode(['op'=>$op,'id'=>(int)$id,'code'=>is_string($code)?substr($code,0,10):'invalid']);
        @fwrite($s,$data."\n");
        $r=json_decode((string)@fgets($s,65536),true);
        fclose($s);
        if(is_array($r)) return $r;
    }
    return ['ok'=>false,'state'=>'error'];
}
function kwxGuardLog($event,$id){
    error_log(sprintf('[kwx-sec] event=%s id=%d peer=%s',$event,$id,$_SERVER['REMOTE_ADDR']??'0.0.0.0'));
}
function kwxGuardFail($reason){
    $messages=['required'=>'请填写验证器动态码','limited'=>'动态码错误次数过多，请稍后再试','invalid'=>'动态码无效，请检查时间和绑定账号','reused'=>'动态码已使用，请等待下一组','session'=>'请重新登录','unprovisioned'=>'请联系运维领取独立绑定卡'];
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['code'=>4601,'msg'=>$messages[$reason]??'验证服务暂不可用，请稍后再试','data'=>[]],JSON_UNESCAPED_UNICODE);exit;
}
function kwxGuardUser($token){
    if(!is_string($token)||trim($token)==='')kwxGuardFail('session');
    require_once __DIR__.'/Database.php';
    $db=new Database();
    $rows=$db->query('SELECT id,role_id FROM admin_users WHERE BINARY session_token=BINARY ? LIMIT 2',[$token]);
    if(!$rows || count($rows)!==1 || in_array((int)$rows[0]['id'],[213,214],true))kwxGuardFail('session');
    return $rows[0];
}
function kwxGuardCheck($row,$op,$code,$onCredentialFailure=null){
    $id=(int)$row['id'];
    if(!in_array((int)$row['role_id'],[1,2],true))return false;
    // Super administrators must complete MFA even during first-time enrollment.
    $mustVerify = (int)$row['role_id'] === 1;
    if ($mustVerify && (!is_string($code) || !preg_match('/^[0-9]{6}$/D', $code))) {
        kwxGuardLog('otp_failed',$id);
        if ($code !== '' && $onCredentialFailure !== null) $onCredentialFailure();
        kwxGuardFail($code === '' ? 'required' : 'invalid');
    }
    $r=kwxGuardCall($op,$id,$code);
    if ($mustVerify && !empty($r['ok']) && ($r['state'] ?? '') !== 'active') {
        kwxGuardLog('otp_failed',$id);
        kwxGuardFail('unprovisioned');
    }
    if(empty($r['ok'])){
        kwxGuardLog(($r['state']??'error')==='error'?'offline':'otp_failed',$id);
        if ($onCredentialFailure !== null && in_array($r['state'] ?? '', ['invalid', 'reused'], true)) {
            $onCredentialFailure();
        }
        kwxGuardFail($r['state']??'error');
    }
    if(!empty($r['activated']))kwxGuardLog('bound',$id);
    kwxGuardLog($op==='step' && $r['state']==='pending'?'pending':$op,$id);
    return $r;
}
function kwxGuardLogin($row,$code,$onCredentialFailure=null,$onVerified=null){
    $r=kwxGuardCheck($row,'login',$code,$onCredentialFailure);
    if ($onVerified !== null) $onVerified();
    $active=($r['state']??'')==='active';
    setcookie('kwx_mfa',$active?'1':'0',['expires'=>time()+2592000,'path'=>'/','secure'=>true,'samesite'=>'Lax']);
    return !empty($r['activated']);
}
function kwxGuardStep($token){
    kwxGuardCheck(kwxGuardUser($token),'step',$_SERVER['HTTP_X_KWX_OTP']??'');
}
