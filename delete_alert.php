<?php
// Correct version of delete_alert.php

error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);

// Include config BEFORE session_start (like in dashboard.php)
require_once __DIR__ . '/config.php';

// Start session (like in dashboard.php)
session_start();

// JSON response
header('Content-Type: application/json');

// Debug mode
$debug = true;

if ($debug) {
    error_log("=== DELETE ALERT DEBUG ===");
    error_log("Session ID: " . session_id());
    error_log("Full session: " . print_r($_SESSION, true));
    error_log("POST data: " . print_r($_POST, true));
}

// Check method
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode([
        'success' => false, 
        'message' => 'Method not allowed'
    ]);
    exit;
}

// CORRECT authorization check (like in dashboard.php!)
$user_id = $_SESSION['user']['id'] ?? 0;

if (!$user_id || empty($user_id)) {
    http_response_code(401);
    echo json_encode([
        'success' => false, 
        'message' => 'Unauthorized',
        'debug' => $debug ? [
            'session_user_exists' => isset($_SESSION['user']),
            'session_user_id_exists' => isset($_SESSION['user']['id']),
            'user_id_value' => $user_id,
            'session_keys' => array_keys($_SESSION),
            'session_user_keys' => isset($_SESSION['user']) ? array_keys($_SESSION['user']) : null,
            'session_id' => session_id()
        ] : null
    ]);
    exit;
}

// Check alert_id
if (!isset($_POST['alert_id']) || empty($_POST['alert_id'])) {
    http_response_code(400);
    echo json_encode([
        'success' => false, 
        'message' => 'Alert ID is required'
    ]);
    exit;
}

$alert_id = intval($_POST['alert_id']);

if ($alert_id <= 0) {
    http_response_code(400);
    echo json_encode([
        'success' => false, 
        'message' => 'Invalid alert ID'
    ]);
    exit;
}

try {
    $conn = getDBConnection();
    
    if (!$conn) {
        throw new Exception('Database connection failed');
    }
    
    // Check that alert belongs to user
    $stmt = $conn->prepare("SELECT id FROM alerts WHERE id = ? AND user_id = ?");
    
    if (!$stmt) {
        throw new Exception('Prepare statement failed: ' . $conn->error);
    }
    
    $stmt->bind_param("ii", $alert_id, $user_id);
    $stmt->execute();
    $result = $stmt->get_result();
    if ($result->num_rows === 0) {
        $stmt->close();
        $conn->close();
        http_response_code(404);
        echo json_encode([
            'success' => false, 
            'message' => 'Alert not found or access denied',
            'debug' => $debug ? [
                'alert_id' => $alert_id,
                'user_id' => $user_id
            ] : null
        ]);
        exit;
    }
    
    $stmt->close();
    
    // Delete alert
    $stmt = $conn->prepare("DELETE FROM alerts WHERE id = ? AND user_id = ?");
    
    if (!$stmt) {
        throw new Exception('Prepare delete statement failed: ' . $conn->error);
    }
    
    $stmt->bind_param("ii", $alert_id, $user_id);
    
    if (!$stmt->execute()) {
        throw new Exception('Delete execution failed: ' . $stmt->error);
    }
    
    $affected_rows = $stmt->affected_rows;
    $stmt->close();
    $conn->close();
    
    if ($affected_rows > 0) {
        http_response_code(200);
        echo json_encode([
            'success' => true, 
            'message' => 'Alert deleted successfully',
            'debug' => $debug ? [
                'deleted_alert_id' => $alert_id,
                'affected_rows' => $affected_rows
            ] : null
        ]);
    } else {
        http_response_code(500);
        echo json_encode([
            'success' => false, 
            'message' => 'No rows affected'
        ]);
    }
} catch (Exception $e) {
    error_log("Delete alert exception: " . $e->getMessage());
    error_log("Stack trace: " . $e->getTraceAsString());
    
    http_response_code(500);
    echo json_encode([
        'success' => false, 
        'message' => 'Internal server error',
        'debug' => $debug ? [
            'error' => $e->getMessage()
        ] : null
    ]);
}
?>