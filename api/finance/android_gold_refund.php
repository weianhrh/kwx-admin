<?php
declare(strict_types=1);
require_once __DIR__.'/../lib/kwx_guard.php';
if(($_SERVER['REQUEST_METHOD']??'')==='POST' && in_array((json_decode(file_get_contents('php://input'),true,512,JSON_BIGINT_AS_STRING)['action']??''),["submit"],true)) kwxGuardStep($_COOKIE['session_token']??'');

// Android gold orders only. Never route a request here to the wallet refund flow.
ini_set('display_errors', '0');
ini_set('log_errors', '1');

require_once __DIR__ . '/../Database.php';
require_once __DIR__ . '/../lib/OriginalPaymentRefundPolicy.php';
require_once __DIR__ . '/../lib/OriginalPaymentRefundGateway.php';
require_once __DIR__ . '/../lib/AndroidGoldRefundService.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');

function goldRefundOut(int $code, string $message, array $data = []): void
{
    echo json_encode(['code'=>$code, 'msg'=>$message, 'data'=>$data], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function goldRefundRows(Database $db, string $sql, array $params = []): array
{
    $rows = $db->query($sql, $params);
    if (!is_array($rows)) throw new RuntimeException('退款数据库读取失败');
    return $rows;
}

function goldRefundWrite(Database $db, string $sql, array $params): void
{
    if ($db->query($sql, $params, true) !== 1) throw new RuntimeException('退款数据库写入失败');
}

function goldRefundLog(string $stage, Throwable $error): void
{
    // Never put raw provider replies, database errors, private paths or tokens in the response/log.
    error_log('[kwx android gold refund] ' . $stage . ': ' . get_class($error));
}

/** Monetary input has already been validated by the immutable order service. */
function goldRefundMoney($fen): string
{
    $fen = (int)$fen;
    if ($fen < 1) throw new RuntimeException('退款金额异常');
    return sprintf('%d.%02d', intdiv($fen, 100), $fen % 100);
}

function goldRefundInteger($value): ?string
{
    return $value === null ? null : (string)$value;
}

function goldRefundNotice(): string
{
    return '按本笔安卓金币订单实际支付金额原路退回。退款确认成功后，以当时金币余额为准：余额足够扣回本单全部到账金币（含赠送），余额不足则仍然退款、本次不扣减金币，不会以后追扣。仅处理金币，不扣减钱包或电池余额。';
}

function goldRefundCleanupLabel(string $cleanup, bool $preview = false): string
{
    switch ($cleanup) {
        case 'deducted':
            return $preview ? '预计扣回本单全部到账金币，以退款成功时余额为准' : '本单全部到账金币已扣回';
        case 'skipped_insufficient':
            return $preview ? '当前金币余额不足，预计原路退款但不扣金币' : '金币余额不足，本次未扣减，不会以后追扣';
        case 'pending': return '金币处理待确认';
        case 'not_applicable': return '无需处理金币';
        default: return '';
    }
}

function goldRefundStatusLabel(string $status, string $cleanup): string
{
    if ($status === 'success') {
        if ($cleanup === 'pending') return '原路退款成功（金币处理待确认）';
        if ($cleanup === 'skipped_insufficient') return '原路退款成功（金币余额不足未扣）';
        return '原路退款成功';
    }
    if ($status === 'pending') return '退款处理中';
    if ($status === 'failed') return '退款异常（需核查）';
    if ($status === 'unknown') return '退款结果待核实';
    return '';
}

function goldRefundIdentity(array $row, $requestedId, $requestedUid): void
{
    $actualId = $row['android_order_id'] ?? $row['id'] ?? null;
    if ($actualId === null || !array_key_exists('uid', $row)
        || ($requestedId !== null && (string)$actualId !== $requestedId)
        || ($requestedUid !== null && (string)$row['uid'] !== $requestedUid)) {
        throw new DomainException('订单身份不一致，请刷新充值查询页面');
    }
}

function goldRefundRequestId(array $request, string $key): ?string
{
    if (!array_key_exists($key, $request)) return null;
    $v = $request[$key];
    if (!is_int($v) && !is_string($v)) throw new DomainException('退款参数无效');
    $v = (string)$v;
    if (!preg_match('/\A[1-9][0-9]{0,19}\z/', $v)) throw new DomainException('退款参数无效');
    return $v;
}

function goldRefundPayload(array $record): array
{
    $status = (string)$record['status'];
    $cleanup = (string)$record['gold_cleanup_status'];
    $settled = $status === 'success' && in_array($cleanup, ['deducted','skipped_insufficient','not_applicable'], true);
    $label = goldRefundCleanupLabel($cleanup);
    $canQuery = AndroidGoldRefundService::canQuery($record);
    return [
        'source'=>'android_gold', 'order_number'=>(string)$record['order_number'],
        'id'=>(string)$record['android_order_id'], 'android_order_id'=>(string)$record['android_order_id'],
        'uid'=>(string)$record['uid'], 'shop_type'=>'金币充值',
        'payment_channel'=>($record['payment_channel'] === 'wechat' ? '微信' : '支付宝'),
        'refund_amount'=>goldRefundMoney($record['amount_fen']), 'total_gold'=>(string)$record['total_gold'],
        'refund_status'=>$status, 'refund_status_label'=>goldRefundStatusLabel($status,$cleanup),
        'gold_before'=>$settled ? goldRefundInteger($record['gold_before']) : null,
        'gold_after'=>$settled ? goldRefundInteger($record['gold_after']) : null,
        'gold_debit'=>$settled ? goldRefundInteger($record['gold_deducted']) : null,
        'gold_cleanup_status'=>$cleanup, 'gold_cleanup_status_label'=>$label,
        'accounting_status_label'=>$label, 'accounting_notice'=>goldRefundNotice(),
        'gateway_verified'=>$status === 'success', 'can_submit'=>false, 'can_query'=>$canQuery,
        'refund_action'=>$canQuery ? 'query' : 'none'
    ];
}

function goldRefundPreviewPayload(array $order, array $snapshot, array $plan): array
{
    $cleanup = (string)$plan['gold_cleanup_status'];
    return [
        'source'=>'android_gold', 'order_number'=>(string)$order['order_number'],
        'id'=>(string)$order['id'], 'android_order_id'=>(string)$order['id'],
        'uid'=>(string)$order['uid'], 'shop_type'=>'金币充值', 'product_name'=>(string)$order['product_name'],
        'payment_channel'=>(string)$snapshot['channel'],
        'refund_amount'=>goldRefundMoney($snapshot['amount_fen']), 'total_gold'=>(string)$order['total_gold'],
        'gold_before'=>goldRefundInteger($plan['gold_before']),
        'gold_after'=>goldRefundInteger($plan['gold_after']),
        'gold_debit'=>goldRefundInteger($plan['gold_deducted']),
        'gold_cleanup_status'=>$cleanup, 'gold_cleanup_status_label'=>goldRefundCleanupLabel($cleanup,true),
        'accounting_status_label'=>goldRefundCleanupLabel($cleanup,true), 'accounting_notice'=>goldRefundNotice(),
        'gateway_verified'=>true, 'can_submit'=>false, 'can_query'=>false
    ];
}

// Array insertion order is not part of the gateway's immutable identity.
function goldRefundSameSnapshot(array $a,array $b): bool
{
    ksort($a, SORT_STRING);
    ksort($b, SORT_STRING);
    return $a === $b;
}

function goldRefundEligible(array $order): void
{
    [$reason,$message] = AndroidGoldRefundService::eligibility($order);
    if ($reason !== '') throw new DomainException($message);
}

$db = null;
$lockName = null;
$lockHeld = false;
$recordReserved = false;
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
    if (isset($_SERVER['HTTP_ORIGIN'])) {
        $origin = parse_url((string)$_SERVER['HTTP_ORIGIN']);
        $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
        $originHost = is_array($origin)
            ? strtolower((string)($origin['host'] ?? '')) . (isset($origin['port']) ? ':'.$origin['port'] : '') : '';
        if ($originHost === '' || $originHost !== $host || !in_array($origin['scheme'] ?? '', ['https','http'], true)
            || isset($origin['user']) || isset($origin['pass']) || isset($origin['path'])
            || isset($origin['query']) || isset($origin['fragment'])) {
            throw new DomainException('禁止跨站操作退款');
        }
    }
    $type = strtolower(trim(explode(';',(string)($_SERVER['CONTENT_TYPE'] ?? ''),2)[0]));
    if ($type !== 'application/json') throw new DomainException('请提交 JSON');
    $raw = file_get_contents('php://input');
    if (!is_string($raw) || strlen($raw)>16384) throw new DomainException('请求格式错误');
    $request = json_decode($raw,true,512,JSON_BIGINT_AS_STRING);
    if (!is_array($request)) throw new DomainException('请求格式错误');
    $action = $request['action'] ?? '';
    $orderNumber = $request['order_number'] ?? '';
    if (($request['source'] ?? '') !== 'android_gold' || !is_string($action) || !in_array($action,['preview','submit','query'],true)
        || !is_string($orderNumber) || !preg_match('/\A[A-Za-z0-9_-]{1,32}\z/',$orderNumber)) {
        throw new DomainException('安卓金币退款参数无效');
    }
    $requestedId = goldRefundRequestId($request,'android_order_id');
    $idAlias = goldRefundRequestId($request,'id');
    if ($requestedId !== null && $idAlias !== null && $requestedId !== $idAlias) throw new DomainException('订单身份不一致');
    $requestedId = $requestedId ?? $idAlias;
    $requestedUid = goldRefundRequestId($request,'uid');

    $sessionToken = $_COOKIE['session_token'] ?? '';
    if (!is_string($sessionToken) || $sessionToken === '' || strlen($sessionToken)>255) {
        goldRefundOut(1001,'登录已失效，请重新登录'); return;
    }
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $db = new Database();
    if (!$db->getConnection()->set_charset('utf8mb4')) throw new RuntimeException('字符集初始化失败');
    $session = OriginalPaymentRefundPolicy::inspectAdmin($db,$sessionToken);
    $admin = $session['admin'];
    if (!$admin) {
        goldRefundOut(1002,(string)$session['message']); return;
    }
    $adminUid = (int)$admin['uid'];
    if (!AndroidGoldRefundService::schemaReady($db)) throw new DomainException('安卓金币退款数据库尚未升级，请先执行新版退款 SQL');

    // Same named lock as the old refund flow. The old submit path also rejects
    // a matching canonical Android order, including provider-transaction mirrors.
    $lockName = AndroidGoldRefundService::lockName($orderNumber);
    $locks = goldRefundRows($db,'SELECT GET_LOCK(?,2) AS acquired',[$lockName]);
    $lockHeld = (int)($locks[0]['acquired'] ?? 0) === 1;
    if (!$lockHeld) throw new DomainException('该订单退款正在处理，请稍后查询');

    $existing = AndroidGoldRefundService::find($db,$orderNumber);
    if ($existing !== null) {
        goldRefundIdentity($existing,$requestedId,$requestedUid);
        $gatewayDetail = '';
        if ($action === 'query' && AndroidGoldRefundService::canQuery($existing)) {
            // This branch can only query the immutable, previously persisted refund number.
            try {
                if ($existing['status'] !== 'success') {
                    $result = OriginalPaymentRefundGateway::query($db,AndroidGoldRefundService::snapshot($existing),(string)$existing['refund_no']);
                    $gatewayDetail = (string)($result['detail'] ?? '');
                    $existing = AndroidGoldRefundService::recordGatewayResult($db,$existing,$result,$adminUid);
                }
            } catch (Throwable $error) {
                goldRefundLog('query failed',$error);
                goldRefundOut(0,'暂未核实退款结果，请查询原退款单，不要重新申请',goldRefundPayload($existing)); return;
            }
            try {
                $existing = AndroidGoldRefundService::applyVerifiedSuccess($db,$existing);
            } catch (Throwable $error) {
                goldRefundLog('gold reconciliation pending',$error);
                goldRefundOut(0,'支付渠道已确认退款成功；金币处理待核查，请再次查询退款状态',goldRefundPayload($existing)); return;
            }
        }
        $label = goldRefundStatusLabel((string)$existing['status'],(string)$existing['gold_cleanup_status']);
        goldRefundOut(0,$gatewayDetail !== '' && $existing['status'] !== 'success' ? $gatewayDetail : $label,goldRefundPayload($existing));
        return;
    }

    if ($action === 'query') throw new DomainException('该安卓金币订单不存在退款记录');
    $order = AndroidGoldRefundService::loadOrder($db,$orderNumber);
    goldRefundIdentity($order,$requestedId,$requestedUid);
    goldRefundEligible($order);
    // Already reserved/refunded by the old flow? Never issue another provider
    // refund, even if the historical refund is still processing/unknown.
    AndroidGoldRefundService::assertNoLegacyRefund($db,$order);

    if ($action === 'preview') {
        $plan = AndroidGoldRefundService::preview($db,$order);
        try {
            $snapshot = OriginalPaymentRefundGateway::prepareAndroidGold($db,$order);
        } catch (Throwable $error) {
            goldRefundLog('signed order preflight failed',$error);
            goldRefundOut(400,'未发起退款：'.OriginalPaymentRefundGateway::safePreviewMessage($error),[
                'source'=>'android_gold','order_number'=>$orderNumber,'uid'=>(string)$order['uid'],
                'android_order_id'=>(string)$order['id'],'shop_type'=>'金币充值',
                'gateway_verified'=>false,'can_submit'=>false
            ]); return;
        }
        if ((string)$order['amount_fen'] !== (string)$snapshot['amount_fen']) throw new DomainException('原实付金额与本地订单不一致');
        $payload = goldRefundPreviewPayload($order,$snapshot,$plan);
        if (!OriginalPaymentRefundPolicy::enabled()) {
            goldRefundOut(0,'原支付订单验单通过；实际退款安全开关未启用',$payload); return;
        }

        $token = bin2hex(random_bytes(32));
        $snapshotJson = json_encode([
            'mode'=>'android_gold_refund_v1',
            'gateway'=>$snapshot,
            'business'=>AndroidGoldRefundService::businessSnapshot($order)
        ],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        // Confirmation itself performs no refund or balance change. Tokens bind
        // to the session, exact order, actor and current immutable business fields.
        $db->query('DELETE FROM kwx_android_gold_refund_confirmations WHERE expires_at < NOW() - INTERVAL 1 DAY LIMIT 1000',[],true);
        goldRefundWrite($db,'INSERT INTO kwx_android_gold_refund_confirmations(token_hash,session_hash,admin_uid,order_number,android_order_id,uid,snapshot,expires_at) VALUES(?,?,?,?,?,?,?,NOW()+INTERVAL 5 MINUTE)',
            [hash('sha256',$token),hash('sha256',$sessionToken),$adminUid,$orderNumber,$order['id'],$order['uid'],$snapshotJson]);
        $payload['confirm_token'] = $token;
        $payload['can_submit'] = true;
        goldRefundOut(0,'请核对并二次确认本笔金币实付金额原路退款',$payload);
        return;
    }

    if (!OriginalPaymentRefundPolicy::enabled()) throw new DomainException('当前未启用实际退款安全开关');
    if (($request['accounting_confirmed'] ?? false) !== true) throw new DomainException('请先确认退款及金币余额处理规则');
    $token = $request['confirm_token'] ?? '';
    if (!is_string($token) || !preg_match('/\A[0-9a-f]{64}\z/',$token)) throw new DomainException('缺少有效二次确认，请重新打开退款确认');
    $tokenHash = hash('sha256',$token);
    $confirm = goldRefundRows($db,'SELECT * FROM kwx_android_gold_refund_confirmations WHERE token_hash=? AND session_hash=? AND admin_uid=? AND order_number=? AND expires_at>NOW() AND used_at IS NULL LIMIT 1',
        [$tokenHash,hash('sha256',$sessionToken),$adminUid,$orderNumber]);
    if (count($confirm) !== 1) throw new DomainException('二次确认已过期，请重新核对订单');
    $preview = json_decode((string)$confirm[0]['snapshot'],true,512,JSON_BIGINT_AS_STRING);
    if (!is_array($preview) || ($preview['mode'] ?? '') !== 'android_gold_refund_v1'
        || !is_array($preview['gateway'] ?? null) || !is_array($preview['business'] ?? null)
        || (string)$confirm[0]['android_order_id'] !== (string)$order['id']
        || (string)$confirm[0]['uid'] !== (string)$order['uid']
        || AndroidGoldRefundService::businessSnapshot($order) !== $preview['business']) {
        throw new DomainException('订单或退款规则发生变化，请重新核对');
    }

    // Verify the live signed gateway order again at submit, then lock/recheck
    // the original local order and its user before the durable reservation.
    try {
        $snapshot = OriginalPaymentRefundGateway::prepareAndroidGold($db,$order);
    } catch (Throwable $error) {
        goldRefundLog('signed submit preflight failed',$error);
        throw new DomainException('未发起退款：'.OriginalPaymentRefundGateway::safePreviewMessage($error));
    }
    if (!goldRefundSameSnapshot($snapshot,$preview['gateway'])) throw new DomainException('原支付信息已变化，请重新核对');
    $freshAdmin = OriginalPaymentRefundPolicy::activeAdmin($db,$sessionToken);
    if (!$freshAdmin || (int)$freshAdmin['uid'] !== $adminUid || !OriginalPaymentRefundPolicy::enabled()) {
        throw new DomainException('权限或退款配置已变更');
    }

    // WX refund ID max is 64; distinct prefix prevents collision with old flow.
    $refundNo = 'KWXGR'.bin2hex(random_bytes(16));
    $conn = $db->getConnection();
    if (!$conn->begin_transaction()) throw new RuntimeException('退款记录事务开始失败');
    try {
        $locked = AndroidGoldRefundService::loadOrder($db,$orderNumber,true);
        goldRefundIdentity($locked,$requestedId,$requestedUid);
        goldRefundEligible($locked);
        if (AndroidGoldRefundService::businessSnapshot($locked) !== $preview['business']) throw new DomainException('原订单信息已变化，请重新核对');
        AndroidGoldRefundService::assertNoLegacyRefund($db,$locked);
        AndroidGoldRefundService::preview($db,$locked,true);
        if (!OriginalPaymentRefundPolicy::enabled()) throw new DomainException('退款配置已关闭');

        goldRefundWrite($db,'UPDATE kwx_android_gold_refund_confirmations SET used_at=NOW() WHERE token_hash=? AND session_hash=? AND admin_uid=? AND order_number=? AND used_at IS NULL AND expires_at>NOW()',
            [$tokenHash,hash('sha256',$sessionToken),$adminUid,$orderNumber]);
        AndroidGoldRefundService::createRecord($db,$locked,$snapshot,$adminUid,$refundNo);
        $recordReserved = true;
        if (!$conn->commit()) throw new RuntimeException('退款记录事务未确认提交');
    } catch (Throwable $error) {
        try { $conn->rollback(); } catch (Throwable $ignored) {}
        throw $error;
    }

    // The committed record is the sole authority for a single gateway call.
    // On a crash/timeout/ambiguous DB commit, do not generate a new refund no.
    $record = AndroidGoldRefundService::find($db,$orderNumber);
    if ($record === null || (string)$record['refund_no'] !== $refundNo
        || !goldRefundSameSnapshot(AndroidGoldRefundService::snapshot($record),$snapshot)) {
        throw new RuntimeException('退款记录持久化未确认');
    }
    $freshAdmin = OriginalPaymentRefundPolicy::activeAdmin($db,$sessionToken);
    if (!OriginalPaymentRefundPolicy::enabled() || !$freshAdmin || (int)$freshAdmin['uid'] !== $adminUid) {
        $record = AndroidGoldRefundService::markNotSubmitted($db,$record);
        goldRefundOut(0,'退款开关或管理员会话已变更，未发起支付退款，需人工核查本退款单',goldRefundPayload($record));
        return;
    }

    try {
        $result = OriginalPaymentRefundGateway::submit($db,$snapshot,$refundNo);
        // Confirmed gateway status is persisted before local gold recovery.
        $record = AndroidGoldRefundService::recordGatewayResult($db,$record,$result,$adminUid);
    } catch (Throwable $error) {
        goldRefundLog('submit outcome unknown',$error);
        goldRefundOut(0,'退款结果待核实，禁止重复申请，请查询原退款单',goldRefundPayload($record));
        return;
    }
    try {
        // Re-evaluate balance at confirmed success only. Always full amount,
        // or final insufficient/no-debit. No wallet debit and no future retry.
        $record = AndroidGoldRefundService::applyVerifiedSuccess($db,$record);
    } catch (Throwable $error) {
        goldRefundLog('gold reconciliation pending after verified success',$error);
        goldRefundOut(0,'支付渠道已确认退款成功；金币处理待核查，请再次查询退款状态',goldRefundPayload($record));
        return;
    }
    $label = goldRefundStatusLabel((string)$record['status'],(string)$record['gold_cleanup_status']);
    $gatewayDetail = (string)($result['detail'] ?? '');
    goldRefundOut(0,$gatewayDetail !== '' && $record['status'] !== 'success' ? $gatewayDetail : $label,goldRefundPayload($record));
} catch (DomainException $error) {
    goldRefundOut(400,$error->getMessage());
} catch (Throwable $error) {
    goldRefundLog('operation failed',$error);
    goldRefundOut(500,$recordReserved
        ? '退款记录或结果待核实，请查询原退款记录，禁止重复提交'
        : '退款无法办理：订单、原商户配置或安全核验未通过，请核对服务端日志');
} finally {
    if ($db && $lockHeld && $lockName !== null) {
        try { $db->query('SELECT RELEASE_LOCK(?)',[$lockName]); } catch (Throwable $ignored) {}
    }
    if ($db) {
        try { $db->close(); } catch (Throwable $ignored) {}
    }
}
