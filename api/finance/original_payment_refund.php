<?php
declare(strict_types=1);
require_once __DIR__.'/../lib/kwx_guard.php';
if(($_SERVER['REQUEST_METHOD']??'')==='POST' && in_array((json_decode(file_get_contents('php://input'),true,512,JSON_BIGINT_AS_STRING)['action']??''),["submit"],true)) kwxGuardStep($_COOKIE['session_token']??'');

// JSON API: retain server-side logs, never prepend PHP diagnostics to JSON.
ini_set('display_errors', '0');
ini_set('log_errors', '1');

require_once __DIR__ . '/../Database.php';
require_once __DIR__ . '/../lib/OriginalPaymentRefundPolicy.php';
require_once __DIR__ . '/../lib/OriginalPaymentRefundGateway.php';
require_once __DIR__ . '/../lib/OriginalPaymentRefundAccounting.php';
require_once __DIR__ . '/../lib/OriginalPaymentRefundReconciler.php';
require_once __DIR__ . '/../lib/AndroidGoldRefundService.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');

function refundOut(int $code, string $message, array $data = []): void {
    echo json_encode(['code'=>$code, 'msg'=>$message, 'data'=>$data], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function refundRows(Database $db, string $sql, array $values): array {
    $r = $db->query($sql, $values);
    if (!is_array($r)) throw new RuntimeException('数据库读取失败');
    return $r;
}

function refundWrite(Database $db, string $sql, array $values, bool $mustChange = true): void {
    $r = $db->query($sql, $values, true);
    if ($r === false || ($mustChange && $r !== 1)) throw new RuntimeException('退款记录写入失败');
}

function refundLog(string $stage, Throwable $e): void {
    // Do not log raw provider replies, credentials, session cookies or tokens.
    error_log('[kwx original refund] ' . $stage . ': ' . get_class($e) . ': '
        . substr(str_replace(["\r","\n"], ' ', $e->getMessage()), 0, 300));
}

function refundExisting(Database $db, string $orderNumber): ?array {
    return OriginalPaymentRefundReconciler::find($db,$orderNumber);
}

function refundOrder(Database $db, string $orderNumber, bool $forUpdate = false): array {
    $r = refundRows($db,
        'SELECT id,uid,order_number,payer_total,status,payment_channel,transaction_id,third_trade_no,third_party,shop_id,shop_type,reservation_id,product_name FROM RechargeOrders WHERE order_number=? LIMIT 2'
        . ($forUpdate ? ' FOR UPDATE' : ''), [$orderNumber]);
    if (count($r) !== 1 || (string)$r[0]['order_number'] !== $orderNumber) {
        throw new DomainException('原支付订单不存在、编号不完全一致或单号不唯一，禁止退款');
    }
    $eligibility = OriginalPaymentRefundPolicy::eligibility($r[0]);
    if ($eligibility[0] !== '') throw new DomainException($eligibility[1]);
    // Never reserve a wallet refund for the canonical Android gold order or a provider transaction mirror.
    AndroidGoldRefundService::guardLegacyMirror($db,$r[0]);
    return $r[0];
}

function refundSnapshot(array $record): array {
    return OriginalPaymentRefundReconciler::snapshot($record);
}

function refundDecimal($fen): ?string {
    if ($fen === null || $fen === '') return null;
    $fen = (int)$fen;
    $absolute = abs($fen);
    return ($fen < 0 ? '-' : '') . sprintf('%d.%02d', intdiv($absolute,100), $absolute % 100);
}

function refundIsNewMode(array $record): bool {
    return ($record['accounting_mode'] ?? '') === OriginalPaymentRefundPolicy::mode();
}

function refundCanQuery(array $record): bool {
    return ($record['status'] ?? '') !== 'success'
        || (refundIsNewMode($record) && ($record['wallet_cleanup_status'] ?? '') === 'pending');
}

function refundPayload(array $r): array {
    $status = (string)$r['status'];
    $cleanup = (string)($r['wallet_cleanup_status'] ?? 'legacy_manual');
    $accounting = (string)$r['accounting_status'];
    if (!refundIsNewMode($r)) $cleanup = 'legacy_manual';
    $canQuery = refundCanQuery($r);
    $settled = in_array($cleanup, ['deducted','skipped_insufficient','not_applicable'], true);
    $label = OriginalPaymentRefundPolicy::accountingLabel($accounting, $cleanup);
    return [
        'order_number'=>(string)$r['order_number'], 'uid'=>(int)$r['uid'],
        'payment_channel'=>(string)$r['channel'], 'refund_amount'=>refundDecimal($r['amount_fen']),
        'refund_status'=>$status, 'refund_status_label'=>OriginalPaymentRefundPolicy::label($status,$accounting,$cleanup),
        'shop_type'=>(string)($r['shop_type'] ?? ''), 'shop_id'=>$r['shop_id'] ?? null,
        'venue_id'=>$r['venue_id'] ?? null, 'reservation_id'=>(string)($r['reservation_id'] ?? ''),
        'wallet_debit'=>$settled ? refundDecimal($r['wallet_deducted_fen']) : null,
        'wallet_before'=>$settled ? refundDecimal($r['wallet_before_fen']) : null,
        'wallet_after'=>$settled ? refundDecimal($r['wallet_after_fen']) : null,
        'wallet_cleanup_status'=>$cleanup, 'wallet_cleanup_status_label'=>$label,
        'accounting_status'=>$accounting, 'accounting_status_label'=>$label,
        'can_submit'=>false, 'can_query'=>$canQuery, 'refund_action'=>$canQuery ? 'query' : 'none',
        'accounting_notice'=>OriginalPaymentRefundPolicy::notice()
    ];
}

function refundPreviewPayload(array $order, array $snapshot, array $plan): array {
    $cleanup = (string)$plan['wallet_preview_status'];
    $labels = [
        'deducted'=>'预计退款成功后扣减本单实付金额，以成功时余额为准',
        'skipped_insufficient'=>'当前余额不足，预计不扣减；退款仍按实付金额办理',
        'not_applicable'=>'套餐购买不扣钱包余额',
    ];
    return [
        'order_number'=>(string)$order['order_number'], 'uid'=>(int)$order['uid'],
        'payment_channel'=>$snapshot['channel'], 'product_name'=>(string)$order['product_name'],
        'shop_type'=>(string)$plan['shop_type'], 'shop_id'=>$plan['shop_id'],
        'venue_id'=>$plan['venue_id'], 'reservation_id'=>$plan['reservation_id'],
        'reservation_status'=>$plan['reservation_status'],
        'reservation_evidence'=>(string)($plan['reservation_evidence'] ?? ''),
        'refund_amount'=>refundDecimal($snapshot['amount_fen']),
        'wallet_debit'=>refundDecimal($plan['wallet_clear_fen']),
        'wallet_before'=>refundDecimal($plan['wallet_before_fen']),
        'wallet_after'=>refundDecimal($plan['wallet_after_fen']),
        'wallet_preview_status'=>$cleanup, 'wallet_cleanup_status'=>$cleanup,
        'wallet_cleanup_status_label'=>$labels[$cleanup] ?? '',
        'accounting_status_label'=>$labels[$cleanup] ?? '',
        'accounting_notice'=>OriginalPaymentRefundPolicy::notice(),
        'gateway_verified'=>true, 'can_submit'=>false, 'can_query'=>false
    ];
}

/** Snapshot only the immutable business association, not spendable wallet balance.
 * A wallet balance can change while a gateway request is processing.
 * The final debit is decided transactionally only after verified provider success. */
function refundBusinessSnapshot(array $order, array $plan): array {
    return [
        'shop_type'=>(string)$plan['shop_type'], 'shop_id'=>(string)$plan['shop_id'],
        'venue_id'=>$plan['venue_id'] === null ? null : (string)$plan['venue_id'],
        'reservation_id'=>(string)$plan['reservation_id'], 'reservation_status'=>(string)$plan['reservation_status'],
        'reservation_evidence'=>(string)($plan['reservation_evidence'] ?? ''),
        'product_name'=>(string)$order['product_name'], 'paid_fen'=>(int)$plan['paid_fen']
    ];
}

function refundResult(Database $db, array $record, array $result, int $adminUid): array {
    return OriginalPaymentRefundReconciler::recordGatewayResult($db,$record,$result,$adminUid);
}

function refundReconcileWallet(Database $db, array $record): array {
    return OriginalPaymentRefundReconciler::reconcileWallet($db,$record);
}

$db = null;
$lockName = null;
$lockHeld = false;
$recordCreated = false;
$orderNumber = '';
try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        header('Allow: POST');
        throw new DomainException('仅支持 POST');
    }
    $fetchSite = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? '';
    if ($fetchSite !== '' && $fetchSite !== 'same-origin' && $fetchSite !== 'none') {
        throw new DomainException('禁止跨站操作退款');
    }
    if (!empty($_SERVER['HTTP_ORIGIN'])) {
        $origin = parse_url((string)$_SERVER['HTTP_ORIGIN']);
        $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
        $originHost = strtolower((string)($origin['host'] ?? '')) . (isset($origin['port']) ? ':'.$origin['port'] : '');
        if ($originHost === '' || $originHost !== $host || !in_array($origin['scheme'] ?? '', ['https','http'],true)
            || isset($origin['user']) || isset($origin['pass']) || isset($origin['path'])
            || isset($origin['query']) || isset($origin['fragment'])) {
            throw new DomainException('禁止跨站操作退款');
        }
    }
    $contentType = strtolower(trim(explode(';', (string)($_SERVER['CONTENT_TYPE'] ?? ''),2)[0]));
    if ($contentType !== 'application/json') throw new DomainException('请提交 JSON');
    $raw = file_get_contents('php://input');
    if (!is_string($raw) || strlen($raw) > 16384) throw new DomainException('请求格式错误');
    $request = json_decode($raw,true);
    if (!is_array($request)) throw new DomainException('请求格式错误');
    $action = $request['action'] ?? '';
    $orderNumber = $request['order_number'] ?? '';
    if (isset($request['source']) && $request['source'] !== 'recharge') throw new DomainException('请使用对应订单的退款接口');
    if (!is_string($action) || !in_array($action,['preview','submit','query'],true)
        || !is_string($orderNumber) || !preg_match('/\A[A-Za-z0-9_-]{1,64}\z/',$orderNumber)) {
        throw new DomainException('退款参数无效');
    }
    $sessionToken = $_COOKIE['session_token'] ?? '';
    if (!is_string($sessionToken) || $sessionToken === '') {
        refundOut(1001,'登录已失效，请重新登录'); return;
    }
    $db = new Database();
    $session = OriginalPaymentRefundPolicy::inspectAdmin($db,$sessionToken);
    $admin = $session['admin'];
    if (!$admin) {
        refundOut(1002,(string)$session['message']); return;
    }
    $adminUid = (int)$admin['uid'];
    if (!OriginalPaymentRefundPolicy::schemaReady($db)) throw new DomainException('退款功能数据库尚未完整升级，请先执行新版退款 SQL');

    // Serializes provider calls and wallet recovery per exact original order.
    // Unique recharge_id and channel+merchant+transaction indexes are independent guards.
    $lockName = OriginalPaymentRefundReconciler::lockName($orderNumber);
    $lock = refundRows($db,'SELECT GET_LOCK(?, 2) AS acquired',[$lockName]);
    $lockHeld = (int)($lock[0]['acquired'] ?? 0) === 1;
    if (!$lockHeld) throw new DomainException('该订单退款正在处理，请稍后查询');

    $existing = refundExisting($db,$orderNumber);
    if ($existing) {
        $gatewayDetail = '';
        if ($action === 'query' && refundCanQuery($existing)) {
            try {
                if ($existing['status'] !== 'success') {
                    // Read-only gateway query is allowed while the enable switch is off.
                    // It does not create another payment or refund request.
                    $result = OriginalPaymentRefundGateway::query($db,refundSnapshot($existing),(string)$existing['refund_no']);
                    $gatewayDetail = (string)($result['detail'] ?? '');
                    $existing = refundResult($db,$existing,$result,$adminUid);
                }
            } catch (Throwable $e) {
                refundLog('query could not be verified',$e);
                refundOut(0,'暂未核实退款结果（'.OriginalPaymentRefundGateway::safePreviewMessage($e).'）。请查询原退款单，不要重新申请',refundPayload($existing)); return;
            }
            try {
                $existing = refundReconcileWallet($db,$existing);
            } catch (Throwable $e) {
                refundLog('wallet reconciliation pending',$e);
                refundOut(0,'支付渠道已确认退款成功；余额处理待核查，请再次查询退款状态',refundPayload($existing)); return;
            }
        }
        $label = OriginalPaymentRefundPolicy::label((string)$existing['status'],(string)$existing['accounting_status'],(string)($existing['wallet_cleanup_status'] ?? 'legacy_manual'));
        // Gateway detail is constructed locally from fixed messages or signed,
        // allowlisted result codes, never raw payment response fields.
        refundOut(0,$gatewayDetail !== '' && $existing['status'] !== 'success' ? $gatewayDetail : $label,refundPayload($existing));
        return;
    }
    if ($action === 'query') throw new DomainException('该订单不存在退款记录');
    $order = refundOrder($db,$orderNumber);

    if ($action === 'preview') {
        // Eligibility check includes linked terminal package reservation for BOTH
        // preview and submit. This stage never modifies wallet or sends a refund.
        try {
            $plan = OriginalPaymentRefundAccounting::plan($db,$order);
        } catch (DomainException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            // Accounting helper validates local associations and terminal state.
            // Give the actionable business reason, never DB/SQL exception text.
            refundLog('preview accounting rejected',$e);
            throw new DomainException('退款关联账务或预约状态未通过核对：请确认套餐已取消/已完成、场地套餐关联正确，或检查服务端日志');
        }
        try {
            $snapshot = OriginalPaymentRefundGateway::prepare($db,$order);
        } catch (Throwable $e) {
            refundLog('signed payment preflight failed',$e);
            refundOut(400,'未发起退款：'.OriginalPaymentRefundGateway::safePreviewMessage($e),[
                'order_number'=>$orderNumber, 'uid'=>(int)$order['uid'], 'payment_channel'=>$order['payment_channel'],
                'shop_type'=>$order['shop_type'], 'gateway_verified'=>false, 'can_submit'=>false
            ]);
            return;
        }
        if ((int)$plan['paid_fen'] !== (int)$snapshot['amount_fen']) throw new DomainException('原支付金额与本地订单金额不一致');
        $payload = refundPreviewPayload($order,$snapshot,$plan);
        if (!OriginalPaymentRefundPolicy::enabled()) {
            refundOut(0,'原支付订单验单通过；新版实际退款开关未启用',$payload);
            return;
        }
        $token = bin2hex(random_bytes(32));
        // Invalidate all confirmations from earlier accounting modes; bind both
        // gateway data and current business association to the five-minute token.
        $snapshotJson = json_encode([
            'mode'=>OriginalPaymentRefundPolicy::mode(),
            'gateway'=>$snapshot,
            'business'=>refundBusinessSnapshot($order,$plan),
            'wallet_preview'=>[
                'wallet_before_fen'=>$plan['wallet_before_fen'],
                'wallet_clear_fen'=>$plan['wallet_clear_fen'],
                'wallet_after_fen'=>$plan['wallet_after_fen'],
                'wallet_preview_status'=>$plan['wallet_preview_status']
            ]
        ],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        $db->query('DELETE FROM kwx_original_payment_refund_confirmations WHERE expires_at < NOW() - INTERVAL 1 DAY LIMIT 1000',[],true);
        refundWrite($db,'INSERT INTO kwx_original_payment_refund_confirmations(token_hash,session_hash,admin_uid,order_number,recharge_id,uid,snapshot,expires_at) VALUES(?,?,?,?,?,?,?,NOW()+INTERVAL 5 MINUTE)',
            [hash('sha256',$token),hash('sha256',$sessionToken),$adminUid,$orderNumber,$order['id'],$order['uid'],$snapshotJson]);
        $payload['confirm_token'] = $token;
        $payload['can_submit'] = true;
        refundOut(0,'请核对并二次确认本笔实付金额原路退款',$payload);
        return;
    }

    if (!OriginalPaymentRefundPolicy::enabled()) throw new DomainException('当前未启用新版实际退款');
    if (($request['accounting_confirmed'] ?? false) !== true) throw new DomainException('请先确认退款及余额处理规则');
    $token = $request['confirm_token'] ?? '';
    if (!is_string($token) || !preg_match('/\A[0-9a-f]{64}\z/',$token)) throw new DomainException('缺少有效二次确认，请重新打开退款确认');
    $tokenHash = hash('sha256',$token);
    $confirm = refundRows($db,'SELECT * FROM kwx_original_payment_refund_confirmations WHERE token_hash=? AND session_hash=? AND admin_uid=? AND order_number=? AND expires_at>NOW() AND used_at IS NULL LIMIT 1',
        [$tokenHash,hash('sha256',$sessionToken),$adminUid,$orderNumber]);
    if (!$confirm) throw new DomainException('二次确认已过期，请重新核对订单');
    $preview = json_decode((string)$confirm[0]['snapshot'],true);
    if (!is_array($preview) || ($preview['mode'] ?? '') !== OriginalPaymentRefundPolicy::mode()
        || !is_array($preview['gateway'] ?? null) || !is_array($preview['business'] ?? null)
        || (string)$confirm[0]['recharge_id'] !== (string)$order['id']
        || (string)$confirm[0]['uid'] !== (string)$order['uid']) {
        throw new DomainException('退款规则或订单信息已变化，请重新确认');
    }

    // Re-run live signed gateway check before reserving a unique refund number.
    try {
        $snapshot = OriginalPaymentRefundGateway::prepare($db,$order);
    } catch (Throwable $e) {
        refundLog('signed payment submit preflight failed',$e);
        throw new DomainException('未发起退款：'.OriginalPaymentRefundGateway::safePreviewMessage($e));
    }
    if ($snapshot !== $preview['gateway']) throw new DomainException('原支付信息已变化，请重新确认');
    $freshAdmin = OriginalPaymentRefundPolicy::activeAdmin($db,$sessionToken);
    if (!$freshAdmin || (int)$freshAdmin['uid'] !== $adminUid || !OriginalPaymentRefundPolicy::enabled()) {
        throw new DomainException('权限或退款配置已变更');
    }

    $refundNo = 'KWXR' . bin2hex(random_bytes(16));
    $conn = $db->getConnection();
    if (!$conn->begin_transaction()) throw new RuntimeException('无法开始退款记录事务');
    try {
        // Re-lock and compare all source identity under the local transaction.
        // This rechecks terminal package status and venue mapping, so an active
        // or changed reservation after preview cannot reach the provider.
        $lockedOrder = refundOrder($db,$orderNumber,true);
        foreach (['id','uid','order_number','payment_channel','transaction_id','third_trade_no','third_party','payer_total','shop_id','shop_type','reservation_id','product_name','status'] as $field) {
            if ((string)$lockedOrder[$field] !== (string)$order[$field]) throw new DomainException('原订单信息已变化，请重新确认');
        }
        try {
            $plan = OriginalPaymentRefundAccounting::plan($db,$lockedOrder,true);
        } catch (DomainException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            refundLog('submit accounting rejected',$e);
            throw new DomainException('套餐预约状态或退款账务已变化，请重新核对；未发起退款');
        }
        if (refundBusinessSnapshot($lockedOrder,$plan) !== $preview['business']
            || (int)$plan['paid_fen'] !== (int)$snapshot['amount_fen']) {
            throw new DomainException('订单类型、套餐或场地关联发生变化，请重新确认');
        }
        if (!OriginalPaymentRefundPolicy::enabled()) throw new DomainException('退款配置已关闭');
        // No wallet mutation here: only create the durable pending accounting record.
        refundWrite($db,'UPDATE kwx_original_payment_refund_confirmations SET used_at=NOW() WHERE token_hash=? AND used_at IS NULL AND expires_at>NOW()',[$tokenHash]);
        refundWrite($db,"INSERT INTO kwx_original_payment_refunds(order_number,recharge_id,uid,channel,merchant_id,app_id,transaction_id,amount_fen,refund_no,status,accounting_mode,admin_uid,latest_admin_uid,shop_id,shop_type,venue_id,reservation_id,wallet_cleanup_status) VALUES(?,?,?,?,?,?,?,?,?,'unknown',?,?,?,?,?,?,?,'pending')",
            [$orderNumber,$lockedOrder['id'],$lockedOrder['uid'],$snapshot['channel'],$snapshot['merchant_id'],$snapshot['app_id'],$snapshot['transaction_id'],$snapshot['amount_fen'],$refundNo,
                OriginalPaymentRefundPolicy::mode(),$adminUid,$adminUid,$plan['shop_id'],$plan['shop_type'],$plan['venue_id'],$plan['reservation_id']]);
        if (!$conn->commit()) throw new RuntimeException('退款记录事务未确认提交');
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }

    // Refund number first committed. No new payment request is allowed after a
    // crash, timeout, write failure or repeat submit; only query this number.
    $recordCreated = true;
    $record = refundExisting($db,$orderNumber);
    if (!$record || (string)$record['refund_no'] !== $refundNo || !refundIsNewMode($record)) {
        throw new RuntimeException('未确认退款记录，禁止调用支付接口');
    }
    // Fail closed if an operator disabled real refund or revoked session after
    // durable commit. Keep the record; do not erase it or regenerate refund_no.
    $freshAdmin = OriginalPaymentRefundPolicy::activeAdmin($db,$sessionToken);
    if (!OriginalPaymentRefundPolicy::enabled() || !$freshAdmin || (int)$freshAdmin['uid'] !== $adminUid) {
        refundWrite($db,"UPDATE kwx_original_payment_refunds SET gateway_detail='not_submitted_disabled_or_revoked' WHERE order_number=? AND status='unknown'",[$orderNumber],false);
        refundOut(0,'退款开关或管理员会话已变更，未发起支付退款，需要人工核查本退款单',refundPayload($record));
        return;
    }

    try {
        $result = OriginalPaymentRefundGateway::submit($db,$snapshot,$refundNo);
        // Confirmed provider result commits BEFORE any accounting work.
        $record = refundResult($db,$record,$result,$adminUid);
    } catch (Throwable $e) {
        refundLog('submit outcome unknown',$e);
        refundOut(0,'退款结果待核实，禁止重复申请，请查询原退款单',refundPayload($record)); return;
    }
    try {
        // Only a verified success may debit wallet; insufficient wallet is
        // recorded as a final no-debit result, not a failed gateway refund.
        $record = refundReconcileWallet($db,$record);
    } catch (Throwable $e) {
        refundLog('wallet reconciliation pending after verified success',$e);
        refundOut(0,'支付渠道已确认退款成功；余额处理待核查，请再次查询退款状态',refundPayload($record)); return;
    }
    $label = OriginalPaymentRefundPolicy::label((string)$record['status'],(string)$record['accounting_status'],(string)$record['wallet_cleanup_status']);
    $gatewayDetail = (string)($result['detail'] ?? '');
    refundOut(0,$gatewayDetail !== '' && $record['status'] !== 'success' ? $gatewayDetail : $label,refundPayload($record));
} catch (DomainException $e) {
    refundOut(400,$e->getMessage());
} catch (Throwable $e) {
    refundLog('operation failed',$e);
    refundOut(500,$recordCreated ? '退款结果待核实，请查询原退款记录，禁止重复提交' : '退款无法办理：订单、原商户配置或签名核验未通过，请先核对支付商户与服务端日志');
} finally {
    if ($db && $lockHeld && $lockName !== null) {
        try { $db->query('SELECT RELEASE_LOCK(?)',[$lockName]); } catch (Throwable $ignored) {}
    }
    if ($db) $db->close();
}
