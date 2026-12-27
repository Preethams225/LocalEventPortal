<?php
/**
 * LocalEvent Portal - RFC 5545 .ics Calendar Export
 */

require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/functions.php';

$event_id = (int)($_GET['event_id'] ?? 0);
$stmt = $db->prepare("
    SELECT e.*, c.name AS club_name
    FROM events e
    JOIN clubs c ON c.id = e.club_id
    WHERE e.id = ? AND e.status = 'approved'
    LIMIT 1
");
$stmt->execute([$event_id]);
$ev = $stmt->fetch();

if (!$ev) {
    http_response_code(404);
    echo 'Event not found.';
    exit;
}

$startTs = strtotime(trim($ev['date'] . ' ' . ($ev['time'] ?: '09:00')));
if (!$startTs) {
    $startTs = time();
}
$endTs = $startTs + 7200; // Default 2-hour duration

$escIcs = static function ($text) {
    $clean = str_replace(["\r\n", "\r", "\n"], "\\n", (string)$text);
    return addcslashes($clean, ",;");
};

$uid = 'event-' . (int)$ev['id'] . '@localevent.local';
$dtStamp = gmdate('Ymd\THis\Z');
$dtStart = date('Ymd\THis', $startTs);
$dtEnd = date('Ymd\THis', $endTs);
$eventUrl = get_portal_base_url() . '/event.php?id=' . (int)$ev['id'];

$ics = "BEGIN:VCALENDAR\r\n"
    . "VERSION:2.0\r\n"
    . "PRODID:-//LocalEvent Campus Portal//EN\r\n"
    . "CALSCALE:GREGORIAN\r\n"
    . "BEGIN:VEVENT\r\n"
    . "UID:$uid\r\n"
    . "DTSTAMP:$dtStamp\r\n"
    . "DTSTART:$dtStart\r\n"
    . "DTEND:$dtEnd\r\n"
    . "SUMMARY:" . $escIcs($ev['title'] . ' — ' . $ev['club_name']) . "\r\n"
    . "LOCATION:" . $escIcs($ev['venue']) . "\r\n"
    . "DESCRIPTION:" . $escIcs(trim((string)$ev['description']) . "\n\nMore info: " . $eventUrl) . "\r\n"
    . "URL:" . $eventUrl . "\r\n"
    . "END:VEVENT\r\n"
    . "END:VCALENDAR\r\n";

$safeSlug = preg_replace('/[^a-z0-9]+/i', '_', strtolower($ev['title']));
header('Content-Type: text/calendar; charset=utf-8');
header('Content-Disposition: attachment; filename="event_' . trim($safeSlug, '_') . '.ics"');
echo $ics;
