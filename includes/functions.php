<?php
/**
 * Shared helpers — database, escaping, URLs, sessions & auth, CSRF, formatting,
 * image uploads and the auction rules (increments, reserve, anti-sniping, closing).
 */
declare(strict_types=1);

/** An error whose message is safe to show to the visitor. */
final class UserFacingException extends RuntimeException
{
}

// Company registration (set in config.php; these are the fallbacks).
defined('COMPANY_REG_NO') || define('COMPANY_REG_NO', '2023/774786/07');   // CIPC company registration
defined('COMPANY_TAX_NO') || define('COMPANY_TAX_NO', '9399106229');       // SARS VAT number
defined('COMPANY_REGISTRATION') || define('COMPANY_REGISTRATION', 'Reg. no. ' . COMPANY_REG_NO . ' · VAT no. ' . COMPANY_TAX_NO);

/** The office's official email. */
function company_email(): string
{
    $email = defined('COMPANY_EMAIL') ? trim((string) COMPANY_EMAIL) : '';
    return $email === '' ? 'info@momentumauctions.co.za' : $email;
}

// Settings added to config.php after the first launch. An older config.php on the server (for example
// one restored from an old upload) does not have them, so they fall back here instead of stopping the site.
(static function (): void {
    $env = static fn(string $k, string $d = ''): string => function_exists('env') ? env($k, $d) : ((string) (getenv($k) ?: $d));
    $fallbacks = [
        'BIDDER_DEPOSIT'        => (float) $env('BIDDER_DEPOSIT', '10000'),
        'BIDDER_DEPOSIT_HEAVY'  => (float) $env('BIDDER_DEPOSIT_HEAVY', '10000'),
        'COMPANY_EMAIL'         => $env('COMPANY_EMAIL', 'info@momentumauctions.co.za'),
        'MAIL_ENABLED'          => $env('MAIL_ENABLED', '1') === '1',
        'MAIL_FINANCE'          => $env('MAIL_FINANCE', ''),
        'MAIL_ADMIN'            => $env('MAIL_ADMIN', ''),
        'VIEWING_DAY'           => $env('VIEWING_DAY', 'Wednesday'),
        'VIEWING_HOURS'         => $env('VIEWING_HOURS', '09:00 – 16:00'),
        'GOOGLE_CLIENT_ID'      => $env('GOOGLE_CLIENT_ID', ''),
        'GOOGLE_CLIENT_SECRET'  => $env('GOOGLE_CLIENT_SECRET', ''),
        'IMAGEKIT_URL_ENDPOINT' => $env('IMAGEKIT_URL_ENDPOINT', ''),
        'IMAGEKIT_PUBLIC_KEY'   => $env('IMAGEKIT_PUBLIC_KEY', ''),
        'IMAGEKIT_PRIVATE_KEY'  => $env('IMAGEKIT_PRIVATE_KEY', ''),
        'SITE_NOINDEX'          => $env('SITE_NOINDEX', '0') === '1',
    ];
    foreach ($fallbacks as $name => $value) {
        defined($name) || define($name, $value);
    }
    defined('COMPANY_EMAIL_FINANCE') || define('COMPANY_EMAIL_FINANCE', $env('COMPANY_EMAIL_FINANCE', company_email()));
    defined('VIEWING_DAY_LABEL') || define('VIEWING_DAY_LABEL', 'Every ' . VIEWING_DAY . ', ' . VIEWING_HOURS);
})();

const CATEGORIES = [
    'car'     => 'Cars',
    'bakkie'  => 'Bakkies',
    'truck'   => 'Trucks',
    'trailer' => 'Trailers',
    'plant'   => 'Heavy Equipment',
    'farm'    => 'Farming Equipment',
];

/**
 * The lists the site shows separately — on the stock page, the sold page, the home page and in
 * the admin: group key => [name, its categories, icon].
 */
/**
 * The five ways the office looks at stock: key => [label, SQL on vehicles v, icon].
 * Cash Deals: any lot without a bid that is open, upcoming or closed (and not kept closed),
 * the same rule as pre_auction_offer().
 */
const VEHICLE_VIEWS = [
    'live'      => ['Live', "v.status = 'active'", 'fa-gavel'],
    'upcoming'  => ['Upcoming', "v.status = 'coming_soon'", 'fa-calendar-days'],
    'sold'      => ['Sold', "v.status = 'sold'", 'fa-tag'],
    'not_sold'  => ['Not sold', "v.status = 'ended'", 'fa-circle-xmark'],
    'cash_deal' => ['Cash Deals', "v.status IN ('active','coming_soon','ended') AND v.bid_count = 0 AND v.starting_bid > 0 AND NOT (v.status = 'ended' AND v.relist_after_event_id <=> 0)", 'fa-hand-holding-dollar'],
];

/** Plain names for the statuses, in the office's words. */
const VEHICLE_STATUS_LABELS = ['active' => 'Live', 'coming_soon' => 'Upcoming', 'ended' => 'Not sold', 'sold' => 'Sold', 'withdrawn' => 'Withdrawn', 'draft' => 'Draft (hidden)'];

const CATEGORY_GROUPS = [
    'cars-bakkies'    => ['Cars & Bakkies', ['car', 'bakkie'], 'fa-car-side'],
    'trucks-trailers' => ['Trucks & Trailers', ['truck', 'trailer'], 'fa-truck'],
    'farm-heavy'      => ['Farm & Heavy Equipment', ['farm', 'plant'], 'fa-tractor'],
];

/** The SQL condition for a group ("v.category IN (...)"), or '' for an unknown group. */
function category_group_sql(string $group, string $column = 'v.category'): string
{
    if (!isset(CATEGORY_GROUPS[$group])) {
        return '';
    }
    return $column . " IN ('" . implode("','", CATEGORY_GROUPS[$group][1]) . "')";
}

/**
 * The group tabs (All · Cars & Bakkies · Trucks & Trailers · Farm & Heavy Equipment) and, under
 * the chosen group, its categories. $counts: category => number of lots.
 */
function category_group_tabs(string $page, array $filters, array $counts): string
{
    $group = (string) ($filters['group'] ?? '');
    $category = (string) ($filters['category'] ?? '');
    $link = static fn(array $change): string => e(url($page, $change + ['page' => null] + $filters));
    $html = '<div class="group-tabs" role="tablist">'
        . '<a class="group-tab' . ($group === '' ? ' active' : '') . '" href="' . $link(['group' => null, 'category' => null]) . '">'
        . '<i class="fa-solid fa-layer-group"></i><span>All</span><small>' . array_sum($counts) . '</small></a>';
    foreach (CATEGORY_GROUPS as $key => [$name, $categories, $icon]) {
        $n = array_sum(array_map(static fn($c) => (int) ($counts[$c] ?? 0), $categories));
        $html .= '<a class="group-tab' . ($group === $key ? ' active' : '') . '" href="' . $link(['group' => $key, 'category' => null]) . '">'
            . '<i class="fa-solid ' . $icon . '"></i><span>' . e($name) . '</span><small>' . $n . '</small></a>';
    }
    $html .= '</div>';
    if ($group !== '') {
        $html .= '<div class="chips-row"><a class="cat-pill' . ($category === '' ? ' active' : '') . '" href="' . $link(['category' => null]) . '">All '
            . e(mb_strtolower(CATEGORY_GROUPS[$group][0])) . '</a>';
        foreach (CATEGORY_GROUPS[$group][1] as $key) {
            $html .= '<a class="cat-pill' . ($category === $key ? ' active' : '') . '" href="' . $link(['category' => $key]) . '">'
                . '<i class="fa-solid ' . category_icon($key) . '"></i> ' . e(CATEGORIES[$key]) . ' <small>' . (int) ($counts[$key] ?? 0) . '</small></a>';
        }
        $html .= '</div>';
    }
    return $html;
}

/** Which group a category is in. */
function category_group_of(?string $category): string
{
    foreach (CATEGORY_GROUPS as $key => [, $categories]) {
        if (in_array($category, $categories, true)) {
            return $key;
        }
    }
    return '';
}

/**
 * How a sold lot changed hands. Shown on the lot, on the card and on the sold page,
 * and set by an admin on Vehicles → edit.
 */
const SOLD_VIA = [
    'auction'     => ['Sold on auction', 'fa-gavel', 'Bidding closed above the reserve and the highest bidder took it.'],
    'pre_auction' => ['Sold on Cash Deal', 'fa-bolt', 'Bought outright with Cash Deal, before the auction closed.'],
    'finance'     => ['Sold on finance', 'fa-building-columns', 'Bought with finance arranged through us or the buyer\'s bank.'],
];

/**
 * How many sold lots it takes before the price guide will show a make or a model. One sale
 * says nothing about a market, so anything thinner than this is left out of the guide and
 * out of the sitemap rather than published as a figure.
 */
const PRICE_GUIDE_MIN_SOLD = 3;

/** How a bid reached us. Anything but 'online' was entered by a staff member. */
const BID_CHANNELS = [
    'online' => 'Online',
    'phone'  => 'By phone',
    'floor'  => 'On the floor',
    'office' => 'At the office',
];

const SORT_OPTIONS = [
    // Grouped under their auction: soonest-closing auction first, lots in lot order, then stock not in an auction yet.
    'event'     => ['By auction', "e.id IS NULL, e.ends_at ASC, e.id, v.status <> 'active', v.lot_number IS NULL, v.lot_number, v.auction_ends_at, v.id"],
    'mixed'     => ['Mixed stock', ''],   // worked out in search_vehicles(): a fresh shuffle each day
    'ending'    => ['Closing soonest', "v.status <> 'active', v.auction_ends_at IS NULL, v.auction_ends_at ASC, v.id DESC"],
    'newest'    => ['Newest listings', 'COALESCE(v.source_created_at, v.created_at) DESC, v.id DESC'],
    'bid_low'   => ['Lowest bid', 'COALESCE(v.current_bid, v.starting_bid) ASC, v.id DESC'],
    'bid_high'  => ['Highest bid', 'COALESCE(v.current_bid, v.starting_bid) DESC, v.id DESC'],
    'year_new'  => ['Year: newest first', 'v.year DESC, v.id DESC'],
    'km_low'    => ['Mileage: lowest first', 'v.mileage IS NULL, v.mileage = 0, v.mileage ASC'],
    'most_bids' => ['Most bids', 'v.bid_count DESC, v.auction_ends_at ASC'],
];

// ── Database ──────────────────────────────────────────────────

function db(): PDO
{
    static $pdo = null;
    static $checked = 0;
    if ($pdo instanceof PDO) {
        // A job that spends minutes making a video finds MySQL has closed the idle connection
        // ("MySQL server has gone away"): after a quiet minute, check it and reconnect if needed.
        if (time() - $checked < 60) {
            return $pdo;
        }
        try {
            $pdo->query('SELECT 1');
            $checked = time();
            return $pdo;
        } catch (Throwable) {
            $pdo = null;
        }
    }
    $checked = time();
    $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', DB_HOST, DB_PORT, DB_NAME);
    try {
        $pdo = new PDO($dsn, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    } catch (PDOException $e) {
        if (PHP_SAPI === 'cli') {
            throw $e;
        }
        error_log('Database connection failed: ' . $e->getMessage());
        preg_match('/\[(\d{4})\]/', $e->getMessage(), $code);
        $hint = match ($code[1] ?? '') {
            '1045' => 'The database <strong>username or password</strong> is wrong. Check <code>DB_USER</code> and <code>DB_PASS</code> in the <code>.env</code> file. On cPanel the username includes your account prefix, e.g. <code>youruser_momentum</code>.',
            '1044' => 'The database user <strong>can’t open this database</strong>. Either <code>DB_NAME</code> in the <code>.env</code> file is wrong (it includes your cPanel prefix, e.g. <code>youruser_momentum</code>), or the user was never added to the database: in cPanel → MySQL Databases use “Add User To Database” and tick ALL PRIVILEGES.',
            '1049' => 'The <strong>database name</strong> is wrong. Check <code>DB_NAME</code> in the <code>.env</code> file. cPanel adds your account prefix, e.g. <code>youruser_momentum</code>.',
            '2002', '2003', '2005', '2006' => 'The MySQL server could not be reached. On cPanel hosting use <code>DB_HOST=localhost</code>. On your own PC, start MySQL in the XAMPP control panel.',
            default => 'Check the database settings in the <code>.env</code> file.',
        };
        if (str_starts_with(DB_NAME, 'cpaneluser_') || DB_PASS === 'paste-the-database-password-here') {
            $hint = 'The <code>.env</code> file still has the example values. Open it in cPanel File Manager (Settings → Show Hidden Files) and fill in the database name, username and password you created.';
        }
        render_setup_page("The website can't connect to its database", $hint, APP_DEBUG ? $e->getMessage() : null);
    }
    // Keep MySQL's NOW() in the same timezone as PHP's date().
    $pdo->exec("SET time_zone = '" . date('P') . "'");
    // Optional: force the session sql_mode (e.g. to match a stricter or looser host).
    if (env('DB_SQL_MODE', '__server__') !== '__server__') {
        $pdo->exec('SET SESSION sql_mode = ' . $pdo->quote(env('DB_SQL_MODE')));
    }
    return $pdo;
}

// ── Output, URLs & requests ───────────────────────────────────

function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Stand-alone page for setup problems (needs no database or templates). $hint is trusted HTML. */
function render_setup_page(string $title, string $hint, ?string $details = null, int $status = 503): never
{
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: text/html; charset=utf-8');
    }
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>' . e($title) . '</title></head>'
        . '<body style="margin:0;background:#f3f5f3;color:#1f2421;font-family:system-ui,-apple-system,\'Segoe UI\',Arial,sans-serif">'
        . '<div style="max-width:640px;margin:10vh auto;padding:2rem;background:#fff;border-top:6px solid #0d1270;border-radius:10px;box-shadow:0 6px 24px rgba(0,0,0,.08);line-height:1.6">'
        . '<p style="margin:0 0 .5rem;font-weight:700;color:#0d1270">' . e(defined('SITE_NAME') ? SITE_NAME : 'Momentum Auctions') . '</p>'
        . '<h1 style="margin:0 0 1rem;font-size:1.6rem">' . e($title) . '</h1>'
        . '<p style="margin:0">' . $hint . '</p>'
        . ($details !== null ? '<pre style="margin:1.2rem 0 0;white-space:pre-wrap;background:#14151a;color:#e6e6e6;padding:1rem;border-radius:6px;font-size:.82rem">' . e($details) . '</pre>' : '')
        . '</div></body></html>';
    exit;
}

function url(string $path = '', array $query = []): string
{
    $url = BASE_PATH . '/' . ltrim($path, '/');
    $query = array_filter($query, static fn($v) => $v !== null && $v !== '' && $v !== []);
    return $query ? $url . '?' . http_build_query($query) : $url;
}

function absolute_url(string $path = ''): string
{
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . url($path);
}

/**
 * Makes any link absolute, whether it is already absolute, already carries BASE_PATH
 * (anything url() or make_url() returned), or is a bare path.
 *
 * Without this a link built by url() and then passed through absolute_url() comes back
 * with the base folder in it twice.
 */
function absolute_link(string $href): string
{
    $href = trim($href);
    if ($href === '') {
        return absolute_url();
    }
    if (preg_match('~^https?://~i', $href)) {
        return $href;
    }
    if ($href[0] === '/') {
        $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
        return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $href;
    }
    return absolute_url($href);
}

function asset(string $path): string
{
    $path = ltrim($path, '/');
    // Site pictures uploaded by scripts/imagekit.php load from ImageKit.
    if (($remote = imagekit_asset_map()[$path] ?? null) !== null) {
        return $remote;
    }
    $file = APP_ROOT . '/assets/' . $path;
    return url('assets/' . $path) . '?v=' . (is_file($file) ? filemtime($file) : '1');
}

/** Public URL for a stored image path (local uploads or an absolute URL). */
function media(?string $path): string
{
    if ($path === null || $path === '') {
        return asset('img/placeholder.svg');
    }
    return preg_match('~^https?://~i', $path) ? $path : url($path);
}

function vehicle_url(array $v): string
{
    return url('vehicle.php', ['slug' => $v['slug']]);
}

function event_url(array $event): string
{
    return url('auction.php', ['slug' => $event['slug']]);
}

function current_path(): string
{
    $path = strtok($_SERVER['REQUEST_URI'] ?? '/', '?');
    return $path === false || $path === '' ? '/' : $path;
}

function redirect(string $to): never
{
    header('Location: ' . $to, true, 303);
    exit;
}

/** Only allow redirects back to a path on this site (no open redirects). */
function safe_redirect(mixed $target, string $fallback): string
{
    if (is_string($target) && preg_match('~^/(?![/\\\\])[^\r\n]*$~', $target)) {
        return $target;
    }
    return $fallback;
}

function json_response(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function is_post(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

function input(string $key, string $default = ''): string
{
    $value = $_POST[$key] ?? $_GET[$key] ?? $default;
    return is_string($value) ? trim($value) : $default;
}

function old(string $key, string $default = ''): string
{
    $value = $_POST[$key] ?? $default;
    return is_string($value) ? $value : $default;
}

function flash(string $type, ?string $message = null): ?string
{
    if ($message !== null) {
        $_SESSION['flash'][$type] = $message;
        return null;
    }
    $stored = $_SESSION['flash'][$type] ?? null;
    unset($_SESSION['flash'][$type]);
    return $stored;
}

// ── CSRF & spam ───────────────────────────────────────────────

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    // A copy in its own cookie (SameSite, 7 days): when the server clears an idle session — common on
    // shared hosting, and on phones where a page stays open for hours — a form opened earlier still works.
    if (PHP_SAPI !== 'cli' && !headers_sent() && ($_COOKIE['bc_csrf'] ?? '') !== $_SESSION['csrf_token']) {
        setcookie('bc_csrf', $_SESSION['csrf_token'], ['expires' => time() + 7 * 86400, 'path' => '/',
            'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off', 'httponly' => true, 'samesite' => 'Lax']);
        $_COOKIE['bc_csrf'] = $_SESSION['csrf_token'];
    }
    return $_SESSION['csrf_token'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="_token" value="' . e(csrf_token()) . '">';
}

function csrf_valid(): bool
{
    $token = $_POST['_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!is_string($token) || $token === '') {
        return false;
    }
    // The session expired since the form was opened: accept the token if it matches the cookie copy
    // (a cross-site form cannot read or send it: SameSite), and carry on with it.
    $cookie = (string) ($_COOKIE['bc_csrf'] ?? '');
    if (empty($_SESSION['csrf_token']) && $cookie !== '' && hash_equals($cookie, $token)) {
        $_SESSION['csrf_token'] = $cookie;
        return true;
    }
    return hash_equals(csrf_token(), $token);
}

function require_csrf(): void
{
    if (!csrf_valid()) {
        // 403, not Laravel-style 419: Apache turns unknown status codes into a 500 error.
        http_response_code(403);
        exit('Your session has expired. Please go back, refresh the page and try again.');
    }
}

/** Hidden field bots tend to fill in; humans never see it. */
function honeypot_field(): string
{
    return '<div class="hp-field" aria-hidden="true"><label>Leave this field empty '
        . '<input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>';
}

function is_spam_submission(): bool
{
    return !empty($_POST['website']);
}

function valid_phone(string $phone): bool
{
    return (bool) preg_match('/^\+?[0-9 ()\-]{9,20}$/', $phone);
}

// ── Auth ──────────────────────────────────────────────────────

function current_user(bool $refresh = false): ?array
{
    static $loaded = false;
    static $user = null;
    if ($loaded && !$refresh) {
        return $user;
    }
    $loaded = true;
    $user = null;
    if (!empty($_SESSION['user_id'])) {
        $stmt = db()->prepare('SELECT * FROM users WHERE id = ?');
        $stmt->execute([(int) $_SESSION['user_id']]);
        $row = $stmt->fetch();
        if ($row && $row['status'] === 'active') {
            $user = $row;
        } else {
            unset($_SESSION['user_id']);
        }
    }
    return $user;
}

function user_id(): ?int
{
    $user = current_user();
    return $user ? (int) $user['id'] : null;
}

/** Sold prices stay private: buyers see that a lot sold, not what it fetched. */
const SHOW_SOLD_PRICES = false;

/** Whether this visitor may see what a sold lot fetched (admins always can). */
function sold_prices_visible(): bool
{
    return SHOW_SOLD_PRICES || is_admin();
}

/**
 * How a bidder appears in a bid history, the same for every bidder whoever placed the bid:
 * first name, surname initial, bidder number and town, e.g. "Thabo M. · 00004532 · Pretoria".
 * Never the full surname, and nothing that shows how the bid was placed (online, by phone
 * or by the office for a bidder we bid for).
 */
function bidder_public_label(array $u): string
{
    $first = trim((string) ($u['first_name'] ?? ''));
    $initial = mb_strtoupper(mb_substr(trim((string) ($u['last_name'] ?? '')), 0, 1));
    $name = trim($first . ($initial !== '' ? ' ' . $initial . '.' : '')) ?: 'Bidder';
    $place = bidder_town((string) ($u['address'] ?? ''), (string) ($u['country'] ?? 'ZA'));
    $number = trim((string) ($u['bidder_number'] ?? ''));
    return implode(' · ', array_filter([$name, $number, $place], static fn($part) => $part !== ''));
}

/** The town from a free-text address: the last part that is not a code, a province or the country. */
function bidder_town(string $address, string $country = 'ZA'): string
{
    $skip = ['south africa', 'rsa', 'za', 'gauteng', 'limpopo', 'mpumalanga', 'north west', 'northwest', 'free state',
        'kwazulu-natal', 'kwazulu natal', 'kzn', 'eastern cape', 'western cape', 'northern cape'];
    $parts = array_reverse(array_map('trim', preg_split('/[,\n]+/', $address) ?: []));
    foreach ($parts as $part) {
        $clean = trim((string) preg_replace('/\b\d{4}\b/', '', $part));
        if ($clean === '' || preg_match('/\d/', $clean) || in_array(mb_strtolower($clean), $skip, true)) {
            continue;
        }
        return mb_convert_case(mb_substr($clean, 0, 30), MB_CASE_TITLE);
    }
    $countries = ['NA' => 'Namibia', 'BW' => 'Botswana', 'ZW' => 'Zimbabwe', 'ZM' => 'Zambia', 'MZ' => 'Mozambique',
        'MW' => 'Malawi', 'LS' => 'Lesotho', 'SZ' => 'Eswatini', 'CD' => 'DRC', 'AO' => 'Angola', 'TZ' => 'Tanzania'];
    return $country !== 'ZA' ? ($countries[strtoupper($country)] ?? '') : '';
}

function is_admin(): bool
{
    return (current_user()['role'] ?? null) === 'admin';
}

function require_login(): array
{
    $user = current_user();
    if ($user === null) {
        flash('info', 'Please log in, or create a bidder account, to continue.');
        redirect(url('login.php', ['redirect' => $_SERVER['REQUEST_URI'] ?? '']));
    }
    return $user;
}

function require_admin(): array
{
    $user = require_login();
    if ($user['role'] !== 'admin') {
        http_response_code(403);
        exit('This area is for ' . SITE_NAME . ' staff only.');
    }
    return $user;
}

function login_user(array $user): void
{
    session_regenerate_id(true);
    $_SESSION['user_id'] = (int) $user['id'];
    unset($_SESSION['login_attempts']);
    db()->prepare('UPDATE users SET last_login_at = NOW() WHERE id = ?')->execute([(int) $user['id']]);
    current_user(true);
}

function logout_user(): void
{
    unset($_SESSION['user_id']);
    session_regenerate_id(true);
    current_user(true);
}

/** Bidder numbers run 00004532, 00004533, … in the order they are issued. */
const BIDDER_NUMBER_START = 4532;

/** The next free number in the sequence. Older numbers in another format (BC00083) are ignored. */
function bidder_number_next(): string
{
    $max = (int) db()->query("SELECT COALESCE(MAX(CAST(bidder_number AS UNSIGNED)), 0) FROM users
        WHERE bidder_number REGEXP '^[0-9]+$'")->fetchColumn();
    return sprintf('%08d', max(BIDDER_NUMBER_START, $max + 1));
}

/**
 * The bidder's number, issued now if they have none yet. Two numbers issued at the same
 * moment cannot clash: the column is unique, so the second one simply takes the next.
 */
function bidder_number_for(int $userId): string
{
    $stmt = db()->prepare('SELECT bidder_number FROM users WHERE id = ?');
    for ($try = 0; $try < 5; $try++) {
        $stmt->execute([$userId]);
        $current = trim((string) $stmt->fetchColumn());
        if ($current !== '') {
            return $current;
        }
        try {
            db()->prepare("UPDATE users SET bidder_number = ? WHERE id = ? AND (bidder_number IS NULL OR bidder_number = '')")
                ->execute([bidder_number_next(), $userId]);
        } catch (PDOException) {
            // Somebody else took that number a moment ago: go round again for the next one.
        }
    }
    return trim((string) ($stmt->execute([$userId]) ? $stmt->fetchColumn() : ''));
}

function login_throttled(): bool
{
    $recent = array_filter($_SESSION['login_attempts'] ?? [], static fn($t) => (int) $t > time() - 900);
    $_SESSION['login_attempts'] = array_values($recent);
    return count($recent) >= 8;
}

function record_failed_login(): void
{
    $_SESSION['login_attempts'][] = time();
}

// ── Formatting ────────────────────────────────────────────────

function format_rand(mixed $amount): string
{
    if ($amount === null || $amount === '') {
        return '—';
    }
    return 'R' . number_format((float) $amount, 0, '.', "\u{00A0}");
}

function format_number(mixed $value): string
{
    return number_format((float) $value, 0, '.', "\u{00A0}");
}

function format_km(mixed $km): string
{
    return ($km === null || (int) $km <= 0) ? 'N/A' : format_number($km) . ' km';
}

function ts(?string $datetime): ?int
{
    if ($datetime === null || $datetime === '') {
        return null;
    }
    $time = strtotime($datetime);
    return $time === false ? null : $time;
}

function format_datetime(?string $value, string $format = 'D, j M Y, H:i'): string
{
    $time = ts($value);
    return $time === null ? '—' : date($format, $time);
}

function iso_datetime(?string $value): ?string
{
    $time = ts($value);
    return $time === null ? null : date(DATE_ATOM, $time);
}

/** Server-rendered countdown text; JavaScript keeps it ticking. */
function time_left_label(?string $endsAt): string
{
    $end = ts($endsAt);
    if ($end === null) {
        return '';
    }
    $secs = $end - time();
    if ($secs <= 0) {
        return 'Closed';
    }
    $d = intdiv($secs, 86400);
    $h = intdiv($secs % 86400, 3600);
    $m = intdiv($secs % 3600, 60);
    return sprintf('%dd %dh %dm %ds', $d, $h, $m, $secs % 60);
}

function nice_label(?string $value): string
{
    $value = trim((string) $value);
    return $value === '' ? '' : mb_convert_case(mb_strtolower($value), MB_CASE_TITLE, 'UTF-8');
}

function vehicle_title(array $v): string
{
    return trim((string) preg_replace('/\s+/', ' ', ($v['year'] ?? '') . ' ' . $v['make'] . ' ' . $v['model']));
}

/**
 * "a Toyota" but "an Isuzu". A make name is one word, so the first letter settles it, and
 * it keeps the copy on the make and price-guide pages reading like English.
 */
function a_or_an(string $word): string
{
    return in_array(strtoupper(mb_substr(trim($word), 0, 1)), ["A", "E", "I", "O", "U"], true) ? "an" : "a";
}

/** The categories that carry the higher registration deposit. */
const HEAVY_CATEGORIES = ['truck', 'trailer', 'plant', 'farm'];

/**
 * The registration deposit that issues a bidder number for this kind of vehicle.
 *
 * A truck, a trailer or a plant machine ties up more of our money and more of the yard
 * than a car does, so it carries a higher deposit. Pass the lot's category — or the lot
 * itself — and this returns the right figure. With nothing passed it gives the standard
 * one, which is what a page with no particular vehicle in front of it should quote.
 */
function registration_deposit(array|string|null $vehicleOrCategory = null): float
{
    $category = is_array($vehicleOrCategory)
        ? (string) ($vehicleOrCategory['category'] ?? '')
        : (string) ($vehicleOrCategory ?? '');

    return in_array(strtolower(trim($category)), HEAVY_CATEGORIES, true)
        ? (float) BIDDER_DEPOSIT_HEAVY
        : (float) BIDDER_DEPOSIT;
}

/**
 * Both deposits in one phrase, for the pages that explain registration without having a
 * particular lot in front of them.
 */
function registration_deposit_range(): string
{
    if (abs(BIDDER_DEPOSIT_HEAVY - BIDDER_DEPOSIT) < 0.01) {
        return format_rand(BIDDER_DEPOSIT);
    }
    return format_rand(BIDDER_DEPOSIT) . ', or ' . format_rand(BIDDER_DEPOSIT_HEAVY)
        . ' for trucks, trailers and plant';
}

/** A make as a buyer writes it: "Toyota", not "TOYOTA". */
function make_label(?string $make): string
{
    $label = nice_label($make);
    // Initials stay as initials: BMW, GWM, UD, VW.
    return preg_match('~^[A-Za-z]{2,3}$~', trim((string) $make)) ? strtoupper(trim((string) $make)) : $label;
}

/**
 * The page for everything we have by one make, and optionally one model.
 *
 * Somebody searching "Toyota Hilux auction" should land on a page about Toyota Hilux
 * bakkies, not on a filtered list with a question mark in the address. These read
 * /make/toyota and /make/toyota/hilux.
 */
function make_url(?string $make, ?string $model = null): string
{
    $path = 'make/' . rawurlencode(slugify((string) $make));
    if ($model !== null && trim($model) !== '') {
        $path .= '/' . rawurlencode(slugify($model));
    }
    return url($path);
}

/**
 * The first couple of words of a model name — the part a buyer actually searches for.
 * "Hilux 2.8 GD-6 Legend RS 4x4 Double Cab" is a Hilux.
 */
function model_family(?string $model): string
{
    $text = trim((string) preg_replace('/\s+/', ' ', (string) $model));
    if ($text === '') {
        return '';
    }
    $words = explode(' ', $text);
    $family = $words[0];
    // Names that mean nothing on their own: "3 Series", "C-Class", "Land Cruiser",
    // "Range Rover", "Grand Vitara". Take the second word as well.
    $needsSecond = ['land', 'range', 'grand', 'new', 'alfa', 'mercedes'];
    if (isset($words[1]) && (preg_match('~^\d$~', $family) || strlen($family) <= 2
            || in_array(strtolower($family), $needsSecond, true))) {
        $family .= ' ' . $words[1];
    }
    return $family;
}

function category_label(?string $category): string
{
    return CATEGORIES[$category ?? ''] ?? 'Other';
}

function category_icon(?string $category): string
{
    return match ($category) {
        'car'     => 'fa-car-side',
        'bakkie'  => 'fa-truck-pickup',
        'trailer' => 'fa-trailer',
        'plant'   => 'fa-person-digging',
        'farm'    => 'fa-tractor',
        default   => 'fa-truck',
    };
}

function vehicle_highlights(array $v): array
{
    $list = json_decode((string) ($v['highlights'] ?? ''), true);
    return is_array($list) ? $list : [];
}

function slugify(string $text): string
{
    $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
    $slug = strtolower((string) preg_replace('/[^A-Za-z0-9]+/', '-', $ascii !== false ? $ascii : $text));
    $slug = trim($slug, '-');
    return $slug === '' ? 'listing' : $slug;
}

function unique_slug(string $table, string $base, ?int $ignoreId = null): string
{
    if (!in_array($table, ['vehicles', 'auction_events', 'career_vacancies'], true)) {
        throw new InvalidArgumentException("Slugs are not supported for {$table}");
    }
    $stmt = db()->prepare("SELECT COUNT(*) FROM {$table} WHERE slug = ? AND id <> ?");
    $slug = $base;
    for ($i = 2; ; $i++) {
        $stmt->execute([$slug, $ignoreId ?? 0]);
        if ((int) $stmt->fetchColumn() === 0) {
            return $slug;
        }
        $slug = $base . '-' . $i;
    }
}

// ── Auction rules ─────────────────────────────────────────────

/**
 * One fixed increment per category, whatever the bid: cars and bakkies go up R2 500 a bid;
 * trucks, trailers, plant and farm equipment R5 000. (The sliding scale below is only for a
 * lot without a category.)
 */
const BID_INCREMENT_FIXED = ['car' => 2500.0, 'bakkie' => 2500.0, 'truck' => 5000.0, 'trailer' => 5000.0, 'plant' => 5000.0, 'farm' => 5000.0];

function bid_increment(float $amount, ?string $category = null): float
{
    if ($category !== null && isset(BID_INCREMENT_FIXED[$category])) {
        return BID_INCREMENT_FIXED[$category];
    }
    return match (true) {
        $amount < 50000  => 500.0,
        $amount < 200000 => 1000.0,
        $amount < 500000 => 2500.0,
        default          => 5000.0,
    };
}

function min_next_bid(array $v): float
{
    if ($v['current_bid'] === null) {
        return (float) $v['starting_bid'];
    }
    $current = (float) $v['current_bid'];
    return $current + bid_increment($current, $v['category'] ?? null);
}

/**
 * live | closing | upcoming for active lots, otherwise the stored status
 * (draft, coming_soon, ended, sold, withdrawn).
 */
function auction_state(array $v, ?int $now = null): string
{
    if ($v['status'] !== 'active') {
        return $v['status'];
    }
    $now ??= time();
    $starts = ts($v['auction_starts_at'] ?? null);
    $ends = ts($v['auction_ends_at'] ?? null);
    if ($starts !== null && $now < $starts) {
        return 'upcoming';
    }
    if ($ends !== null && $now >= $ends) {
        return 'ended';
    }
    if ($ends !== null && $ends - $now <= CLOSING_SOON_SECONDS) {
        return 'closing';
    }
    return 'live';
}

function is_biddable(array $v): bool
{
    return in_array(auction_state($v), ['live', 'closing'], true);
}

function reserve_met(array $v): bool
{
    if ($v['current_bid'] === null) {
        return false;
    }
    return !empty($v['no_reserve']) || $v['reserve_price'] === null || (float) $v['current_bid'] >= (float) $v['reserve_price'];
}

function reserve_progress(array $v): int
{
    if ($v['current_bid'] === null) {
        return 0;
    }
    if ($v['reserve_price'] === null || (float) $v['reserve_price'] <= 0) {
        return 100;
    }
    return (int) min(100, round((float) $v['current_bid'] / (float) $v['reserve_price'] * 100));
}

/** @return array{0: string, 1: string, 2: string} label, css class, Font Awesome icon */
function state_badge(array $v): array
{
    return match (auction_state($v)) {
        'live'        => ['Bidding open', 'badge-live', 'fa-gavel'],
        'closing'     => ['Closing soon', 'badge-closing', 'fa-clock'],
        'upcoming'    => ['Opens ' . format_datetime($v['auction_starts_at'] ?? null, 'j M'), 'badge-upcoming', 'fa-calendar-days'],
        'coming_soon' => ['Coming soon', 'badge-upcoming', 'fa-calendar-days'],
        'ended'       => ['Bidding closed', 'badge-ended', 'fa-flag-checkered'],
        'sold'        => ['Sold', 'badge-sold', 'fa-circle-check'],
        default       => ['Unavailable', 'badge-ended', 'fa-ban'],
    };
}

/**
 * Settles lots whose closing time has passed.
 *
 * The hammer falls on the highest bid from a bidder whose registration deposit is in.
 * Anybody may bid while the lot is open, and those bids show on the lot and push the
 * price along, but a bid from somebody who never paid their registration cannot buy the
 * vehicle — so at the close it falls away and the lot goes to the highest bid behind it
 * that we can actually collect on. If that figure is under the reserve, or nobody
 * verified bid at all, the lot closes below reserve for the office to deal with.
 *
 * Everybody is told this before they bid, on the lot page and in the email they get
 * after bidding, with the lot's own closing time as the deadline to pay.
 */
function close_expired_auctions(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    $pdo = db();
    $expired = $pdo->query("SELECT id, reserve_price, current_bid, high_bidder_id
        FROM vehicles WHERE status = 'active' AND auction_ends_at <= NOW()")->fetchAll();
    if (!$expired) {
        return;
    }

    $verifiedCounts = has_column('users', 'deposit_paid_at');
    $hasSoldVia = has_column('vehicles', 'sold_via');
    $sell = $pdo->prepare('UPDATE vehicles SET status = \'sold\', current_bid = ?, high_bidder_id = ?,
            sold_price = ?, sold_at = auction_ends_at'
        . ($hasSoldVia ? ', sold_via = COALESCE(sold_via, \'auction\')' : '') . ' WHERE id = ?');
    $close = $pdo->prepare("UPDATE vehicles SET status = 'ended' WHERE id = ?");
    $justSold = [];

    foreach ($expired as $lot) {
        $id = (int) $lot['id'];
        // Before the database update has been run there is nothing to check, so the
        // highest bid wins as it always did.
        $winning = $verifiedCounts
            ? verified_high_bid($id)
            : ($lot['current_bid'] !== null
                ? ['user_id' => (int) $lot['high_bidder_id'], 'amount' => (float) $lot['current_bid']]
                : null);
        $reserve = $lot['reserve_price'] !== null ? (float) $lot['reserve_price'] : null;

        if ($winning !== null && ($reserve === null || $winning['amount'] >= $reserve)) {
            $sell->execute([$winning['amount'], $winning['user_id'], $winning['amount'], $id]);
            $justSold[] = $id;
            continue;
        }
        $close->execute([$id]);
    }

    if ($justSold && function_exists('mail_after_response')) {
        mail_after_response(static fn() => mail_winners($justSold));
    }
}

/** @return array{ok: bool, error?: string, amount?: float, extended?: bool, state?: ?array} */
/**
 * Places a bid and returns what happened.
 *
 * $channel and $placedBy record bids the office enters for a bidder — over the phone,
 * on the floor, or at the counter — so the bid history always says who typed it in.
 * Everything else about the bid is identical to one placed on the website.
 */
function place_bid(int $vehicleId, int $userId, float $amount, string $channel = 'online', ?int $placedBy = null): array
{
    $pdo = db();
    $amount = floor($amount);
    $extended = false;
    $channel = isset(BID_CHANNELS[$channel]) ? $channel : 'online';
    try {
        if (REQUIRE_BIDDER_APPROVAL) {
            $check = $pdo->prepare('SELECT role, bidder_status FROM users WHERE id = ?');
            $check->execute([$userId]);
            $bidder = $check->fetch();
            if ($bidder && $bidder['role'] !== 'admin' && $bidder['bidder_status'] !== 'approved') {
                throw new UserFacingException($bidder['bidder_status'] === 'declined'
                    ? 'Your bidder registration was not approved. Please call ' . COMPANY_PHONE . ' so we can sort it out.'
                    : 'Your bidder registration is still being approved. We will activate your bidder number as soon as your registration deposit reflects.');
            }
        }
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT * FROM vehicles WHERE id = ? FOR UPDATE');
        $stmt->execute([$vehicleId]);
        $v = $stmt->fetch();
        if (!$v) {
            throw new UserFacingException('That vehicle could not be found.');
        }
        if (!is_biddable($v)) {
            throw new UserFacingException('Bidding on this lot is closed.');
        }
        $min = min_next_bid($v);
        if ($amount < $min) {
            throw new UserFacingException('Your bid must be at least ' . format_rand($min) . '.');
        }
        if ($amount > $min * 3 && $amount - $min > 250000) {
            throw new UserFacingException('That bid is far above the asking bid of ' . format_rand($min) . '. Please check the amount.');
        }
        if ((int) $v['high_bidder_id'] === $userId && reserve_met($v)) {
            throw new UserFacingException('You are already the highest bidder and the reserve has been met.');
        }

        if (has_column('bids', 'channel')) {
            $pdo->prepare('INSERT INTO bids (vehicle_id, user_id, amount, ip_address, channel, placed_by)
                    VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([$vehicleId, $userId, $amount, $_SERVER['REMOTE_ADDR'] ?? null, $channel, $placedBy]);
        } else {
            // Before the database update has been run.
            $pdo->prepare('INSERT INTO bids (vehicle_id, user_id, amount, ip_address) VALUES (?, ?, ?, ?)')
                ->execute([$vehicleId, $userId, $amount, $_SERVER['REMOTE_ADDR'] ?? null]);
        }

        // Anti-sniping: a bid in the closing minutes gives everyone time to respond.
        $endsAt = $v['auction_ends_at'];
        $end = ts($endsAt);
        if ($end !== null && $end - time() < ANTI_SNIPE_SECONDS) {
            $endsAt = date('Y-m-d H:i:s', time() + ANTI_SNIPE_SECONDS);
            $extended = true;
        }
        $previousLeader = $v['high_bidder_id'] !== null ? (int) $v['high_bidder_id'] : null;
        $pdo->prepare('UPDATE vehicles SET current_bid = ?, bid_count = bid_count + 1, high_bidder_id = ?, auction_ends_at = ? WHERE id = ?')
            ->execute([$amount, $userId, $endsAt, $vehicleId]);
        $pdo->commit();
        notify_bid($vehicleId, $userId, $previousLeader, $amount);
        if (function_exists('max_bids_respond')) {
            max_bids_respond($vehicleId);   // a phone bidder's maximum answers straight away
        }
    } catch (UserFacingException $e) {
        $pdo->rollBack();
        return ['ok' => false, 'error' => $e->getMessage()];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Bid failed: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'Your bid could not be placed. Please try again.'];
    }
    return ['ok' => true, 'amount' => $amount, 'extended' => $extended, 'state' => vehicle_live_state($vehicleId, $userId)];
}

function vehicle_live_state(int $vehicleId, ?int $userId = null): ?array
{
    $stmt = db()->prepare('SELECT id, status, category, starting_bid, reserve_price, current_bid, bid_count, high_bidder_id,
        auction_starts_at, auction_ends_at FROM vehicles WHERE id = ?');
    $stmt->execute([$vehicleId]);
    $v = $stmt->fetch();
    return $v ? live_state($v, $userId) : null;
}

/** Everything the browser needs to refresh a card or the bid panel. */
function live_state(array $v, ?int $userId = null): array
{
    $state = auction_state($v);
    $next = min_next_bid($v);
    [$badge, $badgeClass] = state_badge($v);
    return [
        'id'               => (int) $v['id'],
        'state'            => $state,
        'badge'            => $badge,
        'badge_class'      => $badgeClass,
        'biddable'         => in_array($state, ['live', 'closing'], true),
        'current_bid'      => $v['current_bid'] !== null ? (float) $v['current_bid'] : null,
        'current_bid_fmt'  => $v['current_bid'] !== null ? format_rand($v['current_bid']) : null,
        'next_bid'         => $next,
        'next_bid_fmt'     => format_rand($next),
        'increment'        => bid_increment((float) ($v['current_bid'] ?? $v['starting_bid']), $v['category'] ?? null),
        'increment_fmt'    => format_rand(bid_increment((float) ($v['current_bid'] ?? $v['starting_bid']), $v['category'] ?? null)),
        'bid_count'        => (int) $v['bid_count'],
        'ends_at'          => iso_datetime($v['auction_ends_at']),
        'ends_fmt'         => format_datetime($v['auction_ends_at']),
        'reserve_met'      => reserve_met($v),
        'reserve_progress' => reserve_progress($v),
        'leading'          => $userId !== null && (int) $v['high_bidder_id'] === $userId,
    ];
}

// ── Watchlist ─────────────────────────────────────────────────

/**
 * The latest bid on a lot, for the lot page: when, and by whom in the public form
 * ("Thabo M. · Pretoria", or "You").
 *
 * @return array{at: string, by: string}|null
 */
function last_bid_info(int $vehicleId, ?int $userId = null): ?array
{
    $stmt = db()->prepare('SELECT b.user_id, b.created_at, u.first_name, u.last_name, u.address, u.country, u.bidder_number
        FROM bids b JOIN users u ON u.id = b.user_id WHERE b.vehicle_id = ? ORDER BY b.id DESC LIMIT 1');
    $stmt->execute([$vehicleId]);
    $row = $stmt->fetch();
    if (!$row) {
        return null;
    }
    return [
        'at' => iso_datetime($row['created_at']),
        'by' => $userId !== null && (int) $row['user_id'] === $userId ? 'You' : bidder_public_label($row),
    ];
}

/** @return array<int, int> vehicle ids as keys, for isset() lookups */
function watched_ids(?int $userId): array
{
    if ($userId === null) {
        return [];
    }
    $stmt = db()->prepare('SELECT vehicle_id FROM watchlist WHERE user_id = ?');
    $stmt->execute([$userId]);
    return array_flip(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
}

/** @return array{watching: bool, count: int} */
function toggle_watch(int $userId, int $vehicleId): array
{
    $pdo = db();
    $delete = $pdo->prepare('DELETE FROM watchlist WHERE user_id = ? AND vehicle_id = ?');
    $delete->execute([$userId, $vehicleId]);
    $watching = false;
    if ($delete->rowCount() === 0) {
        $pdo->prepare('INSERT IGNORE INTO watchlist (user_id, vehicle_id) VALUES (?, ?)')->execute([$userId, $vehicleId]);
        $watching = true;
    }
    $count = $pdo->prepare('SELECT COUNT(*) FROM watchlist WHERE vehicle_id = ?');
    $count->execute([$vehicleId]);
    return ['watching' => $watching, 'count' => (int) $count->fetchColumn()];
}

// ── Vehicle queries ───────────────────────────────────────────

function vehicle_base_sql(): string
{
    return "SELECT v.*, e.title AS event_title, e.slug AS event_slug, e.starts_at AS event_starts_at, e.ends_at AS event_ends_at,
            (SELECT COALESCE(i.thumb_path, i.path) FROM vehicle_images i
              WHERE i.vehicle_id = v.id ORDER BY i.sort_order, i.id LIMIT 1) AS cover,
            (SELECT COUNT(*) FROM vehicle_images i2 WHERE i2.vehicle_id = v.id) AS image_count,
            (SELECT COUNT(*) FROM watchlist w WHERE w.vehicle_id = v.id) AS watch_count
        FROM vehicles v
        LEFT JOIN auction_events e ON e.id = v.auction_event_id";
}

/** $where and $order are trusted SQL fragments; values always go through $params. */
function fetch_vehicles(string $where = '1=1', array $params = [], string $order = 'v.auction_ends_at ASC', int $limit = 12, int $offset = 0): array
{
    $sql = vehicle_base_sql() . " WHERE {$where} ORDER BY {$order} LIMIT {$limit} OFFSET {$offset}";
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    // Partner dealers' names never reach a page, feed or post (includes/dealer-names.php), and
    // neither does a VIN (includes/vin.php).
    $rows = function_exists('vehicle_without_dealer') ? array_map('vehicle_without_dealer', $stmt->fetchAll()) : $stmt->fetchAll();
    return function_exists('vehicle_without_vin') ? array_map('vehicle_without_vin', $rows) : $rows;
}

function find_vehicle(?string $slug, ?int $id = null): ?array
{
    if ($slug !== null && $slug !== '') {
        $rows = fetch_vehicles('v.slug = ?', [$slug], 'v.id', 1);
    } elseif ($id) {
        $rows = fetch_vehicles('v.id = ?', [$id], 'v.id', 1);
    } else {
        return null;
    }
    return $rows[0] ?? null;
}

function vehicle_images(int $vehicleId): array
{
    $stmt = db()->prepare('SELECT * FROM vehicle_images WHERE vehicle_id = ? ORDER BY sort_order, id');
    $stmt->execute([$vehicleId]);
    return $stmt->fetchAll();
}

/** @return array{rows: array, total: int, pages: int, page: int} */
function search_vehicles(array $f, int $page = 1, int $perPage = 12): array
{
    $where = [];
    $params = [];

    $show = $f['show'] ?? '';
    if ($show === 'sold') {
        $where[] = "v.status = 'sold'";
    } elseif ($show === 'closed') {
        $where[] = "v.status IN ('ended','sold')";
    } elseif ($show === 'no_reserve' && has_column('vehicles', 'no_reserve')) {
        $where[] = "v.status IN ('active','coming_soon') AND v.no_reserve = 1";
    } else {
        // Closed without a bid: still for sale — on Cash Deal and in-house finance, then into the next auction —
        // until the office relists it or keeps it closed. Shown on Cash Deal and with the rest of the stock as upcoming.
        $noBid = "(v.status = 'ended' AND v.starting_bid > 0 AND v.bid_count = 0"
            . (has_column('vehicles', 'relist_after_event_id') ? ' AND (v.relist_after_event_id IS NULL OR v.relist_after_event_id > 0)' : '') . ')';
        $where[] = match ($show) {
            'buy_now' => $noBid,
            'live'    => "v.status = 'active'",
            'soon'    => "(v.status = 'coming_soon' OR {$noBid})",
            default   => "(v.status IN ('active','coming_soon') OR {$noBid})",
        };
    }
    if (($f['q'] ?? '') !== '') {
        $like = '%' . addcslashes($f['q'], '%_\\') . '%';
        $where[] = "(CONCAT_WS(' ', v.year, v.make, v.model) LIKE ? OR v.body_type LIKE ? OR v.stock_code LIKE ? OR v.description LIKE ?)";
        array_push($params, $like, $like, $like, $like);
    }
    if (isset(CATEGORIES[$f['category'] ?? ''])) {
        $where[] = 'v.category = ?';
        $params[] = $f['category'];
    } elseif (category_group_sql($f['group'] ?? '') !== '') {
        $where[] = category_group_sql($f['group']);
    }
    if (($f['make'] ?? '') !== '') {
        $where[] = 'v.make = ?';
        $params[] = $f['make'];
    }
    if (($f['body'] ?? '') !== '') {
        $where[] = 'v.body_type = ?';
        $params[] = $f['body'];
    }
    if ((int) ($f['year_min'] ?? 0) > 0) {
        $where[] = 'v.year >= ?';
        $params[] = (int) $f['year_min'];
    }
    if ((int) ($f['year_max'] ?? 0) > 0) {
        $where[] = 'v.year <= ?';
        $params[] = (int) $f['year_max'];
    }
    if ((float) ($f['price_max'] ?? 0) > 0) {
        $where[] = 'COALESCE(v.current_bid, v.starting_bid) <= ?';
        $params[] = (float) $f['price_max'];
    }
    if ((int) ($f['event'] ?? 0) > 0) {
        $where[] = 'v.auction_event_id = ?';
        $params[] = (int) $f['event'];
    }

    $whereSql = implode(' AND ', $where);
    $count = db()->prepare("SELECT COUNT(*) FROM vehicles v WHERE {$whereSql}");
    $count->execute($params);
    $total = (int) $count->fetchColumn();

    $pages = max(1, (int) ceil($total / $perPage));
    $page = min(max(1, $page), $pages);
    $order = SORT_OPTIONS[$f['sort'] ?? ''][1] ?? SORT_OPTIONS['ending'][1];
    if (($f['sort'] ?? '') === 'mixed') {
        // Open lots first, cars, bakkies, trucks and plant mixed together. The shuffle is the
        // same all day, so paging never repeats or skips a lot, and changes overnight.
        $order = "v.status <> 'active', CRC32(CONCAT(v.id, '-', " . (int) date('Ymd') . ')), v.id';
    }
    $rows = fetch_vehicles($whereSql, $params, $order, $perPage, ($page - 1) * $perPage);

    return ['rows' => $rows, 'total' => $total, 'pages' => $pages, 'page' => $page];
}

function filter_options(): array
{
    $pdo = db();
    // On sale: open and upcoming lots, plus no-bid lots on Cash Deal (as on the stock page).
    $open = "(status IN ('active','coming_soon') OR (status = 'ended' AND starting_bid > 0 AND bid_count = 0"
        . (has_column('vehicles', 'relist_after_event_id') ? ' AND (relist_after_event_id IS NULL OR relist_after_event_id > 0)' : '') . '))';
    return [
        'categories' => $pdo->query("SELECT category, COUNT(*) FROM vehicles WHERE {$open} GROUP BY category")->fetchAll(PDO::FETCH_KEY_PAIR),
        'makes'      => $pdo->query("SELECT make, COUNT(*) FROM vehicles WHERE {$open} GROUP BY make ORDER BY make")->fetchAll(PDO::FETCH_KEY_PAIR),
        'bodies'     => $pdo->query("SELECT body_type, COUNT(*) FROM vehicles WHERE {$open} AND body_type <> '' GROUP BY body_type ORDER BY body_type")->fetchAll(PDO::FETCH_KEY_PAIR),
        'years'      => $pdo->query("SELECT MIN(year) AS min_year, MAX(year) AS max_year FROM vehicles WHERE {$open}")->fetch(),
    ];
}

function related_vehicles(array $v, int $limit = 8): array
{
    return fetch_vehicles(
        "v.status = 'active' AND v.id <> ? AND v.category = ?",
        [(int) $v['id'], $v['category']],
        '(v.body_type = ' . db()->quote((string) $v['body_type']) . ') DESC, v.auction_ends_at ASC',
        $limit
    );
}

function auction_events_with_stats(bool $includeClosed = false, bool $includeUnpublished = false): array
{
    $where = [];
    if (!$includeUnpublished) {
        $where[] = 'e.is_published = 1';
    }
    if (!$includeClosed) {
        $where[] = 'COALESCE(s.open_lots, 0) > 0';
    }
    // Lot aggregates come from a derived table, so the query runs under ONLY_FULL_GROUP_BY
    // (MySQL 8's default) as well as on MariaDB.
    $sql = "SELECT e.*,
                COALESCE(s.lot_count, 0) AS lot_count,
                COALESCE(s.open_lots, 0) AS open_lots,
                COALESCE(s.total_bids, 0) AS total_bids,
                s.next_close, s.last_close, s.categories,
                (SELECT COALESCE(i.thumb_path, i.path) FROM vehicles v2
                   JOIN vehicle_images i ON i.vehicle_id = v2.id
                  WHERE v2.auction_event_id = e.id
                  ORDER BY v2.lot_number, i.sort_order LIMIT 1) AS cover
            FROM auction_events e
            LEFT JOIN (
                SELECT auction_event_id,
                       COUNT(*) AS lot_count,
                       SUM(status = 'active') AS open_lots,
                       SUM(bid_count) AS total_bids,
                       MIN(CASE WHEN status = 'active' THEN auction_ends_at END) AS next_close,
                       MAX(auction_ends_at) AS last_close,
                       GROUP_CONCAT(DISTINCT category) AS categories
                  FROM vehicles
                 WHERE auction_event_id IS NOT NULL AND status NOT IN ('draft','withdrawn')
                 GROUP BY auction_event_id
            ) s ON s.auction_event_id = e.id"
        . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
        . ' ORDER BY e.is_featured DESC, s.next_close IS NULL, s.next_close ASC, e.ends_at DESC';
    return db()->query($sql)->fetchAll();
}

// ── Homepage extras ───────────────────────────────────────────

/**
 * The figures the home page, the about page and the footer quote.
 *
 * Stock, lots and bids are counted live. The totals that reach back past this website —
 * auctions held and vehicles sold since the company started — begin at the figures an
 * admin types in on Admin → Home page figures and grow as the site sells more, so they
 * never go backwards and never read zero on a quiet week.
 */
function site_stats(): array
{
    $row = db()->query("SELECT
            COALESCE(SUM(status IN ('active','coming_soon')), 0) AS in_stock,
            COALESCE(SUM(status = 'active'), 0) AS open_lots,
            COALESCE(SUM(status = 'coming_soon'), 0) AS coming_soon,
            COALESCE(SUM(status = 'sold'), 0) AS sold_here,
            COUNT(DISTINCT make) AS makes,
            (SELECT COUNT(*) FROM bids) AS bids,
            (SELECT COUNT(*) FROM users WHERE role = 'bidder') AS bidders,
            (SELECT COUNT(*) FROM vehicle_images) AS photos
        FROM vehicles")->fetch();
    $stats = array_map('intval', $row);

    $stats['events_live'] = (int) db()->query("SELECT COUNT(*) FROM auction_events
        WHERE is_published = 1 AND ends_at >= NOW()")->fetchColumn();
    $stats['events_closed'] = (int) db()->query("SELECT COUNT(*) FROM auction_events
        WHERE is_published = 1 AND ends_at < NOW()")->fetchColumn();

    // Everything sold and every auction run before this website went up.
    $pastSold = (int) (setting('stats_past_vehicles_sold', '') !== '' ? setting('stats_past_vehicles_sold', '') : '25000');   // Momentum: 25 000 sold since 2010
    $pastAuctions = (int) setting('stats_past_auctions', '0');

    $stats['sold'] = $pastSold + $stats['sold_here'];
    $stats['auctions_held'] = $pastAuctions + $stats['events_closed'];
    $stats['auctions_open'] = $stats['events_live'];
    $stats['years'] = max(1, (int) date('Y') - COMPANY_FOUNDED);

    // An admin can override any headline figure with a number of their own.
    foreach (['sold' => 'stats_vehicles_sold_override', 'auctions_held' => 'stats_auctions_override',
              'bidders' => 'stats_bidders_override'] as $key => $name) {
        $override = trim(setting($name, ''));
        if ($override !== '' && ctype_digit($override)) {
            $stats[$key] = (int) $override;
        }
    }
    return $stats;
}

/**
 * The makes with the most stock open, for the row of links in the footer.
 *
 * Cached for the length of the request: the footer is on every page, and this should
 * never be the query that makes a page feel slow.
 *
 * @return list<array{make: string, n: int}>
 */
function footer_makes(int $limit = 14): array
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    try {
        $stmt = db()->prepare("SELECT make, COUNT(*) n FROM vehicles
            WHERE make <> '' AND status IN ('active','coming_soon')
            GROUP BY make HAVING n > 0 ORDER BY n DESC, make ASC LIMIT ?");
        $stmt->bindValue(1, max(1, min(30, $limit)), PDO::PARAM_INT);
        $stmt->execute();
        $cache = $stmt->fetchAll();
    } catch (Throwable $e) {
        $cache = [];
    }
    return $cache;
}

/** Live ticker: latest bids (bidder numbers only), topped up with lots closing next. */
/**
 * The Hot list: lots an admin picked (Vehicles → "Add to the homepage Hot list"), newest
 * first, topped up with the live lots drawing the most bids and watchers right now — so it
 * changes by itself as bidding moves. $skip: lots to leave out (already shown nearby).
 *
 * @param list<int> $skip
 */
function hot_list(int $limit = 10, array $skip = []): array
{
    $hot = fetch_vehicles("v.status = 'active' AND v.featured = 1", [], 'COALESCE(v.source_created_at, v.created_at) DESC', $limit);
    if (count($hot) < $limit) {
        $leaveOut = implode(',', array_map('intval', array_merge([0], array_column($hot, 'id'), $skip)));
        $hot = array_merge($hot, fetch_vehicles("v.status = 'active' AND v.featured = 0 AND v.id NOT IN ({$leaveOut})",
            [], 'v.bid_count + watch_count DESC, v.views DESC, COALESCE(v.source_created_at, v.created_at) DESC', $limit - count($hot)));
    }
    return $hot;
}

/**
 * The live ticker: the latest bids with the Hot list mixed in (one HOT lot after each bid),
 * then lots closing soon to fill it up.
 */
function ticker_items(int $limit = 12): array
{
    $items = [];
    $bids = db()->query("SELECT b.amount, b.created_at, u.bidder_number, v.slug, v.year, v.make, v.model,
            v.status, v.auction_ends_at, v.lot_number,
            (SELECT COALESCE(i.thumb_path, i.path) FROM vehicle_images i
              WHERE i.vehicle_id = v.id ORDER BY i.sort_order, i.id LIMIT 1) AS cover
        FROM bids b JOIN users u ON u.id = b.user_id JOIN vehicles v ON v.id = b.vehicle_id
        ORDER BY b.id DESC LIMIT {$limit}")->fetchAll();
    foreach ($bids as $b) {
        $open = $b['status'] === 'active' && $b['auction_ends_at'] && strtotime((string) $b['auction_ends_at']) > time();
        $items[] = [
            'kind'   => 'bid',
            'lot'    => (string) ($b['lot_number'] ?? ''),
            'label'  => 'New bid',   // bidder numbers stay private
            'amount' => format_rand($b['amount']),
            'title'  => vehicle_title($b),
            'url'    => vehicle_url($b),
            'image'  => media($b['cover'] ?? null),
            'meta'   => format_datetime($b['created_at'], 'j M, H:i'),
            'ends'   => $open ? iso_datetime($b['auction_ends_at']) : '',
        ];
    }

    // Hot lots with a photo of their own, mixed in: bid, HOT, bid, HOT…
    $hotItems = [];
    foreach (array_filter(hot_list(6), static fn($v) => !empty($v['cover'])) as $v) {
        $hotItems[] = [
            'kind'   => 'hot',
            'id'     => (int) $v['id'],
            'lot'    => (string) ($v['lot_number'] ?? ''),
            'label'  => (int) $v['bid_count'] > 0 ? 'Hot · ' . (int) $v['bid_count'] . ' bid' . ((int) $v['bid_count'] === 1 ? '' : 's') : 'Hot pick',
            'amount' => format_rand($v['current_bid'] ?? $v['starting_bid']),
            'title'  => vehicle_title($v),
            'url'    => vehicle_url($v),
            'image'  => media($v['cover']),
            'meta'   => $v['auction_ends_at'] ? 'Closes ' . format_datetime($v['auction_ends_at'], 'j M H:i') : '',
            'ends'   => $v['auction_ends_at'] && strtotime((string) $v['auction_ends_at']) > time() ? iso_datetime($v['auction_ends_at']) : '',
        ];
    }
    if ($hotItems) {
        $bidItems = array_slice($items, 0, max(1, $limit - count($hotItems)));
        $items = [];
        while ($bidItems || $hotItems) {
            if ($bidItems) {
                $items[] = array_shift($bidItems);
            }
            if ($hotItems) {
                $items[] = array_shift($hotItems);
            }
        }
    }
    $shown = array_filter(array_column($items, 'id'));

    if (count($items) < $limit) {
        // Only lots with a photo of their own, so the ticker never shows a placeholder.
        $closing = fetch_vehicles("v.status = 'active' AND v.auction_ends_at > NOW()
            AND v.id NOT IN (" . implode(',', array_map('intval', array_merge([0], $shown))) . ")
            AND EXISTS (SELECT 1 FROM vehicle_images vi WHERE vi.vehicle_id = v.id)", [], 'v.auction_ends_at ASC', $limit - count($items));
        foreach ($closing as $v) {
            $items[] = [
                'kind'   => 'lot',
                'lot'    => (string) ($v['lot_number'] ?? ''),
                'label'  => $v['current_bid'] !== null ? 'Current bid' : 'Opening bid',
                'amount' => format_rand($v['current_bid'] ?? $v['starting_bid']),
                'title'  => vehicle_title($v),
                'url'    => vehicle_url($v),
                'image'  => media($v['cover'] ?? null),
                'meta'   => 'Closes ' . format_datetime($v['auction_ends_at'], 'j M H:i'),
                'ends'   => iso_datetime($v['auction_ends_at']),
            ];
        }
    }
    return $items;
}

/** The messages used until an admin writes their own. @return list<string> */
function announcement_defaults(): array
{
    return [
        'Momentum Auctions — vehicles, trucks & equipment from financial institutions, on auction every week',
        'Pre-Auction Cash Deals: secure a vehicle before the auction — no bidding, no hidden costs',
        'Free to browse and register · a refundable deposit of ' . registration_deposit_range()
            . ' activates your bidder number',
        'Register · Bid · Drive — viewing every ' . VIEWING_DAY . ' for registered bidders, collection at our auction warehouse',
        'Auction warehouse: ' . COMPANY_ADDRESS,
        'Head office: ' . COMPANY_HEAD_OFFICE,
        'Speak to our team on ' . COMPANY_PHONE_LINES,
        'In-house finance — no banks, no ITC checks',
    ];
}

/** The scrolling messages at the top of every page — from Admin → Announcements. */
function announcements(): array
{
    if (!has_tables('announcements')) {
        return announcement_defaults();
    }
    $rows = db()->query('SELECT message FROM announcements WHERE is_active = 1 ORDER BY sort_order, id')
        ->fetchAll(PDO::FETCH_COLUMN);
    return $rows ?: announcement_defaults();
}

// ── Enquiries ─────────────────────────────────────────────────

function create_enquiry(string $type, array $data, ?int $vehicleId = null, array $details = []): int
{
    $clip = static fn(?string $value, int $length): ?string => ($value === null || trim($value) === '') ? null : mb_substr(trim($value), 0, $length);
    if (function_exists('referral_cookie') && ($ref = referral_cookie()) !== '') {
        $details['ref'] = $ref;   // came through somebody's Bring a buyer link (Admin → Buyer database)
    }
    if (function_exists('lead_source') && lead_source() !== '' && !isset($details['source'])) {
        $details['source'] = lead_source();   // Admin → Lead sources
    }
    db()->prepare('INSERT INTO enquiries (type, vehicle_id, user_id, name, email, phone, alt_phone, location, subject, message, details)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([
        $type,
        $vehicleId,
        user_id(),
        $clip($data['name'] ?? '', 150) ?? 'Unknown',
        $clip($data['email'] ?? null, 190),
        $clip($data['phone'] ?? null, 40),
        $clip($data['alt_phone'] ?? null, 40),
        $clip($data['location'] ?? null, 150),
        $clip($data['subject'] ?? null, 150),
        $clip($data['message'] ?? null, 5000),
        $details ? json_encode($details, JSON_UNESCAPED_UNICODE) : null,
    ]);
    $enquiryId = (int) db()->lastInsertId();
    track_event('generate_lead', ['enquiry_type' => $type]);
    if (function_exists('career_lead_from_enquiry')) {
        try {
            career_lead_from_enquiry($enquiryId, $type, $data, $vehicleId);   // came through a careers applicant's link?
        } catch (Throwable) {
            // never stop an enquiry over this
        }
    }

    if (function_exists('mail_after_response')) {
        $vehicle = $vehicleId !== null ? find_vehicle(null, $vehicleId) : null;
        $ownReply = !empty($details['bn']);   // a Cash Deal request sends its own, fuller emails (includes/buy-now.php)
        $vinRequest = !empty($details['vin_request']);   // a VIN request gets the VIN policy instead (vin-policy.php)
        mail_after_response(static function () use ($type, $data, $vehicle, $ownReply, $vinRequest): void {
            if ($ownReply) {
                return;
            }
            mail_enquiry_admin($type, $data, $vehicle);
            // A Cash Deal request gets the full picture (price, steps, Buyer's Code, terms, company details).
            // In-house finance sends its own reply (the quotation), so no second "we have your message".
            if (!$vinRequest && $type !== 'finance' && !(in_array($type, ['offer', 'buy_now'], true) && $vehicle && mail_pre_auction_ack($data, $vehicle))) {
                mail_enquiry_ack($data);
            }
        });
    }
    return $enquiryId;
}

/** Confirms a bid to the bidder, and tells whoever was leading that they have been outbid. */
function notify_bid(int $vehicleId, int $bidderId, ?int $previousLeader, float $amount): void
{
    if (!function_exists('mail_after_response')) {
        return;
    }
    mail_after_response(static function () use ($vehicleId, $bidderId, $previousLeader, $amount): void {
        $vehicle = find_vehicle(null, $vehicleId);
        if (!$vehicle) {
            return;
        }
        $extra = (has_column('users', 'deposit_paid_at') ? ', deposit_paid_at' : '') . (has_column('users', 'bid_mode') ? ', bid_mode' : '');
        $people = db()->prepare("SELECT id, email, first_name, last_name, bidder_number{$extra} FROM users WHERE id = ?");
        $people->execute([$bidderId]);
        if ($bidder = $people->fetch()) {
            mail_bid_placed($bidder, $vehicle, $amount);
        }
        if ($previousLeader !== null && $previousLeader !== $bidderId) {
            $people->execute([$previousLeader]);
            if ($loser = $people->fetch()) {
                mail_outbid($loser, $vehicle, $amount);
            }
        }
        if (function_exists('buyer_bid_updates')) {
            buyer_bid_updates($vehicleId, $bidderId);   // WhatsApp updates for those who asked (Admin → Buyer messages)
        }
    });
}

// ── Images ────────────────────────────────────────────────────

/** Re-encodes an image as a JPEG no wider than $maxWidth (strips metadata, fixes rotation). */
function resize_image(string $source, string $destination, int $maxWidth, int $quality = 82): bool
{
    $info = @getimagesize($source);
    if ($info === false) {
        return false;
    }
    [$width, $height, $type] = $info;
    $image = match ($type) {
        IMAGETYPE_JPEG => @imagecreatefromjpeg($source),
        IMAGETYPE_PNG  => @imagecreatefrompng($source),
        IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($source) : false,
        default        => false,
    };
    if ($image === false) {
        return false;
    }
    if ($type === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
        $orientation = (int) ((@exif_read_data($source) ?: [])['Orientation'] ?? 1);
        $angle = [3 => 180, 6 => -90, 8 => 90][$orientation] ?? 0;
        if ($angle !== 0) {
            $rotated = imagerotate($image, $angle, 0);
            if ($rotated !== false) {
                imagedestroy($image);
                $image = $rotated;
                $width = imagesx($image);
                $height = imagesy($image);
            }
        }
    }
    $scale = min(1, $maxWidth / max(1, $width));
    $newWidth = max(1, (int) round($width * $scale));
    $newHeight = max(1, (int) round($height * $scale));
    $canvas = imagecreatetruecolor($newWidth, $newHeight);
    imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 255, 255, 255));
    imagecopyresampled($canvas, $image, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);
    if (!is_dir(dirname($destination))) {
        mkdir(dirname($destination), 0775, true);
    }
    $ok = imagejpeg($canvas, $destination, $quality);
    imagedestroy($image);
    imagedestroy($canvas);
    return $ok;
}

/** Normalises $_FILES[$field] (single or multiple) into a list of file arrays. */
function uploaded_files(string $field): array
{
    $raw = $_FILES[$field] ?? null;
    if (!is_array($raw) || !isset($raw['name'])) {
        return [];
    }
    if (!is_array($raw['name'])) {
        return [$raw];
    }
    $files = [];
    foreach (array_keys($raw['name']) as $i) {
        $files[] = [
            'name'     => $raw['name'][$i],
            'type'     => $raw['type'][$i],
            'tmp_name' => $raw['tmp_name'][$i],
            'error'    => $raw['error'][$i],
            'size'     => $raw['size'][$i],
        ];
    }
    return $files;
}

/** @return array{path: string, thumb_path: string, original_name: string}|null */
function store_uploaded_image(array $file, string $relativeDir): ?array
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $file['tmp_name'])) {
        return null;
    }
    if ((int) $file['size'] > 12 * 1024 * 1024) {
        return null;
    }
    $mime = class_exists('finfo')
        ? (new finfo(FILEINFO_MIME_TYPE))->file((string) $file['tmp_name'])
        : ((@getimagesize((string) $file['tmp_name']) ?: [])['mime'] ?? '');
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
        return null;
    }
    $dir = trim($relativeDir, '/');
    $name = date('Ymd-His') . '-' . bin2hex(random_bytes(4));
    $path = "{$dir}/{$name}.jpg";
    $thumb = "{$dir}/{$name}_thumb.jpg";
    if (!is_dir(APP_ROOT . '/' . $dir)) {
        @mkdir(APP_ROOT . '/' . $dir, 0755, true);
    }
    if (!resize_image((string) $file['tmp_name'], APP_ROOT . '/' . $path, 1600, 85)) {
        return null;
    }
    $originalName = mb_substr((string) $file['name'], 0, 190);
    // Lot photos go to ImageKit, which makes the smaller sizes itself. Private uploads
    // (enquiry photos) never leave this server.
    if ((str_starts_with($dir, 'uploads/vehicles/') || $dir === 'uploads/testimonials') && imagekit_ready()) {
        $uploaded = imagekit_upload(APP_ROOT . '/' . $path, basename($path), substr($dir, strlen('uploads/')));
        if ($uploaded !== null) {
            @unlink(APP_ROOT . '/' . $path);
            return ['path' => imagekit_variant($uploaded['url'], IMAGEKIT_FULL),
                'thumb_path' => imagekit_variant($uploaded['url'], IMAGEKIT_THUMB), 'original_name' => $originalName];
        }
    }
    resize_image(APP_ROOT . '/' . $path, APP_ROOT . '/' . $thumb, 640, 78);
    return ['path' => $path, 'thumb_path' => $thumb, 'original_name' => $originalName];
}

// ── Pagination ────────────────────────────────────────────────

function pagination_links(int $page, int $pages, array $query = []): string
{
    if ($pages <= 1) {
        return '';
    }
    $query = array_filter($query, static fn($v) => $v !== '' && $v !== null);
    $href = static fn(int $p): string => e(current_path() . '?' . http_build_query(['page' => $p] + $query));

    $html = '<nav class="pagination" aria-label="Pagination">';
    if ($page > 1) {
        $html .= '<a href="' . $href($page - 1) . '" aria-label="Previous page"><i class="fa-solid fa-chevron-left"></i></a>';
    }
    $window = array_unique(array_filter(
        [1, $page - 2, $page - 1, $page, $page + 1, $page + 2, $pages],
        static fn(int $p) => $p >= 1 && $p <= $pages
    ));
    sort($window);
    $previous = 0;
    foreach ($window as $p) {
        if ($p - $previous > 1) {
            $html .= '<span class="gap">&hellip;</span>';
        }
        $html .= $p === $page
            ? '<span class="current" aria-current="page">' . $p . '</span>'
            : '<a href="' . $href($p) . '">' . $p . '</a>';
        $previous = $p;
    }
    if ($page < $pages) {
        $html .= '<a href="' . $href($page + 1) . '" aria-label="Next page"><i class="fa-solid fa-chevron-right"></i></a>';
    }
    return $html . '</nav>';
}

// ── Uncaught errors ───────────────────────────────────────────

function handle_uncaught_exception(Throwable $e): void
{
    error_log(sprintf('Uncaught %s: %s in %s:%d', $e::class, $e->getMessage(), $e->getFile(), $e->getLine()));
    if ($e instanceof PDOException && (int) ($e->errorInfo[1] ?? 0) === 1146) {
        render_setup_page(
            'The database is empty',
            'The website reached its database, but the tables have not been created yet. Open <a href="' . url('setup.php') . '"><strong>setup.php</strong></a> and press <strong>Create the tables</strong>, then create your admin login.',
            APP_DEBUG ? $e->getMessage() : null
        );
    }
    render_setup_page(
        'Something went wrong',
        'Sorry, this page could not be loaded. Please try again in a moment or call us on ' . e(COMPANY_PHONE) . '.',
        APP_DEBUG ? (string) $e : null,
        500
    );
}

// ── DEKRA inspection ──────────────────────────────────────────

/**
 * The inspection report for a lot. Partner stock arrives graded; anything else is offered
 * "on request" until an admin records the grade.
 *
 * @return array{has: bool, grade: string, short: string, url: string}
 */
/** What each DEKRA grade means, in words a buyer can act on. */
const DEKRA_GRADES = [
    'A' => ['Excellent', 'No structural faults found. Cosmetic wear only, if any.'],
    'B' => ['Good', 'Sound mechanically, with cosmetic marks or minor repairs noted in the report.'],
    'C' => ['Fair', 'Roadworthy, with faults listed in the report that you should budget for.'],
    'D' => ['Needs work', 'Faults significant enough to be worth reading the report before you bid.'],
    'E' => ['Spares or repair', 'Sold as it stands. Read the report before you bid.'],
];

function dekra_status(array $v): array
{
    $grade = trim((string) ($v['dekra_grade'] ?? ''));
    if ($grade === '') {
        $condition = trim((string) ($v['vehicle_condition'] ?? ''));
        if ($condition !== '' && stripos($condition, 'dekra') !== false) {
            $grade = $condition;
        }
    }
    $short = $grade !== '' ? trim((string) preg_replace('~^(dekra\s*)?(grade\s*)?~i', '', $grade)) : '';
    $short = $short !== '' ? $short : $grade;

    // The single letter off the front of the grade, when there is one: "A" from "Grade A1".
    $letter = '';
    if ($short !== '' && preg_match('~^([A-E])~i', $short, $m)) {
        $letter = strtoupper($m[1]);
    }

    // The report as a tier: Platinum, Gold or Green. Older lots carry a letter: A shows as Platinum,
    // B as Gold, C as Green (D and E have no tier and keep the plain seal).
    $tier = preg_match('~\b(platinum|gold|green)\b~i', $grade, $m) ? strtolower($m[1]) : (['A' => 'platinum', 'B' => 'gold', 'C' => 'green'][$letter] ?? '');
    if ($tier !== '') {
        $letter = '';
        $grade = 'DEKRA ' . REPORT_TIERS[$tier][0];
        $short = REPORT_TIERS[$tier][0];
    }

    return [
        'tier'    => $tier,
        'has'     => $grade !== '',
        'grade'   => $grade,
        'short'   => $short,
        'letter'  => $letter,
        'word'    => $letter !== '' ? DEKRA_GRADES[$letter][0] : '',
        'meaning' => $tier !== '' ? REPORT_TIERS[$tier][3] : ($letter !== '' ? DEKRA_GRADES[$letter][1] : ''),
        'url'     => trim((string) ($v['dekra_url'] ?? '')),
    ];
}

/**
 * Where our vehicles come from, in one place so every page says the same thing: we do not buy or keep
 * stock of our own. 'short' is for a lot's description; 'points' for the home page.
 */
function vehicle_source_note(string $form = 'short'): string|array
{
    return $form === 'points' ? [
        ['fa-building-columns', 'Liquidations and bank repossessions', 'Every vehicle here comes to auction from a liquidation or a bank repossession.'],
        ['fa-ban', 'We do not buy or keep stock', SITE_NAME . ' does not own these vehicles and holds no stock of its own. We auction them.'],
        ['fa-clock', 'What you see is what is available', 'Only the vehicles advertised now are available. When one is sold, it is gone — we cannot order another.'],
    ] : 'Like every vehicle at ' . SITE_NAME . ', it comes to auction from a liquidation or a bank repossession. We do not buy or keep stock, so it is available only while it is advertised, and it is sold as it stands (voetstoots).';
}

/** Why Momentum does not send DEKRA reports freely, e.g. on WhatsApp: shown under the report on a vehicle page. */
const DEKRA_REPORT_POLICY = [
    ['Fraud prevention', 'To prevent scammers from downloading, editing, manipulating or reusing DEKRA reports to advertise fraudulent vehicle listings.'],
    ['Protection against impersonation', 'Inspection documents contain vehicle information that could be misused by individuals impersonating Momentum Auctions or falsely advertising vehicles.'],
    ['Document authenticity and accountability', 'By making the report available at our premises during a vehicle preview or test drive, clients can verify the report against the actual vehicle and receive assistance from our representatives.'],
];

/** The law behind the DEKRA report policy, in short. A plain-language summary, not legal advice. */
const DEKRA_REPORT_LAW = [
    ['Cybercrimes Act 19 of 2020, sections 8 and 9', 'Cyber fraud, and creating, altering or passing off a false document or data to deceive, are crimes. An edited report used to sell a vehicle falls under both.'],
    ['Consumer Protection Act 68 of 2008, section 41', 'False or misleading claims about a vehicle\'s condition, or about being linked to another business, are unlawful.'],
    ['Protection of Personal Information Act 4 of 2013, section 19', 'We must keep personal information secure. A report can carry a vehicle\'s registration, VIN and owner details.'],
    ['Copyright Act 98 of 1978', 'The report is DEKRA\'s work, so we do not hand out copies freely.'],
];

/** The DEKRA sticker tiers: name, ring colour, deep colour, and what the sticker means for the buyer. */
const REPORT_TIERS = [
    'platinum' => ['Platinum', '#8d9299', '#5f646b', 'Passed the roadworthy test. Ready to go, with a roadworthy certificate.'],
    'gold'     => ['Gold', '#d9a514', '#a67c00', 'No roadworthy-related issues identified. Expected to pass roadworthy, but may still need servicing.'],
    'green'    => ['Green', '#a00d25', '#121268', 'Inspected, but roadworthy-related issues may have been identified. Repairs may be needed before it passes roadworthy.'],
];

/**
 * Our own seal for a lot that carries an inspection report: a coloured ring with the tier (or grade)
 * around the top, and a tick in the middle. Drawn as SVG so it is sharp at any size. It names the
 * report in plain words; it is not the inspection company's own sticker or logo.
 * Returns '' for a lot with no report recorded, so nothing is claimed that is not on file.
 */
function report_seal(array $dekra, string $size = 'sm'): string
{
    static $n = 0;
    if (!$dekra['has']) {
        return '';
    }
    $n++;
    if ($dekra['tier'] !== '' && is_file(APP_ROOT . '/assets/img/dekra/dekra-' . $dekra['tier'] . '.webp')) {
        // The DEKRA sticker itself, as the office supplied it.
        $file = 'img/dekra/dekra-' . $dekra['tier'];
        return '<span class="report-seal report-seal-' . ($size === 'lg' ? 'lg' : 'sm') . ' is-dekra" title="' . e($dekra['grade'] . ': ' . $dekra['meaning']) . '">'
            . '<picture><source srcset="' . e(asset($file . '.webp')) . '" type="image/webp"><img src="' . e(asset($file . '.png')) . '" alt="' . e($dekra['grade']) . '" width="120" height="120" loading="lazy"></picture></span>';
    }
    if ($dekra['tier'] !== '') {
        [$top, $ring, $deep] = REPORT_TIERS[$dekra['tier']];
    } elseif ($dekra['letter'] !== '') {
        $top = 'Grade ' . $dekra['letter'];
        [$ring, $deep] = match ($dekra['letter']) { 'A', 'B' => ['#a00d25', '#121268'], 'C', 'D' => ['#c28a12', '#8a5f09'], default => ['#a3202f', '#7a1220'] };
    } else {
        $top = 'Inspected';
        [$ring, $deep] = ['#0d1270', '#05053a'];
    }
    $label = trim($dekra['grade']) . ' — inspection report on file';
    $id = 'rs' . $n;
    $top = strtoupper($top);
    $spacing = strlen($top) > 8 ? 1.5 : 3;
    return '<span class="report-seal report-seal-' . ($size === 'lg' ? 'lg' : 'sm') . '" title="' . e($label) . '">'
        . '<svg viewBox="0 0 120 120" role="img" aria-label="' . e($label) . '">'
        . '<defs><path id="' . $id . 't" d="M 19 60 A 41 41 0 0 1 101 60"/></defs>'
        . '<circle cx="60" cy="60" r="58" fill="' . $ring . '" stroke="#fff" stroke-width="3"/>'
        . '<circle cx="60" cy="66" r="30" fill="#fff"/>'
        . '<text fill="#fff" text-anchor="middle" style="font:800 16px sans-serif;letter-spacing:' . $spacing . 'px"><textPath href="#' . $id . 't" startOffset="50%">' . e($top) . '</textPath></text>'
        . '<path d="M46 66 l9 9 l19 -21" fill="none" stroke="' . $deep . '" stroke-width="8" stroke-linecap="round" stroke-linejoin="round"/>'
        . '</svg></span>';
}

/**
 * The DEKRA sticker, the way it appears on a windscreen at the warehouse.
 *
 * $size is 'sm' on a card and 'lg' over the main photo on a lot page. A lot with no
 * grade gets the same sticker shape reading "on request", so the layout does not jump
 * between a graded lot and an ungraded one.
 */
function dekra_sticker(array $dekra, string $size = 'sm'): string
{
    $class = 'dekra-sticker dekra-' . ($size === 'lg' ? 'lg' : 'sm');
    if (!$dekra['has']) {
        return '<span class="' . $class . ' is-plain" title="An inspection report can be arranged for this lot">'
            . '<span class="ds-mark">DEKRA</span>'
            . '<span class="ds-grade"><i class="fa-solid fa-clipboard-check"></i></span>'
            . '<span class="ds-word">On request</span></span>';
    }
    $letter = $dekra['letter'] !== '' ? $dekra['letter'] : '&check;';
    $title = $dekra['grade'] . ($dekra['meaning'] !== '' ? ' — ' . $dekra['meaning'] : '');
    return '<span class="' . $class . ' is-graded grade-' . strtolower($dekra['letter'] ?: 'x') . '"'
        . ' title="' . e($title) . '">'
        . '<span class="ds-mark">DEKRA</span>'
        . '<span class="ds-grade">' . $letter . '</span>'
        . '<span class="ds-word">' . e($dekra['word'] !== '' ? $dekra['word'] : 'Inspected') . '</span></span>';
}

/**
 * How a sold lot changed hands, ready to print.
 *
 * Lots sold before this was recorded fall back to the auction, which is how almost
 * every one of them went.
 *
 * @return array{key: string, label: string, icon: string, note: string}
 */
function sold_via(array $v): array
{
    $key = (string) ($v['sold_via'] ?? '');
    if (!isset(SOLD_VIA[$key])) {
        $key = 'auction';
    }
    [$label, $icon, $note] = SOLD_VIA[$key];
    return ['key' => $key, 'label' => $label, 'icon' => $icon, 'note' => $note];
}

/**
 * The schema.org description of a lot, for the search engines.
 *
 * Google reads this to build the result that shows a photo, the price and the mileage
 * rather than a line of blue text — which is most of the difference between a lot being
 * found and being scrolled past. It is a Vehicle with an Offer attached; a lot that has
 * sold says so, which keeps it in the index as a price reference without advertising
 * something nobody can buy.
 *
 * @param array $v      a row from fetch_vehicles()
 * @param array $photos the gallery, largest first: [['src' => url], …] or [url, …]
 */
function vehicle_structured_data(array $v, array $photos = []): string
{
    $title = vehicle_title($v);
    $sold = auction_state($v) === 'sold';
    $dekra = dekra_status($v);

    $images = [];
    foreach (array_slice($photos, 0, 6) as $photo) {
        $src = is_array($photo) ? (string) ($photo['src'] ?? '') : (string) $photo;
        if ($src === '') {
            continue;
        }
        $images[] = absolute_link($src);
    }

    $keep = static fn($value) => $value !== null && $value !== '' && $value !== [];
    $data = array_filter([
        '@context'    => 'https://schema.org',
        '@type'       => 'Vehicle',
        'name'        => $title,
        'url'         => absolute_url('vehicle.php?slug=' . rawurlencode((string) $v['slug'])),
        'sku'         => $v['stock_code'] ?: null,
        'description' => mb_substr(trim((string) ($v['description'] ?? '')), 0, 450) ?: $title,
        'image'       => $images ?: null,
        // Makes and models keep the spelling the trade uses — BMW, GD-6, 118i — so a
        // search for the model as people write it still matches.
        'brand'       => $v['make'] ? ['@type' => 'Brand', 'name' => make_label((string) $v['make'])] : null,
        'model'       => trim((string) $v['model']) ?: null,
        'vehicleModelDate'     => $v['year'] ? (string) $v['year'] : null,
        'color'                => $v['colour'] ? nice_label((string) $v['colour']) : null,
        'bodyType'             => $v['body_type'] ? nice_label((string) $v['body_type']) : null,
        'fuelType'             => $v['fuel_type'] ? nice_label((string) $v['fuel_type']) : null,
        'vehicleTransmission'  => $v['transmission'] ? nice_label((string) $v['transmission']) : null,
        'vehicleConfiguration' => $dekra['has'] ? $dekra['grade'] : null,
        'mileageFromOdometer'  => (int) ($v['mileage'] ?? 0) > 0
            ? ['@type' => 'QuantitativeValue', 'value' => (int) $v['mileage'], 'unitCode' => 'KMT']
            : null,
        'itemCondition' => 'https://schema.org/UsedCondition',
    ], $keep);

    $price = $sold
        ? (SHOW_SOLD_PRICES ? (float) ($v['sold_price'] ?? 0) : 0.0)
        : (float) ($v['current_bid'] ?? $v['starting_bid'] ?? 0);

    $data['offers'] = array_filter([
        '@type'         => 'Offer',
        'url'           => $data['url'],
        'priceCurrency' => 'ZAR',
        'price'         => $price > 0 ? number_format($price, 2, '.', '') : null,
        'availability'  => $sold ? 'https://schema.org/SoldOut' : 'https://schema.org/InStock',
        'itemCondition' => 'https://schema.org/UsedCondition',
        'validThrough'  => !$sold && !empty($v['auction_ends_at'])
            ? date('c', (int) strtotime((string) $v['auction_ends_at'])) : null,
        'seller'        => ['@type' => 'AutoDealer', 'name' => SITE_NAME, 'url' => absolute_url()],
        'areaServed'    => sadc_area_served(),
        'eligibleRegion' => sadc_area_served(),
        // Delivery is free inside South Africa; other SADC countries are quoted per vehicle.
        'shippingDetails' => [
            '@type'               => 'OfferShippingDetails',
            'shippingRate'        => ['@type' => 'MonetaryAmount', 'value' => '0', 'currency' => 'ZAR'],
            'shippingDestination' => ['@type' => 'DefinedRegion', 'addressCountry' => 'ZA'],
        ],
    ], $keep);

    return '<script type="application/ld+json">'
        . json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . '</script>';
}

/**
 * Breadcrumbs as the search engines read them, so a result reads
 * "Momentum Auctions › Bakkies › 2022 Toyota Hilux" rather than a bare address.
 *
 * @param list<array{0: string, 1: string}> $trail [label, url] pairs, in order
 */
function breadcrumb_structured_data(array $trail): string
{
    $items = [];
    foreach (array_values($trail) as $i => [$label, $href]) {
        $items[] = [
            '@type'    => 'ListItem',
            'position' => $i + 1,
            'name'     => $label,
            'item'     => absolute_link($href),
        ];
    }
    return '<script type="application/ld+json">' . json_encode([
        '@context'        => 'https://schema.org',
        '@type'           => 'BreadcrumbList',
        'itemListElement' => $items,
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . '</script>';
}

/**
 * Can this lot still be bought outright, and at what price? Any lot that has taken no
 * bids can be, whether bidding has opened yet or not; so can one that closed without
 * meeting its reserve.
 *
 * @return array{can: bool, price: float, reason: string}
 */
function pre_auction_offer(array $v): array
{
    $state = auction_state($v);
    $opening = (float) ($v['starting_bid'] ?? 0);
    $highest = (float) ($v['current_bid'] ?? 0);
    $bids = (int) ($v['bid_count'] ?? 0);

    if ($opening <= 0 || in_array($state, ['sold', 'withdrawn'], true)) {
        return ['can' => false, 'price' => 0.0, 'reason' => ''];
    }
    // The office chose "keep closed" for this lot on Auction events: no Cash Deal.
    if ($state === 'ended' && isset($v['relist_after_event_id']) && (int) $v['relist_after_event_id'] === 0) {
        return ['can' => false, 'price' => 0.0, 'reason' => ''];
    }
    if ($bids === 0) {
        return [
            'can'    => true,
            'price'  => $opening,
            'reason' => in_array($state, ['upcoming', 'coming_soon'], true) ? 'before' : ($state === 'ended' ? 'unsold' : 'nobids'),
        ];
    }
    if ($state === 'ended') {
        // A lot that ended on bids which did meet the reserve ended for the other reason:
        // nobody whose registration is paid bid that high, so the hammer could not fall.
        $reserve = $v['reserve_price'] !== null ? (float) $v['reserve_price'] : null;
        $metReserve = $reserve === null || $highest >= $reserve;
        return ['can' => true, 'price' => max($highest, $opening), 'reason' => $metReserve ? 'unverified' : 'reserve'];
    }
    return ['can' => false, 'price' => 0.0, 'reason' => ''];
}

// ── WhatsApp ──────────────────────────────────────────────────

/** The WhatsApp number in international form (27…): Admin → Marketing, else COMPANY_WHATSAPP. */
function whatsapp_number(): string
{
    $saved = has_tables('settings') ? preg_replace('/\D+/', '', setting('marketing_whatsapp')) : '';
    if (preg_match('/^0\d{9}$/', $saved)) {
        $saved = '27' . substr($saved, 1);   // 065 731 9482 → 27657319482
    }
    return strlen($saved) >= 10 ? $saved : preg_replace('/\D+/', '', COMPANY_WHATSAPP);
}

/** A wa.me link, optionally with the first message already typed. */
function whatsapp_url(string $message = ''): string
{
    $number = whatsapp_number();
    return 'https://wa.me/' . $number . ($message !== '' ? '?text=' . rawurlencode($message) : '');
}

// ── Testimonials ──────────────────────────────────────────────

/**
 * @param  string $status 'published', 'pending', 'hidden' or 'all'
 * @return list<array<string, mixed>>
 */
function testimonials(int $limit = 0, string $status = 'published'): array
{
    if (!has_tables('testimonials')) {
        return [];
    }
    $sql = 'SELECT t.*, v.slug AS vehicle_slug FROM testimonials t LEFT JOIN vehicles v ON v.id = t.vehicle_id';
    if ($status !== 'all') {
        $sql .= ' WHERE t.status = ' . db()->quote($status);
    }
    $sql .= ' ORDER BY t.featured DESC, t.sort_order ASC, COALESCE(t.published_at, t.created_at) DESC';
    if ($limit > 0) {
        $sql .= ' LIMIT ' . $limit;
    }
    return db()->query($sql)->fetchAll();
}

function create_testimonial(array $data, ?int $vehicleId = null, string $status = 'pending'): int
{
    $clip = static fn(?string $value, int $length): ?string =>
        ($value === null || trim($value) === '') ? null : mb_substr(trim($value), 0, $length);
    db()->prepare('INSERT INTO testimonials (user_id, vehicle_id, name, location, bought, rating, quote, status, published_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([
        user_id(),
        $vehicleId,
        $clip($data['name'] ?? '', 120) ?? 'Anonymous',
        $clip($data['location'] ?? null, 120),
        $clip($data['bought'] ?? null, 150),
        max(1, min(5, (int) ($data['rating'] ?? 5))),
        mb_substr(trim((string) ($data['quote'] ?? '')), 0, 2000),
        $status,
        $status === 'published' ? date('Y-m-d H:i:s') : null,
    ]);
    return (int) db()->lastInsertId();
}

function testimonials_pending(): int
{
    return has_tables('testimonials')
        ? (int) db()->query("SELECT COUNT(*) FROM testimonials WHERE status = 'pending'")->fetchColumn()
        : 0;
}

/** Stars for a rating, as text for screen readers plus icons. */
function rating_stars(int $rating): string
{
    $rating = max(1, min(5, $rating));
    $out = '<span class="stars" role="img" aria-label="' . $rating . ' out of 5">';
    for ($i = 1; $i <= 5; $i++) {
        $out .= '<i class="fa-' . ($i <= $rating ? 'solid' : 'regular') . ' fa-star"></i>';
    }
    return $out . '</span>';
}

/** A review's photo (e.g. the SOLD poster), opening full size in a new tab. Empty when it has none. */
function review_photo(array $review): string
{
    if (empty($review['photo'])) {
        return '';
    }
    $src = e(media($review['photo']));
    $alt = e(trim(($review['bought'] ?: 'Vehicle') . ' bought by ' . $review['name']));
    return '<a class="review-photo" href="' . $src . '" target="_blank" rel="noopener">'
        . '<img src="' . $src . '" alt="' . $alt . '" loading="lazy" width="1536" height="1024"></a>';
}

// ── Bidder registration ───────────────────────────────────────

/** Can this account place bids? Admins always can; otherwise it depends on approval. */
function bidder_approved(?array $user = null): bool
{
    $user ??= current_user();
    if (!$user) {
        return false;
    }
    if (($user['role'] ?? '') === 'admin') {
        return true;
    }
    return !REQUIRE_BIDDER_APPROVAL || ($user['bidder_status'] ?? 'approved') === 'approved';
}

/**
 * Has this bidder's registration deposit come in?
 *
 * Anybody may register and bid — that is deliberate, it keeps the floor busy and lets a
 * buyer feel the lot out before they commit. But only a verified bidder's money is real
 * to us, so only their bids stand when the lot closes (see close_expired_auctions()).
 * The office sets this by approving the proof of payment, or with one button on
 * Bidders & staff for somebody who paid at the counter.
 */
function bidder_verified(?array $user = null): bool
{
    $user ??= current_user();
    if (!$user) {
        return false;
    }
    if (!has_column('users', 'deposit_paid_at')) {
        return true;   // before the database update, nothing is held back
    }
    return !empty($user['deposit_paid_at']) || ($user['bid_mode'] ?? '') === 'assisted';
}

/**
 * The highest bid on a lot from somebody whose registration is paid, or null.
 *
 * @return array{user_id: int, amount: float}|null
 */
function verified_high_bid(int $vehicleId): ?array
{
    if (!has_column('users', 'deposit_paid_at')) {
        return null;
    }
    // Bidders we bid for are vetted by the office, so their bids count like a paid-up bidder's.
    $assisted = has_column('users', 'bid_mode') ? " OR u.bid_mode = 'assisted'" : '';
    $stmt = db()->prepare('SELECT b.user_id, b.amount FROM bids b
        JOIN users u ON u.id = b.user_id
        WHERE b.vehicle_id = ? AND (u.deposit_paid_at IS NOT NULL' . $assisted . ') AND u.status = \'active\'
        ORDER BY b.amount DESC, b.id ASC LIMIT 1');
    $stmt->execute([$vehicleId]);
    $row = $stmt->fetch();
    return $row ? ['user_id' => (int) $row['user_id'], 'amount' => (float) $row['amount']] : null;
}

/** How many bidders the office still has to confirm payment for. */
function bidders_unverified(): int
{
    if (!has_column('users', 'deposit_paid_at')) {
        return 0;
    }
    return (int) db()->query("SELECT COUNT(*) FROM users
        WHERE role = 'bidder' AND status = 'active' AND deposit_paid_at IS NULL
          AND id IN (SELECT user_id FROM bids)")->fetchColumn();
}

/**
 * Records that the registration deposit is in, and issues the bidder number that goes
 * with it. Both happen at the same moment on purpose: the number is what the buyer
 * quotes at the gate, and it means the money is with us.
 */
function mark_deposit_paid(int $userId, ?string $when = null): bool
{
    if (!has_column('users', 'deposit_paid_at')) {
        return false;
    }
    $pdo = db();
    $stmt = $pdo->prepare('UPDATE users SET deposit_paid_at = COALESCE(deposit_paid_at, ?),
            bidder_number = COALESCE(NULLIF(bidder_number, \'\'), ?),
            bidder_status = \'approved\', approved_at = COALESCE(approved_at, NOW())
        WHERE id = ?');
    $stmt->execute([$when ?? date('Y-m-d H:i:s'), bidder_number_for($userId), $userId]);
    return $stmt->rowCount() > 0;
}

function bidder_status_label(?string $status): string
{
    return match ($status) {
        'pending'  => 'Awaiting approval',
        'declined' => 'Not approved',
        default    => 'Approved to bid',
    };
}

// ── Banking details ───────────────────────────────────────────

/** @return array<string, string> label => value, only the ones that are filled in */
function bank_details(): array
{
    // Admin → Banking requests can set these; otherwise they come from .env.
    return array_filter([
        'Bank'           => setting('bank_name', BANK_NAME),
        'Account name'   => setting('bank_account_name', BANK_ACCOUNT_NAME),
        'Account number' => setting('bank_account_number', BANK_ACCOUNT_NUMBER),
        'Account type'   => setting('bank_account_type', BANK_ACCOUNT_TYPE),
        'Branch code'    => setting('bank_branch_code', BANK_BRANCH_CODE),
        'SWIFT / BIC'    => setting('bank_swift', BANK_SWIFT),
    ], static fn(string $value): bool => trim($value) !== '');
}

/**
 * What a new registration pays with before they have a bidder number: initial and surname,
 * as their bank shows it, so finance can match the deposit to the person — e.g. "J NAMBUYA REG".
 */
function registration_reference_for(array $user): string
{
    $initial = mb_strtoupper(mb_substr(trim((string) ($user['first_name'] ?? '')), 0, 1));
    $surname = mb_strtoupper(trim((string) ($user['last_name'] ?? '')));
    return mb_substr(trim($initial . ' ' . $surname) . ' REG', 0, 30);
}

/** The banking fields finance fills in: setting / form name => label. */
const BANK_FIELDS = [
    'bank_name'           => 'Bank',
    'bank_account_name'   => 'Account name',
    'bank_account_number' => 'Account number',
    'bank_account_type'   => 'Account type',
    'bank_branch_code'    => 'Branch code',
    'bank_swift'          => 'SWIFT / BIC',
];

/**
 * What a bidder was given for one request. Finance fills these in when approving it;
 * a request approved before that existed falls back to the saved defaults.
 *
 * @return array<string, string> label => value
 */
function bank_request_details(array $request): array
{
    $saved = json_decode((string) ($request['details'] ?? ''), true);
    if (!is_array($saved)) {
        return bank_details();
    }
    $details = [];
    foreach (BANK_FIELDS as $key => $label) {
        if (trim((string) ($saved[$key] ?? '')) !== '') {
            $details[$label] = (string) $saved[$key];
        }
    }
    return $details;
}

function latest_bank_request(int $userId): ?array
{
    if (!has_tables('bank_requests')) {
        return null;
    }
    $stmt = db()->prepare('SELECT * FROM bank_requests WHERE user_id = ? ORDER BY id DESC LIMIT 1');
    $stmt->execute([$userId]);
    return $stmt->fetch() ?: null;
}

function create_bank_request(int $userId, ?int $vehicleId, string $reason): int
{
    db()->prepare('INSERT INTO bank_requests (user_id, vehicle_id, reason) VALUES (?, ?, ?)')
        ->execute([$userId, $vehicleId, mb_substr(trim($reason), 0, 190) ?: null]);
    $id = (int) db()->lastInsertId();
    $user = db()->prepare('SELECT * FROM users WHERE id = ?');
    $user->execute([$userId]);
    if ($bidder = $user->fetch()) {
        mail_after_response(static fn() => mail_bank_request_admin($bidder, trim($reason)));
    }
    return $id;
}

function bank_requests_pending(): int
{
    return has_tables('bank_requests')
        ? (int) db()->query("SELECT COUNT(*) FROM bank_requests WHERE status = 'pending'")->fetchColumn()
        : 0;
}

// ── Is the database up to date? ───────────────────────────────

/** True once every table named exists. Used to stay friendly before the database update is run. */
function has_tables(string ...$tables): bool
{
    static $known = [];
    foreach ($tables as $table) {
        if (!isset($known[$table])) {
            try {
                $stmt = db()->prepare('SELECT 1 FROM information_schema.TABLES
                    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
                $stmt->execute([$table]);
                $known[$table] = (bool) $stmt->fetchColumn();
            } catch (PDOException) {
                $known[$table] = false;
            }
        }
        if (!$known[$table]) {
            return false;
        }
    }
    return true;
}

function has_column(string $table, string $column): bool
{
    static $known = [];
    $key = $table . '.' . $column;
    if (!isset($known[$key])) {
        try {
            $stmt = db()->prepare('SELECT 1 FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
            $stmt->execute([$table, $column]);
            $known[$key] = (bool) $stmt->fetchColumn();
        } catch (PDOException) {
            $known[$key] = false;
        }
    }
    return $known[$key];
}

/** Shown on an admin page whose table has not been created yet. */
function database_update_notice(string $what): string
{
    return '<div class="admin-card" style="border-left:4px solid var(--live)"><h2>' . e($what)
        . ' needs a database update</h2><p class="mb-0">Open <a href="' . url('admin/system.php')
        . '"><strong>System check</strong></a> and press <strong>Run database update</strong>, then come back here.</p></div>';
}

// ── Settings (admin-editable, kept in the database) ──────────

/** @return array<string, string> */
function settings_all(bool $reload = false): array
{
    static $cache = null;
    if ($cache === null || $reload) {
        $cache = [];
        try {
            foreach (db()->query('SELECT name, value FROM settings') as $row) {
                $cache[(string) $row['name']] = (string) $row['value'];
            }
        } catch (PDOException) {
            $cache = [];   // the table has not been created yet
        }
    }
    return $cache;
}

function setting(string $name, string $default = ''): string
{
    $value = settings_all()[$name] ?? null;
    return ($value === null || $value === '') ? $default : $value;
}

function set_setting(string $name, string $value): void
{
    try {
        db()->prepare('INSERT INTO settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)')
            ->execute([$name, $value]);
        settings_all(true);
    } catch (PDOException $e) {
        // The settings table arrives with the database update; until then, nothing to save.
        error_log('Could not save the setting ' . $name . ': ' . $e->getMessage());
    }
}

// ── Marketing: analytics, ad pixels and search console ───────

/**
 * The tracking IDs set on Admin → Marketing. Each one is checked against the shape the
 * service uses, so a typo can't put broken script on every page.
 *
 * @return array{ga4: string, pixel: string, google_verify: string, bing_verify: string}
 */
/**
 * The SADC member states we deliver to, by ISO code. Used for areaServed in the structured
 * data, so Google does not read the site as South Africa only.
 */
const SADC_COUNTRIES = [
    'ZA' => 'South Africa', 'NA' => 'Namibia', 'BW' => 'Botswana', 'ZW' => 'Zimbabwe', 'ZM' => 'Zambia',
    'MZ' => 'Mozambique', 'MW' => 'Malawi', 'SZ' => 'Eswatini', 'LS' => 'Lesotho', 'AO' => 'Angola',
    'TZ' => 'Tanzania', 'CD' => 'Democratic Republic of the Congo', 'MG' => 'Madagascar', 'MU' => 'Mauritius',
    'SC' => 'Seychelles', 'KM' => 'Comoros',
];

/** The countries on the registration form: SADC first, then anywhere else. */
const REGISTER_COUNTRIES = SADC_COUNTRIES + ['XX' => 'Another country'];

/** @return list<array{'@type': string, name: string, identifier: string}> */
function sadc_area_served(): array
{
    $countries = [];
    foreach (SADC_COUNTRIES as $code => $name) {
        $countries[] = ['@type' => 'Country', 'name' => $name, 'identifier' => $code];
    }
    return $countries;
}

/** The address the public site is meant to be found under. */
const PRODUCTION_HOST = 'momentumauctions.co.za';

/**
 * Should search engines be told to stay away?
 *
 * Admin → Marketing & tracking decides once it has been saved. Until then the live domain
 * is always indexable — the server's .env shipped with SITE_NOINDEX=1 from testing, which
 * kept the whole site out of Google — and any other copy (a test subdomain, localhost)
 * follows SITE_NOINDEX.
 */
function site_noindex(): bool
{
    $choice = setting('site_indexing');
    if ($choice !== '') {
        return $choice !== '1';
    }
    $host = strtolower(preg_replace('/^www\./i', '', (string) ($_SERVER['HTTP_HOST'] ?? '')) ?? '');
    return $host === PRODUCTION_HOST ? false : SITE_NOINDEX;
}

function marketing_settings(): array
{
    $ga4 = strtoupper(trim(setting('marketing_ga4')));
    $pixel = trim(setting('marketing_meta_pixel'));
    $tiktok = strtoupper(trim(setting('marketing_tiktok_pixel')));
    return [
        'ga4'           => preg_match('/^G-[A-Z0-9]{4,16}$/', $ga4) ? $ga4 : '',
        'pixel'         => preg_match('/^\d{8,20}$/', $pixel) ? $pixel : '',
        'google_verify' => preg_replace('/[^A-Za-z0-9_\-]/', '', setting('marketing_google_verify')),
        'bing_verify'   => preg_replace('/[^A-Za-z0-9_\-]/', '', setting('marketing_bing_verify')),
        'tiktok'        => preg_match('/^[A-Z0-9]{15,30}$/', $tiktok) ? $tiktok : '',
        'fb_domain'     => preg_replace('/[^A-Za-z0-9]/', '', setting('marketing_fb_domain')),
    ];
}

/**
 * Queues a conversion (a sign-up, an enquiry) to be reported to Google Analytics and the
 * Meta Pixel on the next page the visitor sees — usually the one they are redirected to.
 */
function track_event(string $name, array $params = []): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }
    $_SESSION['track_events'][] = [$name, $params];
}

/** GA4 event names, and the standard Meta Pixel event each one is reported as. */
const TRACK_PIXEL_EVENTS = [
    'sign_up'       => 'CompleteRegistration',
    'generate_lead' => 'Lead',
    'place_bid'     => 'SubmitApplication',
    'view_item'     => 'ViewContent',
    'contact'       => 'Contact',
];

/** The same conversions under TikTok's standard event names. */
const TRACK_TIKTOK_EVENTS = [
    'sign_up'       => 'CompleteRegistration',
    'generate_lead' => 'SubmitForm',
    'place_bid'     => 'PlaceAnOrder',
    'view_item'     => 'ViewContent',
    'contact'       => 'Contact',
];

/** The verification tags, tracking scripts and any queued conversions, for the <head>. */
function marketing_head_tags(): string
{
    $m = marketing_settings();
    $html = '';
    if ($m['google_verify'] !== '') {
        $html .= '<meta name="google-site-verification" content="' . e($m['google_verify']) . '">' . "\n";
    }
    if ($m['bing_verify'] !== '') {
        $html .= '<meta name="msvalidate.01" content="' . e($m['bing_verify']) . '">' . "\n";
    }
    if ($m['fb_domain'] !== '') {
        $html .= '<meta name="facebook-domain-verification" content="' . e($m['fb_domain']) . '">' . "\n";
    }

    $events = [];
    if (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['track_events'])) {
        $events = $_SESSION['track_events'];
        unset($_SESSION['track_events']);
    }

    $script = '';
    if ($m['ga4'] !== '') {
        $html .= '<script async src="https://www.googletagmanager.com/gtag/js?id=' . e($m['ga4']) . '"></script>' . "\n";
        $script .= 'window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments);}'
            . 'gtag("js",new Date());gtag("config",' . json_encode($m['ga4']) . ');';
    }
    if ($m['pixel'] !== '') {
        $script .= '!function(f,b,e,v,n,t,s){if(f.fbq)return;n=f.fbq=function(){n.callMethod?'
            . 'n.callMethod.apply(n,arguments):n.queue.push(arguments)};if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;'
            . 'n.version="2.0";n.queue=[];t=b.createElement(e);t.async=!0;t.src=v;s=b.getElementsByTagName(e)[0];'
            . 's.parentNode.insertBefore(t,s)}(window,document,"script","https://connect.facebook.net/en_US/fbevents.js");'
            . 'fbq("init",' . json_encode($m['pixel']) . ');fbq("track","PageView");';
    }
    if ($m['tiktok'] !== '') {
        $script .= '!function(w,d,t){w.TiktokAnalyticsObject=t;var ttq=w[t]=w[t]||[];ttq.methods=["page","track","identify","instances","debug","on","off","once","ready","alias","group","enableCookie","disableCookie","holdConsent","revokeConsent","grantConsent"];ttq.setAndDefer=function(t,e){t[e]=function(){t.push([e].concat(Array.prototype.slice.call(arguments,0)))}};for(var i=0;i<ttq.methods.length;i++)ttq.setAndDefer(ttq,ttq.methods[i]);ttq.instance=function(t){for(var e=ttq._i[t]||[],n=0;n<ttq.methods.length;n++)ttq.setAndDefer(e,ttq.methods[n]);return e};ttq.load=function(e,n){var r="https://analytics.tiktok.com/i18n/pixel/events.js";ttq._i=ttq._i||{},ttq._i[e]=[],ttq._i[e]._u=r,ttq._t=ttq._t||{},ttq._t[e]=+new Date,ttq._o=ttq._o||{},ttq._o[e]=n||{};n=d.createElement("script");n.type="text/javascript",n.async=!0,n.src=r+"?sdkid="+e+"&lib="+t;e=d.getElementsByTagName("script")[0];e.parentNode.insertBefore(n,e)};'
            . 'ttq.load(' . json_encode($m['tiktok']) . ');ttq.page();}(window,document,"ttq");';
    }
    if ($script === '') {
        return $html . '<script>window.momentumTrack=function(){};</script>' . "\n";
    }
    // One function the page can call for any conversion; it reports to whichever is set up.
    $script .= 'window.momentumTrack=function(name,params){params=params||{};'
        . 'if(window.gtag)gtag("event",name,params);'
        . 'var px=' . json_encode(TRACK_PIXEL_EVENTS) . ';if(window.fbq&&px[name])fbq("track",px[name],params);'
        . 'var tt=' . json_encode(TRACK_TIKTOK_EVENTS) . ';if(window.ttq&&tt[name])ttq.track(tt[name],params);};';
    foreach ($events as [$name, $params]) {
        $script .= 'momentumTrack(' . json_encode((string) $name) . ',' . json_encode((object) $params) . ');';
    }
    return $html . '<script>' . $script . '</script>' . "\n";
}

/**
 * The business itself, for Google: name, address, phone, hours and logo, so the site can
 * show up properly in local search and on Maps. Only facts from the config go in.
 */
function organization_schema(): string
{
    $day = ucfirst(strtolower(VIEWING_DAY));
    $hours = preg_split('/\s*[–-]\s*/u', VIEWING_HOURS);
    $schema = [
        '@context'  => 'https://schema.org',
        '@type'     => 'AutoDealer',
        'name'      => SITE_NAME,
        'legalName' => COMPANY_LEGAL_NAME,
        'taxID'     => COMPANY_TAX_NO,
        'identifier' => ['@type' => 'PropertyValue', 'propertyID' => 'CIPC registration number', 'value' => COMPANY_REG_NO],
        'url'       => absolute_url(),
        'logo'      => absolute_link(asset('img/momentum-logo.png')),
        'image'     => absolute_link(asset('img/hero-trucks-dark.jpg')),
        'telephone' => COMPANY_PHONE_INTL,
        'email'     => company_email(),
        'address'   => [
            '@type'           => 'PostalAddress',
            'streetAddress'   => COMPANY_ADDRESS,
            'addressRegion'   => 'Gauteng',
            'addressCountry'  => 'ZA',
        ],
        'areaServed' => sadc_area_served(),
        'description' => 'Online vehicle auctions. Free delivery anywhere in South Africa, and delivery to every other SADC country at a quoted cost.',
        'sameAs'     => array_values(array_filter([COMPANY_FACEBOOK])),
    ];
    if (count($hours) === 2) {
        $schema['openingHoursSpecification'] = [[
            '@type'     => 'OpeningHoursSpecification',
            'dayOfWeek' => 'https://schema.org/' . $day,
            'opens'     => $hours[0],
            'closes'    => $hours[1],
        ]];
    }
    $site = [
        '@context'        => 'https://schema.org',
        '@type'           => 'WebSite',
        'name'            => SITE_NAME,
        'url'             => absolute_url(),
        'potentialAction' => [
            '@type'       => 'SearchAction',
            'target'      => absolute_url('inventory.php') . '?q={search_term_string}',
            'query-input' => 'required name=search_term_string',
        ],
    ];
    $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
    return '<script type="application/ld+json">' . json_encode($schema, $flags) . '</script>' . "\n"
        . '<script type="application/ld+json">' . json_encode($site, $flags) . '</script>';
}

// Loaded here rather than from config.php, which is not in git and so never reaches the server.
require_once __DIR__ . '/social.php';
require_once __DIR__ . '/social-tiktok.php';
require_once __DIR__ . '/social-youtube.php';
require_once __DIR__ . '/social-ai.php';
require_once __DIR__ . '/stock-assist.php';
require_once __DIR__ . '/vehicle-writer.php';
require_once __DIR__ . '/careers.php';
require_once __DIR__ . '/meta-audience.php';
require_once __DIR__ . '/seo-pages.php';
require_once __DIR__ . '/weekly-results.php';
require_once __DIR__ . '/finance-quotation.php';
require_once __DIR__ . '/bidder-guide.php';
require_once __DIR__ . '/buy-now.php';
require_once __DIR__ . '/vin.php';
require_once __DIR__ . '/invoice-followup.php';
require_once __DIR__ . '/invoice-transfer.php';
require_once __DIR__ . '/client-desk.php';
require_once __DIR__ . '/win-confirm.php';
require_once __DIR__ . '/client-applications.php';
require_once __DIR__ . '/social-growth.php';
require_once __DIR__ . '/articles.php';
require_once __DIR__ . '/social-reels.php';
require_once __DIR__ . '/social-encode.php';
require_once __DIR__ . '/social-promos.php';
require_once __DIR__ . '/price-check.php';
require_once __DIR__ . '/dealer-stock.php';
require_once __DIR__ . '/google-reviews.php';
require_once __DIR__ . '/auction-terms.php';
require_once __DIR__ . '/buyer-messages.php';
require_once __DIR__ . '/delivery.php';
require_once __DIR__ . '/currency.php';
require_once __DIR__ . '/referrals.php';
require_once __DIR__ . '/leads.php';
require_once __DIR__ . '/auction-autopilot.php';
require_once __DIR__ . '/company.php';
require_once __DIR__ . '/max-bids.php';
require_once __DIR__ . '/today.php';
require_once __DIR__ . '/growth.php';
require_once __DIR__ . '/dealer-names.php';
require_once __DIR__ . '/vehicle-cleanup.php';
require_once __DIR__ . '/google-login.php';
require_once __DIR__ . '/jobs.php';
require_once __DIR__ . '/lead-sources.php';
require_once __DIR__ . '/appointments.php';
require_once __DIR__ . '/buynow-review.php';
require_once __DIR__ . '/admin-tools.php';
require_once __DIR__ . '/sales-assistant.php';
// Loaded by newer config.php files; required here too so an older config.php still works.
require_once __DIR__ . '/imagekit.php';
require_once __DIR__ . '/alerts.php';
require_once __DIR__ . '/finance.php';

if (PHP_SAPI !== 'cli') {
    set_exception_handler('handle_uncaught_exception');
    referral_capture();   // Bring a buyer: remember ?ref= for 30 days
    lead_source_capture();   // where this visitor came from (Admin → Lead sources)
}
