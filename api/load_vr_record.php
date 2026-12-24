<?php
// load_vr_record.php - 讀取VR_Player_Record資料

require_once 'config.php';
require_once __DIR__ . '/record_auth.php';

function castVrRecord(array &$r): void {
    foreach (['age', 'scene', 'sexual'] as $f) {
        $r[$f] = $r[$f] ? (int)$r[$f] : null;
    }
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse(false, 'Method not allowed', null, 405);
}

try {
    $conn = getDBConnection();
    
    // 支援GET和POST兩種方式
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $objectId = $_GET['objectId'] ?? null;
        $player_id = $_GET['player_id'] ?? null;
        $user = $_GET['user'] ?? null;
        $scene = isset($_GET['scene']) ? (int)$_GET['scene'] : null;
    } else {
        $input = json_decode(file_get_contents('php://input'), true);
        $objectId = $input['objectId'] ?? null;
        $player_id = $input['player_id'] ?? null;
        $user = $input['user'] ?? null;
        $scene = isset($input['scene']) ? (int)$input['scene'] : null;
    }
    
    // ── 權限 ──────────────────────────────────────────────────
    // 未登入：只能用 user（授權的 objectId）查該授權自己的紀錄。
    //         record.html 就是先用序號／Email 查到 objectId 再這樣查，必須保留。
    // 已登入：admin 可查全部；其他角色只能查自己建立的授權底下的紀錄。
    $caller  = getRecordCaller($conn);
    $isAdmin = $caller && ($caller['role'] ?? '') === 'admin';

    if (!$caller && (!is_string($user) || !$user || $objectId || $player_id)) {
        sendResponse(false, 'Unauthorized', null, 401);
    }

    $where  = [];
    $params = [];
    if ($caller && !$isAdmin) {
        // 先查出授權再比對：兩張表的文字定序可能不同，直接用子查詢會出錯
        $stmt = $conn->prepare('SELECT objectId FROM License WHERE parent = ?');
        $stmt->execute([$caller['objectId']]);
        $keys = ["''"];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $i => $lic) {
            $keys[] = ":lic{$i}";
            $params[":lic{$i}"] = $lic;
        }
        $where[] = 'user IN (' . implode(',', $keys) . ')';
    }

    // 根據不同條件查詢
    if ($objectId) {
        // 根據objectId查詢單筆資料
        $where[] = 'objectId = :objectId';
        $params[':objectId'] = $objectId;
        $stmt = $conn->prepare('SELECT * FROM VR_Player_Record WHERE ' . implode(' AND ', $where));
        $stmt->execute($params);
        $result = $stmt->fetch();

        if (!$result) {
            sendResponse(false, 'VR Player Record not found', null, 404);
        }
        castVrRecord($result);
        sendResponse(true, 'VR Player Record found', $result);
    }

    $paging = '';
    if ($player_id) {
        $where[] = 'player_id = :player_id';
        $params[':player_id'] = $player_id;
    } elseif ($user) {
        $where[] = 'user = :user';
        $params[':user'] = $user;
    } elseif ($scene !== null) {
        $where[] = 'scene = :scene';
        $params[':scene'] = $scene;
    } else {
        // 查詢全部（可加分頁）
        $limit  = isset($_GET['limit'])  ? max(0, (int)$_GET['limit'])  : 100;
        $offset = isset($_GET['offset']) ? max(0, (int)$_GET['offset']) : 0;
        $paging = " LIMIT {$limit} OFFSET {$offset}";
    }

    $sql = 'SELECT * FROM VR_Player_Record'
         . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
         . ' ORDER BY fake_time DESC' . $paging;
    $stmt = $conn->prepare($sql);
    $stmt->execute($params);
    $results = $stmt->fetchAll();
    foreach ($results as &$r) castVrRecord($r);
    unset($r);

    sendResponse(true, 'Found ' . count($results) . ' records', $results);

} catch(PDOException $e) {
    sendResponse(false, 'Database error: ' . $e->getMessage(), null, 500);
} catch(Exception $e) {
    sendResponse(false, 'Error: ' . $e->getMessage(), null, 500);
}
?>