<?php
/**
 * LocalEvent Portal - Verified Participation E-Certificate
 */

require_once __DIR__ . '/includes/header.php';

$token = trim((string)($_GET['token'] ?? ''));
if ($token === '') {
    set_flash('err', 'Certificate token is missing.');
    redirect('index.php');
}

$stmt = $db->prepare("
    SELECT r.*, e.title, e.date, e.time, e.venue, c.name AS club_name, c.category,
           u.name AS attendee_name, u.department AS attendee_dept, u.email AS attendee_email
    FROM registrations r
    JOIN events e ON e.id = r.event_id
    JOIN clubs c ON c.id = e.club_id
    JOIN users u ON u.id = r.user_id
    WHERE r.qr_token = ? AND (r.status IS NULL OR r.status != 'cancelled')
    LIMIT 1
");
$stmt->execute([$token]);
$cert = $stmt->fetch();

if (!$cert) {
    set_flash('err', 'Certificate record not found.');
    redirect('index.php');
}

if ((int)$cert['attendance'] !== 1) {
    set_flash('info', 'Your participation certificate unlocks automatically once your QR ticket is checked in at the event desk.');
    redirect('ticket.php?token=' . urlencode($token));
}

$certCode = 'CERT-' . (int)$cert['id'] . '-' . strtoupper(substr($cert['qr_token'], 0, 6));
$verifyUrl = get_portal_base_url() . '/certificate.php?token=' . urlencode($cert['qr_token']);
$page_title = 'Participation Certificate — ' . $cert['title'];
?>

<div class="section" style="max-width: 920px;">
    <div class="no-print" style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 24px; flex-wrap: wrap; gap: 12px;">
        <a href="ticket.php?token=<?= urlencode($token) ?>" class="btn btn-outline btn-sm">&larr; Back to Ticket Pass</a>
        <div style="display: flex; gap: 10px;">
            <button type="button" class="btn btn-secondary btn-sm" onclick="navigator.clipboard?.writeText(window.location.href).then(()=>window.showInteractiveToast ? showInteractiveToast('Certificate link copied!') : alert('Certificate link copied!'))">🔗 Copy Verify Link</button>
            <button type="button" onclick="window.print()" class="btn btn-primary btn-sm">🖨️ Print / Save Certificate PDF</button>
        </div>
    </div>

    <div class="ticket-print-wrapper" style="background: #ffffff; border: 3px solid #4f46e5; border-radius: 22px; padding: 14px; box-shadow: var(--shadow-lg);">
        <div style="border: 1.5px dashed #a5b4fc; border-radius: 16px; padding: 44px 36px; text-align: center; background: radial-gradient(circle at top right, rgba(124, 58, 237, 0.06), transparent 45%), radial-gradient(circle at bottom left, rgba(37, 99, 235, 0.06), transparent 45%), #ffffff;">
            <div style="display: inline-flex; align-items: center; gap: 8px; padding: 6px 16px; border-radius: 9999px; background: linear-gradient(135deg, #eff6ff, #f5f3ff); border: 1px solid #c7d2fe; color: #4338ca; font-size: 12px; font-weight: 800; text-transform: uppercase; letter-spacing: 1.2px; margin-bottom: 18px;">
                🎓 Official Campus Verification
            </div>

            <h1 style="font-size: clamp(26px, 4vw, 38px); font-weight: 900; letter-spacing: -0.6px; color: #0f172a; margin-bottom: 8px;">
                Certificate of Participation
            </h1>
            <p style="font-size: 14px; color: var(--ink-muted); margin-bottom: 24px;">
                This certifies that the student below actively attended and checked in at the verified campus session
            </p>

            <h2 style="font-size: clamp(24px, 3.6vw, 34px); font-weight: 900; background: linear-gradient(135deg, #2563eb, #7c3aed); -webkit-background-clip: text; background-clip: text; color: transparent; margin-bottom: 6px;">
                <?= e($cert['attendee_name']) ?>
            </h2>
            <p style="font-size: 13px; color: var(--ink-muted); margin-bottom: 26px;">
                <?= !empty($cert['attendee_dept']) ? e($cert['attendee_dept']) . ' • ' : '' ?><?= e($cert['attendee_email']) ?>
            </p>

            <div style="max-width: 640px; margin: 0 auto 28px; background: #f8faff; border: 1px solid #dbeafe; border-radius: 14px; padding: 20px 24px;">
                <p style="font-size: 12px; font-weight: 800; text-transform: uppercase; color: var(--primary); letter-spacing: 0.6px; margin-bottom: 4px;">
                    <?= e($cert['category']) ?> • <?= e($cert['club_name']) ?>
                </p>
                <h3 style="font-size: 22px; font-weight: 800; color: var(--ink); margin-bottom: 8px;">
                    <?= e($cert['title']) ?>
                </h3>
                <p style="font-size: 13px; color: var(--ink-muted);">
                    📅 <?= format_date($cert['date']) ?> • 📍 <?= e($cert['venue']) ?>
                </p>
            </div>

            <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 20px; border-top: 1px solid var(--line); padding-top: 22px; text-align: left;">
                <div>
                    <p style="font-size: 11px; color: var(--ink-muted); text-transform: uppercase; font-weight: 700;">Certificate Verification ID</p>
                    <code style="font-size: 14px; font-weight: 800; color: var(--primary);"><?= e($certCode) ?></code>
                    <p style="font-size: 12px; color: var(--ink-muted); margin-top: 4px;">
                        Checked in on <?= format_date($cert['attended_at'] ?? $cert['date']) ?>
                    </p>
                </div>

                <div style="display: flex; align-items: center; gap: 14px;">
                    <div id="certQrBox" style="padding: 6px; border: 1px solid var(--line); border-radius: 8px; background: #fff;"></div>
                    <div>
                        <b style="font-size: 13px; display: block; color: var(--ink);">LocalEvent Campus Portal</b>
                        <span style="font-size: 11px; color: var(--ink-muted);">Digitally Verified Attendance</span>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    var box = document.getElementById('certQrBox');
    if (box && typeof QRCode !== 'undefined') {
        new QRCode(box, {
            text: <?= json_encode($verifyUrl) ?>,
            width: 78,
            height: 78
        });
    }
});
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
