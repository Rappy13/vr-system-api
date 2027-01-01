<?php
// portal.php - 查詢網頁的入口：用 Email（或頭盔序號）找出這個帳號有哪些頭盔和課程
// POST { id }
// 沒有驗證身分，所以只回傳序號末 4 碼；有設密碼的課程，看學員姓名和管理課程仍要密碼；
// 沒設密碼的課程，知道 Email 或課程代碼就能開啟（Lin 的決定）。
require_once __DIR__ . '/course_lib.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') sendResponse(false, 'Method not allowed', null, 405);

try {
    $in = json_decode(file_get_contents('php://input'), true);
    $id = is_array($in) && is_string($in['id'] ?? null) ? trim($in['id']) : '';
    if ($id === '' || mb_strlen($id) > 190) sendResponse(false, '請輸入 Email', null, 400);

    $pdo     = getDBConnection();
    $isEmail = str_contains($id, '@');
    $rows    = courseAccountLicenses($pdo, $id);
    if (!$rows) sendResponse(false, $isEmail ? '找不到這個 Email，請確認後再試' : '找不到資料，請確認 Email 後再試', null, 404);

    $courses = [];
    if (courseEnabled()) {
        $pdo = courseDb();
        if ($isEmail) {
            // 自己建立的課程，加上別人建立、但用到自己頭盔的課程
            $serials = array_column($rows, 'serial_code');
            $stmt = $pdo->prepare('SELECT code, name, end_date, CHAR_LENGTH(password_hash) > 0 AS locked FROM Course WHERE customer = ? OR id IN (SELECT course_id FROM CourseDevice WHERE serial_code IN ('
                . implode(',', array_fill(0, count($serials), '?')) . ')) ORDER BY end_date DESC, id DESC LIMIT 50');
            $stmt->execute(array_merge([mb_substr('email:' . strtolower($id), 0, 190)], $serials));
        } else {
            $stmt = $pdo->prepare('SELECT c.code, c.name, c.end_date, CHAR_LENGTH(c.password_hash) > 0 AS locked FROM Course c JOIN CourseDevice d ON d.course_id = c.id
                                   WHERE d.serial_code = ? ORDER BY c.end_date DESC, c.id DESC LIMIT 50');
            $stmt->execute([$rows[0]['serial_code']]);
        }
        $courses = array_map(fn($c) => ['locked' => (bool)$c['locked'], 'ended' => $c['end_date'] < courseToday()] + $c, $stmt->fetchAll());
    }

    $names = array_values(array_filter(array_map(fn($r) => trim((string)$r['user_name']), $rows)));
    sendResponse(true, 'OK', [
        'is_email' => $isEmail,
        'name'     => $names[0] ?? ($isEmail ? $id : '…' . mb_substr($id, -4)),
        'licenses' => array_map(fn($r) => [
            'objectId' => $r['objectId'],
            'name'     => trim((string)$r['user_name']),
            'serial'   => '…' . mb_substr((string)$r['serial_code'], -4),
            'active'   => (bool)$r['active'],
        ], $rows),
        'courses'  => $courses,
    ]);
} catch (Throwable $e) {
    error_log('[portal] ' . $e->getMessage());
    sendResponse(false, '伺服器錯誤，請稍後再試', null, 500);
}
