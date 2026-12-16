<?php
declare(strict_types=1);

require_once __DIR__ . '/mcn_commission_display.php';

/**
 * 只读演示。只能在已经通过后台权限校验、被识别为测试机构的实际报表之后调用。
 * 演示金额来自专用表，绝不进入订单、结算报价、真实余额、提现申请或资金流水。
 */
function kwxMcnCommissionDemo(Database $db, array $commission): ?array
{
    if (!KWX_MCN_COMMISSION_TEST_ENABLED
        || empty($commission['test']) || empty($commission['active'])
        || (int)($commission['beneficiary_venue_id'] ?? 0) !== 1
        || !isset($commission['venues']) || !is_array($commission['venues'])
        || !array_key_exists(7, $commission['venues'])) {
        return null;
    }
    $range = $commission['range'] ?? '';
    if (!is_string($range) || !in_array($range, ['today', 'yesterday', 'week', 'month'], true)) {
        return null;
    }

    try {
        if (!venue_scope_has_table($db, 'kwx_mcn_demo_fixtures')) {
            return null;
        }
        // 线上实际测试账号 ID=210，须仍启用并同时绑定主场地1和子场地7。
        // 即使今后有另一个同名账号或改变关联关系，也不能扩大演示作用域。
        $account = $db->query(
            "SELECT u.id
             FROM admin_users u
             JOIN mcn_organizations o ON o.admin_user_id = u.id AND o.status = 1
             JOIN admin_user_venues a ON a.admin_user_id = u.id AND a.venue_id = 1
             JOIN admin_user_venues b ON b.admin_user_id = u.id AND b.venue_id = 7
             WHERE u.id = 210 AND u.username = 'hrt123' AND u.role_id = 3 LIMIT 1"
        );
        if (!is_array($account) || !$account) {
            return null;
        }

        // 使用原报表的日期范围，确保今天、昨天、本周、本月的边界完全一致。
        $start = $commission['start'] ?? '';
        $end = $commission['end'] ?? '';
        if (!is_string($start) || !is_string($end) || $start === '' || $end === '') {
            return null;
        }

        $rows = $db->query(
            "SELECT COUNT(CASE WHEN fixture_key = 'balance' AND fixture_type = 'balance' THEN 1 END) AS balance_rows,
                    MAX(CASE WHEN fixture_key = 'balance' AND fixture_type = 'balance' THEN amount ELSE NULL END) AS balance,
                    COALESCE(SUM(CASE WHEN fixture_type = 'income'
                        AND occurred_at >= ? AND occurred_at < ? THEN amount ELSE 0 END), 0) AS income
             FROM kwx_mcn_demo_fixtures
             WHERE venue_id = 7 AND fixture_key IN ('balance','today','yesterday','earlier')",
            [$start, $end]
        );
        if (!is_array($rows) || !$rows || (int)($rows[0]['balance_rows'] ?? 0) !== 1) {
            return null;
        }
        $balance = (int)round((float)$rows[0]['balance'] * 100);
        $income = (int)round((float)($rows[0]['income'] ?? 0) * 100);
        if ($balance < 0 || $income < 0) {
            return null;
        }
        $platform = (int)round($balance * 0.20);
        $mcn = (int)round($balance * 0.10);
        $venue = $balance - $platform - $mcn;
        $expected = (int)round($income * 0.10);

        return [
            'enabled' => true,
            'venue_id' => 7,
            'main_venue_id' => 1,
            'range' => $range,
            'balance' => $balance / 100,
            'settlement' => $balance / 100, // 演示假定无冻结、退款、锁定和其他费用
            'venue_payout' => $venue / 100,
            'platform_fee' => $platform / 100,
            'institution' => $mcn / 100,
            'income' => $income / 100,
            'expected' => $expected / 100,
            'by_venue' => [7 => $expected / 100],
            'notice' => '模拟数据，仅用于验证显示和比例，不计入真实收入、余额或提现额度。',
        ];
    } catch (Throwable $e) {
        // 演示表不存在/结构异常时只隐藏演示，不影响线上真实财务功能。
        error_log('[KWX MCN DEMO] 演示数据暂不可用');
        return null;
    }
}
