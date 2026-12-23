<?php
/**
 * 管理员提现审批：全场地金币礼物净收益统计（只读）。
 * 基于已部署的 V3 同一结算切换点、金额规则及免扣台账。
 * 不触发同步、不增加资金、不修改提现或历史记录。
 */
require_once __DIR__ . '/../Database.php';
require_once __DIR__ . '/../lib/kwx_gift_net_settlement.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');

function kwxAdminGiftReply(int $code, string $msg, array $data = []): void
{
    echo json_encode(['code'=>$code, 'msg'=>$msg, 'data'=>$data],
        JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
}

function kwxAdminGiftArgInt(string $key, int $default, int $max): int
{
    $value = $_GET[$key] ?? $default;
    if ((!is_string($value) && !is_int($value))
        || !preg_match('/\A[1-9][0-9]{0,9}\z/', (string)$value)
        || (int)$value > $max) {
        throw new InvalidArgumentException('查询参数异常');
    }
    return (int)$value;
}

// 已完成的新金币订单，范围与正式结算库一致。
// 单笔金额独立四舍五入至分，不可先汇总金币再折算。
function kwxAdminGiftOrderFilter(): string
{
    return "g.id>? AND g.status='已完成' AND g.pays_type='金币' AND g.note IN ('gift','venue_gift')";
}

function kwxAdminGiftValidOrder(): string
{
    return "g.reservation_id>0 AND g.uid>0 AND g.payment_amount BETWEEN 1 AND 99999999
        AND MOD(g.payment_amount,1)=0 AND g.send_time IS NOT NULL AND YEAR(g.send_time)>0";
}

function kwxAdminGiftExpected(): string
{
    return 'ROUND(g.payment_amount*0.60/7,2)';
}

function kwxAdminGiftPending(): string
{
    return "NOT EXISTS (SELECT 1 FROM kwx_8899_fee_exempt_ledger p
         WHERE p.venue_id=g.reservation_id AND p.source_type='gift_net_income' AND p.source_id=g.id)";
}

function kwxAdminGiftEmpty(int $id = 0, string $name = ''): array
{
    return [
        'venue_id'=>$id, 'venue_name'=>$name,
        'order_count'=>0, 'consumed_gold'=>0, 'pending_order_count'=>0,
        'earned_net'=>0, 'credited_net'=>0, 'pending_net'=>0,
        'withdrawal_net'=>0, 'reversal_net'=>0, 'remaining_net'=>0,
        'ledger_rows'=>0, 'reconciliation_error'=>false,
    ];
}

// 内部所有金额为整数分，向前端输出固定两位小数的字符串。避免 PHP 浮点合计误差。
function kwxAdminGiftFormat(array $row): array
{
    foreach (['earned_net','credited_net','pending_net','withdrawal_net','reversal_net','remaining_net'] as $key) {
        $value = $row[$key];
        $row[$key] = ($value < 0 ? '-' : '') . kwxGiftNetMoney(abs($value));
    }
    unset($row['ledger_rows']);
    return $row;
}

// 允许场地已不存在但仍有历史账款或订单的情形。不可遗漏这些收益。
function kwxAdminGiftEnsureVenue(array &$map, int $venueId): void
{
    if ($venueId <= 0) throw new RuntimeException('金币订单/流水场地归属异常，请先对账');
    if (!isset($map[$venueId])) {
        $map[$venueId] = kwxAdminGiftEmpty($venueId, '场地 #' . $venueId . '（已不存在）');
        $map[$venueId]['reconciliation_error'] = true;
    }
}

function kwxAdminGiftRollups($database, int $cutover, ?int $venueId): array
{
    $map = [];
    $venues = kwxGiftNetRows($database,
        'SELECT id,venue_name FROM venues' . ($venueId !== null ? ' WHERE id=?' : ''),
        $venueId !== null ? [$venueId] : []);
    foreach ($venues as $venue) {
        $id = (int)$venue['id'];
        if ($id <= 0) throw new RuntimeException('场地ID异常');
        $map[$id] = kwxAdminGiftEmpty($id,
            (string)($venue['venue_name'] ?? '') !== '' ? (string)$venue['venue_name'] : '场地 #' . $id);
    }

    $orderFilter = kwxAdminGiftOrderFilter();
    $validOrder = kwxAdminGiftValidOrder();
    $expected = kwxAdminGiftExpected();
    $pending = kwxAdminGiftPending();
    $orderParams = [$cutover];
    if ($venueId !== null) { $orderFilter .= ' AND g.reservation_id=?'; $orderParams[] = $venueId; }

    // NOT EXISTS 不会因异常重复流水而将一笔消费放大成多笔。
    $orders = kwxGiftNetRows($database, "
        SELECT g.reservation_id AS venue_id, COUNT(*) AS order_count,
            COALESCE(SUM(g.payment_amount),0) AS consumed_gold,
            COALESCE(SUM(CASE WHEN {$validOrder} THEN 0 ELSE 1 END),0) AS invalid_count,
            COALESCE(SUM({$expected}),0) AS earned_net,
            COALESCE(SUM(CASE WHEN {$pending} THEN 1 ELSE 0 END),0) AS pending_order_count,
            COALESCE(SUM(CASE WHEN {$pending} THEN {$expected} ELSE 0 END),0) AS pending_net
        FROM gift_orders g WHERE {$orderFilter} GROUP BY g.reservation_id", $orderParams);
    foreach ($orders as $order) {
        // 小数、负数、超范围、缺失归属等异常与 V3 结算一样不得作为正常收益显示。
        if ((int)$order['invalid_count'] !== 0) {
            throw new RuntimeException('存在无效的新金币订单，请核对金币金额/归属后重试');
        }
        $id = (int)$order['venue_id'];
        kwxAdminGiftEnsureVenue($map, $id);
        $map[$id]['order_count'] = (int)$order['order_count'];
        $map[$id]['consumed_gold'] = intdiv(kwxGiftNetCents($order['consumed_gold']), 100);
        $map[$id]['earned_net'] = kwxGiftNetCents($order['earned_net']);
        $map[$id]['pending_order_count'] = (int)$order['pending_order_count'];
        $map[$id]['pending_net'] = kwxGiftNetCents($order['pending_net']);
    }

    // 正常结算的来源 ID 在业务层全局唯一；若有跨场地重复来源，不能将其相加作正常收益。
    $duplicate = kwxGiftNetRows($database, "
        SELECT source_type,source_id FROM kwx_8899_fee_exempt_ledger
        WHERE source_type IN ('gift_net_income','gift_net_withdrawal','gift_net_reversal')
        GROUP BY source_type,source_id HAVING COUNT(*)>1 LIMIT 1");
    if ($duplicate) {
        throw new RuntimeException('金币收益台账存在重复来源，请先人工对账');
    }

    $thisOrderFilter = kwxAdminGiftOrderFilter();
    $ledgerFilter = "e.source_type IN ('gift_net_income','gift_net_withdrawal','gift_net_reversal')";
    $ledgerParams = [$cutover];
    if ($venueId !== null) { $ledgerFilter .= ' AND e.venue_id=?'; $ledgerParams[] = $venueId; }
    // 收益台账是已入账的唯一来源，按有符号流水加总；提现扣减与撤销分别展示。
    // 不因原订单或场地已经被清理而丢掉已入账的历史流水，同时明确标识理论与实账不一致。
    $ledgers = kwxGiftNetRows($database, "
        SELECT e.venue_id,COUNT(*) AS ledger_rows,
            COALESCE(SUM(CASE WHEN e.source_type='gift_net_income' THEN e.amount ELSE 0 END),0) AS credited_net,
            COALESCE(SUM(CASE WHEN e.source_type='gift_net_withdrawal' THEN -e.amount ELSE 0 END),0) AS withdrawal_net,
            COALESCE(SUM(CASE WHEN e.source_type='gift_net_reversal' THEN e.amount ELSE 0 END),0) AS reversal_net,
            COALESCE(SUM(e.amount),0) AS remaining_net,
            COALESCE(SUM(CASE WHEN
              (e.source_type IN ('gift_net_income','gift_net_reversal') AND e.amount>0)
              OR (e.source_type='gift_net_withdrawal' AND e.amount<0)
              THEN 0 ELSE 1 END),0) AS invalid_count,
            COALESCE(SUM(CASE WHEN e.source_type='gift_net_income' THEN
              CASE WHEN ({$thisOrderFilter}) AND ({$validOrder})
                 AND g.reservation_id=e.venue_id AND e.amount={$expected}
              THEN 0 ELSE 1 END ELSE 0 END),0) AS mismatch_count
        FROM kwx_8899_fee_exempt_ledger e
        LEFT JOIN gift_orders g ON e.source_type='gift_net_income' AND g.id=e.source_id
        WHERE {$ledgerFilter} GROUP BY e.venue_id", $ledgerParams);
    foreach ($ledgers as $ledger) {
        if ((int)$ledger['invalid_count'] !== 0) {
            throw new RuntimeException('金币收益流水金额方向异常，请先人工对账');
        }
        $id = (int)$ledger['venue_id'];
        kwxAdminGiftEnsureVenue($map, $id);
        foreach (['credited_net','withdrawal_net','reversal_net'] as $key) {
            $map[$id][$key] = kwxGiftNetCents($ledger[$key]);
        }
        if (strpos((string)$ledger['remaining_net'], '-') === 0) {
            throw new RuntimeException('金币收益台账剩余为负，请先人工对账');
        }
        $map[$id]['remaining_net'] = kwxGiftNetCents($ledger['remaining_net']);
        $map[$id]['ledger_rows'] = (int)$ledger['ledger_rows'];
        $map[$id]['reconciliation_error'] = $map[$id]['reconciliation_error'] || (int)$ledger['mismatch_count'] > 0;
    }

    // 免扣金币是普通正式资金中的子余额；存在历史入账而正式资金账户丢失，或子余额大于资金余额，明确提示。
    // 待入账且尚无账户的场地并非异常；V3 在第一次真实入账时创建正式账户。
    $funds = kwxGiftNetRows($database,
        'SELECT venue_id,COUNT(*) AS fund_count,MAX(account_balance) AS account_balance FROM venue_funds'
        . ($venueId !== null ? ' WHERE venue_id=?' : '') . ' GROUP BY venue_id',
        $venueId !== null ? [$venueId] : []);
    $fundMap = [];
    foreach ($funds as $fund) $fundMap[(int)$fund['venue_id']] = $fund;
    foreach ($map as &$row) {
        if ($row['ledger_rows']>0) {
            $fund = $fundMap[$row['venue_id']] ?? null;
            if (!$fund || (int)$fund['fund_count'] !== 1
                || $fund['account_balance'] === null || strpos((string)$fund['account_balance'],'-')===0
                || $row['remaining_net'] > kwxGiftNetCents($fund['account_balance'])) {
                $row['reconciliation_error'] = true;
            }
        }
        if ($row['remaining_net'] !== $row['credited_net'] - $row['withdrawal_net'] + $row['reversal_net']) {
            throw new RuntimeException('金币收益流水合计异常，请先人工对账');
        }
        if ($row['earned_net'] !== $row['credited_net'] + $row['pending_net']) {
            $row['reconciliation_error'] = true;
        }
    }
    unset($row);
    return $map;
}

function kwxAdminGiftSummary(array $rows, int $cutover): array
{
    $summary = kwxAdminGiftEmpty();
    foreach ($rows as $row) {
        foreach (['order_count','consumed_gold','pending_order_count',
                  'earned_net','credited_net','pending_net','withdrawal_net','reversal_net','remaining_net'] as $key) {
            $summary[$key] += $row[$key];
        }
        $summary['reconciliation_error'] = $summary['reconciliation_error'] || $row['reconciliation_error'];
    }
    unset($summary['venue_id'], $summary['venue_name']);
    $summary['venue_count'] = count($rows);
    $summary['cutover_order_id'] = $cutover;
    return kwxAdminGiftFormat($summary);
}

function kwxAdminGiftDetail($database, int $cutover, int $venueId, array $row, int $page, int $pageSize): array
{
    $offset = ($page-1)*$pageSize;
    $filter = kwxAdminGiftOrderFilter();
    $expected = kwxAdminGiftExpected();
    $pending = kwxAdminGiftPending();
    // 已入账/提现/撤销与未入账订单分开作为独立明细，未入账行只展示理论金额。
    $details = kwxGiftNetRows($database, "
        SELECT x.source_type,x.source_id,x.change_amount,x.change_date,x.consumed_gold,x.send_time,x.venue_id
        FROM (
            SELECT e.source_type,e.source_id,e.amount AS change_amount,e.created_at AS change_date,
                g.payment_amount AS consumed_gold,g.send_time,e.venue_id
            FROM kwx_8899_fee_exempt_ledger e
            LEFT JOIN gift_orders g ON e.source_type='gift_net_income' AND g.id=e.source_id
              AND g.reservation_id=e.venue_id
            WHERE e.venue_id=? AND e.source_type IN ('gift_net_income','gift_net_withdrawal','gift_net_reversal')
            UNION ALL
            SELECT 'gift_net_pending' AS source_type,g.id AS source_id,{$expected} AS change_amount,
                g.send_time AS change_date,g.payment_amount AS consumed_gold,g.send_time,g.reservation_id AS venue_id
            FROM gift_orders g WHERE {$filter} AND g.reservation_id=? AND {$pending}
        ) x ORDER BY x.change_date DESC,x.source_id DESC,x.source_type DESC
        LIMIT {$pageSize} OFFSET {$offset}", [$venueId,$cutover,$venueId]);
    foreach ($details as &$detail) {
        $detail['venue_name'] = $row['venue_name'];
    }
    unset($detail);
    return [
        'summary'=>kwxAdminGiftFormat($row),
        'rows'=>$details,
        'total'=>$row['ledger_rows'] + $row['pending_order_count'],
        'page'=>$page,'page_size'=>$pageSize,
        'venue_id'=>$venueId,'venue_name'=>$row['venue_name'],
    ];
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    kwxAdminGiftReply(405, '仅允许 GET 查询');
    exit;
}

$database = null;
$transaction = false;
try {
    $token = $_COOKIE['session_token'] ?? null;
    if (!is_string($token) || $token === '') {
        kwxAdminGiftReply(1001, '用户未登录或会话已过期');
        exit;
    }
    $database = new Database();
    // 按当前后台授权约定：若存在会话过期字段必须校验；元数据探测失败时不能放行。
    $expiryColumn = kwxGiftNetRows($database,
        "SELECT COLUMN_NAME FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=? LIMIT 1",
        ['admin_users','session_expires']);
    if ($expiryColumn && !$database->isValidToken($token)) {
        kwxAdminGiftReply(1001, '用户未登录或会话已过期');
        exit;
    }
    $user = $database->getUserBySessionToken($token);
    if (!$user || !in_array((int)($user['role_id'] ?? 0), [1,2], true)) {
        kwxAdminGiftReply(1003, '无权查看全场地金币收益汇总');
        exit;
    }

    $action = $_GET['action'] ?? 'summary';
    if (!is_string($action) || !in_array($action, ['summary','detail'], true)) {
        throw new InvalidArgumentException('查询类型异常');
    }
    $page = kwxAdminGiftArgInt('page', 1, 1000000);
    $pageSize = kwxAdminGiftArgInt('page_size', 20, 100);
    $venueId = $action === 'detail' ? kwxAdminGiftArgInt('venue_id', 0, 2147483647) : null;
    $search = $_GET['search'] ?? '';
    if (!is_string($search) || strlen($search)>120) throw new InvalidArgumentException('场地搜索参数异常');
    $search = trim($search);

    // 一次请求所有读数来自同一份一致性快照，并使用数据库只读事务。
    $conn = $database->getConnection();
    if (!$conn->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ')
        || !$conn->query('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY')) {
        throw new RuntimeException('读取金币收益一致性快照失败');
    }
    $transaction = true;
    $cutover = kwxGiftCutover($database);
    $map = kwxAdminGiftRollups($database, $cutover, $venueId);
    if ($action === 'detail') {
        if (!isset($map[$venueId])) throw new InvalidArgumentException('场地不存在或无金币收益记录');
        $data = kwxAdminGiftDetail($database, $cutover, $venueId, $map[$venueId], $page, $pageSize);
    } else {
        $rows = array_values($map);
        $summary = kwxAdminGiftSummary($rows, $cutover);
        if ($search !== '') {
            $rows = array_values(array_filter($rows, static function(array $row) use ($search): bool {
                return (string)$row['venue_id'] === $search || stripos($row['venue_name'], $search) !== false;
            }));
        }
        usort($rows, static function(array $a, array $b): int {
            return ($b['earned_net'] <=> $a['earned_net']) ?: ($a['venue_id'] <=> $b['venue_id']);
        });
        $total = count($rows);
        $visible = array_slice($rows, ($page-1)*$pageSize, $pageSize);
        $data = ['summary'=>$summary, 'rows'=>array_map('kwxAdminGiftFormat', $visible),
            'total'=>$total,'page'=>$page,'page_size'=>$pageSize];
    }
    if (!$conn->commit()) throw new RuntimeException('读取金币收益提交失败');
    $transaction = false;
    if ($data['summary']['reconciliation_error']) {
        $data['warning'] = '部分场地金币订单、台账或资金账户存在对账差异，请核对明细；待入账为理论金额。';
    }
    kwxAdminGiftReply(0, '查询成功', $data);
} catch (InvalidArgumentException $e) {
    if ($transaction) $database->getConnection()->rollback();
    kwxAdminGiftReply(400, $e->getMessage());
} catch (Throwable $e) {
    if ($transaction) $database->getConnection()->rollback();
    error_log('GetAdminGiftIncomeSummary: ' . $e->getMessage());
    // 金融数据异常时不返回部分金额，也不泄露数据库内部错误。
    kwxAdminGiftReply(500, '金币收益汇总暂不可用或存在对账异常，请刷新后重试并核对账目。');
} finally {
    if ($database !== null) $database->close();
}
