<?php
declare(strict_types=1);

// Read-only diagnostic. Never contacts a payment API, creates a refund, changes
// the database, reads the APIv3/master key, or exposes PEM file contents.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
@ini_set('display_errors', '0');
@ini_set('log_errors', '0');
error_reporting(0);

function refundDiagFinish(array $report, int $code): void
{
    global $refundDiagFinished, $refundDiagBufferLevel;
    // Swallow diagnostic/connection errors from pre-existing database bootstrap.
    while (ob_get_level() > $refundDiagBufferLevel) {
        ob_end_clean();
    }
    $refundDiagFinished = true;
    $json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    fwrite(STDOUT, ($json !== false ? $json : '{"error":"diagnostic_encoding_failed"}') . PHP_EOL);
    exit($code);
}

function refundDiagReadFile(string $path, int $maxBytes = 65536): array
{
    $result = ['path' => $path, 'status' => 'not_found_or_access_denied'];
    if (!@is_file($path)) {
        return [$result, null];
    }
    if (!@is_readable($path)) {
        $result['status'] = 'not_readable';
        return [$result, null];
    }
    $content = @file_get_contents($path, false, null, 0, $maxBytes + 1);
    if (!is_string($content) || $content === '' || strlen($content) > $maxBytes) {
        $result['status'] = 'empty_invalid_or_too_large';
        return [$result, null];
    }
    $result['status'] = 'readable';
    return [$result, $content];
}

/** Canonical SubjectPublicKeyInfo DER, never output the key itself. */
function refundDiagFingerprint($public): ?string
{
    $details = @openssl_pkey_get_details($public);
    if (!is_array($details) || ($details['type'] ?? null) !== OPENSSL_KEYTYPE_RSA
        || ($details['bits'] ?? 0) < 2048 || !is_string($details['key'] ?? null)) {
        return null;
    }
    $body = preg_replace('/-----BEGIN PUBLIC KEY-----|-----END PUBLIC KEY-----|\s+/', '', $details['key']);
    $der = is_string($body) ? base64_decode($body, true) : false;
    return is_string($der) && $der !== '' ? hash('sha256', $der) : null;
}

function refundDiagSerial(string $value): string
{
    if (preg_match('/\APUB_KEY_ID_[0-9]{1,53}\z/', $value)) {
        return $value;
    }
    if (preg_match('/\A[0-9A-Fa-f]{1,40}\z/', $value)) {
        return strtoupper($value);
    }
    return $value === '' ? '' : '(invalid)';
}

function refundDiagCertificateValidity(array $parsed): bool
{
    $now = time();
    return isset($parsed['validFrom_time_t'], $parsed['validTo_time_t']) &&
        (int)$parsed['validFrom_time_t'] <= $now && $now <= (int)$parsed['validTo_time_t'];
}

function refundDiagMerchant(string $id, array $paths, ?array $row, string $base): array
{
    [$folder, $knownSerial] = $paths;
    $dir = rtrim($base, '/') . '/' . $folder;
    $known = strtoupper($knownSerial);
    $dbMerchantSerial = refundDiagSerial((string)($row['merchant_serial'] ?? ''));
    $dbVerifySerial = refundDiagSerial((string)($row['verify_serial'] ?? ''));
    $overridePath = $dir . '/refund_verify_serial';
    $overrideFile = ['path' => $overridePath, 'status' => 'absent_or_inaccessible_fallback_db'];
    $effectiveVerifySerial = $dbVerifySerial;
    $verifySerialSource = 'shared_database_fallback';
    $overridePresent = @file_exists($overridePath) || @is_link($overridePath);
    if ($overridePresent) {
        $verifySerialSource = 'refund_only_file';
        $effectiveVerifySerial = '(invalid)';
        if (@is_link($overridePath)) {
            $overrideFile['status'] = 'rejected_symlink';
        } else {
            [$overrideFile, $overrideText] = refundDiagReadFile($overridePath, 128);
            $value = is_string($overrideText) ? trim($overrideText) : '';
            if ($overrideFile['status'] === 'readable'
                && preg_match('/\A(?:PUB_KEY_ID_[0-9]{1,53}|[0-9A-Fa-f]{1,40})\z/', $value)) {
                $effectiveVerifySerial = strtoupper($value);
                $overrideFile['status'] = 'valid';
            }
            if ($overrideFile['status'] === 'readable') {
                $overrideFile['status'] = 'invalid_content';
            }
            unset($overrideText, $value);
        }
    }
    $appId = (string)($row['app_id'] ?? '');
    if ($appId !== '' && !preg_match('/\Awx[0-9a-zA-Z]{16}\z/', $appId)) {
        $appId = '(invalid)';
    }

    $out = [
        'merchant_id' => $id,
        'configured' => $row !== null,
        'app_id' => $appId,
        'merchant_serial_expected' => $known,
        'merchant_serial_configured' => $dbMerchantSerial,
        'verify_serial_shared_database' => $dbVerifySerial,
        'verify_serial_effective' => $effectiveVerifySerial,
        'verify_serial_source' => $verifySerialSource,
        'refund_only_verification_file' => $overrideFile,
        'certificate_directory' => $dir,
        'files' => [],
        'issues' => [],
        'notes' => [],
    ];
    if ($overridePresent && $effectiveVerifySerial === '(invalid)') {
        $out['issues'][] = '专用 refund_verify_serial 文件不合法或不可读，退款网关将停止验单而不是回退';
    }
    if ($row === null) {
        $out['issues'][] = '商户未导入 kwx_wechat_app_merchants';
    } else if ($dbMerchantSerial !== $known || $appId === '' || $appId === '(invalid)') {
        $out['issues'][] = '数据库原商户证书序列号或APPID与固定配置不一致/格式异常';
    }

    [$privateFile, $privatePem] = refundDiagReadFile($dir . '/apiclient_key.pem');
    [$publicFile, $publicPem] = refundDiagReadFile($dir . '/pub_key.pem');
    [$merchantCertFile, $merchantCertPem] = refundDiagReadFile($dir . '/apiclient_cert.pem');

    $private = $privatePem === null ? false : @openssl_pkey_get_private($privatePem);
    unset($privatePem);
    $merchantKeyFingerprint = $private === false ? null : refundDiagFingerprint($private);
    $privateFile['valid_rsa_private_key'] = $merchantKeyFingerprint !== null;
    if (!$privateFile['valid_rsa_private_key']) {
        $out['issues'][] = 'apiclient_key.pem 无法读取或不是有效RSA商户私钥';
    }

    $merchantCertFile['matches_merchant_private_key'] = false;
    $merchantCertFile['certificate_serial'] = null;
    $merchantCertFile['valid_at_server_time'] = null;
    if ($merchantCertPem !== null) {
        $parsed = @openssl_x509_parse($merchantCertPem);
        if (is_array($parsed)) {
            $merchantCertFile['certificate_serial'] = refundDiagSerial((string)($parsed['serialNumberHex'] ?? ''));
            $merchantCertFile['valid_at_server_time'] = refundDiagCertificateValidity($parsed);
            $merchantCertFile['matches_merchant_private_key'] = $private !== false &&
                @openssl_x509_check_private_key($merchantCertPem, $private);
        }
        if (!$merchantCertFile['matches_merchant_private_key'] ||
            $merchantCertFile['certificate_serial'] !== $known) {
            $out['issues'][] = 'apiclient_cert.pem 与商户私钥/固定商户证书序列号不匹配';
        } else if (!$merchantCertFile['valid_at_server_time']) {
            $out['issues'][] = '商户证书在服务器当前时间下已过期或尚未生效';
        }
    } else {
        // Gateway checks the optional certificate if it exists as a file.
        if (@is_file($merchantCertFile['path'])) {
            $out['issues'][] = 'apiclient_cert.pem 存在但无法读取';
        } else {
            $out['notes'][] = 'apiclient_cert.pem 未能读取，建议核对证书、私钥及固定序列号；网关可能使用固定序列号签名';
        }
    }
    unset($merchantCertPem, $private);

    $publicFile['kind'] = 'unknown';
    $publicFile['public_key_sha256'] = null;
    $publicFile['platform_certificate_serial'] = null;
    $publicFile['valid_at_server_time'] = null;
    if ($publicPem !== null) {
        $publicPem = trim($publicPem);
        if (!preg_match('/\A-----BEGIN (CERTIFICATE|PUBLIC KEY|RSA PUBLIC KEY)-----\r?\n[A-Za-z0-9+\/\=\r\n]+-----END \1-----\z/', $publicPem, $pemType)) {
            $out['issues'][] = 'pub_key.pem 必须只包含一个合法的公共PEM文件';
        } else if ($pemType[1] === 'CERTIFICATE') {
            $publicFile['kind'] = 'platform_x509';
            $parsed = @openssl_x509_parse($publicPem);
            if (is_array($parsed)) {
                $publicFile['platform_certificate_serial'] = refundDiagSerial((string)($parsed['serialNumberHex'] ?? ''));
                $publicFile['valid_at_server_time'] = refundDiagCertificateValidity($parsed);
                $serial = $publicFile['platform_certificate_serial'];
                if ($serial === '' || $serial === '(invalid)' || $serial === $known ||
                    ($effectiveVerifySerial !== '' && $effectiveVerifySerial !== $serial)) {
                    $out['issues'][] = '平台证书序列号无效、误用了商户证书或者与 verify_serial 不一致';
                } else if ($effectiveVerifySerial === '') {
                    $out['verify_serial_effective'] = $serial;
                    $out['verify_serial_source'] = 'platform_certificate';
                    $out['notes'][] = '文件是真实平台证书的前提下，可以从证书本身派生验签序列号；仍需独立核对证书来源';
                }
                if (!$publicFile['valid_at_server_time']) {
                    $out['issues'][] = '平台证书已过期或尚未生效';
                }
            } else {
                $out['issues'][] = 'pub_key.pem 中的平台证书无法解析';
            }
        } else {
            $publicFile['kind'] = 'raw_public_key';
            if ($effectiveVerifySerial === '') {
                $out['issues'][] = '缺少 verify_serial：请从原微信商户平台的API安全页面取得官方公钥ID，核对公钥指纹后安装退款专用配置文件';
            } else if (preg_match('/\A[0-9A-F]{1,40}\z/', $effectiveVerifySerial)) {
                $out['notes'][] = '当前为原始公钥文件+十六进制序列号，仅在公钥确实从该序列号的官方平台证书提取时有效；请独立核验来源';
            }
        }
        $public = $publicFile['kind'] === 'unknown' ? false : @openssl_pkey_get_public($publicPem);
        if ($public !== false) {
            $publicFile['public_key_sha256'] = refundDiagFingerprint($public);
        }
        unset($public, $publicPem);
    }
    if ($publicFile['public_key_sha256'] === null || $publicFile['kind'] === 'unknown') {
        $out['issues'][] = 'pub_key.pem 无法读取或不是有效RSA微信支付平台公钥/证书';
    }
    if ($merchantKeyFingerprint !== null && $publicFile['public_key_sha256'] === $merchantKeyFingerprint) {
        $out['issues'][] = 'pub_key.pem 与商户私钥是同一密钥对，不能用于微信支付平台返回报文验签';
    }
    if ($effectiveVerifySerial === '(invalid)' || ($effectiveVerifySerial !== '' && $effectiveVerifySerial === $known)) {
        $out['issues'][] = 'verify_serial 格式无效或误填为商户API证书序列号';
    }
    $out['files'] = [$privateFile, $publicFile, $merchantCertFile];
    $out['local_checks_passed'] = count($out['issues']) === 0;
    $out['notes'][] = '仅本地只读检查，无法证明公钥属于该商户或支付接口验签已成功；仍需真实的原订单预览验单';
    return $out;
}

$refundDiagBufferLevel = ob_get_level();
$refundDiagFinished = false;
ob_start();
register_shutdown_function(static function (): void {
    global $refundDiagFinished, $refundDiagBufferLevel;
    if (!$refundDiagFinished) {
        while (ob_get_level() > $refundDiagBufferLevel) {
            ob_end_clean();
        }
        fwrite(STDOUT, '{"error":"diagnostic_bootstrap_failed","message":"无法初始化诊断（请检查PHP、数据库连接与站点路径）。未修改任何数据。"}' . PHP_EOL);
        exit(2);
    }
});

try {
    require_once __DIR__ . '/../lib/WechatAppPayConfig.php';
    if (count($argv) > 2 || (isset($argv[1]) && !isset(WechatAppPayConfig::MERCHANTS[$argv[1]]))) {
        refundDiagFinish(['message' => '用法：php diagnose_original_refund_wechat.php [原商户号]'], 2);
    }
    require_once __DIR__ . '/../Database.php';
    // Database::query logs raw SQL driver errors. Use the existing connection
    // with a fixed non-secret column list and suppress all diagnostics on failure.
    if (function_exists('mysqli_report')) {
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    }
    $db = new Database();
    $result = $db->getConnection()->query('SELECT merchant_id,app_id,merchant_serial,verify_serial FROM kwx_wechat_app_merchants');
    if ($result === false || !is_object($result)) {
        throw new RuntimeException('merchant_query_failed');
    }
    $profiles = [];
    while ($row = $result->fetch_assoc()) {
        if (isset(WechatAppPayConfig::MERCHANTS[$row['merchant_id']])) {
            $profiles[$row['merchant_id']] = $row;
        }
    }
    $db->close();
    $base = getenv('KWX_WXPAY_CERT_DIR') ?: '/www/secure/kwx-wechat-pay';
    if (substr($base, 0, 1) !== '/') {
        throw new RuntimeException('cert_dir_not_absolute');
    }
    $report = [
        'mode' => 'read_only_local_cli',
        'php_sapi' => PHP_SAPI,
        'open_basedir' => (string)ini_get('open_basedir'),
        'cert_base_dir' => $base,
        'note' => 'CLI与PHP-FPM环境可能不同，请使用www用户及与站点相同的open_basedir检查。',
        'merchants' => [],
    ];
    if (function_exists('posix_geteuid')) {
        $report['effective_uid'] = posix_geteuid();
    }
    $issuesFound = false;
    foreach (WechatAppPayConfig::MERCHANTS as $id => $paths) {
        if (isset($argv[1]) && $argv[1] !== (string)$id) {
            continue;
        }
        $merchant = refundDiagMerchant((string)$id, $paths, $profiles[$id] ?? null, $base);
        $issuesFound = $issuesFound || !$merchant['local_checks_passed'];
        $report['merchants'][] = $merchant;
    }
    refundDiagFinish($report, $issuesFound ? 1 : 0);
} catch (Throwable $e) {
    refundDiagFinish(['error' => 'diagnostic_failed', 'message' => '无法完成只读诊断，请检查PHP/OpenSSL、数据库表与配置路径。未修改任何数据。'], 2);
}
