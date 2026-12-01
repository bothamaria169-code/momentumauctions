<?php
/**
 * YouTube Shorts: a vertical slideshow video of the lot (includes/social-video.php), uploaded
 * to the Momentum channel through the YouTube Data API.
 *
 * Uses the same Google Cloud project and OAuth client as "Login with Google" (Admin →
 * Marketing); that project also needs the YouTube Data API v3 switched on and
 * admin/youtube-connect.php added as a redirect URI. "Connect YouTube" stores a refresh
 * token; access tokens (an hour each) are fetched from it here as needed.
 */
declare(strict_types=1);

require_once __DIR__ . '/social-video.php';

const YOUTUBE_SCOPES = ['https://www.googleapis.com/auth/youtube.upload', 'https://www.googleapis.com/auth/youtube.readonly'];

/** @return array{refresh_token: string, access_token: string, expires: int, channel: string, privacy: string} */
function youtube_config(): array
{
    $privacy = setting('social_youtube_privacy', 'public');
    return [
        'refresh_token' => trim(setting('social_youtube_refresh_token')),
        'access_token'  => trim(setting('social_youtube_access_token')),
        'expires'       => (int) setting('social_youtube_expires', '0'),
        'channel'       => trim(setting('social_youtube_channel')),
        'privacy'       => in_array($privacy, ['public', 'unlisted', 'private'], true) ? $privacy : 'public',
    ];
}

/** Must be added to the Google OAuth client's Authorised redirect URIs. */
function youtube_redirect_uri(): string
{
    return absolute_url('admin/youtube-connect.php');
}

/** Stores the tokens from Google's token reply. */
function youtube_save_tokens(array $reply): void
{
    set_setting('social_youtube_access_token', (string) $reply['access_token']);
    set_setting('social_youtube_expires', (string) (time() + (int) ($reply['expires_in'] ?? 3600)));
    if (!empty($reply['refresh_token'])) {
        set_setting('social_youtube_refresh_token', (string) $reply['refresh_token']);
    }
}

/** A working access token, fetched with the refresh token when needed. '' when that fails. */
function youtube_token(string &$error = ''): string
{
    $c = youtube_config();
    if ($c['access_token'] !== '' && $c['expires'] > time() + 300) {
        return $c['access_token'];
    }
    $google = google_login_config();
    $reply = google_http(GOOGLE_TOKEN_URL, [
        'client_id'     => $google['client_id'],
        'client_secret' => $google['client_secret'],
        'refresh_token' => $c['refresh_token'],
        'grant_type'    => 'refresh_token',
    ]);
    if (empty($reply['access_token'])) {
        $error = 'Google would not renew the YouTube login (' . ($reply['error_description'] ?? $reply['error'] ?? 'no token') . '). Press Connect YouTube again.';
        return '';
    }
    youtube_save_tokens($reply);
    return (string) $reply['access_token'];
}

/**
 * Uploads a video file (resumable upload: one call for the details, one for the file).
 *
 * @return array{ok: bool, id: string, error: string}
 */
function youtube_upload(string $file, string $title, string $description, array $tags, string $privacy, string $token): array
{
    $meta = json_encode([
        'snippet' => [
            'title'       => mb_substr($title, 0, 100),
            'description' => mb_substr($description, 0, 4900),
            'tags'        => array_slice($tags, 0, 15),
            'categoryId'  => '2',   // Autos & Vehicles
        ],
        'status' => ['privacyStatus' => $privacy, 'selfDeclaredMadeForKids' => false],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    $location = '';
    $handle = curl_init('https://www.googleapis.com/upload/youtube/v3/videos?uploadType=resumable&part=snippet,status');
    curl_setopt_array($handle, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $meta,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 60,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . $token,
            'Content-Type: application/json; charset=UTF-8',
            'X-Upload-Content-Type: video/x-msvideo',
            'X-Upload-Content-Length: ' . filesize($file),
        ],
        CURLOPT_HEADERFUNCTION => static function ($curl, string $header) use (&$location): int {
            if (stripos($header, 'Location:') === 0) {
                $location = trim(substr($header, 9));
            }
            return strlen($header);
        },
    ]);
    $body = (string) curl_exec($handle);
    curl_close($handle);
    if ($location === '') {
        $reply = json_decode($body, true) ?: [];
        return ['ok' => false, 'id' => '', 'error' => 'YouTube refused the upload: ' . youtube_error($reply, $body)];
    }

    $in = fopen($file, 'rb');
    $handle = curl_init($location);
    curl_setopt_array($handle, [
        CURLOPT_PUT            => true,
        CURLOPT_INFILE         => $in,
        CURLOPT_INFILESIZE     => filesize($file),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 600,
        CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $token, 'Content-Type: video/x-msvideo'],
    ]);
    $body = (string) curl_exec($handle);
    $error = curl_error($handle);
    curl_close($handle);
    fclose($in);
    if ($error !== '') {
        return ['ok' => false, 'id' => '', 'error' => 'Upload interrupted: ' . $error];
    }
    $reply = json_decode($body, true) ?: [];
    $id = (string) ($reply['id'] ?? '');
    return ['ok' => $id !== '', 'id' => $id, 'error' => $id === '' ? 'YouTube said: ' . youtube_error($reply, $body) : ''];
}

/**
 * YouTube's error in words. Its message alone is often just "Unauthorized"; the reason code
 * says what is actually wrong, so the common ones are explained.
 */
function youtube_error(array $reply, string $body): string
{
    $message = (string) ($reply['error']['message'] ?? mb_substr($body, 0, 150));
    $reason = (string) ($reply['error']['errors'][0]['reason'] ?? '');
    $explained = [
        'youtubeSignupRequired' => 'the Google account that was connected has no YouTube channel of its own. If the Momentum channel '
            . 'is a brand channel, press Connect YouTube again and choose the Momentum channel (not your personal account) when Google asks; '
            . 'otherwise create the channel on youtube.com first.',
        'accessNotConfigured'   => 'the YouTube Data API v3 is not switched on in the Google Cloud project (APIs & Services → Library).',
        'insufficientPermissions' => 'the YouTube upload permission was not granted. Press Connect YouTube again and leave every box ticked.',
        'quotaExceeded'         => 'the day\'s YouTube upload allowance is used up; it resets at midnight Pacific time.',
        'uploadLimitExceeded'   => 'the channel has reached YouTube\'s upload limit for today.',
    ];
    return $message . ($reason !== '' ? ' (' . $reason . ')' : '') . (isset($explained[$reason]) ? ' — ' . $explained[$reason] : '');
}

/**
 * Builds the Short for a post and uploads it.
 *
 * @param list<array<string, mixed>> $lots
 * @return array{ok: bool, id: string, error: string}
 */
function social_post_youtube(array $lots, string $kind, string $caption): array
{
    $caption = social_with_register($caption, 'youtube');
    $error = '';
    $token = youtube_token($error);
    if ($token === '') {
        return ['ok' => false, 'id' => '', 'error' => $error];
    }
    $video = video_build($lots, $kind);
    if (!$video['ok']) {
        return ['ok' => false, 'id' => '', 'error' => 'Could not make the video: ' . $video['error']];
    }
    $lot = $lots[0];
    [, $amount] = video_price($lot);
    $title = $kind === 'closing'
        ? 'Closing soon: ' . count($lots) . ' lots on auction at Momentum #Shorts'
        : vehicle_title($lot) . ' — ' . $amount . ' on auction #Shorts';
    $tags = array_values(array_filter(['Momentum Auctions', 'auction', 'South Africa', (string) ($lot['make'] ?? ''),
        (string) ($lot['model'] ?? ''), ucfirst((string) ($lot['category'] ?? '')) . ' for sale', 'vehicle auction']));
    try {
        return youtube_upload($video['path'], $title, $caption . "\n\n#Shorts", $tags, youtube_config()['privacy'], $token);
    } finally {
        @unlink($video['path']);
    }
}

/**
 * Builds the website showcase Short (video_build_showcase) and uploads it. Pressed by hand
 * from Admin → Social media; it is not part of the daily schedule.
 *
 * @return array{ok: bool, id: string, error: string}
 */
function social_youtube_showcase(): array
{
    $error = '';
    $token = youtube_token($error);
    if ($token === '') {
        return ['ok' => false, 'id' => '', 'error' => $error];
    }
    $video = video_build_showcase();
    if (!$video['ok']) {
        return ['ok' => false, 'id' => '', 'error' => 'Could not make the video: ' . $video['error']];
    }
    $site = absolute_url('');
    $description = "Buy cars, bakkies, trucks, trailers and plant on auction — online, from your phone.\n\n"
        . "1. Browse the live auctions\n2. Pick a lot: photos and full specs\n3. Register and bid\n"
        . "4. Questions? Call " . COMPANY_PHONE . " or WhatsApp us. Viewing every Wednesday at our Randfontein warehouse.\n\n"
        . "Bid now: " . $site . "\n\n#MomentumAuctions #Auction #CarsForSale #TrucksForSale #SouthAfrica #Shorts";
    try {
        $result = youtube_upload($video['path'], 'How to buy on auction at Momentum — cars, bakkies, trucks & plant #Shorts',
            $description, ['Momentum Auctions', 'vehicle auction', 'South Africa', 'cars for sale', 'trucks for sale', 'online auction'],
            youtube_config()['privacy'], $token);
    } finally {
        @unlink($video['path']);
    }
    social_log('youtube', 'showcase', null, $result, 'Website showcase Short');
    return $result;
}