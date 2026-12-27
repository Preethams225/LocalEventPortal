<?php
/**
 * LocalEvent Portal - Notifications Center
 */

require_once __DIR__ . '/includes/header.php';
require_login();

// Mark all as read action
if (isset($_GET['action']) && $_GET['action'] === 'mark_all_read') {
    $stmt = $db->prepare("UPDATE notifications SET is_read = 1 WHERE user_id = ?");
    $stmt->execute([$current_user['id']]);
    set_flash('ok', 'All notifications marked as read.');
    redirect('notifications.php');
}

// Fetch all notifications
$stmt = $db->prepare("SELECT * FROM notifications WHERE user_id = ? ORDER BY created_at DESC LIMIT 50");
$stmt->execute([$current_user['id']]);
$notifications = $stmt->fetchAll();

// Mark these as read
$db->prepare("UPDATE notifications SET is_read = 1 WHERE user_id = ?")->execute([$current_user['id']]);

// Fetch user's automated Email / SMS dispatch log
$logStmt = $db->prepare("SELECT * FROM notification_logs WHERE user_id = ? ORDER BY created_at DESC LIMIT 20");
$logStmt->execute([$current_user['id']]);
$commLogs = $logStmt->fetchAll();

$page_title = 'Notification Center — LocalEvent';
?>

<div class="section" style="max-width: 800px;">
    <div class="section-header">
        <div>
            <p class="eyebrow">Updates & Activity</p>
            <h2>Notifications</h2>
            <p>Alerts about event approvals, followed club announcements, and inquiries.</p>
        </div>
        <div style="display: flex; gap: 10px; flex-wrap: wrap;">
            <a href="profile.php#preferences" class="btn btn-outline btn-sm">⚙️ Notification Preferences</a>
            <?php if ($notifications): ?>
                <a href="notifications.php?action=mark_all_read" class="btn btn-secondary btn-sm">Mark All as Read</a>
            <?php endif; ?>
        </div>
    </div>

    <div style="background: var(--surface); border: 1px solid var(--line); border-radius: var(--radius-md); overflow: hidden; box-shadow: var(--shadow-sm);">
        <?php foreach ($notifications as $n): ?>
            <div style="padding: 18px 22px; border-bottom: 1px solid var(--line); display: flex; gap: 16px; align-items: flex-start; <?= (int)$n['is_read'] === 0 ? 'background: var(--primary-light);' : '' ?>">
                <div style="width: 38px; height: 38px; border-radius: var(--radius-sm); background: var(--surface-alt); display: grid; place-items: center; font-size: 18px; flex-shrink: 0;">
                    🔔
                </div>
                <div style="flex: 1;">
                    <div style="display: flex; justify-content: space-between; align-items: baseline; margin-bottom: 4px; gap: 10px;">
                        <b style="font-size: 15px; color: var(--ink);"><?= e($n['title']) ?></b>
                        <div style="display: flex; gap: 8px; align-items: center; flex-shrink: 0;">
                            <?php if (($n['channel'] ?? 'in_app') === 'in_app+email'): ?>
                                <span class="role-pill user" style="font-size: 9px;">In-App &amp; Email</span>
                            <?php endif; ?>
                            <span style="font-size: 11px; color: var(--ink-light);"><?= format_date($n['created_at']) ?></span>
                        </div>
                    </div>
                    <p style="font-size: 13px; color: var(--ink-muted); line-height: 1.5;"><?= e($n['message']) ?></p>

                    <?php if (!empty($n['link'])): ?>
                        <a href="<?= e($n['link']) ?>" class="btn btn-outline btn-sm" style="margin-top: 10px; font-size: 11px; padding: 4px 10px;">
                            View Details &rarr;
                        </a>
                    <?php endif; ?>
                </div>
            </div>
        <?php endforeach; ?>

        <?php if (!$notifications): ?>
            <div style="text-align: center; padding: 50px 20px; color: var(--ink-muted);">
                <span style="font-size: 32px; display: block; margin-bottom: 8px;">🔕</span>
                <b>No notifications yet</b>
                <p style="font-size: 13px; margin-top: 4px;">You will receive alerts here when events are approved or your followed clubs post new sessions.</p>
            </div>
        <?php endif; ?>
    </div>

    <?php if ($commLogs): ?>
        <div style="margin-top: 30px; background: var(--surface); border: 1px solid var(--line); border-radius: var(--radius-md); padding: 22px; box-shadow: var(--shadow-sm);">
            <h3 style="font-size: 17px; font-weight: 800; margin-bottom: 12px;">📧 Automated Email &amp; SMS Dispatch Log</h3>
            <div style="display: grid; gap: 10px;">
                <?php foreach ($commLogs as $cl): ?>
                    <div style="background: var(--surface-alt); border-radius: var(--radius-sm); padding: 12px 14px; font-size: 12px; display: flex; justify-content: space-between; gap: 12px; flex-wrap: wrap;">
                        <div>
                            <span class="role-pill <?= $cl['delivery_type'] === 'sms' ? 'organizer' : 'user' ?>" style="font-size: 9px;"><?= strtoupper(e($cl['delivery_type'])) ?></span>
                            <b><?= e($cl['subject']) ?></b>
                            <span style="color: var(--ink-muted);">→ <?= e($cl['recipient_email'] ?: $cl['recipient_phone']) ?></span>
                            <p style="color: var(--ink-muted); margin-top: 4px;"><?= e($cl['body']) ?></p>
                        </div>
                        <span style="color: var(--ink-light); font-size: 11px;"><?= format_date($cl['created_at']) ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
