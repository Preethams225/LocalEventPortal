<?php
/**
 * LocalEvent Portal - Razorpay Server-to-Server Webhook Handler
 */

require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/functions.php';

$rawBody = file_get_contents('php://input') ?: '';
$sig = $_SERVER['HTTP_X_RAZORPAY_SIGNATURE'] ?? '';
$webhookSecret = trim(get_portal_setting($db, 'razorpay_webhook_secret', (string)(getenv('RAZORPAY_WEBHOOK_SECRET') ?: '')));

if ($webhookSecret === '' || $sig === '') {
    http_response_code(400);
    echo 'Webhook secret or signature missing';
    exit;
}

$expected = hash_hmac('sha256', $rawBody, $webhookSecret);
if (!hash_equals($expected, $sig)) {
    http_response_code(400);
    echo 'Invalid webhook signature';
    exit;
}

$data = json_decode($rawBody, true);
$eventType = $data['event'] ?? '';

if (in_array($eventType, ['payment.captured', 'order.paid'], true)) {
    $payEntity = $data['payload']['payment']['entity'] ?? [];
    $orderId = $payEntity['order_id'] ?? ($data['payload']['order']['entity']['id'] ?? '');
    $paymentId = $payEntity['id'] ?? '';

    if ($orderId !== '' && $paymentId !== '') {
        $ordStmt = $db->prepare("SELECT * FROM payment_orders WHERE razorpay_order_id = ?");
        $ordStmt->execute([$orderId]);
        $order = $ordStmt->fetch();

        if ($order) {
            complete_razorpay_registration(
                $db,
                (int)$order['event_id'],
                (int)$order['user_id'],
                (float)$order['amount'],
                $paymentId,
                $orderId,
                $sig,
                $order['attendee_phone']
            );
        }
    }
}

http_response_code(200);
echo 'OK';
