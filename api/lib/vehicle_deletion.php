<?php
declare(strict_types=1);

function kwx_vehicle_active_sql(string $alias = 'vehicles'): string
{
    return "NOT EXISTS (SELECT 1 FROM vehicle_deletion_logs AS deleted_vehicle
                        WHERE deleted_vehicle.vehicle_id = {$alias}.id
                          AND deleted_vehicle.restored_at IS NULL)";
}

function kwx_vehicle_require_idle(Database $db, array $vehicle, string $action): void
{
    $status = strtolower(trim((string)($vehicle['status'] ?? '')));
    if ((int)$vehicle['driver_id'] > 0 || in_array($status, ['占有', '占用', '使用中', 'occupied', 'busy'], true)) {
        throw new DomainException('设备当前被占用，请在释放设备后' . $action, 409);
    }
    if ((int)$vehicle['Reservation_lock'] !== 0) {
        throw new DomainException('设备当前有预约锁定，请在解锁后' . $action, 409);
    }

    $orders = $db->query(
        "SELECT order_id FROM orders WHERE serial_number = ? AND end_time IS NULL
           AND status IN ('正在驾驶', '等待驾驶') LIMIT 1 FOR UPDATE",
        [(string)$vehicle['serial_number']]
    );
    if ($orders === false) throw new RuntimeException('检查在用订单失败');
    if ($orders) throw new DomainException('此设备还有待驾驶或正在驾驶的订单，请先处理订单', 409);
}
