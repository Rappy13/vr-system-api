<?php
// record_auth.php - 成績與授權查詢 API 共用：從 Bearer Token 取得登入者（objectId + role）

function getRecordCaller(PDO $conn): ?array {
    $headers = getallheaders();
    $auth    = $headers['Authorization'] ?? $headers['authorization'] ?? '';
    if (!preg_match('/Bearer\s+(.+)/i', $auth, $m)) return null;
    $token = trim($m[1]);
    if ($token === '') return null;
    $stmt = $conn->prepare('SELECT objectId, role FROM `User` WHERE token = ? AND token IS NOT NULL LIMIT 1');
    $stmt->execute([$token]);
    return $stmt->fetch() ?: null;
}
