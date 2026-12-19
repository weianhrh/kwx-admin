<?php
// 最新支付记录：与工作台平台收益、充值收益明细共用成功充值订单口径。
declare(strict_types=1);

require_once __DIR__ . '/../auth/_common.php';
require_once __DIR__ . '/../lib/kwx_recharge_revenue.php';

auth_json_headers();
auth_handle_options();
date_default_timezone_set('Asia/Shanghai');

// 保持旧接口的结束时间（含该秒），另外允许日期、分钟输入。
function recharge_orders_time($value, bool $isEnd = false)
{
    if (!is_string($value)) {
        return false;
    }

    $value = trim($value);
    if ($value === '') {
        return null;
    }

    if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
        $value .= $isEnd ? ' 23:59:59' : ' 00:00:00';
    } elseif (preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}$/D', $value)) {
        $value .= $isEnd ? ':59' : ':00';
    }

    $value = str_replace('T', ' ', $value);
    $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value);
    if (!$date || $date->format('Y-m-d H:i:s') !== $value || (int)$date->format('Y') < 1000) {
        return false;
    }

    return $value;
}

$token = $_COOKIE[AUTH_COOKIE] ?? '';
if (!is_string($token) || $token === '' || strlen($token) > 255) {
    auth_out(1001, '用户未登录或会话已过期');
}

try {
    $db = new Database();

    // 该菜单只在平台管理员工作台出现，接口也限制角色，防止直接访问全平台支付流水。
    if (auth_has_column($db, 'admin_users', 'session_expires')) {
        $users = $db->query('SELECT role_id FROM admin_users WHERE session_token = ? AND BINARY session_token = BINARY ? AND session_expires > NOW() LIMIT 1', [$token, $token]);
    } else {
        $users = $db->query('SELECT role_id FROM admin_users WHERE session_token = ? AND BINARY session_token = BINARY ? LIMIT 1', [$token, $token]);
    }

    $roleId = (int)($users[0]['role_id'] ?? 0);
    if (!$roleId) {
        auth_out(1001, '用户未登录或会话已过期');
    }
    if (!in_array($roleId, [1, 2], true)) {
        auth_out(403, '仅平台管理员可查看最新支付记录');
    }

    // ===== 时间：对外保持包含结束时间，对内统一换算成左闭右开区间 =====
    $todayStart = new DateTimeImmutable('today');
    $tomorrowStart = $todayStart->modify('+1 day');
    $today_start = $todayStart->format('Y-m-d H:i:s');
    $today_end = $tomorrowStart->format('Y-m-d H:i:s');

    $start_time = recharge_orders_time($_GET['start_time'] ?? '', false);
    $end_time = recharge_orders_time($_GET['end_time'] ?? '', true);
    if ($start_time === false || $end_time === false) {
        auth_out(400, '开始或结束时间格式错误');
    }

    if ($start_time === null && $end_time === null) {
        $start_time = $today_start;
        $end_time = $tomorrowStart->modify('-1 second')->format('Y-m-d H:i:s');
    } elseif ($start_time === null) {
        $start_time = substr($end_time, 0, 10) . ' 00:00:00';
    } elseif ($end_time === null) {
        $end_time = substr($start_time, 0, 10) . ' 23:59:59';
    }

    if ($start_time > $end_time) {
        auth_out(400, '开始时间不能大于结束时间');
    }
    $end_exclusive = (new DateTimeImmutable($end_time))->modify('+1 second')->format('Y-m-d H:i:s');
    if (strlen($end_exclusive) !== 19) {
        auth_out(400, '结束时间超出支持范围');
    }

    // ===== 充值类型及支付渠道 =====
    $type = $_GET['recharge_type'] ?? 'all';
    $channel = $_GET['payment_channel'] ?? 'all';

    if (!in_array($type, ['all', 'battery', 'gold'], true)) {
        auth_out(400, '不支持的充值类型');
    }
    if (!in_array($channel, ['all', '微信', '支付宝', '拉卡拉微信', '苹果IAP'], true)) {
        auth_out(400, '不支持的支付渠道（沙盒测试不计入实际支付）');
    }

    // ===== 筛选区间统计、今日累计（不随筛选改变） =====
    $range = kwx_recharge_totals($db, $start_time, $end_exclusive, $type, $channel);
    $today = ($start_time === $today_start && $end_exclusive === $today_end
        && $type === 'all' && $channel === 'all')
        ? $range
        : kwx_recharge_totals($db, $today_start, $today_end, 'all', 'all');

    // 仅使用服务器计算的整数分页值，不拼接外部输入。
    $page = max(1, (int)($_GET['page'] ?? 1));
    $page_size = (int)($_GET['page_size'] ?? 30);
    if ($page_size <= 0) {
        $page_size = 10;
    }
    $page_size = min(200, $page_size);
    $total = (int)$range['count'];
    $total_pages = max(1, (int)ceil($total / $page_size));
    $page = min($page, $total_pages);
    $offset = ($page - 1) * $page_size;

    // ===== 跨充值类型统一时间排序、稳定分页 =====
    [$unionSql, $params] = kwx_recharge_union_sql($start_time, $end_exclusive, $type, $channel);
    $listSql = "
        SELECT t.row_key, t.id, t.uid, t.order_number, t.product_name, t.value,
               t.payer_total, t.currency, t.amount_note, t.payment_channel, t.status,
               t.created_at, t.paid_at, t.recharge_type
        FROM ({$unionSql}) t
        ORDER BY t.sort_time DESC, t.id DESC, t.row_key DESC
        LIMIT {$page_size} OFFSET {$offset}
    ";
    $rows = $db->query($listSql, $params);
    if ($rows === false) {
        throw new RuntimeException('查询充值流水失败');
    }
    foreach ($rows as &$row) {
        // 订单和用户标识不参与数值计算，避免 bigint 在 JavaScript 中丢失精度。
        $row['id'] = (string)$row['id'];
        $row['uid'] = (string)$row['uid'];
        $row['order_number'] = (string)$row['order_number'];
    }
    unset($row);

    $db->close();

    auth_out(0, 'ok', [
        'start_time' => $start_time,
        'end_time' => $end_time,
        'page' => $page,
        'page_size' => $page_size,
        'total' => $total,
        'total_pages' => $total_pages,
        'recharge_type' => $type,
        'payment_channel' => $channel,
        'rows' => $rows,
        'range_sum' => $range['total'],
        'range_excluded_count' => (int)$range['excluded_count'],
        'today_sum' => $today['total'],
        'today_gold_sum' => $today['gold'],
        'today_excluded_count' => (int)$today['excluded_count'],
    ]);
} catch (Throwable $e) {
    error_log('[recharge_orders_api] ' . $e->getMessage());
    auth_out(500, '充值统计或流水查询失败，请稍后重试');
}
