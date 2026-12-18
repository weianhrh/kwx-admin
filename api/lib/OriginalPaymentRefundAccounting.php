<?php
declare(strict_types=1);

/**
 * KWX 原路退款本地账务（2026-12-17 规则）。
 * 余额充值：仅在支付网关确认实际退款成功后，按原订单实付金额扣减钱包。
 * 余额不足：不部分扣减、不产生负余额、不在之后补扣，保留审计状态。
 * 套餐购买：退原单实付金额，不清理钱包。记录绑定场地/套餐/预约，场地收益独立处理。
 * 不改变 RechargeOrders.status，不操作场地分账/累计消费/预约状态。
 */
final class OriginalPaymentRefundAccounting
{
    public const CLEAR_DESCRIPTION = '原路退款清理对应金额的余额';
    private const ACCOUNTING_MODE = 'wallet_recharge_only_v3';

    private static function fail(string $message): void
    {
        throw new RuntimeException($message);
    }

    private static function reject(string $message): void
    {
        throw new DomainException($message);
    }

    /** Parse exact decimal yuan -> integer cents, no floating-point rounding. */
    private static function fen($amount, string $field): int
    {
        if (!preg_match('/\A([+-]?)(\d{1,12})(?:\.(\d{1,2})0*)?\z/', trim((string)$amount), $m)) {
            self::reject($field . '金额无法核对，请人工处理');
        }
        $n = (int)$m[2] * 100 + (int)str_pad($m[3] ?? '', 2, '0');
        return ($m[1] ?? '') === '-' ? -$n : $n;
    }

    private static function decimal(int $fen): string
    {
        $n = abs($fen);
        return ($fen < 0 ? '-' : '') . intdiv($n, 100) . '.' . str_pad((string)($n % 100), 2, '0', STR_PAD_LEFT);
    }

    private static function positiveId($raw, string $field): int
    {
        if (!preg_match('/\A[0-9]{1,10}\z/', trim((string)$raw)) || (int)$raw <= 0 || (int)$raw > 2147483647) {
            self::reject($field . '缺失或异常，请人工核对');
        }
        return (int)$raw;
    }

    private static function positiveFen($raw, string $field): int
    {
        if (!preg_match('/\A\d{1,14}\z/', (string)$raw) || (int)$raw <= 0) {
            self::reject($field . '异常，请人工核对');
        }
        return (int)$raw;
    }

    private static function safeOrder($raw, string $field): string
    {
        $value = trim((string)$raw);
        if (!preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $value)) {
            self::reject($field . '缺失或格式不支持，请人工核对');
        }
        return $value;
    }

    private static function rows(Database $db, string $sql, array $params): array
    {
        $rows = $db->query($sql, $params);
        if (!is_array($rows)) {
            self::fail('读取退款关联账务失败，请检查数据库结构');
        }
        return $rows;
    }

    private static function write(Database $db, string $sql, array $params): void
    {
        if ($db->query($sql, $params, true) !== 1) {
            self::fail('写入原路退款账务结果失败，请核查后重试状态查询');
        }
    }

    private static function wallet(Database $db, int $uid, bool $lockRows = false): int
    {
        $rows = self::rows($db, 'SELECT wallet FROM users WHERE uid=?' . ($lockRows ? ' FOR UPDATE' : ''), [$uid]);
        if (count($rows) !== 1) {
            self::reject('未找到唯一用户钱包，请人工核对');
        }
        return self::fen($rows[0]['wallet'], '钱包余额');
    }

    /**
     * Both previews and verified-success processing use this all-or-nothing rule.
     * Already negative legacy wallets are left unchanged, never deducted further.
     */
    private static function walletCalculation(int $before, int $paid): array
    {
        $amount = $before >= $paid ? $paid : 0;
        return [
            'wallet_before_fen' => $before,
            'wallet_clear_fen' => $amount,
            'wallet_debit_fen' => $amount,
            'wallet_after_fen' => $before - $amount,
            'wallet_preview_status' => $amount > 0 ? 'deducted' : 'skipped_insufficient',
            'source_reason' => $amount > 0
                ? '余额充值：原单实付全额原路退回，支付平台确认退款成功后再清理同额钱包余额'
                : '余额充值：当前钱包不足以清理原单实付金额；仍原路退回，钱包不扣减，不产生负余额',
        ];
    }

    /**
     * A deleted/archived reservation is not considered cancelled just because it
     * cannot be found. Allow an exact cancellation entry from the existing app/
     * admin cancellation code only when it proves a full return tied to this UID
     * and reservation. No inference from approximate time, amount alone, or prefix.
     * This is terminal-state evidence, not a wallet deduction calculation.
     */
    private static function cancelledEvidence(Database $db, int $uid, string $reservation, int $paid): bool
    {
        $like = '%' . $reservation . '%';
        $live = self::rows($db,
            'SELECT id,related_order_id,change_amount,balance_before,balance_after,change_type,description,payment_channel,created_at
               FROM balance_changes WHERE user_id=? AND description LIKE ?',
            [$uid, $like]);
        $archive = self::rows($db,
            'SELECT id,NULL AS related_order_id,change_amount,balance_before,balance_after,change_type,description,payment_channel,created_at
               FROM balance_changes_archive WHERE user_id=? AND description LIKE ?',
            [$uid, $like]);
        $verified = [];
        foreach (array_merge($live, $archive) as $log) {
            $description = trim((string)$log['description']);
            if (!preg_match('/\A预约取消返还\s*[,，]?\s*(?:[qh]\s*)?订单号?\s*[:：]\s*' . preg_quote($reservation, '/') . '\z/u', $description)) {
                continue;
            }
            if ((string)$log['payment_channel'] !== '余额'
                || !in_array((string)$log['change_type'], ['充值','退款','金额返还'], true)
                || (!empty($log['related_order_id']) && (string)$log['related_order_id'] !== $reservation)
                || self::fen($log['change_amount'], '取消预约日志') !== $paid
                || self::fen($log['balance_after'], '取消预约日志') - self::fen($log['balance_before'], '取消预约日志') !== $paid) {
                self::reject('历史套餐取消返还记录不一致，请人工核对');
            }
            // Archive can retain original IDs. Deduplicate only identical common
            // fields; duplicate distinct IDs are suspicious and block this fallback.
            $key = implode('|', array_map('strval', [$log['id'],$log['change_amount'],$log['balance_before'],$log['balance_after'],$log['change_type'],$description,$log['payment_channel'],$log['created_at']]));
            $verified[$key] = true;
        }
        return count($verified) === 1;
    }

    /**
     * Preview only; the wallet estimate is not a reservation or a debit.
     * For packages record the verified location; if the historical PricingOptions
     * row was deleted, recover it from the original reservation/driving record.
     * Never treat RechargeOrders.shop_id or a reservation prefix as a venue id.
     */
    public static function plan(Database $db, array $order, bool $lockRows = false): array
    {
        $id = self::positiveId($order['id'] ?? null, '充值订单主键');
        $uid = self::positiveId($order['uid'] ?? null, '用户ID');
        $orderNo = self::safeOrder($order['order_number'] ?? '', '充值订单编号');
        $lock = $lockRows ? ' FOR UPDATE' : '';
        if ($lockRows) {
            $latest = self::rows($db, 'SELECT id,uid,order_number,shop_id,shop_type,payer_total,status,reservation_id,payment_channel,transaction_id FROM RechargeOrders WHERE id=? FOR UPDATE', [$id]);
            if (count($latest) !== 1) {
                self::reject('充值订单已不存在');
            }
            foreach (['id','uid','order_number','shop_id','shop_type','payer_total','status','reservation_id','payment_channel','transaction_id'] as $key) {
                if ((string)($latest[0][$key] ?? '') !== (string)($order[$key] ?? '')) {
                    self::reject('原订单资料已改变，请重新查询并确认退款');
                }
            }
            $order = $latest[0];
        }
        if (($order['status'] ?? '') !== '支付成功'
            || !in_array((string)($order['payment_channel'] ?? ''), ['微信','支付宝'], true)
            || trim((string)($order['transaction_id'] ?? '')) === '') {
            self::reject('该单支付状态或原交易流水不符合原路退款要求');
        }
        $paid = self::fen($order['payer_total'] ?? null, '原订单实付');
        if ($paid <= 0) {
            self::reject('原订单实付金额无效');
        }
        $shop = (string)($order['shop_type'] ?? '');
        $shopId = self::positiveId($order['shop_id'] ?? null, '商品或套餐ID');
        $result = [
            'order_number' => $orderNo,
            'uid' => $uid,
            'shop_type' => $shop,
            'shop_id' => $shopId,
            'venue_id' => null,
            'reservation_id' => null,
            'reservation_status' => '',
            'paid_fen' => $paid,
        ];

        if ($shop === '余额充值') {
            // User requested amount paid, not nominal gift/credit amount and not all wallet funds.
            $result['reservation_id'] = trim((string)($order['reservation_id'] ?? '')) ?: null;
            // Never lock the wallet merely for a preview; the debit occurs after verified success.
            return $result + self::walletCalculation(self::wallet($db, $uid), $paid);
        }

        if ($shop !== '套餐购买') {
            self::reject('该订单类型暂不支持原路退款');
        }

        $reservation = self::safeOrder($order['reservation_id'] ?? null, '套餐预约编号');
        $reservations = self::rows($db, 'SELECT user_id,order_number,reservation_id,order_status FROM Reservations WHERE order_number=?' . $lock, [$reservation]);
        if (count($reservations) > 1 || ($reservations && ((int)$reservations[0]['user_id'] !== $uid || (string)$reservations[0]['order_number'] !== $reservation))) {
            self::reject('套餐关联预约用户/编号不一致，暂不可自动退款，请人工核对');
        }
        $reservationStatus = $reservations ? (string)$reservations[0]['order_status'] : '';
        // The older v2 app used 驾驶完成; below we also require a truly
        // completed underlying driving order, so a status-only change is not enough.
        if ($reservations && !in_array($reservationStatus, ['已取消','已完成','驾驶完成'], true)) {
            self::reject('该套餐正在预约、驾驶或结算，暂不可退款；请等待取消或驾驶完成');
        }

        // Preserve the original lock order: recharge, reservation, product, driving.
        $pricing = self::rows($db, 'SELECT ID,BindLocation FROM PricingOptions WHERE ID=?' . $lock, [$shopId]);
        if (count($pricing) > 1) {
            self::reject('套餐配置不唯一，无法核实归属场地，请人工核对');
        }

        // Validate the exact underlying driving order independently of the
        // mutable product table. Never use a different UID/order as venue evidence.
        $driving = self::rows($db, 'SELECT uid,order_id,status,reservation_id FROM orders WHERE order_id=?' . $lock, [$reservation]);
        if (count($driving) > 1
            || ($driving && ((int)$driving[0]['uid'] !== $uid
                || (string)$driving[0]['order_id'] !== $reservation))) {
            self::reject('套餐实际驾驶订单的用户/编号无法核对，暂不可自动退款');
        }
        if ($driving && !in_array((string)$driving[0]['status'], ['已取消','已完成'], true)) {
            self::reject('该套餐对应驾驶订单正在驾驶、预约或结算，请等待结束后再原路退款');
        }

        // Historical identities are exact, unique, and terminal-state checked.
        // A missing product is not a reason to refuse an otherwise valid refund.
        $reservationVenue = $reservations ? self::positiveId($reservations[0]['reservation_id'], '原预约场地') : null;
        $drivingVenue = $driving ? self::positiveId($driving[0]['reservation_id'], '原驾驶场地') : null;
        if ($reservationVenue !== null && $drivingVenue !== null && $reservationVenue !== $drivingVenue) {
            self::reject('原预约场地与实际驾驶场地不一致，请人工核对');
        }
        $venueEvidence = '';
        if ($pricing) {
            $venue = self::positiveId($pricing[0]['BindLocation'], '套餐归属场地');
            if (($reservationVenue !== null && $reservationVenue !== $venue)
                || ($drivingVenue !== null && $drivingVenue !== $venue)) {
                self::reject('套餐当前绑定场地与原预约或驾驶场地不一致，请人工核对');
            }
        } elseif ($reservationVenue !== null) {
            $venue = $reservationVenue;
            $venueEvidence = '；历史套餐已删除，场地来源 Reservations.reservation_id';
        } elseif ($drivingVenue !== null) {
            $venue = $drivingVenue;
            $venueEvidence = '；历史套餐已删除，场地来源 orders.reservation_id';
        } else {
            self::reject('历史套餐已删除，且无可核实的原预约或驾驶场地，请人工核对');
        }
        $evidence = 'Reservations.order_status';
        if (in_array($reservationStatus, ['已完成','驾驶完成'], true)) {
            if (!$driving || (string)$driving[0]['status'] !== '已完成') {
                self::reject('套餐预约显示驾驶完成，但实际驾驶订单尚未完成或缺失，请人工核对');
            }
            $reservationStatus = '已完成';
            $evidence = 'Reservations.order_status + orders.status';
        } elseif (!$reservations) {
            // Archived reservations: require terminal completed order or a precise
            // cancellation credit recorded by app/admin (and no active driving).
            if ($driving && (string)$driving[0]['status'] === '已完成') {
                $reservationStatus = '已完成';
                $evidence = 'orders.status（历史预约缺失）';
            } elseif (self::cancelledEvidence($db, $uid, $reservation, $paid)) {
                $reservationStatus = '已取消';
                $evidence = '预约取消返还日志（历史预约缺失）';
            } else {
                self::reject('套餐预约记录缺失，且没有可核实的取消或驾驶完成凭据，请人工处理');
            }
        }

        $result['venue_id'] = $venue;
        $result['reservation_id'] = $reservation;
        $result['reservation_status'] = $reservationStatus;
        $result['reservation_evidence'] = $evidence . $venueEvidence;
        return $result + [
            'wallet_before_fen' => null,
            'wallet_clear_fen' => 0,
            'wallet_debit_fen' => 0,
            'wallet_after_fen' => null,
            'wallet_preview_status' => 'not_applicable',
            'source_reason' => '套餐购买：只退原订单实付金额，不清理钱包（包括取消/未驾驶返还余额）；已记录套餐与预约所属场地，场地账务另行核对',
        ];
    }

    /**
     * Finalize wallet after verified external refund success. Caller MUST have
     * durably saved gateway status='success', then release any transaction before
     * calling this method. This transaction owns both the wallet and refund audit.
     *
     * On SQL error rollback; the already-durable success + pending state remains
     * visible for safe retry via status query, NEVER resubmit the external refund.
     * A legacy refund or already-final wallet cleanup is idempotently returned.
     */
    public static function applyVerifiedSuccess(Database $db, array $record): array
    {
        if (($record['status'] ?? '') !== 'success') {
            self::fail('支付平台尚未确认原路退款成功，不处理钱包');
        }
        $orderNo = self::safeOrder($record['order_number'] ?? '', '充值订单编号');
        $refundNo = self::safeOrder($record['refund_no'] ?? '', '退款单编号');
        $conn = $db->getConnection();
        if (!$conn->begin_transaction()) {
            self::fail('无法启动退款钱包账务事务');
        }
        try {
            $rows = self::rows($db, 'SELECT * FROM kwx_original_payment_refunds WHERE order_number=? FOR UPDATE', [$orderNo]);
            if (count($rows) !== 1 || (string)$rows[0]['refund_no'] !== $refundNo || (string)$rows[0]['order_number'] !== $orderNo) {
                self::fail('退款记录身份不符，未处理钱包');
            }
            $row = $rows[0];
            if ((string)$row['status'] !== 'success') {
                self::fail('退款结果尚未确认成功，未处理钱包');
            }
            $cleanup = (string)($row['wallet_cleanup_status'] ?? '');
            if (in_array($cleanup, ['legacy_manual','deducted','skipped_insufficient','not_applicable'], true)) {
                // No re-debit even if a previously insufficient wallet has since been topped up.
                if (!$conn->commit()) {
                    self::fail('读取退款钱包状态提交失败');
                }
                return $row;
            }
            if ($cleanup !== 'pending') {
                self::fail('退款钱包状态异常，请人工核对');
            }
            if (($row['accounting_mode'] ?? '') !== self::ACCOUNTING_MODE) {
                self::fail('该退款记录不是当前余额处理规则，禁止自动扣减钱包');
            }
            $uid = self::positiveId($row['uid'], '退款用户ID');
            $paid = self::positiveFen($row['amount_fen'], '退款实付金额');
            $shop = (string)$row['shop_type'];
            self::positiveId($row['shop_id'], '退款商品或套餐ID');
            if ($shop === '套餐购买') {
                // Snapshot must have been recorded before gateway submission; no
                // look-up of mutable current product/venue settings after payment.
                self::positiveId($row['venue_id'], '退款套餐场地');
                self::safeOrder($row['reservation_id'], '退款套餐预约编号');
                self::write(
                    $db,
                    "UPDATE kwx_original_payment_refunds SET wallet_cleanup_status='not_applicable',wallet_before_fen=NULL,wallet_after_fen=NULL,wallet_deducted_fen=0,wallet_balance_change_id=NULL,wallet_cleanup_at=NOW(),wallet_cleanup_detail=? WHERE order_number=? AND status='success' AND wallet_cleanup_status='pending'",
                    ['套餐购买原路退款：不清理钱包，场地账务另行处理', $orderNo]
                );
            } elseif ($shop === '余额充值') {
                // The live wallet may have changed during payment processing.
                // Lock and recompute instead of trusting earlier preview values.
                $before = self::wallet($db, $uid, true);
                $calculation = self::walletCalculation($before, $paid);
                $amount = (int)$calculation['wallet_clear_fen'];
                $after = (int)$calculation['wallet_after_fen'];
                if ($amount === 0) {
                    // Refund succeeded externally, but wallet insufficient. No fake balance log.
                    self::write(
                        $db,
                        "UPDATE kwx_original_payment_refunds SET wallet_cleanup_status='skipped_insufficient',wallet_before_fen=?,wallet_after_fen=?,wallet_deducted_fen=0,wallet_balance_change_id=NULL,wallet_cleanup_at=NOW(),wallet_cleanup_detail=? WHERE order_number=? AND status='success' AND wallet_cleanup_status='pending'",
                        [$before, $before, '退款已成功；当时钱包不足，同额余额未清理、不部分扣、不补扣', $orderNo]
                    );
                } else {
                    self::write(
                        $db,
                        'UPDATE users SET wallet=wallet-? WHERE uid=? AND wallet=? AND wallet>=?',
                        [self::decimal($paid), $uid, self::decimal($before), self::decimal($paid)]
                    );
                    $description = self::CLEAR_DESCRIPTION . '（充值订单号：' . $orderNo . '，退款单号：' . $refundNo . '）';
                    $stmt = $db->prepare("INSERT INTO balance_changes (user_id,related_order_id,change_amount,balance_before,balance_after,change_type,description,payment_channel) VALUES (?,?,?,?,?,'原路退款',?,'余额')");
                    $minus = self::decimal(-$paid);
                    $start = self::decimal($before);
                    $end = self::decimal($after);
                    $stmt->bind_param('isssss', $uid, $orderNo, $minus, $start, $end, $description);
                    if (!$stmt->execute() || $stmt->affected_rows !== 1) {
                        $stmt->close();
                        self::fail('原路退款余额变动日志写入失败');
                    }
                    $logId = (int)$stmt->insert_id;
                    $stmt->close();
                    if ($logId <= 0) {
                        self::fail('未取得原路退款余额变动日志编号');
                    }
                    self::write(
                        $db,
                        "UPDATE kwx_original_payment_refunds SET wallet_cleanup_status='deducted',wallet_before_fen=?,wallet_after_fen=?,wallet_deducted_fen=?,wallet_balance_change_id=?,wallet_cleanup_at=NOW(),wallet_cleanup_detail=? WHERE order_number=? AND status='success' AND wallet_cleanup_status='pending'",
                        [$before, $after, $paid, $logId, '已按原订单实付金额清理钱包并写入余额变动日志', $orderNo]
                    );
                }
            } else {
                self::fail('退款原订单类型异常，未处理钱包');
            }
            $latest = self::rows($db, 'SELECT * FROM kwx_original_payment_refunds WHERE order_number=?', [$orderNo]);
            if (count($latest) !== 1 || !in_array((string)$latest[0]['wallet_cleanup_status'], ['deducted','skipped_insufficient','not_applicable'], true)) {
                self::fail('读取退款钱包处理结果失败');
            }
            if (!$conn->commit()) {
                self::fail('退款钱包账务事务提交失败');
            }
            return $latest[0];
        } catch (Throwable $e) {
            $conn->rollback();
            throw $e;
        }
    }
}
