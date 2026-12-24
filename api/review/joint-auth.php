<?php
declare(strict_types=1);
function jr_deny(int $status=403): void {
    http_response_code($status);
    header('Cache-Control: no-store');
    header('Content-Type: application/json; charset=utf-8');
    echo '{"code":403,"msg":"Review authorization required. Refresh the KWX review panel."}';
    exit;
}
if (($_SERVER['REMOTE_ADDR'] ?? '') !== '47.93.53.97') jr_deny();
$jrSource = (string)($_SERVER['HTTP_X_KWX_REVIEWER'] ?? '');
if (!in_array($jrSource, ['1','3','4','7','8'], true)) jr_deny();
define('KWX_JOINT_REVIEW',true);
function jr_session(string $dir, string $source): void {
    $raw = $_COOKIE['__Host-KwxReview'] ?? '';
    if (!is_string($raw) || !preg_match('/^[a-f0-9]{64}$/D',$raw)) jr_deny();
    $sql = require $dir.'/joint-db.php';
    $st=$sql->prepare('SELECT i.id FROM kwx_joint.review_sessions s JOIN kwx_joint.review_identities i ON i.id=s.identity_id WHERE s.digest=? AND i.source_id=? AND i.enabled=1 AND s.expires_at>NOW() LIMIT 1');
    $digest=hash('sha256',$raw);
    $st->bind_param('si',$digest,$source);
    $st->execute();
    $record=$st->get_result()->fetch_assoc();
    $sql->close();
    if (!$record) jr_deny();
    $id=(int)$record['id'];
    define('KWX_REVIEW_ACTOR',['id'=>$id,'uid'=>$id,'username'=>'review-'.$source,'role_id'=>6,'venue_id'=>null,'venue_name'=>'','account_type'=>'review','mcn_id'=>null]);
    $_COOKIE=['session_token'=>'review-context-'.$id];
    header('Cache-Control: private, no-store');
}
