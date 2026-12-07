<?php
declare(strict_types=1);

require_once __DIR__ . '/venue_scope.php';

const KWX_MCN_VENUE_COOKIE = 'kwx_mcn_work_venue';

function kwx_mcn_find_organization(Database $db, int $accountId): ?array
{
    if ($accountId <= 0 || !venue_scope_has_table($db, 'mcn_organizations')) return null;
    $rows = $db->query(
        'SELECT id, admin_user_id, mcn_name, status FROM mcn_organizations WHERE admin_user_id = ? LIMIT 1',
        [$accountId]
    );
    if ($rows === false) throw new RuntimeException('读取MCN机构失败');
    return $rows[0] ?? null;
}

function kwx_mcn_bound_venues(Database $db, int $accountId): array
{
    $rows = $db->query(
        'SELECT v.id, v.venue_name, v.image_url, v.venue_status, m.is_primary
         FROM admin_user_venues m INNER JOIN venues v ON v.id = m.venue_id
         WHERE m.admin_user_id = ? ORDER BY m.is_primary DESC, v.id',
        [$accountId]
    );
    if ($rows === false) throw new RuntimeException('读取MCN机构场地失败');
    return $rows;
}

function kwx_mcn_user_context(Database $db, array $user): ?array
{
    if ((int)($user['role_id'] ?? 0) !== 3) return $user;
    $organization = kwx_mcn_find_organization($db, (int)($user['id'] ?? 0));
    if (!$organization) return $user;
    if ((int)$organization['status'] !== 1) return null;

    $venues = kwx_mcn_bound_venues($db, (int)$user['id']);
    if (!$venues) return null;
    $byId = [];
    foreach ($venues as $venue) $byId[(int)$venue['id']] = $venue;
    $primary = (int)$venues[0]['id'];
    $legacy = (int)($user['venue_id'] ?? 0);
    if ((int)$venues[0]['is_primary'] !== 1 && isset($byId[$legacy])) $primary = $legacy;

    $active = $primary;
    $cookie = $_COOKIE[KWX_MCN_VENUE_COOKIE] ?? '';
    if (is_string($cookie) && preg_match('/^(\d+):(\d+)$/D', $cookie, $match)
        && (int)$match[1] === (int)$organization['id'] && isset($byId[(int)$match[2]])) {
        $active = (int)$match[2];
    }
    foreach ($venues as &$venue) $venue['is_primary'] = (int)$venue['id'] === $primary ? 1 : 0;
    unset($venue);

    $user['account_type'] = 'mcn';
    $user['mcn_id'] = (int)$organization['id'];
    $user['mcn_name'] = (string)$organization['mcn_name'];
    $user['mcn_venues'] = $venues;
    $user['default_venue_id'] = $primary;
    $user['venue_id'] = $active;
    $user['venue_name'] = $byId[$active]['venue_name'];
    return $user;
}

function kwx_mcn_set_work_venue(int $organizationId, int $venueId): void
{
    setcookie(KWX_MCN_VENUE_COOKIE, $organizationId . ':' . $venueId, [
        'path' => '/',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}
