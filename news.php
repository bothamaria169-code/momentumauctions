<?php
// ============================================================
// news.php — Momentum Auctions article index
// ------------------------------------------------------------
// Lists our own published articles first, with syndicated RSS
// headlines in a separate sidebar rail. Keeping them visually
// and structurally apart matters: our articles are the pages
// meant to rank, the feed items are there for freshness.
// ============================================================

session_start();
require 'config.php';
require_once __DIR__ . '/seo.php';

$catSlug = trim($_GET['cat'] ?? '');
$page    = max(1, (int)($_GET['p'] ?? 1));
$perPage = 9;
$offset  = ($page - 1) * $perPage;

$cats = [];
try {
    $cats = $pdo->query("
        SELECT c.*, COUNT(p.id) AS n
        FROM news_categories c
        LEFT JOIN news_posts p
               ON p.category_id = c.id AND p.is_active = 1 AND p.post_type <> 'rss'
        GROUP BY c.id
        ORDER BY c.name
    ")->fetchAll();
} catch (PDOException $e) { /* tables not installed yet */ }

// ── Our own articles ────────────────────────────────────────
$where  = ["p.is_active = 1", "p.post_type <> 'rss'", "p.published_at <= NOW()"];
$params = [];
if ($catSlug !== '') {
    $where[]         = 'c.slug = :cat';
    $params[':cat']  = $catSlug;
}
$whereSql = implode(' AND ', $where);

$posts = [];
$total = 0;
try {
    $st = $pdo->prepare("
        SELECT p.*, c.name AS cat_name, c.slug AS cat_slug
        FROM news_posts p
        LEFT JOIN news_categories c ON c.id = p.category_id
        WHERE $whereSql
        ORDER BY p.is_featured DESC, p.published_at DESC
        LIMIT $perPage OFFSET $offset
    ");
    $st->execute($params);
    $posts = $st->fetchAll();

    $ct = $pdo->prepare("
        SELECT COUNT(*) FROM news_posts p
        LEFT JOIN news_categories c ON c.id = p.category_id
        WHERE $whereSql
    ");
    $ct->execute($params);
    $total = (int)$ct->fetchColumn();
} catch (PDOException $e) {
    error_log('news.php query failed: ' . $e->getMessage());
}
$pages = max(1, (int)ceil($total / $perPage));

// ── Syndicated headlines (sidebar only) ─────────────────────
$feedItems = [];
try {
    $feedItems = $pdo->query("
        SELECT title, slug, source_name, published_at
        FROM news_posts
        WHERE is_active = 1 AND post_type = 'rss'
        ORDER BY published_at DESC LIMIT 10
    ")->fetchAll();
} catch (PDOException $e) { /* skip rail */ }

// ── Popular tags, for the hub-and-spoke internal linking ────
$tags = [];
try {
    $tags = $pdo->query("
        SELECT t.name, t.slug, COUNT(pt.post_id) AS n
        FROM news_tags t
        JOIN news_post_tags pt ON pt.tag_id = t.id
        JOIN news_posts p      ON p.id = pt.post_id AND p.is_active = 1
        GROUP BY t.id ORDER BY n DESC, t.name LIMIT 24
    ")->fetchAll();
} catch (PDOException $e) { /* skip */ }

$activeCat = null;
foreach ($cats as $c) if ($c['slug'] === $catSlug) $activeCat = $c;

$pageTitle = $activeCat
    ? $activeCat['name'] . ' | Car Auction Advice | Momentum Auctions'
    : 'Car Auction Guides & News | Momentum Auctions';
$pageDesc  = $activeCat
    ? seo_text($activeCat['description'] ?: ($activeCat['name'] . ' articles from Momentum Auctions.'))
    : 'Buying guides, vehicle reviews and market news for car buyers in South Africa, Botswana and Zimbabwe. Written by the Momentum Auctions team.';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<?php seo_head([
    'title'       => $pageTitle,
    'title_raw'   => true,
    'description' => $pageDesc,
    'canonical'   => 'news.php' . ($catSlug !== '' ? '?cat=' . rawurlencode($catSlug) : ''),
    'schema'      => [seo_breadcrumbs(array_values(array_filter([
        ['name' => 'Guides & News', 'url' => 'news.php'],
        $activeCat ? ['name' => $activeCat['name'], 'url' => 'news.php?cat=' . $activeCat['slug']] : null,
    ])))],
]); ?>
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
<style>
  .nw-wrap   { display:grid; grid-template-columns:minmax(0,1fr) 300px; gap:40px; padding:48px 0; }
  @media (max-width:900px){ .nw-wrap { grid-template-columns:1fr; } }
  .nw-grid   { display:grid; grid-template-columns:repeat(auto-fill,minmax(280px,1fr)); gap:24px; }
  .nw-card   { border:1px solid rgba(0,0,0,.08); border-radius:14px; overflow:hidden;
               background:var(--surface,#fff); display:flex; flex-direction:column; }
  .nw-card img { width:100%; aspect-ratio:16/9; object-fit:cover; display:block; }
  .nw-card-b { padding:18px; display:flex; flex-direction:column; gap:8px; flex:1; }
  .nw-card h3 { font-size:1.02rem; margin:0; line-height:1.35; }
  .nw-card h3 a { color:inherit; text-decoration:none; }
  .nw-card h3 a:hover { text-decoration:underline; }
  .nw-meta   { font-size:.78rem; color:var(--text-muted,#666); }
  .nw-excerpt{ font-size:.88rem; color:var(--text-muted,#555); margin:0; }
  .nw-chips  { display:flex; flex-wrap:wrap; gap:8px; margin:0 0 26px; }
  .nw-chips a { background:rgba(0,0,0,.05); border-radius:999px; padding:6px 14px;
                font-size:.85rem; text-decoration:none; color:inherit; }
  .nw-chips a.on { background:#1a1a2e; color:#fff; }
  .nw-side h3{ font-size:.82rem; text-transform:uppercase; letter-spacing:.08em;
               border-bottom:2px solid rgba(0,0,0,.1); padding-bottom:8px; margin:0 0 14px; }
  .nw-side ul{ list-style:none; padding:0; margin:0 0 32px; }
  .nw-side li{ padding:9px 0; border-bottom:1px solid rgba(0,0,0,.06); font-size:.87rem; line-height:1.4; }
  .nw-src    { display:block; font-size:.72rem; color:var(--text-muted,#888); margin-top:3px; }
  .nw-pager  { display:flex; gap:8px; justify-content:center; margin-top:34px; }
  .nw-pager a, .nw-pager span { padding:8px 14px; border-radius:8px; border:1px solid rgba(0,0,0,.12);
                                text-decoration:none; color:inherit; font-size:.9rem; }
  .nw-pager .on { background:#1a1a2e; color:#fff; border-color:#1a1a2e; }
  .nw-empty  { padding:60px 20px; text-align:center; color:var(--text-muted,#666); }
</style>
</head>
<body>
<?php include __DIR__ . '/nav.php'; ?>

<section class="page-hero">
  <div class="container">
    <span class="eyebrow">Guides &amp; News</span>
    <h1><?= htmlspecialchars($activeCat ? $activeCat['name'] : 'Buying a Car at Auction') ?></h1>
    <p><?= htmlspecialchars($activeCat['description'] ?? 'Practical advice for bidders in South Africa, Botswana, Zimbabwe and across SADC — written by the people running the auctions.') ?></p>
  </div>
</section>

<div class="container">
  <div class="nw-wrap">
    <main>
      <?php if ($cats): ?>
      <nav class="nw-chips" aria-label="Article categories">
        <a href="news.php" class="<?= $catSlug === '' ? 'on' : '' ?>">All</a>
        <?php foreach ($cats as $c): if (!$c['n']) continue; ?>
          <a href="news.php?cat=<?= rawurlencode($c['slug']) ?>"
             class="<?= $catSlug === $c['slug'] ? 'on' : '' ?>"><?= htmlspecialchars($c['name']) ?></a>
        <?php endforeach; ?>
      </nav>
      <?php endif; ?>

      <?php if (!$posts): ?>
        <div class="nw-empty">
          <p><strong>No articles published yet.</strong></p>
          <p>Run <code>cron_generate_article.php</code> to draft one, then approve it in the database.</p>
          <p style="margin-top:18px;"><a class="btn btn-primary" href="auctions.php">Browse live auctions instead</a></p>
        </div>
      <?php else: ?>
        <div class="nw-grid">
          <?php foreach ($posts as $p): ?>
            <article class="nw-card">
              <?php if (!empty($p['featured_image_url'])): ?>
                <a href="news-post.php?slug=<?= rawurlencode($p['slug']) ?>">
                  <img src="<?= htmlspecialchars($p['featured_image_url']) ?>"
                       alt="<?= htmlspecialchars($p['title']) ?>" loading="lazy" decoding="async">
                </a>
              <?php endif; ?>
              <div class="nw-card-b">
                <?php if (!empty($p['cat_name'])): ?>
                  <span class="nw-meta"><?= htmlspecialchars($p['cat_name']) ?></span>
                <?php endif; ?>
                <h3><a href="news-post.php?slug=<?= rawurlencode($p['slug']) ?>"><?= htmlspecialchars($p['title']) ?></a></h3>
                <p class="nw-excerpt"><?= htmlspecialchars(seo_text($p['excerpt'] ?: $p['content'], 130)) ?></p>
                <span class="nw-meta" style="margin-top:auto;">
                  <?= $p['published_at'] ? date('j M Y', strtotime($p['published_at'])) : '' ?>
                </span>
              </div>
            </article>
          <?php endforeach; ?>
        </div>

        <?php if ($pages > 1): ?>
        <nav class="nw-pager" aria-label="Pagination">
          <?php for ($i = 1; $i <= $pages; $i++):
              $q = 'news.php?' . http_build_query(array_filter(['cat' => $catSlug, 'p' => $i > 1 ? $i : null])); ?>
            <?php if ($i === $page): ?><span class="on"><?= $i ?></span>
            <?php else: ?><a href="<?= htmlspecialchars($q) ?>"><?= $i ?></a><?php endif; ?>
          <?php endfor; ?>
        </nav>
        <?php endif; ?>
      <?php endif; ?>
    </main>

    <aside class="nw-side">
      <?php if ($tags): ?>
        <h3>Browse by topic</h3>
        <div class="nw-chips">
          <?php foreach ($tags as $t): ?>
            <a href="tag.php?slug=<?= rawurlencode($t['slug']) ?>"><?= htmlspecialchars($t['name']) ?></a>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>

      <?php if ($feedItems): ?>
        <h3>Industry headlines</h3>
        <ul>
          <?php foreach ($feedItems as $f): ?>
            <li>
              <a href="news-post.php?slug=<?= rawurlencode($f['slug']) ?>"><?= htmlspecialchars($f['title']) ?></a>
              <span class="nw-src"><?= htmlspecialchars($f['source_name'] ?: 'Feed') ?>
                &middot; <?= $f['published_at'] ? date('j M', strtotime($f['published_at'])) : '' ?></span>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>

      <h3>Ready to bid?</h3>
      <p style="font-size:.88rem;">Registration is free and takes a few minutes.</p>
      <p><a class="btn btn-primary" href="register.php">Create an account</a></p>
      <p style="margin-top:10px;"><a href="auctions.php">Browse live auctions &rarr;</a></p>

      <p style="margin-top:26px;font-size:.8rem;">
        <a href="feed.xml"><i class="fas fa-rss"></i> Subscribe by RSS</a>
      </p>
    </aside>
  </div>
</div>

<?php require __DIR__ . '/footer.php'; ?>
</body>
</html>
