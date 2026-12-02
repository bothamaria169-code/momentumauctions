<?php
/**
 * "Continue with Google" on the login and register pages (OAuth 2.0 / OpenID Connect).
 *
 * The client ID and secret come from Admin → Marketing (settings google_client_id and
 * google_client_secret), or from GOOGLE_CLIENT_ID / GOOGLE_CLIENT_SECRET in .env.
 * The button only shows once both are set.
 *
 * Google proves who the person is and that they own the email address. Someone whose email
 * already has an account is logged into it; someone new finishes register.php (phone,
 * country, terms) with their name and email already filled in, and no password to choose.
 */
declare(strict_types=1);

const GOOGLE_AUTH_URL = 'https://accounts.google.com/o/oauth2/v2/auth';
const GOOGLE_TOKEN_URL = 'https://oauth2.googleapis.com/token';
const GOOGLE_USERINFO_URL = 'https://openidconnect.googleapis.com/v1/userinfo';

/** @return array{client_id: string, client_secret: string} */
function google_login_config(): array
{
    return [
        'client_id'     => trim(setting('google_client_id', env('GOOGLE_CLIENT_ID'))),
        'client_secret' => trim(setting('google_client_secret', env('GOOGLE_CLIENT_SECRET'))),
    ];
}

function google_login_enabled(): bool
{
    $c = google_login_config();
    return $c['client_id'] !== '' && $c['client_secret'] !== '' && has_column('users', 'google_id');
}

/** The address Google sends people back to. It must be listed in the Google Cloud client exactly. */
function google_login_redirect_uri(): string
{
    return absolute_url('google-login.php');
}

/** Where the Google button points, remembering where to go afterwards. */
function google_login_url(string $redirect = ''): string
{
    return url('google-login.php', ['redirect' => $redirect]);
}

/** Sends the visitor to Google's sign-in page. */
function google_login_start(string $redirect): never
{
    $state = bin2hex(random_bytes(16));
    $_SESSION['google_oauth'] = ['state' => $state, 'redirect' => $redirect];
    redirect(GOOGLE_AUTH_URL . '?' . http_build_query([
        'client_id'     => google_login_config()['client_id'],
        'redirect_uri'  => google_login_redirect_uri(),
        'response_type' => 'code',
        'scope'         => 'openid email profile',
        'state'         => $state,
        'prompt'        => 'select_account',
    ]));
}

/**
 * Swaps the code Google sent back for the person's verified profile.
 *
 * @return array{ok: bool, error: string, sub?: string, email?: string, first_name?: string, last_name?: string}
 */
function google_login_finish(string $code): array
{
    $c = google_login_config();
    $token = google_http(GOOGLE_TOKEN_URL, [
        'code'          => $code,
        'client_id'     => $c['client_id'],
        'client_secret' => $c['client_secret'],
        'redirect_uri'  => google_login_redirect_uri(),
        'grant_type'    => 'authorization_code',
    ]);
    if (empty($token['access_token'])) {
        return ['ok' => false, 'error' => (string) ($token['error_description'] ?? $token['error'] ?? 'Google did not sign you in.')];
    }
    $profile = google_http(GOOGLE_USERINFO_URL, null, (string) $token['access_token']);
    $email = strtolower(trim((string) ($profile['email'] ?? '')));
    if (empty($profile['sub']) || $email === '') {
        return ['ok' => false, 'error' => 'Google did not share your email address.'];
    }
    if (($profile['email_verified'] ?? false) !== true && ($profile['email_verified'] ?? '') !== 'true') {
        return ['ok' => false, 'error' => 'That Google account\'s email address is not verified yet.'];
    }
    return [
        'ok'         => true,
        'error'      => '',
        'sub'        => (string) $profile['sub'],
        'email'      => $email,
        'first_name' => trim((string) ($profile['given_name'] ?? '')),
        'last_name'  => trim((string) ($profile['family_name'] ?? '')),
    ];
}

/** POSTs a form (or GETs with a bearer token) and returns the JSON reply. */
function google_http(string $url, ?array $fields, string $bearer = ''): array
{
    $handle = curl_init($url);
    $options = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 10];
    if ($fields !== null) {
        $options[CURLOPT_POST] = true;
        $options[CURLOPT_POSTFIELDS] = http_build_query($fields);
    }
    if ($bearer !== '') {
        $options[CURLOPT_HTTPHEADER] = ['Authorization: Bearer ' . $bearer];
    }
    curl_setopt_array($handle, $options);
    $body = (string) curl_exec($handle);
    $error = curl_error($handle);
    curl_close($handle);
    if ($error !== '') {
        return ['error' => $error];
    }
    return json_decode($body, true) ?: ['error' => 'Unexpected reply from Google'];
}

/** The account this Google profile belongs to: linked before, or with the same email. */
function google_login_account(array $profile): ?array
{
    $stmt = db()->prepare('SELECT * FROM users WHERE google_id = ? OR email = ? ORDER BY google_id = ? DESC LIMIT 1');
    $stmt->execute([$profile['sub'], $profile['email'], $profile['sub']]);
    $account = $stmt->fetch() ?: null;
    if ($account && $account['google_id'] === null) {
        db()->prepare('UPDATE users SET google_id = ? WHERE id = ?')->execute([$profile['sub'], (int) $account['id']]);
        $account['google_id'] = $profile['sub'];
    }
    return $account;
}

/** The Google profile waiting for register.php to be finished, if any. */
function google_pending_profile(): ?array
{
    $profile = $_SESSION['google_pending'] ?? null;
    return is_array($profile) && !empty($profile['sub']) ? $profile : null;
}

/** The "Continue with Google" button, or nothing while Google sign-in is not set up. */
function google_login_button(string $redirect = '', string $label = 'Continue with Google'): string
{
    if (!google_login_enabled()) {
        return '';
    }
    return '<a class="btn btn-google btn-block btn-lg" href="' . e(google_login_url($redirect)) . '">'
        . '<svg width="18" height="18" viewBox="0 0 48 48" aria-hidden="true"><path fill="#EA4335" d="M24 9.5c3.5 0 6.6 1.2 9.1 3.6l6.8-6.8C35.8 2.4 30.3 0 24 0 14.6 0 6.6 5.4 2.6 13.3l7.9 6.2C12.4 13.6 17.7 9.5 24 9.5z"/><path fill="#4285F4" d="M46.1 24.5c0-1.6-.1-3.1-.4-4.5H24v9h12.4c-.5 2.9-2.2 5.3-4.6 7l7.4 5.7c4.3-4 6.9-9.9 6.9-17.2z"/><path fill="#FBBC05" d="M10.5 28.5c-.5-1.4-.8-2.9-.8-4.5s.3-3.1.8-4.5l-7.9-6.2C.9 16.6 0 20.2 0 24s.9 7.4 2.6 10.7l7.9-6.2z"/><path fill="#34A853" d="M24 48c6.5 0 11.9-2.1 15.9-5.8l-7.4-5.7c-2.1 1.4-4.8 2.3-8.5 2.3-6.3 0-11.6-4.1-13.5-9.9l-7.9 6.2C6.6 42.6 14.6 48 24 48z"/></svg>'
        . ' ' . e($label) . '</a>'
        . '<div class="auth-or"><span>or</span></div>';
}
