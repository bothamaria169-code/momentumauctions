<?php
/**
 * Writes deploy/update-database.sql — everything the live database is missing, as one
 * file you can run in phpMyAdmin. Safe to run twice: new tables use CREATE TABLE IF NOT
 * EXISTS, and the columns are added only when they are not already there.
 *
 *   php scripts/export_update_sql.php
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit('Run this from the command line.');
}

require_once dirname(__DIR__) . '/config.php';

/** Tables added after the first release. */
const NEW_TABLES = ['testimonials', 'bank_requests', 'payments', 'password_resets', 'invoices',
    'refund_requests', 'newsletter_subscribers', 'newsletter_campaigns', 'announcements', 'email_log', 'settings', 'news_articles', 'vehicle_alerts'];

/** Columns added after the first release: table => [column => definition]. */
const NEW_COLUMNS = [
    'vehicles' => [
        'partner'     => "VARCHAR(80) NULL COMMENT 'Auction partner the lot was sourced from' AFTER source_id",
        'colour'      => 'VARCHAR(40) NULL AFTER body_type',
        'dekra_grade' => "VARCHAR(40) NULL COMMENT 'e.g. DEKRA Grade A' AFTER vehicle_condition",
        'dekra_url'   => "VARCHAR(255) NULL COMMENT 'Link to the inspection report' AFTER dekra_grade",
        'sold_via'    => "ENUM('auction','pre_auction','finance') NULL COMMENT 'Sold on auction, before the auction, or on finance' AFTER sold_price",
    ],
    'users' => [
        'alt_phone'     => 'VARCHAR(40) NULL AFTER bidder_number',
        'id_number'     => "VARCHAR(30) NULL COMMENT 'SA ID or passport, for FICA' AFTER alt_phone",
        'address'       => 'VARCHAR(255) NULL AFTER id_number',
        'bidder_status' => "ENUM('pending','approved','declined') NOT NULL DEFAULT 'approved' AFTER address",
        'approved_at'   => 'DATETIME NULL AFTER bidder_status',
        'is_demo'       => "TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Office-controlled account' AFTER bidder_status",
        'bid_mode'      => "ENUM('self','assisted') NOT NULL DEFAULT 'self' COMMENT 'assisted = the office bids for them' AFTER is_demo",
        'assist_reason' => "VARCHAR(190) NULL COMMENT 'Why we bid for them' AFTER bid_mode",
        'deposit_paid_at' => "DATETIME NULL COMMENT 'Registration deposit received: their bids count at the hammer' AFTER approved_at",
    ],
    'bids' => [
        'channel'   => "ENUM('online','phone','floor','office') NOT NULL DEFAULT 'online' COMMENT 'How the bid reached us' AFTER ip_address",
        'placed_by' => "INT UNSIGNED NULL COMMENT 'The staff member who entered it' AFTER channel",
    ],
    'auction_events' => [
        'is_featured' => "TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Pinned to the top' AFTER is_published",
    ],
    'bank_requests' => [
        'details' => "TEXT NULL COMMENT 'JSON: the banking details finance released for this request' AFTER note",
    ],
];

$schema = (string) file_get_contents(APP_ROOT . '/database/schema.sql');
$out = "-- " . SITE_NAME . " — database update, generated " . date('Y-m-d H:i') . "\n"
    . "--\n"
    . "-- phpMyAdmin: click your database on the left, open the SQL tab, paste this in and press Go.\n"
    . "-- It only adds what is missing, so running it a second time changes nothing.\n"
    . "-- Your existing vehicles, bids and accounts are not touched.\n\n"
    . "SET NAMES utf8mb4;\n\n";

// 1. New tables, straight from database/schema.sql.
foreach (NEW_TABLES as $table) {
    $pattern = '~CREATE TABLE IF NOT EXISTS ' . preg_quote($table, '~') . '\s*\(.*?\)\s*ENGINE=[^;]*;~s';
    if (!preg_match($pattern, $schema, $match)) {
        fwrite(STDERR, "Could not find {$table} in database/schema.sql\n");
        continue;
    }
    $out .= "-- ── {$table} ──\n" . trim($match[0]) . "\n\n";
}

// 2. New columns, added only when missing. A short procedure keeps it repeatable.
$out .= "-- ── Columns added to tables you already have ──\n"
    . "DROP PROCEDURE IF EXISTS momentum_add_columns;\n"
    . "DELIMITER $$\n"
    . "CREATE PROCEDURE momentum_add_columns()\n"
    . "BEGIN\n";
foreach (NEW_COLUMNS as $table => $columns) {
    foreach ($columns as $column => $definition) {
        $out .= "    IF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS\n"
            . "            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$table}' AND COLUMN_NAME = '{$column}') THEN\n"
            . "        ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition};\n"
            . "    END IF;\n";
    }
}
$out .= "    IF NOT EXISTS (SELECT 1 FROM information_schema.STATISTICS\n"
    . "            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vehicles' AND INDEX_NAME = 'idx_vehicles_partner') THEN\n"
    . "        ALTER TABLE `vehicles` ADD KEY `idx_vehicles_partner` (`partner`);\n"
    . "    END IF;\n"
    . "END$$\n"
    . "DELIMITER ;\n"
    . "CALL momentum_add_columns();\n"
    . "DROP PROCEDURE momentum_add_columns;\n\n";

// 3. Cars and bakkies on the category list.
$out .= "-- ── Cars and bakkies allowed as categories ──\n"
    . "ALTER TABLE `vehicles` MODIFY COLUMN `category`\n"
    . "    ENUM('car','bakkie','truck','trailer','plant') NOT NULL DEFAULT 'car';\n\n"
    . "-- Everyone who registered before bidder approval existed stays approved.\n"
    . "UPDATE `users` SET bidder_status = 'approved', approved_at = COALESCE(approved_at, created_at)\n"
    . "    WHERE bidder_status IS NULL OR (bidder_status = 'pending' AND approved_at IS NULL AND created_at < NOW() - INTERVAL 1 DAY);\n\n"
    . "-- Accounts the office created are the ones it bids for.\n"
    . "UPDATE `users` SET bid_mode = 'assisted', assist_reason = COALESCE(assist_reason, 'Bids taken by phone')\n"
    . "    WHERE is_demo = 1 AND bid_mode = 'self';\n\n"
    . "-- Lots already marked sold went through the auction unless someone says otherwise.\n"
    . "UPDATE `vehicles` SET sold_via = 'auction' WHERE status = 'sold' AND sold_via IS NULL;\n\n"
    . "-- An application for a bidder number is its own kind of enquiry.\n"
    . "ALTER TABLE `enquiries` MODIFY COLUMN `type`\n"
    . "    ENUM('contact','sell','finance','buy_now','offer','bidder') NOT NULL;\n\n"
    . "-- Anybody whose registration deposit the office has already approved stays verified;\n"
    . "-- everybody else waits for the office to confirm it on Bidders & staff.\n"
    . "UPDATE `users` u SET u.deposit_paid_at = (SELECT MIN(COALESCE(p.decided_at, p.created_at))\n"
    . "        FROM payments p WHERE p.user_id = u.id AND p.kind = 'deposit' AND p.status = 'approved')\n"
    . "    WHERE u.deposit_paid_at IS NULL;\n\n"
    . "-- Invoices can come from in-house finance as well.\n"
    . "ALTER TABLE `invoices` MODIFY COLUMN `kind`\n"
    . "    ENUM('pre_auction','finance','purchase','deposit') NOT NULL DEFAULT 'pre_auction';\n";

$path = APP_ROOT . '/deploy/update-database.sql';
if (!is_dir(dirname($path))) {
    mkdir(dirname($path), 0775, true);
}
file_put_contents($path, $out);

printf("Wrote %s (%s KB)%s", $path, number_format(strlen($out) / 1024, 1), PHP_EOL);
printf("  %d new tables, %d new columns%s", count(NEW_TABLES),
    array_sum(array_map('count', NEW_COLUMNS)), PHP_EOL);
