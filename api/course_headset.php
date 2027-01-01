<?php
// course_headset.php - 頭盔讀取名單
// POST { serial_code, device_id, action: list | claim | release, entry_id }
// 頭盔只會拿到遮蔽後的姓名和代碼，拿不到全名與員工編號。
require_once __DIR__ . '/course_lib.php';

try {
    $in     = courseRequest();
    $serial = courseStr($in, 'serial_code', 100);
    $device = courseStr($in, 'device_id', 256);
    $action = courseStr($in, 'action', 20);
    if ($serial === '' || $device === '') sendResponse(false, 'Missing serial_code or device_id', null, 400);
    $pdo = courseDb();

    $stmt = $pdo->prepare('SELECT serial_code FROM License WHERE serial_code = ? AND active = 1');
    $stmt->execute([$serial]);
    $serial = (string)$stmt->fetchColumn(); // 用後台登記的寫法，不受大小寫影響
    $stmt = $pdo->prepare(
        'SELECT d.id, d.course_id, d.device_ids, c.name
         FROM CourseDevice d
         JOIN Course c ON c.id = d.course_id
         WHERE d.serial_code = ? AND c.end_date >= ? ORDER BY c.end_date, c.id'
    );
    $stmt->execute([$serial, courseToday()]);
    $rows = [];     // course_id => 這台頭盔在該課程的資料
    $needLink = false;
    foreach ($stmt->fetchAll() as $r) {
        if (in_array($device, json_decode($r['device_ids'], true) ?: [], true)) $rows[(int)$r['course_id']] = $r;
        else $needLink = true;
    }

    if ($action === 'list') {
        // 有選定課程時只顯示那一門。claim / release 不受影響，切換前已經叫出的名單仍可使用
        if ($current = courseCurrent($pdo, $serial)) {
            $needLink = !isset($rows[$current]);
            $rows     = array_intersect_key($rows, [$current => 1]);
        }
        $stale = courseNow(-COURSE_CLAIM_SEC);
        $list  = [];
        foreach ($rows as $cid => $r) {
            $stmt = $pdo->prepare(
                "SELECT id, code, name, status, device_row, claimed_at FROM CourseEntry WHERE course_id = ?
                 ORDER BY id DESC"
            );
            $stmt->execute([$cid]);
            $part = ['todo' => [], 'done' => []]; // 已完成的排在後面
            foreach ($stmt->fetchAll() as $e) {
                $busy = $e['status'] === 'testing' && $e['claimed_at'] >= $stale && (int)$e['device_row'] !== (int)$r['id'];
                $status = $busy || $e['status'] !== 'testing' ? $e['status'] : courseIdleStatus($pdo, $cid, $e['code']);
                $part[$status === 'done' ? 'done' : 'todo'][] = [
                    'id'     => (int)$e['id'],
                    'code'   => $e['code'],
                    'name'   => courseMaskName($e['name']),
                    'course' => $r['name'],
                    'status' => $status,
                ];
            }
            array_push($list, ...$part['todo'], ...$part['done']);
        }
        sendResponse(true, 'OK', ['entries' => $list, 'courses' => count($rows), 'need_link' => !$rows && $needLink]);
    }

    if ($action === 'claim' || $action === 'release') {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT id, course_id, code, status, device_row, claimed_at FROM CourseEntry WHERE id = ? FOR UPDATE');
        $stmt->execute([(int)($in['entry_id'] ?? 0)]);
        $e   = $stmt->fetch();
        $row = $e ? ($rows[(int)$e['course_id']] ?? null) : null;
        if (!$row) sendResponse(false, '找不到這位測驗者', null, 404);
        $mine = (int)$e['device_row'] === (int)$row['id'];

        if ($action === 'claim') {
            if ($e['status'] === 'testing' && !$mine && $e['claimed_at'] >= courseNow(-COURSE_CLAIM_SEC)) {
                sendResponse(false, '這位測驗者正在其他頭盔測驗', null, 409);
            }
            $pdo->prepare("UPDATE CourseEntry SET status = 'testing', device_row = ?, claimed_at = ? WHERE id = ?")
                ->execute([$row['id'], courseNow(), $e['id']]);
        } elseif ($e['status'] === 'testing' && $mine) {
            $pdo->prepare("UPDATE CourseEntry SET status = ?, device_row = NULL, claimed_at = NULL WHERE id = ?")
                ->execute([courseIdleStatus($pdo, (int)$e['course_id'], $e['code']), $e['id']]);
        }
        $pdo->commit();
        sendResponse(true, 'OK');
    }

    sendResponse(false, 'Unknown action', null, 400);

} catch (Throwable $e) {
    error_log('[course_headset] ' . $e->getMessage());
    sendResponse(false, '伺服器錯誤，請稍後再試', null, 500);
}
