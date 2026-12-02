<?php
/**
 * TikTok: photo-carousel posts through the Content Posting API.
 *
 * Set up in Admin → Social media → TikTok: the app's client key and secret from
 * developers.tiktok.com, then "Connect TikTok" (admin/tiktok-connect.php) to log in as the
 * Momentum TikTok account. Access tokens last a day and are refreshed here by themselves with
 * the refresh token, which lasts a year.
 *
 * Two modes (setting social_tiktok_mode):
 *   - inbox  — the carousel lands in the TikTok app's inbox; someone taps it, adds music and
 *              posts it publicly. Works from day one.
 *   - direct — posts straight to the profile. Until TikTok has audited the app, TikTok only
 *              allows this to a private account, with the post visible to the account alone.
 *
 * TikTok only fetches photos from a domain we have proved we own, so photos are handed over
 * through social-photo.php on this site rather than straight from ImageKit. The domain is
 * proved with the file TikTok asks for, served by tiktok-verify.php.
 */
declare(strict_types=1);

const TIKTOK_API = 'https://open.tiktokapis.com/v2/';
const TIKTOK_SCOPES = ['user.info.basic', 'video.publish', 'video.upload'];

/** @return array{client_key: string, client_secret: string, access_token: string, refresh_token: string, expires: int, open_id: string, name: string, mode: string} */
function tiktok_config(): array
{
    return [
        'client_key'    => trim(setting('social_tiktok_client_key')),
        'client_secret' => trim(setting('social_tiktok_client_secret')),
        'access_token'  => trim(setting('social_tiktok_access_token')),
        'refresh_token' => trim(setting('social_tiktok_refresh_token')),
        'expires'       => (int) setting('social_tiktok_expires', '0'),
        'open_id'       => trim(setting('social_tiktok_open_id')),
        'name'          => trim(setting('social_tiktok_name')),
        'mode'          => setting('social_tiktok_mode', 'inbox') === 'direct' ? 'direct' : 'inbox',
    ];
}

/** Must be listed exactly under Login Kit → Redirect URI in the TikTok developer portal. */
function tiktok_redirect_uri(): string
{
    return absolute_url('admin/tiktok-connect.php');
}

/**
 * Calls the TikTok API: a JSON body with a user token, or a form (the OAuth token endpoint).
 *
 * @return array<string, mixed>
 */
function tiktok_request(string $path, ?array $json = null, string $token = '', ?array $form = null): array
{
    $handle = curl_init(TIKTOK_API . $path);
    $headers = [];
    $options = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_CONNECTTIMEOUT => 15];
    if ($token !== '') {
        $headers[] = 'Authorization: Bearer ' . $token;
    }
    // No body at all means a GET (user/info); otherwise a form or a JSON POST.
    if ($form !== null) {
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        $options[CURLOPT_POST] = true;
        $options[CURLOPT_POSTFIELDS] = http_build_query($form);
    } elseif ($json !== null) {
        $headers[] = 'Content-Type: application/json; charset=UTF-8';
        $options[CURLOPT_POST] = true;
        $options[CURLOPT_POSTFIELDS] = json_encode($json ?: new stdClass(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
    $options[CURLOPT_HTTPHEADER] = $headers;
    curl_setopt_array($handle, $options);
    $body = (string) curl_exec($handle);
    $error = curl_error($handle);
    curl_close($handle);
    if ($error !== '') {
        return ['error' => ['code' => 'network', 'message' => $error]];
    }
    return json_decode($body, true) ?: ['error' => ['code' => 'bad_reply', 'message' => mb_substr($body, 0, 150)]];
}

/** The error in a TikTok reply, in words, or '' when it went through. */
function tiktok_error(array $reply): string
{
    // The OAuth endpoint answers {error, error_description}; the others {error: {code, message}}.
    if (isset($reply['error']) && is_string($reply['error']) && $reply['error'] !== '') {
        return $reply['error'] . ': ' . ($reply['error_description'] ?? '');
    }
    $code = (string) ($reply['error']['code'] ?? 'ok');
    return $code === 'ok' ? '' : $code . ': ' . ($reply['error']['message'] ?? '');
}

/** Stores the tokens from an OAuth reply (a new connection, or a refresh). */
function tiktok_save_tokens(array $reply): void
{
    set_setting('social_tiktok_access_token', (string) $reply['access_token']);
    if (!empty($reply['refresh_token'])) {
        set_setting('social_tiktok_refresh_token', (string) $reply['refresh_token']);
    }
    set_setting('social_tiktok_expires', (string) (time() + (int) ($reply['expires_in'] ?? 86400)));
    if (!empty($reply['open_id'])) {
        set_setting('social_tiktok_open_id', (string) $reply['open_id']);
    }
}

/** A working access token, refreshed first when it is about to run out. '' when that fails. */
function tiktok_token(string &$error = ''): string
{
    $c = tiktok_config();
    if ($c['access_token'] !== '' && $c['expires'] > time() + 600) {
        return $c['access_token'];
    }
    $reply = tiktok_request('oauth/token/', null, '', [
        'client_key'    => $c['client_key'],
        'client_secret' => $c['client_secret'],
        'grant_type'    => 'refresh_token',
        'refresh_token' => $c['refresh_token'],
    ]);
    if (empty($reply['access_token'])) {
        $error = 'TikTok would not refresh the login (' . (tiktok_error($reply) ?: 'no token') . '). Press Connect TikTok again.';
        return '';
    }
    tiktok_save_tokens($reply);
    return (string) $reply['access_token'];
}

/**
 * The same photo, served from this site (social-photo.php), because TikTok only pulls from a
 * domain we have verified. Photos already on this site pass straight through.
 */
/**
 * Text cut to TikTok's limits, which count UTF-16 units (an emoji counts as two), with
 * control characters and broken UTF-8 removed. Cuts never split an emoji in half.
 */
function tiktok_text(string $text, int $max): string
{
    $text = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', mb_convert_encoding($text, 'UTF-8', 'UTF-8'));
    $out = '';
    $units = 0;
    foreach (mb_str_split($text) as $char) {
        $size = strlen(mb_convert_encoding($char, 'UTF-16LE', 'UTF-8')) / 2;
        if ($units + $size > $max) {
            break;
        }
        $out .= $char;
        $units += $size;
    }
    return trim($out);
}

function tiktok_photo_url(string $url): string
{
    $endpoint = function_exists('imagekit_endpoint') ? imagekit_endpoint() : '';
    if ($endpoint === '' || !str_starts_with($url, $endpoint . '/')) {
        return $url;
    }
    $file = (string) parse_url(substr($url, strlen($endpoint) + 1), PHP_URL_PATH);
    return absolute_url('social-photo.php') . '?f=' . rawurlencode($file);
}

/**
 * Posts a photo carousel to TikTok.
 *
 * @param list<string> $photos
 * @return array{ok: bool, id: string, error: string}
 */
function social_post_tiktok(array $photos, string $caption): array
{
    $error = '';
    $token = tiktok_token($error);
    if ($token === '') {
        return ['ok' => false, 'id' => '', 'error' => $error];
    }
    $c = tiktok_config();
    $direct = $c['mode'] === 'direct';
    $title = tiktok_text(trim(strtok($caption, "\n") ?: 'Momentum Auctions'), 90);
    $postInfo = ['title' => $title !== '' ? $title : 'Momentum Auctions', 'description' => tiktok_text($caption, 4000)];

    if ($direct) {
        // Post with the most public privacy level this account allows (SELF_ONLY until audited).
        $creator = tiktok_request('post/publish/creator_info/query/', [], $token);
        if (($message = tiktok_error($creator)) !== '') {
            return ['ok' => false, 'id' => '', 'error' => $message];
        }
        $levels = (array) ($creator['data']['privacy_level_options'] ?? []);
        $postInfo['privacy_level'] = in_array('PUBLIC_TO_EVERYONE', $levels, true) ? 'PUBLIC_TO_EVERYONE' : (string) ($levels[0] ?? 'SELF_ONLY');
        $postInfo['auto_add_music'] = true;
        $postInfo['disable_comment'] = false;
    }

    $send = static fn(array $info): array => tiktok_request('post/publish/content/init/', [
        'media_type'  => 'PHOTO',
        'post_mode'   => $direct ? 'DIRECT_POST' : 'MEDIA_UPLOAD',
        'post_info'   => $info,
        'source_info' => [
            'source'            => 'PULL_FROM_URL',
            'photo_images'      => array_map('tiktok_photo_url', array_slice($photos, 0, 35)),
            'photo_cover_index' => 0,
        ],
    ], $token);
    $reply = $send($postInfo);
    // "post info is empty or incorrect": try once more with plain text, no emoji or symbols.
    if (str_contains(tiktok_error($reply), 'invalid_params')) {
        $plain = static fn(string $s, int $max): string => tiktok_text(trim((string) preg_replace('/[^\p{L}\p{N}\s.,:;\'"!?()\/&+\-]+/u', '', $s)), $max);
        $reply = $send(['title' => $plain($postInfo['title'], 90) ?: 'Momentum Auctions',
            'description' => $plain($caption, 2000)] + array_diff_key($postInfo, ['title' => 1, 'description' => 1]));
    }
    if (($message = tiktok_error($reply)) !== '') {
        return ['ok' => false, 'id' => '', 'error' => 'photos: ' . $message];
    }
    $id = (string) ($reply['data']['publish_id'] ?? '');
    return ['ok' => $id !== '', 'id' => $id, 'error' => $id === '' ? 'TikTok gave no publish id' : ''];
}
