<?php
// ============================================================
// news-sitemap.php — Momentum Auctions Google News sitemap
// Served at /news-sitemap.xml (.htaccess rewrite).
//
// Google News only looks at articles published in the last 48
// hours, and older entries must drop out — the query below does
// that automatically, so the file never needs manual pruning.
//
// Only add this to Search Console once you have a Publisher
// Center publication; without one it is simply ignored.
// Ref: https://support.google.com/news/publisher-center/answer/9606710
// ============================================================

ob_start();
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/seo.php';
ob_end_clean();

header('Content-Type: application/xml; charset=utf-8');

$items = [];
try {
    $items = $pdo->query("
        SELECT title, slug, published_at
        FROM news_posts
        WHERE is_active = 1
          AND post_type IN ('article','review','news')
          AND published_at <= NOW()
          AND published_at >= (NOW() - INTERVAL 48 HOUR)
        ORDER BY published_at DESC
        LIMIT 1000
    ")->fetchAll();
} catch (Exception $e) { /* an empty news sitemap is valid */ }

echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
?>
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"
        xmlns:news="http://www.google.com/schemas/sitemap-news/0.9">
<?php foreach ($items as $it):
    $url = seo_url('news-post.php?slug=' . rawurlencode($it['slug']));
?>
  <url>
    <loc><?= htmlspecialchars($url, ENT_XML1) ?></loc>
    <news:news>
      <news:publication>
        <news:name>Momentum Auctions</news:name>
        <news:language>en</news:language>
      </news:publication>
      <news:publication_date><?= date('c', strtotime($it['published_at'])) ?></news:publication_date>
      <news:title><?= htmlspecialchars($it['title'], ENT_XML1) ?></news:title>
    </news:news>
  </url>
<?php endforeach; ?>
</urlset>
