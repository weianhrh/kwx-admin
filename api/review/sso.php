<?php
declare(strict_types=1);
if (!defined('KWX_JOINT_REVIEW') || !isset($jrSource)) {http_response_code(403);exit;}
$config = require __DIR__ . '/_config.php';

function sso_fail(string $message, int $status = 403): void
{
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    echo '<!doctype html><meta charset="utf-8"><title>审核登录失败</title>';
    echo '<div style="font-family:Microsoft YaHei,sans-serif;max-width:520px;margin:12vh auto;padding:24px;border:1px solid #f1c7c7;border-radius:12px;background:#fff7f7;color:#a33131">';
    echo '<h2 style="margin-top:0">KWX 审核登录失败</h2><p>' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p>';
    echo '<p style="color:#777;font-size:13px">请返回审核工作台，点击 KWX 面板右上角“刷新”。</p></div>';
    exit;
}

function b64url_decode_strict(string $value)
{
    if ($value === '' || preg_match('/[^A-Za-z0-9_-]/', $value)) {
        return false;
    }
    $padding = (4 - strlen($value) % 4) % 4;
    return base64_decode(strtr($value . str_repeat('=', $padding), '-_', '+/'), true);
}

function has_column(Database $db, string $table, string $column): bool
{
    return !empty($db->query("SHOW COLUMNS FROM `$table` LIKE ?", [$column]));
}

$ticket = trim((string)($_GET['ticket'] ?? ''));
$parts = explode('.', $ticket, 2);
if (count($parts) !== 2) {
    sso_fail('登录凭证格式不正确');
}
[$encoded, $providedSignature] = $parts;
$expectedSignature = rtrim(strtr(base64_encode(hash_hmac('sha256', $encoded, (string)$config['shared_secret'], true)), '+/', '-_'), '=');
if (!hash_equals($expectedSignature, $providedSignature)) {
    sso_fail('登录凭证校验失败');
}

$json = b64url_decode_strict($encoded);
$payload = $json === false ? null : json_decode($json, true);
if (!is_array($payload) || ($payload['aud'] ?? '') !== 'kwx-review') {
    sso_fail('登录凭证内容无效');
}
$now = time();
if ((int)($payload['iat'] ?? 0) > $now + 15 || (int)($payload['exp'] ?? 0) < $now || (int)($payload['exp'] ?? 0) > $now + 90) {
    sso_fail('登录凭证已过期');
}

$source=$payload['reviewer_id'] ?? null;
$target=$payload['target'] ?? null;
$nonce=$payload['nonce'] ?? null;
if (!is_int($source) || (string)$source!==$jrSource || !is_string($target) || !in_array($target,$config['allowed_targets'],true)
    || !is_string($nonce) || !preg_match('/^[a-f0-9]{24}$/D',$nonce) || ($payload['version'] ?? 0)!==2
    || (int)$payload['iat']<$now-45 || (int)$payload['exp']-(int)$payload['iat']>30) jr_deny();
$sql=require __DIR__.'/joint-db.php';
$raw=bin2hex(random_bytes(32));
$digest=hash('sha256',$raw);
$nh=hash('sha256',$nonce);
$st=$sql->prepare('INSERT IGNORE INTO kwx_joint.review_sessions(digest,identity_id,nonce_hash,expires_at) SELECT ?,id,?,DATE_ADD(NOW(),INTERVAL 8 HOUR) FROM kwx_joint.review_identities WHERE source_id=? AND enabled=1');
$st->bind_param('ssi',$digest,$nh,$source);
$st->execute();
if ($st->affected_rows!==1) jr_deny();
$sql->close();
setcookie('__Host-KwxReview',$raw,['expires'=>time()+28800,'path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Lax']);
setcookie('session_token','',['expires'=>1,'path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Lax']);
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('Location: '.$target);
exit;
