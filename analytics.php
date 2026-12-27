<?php
/**
 * LocalEvent Portal - Data Analytics & Event Performance Reports
 */

require_once __DIR__ . '/includes/header.php';
require_role(['organizer', 'admin']);

$isAdmin = has_role('admin');
$myClub = $isAdmin ? null : get_user_assigned_club($db, $current_user['id']);
$filterClubId = $isAdmin ? (int)($_GET['club_id'] ?? 0) : (int)($myClub['id'] ?? -1);

$clubsList = $isAdmin ? $db->query("SELECT id, name FROM clubs ORDER BY name ASC")->fetchAll() : [];

// Build event performance query
$whereClause = '';
$params = [];
if ($filterClubId > 0) {
    $whereClause = 'WHERE e.club_id = ?';
    $params[] = $filterClubId;
} elseif (!$isAdmin) {
    $whereClause = 'WHERE 1 = 0';
}

$evStmt = $db->prepare("
    SELECT 
        e.id, e.title, e.date, e.time, e.venue, e.fee, e.capacity, e.status,
        c.name AS club_name, c.category AS club_category,
        (SELECT COUNT(*) FROM registrations r WHERE r.event_id = e.id AND (r.status IS NULL OR r.status != 'cancelled')) AS reg_count,
        (SELECT COUNT(*) FROM registrations r WHERE r.event_id = e.id AND (r.status IS NULL OR r.status != 'cancelled') AND r.attendance = 1) AS checkin_count,
        (SELECT COALESCE(SUM(r.amount), 0) FROM registrations r WHERE r.event_id = e.id AND (r.status IS NULL OR r.status != 'cancelled')) AS participation_fees,
        (SELECT AVG(f.rating) FROM feedback f WHERE f.event_id = e.id) AS avg_rating,
        (SELECT COUNT(*) FROM feedback f WHERE f.event_id = e.id) AS review_count
    FROM events e
    JOIN clubs c ON c.id = e.club_id
    $whereClause
    ORDER BY e.date DESC
");
$evStmt->execute($params);
$eventRows = $evStmt->fetchAll();

// Compute aggregate KPIs
$totals = [
    'events' => count($eventRows),
    'approved' => 0,
    'pending' => 0,
    'registrations' => 0,
    'capacity' => 0,
    'checkins' => 0,
    'participation_fees' => 0.0,
    'rating_sum' => 0.0,
    'review_count' => 0
];

$categoryStats = [];

foreach ($eventRows as $row) {
    if ($row['status'] === 'approved') $totals['approved']++;
    if ($row['status'] === 'pending') $totals['pending']++;

    $reg = (int)$row['reg_count'];
    $chk = (int)$row['checkin_count'];
    $cap = (int)$row['capacity'];
    $fees = (float)$row['participation_fees'];
    $rc = (int)$row['review_count'];

    $totals['registrations'] += $reg;
    $totals['capacity'] += $cap;
    $totals['checkins'] += $chk;
    $totals['participation_fees'] += $fees;
    if ($rc > 0 && $row['avg_rating']) {
        $totals['rating_sum'] += ((float)$row['avg_rating']) * $rc;
        $totals['review_count'] += $rc;
    }

    $cat = $row['club_category'] ?: 'General';
    if (!isset($categoryStats[$cat])) {
        $categoryStats[$cat] = ['events' => 0, 'registrations' => 0, 'checkins' => 0, 'participation_fees' => 0.0];
    }
    $categoryStats[$cat]['events']++;
    $categoryStats[$cat]['registrations'] += $reg;
    $categoryStats[$cat]['checkins'] += $chk;
    $categoryStats[$cat]['participation_fees'] += $fees;
}

$turnoutPct = $totals['registrations'] > 0 ? round(($totals['checkins'] / $totals['registrations']) * 100, 1) : 0;
$utilizationPct = $totals['capacity'] > 0 ? round(($totals['registrations'] / $totals['capacity']) * 100, 1) : 0;
$avgRatingOverall = $totals['review_count'] > 0 ? round($totals['rating_sum'] / $totals['review_count'], 2) : 0;

// Feedback distribution (1 to 5 stars)
$ratingDist = [5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0];
$distSql = "
    SELECT f.rating, COUNT(*) AS cnt
    FROM feedback f
    JOIN events e ON e.id = f.event_id
    $whereClause
    GROUP BY f.rating
";
$distStmt = $db->prepare($distSql);
$distStmt->execute($params);
foreach ($distStmt->fetchAll() as $d) {
    $r = (int)$d['rating'];
    if (isset($ratingDist[$r])) {
        $ratingDist[$r] = (int)$d['cnt'];
    }
}

// Recent feedback comments
$fbSql = "
    SELECT f.*, e.title AS event_title, u.name AS user_name
    FROM feedback f
    JOIN events e ON e.id = f.event_id
    JOIN users u ON u.id = f.user_id
    $whereClause
    ORDER BY f.created_at DESC
    LIMIT 6
";
$fbStmt = $db->prepare($fbSql);
$fbStmt->execute($params);
$recentFeedback = $fbStmt->fetchAll();

$page_title = 'Analytics & Performance Reports — LocalEvent';
?>

<div class="section" style="max-width: 1200px;">
    <div class="section-header">
        <div>
            <p class="eyebrow">Data Analytics &amp; Reporting</p>
            <h2>Event Performance &amp; Resource Utilization</h2>
            <p>
                <?= $isAdmin ? 'Campus-wide participation, attendance turnout, participation fees, and feedback insights.' : ('Analytics report for ' . e($myClub['name'] ?? 'your club') . '.') ?>
            </p>
        </div>

        <div class="no-print" style="display: flex; gap: 10px; flex-wrap: wrap;">
            <a href="export_report.php<?= $filterClubId > 0 ? '?club_id=' . $filterClubId : '' ?>" class="btn btn-secondary btn-sm">📥 Export Report (CSV)</a>
            <button type="button" onclick="window.print()" class="btn btn-primary btn-sm">🖨️ Print Report</button>
            <a href="dashboard.php" class="btn btn-outline btn-sm">&larr; Dashboard</a>
        </div>
    </div>

    <?php if ($isAdmin && $clubsList): ?>
        <div class="filter-bar no-print" style="margin-bottom: 24px;">
            <form method="GET" action="analytics.php" style="display: flex; gap: 12px; align-items: center; flex-wrap: wrap;">
                <label style="font-weight: 700; font-size: 14px;">Scope by Club:</label>
                <select name="club_id" class="form-control" style="max-width: 320px;" onchange="this.form.submit()">
                    <option value="0">All Campus Clubs</option>
                    <?php foreach ($clubsList as $cl): ?>
                        <option value="<?= $cl['id'] ?>" <?= $filterClubId === (int)$cl['id'] ? 'selected' : '' ?>><?= e($cl['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </form>
        </div>
    <?php endif; ?>

    <!-- KPI Cards -->
    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(185px, 1fr)); gap: 16px; margin-bottom: 32px;">
        <div class="stat-box">
            <b><?= $totals['events'] ?></b>
            <span>Total Events (<?= $totals['approved'] ?> Live)</span>
        </div>
        <div class="stat-box">
            <b style="color: var(--primary);"><?= $totals['registrations'] ?></b>
            <span>Confirmed Registrations</span>
        </div>
        <div class="stat-box">
            <b style="color: var(--success);"><?= $turnoutPct ?>%</b>
            <span>Attendance Turnout (<?= $totals['checkins'] ?>)</span>
        </div>
        <div class="stat-box">
            <b><?= $utilizationPct ?>%</b>
            <span>Capacity Utilization</span>
        </div>
        <div class="stat-box">
            <b style="color: var(--primary);">₹<?= number_format($totals['participation_fees'], 0) ?></b>
            <span>Total Participation Fees</span>
        </div>
        <div class="stat-box">
            <b style="color: var(--warning);"><?= $avgRatingOverall > 0 ? $avgRatingOverall . ' ★' : 'N/A' ?></b>
            <span>Avg Rating (<?= $totals['review_count'] ?> reviews)</span>
        </div>
    </div>

    <!-- Interactive Visual Charts (Chart.js) -->
    <?php if ($categoryStats): ?>
    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); gap: 24px; margin-bottom: 32px;">
        <div style="background: var(--surface); border: 1px solid var(--line); border-radius: var(--radius-md); padding: 24px; box-shadow: var(--shadow-sm);">
            <h3 style="font-size: 17px; font-weight: 800; margin-bottom: 14px;">📊 Registrations &amp; Check-ins by Category</h3>
            <div style="position: relative; height: 240px;">
                <canvas id="analyticsCategoryChart"></canvas>
            </div>
        </div>
        <div style="background: var(--surface); border: 1px solid var(--line); border-radius: var(--radius-md); padding: 24px; box-shadow: var(--shadow-sm);">
            <h3 style="font-size: 17px; font-weight: 800; margin-bottom: 14px;">💰 Participation Fees Share by Category</h3>
            <div style="position: relative; height: 240px;">
                <canvas id="analyticsFeesChart"></canvas>
            </div>
        </div>
    </div>
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>
    <script>
    document.addEventListener('DOMContentLoaded', function () {
        if (typeof window.Chart === 'undefined') return;
        const labels = <?= json_encode(array_keys($categoryStats)) ?>;
        const regs = <?= json_encode(array_map(fn($c) => $c['registrations'], array_values($categoryStats))) ?>;
        const chks = <?= json_encode(array_map(fn($c) => $c['checkins'], array_values($categoryStats))) ?>;
        const fees = <?= json_encode(array_map(fn($c) => round($c['participation_fees'], 2), array_values($categoryStats))) ?>;

        const c1 = document.getElementById('analyticsCategoryChart');
        if (c1) {
            new Chart(c1, {
                type: 'bar',
                data: {
                    labels: labels,
                    datasets: [
                        { label: 'Confirmed Registrations', data: regs, backgroundColor: 'rgba(37, 99, 235, 0.85)', borderRadius: 6 },
                        { label: 'Checked-In Attendees', data: chks, backgroundColor: 'rgba(124, 58, 237, 0.82)', borderRadius: 6 }
                    ]
                },
                options: { responsive: true, maintainAspectRatio: false, scales: { y: { beginAtZero: true } } }
            });
        }

        const c2 = document.getElementById('analyticsFeesChart');
        if (c2) {
            new Chart(c2, {
                type: 'doughnut',
                data: {
                    labels: labels,
                    datasets: [{
                        data: fees.some(v => v > 0) ? fees : regs,
                        backgroundColor: ['#2563eb', '#7c3aed', '#10b981', '#f59e0b', '#ec4899', '#0ea5e9'],
                        borderWidth: 2,
                        borderColor: '#ffffff'
                    }]
                },
                options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { position: 'bottom' } } }
            });
        }
    });
    </script>
    <?php endif; ?>

    <!-- Category Breakdown & Rating Distribution -->
    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); gap: 24px; margin-bottom: 32px;">
        <!-- Category Utilization -->
        <div style="background: var(--surface); border: 1px solid var(--line); border-radius: var(--radius-md); padding: 24px; box-shadow: var(--shadow-sm);">
            <h3 style="font-size: 18px; font-weight: 800; margin-bottom: 16px;">Participation by Category</h3>
            <?php $maxCatReg = max(1, max(array_column($categoryStats, 'registrations') ?: [0])); ?>
            <?php foreach ($categoryStats as $catName => $cs): ?>
                <?php $barW = round(($cs['registrations'] / $maxCatReg) * 100); ?>
                <div style="margin-bottom: 14px;">
                    <div style="display: flex; justify-content: space-between; font-size: 13px; margin-bottom: 4px;">
                        <b><?= e($catName) ?> <small style="color: var(--ink-muted);">(<?= $cs['events'] ?> events)</small></b>
                        <span><b><?= $cs['registrations'] ?></b> reg • ₹<?= number_format($cs['participation_fees'], 0) ?></span>
                    </div>
                    <div class="capacity-bar" style="height: 10px;">
                        <div class="capacity-bar-fill" style="width: <?= $barW ?>%; background: <?= get_category_color($catName) ?>;"></div>
                    </div>
                </div>
            <?php endforeach; ?>
            <?php if (!$categoryStats): ?>
                <p style="font-size: 13px; color: var(--ink-muted);">No event category data available yet.</p>
            <?php endif; ?>
        </div>

        <!-- Feedback Rating Distribution -->
        <div style="background: var(--surface); border: 1px solid var(--line); border-radius: var(--radius-md); padding: 24px; box-shadow: var(--shadow-sm);">
            <h3 style="font-size: 18px; font-weight: 800; margin-bottom: 16px;">Feedback Rating Breakdown</h3>
            <?php $totalRevs = max(1, $totals['review_count']); ?>
            <?php foreach ($ratingDist as $stars => $cnt): ?>
                <?php $pct = $totals['review_count'] > 0 ? round(($cnt / $totalRevs) * 100) : 0; ?>
                <div style="display: grid; grid-template-columns: 56px 1fr 56px; gap: 10px; align-items: center; margin-bottom: 10px; font-size: 13px;">
                    <b><?= $stars ?> ★</b>
                    <div class="capacity-bar" style="height: 10px;">
                        <div class="capacity-bar-fill" style="width: <?= $pct ?>%; background: var(--warning);"></div>
                    </div>
                    <span style="text-align: right; color: var(--ink-muted);"><?= $cnt ?> (<?= $pct ?>%)</span>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- Per-Event Performance Table -->
    <div style="background: var(--surface); border: 1px solid var(--line); border-radius: var(--radius-md); padding: 24px; box-shadow: var(--shadow-sm); margin-bottom: 32px;">
        <h3 style="font-size: 18px; font-weight: 800; margin-bottom: 16px;">Event-by-Event Performance &amp; Resource Utilization</h3>
        <div class="table-responsive">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Event</th>
                        <th>Club</th>
                        <th>Date</th>
                        <th>Status</th>
                        <th>Capacity Fill</th>
                        <th>Attendance Turnout</th>
                        <th>Participation Fees</th>
                        <th>Feedback</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($eventRows as $er): ?>
                        <?php
                        $cap = max(1, (int)$er['capacity']);
                        $reg = (int)$er['reg_count'];
                        $chk = (int)$er['checkin_count'];
                        $fillPct = min(100, round(($reg / $cap) * 100));
                        $turnPct = $reg > 0 ? round(($chk / $reg) * 100) : 0;
                        ?>
                        <tr>
                            <td><b><a href="event.php?id=<?= $er['id'] ?>"><?= e($er['title']) ?></a></b></td>
                            <td><?= e($er['club_name']) ?></td>
                            <td><?= format_date($er['date']) ?></td>
                            <td><span class="role-pill <?= $er['status'] === 'approved' ? 'user' : ($er['status'] === 'pending' ? 'organizer' : 'admin') ?>"><?= strtoupper(e($er['status'])) ?></span></td>
                            <td>
                                <b><?= $reg ?> / <?= $cap ?></b> (<?= $fillPct ?>%)
                                <div class="capacity-bar" style="height: 6px; margin-top: 4px;">
                                    <div class="capacity-bar-fill" style="width: <?= $fillPct ?>%;"></div>
                                </div>
                            </td>
                            <td>
                                <b><?= $chk ?></b> (<?= $turnPct ?>%)
                            </td>
                            <td><b>₹<?= number_format((float)$er['participation_fees'], 0) ?></b></td>
                            <td>
                                <?= $er['review_count'] > 0 ? (round((float)$er['avg_rating'], 1) . ' ★ (' . $er['review_count'] . ')') : '—' ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$eventRows): ?>
                        <tr>
                            <td colspan="8" style="text-align: center; padding: 30px; color: var(--ink-muted);">No events found for the selected scope.</td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Recent Participant Feedback -->
    <div style="background: var(--surface); border: 1px solid var(--line); border-radius: var(--radius-md); padding: 24px; box-shadow: var(--shadow-sm);">
        <h3 style="font-size: 18px; font-weight: 800; margin-bottom: 16px;">Recent Participant Feedback</h3>
        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 16px;">
            <?php foreach ($recentFeedback as $fb): ?>
                <div style="border: 1px solid var(--line); border-radius: var(--radius-sm); padding: 16px;">
                    <div style="display: flex; justify-content: space-between; margin-bottom: 6px;">
                        <b style="font-size: 14px;"><?= e($fb['user_name']) ?></b>
                        <span class="star-rating-display"><?= str_repeat('★', (int)$fb['rating']) ?></span>
                    </div>
                    <p style="font-size: 12px; color: var(--primary); font-weight: 700; margin-bottom: 6px;"><?= e($fb['event_title']) ?></p>
                    <p style="font-size: 13px; color: var(--ink-muted);"><?= e($fb['comment']) ?></p>
                </div>
            <?php endforeach; ?>
            <?php if (!$recentFeedback): ?>
                <p style="color: var(--ink-muted); font-size: 13px;">No participant reviews recorded yet.</p>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
