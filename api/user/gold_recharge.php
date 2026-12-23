<?php
declare(strict_types=1);
require_once __DIR__.'/../lib/kwx_guard.php';
if(($_SERVER['REQUEST_METHOD']??'')==='POST') kwxGuardStep($_COOKIE['session_token']??'');


require_once __DIR__ . '/../Database.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
ini_set('display_errors', '0');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

const GOLD_MAX = '9223372036854775807';
const GOLD_MIN_MAGNITUDE = '9223372036854775808';
const GOLD_UID_MAX = '2147483647';

class GoldRechargeError extends RuntimeException {}

function jsonOut(int $code, string $message, array $data = []): void
{
    echo json_encode([
        'code'    => $code,
        'success' => $code === 0,
        'message' => $message,
        'data'    => $data
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// 以十进制字符串处理 BIGINT，避免 PHP/JS 大整数转换为浮点数丢失精度。
function goldUnsigned($value): ?string
{
    if (!is_int($value) && !is_string($value)) {
        return null;
    }
    $value = (string)$value;
    if (strlen($value) > 64 || !preg_match('/\A[0-9]+\z/', $value)) {
        return null;
    }
    $digits = ltrim($value, '0');
    return $digits === '' ? '0' : $digits;
}

function goldCompare(string $a, string $b): int
{
    $lengthCompare = strlen($a) <=> strlen($b);
    return $lengthCompare !== 0 ? $lengthCompare : strcmp($a, $b);
}

function goldAdd(string $a, string $b): string
{
    $i = strlen($a) - 1;
    $j = strlen($b) - 1;
    $carry = 0;
    $result = '';
    while ($i >= 0 || $j >= 0 || $carry !== 0) {
        $sum = ($i >= 0 ? (int)$a[$i--] : 0) + ($j >= 0 ? (int)$b[$j--] : 0) + $carry;
        $result = (string)($sum % 10) . $result;
        $carry = intdiv($sum, 10);
    }
    return $result;
}

// 调用前已保证 a >= b。
function goldSubtract(string $a, string $b): string
{
    $i = strlen($a) - 1;
    $j = strlen($b) - 1;
    $borrow = 0;
    $result = '';
    while ($i >= 0) {
        $diff = (int)$a[$i--] - ($j >= 0 ? (int)$b[$j--] : 0) - $borrow;
        $borrow = $diff < 0 ? 1 : 0;
        $result = (string)($diff + 10 * $borrow) . $result;
    }
    return ltrim($result, '0') ?: '0';
}

function goldUid($value): ?string
{
    $uid = goldUnsigned($value);
    return $uid !== null && $uid !== '0' && goldCompare($uid, GOLD_UID_MAX) <= 0 ? $uid : null;
}

function goldRead(Database $db, string $sql, array $params): array
{
    $rows = $db->query($sql, $params);
    if (!is_array($rows)) {
        throw new RuntimeException('Gold recharge SELECT failed');
    }
    return $rows;
}

function goldResponse($uid, string $changeType, string $amount, string $before, string $after, $operatorId, string $bizNo): array
{
    return [
        'uid'            => (int)$uid,
        'change_type'    => $changeType,
        'change_amount'  => $amount,
        'balance_before' => $before,
        'balance_after'  => $after,
        'operator_id'    => $operatorId !== null ? (int)$operatorId : null,
        'biz_type'       => 'manual',
        'biz_no'         => $bizNo
    ];
}

// 只允许后台同源 POST。会话 cookie 仍遵循后台原有登录机制。
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    jsonOut(1, '仅支持 POST 请求');
}
$fetchSite = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? '';
if ($fetchSite === 'cross-site' || $fetchSite === 'same-site') {
    jsonOut(1001, '禁止跨站操作');
}
if (isset($_SERVER['HTTP_ORIGIN'])) {
    // 比较请求来源的主机与端口（兼容 HTTPS 终止于反向代理的部署）。
    $origin = parse_url($_SERVER['HTTP_ORIGIN']);
    $originHost = is_array($origin) ? ($origin['host'] ?? '') . (isset($origin['port']) ? ':' . $origin['port'] : '') : '';
    if ($originHost === '' || strcasecmp($originHost, $_SERVER['HTTP_HOST'] ?? '') !== 0) {
        jsonOut(1001, '禁止跨站操作');
    }
}
$sessionToken = $_COOKIE['session_token'] ?? null;
if (!is_string($sessionToken) || trim($sessionToken) === '' || strlen($sessionToken) > 255) {
    jsonOut(1001, '用户未登录或会话已过期');
}

$uid = goldUid($_POST['uid'] ?? null);
if ($uid === null) {
    jsonOut(1, '无效的用户ID');
}
$amountRaw = $_POST['amount'] ?? null;
if (!is_string($amountRaw) || strlen($amountRaw) > 64 || !preg_match('/\A[+-]?[0-9]+\z/', $amountRaw)) {
    jsonOut(1, '金币变动数量必须是整数，例如 100 或 -100');
}
$deduct = $amountRaw[0] === '-';
$magnitude = goldUnsigned(ltrim($amountRaw, '+-'));
if ($magnitude === '0') {
    jsonOut(1, '金币变动数量不能为 0');
}
if ($magnitude === null || goldCompare($magnitude, $deduct ? GOLD_MIN_MAGNITUDE : GOLD_MAX) > 0) {
    jsonOut(1, '金币变动数量超过可用范围');
}
$amount = ($deduct ? '-' : '') . $magnitude;
$changeType = $deduct ? 'admin_deduct' : 'admin_add';
$requestId = $_POST['request_id'] ?? null;
if ($requestId !== null && (!is_string($requestId) || !preg_match('/\A[A-Za-z0-9_-]{8,64}\z/', $requestId))) {
    jsonOut(1, '请求编号格式错误');
}

$connection = null;
$transaction = false;
try {
    $database = new Database();
    $connection = $database->getConnection();
    if (!$connection->set_charset('utf8mb4')) {
        throw new RuntimeException('Gold recharge charset setup failed');
    }

    // 与后台登录兼容；旧版库没有 session_expires 时按有效 token 校验。
    $expiresColumn = goldRead($database,
        'SELECT COLUMN_NAME FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1',
        ['admin_users', 'session_expires']);
    $authSql = 'SELECT id, uid, role_id FROM admin_users WHERE BINARY session_token = BINARY ?';
    if ($expiresColumn) {
        $authSql .= ' AND session_expires > NOW()';
    }
    $admins = goldRead($database, $authSql . ' LIMIT 2', [$sessionToken]);
    if (count($admins) !== 1) {
        jsonOut(1001, '用户未登录或会话已过期');
    }
    $adminUser = $admins[0];
    $adminAccountId = goldUid($adminUser['id'] ?? null);
    if ($adminAccountId === null || !in_array((int)($adminUser['role_id'] ?? 0), [1, 2], true)) {
        jsonOut(1001, '仅平台管理员可操作金币充值');
    }
    // 有真实绑定用户 UID 时使用 UID；否则记录实际管理员账号 ID，禁止伪造固定操作人。
    $operatorId = goldUid($adminUser['uid'] ?? null) ?? $adminAccountId;
    $bizNo = 'manual_gold_' . ($requestId !== null
        ? substr(hash('sha256', $adminAccountId . ':' . $uid . ':' . $requestId), 0, 48)
        : bin2hex(random_bytes(24)));

    if (!$connection->begin_transaction()) {
        throw new RuntimeException('Gold recharge begin failed');
    }
    $transaction = true;

    // 同一用户的充值/扣减及重复提交必须串行，避免余额覆盖、重复入账。
    $userRows = goldRead($database,
        'SELECT uid, gold_balance FROM users WHERE uid = ? LIMIT 1 FOR UPDATE', [$uid]);
    if (count($userRows) !== 1) {
        throw new GoldRechargeError('用户不存在');
    }

    // 兼容旧客户端不提供 request_id；新版客户端遇到网络异常可沿用原编号安全重试。
    if ($requestId !== null) {
        $oldRows = goldRead($database,
            "SELECT change_type, change_amount, balance_before, balance_after, operator_id
             FROM gold_balance_changes
             WHERE uid = ? AND biz_type = 'manual' AND biz_no = ? LIMIT 2 FOR UPDATE",
            [$uid, $bizNo]);
        if ($oldRows) {
            if (count($oldRows) !== 1 || (string)$oldRows[0]['change_amount'] !== $amount || $oldRows[0]['change_type'] !== $changeType) {
                throw new GoldRechargeError('请求编号已使用，请核对之前的金币变动记录');
            }
            $old = $oldRows[0];
            $data = goldResponse($uid, $changeType, $amount, (string)$old['balance_before'], (string)$old['balance_after'], $old['operator_id'], $bizNo);
            if (!$connection->commit()) {
                throw new RuntimeException('Gold recharge duplicate commit failed');
            }
            $transaction = false;
            jsonOut(0, '该笔金币变动已记录，请勿重复操作', $data);
        }
    }

    $rawBalance = $userRows[0]['gold_balance'];
    $beforeBalance = $rawBalance === null && !$deduct ? '0' : goldUnsigned($rawBalance);
    if ($beforeBalance === null || goldCompare($beforeBalance, GOLD_MAX) > 0) {
        throw new GoldRechargeError('用户金币余额异常，请先核对余额');
    }
    if ($deduct) {
        if (goldCompare($beforeBalance, $magnitude) < 0) {
            throw new GoldRechargeError('金币余额不足，扣减后不能小于 0');
        }
        $afterBalance = goldSubtract($beforeBalance, $magnitude);
        $remark = '后台金币扣减';
    } else {
        $afterBalance = goldAdd($beforeBalance, $magnitude);
        if (goldCompare($afterBalance, GOLD_MAX) > 0) {
            throw new GoldRechargeError('充值后金币余额超过可用范围');
        }
        $remark = '后台金币充值';
    }

    // last_login 在当前库具有 ON UPDATE 属性，显式保持原登录时间；不修改钱包、电池等字段。
    if ($database->query('UPDATE users SET gold_balance = ?, last_login = last_login WHERE uid = ?',
        [$afterBalance, $uid], true) !== 1) {
        throw new RuntimeException('Gold recharge balance update failed');
    }
    if ($database->query(
        "INSERT INTO gold_balance_changes
            (uid, change_type, change_amount, balance_before, balance_after, biz_type, biz_id, biz_no, remark, operator_id)
         VALUES (?, ?, ?, ?, ?, 'manual', NULL, ?, ?, ?)",
        [$uid, $changeType, $amount, $beforeBalance, $afterBalance, $bizNo, $remark, $operatorId], true) !== 1) {
        throw new RuntimeException('Gold recharge ledger insert failed');
    }
    if (!$connection->commit()) {
        throw new RuntimeException('Gold recharge commit failed');
    }
    $transaction = false;
    jsonOut(0, '金币变动成功', goldResponse($uid, $changeType, $amount, $beforeBalance, $afterBalance, $operatorId, $bizNo));
} catch (Throwable $e) {
    if ($transaction && $connection !== null) {
        try {
            $connection->rollback();
        } catch (Throwable $rollbackError) {
            error_log('[kwx-gold-recharge] rollback error: ' . $rollbackError->getMessage());
        }
    }
    if ($e instanceof GoldRechargeError) {
        jsonOut(1, $e->getMessage());
    }
    error_log('[kwx-gold-recharge] ' . $e->getMessage());
    jsonOut(500, '金币变动未能确认，请先核对金币变动记录后再试', ['uncertain' => true]);
}
