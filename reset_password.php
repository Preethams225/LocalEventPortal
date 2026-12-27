<?php
/**
 * LocalEvent Portal - Email Link Password Reset Page
 */

require_once __DIR__ . '/includes/header.php';

/**
 * Validate a raw reset token against password_resets and return lookup status.
 */
function find_valid_password_reset(PDO $db, $rawToken) {
    $rawToken = trim((string)$rawToken);
    if (!preg_match('/^[a-f0-9]{64}$/i', $rawToken)) {
        return ['valid' => false, 'error' => 'This password reset link is invalid.', 'record' => null];
    }

    $tokenHash = hash('sha256', $rawToken);
    $stmt = $db->prepare("
        SELECT pr.*, u.name AS user_name, u.email AS user_email
        FROM password_resets pr
        JOIN users u ON u.id = pr.user_id
        WHERE pr.token_hash = ?
        LIMIT 1
    ");
    $stmt->execute([$tokenHash]);
    $row = $stmt->fetch();

    if (!$row) {
        return ['valid' => false, 'error' => 'This password reset link is invalid or has already been replaced.', 'record' => null];
    }
    if ((int)$row['used'] === 1) {
        return ['valid' => false, 'error' => 'This password reset link has already been used. Please request a new link.', 'record' => null];
    }
    if (strtotime($row['expires_at']) < time()) {
        return ['valid' => false, 'error' => 'This password reset link has expired. Please request a new link.', 'record' => null];
    }

    return ['valid' => true, 'error' => '', 'record' => $row];
}

// Handle POST password update
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['reset_action'] ?? '') === 'confirm_reset') {
    $postToken = trim((string)($_POST['token'] ?? ''));
    require_valid_csrf('reset_password.php?token=' . urlencode($postToken));
    $newPassword = (string)($_POST['password'] ?? '');
    $confirmPassword = (string)($_POST['confirm_password'] ?? '');

    $lookup = find_valid_password_reset($db, $postToken);
    if (!$lookup['valid']) {
        set_flash('err', $lookup['error']);
        redirect('reset_password.php?token=' . urlencode($postToken));
    }

    if (strlen($newPassword) < 6) {
        set_flash('err', 'New password must be at least 6 characters.');
        redirect('reset_password.php?token=' . urlencode($postToken));
    }

    if ($newPassword !== $confirmPassword) {
        set_flash('err', 'New Password and Confirm Password do not match.');
        redirect('reset_password.php?token=' . urlencode($postToken));
    }

    $rec = $lookup['record'];
    $newHash = password_hash($newPassword, PASSWORD_DEFAULT);

    try {
        $db->beginTransaction();
        $db->prepare("UPDATE users SET password = ? WHERE id = ?")->execute([$newHash, (int)$rec['user_id']]);
        $db->prepare("UPDATE password_resets SET used = 1 WHERE user_id = ? AND used = 0")->execute([(int)$rec['user_id']]);
        $db->commit();

        set_flash('ok', 'Your password has been reset successfully! Please sign in with your new password.');
        redirect('reset_password.php?reset=done');
    } catch (Exception $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        set_flash('err', 'Unable to update password right now. Please try again.');
        redirect('reset_password.php?token=' . urlencode($postToken));
    }
}

$token = trim((string)($_GET['token'] ?? ''));
$isDone = (($_GET['reset'] ?? '') === 'done');
$tokenState = $token !== '' ? find_valid_password_reset($db, $token) : null;

$page_title = 'Reset Password — LocalEvent';
?>

<div class="section" style="max-width: 540px; margin: 40px auto;">
    <div class="form-card">
        <?php if ($isDone): ?>
            <div style="text-align: center; padding: 12px 0;">
                <div style="font-size: 46px; margin-bottom: 10px;">✅</div>
                <h2 style="font-size: 24px; font-weight: 900; margin-bottom: 8px;">Password Updated</h2>
                <p style="color: var(--ink-muted); font-size: 14px; line-height: 1.6; margin-bottom: 24px;">
                    Your password has been reset. Use your registered email address and your new password to sign in.
                </p>
                <div style="display: flex; gap: 12px; justify-content: center; flex-wrap: wrap;">
                    <button type="button" class="btn btn-primary" onclick="openModal('authModal'); if(window.setAuthMode) setAuthMode('login');">Sign In Now</button>
                    <a href="index.php" class="btn btn-outline">Back to Home</a>
                </div>
            </div>

        <?php elseif ($token !== ''): ?>
            <?php if ($tokenState && $tokenState['valid']): ?>
                <?php $uRec = $tokenState['record']; ?>
                <p class="eyebrow" style="margin-bottom: 4px;">Account Recovery Verified</p>
                <h2 style="font-size: 24px; font-weight: 900; margin-bottom: 8px;">Create a New Password</h2>
                <p style="font-size: 13px; color: var(--ink-muted); margin-bottom: 20px;">
                    Resetting password for <b><?= e($uRec['user_name']) ?></b> (<code><?= e($uRec['user_email']) ?></code>).
                </p>

                <form action="reset_password.php" method="POST" onsubmit="return validateResetPasswordForm()">
                    <input type="hidden" name="reset_action" value="confirm_reset">
                    <input type="hidden" name="token" value="<?= e($token) ?>">

                    <div class="form-group">
                        <label>New Password (min. 6 characters) *</label>
                        <input type="password" name="password" id="resetNewPwd" minlength="6" class="form-control" placeholder="Enter new password" required>
                    </div>

                    <div class="form-group">
                        <label>Confirm New Password *</label>
                        <input type="password" name="confirm_password" id="resetConfirmPwd" minlength="6" class="form-control" placeholder="Re-enter new password" required>
                    </div>
                    <p id="resetPwdMatchHint" class="form-hint" style="margin-top: -8px; margin-bottom: 14px;"></p>

                    <button type="submit" class="btn btn-primary full-width btn-lg">Update Password &rarr;</button>
                </form>

                <script>
                (function () {
                    const p1 = document.getElementById('resetNewPwd');
                    const p2 = document.getElementById('resetConfirmPwd');
                    const hint = document.getElementById('resetPwdMatchHint');
                    function syncHint() {
                        if (!p2.value) { hint.textContent = ''; return; }
                        if (p1.value === p2.value) {
                            hint.style.color = 'var(--success)';
                            hint.textContent = '✓ Passwords match';
                        } else {
                            hint.style.color = 'var(--danger)';
                            hint.textContent = 'Passwords do not match';
                        }
                    }
                    p1.addEventListener('input', syncHint);
                    p2.addEventListener('input', syncHint);
                    window.validateResetPasswordForm = function () {
                        if (p1.value.length < 6) {
                            alert('New password must be at least 6 characters.');
                            p1.focus();
                            return false;
                        }
                        if (p1.value !== p2.value) {
                            alert('New Password and Confirm Password do not match.');
                            p2.focus();
                            return false;
                        }
                        return true;
                    };
                })();
                </script>
            <?php else: ?>
                <div style="text-align: center; padding: 12px 0;">
                    <div style="font-size: 42px; margin-bottom: 10px;">⚠️</div>
                    <h2 style="font-size: 22px; font-weight: 900; margin-bottom: 8px;">Invalid or Expired Reset Link</h2>
                    <p style="color: var(--danger); font-size: 14px; line-height: 1.6; margin-bottom: 22px;">
                        <?= e($tokenState['error'] ?? 'Please request a new password reset verification link.') ?>
                    </p>
                    <a href="reset_password.php" class="btn btn-primary">Request a New Reset Link</a>
                </div>
            <?php endif; ?>

        <?php else: ?>
            <p class="eyebrow" style="margin-bottom: 4px;">Account Recovery</p>
            <h2 style="font-size: 24px; font-weight: 900; margin-bottom: 8px;">Forgot Your Password?</h2>
            <p style="font-size: 13px; color: var(--ink-muted); margin-bottom: 20px;">
                Enter your registered email address below and we&apos;ll send a password reset verification link to your inbox.
            </p>

            <form onsubmit="submitForgotPasswordRequest(event, 'pageForgotEmailInput', 'pageForgotStatus', 'pageForgotSubmitBtn')">
                <div class="form-group">
                    <label>Registered Email Address *</label>
                    <input type="email" id="pageForgotEmailInput" class="form-control" placeholder="name@example.com" required>
                </div>
                <p id="pageForgotStatus" class="form-hint" style="margin-bottom: 14px;"></p>
                <button type="submit" id="pageForgotSubmitBtn" class="btn btn-primary full-width">Send Verification Link</button>
            </form>

            <div style="text-align: center; margin-top: 16px;">
                <a href="index.php" onclick="event.preventDefault(); openModal('authModal'); if(window.setAuthMode) setAuthMode('login');" style="font-size: 13px; font-weight: 700; color: var(--primary);">&larr; Back to Sign In</a>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
