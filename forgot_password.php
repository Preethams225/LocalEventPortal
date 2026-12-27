<?php
/**
 * LocalEvent Portal - Forgot Password Email Verification Link Endpoint
 */

require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/functions.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('Content-Type: application/json; charset=utf-8');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'message' => 'Method not allowed']);
    exit;
}

require_valid_csrf(null, true);

$raw = file_get_contents('php://input');
$payload = json_decode($raw ?: '{}', true);
$email = strtolower(trim((string)($payload['email'] ?? ($_POST['email'] ?? ''))));

if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    echo json_encode(['ok' => false, 'message' => 'Please enter a valid registered email address.']);
    exit;
}

// Verify that the email belongs to an existing registered account
$uStmt = $db->prepare("SELECT id, name, email FROM users WHERE LOWER(email) = LOWER(?) LIMIT 1");
$uStmt->execute([$email]);
$user = $uStmt->fetch();

if (!$user) {
    echo json_encode([
        'ok' => false,
        'message' => 'No account is registered with that email address.'
    ]);
    exit;
}

$rawToken = bin2hex(random_bytes(32));
$tokenHash = hash('sha256', $rawToken);
$expiresAt = date('Y-m-d H:i:s', time() + 1800); // 30 minutes

// Invalidate older unused reset tokens for this user
$db->prepare("DELETE FROM password_resets WHERE user_id = ? AND used = 0")->execute([(int)$user['id']]);

$ins = $db->prepare("
    INSERT INTO password_resets (user_id, email, token_hash, expires_at, used)
    VALUES (?, ?, ?, ?, 0)
");
$ins->execute([(int)$user['id'], $user['email'], $tokenHash, $expiresAt]);
$resetId = (int)$db->lastInsertId();

$resetLink = get_portal_base_url() . '/reset_password.php?token=' . urlencode($rawToken);

$subject = 'LocalEvent Password Reset Verification Link';
$body = "Hello " . $user['name'] . ",\n\n"
    . "We received a request to reset the password for your LocalEvent Portal account (" . $user['email'] . ").\n\n"
    . "Click the verification link below to set a new password:\n"
    . $resetLink . "\n\n"
    . "This verification link will expire in 30 minutes and can only be used once.\n"
    . "If you did not request a password reset, you can safely ignore this email — your password will remain unchanged.";

$mailResult = send_portal_email($db, $user['email'], $subject, $body);

if ($mailResult['sent']) {
    try {
        $db->prepare("
            INSERT INTO notification_logs (user_id, recipient_email, delivery_type, subject, body, status)
            VALUES (?, ?, 'email', ?, 'Password reset verification link dispatched.', 'sent_smtp')
        ")->execute([(int)$user['id'], $user['email'], $subject]);
    } catch (Exception $e) {}

    echo json_encode([
        'ok' => true,
        'mode' => 'smtp',
        'message' => 'Password reset verification link sent to ' . $user['email'] . '. Please check your inbox (and Spam folder).'
    ]);
    exit;
}

// Delivery did not succeed; remove the unissued token
$db->prepare("DELETE FROM password_resets WHERE id = ?")->execute([$resetId]);

$errDetail = $mailResult['mode'] === 'local_demo'
    ? 'SMTP email server is not configured yet. Admin must configure Gmail/SMTP credentials under Admin Center → Email / SMS Log to send password reset links.'
    : ('Failed to send reset link via SMTP: ' . ($mailResult['error'] ?: 'Unknown SMTP error'));

echo json_encode([
    'ok' => false,
    'mode' => $mailResult['mode'],
    'message' => $errDetail
]);
