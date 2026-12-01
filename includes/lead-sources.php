<?php
/**
 * Where our leads come from. On a visitor's first page the site notes where they came from
 * (a tagged link, a Bring a buyer link, or the site that sent them: Google, Facebook, TikTok…)
 * and keeps it for 90 days. Every enquiry, registration, finance application and Pre-Auction request
 * then carries it (details['source']), and Admin → Settings & reports → Lead sources counts them.
 *
 * Only a label is kept (no address, no tracking id): "Google", "Facebook", "Direct".
 */
declare(strict_types=1);

const LEAD_SOURCE_COOKIE = 'bc_src';
const LEAD_SOURCE_DAYS = 90;

/** Sites we recognise, matched on the referring host or a utm_source value. */
const LEAD_SOURCE_NAMES = [
    'google'    => 'Google',
    'bing'      => 'Bing',
    'yahoo'     => 'Yahoo',
    'facebook'  => 'Facebook',
    'fb'        => 'Facebook',
    'instagram' => 'Instagram',
    'ig'        => 'Instagram',
    'tiktok'    => 'TikTok',
    'youtube'   => 'YouTube',
    'whatsapp'  => 'WhatsApp',
    'wa.me'     => 'WhatsApp',
    'linkedin'  => 'LinkedIn',
    'gumtree'   => 'Gumtree',
    'twitter'   => 'X (Twitter)',
    't.co'      => 'X (Twitter)',
    'x.com'     => 'X (Twitter)',
    'newsletter' => 'Newsletter',
    'email'     => 'Email',
    'chatgpt'   => 'ChatGPT',
];

/** Turns a host or utm_source into a label: 'm.facebook.com' → 'Facebook'. Unknown sites keep their name. */
function lead_source_label(string $raw): string
{
    $raw = strtolower(trim($raw));
    if ($raw === '') {
        return '';
    }
    foreach (LEAD_SOURCE_NAMES as $needle => $label) {
        if ($raw === $needle || str_contains($raw, $needle . '.') || str_contains($raw, '.' . $needle) || str_starts_with($raw, $needle)) {
            return $label;
        }
    }
    $raw = preg_replace('~^(www|m|l|lm|mobile)\.~', '', $raw);
    return mb_substr(ucfirst((string) preg_replace('~[^a-z0-9.\- ]~', '', $raw)), 0, 40);
}

/** Notes where this visitor came from. Called on every request (functions.php); first real source wins. */
function lead_source_capture(): void
{
    if (PHP_SAPI === 'cli' || headers_sent() || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        return;
    }
    $now = (string) ($_COOKIE[LEAD_SOURCE_COOKIE] ?? '');
    $source = '';
    if (!empty($_GET['utm_source'])) {
        $source = lead_source_label((string) $_GET['utm_source']);
    } elseif (!empty($_GET['ref']) && preg_match('/^[A-Za-z0-9]{5,12}$/', (string) $_GET['ref'])) {
        $source = 'Bring a buyer';
    } elseif (!empty($_GET['gclid'])) {
        $source = 'Google';
    } elseif (!empty($_GET['fbclid'])) {
        $source = 'Facebook';
    } else {
        $host = strtolower((string) parse_url((string) ($_SERVER['HTTP_REFERER'] ?? ''), PHP_URL_HOST));
        $own = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
        if ($host !== '' && $host !== $own && !str_ends_with($host, '.' . $own) && !str_ends_with($own, '.' . $host)) {
            $source = lead_source_label($host);
        } elseif ($host === '' && $now === '') {
            $source = 'Direct';   // typed the address, a bookmark, or an app that hides where it came from
        }
    }
    // Keep the first real source: only 'Direct' (or nothing) gives way to a named one.
    if ($source === '' || ($now !== '' && ($now !== 'Direct' || $source === 'Direct'))) {
        return;
    }
    setcookie(LEAD_SOURCE_COOKIE, $source, ['expires' => time() + LEAD_SOURCE_DAYS * 86400, 'path' => '/',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off', 'httponly' => true, 'samesite' => 'Lax']);
    $_COOKIE[LEAD_SOURCE_COOKIE] = $source;
}

/** Where this visitor came from, '' when not known. */
function lead_source(): string
{
    return mb_substr(trim(strip_tags((string) ($_COOKIE[LEAD_SOURCE_COOKIE] ?? ''))), 0, 40);
}

/**
 * Counts leads by where they came from, for the report.
 * @return array{rows: array<string, array<string, int>>, totals: array<string, int>, all: int, kinds: array<string, string>}
 */
function lead_source_report(int $days): array
{
    $kinds = ['bidder' => 'Registrations', 'finance' => 'Finance', 'buy_now' => 'Pre-Auction', 'contact' => 'Questions', 'sell' => 'Sell to us'];
    $stmt = db()->prepare('SELECT type, details FROM enquiries WHERE created_at >= NOW() - INTERVAL ' . max(1, $days) . ' DAY ORDER BY id DESC LIMIT 20000');
    $stmt->execute();
    $rows = [];
    $totals = array_fill_keys(array_keys($kinds), 0);
    $all = 0;
    foreach ($stmt->fetchAll() as $r) {
        $d = json_decode((string) $r['details'], true) ?: [];
        $src = (string) ($d['source'] ?? '');
        if ($src === '') {
            $src = !empty($d['ref']) ? 'Bring a buyer' : 'Not recorded';
        }
        $type = (string) $r['type'];
        if ($type === 'offer' || !empty($d['bn'])) {
            $type = 'buy_now';
        }
        $type = isset($kinds[$type]) ? $type : 'contact';
        $rows[$src] ??= array_fill_keys(array_keys($kinds), 0) + ['total' => 0];
        $rows[$src][$type]++;
        $rows[$src]['total']++;
        $totals[$type]++;
        $all++;
    }
    uasort($rows, static fn($a, $b) => $b['total'] <=> $a['total']);
    // "Not recorded" (leads from before tracking started) always goes last.
    if (isset($rows['Not recorded'])) {
        $nr = $rows['Not recorded'];
        unset($rows['Not recorded']);
        $rows['Not recorded'] = $nr;
    }
    return ['rows' => $rows, 'totals' => $totals, 'all' => $all, 'kinds' => $kinds];
}
