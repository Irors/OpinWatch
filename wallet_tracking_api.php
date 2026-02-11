<?php
require_once 'config.php';
session_start();
requireAuth();

header('Content-Type: application/json');

function cache_existing_wallet_trades($tracking_id, $wallet_address) {
    $api_url = "https://openapi.opinion.trade/openapi/trade/user/" . urlencode($wallet_address);
    
    // Делаем запрос к Opinion API
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $api_url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
    'Accept: application/json',
    'User-Agent: OpinWatch/1.0',
    'apikey: 88JUUPaq5hohjVionBGHO33G6GHQ9gSw'
]);
    
    $response = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    
    if ($http_code !== 200 || !$response) {
        throw new Exception("Failed to fetch wallet trades from Opinion API");
    }
    
    $data = json_decode($response, true);
    if (!isset($data['result']['list']) || !is_array($data['result']['list'])) {
        // Нет транзакций или неверный формат - это нормально для новых кошельков
        return;
    }
    
    $trades = $data['result']['list'];
if (empty($trades)) {
    return; // Нет транзакций для кэширования
}
    
    
    $conn = getDBConnection();
    
    // Подготавливаем SQL для вставки
    $stmt = $conn->prepare("
        INSERT INTO wallet_tx_cache (
            tracked_wallet_id,
            tx_hash,
            wallet_address,
            event_id,
            market_name,
            trade_type,
            outcome,
            amount,
            price,
            timestamp,
            notified,
            created_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, NOW())
        ON DUPLICATE KEY UPDATE notified = 1
    ");
    
    $cached_count = 0;
    
    foreach ($trades as $trade) {
        try {
$tx_hash = $trade['txHash'] ?? null;
$event_id = $trade['marketId'] ?? null;
$market_name = $trade['marketTitle'] ?? 'Unknown';
$trade_type = strtoupper($trade['side'] ?? 'BUY');
$outcome = strtoupper($trade['outcome'] ?? 'YES');
            
            // Получаем amount из первого outcome
            $amount = floatval($trade['amount'] ?? 0);
            if (isset($trade['outcomes']) && is_array($trade['outcomes']) && !empty($trade['outcomes'])) {
                $amount = floatval($trade['outcomes'][0]['amount'] ?? 0);
            }
            
            $price = floatval($trade['price'] ?? 0);
            $timestamp = $trade['createdAt'] ?? time();
if (is_numeric($timestamp)) {
    $timestamp = date('Y-m-d H:i:s', $timestamp);
}
            
            // Пропускаем, если нет обязательных данных
            if (!$tx_hash || !$event_id) {
                continue;
            }
            
            // Конвертируем timestamp из миллисекунд в datetime
            if (is_numeric($timestamp) && $timestamp > 1000000000000) {
                $timestamp = date('Y-m-d H:i:s', $timestamp / 1000);
            }
            
            $stmt->bind_param(
                "isssssddss",
                $tracking_id,
                $tx_hash,
                $wallet_address,
                $event_id,
                $market_name,
                $trade_type,
                $outcome,
                $amount,
                $price,
                $timestamp
            );
            
            if ($stmt->execute()) {
                $cached_count++;
            }
            
        } catch (Exception $e) {
            error_log("Error caching trade: " . $e->getMessage());
            continue;
        }
    }
    
    $stmt->close();
    $conn->close();
    
    error_log("Cached $cached_count existing trades for wallet $wallet_address (tracking_id: $tracking_id)");
}

$action = $_GET['action'] ?? '';

$action = $_GET['action'] ?? '';

try {
    $conn = getDBConnection();
    $user_id = $_SESSION['user']['id'] ?? 0;
    
    if (!$user_id) {
        throw new Exception('Unauthorized');
    }
    
    switch ($action) {
        case 'create':
            // Create new wallet tracking
            $input = file_get_contents('php://input');
            $data = json_decode($input, true);
            
            if (!$data) {
                throw new Exception('Invalid JSON data');
            }
            
            // Validate required fields
            $wallet_address = $data['wallet_address'] ?? '';
            $wallet_label = $data['wallet_label'] ?? '';
            $min_trade_amount = $data['min_trade_amount'] ?? null;
            $notify_telegram = $data['notify_telegram'] ?? false;
            $notify_email = $data['notify_email'] ?? false;
            $notify_discord = $data['notify_discord'] ?? false;
            
            if (empty($wallet_address)) {
                throw new Exception('Wallet address is required');
            }
            
            // Validate Ethereum address format
            if (!preg_match('/^0x[a-fA-F0-9]{40}$/', $wallet_address)) {
                throw new Exception('Invalid Ethereum address format');
            }
            
            // Check if at least one notification channel is selected
            if (!$notify_telegram && !$notify_email && !$notify_discord) {
                throw new Exception('At least one notification channel must be selected');
            }
            
            // Check if wallet is already being tracked by this user
            $stmt = $conn->prepare("
                SELECT id FROM tracked_wallets 
                WHERE user_id = ? AND wallet_address = ? AND is_active = 1
            ");
            $stmt->bind_param("is", $user_id, $wallet_address);
            $stmt->execute();
            $result = $stmt->get_result();
            
            if ($result->num_rows > 0) {
                throw new Exception('You are already tracking this wallet');
            }
            
            // Insert into tracked_wallets table
            $stmt = $conn->prepare("
                INSERT INTO tracked_wallets (
                    user_id,
                    wallet_address,
                    wallet_label,
                    min_trade_amount,
                    notify_telegram,
                    notify_email,
                    notify_discord,
                    is_active,
                    created_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, 1, NOW())
            ");
            
            $notify_telegram_int = $notify_telegram ? 1 : 0;
            $notify_email_int = $notify_email ? 1 : 0;
            $notify_discord_int = $notify_discord ? 1 : 0;
            
            $stmt->bind_param(
                "issdiii",
                $user_id,
                $wallet_address,
                $wallet_label,
                $min_trade_amount,
                $notify_telegram_int,
                $notify_email_int,
                $notify_discord_int
            );
            
            if (!$stmt->execute()) {
                throw new Exception('Failed to create wallet tracking: ' . $stmt->error);
            }
            
$tracking_id = $stmt->insert_id;

try {
    cache_existing_wallet_trades($tracking_id, $wallet_address);
} catch (Exception $e) {
    error_log("Failed to cache existing trades for wallet $wallet_address: " . $e->getMessage());
}

echo json_encode([
    'success' => true,
    'message' => 'Wallet tracking created successfully',
    'tracking_id' => $tracking_id
]);
break;
            
        case 'list':
            $stmt = $conn->prepare("
                SELECT 
                    id,
                    wallet_address,
                    wallet_label,
                    min_trade_amount,
                    notify_telegram,
                    notify_email,
                    notify_discord,
                    total_notifications_sent,
                    last_notification_at,
                    created_at
                FROM tracked_wallets
                WHERE user_id = ? AND is_active = 1
                ORDER BY created_at DESC
            ");
            $stmt->bind_param("i", $user_id);
            $stmt->execute();
            $result = $stmt->get_result();
            
            $wallets = [];
            while ($row = $result->fetch_assoc()) {
                $wallets[] = [
                    'id' => $row['id'],
                    'wallet_address' => $row['wallet_address'],
                    'wallet_label' => $row['wallet_label'],
                    'min_trade_amount' => $row['min_trade_amount'],
                    'notify_telegram' => (bool)$row['notify_telegram'],
                    'notify_email' => (bool)$row['notify_email'],
                    'notify_discord' => (bool)$row['notify_discord'],
                    'total_notifications_sent' => $row['total_notifications_sent'],
                    'last_notification_at' => $row['last_notification_at'],
                    'created_at' => $row['created_at']
                ];
            }
            
            echo json_encode([
                'success' => true,
                'wallets' => $wallets
            ]);
            break;
            
        case 'get':
            // Get specific tracked wallet
            $tracking_id = $_GET['id'] ?? 0;
            
            $stmt = $conn->prepare("
                SELECT 
                    id,
                    wallet_address,
                    wallet_label,
                    min_trade_amount,
                    notify_telegram,
                    notify_email,
                    notify_discord,
                    total_notifications_sent,
                    last_notification_at,
                    created_at
                FROM tracked_wallets
                WHERE id = ? AND user_id = ? AND is_active = 1
            ");
            $stmt->bind_param("ii", $tracking_id, $user_id);
            $stmt->execute();
            $result = $stmt->get_result();
            
            if ($result->num_rows === 0) {
                throw new Exception('Tracked wallet not found');
            }
            
            $row = $result->fetch_assoc();
            $wallet = [
                'id' => $row['id'],
                'wallet_address' => $row['wallet_address'],
                'wallet_label' => $row['wallet_label'],
                'min_trade_amount' => $row['min_trade_amount'],
                'notify_telegram' => (bool)$row['notify_telegram'],
                'notify_email' => (bool)$row['notify_email'],
                'notify_discord' => (bool)$row['notify_discord'],
                'total_notifications_sent' => $row['total_notifications_sent'],
                'last_notification_at' => $row['last_notification_at'],
                'created_at' => $row['created_at']
            ];
            
            echo json_encode([
                'success' => true,
                'wallet' => $wallet
            ]);
            break;
            
        case 'update':
    // Update tracked wallet settings
    $input = file_get_contents('php://input');
    $data = json_decode($input, true);
    
    // Логирование для отладки
    error_log("Update wallet request: " . json_encode($data));
    
    if (!$data) {
        throw new Exception('Invalid JSON data');
    }
    
    $tracking_id = isset($data['id']) ? (int)$data['id'] : 0;
    $wallet_label = isset($data['wallet_label']) ? trim($data['wallet_label']) : '';
    $min_trade_amount = isset($data['min_trade_amount']) ? $data['min_trade_amount'] : null;
    $notify_telegram = isset($data['notify_telegram']) ? (bool)$data['notify_telegram'] : false;
    $notify_email = isset($data['notify_email']) ? (bool)$data['notify_email'] : false;
    $notify_discord = isset($data['notify_discord']) ? (bool)$data['notify_discord'] : false;
    
    if (!$tracking_id) {
        throw new Exception('Tracking ID is required');
    }
    
    // Check if at least one notification channel is selected
    if (!$notify_telegram && !$notify_email && !$notify_discord) {
        throw new Exception('At least one notification channel must be selected');
    }
    
    // Verify ownership
    $stmt = $conn->prepare("
        SELECT id FROM tracked_wallets 
        WHERE id = ? AND user_id = ? AND is_active = 1
    ");
    $stmt->bind_param("ii", $tracking_id, $user_id);
    $stmt->execute();
    $result = $stmt->get_result();
    
    if ($result->num_rows === 0) {
        throw new Exception('Tracked wallet not found or access denied');
    }
    $stmt->close();
    
    // Prepare min_trade_amount value
    if ($min_trade_amount === null || $min_trade_amount === '') {
        $min_trade_amount = null;
    } else {
        $min_trade_amount = (float)$min_trade_amount;
        if ($min_trade_amount < 0) {
            throw new Exception('Minimum trade amount cannot be negative');
        }
    }
    
    // Update
    if ($min_trade_amount === null) {
        $stmt = $conn->prepare("
            UPDATE tracked_wallets 
            SET wallet_label = ?,
                min_trade_amount = NULL,
                notify_telegram = ?,
                notify_email = ?,
                notify_discord = ?,
                updated_at = NOW()
            WHERE id = ? AND user_id = ?
        ");
        
        $notify_telegram_int = $notify_telegram ? 1 : 0;
        $notify_email_int = $notify_email ? 1 : 0;
        $notify_discord_int = $notify_discord ? 1 : 0;
        
        $stmt->bind_param(
            "siiiii",
            $wallet_label,
            $notify_telegram_int,
            $notify_email_int,
            $notify_discord_int,
            $tracking_id,
            $user_id
        );
    } else {
        $stmt = $conn->prepare("
            UPDATE tracked_wallets 
            SET wallet_label = ?,
                min_trade_amount = ?,
                notify_telegram = ?,
                notify_email = ?,
                notify_discord = ?,
                updated_at = NOW()
            WHERE id = ? AND user_id = ?
        ");
        
        $notify_telegram_int = $notify_telegram ? 1 : 0;
        $notify_email_int = $notify_email ? 1 : 0;
        $notify_discord_int = $notify_discord ? 1 : 0;
        
        $stmt->bind_param(
            "sdiiiii",
            $wallet_label,
            $min_trade_amount,
            $notify_telegram_int,
            $notify_email_int,
            $notify_discord_int,
            $tracking_id,
            $user_id
        );
    }
    
    if (!$stmt->execute()) {
        error_log("Update wallet error: " . $stmt->error);
        throw new Exception('Failed to update wallet tracking: ' . $stmt->error);
    }
    
    $stmt->close();
    
    error_log("Wallet updated successfully. ID: " . $tracking_id);
    
    echo json_encode([
        'success' => true,
        'message' => 'Wallet tracking updated successfully'
    ]);
    break;
            
        case 'delete':
            // Delete (deactivate) tracked wallet
            $input = file_get_contents('php://input');
            $data = json_decode($input, true);
            
            if (!$data) {
                throw new Exception('Invalid JSON data');
            }
            
            $tracking_id = $data['id'] ?? 0;
            
            if (!$tracking_id) {
                throw new Exception('Tracking ID is required');
            }
            
            // Verify ownership
            $stmt = $conn->prepare("
                SELECT id FROM tracked_wallets 
                WHERE id = ? AND user_id = ? AND is_active = 1
            ");
            $stmt->bind_param("ii", $tracking_id, $user_id);
            $stmt->execute();
            $result = $stmt->get_result();
            
            if ($result->num_rows === 0) {
                throw new Exception('Tracked wallet not found or access denied');
            }
            
            // Soft delete
            $stmt = $conn->prepare("
                UPDATE tracked_wallets 
                SET is_active = 0,
                    updated_at = NOW()
                WHERE id = ? AND user_id = ?
            ");
            $stmt->bind_param("ii", $tracking_id, $user_id);
            
            if (!$stmt->execute()) {
                throw new Exception('Failed to delete wallet tracking: ' . $stmt->error);
            }
            
            echo json_encode([
                'success' => true,
                'message' => 'Wallet tracking deleted successfully'
            ]);
            break;
            
        case 'trades':
            // Get trades for a specific tracked wallet
            $tracking_id = $_GET['id'] ?? 0;
            $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 50;
            
            if (!$tracking_id) {
                throw new Exception('Tracking ID is required');
            }
            
            // Verify ownership
            $stmt = $conn->prepare("
                SELECT wallet_address FROM tracked_wallets 
                WHERE id = ? AND user_id = ? AND is_active = 1
            ");
            $stmt->bind_param("ii", $tracking_id, $user_id);
            $stmt->execute();
            $result = $stmt->get_result();
            
            if ($result->num_rows === 0) {
                throw new Exception('Tracked wallet not found or access denied');
            }
            
            $row = $result->fetch_assoc();
            $wallet_address = $row['wallet_address'];
            
            // Get trades
            $stmt = $conn->prepare("
                SELECT 
                    id,
                    tx_hash,
                    event_id,
                    market_name,
                    trade_type,
                    outcome,
                    amount,
                    price,
                    notified,
                    created_at
                FROM wallet_tx_cache
                WHERE tracked_wallet_id = ?
                ORDER BY created_at DESC
                LIMIT ?
            ");
            $stmt->bind_param("ii", $tracking_id, $limit);
            $stmt->execute();
            $result = $stmt->get_result();
            
            $trades = [];
            while ($row = $result->fetch_assoc()) {
                $trades[] = [
                    'id' => $row['id'],
                    'tx_hash' => $row['tx_hash'],
                    'event_id' => $row['event_id'],
                    'market_name' => $row['market_name'],
                    'trade_type' => $row['trade_type'],
                    'outcome' => $row['outcome'],
                    'amount' => $row['amount'],
                    'price' => $row['price'],
                    'notified' => (bool)$row['notified'],
                    'created_at' => $row['created_at']
                ];
            }
            
            echo json_encode([
                'success' => true,
                'wallet_address' => $wallet_address,
                'trades' => $trades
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