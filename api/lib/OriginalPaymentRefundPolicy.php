<?php
declare(strict_types=1);

/** Refund action authorization and installation checks. Never expose the session token. */
final class OriginalPaymentRefundPolicy
{
    private const VERSION = '20261217_wallet_recharge_v4_history_package';
    private const MODE = 'wallet_recharge_only_v3';
    private const SWITCH_FILE = '/www/secure/kwx-original-refund/enable-wallet-recharge-only';
    private const REQUIRED_TABLES = ['kwx_original_payment_refunds','kwx_original_payment_refund_confirmations'];
    private const REQUIRED_COLUMNS = ['shop_id','shop_type','venue_id','reservation_id','wallet_cleanup_status','wallet_before_fen','wallet_after_fen','wallet_deducted_fen','wallet_balance_change_id','wallet_cleanup_at','wallet_cleanup_detail'];

    public static function enabled(): bool
    {
        return @is_file(self::SWITCH_FILE)
            && @is_readable(self::SWITCH_FILE)
            && trim((string) @file_get_contents(self::SWITCH_FILE)) === self::MODE;
    }

    public static function mode(): string { return self::MODE; }

    public static function notice(): string
    {
        return '按本笔订单实付金额原路退回。余额充值：退款确认成功后，如果钱包余额足够，则扣减本单实际支付金额并记录日志；不足则不扣款，需要人工核查。套餐购买：只原路退回本单实付金额，不扣钱包余额。不会自动冲减场地收益或金币。';
    }

    public static function eligibility(array $order): array
    {
        if (($order['status'] ?? '') !== '支付成功') {
            return ['unpaid', '仅支持支付成功的订单'];
        }
        if (!in_array((string)($order['payment_channel'] ?? ''), ['微信', '支付宝'], true)) {
            return ['unsupported_channel', '仅支持微信、支付宝支付订单'];
        }
        if (trim((string)($order['transaction_id'] ?? '')) === '') {
            return ['missing_transaction', '缺少原支付交易流水号，禁止退款'];
        }
        if (preg_match('/\A\d{1,9}(?:\.\d{1,2}0*)?\z/', (string)($order['payer_total'] ?? '')) !== 1
            || (float)$order['payer_total'] <= 0) {
            return ['invalid_amount', '原订单实付金额无效，禁止退款'];
        }
        if (!in_array((string)($order['shop_type'] ?? ''), ['余额充值', '套餐购买'], true)) {
            return ['unsupported_order_type', '仅支持余额充值及套餐购买订单'];
        }
        if (($order['shop_type'] ?? '') === '套餐购买' && trim((string)($order['reservation_id'] ?? '')) === '') {
            return ['missing_reservation', '套餐订单缺少关联预约编号，无法确认是否已取消或完成，请人工核查'];
        }
        return ['', ''];
    }

    public static function canPreview(array $order): bool
    {
        return self::eligibility($order)[0] === '';
    }

    public static function label(string $status, string $accountingStatus = '', string $walletCleanupStatus = ''): string
    {
        switch ($status) {
            case 'success':
                if ($walletCleanupStatus === 'pending') return '原路退款成功（余额清理待处理）';
                if ($walletCleanupStatus === 'skipped_insufficient') return '原路退款成功（余额不足未扣）';
                if (in_array($walletCleanupStatus, ['deducted','not_applicable'], true)) return '原路退款成功';
                return $accountingStatus === 'manual_done' ? '原路退款成功' : '原路退款成功（历史账务待处理）';
            case 'pending': return '退款处理中';
            case 'failed': return '退款异常（需核查）';
            case 'unknown': return '退款结果待核实';
            default: return '';
        }
    }

    public static function accountingLabel(string $accountingStatus, string $walletCleanupStatus = ''): string
    {
        switch ($walletCleanupStatus) {
            case 'deducted': return '本单对应实付金额已扣减';
            case 'pending': return '钱包余额待处理';
            case 'skipped_insufficient': return '余额不足，本次未扣减';
            case 'not_applicable': return '套餐购买不扣余额';
        }
        if ($accountingStatus === 'manual_pending') return '历史退款账务待处理';
        if ($accountingStatus === 'manual_done') return '历史退款账务已人工处理';
        return '';
    }

    private static function schemaStatus(Database $db): array
    {
        try {
            $rows = $db->query(
                "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('kwx_original_payment_refunds','kwx_original_payment_refund_confirmations')"
            );
        } catch (Throwable $e) {
            $rows = false;
        }
        if (!is_array($rows)) return ['ready'=>false, 'reason'=>'schema_check_failed', 'message'=>'无法核对退款数据库表，请检查当前网站数据库连接及权限'];
        $missing = array_values(array_diff(self::REQUIRED_TABLES, array_column($rows, 'TABLE_NAME')));
        if ($missing) return ['ready'=>false, 'reason'=>'migration_required', 'message'=>'退款数据库未完整升级，请在当前网站所用数据库执行新版升级 SQL', 'missing_tables'=>$missing];
        try {
            $columns = $db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='kwx_original_payment_refunds'");
        } catch (Throwable $e) {
            $columns = false;
        }
        if (!is_array($columns)) return ['ready'=>false, 'reason'=>'schema_check_failed', 'message'=>'无法核对退款账务字段，请检查当前网站数据库连接及权限'];
        $missingColumns = array_values(array_diff(self::REQUIRED_COLUMNS, array_column($columns, 'COLUMN_NAME')));
        if ($missingColumns) return ['ready'=>false, 'reason'=>'migration_required', 'message'=>'退款数据库未添加新版账务字段，请执行退款升级 SQL', 'missing_columns'=>$missingColumns];
        return ['ready'=>true, 'reason'=>'ready', 'message'=>'退款数据表已就绪'];
    }

    public static function schemaReady(Database $db): bool
    {
        return self::schemaStatus($db)['ready'];
    }

    /**
     * Match the deployed site's legacy current-token scheme when session_expires
     * genuinely does not exist. Do not silently fall back if schema checking fails.
     * When the expiry column exists, expiration is mandatory. Ambiguous sessions
     * are always denied, and only role 1/2 with a positive UID may act.
     */
    public static function inspectAdmin(Database $db, string $sessionToken): array
    {
        $out = ['admin'=>null, 'session_schema'=>'unknown', 'reason'=>'session_check_failed', 'message'=>'无法校验管理员会话'];
        if ($sessionToken === '') {
            $out['reason'] = 'no_session';
            $out['message'] = '未登录或会话已失效，请重新登录后台';
            return $out;
        }
        try {
            $rows = $db->query(
                "SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='admin_users' AND COLUMN_NAME='session_expires' LIMIT 1"
            );
            if (!is_array($rows)) return $out;
            $hasExpiry = count($rows) === 1;
            $out['session_schema'] = $hasExpiry ? 'expiring_token' : 'legacy_current_token';
            $sql = 'SELECT uid, role_id' . ($hasExpiry ? ', (session_expires > NOW()) AS valid_expiry' : '')
                . ' FROM admin_users WHERE session_token = ? AND BINARY session_token = BINARY ? LIMIT 2';
            $rows = $db->query($sql, [$sessionToken, $sessionToken]);
            if (!is_array($rows)) return $out;
            if (count($rows) !== 1) {
                $out['reason'] = count($rows) > 1 ? 'ambiguous_session' : 'expired_session';
                $out['message'] = count($rows) > 1 ? '当前管理员会话不唯一，请退出并重新登录；若仍异常请联系维护人员' : '管理员会话无效，请重新登录后台';
                return $out;
            }
            if ($hasExpiry && (int)($rows[0]['valid_expiry'] ?? 0) !== 1) {
                $out['reason'] = 'expired_session';
                $out['message'] = '管理员会话已过期，请重新登录后台';
                return $out;
            }
            if (!in_array((int)($rows[0]['role_id'] ?? 0), [1,2], true) || (int)($rows[0]['uid'] ?? 0) <= 0) {
                $out['reason'] = 'not_admin';
                $out['message'] = '当前账号不是有效的管理员账号';
                return $out;
            }
            $out['admin'] = ['uid'=>$rows[0]['uid'], 'role_id'=>$rows[0]['role_id']];
            $out['reason'] = 'ready';
            $out['message'] = '退款管理员会话校验通过';
            return $out;
        } catch (Throwable $e) {
            return $out;
        }
    }

    public static function activeAdmin(Database $db, string $sessionToken): ?array
    {
        return self::inspectAdmin($db, $sessionToken)['admin'];
    }

    /** Admin-only status. The caller must have already checked the base role. */
    public static function diagnostics(Database $db, array $session, array $user): array
    {
        $out = ['version'=>self::VERSION, 'mode'=>self::MODE, 'ready'=>false, 'enabled'=>false, 'session_schema'=>$session['session_schema'], 'reason'=>$session['reason'], 'message'=>$session['message']];
        if ($session['admin'] === null) return $out;
        if ((int)$session['admin']['uid'] !== (int)($user['uid'] ?? 0)
            || (int)$session['admin']['role_id'] !== (int)($user['role_id'] ?? 0)) {
            $out['reason'] = 'session_mismatch';
            $out['message'] = '管理员会话与当前登录账号不符，请重新登录';
            return $out;
        }
        $schema = self::schemaStatus($db);
        $out = array_merge($out, $schema);
        if (!$out['ready']) return $out;
        $out['enabled'] = self::enabled();
        $out['reason'] = $out['enabled'] ? 'ready' : 'switch_off';
        $out['message'] = $out['enabled'] ? '原路退款已启用，可按订单核对并二次确认；退款处理中可自动核实或手动查询' : '原路退款已安装，但新版安全开关未启用或PHP无法读取，只能预核对，不能提交真实退款';
        return $out;
    }
}
