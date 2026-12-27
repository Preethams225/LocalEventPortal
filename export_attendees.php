<?php
/**
 * LocalEvent Portal - Export Attendee Roster as CSV
 */

require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/auth.php';

require_role(['organizer', 'admin']);

$event_id = (int)($_GET['event_id'] ?? 0);

// Validate event existence & ownership
$stmt = $db->prepare("
    SELECT e.*, c.name AS club_name, c.created_by AS head_id
    FROM events e 
    JOIN clubs c ON c.id = e.club_id 
    WHERE e.id = ?
");
$stmt->execute([$event_id]);
$event = $stmt->fetch();

if (!$event) {
    set_flash('err', 'Event not found for export.');
    redirect('dashboard.php');
}

$authUser = current_user();
if (!has_role('admin') && (int)$event['head_id'] !== (int)$authUser['id']) {
    set_flash('err', 'You can only export attendee rosters for your own club events.');
    redirect('dashboard.php');
}

// Fetch attendee records
$attStmt = $db->prepare("
    SELECT 
        r.id AS reg_id,
        r.qr_token,
        u.name AS attendee_name,
        u.email AS attendee_email,
        r.attendee_phone,
        r.payment_status,
        r.payment_method,
        r.amount,
        r.transaction_id,
        r.attendance,
        r.attended_at,
        r.created_at AS registered_at
    FROM registrations r
    JOIN users u ON u.id = r.user_id
    WHERE r.event_id = ? AND (r.status IS NULL OR r.status != 'cancelled')
    ORDER BY r.created_at ASC
");
$attStmt->execute([$event_id]);
$attendees = $attStmt->fetchAll();

// Clean filename
$cleanTitle = preg_replace('/[^a-zA-Z0-9_-]/', '_', strtolower($event['title']));
$filename = 'attendees_' . substr($cleanTitle, 0, 25) . '_' . date('Ymd_His') . '.csv';

// Output CSV headers
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Pragma: no-cache');
header('Expires: 0');

$output = fopen('php://output', 'w');

// UTF-8 BOM for Microsoft Excel compatibility
fprintf($output, chr(0xEF).chr(0xBB).chr(0xBF));

// Column Header Row
fputcsv($output, [
    'Reg ID',
    'Ticket Token',
    'Attendee Name',
    'Attendee Email',
    'Attendee Phone',
    'Payment Status',
    'Payment Method',
    'Amount (INR)',
    'Transaction Ref',
    'Attendance Status',
    'Check-in Timestamp',
    'Registration Date'
]);

// Write Rows
foreach ($attendees as $a) {
    fputcsv($output, [
        $a['reg_id'],
        $a['qr_token'],
        $a['attendee_name'],
        $a['attendee_email'],
        $a['attendee_phone'] ?: 'N/A',
        strtoupper($a['payment_status']),
        $a['payment_method'] ?: 'N/A',
        $a['amount'],
        $a['transaction_id'] ?? 'N/A',
        ((int)$a['attendance'] === 1 ? 'PRESENT' : 'ABSENT'),
        $a['attended_at'] ?? 'N/A',
        $a['registered_at']
    ]);
}

fclose($output);
exit;
