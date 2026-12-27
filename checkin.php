<?php
/**
 * LocalEvent Portal - Organizer Attendance & Check-in Desk
 */

require_once __DIR__ . '/includes/header.php';
require_role(['organizer', 'admin']);

// Process Check-in POST
$checkin_result = null;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['action'])) {
    require_valid_csrf('checkin.php' . (isset($_GET['event_id']) ? '?event_id=' . (int)$_GET['event_id'] : ''));
    $action = $_POST['action'];

    if ($action === 'verify_token') {
        $token = trim($_POST['token'] ?? '');
        // Clean token if it was prefixed with LOCAL_EVENT:
        if (str_starts_with($token, 'LOCAL_EVENT:')) {
            $token = substr($token, strlen('LOCAL_EVENT:'));
        }

        $event_id = (int)($_POST['event_id'] ?? 0);

        if (empty($token)) {
            $checkin_result = ['status' => 'err', 'msg' => 'Please enter or scan a valid ticket token.'];
        } else {
            $query = "
                SELECT r.*, e.title AS event_title, u.name AS user_name, u.email AS user_email
                FROM registrations r
                JOIN events e ON e.id = r.event_id
                JOIN clubs c ON c.id = e.club_id
                JOIN users u ON u.id = r.user_id
                WHERE (r.status IS NULL OR r.status != 'cancelled')
                  AND (r.qr_token = ? OR r.qr_token LIKE ? OR r.id = ?)
            ";
            $params = [$token, $token . '%', (int)$token];

            if (!has_role('admin')) {
                $query .= " AND c.created_by = ?";
                $params[] = $current_user['id'];
            }

            if ($event_id > 0) {
                $query .= " AND r.event_id = ?";
                $params[] = $event_id;
            }

            $stmt = $db->prepare($query);
            $stmt->execute($params);
            $reg = $stmt->fetch();

            if (!$reg) {
                $checkin_result = ['status' => 'err', 'msg' => '❌ Invalid ticket! No matching registration found for this event.'];
            } elseif ((int)$reg['attendance'] === 1) {
                $checkin_result = [
                    'status' => 'warn',
                    'msg' => '⚠️ ALREADY CHECKED IN: ' . htmlspecialchars($reg['user_name']) . ' was previously checked in on ' . format_time($reg['attended_at'] ?? 'earlier') . '.',
                    'reg' => $reg
                ];
            } else {
                // Mark checked in
                $update = $db->prepare("UPDATE registrations SET attendance = 1, attended_at = CURRENT_TIMESTAMP WHERE id = ?");
                $update->execute([$reg['id']]);

                $checkin_result = [
                    'status' => 'ok',
                    'msg' => '✅ SUCCESS: Verified admission for ' . htmlspecialchars($reg['user_name']) . ' (' . htmlspecialchars($reg['user_email']) . ')!',
                    'reg' => $reg
                ];
            }
        }
    } elseif ($action === 'toggle_attendance') {
        $reg_id = (int)$_POST['reg_id'];
        $new_val = (int)$_POST['new_val'];
        $attended_at = $new_val ? date('Y-m-d H:i:s') : null;

        if (!has_role('admin')) {
            $ownChk = $db->prepare("
                SELECT r.id FROM registrations r
                JOIN events e ON e.id = r.event_id
                JOIN clubs c ON c.id = e.club_id
                WHERE r.id = ? AND c.created_by = ?
            ");
            $ownChk->execute([$reg_id, $current_user['id']]);
            if (!$ownChk->fetch()) {
                set_flash('err', 'You can only mark attendance for your own club events.');
                redirect('checkin.php');
            }
        }

        $update = $db->prepare("UPDATE registrations SET attendance = ?, attended_at = ? WHERE id = ?");
        $update->execute([$new_val, $attended_at, $reg_id]);

        set_flash('ok', 'Attendee status updated.');
        $redirect_to = 'checkin.php' . (isset($_GET['event_id']) ? '?event_id=' . (int)$_GET['event_id'] : '');
        redirect($redirect_to);
    }
}

// Fetch list of events available to this organizer
if (has_role('admin')) {
    $eventsStmt = $db->query("SELECT e.*, c.name AS club_name FROM events e JOIN clubs c ON c.id = e.club_id ORDER BY e.date DESC");
} else {
    $eventsStmt = $db->prepare("
        SELECT e.*, c.name AS club_name 
        FROM events e 
        JOIN clubs c ON c.id = e.club_id 
        WHERE c.created_by = ?
        ORDER BY e.date DESC
    ");
    $eventsStmt->execute([$current_user['id']]);
}
$myEvents = $eventsStmt->fetchAll();

// Determine selected event
$selected_event_id = isset($_GET['event_id']) ? (int)$_GET['event_id'] : ($myEvents[0]['id'] ?? 0);

// Fetch attendees for selected event
$attendees = [];
$selected_event = null;
$stats = ['total' => 0, 'checked_in' => 0, 'pct' => 0];

if ($selected_event_id > 0) {
    if (has_role('admin')) {
        $eStmt = $db->prepare("SELECT e.*, c.name AS club_name FROM events e JOIN clubs c ON c.id = e.club_id WHERE e.id = ?");
        $eStmt->execute([$selected_event_id]);
    } else {
        $eStmt = $db->prepare("SELECT e.*, c.name AS club_name FROM events e JOIN clubs c ON c.id = e.club_id WHERE e.id = ? AND c.created_by = ?");
        $eStmt->execute([$selected_event_id, $current_user['id']]);
    }
    $selected_event = $eStmt->fetch();

    if ($selected_event) {
        $attStmt = $db->prepare("
            SELECT r.*, u.name AS user_name, u.email AS user_email
            FROM registrations r
            JOIN users u ON u.id = r.user_id
            WHERE r.event_id = ? AND (r.status IS NULL OR r.status != 'cancelled')
            ORDER BY r.attendance DESC, r.created_at ASC
        ");
        $attStmt->execute([$selected_event_id]);
        $attendees = $attStmt->fetchAll();

        $stats['total'] = count($attendees);
        $stats['checked_in'] = count(array_filter($attendees, fn($a) => (int)$a['attendance'] === 1));
        $stats['pct'] = $stats['total'] > 0 ? round(($stats['checked_in'] / $stats['total']) * 100) : 0;
    }
}

$page_title = 'Attendance Check-in Desk — LocalEvent';
?>

<div class="section" style="max-width: 1200px;">
    <div class="section-header">
        <div>
            <p class="eyebrow">Gate & Check-in Control</p>
            <h2>Attendance Desk</h2>
            <p>Scan ticket QR codes or verify attendee passes in real time.</p>
        </div>

        <?php if ($selected_event_id > 0): ?>
            <div>
                <a href="export_attendees.php?event_id=<?= $selected_event_id ?>" class="btn btn-secondary btn-sm">
                    📥 Export Attendee Roster (CSV)
                </a>
            </div>
        <?php endif; ?>
    </div>

    <!-- Event Selector Toolbar -->
    <div class="filter-bar" style="margin-bottom: 24px;">
        <form method="GET" action="checkin.php" style="display: flex; gap: 16px; align-items: center; width: 100%; flex-wrap: wrap;">
            <label style="font-weight: 700; font-size: 14px;">Select Event Session:</label>
            <select name="event_id" class="form-control" style="max-width: 480px;" onchange="this.form.submit()">
                <?php foreach ($myEvents as $ev): ?>
                    <option value="<?= $ev['id'] ?>" <?= $ev['id'] == $selected_event_id ? 'selected' : '' ?>>
                        <?= e($ev['title']) ?> (<?= format_date($ev['date']) ?>) — <?= e($ev['club_name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="btn btn-primary btn-sm">Switch Event</button>
        </form>
    </div>

    <?php if ($selected_event): ?>
        <!-- Statistics Bar -->
        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 16px; margin-bottom: 28px;">
            <div class="stat-box">
                <b><?= $stats['total'] ?> / <?= $selected_event['capacity'] ?></b>
                <span>Total Registrations</span>
            </div>
            <div class="stat-box">
                <b style="color: var(--success);"><?= $stats['checked_in'] ?></b>
                <span>Checked In</span>
            </div>
            <div class="stat-box">
                <b style="color: var(--primary);"><?= $stats['pct'] ?>%</b>
                <span>Attendance Turnout</span>
            </div>
        </div>

        <!-- Scanner & Verification Box -->
        <div style="display: grid; grid-template-columns: 1.2fr 1fr; gap: 24px; margin-bottom: 36px; align-items: start;">
            <!-- Verification Input -->
            <div style="background: var(--surface); border: 1px solid var(--line); border-radius: var(--radius-md); padding: 26px; box-shadow: var(--shadow-sm);">
                <h3 style="font-size: 18px; font-weight: 800; margin-bottom: 12px;">Scan or Enter Ticket Token</h3>
                <p style="font-size: 13px; color: var(--ink-muted); margin-bottom: 18px;">
                    Use a handheld USB barcode/QR scanner or paste the ticket code below.
                </p>

                <form action="checkin.php?event_id=<?= $selected_event_id ?>" method="POST" id="verifyForm">
                    <input type="hidden" name="action" value="verify_token">
                    <input type="hidden" name="event_id" value="<?= $selected_event_id ?>">

                    <div class="form-group">
                        <input 
                            type="text" 
                            name="token" 
                            id="tokenInput" 
                            class="form-control" 
                            placeholder="e.g. 5f8a29b4... or scan barcode" 
                            autofocus 
                            required
                            style="font-size: 16px; font-family: monospace;"
                        >
                    </div>

                    <button type="submit" class="btn btn-primary full-width">
                        Verify & Admit Attendee &rarr;
                    </button>
                </form>

                <!-- Webcam QR Scanner -->
                <div style="margin-top: 18px; border-top: 1px dashed var(--line); padding-top: 16px;">
                    <div style="display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap;">
                        <span style="font-size: 13px; font-weight: 700; color: var(--ink);">📷 Live Camera QR Scanner</span>
                        <button type="button" id="toggleCameraScanBtn" class="btn btn-secondary btn-sm" onclick="toggleWebcamScanner()">Start Camera Scan</button>
                    </div>
                    <div id="qrCameraReader" style="display: none; margin-top: 12px; border-radius: 12px; overflow: hidden; border: 1px solid var(--line);"></div>
                    <p id="qrCameraStatus" class="form-hint" style="margin-top: 6px;">Point any phone or student QR ticket pass at your webcam to check in automatically.</p>
                </div>

                <!-- Checkin Result Banner -->
                <?php if ($checkin_result): ?>
                    <div style="margin-top: 18px; padding: 14px 18px; border-radius: var(--radius-sm); font-weight: 700; font-size: 14px;
                        background: <?= $checkin_result['status'] === 'ok' ? 'var(--success-bg)' : ($checkin_result['status'] === 'warn' ? 'var(--warning-bg)' : 'var(--danger-bg)') ?>;
                        color: <?= $checkin_result['status'] === 'ok' ? '#065f46' : ($checkin_result['status'] === 'warn' ? '#92400e' : '#991b1b') ?>;
                        border: 1px solid <?= $checkin_result['status'] === 'ok' ? '#a7f3d0' : ($checkin_result['status'] === 'warn' ? '#fde68a' : '#fecaca') ?>;">
                        <?= $checkin_result['msg'] ?>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Quick Instructions & Scanner Tips -->
            <div style="background: var(--surface-alt); border: 1px solid var(--line); border-radius: var(--radius-md); padding: 26px;">
                <h4 style="font-size: 16px; font-weight: 800; margin-bottom: 10px;">Check-in Desk Guidelines</h4>
                <ul style="font-size: 13px; color: var(--ink-muted); line-height: 1.8; padding-left: 20px;">
                    <li>Each ticket token is unique to the participant and event.</li>
                    <li>Scanning a ticket marks it as checked-in and timestamps entry.</li>
                    <li>If an attendee does not have their phone, you can search for them by name in the roster below and manually check them in.</li>
                </ul>
            </div>
        </div>

        <!-- Live Attendee Roster -->
        <div style="background: var(--surface); border: 1px solid var(--line); border-radius: var(--radius-md); padding: 26px; box-shadow: var(--shadow-sm);">
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; flex-wrap: wrap; gap: 12px;">
                <h3 style="font-size: 20px; font-weight: 800;">Registered Attendee Roster (<?= count($attendees) ?>)</h3>
                <input type="text" id="rosterSearchInput" placeholder="Filter attendees by name..." class="form-control" style="max-width: 280px; padding: 8px 12px; font-size: 13px;">
            </div>

            <div class="table-responsive">
                <table class="data-table" id="rosterTable">
                    <thead>
                        <tr>
                            <th>Status</th>
                            <th>Attendee</th>
                            <th>Ticket Token</th>
                            <th>Payment</th>
                            <th>Entry Timestamp</th>
                            <th>Manual Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($attendees as $att): ?>
                            <?php $checked = ((int)$att['attendance'] === 1); ?>
                            <tr class="roster-row" data-name="<?= strtolower(e($att['user_name'])) ?>" data-email="<?= strtolower(e($att['user_email'])) ?>">
                                <td>
                                    <span class="role-pill <?= $checked ? 'admin' : 'user' ?>" style="font-size: 11px;">
                                        <?= $checked ? '✓ Present' : 'Pending' ?>
                                    </span>
                                </td>
                                <td>
                                    <b><?= e($att['user_name']) ?></b><br>
                                    <small style="color: var(--ink-muted);"><?= e($att['user_email']) ?></small>
                                </td>
                                <td>
                                    <code style="font-size: 11px;"><?= substr(e($att['qr_token']), 0, 10) ?>...</code>
                                </td>
                                <td>
                                    <span class="role-pill <?= str_starts_with((string)$att['payment_status'], 'paid') ? 'organizer' : 'user' ?>">
                                        <?= strtoupper(e($att['payment_status'])) ?>
                                    </span>
                                </td>
                                <td>
                                    <?= $checked ? format_time($att['attended_at'] ?? 'now') : '—' ?>
                                </td>
                                <td>
                                    <form action="checkin.php?event_id=<?= $selected_event_id ?>" method="POST" style="margin: 0;">
                                        <input type="hidden" name="action" value="toggle_attendance">
                                        <input type="hidden" name="reg_id" value="<?= $att['id'] ?>">
                                        <input type="hidden" name="new_val" value="<?= $checked ? 0 : 1 ?>">
                                        <button type="submit" class="btn btn-sm <?= $checked ? 'btn-outline' : 'btn-primary' ?>">
                                            <?= $checked ? 'Mark Absent' : 'Check In' ?>
                                        </button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>

                        <?php if (!$attendees): ?>
                            <tr>
                                <td colspan="6" style="text-align: center; padding: 30px; color: var(--ink-muted);">
                                    No registrations yet for this event session.
                                </td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php else: ?>
        <div style="text-align: center; padding: 60px 20px; background: var(--surface); border: 1px dashed var(--line); border-radius: var(--radius-md);">
            <h3>No managed events found</h3>
            <p style="color: var(--ink-muted); margin-top: 6px;">Create an event from the Organizer Dashboard to begin tracking attendance.</p>
            <a href="dashboard.php#create-event" class="btn btn-primary" style="margin-top: 14px;">+ Create Event</a>
        </div>
    <?php endif; ?>
</div>

<script src="https://unpkg.com/html5-qrcode@2.3.8/html5-qrcode.min.js"></script>
<script>
// Filter roster table by name / email
document.getElementById('rosterSearchInput')?.addEventListener('input', function(e) {
    const q = e.target.value.toLowerCase().trim();
    document.querySelectorAll('.roster-row').forEach(function(row) {
        const name = row.getAttribute('data-name') || '';
        const email = row.getAttribute('data-email') || '';
        row.style.display = (!q || name.includes(q) || email.includes(q)) ? '' : 'none';
    });
});

let qrScannerInstance = null;
let qrCameraRunning = false;

window.toggleWebcamScanner = async function () {
    const readerEl = document.getElementById('qrCameraReader');
    const btn = document.getElementById('toggleCameraScanBtn');
    const statusEl = document.getElementById('qrCameraStatus');
    if (!readerEl || !btn) return;

    if (qrCameraRunning && qrScannerInstance) {
        try { await qrScannerInstance.stop(); } catch (e) {}
        qrCameraRunning = false;
        readerEl.style.display = 'none';
        btn.textContent = 'Start Camera Scan';
        if (statusEl) statusEl.textContent = 'Camera scanner stopped.';
        return;
    }

    if (typeof window.Html5Qrcode === 'undefined') {
        if (statusEl) statusEl.textContent = 'Camera scanner library unavailable offline. Use manual token or USB scanner above.';
        return;
    }

    readerEl.style.display = 'block';
    btn.textContent = 'Stop Camera Scan';
    if (statusEl) statusEl.textContent = 'Requesting camera permission...';

    try {
        qrScannerInstance = new Html5Qrcode('qrCameraReader');
        await qrScannerInstance.start(
            { facingMode: 'environment' },
            { fps: 10, qrbox: { width: 220, height: 220 } },
            function (decodedText) {
                const tokenField = document.getElementById('tokenInput');
                const form = document.getElementById('verifyForm');
                if (tokenField && form) {
                    tokenField.value = decodedText.trim();
                    if (statusEl) statusEl.textContent = 'QR detected! Verifying ticket...';
                    qrScannerInstance.stop().catch(function(){});
                    qrCameraRunning = false;
                    form.submit();
                }
            },
            function () {}
        );
        qrCameraRunning = true;
        if (statusEl) statusEl.textContent = 'Camera active — hold QR pass in the frame.';
    } catch (err) {
        qrCameraRunning = false;
        readerEl.style.display = 'none';
        btn.textContent = 'Start Camera Scan';
        if (statusEl) statusEl.textContent = 'Unable to access camera (' + (err && err.message ? err.message : 'permission denied or no camera') + ').';
    }
};
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
