<?php
require_once 'config.php';
session_start();
requireAuth();

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonError('Invalid request method');
}

$action = $_POST['action'] ?? 'set_custom'; // 'set_custom' or 'change_preference'
$user_id = $_SESSION['user']['id'] ?? 0;

try {
    $conn = getDBConnection();
    
    if ($action === 'set_custom') {
        // Установить кастомный email
        $new_email = trim($_POST['notification_email'] ?? '');
        
        // Валидация email
        if (empty($new_email)) {
            jsonError('Email cannot be empty');
        }
        
        if (!filter_var($new_email, FILTER_VALIDATE_EMAIL)) {
            jsonError('Invalid email format');
        }
        
        if (strlen($new_email) > 255) {
            jsonError('Email is too long');
        }
        
        // Проверить, не использует ли этот email другой пользователь как ОСНОВНОЙ email
        $check_stmt = $conn->prepare("
            SELECT id FROM users 
            WHERE email = ? AND id != ? AND auth_provider = 'email'
        ");
        $check_stmt->bind_param("si", $new_email, $user_id);
        $check_stmt->execute();
        
        if ($check_stmt->get_result()->num_rows > 0) {
            $check_stmt->close();
            $conn->close();
            jsonError('This email is already used by another account');
        }
        $check_stmt->close();
        
        // Обновить notification_custom_email и установить preference = 'custom'
        $stmt = $conn->prepare("
            UPDATE users 
            SET notification_custom_email = ?,
                notification_email_preference = 'custom',
                updated_at = NOW()
            WHERE id = ?
        ");
        
        $stmt->bind_param("si", $new_email, $user_id);
        
        if (!$stmt->execute()) {
            $stmt->close();
            $conn->close();
            jsonError('Failed to update notification email');
        }
        
        $stmt->close();
        $conn->close();
        
        jsonSuccess([
            'message' => 'Notification email updated successfully',
            'notification_email' => $new_email,
            'preference' => 'custom'
        ]);
        
    } elseif ($action === 'change_preference') {
        // Переключить preference между main/google/custom
        $preference = $_POST['preference'] ?? '';
        
        if (empty($preference) || !in_array($preference, ['main', 'google', 'custom'])) {
            $conn->close();
            jsonError('Invalid preference');
        }
        
        // Проверить что выбранный preference доступен
        $check_stmt = $conn->prepare("
            SELECT email, google_email, notification_custom_email 
            FROM users 
            WHERE id = ?
        ");
        $check_stmt->bind_param("i", $user_id);
        $check_stmt->execute();
        $user_data = $check_stmt->get_result()->fetch_assoc();
        $check_stmt->close();
        
        // Валидация доступности
        if ($preference === 'main') {
            if (empty($user_data['email']) || strpos($user_data['email'], 'telegram_') === 0) {
                $conn->close();
                jsonError('Main email is not available');
            }
        } elseif ($preference === 'google') {
            if (empty($user_data['google_email'])) {
                $conn->close();
                jsonError('Google email is not linked');
            }
        } elseif ($preference === 'custom') {
            if (empty($user_data['notification_custom_email'])) {
                $conn->close();
                jsonError('Custom email is not set');
            }
        }
        
        // Обновить preference
        updateNotificationEmailPreference($user_id, $preference);
        
        $conn->close();
        
        jsonSuccess([
            'message' => 'Email preference updated successfully',
            'preference' => $preference
        ]);
        
    } else {
        $conn->close();
        jsonError('Invalid action');
    }
    
} catch (Exception $e) {
    error_log("Update notification email error: " . $e->getMessage());
    jsonError('Server error: ' . $e->getMessage());
}
?>