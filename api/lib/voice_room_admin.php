<?php
/**
 * KWX 管理端：普通开播权限和限时违规独立，旧 APP 继续读取有效封禁标记。
 * 所有状态写入统一锁定 venues，再访问 voice_room_ban_records。
 */
class KwxVoiceRoomAdminException extends RuntimeException {}

function kwxVoiceRoomAdminQuery($conn, $sql, $types = '', array $params = [], $read = false)
{
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException('语音房数据库操作失败');
    }
    try {
        if ($types !== '' && !$stmt->bind_param($types, ...$params)) {
            throw new RuntimeException('语音房参数绑定失败');
        }
        if (!$stmt->execute()) {
            throw new RuntimeException('语音房数据库执行失败');
        }
        if ($read) {
            $result = $stmt->get_result();
            if (!$result) {
                throw new RuntimeException('语音房数据库读取失败');
            }
            return $result->fetch_all(MYSQLI_ASSOC);
        }
        return $stmt->affected_rows;
    } finally {
        $stmt->close();
    }
}

function kwxVoiceRoomAdminActive($conn, $venueId)
{
    $rows = kwxVoiceRoomAdminQuery($conn,
        'SELECT id, ban_end_time FROM voice_room_ban_records
         WHERE venue_id = ? AND status = 1 AND ban_end_time > NOW()
         ORDER BY ban_end_time DESC, id DESC LIMIT 1 FOR UPDATE', 'i', [$venueId], true);
    return $rows[0] ?? null;
}

function kwxVoiceRoomAdminClose($conn, array $venue, array $user, $remark, $manualPermission)
{
    $venueId = (int)$venue['id'];
    // 普通场地仍保持休息状态；直播中转为营业状态，不影响其他场地设置。
    $newStatus = (int)$venue['venue_status_num'] === 1 ? 1 : 0;
    kwxVoiceRoomAdminQuery($conn,
        'UPDATE venues SET anchor_live_enabled = ?, is_voice_room_banned = 1,
         is_live = 0, venue_status_num = ?, is_recommend = 0, live_marked_at = NULL,
         need_live_review = 0, live_review_priority = 0 WHERE id = ?',
        'iii', [$manualPermission, $newStatus, $venueId]);

    // 即使原状态已是关播，也明确记录本次后台强制关闭，以结束可能尚未闭合的计费区间。
    $operatorUid = (int)($user['uid'] ?? 0);
    $ip = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    $agent = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
    if ($operatorUid <= 0 && !empty($user['id'])) {
        $remark .= '（后台ID:' . (int)$user['id'] . '）';
    }
    kwxVoiceRoomAdminQuery($conn,
        'INSERT INTO venue_live_status_logs
         (venue_id, action, old_is_live, new_is_live, old_venue_status_num,
          new_venue_status_num, operator_uid, remark, ip, user_agent)
         VALUES (?, 0, ?, 0, ?, ?, ?, ?, ?, ?)',
        'iiiiisss', [$venueId, (int)$venue['is_live'], (int)$venue['venue_status_num'],
        $newStatus, $operatorUid, $remark, $ip, $agent]);
}

/**
 * 数据库提交后再发信令。信令成功不代表客户端一定已停止推流。
 * 对房间生命周期 key 做条件删除，不误删在发送过程中产生的新房间记录。
 */
function kwxVoiceRoomAdminNotify($conn, array $venue, $reason)
{
    $roomId = trim((string)($venue['venue_room_id'] ?? ''));
    if ($roomId === '') {
        return ['ok' => false, 'message' => '场地未配置语音房房间号'];
    }
    $redis = null;
    $snapshot = null;
    $key = 'zego_room_alive_' . $roomId;
    try {
        $rows = kwxVoiceRoomAdminQuery($conn,
            'SELECT is_voice_room_banned FROM venues WHERE id = ? LIMIT 1',
            'i', [(int)$venue['id']], true);
        if (!$rows || (int)$rows[0]['is_voice_room_banned'] !== 1) {
            return ['ok' => false, 'message' => '场地限制已变化，未发送旧关播通知'];
        }
        if (class_exists('Redis')) {
            try {
                $redis = new Redis();
                if (@$redis->connect('127.0.0.1', 6379, 1.5) && $redis->select(7)) {
                    $snapshot = $redis->get($key);
                } else {
                    $redis = null;
                }
            } catch (Throwable $e) {
                $redis = null;
            }
        }
        // 内部 PHP 直接调用既有 ZEGO 信令，不经公开 HTTP，也不传递管理员会话。
        if (!defined('KWX_VOICE_ROOM_SIGNAL_LIBRARY_ONLY')) {
            define('KWX_VOICE_ROOM_SIGNAL_LIBRARY_ONLY', true);
        }
        require_once __DIR__ . '/../devMgr/send_voice_room_ban_message.php';
        if (trim((string)($venue['zego_appid'] ?? '')) !== ''
            && (string)$venue['zego_appid'] !== (string)ZEGO_APP_ID) {
            return ['ok' => false, 'message' => '当前场地即构应用与信令配置不匹配'];
        }
        $message = 'VOICE_ROOM_BAN#1#' . $reason;
        if (strlen($message) > 1024) {
            return ['ok' => false, 'message' => '关播通知内容过长'];
        }
        $result = sendCustomCommand($roomId, DEFAULT_FROM_USER_ID, $message);
        $success = !empty($result['success']);
        writeVoiceRoomBanLog($success ? 'VOICE_ROOM_ADMIN_CLOSE_SUCCESS' : 'VOICE_ROOM_ADMIN_CLOSE_FAIL', [
            'venue_id' => (int)$venue['id'], 'room_id' => $roomId,
            'http_code' => $result['http_code'] ?? 0
        ]);
        if ($success && $redis && is_string($snapshot)) {
            try {
                $lua = "if redis.call('GET',KEYS[1]) == ARGV[1] then return redis.call('DEL',KEYS[1]) else return 0 end";
                $redis->eval($lua, [$key, $snapshot], 1);
            } catch (Throwable $e) {
                error_log('KWX voice room alive cache cleanup failed venue=' . (int)$venue['id']);
            }
        }
        return ['ok' => $success, 'message' => $success ? '实时关播通知已发送' : '实时关播通知发送失败'];
    } catch (Throwable $e) {
        error_log('KWX voice room notification failed venue=' . (int)$venue['id']);
        return ['ok' => false, 'message' => '实时关播通知发送失败'];
    } finally {
        if ($redis) {
            try { $redis->close(); } catch (Throwable $ignored) {}
        }
    }
}

function kwxVoiceRoomAdminAction($database, array $user, $action, array $input)
{
    if (!in_array((int)($user['role_id'] ?? 0), [1, 2], true)) {
        return ['code' => 403, 'msg' => '仅平台管理员可操作语音房权限和违规处罚'];
    }
    // 沿用后台会话；若生产环境启用 session_expires，额外检查未过期。
    if (function_exists('venue_scope_has_column') && venue_scope_has_column($database, 'admin_users', 'session_expires')) {
        $session = $_COOKIE['session_token'] ?? '';
        $valid = is_string($session) && $session !== ''
            ? $database->query('SELECT id FROM admin_users WHERE session_token = ? AND session_expires > NOW() LIMIT 1', [$session])
            : false;
        if (!$valid) {
            return ['code' => 403, 'msg' => '后台登录已过期，请重新登录'];
        }
    }
    if (($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') === 'cross-site') {
        return ['code' => 403, 'msg' => '不允许跨站提交语音房操作'];
    }
    $rawId = $input['venue_id'] ?? '';
    if ((!is_string($rawId) && !is_int($rawId))
        || !ctype_digit((string)$rawId) || (int)$rawId <= 0 || (int)$rawId > 2147483647) {
        return ['code' => 400, 'msg' => '场地ID无效'];
    }
    $venueId = (int)$rawId;
    $permission = null;
    $duration = 0;
    $reason = '';
    if ($action === 'set_anchor_live_enabled') {
        $raw = $input['anchor_live_enabled'] ?? null;
        if (!in_array($raw, [0, 1, '0', '1'], true)) {
            return ['code' => 400, 'msg' => '开播权限参数错误'];
        }
        $permission = (int)$raw;
        $reason = '已被管理员关播';
    } elseif ($action === 'set_voice_room_ban') {
        $raw = $input['ban_duration'] ?? null;
        $durations = [600,1800,3600,10800,21600,43200,86400,259200,604800,1296000,2592000,31536000];
        if ((!is_int($raw) && !is_string($raw)) || !ctype_digit((string)$raw)
            || !in_array((int)$raw, $durations, true)) {
            return ['code' => 400, 'msg' => '请选择有效的处罚时长'];
        }
        $duration = (int)$raw;
        $rawReason = $input['ban_reason'] ?? '';
        if (!is_string($rawReason)) {
            return ['code' => 400, 'msg' => '处罚原因格式错误'];
        }
        $reason = trim($rawReason);
        if ($reason === '') {
            $reason = '直播内容存在违规，已关闭语音房功能';
        }
        // 数据库为 VARCHAR(255)，信令最大 1024 字节；同时严格校验 UTF-8。
        if (!preg_match('/\A.{1,255}\z/us', $reason)
            || strlen('VOICE_ROOM_BAN#1#' . $reason) > 1024) {
            return ['code' => 400, 'msg' => '处罚原因不能超过255个字符且信令不能超过1024字节'];
        }
    } elseif ($action !== 'set_voice_room_unban') {
        return ['code' => 400, 'msg' => '不支持的语音房操作'];
    }

    $conn = $database->getConnection();
    $inTransaction = false;
    $notify = false;
    try {
        if (!$conn->begin_transaction()) {
            throw new RuntimeException('无法开始语音房事务');
        }
        $inTransaction = true;
        $rows = kwxVoiceRoomAdminQuery($conn,
            'SELECT id, venue_room_id, zego_appid, anchor_live_enabled, is_voice_room_banned,
                    is_live, venue_status_num FROM venues WHERE id = ? LIMIT 1 FOR UPDATE',
            'i', [$venueId], true);
        if (!$rows) {
            throw new KwxVoiceRoomAdminException('场地不存在', 404);
        }
        $venue = $rows[0];
        $manual = (int)$venue['anchor_live_enabled'] === 1 ? 1 : 0;

        // 先结束已到期的处罚记录，不改变其原定结束时间。
        kwxVoiceRoomAdminQuery($conn,
            'UPDATE voice_room_ban_records SET status = 2
             WHERE venue_id = ? AND status = 1 AND ban_end_time <= NOW()', 'i', [$venueId]);
        $active = kwxVoiceRoomAdminActive($conn, $venueId);
        $recordId = null;

        if ($action === 'set_voice_room_ban') {
            if ($active) {
                throw new KwxVoiceRoomAdminException('该语音房已有生效中的违规处罚，请先解除原处罚', 409);
            }
            // 处罚只限制有效开播标记，保留普通开播权限设置。
            kwxVoiceRoomAdminClose($conn, $venue, $user, '管理员违规关播', $manual);
            $operator = max(0, (int)($user['uid'] ?? 0));
            $changed = kwxVoiceRoomAdminQuery($conn,
                'INSERT INTO voice_room_ban_records
                 (venue_id, ban_duration, ban_start_time, ban_end_time, status, operator, ban_reason)
                 VALUES (?, ?, NOW(), DATE_ADD(NOW(), INTERVAL ? SECOND), 1, ?, ?)',
                'iiiis', [$venueId, $duration, $duration, $operator, $reason]);
            if ($changed !== 1) {
                throw new RuntimeException('处罚记录写入失败');
            }
            $recordId = $conn->insert_id;
            $active = kwxVoiceRoomAdminActive($conn, $venueId);
            if (!$active) {
                throw new RuntimeException('处罚记录复核失败');
            }
            $notify = true;
            $message = '语音房已违规关播并处罚';
        } elseif ($action === 'set_voice_room_unban') {
            // 仅结束违规记录，手动禁止开播不受影响。
            kwxVoiceRoomAdminQuery($conn,
                'UPDATE voice_room_ban_records SET status = 2,
                 ban_end_time = LEAST(ban_end_time, NOW()) WHERE venue_id = ? AND status = 1',
                'i', [$venueId]);
            $active = null;
            $effective = $manual === 0 ? 1 : 0;
            kwxVoiceRoomAdminQuery($conn,
                'UPDATE venues SET is_voice_room_banned = ? WHERE id = ?',
                'ii', [$effective, $venueId]);
            $message = $manual === 0 ? '违规处罚已解除，普通开播权限仍关闭' : '违规处罚已解除，主播可自行开播';
        } else {
            $manual = $permission;
            if ($permission === 0) {
                // 普通管理员关播只写直播操作流水，不写违规处罚表。
                kwxVoiceRoomAdminClose($conn, $venue, $user, '管理员关播', 0);
                $notify = true;
                $message = '已关闭主播开播权限';
            } else {
                $effective = $active ? 1 : 0;
                kwxVoiceRoomAdminQuery($conn,
                    'UPDATE venues SET anchor_live_enabled = 1, is_voice_room_banned = ? WHERE id = ?',
                    'ii', [$effective, $venueId]);
                $message = $active ? '开播权限已开启，违规处罚仍生效' : '开播权限已开启，主播可自行开播';
            }
        }
        if (!$conn->commit()) {
            throw new RuntimeException('提交语音房操作失败');
        }
        $inTransaction = false;
    } catch (Throwable $e) {
        if ($inTransaction) {
            try { $conn->rollback(); } catch (Throwable $ignored) {}
        }
        if ($e instanceof KwxVoiceRoomAdminException) {
            return ['code' => $e->getCode(), 'msg' => $e->getMessage()];
        }
        error_log('KWX voice room admin operation failed venue=' . $venueId . ' action=' . $action);
        return ['code' => 500, 'msg' => '语音房操作失败，请稍后重试'];
    }

    $effective = ($manual === 0 || $active !== null) ? 1 : 0;
    $data = [
        'venue_id' => $venueId, 'record_id' => $recordId,
        'anchor_live_enabled' => $manual, 'is_voice_room_banned' => $effective,
        'voice_room_ban_end_time' => $active['ban_end_time'] ?? null
    ];
    if ($notify) {
        try {
            $data['cache_result'] = removeVenueFromUserVenueListCaches($venueId);
        } catch (Throwable $e) {
            $data['cache_result'] = ['ok' => false, 'error' => '直播列表缓存清理失败'];
        }
        // 缓存故障不能阻止已提交的关播信令。
        $data['send_result'] = kwxVoiceRoomAdminNotify($conn, $venue, $reason);
        if (empty($data['send_result']['ok'])) {
            $message .= '；' . $data['send_result']['message'];
        }
    }
    return ['code' => 0, 'msg' => $message, 'data' => $data];
}
