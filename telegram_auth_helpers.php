<?php
/**
 * UNIVERSAL TELEGRAM TOKEN GENERATION FUNCTION
 * 
 * Used everywhere in the project:
 * - index.php (main page)
 * - dashboard.php (dashboard)
 * 
 * STANDARD: 40 characters (20 bytes hex)
 */

require_once 'config.php';

/**
 * Generates a new Telegram auth token
 * 
 * @param int $user_id User ID (0 for guests)
 * @return array ['token' => string, 'deep_link' => string]
 */
function generateTelegramAuthToken($user_id = 0) {
    // Generate token: 20 bytes = 40 hex characters
    $token = bin2hex(random_bytes(20));
    
    // Save to session
    $_SESSION['telegram_auth_token'] = $token;
    $_SESSION['telegram_auth_token_created'] = time();
    $_SESSION['telegram_auth_user_id'] = $user_id;
    
    // Save to DB
    try {
        $conn = getDBConnection();
        
        $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
        $user_agent = $_SERVER['HTTP_USER_AGENT'] ?? 'unknown';
        
        // Delete old tokens for this user
        $stmt = $conn->prepare("
            DELETE FROM telegram_auth_tokens 
            WHERE user_id = ? 
            AND status = 'pending' 
            AND created_at < DATE_SUB(NOW(), INTERVAL 10 MINUTE)
        ");
        $stmt->bind_param("i", $user_id);
        $stmt->execute();
        $stmt->close();
        
        // Create new token
        $stmt = $conn->prepare("
            INSERT INTO telegram_auth_tokens 
            (token, user_id, status, expires_at, ip_address, user_agent, created_at)
            VALUES (?, ?, 'pending', DATE_ADD(NOW(), INTERVAL 10 MINUTE), ?, ?, NOW())
        ");
        $stmt->bind_param("siss", $token, $user_id, $ip, $user_agent);
        $stmt->execute();
        $stmt->close();
        $conn->close();
        
        error_log("✅ Telegram token generated: " . substr($token, 0, 10) . "... (user_id: $user_id, length: " . strlen($token) . ")");
        
    } catch (Exception $e) {
        error_log("❌ Failed to save telegram token: " . $e->getMessage());
    }
    
    // Generate deep link
    $deep_link = "https://t.me/" . TELEGRAM_BOT_USERNAME . "?start=" . $token;
    
    return [
        'token' => $token,
        'deep_link' => $deep_link
    ];
}

/**
 * Checks if token exists in DB
 * 
 * @param string $token Token to check
 * @return bool
 */
function tokenExistsInDB($token) {
    try {
        $conn = getDBConnection();
        
        $stmt = $conn->prepare("
            SELECT id FROM telegram_auth_tokens 
            WHERE token = ? 
            AND status = 'pending' 
            AND expires_at > NOW()
        ");
        $stmt->bind_param("s", $token);
        $stmt->execute();
        $result = $stmt->get_result();
        $exists = $result->num_rows > 0;
        
        $stmt->close();
        $conn->close();
        
        return $exists;
        
    } catch (Exception $e) {
        error_log("❌ Failed to check token in DB: " . $e->getMessage());
        return false;
    }
}
/**
 * Checks validity of token from session
 * 
 * @return bool
 */
function isTelegramTokenValid() {
    if (!isset($_SESSION['telegram_auth_token']) || 
        !isset($_SESSION['telegram_auth_token_created'])) {
        return false;
    }
    
    // Check creation time (10 minutes)
    $created = $_SESSION['telegram_auth_token_created'];
    $now = time();
    
    if (($now - $created) > 600) {
        // Token expired by time
        error_log("⏰ Token expired by time");
        unset($_SESSION['telegram_auth_token']);
        unset($_SESSION['telegram_auth_token_created']);
        unset($_SESSION['telegram_auth_user_id']);
        return false;
    }
    
    // ✅ KEY CHANGE: Check existence in DB
    $token = $_SESSION['telegram_auth_token'];
    if (!tokenExistsInDB($token)) {
        error_log("🗑️ Token not found in DB (was deleted after auth)");
        unset($_SESSION['telegram_auth_token']);
        unset($_SESSION['telegram_auth_token_created']);
        unset($_SESSION['telegram_auth_user_id']);
        return false;
    }
    
    return true;
}

/**
 * Gets or creates token for current user
 * 
 * @param int $user_id User ID (0 for guests)
 * @return array ['token' => string, 'deep_link' => string]
 */
function getTelegramAuthToken($user_id = 0) {
    // Check if there's a valid token
    if (isTelegramTokenValid() && 
        isset($_SESSION['telegram_auth_user_id']) && 
        $_SESSION['telegram_auth_user_id'] == $user_id) {
        
        // Token is valid and exists in DB
        $token = $_SESSION['telegram_auth_token'];
        $deep_link = "https://t.me/" . TELEGRAM_BOT_USERNAME . "?start=" . $token;
        
        error_log("♻️ Reusing existing token: " . substr($token, 0, 10) . "...");
        
        return [
            'token' => $token,
            'deep_link' => $deep_link
        ];
    }
    
    // Token expired, was deleted, or doesn't exist - generate new one
    error_log("🔄 Generating new token for user_id: $user_id");
    return generateTelegramAuthToken($user_id);
}
?>