<?php
/**
 * MOMENTUM AUCTIONS — cron_fetch_rss.php
 * ----------------------------------------------------------------------------
 * Pulls the feeds in `rss_feeds` and does two things with them:
 *
 *   1. Stores each item as a short news_posts row (post_type='rss') that links
 *      OUT to the original article. We store the headline and the feed's own
 *      summary only — never the full body. Republishing someone else's article
 *      wholesale is both a copyright problem and, to Google, duplicate content
 *      that can drag the whole domain down.
 *
 *      These rows are visible to readers but marked noindex and kept OUT of
 *      the sitemap. Hundreds of short syndicated stubs are exactly the "thin
 *      content" pattern Google demotes sites for, so they earn their keep by
 *      making /news.php fresh — not by trying to rank on their own.
 *
 *   2. Mines the headlines for car keywords and pushes matches into
 *      `article_topics`, so the article generator always has fresh, demand-led
 *      subjects to write about instead of only the hand-seeded list.
 *
 *   cPanel cron (twice daily):
 *     0 5,17 * * * /usr/local/bin/php /home/<user>/public_html/cron_fetch_rss.php
 *
 *   Browser test:
 *     https://momentumauctions.co.za/cron_fetch_rss.php?key=mom-gen-2026
 * ----------------------------------------------------------------------------
 */
require_once __DIR__ . '/config.php';

$isCli = (php_sapi_name() === 'cli');
if (!$isCli && (($_GET['key'] ?? '') !== MOM_CRON_KEY)) {
    http_response_code(403);
    die('Forbidden');
}
$nl = $isCli ? "\n" : "<br>\n";
if (!$isCli) header('Content-Type: text/html; charset=utf-8');

function rout(string $m): void { global $nl; echo $m . $nl; @flush(); }

// Keep the feed page fresh without drowning our own articles.
const MAX_ITEMS_PER_FEED = 12;
// Keep at most this many syndicated items on the site; older ones are pruned.
const RSS_RETENTION_DAYS = 45;

// Headlines must contain one of these before we keep them. Without a filter a
// generic news feed fills the table with politics and sport.
$KEYWORDS = [
    'car','cars','vehicle','vehicles','bakkie','suv','auction','repossessed','repo',
    'toyota','volkswagen','vw','ford','nissan','hyundai','kia','bmw','mercedes','isuzu',
    'mazda','renault','suzuki','haval','chery','hilux','ranger','polo','corolla',
    'finance','financing','instalment','interest rate','dealership','used car',
    'import','duty','customs','sars','zimra','burs','border',
];

function rss_matches(string $text, array $kw): bool {
    $t = ' ' . strtolower($text) . ' ';
    foreach ($kw as $k) {
        if (str_contains($t, ' ' . $k) || str_contains($t, $k . ' ')) return true;
    }
    return false;
}

function rss_slugify(string $s): string {
    $s = strtolower(trim($s));
    $s = preg_replace('/[^a-z0-9]+/', '-', $s);
    return substr(trim($s, '-'), 0, 270) ?: ('item-' . time());
}

/** Fetch a URL with a real user agent — Google News rejects the PHP default. */
function rss_get(string $url): ?string {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (compatible; MomentumAuctionsBot/1.0; +https://momentumauctions.co.za)',
    ]);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ($body !== false && $code === 200) ? $body : null;
}

// ── Run ─────────────────────────────────────────────────────────────────────
try {
    $feeds = $pdo->query("SELECT * FROM rss_feeds WHERE is_active = 1")->fetchAll();
} catch (Exception $e) {
    rout('ERROR: rss_feeds table missing. Run _sql/momentum_articles.sql first.');
    exit(1);
}

$insItem = $pdo->prepare("INSERT INTO news_posts
    (title, slug, excerpt, content, category_id, post_type, source_name, source_url,
     is_active, meta_title, meta_description, published_at)
    VALUES (?,?,?,?,?, 'rss', ?, ?, 1, ?, ?, ?)");
$hasSlug   = $pdo->prepare("SELECT 1 FROM news_posts WHERE slug = ? LIMIT 1");
$hasTopic  = $pdo->prepare("SELECT 1 FROM article_topics WHERE topic = ? LIMIT 1");
$insTopic  = $pdo->prepare("INSERT INTO article_topics (topic, primary_kw, source, trend_score) VALUES (?,?, 'trends', ?)");
$markFeed  = $pdo->prepare("UPDATE rss_feeds SET last_fetched = NOW(), last_status = ?, items_fetched = items_fetched + ? WHERE id = ?");

$totalItems = $totalTopics = 0;

foreach ($feeds as $feed) {
    rout("-> {$feed['name']}");
    $xmlRaw = rss_get($feed['feed_url']);
    if ($xmlRaw === null) {
        rout('   fetch failed');
        $markFeed->execute(['fetch failed', 0, $feed['id']]);
        continue;
    }

    libxml_use_internal_errors(true);
    $xml = simplexml_load_string($xmlRaw);
    if (!$xml) {
        rout('   invalid XML');
        $markFeed->execute(['invalid XML', 0, $feed['id']]);
        continue;
    }

    // RSS 2.0 (channel/item) and Atom (entry) both appear in the wild.
    $items = $xml->channel->item ?? $xml->entry ?? [];
    $kept  = 0;

    foreach ($items as $it) {
        // Cap per feed. A Google News query can return 80+ hits; importing all
        // of them would bury our own articles under syndicated stubs.
        if ($kept >= MAX_ITEMS_PER_FEED) break;

        $title = trim((string)($it->title ?? ''));
        if ($title === '') continue;

        $link = trim((string)($it->link ?? ''));
        if ($link === '' && isset($it->link['href'])) $link = (string)$it->link['href'];

        $summary = trim(strip_tags((string)($it->description ?? $it->summary ?? '')));
        $pubRaw  = (string)($it->pubDate ?? $it->updated ?? $it->published ?? '');
        $pub     = $pubRaw && ($ts = strtotime($pubRaw)) ? date('Y-m-d H:i:s', $ts) : date('Y-m-d H:i:s');

        if (!rss_matches($title . ' ' . $summary, $KEYWORDS)) continue;

        // 1. Store the headline as a linked-out item (never the full body).
        $slug = rss_slugify($title);
        $hasSlug->execute([$slug]);
        if (!$hasSlug->fetchColumn()) {
            $excerpt = mb_substr($summary ?: $title, 0, 470);
            $body    = '<p>' . htmlspecialchars($excerpt) . '</p>'
                     . '<p><a href="' . htmlspecialchars($link) . '" rel="nofollow noopener" target="_blank">'
                     . 'Read the full article at ' . htmlspecialchars(parse_url($link, PHP_URL_HOST) ?: 'the source')
                     . '</a></p>';
            try {
                $insItem->execute([
                    mb_substr($title, 0, 250), $slug, $excerpt, $body,
                    $feed['category_id'] ?: null, $feed['name'], $link,
                    mb_substr($title, 0, 195), mb_substr($excerpt, 0, 390), $pub,
                ]);
                $kept++; $totalItems++;
            } catch (PDOException $e) {
                // One malformed item must not abort the whole run.
                rout('   skipped an item: ' . $e->getMessage());
            }
        }

        // 2. Mine the headline for a topic worth writing our own piece about.
        $topic = 'What ' . rtrim($title, '.') . ' means for South African car buyers at auction';
        $hasTopic->execute([$topic]);
        if (!$hasTopic->fetchColumn()) {
            $insTopic->execute([mb_substr($topic, 0, 250), mb_substr($title, 0, 155), 40]);
            $totalTopics++;
        }
    }

    rout("   kept {$kept} item(s)");
    $markFeed->execute(['ok', $kept, $feed['id']]);
}

// ── Prune old syndicated items ──────────────────────────────────────────────
// Stale headlines have no reader value and only add thin pages. Our own
// articles (post_type article/review/news) are never touched.
try {
    $del = $pdo->prepare("DELETE FROM news_posts
                          WHERE post_type = 'rss'
                            AND published_at < (NOW() - INTERVAL ? DAY)");
    $del->execute([RSS_RETENTION_DAYS]);
    if ($n = $del->rowCount()) rout("Pruned {$n} syndicated item(s) older than " . RSS_RETENTION_DAYS . " days.");
} catch (Exception $e) { /* non-fatal */ }

rout("Done. {$totalItems} new feed item(s), {$totalTopics} new topic(s) queued.");
