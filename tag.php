<?php
// ============================================================
// tag.php — Momentum Auctions tag hub page
// ------------------------------------------------------------
// Hub-and-spoke: article -> tag hub -> other articles. The
// clustering is what lets a small site rank for a whole topic
// rather than one page at a time, and the hub itself often
// ranks for the bare keyword ("repossessed bakkies").
// ============================================================

session_start();
require 'config.php';
require_once __DIR__ . '/seo.php';

$slug = trim($_GET['slug'] ?? '');
if ($slug === '') { header('Location: news.php', true, 301); exit; }

$tag = null;
try {
    $st = $pdo->prepare("SELECT * FROM news_tags WHERE slug = ? LIMIT 1");
    $st->execute([$slug]);
    $tag = $st->fetch();
} catch (PDOException $e) {
    error_log('tag.php query failed: ' . $e->getMessage());
}

$posts = [];
if ($tag) {
    try {
        $st = $pdo->prepare("
            SELECT p.title, p.slug, p.excerpt, p.featured_image_url, p.published_at,
                   c.name AS cat_name
            FROM news_posts p
            JOIN news_post_tags pt ON pt.post_id = p.id
            LEFT JOIN news_categories c ON c.id = p.category_id
            WHERE pt.tag_id = ? AND p.is_active = 1 AND p.post_type <> 'rss'
              AND p.published_at <= NOW()
            ORDER BY p.published_at DESC
            LIMIT 60
        ");
        $st->execute([$tag['id']]);
        $posts = $st->fetchAll();
    } catch (PDOException $e) { /* skip */ }
}

// An empty hub is a thin page — noindex it rather than let Google
// index dozens of near-blank tag URLs.
$thin = !$tag || count($posts) < 2;

// Sibling tags, so a hub is never a dead end.
$siblings = [];
try {
    $siblings = $pdo->query("
        SELECT t.name, t.slug, COUNT(pt.post_id) AS n
        FROM news_tags t
        JOIN news_post_tags pt ON pt.tag_id = t.id
        JOIN news_posts p      ON p.id = pt.post_id AND p.is_active = 1 AND p.post_type <> 'rss'
        GROUP BY t.id HAVING n >= 2 ORDER BY n DESC, t.name LIMIT 20
    ")->fetchAll();
} catch (PDOException $e) { /* skip */ }

$name = $tag['name'] ?? 'Topic';
if (!$tag) http_response_code(404);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<?php seo_head([
    'title'       => $tag ? "$name — Car Auction Guides | Momentum Auctions" : 'Topic not found',
    'title_raw'   => (bool)$tag,
    'description' => $tag
        ? "Every Momentum Auctions guide and review tagged $name — practical advice for buyers in South Africa, Botswana and Zimbabwe."
        : 'That topic has no articles yet.',
    'canonical'   => 'tag.php?slug=' . rawurlencode($slug),
    'noindex'     => $thin,
    'schema'      => $thin ? [] : [
        seo_breadcrumbs([
            ['name' => 'Guides & News', 'url' => 'news.php'],
            ['name' => $name,           'url' => 'tag.php?slug=' . rawurlencode($slug)],
        ]),
        [
            '@context'        => 'https://schema.org',
            '@type'           => 'CollectionPage',
            'name'            => "$name articles",
            'url'             => seo_url('tag.php?slug=' . rawurlencode($slug)),
            'isPartOf'        => ['@id' => SEO_SITE_URL . '/#website'],
            'mainEntity'      => [
                '@type'           => 'ItemList',
                'numberOfItems'   => count($posts),
                'itemListElement' => array_values(array_map(fn($i, $p) => [
                    '@type'    => 'ListItem',
                    'position' => $i + 1,
                    'url'      => seo_url('news-post.php?slug=' . rawurlencode($p['slug'])),
                    'name'     => $p['title'],
                ], array_keys($posts), $posts)),
            ],
        ],
    ],
]); ?>
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
<style>
  .tg-grid { display:grid; grid-template-columns:repeat(auto-fill,minmax(280px,1fr));
             gap:24px; padding:40px 0; }
  .tg-card { border:1px solid rgba(0,0,0,.08); border-radius:14px; overflow:hidden;
             background:var(--surface,#fff); }
  .tg-card img { width:100%; aspect-ratio:16/9; object-fit:cover; display:block; }
  .tg-card-b { padding:18px; }
  .tg-card h3 { font-size:1rem; margin:0 0 8px; line-height:1.35; }
  .tg-card h3 a { color:inherit; text-decoration:none; }
  .tg-card p { font-size:.88rem; color:var(--text-muted,#555); margin:0; }
  .tg-chips { display:flex; flex-wrap:wrap; gap:8px; padding-bottom:50px; }
  .tg-chips a { background:rgba(0,0,0,.05); border-radius:999px; padding:6px 14px;
                font-size:.85rem; text-decoration:none; color:inherit; }
</style>
</head>
<body>
<?php include __DIR__ . '/nav.php'; ?>

<section class="page-hero">
  <div class="container">
    <span class="eyebrow">Topic</span>
    <h1><?= htmlspecialchars($name) ?></h1>
    <p><?= $tag
        ? count($posts) . ' article' . (count($posts) === 1 ? '' : 's') . ' tagged ' . htmlspecialchars($name) . '.'
        : 'No articles are tagged with that topic yet.' ?></p>
  </div>
</section>

<div class="container">
  <?php if ($posts): ?>
    <div class="tg-grid">
      <?php foreach ($posts as $p): ?>
        <article class="tg-card">
          <?php if (!empty($p['featured_image_url'])): ?>
            <a href="news-post.php?slug=<?= rawurlencode($p['slug']) ?>">
              <img src="<?= htmlspecialchars($p['featured_image_url']) ?>"
                   alt="<?= htmlspecialchars($p['title']) ?>" loading="lazy" decoding="async">
            </a>
          <?php endif; ?>
          <div class="tg-card-b">
            <h3><a href="news-post.php?slug=<?= rawurlencode($p['slug']) ?>"><?= htmlspecialchars($p['title']) ?></a></h3>
            <p><?= htmlspecialchars(seo_text($p['excerpt'], 120)) ?></p>
          </div>
        </article>
      <?php endforeach; ?>
    </div>
  <?php else: ?>
    <div style="padding:60px 0;text-align:center;">
      <p>Nothing here yet.</p>
      <p><a class="btn btn-primary" href="news.php">All guides &amp; news</a></p>
    </div>
  <?php endif; ?>

  <?php if ($siblings): ?>
    <h3>Other topics</h3>
    <div class="tg-chips">
      <?php foreach ($siblings as $s): if ($s['slug'] === $slug) continue; ?>
        <a href="tag.php?slug=<?= rawurlencode($s['slug']) ?>"><?= htmlspecialchars($s['name']) ?></a>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</div>

<?php require __DIR__ . '/footer.php'; ?>
</body>
</html>
