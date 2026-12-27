<?php
/**
 * LocalEvent Portal - Event Details, Registration, Feedback & Event Q&A Inquiry
 */

require_once __DIR__ . '/includes/header.php';

// Handle Event Registration POST
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['action']) && $_POST['action'] === 'register_event') {
    $event_id = (int)($_POST['event_id'] ?? 0);
    require_login('event.php?id=' . $event_id);
    require_valid_csrf('event.php?id=' . $event_id);

    $user_id = $current_user['id'];

    // Fetch event (Must be approved by Admin)
    $stmt = $db->prepare("SELECT * FROM events WHERE id = ? AND status = 'approved'");
    $stmt->execute([$event_id]);
    $event = $stmt->fetch();

    if (!$event) {
        set_flash('err', 'Event not found or is currently awaiting administrative approval.');
        redirect('index.php');
    }

    // Check registration deadline
    $deadline = trim((string)($event['registration_deadline'] ?? ''));
    if ($deadline !== '' && date('Y-m-d') > $deadline) {
        set_flash('err', 'Registration closed on ' . format_date($deadline) . '.');
        redirect('event.php?id=' . $event_id);
    }

    // Check if user already registered (active)
    $checkStmt = $db->prepare("SELECT id, qr_token, status FROM registrations WHERE event_id = ? AND user_id = ?");
    $checkStmt->execute([$event_id, $user_id]);
    $existing = $checkStmt->fetch();

    if ($existing && ($existing['status'] ?? 'confirmed') !== 'cancelled') {
        set_flash('info', 'You are already registered for this event.');
        redirect('ticket.php?token=' . urlencode($existing['qr_token']));
    }

    // Check capacity
    $countStmt = $db->prepare("SELECT COUNT(*) FROM registrations WHERE event_id = ? AND (status IS NULL OR status != 'cancelled')");
    $countStmt->execute([$event_id]);
    $currentAttendees = (int)$countStmt->fetchColumn();

    if ($event['capacity'] > 0 && $currentAttendees >= (int)$event['capacity']) {
        set_flash('err', 'Sorry, this event is completely sold out!');
        redirect('event.php?id=' . $event_id);
    }

    // Process Free Registration (Paid events must complete Razorpay real-time payment)
    $fee = (float)$event['fee'];
    if ($fee > 0) {
        set_flash('err', 'Paid events must be completed through Razorpay real-time checkout.');
        redirect('event.php?id=' . $event_id);
    }
    $payment_status = 'free';
    $payment_method = 'Free Pass';
    $attendee_phone = trim($_POST['phone'] ?? ($current_user['phone'] ?? ''));
    $transaction_id = null;
    $qr_token = bin2hex(random_bytes(16));

    if ($existing && ($existing['status'] ?? '') === 'cancelled') {
        $regStmt = $db->prepare("
            UPDATE registrations
            SET amount = ?, payment_status = ?, payment_method = ?, attendee_phone = ?, transaction_id = ?, qr_token = ?, status = 'confirmed', attendance = 0, attended_at = NULL, created_at = CURRENT_TIMESTAMP
            WHERE id = ?
        ");
        $regStmt->execute([$fee, $payment_status, $payment_method, $attendee_phone, $transaction_id, $qr_token, $existing['id']]);
    } else {
        $regStmt = $db->prepare("
            INSERT INTO registrations (event_id, user_id, amount, payment_status, payment_method, attendee_phone, transaction_id, qr_token, status, attendance)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'confirmed', 0)
        ");
        $regStmt->execute([$event_id, $user_id, $fee, $payment_status, $payment_method, $attendee_phone, $transaction_id, $qr_token]);
    }

    // Send confirmation notification
    create_notification(
        $db,
        $user_id,
        'Ticket Confirmed: ' . $event['title'],
        'Your registration is confirmed. View your digital QR ticket pass anytime in your dashboard.',
        'ticket.php?token=' . urlencode($qr_token),
        'events'
    );

    set_flash('ok', '🎉 Registration confirmed! Your digital QR ticket has been generated.');
    redirect('ticket.php?token=' . urlencode($qr_token));
}

// Handle Registration Cancellation POST
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['action']) && $_POST['action'] === 'cancel_registration') {
    $event_id = (int)($_POST['event_id'] ?? 0);
    require_login('event.php?id=' . $event_id);
    require_valid_csrf('event.php?id=' . $event_id);

    $stmt = $db->prepare("SELECT * FROM registrations WHERE event_id = ? AND user_id = ? AND (status IS NULL OR status != 'cancelled')");
    $stmt->execute([$event_id, $current_user['id']]);
    $reg = $stmt->fetch();

    if (!$reg) {
        set_flash('err', 'No active registration found to cancel.');
        redirect('event.php?id=' . $event_id);
    }

    if ((int)$reg['attendance'] === 1) {
        set_flash('err', 'Cannot cancel a ticket that has already been checked in.');
        redirect('event.php?id=' . $event_id);
    }

    $db->prepare("UPDATE registrations SET status = 'cancelled' WHERE id = ?")->execute([$reg['id']]);
    promote_event_waitlist($db, $event_id);
    create_notification(
        $db,
        $current_user['id'],
        'Registration Cancelled',
        'Your seat reservation has been cancelled and released back to event capacity.',
        'event.php?id=' . $event_id,
        'events'
    );
    set_flash('info', 'Your registration has been cancelled and your seat has been released.');
    redirect('event.php?id=' . $event_id);
}

// Handle Waitlist Join / Leave POST
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['action']) && in_array($_POST['action'], ['join_waitlist', 'leave_waitlist'], true)) {
    $event_id = (int)($_POST['event_id'] ?? 0);
    require_login('event.php?id=' . $event_id);
    require_valid_csrf('event.php?id=' . $event_id);

    if ($_POST['action'] === 'join_waitlist') {
        $evCheck = $db->prepare("SELECT id, title FROM events WHERE id = ? AND status = 'approved'");
        $evCheck->execute([$event_id]);
        $evRow = $evCheck->fetch();
        if ($evRow) {
            db_insert_ignore($db, 'event_waitlist', ['event_id', 'user_id'], [$event_id, $current_user['id']]);
            set_flash('ok', 'Added to the waitlist for "' . htmlspecialchars($evRow['title']) . '". You will be notified if a seat opens!');
        }
    } else {
        $db->prepare("DELETE FROM event_waitlist WHERE event_id = ? AND user_id = ?")->execute([$event_id, $current_user['id']]);
        set_flash('info', 'Removed from the event waitlist.');
    }
    redirect('event.php?id=' . $event_id);
}

// Handle Feedback Submission POST
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['action']) && $_POST['action'] === 'submit_feedback') {
    $event_id = (int)$_POST['event_id'];
    require_login('event.php?id=' . $event_id);
    require_valid_csrf('event.php?id=' . $event_id);

    $rating = (int)($_POST['rating'] ?? 5);
    $comment = trim($_POST['comment'] ?? '');

    if ($rating < 1 || $rating > 5) $rating = 5;

    // Verify user is registered for this event
    $checkReg = $db->prepare("SELECT id FROM registrations WHERE event_id = ? AND user_id = ?");
    $checkReg->execute([$event_id, $current_user['id']]);
    if (!$checkReg->fetch()) {
        set_flash('err', 'Only registered attendees can submit a review.');
        redirect('event.php?id=' . $event_id);
    }

    $stmt = $db->prepare("INSERT INTO feedback (event_id, user_id, rating, comment) VALUES (?, ?, ?, ?)");
    $stmt->execute([$event_id, $current_user['id'], $rating, $comment]);

    set_flash('ok', 'Thank you! Your feedback has been submitted.');
    redirect('event.php?id=' . $event_id . '#reviews');
}

// Handle Event Q&A Inquiry Submission POST
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['action']) && $_POST['action'] === 'submit_inquiry') {
    $event_id = (int)$_POST['event_id'];
    require_login('event.php?id=' . $event_id);
    require_valid_csrf('event.php?id=' . $event_id);

    $club_id = (int)$_POST['club_id'];
    $question = trim($_POST['question'] ?? '');

    if (!empty($question)) {
        $stmt = $db->prepare("INSERT INTO event_inquiries (event_id, club_id, user_id, question, status) VALUES (?, ?, ?, ?, 'open')");
        $stmt->execute([$event_id, $club_id, $current_user['id'], $question]);

        // Notify Club Head
        $headId = (int)$db->query("SELECT created_by FROM clubs WHERE id = $club_id")->fetchColumn();
        if ($headId) {
            create_notification(
                $db,
                $headId,
                'New Question on Your Event',
                $current_user['name'] . ' asked: "' . substr($question, 0, 70) . '..."',
                'messages.php',
                'inquiries'
            );
        }

        set_flash('ok', 'Your question has been sent to the club organizer!');
    }
    redirect('event.php?id=' . $event_id . '#inquiries');
}

// Fetch event details
$event_id = (int)($_GET['id'] ?? 0);
$stmt = $db->prepare("
    SELECT 
        e.*, 
        c.name AS club_name, 
        c.category AS club_category,
        c.description AS club_description,
        c.created_by AS club_head_id,
        u.name AS organizer_name
    FROM events e
    JOIN clubs c ON c.id = e.club_id
    LEFT JOIN users u ON u.id = c.created_by
    WHERE e.id = ?
");
$stmt->execute([$event_id]);
$event = $stmt->fetch();

if (!$event) {
    set_flash('err', 'Event not found.');
    redirect('index.php');
}

$page_title = $event['title'] . ' — LocalEvent';

// Stats & Registrations
$stats = get_event_stats($db, $event['id']);
$capacity = (int)$event['capacity'];
$attendees = $stats['registered_count'];
$isSoldOut = ($capacity > 0 && $attendees >= $capacity);
$pctFilled = $capacity > 0 ? min(100, round(($attendees / $capacity) * 100)) : 0;
$fee = (float)$event['fee'];
$isPaid = $fee > 0;

// Check if current user is registered or on waitlist
$myReg = null;
$onWaitlist = false;
$waitlistCount = (int)$db->query("SELECT COUNT(*) FROM event_waitlist WHERE event_id = " . (int)$event['id'])->fetchColumn();
if ($current_user) {
    $rStmt = $db->prepare("SELECT * FROM registrations WHERE event_id = ? AND user_id = ? AND (status IS NULL OR status != 'cancelled')");
    $rStmt->execute([$event['id'], $current_user['id']]);
    $myReg = $rStmt->fetch();

    $wStmt = $db->prepare("SELECT id FROM event_waitlist WHERE event_id = ? AND user_id = ?");
    $wStmt->execute([$event['id'], $current_user['id']]);
    $onWaitlist = (bool)$wStmt->fetch();
}

$deadline = trim((string)($event['registration_deadline'] ?? ''));
$isDeadlinePassed = ($deadline !== '' && date('Y-m-d') > $deadline);
$hasCoords = has_valid_coordinates($event['latitude'] ?? '', $event['longitude'] ?? '');
$mapUrl = get_map_url($event['latitude'] ?? '', $event['longitude'] ?? '', $event['venue']);

// Fetch Feedback / Reviews
$feedStmt = $db->prepare("
    SELECT f.*, u.name AS user_name, u.role AS user_role
    FROM feedback f
    JOIN users u ON u.id = f.user_id
    WHERE f.event_id = ?
    ORDER BY f.created_at DESC
");
$feedStmt->execute([$event['id']]);
$reviews = $feedStmt->fetchAll();

// Fetch Event Inquiries / Q&A
$inqStmt = $db->prepare("
    SELECT i.*, u.name AS student_name
    FROM event_inquiries i
    JOIN users u ON u.id = i.user_id
    WHERE i.event_id = ?
    ORDER BY i.created_at DESC
");
$inqStmt->execute([$event['id']]);
$inquiries = $inqStmt->fetchAll();

$hasBanner = !empty($event['banner_image']) && file_exists(__DIR__ . '/uploads/' . $event['banner_image']);
$isApproved = ($event['status'] === 'approved');
?>

<div class="section" style="max-width: 1100px;">
    <!-- Breadcrumb -->
    <div style="font-size: 13px; color: var(--ink-muted); margin-bottom: 20px;">
        <a href="index.php">Home</a> &gt; <a href="index.php#events">Events</a> &gt; <span><?= e($event['title']) ?></span>
    </div>

    <!-- Status Notice if Pending Approval -->
    <?php if (!$isApproved): ?>
        <div style="background: var(--warning-bg); border: 1px solid #fde68a; color: #92400e; padding: 14px 20px; border-radius: var(--radius-sm); margin-bottom: 24px; font-weight: 700;">
            ⚠️ <b>Administrative Notice:</b> This event is currently <code><?= strtoupper(e($event['status'])) ?></code>. It is visible only to organizers and admins until approved.
        </div>
    <?php endif; ?>

    <!-- Event Banner -->
    <div style="background: linear-gradient(135deg, #0f172a, #1e293b); border-radius: var(--radius-lg); overflow: hidden; position: relative; margin-bottom: 36px; min-height: 240px; display: flex; align-items: flex-end; padding: 36px; box-shadow: var(--shadow-md);">
        <?php if ($hasBanner): ?>
            <img src="uploads/<?= e($event['banner_image']) ?>" alt="<?= e($event['title']) ?>" style="position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover;">
            <div style="position: absolute; inset: 0; background: linear-gradient(180deg, rgba(15,23,42,0.2) 0%, rgba(15,23,42,0.85) 100%);"></div>
        <?php endif; ?>

        <div style="position: relative; z-index: 2; color: #fff; max-width: 750px;">
            <span class="category-tag" style="background: var(--primary); margin-bottom: 12px; display: inline-block;">
                <?= e($event['club_category']) ?>
            </span>
            <h1 style="font-size: clamp(28px, 4vw, 40px); font-weight: 900; line-height: 1.15; margin-bottom: 10px;">
                <?= e($event['title']) ?>
            </h1>
            <p style="font-size: 16px; color: #cbd5e1;">
                Presented by <a href="club.php?id=<?= $event['club_id'] ?>" style="color: var(--accent); font-weight: 700; text-decoration: underline;"><?= e($event['club_name']) ?></a>
            </p>
        </div>
    </div>

    <!-- Main Grid -->
    <div style="display: grid; grid-template-columns: 1.8fr 1.2fr; gap: 40px; align-items: start;">
        <!-- Left Column -->
        <div>
            <!-- Overview -->
            <div style="background: var(--surface); border: 1px solid var(--line); border-radius: var(--radius-md); padding: 30px; margin-bottom: 30px; box-shadow: var(--shadow-sm);">
                <h3 style="font-size: 22px; font-weight: 800; margin-bottom: 16px;">About This Event</h3>
                <?php if (!empty($event['promo_tagline'])): ?>
                    <div style="background: var(--primary-light); border-left: 4px solid var(--primary); padding: 10px 14px; border-radius: 4px; margin-bottom: 16px; font-size: 14px; font-weight: 700; color: var(--primary);">
                        📣 <?= e($event['promo_tagline']) ?>
                    </div>
                <?php endif; ?>
                <p style="color: var(--ink); line-height: 1.7; font-size: 15px; white-space: pre-line;">
                    <?= e($event['description']) ?>
                </p>

                <hr style="border: none; border-top: 1px solid var(--line); margin: 26px 0;">

                <h3 style="font-size: 18px; font-weight: 800; margin-bottom: 16px;">Schedule & Venue Info</h3>
                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px;">
                    <div style="background: var(--surface-alt); padding: 16px; border-radius: var(--radius-sm);">
                        <span style="font-size: 11px; font-weight: 800; color: var(--ink-muted); text-transform: uppercase;">Date &amp; Time</span>
                        <p style="font-weight: 700; font-size: 15px; margin-top: 4px;">📅 <?= format_date($event['date']) ?></p>
                        <p style="color: var(--ink-muted); font-size: 13px;">🕒 <?= format_time($event['time']) ?></p>
                        <?php if ($deadline !== ''): ?>
                            <p style="color: <?= $isDeadlinePassed ? 'var(--danger)' : 'var(--ink-muted)' ?>; font-size: 12px; margin-top: 4px;">
                                Register by: <b><?= format_date($deadline) ?></b>
                            </p>
                        <?php endif; ?>
                    </div>

                    <div style="background: var(--surface-alt); padding: 16px; border-radius: var(--radius-sm);">
                        <span style="font-size: 11px; font-weight: 800; color: var(--ink-muted); text-transform: uppercase;">Location / Venue</span>
                        <p style="font-weight: 700; font-size: 15px; margin-top: 4px;">📍 <?= e($event['venue']) ?></p>
                        <?php if ($hasCoords): ?>
                            <p style="color: var(--ink-muted); font-size: 12px; font-family: monospace; margin-top: 2px;">
                                Lat: <?= e($event['latitude']) ?>, Lng: <?= e($event['longitude']) ?>
                            </p>
                        <?php endif; ?>
                        <a href="<?= e($mapUrl) ?>" target="_blank" rel="noopener noreferrer" style="display: inline-block; margin-top: 6px; font-size: 12px; font-weight: 700; color: var(--primary); text-decoration: underline;">
                            🗺️ Open Full Map &rarr;
                        </a>
                    </div>
                </div>

                <?php if ($hasCoords): ?>
                    <div style="margin-top: 16px;">
                        <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
                        <div id="eventVenueMap" style="height: 220px; border-radius: 12px; border: 1px solid var(--line); overflow: hidden; background: var(--surface-alt);"></div>
                        <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
                        <script>
                        document.addEventListener('DOMContentLoaded', function () {
                            var mapEl = document.getElementById('eventVenueMap');
                            if (!mapEl) return;
                            var lat = <?= (float)$event['latitude'] ?>;
                            var lng = <?= (float)$event['longitude'] ?>;
                            if (typeof window.L !== 'undefined') {
                                var map = L.map(mapEl).setView([lat, lng], 16);
                                L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                                    maxZoom: 19,
                                    attribution: '&copy; OpenStreetMap'
                                }).addTo(map);
                                L.marker([lat, lng]).addTo(map).bindPopup(<?= json_encode($event['venue']) ?>).openPopup();
                            } else {
                                mapEl.innerHTML = '<div style="height:100%;display:grid;place-items:center;padding:16px;text-align:center;color:var(--ink-muted);font-size:13px;">📍 <?= e($event['venue']) ?> (' + lat + ', ' + lng + ')</div>';
                            }
                        });
                        </script>
                    </div>
                <?php endif; ?>

                <?php if (!empty($event['venue_facilities']) || !empty($event['catering_details']) || !empty($event['entertainment_details'])): ?>
                    <hr style="border: none; border-top: 1px solid var(--line); margin: 26px 0;">
                    <h3 style="font-size: 18px; font-weight: 800; margin-bottom: 14px;">Event Planning, Catering &amp; Entertainment</h3>
                    <div style="display: grid; gap: 12px;">
                        <?php if (!empty($event['venue_facilities'])): ?>
                            <div style="background: var(--surface-alt); padding: 12px 16px; border-radius: var(--radius-sm); font-size: 13px;">
                                <b style="color: var(--ink);">🏛️ Venue Facilities:</b> <?= e($event['venue_facilities']) ?>
                            </div>
                        <?php endif; ?>
                        <?php if (!empty($event['catering_details'])): ?>
                            <div style="background: var(--surface-alt); padding: 12px 16px; border-radius: var(--radius-sm); font-size: 13px;">
                                <b style="color: var(--ink);">🍽️ Catering &amp; Refreshments:</b> <?= e($event['catering_details']) ?>
                            </div>
                        <?php endif; ?>
                        <?php if (!empty($event['entertainment_details'])): ?>
                            <div style="background: var(--surface-alt); padding: 12px 16px; border-radius: var(--radius-sm); font-size: 13px;">
                                <b style="color: var(--ink);">🎭 Entertainment Coordination:</b> <?= e($event['entertainment_details']) ?>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Event Q&A Inquiry Box -->
            <div id="inquiries" style="background: var(--surface); border: 1px solid var(--line); border-radius: var(--radius-md); padding: 30px; margin-bottom: 30px; box-shadow: var(--shadow-sm);">
                <div style="margin-bottom: 20px;">
                    <h3 style="font-size: 20px; font-weight: 800;">Have a Question About This Event?</h3>
                    <p style="font-size: 13px; color: var(--ink-muted);">Ask the organizing club directly about timing, certificates, or prerequisites.</p>
                </div>

                <!-- Submit Question Form -->
                <?php if ($current_user): ?>
                    <form action="event.php" method="POST" style="margin-bottom: 24px;">
                        <input type="hidden" name="action" value="submit_inquiry">
                        <input type="hidden" name="event_id" value="<?= $event['id'] ?>">
                        <input type="hidden" name="club_id" value="<?= $event['club_id'] ?>">

                        <div class="form-group">
                            <textarea name="question" class="form-control" placeholder="Ask a question (e.g. Will laptops be provided? Are certificates awarded?)" required style="min-height: 80px;"></textarea>
                        </div>
                        <button type="submit" class="btn btn-outline btn-sm">Ask Organizer &rarr;</button>
                    </form>
                <?php else: ?>
                    <div style="background: var(--surface-alt); padding: 14px; border-radius: var(--radius-sm); margin-bottom: 20px;">
                        <p style="font-size: 13px; color: var(--ink-muted); margin-bottom: 8px;">Please log in to submit a question to the organizer.</p>
                        <button type="button" onclick="openModal('authModal')" class="btn btn-primary btn-sm">Sign In to Ask</button>
                    </div>
                <?php endif; ?>

                <!-- List of Inquiries & Official Answers -->
                <div style="display: grid; gap: 14px;">
                    <?php foreach ($inquiries as $inq): ?>
                        <div style="border: 1px solid var(--line); border-radius: var(--radius-sm); padding: 16px;">
                            <div style="display: flex; justify-content: space-between; align-items: baseline; margin-bottom: 6px;">
                                <b style="font-size: 13px; color: var(--ink);"><?= e($inq['student_name']) ?> asks:</b>
                                <span style="font-size: 10px; color: var(--ink-light);"><?= format_date($inq['created_at']) ?></span>
                            </div>
                            <p style="font-size: 14px; font-weight: 600; color: var(--ink); margin-bottom: 8px;">
                                "<?= e($inq['question']) ?>"
                            </p>

                            <?php if ($inq['status'] === 'answered'): ?>
                                <div style="background: var(--success-bg); border-left: 3px solid var(--success); padding: 10px 14px; border-radius: 4px; font-size: 13px; color: #065f46;">
                                    <b>Official Reply:</b> <?= e($inq['answer']) ?>
                                </div>
                            <?php else: ?>
                                <span class="role-pill user" style="font-size: 10px;">Pending Organizer Reply</span>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>

                    <?php if (!$inquiries): ?>
                        <p style="font-size: 13px; color: var(--ink-muted); text-align: center; padding: 10px;">
                            No questions asked yet for this session.
                        </p>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Reviews & Feedback -->
            <div id="reviews" style="background: var(--surface); border: 1px solid var(--line); border-radius: var(--radius-md); padding: 30px; box-shadow: var(--shadow-sm);">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px;">
                    <div>
                        <h3 style="font-size: 20px; font-weight: 800;">Attendee Ratings & Reviews</h3>
                        <p style="font-size: 13px; color: var(--ink-muted);"><?= $stats['review_count'] ?> verified participant review(s)</p>
                    </div>
                    <?php if ($stats['avg_rating'] > 0): ?>
                        <div style="text-align: right;">
                            <b style="font-size: 26px; font-weight: 900; color: var(--warning);"><?= $stats['avg_rating'] ?></b>
                            <span style="font-size: 14px; color: var(--ink-muted);">/ 5</span>
                            <div class="star-rating-display"><?= str_repeat('★', (int)round($stats['avg_rating'])) ?></div>
                        </div>
                    <?php endif; ?>
                </div>

                <?php if ($myReg): ?>
                    <div style="background: var(--surface-alt); border-radius: var(--radius-sm); padding: 20px; margin-bottom: 24px;">
                        <h4 style="font-size: 15px; font-weight: 700; margin-bottom: 8px;">Leave your feedback</h4>
                        <form action="event.php" method="POST">
                            <input type="hidden" name="action" value="submit_feedback">
                            <input type="hidden" name="event_id" value="<?= $event['id'] ?>">

                            <div class="form-group" style="margin-bottom: 12px;">
                                <label>Your Rating</label>
                                <div class="star-rating-input">
                                    <input type="hidden" name="rating" value="5">
                                    <span class="star selected">★</span>
                                    <span class="star selected">★</span>
                                    <span class="star selected">★</span>
                                    <span class="star selected">★</span>
                                    <span class="star selected">★</span>
                                </div>
                            </div>

                            <div class="form-group">
                                <label>Your Review / Comments</label>
                                <textarea name="comment" class="form-control" placeholder="Share what you liked about this event or suggestions for the organizers..." required></textarea>
                            </div>

                            <button type="submit" class="btn btn-primary btn-sm">Submit Review</button>
                        </form>
                    </div>
                <?php endif; ?>

                <div style="display: grid; gap: 16px;">
                    <?php foreach ($reviews as $rev): ?>
                        <div style="border-bottom: 1px solid var(--line); padding-bottom: 14px;">
                            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 4px;">
                                <b style="font-size: 14px;"><?= e($rev['user_name']) ?></b>
                                <div class="star-rating-display"><?= str_repeat('★', (int)$rev['rating']) . str_repeat('☆', 5 - (int)$rev['rating']) ?></div>
                            </div>
                            <p style="font-size: 13px; color: var(--ink); line-height: 1.5;"><?= e($rev['comment']) ?></p>
                            <span style="font-size: 11px; color: var(--ink-light);"><?= format_date($rev['created_at']) ?></span>
                        </div>
                    <?php endforeach; ?>

                    <?php if (!$reviews): ?>
                        <p style="font-size: 13px; color: var(--ink-muted); text-align: center; padding: 20px;">
                            No reviews submitted yet. Be the first attendee to share feedback!
                        </p>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- Right Column: Registration Card -->
        <div>
            <div style="background: var(--surface); border: 1px solid var(--line); border-radius: var(--radius-md); padding: 30px; box-shadow: var(--shadow-sm); position: sticky; top: 90px;">
                <div style="display: flex; justify-content: space-between; align-items: baseline; margin-bottom: 18px;">
                    <span style="font-size: 14px; font-weight: 700; color: var(--ink-muted);">Registration Fee</span>
                    <b style="font-size: 30px; font-weight: 900; color: var(--ink);"><?= format_currency($event['fee']) ?></b>
                </div>

                <div class="capacity-bar-wrapper">
                    <div class="capacity-text">
                        <span><?= $attendees ?> / <?= $capacity ?> spots filled</span>
                        <span><?= $isSoldOut ? 'Sold Out' : ($capacity - $attendees . ' remaining') ?></span>
                    </div>
                    <div class="capacity-bar">
                        <div class="capacity-bar-fill <?= $pctFilled > 90 ? 'full' : ($pctFilled > 70 ? 'warning' : '') ?>" style="width: <?= $pctFilled ?>%;"></div>
                    </div>
                </div>

                <hr style="border: none; border-top: 1px solid var(--line); margin: 20px 0;">

                <?php if ($myReg): ?>
                    <div style="background: var(--success-bg); border: 1px solid #a7f3d0; border-radius: var(--radius-sm); padding: 18px; margin-bottom: 16px; text-align: center;">
                        <span style="font-size: 24px; display: block; margin-bottom: 6px;">🎟️</span>
                        <b style="color: #065f46; font-size: 16px;">You are registered!</b>
                        <p style="font-size: 12px; color: #047857; margin-top: 4px;">Ticket Token: <?= substr(e($myReg['qr_token']), 0, 8) ?>...</p>
                    </div>

                    <a href="ticket.php?token=<?= urlencode($myReg['qr_token']) ?>" class="btn btn-primary full-width btn-lg">
                        View &amp; Print QR Ticket Pass
                    </a>

                    <?php if ((int)$myReg['attendance'] === 0): ?>
                        <form action="event.php" method="POST" onsubmit="return confirm('Cancel your registration and release your seat?');" style="margin-top: 10px;">
                            <input type="hidden" name="action" value="cancel_registration">
                            <input type="hidden" name="event_id" value="<?= $event['id'] ?>">
                            <button type="submit" class="btn btn-outline btn-sm full-width" style="color: var(--danger); border-color: #fecaca;">
                                Cancel Registration
                            </button>
                        </form>
                    <?php endif; ?>
                <?php elseif (!$isApproved): ?>
                    <button type="button" class="btn btn-secondary full-width btn-lg" disabled>
                        Awaiting Admin Approval
                    </button>
                <?php elseif ($isDeadlinePassed): ?>
                    <div style="background: var(--warning-bg); border: 1px solid #fde68a; border-radius: var(--radius-sm); padding: 16px; text-align: center; color: #92400e; font-weight: 700;">
                        Registration deadline passed on <?= format_date($deadline) ?>.
                    </div>
                <?php elseif ($isSoldOut): ?>
                    <div style="background: #fee2e2; border: 1px solid #fecaca; border-radius: var(--radius-sm); padding: 14px; text-align: center; color: #991b1b; font-weight: 700; margin-bottom: 12px;">
                        This event has reached full capacity (<?= $waitlistCount ?> waiting).
                    </div>
                    <?php if ($current_user): ?>
                        <?php if ($onWaitlist): ?>
                            <form action="event.php" method="POST">
                                <input type="hidden" name="action" value="leave_waitlist">
                                <input type="hidden" name="event_id" value="<?= $event['id'] ?>">
                                <button type="submit" class="btn btn-outline full-width">✓ On Waitlist — Leave Waitlist</button>
                            </form>
                        <?php else: ?>
                            <form action="event.php" method="POST">
                                <input type="hidden" name="action" value="join_waitlist">
                                <input type="hidden" name="event_id" value="<?= $event['id'] ?>">
                                <button type="submit" class="btn btn-primary full-width">⏳ Join Waitlist (Notify Me If Seat Opens)</button>
                            </form>
                        <?php endif; ?>
                    <?php else: ?>
                        <button type="button" onclick="openModal('authModal')" class="btn btn-primary full-width">Sign In to Join Waitlist</button>
                    <?php endif; ?>
                <?php elseif ($current_user): ?>
                    <?php if ($isPaid): ?>
                        <?php $qrPath = !empty($event['payment_qr_image']) ? ('uploads/' . $event['payment_qr_image']) : ''; ?>
                        <button type="button" onclick='openPaymentModal(<?= (int)$event["id"] ?>, <?= json_encode($event["title"], JSON_HEX_APOS | JSON_HEX_QUOT) ?>, <?= (float)$event["fee"] ?>, <?= json_encode($qrPath, JSON_HEX_APOS | JSON_HEX_QUOT) ?>, <?= json_encode($event["payment_upi_id"] ?? "", JSON_HEX_APOS | JSON_HEX_QUOT) ?>)' class="btn btn-primary full-width btn-lg">
                            Pay <?= format_currency($event['fee']) ?> &amp; Register
                        </button>
                    <?php else: ?>
                        <form action="event.php" method="POST">
                            <input type="hidden" name="action" value="register_event">
                            <input type="hidden" name="event_id" value="<?= $event['id'] ?>">
                            <button type="submit" class="btn btn-primary full-width btn-lg">
                                Complete Free Registration
                            </button>
                        </form>
                    <?php endif; ?>
                <?php else: ?>
                    <button type="button" onclick="openModal('authModal')" class="btn btn-primary full-width btn-lg">
                        Sign In to Register
                    </button>
                <?php endif; ?>

                <?php if (has_role(['organizer', 'admin'])): ?>
                    <hr style="border: none; border-top: 1px dashed var(--line); margin: 20px 0;">
                    <div style="display: grid; gap: 8px;">
                        <a href="invitations.php" class="btn btn-outline btn-sm full-width">
                            📩 Send Event Invitations
                        </a>
                        <a href="checkin.php?event_id=<?= $event['id'] ?>" class="btn btn-secondary btn-sm full-width">
                            Organizer Check-in Desk
                        </a>
                        <a href="export_attendees.php?event_id=<?= $event['id'] ?>" class="btn btn-outline btn-sm full-width">
                            📥 Export Attendee Roster (CSV)
                        </a>
                    </div>
                <?php endif; ?>

                <hr style="border: none; border-top: 1px dashed var(--line); margin: 20px 0;">
                <div>
                    <p style="font-size: 11px; font-weight: 800; color: var(--ink-muted); text-transform: uppercase; margin-bottom: 8px;">📅 Save &amp; Share Event</p>
                    <div style="display: flex; gap: 8px; flex-wrap: wrap; margin-bottom: 8px;">
                        <a href="calendar_ics.php?event_id=<?= (int)$event['id'] ?>" class="btn btn-secondary btn-sm" style="flex: 1;">📅 Add to Calendar (.ics)</a>
                    </div>
                    <div style="display: flex; gap: 8px; flex-wrap: wrap;">
                        <button type="button" class="btn btn-outline btn-sm" style="flex: 1;" onclick="navigator.clipboard?.writeText(window.location.href).then(()=>window.showInteractiveToast ? showInteractiveToast('Event promo link copied!') : alert('Event promo link copied!'))">
                            🔗 Copy Invite Link
                        </button>
                        <button type="button" class="btn btn-secondary btn-sm" style="flex: 1;" onclick="window.print()">
                            🖨️ Print Flyer
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
