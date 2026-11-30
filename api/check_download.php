<?php
// check_download.php - 驗證 Email 是否已在後台登錄，通過後回傳 Google Drive 下載連結

require_once 'config.php'; // 會設定 JSON header 與 CORS

if ($_SERVER['REQUEST_METHOD'] !== 'GET' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse(false, 'Method not allowed', null, 405);
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $email = $_GET['email'] ?? '';
} else {
    $input = json_decode(file_get_contents('php://input'), true);
    $email = $input['email'] ?? '';
}
$email = strtolower(trim((string)$email));

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    sendResponse(false, 'Email 格式不正確', null, 400);
}

// Google Drive 下載連結，在 Render 的 Environment 設定 DOWNLOAD_URL
$downloadUrl = getenv('DOWNLOAD_URL');
if (!$downloadUrl) {
    error_log('check_download: DOWNLOAD_URL is not set');
    sendResponse(false, '下載連結尚未設定', null, 500);
}

try {
    $conn = getDBConnection();
    $stmt = $conn->prepare(
        "SELECT id FROM License
         WHERE LOWER(TRIM(email)) = :email AND active = 1
         LIMIT 1"
    );
    $stmt->execute([':email' => $email]);
    if (!$stmt->fetch()) {
        sendResponse(false, '此 Email 無下載權限，請確認後重試', null, 403);
    }
} catch (PDOException $e) {
    error_log('check_download DB error: ' . $e->getMessage());
    sendResponse(false, '資料庫錯誤', null, 500);
}

sendResponse(true, '驗證成功', ['download_url' => $downloadUrl]);
