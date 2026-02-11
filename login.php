<?php
require_once 'config.php';
session_start();

// Only accept POST requests
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonError('Invalid request method');
}

// Get POST data
$email = trim($_POST['email'] ?? '');
$password = $_POST['password'] ?? '';

// Validation
if (empty($email) || empty($password)) {
    jsonError('Email and password are required');
}

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    jsonError('Invalid email format');
}

try {
    $conn = getDBConnection();
    
    // 🔥 FIX: Find user by email REGARDLESS of auth_provider
    $stmt = $conn->prepare("
        SELECT id, email, hashed_password, name, is_active, is_premium, auth_provider, google_id, telegram_id, discord_id
        FROM users 
        WHERE email = ?
    ");
    $stmt->bind_param("s", $email);
    $stmt->execute();
    $result = $stmt->get_result();
    
    if ($result->num_rows === 0) {
        jsonError('Invalid email or password');
    }
    
    $user = $result->fetch_assoc();
    
    // Check if active
    if (!$user['is_active']) {
        jsonError('Account is disabled');
    }
    
    // 🔥 ACCOUNT MERGING LOGIC:
    
    // Case 1: User ALREADY HAS a password (auth_provider = 'email' or password was set previously)
    if (!empty($user['hashed_password'])) {
        // Verify password
        if (!password_verify($password, $user['hashed_password'])) {
            jsonError('Invalid email or password');
        }
        // Password is correct - continue login
    }
    // Case 2: User DOES NOT HAVE a password (registered via Google/Telegram/Discord)
    else {
        // 🎯 ACCOUNT MERGING: Set password for existing account
        $hashed_password = password_hash($password, PASSWORD_DEFAULT);
        
        // 🔥 FIX: Set notification_email_preference='main' when logging in via form
        $update_pass_stmt = $conn->prepare("
            UPDATE users 
            SET hashed_password = ?, 
                auth_provider = 'email',
                notification_email_preference = 'main',
                updated_at = NOW() 
            WHERE id = ?
        ");
        $update_pass_stmt->bind_param("si", $hashed_password, $user['id']);
        $update_pass_stmt->execute();
        $update_pass_stmt->close();
        
        // Log this event for debugging
        error_log("Password set for existing account: user_id={$user['id']}, email={$email}, old_provider={$user['auth_provider']}, notification_preference=main");
    }
    
    // Update last login
    $update_stmt = $conn->prepare("UPDATE users SET updated_at = NOW() WHERE id = ?");
    $update_stmt->bind_param("i", $user['id']);
    $update_stmt->execute();
    $update_stmt->close();
    
    $stmt->close();
    $conn->close();
    
    // Set session
    $_SESSION['logged_in'] = true;
    $_SESSION['user'] = [
        'id' => $user['id'],
        'email' => $user['email'],
        'name' => $user['name'],
        'is_premium' => $user['is_premium'],
        'auth_provider' => 'email', // Now this is an email account
        'google_id' => $user['google_id'] ?? null,
        'telegram_id' => $user['telegram_id'] ?? null,
        'discord_id' => $user['discord_id'] ?? null
    ];
    
    jsonSuccess([
        'message' => 'Login successful',
        'redirect' => '/dashboard'
    ]);
    
} catch (Exception $e) {
    error_log("Login exception: " . $e->getMessage());
    jsonError('An error occurred during login');
}
?>