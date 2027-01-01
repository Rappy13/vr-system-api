<?php
// curve_lib.php - 噴灑過程曲線的共用函式
// 預設關閉。由管理員在 license.html 的「曲線紀錄」開關，立即生效，不用更新 APP。
// 關閉時：頭盔不會上傳曲線，查詢網頁不顯示曲線，其他功能和原本完全相同。已存的曲線會保留。
require_once __DIR__ . '/config.php';

const CURVE_MAX_BODY   = 65536;
const CURVE_MAX_POINTS = 600;
const CURVE_MAX_ROUNDS = 500;
const CURVE_SERIES  = ['t', 'distance', 'remain', 'frequency', 'arm', 'aim'];
const CURVE_FLAGS   = ['aim_ok', 'gap'];
const CURVE_SUMMARY = ['spray_time', 'used_percent', 'mean_distance', 'mean_frequency', 'mean_amplitude',
                       'mean_arm', 'mean_aim', 'base_percent', 'remark'];

/** 任何錯誤（包含資料表還沒建立）都當作關閉，不影響成績上傳。 */
function curveEnabled(PDO $pdo): bool {
    try {
        return $pdo->query("SELECT value FROM AppSetting WHERE name = 'curve_record'")->fetchColumn() === 'on';
    } catch (Throwable $e) {
        return false;
    }
}

function curveSetEnabled(PDO $pdo, bool $on): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS AppSetting (
        name VARCHAR(64) NOT NULL PRIMARY KEY,
        value VARCHAR(255) NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS VR_Record_Curve (
        record_id VARCHAR(40) NOT NULL,
        round_index SMALLINT UNSIGNED NOT NULL,
        curve MEDIUMTEXT NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (record_id, round_index)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->prepare("REPLACE INTO AppSetting (name, value) VALUES ('curve_record', ?)")->execute([$on ? 'on' : 'off']);
}

/** 只留下認得的欄位；格式不對回傳 null。 */
function curveClean($c): ?array {
    if (!is_array($c) || !is_array($c['t'] ?? null)) return null;
    $n = count($c['t']);
    if ($n < 1 || $n > CURVE_MAX_POINTS) return null;
    $out = ['v' => 1];
    foreach (array_merge(CURVE_SERIES, CURVE_FLAGS) as $k) {
        $list = $c[$k] ?? null;
        if (!is_array($list) || !array_is_list($list) || count($list) !== $n) return null;
        foreach ($list as $v) if (!is_int($v) && !is_float($v)) return null;
        $flag = in_array($k, CURVE_FLAGS, true);
        $out[$k] = array_map(fn($v) => $flag ? (int)(bool)$v : round($v, 3), $list);
    }
    foreach (CURVE_SUMMARY as $k) {
        $v = $c[$k] ?? null;
        $out[$k] = is_int($v) || is_float($v) ? round($v, 3) : null;
    }
    return $out;
}
