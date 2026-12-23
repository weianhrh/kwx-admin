<?php
// 只允许已经登录并拥有场地提现权限的后台用户同步。
require_once __DIR__ . '/../Database.php';
require_once __DIR__ . '/../lib/venue_scope.php';
require_once __DIR__ . '/../lib/kwx_gift_net_settlement.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function giftSyncResponse(int $code, string $msg, array $data = []): void
{
    echo json_encode(['code' => $code, 'msg' => $msg, 'data' => $data], JSON_UNESCAPED_UNICODE);
}

function giftSyncSameOrigin(): bool
{
    // 自定义请求头 + JSON + 浏览器来源核验，避免第三方站点用表单触发真实入账。
    if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'XMLHttpRequest') return false;
    if (!preg_match('/^application\/json(?:\s*;|$)/i', (string)($_SERVER['CONTENT_TYPE'] ?? ''))) return false;
    $site = (string)($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '');
    if ($site !== '' && $site !== 'same-origin') return false;

    $source = trim((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
    if ($source === '') $source = trim((string)($_SERVER['HTTP_REFERER'] ?? ''));
    if ($source === '' || $source === 'null') return false;
    $sourceParts = parse_url($source);
    $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    if (!is_array($sourceParts) || !isset($sourceParts['scheme'], $sourceParts['host'])
        || (isset($sourceParts['user']) || isset($sourceParts['pass']))
        || !preg_match('/\A[a-z0-9.-]+(?::[0-9]{1,5})?\z/i', $host)) return false;
    $scheme = strtolower($sourceParts['scheme']);
    if (!in_array($scheme, ['http','https'], true)) return false;
    $targetParts = parse_url($scheme . '://' . $host);
    $defaultPort = $scheme === 'https' ? 443 : 80;
    if (!is_array($targetParts) || strtolower($sourceParts['host']) !== strtolower($targetParts['host'] ?? '')
        || ($sourceParts['port'] ?? $defaultPort) !== ($targetParts['port'] ?? $defaultPort)) return false;
    // 宝塔/反向代理可能终止 TLS；同源 Sec-Fetch-Site 由浏览器产生，
    // 没有这个头的旧浏览器则使用服务器报告的协议作严格匹配。
    if ($site !== 'same-origin') {
        $https = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
            || (string)($_SERVER['SERVER_PORT'] ?? '') === '443'
            || strtolower((string)($_SERVER['REQUEST_SCHEME'] ?? '')) === 'https';
        if ($scheme !== ($https ? 'https' : 'http')) return false;
    }
    return true;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    giftSyncResponse(405, '仅允许后台 POST 请求');
    exit;
}
if (!giftSyncSameOrigin()) {
    http_response_code(403);
    giftSyncResponse(403, '请求来源无效，请从提现页面刷新后重试。');
    exit;
}

$database = null;
try {
    $token = $_COOKIE['session_token'] ?? null;
    if (!is_string($token) || $token === '') {
        giftSyncResponse(1001, '用户未登录或会话已过期');
        exit;
    }
    $raw = file_get_contents('php://input', false, null, 0, 4097);
    if ($raw === false || strlen($raw) > 4096) {
        giftSyncResponse(400, '请求参数异常');
        exit;
    }
    $body = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
    if (!is_array($body) || array_diff_key($body, ['venue_id' => true])) {
        giftSyncResponse(400, '请求参数异常');
        exit;
    }
    if (array_key_exists('venue_id', $body)
        && ((!is_string($body['venue_id']) && !is_int($body['venue_id']))
            || !preg_match('/\A[1-9][0-9]{0,9}\z/', (string)$body['venue_id']))) {
        giftSyncResponse(400, '场地参数异常');
        exit;
    }

    $database = new Database();
    $expiryColumn = kwxGiftNetRows($database,
        "SELECT COLUMN_NAME FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=? LIMIT 1",
        ['admin_users','session_expires']);
    // 与旧后台登录兼容；若有会话过期字段则必须校验。元数据查询失败不能放行。
    if ($expiryColumn && !$database->isValidToken($token)) {
        giftSyncResponse(1001, '用户未登录或会话已过期');
        exit;
    }
    $user = $database->getUserBySessionToken($token);
    if (!$user || !in_array((int)($user['role_id'] ?? 0), [1,2,3], true)) {
        giftSyncResponse(1001, '用户未登录或无权访问');
        exit;
    }
    $venueId = venue_scope_resolve_single_id($database, $user, venue_scope_requested_id($body));
    if ($venueId <= 0) {
        giftSyncResponse(1003, '未绑定或无权访问该场地');
        exit;
    }

    // 客户端不可传订单、截止ID、金币或收益金额。库函数仅读取当前授权场地的真实已完成订单。
    $result = kwxGiftSyncVenue($database, $venueId);
    if (($result['status'] ?? '') !== 'complete' || (int)($result['venue_id'] ?? 0) !== $venueId) {
        throw new RuntimeException('礼物收益同步结果异常');
    }
    giftSyncResponse(0, '同步完成', [
        'venue_id' => $venueId,
        'settled' => (int)($result['settled'] ?? 0),
        'settled_amount' => $result['settled_amount'] ?? '0.00',
    ]);
} catch (JsonException $e) {
    giftSyncResponse(400, '请求参数异常');
} catch (Throwable $e) {
    error_log('SyncGiftNetIncome: ' . $e->getMessage());
    giftSyncResponse(500, '金币礼物收益同步暂未完成，请稍后刷新。已经入账的订单不会重复入账。');
} finally {
    if ($database !== null) $database->close();
}
