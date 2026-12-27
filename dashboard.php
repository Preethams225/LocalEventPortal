<?php
/**
 * LocalEvent Portal - Centralized Dashboard
 * Tailored Workspaces for: Club Heads (Organizers), Campus Administrators, and Students
 */

require_once __DIR__ . '/includes/header.php';
require_login();

// -------------------------------------------------------------
// POST Request Actions (Event Submissions, Approvals, Clubs)
// -------------------------------------------------------------
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['dash_action'])) {
    require_valid_csrf('dashboard.php');
    $dash_action = $_POST['dash_action'];

    // 1. Club Head submits a new event (Status defaults to 'pending')
    if ($dash_action === 'create_event' && has_role(['organizer', 'admin'])) {
        $club_id = (int)$_POST['club_id'];
        $title = trim($_POST['title'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $date = trim($_POST['date'] ?? '');
        $time = trim($_POST['time'] ?? '');
        $venue = trim($_POST['venue'] ?? '');
        $latitude = trim($_POST['latitude'] ?? '');
        $longitude = trim($_POST['longitude'] ?? '');
        $registration_deadline = trim($_POST['registration_deadline'] ?? '');
        $venue_facilities = trim($_POST['venue_facilities'] ?? '');
        $catering_details = trim($_POST['catering_details'] ?? '');
        $entertainment_details = trim($_POST['entertainment_details'] ?? '');
        $promo_tagline = trim($_POST['promo_tagline'] ?? '');
        $fee = max(0, (float)($_POST['fee'] ?? 0));
        $capacity = max(1, (int)($_POST['capacity'] ?? 100));

        if (has_role('organizer') && !has_role('admin')) {
            $ownClub = get_user_assigned_club($db, $current_user['id']);
            if (!$ownClub) {
                set_flash('err', 'Your organizer account is not assigned to any club yet. Please ask the Campus Admin to assign your club.');
                redirect('dashboard.php');
            }
            $club_id = (int)$ownClub['id'];
        }

        // Auto-approve only if created directly by Admin; Club Heads submit as 'pending'
        $status = has_role('admin') ? 'approved' : 'pending';

        $upload_err = null;
        $banner_image = handle_image_upload($_FILES['banner_image'] ?? null, 'uploads', $upload_err);

        if ($upload_err) {
            set_flash('err', $upload_err);
            redirect('dashboard.php');
        }

        $qr_err = null;
        $payment_qr_image = handle_image_upload($_FILES['payment_qr_image'] ?? null, 'uploads', $qr_err);
        if ($qr_err) {
            set_flash('err', 'Payment QR upload error: ' . $qr_err);
            redirect('dashboard.php#tabHostEvent');
        }
        $payment_upi_id = trim($_POST['payment_upi_id'] ?? '');

        if ($fee > 0 && empty($payment_qr_image)) {
            set_flash('err', 'For paid events (fee > ₹0), the organizer must upload a Payment QR code image.');
            redirect('dashboard.php#tabHostEvent');
        }

        if (empty($title) || empty($date) || empty($time) || empty($venue)) {
            set_flash('err', 'Please fill in all required event details.');
            redirect('dashboard.php');
        }

        if (($latitude !== '' || $longitude !== '') && !has_valid_coordinates($latitude, $longitude)) {
            set_flash('err', 'Please enter valid latitude (-90 to 90) and longitude (-180 to 180) coordinates.');
            redirect('dashboard.php#tabHostEvent');
        }

        $conflicts = check_venue_conflict($db, $venue, $date, $time);

        $stmt = $db->prepare("
            INSERT INTO events (club_id, title, description, date, time, venue, latitude, longitude, fee, capacity, registration_deadline, venue_facilities, catering_details, entertainment_details, promo_tagline, payment_qr_image, payment_upi_id, banner_image, status)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([$club_id, $title, $description, $date, $time, $venue, $latitude, $longitude, $fee, $capacity, $registration_deadline, $venue_facilities, $catering_details, $entertainment_details, $promo_tagline, $payment_qr_image ?? '', $payment_upi_id, $banner_image ?? '', $status]);
        $new_event_id = $db->lastInsertId();

        $conflict_note = $conflicts ? ' Note: Another event (' . $conflicts[0]['title'] . ') is scheduled at this venue on the same date.' : '';

        if ($status === 'pending') {
            // Notify Campus Admin
            $admin = $db->query("SELECT id FROM users WHERE role = 'admin' LIMIT 1")->fetch();
            if ($admin) {
                create_notification(
                    $db,
                    $admin['id'],
                    'New Event Approval Request',
                    $current_user['name'] . ' submitted "' . $title . '" for review and publication.',
                    'dashboard.php#tabApprovals',
                    'events'
                );
            }
            set_flash('ok', '🎉 Event "' . htmlspecialchars($title) . '" has been submitted for Admin approval!' . $conflict_note);
        } else {
            // Admin auto-approved: notify club followers
            notify_club_followers(
                $db,
                $club_id,
                'New Event Published: ' . $title,
                'Registration is now open for "' . $title . '". Book your spot!',
                'event.php?id=' . $new_event_id
            );
            set_flash('ok', '🎉 Event "' . htmlspecialchars($title) . '" has been published live!' . $conflict_note);
        }
        redirect('dashboard.php');
    }

    // 1b. Modify Existing Event (Organizer for own club, or Admin for any event)
    if ($dash_action === 'edit_event' && has_role(['organizer', 'admin'])) {
        $event_id = (int)($_POST['event_id'] ?? 0);
        $evStmt = $db->prepare("SELECT e.*, c.created_by AS club_head_id FROM events e JOIN clubs c ON c.id = e.club_id WHERE e.id = ?");
        $evStmt->execute([$event_id]);
        $existingEv = $evStmt->fetch();

        if (!$existingEv || (has_role('organizer') && !has_role('admin') && (int)$existingEv['club_head_id'] !== (int)$current_user['id'])) {
            set_flash('err', 'You do not have permission to modify this event.');
            redirect('dashboard.php');
        }

        $title = trim($_POST['title'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $date = trim($_POST['date'] ?? '');
        $time = trim($_POST['time'] ?? '');
        $venue = trim($_POST['venue'] ?? '');
        $latitude = trim($_POST['latitude'] ?? '');
        $longitude = trim($_POST['longitude'] ?? '');
        $registration_deadline = trim($_POST['registration_deadline'] ?? '');
        $venue_facilities = trim($_POST['venue_facilities'] ?? '');
        $catering_details = trim($_POST['catering_details'] ?? '');
        $entertainment_details = trim($_POST['entertainment_details'] ?? '');
        $promo_tagline = trim($_POST['promo_tagline'] ?? '');
        $fee = max(0, (float)($_POST['fee'] ?? 0));
        $capacity = max(1, (int)($_POST['capacity'] ?? 100));

        if (empty($title) || empty($date) || empty($time) || empty($venue)) {
            set_flash('err', 'Title, date, time, and venue are required to update an event.');
            redirect('dashboard.php');
        }

        if (($latitude !== '' || $longitude !== '') && !has_valid_coordinates($latitude, $longitude)) {
            set_flash('err', 'Invalid latitude/longitude coordinates.');
            redirect('dashboard.php');
        }

        $upload_err = null;
        $new_banner = handle_image_upload($_FILES['banner_image'] ?? null, 'uploads', $upload_err);
        if ($upload_err) {
            set_flash('err', $upload_err);
            redirect('dashboard.php');
        }
        $banner_image = $new_banner ?: ($existingEv['banner_image'] ?? '');

        $qr_err = null;
        $new_qr = handle_image_upload($_FILES['payment_qr_image'] ?? null, 'uploads', $qr_err);
        if ($qr_err) {
            set_flash('err', 'Payment QR upload error: ' . $qr_err);
            redirect('dashboard.php');
        }
        $payment_qr_image = $new_qr ?: ($existingEv['payment_qr_image'] ?? '');
        $payment_upi_id = trim($_POST['payment_upi_id'] ?? ($existingEv['payment_upi_id'] ?? ''));

        if ($fee > 0 && empty($payment_qr_image)) {
            set_flash('err', 'Paid events require a Payment QR image. Please upload a QR image.');
            redirect('dashboard.php');
        }

        $upd = $db->prepare("
            UPDATE events
            SET title = ?, description = ?, date = ?, time = ?, venue = ?, latitude = ?, longitude = ?,
                fee = ?, capacity = ?, registration_deadline = ?, venue_facilities = ?, catering_details = ?, entertainment_details = ?, promo_tagline = ?, payment_qr_image = ?, payment_upi_id = ?, banner_image = ?, updated_at = CURRENT_TIMESTAMP
            WHERE id = ?
        ");
        $upd->execute([$title, $description, $date, $time, $venue, $latitude, $longitude, $fee, $capacity, $registration_deadline, $venue_facilities, $catering_details, $entertainment_details, $promo_tagline, $payment_qr_image, $payment_upi_id, $banner_image, $event_id]);

        if ($capacity > (int)$existingEv['capacity']) {
            promote_event_waitlist($db, $event_id);
        }

        $scheduleChanged = ($existingEv['date'] !== $date || $existingEv['time'] !== $time || $existingEv['venue'] !== $venue);
        if ($existingEv['status'] === 'approved' && $scheduleChanged) {
            notify_event_attendees(
                $db,
                $event_id,
                'Event Schedule / Venue Updated: ' . $title,
                'Updated details: ' . format_date($date) . ' at ' . format_time($time) . ' — Venue: ' . $venue . '.',
                'event.php?id=' . $event_id,
                'events'
            );
        }

        $conflicts = check_venue_conflict($db, $venue, $date, $time, $event_id);
        $conflict_note = $conflicts ? ' Warning: "' . $conflicts[0]['title'] . '" is also booked at ' . $venue . ' on that date.' : '';
        set_flash('ok', 'Event "' . htmlspecialchars($title) . '" updated successfully!' . $conflict_note);
        redirect(has_role('admin') ? 'dashboard.php#tabAllEvents' : 'dashboard.php#tabClubEvents');
    }

    // 1c. Send Event Reminder / Announcement to Registered Attendees
    if ($dash_action === 'send_event_reminder' && has_role(['organizer', 'admin'])) {
        $event_id = (int)($_POST['event_id'] ?? 0);
        $reminder_title = trim($_POST['reminder_title'] ?? '');
        $reminder_message = trim($_POST['reminder_message'] ?? '');

        $evStmt = $db->prepare("SELECT e.*, c.created_by AS club_head_id FROM events e JOIN clubs c ON c.id = e.club_id WHERE e.id = ?");
        $evStmt->execute([$event_id]);
        $ev = $evStmt->fetch();

        if (!$ev || (has_role('organizer') && !has_role('admin') && (int)$ev['club_head_id'] !== (int)$current_user['id'])) {
            set_flash('err', 'Unauthorized reminder target.');
            redirect('dashboard.php');
        }

        if (empty($reminder_message)) {
            set_flash('err', 'Please enter a reminder or announcement message.');
            redirect('dashboard.php');
        }

        $finalTitle = $reminder_title !== '' ? $reminder_title : ('Reminder: ' . $ev['title']);
        $sent = notify_event_attendees(
            $db,
            $event_id,
            $finalTitle,
            $reminder_message,
            'event.php?id=' . $event_id,
            'reminders'
        );

        set_flash('ok', '📣 Notification dispatched to ' . $sent . ' attendee(s) (respecting user preferences).');
        redirect(has_role('admin') ? 'dashboard.php#tabAllEvents' : 'dashboard.php#tabClubEvents');
    }

    // 2. Admin Reviews Event (Approve / Reject)
    if ($dash_action === 'review_event' && has_role('admin')) {
        $event_id = (int)$_POST['event_id'];
        $decision = $_POST['decision'] === 'approve' ? 'approved' : 'rejected';
        $reason = trim($_POST['rejection_reason'] ?? '');

        $upd = $db->prepare("UPDATE events SET status = ?, rejection_reason = ? WHERE id = ?");
        $upd->execute([$decision, $reason, $event_id]);

        // Get Event and Club Head details
        $ev = $db->query("
            SELECT e.title, e.club_id, c.name AS club_name, c.created_by AS head_id 
            FROM events e 
            JOIN clubs c ON c.id = e.club_id 
            WHERE e.id = $event_id
        ")->fetch();

        if ($ev && $ev['head_id']) {
            if ($decision === 'approved') {
                // Notify Club Head
                create_notification(
                    $db,
                    $ev['head_id'],
                    '✅ Event Approved by Admin!',
                    'Your event "' . $ev['title'] . '" was approved and is now live on the student portal.',
                    'event.php?id=' . $event_id,
                    'events'
                );

                // Notify all Students Following this Club!
                notify_club_followers(
                    $db,
                    $ev['club_id'],
                    'New Event from ' . $ev['club_name'] . '!',
                    '"' . $ev['title'] . '" is now open for registration. Secure your pass!',
                    'event.php?id=' . $event_id
                );
            } else {
                create_notification(
                    $db,
                    $ev['head_id'],
                    '❌ Event Request Rejected',
                    'Your event "' . $ev['title'] . '" was not approved. Reason: ' . ($reason ?: 'Please review event guidelines.'),
                    'dashboard.php',
                    'events'
                );
            }
        }

        set_flash('ok', 'Event marked as ' . strtoupper($decision) . '.');
        redirect('dashboard.php#tabApprovals');
    }

    // 3. Admin Creates Club & Assigns Club Head Credentials
    if ($dash_action === 'admin_create_club_and_head' && has_role('admin')) {
        $club_name = trim($_POST['club_name'] ?? '');
        $category = trim($_POST['category'] ?? 'General');
        $description = trim($_POST['description'] ?? '');
        $history = trim($_POST['history'] ?? '');

        $head_name = trim($_POST['head_name'] ?? '');
        $head_email = trim($_POST['head_email'] ?? '');
        $head_password = $_POST['head_password'] ?? '';

        if (empty($club_name) || empty($head_name) || empty($head_email) || empty($head_password)) {
            set_flash('err', 'All fields including Club Head credentials are required.');
            redirect('dashboard.php#tabCreateClub');
        }

        // Check if head email already exists
        $userCheck = $db->prepare("SELECT id FROM users WHERE email = ?");
        $userCheck->execute([$head_email]);
        $existingUser = $userCheck->fetch();

        if ($existingUser) {
            $head_id = (int)$existingUser['id'];
            // Upgrade role to organizer
            $db->prepare("UPDATE users SET role = 'organizer' WHERE id = ?")->execute([$head_id]);
        } else {
            $hash = password_hash($head_password, PASSWORD_DEFAULT);
            $insU = $db->prepare("INSERT INTO users (name, email, password, role) VALUES (?, ?, ?, 'organizer')");
            $insU->execute([$head_name, $head_email, $hash]);
            $head_id = (int)$db->lastInsertId();
        }

        // Create Club assigned to this Head
        $insC = $db->prepare("
            INSERT INTO clubs (name, description, history, category, created_by, status)
            VALUES (?, ?, ?, ?, ?, 'approved')
        ");
        $insC->execute([$club_name, $description, $history, $category, $head_id]);

        create_notification(
            $db,
            $head_id,
            'You are now Head of ' . $club_name,
            'Welcome! You have been designated as the Club Head. You can now host events, manage club showcases, and track attendees.',
            'dashboard.php'
        );

        set_flash('ok', '🎉 Club "' . htmlspecialchars($club_name) . '" registered and Head credentials created!');
        redirect('dashboard.php#tabManageClubs');
    }

    // 4. Club Head updates their club history & details (ownership verified)
    if ($dash_action === 'update_club_profile' && has_role(['organizer', 'admin'])) {
        $club_id = (int)$_POST['club_id'];
        $description = trim($_POST['description'] ?? '');
        $history = trim($_POST['history'] ?? '');

        $cStmt = $db->prepare("SELECT id, created_by, image, dashboard_banner FROM clubs WHERE id = ?");
        $cStmt->execute([$club_id]);
        $clubRow = $cStmt->fetch();
        if (!$clubRow || (!has_role('admin') && (int)$clubRow['created_by'] !== (int)$current_user['id'])) {
            set_flash('err', 'You can only update your own assigned club.');
            redirect('dashboard.php');
        }

        $mediaValues = [
            'image' => $clubRow['image'] ?? '',
            'dashboard_banner' => $clubRow['dashboard_banner'] ?? '',
        ];
        $mediaSpecs = [
            ['input' => 'club_logo', 'column' => 'image', 'remove' => 'remove_club_logo', 'label' => 'Club logo'],
            ['input' => 'dashboard_banner', 'column' => 'dashboard_banner', 'remove' => 'remove_dashboard_banner', 'label' => 'Dashboard banner'],
        ];

        $uploadErrors = [];
        foreach ($mediaSpecs as $spec) {
            $col = $spec['column'];
            $oldFile = $mediaValues[$col];

            if (!empty($_POST[$spec['remove']]) && $oldFile !== '') {
                $oldPath = __DIR__ . '/uploads/' . basename($oldFile);
                if (is_file($oldPath)) {
                    @unlink($oldPath);
                }
                $mediaValues[$col] = '';
                $oldFile = '';
            }

            if (isset($_FILES[$spec['input']]) && $_FILES[$spec['input']]['error'] !== UPLOAD_ERR_NO_FILE) {
                $err = null;
                $uploaded = handle_image_upload($_FILES[$spec['input']], 'uploads', $err);
                if ($err !== null) {
                    $uploadErrors[] = $spec['label'] . ': ' . $err;
                } elseif ($uploaded !== null) {
                    if ($oldFile !== '') {
                        $oldPath = __DIR__ . '/uploads/' . basename($oldFile);
                        if (is_file($oldPath)) {
                            @unlink($oldPath);
                        }
                    }
                    $mediaValues[$col] = $uploaded;
                }
            }
        }

        $upd = $db->prepare("UPDATE clubs SET description = ?, history = ?, image = ?, dashboard_banner = ? WHERE id = ?");
        $upd->execute([$description, $history, $mediaValues['image'], $mediaValues['dashboard_banner'], $club_id]);

        if (!empty($uploadErrors)) {
            set_flash('err', 'Profile saved, but some uploads failed: ' . implode(' ', $uploadErrors));
        } else {
            set_flash('ok', 'Club profile, logo, and dashboard banner updated successfully!');
        }
        redirect('dashboard.php#tabClubProfile');
    }

    // 5. Delete Event (ownership verified)
    if ($dash_action === 'delete_event' && has_role(['organizer', 'admin'])) {
        $event_id = (int)$_POST['event_id'];
        $evStmt = $db->prepare("SELECT e.id, c.created_by AS head_id FROM events e JOIN clubs c ON c.id = e.club_id WHERE e.id = ?");
        $evStmt->execute([$event_id]);
        $evRow = $evStmt->fetch();
        if (!$evRow || (!has_role('admin') && (int)$evRow['head_id'] !== (int)$current_user['id'])) {
            set_flash('err', 'You do not have permission to delete this event.');
            redirect('dashboard.php');
        }

        $del = $db->prepare("DELETE FROM events WHERE id = ?");
        $del->execute([$event_id]);
        set_flash('ok', 'Event removed.');
        redirect('dashboard.php');
    }

    // 5b. Admin Assigns / Reassigns Club Head
    if ($dash_action === 'assign_club_head' && has_role('admin')) {
        $club_id = (int)($_POST['club_id'] ?? 0);
        $head_id = (int)($_POST['head_id'] ?? 0);

        $cChk = $db->prepare("SELECT id, name FROM clubs WHERE id = ?");
        $cChk->execute([$club_id]);
        $clubInfo = $cChk->fetch();

        $uChk = $db->prepare("SELECT id, name, role FROM users WHERE id = ?");
        $uChk->execute([$head_id]);
        $userInfo = $uChk->fetch();

        if ($clubInfo && $userInfo) {
            if ($userInfo['role'] === 'user') {
                $db->prepare("UPDATE users SET role = 'organizer' WHERE id = ?")->execute([$head_id]);
            }
            $db->prepare("UPDATE clubs SET created_by = ? WHERE id = ?")->execute([$head_id, $club_id]);
            create_notification(
                $db,
                $head_id,
                'Assigned as Club Head: ' . $clubInfo['name'],
                'You now manage the separate Organizer Dashboard for ' . $clubInfo['name'] . '.',
                'dashboard.php',
                'system'
            );
            set_flash('ok', htmlspecialchars($userInfo['name']) . ' is now the designated Club Head for "' . htmlspecialchars($clubInfo['name']) . '".');
        }
        redirect('dashboard.php#tabManageClubs');
    }

    // 6. Admin user role switch
    if ($dash_action === 'change_user_role' && has_role('admin')) {
        $target_user_id = (int)$_POST['target_user_id'];
        $new_role = $_POST['new_role'] === 'organizer' ? 'organizer' : 'user';
        if ($target_user_id !== (int)$current_user['id']) {
            $db->prepare("UPDATE users SET role = ? WHERE id = ?")->execute([$new_role, $target_user_id]);
            set_flash('ok', 'User role updated.');
        }
        redirect('dashboard.php#tabUsers');
    }

    // 6b. Admin Student College ID Verification (Approve / Reject)
    if (in_array($dash_action, ['approve_student', 'reject_student'], true) && has_role('admin')) {
        $target_user_id = (int)($_POST['target_user_id'] ?? 0);
        $uStmt = $db->prepare("SELECT id, name, email, role FROM users WHERE id = ? AND role != 'admin'");
        $uStmt->execute([$target_user_id]);
        $stUser = $uStmt->fetch();

        if ($stUser) {
            if ($dash_action === 'approve_student') {
                $db->prepare("UPDATE users SET approval_status = 'approved', rejection_reason = '' WHERE id = ?")
                   ->execute([$target_user_id]);

                create_notification(
                    $db,
                    $target_user_id,
                    'You Are Verified as Student',
                    'You are verified as Student. Welcome to Local Event and Club Management System!',
                    'index.php',
                    'system'
                );

                $mailSubject = 'You Are Verified as Student — Welcome to Local Event and Club Management System';
                $mailBody = "Hello " . $stUser['name'] . ",\n\n"
                    . "You are verified as Student. Welcome to Local Event and Club Management System!\n\n"
                    . "Your College Identity Card has been verified and approved by the Campus Admin.\n"
                    . "You can now sign in using your registered email (" . $stUser['email'] . ") and password to join clubs and register for campus events:\n"
                    . get_portal_base_url() . "/index.php";
                $mailRes = send_portal_email($db, $stUser['email'], $mailSubject, $mailBody);
                $emailSent = !empty($mailRes['sent']);
                $logStatus = $emailSent ? 'sent_smtp' : (($mailRes['mode'] ?? '') === 'local_demo' ? 'pending_smtp_setup' : 'smtp_error');
                try {
                    $db->prepare("
                        INSERT INTO notification_logs (user_id, recipient_email, delivery_type, subject, body, status)
                        VALUES (?, ?, 'email', ?, ?, ?)
                    ")->execute([$target_user_id, $stUser['email'], $mailSubject, $mailBody, $logStatus]);
                } catch (Exception $e) {}

                if ($emailSent) {
                    set_flash('ok', '✅ Approved student account for ' . htmlspecialchars($stUser['name']) . ' and sent welcome verification email to ' . htmlspecialchars($stUser['email']) . '.');
                } else {
                    set_flash('ok', '✅ Approved student account for ' . htmlspecialchars($stUser['name']) . '. Note: welcome email could not be sent (' . htmlspecialchars($mailRes['error'] ?: 'Configure SMTP under Email / SMS Log') . ').');
                }
            } else {
                $reason = trim($_POST['rejection_reason'] ?? '');
                if ($reason === '') {
                    $reason = 'Uploaded identity card could not be verified as belonging to this college.';
                }
                $db->prepare("UPDATE users SET approval_status = 'rejected', rejection_reason = ? WHERE id = ?")
                   ->execute([$reason, $target_user_id]);

                $mailBody = "Hello " . $stUser['name'] . ",\n\n"
                    . "Your student registration request for LocalEvent Portal was not approved by the Campus Admin.\n"
                    . "Reason: " . $reason . "\n\n"
                    . "Please contact your Campus Admin desk if you believe this was an error.";
                $mailRes = send_portal_email($db, $stUser['email'], 'LocalEvent Registration Update', $mailBody);
                if (!empty($mailRes['sent'])) {
                    try {
                        $db->prepare("
                            INSERT INTO notification_logs (user_id, recipient_email, delivery_type, subject, body, status)
                            VALUES (?, ?, 'email', 'LocalEvent Registration Update', ?, 'sent_smtp')
                        ")->execute([$target_user_id, $stUser['email'], $reason]);
                    } catch (Exception $e) {}
                }

                set_flash('ok', 'Registration request for ' . htmlspecialchars($stUser['name']) . ' marked as declined.');
            }
        }
        redirect($_POST['redirect_tab'] ?? 'dashboard.php#tabStudentApprovals');
    }

    // 7. Admin AI Chatbot Settings (Gemini API Key & Model)
    if ($dash_action === 'save_ai_settings' && has_role('admin')) {
        $gemini_key = trim($_POST['gemini_api_key'] ?? '');
        $gemini_model = trim($_POST['gemini_model'] ?? 'gemini-3.5-flash-lite');
        $clear_key = isset($_POST['clear_gemini_key']);

        $allowedModels = ['gemini-3.5-flash-lite', 'gemini-3.5-flash', 'gemini-2.5-flash', 'gemini-2.5-pro'];
        if (!in_array($gemini_model, $allowedModels, true)) {
            $gemini_model = 'gemini-3.5-flash-lite';
        }

        if ($clear_key) {
            db_upsert_portal_setting($db, 'gemini_api_key', '');
        } elseif ($gemini_key !== '') {
            db_upsert_portal_setting($db, 'gemini_api_key', $gemini_key);
        }
        db_upsert_portal_setting($db, 'gemini_model', $gemini_model);

        set_flash('ok', $clear_key ? 'Gemini API key cleared (chatbot will use Local AI fallback).' : 'AI Chatbot settings saved!');
        redirect('dashboard.php#tabAiSettings');
    }

    // 8. Admin SMTP & Registration Email Domain Settings
    if ($dash_action === 'save_email_settings' && has_role('admin')) {
        db_upsert_portal_setting($db, 'allowed_email_domain', trim($_POST['allowed_email_domain'] ?? ''));
        db_upsert_portal_setting($db, 'smtp_host', trim($_POST['smtp_host'] ?? ''));
        db_upsert_portal_setting($db, 'smtp_port', trim($_POST['smtp_port'] ?? '587'));
        db_upsert_portal_setting($db, 'smtp_user', trim($_POST['smtp_user'] ?? ''));
        db_upsert_portal_setting($db, 'smtp_from', trim($_POST['smtp_from'] ?? ''));
        if (trim($_POST['smtp_pass'] ?? '') !== '') {
            db_upsert_portal_setting($db, 'smtp_pass', trim($_POST['smtp_pass']));
        }
        if (isset($_POST['clear_smtp'])) {
            foreach (['smtp_host', 'smtp_user', 'smtp_pass', 'smtp_from'] as $k) {
                db_upsert_portal_setting($db, $k, '');
            }
        }
        set_flash('ok', 'Email & SMTP registration settings saved!');
        redirect('dashboard.php#tabCommsLog');
    }

    // 8c. Automated 24h Event Reminders Dispatch (Organizer for own club, Admin for all clubs)
    if ($dash_action === 'dispatch_upcoming_reminders' && has_role(['organizer', 'admin'])) {
        $todayStr = date('Y-m-d');
        $tomorrowStr = date('Y-m-d', strtotime('+1 day'));
        if (has_role('admin')) {
            $evStmt = $db->prepare("SELECT id, title, date, time, venue FROM events WHERE status = 'approved' AND date BETWEEN ? AND ?");
            $evStmt->execute([$todayStr, $tomorrowStr]);
        } else {
            $evStmt = $db->prepare("
                SELECT e.id, e.title, e.date, e.time, e.venue
                FROM events e
                JOIN clubs c ON c.id = e.club_id
                WHERE c.created_by = ? AND e.status = 'approved' AND e.date BETWEEN ? AND ?
            ");
            $evStmt->execute([$current_user['id'], $todayStr, $tomorrowStr]);
        }
        $upcomingSoon = $evStmt->fetchAll();
        $totalDispatched = 0;
        foreach ($upcomingSoon as $evSoon) {
            $totalDispatched += notify_event_attendees(
                $db,
                (int)$evSoon['id'],
                '⏰ Upcoming Event Reminder: ' . $evSoon['title'],
                'Reminder: "' . $evSoon['title'] . '" starts ' . format_date($evSoon['date']) . ' at ' . format_time($evSoon['time']) . ' (' . $evSoon['venue'] . '). Keep your QR pass ready!',
                'event.php?id=' . (int)$evSoon['id'],
                'reminders'
            );
        }
        set_flash('ok', count($upcomingSoon) > 0
            ? ('📣 Dispatched ' . $totalDispatched . ' reminder alert(s) across ' . count($upcomingSoon) . ' upcoming event(s) within 24h.')
            : 'No approved events scheduled for today or tomorrow.');
        redirect(has_role('admin') ? 'dashboard.php#tabCommsLog' : 'dashboard.php#tabClubEvents');
    }

    // 8b. Admin Test SMTP Email Delivery
    if ($dash_action === 'test_smtp_email' && has_role('admin')) {
        $test_to = trim($_POST['test_smtp_to'] ?? $current_user['email']);
        if (!filter_var($test_to, FILTER_VALIDATE_EMAIL)) {
            set_flash('err', 'Enter a valid email address for the SMTP test.');
            redirect('dashboard.php#tabCommsLog');
        }
        $res = send_portal_email($db, $test_to, 'LocalEvent SMTP Test Email', "Hello!\n\nYour LocalEvent SMTP configuration is working and ready to send real 6-digit registration verification codes.");
        if ($res['sent']) {
            set_flash('ok', '✅ Test email sent successfully to ' . htmlspecialchars($test_to) . '!');
        } else {
            set_flash('err', '❌ Test email failed: ' . htmlspecialchars($res['error'] ?: 'Check your SMTP host, port, username, and App Password.'));
        }
        redirect('dashboard.php#tabCommsLog');
    }

    // 8c. Automated 24h Event Reminders Dispatch (Organizer for own club, Admin for all clubs)
    if ($dash_action === 'dispatch_upcoming_reminders' && has_role(['organizer', 'admin'])) {
        $todayStr = date('Y-m-d');
        $tomorrowStr = date('Y-m-d', strtotime('+1 day'));
        if (has_role('admin')) {
            $evStmt = $db->prepare("SELECT id, title, date, time, venue FROM events WHERE status = 'approved' AND date BETWEEN ? AND ?");
            $evStmt->execute([$todayStr, $tomorrowStr]);
        } else {
            $evStmt = $db->prepare("
                SELECT e.id, e.title, e.date, e.time, e.venue
                FROM events e
                JOIN clubs c ON c.id = e.club_id
                WHERE c.created_by = ? AND e.status = 'approved' AND e.date BETWEEN ? AND ?
            ");
            $evStmt->execute([$current_user['id'], $todayStr, $tomorrowStr]);
        }
        $upcomingSoon = $evStmt->fetchAll();
        $totalDispatched = 0;
        foreach ($upcomingSoon as $evSoon) {
            $totalDispatched += notify_event_attendees(
                $db,
                (int)$evSoon['id'],
                '⏰ Upcoming Event Reminder: ' . $evSoon['title'],
                'Reminder: "' . $evSoon['title'] . '" starts ' . format_date($evSoon['date']) . ' at ' . format_time($evSoon['time']) . ' (' . $evSoon['venue'] . '). Keep your QR pass ready!',
                'event.php?id=' . (int)$evSoon['id'],
                'reminders'
            );
        }
        set_flash('ok', count($upcomingSoon) > 0
            ? ('📣 Dispatched ' . $totalDispatched . ' reminder alert(s) across ' . count($upcomingSoon) . ' upcoming event(s) within 24h.')
            : 'No approved events scheduled for today or tomorrow.');
        redirect(has_role('admin') ? 'dashboard.php#tabCommsLog' : 'dashboard.php#tabClubEvents');
    }

    // 9. Admin Razorpay Payment Gateway Settings
    if ($dash_action === 'save_razorpay_settings' && has_role('admin')) {
        $keyId = trim($_POST['razorpay_key_id'] ?? '');
        $keySecret = trim($_POST['razorpay_key_secret'] ?? '');
        $webhookSecret = trim($_POST['razorpay_webhook_secret'] ?? '');

        if ($keyId !== '') db_upsert_portal_setting($db, 'razorpay_key_id', $keyId);
        if ($keySecret !== '') db_upsert_portal_setting($db, 'razorpay_key_secret', $keySecret);
        if ($webhookSecret !== '') db_upsert_portal_setting($db, 'razorpay_webhook_secret', $webhookSecret);
        if (isset($_POST['clear_razorpay'])) {
            foreach (['razorpay_key_id', 'razorpay_key_secret', 'razorpay_webhook_secret'] as $k) {
                db_upsert_portal_setting($db, $k, '');
            }
        }
        set_flash('ok', isset($_POST['clear_razorpay']) ? 'Razorpay keys cleared.' : 'Razorpay Payment Gateway settings saved!');
        redirect('dashboard.php#tabPayments');
    }
}

// -------------------------------------------------------------
// Data Fetching Based on Role
// -------------------------------------------------------------

// 1. If Organizer (Club Head): Fetch THEIR assigned club, events, registered students & followers
$myClub = null;
$myEvents = [];
$myClubFollowersCount = 0;
$myClubRegistrations = [];
$myClubFollowersList = [];
$myClubTotalRegs = 0;
$myClubParticipationFees = 0.0;
if (has_role('organizer')) {
    $myClub = get_user_assigned_club($db, $current_user['id']);
    if ($myClub) {
        $myClubFollowersCount = get_club_follower_count($db, $myClub['id']);
        $evStmt = $db->prepare("
            SELECT e.*, 
                (SELECT COUNT(*) FROM registrations r WHERE r.event_id = e.id AND (r.status IS NULL OR r.status != 'cancelled')) AS attendee_count,
                (SELECT COUNT(*) FROM registrations r WHERE r.event_id = e.id AND (r.status IS NULL OR r.status != 'cancelled') AND r.attendance = 1) AS checkin_count
            FROM events e 
            WHERE e.club_id = ? 
            ORDER BY e.date DESC
        ");
        $evStmt->execute([$myClub['id']]);
        $myEvents = $evStmt->fetchAll();

        $regStmt = $db->prepare("
            SELECT r.id, r.qr_token, r.amount, r.payment_status, r.attendee_phone, r.attendance, r.created_at,
                   e.id AS event_id, e.title AS event_title, e.date AS event_date,
                   u.name AS student_name, u.email AS student_email, u.phone AS student_phone, u.department AS student_dept
            FROM registrations r
            JOIN events e ON e.id = r.event_id
            JOIN users u ON u.id = r.user_id
            WHERE e.club_id = ? AND (r.status IS NULL OR r.status != 'cancelled')
            ORDER BY r.created_at DESC
        ");
        $regStmt->execute([$myClub['id']]);
        $myClubRegistrations = $regStmt->fetchAll();
        $myClubTotalRegs = count($myClubRegistrations);
        foreach ($myClubRegistrations as $cr) {
            $myClubParticipationFees += (float)$cr['amount'];
        }

        $folStmt = $db->prepare("
            SELECT u.name, u.email, u.phone, u.department, f.created_at AS followed_at
            FROM club_followers f
            JOIN users u ON u.id = f.user_id
            WHERE f.club_id = ?
            ORDER BY f.created_at DESC
        ");
        $folStmt->execute([$myClub['id']]);
        $myClubFollowersList = $folStmt->fetchAll();
    }
}

// 2. If Admin: Fetch all pending approvals, all clubs, all users
$pendingEvents = [];
$pendingStudents = [];
$allClubs = [];
$allUsers = [];
$adminStats = [];
if (has_role('admin')) {
    $pendingEvents = $db->query("
        SELECT e.*, c.name AS club_name, u.name AS head_name, u.email AS head_email
        FROM events e 
        JOIN clubs c ON c.id = e.club_id 
        LEFT JOIN users u ON u.id = c.created_by
        WHERE e.status = 'pending'
        ORDER BY e.created_at ASC
    ")->fetchAll();

    $pendingStudents = $db->query("
        SELECT *
        FROM users
        WHERE role = 'user' AND approval_status = 'pending'
        ORDER BY created_at ASC
    ")->fetchAll();

    $allClubs = $db->query("
        SELECT c.*, u.name AS head_name, u.email AS head_email,
            (SELECT COUNT(*) FROM events e WHERE e.club_id = c.id) AS total_events,
            (SELECT COUNT(*) FROM club_followers f WHERE f.club_id = c.id) AS follower_count
        FROM clubs c 
        LEFT JOIN users u ON u.id = c.created_by 
        ORDER BY c.name ASC
    ")->fetchAll();

    $allUsers = $db->query("
        SELECT u.*,
            (SELECT c.name FROM clubs c WHERE c.created_by = u.id LIMIT 1) AS assigned_club_name,
            (SELECT COUNT(*) FROM registrations r WHERE r.user_id = u.id AND (r.status IS NULL OR r.status != 'cancelled')) AS events_joined
        FROM users u
        ORDER BY u.created_at DESC
    ")->fetchAll();

    $allCampusEvents = $db->query("
        SELECT e.*, c.name AS club_name, 
            (SELECT COUNT(*) FROM registrations r WHERE r.event_id = e.id AND (r.status IS NULL OR r.status != 'cancelled')) AS attendee_count,
            (SELECT COUNT(*) FROM registrations r WHERE r.event_id = e.id AND (r.status IS NULL OR r.status != 'cancelled') AND r.attendance = 1) AS checkin_count
        FROM events e 
        JOIN clubs c ON c.id = e.club_id 
        ORDER BY e.date DESC
    ")->fetchAll();

    $adminStats = [
        'users' => count($allUsers),
        'clubs' => count($allClubs),
        'pending_events' => count($pendingEvents),
        'pending_students' => count($pendingStudents),
        'total_events' => (int)$db->query("SELECT COUNT(*) FROM events WHERE status = 'approved'")->fetchColumn(),
        'registrations' => (int)$db->query("SELECT COUNT(*) FROM registrations WHERE (status IS NULL OR status != 'cancelled')")->fetchColumn(),
        'participation_fees' => (float)$db->query("SELECT SUM(amount) FROM registrations WHERE (status IS NULL OR status != 'cancelled')")->fetchColumn()
    ];
}

// 3. For Students (and all users): Fetch registered tickets & followed clubs
$myTickets = $db->prepare("
    SELECT r.*, e.title, e.date, e.time, e.venue, e.fee, c.name AS club_name, c.category AS club_category
    FROM registrations r
    JOIN events e ON e.id = r.event_id
    JOIN clubs c ON c.id = e.club_id
    WHERE r.user_id = ? AND (r.status IS NULL OR r.status != 'cancelled')
    ORDER BY e.date DESC
");
$myTickets->execute([$current_user['id']]);
$tickets = $myTickets->fetchAll();

$myFollowedClubs = $db->prepare("
    SELECT c.*, 
        (SELECT COUNT(*) FROM events e WHERE e.club_id = c.id AND e.status = 'approved' AND e.date >= date('now')) AS active_events
    FROM club_followers f
    JOIN clubs c ON c.id = f.club_id
    WHERE f.user_id = ?
    ORDER BY c.name ASC
");
$myFollowedClubs->execute([$current_user['id']]);
$followedClubs = $myFollowedClubs->fetchAll();

$orgClubLogoUrl = (has_role('organizer') && $myClub) ? get_uploaded_media_url($myClub['image'] ?? '') : '';
$orgDashboardBannerUrl = (has_role('organizer') && $myClub) ? get_uploaded_media_url($myClub['dashboard_banner'] ?? '') : '';

$page_title = 'Dashboard & Workspace — LocalEvent';
?>

<!-- ========================================================= -->
<!-- Top Workspace Banner & Per-Club Dashboard Shell -->
<!-- ========================================================= -->
<div class="dashboard-shell<?= $orgDashboardBannerUrl ? ' has-club-banner' : '' ?>"<?= $orgDashboardBannerUrl ? ' style="--club-banner-img: url(\'' . e($orgDashboardBannerUrl) . '\');"' : '' ?>>
<div class="dashboard-header">
    <div class="dashboard-user-bar">
        <div>
            <p class="eyebrow" style="margin-bottom: 4px;">
                <?php if (has_role('admin')): ?>
                    System Administration Center
                <?php elseif (has_role('organizer')): ?>
                    Club Head Management Portal
                <?php else: ?>
                    Student Activity Center
                <?php endif; ?>
            </p>

            <?php if (has_role('organizer') && $myClub): ?>
                <div class="dashboard-club-title-row" style="margin-bottom: 8px;">
                    <div class="dashboard-club-logo" style="color: <?= get_category_color($myClub['category']) ?>;">
                        <?php if ($orgClubLogoUrl): ?>
                            <img src="<?= e($orgClubLogoUrl) ?>" alt="<?= e($myClub['name']) ?> Logo">
                        <?php else: ?>
                            ★
                        <?php endif; ?>
                    </div>
                    <div>
                        <h1 style="font-size: 28px; font-weight: 900; margin-bottom: 2px;">
                            <span class="category-tag" style="background: <?= get_category_color($myClub['category']) ?>; vertical-align: middle; margin-right: 8px; font-size: 12px;"><?= e($myClub['category']) ?></span>
                            <?= e($myClub['name']) ?> — <span class="highlight">Club Dashboard</span>
                        </h1>
                    </div>
                </div>
            <?php else: ?>
                <h1 style="font-size: 28px; font-weight: 900;">
                    Welcome, <?= e($current_user['name']) ?>
                </h1>
            <?php endif; ?>

            <p style="color: rgba(255,255,255,0.88); font-size: 14px; margin-top: 4px;">
                Role: <b style="text-transform: capitalize; color: #ffffff;"><?= e($current_user['role'] === 'organizer' ? 'Club Head' : $current_user['role']) ?></b> 
                (<?= e($current_user['email']) ?>)
                <?php if ($myClub): ?>
                    • Club Workspace: <b style="color: #ffffff;"><?= e($myClub['name']) ?></b> (<?= $myClubFollowersCount ?> Followers)
                    • <a href="#tabClubProfile" onclick="if(window.activateTab){window.activateTab('tabClubProfile');}" style="font-weight: 700; text-decoration: underline; color: #93c5fd;">Customize Logo &amp; Banner</a>
                <?php elseif (has_role('organizer')): ?>
                    • <span style="color: #fca5a5; font-weight: 700;">No club assigned yet</span>
                <?php endif; ?>
            </p>
        </div>

        <!-- Metric Badges -->
        <div class="dashboard-stats">
            <?php if (has_role('admin')): ?>
                <div class="stat-box">
                    <b style="color: var(--danger);"><?= $adminStats['pending_events'] ?></b>
                    <span>Pending Event Approvals</span>
                </div>
                <div class="stat-box">
                    <b style="color: var(--warning);"><?= $adminStats['pending_students'] ?></b>
                    <span>Pending Student IDs</span>
                </div>
                <div class="stat-box">
                    <b><?= $adminStats['clubs'] ?></b>
                    <span>Active Clubs</span>
                </div>
                <div class="stat-box">
                    <b><?= $adminStats['total_events'] ?></b>
                    <span>Live Events</span>
                </div>
            <?php elseif (has_role('organizer') && $myClub): ?>
                <div class="stat-box">
                    <b style="color: var(--primary);"><?= count($myEvents) ?></b>
                    <span><?= e($myClub['category']) ?> Events</span>
                </div>
                <div class="stat-box">
                    <b style="color: var(--success);"><?= $myClubTotalRegs ?></b>
                    <span>Registered Students</span>
                </div>
                <div class="stat-box">
                    <b>₹<?= number_format($myClubParticipationFees, 0) ?></b>
                    <span>Club Participation Fees</span>
                </div>
                <div class="stat-box">
                    <b><?= $myClubFollowersCount ?></b>
                    <span>Followers</span>
                </div>
            <?php else: ?>
                <div class="stat-box">
                    <b style="color: var(--primary);"><?= count($tickets) ?></b>
                    <span>Booked Tickets</span>
                </div>
                <div class="stat-box">
                    <b style="color: var(--success);"><?= count($followedClubs) ?></b>
                    <span>Followed Clubs</span>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<div class="section tabs-container">
    <!-- ========================================================= -->
    <!-- 1. ORGANIZER (CLUB HEAD) WORKSPACE -->
    <!-- ========================================================= -->
    <?php if (has_role('organizer')): ?>
        <?php if (!$myClub): ?>
            <div style="background: var(--warning-bg); border: 1px solid #fde68a; border-radius: var(--radius-md); padding: 28px; margin-bottom: 24px; color: #92400e;">
                <h3 style="font-size: 20px; font-weight: 800; margin-bottom: 6px;">No Club Assigned to This Organizer Account</h3>
                <p style="font-size: 14px; line-height: 1.6;">
                    Every Club Head has a separate club workspace (for example, Sports Head manages <b>Apex Sports &amp; Fitness</b> and Cultural Head manages <b>Cultural &amp; Performing Arts</b>).
                    Ask the <b>Campus Admin</b> to assign your account to a club under <i>Admin Center &rarr; Campus Clubs</i>, or sign in with one of the designated Club Head credentials.
                </p>
            </div>
        <?php else: ?>
        <div class="dashboard-nav-tabs">
            <button type="button" class="tab-btn active" data-tab-target="tabClubEvents">🔥 <?= e($myClub['name']) ?> Events (<?= count($myEvents) ?>)</button>
            <button type="button" class="tab-btn" data-tab-target="tabClubStudents">👥 Registered Students (<?= $myClubTotalRegs ?>)</button>
            <button type="button" class="tab-btn" data-tab-target="tabHostEvent">+ Host New Event</button>
            <button type="button" class="tab-btn" data-tab-target="tabClubProfile">🏛️ Club Profile, Logo &amp; Banner</button>
            <button type="button" class="tab-btn" data-tab-target="tabClubPhotos">📸 Photo Showcase</button>
        </div>

        <!-- TAB 1: Organizer's Club Events & Approval Tracker -->
        <div id="tabClubEvents" class="tab-content active">
            <div class="section-header" style="margin-bottom: 22px;">
                <div>
                    <h3>Managed Sessions for <?= e($myClub['name'] ?? 'Your Club') ?></h3>
                    <p>Track which events are live, awaiting Admin approval, or closed.</p>
                </div>
                <div style="display: flex; gap: 10px; flex-wrap: wrap; align-items: center;">
                    <input type="text" id="orgEventSearch" class="dash-live-search" placeholder="🔍 Filter club events...">
                    <form action="dashboard.php" method="POST" style="margin: 0;">
                        <input type="hidden" name="dash_action" value="dispatch_upcoming_reminders">
                        <button type="submit" class="btn btn-outline btn-sm">⏰ Auto-Remind (24h)</button>
                    </form>
                    <a href="analytics.php" class="btn btn-secondary btn-sm">📊 Club Analytics</a>
                    <a href="checkin.php" class="btn btn-primary btn-sm">Gate QR Check-in Desk &rarr;</a>
                </div>
            </div>

            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Approval Status</th>
                            <th>Event Title</th>
                            <th>Date & Time</th>
                            <th>Venue</th>
                            <th>Fee</th>
                            <th>Bookings</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($myEvents as $me): ?>
                            <tr class="org-event-row" data-search="<?= strtolower(e($me['title'] . ' ' . $me['venue'] . ' ' . $me['status'])) ?>">
                                <td>
                                    <?php if ($me['status'] === 'approved'): ?>
                                        <span class="role-pill user" style="background: #ecfdf5; color: #065f46; font-size: 11px;">🟢 LIVE / APPROVED</span>
                                    <?php elseif ($me['status'] === 'pending'): ?>
                                        <span class="role-pill organizer" style="background: #fffbeb; color: #b45309; font-size: 11px;">🟡 PENDING ADMIN APPROVAL</span>
                                    <?php else: ?>
                                        <span class="role-pill admin" style="background: #fef2f2; color: #991b1b; font-size: 11px;">🔴 REJECTED</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <b><a href="event.php?id=<?= $me['id'] ?>"><?= e($me['title']) ?></a></b>
                                    <?php if (!empty($me['rejection_reason'])): ?>
                                        <p style="font-size: 11px; color: var(--danger); margin-top: 2px;">Note: <?= e($me['rejection_reason']) ?></p>
                                    <?php endif; ?>
                                </td>
                                <td><?= format_date($me['date']) ?><br><small style="color: var(--ink-muted);"><?= format_time($me['time']) ?></small></td>
                                <td>
                                    <?= e($me['venue']) ?>
                                    <?php if (has_valid_coordinates($me['latitude'] ?? '', $me['longitude'] ?? '')): ?>
                                        <br><small style="color: var(--ink-muted); font-family: monospace;">📍 <?= e($me['latitude']) ?>, <?= e($me['longitude']) ?></small>
                                    <?php endif; ?>
                                </td>
                                <td><b><?= format_currency($me['fee']) ?></b></td>
                                <td>
                                    <b><?= $me['attendee_count'] ?></b> / <?= $me['capacity'] ?><br>
                                    <small style="color: var(--success); font-weight: 700;">(<?= $me['checkin_count'] ?> attended)</small>
                                </td>
                                <td>
                                    <div style="display: flex; gap: 6px; flex-wrap: wrap;">
                                        <button type="button" class="btn btn-outline btn-sm" onclick='openEditEventModal(<?= json_encode([
                                            "id" => (int)$me["id"],
                                            "title" => $me["title"],
                                            "description" => $me["description"],
                                            "date" => $me["date"],
                                            "time" => $me["time"],
                                            "venue" => $me["venue"],
                                            "latitude" => $me["latitude"] ?? "",
                                            "longitude" => $me["longitude"] ?? "",
                                            "fee" => (float)$me["fee"],
                                            "capacity" => (int)$me["capacity"],
                                            "registration_deadline" => $me["registration_deadline"] ?? "",
                                            "venue_facilities" => $me["venue_facilities"] ?? "",
                                            "catering_details" => $me["catering_details"] ?? "",
                                            "entertainment_details" => $me["entertainment_details"] ?? "",
                                            "promo_tagline" => $me["promo_tagline"] ?? "",
                                            "payment_qr_image" => $me["payment_qr_image"] ?? "",
                                            "payment_upi_id" => $me["payment_upi_id"] ?? ""
                                        ], JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>✏️ Modify</button>
                                        <?php if ($me['status'] === 'approved'): ?>
                                            <button type="button" class="btn btn-outline btn-sm" onclick='openReminderModal(<?= (int)$me["id"] ?>, <?= json_encode($me["title"], JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>📣 Remind</button>
                                        <?php endif; ?>
                                        <a href="checkin.php?event_id=<?= $me['id'] ?>" class="btn btn-primary btn-sm" title="Check-in Desk">Gate Check-in</a>
                                        <a href="export_attendees.php?event_id=<?= $me['id'] ?>" class="btn btn-secondary btn-sm" title="CSV">Export CSV</a>
                                        <form action="dashboard.php" method="POST" onsubmit="return confirm('Delete this event?');" style="margin:0;">
                                            <input type="hidden" name="dash_action" value="delete_event">
                                            <input type="hidden" name="event_id" value="<?= $me['id'] ?>">
                                            <button type="submit" class="btn btn-danger btn-sm">🗑️</button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>

                        <?php if (!$myEvents): ?>
                            <tr>
                                <td colspan="7" style="text-align: center; padding: 40px; color: var(--ink-muted);">
                                    No events created yet for this club. Click "Host New Event" to submit a session for Admin approval!
                                </td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- TAB 2: Host New Event (Scoped to their club) -->
        <div id="tabHostEvent" class="tab-content">
            <div class="form-card" style="margin: 0 auto;">
                <h3 style="font-size: 22px; font-weight: 800; margin-bottom: 6px;">Host an Event for <?= e($myClub['name'] ?? 'Your Club') ?></h3>
                <p style="font-size: 13px; color: var(--ink-muted); margin-bottom: 22px;">
                    ℹ️ When submitted, this event is routed to the <b>Campus Admin</b> for review. Once approved, all club followers are automatically alerted!
                </p>

                <form action="dashboard.php" method="POST" enctype="multipart/form-data">
                    <input type="hidden" name="dash_action" value="create_event">
                    <input type="hidden" name="club_id" value="<?= $myClub['id'] ?? 1 ?>">

                    <div class="form-group">
                        <label>Event Title *</label>
                        <input type="text" name="title" class="form-control" placeholder="e.g. Hands-on Machine Learning Bootcamp" required>
                    </div>

                    <div class="form-group">
                        <label>Description & Agenda *</label>
                        <textarea name="description" class="form-control" placeholder="Explain the workshop schedule, prerequisites, tools, and speaker profiles..." required></textarea>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label>Event Date *</label>
                            <input type="date" name="date" class="form-control" min="<?= date('Y-m-d') ?>" required>
                        </div>
                        <div class="form-group">
                            <label>Start Time *</label>
                            <input type="time" name="time" class="form-control" required>
                        </div>
                        <div class="form-group">
                            <label>Venue / Hall *</label>
                            <input type="text" name="venue" id="addEventVenue" class="form-control" placeholder="e.g. Seminar Hall 3" required>
                        </div>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label>Venue Latitude (Optional)</label>
                            <input type="text" name="latitude" id="addEventLat" class="form-control" placeholder="e.g. 12.9716">
                        </div>
                        <div class="form-group">
                            <label>Venue Longitude (Optional)</label>
                            <input type="text" name="longitude" id="addEventLng" class="form-control" placeholder="e.g. 77.5946">
                        </div>
                        <div class="form-group" style="display: flex; flex-direction: column; justify-content: flex-end;">
                            <button type="button" class="btn btn-outline btn-sm" onclick="detectGeoCoords('addEventLat', 'addEventLng')">📍 Use My Location</button>
                            <select class="form-control" style="margin-top: 6px; font-size: 12px; padding: 6px;" onchange="applyCampusPreset(this, 'addEventVenue', 'addEventLat', 'addEventLng')">
                                <option value="">Quick Campus Coordinates...</option>
                                <option value="Main Auditorium|12.9716|77.5946">Main Auditorium (12.9716, 77.5946)</option>
                                <option value="Tech Innovation Center|12.9721|77.5952">Tech Innovation Center (12.9721, 77.5952)</option>
                                <option value="Main Campus Sports Arena|12.9734|77.5980">Sports Arena (12.9734, 77.5980)</option>
                            </select>
                        </div>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label>Ticket Fee (₹) — 0 for Free *</label>
                            <input type="number" name="fee" id="addEventFeeInput" min="0" step="1" value="0" class="form-control" oninput="toggleAddPaymentQrBox()" required>
                        </div>
                        <div class="form-group">
                            <label>Max Attendee Capacity *</label>
                            <input type="number" name="capacity" min="1" max="1000" value="80" class="form-control" required>
                        </div>
                        <div class="form-group">
                            <label>Registration Deadline (Optional)</label>
                            <input type="date" name="registration_deadline" class="form-control">
                        </div>
                    </div>

                    <div id="addPaymentQrBox" style="display: none; background: var(--primary-light); border: 1px solid #bfdbfe; border-radius: var(--radius-sm); padding: 14px 16px; margin-bottom: 16px;">
                        <h4 style="font-size: 14px; font-weight: 800; color: var(--primary); margin-bottom: 6px;">💳 Paid Event Payment QR (Required because Fee &gt; ₹0)</h4>
                        <p style="font-size: 12px; color: var(--ink-muted); margin-bottom: 10px;">
                            Upload your club&apos;s UPI / Payment QR code image. Students will see this QR alongside the real-time Razorpay checkout before receiving their QR ticket pass.
                        </p>
                        <div class="form-row">
                            <div class="form-group" style="margin-bottom: 0;">
                                <label>Upload Payment QR Image *</label>
                                <input type="file" name="payment_qr_image" id="addPaymentQrInput" accept="image/*" class="form-control">
                            </div>
                            <div class="form-group" style="margin-bottom: 0;">
                                <label>Club UPI ID (Optional)</label>
                                <input type="text" name="payment_upi_id" class="form-control" placeholder="e.g. techclub@okicici">
                            </div>
                        </div>
                    </div>

                    <h4 style="font-size: 14px; font-weight: 800; color: var(--primary); margin: 16px 0 10px;">Planning, Catering, Entertainment &amp; Promotion</h4>
                    <div class="form-row">
                        <div class="form-group">
                            <label>Venue Selection &amp; Facilities</label>
                            <input type="text" name="venue_facilities" class="form-control" placeholder="e.g. Projector, Wi-Fi, 100 Seats, AC Hall">
                        </div>
                        <div class="form-group">
                            <label>Catering &amp; Refreshments</label>
                            <input type="text" name="catering_details" class="form-control" placeholder="e.g. Tea, Coffee &amp; Snack Boxes">
                        </div>
                    </div>
                    <div class="form-row">
                        <div class="form-group">
                            <label>Entertainment Coordination</label>
                            <input type="text" name="entertainment_details" class="form-control" placeholder="e.g. Live Acoustic Set, Tech Quiz, Host/MC">
                        </div>
                        <div class="form-group">
                            <label>Advertisement / Promo Tagline</label>
                            <input type="text" name="promo_tagline" class="form-control" placeholder="e.g. Win ₹10,000 Prizes + Verified Certificate!">
                        </div>
                    </div>

                    <div class="form-group">
                        <label>Event Banner Poster (Optional)</label>
                        <input type="file" name="banner_image" accept="image/*" class="form-control">
                        <p class="form-hint">JPG, PNG, WEBP up to 5MB. Uploaded to <code>uploads/</code>.</p>
                    </div>

                    <button type="submit" class="btn btn-primary btn-lg full-width">
                        Submit Event for Admin Approval &rarr;
                    </button>
                </form>
            </div>
        </div>

        <!-- TAB 3: Club Profile, Logo & Dashboard Banner -->
        <div id="tabClubProfile" class="tab-content">
            <?php if ($myClub): ?>
                <div class="form-card" style="margin: 0 auto; max-width: 760px;">
                    <h3 style="font-size: 20px; font-weight: 800; margin-bottom: 6px;">Customize <?= e($myClub['name']) ?> Profile, Logo &amp; Dashboard Banner</h3>
                    <p style="font-size: 13px; color: var(--ink-muted); margin-bottom: 22px;">
                        Upload your club's official logo (shown across the public portal) and a custom dashboard banner exclusively for your club's workspace.
                    </p>

                    <form action="dashboard.php" method="POST" enctype="multipart/form-data">
                        <input type="hidden" name="dash_action" value="update_club_profile">
                        <input type="hidden" name="club_id" value="<?= $myClub['id'] ?>">

                        <div class="form-row">
                            <div class="form-group">
                                <label>Club Logo (Shown Across Portal)</label>
                                <input type="file" name="club_logo" accept="image/*" class="form-control">
                                <small style="color: var(--ink-muted); display: block; margin-top: 4px;">Displayed on club cards, the club page, and your dashboard header.</small>
                                <?php if ($orgClubLogoUrl): ?>
                                    <div style="margin-top: 10px; display: flex; align-items: center; gap: 12px; padding: 10px; border: 1px solid var(--line); border-radius: var(--radius-sm); background: var(--surface-alt);">
                                        <img src="<?= e($orgClubLogoUrl) ?>" alt="Current Club Logo" style="width: 48px; height: 48px; border-radius: 8px; object-fit: cover;">
                                        <label style="font-size: 12px; display: flex; align-items: center; gap: 6px; margin: 0; cursor: pointer;">
                                            <input type="checkbox" name="remove_club_logo" value="1"> Remove current logo
                                        </label>
                                    </div>
                                <?php endif; ?>
                            </div>

                            <div class="form-group">
                                <label>Dashboard Banner (Your Club Dashboard Only)</label>
                                <input type="file" name="dashboard_banner" accept="image/*" class="form-control">
                                <small style="color: var(--ink-muted); display: block; margin-top: 4px;">Exclusive to <b><?= e($myClub['name']) ?></b> — shown across your entire organizer dashboard only.</small>
                                <?php if ($orgDashboardBannerUrl): ?>
                                    <div style="margin-top: 10px; padding: 10px; border: 1px solid var(--line); border-radius: var(--radius-sm); background: var(--surface-alt);">
                                        <img src="<?= e($orgDashboardBannerUrl) ?>" alt="Current Dashboard Banner" style="width: 100%; height: 68px; border-radius: 8px; object-fit: cover; margin-bottom: 6px;">
                                        <label style="font-size: 12px; display: flex; align-items: center; gap: 6px; margin: 0; cursor: pointer;">
                                            <input type="checkbox" name="remove_dashboard_banner" value="1"> Remove current dashboard banner
                                        </label>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>

                        <div class="form-group">
                            <label>Short Description / Tagline *</label>
                            <textarea name="description" class="form-control" required><?= e($myClub['description']) ?></textarea>
                        </div>

                        <div class="form-group">
                            <label>Club History, Milestones & Awards *</label>
                            <textarea name="history" class="form-control" style="min-height: 140px;" placeholder="When was the club founded? Notable competitions won? Key past projects?"><?= e($myClub['history']) ?></textarea>
                        </div>

                        <button type="submit" class="btn btn-primary full-width">Save Club Profile, Logo &amp; Banner</button>
                    </form>
                </div>
            <?php endif; ?>
        </div>

        <!-- TAB 4: Club Photos Manager -->
        <div id="tabClubPhotos" class="tab-content">
            <?php if ($myClub): ?>
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 24px;">
                    <div>
                        <h3>Manage <?= e($myClub['name']) ?> Photo Gallery</h3>
                        <p style="font-size: 13px; color: var(--ink-muted);">Showcase real photos from past workshops, practices, and meetups.</p>
                    </div>
                    <a href="club.php?id=<?= $myClub['id'] ?>#gallery" class="btn btn-primary btn-sm">+ Upload Photo to Showcase</a>
                </div>

                <div style="display: grid; grid-template-columns: repeat(auto-fill, minmax(240px, 1fr)); gap: 18px;">
                    <?php $myPhotos = get_club_photos($db, $myClub['id']); ?>
                    <?php foreach ($myPhotos as $p): ?>
                        <div style="background: var(--surface); border: 1px solid var(--line); border-radius: var(--radius-sm); overflow: hidden;">
                            <img src="uploads/<?= e($p['image']) ?>" alt="" style="width: 100%; height: 160px; object-fit: cover;">
                            <div style="padding: 10px 14px; font-size: 12px;"><?= e($p['caption'] ?: 'Showcase Photo') ?></div>
                        </div>
                    <?php endforeach; ?>
                    <?php if (!$myPhotos): ?>
                        <p style="grid-column: 1 / -1; color: var(--ink-muted); text-align: center; padding: 40px;">No photos uploaded yet.</p>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>

        <!-- TAB 5: Club Registered Students & Followers (Strictly Scoped to $myClub) -->
        <div id="tabClubStudents" class="tab-content">
            <div class="section-header" style="margin-bottom: 18px;">
                <div>
                    <h3>Registered Students for <?= e($myClub['name']) ?></h3>
                    <p>Track all students registered across your <?= e($myClub['category']) ?> events and your club followers.</p>
                </div>
                <input type="text" id="orgStudentSearch" class="dash-live-search" placeholder="🔍 Search student, email, or event...">
            </div>

            <div class="table-responsive" style="margin-bottom: 28px;">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Student</th>
                            <th>Phone &amp; Dept</th>
                            <th>Event</th>
                            <th>Ticket Token</th>
                            <th>Payment</th>
                            <th>Attendance</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($myClubRegistrations as $cr): ?>
                            <tr class="org-student-row" data-search="<?= strtolower(e($cr['student_name'] . ' ' . $cr['student_email'] . ' ' . ($cr['student_dept'] ?? '') . ' ' . $cr['event_title'])) ?>">
                                <td>
                                    <b><?= e($cr['student_name']) ?></b><br>
                                    <small style="color: var(--ink-muted);"><?= e($cr['student_email']) ?></small>
                                </td>
                                <td>
                                    <?= e($cr['attendee_phone'] ?: ($cr['student_phone'] ?: '—')) ?><br>
                                    <small style="color: var(--ink-muted);"><?= e($cr['student_dept'] ?: 'General') ?></small>
                                </td>
                                <td><b><a href="event.php?id=<?= $cr['event_id'] ?>"><?= e($cr['event_title']) ?></a></b><br><small><?= format_date($cr['event_date']) ?></small></td>
                                <td><code style="font-size: 11px;"><?= substr(e($cr['qr_token']), 0, 10) ?>...</code></td>
                                <td><b><?= format_currency($cr['amount']) ?></b> <small>(<?= strtoupper(e($cr['payment_status'])) ?>)</small></td>
                                <td>
                                    <span class="role-pill <?= (int)$cr['attendance'] === 1 ? 'user' : 'organizer' ?>" style="font-size: 10px;">
                                        <?= (int)$cr['attendance'] === 1 ? '✓ Present' : 'Registered' ?>
                                    </span>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$myClubRegistrations): ?>
                            <tr><td colspan="6" style="text-align: center; padding: 30px; color: var(--ink-muted);">No students have registered for <?= e($myClub['name']) ?> events yet.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <h4 style="font-size: 16px; font-weight: 800; margin-bottom: 12px;">Club Followers (<?= count($myClubFollowersList) ?>)</h4>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Student Name</th>
                            <th>Email</th>
                            <th>Phone</th>
                            <th>Department</th>
                            <th>Followed On</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($myClubFollowersList as $fl): ?>
                            <tr>
                                <td><b><?= e($fl['name']) ?></b></td>
                                <td><?= e($fl['email']) ?></td>
                                <td><?= e($fl['phone'] ?: '—') ?></td>
                                <td><?= e($fl['department'] ?: '—') ?></td>
                                <td><?= format_date($fl['followed_at']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$myClubFollowersList): ?>
                            <tr><td colspan="5" style="text-align: center; padding: 24px; color: var(--ink-muted);">No followers yet.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php endif; ?>

    <!-- ========================================================= -->
    <!-- 2. CAMPUS ADMINISTRATOR SYSTEM CENTER -->
    <!-- ========================================================= -->
    <?php elseif (has_role('admin')): ?>
        <div class="dashboard-nav-tabs">
            <button type="button" class="tab-btn active" data-tab-target="tabApprovals">
                🔔 Pending Event Approvals (<?= count($pendingEvents) ?>)
            </button>
            <button type="button" class="tab-btn" data-tab-target="tabStudentApprovals">
                🪪 Student ID Approvals (<?= count($pendingStudents) ?>)
            </button>
            <button type="button" class="tab-btn" data-tab-target="tabManageClubs">🏛️ Campus Clubs (<?= count($allClubs) ?>)</button>
            <button type="button" class="tab-btn" data-tab-target="tabAllEvents">📅 All Campus Events (<?= count($allCampusEvents ?? []) ?>)</button>
            <button type="button" class="tab-btn" data-tab-target="tabCreateClub">+ Register Club & Head</button>
            <button type="button" class="tab-btn" data-tab-target="tabUsers">👥 User Directory & Roles</button>
            <button type="button" class="tab-btn" data-tab-target="tabPayments">💳 Payments &amp; Checkout Log</button>
            <button type="button" class="tab-btn" data-tab-target="tabCommsLog">📧 Email / SMS Log</button>
            <button type="button" class="tab-btn" data-tab-target="tabAiSettings">🤖 AI Chatbot</button>
        </div>

        <!-- TAB 1: Pending Approvals Queue -->
        <div id="tabApprovals" class="tab-content active">
            <div class="section-header" style="margin-bottom: 22px;">
                <div>
                    <h3>Organizer Event Review Queue</h3>
                    <p>Approve or reject events submitted by Club Heads before they are visible to students.</p>
                </div>
            </div>

            <div style="display: grid; gap: 20px;">
                <?php foreach ($pendingEvents as $pe): ?>
                    <?php $peConflicts = check_venue_conflict($db, $pe['venue'], $pe['date'], $pe['time'], $pe['id']); ?>
                    <div style="background: var(--surface); border: 1px solid var(--line); border-radius: var(--radius-md); padding: 26px; box-shadow: var(--shadow-sm); display: grid; grid-template-columns: 2fr 1fr; gap: 24px; align-items: center;">
                        <div>
                            <span class="role-pill organizer" style="font-size: 11px; margin-bottom: 6px; display: inline-block;">
                                SUBMITTED BY: <?= e($pe['club_name']) ?> (Head: <?= e($pe['head_name'] ?? 'Organizer') ?>)
                            </span>
                            <h3 style="font-size: 20px; font-weight: 800; margin-bottom: 6px;"><?= e($pe['title']) ?></h3>
                            <p style="font-size: 14px; color: var(--ink-muted); line-height: 1.5; margin-bottom: 12px;"><?= e($pe['description']) ?></p>

                            <div style="display: flex; gap: 16px; font-size: 13px; color: var(--ink); flex-wrap: wrap;">
                                <span>📅 <?= format_date($pe['date']) ?> at <?= format_time($pe['time']) ?></span>
                                <span>📍 <?= e($pe['venue']) ?><?php if (has_valid_coordinates($pe['latitude'] ?? '', $pe['longitude'] ?? '')): ?> (<?= e($pe['latitude']) ?>, <?= e($pe['longitude']) ?>)<?php endif; ?></span>
                                <span>🎟️ Fee: <b><?= format_currency($pe['fee']) ?></b> (Cap: <?= $pe['capacity'] ?>)</span>
                            </div>

                            <?php if ($peConflicts): ?>
                                <div style="margin-top: 12px; background: var(--warning-bg); border: 1px solid #fde68a; color: #92400e; padding: 10px 14px; border-radius: var(--radius-sm); font-size: 12px; font-weight: 600;">
                                    ⚠️ Scheduling Conflict Warning: Same venue and date as <b><?= e($peConflicts[0]['title']) ?></b> (<?= format_time($peConflicts[0]['time']) ?> — <?= strtoupper(e($peConflicts[0]['status'])) ?>).
                                </div>
                            <?php endif; ?>
                        </div>

                        <!-- Action Form -->
                        <div style="background: var(--surface-alt); padding: 20px; border-radius: var(--radius-sm);">
                            <form action="dashboard.php" method="POST" style="display: flex; flex-direction: column; gap: 10px;">
                                <input type="hidden" name="dash_action" value="review_event">
                                <input type="hidden" name="event_id" value="<?= $pe['id'] ?>">

                                <button type="submit" name="decision" value="approve" class="btn btn-success full-width">
                                    ✅ Approve & Publish Live
                                </button>

                                <input type="text" name="rejection_reason" placeholder="Reason if rejecting (optional)" class="form-control" style="font-size: 12px;">

                                <button type="submit" name="decision" value="reject" class="btn btn-danger btn-sm full-width">
                                    ❌ Reject Request
                                </button>
                            </form>
                        </div>
                    </div>
                <?php endforeach; ?>

                <?php if (!$pendingEvents): ?>
                    <div style="text-align: center; padding: 60px 20px; background: var(--surface); border: 1px dashed var(--line); border-radius: var(--radius-md); color: var(--ink-muted);">
                        <span style="font-size: 40px; display: block; margin-bottom: 8px;">✅</span>
                        <h3>No pending approval requests</h3>
                        <p style="font-size: 13px; margin-top: 4px;">All submitted club events have been reviewed.</p>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- TAB 1B: Pending Student College ID Approvals -->
        <div id="tabStudentApprovals" class="tab-content">
            <div class="section-header" style="margin-bottom: 22px;">
                <div>
                    <h3>Student College ID Verification Queue</h3>
                    <p>Verify each new student&apos;s uploaded College Identity Card before granting portal login access.</p>
                </div>
            </div>

            <div style="display: grid; gap: 20px;">
                <?php foreach ($pendingStudents as $ps): ?>
                    <?php $psIdUrl = get_uploaded_media_url($ps['college_id_image'] ?? ''); ?>
                    <div style="background: var(--surface); border: 1px solid var(--line); border-radius: var(--radius-md); padding: 24px; box-shadow: var(--shadow-sm); display: grid; grid-template-columns: minmax(220px, 1.4fr) minmax(180px, 1fr) minmax(220px, 1fr); gap: 20px; align-items: center;">
                        <div>
                            <span class="role-pill organizer" style="margin-bottom: 8px;">PENDING ID VERIFICATION</span>
                            <h4 style="font-size: 19px; font-weight: 800; margin-bottom: 6px;"><?= e($ps['name']) ?></h4>
                            <p style="font-size: 13px; color: var(--ink-muted); line-height: 1.6;">
                                📧 <b>Email:</b> <?= e($ps['email']) ?><br>
                                📞 <b>Phone:</b> <?= e($ps['phone'] ?: '—') ?><br>
                                🎓 <b>Department:</b> <?= e($ps['department'] ?: '—') ?><br>
                                🕒 <b>Submitted:</b> <?= format_date($ps['created_at']) ?>
                            </p>
                        </div>

                        <div style="text-align: center; background: var(--surface-alt); border: 1px solid var(--line); border-radius: var(--radius-sm); padding: 12px;">
                            <p style="font-size: 11px; font-weight: 700; text-transform: uppercase; color: var(--ink-muted); margin-bottom: 8px;">Uploaded College ID Card</p>
                            <?php if ($psIdUrl): ?>
                                <a href="<?= e($psIdUrl) ?>" target="_blank" title="Open full-size College ID card">
                                    <img src="<?= e($psIdUrl) ?>" alt="College ID of <?= e($ps['name']) ?>" style="max-width: 100%; max-height: 150px; border-radius: 6px; border: 1px solid var(--line); margin: 0 auto 8px auto; object-fit: contain;">
                                </a>
                                <a href="<?= e($psIdUrl) ?>" target="_blank" class="btn btn-outline btn-sm" style="font-size: 11px;">🔍 View Full ID Card</a>
                            <?php else: ?>
                                <p style="color: var(--danger); font-size: 12px;">No College ID image uploaded</p>
                            <?php endif; ?>
                        </div>

                        <div style="display: flex; flex-direction: column; gap: 10px;">
                            <form action="dashboard.php" method="POST">
                                <input type="hidden" name="dash_action" value="approve_student">
                                <input type="hidden" name="target_user_id" value="<?= $ps['id'] ?>">
                                <button type="submit" class="btn btn-primary full-width">✓ Approve &amp; Activate Student</button>
                            </form>

                            <form action="dashboard.php" method="POST" style="display: flex; flex-direction: column; gap: 6px;">
                                <input type="hidden" name="dash_action" value="reject_student">
                                <input type="hidden" name="target_user_id" value="<?= $ps['id'] ?>">
                                <input type="text" name="rejection_reason" class="form-control" style="font-size: 12px; padding: 7px 10px;" placeholder="Decline reason (e.g. Unclear or non-college ID)">
                                <button type="submit" class="btn btn-danger full-width btn-sm">✕ Decline Request</button>
                            </form>
                        </div>
                    </div>
                <?php endforeach; ?>

                <?php if (!$pendingStudents): ?>
                    <div style="text-align: center; padding: 60px 20px; background: var(--surface); border: 1px dashed var(--line); border-radius: var(--radius-md); color: var(--ink-muted);">
                        <span style="font-size: 40px; display: block; margin-bottom: 8px;">🪪</span>
                        <h3>No pending student ID approvals</h3>
                        <p style="font-size: 13px; margin-top: 4px;">All newly registered students and their College ID cards have been reviewed.</p>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- TAB 2: Manage Clubs & Assigned Heads -->
        <div id="tabManageClubs" class="tab-content">
            <div class="section-header" style="margin-bottom: 22px;">
                <div>
                    <h3>Campus Clubs & Assigned Leadership</h3>
                    <p>Overview of each society and the student lead granted organizer access.</p>
                </div>
            </div>

            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Club Name</th>
                            <th>Category</th>
                            <th>Designated Club Head</th>
                            <th>Reassign Club Head</th>
                            <th>Followers</th>
                            <th>Total Events</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($allClubs as $ac): ?>
                            <tr>
                                <td>
                                    <div style="display: flex; align-items: center; gap: 10px;">
                                        <?php $acLogoUrl = get_uploaded_media_url($ac['image'] ?? ''); ?>
                                        <?php if ($acLogoUrl): ?>
                                            <img src="<?= e($acLogoUrl) ?>" alt="<?= e($ac['name']) ?> Logo" style="width: 32px; height: 32px; border-radius: 6px; object-fit: cover; flex-shrink: 0;">
                                        <?php endif; ?>
                                        <b><a href="club.php?id=<?= $ac['id'] ?>"><?= e($ac['name']) ?></a></b>
                                    </div>
                                </td>
                                <td><span class="category-tag" style="background: <?= get_category_color($ac['category']) ?>"><?= e($ac['category']) ?></span></td>
                                <td>
                                    <b><?= e($ac['head_name'] ?? 'Unassigned') ?></b><br>
                                    <small style="color: var(--ink-muted);"><?= e($ac['head_email'] ?? '—') ?></small>
                                </td>
                                <td>
                                    <form action="dashboard.php" method="POST" style="display: flex; gap: 6px; align-items: center; margin: 0;">
                                        <input type="hidden" name="dash_action" value="assign_club_head">
                                        <input type="hidden" name="club_id" value="<?= $ac['id'] ?>">
                                        <select name="head_id" class="form-control" style="font-size: 12px; padding: 5px 8px; max-width: 190px;">
                                            <?php foreach ($allUsers as $uOpt): ?>
                                                <?php if ($uOpt['role'] !== 'admin'): ?>
                                                    <option value="<?= $uOpt['id'] ?>" <?= ((int)$ac['created_by'] === (int)$uOpt['id']) ? 'selected' : '' ?>>
                                                        <?= e($uOpt['name']) ?> (<?= e($uOpt['role'] === 'organizer' ? 'Head' : 'Student') ?>)
                                                    </option>
                                                <?php endif; ?>
                                            <?php endforeach; ?>
                                        </select>
                                        <button type="submit" class="btn btn-secondary btn-sm">Assign</button>
                                    </form>
                                </td>
                                <td>👥 <?= $ac['follower_count'] ?></td>
                                <td><?= $ac['total_events'] ?> Events</td>
                                <td>
                                    <a href="club.php?id=<?= $ac['id'] ?>" class="btn btn-outline btn-sm">View Chapter &rarr;</a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- TAB: All Campus Events (Full Administrative View) -->
        <div id="tabAllEvents" class="tab-content">
            <div class="section-header" style="margin-bottom: 22px;">
                <div>
                    <h3>All Campus Events & Live Sessions</h3>
                    <p>Complete directory of all events hosted across all campus clubs.</p>
                </div>
                <div style="display: flex; gap: 10px; flex-wrap: wrap; align-items: center;">
                    <input type="text" id="adminEventSearch" class="dash-live-search" placeholder="🔍 Filter all events...">
                    <a href="analytics.php" class="btn btn-primary btn-sm">📊 Open Analytics &amp; Reports &rarr;</a>
                </div>
            </div>

            <div class="table-responsive">
                <table class="data-table" id="allCampusEventsTable">
                    <thead>
                        <tr>
                            <th>Status</th>
                            <th>Event Title</th>
                            <th>Host Club</th>
                            <th>Date & Time</th>
                            <th>Venue</th>
                            <th>Fee</th>
                            <th>Bookings</th>
                            <th>Administrative Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach (($allCampusEvents ?? []) as $ce): ?>
                            <tr class="admin-event-row" data-search="<?= strtolower(e($ce['title'] . ' ' . $ce['club_name'] . ' ' . $ce['venue'] . ' ' . $ce['status'])) ?>">
                                <td>
                                    <?php if ($ce['status'] === 'approved'): ?>
                                        <span class="role-pill user" style="background: #ecfdf5; color: #065f46; font-size: 10px;">LIVE</span>
                                    <?php elseif ($ce['status'] === 'pending'): ?>
                                        <span class="role-pill organizer" style="background: #fffbeb; color: #b45309; font-size: 10px;">PENDING</span>
                                    <?php else: ?>
                                        <span class="role-pill admin" style="background: #fef2f2; color: #991b1b; font-size: 10px;">REJECTED</span>
                                    <?php endif; ?>
                                </td>
                                <td><b><a href="event.php?id=<?= $ce['id'] ?>"><?= e($ce['title']) ?></a></b></td>
                                <td><?= e($ce['club_name']) ?></td>
                                <td><?= format_date($ce['date']) ?><br><small style="color: var(--ink-muted);"><?= format_time($ce['time']) ?></small></td>
                                <td>
                                    <?= e($ce['venue']) ?>
                                    <?php if (has_valid_coordinates($ce['latitude'] ?? '', $ce['longitude'] ?? '')): ?>
                                        <br><small style="color: var(--ink-muted); font-family: monospace;">📍 <?= e($ce['latitude']) ?>, <?= e($ce['longitude']) ?></small>
                                    <?php endif; ?>
                                </td>
                                <td><b><?= format_currency($ce['fee']) ?></b></td>
                                <td>
                                    <?= $ce['attendee_count'] ?> / <?= $ce['capacity'] ?><br>
                                    <small style="color: var(--success); font-weight: 700;">(<?= $ce['checkin_count'] ?> attended)</small>
                                </td>
                                <td>
                                    <div style="display: flex; gap: 6px; flex-wrap: wrap;">
                                        <button type="button" class="btn btn-outline btn-sm" onclick='openEditEventModal(<?= json_encode([
                                            "id" => (int)$ce["id"],
                                            "title" => $ce["title"],
                                            "description" => $ce["description"],
                                            "date" => $ce["date"],
                                            "time" => $ce["time"],
                                            "venue" => $ce["venue"],
                                            "latitude" => $ce["latitude"] ?? "",
                                            "longitude" => $ce["longitude"] ?? "",
                                            "fee" => (float)$ce["fee"],
                                            "capacity" => (int)$ce["capacity"],
                                            "registration_deadline" => $ce["registration_deadline"] ?? "",
                                            "venue_facilities" => $ce["venue_facilities"] ?? "",
                                            "catering_details" => $ce["catering_details"] ?? "",
                                            "entertainment_details" => $ce["entertainment_details"] ?? "",
                                            "promo_tagline" => $ce["promo_tagline"] ?? "",
                                            "payment_qr_image" => $ce["payment_qr_image"] ?? "",
                                            "payment_upi_id" => $ce["payment_upi_id"] ?? ""
                                        ], JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>✏️ Modify</button>
                                        <?php if ($ce['status'] === 'approved'): ?>
                                            <button type="button" class="btn btn-outline btn-sm" onclick='openReminderModal(<?= (int)$ce["id"] ?>, <?= json_encode($ce["title"], JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>📣 Remind</button>
                                        <?php endif; ?>
                                        <a href="checkin.php?event_id=<?= $ce['id'] ?>" class="btn btn-primary btn-sm">Check-in</a>
                                        <a href="export_attendees.php?event_id=<?= $ce['id'] ?>" class="btn btn-secondary btn-sm">Export CSV</a>
                                        <form action="dashboard.php" method="POST" onsubmit="return confirm('Delete this event?');" style="margin:0;">
                                            <input type="hidden" name="dash_action" value="delete_event">
                                            <input type="hidden" name="event_id" value="<?= $ce['id'] ?>">
                                            <button type="submit" class="btn btn-danger btn-sm">🗑️</button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div id="allEventsPager" class="table-pager"></div>
        </div>

        <!-- TAB 3: Register Club & Head Credentials -->
        <div id="tabCreateClub" class="tab-content">
            <div class="form-card" style="margin: 0 auto;">
                <h3 style="font-size: 22px; font-weight: 800; margin-bottom: 6px;">Register New Club & Generate Head Credentials</h3>
                <p style="font-size: 13px; color: var(--ink-muted); margin-bottom: 24px;">
                    This creates the society profile and provisions the designated student lead with an Organizer login.
                </p>

                <form action="dashboard.php" method="POST">
                    <input type="hidden" name="dash_action" value="admin_create_club_and_head">

                    <h4 style="font-size: 15px; font-weight: 700; margin-bottom: 12px; color: var(--primary);">1. Society Details</h4>
                    <div class="form-row">
                        <div class="form-group">
                            <label>Club / Chapter Name *</label>
                            <input type="text" name="club_name" class="form-control" placeholder="e.g. Robotics & Automation Society" required>
                        </div>
                        <div class="form-group">
                            <label>Category *</label>
                            <select name="category" class="form-control" required>
                                <option value="Technology">Technology & AI</option>
                                <option value="Arts">Arts & Media</option>
                                <option value="Sports">Sports & Fitness</option>
                                <option value="Cultural">Cultural & Music</option>
                                <option value="Academic">Academic & Debate</option>
                            </select>
                        </div>
                    </div>

                    <div class="form-group">
                        <label>Mission & Description *</label>
                        <textarea name="description" class="form-control" placeholder="Brief outline of club activities..." required></textarea>
                    </div>

                    <div class="form-group">
                        <label>Founding Story & History</label>
                        <textarea name="history" class="form-control" placeholder="Origins, milestones, and achievements..."></textarea>
                    </div>

                    <hr style="border: none; border-top: 1px dashed var(--line); margin: 26px 0;">

                    <h4 style="font-size: 15px; font-weight: 700; margin-bottom: 12px; color: var(--primary);">2. Club Head Login Credentials</h4>
                    <div class="form-row">
                        <div class="form-group">
                            <label>Club Head Full Name *</label>
                            <input type="text" name="head_name" class="form-control" placeholder="e.g. Aryan (Robotics Lead)" required>
                        </div>
                        <div class="form-group">
                            <label>Club Head Email Address *</label>
                            <input type="email" name="head_email" class="form-control" placeholder="e.g. roboticshead@localportal.test" required>
                        </div>
                        <div class="form-group">
                            <label>Initial Password *</label>
                            <input type="text" name="head_password" class="form-control" value="lead123" required>
                        </div>
                    </div>

                    <button type="submit" class="btn btn-primary btn-lg full-width" style="margin-top: 10px;">
                        Provision Club & Issue Head Credentials &rarr;
                    </button>
                </form>
            </div>
        </div>

        <!-- TAB 4: User Directory & Permissions -->
        <?php
        $totalStudentsCount = count(array_filter($allUsers, fn($u) => $u['role'] === 'user'));
        $totalOrganizersCount = count(array_filter($allUsers, fn($u) => $u['role'] === 'organizer'));
        $totalAdminsCount = count(array_filter($allUsers, fn($u) => $u['role'] === 'admin'));
        ?>
        <div id="tabUsers" class="tab-content">
            <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 14px; margin-bottom: 18px;">
                <div style="display: flex; gap: 12px; flex-wrap: wrap;">
                    <div class="stat-box" style="padding: 10px 16px;">
                        <b style="color: var(--primary);"><?= $totalStudentsCount ?></b>
                        <span>Students</span>
                    </div>
                    <div class="stat-box" style="padding: 10px 16px;">
                        <b style="color: var(--success);"><?= $totalOrganizersCount ?></b>
                        <span>Club Heads</span>
                    </div>
                    <div class="stat-box" style="padding: 10px 16px;">
                        <b><?= $totalAdminsCount ?></b>
                        <span>Admins</span>
                    </div>
                </div>
                <input type="text" id="userDirectorySearch" class="form-control" placeholder="Search users by name, email, role, or club..." style="max-width: 300px; padding: 8px 12px; font-size: 13px;">
            </div>

            <div class="table-responsive">
                <table class="data-table" id="userDirectoryTable">
                    <thead>
                        <tr>
                            <th>User ID</th>
                            <th>Name &amp; Contact</th>
                            <th>Department</th>
                            <th>Role &amp; Assigned Club</th>
                            <th>Events Joined</th>
                            <th>Registered</th>
                            <th>Role Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($allUsers as $u): ?>
                            <tr class="user-dir-row" data-search="<?= strtolower(e($u['name'] . ' ' . $u['email'] . ' ' . $u['role'] . ' ' . ($u['assigned_club_name'] ?? '') . ' ' . ($u['department'] ?? ''))) ?>">
                                <td>#<?= $u['id'] ?></td>
                                <td>
                                    <b><?= e($u['name']) ?></b><br>
                                    <small style="color: var(--ink-muted);"><?= e($u['email']) ?><?= !empty($u['phone']) ? ' • ' . e($u['phone']) : '' ?></small>
                                </td>
                                <td><?= e($u['department'] ?: '—') ?></td>
                                <td>
                                    <span class="role-pill <?= e($u['role']) ?>"><?= strtoupper(e($u['role'] === 'organizer' ? 'Club Head' : $u['role'])) ?></span>
                                    <?php $uApproval = $u['approval_status'] ?? 'approved'; ?>
                                    <?php if ($u['role'] === 'user'): ?>
                                        <span class="role-pill <?= $uApproval === 'approved' ? 'user' : ($uApproval === 'pending' ? 'organizer' : 'admin') ?>" style="font-size: 10px;">
                                            <?= strtoupper(e($uApproval === 'pending' ? 'Pending ID' : $uApproval)) ?>
                                        </span>
                                    <?php endif; ?>
                                    <?php $uIdUrl = get_uploaded_media_url($u['college_id_image'] ?? ''); ?>
                                    <?php if ($uIdUrl): ?>
                                        <br><a href="<?= e($uIdUrl) ?>" target="_blank" style="font-size: 11px; color: var(--primary); font-weight: 700;">🪪 View College ID</a>
                                    <?php endif; ?>
                                    <?php if (!empty($u['assigned_club_name'])): ?>
                                        <br><small style="color: var(--primary); font-weight: 700;">🏛️ <?= e($u['assigned_club_name']) ?></small>
                                    <?php endif; ?>
                                </td>
                                <td><b><?= (int)($u['events_joined'] ?? 0) ?></b></td>
                                <td><?= format_date($u['created_at']) ?></td>
                                <td>
                                    <?php if ($u['id'] !== $current_user['id'] && $u['role'] !== 'admin'): ?>
                                        <div style="display: flex; gap: 6px; flex-wrap: wrap;">
                                            <?php if ($u['role'] === 'user' && ($u['approval_status'] ?? 'approved') !== 'approved'): ?>
                                                <form action="dashboard.php" method="POST" style="margin: 0;">
                                                    <input type="hidden" name="dash_action" value="approve_student">
                                                    <input type="hidden" name="target_user_id" value="<?= $u['id'] ?>">
                                                    <input type="hidden" name="redirect_tab" value="dashboard.php#tabUsers">
                                                    <button type="submit" class="btn btn-primary btn-sm">✓ Approve ID</button>
                                                </form>
                                            <?php endif; ?>
                                            <form action="dashboard.php" method="POST" style="margin: 0;">
                                                <input type="hidden" name="dash_action" value="change_user_role">
                                                <input type="hidden" name="target_user_id" value="<?= $u['id'] ?>">
                                                <input type="hidden" name="new_role" value="<?= $u['role'] === 'organizer' ? 'user' : 'organizer' ?>">
                                                <button type="submit" class="btn btn-secondary btn-sm">
                                                    Switch to <?= $u['role'] === 'organizer' ? 'Student' : 'Club Head' ?>
                                                </button>
                                            </form>
                                        </div>
                                    <?php else: ?>
                                        <span style="font-size: 11px; color: var(--ink-light);">Default</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div id="usersPager" class="table-pager"></div>
        </div>

        <!-- TAB 5: Payments & Checkout Transactions -->
        <?php
        $allPayments = $db->query("
            SELECT r.id, r.transaction_id, r.amount, r.payment_status, r.payment_method, r.attendee_phone, r.created_at,
                   u.name AS user_name, u.email AS user_email, e.title AS event_title
            FROM registrations r
            JOIN users u ON u.id = r.user_id
            JOIN events e ON e.id = r.event_id
            WHERE (r.status IS NULL OR r.status != 'cancelled')
            ORDER BY r.created_at DESC
            LIMIT 100
        ")->fetchAll();
        ?>
        <div id="tabPayments" class="tab-content">
            <?php
            $rzpKeyId = get_portal_setting($db, 'razorpay_key_id', (string)(getenv('RAZORPAY_KEY_ID') ?: ''));
            $rzpKeySecret = get_portal_setting($db, 'razorpay_key_secret', (string)(getenv('RAZORPAY_KEY_SECRET') ?: ''));
            $rzpConfigured = ($rzpKeyId !== '' && $rzpKeySecret !== '');
            ?>
            <div class="form-card" style="margin: 0 0 24px 0; max-width: none;">
                <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; margin-bottom: 10px;">
                    <h3 style="font-size: 18px; font-weight: 800;">⚡ Razorpay Live / Test Payment Gateway</h3>
                    <span class="role-pill <?= $rzpConfigured ? 'user' : 'organizer' ?>">
                        <?= $rzpConfigured ? '✅ CONNECTED (' . e(substr($rzpKeyId, 0, 12)) . '...)' : '🟡 KEYS NOT SET' ?>
                    </span>
                </div>
                <p style="font-size: 13px; color: var(--ink-muted); margin-bottom: 14px;">
                    Enter your Razorpay Key ID &amp; Key Secret (Test Mode <code>rzp_test_...</code> or Live Mode <code>rzp_live_...</code>) once to enable automatic real-time UPI/QR/Card payment confirmation and instant QR pass issuance. Webhook URL: <code>razorpay_webhook.php</code>
                </p>
                <form action="dashboard.php" method="POST">
                    <input type="hidden" name="dash_action" value="save_razorpay_settings">
                    <div class="form-row">
                        <div class="form-group">
                            <label>Razorpay Key ID</label>
                            <input type="text" name="razorpay_key_id" class="form-control" value="<?= e($rzpKeyId) ?>" placeholder="rzp_test_xxxxxxxxxxxxx">
                        </div>
                        <div class="form-group">
                            <label>Razorpay Key Secret</label>
                            <input type="password" name="razorpay_key_secret" class="form-control" placeholder="<?= $rzpKeySecret !== '' ? 'Saved (leave blank to keep)' : 'Enter Key Secret' ?>">
                        </div>
                        <div class="form-group">
                            <label>Webhook Secret (Optional)</label>
                            <input type="password" name="razorpay_webhook_secret" class="form-control" placeholder="<?= get_portal_setting($db, 'razorpay_webhook_secret', '') !== '' ? 'Saved (leave blank to keep)' : 'Optional webhook secret' ?>">
                        </div>
                    </div>
                    <div style="display: flex; gap: 12px; align-items: center; flex-wrap: wrap;">
                        <button type="submit" class="btn btn-primary btn-sm">Save Razorpay Gateway Keys</button>
                        <label style="font-size: 12px; display: flex; gap: 6px; align-items: center; cursor: pointer;">
                            <input type="checkbox" name="clear_razorpay" value="1"> Clear Razorpay keys
                        </label>
                    </div>
                </form>
            </div>

            <div class="section-header" style="margin-bottom: 18px;">
                <div>
                    <h3>Payments &amp; Enrollment Fee Records</h3>
                    <p>Complete record of student event participation fees, payment methods, and transaction references.</p>
                </div>
                <div class="stat-box" style="padding: 10px 18px;">
                    <b style="color: var(--primary);">₹<?= number_format($adminStats['participation_fees'], 2) ?></b>
                    <span>Total Participation Fees</span>
                </div>
            </div>
            <div class="table-responsive">
                <table class="data-table" id="adminPaymentsTable">
                    <thead>
                        <tr>
                            <th>Txn Ref</th>
                            <th>Attendee</th>
                            <th>Event</th>
                            <th>Method</th>
                            <th>Amount</th>
                            <th>Status</th>
                            <th>Date</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($allPayments as $pm): ?>
                            <tr>
                                <td><code><?= e($pm['transaction_id'] ?: ('FREE-REG-' . $pm['id'])) ?></code></td>
                                <td><b><?= e($pm['user_name']) ?></b><br><small style="color: var(--ink-muted);"><?= e($pm['user_email']) ?></small></td>
                                <td><?= e($pm['event_title']) ?></td>
                                <td><?= e($pm['payment_method'] ?: ((float)$pm['amount'] > 0 ? 'UPI / QR' : 'Free Pass')) ?></td>
                                <td><b><?= format_currency($pm['amount']) ?></b></td>
                                <td><span class="role-pill <?= str_starts_with((string)$pm['payment_status'], 'paid') ? 'organizer' : 'user' ?>"><?= strtoupper(e($pm['payment_status'])) ?></span></td>
                                <td><?= format_date($pm['created_at']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$allPayments): ?>
                            <tr><td colspan="7" style="text-align: center; padding: 30px; color: var(--ink-muted);">No checkout transactions recorded yet.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <div id="paymentsPager" class="table-pager"></div>
        </div>

        <!-- TAB 6: Automated Email / SMS Dispatch Log -->
        <?php
        $commLogs = $db->query("
            SELECT l.*, u.name AS user_name
            FROM notification_logs l
            LEFT JOIN users u ON u.id = l.user_id
            ORDER BY l.created_at DESC
            LIMIT 60
        ")->fetchAll();
        ?>
        <div id="tabCommsLog" class="tab-content">
            <div class="form-card" style="margin: 0 0 24px 0; max-width: none;">
                <h3 style="font-size: 18px; font-weight: 800; margin-bottom: 6px;">SMTP Email Delivery &amp; Specific Email Domain Rules</h3>
                <p style="font-size: 13px; color: var(--ink-muted); margin-bottom: 16px;">
                    Configure an SMTP server (e.g. Gmail App Password) to send real 6-digit verification codes to students&apos; inboxes, and optionally restrict registration to a specific domain (e.g. <code>@college.edu</code>). Without SMTP, local dev mode displays the OTP directly in the registration modal.
                </p>
                <form action="dashboard.php" method="POST">
                    <input type="hidden" name="dash_action" value="save_email_settings">
                    <div class="form-row">
                        <div class="form-group">
                            <label>Allowed Registration Email Domain (Optional)</label>
                            <input type="text" name="allowed_email_domain" class="form-control" value="<?= e(get_portal_setting($db, 'allowed_email_domain', '')) ?>" placeholder="Leave blank for any valid email, or e.g. @college.edu">
                        </div>
                        <div class="form-group">
                            <label>SMTP Host</label>
                            <input type="text" name="smtp_host" class="form-control" value="<?= e(get_portal_setting($db, 'smtp_host', '')) ?>" placeholder="e.g. smtp.gmail.com">
                        </div>
                        <div class="form-group">
                            <label>SMTP Port</label>
                            <input type="number" name="smtp_port" class="form-control" value="<?= e(get_portal_setting($db, 'smtp_port', '587')) ?>" placeholder="587 or 465">
                        </div>
                    </div>
                    <div class="form-row">
                        <div class="form-group">
                            <label>SMTP Username</label>
                            <input type="text" name="smtp_user" class="form-control" value="<?= e(get_portal_setting($db, 'smtp_user', '')) ?>" placeholder="yourname@gmail.com">
                        </div>
                        <div class="form-group">
                            <label>SMTP Password / App Password</label>
                            <input type="password" name="smtp_pass" class="form-control" placeholder="<?= get_portal_setting($db, 'smtp_pass', '') !== '' ? 'Saved (leave blank to keep)' : '16-char App Password' ?>">
                        </div>
                        <div class="form-group">
                            <label>From Email</label>
                            <input type="email" name="smtp_from" class="form-control" value="<?= e(get_portal_setting($db, 'smtp_from', '')) ?>" placeholder="yourname@gmail.com">
                        </div>
                    </div>
                    <div style="display: flex; gap: 12px; align-items: center; flex-wrap: wrap;">
                        <button type="submit" class="btn btn-primary btn-sm">Save Email &amp; Domain Settings</button>
                        <label style="font-size: 12px; display: flex; gap: 6px; align-items: center; cursor: pointer;">
                            <input type="checkbox" name="clear_smtp" value="1"> Clear SMTP settings
                        </label>
                    </div>
                </form>

                <hr style="border: none; border-top: 1px dashed var(--line); margin: 16px 0;">
                <form action="dashboard.php" method="POST" style="display: flex; gap: 10px; align-items: center; flex-wrap: wrap;">
                    <input type="hidden" name="dash_action" value="test_smtp_email">
                    <input type="email" name="test_smtp_to" class="form-control" style="max-width: 280px; padding: 7px 12px; font-size: 13px;" value="<?= e($current_user['email']) ?>" placeholder="Test recipient email" required>
                    <button type="submit" class="btn btn-secondary btn-sm">✉️ Send Test Email</button>
                    <small style="color: var(--ink-muted);">For Gmail: use Host <code>smtp.gmail.com</code>, Port <code>587</code>, and a 16-char Google App Password.</small>
                </form>
            </div>

            <div class="section-header" style="margin-bottom: 18px;">
                <div>
                    <h3>Automated Email &amp; SMS Dispatch Log</h3>
                    <p>Audit trail of automated Email &amp; SMS alerts triggered by approvals, invites, and reminders (for users with Email/SMS digest enabled).</p>
                </div>
                <form action="dashboard.php" method="POST" style="margin: 0;">
                    <input type="hidden" name="dash_action" value="dispatch_upcoming_reminders">
                    <button type="submit" class="btn btn-primary btn-sm">⏰ Auto-Remind Upcoming (24h)</button>
                </form>
            </div>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Channel</th>
                            <th>Recipient</th>
                            <th>Subject</th>
                            <th>Message</th>
                            <th>Status</th>
                            <th>Timestamp</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($commLogs as $cl): ?>
                            <tr>
                                <td><span class="role-pill <?= $cl['delivery_type'] === 'sms' ? 'organizer' : 'user' ?>"><?= strtoupper(e($cl['delivery_type'])) ?></span></td>
                                <td><b><?= e($cl['user_name'] ?? 'User') ?></b><br><small style="color: var(--ink-muted);"><?= e($cl['recipient_email'] ?: $cl['recipient_phone']) ?></small></td>
                                <td><b><?= e($cl['subject']) ?></b></td>
                                <td style="max-width: 300px; font-size: 12px; color: var(--ink-muted);"><?= e($cl['body']) ?></td>
                                <td><span class="role-pill user" style="font-size: 10px;">SENT (SIM)</span></td>
                                <td><?= format_date($cl['created_at']) ?> <?= format_time($cl['created_at']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$commLogs): ?>
                            <tr><td colspan="6" style="text-align: center; padding: 30px; color: var(--ink-muted);">No automated Email/SMS logs dispatched yet. Trigger an approval, invite, or reminder to see logs here.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- TAB 7: AI Chatbot Settings (Gemini API + Local Fallback) -->
        <?php
        $storedApiKey = (string)$db->query("SELECT setting_value FROM portal_settings WHERE setting_key = 'gemini_api_key'")->fetchColumn();
        $storedModel = (string)($db->query("SELECT setting_value FROM portal_settings WHERE setting_key = 'gemini_model'")->fetchColumn() ?: 'gemini-3.5-flash-lite');
        $hasEnvKey = !empty(getenv('GEMINI_API_KEY'));
        $isAiConfigured = $hasEnvKey || ($storedApiKey !== '');
        ?>
        <div id="tabAiSettings" class="tab-content">
            <div class="form-card" style="margin: 0 auto;">
                <h3 style="font-size: 22px; font-weight: 800; margin-bottom: 6px;">🤖 AI Chatbot Configuration</h3>
                <p style="font-size: 13px; color: var(--ink-muted); margin-bottom: 18px;">
                    The floating chatbot uses <b>Gemini AI</b> grounded in your live SQLite events, clubs, and user tickets—and automatically falls back to the <b>Smart Local DB Assistant</b> if offline or unconfigured.
                </p>

                <div style="padding: 12px 16px; border-radius: var(--radius-sm); margin-bottom: 20px; font-size: 13px; font-weight: 700;
                    background: <?= $isAiConfigured ? 'var(--success-bg)' : 'var(--warning-bg)' ?>;
                    color: <?= $isAiConfigured ? '#065f46' : '#92400e' ?>;
                    border: 1px solid <?= $isAiConfigured ? '#a7f3d0' : '#fde68a' ?>;">
                    Status: <?= $isAiConfigured ? '✅ Gemini API Key Configured (with automatic Local DB fallback)' : '🟡 Running in Local DB Fallback Mode (paste a Gemini API key below to enable Gemini AI)' ?>
                </div>

                <form action="dashboard.php" method="POST">
                    <input type="hidden" name="dash_action" value="save_ai_settings">

                    <div class="form-group">
                        <label>Gemini API Key <?= $storedApiKey !== '' ? '(Saved: ' . e(substr($storedApiKey, 0, 6)) . '••••' . e(substr($storedApiKey, -4)) . ')' : '' ?></label>
                        <input type="password" name="gemini_api_key" class="form-control" placeholder="<?= $storedApiKey !== '' ? 'Leave blank to keep existing key, or paste new key...' : 'Paste your Gemini API key (AIza...)' ?>">
                        <p class="form-hint">You can also set the <code>GEMINI_API_KEY</code> environment variable instead.</p>
                    </div>

                    <div class="form-group">
                        <label>Gemini Model</label>
                        <select name="gemini_model" class="form-control">
                            <option value="gemini-3.5-flash-lite" <?= $storedModel === 'gemini-3.5-flash-lite' ? 'selected' : '' ?>>gemini-3.5-flash-lite (Latest &amp; Recommended)</option>
                            <option value="gemini-3.5-flash" <?= $storedModel === 'gemini-3.5-flash' ? 'selected' : '' ?>>gemini-3.5-flash</option>
                            <option value="gemini-2.5-flash" <?= $storedModel === 'gemini-2.5-flash' ? 'selected' : '' ?>>gemini-2.5-flash</option>
                            <option value="gemini-2.5-pro" <?= $storedModel === 'gemini-2.5-pro' ? 'selected' : '' ?>>gemini-2.5-pro</option>
                        </select>
                    </div>

                    <?php if ($storedApiKey !== ''): ?>
                        <label style="display: flex; gap: 8px; align-items: center; margin-bottom: 16px; font-size: 13px; cursor: pointer;">
                            <input type="checkbox" name="clear_gemini_key" value="1">
                            <span>Clear saved API key and revert to Local DB mode</span>
                        </label>
                    <?php endif; ?>

                    <div style="display: flex; gap: 10px; flex-wrap: wrap;">
                        <button type="submit" class="btn btn-primary">Save AI Settings</button>
                        <button type="button" class="btn btn-outline" onclick="toggleChatbot(true)">💬 Test Chatbot Widget</button>
                    </div>
                </form>
            </div>
        </div>

    <!-- ========================================================= -->
    <!-- 3. STUDENT ACTIVITY DASHBOARD -->
    <!-- ========================================================= -->
    <?php else: ?>
        <div class="dashboard-nav-tabs">
            <button type="button" class="tab-btn active" data-tab-target="tabStudentTickets">🎟️ My Event Tickets (<?= count($tickets) ?>)</button>
            <button type="button" class="tab-btn" data-tab-target="tabFollowed">👥 Clubs I Follow (<?= count($followedClubs) ?>)</button>
        </div>

        <!-- Followed Clubs Panel -->
        <div id="tabFollowed" class="tab-content">
            <div class="clubs-grid">
                <?php foreach ($followedClubs as $fc): ?>
                    <a href="club.php?id=<?= $fc['id'] ?>" class="club-card">
                        <?php $fcLogoUrl = get_uploaded_media_url($fc['image'] ?? ''); ?>
                        <div class="club-icon" style="color: <?= get_category_color($fc['category']) ?>;">
                            <?php if ($fcLogoUrl): ?>
                                <img src="<?= e($fcLogoUrl) ?>" alt="<?= e($fc['name']) ?> Logo">
                            <?php else: ?>
                                ★
                            <?php endif; ?>
                        </div>
                        <div class="club-info">
                            <span style="font-size: 11px; font-weight: 800; color: var(--primary); text-transform: uppercase;"><?= e($fc['category']) ?></span>
                            <h3><?= e($fc['name']) ?></h3>
                            <p><?= e($fc['description']) ?></p>
                            <span style="font-size: 12px; font-weight: 700; color: var(--success);"><?= $fc['active_events'] ?> Active Upcoming Events &rarr;</span>
                        </div>
                    </a>
                <?php endforeach; ?>

                <?php if (!$followedClubs): ?>
                    <div style="grid-column: 1 / -1; text-align: center; padding: 50px 20px; background: var(--surface); border: 1px dashed var(--line); border-radius: var(--radius-md);">
                        <p style="color: var(--ink-muted);">You are not following any clubs yet. Follow your favourite clubs to get notified of new sessions!</p>
                        <a href="index.php#clubs" class="btn btn-primary btn-sm" style="margin-top: 12px;">Browse Clubs</a>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>

    <?php if (has_role('user')): ?>
    <!-- Student Event Tickets Tab (Students Only) -->
    <div id="tabStudentTickets" class="tab-content active">
        <div class="tickets-grid">
            <?php foreach ($tickets as $reg): ?>
                <?php $checked = ((int)$reg['attendance'] === 1); ?>
                <div class="ticket-pass">
                    <div class="ticket-pass-header" style="display: flex; justify-content: space-between; align-items: center;">
                        <div>
                            <span style="font-size: 10px; font-weight: 800; color: var(--accent); text-transform: uppercase;"><?= e($reg['club_name']) ?></span>
                            <h3><?= e($reg['title']) ?></h3>
                        </div>
                        <span class="role-pill <?= $checked ? 'admin' : 'user' ?>">
                            <?= $checked ? '✓ Checked In' : 'Active Pass' ?>
                        </span>
                    </div>

                    <div class="ticket-pass-body">
                        <div class="ticket-qr-area" style="width: 110px;">
                            <div style="font-size: 28px; margin-bottom: 6px;">🎟️</div>
                            <code style="font-size: 10px; font-weight: 800;"><?= substr(e($reg['qr_token']), 0, 8) ?></code>
                        </div>

                        <div class="ticket-details">
                            <div class="ticket-detail-item">
                                <label>Date & Time</label>
                                <b><?= format_date($reg['date']) ?></b><br>
                                <small style="color: var(--ink-muted);"><?= format_time($reg['time']) ?></small>
                            </div>
                            <div class="ticket-detail-item">
                                <label>Venue</label>
                                <b><?= e($reg['venue']) ?></b>
                            </div>
                            <div class="ticket-detail-item">
                                <label>Fee Paid</label>
                                <b><?= format_currency($reg['amount']) ?></b>
                            </div>
                        </div>
                    </div>

                    <div class="ticket-pass-footer" style="flex-wrap: wrap; gap: 8px;">
                        <a href="ticket.php?token=<?= urlencode($reg['qr_token']) ?>" class="btn btn-primary btn-sm">View QR Ticket Pass</a>
                        <?php if ($checked): ?>
                            <a href="certificate.php?token=<?= urlencode($reg['qr_token']) ?>" class="btn btn-success btn-sm">🎓 Certificate</a>
                        <?php endif; ?>
                        <a href="event.php?id=<?= $reg['event_id'] ?>#reviews" class="btn btn-outline btn-sm">Review Event</a>
                    </div>
                </div>
            <?php endforeach; ?>

            <?php if (!$tickets): ?>
                <div style="grid-column: 1 / -1; text-align: center; padding: 60px 20px; background: var(--surface); border: 1px dashed var(--line); border-radius: var(--radius-md);">
                    <p style="color: var(--ink-muted);">No tickets reserved yet.</p>
                    <a href="index.php#events" class="btn btn-primary btn-sm" style="margin-top: 10px;">Discover Events Now</a>
                </div>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>
</div>
</div>

<!-- Modify Event Modal -->
<?php if (has_role(['organizer', 'admin'])): ?>
<div id="editEventModal" class="modal-overlay">
    <div class="modal-container" style="max-width: 680px;">
        <div class="modal-header">
            <h3>Modify Event Details</h3>
            <button type="button" class="modal-close-btn" onclick="closeModal('editEventModal')">&times;</button>
        </div>
        <div class="modal-body">
            <form action="dashboard.php" method="POST" enctype="multipart/form-data">
                <input type="hidden" name="dash_action" value="edit_event">
                <input type="hidden" name="event_id" id="editEventId" value="">

                <div class="form-group">
                    <label>Event Title *</label>
                    <input type="text" name="title" id="editEventTitle" class="form-control" required>
                </div>

                <div class="form-group">
                    <label>Description &amp; Agenda *</label>
                    <textarea name="description" id="editEventDescription" class="form-control" required></textarea>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label>Event Date *</label>
                        <input type="date" name="date" id="editEventDate" class="form-control" required>
                    </div>
                    <div class="form-group">
                        <label>Start Time *</label>
                        <input type="time" name="time" id="editEventTime" class="form-control" required>
                    </div>
                    <div class="form-group">
                        <label>Venue / Hall *</label>
                        <input type="text" name="venue" id="editEventVenue" class="form-control" required>
                    </div>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label>Latitude</label>
                        <input type="text" name="latitude" id="editEventLat" class="form-control" placeholder="e.g. 12.9716">
                    </div>
                    <div class="form-group">
                        <label>Longitude</label>
                        <input type="text" name="longitude" id="editEventLng" class="form-control" placeholder="e.g. 77.5946">
                    </div>
                    <div class="form-group" style="display: flex; align-items: flex-end;">
                        <button type="button" class="btn btn-outline btn-sm full-width" onclick="detectGeoCoords('editEventLat', 'editEventLng')">📍 Detect GPS</button>
                    </div>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label>Ticket Fee (₹)</label>
                        <input type="number" name="fee" id="editEventFee" min="0" step="1" class="form-control" oninput="toggleEditPaymentQrBox()" required>
                    </div>
                    <div class="form-group">
                        <label>Max Capacity</label>
                        <input type="number" name="capacity" id="editEventCapacity" min="1" max="1000" class="form-control" required>
                    </div>
                    <div class="form-group">
                        <label>Registration Deadline</label>
                        <input type="date" name="registration_deadline" id="editEventDeadline" class="form-control">
                    </div>
                </div>

                <div id="editPaymentQrBox" style="display: none; background: var(--primary-light); border: 1px solid #bfdbfe; border-radius: var(--radius-sm); padding: 12px 14px; margin-bottom: 14px;">
                    <div class="form-row">
                        <div class="form-group" style="margin-bottom: 0;">
                            <label>Payment QR Image <span id="editQrStatusHint" style="font-weight: 400; color: var(--ink-muted);"></span></label>
                            <input type="file" name="payment_qr_image" id="editPaymentQrInput" accept="image/*" class="form-control">
                        </div>
                        <div class="form-group" style="margin-bottom: 0;">
                            <label>Club UPI ID (Optional)</label>
                            <input type="text" name="payment_upi_id" id="editEventUpiId" class="form-control" placeholder="e.g. club@okicici">
                        </div>
                    </div>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label>Venue Facilities</label>
                        <input type="text" name="venue_facilities" id="editEventFacilities" class="form-control" placeholder="e.g. Projector, Wi-Fi, AC Hall">
                    </div>
                    <div class="form-group">
                        <label>Catering Services</label>
                        <input type="text" name="catering_details" id="editEventCatering" class="form-control" placeholder="e.g. Tea, Coffee &amp; Snacks">
                    </div>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label>Entertainment Coordination</label>
                        <input type="text" name="entertainment_details" id="editEventEntertainment" class="form-control" placeholder="e.g. Live Music, Quiz, Host">
                    </div>
                    <div class="form-group">
                        <label>Advertisement / Promo Tagline</label>
                        <input type="text" name="promo_tagline" id="editEventPromo" class="form-control" placeholder="e.g. Verified Certificate + Prizes">
                    </div>
                </div>

                <div class="form-group">
                    <label>Replace Banner Image (Optional)</label>
                    <input type="file" name="banner_image" accept="image/*" class="form-control">
                </div>

                <button type="submit" class="btn btn-primary full-width btn-lg">Save Modified Event Details</button>
            </form>
        </div>
    </div>
</div>

<!-- Send Event Reminder / Announcement Modal -->
<div id="reminderModal" class="modal-overlay">
    <div class="modal-container">
        <div class="modal-header">
            <h3>Send Event Reminder / Update</h3>
            <button type="button" class="modal-close-btn" onclick="closeModal('reminderModal')">&times;</button>
        </div>
        <div class="modal-body">
            <p style="font-size: 13px; color: var(--ink-muted); margin-bottom: 16px;">
                Broadcasting to all confirmed attendees of <b id="reminderEventName">Event</b>.
            </p>
            <form action="dashboard.php" method="POST">
                <input type="hidden" name="dash_action" value="send_event_reminder">
                <input type="hidden" name="event_id" id="reminderEventId" value="">

                <div class="form-group">
                    <label>Notification Subject *</label>
                    <input type="text" name="reminder_title" id="reminderTitleInput" class="form-control" required>
                </div>

                <div class="form-group">
                    <label>Reminder / Announcement Message *</label>
                    <textarea name="reminder_message" class="form-control" placeholder="e.g. Doors open 15 minutes early. Please keep your QR pass ready!" required></textarea>
                </div>

                <button type="submit" class="btn btn-primary full-width">📣 Dispatch Notification to Attendees</button>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<script>
function syncTabFromHash() {
    const hash = window.location.hash;
    if (hash) {
        const tabId = hash.replace('#', '');
        if (typeof window.activateTab === 'function') {
            window.activateTab(tabId);
        } else {
            const targetBtn = document.querySelector('[data-tab-target="' + tabId + '"]');
            if (targetBtn) targetBtn.click();
        }
    }
}
document.addEventListener('DOMContentLoaded', syncTabFromHash);
window.addEventListener('hashchange', syncTabFromHash);

function detectGeoCoords(latId, lngId) {
    if (!navigator.geolocation) {
        alert('Geolocation is not supported by your browser.');
        return;
    }
    navigator.geolocation.getCurrentPosition(
        function(pos) {
            document.getElementById(latId).value = pos.coords.latitude.toFixed(6);
            document.getElementById(lngId).value = pos.coords.longitude.toFixed(6);
        },
        function() {
            alert('Unable to retrieve location automatically. You can enter coordinates manually.');
        }
    );
}

function applyCampusPreset(selectEl, venueId, latId, lngId) {
    if (!selectEl.value) return;
    const parts = selectEl.value.split('|');
    if (parts.length === 3) {
        const venueInput = document.getElementById(venueId);
        if (venueInput && !venueInput.value.trim()) {
            venueInput.value = parts[0];
        }
        document.getElementById(latId).value = parts[1];
        document.getElementById(lngId).value = parts[2];
    }
}

function openEditEventModal(ev) {
    document.getElementById('editEventId').value = ev.id || '';
    document.getElementById('editEventTitle').value = ev.title || '';
    document.getElementById('editEventDescription').value = ev.description || '';
    document.getElementById('editEventDate').value = ev.date || '';
    document.getElementById('editEventTime').value = ev.time || '';
    document.getElementById('editEventVenue').value = ev.venue || '';
    document.getElementById('editEventLat').value = ev.latitude || '';
    document.getElementById('editEventLng').value = ev.longitude || '';
    document.getElementById('editEventFee').value = ev.fee ?? 0;
    document.getElementById('editEventCapacity').value = ev.capacity ?? 100;
    document.getElementById('editEventDeadline').value = ev.registration_deadline || '';
    document.getElementById('editEventFacilities').value = ev.venue_facilities || '';
    document.getElementById('editEventCatering').value = ev.catering_details || '';
    document.getElementById('editEventEntertainment').value = ev.entertainment_details || '';
    document.getElementById('editEventPromo').value = ev.promo_tagline || '';
    document.getElementById('editEventUpiId').value = ev.payment_upi_id || '';
    window._editHasExistingQr = Boolean(ev.payment_qr_image);
    const qrHint = document.getElementById('editQrStatusHint');
    if (qrHint) {
        qrHint.textContent = window._editHasExistingQr ? '(QR uploaded — upload new file to replace)' : '(Required for paid events)';
    }
    toggleEditPaymentQrBox();
    openModal('editEventModal');
}

function toggleAddPaymentQrBox() {
    const feeEl = document.getElementById('addEventFeeInput');
    const box = document.getElementById('addPaymentQrBox');
    const input = document.getElementById('addPaymentQrInput');
    if (!feeEl || !box || !input) return;
    const isPaid = parseFloat(feeEl.value || '0') > 0;
    box.style.display = isPaid ? 'block' : 'none';
    input.required = isPaid;
}

function toggleEditPaymentQrBox() {
    const feeEl = document.getElementById('editEventFee');
    const box = document.getElementById('editPaymentQrBox');
    const input = document.getElementById('editPaymentQrInput');
    if (!feeEl || !box || !input) return;
    const isPaid = parseFloat(feeEl.value || '0') > 0;
    box.style.display = isPaid ? 'block' : 'none';
    input.required = isPaid && !window._editHasExistingQr;
}

function openReminderModal(eventId, eventTitle) {
    document.getElementById('reminderEventId').value = eventId;
    document.getElementById('reminderEventName').innerText = eventTitle;
    document.getElementById('reminderTitleInput').value = 'Reminder: ' + eventTitle;
    openModal('reminderModal');
}

</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
