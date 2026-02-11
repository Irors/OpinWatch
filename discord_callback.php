<?php
require_once 'config.php';
session_start();

// Check state for CSRF protection
$state_valid = false;
$state_session_key = '';

if (isset($_GET['state'])) {
    // Check discord_state
    if (isset($_SESSION['discord_state']) && $_GET['state'] === $_SESSION['discord_state']) {
        $state_valid = true;
        $state_session_key = 'discord_state';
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
    $token_url = 'https://discord.com/api/oauth2/token';
    $post_data = [
        'client_id' => DISCORD_CLIENT_ID,
        'client_secret' => DISCORD_CLIENT_SECRET,
        'grant_type' => 'authorization_code',
        'code' => $_GET['code'],
        'redirect_uri' => DISCORD_REDIRECT_URI
    ];

    $ch = curl_init($token_url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post_data));
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/x-www-form-urlencoded']);
    $response = curl_exec($ch);
    
    if (curl_errno($ch)) {
        throw new Exception('cURL error: ' . curl_error($ch));
    }
    
    curl_close($ch);

    $token_data = json_decode($response, true);

    if (!isset($token_data['access_token'])) {
        error_log("Discord token response: " . $response);
        throw new Exception('No access token received from Discord');
    }

    // Get Discord user information
    $userinfo_url = 'https://discord.com/api/users/@me';
    
    $ch = curl_init($userinfo_url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Authorization: Bearer ' . $token_data['access_token']
    ]);
    $user_response = curl_exec($ch);
    
    if (curl_errno($ch)) {
        throw new Exception('cURL error: ' . curl_error($ch));
    }
    
    curl_close($ch);
    
    $discord_user = json_decode($user_response, true);

    if (!isset($discord_user['id'])) {
        error_log("Discord user response: " . $user_response);
        throw new Exception('Invalid Discord user data');
    }

    // Get Discord username in format username#discriminator or just username
    $discord_username = $discord_user['username'];
    if (isset($discord_user['discriminator']) && $discord_user['discriminator'] !== '0') {
        $discord_username .= '#' . $discord_user['discriminator'];
    }
    
    $discord_email = $discord_user['email'] ?? null;
    
    // Check: is this linking to existing account or new login?
    $is_linking = isset($_SESSION['logged_in']) && $_SESSION['logged_in'] === true;
    if ($is_linking) {
        // LINKING MODE: user is already authorized
        $user_id = $_SESSION['user']['id'];
        
        // Link Discord to current user
        linkDiscordAccount($user_id, $discord_user['id'], $discord_username, $discord_email);
        
        // Update session with new Discord data
        $_SESSION['user']['discord_id'] = $discord_user['id'];
        $_SESSION['user']['discord_username'] = $discord_username;
        if ($discord_email) {
            $_SESSION['user']['discord_email'] = $discord_email;
        }
        
        // Redirect back to dashboard with success message
        header('Location: /dashboard?success=discord_linked');
        exit;
        
    } else {
        // LOGIN MODE: new login or registration
        $conn = getDBConnection();
        
        // Check if user exists by discord_id
        $check_stmt = $conn->prepare("
            SELECT id, email, name, is_premium 
            FROM users 
            WHERE discord_id = ?
        ");
        $check_stmt->bind_param("s", $discord_user['id']);
        $check_stmt->execute();
        $result = $check_stmt->get_result();
        
        if ($result->num_rows > 0) {
            // User exists - update data
            $existing = $result->fetch_assoc();
            $user_id = $existing['id'];
            $is_premium = $existing['is_premium'];
            
            $update_stmt = $conn->prepare("
                UPDATE users 
                SET discord_username = ?, updated_at = NOW() 
                WHERE id = ?
            ");
            $update_stmt->bind_param("si", $discord_username, $user_id);
            $update_stmt->execute();
            $update_stmt->close();
            
        } else {
            // Check if user with this email already exists
            if ($discord_email) {
                $email_check = $conn->prepare("SELECT id, is_premium FROM users WHERE email = ?");
                $email_check->bind_param("s", $discord_email);
                $email_check->execute();
                $email_result = $email_check->get_result();
                
                if ($email_result->num_rows > 0) {
                    // User with this email already exists - link Discord to them
                    $existing = $email_result->fetch_assoc();
                    $user_id = $existing['id'];
                    $is_premium = $existing['is_premium'];
                    $update_stmt = $conn->prepare("
                        UPDATE users 
                        SET discord_id = ?, discord_username = ?, discord_email = ?, updated_at = NOW() 
                        WHERE id = ?
                    ");
                    $update_stmt->bind_param("sssi", $discord_user['id'], $discord_username, $discord_email, $user_id);
                    $update_stmt->execute();
                    $update_stmt->close();
                    
                } else {
                    // New user - create
                    $user_name = $discord_user['global_name'] ?? $discord_user['username'] ?? 'Discord User';
                    $user_email = $discord_email ?: 'discord_' . $discord_user['id'] . '@opinwatch.com';
                    
                    $insert_stmt = $conn->prepare("
                        INSERT INTO users (email, discord_id, discord_username, discord_email, name, auth_provider, is_active, is_premium) 
                        VALUES (?, ?, ?, ?, ?, 'discord', 1, 0)
                    ");
                    $insert_stmt->bind_param("sssss", $user_email, $discord_user['id'], $discord_username, $discord_email, $user_name);
                    $insert_stmt->execute();
                    $user_id = $insert_stmt->insert_id;
                    $is_premium = 0;
                    $insert_stmt->close();
                }
                
                $email_check->close();
            } else {
                // No email from Discord - create with temporary
                $user_name = $discord_user['global_name'] ?? $discord_user['username'] ?? 'Discord User';
                $user_email = 'discord_' . $discord_user['id'] . '@opinwatch.com';
                
                $insert_stmt = $conn->prepare("
                    INSERT INTO users (email, discord_id, discord_username, name, auth_provider, is_active, is_premium) 
                    VALUES (?, ?, ?, ?, 'discord', 1, 0)
                ");
                $insert_stmt->bind_param("ssss", $user_email, $discord_user['id'], $discord_username, $user_name);
                $insert_stmt->execute();
                $user_id = $insert_stmt->insert_id;
                $is_premium = 0;
                $insert_stmt->close();
            }
        }
        
        $check_stmt->close();
        $conn->close();

        // Set session
        $_SESSION['logged_in'] = true;
        $_SESSION['user'] = [
            'id' => $user_id,
            'email' => $discord_email ?: 'discord_' . $discord_user['id'] . '@opinwatch.com',
            'name' => $discord_user['global_name'] ?? $discord_user['username'] ?? '',
            'is_premium' => $is_premium,
            'auth_provider' => 'discord',
            'discord_id' => $discord_user['id'],
            'discord_username' => $discord_username
        ];
        
        if ($discord_email) {
            $_SESSION['user']['discord_email'] = $discord_email;
        }

        header('Location: /dashboard.php');
        exit;
    }

} catch (Exception $e) {
    error_log("Discord OAuth error: " . $e->getMessage());
    
    if (isset($_SESSION['logged_in']) && $_SESSION['logged_in'] === true) {
        // If this was a linking attempt - redirect to dashboard with error
        header('Location: /dashboard?error=' . urlencode($e->getMessage()));
    } else {
        // If this was a login - redirect to home
        header('Location: /?error=auth_failed');
    }
    exit;
}
?>