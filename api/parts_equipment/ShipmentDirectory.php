<?php
declare(strict_types=1);

// This projection uses vehicle columns shared by every connected platform.
function partsLocalShipmentVehicles(mysqli $connection, array $criteria): array
{
    $select = 'SELECT v.serial_number, v.name, v.share_name, v.image_device_serial, v.bk_image_device_serial,
                      v.bind_site AS venue_id, s.venue_name
               FROM vehicles v LEFT JOIN venues s ON s.id = v.bind_site';
    if (isset($criteria['venueId'])) {
        $venue = $criteria['venueId'];
        if (!is_string($venue) || !preg_match('/^[1-9][0-9]{0,9}$/D', $venue)) {
            throw new PartsEquipmentError('请选择有效的车辆所在场地。', 422);
        }
        return partsRows($connection, $select . " WHERE v.bind_site = ? AND v.serial_number <> '' ORDER BY v.serial_number", 's', [$venue]);
    }
    $serials = $criteria['serials'] ?? null;
    if (!is_array($serials) || !$serials) {
        throw new PartsEquipmentError('请选择要核对的车辆。', 422);
    }
    foreach ($serials as $serial) {
        if (!is_string($serial) || $serial === '' || strlen($serial) > 400) {
            throw new PartsEquipmentError('车辆序列号无效，请重新选车。', 422);
        }
    }
    $rows = [];
    foreach (array_chunk(array_values(array_unique($serials)), 200) as $batch) {
        $parameters = implode(',', array_fill(0, count($batch), '?'));
        $found = partsRows($connection, $select . ' WHERE v.serial_number IN (' . $parameters . ')',
            str_repeat('s', count($batch)), $batch);
        $rows = array_merge($rows, $found);
    }
    return $rows;
}

function partsShipmentDirectory(mysqli $connection, string $source, array $criteria): array
{
    if (!in_array($source, partsConnectedPlatforms(), true)) {
        throw new PartsEquipmentError('该平台尚未接入车辆查询。', 422);
    }
    if ($source === PARTS_SITE) {
        return partsLocalShipmentVehicles($connection, $criteria);
    }
    $reply = partsBridgeCall($source, ['op'=>'shipmentVehicles', 'criteria'=>$criteria]);
    if (!is_array($reply['items'] ?? null)) {
        throw new PartsEquipmentError('场地车辆查询暂不可用，请重试。', 502);
    }
    return $reply['items'];
}
