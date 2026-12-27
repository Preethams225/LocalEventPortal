<?php
/**
 * LocalEvent Portal - Global Header & Navigation
 */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/auth.php';

$current_user = current_user();
$flash = get_flash();
$page_title = $page_title ?? 'LocalEvent — Campus & Community Event Portal';

// Calculate badges for logged-in user
$unreadNotifCount = 0;
$pendingApprovalsCount = 0;
$unreadMessagesCount = 0;

if ($current_user) {
    $unreadNotifCount = get_unread_notifications_count($db, $current_user['id']);
    
    // Unread messages count
    $stmtM = $db->prepare("SELECT COUNT(*) FROM messages WHERE receiver_id = ? AND is_read = 0");
    $stmtM->execute([$current_user['id']]);
    $unreadMessagesCount = (int)$stmtM->fetchColumn();

    if (has_role('admin')) {
        $pendingEventsCount = (int)$db->query("SELECT COUNT(*) FROM events WHERE status = 'pending'")->fetchColumn();
        $pendingStudentsCount = (int)$db->query("SELECT COUNT(*) FROM users WHERE role = 'user' AND approval_status = 'pending'")->fetchColumn();
        $pendingApprovalsCount = $pendingEventsCount + $pendingStudentsCount;
    }
    $pendingInvitesCount = get_pending_invitations_count($db, $current_user['id'], $current_user['email']);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= e(get_csrf_token()) ?>">
    <title><?= e($page_title) ?></title>
    <!-- PWA & Mobile App Settings -->
    <link rel="manifest" href="manifest.json">
    <meta name="theme-color" content="#2563eb">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="LocalEvent">
    <link rel="apple-touch-icon" href="assets/icons/icon-192.png">
    <!-- Fonts -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">
    <!-- Main Style -->
    <link rel="stylesheet" href="assets/style.css?v=14">
    <script>
    try {
        var savedTheme = localStorage.getItem('le_theme');
        if (savedTheme && savedTheme !== 'aurora') {
            document.documentElement.setAttribute('data-theme', savedTheme);
        }
    } catch (e) {}
    </script>
    <!-- QR Code Generator Lib -->
    <script src="assets/js/qrcode.min.js"></script>
    <!-- Register PWA Service Worker for Mobile App Installation -->
    <script>
    if ('serviceWorker' in navigator) {
        window.addEventListener('load', function() {
            navigator.serviceWorker.register('sw.js').catch(function() {});
        });
    }
    </script>
</head>
<body>

<?php $currentPage = basename($_SERVER['PHP_SELF'] ?? 'index.php'); ?>
<!-- Global Navbar -->
<nav class="navbar" aria-label="Primary Navigation">
    <a href="index.php" class="brand">
        <span class="brand-logo-icon">✦</span>
        <span>Local<span class="accent">Event</span></span>
    </a>

    <button type="button" id="mobileNavToggle" class="mobile-nav-toggle no-print" aria-label="Toggle navigation menu" aria-expanded="false" aria-controls="primaryNavLinks">
        <span></span><span></span><span></span>
    </button>

    <div class="navlinks" id="primaryNavLinks">
        <div class="theme-picker no-print" title="Switch Portal Color Theme">
            <button type="button" class="theme-dot active" data-theme-choice="aurora" onclick="setPortalTheme('aurora')" style="background: linear-gradient(135deg, #2563eb, #7c3aed);" aria-label="Royal Blue & Purple theme"></button>
            <button type="button" class="theme-dot" data-theme-choice="violet" onclick="setPortalTheme('violet')" style="background: linear-gradient(135deg, #7c3aed, #ec4899);" aria-label="Electric Violet theme"></button>
            <button type="button" class="theme-dot" data-theme-choice="emerald" onclick="setPortalTheme('emerald')" style="background: linear-gradient(135deg, #10b981, #0d9488);" aria-label="Emerald Mint theme"></button>
            <button type="button" class="theme-dot" data-theme-choice="sunset" onclick="setPortalTheme('sunset')" style="background: linear-gradient(135deg, #f97316, #e11d48);" aria-label="Sunset Coral theme"></button>
            <button type="button" class="theme-dot" data-theme-choice="ocean" onclick="setPortalTheme('ocean')" style="background: linear-gradient(135deg, #0ea5e9, #1d4ed8);" aria-label="Ocean Cyan theme"></button>
        </div>

        <?php if (!has_role(['organizer', 'admin'])): ?>
            <a href="index.php#trending" class="nav-scroll-link" data-nav-section="trending">Trending</a>
            <a href="index.php#events" class="nav-scroll-link" data-nav-section="events">Events</a>
            <a href="index.php#clubs" class="nav-scroll-link" data-nav-section="clubs">Clubs</a>
            <a href="index.php#how-it-works" class="nav-scroll-link" data-nav-section="how-it-works">How It Works</a>
            <a href="index.php#faq" class="nav-scroll-link" data-nav-section="faq">FAQ</a>
        <?php endif; ?>

        <?php if ($current_user): ?>
            <!-- Role-Specific Navigation Links -->
            <?php if (has_role('admin')): ?>
                <a href="dashboard.php" class="<?= $currentPage === 'dashboard.php' ? 'active' : '' ?>">
                    Admin Center 
                    <?php if ($pendingApprovalsCount > 0): ?>
                        <span class="role-pill admin" style="font-size: 10px;"><?= $pendingApprovalsCount ?> Pending</span>
                    <?php endif; ?>
                </a>
                <a href="analytics.php" class="<?= $currentPage === 'analytics.php' ? 'active' : '' ?>">Analytics</a>
            <?php elseif (has_role('organizer')): ?>
                <a href="dashboard.php" class="<?= $currentPage === 'dashboard.php' ? 'active' : '' ?>">My Club Workspace</a>
                <a href="dashboard.php#tabHostEvent" onclick="if(window.location.pathname.indexOf('dashboard.php')!==-1 && window.activateTab){window.activateTab('tabHostEvent');window.location.hash='tabHostEvent';document.getElementById('tabHostEvent')?.scrollIntoView({behavior:'smooth'});return false;}">+ Host Event</a>
                <a href="checkin.php" class="<?= $currentPage === 'checkin.php' ? 'active' : '' ?>">Check-in Desk</a>
                <a href="analytics.php" class="<?= $currentPage === 'analytics.php' ? 'active' : '' ?>">Analytics</a>
            <?php else: ?>
                <a href="dashboard.php" class="<?= $currentPage === 'dashboard.php' ? 'active' : '' ?>">My Tickets</a>
            <?php endif; ?>

            <!-- Messages Link -->
            <a href="messages.php" class="<?= $currentPage === 'messages.php' ? 'active' : '' ?>">
                Messages
                <?php if ($unreadMessagesCount > 0): ?>
                    <span class="role-pill organizer" style="font-size: 9px;"><?= $unreadMessagesCount ?></span>
                <?php endif; ?>
            </a>

            <!-- Invitations Link -->
            <a href="invitations.php" class="<?= $currentPage === 'invitations.php' ? 'active' : '' ?>">
                Invitations
                <?php if (!empty($pendingInvitesCount)): ?>
                    <span class="role-pill admin" style="font-size: 9px;"><?= $pendingInvitesCount ?></span>
                <?php endif; ?>
            </a>

            <!-- Notification Bell Icon -->
            <a href="notifications.php" title="Notifications" style="position: relative; display: inline-flex; align-items: center;">
                <span style="font-size: 16px;">🔔</span>
                <?php if ($unreadNotifCount > 0): ?>
                    <span style="position: absolute; top: -6px; right: -8px; background: var(--danger); color: #fff; font-size: 10px; font-weight: 800; border-radius: 99px; padding: 1px 5px; line-height: 1.2;">
                        <?= $unreadNotifCount ?>
                    </span>
                <?php endif; ?>
            </a>

            <!-- User Badge (links to Profile & Preferences) -->
            <a href="profile.php" class="user-badge" title="Edit Profile & Notification Preferences">
                <span><?= e($current_user['name']) ?></span>
                <span class="role-pill <?= e($current_user['role']) ?>"><?= e($current_user['role'] === 'organizer' ? 'Club Head' : $current_user['role']) ?></span>
            </a>

            <a href="index.php?action=logout" class="btn btn-outline btn-sm">Logout</a>
        <?php else: ?>
            <button type="button" onclick="openModal('authModal')" class="btn btn-outline btn-sm">Sign In</button>
            <button type="button" onclick="openModal('authModal'); switchAuthTab('registerTab')" class="btn btn-primary btn-sm">Register</button>
        <?php endif; ?>
    </div>
</nav>

<!-- Global Flash Alert Notifications -->
<?php if ($flash): ?>
    <div class="alert-container">
        <div class="alert <?= e($flash['type']) ?>">
            <span><?= e($flash['message']) ?></span>
        </div>
    </div>
<?php endif; ?>
