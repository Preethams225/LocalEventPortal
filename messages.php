<?php
/**
 * LocalEvent Portal - Direct Messaging & Helpdesk System
 * Supports: Student <-> Club Head, Club Head <-> Admin, and Event Inquiries
 */

require_once __DIR__ . '/includes/header.php';
require_login();

// Handle Message Sending POST
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['msg_action'])) {
    require_valid_csrf('messages.php');
    $msg_action = $_POST['msg_action'];

    if ($msg_action === 'send_direct_message') {
        $receiver_id = (int)($_POST['receiver_id'] ?? 0);
        $club_id = !empty($_POST['club_id']) ? (int)$_POST['club_id'] : null;
        $subject = trim($_POST['subject'] ?? '');
        $message = trim($_POST['message'] ?? '');
        $type = $_POST['type'] ?? 'direct';

        if (empty($message)) {
            set_flash('err', 'Message cannot be empty.');
            redirect('messages.php');
        }

        // If receiver is 0 and type is organizer_to_admin, find admin
        if ($receiver_id === 0 && $type === 'organizer_to_admin') {
            $admin = $db->query("SELECT id FROM users WHERE role = 'admin' LIMIT 1")->fetch();
            $receiver_id = $admin ? (int)$admin['id'] : 1;
        }

        $ins = $db->prepare("
            INSERT INTO messages (sender_id, receiver_id, club_id, type, subject, message)
            VALUES (?, ?, ?, ?, ?, ?)
        ");
        $ins->execute([$current_user['id'], $receiver_id, $club_id, $type, $subject, $message]);

        // Send Notification to Receiver
        create_notification(
            $db,
            $receiver_id,
            'New Message from ' . $current_user['name'],
            'Subject: ' . ($subject ?: 'Direct Message') . ' — ' . substr($message, 0, 80) . '...',
            'messages.php',
            'inquiries'
        );

        set_flash('ok', 'Message sent successfully!');
        redirect('messages.php');
    }

    // Answer an Event Inquiry
    if ($msg_action === 'answer_event_inquiry' && has_role(['organizer', 'admin'])) {
        $inquiry_id = (int)$_POST['inquiry_id'];
        $answer = trim($_POST['answer'] ?? '');

        if (!empty($answer)) {
            $upd = $db->prepare("
                UPDATE event_inquiries 
                SET answer = ?, answered_by = ?, status = 'answered', answered_at = CURRENT_TIMESTAMP 
                WHERE id = ?
            ");
            $upd->execute([$answer, $current_user['id'], $inquiry_id]);

            // Notify Student who asked
            $inq = $db->query("SELECT e.title, i.user_id, i.event_id FROM event_inquiries i JOIN events e ON e.id = i.event_id WHERE i.id = $inquiry_id")->fetch();
            if ($inq) {
                create_notification(
                    $db,
                    $inq['user_id'],
                    'Organizer Replied to Your Event Question',
                    'Your question regarding "' . $inq['title'] . '" was answered: ' . substr($answer, 0, 80) . '...',
                    'event.php?id=' . $inq['event_id'] . '#inquiries',
                    'inquiries'
                );
            }

            set_flash('ok', 'Inquiry answer published.');
        }
        redirect('messages.php');
    }
}

// Fetch available clubs and organizers
$allClubs = $db->query("SELECT c.*, u.name AS head_name, u.email AS head_email FROM clubs c LEFT JOIN users u ON u.id = c.created_by ORDER BY c.name ASC")->fetchAll();
$adminUser = $db->query("SELECT id, name, email FROM users WHERE role = 'admin' LIMIT 1")->fetch();

// Identify Club Head's assigned club (if organizer)
$myAssignedClub = null;
if (has_role('organizer')) {
    $myAssignedClub = get_user_assigned_club($db, $current_user['id']);
}

// Fetch User's Received Messages
$stmtRec = $db->prepare("
    SELECT m.*, u.name AS sender_name, u.role AS sender_role, c.name AS club_name
    FROM messages m
    JOIN users u ON u.id = m.sender_id
    LEFT JOIN clubs c ON c.id = m.club_id
    WHERE m.receiver_id = ?
    ORDER BY m.created_at DESC
");
$stmtRec->execute([$current_user['id']]);
$receivedMessages = $stmtRec->fetchAll();

// Fetch User's Sent Messages
$stmtSent = $db->prepare("
    SELECT m.*, u.name AS receiver_name, u.role AS receiver_role, c.name AS club_name
    FROM messages m
    JOIN users u ON u.id = m.receiver_id
    LEFT JOIN clubs c ON c.id = m.club_id
    WHERE m.sender_id = ?
    ORDER BY m.created_at DESC
");
$stmtSent->execute([$current_user['id']]);
$sentMessages = $stmtSent->fetchAll();

// Fetch Event Inquiries (for Organizer/Admin)
$pendingInquiries = [];
if (has_role(['organizer', 'admin'])) {
    if (has_role('admin')) {
        $inqStmt = $db->query("
            SELECT i.*, e.title AS event_title, u.name AS student_name, u.email AS student_email, c.name AS club_name
            FROM event_inquiries i
            JOIN events e ON e.id = i.event_id
            JOIN users u ON u.id = i.user_id
            JOIN clubs c ON c.id = i.club_id
            ORDER BY i.status ASC, i.created_at DESC
        ");
        $pendingInquiries = $inqStmt->fetchAll();
    } elseif ($myAssignedClub) {
        $inqStmt = $db->prepare("
            SELECT i.*, e.title AS event_title, u.name AS student_name, u.email AS student_email, c.name AS club_name
            FROM event_inquiries i
            JOIN events e ON e.id = i.event_id
            JOIN users u ON u.id = i.user_id
            JOIN clubs c ON c.id = i.club_id
            WHERE i.club_id = ?
            ORDER BY i.status ASC, i.created_at DESC
        ");
        $inqStmt->execute([$myAssignedClub['id']]);
        $pendingInquiries = $inqStmt->fetchAll();
    }
}

$page_title = 'Messaging & Inquiry Center — LocalEvent';
?>

<div class="section tabs-container" style="max-width: 1100px;">
    <div class="section-header">
        <div>
            <p class="eyebrow">Communication Hub</p>
            <h2>Messages & Inquiries</h2>
            <p>Direct communication channels for Students, Club Heads, and Campus Administrators.</p>
        </div>
    </div>

    <!-- Navigation Tabs -->
    <div class="dashboard-nav-tabs">
        <button type="button" class="tab-btn active" data-tab-target="tabInbox">📥 Received Messages (<?= count($receivedMessages) ?>)</button>
        <button type="button" class="tab-btn" data-tab-target="tabCompose">✍️ Compose Message</button>
        <button type="button" class="tab-btn" data-tab-target="tabSent">📤 Sent (<?= count($sentMessages) ?>)</button>
        <?php if (has_role(['organizer', 'admin'])): ?>
            <button type="button" class="tab-btn" data-tab-target="tabEventInquiries">
                ❓ Event Q&A Inquiries (<?= count($pendingInquiries) ?>)
            </button>
        <?php endif; ?>
    </div>

    <!-- TAB 1: Inbox -->
    <div id="tabInbox" class="tab-content active">
        <div style="background: var(--surface); border: 1px solid var(--line); border-radius: var(--radius-md); overflow: hidden; box-shadow: var(--shadow-sm);">
            <?php foreach ($receivedMessages as $msg): ?>
                <div style="padding: 20px 24px; border-bottom: 1px solid var(--line);">
                    <div style="display: flex; justify-content: space-between; align-items: baseline; margin-bottom: 6px;">
                        <div>
                            <span class="role-pill <?= e($msg['sender_role']) ?>" style="font-size: 10px; margin-right: 6px;">
                                <?= strtoupper(e($msg['sender_role'])) ?>
                            </span>
                            <b style="font-size: 15px;"><?= e($msg['sender_name']) ?></b>
                            <?php if ($msg['club_name']): ?>
                                <small style="color: var(--primary); font-weight: 700;">(<?= e($msg['club_name']) ?>)</small>
                            <?php endif; ?>
                        </div>
                        <span style="font-size: 11px; color: var(--ink-light);"><?= format_date($msg['created_at']) ?> <?= format_time($msg['created_at']) ?></span>
                    </div>

                    <h4 style="font-size: 15px; margin-bottom: 6px; color: var(--ink);"><?= e($msg['subject'] ?: '(No Subject)') ?></h4>
                    <p style="font-size: 14px; color: var(--ink-muted); line-height: 1.6; white-space: pre-line;"><?= e($msg['message']) ?></p>

                    <div style="margin-top: 12px;">
                        <button type="button" class="btn btn-outline btn-sm" onclick="replyToUser(<?= $msg['sender_id'] ?>, 'Re: <?= e(addslashes($msg['subject'])) ?>')">
                            ↩️ Reply
                        </button>
                    </div>
                </div>
            <?php endforeach; ?>

            <?php if (!$receivedMessages): ?>
                <div style="text-align: center; padding: 60px 20px; color: var(--ink-muted);">
                    <span style="font-size: 36px; display: block; margin-bottom: 8px;">📭</span>
                    <h3>No received messages yet</h3>
                    <p style="font-size: 13px; margin-top: 4px;">Direct messages sent to you by students, organizers, or administrators will appear here.</p>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- TAB 2: Compose Message -->
    <div id="tabCompose" class="tab-content">
        <div class="form-card" style="margin: 0 auto;">
            <h3 style="font-size: 20px; font-weight: 800; margin-bottom: 6px;">Send a New Message</h3>
            <p style="font-size: 13px; color: var(--ink-muted); margin-bottom: 22px;">
                Connect directly with club heads or campus administration.
            </p>

            <form action="messages.php" method="POST">
                <input type="hidden" name="msg_action" value="send_direct_message">

                <!-- Channel Selector -->
                <div class="form-group">
                    <label>Recipient Channel *</label>
                    <select name="channel_type" id="channelSelector" class="form-control" onchange="adjustRecipientOptions()">
                        <?php if (has_role('user')): ?>
                            <option value="to_club">Message a Club Head / Organizer</option>
                            <option value="to_admin">Message Campus Administrator</option>
                        <?php elseif (has_role('organizer')): ?>
                            <option value="to_admin">Official Request to Campus Administrator</option>
                            <option value="to_club">Message Another Club Head</option>
                        <?php else: ?>
                            <option value="to_club">Message Club Head</option>
                        <?php endif; ?>
                    </select>
                </div>

                <!-- Recipient Dropdown (When messaging a Club Head) -->
                <div class="form-group" id="clubRecipientGroup">
                    <label>Select Club *</label>
                    <select name="club_id_select" id="clubSelectInput" class="form-control" onchange="updateReceiverIdFromClub()">
                        <option value="">-- Choose Club --</option>
                        <?php foreach ($allClubs as $c): ?>
                            <option value="<?= $c['created_by'] ?>" data-club-id="<?= $c['id'] ?>">
                                <?= e($c['name']) ?> (Head: <?= e($c['head_name'] ?? 'Unassigned') ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <input type="hidden" name="receiver_id" id="finalReceiverId" value="">
                <input type="hidden" name="club_id" id="finalClubId" value="">
                <input type="hidden" name="type" id="finalType" value="student_to_club">

                <div class="form-group">
                    <label>Subject / Topic *</label>
                    <input type="text" name="subject" id="subjectInput" class="form-control" placeholder="e.g. Question regarding membership / event query" required>
                </div>

                <div class="form-group">
                    <label>Message Content *</label>
                    <textarea name="message" class="form-control" placeholder="Write your message here in detail..." required></textarea>
                </div>

                <button type="submit" class="btn btn-primary btn-lg full-width">
                    Send Message &rarr;
                </button>
            </form>
        </div>
    </div>

    <!-- TAB 3: Sent Messages -->
    <div id="tabSent" class="tab-content">
        <div style="background: var(--surface); border: 1px solid var(--line); border-radius: var(--radius-md); overflow: hidden; box-shadow: var(--shadow-sm);">
            <?php foreach ($sentMessages as $msg): ?>
                <div style="padding: 20px 24px; border-bottom: 1px solid var(--line);">
                    <div style="display: flex; justify-content: space-between; align-items: baseline; margin-bottom: 6px;">
                        <div>
                            <span style="font-size: 13px; color: var(--ink-muted);">To:</span>
                            <b style="font-size: 15px;"><?= e($msg['receiver_name']) ?></b>
                            <span class="role-pill <?= e($msg['receiver_role']) ?>" style="font-size: 10px;">
                                <?= strtoupper(e($msg['receiver_role'])) ?>
                            </span>
                        </div>
                        <span style="font-size: 11px; color: var(--ink-light);"><?= format_date($msg['created_at']) ?></span>
                    </div>

                    <h4 style="font-size: 14px; margin-bottom: 4px;"><?= e($msg['subject'] ?: '(No Subject)') ?></h4>
                    <p style="font-size: 13px; color: var(--ink-muted); line-height: 1.5; white-space: pre-line;"><?= e($msg['message']) ?></p>
                </div>
            <?php endforeach; ?>

            <?php if (!$sentMessages): ?>
                <div style="text-align: center; padding: 50px 20px; color: var(--ink-muted);">
                    <p>No messages sent yet.</p>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- TAB 4: Event Q&A Inquiries (For Organizers & Admin) -->
    <?php if (has_role(['organizer', 'admin'])): ?>
        <div id="tabEventInquiries" class="tab-content">
            <div class="section-header" style="margin-bottom: 20px;">
                <div>
                    <h3>Questions from Students Regarding Events</h3>
                    <p>Answer student inquiries to help them register with confidence.</p>
                </div>
            </div>

            <div style="display: grid; gap: 18px;">
                <?php foreach ($pendingInquiries as $inq): ?>
                    <div style="background: var(--surface); border: 1px solid var(--line); border-radius: var(--radius-md); padding: 22px; box-shadow: var(--shadow-sm);">
                        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px;">
                            <div>
                                <span class="role-pill <?= $inq['status'] === 'answered' ? 'admin' : 'organizer' ?>">
                                    <?= strtoupper(e($inq['status'])) ?>
                                </span>
                                <b style="font-size: 15px; margin-left: 8px;"><?= e($inq['event_title']) ?></b>
                            </div>
                            <span style="font-size: 11px; color: var(--ink-light);"><?= format_date($inq['created_at']) ?></span>
                        </div>

                        <div style="background: var(--surface-alt); padding: 14px 18px; border-radius: var(--radius-sm); margin-bottom: 14px;">
                            <p style="font-size: 12px; font-weight: 700; color: var(--ink-muted); margin-bottom: 4px;">
                                Asked by: <?= e($inq['student_name']) ?> (<?= e($inq['student_email']) ?>)
                            </p>
                            <p style="font-size: 14px; font-weight: 600; color: var(--ink);">
                                ❓ <?= e($inq['question']) ?>
                            </p>
                        </div>

                        <?php if ($inq['status'] === 'answered'): ?>
                            <div style="background: var(--success-bg); border-left: 4px solid var(--success); padding: 12px 16px; border-radius: 4px;">
                                <b style="font-size: 12px; color: #065f46;">Published Answer:</b>
                                <p style="font-size: 13px; color: #065f46; margin-top: 2px;"><?= e($inq['answer']) ?></p>
                            </div>
                        <?php else: ?>
                            <form action="messages.php" method="POST">
                                <input type="hidden" name="msg_action" value="answer_event_inquiry">
                                <input type="hidden" name="inquiry_id" value="<?= $inq['id'] ?>">

                                <div class="form-group" style="margin-bottom: 10px;">
                                    <textarea name="answer" class="form-control" placeholder="Type official response (this will be published on the event page for students)..." required style="min-height: 80px;"></textarea>
                                </div>

                                <button type="submit" class="btn btn-primary btn-sm">
                                    Publish Answer to Student &rarr;
                                </button>
                            </form>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>

                <?php if (!$pendingInquiries): ?>
                    <div style="text-align: center; padding: 50px 20px; background: var(--surface); border: 1px dashed var(--line); border-radius: var(--radius-md); color: var(--ink-muted);">
                        <p>No student inquiries submitted yet.</p>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>
</div>

<script>
function adjustRecipientOptions() {
    const sel = document.getElementById('channelSelector').value;
    const clubGroup = document.getElementById('clubRecipientGroup');
    const finalType = document.getElementById('finalType');
    const finalReceiver = document.getElementById('finalReceiverId');

    if (sel === 'to_admin') {
        clubGroup.style.display = 'none';
        finalType.value = 'organizer_to_admin';
        finalReceiver.value = '<?= $adminUser ? (int)$adminUser['id'] : 1 ?>';
    } else {
        clubGroup.style.display = 'block';
        finalType.value = 'student_to_club';
        updateReceiverIdFromClub();
    }
}

function updateReceiverIdFromClub() {
    const clubSelect = document.getElementById('clubSelectInput');
    const opt = clubSelect.options[clubSelect.selectedIndex];
    document.getElementById('finalReceiverId').value = opt.value || '0';
    document.getElementById('finalClubId').value = opt.getAttribute('data-club-id') || '';
}

function replyToUser(userId, subjectText) {
    const btn = document.querySelector('[data-tab-target="tabCompose"]');
    if (btn) btn.click();
    document.getElementById('finalReceiverId').value = userId;
    document.getElementById('subjectInput').value = subjectText;
    document.getElementById('clubRecipientGroup').style.display = 'none';
}

document.addEventListener('DOMContentLoaded', adjustRecipientOptions);
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
