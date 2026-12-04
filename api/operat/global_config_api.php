<?php
require_once __DIR__ . '/../auth/_common.php';

auth_json_headers();
$token = $_COOKIE[AUTH_COOKIE] ?? '';
if (!is_string($token) || $token === '') {
    auth_out(1001, '用户未登录或会话已过期');
}
$database = new Database();
$expiry = auth_has_column($database, 'admin_users', 'session_expires') ? ' AND session_expires > NOW()' : '';
$users = $database->query('SELECT * FROM admin_users WHERE session_token = ?' . $expiry . ' LIMIT 1', [$token]);
$user = $users[0] ?? null;
if (!$user || empty($user['role_id'])) {
    auth_out(1001, '用户未登录或会话已过期');
}
$isAdmin = in_array((int)$user['role_id'], [1, 2], true);

function gc_val($input, $key, $default = '')
{
    return isset($input[$key]) ? $input[$key] : $default;
}

function gc_int($input, $key, $default = 0)
{
    return intval($input[$key] ?? $default);
}

$action = $_GET['action'] ?? 'list';
// 新增和删除整条全局配置同样会影响赠送比例。
if (!$isAdmin && in_array($action, ['save_gift_ratio', 'gift_ratio_history', 'add', 'delete'], true)) {
    auth_out(403, '仅管理员可操作');
}

switch ($action) {
    case 'list':
        $configs = $database->query("SELECT * FROM global_config ORDER BY id ASC");
        if ($configs === false) {
            auth_out(500, '读取全局配置失败');
        }
        if (!$isAdmin) {
            foreach (array_keys($configs) as $i) {
                unset($configs[$i]['energy_gift_ratio']);
            }
        }
        echo json_encode(['code' => 0, 'msg' => '查询成功', 'data' => $configs, 'can_edit_gift_ratio' => $isAdmin], JSON_UNESCAPED_UNICODE);
        break;

    case 'save_gift_ratio':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            auth_out(405, '请通过保存按钮提交修改');
        }
        if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') {
            auth_out(415, '请使用 JSON 提交修改');
        }
        $input = json_decode(file_get_contents('php://input'), true);
        $id = $input['id'] ?? null;
        $newRatio = $input['energy_gift_ratio'] ?? null;
        if (!is_array($input) || !is_int($id) || $id < 1 || !array_key_exists('previous_ratio', $input)) {
            auth_out(400, '配置信息不完整，请刷新后重试');
        }
        if (!is_int($newRatio) || $newRatio < 0 || $newRatio > 2147483647) {
            auth_out(400, '请输入有效的非负整数百分比');
        }

        $conn = $database->getConnection();
        try {
            if (!$conn->begin_transaction()) {
                throw new RuntimeException('begin transaction');
            }
            $rows = $database->query('SELECT energy_gift_ratio FROM global_config WHERE id = ? FOR UPDATE', [$id]);
            if ($rows === false) {
                throw new RuntimeException('read config');
            }
            if (!$rows) {
                $conn->rollback();
                auth_out(404, '这条全局配置已不存在');
            }
            $oldRatio = $rows[0]['energy_gift_ratio'];
            $oldRatio = $oldRatio === null ? null : (int)$oldRatio;
            if ($newRatio === $oldRatio) {
                $conn->rollback();
                auth_out(0, '比例未变更', ['energy_gift_ratio' => $oldRatio]);
            }
            if ($input['previous_ratio'] !== $oldRatio) {
                $conn->rollback();
                auth_out(409, '比例已被其他管理员修改，已显示最新值，请核对后再保存', ['energy_gift_ratio' => $oldRatio]);
            }
            $logged = $database->query(
                'INSERT INTO energy_gift_ratio_log (config_id, old_ratio, new_ratio, admin_id, admin_username, changed_at_utc)
                 VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP())',
                [$id, $oldRatio, $newRatio, $user['id'], $user['username']], true
            );
            if ($logged !== 1) {
                throw new RuntimeException('write change log');
            }
            $updated = $database->query(
                'UPDATE global_config SET energy_gift_ratio = ?, updated_at = NOW() WHERE id = ?',
                [$newRatio, $id], true
            );
            if ($updated !== 1 || !$conn->commit()) {
                throw new RuntimeException('save config');
            }
        } catch (Throwable $e) {
            $conn->rollback();
            error_log('[energy_gift_ratio] ' . $e->getMessage());
            auth_out(500, '保存失败，请检查配置和修改记录表后重试');
        }
        auth_out(0, '比例已保存', ['energy_gift_ratio' => $newRatio]);

    case 'gift_ratio_history':
        $id = filter_var($_GET['id'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $before = filter_var($_GET['before'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($id === false || $before === false) {
            auth_out(400, '无效的配置或记录编号');
        }
        $historySql = 'SELECT id, old_ratio, new_ratio, admin_id, admin_username,
                              DATE_ADD(changed_at_utc, INTERVAL 8 HOUR) AS changed_at
                       FROM energy_gift_ratio_log WHERE config_id = ?';
        $params = [$id];
        if ($before > 0) {
            $historySql .= ' AND id < ?';
            $params[] = $before;
        }
        try {
            $rows = $database->query($historySql . ' ORDER BY id DESC LIMIT 21', $params);
            if ($rows === false) {
                throw new RuntimeException('read change log');
            }
        } catch (Throwable $e) {
            error_log('[energy_gift_ratio] ' . $e->getMessage());
            auth_out(500, '读取修改记录失败，请检查修改记录表');
        }
        auth_out(0, '查询成功', ['rows' => array_slice($rows, 0, 20), 'has_more' => count($rows) > 20]);

    case 'update':
        $input = json_decode(file_get_contents('php://input'), true);

        if (!is_array($input)) {
            echo json_encode(['code' => 400, 'msg' => '请求数据格式错误'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        if (array_key_exists('energy_gift_ratio', $input)) {
            auth_out($isAdmin ? 400 : 403, $isAdmin ? '请单独保存能量赠送比例' : '仅管理员可修改能量赠送比例');
        }
        $id = intval($input['id'] ?? 0);
        if ($id <= 0) {
            echo json_encode(['code' => 400, 'msg' => 'ID错误'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $sql = "UPDATE global_config SET 
            alipay_enabled = ?, 
            wechatpay_enabled = ?, 
            douyin_login_enabled = ?, 
            kuaishou_login_enabled = ?, 
            appleid_login_enabled = ?, 
            wechat_login_enabled = ?, 

            app_domain = ?, 
            control_port = ?, 
            control_domain = ?, 
            video_stream_domain = ?,

            latest_version = ?,
            ios_latest_version = ?,
            ios_url = ?,
            apk_url = ?,
            version_name = ?,
            ios_version_name = ?,
            announcement_id = ?,
            announcement_info = ?,
            is_updated = ?,
            ios_is_updated = ?,

            updated_at = NOW()
            WHERE id = ?";

        $params = [
            gc_int($input, 'alipay_enabled'),
            gc_int($input, 'wechatpay_enabled'),
            gc_int($input, 'douyin_login_enabled'),
            gc_int($input, 'kuaishou_login_enabled'),
            gc_int($input, 'appleid_login_enabled'),
            gc_int($input, 'wechat_login_enabled'),

            gc_val($input, 'app_domain'),
            gc_val($input, 'control_port'),
            gc_val($input, 'control_domain'),
            gc_val($input, 'video_stream_domain'),

            gc_val($input, 'latest_version'),
            gc_val($input, 'ios_latest_version'),
            gc_val($input, 'ios_url'),
            gc_val($input, 'apk_url'),
            gc_val($input, 'version_name'),
            gc_val($input, 'ios_version_name'),
            gc_val($input, 'announcement_id'),
            gc_val($input, 'announcement_info'),
            gc_int($input, 'is_updated'),
            gc_int($input, 'ios_is_updated'),

            $id
        ];

        $result = $database->query($sql, $params, true);

        echo json_encode([
            'code' => 0,
            'msg' => '更新成功',
            'affected' => $result
        ], JSON_UNESCAPED_UNICODE);
        break;

    case 'add':
        $input = json_decode(file_get_contents('php://input'), true);

        if (!is_array($input)) {
            echo json_encode(['code' => 400, 'msg' => '请求数据格式错误'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        if (array_key_exists('energy_gift_ratio', $input)) {
            auth_out(400, '请先创建配置，再单独保存能量赠送比例');
        }
        $sql = "INSERT INTO global_config (
            alipay_enabled,
            wechatpay_enabled,
            douyin_login_enabled,
            kuaishou_login_enabled,
            appleid_login_enabled,
            wechat_login_enabled,

            app_domain,
            control_port,
            control_domain,
            video_stream_domain,

            latest_version,
            ios_latest_version,
            ios_url,
            apk_url,
            version_name,
            ios_version_name,
            announcement_id,
            announcement_info,
            is_updated,
            ios_is_updated,

            created_at,
            updated_at
        ) VALUES (
            ?, ?, ?, ?, ?, ?,
            ?, ?, ?, ?,
            ?, ?, ?, ?, ?, ?, ?, ?, ?, ?,
            NOW(), NOW()
        )";

        $params = [
            gc_int($input, 'alipay_enabled'),
            gc_int($input, 'wechatpay_enabled'),
            gc_int($input, 'douyin_login_enabled'),
            gc_int($input, 'kuaishou_login_enabled'),
            gc_int($input, 'appleid_login_enabled'),
            gc_int($input, 'wechat_login_enabled'),

            gc_val($input, 'app_domain'),
            gc_val($input, 'control_port'),
            gc_val($input, 'control_domain'),
            gc_val($input, 'video_stream_domain'),

            gc_val($input, 'latest_version'),
            gc_val($input, 'ios_latest_version'),
            gc_val($input, 'ios_url'),
            gc_val($input, 'apk_url'),
            gc_val($input, 'version_name'),
            gc_val($input, 'ios_version_name'),
            gc_val($input, 'announcement_id'),
            gc_val($input, 'announcement_info'),
            gc_int($input, 'is_updated'),
            gc_int($input, 'ios_is_updated')
        ];

        $result = $database->query($sql, $params, true);
        $insertId = $database->getConnection()->insert_id;

        echo json_encode([
            'code' => 0,
            'msg' => '添加成功',
            'insert_id' => $insertId
        ], JSON_UNESCAPED_UNICODE);
        break;

    case 'delete':
        $id = intval($_GET['id'] ?? 0);

        if ($id === 0) {
            echo json_encode(['code' => 400, 'msg' => 'ID错误'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $sql = "DELETE FROM global_config WHERE id = ?";
        $result = $database->query($sql, [$id], true);

        echo json_encode([
            'code' => 0,
            'msg' => '删除成功',
            'affected' => $result
        ], JSON_UNESCAPED_UNICODE);
        break;

    default:
        echo json_encode(['code' => 404, 'msg' => '未知操作'], JSON_UNESCAPED_UNICODE);
        break;
}
