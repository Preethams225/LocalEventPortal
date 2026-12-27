<?php
/**
 * LocalEvent Portal - Invitation Management & RSVP System
 */

require_once __DIR__ . '/includes/header.php';

$token = trim($_GET['token'] ?? '');

// Handle RSVP response (via token or logged-in user)
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['invite_action'])) {
    require_valid_csrf('invitations.php');
    $act = $_POST['invite_action'];

    if ($act === 'respond_rsvp') {
        $invite_id = (int)($_POST['invite_id'] ?? 0);
        $invite_token = trim($_POST['invite_token'] ?? '');
        $rsvp = $_POST['rsvp_status'] ?? 'pending';
        if (!in_array($rsvp, ['accepted', 'maybe', 'declined'], true)) {
            $rsvp = 'pending';
        }

        if ($invite_token !== '') {
            $stmt = $db->prepare("SELECT i.*, e.title AS event_title, e.id AS event_id FROM event_invitations i JOIN events e ON e.id = i.event_id WHERE i.invite_token = ?");
            $stmt->execute([$invite_token]);
            $inv = $stmt->fetch();
        } else {
            require_login('invitations.php');
            $stmt = $db->prepare("SELECT i.*, e.title AS event_title, e.id AS event_id FROM event_invitations i JOIN events e ON e.id = i.event_id WHERE i.id = ? AND (i.recipient_user_id = ? OR LOWER(i.recipient_email) = LOWER(?))");
            $stmt->execute([$invite_id, $current_user['id'], $current_user['email']]);
            $inv = $stmt->fetch();
        }

        if ($inv) {
            $db->prepare("UPDATE event_invitations SET rsvp_status = ?, responded_at = CURRENT_TIMESTAMP WHERE id = ?")->execute([$rsvp, $inv['id']]);
            // Notify sender
            create_notification(
                $db,
                $inv['sender_id'],
                'RSVP Update: ' . $inv['event_title'],
                ($current_user ? $current_user['name'] : $inv['recipient_email']) . ' responded "' . strtoupper($rsvp) . '" to your invitation.',
                'invitations.php',
                'events'
            );
            set_flash('ok', 'Your RSVP (' . strtoupper($rsvp) . ') for "' . htmlspecialchars($inv['event_title']) . '" has been recorded!');
        }
        redirect($invite_token !== '' ? 'invitations.php?token=' . urlencode($invite_token) : 'invitations.php');
    }

    if ($act === 'send_invitations' && has_role(['organizer', 'admin'])) {
        require_login();
        $event_id = (int)($_POST['event_id'] ?? 0);
        $audience = $_POST['audience'] ?? 'specific';
        $emails_raw = trim($_POST['recipient_emails'] ?? '');
        $personal_note = trim($_POST['personal_note'] ?? '');

        $evStmt = $db->prepare("SELECT e.*, c.created_by AS head_id FROM events e JOIN clubs c ON c.id = e.club_id WHERE e.id = ? AND e.status = 'approved'");
        $evStmt->execute([$event_id]);
        $ev = $evStmt->fetch();

        if (!$ev || (has_role('organizer') && !has_role('admin') && (int)$ev['head_id'] !== (int)$current_user['id'])) {
            set_flash('err', 'Select an approved event you are authorized to invite people to.');
            redirect('invitations.php');
        }

        $recipients = []; // [email => user_id|null]
        if ($audience === 'followers') {
            $fStmt = $db->prepare("SELECT u.id, u.email FROM club_followers f JOIN users u ON u.id = f.user_id WHERE f.club_id = ?");
            $fStmt->execute([$ev['club_id']]);
            foreach ($fStmt->fetchAll() as $u) {
                $recipients[strtolower($u['email'])] = (int)$u['id'];
            }
        } elseif ($audience === 'all_students') {
            $uRows = $db->query("SELECT id, email FROM users WHERE role = 'user'")->fetchAll();
            foreach ($uRows as $u) {
                $recipients[strtolower($u['email'])] = (int)$u['id'];
            }
        } else {
            $parts = preg_split('/[\s,;]+/', $emails_raw);
            foreach ($parts as $em) {
                $em = strtolower(trim($em));
                if (filter_var($em, FILTER_VALIDATE_EMAIL)) {
                    $uChk = $db->prepare("SELECT id FROM users WHERE LOWER(email) = ?");
                    $uChk->execute([$em]);
                    $uid = $uChk->fetchColumn();
                    $recipients[$em] = $uid ? (int)$uid : null;
                }
            }
        }

        if (!$recipients) {
            set_flash('err', 'No valid recipient emails found for the selected audience.');
            redirect('invitations.php');
        }

        $sentCount = 0;
        $chkDup = $db->prepare("SELECT id FROM event_invitations WHERE event_id = ? AND LOWER(recipient_email) = LOWER(?)");
        $insInv = $db->prepare("INSERT INTO event_invitations (event_id, sender_id, recipient_user_id, recipient_email, invite_token, personal_note) VALUES (?, ?, ?, ?, ?, ?)");

        foreach ($recipients as $email => $uid) {
            $chkDup->execute([$event_id, $email]);
            if ($chkDup->fetch()) {
                continue;
            }
            $tok = generate_token(12);
            $insInv->execute([$event_id, $current_user['id'], $uid, $email, $tok, $personal_note]);
            $sentCount++;

            if ($uid) {
                create_notification(
                    $db,
                    $uid,
                    '📩 Event Invitation: ' . $ev['title'],
                    $current_user['name'] . ' invited you to "' . $ev['title'] . '" on ' . format_date($ev['date']) . '. Open Invitations to RSVP!',
                    'invitations.php?token=' . urlencode($tok),
                    'events'
                );
            }
        }

        set_flash('ok', "Sent $sentCount invitation(s) for \"" . htmlspecialchars($ev['title']) . "\"!");
        redirect('invitations.php');
    }
}

// Token-based single invitation view (accessible directly from link)
$tokenInvite = null;
if ($token !== '') {
    $tStmt = $db->prepare("
        SELECT i.*, e.title AS event_title, e.description AS event_desc, e.date, e.time, e.venue, e.fee,
               c.name AS club_name, u.name AS sender_name
        FROM event_invitations i
        JOIN events e ON e.id = i.event_id
        JOIN clubs c ON c.id = e.club_id
        JOIN users u ON u.id = i.sender_id
        WHERE i.invite_token = ?
    ");
    $tStmt->execute([$token]);
    $tokenInvite = $tStmt->fetch();
}

if (!$tokenInvite) {
    require_login();
}

$receivedInvites = [];
$managedEvents = [];
$sentInvites = [];

if ($current_user) {
    $rStmt = $db->prepare("
        SELECT i.*, e.title AS event_title, e.date, e.time, e.venue, e.fee, c.name AS club_name, u.name AS sender_name
        FROM event_invitations i
        JOIN events e ON e.id = i.event_id
        JOIN clubs c ON c.id = e.club_id
        JOIN users u ON u.id = i.sender_id
        WHERE i.recipient_user_id = ? OR LOWER(i.recipient_email) = LOWER(?)
        ORDER BY i.created_at DESC
    ");
    $rStmt->execute([$current_user['id'], $current_user['email']]);
    $receivedInvites = $rStmt->fetchAll();

    if (has_role('admin')) {
        $managedEvents = $db->query("SELECT e.*, c.name AS club_name FROM events e JOIN clubs c ON c.id = e.club_id WHERE e.status = 'approved' ORDER BY e.date DESC")->fetchAll();
        $sentInvites = $db->query("
            SELECT i.*, e.title AS event_title, e.date, u.name AS recipient_name
            FROM event_invitations i
            JOIN events e ON e.id = i.event_id
            LEFT JOIN users u ON u.id = i.recipient_user_id
            ORDER BY i.created_at DESC
            LIMIT 50
        ")->fetchAll();
    } elseif (has_role('organizer')) {
        $meStmt = $db->prepare("SELECT e.*, c.name AS club_name FROM events e JOIN clubs c ON c.id = e.club_id WHERE c.created_by = ? AND e.status = 'approved' ORDER BY e.date DESC");
        $meStmt->execute([$current_user['id']]);
        $managedEvents = $meStmt->fetchAll();

        $siStmt = $db->prepare("
            SELECT i.*, e.title AS event_title, e.date, u.name AS recipient_name
            FROM event_invitations i
            JOIN events e ON e.id = i.event_id
            JOIN clubs c ON c.id = e.club_id
            LEFT JOIN users u ON u.id = i.recipient_user_id
            WHERE c.created_by = ?
            ORDER BY i.created_at DESC
            LIMIT 50
        ");
        $siStmt->execute([$current_user['id']]);
        $sentInvites = $siStmt->fetchAll();
    }
}

$page_title = 'Invitation Management & RSVP — LocalEvent';
?>

<div class="section" style="max-width: 1100px;">
    <div class="section-header">
        <div>
            <p class="eyebrow">Invitation Management</p>
            <h2>Event Invitations &amp; RSVP</h2>
            <p>Send formal event invites, track RSVP responses, and confirm attendance.</p>
        </div>
        <a href="dashboard.php" class="btn btn-outline btn-sm">&larr; Dashboard</a>
    </div>

    <?php if ($tokenInvite): ?>
        <div style="background: var(--surface); border: 2px solid var(--primary); border-radius: var(--radius-md); padding: 28px; margin-bottom: 30px; box-shadow: var(--shadow-md);">
            <span class="role-pill organizer" style="margin-bottom: 8px; display: inline-block;">OFFICIAL INVITATION</span>
            <h3 style="font-size: 24px; font-weight: 900; margin-bottom: 6px;"><?= e($tokenInvite['event_title']) ?></h3>
            <p style="font-size: 14px; color: var(--ink-muted); margin-bottom: 12px;">
                Hosted by <b><?= e($tokenInvite['club_name']) ?></b> • Invited by <b><?= e($tokenInvite['sender_name']) ?></b>
            </p>
            <?php if (!empty($tokenInvite['personal_note'])): ?>
                <div style="background: var(--primary-light); border-left: 3px solid var(--primary); padding: 12px 16px; border-radius: 4px; margin-bottom: 14px; font-size: 14px;">
                    "<?= e($tokenInvite['personal_note']) ?>"
                </div>
            <?php endif; ?>
            <div style="display: flex; gap: 18px; flex-wrap: wrap; font-size: 13px; margin-bottom: 18px;">
                <span>📅 <?= format_date($tokenInvite['date']) ?> at <?= format_time($tokenInvite['time']) ?></span>
                <span>📍 <?= e($tokenInvite['venue']) ?></span>
                <span>🎟️ <?= format_currency($tokenInvite['fee']) ?></span>
                <span>Current RSVP: <b style="text-transform: uppercase; color: var(--primary);"><?= e($tokenInvite['rsvp_status']) ?></b></span>
            </div>

            <form action="invitations.php?token=<?= urlencode($tokenInvite['invite_token']) ?>" method="POST" style="display: flex; gap: 10px; flex-wrap: wrap;">
                <input type="hidden" name="invite_action" value="respond_rsvp">
                <input type="hidden" name="invite_token" value="<?= e($tokenInvite['invite_token']) ?>">
                <button type="submit" name="rsvp_status" value="accepted" class="btn btn-success btn-sm">✅ Accept RSVP</button>
                <button type="submit" name="rsvp_status" value="maybe" class="btn btn-secondary btn-sm">🤔 Maybe</button>
                <button type="submit" name="rsvp_status" value="declined" class="btn btn-danger btn-sm">❌ Decline</button>
                <a href="event.php?id=<?= $tokenInvite['event_id'] ?>" class="btn btn-primary btn-sm">View Event &amp; Get QR Pass &rarr;</a>
            </form>
        </div>
    <?php endif; ?>

    <?php if (has_role(['organizer', 'admin'])): ?>
        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); gap: 24px; margin-bottom: 36px; align-items: start;">
            <!-- Send Invitation Form -->
            <div class="form-card" style="margin: 0; max-width: none;">
                <h3 style="font-size: 20px; font-weight: 800; margin-bottom: 6px;">Send Event Invitations</h3>
                <p style="font-size: 13px; color: var(--ink-muted); margin-bottom: 18px;">
                    Invite specific attendees, club followers, or all campus students with instant RSVP tracking.
                </p>

                <form action="invitations.php" method="POST">
                    <input type="hidden" name="invite_action" value="send_invitations">

                    <div class="form-group">
                        <label>Select Approved Event *</label>
                        <select name="event_id" class="form-control" required>
                            <?php foreach ($managedEvents as $me): ?>
                                <option value="<?= $me['id'] ?>"><?= e($me['title']) ?> (<?= format_date($me['date']) ?>)</option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-group">
                        <label>Target Audience *</label>
                        <select name="audience" id="inviteAudienceSelect" class="form-control" onchange="document.getElementById('specificEmailsGroup').style.display = (this.value === 'specific' ? 'block' : 'none')">
                            <option value="specific">Specific Email Address(es)</option>
                            <option value="followers">All Followers of Host Club</option>
                            <option value="all_students">All Registered Campus Students</option>
                        </select>
                    </div>

                    <div class="form-group" id="specificEmailsGroup">
                        <label>Recipient Emails (comma-separated) *</label>
                        <input type="text" name="recipient_emails" class="form-control" placeholder="e.g. student@localportal.test, guest@college.edu">
                    </div>

                    <div class="form-group">
                        <label>Personal Invitation Note (Optional)</label>
                        <textarea name="personal_note" class="form-control" placeholder="We would love to have you join our upcoming session!"></textarea>
                    </div>

                    <button type="submit" class="btn btn-primary full-width">📩 Dispatch Invitations &rarr;</button>
                </form>
            </div>

            <!-- Sent Invitations & RSVP Summary -->
            <div style="background: var(--surface); border: 1px solid var(--line); border-radius: var(--radius-md); padding: 24px; box-shadow: var(--shadow-sm);">
                <h3 style="font-size: 20px; font-weight: 800; margin-bottom: 12px;">Sent Invitations &amp; RSVP Status (<?= count($sentInvites) ?>)</h3>
                <div class="table-responsive" style="max-height: 440px; overflow-y: auto;">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Event</th>
                                <th>Recipient</th>
                                <th>RSVP</th>
                                <th>Invite Link</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($sentInvites as $si): ?>
                                <tr>
                                    <td><b><?= e($si['event_title']) ?></b></td>
                                    <td>
                                        <?= e($si['recipient_name'] ?: $si['recipient_email']) ?><br>
                                        <small style="color: var(--ink-muted);"><?= e($si['recipient_email']) ?></small>
                                    </td>
                                    <td>
                                        <span class="role-pill <?= $si['rsvp_status'] === 'accepted' ? 'user' : ($si['rsvp_status'] === 'declined' ? 'admin' : 'organizer') ?>">
                                            <?= strtoupper(e($si['rsvp_status'])) ?>
                                        </span>
                                    </td>
                                    <td>
                                        <a href="invitations.php?token=<?= urlencode($si['invite_token']) ?>" class="btn btn-outline btn-sm">Open</a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            <?php if (!$sentInvites): ?>
                                <tr><td colspan="4" style="text-align: center; padding: 30px; color: var(--ink-muted);">No invitations sent yet.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <!-- Received Invitations (For Logged-in User) -->
    <?php if ($current_user): ?>
        <div style="background: var(--surface); border: 1px solid var(--line); border-radius: var(--radius-md); padding: 24px; box-shadow: var(--shadow-sm);">
            <h3 style="font-size: 20px; font-weight: 800; margin-bottom: 16px;">My Received Invitations (<?= count($receivedInvites) ?>)</h3>
            <div style="display: grid; gap: 14px;">
                <?php foreach ($receivedInvites as $ri): ?>
                    <div style="border: 1px solid var(--line); border-radius: var(--radius-sm); padding: 18px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 14px;">
                        <div>
                            <span class="role-pill <?= $ri['rsvp_status'] === 'accepted' ? 'user' : ($ri['rsvp_status'] === 'declined' ? 'admin' : 'organizer') ?>" style="font-size: 10px;">
                                RSVP: <?= strtoupper(e($ri['rsvp_status'])) ?>
                            </span>
                            <h4 style="font-size: 17px; font-weight: 800; margin-top: 6px;"><?= e($ri['event_title']) ?></h4>
                            <p style="font-size: 13px; color: var(--ink-muted);">
                                From <b><?= e($ri['sender_name']) ?></b> (<?= e($ri['club_name']) ?>) • 📅 <?= format_date($ri['date']) ?> @ <?= e($ri['venue']) ?>
                            </p>
                            <?php if (!empty($ri['personal_note'])): ?>
                                <p style="font-size: 12px; color: var(--ink); margin-top: 4px;">"<?= e($ri['personal_note']) ?>"</p>
                            <?php endif; ?>
                        </div>
                        <form action="invitations.php" method="POST" style="display: flex; gap: 8px; flex-wrap: wrap;">
                            <input type="hidden" name="invite_action" value="respond_rsvp">
                            <input type="hidden" name="invite_id" value="<?= $ri['id'] ?>">
                            <button type="submit" name="rsvp_status" value="accepted" class="btn btn-success btn-sm">Accept</button>
                            <button type="submit" name="rsvp_status" value="maybe" class="btn btn-secondary btn-sm">Maybe</button>
                            <button type="submit" name="rsvp_status" value="declined" class="btn btn-outline btn-sm">Decline</button>
                            <a href="event.php?id=<?= $ri['event_id'] ?>" class="btn btn-primary btn-sm">Event &rarr;</a>
                        </form>
                    </div>
                <?php endforeach; ?>
                <?php if (!$receivedInvites): ?>
                    <p style="text-align: center; padding: 30px; color: var(--ink-muted);">No event invitations received yet.</p>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
