<?php
require_once 'config.php';
session_start();

// Check state - support both google_state (for login) and google_link_state (for linking)
$state_valid = false;
$state_session_key = '';

if (isset($_GET['state'])) {
    // Check google_state (for regular login from main page)
    if (isset($_SESSION['google_state']) && $_GET['state'] === $_SESSION['google_state']) {
        $state_valid = true;
        $state_session_key = 'google_state';
    }
    // Check google_link_state (for linking from dashboard)
    elseif (isset($_SESSION['google_link_state']) && $_GET['state'] === $_SESSION['google_link_state']) {
        $state_valid = true;
        $state_session_key = 'google_link_state';
    }
}

if (!$state_valid) {
    header('Location: /?error=state_mismatch');
    exit;
}

// Clear used state
if ($state_session_key) {
    unset($_SESSION[$state_session_key]);
}

if (!isset($_GET['code'])) {
    header('Location: /?error=auth_failed');
    exit;
}

try {
    // Exchange code for token
    $token_url = 'https://oauth2.googleapis.com/token';
    $post_data = http_build_query([
        'code' => $_GET['code'],
        'client_id' => GOOGLE_CLIENT_ID,
        'client_secret' => GOOGLE_CLIENT_SECRET,
        'redirect_uri' => GOOGLE_REDIRECT_URI,
        'grant_type' => 'authorization_code'
    ]);

    $ch = curl_init($token_url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $post_data);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/x-www-form-urlencoded']);
    $response = curl_exec($ch);
    curl_close($ch);

    $token_data = json_decode($response, true);

    if (!isset($token_data['access_token'])) {
        throw new Exception('No access token received');
    }

    // Get user information
    $userinfo_url = 'https://www.googleapis.com/oauth2/v3/userinfo?access_token=' . $token_data['access_token'];
    $user_response = file_get_contents($userinfo_url);
    $user = json_decode($user_response, true);

    if (!isset($user['email'])) {
        throw new Exception('No email in user data');
    }

    // Check: is this linking to existing account or new login?
    $is_linking = isset($_SESSION['logged_in']) && $_SESSION['logged_in'] === true;
    
    if ($is_linking) {
        // LINKING MODE: user is already authorized
        $user_id = $_SESSION['user']['id'];
        
        // Link Google to current user
        linkGoogleAccount($user_id, $user['sub'], $user['email'], $user['name']);
        
        // Update session with new data
        $_SESSION['user']['google_id'] = $user['sub'];
        $_SESSION['user']['google_email'] = $user['email'];
        
        // 🔥 FIX 1: Update main email only if it was a fake email
        $current_email = $_SESSION['user']['email'] ?? '';
        if (strpos($current_email, 'telegram_') === 0 || strpos($current_email, 'user_') === 0) {
            $_SESSION['user']['email'] = $user['email'];
        }
        
        // Redirect back to dashboard with success message
        header('Location: /dashboard?success=google_linked');
        exit;
    } else {
        // LOGIN MODE: new login or registration
        $conn = getDBConnection();
        
        // 🔥 IMPROVED LOGIC: First check by google_id, then by email
        $check_stmt = $conn->prepare("
            SELECT id, email, name, is_premium, hashed_password, auth_provider, notification_email_preference 
            FROM users 
            WHERE google_id = ? OR email = ?
        ");
        $check_stmt->bind_param("ss", $user['sub'], $user['email']);
        $check_stmt->execute();
        $result = $check_stmt->get_result();
        
        if ($result->num_rows > 0) {
            // User exists
            $existing = $result->fetch_assoc();
            $user_id = $existing['id'];
            $is_premium = $existing['is_premium'];
            
            // 🔥 FIX 2: Update email, google_id, google_email AND notification_email_preference
            // If notification_email_preference was not set or was 'main', change to 'google'
            $should_update_preference = empty($existing['notification_email_preference']) || $existing['notification_email_preference'] === 'main';
            
            if ($should_update_preference) {
                $update_stmt = $conn->prepare("
                    UPDATE users 
                    SET google_id = ?, 
                        google_email = ?, 
                        email = ?,
                        name = COALESCE(NULLIF(?, ''), name), 
                        notification_email_preference = 'google',
                        updated_at = NOW() 
                    WHERE id = ?
                ");
                $update_stmt->bind_param("ssssi", $user['sub'], $user['email'], $user['email'], $user['name'], $user_id);
            } else {
                // If preference is already set correctly - don't change it
                $update_stmt = $conn->prepare("
                    UPDATE users 
                    SET google_id = ?, 
                        google_email = ?, 
                        email = ?,
                        name = COALESCE(NULLIF(?, ''), name), 
                        updated_at = NOW() 
                    WHERE id = ?
                ");
                $update_stmt->bind_param("ssssi", $user['sub'], $user['email'], $user['email'], $user['name'], $user_id);
            }
            
            $update_stmt->execute();
            $update_stmt->close();
            
            // Log account merging
            if (empty($existing['google_id'])) {
                error_log("Account merged: user_id={$user_id}, email={$user['email']}, old_provider={$existing['auth_provider']}");
            }
        } else {
            // 🔥 FIX 3: New user - create with notification_email_preference='google'
            $insert_stmt = $conn->prepare("
                INSERT INTO users (email, google_id, google_email, name, auth_provider, is_active, is_premium, notification_email_preference) 
                VALUES (?, ?, ?, ?, 'google', 1, 0, 'google')
            ");
            $insert_stmt->bind_param("ssss", $user['email'], $user['sub'], $user['email'], $user['name']);
            $insert_stmt->execute();
            $user_id = $insert_stmt->insert_id;
            $is_premium = 0;
            $insert_stmt->close();
            
            error_log("New Google account created: user_id={$user_id}, email={$user['email']}, notification_preference=google");
        }
        
        $check_stmt->close();
        $conn->close();

        // Set session
        $_SESSION['logged_in'] = true;
        $_SESSION['user'] = [
            'id' => $user_id,
            'email' => $user['email'],
            'name' => $user['name'] ?? '',
            'picture' => $user['picture'] ?? '',
            'is_premium' => $is_premium,
            'auth_provider' => 'google',
            'google_id' => $user['sub']
        ];

        header('Location: /dashboard.php');
        exit;
    }

} catch (Exception $e) {
    error_log("Google OAuth error: " . $e->getMessage());
    
    if (isset($_SESSION['logged_in']) && $_SESSION['logged_in'] === true) {
        // If this was a linking attempt - redirect to dashboard with error
        header('Location: /dashboard?error=' . urlencode($e->getMessage()));
    } else {
        // If this was a login - redirect to main page
        header('Location: /?error=auth_failed');
    }
    exit;
}
?>