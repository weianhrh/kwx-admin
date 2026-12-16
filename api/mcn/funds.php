<?php
declare(strict_types=1);

require_once __DIR__ . '/_common.php';
require_once __DIR__ . '/../lib/mcn_commission_display.php';
require_once __DIR__ . '/../lib/mcn_commission_demo.php';
require_once __DIR__ . '/../lib/mcn_commission_net_report.php';

function kwx_mcn_fund_window(string $range): array
{
    $now = new DateTimeImmutable('now', new DateTimeZone('Asia/Shanghai'));
    $today = $now->setTime(0, 0);
    $end = $now->modify('+1 second');
    switch ($range) {
        case 'today': $start = $today; break;
        case 'yesterday': $start = $today->modify('-1 day'); $end = $today; break;
        case 'week': $start = $today->modify('monday this week'); break;
        case 'month': $start = $today->modify('first day of this month'); break;
        default: throw new DomainException('请选择有效的统计时段', 1004);
    }
    return [
        'range' => $range,
        'start' => $start->format('Y-m-d H:i:s'),
        'end' => $end->format('Y-m-d H:i:s'),
        'start_date' => $start->format('Y-m-d'),
        'end_date' => ($range === 'yesterday' ? $start : $today)->format('Y-m-d'),
        'as_of' => $now->format('Y-m-d H:i:s'),
    ];
}

function kwx_mcn_fund_amount(int $cents): string
{
    $absolute = abs($cents);
    return ($cents < 0 ? '-' : '') . intdiv($absolute, 100) . '.' . str_pad((string)($absolute % 100), 2, '0', STR_PAD_LEFT);
}

function kwx_mcn_fund_summary(Database $db, array $venues, array $window): array
{
    $zero = array_fill_keys(['balance', 'driving_income', 'booked_income', 'withdrawal_debit', 'pending', 'paid', 'unchecked'], 0);
    $totals = $zero;
    $byId = [];
    foreach ($venues as $venue) $byId[(int)$venue['id']] = $venue + $zero;
    if ($byId) {
        $ids = array_keys($byId);
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $period = [$window['start'], $window['end']];
        $queries = [
            ["SELECT venue_id, MAX(COALESCE(account_balance, 0)) AS balance
              FROM venue_funds WHERE venue_id IN ({$marks}) GROUP BY venue_id", $ids, ['balance']],
            ["SELECT reservation_id AS venue_id, SUM(payment_amount) AS driving_income FROM orders
              WHERE reservation_id IN ({$marks}) AND end_time >= ? AND end_time < ?
                AND status = '已完成' AND payment_amount > 0 AND TRIM(COALESCE(pays_type, '')) NOT IN ('能量','礼物','金币')
              GROUP BY reservation_id", array_merge($ids, $period), ['driving_income']],
            ["SELECT venue_id,
                SUM(CASE WHEN change_type = 'revenue' THEN change_amount ELSE 0 END) AS booked_income,
                SUM(CASE WHEN change_type = 'withdrawal' THEN ABS(change_amount) ELSE 0 END) AS withdrawal_debit
              FROM fund_changes WHERE venue_id IN ({$marks}) AND change_date >= ? AND change_date < ? GROUP BY venue_id",
              array_merge($ids, $period), ['booked_income', 'withdrawal_debit']],
            ["SELECT venue_id, SUM(COALESCE(actual_amount, 0)) AS pending FROM withdrawal_requests
              WHERE venue_id IN ({$marks}) AND application_time >= ? AND application_time < ?
                AND payout_status = 0 AND application_status IN (0,1) GROUP BY venue_id", array_merge($ids, $period), ['pending']],
            ["SELECT venue_id, SUM(COALESCE(actual_amount, 0)) AS paid FROM withdrawal_requests
              WHERE venue_id IN ({$marks}) AND payout_status = 1
                AND COALESCE(payout_time, application_time) >= ? AND COALESCE(payout_time, application_time) < ? GROUP BY venue_id",
              array_merge($ids, $period), ['paid']],
            ["SELECT venue_id, SUM(total_revenue) AS unchecked FROM DailyVenueRevenue
              WHERE venue_id IN ({$marks}) AND date >= ? AND date <= ? AND is_checked = 0 GROUP BY venue_id",
              array_merge($ids, [$window['start_date'], $window['end_date']]), ['unchecked']],
        ];
        foreach ($queries as [$sql, $params, $keys]) {
            foreach (kwx_mcn_read($db, $sql, $params) as $row) {
                $id = (int)$row['venue_id'];
                foreach ($keys as $key) {
                    // 数据源使用 DECIMAL 到分，汇总使用整数分。
                    $cents = (int)round((float)($row[$key] ?? 0) * 100);
                    $byId[$id][$key] = $cents;
                    $totals[$key] += $cents;
                }
            }
        }
    }
    foreach ($byId as &$venueRow) {
        foreach ($zero as $key => $value) $venueRow[$key] = kwx_mcn_fund_amount($venueRow[$key]);
    }
    unset($venueRow);
    return ['venues' => array_values($byId), 'totals' => array_map('kwx_mcn_fund_amount', $totals)];
}

function kwx_mcn_fund_details(Database $db, array $venue, array $window, string $kind, int $page): array
{
    $period = [$window['start'], $window['end']];
    $params = array_merge([(int)$venue['id']], $period);
    switch ($kind) {
        case 'ledger':
            $columns = 'id, change_type, change_date, revenue_date, change_amount, balance_after_change, change_reason';
            $where = 'FROM fund_changes WHERE venue_id = ? AND change_date >= ? AND change_date < ?';
            $order = 'change_date DESC, id DESC';
            break;
        case 'withdrawals':
            $columns = 'id, application_time, payout_time, withdrawal_amount, actual_amount, application_status, payout_status';
            $date = 'CASE WHEN payout_status = 1 THEN COALESCE(payout_time, application_time) ELSE application_time END';
            $where = "FROM withdrawal_requests WHERE venue_id = ? AND ({$date}) >= ? AND ({$date}) < ?";
            $order = "({$date}) DESC, id DESC";
            break;
        case 'orders':
            $columns = 'order_id, uid, end_time, payment_amount, pays_type';
            $where = "FROM orders WHERE reservation_id = ? AND end_time >= ? AND end_time < ? AND status = '已完成'
                      AND payment_amount > 0 AND TRIM(COALESCE(pays_type, '')) NOT IN ('能量','礼物','金币')";
            $order = 'end_time DESC, order_id DESC';
            break;
        default: throw new DomainException('请选择有效的明细类型', 1004);
    }
    $total = (int)kwx_mcn_read($db, "SELECT COUNT(*) AS total {$where}", $params)[0]['total'];
    $limit = 20;
    $pages = max(1, (int)ceil($total / $limit));
    $page = min(max(1, $page), $pages);
    $offset = ($page - 1) * $limit;
    $rows = kwx_mcn_read($db, "SELECT {$columns} {$where} ORDER BY {$order} LIMIT {$limit} OFFSET {$offset}", $params);
    return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages];
}

$connection = null;
$transaction = false;
try {
    $db = new Database();
    kwx_mcn_admin($db);
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') throw new DomainException('仅支持查询', 405);
    $action = $_GET['action'] ?? 'summary';
    if (!in_array($action, ['summary', 'detail'], true)) throw new DomainException('不支持的操作', 1004);
    $range = is_string($_GET['range'] ?? null) ? $_GET['range'] : 'today';
    $window = kwx_mcn_fund_window($range);

    $connection = $db->getConnection();
    if (!$connection->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ') || !$connection->query('START TRANSACTION READ ONLY')) {
        throw new RuntimeException('开启资金查询事务失败');
    }
    $transaction = true;

    $organizations = kwx_mcn_read($db,
        'SELECT mo.id, mo.mcn_name, mo.status, au.id AS admin_user_id, au.username
         FROM mcn_organizations mo JOIN admin_users au ON au.id = mo.admin_user_id AND au.role_id = 3
         ORDER BY mo.status DESC, mo.id');
    $organizationId = kwx_mcn_positive_id($_GET['mcn_id'] ?? null);
    if (!$organizationId && $action === 'summary' && $organizations && !isset($_GET['mcn_id'])) {
        $organizationId = (int)$organizations[0]['id'];
    }
    $organization = array_column($organizations, null, 'id')[$organizationId] ?? null;
    if (($organizationId && !$organization) || ($action === 'detail' && !$organization)) {
        throw new DomainException('机构不存在或账号已移除', 404);
    }

    $venues = $organization ? kwx_mcn_bound_venues($db, (int)$organization['admin_user_id']) : [];
    if ($action === 'detail') {
        $venueId = kwx_mcn_positive_id($_GET['venue_id'] ?? null);
        $venue = array_column($venues, null, 'id')[$venueId] ?? null;
        if (!$venue) throw new DomainException('该场地未绑定到所选机构', 403);
        $kind = is_string($_GET['kind'] ?? null) ? $_GET['kind'] : 'ledger';
        $page = kwx_mcn_positive_id($_GET['page'] ?? null) ?: 1;
        $data = kwx_mcn_fund_details($db, $venue, $window, $kind, $page) + ['venue' => $venue];
    } else {
        $data = kwx_mcn_fund_summary($db, $venues, $window) + ['organizations' => $organizations, 'organization' => $organization];
        // 展示独立的机构资金统计，保留既有场地资金汇总口径。仅经上方平台管理员校验后返回。
        if ($organization) {
            $commission = kwxMcnCommissionForOrganization($db, $organization, $venues, $range);
            if ($commission !== null) {
                $commission = kwxMcnCommissionNetReport($db, $commission);
                $data['commission'] = $commission;
                // 模拟金额只用于授权测试机构的只读预览。不可混入真实资金汇总、明细或提现金额。
                if ((int)$organization['admin_user_id'] === 210 && (string)$organization['username'] === 'hrt123' && !empty($commission['test'])) {
                    $demo = kwxMcnCommissionDemo($db, $commission);
                    if ($demo !== null) $data['mcn_demo'] = $demo;
                }
            }
        }
    }

    $connection->rollback();
    $transaction = false;
    auth_out(0, 'ok', $data + ['window' => $window]);
} catch (Throwable $e) {
    if ($transaction) $connection->rollback();
    kwx_mcn_error($e, '机构资金查询');
}
