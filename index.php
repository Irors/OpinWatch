<?php
require_once 'telegram_auth_helpers.php';
require_once 'config.php';
session_start();

function getLatestFeedEvents() {
    $conn = getDBConnection();
    
    $stmt = $conn->prepare("
        SELECT event_type, title, volume, rules, created_at
        FROM live_feed
        ORDER BY created_at DESC
        LIMIT 3
    ");
    
    $stmt->execute();
    $result = $stmt->get_result();
    
    $events = [
        'whale' => null,
        'price' => null,
        'new_market' => null
    ];
    
    while ($row = $result->fetch_assoc()) {
        if ($row['event_type'] === 'WHALE ALERT' && !$events['whale']) {
            $events['whale'] = $row;
        } elseif ($row['event_type'] === 'PRICE ALERT' && !$events['price']) {
            $events['price'] = $row;
        } elseif ($row['event_type'] === 'NEW MARKET' && !$events['new_market']) {
            $events['new_market'] = $row;
        }
        
        if ($events['whale'] && $events['price'] && $events['new_market']) {
            break;
        }
    }
    
    $stmt->close();
    $conn->close();
    
    return $events;
}

function formatVolume($volume) {
    $clean_volume = preg_replace('/[^\d.]/', '', $volume);
    
    $number = floatval($clean_volume);
    
    if ($number >= 1000000) {
        return '$' . number_format($number / 1000000, 1) . 'M';
    } elseif ($number >= 1000) {
        return '$' . number_format($number / 1000, 1) . 'K';
    } else {
        return '$' . number_format($number, 0);
    }
}

function formatPrice($price) {
    return number_format(floatval($price), 3);
}

function parseWhaleAlert($rules) {
    $parts = explode('|', $rules);
    $market = '';
    $trade = '';
    
    if (count($parts) >= 2) {
        $market = trim(str_replace('Market:', '', $parts[0]));
        $trade = trim($parts[1]);
    }
    
    return ['market' => $market, 'trade' => $trade];
}

function parsePriceAlert($rules) {
    preg_match('/YES Price: ([\d.]+)/', $rules, $yes_match);
    preg_match('/NO Price: ([\d.]+)/', $rules, $no_match);
    
    $yes_price = $yes_match[1] ?? '0.00';
    $no_price = $no_match[1] ?? '0.00';
    
    $display_price = floatval($yes_price) > floatval($no_price) ? $yes_price : $no_price;
    $display_side = floatval($yes_price) > floatval($no_price) ? 'YES' : 'NO';
    
    return [
        'price' => $display_price,
        'side' => $display_side,
        'yes_price' => $yes_price,
        'no_price' => $no_price
    ];
}

function getTimeAgo($timestamp) {
    $time = strtotime($timestamp);
    $diff = time() - $time;
    
    if ($diff < 60) {
        return 'Just now';
    } elseif ($diff < 3600) {
        $mins = floor($diff / 60);
        return $mins . ' min' . ($mins > 1 ? 's' : '') . ' ago';
    } elseif ($diff < 86400) {
        $hours = floor($diff / 3600);
        return $hours . ' hour' . ($hours > 1 ? 's' : '') . ' ago';
    } else {
        $days = floor($diff / 86400);
        return $days . ' day' . ($days > 1 ? 's' : '') . ' ago';
    }
}

$feed_events = getLatestFeedEvents();

if (!isset($_SESSION['google_state'])) {
    $_SESSION['google_state'] = bin2hex(random_bytes(16));
}
$google_auth_url = getGoogleAuthUrl($_SESSION['google_state']);

if (!isset($_SESSION['discord_state'])) {
    $_SESSION['discord_state'] = bin2hex(random_bytes(16));
}
$discord_auth_url = getDiscordAuthUrl($_SESSION['discord_state']);

$isLoggedIn = isset($_SESSION['logged_in']) && $_SESSION['logged_in'] === true;

$telegram_auth_token_guest = null;
$telegram_deep_link_guest = null;

if (!$isLoggedIn) {
    $telegram_data = getTelegramAuthToken(0);
    $telegram_auth_token_guest = $telegram_data['token'];
    $telegram_deep_link_guest = $telegram_data['deep_link'];
    
    error_log("ðŸ”— Guest deep link generated: " . $telegram_deep_link_guest);
    error_log("ðŸ”‘ Guest token: " . substr($telegram_auth_token_guest, 0, 10) . "... (length: " . strlen($telegram_auth_token_guest) . ")");
}

include 'alert_modal_component.php';
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>OpinWatch - Smart Alerts for Opinion Markets</title>
    <link rel="icon" type="image/x-icon" href="favicon.ico">
<link rel="shortcut icon" href="favicon.ico">
    <meta name="description" content="Multi-channel notification system for Opinion markets. Track whales, prices, and new markets via Telegram, Discord, and Email.">
    
    <script src="https://cdn.tailwindcss.com"></script>
    <style>
        @import url('https://fonts.googleapis.com/css2?family=Space+Grotesk:wght@400;500;600;700&display=swap');
        
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }
        
        body { 
            font-family: 'Space Grotesk', sans-serif;
            background: #fff;
            overflow-x: hidden;
        }
        
        .grid-bg {
            background-image: 
                linear-gradient(rgba(0, 0, 0, 0.03) 1px, transparent 1px),
                linear-gradient(90deg, rgba(0, 0, 0, 0.03) 1px, transparent 1px);
            background-size: 40px 40px;
        }
        
        .brutal-shadow {
            box-shadow: 8px 8px 0 rgba(0, 0, 0, 1);
            transition: all 0.3s cubic-bezier(0.16, 1, 0.3, 1);
        }
        
        .brutal-shadow:hover {
            box-shadow: 12px 12px 0 rgba(0, 0, 0, 1);
            transform: translate(-2px, -2px);
        }

        .brutal-shadow-sm {
            box-shadow: 4px 4px 0 rgba(0, 0, 0, 1);
        }

        .brutal-shadow-sm:hover {
            box-shadow: 6px 6px 0 rgba(0, 0, 0, 1);
            transform: translate(-1px, -1px);
        }



        
        .modal-tabs {
            display: flex;
            gap: 0;
            border-bottom: 4px solid black;
            margin-bottom: 24px;
        }

        .modal-tab {
            flex: 1;
            padding: 16px;
            background: white;
            border: none;
            border-right: 2px solid black;
            font-family: 'Space Grotesk', sans-serif;
            font-weight: 700;
            text-transform: uppercase;
            cursor: pointer;
            transition: all 0.2s;
            font-size: 14px;
        }

        .modal-tab:last-child {
            border-right: none;
        }

        .modal-tab.active {
            background: black;
            color: white;
        }

        .tab-content {
            display: none;
        }

        .tab-content.active {
            display: block;
        }

        .divider {
            text-align: center;
            margin: 24px 0;
            font-weight: 700;
            text-transform: uppercase;
            font-size: 12px;
            color: #666;
        }

        .form-group {
            margin-bottom: 20px;
        }

        .form-group label {
            display: block;
            font-weight: 700;
            text-transform: uppercase;
            font-size: 12px;
            margin-bottom: 8px;
        }

        .form-group input {
            width: 100%;
            border: 4px solid black;
            padding: 12px 16px;
            font-family: 'Space Grotesk', sans-serif;
            font-size: 16px;
            font-weight: 500;
        }

        .form-group input:focus {
            outline: none;
            box-shadow: 4px 4px 0 rgba(0, 0, 0, 1);
        }

        .modal-footer {
            margin-top: 24px;
            text-align: center;
            font-size: 11px;
            font-weight: 600;
            text-transform: uppercase;
            color: #666;
        }

        .error-message {
            background: #fee;
            border: 2px solid #c00;
            padding: 12px;
            margin-bottom: 16px;
            font-weight: 600;
            font-size: 13px;
            color: #c00;
            text-align: center;
        }

        .success-message {
            background: #efe;
            border: 2px solid #0c0;
            padding: 12px;
            margin-bottom: 16px;
            font-weight: 600;
            font-size: 13px;
            color: #0a0;
            text-align: center;
        }
        



        .fade-in {
            animation: fadeIn 0.6s cubic-bezier(0.16, 1, 0.3, 1);
        }

        @keyframes fadeIn {
            from {
                opacity: 0;
                transform: translateY(20px);
            }
            to {
                opacity: 1;
                transform: translateY(0);
            }
        }
        
        .telegram-waiting-badge {
            background: #fef3c7;
            border: 2px solid #f59e0b;
            padding: 12px;
            border-radius: 6px;
            margin-bottom: 16px;
            animation: pulse 2s ease-in-out infinite;
        }
        
        @keyframes pulse {
            0%, 100% { opacity: 1; }
            50% { opacity: 0.7; }
        }
        
        .telegram-waiting-badge p {
            color: #92400e;
            font-weight: 600;
            font-size: 13px;
            margin-bottom: 4px;
        }
        
        .telegram-waiting-badge small {
            color: #78350f;
            font-size: 11px;
        }

        .mobile-menu {
            display: none;
            position: fixed;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            background: white;
            z-index: 999;
            padding: 80px 32px;
        }

        .mobile-menu.active {
            display: flex;
            flex-direction: column;
            gap: 32px;
        }

        .hamburger {
            display: none;
            flex-direction: column;
            gap: 6px;
            cursor: pointer;
        }

        .hamburger span {
            width: 30px;
            height: 4px;
            background: black;
            transition: all 0.3s;
        }

        @media (max-width: 768px) {
            .hamburger {
                display: flex;
            }
        }
        

        
        .modal {
            display: none;
            position: fixed;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            background: rgba(0, 0, 0, 0.8);
            z-index: 2000;
            align-items: center;
            justify-content: center;
            padding: 20px;
        }

        .modal.active {
            display: flex;
        }

        .modal-content {
            background: white;
            border: 4px solid black;
            box-shadow: 12px 12px 0 rgba(0, 0, 0, 1);
            max-width: 500px;
            width: 100%;
            max-height: 90vh;
            overflow-y: auto;
            position: relative;
        }

        .modal-header {
            background: black;
            color: white;
            padding: 20px 24px;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }

        .modal-header h2 {
            font-size: 20px;
            font-weight: 700;
            text-transform: uppercase;
            margin: 0;
        }

        .modal-close {
            background: none;
            border: none;
            color: white;
            font-size: 32px;
            cursor: pointer;
            padding: 0;
            width: 32px;
            height: 32px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: 700;
            line-height: 1;
        }

        .modal-close:hover {
            opacity: 0.7;
        }

        .modal-body {
            padding: 32px 24px;
        }

        .social-btn {
            width: 100%;
            background: white;
            color: black;
            border: 4px solid black;
            padding: 16px;
            font-family: 'Space Grotesk', sans-serif;
            font-size: 14px;
            font-weight: 700;
            text-transform: uppercase;
            cursor: pointer;
            margin-bottom: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 12px;
            transition: all 0.2s;
            text-decoration: none;
        }

        .social-btn:hover {
            background: black;
            color: white;
        }

        .social-btn .icon {
            font-size: 20px;
        }

        .telegram-btn {
            background: white !important;
        }

        .telegram-btn:hover {
            background: #0088cc !important;
            color: white !important;
        }

        .telegram-btn:hover svg {
            color: white !important;
        }

        .telegram-btn svg {
        color: black;
        transition: color 0.2s;
        }

    #userMenuBtn {
    position: relative;
}
    
.user-dropdown {
    position: absolute;
    top: 100%;
    left: 0;
    right: auto;
    background: white;
    border: 4px solid black;
    box-shadow: 8px 8px 0 rgba(0, 0, 0, 1);
    min-width: 250px;
    z-index: 9999;
    display: none;
}

        .user-dropdown.active {
            display: block !important;
        }

        .dropdown-item {
            display: flex !important;
            align-items: center !important;
            gap: 12px !important;
            padding: 16px 20px !important;
            border-bottom: 2px solid black !important;
            font-weight: 700 !important;
            text-transform: uppercase !important;
            font-size: 14px !important;
            color: black !important;
            text-decoration: none !important;
            transition: all 0.2s !important;
            cursor: pointer !important;
        }

        .dropdown-item:last-child {
            border-bottom: none !important;
        }

        .dropdown-item:hover {
            background: black !important;
            color: white !important;
        }

        .dropdown-item span:first-child {
            font-size: 18px !important;
        }

        .feed-item {
            border: 4px solid white;
            padding: 24px;
            margin-bottom: 16px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            transition: all 0.3s;
        }

        .feed-item:hover {
            transform: translateX(4px);
        }

        .feed-label {
            font-size: 10px;
            font-weight: 700;
            text-transform: uppercase;
            margin-bottom: 4px;
            letter-spacing: 1px;
        }

        .feed-value {
            font-size: 24px;
            font-weight: 700;
            margin-bottom: 8px;
        }

        .feed-market {
            font-size: 16px;
            font-weight: 500;
        }

        .feed-change {
            font-size: 24px;
            font-weight: 700;
            color: #0f0;
        }

        .feed-time {
            font-size: 12px;
            opacity: 0.7;
        }

        .feature-number {
            font-size: 64px;
            font-weight: 700;
            line-height: 1;
            margin-bottom: 16px;
        }

        .channel-icon {
    width: 92px;
    height: 92px;
    display: flex;
    align-items: center;
    justify-content: center;
}
.channel-icon img {
    max-width: 100%;
    max-height: 100%;
}

        .stat-box {
            border: 4px solid black;
            padding: 24px;
            text-align: center;
        }

        .stat-value {
            font-size: 48px;
            font-weight: 700;
            line-height: 1;
            margin-bottom: 8px;
        }

        .stat-label {
            font-size: 12px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 1px;
        }

        .benefit-icons {
            display: flex;
            justify-content: center;
            gap: 32px;
            flex-wrap: wrap;
            margin-top: 24px;
        }

        .benefit-item {
            display: flex;
            align-items: center;
            gap: 8px;
            font-weight: 700;
            text-transform: uppercase;
            font-size: 14px;
        }
    </style>
</head>
<body class="text-black">
    
    <div class="fixed inset-0 grid-bg opacity-50 pointer-events-none"></div>
    
    <header class="border-b-4 border-black bg-white relative z-50 sticky top-0">
        <div class="container mx-auto px-4 md:px-8 py-6 flex items-center justify-between">
            <div class="flex items-center gap-4">
                <div class="w-12 h-12 bg-black flex items-center justify-center">
                    <span class="text-white text-xl font-bold">OW</span>
                </div>
                <span class="text-xl md:text-2xl font-bold uppercase tracking-tight">OpinWatch</span>
            </div>
            
            <nav class="hidden md:flex items-center gap-8 lg:gap-12 text-sm font-bold uppercase">
                <a href="#demo" class="hover:underline" data-translate="nav_demo">Demo</a>
                <a href="#features" class="hover:underline" data-translate="nav_features">Features</a>
                <a href="#channels" class="hover:underline" data-translate="nav_channels">Channels</a>
                <a href="#start" class="hover:underline" data-translate="nav_start">Start</a>
            </nav>

            <div class="flex items-center gap-4">
               

<?php if ($isLoggedIn): ?>
    <div class="relative">
        <button id="userMenuBtn" class="bg-white text-black px-6 py-3 border-4 border-black brutal-shadow-sm font-bold uppercase tracking-wider hover:bg-black hover:text-white transition-all duration-300 flex items-center gap-2">
            <?php
$display_name = 'User';
if (isset($_SESSION['user']['auth_provider'])) {
    $provider = $_SESSION['user']['auth_provider'];
    if ($provider === 'telegram') {
        if (!empty($_SESSION['user']['telegram_username'])) {
            $display_name = '@' . $_SESSION['user']['telegram_username'];
        } elseif (!empty($_SESSION['user']['name'])) {
            $display_name = $_SESSION['user']['name'];
        }
    } elseif ($provider === 'google') {
        if (!empty($_SESSION['user']['name'])) {
            $display_name = $_SESSION['user']['name'];
        } else {
            $display_name = explode('@', $_SESSION['user']['email'])[0];
        }
    } else {
        $display_name = explode('@', $_SESSION['user']['email'])[0];
    }
}
if (strlen($display_name) > 15) {
    $display_name = substr($display_name, 0, 15) . '...';
}
?>
<span><?php echo htmlspecialchars(strtoupper($display_name)); ?></span>
            <span>▼</span>
        </button>
        <div id="userDropdown" class="user-dropdown">
            <a href="dashboard" class="dropdown-item">
                <span data-translate="user.profile">DASHBOARD</span>
            </a>
            <a href="logout" class="dropdown-item">
                <span data-translate="user.logout">LOGOUT</span>
            </a>
        </div>
    </div>
<?php else: ?>
    <button id="headerStartBtn" class="bg-black text-white px-6 py-3 border-4 border-black brutal-shadow-sm font-bold uppercase tracking-wider hover:bg-white hover:text-black transition-all duration-300">
        <span data-translate="nav_start">START</span>
    </button>
<?php endif; ?>
                <div class="hamburger md:hidden" id="hamburger">
                    <span></span>
                    <span></span>
                    <span></span>
                </div>
            </div>
        </div>
    </header>
    
    <div id="mobileMenu" class="mobile-menu">
        <a href="#features" class="text-3xl font-bold uppercase hover:underline" data-translate="nav_features">Features</a>
        <a href="#demo" class="text-3xl font-bold uppercase hover:underline" data-translate="nav_demo">Demo</a>
        <a href="#channels" class="text-3xl font-bold uppercase hover:underline" data-translate="nav_channels">Channels</a>
        <a href="#start" class="text-3xl font-bold uppercase hover:underline" data-translate="nav_start">Start</a>
        <button id="mobileStartBtn" class="bg-black text-white px-12 py-5 font-bold uppercase text-xl brutal-shadow mt-8" data-translate="cta_start">
            Create Alert
        </button>
    </div>

    <section class="container mx-auto px-4 md:px-8 py-16 md:py-32 relative z-10">
        <div class="max-w-6xl mx-auto">
            <div class="mb-8 md:mb-16 fade-in">
                <div class="inline-block border-4 border-black px-6 py-2 mb-8 font-bold uppercase text-sm" data-translate="hero_badge">
                    Real-time alerts
                </div>
            </div>
           
            <h1 class="text-6xl md:text-8xl lg:text-9xl font-bold leading-none mb-12 md:mb-16 uppercase fade-in stagger-1" data-translate="hero_title">
                Never<br>
                Miss<br>
                A Trade
            </h1>
           
            <div class="grid md:grid-cols-2 gap-8 md:gap-16 mb-16">
                <div class="fade-in stagger-2">
                    <p class="text-xl md:text-2xl font-medium leading-relaxed mb-8" data-translate="hero_subtitle">
                        Track prices, whales, and new markets on Opinion with instant notifications.
                    </p>
                    <button id="heroGetStartedBtn" class="bg-black text-white px-8 md:px-12 py-4 md:py-5 font-bold uppercase text-base md:text-lg brutal-shadow transition" data-translate="cta_get_started">
                        Create Alert
                    </button>
                </div>
                <div class="space-y-6 fade-in stagger-3">
                    <div class="border-4 border-black p-6 bg-white">
                        <div class="text-sm font-bold uppercase mb-2" data-translate="stat_users">Opinion Users</div>
                        <div class="text-5xl md:text-6xl font-bold">100K+</div>
                    </div>
                    <div class="border-4 border-black p-6 bg-white">
                        <div class="text-sm font-bold uppercase mb-2" data-translate="stat_volume">Opinion Weekly Volume</div>
                        <div class="text-5xl md:text-6xl font-bold">$500M+</div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <section id="demo" class="bg-black text-white py-16 md:py-32 relative z-10">
    <div class="container mx-auto px-4 md:px-8">
        <div class="max-w-4xl mx-auto">
            <div class="flex justify-between items-center mb-12">
                <h2 class="text-5xl md:text-7xl font-bold uppercase" data-translate="live_feed_title">Live Feed</h2>
                <div class="border-2 border-white px-4 py-2 text-sm font-bold uppercase flex items-center gap-2">
                    <span class="w-2 h-2 bg-green-400 rounded-full pulse"></span>
                    <span data-translate="live_feed_status">Online</span>
                </div>
            </div>

            <div class="space-y-6">
                <?php if ($feed_events['whale']): 
                    $whale_data = parseWhaleAlert($feed_events['whale']['rules']);
                ?>
                <div class="feed-item">
                    <div>
                        <div class="feed-label" data-translate="feed_whale">Whale Alert</div>
                        <div class="feed-value"><?php echo htmlspecialchars($whale_data['trade']); ?></div>
                        <div class="feed-market"><?php echo htmlspecialchars($whale_data['market']); ?></div>
                    </div>
                    <div class="text-right">
                        <div class="feed-time"><?php echo getTimeAgo($feed_events['whale']['created_at']); ?></div>
                    </div>
                </div>
                <?php else: ?>
                <div class="feed-item">
                    <div>
                        <div class="feed-label" data-translate="feed_whale">Whale Alert</div>
                        <div class="feed-value">No recent whale activity</div>
                        <div class="feed-market">-</div>
                    </div>
                    <div class="text-right">
                        <div class="feed-time">-</div>
                    </div>
                </div>
                <?php endif; ?>

                <?php if ($feed_events['price']): 
                    $price_data = parsePriceAlert($feed_events['price']['rules']);
                ?>
                <div class="feed-item">
                    <div>
                        <div class="feed-label" data-translate="feed_price">Price Alert</div>
                        <div class="feed-value"><?php echo formatPrice($price_data['price']); ?> (<?php echo htmlspecialchars($price_data['side']); ?>)</div>
                        <div class="feed-market"><?php echo htmlspecialchars($feed_events['price']['title']); ?></div>
                    </div>
                    <div class="text-right">
                        <div class="feed-time"><?php echo getTimeAgo($feed_events['price']['created_at']); ?></div>
                    </div>
                </div>
                <?php else: ?>
                <div class="feed-item">
                    <div>
                        <div class="feed-label" data-translate="feed_price">Price Alert</div>
                        <div class="feed-value">No recent price alerts</div>
                        <div class="feed-market">-</div>
                    </div>
                    <div class="text-right">
                        <div class="feed-time">-</div>
                    </div>
                </div>
                <?php endif; ?>

                <?php if ($feed_events['new_market']): ?>
                <div class="feed-item">
                    <div>
                        <div class="feed-label" data-translate="feed_new">New Market</div>
                        <div class="feed-value"><?php echo formatVolume($feed_events['new_market']['volume']); ?></div>
                        <div class="feed-market"><?php echo htmlspecialchars($feed_events['new_market']['title']); ?></div>
                    </div>
                    <div class="text-right">
                        <div class="feed-time"><?php echo getTimeAgo($feed_events['new_market']['created_at']); ?></div>
                    </div>
                </div>
                <?php else: ?>
                <div class="feed-item">
                    <div>
                        <div class="feed-label" data-translate="feed_new">New Market</div>
                        <div class="feed-value">No new markets</div>
                        <div class="feed-market">-</div>
                    </div>
                    <div class="text-right">
                        <div class="feed-time">-</div>
                    </div>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</section>

    <section id="features" class="container mx-auto px-4 md:px-8 py-16 md:py-32 relative z-10">
        <div class="max-w-6xl mx-auto">
            <h2 class="text-5xl md:text-7xl font-bold uppercase mb-16" data-translate="features_title">Features</h2>
            
            <div class="grid md:grid-cols-3 gap-8 mb-8">
                <div class="border-4 border-black p-8 bg-white brutal-shadow">
                    <div class="feature-number">01</div>
                    <h3 class="text-2xl font-bold uppercase mb-4" data-translate="feature_1_title">Whale Alerts</h3>
                    <p class="text-base mb-6" data-translate="feature_1_desc">Track large trades in real-time. Never miss smart money moves.</p>
                    <ul class="space-y-2 font-bold uppercase text-sm">
                        <li data-translate="feature_1_point_1">&gt; TRACK LARGE TRADES</li>
                        <li data-translate="feature_1_point_2">&gt; CUSTOM ALERT THRESHOLDS</li>
                        <li data-translate="feature_1_point_3">&gt; SMART MONEY MOVES</li>
                    </ul>
                </div>

                <div class="border-4 border-black p-8 bg-white brutal-shadow">
                    <div class="feature-number">02</div>
                    <h3 class="text-2xl font-bold uppercase mb-4" data-translate="feature_2_title">Price Alerts</h3>
                    <p class="text-base mb-6" data-translate="feature_2_desc">Set custom price targets. Get notified instantly.</p>
                    <ul class="space-y-2 font-bold uppercase text-sm">
                        <li data-translate="feature_2_point_1">&gt; ANY MARKET MONITORING</li>
                        <li data-translate="feature_2_point_2">&gt; FLEXIBLE PRICE TRIGGERS</li>
                        <li data-translate="feature_2_point_3">&gt; REAL-TIME ALERTS</li>
                    </ul>
                </div>

                <div class="border-4 border-black p-8 bg-white brutal-shadow">
                    <div class="feature-number">03</div>
                    <h3 class="text-2xl font-bold uppercase mb-4" data-translate="feature_3_title">New Markets</h3>
                    <p class="text-base mb-6" data-translate="feature_3_desc">Be first to know about new trading opportunities.</p>
                    <ul class="space-y-2 font-bold uppercase text-sm">
                        <li data-translate="feature_3_point_1">&gt; CATEGORY FILTER</li>
                        <li data-translate="feature_3_point_2">&gt; BE THE FIRST TO KNOW</li>
                        <li data-translate="feature_3_point_3">&gt; ACT ON FRESH OPPORTUNITIES</li>
                    </ul>
                </div>
            </div>

            <div class="grid md:grid-cols-1 gap-8 max-w-2xl mx-auto">
                <div class="border-4 border-black p-8 bg-white brutal-shadow">
                    <div class="feature-number">04</div>
                    <h3 class="text-2xl font-bold uppercase mb-4" data-translate="feature_5_title">Quick Trade</h3>
                    <p class="text-base mb-6" data-translate="feature_5_desc">Trade directly from notifications. One-click execution.</p>
                    <ul class="space-y-2 font-bold uppercase text-sm">
                        <li data-translate="feature_5_point_1">&gt; Instant buy/sell</li>
                        <li data-translate="feature_5_point_2">&gt; Custom amounts</li>
                        <li data-translate="feature_5_point_3">&gt; Confirm & execute</li>
                    </ul>
                </div>
            </div>
        </div>
    </section>

    <section id="channels" class="bg-black text-white py-16 md:py-32 relative z-10">
        <div class="container mx-auto px-4 md:px-8">
            <div class="max-w-6xl mx-auto">
                <h2 class="text-5xl md:text-7xl font-bold uppercase mb-8" data-translate="channels_title">Channels</h2>
                <p class="text-xl md:text-2xl mb-16" data-translate="channels_subtitle">Choose your preferred notification channel. Or use all three.</p>
                
                <div class="grid md:grid-cols-3 gap-8 mb-16">
<div class="border-4 border-white p-8">
    <div class="flex justify-center mb-4">
        <img src="./telegram-icon.png" alt="Telegram Icon" class="w-30 h-30">
    </div>
    <h3 class="text-2xl font-bold uppercase mb-4 text-center">TELEGRAM</h3>
    <p class="mb-6">Receive structured alerts, execute orders via inline interface, and manage your trades without switching windows.</p>
    <div class="border-t-2 border-white pt-4">
        <ul class="space-y-2 font-bold uppercase text-sm">
            <li>&gt; Personal Bot</li>
            <li>&gt; Fast Trading</li>
            <li>&gt; Detailed Signals</li>
        </ul>
    </div>
</div>

<div class="border-4 border-white p-8">
    <div class="flex justify-center mb-4">
        <img src="./discord-icon.png" alt="Discord Icon" class="w-30 h-30">
    </div>
    <h3 class="text-2xl font-bold uppercase mb-4 text-center">DISCORD</h3>
    <p class="mb-6">Turn your server into a trading analytics hub. Public alerts and targeted role-based notifications.</p>
    <div class="border-t-2 border-white pt-4">
        <ul class="space-y-2 font-bold uppercase text-sm">
            <li>&gt; Server Bot</li>
            <li>&gt; Structured information delivery</li>
            <li>&gt; Role mentions</li>
        </ul>
    </div>
</div>

<div class="border-4 border-white p-8">
    <div class="flex justify-center mb-4">
        <img src="./email-icon.png" alt="Email Icon" class="w-30 h-30">
    </div>
    <h3 class="text-2xl font-bold uppercase mb-4 text-center">EMAIL</h3>
    <p class="mb-6">Significant events only. Clean information. No noise.</p>
    <div class="border-t-2 border-white pt-4">
        <ul class="space-y-2 font-bold uppercase text-sm">
            <li>&gt; Important Alerts</li>
            <li>&gt; Clear Structure & Readability</li>
            <li>&gt; Subscription Management</li>
        </ul>
    </div>
</div>
                </div>
            </div>
        </div>
    </section>

    <section id="start" class="container mx-auto px-4 md:px-8 py-16 md:py-32 relative z-10">
        <div class="max-w-6xl mx-auto">
            <div class="grid grid-cols-2 md:grid-cols-4 gap-4 mb-16">
                <div class="stat-box bg-white">
                    <div class="stat-value">100K+</div>
                    <div class="stat-label" data-translate="stat_label_users">Users</div>
                </div>
                <div class="stat-box bg-white">
                    <div class="stat-value">$1.5B+</div>
                    <div class="stat-label" data-translate="stat_label_volume">Opinion Volume</div>
                </div>
                <div class="stat-box bg-white">
                    <div class="stat-value">&lt;5s</div>
                    <div class="stat-label" data-translate="stat_label_speed">Speed</div>
                </div>
                <div class="stat-box bg-white">
                    <div class="stat-value">24/7</div>
                    <div class="stat-label" data-translate="stat_label_active">Active</div>
                </div>
            </div>

            <div class="text-center">
                <h2 class="text-6xl md:text-8xl font-bold uppercase mb-8" data-translate="cta_title">
                    Start<br>Now
                </h2>
                <p class="text-xl md:text-2xl mb-12" data-translate="cta_subtitle">Get instant alerts on Opinion markets.</p>
                <button id="ctaGetStartedBtn" class="bg-black text-white px-12 py-5 font-bold uppercase text-lg brutal-shadow-sm mb-8" data-translate="cta_button">
                    Create Alert
                </button>

                
            </div>
        </div>
    </section>

    <footer class="border-t-4 border-black bg-white py-8">
        <div class="container mx-auto px-4 md:px-8">
            <div class="flex flex-col md:flex-row items-center justify-between gap-4">
                <div class="flex items-center gap-4">
                    <div class="w-10 h-10 bg-black flex items-center justify-center">
                        <span class="text-white text-lg font-bold">OW</span>
                    </div>
                    <span class="text-lg font-bold uppercase">OpinWatch</span>
                </div>
                <div class="text-sm font-bold uppercase">
                    <a href="https://twitter.com" target="_blank" class="hover:underline">X</a>
                </div>
                <div class="text-sm font-bold uppercase" data-translate="footer_tagline">
                    Built for Opinion
                </div>
            </div>
        </div>
    </footer>

    <div id="authModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h2 data-translate="modal_title">Get Started</h2>
                <button class="modal-close" id="modalClose">x</button>
            </div>
            <div class="modal-body">
                <div class="modal-tabs">
                    <button class="modal-tab active" data-tab="signup" id="signupTab">
                        <span data-translate="tab_signup">Sign Up</span>
                    </button>
                    <button class="modal-tab" data-tab="login" id="loginTab">
                        <span data-translate="tab_login">Login</span>
                    </button>
                </div>

                <div class="tab-content active" id="signupContent">
                    <a href="<?php echo htmlspecialchars($google_auth_url); ?>" class="social-btn">
                        <svg class="icon" width="20" height="20" viewBox="0 0 20 20">
                            <path fill="currentColor" d="M19.6 10.23c0-.82-.1-1.42-.25-2.05H10v3.72h5.5c-.15.96-.74 2.31-2.04 3.22v2.45h3.16c1.89-1.73 2.98-4.3 2.98-7.34z"/>
                            <path fill="currentColor" d="M13.46 15.13c-.83.59-1.96 1-3.46 1-2.64 0-4.88-1.74-5.68-4.15H1.07v2.52C2.72 17.75 6.09 20 10 20c2.7 0 4.96-.89 6.62-2.42l-3.16-2.45z"/>
                            <path fill="currentColor" d="M3.99 10c0-.69.12-1.35.32-1.97V5.51H1.07A9.973 9.973 0 000 10c0 1.61.39 3.14 1.07 4.49l3.24-2.52c-.2-.62-.32-1.28-.32-1.97z"/>
                            <path fill="currentColor" d="M10 3.88c1.88 0 3.13.81 3.85 1.48l2.84-2.76C14.96.99 12.7 0 10 0 6.09 0 2.72 2.25 1.07 5.51l3.24 2.52C5.12 5.62 7.36 3.88 10 3.88z"/>
                        </svg>
                        <span data-translate="social_google">Continue with Google</span>
                    </a>

                    <?php if ($telegram_deep_link_guest): ?>
                        <div id="telegram-auth-container-signup">
                            <a href="<?php echo htmlspecialchars($telegram_deep_link_guest); ?>" 
                               target="_blank"
                               id="telegramDeepLinkBtnSignup"
                               onclick="startTelegramGuestAuth('signup')"
                               class="social-btn telegram-btn">
                                <svg class="icon" width="20" height="20" viewBox="0 0 24 24" fill="currentColor">
                                    <path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm4.64 6.8c-.15 1.58-.8 5.42-1.13 7.19-.14.75-.42 1-.68 1.03-.58.05-1.02-.38-1.58-.75-.88-.58-1.38-.94-2.23-1.5-.99-.65-.35-1.01.22-1.59.15-.15 2.71-2.48 2.76-2.69a.2.2 0 00-.05-.18c-.06-.05-.14-.03-.21-.02-.09.02-1.49.95-4.22 2.79-.4.27-.76.41-1.08.4-.36-.01-1.04-.2-1.55-.37-.63-.2-1.12-.31-1.08-.66.02-.18.27-.36.74-.55 2.92-1.27 4.86-2.11 5.83-2.51 2.78-1.16 3.35-1.36 3.73-1.36.08 0 .27.02.39.12.1.08.13.19.14.27-.01.06.01.24 0 .38z"/>
                                </svg>
                                <span data-translate="social_telegram">Continue with Telegram</span>
                            </a>
                            
                            <div id="telegram-waiting-signup" class="telegram-waiting-badge" style="display: none;">
                                <p>Waiting for confirmation in Telegram...</p>
                                <small>Please open Telegram and confirm authorization</small>
                            </div>
                        </div>
                    <?php endif; ?>
                    
                    <a href="<?php echo htmlspecialchars($discord_auth_url); ?>" class="social-btn discord-btn">
                        <svg class="icon" width="20" height="20" viewBox="0 0 24 24" fill="currentColor">
                            <path d="M20.317 4.37a19.791 19.791 0 0 0-4.885-1.515.074.074 0 0 0-.079.037c-.21.375-.444.864-.608 1.25a18.27 18.27 0 0 0-5.487 0 12.64 12.64 0 0 0-.617-1.25.077.077 0 0 0-.079-.037A19.736 19.736 0 0 0 3.677 4.37a.07.07 0 0 0-.032.027C.533 9.046-.32 13.58.099 18.057a.082.082 0 0 0 .031.057 19.9 19.9 0 0 0 5.993 3.03.078.078 0 0 0 .084-.028c.462-.63.874-1.295 1.226-1.994a.076.076 0 0 0-.041-.106 13.107 13.107 0 0 1-1.872-.892.077.077 0 0 1-.008-.128 10.2 10.2 0 0 0 .372-.292.074.074 0 0 1 .077-.01c3.928 1.793 8.18 1.793 12.062 0a.074.074 0 0 1 .078.01c.12.098.246.198.373.292a.077.077 0 0 1-.006.127 12.299 12.299 0 0 1-1.873.892.077.077 0 0 0-.041.107c.36.698.772 1.362 1.225 1.993a.076.076 0 0 0 .084.028 19.839 19.839 0 0 0 6.002-3.03.077.077 0 0 0 .032-.054c.5-5.177-.838-9.674-3.549-13.66a.061.061 0 0 0-.031-.03zM8.02 15.33c-1.183 0-2.157-1.085-2.157-2.419 0-1.333.956-2.419 2.157-2.419 1.21 0 2.176 1.096 2.157 2.42 0 1.333-.956 2.418-2.157 2.418zm7.975 0c-1.183 0-2.157-1.085-2.157-2.419 0-1.333.955-2.419 2.157-2.419 1.21 0 2.176 1.096 2.157 2.42 0 1.333-.946 2.418-2.157 2.418z"/>
                        </svg>
                        <span data-translate="social_discord">Continue with Discord</span>
                    </a>
                    
                    <div class="divider" data-translate="divider_or">---- OR ----</div>

                    <form id="registerForm" method="POST">
                        <div class="form-group">
                            <label data-translate="label_name">Name (optional)</label>
                            <input type="text" name="name" placeholder="Your name">
                        </div>
                        <div class="form-group">
                            <label data-translate="label_email">Email</label>
                            <input type="email" name="email" required placeholder="you@example.com">
                        </div>
                        <div class="form-group">
                            <label data-translate="label_password">Password</label>
                            <input type="password" name="password" required placeholder="At least 6 characters" minlength="6">
                        </div>
                        <button type="submit" class="social-btn" style="margin-top: 12px;">
                            <span data-translate="btn_signup">Sign Up</span>
                        </button>
                    </form>
                </div>

                <div class="tab-content" id="loginContent">
                    <a href="<?php echo htmlspecialchars($google_auth_url); ?>" class="social-btn">
                        <svg class="icon" width="20" height="20" viewBox="0 0 20 20">
                            <path fill="currentColor" d="M19.6 10.23c0-.82-.1-1.42-.25-2.05H10v3.72h5.5c-.15.96-.74 2.31-2.04 3.22v2.45h3.16c1.89-1.73 2.98-4.3 2.98-7.34z"/>
                            <path fill="currentColor" d="M13.46 15.13c-.83.59-1.96 1-3.46 1-2.64 0-4.88-1.74-5.68-4.15H1.07v2.52C2.72 17.75 6.09 20 10 20c2.7 0 4.96-.89 6.62-2.42l-3.16-2.45z"/>
                            <path fill="currentColor" d="M3.99 10c0-.69.12-1.35.32-1.97V5.51H1.07A9.973 9.973 0 000 10c0 1.61.39 3.14 1.07 4.49l3.24-2.52c-.2-.62-.32-1.28-.32-1.97z"/>
                            <path fill="currentColor" d="M10 3.88c1.88 0 3.13.81 3.85 1.48l2.84-2.76C14.96.99 12.7 0 10 0 6.09 0 2.72 2.25 1.07 5.51l3.24 2.52C5.12 5.62 7.36 3.88 10 3.88z"/>
                        </svg>
                        <span data-translate="social_google">Continue with Google</span>
                    </a>

                    <?php if ($telegram_deep_link_guest): ?>
                        <div id="telegram-auth-container-login">
                            <a href="<?php echo htmlspecialchars($telegram_deep_link_guest); ?>" 
                               target="_blank"
                               id="telegramDeepLinkBtnLogin"
                               onclick="startTelegramGuestAuth('login')"
                               class="social-btn telegram-btn">
                                <svg class="icon" width="20" height="20" viewBox="0 0 24 24" fill="currentColor">
                                    <path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm4.64 6.8c-.15 1.58-.8 5.42-1.13 7.19-.14.75-.42 1-.68 1.03-.58.05-1.02-.38-1.58-.75-.88-.58-1.38-.94-2.23-1.5-.99-.65-.35-1.01.22-1.59.15-.15 2.71-2.48 2.76-2.69a.2.2 0 00-.05-.18c-.06-.05-.14-.03-.21-.02-.09.02-1.49.95-4.22 2.79-.4.27-.76.41-1.08.4-.36-.01-1.04-.2-1.55-.37-.63-.2-1.12-.31-1.08-.66.02-.18.27-.36.74-.55 2.92-1.27 4.86-2.11 5.83-2.51 2.78-1.16 3.35-1.36 3.73-1.36.08 0 .27.02.39.12.1.08.13.19.14.27-.01.06.01.24 0 .38z"/>
                                </svg>
                                <span data-translate="social_telegram">Continue with Telegram</span>
                            </a>
                            
                            <div id="telegram-waiting-login" class="telegram-waiting-badge" style="display: none;">
                                <p>Waiting for confirmation in Telegram...</p>
                                <small>Please open Telegram and confirm authorization</small>
                            </div>
                        </div>
                    <?php endif; ?>
                    
<a href="<?php echo htmlspecialchars($discord_auth_url); ?>" class="social-btn discord-btn">
                        <svg class="icon" width="20" height="20" viewBox="0 0 24 24" fill="currentColor">
                            <path d="M20.317 4.37a19.791 19.791 0 0 0-4.885-1.515.074.074 0 0 0-.079.037c-.21.375-.444.864-.608 1.25a18.27 18.27 0 0 0-5.487 0 12.64 12.64 0 0 0-.617-1.25.077.077 0 0 0-.079-.037A19.736 19.736 0 0 0 3.677 4.37a.07.07 0 0 0-.032.027C.533 9.046-.32 13.58.099 18.057a.082.082 0 0 0 .031.057 19.9 19.9 0 0 0 5.993 3.03.078.078 0 0 0 .084-.028c.462-.63.874-1.295 1.226-1.994a.076.076 0 0 0-.041-.106 13.107 13.107 0 0 1-1.872-.892.077.077 0 0 1-.008-.128 10.2 10.2 0 0 0 .372-.292.074.074 0 0 1 .077-.01c3.928 1.793 8.18 1.793 12.062 0a.074.074 0 0 1 .078.01c.12.098.246.198.373.292a.077.077 0 0 1-.006.127 12.299 12.299 0 0 1-1.873.892.077.077 0 0 0-.041.107c.36.698.772 1.362 1.225 1.993a.076.076 0 0 0 .084.028 19.839 19.839 0 0 0 6.002-3.03.077.077 0 0 0 .032-.054c.5-5.177-.838-9.674-3.549-13.66a.061.061 0 0 0-.031-.03zM8.02 15.33c-1.183 0-2.157-1.085-2.157-2.419 0-1.333.956-2.419 2.157-2.419 1.21 0 2.176 1.096 2.157 2.42 0 1.333-.956 2.418-2.157 2.418zm7.975 0c-1.183 0-2.157-1.085-2.157-2.419 0-1.333.955-2.419 2.157-2.419 1.21 0 2.176 1.096 2.157 2.42 0 1.333-.946 2.418-2.157 2.418z"/>
                        </svg>
                        <span data-translate="social_discord">Continue with Discord</span>
                    </a>
                    
                    <div class="divider" data-translate="divider_or">---- OR ----</div>

                    <form id="loginForm" method="POST">
                        <div class="form-group">
                            <label data-translate="label_email">Email</label>
                            <input type="email" name="email" required placeholder="you@example.com">
                        </div>
                        <div class="form-group">
                            <label data-translate="label_password">Password</label>
                            <input type="password" name="password" required placeholder="Your password">
                        </div>
                        <button type="submit" class="social-btn" style="margin-top: 12px;">
                            <span data-translate="btn_login">Login</span>
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <div id="alertTypeModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h2 data-translate="alert.type.title">CHOOSE ALERT TYPE</h2>
                <button class="modal-close" id="alertTypeModalClose">Ã—</button>
            </div>
            <div class="modal-body">
                <div class="space-y-4">
                    <button id="trackMarketOption" class="w-full border-4 border-black p-6 text-left hover:bg-black hover:text-white transition-all">
                        <div class="text-2xl font-bold uppercase mb-2" data-translate="alert.type.market">TRACK MARKET</div>
                        <p data-translate="alert.type.market.desc">Get alerts when whales trade or prices move on specific markets</p>
                    </button>
                    <button id="trackWalletOption" class="w-full border-4 border-black p-6 text-left hover:bg-black hover:text-white transition-all">
                        <div class="text-2xl font-bold uppercase mb-2" data-translate="alert.type.wallet">TRACK WALLET</div>
                        <p data-translate="alert.type.wallet.desc">Follow specific wallet addresses and get notified of their trades</p>
                    </button>
                </div>
            </div>
        </div>
    </div>

    <script>
    window.IS_LOGGED_IN = <?= $isLoggedIn ? 'true' : 'false' ?>;
    </script>

    <script>
    
    
    let telegramGuestAuthInterval = null;
    let currentAuthTab = null;
    
    function startTelegramGuestAuth(tab) {
        currentAuthTab = tab;
        
        const waitingEl = document.getElementById(`telegram-waiting-${tab}`);
        if (waitingEl) {
            waitingEl.style.display = 'block';
        }
        
        const btnEl = document.getElementById(`telegramDeepLinkBtn${tab === 'signup' ? 'Signup' : 'Login'}`);
        if (btnEl) {
            btnEl.style.display = 'none';
        }
        
        if (telegramGuestAuthInterval) {
            clearInterval(telegramGuestAuthInterval);
        }
        telegramGuestAuthInterval = setInterval(checkTelegramGuestAuth, 2000);
        
        setTimeout(() => {
            if (telegramGuestAuthInterval) {
                clearInterval(telegramGuestAuthInterval);
                resetTelegramAuthUI(tab);
                alert('Authorization timeout. Please try again.');
            }
        }, 600000);
    }
    
    async function checkTelegramGuestAuth() {
        try {
            const response = await fetch('/check_telegram_guest_auth');
            const data = await response.json();
            
            if (data.success && data.logged_in) {
                clearInterval(telegramGuestAuthInterval);
                
                if (data.message) {
                    alert(data.message);
                }
                
                window.location.href = data.redirect || '/dashboard';
            }
        } catch (error) {
            console.error('Check telegram guest auth error:', error);
        }
    }
    
    function resetTelegramAuthUI(tab) {
        const waitingEl = document.getElementById(`telegram-waiting-${tab}`);
        if (waitingEl) {
            waitingEl.style.display = 'none';
        }
        
        const btnEl = document.getElementById(`telegramDeepLinkBtn${tab === 'signup' ? 'Signup' : 'Login'}`);
        if (btnEl) {
            btnEl.style.display = 'flex';
        }
    }
    
    const translations = {
        en: {
            nav_features: "Features",
            nav_demo: "Demo",
            nav_channels: "Channels",
            nav_start: "Start",
            social_telegram: "Continue with Telegram",
            tab_signup: "Sign Up",
            tab_login: "Login",
            label_email: "Email",
            label_password: "Password",
            btn_signup: "Sign Up",
            btn_login: "Login",
            footer_terms: "By signing up you agree to Terms & Privacy",
            cta_start: "Create Alert",
            label_name: "Name (optional)",
            divider_or: "---- OR ----",
            hero_badge: "Real-time alerts",
            hero_title: "Never<br>Miss<br>A Trade",
            hero_subtitle: "Track prices, whales, and new markets on Opinion with instant notifications.",
            cta_get_started: "Create Alert",
            stat_users: "Opinion Users",
            stat_volume: "Opinion Weekly Volume",
            live_feed_title: "Live Feed",
            live_feed_status: "Online",
            feed_whale: "Whale Alert",
            feed_price: "Price Alert",
            feed_new: "New Market",
            feed_market_1: "Bitcoin $100k by EOY?",
            feed_market_2: "Trump wins 2024",
            feed_market_3: "AI hits AGI in 2025",
            feed_time_1: "5 mins ago",
            feed_time_2: "12 mins ago",
            features_title: "Features",
            feature_1_title: "Whale Alerts",
            feature_1_desc: "Track large trades in real-time. Never miss smart money moves.",
            feature_1_point_1: "> TRACK LARGE TRADES",
            feature_1_point_2: "> CUSTOM ALERT THRESHOLDS",
            feature_1_point_3: "> SMART MONEY MOVES",
            feature_2_title: "Price Alerts",
            feature_2_desc: "Set custom price targets. Get notified instantly.",
            feature_2_point_1: "> ANY MARKET MONITORING",
            feature_2_point_2: "> FLEXIBLE PRICE TRIGGERS",
            feature_2_point_3: "> REAL-TIME ALERTS",
            feature_3_title: "New Markets",
            feature_3_desc: "Be first to know about new trading opportunities.",
            feature_3_point_1: "> CATEGORY FILTER",
            feature_3_point_2: "> BE THE FIRST TO KNOW",
            feature_3_point_3: "> ACT ON FRESH OPPORTUNITIES",
            feature_4_title: "Portfolio Track",
            feature_4_desc: "Monitor your positions. Track P&L in real-time.",
            feature_4_point_1: "> Live P&L",
            feature_4_point_2: "> Target alerts",
            feature_4_point_3: "> Position manage",
            feature_5_title: "Quick Trade",
            feature_5_desc: "Trade directly from notifications. One-click execution.",
            feature_5_point_1: "> Instant buy/sell",
            feature_5_point_2: "> Custom amounts",
            feature_5_point_3: "> Confirm & execute",
            channels_title: "Channels",
            channels_subtitle: "Choose your preferred notification channel. Or use all three.",
            channel_telegram_title: "Telegram",
            channel_telegram_desc: "Receive structured alerts, execute orders via inline interface, and manage your trades without switching windows.",
            channel_telegram_1: "> Personal Bot",
            channel_telegram_2: "> Fast Trading",
            channel_telegram_3: "> Detailed Signals",
            channel_discord_title: "Discord",
            channel_discord_desc: "Turn your server into a trading analytics hub. Public alerts and targeted role-based notifications.",
            channel_discord_1: "> Server Bot",
            channel_discord_2: "> Rich Embeds",
            channel_discord_3: "> Webhooks",
            channel_discord_4: "> Role Alerts",
            channel_email_title: "Email",
            channel_email_desc: "Significant events only. Clean information. No noise.",
            channel_email_1: "> Daily Digest",
            channel_email_2: "> HTML Format",
            channel_email_3: "> Charts Included",
            channel_email_4: "> Unsubscribe Control",
            stat_label_users: "Users",
            stat_label_volume: "Opinion Volume",
            stat_label_speed: "Speed",
            stat_label_active: "Active",
            cta_title: "Start<br>Now",
            cta_subtitle: "Get instant alerts on Opinion markets.",
            cta_button: "Create Alert",
            benefit_1: "Multi-Channel",
            benefit_2: "Real-Time Alerts",
            benefit_3: "Quick Trading",
            footer_tagline: "Built for Opinion",
            modal_title: "Get Started",
            social_google: "Continue with Google",
            'user.profile': 'Dashboard',
            'user.settings': 'SETTINGS',
            'user.logout': 'LOGOUT',
            'alert.type.title': 'CHOOSE ALERT TYPE',
            'alert.type.market': 'TRACK MARKET',
            'alert.type.market.desc': 'Get alerts when whales trade or prices move on specific markets',
            'alert.type.wallet': 'TRACK WALLET',
            'alert.type.wallet.desc': 'Follow specific wallet addresses and get notified of their trades',
        },
    };


    function openModal(modalId) {
        const modal = document.getElementById(modalId);
        if (modal) {
            modal.classList.add('active');
            document.body.style.overflow = 'hidden';
        }
    }

    function closeModal(modalId) {
        const modal = document.getElementById(modalId);
        if (modal) {
            modal.classList.remove('active');
            document.body.style.overflow = 'auto';
        }
    }

    function handleCreateAlertClick() {
        if (window.IS_LOGGED_IN) {
            openGlobalAlertModal();
        } else {
            openModal('authModal');
        }
    }


    function showMessage(formId, message, isError = true) {
    const form = document.getElementById(formId);
    const existingMsg = form.querySelector('.error-message, .success-message');
    if (existingMsg) existingMsg.remove();
    
    const msgDiv = document.createElement('div');
    msgDiv.className = isError ? 'error-message' : 'success-message';
    msgDiv.textContent = message;
    form.insertBefore(msgDiv, form.firstChild);
}

    document.addEventListener('DOMContentLoaded', () => {

        const hamburger = document.getElementById('hamburger');
        const mobileMenu = document.getElementById('mobileMenu');
        
        if (hamburger && mobileMenu) {
            hamburger.addEventListener('click', () => {
                mobileMenu.classList.toggle('active');
                hamburger.classList.toggle('active');
            });
            
            document.querySelectorAll('#mobileMenu a').forEach(link => {
                link.addEventListener('click', () => {
                    mobileMenu.classList.remove('active');
                    hamburger.classList.remove('active');
                });
            });
        }
        
        const heroBtn = document.getElementById('heroGetStartedBtn');
        const ctaBtn = document.getElementById('ctaGetStartedBtn');
        const headerBtn = document.getElementById('headerStartBtn');
        const mobileBtn = document.getElementById('mobileStartBtn');
        
        if (heroBtn) heroBtn.addEventListener('click', handleCreateAlertClick);
        if (ctaBtn) ctaBtn.addEventListener('click', handleCreateAlertClick);
        if (headerBtn) headerBtn.addEventListener('click', () => openModal('authModal'));
        if (mobileBtn) mobileBtn.addEventListener('click', handleCreateAlertClick);
        
        const modalClose = document.getElementById('modalClose');
        if (modalClose) {
            modalClose.addEventListener('click', () => closeModal('authModal'));
        }
        
        const authModal = document.getElementById('authModal');
        if (authModal) {
            authModal.addEventListener('click', function(e) {
                if (e.target === authModal) {
                    closeModal('authModal');
                }
            });
        }
        
        const alertTypeModalClose = document.getElementById('alertTypeModalClose');
        if (alertTypeModalClose) {
            alertTypeModalClose.addEventListener('click', () => closeModal('alertTypeModal'));
        }
        
        const alertTypeModal = document.getElementById('alertTypeModal');
        if (alertTypeModal) {
            alertTypeModal.addEventListener('click', function(e) {
                if (e.target === alertTypeModal) {
                    closeModal('alertTypeModal');
                }
            });
        }
        
        const trackMarketOption = document.getElementById('trackMarketOption');
        const trackWalletOption = document.getElementById('trackWalletOption');
        
        if (trackMarketOption) {
            trackMarketOption.addEventListener('click', function() {
                closeModal('alertTypeModal');
                alert(
                      'Market tracking feature - Coming soon!');
            });
        }
        
        if (trackWalletOption) {
    trackWalletOption.addEventListener('click', function() {
        closeModal('alertTypeModal');
        // Redirect to dashboard with wallet tracking action
        window.location.href = '/dashboard?action=create_alert&type=wallet';
    });
}
        
        const userMenuBtn = document.getElementById('userMenuBtn');
        const userDropdown = document.getElementById('userDropdown');
        
        if (userMenuBtn && userDropdown) {
            userMenuBtn.addEventListener('click', (e) => {
                e.stopPropagation();
                userDropdown.classList.toggle('active');
            });
            
            document.addEventListener('click', () => {
                if (userDropdown) userDropdown.classList.remove('active');
            });
            
            userDropdown.addEventListener('click', (e) => {
                e.stopPropagation();
            });
        }
        
        const signupTab = document.getElementById('signupTab');
        const loginTab = document.getElementById('loginTab');
        const signupContent = document.getElementById('signupContent');
        const loginContent = document.getElementById('loginContent');

        if (signupTab && loginTab) {
            signupTab.addEventListener('click', () => {
                signupTab.classList.add('active');
                loginTab.classList.remove('active');
                signupContent.classList.add('active');
                loginContent.classList.remove('active');
            });

            loginTab.addEventListener('click', () => {
                loginTab.classList.add('active');
                signupTab.classList.remove('active');
                loginContent.classList.add('active');
                signupContent.classList.remove('active');
            });
        }

const registerForm = document.getElementById('registerForm');
if (registerForm) {
    registerForm.addEventListener('submit', async (e) => {
        e.preventDefault();
        
        const formData = new FormData(registerForm);
        const submitBtn = registerForm.querySelector('button[type="submit"]');
        submitBtn.disabled = true;
        submitBtn.textContent = 'Creating account...';
        
        try {
            const response = await fetch('/register', {
                method: 'POST',
                body: formData
            });
            
            const responseText = await response.text();
            
            let data;
            try {
                data = JSON.parse(responseText);
            } catch (jsonError) {
                throw new Error('Invalid server response');
            }
            
            if (data.success) {
                showMessage('registerForm', data.message, false);
                setTimeout(() => {
                    window.location.href = data.redirect || '/dashboard';
                }, 1000);
            } else {
                showMessage('registerForm', data.message, true);
                submitBtn.disabled = false;
                submitBtn.textContent = 'Sign Up';
            }
        } catch (error) {
            showMessage('registerForm', 'Network error. Please try again.', true);
            submitBtn.disabled = false;
            submitBtn.textContent = 'Sign Up';
        }
    });
}

        const loginForm = document.getElementById('loginForm');
if (loginForm) {
    loginForm.addEventListener('submit', async (e) => {
        e.preventDefault();
        
        const formData = new FormData(loginForm);
        const submitBtn = loginForm.querySelector('button[type="submit"]');
        submitBtn.disabled = true;
        submitBtn.textContent = 'Logging in...';
        
        try {
            const response = await fetch('/login', {
                method: 'POST',
                body: formData
            });
            
            const responseText = await response.text();
            
            let data;
            try {
                data = JSON.parse(responseText);
            } catch (jsonError) {
                throw new Error('Invalid server response');
            }
            
            if (data.success) {
                showMessage('loginForm', data.message, false);
                setTimeout(() => {
                    window.location.href = data.redirect || '/dashboard';
                }, 1000);
            } else {
                showMessage('loginForm', data.message, true);
                submitBtn.disabled = false;
                submitBtn.textContent = 'Login';
            }
        } catch (error) {
            showMessage('loginForm', 'Network error. Please try again.', true);
            submitBtn.disabled = false;
            submitBtn.textContent = 'Login';
        }
    });
}
        
        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') {
                closeModal('authModal');
                closeModal('alertTypeModal');
            }
        });
        
        document.querySelectorAll('a[href^="#"]').forEach(anchor => {
            anchor.addEventListener('click', function (e) {
                const target = document.querySelector(this.getAttribute('href'));
                if (target) {
                    e.preventDefault();
                    target.scrollIntoView({
                        behavior: 'smooth',
                        block: 'start'
                    });
                }
            });
        });
        
    });
    </script>

</body>
</html>