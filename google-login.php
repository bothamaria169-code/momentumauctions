<?php
/**
 * "Continue with Google": sends the visitor to Google, then handles the way back.
 * See includes/google-login.php.
 */
require_once __DIR__ . '/config.php';

if (!google_login_enabled()) {
    flash('error', 'Signing in with Google is not available yet. Please use your email and password.');
    redirect(url('login.php'));
}

// Leaving for Google.
if (input('code') === '' && input('error') === '') {
    if (current_user()) {
        redirect(url('account.php'));
    }
    google_login_start(safe_redirect(input('redirect'), url('account.php')));
}

// Back from Google.
$pending = $_SESSION['google_oauth'] ?? null;
unset($_SESSION['google_oauth']);
$redirectTo = is_array($pending) ? safe_redirect((string) $pending['redirect'], url('account.php')) : url('account.php');

if (!is_array($pending) || !hash_equals((string) $pending['state'], input('state'))) {
    flash('error', 'That Google sign-in had expired. Please try again.');
    redirect(url('login.php'));
}
if (input('error') !== '') {
    flash('info', 'Google sign-in was cancelled.');
    redirect(url('login.php'));
}

$profile = google_login_finish(input('code'));
if (!$profile['ok']) {
    flash('error', 'We could not sign you in with Google: ' . $profile['error']);
    redirect(url('login.php'));
}

$account = google_login_account($profile);
if ($account) {
    if ($account['status'] !== 'active') {
        flash('error', 'This account has been suspended. Please contact our office on ' . COMPANY_PHONE . '.');
        redirect(url('login.php'));
    }
    login_user($account);
    flash('success', 'Welcome back, ' . $account['first_name'] . '!');
    redirect($account['role'] === 'admin' && $redirectTo === url('account.php') ? url('admin/index.php') : $redirectTo);
}

// New to Momentum: finish registering (cellphone, country, terms) with the Google details filled in.
$_SESSION['google_pending'] = [
    'sub'        => $profile['sub'],
    'email'      => $profile['email'],
    'first_name' => $profile['first_name'],
    'last_name'  => $profile['last_name'],
];
flash('info', 'Nearly there — add your cellphone number and accept the terms to finish your bidder account.');
redirect(url('register.php', ['redirect' => $redirectTo === url('account.php') ? '' : $redirectTo]));
