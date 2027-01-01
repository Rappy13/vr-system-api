<?php
// load_vr_curve.php - 查詢曲線（權限和 load_vr_record.php 未登入時相同：要知道授權的 objectId）
// GET ?user=授權objectId                 哪些紀錄的哪幾局有曲線
// GET ?user=授權objectId&record=紀錄ID    該筆紀錄每一局的曲線
require_once __DIR__ . '/curve_lib.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') sendResponse(false, 'Method not allowed', null, 405);

try {
    $pdo = getDBConnection();
    $user   = $_GET['user'] ?? '';
    $record = $_GET['record'] ?? '';
    if (!is_string($user) || $user === '' || !is_string($record)) sendResponse(false, 'Unauthorized', null, 401);

    if (!curveTableExists($pdo)) sendResponse(true, 'OK', $record === '' ? ['rounds' => (object)[]] : ['curves' => (object)[]]);

    if ($record === '') {
        // 不用 JOIN：兩張表的文字定序可能不同
        $stmt = $pdo->prepare('SELECT objectId FROM VR_Player_Record WHERE user = ?');
        $stmt->execute([$user]);
        $rounds = [];
        foreach (array_chunk($stmt->fetchAll(PDO::FETCH_COLUMN), 1000) as $ids) {
            $q = $pdo->prepare('SELECT record_id, round_index FROM VR_Record_Curve WHERE record_id IN ('
                . implode(',', array_fill(0, count($ids), '?')) . ')');
            $q->execute($ids);
            foreach ($q->fetchAll() as $r) $rounds[$r['record_id']][] = (int)$r['round_index'];
        }
        sendResponse(true, 'OK', ['rounds' => (object)$rounds]);
    }

    $stmt = $pdo->prepare('SELECT objectId FROM VR_Player_Record WHERE objectId = ? AND user = ?');
    $stmt->execute([$record, $user]);
    if (!$stmt->fetchColumn()) sendResponse(false, 'Record not found', null, 404);
    $stmt = $pdo->prepare('SELECT round_index, curve FROM VR_Record_Curve WHERE record_id = ?');
    $stmt->execute([$record]);
    $curves = [];
    foreach ($stmt->fetchAll() as $r) $curves[(int)$r['round_index']] = json_decode($r['curve'], true);
    sendResponse(true, 'OK', ['curves' => (object)$curves]);
} catch (Throwable $e) {
    error_log('load_vr_curve: ' . $e->getMessage());
    sendResponse(false, 'Server error', null, 500);
}
