<?php
// course_lib.php - 課程名單共用函式
//
// 整個功能預設關閉。伺服器環境變數 COURSE_ROSTER：
//   （沒設定）或 off  關閉：相關 API 一律回 404，不會建立資料表，網頁也不顯示
//   preview           API 可用，但查詢網頁要加 ?courses=1 才看得到入口（內部試用）
//   on                正式開放
require_once __DIR__ . '/config.php';

const COURSE_KEEP_DAYS    = 0;    // 課程結束後幾天自動刪除整份名單；0 = 不自動刪除。網頁上的說明會跟著變
const COURSE_MAX_DAYS     = 366;  // 課程最長天數
const COURSE_MAX_ENTRIES  = 500;  // 每門課程人數上限
const COURSE_MAX_DEVICES  = 50;
const COURSE_JOIN_PER_MIN = 60;   // 每門課程每分鐘現場登記上限
const COURSE_SESSION_SEC  = 43200;
const COURSE_CLAIM_SEC    = 1800; // 「測驗中」超過這個時間沒有成績就自動放回名單
const COURSE_MAX_FAILS    = 10;   // 密碼連續錯誤次數，超過鎖 10 分鐘
const COURSE_LOCK_SEC     = 600;
const COURSE_ALPHABET     = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';

function courseMode(): string {
    $m = strtolower(trim((string)getenv('COURSE_ROSTER')));
    return in_array($m, ['on', 'preview'], true) ? $m : 'off';
}

function courseEnabled(): bool {
    return courseMode() !== 'off';
}

function courseNow(int $offset = 0): string {
    return gmdate('Y-m-d H:i:s', time() + $offset);
}

function courseToday(int $days = 0): string {
    return (new DateTime('now', new DateTimeZone('Asia/Taipei')))->modify("{$days} days")->format('Y-m-d');
}

/** 讀 JSON 本文；功能關閉或格式不對就直接結束。 */
function courseRequest(): array {
    if (!courseEnabled()) sendResponse(false, 'Not found', null, 404);
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') sendResponse(false, 'Method not allowed', null, 405);
    $in = json_decode(file_get_contents('php://input'), true);
    if (!is_array($in)) sendResponse(false, 'Invalid JSON data', null, 400);
    return $in;
}

function courseStr(array $in, string $key, int $max): string {
    $v = $in[$key] ?? '';
    if (!is_string($v) && !is_int($v)) sendResponse(false, "欄位格式錯誤：{$key}", null, 400);
    $v = trim((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string)$v));
    if (mb_strlen($v) > $max) sendResponse(false, "內容太長（最多 {$max} 字）", null, 400);
    return $v;
}

function courseRandom(int $len): string {
    $s = '';
    for ($i = 0; $i < $len; $i++) $s .= COURSE_ALPHABET[random_int(0, strlen(COURSE_ALPHABET) - 1)];
    return $s;
}

/** 第一次使用時建立資料表，並清掉過期的登入（有設定保留天數時，也清掉過期的名單）。 */
function courseDb(): PDO {
    $pdo = getDBConnection();
    // 和舊資料表的定序可能不同，所以不直接 JOIN 舊表的文字欄位，一律先查出來再當參數用
    $opt = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin';
    $pdo->exec("CREATE TABLE IF NOT EXISTS Course (
        id INT AUTO_INCREMENT PRIMARY KEY,
        code VARCHAR(12) NOT NULL UNIQUE,
        join_token VARCHAR(40) NOT NULL UNIQUE,
        name VARCHAR(60) NOT NULL,
        customer VARCHAR(190) NOT NULL,
        password_hash VARCHAR(255) NOT NULL,
        end_date DATE NOT NULL,
        join_open TINYINT NOT NULL DEFAULT 1,
        fails INT NOT NULL DEFAULT 0,
        locked_until DATETIME NULL,
        created_at DATETIME NOT NULL,
        KEY idx_customer (customer)
    ) {$opt}");
    $pdo->exec("CREATE TABLE IF NOT EXISTS CourseDevice (
        id INT AUTO_INCREMENT PRIMARY KEY,
        course_id INT NOT NULL,
        serial_code VARCHAR(100) NOT NULL,
        nickname VARCHAR(30) NOT NULL,
        device_ids TEXT NOT NULL,
        UNIQUE KEY uq_course_serial (course_id, serial_code),
        KEY idx_serial (serial_code)
    ) {$opt}");
    $pdo->exec("CREATE TABLE IF NOT EXISTS CourseEntry (
        id INT AUTO_INCREMENT PRIMARY KEY,
        course_id INT NOT NULL,
        code VARCHAR(20) NOT NULL,
        name VARCHAR(40) NOT NULL,
        employee_no VARCHAR(30) NOT NULL DEFAULT '',
        source VARCHAR(10) NOT NULL,
        status VARCHAR(10) NOT NULL DEFAULT 'waiting',
        device_row INT NULL,
        claimed_at DATETIME NULL,
        created_at DATETIME NOT NULL,
        UNIQUE KEY uq_course_code (course_id, code),
        KEY idx_code (code)
    ) {$opt}");
    $pdo->exec("CREATE TABLE IF NOT EXISTS CourseSession (
        token_hash CHAR(64) PRIMARY KEY,
        course_id INT NOT NULL,
        expires_at DATETIME NOT NULL
    ) {$opt}");
    // 哪一筆成績屬於哪門課程。另外放一張表，不動原本的成績表
    $pdo->exec("CREATE TABLE IF NOT EXISTS CourseRecord (
        record_id VARCHAR(40) PRIMARY KEY,
        course_id INT NOT NULL,
        KEY idx_course (course_id)
    ) {$opt}");
    // 頭盔目前使用哪門課程。沒有設定時，頭盔會顯示所有進行中課程的名單
    $pdo->exec("CREATE TABLE IF NOT EXISTS CourseCurrent (
        serial_code VARCHAR(100) PRIMARY KEY,
        course_id INT NOT NULL,
        KEY idx_course (course_id)
    ) {$opt}");
    coursePurge($pdo);
    return $pdo;
}

function coursePurge(PDO $pdo): void {
    if (COURSE_KEEP_DAYS > 0) {
        $stmt = $pdo->prepare('SELECT id FROM Course WHERE end_date < ?');
        $stmt->execute([courseToday(-COURSE_KEEP_DAYS)]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) courseDelete($pdo, (int)$id);
    }
    $pdo->prepare('DELETE FROM CourseSession WHERE expires_at < ?')->execute([courseNow()]);
}

function courseDelete(PDO $pdo, int $id): void {
    foreach (['CourseEntry', 'CourseDevice', 'CourseSession', 'CourseRecord', 'CourseCurrent'] as $t) {
        $pdo->prepare("DELETE FROM {$t} WHERE course_id = ?")->execute([$id]);
    }
    $pdo->prepare('DELETE FROM Course WHERE id = ?')->execute([$id]);
}

/** 用 Email 或序號找出這個帳號的授權。 */
function courseAccountLicenses(PDO $pdo, string $id): array {
    $isEmail = str_contains($id, '@');
    $stmt    = $pdo->prepare('SELECT objectId, serial_code, user_name, active FROM License WHERE '
        . ($isEmail ? 'LOWER(TRIM(email)) = ?' : 'serial_code = ?') . ' ORDER BY serial_code');
    $stmt->execute([$isEmail ? strtolower($id) : $id]);
    return $stmt->fetchAll();
}

/** 管理密碼是選填：空字串代表這門課程不用密碼。 */
function coursePasswordHash(array $in): string {
    $pw = $in['password'] ?? null;
    if (!is_string($pw)) sendResponse(false, '密碼格式錯誤', null, 400);
    if ($pw === '') return '';
    if (mb_strlen($pw) < 8 || strlen($pw) > 72) sendResponse(false, '管理密碼至少 8 個字，不用密碼就留空', null, 400);
    return password_hash($pw, PASSWORD_DEFAULT);
}

/** 同一個客戶：授權的 Email 相同；沒有 Email 就只算這一組序號。 */
function courseCustomer(PDO $pdo, string $serial): string {
    $stmt = $pdo->prepare('SELECT email FROM License WHERE serial_code = ?');
    $stmt->execute([$serial]);
    $email = strtolower(trim((string)$stmt->fetchColumn()));
    return mb_substr($email !== '' ? "email:{$email}" : "serial:{$serial}", 0, 190);
}

/** 同客戶其他課程裡符合條件的測驗者（最近的一筆）。 */
function courseFindPerson(PDO $pdo, int $courseId, string $where, array $params): ?array {
    $stmt = $pdo->prepare(
        "SELECT e.code, e.name FROM CourseEntry e
         JOIN Course c ON c.id = e.course_id
         JOIN Course me ON me.id = ? AND me.customer = c.customer AND me.id <> c.id
         WHERE {$where} ORDER BY e.id DESC LIMIT 1"
    );
    $stmt->execute(array_merge([$courseId], $params));
    return $stmt->fetch() ?: null;
}

/**
 * 新增一位測驗者，回傳代碼。
 * - 姓名和員工編號都相同：同一人。同課程不重複新增，同客戶的其他課程沿用原本的代碼。
 * - 沒有員工編號：同名也當成不同人（可能真的是兩個人）。要沿用就由教官填舊代碼。
 * - 有給代碼：其他課程用過就是舊生，加入等候；沒用過但已有成績，就是補登先測完的人。
 */
function courseAddEntry(PDO $pdo, int $courseId, string $name, string $emp, string $source, string $code = '', bool $link = true): string {
    if ($code === '') {
        $stmt = $pdo->prepare('SELECT code FROM CourseEntry WHERE course_id = ? AND name = ? AND employee_no = ? LIMIT 1');
        $stmt->execute([$courseId, $name, $emp]);
        if ($emp !== '' && ($old = $stmt->fetchColumn())) return $old;
    }
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM CourseEntry WHERE course_id = ?');
    $stmt->execute([$courseId]);
    if ((int)$stmt->fetchColumn() >= COURSE_MAX_ENTRIES) {
        sendResponse(false, '名單已滿（最多 ' . COURSE_MAX_ENTRIES . ' 人）', null, 409);
    }
    $status = 'waiting';
    if ($code === '' && $emp !== '') {
        $old = courseFindPerson($pdo, $courseId, 'e.name = ? AND e.employee_no = ?', [$name, $emp]);
        if ($old) $code = $old['code'];
    } elseif ($code !== '') {
        $old = courseFindPerson($pdo, $courseId, 'e.code = ?', [$code]);
        if ($old && $old['name'] !== $name) sendResponse(false, "代碼 {$code} 和姓名不符，請確認", null, 409);
        if (preg_match('/["\'<>&]/', $code)) sendResponse(false, '代碼格式錯誤', null, 400);
        if ($link && !$old && courseLinkRecords($pdo, $courseId, $code)) $status = 'done';
    }
    if ($code !== '') {
        $stmt = $pdo->prepare('SELECT 1 FROM CourseEntry WHERE course_id = ? AND code = ?');
        $stmt->execute([$courseId, $code]);
        if ($stmt->fetchColumn()) sendResponse(false, "代碼 {$code} 已經在名單裡", null, 409);
    } else {
        do {
            $code = courseRandom(5);
            $stmt = $pdo->prepare('SELECT 1 FROM CourseEntry WHERE code = ? LIMIT 1');
            $stmt->execute([$code]);
        } while ($stmt->fetchColumn());
    }
    $pdo->prepare('INSERT INTO CourseEntry (course_id, code, name, employee_no, source, status, created_at) VALUES (?,?,?,?,?,?,?)')
        ->execute([$courseId, $code, $name, $emp, $source, $status, courseNow()]);
    return $code;
}

/** 補登：把這個代碼最近 30 天在本課程頭盔上、還沒歸屬的成績，算進這門課程。回傳筆數。 */
function courseLinkRecords(PDO $pdo, int $courseId, string $code): int {
    $stmt = $pdo->prepare('SELECT serial_code FROM CourseDevice WHERE course_id = ?');
    $stmt->execute([$courseId]);
    $licenses = [];
    $byserial = $pdo->prepare('SELECT objectId FROM License WHERE serial_code = ?');
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $serial) {
        $byserial->execute([$serial]);
        $licenses = array_merge($licenses, $byserial->fetchAll(PDO::FETCH_COLUMN));
    }
    if (!$licenses) return 0;
    $in   = implode(',', array_fill(0, count($licenses), '?'));
    $stmt = $pdo->prepare("SELECT objectId FROM VR_Player_Record WHERE CAST(player_id AS BINARY) = CAST(? AS BINARY) AND fake_time >= ? AND user IN ({$in})");
    $stmt->execute(array_merge([$code, courseToday(-30)], $licenses));
    $link = $pdo->prepare('INSERT IGNORE INTO CourseRecord (record_id, course_id) VALUES (?,?)');
    $n = 0;
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $rid) {
        $link->execute([$rid, $courseId]);
        $n += $link->rowCount();
    }
    return $n;
}

/**
 * 未登記的成績：這門課程的頭盔上，有成績但名單裡沒有這個代碼的人，新的在前。
 * 期間從建立課程當天到結束日期。已經歸到其他課程的不算；歸在這門課程、但人已從名單刪除的會再出現。
 * 只給代碼、時間、場景，不給成績內容。帶 $code 就只看這個代碼。
 */
function courseUnclaimed(PDO $pdo, int $courseId, string $code = ''): array {
    $stmt = $pdo->prepare('SELECT created_at, end_date FROM Course WHERE id = ?');
    $stmt->execute([$courseId]);
    $c    = $stmt->fetch();
    $from = (new DateTime($c['created_at'], new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Taipei'))->format('Y-m-d');

    $stmt = $pdo->prepare('SELECT serial_code, nickname FROM CourseDevice WHERE course_id = ?');
    $stmt->execute([$courseId]);
    $nick = [];
    $byserial = $pdo->prepare('SELECT objectId FROM License WHERE serial_code = ?');
    foreach ($stmt->fetchAll() as $d) {
        $byserial->execute([$d['serial_code']]);
        foreach ($byserial->fetchAll(PDO::FETCH_COLUMN) as $lic) $nick[$lic] = $d['nickname'];
    }
    if (!$nick) return [];
    $users = array_map('strval', array_keys($nick));
    $stmt  = $pdo->prepare('SELECT objectId, player_id, user, scene, fake_time FROM VR_Player_Record
                            WHERE user IN (' . implode(',', array_fill(0, count($users), '?')) . ') AND fake_time >= ? AND fake_time <= ?'
                           . ($code === '' ? '' : ' AND player_id = ?') . ' ORDER BY fake_time DESC LIMIT 5000');
    $stmt->execute(array_merge($users, [$from, $c['end_date'] . ' 23:59:59'], $code === '' ? [] : [$code]));
    $rows = $stmt->fetchAll();
    if (!$rows) return [];

    $owner = [];
    foreach (array_chunk(array_column($rows, 'objectId'), 500) as $ids) {
        $stmt = $pdo->prepare('SELECT record_id, course_id FROM CourseRecord WHERE record_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $stmt->execute($ids);
        foreach ($stmt->fetchAll() as $r) $owner[$r['record_id']] = (int)$r['course_id'];
    }
    $stmt = $pdo->prepare('SELECT code, name FROM CourseEntry WHERE course_id = ?');
    $stmt->execute([$courseId]);
    $names = [];
    foreach ($stmt->fetchAll() as $e) $names[(string)$e['code']] = $e['name'];

    $out = [];
    foreach ($rows as $r) {
        $who = (string)$r['player_id'];
        if (trim($who) === '') continue;
        $own = $owner[$r['objectId']] ?? 0;
        if ($own !== 0 && ($own !== $courseId || isset($names[$who]))) continue;
        $g = &$out[$who];
        $g ??= ['code' => $who, 'name' => $names[$who] ?? null, 'last' => $r['fake_time'], 'devices' => [], 'scenes' => [], 'records' => []];
        $g['first']     = $r['fake_time'];
        $g['devices'][] = $nick[$r['user']];
        $g['scenes'][]  = (int)$r['scene'];
        $g['records'][] = $r['objectId'];
        unset($g);
    }
    return array_map(fn($g) => ['devices' => array_values(array_unique($g['devices'])), 'scenes' => array_values(array_unique($g['scenes']))] + $g, array_values($out));
}

/** 「測驗中」放開或過期之後的狀態：在這門課程已經有成績的人回到已完成，不會變成等候中。 */
function courseIdleStatus(PDO $pdo, int $courseId, string $code): string {
    $stmt = $pdo->prepare('SELECT objectId FROM VR_Player_Record WHERE player_id = ? AND CAST(player_id AS BINARY) = CAST(? AS BINARY)');
    $stmt->execute([$code, $code]);
    foreach (array_chunk($stmt->fetchAll(PDO::FETCH_COLUMN), 500) as $ids) {
        $stmt = $pdo->prepare('SELECT 1 FROM CourseRecord WHERE course_id = ? AND record_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') LIMIT 1');
        $stmt->execute(array_merge([$courseId], $ids));
        if ($stmt->fetchColumn()) return 'done';
    }
    return 'waiting';
}

/** 這台頭盔目前選定的課程；沒有選，或選的課程已經結束，就回傳 0。 */
function courseCurrent(PDO $pdo, string $serial): int {
    $stmt = $pdo->prepare('SELECT c.id FROM CourseCurrent x JOIN Course c ON c.id = x.course_id WHERE x.serial_code = ? AND c.end_date >= ?');
    $stmt->execute([$serial, courseToday()]);
    return (int)$stmt->fetchColumn();
}

/** 這個序號目前綁定的頭盔。加入課程時記下來，之後才綁定的裝置看不到名單。 */
function courseBoundDevices(PDO $pdo, string $serial): array {
    $stmt = $pdo->prepare('SELECT device_id FROM LicenseDevices WHERE serial_code = ?');
    $stmt->execute([$serial]);
    return $stmt->fetchAll(PDO::FETCH_COLUMN);
}

function courseMaskName(string $name): string {
    $n = mb_strlen($name);
    if ($n <= 1) return $name;
    if (preg_match('/^[\x20-\x7E]+$/', $name)) { // 英文：每個字只留第一個字母
        return preg_replace('/(?<=[A-Za-z])[A-Za-z]+/', '***', $name);
    }
    if ($n === 2) return mb_substr($name, 0, 1) . '○';
    return mb_substr($name, 0, 1) . str_repeat('○', $n - 2) . mb_substr($name, -1);
}

/**
 * 成績存好之後，記下屬於哪門課程，並把名單上的人標成「已完成」（離線補傳也適用）。
 * $entryId 是 App 送來的名單編號；舊版 App 沒有這個欄位，就找這台頭盔正在測驗的那一筆。
 * 名單出任何問題都不能影響成績儲存，所以全部錯誤都吞掉。
 */
function courseRecordSaved(PDO $pdo, string $recordId, $code, $licenseObjectId, $entryId): void {
    if (!courseEnabled() || !is_string($code) || $code === '' || !is_string($licenseObjectId)) return;
    try {
        $stmt = $pdo->prepare('SELECT serial_code FROM License WHERE objectId = ?');
        $stmt->execute([$licenseObjectId]);
        $serial = (string)$stmt->fetchColumn();
        $stmt = $pdo->prepare(
            "SELECT e.id, e.course_id, d.id AS device_row FROM CourseEntry e
             JOIN CourseDevice d ON d.course_id = e.course_id
             WHERE e.code = ? AND d.serial_code = ?
             ORDER BY (e.id = ?) DESC, (e.status = 'testing' AND e.device_row = d.id) DESC, e.id DESC LIMIT 1"
        );
        $stmt->execute([$code, $serial, is_int($entryId) ? $entryId : 0]);
        if (!($e = $stmt->fetch())) return;
        $pdo->prepare('INSERT IGNORE INTO CourseRecord (record_id, course_id) VALUES (?,?)')->execute([$recordId, $e['course_id']]);
        $pdo->prepare("UPDATE CourseEntry SET status = 'done', device_row = ?, claimed_at = NULL WHERE id = ?")
            ->execute([$e['device_row'], $e['id']]);
    } catch (Throwable $e) {
        error_log('[courseRecordSaved] ' . $e->getMessage());
    }
}
