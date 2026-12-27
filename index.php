<?php
/**
 * LocalEvent Portal - Discovery & Landing Page
 */

require_once __DIR__ . '/includes/header.php';

// If logged in as Organizer or Admin, direct them immediately to their dedicated Dashboard
if (has_role(['organizer', 'admin'])) {
    redirect('dashboard.php');
}

// Fetch real-time platform stats
$totalEvents = (int)$db->query("SELECT COUNT(*) FROM events WHERE status = 'approved'")->fetchColumn();
$totalClubs = (int)$db->query("SELECT COUNT(*) FROM clubs WHERE status = 'approved'")->fetchColumn();
$totalUsers = (int)$db->query("SELECT COUNT(*) FROM users WHERE COALESCE(approval_status, 'approved') = 'approved'")->fetchColumn();
$totalBookings = (int)$db->query("SELECT COUNT(*) FROM registrations WHERE (status IS NULL OR status != 'cancelled')")->fetchColumn();
$feedbackStats = $db->query("SELECT COUNT(*) AS cnt, AVG(rating) AS avg_rating FROM feedback")->fetch();
$totalReviews = (int)($feedbackStats['cnt'] ?? 0);
$overallRating = $totalReviews > 0 ? round((float)$feedbackStats['avg_rating'], 1) : 4.9;

// Fetch all approved events (upcoming & filterable)
$eventsStmt = $db->query("
    SELECT 
        e.*, 
        c.name AS club_name, 
        c.category AS club_category,
        (SELECT COUNT(*) FROM registrations r WHERE r.event_id = e.id AND (r.status IS NULL OR r.status != 'cancelled')) AS attendee_count,
        (SELECT AVG(rating) FROM feedback f WHERE f.event_id = e.id) AS avg_rating
    FROM events e
    JOIN clubs c ON c.id = e.club_id
    WHERE e.status = 'approved'
    ORDER BY e.date ASC, e.time ASC
");
$events = $eventsStmt->fetchAll();

// Top 3 Trending Events (most registrations & highest rated)
$trendingStmt = $db->query("
    SELECT 
        e.*, 
        c.name AS club_name, 
        c.category AS club_category,
        (SELECT COUNT(*) FROM registrations r WHERE r.event_id = e.id AND (r.status IS NULL OR r.status != 'cancelled')) AS attendee_count,
        (SELECT AVG(rating) FROM feedback f WHERE f.event_id = e.id) AS avg_rating
    FROM events e
    JOIN clubs c ON c.id = e.club_id
    WHERE e.status = 'approved'
    ORDER BY attendee_count DESC, COALESCE(avg_rating, 0) DESC, e.date DESC
    LIMIT 3
");
$trendingEvents = $trendingStmt->fetchAll();

// Recent live activity feed from registrations & newly approved events
$recentActivity = [];
try {
    $regActivity = $db->query("
        SELECT 'registration' AS act_type, u.name AS actor_name, e.title AS event_title, e.id AS event_id, c.name AS club_name, r.created_at AS act_time
        FROM registrations r
        JOIN users u ON u.id = r.user_id
        JOIN events e ON e.id = r.event_id
        JOIN clubs c ON c.id = e.club_id
        WHERE (r.status IS NULL OR r.status != 'cancelled')
        ORDER BY r.created_at DESC
        LIMIT 4
    ")->fetchAll();
    $evActivity = $db->query("
        SELECT 'event' AS act_type, c.name AS actor_name, e.title AS event_title, e.id AS event_id, c.category AS club_name, e.created_at AS act_time
        FROM events e
        JOIN clubs c ON c.id = e.club_id
        WHERE e.status = 'approved'
        ORDER BY e.created_at DESC
        LIMIT 3
    ")->fetchAll();
    $recentActivity = array_merge($regActivity, $evActivity);
    usort($recentActivity, function ($a, $b) {
        return strcmp((string)($b['act_time'] ?? ''), (string)($a['act_time'] ?? ''));
    });
    $recentActivity = array_slice($recentActivity, 0, 5);
} catch (Exception $e) {}

// Fetch all approved clubs with follower counts & active event counts
$clubsStmt = $db->query("
    SELECT 
        c.*, 
        (SELECT COUNT(*) FROM events e WHERE e.club_id = c.id AND e.status = 'approved') AS active_events_count,
        (SELECT COUNT(*) FROM club_followers cf WHERE cf.club_id = c.id) AS follower_count
    FROM clubs c
    WHERE c.status = 'approved'
    ORDER BY c.name ASC
");
$clubs = $clubsStmt->fetchAll();

$categories = array_unique(array_filter(array_column($clubs, 'category')));
?>

<!-- ========================================================= -->
<!-- 1. PREMIUM SAAS HERO SECTION -->
<!-- ========================================================= -->
<section class="hero" id="top">
    <div class="hero-inner">
        <div class="hero-copy-col">
            <div class="hero-badge-pill">
                <span class="pulse-dot"></span>
                <span>Campus Event &amp; Club Discovery Platform</span>
            </div>
            <h1>
                Discover, Connect &amp; <br>
                <span class="highlight">Experience Campus Life.</span>
            </h1>
            <p class="lead">
                Your unified hub for student hackathons, sports tournaments, cultural festivals, and verified campus chapters — featuring instant QR passes, live Razorpay checkout, and seamless gate check-ins.
            </p>

            <div class="hero-cta-group">
                <a href="#events" class="btn btn-primary btn-lg">Explore Upcoming Events &rarr;</a>
                <a href="#clubs" class="btn btn-secondary btn-lg">Explore Clubs</a>
                <?php if (!$current_user): ?>
                    <button type="button" onclick="openModal('authModal'); switchAuthTab('registerTab')" class="btn btn-outline btn-lg">Join with College ID</button>
                <?php endif; ?>
            </div>

            <?php if ($categories): ?>
                <div class="hero-quick-chips" aria-label="Quick category shortcuts">
                    <?php foreach ($categories as $hCat): ?>
                        <button type="button" class="hero-quick-chip" data-jump-category="<?= e($hCat) ?>">
                            <?= get_category_icon($hCat) ?> <?= e($hCat) ?>
                        </button>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <div class="hero-trust-strip">
                <span>✓ College ID Verified Students</span>
                <span>✓ Instant QR Ticket Passes</span>
                <span>★ <?= $overallRating ?>/5 Campus Rating</span>
            </div>
        </div>

        <div class="hero-visual-col">
            <div class="hero-visual-card">
                <img src="assets/images/campus-hero.jpg" alt="University campus tech and cultural festival stage" class="hero-showcase-img" loading="eager">
                <div class="hero-visual-overlay"></div>

                <div class="hero-floating-chip chip-top-left">
                    <span class="chip-icon">⚡</span>
                    <div>
                        <b><?= $totalEvents ?> Live Events</b>
                        <small>Verified by Campus Admin</small>
                    </div>
                </div>

                <div class="hero-floating-chip chip-bottom-right">
                    <span class="chip-icon">🎟️</span>
                    <div>
                        <b>Instant QR Entry</b>
                        <small><?= $totalBookings ?> passes issued</small>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>

<!-- ========================================================= -->
<!-- 2. REDESIGNED LIVE ACTIVITY HUB & REAL-TIME FEED -->
<!-- ========================================================= -->
<section id="activity-hub" class="section activity-hub-section">
    <div class="activity-hub-grid">
        <div class="activity-metrics-panel">
            <div class="eyebrow">Real-Time Campus Pulse</div>
            <h2>Live Activity Hub</h2>
            <p class="hub-subtitle">Real-time participation metrics synced directly with our campus database.</p>

            <div class="hero-stats-grid">
                <div class="hero-stat-item">
                    <span class="stat-emoji">🗓️</span>
                    <b><?= $totalEvents ?></b>
                    <span>Live Campus Events</span>
                </div>
                <div class="hero-stat-item">
                    <span class="stat-emoji">🏛️</span>
                    <b><?= $totalClubs ?></b>
                    <span>Verified Student Clubs</span>
                </div>
                <div class="hero-stat-item">
                    <span class="stat-emoji">🎟️</span>
                    <b><?= $totalBookings ?></b>
                    <span>QR Tickets Issued</span>
                </div>
                <div class="hero-stat-item">
                    <span class="stat-emoji">👥</span>
                    <b><?= $totalUsers ?></b>
                    <span>Verified Members</span>
                </div>
            </div>
        </div>

        <div class="activity-feed-panel">
            <div class="feed-panel-header">
                <div style="display: flex; align-items: center; gap: 10px;">
                    <span class="live-indicator-badge"><span class="pulse-dot"></span> LIVE FEED</span>
                    <h3 style="font-size: 16px; font-weight: 800; margin: 0;">Recent Campus Activity</h3>
                </div>
                <a href="#events" style="font-size: 12px; font-weight: 700; color: var(--primary);">Explore All &rarr;</a>
            </div>

            <div class="activity-feed-list">
                <?php foreach ($recentActivity as $act): ?>
                    <?php
                    $isReg = ($act['act_type'] === 'registration');
                    $firstName = explode(' ', trim((string)$act['actor_name']))[0] ?: 'Student';
                    ?>
                    <a href="event.php?id=<?= (int)$act['event_id'] ?>" class="activity-feed-item">
                        <span class="feed-icon <?= $isReg ? 'feed-reg' : 'feed-event' ?>"><?= $isReg ? '🎟️' : '✨' ?></span>
                        <div class="feed-text">
                            <?php if ($isReg): ?>
                                <b><?= e($firstName) ?></b> reserved a pass for <b><?= e($act['event_title']) ?></b>
                            <?php else: ?>
                                <b><?= e($act['actor_name']) ?></b> published <b><?= e($act['event_title']) ?></b>
                            <?php endif; ?>
                            <small><?= e($act['club_name']) ?></small>
                        </div>
                        <span class="feed-time"><?= e(time_ago_label($act['act_time'] ?? '')) ?></span>
                    </a>
                <?php endforeach; ?>

                <?php if (!$recentActivity): ?>
                    <div style="text-align: center; padding: 30px 12px; color: var(--ink-muted); font-size: 13px;">
                        Live campus registrations and newly published events will appear here automatically.
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</section>

<!-- ========================================================= -->
<!-- 3. TRENDING EVENTS SECTION -->
<!-- ========================================================= -->
<?php if ($trendingEvents): ?>
<section id="trending" class="section">
    <div class="section-header">
        <div>
            <p class="eyebrow">Most Popular Right Now</p>
            <h2>Trending Campus Events</h2>
            <p>High-demand sessions, competitions, and workshops students are booking fastest.</p>
        </div>
        <a href="#events" class="btn btn-outline btn-sm">Browse All Events &rarr;</a>
    </div>

    <div class="events-grid trending-grid">
        <?php foreach ($trendingEvents as $idx => $tev): ?>
            <?php render_event_card($tev, $current_user, ['filterable' => false, 'trending_badge' => '🔥 #' . ($idx + 1) . ' Trending']); ?>
        <?php endforeach; ?>
    </div>
</section>
<?php endif; ?>

<!-- ========================================================= -->
<!-- 4. UPCOMING EVENTS SECTION WITH LIVE FILTERS & SKELETON -->
<!-- ========================================================= -->
<section id="events" class="section">
    <div class="section-header">
        <div>
            <p class="eyebrow">Explore Calendar</p>
            <h2>Upcoming &amp; Featured Events</h2>
            <p>Filter by domain, search venues or clubs, and lock in your instant QR pass.</p>
        </div>
    </div>

    <div class="filter-bar">
        <div class="search-input-wrapper">
            <span class="search-icon">🔍</span>
            <input type="text" id="eventSearchInput" placeholder="Search events by title, keyword, venue, or club name..." aria-label="Search events">
        </div>

        <div class="filter-row">
            <div class="filter-pills">
                <button type="button" class="filter-pill active" data-category="all">All Domains</button>
                <?php foreach ($categories as $cat): ?>
                    <button type="button" class="filter-pill" data-category="<?= e($cat) ?>"><?= get_category_icon($cat) ?> <?= e($cat) ?></button>
                <?php endforeach; ?>
            </div>

            <div class="price-filter" style="display: flex; gap: 10px; flex-wrap: wrap;">
                <select id="timeFilterSelect" aria-label="Filter by date">
                    <option value="all">All Dates</option>
                    <option value="upcoming">Upcoming Only</option>
                    <option value="past">Past Events</option>
                </select>
                <select id="priceFilterSelect" aria-label="Filter by fee">
                    <option value="all">All Fees (Free &amp; Paid)</option>
                    <option value="free">Free Events Only</option>
                    <option value="paid">Paid Events Only</option>
                </select>
                <select id="sortFilterSelect" aria-label="Sort events">
                    <option value="date_asc">Sort: Soonest</option>
                    <option value="popular">Sort: Most Popular</option>
                    <option value="fee_asc">Sort: Fee Low to High</option>
                </select>
            </div>
        </div>
        <div style="font-size: 12px; color: var(--ink-muted); font-weight: 600;" id="eventsCountLabel">
            Showing <?= count($events) ?> event(s)
        </div>
    </div>

    <!-- Subtle Skeleton Transition Placeholder -->
    <div id="eventsSkeletonLoader" class="skeleton-grid" aria-hidden="true" style="display: none;">
        <div class="skeleton-card"><div class="skeleton-media shimmer"></div><div class="skeleton-body"><div class="skeleton-line short shimmer"></div><div class="skeleton-line shimmer"></div><div class="skeleton-line med shimmer"></div></div></div>
        <div class="skeleton-card"><div class="skeleton-media shimmer"></div><div class="skeleton-body"><div class="skeleton-line short shimmer"></div><div class="skeleton-line shimmer"></div><div class="skeleton-line med shimmer"></div></div></div>
        <div class="skeleton-card"><div class="skeleton-media shimmer"></div><div class="skeleton-body"><div class="skeleton-line short shimmer"></div><div class="skeleton-line shimmer"></div><div class="skeleton-line med shimmer"></div></div></div>
    </div>

    <!-- Dynamic Database-Driven Events Grid -->
    <div class="events-grid" id="eventsGridContainer">
        <?php foreach ($events as $ev): ?>
            <?php render_event_card($ev, $current_user, ['filterable' => true]); ?>
        <?php endforeach; ?>
    </div>

    <div id="noEventsNotice" style="display: none; text-align: center; padding: 60px 20px; background: var(--surface); border: 1px dashed var(--line); border-radius: var(--radius-md); margin-top: 20px;">
        <h3>No matching events found</h3>
        <p style="color: var(--ink-muted); margin-top: 6px;">Try clearing your search terms or selecting "All Domains".</p>
    </div>
</section>

<!-- ========================================================= -->
<!-- 5. EXPLORE CLUBS SECTION -->
<!-- ========================================================= -->
<section id="clubs" class="section clubs-band">
    <div class="section-inner">
        <div class="section-header">
            <div>
                <p class="eyebrow">Student Communities</p>
                <h2>Explore Campus Clubs</h2>
                <p>Follow verified student societies, connect with club heads, and never miss flagship sessions.</p>
            </div>
            <div style="display: flex; gap: 10px; align-items: center; flex-wrap: wrap;">
                <input type="text" id="clubSearchInput" class="form-control dash-live-search" placeholder="🔍 Search clubs or domains..." aria-label="Search clubs">
                <?php if (has_role(['organizer', 'admin'])): ?>
                    <a href="dashboard.php#create-club" class="btn btn-secondary btn-sm">+ Register New Club</a>
                <?php endif; ?>
            </div>
        </div>

        <div class="clubs-grid" id="clubsGridContainer">
            <?php foreach ($clubs as $club): ?>
                <?php
                $catColor = get_category_color($club['category']);
                $catIcon = get_category_icon($club['category']);
                $clubLogoUrl = get_uploaded_media_url($club['image'] ?? '');
                ?>
                <a href="club.php?id=<?= (int)$club['id'] ?>" class="club-card club-card-item" data-name="<?= e($club['name']) ?>" data-category="<?= e($club['category']) ?>">
                    <div class="club-icon" style="color: <?= $catColor ?>; background: <?= $catColor ?>18; border: 1px solid <?= $catColor ?>30;">
                        <?php if ($clubLogoUrl): ?>
                            <img src="<?= e($clubLogoUrl) ?>" alt="<?= e($club['name']) ?> Logo" loading="lazy">
                        <?php else: ?>
                            <span><?= $catIcon ?></span>
                        <?php endif; ?>
                    </div>
                    <div class="club-info">
                        <span class="club-cat-badge" style="color: <?= $catColor ?>; background: <?= $catColor ?>14;">
                            <?= e($club['category']) ?>
                        </span>
                        <h3><?= e($club['name']) ?></h3>
                        <p><?= e($club['description']) ?></p>
                        <div class="club-card-footer">
                            <span>🔥 <?= (int)$club['active_events_count'] ?> Events</span>
                            <span>👥 <?= (int)$club['follower_count'] ?> Followers</span>
                        </div>
                    </div>
                </a>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<!-- ========================================================= -->
<!-- 6. HOW IT WORKS SECTION (DISCOVER, REGISTER, EXPERIENCE) -->
<!-- ========================================================= -->
<section id="how-it-works" class="section">
    <div class="section-header" style="justify-content: center; text-align: center;">
        <div>
            <p class="eyebrow">Seamless Campus Workflow</p>
            <h2>How LocalEvent Works</h2>
            <p style="max-width: 620px; margin: 8px auto 0;">Three streamlined steps from finding your next campus passion to walking straight through the venue gate.</p>
        </div>
    </div>

    <div class="how-grid">
        <div class="how-card">
            <div class="how-step-num">01</div>
            <div class="how-icon">🧭</div>
            <h3>Discover</h3>
            <p>Browse Trending and Upcoming events across Technology, Sports, Cultural, Arts, and Academic clubs—or ask our built-in Campus AI assistant for tailored picks.</p>
        </div>

        <div class="how-card">
            <div class="how-step-num">02</div>
            <div class="how-icon">⚡</div>
            <h3>Register</h3>
            <p>Verify once with your College ID card and institutional email, then reserve free seats in one click or pay securely via Razorpay UPI, cards, and netbanking.</p>
        </div>

        <div class="how-card">
            <div class="how-step-num">03</div>
            <div class="how-icon">🎟️</div>
            <h3>Experience</h3>
            <p>Unlock your instant QR ticket pass immediately, breeze through organizer gate check-ins, receive event reminders, and rate sessions after attending.</p>
        </div>
    </div>
</section>

<!-- ========================================================= -->
<!-- 7. STUDENT TESTIMONIALS SECTION -->
<!-- ========================================================= -->
<section id="testimonials" class="section testimonials-band">
    <div class="section-inner">
        <div class="section-header" style="justify-content: center; text-align: center;">
            <div>
                <p class="eyebrow">Trusted Across Campus</p>
                <h2>Loved by Students &amp; Club Heads</h2>
                <p>Rated <b><?= $overallRating ?>/5.0 ★</b> across verified campus events and chapter activities.</p>
            </div>
        </div>

        <div class="testimonials-grid">
            <article class="testimonial-card">
                <div class="testimonial-stars">★★★★★</div>
                <p class="testimonial-quote">"Finding hackathons and workshops used to mean digging through dozens of WhatsApp forwards. Now I filter by domain, pay in 10 seconds with Razorpay, and my QR pass is ready immediately."</p>
                <div class="testimonial-author">
                    <div class="author-avatar">AR</div>
                    <div>
                        <b>Aarav Reddy</b>
                        <small>B.Tech CSE • Student Attendee</small>
                    </div>
                </div>
            </article>

            <article class="testimonial-card">
                <div class="testimonial-stars">★★★★★</div>
                <p class="testimonial-quote">"Having a dedicated dashboard for our Cultural chapter with our own banner, live student roster, and instant QR check-in scanner cut gate queue times down to zero during our fest."</p>
                <div class="testimonial-author">
                    <div class="author-avatar">AR</div>
                    <div>
                        <b>Ananya Rao</b>
                        <small>Cultural &amp; Performing Arts • Club Head</small>
                    </div>
                </div>
            </article>

            <article class="testimonial-card">
                <div class="testimonial-stars">★★★★★</div>
                <p class="testimonial-quote">"College ID verification keeps every event authentic to our campus, and the automated reminder notifications + Campus AI helper answer student questions before I even check my inbox."</p>
                <div class="testimonial-author">
                    <div class="author-avatar">VK</div>
                    <div>
                        <b>Coach Vikram</b>
                        <small>Apex Sports &amp; Fitness • Club Head</small>
                    </div>
                </div>
            </article>
        </div>
    </div>
</section>

<!-- ========================================================= -->
<!-- 8. FAQ SECTION -->
<!-- ========================================================= -->
<section id="faq" class="section" style="max-width: 920px;">
    <div class="section-header" style="justify-content: center; text-align: center;">
        <div>
            <p class="eyebrow">Quick Answers</p>
            <h2>Frequently Asked Questions</h2>
            <p>Everything you need to know about registration, verification, payments, and passes.</p>
        </div>
    </div>

    <div class="faq-list">
        <div class="faq-item">
            <button type="button" class="faq-question" aria-expanded="false">
                <span>How does College Identity Card verification work during registration?</span>
                <span class="faq-chevron">+</span>
            </button>
            <div class="faq-answer">
                When registering as a student, you enter your details, verify your email via a 6-digit OTP code, and upload a photo of your College ID card. The Campus Admin verifies your ID card and sends you a welcome confirmation email so you can sign in immediately.
            </div>
        </div>

        <div class="faq-item">
            <button type="button" class="faq-question" aria-expanded="false">
                <span>How do I receive my QR Ticket Pass for free or paid events?</span>
                <span class="faq-chevron">+</span>
            </button>
            <div class="faq-answer">
                For free events, clicking "Join Free" issues your QR pass instantaneously. For paid events, completing Razorpay checkout automatically verifies your payment signature and generates your downloadable QR Ticket Pass under My Tickets.
            </div>
        </div>

        <div class="faq-item">
            <button type="button" class="faq-question" aria-expanded="false">
                <span>How do Club Heads manage their own club events and check-ins?</span>
                <span class="faq-chevron">+</span>
            </button>
            <div class="faq-answer">
                Each designated Club Head gets an isolated Organizer Dashboard where they can customize their club logo and dashboard banner, submit new events, broadcast announcements, export attendee CSVs, and verify QR tickets at the venue Check-in Desk.
            </div>
        </div>

        <div class="faq-item">
            <button type="button" class="faq-question" aria-expanded="false">
                <span>What if I forget my account password?</span>
                <span class="faq-chevron">+</span>
            </button>
            <div class="faq-answer">
                Click "Sign In" and choose "Forgot Password?". Enter your registered email address to receive a secure single-use verification link that lets you set a new password in seconds.
            </div>
        </div>
    </div>
</section>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
