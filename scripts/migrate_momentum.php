<?php
/**
 * Brings the data of the old Momentum Auctions site across into this system.
 *
 * The old site keeps its own database (momentum_auction locally, momentumauctions_database
 * on cPanel); this script only READS it, so it stays as it is for a rollback. Rows keep their
 * old ids, so old links such as auction.php?id=7 still find their vehicle.
 *
 *   php scripts/migrate_momentum.php --from=momentum_auction
 *   php scripts/migrate_momentum.php --from=momentum_auction --fresh
 *   php scripts/migrate_momentum.php --from=momentum_auction --relist-at="2026-12-10 10:00"
 *
 * Options
 *   --from=NAME        the old database (required). Same server and login as DB_* in .env,
 *                      unless --from-user / --from-pass are given.
 *   --fresh            empty the tables this script fills first (users included). Run it on a
 *                      new database only.
 *   --relist-at=WHEN   lots still unsold go into a new weekly auction whose first lot closes at
 *                      WHEN, closing 2 minutes apart. Without it every lot keeps its old times
 *                      and the auction autopilot deals with the ones that already closed.
 *   --pretend          count what would be copied, change nothing.
 *
 * Running it twice is harmless: every row is matched on its id and updated.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/config.php';
require_once APP_ROOT . '/includes/momentum-import.php';

$opts = getopt('', ['from:', 'from-user:', 'from-pass:', 'fresh', 'relist-at:', 'pretend']);
$from = (string) ($opts['from'] ?? '');
if (!preg_match('/^[A-Za-z0-9_]+$/', $from)) {
    fwrite(STDERR, "Say which database to read from, e.g. --from=momentum_auction\n");
    exit(1);
}
if ($from === DB_NAME) {
    fwrite(STDERR, "--from must be the OLD database, not " . DB_NAME . " (the one in .env).\n");
    exit(1);
}
$pretend = isset($opts['pretend']);

$old = new PDO(
    sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', DB_HOST, DB_PORT, $from),
    (string) ($opts['from-user'] ?? DB_USER),
    (string) ($opts['from-pass'] ?? DB_PASS),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);

momentum_import($old, [
    'fresh'     => isset($opts['fresh']),
    'relist_at' => (string) ($opts['relist-at'] ?? ''),
    'pretend'   => $pretend,
], static function (string $line): void {
    echo $line, "\n";
});
