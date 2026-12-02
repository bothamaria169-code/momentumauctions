<?php
/**
 * Clears the sample data left behind while the new features were being built and tested.
 *
 * It removes the two example bidders the office was shown bidding for, every bid they
 * placed, and puts back the handful of lots that were marked sold only to show the
 * three sold routes on the Sold page. Your real stock, bidders and bids are not touched.
 *
 *   php scripts/clear_test_data.php            show what would change
 *   php scripts/clear_test_data.php --apply    make the changes
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit('Run this from the command line.');
}

require_once dirname(__DIR__) . '/config.php';
require_once APP_ROOT . '/includes/assisted-bidders.php';

$apply = in_array('--apply', array_slice($argv, 1), true);
$pdo = db();

echo ($apply ? 'Clearing' : 'Checking') . " the sample data…\n\n";

// ── The example bidders ───────────────────────────────────────
$examples = $pdo->query("SELECT id, bidder_number, first_name, last_name, email,
        (SELECT COUNT(*) FROM bids b WHERE b.user_id = users.id) AS bids
    FROM users
    WHERE email IN ('gertruidavanwyk@" . OFFICE_MAIL_DOMAIN . "', 'pieter.nel.test@example.com')")->fetchAll();

echo "Example bidders: " . count($examples) . "\n";
foreach ($examples as $row) {
    echo "  {$row['bidder_number']} {$row['first_name']} {$row['last_name']} — {$row['bids']} bid(s)\n";
    if ($apply) {
        $result = assisted_delete((int) $row['id']);
        if (!$result['ok']) {
            // The one with a real e-mail is not an office account, so remove it directly.
            $lots = $pdo->prepare('SELECT DISTINCT vehicle_id FROM bids WHERE user_id = ?');
            $lots->execute([(int) $row['id']]);
            $touched = $lots->fetchAll(PDO::FETCH_COLUMN);
            $pdo->prepare('DELETE FROM bids WHERE user_id = ?')->execute([(int) $row['id']]);
            $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([(int) $row['id']]);
            assisted_recalculate($touched);
        }
    }
}

// ── The lots marked sold to demonstrate the three routes ──────
$sold = $pdo->query("SELECT id, stock_code, make, model, sold_via FROM vehicles
    WHERE status = 'sold' AND bid_count = 0 AND sold_at >= NOW() - INTERVAL 7 DAY")->fetchAll();

echo "\nLots marked sold with no bids on them: " . count($sold) . "\n";
foreach ($sold as $row) {
    echo "  {$row['stock_code']} {$row['make']} {$row['model']} ({$row['sold_via']})\n";
}
if ($apply && $sold) {
    $ids = implode(',', array_map(static fn($r) => (int) $r['id'], $sold));
    $pdo->exec("UPDATE vehicles SET status = 'active', sold_price = NULL, sold_via = NULL, sold_at = NULL
        WHERE id IN ({$ids})");
}

echo "\n" . ($apply
    ? "Done. The sample data is gone.\n"
    : "Nothing changed. Run it again with --apply to clear these.\n");
