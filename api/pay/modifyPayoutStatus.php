<?php
require_once __DIR__.'/../lib/kwx_guard.php';
if(($_SERVER['REQUEST_METHOD']??'')==='POST') kwxGuardStep($_COOKIE['session_token']??'');

require_once '../Database.php';
require_once '../lib/kwx_8899_policy.php';

header('Content-Type: application/json; charset=utf-8');

function payoutStatusResponse($code, $msg)
{
    echo json_encode(['code' => $code, 'msg' => $msg, 'data' => []], JSON_UNESCAPED_UNICODE);
    exit;
}

function payoutStatusRead(Database $db, $sql, array $params = [])
{
    $rows = $db->query($sql, $params);
    if (!is_array($rows)) throw new RuntimeException('读取提现资金失败');
    return $rows;
}

// 专项资金操作要求非简单请求头，以防跨站表单发起；原普通提现兼容旧调用方。
function payoutStatusRequireCommissionCsrf()
{
    if (($_SERVER['HTTP_X_KWX_MCN_REQUEST'] ?? '') !== '1'
        || ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') === 'cross-site') {
        throw new DomainException('无效的机构打款请求，请刷新审核页面', 403);
    }
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin !== '') {
        $parts = parse_url($origin);
        $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
        $originHost = strtolower((string)($parts['host'] ?? ''));
        if (isset($parts['port'])) $originHost .= ':' . $parts['port'];
        if ($host === '' || $host !== $originHost || !in_array($parts['scheme'] ?? '', ['https', 'http'], true)) {
            throw new DomainException('拒绝跨站机构打款请求', 403);
        }
    }
}

function payoutStatusCents($value)
{
    if (!is_numeric($value) || !is_finite((float)$value)) throw new RuntimeException('提现金额无效');
    $cents = (int)round((float)$value * 100);
    if ($cents < 0 || abs((float)$value * 100 - $cents) > 0.0001) throw new RuntimeException('提现金额精度无效');
    return $cents;
}

function payoutStatusMoney($cents)
{
    return intdiv($cents, 100) . '.' . str_pad((string)($cents % 100), 2, '0', STR_PAD_LEFT);
}

// 老提现保持原流程，机构分账提现仅在子场地实际打款时一次性入账主场地。
$database = new Database();
$transaction = false;
try {
    $sessionToken = $_COOKIE['session_token'] ?? '';
    if (!is_string($sessionToken) || $sessionToken === '') payoutStatusResponse(1001, '用户未登录或会话已过期');
    // KWX 的旧 admin_users 只有 session_token。仅当实际存在过期字段时才检查过期时间；
    // 元数据读取失败由 payoutStatusRead 抛出，不能在数据库异常时放宽身份校验。
    $expiresColumn = payoutStatusRead($database,
        'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1',
        ['admin_users', 'session_expires']);
    $expiryCondition = $expiresColumn ? ' AND session_expires > NOW()' : '';
    $users = payoutStatusRead($database,
        'SELECT id, username, role_id, uid FROM admin_users WHERE session_token = ?' . $expiryCondition . ' LIMIT 1',
        [$sessionToken]);
    if (!$users) payoutStatusResponse(1001, '用户未登录或会话已过期');
    $user = $users[0];
    if (!in_array((int)$user['role_id'], [1, 2], true)) payoutStatusResponse(1003, '无权处理提现申请');
    $username = (string)$user['username'];
    $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $status = $_POST['status'] ?? null;
    if (!$id || !in_array($status, ['0', '1'], true)) payoutStatusResponse(1002, '无效的提现申请或打款状态');

    // 兼容尚未安装专项分账表的旧环境；实际查表故障不允许回退到普通打款流程。
    $table = payoutStatusRead($database,
        'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1',
        ['kwx_mcn_withdrawal_commissions']);
    $conn = $database->getConnection();
    if (!$conn->begin_transaction()) throw new RuntimeException('开启打款事务失败');
    $transaction = true;

    // 锁申请行：与撤销/驳回接口保持相同锁顺序，串行化重复打款及状态反转。
    $requests = payoutStatusRead($database,
        'SELECT id, venue_id, withdrawal_amount, technical_service_fee, withdrawal_fee, actual_amount,
                withdrawal_type, application_status, payout_status
         FROM withdrawal_requests WHERE id = ? FOR UPDATE', [$id]);
    if (!$requests || (int)$requests[0]['application_status'] === 3) {
        throw new DomainException('未找到有效的提现申请', 1004);
    }
    $request = $requests[0];
    $ledger = $table ? payoutStatusRead($database,
        'SELECT venue_id, beneficiary_venue_id, eligible_base, commission_amount, posted_at, fund_change_id
         FROM kwx_mcn_withdrawal_commissions WHERE withdrawal_request_id = ? FOR UPDATE', [$id]) : [];

    // 与原接口完全一致：未进入专项台账的申请不锁定打款状态，也不改 payout_time。
    if (!$ledger) {
        $affected = $database->query(
            'UPDATE withdrawal_requests SET auditor = ?, payout_status = ? WHERE id = ? AND application_status <> 3',
            [$username, $status, $id], true);
        if ($affected === false) throw new RuntimeException('修改提现状态失败');
        if ((int)$affected === 0) throw new DomainException('未找到对应的提现记录或状态未改变', 1004);
        if (!$conn->commit()) throw new RuntimeException('提交打款事务失败');
        $transaction = false;
        $database->close();
        payoutStatusResponse(0, '打款状态修改成功');
    }

    payoutStatusRequireCommissionCsrf();

    // 新分账提现已打款后不允许改回未打款。主场地可能已提现该笔机构收益。
    $snapshot = $ledger[0];
    if ((int)$request['payout_status'] === 1) {
        if ($status === '0') throw new DomainException('该提现已打款并完成机构收益入账，不能直接改回未打款，请联系管理员对账处理', 1005);
        if (empty($snapshot['posted_at']) || (payoutStatusCents($snapshot['commission_amount']) > 0 && empty($snapshot['fund_change_id']))) {
            throw new RuntimeException('提现状态已打款但缺少机构收益入账快照，必须先对账');
        }
        if (!$conn->commit()) throw new RuntimeException('提交打款事务失败');
        $transaction = false;
        $database->close();
        payoutStatusResponse(0, '该提现已打款，无需重复入账');
    }
    if ($status === '0') {
        throw new DomainException('该提现尚未打款，状态未改变', 1004);
    }
    if (!in_array((int)$request['application_status'], [0,1,2], true) || (int)$request['payout_status'] !== 0) {
        throw new DomainException('该提现状态异常，不能打款', 1005);
    }
    if ($request['withdrawal_type'] !== 'account') throw new RuntimeException('机构收益申请类型异常');

    if (!empty($snapshot['posted_at']) || !empty($snapshot['fund_change_id'])) {
        throw new RuntimeException('机构收益已入账但子场地提现未标记打款，必须先对账');
    }
    $sourceVenue = (int)$snapshot['venue_id'];
    $beneficiary = (int)$snapshot['beneficiary_venue_id'];
    if ($sourceVenue <= 0 || $sourceVenue !== (int)$request['venue_id'] || $beneficiary <= 0 || $beneficiary === $sourceVenue) {
        throw new RuntimeException('机构收益收款场地快照异常');
    }
    $base = payoutStatusCents($snapshot['eligible_base']);
    $credit = payoutStatusCents($snapshot['commission_amount']);
    $gross = payoutStatusCents($request['withdrawal_amount']);
    $technicalFee = payoutStatusCents($request['technical_service_fee']);
    $withdrawFee = payoutStatusCents($request['withdrawal_fee']);
    $actual = payoutStatusCents($request['actual_amount']);
    // 平台扣20%、机构10%取自非免扣结算基数，三项之和必须完全等于原结算金额。
    if ($base > $gross || $credit !== (int)round($base * 0.10) || $technicalFee !== (int)round($base * 0.20)
        || $withdrawFee !== 0 || $gross !== $technicalFee + $credit + $actual) {
        throw new RuntimeException('机构收益分账金额快照校验失败');
    }

    // 机构收益为净额：入账主场地后不得重复扣除平台或机构服务费。
    $fundChangeId = null;
    if ($credit > 0) {
        $operator = (int)($user['uid'] ?? 0);
        if ($operator <= 0) throw new DomainException('管理员未绑定有效UID，无法记录资金流水，请联系技术处理', 1005);

        // 锁主场地资金账户；不允许无账户、重复行或异常空余额时偷偷完成打款。
        $funds = payoutStatusRead($database,
            'SELECT id, account_balance, withdrawal_account FROM venue_funds WHERE venue_id = ? FOR UPDATE', [$beneficiary]);
        if (count($funds) !== 1 || $funds[0]['account_balance'] === null
            || trim((string)$funds[0]['withdrawal_account']) === '') {
            throw new DomainException('机构主场地资金账户未绑定或存在异常，未完成打款登记，请先核对', 1005);
        }
        $oldBalance = payoutStatusCents($funds[0]['account_balance']);
        $newBalance = $oldBalance + $credit;
        if ($newBalance > 9999999999) throw new RuntimeException('机构主场地资金超过数据库金额范围');
        $fundRowId = (int)$funds[0]['id'];
        if ($fundRowId <= 0) throw new RuntimeException('机构主场地资金账户编号异常');

        // 额外查流水防止历史手工操作导致已入账却仍未打款，不能在异常资金状态下重复加钱。
        $existing = payoutStatusRead($database,
            "SELECT id FROM fund_changes WHERE venue_id = ? AND change_type = 'revenue' AND revenue_date IS NULL AND source_type = 'MCNCommission' AND source_id = ? LIMIT 1 FOR UPDATE", [$beneficiary, $id]);
        $exemptExisting = payoutStatusRead($database,
            "SELECT source_id FROM kwx_8899_fee_exempt_ledger WHERE source_type = 'mcn_commission' AND source_id = ? LIMIT 1 FOR UPDATE",
            [$id]);
        if ($existing || $exemptExisting) throw new RuntimeException('机构收益已存在资金流水但申请未打款，必须先对账');
        $exemptBalance = payoutStatusCents(kwx8899ExemptBalance($database, $beneficiary));
        if ($exemptBalance > $oldBalance) throw new RuntimeException('机构主场地免扣余额与账户余额异常');

        $changed = $database->query(
            'UPDATE venue_funds SET account_balance = account_balance + ? WHERE id = ? AND venue_id = ?',
            [payoutStatusMoney($credit), $fundRowId, $beneficiary], true);
        if ((int)$changed !== 1) throw new RuntimeException('机构主场地余额入账失败');
        $confirmed = payoutStatusRead($database,
            'SELECT account_balance FROM venue_funds WHERE id = ? AND venue_id = ?', [$fundRowId, $beneficiary]);
        if (count($confirmed) !== 1 || payoutStatusCents($confirmed[0]['account_balance']) !== $newBalance) {
            throw new RuntimeException('机构主场地入账后余额校验失败');
        }

        // revenue_date 置NULL：这是提现打款后额外资金流水，并非某一场地日结，不与日结唯一键冲突。
        // 申请ID作为流水来源，便于完整追踪，不在普通加盟商的流水备注暴露来源场地。
        $saved = $database->query(
            "INSERT INTO fund_changes (venue_id, change_type, change_amount, balance_after_change,
                                       change_reason, operator_id, remarks, revenue_date, source_type, source_id)
             VALUES (?, 'revenue', ?, ?, '机构收益入账', ?, NULL, NULL, 'MCNCommission', ?)",
            [$beneficiary, payoutStatusMoney($credit), payoutStatusMoney($newBalance), $operator, $id], true);
        if ((int)$saved !== 1) throw new RuntimeException('机构收益资金流水保存失败');
        $inserted = payoutStatusRead($database, 'SELECT LAST_INSERT_ID() AS id');
        $fundChangeId = (int)($inserted[0]['id'] ?? 0);
        if ($fundChangeId <= 0) throw new RuntimeException('机构收益资金流水编号异常');
        kwx8899Ledger($database, $beneficiary, $credit / 100, 'mcn_commission', $id);
    }

    // 明确的入账标记与真实资金、提现打款状态同事务提交；零元分账也标记已完成。
    // NULL使用字面量避免 Database::query() 的通用字符串绑定出现空字符串。
    if ($fundChangeId === null) {
        $posted = $database->query(
            'UPDATE kwx_mcn_withdrawal_commissions SET posted_at = NOW(), fund_change_id = NULL
             WHERE withdrawal_request_id = ? AND posted_at IS NULL AND fund_change_id IS NULL',
            [$id], true);
    } else {
        $posted = $database->query(
            'UPDATE kwx_mcn_withdrawal_commissions SET posted_at = NOW(), fund_change_id = ?
             WHERE withdrawal_request_id = ? AND posted_at IS NULL AND fund_change_id IS NULL',
            [$fundChangeId, $id], true);
    }
    if ((int)$posted !== 1) throw new RuntimeException('机构收益入账快照更新失败');

    $affected = $database->query(
        'UPDATE withdrawal_requests SET auditor = ?, payout_status = 1, payout_time = NOW()
         WHERE id = ? AND payout_status = 0 AND application_status IN (0,1,2)',
        [$username, $id], true);
    if ((int)$affected !== 1) throw new RuntimeException('机构分账打款状态保存失败');
    if (!$conn->commit()) throw new RuntimeException('提交机构收益事务失败');
    $transaction = false;
    $database->close();
    payoutStatusResponse(0, '打款登记成功，机构收益已同步入账主场地');
} catch (Throwable $e) {
    if ($transaction) $database->rollBack();
    $database->close();
    if ($e instanceof DomainException) payoutStatusResponse($e->getCode(), $e->getMessage());
    error_log('打款状态修改失败: ' . $e->getMessage());
    payoutStatusResponse(500, '打款登记失败，资金操作已回滚，请勿重复线下打款，联系管理员核对');
}
