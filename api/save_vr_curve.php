<?php
// save_vr_curve.php - 頭盔在成績上傳成功後，逐局送出噴灑過程曲線
// POST { serial_code, device_id, record_id, round, curve }
// 每局只收第一次，重送不會覆蓋。
require_once __DIR__ . '/curve_lib.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') sendResponse(false, 'Method not allowed', null, 405);

try {
    $pdo = getDBConnection();
    if (!curveEnabled($pdo)) sendResponse(false, 'Not found', null, 404);

    $raw = file_get_contents('php://input', false, null, 0, CURVE_MAX_BODY + 1);
    if (strlen($raw) > CURVE_MAX_BODY) sendResponse(false, 'Too large', null, 413);
    $in = json_decode($raw, true);
    if (!is_array($in)) sendResponse(false, 'Invalid JSON data', null, 400);
    foreach (['serial_code', 'device_id', 'record_id'] as $k) {
        if (!is_string($in[$k] ?? null) || $in[$k] === '') sendResponse(false, "Missing {$k}", null, 400);
    }
    $round = $in['round'] ?? null;
    $curve = curveClean($in['curve'] ?? null);
    if (!is_int($round) || $round < 0 || $round >= CURVE_MAX_ROUNDS || !$curve) {
        sendResponse(false, 'Invalid curve data', null, 400);
    }

    // 只收「已綁定這組序號的頭盔」送來、而且屬於這組序號的紀錄
    $stmt = $pdo->prepare('SELECT 1 FROM LicenseDevices WHERE serial_code = ? AND device_id = ?');
    $stmt->execute([$in['serial_code'], $in['device_id']]);
    if (!$stmt->fetchColumn()) sendResponse(false, 'Unauthorized', null, 401);
    $stmt = $pdo->prepare('SELECT objectId FROM License WHERE serial_code = ?');
    $stmt->execute([$in['serial_code']]);
    $owner = $stmt->fetchColumn();
    $stmt = $pdo->prepare('SELECT objectId, user FROM VR_Player_Record WHERE objectId = ?');
    $stmt->execute([$in['record_id']]);
    $rec = $stmt->fetch();
    if (!$rec || !$owner || $rec['user'] !== $owner) sendResponse(false, 'Record not found', null, 404);

    $stmt = $pdo->prepare('INSERT IGNORE INTO VR_Record_Curve (record_id, round_index, curve) VALUES (?, ?, ?)');
    $stmt->execute([$rec['objectId'], $round, json_encode($curve, JSON_PRESERVE_ZERO_FRACTION)]);
    $new = $stmt->rowCount() > 0;
    sendResponse(true, $new ? 'Saved' : 'Already saved', null, $new ? 201 : 200);
} catch (Throwable $e) {
    error_log('save_vr_curve: ' . $e->getMessage());
    sendResponse(false, 'Server error', null, 500);
}
