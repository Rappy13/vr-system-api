<?php
// course_admin.php - 授權管理頁的「課程密碼」：管理員幫客戶重設忘記的課程密碼
// POST { action: list }                     → 全部課程，不含測驗者資料
// POST { action: set_password, id, password } → 空字串代表取消密碼
require_once __DIR__ . '/course_lib.php';
require_once __DIR__ . '/record_auth.php';

try {
    $in     = courseRequest();
    $caller = getRecordCaller(getDBConnection());
    if (!$caller) sendResponse(false, '請重新登入', null, 401);
    if ($caller['role'] !== 'admin') sendResponse(false, '只有管理員可以使用', null, 403);
    $pdo    = courseDb();
    $action = courseStr($in, 'action', 30);

    if ($action === 'set_password') {
        $id   = is_int($in['id'] ?? null) ? $in['id'] : 0;
        $hash = coursePasswordHash($in);
        $stmt = $pdo->prepare('SELECT 1 FROM Course WHERE id = ?');
        $stmt->execute([$id]);
        if (!$stmt->fetchColumn()) sendResponse(false, '找不到這門課程，可能已經刪除', null, 404);
        $pdo->beginTransaction();
        $pdo->prepare('UPDATE Course SET password_hash = ?, fails = 0, locked_until = NULL WHERE id = ?')->execute([$hash, $id]);
        $pdo->prepare('DELETE FROM CourseSession WHERE course_id = ?')->execute([$id]);
        $pdo->commit();
    } elseif ($action !== 'list') {
        sendResponse(false, 'Unknown action', null, 400);
    }

    $rows = $pdo->query('SELECT c.id, c.code, c.name, c.customer, c.end_date, CHAR_LENGTH(c.password_hash) > 0 AS locked,
                                (SELECT COUNT(*) FROM CourseDevice d WHERE d.course_id = c.id) AS devices
                         FROM Course c ORDER BY c.id DESC')->fetchAll();
    sendResponse(true, 'OK', ['courses' => array_map(fn($c) => [
        'id'       => (int)$c['id'],
        'code'     => $c['code'],
        'name'     => $c['name'],
        // 沒有 Email 的授權，customer 是「serial:序號」
        'customer' => preg_replace('/^(email|serial):/', '', $c['customer']),
        'end_date' => $c['end_date'],
        'ended'    => $c['end_date'] < courseToday(),
        'locked'   => (bool)$c['locked'],
        'devices'  => (int)$c['devices'],
    ], $rows)]);

} catch (Throwable $e) {
    error_log('[course_admin] ' . $e->getMessage());
    sendResponse(false, '伺服器錯誤，請稍後再試', null, 500);
}
