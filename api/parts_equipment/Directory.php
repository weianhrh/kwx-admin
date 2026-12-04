<?php
declare(strict_types=1);

function partsLocalDirectory(mysqli $connection, string $type, string $query, bool $exact): array
{
    $match = '%' . strtr($query, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
    if ($type === 'venues') {
        if ($exact) {
            if (!preg_match('/^[1-9][0-9]{0,9}$/D', $query)) {
                return [];
            }
            return partsRows($connection, 'SELECT id, venue_name FROM venues WHERE id = ? LIMIT 1', 's', [$query]);
        }
        if ($query === '') {
            return partsRows($connection, 'SELECT id, venue_name FROM venues ORDER BY id');
        }
        return partsRows($connection,
            "SELECT id, venue_name FROM venues
             WHERE CAST(id AS CHAR) LIKE ? ESCAPE '!' OR venue_name LIKE ? ESCAPE '!'
             ORDER BY (CAST(id AS CHAR) = ?) DESC, id LIMIT 100",
            'sss', [$match, $match, $query]
        );
    }
    if ($type !== 'vehicles') {
        throw new PartsEquipmentError('查询类型无效。', 422);
    }
    if ($query === '') {
        return [];
    }
    $sql = "SELECT v.serial_number, v.name, v.share_name, v.image_device_serial, v.bk_image_device_serial,
                   di.room_id AS image_device_room_id, v.bind_site AS venue_id, s.venue_name
            FROM vehicles v
            LEFT JOIN venues s ON s.id = v.bind_site
            LEFT JOIN device_information di ON CAST(di.id AS CHAR) = v.image_device_serial";
    if ($exact) {
        return partsRows($connection, $sql . ' WHERE v.serial_number = ? LIMIT 1', 's', [$query]);
    }
    return partsRows($connection, $sql . " WHERE v.serial_number IS NOT NULL AND v.serial_number <> '' AND (
            v.serial_number LIKE ? ESCAPE '!' OR v.name LIKE ? ESCAPE '!' OR v.share_name LIKE ? ESCAPE '!'
            OR v.image_device_serial LIKE ? ESCAPE '!' OR v.bk_image_device_serial LIKE ? ESCAPE '!'
            OR CAST(di.room_id AS CHAR) LIKE ? ESCAPE '!')
            ORDER BY (v.serial_number = ?) DESC, v.serial_number LIMIT 20",
        'sssssss', [$match, $match, $match, $match, $match, $match, $query]
    );
}
