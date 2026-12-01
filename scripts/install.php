<?php
/**
 * Creates the database, its tables and a staff admin account.
 *
 *   php scripts/install.php
 *   php scripts/install.php --fresh                                  drop and recreate the database
 *   php scripts/install.php --admin-email=you@momentumauctions.co.za --admin-password=secret
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/config.php';

$opts = getopt('', ['fresh', 'admin-email:', 'admin-password:']);

if (!preg_match('/^[A-Za-z0-9_]+$/', DB_NAME)) {
    fwrite(STDERR, "DB_NAME may only contain letters, numbers and underscores.\n");
    exit(1);
}

try {
    $server = new PDO(
        sprintf('mysql:host=%s;port=%s;charset=utf8mb4', DB_HOST, DB_PORT),
        DB_USER,
        DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
} catch (PDOException $e) {
    fwrite(STDERR, 'Could not connect to MySQL — is it running in XAMPP? ' . $e->getMessage() . "\n");
    exit(1);
}

if (isset($opts['fresh'])) {
    $server->exec('DROP DATABASE IF EXISTS `' . DB_NAME . '`');
    echo 'Dropped database ' . DB_NAME . "\n";
}
$server->exec('CREATE DATABASE IF NOT EXISTS `' . DB_NAME . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
echo 'Database ' . DB_NAME . " ready\n";

$pdo = db();
$schema = (string) preg_replace('/^\s*--.*$/m', '', (string) file_get_contents(APP_ROOT . '/database/schema.sql'));
foreach (preg_split('/;\s*(?:\R|$)/', $schema) ?: [] as $statement) {
    if (trim($statement) !== '') {
        $pdo->exec($statement);
    }
}
echo "Tables created\n";

foreach (['uploads/vehicles', 'uploads/enquiries', 'uploads/finance', 'database/seed'] as $dir) {
    if (!is_dir(APP_ROOT . '/' . $dir)) {
        mkdir(APP_ROOT . '/' . $dir, 0775, true);
    }
}

$email = strtolower(trim((string) ($opts['admin-email'] ?? company_email())));
$password = isset($opts['admin-password']) ? (string) $opts['admin-password'] : null;

$find = $pdo->prepare('SELECT id FROM users WHERE email = ?');
$find->execute([$email]);
$existingId = $find->fetchColumn();

if ($existingId && $password === null) {
    echo "Admin {$email} already exists (pass --admin-password to reset it)\n";
    exit(0);
}

$password ??= substr(strtr(base64_encode(random_bytes(12)), '+/=', 'kMq'), 0, 14);
$hash = password_hash($password, PASSWORD_DEFAULT);

if ($existingId) {
    $pdo->prepare("UPDATE users SET password_hash = ?, role = 'admin', status = 'active' WHERE id = ?")
        ->execute([$hash, (int) $existingId]);
} else {
    $pdo->prepare("INSERT INTO users (first_name, last_name, email, phone, password_hash, role) VALUES ('Momentum', 'Admin', ?, ?, ?, 'admin')")
        ->execute([$email, COMPANY_PHONE, $hash]);
    // No bidder number for the admin: the numbers (00004532 onwards) are for buyers.
}

echo "Admin login: {$email} / {$password}\n";
