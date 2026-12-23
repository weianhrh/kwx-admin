<?php
/**
 * KWX 后台金币礼物结算：仅以 gift_orders 已完成金币订单为来源。
 * 不修改 APP 或 venues.gift_balance；金币净收益仅进入正式场地资金账户。
 * 单笔入账由调用者提交事务；kwxGiftSyncVenue() 在读取/提现事务开始前独立执行。
 */
function kwxGiftNetRows($db, string $sql, array $args = []): array
{
    $rows = $db->query($sql, $args);
    if (!is_array($rows) || $db->getConnection()->warning_count > 0) {
        throw new RuntimeException('礼物结算查询异常');
    }
    return $rows;
}

function kwxGiftNetWrite($db, string $sql, array $args): void
{
    if ($db->query($sql, $args, true) !== 1 || $db->getConnection()->warning_count > 0) {
        throw new RuntimeException('礼物结算写入失败或重复');
    }
}

function kwxGiftNetCents($value): int
{
    if (!preg_match('/\A(0|[1-9][0-9]{0,11})(?:\.([0-9]{1,2}))?\z/', (string)$value, $m)) {
        throw new RuntimeException('礼物结算金额异常，请核对账目');
    }
    return (int)$m[1] * 100 + (int)str_pad($m[2] ?? '', 2, '0', STR_PAD_RIGHT);
}

function kwxGiftNetMoney(int $cents): string
{
    if ($cents < 0) throw new RuntimeException('金额不能为负数');
    return intdiv($cents, 100) . '.' . str_pad((string)($cents % 100), 2, '0', STR_PAD_LEFT);
}

function kwxGiftCutover($db): int
{
    $r = kwxGiftNetRows($db, 'SELECT start_after_order_id FROM kwx_gift_net_settlement_config WHERE id=1');
    if (count($r) !== 1 || !preg_match('/\A[0-9]+\z/', (string)$r[0]['start_after_order_id'])) {
        throw new RuntimeException('金币礼物结算尚未初始化');
    }
    return (int)$r[0]['start_after_order_id'];
}

// 累计已入账礼物净收益（不是当前可提现余额；提现后历史累计仍不变）。
function kwxGiftNetTotal($db, int $venueId): float
{
    $r = kwxGiftNetRows($db, "SELECT COALESCE(SUM(amount),0) AS amount FROM kwx_8899_fee_exempt_ledger
        WHERE venue_id=? AND source_type='gift_net_income' AND amount>0", [$venueId]);
    return kwxGiftNetCents($r[0]['amount'] ?? null) / 100;
}

// 当前尚未消费/提现的金币净收益。禁止清空历史正向记录；提现和撤销均使用签名流水。
function kwxGiftNetRemaining($db, int $venueId): float
{
    if ($venueId<=0) throw new RuntimeException('场地无效');
    $r = kwxGiftNetRows($db, "SELECT COALESCE(SUM(amount),0) AS amount,
        COALESCE(SUM(CASE WHEN (source_type='gift_net_withdrawal' AND amount<0)
          OR (source_type IN ('gift_net_income','gift_net_reversal') AND amount>0) THEN 0 ELSE 1 END),0) AS invalid_rows
        FROM kwx_8899_fee_exempt_ledger
        WHERE venue_id=? AND source_type IN ('gift_net_income','gift_net_withdrawal','gift_net_reversal')", [$venueId]);
    if ((int)($r[0]['invalid_rows']??1)!==0) throw new RuntimeException('金币净收益流水方向异常，请人工对账');
    return kwxGiftNetCents($r[0]['amount'] ?? null) / 100;
}

/**
 * 正式资金账户按三段计算：原普通收益、原其他免扣收益、金币净收益。
 * 保持原其他免扣收益优先参与结算的规则；所有非金币部分耗尽后才提现金币。
 * 冻结/费用预留和实际其它扣款均优先占用非金币。金额以整数分分摊。
 * $held 包含 $otherDebit；$otherDebit 为本次实际一并出账的杂费/退款（不是额外提现手续费）。
 */
function kwxGiftAllocation($balance, $exemptBalance, $giftBalance, $held, $settlement, $otherDebit, $platformRate, $feeRate): array
{
    foreach ([$balance,$exemptBalance,$giftBalance,$held,$settlement,$otherDebit,$platformRate,$feeRate] as $v) {
        if (!is_numeric($v) || !is_finite((float)$v)) throw new RuntimeException('提现分摊金额或比例无效');
    }
    foreach ([$balance,$exemptBalance,$giftBalance,$held,$settlement,$otherDebit] as $v) {
        if (abs((float)$v)>999999999999 || PHP_INT_SIZE<8) throw new RuntimeException('提现分摊金额超过上限');
    }
    $b = (int)round($balance * 100);
    $n = (int)round($exemptBalance * 100);
    $g = (int)round($giftBalance * 100);
    $h = max(0,(int)round($held * 100));
    $a = (int)round($settlement * 100);
    $c = max(0,(int)round($otherDebit * 100));
    if ($g < 0 || $n < $g || $n > $b) {
        throw new RuntimeException('金币净收益、免重复扣费台账与场地余额不一致，请先对账');
    }
    if ($platformRate < 0 || $feeRate < 0 || $platformRate + $feeRate > 1.000000001) {
        throw new RuntimeException('提现扣费比例异常，请核对场地配置');
    }
    $legacy = $b - $n;
    $otherExempt = $n - $g;

    // 先从普通收益预留冻结、退款、图传、语音等，再用其他免扣，最后金币。
    $legacyAvailable = max(0, $legacy - $h);
    $holdAfterLegacy = max(0, $h - $legacy);
    $otherExemptAvailable = max(0, $otherExempt - $holdAfterLegacy);
    $giftAvailable = max(0, $g - max(0, $holdAfterLegacy - $otherExempt));
    $available = $legacyAvailable + $otherExemptAvailable + $giftAvailable;
    if ($a < 0 || $a > $available || $a + $c > $b) {
        throw new RuntimeException('超过可提现结算基数，请刷新后重试');
    }
    // 原免扣收益优先于普通收益；完成全部非金币提现后再扣金币。
    $otherExemptSettlement = min($a, $otherExemptAvailable);
    $legacySettlement = min($legacyAvailable, $a - $otherExemptSettlement);
    $giftSettlement = $a - $otherExemptSettlement - $legacySettlement;
    if ($giftSettlement > $giftAvailable) throw new RuntimeException('金币提现分摊异常');

    // 退款及实际扣清的图传/语音费用从尚余资金分段扣清；不能重复占用结算部分。
    $legacyOtherDebit = min($c, $legacy - $legacySettlement);
    $otherExemptOtherDebit = min($c - $legacyOtherDebit, $otherExempt - $otherExemptSettlement);
    $giftOtherDebit = $c - $legacyOtherDebit - $otherExemptOtherDebit;
    $otherExemptSpent = $otherExemptSettlement + $otherExemptOtherDebit;
    $giftSpent = $giftSettlement + $giftOtherDebit;
    if ($giftSpent > $g || $otherExemptSpent > $otherExempt) {
        throw new RuntimeException('余额分摊异常，请刷新后重试');
    }
    $technicalFee = (int)round($legacySettlement * $platformRate);
    $withdrawalFee = (int)round($legacySettlement * $feeRate);
    $actual = $a - $technicalFee - $withdrawalFee;
    if ($actual < 0) throw new RuntimeException('提现扣费金额异常');
    return [
        'exempt_available' => ($otherExemptAvailable + $giftAvailable) / 100,
        'legacy_available' => $legacyAvailable / 100,
        'exempt_spent' => ($otherExemptSpent + $giftSpent) / 100,
        'technical_fee' => $technicalFee / 100,
        'withdrawal_fee' => $withdrawalFee / 100,
        'actual_amount' => $actual / 100,
        'gift_available' => $giftAvailable / 100,
        'gift_spent' => $giftSpent / 100,
        'gift_settlement' => $giftSettlement / 100,
        'other_exempt_spent' => $otherExemptSpent / 100,
        'other_exempt_available' => $otherExemptAvailable / 100,
        'legacy_settlement' => $legacySettlement / 100,
    ];
}

// 只计算网页后台旧礼物钱包仍可提的部分。不扣减、不清零 venues.gift_balance。
// 必须排除所有切换后的直接金币礼物，包括尚未被定时任务入账的订单。
function kwxGiftLegacyAvailable($db, int $venueId, $rawBalance): float
{
    $cutover = kwxGiftCutover($db);
    $raw = kwxGiftNetCents($rawBalance);
    $r = kwxGiftNetRows($db, "SELECT COALESCE(SUM(ROUND(payment_amount * 0.06,2)),0) AS old_credit
        FROM gift_orders
        WHERE id>? AND reservation_id=? AND status='已完成' AND pays_type='金币'
          AND note IN ('gift','venue_gift') AND payment_amount>0", [$cutover,$venueId]);
    return max(0, $raw - kwxGiftNetCents($r[0]['old_credit'] ?? null)) / 100;
}

function kwxGiftNetGold($value): int
{
    $cents = kwxGiftNetCents($value);
    if ($cents < 100 || $cents % 100 !== 0 || intdiv($cents,100)>99999999 || PHP_INT_SIZE<8) {
        throw new RuntimeException('订单金币数不是有效正整数');
    }
    return intdiv($cents,100);
}

// 计算单笔净收益，整数分四舍五入，绝不按汇总金币金额再次取整。
function kwxGiftNetForGold(int $gold): int
{
    if ($gold<=0 || $gold>99999999) throw new RuntimeException('金币数异常');
    return intdiv($gold * 60 + 3, 7);
}

function kwxGiftNetAssertUniqueFund($db): void
{
    $r = kwxGiftNetRows($db, "SELECT INDEX_NAME FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='venue_funds' AND NON_UNIQUE=0
        GROUP BY INDEX_NAME
        HAVING COUNT(*)=1 AND MAX(CASE WHEN COLUMN_NAME='venue_id' AND SEQ_IN_INDEX=1 THEN 1 ELSE 0 END)=1 LIMIT 1");
    if (!$r) throw new RuntimeException('场地资金账户未设置单场地唯一键');
}

// 任何实际入账前检查 v2 已安装的事务表与唯一约束，不在请求中执行 DDL。
function kwxGiftNetAssertSchema($db): void
{
    kwxGiftNetAssertUniqueFund($db);
    $engines = kwxGiftNetRows($db,"SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('gift_orders','venues','venue_funds','fund_changes',
        'kwx_8899_fee_exempt_ledger','kwx_gift_net_settlement_config')");
    if (count($engines)!==6) throw new RuntimeException('礼物结算缺少必要表');
    foreach ($engines as $e) {
        if (strtolower((string)$e['ENGINE'])!=='innodb') throw new RuntimeException('存在非InnoDB账务表');
    }
    $idx = kwxGiftNetRows($db,"SELECT INDEX_NAME FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='kwx_8899_fee_exempt_ledger' AND NON_UNIQUE=0
        GROUP BY INDEX_NAME
        HAVING COUNT(*)=3 AND SUM(CASE WHEN SUB_PART IS NULL THEN 1 ELSE 0 END)=3
          AND GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX)='source_type,source_id,venue_id'");
    if (!$idx) throw new RuntimeException('免扣台账缺少订单来源唯一索引');
    // 新签名流水类型最长 19 字符，禁止数据库静默截断导致账目不能归类。
    $columns=kwxGiftNetRows($db,"SELECT TABLE_NAME,COLUMN_NAME,DATA_TYPE,CHARACTER_MAXIMUM_LENGTH,NUMERIC_SCALE
        FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND (
          (TABLE_NAME='kwx_8899_fee_exempt_ledger' AND COLUMN_NAME IN ('source_type','amount')) OR
          (TABLE_NAME='venue_funds' AND COLUMN_NAME='account_balance') OR
          (TABLE_NAME='fund_changes' AND COLUMN_NAME IN ('source_type','change_amount','balance_after_change')))");
    $actual=[];
    foreach ($columns as $column) $actual[$column['TABLE_NAME'].'.'.$column['COLUMN_NAME']]=$column;
    foreach (['kwx_8899_fee_exempt_ledger.source_type'=>strlen('gift_net_withdrawal'), 'fund_changes.source_type'=>strlen('GiftNetIncome')] as $key=>$min) {
        $col=$actual[$key]??[];
        if (!in_array($col['DATA_TYPE']??null,['varchar','char'],true) || (int)($col['CHARACTER_MAXIMUM_LENGTH']??0)<$min) {
            throw new RuntimeException('礼物结算流水来源字段长度不足，请核对表结构');
        }
    }
    foreach (['kwx_8899_fee_exempt_ledger.amount','venue_funds.account_balance','fund_changes.change_amount','fund_changes.balance_after_change'] as $key) {
        $col=$actual[$key]??[];
        if (($col['DATA_TYPE']??null)!=='decimal' || (int)($col['NUMERIC_SCALE']??0)!==2) {
            throw new RuntimeException('礼物结算账务金额必须是两位小数的 DECIMAL，请核对表结构');
        }
    }
}

function kwxGiftPendingOrders($db, int $cutover, int $venueId, int $limit): array
{
    if ($cutover<0 || $venueId<=0 || $limit<=0 || $limit>1001) throw new RuntimeException('礼物入账查询范围异常');
    return kwxGiftNetRows($db,"SELECT g.id,g.reservation_id,g.payment_amount
        FROM gift_orders g WHERE g.id>? AND g.reservation_id=? AND g.status='已完成'
        AND g.pays_type='金币' AND g.note IN ('gift','venue_gift')
        AND NOT EXISTS (SELECT 1 FROM kwx_8899_fee_exempt_ledger e
            WHERE e.venue_id=g.reservation_id AND e.source_type='gift_net_income' AND e.source_id=g.id)
        ORDER BY g.id ASC LIMIT ".$limit, [$cutover,$venueId]);
}

/**
 * 按场地即时同步，调用必须在无活动事务的连接上且已通过场地权限校验。
 * v2 CLI 同样依靠场地、订单、资金三个行锁与唯一来源键；此处再加同场地请求锁。
 * 先读本次候选快照，积压超限时处理首批再明确要求刷新，禁止静默返回不完整报价。
 * 每笔独立事务；异常停止并明示此前成功笔数。新并发订单下一次页面刷新或提现前结算。
 */
function kwxGiftSyncVenue($db, int $venueId): array
{
    if ($venueId<=0) throw new RuntimeException('场地无效');
    $conn=$db->getConnection();
    $lockName='kwx_gift_net_venue_'.$venueId;
    $locked=false; $active=false; $settled=0; $already=0; $netCents=0; $orderId=0;
    try {
        $cutover=kwxGiftCutover($db);
        $limit=200;
        kwxGiftNetAssertSchema($db);
        $pending=kwxGiftPendingOrders($db,$cutover,$venueId,$limit+1);
        if (!$pending) return ['status'=>'complete','venue_id'=>$venueId,'cutover_order_id'=>$cutover,'scanned'=>0,'settled'=>0,'already_settled'=>0,'settled_amount'=>'0.00'];
        $lock=kwxGiftNetRows($db,'SELECT GET_LOCK(?,5) AS acquired',[$lockName]);
        if ((int)($lock[0]['acquired']??0)!==1) throw new RuntimeException('场地礼物正在同步，请稍后刷新');
        $locked=true;
        $pending=kwxGiftPendingOrders($db,$cutover,$venueId,$limit+1);
        $more=count($pending)>$limit;
        $pending=array_slice($pending,0,$limit);

        foreach ($pending as $o) {
            $orderId=(int)$o['id'];
            if (!$conn->begin_transaction()) throw new RuntimeException('礼物入账事务启动失败');
            $active=true;
            $result=kwxGiftSettleOne($db,$cutover,$orderId,$venueId);
            if (!$conn->commit()) throw new RuntimeException('礼物入账事务提交失败');
            $active=false;
            if ($result['status']==='settled') {
                $settled++;
                $netCents+=kwxGiftNetCents($result['net_yuan']);
            } else {
                $already++;
            }
        }
        if ($more) throw new RuntimeException('礼物待入账超过单次处理上限，首批已核对，请继续刷新直至全部同步完成');
        return ['status'=>'complete','venue_id'=>$venueId,'cutover_order_id'=>$cutover,'scanned'=>count($pending),
            'settled'=>$settled,'already_settled'=>$already,'settled_amount'=>kwxGiftNetMoney($netCents)];
    } catch (Throwable $e) {
        if ($active && !$conn->rollback()) throw new RuntimeException('礼物入账回滚失败，禁止继续提现，请人工核对',0,$e);
        error_log('金币礼物即时入账失败 | venue='.$venueId.' order='.$orderId.' settled='.$settled.' | '.$e->getMessage());
        if ($settled>0) throw new RuntimeException('本次已完成'.$settled.'笔金币礼物入账，仍有订单待核对，请刷新后重试；已入账订单不会重复增加余额',0,$e);
        throw $e;
    } finally {
        if ($locked) {
            try { kwxGiftNetRows($db,'SELECT RELEASE_LOCK(?) AS released',[$lockName]); }
            catch (Throwable $e) { error_log('释放礼物入账锁失败 | venue='.$venueId); }
        }
    }
}

// 调用者必须已开始事务，候选订单必须为已提交订单。锁顺序：场地、订单、资金行。
function kwxGiftSettleOne($db, int $cutover, int $orderId, int $venueId): array
{
    if ($orderId <= $cutover || $venueId<=0) throw new RuntimeException('订单或场地不在新结算范围');
    $v = kwxGiftNetRows($db,'SELECT id FROM venues WHERE id=? FOR UPDATE',[$venueId]);
    if (count($v)!==1) throw new RuntimeException('消费场地不存在');
    $orders = kwxGiftNetRows($db, "SELECT id, reservation_id, uid, status, pays_type, note, payment_amount, send_time
        FROM gift_orders WHERE id=? FOR UPDATE", [$orderId]);
    if (count($orders)!==1) throw new RuntimeException('礼物订单不存在');
    $o = $orders[0];
    if ((int)$o['reservation_id']!==$venueId || (int)$o['uid']<=0 || $o['status']!=='已完成'
        || $o['pays_type']!=='金币' || !in_array($o['note'],['gift','venue_gift'],true)
        || empty($o['send_time'])) throw new RuntimeException('礼物订单状态或归属异常');
    $gold=kwxGiftNetGold($o['payment_amount']);
    $netCents=kwxGiftNetForGold($gold);
    $net=kwxGiftNetMoney($netCents);
    $funds=kwxGiftNetRows($db,'SELECT id, account_balance FROM venue_funds WHERE venue_id=? FOR UPDATE',[$venueId]);
    if (count($funds)>1) throw new RuntimeException('重复资金账户，请核对');
    $existing = kwxGiftNetRows($db, "SELECT venue_id, amount FROM kwx_8899_fee_exempt_ledger
        WHERE source_type='gift_net_income' AND source_id=? FOR UPDATE",[$orderId]);
    if ($existing) {
        if (count($existing)!==1 || count($funds)!==1 || (int)$existing[0]['venue_id']!==$venueId || kwxGiftNetCents($existing[0]['amount'])!==$netCents)
            throw new RuntimeException('已入账金额异常，人工核对');
        $bills=kwxGiftNetRows($db,"SELECT venue_id,change_amount,change_type FROM fund_changes
            WHERE source_type='GiftNetIncome' AND source_id=? LIMIT 2",[$orderId]);
        if (count($bills)!==1 || (int)$bills[0]['venue_id']!==$venueId || $bills[0]['change_type']!=='revenue'
            || kwxGiftNetCents($bills[0]['change_amount'])!==$netCents) {
            throw new RuntimeException('已入账礼物正式资金流水与免扣台账不一致，请人工核对');
        }
        return ['status'=>'already_settled','order_id'=>$orderId];
    }
    // 如账单存在而台账丢失，不得自行再次加款。
    $bill = kwxGiftNetRows($db, "SELECT id FROM fund_changes
        WHERE source_type='GiftNetIncome' AND source_id=? LIMIT 1",[$orderId]);
    if ($bill) throw new RuntimeException('净收益流水已存在但免扣台账缺失，请人工核对');
    if (!$funds) {
        kwxGiftNetAssertUniqueFund($db);
        kwxGiftNetWrite($db,"INSERT INTO venue_funds
            (venue_id,account_balance,withdrawal_account,account_type,account_name,bank_number,bank_name)
            VALUES (?,0,'','','','','')",[$venueId]);
        $funds=kwxGiftNetRows($db,'SELECT id,account_balance FROM venue_funds WHERE venue_id=? FOR UPDATE',[$venueId]);
    }
    if (count($funds)!==1 || (int)$funds[0]['id']<=0) throw new RuntimeException('场地资金记录异常');
    $beforeCents=kwxGiftNetCents($funds[0]['account_balance']);
    // 已锁资金账户；读取同一场地的当前免扣台账，不能让历史坏账继续扩大。
    $exempt=kwxGiftNetRows($db,'SELECT COALESCE(SUM(amount),0) AS amount FROM kwx_8899_fee_exempt_ledger WHERE venue_id=?',[$venueId]);
    $exemptCents=kwxGiftNetCents($exempt[0]['amount'] ?? null);
    $giftCents=(int)round(kwxGiftNetRemaining($db,$venueId)*100);
    if ($exemptCents>$beforeCents || $giftCents>$exemptCents) throw new RuntimeException('金币净收益、免扣台账与场地余额不一致，请核对');
    $afterCents=$beforeCents+$netCents;
    if ($afterCents>9999999999) throw new RuntimeException('场地余额超过金额上限');
    $before=kwxGiftNetMoney($beforeCents);$after=kwxGiftNetMoney($afterCents);
    $fundId=(int)$funds[0]['id'];
    $remarks='礼物订单#'.$orderId.'｜用户UID:'.(int)$o['uid'].'｜消费'.$gold.'金币｜7金币=1元｜加盟商60%净收益'
        .'｜到账'.$net.'元｜场地资金入账前'.$before.'元｜入账后'.$after.'元｜旧礼物自动余额不重复提现';
    kwxGiftNetWrite($db,"INSERT INTO kwx_8899_fee_exempt_ledger (venue_id,amount,source_type,source_id)
        VALUES (?,?,'gift_net_income',?)",[$venueId,$net,$orderId]);
    kwxGiftNetWrite($db,'UPDATE venue_funds SET account_balance=account_balance+CAST(? AS DECIMAL(10,2))
        WHERE id=? AND venue_id=? AND account_balance=CAST(? AS DECIMAL(10,2))',[$net,$fundId,$venueId,$before]);
    kwxGiftNetWrite($db,"INSERT INTO fund_changes
        (venue_id,change_type,change_amount,balance_after_change,change_date,change_reason,operator_id,remarks,revenue_date,source_type,source_id)
        VALUES (?,'revenue',?,?,NOW(),'金币礼物净收益（免重复扣费）',10000,?,NULL,'GiftNetIncome',?)",
        [$venueId,$net,$after,$remarks,$orderId]);
    $check=kwxGiftNetRows($db,'SELECT account_balance FROM venue_funds WHERE id=? FOR UPDATE',[$fundId]);
    if (count($check)!==1 || kwxGiftNetCents($check[0]['account_balance'])!==$afterCents)
        throw new RuntimeException('场地到账余额复核失败');
    return ['status'=>'settled','order_id'=>$orderId,'venue_id'=>$venueId,'coins'=>$gold,'net_yuan'=>$net,
        'balance_before'=>$before,'balance_after'=>$after];
}
