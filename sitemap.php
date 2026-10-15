<?php
// ============================================================
// sitemap.php — Momentum Auctions dynamic XML sitemap
// Served at /sitemap.xml via the .htaccess rewrite.
//
// Sections: static pages · region landing pages · make landing
//           pages · live & upcoming lots · sold lots (low prio)
//
// Submit https://momentumauctions.co.za/sitemap.xml in Google
// Search Console -> Sitemaps.
// ============================================================

// Swallow any BOM/whitespace an editor added to an included file —
// a single byte before <?xml invalidates the whole sitemap.
ob_start();
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/seo.php';
ob_end_clean();

header('Content-Type: application/xml; charset=utf-8');

/** One <url> entry. */
function sm(string $loc, ?string $lastmod = null, string $freq = 'weekly', string $priority = '0.6'): void {
    echo "  <url>\n";
    echo "    <loc>" . htmlspecialchars(seo_url($loc), ENT_XML1) . "</loc>\n";
    if ($lastmod && ($ts = strtotime($lastmod))) {
        echo "    <lastmod>" . date('Y-m-d', $ts) . "</lastmod>\n";
    }
    echo "    <changefreq>{$freq}</changefreq>\n";
    echo "    <priority>{$priority}</priority>\n";
    echo "  </url>\n";
}

echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"' . "\n";
echo '        xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">' . "\n";

// ── Static pages ─────────────────────────────────────────────
sm('',                     null, 'hourly',  '1.0');
sm('auctions.php',         null, 'hourly',  '0.9');
sm('upcoming-auctions.php',null, 'daily',   '0.9');
sm('preauction.php',       null, 'daily',   '0.8');
sm('sold_auctions.php',    null, 'daily',   '0.6');
sm('auction-guide.php',    null, 'monthly', '0.8');
sm('financing.php',        null, 'monthly', '0.8');
sm('faq.php',              null, 'monthly', '0.7');
sm('about.php',            null, 'monthly', '0.5');
sm('team.php',             null, 'monthly', '0.4');
sm('testimonials.php',     null, 'weekly',  '0.5');
sm('contact.php',          null, 'monthly', '0.6');
sm('careers.php',          null, 'monthly', '0.3');
sm('news.php',             null, 'daily',   '0.8');

// ── Articles (our own writing only) ──────────────────────────
// Syndicated post_type='rss' stubs are deliberately excluded: they
// are thin by nature and belong to their original publishers.
try {
    $rows = $pdo->query("
        SELECT slug, COALESCE(updated_at, published_at) AS lastmod
        FROM news_posts
        WHERE is_active = 1 AND published_at <= NOW()
          AND post_type IN ('article','review','news')
        ORDER BY published_at DESC
        LIMIT 1000
    ")->fetchAll();
    foreach ($rows as $r) {
        sm('news-post.php?slug=' . rawurlencode($r['slug']), $r['lastmod'], 'monthly', '0.7');
    }
} catch (Exception $e) { /* article tables not installed — skip */ }

// ── Tag hubs (only those with enough articles to be worth indexing) ──
try {
    $rows = $pdo->query("
        SELECT t.slug, MAX(p.published_at) AS lastmod, COUNT(p.id) AS n
        FROM news_tags t
        JOIN news_post_tags pt ON pt.tag_id = t.id
        JOIN news_posts p      ON p.id = pt.post_id
        WHERE p.is_active = 1 AND p.post_type <> 'rss' AND p.published_at <= NOW()
        GROUP BY t.id
        HAVING n >= 2
    ")->fetchAll();
    foreach ($rows as $r) {
        sm('tag.php?slug=' . rawurlencode($r['slug']), $r['lastmod'], 'weekly', '0.5');
    }
} catch (Exception $e) { /* skip */ }

// ── Region landing pages (SA provinces + SADC markets) ───────
// These are the pages that rank for "car auctions in Botswana",
// "vehicle auctions Durban", etc. See regions.php for the list.
if (is_file(__DIR__ . '/regions.php')) {
    require_once __DIR__ . '/regions.php';
    foreach (region_all() as $slug => $r) {
        sm('region.php?r=' . $slug, null, 'weekly', '0.8');
    }
}

// ── Make landing pages ───────────────────────────────────────
try {
    $makes = $pdo->query("
        SELECT m.id, m.name, COUNT(a.id) AS n
        FROM makes m
        JOIN auctions a ON a.make_id = m.id AND a.status = 'active'
        GROUP BY m.id
        HAVING n > 0
        ORDER BY m.name
    ")->fetchAll();
    foreach ($makes as $m) {
        sm('auctions.php?make=' . (int)$m['id'], null, 'daily', '0.7');
    }
} catch (Exception $e) { /* skip section */ }

// ── Live + upcoming lots (with images for Google Images) ─────
try {
    $rows = $pdo->query("
        SELECT id, item_name, image_url, created_at, end_time
        FROM auctions
        WHERE status IN ('active','pending') AND (is_sold IS NULL OR is_sold = 0)
        ORDER BY id DESC
        LIMIT 5000
    ")->fetchAll();
    foreach ($rows as $r) {
        echo "  <url>\n";
        echo "    <loc>" . htmlspecialchars(seo_url('auction.php?id=' . (int)$r['id']), ENT_XML1) . "</loc>\n";
        if ($ts = strtotime($r['created_at'] ?? '')) {
            echo "    <lastmod>" . date('Y-m-d', $ts) . "</lastmod>\n";
        }
        echo "    <changefreq>hourly</changefreq>\n";
        echo "    <priority>0.9</priority>\n";
        if (!empty($r['image_url'])) {
            echo "    <image:image>\n";
            echo "      <image:loc>" . htmlspecialchars(seo_url($r['image_url']), ENT_XML1) . "</image:loc>\n";
            echo "      <image:title>" . htmlspecialchars($r['item_name'], ENT_XML1) . "</image:title>\n";
            echo "    </image:image>\n";
        }
        echo "  </url>\n";
    }
} catch (Exception $e) { /* skip section */ }

// ── Sold lots — long-tail "what did an X sell for" traffic ───
try {
    $rows = $pdo->query("
        SELECT id, sold_at FROM auctions
        WHERE is_sold = 1
        ORDER BY sold_at DESC
        LIMIT 2000
    ")->fetchAll();
    foreach ($rows as $r) {
        sm('auction.php?id=' . (int)$r['id'], $r['sold_at'], 'monthly', '0.4');
    }
} catch (Exception $e) { /* skip section */ }

echo '</urlset>' . "\n";
