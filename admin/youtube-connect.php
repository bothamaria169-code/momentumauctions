<?php
/**
 * Admin → Social media → Connect YouTube: logs into Google as the owner of the Momentum channel
 * and stores the refresh token the daily Shorts use. See includes/social-youtube.php.
 */
require_once dirname(__DIR__) . '/config.php';
require_admin();

$google = google_login_config();
if ($google['client_id'] === '' || $google['client_secret'] === '') {
    flash('error', 'Set up the Google client ID and secret first (Admin → Marketing → Login with Google).');
    redirect(url('admin/social.php') . '#youtube');
}

// Leaving for Google. access_type=offline and prompt=consent make Google hand over a
// refresh token every time, so a reconnect always works.
if (input('code') === '' && input('error') === '') {
    $state = bin2hex(random_bytes(16));
    $_SESSION['youtube_state'] = $state;
    redirect(GOOGLE_AUTH_URL . '?' . http_build_query([
        'client_id'     => $google['client_id'],
        'redirect_uri'  => youtube_redirect_uri(),
        'response_type' => 'code',
        'scope'         => implode(' ', YOUTUBE_SCOPES),
        'access_type'   => 'offline',
        'prompt'        => 'consent',
        'state'         => $state,
    ]));
}

// Back from Google.
$expected = (string) ($_SESSION['youtube_state'] ?? '');
unset($_SESSION['youtube_state']);
if ($expected === '' || !hash_equals($expected, input('state'))) {
    flash('error', 'That YouTube connection had expired. Please press Connect YouTube again.');
    redirect(url('admin/social.php') . '#youtube');
}
if (input('error') !== '') {
    flash('error', 'YouTube connection cancelled: ' . input('error'));
    redirect(url('admin/social.php') . '#youtube');
}

$reply = google_http(GOOGLE_TOKEN_URL, [
    'code'          => input('code'),
    'client_id'     => $google['client_id'],
    'client_secret' => $google['client_secret'],
    'redirect_uri'  => youtube_redirect_uri(),
    'grant_type'    => 'authorization_code',
]);
if (empty($reply['access_token']) || empty($reply['refresh_token'])) {
    flash('error', 'Google did not give us access: ' . ($reply['error_description'] ?? $reply['error'] ?? 'no refresh token came back'));
    redirect(url('admin/social.php') . '#youtube');
}
youtube_save_tokens($reply);

$channels = google_http('https://www.googleapis.com/youtube/v3/channels?part=snippet&mine=true', null, (string) $reply['access_token']);
$channel = (string) ($channels['items'][0]['snippet']['title'] ?? '');
set_setting('social_youtube_channel', mb_substr($channel, 0, 120));
set_setting('social_auto_youtube', '1');

flash($channel !== '' ? 'success' : 'error', $channel !== ''
    ? 'Connected to the YouTube channel "' . $channel . '". Press "Post lot of the day now" to upload a test Short.'
    : 'Connected, but that Google account has no YouTube channel yet. Create the channel on youtube.com and connect again.');
redirect(url('admin/social.php') . '#youtube');
