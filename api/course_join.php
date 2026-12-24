<?php
// course_join.php - 現場登記（測驗者用手機掃 QR code 填寫）
// POST { token }                         → 課程名稱
// POST { token, name, employee_no, agree } → 加入名單，回傳代碼
require_once __DIR__ . '/course_lib.php';

try {
    $in  = courseRequest();
    $pdo = courseDb();

    $stmt = $pdo->prepare('SELECT id, name, end_date, join_open FROM Course WHERE join_token = ?');
    $stmt->execute([courseStr($in, 'token', 40)]);
    $c = $stmt->fetch();
    if (!$c) sendResponse(false, '找不到這門課程，請向教官確認 QR code', null, 404);
    if (!$c['join_open'] || $c['end_date'] < courseToday()) sendResponse(false, '這門課程目前不開放登記', null, 403);

    if (!array_key_exists('name', $in)) {
        sendResponse(true, 'OK', ['course' => $c['name'], 'keep_days' => COURSE_KEEP_DAYS]);
    }

    $name = courseStr($in, 'name', 40);
    if ($name === '') sendResponse(false, '請輸入姓名', null, 400);
    if (empty($in['agree'])) sendResponse(false, '請先勾選同意', null, 400);

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM CourseEntry WHERE course_id = ? AND source = 'phone' AND created_at > ?");
    $stmt->execute([$c['id'], courseNow(-60)]);
    if ((int)$stmt->fetchColumn() >= COURSE_JOIN_PER_MIN) sendResponse(false, '登記人數太多，請稍等一分鐘再試', null, 429);

    $code = courseAddEntry($pdo, (int)$c['id'], $name, courseStr($in, 'employee_no', 30), 'phone');
    sendResponse(true, '登記完成', ['code' => $code, 'course' => $c['name']], 201);

} catch (Throwable $e) {
    error_log('[course_join] ' . $e->getMessage());
    sendResponse(false, '伺服器錯誤，請稍後再試', null, 500);
}
