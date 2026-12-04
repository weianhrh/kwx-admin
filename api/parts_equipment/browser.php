<?php
declare(strict_types=1);
require_once __DIR__ . '/Access.php';
require_once __DIR__ . '/Directory.php';
require_once __DIR__ . '/Transport.php';
ini_set('display_errors', '0');
partsHeaders();

try {
    $connection = partsConnection();
    $account = partsAccount($connection);
    $account['originPlatform'] = PARTS_SITE;
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method === 'POST') {
        $token = $_SERVER['HTTP_X_RC_PARTS_CSRF'] ?? '';
        if (empty($account['canWrite']) || !is_string($token) || $token === '' || !hash_equals(partsCsrf($account, false), $token)) {
            throw new PartsEquipmentError('请刷新页面后再提交。', 403);
        }
        $input = partsReadPayload(partsReadBody(1048576));
        $request = isset($_GET['firmware'])
            ? ['op' => 'firmwareWrite', 'action' => $_GET['firmware'], 'input' => $input]
            : ['op' => 'save', 'input' => $input];
    } elseif ($method !== 'GET') {
        header('Allow: GET, POST');
        throw new PartsEquipmentError('请求方式无效。', 405);
    } elseif (isset($_GET['firmware'])) {
        $request = ['op' => 'firmwareRead', 'action' => $_GET['firmware'], 'input' => $_GET];
    } elseif (isset($_GET['image'])) {
        $request = ['op' => 'image', 'image' => $_GET['image']];
    } elseif (isset($_GET['lookup'])) {
        $request = ['op' => 'lookup', 'lookup' => $_GET['lookup'], 'q' => $_GET['q'] ?? '', 'platform' => $_GET['platform'] ?? PARTS_SITE];
    } else {
        $request = ['op' => 'snapshot'];
    }
    if (PARTS_SITE === 'RC') {
        require_once __DIR__ . '/Hub.php';
        $result = partsHub($connection, $account, $request);
    } else {
        $result = partsBridgeCall('RC', [
            'op' => 'hub', 'request' => $request,
            'actor' => ['id' => $account['id'], 'displayName' => $account['displayName']],
        ]);
    }
    if ($request['op'] === 'snapshot') {
        $result['csrf'] = $account['canWrite'] ? partsCsrf($account, true) : '';
    }
    if ($request['op'] === 'image') {
        $image = base64_decode($result['base64'] ?? '', true);
        if (!$image || !in_array($result['mime'] ?? null, ['image/jpeg','image/png','image/webp'], true)) {
            throw new PartsEquipmentError('商品图片不可用。', 502);
        }
        header('Content-Type: ' . $result['mime']);
        echo $image;
    } else {
        partsRespond($result);
    }
} catch (Throwable $e) {
    partsRespondError($e);
}
