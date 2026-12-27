<?php
/**
 * LocalEvent Portal - Student Email Verification Code (OTP) Endpoint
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
$action = $payload['action'] ?? ($_POST['action'] ?? '');
$email = strtolower(trim((string)($payload['email'] ?? ($_POST['email'] ?? ''))));

$emailErr = null;
if (!is_valid_specific_email($db, $email, $emailErr)) {
    echo json_encode(['ok' => false, 'message' => $emailErr ?: 'Invalid email address.']);
    exit;
}

if ($action === 'send_code') {
    // Check if email is already registered (allow resubmission if previous ID was rejected)
    $chk = $db->prepare("SELECT id, approval_status FROM users WHERE LOWER(email) = LOWER(?)");
    $chk->execute([$email]);
    $existingOtpUser = $chk->fetch();
    if ($existingOtpUser && ($existingOtpUser['approval_status'] ?? 'approved') !== 'rejected') {
        echo json_encode(['ok' => false, 'message' => 'An account with that email already exists. Please sign in instead.']);
        exit;
    }

    $code = (string)random_int(100000, 999999);
    $codeHash = password_hash($code, PASSWORD_DEFAULT);
    $expiresAt = date('Y-m-d H:i:s', time() + 600); // 10 minutes

    // Clear older unverified codes for this email
    $db->prepare("DELETE FROM email_verifications WHERE LOWER(email) = LOWER(?) AND verified = 0")->execute([$email]);

    $ins = $db->prepare("INSERT INTO email_verifications (email, code_hash, expires_at, verified, attempts) VALUES (?, ?, ?, 0, 0)");
    $ins->execute([$email, $codeHash, $expiresAt]);

    // Reset session verification until new code is verified
    if (($_SESSION['verified_reg_email'] ?? '') === $email) {
        unset($_SESSION['verified_reg_email'], $_SESSION['verified_reg_time']);
    }

    $subject = 'LocalEvent Registration Verification Code: ' . $code;
    $body = "Hello,\n\nYour 6-digit verification code for LocalEvent Student Registration is: $code\n\nThis code expires in 10 minutes.\nIf you did not request this, please ignore this email.";
    $mailResult = send_portal_email($db, $email, $subject, $body);

    if ($mailResult['sent']) {
        echo json_encode([
            'ok' => true,
            'mode' => 'smtp',
            'message' => 'Real verification code sent to ' . $email . '. Please check your inbox (and Spam folder).'
        ]);
    } else {
        // Remove unused unverified OTP since real delivery did not occur
        $db->prepare("DELETE FROM email_verifications WHERE LOWER(email) = LOWER(?) AND verified = 0")->execute([$email]);
        $errDetail = $mailResult['mode'] === 'local_demo'
            ? 'SMTP email server is not configured yet. Admin must enter Gmail/SMTP credentials under Admin Center → Email / SMS Log to send real verification codes.'
            : ('Failed to send email via SMTP: ' . ($mailResult['error'] ?: 'Unknown SMTP error'));
        echo json_encode([
            'ok' => false,
            'mode' => $mailResult['mode'],
            'message' => $errDetail
        ]);
    }
    exit;
}

if ($action === 'verify_code') {
    $code = trim((string)($payload['code'] ?? ($_POST['code'] ?? '')));
    if (!preg_match('/^\d{6}$/', $code)) {
        echo json_encode(['ok' => false, 'message' => 'Please enter the 6-digit verification code.']);
        exit;
    }

    $stmt = $db->prepare("
        SELECT * FROM email_verifications
        WHERE LOWER(email) = LOWER(?)
        ORDER BY id DESC
        LIMIT 1
    ");
    $stmt->execute([$email]);
    $row = $stmt->fetch();

    if (!$row) {
        echo json_encode(['ok' => false, 'message' => 'No verification code found for this email. Click "Send Code" first.']);
        exit;
    }

    if (strtotime($row['expires_at']) < time()) {
        echo json_encode(['ok' => false, 'message' => 'Verification code has expired. Please request a new code.']);
        exit;
    }

    if ((int)$row['attempts'] >= 5) {
        echo json_encode(['ok' => false, 'message' => 'Too many incorrect attempts. Please request a new code.']);
        exit;
    }

    if (!password_verify($code, $row['code_hash'])) {
        $db->prepare("UPDATE email_verifications SET attempts = attempts + 1 WHERE id = ?")->execute([$row['id']]);
        echo json_encode(['ok' => false, 'message' => 'Incorrect verification code. Please check and try again.']);
        exit;
    }

    $db->prepare("UPDATE email_verifications SET verified = 1 WHERE id = ?")->execute([$row['id']]);
    $_SESSION['verified_reg_email'] = $email;
    $_SESSION['verified_reg_time'] = time();

    echo json_encode(['ok' => true, 'message' => 'Email verified successfully! You can now complete registration.']);
    exit;
}

echo json_encode(['ok' => false, 'message' => 'Invalid action.']);
