<?php
/**
 * Check Telegram Guest Authorization Status
 * 
 * ✅ FIXED: Email is not created for Telegram users
 * Users are identified only by telegram_id
 */

require_once 'config.php';
session_start();

header('Content-Type: application/json');

error_log("🔄 check_telegram_guest_auth called");

// Check if user is already logged in
if (isset($_SESSION['logged_in']) && $_SESSION['logged_in'] === true) {
    error_log("✅ User already logged in");
    echo json_encode([
        'success' => true,
        'logged_in' => true,
        'message' => 'Already logged in',
        'redirect' => '/dashboard'
    ]);
    exit;
}

// Use telegram_auth_token
if (!isset($_SESSION['telegram_auth_token'])) {
    error_log("❌ No telegram_auth_token in session");
    echo json_encode([
        'success' => false,
        'logged_in' => false,
        'error' => 'No guest token found'
    ]);
    exit;
}

$token = $_SESSION['telegram_auth_token'];
error_log("🔍 Checking token: " . substr($token, 0, 10) . "...");

try {
    $conn = getDBConnection();
    
    // Check token status
    $stmt = $conn->prepare("
        SELECT 
            status,
            telegram_id,
            telegram_username,
            telegram_first_name,
            completed_at
        FROM telegram_auth_tokens 
        WHERE token = ?
    ");
    $stmt->bind_param("s", $token);
    $stmt->execute();
    $result = $stmt->get_result();
    
    if ($result->num_rows === 0) {
        error_log("❌ Token not found in DB");
        $stmt->close();
        $conn->close();
        echo json_encode([
            'success' => false,
            'logged_in' => false,
            'error' => 'Token not found'
        ]);
        exit;
    }
    
    $token_data = $result->fetch_assoc();
    error_log("📊 Token status: " . $token_data['status']);
    
    if ($token_data['status'] === 'completed' && !empty($token_data['telegram_id'])) {
        // Token confirmed! Create or find user
        
        $telegram_id = $token_data['telegram_id'];
        $telegram_username = $token_data['telegram_username'];
        $telegram_first_name = $token_data['telegram_first_name'];
        
        error_log("✅ Token completed! telegram_id: $telegram_id");
        
        // Check if user exists with this telegram_id
        $stmt = $conn->prepare("SELECT id, name, email FROM users WHERE telegram_id = ?");
        $stmt->bind_param("s", $telegram_id);
        $stmt->execute();
        $user_result = $stmt->get_result();
        if ($user_result->num_rows > 0) {
            // User already exists - authorize them
            $user = $user_result->fetch_assoc();
            $user_id = $user['id'];
            
            error_log("👤 Existing Telegram user logged in: user_id=$user_id, telegram_id=$telegram_id");
        } else {
            // Create new user WITHOUT email
            $name = $telegram_first_name ?: $telegram_username ?: 'Telegram User';
            
            $stmt = $conn->prepare("
                INSERT INTO users 
                (name, email, telegram_id, telegram_username, auth_provider, created_at)
                VALUES (?, NULL, ?, ?, 'telegram', NOW())
            ");
            $stmt->bind_param("sss", $name, $telegram_id, $telegram_username);
            $stmt->execute();
            $user_id = $stmt->insert_id;
            
            error_log("✨ New Telegram user created: user_id=$user_id, telegram_id=$telegram_id (no email)");
            
            $user = [
                'id' => $user_id,
                'name' => $name,
                'email' => null
            ];
        }
        
        // Authorize user
        $_SESSION['logged_in'] = true;
        $_SESSION['user'] = [
            'id' => $user_id,
            'name' => $user['name'],
            'email' => $user['email'],
            'auth_provider' => 'telegram',
            'telegram_id' => $telegram_id,
            'telegram_username' => $telegram_username
        ];
        
        // Remove token from session
        unset($_SESSION['telegram_auth_token']);
        unset($_SESSION['telegram_auth_token_created']);
        unset($_SESSION['telegram_auth_user_id']);
        
        error_log("🎉 User authorized in session");
        
        // Update token status to 'used'
        $stmt = $conn->prepare("
            UPDATE telegram_auth_tokens 
            SET status = 'used'
            WHERE token = ?
        ");
        $stmt->bind_param("s", $token);
        $stmt->execute();
        
        $stmt->close();
        $conn->close();
        
        error_log("✅ Returning success response");
        echo json_encode([
            'success' => true,
            'logged_in' => true,
            'redirect' => '/dashboard',
            'user' => [
                'id' => $user_id,
                'name' => $user['name'],
                'telegram_username' => $telegram_username
            ]
        ]);
        exit;
    }
    
    $stmt->close();
    $conn->close();
    
    // Token not yet confirmed
    error_log("⏳ Token still pending");
    echo json_encode([
        'success' => true,
        'logged_in' => false,
        'status' => $token_data['status']
    ]);
    
} catch (Exception $e) {
    error_log("❌ Check telegram guest auth error: " . $e->getMessage());
    echo json_encode([
        'success' => false,
        'logged_in' => false,
        'error' => 'Server error: ' . $e->getMessage()
    ]);
}
?>