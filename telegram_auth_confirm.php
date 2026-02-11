<?php
/**
 * Telegram Deep Link Authorization - Confirmation Endpoint
 * FIXED: Support for 40-character tokens
 */

header('Content-Type: application/json');
require_once 'config.php';

// Log all requests for debugging
error_log("=== TELEGRAM AUTH CONFIRM REQUEST ===");
error_log("Method: " . $_SERVER['REQUEST_METHOD']);
error_log("Content-Type: " . ($_SERVER['CONTENT_TYPE'] ?? 'not set'));

// Only accept POST requests
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
    exit;
}

// Get JSON input
$raw_input = file_get_contents('php://input');
error_log("Raw input: " . $raw_input);

$input = json_decode($raw_input, true);

if (json_last_error() !== JSON_ERROR_NONE) {
    error_log("JSON decode error: " . json_last_error_msg());
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Invalid JSON']);
    exit;
}

error_log("Parsed input: " . print_r($input, true));

// Validate required fields
if (!isset($input['token']) || !isset($input['telegram_id']) || !isset($input['bot_secret'])) {
    error_log("Missing required fields");
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Missing required fields']);
    exit;
}

$token = $input['token'];
$telegram_id = intval($input['telegram_id']);
$telegram_username = $input['telegram_username'] ?? null;
$telegram_first_name = $input['telegram_first_name'] ?? null;
$bot_secret = $input['bot_secret'];

error_log("Token: " . substr($token, 0, 10) . "...");
error_log("Telegram ID: " . $telegram_id);
error_log("Username: " . $telegram_username);

// Verify bot secret
if ($bot_secret !== BOT_SECRET) {
    error_log("Invalid bot secret");
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Invalid bot secret']);
    exit;
}

error_log("Bot secret verified ✓");

// ✅ FIX: Validation for 40 OR 64-character tokens
if (!preg_match('/^[a-f0-9]{40}$/', $token) && !preg_match('/^[a-f0-9]{64}$/', $token)) {
    error_log("Invalid token format (length: " . strlen($token) . ")");
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Invalid token format']);
    exit;
}

error_log("Token format valid ✓ (length: " . strlen($token) . ")");

// Connect to database
$conn = getDBConnection();

// Find the token and verify it's still valid
$stmt = $conn->prepare("
    SELECT user_id, status, expires_at 
    FROM telegram_auth_tokens 
    WHERE token = ? AND status = 'pending'
");
$stmt->bind_param("s", $token);
$stmt->execute();
$result = $stmt->get_result();

if ($result->num_rows === 0) {
    error_log("Token not found or already used");
    $stmt->close();
    $conn->close();
    http_response_code(404);
    echo json_encode(['success' => false, 'error' => 'Token not found or already used']);
    exit;
}

$token_data = $result->fetch_assoc();
$user_id = $token_data['user_id'];
$expires_at = $token_data['expires_at'];

error_log("Token found for user_id: " . $user_id . " (0 = guest)");

// Check if token has expired
if (strtotime($expires_at) < time()) {
    error_log("Token has expired");
    
    // Mark as expired
    $stmt = $conn->prepare("UPDATE telegram_auth_tokens SET status = 'expired' WHERE token = ?");
    $stmt->bind_param("s", $token);
    $stmt->execute();
    $stmt->close();
    $conn->close();
    
    http_response_code(410);
    echo json_encode(['success' => false, 'error' => 'Token has expired']);
    exit;
}

error_log("Token is valid and not expired ✓");

// Check if this is a guest token (user_id = 0) or a user token (user_id > 0)
if ($user_id === 0) {
    // GUEST TOKEN - just mark as completed, user will be created later
    error_log("Processing GUEST token");
    
    try {
        // Mark token as completed
        $stmt = $conn->prepare("
            UPDATE telegram_auth_tokens 
            SET status = 'completed',
                telegram_id = ?,
                telegram_username = ?,
                telegram_first_name = ?,
                completed_at = NOW()
            WHERE token = ?
        ");
        $stmt->bind_param("isss", $telegram_id, $telegram_username, $telegram_first_name, $token);
        $stmt->execute();
        
        error_log("Guest token marked as completed ✓");
        
        $stmt->close();
        $conn->close();
        
        echo json_encode([
            'success' => true,
            'message' => 'Guest authorization completed',
            'data' => [
                'is_guest' => true,
                'telegram_id' => $telegram_id,
                'telegram_username' => $telegram_username
            ]
        ]);
        exit;
        
    } catch (Exception $e) {
        error_log("ERROR: " . $e->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Database error: ' . $e->getMessage()]);
        exit;
    }
} else {
    // USER TOKEN - link Telegram to existing user
    error_log("Processing USER token for user_id: " . $user_id);
    
    // Check if this Telegram account is already linked to another user
    $stmt = $conn->prepare("SELECT id, email FROM users WHERE telegram_id = ? AND id != ?");
    $stmt->bind_param("si", $telegram_id, $user_id);
    $stmt->execute();
    $existing_result = $stmt->get_result();

    if ($existing_result->num_rows > 0) {
        error_log("Telegram account already linked to another user");
        $stmt->close();
        $conn->close();
        http_response_code(409);
        echo json_encode([
            'success' => false, 
            'error' => 'This Telegram account is already linked to another OpinWatch account'
        ]);
        exit;
    }

    error_log("Telegram account not linked elsewhere ✓");

    // Start transaction
    $conn->begin_transaction();

    try {
        // Update user with Telegram data
        $stmt = $conn->prepare("
            UPDATE users 
            SET telegram_id = ?, 
                telegram_username = ?,
                updated_at = NOW()
            WHERE id = ?
        ");
        $stmt->bind_param("ssi", $telegram_id, $telegram_username, $user_id);
        $stmt->execute();
        
        error_log("User updated with Telegram data ✓");
        
        // Mark token as completed
        $stmt = $conn->prepare("
            UPDATE telegram_auth_tokens 
            SET status = 'completed',
                telegram_id = ?,
                telegram_username = ?,
                telegram_first_name = ?,
                completed_at = NOW()
            WHERE token = ?
        ");
        $stmt->bind_param("isss", $telegram_id, $telegram_username, $telegram_first_name, $token);
        $stmt->execute();
        
        error_log("Token marked as completed ✓");
        
        // Commit transaction
        $conn->commit();
        
        error_log("Transaction committed ✓");
        
        // Get user info for response
        $stmt = $conn->prepare("SELECT email FROM users WHERE id = ?");
        $stmt->bind_param("i", $user_id);
        $stmt->execute();
        $user_result = $stmt->get_result();
        $user_data = $user_result->fetch_assoc();
        
        error_log("=== SUCCESS ===");
        error_log("User ID: " . $user_id);
        error_log("Telegram ID: " . $telegram_id);
        error_log("Username: " . $telegram_username);
        
        $stmt->close();
        $conn->close();
        
        echo json_encode([
            'success' => true,
            'message' => 'Telegram account linked successfully',
            'data' => [
                'is_guest' => false,
                'user_id' => $user_id,
                'telegram_id' => $telegram_id,
                'telegram_username' => $telegram_username,
                'user_email' => $user_data['email']
            ]
        ]);
        
    } catch (Exception $e) {
        $conn->rollback();
        error_log("ERROR: " . $e->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Database error: ' . $e->getMessage()]);
    }
}
?>