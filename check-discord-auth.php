<?php
require_once 'config.php';
session_start();
requireAuth();

header('Content-Type: application/json');

$user_id = $_SESSION['user']['id'] ?? 0;

// Get current connections
$connections = getUserConnections($user_id);

// Return Discord status
echo json_encode([
    'connected' => $connections['discord']['connected'],
    'username' => $connections['discord']['username'] ?? null,
    'email' => $connections['discord']['email'] ?? null
]);
?>