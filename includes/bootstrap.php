<?php
declare(strict_types=1);

$config = require __DIR__ . '/../config.php';
date_default_timezone_set($config['timezone'] ?? 'UTC');
// The platform's own name is used wherever no single resort is selected (resort_apply() replaces these per resort).
$config['platform'] ??= 'Vista';
$config['resort'] = $config['platform'];

// ---------- HTTPS ----------
$isHttps = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
if (PHP_SAPI !== 'cli' && !empty($config['force_https']) && !$isHttps) {
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    if (preg_match('/^[A-Za-z0-9.\-]+(:\d{1,5})?$/', $host)) {
        $host = preg_replace('/:\d+$/', '', $host);   // drop the http port; https uses 443
        header('Location: https://' . $host . ($_SERVER['REQUEST_URI'] ?? '/'), true, 301);
    } else {
        http_response_code(400);
    }
    exit;
}

// ---------- Hardening: headers, sessions, errors ----------
$isWebhook = defined('RESORT_WEBHOOK') && RESORT_WEBHOOK === true;
if (PHP_SAPI !== 'cli' && !$isWebhook && !headers_sent()) {
    if ($isHttps && !empty($config['force_https'])) {
        header('Strict-Transport-Security: max-age=31536000');
    }
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    header("Content-Security-Policy: default-src 'self'; img-src 'self' data: blob: https://*.tile.openstreetmap.org https://unpkg.com; "
         . "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com https://unpkg.com; font-src https://fonts.gstatic.com; "
         . "script-src 'self' 'unsafe-inline' https://unpkg.com; connect-src 'self' https://nominatim.openstreetmap.org; "
         . "frame-src 'self' https://www.openstreetmap.org https://maps.google.com https://www.google.com; "
         . "base-uri 'self'; form-action 'self'; frame-ancestors 'self'");
}
ini_set('display_errors', !empty($config['debug']) ? '1' : '0');
if (!$isWebhook) {
    ini_set('session.use_strict_mode', '1');
    session_name('baje_sid');
    session_set_cookie_params([
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    ]);
    session_start();
}

set_exception_handler(function (Throwable $e) use ($config): void {
    error_log('[resort] ' . $e);
    if (!headers_sent()) {
        http_response_code(500);
    }
    echo !empty($config['debug'])
        ? '<pre style="padding:1rem;white-space:pre-wrap">' . htmlspecialchars((string)$e, ENT_QUOTES, 'UTF-8') . '</pre>'
        : '<p style="font-family:sans-serif;padding:2rem">Something went wrong on our side. Please try again in a moment.</p>';
});

try {
    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $config['db_host'], $config['db_port'], $config['db_name']),
        $config['db_user'],
        $config['db_pass'],
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]
    );
    // Keep MySQL's clock in step with PHP's so CURDATE() and date() agree.
    $pdo->exec("SET time_zone = '" . (new DateTime('now'))->format('P') . "'");
} catch (PDOException $e) {
    http_response_code(500);
    exit('<p style="font-family:sans-serif;padding:2rem">Could not connect to the database. '
       . 'Check <code>config.php</code> and make sure you imported <code>database/schema.sql</code>.</p>');
}

// Older databases: add the resort's "allow online cancellation" switch & cancellation fee % the first time the site runs (nothing to import by hand).
try {
    if (!$pdo->query("SHOW COLUMNS FROM resort LIKE 'allow_cancellation'")->fetch()) {
        $pdo->exec('ALTER TABLE resort ADD COLUMN allow_cancellation TINYINT(1) NOT NULL DEFAULT 1 AFTER free_cancel_days');
    }
    if (!$pdo->query("SHOW COLUMNS FROM resort LIKE 'cancellation_fee_percent'")->fetch()) {
        $pdo->exec('ALTER TABLE resort ADD COLUMN cancellation_fee_percent TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER free_cancel_days');
    }
    if (!$pdo->query("SHOW COLUMNS FROM reservation LIKE 'cancellation_fee'")->fetch()) {
        $pdo->exec('ALTER TABLE reservation ADD COLUMN cancellation_fee DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER total_amount');
    }
    if (!$pdo->query("SHOW COLUMNS FROM room_type LIKE 'building_id'")->fetch()) {
        $pdo->exec('ALTER TABLE room_type ADD COLUMN building_id INT NULL AFTER resort_id');
        // Classify seeded room types by name: room-like names inherit their rooms' building; casitas/villas/cottages/treehouses stay Standalone.
        $rtUpd = $pdo->prepare('UPDATE room_type SET building_id = (SELECT rm.building_id FROM room rm WHERE rm.room_type_id = ? AND rm.building_id IS NOT NULL ORDER BY rm.room_id LIMIT 1) WHERE room_type_id = ?');
        foreach ($pdo->query('SELECT room_type_id, type_name FROM room_type WHERE building_id IS NULL')->fetchAll() as $rtRow) {
            $nm = (string)$rtRow['type_name'];
            $isStandalone = (bool)preg_match('/\b(treehouse|casita|villa|cottage|nipa\s*hut|hut|resthouse|cabana|bungalow|pavilion|kubo)\b/i', $nm);
            $isRoom       = !$isStandalone && (bool)preg_match('/\b(room|suite|dorm|bunk|studio|deluxe|standard|budget|barkada)\b/i', $nm);
            if ($isRoom) {
                $rtUpd->execute([(int)$rtRow['room_type_id'], (int)$rtRow['room_type_id']]);
            }
        }
    }
    $bExtraCols = $pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'building' AND column_name IN ('structure_type','booking_mode','max_guests')")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('structure_type', $bExtraCols, true)) {
        $pdo->exec("ALTER TABLE building ADD COLUMN structure_type VARCHAR(40) NOT NULL DEFAULT 'Building' AFTER name");
    }
    if (!in_array('booking_mode', $bExtraCols, true)) {
        $pdo->exec("ALTER TABLE building ADD COLUMN booking_mode VARCHAR(20) NOT NULL DEFAULT 'multi_room' AFTER structure_type");
    }
    if (!in_array('max_guests', $bExtraCols, true)) {
        $pdo->exec('ALTER TABLE building ADD COLUMN max_guests SMALLINT UNSIGNED NOT NULL DEFAULT 4 AFTER exclusive_rate');
    }
} catch (Throwable $e) {
    // The columns are optional: without them every resort keeps allowing free cancellation by its free-cancellation days.
}

// Older databases: login on/off switch and archive date for staff and guest accounts (nothing to import by hand).
try {
    $have = $pdo->query("SELECT CONCAT(table_name, '.', column_name) FROM information_schema.columns
                          WHERE table_schema = DATABASE()
                            AND ((table_name IN ('staff', 'guest') AND column_name IN ('login_enabled', 'archived_at'))
                              OR (table_name IN ('resort', 'building', 'room_type', 'room', 'pool', 'service', 'price_item') AND column_name = 'archived_at'))")
                ->fetchAll(PDO::FETCH_COLUMN);
    foreach (['staff', 'guest'] as $t) {
        if (!in_array("$t.login_enabled", $have, true)) { $pdo->exec("ALTER TABLE $t ADD COLUMN login_enabled TINYINT(1) NOT NULL DEFAULT 1"); }
        if (!in_array("$t.archived_at", $have, true))   { $pdo->exec("ALTER TABLE $t ADD COLUMN archived_at DATETIME NULL"); }
    }
    foreach (['resort', 'building', 'room_type', 'room', 'pool', 'service', 'price_item'] as $t) {
        if (!in_array("$t.archived_at", $have, true))   { $pdo->exec("ALTER TABLE $t ADD COLUMN archived_at DATETIME NULL"); }
    }
} catch (Throwable $e) {
    // Without these columns sign-in still works; the on/off switch and the archive just won't be available.
}

// Linked staff/user accounts (switch between them without logging out): created on first run for older databases.
try {
    $pdo->exec('CREATE TABLE IF NOT EXISTS account_link (
        link_id       INT AUTO_INCREMENT PRIMARY KEY,
        staff_id      INT NOT NULL,
        guest_id      INT NOT NULL,
        user_to_staff TINYINT(1) NOT NULL DEFAULT 1,
        staff_to_user TINYINT(1) NOT NULL DEFAULT 0,
        created_by    INT NULL,
        created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uk_link_staff (staff_id),
        UNIQUE KEY uk_link_guest (guest_id),
        CONSTRAINT fk_link_staff FOREIGN KEY (staff_id) REFERENCES staff(staff_id) ON DELETE CASCADE,
        CONSTRAINT fk_link_guest FOREIGN KEY (guest_id) REFERENCES guest(guest_id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
} catch (Throwable $e) {
    // Without the table, switching is simply unavailable.
}

// Platform-wide settings managed by the Super admin (branding, hero background photo, contact details, booking rules).
try {
    $pdo->exec('CREATE TABLE IF NOT EXISTS platform_setting (
        setting_key   VARCHAR(64) PRIMARY KEY,
        setting_value TEXT NULL,
        updated_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $pRows = $pdo->query('SELECT setting_key, setting_value FROM platform_setting')->fetchAll(PDO::FETCH_KEY_PAIR);
    if ($pRows) {
        if (isset($pRows['platform_name']) && trim((string)$pRows['platform_name']) !== '') {
            $config['platform'] = trim((string)$pRows['platform_name']);
            $config['resort']   = $config['platform'];
            if (isset($config['mail']) && is_array($config['mail'])) {
                $config['mail']['from_name'] = $config['platform'];
            }
        }
        foreach (['platform_tagline', 'platform_description', 'platform_hero_title', 'platform_hero_subtitle', 'platform_hero_image', 'platform_email', 'platform_phone', 'platform_address'] as $pk) {
            if (array_key_exists($pk, $pRows)) {
                $config[$pk] = trim((string)$pRows[$pk]);
            }
        }
        foreach (['max_advance_days', 'max_rooms_per_booking', 'max_nights'] as $ik) {
            if (isset($pRows[$ik]) && ctype_digit((string)$pRows[$ik]) && (int)$pRows[$ik] >= 1) {
                $config[$ik] = (int)$pRows[$ik];
            }
        }
        if (isset($pRows['verify_email']) && $pRows['verify_email'] !== null && $pRows['verify_email'] !== '') {
            $config['verify_email'] = ((string)$pRows['verify_email'] === '1');
        }
    }
} catch (Throwable $e) {
    // Falls back to config.php defaults when unavailable.
}

// GCash & Maya downpayments with staff reference-number verification (created on first run for older databases).
try {
    $payCols = $pdo->query(
        "SELECT CONCAT(table_name, '.', column_name) FROM information_schema.columns
          WHERE table_schema = DATABASE()
            AND ((table_name = 'resort' AND column_name IN ('online_payment_enabled', 'downpayment_percent', 'gcash_name', 'gcash_number', 'gcash_qr', 'maya_name', 'maya_number', 'maya_qr'))
              OR (table_name = 'reservation' AND column_name IN ('required_downpayment'))
              OR (table_name = 'payment' AND column_name IN ('reference_no', 'sender_name', 'proof_image', 'source', 'verified_at', 'verified_by_staff_id', 'approved_by_name', 'approved_by_email', 'verification_note', 'recorded_by_staff_id')))"
    )->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('resort.online_payment_enabled', $payCols, true)) {
        $pdo->exec('ALTER TABLE resort ADD COLUMN online_payment_enabled TINYINT(1) NOT NULL DEFAULT 1 AFTER allow_cancellation');
    }
    if (!in_array('resort.downpayment_percent', $payCols, true)) {
        $pdo->exec('ALTER TABLE resort ADD COLUMN downpayment_percent TINYINT UNSIGNED NOT NULL DEFAULT 50 AFTER online_payment_enabled');
    }
    if (!in_array('resort.gcash_name', $payCols, true)) {
        $pdo->exec('ALTER TABLE resort ADD COLUMN gcash_name VARCHAR(100) NULL AFTER downpayment_percent');
    }
    if (!in_array('resort.gcash_number', $payCols, true)) {
        $pdo->exec('ALTER TABLE resort ADD COLUMN gcash_number VARCHAR(30) NULL AFTER gcash_name');
    }
    if (!in_array('resort.gcash_qr', $payCols, true)) {
        $pdo->exec('ALTER TABLE resort ADD COLUMN gcash_qr VARCHAR(255) NULL AFTER gcash_number');
    }
    if (!in_array('resort.maya_name', $payCols, true)) {
        $pdo->exec('ALTER TABLE resort ADD COLUMN maya_name VARCHAR(100) NULL AFTER gcash_qr');
    }
    if (!in_array('resort.maya_number', $payCols, true)) {
        $pdo->exec('ALTER TABLE resort ADD COLUMN maya_number VARCHAR(30) NULL AFTER maya_name');
    }
    if (!in_array('resort.maya_qr', $payCols, true)) {
        $pdo->exec('ALTER TABLE resort ADD COLUMN maya_qr VARCHAR(255) NULL AFTER maya_number');
    }
    if (!in_array('reservation.required_downpayment', $payCols, true)) {
        $pdo->exec('ALTER TABLE reservation ADD COLUMN required_downpayment DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER total_amount');
    }
    if (!in_array('payment.reference_no', $payCols, true)) {
        $pdo->exec('ALTER TABLE payment ADD COLUMN reference_no VARCHAR(80) NULL AFTER payment_status');
    }
    if (!in_array('payment.sender_name', $payCols, true)) {
        $pdo->exec('ALTER TABLE payment ADD COLUMN sender_name VARCHAR(100) NULL AFTER reference_no');
    }
    if (!in_array('payment.proof_image', $payCols, true)) {
        $pdo->exec('ALTER TABLE payment ADD COLUMN proof_image VARCHAR(255) NULL AFTER sender_name');
    }
    if (!in_array('payment.source', $payCols, true)) {
        $pdo->exec("ALTER TABLE payment ADD COLUMN source VARCHAR(20) NOT NULL DEFAULT 'Staff' AFTER sender_name");
    }
    if (!in_array('payment.verified_at', $payCols, true)) {
        $pdo->exec('ALTER TABLE payment ADD COLUMN verified_at DATETIME NULL AFTER source');
    }
    if (!in_array('payment.verified_by_staff_id', $payCols, true)) {
        $pdo->exec('ALTER TABLE payment ADD COLUMN verified_by_staff_id INT NULL AFTER verified_at');
    }
    if (!in_array('payment.approved_by_name', $payCols, true)) {
        $pdo->exec('ALTER TABLE payment ADD COLUMN approved_by_name VARCHAR(120) NULL AFTER verified_by_staff_id');
    }
    if (!in_array('payment.approved_by_email', $payCols, true)) {
        $pdo->exec('ALTER TABLE payment ADD COLUMN approved_by_email VARCHAR(120) NULL AFTER approved_by_name');
        // Backfill already-verified or staff-recorded rows so audit history has staff name & email.
        $pdo->exec(
            'UPDATE payment p
               JOIN staff s ON s.staff_id = COALESCE(p.verified_by_staff_id, p.recorded_by_staff_id)
                SET p.approved_by_name  = s.full_name,
                    p.approved_by_email = s.email
              WHERE p.approved_by_name IS NULL'
        );
    }
    if (!in_array('payment.verification_note', $payCols, true)) {
        $pdo->exec('ALTER TABLE payment ADD COLUMN verification_note VARCHAR(255) NULL AFTER verified_by_staff_id');
    }
    if (!in_array('payment.recorded_by_staff_id', $payCols, true)) {
        $pdo->exec('ALTER TABLE payment ADD COLUMN recorded_by_staff_id INT NULL AFTER verification_note');
    }
    $locLen = (int)$pdo->query("SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'resort' AND COLUMN_NAME = 'location'")->fetchColumn();
    if ($locLen > 0 && $locLen < 220) {
        $pdo->exec('ALTER TABLE resort MODIFY COLUMN location VARCHAR(220) NULL');
    }
    $bpCols = $pdo->query("SELECT CONCAT(TABLE_NAME, '.', COLUMN_NAME) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('building', 'pool') AND COLUMN_NAME = 'photo'")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('building.photo', $bpCols, true)) {
        $pdo->exec('ALTER TABLE building ADD COLUMN photo VARCHAR(200) NULL AFTER description');
    }
    if (!in_array('pool.photo', $bpCols, true)) {
        $pdo->exec('ALTER TABLE pool ADD COLUMN photo VARCHAR(200) NULL AFTER description');
    }
    $geoCols = $pdo->query("SELECT CONCAT(TABLE_NAME, '.', COLUMN_NAME) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND ((TABLE_NAME = 'resort' AND COLUMN_NAME IN ('province', 'region', 'latitude', 'longitude')) OR (TABLE_NAME = 'guest' AND COLUMN_NAME = 'province'))")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('resort.province', $geoCols, true)) {
        $pdo->exec('ALTER TABLE resort ADD COLUMN province VARCHAR(80) NULL AFTER location');
        $pdo->exec("UPDATE resort SET province = 'Zamboanga del Sur' WHERE province IS NULL AND location LIKE '%Zamboanga City%'");
    }
    if (!in_array('resort.region', $geoCols, true)) {
        $pdo->exec('ALTER TABLE resort ADD COLUMN region VARCHAR(80) NULL AFTER province');
        $pdo->exec("UPDATE resort SET region = 'Region IX (Zamboanga Peninsula)' WHERE region IS NULL AND location LIKE '%Zamboanga%'");
    }
    if (!in_array('resort.latitude', $geoCols, true)) {
        $pdo->exec('ALTER TABLE resort ADD COLUMN latitude DECIMAL(9,6) NULL AFTER region');
    }
    if (!in_array('resort.longitude', $geoCols, true)) {
        $pdo->exec('ALTER TABLE resort ADD COLUMN longitude DECIMAL(9,6) NULL AFTER latitude');
    }
    if (!in_array('guest.province', $geoCols, true)) {
        $pdo->exec('ALTER TABLE guest ADD COLUMN province VARCHAR(80) NULL AFTER address');
    }
    $pdo->exec('CREATE TABLE IF NOT EXISTS resort_closure (
        closure_id INT AUTO_INCREMENT PRIMARY KEY,
        resort_id  INT NOT NULL,
        start_date DATE NOT NULL,
        end_date   DATE NOT NULL,
        reason     VARCHAR(160) NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_rc_resort_dates (resort_id, start_date, end_date),
        CONSTRAINT fk_rc_resort FOREIGN KEY (resort_id) REFERENCES resort(resort_id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $hasRefIdx = $pdo->query("SHOW INDEX FROM payment WHERE Key_name = 'idx_pay_ref'")->fetch();
    if (!$hasRefIdx) {
        $pdo->exec('ALTER TABLE payment ADD INDEX idx_pay_ref (method, reference_no)');
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS activity_log (
        log_id          INT AUTO_INCREMENT PRIMARY KEY,
        resort_id       INT NULL,
        staff_id        INT NULL,
        staff_name      VARCHAR(120) NOT NULL,
        staff_level     VARCHAR(20) NOT NULL DEFAULT 'staff',
        is_support_mode TINYINT(1) NOT NULL DEFAULT 0,
        action          VARCHAR(60) NOT NULL,
        target_type     VARCHAR(40) NULL,
        target_id       INT NULL,
        summary         VARCHAR(255) NOT NULL,
        ip_address      VARCHAR(45) NULL,
        created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_al_resort (resort_id, created_at),
        INDEX idx_al_staff  (staff_id, created_at),
        INDEX idx_al_created (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $scopeCols = $pdo->query(
        "SELECT CONCAT(table_name, '.', column_name) FROM information_schema.columns
          WHERE table_schema = DATABASE()
            AND ((table_name = 'staff' AND column_name = 'island_scope')
              OR (table_name = 'resort' AND column_name = 'island_group'))"
    )->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('staff.island_scope', $scopeCols, true)) {
        $pdo->exec("ALTER TABLE staff ADD COLUMN island_scope ENUM('All','Luzon','Visayas','Mindanao') NOT NULL DEFAULT 'All' AFTER access");
    }
    if (!in_array('resort.island_group', $scopeCols, true)) {
        $pdo->exec("ALTER TABLE resort ADD COLUMN island_group ENUM('Luzon','Visayas','Mindanao') NULL AFTER region");
        $pdo->exec("UPDATE resort SET island_group = CASE
            WHEN region REGEXP 'Visayas|Region VI|Region VII|Region VIII|NIR|Negros Island' OR province REGEXP 'Aklan|Antique|Capiz|Guimaras|Iloilo|Negros|Bohol|Cebu|Siquijor|Biliran|Leyte|Samar' THEN 'Visayas'
            WHEN region REGEXP 'Mindanao|Zamboanga|Region IX|Region X|Region XI|Region XII|Region XIII|Caraga|BARMM|Davao|SOCCSKSARGEN' OR province REGEXP 'Zamboanga|Basilan|Sulu|Tawi|Bukidnon|Camiguin|Lanao|Misamis|Davao|Cotabato|Sarangani|Sultan|Agusan|Dinagat|Surigao|Maguindanao' THEN 'Mindanao'
            ELSE 'Luzon'
        END WHERE island_group IS NULL");
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS resort_application (
        app_id               INT AUTO_INCREMENT PRIMARY KEY,
        resort_name          VARCHAR(100) NOT NULL,
        island_group         ENUM('Luzon','Visayas','Mindanao') NOT NULL,
        region               VARCHAR(80) NULL,
        province             VARCHAR(80) NULL,
        location             VARCHAR(220) NOT NULL,
        description          TEXT NULL,
        contact_name         VARCHAR(120) NOT NULL,
        contact_email        VARCHAR(120) NOT NULL,
        contact_phone        VARCHAR(40) NOT NULL,
        password_hash        VARCHAR(255) NOT NULL,
        guest_id             INT NULL,
        status               ENUM('Pending','Approved','Rejected') NOT NULL DEFAULT 'Pending',
        review_note          VARCHAR(255) NULL,
        reviewed_by_staff_id INT NULL,
        reviewed_at          DATETIME NULL,
        created_resort_id    INT NULL,
        created_at           TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_ra_status_island (status, island_group, created_at),
        INDEX idx_ra_email (contact_email)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS chat_thread (
        thread_id        INT AUTO_INCREMENT PRIMARY KEY,
        resort_id        INT NOT NULL,
        guest_id         INT NULL,
        session_token    VARCHAR(64) NULL,
        visitor_name     VARCHAR(120) NOT NULL,
        visitor_email    VARCHAR(120) NULL,
        status           ENUM('Open','Resolved') NOT NULL DEFAULT 'Open',
        last_message_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        unread_for_staff TINYINT(1) NOT NULL DEFAULT 1,
        unread_for_guest TINYINT(1) NOT NULL DEFAULT 0,
        created_at       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_ct_resort_last (resort_id, last_message_at),
        INDEX idx_ct_guest (guest_id, resort_id),
        INDEX idx_ct_token (session_token, resort_id),
        CONSTRAINT fk_ct_resort FOREIGN KEY (resort_id) REFERENCES resort(resort_id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS chat_message (
        message_id  INT AUTO_INCREMENT PRIMARY KEY,
        thread_id   INT NOT NULL,
        sender_type ENUM('guest','staff') NOT NULL,
        sender_id   INT NULL,
        sender_name VARCHAR(120) NOT NULL,
        body        TEXT NOT NULL,
        created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_cm_thread (thread_id, message_id),
        CONSTRAINT fk_cm_thread FOREIGN KEY (thread_id) REFERENCES chat_thread(thread_id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $staffNameCols = $pdo->query(
        "SELECT column_name FROM information_schema.columns
          WHERE table_schema = DATABASE() AND table_name = 'staff' AND column_name IN ('first_name','middle_name','last_name')"
    )->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('first_name', $staffNameCols, true)) {
        $pdo->exec('ALTER TABLE staff ADD COLUMN first_name VARCHAR(60) NULL AFTER full_name');
    }
    if (!in_array('middle_name', $staffNameCols, true)) {
        $pdo->exec('ALTER TABLE staff ADD COLUMN middle_name VARCHAR(60) NULL AFTER first_name');
    }
    if (!in_array('last_name', $staffNameCols, true)) {
        $pdo->exec('ALTER TABLE staff ADD COLUMN last_name VARCHAR(60) NULL AFTER middle_name');
        $pdo->exec("UPDATE staff
                       SET first_name = SUBSTRING_INDEX(TRIM(full_name), ' ', 1),
                           last_name  = CASE WHEN LOCATE(' ', TRIM(full_name)) > 0 THEN SUBSTRING_INDEX(TRIM(full_name), ' ', -1) ELSE '' END
                     WHERE first_name IS NULL");
    }

    $appNameCols = $pdo->query(
        "SELECT column_name FROM information_schema.columns
          WHERE table_schema = DATABASE() AND table_name = 'resort_application' AND column_name IN ('contact_first_name','contact_middle_name','contact_last_name','permit_type','permit_number','permit_file')"
    )->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('contact_first_name', $appNameCols, true)) {
        $pdo->exec('ALTER TABLE resort_application ADD COLUMN contact_first_name VARCHAR(60) NULL AFTER contact_name');
    }
    if (!in_array('contact_middle_name', $appNameCols, true)) {
        $pdo->exec('ALTER TABLE resort_application ADD COLUMN contact_middle_name VARCHAR(60) NULL AFTER contact_first_name');
    }
    if (!in_array('contact_last_name', $appNameCols, true)) {
        $pdo->exec('ALTER TABLE resort_application ADD COLUMN contact_last_name VARCHAR(60) NULL AFTER contact_middle_name');
    }
    if (!in_array('permit_type', $appNameCols, true)) {
        $pdo->exec('ALTER TABLE resort_application ADD COLUMN permit_type VARCHAR(40) NULL AFTER password_hash');
    }
    if (!in_array('permit_number', $appNameCols, true)) {
        $pdo->exec('ALTER TABLE resort_application ADD COLUMN permit_number VARCHAR(80) NULL AFTER permit_type');
    }
    if (!in_array('permit_file', $appNameCols, true)) {
        $pdo->exec('ALTER TABLE resort_application ADD COLUMN permit_file VARCHAR(255) NULL AFTER permit_number');
    }
} catch (Throwable $e) {
    error_log('[resort] payment schema check failed: ' . $e->getMessage());
}

// Staff / admin / super-admin notifications (created on first run for older databases).
try {
    $pdo->exec('CREATE TABLE IF NOT EXISTS staff_notification (
        notif_id       INT AUTO_INCREMENT PRIMARY KEY,
        resort_id      INT NOT NULL,
        reservation_id INT NULL,
        kind           VARCHAR(30) NOT NULL,
        title          VARCHAR(120) NOT NULL,
        body           VARCHAR(220) NOT NULL,
        link           VARCHAR(200) NOT NULL,
        created_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_sn_resort (resort_id, created_at),
        INDEX idx_sn_res (reservation_id),
        CONSTRAINT fk_sn_resort FOREIGN KEY (resort_id) REFERENCES resort(resort_id) ON DELETE CASCADE,
        CONSTRAINT fk_sn_res    FOREIGN KEY (reservation_id) REFERENCES reservation(reservation_id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $pdo->exec('CREATE TABLE IF NOT EXISTS staff_notification_read (
        staff_id INT NOT NULL,
        notif_id INT NOT NULL,
        read_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (staff_id, notif_id),
        CONSTRAINT fk_snr_staff FOREIGN KEY (staff_id) REFERENCES staff(staff_id) ON DELETE CASCADE,
        CONSTRAINT fk_snr_notif FOREIGN KEY (notif_id) REFERENCES staff_notification(notif_id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
} catch (Throwable $e) {
    error_log('[resort] notification schema check failed: ' . $e->getMessage());
}

// Single-cottage day-use bookings (created on first run for older databases).
try {
    $cotCols = $pdo->query(
        "SELECT column_name FROM information_schema.columns
          WHERE table_schema = DATABASE() AND table_name = 'price_item' AND column_name IN ('max_guests', 'quantity_available')"
    )->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('max_guests', $cotCols, true)) {
        $pdo->exec('ALTER TABLE price_item ADD COLUMN max_guests INT NOT NULL DEFAULT 15 AFTER price');
    }
    if (!in_array('quantity_available', $cotCols, true)) {
        $pdo->exec('ALTER TABLE price_item ADD COLUMN quantity_available INT NOT NULL DEFAULT 5 AFTER max_guests');
    }
    $pdo->exec('CREATE TABLE IF NOT EXISTS reservation_cottage (
        reservation_id INT NOT NULL,
        price_item_id  INT NOT NULL,
        cottage_name   VARCHAR(80) NOT NULL,
        cottage_rate   DECIMAL(10,2) NOT NULL,
        entrance_total DECIMAL(10,2) NOT NULL DEFAULT 0.00,
        quantity       INT NOT NULL DEFAULT 1,
        PRIMARY KEY (reservation_id, price_item_id),
        CONSTRAINT fk_rcot_res  FOREIGN KEY (reservation_id) REFERENCES reservation(reservation_id) ON DELETE CASCADE,
        CONSTRAINT fk_rcot_item FOREIGN KEY (price_item_id)  REFERENCES price_item(price_item_id)  ON DELETE RESTRICT
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    // Allow booking_scope = 'Cottage' in reservation check constraint if not already included.
    $cc = $pdo->query(
        "SELECT CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS
          WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'reservation' AND CONSTRAINT_NAME = 'ck_res_scope'"
    )->fetchColumn();
    if ($cc !== false && !str_contains((string)$cc, 'Cottage')) {
        $pdo->exec('ALTER TABLE reservation DROP CONSTRAINT ck_res_scope');
        $pdo->exec("ALTER TABLE reservation ADD CONSTRAINT ck_res_scope CHECK (booking_scope IN ('Rooms','Cottage','Building','Pool','Resort'))");
    }
} catch (Throwable $e) {
    error_log('[resort] cottage booking schema check failed: ' . $e->getMessage());
}

// Over-the-counter discounts off original price (Senior / PWD pro-rated share + Admin / Superadmin special offers; verified & approved over the counter by Staff/Admin/Superadmin, with NO ID photo upload or ID number storage).
try {
    // Remove separate Senior / PWD price list rows so discounts always come from the original price.
    $pdo->exec("DELETE FROM price_item WHERE category = 'Entrance fee' AND (item_name LIKE '%Senior%' OR item_name LIKE '%PWD%')");
    // Do not store or record any guest valid ID type or ID number in the guest table.
    $pdo->exec('UPDATE guest SET id_type = NULL, id_number = NULL WHERE id_type IS NOT NULL OR id_number IS NOT NULL');

    // Optional middle_name on guest and reservation_companion tables.
    $midCols = $pdo->query(
        "SELECT CONCAT(table_name, '.', column_name) FROM information_schema.columns
          WHERE table_schema = DATABASE()
            AND table_name IN ('guest', 'reservation_companion')
            AND column_name = 'middle_name'"
    )->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('guest.middle_name', $midCols, true)) {
        $pdo->exec('ALTER TABLE guest ADD COLUMN middle_name VARCHAR(60) NULL AFTER first_name');
    }
    if (!in_array('reservation_companion.middle_name', $midCols, true)) {
        $pdo->exec('ALTER TABLE reservation_companion ADD COLUMN middle_name VARCHAR(60) NULL AFTER first_name');
    }

    $pdo->exec('CREATE TABLE IF NOT EXISTS resort_discount (
        discount_id   INT AUTO_INCREMENT PRIMARY KEY,
        resort_id     INT NULL,
        title         VARCHAR(100) NOT NULL,
        percent_off   DECIMAL(5,2) NOT NULL DEFAULT 10.00,
        start_date    DATE NULL,
        end_date      DATE NULL,
        is_active     TINYINT(1) NOT NULL DEFAULT 1,
        note          VARCHAR(200) NULL,
        created_by    INT NULL,
        created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        archived_at   DATETIME NULL,
        INDEX idx_rd_resort (resort_id, is_active),
        CONSTRAINT fk_rd_resort FOREIGN KEY (resort_id) REFERENCES resort(resort_id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

    // Vouchers: resort_id IS NULL = Platform Voucher (created strictly by Superadmin); resort_id = INT = Resort Voucher (created by Resort Admin).
    $pdo->exec("CREATE TABLE IF NOT EXISTS voucher (
        voucher_id     INT AUTO_INCREMENT PRIMARY KEY,
        resort_id      INT NULL,
        code           VARCHAR(40) NOT NULL,
        title          VARCHAR(100) NOT NULL,
        discount_kind  VARCHAR(10) NOT NULL DEFAULT 'percent',
        discount_value DECIMAL(10,2) NOT NULL DEFAULT 10.00,
        max_discount   DECIMAL(12,2) NULL,
        min_spend      DECIMAL(12,2) NOT NULL DEFAULT 0.00,
        req_type       VARCHAR(30) NOT NULL DEFAULT 'none',
        req_operator   VARCHAR(4) NOT NULL DEFAULT '>=',
        req_value      DECIMAL(12,2) NOT NULL DEFAULT 0.00,
        max_uses       INT NULL,
        start_date     DATE NULL,
        end_date       DATE NULL,
        is_public      TINYINT(1) NOT NULL DEFAULT 1,
        is_active      TINYINT(1) NOT NULL DEFAULT 1,
        note           VARCHAR(200) NULL,
        created_by     INT NULL,
        created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        archived_at    DATETIME NULL,
        INDEX idx_voucher_code (code),
        INDEX idx_voucher_resort (resort_id, is_active),
        CONSTRAINT fk_voucher_resort FOREIGN KEY (resort_id) REFERENCES resort(resort_id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $vCols = $pdo->query(
        "SELECT column_name FROM information_schema.columns
          WHERE table_schema = DATABASE() AND table_name = 'voucher'
            AND column_name IN ('max_discount','req_type','req_operator','req_value')"
    )->fetchAll(PDO::FETCH_COLUMN);
    $vHas = array_flip($vCols);
    if (!isset($vHas['max_discount'])) {
        $pdo->exec("ALTER TABLE voucher ADD COLUMN max_discount DECIMAL(12,2) NULL AFTER discount_value");
    }
    if (!isset($vHas['req_type'])) {
        $pdo->exec("ALTER TABLE voucher ADD COLUMN req_type VARCHAR(30) NOT NULL DEFAULT 'none' AFTER min_spend");
    }
    if (!isset($vHas['req_operator'])) {
        $pdo->exec("ALTER TABLE voucher ADD COLUMN req_operator VARCHAR(4) NOT NULL DEFAULT '>=' AFTER req_type");
    }
    if (!isset($vHas['req_value'])) {
        $pdo->exec("ALTER TABLE voucher ADD COLUMN req_value DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER req_operator");
    }

    $discCols = $pdo->query(
        "SELECT column_name FROM information_schema.columns
          WHERE table_schema = DATABASE() AND table_name = 'reservation'
            AND column_name IN (
              'discount_type','discount_label','discount_percent','discount_amount','discount_status','discount_id_image','discount_offer_id','discount_verified_at','discount_verified_by','discount_approver_name','discount_note',
              'has_senior_claim','claimed_senior_count','verified_senior_count','senior_verification_status','senior_full_name','osca_or_gov_id_number','id_image_path','senior_physical_present','vat_exempt_sales','vatable_sales','vat_amount','senior_discount_amount','overpayment_amount','overpayment_resolution',
              'resort_voucher_id','resort_voucher_code','resort_voucher_amount','platform_voucher_id','platform_voucher_code','platform_voucher_amount'
            )"
    )->fetchAll(PDO::FETCH_COLUMN);
    $addCol = function (string $col, string $def) use ($pdo, $discCols): void {
        if (!in_array($col, $discCols, true)) {
            $pdo->exec("ALTER TABLE reservation ADD COLUMN $col $def");
        }
    };
    $addCol('discount_type', 'VARCHAR(20) NULL AFTER total_amount');
    $addCol('discount_label', 'VARCHAR(120) NULL AFTER discount_type');
    $addCol('discount_percent', 'DECIMAL(5,2) NOT NULL DEFAULT 0.00 AFTER discount_label');
    $addCol('discount_amount', 'DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER discount_percent');
    $addCol('discount_status', 'VARCHAR(20) NULL AFTER discount_amount');
    $addCol('discount_id_image', 'VARCHAR(255) NULL AFTER discount_status');
    $addCol('discount_offer_id', 'INT NULL AFTER discount_id_image');
    $addCol('discount_verified_at', 'DATETIME NULL AFTER discount_offer_id');
    $addCol('discount_verified_by', 'INT NULL AFTER discount_verified_at');
    $addCol('discount_approver_name', 'VARCHAR(120) NULL AFTER discount_verified_by');
    $addCol('discount_note', 'VARCHAR(255) NULL AFTER discount_approver_name');
    $addCol('has_senior_claim', 'TINYINT(1) NOT NULL DEFAULT 0 AFTER discount_note');
    $addCol('claimed_senior_count', 'INT NOT NULL DEFAULT 0 AFTER has_senior_claim');
    $addCol('verified_senior_count', 'INT NOT NULL DEFAULT 0 AFTER claimed_senior_count');
    $addCol('senior_verification_status', 'VARCHAR(20) NULL AFTER verified_senior_count');
    $addCol('senior_full_name', 'VARCHAR(255) NULL AFTER senior_verification_status');
    $addCol('osca_or_gov_id_number', 'VARCHAR(160) NULL AFTER senior_full_name');
    $addCol('id_image_path', 'VARCHAR(255) NULL AFTER osca_or_gov_id_number');
    $addCol('senior_physical_present', 'TINYINT(1) NOT NULL DEFAULT 0 AFTER id_image_path');
    $addCol('vat_exempt_sales', 'DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER senior_physical_present');
    $addCol('vatable_sales', 'DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER vat_exempt_sales');
    $addCol('vat_amount', 'DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER vatable_sales');
    $addCol('senior_discount_amount', 'DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER vat_amount');
    $addCol('overpayment_amount', 'DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER senior_discount_amount');
    $addCol('overpayment_resolution', 'VARCHAR(30) NULL AFTER overpayment_amount');
    $addCol('resort_voucher_id', 'INT NULL AFTER overpayment_resolution');
    $addCol('resort_voucher_code', 'VARCHAR(40) NULL AFTER resort_voucher_id');
    $addCol('resort_voucher_amount', 'DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER resort_voucher_code');
    $addCol('platform_voucher_id', 'INT NULL AFTER resort_voucher_amount');
    $addCol('platform_voucher_code', 'VARCHAR(40) NULL AFTER platform_voucher_id');
    $addCol('platform_voucher_amount', 'DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER platform_voucher_code');
    // Ensure no ID image paths or ID numbers are ever stored in reservation rows.
    $pdo->exec('UPDATE reservation SET discount_id_image = NULL, id_image_path = NULL, osca_or_gov_id_number = NULL WHERE discount_id_image IS NOT NULL OR id_image_path IS NOT NULL OR osca_or_gov_id_number IS NOT NULL');

    // Facility suspension / maintenance status across buildings, room types, pools, cottages/pricelist, and add-on services.
    $facTables = ['building', 'room_type', 'pool', 'price_item', 'service'];
    $facCols = $pdo->query(
        "SELECT table_name FROM information_schema.columns
          WHERE table_schema = DATABASE()
            AND table_name IN ('building','room_type','pool','price_item','service')
            AND column_name = 'status'"
    )->fetchAll(PDO::FETCH_COLUMN);
    $facHas = array_flip($facCols);
    foreach ($facTables as $ft) {
        if (!isset($facHas[$ft])) {
            $pdo->exec("ALTER TABLE {$ft} ADD COLUMN status VARCHAR(20) NOT NULL DEFAULT 'Active'");
        }
    }
} catch (Throwable $e) {
    error_log('[resort] discount schema check failed: ' . $e->getMessage());
}

/** SQL for "this account may sign in": has a password, login not switched off, not archived. */
const STAFF_CAN_LOGIN = 'password_hash IS NOT NULL AND login_enabled = 1 AND archived_at IS NULL';
const GUEST_CAN_LOGIN = 'password_hash IS NOT NULL AND login_enabled = 1 AND archived_at IS NULL';

// ---------- Resorts (one platform, many resorts) ----------
$resort = null;   // the resort the current page is about (set by require_resort() or the staff sign-in)

function resort_find(PDO $pdo, string $slug): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM resort WHERE slug = ? AND is_active = 1 AND archived_at IS NULL');
    $stmt->execute([$slug]);
    return $stmt->fetch() ?: null;
}

function resort_by_id(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM resort WHERE resort_id = ? AND archived_at IS NULL');
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

/** Make this resort's name, times and contact details the ones the rest of the code reads from $config. */
function resort_apply(array $r): void
{
    global $config, $resort;
    $resort = $r;
    $config['resort']        = $r['name'];
    $config['tagline']       = (string)$r['tagline'];
    $config['checkin_time']  = $r['checkin_time'];
    $config['checkout_time'] = $r['checkout_time'];
    $config['contact_email'] = (string)$r['contact_email'];
    $config['contact_phone'] = (string)$r['contact_phone'];
    $config['free_cancel_days'] = (int)$r['free_cancel_days'];
    $config['cancellation_fee_percent'] = max(0, min(100, (int)($r['cancellation_fee_percent'] ?? 0)));
    $config['allow_cancellation'] = (int)($r['allow_cancellation'] ?? 1) === 1;
    $config['online_payment_enabled'] = (int)($r['online_payment_enabled'] ?? 1) === 1;
    $config['downpayment_percent'] = max(0, min(100, (int)($r['downpayment_percent'] ?? 50)));
    $config['gcash_name']   = (string)($r['gcash_name'] ?? '');
    $config['gcash_number'] = (string)($r['gcash_number'] ?? '');
    $config['gcash_qr']     = (string)($r['gcash_qr'] ?? '');
    $config['maya_name']    = (string)($r['maya_name'] ?? '');
    $config['maya_number']  = (string)($r['maya_number'] ?? '');
    $config['maya_qr']      = (string)($r['maya_qr'] ?? '');
    $config['mail']['from_name'] = $r['name'];
}

/** Public pages: pick the resort from ?r=slug. Sends visitors to the resort list when it is missing or unknown. */
function require_resort(PDO $pdo): array
{
    $slug = (string)($_POST['r'] ?? $_GET['r'] ?? '');
    $r = $slug !== '' ? resort_find($pdo, $slug) : null;
    if (!$r) {
        redirect('resorts.php');
    }
    resort_apply($r);
    return $r;
}

/** Like require_resort(), but pages that work with or without a resort (login, account...) just carry on without one. */
function optional_resort(PDO $pdo): ?array
{
    $slug = (string)($_POST['r'] ?? $_GET['r'] ?? '');
    $r = $slug !== '' ? resort_find($pdo, $slug) : null;
    if ($r) {
        resort_apply($r);
    }
    return $r;
}

/** Add ?r=<slug> to an internal link, keeping any #fragment. ru('rooms.php'), ru('room.php?id=3#book'). */
function ru(string $url, ?string $slug = null): string
{
    global $resort;
    $slug ??= $resort['slug'] ?? '';
    if ($slug === '') {
        return $url;
    }
    $frag = '';
    if (($i = strpos($url, '#')) !== false) {
        $frag = substr($url, $i);
        $url  = substr($url, 0, $i);
    }
    return $url . (str_contains($url, '?') ? '&' : '?') . 'r=' . rawurlencode($slug) . $frag;
}

/** Hidden field that carries the resort through a form. */
function rhidden(): string
{
    global $resort;
    return $resort ? '<input type="hidden" name="r" value="' . h($resort['slug']) . '">' : '';
}

function resort_id(): int
{
    global $resort;
    return (int)($resort['resort_id'] ?? 0);
}

/** SQL expression (for a reservation aliased v): room numbers, cottage name, or "Entire resort / building / pool". */
const ROOMS_LABEL_SQL = "CASE v.booking_scope
    WHEN 'Cottage' THEN CONCAT('Cottage: ', COALESCE((SELECT rc.cottage_name FROM reservation_cottage rc WHERE rc.reservation_id = v.reservation_id LIMIT 1), ''))
    WHEN 'Resort' THEN 'Entire resort'
    WHEN 'Building' THEN CONCAT('Entire building: ', COALESCE((SELECT b.name FROM building b WHERE b.building_id = v.building_id), ''))
    WHEN 'Pool' THEN CONCAT('Entire pool: ', COALESCE((SELECT p.name FROM reservation_pool rp JOIN pool p ON p.pool_id = rp.pool_id WHERE rp.reservation_id = v.reservation_id LIMIT 1), ''))
    ELSE (SELECT GROUP_CONCAT(r.room_number ORDER BY r.room_number SEPARATOR ', ')
            FROM reservation_room rr JOIN room r ON r.room_id = rr.room_id WHERE rr.reservation_id = v.reservation_id) END";

const RESERVATION_FLOW = [
    'Pending'     => ['Confirmed' => 'Confirm', 'Cancelled' => 'Cancel'],
    'Confirmed'   => ['Checked-in' => 'Check in', 'Cancelled' => 'Cancel'],
    'Checked-in'  => ['Checked-out' => 'Check out'],
    'Checked-out' => [],
    'Cancelled'   => [],
];

// ---------- Output helpers ----------
function h(mixed $value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function money(float|int|string $amount): string
{
    global $config;
    return $config['currency'] . number_format((float)$amount, 2);
}

function fdate(?string $date): string
{
    return $date ? date('D, M j, Y', strtotime($date)) : '';
}

function badge(string $status): string
{
    $class = strtolower(str_replace(' ', '-', $status));
    return '<span class="badge ' . h($class) . '">' . h($status) . '</span>';
}

function plural(int $n, string $one, ?string $many = null): string
{
    return $n . ' ' . ($n === 1 ? $one : ($many ?? $one . 's'));
}

// ---------- Flow helpers ----------
function redirect(string $url): never
{
    header('Location: ' . $url);
    exit;
}

/** Queue a message for the next page. $link = ['page.php', 'Link text'] adds a link after the message. */
function flash(string $message, string $type = 'ok', array $link = []): void
{
    $_SESSION['flash'][] = ['message' => $message, 'type' => $type, 'link' => $link];
}

function flash_render(): void
{
    foreach ($_SESSION['flash'] ?? [] as $f) {
        $a = !empty($f['link'][0]) ? ' <a href="' . h($f['link'][0]) . '">' . h($f['link'][1] ?? '') . '</a>' : '';
        echo '<div class="notice ' . h($f['type']) . '" role="status" data-flash><span>' . h($f['message']) . $a . '</span><button type="button" class="notice-close" aria-label="Dismiss">&times;</button></div>';
    }
    unset($_SESSION['flash']);
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
}

function csrf_check(): void
{
    $sent = $_POST['csrf'] ?? '';
    if (!is_string($sent) || !hash_equals(csrf_token(), $sent)) {
        http_response_code(419);
        exit('Your session expired. Go back, reload the page and try again.');
    }
}

// ---------- Throttling (kept in the database so clearing cookies doesn't reset it) ----------
function client_ip(): string
{
    return substr((string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), 0, 45);
}

/** True when this IP has made too many failed attempts for $scope recently. */
function throttle_blocked(PDO $pdo, string $scope, int $limit = 6, int $window = 900): bool
{
    try {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM rate_limit WHERE scope = ? AND ip = ? AND created_at > ?');
        $stmt->execute([$scope, client_ip(), date('Y-m-d H:i:s', time() - $window)]);
        return (int)$stmt->fetchColumn() >= $limit;
    } catch (PDOException $e) {
        return false;   // table not created yet: the per-session limit still applies
    }
}

function throttle_fail(PDO $pdo, string $scope): void
{
    try {
        $pdo->prepare('INSERT INTO rate_limit (scope, ip) VALUES (?, ?)')->execute([$scope, client_ip()]);
        $pdo->prepare('DELETE FROM rate_limit WHERE created_at < ?')->execute([date('Y-m-d H:i:s', time() - 86400)]);
    } catch (PDOException $e) {
    }
}

function throttle_clear(PDO $pdo, string $scope): void
{
    try {
        $pdo->prepare('DELETE FROM rate_limit WHERE scope = ? AND ip = ?')->execute([$scope, client_ip()]);
    } catch (PDOException $e) {
    }
}

// ---------- Dates ----------
function today(): string
{
    return date('Y-m-d');
}

function valid_date(string $date): bool
{
    $d = DateTime::createFromFormat('Y-m-d', $date);
    return $d !== false && $d->format('Y-m-d') === $date;
}

function nights(string $in, string $out): int
{
    return (int)round((strtotime($out) - strtotime($in)) / 86400);
}

function add_days(string $date, int $days): string
{
    return date('Y-m-d', strtotime($date . ' ' . ($days >= 0 ? '+' : '') . $days . ' days'));
}

// ---------- Money helpers ----------
/** Raw subtotal before any approved discount = rooms x nights + pools x days + cottages/entrance + services. */
function reservation_gross_subtotal(PDO $pdo, int $reservationId): float
{
    $stmt = $pdo->prepare(
        'SELECT
            (SELECT COALESCE(SUM(rr.rate_applied), 0) FROM reservation_room rr WHERE rr.reservation_id = r.reservation_id)
              * DATEDIFF(r.check_out_date, r.check_in_date)
          + (SELECT COALESCE(SUM(rp.rate_applied), 0) FROM reservation_pool rp WHERE rp.reservation_id = r.reservation_id)
              * DATEDIFF(r.check_out_date, r.check_in_date)
          + (SELECT COALESCE(SUM(rc.cottage_rate * rc.quantity + rc.entrance_total), 0) FROM reservation_cottage rc WHERE rc.reservation_id = r.reservation_id)
          + (SELECT COALESCE(SUM(rs.price_charged), 0) FROM reservation_service rs WHERE rs.reservation_id = r.reservation_id)
          + (CASE WHEN r.booking_scope = \'Building\' AND r.building_id IS NOT NULL
                   AND NOT EXISTS (SELECT 1 FROM reservation_room rr2 WHERE rr2.reservation_id = r.reservation_id)
                  THEN COALESCE((SELECT b.exclusive_rate FROM building b WHERE b.building_id = r.building_id), 0)
                       * GREATEST(1, DATEDIFF(r.check_out_date, r.check_in_date))
                  ELSE 0 END)
          FROM reservation r WHERE r.reservation_id = ?'
    );
    $stmt->execute([$reservationId]);
    return round(max(0.0, (float)$stmt->fetchColumn()), 2);
}

/**
 * Philippine RA 9994 & BIR RR 7-2010 Pro-Rated Discount & VAT Split Calculator.
 * Regular rate is 12% VAT-inclusive. Even if the senior citizen is the primary booker/payor,
 * the 20% discount + 12% VAT exemption applies strictly to the personal pro-rated share of verified seniors.
 *
 * Formulas:
 *   VAT_Exclusive_Total   = Regular_Rate / 1.12
 *   Per_Pax_Base_Share    = VAT_Exclusive_Total / Total_Guests_In_Room
 *   Senior_Share_Total    = (Per_Pax_Base_Share * 0.80) * Verified_Senior_Count
 *   Regular_Share_Total   = (Per_Pax_Base_Share * 1.12) * Regular_Guest_Count
 *   Final_Discounted_Total = Senior_Share_Total + Regular_Share_Total
 */
function calculate_ra9994_discount(
    float $regularTotal,
    int $totalGuests,
    int $verifiedSeniorCount,
    float $downpaymentPaid = 0.0
): array {
    $regularTotal = round(max(0.0, $regularTotal), 2);
    $totalGuests  = max(1, $totalGuests);
    $seniors      = max(0, min($totalGuests, $verifiedSeniorCount));
    $regularPax   = $totalGuests - $seniors;

    $vatExclusiveTotal = $regularTotal / 1.12;
    $perPaxBaseShare   = $vatExclusiveTotal / $totalGuests;

    // Senior share: VAT-exempt base share minus 20% statutory discount
    $seniorBaseShare      = $perPaxBaseShare * $seniors;
    $seniorDiscountAmount = $seniorBaseShare * 0.20;
    $seniorShareTotal     = $seniorBaseShare * 0.80; // VAT-Exempt Sales billed

    // Regular companion share: VAT-exclusive base + 12% VAT
    $vatableSales      = $perPaxBaseShare * $regularPax;
    $vatAmount         = $vatableSales * 0.12;
    $regularShareTotal = $perPaxBaseShare * 1.12 * $regularPax;

    $finalDiscountedTotal = round($seniorShareTotal + $regularShareTotal, 2);
    $totalSavingsFromReg  = round(max(0.0, $regularTotal - $finalDiscountedTotal), 2);
    $rawBalance           = round($finalDiscountedTotal - $downpaymentPaid, 2);
    $remainingBalance     = max(0.0, $rawBalance);
    $overpaymentAmount    = $rawBalance < -0.004 ? round(abs($rawBalance), 2) : 0.0;

    return [
        'regular_total'          => $regularTotal,
        'total_guests'           => $totalGuests,
        'verified_senior_count'  => $seniors,
        'regular_guest_count'    => $regularPax,
        'vat_exclusive_total'    => round($vatExclusiveTotal, 2),
        'per_pax_base_share'     => round($perPaxBaseShare, 2),
        'vat_exempt_sales'       => round($seniorBaseShare, 2),
        'senior_discount_amount' => round($seniorDiscountAmount, 2),
        'senior_share_total'     => round($seniorShareTotal, 2),
        'vatable_sales'          => round($vatableSales, 2),
        'vat_amount'             => round($vatAmount, 2),
        'regular_share_total'    => round($regularShareTotal, 2),
        'final_discounted_total' => $finalDiscountedTotal,
        'total_savings'          => $totalSavingsFromReg,
        'downpayment_paid'       => round($downpaymentPaid, 2),
        'raw_balance'            => $rawBalance,
        'remaining_balance'      => $remainingBalance,
        'overpayment_amount'     => $overpaymentAmount,
        'needs_refund_or_credit' => $overpaymentAmount > 0.004,
    ];
}

/** Calculate PHP deduction for a single voucher row against a regular booking subtotal ($gross). */
function calculate_voucher_deduction(?array $voucher, float $gross): float
{
    if (!$voucher || $gross <= 0.004) {
        return 0.0;
    }
    $minSpend = (float)($voucher['min_spend'] ?? 0.0);
    if ($minSpend > 0.004 && $gross + 0.004 < $minSpend) {
        return 0.0;
    }
    $kind = (string)($voucher['discount_kind'] ?? 'percent');
    $val  = max(0.0, (float)($voucher['discount_value'] ?? 0.0));
    if ($kind === 'fixed') {
        return round(min($gross * 0.90, $val), 2);
    }
    $pct = min(90.0, $val);
    $amt = round($gross * $pct / 100, 2);
    $cap = isset($voucher['max_discount']) && $voucher['max_discount'] !== null ? (float)$voucher['max_discount'] : 0.0;
    if ($cap > 0.004) {
        $amt = min($amt, round($cap, 2));
    }
    return $amt;
}

/**
 * Rebuild reservation.total_amount, voucher deductions, and BIR split-billing fields from original subtotal.
 * Validated Resort & Platform Vouchers deduct immediately; Over-the-Counter Senior/PWD/Special discounts
 * deduct only upon front-desk/admin verification.
 */
function recalc_total(PDO $pdo, int $reservationId): void
{
    $gross = reservation_gross_subtotal($pdo, $reservationId);
    $st = $pdo->prepare(
        'SELECT resort_id, num_adults, num_children, num_guests,
                discount_type, discount_percent, discount_status,
                has_senior_claim, claimed_senior_count, verified_senior_count, senior_verification_status,
                resort_voucher_id, platform_voucher_id,
                required_downpayment
           FROM reservation WHERE reservation_id = ?'
    );
    $st->execute([$reservationId]);
    $row = $st->fetch() ?: [];

    // 1. Resort Voucher & Platform Voucher deductions
    $rvAmt = 0.0;
    $pvAmt = 0.0;
    $maxVoucherCap = round($gross * 0.90, 2);
    if (!empty($row['resort_voucher_id'])) {
        $vst = $pdo->prepare('SELECT * FROM voucher WHERE voucher_id = ?');
        $vst->execute([(int)$row['resort_voucher_id']]);
        if ($rv = $vst->fetch()) {
            $rvAmt = min($maxVoucherCap, calculate_voucher_deduction($rv, $gross));
        }
    }
    if (!empty($row['platform_voucher_id'])) {
        $vst = $pdo->prepare('SELECT * FROM voucher WHERE voucher_id = ?');
        $vst->execute([(int)$row['platform_voucher_id']]);
        if ($pv = $vst->fetch()) {
            $pvAmt = min(round(max(0.0, $maxVoucherCap - $rvAmt), 2), calculate_voucher_deduction($pv, $gross));
        }
    }
    $afterVouchers = round(max(0.0, $gross - $rvAmt - $pvAmt), 2);

    $totalGuests = max(1, (int)($row['num_guests'] ?? ((int)($row['num_adults'] ?? 1) + (int)($row['num_children'] ?? 0))));
    $discType    = (string)($row['discount_type'] ?? '');
    $discStatus  = (string)($row['discount_status'] ?? '');
    $srStatus    = (string)($row['senior_verification_status'] ?? '');
    $hasSrClaim  = (int)($row['has_senior_claim'] ?? 0) === 1 || in_array($discType, ['Senior', 'PWD'], true);
    $paidSoFar   = amount_paid($pdo, $reservationId);

    if ($hasSrClaim) {
        $claimedCnt   = max(1, min($totalGuests, (int)($row['claimed_senior_count'] ?: 1)));
        $isRejected   = ($srStatus === 'rejected' || $discStatus === 'Rejected');
        $isVerified   = ($srStatus === 'verified' || $discStatus === 'Approved');
        $effectiveCnt = $isRejected
            ? 0
            : ($isVerified
                ? max(1, min($totalGuests, (int)($row['verified_senior_count'] ?: $claimedCnt)))
                : $claimedCnt);
        $calc    = calculate_ra9994_discount($afterVouchers, $totalGuests, $effectiveCnt, $paidSoFar);
        $net     = $effectiveCnt > 0 ? $calc['final_discounted_total'] : $afterVouchers;
        $discAmt = $effectiveCnt > 0 ? $calc['total_savings'] : 0.0;

        $pdo->prepare(
            'UPDATE reservation
                SET resort_voucher_amount = ?,
                    platform_voucher_amount = ?,
                    discount_amount = ?,
                    vat_exempt_sales = ?,
                    vatable_sales = ?,
                    vat_amount = ?,
                    senior_discount_amount = ?,
                    overpayment_amount = ?,
                    total_amount = ?
              WHERE reservation_id = ?'
        )->execute([
            $rvAmt,
            $pvAmt,
            $discAmt,
            $calc['vat_exempt_sales'],
            $calc['vatable_sales'],
            $calc['vat_amount'],
            $calc['senior_discount_amount'],
            $calc['overpayment_amount'],
            $net,
            $reservationId,
        ]);
    } else {
        // Promotional / Special Offer percentage discount (or no OTC discount)
        $pct     = max(0.0, min(90.0, (float)($row['discount_percent'] ?? 0)));
        $discAmt = ($pct > 0 && in_array($discStatus, ['Pending', 'Approved'], true))
            ? round($afterVouchers * $pct / 100, 2)
            : 0.0;
        $net     = in_array($discStatus, ['Pending', 'Approved'], true) ? round(max(0.0, $afterVouchers - $discAmt), 2) : $afterVouchers;
        $vatable = round($net / 1.12, 2);
        $vatAmt  = round($net - $vatable, 2);
        $overpay = ($paidSoFar > $net + 0.004) ? round($paidSoFar - $net, 2) : 0.0;

        $pdo->prepare(
            'UPDATE reservation
                SET resort_voucher_amount = ?,
                    platform_voucher_amount = ?,
                    discount_amount = ?,
                    vat_exempt_sales = 0.00,
                    vatable_sales = ?,
                    vat_amount = ?,
                    senior_discount_amount = 0.00,
                    overpayment_amount = ?,
                    total_amount = ?
              WHERE reservation_id = ?'
        )->execute([$rvAmt, $pvAmt, $discAmt, $vatable, $vatAmt, $overpay, $net, $reservationId]);
    }

    // Online downpayment uses the discounted total ($net), and reverts automatically if counter ID verification fails.
    if (!empty($row['resort_id']) && (float)($row['required_downpayment'] ?? 0) > 0) {
        $rStmt = $pdo->prepare('SELECT online_payment_enabled, downpayment_percent FROM resort WHERE resort_id = ?');
        $rStmt->execute([(int)$row['resort_id']]);
        if ($rRow = $rStmt->fetch()) {
            $on    = (int)($rRow['online_payment_enabled'] ?? 1) === 1;
            $dpP   = $on ? max(0, min(100, (int)($rRow['downpayment_percent'] ?? 50))) : 0;
            $reqDp = ($on && $dpP > 0) ? ($dpP >= 100 ? $net : round($net * $dpP / 100, 2)) : 0.0;
            $pdo->prepare('UPDATE reservation SET required_downpayment = ? WHERE reservation_id = ?')
                ->execute([$reqDp, $reservationId]);
        }
    }
}

/** Amount received so far (paid minus refunded). */
/**
 * Can a guest cancel this booking online? It follows the resort's own terms: a switch (online cancellation allowed or not)
 * and how many days before check-in the last cancellation is. $b needs: status, check_in_date, allow_cancellation, free_cancel_days.
 * Returns: active (still a live booking), can (the button works), note (full sentence), short (one line for tables).
 */
function cancel_policy(array $b, float $paid): array
{
    $feePct = max(0, min(100, (int)($b['cancellation_fee_percent'] ?? 0)));
    $total  = max(0.0, (float)($b['total_amount'] ?? 0));
    $feeAmt = $feePct > 0 ? round($total * $feePct / 100, 2) : 0.0;
    $refund = max(0.0, round($paid - $feeAmt, 2));

    if (!in_array($b['status'] ?? '', ['Pending', 'Confirmed'], true)) {
        return [
            'active' => false, 'can' => false, 'note' => '', 'short' => '',
            'fee_percent' => $feePct, 'fee_amount' => $feeAmt, 'refund_amount' => $refund,
        ];
    }
    $days = max(0, (int)($b['free_cancel_days'] ?? 0));
    $last = add_days((string)$b['check_in_date'], -$days);
    $feeNote = $feePct > 0
        ? ' A ' . $feePct . '% cancellation fee (' . money($feeAmt) . ') applies per resort policy' . ($paid > 0.004 ? '; refundable amount is ' . money($refund) : '') . '.'
        : '';
    if ((int)($b['allow_cancellation'] ?? 1) !== 1) {
        return [
            'active' => true, 'can' => false,
            'note' => 'This resort does not take cancellations online. Please contact the resort to change or cancel this booking.' . $feeNote,
            'short' => 'Not cancellable online',
            'fee_percent' => $feePct, 'fee_amount' => $feeAmt, 'refund_amount' => $refund,
        ];
    }
    if (today() > $last) {
        return [
            'active' => true, 'can' => false,
            'note' => 'Online cancellation closed on ' . fdate($last) . ' (' . ($days === 0 ? 'the resort only allows it until the day before arrival' : plural($days, 'day') . ' before check-in')
                    . '). Please contact the resort.' . $feeNote,
            'short' => 'Cancellation closed ' . fdate($last),
            'fee_percent' => $feePct, 'fee_amount' => $feeAmt, 'refund_amount' => $refund,
        ];
    }
    if ($paid > 0.004) {
        return [
            'active' => true, 'can' => false,
            'note' => 'Full payment is on file for this booking.' . ($feePct > 0
                ? ' Per resort policy, a ' . $feePct . '% cancellation fee (' . money($feeAmt) . ') is deducted from the total, leaving ' . money($refund) . ' for refund. Please contact the resort to cancel and process your refund.'
                : ' Please contact the resort to cancel and arrange a full refund.'),
            'short' => $feePct > 0 ? ($feePct . '% cancel fee · Contact resort') : 'Contact resort to cancel',
            'fee_percent' => $feePct, 'fee_amount' => $feeAmt, 'refund_amount' => $refund,
        ];
    }
    return [
        'active' => true, 'can' => true,
        'note' => 'You can cancel online until ' . fdate($last) . ($days > 0 ? ' (' . plural($days, 'day') . ' before check-in)' : '') . '. Your rooms are released straight away.',
        'short' => 'Free to cancel until ' . fdate($last),
        'fee_percent' => $feePct, 'fee_amount' => $feeAmt, 'refund_amount' => $refund,
    ];
}

function amount_paid(PDO $pdo, int $reservationId): float
{
    $stmt = $pdo->prepare(
        "SELECT COALESCE(SUM(CASE payment_status WHEN 'Paid' THEN amount WHEN 'Refunded' THEN -amount ELSE 0 END), 0)
           FROM payment WHERE reservation_id = ?"
    );
    $stmt->execute([$reservationId]);
    return (float)$stmt->fetchColumn();
}


/** Inverted-pyramid display name: "Lastname, Firstname" or "Lastname, Firstname Middlename". */
function format_name_inv(string $last, string $first, ?string $middle = ''): string
{
    $l = trim($last);
    $f = trim($first);
    $m = trim((string)$middle);
    $fm = trim($f . ($m !== '' ? ' ' . $m : ''));
    if ($l !== '' && $fm !== '') {
        return $l . ', ' . $fm;
    }
    return $l !== '' ? $l : $fm;
}

/** Standard full name: "Firstname Middlename Lastname". */
function format_full_name(string $first, ?string $middle, string $last): string
{
    return implode(' ', array_filter([trim($first), trim((string)$middle), trim($last)], fn($s) => $s !== ''));
}

/**
 * Parse a comma-separated inverted-pyramid address into structured parts:
 * City, Barangay, Street / Drive, House / Building no. (+ optional Province).
 */
function address_parse(?string $address, ?string $province = null): array
{
    $raw = trim((string)$address);
    if ($raw === '') {
        return ['province' => trim((string)$province), 'city' => '', 'barangay' => '', 'street' => '', 'house' => ''];
    }
    $parts = array_map('trim', explode(',', $raw, 4));
    return [
        'province' => trim((string)$province),
        'city'     => $parts[0] ?? '',
        'barangay' => $parts[1] ?? '',
        'street'   => $parts[2] ?? '',
        'house'    => $parts[3] ?? '',
    ];
}

/**
 * Compose an inverted-pyramid address string ("City, Barangay, Street/Drive, House no.")
 * from structured POST fields (with fallback to a single legacy field).
 */
function address_compose(array $post, string $prefix = 'addr_', string $fallbackKey = 'address'): string
{
    $hasParts = array_key_exists($prefix . 'city', $post)
             || array_key_exists($prefix . 'barangay', $post)
             || array_key_exists($prefix . 'street', $post)
             || array_key_exists($prefix . 'house', $post);
    if (!$hasParts) {
        return trim((string)($post[$fallbackKey] ?? ''));
    }
    $parts = [];
    foreach (['city', 'barangay', 'street', 'house'] as $k) {
        $v = trim((string)($post[$prefix . $k] ?? ''));
        if ($v !== '') {
            $parts[] = $v;
        }
    }
    return implode(', ', $parts);
}

/**
 * Render structured Philippine address inputs:
 * Row 1: Province | City / Municipality
 * Row 2: Barangay | Street / Drive
 * Row 3: House / Lot / Bldg. no.
 */
function address_fields_html(array $parts, string $prefix = 'addr_', bool $requireComplete = false, bool $withProvince = true): string
{
    $req = $requireComplete ? ' required' : '';
    $p = h((string)($parts['province'] ?? ''));
    $c = h((string)($parts['city'] ?? ''));
    $b = h((string)($parts['barangay'] ?? ''));
    $s = h((string)($parts['street'] ?? ''));
    $n = h((string)($parts['house'] ?? ''));
    $igRaw = trim((string)($parts['island_group'] ?? ''));
    if ($igRaw === '' && $p !== '') {
        $igRaw = infer_island_group(null, (string)($parts['province'] ?? ''), (string)($parts['city'] ?? ''));
    }
    $ig = h($igRaw);
    $prefixBase = strpos((string)($_SERVER['SCRIPT_NAME'] ?? ''), '/admin/') !== false ? '../' : '';
    $geoSrc     = $prefixBase . 'assets/ph-geo.json';
    $brgySrc    = $prefixBase . 'ph_barangays.php';
    $px = h($prefix);
    $houseLbl = $requireComplete ? 'House / Lot / Bldg. no. <small class="muted">(optional)</small>' : 'House / Bldg. no. <small class="muted">(optional)</small>';
    $html = '<div class="grid-form two-col" data-ph-addr data-ph-prefix="' . $px . '" data-ph-src="' . h($geoSrc) . '" data-ph-brgy="' . h($brgySrc) . '">';
    if ($withProvince) {
        $html .= '<label><span>Province</span><input name="' . $px . 'province" list="' . $px . 'prov_list" data-ph-level="province" value="' . $p . '" maxlength="80" placeholder="Type or pick province…" autocomplete="address-level1"' . $req . '><datalist id="' . $px . 'prov_list"></datalist></label>';
    }
    $html .= '<label><span>City / Municipality</span><input name="' . $px . 'city" list="' . $px . 'city_list" data-ph-level="city" value="' . $c . '" maxlength="60" placeholder="Type or pick city / municipality…" autocomplete="address-level2"' . $req . '><datalist id="' . $px . 'city_list"></datalist></label>'
          . '<label><span>Barangay</span><input name="' . $px . 'barangay" list="' . $px . 'brgy_list" data-ph-level="barangay" value="' . $b . '" maxlength="60" placeholder="Type or pick barangay…" autocomplete="address-level3"' . $req . '><datalist id="' . $px . 'brgy_list"></datalist></label>'
          . '<label><span>Street / Drive</span><input name="' . $px . 'street" value="' . $s . '" maxlength="70" placeholder="e.g. RT Lim Blvd. / Station 1 Path" autocomplete="street-address"' . $req . '></label>'
          . '<label><span>' . $houseLbl . '</span><input name="' . $px . 'house" value="' . $n . '" maxlength="40" placeholder="e.g. #45 / Lot 12 / Km. 7"></label>'
          . '</div>';
    return $html;
}


/** Exact street-to-city address label for cards: e.g. "5 Gov. Avenue, Baliwasan, Zamboanga City" (no province/region). */
function address_short(?string $address, ?string $province = null): string
{
    $p = address_parse($address, $province);
    $streetLine = trim(implode(' ', array_filter([$p['house'], $p['street']], fn($v) => $v !== '')));
    $parts = array_values(array_filter([$streetLine, $p['barangay'], $p['city']], fn($v) => $v !== ''));
    return $parts ? implode(', ', $parts) : trim((string)$address);
}

/** Extract city/municipality from a resort row. */
function resort_city(array $r): string
{
    $p = address_parse((string)($r['location'] ?? ''), (string)($r['province'] ?? ''));
    return $p['city'] !== '' ? $p['city'] : trim((string)($r['location'] ?? ''));
}

/** Extract province from a resort row. */
function resort_province(array $r): string
{
    return trim((string)($r['province'] ?? ''));
}

/**
 * Score how well a resort matches a search query (resort name, city, province, barangay/location, region, or tagline).
 * Supports exact/substring matches, multi-word matches, and close typo matches (levenshtein/similar_text).
 * Returns 0 when unrelated.
 */
function resort_search_score(array $r, string $query): int
{
    $q = mb_strtolower(trim($query));
    if ($q === '') {
        return 1;
    }
    // Strip punctuation for cleaner matching (e.g. "Hannah's" vs "Hannahs", "El Nido, Palawan")
    $norm = static fn(string $s): string => trim((string)preg_replace('/\s+/', ' ', str_replace(["'", '’', ',', '.'], ['', '', ' ', ' '], mb_strtolower($s))));

    $qn       = $norm($q);
    $name     = $norm((string)($r['name'] ?? ''));
    $city     = $norm(resort_city($r));
    $prov     = $norm((string)($r['province'] ?? ''));
    $loc      = $norm((string)($r['location'] ?? ''));
    $reg      = $norm((string)($r['region'] ?? ''));
    $tag      = $norm((string)($r['tagline'] ?? ''));
    $slug     = $norm(str_replace('-', ' ', (string)($r['slug'] ?? '')));

    if ($qn === '') {
        return 1;
    }
    if ($name === $qn || $city === $qn || $prov === $qn) {
        return 100;
    }
    if (str_contains($city, $qn)) {
        return 90;
    }
    if (str_contains($name, $qn)) {
        return 85;
    }
    if (str_contains($prov, $qn)) {
        return 80;
    }
    if (str_contains($loc, $qn) || str_contains($reg, $qn) || str_contains($slug, $qn)) {
        return 65;
    }
    if (str_contains($tag, $qn)) {
        return 45;
    }

    // Multi-word query (e.g. "Zamboanga City" or "El Nido Palawan" or "Hannah Beach"): every token must match somewhere.
    $hay = trim("$name $city $prov $loc $reg $slug $tag");
    $tokens = array_values(array_filter(explode(' ', $qn), fn($t) => mb_strlen($t) >= 2));
    if (count($tokens) > 1) {
        $allHit = true;
        foreach ($tokens as $tok) {
            if (!str_contains($hay, $tok)) {
                $allHit = false;
                break;
            }
        }
        if ($allHit) {
            return 70;
        }
    }

    // Close / typo-tolerant matching against city, province, resort name, and location words
    $candidates = array_values(array_unique(array_filter(array_merge(
        [$name, $city, $prov],
        explode(' ', trim("$name $city $prov $loc $slug"))
    ), fn($w) => mb_strlen($w) >= 4)));

    $qLen = strlen($qn);
    if ($qLen >= 4) {
        foreach ($candidates as $cand) {
            $cLen = strlen($cand);
            if ($cLen < 4 || abs($cLen - $qLen) > 3) {
                continue;
            }
            $maxDist = $qLen >= 7 ? 2 : 1;
            if (levenshtein($qn, $cand) <= $maxDist) {
                return 30;
            }
            similar_text($qn, $cand, $pct);
            if ($pct >= 78.0) {
                return 25;
            }
        }
    }
    return 0;
}

/** True when a resort matches a destination query (city, province, region, or close match). */
function resort_matches_location(array $r, string $loc): bool
{
    $loc = trim($loc);
    if ($loc === '') {
        return true;
    }
    if (resort_search_score($r, $loc) > 0) {
        return true;
    }
    $parts = array_values(array_filter(array_map('trim', explode(',', $loc))));
    foreach ($parts as $pt) {
        if ($pt !== '' && resort_search_score($r, $pt) > 0) {
            return true;
        }
    }
    return false;
}

/** Distinct Philippine destinations ("City" => "City, Province") across active resorts. */
function destination_options(PDO $pdo): array
{
    $rows = $pdo->query('SELECT location, province FROM resort WHERE is_active = 1 AND archived_at IS NULL ORDER BY province, location')->fetchAll();
    $opts = [];
    foreach ($rows as $r) {
        $city = resort_city($r);
        if ($city === '') {
            continue;
        }
        $prov = resort_province($r);
        $label = $prov !== '' && strcasecmp($prov, $city) !== 0 ? ($city . ', ' . $prov) : $city;
        $opts[$city] = $label;
    }
    asort($opts, SORT_NATURAL | SORT_FLAG_CASE);
    return $opts;
}

/**
 * Render a combined searchable input + dropdown menu for Philippine destinations.
 * Allows typing any city/province OR picking from the dropdown list.
 */
function destination_combo_html(array $destOpts, string $value = '', array $opts = []): string
{
    $autoSubmit = !empty($opts['auto_submit']) ? '1' : '0';
    $nearLabel  = trim((string)($opts['near_label'] ?? ''));
    $displayVal = $value === '__near__' ? $nearLabel : $value;
    $html = '<div class="dest-combo" data-dest-combo data-auto-submit="' . $autoSubmit . '">'
          . '<input type="search" name="loc" value="' . h($displayVal) . '" placeholder="All Zamboanga City" aria-label="Destination (type or choose)" maxlength="80" autocomplete="off" data-dest-input>'
          . '<button type="button" class="dest-combo-btn" data-dest-toggle aria-label="Show destinations" aria-expanded="false">'
          . '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 9l6 6 6-6"/></svg>'
          . '</button>'
          . '<div class="dest-combo-menu" role="listbox" hidden>'
          . '<button type="button" class="dest-combo-opt' . ($value === '' ? ' is-selected' : '') . '" role="option" data-val="">All Zamboanga City</button>';
    if ($nearLabel !== '') {
        $html .= '<button type="button" class="dest-combo-opt' . ($value === '__near__' ? ' is-selected' : '') . '" role="option" data-val="' . h($nearLabel) . '">My location (' . h($nearLabel) . ')</button>';
    }
    foreach ($destOpts as $dKey => $dLabel) {
        $sel = ($value !== '' && strcasecmp($value, (string)$dKey) === 0) ? ' is-selected' : '';
        $html .= '<button type="button" class="dest-combo-opt' . $sel . '" role="option" data-val="' . h((string)$dKey) . '">' . h((string)$dLabel) . '</button>';
    }
    return $html . '</div></div>';
}

/** Signed-in guest's saved city & province (from guest.address + guest.province). */
function guest_saved_location(PDO $pdo): array
{
    $gid = (int)($_SESSION['guest_id'] ?? 0);
    if ($gid <= 0) {
        return ['city' => '', 'province' => '', 'label' => ''];
    }
    $st = $pdo->prepare('SELECT address, province FROM guest WHERE guest_id = ?');
    $st->execute([$gid]);
    $row = $st->fetch();
    if (!$row) {
        return ['city' => '', 'province' => '', 'label' => ''];
    }
    $p = address_parse((string)($row['address'] ?? ''), (string)($row['province'] ?? ''));
    $label = $p['city'] !== '' ? $p['city'] : $p['province'];
    return ['city' => $p['city'], 'province' => $p['province'], 'label' => $label];
}


/** Verified public URL for a building/pool photo stored under /assets, or '' if missing. */
function exclusive_photo_url(?string $rel): string
{
    $f = trim((string)$rel);
    if ($f === '' || !preg_match('#^[a-z0-9_\-]+/[a-z0-9_\-.]+\.(jpe?g|png|webp)$#i', $f)) {
        return '';
    }
    $full = __DIR__ . '/../assets/' . $f;
    return is_file($full) ? ('assets/' . $f . '?v=' . filemtime($full)) : '';
}


/** Save or clear a platform_setting key/value pair. */
function platform_setting_set(PDO $pdo, string $key, ?string $value): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO platform_setting (setting_key, setting_value) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
    );
    $stmt->execute([$key, $value]);
}


/**
 * Public URL for the main landing page background photo (with cache-busting query string),
 * checking the Super admin's uploaded hero image first, then assets/landing.jpg, or '' if none.
 */
function platform_hero_url(string $prefix = ''): string
{
    global $config;
    $custom = trim((string)($config['platform_hero_image'] ?? ''));
    if ($custom === 'none') {
        return '';
    }
    if ($custom !== '' && preg_match('#^[a-z0-9_\-]+(/[a-z0-9_\-.]+)?\.(jpe?g|png|webp)$#i', $custom)) {
        $full = __DIR__ . '/../assets/' . $custom;
        if (is_file($full)) {
            return $prefix . 'assets/' . $custom . '?v=' . filemtime($full);
        }
    }
    $default = __DIR__ . '/../assets/landing.jpg';
    if (is_file($default)) {
        return $prefix . 'assets/landing.jpg?v=' . filemtime($default);
    }
    return '';
}


/**
 * Return the same-origin previous page URL from HTTP_REFERER (ignoring reloads of the current page
 * and any excluded scripts), falling back to $fallback when opened directly.
 */
function back_url(string $fallback, array $skipScripts = []): string
{
    $curReq  = (string)($_SERVER['REQUEST_URI'] ?? '');
    $curPath = (string)parse_url($curReq, PHP_URL_PATH);
    $curBase = strtolower(basename($curPath));
    $skip    = array_merge(['logout.php'], array_map('strtolower', $skipScripts));
    $curKey  = $curReq !== '' ? $curReq : $curPath;

    $cachedOrFallback = static function () use ($curKey, $fallback, $skip): string {
        if (session_status() === PHP_SESSION_ACTIVE && $curKey !== '' && !empty($_SESSION['back_cache'][$curKey])) {
            $saved     = (string)$_SESSION['back_cache'][$curKey];
            $savedBase = strtolower(basename((string)parse_url($saved, PHP_URL_PATH)));
            if (!in_array($savedBase, $skip, true)) {
                return $saved;
            }
        }
        return $fallback;
    };

    $ref = (string)($_SERVER['HTTP_REFERER'] ?? '');
    if ($ref === '') {
        return $cachedOrFallback();
    }
    $host        = (string)($_SERVER['HTTP_HOST'] ?? '');
    $refHost     = (string)parse_url($ref, PHP_URL_HOST);
    $refPort     = parse_url($ref, PHP_URL_PORT);
    $refHostPort = $refHost . ($refPort ? ':' . $refPort : '');
    if ($refHost !== '' && strcasecmp($refHost, $host) !== 0 && strcasecmp($refHostPort, $host) !== 0) {
        return $cachedOrFallback();
    }
    $refPath = (string)parse_url($ref, PHP_URL_PATH);
    if ($refPath === '') {
        return $cachedOrFallback();
    }
    $refBase = strtolower(basename($refPath));
    if (in_array($refBase, $skip, true)) {
        return $cachedOrFallback();
    }
    $refQuery = (string)parse_url($ref, PHP_URL_QUERY);
    $refReq   = $refPath . ($refQuery !== '' ? '?' . $refQuery : '');
    if ($refReq === $curReq) {
        return $cachedOrFallback();
    }
    if ($refBase === $curBase) {
        if ($curBase === 'room.php') {
            parse_str($refQuery, $rq);
            $sameItem = (($rq['exclusive'] ?? '') === ($_GET['exclusive'] ?? ''))
                     && ((string)($rq['target'] ?? '') === (string)($_GET['target'] ?? ''))
                     && ((string)($rq['id'] ?? '') === (string)($_GET['id'] ?? ''))
                     && ((string)($rq['cottage'] ?? '') === (string)($_GET['cottage'] ?? ''));
            if ($sameItem) {
                return $cachedOrFallback();
            }
        } else {
            return $cachedOrFallback();
        }
    }
    if (session_status() === PHP_SESSION_ACTIVE && $curKey !== '') {
        $_SESSION['back_cache'] = $_SESSION['back_cache'] ?? [];
        $_SESSION['back_cache'][$curKey] = $refReq;
        if (count($_SESSION['back_cache']) > 25) {
            $_SESSION['back_cache'] = array_slice($_SESSION['back_cache'], -25, null, true);
        }
    }
    return $refReq;
}

/** Record an admin/staff/support-mode action to the persistent activity_log table. */
function audit_log(PDO $pdo, array $staffMember, string $action, string $summary, string $targetType = '', ?int $targetId = null, ?int $resortId = null): void
{
    try {
        global $resort;
        $rid = $resortId !== null ? $resortId : (isset($resort['resort_id']) ? (int)$resort['resort_id'] : null);
        if ($rid !== null && $rid <= 0) {
            $rid = null;
        }
        $pdo->prepare(
            'INSERT INTO activity_log (resort_id, staff_id, staff_name, staff_level, is_support_mode, action, target_type, target_id, summary, ip_address)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $rid,
            isset($staffMember['staff_id']) ? (int)$staffMember['staff_id'] : null,
            mb_substr((string)($staffMember['full_name'] ?? 'System'), 0, 120),
            mb_substr((string)($staffMember['level'] ?? 'staff'), 0, 20),
            !empty($staffMember['in_support']) ? 1 : 0,
            mb_substr($action, 0, 60),
            $targetType !== '' ? mb_substr($targetType, 0, 40) : null,
            $targetId,
            mb_substr($summary, 0, 255),
            mb_substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45) ?: null,
        ]);
    } catch (Throwable $e) {
        error_log('[resort] audit_log failed: ' . $e->getMessage());
    }
}

/** Neutralize spreadsheet formula injection (=, +, -, @, tab, CR) before writing a CSV cell. */
function csv_safe($value): string
{
    $s = (string)$value;
    if ($s !== '' && preg_match('/^[=+\-@\t\r]/', $s)) {
        return "'" . $s;
    }
    return $s;
}

/** Stream a UTF-8 CSV download with BOM and exit cleanly. */
function send_csv(string $filename, array $headers, array $rows): void
{
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', $filename) . '"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, $headers);
    foreach ($rows as $row) {
        fputcsv($out, array_map('csv_safe', $row));
    }
    fclose($out);
    exit;
}

/** Determine Philippine island group (Luzon, Visayas, Mindanao) from region, province, or address text. */
function infer_island_group(?string $region, ?string $province = null, ?string $location = null): string
{
    $hay = strtolower(trim(($region ?? '') . ' ' . ($province ?? '') . ' ' . ($location ?? '')));
    if (preg_match('/visayas|region\s*(vi|vii|viii)\b|\bnir\b|aklan|antique|capiz|guimaras|iloilo|negros|bohol|cebu|siquijor|biliran|leyte|samar|boracay|panglao/i', $hay)) {
        return 'Visayas';
    }
    if (preg_match('/mindanao|zamboanga|region\s*(ix|x|xi|xii|xiii)\b|caraga|barmm|davao|soccsksargen|basilan|sulu|tawi|bukidnon|camiguin|lanao|misamis|cotabato|sarangani|sultan|agusan|dinagat|surigao|maguindanao|siargao/i', $hay)) {
        return 'Mindanao';
    }
    return 'Luzon';
}

/** True for any Super admin (single Zamboanga City platform scope). */
function is_main_super(array $staff): bool
{
    return !empty($staff['is_platform']);
}

/** No regional split: platform is scoped to Zamboanga City. */
function super_island_scope(array $staff): ?string
{
    return null;
}
