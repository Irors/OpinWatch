<?php
require_once 'config.php';
session_start();
requireAuth();

// Only accept POST requests
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonError('Invalid request method');
}

$provider = $_POST['provider'] ?? '';
$user_id = $_SESSION['user']['id'] ?? 0;

if (empty($provider) || !in_array($provider, ['google', 'telegram', 'discord'])) {
    jsonError('Invalid provider');
}

try {
    $conn = getDBConnection();
    
    // КРИТИЧЕСКИ ВАЖНО: Если отвязываем Google и preference = 'google',
    // нужно переключить на 'main', если есть реальный email
    if ($provider === 'google') {
        // Проверяем текущее состояние пользователя
        $stmt = $conn->prepare("
            SELECT email, notification_email_preference, google_email 
            FROM users 
            WHERE id = ?
        ");
        $stmt->bind_param("i", $user_id);
        $stmt->execute();
        $result = $stmt->get_result();
        $user_data = $result->fetch_assoc();
        $stmt->close();
        
        $current_email = $user_data['email'];
        $current_preference = $user_data['notification_email_preference'];
        
        // Проверяем, есть ли реальный email (не telegram_*)
        $has_real_email = !empty($current_email) && strpos($current_email, 'telegram_') !== 0;
        
        // Если preference был 'google' и есть реальный email, переключаем на 'main'
        if ($current_preference === 'google' && $has_real_email) {
            $stmt = $conn->prepare("
                UPDATE users 
                SET notification_email_preference = 'main' 
                WHERE id = ?
            ");
            $stmt->bind_param("i", $user_id);
            $stmt->execute();
            $stmt->close();
        }
    }
    
    // Теперь выполняем стандартную отвязку
    unlinkProvider($user_id, $provider);
    
    // Get updated email from database
    $stmt = $conn->prepare("SELECT email FROM users WHERE id = ?");
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $result = $stmt->get_result();
    $user_data = $result->fetch_assoc();
    $stmt->close();
    $conn->close();
    
    // Update session
    $connections = getUserConnections($user_id);
    
    // Update session data
    if ($provider === 'google') {
        unset($_SESSION['user']['google_id']);
        // Update email in session to new one (telegram or temporary)
        $_SESSION['user']['email'] = $user_data['email'];
    } elseif ($provider === 'telegram') {
        unset($_SESSION['user']['telegram_id']);
        unset($_SESSION['user']['telegram_username']);
    } elseif ($provider === 'discord') {
        unset($_SESSION['user']['discord_id']);
        unset($_SESSION['user']['discord_username']);
        unset($_SESSION['user']['discord_email']);
    }
    
    jsonSuccess([
        'message' => ucfirst($provider) . ' account unlinked successfully',
        'connections' => $connections
    ]);
    
} catch (Exception $e) {
    jsonError($e->getMessage());
}
?>