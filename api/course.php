<?php
// course.php - 課程管理（紀錄查詢網頁用）
// GET  → { mode }，網頁用來決定要不要顯示入口
// POST { action, ... }；除了 create / login，都要帶登入後拿到的 session
require_once __DIR__ . '/course_lib.php';

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    sendResponse(true, 'OK', ['mode' => courseMode()]);
}

function courseLicense(PDO $pdo, string $serial): string {
    $stmt = $pdo->prepare('SELECT serial_code FROM License WHERE serial_code = ? AND active = 1');
    $stmt->execute([$serial]);
    $found = $serial === '' ? false : $stmt->fetchColumn();
    if ($found === false) sendResponse(false, '找不到這組序號，或序號已停用', null, 404);
    return $found;
}

/**
 * 要加入的頭盔序號。從 Email 進入的人不用輸入序號，只送授權 ID，由這裡對應，完整序號不會傳到瀏覽器。
 * 只接受屬於這個帳號的授權；沒有帳號（教官直接開啟）就用輸入的序號。
 */
function courseSerials(PDO $pdo, array $in): array {
    $account = courseStr($in, 'account', 190);
    if ($account === '') return [courseStr($in, 'serial_code', 100)];
    $want = $in['headsets'] ?? null;
    if (!is_array($want) || !$want || count($want) > COURSE_MAX_DEVICES) sendResponse(false, '請至少選一台頭盔', null, 400);
    $own = array_column(courseAccountLicenses($pdo, $account), 'serial_code', 'objectId');
    $out = [];
    foreach ($want as $w) {
        if (!is_string($w) || !isset($own[$w])) sendResponse(false, '找不到這台頭盔', null, 404);
        $out[$w] = $own[$w];
    }
    return array_values($out);
}

function courseAddDevice(PDO $pdo, int $courseId, string $serial, string $nickname): bool {
    $serial = courseLicense($pdo, $serial);
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM CourseDevice WHERE course_id = ?');
    $stmt->execute([$courseId]);
    $n = (int)$stmt->fetchColumn();
    if ($n >= COURSE_MAX_DEVICES) sendResponse(false, '頭盔數量已達上限', null, 409);
    $stmt = $pdo->prepare('SELECT 1 FROM CourseDevice WHERE course_id = ? AND serial_code = ?');
    $stmt->execute([$courseId, $serial]);
    if ($stmt->fetchColumn()) sendResponse(false, '這台頭盔已經在課程裡', null, 409);
    $ids = courseBoundDevices($pdo, $serial);
    $pdo->prepare('INSERT INTO CourseDevice (course_id, serial_code, nickname, device_ids) VALUES (?,?,?,?)')
        ->execute([$courseId, $serial, $nickname !== '' ? $nickname : ($n + 1) . ' 號機', json_encode($ids)]);
    return (bool)$ids;
}

function courseEndDate(string $d): string {
    $t = DateTime::createFromFormat('!Y-m-d', $d);
    if (!$t || $t->format('Y-m-d') !== $d) sendResponse(false, '請選擇課程結束日期', null, 400);
    if ($d < courseToday()) sendResponse(false, '結束日期不可早於今天', null, 400);
    if ($d > courseToday(COURSE_MAX_DAYS)) sendResponse(false, '課程最長一年', null, 400);
    return $d;
}

function courseOpenSession(PDO $pdo, int $courseId): string {
    $token = bin2hex(random_bytes(24));
    $pdo->prepare('INSERT INTO CourseSession (token_hash, course_id, expires_at) VALUES (?,?,?)')
        ->execute([hash('sha256', $token), $courseId, courseNow(COURSE_SESSION_SEC)]);
    return $token;
}

function courseData(PDO $pdo, int $id): array {
    $stmt = $pdo->prepare('SELECT code, name, end_date, join_open, join_token, CHAR_LENGTH(password_hash) > 0 AS locked FROM Course WHERE id = ?');
    $stmt->execute([$id]);
    $c = $stmt->fetch();
    $c['join_open'] = (bool)$c['join_open'];
    $c['locked']    = (bool)$c['locked'];
    $c['delete_date'] = COURSE_KEEP_DAYS <= 0 ? null : (new DateTime($c['end_date']))->modify('+' . (COURSE_KEEP_DAYS + 1) . ' days')->format('Y-m-d');

    $stmt = $pdo->prepare('SELECT id, serial_code, nickname, device_ids FROM CourseDevice WHERE course_id = ? ORDER BY id');
    $stmt->execute([$id]);
    $lic = $pdo->prepare('SELECT objectId FROM License WHERE serial_code = ?');
    $c['devices'] = array_map(fn($d) => [
        'id'       => (int)$d['id'],
        'license'  => $lic->execute([$d['serial_code']]) ? $lic->fetchColumn() : null,
        'nickname' => $d['nickname'],
        'serial'   => '…' . mb_substr($d['serial_code'], -4),
        'linked'   => $d['device_ids'] !== '[]',
        // this：只用這門課程；other：正在用別的課程，這門的名單不會出現；all：沒有選定
        'current'  => match (courseCurrent($pdo, $d['serial_code'])) { $id => 'this', 0 => 'all', default => 'other' },
    ], $stmt->fetchAll());

    $stmt = $pdo->prepare('SELECT id, code, name, employee_no, source, status, device_row, claimed_at, created_at FROM CourseEntry WHERE course_id = ? ORDER BY id DESC');
    $stmt->execute([$id]);
    $stale = courseNow(-COURSE_CLAIM_SEC);
    $c['entries'] = array_map(function ($e) use ($stale, $pdo, $id) {
        if ($e['status'] === 'testing' && $e['claimed_at'] < $stale) $e['status'] = courseIdleStatus($pdo, $id, $e['code']);
        $e['id'] = (int)$e['id'];
        $e['device_row'] = $e['device_row'] === null ? null : (int)$e['device_row'];
        unset($e['claimed_at']);
        return $e;
    }, $stmt->fetchAll());

    $un = courseUnclaimed($pdo, $id);
    $c['unclaimed_total'] = count($un);
    $c['unclaimed'] = array_map(function ($g) {
        $g['count'] = count($g['records']);
        unset($g['records']);
        return $g;
    }, array_slice($un, 0, 100));
    return $c;
}

try {
    $in     = courseRequest();
    $action = courseStr($in, 'action', 30);
    $pdo    = courseDb();

    // ── 不需要 session ────────────────────────────────────────
    if ($action === 'create') {
        $name = courseStr($in, 'name', 60);
        $hash = coursePasswordHash($in);
        if ($name === '') sendResponse(false, '請輸入課程名稱', null, 400);
        $end    = courseEndDate(courseStr($in, 'end_date', 10));
        $serials = array_map(fn($s) => courseLicense($pdo, $s), courseSerials($pdo, $in));

        $stmt = $pdo->prepare('SELECT COUNT(*) FROM CourseDevice d JOIN Course c ON c.id = d.course_id WHERE d.serial_code = ? AND c.end_date >= ?');
        foreach ($serials as $serial) {
            $stmt->execute([$serial, courseToday()]);
            if ((int)$stmt->fetchColumn() >= 30) sendResponse(false, '這台頭盔進行中的課程太多，請先刪除舊課程', null, 409);
        }

        $stmt = $pdo->prepare('SELECT 1 FROM Course WHERE code = ?');
        do {
            $code = courseRandom(6);
            $stmt->execute([$code]);
        } while ($stmt->fetchColumn());
        $pdo->beginTransaction();
        $pdo->prepare('INSERT INTO Course (code, join_token, name, customer, password_hash, end_date, created_at) VALUES (?,?,?,?,?,?,?)')
            ->execute([$code, bin2hex(random_bytes(16)), $name, courseCustomer($pdo, $serials[0]), $hash, $end, courseNow()]);
        $id = (int)$pdo->lastInsertId();
        foreach ($serials as $serial) courseAddDevice($pdo, $id, $serial, count($serials) === 1 ? courseStr($in, 'nickname', 30) : '');
        $session = courseOpenSession($pdo, $id);
        $pdo->commit();
        sendResponse(true, '課程已建立', ['session' => $session, 'course' => courseData($pdo, $id)], 201);
    }

    if ($action === 'login') {
        $stmt = $pdo->prepare('SELECT id, password_hash, fails, locked_until FROM Course WHERE code = ?');
        $stmt->execute([strtoupper(courseStr($in, 'code', 12))]);
        $c = $stmt->fetch();
        if ($c && $c['locked_until'] !== null && $c['locked_until'] > courseNow()) {
            sendResponse(false, '密碼錯誤次數過多，請 10 分鐘後再試', null, 429);
        }
        $pw = is_string($in['password'] ?? null) ? $in['password'] : '';
        // 沒有這門課程時也做一次比對，避免從回應時間分辨課程代碼是否存在
        $ok = $c && $c['password_hash'] === '' || password_verify($pw, $c['password_hash'] ?? '$2y$10$abcdefghijklmnopqrstuuW5mJ0ZV0l0yR3Yk3oG8bq2rXk7H9tSe');
        if (!$c || !$ok) {
            if ($c) {
                $pdo->prepare('UPDATE Course SET locked_until = IF(fails + 1 >= ?, ?, NULL), fails = IF(fails + 1 >= ?, 0, fails + 1) WHERE id = ?')
                    ->execute([COURSE_MAX_FAILS, courseNow(COURSE_LOCK_SEC), COURSE_MAX_FAILS, $c['id']]);
            }
            sendResponse(false, '課程代碼或密碼錯誤', null, 401);
        }
        $pdo->prepare('UPDATE Course SET fails = 0, locked_until = NULL WHERE id = ?')->execute([$c['id']]);
        sendResponse(true, 'OK', ['session' => courseOpenSession($pdo, (int)$c['id']), 'course' => courseData($pdo, (int)$c['id'])]);
    }

    // ── 以下都要 session ──────────────────────────────────────
    $token = is_string($in['session'] ?? null) ? $in['session'] : '';
    $stmt  = $pdo->prepare('SELECT course_id FROM CourseSession WHERE token_hash = ? AND expires_at > ?');
    $stmt->execute([hash('sha256', $token), courseNow()]);
    $id = (int)$stmt->fetchColumn();
    if (!$id) sendResponse(false, '請重新開啟課程', null, 401);
    $rowId = (int)($in['id'] ?? 0);

    switch ($action) {
        case 'get':
            break;

        case 'logout':
            $pdo->prepare('DELETE FROM CourseSession WHERE token_hash = ?')->execute([hash('sha256', $token)]);
            sendResponse(true, 'OK');

        case 'records': // 這門課程的成績；帶 code 就是這個人在同客戶所有課程的成績
            $code = courseStr($in, 'code', 20);
            $extra = '';
            if ($code !== '') {
                $stmt = $pdo->prepare('SELECT 1 FROM CourseEntry WHERE course_id = ? AND code = ?');
                $stmt->execute([$id, $code]);
                if (!$stmt->fetchColumn()) sendResponse(false, '名單裡沒有這位測驗者', null, 404);
                $extra = ' AND CAST(player_id AS BINARY) = CAST(? AS BINARY)'; // 代碼要分大小寫
            }
            $stmt = $pdo->prepare('SELECT cr.record_id, c.name FROM CourseRecord cr JOIN Course c ON c.id = cr.course_id
                                   JOIN Course me ON me.id = ? AND ' . ($code === '' ? 'me.id = c.id' : 'me.customer = c.customer') . '
                                   ORDER BY cr.course_id DESC LIMIT 20000');
            $stmt->execute([$id]);
            $names = $stmt->fetchAll(PDO::FETCH_KEY_PAIR); // 成績 → 課程名稱
            $out   = [];
            foreach (array_chunk(array_map('strval', array_keys($names)), 500) as $ids) {
                $stmt = $pdo->prepare('SELECT * FROM VR_Player_Record WHERE objectId IN (' . implode(',', array_fill(0, count($ids), '?')) . ')' . $extra);
                $stmt->execute($code === '' ? $ids : array_merge($ids, [$code]));
                foreach ($stmt->fetchAll() as $r) $out[] = $r + ['course_name' => $names[$r['objectId']] ?? ''];
            }
            usort($out, fn($a, $b) => strcmp((string)$b['fake_time'], (string)$a['fake_time']));
            sendResponse(true, 'OK', ['records' => $out]);

        case 'update':
            $name = courseStr($in, 'name', 60);
            if ($name === '') sendResponse(false, '請輸入課程名稱', null, 400);
            $pdo->prepare('UPDATE Course SET name = ?, end_date = ?, join_open = ? WHERE id = ?')
                ->execute([$name, courseEndDate(courseStr($in, 'end_date', 10)), empty($in['join_open']) ? 0 : 1, $id]);
            break;

        case 'set_password': // 設定、更換或取消密碼。其他人已經開著的畫面要重新開啟
            $pdo->prepare('UPDATE Course SET password_hash = ?, fails = 0, locked_until = NULL WHERE id = ?')
                ->execute([coursePasswordHash($in), $id]);
            $pdo->prepare('DELETE FROM CourseSession WHERE course_id = ? AND token_hash <> ?')->execute([$id, hash('sha256', $token)]);
            break;

        case 'delete':
            $pdo->beginTransaction();
            courseDelete($pdo, $id);
            $pdo->commit();
            sendResponse(true, '課程和名單已刪除');

        case 'add_entries':
            $rows = $in['entries'] ?? null;
            if (!is_array($rows) || !$rows || count($rows) > COURSE_MAX_ENTRIES) {
                sendResponse(false, '名單是空的，或超過 ' . COURSE_MAX_ENTRIES . ' 人', null, 400);
            }
            $pdo->beginTransaction(); // 任何一筆有問題就整批不存（sendResponse 結束時連線關閉會自動復原）
            foreach (array_values($rows) as $i => $r) {
                if (!is_array($r)) sendResponse(false, '名單格式錯誤', null, 400);
                $name = courseStr($r, 'name', 40);
                if ($name === '') sendResponse(false, '第 ' . ($i + 1) . ' 筆沒有姓名', null, 400);
                $code = strtoupper(courseStr($r, 'code', 20));
                courseAddEntry($pdo, $id, $name, courseStr($r, 'employee_no', 30), $code === '' ? 'import' : 'manual', $code);
            }
            $pdo->commit();
            break;

        case 'claim_records': // 未登記的成績：填上姓名，加進名單並歸到這門課程
            $code = is_string($in['code'] ?? null) ? $in['code'] : ''; // 照原樣比對，不轉大寫
            $un   = $code === '' ? [] : array_values(array_filter(courseUnclaimed($pdo, $id, $code), fn($g) => $g['code'] === $code));
            if (!$un) sendResponse(false, '這筆成績已經處理過，請重新整理', null, 404);
            $pdo->beginTransaction();
            if ($un[0]['name'] === null) {
                $name = courseStr($in, 'name', 40);
                if ($name === '') sendResponse(false, '請輸入姓名', null, 400);
                if (mb_strlen($code) > 20) sendResponse(false, '代碼太長，無法加入名單', null, 400);
                courseAddEntry($pdo, $id, $name, courseStr($in, 'employee_no', 30), 'manual', $code, false);
            }
            $link = $pdo->prepare('INSERT IGNORE INTO CourseRecord (record_id, course_id) VALUES (?,?)');
            foreach ($un[0]['records'] as $rid) $link->execute([$rid, $id]);
            $pdo->prepare("UPDATE CourseEntry SET status = 'done', claimed_at = NULL WHERE course_id = ? AND code = ? AND status = 'waiting'")
                ->execute([$id, $code]);
            $pdo->commit();
            break;

        case 'reset_entry':
            $pdo->prepare("UPDATE CourseEntry SET status = 'waiting', claimed_at = NULL, device_row = NULL WHERE id = ? AND course_id = ?")
                ->execute([$rowId, $id]);
            break;

        case 'delete_entry': // 成績也離開這門課程，回到「未登記的成績」，歸錯課程時才能改歸到另一門
            $stmt = $pdo->prepare('SELECT code FROM CourseEntry WHERE id = ? AND course_id = ?');
            $stmt->execute([$rowId, $id]);
            $code = $stmt->fetchColumn();
            if ($code === false) break;
            $stmt = $pdo->prepare('SELECT record_id FROM CourseRecord WHERE course_id = ?');
            $stmt->execute([$id]);
            $pdo->beginTransaction();
            foreach (array_chunk($stmt->fetchAll(PDO::FETCH_COLUMN), 500) as $ids) {
                $stmt = $pdo->prepare('SELECT objectId FROM VR_Player_Record WHERE CAST(player_id AS BINARY) = CAST(? AS BINARY) AND objectId IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
                $stmt->execute(array_merge([$code], $ids));
                $free = $pdo->prepare('DELETE FROM CourseRecord WHERE record_id = ? AND course_id = ?');
                foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $rid) $free->execute([$rid, $id]);
            }
            $pdo->prepare('DELETE FROM CourseEntry WHERE id = ? AND course_id = ?')->execute([$rowId, $id]);
            $pdo->commit();
            break;

        case 'add_device':
            // 可以填序號或 Email。Email 有好幾台時先回傳清單讓教官選，再用 account + headsets 送一次
            $who = courseStr($in, 'serial_code', 190);
            if (courseStr($in, 'account', 190) === '' && str_contains($who, '@')) {
                $own = array_filter(courseAccountLicenses($pdo, $who), fn($l) => $l['active']);
                if (!$own) sendResponse(false, '找不到這個 Email，或沒有啟用中的頭盔', null, 404);
                $stmt = $pdo->prepare('SELECT serial_code FROM CourseDevice WHERE course_id = ?');
                $stmt->execute([$id]);
                $used = $stmt->fetchAll(PDO::FETCH_COLUMN);
                $own  = array_values(array_filter($own, fn($l) => !in_array($l['serial_code'], $used, true)));
                if (!$own) sendResponse(false, '這個 Email 的頭盔已經在課程裡', null, 409);
                if (count($own) > 1) {
                    sendResponse(true, 'OK', ['choices' => array_map(fn($l) => [
                        'objectId' => $l['objectId'],
                        'name'     => trim((string)$l['user_name']),
                        'serial'   => '…' . mb_substr($l['serial_code'], -4),
                    ], $own)]);
                }
                $in = ['account' => $who, 'headsets' => [$own[0]['objectId']]] + $in;
            }
            $serials = courseSerials($pdo, $in);
            $pdo->beginTransaction();
            foreach ($serials as $s) courseAddDevice($pdo, $id, $s, count($serials) === 1 ? courseStr($in, 'nickname', 30) : '');
            $pdo->commit();
            break;

        case 'relink_device': // 換頭盔或重裝 App 之後，重新記下目前綁定的裝置
            $stmt = $pdo->prepare('SELECT serial_code FROM CourseDevice WHERE id = ? AND course_id = ?');
            $stmt->execute([$rowId, $id]);
            $serial = $stmt->fetchColumn();
            if ($serial === false) sendResponse(false, '找不到這台頭盔', null, 404);
            $pdo->prepare('UPDATE CourseDevice SET device_ids = ? WHERE id = ?')
                ->execute([json_encode(courseBoundDevices($pdo, $serial)), $rowId]);
            break;

        case 'set_current': // 同一天有好幾場時，選定頭盔只顯示哪一場。id 是頭盔，沒有 id 就是這門課程的全部頭盔
            $on   = !empty($in['on']);
            $stmt = $pdo->prepare('SELECT serial_code FROM CourseDevice WHERE course_id = ? AND (id = ? OR ? = 0)');
            $stmt->execute([$id, $rowId, $rowId]);
            $serials = $stmt->fetchAll(PDO::FETCH_COLUMN);
            if (!$serials) sendResponse(false, '找不到這台頭盔', null, 404);
            $stmt = $pdo->prepare('SELECT 1 FROM Course WHERE id = ? AND end_date >= ?');
            $stmt->execute([$id, courseToday()]);
            if ($on && !$stmt->fetchColumn()) sendResponse(false, '這門課程已經結束，請先延後結束日期', null, 409);
            foreach ($serials as $s) {
                if ($on) $pdo->prepare('REPLACE INTO CourseCurrent (serial_code, course_id) VALUES (?,?)')->execute([$s, $id]);
                else $pdo->prepare('DELETE FROM CourseCurrent WHERE serial_code = ? AND course_id = ?')->execute([$s, $id]);
            }
            break;

        case 'delete_device':
            $pdo->prepare('DELETE x FROM CourseCurrent x JOIN CourseDevice d ON d.serial_code = x.serial_code AND d.course_id = x.course_id
                           WHERE d.id = ? AND d.course_id = ?')->execute([$rowId, $id]);
            $pdo->prepare('DELETE FROM CourseDevice WHERE id = ? AND course_id = ?')->execute([$rowId, $id]);
            break;

        default:
            sendResponse(false, 'Unknown action', null, 400);
    }
    sendResponse(true, 'OK', ['course' => courseData($pdo, $id)]);

} catch (Throwable $e) {
    error_log('[course] ' . $e->getMessage());
    sendResponse(false, '伺服器錯誤，請稍後再試', null, 500);
}
