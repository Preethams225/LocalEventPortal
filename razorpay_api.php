<?php
/**
 * LocalEvent Portal - Real-Time Razorpay Payment Gateway API
 * Actions: create_order, verify_payment
 */

require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/auth.php';

header('Content-Type: application/json; charset=utf-8');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'message' => 'Method not allowed']);
    exit;
}

if (!is_logged_in()) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'message' => 'Please sign in to complete payment.']);
    exit;
}

require_valid_csrf(null, true);

$user = current_user();
$raw = file_get_contents('php://input');
$payload = json_decode($raw ?: '{}', true);
$action = $payload['action'] ?? ($_POST['action'] ?? '');

$keyId = trim(get_portal_setting($db, 'razorpay_key_id', (string)(getenv('RAZORPAY_KEY_ID') ?: '')));
$keySecret = trim(get_portal_setting($db, 'razorpay_key_secret', (string)(getenv('RAZORPAY_KEY_SECRET') ?: '')));

if ($keyId === '' || $keySecret === '') {
    echo json_encode([
        'ok' => false,
        'message' => 'Razorpay API keys are not configured yet. Ask the Campus Admin to enter Razorpay Key ID & Secret under Admin Center → Payments & Checkout Log.'
    ]);
    exit;
}

if ($action === 'create_order') {
    $event_id = (int)($payload['event_id'] ?? 0);
    $phone = trim((string)($payload['phone'] ?? ($user['phone'] ?? '')));

    if (strlen(preg_replace('/\D/', '', $phone)) < 10) {
        echo json_encode(['ok' => false, 'message' => 'Please enter a valid contact phone number (at least 10 digits).']);
        exit;
    }

    $stmt = $db->prepare("SELECT * FROM events WHERE id = ? AND status = 'approved'");
    $stmt->execute([$event_id]);
    $event = $stmt->fetch();

    if (!$event) {
        echo json_encode(['ok' => false, 'message' => 'Event not found or not yet approved.']);
        exit;
    }

    $fee = (float)$event['fee'];
    $amountPaise = (int)round($fee * 100);
    if ($amountPaise < 100) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'message' => 'Minimum payable order amount is 100 paise (₹1).']);
        exit;
    }

    $deadline = trim((string)($event['registration_deadline'] ?? ''));
    if ($deadline !== '' && date('Y-m-d') > $deadline) {
        echo json_encode(['ok' => false, 'message' => 'Registration closed on ' . format_date($deadline) . '.']);
        exit;
    }

    // Check duplicate active registration
    $dup = $db->prepare("SELECT qr_token, status FROM registrations WHERE event_id = ? AND user_id = ?");
    $dup->execute([$event_id, $user['id']]);
    $existing = $dup->fetch();
    if ($existing && ($existing['status'] ?? 'confirmed') !== 'cancelled') {
        echo json_encode(['ok' => false, 'message' => 'You are already registered for this event.', 'ticket_url' => 'ticket.php?token=' . urlencode($existing['qr_token'])]);
        exit;
    }

    // Check capacity
    $cntStmt = $db->prepare("SELECT COUNT(*) FROM registrations WHERE event_id = ? AND (status IS NULL OR status != 'cancelled')");
    $cntStmt->execute([$event_id]);
    if ((int)$event['capacity'] > 0 && (int)$cntStmt->fetchColumn() >= (int)$event['capacity']) {
        echo json_encode(['ok' => false, 'message' => 'Sorry, this event is sold out.']);
        exit;
    }

    if (!function_exists('curl_init')) {
        echo json_encode(['ok' => false, 'message' => 'PHP cURL extension is required for Razorpay API.']);
        exit;
    }

    $orderPayload = json_encode([
        'amount' => $amountPaise,
        'currency' => 'INR',
        'receipt' => 'evt_' . $event_id . '_u_' . $user['id'] . '_' . time(),
        'notes' => [
            'event_id' => (string)$event_id,
            'event_title' => $event['title'],
            'user_id' => (string)$user['id'],
            'phone' => $phone
        ]
    ]);

    $ch = curl_init('https://api.razorpay.com/v1/orders');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_USERPWD => $keyId . ':' . $keySecret,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => $orderPayload,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_CONNECTTIMEOUT => 5
    ]);
    $resp = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);

    if ($httpCode === 401) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'message' => 'Razorpay authentication failed. Check RAZORPAY_KEY_ID and RAZORPAY_KEY_SECRET.']);
        exit;
    }

    if ($resp === false || $httpCode < 200 || $httpCode >= 300) {
        $errBody = json_decode((string)$resp, true);
        $errMsg = $errBody['error']['description'] ?? ($curlErr ?: 'Failed to create Razorpay order.');
        http_response_code(500);
        echo json_encode(['ok' => false, 'message' => 'Razorpay Error: ' . $errMsg]);
        exit;
    }

    $orderData = json_decode($resp, true);
    $orderId = $orderData['id'] ?? '';
    if ($orderId === '') {
        http_response_code(500);
        echo json_encode(['ok' => false, 'message' => 'Invalid order response from Razorpay.']);
        exit;
    }

    $ins = $db->prepare("
        INSERT INTO payment_orders (event_id, user_id, razorpay_order_id, amount, attendee_phone, status)
        VALUES (?, ?, ?, ?, ?, 'created')
    ");
    $ins->execute([$event_id, $user['id'], $orderId, $fee, $phone]);

    echo json_encode([
        'ok' => true,
        'key_id' => $keyId,
        'order_id' => $orderId,
        'amount' => $amountPaise,
        'amount_paise' => $amountPaise,
        'currency' => 'INR',
        'event_title' => $event['title'],
        'user_name' => $user['name'],
        'user_email' => $user['email'],
        'user_phone' => $phone
    ]);
    exit;
}

if ($action === 'verify_payment') {
    $orderId = trim((string)($payload['razorpay_order_id'] ?? ''));
    $paymentId = trim((string)($payload['razorpay_payment_id'] ?? ''));
    $signature = trim((string)($payload['razorpay_signature'] ?? ''));

    if ($orderId === '' || $paymentId === '' || $signature === '') {
        http_response_code(400);
        echo json_encode(['ok' => false, 'message' => 'Missing Razorpay payment confirmation fields.']);
        exit;
    }

    $ordStmt = $db->prepare("SELECT * FROM payment_orders WHERE razorpay_order_id = ? AND user_id = ?");
    $ordStmt->execute([$orderId, $user['id']]);
    $order = $ordStmt->fetch();

    if (!$order) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'message' => 'Matching payment order not found.']);
        exit;
    }

    $expectedSig = hash_hmac('sha256', $orderId . '|' . $paymentId, $keySecret);
    if (!hash_equals($expectedSig, $signature)) {
        $db->prepare("UPDATE payment_orders SET status = 'failed' WHERE id = ?")->execute([$order['id']]);
        http_response_code(400);
        echo json_encode(['ok' => false, 'message' => 'Payment signature verification failed.']);
        exit;
    }

    $qrToken = complete_razorpay_registration(
        $db,
        (int)$order['event_id'],
        (int)$order['user_id'],
        (float)$order['amount'],
        $paymentId,
        $orderId,
        $signature,
        $order['attendee_phone']
    );

    echo json_encode([
        'ok' => true,
        'message' => 'Payment verified! Generating your QR ticket pass...',
        'qr_token' => $qrToken,
        'ticket_url' => 'ticket.php?token=' . urlencode($qrToken)
    ]);
    exit;
}

echo json_encode(['ok' => false, 'message' => 'Invalid payment action.']);
