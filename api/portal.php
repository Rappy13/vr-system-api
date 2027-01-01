<?php
// portal.php - 查詢網頁的入口：用 Email（或頭盔序號）找出這個帳號有哪些頭盔和課程
// POST { id }
// 沒有驗證身分，所以只回傳序號末 4 碼；看學員姓名和管理課程仍要課程密碼。
require_once __DIR__ . '/course_lib.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') sendResponse(false, 'Method not allowed', null, 405);

try {
    $in = json_decode(file_get_contents('php://input'), true);
    $id = is_array($in) && is_string($in['id'] ?? null) ? trim($in['id']) : '';
    if ($id === '' || mb_strlen($id) > 190) sendResponse(false, '請輸入 Email', null, 400);

    $pdo     = getDBConnection();
    $isEmail = str_contains($id, '@');
    $stmt    = $pdo->prepare('SELECT objectId, serial_code, user_name FROM License WHERE '
        . ($isEmail ? 'LOWER(TRIM(email)) = ?' : 'serial_code = ?') . ' ORDER BY serial_code');
    $stmt->execute([$isEmail ? strtolower($id) : $id]);
    $rows = $stmt->fetchAll();
    if (!$rows) sendResponse(false, $isEmail ? '找不到這個 Email，請確認後再試' : '找不到這組序號，請確認後再試', null, 404);

    $courses = [];
    if (courseEnabled()) {
        $pdo = courseDb();
        if ($isEmail) {
            $stmt = $pdo->prepare('SELECT code, name, end_date FROM Course WHERE customer = ? ORDER BY end_date DESC, id DESC LIMIT 50');
            $stmt->execute([mb_substr('email:' . strtolower($id), 0, 190)]);
        } else {
            $stmt = $pdo->prepare('SELECT c.code, c.name, c.end_date FROM Course c JOIN CourseDevice d ON d.course_id = c.id
                                   WHERE d.serial_code = ? ORDER BY c.end_date DESC, c.id DESC LIMIT 50');
            $stmt->execute([$rows[0]['serial_code']]);
        }
        $courses = array_map(fn($c) => $c + ['ended' => $c['end_date'] < courseToday()], $stmt->fetchAll());
    }

    $names = array_values(array_filter(array_map(fn($r) => trim((string)$r['user_name']), $rows)));
    sendResponse(true, 'OK', [
        'is_email' => $isEmail,
        'name'     => $names[0] ?? ($isEmail ? $id : '…' . mb_substr($id, -4)),
        'licenses' => array_map(fn($r) => [
            'objectId' => $r['objectId'],
            'name'     => trim((string)$r['user_name']),
            'serial'   => '…' . mb_substr((string)$r['serial_code'], -4),
        ], $rows),
        'courses'  => $courses,
    ]);
} catch (Throwable $e) {
    error_log('[portal] ' . $e->getMessage());
    sendResponse(false, '伺服器錯誤，請稍後再試', null, 500);
}
