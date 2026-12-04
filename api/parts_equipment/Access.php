<?php
declare(strict_types=1);

require_once __DIR__ . '/Error.php';

function partsHeaders(): void
{
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
}

function partsConnection(): mysqli
{
    require_once dirname(__DIR__) . '/Database.php';
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $connection = (new Database())->getConnection();
    $connection->set_charset('utf8mb4');
    return $connection;
}

function partsStatement(mysqli $connection, string $sql, string $types = '', array $parameters = []): mysqli_stmt
{
    $statement = $connection->prepare($sql);
    if ($types !== '') {
        $statement->bind_param($types, ...$parameters);
    }
    $statement->execute();
    return $statement;
}

function partsRows(mysqli $connection, string $sql, string $types = '', array $parameters = []): array
{
    $statement = partsStatement($connection, $sql, $types, $parameters);
    try {
        return $statement->get_result()->fetch_all(MYSQLI_ASSOC);
    } finally {
        $statement->close();
    }
}

function partsAccount(mysqli $connection): array
{
    $token = $_COOKIE['session_token'] ?? '';
    if (!is_string($token) || $token === '') {
        throw new PartsEquipmentError('请先登录酷玩星后台。', 401);
    }
    $expiry = partsRows($connection,
        "SELECT 1 FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admin_users' AND COLUMN_NAME = 'session_expires' LIMIT 1"
    );
    $account = partsRows(
        $connection,
        'SELECT id, role_id FROM admin_users WHERE session_token = ?' . ($expiry ? ' AND session_expires > NOW()' : '') . ' LIMIT 1',
        's',
        [$token]
    )[0] ?? null;
    if (!$account) {
        throw new PartsEquipmentError('酷玩星登录已失效，请重新登录。', 401);
    }
    if (!in_array((int)$account['role_id'], [1, 2], true)) {
        throw new PartsEquipmentError('当前账号没有配件与设备管理权限。', 403);
    }
    $accountId = (int)$account['id'];
    return [
        'id' => $accountId,
        'displayName' => '统计管理员（ID ' . $accountId . '）',
        'canWrite' => true,
        'originPlatform' => 'KWX',
    ];
}

function partsCsrf(array $account, bool $allowCreate): string
{
    if (!session_start()) {
        throw new PartsEquipmentError('会话暂时不可用，请刷新后再试。', 503);
    }
    try {
        $stored = $_SESSION['rc_parts_equipment_csrf'] ?? [];
        if (($stored['id'] ?? 0) !== $account['id'] || empty($stored['token'])) {
            if (!$allowCreate) {
                throw new PartsEquipmentError('请刷新后重新提交。', 403);
            }
            $stored = ['id' => $account['id'], 'token' => bin2hex(random_bytes(32))];
            $_SESSION['rc_parts_equipment_csrf'] = $stored;
        }
        return $stored['token'];
    } finally {
        session_write_close();
    }
}
