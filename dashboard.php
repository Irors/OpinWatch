<?php
session_start();
require_once 'config.php';
require_once 'telegram_auth_helpers.php';
requireAuth();

$user_id = $_SESSION['user']['id'] ?? 0;
$user_name = $_SESSION['user']['name'] ?: 'User';
$user_email = $_SESSION['user']['email'] ?? '';
$auth_provider = $_SESSION['user']['auth_provider'] ?? 'email';
$user_picture = $_SESSION['user']['picture'] ?? '';
$telegram_username = $_SESSION['user']['telegram_username'] ?? '';

$connections = getUserConnections($user_id);

$custom_email = $connections['custom_notification_email'] ?? '';
$notification_pref = $connections['notification_email_preference'] ?? 'main';

$telegram_auth_token = null;
$telegram_deep_link = null;
if (!$connections['telegram']['connected']) {
    $telegram_data = getTelegramAuthToken($user_id);
    $telegram_auth_token = $telegram_data['token'];
    $telegram_deep_link = $telegram_data['deep_link'];
}

if ($connections['google']['connected']) {
    try {
        $conn = getDBConnection();
        $stmt = $conn->prepare("SELECT email FROM users WHERE id = ? AND google_id IS NOT NULL");
        $stmt->bind_param("i", $user_id);
        $stmt->execute();
        $result = $stmt->get_result();
        if ($row = $result->fetch_assoc()) {
            if (strpos($row['email'], 'telegram_') !== 0) {
                $connections['google']['email'] = $row['email'];
            }
        }
        $stmt->close();
        $conn->close();
    } catch (Exception $e) {
        error_log("Failed to get Google email: " . $e->getMessage());
    }
}

if (empty($user_name) || $user_name === 'User') {
    if (!empty($telegram_username)) {
        $user_name = '@' . $telegram_username;
    } elseif (!empty($user_email) && strpos($user_email, 'telegram_') !== 0) {
        $user_name = explode('@', $user_email)[0];
    }
}

$google_connected = $connections['google']['connected'];
$telegram_connected = $connections['telegram']['connected'];
$email_connected = $connections['email']['connected'];

$has_real_email_or_google = $google_connected || ($email_connected && strpos($user_email, 'telegram_') !== 0);

$telegram_notifications = $telegram_connected ? rand(100, 200) : 0;
$discord_connected = $connections['discord']['connected'];
$discord_username = $connections['discord']['username'] ?? '';
$email_notifications = $has_real_email_or_google ? rand(10, 50) : 0;

$success_message = '';
$error_message = '';

if (isset($_GET['success'])) {
    switch ($_GET['success']) {
        case 'google_linked':
            $success_message = 'Google account linked successfully!';
            break;
        case 'telegram_linked':
            $success_message = 'Telegram account linked successfully!';
            break;
        case 'unlinked':
            $success_message = 'Account unlinked successfully!';
            break;
        case 'discord_linked':
            $success_message = 'Discord account linked successfully!';
            break;
    }
}

if (isset($_GET['error'])) {
    $error_message = htmlspecialchars($_GET['error']);
}

if (!isset($_SESSION['google_state'])) {
    $_SESSION['google_state'] = bin2hex(random_bytes(16));
}
$google_link_url = getGoogleAuthUrl($_SESSION['google_state']);

if (!isset($_SESSION['discord_state'])) {
    $_SESSION['discord_state'] = bin2hex(random_bytes(16));
}

$active_alerts = [];
try {
    $conn = getDBConnection();
    $stmt = $conn->prepare("
        SELECT 
            id, alert_type, title, description, parameters,
            notify_telegram, notify_email, notify_discord,
            is_active, created_at
        FROM alerts
        WHERE user_id = ? AND is_active = 1
        ORDER BY created_at DESC
        LIMIT 3
    ");
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $result = $stmt->get_result();
    
    while ($row = $result->fetch_assoc()) {
        $icon_bg = 'bg-gray-100';
        $icon_html = '';
        
        switch ($row['alert_type']) {
            case 'price_target':
                $icon_bg = 'bg-blue-100';
                $icon_html = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M12 2v20M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>';
                break;
            case 'whale':
                $icon_bg = 'bg-yellow-100';
                $icon_html = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M2 12c0-5.523 4.477-10 10-10s10 4.477 10 10-4.477 10-10 10S2 17.523 2 12z"/><path d="M9 10h.01M15 10h.01M8 15h8"/></svg>';
                break;
            case 'new_events':
                $icon_bg = 'bg-purple-100';
                $icon_html = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M12 5v14M5 12h14"/></svg>';
                break;
        }
        
        $channels = [];
        if ($row['notify_telegram']) $channels[] = 'Telegram';
        if ($row['notify_email']) $channels[] = 'Email';
        if ($row['notify_discord']) $channels[] = 'Discord';
        $channel_str = implode(' + ', $channels) ?: 'No channels';
        
        $time_diff = time() - strtotime($row['created_at']);
        if ($time_diff < 3600) {
            $time_str = floor($time_diff / 60) . 'm ago';
        } elseif ($time_diff < 86400) {
            $time_str = floor($time_diff / 3600) . 'h ago';
        } else {
            $time_str = floor($time_diff / 86400) . 'd ago';
        }
        
        $active_alerts[] = [
            'id' => $row['id'],
            'icon_html' => $icon_html,
            'title' => $row['title'],
            'description' => 'Channels: ' . $channel_str,
            'time' => $time_str,
            'icon_bg' => $icon_bg,
            'alert_type' => $row['alert_type']
        ];
    }
    
    $stmt->close();
    $conn->close();
} catch (Exception $e) {
    error_log("Failed to load active alerts: " . $e->getMessage());
    $active_alerts = [];
}

$all_alerts = $active_alerts;

$all_alerts = [];
try {
    $conn = getDBConnection();
    $stmt = $conn->prepare("
        SELECT 
            id, alert_type, title, description, parameters,
            notify_telegram, notify_email, notify_discord,
            is_active, created_at
        FROM alerts
        WHERE user_id = ? AND is_active = 1
        ORDER BY created_at DESC
    ");
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $result = $stmt->get_result();
    
    while ($row = $result->fetch_assoc()) {
        $icon_bg = 'bg-gray-100';
        $icon_html = '';
        
        switch ($row['alert_type']) {
            case 'price_target':
                $icon_bg = 'bg-blue-100';
                $icon_html = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M12 2v20M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>';
                break;
            case 'whale':
                $icon_bg = 'bg-yellow-100';
                $icon_html = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M2 12c0-5.523 4.477-10 10-10s10 4.477 10 10-4.477 10-10 10S2 17.523 2 12z"/><path d="M9 10h.01M15 10h.01M8 15h8"/></svg>';
                break;
            case 'new_events':
                $icon_bg = 'bg-purple-100';
                $icon_html = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M12 5v14M5 12h14"/></svg>';
                break;
        }
        
        $channels = [];
        if ($row['notify_telegram']) $channels[] = 'Telegram';
        if ($row['notify_email']) $channels[] = 'Email';
        if ($row['notify_discord']) $channels[] = 'Discord';
        $channel_str = implode(' + ', $channels) ?: 'No channels';
        
        $time_diff = time() - strtotime($row['created_at']);
        if ($time_diff < 3600) {
            $time_str = floor($time_diff / 60) . 'm ago';
        } elseif ($time_diff < 86400) {
            $time_str = floor($time_diff / 3600) . 'h ago';
        } else {
            $time_str = floor($time_diff / 86400) . 'd ago';
        }
        
        $all_alerts[] = [
            'id' => $row['id'],
            'icon_html' => $icon_html,
            'title' => $row['title'],
            'description' => 'Channels: ' . $channel_str,
            'time' => $time_str,
            'icon_bg' => $icon_bg,
            'alert_type' => $row['alert_type']
        ];
    }
    
    $stmt->close();
    $conn->close();
} catch (Exception $e) {
    error_log("Failed to load all alerts: " . $e->getMessage());
    $all_alerts = [];
}

$tracked_wallets = [];
try {
    $conn = getDBConnection();
    $stmt = $conn->prepare("
        SELECT 
            id, wallet_address, wallet_label, min_trade_amount,
            notify_telegram, notify_email, notify_discord,
            is_active, created_at
        FROM tracked_wallets
        WHERE user_id = ? AND is_active = 1
        ORDER BY created_at DESC
        LIMIT 3
    ");
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $result = $stmt->get_result();
    
    while ($row = $result->fetch_assoc()) {
        $channels = [];
        if ($row['notify_telegram']) $channels[] = 'Telegram';
        if ($row['notify_email']) $channels[] = 'Email';
        if ($row['notify_discord']) $channels[] = 'Discord';
        $channel_str = implode(' + ', $channels) ?: 'No channels';
        
        $time_diff = time() - strtotime($row['created_at']);
        if ($time_diff < 3600) {
            $time_str = floor($time_diff / 60) . 'm ago';
        } elseif ($time_diff < 86400) {
            $time_str = floor($time_diff / 3600) . 'h ago';
        } else {
            $time_str = floor($time_diff / 86400) . 'd ago';
        }
        
        // Shorten wallet address for display
        $short_address = substr($row['wallet_address'], 0, 6) . '...' . substr($row['wallet_address'], -4);
        
        $tracked_wallets[] = [
            'id' => $row['id'],
            'address' => $row['wallet_address'],
            'short_address' => $short_address,
            'label' => $row['wallet_label'] ?: 'Tracked Wallet',
            'min_amount' => $row['min_trade_amount'],
            'channels' => $channel_str,
            'time' => $time_str
        ];
    }
    
    $stmt->close();
    $conn->close();
} catch (Exception $e) {
    error_log("Failed to load tracked wallets: " . $e->getMessage());
    $tracked_wallets = [];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard - OpinWatch</title>
    <link rel="icon" type="image/x-icon" href="favicon.ico">
<link rel="shortcut icon" href="favicon.ico">
    <script src="https://cdn.tailwindcss.com"></script>
    <style>
        @import url('https://fonts.googleapis.com/css2?family=Space+Grotesk:wght@400;500;600;700&display=swap');
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Space Grotesk', sans-serif; background: #fafafa; }
        .grid-bg {
            background-image: linear-gradient(rgba(0, 0, 0, 0.03) 1px, transparent 1px),
                              linear-gradient(90deg, rgba(0, 0, 0, 0.03) 1px, transparent 1px);
            background-size: 40px 40px;
        }
        .channel-card { background: white; border: 4px solid #e5e7eb; border-radius: 16px; padding: 24px; transition: all 0.3s cubic-bezier(0.16, 1, 0.3, 1); }
        .channel-card.connected { border-color: #10b981; border-width: 4px; }
        .channel-card:hover { transform: translateY(-4px); box-shadow: 0 12px 24px -8px rgba(0, 0, 0, 0.15); }
        .channel-icon { width: 64px; height: 64px; border-radius: 12px; display: flex; align-items: center; justify-content: center; margin-bottom: 16px; }
        .status-badge { display: inline-flex; align-items: center; gap: 6px; font-size: 14px; font-weight: 700; text-transform: uppercase; }
        .status-dot { width: 8px; height: 8px; border-radius: 50%; }
        .brutal-btn { background: black; color: white; border: 4px solid black; padding: 12px 24px; font-weight: 700; text-transform: uppercase; transition: all 0.2s; cursor: pointer; font-family: 'Space Grotesk', sans-serif; font-size: 14px; display: block; text-align: center; text-decoration: none; }
        .brutal-btn:hover { background: white; color: black; }
        .brutal-btn-outline { background: white; color: black; border: 4px solid black; padding: 12px 24px; font-weight: 700; text-transform: uppercase; transition: all 0.2s; cursor: pointer; font-family: 'Space Grotesk', sans-serif; font-size: 14px; }
        .brutal-btn-outline:hover { background: black; color: white; }
        .brutal-btn-danger { background: #dc2626; color: white; border: 4px solid #dc2626; padding: 12px 24px; font-weight: 700; text-transform: uppercase; transition: all 0.2s; cursor: pointer; font-family: 'Space Grotesk', sans-serif; font-size: 14px; }
        .brutal-btn-danger:hover { background: white; color: #dc2626; }
        .brutal-btn-create { background: black; color: white; border: 4px solid black; padding: 14px 32px; font-weight: 700; text-transform: uppercase; transition: all 0.3s; cursor: pointer; font-family: 'Space Grotesk', sans-serif; font-size: 14px; box-shadow: 6px 6px 0 rgba(0, 0, 0, 0.2); }
        .brutal-btn-create:hover { transform: translate(-2px, -2px); box-shadow: 8px 8px 0 rgba(0, 0, 0, 0.2); }
        .activity-item { display: flex; align-items: center; gap: 16px; padding: 16px; border-bottom: 2px solid #f3f4f6; transition: all 0.2s; }
        .activity-item:last-child { border-bottom: none; }
        .activity-item:hover { background: #fafafa; }
        .activity-icon { width: 48px; height: 48px; border-radius: 12px; display: flex; align-items: center; justify-content: center; border: 2px solid #e5e7eb; flex-shrink: 0; }
        .header-profile { display: flex; align-items: center; gap: 12px; padding: 8px 16px; border: 4px solid black; background: white; cursor: pointer; transition: all 0.2s; }
        .header-profile:hover { background: black; color: white; }
        .header-profile:hover svg { stroke: white; }
        .profile-avatar { width: 40px; height: 40px; border-radius: 50%; border: 2px solid black; object-fit: cover; }
        .dropdown { position: relative; }
        .dropdown-menu { display: none; position: absolute; top: calc(100% + 8px); right: 0; background: white; border: 4px solid black; min-width: 200px; z-index: 1000; }
        .dropdown-menu.active { display: block; }
        .dropdown-item { padding: 12px 16px; border-bottom: 2px solid black; font-weight: 700; text-transform: uppercase; font-size: 14px; cursor: pointer; transition: all 0.2s; }
        .dropdown-item:last-child { border-bottom: none; }
        .dropdown-item:hover { background: black; color: white; }
        .modal { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; z-index: 9999; align-items: center; justify-content: center; }
        .modal.active { display: flex; }
        .modal-overlay { position: absolute; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0, 0, 0, 0.7); }
        .modal-content { position: relative; background: white; border: 6px solid black; max-width: 600px; width: 90%; max-height: 90vh; overflow-y: auto; z-index: 10000; }
        .modal-header { display: flex; align-items: center; justify-content: space-between; padding: 24px; border-bottom: 6px solid black; background: white; }
        .modal-title { font-size: 24px; font-weight: 700; text-transform: uppercase; margin: 0; }
        .modal-close { background: none; border: none; cursor: pointer; padding: 4px; transition: all 0.2s; }
        .modal-close:hover { transform: scale(1.1); }
        .modal-body { padding: 24px; }
        .alert-option { display: flex; align-items: center; justify-content: space-between; padding: 24px; border: 4px solid black; margin-bottom: 16px; cursor: pointer; transition: all 0.3s cubic-bezier(0.16, 1, 0.3, 1); background: white; }
        .alert-option:last-child { margin-bottom: 0; }
        .alert-option:hover { background: black; color: white; transform: translateX(4px); }
        .alert-option:hover svg { stroke: white; }
        .alert-option-content { flex: 1; }
        .alert-option-title { font-size: 20px; font-weight: 700; text-transform: uppercase; margin-bottom: 8px; }
        .alert-option-description { font-size: 14px; color: #666; margin: 0; }
        .alert-option:hover .alert-option-description { color: #ccc; }
        .notification { position: fixed; top: 20px; right: 20px; padding: 16px 24px; border: 4px solid black; background: white; z-index: 10001; font-weight: 700; text-transform: uppercase; font-size: 14px; max-width: 400px; }
        .notification.success { border-color: #10b981; background: #d1fae5; }
        .notification.error { border-color: #dc2626; background: #fee2e2; }
        .email-option { display: flex; align-items: center; justify-content: space-between; padding: 20px; border: 4px solid #e5e7eb; margin-bottom: 16px; cursor: pointer; transition: all 0.3s; background: white; }
        .email-option.active { border-color: #3b82f6; background: #eff6ff; }
        .email-option:hover:not(.active) { border-color: #cbd5e1; transform: translateX(4px); }
        .custom-email-input { width: 100%; padding: 12px; border: 4px solid black; font-family: 'Space Grotesk', sans-serif; font-size: 16px; font-weight: 600; margin-top: 12px; }
        .custom-email-input:focus { outline: none; border-color: #3b82f6; }
        .toast-container { position: fixed; top: 20px; right: 20px; z-index: 99999; display: flex; flex-direction: column; gap: 10px; pointer-events: none; }
        .toast { background: white; border: 4px solid black; padding: 16px 24px; min-width: 300px; max-width: 500px; box-shadow: 8px 8px 0 rgba(0, 0, 0, 1); display: flex; align-items: center; gap: 12px; pointer-events: all; animation: slideInRight 0.3s cubic-bezier(0.16, 1, 0.3, 1); font-family: 'Space Grotesk', sans-serif; }
        .toast.toast-success { border-color: #10b981; }
        .toast.toast-error { border-color: #ef4444; }
        .toast.toast-hiding { animation: slideOutRight 0.3s cubic-bezier(0.16, 1, 0.3, 1) forwards; }
        .toast-icon { width: 24px; height: 24px; flex-shrink: 0; }
        .toast-icon.success { color: #10b981; }
        .toast-icon.error { color: #ef4444; }
        .toast-message { flex: 1; font-size: 14px; font-weight: 600; line-height: 1.4; }
        .toast-close { background: none; border: none; cursor: pointer; padding: 0; width: 20px; height: 20px; display: flex; align-items: center; justify-content: center; opacity: 0.5; transition: opacity 0.2s; }
        .toast-close:hover { opacity: 1; }
        @keyframes slideInRight { from { transform: translateX(400px); opacity: 0; } to { transform: translateX(0); opacity: 1; } }
        @keyframes slideOutRight { from { transform: translateX(0); opacity: 1; } to { transform: translateX(400px); opacity: 0; } }
        .delete-alert-btn { background: none; border: none; cursor: pointer; padding: 8px; border-radius: 4px; transition: all 0.2s; color: #6b7280; display: flex; align-items: center; justify-content: center; }
        .delete-alert-btn:hover { background: #fee2e2; color: #dc2626; }
        .delete-alert-btn:active { transform: scale(0.95); }
        #walletAddressInput { font-family: 'Courier New', monospace; }
        #walletAddressInput::placeholder { font-family: 'Space Grotesk', sans-serif; }
        #walletAddressInput:focus { outline: none; border-color: #8b5cf6; }
        #walletLabelInput:focus, #walletMinTradeAmount:focus { outline: none; border-color: #3b82f6; }
        @media (max-width: 768px) {
            .channel-card { padding: 20px; }
            .channel-icon { width: 56px; height: 56px; }
            .modal-content { width: 95%; }
            .modal-header { padding: 20px; }
            .modal-title { font-size: 20px; }
            .modal-body { padding: 20px; }
            .alert-option { padding: 20px; }
            .alert-option-title { font-size: 18px; }
            .alert-option-description { font-size: 13px; }
            .notification { max-width: 90%; }
        }
    </style>
</head>
<body class="grid-bg">
    <?php if ($success_message): ?>
    <div class="notification success" id="successNotification">
        ✓ <?php echo htmlspecialchars($success_message); ?>
    </div>
    <?php endif; ?>
    
    <?php if ($error_message): ?>
    <div class="notification error" id="errorNotification">
        ✗ <?php echo htmlspecialchars($error_message); ?>
    </div>
    <?php endif; ?>

    <header class="bg-white border-b-4 border-black sticky top-0 z-50">
        <div class="container mx-auto px-4 py-4">
            <div class="flex items-center justify-between">
                <a href="/" class="flex items-center gap-2">
                    <div class="w-12 h-12 bg-black flex items-center justify-center">
                        <span class="text-white font-bold text-xl">OW</span>
                    </div>
                    <span class="text-2xl font-bold uppercase hidden sm:inline">OPINWATCH</span>
                </a>
                
                <div class="flex items-center gap-4">
                    <button onclick="createAlert()" class="brutal-btn-create hidden sm:block">+ NEW ALERT</button>
                    <div class="dropdown">
                        <div class="header-profile" id="userMenuBtn">
                            <?php if (!empty($user_picture)): ?>
                                <img src="<?php echo htmlspecialchars($user_picture); ?>" alt="<?php echo htmlspecialchars($user_name); ?>" class="profile-avatar">
                            <?php else: ?>
                                <div class="profile-avatar bg-black text-white flex items-center justify-center font-bold">
                                    <?php echo strtoupper(substr($user_name, 0, 1)); ?>
                                </div>
                            <?php endif; ?>
                            <span class="font-bold hidden sm:inline"><?php echo htmlspecialchars($user_name); ?></span>
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3">
                                <path d="M6 9l6 6 6-6"/>
                            </svg>
                        </div>
                        <div class="dropdown-menu" id="userDropdown">
                            <div class="dropdown-item" onclick="window.location.href='/dashboard'">Dashboard</div>
                            <div class="dropdown-item" onclick="window.location.href='/logout'">Logout</div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </header>

    <div class="container mx-auto px-4 py-8">
        <div class="mb-8 sm:flex sm:items-center sm:justify-between">
            <div>
                <h1 class="text-4xl sm:text-5xl font-bold uppercase mb-2">OPINWATCH</h1>
                <p class="text-gray-600 font-medium">Manage your notification channels</p>
            </div>
            <button onclick="createAlert()" class="brutal-btn-create mt-4 sm:mt-0 w-full sm:w-auto sm:hidden">+ NEW ALERT</button>
        </div>

        <div class="grid md:grid-cols-3 gap-6 mb-8">
            <!-- Telegram Card -->
            <div class="channel-card <?php echo $connections['telegram']['connected'] ? 'connected' : ''; ?>">
                <div class="channel-icon bg-blue-500">
                    <svg width="32" height="32" viewBox="0 0 24 24" fill="white">
                        <path d="M12 0C5.373 0 0 5.373 0 12s5.373 12 12 12 12-5.373 12-12S18.627 0 12 0zm5.894 8.221l-1.97 9.28c-.145.658-.537.818-1.084.508l-3-2.21-1.446 1.394c-.14.18-.357.295-.6.295-.002 0-.003 0-.005 0l.213-3.054 5.56-5.022c.24-.213-.054-.334-.373-.121l-6.869 4.326-2.96-.924c-.64-.203-.658-.64.135-.954l11.566-4.458c.538-.196 1.006.128.832.941z"/>
                    </svg>
                </div>
                <h3 class="text-2xl font-bold uppercase mb-2">Telegram</h3>
                <?php if ($connections['telegram']['connected']): ?>
                    <div class="mb-4">
                        <div class="status-badge text-green-600 mb-3">
                            <span class="status-dot bg-green-600"></span>Connected
                        </div>
                        <?php if (!empty($connections['telegram']['username'])): ?>
                            <p class="text-gray-600 mb-2 text-sm font-semibold">@<?php echo htmlspecialchars($connections['telegram']['username']); ?></p>
                        <?php endif; ?>
                    </div>
                    <button onclick="unlinkAccount('telegram')" class="brutal-btn-danger w-full">Unlink</button>
                <?php else: ?>
                    <div class="mb-4">
                        <div id="telegram-status" class="status-badge text-gray-500 mb-3">
                            <span class="status-dot bg-gray-400"></span><span id="status-text">Not connected</span>
                        </div>
                        <div class="bg-blue-50 border-2 border-blue-400 p-3 mb-3 rounded">
                            <p class="text-xs font-semibold text-blue-800 mb-1">📱 Easy connection:</p>
                            <p class="text-xs text-blue-700">Click → Telegram opens → confirm → done!</p>
                        </div>
                    </div>
                    <?php if ($telegram_deep_link): ?>
                        <a href="<?php echo htmlspecialchars($telegram_deep_link); ?>" 
                           target="_blank"
                           id="telegram-connect-btn"
                           onclick="startTelegramAuthCheck()"
                           class="brutal-btn w-full flex items-center justify-center gap-2">
                            Connect with Telegram
                        </a>
                    <?php else: ?>
                        <button disabled class="brutal-btn w-full opacity-50 cursor-not-allowed">Error generating token</button>
                    <?php endif; ?>
                <?php endif; ?>
            </div>

            <!-- Discord Card -->
            <div class="channel-card <?php echo $discord_connected ? 'connected' : ''; ?>">
                <div class="channel-icon bg-indigo-500">
                    <svg width="32" height="32" viewBox="0 0 24 24" fill="white">
                        <path d="M20.317 4.37a19.791 19.791 0 0 0-4.885-1.515.074.074 0 0 0-.079.037c-.21.375-.444.864-.608 1.25a18.27 18.27 0 0 0-5.487 0 12.64 12.64 0 0 0-.617-1.25.077.077 0 0 0-.079-.037A19.736 19.736 0 0 0 3.677 4.37a.07.07 0 0 0-.032.027C.533 9.046-.32 13.58.099 18.057a.082.082 0 0 0 .031.057 19.9 19.9 0 0 0 5.993 3.03.078.078 0 0 0 .084-.028c.462-.63.874-1.295 1.226-1.994a.076.076 0 0 0-.041-.106 13.107 13.107 0 0 1-1.872-.892.077.077 0 0 1-.008-.128 10.2 10.2 0 0 0 .372-.292.074.074 0 0 1 .077-.01c3.928 1.793 8.18 1.793 12.062 0a.074.074 0 0 1 .078.01c.12.098.246.198.373.292a.077.077 0 0 1-.006.127 12.299 12.299 0 0 1-1.873.892.077.077 0 0 0-.041.107c.36.698.772 1.362 1.225 1.993a.076.076 0 0 0 .084.028 19.839 19.839 0 0 0 6.002-3.03.077.077 0 0 0 .032-.054c.5-5.177-.838-9.674-3.549-13.66a.061.061 0 0 0-.031-.03zM8.02 15.33c-1.183 0-2.157-1.085-2.157-2.419 0-1.333.956-2.419 2.157-2.419 1.21 0 2.176 1.096 2.157 2.42 0 1.333-.956 2.418-2.157 2.418zm7.975 0c-1.183 0-2.157-1.085-2.157-2.419 0-1.333.955-2.419 2.157-2.419 1.21 0 2.176 1.096 2.157 2.42 0 1.333-.946 2.418-2.157 2.418z"/>
                    </svg>
                </div>
                <h3 class="text-2xl font-bold uppercase mb-2">Discord</h3>
                <?php if ($discord_connected): ?>
                    <div class="mb-4">
                        <div class="status-badge text-green-600 mb-3">
                            <span class="status-dot bg-green-600"></span>Connected
                        </div>
                        <p class="text-gray-600 mb-2 text-sm font-semibold"><?php echo htmlspecialchars($discord_username); ?></p>
                    </div>
                    <button onclick="unlinkAccount('discord')" class="brutal-btn-danger w-full">Unlink</button>
                <?php else: ?>
                    <div class="mb-4">
                        <div class="status-badge text-gray-500 mb-3">
                            <span class="status-dot bg-gray-400"></span>Not Connected
                        </div>
                    </div>
                    <a href="<?php echo htmlspecialchars(getDiscordAuthUrl()); ?>" class="brutal-btn w-full flex items-center justify-center gap-2">
                        Connect with Discord
                    </a>
                <?php endif; ?>
            </div>

            <!-- Email Card -->
            <div class="channel-card <?php echo $has_real_email_or_google ? 'connected' : ''; ?>">
                <div class="channel-icon bg-red-500">
                    <svg width="32" height="32" viewBox="0 0 24 24" fill="white">
                        <path d="M20 4H4c-1.1 0-1.99.9-1.99 2L2 18c0 1.1.9 2 2 2h16c1.1 0 2-.9 2-2V6c0-1.1-.9-2-2-2zm0 4l-8 5-8-5V6l8 5 8-5v2z"/>
                    </svg>
                </div>
                <h3 class="text-2xl font-bold uppercase mb-2">Email</h3>
                <?php if ($has_real_email_or_google): ?>
                    <div class="mb-4">
                        <div class="status-badge text-green-600 mb-3">
                            <span class="status-dot bg-green-600"></span>Connected
                        </div>
                        
                        <?php 
                        $main_email = $connections['main_email'];
                        $google_email = $connections['google']['email'];
                        ?>
                        
                        <?php if ($main_email && $email_connected): ?>
                            <div id="mainEmailBlock" class="mb-3 p-3 border-2 border-gray-200 rounded <?php echo $notification_pref === 'main' ? 'bg-blue-50 border-blue-500' : ''; ?>">
                                <div class="flex items-center justify-between mb-2">
                                    <p class="text-xs text-gray-500 uppercase font-semibold">Main Email</p>
                                    <?php if ($notification_pref === 'main'): ?>
                                        <span id="mainEmailBadge" class="text-xs bg-blue-500 text-white px-2 py-1 rounded font-bold">FOR ALERTS</span>
                                    <?php endif; ?>
                                </div>
                                <p id="mainEmail" class="text-gray-600 text-sm break-all mb-2"><?php echo htmlspecialchars($main_email); ?></p>
                                <?php if ($notification_pref !== 'main' && ($google_email || $custom_email)): ?>
                                    <button onclick="changeEmailPreference('main')" id="mainEmailBtn" class="text-xs text-blue-600 hover:text-blue-800 font-semibold">Use for alerts</button>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                        
                        <?php if ($google_email): ?>
                            <div id="googleEmailBlock" class="mb-3 p-3 border-2 border-gray-200 rounded <?php echo $notification_pref === 'google' ? 'bg-blue-50 border-blue-500' : ''; ?>">
                                <div class="flex items-center justify-between mb-2">
                                    <p class="text-xs text-blue-600 uppercase font-semibold">Google Email</p>
                                    <?php if ($notification_pref === 'google'): ?>
                                        <span id="googleEmailBadge" class="text-xs bg-blue-500 text-white px-2 py-1 rounded font-bold">FOR ALERTS</span>
                                    <?php endif; ?>
                                </div>
                                <p id="googleEmail" class="text-gray-600 text-sm break-all mb-2"><?php echo htmlspecialchars($google_email); ?></p>
                                <?php if ($notification_pref !== 'google' && ($main_email || $custom_email)): ?>
                                    <button onclick="changeEmailPreference('google')" id="googleEmailBtn" class="text-xs text-blue-600 hover:text-blue-800 font-semibold">Use for alerts</button>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                        
                        <div id="customEmailBlock" class="mb-3 p-3 border-2 border-gray-200 rounded <?php echo $notification_pref === 'custom' ? 'bg-blue-50 border-blue-500' : ''; ?>">
                            <div class="flex items-center justify-between mb-2">
                                <p class="text-xs text-purple-600 uppercase font-semibold">Custom Email</p>
                                <?php if ($notification_pref === 'custom'): ?>
                                    <span id="customEmailBadge" class="text-xs bg-blue-500 text-white px-2 py-1 rounded font-bold">FOR ALERTS</span>
                                <?php endif; ?>
                            </div>
                            <p id="customEmailDisplay" class="text-sm break-all mb-2 <?php echo $custom_email ? 'text-gray-600' : 'text-gray-400'; ?>">
                                <?php echo $custom_email ? htmlspecialchars($custom_email) : 'Not set'; ?>
                            </p>
                        </div>
                    </div>
                    
                    <button onclick="openCustomEmailModal()" class="brutal-btn w-full">Manage Alert Email</button>
                <?php else: ?>
                    <div class="mb-4">
                        <div class="status-badge text-gray-500 mb-3">
                            <span class="status-dot bg-gray-400"></span>Not connected
                        </div>
                    </div>
                    <a href="<?php echo htmlspecialchars($google_link_url); ?>" class="brutal-btn w-full">Connect with Google</a>
                <?php endif; ?>
            </div>
        </div>
        <div class="grid md:grid-cols-2 gap-6">
            <div class="bg-white border-4 border-black rounded-lg overflow-hidden" style="display: flex; flex-direction: column; height: 450px;">
    <div class="p-6 border-b-4 border-black bg-gray-50" style="flex-shrink: 0;">
        <h2 class="text-2xl font-bold uppercase">ACTIVE ALERTS</h2>
    </div>
    <div style="flex: 1; overflow-y: auto; min-height: 0;">
                    <?php if (empty($active_alerts)): ?>
    <div class="p-6 text-center text-gray-500" style="display: flex; flex-direction: column; align-items: center; justify-content: center; height: 100%;">
        <svg class="w-12 h-12 mx-auto mb-3 opacity-50" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9"></path>
                            </svg>
                            <p class="text-sm font-semibold mb-1">No Active Alerts</p>
                            <p class="text-xs">Create alerts to track markets!</p>
                        </div>
                    <?php else: ?>
                        <?php foreach ($active_alerts as $activity): ?>
                            <div class="activity-item">
                                <div class="activity-icon <?php echo $activity['icon_bg']; ?>">
                                    <?php echo $activity['icon_html']; ?>
                                </div>
                                <div class="flex-1 min-w-0">
                                    <h4 class="font-bold text-base mb-1 truncate"><?php echo htmlspecialchars($activity['title']); ?></h4>
                                    <p class="text-gray-600 text-xs truncate"><?php echo htmlspecialchars($activity['description']); ?></p>
                                </div>
                                <div class="text-gray-500 text-xs font-semibold whitespace-nowrap ml-2"><?php echo $activity['time']; ?></div>
                                <button onclick="deleteAlert(<?php echo $activity['id']; ?>)" class="delete-alert-btn ml-2" title="Delete alert">
                                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                                        <path d="M3 6h18M19 6v14a2 2 0 01-2 2H7a2 2 0 01-2-2V6m3 0V4a2 2 0 012-2h4a2 2 0 012 2v2M10 11v6M14 11v6"/>
                                    </svg>
                                </button>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
                <div class="p-4 border-t-4 border-black bg-gray-50 text-center" style="flex-shrink: 0;">
                    <button onclick="viewAllAlerts()" class="brutal-btn-outline text-sm py-2">View All Alerts</button>
                </div>
            </div>

            <div class="bg-white border-4 border-black rounded-lg overflow-hidden" style="display: flex; flex-direction: column; height: 450px;">
    <div class="p-6 border-b-4 border-black bg-gray-50" style="flex-shrink: 0;">
        <h2 class="text-2xl font-bold uppercase">TRACKED WALLETS</h2>
    </div>
    <div style="flex: 1; overflow-y: auto; min-height: 0;">
                    <?php if (empty($tracked_wallets)): ?>
    <div class="p-6 text-center text-gray-500" style="display: flex; flex-direction: column; align-items: center; justify-content: center; height: 100%;">
        <svg class="w-12 h-12 mx-auto mb-3 opacity-50" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 9V7a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2m2 4h10a2 2 0 002-2v-6a2 2 0 00-2-2H9a2 2 0 00-2 2v6a2 2 0 002 2zm7-5a2 2 0 11-4 0 2 2 0 014 0z"></path>
                            </svg>
                            <p class="text-sm font-semibold mb-1">No Tracked Wallets</p>
                            <p class="text-xs">Start tracking wallets!</p>
                        </div>
                    <?php else: ?>
                        <?php foreach ($tracked_wallets as $wallet): ?>
                            <div class="activity-item">
                                <div class="activity-icon bg-purple-100">
                                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                                        <path d="M17 9V7a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2m2 4h10a2 2 0 002-2v-6a2 2 0 00-2-2H9a2 2 0 00-2 2v6a2 2 0 002 2zm7-5a2 2 0 11-4 0 2 2 0 014 0z"/>
                                    </svg>
                                </div>
                                <div class="flex-1 min-w-0">
                                    <h4 class="font-bold text-base mb-1 truncate"><?php echo htmlspecialchars($wallet['label']); ?></h4>
                                    <p class="text-gray-600 text-xs truncate" title="<?php echo htmlspecialchars($wallet['address']); ?>">
    <?php echo htmlspecialchars($wallet['short_address']); ?> &bull; <?php echo htmlspecialchars($wallet['channels']); ?>
</p>
                                </div>
                                <div class="text-gray-500 text-xs font-semibold whitespace-nowrap ml-2"><?php echo $wallet['time']; ?></div>
                                <button onclick="editWallet(<?php echo $wallet['id']; ?>)" class="delete-alert-btn ml-2" title="Edit wallet" style="color: #3b82f6;">
                                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                                        <path d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/>
                                    </svg>
                                </button>
                                <button onclick="deleteWallet(<?php echo $wallet['id']; ?>)" class="delete-alert-btn" title="Delete wallet">
                                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                                        <path d="M3 6h18M19 6v14a2 2 0 01-2 2H7a2 2 0 01-2-2V6m3 0V4a2 2 0 012-2h4a2 2 0 012 2v2M10 11v6M14 11v6"/>
                                    </svg>
                                </button>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
                <div class="p-4 border-t-4 border-black bg-gray-50 text-center" style="flex-shrink: 0;">
                    <button onclick="viewAllWallets()" class="brutal-btn-outline text-sm py-2">View All Wallets</button>
                </div>
            </div>
        </div>

    <!-- Alert Type Modal -->
    <div id="alertTypeModal" class="modal">
        <div class="modal-overlay" onclick="closeAlertModal()"></div>
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="modal-title" id="modalTitle">CHOOSE ALERT TYPE</h2>
                <button onclick="closeAlertModal()" class="modal-close">
                    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3">
                        <path d="M18 6L6 18M6 6l12 12"/>
                    </svg>
                </button>
            </div>
            <div class="modal-body" id="modalBody">
                <div id="step1-choose-type">
                    <div class="alert-option" onclick="selectAlertType('market')">
                        <div class="alert-option-content">
                            <h3 class="alert-option-title">TRACK MARKET</h3>
                            <p class="alert-option-description">Get alerts when whales trade or prices move on specific markets</p>
                        </div>
                        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3">
                            <path d="M9 18l6-6-6-6"/>
                        </svg>
                    </div>
                    <div class="alert-option" onclick="selectAlertType('wallet')">
                        <div class="alert-option-content">
                            <h3 class="alert-option-title">TRACK WALLET</h3>
                            <p class="alert-option-description">Follow specific wallet addresses and get notified of their trades</p>
                        </div>
                        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3">
                            <path d="M9 18l6-6-6-6"/>
                        </svg>
                    </div>
                </div>

                <div id="step2-search-market" style="display: none;">
                    <div style="margin-bottom: 24px;">
                        <label style="display: block; font-weight: 700; text-transform: uppercase; margin-bottom: 12px; font-size: 14px;">
                            Search Market
                        </label>
                        <input 
                            type="text" 
                            id="marketSearchInput" 
                            placeholder="Start typing to search..."
                            style="width: 100%; padding: 12px; border: 4px solid black; font-family: 'Space Grotesk', sans-serif; font-size: 16px;"
                            autocomplete="off"
                        />
                        <div id="marketSearchResults" style="display: none; border: 4px solid black; border-top: none; max-height: 300px; overflow-y: auto; background: white;">
                        </div>
                    </div>
                    <button onclick="backToStep1()" class="brutal-btn-outline w-full">
                        ← Back
                    </button>
                </div>

                <div id="step3-configure-alert" style="display: none;">
                    <div style="margin-bottom: 24px; padding: 16px; border: 4px solid #10b981; background: #d1fae5;">
                        <p style="font-weight: 700; text-transform: uppercase; font-size: 14px; margin-bottom: 4px;">Selected Market:</p>
                        <p id="selectedMarketName" style="font-size: 16px;"></p>
                        <p id="selectedMarketCategory" style="font-size: 12px; color: #666; text-transform: uppercase; margin-top: 4px;"></p>
                    </div>

                    <div style="margin-bottom: 24px;">
                        <label style="display: block; font-weight: 700; text-transform: uppercase; margin-bottom: 12px; font-size: 14px;">
                            Alert Type
                        </label>
                        <select id="alertSubType" onchange="handleAlertTypeChange()" style="width: 100%; padding: 12px; border: 4px solid black; font-family: 'Space Grotesk', sans-serif; font-size: 16px; font-weight: 700;">
                            <option value="price">Price Alert</option>
                            <option value="whale">Whale Alert</option>
                            <option value="new_events">New Events on this Market</option>
                        </select>
                    </div>

                    <div id="priceAlertConfig" style="display: none;">
                        <div style="margin-bottom: 24px;">
                            <label style="display: block; font-weight: 700; text-transform: uppercase; margin-bottom: 12px; font-size: 14px;">
                                Select Outcome
                            </label>
                            <div style="display: flex; gap: 12px;">
                                <button type="button" id="outcomeYes" onclick="selectOutcome('yes')" 
                                    style="flex: 1; padding: 12px 24px; border: 4px solid black; background: #3b82f6; color: white; font-weight: 700; text-transform: uppercase; cursor: pointer; font-family: 'Space Grotesk', sans-serif; font-size: 16px;">
                                    Yes
                                </button>
                                <button type="button" id="outcomeNo" onclick="selectOutcome('no')" 
                                    style="flex: 1; padding: 12px 24px; border: 4px solid black; background: white; color: black; font-weight: 700; text-transform: uppercase; cursor: pointer; font-family: 'Space Grotesk', sans-serif; font-size: 16px;">
                                    No
                                </button>
                            </div>
                        </div>

                        <div style="margin-bottom: 24px; text-align: center; padding: 20px; background: #f3f4f6; border: 4px solid black;">
                            <p style="font-weight: 700; text-transform: uppercase; font-size: 14px; margin-bottom: 8px; color: #666;">Current Price</p>
                            <p id="currentPrice" style="font-size: 32px; font-weight: 700; margin: 0;">$0.000</p>
                            <p style="font-size: 12px; color: #666; margin-top: 4px;">Updated just now</p>
                        </div>

                        <div style="margin-bottom: 24px;">
                            <label style="display: block; font-weight: 700; text-transform: uppercase; margin-bottom: 12px; font-size: 14px;">
                                Price
                            </label>
                            <input 
                                type="number" 
                                id="targetPrice" 
                                step="0.001" 
                                min="0.001" 
                                max="0.999"
                                placeholder="Enter price"
                                style="width: 100%; padding: 12px; border: 4px solid black; font-family: 'Space Grotesk', sans-serif; font-size: 16px; font-weight: 600;"
                            />
                            <p id="priceHint" style="font-size: 12px; color: #666; margin-top: 8px;">
                                Price should be between <span id="minPrice">0.001</span> and <span id="maxPrice">0.999</span>
                            </p>
                        </div>

                        <div style="margin-bottom: 24px;">
                            <label style="display: block; font-weight: 700; text-transform: uppercase; margin-bottom: 12px; font-size: 14px;">
                                Direction
                            </label>
                            <div style="display: flex; gap: 12px;">
                                <button type="button" id="directionAbove" onclick="selectDirection('above')" 
                                    style="flex: 1; padding: 12px 24px; border: 4px solid black; background: #3b82f6; color: white; font-weight: 700; text-transform: uppercase; cursor: pointer; font-family: 'Space Grotesk', sans-serif; font-size: 16px;">
                                    Above
                                </button>
                                <button type="button" id="directionBelow" onclick="selectDirection('below')" 
                                    style="flex: 1; padding: 12px 24px; border: 4px solid black; background: white; color: black; font-weight: 700; text-transform: uppercase; cursor: pointer; font-family: 'Space Grotesk', sans-serif; font-size: 16px;">
                                    Below
                                </button>
                            </div>
                        </div>
                    </div>

                    <div id="whaleAlertConfig" style="display: none;">
                        <div style="padding: 16px; background: #fef3c7; border: 4px solid #f59e0b; margin-bottom: 24px;">
                            <p style="font-weight: 700; text-transform: uppercase; font-size: 14px; margin-bottom: 8px;">Whale Alert</p>
                            <p style="font-size: 14px; color: #666; margin: 0;">
                                Get notified when large trades occur on this market.
                            </p>
                        </div>
                        
                        <div style="margin-bottom: 24px;">
                            <label style="display: block; font-weight: 700; text-transform: uppercase; margin-bottom: 12px; font-size: 14px;">
                                Minimum Trade Amount ($)
                            </label>
                            <input 
                                type="number" 
                                id="whaleAmount" 
                                step="1000" 
                                min="1000" 
                                placeholder="Enter amount (minimum $1,000)"
                                style="width: 100%; padding: 12px; border: 4px solid black; font-family: 'Space Grotesk', sans-serif; font-size: 16px; font-weight: 600;"
                            />
                            <p style="font-size: 12px; color: #666; margin-top: 8px;">
                                You will be notified when a trade of this amount or more occurs
                            </p>
                        </div>
                    </div>

                    <div id="newMarketsConfig" style="display: none;">
                        <div style="padding: 16px; background: #ddd6fe; border: 4px solid #8b5cf6; margin-bottom: 24px;">
                            <p style="font-weight: 700; text-transform: uppercase; font-size: 14px; margin-bottom: 8px;">New Events</p>
                            <p style="font-size: 14px; color: #666; margin: 0;">
                                You will be notified when new events are created for these markets.
                            </p>
                        </div>
                    </div>

                    <div style="margin-bottom: 24px;">
                        <label style="display: block; font-weight: 700; text-transform: uppercase; margin-bottom: 12px; font-size: 14px; letter-spacing: 0.5px;">
                            Notifications
                        </label>
                        <div style="display: flex; gap: 12px; flex-wrap: wrap;">
                            <?php if ($telegram_connected): ?>
                            <label style="display: flex; align-items: center; gap: 8px; cursor: pointer; padding: 8px 16px; border: 4px solid black; background: white; font-weight: 700; font-size: 14px; transition: all 0.2s;">
                                <input type="checkbox" id="notifyTelegram" checked style="width: 20px; height: 20px;">
                                Telegram
                            </label>
                            <?php endif; ?>
                            <?php if ($has_real_email_or_google): ?>
                            <label style="display: flex; align-items: center; gap: 8px; cursor: pointer; padding: 8px 16px; border: 4px solid black; background: white; font-weight: 700; font-size: 14px; transition: all 0.2s;">
                                <input type="checkbox" id="notifyEmail" style="width: 20px; height: 20px;">
                                Email
                            </label>
                            <?php endif; ?>
                            <label style="display: flex; align-items: center; gap: 8px; cursor: not-allowed; padding: 8px 16px; border: 4px solid #ccc; background: #f5f5f5; font-weight: 700; font-size: 14px; opacity: 0.5;">
                                <input type="checkbox" disabled style="width: 20px; height: 20px;">
                                Discord (Soon)
                            </label>
                        </div>
                    </div>

                    <div style="display: flex; gap: 12px;">
                        <button onclick="backToStep2()" class="brutal-btn-outline" style="flex: 1;">
                            ← Back
                        </button>
                        <button onclick="createMarketAlert()" class="brutal-btn" style="flex: 2;">
                            Create Alert
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <!-- Custom Email Modal -->
    <div id="customEmailModal" class="modal">
        <div class="modal-overlay" onclick="closeCustomEmailModal()"></div>
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="modal-title">Manage Alert Email</h2>
                <button onclick="closeCustomEmailModal()" class="modal-close">
                    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3">
                        <path d="M18 6L6 18M6 6l12 12"/>
                    </svg>
                </button>
            </div>
            <div class="modal-body">
                <p style="margin-bottom: 24px; color: #6b7280;">Choose which email address should receive your alert notifications:</p>
                
                <?php if ($main_email && $email_connected): ?>
                <div id="mainEmailOption" class="email-option" onclick="selectEmailOption('main')">
                    <div style="flex: 1;">
                        <div style="display: flex; align-items: center; gap: 8px; margin-bottom: 4px;">
                            <span style="font-weight: 700; font-size: 16px;">Main Email</span>
                        </div>
                        <p id="mainEmailOptionText" style="font-size: 14px; color: #6b7280; margin: 0;"><?php echo htmlspecialchars($main_email); ?></p>
                    </div>
                    <div id="mainEmailCheck" style="width: 24px; height: 24px; border: 3px solid black; border-radius: 50%; display: flex; align-items: center; justify-content: center;">
                        <div style="width: 12px; height: 12px; background: black; border-radius: 50%; display: none;"></div>
                    </div>
                </div>
                <?php endif; ?>
                
                <?php if ($google_email): ?>
                <div id="googleEmailOption" class="email-option" onclick="selectEmailOption('google')">
                    <div style="flex: 1;">
                        <div style="display: flex; align-items: center; gap: 8px; margin-bottom: 4px;">
                            <span style="font-weight: 700; font-size: 16px;">Google Email</span>
                        </div>
                        <p id="googleEmailOptionText" style="font-size: 14px; color: #6b7280; margin: 0;"><?php echo htmlspecialchars($google_email); ?></p>
                    </div>
                    <div id="googleEmailCheck" style="width: 24px; height: 24px; border: 3px solid black; border-radius: 50%; display: flex; align-items: center; justify-content: center;">
                        <div style="width: 12px; height: 12px; background: black; border-radius: 50%; display: none;"></div>
                    </div>
                </div>
                <?php endif; ?>
                
                <div id="customEmailOption" class="email-option" onclick="selectEmailOption('custom')">
                    <div style="flex: 1;">
                        <div style="display: flex; align-items: center; gap: 8px; margin-bottom: 4px;">
                            <span style="font-weight: 700; font-size: 16px;">Custom Email</span>
                            <span style="font-size: 11px; background: #8b5cf6; color: white; padding: 2px 6px; border-radius: 4px; font-weight: 700;">ANY EMAIL</span>
                        </div>
                        <p style="font-size: 13px; color: #6b7280; margin: 0;">Use any email address you want</p>
                    </div>
                    <div id="customEmailCheck" style="width: 24px; height: 24px; border: 3px solid black; border-radius: 50%; display: flex; align-items: center; justify-content: center;">
                        <div style="width: 12px; height: 12px; background: black; border-radius: 50%; display: none;"></div>
                    </div>
                </div>
                
                <div id="customEmailInputContainer" style="display: none; margin-bottom: 20px;">
                    <label style="display: block; font-weight: 700; text-transform: uppercase; margin-bottom: 8px; font-size: 14px;">
                        Enter Custom Email
                    </label>
                    <input 
                        type="email" 
                        id="customEmailInput" 
                        placeholder="your-email@example.com"
                        class="custom-email-input"
                        value="<?php echo $custom_email ? htmlspecialchars($custom_email) : ''; ?>"
                    />
                    <p style="font-size: 12px; color: #6b7280; margin-top: 8px;">This email will be used ONLY for alerts. Your login email stays the same.</p>
                </div>
                
                <button onclick="saveEmailPreference()" class="brutal-btn" style="width: 100%;">Save Changes</button>
            </div>
        </div>
    </div>

    <div id="allAlertsModal" class="modal">
        <div class="modal-overlay" onclick="closeAllAlertsModal()"></div>
        <div class="modal-content" style="max-width: 900px;">
            <div class="modal-header">
                <h2 class="modal-title">ALL ACTIVE ALERTS</h2>
                <button onclick="closeAllAlertsModal()" class="modal-close">
                    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3">
                        <path d="M18 6L6 18M6 6l12 12"/>
                    </svg>
                </button>
            </div>
            <div class="modal-body" style="max-height: 70vh; overflow-y: auto;">
                <?php if (empty($all_alerts)): ?>
                    <div class="p-8 text-center text-gray-500">
                        <svg class="w-16 h-16 mx-auto mb-4 opacity-50" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9"></path>
                        </svg>
                        <p class="text-lg font-semibold mb-2">No Active Alerts</p>
                        <p class="text-sm">Create your first alert to start tracking markets!</p>
                    </div>
                <?php else: ?>
                    <?php foreach ($all_alerts as $alert): ?>
                        <div class="activity-item">
                            <div class="activity-icon <?php echo $alert['icon_bg']; ?>">
                                <?php echo $alert['icon_html']; ?>
                            </div>
                            <div class="flex-1">
                                <h4 class="font-bold text-lg mb-1"><?php echo htmlspecialchars($alert['title']); ?></h4>
                                <p class="text-gray-600 text-sm"><?php echo htmlspecialchars($alert['description']); ?></p>
                            </div>
                            <div class="text-gray-500 text-sm font-semibold whitespace-nowrap"><?php echo $alert['time']; ?></div>
                            <button onclick="deleteAlert(<?php echo $alert['id']; ?>)" class="delete-alert-btn" title="Delete alert">
                                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                                    <path d="M3 6h18M19 6v14a2 2 0 01-2 2H7a2 2 0 01-2-2V6m3 0V4a2 2 0 012-2h4a2 2 0 012 2v2M10 11v6M14 11v6"/>
                                </svg>
                            </button>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div id="trackWalletModal" class="modal">
        <div class="modal-overlay" onclick="closeTrackWalletModal()"></div>
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="modal-title" id="walletModalTitle">TRACK WALLET</h2>
                <button onclick="closeTrackWalletModal()" class="modal-close">
                    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3">
                        <path d="M18 6L6 18M6 6l12 12"/>
                    </svg>
                </button>
            </div>
            <div class="modal-body" id="walletModalBody">
                <div id="wallet-step1">
                    <div style="padding: 16px; background: #ddd6fe; border: 4px solid #8b5cf6; margin-bottom: 24px;">
                        <p style="font-weight: 700; text-transform: uppercase; font-size: 14px; margin-bottom: 8px;">Wallet Tracking</p>
                        <p style="font-size: 14px; color: #666; margin: 0;">
                            Track all trades made by a specific wallet address. Get notified whenever this wallet makes a trade.
                        </p>
                    </div>

                    <div style="margin-bottom: 24px;">
                        <label style="display: block; font-weight: 700; text-transform: uppercase; margin-bottom: 12px; font-size: 14px;">
                            Wallet Address
                        </label>
                        <input 
                            type="text" 
                            id="walletAddressInput" 
                            placeholder="Enter wallet address (e.g., 0x742d35Cc6634C0532925a3b844Bc9e7595f0bEb)"
                            style="width: 100%; padding: 12px; border: 4px solid black; font-family: 'Space Grotesk', sans-serif; font-size: 14px; font-weight: 500;"
                        />
                        <p style="font-size: 12px; color: #666; margin-top: 8px;">
                            Enter the Ethereum wallet address you want to track
                        </p>
                    </div>

                    <div style="margin-bottom: 24px;">
                        <label style="display: block; font-weight: 700; text-transform: uppercase; margin-bottom: 12px; font-size: 14px;">
                            Wallet Label (Optional)
                        </label>
                        <input 
                            type="text" 
                            id="walletLabelInput" 
                            placeholder="e.g., Smart Trader, Whale #1, My Friend"
                            maxlength="50"
                            style="width: 100%; padding: 12px; border: 4px solid black; font-family: 'Space Grotesk', sans-serif; font-size: 14px; font-weight: 500;"
                        />
                        <p style="font-size: 12px; color: #666; margin-top: 8px;">
                            Give this wallet a name to easily identify it later
                        </p>
                    </div>

                    <div style="margin-bottom: 24px;">
                        <label style="display: block; font-weight: 700; text-transform: uppercase; margin-bottom: 12px; font-size: 14px;">
                            Minimum Trade Amount (Optional)
                        </label>
                        <input 
                            type="number" 
                            id="walletMinTradeAmount" 
                            placeholder="e.g., 1000"
                            min="0"
                            step="100"
                            style="width: 100%; padding: 12px; border: 4px solid black; font-family: 'Space Grotesk', sans-serif; font-size: 14px; font-weight: 500;"
                        />
                        <p style="font-size: 12px; color: #666; margin-top: 8px;">
                            Only notify me if trade amount is above this threshold (in USD). Leave empty for all trades.
                        </p>
                    </div>

                    <button onclick="validateWalletStep1()" class="brutal-btn" style="width: 100%;">
                        Continue →
                    </button>
                </div>

                <div id="wallet-step2" style="display: none;">
                    <div style="margin-bottom: 24px; padding: 16px; border: 4px solid #10b981; background: #d1fae5;">
                        <p style="font-weight: 700; text-transform: uppercase; font-size: 14px; margin-bottom: 4px;">Tracking Wallet:</p>
                        <p id="confirmWalletAddress" style="font-size: 12px; word-break: break-all; margin-bottom: 8px; font-family: monospace;"></p>
                        <p id="confirmWalletLabel" style="font-size: 14px; font-weight: 600;"></p>
                    </div>

                    <div style="padding: 16px; background: #fef3c7; border: 4px solid #f59e0b; margin-bottom: 24px;">
                        <p style="font-weight: 700; text-transform: uppercase; font-size: 14px; margin-bottom: 8px;">What you'll receive:</p>
                        <ul style="font-size: 13px; color: #78350f; margin: 0; padding-left: 20px;">
                            <li>Real-time notifications when this wallet makes any trade</li>
                            <li>Trade details: market, amount, outcome (YES/NO)</li>
                            <li>Quick link to view the trade on Opinion</li>
                        </ul>
                    </div>

                    <div style="margin-bottom: 24px;">
                        <label style="display: block; font-weight: 700; text-transform: uppercase; margin-bottom: 12px; font-size: 14px; letter-spacing: 0.5px;">
                            Notification Channels
                        </label>
                        <div style="display: flex; gap: 12px; flex-wrap: wrap;">
                            <?php if ($telegram_connected): ?>
                            <label style="display: flex; align-items: center; gap: 8px; cursor: pointer; padding: 8px 16px; border: 4px solid black; background: white; font-weight: 700; font-size: 14px; transition: all 0.2s;">
                                <input type="checkbox" id="walletNotifyTelegram" checked style="width: 20px; height: 20px;">
                                Telegram
                            </label>
                            <?php endif; ?>
                            <?php if ($has_real_email_or_google): ?>
                            <label style="display: flex; align-items: center; gap: 8px; cursor: pointer; padding: 8px 16px; border: 4px solid black; background: white; font-weight: 700; font-size: 14px; transition: all 0.2s;">
                                <input type="checkbox" id="walletNotifyEmail" style="width: 20px; height: 20px;">
                                Email
                            </label>
                            <?php endif; ?>
                            <label style="display: flex; align-items: center; gap: 8px; cursor: not-allowed; padding: 8px 16px; border: 4px solid #ccc; background: #f5f5f5; font-weight: 700; font-size: 14px; opacity: 0.5;">
                                <input type="checkbox" disabled style="width: 20px; height: 20px;">
                                Discord (Soon)
                            </label>
                        </div>
                    </div>

                    <div style="display: flex; gap: 12px;">
                        <button onclick="backToWalletStep1()" class="brutal-btn-outline" style="flex: 1;">
                            ← Back
                        </button>
                        <button onclick="createWalletTracking()" class="brutal-btn" style="flex: 2;">
                            Start Tracking
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div id="toastContainer" class="toast-container"></div>

    <script>
        let walletTrackingData = {
            address: '',
            label: '',
            minAmount: null
        };
        let selectedMarket = null;
        let selectedOutcome = 'yes';
        let selectedDirection = 'above';
        let searchTimeout = null;
        let selectedPreference = '<?php echo $notification_pref; ?>';
        let customEmailValue = '<?php echo $custom_email ? htmlspecialchars($custom_email) : ''; ?>';
        let telegramAuthInterval = null;

        function showToast(message, type = 'success') {
            const container = document.getElementById('toastContainer');
            if (!container) return;
            
            const toast = document.createElement('div');
            toast.className = `toast toast-${type}`;
            
            const iconSvg = type === 'success' 
                ? '<svg class="toast-icon success" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="3" d="M5 13l4 4L19 7"></path></svg>'
                : '<svg class="toast-icon error" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="3" d="M6 18L18 6M6 6l12 12"></path></svg>';
            
            toast.innerHTML = `
                ${iconSvg}
                <div class="toast-message">${message}</div>
                <button class="toast-close" onclick="this.parentElement.classList.add('toast-hiding'); setTimeout(() => this.parentElement.remove(), 300)">
                    <svg width="20" height="20" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
                    </svg>
                </button>
            `;
            
            container.appendChild(toast);
            
            setTimeout(() => {
                if (toast.parentElement) {
                    toast.classList.add('toast-hiding');
                    setTimeout(() => toast.remove(), 300);
                }
            }, 5000);
        }

        setTimeout(() => {
            const successNotif = document.getElementById('successNotification');
            const errorNotif = document.getElementById('errorNotification');
            if (successNotif) successNotif.style.display = 'none';
            if (errorNotif) errorNotif.style.display = 'none';
        }, 5000);

        function toggleDropdown() { 
            document.getElementById('userDropdown').classList.toggle('active'); 
        }
        
        document.addEventListener('click', function(event) {
            const dropdown = document.getElementById('userDropdown');
            const profile = document.getElementById('userMenuBtn');
            if (profile && dropdown && !profile.contains(event.target) && !dropdown.contains(event.target)) {
                dropdown.classList.remove('active');
            }
        });
        
        const userMenuBtn = document.getElementById('userMenuBtn');
        if (userMenuBtn) {
            userMenuBtn.addEventListener('click', (e) => {
                e.stopPropagation();
                toggleDropdown();
            });
        }

        function createAlert() { 
            document.getElementById('alertTypeModal').classList.add('active');
            document.body.style.overflow = 'hidden';
        }
        
        function closeAlertModal() {
            document.getElementById('alertTypeModal').classList.remove('active');
            document.body.style.overflow = 'auto';
            
            document.getElementById('step1-choose-type').style.display = 'block';
            document.getElementById('step2-search-market').style.display = 'none';
            document.getElementById('step3-configure-alert').style.display = 'none';
            document.getElementById('modalTitle').textContent = 'CHOOSE ALERT TYPE';
            document.getElementById('marketSearchInput').value = '';
            document.getElementById('marketSearchResults').style.display = 'none';
            selectedMarket = null;
        }

        function selectAlertType(type) {
            if (type === 'market') {
                document.getElementById('step1-choose-type').style.display = 'none';
                document.getElementById('step2-search-market').style.display = 'block';
                document.getElementById('modalTitle').textContent = 'SEARCH MARKET';
                
                setTimeout(() => {
                    document.getElementById('marketSearchInput').focus();
                }, 100);
            } else if (type === 'wallet') {
                closeAlertModal();
                setTimeout(() => {
                    openTrackWalletModal();
                }, 300);
            }
        }

        function openTrackWalletModal() {
            document.getElementById('trackWalletModal').classList.add('active');
            document.body.style.overflow = 'hidden';
            
            document.getElementById('walletAddressInput').value = '';
            document.getElementById('walletLabelInput').value = '';
            document.getElementById('walletMinTradeAmount').value = '';
            document.getElementById('wallet-step1').style.display = 'block';
            document.getElementById('wallet-step2').style.display = 'none';
            document.getElementById('walletModalTitle').textContent = 'TRACK WALLET';
        }

        function closeTrackWalletModal() {
            document.getElementById('trackWalletModal').classList.remove('active');
            document.body.style.overflow = 'auto';
            walletTrackingData = { address: '', label: '', minAmount: null };
        }

        function isValidEthereumAddress(address) {
            return /^0x[a-fA-F0-9]{40}$/.test(address);
        }

        function validateWalletStep1() {
            const addressInput = document.getElementById('walletAddressInput');
            const labelInput = document.getElementById('walletLabelInput');
            const minAmountInput = document.getElementById('walletMinTradeAmount');
            
            const address = addressInput.value.trim();
            const label = labelInput.value.trim();
            const minAmount = minAmountInput.value ? parseFloat(minAmountInput.value) : null;
            
            if (!address) {
                showToast('Please enter a wallet address', 'error');
                addressInput.focus();
                return;
            }
            
            if (!isValidEthereumAddress(address)) {
                showToast('Please enter a valid Ethereum address', 'error');
                addressInput.focus();
                return;
            }
            
            if (minAmount !== null && minAmount < 0) {
                showToast('Minimum amount must be positive or zero', 'error');
                minAmountInput.focus();
                return;
            }
            
            walletTrackingData.address = address;
            walletTrackingData.label = label || 'Tracked Wallet';
            walletTrackingData.minAmount = minAmount;
            
            document.getElementById('wallet-step1').style.display = 'none';
            document.getElementById('wallet-step2').style.display = 'block';
            document.getElementById('walletModalTitle').textContent = 'CONFIGURE TRACKING';
            
            document.getElementById('confirmWalletAddress').textContent = address;
            document.getElementById('confirmWalletLabel').textContent = 
                label ? `Label: ${label}` : 'No label';
        }

        function backToWalletStep1() {
            document.getElementById('wallet-step2').style.display = 'none';
            document.getElementById('wallet-step1').style.display = 'block';
            document.getElementById('walletModalTitle').textContent = 'TRACK WALLET';
        }

        async function createWalletTracking() {
            const notifyTelegram = document.getElementById('walletNotifyTelegram')?.checked || false;
            const notifyEmail = document.getElementById('walletNotifyEmail')?.checked || false;
            
            if (!notifyTelegram && !notifyEmail) {
                showToast('Please select at least one notification channel', 'error');
                return;
            }
            
            const button = event.target;
            button.disabled = true;
            button.textContent = 'Creating...';
            
            try {
                const response = await fetch('/wallet_tracking_api?action=create', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json'
                    },
                    body: JSON.stringify({
                        wallet_address: walletTrackingData.address,
                        wallet_label: walletTrackingData.label,
                        min_trade_amount: walletTrackingData.minAmount,
                        notify_telegram: notifyTelegram,
                        notify_email: notifyEmail,
                        notify_discord: false
                    })
                });
                
                const data = await response.json();
                
                if (data.success) {
                    closeTrackWalletModal();
                    showToast('Wallet tracking created successfully!', 'success');
                    setTimeout(() => { window.location.href = '/dashboard'; }, 1000);
                } else {
                    showToast('Error: ' + data.message, 'error');
                    button.disabled = false;
                    button.textContent = 'Start Tracking';
                }
            } catch (error) {
                console.error('Create wallet tracking error:', error);
                showToast('Network error. Please try again.', 'error');
                button.disabled = false;
                button.textContent = 'Start Tracking';
            }
        }

        function handleAlertTypeChange() {
            const alertType = document.getElementById('alertSubType').value;
            
            document.getElementById('priceAlertConfig').style.display = 'none';
            document.getElementById('whaleAlertConfig').style.display = 'none';
            document.getElementById('newMarketsConfig').style.display = 'none';
            
            if (alertType === 'price') {
                document.getElementById('priceAlertConfig').style.display = 'block';
            } else if (alertType === 'whale') {
                document.getElementById('whaleAlertConfig').style.display = 'block';
            } else if (alertType === 'new_events') {
                document.getElementById('newMarketsConfig').style.display = 'block';
            }
            
            validateAndUpdateButton();
        }
        
        function selectOutcome(outcome) {
            selectedOutcome = outcome;
            
            const yesBtn = document.getElementById('outcomeYes');
            const noBtn = document.getElementById('outcomeNo');
            
            if (outcome === 'yes') {
                yesBtn.style.background = '#3b82f6';
                yesBtn.style.color = 'white';
                noBtn.style.background = 'white';
                noBtn.style.color = 'black';
            } else {
                yesBtn.style.background = 'white';
                yesBtn.style.color = 'black';
                noBtn.style.background = '#3b82f6';
                noBtn.style.color = 'white';
            }
            
            updateCurrentPrice();
        }
        
        function selectDirection(direction) {
            selectedDirection = direction;
            
            const aboveBtn = document.getElementById('directionAbove');
            const belowBtn = document.getElementById('directionBelow');
            
            if (direction === 'above') {
                aboveBtn.style.background = '#3b82f6';
                aboveBtn.style.color = 'white';
                belowBtn.style.background = 'white';
                belowBtn.style.color = 'black';
            } else {
                aboveBtn.style.background = 'white';
                aboveBtn.style.color = 'black';
                belowBtn.style.background = '#3b82f6';
                belowBtn.style.color = 'white';
            }
            
            updateCurrentPrice();
        }
        function validateAndUpdateButton() {
            const alertType = document.getElementById('alertSubType').value;
            const createBtn = document.querySelector('button[onclick="createMarketAlert()"]');
            
            if (!createBtn) return;
            
            if (alertType === 'price') {
                const targetPriceInput = document.getElementById('targetPrice');
                const targetPrice = parseFloat(targetPriceInput.value);
                
                if (!targetPrice || isNaN(targetPrice)) {
                    createBtn.disabled = true;
                    createBtn.style.opacity = '0.5';
                    createBtn.style.cursor = 'not-allowed';
                    return;
                }
                
                const minPrice = parseFloat(targetPriceInput.min);
                const maxPrice = parseFloat(targetPriceInput.max);
                if (targetPrice < minPrice || targetPrice > maxPrice) {
                    createBtn.disabled = true;
                    createBtn.style.opacity = '0.5';
                    createBtn.style.cursor = 'not-allowed';
                    return;
                }
                
                if (selectedMarket) {
                    const currentPrice = selectedOutcome === 'yes' ? 
                        parseFloat(selectedMarket.yes_buy_price) : 
                        parseFloat(selectedMarket.no_buy_price);
                    
                    if (selectedDirection === 'above' && targetPrice <= currentPrice) {
                        createBtn.disabled = true;
                        createBtn.style.opacity = '0.5';
                        createBtn.style.cursor = 'not-allowed';
                        return;
                    }
                    
                    if (selectedDirection === 'below' && targetPrice >= currentPrice) {
                        createBtn.disabled = true;
                        createBtn.style.opacity = '0.5';
                        createBtn.style.cursor = 'not-allowed';
                        return;
                    }
                }
                
                createBtn.disabled = false;
                createBtn.style.opacity = '1';
                createBtn.style.cursor = 'pointer';
                
            } else if (alertType === 'whale') {
                const whaleAmountInput = document.getElementById('whaleAmount');
                const whaleAmount = parseFloat(whaleAmountInput.value);
                
                if (!whaleAmount || isNaN(whaleAmount) || whaleAmount < 1000) {
                    createBtn.disabled = true;
                    createBtn.style.opacity = '0.5';
                    createBtn.style.cursor = 'not-allowed';
                    return;
                }
                
                createBtn.disabled = false;
                createBtn.style.opacity = '1';
                createBtn.style.cursor = 'pointer';
                
            } else {
                createBtn.disabled = false;
                createBtn.style.opacity = '1';
                createBtn.style.cursor = 'pointer';
            }
        }
        
        function validateMarketData(market) {
            if (!market || !market.event_id || !market.name) {
                console.error('Invalid market data:', market);
                return false;
            }
            return true;
        }
        
        function selectMarket(marketData) {
            if (!validateMarketData(marketData)) {
                showToast('Invalid market data', 'error');
                return;
            }
            
            selectedMarket = marketData;
            
            document.getElementById('step2-search-market').style.display = 'none';
            document.getElementById('step3-configure-alert').style.display = 'block';
            document.getElementById('modalTitle').textContent = 'CONFIGURE ALERT';
            
            document.getElementById('selectedMarketName').textContent = marketData.name;
            document.getElementById('selectedMarketCategory').textContent = marketData.category;
            
            document.getElementById('alertSubType').value = 'price';
            document.getElementById('targetPrice').value = '';
            document.getElementById('whaleAmount').value = '';
            selectedOutcome = 'yes';
            selectedDirection = 'above';
            
            handleAlertTypeChange();
            selectOutcome('yes');
            selectDirection('above');
            updateCurrentPrice();
            validateAndUpdateButton();
        }
        
        function updateCurrentPrice() {
            if (!selectedMarket) return;
            
            const price = selectedOutcome === 'yes' ? 
                parseFloat(selectedMarket.yes_buy_price) : 
                parseFloat(selectedMarket.no_buy_price);
            
            document.getElementById('currentPrice').textContent = '$' + price.toFixed(3);
            
            let minPrice, maxPrice;
            
            if (selectedDirection === 'above') {
                minPrice = Math.min(0.999, price + 0.001).toFixed(3);
                maxPrice = '0.999';
            } else {
                minPrice = '0.001';
                maxPrice = Math.max(0.001, price - 0.001).toFixed(3);
            }
            
            document.getElementById('minPrice').textContent = minPrice;
            document.getElementById('maxPrice').textContent = maxPrice;
            document.getElementById('targetPrice').min = minPrice;
            document.getElementById('targetPrice').max = maxPrice;
            
            document.getElementById('targetPrice').placeholder = 
                `Enter price (${minPrice} - ${maxPrice})`;
            
            validateAndUpdateButton();
        }

        async function searchMarkets(query) {
            try {
                const response = await fetch(`/markets_api?action=search&q=${encodeURIComponent(query)}&limit=10`);
                const data = await response.json();
                
                if (data.success && data.markets.length > 0) {
                    displayMarketResults(data.markets);
                } else {
                    document.getElementById('marketSearchResults').innerHTML = 
                        '<div style="padding: 16px; text-align: center; color: #666;">No markets found</div>';
                    document.getElementById('marketSearchResults').style.display = 'block';
                }
            } catch (error) {
                console.error('Market search error:', error);
            }
        }
        
        function displayMarketResults(markets) {
            const resultsDiv = document.getElementById('marketSearchResults');
            let html = '';
            
            markets.forEach((market, index) => {
                const volume = parseFloat(market.volume);
                const volumeStr = volume > 1000000 ? 
                    '$' + (volume / 1000000).toFixed(1) + 'M' : 
                    '$' + (volume / 1000).toFixed(0) + 'k';
                
                const resultId = `market-result-${index}`;
                
                const marketDataStr = JSON.stringify({
                    id: market.id,
                    event_id: market.event_id,
                    name: market.name,
                    category: market.category,
                    yes_buy_price: market.yes_buy_price,
                    no_buy_price: market.no_buy_price,
                    parent_id: market.parent_id || null,
                    is_child: market.is_child || 0
                });
                
                html += `
                    <div class="market-result-item" 
                         id="${resultId}"
                         data-market='${marketDataStr.replace(/'/g, '&#39;')}'
                         style="padding: 16px; border-bottom: 2px solid #f3f4f6; cursor: pointer; transition: background 0.2s;"
                         onmouseover="this.style.background='#fafafa'" 
                         onmouseout="this.style.background='white'">
                        <div style="font-weight: 700; font-size: 16px; margin-bottom: 4px;">${escapeHtml(market.name)}</div>
                        <div style="display: flex; justify-content: space-between; align-items: center;">
                            <span style="text-transform: uppercase; font-size: 12px; color: #666; font-weight: 600;">${escapeHtml(market.category)}</span>
                            <span style="font-size: 12px; color: #10b981; font-weight: 700;">${volumeStr}</span>
                        </div>
                    </div>
                `;
            });
            
            resultsDiv.innerHTML = html;
            resultsDiv.style.display = 'block';
            
            markets.forEach((market, index) => {
                const resultEl = document.getElementById(`market-result-${index}`);
                if (resultEl) {
                    resultEl.addEventListener('click', function() {
                        try {
                            const marketData = JSON.parse(this.getAttribute('data-market'));
                            selectMarket(marketData);
                        } catch (error) {
                            console.error('Error parsing market data:', error);
                            showToast('Error selecting market. Please try again.', 'error');
                        }
                    });
                }
            });
        }
        
        function escapeHtml(text) {
            const div = document.createElement('div');
            div.textContent = text;
            return div.innerHTML;
        }
        
        function backToStep1() {
            document.getElementById('step2-search-market').style.display = 'none';
            document.getElementById('step1-choose-type').style.display = 'block';
            document.getElementById('modalTitle').textContent = 'CHOOSE ALERT TYPE';
            document.getElementById('marketSearchInput').value = '';
            document.getElementById('marketSearchResults').style.display = 'none';
        }
        
        function backToStep2() {
            document.getElementById('step3-configure-alert').style.display = 'none';
            document.getElementById('step2-search-market').style.display = 'block';
            document.getElementById('modalTitle').textContent = 'SEARCH MARKET';
        }
        async function createMarketAlert() {
            if (!selectedMarket) {
                alert('Please select a market first');
                return;
            }
            
            const alertSubType = document.getElementById('alertSubType').value;
            const notifyTelegram = document.getElementById('notifyTelegram')?.checked || false;
            const notifyEmail = document.getElementById('notifyEmail')?.checked || false;
            
    if (!notifyTelegram && !notifyEmail) {
        showToast('Please select at least one notification channel', 'error');
        return;
    }
            
            let title = '';
            let alert_type = '';
            let parameters = {};
            let description = '';
            
            switch (alertSubType) {
                case 'price':
                    const targetPrice = parseFloat(document.getElementById('targetPrice').value);
                    if (!targetPrice || targetPrice <= 0 || targetPrice >= 1) {
                        alert('Please enter a valid target price');
                        return;
                    }
                    
                    const outcomeText = selectedOutcome === 'yes' ? 'Yes' : 'No';
                    const directionText = selectedDirection === 'above' ? 'above' : 'below';
                    
                    title = `${outcomeText} ${directionText} $${targetPrice.toFixed(3)}: ${selectedMarket.name}`;
                    description = `Alert when ${outcomeText} price goes ${directionText} $${targetPrice.toFixed(3)}`;
                    alert_type = 'price_target';
                    parameters = {
                        event_id: selectedMarket.event_id,
                        market_name: selectedMarket.name,
                        target_price: targetPrice,
                        outcome: selectedOutcome,
                        direction: selectedDirection,
                        parent_id: selectedMarket.parent_id,
                        is_child: selectedMarket.is_child || 0
                    };
                    break;
                    
                case 'whale':
                    const whaleAmount = parseFloat(document.getElementById('whaleAmount').value);
                    if (!whaleAmount || whaleAmount < 1000) {
                        alert('Please enter a valid amount (minimum $1,000)');
                        return;
                    }
                    
                    let amountDisplay;
                    if (whaleAmount >= 1000000) {
                        amountDisplay = '$' + (whaleAmount / 1000000).toFixed(1) + 'M';
                    } else if (whaleAmount >= 1000) {
                        amountDisplay = '$' + (whaleAmount / 1000).toFixed(0) + 'k';
                    } else {
                        amountDisplay = '$' + whaleAmount;
                    }
                    
                    title = `Whale alert (${amountDisplay}+): ${selectedMarket.name}`;
                    description = `Alert on trades $${whaleAmount.toLocaleString()} or more`;
                    alert_type = 'whale';
                    parameters = {
                        event_id: selectedMarket.event_id,
                        market_name: selectedMarket.name,
                        min_amount: whaleAmount,
                        parent_id: selectedMarket.parent_id,
                        is_child: selectedMarket.is_child || 0
                    };
                    break;
                    
                case 'new_events':
                    title = `New events: ${selectedMarket.name}`;
                    description = 'Alert when new events are created for these markets.';
                    alert_type = 'new_events';
                    parameters = {
                        event_id: selectedMarket.event_id,
                        event_name: selectedMarket.name,
                        parent_id: selectedMarket.parent_id,
                        is_child: selectedMarket.is_child || 0
                    };
                    break;
            }
            
            try {
                const response = await fetch('/alerts_api?action=create', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json'
                    },
                    body: JSON.stringify({
                        title: title,
                        description: description,
                        alert_type: alert_type,
                        parameters: parameters,
                        notify_telegram: notifyTelegram,
                        notify_email: notifyEmail,
                        notify_discord: false
                    })
                });
                
                const data = await response.json();
                
                if (data.success) {
                    closeAlertModal();
                    showToast('Alert created successfully! You will receive notifications when this alert triggers.', 'success');
                    setTimeout(() => { window.location.href = '/dashboard'; }, 1000);
                } else {
                    showToast('Error: ' + data.message, 'error');
                }
            } catch (error) {
                console.error('Create alert error:', error);
                showToast('Network error. Please try again.', 'error');
            }
        }
        
        function viewAllActivity() { 
            document.getElementById('allAlertsModal').classList.add('active');
            document.body.style.overflow = 'hidden';
        }

        function closeAllAlertsModal() {
            document.getElementById('allAlertsModal').classList.remove('active');
            document.body.style.overflow = 'auto';
        }

        async function deleteAlert(alertId) {
            try {
                const formData = new FormData();
                formData.append('alert_id', alertId);
                
                const response = await fetch('/delete_alert', {
                    method: 'POST',
                    body: formData
                });
                
                const data = await response.json();
                
                if (data.success) {
                    showToast('Alert deleted successfully!', 'success');
                    setTimeout(() => {
                        window.location.reload();
                    }, 1000);
                } else {
                    showToast('Error: ' + data.message, 'error');
                }
            } catch (error) {
                console.error('Delete alert error:', error);
                showToast('Network error. Please try again.', 'error');
            }
        }
        
        async function unlinkAccount(provider) {
            try {
                const formData = new FormData();
                formData.append('provider', provider);
                
                const response = await fetch('/unlink', {
                    method: 'POST',
                    body: formData
                });
                
                const data = await response.json();
                
                if (data.success) {
                    window.location.href = '/dashboard?success=unlinked';
                } else {
                    showToast('Error: ' + data.message, 'error');
                }
            } catch (error) {
                showToast('Network error. Please try again.', 'error');
            }
        }
        function openCustomEmailModal() {
            document.getElementById('customEmailModal').classList.add('active');
            document.body.style.overflow = 'hidden';
            
            if (customEmailValue) {
                document.getElementById('customEmailInput').value = customEmailValue;
            }
            
            updateModalUI();
        }
        
        function closeCustomEmailModal() {
            document.getElementById('customEmailModal').classList.remove('active');
            document.body.style.overflow = 'auto';
            document.getElementById('customEmailInputContainer').style.display = 'none';
        }
        
        function selectEmailOption(option) {
            selectedPreference = option;
            updateModalUI();
            
            if (option === 'custom') {
                document.getElementById('customEmailInputContainer').style.display = 'block';
                document.getElementById('customEmailInput').focus();
            } else {
                document.getElementById('customEmailInputContainer').style.display = 'none';
            }
        }
        
        function updateModalUI() {
            const options = ['main', 'google', 'custom'];
            options.forEach(opt => {
                const option = document.getElementById(`${opt}EmailOption`);
                const check = document.getElementById(`${opt}EmailCheck`);
                
                if (option && opt === selectedPreference) {
                    option.classList.add('active');
                    if (check) check.querySelector('div').style.display = 'block';
                } else if (option) {
                    option.classList.remove('active');
                    if (check) check.querySelector('div').style.display = 'none';
                }
            });
        }
        
        async function saveEmailPreference() {
            if (selectedPreference === 'custom') {
                const customEmail = document.getElementById('customEmailInput').value.trim();
                
                if (!customEmail) {
                    showToast('Please enter a custom email address', 'error');
                    return;
                }
                
                const emailRegex = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
                if (!emailRegex.test(customEmail)) {
                    showToast('Please enter a valid email address', 'error');
                    return;
                }
                
                customEmailValue = customEmail;
            }
            
            try {
                const formData = new FormData();
                formData.append('preference', selectedPreference);
                if (selectedPreference === 'custom') {
                    formData.append('custom_email', customEmailValue);
                }
                
                const response = await fetch('/update_email_preference', {
                    method: 'POST',
                    body: formData
                });
                
                const data = await response.json();
                
                if (data.success) {
                    closeCustomEmailModal();
                    showToast('Email preference updated successfully!', 'success');
                    setTimeout(() => {
                        window.location.reload();
                    }, 500);
                } else {
                    showToast('Error: ' + data.message, 'error');
                }
            } catch (error) {
                console.error('Update preference error:', error);
                showToast('Network error. Please try again.', 'error');
            }
        }
        
        async function changeEmailPreference(preference) {
            selectedPreference = preference;
            await saveEmailPreference();
        }

        function startTelegramAuthCheck() {
            const statusEl = document.getElementById('telegram-status');
            if (statusEl) {
                statusEl.innerHTML = '<span class="status-dot bg-yellow-500"></span>Waiting for confirmation...';
                statusEl.className = 'status-badge text-yellow-600 mb-3';
            }
            
            telegramAuthInterval = setInterval(checkTelegramAuthStatus, 2000);
            
            setTimeout(() => {
                if (telegramAuthInterval) {
                    clearInterval(telegramAuthInterval);
                    const statusEl = document.getElementById('telegram-status');
                    if (statusEl && statusEl.textContent.includes('Waiting')) {
                        statusEl.innerHTML = '<span class="status-dot bg-red-500"></span>Timeout - please try again';
                        statusEl.className = 'status-badge text-red-600 mb-3';
                    }
                }
            }, 300000);
        }
        
        async function checkTelegramAuthStatus() {
            try {
                const response = await fetch('/check-telegram-auth');
                const data = await response.json();
                
                if (data.connected) {
                    clearInterval(telegramAuthInterval);
                    showToast('Telegram connected successfully!', 'success');
                    
                    setTimeout(() => {
                        window.location.reload();
                    }, 1000);
                }
            } catch (error) {
                console.error('Check auth status error:', error);
            }
        }
        document.addEventListener('DOMContentLoaded', function() {
            const searchInput = document.getElementById('marketSearchInput');
            if (searchInput) {
                searchInput.addEventListener('input', function(e) {
                    const query = e.target.value.trim();
                    
                    clearTimeout(searchTimeout);
                    
                    if (query.length < 2) {
                        document.getElementById('marketSearchResults').style.display = 'none';
                        return;
                    }
                    
                    searchTimeout = setTimeout(() => {
                        searchMarkets(query);
                    }, 300);
                });
            }
            
            const targetPriceInput = document.getElementById('targetPrice');
            if (targetPriceInput) {
                targetPriceInput.addEventListener('input', function() {
                    validateAndUpdateButton();
                });
            }
            
            const whaleAmountInput = document.getElementById('whaleAmount');
            if (whaleAmountInput) {
                whaleAmountInput.addEventListener('input', function() {
                    validateAndUpdateButton();
                });
            }

            const urlParams = new URLSearchParams(window.location.search);
if (urlParams.get('action') === 'create_alert') {
    const alertType = urlParams.get('type');
    
    setTimeout(() => {
        if (alertType === 'market') {
            createAlert();
            
            setTimeout(() => {
                const step1 = document.getElementById('step1-choose-type');
                const step2 = document.getElementById('step2-search-market');
                const step3 = document.getElementById('step3-configure-alert');
                const modalTitle = document.getElementById('modalTitle');
                const searchInput = document.getElementById('marketSearchInput');
                
                if (step1 && step2 && step3 && modalTitle) {
                    step1.style.display = 'none';
                    step2.style.display = 'block';
                    step3.style.display = 'none';
                    modalTitle.textContent = 'SEARCH MARKET';
                    
                    if (searchInput) {
                        searchInput.focus();
                    }
                }
            }, 300);
        } else if (alertType === 'wallet') {
            openTrackWalletModal();
        } else {
            createAlert();
        }
    }, 200);
}
        });
        
        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') {
                const alertModal = document.getElementById('alertTypeModal');
                if (alertModal && alertModal.classList.contains('active')) {
                    closeAlertModal();
                }
                
                const customEmailModal = document.getElementById('customEmailModal');
                if (customEmailModal && customEmailModal.classList.contains('active')) {
                    closeCustomEmailModal();
                }
                
                const allAlertsModal = document.getElementById('allAlertsModal');
                if (allAlertsModal && allAlertsModal.classList.contains('active')) {
                    closeAllAlertsModal();
                }
                
                const trackWalletModal = document.getElementById('trackWalletModal');
                if (trackWalletModal && trackWalletModal.classList.contains('active')) {
                    closeTrackWalletModal();
                }
            }
        });
        
        
            let currentEditWalletId = null;

        async function viewAllWallets() {
            document.getElementById('allWalletsModal').classList.add('active');
            document.body.style.overflow = 'hidden';
            
            const content = document.getElementById('allWalletsContent');
            content.innerHTML = '<div class="p-8 text-center"><p>Loading...</p></div>';
            
            try {
                const response = await fetch('/wallet_tracking_api?action=list');
                const data = await response.json();
                
                if (data.success && data.wallets.length > 0) {
                    let html = '';
                    data.wallets.forEach(wallet => {
                        const shortAddress = wallet.wallet_address.substring(0, 6) + '...' + wallet.wallet_address.substring(wallet.wallet_address.length - 4);
                        const channels = [];
                        if (wallet.notify_telegram) channels.push('Telegram');
                        if (wallet.notify_email) channels.push('Email');
                        if (wallet.notify_discord) channels.push('Discord');
                        const channelStr = channels.join(' + ') || 'No channels';
                        
                        const timeDiff = Math.floor((Date.now() - new Date(wallet.created_at).getTime()) / 1000);
                        let timeStr;
                        if (timeDiff < 3600) {
                            timeStr = Math.floor(timeDiff / 60) + 'm ago';
                        } else if (timeDiff < 86400) {
                            timeStr = Math.floor(timeDiff / 3600) + 'h ago';
                        } else {
                            timeStr = Math.floor(timeDiff / 86400) + 'd ago';
                        }
                        
                        html += `
                            <div class="activity-item">
                                <div class="activity-icon bg-purple-100">
                                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                                        <path d="M17 9V7a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2m2 4h10a2 2 0 002-2v-6a2 2 0 00-2-2H9a2 2 0 00-2 2v6a2 2 0 002 2zm7-5a2 2 0 11-4 0 2 2 0 014 0z"/>
                                    </svg>
                                </div>
                                <div class="flex-1 min-w-0">
                                    <h4 class="font-bold text-lg mb-1">${escapeHtml(wallet.wallet_label || 'Tracked Wallet')}</h4>
                                    <p class="text-gray-600 text-sm" title="${escapeHtml(wallet.wallet_address)}">${shortAddress} | ${channelStr}</p>
                                </div>
                                <div class="text-gray-500 text-sm font-semibold whitespace-nowrap">${timeStr}</div>
                                <button onclick="editWallet(${wallet.id})" class="delete-alert-btn" title="Edit wallet" style="color: #3b82f6;">
                                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                                        <path d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/>
                                    </svg>
                                </button>
                                <button onclick="deleteWallet(${wallet.id})" class="delete-alert-btn" title="Delete wallet">
                                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                                        <path d="M3 6h18M19 6v14a2 2 0 01-2 2H7a2 2 0 01-2-2V6m3 0V4a2 2 0 012-2h4a2 2 0 012 2v2M10 11v6M14 11v6"/>
                                    </svg>
                                </button>
                            </div>
                        `;
                    });
                    content.innerHTML = html;
                } else {
                    content.innerHTML = `
                        <div class="p-8 text-center text-gray-500">
                            <svg class="w-16 h-16 mx-auto mb-4 opacity-50" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 9V7a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2m2 4h10a2 2 0 002-2v-6a2 2 0 00-2-2H9a2 2 0 00-2 2v6a2 2 0 002 2zm7-5a2 2 0 11-4 0 2 2 0 014 0z"></path>
                            </svg>
                            <p class="text-lg font-semibold mb-2">No Tracked Wallets</p>
                            <p class="text-sm">Start tracking wallets to monitor their trades!</p>
                        </div>
                    `;
                }
            } catch (error) {
                console.error('Load wallets error:', error);
                content.innerHTML = '<div class="p-8 text-center text-red-600"><p>Error loading wallets</p></div>';
            }
        }

        function closeAllWalletsModal() {
            document.getElementById('allWalletsModal').classList.remove('active');
            document.body.style.overflow = 'auto';
        }

        async function editWallet(walletId) {
            currentEditWalletId = walletId;
            
            try {
                const response = await fetch(`/wallet_tracking_api?action=get&id=${walletId}`);
                const data = await response.json();
                
                const allWalletsModal = document.getElementById('allWalletsModal');
                if (allWalletsModal && allWalletsModal.classList.contains('active')) {
                    closeAllWalletsModal();
                }
                
                const editWalletModal = document.getElementById('editWalletModal');
                if (editWalletModal && editWalletModal.classList.contains('active')) {
                    closeEditWalletModal();
                }
                
                if (data.success && data.wallet) {
                    const wallet = data.wallet;
                    
                    document.getElementById('editWalletAddress').textContent = wallet.wallet_address;
                    document.getElementById('editWalletLabel').value = wallet.wallet_label || '';
                    document.getElementById('editWalletMinAmount').value = wallet.min_trade_amount || '';
                    
                    
                    
                    const telegramCheckbox = document.getElementById('editNotifyTelegram');
                    if (telegramCheckbox) telegramCheckbox.checked = wallet.notify_telegram;
                    
                    const emailCheckbox = document.getElementById('editNotifyEmail');
                    if (emailCheckbox) emailCheckbox.checked = wallet.notify_email;
                    
                    closeAllWalletsModal();
                    
                    document.getElementById('editWalletModal').classList.add('active');
                    document.body.style.overflow = 'hidden';
                } else {
                    showToast('Error loading wallet data', 'error');
                }
            } catch (error) {
                console.error('Load wallet error:', error);
                showToast('Network error. Please try again.', 'error');
            }
        }

        function closeEditWalletModal() {
            document.getElementById('editWalletModal').classList.remove('active');
            document.body.style.overflow = 'auto';
            currentEditWalletId = null;
        }

        async function saveWalletEdits() {
    if (!currentEditWalletId) {
        showToast('Wallet ID not found', 'error');
        return;
    }
    
    const label = document.getElementById('editWalletLabel').value.trim();
    const minAmountInput = document.getElementById('editWalletMinAmount');
    const minAmount = minAmountInput.value ? parseFloat(minAmountInput.value) : null;
    const notifyTelegram = document.getElementById('editNotifyTelegram')?.checked || false;
    const notifyEmail = document.getElementById('editNotifyEmail')?.checked || false;
    
    if (!notifyTelegram && !notifyEmail) {
        showToast('Please select at least one notification channel', 'error');
        return;
    }
    
    if (minAmount !== null && minAmount < 0) {
        showToast('Minimum amount must be positive', 'error');
        return;
    }
    
    const button = event.target;
    const originalText = button.textContent;
    button.disabled = true;
    button.textContent = 'Saving...';
    
    try {
        const response = await fetch('/wallet_tracking_api?action=update', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json'
            },
            body: JSON.stringify({
                id: currentEditWalletId,
                wallet_label: label,
                min_trade_amount: minAmount,
                notify_telegram: notifyTelegram,
                notify_email: notifyEmail,
                notify_discord: false
            })
        });
        
        if (!response.ok) {
            throw new Error(`HTTP error! status: ${response.status}`);
        }
        
        const data = await response.json();
        
        if (data.success) {
            closeEditWalletModal();
            showToast('Wallet updated successfully!', 'success');
            setTimeout(() => { 
                window.location.reload(); 
            }, 1000);
        } else {
            throw new Error(data.message || 'Update failed');
        }
    } catch (error) {
        console.error('Update wallet error:', error);
        showToast('Error: ' + error.message, 'error');
        button.disabled = false;
        button.textContent = originalText;
    }
}

        async function deleteWallet(walletId) {
            
            
            try {
                const response = await fetch('/wallet_tracking_api?action=delete', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json'
                    },
                    body: JSON.stringify({
                        id: walletId
                    })
                });
                
                const data = await response.json();
                
                if (data.success) {
                    showToast('Wallet tracking deleted successfully!', 'success');
                    setTimeout(() => { window.location.reload(); }, 1000);
                } else {
                    showToast('Error: ' + data.message, 'error');
                }
            } catch (error) {
                console.error('Delete wallet error:', error);
                showToast('Network error. Please try again.', 'error');
            }
        }

        function viewAllAlerts() {
            document.getElementById('allAlertsModal').classList.add('active');
            document.body.style.overflow = 'hidden';
        }
    </script>
    
    
    <div id="allWalletsModal" class="modal">
        <div class="modal-overlay" onclick="closeAllWalletsModal()"></div>
        <div class="modal-content" style="max-width: 900px;">
            <div class="modal-header">
                <h2 class="modal-title">ALL TRACKED WALLETS</h2>
                <button onclick="closeAllWalletsModal()" class="modal-close">
                    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3">
                        <path d="M18 6L6 18M6 6l12 12"/>
                    </svg>
                </button>
            </div>
            <div class="modal-body" style="max-height: 70vh; overflow-y: auto;">
                <div id="allWalletsContent">
                </div>
            </div>
        </div>
    </div>

    <div id="editWalletModal" class="modal">
        <div class="modal-overlay" onclick="closeEditWalletModal()"></div>
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="modal-title">EDIT WALLET TRACKING</h2>
                <button onclick="closeEditWalletModal()" class="modal-close">
                    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3">
                        <path d="M18 6L6 18M6 6l12 12"/>
                    </svg>
                </button>
            </div>
            <div class="modal-body">
                <div style="padding: 16px; background: #ddd6fe; border: 4px solid #8b5cf6; margin-bottom: 24px;">
                    <p style="font-weight: 700; text-transform: uppercase; font-size: 14px; margin-bottom: 4px;">Wallet Address:</p>
                    <p id="editWalletAddress" style="font-size: 12px; word-break: break-all; font-family: monospace;"></p>
                </div>

                <div style="margin-bottom: 24px;">
                    <label style="display: block; font-weight: 700; text-transform: uppercase; margin-bottom: 12px; font-size: 14px;">
                        Wallet Label
                    </label>
                    <input 
                        type="text" 
                        id="editWalletLabel" 
                        placeholder="e.g., Smart Trader, Whale #1"
                        maxlength="50"
                        style="width: 100%; padding: 12px; border: 4px solid black; font-family: 'Space Grotesk', sans-serif; font-size: 14px; font-weight: 500;"
                    />
                </div>

                <div style="margin-bottom: 24px;">
                    <label style="display: block; font-weight: 700; text-transform: uppercase; margin-bottom: 12px; font-size: 14px;">
                        Minimum Trade Amount (Optional)
                    </label>
                    <input 
                        type="number" 
                        id="editWalletMinAmount" 
                        placeholder="e.g., 1000"
                        min="0"
                        step="100"
                        style="width: 100%; padding: 12px; border: 4px solid black; font-family: 'Space Grotesk', sans-serif; font-size: 14px; font-weight: 500;"
                    />
                    <p style="font-size: 12px; color: #666; margin-top: 8px;">
                        Only notify if trade amount is above this threshold (in USD)
                    </p>
                </div>

                <div style="margin-bottom: 24px;">
                    <label style="display: block; font-weight: 700; text-transform: uppercase; margin-bottom: 12px; font-size: 14px;">
                        Notification Channels
                    </label>
                    <div style="display: flex; gap: 12px; flex-wrap: wrap;">
                        <?php if ($telegram_connected): ?>
                        <label style="display: flex; align-items: center; gap: 8px; cursor: pointer; padding: 8px 16px; border: 4px solid black; background: white; font-weight: 700; font-size: 14px;">
                            <input type="checkbox" id="editNotifyTelegram" style="width: 20px; height: 20px;">
                            Telegram
                        </label>
                        <?php endif; ?>
                        <?php if ($has_real_email_or_google): ?>
                        <label style="display: flex; align-items: center; gap: 8px; cursor: pointer; padding: 8px 16px; border: 4px solid black; background: white; font-weight: 700; font-size: 14px;">
                            <input type="checkbox" id="editNotifyEmail" style="width: 20px; height: 20px;">
                            Email
                        </label>
                        <?php endif; ?>
                        <label style="display: flex; align-items: center; gap: 8px; cursor: not-allowed; padding: 8px 16px; border: 4px solid #ccc; background: #f5f5f5; font-weight: 700; font-size: 14px; opacity: 0.5;">
                            <input type="checkbox" disabled style="width: 20px; height: 20px;">
                            Discord (Soon)
                        </label>
                    </div>
                </div>

                <div style="display: flex; gap: 12px;">
                    <button onclick="closeEditWalletModal()" class="brutal-btn-outline" style="flex: 1;">
                        Cancel
                    </button>
                    <button onclick="saveWalletEdits()" class="brutal-btn" style="flex: 2;">
                        Save Changes
                    </button>
                </div>
            </div>
        </div>
    </div>
</body>
</html>