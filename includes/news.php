<?php
/**
 * Automotive news, pulled from the publishers' own RSS feeds.
 *
 * Only the headline, a short excerpt, the publication date and the article's own
 * preview image are stored — never the article body. Every card links straight back to
 * the publisher, who is credited by name.
 *
 * Images come, in order of preference, from:
 *   1. the feed's own media:content / media:thumbnail / enclosure
 *   2. the first image inside the feed's content
 *   3. the article's og:image — the preview tag publishers publish for exactly this
 *   4. the site's placeholder
 *
 * Refreshing happens by itself: the first page view after the interval has passed kicks
 * off a fetch, after the page has been sent to the visitor where the server allows it.
 * Admin → Auto news has a Refresh now button, and scripts/fetch_news.php can be put on
 * a cron job instead.
 */
declare(strict_types=1);

/** Feeds used until an admin changes them. All three publish an official public RSS feed. */
const NEWS_DEFAULT_FEEDS = [
    'https://citizen.co.za/motoring/feed/',
    'https://www.topauto.co.za/feed/',
    'https://www.carmag.co.za/feed/',
];

const NEWS_AGENT = 'Mozilla/5.0 (compatible; MomentumAuctionsNews/1.0; +https://momentumauctions.co.za)';
const NEWS_KEEP = 150;          // articles kept in the database
const NEWS_IMAGE_LOOKUPS = 12;  // og:image lookups per web refresh, so a run stays quick
const NEWS_IMAGE_LOOKUPS_CLI = 60;  // nobody is waiting on the command line

function news_enabled(): bool
{
    return setting('news_enabled', '1') === '1';
}

/** @return list<string> */
function news_feeds(): array
{
    $raw = trim(setting('news_feeds', ''));
    if ($raw === '') {
        return NEWS_DEFAULT_FEEDS;
    }
    $feeds = [];
    foreach (preg_split('/[\r\n]+/', $raw) ?: [] as $line) {
        $line = trim($line);
        if ($line !== '' && filter_var($line, FILTER_VALIDATE_URL)) {
            $feeds[] = $line;
        }
    }
    return $feeds ?: NEWS_DEFAULT_FEEDS;
}

function news_interval_minutes(): int
{
    return max(15, (int) setting('news_interval', '180'));
}

function news_home_count(): int
{
    return max(0, min(12, (int) setting('news_home_count', '3')));
}

function news_page_count(): int
{
    return max(3, min(60, (int) setting('news_page_count', '12')));
}

function news_last_refresh(): int
{
    return (int) setting('news_last_refresh', '0');
}

function news_due(): bool
{
    return time() - news_last_refresh() > news_interval_minutes() * 60;
}

/** @return list<array<string, mixed>> */
function news_latest(int $limit = 0, int $offset = 0): array
{
    $sql = "SELECT * FROM news_articles WHERE status = 'visible'
            ORDER BY COALESCE(published_at, fetched_at) DESC, id DESC";
    if ($limit > 0) {
        $sql .= ' LIMIT ' . $limit . ' OFFSET ' . max(0, $offset);
    }
    try {
        return db()->query($sql)->fetchAll();
    } catch (PDOException) {
        return [];   // the table has not been created yet
    }
}

function news_count(string $status = 'visible'): int
{
    try {
        $sql = 'SELECT COUNT(*) FROM news_articles' . ($status === 'all' ? '' : " WHERE status = '" . $status . "'");
        return (int) db()->query($sql)->fetchColumn();
    } catch (PDOException) {
        return 0;
    }
}

/** A usable image for a card, falling back to the site placeholder. */
function news_image(?string $url): string
{
    $url = trim((string) $url);
    return preg_match('~^https?://~i', $url) ? $url : asset('img/news-placeholder.svg');
}

/**
 * Kicks off a refresh if one is due. Called from the pages that show news; it claims the
 * slot first so that two visitors at once do not both fetch.
 */
function news_maybe_refresh(): void
{
    if (!news_enabled() || !has_tables('settings', 'news_articles') || !news_due() || PHP_SAPI === 'cli') {
        return;
    }
    set_setting('news_last_refresh', (string) time());
    register_shutdown_function(static function (): void {
        if (function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request();   // the visitor already has the page
        }
        @ignore_user_abort(true);
        @set_time_limit(120);
        try {
            news_refresh();
        } catch (Throwable $e) {
            error_log('News refresh failed: ' . $e->getMessage());
        }
    });
}

/**
 * Reads every feed and stores what is new.
 *
 * @return array{feeds: int, found: int, added: int, updated: int, images: int, errors: list<string>}
 */
function news_refresh(): array
{
    $stats = ['feeds' => 0, 'found' => 0, 'added' => 0, 'updated' => 0, 'images' => 0, 'errors' => []];
    if (!has_tables('settings', 'news_articles')) {
        $stats['errors'][] = 'The database update has not been run yet (Admin → System check).';
        return $stats;
    }
    $pdo = db();

    $insert = $pdo->prepare('INSERT INTO news_articles (source, source_url, url, url_hash, title, excerpt, image_url, published_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    $touch = $pdo->prepare('UPDATE news_articles SET title = ?, excerpt = ?, published_at = COALESCE(published_at, ?),
        image_url = COALESCE(image_url, ?) WHERE url_hash = ?');
    $exists = $pdo->prepare('SELECT id, image_url FROM news_articles WHERE url_hash = ?');

    $needImages = [];
    foreach (news_feeds() as $feedUrl) {
        $body = news_fetch($feedUrl);
        if ($body === null) {
            $stats['errors'][] = 'Could not read ' . $feedUrl;
            continue;
        }
        $parsed = news_parse($body, $feedUrl);
        if ($parsed === null) {
            $stats['errors'][] = 'Not a readable feed: ' . $feedUrl;
            continue;
        }
        $stats['feeds']++;
        foreach ($parsed['items'] as $item) {
            $stats['found']++;
            $hash = md5($item['url']);
            $exists->execute([$hash]);
            $known = $exists->fetch();
            if ($known) {
                $touch->execute([$item['title'], $item['excerpt'], $item['published_at'], $item['image'], $hash]);
                $stats['updated']++;
                if (empty($known['image_url']) && $item['image'] === null) {
                    $needImages[(int) $known['id']] = $item['url'];
                }
                continue;
            }
            $insert->execute([
                $parsed['source'], $feedUrl, $item['url'], $hash, $item['title'],
                $item['excerpt'], $item['image'], $item['published_at'],
            ]);
            $stats['added']++;
            if ($item['image'] === null) {
                $needImages[(int) $pdo->lastInsertId()] = $item['url'];
            }
        }
    }

    // Articles whose feed carried no picture: ask the article page for its own preview image.
    $setImage = $pdo->prepare('UPDATE news_articles SET image_url = ? WHERE id = ?');
    $budget = PHP_SAPI === 'cli' ? NEWS_IMAGE_LOOKUPS_CLI : NEWS_IMAGE_LOOKUPS;
    foreach (array_slice($needImages, 0, $budget, true) as $id => $articleUrl) {
        $image = news_preview_image($articleUrl);
        if ($image !== null) {
            $setImage->execute([$image, $id]);
            $stats['images']++;
        }
    }

    // Keep the table tidy.
    $pdo->exec('DELETE FROM news_articles WHERE id NOT IN (
        SELECT id FROM (SELECT id FROM news_articles ORDER BY COALESCE(published_at, fetched_at) DESC LIMIT ' . NEWS_KEEP . ') keep)');

    set_setting('news_last_refresh', (string) time());
    set_setting('news_last_result', json_encode([
        'at' => date('Y-m-d H:i:s'), 'added' => $stats['added'], 'found' => $stats['found'],
        'images' => $stats['images'], 'errors' => $stats['errors'],
    ], JSON_UNESCAPED_SLASHES));
    return $stats;
}

/** @return array{source: string, items: list<array<string, mixed>>}|null */
function news_parse(string $body, string $feedUrl): ?array
{
    $previous = libxml_use_internal_errors(true);
    $xml = simplexml_load_string($body, 'SimpleXMLElement', LIBXML_NOCDATA | LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    if ($xml === false) {
        return null;
    }

    $items = [];
    if (isset($xml->channel)) {                       // RSS 2.0
        $source = news_source_name((string) $xml->channel->title, $feedUrl);
        foreach ($xml->channel->item as $item) {
            $entry = news_item($item, (string) $item->link, (string) $item->pubDate, (string) $item->description);
            if ($entry !== null) {
                $items[] = $entry;
            }
        }
    } elseif (isset($xml->entry)) {                   // Atom
        $source = news_source_name((string) $xml->title, $feedUrl);
        foreach ($xml->entry as $item) {
            $link = '';
            foreach ($item->link as $candidate) {
                if ((string) $candidate['rel'] === 'alternate' || (string) $candidate['rel'] === '') {
                    $link = (string) $candidate['href'];
                    break;
                }
            }
            $date = (string) ($item->published ?: $item->updated);
            $entry = news_item($item, $link, $date, (string) ($item->summary ?: $item->content));
            if ($entry !== null) {
                $items[] = $entry;
            }
        }
    } else {
        return null;
    }

    return ['source' => (string) $source, 'items' => $items];
}

/** @return array<string, mixed>|null */
function news_item(SimpleXMLElement $item, string $link, string $date, string $description): ?array
{
    $link = trim($link);
    $title = news_clean((string) $item->title);
    if ($link === '' || $title === '' || !filter_var($link, FILTER_VALIDATE_URL)) {
        return null;
    }

    $namespaces = $item->getNameSpaces(true);
    $body = $description;
    if (isset($namespaces['content'])) {
        $encoded = (string) $item->children($namespaces['content'])->encoded;
        if ($encoded !== '') {
            $body = $encoded;
        }
    }

    $image = null;
    if (isset($namespaces['media'])) {
        foreach ($item->children($namespaces['media']) as $node) {
            $candidate = trim((string) $node['url']);
            $type = (string) $node['medium'] . (string) $node['type'];
            if ($candidate !== '' && ($type === '' || stripos($type, 'image') !== false)) {
                $image = $candidate;
                break;
            }
        }
    }
    if ($image === null && isset($item->enclosure) && stripos((string) $item->enclosure['type'], 'image') !== false) {
        $image = trim((string) $item->enclosure['url']);
    }
    if ($image === null && preg_match('~<img[^>]+src=["\']([^"\']+)~i', $body, $match)) {
        $image = html_entity_decode($match[1], ENT_QUOTES, 'UTF-8');
    }
    if ($image !== null && !preg_match('~^https?://~i', $image)) {
        $image = null;
    }

    $timestamp = $date !== '' ? strtotime($date) : false;

    return [
        'url'          => $link,
        'title'        => mb_substr($title, 0, 255),
        'excerpt'      => news_excerpt($description !== '' ? $description : $body),
        'image'        => $image !== null ? mb_substr($image, 0, 500) : null,
        'published_at' => $timestamp ? date('Y-m-d H:i:s', $timestamp) : null,
    ];
}

/** The article's own preview image (og:image), which is what link previews everywhere use. */
function news_preview_image(string $articleUrl): ?string
{
    $html = news_fetch($articleUrl, 120000);
    if ($html === null) {
        return null;
    }
    foreach (['~<meta[^>]+property=["\']og:image["\'][^>]+content=["\']([^"\']+)~i',
              '~<meta[^>]+content=["\']([^"\']+)["\'][^>]+property=["\']og:image["\']~i',
              '~<meta[^>]+name=["\']twitter:image["\'][^>]+content=["\']([^"\']+)~i'] as $pattern) {
        if (preg_match($pattern, $html, $match)) {
            $image = html_entity_decode(trim($match[1]), ENT_QUOTES, 'UTF-8');
            if (preg_match('~^https?://~i', $image)) {
                return mb_substr($image, 0, 500);
            }
        }
    }
    return null;
}

/** Downloads a URL, stopping early once $maxBytes have arrived. */
function news_fetch(string $url, int $maxBytes = 1500000): ?string
{
    $handle = curl_init($url);
    $buffer = '';
    curl_setopt_array($handle, [
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 4,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_USERAGENT      => NEWS_AGENT,
        CURLOPT_ENCODING       => '',
        CURLOPT_HTTPHEADER     => ['Accept: application/rss+xml, application/atom+xml, application/xml, text/html'],
        CURLOPT_WRITEFUNCTION  => static function ($_, string $chunk) use (&$buffer, $maxBytes): int {
            $buffer .= $chunk;
            return strlen($buffer) > $maxBytes ? -1 : strlen($chunk);
        },
    ]);
    $caBundle = ini_get('curl.cainfo') ?: null;
    if (!$caBundle && is_file(APP_ROOT . '/scripts/cacert.pem')) {
        curl_setopt($handle, CURLOPT_CAINFO, APP_ROOT . '/scripts/cacert.pem');
    }
    curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    curl_close($handle);
    return ($status === 200 && $buffer !== '') ? $buffer : null;
}

/** A tidy name to credit the publisher by. */
function news_source_name(string $channelTitle, string $feedUrl): string
{
    $known = [
        'citizen.co.za'    => 'The Citizen',
        'topauto.co.za'    => 'TopAuto',
        'carmag.co.za'     => 'CAR Magazine',
        'autotrader.co.za' => 'AutoTrader South Africa',
        'wheels24.co.za'   => 'Wheels24',
        'iol.co.za'        => 'IOL Motoring',
    ];
    $host = strtolower((string) parse_url($feedUrl, PHP_URL_HOST));
    foreach ($known as $needle => $name) {
        if (str_contains($host, $needle)) {
            return $name;
        }
    }
    $title = news_clean($channelTitle);
    if (str_contains($title, '|')) {
        $title = trim(explode('|', $title)[0]);
    }
    return mb_substr($title !== '' ? $title : preg_replace('~^www\.~', '', $host), 0, 120);
}

function news_clean(string $value): string
{
    return trim((string) preg_replace('~\s+~', ' ', html_entity_decode(strip_tags($value), ENT_QUOTES, 'UTF-8')));
}

/** A short, plain-text summary — never the whole article. */
function news_excerpt(string $html, int $length = 180): string
{
    $text = news_clean($html);
    if (mb_strlen($text) <= $length) {
        return $text;
    }
    $cut = mb_substr($text, 0, $length);
    $space = mb_strrpos($cut, ' ');
    return rtrim($space !== false ? mb_substr($cut, 0, $space) : $cut, " ,.;:–-") . '…';
}
