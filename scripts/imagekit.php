<?php
/**
 * Puts the site's photos on ImageKit.
 *
 *   php scripts/imagekit.php          link, upload the site pictures, then move every lot photo
 *   php scripts/imagekit.php link     only point old-site lots at the ImageKit copies they already have
 *   php scripts/imagekit.php status   how many photos are still to go
 *
 * Resumable: run it again after a failure and it carries on. The same move runs from
 * Admin → Partner stock → Copy the next batch, for hosting without SSH.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/config.php';
@set_time_limit(0);

$mode = $argv[1] ?? 'all';
$say = static function (string $line): void {
    echo $line, PHP_EOL;
};

$linked = imagekit_link_existing();
if ($linked > 0) {
    $say("Pointed {$linked} old-site photos at their ImageKit copies.");
}
if ($mode === 'link') {
    exit(0);
}
if ($mode === 'status' || !imagekit_ready()) {
    $say(imagekit_ready()
        ? number_format(imagekit_waiting()) . ' lot photos are not in your ImageKit library yet.'
        : 'ImageKit is not set up. Add IMAGEKIT_PRIVATE_KEY, IMAGEKIT_PUBLIC_KEY and IMAGEKIT_URL_ENDPOINT to .env.');
    exit(imagekit_ready() ? 0 : 1);
}

imagekit_upload_assets($say);
do {
    $result = imagekit_transfer(120, 600, $say);
} while ($result['left'] > 0 && $result['moved'] > 0);
exit($result['left'] > 0 ? 1 : 0);
