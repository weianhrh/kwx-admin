<?php
declare(strict_types=1);

require_once __DIR__ . '/WechatAppPayConfig.php';

/**
 * Only adapter-authored, explicitly bounded diagnostics may be displayed to an
 * authenticated administrator. Never put raw gateway messages, keys, requests,
 * user data, database exception messages, or arbitrary configured paths here.
 */
final class OriginalPaymentRefundGatewayException extends RuntimeException
{
}

/**
 * Only gateway interaction. No changes to business balances, order or ledger.
 * The caller must persist the immutable prepare() result and refund number
 * before submit(), and never generate a new refund number for a retry.
 */
final class OriginalPaymentRefundGateway
{
    private const WX_URL = 'https://api.mch.weixin.qq.com';
    private const ALI_URL = 'https://openapi.alipay.com/gateway.do';

    public static function safePreviewMessage(Throwable $e): string
    {
        return $e instanceof OriginalPaymentRefundGatewayException
            ? $e->getMessage()
            : '支付渠道安全核验未通过，请检查原商户配置及服务器日志';
    }

    /** Show only the configured known merchant and its fixed allowlisted folder. */
    private static function wechatLabel(string $id): string
    {
        if (!preg_match('/\A[0-9]{10}\z/', $id) || !isset(WechatAppPayConfig::MERCHANTS[$id])) {
            return '微信原收款商户';
        }
        return '微信原收款商户 ' . $id . '（' . WechatAppPayConfig::MERCHANTS[$id][0] . '）';
    }

    private static function signedCode($code): string
    {
        // Values only from a signature-verified response. Never expose free text.
        return is_string($code) && preg_match('/\A[A-Za-z0-9_.-]{1,64}\z/', $code) ? $code : '未知';
    }

    private static function assertDistinctPlatformKey($private, $public, string $label): void
    {
        $merchant = @openssl_pkey_get_details($private);
        $platform = @openssl_pkey_get_details($public);
        if (!is_array($merchant) || !is_string($merchant['key'] ?? null) || ($merchant['type'] ?? null) !== OPENSSL_KEYTYPE_RSA
            || !is_array($platform) || !is_string($platform['key'] ?? null) || ($platform['type'] ?? null) !== OPENSSL_KEYTYPE_RSA) {
            throw new OriginalPaymentRefundGatewayException($label . '：无法核对RSA密钥格式');
        }
        if (hash_equals($merchant['key'], $platform['key'])) {
            throw new OriginalPaymentRefundGatewayException($label . '：验签公钥与商户自身私钥对应的公钥相同，请配置支付平台公钥，不能用商户应用公钥');
        }
    }

    public static function prepare(Database $db, array $order): array
    {
        if (($order['status'] ?? '') !== '支付成功') {
            throw new OriginalPaymentRefundGatewayException('仅支付成功的订单可以申请原路退款');
        }
        $channel = $order['payment_channel'] ?? '';
        $orderNo = (string) ($order['order_number'] ?? '');
        $transaction = (string) ($order['transaction_id'] ?? '');
        $amount = self::moneyToFen($order['payer_total'] ?? '');
        if (!in_array($channel, ['微信', '支付宝'], true)
            || !preg_match('/\A[A-Za-z0-9_\-|*]{1,64}\z/', $orderNo)
            || !preg_match('/\A[0-9]{8,64}\z/', $transaction)
            || $amount <= 0) {
            throw new OriginalPaymentRefundGatewayException('支付渠道、原支付流水号或实付金额不完整，请人工核对');
        }
        $snapshot = [
            'channel' => $channel,
            'order_number' => $orderNo,
            'transaction_id' => $transaction,
            'amount_fen' => $amount,
        ];
        if ($channel === '微信') {
            if (strlen($orderNo) > 32 || strlen($transaction) > 32) {
                throw new OriginalPaymentRefundGatewayException('微信支付原订单标识不合规');
            }
            $rows = $db->query(
                'SELECT merchant_id, app_id, channel, amount_fen FROM kwx_wechat_app_order_routes WHERE order_number = ?',
                [$orderNo]
            );
            if (!is_array($rows)) {
                throw new OriginalPaymentRefundGatewayException('无法读取微信原支付商户路由表 kwx_wechat_app_order_routes，请检查数据库配置');
            }
            if (count($rows) !== 1) {
                throw new OriginalPaymentRefundGatewayException('缺少唯一的微信原支付商户记录，不能按当前商户退款，请到原收款商户核对');
            }
            $route = $rows[0];
            $appId = (string) ($route['app_id'] ?? '');
            $merchantId = (string) ($route['merchant_id'] ?? '');
            $label = self::wechatLabel($merchantId);
            if (!isset(WechatAppPayConfig::MERCHANTS[$merchantId]) || $appId === ''
                || !in_array($route['channel'] ?? '', ['package', 'recharge'], true)) {
                throw new OriginalPaymentRefundGatewayException($label . '：原支付路由的 merchant_id、app_id 或 channel 不完整或未受支持，请核对订单路由');
            }
            if ((int) ($route['amount_fen'] ?? 0) !== $amount) {
                throw new OriginalPaymentRefundGatewayException($label . '：原支付路由 amount_fen 与充值订单实付 payer_total 不一致，优惠或异常订单需人工核对');
            }
            $snapshot += ['merchant_id' => $merchantId, 'app_id' => $appId];
            self::verifyWechatOriginalPayment($db, $snapshot);
        } else {
            $cfg = self::alipayProfile();
            // Alipay's configured app id is the credential profile identity.
            $snapshot += ['merchant_id' => $cfg['app_id'], 'app_id' => $cfg['app_id']];
            self::verifyAlipayOriginalPayment($cfg, $snapshot);
        }
        return $snapshot;
    }

    /**
     * Prepare an immutable gateway identity for a paid Android gold order.
     * RechargeOrders and kwx_wechat_app_order_routes are NOT the source of
     * the canonical historical merchant for these orders. No refund is sent
     * here: only the existing signed, exact original-transaction check.
     */
    public static function prepareAndroidGold(Database $db, array $androidOrder): array
    {
        if (($androidOrder['status'] ?? '') !== 'paid') {
            throw new OriginalPaymentRefundGatewayException('仅支付成功的安卓金币订单可以申请原路退款');
        }

        $channel = $androidOrder['payment_channel'] ?? '';
        $orderNo = $androidOrder['order_number'] ?? '';
        $transaction = $androidOrder['transaction_id'] ?? '';
        $rawFen = $androidOrder['amount_fen'] ?? null;
        $merchantId = $androidOrder['merchant_id'] ?? '';
        $appId = $androidOrder['app_id'] ?? '';
        // amount_fen is an unsigned INT in the canonical order; no price
        // conversion, rounding, inference from the current product, or
        // floating-point coercion of a malformed amount is allowed.
        if (!in_array($channel, ['wechat', 'alipay'], true)
            || !is_string($orderNo) || !preg_match('/\A[A-Za-z0-9_-]{1,32}\z/', $orderNo)
            || !is_string($transaction) || !preg_match('/\A[0-9]{8,64}\z/', $transaction)
            || (!is_int($rawFen) && !is_string($rawFen))
            || !preg_match('/\A[1-9][0-9]{0,9}\z/', (string) $rawFen)
            || (float) $rawFen > min(4294967295, PHP_INT_MAX)
            || !is_string($merchantId) || !is_string($appId) || $appId === '' || $merchantId === '') {
            throw new OriginalPaymentRefundGatewayException('金币原订单渠道、流水号、商户或金额信息不完整，禁止自动退款');
        }
        $snapshot = [
            'channel' => $channel === 'wechat' ? '微信' : '支付宝',
            'order_number' => $orderNo,
            'transaction_id' => $transaction,
            'amount_fen' => (int) $rawFen,
        ];

        if ($channel === 'wechat') {
            if (strlen($transaction) > 32
                || !preg_match('/\A[0-9]{10}\z/', $merchantId)
                || !isset(WechatAppPayConfig::MERCHANTS[$merchantId])
                || !preg_match('/\Awx[A-Za-z0-9]{16}\z/', $appId)) {
                throw new OriginalPaymentRefundGatewayException('金币原订单微信商户、应用或交易流水号不受支持，请核对原收款商户');
            }
            $snapshot += ['merchant_id' => $merchantId, 'app_id' => $appId];
            // wechatProfile() validates the pinned historical mchid / appid
            // pair and keys; it never switches to the current active merchant.
            self::verifyWechatOriginalPayment($db, $snapshot);
        } else {
            if (!preg_match('/\A2088[0-9]{12}\z/', $merchantId)
                || !preg_match('/\A[0-9]{16,32}\z/', $appId)) {
                throw new OriginalPaymentRefundGatewayException('金币原订单支付宝收款方或应用标识不完整，请核对原支付应用');
            }
            // Android's merchant_id is Alipay seller PID, not the credential
            // identity expected by the existing submit/query adapter. The
            // original application ID is pinned before the read-only query;
            // when available the signed query's seller_id must also match PID.
            $snapshot += ['merchant_id' => $appId, 'app_id' => $appId];
            $cfg = self::alipayProfile($snapshot);
            self::verifyAlipayOriginalPayment($cfg, $snapshot, $merchantId);
        }
        return $snapshot;
    }

    /** Verify the signed original WeChat payment for either order source. */
    private static function verifyWechatOriginalPayment(Database $db, array $snapshot): void
    {
        $merchantId = $snapshot['merchant_id'];
        $appId = $snapshot['app_id'];
        $orderNo = $snapshot['order_number'];
        $transaction = $snapshot['transaction_id'];
        $amount = $snapshot['amount_fen'];
        $label = self::wechatLabel($merchantId);
        $cfg = self::wechatProfile($db, $snapshot);
        $result = self::wechatRequest($cfg, 'GET',
            '/v3/pay/transactions/id/' . rawurlencode($transaction) . '?mchid=' . rawurlencode($merchantId));
        $remote = $result['data'];
        if ($result['http'] !== 200) {
            throw new OriginalPaymentRefundGatewayException($label . '：微信签名查单返回 HTTP '
                . (int) $result['http'] . '，错误码 ' . self::signedCode($remote['code'] ?? null) . '；请核对该商户原交易');
        }
        foreach ([
            'mchid' => $merchantId,
            'appid' => $appId,
            'out_trade_no' => $orderNo,
            'transaction_id' => $transaction,
        ] as $field => $expected) {
            if (($remote[$field] ?? '') !== $expected) {
                throw new OriginalPaymentRefundGatewayException($label . '：微信签名查单字段 ' . $field . ' 与原订单不一致，禁止自动退款');
            }
        }
        if (($remote['trade_state'] ?? '') !== 'SUCCESS') {
            throw new OriginalPaymentRefundGatewayException($label . '：微信签名查单交易状态 '
                . self::signedCode($remote['trade_state'] ?? null) . '，不是 SUCCESS，禁止自动退款');
        }
        if (($remote['amount']['currency'] ?? '') !== 'CNY') {
            throw new OriginalPaymentRefundGatewayException($label . '：微信签名查单币种不是 CNY，禁止自动退款');
        }
        if (($remote['amount']['total'] ?? null) !== $amount
            || ($remote['amount']['payer_total'] ?? null) !== $amount) {
            throw new OriginalPaymentRefundGatewayException($label . '：微信签名查单 amount.total / amount.payer_total 与原单实付金额不同或缺失，优惠订单需人工核对');
        }
    }

    /** Verify the signed original Alipay payment for either order source. */
    private static function verifyAlipayOriginalPayment(array $cfg, array $snapshot, ?string $expectedSellerId = null): void
    {
        $orderNo = $snapshot['order_number'];
        $transaction = $snapshot['transaction_id'];
        $amount = $snapshot['amount_fen'];
        $remote = self::alipayRequest($cfg, 'alipay.trade.query', ['trade_no' => $transaction]);
        if (($remote['code'] ?? '') !== '10000') {
            throw new OriginalPaymentRefundGatewayException('支付宝签名查单未通过，code=' . self::signedCode($remote['code'] ?? null)
                . '，sub_code=' . self::signedCode($remote['sub_code'] ?? null) . '；请核对原支付应用及原交易');
        }
        foreach (['out_trade_no' => $orderNo, 'trade_no' => $transaction] as $field => $expected) {
            if (($remote[$field] ?? '') !== $expected) {
                throw new OriginalPaymentRefundGatewayException('支付宝签名查单字段 ' . $field . ' 与原支付订单不一致，禁止自动退款');
            }
        }
        if (isset($remote['app_id']) && (string) $remote['app_id'] !== $cfg['app_id']) {
            throw new OriginalPaymentRefundGatewayException('支付宝签名查单应用与原支付应用不一致，禁止自动退款');
        }
        if ($expectedSellerId !== null && array_key_exists('seller_id', $remote)
            && (string) $remote['seller_id'] !== $expectedSellerId) {
            throw new OriginalPaymentRefundGatewayException('支付宝签名查单收款方与金币原订单不一致，禁止自动退款');
        }
        if (($remote['trade_status'] ?? '') !== 'TRADE_SUCCESS') {
            throw new OriginalPaymentRefundGatewayException('支付宝签名查单交易状态 '
                . self::signedCode($remote['trade_status'] ?? null) . '，不是 TRADE_SUCCESS，禁止自动退款');
        }
        if (!isset($remote['buyer_pay_amount']) || $remote['buyer_pay_amount'] === '') {
            // buyer_pay_amount is an optional response field. Absence must not
            // be inferred from total_amount (e.g. discount/voucher).
            throw new OriginalPaymentRefundGatewayException('支付宝签名查单没有 buyer_pay_amount（买家实付金额），无法核实实际退款金额，请核对订单及支付宝接口权限');
        }
        if (self::moneyToFen($remote['total_amount'] ?? '', '支付宝签名查单 total_amount') !== $amount
            || self::moneyToFen($remote['buyer_pay_amount'], '支付宝签名查单 buyer_pay_amount') !== $amount) {
            throw new OriginalPaymentRefundGatewayException('支付宝签名查单 total_amount / buyer_pay_amount 与原单实付金额不一致，优惠订单需人工核对');
        }
        if ((isset($remote['trans_currency']) && $remote['trans_currency'] !== 'CNY')
            || (isset($remote['pay_currency']) && $remote['pay_currency'] !== 'CNY')) {
            throw new OriginalPaymentRefundGatewayException('支付宝签名查单币种不是 CNY，禁止自动退款');
        }
    }

    public static function submit(Database $db, array $snapshot, string $refundNo): array
    {
        $snapshot = self::validateSnapshot($snapshot, $refundNo);
        if ($snapshot['channel'] === '微信') {
            $data = [
                'transaction_id' => $snapshot['transaction_id'],
                'out_refund_no' => $refundNo,
                'reason' => '管理员确认原路退款',
                'amount' => [
                    'refund' => $snapshot['amount_fen'],
                    'total' => $snapshot['amount_fen'],
                    'currency' => 'CNY',
                ],
            ];
            $response = self::wechatRequest(self::wechatProfile($db, $snapshot), 'POST', '/v3/refund/domestic/refunds', $data);
            return self::wechatRefundResult($response, $snapshot, $refundNo);
        }

        $cfg = self::alipayProfile($snapshot);
        // Synchronous refund response alone does not establish whether a
        // particular request was successful (refund_fee can be cumulative).
        // Only the subsequent signed query for this exact request may finalize.
        $remote = self::alipayRequest($cfg, 'alipay.trade.refund', [
            'trade_no' => $snapshot['transaction_id'],
            'out_request_no' => $refundNo,
            'refund_amount' => self::fenToMoney($snapshot['amount_fen']),
            'refund_reason' => '管理员确认原路退款',
        ]);
        if (($remote['code'] ?? '') === '10000'
            && ($remote['out_trade_no'] ?? '') === $snapshot['order_number']
            && ($remote['trade_no'] ?? '') === $snapshot['transaction_id']) {
            return self::result('processing', '', '支付宝退款已受理，至少10秒后查询本次退款最终状态');
        }
        return self::result('unknown', '', '支付宝退款结果待核对，请查询，不要重新生成退款单');
    }

    public static function query(Database $db, array $snapshot, string $refundNo): array
    {
        $snapshot = self::validateSnapshot($snapshot, $refundNo);
        if ($snapshot['channel'] === '微信') {
            $response = self::wechatRequest(self::wechatProfile($db, $snapshot), 'GET',
                '/v3/refund/domestic/refunds/' . rawurlencode($refundNo));
            return self::wechatRefundResult($response, $snapshot, $refundNo);
        }

        $remote = self::alipayRequest(self::alipayProfile($snapshot), 'alipay.trade.fastpay.refund.query', [
            'trade_no' => $snapshot['transaction_id'],
            'out_request_no' => $refundNo,
        ]);
        return self::alipayRefundQueryResult($remote, $snapshot, $refundNo);
    }

    /** Only a verified response can be handed to this exact-request check. */
    private static function alipayRefundQueryResult(array $remote, array $snapshot, string $refundNo): array
    {
        if (($remote['code'] ?? '') !== '10000' || ($remote['refund_status'] ?? '') !== 'REFUND_SUCCESS') {
            $status = isset($remote['refund_status']) && $remote['refund_status'] !== ''
                ? self::signedCode($remote['refund_status']) : '缺失';
            return self::result('unknown', '', '支付宝签名退款查询尚未确认此笔成功（code='
                . self::signedCode($remote['code'] ?? null) . '，sub_code='
                . self::signedCode($remote['sub_code'] ?? null) . '，refund_status=' . $status
                . '），请稍后查询原退款单，不要重新发起退款');
        }
        if (($remote['out_trade_no'] ?? '') !== $snapshot['order_number']
            || ($remote['trade_no'] ?? '') !== $snapshot['transaction_id']
            || ($remote['out_request_no'] ?? '') !== $refundNo
            || self::moneyToFen($remote['total_amount'] ?? '') !== $snapshot['amount_fen']
            || self::moneyToFen($remote['refund_amount'] ?? '') !== $snapshot['amount_fen']) {
            throw new OriginalPaymentRefundGatewayException('支付宝退款查询身份或金额不符，请人工核对');
        }
        return self::result('success', $refundNo, '支付宝已确认本次退款成功');
    }

    private static function validateSnapshot(array $snapshot, string $refundNo): array
    {
        $snapshot['amount_fen'] = (int) ($snapshot['amount_fen'] ?? 0);
        if (!in_array($snapshot['channel'] ?? '', ['微信', '支付宝'], true)
            || !is_string($snapshot['merchant_id'] ?? null) || $snapshot['merchant_id'] === ''
            || !is_string($snapshot['app_id'] ?? null) || $snapshot['app_id'] === ''
            || !preg_match('/\A[A-Za-z0-9_\-|*]{1,64}\z/', (string) ($snapshot['order_number'] ?? ''))
            || !preg_match('/\A[0-9]{8,64}\z/', (string) ($snapshot['transaction_id'] ?? ''))
            || !preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $refundNo)
            || $snapshot['amount_fen'] <= 0) {
            throw new OriginalPaymentRefundGatewayException('退款身份快照或退款单号无效');
        }
        return $snapshot;
    }

    /** Preserve the public-key ID exactly; certificate hex is case-insensitive. */
    private static function normalizeWechatVerifySerial(string $value): ?string
    {
        if (preg_match('/\APUB_KEY_ID_[0-9]{1,53}\z/', $value)) return $value;
        if (preg_match('/\A[0-9A-Fa-f]{1,40}\z/', $value)) return strtoupper($value);
        return $value === '' ? '' : null;
    }

    /** A dedicated refund-only identifier does not change payment callbacks. */
    private static function wechatConfiguredVerifySerial(string $dir, array $profile, string $label): string
    {
        $serialFile = $dir . '/refund_verify_serial';
        // The required keys have already been read from this same directory.
        // A path denied by open_basedir must not masquerade as an absent file.
        // Normal absent file_exists()/is_link() checks do not raise warnings.
        $pathWarning = false;
        set_error_handler(static function () use (&$pathWarning): bool {
            $pathWarning = true;
            return true;
        });
        try {
            $present = file_exists($serialFile) || is_link($serialFile);
        } finally {
            restore_error_handler();
        }
        if ($pathWarning) {
            throw new OriginalPaymentRefundGatewayException($label . '：无法检查 refund_verify_serial；请核对 PHP-FPM 权限及 open_basedir，禁止回退到数据库 verify_serial');
        }
        // Treat any present non-regular file or broken link as invalid, not absent.
        if ($present) {
            if (@is_link($serialFile) || !@is_file($serialFile) || !@is_readable($serialFile)) {
                throw new OriginalPaymentRefundGatewayException($label . '：refund_verify_serial 存在但不可读或不是普通文件；禁止回退到数据库 verify_serial');
            }
            $data = @file_get_contents($serialFile, false, null, 0, 129);
            $serial = is_string($data) && strlen($data) <= 128 ? self::normalizeWechatVerifySerial(trim($data)) : null;
            if ($serial === null || $serial === '') {
                throw new OriginalPaymentRefundGatewayException($label . '：refund_verify_serial 内容为空或格式无效，必须为真实平台公钥ID或平台证书序列号，禁止回退到数据库 verify_serial');
            }
            return $serial;
        }
        $serial = self::normalizeWechatVerifySerial((string) ($profile['verify_serial'] ?? ''));
        if ($serial === null) {
            throw new OriginalPaymentRefundGatewayException($label . '：数据库 verify_serial 格式无效；请配置退款专用 refund_verify_serial 文件或核对支付平台公钥ID');
        }
        return $serial;
    }

    private static function wechatProfile(Database $db, array $snapshot): array
    {
        $id = $snapshot['merchant_id'];
        $label = self::wechatLabel($id);
        if (!isset(WechatAppPayConfig::MERCHANTS[$id])) {
            throw new OriginalPaymentRefundGatewayException('微信原收款商户不在已受支持的商户配置中，不能按当前商户代退款');
        }
        try {
            $profiles = WechatAppPayConfig::profiles($db);
        } catch (Throwable $e) {
            throw new OriginalPaymentRefundGatewayException($label . '：无法读取 kwx_wechat_app_merchants 商户配置，请检查数据库');
        }
        $profile = $profiles[$id] ?? [];
        if ((string) ($profile['merchant_id'] ?? '') !== $id
            || (string) ($profile['app_id'] ?? '') !== $snapshot['app_id']) {
            throw new OriginalPaymentRefundGatewayException($label . '：原商户未配置或商户 app_id 与原支付路由不一致');
        }
        [$folder, $knownSerial] = WechatAppPayConfig::MERCHANTS[$id];
        $merchantSerial = strtoupper((string) ($profile['merchant_serial'] ?? ''));
        if (!preg_match('/\A[0-9A-F]{1,40}\z/', $merchantSerial)
            || $merchantSerial !== strtoupper($knownSerial)) {
            throw new OriginalPaymentRefundGatewayException($label . '：merchant_serial 与配置的原商户证书序列号不匹配，请核对商户API证书');
        }
        $dir = rtrim(getenv('KWX_WXPAY_CERT_DIR') ?: '/www/secure/kwx-wechat-pay', '/') . '/' . $folder;
        $private = self::readPem($dir . '/apiclient_key.pem', true, $label . ' 的 apiclient_key.pem');
        $verifyFile = $dir . '/pub_key.pem';
        $pem = trim(self::readRawFile($verifyFile, $label . ' 的 pub_key.pem'));
        if (!preg_match('/\A-----BEGIN (CERTIFICATE|PUBLIC KEY|RSA PUBLIC KEY)-----\r?\n[A-Za-z0-9+\/\=\r\n]+-----END \1-----\z/', $pem, $pemType)) {
            throw new OriginalPaymentRefundGatewayException($label . '：pub_key.pem 必须只包含一个合法 PEM 平台公钥或平台证书，不能是私钥或其他内容');
        }
        $verifySerial = self::wechatConfiguredVerifySerial($dir, $profile, $label);
        if ($pemType[1] === 'CERTIFICATE') {
            $cert = @openssl_x509_parse($pem);
            $certSerial = strtoupper((string) ($cert['serialNumberHex'] ?? ''));
            if ($certSerial === '' || ($verifySerial !== '' && $verifySerial !== $certSerial)) {
                throw new OriginalPaymentRefundGatewayException($label . '：pub_key.pem 平台证书的序列号无法解析或与 verify_serial 不符，请核对退款专用 refund_verify_serial 文件（如有）或数据库配置');
            }
            if (isset($cert['validFrom_time_t'], $cert['validTo_time_t'])
                && (time() < (int) $cert['validFrom_time_t'] || time() > (int) $cert['validTo_time_t'])) {
                throw new OriginalPaymentRefundGatewayException($label . '：pub_key.pem 平台证书不在有效期内，请核对服务器时间及平台证书');
            }
            $verifySerial = $certSerial;
        }
        // A raw platform public key contains no key ID. Do not infer its ID from
        // the merchant certificate or an unverified response. Legacy extracted
        // platform-certificate keys may use their explicitly configured serial.
        if (!preg_match('/\A(?:PUB_KEY_ID_[0-9]{1,53}|[0-9A-F]{1,40})\z/', $verifySerial)
            || $verifySerial === $merchantSerial) {
            throw new OriginalPaymentRefundGatewayException($label . '：verify_serial 缺失或无效；请在该商户目录的 refund_verify_serial 文件中填写 pub_key.pem 对应的真实微信支付平台公钥 ID（PUB_KEY_ID_…）或平台证书序列号（未配置专用文件时才使用数据库 verify_serial），不能填写商户 merchant_serial');
        }
        $public = @openssl_pkey_get_public($pem);
        if ($public === false) {
            throw new OriginalPaymentRefundGatewayException($label . '：pub_key.pem 不是有效的微信平台公钥或平台证书');
        }
        self::assertDistinctPlatformKey($private, $public, $label . ' 的 pub_key.pem');
        $certFile = $dir . '/apiclient_cert.pem';
        // Optional local merchant-certificate cross-check; mandatory key and
        // pinned platform proof above are still required if the optional file
        // is absent. Do not silently ignore a present but unreadable certificate.
        if (@is_file($certFile)) {
            $merchantCert = self::readRawFile($certFile, $label . ' 的 apiclient_cert.pem');
            $cert = @openssl_x509_parse($merchantCert);
            if (!$cert || strtoupper((string) ($cert['serialNumberHex'] ?? '')) !== $merchantSerial
                || !@openssl_x509_check_private_key($merchantCert, $private)) {
                throw new OriginalPaymentRefundGatewayException($label . '：apiclient_cert.pem 与证书序列号或 apiclient_key.pem 私钥不匹配');
            }
        }
        return [
            'merchant_id' => $id,
            'merchant_serial' => $merchantSerial,
            'verify_serial' => $verifySerial,
            'private' => $private,
            'public' => $public,
        ];
    }

    private static function wechatRequest(array $cfg, string $method, string $path, ?array $data = null): array
    {
        $raw = $data === null ? '' : json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $stamp = (string) time();
        $nonce = bin2hex(random_bytes(16));
        $signature = self::sign($method . "\n" . $path . "\n" . $stamp . "\n" . $nonce . "\n" . $raw . "\n", $cfg['private']);
        $authorization = sprintf(
            'WECHATPAY2-SHA256-RSA2048 mchid="%s",nonce_str="%s",timestamp="%s",serial_no="%s",signature="%s"',
            $cfg['merchant_id'], $nonce, $stamp, $cfg['merchant_serial'], $signature
        );
        $response = self::http($method, self::WX_URL . $path, [
            'Accept: application/json',
            'Content-Type: application/json',
            'Wechatpay-Serial: ' . $cfg['verify_serial'],
            'Authorization: ' . $authorization,
            'User-Agent: KWX-OriginalRefund/1.0',
        ], $raw);

        return self::verifyWechatResponse($cfg, $response);
    }

    private static function verifyWechatResponse(array $cfg, array $response): array
    {
        $label = self::wechatLabel($cfg['merchant_id']) . '（HTTP ' . (int) $response['http'] . '）';
        $headers = $response['headers'];
        $respTime = $headers['wechatpay-timestamp'] ?? '';
        $respNonce = $headers['wechatpay-nonce'] ?? '';
        $respSerial = $headers['wechatpay-serial'] ?? '';
        $respSignature = $headers['wechatpay-signature'] ?? '';
        $missing = [];
        foreach ([
            'Wechatpay-Timestamp' => $respTime,
            'Wechatpay-Nonce' => $respNonce,
            'Wechatpay-Serial' => $respSerial,
            'Wechatpay-Signature' => $respSignature,
        ] as $header => $value) {
            if ($value === '') $missing[] = $header;
        }
        if ($missing) {
            throw new OriginalPaymentRefundGatewayException($label . '：微信响应缺少验签头 ' . implode('、', $missing) . '；未通过验签，请核对商户证书、网络及原交易');
        }
        if (!preg_match('/\A[0-9]{10,12}\z/', $respTime) || abs(time() - (int) $respTime) > 300) {
            throw new OriginalPaymentRefundGatewayException($label . '：微信响应验签时间戳异常或服务器时间差超过5分钟，请检查NTP系统时间');
        }
        if (self::normalizeWechatVerifySerial($respSerial) !== $cfg['verify_serial']) {
            // Do not echo an untrusted response key/serial or infer the correct ID.
            throw new OriginalPaymentRefundGatewayException($label . '：微信返回的 Wechatpay-Serial 与配置 verify_serial 不一致，请核对 refund_verify_serial 文件（如有）或数据库 verify_serial 对应的实际平台公钥ID或平台证书，不得直接沿用响应值');
        }
        if (!self::verify($respTime . "\n" . $respNonce . "\n" . $response['raw'] . "\n", $respSignature, $cfg['public'])) {
            throw new OriginalPaymentRefundGatewayException($label . '：微信响应签名验证失败，请核对 pub_key.pem 是否为该 verify_serial 对应的微信支付平台公钥');
        }
        $decoded = json_decode($response['raw'], true);
        if (!is_array($decoded)) {
            throw new OriginalPaymentRefundGatewayException($label . '：微信签名响应报文格式不可识别');
        }
        return ['http' => $response['http'], 'data' => $decoded];
    }

    private static function wechatRefundResult(array $response, array $snapshot, string $refundNo): array
    {
        if ($response['http'] < 200 || $response['http'] >= 300) {
            return self::result('unknown', '', '微信退款尚未确认，请核对原退款单，不要重新生成退款单');
        }
        $data = $response['data'];
        if (($data['out_refund_no'] ?? '') !== $refundNo
            || ($data['out_trade_no'] ?? '') !== $snapshot['order_number']
            || ($data['transaction_id'] ?? '') !== $snapshot['transaction_id']
            || ($data['amount']['refund'] ?? null) !== $snapshot['amount_fen']
            || ($data['amount']['total'] ?? null) !== $snapshot['amount_fen']
            || ($data['amount']['payer_total'] ?? null) !== $snapshot['amount_fen']
            || ($data['amount']['payer_refund'] ?? null) !== $snapshot['amount_fen']
            || ($data['amount']['currency'] ?? '') !== 'CNY'
            || empty($data['refund_id']) || !is_string($data['refund_id'])) {
            throw new OriginalPaymentRefundGatewayException('微信退款结果身份或金额不符，请人工核对');
        }
        $map = ['SUCCESS' => ['success', '微信已确认退款成功'],
                'PROCESSING' => ['processing', '微信退款处理中，请稍后查询'],
                'ABNORMAL' => ['abnormal', '微信退款异常，请到原商户平台核对'],
                'CLOSED' => ['abnormal', '微信退款单已关闭，请到原商户平台核对'],
                'REFUNDCLOSE' => ['abnormal', '微信退款单已关闭，请到原商户平台核对']];
        $pair = $map[$data['status'] ?? ''] ?? ['unknown', '微信退款状态待核对'];
        return self::result($pair[0], $data['refund_id'], $pair[1]);
    }

    private static function alipayProfile(?array $snapshot = null): array
    {
        // Secrets are never embedded or read from user input. Configure a
        // protected directory or absolute file paths in PHP-FPM environment.
        $id = getenv('KWX_ALIPAY_APP_ID') ?: '';
        if ($id === '') {
            $id = trim(self::readRawFile('/www/secure/kwx-alipay/app_id', '支付宝安全配置 app_id（未设置 KWX_ALIPAY_APP_ID）'));
        }
        if (!preg_match('/\A[0-9]{16,32}\z/', $id)) {
            throw new OriginalPaymentRefundGatewayException('支付宝安全配置 app_id / KWX_ALIPAY_APP_ID 格式无效，请填写原支付应用ID');
        }
        if ($snapshot !== null && ($snapshot['app_id'] !== $id || $snapshot['merchant_id'] !== $id)) {
            throw new OriginalPaymentRefundGatewayException('支付宝原应用与当前退款配置不一致');
        }
        $private = self::readPem(getenv('KWX_ALIPAY_PRIVATE_KEY_FILE') ?: '/www/secure/kwx-alipay/private_key.pem', true, '支付宝安全配置 private_key.pem / KWX_ALIPAY_PRIVATE_KEY_FILE');
        $public = self::readPem(getenv('KWX_ALIPAY_PUBLIC_KEY_FILE') ?: '/www/secure/kwx-alipay/public_key.pem', false, '支付宝安全配置 public_key.pem / KWX_ALIPAY_PUBLIC_KEY_FILE');
        self::assertDistinctPlatformKey($private, $public, '支付宝安全配置 public_key.pem');
        return [
            'app_id' => $id,
            'private' => $private,
            'public' => $public,
        ];
    }

    private static function alipayRequest(array $cfg, string $method, array $biz): array
    {
        $fields = [
            'app_id' => $cfg['app_id'],
            'method' => $method,
            'format' => 'JSON',
            'charset' => 'utf-8',
            'sign_type' => 'RSA2',
            'timestamp' => (new DateTimeImmutable('now', new DateTimeZone('Asia/Shanghai')))->format('Y-m-d H:i:s'),
            'version' => '1.0',
            'biz_content' => json_encode($biz, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        ];
        ksort($fields, SORT_STRING);
        $parts = [];
        foreach ($fields as $key => $value) {
            $parts[] = $key . '=' . $value;
        }
        $fields['sign'] = self::sign(implode('&', $parts), $cfg['private']);
        $response = self::http('POST', self::ALI_URL, [
            'Content-Type: application/x-www-form-urlencoded; charset=UTF-8',
            'Accept: application/json',
            'User-Agent: KWX-OriginalRefund/1.0',
        ], http_build_query($fields, '', '&', PHP_QUERY_RFC3986));
        return self::verifyAlipayResponse($cfg, $method, $response);
    }

    private static function verifyAlipayResponse(array $cfg, string $method, array $response): array
    {
        if ($response['http'] !== 200) {
            throw new OriginalPaymentRefundGatewayException('支付宝请求返回 HTTP ' . (int) $response['http'] . '，无法确定结果');
        }
        $raw = $response['raw'];
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !is_string($decoded['sign'] ?? null)) {
            throw new OriginalPaymentRefundGatewayException('支付宝响应缺少有效签名，不能确认结果；请核对原 APPID、应用私钥、接口权限及支付网关');
        }
        $node = str_replace('.', '_', $method) . '_response';
        $members = self::jsonObjectMembers($raw);
        if (!isset($members[$node]) && isset($members['error_response'])) {
            $node = 'error_response';
        }
        if (!isset($members[$node]) || !is_array($decoded[$node] ?? null)
            || !self::verify($members[$node], $decoded['sign'], $cfg['public'])) {
            throw new OriginalPaymentRefundGatewayException('支付宝响应签名验证失败，请核对 public_key.pem 是实际支付宝平台公钥，而非商户应用公钥');
        }
        return $decoded[$node];
    }

    // Preserve the exact signed nested JSON byte range; never decode and
    // re-encode the response for RSA verification. Reject duplicate root keys.
    private static function jsonObjectMembers(string $raw): array
    {
        $i = 0;
        $length = strlen($raw);
        $members = [];
        $white = static function () use (&$i, $raw, $length): void {
            while ($i < $length && strpos(" \t\r\n", $raw[$i]) !== false) {
                ++$i;
            }
        };
        $white();
        if (($raw[$i++] ?? '') !== '{') {
            throw new OriginalPaymentRefundGatewayException('支付宝返回JSON格式无效');
        }
        $white();
        while ($i < $length && $raw[$i] !== '}') {
            $start = $i;
            if (($raw[$i++] ?? '') !== '"') {
                throw new OriginalPaymentRefundGatewayException('支付宝返回JSON字段格式无效');
            }
            while ($i < $length) {
                if ($raw[$i] === '\\') {
                    $i += 2;
                } elseif ($raw[$i++] === '"') {
                    break;
                }
            }
            $key = json_decode(substr($raw, $start, $i - $start), true);
            $white();
            if (!is_string($key) || array_key_exists($key, $members) || ($raw[$i++] ?? '') !== ':') {
                throw new OriginalPaymentRefundGatewayException('支付宝返回JSON字段重复或格式无效');
            }
            $white();
            $start = $i;
            $depth = 0;
            $inString = false;
            while ($i < $length) {
                $c = $raw[$i];
                if ($inString) {
                    if ($c === '\\') {
                        $i += 2;
                        continue;
                    }
                    if ($c === '"') {
                        $inString = false;
                    }
                } elseif ($c === '"') {
                    $inString = true;
                } elseif ($c === '{' || $c === '[') {
                    ++$depth;
                } elseif ($c === '}' || $c === ']') {
                    if ($depth === 0) {
                        break;
                    }
                    --$depth;
                } elseif ($c === ',' && $depth === 0) {
                    break;
                }
                ++$i;
            }
            $members[$key] = rtrim(substr($raw, $start, $i - $start), " \t\r\n");
            if (($raw[$i] ?? '') === '}') {
                break;
            }
            if (($raw[$i++] ?? '') !== ',') {
                throw new OriginalPaymentRefundGatewayException('支付宝返回JSON边界无效');
            }
            $white();
        }
        if (($raw[$i++] ?? '') !== '}') {
            throw new OriginalPaymentRefundGatewayException('支付宝返回JSON边界无效');
        }
        $white();
        if ($i !== $length) {
            throw new OriginalPaymentRefundGatewayException('支付宝返回JSON包含额外内容');
        }
        return $members;
    }

    private static function http(string $method, string $url, array $headers, string $body): array
    {
        if (!function_exists('curl_init')) {
            throw new OriginalPaymentRefundGatewayException('服务器缺少PHP cURL扩展');
        }
        $responseHeaders = [];
        $duplicateHeaders = [];
        $ch = curl_init($url);
        if ($ch === false) {
            throw new OriginalPaymentRefundGatewayException('支付渠道网络初始化失败');
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$responseHeaders, &$duplicateHeaders): int {
                if (preg_match('/\AHTTP\/\S+\s+[0-9]{3}/i', $line)) {
                    $responseHeaders = [];
                    $duplicateHeaders = [];
                } elseif (strpos($line, ':') !== false) {
                    [$name, $value] = explode(':', $line, 2);
                    $name = strtolower(trim($name));
                    if (array_key_exists($name, $responseHeaders)) {
                        $duplicateHeaders[$name] = true;
                    }
                    $responseHeaders[$name] = trim($value);
                }
                return strlen($line);
            },
        ]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errno = (int) curl_errno($ch);
        curl_close($ch);
        if (!is_string($raw)) {
            $networkHints = [6 => '域名解析失败', 7 => '网络连接失败', 28 => '连接或请求超时', 35 => 'TLS连接失败', 60 => 'HTTPS证书校验失败'];
            throw new OriginalPaymentRefundGatewayException('支付渠道网络请求失败（cURL ' . $errno . '：'
                . ($networkHints[$errno] ?? '网络或TLS异常') . '）；请检查网络和服务器证书，不能确定退款结果');
        }
        if (strlen($raw) > 1048576 || array_intersect_key($duplicateHeaders, array_fill_keys([
            'wechatpay-timestamp', 'wechatpay-nonce', 'wechatpay-serial', 'wechatpay-signature',
        ], true))) {
            throw new OriginalPaymentRefundGatewayException('支付渠道响应报文或验签头异常，不能确定退款结果');
        }
        return ['http' => $status, 'raw' => $raw, 'headers' => $responseHeaders];
    }

    private static function sign(string $data, $key): string
    {
        if (!@openssl_sign($data, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new OriginalPaymentRefundGatewayException('生成支付请求签名失败');
        }
        return base64_encode($signature);
    }

    private static function verify(string $data, string $signature, $key): bool
    {
        $decoded = base64_decode($signature, true);
        return $decoded !== false && $decoded !== '' && @openssl_verify($data, $decoded, $key, OPENSSL_ALGO_SHA256) === 1;
    }

    private static function readRawFile(string $path, string $label): string
    {
        if ($path === '' || $path[0] !== '/' || !@is_file($path) || !@is_readable($path)) {
            throw new OriginalPaymentRefundGatewayException($label . ' 不存在或不可读；请核对安全配置目录、PHP-FPM文件权限及 open_basedir 白名单');
        }
        $result = @file_get_contents($path);
        if ($result === false || $result === '') {
            throw new OriginalPaymentRefundGatewayException($label . ' 为空或读取失败，请核对服务器配置');
        }
        return $result;
    }

    private static function readPem(string $path, bool $private, string $label)
    {
        $pem = self::readRawFile($path, $label);
        $key = $private ? @openssl_pkey_get_private($pem) : @openssl_pkey_get_public($pem);
        if ($key === false) {
            throw new OriginalPaymentRefundGatewayException($label . ' 的 PEM 密钥格式无效，请核对实际支付密钥');
        }
        $details = @openssl_pkey_get_details($key);
        if (!is_array($details) || ($details['type'] ?? null) !== OPENSSL_KEYTYPE_RSA) {
            throw new OriginalPaymentRefundGatewayException($label . ' 不是有效 RSA 密钥');
        }
        return $key;
    }

    private static function moneyToFen($value, string $label = '支付金额'): int
    {
        if ((!is_string($value) && !is_int($value) && !is_float($value))
            || !preg_match('/\A([0-9]{1,9})(?:\.([0-9]{1,2})0*)?\z/', (string) $value, $m)) {
            throw new OriginalPaymentRefundGatewayException($label . '格式无效或缺失');
        }
        return (int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0', STR_PAD_RIGHT);
    }

    private static function fenToMoney(int $fen): string
    {
        return sprintf('%d.%02d', intdiv($fen, 100), $fen % 100);
    }

    private static function result(string $status, string $id, string $detail): array
    {
        return ['status' => $status, 'gateway_refund_id' => $id, 'detail' => $detail];
    }
}
