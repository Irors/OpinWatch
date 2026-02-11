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
$name = trim($_POST['name'] ?? '');

// Validation
if (empty($email) || empty($password)) {
    jsonError('Email and password are required');
}

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    jsonError('Invalid email format');
}

if (strlen($password) < 6) {
    jsonError('Password must be at least 6 characters');
}

try {
    $conn = getDBConnection();
    
    // 🔥 ACCOUNT MERGING LOGIC: Check if user exists by email
    $check_stmt = $conn->prepare("
        SELECT id, email, name, is_premium, hashed_password, auth_provider, google_id, telegram_id, discord_id, notification_email_preference
        FROM users 
        WHERE email = ?
    ");
    $check_stmt->bind_param("s", $email);
    $check_stmt->execute();
    $result = $check_stmt->get_result();
    
    if ($result->num_rows > 0) {
        // User with this email already exists
        $existing = $result->fetch_assoc();
        
        // Case 1: User ALREADY HAS a password (registered via email previously)
        if (!empty($existing['hashed_password'])) {
            $check_stmt->close();
            $conn->close();
            jsonError('An account with this email already exists. Please login instead.');
        }
        
        // Case 2: User DOES NOT HAVE a password (registered via Google/Telegram/Discord)
        // 🎯 ACCOUNT MERGING: Set password for existing account
        $hashed_password = password_hash($password, PASSWORD_DEFAULT);
        
        // 🔥 FIX: Set notification_email_preference='main' when registering via form
        $update_stmt = $conn->prepare("
            UPDATE users 
            SET hashed_password = ?, 
                name = COALESCE(NULLIF(?, ''), name),
                auth_provider = 'email',
                notification_email_preference = 'main',
                updated_at = NOW() 
            WHERE id = ?
        ");
        $update_stmt->bind_param("ssi", $hashed_password, $name, $existing['id']);
        $update_stmt->execute();
        $update_stmt->close();
        
        $user_id = $existing['id'];
        $user_name = !empty($name) ? $name : $existing['name'];
        $is_premium = $existing['is_premium'];
        
        // Log account merging
        error_log("Account merged during registration: user_id={$user_id}, email={$email}, old_provider={$existing['auth_provider']}, notification_preference=main");
    } else {
        // New user - create account
        $hashed_password = password_hash($password, PASSWORD_DEFAULT);
        
        // 🔥 FIX: Set notification_email_preference='main' for new accounts
        $insert_stmt = $conn->prepare("
            INSERT INTO users (email, hashed_password, name, auth_provider, is_active, is_premium, notification_email_preference) 
            VALUES (?, ?, ?, 'email', 1, 0, 'main')
        ");
        $insert_stmt->bind_param("sss", $email, $hashed_password, $name);
        $insert_stmt->execute();
        
        $user_id = $insert_stmt->insert_id;
        $user_name = $name;
        $is_premium = 0;
        
        $insert_stmt->close();
        
        error_log("New email account created: user_id={$user_id}, email={$email}, notification_preference=main");
    }
    
    $check_stmt->close();
    $conn->close();
    
    // Set session
    $_SESSION['logged_in'] = true;
    $_SESSION['user'] = [
        'id' => $user_id,
        'email' => $email,
        'name' => $user_name,
        'is_premium' => $is_premium,
        'auth_provider' => 'email'
    ];
    
    jsonSuccess([
        'message' => 'Registration successful',
        'redirect' => '/dashboard'
    ]);
    
} catch (Exception $e) {
    error_log("Registration exception: " . $e->getMessage());
    jsonError('An error occurred during registration');
}
?> 
        