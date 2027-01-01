<?php
// curve_setting.php - 曲線紀錄開關（僅管理員）  GET 查詢；POST { "enabled": true|false }
require_once __DIR__ . '/curve_lib.php';
require_once __DIR__ . '/record_auth.php';

try {
    $pdo = getDBConnection();
    $me  = getRecordCaller($pdo);
    if (!$me) sendResponse(false, 'Unauthorized', null, 401);
    if (($me['role'] ?? '') !== 'admin') sendResponse(false, '權限不足，僅管理員可設定', null, 403);
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $in = json_decode(file_get_contents('php://input'), true);
        if (!is_bool($in['enabled'] ?? null)) sendResponse(false, 'Invalid JSON data', null, 400);
        curveSetEnabled($pdo, $in['enabled']);
    }
    sendResponse(true, 'OK', ['enabled' => curveEnabled($pdo)]);
} catch (Throwable $e) {
    error_log('curve_setting: ' . $e->getMessage());
    sendResponse(false, 'Server error', null, 500);
}
