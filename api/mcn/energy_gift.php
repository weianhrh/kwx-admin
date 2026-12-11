<?php
declare(strict_types=1);

require_once __DIR__ . '/_common.php';

// energy_changes 的金额和前后余额字段为 DECIMAL(10,2)。
const KWX_ENERGY_MAX_CENTS = 9999999999;

function kwx_mcn_energy_cents($value): ?int
{
    if (!is_string($value) && !is_int($value)) return null;
    if (!preg_match('/^(-?)([0-9]{1,8})(?:\.([0-9]{1,2}))?$/D', trim((string)$value), $parts)) {
        return null;
    }
    $cents = (int)$parts[2] * 100 + (int)str_pad($parts[3] ?? '', 2, '0');
    return $parts[1] === '-' ? -$cents : $cents;
}

function kwx_mcn_energy_decimal(int $cents): string
{
    $absolute = abs($cents);
    return ($cents < 0 ? '-' : '') . sprintf('%d.%02d', intdiv($absolute, 100), $absolute % 100);
}

function kwx_mcn_energy_label(?string $value, string $fallback): string
{
    $text = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value ?? '') ?? '');
    if ($text === '') return $fallback;
    if (preg_match('/^(.{39}).{2}/us', $text, $match)) return $match[1] . '…';
    return $text;
}

function kwx_mcn_gift_energy(Database $db, string $token, int $userId, int $venueId, int $cents, string $requestId): array
{
    $expires = auth_has_column($db, 'admin_users', 'session_expires') ? ' AND au.session_expires > NOW()' : '';
    $accounts = kwx_mcn_read($db,
        'SELECT au.id AS admin_id, au.role_id, au.username, mo.id AS mcn_id, mo.mcn_name, mo.status
         FROM admin_users au LEFT JOIN mcn_organizations mo ON mo.admin_user_id = au.id
         WHERE au.session_token = ?' . $expires . ' LIMIT 1 FOR UPDATE',
        [$token]
    );
    if (!$accounts) throw new DomainException('登录已过期，请重新登录', 1001);
    $account = $accounts[0];
    if ((int)$account['role_id'] !== 3 || (int)$account['mcn_id'] <= 0 || (int)$account['status'] !== 1) {
        throw new DomainException('仅启用中的 MCN 机构账号可赠送场地能量', 403);
    }

    $venues = kwx_mcn_read($db,
        'SELECT v.venue_name FROM admin_user_venues av INNER JOIN venues v ON v.id = av.venue_id
         WHERE av.admin_user_id = ? AND av.venue_id = ? LIMIT 1 FOR UPDATE',
        [(int)$account['admin_id'], $venueId]
    );
    if (!$venues) throw new DomainException('只能选择本机构关联的主场地或子场地', 403);

    // 机构账号行已经加锁，同一请求号并发到达时复用已提交的流水。
    $businessId = 'MCNGIFT-' . $account['mcn_id'] . '-' . $requestId;
    $prior = kwx_mcn_read($db,
        'SELECT user_uid, venue_id, energy_change AS energy_amount, balance_before_change, balance_after_change, reason
         FROM energy_changes WHERE related_order_id = ? LIMIT 1 FOR UPDATE',
        [$businessId]
    );
    if ($prior) {
        $gift = $prior[0];
        if ((int)$gift['user_uid'] !== $userId || (int)$gift['venue_id'] !== $venueId
            || kwx_mcn_energy_cents($gift['energy_amount']) !== $cents) {
            throw new DomainException('该赠送请求编号已使用，请重新提交', 409);
        }
        return $gift;
    }

    $recipients = kwx_mcn_read($db, 'SELECT nickname FROM users WHERE uid = ? LIMIT 1 FOR UPDATE', [$userId]);
    if (!$recipients) throw new DomainException('收礼用户不存在，请核对 UID', 404);

    $balances = kwx_mcn_read($db,
        'SELECT id, energy FROM energy_records WHERE user_uid = ? AND venue_id = ? ORDER BY id DESC LIMIT 2 FOR UPDATE',
        [$userId, $venueId]
    );
    if (count($balances) > 1) throw new DomainException('该用户在此场地存在多条余额记录，请联系管理员核对', 409);
    $beforeCents = $balances ? kwx_mcn_energy_cents($balances[0]['energy']) : 0;
    if ($beforeCents === null) throw new DomainException('原余额超出可记账范围，请联系管理员核对', 409);
    $afterCents = $beforeCents + $cents;
    if ($afterCents > KWX_ENERGY_MAX_CENTS) throw new DomainException('赠送后余额将超出数据库可记录范围', 1004);

    $amount = kwx_mcn_energy_decimal($cents);
    $before = kwx_mcn_energy_decimal($beforeCents);
    $after = kwx_mcn_energy_decimal($afterCents);
    if ($balances) {
        kwx_mcn_write($db, 'UPDATE energy_records SET energy = ? WHERE id = ?', [$after, $balances[0]['id']]);
    } else {
        kwx_mcn_write($db, 'INSERT INTO energy_records (user_uid, venue_id, energy) VALUES (?, ?, ?)', [$userId, $venueId, $after]);
    }
    $stored = kwx_mcn_read($db, 'SELECT energy FROM energy_records WHERE user_uid = ? AND venue_id = ? LIMIT 2 FOR UPDATE', [$userId, $venueId]);
    if (count($stored) !== 1 || kwx_mcn_energy_cents($stored[0]['energy']) !== $afterCents) {
        throw new RuntimeException('赠送后能量余额与预期不符');
    }

    $reason = sprintf('MCN赠送｜「%s」的「%s」给「%s（UID %d）」在「%s（场地 ID %d）」赠送了 %s 能量',
        kwx_mcn_energy_label($account['mcn_name'], '机构 ID ' . $account['mcn_id']),
        kwx_mcn_energy_label($account['username'], '账号 ID ' . $account['admin_id']),
        kwx_mcn_energy_label($recipients[0]['nickname'], '用户'),
        $userId,
        kwx_mcn_energy_label($venues[0]['venue_name'], '场地'),
        $venueId,
        rtrim(rtrim($amount, '0'), '.')
    );
    kwx_mcn_write($db,
        'INSERT INTO energy_changes
         (user_uid, venue_id, related_order_id, energy_change, balance_before_change, balance_after_change, reason)
         VALUES (?, ?, ?, ?, ?, ?, ?)',
        [$userId, $venueId, $businessId, $amount, $before, $after, $reason]
    );
    return [
        'user_uid' => $userId,
        'venue_id' => $venueId,
        'energy_amount' => $amount,
        'balance_before_change' => $before,
        'balance_after_change' => $after,
        'reason' => $reason,
    ];
}

$connection = null;
$transaction = false;
try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') throw new DomainException('请求方式错误', 405);
    $contentType = explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0];
    if (strtolower(trim($contentType)) !== 'application/json') throw new DomainException('请使用 JSON 提交', 415);
    $token = $_COOKIE[AUTH_COOKIE] ?? '';
    if (!is_string($token) || $token === '') throw new DomainException('请先登录', 1001);

    $input = auth_request_data();
    $userId = kwx_mcn_positive_id($input['user_id'] ?? null);
    $venueId = kwx_mcn_positive_id($input['venue_id'] ?? null);
    if (!$userId || !$venueId) throw new DomainException('请输入有效的用户 UID 和场地', 1004);
    $cents = kwx_mcn_energy_cents($input['energy_amount'] ?? null);
    if ($cents === null || $cents <= 0) {
        throw new DomainException('能量须大于 0，最多两位小数，并在数据库可记录范围内', 1004);
    }
    $requestId = $input['request_id'] ?? '';
    if (!is_string($requestId) || !preg_match('/^[a-f0-9]{32}$/D', $requestId)) {
        throw new DomainException('赠送请求编号无效，请刷新页面', 1004);
    }

    $db = new Database();
    $connection = $db->getConnection();
    if (!$connection->set_charset('utf8mb4')) throw new RuntimeException('设置数据库字符集失败');
    if (!$connection->begin_transaction()) throw new RuntimeException('开启赠送事务失败');
    $transaction = true;
    $gift = kwx_mcn_gift_energy($db, $token, $userId, $venueId, $cents, $requestId);
    if (!$connection->commit()) throw new RuntimeException('提交赠送事务失败');
    $transaction = false;
    auth_out(0, '赠送能量成功', $gift);
} catch (Throwable $e) {
    if ($transaction) $connection->rollback();
    kwx_mcn_error($e, '赠送能量');
}
