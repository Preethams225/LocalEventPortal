<?php
/**
 * LocalEvent Portal - Club Chapter Profile, History, Photo Gallery & Followers
 */

require_once __DIR__ . '/includes/header.php';

$club_id = (int)($_GET['id'] ?? 0);

// Fetch club details
$stmt = $db->prepare("
    SELECT c.*, u.name AS organizer_name, u.email AS organizer_email, u.id AS organizer_id
    FROM clubs c
    LEFT JOIN users u ON u.id = c.created_by
    WHERE c.id = ?
");
$stmt->execute([$club_id]);
$club = $stmt->fetch();

if (!$club) {
    set_flash('err', 'Club not found.');
    redirect('index.php#clubs');
}

$page_title = $club['name'] . ' — LocalEvent';

// Handle Club Actions (Follow/Unfollow, Add Photo, Message Club)
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['club_action'])) {
    require_login();
    require_valid_csrf('club.php?id=' . $club_id);
    $act = $_POST['club_action'];

    // 1. Follow / Unfollow Toggle
    if ($act === 'toggle_follow') {
        $isFollowing = is_following_club($db, $club_id, $current_user['id']);
        if ($isFollowing) {
            $del = $db->prepare("DELETE FROM club_followers WHERE club_id = ? AND user_id = ?");
            $del->execute([$club_id, $current_user['id']]);
            set_flash('info', 'You have unfollowed ' . htmlspecialchars($club['name']) . '.');
        } else {
            db_insert_ignore($db, 'club_followers', ['club_id', 'user_id'], [$club_id, $current_user['id']]);
            set_flash('ok', '🎉 You are now following ' . htmlspecialchars($club['name']) . '! You will be notified of new events.');
        }
        redirect('club.php?id=' . $club_id);
    }

    // 2. Add Photo to Club Gallery (Only Club Head or Admin)
    if ($act === 'add_photo' && ($current_user['id'] == $club['created_by'] || has_role('admin'))) {
        $caption = trim($_POST['caption'] ?? '');
        $upload_err = null;
        $img = handle_image_upload($_FILES['club_photo'] ?? null, 'uploads', $upload_err);

        if ($upload_err) {
            set_flash('err', $upload_err);
        } elseif ($img) {
            $ins = $db->prepare("INSERT INTO club_photos (club_id, image, caption) VALUES (?, ?, ?)");
            $ins->execute([$club_id, $img, $caption]);
            set_flash('ok', 'Photo added to club showcase gallery!');
        }
        redirect('club.php?id=' . $club_id . '#gallery');
    }

    // 3. Send Message to Club Head
    if ($act === 'message_club') {
        $subject = trim($_POST['subject'] ?? '');
        $message = trim($_POST['message'] ?? '');

        if (!empty($message) && !empty($club['created_by'])) {
            $ins = $db->prepare("
                INSERT INTO messages (sender_id, receiver_id, club_id, type, subject, message)
                VALUES (?, ?, ?, 'student_to_club', ?, ?)
            ");
            $ins->execute([$current_user['id'], $club['created_by'], $club_id, $subject, $message]);

            // Notify Club Head
            create_notification(
                $db,
                $club['created_by'],
                'New Student Inquiry for ' . $club['name'],
                $current_user['name'] . ' sent an inquiry: "' . ($subject ?: 'General Query') . '"',
                'messages.php',
                'inquiries'
            );

            set_flash('ok', 'Your message was delivered to the Club Head!');
        }
        redirect('club.php?id=' . $club_id . '#contact');
    }
}

// Fetch Upcoming Events
$today = date('Y-m-d');
$upStmt = $db->prepare("
    SELECT e.*, (SELECT COUNT(*) FROM registrations r WHERE r.event_id = e.id AND (r.status IS NULL OR r.status != 'cancelled')) AS attendee_count
    FROM events e
    WHERE e.club_id = ? AND e.status = 'approved' AND e.date >= ?
    ORDER BY e.date ASC
");
$upStmt->execute([$club_id, $today]);
$upcomingEvents = $upStmt->fetchAll();

// Fetch Past Historical Events
$pastStmt = $db->prepare("
    SELECT e.*, (SELECT COUNT(*) FROM registrations r WHERE r.event_id = e.id AND (r.status IS NULL OR r.status != 'cancelled')) AS attendee_count
    FROM events e
    WHERE e.club_id = ? AND e.status = 'approved' AND e.date < ?
    ORDER BY e.date DESC
");
$pastStmt->execute([$club_id, $today]);
$pastEvents = $pastStmt->fetchAll();

// Fetch Club Photos
$photos = get_club_photos($db, $club_id);
$followerCount = get_club_follower_count($db, $club_id);
$isFollowing = $current_user ? is_following_club($db, $club_id, $current_user['id']) : false;
$isClubLead = $current_user && ($current_user['id'] == $club['created_by'] || has_role('admin'));
$catColor = get_category_color($club['category']);
?>

<div class="section" style="max-width: 1100px;">
    <!-- Breadcrumb -->
    <div style="font-size: 13px; color: var(--ink-muted); margin-bottom: 20px;">
        <a href="index.php">Home</a> &gt; <a href="index.php#clubs">Clubs</a> &gt; <span><?= e($club['name']) ?></span>
    </div>

    <!-- Club Profile Header Card -->
    <div style="background: var(--surface); border: 1px solid var(--line); border-radius: var(--radius-lg); padding: 40px; margin-bottom: 36px; box-shadow: var(--shadow-sm); display: flex; gap: 30px; align-items: flex-start; flex-wrap: wrap;">
        <?php $clubLogoUrl = get_uploaded_media_url($club['image'] ?? ''); ?>
        <div style="width: 86px; height: 86px; border-radius: var(--radius-md); background: <?= $catColor ?>15; color: <?= $catColor ?>; display: grid; place-items: center; font-size: 42px; font-weight: 900; flex-shrink: 0; overflow: hidden; border: 1px solid var(--line);">
            <?php if ($clubLogoUrl): ?>
                <img src="<?= e($clubLogoUrl) ?>" alt="<?= e($club['name']) ?> Logo" style="width: 100%; height: 100%; object-fit: cover; display: block;">
            <?php else: ?>
                ★
            <?php endif; ?>
        </div>

        <div style="flex: 1; min-width: 280px;">
            <div style="display: flex; gap: 10px; align-items: center; margin-bottom: 6px;">
                <span style="font-size: 11px; font-weight: 800; color: <?= $catColor ?>; text-transform: uppercase; letter-spacing: 1px;">
                    <?= e($club['category']) ?> Chapter
                </span>
                <span class="role-pill user" style="font-size: 11px;">
                    👥 <?= $followerCount ?> Followers
                </span>
            </div>

            <h1 style="font-size: clamp(26px, 3.5vw, 36px); font-weight: 900; margin-bottom: 10px;"><?= e($club['name']) ?></h1>
            <p style="color: var(--ink-muted); font-size: 15px; line-height: 1.6; max-width: 750px;">
                <?= e($club['description']) ?>
            </p>

            <div style="margin-top: 16px; font-size: 13px; color: var(--ink-muted); display: flex; gap: 20px; flex-wrap: wrap;">
                <span>Club Head: <b style="color: var(--ink);"><?= e($club['organizer_name'] ?? 'Faculty / Student Lead') ?></b></span>
                <span>Established: <b><?= format_date($club['created_at']) ?></b></span>
            </div>
        </div>

        <!-- Action Buttons (Follow + Message) -->
        <div style="display: flex; flex-direction: column; gap: 10px;">
            <?php if ($current_user): ?>
                <form action="club.php?id=<?= $club['id'] ?>" method="POST" style="margin: 0;">
                    <input type="hidden" name="club_action" value="toggle_follow">
                    <button type="submit" class="btn <?= $isFollowing ? 'btn-secondary' : 'btn-primary' ?> full-width">
                        <?= $isFollowing ? '✓ Following Club' : '+ Follow for Updates' ?>
                    </button>
                </form>

                <a href="#contact" class="btn btn-outline btn-sm full-width" onclick="document.querySelector('[data-tab-target=\'tabContact\']').click()">
                    💬 Ask Club Head
                </a>
            <?php else: ?>
                <button type="button" onclick="openModal('authModal')" class="btn btn-primary full-width">
                    Sign in to Follow
                </button>
            <?php endif; ?>

            <?php if ($isClubLead): ?>
                <a href="dashboard.php" class="btn btn-secondary btn-sm full-width" style="margin-top: 6px;">
                    ⚙️ Manage Club Portal
                </a>
            <?php endif; ?>
        </div>
    </div>

    <!-- Navigation Tabs for Club Profile -->
    <div class="tabs-container">
        <div class="dashboard-nav-tabs">
            <button type="button" class="tab-btn active" data-tab-target="tabEvents">🔥 Upcoming Events (<?= count($upcomingEvents) ?>)</button>
            <button type="button" class="tab-btn" data-tab-target="tabHistory">📜 Club History & Mission</button>
            <button type="button" class="tab-btn" data-tab-target="tabGallery">📸 Photo Gallery (<?= count($photos) ?>)</button>
            <button type="button" class="tab-btn" data-tab-target="tabPast">🏆 Past Event Archive (<?= count($pastEvents) ?>)</button>
            <button type="button" class="tab-btn" data-tab-target="tabContact">✉️ Contact / Inquiries</button>
        </div>

        <!-- TAB 1: Upcoming Events -->
        <div id="tabEvents" class="tab-content active">
            <div class="events-grid">
                <?php foreach ($upcomingEvents as $ev): ?>
                    <?php
                    $isPaid = (float)$ev['fee'] > 0;
                    $capacity = (int)$ev['capacity'];
                    $attendees = (int)$ev['attendee_count'];
                    $hasBanner = !empty($ev['banner_image']) && file_exists(__DIR__ . '/uploads/' . $ev['banner_image']);
                    ?>
                    <article class="event-card">
                        <div class="event-card-media">
                            <?php if ($hasBanner): ?>
                                <img src="uploads/<?= e($ev['banner_image']) ?>" alt="<?= e($ev['title']) ?>">
                            <?php endif; ?>
                            <div class="event-card-media-overlay"></div>
                            <div class="event-date-badge">
                                <span class="day"><?= date('d', strtotime($ev['date'])) ?></span>
                                <span class="month"><?= date('M', strtotime($ev['date'])) ?></span>
                            </div>
                            <div class="event-card-badges">
                                <span class="category-tag" style="background-color: <?= $catColor ?>"><?= e($club['category']) ?></span>
                                <span class="price-tag <?= $isPaid ? 'paid' : 'free' ?>"><?= format_currency($ev['fee']) ?></span>
                            </div>
                        </div>

                        <div class="event-card-body">
                            <h3 class="event-title"><?= e($ev['title']) ?></h3>
                            <p class="event-desc"><?= e($ev['description']) ?></p>

                            <div class="event-meta-info">
                                <div class="meta-item"><span>📍</span> <span><?= e($ev['venue']) ?></span></div>
                                <div class="meta-item"><span>🕒</span> <span><?= format_time($ev['time']) ?> (<?= format_date($ev['date']) ?>)</span></div>
                            </div>

                            <div style="margin-top: 18px;">
                                <a href="event.php?id=<?= $ev['id'] ?>" class="btn btn-primary full-width btn-sm">
                                    View Details & Book Pass &rarr;
                                </a>
                            </div>
                        </div>
                    </article>
                <?php endforeach; ?>

                <?php if (!$upcomingEvents): ?>
                    <div style="grid-column: 1 / -1; text-align: center; padding: 50px 20px; background: var(--surface); border: 1px dashed var(--line); border-radius: var(--radius-md);">
                        <p style="color: var(--ink-muted);">No upcoming events scheduled right now. Follow this club to get alerted as soon as new sessions are published!</p>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- TAB 2: Club History & Mission -->
        <div id="tabHistory" class="tab-content">
            <div style="background: var(--surface); border: 1px solid var(--line); border-radius: var(--radius-md); padding: 36px; box-shadow: var(--shadow-sm); line-height: 1.8;">
                <h3 style="font-size: 22px; font-weight: 800; margin-bottom: 16px;">Origins & Milestones</h3>
                <p style="font-size: 15px; color: var(--ink); white-space: pre-line;">
                    <?= !empty($club['history']) ? e($club['history']) : 'This society is dedicated to fostering hands-on peer collaboration, student leadership, and high-impact extracurricular projects across campus.' ?>
                </p>

                <hr style="border: none; border-top: 1px solid var(--line); margin: 30px 0;">

                <h4 style="font-size: 17px; font-weight: 800; margin-bottom: 12px;">Club Leadership & Governance</h4>
                <div style="display: flex; gap: 20px; align-items: center; background: var(--surface-alt); padding: 18px 24px; border-radius: var(--radius-sm);">
                    <div style="width: 50px; height: 50px; border-radius: 50%; background: var(--primary-light); color: var(--primary); display: grid; place-items: center; font-size: 22px; font-weight: 900;">
                        <?= strtoupper(substr($club['organizer_name'] ?? 'C', 0, 1)) ?>
                    </div>
                    <div>
                        <b style="font-size: 16px;"><?= e($club['organizer_name'] ?? 'Assigned Club Lead') ?></b>
                        <p style="font-size: 13px; color: var(--ink-muted);">Designated Club Head & Chapter Representative</p>
                    </div>
                </div>
            </div>
        </div>

        <!-- TAB 3: Photo Gallery -->
        <div id="tabGallery" class="tab-content">
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 24px;">
                <div>
                    <h3 style="font-size: 20px; font-weight: 800;">Club Activity Showcase</h3>
                    <p style="font-size: 13px; color: var(--ink-muted);">Visual highlights from workshops, practices, and festivals.</p>
                </div>
                <?php if ($isClubLead): ?>
                    <button type="button" class="btn btn-primary btn-sm" onclick="openModal('addPhotoModal')">+ Add Photo</button>
                <?php endif; ?>
            </div>

            <div style="display: grid; grid-template-columns: repeat(auto-fill, minmax(260px, 1fr)); gap: 20px;">
                <?php foreach ($photos as $ph): ?>
                    <div style="background: var(--surface); border: 1px solid var(--line); border-radius: var(--radius-md); overflow: hidden; box-shadow: var(--shadow-sm);">
                        <img src="uploads/<?= e($ph['image']) ?>" alt="<?= e($ph['caption']) ?>" style="width: 100%; height: 180px; object-fit: cover; display: block;">
                        <?php if (!empty($ph['caption'])): ?>
                            <div style="padding: 12px 16px; font-size: 13px; color: var(--ink); border-top: 1px solid var(--line);">
                                <?= e($ph['caption']) ?>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>

                <?php if (!$photos): ?>
                    <div style="grid-column: 1 / -1; text-align: center; padding: 60px 20px; background: var(--surface); border: 1px dashed var(--line); border-radius: var(--radius-md); color: var(--ink-muted);">
                        <span style="font-size: 36px; display: block; margin-bottom: 8px;">📷</span>
                        <p>No photos uploaded yet for this club showcase.</p>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- TAB 4: Past Event Archive -->
        <div id="tabPast" class="tab-content">
            <div class="events-grid">
                <?php foreach ($pastEvents as $pe): ?>
                    <article class="event-card" style="opacity: 0.9;">
                        <div class="event-card-media" style="filter: grayscale(40%);">
                            <div class="event-date-badge">
                                <span class="day"><?= date('d', strtotime($pe['date'])) ?></span>
                                <span class="month"><?= date('M', strtotime($pe['date'])) ?></span>
                            </div>
                            <div class="event-card-badges">
                                <span class="category-tag">COMPLETED</span>
                                <span class="price-tag"><?= $pe['attendee_count'] ?> Attended</span>
                            </div>
                        </div>

                        <div class="event-card-body">
                            <h3 class="event-title"><?= e($pe['title']) ?></h3>
                            <p class="event-desc"><?= e($pe['description']) ?></p>
                            <div class="event-meta-info">
                                <div class="meta-item"><span>📍</span> <span><?= e($pe['venue']) ?></span></div>
                                <div class="meta-item"><span>📅</span> <span>Held on <?= format_date($pe['date']) ?></span></div>
                            </div>
                        </div>
                    </article>
                <?php endforeach; ?>

                <?php if (!$pastEvents): ?>
                    <div style="grid-column: 1 / -1; text-align: center; padding: 50px 20px; background: var(--surface); border: 1px dashed var(--line); border-radius: var(--radius-md); color: var(--ink-muted);">
                        <p>No past events recorded in the archive yet.</p>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- TAB 5: Contact & Inquiries -->
        <div id="tabContact" class="tab-content">
            <div class="form-card" style="margin: 0 auto;">
                <h3 style="font-size: 20px; font-weight: 800; margin-bottom: 6px;">Ask <?= e($club['name']) ?></h3>
                <p style="font-size: 13px; color: var(--ink-muted); margin-bottom: 20px;">
                    Have questions about club membership, recruitment dates, or upcoming activities? Message the club head directly.
                </p>

                <?php if ($current_user): ?>
                    <form action="club.php?id=<?= $club['id'] ?>" method="POST">
                        <input type="hidden" name="club_action" value="message_club">

                        <div class="form-group">
                            <label>Subject / Topic *</label>
                            <input type="text" name="subject" class="form-control" placeholder="e.g. How can I join as a volunteer?" required>
                        </div>

                        <div class="form-group">
                            <label>Your Message *</label>
                            <textarea name="message" class="form-control" placeholder="Write your inquiry here..." required></textarea>
                        </div>

                        <button type="submit" class="btn btn-primary full-width">
                            Send Inquiry to Club Head &rarr;
                        </button>
                    </form>
                <?php else: ?>
                    <div style="text-align: center; padding: 20px;">
                        <p style="margin-bottom: 12px; color: var(--ink-muted);">Please sign in to send a direct message to this club.</p>
                        <button type="button" onclick="openModal('authModal')" class="btn btn-primary">Sign in to Message</button>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- Modal: Add Photo to Club Showcase -->
<?php if ($isClubLead): ?>
    <div id="addPhotoModal" class="modal-overlay">
        <div class="modal-container">
            <div class="modal-header">
                <h3>Add Photo to Club Gallery</h3>
                <button type="button" class="modal-close-btn" onclick="closeModal('addPhotoModal')">&times;</button>
            </div>
            <div class="modal-body">
                <form action="club.php?id=<?= $club['id'] ?>" method="POST" enctype="multipart/form-data">
                    <input type="hidden" name="club_action" value="add_photo">

                    <div class="form-group">
                        <label>Select Image File (JPG, PNG, WEBP) *</label>
                        <input type="file" name="club_photo" accept="image/*" class="form-control" required>
                    </div>

                    <div class="form-group">
                        <label>Photo Caption (Optional)</label>
                        <input type="text" name="caption" class="form-control" placeholder="e.g. Annual Hackathon Opening Ceremony">
                    </div>

                    <button type="submit" class="btn btn-primary full-width">Upload & Add to Gallery</button>
                </form>
            </div>
        </div>
    </div>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
