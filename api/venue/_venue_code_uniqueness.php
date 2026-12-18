<?php
/**
 * 新增/修改场地编码时共用 MySQL 连接级互斥锁。
 * 大区（venue_subtitle）允许多个场地共用；唯一标识必须全平台唯一。
 * 不同场地的大区与唯一标识不得交叉使用同一编码；同一个场地 ID 的两个编码允许相同。
 * 不为历史冲突自动更名，只校验本次实际变化的字段。
 *
 * 仅管理后台的新增/编辑入口调用此约束。必须使用同一个 Database 实例，
 * 从读取（生成/查重）直到 INSERT/UPDATE 完成不能提前释放锁。
 */
final class KwxVenueCodeBusyException extends RuntimeException
{
}

function kwxVenueCodeRules()
{
    return [
        'venue_subtitle' => ['label' => '场地副标题（大区）', 'format_code' => 1007],
        'venue_unique_subtitle' => ['label' => '场地唯一标识', 'format_code' => 1008],
    ];
}

function kwxVenueCodeField($field)
{
    if (!array_key_exists($field, kwxVenueCodeRules())) {
        throw new InvalidArgumentException('Unsupported venue code field');
    }
    return $field;
}

function kwxVenueCodeAcquire($database)
{
    $rows = $database->query('SELECT GET_LOCK(?, 5) AS acquired', ['kwx:venues:code-assignment:v1']);
    if (!is_array($rows) || count($rows) !== 1 || !array_key_exists('acquired', $rows[0]) || $rows[0]['acquired'] === null) {
        throw new RuntimeException('Cannot acquire venue code lock');
    }
    if ((int)$rows[0]['acquired'] !== 1) {
        throw new KwxVenueCodeBusyException('Venue code lock busy');
    }
}

function kwxVenueCodeRelease($database)
{
    try {
        $rows = $database->query('SELECT RELEASE_LOCK(?) AS released', ['kwx:venues:code-assignment:v1']);
        if (!is_array($rows) || (int)($rows[0]['released'] ?? 0) !== 1) {
            error_log('KWX venue code lock release not confirmed; connection close releases MySQL locks');
        }
    } catch (Throwable $e) {
        error_log('KWX venue code lock release failed; connection close releases MySQL locks');
    }
}

function kwxVenueCodeLookup($database, $field, $code, $ownId)
{
    $field = kwxVenueCodeField($field);
    // 兼容已有数据的首尾空格，仍使用参数绑定；绝不限制为加盟商自己的场地。
    // 所有查重排除本场地 ID：允许同一场地的两个编号相同，避免同时修改时误判。
    $rows = $database->query(
        "SELECT id, venue_name FROM venues WHERE TRIM($field) = ? AND id <> ? ORDER BY id LIMIT 1",
        [$code, (int)$ownId]
    );
    if (!is_array($rows)) {
        throw new RuntimeException('Cannot verify venue code uniqueness');
    }
    return $rows[0] ?? null;
}

function kwxVenueCodeChangeError($code, $field, $message, $duplicate = null)
{
    return ['changes' => [], 'error' => [
        'code' => $code, 'field' => $field, 'message' => $message, 'duplicate' => $duplicate,
    ]];
}

/**
 * 持有编码锁且已经读取本场地旧值后调用。只校验真正改变的编码。
 * 同一个场地 ID 的两字段可以相同、互换或同时改成同一新编码；
 * 只检查其他场地的冲突。旧冲突仅在改变相关字段时校验，不自动清理。
 */
function kwxVenueCodePrepareChanges($database, array $old, array $requested, $ownId)
{
    $rules = kwxVenueCodeRules();
    $changes = [];
    foreach ($rules as $field => $rule) {
        $oldCode = trim((string)($old[$field] ?? ''));
        if (!array_key_exists($field, $requested)) {
            continue;
        }
        $raw = $requested[$field];
        if (!is_string($raw) && !is_int($raw) && $raw !== null) {
            return kwxVenueCodeChangeError($rule['format_code'], $field, $rule['label'] . '必须是4位纯数字');
        }
        $candidate = trim((string)$raw);
        if ($candidate === $oldCode) {
            continue;
        }
        if (preg_match('/^[0-9]{4}$/D', $candidate) !== 1) {
            return kwxVenueCodeChangeError($rule['format_code'], $field, $rule['label'] . '必须是4位纯数字');
        }
        $changes[$field] = $candidate;
    }

    foreach ($changes as $field => $candidate) {
        $region = $field === 'venue_subtitle';
        $otherField = $region ? 'venue_unique_subtitle' : 'venue_subtitle';

        // 双向交叉检查：不同场地的副标题可以相同，但大区不能占用已有唯一标识，
        // 唯一标识也不能占用其他场地使用的大区。同场地两字段相同不冲突。
        $cross = kwxVenueCodeLookup($database, $otherField, $candidate, $ownId);
        if ($cross !== null) {
            return kwxVenueCodeChangeError(1009, $field,
                $region ? '场地副标题（大区）不能使用已被其他场地作为唯一标识的编号'
                        : '场地唯一标识不能使用已被其他场地作为副标题（大区）的编号',
                $cross);
        }

        if (!$region) {
            $duplicate = kwxVenueCodeLookup($database, $field, $candidate, $ownId);
            if ($duplicate !== null) {
                return kwxVenueCodeChangeError(1009, $field, '场地唯一标识已被其他场地使用', $duplicate);
            }
        }
    }
    return ['changes' => $changes, 'error' => null];
}

function kwxVenueCodeGeneratePair($database)
{
    // 自动分配保持原有 1000~9999 范围，不自动将新场地加入已有大区。
    // 同一个空闲池中选两个不同编号；必须持锁直到 INSERT 完成。
    $rows = $database->query("SELECT TRIM(venue_subtitle) AS region_code,
        TRIM(venue_unique_subtitle) AS unique_code FROM venues");
    if (!is_array($rows)) {
        throw new RuntimeException('Cannot read assigned venue codes');
    }
    $used = [];
    foreach ($rows as $row) {
        $used['v' . trim((string)($row['region_code'] ?? ''))] = true;
        $used['v' . trim((string)($row['unique_code'] ?? ''))] = true;
    }
    $free = [];
    for ($i = 1000; $i <= 9999; ++$i) {
        if (!isset($used['v' . $i])) {
            $free[] = (string)$i;
        }
    }
    if (count($free) < 2) {
        throw new RuntimeException('No available pair of venue codes');
    }
    $firstIndex = random_int(0, count($free) - 1);
    $regionCode = $free[$firstIndex];
    unset($free[$firstIndex]);
    $free = array_values($free);
    return [$regionCode, $free[random_int(0, count($free) - 1)]];
}

function kwxVenueCodeReply($code, $message, $field = null, $data = [])
{
    if ($field !== null) {
        $data['field'] = $field;
    }
    $payload = ['code' => $code, 'msg' => $message, 'data' => $data];
    if ($field !== null) {
        $payload['field'] = $field;
    }
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
