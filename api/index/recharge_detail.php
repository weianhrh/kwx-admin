<?php
declare(strict_types=1);

require_once __DIR__ . '/../auth/_common.php';
require_once __DIR__ . '/../lib/kwx_recharge_revenue.php';

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
date_default_timezone_set('Asia/Shanghai');

$token = $_COOKIE[AUTH_COOKIE] ?? '';
if (!is_string($token) || $token === '' || strlen($token) > 255) {
    http_response_code(401);
    exit('请先登录后台');
}

$database = new Database();
if (auth_has_column($database, 'admin_users', 'session_expires')) {
    $users = $database->query('SELECT role_id FROM admin_users WHERE session_token = ? AND BINARY session_token = BINARY ? AND session_expires > NOW() LIMIT 1', [$token, $token]);
} else {
    $users = $database->query('SELECT role_id FROM admin_users WHERE session_token = ? AND BINARY session_token = BINARY ? LIMIT 1', [$token, $token]);
}
$roleId = (int)($users[0]['role_id'] ?? 0);
if (!in_array($roleId, [1, 2], true)) {
    $database->close();
    http_response_code($roleId === 0 ? 401 : 403);
    exit('无权查看平台充值收益');
}

$period = $_GET['period'] ?? 'day';
if (!is_string($period) || !in_array($period, ['day', 'week', 'month'], true)) {
    $period = 'day';
}

// 历史趋势与工作台、最新支付记录共用相同成功订单和人民币实付金额。
// 保留原版最近 30 个有充值日 / 最近 12 个有充值周、月的显示口径。
switch ($period) {
    case 'week':
        $labelExpr = 'YEARWEEK(t.sort_time, 3)';
        $limit = 12;
        break;
    case 'month':
        $labelExpr = "DATE_FORMAT(t.sort_time, '%Y-%m')";
        $limit = 12;
        break;
    case 'day':
    default:
        $labelExpr = 'DATE(t.sort_time)';
        $limit = 30;
        break;
}

$data = [];
$queryFailed = false;
try {
    [$unionSql, $unionParams] = kwx_recharge_union_sql(null, null);
    $sql = "
        SELECT
            {$labelExpr} AS label,
            COALESCE(ROUND(SUM(t.payer_total_num), 2), 0) AS total,
            COALESCE(ROUND(SUM(CASE WHEN t.recharge_type = '电池' THEN t.payer_total_num ELSE 0 END), 2), 0) AS battery,
            COALESCE(ROUND(SUM(CASE WHEN t.recharge_type = '金币' THEN t.payer_total_num ELSE 0 END), 2), 0) AS gold,
            COUNT(CASE WHEN t.payer_total_num IS NULL THEN 1 END) AS excluded_count
        FROM ({$unionSql}) t
        WHERE t.sort_time IS NOT NULL
        GROUP BY label
        ORDER BY label DESC
        LIMIT {$limit}
    ";
    $result = $database->query($sql, $unionParams);
    if (!is_array($result)) {
        throw new RuntimeException('充值收益查询失败');
    }
    $data = $result;
} catch (Throwable $e) {
    $queryFailed = true;
    error_log('[recharge_detail] ' . $e->getMessage());
}
$database->close();
?>

<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <title>平台充值收益统计</title>
    <style>
        body {
            font-family: Arial, sans-serif;
            padding: 20px;
            background: #f9f9f9;
            margin: 0;
        }
        h2 {
            margin-bottom: 20px;
            font-size: 20px;
            word-break: break-word;
            text-align: center;
        }
        .desc {
            max-width: 760px;
            margin: -8px auto 18px;
            color: #666;
            font-size: 13px;
            line-height: 1.7;
            text-align: center;
        }
        .toolbar {
            margin-bottom: 20px;
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            justify-content: center;
        }
        .toolbar button {
            padding: 8px 12px;
            border: none;
            border-radius: 6px;
            background: #0f8f8c;
            color: #fff;
            cursor: pointer;
            font-size: 14px;
        }
        .toolbar button.active {
            background: #0f8f8c;
        }
        .card-container {
            display: flex;
            flex-wrap: wrap;
            gap: 15px;
            justify-content: center;
        }
        .card {
            background: #fff;
            border-radius: 8px;
            padding: 15px 20px;
            box-shadow: 0 2px 6px rgba(0,0,0,0.1);
            width: 180px;
            text-align: center;
        }
        .card-link {
            display: block;
            text-decoration: none;
            color: inherit;
            cursor: pointer;
            transition: all .2s ease;
        }
        
        .card-link:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 14px rgba(0,0,0,0.16);
        }
        .card-label {
            font-size: 14px;
            color: #666;
            margin-bottom: 8px;
        }
        .card-value {
            font-size: 18px;
            color: #333;
            font-weight: bold;
        }
        .card-breakdown {
            display: flex;
            justify-content: space-between;
            gap: 8px;
            margin-top: 10px;
            font-size: 12px;
            color: #666;
            white-space: nowrap;
        }
        .card-breakdown + .card-breakdown {
            margin-top: 6px;
        }
        .card-breakdown span:last-child {
            color: #333;
            font-weight: 600;
        }
        .card-warning {
            margin-top: 8px;
            color: #a66314;
            font-size: 12px;
            text-align: left;
        }
        .empty {
            width: 100%;
            max-width: 520px;
            margin: 20px auto;
            padding: 22px;
            color: #777;
            background: #fff;
            border-radius: 8px;
            text-align: center;
            box-shadow: 0 2px 6px rgba(0,0,0,0.08);
        }
    </style>
</head>
<body>
    <h2>平台充值收益统计</h2>
    <div class="desc">仅统计支付成功且可核实的人民币金额（含电池、正式金币充值）；电池及旧充值按创建时间，苹果按购买时间，安卓金币按支付时间（缺失时使用创建时间）。沙盒、待支付及已退款订单不计收益；非人民币或实付/环境无法核实的订单列为未计。</div>

    <div class="toolbar">
        <button onclick="changePeriod('day')" class="<?= $period == 'day' ? 'active' : '' ?>">按天</button>
        <button onclick="changePeriod('week')" class="<?= $period == 'week' ? 'active' : '' ?>">按周</button>
        <button onclick="changePeriod('month')" class="<?= $period == 'month' ? 'active' : '' ?>">按月</button>
    </div>

    <div class="card-container">
<?php if ($queryFailed): ?>
        <div class="empty">收益查询失败，当前金额暂不可用。请稍后重试。</div>
<?php elseif (empty($data)): ?>
        <div class="empty">暂无充值收益数据</div>
<?php endif; ?>
<?php foreach ($data as $row): ?>
<?php
    $label = (string)$row['label'];
    if ($period === 'week') {
        // ISO 周，例如 202624：2026 年第 24 周。
        $year = (int)substr($label, 0, 4);
        $week = (int)substr($label, 4, 2);
        $start = new DateTimeImmutable('today');
        $start = $start->setISODate($year, $week);
        $showEnd = $start->modify('+6 days');
        $label = $start->format('m月d日') . ' ~ ' . $showEnd->format('m月d日');
    } elseif ($period === 'month') {
        $start = DateTimeImmutable::createFromFormat('!Y-m-d', $label . '-01');
        if ($start !== false) {
            $label = $start->format('Y年m月');
        }
    } else {
        $start = DateTimeImmutable::createFromFormat('!Y-m-d', $label);
        if ($start !== false) {
            $label = $start->format('m月d日');
        }
    }
?>
        <div class="card">
            <div class="card-label"><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></div>
            <div class="card-value"><?= number_format((float)$row['total'], 2, '.', '') ?> 元</div>
            <div class="card-breakdown"><span>电池收入</span><span><?= number_format((float)$row['battery'], 2, '.', '') ?> 元</span></div>
            <div class="card-breakdown"><span>金币收入</span><span><?= number_format((float)$row['gold'], 2, '.', '') ?> 元</span></div>
            <?php if ((int)$row['excluded_count'] > 0): ?>
                <div class="card-warning"><?= (int)$row['excluded_count'] ?> 笔金额未计入</div>
            <?php endif; ?>
        </div>
<?php endforeach; ?>
    </div>

    <script>
        function changePeriod(period) {
            window.location.href = `recharge_detail.php?period=${period}`;
        }
    </script>
</body>
</html>
