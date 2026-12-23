<?php
require_once __DIR__.'/venue_scope.php';
function kwxAccessDenied() {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, no-store');
    echo json_encode(['code'=>403,'msg'=>'无权访问该场地或资源','data'=>[]],JSON_UNESCAPED_UNICODE);
    exit;
}
function kwxOperator($db,$roles=[1,2,3,4]) {
    $token=$_COOKIE['session_token']??null;
    if (!is_string($token) || trim($token)==='') kwxAccessDenied();
    $actor=$db->getUserBySessionToken($token);
    if (!$actor || !in_array((int)$actor['role_id'],$roles,true)) kwxAccessDenied();
    if ((int)$actor['role_id']===4) {
        $live=$db->query('SELECT uid FROM users WHERE uid=? AND deleted=0 AND is_streamer=1 AND streamer_venue=? LIMIT 1',[$actor['uid'],$actor['venue_id']]);
        if (!$live) kwxAccessDenied();
    }
    return $actor;
}
function kwxRequireSite($db,$actor,$site) {
    if (!is_scalar($site) || !preg_match('/^[1-9][0-9]{0,9}$/D',(string)$site) || !in_array((int)$actor['role_id'],[1,2,3,4],true)) kwxAccessDenied();
    if (!venue_scope_can_access($db,$actor,(int)$site)) kwxAccessDenied();
    if ((int)$actor['role_id']===4 && (int)$actor['venue_id']!==(int)$site) kwxAccessDenied();
}
function kwxSitePredicate($db,$actor,$column) {
    if (venue_scope_is_platform_admin($actor)) return '1=1';
    $sites=venue_scope_user_ids($db,$actor);
    if ((int)$actor['role_id']===4) $sites=array_intersect($sites,[(int)$actor['venue_id']]);
    if (!$sites || !in_array((int)$actor['role_id'],[3,4],true)) return '1=0';
    return $column.' IN ('.implode(',',array_map('intval',$sites)).')';
}
