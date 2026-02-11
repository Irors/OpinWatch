<?php
require_once 'config.php';
session_start();
requireAuth();

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonError('Invalid request method');
}

$preference = $_POST['preference'] ?? '';
$custom_email = $_POST['custom_email'] ?? null;
$user_id = $_SESSION['user']['id'] ?? 0;

if (empty($preference) || !in_array($preference, ['main', 'google', 'custom'])) {
    jsonError('Invalid preference');
}

// Если выбран custom, проверяем наличие email
if ($preference === 'custom') {
    if (empty($custom_email)) {
        jsonError('Custom email is required');
    }
    
    if (!filter_var($custom_email, FILTER_VALIDATE_EMAIL)) {
        jsonError('Invalid email format');
    }
}

try {
    updateNotificationEmailPreference($user_id, $preference, $custom_email);
    
    jsonSuccess([
        'message' => 'Email preference updated successfully',
        'preference' => $preference,
        'custom_email' => $preference === 'custom' ? $custom_email : null
    ]);
    
} catch (Exception $e) {
    jsonError($e->getMessage());
}
?>