<?php
require_once __DIR__ . '/../auth/_common.php';
require_once __DIR__ . '/../lib/venue_scope.php';
require_once __DIR__ . '/../lib/vehicle_deletion.php';
require_once __DIR__ . '/VehicleTypeDefaults.php';
auth_json_headers();

$database = new Database();

function jsonOut($code, $msg, $data = []) {
    echo json_encode([
        'code' => $code,
        'msg'  => $msg,
        'data' => $data
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function insertAssoc(Database $database, string $table, array $data): void
{
    if (empty($data)) {
        throw new Exception($table . ' 插入数据不能为空');
    }

    $allowTables = [
        'vehicle_control_settings',
    ];

    if (!in_array($table, $allowTables, true)) {
        throw new Exception('不允许插入该表：' . $table);
    }

    $columns = array_keys($data);

    foreach ($columns as $column) {
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $column)) {
            throw new Exception('非法字段名：' . $column);
        }
    }

    $columnSql = '`' . implode('`,`', $columns) . '`';
    $placeholderSql = implode(',', array_fill(0, count($columns), '?'));

    $sql = "INSERT INTO `{$table}` ({$columnSql}) VALUES ({$placeholderSql})";

    $stmt = $database->prepare($sql);
    if (!$stmt) {
        throw new Exception($table . ' 插入语句准备失败');
    }

    $types = '';
    $values = [];

    foreach ($data as $value) {
        if (is_int($value)) {
            $types .= 'i';
            $values[] = $value;
        } elseif (is_float($value)) {
            $types .= 'd';
            $values[] = $value;
        } else {
            $types .= 's';
            $values[] = $value === null ? null : (string)$value;
        }
    }

    $refs = [];
    foreach ($values as $key => $value) {
        $refs[$key] = &$values[$key];
    }

    if (!$stmt->bind_param($types, ...$refs)) {
        throw new Exception($table . ' 参数绑定失败');
    }

    if (!$stmt->execute()) {
        throw new Exception($table . ' 插入失败：' . $stmt->error);
    }
}
/**
 * 保留空行位置拆分
 */
function splitLinesKeepPosition($text) {
    $text = str_replace(["\r\n", "\r"], "\n", (string)$text);
    return explode("\n", $text);
}

/**
 * 构建逐行数据
 * 规则：
 * - serial_number 是主列，只有 serial_number 非空才算一条有效设备
 * - image_device_serial / rtc_user_id 按原始行号与 serial_number 对齐
 * - 如果某行 serial 为空，但 image/rtc 有值，则视为错位输入
 */
function buildInputRows($serialText, $imageText, $rtcText) {
    $serialLines = splitLinesKeepPosition($serialText);
    $imageLines  = splitLinesKeepPosition($imageText);
    $rtcLines    = splitLinesKeepPosition($rtcText);

    $maxLines = max(count($serialLines), count($imageLines), count($rtcLines));

    $rows = [];
    $orphanLines = [];

    for ($i = 0; $i < $maxLines; $i++) {
        $serial = trim($serialLines[$i] ?? '');
        $image  = trim($imageLines[$i] ?? '');
        $rtc    = trim($rtcLines[$i] ?? '');

        if ($serial === '') {
            if ($image !== '' || $rtc !== '') {
                $orphanLines[] = [
                    'line_no' => $i + 1,
                    'image_device_serial' => $image,
                    'rtc_user_id' => $rtc
                ];
            }
            continue;
        }

        $rows[] = [
            'line_no' => $i + 1,
            'serial_number' => $serial,
            'image_device_serial_raw' => $image,
            'rtc_user_id_raw' => $rtc
        ];
    }

    return [
        'rows' => $rows,
        'orphan_lines' => $orphanLines
    ];
}

/**
 * DN 同步过来的图像设备序列号解析规则
 * 1. 先按 device_information.id 查
 * 2. 查不到再按 device_information.room_id 查
 * 3. 查到则统一返回对应 id
 * 4. 两边都查不到，则保持原值（兼容旧逻辑）
 */
function resolveImageDeviceSerialForAdd(Database $database, string $inputValue): array {
    $inputValue = trim($inputValue);

    if ($inputValue === '') {
        return [
            'original' => '',
            'final' => '',
            'matched' => false,
            'matched_by' => null,
            'resolved_id' => null,
            'room_id' => null
        ];
    }

    $byId = $database->query(
        "SELECT id, room_id FROM device_information WHERE CAST(id AS CHAR) = ? LIMIT 1",
        [$inputValue]
    );

    if (!empty($byId)) {
        return [
            'original' => $inputValue,
            'final' => (string)$byId[0]['id'],
            'matched' => true,
            'matched_by' => 'id',
            'resolved_id' => (string)$byId[0]['id'],
            'room_id' => (string)$byId[0]['room_id']
        ];
    }

    $byRoomId = $database->query(
        "SELECT id, room_id FROM device_information WHERE CAST(room_id AS CHAR) = ? LIMIT 1",
        [$inputValue]
    );

    if (!empty($byRoomId)) {
        return [
            'original' => $inputValue,
            'final' => (string)$byRoomId[0]['id'],
            'matched' => true,
            'matched_by' => 'room_id',
            'resolved_id' => (string)$byRoomId[0]['id'],
            'room_id' => (string)$byRoomId[0]['room_id']
        ];
    }

    return [
        'original' => $inputValue,
        'final' => $inputValue,
        'matched' => false,
        'matched_by' => null,
        'resolved_id' => null,
        'room_id' => null
    ];
}
/**
 * 根据图像设备序列号判断图传类型
 * vehicles.image_transmission_type：0=unknown; 1=zego; 2=yl; 3=ch; 4=xm
 * 规则优先级：YL/ch 前缀 > ZEGO 数字房间号 > XM 字母数字混合乱码
 */
function detectImageTransmissionTypeForAdd(string $rawImage, array $resolved = []): int
{
    $rawImage = trim($rawImage);

    // 如果匹配到了 device_information，优先用 room_id 判断
    // 因为 final/resolved_id 只是数据库 id，不一定是真正图传房间号
    $roomId = isset($resolved['room_id']) ? trim((string)$resolved['room_id']) : '';

    if ($roomId !== '') {
        $value = $roomId;
    } else {
        $value = $rawImage;
    }

    if ($value === '') {
        return 0;
    }

    if (preg_match('/^YL/i', $value)) {
        return 2; // yl
    }

    if (preg_match('/^ch/i', $value)) {
        return 3; // ch
    }

    if (preg_match('/^[0-9]+$/', $value) && strlen($value) < 8) {
        return 1; // zego
    }

    if (preg_match('/[A-Za-z]/', $value) && preg_match('/[0-9]/', $value)) {
        return 4; // xm
    }

    return 0;
}

function imageTransmissionTypeNameForAdd(int $type): string
{
    $map = [
        0 => 'unknown',
        1 => 'zego',
        2 => 'yl',
        3 => 'ch',
        4 => 'xm',
    ];
    return $map[$type] ?? 'unknown';
}
/**
 * 提取重复设备序列号
 */
function findDuplicateSerials(array $rows): array {
    $counter = [];
    foreach ($rows as $row) {
        $sn = $row['serial_number'];
        $key = strtolower($sn);
        if (!isset($counter[$key])) $counter[$key] = ['serial' => $sn, 'count' => 0];
        $counter[$key]['count']++;
    }

    $duplicates = [];
    foreach ($counter as $entry) {
        if ($entry['count'] > 1) {
            $duplicates[] = $entry['serial'];
        }
    }
    return $duplicates;
}

function requireDeviceRestoreOperator(Database $db): array
{
    $token = $_COOKIE[AUTH_COOKIE] ?? '';
    if (!is_string($token) || $token === '') throw new DomainException('请登录管理员账号后恢复设备');

    $expires = auth_has_column($db, 'admin_users', 'session_expires') ? ' AND session_expires > NOW()' : '';
    $rows = $db->query(
        'SELECT id, username, role_id FROM admin_users WHERE session_token = ?' . $expires . ' LIMIT 1',
        [$token]
    );
    if ($rows === false) throw new RuntimeException('读取设备恢复操作人失败');
    if (!$rows || !venue_scope_is_platform_admin($rows[0])) {
        throw new DomainException('仅平台管理员可恢复已删除设备');
    }
    return $rows[0];
}

// 接收前端输入
$serial_number_str      = $_POST['serial_number'] ?? '';
$image_device_serial_str = $_POST['image_device_serial'] ?? '';
$rtc_user_id_str        = $_POST['rtc_user_id'] ?? '';

$bind_site      = isset($_POST['bind_site']) && $_POST['bind_site'] !== '' ? (int)$_POST['bind_site'] : 0;
$sharing_status = $_POST['sharing_status'] ?? '正在共享';
$name           = trim($_POST['name'] ?? '');
$photo_url      = $_POST['photo_url'] ?? 'https://app.kwxapp.cn/img/m1282.jpg';
$car_type       = isset($_POST['car_type']) && $_POST['car_type'] !== '' ? (int)$_POST['car_type'] : 1;
$uid            = isset($_POST['uid']) && $_POST['uid'] !== '' ? (int)$_POST['uid'] : 10015;
$throttle_max   = isset($_POST['throttle_max']) && $_POST['throttle_max'] !== '' ? (int)$_POST['throttle_max'] : 1640;
$throttle_min   = isset($_POST['throttle_min']) && $_POST['throttle_min'] !== '' ? (int)$_POST['throttle_min'] : 1305;
$direction      = $_POST['direction'] ?? 'true';

// 基础必填检查
if ($name === '' || $bind_site <= 0) {
    jsonOut(1002, '缺少必要参数', []);
}

// 车型白名单由 VehicleTypeDefaults 统一维护；car_type=11 为简化版挖掘机。
$vehicleTypeMap = getVehicleTypeMap();
if (!isset($vehicleTypeMap[$car_type])) {
    jsonOut(1002, '不支持的车辆类型 car_type=' . $car_type, []);
}

// 如果前端没有传图片，则按车型取默认图片。car_type=11 会复用普通挖掘机图片。
if (trim((string)$photo_url) === '') {
    $photo_url = getVehiclePhotoUrlByType($car_type);
}

// 构建逐行数据
$built = buildInputRows($serial_number_str, $image_device_serial_str, $rtc_user_id_str);
$rows = $built['rows'];
$orphanLines = $built['orphan_lines'];

if (empty($rows)) {
    jsonOut(1002, '至少需要填写一行有效的设备序列号', []);
}

if (!empty($orphanLines)) {
    $msgs = array_map(function ($item) {
        return '第 ' . $item['line_no'] . ' 行：设备序列号为空，但填写了图像设备序列号或 rtc_user_id';
    }, array_slice($orphanLines, 0, 10));

    jsonOut(1002, "存在未对齐的填写：\n" . implode("\n", $msgs), [
        'orphan_lines' => $orphanLines
    ]);
}

// 检查本次输入里设备序列号自己有没有重复
$duplicateSerials = findDuplicateSerials($rows);
if (!empty($duplicateSerials)) {
    jsonOut(1002, '你本次输入的设备序列号里有重复：' . implode(', ', $duplicateSerials), [
        'duplicate_serials' => $duplicateSerials
    ]);
}

$confirmedIds = $_POST['restore_deletion_ids'] ?? [];
if (!is_array($confirmedIds)) jsonOut(1002, '恢复确认信息无效，请重新提交');
foreach ($confirmedIds as $id) {
    if (!is_string($id) || !preg_match('/^[1-9][0-9]{0,19}$/D', $id)) {
        jsonOut(1002, '恢复确认信息无效，请重新提交');
    }
}
$confirmedIds = array_values(array_unique($confirmedIds));
sort($confirmedIds, SORT_STRING);

// 先做图像设备序列号解析，并验证 rtc_user_id 的可入库性
$preparedRows = [];
$resolvedImageDetails = [];
$unresolvedImageInputs = [];
$rtcWriteErrors = [];

foreach ($rows as $row) {
    $rawImage = $row['image_device_serial_raw'];
    $rawRtc   = $row['rtc_user_id_raw'];

    $resolved = resolveImageDeviceSerialForAdd($database, $rawImage);
    $imageTransmissionType = detectImageTransmissionTypeForAdd($rawImage, $resolved);

    if ($rawRtc !== '') {
        if ($rawImage === '') {
            $rtcWriteErrors[] = [
                'line_no' => $row['line_no'],
                'serial_number' => $row['serial_number'],
                'rtc_user_id' => $rawRtc,
                'reason' => '该行填写了 rtc_user_id，但未填写图像设备序列号'
            ];
        } elseif (!$resolved['matched']) {
            $rtcWriteErrors[] = [
                'line_no' => $row['line_no'],
                'serial_number' => $row['serial_number'],
                'image_device_serial' => $rawImage,
                'rtc_user_id' => $rawRtc,
                'reason' => '图像设备序列号未匹配到 device_information.id 或 room_id，无法回写 rtc_user_id'
            ];
        }
    }

    if ($rawImage !== '' && !$resolved['matched']) {
        $unresolvedImageInputs[] = $rawImage;
    }

    $preparedRows[] = [
        'line_no' => $row['line_no'],
        'serial_number' => $row['serial_number'],
        'image_device_serial_raw' => $rawImage,
        'image_device_serial_final' => $resolved['final'],
        'rtc_user_id_raw' => $rawRtc,
        'resolved_image' => $resolved,
        'image_transmission_type' => $imageTransmissionType,
        'image_transmission_type_name' => imageTransmissionTypeNameForAdd($imageTransmissionType),
    ];

    $resolvedImageDetails[] = [
        'line_no' => $row['line_no'],
        'serial_number' => $row['serial_number'],
        'original' => $resolved['original'],
        'final' => $resolved['final'],
        'matched' => $resolved['matched'],
        'matched_by' => $resolved['matched_by'],
        'resolved_id' => $resolved['resolved_id'],
        'room_id' => $resolved['room_id'],
        'rtc_user_id_input' => $rawRtc
    ];
}

if (!empty($rtcWriteErrors)) {
    $msgs = array_map(function ($item) {
        return '第 ' . $item['line_no'] . ' 行：' . $item['reason'];
    }, array_slice($rtcWriteErrors, 0, 10));

    jsonOut(1002, "以下行的 rtc_user_id 无法入库：\n" . implode("\n", $msgs), [
        'rtc_write_errors' => $rtcWriteErrors,
        'resolved_image_details' => $resolvedImageDetails
    ]);
}

$connection = $database->getConnection();
$transaction = false;
try {
    $canRestore = venue_scope_has_column($database, 'vehicle_deletion_logs', 'restored_at');
    if (!$connection->begin_transaction()) throw new RuntimeException('开启设备录入事务失败');
    $transaction = true;

    // 恢复和删除都先锁定原设备，再判断删除状态。
    $restoreColumns = $canRestore ? ', d.id AS deletion_id, d.venue_name AS old_venue_name' : '';
    $restoreJoin = $canRestore
        ? 'LEFT JOIN vehicle_deletion_logs d ON d.vehicle_id = v.id AND d.restored_at IS NULL'
        : '';
    $existingSerials = [];
    $restoreRows = [];
    $restoreCandidates = [];
    foreach ($preparedRows as $index => $row) {
        $matches = $database->query(
            "SELECT v.id, v.serial_number, v.name, v.bind_site, v.status, v.driver_id, v.Reservation_lock,
                    v.is_banned, v.image_device_serial, v.image_transmission_type{$restoreColumns}
             FROM vehicles v {$restoreJoin} WHERE v.serial_number = ? LIMIT 1 FOR UPDATE",
            [$row['serial_number']]
        );
        if ($matches === false) throw new RuntimeException('检查设备序列号失败');
        if (!$matches) continue;
        $vehicle = $matches[0];
        if (!isset($vehicle['deletion_id'])) {
            $existingSerials[] = $row['serial_number'];
            continue;
        }
        $restoreRows[$index] = $vehicle;
        $restoreCandidates[] = [
            'deletion_id' => (string)$vehicle['deletion_id'],
            'serial_number' => $vehicle['serial_number'],
            'device_name' => $vehicle['name'],
            'venue_name' => $vehicle['old_venue_name'] ?: $vehicle['bind_site'],
        ];
    }
    if ($existingSerials) {
        $connection->rollback();
        jsonOut(1003, '以下设备序列号已存在：' . implode(', ', $existingSerials), [
            'existing_serials' => $existingSerials
        ]);
    }

    $operator = null;
    if ($restoreCandidates || $confirmedIds) {
        $operator = requireDeviceRestoreOperator($database);
        $expectedIds = array_column($restoreCandidates, 'deletion_id');
        sort($expectedIds, SORT_STRING);
        if ($confirmedIds !== $expectedIds) {
            $connection->rollback();
            if (!$restoreCandidates) jsonOut(1003, '设备删除状态已变化，请重新提交');
            jsonOut(1004, '发现已删除的设备，请确认恢复', ['restore_candidates' => $restoreCandidates]);
        }
    }

    $vehiclesStmt = $database->prepare("
        INSERT INTO vehicles
        (serial_number, name, sharing_status, share_name, photo_url, bind_site, uid, image_device_serial, image_transmission_type)
        VALUES (?,?,?,?,?,?,?,?,?)
    ");
    $updateRtcStmt = $database->prepare("UPDATE device_information SET rtc_user_id = ? WHERE id = ?");

    $restoredSerials = [];
    foreach ($preparedRows as $index => $row) {
        $serialNumber = $row['serial_number'];
        $currentName = $name . ($index + 1);
        $imageDeviceSerial = $row['image_device_serial_final'];
        $rtcUserId = $row['rtc_user_id_raw'];
        $imageTransmissionType = (int)$row['image_transmission_type'];

        $vehicle = $restoreRows[$index] ?? null;
        $hasControls = false;
        if ($vehicle) {
            kwx_vehicle_require_idle($database, $vehicle, '恢复');
            $serialNumber = $vehicle['serial_number'];
            if ($row['image_device_serial_raw'] === '') {
                $imageDeviceSerial = $vehicle['image_device_serial'];
                $imageTransmissionType = (int)$vehicle['image_transmission_type'];
                $resolvedImageDetails[$index]['final'] = $imageDeviceSerial;
            }
            $banned = (int)$vehicle['is_banned'] === 1;
            $updated = $database->query(
                'UPDATE vehicles SET name = ?, share_name = ?, photo_url = ?, bind_site = ?, uid = ?,
                         image_device_serial = ?, image_transmission_type = ?, sharing_status = ?, start_status = ?
                 WHERE id = ?',
                [$currentName, $currentName, $photo_url, $bind_site, $uid, $imageDeviceSerial,
                 $imageTransmissionType, $banned ? '未共享' : $sharing_status, $banned ? 'false' : 'true', (int)$vehicle['id']],
                true
            );
            if ($updated === false) throw new RuntimeException('恢复设备资料失败');

            $logged = $database->query(
                'UPDATE vehicle_deletion_logs SET restored_at = NOW(), restored_by_id = ?, restored_by_name = ?
                 WHERE id = ? AND vehicle_id = ? AND restored_at IS NULL',
                [(int)$operator['id'], $operator['username'], (string)$vehicle['deletion_id'], (int)$vehicle['id']],
                true
            );
            if ($logged !== 1) throw new DomainException('设备删除状态已变化，请重新提交');
            $controls = $database->query(
                'SELECT id FROM vehicle_control_settings WHERE serial_number = ? LIMIT 1 FOR UPDATE',
                [$serialNumber]
            );
            if ($controls === false) throw new RuntimeException('读取设备控制配置失败');
            $hasControls = (bool)$controls;
            $restoredSerials[] = $serialNumber;
        } else {
            $vehiclesStmt->bind_param(
                "sssssiisi", $serialNumber, $currentName, $sharing_status, $currentName,
                $photo_url, $bind_site, $uid, $imageDeviceSerial, $imageTransmissionType
            );
            if (!$vehiclesStmt->execute()) {
                throw new RuntimeException('插入设备失败：' . $vehiclesStmt->error, $vehiclesStmt->errno);
            }
        }

        // 原设备已有的控制配置包含现场校准参数，恢复时直接沿用。
        if (!$hasControls) {
            $controlSettingsData = buildVehicleControlSettingsData(
                $serialNumber,
                $car_type,
                ['throttle_max' => $throttle_max, 'throttle_min' => $throttle_min, 'direction' => $direction]
            );
            insertAssoc($database, 'vehicle_control_settings', $controlSettingsData);
        }
        if ($rtcUserId !== '' && !empty($row['resolved_image']['resolved_id'])) {
            $resolvedId = (int)$row['resolved_image']['resolved_id'];
            $updateRtcStmt->bind_param("si", $rtcUserId, $resolvedId);
            if (!$updateRtcStmt->execute()) {
                throw new RuntimeException('回写 device_information.rtc_user_id 失败：' . $updateRtcStmt->error);
            }
        }
    }

    if (!$connection->commit()) throw new RuntimeException('提交设备录入失败');
    $transaction = false;

    $msg = '新设备已成功添加！';
    if ($restoredSerials) {
        $addedCount = count($preparedRows) - count($restoredSerials);
        $msg = '已恢复 ' . count($restoredSerials) . ' 台设备' . ($addedCount ? '，新增 ' . $addedCount . ' 台设备。' : '。');
    }
    if ($unresolvedImageInputs) {
        $msg .= ' 以下图像设备序列号未匹配到图传记录，已按输入值保存：'
             . implode(', ', array_values(array_unique($unresolvedImageInputs)));
    }

    jsonOut(200, $msg, [
        'restored_serials' => $restoredSerials,
        'resolved_image_details' => $resolvedImageDetails,
        'unresolved_image_inputs' => array_values(array_unique($unresolvedImageInputs))
    ]);

} catch (Throwable $e) {
    if ($transaction) $connection->rollback();
    if ($e instanceof DomainException) jsonOut(1003, $e->getMessage());
    error_log('KWX device add/restore: ' . $e->getMessage());
    if ((int)$e->getCode() === 1062) jsonOut(1003, '设备序列号或控制配置已存在，请核对后重试');
    jsonOut(1003, '设备保存失败，请核对场地、绑定 UID 和图传信息后重试');
}
