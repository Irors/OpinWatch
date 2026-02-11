<?php
// alert_modal.php - Universal modal component
// Include on any page: include 'alert_modal.php';

// Authorization check (optional)
$is_logged_in = isset($_SESSION['user']);
$user_id = $is_logged_in ? $_SESSION['user']['id'] : null;

// Check connections (if authorized)
$telegram_connected = false;
$has_real_email_or_google = false;

if ($is_logged_in) {
    try {
        $conn = getDBConnection();
        $stmt = $conn->prepare("SELECT telegram_id, google_id, email FROM users WHERE id = ?");
        $stmt->bind_param("i", $user_id);
        $stmt->execute();
        $result = $stmt->get_result();
        $user = $result->fetch_assoc();
        
        $telegram_connected = !empty($user['telegram_id']);
        $user_email = $user['email'] ?? '';
        $google_connected = !empty($user['google_id']);
        $email_connected = !empty($user_email);
        $has_real_email_or_google = $google_connected || ($email_connected && strpos($user_email, 'telegram_') !== 0);
        
        $stmt->close();
        $conn->close();
    } catch (Exception $e) {
        // Ignore errors
    }
}
?>

<!-- Styles for modal window -->
<style>
.alert-modal {
    display: none;
    position: fixed;
    top: 0;
    left: 0;
    right: 0;
    bottom: 0;
    z-index: 9999;
    background: rgba(0, 0, 0, 0.8);
    animation: fadeIn 0.2s ease-out;
}

.alert-modal.active {
    display: flex;
    align-items: center;
    justify-content: center;
}

.alert-modal-overlay {
    position: absolute;
    top: 0;
    left: 0;
    right: 0;
    bottom: 0;
}

.alert-modal-content {
    position: relative;
    background: white;
    border: 6px solid black;
    max-width: 600px;
    width: 90%;
    max-height: 90vh;
    overflow-y: auto;
    animation: slideUp 0.3s ease-out;
}

.alert-modal-header {
    padding: 24px;
    border-bottom: 4px solid black;
    display: flex;
    justify-content: space-between;
    align-items: center;
    background: white;
    position: sticky;
    top: 0;
    z-index: 10;
}

.alert-modal-title {
    font-family: 'Space Grotesk', sans-serif;
    font-size: 24px;
    font-weight: 700;
    text-transform: uppercase;
    margin: 0;
}

.alert-modal-close {
    background: none;
    border: none;
    font-size: 32px;
    cursor: pointer;
    padding: 0;
    width: 32px;
    height: 32px;
    display: flex;
    align-items: center;
    justify-content: center;
}

.alert-modal-body {
    padding: 24px;
}

.alert-option {
    border: 4px solid black;
    padding: 20px;
    margin-bottom: 16px;
    cursor: pointer;
    transition: all 0.2s;
    display: flex;
    justify-content: space-between;
    align-items: center;
}

.alert-option:hover {
    background: #f3f4f6;
    transform: translateX(4px);
}

.alert-option-content h3 {
    font-family: 'Space Grotesk', sans-serif;
    font-size: 18px;
    font-weight: 700;
    text-transform: uppercase;
    margin: 0 0 8px 0;
}

.alert-option-content p {
    margin: 0;
    color: #666;
    font-size: 14px;
}

@keyframes fadeIn {
    from { opacity: 0; }
    to { opacity: 1; }
}

@keyframes slideUp {
    from {
        opacity: 0;
        transform: translateY(20px);
    }
    to {
        opacity: 1;
        transform: translateY(0);
    }
}
</style>

<!-- Modal window -->
<div id="globalAlertModal" class="alert-modal">
    <div class="alert-modal-overlay" onclick="closeGlobalAlertModal()"></div>
    <div class="alert-modal-content">
        <div class="alert-modal-header">
            <h2 class="alert-modal-title" id="globalModalTitle">CHOOSE ALERT TYPE</h2>
            <button onclick="closeGlobalAlertModal()" class="alert-modal-close">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3">
                    <path d="M18 6L6 18M6 6l12 12"/>
                </svg>
            </button>
        </div>
        <div class="alert-modal-body" id="globalModalBody">
            <?php if (!$is_logged_in): ?>
                <!-- If not authorized - show message -->
                <div style="text-align: center; padding: 40px 20px;">
                    <h3 style="font-family: 'Space Grotesk', sans-serif; font-size: 24px; font-weight: 700; margin-bottom: 16px;">
                        Sign in to Create Alerts
                    </h3>
                    <p style="color: #666; margin-bottom: 24px;">
                        Create an account or sign in to start tracking markets and whales
                    </p>
                    <a href="/login" class="brutal-btn" style="display: inline-block; padding: 12px 32px; background: black; color: white; text-decoration: none; border: 4px solid black; font-weight: 700; text-transform: uppercase;">
                        Sign In
                    </a>
                </div>
            <?php else: ?>
                <!-- If authorized - show alert type selection -->
                <div id="globalStep1">
                    <div class="alert-option" onclick="redirectToTrackMarket()">
                        <div class="alert-option-content">
                            <h3>TRACK MARKET</h3>
                            <p>Get alerts when whales trade or prices move on specific markets</p>
                        </div>
                        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3">
                            <path d="M9 18l6-6-6-6"/>
                        </svg>
                    </div>
                    <div class="alert-option" onclick="redirectToTrackWallet()">
    <div class="alert-option-content">
        <h3>TRACK WALLET</h3>
        <p>Follow specific wallet addresses and get notified of their trades</p>
    </div>
    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3">
        <path d="M9 18l6-6-6-6"/>
    </svg>
</div>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>


// Добавьте эту функцию после redirectToTrackMarket:
function redirectToTrackWallet() {
    // Redirect to dashboard with wallet tracking modal
    window.location.href = '/dashboard?action=create_alert&type=wallet';
}
// Global functions for opening/closing modal window
function openGlobalAlertModal() {
    document.getElementById('globalAlertModal').classList.add('active');
    document.body.style.overflow = 'hidden';
}

function closeGlobalAlertModal() {
    document.getElementById('globalAlertModal').classList.remove('active');
    document.body.style.overflow = 'auto';
}

function redirectToTrackMarket() {
    // Redirect to dashboard with automatic modal window opening
    window.location.href = '/dashboard?action=create_alert&type=market';
}

// Close on Escape key
document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') {
        const modal = document.getElementById('globalAlertModal');
        if (modal && modal.classList.contains('active')) {
            closeGlobalAlertModal();
        }
    }
});

// Automatic opening if there's a parameter in URL
document.addEventListener('DOMContentLoaded', function() {
    const urlParams = new URLSearchParams(window.location.search);
    if (urlParams.get('action') === 'create_alert') {
        <?php if ($is_logged_in): ?>
            // If on dashboard - open full modal window
            if (typeof openAlertModal === 'function') {
                openAlertModal();
            }
        <?php endif; ?>
    }
});
</script>