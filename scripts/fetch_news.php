<?php
/**
 * Refreshes the automotive news from the publishers' feeds.
 *
 *   php scripts/fetch_news.php
 *
 * The site also refreshes itself whenever the interval has passed, so this is only
 * needed if you would rather drive it from a cron job.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit('Run this from the command line.');
}

require_once dirname(__DIR__) . '/config.php';
require_once APP_ROOT . '/includes/news.php';

$started = microtime(true);
$stats = news_refresh();

printf("%d feed(s), %d article(s) seen, %d new, %d updated, %d preview image(s) found (%.1fs)%s",
    $stats['feeds'], $stats['found'], $stats['added'], $stats['updated'], $stats['images'],
    microtime(true) - $started, PHP_EOL);
foreach ($stats['errors'] as $error) {
    echo '  ! ', $error, PHP_EOL;
}
