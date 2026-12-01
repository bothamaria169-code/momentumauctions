<?php
/**
 * Answers TikTok's domain check: /tiktokXXXXXXXX.txt (rewritten here by .htaccess and
 * router.php) returns the text saved in Admin → Social media → TikTok. A file in the web
 * root would not survive the Git deploy, which only copies PHP files.
 */
require_once __DIR__ . '/config.php';

$asked = basename((string) ($_GET['file'] ?? ''));
$saved = trim(setting('social_tiktok_verify_file'));
if ($saved === '' || !hash_equals($saved, $asked)) {
    http_response_code(404);
    exit('Not found');
}
header('Content-Type: text/plain; charset=utf-8');
echo trim(setting('social_tiktok_verify_content'));
