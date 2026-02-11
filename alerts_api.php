<?php
require_once 'config.php';
session_start();
requireAuth();

header('Content-Type: application/json');

$action = $_GET['action'] ?? '';

try {
    $conn = getDBConnection();
    
    switch ($action) {
        case 'search':
            // Search markets by name
            $query = $_GET['q'] ?? '';
            $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 10;
            
            if (empty($query)) {
                echo json_encode(['success' => true, 'markets' => []]);
                exit;
            }
            
            // Search by event_name
            $search_term = '%' . $query . '%';
            $stmt = $conn->prepare("
                SELECT 
                    id,
                    event_id,
                    event_name,
                    category,
                    volume,
                    yes_buy_price,
                    no_buy_price,
                    created_at
                FROM opinion_events
                WHERE event_name LIKE ?
                ORDER BY volume DESC, created_at DESC
                LIMIT ?
            ");
            $stmt->bind_param("si", $search_term, $limit);
            $stmt->execute();
            $result = $stmt->get_result();
            
            $markets = [];
            while ($row = $result->fetch_assoc()) {
                $markets[] = [
                    'id' => $row['id'],
                    'event_id' => $row['event_id'],
                    'name' => $row['event_name'],
                    'category' => $row['category'],
                    'volume' => $row['volume'],
                    'yes_buy_price' => $row['yes_buy_price'],
                    'no_buy_price' => $row['no_buy_price'],
                    'created_at' => $row['created_at']
                ];
            }
            
            echo json_encode(['success' => true, 'markets' => $markets]);
            break;
            
        case 'get':
            // Get one market by ID
            $market_id = $_GET['id'] ?? 0;
            
            $stmt = $conn->prepare("
                SELECT 
                    id,
                    event_id,
                    event_name,
                    category,
                    volume,
                    created_at
                FROM opinion_events
                WHERE id = ?
            ");
            $stmt->bind_param("i", $market_id);
            $stmt->execute();
            $result = $stmt->get_result();
            
            if ($result->num_rows === 0) {
                throw new Exception('Market not found');
            }
            
            $row = $result->fetch_assoc();
            $market = [
                'id' => $row['id'],
                'event_id' => $row['event_id'],
                'name' => $row['event_name'],
                'category' => $row['category'],
                'volume' => $row['volume'],
                'created_at' => $row['created_at']
            ];
            
            echo json_encode(['success' => true, 'market' => $market]);
            break;
            
        case 'categories':
            // Get list of all categories
            $stmt = $conn->prepare("
                SELECT DISTINCT category 
                FROM opinion_events 
                WHERE category IS NOT NULL 
                ORDER BY category
            ");
            $stmt->execute();
            $result = $stmt->get_result();
            
            $categories = [];
            while ($row = $result->fetch_assoc()) {
                $categories[] = $row['category'];
            }
            
            echo json_encode(['success' => true, 'categories' => $categories]);
            break;
        case 'recent':
            // Get recently created markets
            $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 20;
            
            $stmt = $conn->prepare("
                SELECT 
                    id,
                    event_id,
                    event_name,
                    category,
                    volume,
                    created_at
                FROM opinion_events
                ORDER BY created_at DESC
                LIMIT ?
            ");
            $stmt->bind_param("i", $limit);
            $stmt->execute();
            $result = $stmt->get_result();
            
            $markets = [];
            while ($row = $result->fetch_assoc()) {
                $markets[] = [
                    'id' => $row['id'],
                    'event_id' => $row['event_id'],
                    'name' => $row['event_name'],
                    'category' => $row['category'],
                    'volume' => $row['volume'],
                    'created_at' => $row['created_at']
                ];
            }
            
            echo json_encode(['success' => true, 'markets' => $markets]);
            break;
            
        case 'top':
            // Get top markets by volume
            $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 20;
            
            $stmt = $conn->prepare("
                SELECT 
                    id,
                    event_id,
                    event_name,
                    category,
                    volume,
                    created_at
                FROM opinion_events
                ORDER BY volume DESC
                LIMIT ?
            ");
            $stmt->bind_param("i", $limit);
            $stmt->execute();
            $result = $stmt->get_result();
            
            $markets = [];
            while ($row = $result->fetch_assoc()) {
                $markets[] = [
                    'id' => $row['id'],
                    'event_id' => $row['event_id'],
                    'name' => $row['event_name'],
                    'category' => $row['category'],
                    'volume' => $row['volume'],
                    'created_at' => $row['created_at']
                ];
            }
            
            echo json_encode(['success' => true, 'markets' => $markets]);
            break;
        
        case 'create':
            // Get user_id from session
            $user_id = $_SESSION['user']['id'] ?? 0;
            
            if (!$user_id) {
                throw new Exception('Unauthorized');
            }
            
            // Get JSON data from request body
            $input = file_get_contents('php://input');
            $data = json_decode($input, true);
            
            if (!$data) {
                throw new Exception('Invalid JSON data');
            }
            
            // Validate required fields
            $required_fields = ['title', 'description', 'alert_type', 'parameters'];
            foreach ($required_fields as $field) {
                if (!isset($data[$field])) {
                    throw new Exception("Missing required field: $field");
                }
            }
            
            $title = $data['title'];
            $description = $data['description'];
            $alert_type = $data['alert_type'];
            $parameters = $data['parameters'];
            $notify_telegram = $data['notify_telegram'] ?? false;
            $notify_email = $data['notify_email'] ?? false;
            $notify_discord = $data['notify_discord'] ?? false;
            
            // Check: at least one notification channel must be selected
            if (!$notify_telegram && !$notify_email && !$notify_discord) {
                throw new Exception('At least one notification channel must be selected');
            }
            // Validate alert_type
            $valid_types = ['price_target', 'whale', 'new_events', 'wallet_watch', 'portfolio'];
            if (!in_array($alert_type, $valid_types)) {
                throw new Exception('Invalid alert type');
            }
            
            // Validate parameters
            switch ($alert_type) {
                case 'price_target':
                    if (!isset($parameters['event_id']) || 
                        !isset($parameters['target_price']) || 
                        !isset($parameters['outcome']) || 
                        !isset($parameters['direction'])) {
                        throw new Exception('Missing required parameters for price_target alert');
                    }
                    break;
                    
                case 'whale':
                    if (!isset($parameters['event_id']) || !isset($parameters['min_amount'])) {
                        throw new Exception('Missing required parameters for whale alert');
                    }
                    break;
                    
                case 'new_events':
                    if (!isset($parameters['event_id'])) {
                        throw new Exception('Missing required parameters for new_events alert');
                    }
                    break;
            }
            
            // Insert alert into DB
            $stmt = $conn->prepare("
                INSERT INTO alerts (
                    user_id,
                    alert_type,
                    title,
                    description,
                    parameters,
                    notify_telegram,
                    notify_email,
                    notify_discord,
                    is_active,
                    created_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, NOW())
            ");
            
            $parameters_json = json_encode($parameters);
            $notify_telegram_int = $notify_telegram ? 1 : 0;
            $notify_email_int = $notify_email ? 1 : 0;
            $notify_discord_int = $notify_discord ? 1 : 0;
            
            $stmt->bind_param(
                "issssiis",
                $user_id,
                $alert_type,
                $title,
                $description,
                $parameters_json,
                $notify_telegram_int,
                $notify_email_int,
                $notify_discord_int
            );
            
            if (!$stmt->execute()) {
                throw new Exception('Failed to create alert: ' . $stmt->error);
            }
            
            $alert_id = $stmt->insert_id;
            
            echo json_encode([
                'success' => true,
                'message' => 'Alert created successfully',
                'alert_id' => $alert_id
            ]);
            break;
        
        default:
            throw new Exception('Invalid action');
    }
    
    $conn->close();
    
} catch (Exception $e) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage()
    ]);
}
?>