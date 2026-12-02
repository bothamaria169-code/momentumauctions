<?php
/**
 * Admin → Social media → Connect TikTok: logs into TikTok as the Momentum account and stores
 * the tokens the daily posts use. See includes/social-tiktok.php.
 */
require_once dirname(__DIR__) . '/config.php';
require_admin();

$c = tiktok_config();
if ($c['client_key'] === '' || $c['client_secret'] === '') {
    flash('error', 'Save the TikTok client key and client secret first.');
    redirect(url('admin/social.php') . '#tiktok');
}

// Leaving for TikTok.
if (input('code') === '' && input('error') === '') {
    $state = bin2hex(random_bytes(16));
    $_SESSION['tiktok_state'] = $state;
    redirect('https://www.tiktok.com/v2/auth/authorize/?' . http_build_query([
        'client_key'    => $c['client_key'],
        'scope'         => implode(',', TIKTOK_SCOPES),
        'response_type' => 'code',
        'redirect_uri'  => tiktok_redirect_uri(),
        'state'         => $state,
    ]));
}

// Back from TikTok.
$expected = (string) ($_SESSION['tiktok_state'] ?? '');
unset($_SESSION['tiktok_state']);
if ($expected === '' || !hash_equals($expected, input('state'))) {
    flash('error', 'That TikTok connection had expired. Please press Connect TikTok again.');
    redirect(url('admin/social.php') . '#tiktok');
}
if (input('error') !== '') {
    flash('error', 'TikTok connection cancelled: ' . input('error_description', input('error')));
    redirect(url('admin/social.php') . '#tiktok');
}

$reply = tiktok_request('oauth/token/', null, '', [
    'client_key'    => $c['client_key'],
    'client_secret' => $c['client_secret'],
    'code'          => input('code'),
    'grant_type'    => 'authorization_code',
    'redirect_uri'  => tiktok_redirect_uri(),
]);
if (empty($reply['access_token'])) {
    flash('error', 'TikTok did not give us access: ' . (tiktok_error($reply) ?: 'no token came back'));
    redirect(url('admin/social.php') . '#tiktok');
}
tiktok_save_tokens($reply);

$scopes = explode(',', (string) ($reply['scope'] ?? ''));
$missing = array_diff(['video.publish', 'video.upload'], $scopes);

$user = tiktok_request('user/info/?fields=open_id,display_name', null, (string) $reply['access_token']);
$name = (string) ($user['data']['user']['display_name'] ?? '');
set_setting('social_tiktok_name', mb_substr($name, 0, 120));
set_setting('social_auto_tiktok', '1');

flash($missing ? 'error' : 'success', 'Connected to TikTok' . ($name !== '' ? ' as ' . $name : '') . '.'
    . ($missing ? ' But TikTok did not grant ' . implode(' and ', $missing) . ' — add the Content Posting API to the app and connect again.'
                : ' Press "Post lot of the day now" to send a test carousel.'));
redirect(url('admin/social.php') . '#tiktok');
