<?php
declare(strict_types=1);

function kwx_vehicle_active_sql(string $alias = 'vehicles'): string
{
    return "NOT EXISTS (SELECT 1 FROM vehicle_deletion_logs AS deleted_vehicle
                        WHERE deleted_vehicle.vehicle_id = {$alias}.id)";
}
