<?php
declare(strict_types=1);

require_once __DIR__ . '/OriginalPaymentRefundPolicy.php';
require_once __DIR__ . '/OriginalPaymentRefundGateway.php';
require_once __DIR__ . '/OriginalPaymentRefundAccounting.php';

/**
 * Reconcile an already persisted refund number. Never submits or retries a
 * provider refund. The HTTP endpoint and CLI use the same per-order advisory
 * lock, result persistence and exactly-once wallet accounting.
 */
final class OriginalPaymentRefundReconciler
{
    private const RUN_LOCK = 'kwx_original_refund_reconcile_v4';
    private const DUE_SQL = "accounting_mode=? AND wallet_cleanup_status='pending'
          AND created_at <= NOW() - INTERVAL 10 SECOND
          AND updated_at <= NOW() - INTERVAL 10 SECOND
          AND (status='success' OR (status IN ('pending','unknown')
            AND gateway_detail <> 'not_submitted_disabled_or_revoked'))";

    private static function rows(Database $db, string $sql, array $params = []): array
    {
        $rows = $db->query($sql, $params);
        if (!is_array($rows)) throw new RuntimeException('退款数据库读取失败');
        return $rows;
    }

    private static function write(Database $db, string $sql, array $params): void
    {
        $count = $db->query($sql, $params, true);
        // A no-op update (e.g. same state, same second) is valid. A following
        // identity-checked read confirms that this refund is still present.
        if ($count === false) throw new RuntimeException('退款数据库写入失败');
    }

    public static function lockName(string $orderNumber): string
    {
        return 'kwx_refund_' . substr(hash('sha256',$orderNumber),0,50);
    }

    public static function snapshot(array $record): array
    {
        return [
            'channel'=>(string)$record['channel'],
            'merchant_id'=>(string)$record['merchant_id'],
            'app_id'=>(string)$record['app_id'],
            'order_number'=>(string)$record['order_number'],
            'transaction_id'=>(string)$record['transaction_id'],
            'amount_fen'=>(int)$record['amount_fen']
        ];
    }

    public static function find(Database $db, string $orderNumber): ?array
    {
        $rows = self::rows($db,
            'SELECT * FROM kwx_original_payment_refunds WHERE order_number=? LIMIT 1',
            [$orderNumber]);
        if (!$rows) return null;
        if ((string)$rows[0]['order_number'] !== $orderNumber) {
            throw new RuntimeException('退款订单身份不一致');
        }
        return $rows[0];
    }

    public static function isCurrentMode(array $record): bool
    {
        return ($record['accounting_mode'] ?? '') === OriginalPaymentRefundPolicy::mode();
    }

    /**
     * Caller owns the exact per-order advisory lock. Signed gateway results
     * only. The provider success marker commits before wallet bookkeeping;
     * it is monotonic and never downgraded by a stale/non-successful query.
     * Cron supplies null for admin UID so the previous actor is preserved.
     */
    public static function recordGatewayResult(Database $db, array $record, array $result, ?int $adminUid = null): array
    {
        $map = ['success'=>'success','processing'=>'pending','abnormal'=>'failed','unknown'=>'unknown'];
        $status = $map[$result['status'] ?? ''] ?? 'unknown';
        $id = substr((string)($result['gateway_refund_id'] ?? ''),0,128);
        $sql = "UPDATE kwx_original_payment_refunds SET status=?,
            gateway_refund_id=IF(?='',gateway_refund_id,?), gateway_detail=?,
            latest_admin_uid=COALESCE(?,latest_admin_uid),
            succeeded_at=IF(?='success',COALESCE(succeeded_at,NOW()),succeeded_at),
            updated_at=NOW()
            WHERE order_number=? AND refund_no=? AND status<>'success'";
        self::write($db,$sql,[
            $status,$id,$id,'gateway_state:' . $status,$adminUid,
            $status,$record['order_number'],$record['refund_no']
        ]);
        $latest = self::find($db,(string)$record['order_number']);
        if (!$latest || (string)$latest['refund_no'] !== (string)$record['refund_no']) {
            throw new RuntimeException('退款结果记录身份不一致');
        }
        return $latest;
    }

    /**
     * The original accounting transaction handles wallet balance row locking,
     * exact decimal amount and audit log. Do not reinterpret legacy refunds.
     */
    public static function reconcileWallet(Database $db, array $record): array
    {
        if (($record['status'] ?? '') === 'success'
            && self::isCurrentMode($record)
            && ($record['wallet_cleanup_status'] ?? '') === 'pending') {
            return OriginalPaymentRefundAccounting::applyVerifiedSuccess($db,$record);
        }
        return $record;
    }

    private static function acquire(Database $db, string $name): bool
    {
        $rows = self::rows($db,'SELECT GET_LOCK(?, 0) AS acquired',[$name]);
        return (int)($rows[0]['acquired'] ?? 0) === 1;
    }

    private static function release(Database $db,string $name): void
    {
        // Connection close is the final safety net; never mask another error.
        try { $db->query('SELECT RELEASE_LOCK(?)',[$name]); } catch (Throwable $ignored) {}
    }

    private static function touchFailedQuery(Database $db,array $record): void
    {
        // Keep pending/unknown for retry. No fake success, no downgrade, no
        // provider response stored. Advance updated_at so one bad merchant
        // cannot permanently block every later row in a bounded batch.
        self::write($db,"UPDATE kwx_original_payment_refunds
            SET gateway_detail='query_verification_failed', updated_at=NOW()
            WHERE order_number=? AND refund_no=? AND accounting_mode=?
              AND wallet_cleanup_status='pending'
              AND status IN ('pending','unknown')
              AND gateway_detail<>'not_submitted_disabled_or_revoked'",
            [$record['order_number'],$record['refund_no'],OriginalPaymentRefundPolicy::mode()]);
    }

    private static function touchFailedWallet(Database $db,array $record): void
    {
        // Keep gateway success intact and allow later accounting recovery.
        self::write($db,"UPDATE kwx_original_payment_refunds SET updated_at=NOW()
            WHERE order_number=? AND refund_no=? AND accounting_mode=?
              AND status='success' AND wallet_cleanup_status='pending'",
            [$record['order_number'],$record['refund_no'],OriginalPaymentRefundPolicy::mode()]);
    }

    private static function gatewaySafeMessage(Throwable $e): string
    {
        // Only messages deliberately marked safe by the gateway are surfaced.
        // Unknown exceptions (database, transport, OpenSSL) never reveal raw text.
        if (is_callable([OriginalPaymentRefundGateway::class,'safePreviewMessage'])) {
            return OriginalPaymentRefundGateway::safePreviewMessage($e);
        }
        return '退款验单失败，请核对支付渠道配置';
    }

    private static function dueCandidates(Database $db,int $limit,?string $onlyOrder): array
    {
        $params = [OriginalPaymentRefundPolicy::mode()];
        $sql = 'SELECT order_number,status,wallet_cleanup_status FROM kwx_original_payment_refunds WHERE ' . self::DUE_SQL;
        if ($onlyOrder !== null) {
            $sql .= ' AND order_number=?';
            $params[] = $onlyOrder;
        }
        // Oldest attempted row first; a 10-second cooldown also prevents
        // immediate query of a just accepted payment. Do not interpolate user
        // strings into SQL. limit has already been range checked as int.
        return self::rows($db,$sql . ' ORDER BY updated_at ASC,order_number ASC LIMIT ' . $limit,$params);
    }

    private static function dueRecord(Database $db,string $orderNumber): ?array
    {
        // Reevaluate eligibility after lock acquisition, not from a stale list.
        $rows = self::rows($db,'SELECT * FROM kwx_original_payment_refunds WHERE order_number=? AND '
            . self::DUE_SQL . ' LIMIT 1',[$orderNumber,OriginalPaymentRefundPolicy::mode()]);
        if (!$rows) return null;
        if ((string)$rows[0]['order_number'] !== $orderNumber) throw new RuntimeException('退款订单身份不一致');
        return $rows[0];
    }

    private static function detail(array $record,string $result,?string $message = null): array
    {
        $detail = [
            'order_number'=>(string)$record['order_number'],
            'status'=>(string)($record['status'] ?? ''),
            'wallet_cleanup_status'=>(string)($record['wallet_cleanup_status'] ?? ''),
            'result'=>$result
        ];
        if ($message !== null) $detail['message'] = $message;
        return $detail;
    }

    /**
     * CLI-only caller. One global sweep lock limits overlapping cron runs.
     * Each refund has the same lock as HTTP. The live payment creation switch
     * does not gate reconciliation of already-created refund numbers.
     *
     * Dry-run lists due order numbers/status only; no provider call, refund
     * status write, wallet change, or advisory lock.
     */
    public static function run(Database $db,int $limit = 3,?string $onlyOrder = null,bool $dryRun = false): array
    {
        if ($limit < 1 || $limit > 10) throw new InvalidArgumentException('每次退款对账数量必须为1至10笔');
        if ($onlyOrder !== null && !preg_match('/\A[A-Za-z0-9_-]{1,64}\z/',$onlyOrder)) {
            throw new InvalidArgumentException('待核实退款订单号格式无效');
        }
        if (!OriginalPaymentRefundPolicy::schemaReady($db)) throw new RuntimeException('退款账务表未就绪');
        if ($onlyOrder !== null) $limit = 1;
        $summary = ['dry_run'=>$dryRun,'busy'=>false,'selected'=>0,'processed'=>0,'errors'=>0,'details'=>[]];
        if ($dryRun) {
            $candidates = self::dueCandidates($db,$limit,$onlyOrder);
            $summary['selected'] = count($candidates);
            foreach ($candidates as $candidate) $summary['details'][] = self::detail($candidate,'dry_run');
            return $summary;
        }
        if (!self::acquire($db,self::RUN_LOCK)) {
            $summary['busy'] = true;
            return $summary;
        }
        try {
            $candidates = self::dueCandidates($db,$limit,$onlyOrder);
            $summary['selected'] = count($candidates);
            foreach ($candidates as $candidate) {
                $orderNumber = (string)$candidate['order_number'];
                if (!preg_match('/\A[A-Za-z0-9_-]{1,64}\z/',$orderNumber)) {
                    // Do not print invalid arbitrary DB strings as log messages.
                    $summary['errors']++;
                    $summary['details'][] = ['result'=>'invalid_order','message'=>'数据中存在无效退款订单号，请人工核对'];
                    continue;
                }
                $lock = self::lockName($orderNumber);
                $held = false;
                try {
                    $held = self::acquire($db,$lock);
                    if (!$held) {
                        $summary['details'][] = self::detail($candidate,'order_busy');
                        continue;
                    }
                    $record = self::dueRecord($db,$orderNumber);
                    if (!$record) {
                        $summary['details'][] = self::detail($candidate,'no_longer_due');
                        continue;
                    }
                    $summary['processed']++;
                    $gatewayDetail = null;
                    if ($record['status'] !== 'success') {
                        try {
                            // Read-only query for the exact existing refund_no.
                            // No code path can generate or submit a new refund.
                            $result = OriginalPaymentRefundGateway::query($db,self::snapshot($record),(string)$record['refund_no']);
                            $gatewayDetail = (string)($result['detail'] ?? '');
                            if ($gatewayDetail === '') $gatewayDetail = null;
                            $record = self::recordGatewayResult($db,$record,$result);
                        } catch (Throwable $e) {
                            $summary['errors']++;
                            try { self::touchFailedQuery($db,$record); } catch (Throwable $ignored) {}
                            $summary['details'][] = self::detail($record,'query_verification_failed',self::gatewaySafeMessage($e));
                            continue;
                        }
                    }
                    try {
                        $record = self::reconcileWallet($db,$record);
                    } catch (Throwable $e) {
                        $summary['errors']++;
                        try { self::touchFailedWallet($db,$record); } catch (Throwable $ignored) {}
                        $summary['details'][] = self::detail($record,'wallet_pending','支付渠道已确认退款成功，钱包事务失败待核实');
                        continue;
                    }
                    $summary['details'][] = self::detail($record,$record['status']==='success' ? 'success' : 'waiting_or_review', $record['status']==='success' ? null : $gatewayDetail);
                } catch (Throwable $e) {
                    $summary['errors']++;
                    $summary['details'][] = self::detail($candidate,'reconcile_failed','退款对账数据库读取或锁异常，请检查服务端');
                } finally {
                    if ($held) self::release($db,$lock);
                }
            }
        } finally {
            self::release($db,self::RUN_LOCK);
        }
        return $summary;
    }
}
