<?php
/**
 * Admin → Social media → Connect with Facebook.
 *
 * Replaces copying tokens out of the Graph API Explorer by hand. The admin logs into
 * Facebook, allows the Momentum app to post for the Page, and we:
 *   1. swap the code for a user token, then for a long-lived (60-day) user token;
 *   2. ask /me/accounts for the Pages they manage — a Page token fetched with a long-lived
 *      user token never expires, which is what the daily cron needs;
 *   3. save the Page ID, its token and the linked Instagram Business account ID.
 * Someone who manages more than one Page picks which one on admin/social.php.
 */
require_once dirname(__DIR__) . '/config.php';
require_admin();

$meta = social_meta_config();
if ($meta['app_id'] === '' || $meta['app_secret'] === '') {
    flash('error', 'Save the Meta app ID and app secret first.');
    redirect(url('admin/social.php'));
}

// Choosing between Pages after a connect that found several.
if (is_post() && input('action') === 'pick') {
    require_csrf();
    $pages = $_SESSION['social_meta_pages'] ?? [];
    $page = $pages[input('page')] ?? null;
    if (!$page) {
        flash('error', 'That Page was not in the list. Please connect again.');
        redirect(url('admin/social.php'));
    }
    unset($_SESSION['social_meta_pages']);
    social_meta_save_page($page);
    redirect(url('admin/social.php'));
}

// Leaving for Facebook.
if (input('code') === '' && input('error') === '') {
    $state = bin2hex(random_bytes(16));
    $_SESSION['social_meta_state'] = $state;
    redirect('https://www.facebook.com/' . SOCIAL_GRAPH_VERSION . '/dialog/oauth?' . http_build_query([
        'client_id'     => $meta['app_id'],
        'redirect_uri'  => social_meta_redirect_uri(),
        'state'         => $state,
        'response_type' => 'code',
    ] + ($meta['config_id'] !== ''
        ? ['config_id' => $meta['config_id']]
        : ['scope' => implode(',', SOCIAL_META_SCOPES)])));
}

// Back from Facebook.
$expected = (string) ($_SESSION['social_meta_state'] ?? '');
unset($_SESSION['social_meta_state']);
if ($expected === '' || !hash_equals($expected, input('state'))) {
    flash('error', 'That Facebook connection had expired. Please press Connect with Facebook again.');
    redirect(url('admin/social.php'));
}
if (input('error') !== '') {
    flash('error', 'Facebook connection cancelled: ' . input('error_description', input('error')));
    redirect(url('admin/social.php'));
}

$short = social_graph_get('oauth/access_token', [
    'client_id'     => $meta['app_id'],
    'client_secret' => $meta['app_secret'],
    'redirect_uri'  => social_meta_redirect_uri(),
    'code'          => input('code'),
]);
$long = empty($short['access_token']) ? $short : social_graph_get('oauth/access_token', [
    'grant_type'        => 'fb_exchange_token',
    'client_id'         => $meta['app_id'],
    'client_secret'     => $meta['app_secret'],
    'fb_exchange_token' => $short['access_token'],
]);
if (empty($long['access_token'])) {
    flash('error', 'Facebook did not give us access: ' . social_graph_error($long));
    redirect(url('admin/social.php'));
}

// A login that did not grant posting rights would save a token that fails on every post with
// "…must be granted before impersonating a user's page" — stop here and say what is missing.
$check = social_meta_token_check((string) $long['access_token']);
if ($check['valid'] && $check['missing']) {
    flash('error', 'Not connected: ' . social_meta_token_report($check));
    redirect(url('admin/social.php') . '#connect');
}

$accounts = social_graph_get('me/accounts', [
    'fields'       => 'id,name,access_token,instagram_business_account{id,username}',
    'limit'        => 50,
    'access_token' => $long['access_token'],
]);
$pages = [];
foreach ($accounts['data'] ?? [] as $row) {
    if (!empty($row['id']) && !empty($row['access_token'])) {
        $pages[(string) $row['id']] = [
            'id'        => (string) $row['id'],
            'name'      => (string) ($row['name'] ?? $row['id']),
            'token'     => (string) $row['access_token'],
            'instagram' => (string) ($row['instagram_business_account']['id'] ?? ''),
            'ig_name'   => (string) ($row['instagram_business_account']['username'] ?? ''),
        ];
    }
}

if (!$pages) {
    flash('error', isset($accounts['error'])
        ? 'Facebook said: ' . social_graph_error($accounts)
        : 'No Facebook Pages came back. When Facebook asks which Pages and Instagram accounts the app may use, tick the Momentum Page and its Instagram account.');
    redirect(url('admin/social.php'));
}
if (count($pages) === 1) {
    social_meta_save_page(reset($pages));
    redirect(url('admin/social.php'));
}
$_SESSION['social_meta_pages'] = $pages;
flash('info', 'You manage ' . count($pages) . ' Facebook Pages — choose the one the site should post to.');
redirect(url('admin/social.php') . '#connect');
