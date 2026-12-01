<?php
/**
 * The weekly results card as a picture anyone can open (careers candidates share it).
 * Sold prices show only when the office chose to post them (Admin → Promo pictures) or the
 * site shows sold prices anyway. See includes/weekly-results.php.
 */
require_once __DIR__ . '/config.php';
$png = weekly_results_image(sold_prices_visible() || setting('results_prices', '0') === '1');
if (!$png) {
    http_response_code(404);
    exit;
}
header('Content-Type: image/png');
header('Cache-Control: public, max-age=3600');
if (input('download') !== '') {
    header('Content-Disposition: attachment; filename="momentum-results-' . date('Y-m-d') . '.png"');
}
readfile($png);
