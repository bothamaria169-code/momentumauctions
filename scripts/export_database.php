<?php
/**
 * Writes a phpMyAdmin-ready copy of the database (all tables + data) for web hosting.
 *
 *   php scripts/export_database.php
 *   php scripts/export_database.php --out=deploy/momentum-database.sql --admin-password=secret
 *
 * --admin-password sets the admin account password in the exported file only (the local
 * database is untouched). The file has no CREATE DATABASE or USE statements, so it imports
 * into whichever database is selected in phpMyAdmin.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/config.php';

$opts = getopt('', ['out:', 'admin-password:', 'local-photos']);
$out = (string) ($opts['out'] ?? APP_ROOT . '/deploy/momentum-database.sql');
$adminHash = isset($opts['admin-password']) ? password_hash((string) $opts['admin-password'], PASSWORD_DEFAULT) : null;

// Parents before children, so the file also imports with foreign key checks switched on.
//
// settings, announcements and testimonials come along because they are the office's own
// work rather than anything the code can regenerate: the home page figures, the lending
// rules, the e-mail switches, the scrolling messages and the published reviews. Leaving
// them out put the home page back to zeroes on a fresh install.
$tables = ['users', 'auction_events', 'vehicles', 'vehicle_images', 'bids', 'watchlist',
    'enquiries', 'enquiry_files', 'import_runs', 'settings', 'announcements', 'testimonials'];

$pdo = db();

// Photos are not shipped in the site zip: every row is exported pointing at an online copy
// (ImageKit, or the partner's own image server), so the zip stays a few megabytes and every lot
// looks right the moment the site goes live. Admin → Partner stock then moves anything not yet
// on ImageKit there. A row with no online copy keeps its local path, and its folder is listed in
// local-photo-dirs.txt so build-deploy.ps1 ships it. --local-photos exports the local paths as they are.
$remotePhotos = !isset($opts['local-photos']);
$localDirs = [];

$schema = (string) preg_replace('/^\s*--.*$/m', '', (string) file_get_contents(APP_ROOT . '/database/schema.sql'));
$schema = trim((string) preg_replace("/\n{3,}/", "\n\n", str_replace("\r\n", "\n", $schema)));

$sql = '-- ' . SITE_NAME . ' database, exported ' . date('Y-m-d H:i') . "\n"
    . "-- phpMyAdmin: click your (empty) database on the left, open Import, choose this file, click Import.\n"
    . "-- Importing again replaces the Momentum tables in that database.\n\n"
    . "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\n\n";
foreach (array_reverse($tables) as $table) {
    $sql .= "DROP TABLE IF EXISTS `{$table}`;\n";
}
$sql .= "\n{$schema}\n\n";

$counts = [];
foreach ($tables as $table) {
    $rows = $pdo->query("SELECT * FROM `{$table}` ORDER BY 1")->fetchAll();
    $counts[$table] = count($rows);
    if (!$rows) {
        continue;
    }
    if ($table === 'vehicle_images') {
        $swapped = 0;
        foreach ($rows as &$row) {
            $path = (string) $row['path'];
            $sourceUrl = (string) ($row['source_url'] ?? '');
            if (preg_match('~^https?://~i', $path)) {
                continue;
            }
            if (!$remotePhotos || $sourceUrl === '') {
                $localDirs[dirname($path)] = true;
                continue;
            }
            $original = imagekit_original($sourceUrl);
            if (imagekit_is_imagekit($original)) {
                $row['path'] = imagekit_variant($original, IMAGEKIT_FULL);
                $row['thumb_path'] = imagekit_variant($original, IMAGEKIT_THUMB);
            } else {
                $row['path'] = $sourceUrl;
                $row['thumb_path'] = str_replace('c_limit,w_1200', 'c_limit,w_640', $sourceUrl);
            }
            $swapped++;
        }
        unset($row);
        $counts['vehicle_images (as online links)'] = $swapped;
        $counts['vehicle_images (still local)'] = count(array_filter($rows, static fn(array $r): bool => !preg_match('~^https?://~i', (string) $r['path'])));
    }
    // A password or key never travels in a file that gets emailed around. The SMTP
    // password belongs in .env on the server; if one has found its way into settings,
    // it stays behind.
    if ($table === 'settings') {
        $rows = array_values(array_filter($rows, static fn(array $row): bool
            => !preg_match('~pass|secret|key|token~i', (string) $row['name'])
                // Left out so MAIL_ENABLED in the server's .env decides; Admin → Email can still switch it.
                && $row['name'] !== 'mail_enabled'));
        $counts['settings'] = count($rows);
        if (!$rows) {
            continue;
        }
    }
    if ($table === 'users' && $adminHash !== null) {
        foreach ($rows as &$row) {
            if ($row['role'] === 'admin') {
                $row['password_hash'] = $adminHash;
                $row['last_login_at'] = null;
            }
        }
        unset($row);
    }
    $columns = '`' . implode('`, `', array_keys($rows[0])) . '`';
    $sql .= "-- {$table}: " . count($rows) . " rows\n";
    foreach (array_chunk($rows, 100) as $chunk) {
        $values = array_map(
            static fn(array $row): string => '(' . implode(', ', array_map(
                static fn($value): string => match (true) {
                    $value === null                   => 'NULL',
                    is_int($value), is_float($value) => (string) $value,
                    default                           => $pdo->quote((string) $value),
                },
                $row
            )) . ')',
            $chunk
        );
        $sql .= "INSERT INTO `{$table}` ({$columns}) VALUES\n" . implode(",\n", $values) . ";\n";
    }
    $sql .= "\n";
}
$sql .= "SET FOREIGN_KEY_CHECKS = 1;\n";

if (!is_dir(dirname($out))) {
    mkdir(dirname($out), 0775, true);
}
file_put_contents($out, $sql);

// Tell build-deploy.ps1 which photo folders it still has to ship.
ksort($localDirs);
file_put_contents(dirname($out) . '/local-photo-dirs.txt', implode("
", array_keys($localDirs)));
@unlink(dirname($out) . '/partner-photo-dirs.txt');

// phpMyAdmin imports a gzipped file as it is, and it uploads in a fraction of the time.
file_put_contents($out . '.gz', gzencode($sql, 9));

printf("Wrote %s (%s KB)\n", $out, number_format(strlen($sql) / 1024, 1));
foreach ($counts as $table => $count) {
    printf("  %-15s %d rows\n", $table, $count);
}
