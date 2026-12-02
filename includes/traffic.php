<?php
/**
 * Admin → Traffic: counts visits to the public pages, privately.
 * No names and no IP addresses are kept: each visit stores the page, where the visitor came
 * from (Google, Facebook, WhatsApp, …), the kind of device, and a one-way daily fingerprint so
 * a person counts once a day. Bots, admins and the admin pages are not counted.
 */
declare(strict_types=1);

const TRAFFIC_BOTS = '~bot|crawl|spider|slurp|facebookexternalhit|whatsapp/|preview|curl|wget|python|headless|lighthouse|monitor|uptime~i';

/** Logs this page view. Called from the public header; never throws. */
function traffic_log(?array $vehicle = null): void
{
    try {
        if (PHP_SAPI === 'cli' || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET' || is_admin()) {
            return;
        }
        $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
        if ($ua === '' || preg_match(TRAFFIC_BOTS, $ua) || !has_tables('page_views')) {
            return;
        }
        $path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
        $path = substr(BASE_PATH !== '' && str_starts_with($path, BASE_PATH) ? substr($path, strlen(BASE_PATH)) : $path, 0, 190) ?: '/';
        if ($path === '/index.php') {
            $path = '/';
        }
        $ref = (string) ($_SERVER['HTTP_REFERER'] ?? '');
        $refHost = strtolower((string) parse_url($ref, PHP_URL_HOST));
        $ownHost = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
        $utm = strtolower(trim((string) ($_GET['utm_source'] ?? '')));
        $source = $utm !== '' ? substr(preg_replace('~[^a-z0-9_.-]~', '', $utm), 0, 40) : traffic_source($refHost, $ownHost);
        if ($refHost === $ownHost) {
            $refHost = '';
        }
        $device = preg_match('~ipad|tablet~i', $ua) ? 'tablet' : (preg_match('~mobi|android|iphone~i', $ua) ? 'phone' : 'desktop');
        $visitor = substr(hash('sha256', date('Y-m-d') . '|' . ($_SERVER['REMOTE_ADDR'] ?? '') . '|' . $ua . '|' . DB_NAME), 0, 16);
        db()->prepare('INSERT INTO page_views (viewed_on, viewed_at, path, vehicle_id, source, ref_host, device, visitor) VALUES (CURDATE(), NOW(), ?, ?, ?, ?, ?, ?)')
            ->execute([$path, $vehicle['id'] ?? null, $source, $refHost !== '' ? substr($refHost, 0, 120) : null, $device, $visitor]);
        if (random_int(1, 500) === 1) {   // now and then, forget visits older than 400 days
            db()->exec('DELETE FROM page_views WHERE viewed_on < CURDATE() - INTERVAL 400 DAY');
        }
    } catch (Throwable) {
        // Counting visits must never break a page.
    }
}

/** Where a visit came from, from the referring site. */
function traffic_source(string $refHost, string $ownHost): string
{
    if ($refHost === '' || $refHost === $ownHost) {
        return $refHost === $ownHost && $refHost !== '' ? 'internal' : 'direct';
    }
    foreach ([
        'google' => '~(^|\.)google\.~', 'bing' => '~bing\.com$~', 'facebook' => '~(facebook\.com|fb\.me|fb\.com)$~',
        'instagram' => '~instagram\.com$~', 'tiktok' => '~tiktok\.com$~', 'whatsapp' => '~(whatsapp\.com|wa\.me)$~',
        'youtube' => '~youtube\.com$~', 'x / twitter' => '~(twitter\.com|t\.co|x\.com)$~', 'linkedin' => '~linkedin\.com$~',
    ] as $name => $pattern) {
        if (preg_match($pattern, $refHost)) {
            return $name;
        }
    }
    return 'other site';
}
