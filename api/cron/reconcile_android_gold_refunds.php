<?php
declare(strict_types=1);

// 安卓金币已落库退款单自动对账；仅查询已生成的商户退款号，绝不发起新退款。
// 推荐独立 cron，每分钟执行；与网页使用相同的单订单咨询锁。
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
ini_set('display_errors', '0');
ini_set('log_errors', '1');
require_once __DIR__ . '/../Database.php';
require_once __DIR__ . '/../lib/OriginalPaymentRefundGateway.php';
require_once __DIR__ . '/../lib/AndroidGoldRefundService.php';

function kwxGoldRefundCronRows(Database $db, string $sql, array $params = []): array
{
    $rows = $db->query($sql, $params);
    if (!is_array($rows)) throw new RuntimeException('退款记录查询失败');
    return $rows;
}

function kwxGoldRefundCronAcquire(Database $db, string $name): bool
{
    $rows = kwxGoldRefundCronRows($db, 'SELECT GET_LOCK(?,0) AS acquired', [$name]);
    return (int)($rows[0]['acquired'] ?? 0) === 1;
}

function kwxGoldRefundCronRelease(Database $db, string $name): void
{
    try { $db->query('SELECT RELEASE_LOCK(?)', [$name]); } catch (Throwable $ignored) {}
}

function kwxGoldRefundCronDueSql(): string
{
    return "gold_cleanup_status='pending'
        AND created_at <= NOW() - INTERVAL 10 SECOND
        AND updated_at <= NOW() - INTERVAL 10 SECOND
        AND (status='success' OR (status IN ('pending','unknown')
             AND gateway_detail <> 'not_submitted_disabled_or_revoked'))";
}

function kwxGoldRefundCronCandidates(Database $db, int $limit, ?string $one): array
{
    $params = [];
    $sql = 'SELECT order_number,status,gold_cleanup_status FROM kwx_android_gold_refunds WHERE ' . kwxGoldRefundCronDueSql();
    if ($one !== null) {
        $sql .= ' AND order_number=? AND BINARY order_number=BINARY ?';
        $params = [$one, $one];
        $limit = 1;
    }
    return kwxGoldRefundCronRows($db, $sql . ' ORDER BY updated_at ASC,order_number ASC LIMIT ' . $limit, $params);
}

function kwxGoldRefundCronDetail(array $record, string $result): array
{
    return [
        'order_number' => (string)$record['order_number'],
        'status' => (string)($record['status'] ?? ''),
        'gold_cleanup_status' => (string)($record['gold_cleanup_status'] ?? ''),
        'result' => $result
    ];
}

function kwxGoldRefundCronRun(Database $db, int $limit, ?string $one, bool $dryRun): array
{
    if ($limit < 1 || $limit > 10) throw new InvalidArgumentException('无效数量');
    if ($one !== null && !preg_match('/\A[A-Za-z0-9_-]{1,32}\z/', $one)) throw new InvalidArgumentException('无效订单号');
    if (!AndroidGoldRefundService::schemaReady($db)) throw new RuntimeException('金币退款表未安装');
    $summary = ['dry_run'=>$dryRun,'busy'=>false,'selected'=>0,'processed'=>0,'errors'=>0,'details'=>[]];
    if ($dryRun) {
        foreach (kwxGoldRefundCronCandidates($db, $limit, $one) as $r) {
            $summary['selected']++;
            $summary['details'][] = kwxGoldRefundCronDetail($r, 'dry_run');
        }
        return $summary;
    }
    $global = 'kwx_android_gold_refund_reconcile_v1';
    if (!kwxGoldRefundCronAcquire($db, $global)) {
        $summary['busy'] = true;
        return $summary;
    }
    try {
        $candidates = kwxGoldRefundCronCandidates($db, $limit, $one);
        $summary['selected'] = count($candidates);
        foreach ($candidates as $candidate) {
            $number = (string)$candidate['order_number'];
            if (!preg_match('/\A[A-Za-z0-9_-]{1,32}\z/', $number)) {
                $summary['errors']++;
                $summary['details'][] = ['result'=>'invalid_order'];
                continue;
            }
            $lock = AndroidGoldRefundService::lockName($number);
            $held = false;
            $record = null;
            try {
                $held = kwxGoldRefundCronAcquire($db, $lock);
                if (!$held) {
                    $summary['details'][] = kwxGoldRefundCronDetail($candidate, 'order_busy');
                    continue;
                }
                // Re-check the SQL cooldown/status under lock, not just the stale candidate list.
                if (!kwxGoldRefundCronCandidates($db, 1, $number)) {
                    $summary['details'][] = kwxGoldRefundCronDetail($candidate, 'no_longer_due');
                    continue;
                }
                $record = AndroidGoldRefundService::find($db, $number);
                if (!$record || !AndroidGoldRefundService::canQuery($record)) {
                    $summary['details'][] = kwxGoldRefundCronDetail($candidate, 'no_longer_due');
                    continue;
                }
                $summary['processed']++;
                if ($record['status'] !== 'success') {
                    // Query a previously persisted refund, never submit or regenerate its identifier.
                    $result = OriginalPaymentRefundGateway::query($db, AndroidGoldRefundService::snapshot($record), (string)$record['refund_no']);
                    $record = AndroidGoldRefundService::recordGatewayResult($db, $record, $result, null);
                }
                if ($record['status'] === 'success' && $record['gold_cleanup_status'] === 'pending') {
                    $record = AndroidGoldRefundService::applyVerifiedSuccess($db, $record);
                }
                $summary['details'][] = kwxGoldRefundCronDetail($record,
                    $record['status'] === 'success' && $record['gold_cleanup_status'] !== 'pending' ? 'success' : 'waiting_or_review');
            } catch (Throwable $e) {
                $summary['errors']++;
                // Cool down only the still-pending exact record; do not modify provider status on failure.
                if ($held && $record) {
                    try {
                        $db->query("UPDATE kwx_android_gold_refunds SET updated_at=NOW()
                            WHERE order_number=? AND refund_no=? AND gold_cleanup_status='pending'",
                            [$record['order_number'], $record['refund_no']], true);
                    } catch (Throwable $ignored) {}
                }
                $summary['details'][] = kwxGoldRefundCronDetail($record ?? $candidate, 'query_or_cleanup_pending');
            } finally {
                if ($held) kwxGoldRefundCronRelease($db, $lock);
            }
        }
    } finally {
        kwxGoldRefundCronRelease($db, $global);
    }
    return $summary;
}

$limit = 3;
$one = null;
$dryRun = false;
$seen = [];
foreach (array_slice($argv,1) as $arg) {
    $key = explode('=',$arg,2)[0];
    if (isset($seen[$key])) { fwrite(STDERR,"参数不得重复\n"); exit(2); }
    $seen[$key] = true;
    if ($arg === '--dry-run') $dryRun = true;
    elseif (preg_match('/\A--limit=(10|[1-9])\z/', $arg, $m)) $limit = (int)$m[1];
    elseif (preg_match('/\A--order=([A-Za-z0-9_-]{1,32})\z/', $arg, $m)) $one = $m[1];
    elseif ($arg === '--help') {
        fwrite(STDOUT,"用法：php reconcile_android_gold_refunds.php [--limit=1至10] [--order=安卓金币订单号] [--dry-run]\n");
        exit(0);
    } else { fwrite(STDERR,"参数无效。请使用 --help\n"); exit(2); }
}
$db = null;
$exit = 0;
try {
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $db = new Database();
    if (!$db->getConnection()->set_charset('utf8mb4')) throw new RuntimeException('数据库编码配置失败');
    $summary = kwxGoldRefundCronRun($db,$limit,$one,$dryRun);
    fwrite(STDOUT,json_encode(['time'=>date('c'),'summary'=>$summary],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n");
    if ($summary['errors'] > 0) $exit = 1;
} catch (Throwable $e) {
    fwrite(STDERR,"[kwx android gold refund] 对账未完成：检查数据库、退款表及运行日志\n");
    $exit = 1;
} finally {
    if ($db) { try { $db->close(); } catch (Throwable $ignored) {} }
}
exit($exit);
