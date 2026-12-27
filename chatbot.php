<?php
/**
 * LocalEvent Portal - Strong AI Chatbot Endpoint
 * Combines Gemini AI (with automatic model fallback) and a deep, context-aware
 * Local Campus Assistant with conversation memory, topic explanations, recommendations,
 * fuzzy event/club matching, Q&A, reviews, and portal guidance.
 */

require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/auth.php';

header('Content-Type: application/json; charset=utf-8');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

$raw = file_get_contents('php://input');
$payload = json_decode($raw ?: '{}', true);
$userMessage = trim((string)($payload['message'] ?? ($_POST['message'] ?? '')));
$history = is_array($payload['history'] ?? null) ? array_slice($payload['history'], -10) : [];
$pageContext = is_array($payload['context'] ?? null) ? $payload['context'] : [];
$activeEventId = (int)($pageContext['event_id'] ?? 0);
$activeClubId = (int)($pageContext['club_id'] ?? 0);

if ($userMessage === '') {
    echo json_encode([
        'reply' => 'Ask me anything about our events, clubs, topics covered, preparation tips, eligibility, certificates, venues, or your QR tickets!',
        'mode' => 'local_fallback',
        'links' => [],
        'suggestions' => ['Recommend an event', 'Upcoming events', 'Free events', 'My tickets']
    ]);
    exit;
}

$user = current_user();
$today = date('Y-m-d');

// -------------------------------------------------------------
// 1. Gather Rich Live Context from SQLite
// -------------------------------------------------------------
$events = $db->query("
    SELECT e.id, e.club_id, e.title, e.description, e.date, e.time, e.venue, e.latitude, e.longitude,
           e.fee, e.capacity, e.registration_deadline,
           e.venue_facilities, e.catering_details, e.entertainment_details, e.promo_tagline,
           c.name AS club_name, c.category AS club_category, c.description AS club_description,
           u.name AS organizer_name, u.email AS organizer_email,
           (SELECT COUNT(*) FROM registrations r WHERE r.event_id = e.id AND (r.status IS NULL OR r.status != 'cancelled')) AS reg_count,
           (SELECT AVG(f.rating) FROM feedback f WHERE f.event_id = e.id) AS avg_rating,
           (SELECT COUNT(*) FROM feedback f WHERE f.event_id = e.id) AS review_count
    FROM events e
    JOIN clubs c ON c.id = e.club_id
    LEFT JOIN users u ON u.id = c.created_by
    WHERE e.status = 'approved'
    ORDER BY e.date ASC, e.time ASC
    LIMIT 30
")->fetchAll();

$clubs = $db->query("
    SELECT c.id, c.name, c.category, c.description, c.history, u.name AS head_name,
           (SELECT COUNT(*) FROM events e WHERE e.club_id = c.id AND e.status = 'approved' AND e.date >= '$today') AS upcoming_count,
           (SELECT COUNT(*) FROM events e WHERE e.club_id = c.id AND e.status = 'approved') AS total_events,
           (SELECT COUNT(*) FROM club_followers f WHERE f.club_id = c.id) AS follower_count
    FROM clubs c
    LEFT JOIN users u ON u.id = c.created_by
    WHERE c.status = 'approved'
    ORDER BY c.name ASC
    LIMIT 25
")->fetchAll();

$inquiriesByEvent = [];
$inqRows = $db->query("
    SELECT event_id, question, answer, status
    FROM event_inquiries
    ORDER BY created_at DESC
    LIMIT 60
")->fetchAll();
foreach ($inqRows as $ir) {
    $eid = (int)$ir['event_id'];
    if (!isset($inquiriesByEvent[$eid])) $inquiriesByEvent[$eid] = [];
    if (count($inquiriesByEvent[$eid]) < 5) {
        $inquiriesByEvent[$eid][] = [
            'question' => $ir['question'],
            'answer' => $ir['answer'] ?: 'Pending organizer reply'
        ];
    }
}

$reviewsByEvent = [];
$revRows = $db->query("
    SELECT f.event_id, f.rating, f.comment, u.name AS reviewer
    FROM feedback f
    JOIN users u ON u.id = f.user_id
    ORDER BY f.created_at DESC
    LIMIT 60
")->fetchAll();
foreach ($revRows as $rr) {
    $eid = (int)$rr['event_id'];
    if (!isset($reviewsByEvent[$eid])) $reviewsByEvent[$eid] = [];
    if (count($reviewsByEvent[$eid]) < 4) {
        $reviewsByEvent[$eid][] = [
            'reviewer' => $rr['reviewer'],
            'rating' => (int)$rr['rating'],
            'comment' => $rr['comment']
        ];
    }
}

$myTickets = [];
if ($user) {
    $tStmt = $db->prepare("
        SELECT r.qr_token, r.attendance, r.payment_status, e.id AS event_id, e.title, e.date, e.time, e.venue
        FROM registrations r
        JOIN events e ON e.id = r.event_id
        WHERE r.user_id = ? AND (r.status IS NULL OR r.status != 'cancelled')
        ORDER BY e.date ASC
        LIMIT 10
    ");
    $tStmt->execute([$user['id']]);
    $myTickets = $tStmt->fetchAll();
}

$activeEvent = null;
if ($activeEventId > 0) {
    foreach ($events as $ev) {
        if ((int)$ev['id'] === $activeEventId) {
            $activeEvent = $ev;
            break;
        }
    }
}

$activeClub = null;
if ($activeClubId > 0) {
    foreach ($clubs as $cl) {
        if ((int)$cl['id'] === $activeClubId) {
            $activeClub = $cl;
            break;
        }
    }
}

// -------------------------------------------------------------
// 2. Fuzzy Matching & Conversation Memory Helpers
// -------------------------------------------------------------
function normalize_tokens($text) {
    $clean = preg_replace('/[^a-z0-9\s]/', ' ', strtolower((string)$text));
    $parts = preg_split('/\s+/', trim($clean));
    $stop = ['what', 'when', 'where', 'which', 'who', 'why', 'how', 'show', 'tell', 'about', 'events', 'event', 'clubs', 'club', 'please', 'find', 'list', 'have', 'there', 'from', 'with', 'this', 'that', 'more', 'info', 'details', 'can', 'does', 'will', 'should', 'need', 'related', 'give', 'explain', 'mean', 'means', 'for', 'the', 'and', 'are', 'you', 'your'];
    $out = [];
    foreach ($parts as $p) {
        if (strlen($p) >= 3 && !in_array($p, $stop, true)) {
            $out[] = $p;
        }
    }
    return array_values(array_unique($out));
}

function fuzzy_contains($word, $haystack) {
    if (str_contains($haystack, $word)) return true;
    $hayWords = preg_split('/\s+/', preg_replace('/[^a-z0-9\s]/', ' ', strtolower($haystack)));
    foreach ($hayWords as $hw) {
        if (strlen($hw) >= 4 && strlen($word) >= 4) {
            $maxDist = strlen($word) >= 7 ? 2 : 1;
            if (levenshtein($word, $hw) <= $maxDist) {
                return true;
            }
        }
    }
    return false;
}

function similar_word_match($query, $haystack) {
    foreach (normalize_tokens($query) as $w) {
        if (fuzzy_contains($w, $haystack)) {
            return true;
        }
    }
    return false;
}

function infer_recent_event_from_history($history, $events) {
    for ($i = count($history) - 1; $i >= 0; $i--) {
        $txt = strtolower((string)($history[$i]['text'] ?? ''));
        foreach ($events as $ev) {
            if (str_contains($txt, strtolower($ev['title']))) {
                return $ev;
            }
        }
    }
    return null;
}

function infer_recent_club_from_history($history, $clubs) {
    for ($i = count($history) - 1; $i >= 0; $i--) {
        $txt = strtolower((string)($history[$i]['text'] ?? ''));
        foreach ($clubs as $cl) {
            if (str_contains($txt, strtolower($cl['name']))) {
                return $cl;
            }
        }
    }
    return null;
}

function find_matching_event($query, $events, $activeEvent = null, $history = []) {
    $q = strtolower($query);
    $best = null;
    $bestScore = 0;

    $isFollowup = (bool)preg_match('/\b(this|it|event|here|above|that|details|prepare|bring|prerequisite|beginner|eligibility|topic|topics|learn|syllabus|agenda|venue|location|map|price|fee|cost|pay|seat|seats|deadline|review|reviews|question|qa|certificate|certificates|organizer|head|who|when|where|how|why|team|solo|refund|cancel|duration|timing|food|catering|snack|snacks|lunch|refreshment|refreshments|entertainment|music|facilities|wifi|projector|logistics)\b/', $q);

    foreach ($events as $ev) {
        $score = 0;
        $title = strtolower($ev['title']);
        $hay = strtolower($ev['title'] . ' ' . $ev['description'] . ' ' . $ev['club_name'] . ' ' . $ev['club_category'] . ' ' . $ev['venue']);

        if (str_contains($q, $title)) {
            $score += 12;
        }
        foreach (normalize_tokens($q) as $w) {
            if (fuzzy_contains($w, $title)) $score += 4;
            elseif (fuzzy_contains($w, $hay)) $score += 1;
        }
        if ($activeEvent && (int)$ev['id'] === (int)$activeEvent['id'] && $isFollowup) {
            $score += 4;
        }
        if ($score > $bestScore) {
            $bestScore = $score;
            $best = $ev;
        }
    }

    if ($bestScore >= 4) {
        return $best;
    }

    // Check active page event or conversation memory for follow-ups
    if ($activeEvent && $isFollowup) {
        return $activeEvent;
    }
    if ($history && $isFollowup) {
        $memEv = infer_recent_event_from_history($history, $events);
        if ($memEv) return $memEv;
    }
    if ($bestScore >= 2) {
        return $best;
    }
    return null;
}

function find_matching_club($query, $clubs, $activeClub = null, $history = []) {
    $q = strtolower($query);
    $best = null;
    $bestScore = 0;
    foreach ($clubs as $cl) {
        $score = 0;
        $name = strtolower($cl['name']);
        $hay = strtolower($cl['name'] . ' ' . $cl['category'] . ' ' . $cl['description'] . ' ' . $cl['history']);
        if (str_contains($q, $name)) $score += 10;
        foreach (normalize_tokens($q) as $w) {
            if (fuzzy_contains($w, $name)) $score += 4;
            elseif (fuzzy_contains($w, $hay)) $score += 1;
        }
        if ($score > $bestScore) {
            $bestScore = $score;
            $best = $cl;
        }
    }
    if ($bestScore >= 3) return $best;
    if ($activeClub && preg_match('/\b(this club|club|history|leader|head|follow|join|contact)\b/', $q)) return $activeClub;
    if ($history && preg_match('/\b(it|that club|this club|history|head|follow)\b/', $q)) return infer_recent_club_from_history($history, $clubs);
    return null;
}

function build_contextual_links($query, $events, $clubs, $myTickets, $user, $activeEvent = null, $history = []) {
    $q = strtolower($query);
    $links = [];

    if (preg_match('/\b(ticket|tickets|pass|qr|my booking|my event|registered)\b/', $q)) {
        if ($user && $myTickets) {
            foreach (array_slice($myTickets, 0, 2) as $t) {
                $links[] = ['label' => '🎟️ QR Pass: ' . $t['title'], 'url' => 'ticket.php?token=' . urlencode($t['qr_token'])];
            }
        } elseif ($user) {
            $links[] = ['label' => '🎟️ My Dashboard', 'url' => 'dashboard.php'];
        }
    }

    $matchedEv = find_matching_event($query, $events, $activeEvent, $history);
    if ($matchedEv) {
        $links[] = ['label' => '📅 ' . $matchedEv['title'], 'url' => 'event.php?id=' . $matchedEv['id']];
        if (has_valid_coordinates($matchedEv['latitude'] ?? '', $matchedEv['longitude'] ?? '')) {
            $links[] = ['label' => '🗺️ View Map', 'url' => get_map_url($matchedEv['latitude'], $matchedEv['longitude'], $matchedEv['venue'])];
        }
    } else {
        foreach ($events as $ev) {
            $hay = strtolower($ev['title'] . ' ' . $ev['club_name'] . ' ' . $ev['club_category'] . ' ' . $ev['venue']);
            if (similar_word_match($q, $hay)) {
                $links[] = ['label' => '📅 ' . $ev['title'], 'url' => 'event.php?id=' . $ev['id']];
            }
            if (count($links) >= 3) break;
        }
    }

    if (count($links) < 3 && preg_match('/\b(club|clubs|society|societies|chapter)\b/', $q)) {
        foreach (array_slice($clubs, 0, 2) as $cl) {
            $links[] = ['label' => '🏛️ ' . $cl['name'], 'url' => 'club.php?id=' . $cl['id']];
        }
    }

    $unique = [];
    $seen = [];
    foreach ($links as $l) {
        if (!isset($seen[$l['url']])) {
            $seen[$l['url']] = true;
            $unique[] = $l;
        }
    }
    return array_slice($unique, 0, 3);
}

// -------------------------------------------------------------
// 3. Domain & Topic Knowledge Helper (Makes Local AI Strong!)
// -------------------------------------------------------------
function answer_topic_knowledge($query, $matchedEv = null) {
    $q = strtolower($query);
    $evName = $matchedEv ? $matchedEv['title'] : 'our campus technical & creative sessions';

    if (preg_match('/\b(prompt injection|jailbreak|llm security)\b/', $q)) {
        return "Prompt Injection Explained (covered in AI & Cybersecurity sessions):\n"
            . "• What it is: An attack where untrusted user input tricks an AI/LLM into ignoring system instructions or leaking sensitive data.\n"
            . "• Key defenses: Input/output validation, least-privilege tool access, separating trusted system prompts from user data, and red-team testing.\n"
            . "• Why it matters: Essential for securing modern AI chatbots and enterprise LLM apps.";
    }
    if (preg_match('/\b(intrusion detection|ids|cybersecurity|cyber security|offensive security)\b/', $q)) {
        return "Cybersecurity & Intrusion Detection Basics (relevant to $evName):\n"
            . "• Offensive Security: Ethical testing (reconnaissance, vulnerability scanning, penetration testing) to find weaknesses before attackers do.\n"
            . "• ML Intrusion Detection: Training classification/anomaly models on network traffic logs to spot suspicious spikes, brute-force attempts, or malware beacons in real time.\n"
            . "• Starter tip: Review basic networking (TCP/IP, HTTP, ports) and Python fundamentals before attending!";
    }
    if (preg_match('/\b(hackathon|full-stack|full stack|rapid web|coding sprint|prototype)\b/', $q)) {
        return "Hackathon & Rapid Web Development Guide (relevant to $evName):\n"
            . "• How a Hackathon works: Teams or solo builders brainstorm, build a working prototype, and pitch it to judges within a fixed time window.\n"
            . "• Winning formula: Pick one clear problem, keep scope tight (MVP first), split frontend/backend/pitch roles early, and prepare a 2-minute live demo.\n"
            . "• Recommended stack: HTML/CSS/JS + PHP or Python/Node, Git for collaboration, and clean UI slides.";
    }
    if (preg_match('/\b(golden hour|street photography|monochrome|dslr|aperture|shutter|iso|raw)\b/', $q)) {
        return "Photography Tips (relevant to $evName):\n"
            . "• Golden Hour: The first hour after sunrise / last hour before sunset gives soft, warm directional light with long shadows.\n"
            . "• Street Settings: Try Aperture Priority (f/2.8–f/5.6 for subject separation or f/8 for street depth), shutter >= 1/250s to freeze motion, and Auto ISO.\n"
            . "• Monochrome Tip: Look for strong contrast, leading lines, textures, and silhouettes rather than relying on color.";
    }
    if (preg_match('/\b(basketball|3v3|tournament|sports|fitness|futsal)\b/', $q)) {
        return "Sports & Tournament Readiness (relevant to $evName):\n"
            . "• 3v3 Basketball: Played on a half-court with fast 12-second shot clocks, 1-point inside the arc / 2-points beyond, demanding quick switches and stamina.\n"
            . "• Readiness: Warm up ankles/knees for 10 mins, carry water + proper court shoes, and report 20 mins before tip-off for roster check-in.";
    }
    if (preg_match('/\b(acoustic|music|indie|concert|theatre|cultural|festival|perform)\b/', $q)) {
        return "Cultural & Performing Arts Guide (relevant to $evName):\n"
            . "• Showcases live student vocalists, acoustic bands, indie sets, and stage performances.\n"
            . "• Audience tip: Arrive 15 minutes early for good seating and keep your QR ticket pass ready for fast entry!";
    }
    return null;
}

// -------------------------------------------------------------
// 4. Deep Event Q&A Builder (Local Mode)
// -------------------------------------------------------------
function build_event_deep_answer($ev, $query, $inquiriesByEvent, $reviewsByEvent) {
    $q = strtolower($query);
    $eid = (int)$ev['id'];
    $left = max(0, (int)$ev['capacity'] - (int)$ev['reg_count']);
    $cat = strtolower($ev['club_category'] ?: '');
    $links = [['label' => '📅 Open Event Page', 'url' => 'event.php?id=' . $eid]];
    if (has_valid_coordinates($ev['latitude'] ?? '', $ev['longitude'] ?? '')) {
        $links[] = ['label' => '🗺️ Venue Map', 'url' => get_map_url($ev['latitude'], $ev['longitude'], $ev['venue'])];
    }

    // Topic explanation specifically asked while discussing event
    if (preg_match('/\b(explain|what is|define|basics|concept|teach|prompt injection|intrusion detection|golden hour|monochrome|3v3)\b/', $q)) {
        $topicAns = answer_topic_knowledge($query, $ev);
        if ($topicAns) {
            return [
                'reply' => $topicAns,
                'links' => $links,
                'suggestions' => ['What should I prepare?', 'Seats & fee', 'Reviews & Q&A']
            ];
        }
    }

    // Certificates / Proof of participation
    if (preg_match('/\b(certificate|certificates|cert|credit|credits|attendance proof)\b/', $q)) {
        return [
            'reply' => "Certificates & Attendance for " . $ev['title'] . ":\n"
                . "• Your entry is digitally timestamped when the organizer scans your QR pass at the Check-in Desk.\n"
                . "• Verified attendance rosters are exported by the club head for issuing participation/merit certificates.\n"
                . "• To confirm exact certificate criteria for this session, post a quick question in the Event Q&A box on the event page.",
            'links' => $links,
            'suggestions' => ['What should I prepare?', 'How does QR check-in work?', 'Reviews & Q&A']
        ];
    }

    // Eligibility / Beginners / Prerequisites / Team or Solo
    if (preg_match('/\b(beginner|beginners|eligible|eligibility|prerequisite|prereq|prior|experience|team|solo|individual|who can join)\b/', $q)) {
        $isTech = str_contains($cat, 'tech') || preg_match('/\b(ai|cyber|hack|web|code)\b/', strtolower($ev['title']));
        $reply = "Eligibility & Format for " . $ev['title'] . ":\n"
            . "• Open to campus students and registered portal members.\n"
            . "• Experience Level: " . ($isTech ? "Designed to be approachable for motivated beginners as well as intermediate learners—review basic concepts beforehand to get the most out of the hands-on labs." : "All skill levels are welcome unless specified in the description.") . "\n"
            . "• Details: " . ($ev['description'] ?: 'Hosted by ' . $ev['club_name']) . "\n"
            . "• Need team-size confirmation? Ask the club head (" . ($ev['organizer_name'] ?: $ev['club_name']) . ") directly via the Event Q&A box or Messages.";
        return ['reply' => $reply, 'links' => $links, 'suggestions' => ['What should I prepare?', 'Seats & fee', 'Venue & map']];
    }

    // Payment / Refund / Cancel
    if (preg_match('/\b(pay|payment|upi|card|refund|cancel|money|free|cost|fee|amount|price)\b/', $q)) {
        $feeText = (float)$ev['fee'] > 0
            ? ("Ticket Fee: " . format_currency($ev['fee']) . " (supports Simulated UPI/GPay, Credit/Debit Card, and NetBanking checkout with instant transaction ID).")
            : "This event is completely FREE to attend!";
        return [
            'reply' => "Fee & Booking Policy for " . $ev['title'] . ":\n• $feeText\n• Capacity: $left of {$ev['capacity']} seats left.\n• Cancellation: You can cancel your registration anytime before gate check-in on the event page to release your seat.",
            'links' => $links,
            'suggestions' => ['Venue & map', 'What should I prepare?', 'My tickets']
        ];
    }

    // Seats / Deadline / Availability
    if (preg_match('/\b(seat|seats|available|availability|full|sold out|capacity|deadline|last date|when close)\b/', $q)) {
        $dl = !empty($ev['registration_deadline']) ? format_date($ev['registration_deadline']) : 'Open until event start or full capacity';
        return [
            'reply' => "Seat Availability for " . $ev['title'] . ":\n• Remaining Seats: $left out of {$ev['capacity']} ({$ev['reg_count']} registered).\n• Registration Deadline: $dl\n• Event Schedule: " . format_date($ev['date']) . " at " . format_time($ev['time']),
            'links' => $links,
            'suggestions' => ['Fee & payment', 'What should I prepare?', 'Venue & map']
        ];
    }

    // Catering, Entertainment & Venue Facilities
    if (preg_match('/\b(food|catering|snack|snacks|lunch|refreshment|refreshments|drink|tea|coffee|entertainment|music|dj|host|mc|facilities|wifi|wi-fi|projector|ac|seating|logistics)\b/', $q)) {
        $lines = ["Planning, Catering & Entertainment for " . $ev['title'] . ":"];
        $lines[] = "• Venue Facilities: " . (!empty($ev['venue_facilities']) ? $ev['venue_facilities'] : 'Standard campus seminar seating & audio setup.');
        $lines[] = "• Catering & Refreshments: " . (!empty($ev['catering_details']) ? $ev['catering_details'] : 'Check with the organizer for refreshment arrangements.');
        $lines[] = "• Entertainment Coordination: " . (!empty($ev['entertainment_details']) ? $ev['entertainment_details'] : 'Interactive Q&A and session activities.');
        if (!empty($ev['promo_tagline'])) {
            $lines[] = "• Highlight: " . $ev['promo_tagline'];
        }
        return ['reply' => implode("\n", $lines), 'links' => $links, 'suggestions' => ['Venue & map', 'What should I prepare?', 'Seats & fee']];
    }

    // Venue / Location / Directions / Map
    if (preg_match('/\b(where|venue|location|map|reach|directions|coordinates|lat|lng|room|hall|block)\b/', $q)) {
        $hasCoord = has_valid_coordinates($ev['latitude'] ?? '', $ev['longitude'] ?? '');
        return [
            'reply' => "Venue & Location for " . $ev['title'] . ":\n• Venue: " . $ev['venue']
                . ($hasCoord ? ("\n• GPS Coordinates: " . $ev['latitude'] . ", " . $ev['longitude']) : "")
                . "\n• Date & Time: " . format_date($ev['date']) . " at " . format_time($ev['time'])
                . "\n• Tip: Click 'Venue Map' below to open directions in OpenStreetMap.",
            'links' => $links,
            'suggestions' => ['What should I prepare?', 'Seats & deadline', 'Reviews & Q&A']
        ];
    }

    // Preparation / What to bring / Agenda / Why attend
    if (preg_match('/\b(prepare|preparation|bring|require|need|laptop|camera|gear|learn|topic|topics|agenda|cover|benefit|benefits|why attend|skill|dress|syllabus)\b/', $q)) {
        $tips = [
            "What You'll Experience at " . $ev['title'] . ":",
            $ev['description'] ?: 'Hands-on campus session hosted by ' . $ev['club_name'] . '.',
            ""
        ];
        if (str_contains($cat, 'tech') || preg_match('/\b(ai|cyber|code|hack|web|ml|python)\b/', strtolower($ev['title']))) {
            $tips[] = "Preparation & Checklist:";
            $tips[] = "• Bring a fully charged laptop, power adapter, and college ID.";
            $tips[] = "• Install a modern code editor / browser and keep your GitHub or notes handy.";
            $tips[] = "• Keep your digital QR ticket pass ready for quick gate scanning.";
        } elseif (str_contains($cat, 'art') || str_contains($cat, 'photo') || preg_match('/\b(photo|camera|art|design)\b/', strtolower($ev['title']))) {
            $tips[] = "Preparation & Checklist:";
            $tips[] = "• Bring your DSLR, mirrorless camera, or smartphone with free storage and full battery.";
            $tips[] = "• Wear comfortable walking shoes and arrive 10 mins early for route briefing.";
        } elseif (str_contains($cat, 'sport') || str_contains($cat, 'fitness')) {
            $tips[] = "Preparation & Checklist:";
            $tips[] = "• Wear athletic gear and proper court/sports shoes.";
            $tips[] = "• Carry water, college ID, and your QR pass.";
        } else {
            $tips[] = "Preparation & Checklist:";
            $tips[] = "• Carry your college ID and digital QR pass.";
            $tips[] = "• Arrive 10–15 minutes before " . format_time($ev['time']) . " at " . $ev['venue'] . ".";
        }
        $topicExtra = answer_topic_knowledge($ev['title'] . ' ' . $ev['description'], $ev);
        if ($topicExtra) {
            $tips[] = "\n" . $topicExtra;
        }
        return [
            'reply' => implode("\n", $tips),
            'links' => $links,
            'suggestions' => ['Reviews & Q&A', 'Eligibility & certificates', 'Venue & map']
        ];
    }

    // Organizer / Host
    if (preg_match('/\b(who|organizer|host|club|head|contact|message|doubt)\b/', $q)) {
        return [
            'reply' => $ev['title'] . " is organized by " . $ev['club_name'] . " (" . $ev['club_category'] . ").\n"
                . "• Club Head: " . ($ev['organizer_name'] ?: 'Designated Club Lead') . "\n"
                . "• Club Focus: " . ($ev['club_description'] ?: 'Active campus student society.') . "\n"
                . "• You can ask questions in the Event Q&A box or send a direct message from the club page.",
            'links' => [['label' => '🏛️ ' . $ev['club_name'], 'url' => 'club.php?id=' . $ev['club_id']], $links[0]],
            'suggestions' => ['What should I prepare?', 'Reviews & Q&A', 'Seats & fee']
        ];
    }

    // Reviews / Feedback / Q&A
    if (preg_match('/\b(review|reviews|rating|feedback|qa|q&a|question|questions|answered|worth)\b/', $q)) {
        $lines = [$ev['title'] . " — Reviews & Q&A:"];
        if ((int)$ev['review_count'] > 0) {
            $lines[] = "Average Rating: " . round((float)$ev['avg_rating'], 1) . "/5 (" . $ev['review_count'] . " review(s))";
            foreach ($reviewsByEvent[$eid] ?? [] as $rev) {
                $lines[] = "• " . $rev['reviewer'] . " (" . $rev['rating'] . "★): " . $rev['comment'];
            }
        } else {
            $lines[] = "• No attendee reviews posted yet.";
        }
        if (!empty($inquiriesByEvent[$eid])) {
            $lines[] = "\nOfficial Q&A:";
            foreach ($inquiriesByEvent[$eid] as $iq) {
                $lines[] = "• Q: " . $iq['question'] . " → A: " . $iq['answer'];
            }
        } else {
            $lines[] = "• No Q&A inquiries posted yet — ask yours on the event page!";
        }
        return ['reply' => implode("\n", $lines), 'links' => $links, 'suggestions' => ['What should I prepare?', 'Seats & fee']];
    }

    // Comprehensive Overview
    $lines = [
        $ev['title'] . " (by " . $ev['club_name'] . " — " . $ev['club_category'] . ")",
        "• About: " . ($ev['description'] ?: 'Campus club session.'),
        "• Schedule: " . format_date($ev['date']) . " at " . format_time($ev['time']),
        "• Venue: " . $ev['venue'] . (has_valid_coordinates($ev['latitude'] ?? '', $ev['longitude'] ?? '') ? " (GPS: " . $ev['latitude'] . ", " . $ev['longitude'] . ")" : ""),
        "• Fee & Seats: " . format_currency($ev['fee']) . " • " . $left . " of " . $ev['capacity'] . " seats remaining",
        "• Organizer: " . ($ev['organizer_name'] ?: $ev['club_name'])
    ];
    if (!empty($ev['registration_deadline'])) {
        $lines[] = "• Register By: " . format_date($ev['registration_deadline']);
    }
    if ((int)$ev['review_count'] > 0) {
        $lines[] = "• Rating: " . round((float)$ev['avg_rating'], 1) . "★ (" . $ev['review_count'] . " review(s))";
    }
    if (!empty($inquiriesByEvent[$eid])) {
        $firstInq = $inquiriesByEvent[$eid][0];
        $lines[] = "• Q&A Highlight: \"" . $firstInq['question'] . "\" → " . $firstInq['answer'];
    }

    return [
        'reply' => implode("\n", $lines),
        'links' => $links,
        'suggestions' => ['What should I prepare?', 'Eligibility & certificates', 'Reviews & Q&A']
    ];
}

// -------------------------------------------------------------
// 5. Main Local Assistant Router
// -------------------------------------------------------------
function local_chatbot_reply($query, $events, $clubs, $myTickets, $user, $today, $activeEvent, $activeClub, $history, $inquiriesByEvent, $reviewsByEvent) {
    $q = strtolower($query);
    $upcoming = array_values(array_filter($events, fn($e) => $e['date'] >= $today));
    $links = [];
    $suggestions = ['Recommend an event', 'Upcoming events', 'Free events', 'My tickets'];

    // Greeting / Help
    if (preg_match('/^(hi|hello|hey|yo|bro|good morning|good afternoon|good evening|help|what can you do)\b/', $q)) {
        $name = $user ? $user['name'] : 'there';
        return [
            'reply' => "Hey $name! I'm your LocalEvent Assistant. Ask me anything about:\n"
                . "• Any event's agenda, preparation tips, catering/entertainment, venue map, seats, Q&A, or reviews\n"
                . "• Events by month/year or budget (e.g. 'events in November', 'under 100', 'free events')\n"
                . "• Topics covered (AI, cybersecurity, hackathons, photography, sports, arts)\n"
                . "• Viva / architecture overview, invitations/RSVP, clubs, or your QR tickets",
            'links' => $activeEvent ? [['label' => '📅 ' . $activeEvent['title'], 'url' => 'event.php?id=' . $activeEvent['id']]] : [['label' => 'Explore Events', 'url' => 'index.php#events']],
            'suggestions' => $activeEvent ? ['What should I prepare?', 'Catering & entertainment', 'Reviews & Q&A', 'Venue & map'] : $suggestions
        ];
    }

    // Polite acknowledgements / follow-up nudges
    if (preg_match('/^(thanks|thank you|thx|ok|okay|cool|nice|great|awesome|got it|bye|goodbye)\b/', $q)) {
        return [
            'reply' => "You're welcome! Let me know if you want details on any event, club, QR pass, or preparation tips.",
            'links' => [['label' => 'Explore Events', 'url' => 'index.php#events']],
            'suggestions' => ['Recommend an event', 'Free events', 'My tickets']
        ];
    }

    if (preg_match('/^(tell me more|more details|anything else|details)\b/', $q)) {
        $memEv = $activeEvent ?: infer_recent_event_from_history($history, $events);
        if ($memEv) {
            return build_event_deep_answer($memEv, 'catering entertainment facilities description', $inquiriesByEvent, $reviewsByEvent);
        }
    }

    // Project / Architecture / Database / Base Paper Viva Explanation
    if (preg_match('/\b(architecture|tech stack|database|sqlite|base paper|ijert|about this project|explain project|how this system|roles in system|viva)\b/', $q)) {
        return [
            'reply' => "LocalEvent — Smart Campus Event & Club Management Portal:\n"
                . "• Tech Stack: PHP 8+ backend, MySQL 8 / SQLite 3 (PDO with foreign-key cascading), HTML5/CSS3/ES6+, PWA (manifest.json + sw.js), and HTML5 Canvas QR ticketing.\n"
                . "• 3-Tier RBAC: Student (browse, register, RSVP, QR pass, reviews), Club Head / Organizer (host/modify events, gate QR check-in, invitations, reminders, analytics), Campus Admin (club provisioning, event approval + conflict check, payments/comms logs, AI settings).\n"
                . "• Base Paper Alignment: Implements the IJERT College Event Management System lifecycle (creation, approval, booking, payments, check-in, analytics, invitations, venue/catering/entertainment planning, and AI assistance).",
            'links' => [['label' => 'Explore Portal', 'url' => 'index.php'], ['label' => 'Analytics', 'url' => 'analytics.php']],
            'suggestions' => ['Upcoming events', 'Active clubs', 'How does QR check-in work?']
        ];
    }

    // Compare Events / Platform Summary Stats
    if (preg_match('/\b(compare|all events|how many events|how many clubs|statistics|stats|overview)\b/', $q)) {
        $lines = ["Portal Summary (" . count($events) . " approved events across " . count($clubs) . " active clubs):"];
        foreach ($events as $ev) {
            $left = max(0, (int)$ev['capacity'] - (int)$ev['reg_count']);
            $lines[] = "• " . $ev['title'] . " — " . format_date($ev['date']) . " | " . format_currency($ev['fee']) . " | $left/{$ev['capacity']} left";
            $links[] = ['label' => '📅 ' . $ev['title'], 'url' => 'event.php?id=' . $ev['id']];
        }
        return ['reply' => implode("\n", $lines), 'links' => array_slice($links, 0, 3), 'suggestions' => ['Free events', 'Recommend an event', 'Active clubs']];
    }

    // Month / Year / Past / Upcoming Date Filters
    $monthsMap = [
        'january' => '01', 'jan' => '01', 'february' => '02', 'feb' => '02', 'march' => '03', 'mar' => '03',
        'april' => '04', 'apr' => '04', 'may' => '05', 'june' => '06', 'jun' => '06',
        'july' => '07', 'jul' => '07', 'august' => '08', 'aug' => '08', 'september' => '09', 'sep' => '09', 'sept' => '09',
        'october' => '10', 'oct' => '10', 'november' => '11', 'nov' => '11', 'december' => '12', 'dec' => '12'
    ];
    foreach ($monthsMap as $mName => $mNum) {
        if (preg_match('/\b' . $mName . '\b/', $q)) {
            $matchedByMonth = array_values(array_filter($events, fn($e) => substr($e['date'], 5, 2) === $mNum));
            if ($matchedByMonth) {
                $lines = ["Events scheduled in " . ucfirst($mName) . ":"];
                foreach ($matchedByMonth as $ev) {
                    $lines[] = "• " . $ev['title'] . " — " . format_date($ev['date']) . " @ " . $ev['venue'] . " (" . format_currency($ev['fee']) . ")";
                    $links[] = ['label' => '📅 ' . $ev['title'], 'url' => 'event.php?id=' . $ev['id']];
                }
                return ['reply' => implode("\n", $lines), 'links' => array_slice($links, 0, 3), 'suggestions' => ['Free events', 'Compare all events']];
            }
            return ['reply' => 'No approved events are currently scheduled in ' . ucfirst($mName) . '.', 'links' => [['label' => 'All Events', 'url' => 'index.php#events']], 'suggestions' => ['Compare all events', 'Free events']];
        }
    }

    if (preg_match('/\bpast events?\b/', $q)) {
        $past = array_values(array_filter($events, fn($e) => $e['date'] < $today));
        $lines = $past ? ["Past completed events (" . count($past) . "):"] : ["No past events found."];
        foreach (array_slice($past, 0, 5) as $ev) {
            $lines[] = "• " . $ev['title'] . " (" . $ev['club_name'] . ") — " . format_date($ev['date']);
            $links[] = ['label' => '📅 ' . $ev['title'], 'url' => 'event.php?id=' . $ev['id']];
        }
        return ['reply' => implode("\n", $lines), 'links' => array_slice($links, 0, 3), 'suggestions' => ['Active clubs', 'Compare all events']];
    }

    // Budget / Price Range Queries (e.g. "under 100", "cheapest", "paid events")
    if (preg_match('/\b(?:under|below|less than|max|budget)\s*(?:rs\.?|inr|₹)?\s*(\d+)\b/', $q, $m)) {
        $capPrice = (float)$m[1];
        $budgetMatches = array_values(array_filter($events, fn($e) => (float)$e['fee'] <= $capPrice));
        $lines = $budgetMatches ? ["Events with fee ₹{$capPrice} or less:"] : ["No events found under ₹{$capPrice}."];
        foreach (array_slice($budgetMatches, 0, 5) as $ev) {
            $lines[] = "• " . $ev['title'] . " — " . format_currency($ev['fee']) . " (" . format_date($ev['date']) . ")";
            $links[] = ['label' => '📅 ' . $ev['title'], 'url' => 'event.php?id=' . $ev['id']];
        }
        return ['reply' => implode("\n", $lines), 'links' => array_slice($links, 0, 3), 'suggestions' => ['Free events', 'Recommend an event']];
    }
    if (preg_match('/\bpaid events?\b/', $q)) {
        $paid = array_values(array_filter($events, fn($e) => (float)$e['fee'] > 0));
        $lines = $paid ? ["Paid events on LocalEvent:"] : ["No paid events currently listed."];
        foreach (array_slice($paid, 0, 5) as $ev) {
            $lines[] = "• " . $ev['title'] . " — " . format_currency($ev['fee']) . " (" . format_date($ev['date']) . ")";
            $links[] = ['label' => '📅 ' . $ev['title'], 'url' => 'event.php?id=' . $ev['id']];
        }
        return ['reply' => implode("\n", $lines), 'links' => array_slice($links, 0, 3), 'suggestions' => ['Free events', 'How to pay?']];
    }

    // Event Recommendations / Comparison
    if (preg_match('/\b(recommend|suggest|best|which event|compare|popular|top rated|interest|coding|tech|art|sport|music)\b/', $q) && !find_matching_event($query, $events, null, [])) {
        $pool = $upcoming ?: $events;
        if (preg_match('/\b(tech|coding|ai|cyber|hack|program|developer|software)\b/', $q)) {
            $filtered = array_values(array_filter($pool, fn($e) => str_contains(strtolower($e['club_category'] . ' ' . $e['title']), 'tech') || preg_match('/\b(ai|hack|web|cyber|code)\b/', strtolower($e['title']))));
        } elseif (preg_match('/\b(photo|art|camera|design|creative)\b/', $q)) {
            $filtered = array_values(array_filter($pool, fn($e) => str_contains(strtolower($e['club_category'] . ' ' . $e['title']), 'art') || str_contains(strtolower($e['title']), 'photo')));
        } elseif (preg_match('/\b(sport|fitness|basketball|game)\b/', $q)) {
            $filtered = array_values(array_filter($pool, fn($e) => str_contains(strtolower($e['club_category'] . ' ' . $e['title']), 'sport')));
        } elseif (preg_match('/\b(music|cultural|concert|festival|dance|theatre)\b/', $q)) {
            $filtered = array_values(array_filter($pool, fn($e) => str_contains(strtolower($e['club_category'] . ' ' . $e['title']), 'cultural') || str_contains(strtolower($e['title']), 'music')));
        } else {
            // Sort by popularity + rating
            $filtered = $pool;
            usort($filtered, fn($a, $b) => ((int)$b['reg_count'] + (float)($b['avg_rating'] ?? 0) * 5) <=> ((int)$a['reg_count'] + (float)($a['avg_rating'] ?? 0) * 5));
        }
        $picks = array_slice($filtered ?: $pool, 0, 4);
        $lines = ["Top recommended events for you:"];
        foreach ($picks as $ev) {
            $ratingStr = $ev['review_count'] > 0 ? (" • " . round((float)$ev['avg_rating'], 1) . "★") : "";
            $lines[] = "• " . $ev['title'] . " (" . $ev['club_name'] . ") — " . format_currency($ev['fee']) . " | " . format_date($ev['date']) . $ratingStr;
            $links[] = ['label' => '📅 ' . $ev['title'], 'url' => 'event.php?id=' . $ev['id']];
        }
        return ['reply' => implode("\n", $lines), 'links' => array_slice($links, 0, 3), 'suggestions' => ['Free events', 'Active clubs', 'My tickets']];
    }

    // Standalone topic knowledge query (e.g., "what is prompt injection?", "explain hackathon")
    $topicOnly = answer_topic_knowledge($query, $activeEvent);
    if ($topicOnly && preg_match('/\b(explain|what is|define|basics|tips|prompt injection|intrusion detection|golden hour|monochrome|hackathon|3v3)\b/', $q)) {
        $evMatch = find_matching_event($query, $events, $activeEvent, $history);
        if ($evMatch) {
            $links[] = ['label' => '📅 ' . $evMatch['title'], 'url' => 'event.php?id=' . $evMatch['id']];
        }
        return ['reply' => $topicOnly, 'links' => $links, 'suggestions' => ['Upcoming events', 'What should I prepare?', 'Free events']];
    }

    // Specific Club match (prioritize when user asks about a club by name without asking for an event)
    $mentionsClubWord = (bool)preg_match('/\b(club|clubs|society|societies|chapter)\b/', $q);
    $mentionsEventWord = (bool)preg_match('/\b(event|events|workshop|bootcamp|hackathon|walk|tournament|festival)\b/', $q);
    $matchedClub = find_matching_club($query, $clubs, $activeClub, $history);
    if ($matchedClub && $mentionsClubWord && !$mentionsEventWord && !preg_match('/\b(all clubs|active clubs|list clubs)\b/', $q)) {
        $reply = $matchedClub['name'] . " [" . $matchedClub['category'] . "]\n"
            . "• Mission: " . ($matchedClub['description'] ?: 'Active student society.') . "\n"
            . "• History: " . ($matchedClub['history'] ?: 'Engaged in regular workshops and campus events.') . "\n"
            . "• Club Head: " . ($matchedClub['head_name'] ?: 'Assigned Lead') . "\n"
            . "• Stats: " . $matchedClub['follower_count'] . " follower(s) • " . $matchedClub['total_events'] . " total event(s)";
        return [
            'reply' => $reply,
            'links' => [['label' => '🏛️ Open ' . $matchedClub['name'], 'url' => 'club.php?id=' . $matchedClub['id']]],
            'suggestions' => ['Upcoming events', 'Free events', 'My tickets']
        ];
    }

    // Specific Event match (direct or from page context / conversation memory)
    $matchedEv = find_matching_event($query, $events, $activeEvent, $history);
    if ($matchedEv && !preg_match('/\b(all events|upcoming events|free events|list events|active clubs|my ticket|my tickets)\b/', $q)) {
        return build_event_deep_answer($matchedEv, $query, $inquiriesByEvent, $reviewsByEvent);
    }

    // Fallback Club match
    if ($matchedClub && !preg_match('/\b(all clubs|active clubs|list clubs)\b/', $q)) {
        $reply = $matchedClub['name'] . " [" . $matchedClub['category'] . "]\n"
            . "• Mission: " . ($matchedClub['description'] ?: 'Active student society.') . "\n"
            . "• History: " . ($matchedClub['history'] ?: 'Engaged in regular workshops and campus events.') . "\n"
            . "• Club Head: " . ($matchedClub['head_name'] ?: 'Assigned Lead') . "\n"
            . "• Stats: " . $matchedClub['follower_count'] . " follower(s) • " . $matchedClub['total_events'] . " total event(s)";
        return [
            'reply' => $reply,
            'links' => [['label' => '🏛️ Open ' . $matchedClub['name'], 'url' => 'club.php?id=' . $matchedClub['id']]],
            'suggestions' => ['Upcoming events', 'Free events', 'My tickets']
        ];
    }

    // User's own tickets / registrations
    if (preg_match('/\b(my ticket|my tickets|my pass|my registration|my booking|qr pass|booked)\b/', $q)) {
        if (!$user) {
            return [
                'reply' => 'Please sign in first to view your booked event tickets and QR passes.',
                'links' => [],
                'suggestions' => ['Upcoming events', 'Free events', 'How to register']
            ];
        }
        if (!$myTickets) {
            return [
                'reply' => 'You do not have any active event registrations yet. Browse upcoming events to reserve a seat and get an instant QR pass!',
                'links' => [['label' => 'Discover Events', 'url' => 'index.php#events']],
                'suggestions' => ['Recommend an event', 'Free events']
            ];
        }
        $lines = ["You have " . count($myTickets) . " active ticket(s):"];
        foreach (array_slice($myTickets, 0, 5) as $t) {
            $status = ((int)$t['attendance'] === 1) ? 'Checked-in' : 'Valid Pass';
            $lines[] = "• " . $t['title'] . " — " . format_date($t['date']) . " at " . format_time($t['time']) . " (" . $t['venue'] . ") [" . $status . "]";
            $links[] = ['label' => '🎟️ ' . $t['title'], 'url' => 'ticket.php?token=' . urlencode($t['qr_token'])];
        }
        return ['reply' => implode("\n", $lines), 'links' => array_slice($links, 0, 3), 'suggestions' => ['Upcoming events', 'My profile']];
    }

    if (preg_match('/\b(follow|join club|message club|contact organizer|message organizer|ask doubt|gallery|upload photo)\b/', $q)) {
        return [
            'reply' => "Clubs, Following & Messaging:\n"
                . "• Open any club page (club.php) and click '+ Follow for Updates' to receive instant alerts when that club publishes new events.\n"
                . "• Use the 'Contact / Inquiries' tab on a club page or Messages (messages.php) to message Club Heads or Admins directly.\n"
                . "• Club Heads can upload showcase photos in the Photo Gallery tab on their club page.",
            'links' => [['label' => 'Browse Clubs', 'url' => 'index.php#clubs'], ['label' => 'Messages', 'url' => 'messages.php']],
            'suggestions' => ['Active clubs', 'Upcoming events']
        ];
    }

    // How-to / Portal guides (Organizer, Admin, Student)
    if (preg_match('/\b(host|create event|submit event|approval|modify|edit event|organizer|analytics|report|conflict|reminder)\b/', $q)) {
        return [
            'reply' => "Organizer & Admin Portal Guide:\n"
                . "1. Host Event: Dashboard → '+ Host New Event' (supports banner, fee, capacity, deadline, and GPS latitude/longitude).\n"
                . "2. Approval & Conflicts: Admin reviews pending events with automatic venue/date conflict warnings; approving alerts all club followers.\n"
                . "3. Modify & Remind: Click '✏️ Modify' to update event details (auto-notifies attendees on schedule changes) or '📣 Remind' to send announcements.\n"
                . "4. Check-in & Analytics: Verify QR tickets on checkin.php, export CSVs, and view charts in analytics.php.",
            'links' => $user ? [['label' => 'Open Dashboard', 'url' => 'dashboard.php']] : [],
            'suggestions' => ['Upcoming events', 'How does QR check-in work?']
        ];
    }

    if (preg_match('/\b(lose|lost|missing|recover|download|print)\b.*\b(ticket|qr|pass)\b|\b(ticket|qr|pass)\b.*\b(lose|lost|missing|recover|download|print)\b/', $q)) {
        return [
            'reply' => "Recovering or Printing Your QR Ticket:\n"
                . "• Sign in and open Dashboard → 'My Tickets' to view all active passes anytime.\n"
                . "• Click 'View QR Ticket Pass' and use '🖨️ Print / Save PDF' to save a copy.\n"
                . "• Even if you don't have your phone at the gate, organizers can search your name/email on the Check-in Desk and verify you manually.",
            'links' => $user ? [['label' => '🎟️ My Dashboard', 'url' => 'dashboard.php']] : [],
            'suggestions' => ['My tickets', 'Upcoming events']
        ];
    }

    if (preg_match('/\b(qr|check-?in|scan|attendance|cancel|register|book)\b/', $q)) {
        return [
            'reply' => "How Registration, QR Passes & Cancellation Work:\n"
                . "• Open any approved event → click 'Complete Free Registration' or 'Pay & Register' to generate your unique offline QR ticket pass.\n"
                . "• Show the QR code at the venue gate; organizers verify it once on the Check-in Desk (duplicate scans are blocked).\n"
                . "• Need to cancel? Open the event page before check-in and click 'Cancel Registration' to release your seat.",
            'links' => [['label' => 'Browse Events', 'url' => 'index.php#events']],
            'suggestions' => ['My tickets', 'Upcoming events']
        ];
    }

    if (preg_match('/\b(invite|invitation|invitations|rsvp)\b/', $q)) {
        return [
            'reply' => "Event Invitation Management & RSVP:\n"
                . "• Organizers & Admins can open Invitations (invitations.php) to send formal event invites to specific emails, club followers, or all campus students.\n"
                . "• Invited users receive an in-app + email/SMS notification with a unique RSVP link to Accept, Maybe, or Decline.",
            'links' => $user ? [['label' => '📩 Open Invitations', 'url' => 'invitations.php']] : [],
            'suggestions' => ['Upcoming events', 'My tickets']
        ];
    }

    if (preg_match('/\b(notification|preference|profile|password|alert|email)\b/', $q)) {
        return [
            'reply' => "Profile & Notification Controls:\n• Click your name badge in the top navbar to open Profile & Preferences.\n• Edit your name, email, phone, department, or password.\n• Toggle Event Updates, Followed Club Alerts, Reminders, Inquiry Replies, and Email/SMS Digest delivery.",
            'links' => $user ? [['label' => '⚙️ Profile & Preferences', 'url' => 'profile.php'], ['label' => '🔔 Notifications', 'url' => 'notifications.php']] : [],
            'suggestions' => ['Upcoming events', 'Active clubs']
        ];
    }

    // Free events query
    if (preg_match('/\bfree\b/', $q)) {
        $freeEvents = array_values(array_filter($upcoming ?: $events, fn($e) => (float)$e['fee'] <= 0));
        if (!$freeEvents) {
            return [
                'reply' => 'There are currently no free approved events listed.',
                'links' => [['label' => 'All Events', 'url' => 'index.php#events']],
                'suggestions' => ['Upcoming events', 'Active clubs']
            ];
        }
        $lines = ["Here are the free approved events:"];
        foreach (array_slice($freeEvents, 0, 5) as $ev) {
            $left = max(0, (int)$ev['capacity'] - (int)$ev['reg_count']);
            $lines[] = "• " . $ev['title'] . " (" . $ev['club_name'] . ") — " . format_date($ev['date']) . " @ " . $ev['venue'] . " (" . $left . " seats left)";
            $links[] = ['label' => '📅 ' . $ev['title'], 'url' => 'event.php?id=' . $ev['id']];
        }
        return ['reply' => implode("\n", $lines), 'links' => array_slice($links, 0, 3), 'suggestions' => ['Recommend an event', 'My tickets']];
    }

    // Clubs list
    if (preg_match('/\b(club|clubs|society|societies|chapter)\b/', $q)) {
        $lines = ["Active campus clubs (" . count($clubs) . "):"];
        foreach ($clubs as $cl) {
            $lines[] = "• " . $cl['name'] . " [" . $cl['category'] . "] — " . $cl['description'] . " (" . $cl['follower_count'] . " followers)";
            $links[] = ['label' => '🏛️ ' . $cl['name'], 'url' => 'club.php?id=' . $cl['id']];
        }
        return ['reply' => implode("\n", $lines), 'links' => array_slice($links, 0, 3), 'suggestions' => ['Upcoming events', 'Free events']];
    }

    // Upcoming events / general fallback
    $pool = $upcoming ?: $events;
    if ($pool) {
        $lines = ["Here are the events on LocalEvent (ask me about any specific event's topics, preparation, eligibility, venue map, or Q&A!):"];
        foreach (array_slice($pool, 0, 5) as $ev) {
            $lines[] = "• " . $ev['title'] . " (" . $ev['club_name'] . ") — " . format_date($ev['date']) . " @ " . $ev['venue'] . " • " . format_currency($ev['fee']);
            $links[] = ['label' => '📅 ' . $ev['title'], 'url' => 'event.php?id=' . $ev['id']];
        }
        return ['reply' => implode("\n", $lines), 'links' => array_slice($links, 0, 3), 'suggestions' => ['Recommend an event', 'Free events', 'Active clubs', 'My tickets']];
    }

    return [
        'reply' => 'There are no approved events published right now. Check back soon or explore active campus clubs!',
        'links' => [['label' => 'Browse Clubs', 'url' => 'index.php#clubs']],
        'suggestions' => ['Active clubs', 'How to host an event']
    ];
}

// -------------------------------------------------------------
// 6. Gemini API Execution (with Automatic Model Fallback)
// -------------------------------------------------------------
function call_gemini_api($apiKey, $model, $systemInstruction, $contents) {
    $endpoint = "https://generativelanguage.googleapis.com/v1beta/models/" . rawurlencode($model) . ":generateContent?key=" . rawurlencode($apiKey);
    $requestBody = json_encode([
        'systemInstruction' => ['parts' => [['text' => $systemInstruction]]],
        'contents' => $contents,
        'generationConfig' => [
            'temperature' => 0.65,
            'maxOutputTokens' => 1000
        ]
    ]);

    $ch = curl_init($endpoint);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => $requestBody,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_CONNECTTIMEOUT => 5
    ]);
    $response = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($response !== false && $httpCode === 200) {
        $decoded = json_decode($response, true);
        $parts = $decoded['candidates'][0]['content']['parts'] ?? [];
        $chunks = [];
        foreach ($parts as $part) {
            if (empty($part['thought']) && isset($part['text'])) {
                $chunks[] = (string)$part['text'];
            }
        }
        $aiText = trim(implode('', $chunks));
        if ($aiText !== '') {
            return $aiText;
        }
    }
    return null;
}

$apiKey = trim((string)(getenv('GEMINI_API_KEY') ?: get_portal_setting($db, 'gemini_api_key', '')));
$geminiModel = trim((string)get_portal_setting($db, 'gemini_model', 'gemini-3.5-flash-lite'));
if (!preg_match('/^[a-zA-Z0-9._-]+$/', $geminiModel)) {
    $geminiModel = 'gemini-3.5-flash-lite';
}

if ($apiKey !== '' && function_exists('curl_init')) {
    $contextData = [
        'today' => $today,
        'currently_viewing_event' => $activeEvent ? [
            'id' => (int)$activeEvent['id'],
            'title' => $activeEvent['title'],
            'club' => $activeEvent['club_name'],
            'description' => $activeEvent['description'],
            'organizer' => $activeEvent['organizer_name'],
            'date' => $activeEvent['date'],
            'time' => $activeEvent['time'],
            'venue' => $activeEvent['venue'],
            'coordinates' => has_valid_coordinates($activeEvent['latitude'] ?? '', $activeEvent['longitude'] ?? '') ? ($activeEvent['latitude'] . ', ' . $activeEvent['longitude']) : null,
            'venue_facilities' => $activeEvent['venue_facilities'] ?? '',
            'catering_details' => $activeEvent['catering_details'] ?? '',
            'entertainment_details' => $activeEvent['entertainment_details'] ?? '',
            'promo_tagline' => $activeEvent['promo_tagline'] ?? '',
            'fee_inr' => (float)$activeEvent['fee'],
            'seats_remaining' => max(0, (int)$activeEvent['capacity'] - (int)$activeEvent['reg_count']),
            'qa_inquiries' => $inquiriesByEvent[(int)$activeEvent['id']] ?? [],
            'reviews' => $reviewsByEvent[(int)$activeEvent['id']] ?? []
        ] : null,
        'currently_viewing_club' => $activeClub ? [
            'id' => (int)$activeClub['id'],
            'name' => $activeClub['name'],
            'category' => $activeClub['category'],
            'description' => $activeClub['description'],
            'history' => $activeClub['history'],
            'head_name' => $activeClub['head_name']
        ] : null,
        'logged_in_user' => $user ? ['name' => $user['name'], 'role' => $user['role']] : null,
        'my_tickets' => array_map(fn($t) => [
            'title' => $t['title'],
            'date' => $t['date'],
            'time' => $t['time'],
            'venue' => $t['venue'],
            'checked_in' => ((int)$t['attendance'] === 1)
        ], $myTickets),
        'approved_events' => array_map(fn($e) => [
            'id' => (int)$e['id'],
            'title' => $e['title'],
            'description' => $e['description'],
            'club' => $e['club_name'],
            'category' => $e['club_category'],
            'organizer' => $e['organizer_name'],
            'date' => $e['date'],
            'time' => $e['time'],
            'venue' => $e['venue'],
            'coordinates' => has_valid_coordinates($e['latitude'] ?? '', $e['longitude'] ?? '') ? ($e['latitude'] . ', ' . $e['longitude']) : null,
            'venue_facilities' => $e['venue_facilities'] ?? '',
            'catering_details' => $e['catering_details'] ?? '',
            'entertainment_details' => $e['entertainment_details'] ?? '',
            'promo_tagline' => $e['promo_tagline'] ?? '',
            'fee_inr' => (float)$e['fee'],
            'seats_remaining' => max(0, (int)$e['capacity'] - (int)$e['reg_count']),
            'deadline' => $e['registration_deadline'] ?: null,
            'avg_rating' => $e['avg_rating'] ? round((float)$e['avg_rating'], 1) : null,
            'qa_inquiries' => $inquiriesByEvent[(int)$e['id']] ?? [],
            'reviews' => $reviewsByEvent[(int)$e['id']] ?? []
        ], $events),
        'clubs' => array_map(fn($c) => [
            'id' => (int)$c['id'],
            'name' => $c['name'],
            'category' => $c['category'],
            'description' => $c['description'],
            'history' => $c['history'],
            'head_name' => $c['head_name'],
            'followers' => (int)$c['follower_count'],
            'upcoming_events' => (int)$c['upcoming_count']
        ], $clubs)
    ];

    $systemInstruction = "You are LocalEvent AI, an expert campus mentor and event concierge for the LocalEvent Portal. "
        . "You must answer ANY question related to events, clubs, topics covered, student preparation, or campus participation—never refuse a relevant follow-up or educational question just because a detail isn't explicitly written in the short description.\n"
        . "Guidelines:\n"
        . "1. For exact portal data (dates, times, venues, GPS coordinates, fees, seat counts, deadlines, reviews, Q&A, user's tickets), rely strictly on the LIVE PORTAL CONTEXT JSON—never invent fake events, dates, or prices.\n"
        . "2. For any event-related knowledge question (e.g., 'explain prompt injection', 'how to prepare for a hackathon', 'what camera settings for golden hour?', 'what skills will I gain?', 'what should I bring?', 'can beginners attend?'), give a rich, practical, structured answer tailored to that event.\n"
        . "3. If 'currently_viewing_event' is present or the user asks follow-up questions ('it', 'this event', 'who is hosting?'), resolve the pronoun using conversation history or currently_viewing_event.\n"
        . "4. Keep answers clear, well-structured with short bullet points, and actionable.\n\nLIVE PORTAL CONTEXT:\n"
        . json_encode($contextData, JSON_UNESCAPED_UNICODE);

    $contents = [];
    foreach ($history as $h) {
        if (!empty($h['text']) && in_array($h['role'] ?? '', ['user', 'model'], true)) {
            $contents[] = ['role' => $h['role'], 'parts' => [['text' => (string)$h['text']]]];
        }
    }
    $contents[] = ['role' => 'user', 'parts' => [['text' => $userMessage]]];

    $aiText = call_gemini_api($apiKey, $geminiModel, $systemInstruction, $contents);
    if ($aiText === null && $geminiModel !== 'gemini-3.5-flash-lite') {
        $aiText = call_gemini_api($apiKey, 'gemini-3.5-flash-lite', $systemInstruction, $contents);
    }

    if ($aiText !== null) {
        echo json_encode([
            'reply' => $aiText,
            'mode' => 'gemini',
            'links' => build_contextual_links($userMessage, $events, $clubs, $myTickets, $user, $activeEvent, $history),
            'suggestions' => $activeEvent
                ? ['What should I prepare?', 'Eligibility & certificates', 'Reviews & Q&A', 'Venue & map']
                : ['Recommend an event', 'Upcoming events', 'Free events', 'My tickets']
        ]);
        exit;
    }
}

// -------------------------------------------------------------
// 7. Local Assistant Fallback Response
// -------------------------------------------------------------
$local = local_chatbot_reply($userMessage, $events, $clubs, $myTickets, $user, $today, $activeEvent, $activeClub, $history, $inquiriesByEvent, $reviewsByEvent);
echo json_encode([
    'reply' => $local['reply'],
    'mode' => 'local_fallback',
    'links' => $local['links'],
    'suggestions' => $local['suggestions']
]);
