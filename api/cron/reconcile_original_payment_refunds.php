<?php
declare(strict_types=1);

// Not an HTTP API, not an authenticated admin refund submission endpoint.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
ini_set('display_errors','0');
ini_set('log_errors','1');

require_once __DIR__ . '/../Database.php';
require_once __DIR__ . '/../lib/OriginalPaymentRefundReconciler.php';

$limit = 3;
$onlyOrder = null;
$dryRun = false;
$seen = [];
foreach (array_slice($argv,1) as $arg) {
    $key = explode('=',$arg,2)[0];
    if (isset($seen[$key])) {
        fwrite(STDERR,"参数不得重复\n");
        exit(2);
    }
    $seen[$key] = true;
    if ($arg === '--dry-run') {
        $dryRun = true;
    } elseif (preg_match('/\A--limit=(10|[1-9])\z/',$arg,$m)) {
        $limit = (int)$m[1];
    } elseif (preg_match('/\A--order=([A-Za-z0-9_-]{1,64})\z/',$arg,$m)) {
        $onlyOrder = $m[1];
    } elseif ($arg === '--help') {
        fwrite(STDOUT,"用法：php reconcile_original_payment_refunds.php [--limit=1至10] [--order=原充值订单号] [--dry-run]\n");
        exit(0);
    } else {
        fwrite(STDERR,"退款对账参数无效；使用 --help 查看参数\n");
        exit(2);
    }
}

$db = null;
$exit = 0;
try {
    // The deployed Database constructor previously used die() when mysqli
    // reports connection errors in non-strict mode. Make exceptions catchable.
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $db = new Database();
    if (!$db->getConnection()->set_charset('utf8mb4')) throw new RuntimeException('数据库字符集设置失败');
    $summary = OriginalPaymentRefundReconciler::run($db,$limit,$onlyOrder,$dryRun);
    fwrite(STDOUT,json_encode(['time'=>date('c'),'summary'=>$summary],JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
    if ($summary['errors'] > 0) $exit = 1;
} catch (Throwable $e) {
    // Never print raw DB error strings, provider payload, PEM, or credentials.
    fwrite(STDERR,"[kwx original refund] 定时对账未完成：检查数据库连接、表结构及运行环境\n");
    $exit = 1;
} finally {
    if ($db) {
        try { $db->close(); } catch (Throwable $ignored) {}
    }
}
exit($exit);
