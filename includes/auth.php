<?php
/**
 * LocalEvent Portal - Authentication & Session Management
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/**
 * Check if a user is currently logged in
 */
function is_logged_in() {
    return isset($_SESSION['user']) && !empty($_SESSION['user']['id']);
}

/**
 * Get currently logged-in user record
 */
function current_user() {
    return $_SESSION['user'] ?? null;
}

/**
 * Check if the current user has one of the specified roles
 */
function has_role($roles) {
    if (!is_logged_in()) {
        return false;
    }
    if (is_string($roles)) {
        $roles = [$roles];
    }
    return in_array(current_user()['role'], $roles, true);
}

/**
 * Guard route: Require login
 */
function require_login($redirect_to = 'index.php') {
    if (!is_logged_in()) {
        set_flash('err', 'Please log in to continue.');
        redirect($redirect_to);
    }
}

/**
 * Guard route: Require specific role
 */
function require_role($roles, $redirect_to = 'index.php') {
    require_login($redirect_to);
    if (!has_role($roles)) {
        set_flash('err', 'You do not have permission to access that resource.');
        redirect($redirect_to);
    }
}

// Process direct authentication actions if submitted
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $auth_action = $_POST['auth_action'] ?? ($_GET['auth_action'] ?? null);

    if ($auth_action === 'login') {
        $email = strtolower(trim($_POST['email'] ?? ''));
        $password = $_POST['password'] ?? '';
        $redirect_back = $_POST['redirect_back'] ?? 'index.php';
        require_valid_csrf($redirect_back);

        if (empty($email) || empty($password)) {
            set_flash('err', 'Email and password are required.');
            redirect($redirect_back);
        }

        // Check login brute-force rate limit (5 failed attempts -> 5-minute lock)
        $clientIp = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
        $rateStmt = $db->prepare("SELECT failed_count, locked_until FROM login_attempts WHERE email = ? AND ip_address = ?");
        $rateStmt->execute([$email, $clientIp]);
        $rateRow = $rateStmt->fetch();
        if ($rateRow && !empty($rateRow['locked_until']) && strtotime($rateRow['locked_until']) > time()) {
            $waitMins = max(1, (int)ceil((strtotime($rateRow['locked_until']) - time()) / 60));
            set_flash('err', "Too many failed sign-in attempts. Please wait $waitMins minute(s) before trying again.");
            redirect($redirect_back);
        }

        $stmt = $db->prepare("SELECT * FROM users WHERE LOWER(email) = LOWER(?)");
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if ($user && password_verify($password, $user['password'])) {
            $db->prepare("DELETE FROM login_attempts WHERE email = ? AND ip_address = ?")->execute([$email, $clientIp]);

            $approvalStatus = $user['approval_status'] ?? 'approved';
            if ($approvalStatus === 'pending') {
                set_flash('err', 'Your student registration is still pending Campus Admin approval of your College ID card. You can sign in once approved.');
                redirect($redirect_back);
            }
            if ($approvalStatus === 'rejected') {
                $reasonNote = !empty($user['rejection_reason']) ? ' Reason: ' . htmlspecialchars($user['rejection_reason']) : '';
                set_flash('err', 'Your student registration was declined by Campus Admin.' . $reasonNote . ' You may re-apply under Register with a clearer College ID card.');
                redirect($redirect_back);
            }

            unset($user['password']); // Keep password hash out of session
            $_SESSION['user'] = $user;
            set_flash('ok', 'Welcome back, ' . htmlspecialchars($user['name']) . '!');
            if (in_array($user['role'], ['organizer', 'admin'], true)) {
                redirect('dashboard.php');
            } else {
                redirect($redirect_back);
            }
        } else {
            $newFailed = ($rateRow ? (int)$rateRow['failed_count'] : 0) + 1;
            $lockedUntil = $newFailed >= 5 ? date('Y-m-d H:i:s', time() + 300) : null;
            db_record_login_failure($db, $email, $clientIp, $newFailed, $lockedUntil);

            if ($lockedUntil !== null) {
                set_flash('err', 'Too many failed sign-in attempts. Account login temporarily locked for 5 minutes.');
            } else {
                set_flash('err', 'Invalid email address or password.');
            }
            redirect($redirect_back);
        }
    }

    if ($auth_action === 'register') {
        $name = trim($_POST['name'] ?? '');
        $email = strtolower(trim($_POST['email'] ?? ''));
        $email_code = trim($_POST['email_code'] ?? '');
        $phone = trim($_POST['phone'] ?? '');
        $department = trim($_POST['department'] ?? '');
        $password = $_POST['password'] ?? '';
        $confirm_password = $_POST['confirm_password'] ?? '';
        $redirect_back = $_POST['redirect_back'] ?? 'index.php';
        require_valid_csrf($redirect_back);

        // Self-registration is strictly locked to Student ('user') only
        $role = 'user';

        if (empty($name) || empty($email) || empty($phone) || empty($department) || empty($password) || empty($confirm_password)) {
            set_flash('err', 'Full name, email, phone number, department, password, and confirm password are all required.');
            redirect($redirect_back);
        }

        $nameLen = function_exists('mb_strlen') ? mb_strlen($name, 'UTF-8') : strlen($name);
        if ($nameLen < 4) {
            set_flash('err', 'Full name must be at least 4 characters.');
            redirect($redirect_back);
        }

        $phoneDigits = preg_replace('/\D/', '', $phone);
        if (strlen($phoneDigits) < 10) {
            set_flash('err', 'Please enter a valid phone number (at least 10 digits).');
            redirect($redirect_back);
        }

        if (strlen($department) < 2) {
            set_flash('err', 'Please enter your department / branch.');
            redirect($redirect_back);
        }

        $emailErr = null;
        if (!is_valid_specific_email($db, $email, $emailErr)) {
            set_flash('err', $emailErr ?: 'Please enter a valid email address.');
            redirect($redirect_back);
        }

        if (strlen($password) < 6) {
            set_flash('err', 'Password must be at least 6 characters.');
            redirect($redirect_back);
        }

        if ($password !== $confirm_password) {
            set_flash('err', 'Password and Confirm Password do not match.');
            redirect($redirect_back);
        }

        // Check if email already registered (allow declined students to resubmit with a clearer College ID)
        $stmt = $db->prepare("SELECT id, approval_status, college_id_image FROM users WHERE LOWER(email) = LOWER(?)");
        $stmt->execute([$email]);
        $existingUser = $stmt->fetch();
        $isResubmittingRejected = false;
        if ($existingUser) {
            $st = $existingUser['approval_status'] ?? 'approved';
            if ($st === 'pending') {
                set_flash('err', 'Your registration for this email is already pending Campus Admin ID verification.');
                redirect($redirect_back);
            } elseif ($st === 'rejected') {
                $isResubmittingRejected = true;
            } else {
                set_flash('err', 'An account with that email already exists.');
                redirect($redirect_back);
            }
        }

        // Verify email OTP (either already verified in session/DB, or verify submitted 6-digit email_code)
        $isEmailVerified = (
            isset($_SESSION['verified_reg_email'], $_SESSION['verified_reg_time'])
            && $_SESSION['verified_reg_email'] === $email
            && (time() - (int)$_SESSION['verified_reg_time']) <= 1800
        );

        if (!$isEmailVerified) {
            $vStmt = $db->prepare("SELECT * FROM email_verifications WHERE LOWER(email) = LOWER(?) ORDER BY id DESC LIMIT 1");
            $vStmt->execute([$email]);
            $vRow = $vStmt->fetch();

            if ($vRow && strtotime($vRow['expires_at']) >= time()) {
                if ((int)$vRow['verified'] === 1) {
                    $isEmailVerified = true;
                } elseif (preg_match('/^\d{6}$/', $email_code) && (int)$vRow['attempts'] < 5 && password_verify($email_code, $vRow['code_hash'])) {
                    $db->prepare("UPDATE email_verifications SET verified = 1 WHERE id = ?")->execute([$vRow['id']]);
                    $isEmailVerified = true;
                }
            }
        }

        if (!$isEmailVerified) {
            set_flash('err', 'Please verify your email address with the 6-digit verification code before registering.');
            redirect($redirect_back);
        }

        // Require College Identity Card upload to verify the student belongs to the college
        if (!isset($_FILES['college_id_card']) || $_FILES['college_id_card']['error'] === UPLOAD_ERR_NO_FILE) {
            set_flash('err', 'Please upload your College Identity Card (ID card image) to complete registration.');
            redirect($redirect_back);
        }

        $idUploadErr = null;
        $idCardFilename = handle_image_upload($_FILES['college_id_card'], 'uploads', $idUploadErr);
        if (!$idCardFilename) {
            set_flash('err', $idUploadErr ?: 'Invalid College Identity Card image. Allowed: JPG, PNG, WEBP, GIF (max 5MB).');
            redirect($redirect_back);
        }

        try {
            $hash = password_hash($password, PASSWORD_DEFAULT);
            if ($isResubmittingRejected) {
                $stmt = $db->prepare("
                    UPDATE users
                    SET name = ?, phone = ?, department = ?, password = ?, college_id_image = ?, approval_status = 'pending', rejection_reason = ''
                    WHERE id = ?
                ");
                $stmt->execute([$name, $phone, $department, $hash, $idCardFilename, (int)$existingUser['id']]);
                if (!empty($existingUser['college_id_image'])) {
                    $oldIdPath = dirname(__DIR__) . '/uploads/' . basename($existingUser['college_id_image']);
                    if (is_file($oldIdPath)) {
                        @unlink($oldIdPath);
                    }
                }
            } else {
                $stmt = $db->prepare("
                    INSERT INTO users (name, email, phone, department, password, role, college_id_image, approval_status)
                    VALUES (?, ?, ?, ?, ?, ?, ?, 'pending')
                ");
                $stmt->execute([$name, $email, $phone, $department, $hash, $role, $idCardFilename]);
            }

            $db->prepare("DELETE FROM email_verifications WHERE LOWER(email) = LOWER(?)")->execute([$email]);
            unset($_SESSION['verified_reg_email'], $_SESSION['verified_reg_time']);

            // Notify Campus Admin to review & approve the student's College ID card
            $adminRow = $db->query("SELECT id FROM users WHERE role = 'admin' LIMIT 1")->fetch();
            if ($adminRow) {
                create_notification(
                    $db,
                    (int)$adminRow['id'],
                    $isResubmittingRejected ? 'Student ID Resubmission Request' : 'New Student ID Verification Request',
                    "$name ($department • $email) uploaded a College ID card and requested to join the portal.",
                    'dashboard.php#tabStudentApprovals',
                    'system'
                );
            }

            set_flash('ok', 'Registration request sent to Campus Admin! Once your College ID card is approved, you can sign in to join events.');
            redirect($redirect_back);
        } catch (Exception $e) {
            if (!empty($idCardFilename)) {
                $savedPath = dirname(__DIR__) . '/uploads/' . basename($idCardFilename);
                if (is_file($savedPath)) {
                    @unlink($savedPath);
                }
            }
            set_flash('err', 'Error creating account. Please try again.');
            redirect($redirect_back);
        }
    }
}

// Handle GET-based logout
if (isset($_GET['action']) && $_GET['action'] === 'logout') {
    $_SESSION = [];
    if (ini_get("session.use_cookies")) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000,
            $params["path"], $params["domain"],
            $params["secure"], $params["httponly"]
        );
    }
    session_destroy();
    session_start();
    set_flash('ok', 'You have been logged out successfully.');
    redirect('index.php');
}
