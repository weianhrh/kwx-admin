<?php
declare(strict_types=1);
require_once __DIR__ . '/Access.php';
require_once __DIR__ . '/Directory.php';
require_once __DIR__ . '/Transport.php';
ini_set('display_errors', '0');
partsHeaders();

try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: POST');
        throw new PartsEquipmentError('平台互通接口需要服务器请求。', 405);
    }
    $body = partsReadBody(1100000);
    $sender = partsBridgeAuthenticate($body, $_SERVER, partsBridgeConfig(), time());
    $payload = partsReadPayload($body);
    if (PARTS_SITE === 'RC' && ($payload['op'] ?? '') === 'hub') {
        require_once __DIR__ . '/Hub.php';
        $actor = $payload['actor'] ?? [];
        if (!is_int($actor['id'] ?? null) || $actor['id'] <= 0 || !is_string($actor['displayName'] ?? null)
            || strlen($actor['displayName']) > 400 || !is_array($payload['request'] ?? null)) {
            throw new PartsEquipmentError('登记人或业务请求无效。', 422);
        }
        $account = ['id' => $actor['id'], 'displayName' => $actor['displayName'], 'canWrite' => true, 'originPlatform' => $sender];
        partsRespond(partsHub(partsConnection(), $account, $payload['request']));
    } elseif ($sender === 'RC' && PARTS_SITE !== 'RC' && ($payload['op'] ?? '') === 'shipmentVehicles') {
        require_once __DIR__ . '/ShipmentDirectory.php';
        if (!is_array($payload['criteria'] ?? null)) {
            throw new PartsEquipmentError('车辆查询条件无效。', 422);
        }
        partsRespond(['ok'=>true, 'items'=>partsLocalShipmentVehicles(partsConnection(), $payload['criteria'])]);
    } elseif ($sender === 'RC' && PARTS_SITE !== 'RC' && ($payload['op'] ?? '') === 'directory') {
        $type = $payload['type'] ?? null;
        $query = $payload['q'] ?? null;
        if (!in_array($type, ['venues','vehicles'], true) || !is_string($query) || strlen($query) > 640 || !is_bool($payload['exact'] ?? null)) {
            throw new PartsEquipmentError('车辆或场地查询条件无效。', 422);
        }
        partsRespond(['ok' => true, 'items' => partsLocalDirectory(partsConnection(), $type, $query, $payload['exact'])]);
    } else {
        throw new PartsEquipmentError('当前平台不能执行此请求。', 403);
    }
} catch (Throwable $e) {
    partsRespondError($e);
}
