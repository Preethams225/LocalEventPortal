<?php
/**
 * LocalEvent Portal - Digital Ticket Pass with Genuine QR Code
 */

require_once __DIR__ . '/includes/header.php';

$token = trim($_GET['token'] ?? '');
$reg_id = (int)($_GET['id'] ?? 0);

if (!empty($token)) {
    $stmt = $db->prepare("
        SELECT r.*, e.title, e.date, e.time, e.venue, e.fee, c.name AS club_name, c.category, u.name AS attendee_name, u.email AS attendee_email
        FROM registrations r
        JOIN events e ON e.id = r.event_id
        JOIN clubs c ON c.id = e.club_id
        JOIN users u ON u.id = r.user_id
        WHERE r.qr_token = ?
    ");
    $stmt->execute([$token]);
} elseif ($reg_id > 0) {
    require_login();
    $stmt = $db->prepare("
        SELECT r.*, e.title, e.date, e.time, e.venue, e.fee, c.name AS club_name, c.category, u.name AS attendee_name, u.email AS attendee_email
        FROM registrations r
        JOIN events e ON e.id = r.event_id
        JOIN clubs c ON c.id = e.club_id
        JOIN users u ON u.id = r.user_id
        WHERE r.id = ? AND (r.user_id = ? OR ? IN ('organizer', 'admin'))
    ");
    $stmt->execute([$reg_id, $current_user['id'], $current_user['role']]);
} else {
    set_flash('err', 'Invalid ticket token or ID.');
    redirect('index.php');
}

$ticket = $stmt->fetch();

if (!$ticket) {
    set_flash('err', 'Ticket not found.');
    redirect('index.php');
}

$page_title = 'Ticket Pass — ' . $ticket['title'];
$isCheckedIn = ((int)$ticket['attendance'] === 1);
?>

<div class="section" style="max-width: 760px;">
    <!-- Action buttons for user -->
    <div class="no-print" style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 24px; flex-wrap: wrap; gap: 10px;">
        <a href="dashboard.php" class="btn btn-outline btn-sm">&larr; Back to Dashboard</a>
        <div style="display: flex; gap: 8px; flex-wrap: wrap;">
            <a href="calendar_ics.php?event_id=<?= (int)$ticket['event_id'] ?>" class="btn btn-secondary btn-sm">📅 Add to Calendar (.ics)</a>
            <?php if ($isCheckedIn): ?>
                <a href="certificate.php?token=<?= urlencode($ticket['qr_token']) ?>" class="btn btn-success btn-sm">🎓 Download Certificate</a>
            <?php endif; ?>
            <button type="button" onclick="window.print()" class="btn btn-primary btn-sm">🖨️ Print / Save PDF</button>
        </div>
    </div>

    <!-- Ticket Pass Card -->
    <div class="ticket-pass ticket-print-wrapper" style="box-shadow: var(--shadow-lg);">
        <!-- Top Header -->
        <div class="ticket-pass-header" style="display: flex; justify-content: space-between; align-items: center;">
            <div>
                <span style="font-size: 11px; font-weight: 800; color: var(--accent); text-transform: uppercase; letter-spacing: 1px;">
                    Official Admission Pass
                </span>
                <h3 style="font-size: 22px;"><?= e($ticket['title']) ?></h3>
                <span>Presented by <?= e($ticket['club_name']) ?></span>
            </div>

            <div style="text-align: right;">
                <span class="role-pill <?= $isCheckedIn ? 'admin' : 'user' ?>" style="font-size: 11px; padding: 4px 10px;">
                    <?= $isCheckedIn ? '✓ CHECKED-IN' : 'VALID PASS' ?>
                </span>
            </div>
        </div>

        <!-- Main Body -->
        <div class="ticket-pass-body" style="align-items: center;">
            <!-- Left: QR Code -->
            <div class="ticket-qr-area" style="width: 170px; text-align: center;">
                <div id="ticketQRElement" style="margin-bottom: 10px;"></div>
                <div style="font-family: monospace; font-size: 11px; font-weight: 800; letter-spacing: 1px; color: var(--ink);">
                    <?= substr(strtoupper($ticket['qr_token']), 0, 8) ?>
                </div>
                <span style="font-size: 9px; color: var(--ink-muted); text-transform: uppercase;">Scan at Check-in Desk</span>
            </div>

            <!-- Right: Details -->
            <div class="ticket-details">
                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 14px;">
                    <div class="ticket-detail-item">
                        <label>Date & Time</label>
                        <b><?= format_date($ticket['date']) ?></b><br>
                        <small style="color: var(--ink-muted);"><?= format_time($ticket['time']) ?></small>
                    </div>

                    <div class="ticket-detail-item">
                        <label>Venue</label>
                        <b><?= e($ticket['venue']) ?></b>
                    </div>

                    <div class="ticket-detail-item">
                        <label>Attendee Name</label>
                        <b><?= e($ticket['attendee_name']) ?></b><br>
                        <small style="color: var(--ink-muted);"><?= e($ticket['attendee_email']) ?></small>
                    </div>

                    <div class="ticket-detail-item">
                        <label>Payment & Fee</label>
                        <b><?= format_currency($ticket['amount']) ?></b>
                        <span class="role-pill <?= str_starts_with((string)$ticket['payment_status'], 'paid') ? 'organizer' : 'user' ?>">
                            <?= strtoupper(e($ticket['payment_status'])) ?>
                        </span>
                    </div>
                </div>

                <?php if ($ticket['transaction_id'] || !empty($ticket['payment_method']) || !empty($ticket['attendee_phone'])): ?>
                    <div style="margin-top: 14px; background: var(--surface-alt); padding: 8px 12px; border-radius: var(--radius-sm); font-size: 11px; display: flex; gap: 14px; flex-wrap: wrap;">
                        <?php if ($ticket['transaction_id']): ?>
                            <span><span style="color: var(--ink-muted);">Txn Ref:</span> <code style="font-weight: 700;"><?= e($ticket['transaction_id']) ?></code></span>
                        <?php endif; ?>
                        <?php if (!empty($ticket['payment_method'])): ?>
                            <span><span style="color: var(--ink-muted);">Method:</span> <b><?= e($ticket['payment_method']) ?></b></span>
                        <?php endif; ?>
                        <?php if (!empty($ticket['attendee_phone'])): ?>
                            <span><span style="color: var(--ink-muted);">Contact:</span> <b><?= e($ticket['attendee_phone']) ?></b></span>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Footer -->
        <div class="ticket-pass-footer">
            <span style="font-size: 12px; color: var(--ink-muted);">
                Issued: <?= format_date($ticket['created_at']) ?> • Ticket #EVT-<?= $ticket['id'] ?>-<?= strtoupper(substr($ticket['qr_token'], 0, 4)) ?>
            </span>
            <span style="font-size: 12px; font-weight: 700; color: <?= $isCheckedIn ? 'var(--success)' : 'var(--primary)' ?>;">
                <?= $isCheckedIn ? 'Checked in: ' . format_time($ticket['attended_at'] ?? 'now') : '• Present this pass at entry' ?>
            </span>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    new QRCode(document.getElementById("ticketQRElement"), {
        text: "LOCAL_EVENT:<?= e($ticket['qr_token']) ?>",
        width: 140,
        height: 140
    });
});
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
