<?php
/**
 * Hands a lot photo from ImageKit over from this domain: TikTok only pulls photos from a
 * domain we have verified with them (see includes/social-tiktok.php).
 *
 *   social-photo.php?f=vehicles/30/afrit-side-tipper.jpg
 *
 * Only files under our own ImageKit endpoint: images, always as a 1080 px JPEG, or with
 * video=1 the weekly video from /social-videos as ImageKit's MP4 of it.
 */
require_once __DIR__ . '/config.php';

$file = (string) ($_GET['f'] ?? '');
$video = ($_GET['video'] ?? '') === '1';
$endpoint = function_exists('imagekit_endpoint') ? imagekit_endpoint() : '';
// Photos anywhere on our ImageKit; videos (the weekly video, as ImageKit's MP4) only from /social-videos.
$allowed = $video ? '~^social-videos/[A-Za-z0-9_.\-]+\.avi$~' : '~^[A-Za-z0-9/_.\-]+\.(jpe?g|png|webp)$~i';
if ($endpoint === '' || str_contains($file, '..') || !preg_match($allowed, $file)) {
    http_response_code(404);
    exit('Not found');
}

$handle = curl_init($endpoint . '/' . $file . ($video ? '/ik-video.mp4' : '?tr=w-1080,f-jpg'));
curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_FOLLOWLOCATION => true]);
$body = (string) curl_exec($handle);
$status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
curl_close($handle);

if ($status !== 200 || $body === '') {
    http_response_code(404);
    exit('Not found');
}
header('Content-Type: ' . ($video ? 'video/mp4' : 'image/jpeg'));
header('Content-Length: ' . strlen($body));
header('Cache-Control: public, max-age=86400');
echo $body;
