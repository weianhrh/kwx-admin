<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/api/parts_equipment/Access.php';

ini_set('display_errors', '0');
partsHeaders();
header('Content-Type: text/html; charset=utf-8');
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; object-src 'none'; base-uri 'none'; frame-ancestors 'self'; form-action 'self'");

try {
    partsAccount(partsConnection());
} catch (PartsEquipmentError $exception) {
    http_response_code((int)$exception->getCode());
    echo '<!doctype html><html lang="zh-CN"><meta charset="utf-8"><title>配件与设备管理</title><p>'
        . htmlspecialchars($exception->getMessage(), ENT_QUOTES, 'UTF-8') . '</p></html>';
    exit;
} catch (Throwable $exception) {
    error_log('RC 配件与设备管理页面 ' . $exception->getMessage());
    http_response_code(503);
    echo '<!doctype html><html lang="zh-CN"><meta charset="utf-8"><title>配件与设备管理</title><p>请先完成配件与设备管理的数据库初始化。</p></html>';
    exit;
}

readfile(__DIR__ . '/workbench.html');
