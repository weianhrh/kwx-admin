<?php
declare(strict_types=1);

require_once __DIR__ . '/../auth/_common.php';

auth_json_headers();

function kwx_mcn_read(Database $db, string $sql, array $params = []): array
{
    $result = $db->query($sql, $params);
    if ($result === false) throw new RuntimeException('读取机构数据失败');
    return $result;
}

function kwx_mcn_write(Database $db, string $sql, array $params = []): int
{
    $result = $db->query($sql, $params, true);
    if ($result === false) throw new RuntimeException('保存机构数据失败');
    return (int)$result;
}

function kwx_mcn_positive_id($value): int
{
    if (!is_int($value) && !is_string($value)) return 0;
    return (int)filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
}

function kwx_mcn_admin(Database $db): void
{
    $token = $_COOKIE[AUTH_COOKIE] ?? '';
    if (!is_string($token) || $token === '') throw new DomainException('请先登录', 1001);

    $expires = auth_has_column($db, 'admin_users', 'session_expires') ? ' AND session_expires > NOW()' : '';
    $rows = kwx_mcn_read($db, 'SELECT role_id FROM admin_users WHERE session_token = ?' . $expires . ' LIMIT 1', [$token]);
    if (!$rows) throw new DomainException('登录已过期，请重新登录', 1001);
    if (!venue_scope_is_platform_admin($rows[0])) throw new DomainException('仅平台管理员可访问', 403);
    if (!venue_scope_has_table($db, 'mcn_organizations') || !venue_scope_has_table($db, 'admin_user_venues')) {
        throw new DomainException('请先执行 KWX MCN 机构安装 SQL', 503);
    }
}

function kwx_mcn_error(Throwable $e, string $operation): void
{
    if ($e instanceof DomainException) auth_out((int)$e->getCode(), $e->getMessage());
    error_log('[KWX MCN] ' . $operation . ': ' . $e->getMessage());
    auth_out(500, $operation . '失败，请稍后重试');
}
