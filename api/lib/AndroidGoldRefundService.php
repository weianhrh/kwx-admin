<?php
declare(strict_types=1);

/**
 * Android gold refunds are persisted and reconciled independently of wallet refunds.
 * The HTTP endpoint/CLI must own the shared exact-order advisory lock before using
 * any mutating method. No method here submits a gateway refund. The gateway adapter
 * supplies signature-verified results; the durable provider result is committed
 * before any gold accounting, so a cleanup failure cannot cause another refund.
 */
final class AndroidGoldRefundService
{
    private const TABLE = 'kwx_android_gold_refunds';
    private const CONFIRM = 'kwx_android_gold_refund_confirmations';
    private const MAX_AMOUNT_FEN = 4294967295;
    private const MAX_UID = 2147483647;

    private static function rows(Database $db, string $sql, array $params = []): array
    {
        $rows = $db->query($sql, $params);
        if (!is_array($rows)) throw new RuntimeException('金币退款数据库读取失败');
        return $rows;
    }

    private static function write(Database $db, string $sql, array $params, bool $exactlyOne = true): void
    {
        $changed = $db->query($sql, $params, true);
        if ($changed === false || ($exactlyOne && $changed !== 1)) {
            throw new RuntimeException('金币退款数据库写入未确认');
        }
    }

    /** Verify that the migration and all affected business rows support transactions. */
    public static function schemaReady(Database $db): bool
    {
        if (PHP_INT_SIZE < 8) return false;
        try {
            $required = [
                self::TABLE => ['order_number','android_order_id','uid','payment_channel','merchant_id','app_id',
                    'transaction_id','amount_fen','total_gold','refund_no','status','gateway_refund_id','gateway_detail',
                    'admin_uid','latest_admin_uid','gold_cleanup_status','gold_before','gold_after','gold_deducted',
                    'gold_balance_change_id','gold_cleanup_at','gold_cleanup_detail','created_at','updated_at','succeeded_at'],
                self::CONFIRM => ['token_hash','session_hash','admin_uid','order_number','android_order_id','uid','snapshot','expires_at','used_at'],
                'android_gold_orders' => ['id','uid','order_number','product_id','product_name','gold_amount','bonus_gold','total_gold',
                    'amount_fen','payment_channel','merchant_id','app_id','transaction_id','status','paid_at','credited_at','next_query_at'],
                'users' => ['uid','gold_balance','last_login'],
                'gold_balance_changes' => ['id','uid','change_type','change_amount','balance_before','balance_after','biz_type','biz_id','biz_no','remark','operator_id'],
                // A legacy refund for the same transaction must block Android refunds.
                'kwx_original_payment_refunds' => ['order_number','transaction_id','channel'],
            ];
            $names = array_keys($required);
            $marks = implode(',', array_fill(0,count($names),'?'));
            $tables = self::rows($db, "SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ($marks)",$names);
            $engines = array_column($tables,'ENGINE','TABLE_NAME');
            foreach ($names as $name) {
                if (strcasecmp((string)($engines[$name] ?? ''),'InnoDB') !== 0) return false;
            }
            $columns = [];
            foreach (self::rows($db, "SELECT TABLE_NAME,COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ($marks)",$names) as $row) {
                $columns[$row['TABLE_NAME']][] = $row['COLUMN_NAME'];
            }
            foreach ($required as $table=>$fields) {
                if (array_diff($fields,$columns[$table] ?? [])) return false;
            }
            // CREATE TABLE IF NOT EXISTS is safe to rerun but cannot repair a
            // malformed preexisting table: verify the independent unique guards.
            $indexes = self::rows($db, "SELECT TABLE_NAME,INDEX_NAME,SEQ_IN_INDEX,COLUMN_NAME,NON_UNIQUE,SUB_PART FROM information_schema.STATISTICS
                WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN (?,?,?) ORDER BY TABLE_NAME,INDEX_NAME,SEQ_IN_INDEX",
                [self::TABLE,self::CONFIRM,'android_gold_orders']);
            $unique = [];
            foreach ($indexes as $idx) {
                if ((int)$idx['NON_UNIQUE'] !== 0) continue;
                $unique[$idx['TABLE_NAME']][$idx['INDEX_NAME']][] = $idx['SUB_PART'] === null ? (string)$idx['COLUMN_NAME'] : '__prefix__';
            }
            foreach ([
                self::TABLE => [['order_number'],['android_order_id'],['refund_no'],['payment_channel','transaction_id']],
                self::CONFIRM => [['token_hash']],
                'android_gold_orders' => [['id'],['order_number'],['payment_channel','transaction_id']],
            ] as $table=>$needed) {
                foreach ($needed as $key) {
                    if (!in_array($key,array_values($unique[$table] ?? []),true)) return false;
                }
            }
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    private static function positiveInt($value, string $label, int $max = PHP_INT_MAX, bool $zeroAllowed = false): int
    {
        if (PHP_INT_SIZE < 8 || (!is_int($value) && !is_string($value))) {
            throw new DomainException($label.'无效，请人工核查');
        }
        $raw = (string)$value;
        if (!preg_match('/\A[0-9]+\z/',$raw)) throw new DomainException($label.'无效，请人工核查');
        $digits = ltrim($raw,'0');
        if ($digits === '') $digits = '0';
        $limit = (string)$max;
        if (strlen($digits)>strlen($limit) || (strlen($digits)===strlen($limit) && strcmp($digits,$limit)>0)
            || (!$zeroAllowed && $digits==='0')) throw new DomainException($label.'超出有效范围，请人工核查');
        return (int)$digits;
    }

    private static function balanceInt($value): int
    {
        if (!is_int($value) && !is_string($value)) throw new DomainException('用户金币余额未初始化或异常，请人工核查');
        $raw = (string)$value;
        if (!preg_match('/\A-?[0-9]+\z/',$raw)) throw new DomainException('用户金币余额异常，请人工核查');
        $negative = $raw[0] === '-';
        $digits = ltrim($negative ? substr($raw,1) : $raw,'0');
        if ($digits==='') return 0;
        $limit = $negative ? substr((string)PHP_INT_MIN,1) : (string)PHP_INT_MAX;
        if (strlen($digits)>strlen($limit) || (strlen($digits)===strlen($limit) && strcmp($digits,$limit)>0)) {
            throw new DomainException('用户金币余额超出范围，请人工核查');
        }
        return (int)(($negative?'-':'').$digits);
    }

    private static function boundedString($value, string $pattern, string $label): string
    {
        if (!is_string($value) || !preg_match($pattern,$value)) throw new DomainException($label.'无效，请人工核查');
        return $value;
    }

    /** Identity and complete original credited order data, including base+bonus. */
    public static function businessSnapshot(array $order): array
    {
        $id = self::positiveInt($order['id'] ?? null,'订单主键');
        $uid = self::positiveInt($order['uid'] ?? null,'用户UID',self::MAX_UID);
        $orderNo = self::boundedString($order['order_number'] ?? null,'/\A[A-Za-z0-9_-]{1,32}\z/','金币原订单号');
        $channel = $order['payment_channel'] ?? '';
        if (!in_array($channel,['wechat','alipay'],true)) throw new DomainException('仅支持微信及支付宝安卓金币订单');
        $merchantId = self::boundedString($order['merchant_id'] ?? null,
            $channel==='wechat' ? '/\A[0-9]{10}\z/' : '/\A2088[0-9]{12}\z/','原收款商户');
        $appId = self::boundedString($order['app_id'] ?? null,
            $channel==='wechat' ? '/\Awx[A-Za-z0-9]{16}\z/' : '/\A[0-9]{16,32}\z/','原支付应用');
        $transaction = self::boundedString($order['transaction_id'] ?? null,
            $channel==='wechat' ? '/\A[0-9]{8,32}\z/' : '/\A[0-9]{8,64}\z/','原支付交易流水号');
        $amount = self::positiveInt($order['amount_fen'] ?? null,'原订单实付金额',self::MAX_AMOUNT_FEN);
        $base = self::positiveInt($order['gold_amount'] ?? null,'基础金币',PHP_INT_MAX,true);
        $bonus = self::positiveInt($order['bonus_gold'] ?? null,'赠送金币',PHP_INT_MAX,true);
        $total = self::positiveInt($order['total_gold'] ?? null,'实发金币');
        if ($base>PHP_INT_MAX-$bonus || $base+$bonus!==$total) throw new DomainException('基础及赠送金币合计与订单实际发放数量不一致');
        $creditedAt = $order['credited_at'] ?? null;
        if (!is_string($creditedAt) || !preg_match('/\A[1-9][0-9]{3}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\z/',$creditedAt)) {
            throw new DomainException('金币尚未确认到账，禁止原路退款；请先核对原订单');
        }
        $status = $order['status'] ?? '';
        if ($status !== 'paid' && $status !== 'refunded') throw new DomainException('仅支持已支付成功的安卓金币订单');
        $productId = self::positiveInt($order['product_id'] ?? null,'金币商品ID');
        if (!is_string($order['product_name'] ?? null)) throw new DomainException('金币商品信息不完整');
        return [
            'id'=>(string)$id,'uid'=>(string)$uid,'order_number'=>$orderNo,'payment_channel'=>$channel,
            'merchant_id'=>$merchantId,'app_id'=>$appId,'transaction_id'=>$transaction,'amount_fen'=>(string)$amount,
            'total_gold'=>(string)$total,'gold_amount'=>(string)$base,'bonus_gold'=>(string)$bonus,
            'credited_at'=>$creditedAt,'status'=>$status,'product_id'=>(string)$productId,'product_name'=>$order['product_name'],
        ];
    }

    public static function eligibility(array $order): array
    {
        if (($order['status'] ?? '') !== 'paid') return ['unpaid','仅支持支付成功且已到账的安卓金币订单'];
        try {
            self::businessSnapshot($order);
        } catch (DomainException $e) {
            return ['invalid_original',$e->getMessage()];
        }
        return ['',''];
    }

    public static function lockName(string $orderNumber): string
    {
        // Same exact lock namespace as the legacy wallet refund endpoint.
        return 'kwx_refund_' . substr(hash('sha256',$orderNumber),0,50);
    }

    public static function loadOrder(Database $db,string $orderNumber,bool $forUpdate=false): array
    {
        $rows = self::rows($db,'SELECT id,uid,order_number,product_id,product_name,gold_amount,bonus_gold,total_gold,
            amount_fen,payment_channel,merchant_id,app_id,transaction_id,status,paid_at,credited_at
            FROM android_gold_orders WHERE order_number=? LIMIT 2'.($forUpdate?' FOR UPDATE':''),[$orderNumber]);
        if (count($rows)!==1 || (string)$rows[0]['order_number']!==$orderNumber) throw new DomainException('安卓金币原订单不存在或编号不唯一');
        return $rows[0];
    }

    public static function find(Database $db,string $orderNumber,bool $forUpdate=false): ?array
    {
        $rows = self::rows($db,'SELECT * FROM '.self::TABLE.' WHERE order_number=? LIMIT 2'.($forUpdate?' FOR UPDATE':''),[$orderNumber]);
        if (!$rows) return null;
        if (count($rows)!==1 || (string)$rows[0]['order_number']!==$orderNumber) throw new RuntimeException('金币退款记录身份异常');
        return $rows[0];
    }

    /** Conservative across both order sources, regardless of prior refund outcome. */
    public static function assertNoLegacyRefund(Database $db,array $order): void
    {
        $s = self::businessSnapshot($order);
        $label = $s['payment_channel']==='wechat' ? '微信' : '支付宝';
        $rows = self::rows($db,"SELECT order_number FROM kwx_original_payment_refunds
            WHERE (order_number=? OR (channel IN (?,?) AND BINARY transaction_id=BINARY ?)) LIMIT 1",
            [$s['order_number'],$label,$s['payment_channel'],$s['transaction_id']]);
        if ($rows) throw new DomainException('原交易已有历史退款记录，禁止重复退款，请先核对原退款单');
    }

    /** Block legacy wallet refund calls for a canonical Android order/mirror. */
    public static function guardLegacyMirror(Database $db,array $legacyOrder): void
    {
        $known = self::rows($db,"SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='android_gold_orders'");
        if (!$known) return; // genuinely absent, no canonical Android orders on this installation
        $orderNo = (string)($legacyOrder['order_number'] ?? '');
        $uid = (string)($legacyOrder['uid'] ?? '');
        $channel = (string)($legacyOrder['payment_channel'] ?? $legacyOrder['channel'] ?? '');
        $raw = ($channel==='微信' || strtolower($channel)==='wechat') ? 'wechat' :
            (($channel==='支付宝' || strtolower($channel)==='alipay') ? 'alipay' : '');
        $parts = ['(uid=? AND BINARY order_number=BINARY ?)'];
        $params = [$uid,$orderNo];
        foreach (['transaction_id','third_trade_no'] as $field) {
            $tx = (string)($legacyOrder[$field] ?? '');
            if ($raw!=='' && $tx!=='') {
                $parts[] = '(payment_channel=? AND BINARY transaction_id=BINARY ?)';
                $params[] = $raw; $params[] = $tx;
            }
        }
        $rows = self::rows($db,'SELECT id FROM android_gold_orders WHERE '.implode(' OR ',$parts).' LIMIT 1',$params);
        if ($rows) throw new DomainException('该交易属于安卓金币订单，请通过金币退款入口办理，禁止使用钱包退款');
    }

    /** Balance projection. Do not change it during preview/submit. */
    public static function preview(Database $db,array $order,bool $forUpdate=false): array
    {
        [$reason,$message] = self::eligibility($order);
        if ($reason!=='') throw new DomainException($message);
        $s = self::businessSnapshot($order);
        $rows = self::rows($db,'SELECT uid,gold_balance FROM users WHERE uid=? LIMIT 2'.($forUpdate?' FOR UPDATE':''),[$s['uid']]);
        if (count($rows)!==1) throw new DomainException('用户不存在或身份不唯一，请人工核查');
        $before = self::balanceInt($rows[0]['gold_balance'] ?? null);
        return self::calculation($before,(int)$s['total_gold']);
    }

    private static function calculation(int $before,int $total): array
    {
        $debit = $before >= $total ? $total : 0;
        return [
            'gold_before'=>(string)$before,
            'gold_after'=>(string)($before-$debit),
            'gold_deducted'=>(string)$debit,
            'gold_cleanup_status'=>$debit>0 ? 'deducted' : 'skipped_insufficient',
        ];
    }

    /** Validated snapshot for existing gateway adapter, not raw Alipay seller PID. */
    public static function snapshot(array $record): array
    {
        $raw = $record['payment_channel'] ?? '';
        if (!in_array($raw,['wechat','alipay'],true)) throw new RuntimeException('金币退款渠道异常');
        return [
            'channel'=>$raw==='wechat' ? '微信' : '支付宝',
            'merchant_id'=>(string)($raw==='wechat' ? $record['merchant_id'] : $record['app_id']),
            'app_id'=>(string)$record['app_id'],
            'order_number'=>(string)$record['order_number'],
            'transaction_id'=>(string)$record['transaction_id'],
            'amount_fen'=>self::positiveInt($record['amount_fen'] ?? null,'原订单金额',self::MAX_AMOUNT_FEN),
        ];
    }

    /** Caller must be in transaction, with the confirmation token and order rows locked. */
    public static function createRecord(Database $db,array $order,array $gatewaySnapshot,int $adminUid,string $refundNo): array
    {
        [$reason,$message] = self::eligibility($order);
        if ($reason!=='') throw new DomainException($message);
        $s = self::businessSnapshot($order);
        self::positiveInt($adminUid,'操作人UID',self::MAX_UID);
        self::boundedString($refundNo,'/\A[A-Za-z0-9_-]{1,64}\z/','退款单号');
        self::assertNoLegacyRefund($db,$order);
        // Whitelist and compare exact historical gateway route before persisting.
        $expected = self::snapshot($s);
        foreach ($expected as $key=>$value) {
            if (!isset($gatewaySnapshot[$key]) || (string)$gatewaySnapshot[$key] !== (string)$value) {
                throw new DomainException('原订单与网关核验结果不一致，请重新确认');
            }
        }
        self::write($db,'INSERT INTO '.self::TABLE.' (order_number,android_order_id,uid,payment_channel,merchant_id,app_id,
            transaction_id,amount_fen,total_gold,refund_no,status,admin_uid,latest_admin_uid,gold_cleanup_status)
            VALUES (?,?,?,?,?,?,?,?,?,?,\'unknown\',?,?,\'pending\')',
            [$s['order_number'],$s['id'],$s['uid'],$s['payment_channel'],$s['merchant_id'],$s['app_id'],
                $s['transaction_id'],$s['amount_fen'],$s['total_gold'],$refundNo,$adminUid,$adminUid]);
        $record = self::find($db,$s['order_number'],true);
        if (!$record || (string)$record['refund_no']!==$refundNo) throw new RuntimeException('金币退款持久化未确认');
        return $record;
    }

    /** Verifies the record has not been switched by an unrelated call. */
    private static function sameRecord(array $a,array $b): void
    {
        foreach (['order_number','android_order_id','uid','payment_channel','merchant_id','app_id','transaction_id',
            'amount_fen','total_gold','refund_no','admin_uid'] as $key) {
            if (!isset($a[$key],$b[$key]) || (string)$a[$key] !== (string)$b[$key]) throw new RuntimeException('金币退款记录身份不一致');
        }
    }

    /** Recheck exactly the fields which bind the credited order to a refund. */
    private static function matchingOrder(array $record,array $order): bool
    {
        try { $s = self::businessSnapshot($order); } catch (DomainException $e) { return false; }
        if ((string)$record['android_order_id']!==$s['id']) return false;
        foreach (['uid','order_number','payment_channel','merchant_id','app_id','transaction_id','amount_fen','total_gold'] as $key) {
            if ((string)$record[$key]!==$s[$key]) return false;
        }
        return true;
    }

    private static function setOrderRefunded(Database $db,array $record,array $order): void
    {
        if (!self::matchingOrder($record,$order)) throw new DomainException('退款成功，但原金币订单身份或到账状态异常，需人工核查');
        if ($order['status']==='refunded') return;
        self::write($db,"UPDATE android_gold_orders SET status='refunded',next_query_at=NULL
            WHERE id=? AND order_number=? AND status='paid'",
            [$record['android_order_id'],$record['order_number']]);
    }

    public static function canQuery(array $record): bool
    {
        return ($record['status'] ?? '')!=='success' || ($record['gold_cleanup_status'] ?? '')==='pending';
    }

    public static function markNotSubmitted(Database $db,array $record): array
    {
        self::write($db,"UPDATE ".self::TABLE." SET gateway_detail='not_submitted_disabled_or_revoked'
            WHERE order_number=? AND refund_no=? AND status='unknown'",
            [$record['order_number'],$record['refund_no']],false);
        $latest=self::find($db,(string)$record['order_number']);
        if (!$latest) throw new RuntimeException('退款记录不存在');
        self::sameRecord($latest,$record);
        return $latest;
    }

    /**
     * Commit verified provider state and mark the still matching original order
     * refunded in the same transaction. Missing/changed order data must not
     * erase authoritative gateway success; persist success evidence with a
     * review marker and leave cleanup pending.
     */
    public static function recordGatewayResult(Database $db,array $record,array $result,?int $adminUid=null): array
    {
        $map=['success'=>'success','processing'=>'pending','abnormal'=>'failed','unknown'=>'unknown'];
        $status=$map[$result['status'] ?? ''] ?? 'unknown';
        $id=(string)($result['gateway_refund_id'] ?? '');
        if (!preg_match('/\A[A-Za-z0-9_.:-]{1,128}\z/',$id)) $id='';
        $orderWriteFailed=false;
        try {
            return self::persistGatewayResult($db,$record,$status,$id,$adminUid,false,$orderWriteFailed);
        } catch (Throwable $e) {
            if ($status!=='success' || !$orderWriteFailed) throw $e;
            // If the verified result cannot update the original row (e.g. a
            // failed DB order write), begin a fresh marker-only transaction.
            // Never proceed on an uncertain/failed rollback. Recovery must
            // query this existing refund and still recheck full order identity.
            return self::persistGatewayResult($db,$record,$status,$id,$adminUid,true,$orderWriteFailed);
        }
    }

    private static function persistGatewayResult(Database $db,array $record,string $status,string $id,
        ?int $adminUid,bool $skipOrderUpdate,bool &$orderWriteFailed): array
    {
        $conn=$db->getConnection();
        if (!$conn->begin_transaction()) throw new RuntimeException('金币退款结果事务启动失败');
        try {
            $latest=self::find($db,(string)$record['order_number'],true);
            if (!$latest) throw new RuntimeException('退款记录不存在');
            self::sameRecord($latest,$record);
            if ($latest['status']!=='success') {
                $detail='gateway_state:'.$status;
                if ($status==='success') {
                    if ($skipOrderUpdate) {
                        $detail='gateway_success_order_review';
                    } else {
                        try {
                            $order=self::loadOrder($db,(string)$latest['order_number'],true);
                            self::setOrderRefunded($db,$latest,$order);
                        } catch (DomainException $e) {
                            // Business identity is missing/changed; never touch an unrelated order.
                            $detail='gateway_success_order_review';
                        } catch (Throwable $e) {
                            // Restart in a new transaction only after a confirmed rollback.
                            $orderWriteFailed=true;
                            throw $e;
                        }
                    }
                }
                if ($adminUid!==null) self::positiveInt($adminUid,'操作人UID',self::MAX_UID);
                self::write($db,"UPDATE ".self::TABLE." SET status=?,gateway_refund_id=IF(?='',gateway_refund_id,?),
                    gateway_detail=?,latest_admin_uid=COALESCE(?,latest_admin_uid),
                    succeeded_at=IF(?='success',COALESCE(succeeded_at,NOW()),succeeded_at),updated_at=NOW()
                    WHERE order_number=? AND refund_no=? AND status<>'success'",
                    [$status,$id,$id,$detail,$adminUid,$status,$latest['order_number'],$latest['refund_no']],false);
            }
            $updated=self::find($db,(string)$latest['order_number'],true);
            if (!$updated) throw new RuntimeException('退款结果读取失败');
            self::sameRecord($updated,$record);
            if ($status==='success' && $updated['status']!=='success') throw new RuntimeException('退款成功状态未持久化');
            if (!$conn->commit()) throw new RuntimeException('金币退款结果事务未确认提交');
            return $updated;
        } catch (Throwable $e) {
            try {
                if (!$conn->rollback()) $orderWriteFailed=false;
            } catch (Throwable $ignored) {
                $orderWriteFailed=false;
            }
            throw $e;
        }
    }

    /**
     * Atomic gold recovery only after committed gateway success. Insufficient
     * balance is a FINAL, full no-debit result, never retried against future
     * balances. Record before/after and zero debit in refund audit, but do not
     * invent a balance-change ledger entry if no gold actually changed.
     */
    public static function applyVerifiedSuccess(Database $db,array $record): array
    {
        if (($record['status'] ?? '')!=='success' || ($record['gold_cleanup_status'] ?? '')!=='pending') return $record;
        $conn=$db->getConnection();
        if (!$conn->begin_transaction()) throw new RuntimeException('金币退款账务事务启动失败');
        try {
            $latest=self::find($db,(string)$record['order_number'],true);
            if (!$latest) throw new RuntimeException('退款记录不存在');
            self::sameRecord($latest,$record);
            if ($latest['status']!=='success' || $latest['gold_cleanup_status']!=='pending') {
                if (!$conn->commit()) throw new RuntimeException('金币退款账务事务未确认提交');
                return $latest;
            }
            $order=self::loadOrder($db,(string)$latest['order_number'],true);
            self::setOrderRefunded($db,$latest,$order);
            $uid=(string)self::positiveInt($latest['uid'] ?? null,'用户UID',self::MAX_UID);
            $total=self::positiveInt($latest['total_gold'] ?? null,'实发金币');
            // Row lock serializes against normal gift spending/admin gold adds.
            $users=self::rows($db,'SELECT uid,gold_balance FROM users WHERE uid=? LIMIT 2 FOR UPDATE',[$uid]);
            if (count($users)!==1 || (string)$users[0]['uid']!==$uid) throw new DomainException('找不到原用户，金币退款账务待核查');
            $before=self::balanceInt($users[0]['gold_balance'] ?? null);
            $calc=self::calculation($before,$total);
            $ledgerId=null;
            if ($calc['gold_cleanup_status']==='deducted') {
                self::write($db,'UPDATE users SET gold_balance=?,last_login=last_login WHERE uid=?',
                    [$calc['gold_after'],$uid]);
                self::write($db,"INSERT INTO gold_balance_changes
                    (uid,change_type,change_amount,balance_before,balance_after,biz_type,biz_id,biz_no,remark,operator_id)
                    VALUES (?,'refund',?,?,?,'android_gold_refund',?,?,'后台金币原路退款',?)",
                    [$uid,'-'.$calc['gold_deducted'],$calc['gold_before'],$calc['gold_after'],
                        $latest['android_order_id'],$latest['refund_no'],$latest['admin_uid']]);
                // Capture auto-increment id immediately on the same connection.
                $ids=self::rows($db,'SELECT LAST_INSERT_ID() AS ledger_id');
                $ledgerId=(string)self::positiveInt($ids[0]['ledger_id'] ?? null,'金币流水ID');
            }
            self::write($db,"UPDATE ".self::TABLE." SET gold_cleanup_status=?,gold_before=?,gold_after=?,gold_deducted=?,
                gold_balance_change_id=?,gold_cleanup_at=NOW(),gold_cleanup_detail=?
                WHERE order_number=? AND refund_no=? AND status='success' AND gold_cleanup_status='pending'",
                [$calc['gold_cleanup_status'],$calc['gold_before'],$calc['gold_after'],$calc['gold_deducted'],$ledgerId,
                    $ledgerId!==null?'gold_debit_completed':'balance_insufficient_no_debit',
                    $latest['order_number'],$latest['refund_no']]);
            $updated=self::find($db,(string)$latest['order_number'],true);
            if (!$updated || $updated['gold_cleanup_status']!==$calc['gold_cleanup_status']) throw new RuntimeException('金币退款账务状态未确认');
            self::sameRecord($updated,$record);
            if (!$conn->commit()) throw new RuntimeException('金币退款账务事务未确认提交');
            return $updated;
        } catch (Throwable $e) {
            try { $conn->rollback(); } catch (Throwable $ignored) {}
            throw $e;
        }
    }

    public static function statusLabel(array $record): string
    {
        switch ($record['status'] ?? '') {
            case 'success':
                switch ($record['gold_cleanup_status'] ?? '') {
                    case 'deducted': return '原路退款成功（已扣回金币）';
                    case 'skipped_insufficient': return '原路退款成功（金币不足未扣）';
                    case 'not_applicable': return '原路退款成功（无金币需扣）';
                    default: return '原路退款成功（金币处理待核查）';
                }
            case 'pending': return '退款处理中';
            case 'failed': return '退款异常（需核查）';
            case 'unknown': return '退款结果待核实';
            default: return '';
        }
    }

    public static function cleanupLabel(array $record): string
    {
        switch ($record['gold_cleanup_status'] ?? '') {
            case 'deducted': return '已扣回本单发放金币';
            case 'skipped_insufficient': return '金币余额不足，本次未扣减，后续不追扣';
            case 'not_applicable': return '无金币需扣';
            case 'pending': return '金币账务待处理';
            default: return '';
        }
    }
}
