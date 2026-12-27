<?php
/**
 * LocalEvent Portal - User Profile, Password & Notification Preferences
 */

require_once __DIR__ . '/includes/header.php';
require_login();

$user_id = (int)$current_user['id'];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['profile_action'])) {
    require_valid_csrf('profile.php');
    $action = $_POST['profile_action'];

    if ($action === 'update_profile') {
        $name = trim($_POST['name'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $phone = trim($_POST['phone'] ?? '');
        $department = trim($_POST['department'] ?? '');

        if (empty($name) || empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            set_flash('err', 'Please provide a valid name and email address.');
            redirect('profile.php');
        }

        // Check email uniqueness for other users
        $chk = $db->prepare("SELECT id FROM users WHERE email = ? AND id != ?");
        $chk->execute([$email, $user_id]);
        if ($chk->fetch()) {
            set_flash('err', 'That email address is already registered to another account.');
            redirect('profile.php');
        }

        $upd = $db->prepare("UPDATE users SET name = ?, email = ?, phone = ?, department = ? WHERE id = ?");
        $upd->execute([$name, $email, $phone, $department, $user_id]);

        $_SESSION['user']['name'] = $name;
        $_SESSION['user']['email'] = $email;
        $_SESSION['user']['phone'] = $phone;
        $_SESSION['user']['department'] = $department;

        set_flash('ok', 'Your profile information has been updated.');
        redirect('profile.php');
    }

    if ($action === 'update_preferences') {
        $notify_events = isset($_POST['notify_events']) ? 1 : 0;
        $notify_clubs = isset($_POST['notify_clubs']) ? 1 : 0;
        $notify_inquiries = isset($_POST['notify_inquiries']) ? 1 : 0;
        $notify_reminders = isset($_POST['notify_reminders']) ? 1 : 0;
        $email_alerts = isset($_POST['email_alerts']) ? 1 : 0;

        $upd = $db->prepare("
            UPDATE users
            SET notify_events = ?, notify_clubs = ?, notify_inquiries = ?, notify_reminders = ?, email_alerts = ?
            WHERE id = ?
        ");
        $upd->execute([$notify_events, $notify_clubs, $notify_inquiries, $notify_reminders, $email_alerts, $user_id]);

        set_flash('ok', 'Notification preferences saved!');
        redirect('profile.php#preferences');
    }

    if ($action === 'change_password') {
        $current_pwd = $_POST['current_password'] ?? '';
        $new_pwd = $_POST['new_password'] ?? '';
        $confirm_pwd = $_POST['confirm_password'] ?? '';

        if (strlen($new_pwd) < 6) {
            set_flash('err', 'New password must be at least 6 characters.');
            redirect('profile.php#security');
        }

        if ($new_pwd !== $confirm_pwd) {
            set_flash('err', 'New password and confirmation do not match.');
            redirect('profile.php#security');
        }

        $uStmt = $db->prepare("SELECT password FROM users WHERE id = ?");
        $uStmt->execute([$user_id]);
        $row = $uStmt->fetch();

        if (!$row || !password_verify($current_pwd, $row['password'])) {
            set_flash('err', 'Current password is incorrect.');
            redirect('profile.php#security');
        }

        $hash = password_hash($new_pwd, PASSWORD_DEFAULT);
        $db->prepare("UPDATE users SET password = ? WHERE id = ?")->execute([$hash, $user_id]);

        set_flash('ok', 'Password changed successfully.');
        redirect('profile.php#security');
    }
}

// Fetch fresh user record
$stmt = $db->prepare("SELECT id, name, email, phone, department, role, notify_events, notify_clubs, notify_inquiries, notify_reminders, email_alerts, created_at FROM users WHERE id = ?");
$stmt->execute([$user_id]);
$user = $stmt->fetch();

$page_title = 'My Profile & Preferences — LocalEvent';
?>

<div class="section" style="max-width: 960px;">
    <div class="section-header">
        <div>
            <p class="eyebrow">Account &amp; Settings</p>
            <h2>Profile &amp; Notification Preferences</h2>
            <p>Manage your personal information, security settings, and customize how you receive campus alerts.</p>
        </div>
        <a href="dashboard.php" class="btn btn-outline btn-sm">&larr; Back to Dashboard</a>
    </div>

    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 24px; align-items: start;">
        <!-- Personal Info -->
        <div class="form-card" style="margin: 0; max-width: none;">
            <h3 style="font-size: 19px; font-weight: 800; margin-bottom: 6px;">Personal Information</h3>
            <p style="font-size: 13px; color: var(--ink-muted); margin-bottom: 20px;">
                Account Role: <span class="role-pill <?= e($user['role']) ?>"><?= e($user['role'] === 'organizer' ? 'Club Head' : $user['role']) ?></span>
                • Member since <?= format_date($user['created_at']) ?>
            </p>

            <form action="profile.php" method="POST">
                <input type="hidden" name="profile_action" value="update_profile">

                <div class="form-group">
                    <label>Full Name *</label>
                    <input type="text" name="name" class="form-control" value="<?= e($user['name']) ?>" required>
                </div>

                <div class="form-group">
                    <label>Email Address *</label>
                    <input type="email" name="email" class="form-control" value="<?= e($user['email']) ?>" required>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label>Phone Number</label>
                        <input type="tel" name="phone" class="form-control" value="<?= e($user['phone'] ?? '') ?>" placeholder="+91 98765 43210">
                    </div>
                    <div class="form-group">
                        <label>Department / Branch</label>
                        <input type="text" name="department" class="form-control" value="<?= e($user['department'] ?? '') ?>" placeholder="e.g. Computer Science">
                    </div>
                </div>

                <button type="submit" class="btn btn-primary full-width">Save Profile Details</button>
            </form>
        </div>

        <!-- Notification Preferences -->
        <div id="preferences" class="form-card" style="margin: 0; max-width: none;">
            <h3 style="font-size: 19px; font-weight: 800; margin-bottom: 6px;">Notification Preferences</h3>
            <p style="font-size: 13px; color: var(--ink-muted); margin-bottom: 20px;">
                Customize which campus updates, reminders, and alerts are delivered to your account.
            </p>

            <form action="profile.php" method="POST">
                <input type="hidden" name="profile_action" value="update_preferences">

                <label style="display: flex; gap: 12px; align-items: flex-start; padding: 12px; border: 1px solid var(--line); border-radius: var(--radius-sm); margin-bottom: 10px; cursor: pointer;">
                    <input type="checkbox" name="notify_events" value="1" <?= ((int)($user['notify_events'] ?? 1) === 1) ? 'checked' : '' ?> style="margin-top: 3px;">
                    <span>
                        <b style="display: block; font-size: 14px;">Event Status &amp; Schedule Updates</b>
                        <small style="color: var(--ink-muted);">Get notified when event approvals, registrations, or venue/time edits occur.</small>
                    </span>
                </label>

                <label style="display: flex; gap: 12px; align-items: flex-start; padding: 12px; border: 1px solid var(--line); border-radius: var(--radius-sm); margin-bottom: 10px; cursor: pointer;">
                    <input type="checkbox" name="notify_clubs" value="1" <?= ((int)($user['notify_clubs'] ?? 1) === 1) ? 'checked' : '' ?> style="margin-top: 3px;">
                    <span>
                        <b style="display: block; font-size: 14px;">Followed Club Announcements</b>
                        <small style="color: var(--ink-muted);">Receive alerts whenever clubs you follow publish new sessions.</small>
                    </span>
                </label>

                <label style="display: flex; gap: 12px; align-items: flex-start; padding: 12px; border: 1px solid var(--line); border-radius: var(--radius-sm); margin-bottom: 10px; cursor: pointer;">
                    <input type="checkbox" name="notify_reminders" value="1" <?= ((int)($user['notify_reminders'] ?? 1) === 1) ? 'checked' : '' ?> style="margin-top: 3px;">
                    <span>
                        <b style="display: block; font-size: 14px;">Event Reminders &amp; Broadcasts</b>
                        <small style="color: var(--ink-muted);">Receive timely reminders and organizer announcements before events start.</small>
                    </span>
                </label>

                <label style="display: flex; gap: 12px; align-items: flex-start; padding: 12px; border: 1px solid var(--line); border-radius: var(--radius-sm); margin-bottom: 10px; cursor: pointer;">
                    <input type="checkbox" name="notify_inquiries" value="1" <?= ((int)($user['notify_inquiries'] ?? 1) === 1) ? 'checked' : '' ?> style="margin-top: 3px;">
                    <span>
                        <b style="display: block; font-size: 14px;">Inquiry &amp; Message Replies</b>
                        <small style="color: var(--ink-muted);">Be alerted when club heads or admins answer your questions.</small>
                    </span>
                </label>

                <label style="display: flex; gap: 12px; align-items: flex-start; padding: 12px; background: var(--primary-light); border: 1px solid #bfdbfe; border-radius: var(--radius-sm); margin-bottom: 18px; cursor: pointer;">
                    <input type="checkbox" name="email_alerts" value="1" <?= ((int)($user['email_alerts'] ?? 1) === 1) ? 'checked' : '' ?> style="margin-top: 3px;">
                    <span>
                        <b style="display: block; font-size: 14px;">Enable Email / SMS Digest Delivery</b>
                        <small style="color: var(--ink-muted);">Tag high-priority notifications for institutional email/SMS dispatch.</small>
                    </span>
                </label>

                <button type="submit" class="btn btn-primary full-width">Save Notification Preferences</button>
            </form>
        </div>
    </div>

    <!-- Security / Change Password -->
    <div id="security" class="form-card" style="margin-top: 24px; max-width: none;">
        <h3 style="font-size: 19px; font-weight: 800; margin-bottom: 6px;">Security &amp; Password</h3>
        <p style="font-size: 13px; color: var(--ink-muted); margin-bottom: 20px;">Update your account password periodically to keep your portal access secure.</p>

        <form action="profile.php" method="POST">
            <input type="hidden" name="profile_action" value="change_password">
            <div class="form-row">
                <div class="form-group">
                    <label>Current Password *</label>
                    <input type="password" name="current_password" class="form-control" required>
                </div>
                <div class="form-group">
                    <label>New Password (min 6 chars) *</label>
                    <input type="password" name="new_password" minlength="6" class="form-control" required>
                </div>
                <div class="form-group">
                    <label>Confirm New Password *</label>
                    <input type="password" name="confirm_password" minlength="6" class="form-control" required>
                </div>
            </div>
            <button type="submit" class="btn btn-secondary">Update Password</button>
        </form>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
