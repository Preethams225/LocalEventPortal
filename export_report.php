<?php
/**
 * LocalEvent Portal - Export Event Analytics & Performance Report (CSV)
 */

require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/auth.php';

require_role(['organizer', 'admin']);

$isAdmin = has_role('admin');
$authUser = current_user();
$myClub = $isAdmin ? null : get_user_assigned_club($db, $authUser['id']);
$filterClubId = $isAdmin ? (int)($_GET['club_id'] ?? 0) : (int)($myClub['id'] ?? -1);

$whereClause = '';
$params = [];
if ($filterClubId > 0) {
    $whereClause = 'WHERE e.club_id = ?';
    $params[] = $filterClubId;
} elseif (!$isAdmin) {
    $whereClause = 'WHERE 1 = 0';
}

$stmt = $db->prepare("
    SELECT 
        e.id, e.title, c.name AS club_name, c.category, e.date, e.time, e.venue,
        e.latitude, e.longitude, e.fee, e.capacity, e.status,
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
$stmt->execute($params);
$rows = $stmt->fetchAll();

$filename = 'event_analytics_report_' . date('Ymd_His') . '.csv';
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Pragma: no-cache');
header('Expires: 0');

$out = fopen('php://output', 'w');
fprintf($out, chr(0xEF).chr(0xBB).chr(0xBF));

fputcsv($out, [
    'Event ID',
    'Event Title',
    'Club',
    'Category',
    'Date',
    'Time',
    'Venue',
    'Latitude',
    'Longitude',
    'Status',
    'Fee (INR)',
    'Capacity',
    'Confirmed Registrations',
    'Capacity Utilization (%)',
    'Checked-In Attendees',
    'Turnout (%)',
    'Participation Fees (INR)',
    'Average Rating',
    'Review Count'
]);

foreach ($rows as $r) {
    $cap = max(1, (int)$r['capacity']);
    $reg = (int)$r['reg_count'];
    $chk = (int)$r['checkin_count'];
    $util = round(($reg / $cap) * 100, 1);
    $turn = $reg > 0 ? round(($chk / $reg) * 100, 1) : 0;

    fputcsv($out, [
        $r['id'],
        $r['title'],
        $r['club_name'],
        $r['category'],
        $r['date'],
        $r['time'],
        $r['venue'],
        $r['latitude'] ?? '',
        $r['longitude'] ?? '',
        strtoupper($r['status']),
        $r['fee'],
        $r['capacity'],
        $reg,
        $util,
        $chk,
        $turn,
        $r['participation_fees'],
        $r['avg_rating'] ? round((float)$r['avg_rating'], 2) : 'N/A',
        $r['review_count']
    ]);
}

fclose($out);
exit;
