<?php
/**
 * LocalEvent Portal - Helper Functions & Notification Engine
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if (!defined('LOCAL_EVENT_OB')) {
    define('LOCAL_EVENT_OB', true);
    ob_start();
}

/**
 * Escape HTML output
 */
function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

/**
 * Redirect to a specific URL
 */
function redirect($url = 'index.php') {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header("Location: $url");
    exit;
}

/**
 * Flash message management
 */
function set_flash($type, $message) {
    $_SESSION['flash'] = [
        'type' => $type, // 'ok', 'err', 'info'
        'message' => $message
    ];
}

function get_flash() {
    if (isset($_SESSION['flash'])) {
        $flash = $_SESSION['flash'];
        unset($_SESSION['flash']);
        return $flash;
    }
    return null;
}

/**
 * Formatting Helpers
 */
function format_currency($amount) {
    $amount = (float)$amount;
    if ($amount <= 0) {
        return 'FREE';
    }
    return '₹' . number_format($amount, 0);
}

function format_date($date_str) {
    $time = strtotime($date_str);
    return $time ? date('D, M d, Y', $time) : $date_str;
}

function format_time($time_str) {
    $time = strtotime($time_str);
    return $time ? date('g:i A', $time) : $time_str;
}

/**
 * Generate secure random token
 */
function generate_token($len = 16) {
    return bin2hex(random_bytes($len));
}

/**
 * CSRF Token Helpers
 */
function get_csrf_token() {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_field() {
    return '<input type="hidden" name="csrf_token" value="' . e(get_csrf_token()) . '">';
}

function verify_csrf_token($token = null) {
    if (empty($_SESSION['csrf_token'])) {
        return false;
    }
    $candidate = $token;
    if ($candidate === null) {
        $candidate = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    }
    return is_string($candidate) && $candidate !== '' && hash_equals($_SESSION['csrf_token'], $candidate);
}

function require_valid_csrf($redirect_to = null, $json = false) {
    if (verify_csrf_token()) {
        return true;
    }
    if ($json) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'message' => 'Security token expired. Refresh the page and try again.']);
        exit;
    }
    set_flash('err', 'Security verification failed or session expired. Please try submitting again.');
    redirect($redirect_to ?: ($_SERVER['REQUEST_URI'] ?? 'index.php'));
}

/**
 * Handle secure image uploads (verifies extension, size, and actual image header)
 */
function handle_image_upload($file, $target_subfolder = 'uploads', &$error_msg = null) {
    if (!isset($file) || $file['error'] === UPLOAD_ERR_NO_FILE) {
        return null;
    }

    if ($file['error'] !== UPLOAD_ERR_OK) {
        $error_msg = "File upload failed with error code: " . $file['error'];
        return null;
    }

    // Maximum file size: 5MB
    if ($file['size'] > 5 * 1024 * 1024) {
        $error_msg = "Image size exceeds the 5MB limit.";
        return null;
    }

    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    $allowed_exts = ['jpg', 'jpeg', 'png', 'webp', 'gif'];

    if (!in_array($ext, $allowed_exts, true)) {
        $error_msg = "Invalid file type. Allowed: JPG, PNG, WEBP, GIF.";
        return null;
    }

    // Verify file content is a genuine image
    $imgInfo = @getimagesize($file['tmp_name']);
    $allowedTypes = [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF];
    if (defined('IMAGETYPE_WEBP')) {
        $allowedTypes[] = IMAGETYPE_WEBP;
    }
    if ($imgInfo === false || !in_array($imgInfo[2] ?? 0, $allowedTypes, true)) {
        $error_msg = "Uploaded file is not a valid image (JPG, PNG, WEBP, GIF).";
        return null;
    }

    $upload_dir = dirname(__DIR__) . '/' . trim($target_subfolder, '/');
    if (!is_dir($upload_dir)) {
        mkdir($upload_dir, 0755, true);
    }

    $new_filename = 'img_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
    $destination = $upload_dir . '/' . $new_filename;

    if (move_uploaded_file($file['tmp_name'], $destination)) {
        return $new_filename;
    } else {
        $error_msg = "Failed to save uploaded file.";
        return null;
    }
}

/**
 * Get comprehensive event stats
 */
function get_event_stats(PDO $db, $event_id) {
    $stmt = $db->prepare("
        SELECT 
            (SELECT COUNT(*) FROM registrations WHERE event_id = ? AND (status IS NULL OR status != 'cancelled')) AS registered_count,
            (SELECT COUNT(*) FROM registrations WHERE event_id = ? AND (status IS NULL OR status != 'cancelled') AND attendance = 1) AS attended_count,
            (SELECT AVG(rating) FROM feedback WHERE event_id = ?) AS avg_rating,
            (SELECT COUNT(*) FROM feedback WHERE event_id = ?) AS review_count
    ");
    $stmt->execute([$event_id, $event_id, $event_id, $event_id]);
    $stats = $stmt->fetch();
    
    $stats['registered_count'] = (int)($stats['registered_count'] ?? 0);
    $stats['attended_count'] = (int)($stats['attended_count'] ?? 0);
    $stats['avg_rating'] = $stats['avg_rating'] ? round((float)$stats['avg_rating'], 1) : 0;
    $stats['review_count'] = (int)($stats['review_count'] ?? 0);
    
    return $stats;
}

/**
 * Category styling badge
 */
function get_category_color($category) {
    $category = strtolower(trim((string)$category));
    return match($category) {
        'technology', 'tech' => '#2563eb',
        'arts', 'media' => '#ec4899',
        'sports', 'fitness' => '#10b981',
        'cultural' => '#f59e0b',
        'academic' => '#8b5cf6',
        default => '#6366f1'
    };
}

/**
 * -------------------------------------------------------------
 * Notifications Engine (Preference-Aware)
 * -------------------------------------------------------------
 */

function user_allows_notification(PDO $db, $user_id, $pref_type = 'system') {
    if ($pref_type === 'system') {
        return ['allowed' => true, 'channel' => 'in_app'];
    }
    $col_map = [
        'events' => 'notify_events',
        'clubs' => 'notify_clubs',
        'inquiries' => 'notify_inquiries',
        'reminders' => 'notify_reminders'
    ];
    $stmt = $db->prepare("SELECT notify_events, notify_clubs, notify_inquiries, notify_reminders, email_alerts FROM users WHERE id = ?");
    $stmt->execute([$user_id]);
    $prefs = $stmt->fetch();
    if (!$prefs) {
        return ['allowed' => true, 'channel' => 'in_app'];
    }
    $col = $col_map[$pref_type] ?? null;
    $allowed = $col ? ((int)($prefs[$col] ?? 1) === 1) : true;
    $channel = ((int)($prefs['email_alerts'] ?? 1) === 1) ? 'in_app+email' : 'in_app';
    return ['allowed' => $allowed, 'channel' => $channel];
}

function create_notification(PDO $db, $user_id, $title, $message, $link = '', $pref_type = 'system') {
    $check = user_allows_notification($db, $user_id, $pref_type);
    if (!$check['allowed']) {
        return false;
    }
    $stmt = $db->prepare("INSERT INTO notifications (user_id, title, message, link, channel, is_read) VALUES (?, ?, ?, ?, ?, 0)");
    $stmt->execute([$user_id, $title, $message, $link, $check['channel']]);

    if ($check['channel'] === 'in_app+email') {
        $uStmt = $db->prepare("SELECT email, phone FROM users WHERE id = ?");
        $uStmt->execute([$user_id]);
        $uInfo = $uStmt->fetch();
        if ($uInfo) {
            try {
                $logStmt = $db->prepare("INSERT INTO notification_logs (user_id, recipient_email, recipient_phone, delivery_type, subject, body, status) VALUES (?, ?, ?, ?, ?, ?, 'dispatched_demo')");
                if (!empty($uInfo['email'])) {
                    $logStmt->execute([$user_id, $uInfo['email'], '', 'email', $title, $message]);
                }
                if (!empty($uInfo['phone'])) {
                    $logStmt->execute([$user_id, '', $uInfo['phone'], 'sms', $title, $message]);
                }
            } catch (Exception $e) {}
        }
    }
    return true;
}

function get_pending_invitations_count(PDO $db, $user_id, $email = '') {
    if (!$user_id && $email === '') return 0;
    $stmt = $db->prepare("
        SELECT COUNT(*) FROM event_invitations
        WHERE rsvp_status = 'pending' AND (recipient_user_id = ? OR LOWER(recipient_email) = LOWER(?))
    ");
    $stmt->execute([(int)$user_id, (string)$email]);
    return (int)$stmt->fetchColumn();
}

function get_portal_setting(PDO $db, $key, $default = '') {
    $stmt = $db->prepare("SELECT setting_value FROM portal_settings WHERE setting_key = ?");
    $stmt->execute([$key]);
    $val = $stmt->fetchColumn();
    return ($val !== false && $val !== null && $val !== '') ? (string)$val : $default;
}

function is_valid_specific_email(PDO $db, $email, &$error_msg = null) {
    $email = trim((string)$email);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error_msg = 'Please enter a valid email address.';
        return false;
    }
    $parts = explode('@', $email);
    $domain = strtolower($parts[1] ?? '');
    if ($domain === '' || !str_contains($domain, '.') || strlen(substr($domain, strrpos($domain, '.') + 1)) < 2) {
        $error_msg = 'Please enter a complete, valid email domain.';
        return false;
    }
    $allowedDomain = strtolower(trim(get_portal_setting($db, 'allowed_email_domain', '')));
    if ($allowedDomain !== '') {
        $allowedClean = ltrim($allowedDomain, '@');
        if ($domain !== $allowedClean && !str_ends_with($domain, '.' . $allowedClean)) {
            $error_msg = 'Registration requires a specific institutional email (@' . $allowedClean . ').';
            return false;
        }
    }
    return true;
}

function get_portal_base_url() {
    $envBase = trim((string)(getenv('APP_BASE_URL') ?: ''));
    if ($envBase !== '') {
        return rtrim($envBase, '/');
    }
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || ((int)($_SERVER['SERVER_PORT'] ?? 80) === 443);
    $scheme = $isHttps ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost:8000';
    $scriptDir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/index.php'));
    $basePath = ($scriptDir === '/' || $scriptDir === '.' || $scriptDir === '\\') ? '' : rtrim($scriptDir, '/');
    return $scheme . '://' . $host . $basePath;
}

/**
 * Send email via configured SMTP (SSL/STARTTLS) or return local_demo fallback info
 */
function send_portal_email(PDO $db, $to_email, $subject, $body) {
    $smtpHost = trim(get_portal_setting($db, 'smtp_host', (string)(getenv('SMTP_HOST') ?: '')));
    $smtpPort = (int)get_portal_setting($db, 'smtp_port', (string)(getenv('SMTP_PORT') ?: '587'));
    $smtpUser = trim(get_portal_setting($db, 'smtp_user', (string)(getenv('SMTP_USER') ?: '')));
    $smtpPass = trim(get_portal_setting($db, 'smtp_pass', (string)(getenv('SMTP_PASS') ?: '')));
    $smtpFrom = trim(get_portal_setting($db, 'smtp_from', $smtpUser));

    if ($smtpHost === '' || $smtpUser === '' || $smtpPass === '') {
        return ['sent' => false, 'mode' => 'local_demo', 'error' => 'SMTP not configured'];
    }

    $transport = ($smtpPort === 465 ? 'ssl://' : 'tcp://') . $smtpHost . ':' . $smtpPort;
    $ctx = stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]]);
    $fp = @stream_socket_client($transport, $errno, $errstr, 10, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) {
        return ['sent' => false, 'mode' => 'smtp_error', 'error' => $errstr ?: 'Connection failed'];
    }

    $read = function () use ($fp) {
        $data = '';
        while ($line = fgets($fp, 515)) {
            $data .= $line;
            if (substr($line, 3, 1) === ' ') break;
        }
        return $data;
    };
    $cmd = function ($str, $expectPrefix = '2') use ($fp, $read) {
        fwrite($fp, $str . "\r\n");
        $resp = $read();
        return str_starts_with(trim($resp), $expectPrefix);
    };

    $greeting = $read();
    if (!str_starts_with($greeting, '220')) {
        fclose($fp);
        return ['sent' => false, 'mode' => 'smtp_error', 'error' => 'Invalid SMTP greeting'];
    }

    $ok = $cmd('EHLO localhost', '2');
    if ($ok && $smtpPort !== 465) {
        if ($cmd('STARTTLS', '2')) {
            @stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
            $ok = $cmd('EHLO localhost', '2');
        }
    }
    if ($ok) $ok = $cmd('AUTH LOGIN', '3');
    if ($ok) $ok = $cmd(base64_encode($smtpUser), '3');
    if ($ok) $ok = $cmd(base64_encode($smtpPass), '2');
    if ($ok) $ok = $cmd('MAIL FROM:<' . $smtpFrom . '>', '2');
    if ($ok) $ok = $cmd('RCPT TO:<' . $to_email . '>', '2');
    if ($ok) $ok = $cmd('DATA', '3');

    if ($ok) {
        $msgId = '<' . bin2hex(random_bytes(8)) . '@localevent.local>';
        $headers = "Date: " . date('r') . "\r\n"
            . "Message-ID: $msgId\r\n"
            . "From: LocalEvent Portal <$smtpFrom>\r\n"
            . "To: <$to_email>\r\n"
            . "Subject: =?UTF-8?B?" . base64_encode($subject) . "?=\r\n"
            . "MIME-Version: 1.0\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: 8bit\r\n\r\n";
        $safeBody = str_replace("\n.", "\n..", str_replace("\r\n", "\n", $body));
        $ok = $cmd($headers . str_replace("\n", "\r\n", $safeBody) . "\r\n.", '2');
    }

    @fwrite($fp, "QUIT\r\n");
    fclose($fp);

    return $ok
        ? ['sent' => true, 'mode' => 'smtp', 'error' => '']
        : ['sent' => false, 'mode' => 'smtp_error', 'error' => 'SMTP authentication or send failed'];
}

/**
 * Idempotent paid registration completion (shared by Razorpay verify & webhook)
 */
function complete_razorpay_registration(PDO $db, $event_id, $user_id, $amount, $payment_id, $order_id, $signature = '', $phone = '') {
    // Update order status
    $db->prepare("
        UPDATE payment_orders
        SET razorpay_payment_id = ?, status = 'paid'
        WHERE razorpay_order_id = ?
    ")->execute([$payment_id, $order_id]);

    // Return existing confirmed registration if already issued (idempotency)
    $chk = $db->prepare("SELECT id, qr_token, status FROM registrations WHERE event_id = ? AND user_id = ?");
    $chk->execute([$event_id, $user_id]);
    $existing = $chk->fetch();

    if ($existing && ($existing['status'] ?? 'confirmed') !== 'cancelled') {
        $db->prepare("
            UPDATE registrations
            SET amount = ?, payment_status = 'paid_razorpay', payment_method = 'Razorpay',
                transaction_id = ?, razorpay_order_id = ?, razorpay_payment_id = ?, razorpay_signature = ?
            WHERE id = ?
        ")->execute([$amount, $payment_id, $order_id, $payment_id, $signature, $existing['id']]);
        return $existing['qr_token'];
    }

    $qr_token = bin2hex(random_bytes(16));
    if ($existing && ($existing['status'] ?? '') === 'cancelled') {
        $db->prepare("
            UPDATE registrations
            SET amount = ?, payment_status = 'paid_razorpay', payment_method = 'Razorpay',
                attendee_phone = ?, transaction_id = ?, razorpay_order_id = ?, razorpay_payment_id = ?, razorpay_signature = ?,
                qr_token = ?, status = 'confirmed', attendance = 0, attended_at = NULL, created_at = CURRENT_TIMESTAMP
            WHERE id = ?
        ")->execute([$amount, $phone, $payment_id, $order_id, $payment_id, $signature, $qr_token, $existing['id']]);
    } else {
        $db->prepare("
            INSERT INTO registrations (event_id, user_id, amount, payment_status, payment_method, attendee_phone, transaction_id, razorpay_order_id, razorpay_payment_id, razorpay_signature, qr_token, status, attendance)
            VALUES (?, ?, ?, 'paid_razorpay', 'Razorpay', ?, ?, ?, ?, ?, ?, 'confirmed', 0)
        ")->execute([$event_id, $user_id, $amount, $phone, $payment_id, $order_id, $payment_id, $signature, $qr_token]);
    }

    $evTitle = (string)$db->query("SELECT title FROM events WHERE id = " . (int)$event_id)->fetchColumn();
    create_notification(
        $db,
        $user_id,
        'Payment Confirmed & QR Pass Ready: ' . $evTitle,
        'Real-time payment (' . $payment_id . ') succeeded. Your QR ticket pass has been generated.',
        'ticket.php?token=' . urlencode($qr_token),
        'events'
    );

    return $qr_token;
}

function notify_club_followers(PDO $db, $club_id, $title, $message, $link = '') {
    $stmt = $db->prepare("SELECT user_id FROM club_followers WHERE club_id = ?");
    $stmt->execute([$club_id]);
    $followers = $stmt->fetchAll(PDO::FETCH_COLUMN);

    $sent = 0;
    if ($followers) {
        foreach ($followers as $uid) {
            if (create_notification($db, $uid, $title, $message, $link, 'clubs')) {
                $sent++;
            }
        }
    }
    return $sent;
}

function notify_event_attendees(PDO $db, $event_id, $title, $message, $link = '', $pref_type = 'reminders') {
    $stmt = $db->prepare("SELECT DISTINCT user_id FROM registrations WHERE event_id = ? AND (status IS NULL OR status != 'cancelled')");
    $stmt->execute([$event_id]);
    $attendees = $stmt->fetchAll(PDO::FETCH_COLUMN);

    $sent = 0;
    foreach ($attendees as $uid) {
        if (create_notification($db, $uid, $title, $message, $link, $pref_type)) {
            $sent++;
        }
    }
    return $sent;
}

function get_unread_notifications_count(PDO $db, $user_id) {
    if (!$user_id) return 0;
    $stmt = $db->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0");
    $stmt->execute([$user_id]);
    return (int)$stmt->fetchColumn();
}

/**
 * -------------------------------------------------------------
 * Scheduling Conflict & Location Helpers
 * -------------------------------------------------------------
 */

function check_venue_conflict(PDO $db, $venue, $date, $time, $exclude_event_id = 0) {
    $venue_norm = strtolower(trim((string)$venue));
    if ($venue_norm === '' || trim((string)$date) === '') {
        return [];
    }
    $stmt = $db->prepare("
        SELECT e.id, e.title, e.date, e.time, e.venue, e.status, c.name AS club_name
        FROM events e
        JOIN clubs c ON c.id = e.club_id
        WHERE LOWER(TRIM(e.venue)) = ?
          AND e.date = ?
          AND e.status IN ('approved', 'pending')
          AND e.id != ?
        ORDER BY e.time ASC
    ");
    $stmt->execute([$venue_norm, trim((string)$date), (int)$exclude_event_id]);
    return $stmt->fetchAll();
}

function has_valid_coordinates($lat, $lng) {
    return is_numeric($lat) && is_numeric($lng)
        && (float)$lat >= -90 && (float)$lat <= 90
        && (float)$lng >= -180 && (float)$lng <= 180;
}

function get_map_url($lat, $lng, $venue = '') {
    if (has_valid_coordinates($lat, $lng)) {
        return 'https://www.openstreetmap.org/?mlat=' . rawurlencode((string)$lat) . '&mlon=' . rawurlencode((string)$lng) . '#map=17/' . rawurlencode((string)$lat) . '/' . rawurlencode((string)$lng);
    }
    return 'https://www.openstreetmap.org/search?query=' . rawurlencode((string)$venue);
}

/**
 * -------------------------------------------------------------
 * Club Helpers (Followers, Photos, Head Assignment)
 * -------------------------------------------------------------
 */

function get_club_follower_count(PDO $db, $club_id) {
    $stmt = $db->prepare("SELECT COUNT(*) FROM club_followers WHERE club_id = ?");
    $stmt->execute([$club_id]);
    return (int)$stmt->fetchColumn();
}

function is_following_club(PDO $db, $club_id, $user_id) {
    if (!$user_id) return false;
    $stmt = $db->prepare("SELECT id FROM club_followers WHERE club_id = ? AND user_id = ?");
    $stmt->execute([$club_id, $user_id]);
    return (bool)$stmt->fetch();
}

function get_club_photos(PDO $db, $club_id) {
    $stmt = $db->prepare("SELECT * FROM club_photos WHERE club_id = ? ORDER BY created_at DESC");
    $stmt->execute([$club_id]);
    return $stmt->fetchAll();
}

function get_user_assigned_club(PDO $db, $user_id) {
    $stmt = $db->prepare("SELECT * FROM clubs WHERE created_by = ? LIMIT 1");
    $stmt->execute([$user_id]);
    return $stmt->fetch();
}

/**
 * Return the safe relative uploads/ URL for an existing media file, or empty string if missing.
 */
function get_uploaded_media_url($filename) {
    $safe = basename(trim((string)$filename));
    if ($safe === '') {
        return '';
    }
    $fullPath = dirname(__DIR__) . '/uploads/' . $safe;
    return is_file($fullPath) ? ('uploads/' . $safe) : '';
}

/**
 * Return a consistent icon for each club/event category.
 */
function get_category_icon($category) {
    $map = [
        'technology' => '💻',
        'sports' => '⚽',
        'arts' => '🎨',
        'cultural' => '🎭',
        'academic' => '📚',
    ];
    return $map[strtolower(trim((string)$category))] ?? '✦';
}

/**
 * Return cover artwork URL for an event (uploaded banner preferred, category fallback otherwise).
 */
function get_event_cover_url(array $ev) {
    $uploaded = get_uploaded_media_url($ev['banner_image'] ?? '');
    if ($uploaded !== '') {
        return $uploaded;
    }
    $cat = strtolower(trim((string)($ev['club_category'] ?? '')));
    $map = [
        'technology' => 'assets/images/cat-technology.jpg',
        'sports' => 'assets/images/cat-sports.jpg',
        'cultural' => 'assets/images/cat-cultural.jpg',
        'arts' => 'assets/images/cat-arts.jpg',
    ];
    $candidate = $map[$cat] ?? 'assets/images/campus-hero.jpg';
    if (is_file(dirname(__DIR__) . '/' . $candidate)) {
        return $candidate;
    }
    return is_file(dirname(__DIR__) . '/assets/images/campus-hero.jpg') ? 'assets/images/campus-hero.jpg' : '';
}

/**
 * Format a compact human-readable relative time string for activity feeds.
 */
function time_ago_label($datetimeStr) {
    $ts = strtotime((string)$datetimeStr);
    if (!$ts) return 'Recently';
    $diff = max(0, time() - $ts);
    if ($diff < 60) return 'Just now';
    if ($diff < 3600) return floor($diff / 60) . 'm ago';
    if ($diff < 86400) return floor($diff / 3600) . 'h ago';
    if ($diff < 604800) return floor($diff / 86400) . 'd ago';
    return date('M d', $ts);
}

function promote_event_waitlist(PDO $db, $event_id) {
    $evStmt = $db->prepare("SELECT id, title, capacity, status FROM events WHERE id = ?");
    $evStmt->execute([(int)$event_id]);
    $ev = $evStmt->fetch();
    if (!$ev || $ev['status'] !== 'approved') {
        return 0;
    }
    $cntStmt = $db->prepare("SELECT COUNT(*) FROM registrations WHERE event_id = ? AND (status IS NULL OR status != 'cancelled')");
    $cntStmt->execute([(int)$event_id]);
    $attendees = (int)$cntStmt->fetchColumn();
    $openSeats = max(0, (int)$ev['capacity'] - $attendees);
    if ($openSeats <= 0) {
        return 0;
    }

    $wStmt = $db->prepare("
        SELECT w.id, w.user_id, u.name, u.email
        FROM event_waitlist w
        JOIN users u ON u.id = w.user_id
        WHERE w.event_id = ?
        ORDER BY w.created_at ASC
        LIMIT ?
    ");
    $wStmt->bindValue(1, (int)$event_id, PDO::PARAM_INT);
    $wStmt->bindValue(2, $openSeats, PDO::PARAM_INT);
    $wStmt->execute();
    $waiting = $wStmt->fetchAll();
    if (!$waiting) {
        return 0;
    }

    $del = $db->prepare("DELETE FROM event_waitlist WHERE id = ?");
    $notified = 0;
    foreach ($waiting as $w) {
        create_notification(
            $db,
            (int)$w['user_id'],
            'Spot Available: ' . $ev['title'],
            'A seat just opened up for "' . $ev['title'] . '"! Visit the event page to claim your spot now.',
            'event.php?id=' . (int)$event_id,
            'events'
        );
        send_portal_email(
            $db,
            $w['email'],
            'Spot Available: ' . $ev['title'],
            "Hello " . $w['name'] . ",\n\nGood news! A seat just opened up for \"" . $ev['title'] . "\".\nClaim your spot now: " . get_portal_base_url() . "/event.php?id=" . (int)$event_id
        );
        $del->execute([(int)$w['id']]);
        $notified++;
    }
    return $notified;
}

/**
 * Render a reusable event card for both Trending Events and Upcoming Events grids.
 */
function render_event_card(array $ev, $current_user, array $options = []) {
    $isFilterItem = !empty($options['filterable']);
    $trendingBadge = trim((string)($options['trending_badge'] ?? ''));

    $isPaid = (float)$ev['fee'] > 0;
    $feeDisplay = format_currency($ev['fee']);
    $capacity = max(1, (int)$ev['capacity']);
    $attendees = (int)$ev['attendee_count'];
    $pctFilled = min(100, round(($attendees / $capacity) * 100));
    $isSoldOut = ($attendees >= $capacity);
    $todayStr = date('Y-m-d');
    $isPast = (!empty($ev['date']) && $ev['date'] < $todayStr);
    $eventDate = strtotime($ev['date']);
    $dayNum = $eventDate ? date('d', $eventDate) : '--';
    $monthShort = $eventDate ? date('M', $eventDate) : '';
    $categoryColor = get_category_color($ev['club_category'] ?? 'General');
    $coverUrl = get_event_cover_url($ev);
    $avgRating = isset($ev['avg_rating']) && $ev['avg_rating'] !== null ? round((float)$ev['avg_rating'], 1) : 0;

    if ($isPast) {
        $statusLabel = 'Completed';
        $statusClass = 'status-past';
    } elseif ($isSoldOut) {
        $statusLabel = 'Sold Out';
        $statusClass = 'status-full';
    } elseif ($pctFilled >= 75) {
        $statusLabel = 'Filling Fast';
        $statusClass = 'status-fast';
    } else {
        $statusLabel = 'Registration Open';
        $statusClass = 'status-open';
    }

    $cardClasses = 'event-card' . ($isFilterItem ? ' event-card-item' : ' trending-card');
    ?>
    <article
        class="<?= $cardClasses ?>"
        data-title="<?= e($ev['title']) ?>"
        data-venue="<?= e($ev['venue']) ?>"
        data-club="<?= e($ev['club_name']) ?>"
        data-category="<?= e($ev['club_category']) ?>"
        data-fee="<?= e($ev['fee']) ?>"
        data-date="<?= e($ev['date']) ?>"
        data-attendees="<?= $attendees ?>"
    >
        <div class="event-card-media" data-category="<?= e($ev['club_category']) ?>">
            <?php if ($coverUrl !== ''): ?>
                <img src="<?= e($coverUrl) ?>" alt="<?= e($ev['title']) ?>" loading="lazy" decoding="async">
            <?php endif; ?>
            <div class="event-card-media-overlay"></div>

            <div class="event-date-badge">
                <span class="day"><?= $dayNum ?></span>
                <span class="month"><?= $monthShort ?></span>
            </div>

            <?php if ($trendingBadge !== ''): ?>
                <div class="event-trending-pill"><?= e($trendingBadge) ?></div>
            <?php else: ?>
                <div class="event-status-pill <?= $statusClass ?>"><?= $statusLabel ?></div>
            <?php endif; ?>

            <div class="event-card-badges">
                <span class="category-tag" style="background-color: <?= $categoryColor ?>"><?= get_category_icon($ev['club_category']) ?> <?= e($ev['club_category']) ?></span>
                <span class="price-tag <?= $isPaid ? 'paid' : 'free' ?>"><?= $feeDisplay ?></span>
            </div>
        </div>

        <div class="event-card-body">
            <div class="event-card-topline">
                <div class="event-club-name"><?= e($ev['club_name']) ?></div>
                <?php if ($avgRating > 0): ?>
                    <span class="event-rating-chip" title="Average student rating">★ <?= $avgRating ?></span>
                <?php endif; ?>
            </div>

            <h3 class="event-title"><?= e($ev['title']) ?></h3>
            <p class="event-desc"><?= e($ev['description']) ?></p>

            <div class="event-meta-info">
                <div class="meta-item">
                    <span>📍</span> <span><?= e($ev['venue']) ?></span>
                </div>
                <div class="meta-item">
                    <span>🕒</span> <span><?= format_time($ev['time']) ?> • <?= format_date($ev['date']) ?></span>
                </div>
            </div>

            <div class="capacity-bar-wrapper">
                <div class="capacity-text">
                    <span><?= $attendees ?> / <?= $capacity ?> spots filled</span>
                    <span class="reg-status-inline <?= $statusClass ?>"><?= $isSoldOut ? 'SOLD OUT' : ($capacity - $attendees) . ' left' ?></span>
                </div>
                <div class="capacity-bar">
                    <div class="capacity-bar-fill <?= $pctFilled > 90 ? 'full' : ($pctFilled > 70 ? 'warning' : '') ?>" style="width: <?= $pctFilled ?>%;"></div>
                </div>
            </div>

            <div class="event-card-actions">
                <a href="event.php?id=<?= (int)$ev['id'] ?>" class="btn btn-outline btn-sm">Details</a>

                <?php if ($isSoldOut): ?>
                    <button type="button" class="btn btn-secondary btn-sm" disabled>Sold Out</button>
                <?php elseif ($current_user): ?>
                    <?php if ($isPaid): ?>
                        <?php $qrPath = !empty($ev['payment_qr_image']) ? ('uploads/' . $ev['payment_qr_image']) : ''; ?>
                        <button type="button" onclick='openPaymentModal(<?= (int)$ev["id"] ?>, <?= json_encode($ev["title"], JSON_HEX_APOS | JSON_HEX_QUOT) ?>, <?= (float)$ev["fee"] ?>, <?= json_encode($qrPath, JSON_HEX_APOS | JSON_HEX_QUOT) ?>, <?= json_encode($ev["payment_upi_id"] ?? "", JSON_HEX_APOS | JSON_HEX_QUOT) ?>)' class="btn btn-primary btn-sm">
                            Book Ticket
                        </button>
                    <?php else: ?>
                        <form action="event.php" method="POST" style="margin: 0;">
                            <input type="hidden" name="action" value="register_event">
                            <input type="hidden" name="event_id" value="<?= (int)$ev['id'] ?>">
                            <button type="submit" class="btn btn-primary btn-sm full-width">Join Free</button>
                        </form>
                    <?php endif; ?>
                <?php else: ?>
                    <button type="button" onclick="openModal('authModal')" class="btn btn-primary btn-sm">
                        Sign in to Join
                    </button>
                <?php endif; ?>
            </div>
        </div>
    </article>
    <?php
}
