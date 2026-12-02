<?php
/**
 * Momentum Auctions — bootstrap & configuration.
 *
 * Every page starts with:  require_once __DIR__ . '/config.php';
 * Machine-specific settings (database login, debug mode, …) live in a .env file next to
 * this one: see .env.example. This file holds no passwords, so it is committed and deployed.
 */
declare(strict_types=1);

if (PHP_VERSION_ID < 80100) {
    http_response_code(500);
    exit('Momentum Auctions needs PHP 8.1 or newer, but this server runs PHP ' . PHP_VERSION
        . '. Choose PHP 8.2 for this site in your hosting control panel (cPanel: MultiPHP Manager; DirectAdmin: Domain Setup or Select PHP Version).');
}

// ── .env loader ───────────────────────────────────────────────
(function (): void {
    $file = __DIR__ . '/.env';
    if (!is_file($file)) {
        return;
    }
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        if (str_starts_with($line, "\xEF\xBB\xBF")) {
            $line = substr($line, 3); // UTF-8 BOM added by some editors
        }
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
            continue;
        }
        [$key, $value] = array_map('trim', explode('=', $line, 2));
        $_ENV[$key] = trim($value, "\"'");
    }
})();

function env(string $key, string $default = ''): string
{
    if (isset($_ENV[$key])) {
        return (string) $_ENV[$key];
    }
    $value = getenv($key);
    return $value === false ? $default : $value;
}

date_default_timezone_set('Africa/Johannesburg');

// ── Database ──────────────────────────────────────────────────
define('DB_HOST', env('DB_HOST', '127.0.0.1'));
define('DB_PORT', env('DB_PORT', '3306'));
define('DB_NAME', env('DB_NAME', 'momentum_v2'));
define('DB_USER', env('DB_USER', 'root'));
define('DB_PASS', env('DB_PASS', ''));

// ── Paths & URLs ──────────────────────────────────────────────
// BASE_PATH is '' when served from a domain root (or `php -S`), and
// '/mom' when served from http://localhost/mom/.
(function (): void {
    $base = env('BASE_PATH', '__auto__');
    if ($base === '__auto__') {
        $base = '';
        $docRoot = !empty($_SERVER['DOCUMENT_ROOT']) ? realpath($_SERVER['DOCUMENT_ROOT']) : false;
        $appDir = realpath(__DIR__);
        if ($docRoot && $appDir && stripos($appDir, $docRoot) === 0) {
            $base = str_replace('\\', '/', substr($appDir, strlen($docRoot)));
        }
    }
    define('BASE_PATH', rtrim($base, '/'));
})();

define('APP_ROOT', __DIR__);
define('UPLOAD_DIR', __DIR__ . '/uploads');

// ── Company ───────────────────────────────────────────────────
define('SITE_NAME', 'Momentum Auctions');
define('SITE_TAGLINE', 'Vehicle, Truck & Equipment Auctions');
define('SITE_MOTTO', 'Excellence, honesty and integrity since 2010.');
define('COMPANY_LEGAL_NAME', 'Momentum Auctions (Pty) Ltd');
define('COMPANY_FOUNDED', 2010);
define('COMPANY_REG_NO', '2023/774786/07');   // CIPC company registration
define('COMPANY_TAX_NO', '9399106229');       // SARS VAT number
define('COMPANY_REGISTRATION', 'Reg. no. ' . COMPANY_REG_NO . ' · VAT no. ' . COMPANY_TAX_NO);
define('COMPANY_PHONE', '010 516 0683');
define('COMPANY_PHONE_LINES', '010 516 0683');
define('COMPANY_PHONE_INTL', '+27105160683');
define('COMPANY_EMAIL', env('COMPANY_EMAIL', 'info@momentumauctions.co.za'));
// Payments, banking details and finance applications go to the finance department.
define('COMPANY_EMAIL_FINANCE', env('COMPANY_EMAIL_FINANCE', 'finance@momentumauctions.co.za'));
// The auction warehouse: where the vehicles stand, are viewed and are collected.
define('COMPANY_ADDRESS', '1 Leyland Road, Aureus, Randfontein, 1706');
define('COMPANY_ADDRESS_SHORT', '1 Leyland Road, Randfontein');
define('COMPANY_HEAD_OFFICE', '53 Sterling Road, Samrand Business Park, Centurion, 0187');
define('COMPANY_HEAD_OFFICE_SHORT', 'Samrand Business Park, Centurion');
define('COMPANY_FACEBOOK', 'https://www.facebook.com/momentumauctions');
define('COMPANY_INSTAGRAM', 'https://www.instagram.com/momentumauctions');
define('COMPANY_COUNTRIES', ['South Africa', 'Botswana', 'Zimbabwe', 'Namibia', 'Mozambique', 'Zambia', 'Lesotho', 'Eswatini']);

// ── Auctions ──────────────────────────────────────────────────
define('VAT_RATE', 0.15);
define('BUYERS_PREMIUM_RATE', (float) env('BUYERS_PREMIUM_RATE', '0'));  // 0.05 = 5 %
define('ADMIN_FEE', (float) env('ADMIN_FEE', '0'));                      // Rand, excl. VAT
define('ANTI_SNIPE_SECONDS', 120);     // a bid in a lot's final 2 minutes extends it by 2 minutes
define('CLOSING_SOON_SECONDS', 3600);  // "Closing soon" badge threshold


// ── Email (SMTP) ──────────────────────────────────────────────
// These are the fallbacks; Admin → Email can override every one of them.
// Keeping the password here (in .env) rather than in the database is safer.
// 1 = send email. Admin → Email can switch it off again without touching this file.
define('MAIL_ENABLED', env('MAIL_ENABLED', '0') === '1');
define('MAIL_HOST', env('MAIL_HOST', ''));
define('MAIL_PORT', (int) env('MAIL_PORT', '465'));
define('MAIL_ENCRYPTION', env('MAIL_ENCRYPTION', 'ssl'));   // ssl (port 465) or tls (port 587)
define('MAIL_USERNAME', env('MAIL_USERNAME', ''));
define('MAIL_PASSWORD', env('MAIL_PASSWORD', ''));
define('MAIL_FROM_EMAIL', env('MAIL_FROM_EMAIL', ''));
define('MAIL_FROM_NAME', env('MAIL_FROM_NAME', ''));
define('MAIL_ADMIN', env('MAIL_ADMIN', ''));
define('MAIL_FINANCE', env('MAIL_FINANCE', ''));   // where banking requests, slips and finance applications go

// ── WhatsApp ──────────────────────────────────────────────────
// International format, digits only (27 = South Africa, no leading 0 and no spaces).
define('COMPANY_WHATSAPP', env('COMPANY_WHATSAPP', '27105160683'));

// ── Viewing days ──────────────────────────────────────────────
// Lots are only viewed on one day a week, and only by bidders whose registration is
// paid. It keeps the yard safe and the staff free for people who are actually buying.
define('VIEWING_DAY', env('VIEWING_DAY', 'Wednesday'));
define('VIEWING_HOURS', env('VIEWING_HOURS', '09:00 – 16:00'));
define('VIEWING_DAY_LABEL', VIEWING_DAY . 's, ' . VIEWING_HOURS . ', registered bidders only');

// ── Bidder registration ───────────────────────────────────────
// 1 = a new bidder cannot place bids until an admin approves them (Admin → Bidders & staff).
define('REQUIRE_BIDDER_APPROVAL', env('REQUIRE_BIDDER_APPROVAL', '0') === '1');
// A truck, a trailer or a plant machine is worth more and costs more to hold, so its
// registration deposit is higher than a car's. registration_deposit() picks the right one.
define('BIDDER_DEPOSIT', (float) env('BIDDER_DEPOSIT', '10000'));
define('BIDDER_DEPOSIT_HEAVY', (float) env('BIDDER_DEPOSIT_HEAVY', '10000'));

// ── Banking details ───────────────────────────────────────────
// Shown only to a bidder whose request an admin has approved. Fill these in .env.
define('BANK_NAME', env('BANK_NAME', ''));
define('BANK_ACCOUNT_NAME', env('BANK_ACCOUNT_NAME', ''));
define('BANK_ACCOUNT_NUMBER', env('BANK_ACCOUNT_NUMBER', ''));
define('BANK_ACCOUNT_TYPE', env('BANK_ACCOUNT_TYPE', ''));
define('BANK_BRANCH_CODE', env('BANK_BRANCH_CODE', ''));
define('BANK_SWIFT', env('BANK_SWIFT', ''));

// ── Finance calculator (estimates only — change these to match your lender) ──
define('FINANCE_DEFAULT_RATE', (float) env('FINANCE_DEFAULT_RATE', '13'));   // annual interest rate, %
define('FINANCE_DEFAULT_TERM', (int) env('FINANCE_DEFAULT_TERM', '60'));     // months
define('FINANCE_MIN_DEPOSIT', (float) env('FINANCE_MIN_DEPOSIT', '10000'));  // in-house minimum, standard vehicles

// ── ImageKit (stored for later; photos are served from this server) ──
define('IMAGEKIT_PUBLIC_KEY', env('IMAGEKIT_PUBLIC_KEY', ''));
define('IMAGEKIT_PRIVATE_KEY', env('IMAGEKIT_PRIVATE_KEY', ''));
define('IMAGEKIT_URL_ENDPOINT', env('IMAGEKIT_URL_ENDPOINT', ''));

// ── Errors & indexing ─────────────────────────────────────────
define('APP_DEBUG', env('APP_DEBUG', '1') === '1');
define('SITE_NOINDEX', env('SITE_NOINDEX', '0') === '1');
error_reporting(E_ALL);
ini_set('display_errors', APP_DEBUG ? '1' : '0');
if (!APP_DEBUG) {
    // Keep PHP errors in a private folder (cPanel otherwise writes a public "error_log" file).
    (function (): void {
        $logDir = __DIR__ . '/storage/logs';
        if (is_dir($logDir) || @mkdir($logDir, 0775, true)) {
            ini_set('log_errors', '1');
            ini_set('error_log', $logDir . '/php-errors.log');
        }
    })();
}

// ── Session ───────────────────────────────────────────────────
if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_NONE) {
    session_name('momentum_sid');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => BASE_PATH . '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    ]);
    session_start();
}

require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/imagekit.php';
require_once __DIR__ . '/includes/finance.php';
require_once __DIR__ . '/includes/mail.php';
require_once __DIR__ . '/includes/payments.php';
require_once __DIR__ . '/includes/invoices.php';
require_once __DIR__ . '/includes/newsletter.php';
require_once __DIR__ . '/includes/alerts.php';
