<?php
declare(strict_types=1);

require_once __DIR__ . '/Site.php';

function partsBridgeConfig(): array
{
    static $config;
    if ($config !== null) {
        return $config;
    }
    $dir = getenv('RC_PARTS_CONFIG_DIR') ?: '/www/secure/rc-parts';
    $path = rtrim($dir, '/') . '/' . PARTS_SITE . '.php';
    if (!@is_file($path)) {
        if (PARTS_SITE === 'RC') {
            return ['site' => 'RC', 'peers' => []];
        }
        throw new PartsEquipmentError('请安装本平台的配件互通配置后重试。', 503);
    }
    $settings = require $path;
    if (!is_array($settings) || ($settings['site'] ?? null) !== PARTS_SITE || !is_array($settings['peers'] ?? null)) {
        throw new PartsEquipmentError('配件互通配置与当前后台不符。', 503);
    }
    foreach ($settings['peers'] as $code => $peer) {
        if (!is_array($peer) || !in_array($code, ['RC','KWX','XH','XX','DR'], true)
            || $code === PARTS_SITE || (PARTS_SITE !== 'RC' && $code !== 'RC')
            || !is_string($peer['key'] ?? null) || !preg_match('/^[a-f0-9]{64}$/Di', $peer['key'])
            || !is_string($peer['url'] ?? null) || !filter_var($peer['url'], FILTER_VALIDATE_URL)
            || parse_url($peer['url'], PHP_URL_SCHEME) !== 'https'
            || parse_url($peer['url'], PHP_URL_USER) !== null) {
            throw new PartsEquipmentError('请核对配件互通的站点、HTTPS 地址和密钥。', 503);
        }
    }
    $config = $settings;
    return $config;
}

function partsConnectedPlatforms(): array
{
    return array_merge([PARTS_SITE], array_keys(partsBridgeConfig()['peers']));
}

function partsBridgeSign(string $sender, string $target, string $stamp, string $body, string $key): string
{
    $message = implode("\n", ['parts-v1', $sender, $target, $stamp, hash('sha256', $body)]);
    return hash_hmac('sha256', $message, $key);
}

function partsBridgeAuthenticate(string $body, array $headers, array $config, int $now): string
{
    $sender = $headers['HTTP_X_PARTS_FROM'] ?? '';
    $stamp = $headers['HTTP_X_PARTS_TIME'] ?? '';
    $signature = $headers['HTTP_X_PARTS_SIGNATURE'] ?? '';
    if (!is_string($sender) || !isset($config['peers'][$sender]) || !is_string($stamp)
        || !preg_match('/^[0-9]{10}$/D', $stamp) || abs($now - (int)$stamp) > 90
        || !is_string($signature)
        || !hash_equals(partsBridgeSign($sender, $config['site'], $stamp, $body, $config['peers'][$sender]['key']), $signature)) {
        throw new PartsEquipmentError('平台身份验证失败，请核对双方配置和系统时间。', 403);
    }
    return $sender;
}

function partsBridgeCall(string $target, array $payload): array
{
    $peer = partsBridgeConfig()['peers'][$target] ?? null;
    if (!$peer || !function_exists('curl_init')) {
        throw new PartsEquipmentError('平台互通尚未就绪，请检查站点配置和 PHP cURL 扩展。', 503);
    }
    $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $stamp = (string)time();
    $signature = partsBridgeSign(PARTS_SITE, $target, $stamp, $body, $peer['key']);
    $curl = curl_init($peer['url']);
    try {
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => $target === 'RC' ? 35 : 5,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'X-Parts-From: ' . PARTS_SITE,
                'X-Parts-Time: ' . $stamp,
                'X-Parts-Signature: ' . $signature,
            ],
        ]);
        $raw = curl_exec($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
    } finally {
        curl_close($curl);
    }
    $data = is_string($raw) ? json_decode($raw, true, 160) : null;
    if (!is_array($data) || !array_key_exists('ok', $data)) {
        throw new PartsEquipmentError($target . ' 后台暂时无法连接，请刷新核对记录。', 503);
    }
    if ($status !== 200 || $data['ok'] !== true) {
        throw new PartsEquipmentError((string)($data['message'] ?? '平台请求失败。'), $status >= 400 && $status <= 599 ? $status : 502);
    }
    return $data;
}

function partsDirectory(mysqli $conn, string $platform, string $type, string $query, bool $exact): array
{
    if ($platform === PARTS_SITE) {
        return partsLocalDirectory($conn, $type, $query, $exact);
    }
    $result = partsBridgeCall($platform, ['op' => 'directory', 'type' => $type, 'q' => $query, 'exact' => $exact]);
    if (!is_array($result['items'] ?? null)) {
        throw new PartsEquipmentError('平台车辆和场地查询返回异常。', 502);
    }
    return $result['items'];
}

function partsReadBody(int $limit): string
{
    $contentType = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0]));
    if ($contentType !== 'application/json') {
        throw new PartsEquipmentError('请选择 JSON 提交格式。', 415);
    }
    $body = file_get_contents('php://input', false, null, 0, $limit + 1);
    if (!is_string($body) || strlen($body) > $limit) {
        throw new PartsEquipmentError('本次提交内容过大。', 413);
    }
    return $body;
}

function partsReadPayload(string $body): array
{
    $payload = json_decode($body, true, 40);
    if (!is_array($payload)) {
        throw new PartsEquipmentError('提交格式无效。', 422);
    }
    return $payload;
}

function partsRespond(array $payload, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
}

function partsRespondError(Throwable $e): void
{
    if ($e instanceof PartsEquipmentError) {
        partsRespond(['ok' => false, 'message' => $e->getMessage()], (int)$e->getCode());
    } else {
        error_log('配件与设备管理 ' . $e->getMessage());
        partsRespond(['ok' => false, 'message' => '后台暂时无法处理，请检查服务日志。'], 500);
    }
}
