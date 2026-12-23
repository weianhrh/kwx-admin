<?php
declare(strict_types=1);

require_once __DIR__ . '/venue_scope.php';

// MCN 专项分账。预计收入统计与实际已打款入账分开；不要用预计金额操作账户。
// 朵朵主场地固定为 2，避免切换机构默认场地后错误参与拆分。
// 测试账号只允许查看自身绑定的测试子场地，正式发布前关闭测试开关。
const KWX_MCN_COMMISSION_TEST_ENABLED = false;
// 自本版启用后，新提现按原场地提现配置结算。机构10%仅作月末人工结算的统计参考。
// 已有提现分账快照和历史入账仍由原账务流程处理，不改动、删除或重复入账。
const KWX_MCN_COMMISSION_REAL_ENABLED = false;
const KWX_MCN_COMMISSION_MANUAL_REPORT_ENABLED = true;
const KWX_MCN_COMMISSION_RATE = 0.10;

function kwxMcnCommissionAccount(string $username, int $accountId): ?array
{
    if ($username === '17260945255' && $accountId === 165) {
        return ['excluded_venue_id' => 2, 'test' => false];
    }
    if (KWX_MCN_COMMISSION_TEST_ENABLED && $username === 'hrt123' && $accountId > 0) {
        return ['excluded_venue_id' => 1, 'test' => true];
    }
    return null;
}

function kwxMcnCommissionWindow(string $range, ?DateTimeImmutable $now = null): array
{
    $tz = new DateTimeZone('Asia/Shanghai');
    $now = $now ? $now->setTimezone($tz) : new DateTimeImmutable('now', $tz);
    $today = $now->setTime(0, 0);
    $end = $now->modify('+1 second');
    switch ($range) {
        case 'today': $start = $today; break;
        case 'yesterday': $start = $today->modify('-1 day'); $end = $today; break;
        case 'week': $start = $today->modify('monday this week'); break;
        case 'month': $start = $today->modify('first day of this month'); break;
        default: throw new DomainException('请选择有效的机构收益统计时段', 1004);
    }
    return ['range' => $range, 'start' => $start->format('Y-m-d H:i:s'), 'end' => $end->format('Y-m-d H:i:s')];
}

function kwxMcnCommissionActive(array $policy): bool
{
    return !empty($policy['test']) ? KWX_MCN_COMMISSION_TEST_ENABLED : KWX_MCN_COMMISSION_REAL_ENABLED;
}

// 读取报表权限与实际分账开关分开。仅已授权的正式机构可使用人工结算统计。
function kwxMcnCommissionManualReport(array $policy): bool
{
    return KWX_MCN_COMMISSION_MANUAL_REPORT_ENABLED && empty($policy['test'])
        && !kwxMcnCommissionActive($policy);
}

function kwxMcnCommissionRequireLedger(Database $db): void
{
    if (!venue_scope_has_table($db, 'kwx_mcn_withdrawal_commissions')) {
        throw new RuntimeException('机构收益账尚未安装，专项场地暂停提现，请联系管理员');
    }
}

// 实际计费依据服务端当前绑定，与提现发起人的账号、当前场地 Cookie 无关。
// 主场地仍按原配置。测试期仅账号 hrt123 绑定的7号测试场地，且仍绑定1号主场地。
function kwxMcnCommissionPolicyForVenue(Database $db, int $venueId): ?array
{
    if ($venueId <= 0) return null;
    if (!KWX_MCN_COMMISSION_REAL_ENABLED && (!KWX_MCN_COMMISSION_TEST_ENABLED || $venueId !== 7)) return null;
    // 目标场地的机构绑定数据不可用时禁止回退成普通80%付款。
    if (!venue_scope_has_table($db, 'mcn_organizations') || !venue_scope_has_table($db, 'admin_user_venues')) {
        throw new RuntimeException('机构关联信息不可用，暂不能核算专项场地提现');
    }

    $rows = $db->query(
        'SELECT u.id AS admin_user_id, u.username, o.id AS mcn_id, m.venue_id
         FROM admin_user_venues m
         INNER JOIN admin_users u ON u.id = m.admin_user_id AND u.role_id = 3
         INNER JOIN mcn_organizations o ON o.admin_user_id = u.id AND o.status = 1
         WHERE m.venue_id = ? AND ((u.id = 165 AND u.username = ?) OR u.username = ?)',
        [$venueId, '17260945255', 'hrt123']
    );
    if ($rows === false) throw new RuntimeException('读取机构分账规则失败');
    $eligible = [];
    foreach ($rows as $row) {
        $policy = kwxMcnCommissionAccount((string)$row['username'], (int)$row['admin_user_id']);
        if ($policy === null || !kwxMcnCommissionActive($policy) || $venueId === (int)$policy['excluded_venue_id']
            || ($policy['test'] && $venueId !== 7)) continue;
        $primary = $db->query('SELECT venue_id FROM admin_user_venues WHERE admin_user_id = ? AND venue_id = ? LIMIT 1',
            [(int)$row['admin_user_id'], (int)$policy['excluded_venue_id']]);
        if ($primary === false) throw new RuntimeException('读取机构主场地失败');
        if (!$primary) throw new RuntimeException('机构主场地绑定异常，暂停专项场地提现');
        $eligible[] = $policy + [
            'admin_user_id' => (int)$row['admin_user_id'], 'mcn_id' => (int)$row['mcn_id'], 'venue_id' => $venueId,
            'beneficiary_venue_id' => (int)$policy['excluded_venue_id'],
        ];
    }
    if (count($eligible) > 1) throw new RuntimeException('场地同时命中多个机构分账规则，请核对关联关系');
    if (!$eligible) return null;
    kwxMcnCommissionRequireLedger($db);
    return $eligible[0];
}

function kwxMcnCommissionCanSee(array $user, ?array $policy): bool
{
    if ($policy === null) return false;
    if (in_array((int)($user['role_id'] ?? 0), [1, 2], true)) return true;
    if ((int)($user['role_id'] ?? 0) !== 3 || (int)($user['id'] ?? 0) !== (int)$policy['admin_user_id']) return false;
    $account = kwxMcnCommissionAccount((string)($user['username'] ?? ''), (int)$user['id']);
    return $account !== null && kwxMcnCommissionActive($account);
}

function kwxMcnCommissionQuote(array $quote, float $settlement, float $platformRate, float $withdrawalFeeRate, ?array $policy): array
{
    $quote['commission_amount'] = 0.0;
    $quote['commission_base'] = 0.0;
    $quote['commission_applied'] = false;
    if ($policy === null) return $quote;
    $total = max(0, (int)round($settlement * 100));
    // 新分摊顺序优先使用电池资金，实际参与结算的非免扣金额由分摊器提供。
    // 保留旧调用者（例如全额额度列表）的原有免扣优先计算兼容。
    if (array_key_exists('legacy_settlement', $quote)) {
        $base = (int)round((float)$quote['legacy_settlement'] * 100);
        if ($base < 0 || $base > $total) throw new RuntimeException('机构分账基数异常');
    } else {
        $exempt = min($total, max(0, (int)round((float)$quote['exempt_available'] * 100)));
        $base = $total - $exempt;
    }
    $actual = (int)round((float)$quote['actual_amount'] * 100);
    $fee = (int)round((float)$quote['technical_fee'] * 100);
    $withdrawFee = (int)round((float)$quote['withdrawal_fee'] * 100);
    // 本次结算基数全部为已分账后的净额时，不适用普通资金费率约束，也不再创建机构分账快照。
    // 但必须确认上游结算确实没有重复扣费。存在普通资金时，仍严格执行原 MCN 分账费率。
    if ($base === 0) {
        if ($fee !== 0 || $withdrawFee !== 0 || $actual !== $total) {
            throw new RuntimeException('纯免扣资金提现金额异常');
        }
        return $quote;
    }
    if (abs($platformRate - 0.20) > 0.00001 || abs($withdrawalFeeRate) > 0.00001) {
        throw new RuntimeException('专项场地须使用原平台扣除20%、提现手续费0%的配置，请先核对费率');
    }
    if ($fee !== (int)round($base * 0.20) || $actual !== $total - $fee
        || $withdrawFee !== 0) {
        throw new RuntimeException('机构分账基数与提现金额不一致');
    }
    $commission = (int)round($base * KWX_MCN_COMMISSION_RATE);
    if ($commission > $actual) throw new RuntimeException('机构分账金额异常');
    $quote['commission_amount'] = $commission / 100;
    $quote['commission_base'] = $base / 100;
    $quote['commission_applied'] = true;
    $quote['actual_amount'] = ($actual - $commission) / 100;
    return $quote;
}

// 调用方必须在原提现申请事务中，已取得 withdrawal_requests.id，事务失败一并回滚。
// 单号主键保证一次提现只能有一笔机构分账；待打款不计收入；确认打款成功后，才转入主场地并标记 posted_at。
function kwxMcnCommissionWrite(Database $db, array $policy, int $requestId, array $quote): void
{
    if (empty($quote['commission_applied']) || $requestId <= 0) throw new RuntimeException('无效的机构分账申请');
    $ok = $db->query(
        'INSERT INTO kwx_mcn_withdrawal_commissions
         (withdrawal_request_id, admin_user_id, mcn_id, venue_id, beneficiary_venue_id, eligible_base, commission_amount, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, NOW())',
        [$requestId, (int)$policy['admin_user_id'], (int)$policy['mcn_id'], (int)$policy['venue_id'], (int)$policy['beneficiary_venue_id'],
            number_format((float)$quote['commission_base'], 2, '.', ''), number_format((float)$quote['commission_amount'], 2, '.', '')],
        true
    );
    if ($ok !== 1) throw new RuntimeException('机构收益记录保存失败，已取消本次提现');
}

function kwxMcnCommissionForOrganization(Database $db, array $organization, array $venues, string $range): ?array
{
    $accountId = (int)($organization['admin_user_id'] ?? 0);
    $username = (string)($organization['username'] ?? '');
    $policy = kwxMcnCommissionAccount($username, $accountId);
    if ($policy === null || !venue_scope_has_table($db, 'mcn_organizations') || !venue_scope_has_table($db, 'admin_user_venues')) return null;

    // 再从真实的账号及机构关联表核验权限；不信任客户端提交的账号、场地名单或切换场地 Cookie。
    $bound = $db->query(
        'SELECT DISTINCT m.venue_id FROM admin_users u
         INNER JOIN mcn_organizations o ON o.admin_user_id = u.id AND o.status = 1
         INNER JOIN admin_user_venues m ON m.admin_user_id = u.id
         INNER JOIN venues v ON v.id = m.venue_id
         WHERE u.id = ? AND u.username = ? AND u.role_id = 3',
        [$accountId, $username]
    );
    if ($bound === false) throw new RuntimeException('无法核验机构收益场地权限');
    $boundIds = venue_scope_ints(array_column($bound, 'venue_id'));
    if (!in_array((int)$policy['excluded_venue_id'], $boundIds, true)) return null;

    $visibleIds = venue_scope_ints(array_column($venues, 'id'));
    $ids = array_values(array_diff(array_intersect($boundIds, $visibleIds), [$policy['excluded_venue_id']]));
    // 测试账号只用截图中的测试子场地7进行验证，不因后来新绑定场地而扩大测试范围。
    if ($policy['test']) $ids = array_values(array_intersect($ids, [7]));
    if (!$ids) return null;
    $window = kwxMcnCommissionWindow($range);
    $amounts = array_fill_keys($ids, 0);
    $marks = implode(',', array_fill(0, count($ids), '?'));

    // 顶部沿用 MCN 资金汇总的已完成现金驾驶订单口径；不把提现额、资金退回流水当收入。
    $rows = $db->query(
        "SELECT reservation_id AS venue_id, SUM(payment_amount) AS income
         FROM orders
         WHERE reservation_id IN ({$marks}) AND end_time >= ? AND end_time < ?
           AND status = '已完成' AND payment_amount > 0
           AND TRIM(COALESCE(pays_type, '')) NOT IN ('能量','礼物','金币')
         GROUP BY reservation_id",
        array_merge($ids, [$window['start'], $window['end']])
    );
    if ($rows === false) throw new RuntimeException('读取机构预计收益失败');
    foreach ($rows as $row) {
        $id = (int)$row['venue_id'];
        if (array_key_exists($id, $amounts)) {
            $amounts[$id] = (int)round((float)$row['income'] * 100 * KWX_MCN_COMMISSION_RATE);
        }
    }
    $active = kwxMcnCommissionActive($policy);
    $result = $window + [
        'amount' => array_sum($amounts) / 100,
        'venues' => array_map(static function ($cents) { return $cents / 100; }, $amounts),
        'test' => $policy['test'],
        'active' => $active,
        'manual_settlement' => kwxMcnCommissionManualReport($policy),
        'beneficiary_venue_id' => (int)$policy['excluded_venue_id'],
        'basis' => '按已完成现金驾驶订单（订单结束时间）收入×10%预计，不等于实际已转入主场地的收益' .
            (kwxMcnCommissionManualReport($policy) ? '；仅统计，月底人工核对打款，新提现不额外扣10%' : ($active ? '' : '；正式机构尚未启用真实分账')),
    ];
    // 机构账按不可变的申请时归属统计（即使日后解除绑定也不能吞掉已入账收益）。
    if (venue_scope_has_table($db, 'kwx_mcn_withdrawal_commissions')) {
        $ledger = $db->query(
            "SELECT COALESCE(SUM(c.commission_amount), 0) AS total_credited,
                    COALESCE(SUM(CASE WHEN c.posted_at >= ? AND c.posted_at < ?
                     THEN c.commission_amount ELSE 0 END), 0) AS credited
             FROM kwx_mcn_withdrawal_commissions c
             WHERE c.admin_user_id = ? AND c.posted_at IS NOT NULL",
            [$window['start'], $window['end'], $accountId]
        );
        if ($ledger === false) throw new RuntimeException('读取机构收益账失败');
        $result['total_credited'] = round((float)($ledger[0]['total_credited'] ?? 0), 2);
        $result['credited'] = round((float)($ledger[0]['credited'] ?? 0), 2);
    } elseif ($active) {
        throw new RuntimeException('请先安装机构收益账');
    }
    return $result;
}

// 加盟商只能读取自身机构，不能使用 mcn_id / username GET 参数查询其他机构。
function kwxMcnCommissionForViewer(Database $db, array $user, array $venues, string $range): ?array
{
    if ((int)($user['role_id'] ?? 0) !== 3) return null;
    $policy = kwxMcnCommissionAccount((string)($user['username'] ?? ''), (int)($user['id'] ?? 0));
    if ($policy === null || (!kwxMcnCommissionActive($policy) && !kwxMcnCommissionManualReport($policy))) return null;
    return kwxMcnCommissionForOrganization($db, [
        'admin_user_id' => (int)($user['id'] ?? 0),
        'username' => (string)($user['username'] ?? ''),
    ], $venues, $range);
}

// 总览卡片与实际分账保持一致：原80%拆为场地70%和机构10%。
function kwxMcnCommissionSplit(array $quote): ?array
{
    $payoutRate = (float)($quote['actual_payout_rate'] ?? -1);
    if (abs($payoutRate - 0.80) > 0.00001) return null;
    $settlement = max(0, (int)round((float)($quote['settlement_balance'] ?? 0) * 100));
    $available = max(0, (int)round((float)($quote['available_balance'] ?? 0) * 100));
    $platform = max(0, (int)round((float)($quote['platform_deduction_amount'] ?? 0) * 100));
    $fee = max(0, (int)round((float)($quote['withdrawal_fee_amount'] ?? 0) * 100));
    $legacy = max(0, min($settlement, (int)round((float)($quote['legacy_available'] ?? 0) * 100)));
    if ($fee !== 0 || $platform !== (int)round($legacy * 0.20) || $available !== $settlement - $platform - $fee) return null;
    $commission = min($available, (int)round($legacy * KWX_MCN_COMMISSION_RATE));
    return [
        'venue_amount' => ($available - $commission) / 100,
        'commission_amount' => $commission / 100,
        'platform_amount' => $platform / 100,
        'venue_rate_text' => $settlement > $legacy ? '70%，含免扣费金额' : '70.00%',
    ];
}
