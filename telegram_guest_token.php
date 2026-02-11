<?php
/**
 * Telegram Guest Authorization - Token Generator
 * 
 * Creates token in DB for unauthorized users (guests)
 * After confirmation in Telegram, a new user is created
 */

require_once 'config.php';
session_start();

header('Content-Type: application/json');

// Check if user is already logged in
if (isset($_SESSION['logged_in']) && $_SESSION['logged_in'] === true) {
    echo json_encode([
        'success' => false,
        'error' => 'Already logged in'
    ]);
    exit;
}

try {
    // Get or create guest token from session
    if (!isset($_SESSION['telegram_guest_token'])) {
        $_SESSION['telegram_guest_token'] = bin2hex(random_bytes(32)); // 64 hex characters
        $_SESSION['telegram_guest_token_created'] = time();
    }
    
    $token = $_SESSION['telegram_guest_token'];
    
    // Save token to DB
    $conn = getDBConnection();
    
    // Check if this token already exists in DB
    $stmt = $conn->prepare("SELECT id FROM telegram_auth_tokens WHERE token = ?");
    $stmt->bind_param("s", $token);
    $stmt->execute();
    $result = $stmt->get_result();
    
    if ($result->num_rows === 0) {
        // Token doesn't exist, create new one
        $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
        $user_agent = $_SERVER['HTTP_USER_AGENT'] ?? 'unknown';
        
        $stmt = $conn->prepare("
            INSERT INTO telegram_auth_tokens 
            (token, user_id, status, expires_at, ip_address, user_agent, created_at)
            VALUES (?, 0, 'pending', DATE_ADD(NOW(), INTERVAL 10 MINUTE), ?, ?, NOW())
        ");
        $stmt->bind_param("sss", $token, $ip, $user_agent);
        $stmt->execute();
        
        error_log("Guest token created: " . substr($token, 0, 10) . "...");
    } else {
        // Token already exists, update expiration time
        $stmt = $conn->prepare("
            UPDATE telegram_auth_tokens 
            SET expires_at = DATE_ADD(NOW(), INTERVAL 10 MINUTE),
                status = 'pending'
            WHERE token = ?
        ");
        $stmt->bind_param("s", $token);
        $stmt->execute();
        
        error_log("Guest token refreshed: " . substr($token, 0, 10) . "...");
    }
    
    $stmt->close();
    $conn->close();
    
    echo json_encode([
        'success' => true,
        'token' => $token,
        'deep_link' => "https://t.me/" . TELEGRAM_BOT_USERNAME . "?start=" . $token
    ]);
    
} catch (Exception $e) {
    error_log("Guest token generation error: " . $e->getMessage());
    echo json_encode([
        'success' => false,
        'error' => 'Failed to generate token'
    ]);
}
?>