<?php
require_once 'config.php';
session_start();
requireAuth();

header('Content-Type: application/json');

$user_id = $_SESSION['user']['id'] ?? 0;

// Get current connections
$connections = getUserConnections($user_id);

// Return Telegram status
echo json_encode([
    'connected' => $connections['telegram']['connected'],
    'username' => $connections['telegram']['username'] ?? null
]);
?>