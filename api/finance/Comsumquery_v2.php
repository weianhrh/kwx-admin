<?php
// api/finance/Comsumquery_v2.php
require_once __DIR__ . '/../Database.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    exit;
}

function json_response($code, $msg, $data = []) {
    echo json_encode([
        'code' => $code,
        'msg'  => $msg,
        'data' => $data
    ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

// 仅读取标量参数，避免数组输入导致 PHP trim()/intval() 异常。
function query_arg(string $key, string $default = ''): string {
    $value = $_GET[$key] ?? $default;
    if (!is_string($value) && !is_int($value)) {
        json_response(1002, '参数格式错误：' . $key, []);
    }
    return trim((string)$value);
}

// 日期保留原来的日期及日期时间输入方式；不将非法日期误转成 1970 年。
function fixDate(string $date, bool $isEnd = false): string {
    if ($date === '') return '';
    if (!preg_match('/^(\d{4})[-\/](\d{1,2})[-\/](\d{1,2})(?:[ T](\d{1,2}):(\d{2})(?::(\d{2}))?)?$/D', $date, $m)) {
        json_response(1002, '日期格式错误，请输入有效日期', []);
    }
    $year = (int)$m[1]; $month = (int)$m[2]; $day = (int)$m[3];
    $hasTime = isset($m[4]) && $m[4] !== '';
    $hour = $hasTime ? (int)$m[4] : ($isEnd ? 23 : 0);
    $minute = $hasTime ? (int)$m[5] : ($isEnd ? 59 : 0);
    $second = $hasTime ? (int)($m[6] ?? 0) : ($isEnd ? 59 : 0);
    if ($year < 1000 || !checkdate($month, $day, $year) || $hour > 23 || $minute > 59 || $second > 59) {
        json_response(1002, '日期格式错误，请输入有效日期', []);
    }
    return sprintf('%04d-%02d-%02d %02d:%02d:%02d', $year, $month, $day, $hour, $minute, $second);
}

// UID 按十进制字符串校验，避免转换为 PHP int 时截断 bigint unsigned。
function valid_uid(string $uid): bool {
    if (!preg_match('/^[0-9]+$/D', $uid)) return false;
    $digits = ltrim($uid, '0');
    $max = '18446744073709551615';
    return $digits !== '' && (strlen($digits) < strlen($max) ||
        (strlen($digits) === strlen($max) && strcmp($digits, $max) <= 0));
}

// 各类型仅多查询一条用于判断是否超过返回上限，不增加实际返回记录数量。
function query_ledger_rows($mysqli, string $sql, string $types, array $params, string $kind, int $limit, array &$hasMore): array {
    $stmt = null;
    try {
        $stmt = $mysqli->prepare($sql);
        if (!$stmt || !$stmt->bind_param($types, ...$params) || !$stmt->execute()) {
            throw new RuntimeException('prepare/bind/execute failed');
        }
        $res = $stmt->get_result();
        if (!$res) throw new RuntimeException('get_result failed');
        $rows = [];
        while ($row = $res->fetch_assoc()) {
            if (count($rows) >= $limit) {
                $hasMore[$kind] = true;
                break;
            }
            $rows[] = $row;
        }
        return $rows;
    } catch (Throwable $e) {
        error_log('Comsumquery_v2 ' . $kind . ': ' . $e->getMessage());
        json_response(500, '查询流水记录失败，请稍后重试', []);
    } finally {
        if ($stmt) $stmt->close();
    }
}

// 1) 登录态
$session_token = $_COOKIE['session_token'] ?? null;
if (!is_string($session_token) || $session_token === '' || strlen($session_token) > 255) {
    json_response(1001, '用户未登录或会话已过期', []);
}
try {
    $database = new Database();
    $mysqli = $database->getConnection();
    if (!$mysqli) json_response(500, '数据库连接失败', []);
    $user = $database->getUserBySessionToken($session_token);
} catch (Throwable $e) {
    error_log('Comsumquery_v2 auth: ' . $e->getMessage());
    json_response(500, '查询登录状态失败，请稍后重试', []);
}
if (!$user || !isset($user['role_id']) || (isset($user['session_token']) && !hash_equals((string)$user['session_token'], $session_token))) {
    json_response(1001, '用户未登录或无权访问', []);
}

$role_id   = (int)$user['role_id'];
$myVenueId = isset($user['venue_id']) ? (int)$user['venue_id'] : 0;
require_once __DIR__.'/../lib/venue_access_check.php';
$kwxActor=kwxOperator($database);
if (!venue_scope_is_platform_admin($kwxActor)) kwxRequireSite($database,$kwxActor,$kwxActor['venue_id']??0);
$canViewGold = in_array($role_id, [1, 2], true);

// 前端可在未输入 UID 时查询权限；金币流水数据仍在服务端独立校验权限。
if (query_arg('capabilities') === '1') {
    json_response(200, '查询成功', ['can_view_gold' => $canViewGold]);
}

// 2) 入参
$user_id    = query_arg('user_id');     // balance_changes / gold_balance_changes / user_gift_backpack_changes 用
$user_uid   = query_arg('user_uid');    // energy_changes 用（兼容）
$start_date = query_arg('start_date');
$end_date   = query_arg('end_date');

$change_type           = query_arg('change_type');
$gold_change_type      = query_arg('gold_change_type');
$backpack_change_type  = query_arg('backpack_change_type');
$mode                  = query_arg('mode', 'all');
$limitRaw              = query_arg('limit', '200');
$limit                 = preg_match('/^[0-9]+$/D', $limitRaw) ? (int)$limitRaw : 200;

$allowedModes = ['all', 'money', 'energy', 'gold', 'backpack'];
if (!in_array($mode, $allowedModes, true)) $mode = 'all';
if (!$canViewGold && !in_array($mode,['all','energy'],true)) json_response(403,'仅可查询本场地能量流水',[]);
if (!$canViewGold) $mode='energy';
if ($mode === 'gold' && !$canViewGold) {
    json_response(403, '无权查看金币变动记录', ['can_view_gold' => false]);
}
if ($limit <= 0 || $limit > 10000) $limit = 200;
$hasMore = ['money' => false, 'energy' => false, 'gold' => false, 'backpack' => false];

$start_date = fixDate($start_date, false);
$end_date = fixDate($end_date, true);
if ($start_date !== '' && $end_date !== '' && strcmp($start_date, $end_date) > 0) {
    json_response(1002, '开始时间不能晚于结束时间', []);
}

// user_id / user_uid 互相兼容
if ($user_uid === '' && $user_id !== '') $user_uid = $user_id;
if ($user_id === '' && $user_uid !== '') $user_id = $user_uid;
if ($user_id === '' || $user_uid === '') json_response(1002, '用户 ID 不能为空', []);
if (!valid_uid($user_id) || !valid_uid($user_uid)) json_response(1002, '无效的用户 ID', []);

// 3) 查询 money（balance_changes）
$money = [];
if ($mode === 'all' || $mode === 'money') {
    $sql = "SELECT id, user_id, change_amount, balance_before, balance_after, change_type, description, payment_channel, created_at
            FROM balance_changes
            WHERE user_id = ? ";
    $types = "s";
    $params = [$user_id];

    if ($change_type !== '') {
        $sql .= " AND change_type = ? ";
        $types .= "s";
        $params[] = $change_type;
    }

    if ($start_date) {
        $sql .= " AND created_at >= ? ";
        $types .= "s";
        $params[] = $start_date;
    }

    if ($end_date) {
        $sql .= " AND created_at <= ? ";
        $types .= "s";
        $params[] = $end_date;
    }

    $sql .= " ORDER BY created_at DESC, id DESC LIMIT ? ";
    $types .= "i";
    $params[] = $limit + 1;

    foreach (query_ledger_rows($mysqli, $sql, $types, $params, 'money', $limit, $hasMore) as $row) {
        $money[] = [
            'kind'       => 'money',
            'id'         => (int)$row['id'],
            'user_id'    => (string)$row['user_id'],
            'amount'     => (float)$row['change_amount'],
            'before'     => (float)$row['balance_before'],
            'after'      => (float)$row['balance_after'],
            'type'       => (string)$row['change_type'],
            'desc'       => (string)($row['description'] ?? ''),
            'channel'    => (string)($row['payment_channel'] ?? ''),
            'created_at' => (string)$row['created_at'],
        ];
    }
}

// 4) 查询 energy（energy_changes）
$energy = [];
if ($mode === 'all' || $mode === 'energy') {
    $sql = "SELECT id, user_uid, venue_id, energy_change, balance_before_change, balance_after_change, reason, created_at
            FROM energy_changes
            WHERE user_uid = ? ";
    $types = "s";
    $params = [$user_uid];

    // 非平台管理员：限制场地
    if (!in_array($role_id, [1, 2], true) && $myVenueId > 0) {
        $sql .= " AND venue_id = ? ";
        $types .= "i";
        $params[] = $myVenueId;
    }

    if ($start_date) {
        $sql .= " AND created_at >= ? ";
        $types .= "s";
        $params[] = $start_date;
    }

    if ($end_date) {
        $sql .= " AND created_at <= ? ";
        $types .= "s";
        $params[] = $end_date;
    }

    $sql .= " ORDER BY created_at DESC, id DESC LIMIT ? ";
    $types .= "i";
    $params[] = $limit + 1;

    foreach (query_ledger_rows($mysqli, $sql, $types, $params, 'energy', $limit, $hasMore) as $row) {
        $energy[] = [
            'kind'       => 'energy',
            'id'         => (int)$row['id'],
            'user_uid'   => (string)$row['user_uid'],
            'venue_id'   => (int)$row['venue_id'],
            'amount'     => (float)$row['energy_change'],
            'before'     => (float)$row['balance_before_change'],
            'after'      => (float)$row['balance_after_change'],
            'reason'     => (string)($row['reason'] ?? ''),
            'created_at' => (string)$row['created_at'],
        ];
    }
}

// 5) 查询 gold（gold_balance_changes）
$gold = [];
if ($canViewGold && ($mode === 'all' || $mode === 'gold')) {
    $sql = "SELECT id, uid, change_type, change_amount, balance_before, balance_after, biz_type, biz_id, biz_no, remark, operator_id, created_at
            FROM gold_balance_changes
            WHERE uid = CAST(? AS UNSIGNED) ";
    $types = "s";
    $params = [$user_id];

    if ($gold_change_type !== '') {
        $sql .= " AND change_type = ? ";
        $types .= "s";
        $params[] = $gold_change_type;
    }

    if ($start_date) {
        $sql .= " AND created_at >= ? ";
        $types .= "s";
        $params[] = $start_date;
    }

    if ($end_date) {
        $sql .= " AND created_at <= ? ";
        $types .= "s";
        $params[] = $end_date;
    }

    $sql .= " ORDER BY created_at DESC, id DESC LIMIT ? ";
    $types .= "i";
    $params[] = $limit + 1;

    foreach (query_ledger_rows($mysqli, $sql, $types, $params, 'gold', $limit, $hasMore) as $row) {
        $gold[] = [
            'kind'        => 'gold',
            'id'          => (string)$row['id'],
            'uid'         => (string)$row['uid'],
            'amount'      => (string)$row['change_amount'],
            'before'      => (string)$row['balance_before'],
            'after'       => (string)$row['balance_after'],
            'type'        => (string)$row['change_type'],
            'biz_type'    => (string)($row['biz_type'] ?? ''),
            'biz_id'      => isset($row['biz_id']) ? ($row['biz_id'] === null ? null : (string)$row['biz_id']) : null,
            'biz_no'      => (string)($row['biz_no'] ?? ''),
            'remark'      => (string)($row['remark'] ?? ''),
            'operator_id' => isset($row['operator_id']) ? ($row['operator_id'] === null ? null : (string)$row['operator_id']) : null,
            'created_at'  => (string)$row['created_at'],
        ];
    }
}

// 6) 查询 礼物背包变动（user_gift_backpack_changes）
$backpack = [];
if ($mode === 'all' || $mode === 'backpack') {
    $sql = "SELECT id, uid, backpack_id, related_order_id, gift_id, gift_name, change_quantity,
                   balance_before_change, balance_after_change, change_type, reason, operator_id, created_at
            FROM user_gift_backpack_changes
            WHERE uid = ? ";
    $types = "s";
    $params = [$user_id];

    $backpackTypeAliasMap = [
        'obtain'       => '获取',
        'use'          => '使用',
        'expire'       => '过期',
        'delete'       => '删除',
        'admin_add'    => '后台增加',
        'admin_deduct' => '后台扣减',
    ];

    if ($backpack_change_type !== '') {
        $sql .= " AND (change_type = ? ";
        $types .= "s";
        $params[] = $backpack_change_type;

        if (isset($backpackTypeAliasMap[$backpack_change_type])) {
            $sql .= " OR change_type = ? ";
            $types .= "s";
            $params[] = $backpackTypeAliasMap[$backpack_change_type];
        }

        $sql .= ") ";
    }

    if ($start_date) {
        $sql .= " AND created_at >= ? ";
        $types .= "s";
        $params[] = $start_date;
    }

    if ($end_date) {
        $sql .= " AND created_at <= ? ";
        $types .= "s";
        $params[] = $end_date;
    }

    $sql .= " ORDER BY created_at DESC, id DESC LIMIT ? ";
    $types .= "i";
    $params[] = $limit + 1;

    foreach (query_ledger_rows($mysqli, $sql, $types, $params, 'backpack', $limit, $hasMore) as $row) {
        $backpack[] = [
            'kind'             => 'backpack',
            'id'               => (int)$row['id'],
            'uid'              => (string)$row['uid'],
            'backpack_id'      => isset($row['backpack_id']) ? ($row['backpack_id'] === null ? null : (int)$row['backpack_id']) : null,
            'related_order_id' => (string)($row['related_order_id'] ?? ''),
            'gift_id'          => (int)$row['gift_id'],
            'gift_name'        => (string)($row['gift_name'] ?? ''),
            'change_quantity'  => (int)$row['change_quantity'],
            'before'           => (int)$row['balance_before_change'],
            'after'            => (int)$row['balance_after_change'],
            'type'             => (string)($row['change_type'] ?? ''),
            'reason'           => (string)($row['reason'] ?? ''),
            'operator_id'      => isset($row['operator_id']) ? ($row['operator_id'] === null ? null : (int)$row['operator_id']) : null,
            'created_at'       => (string)$row['created_at'],
        ];
    }
}

// 7) 合并排序
$merged = array_merge($money, $energy, $gold, $backpack);
usort($merged, function ($a, $b) {
    $date = strcmp($b['created_at'], $a['created_at']);
    if ($date !== 0) return $date;
    // 不同表的 ID 不能直接比较，先按类型保持原顺序，再在同表内精确比较 ID。
    $kindOrder = ['money' => 0, 'energy' => 1, 'gold' => 2, 'backpack' => 3];
    $kind = $kindOrder[$a['kind']] <=> $kindOrder[$b['kind']];
    if ($kind !== 0) return $kind;
    $left = ltrim((string)$a['id'], '0');
    $right = ltrim((string)$b['id'], '0');
    return (strlen($right) <=> strlen($left)) ?: strcmp($right, $left);
});

json_response(200, '查询成功', [
    'mode'     => $mode,
    'can_view_gold' => $canViewGold,
    'limit' => $limit,
    'returned_counts' => ['money' => count($money), 'energy' => count($energy), 'gold' => count($gold), 'backpack' => count($backpack)],
    'has_more' => $hasMore,
    'money'    => $money,
    'energy'   => $energy,
    'gold'     => $gold,
    'backpack' => $backpack,
    'merged'   => $merged,
]);