<?php
/**
 * LocalEvent Portal - Database Connection (MySQL / SQLite Dual Driver) & Schema Migrations
 */

// Load .env variables into getenv() / $_ENV without overwriting existing OS/container env vars
$envFile = __DIR__ . '/../.env';
if (is_file($envFile) && is_readable($envFile)) {
    $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }
        [$k, $v] = explode('=', $line, 2);
        $k = trim($k);
        $v = trim($v, " \t\n\r\0\x0B\"'");
        if ($k !== '' && getenv($k) === false) {
            putenv("$k=$v");
            $_ENV[$k] = $v;
        }
    }
}

/**
 * Helper: Return active PDO driver ('mysql' or 'sqlite')
 */
function db_driver(PDO $db): string {
    return (string)$db->getAttribute(PDO::ATTR_DRIVER_NAME);
}

/**
 * Cross-DB helper: Upsert a key/value setting into portal_settings
 */
function db_upsert_portal_setting(PDO $db, string $key, string $value): void {
    if (db_driver($db) === 'mysql') {
        $stmt = $db->prepare("
            INSERT INTO portal_settings (setting_key, setting_value, updated_at)
            VALUES (?, ?, CURRENT_TIMESTAMP)
            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = CURRENT_TIMESTAMP
        ");
    } else {
        $stmt = $db->prepare("
            INSERT INTO portal_settings (setting_key, setting_value, updated_at)
            VALUES (?, ?, CURRENT_TIMESTAMP)
            ON CONFLICT(setting_key) DO UPDATE SET setting_value = excluded.setting_value, updated_at = CURRENT_TIMESTAMP
        ");
    }
    $stmt->execute([$key, $value]);
}

/**
 * Cross-DB helper: Record or update failed login attempt rate-limit counter
 */
function db_record_login_failure(PDO $db, string $email, string $clientIp, int $newFailed, ?string $lockedUntil): void {
    if (db_driver($db) === 'mysql') {
        $stmt = $db->prepare("
            INSERT INTO login_attempts (email, ip_address, failed_count, locked_until, updated_at)
            VALUES (?, ?, ?, ?, CURRENT_TIMESTAMP)
            ON DUPLICATE KEY UPDATE
                failed_count = VALUES(failed_count),
                locked_until = VALUES(locked_until),
                updated_at = CURRENT_TIMESTAMP
        ");
    } else {
        $stmt = $db->prepare("
            INSERT INTO login_attempts (email, ip_address, failed_count, locked_until, updated_at)
            VALUES (?, ?, ?, ?, CURRENT_TIMESTAMP)
            ON CONFLICT(email, ip_address) DO UPDATE SET
                failed_count = excluded.failed_count,
                locked_until = excluded.locked_until,
                updated_at = CURRENT_TIMESTAMP
        ");
    }
    $stmt->execute([$email, $clientIp, $newFailed, $lockedUntil]);
}

/**
 * Cross-DB helper: Insert row ignoring duplicate-key conflicts
 */
function db_insert_ignore(PDO $db, string $table, array $columns, array $values): void {
    $allowedTables = ['club_followers', 'event_waitlist'];
    if (!in_array($table, $allowedTables, true)) {
        throw new InvalidArgumentException('Unsupported table for insert_ignore');
    }
    $colList = implode(', ', array_map(fn($c) => preg_replace('/[^a-zA-Z0-9_]/', '', $c), $columns));
    $placeholders = implode(', ', array_fill(0, count($columns), '?'));
    $prefix = db_driver($db) === 'mysql' ? 'INSERT IGNORE INTO' : 'INSERT OR IGNORE INTO';
    $stmt = $db->prepare("$prefix $table ($colList) VALUES ($placeholders)");
    $stmt->execute($values);
}

// Resolve database connection (supports Railway/Render MYSQL_URL, DB_DRIVER=mysql, or local SQLite 3)
$mysqlUrl = getenv('MYSQL_URL') ?: (getenv('DATABASE_URL') ?: (getenv('DB_URL') ?: ''));
$driverEnv = strtolower(trim((string)(getenv('DB_DRIVER') ?: '')));

$dbHost = getenv('MYSQLHOST') ?: (getenv('DB_HOST') ?: '');
$dbPort = getenv('MYSQLPORT') ?: (getenv('DB_PORT') ?: '3306');
$dbName = getenv('MYSQLDATABASE') ?: (getenv('DB_NAME') ?: 'localevent');
$dbUser = getenv('MYSQLUSER') ?: (getenv('DB_USER') ?: 'root');
$dbPass = getenv('MYSQLPASSWORD') !== false ? getenv('MYSQLPASSWORD') : (getenv('DB_PASS') !== false ? getenv('DB_PASS') : '');

if ($mysqlUrl !== '' && str_starts_with(strtolower($mysqlUrl), 'mysql://')) {
    $parts = parse_url($mysqlUrl);
    if (is_array($parts)) {
        $driverEnv = 'mysql';
        $dbHost = $parts['host'] ?? $dbHost;
        $dbPort = (string)($parts['port'] ?? $dbPort);
        $dbUser = isset($parts['user']) ? urldecode($parts['user']) : $dbUser;
        $dbPass = isset($parts['pass']) ? urldecode($parts['pass']) : $dbPass;
        $dbName = isset($parts['path']) ? ltrim($parts['path'], '/') : $dbName;
    }
}

$useMysql = ($driverEnv === 'mysql') || ($driverEnv === '' && $dbHost !== '');
$db_file = __DIR__ . '/../event_portal.sqlite';

try {
    if ($useMysql) {
        if ($dbHost === '') {
            $dbHost = '127.0.0.1';
        }
        $dsn = "mysql:host={$dbHost};port={$dbPort};dbname={$dbName};charset=utf8mb4";
        $db = new PDO($dsn, $dbUser, $dbPass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false
        ]);
        $db->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
    } else {
        $db = new PDO('sqlite:' . $db_file);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $db->exec("PRAGMA foreign_keys = ON;");
        $db->exec("PRAGMA busy_timeout = 5000;");
        $db->exec("PRAGMA journal_mode = WAL;");
    }

    $schemaVersion = 'v15_pro';
    $needsSchemaSync = true;
    try {
        $verStmt = $db->prepare("SELECT setting_value FROM portal_settings WHERE setting_key = 'schema_version'");
        if ($verStmt && $verStmt->execute() && $verStmt->fetchColumn() === $schemaVersion) {
            $needsSchemaSync = false;
        }
    } catch (Exception $e) {
        $needsSchemaSync = true;
    }

    if ($needsSchemaSync) {
        if ($useMysql) {
            // MySQL 8 / MariaDB InnoDB Schema (supports thousands of concurrent college users)
            $mysqlTables = [
                "CREATE TABLE IF NOT EXISTS users (
                    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    name VARCHAR(191) NOT NULL,
                    email VARCHAR(191) NOT NULL UNIQUE,
                    phone VARCHAR(40) DEFAULT '',
                    department VARCHAR(120) DEFAULT '',
                    password VARCHAR(255) NOT NULL,
                    role VARCHAR(32) DEFAULT 'user',
                    avatar VARCHAR(255) DEFAULT '',
                    college_id_image VARCHAR(255) DEFAULT '',
                    approval_status VARCHAR(32) DEFAULT 'approved',
                    rejection_reason TEXT NULL,
                    notify_events TINYINT(1) DEFAULT 1,
                    notify_clubs TINYINT(1) DEFAULT 1,
                    notify_inquiries TINYINT(1) DEFAULT 1,
                    notify_reminders TINYINT(1) DEFAULT 1,
                    email_alerts TINYINT(1) DEFAULT 1,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    KEY idx_users_role_approval (role, approval_status)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

                "CREATE TABLE IF NOT EXISTS clubs (
                    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    name VARCHAR(191) NOT NULL,
                    description TEXT NULL,
                    history TEXT NULL,
                    category VARCHAR(80) DEFAULT 'General',
                    image VARCHAR(255) DEFAULT '',
                    dashboard_banner VARCHAR(255) DEFAULT '',
                    created_by INT NULL,
                    status VARCHAR(32) DEFAULT 'approved',
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    KEY idx_clubs_created_by (created_by),
                    KEY idx_clubs_status (status)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

                "CREATE TABLE IF NOT EXISTS club_photos (
                    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    club_id INT NOT NULL,
                    image VARCHAR(255) NOT NULL,
                    caption VARCHAR(255) DEFAULT '',
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    KEY idx_club_photos_club (club_id),
                    FOREIGN KEY (club_id) REFERENCES clubs(id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

                "CREATE TABLE IF NOT EXISTS club_followers (
                    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    club_id INT NOT NULL,
                    user_id INT NOT NULL,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    UNIQUE KEY uniq_club_follower (club_id, user_id),
                    FOREIGN KEY (club_id) REFERENCES clubs(id) ON DELETE CASCADE,
                    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

                "CREATE TABLE IF NOT EXISTS events (
                    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    club_id INT NOT NULL,
                    title VARCHAR(255) NOT NULL,
                    description TEXT NULL,
                    date VARCHAR(32) NOT NULL,
                    time VARCHAR(32) NOT NULL,
                    venue VARCHAR(255) NOT NULL,
                    latitude VARCHAR(40) DEFAULT '',
                    longitude VARCHAR(40) DEFAULT '',
                    fee DECIMAL(10,2) DEFAULT 0.00,
                    capacity INT DEFAULT 100,
                    registration_deadline VARCHAR(32) DEFAULT '',
                    banner_image VARCHAR(255) DEFAULT '',
                    venue_facilities TEXT NULL,
                    catering_details TEXT NULL,
                    entertainment_details TEXT NULL,
                    promo_tagline VARCHAR(255) DEFAULT '',
                    payment_qr_image VARCHAR(255) DEFAULT '',
                    payment_upi_id VARCHAR(191) DEFAULT '',
                    status VARCHAR(32) DEFAULT 'pending',
                    rejection_reason TEXT NULL,
                    updated_at DATETIME DEFAULT NULL,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    KEY idx_events_status_date (status, date),
                    KEY idx_events_club_status (club_id, status),
                    FOREIGN KEY (club_id) REFERENCES clubs(id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

                "CREATE TABLE IF NOT EXISTS registrations (
                    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    event_id INT NOT NULL,
                    user_id INT NOT NULL,
                    amount DECIMAL(10,2) DEFAULT 0.00,
                    payment_status VARCHAR(64) DEFAULT 'free',
                    payment_method VARCHAR(64) DEFAULT '',
                    attendee_phone VARCHAR(40) DEFAULT '',
                    transaction_id VARCHAR(191) DEFAULT NULL,
                    razorpay_order_id VARCHAR(191) DEFAULT '',
                    razorpay_payment_id VARCHAR(191) DEFAULT '',
                    razorpay_signature VARCHAR(255) DEFAULT '',
                    qr_token VARCHAR(191) NOT NULL UNIQUE,
                    status VARCHAR(32) DEFAULT 'confirmed',
                    attendance TINYINT(1) DEFAULT 0,
                    attended_at DATETIME DEFAULT NULL,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    KEY idx_reg_event_status (event_id, status),
                    KEY idx_reg_user_status (user_id, status),
                    FOREIGN KEY (event_id) REFERENCES events(id) ON DELETE CASCADE,
                    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

                "CREATE TABLE IF NOT EXISTS feedback (
                    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    event_id INT NOT NULL,
                    user_id INT NOT NULL,
                    rating INT NOT NULL CHECK (rating >= 1 AND rating <= 5),
                    comment TEXT NULL,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    KEY idx_feedback_event (event_id),
                    FOREIGN KEY (event_id) REFERENCES events(id) ON DELETE CASCADE,
                    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

                "CREATE TABLE IF NOT EXISTS notifications (
                    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    user_id INT NOT NULL,
                    title VARCHAR(255) NOT NULL,
                    message TEXT NOT NULL,
                    link VARCHAR(500) DEFAULT '',
                    channel VARCHAR(32) DEFAULT 'in_app',
                    is_read TINYINT(1) DEFAULT 0,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    KEY idx_notif_user_read (user_id, is_read),
                    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

                "CREATE TABLE IF NOT EXISTS event_inquiries (
                    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    event_id INT NOT NULL,
                    club_id INT NOT NULL,
                    user_id INT NOT NULL,
                    question TEXT NOT NULL,
                    answer TEXT NULL,
                    answered_by INT DEFAULT NULL,
                    status VARCHAR(32) DEFAULT 'open',
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    answered_at DATETIME DEFAULT NULL,
                    KEY idx_inq_event (event_id),
                    FOREIGN KEY (event_id) REFERENCES events(id) ON DELETE CASCADE,
                    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

                "CREATE TABLE IF NOT EXISTS messages (
                    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    sender_id INT NOT NULL,
                    receiver_id INT NOT NULL,
                    club_id INT DEFAULT NULL,
                    type VARCHAR(48) DEFAULT 'direct',
                    subject VARCHAR(255) DEFAULT '',
                    message TEXT NOT NULL,
                    is_read TINYINT(1) DEFAULT 0,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    KEY idx_msg_receiver_read (receiver_id, is_read),
                    FOREIGN KEY (sender_id) REFERENCES users(id) ON DELETE CASCADE,
                    FOREIGN KEY (receiver_id) REFERENCES users(id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

                "CREATE TABLE IF NOT EXISTS portal_settings (
                    setting_key VARCHAR(120) NOT NULL PRIMARY KEY,
                    setting_value TEXT NULL,
                    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

                "CREATE TABLE IF NOT EXISTS email_verifications (
                    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    email VARCHAR(191) NOT NULL,
                    code_hash VARCHAR(255) NOT NULL,
                    expires_at DATETIME NOT NULL,
                    verified TINYINT(1) DEFAULT 0,
                    attempts INT DEFAULT 0,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    KEY idx_ev_email (email)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

                "CREATE TABLE IF NOT EXISTS password_resets (
                    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    user_id INT NOT NULL,
                    email VARCHAR(191) NOT NULL,
                    token_hash VARCHAR(191) NOT NULL UNIQUE,
                    expires_at DATETIME NOT NULL,
                    used TINYINT(1) DEFAULT 0,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

                "CREATE TABLE IF NOT EXISTS event_invitations (
                    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    event_id INT NOT NULL,
                    sender_id INT NOT NULL,
                    recipient_user_id INT DEFAULT NULL,
                    recipient_email VARCHAR(191) NOT NULL,
                    invite_token VARCHAR(191) NOT NULL UNIQUE,
                    personal_note TEXT NULL,
                    rsvp_status VARCHAR(32) DEFAULT 'pending',
                    responded_at DATETIME DEFAULT NULL,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    KEY idx_inv_recipient (recipient_user_id, recipient_email),
                    FOREIGN KEY (event_id) REFERENCES events(id) ON DELETE CASCADE,
                    FOREIGN KEY (sender_id) REFERENCES users(id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

                "CREATE TABLE IF NOT EXISTS notification_logs (
                    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    user_id INT NOT NULL,
                    recipient_email VARCHAR(191) DEFAULT '',
                    recipient_phone VARCHAR(40) DEFAULT '',
                    delivery_type VARCHAR(24) DEFAULT 'email',
                    subject VARCHAR(255) NOT NULL,
                    body TEXT NOT NULL,
                    status VARCHAR(64) DEFAULT 'dispatched_demo',
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

                "CREATE TABLE IF NOT EXISTS payment_orders (
                    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    event_id INT NOT NULL,
                    user_id INT NOT NULL,
                    razorpay_order_id VARCHAR(191) NOT NULL UNIQUE,
                    razorpay_payment_id VARCHAR(191) DEFAULT '',
                    amount DECIMAL(10,2) NOT NULL,
                    attendee_phone VARCHAR(40) DEFAULT '',
                    status VARCHAR(32) DEFAULT 'created',
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY (event_id) REFERENCES events(id) ON DELETE CASCADE,
                    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

                "CREATE TABLE IF NOT EXISTS event_waitlist (
                    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    event_id INT NOT NULL,
                    user_id INT NOT NULL,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    UNIQUE KEY uniq_waitlist (event_id, user_id),
                    FOREIGN KEY (event_id) REFERENCES events(id) ON DELETE CASCADE,
                    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

                "CREATE TABLE IF NOT EXISTS login_attempts (
                    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    email VARCHAR(191) NOT NULL,
                    ip_address VARCHAR(64) NOT NULL,
                    failed_count INT DEFAULT 0,
                    locked_until DATETIME DEFAULT NULL,
                    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    UNIQUE KEY uniq_login_attempt (email, ip_address)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            ];
            foreach ($mysqlTables as $ddl) {
                $db->exec($ddl);
            }
        } else {
            // SQLite 3 Schema
            $db->exec("
                CREATE TABLE IF NOT EXISTS users (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    name TEXT NOT NULL,
                    email TEXT UNIQUE NOT NULL,
                    phone TEXT DEFAULT '',
                    department TEXT DEFAULT '',
                    password TEXT NOT NULL,
                    role TEXT DEFAULT 'user',
                    avatar TEXT DEFAULT '',
                    college_id_image TEXT DEFAULT '',
                    approval_status TEXT DEFAULT 'approved',
                    rejection_reason TEXT DEFAULT '',
                    notify_events INTEGER DEFAULT 1,
                    notify_clubs INTEGER DEFAULT 1,
                    notify_inquiries INTEGER DEFAULT 1,
                    notify_reminders INTEGER DEFAULT 1,
                    email_alerts INTEGER DEFAULT 1,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
                );

                CREATE TABLE IF NOT EXISTS clubs (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    name TEXT NOT NULL,
                    description TEXT,
                    history TEXT DEFAULT '',
                    category TEXT DEFAULT 'General',
                    image TEXT DEFAULT '',
                    dashboard_banner TEXT DEFAULT '',
                    created_by INTEGER,
                    status TEXT DEFAULT 'approved',
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
                );

                CREATE TABLE IF NOT EXISTS club_photos (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    club_id INTEGER NOT NULL,
                    image TEXT NOT NULL,
                    caption TEXT DEFAULT '',
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY (club_id) REFERENCES clubs(id) ON DELETE CASCADE
                );

                CREATE TABLE IF NOT EXISTS club_followers (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    club_id INTEGER NOT NULL,
                    user_id INTEGER NOT NULL,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    UNIQUE(club_id, user_id),
                    FOREIGN KEY (club_id) REFERENCES clubs(id) ON DELETE CASCADE,
                    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
                );

                CREATE TABLE IF NOT EXISTS events (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    club_id INTEGER NOT NULL,
                    title TEXT NOT NULL,
                    description TEXT,
                    date TEXT NOT NULL,
                    time TEXT NOT NULL,
                    venue TEXT NOT NULL,
                    latitude TEXT DEFAULT '',
                    longitude TEXT DEFAULT '',
                    fee REAL DEFAULT 0,
                    capacity INTEGER DEFAULT 100,
                    registration_deadline TEXT DEFAULT '',
                    banner_image TEXT DEFAULT '',
                    venue_facilities TEXT DEFAULT '',
                    catering_details TEXT DEFAULT '',
                    entertainment_details TEXT DEFAULT '',
                    promo_tagline TEXT DEFAULT '',
                    payment_qr_image TEXT DEFAULT '',
                    payment_upi_id TEXT DEFAULT '',
                    status TEXT DEFAULT 'pending',
                    rejection_reason TEXT DEFAULT '',
                    updated_at DATETIME DEFAULT NULL,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY (club_id) REFERENCES clubs(id) ON DELETE CASCADE
                );

                CREATE TABLE IF NOT EXISTS registrations (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    event_id INTEGER NOT NULL,
                    user_id INTEGER NOT NULL,
                    amount REAL DEFAULT 0,
                    payment_status TEXT DEFAULT 'free',
                    payment_method TEXT DEFAULT '',
                    attendee_phone TEXT DEFAULT '',
                    transaction_id TEXT,
                    razorpay_order_id TEXT DEFAULT '',
                    razorpay_payment_id TEXT DEFAULT '',
                    razorpay_signature TEXT DEFAULT '',
                    qr_token TEXT UNIQUE NOT NULL,
                    status TEXT DEFAULT 'confirmed',
                    attendance INTEGER DEFAULT 0,
                    attended_at DATETIME DEFAULT NULL,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY (event_id) REFERENCES events(id) ON DELETE CASCADE,
                    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
                );

                CREATE TABLE IF NOT EXISTS feedback (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    event_id INTEGER NOT NULL,
                    user_id INTEGER NOT NULL,
                    rating INTEGER NOT NULL CHECK (rating >= 1 AND rating <= 5),
                    comment TEXT,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY (event_id) REFERENCES events(id) ON DELETE CASCADE,
                    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
                );

                CREATE TABLE IF NOT EXISTS notifications (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    user_id INTEGER NOT NULL,
                    title TEXT NOT NULL,
                    message TEXT NOT NULL,
                    link TEXT DEFAULT '',
                    channel TEXT DEFAULT 'in_app',
                    is_read INTEGER DEFAULT 0,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
                );

                CREATE TABLE IF NOT EXISTS event_inquiries (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    event_id INTEGER NOT NULL,
                    club_id INTEGER NOT NULL,
                    user_id INTEGER NOT NULL,
                    question TEXT NOT NULL,
                    answer TEXT DEFAULT NULL,
                    answered_by INTEGER DEFAULT NULL,
                    status TEXT DEFAULT 'open',
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    answered_at DATETIME DEFAULT NULL,
                    FOREIGN KEY (event_id) REFERENCES events(id) ON DELETE CASCADE,
                    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
                );

                CREATE TABLE IF NOT EXISTS messages (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    sender_id INTEGER NOT NULL,
                    receiver_id INTEGER NOT NULL,
                    club_id INTEGER DEFAULT NULL,
                    type TEXT DEFAULT 'direct',
                    subject TEXT DEFAULT '',
                    message TEXT NOT NULL,
                    is_read INTEGER DEFAULT 0,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY (sender_id) REFERENCES users(id) ON DELETE CASCADE,
                    FOREIGN KEY (receiver_id) REFERENCES users(id) ON DELETE CASCADE
                );

                CREATE TABLE IF NOT EXISTS portal_settings (
                    setting_key TEXT PRIMARY KEY,
                    setting_value TEXT DEFAULT '',
                    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
                );

                CREATE TABLE IF NOT EXISTS email_verifications (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    email TEXT NOT NULL,
                    code_hash TEXT NOT NULL,
                    expires_at DATETIME NOT NULL,
                    verified INTEGER DEFAULT 0,
                    attempts INTEGER DEFAULT 0,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
                );

                CREATE TABLE IF NOT EXISTS password_resets (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    user_id INTEGER NOT NULL,
                    email TEXT NOT NULL,
                    token_hash TEXT UNIQUE NOT NULL,
                    expires_at DATETIME NOT NULL,
                    used INTEGER DEFAULT 0,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
                );

                CREATE TABLE IF NOT EXISTS event_invitations (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    event_id INTEGER NOT NULL,
                    sender_id INTEGER NOT NULL,
                    recipient_user_id INTEGER DEFAULT NULL,
                    recipient_email TEXT NOT NULL,
                    invite_token TEXT UNIQUE NOT NULL,
                    personal_note TEXT DEFAULT '',
                    rsvp_status TEXT DEFAULT 'pending',
                    responded_at DATETIME DEFAULT NULL,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY (event_id) REFERENCES events(id) ON DELETE CASCADE,
                    FOREIGN KEY (sender_id) REFERENCES users(id) ON DELETE CASCADE
                );

                CREATE TABLE IF NOT EXISTS notification_logs (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    user_id INTEGER NOT NULL,
                    recipient_email TEXT DEFAULT '',
                    recipient_phone TEXT DEFAULT '',
                    delivery_type TEXT DEFAULT 'email',
                    subject TEXT NOT NULL,
                    body TEXT NOT NULL,
                    status TEXT DEFAULT 'dispatched_demo',
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
                );

                CREATE TABLE IF NOT EXISTS payment_orders (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    event_id INTEGER NOT NULL,
                    user_id INTEGER NOT NULL,
                    razorpay_order_id TEXT UNIQUE NOT NULL,
                    razorpay_payment_id TEXT DEFAULT '',
                    amount REAL NOT NULL,
                    attendee_phone TEXT DEFAULT '',
                    status TEXT DEFAULT 'created',
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY (event_id) REFERENCES events(id) ON DELETE CASCADE,
                    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
                );

                CREATE TABLE IF NOT EXISTS event_waitlist (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    event_id INTEGER NOT NULL,
                    user_id INTEGER NOT NULL,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    UNIQUE (event_id, user_id),
                    FOREIGN KEY (event_id) REFERENCES events(id) ON DELETE CASCADE,
                    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
                );

                CREATE TABLE IF NOT EXISTS login_attempts (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    email TEXT NOT NULL,
                    ip_address TEXT NOT NULL,
                    failed_count INTEGER DEFAULT 0,
                    locked_until DATETIME DEFAULT NULL,
                    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    UNIQUE (email, ip_address)
                );

                CREATE INDEX IF NOT EXISTS idx_events_status_date ON events (status, date);
                CREATE INDEX IF NOT EXISTS idx_events_club_status ON events (club_id, status);
                CREATE INDEX IF NOT EXISTS idx_reg_event_status ON registrations (event_id, status);
                CREATE INDEX IF NOT EXISTS idx_reg_user_status ON registrations (user_id, status);
                CREATE INDEX IF NOT EXISTS idx_users_role_approval ON users (role, approval_status);
                CREATE INDEX IF NOT EXISTS idx_notif_user_read ON notifications (user_id, is_read);
                CREATE INDEX IF NOT EXISTS idx_msg_receiver_read ON messages (receiver_id, is_read);
                CREATE INDEX IF NOT EXISTS idx_ev_email ON email_verifications (email);
            ");

            // Dynamic Column Migrations for legacy SQLite databases
            $migrations = [
                'users' => [
                    'phone TEXT DEFAULT \'\'',
                    'department TEXT DEFAULT \'\'',
                    'notify_events INTEGER DEFAULT 1',
                    'notify_clubs INTEGER DEFAULT 1',
                    'notify_inquiries INTEGER DEFAULT 1',
                    'notify_reminders INTEGER DEFAULT 1',
                    'email_alerts INTEGER DEFAULT 1',
                    'college_id_image TEXT DEFAULT \'\'',
                    'approval_status TEXT DEFAULT \'approved\'',
                    'rejection_reason TEXT DEFAULT \'\''
                ],
                'clubs' => [
                    'history TEXT DEFAULT \'\'',
                    'dashboard_banner TEXT DEFAULT \'\''
                ],
                'events' => [
                    'rejection_reason TEXT DEFAULT \'\'',
                    'latitude TEXT DEFAULT \'\'',
                    'longitude TEXT DEFAULT \'\'',
                    'registration_deadline TEXT DEFAULT \'\'',
                    'updated_at DATETIME DEFAULT NULL',
                    'venue_facilities TEXT DEFAULT \'\'',
                    'catering_details TEXT DEFAULT \'\'',
                    'entertainment_details TEXT DEFAULT \'\'',
                    'promo_tagline TEXT DEFAULT \'\'',
                    'payment_qr_image TEXT DEFAULT \'\'',
                    'payment_upi_id TEXT DEFAULT \'\''
                ],
                'registrations' => [
                    'payment_method TEXT DEFAULT \'\'',
                    'attendee_phone TEXT DEFAULT \'\'',
                    'status TEXT DEFAULT \'confirmed\'',
                    'razorpay_order_id TEXT DEFAULT \'\'',
                    'razorpay_payment_id TEXT DEFAULT \'\'',
                    'razorpay_signature TEXT DEFAULT \'\''
                ],
                'notifications' => [
                    'channel TEXT DEFAULT \'in_app\''
                ]
            ];

            foreach ($migrations as $table => $columns) {
                $existing = [];
                $res = $db->query("PRAGMA table_info($table)");
                while ($r = $res->fetch()) {
                    $existing[] = strtolower($r['name']);
                }
                foreach ($columns as $col_def) {
                    $col_name = strtolower(explode(' ', trim($col_def))[0]);
                    if (!in_array($col_name, $existing, true)) {
                        try {
                            $db->exec("ALTER TABLE $table ADD COLUMN $col_def");
                        } catch (Exception $e) {}
                    }
                }
            }
        }

        // Bootstrap Admin account on fresh databases
        $adminCount = (int)$db->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn();
        if ($adminCount === 0) {
            $db->prepare("
                INSERT INTO users (name, email, phone, department, password, role, approval_status)
                VALUES (?, ?, ?, ?, ?, 'admin', 'approved')
            ")->execute([
                'Admin Officer',
                'admin@localportal.test',
                '9999999999',
                'Administration',
                password_hash('admin123', PASSWORD_DEFAULT)
            ]);
        }

        // Bootstrap Club Heads & Clubs if missing
        $organizerCount = (int)$db->query("SELECT COUNT(*) FROM users WHERE role = 'organizer'")->fetchColumn();
        if ($organizerCount === 0) {
            $heads = [
                ['name' => 'Dr. K. Sharma (Tech Lead)', 'email' => 'techhead@localportal.test', 'password' => 'tech123', 'dept' => 'CSE'],
                ['name' => 'Maya Sen (Photo Lead)', 'email' => 'photohead@localportal.test', 'password' => 'photo123', 'dept' => 'Media'],
                ['name' => 'Coach Vikram (Sports Lead)', 'email' => 'sportshead@localportal.test', 'password' => 'sports123', 'dept' => 'Sports'],
                ['name' => 'Ananya Rao (Cultural Lead)', 'email' => 'artshead@localportal.test', 'password' => 'arts123', 'dept' => 'Cultural']
            ];
            foreach ($heads as $h) {
                $check = $db->prepare("SELECT id FROM users WHERE email = ?");
                $check->execute([$h['email']]);
                if (!$check->fetch()) {
                    $db->prepare("
                        INSERT INTO users (name, email, department, password, role, approval_status)
                        VALUES (?, ?, ?, ?, 'organizer', 'approved')
                    ")->execute([$h['name'], $h['email'], $h['dept'], password_hash($h['password'], PASSWORD_DEFAULT)]);
                }
            }
        }

        $getUid = function (string $email) use ($db): int {
            $st = $db->prepare("SELECT id FROM users WHERE email = ? LIMIT 1");
            $st->execute([$email]);
            return (int)$st->fetchColumn();
        };

        $techId = $getUid('techhead@localportal.test');
        $photoId = $getUid('photohead@localportal.test');
        $sportsId = $getUid('sportshead@localportal.test');
        $artsId = $getUid('artshead@localportal.test');

        $clubCount = (int)$db->query("SELECT COUNT(*) FROM clubs")->fetchColumn();
        if ($clubCount === 0) {
            $seedClubs = [
                [
                    'name' => 'Tech Innovators Club',
                    'cat' => 'Technology',
                    'desc' => 'Building software, robotics, and cybersecurity solutions through workshops and hackathons.',
                    'hist' => 'Founded in 2021 by student engineers, the Tech Innovators Club has organized 15+ hackathons, robotic showcases, and secure cloud labs. Winner of the Best University Innovation Chapter 2025.',
                    'head' => $techId ?: null
                ],
                [
                    'name' => 'Creative Photography Guild',
                    'cat' => 'Arts',
                    'desc' => 'Exploring visual storytelling, portraiture, mobile photography, and editing masterclasses.',
                    'hist' => 'Formed in 2022 to promote visual arts, photojournalism, and documentary media. Hosts bi-monthly heritage walks, darkroom workshops, and annual campus photo exhibitions.',
                    'head' => $photoId ?: null
                ],
                [
                    'name' => 'Apex Sports & Fitness',
                    'cat' => 'Sports',
                    'desc' => 'Promoting community wellness, annual athletic leagues, and local sports tournaments.',
                    'hist' => 'Established in 2020 to promote athletic excellence, collegiate futsal, badminton leagues, and daily fitness routines. Home to the university championship trophies.',
                    'head' => $sportsId ?: null
                ],
                [
                    'name' => 'Cultural & Performing Arts',
                    'cat' => 'Cultural',
                    'desc' => 'Showcasing theatre, acoustic nights, live concerts, and traditional cultural festivals.',
                    'hist' => 'A vibrant collective of musicians, indie vocalists, theatre actors, and dancers. Hosts the prestigious annual Acoustic Indie Festival and Theatre Days.',
                    'head' => $artsId ?: null
                ]
            ];
            $insClub = $db->prepare("
                INSERT INTO clubs (name, category, description, history, created_by, status)
                VALUES (?, ?, ?, ?, ?, 'approved')
            ");
            foreach ($seedClubs as $sc) {
                $insClub->execute([$sc['name'], $sc['cat'], $sc['desc'], $sc['hist'], $sc['head']]);
            }
        }

        // Link default clubs to leads if unassigned
        $clubMap = [];
        foreach ($db->query("SELECT id, name FROM clubs")->fetchAll() as $cr) {
            $clubMap[$cr['name']] = (int)$cr['id'];
        }
        if ($techId && isset($clubMap['Tech Innovators Club'])) {
            $db->prepare("UPDATE clubs SET created_by = ? WHERE id = ? AND (created_by IS NULL OR created_by = 0)")->execute([$techId, $clubMap['Tech Innovators Club']]);
        }
        if ($photoId && isset($clubMap['Creative Photography Guild'])) {
            $db->prepare("UPDATE clubs SET created_by = ? WHERE id = ? AND (created_by IS NULL OR created_by = 0)")->execute([$photoId, $clubMap['Creative Photography Guild']]);
        }
        if ($sportsId && isset($clubMap['Apex Sports & Fitness'])) {
            $db->prepare("UPDATE clubs SET created_by = ? WHERE id = ? AND (created_by IS NULL OR created_by = 0)")->execute([$sportsId, $clubMap['Apex Sports & Fitness']]);
        }
        if ($artsId && isset($clubMap['Cultural & Performing Arts'])) {
            $db->prepare("UPDATE clubs SET created_by = ? WHERE id = ? AND (created_by IS NULL OR created_by = 0)")->execute([$artsId, $clubMap['Cultural & Performing Arts']]);
        }

        // Seed starter campus events if database has zero events
        $eventCount = (int)$db->query("SELECT COUNT(*) FROM events")->fetchColumn();
        if ($eventCount === 0 && !empty($clubMap)) {
            $stmtEv = $db->prepare("
                INSERT INTO events (club_id, title, description, date, time, venue, latitude, longitude, fee, capacity, status)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'approved')
            ");
            $techClubId = $clubMap['Tech Innovators Club'] ?? array_values($clubMap)[0];
            $photoClubId = $clubMap['Creative Photography Guild'] ?? array_values($clubMap)[0];
            $sportsClubId = $clubMap['Apex Sports & Fitness'] ?? array_values($clubMap)[0];
            $artsClubId = $clubMap['Cultural & Performing Arts'] ?? array_values($clubMap)[0];

            $nextMonth = date('Y-m-d', strtotime('+14 days'));
            $nextMonth2 = date('Y-m-d', strtotime('+21 days'));
            $nextMonth3 = date('Y-m-d', strtotime('+28 days'));

            $stmtEv->execute([$techClubId, 'Campus AI & Web Hackathon', '24-hour hands-on buildathon covering full-stack architecture, API integration, and Gemini AI.', $nextMonth, '09:30', 'CS&E Seminar Hall A-335', '12.9279', '77.5015', 0, 120]);
            $stmtEv->execute([$photoClubId, 'Golden Hour Campus Photo Walk', 'Explore storytelling portraits, composition framing, and mobile RAW editing across campus.', $nextMonth2, '16:30', 'Main Quadrangle Lawn', '12.9282', '77.5019', 0, 60]);
            $stmtEv->execute([$sportsClubId, 'Inter-Department Futsal Championship', '5v5 knockout tournament featuring departmental student teams and live fixtures.', $nextMonth3, '15:00', 'Campus Sports Arena', '12.9274', '77.5024', 100, 80]);
            $stmtEv->execute([$artsClubId, 'Acoustic Indie & Cultural Evening', 'Live student bands, solo vocalists, and classical fusion showcase under the stars.', $nextMonth3, '18:00', 'Open Air Auditorium', '12.9285', '77.5011', 50, 200]);
        }

        // Backfill default campus coordinates & logistics on events missing them
        $db->exec("UPDATE events SET latitude = '12.9716', longitude = '77.5946' WHERE (latitude IS NULL OR latitude = '') AND (longitude IS NULL OR longitude = '')");
        $db->exec("UPDATE events SET venue_facilities = 'Projector, High-Speed Campus Wi-Fi, Audio PA System & Seating' WHERE venue_facilities IS NULL OR venue_facilities = ''");
        $db->exec("UPDATE events SET catering_details = 'Complimentary tea/coffee & light snack boxes at registration desk' WHERE catering_details IS NULL OR catering_details = ''");
        $db->exec("UPDATE events SET entertainment_details = 'Interactive icebreaker quiz, live Q&A showcase & campus media coverage' WHERE entertainment_details IS NULL OR entertainment_details = ''");

        db_upsert_portal_setting($db, 'schema_version', $schemaVersion);
    }

} catch (PDOException $e) {
    die("Database Connection Error: " . htmlspecialchars($e->getMessage()));
}
