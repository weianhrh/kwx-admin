<?php
require_once __DIR__.'/../lib/kwx_guard.php';
header('Cache-Control: private, no-store');
header('Content-Type: application/json; charset=utf-8');
$row=kwxGuardUser($_COOKIE['session_token']??'');
if(!in_array((int)$row['role_id'],[1,2],true)){echo '{"code":403}';exit;}
$r=kwxGuardCall('status',$row['id']);
$events=kwxGuardCall('events');
echo json_encode(['code'=>0,'state'=>$r['state']??'error','events'=>array_reverse($events['events']??[]),'available'=>!empty($events['live'])],JSON_UNESCAPED_UNICODE);
