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
                    parent_id,          -- ADD this field
                    is_child,           -- ADD this field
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
                    'parent_id' => $row['parent_id'],      // ADD
                    'is_child' => $row['is_child'] ?? 0,   // ADD (default 0)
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
                    parent_id,          -- ADD this field
                    is_child,           -- ADD this field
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
                'parent_id' => $row['parent_id'],      // ADD
                'is_child' => $row['is_child'] ?? 0,   // ADD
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
                    parent_id,          -- ADD this field
                    is_child,           -- ADD this field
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
                    'parent_id' => $row['parent_id'],      // ADD
                    'is_child' => $row['is_child'] ?? 0,   // ADD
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
                    parent_id,          -- ADD this field
                    is_child,           -- ADD this field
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
                    'parent_id' => $row['parent_id'],      // ADD
                    'is_child' => $row['is_child'] ?? 0,   // ADD
                    'created_at' => $row['created_at']
                ];
            }
            
            echo json_encode(['success' => true, 'markets' => $markets]);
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