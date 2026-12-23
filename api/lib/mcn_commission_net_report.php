<?php
declare(strict_types=1);

require_once __DIR__ . '/mcn_commission_display.php';
require_once __DIR__ . '/voice_room_fee.php';

// 仅供机构收益报表使用，不参与真实可提现余额、分账快照、打款或资金流水。
function kwxMcnNetReportRead(Database $db, string $sql, array $params): array
{
    $rows = $db->query($sql, $params);
    if (!is_array($rows)) {
        throw new RuntimeException('预计净结算收入数据读取失败');
    }
    return $rows;
}

function kwxMcnNetReportCents($amount): int
{
    if (!is_numeric($amount) || !is_finite((float)$amount) || (float)$amount < 0) {
        throw new RuntimeException('预计净结算收入或费用金额异常');
    }
    return (int)round((float)$amount * 100);
}

function kwxMcnNetReportDisplay(array $cents): array
{
    foreach (['gross_income', 'refund_amount', 'image_fee_amount', 'voice_room_fee_amount', 'net_base'] as $key) {
        $cents[$key] = $cents[$key] / 100;
    }
    return $cents;
}

/**
 * 原函数已核验机构账号、场地绑定、授权范围、主场地排除及实际到账台账。
 * 这里只使用其服务端产生的场地 ID 与时间区间，重新按收入日计算净额预计。
 * 不直接修改 mcn_commission_display.php，避免覆盖线上已设置的正式/测试开关。
 */
function kwxMcnCommissionNetReport(Database $db, array $commission): array
{
    $ids = venue_scope_ints(array_keys($commission['venues']));
    $commission['net_estimate_available'] = false;
    $commission['amount'] = null;
    $commission['venues'] = array_fill_keys($ids, null);
    $commission['breakdown'] = null;
    $commission['venue_breakdown'] = [];
    $basis = '预计净结算基数＝期内已完成现金驾驶收入－对应订单有效登记退款－图传日账费用－期内语音房费用；各子场地净额最低为0，分别取10%后汇总。图传按已生成日账统计，未生成费用及未填退款金额未计入；冻结、锁定不是实际费用。预计收益不等于实际提现分账或已转入收益。';
    $commission['basis'] = $basis . (!empty($commission['manual_settlement'])
        ? ' 本期收益仅作统计参考，新提现完全按场地提现配置执行，不额外扣除10%、不自动划入主场地。月底人工核对打款；旧分账记录须单独核对，不可重复支付。'
        : (empty($commission['active']) ? ' 正式机构尚未启用真实分账。' : ''));

    try {
        $start = (string)($commission['start'] ?? '');
        $end = (string)($commission['end'] ?? '');
        $startTime = kwxVoiceRoomTime($start);
        $endTime = kwxVoiceRoomTime($end);
        if (!$ids || $startTime >= $endTime) {
            throw new RuntimeException('机构净收益统计场地或时段无效');
        }
        $firstDate = $startTime->format('Y-m-d');
        // 半开区间：例如昨天的结束时刻是今天00:00，不应减去今天的图传日账。
        $lastDate = $endTime->modify('-1 second')->format('Y-m-d');
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $params = array_merge($ids, [$start, $end]);
        $cashFilter = "o.status = '已完成' AND o.payment_amount > 0
                       AND TRIM(COALESCE(o.pays_type, '')) NOT IN ('能量','礼物','金币')";
        $zero = [
            'gross_income' => 0, 'refund_amount' => 0, 'image_fee_amount' => 0,
            'voice_room_fee_amount' => 0, 'net_base' => 0,
            'image_missing_days' => 0, 'refund_unknown_count' => 0,
        ];
        $byVenue = array_fill_keys($ids, $zero);
        $incomeDays = [];
        $imageDays = [];

        // 沿用原驾驶收入口径，按场地和收入日汇总，以便识别图传日账可能未生成。
        $incomeRows = kwxMcnNetReportRead($db,
            "SELECT o.reservation_id AS venue_id, DATE(o.end_time) AS income_date,
                    SUM(o.payment_amount) AS gross_income
             FROM orders o
             WHERE o.reservation_id IN ($marks) AND o.end_time >= ? AND o.end_time < ? AND $cashFilter
             GROUP BY o.reservation_id, DATE(o.end_time)", $params);
        foreach ($incomeRows as $row) {
            $id = (int)$row['venue_id'];
            if (!isset($byVenue[$id])) continue;
            $cents = kwxMcnNetReportCents($row['gross_income']);
            $byVenue[$id]['gross_income'] += $cents;
            if ($cents > 0) $incomeDays[$id][(string)$row['income_date']] = true;
        }

        // 有效登记的退款，无论当前是否已经在提现扣减，都按原收入订单结束日归属。
        // rejected/canceled 不参与；空或异常金额不擅自视为全额退款，提示统计尚不完整。
        $refundRows = kwxMcnNetReportRead($db,
            "SELECT o.reservation_id AS venue_id,
                    SUM(CASE WHEN r.refund_amount >= 0 THEN r.refund_amount ELSE 0 END) AS refund_amount,
                    SUM(CASE WHEN r.refund_amount IS NULL OR r.refund_amount < 0 THEN 1 ELSE 0 END) AS refund_unknown_count
             FROM orders o
             JOIN refund_records r ON r.order_id = o.order_id AND r.reservation_id = o.reservation_id
             WHERE o.reservation_id IN ($marks) AND o.end_time >= ? AND o.end_time < ? AND $cashFilter
               AND r.status IN ('applied','approved')
             GROUP BY o.reservation_id", $params);
        foreach ($refundRows as $row) {
            $id = (int)$row['venue_id'];
            if (!isset($byVenue[$id])) continue;
            $byVenue[$id]['refund_amount'] = kwxMcnNetReportCents($row['refund_amount']);
            $byVenue[$id]['refund_unknown_count'] = (int)$row['refund_unknown_count'];
        }

        // 图传包含全部支付方式产生的成本。is_settlement 仅代表是否已经随提现扣过，
        // 不能用于历史收入统计，否则同一收入日会在提现前后显示不同的费用。
        $imageRows = kwxMcnNetReportRead($db,
            "SELECT reservation_id AS venue_id, stat_date, SUM(image_transmission_fee) AS image_fee_amount
             FROM image_transmission_fee_daily
             WHERE reservation_id IN ($marks) AND stat_date >= ? AND stat_date <= ?
             GROUP BY reservation_id, stat_date",
            array_merge($ids, [$firstDate, $lastDate]));
        foreach ($imageRows as $row) {
            $id = (int)$row['venue_id'];
            if (!isset($byVenue[$id])) continue;
            $byVenue[$id]['image_fee_amount'] += kwxMcnNetReportCents($row['image_fee_amount']);
            $imageDays[$id][(string)$row['stat_date']] = true;
        }

        // 直接复用已有区间计费函数，包含当期跨午夜开播及新旧计价快照。
        $voiceFees = kwxVoiceRoomRangeFees($db, $ids, $start, $end);
        $sum = $zero;
        $commissionCents = 0;
        foreach ($ids as $id) {
            if (!is_array($voiceFees) || !array_key_exists($id, $voiceFees)) {
                throw new RuntimeException('语音房费用未完整返回');
            }
            $row = $byVenue[$id];
            $row['voice_room_fee_amount'] = kwxMcnNetReportCents($voiceFees[$id]);
            // 有收入但没有当日费用记录的场地日数，只是可能未同步，不能假定真有0费用。
            $row['image_missing_days'] = count(array_diff_key($incomeDays[$id] ?? [], $imageDays[$id] ?? []));
            $row['net_base'] = max(0, $row['gross_income'] - $row['refund_amount']
                - $row['image_fee_amount'] - $row['voice_room_fee_amount']);
            // 与原机构比例一致，按场地四舍五入到分后汇总，不用其他子场地的收入填负额。
            $cents = (int)round($row['net_base'] * KWX_MCN_COMMISSION_RATE);
            $commission['venues'][$id] = $cents / 100;
            $commissionCents += $cents;
            foreach ($sum as $key => $value) $sum[$key] += $row[$key];
            $commission['venue_breakdown'][$id] = kwxMcnNetReportDisplay($row);
        }
        $commission['breakdown'] = kwxMcnNetReportDisplay($sum);
        $commission['amount'] = $commissionCents / 100;
        $commission['net_estimate_available'] = true;
        if ($sum['image_missing_days'] > 0) {
            $commission['basis'] .= ' 有 ' . $sum['image_missing_days'] . ' 个有收入的场地日暂无图传日账，预计值可能偏高。';
        }
        if ($sum['refund_unknown_count'] > 0) {
            $commission['basis'] .= ' 有 ' . $sum['refund_unknown_count'] . ' 笔有效退款金额未填或异常，预计值可能偏高。';
        }
        return $commission;
    } catch (Throwable $e) {
        // 预计指标失效不应阻断管理员原资金汇总、加盟商提现卡片或已入账台账。
        // 绝不能将读取失败当作零费用，亦不回退旧毛收入×10%。
        error_log('[KWX MCN NET] 机构净收益统计失败: ' . $e->getMessage());
        $commission['amount'] = null;
        $commission['venues'] = array_fill_keys($ids, null);
        $commission['breakdown'] = array_fill_keys([
            'gross_income', 'refund_amount', 'image_fee_amount', 'voice_room_fee_amount',
            'net_base', 'image_missing_days', 'refund_unknown_count',
        ], null);
        $commission['venue_breakdown'] = [];
        $commission['net_estimate_available'] = false;
        $commission['basis'] = '暂时无法核对期内扣费数据，净收益预计暂停展示；已入账金额与真实提现不受影响，请稍后刷新核对。';
        return $commission;
    }
}
