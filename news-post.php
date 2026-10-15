<?php
// ============================================================
// news-post.php — Momentum Auctions single article
// ------------------------------------------------------------
// Emits Article + BreadcrumbList schema, and FAQPage schema when
// the body contains an FAQ block (the generator is instructed to
// include one). Syndicated RSS stubs render but are noindex — see
// cron_fetch_rss.php for why.
// ============================================================

session_start();
require 'config.php';
require_once __DIR__ . '/seo.php';

$slug = trim($_GET['slug'] ?? '');
if ($slug === '') { header('Location: news.php', true, 301); exit; }

try {
    $st = $pdo->prepare("
        SELECT p.*, c.name AS cat_name, c.slug AS cat_slug
        FROM news_posts p
        LEFT JOIN news_categories c ON c.id = p.category_id
        WHERE p.slug = ? AND p.is_active = 1 AND p.published_at <= NOW()
        LIMIT 1
    ");
    $st->execute([$slug]);
    $post = $st->fetch();
} catch (PDOException $e) {
    error_log('news-post.php query failed: ' . $e->getMessage());
    $post = null;
}

if (!$post) {
    // A real 404, not a redirect: a soft 404 leaves the dead URL in
    // Search Console's coverage report indefinitely.
    http_response_code(404);
    $notFound = true;
} else {
    $notFound = false;
    try {
        $pdo->prepare("UPDATE news_posts SET view_count = view_count + 1 WHERE id = ?")->execute([$post['id']]);
    } catch (PDOException $e) { /* counting is best-effort */ }
}

$isSyndicated = !$notFound && $post['post_type'] === 'rss';

// ── Tags (the hub links that close the internal-linking loop) ───
$tags = [];
if (!$notFound) {
    try {
        $t = $pdo->prepare("
            SELECT t.name, t.slug FROM news_tags t
            JOIN news_post_tags pt ON pt.tag_id = t.id
            WHERE pt.post_id = ? ORDER BY t.name
        ");
        $t->execute([$post['id']]);
        $tags = $t->fetchAll();
    } catch (PDOException $e) { /* tag tables optional */ }
}

// ── Related: shared tag first, then same category ───────────────
$related = [];
if (!$notFound) {
    try {
        $r = $pdo->prepare("
            SELECT DISTINCT p.title, p.slug, p.featured_image_url, p.published_at
            FROM news_posts p
            LEFT JOIN news_post_tags pt ON pt.post_id = p.id
            WHERE p.is_active = 1 AND p.post_type <> 'rss' AND p.id <> :id
              AND (pt.tag_id IN (SELECT tag_id FROM news_post_tags WHERE post_id = :id2)
                   OR p.category_id = :cat)
            ORDER BY p.published_at DESC LIMIT 4
        ");
        $r->execute([':id' => $post['id'], ':id2' => $post['id'], ':cat' => $post['category_id']]);
        $related = $r->fetchAll();
    } catch (PDOException $e) { /* skip */ }
}

// ── Live stock, so an article always routes to a money page ─────
$lots = [];
if (!$notFound && !$isSyndicated) {
    try {
        $lots = $pdo->query("
            SELECT a.id, a.item_name, a.image_url, a.year, a.start_price, a.status, a.end_time,
                   m.name AS make_name,
                   COALESCE((SELECT MAX(bid_amount) FROM bids WHERE auction_id = a.id), a.start_price) AS current_bid
            FROM auctions a LEFT JOIN makes m ON m.id = a.make_id
            WHERE a.status = 'active' AND (a.is_sold IS NULL OR a.is_sold = 0)
            ORDER BY a.end_time IS NULL, a.end_time ASC LIMIT 3
        ")->fetchAll();
    } catch (PDOException $e) { /* skip */ }
}

/**
 * Pull Q&A pairs out of the article body so the FAQPage schema is built
 * from text the reader can actually see — Google requires that, and it
 * means the schema can never drift from the page.
 */
function extractFaq(string $html): array {
    if (!preg_match_all('~<h3[^>]*>(.*?)</h3>\s*<p[^>]*>(.*?)</p>~is', $html, $m, PREG_SET_ORDER)) {
        return [];
    }
    $out = [];
    foreach ($m as $x) {
        $q = trim(html_entity_decode(strip_tags($x[1]), ENT_QUOTES, 'UTF-8'));
        $a = trim(html_entity_decode(strip_tags($x[2]), ENT_QUOTES, 'UTF-8'));
        // Only real questions, and only answers with some substance.
        if (str_ends_with($q, '?') && mb_strlen($a) > 40) {
            $out[] = ['q' => $q, 'a' => $a];
        }
    }
    return array_slice($out, 0, 10);
}

if (!$notFound) {
    $canonPath = 'news-post.php?slug=' . rawurlencode($post['slug']);
    $img       = $post['featured_image_url'] ?: SEO_OG_IMAGE;

    $schema = [
        seo_breadcrumbs(array_values(array_filter([
            ['name' => 'Guides & News', 'url' => 'news.php'],
            !empty($post['cat_slug']) ? ['name' => $post['cat_name'], 'url' => 'news.php?cat=' . $post['cat_slug']] : null,
            ['name' => $post['title'], 'url' => $canonPath],
        ]))),
        [
            '@context'         => 'https://schema.org',
            '@type'            => $post['post_type'] === 'review' ? 'Review' : 'Article',
            'headline'         => mb_substr($post['title'], 0, 110),
            'description'      => seo_text($post['meta_description'] ?: $post['excerpt'], 300),
            'image'            => $img,
            'datePublished'    => $post['published_at'] ? date('c', strtotime($post['published_at'])) : null,
            'dateModified'     => $post['updated_at'] ? date('c', strtotime($post['updated_at'])) : null,
            'author'           => ['@type' => 'Organization', 'name' => $post['source_name'] ?: SEO_SITE_NAME],
            'publisher'        => ['@id' => SEO_SITE_URL . '/#organization'],
            'mainEntityOfPage' => ['@type' => 'WebPage', '@id' => seo_url($canonPath)],
            'inLanguage'       => 'en-ZA',
        ],
    ];

    $faq = extractFaq((string)$post['content']);
    if (count($faq) >= 2) $schema[] = seo_faq_schema($faq);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<?php if ($notFound): ?>
<?php seo_head(['title' => 'Article not found', 'noindex' => true, 'canonical' => 'news.php']); ?>
<?php else: ?>
<?php seo_head([
    'title'       => $post['meta_title'] ?: $post['title'],
    'title_raw'   => (bool)$post['meta_title'],
    'description' => $post['meta_description'] ?: $post['excerpt'] ?: $post['title'],
    'canonical'   => $canonPath,
    'image'       => $img,
    'type'        => 'article',
    // Syndicated stubs are for readers, not for ranking.
    'noindex'     => $isSyndicated,
    'schema'      => $isSyndicated ? [] : $schema,
]); ?>
<?php endif; ?>
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
<style>
  .ar-wrap  { max-width:780px; margin:0 auto; padding:44px 0 60px; }
  .ar-hero  { width:100%; aspect-ratio:16/9; object-fit:cover; border-radius:14px; margin:22px 0 30px; }
  .ar-meta  { font-size:.85rem; color:var(--text-muted,#666); display:flex; flex-wrap:wrap; gap:14px; }
  .ar-body  { font-size:1.04rem; line-height:1.75; }
  .ar-body h2 { margin:2.1rem 0 .7rem; font-size:1.42rem; }
  .ar-body h3 { margin:1.5rem 0 .5rem; font-size:1.13rem; }
  .ar-body p  { margin:0 0 1.05rem; }
  .ar-body ul, .ar-body ol { margin:0 0 1.15rem; padding-left:1.4rem; line-height:1.85; }
  .ar-body a  { color:#005DDB; text-decoration:underline; }
  .ar-tags    { display:flex; flex-wrap:wrap; gap:8px; margin:34px 0; }
  .ar-tags a  { background:rgba(0,0,0,.05); border-radius:999px; padding:6px 14px;
                font-size:.85rem; text-decoration:none; color:inherit; }
  .ar-box     { border:1px solid rgba(0,0,0,.1); border-radius:14px; padding:24px; margin:34px 0; }
  .ar-rel     { display:grid; grid-template-columns:repeat(auto-fill,minmax(210px,1fr)); gap:18px; }
  .ar-rel a   { text-decoration:none; color:inherit; font-size:.9rem; line-height:1.4; }
  .ar-rel img { width:100%; aspect-ratio:16/9; object-fit:cover; border-radius:10px; margin-bottom:8px; }
  .ar-src     { background:#fff8e1; border:1px solid #ffe08a; border-radius:10px;
                padding:14px 18px; font-size:.9rem; margin:20px 0; }
</style>
</head>
<body>
<?php include __DIR__ . '/nav.php'; ?>

<div class="container">
<?php if ($notFound): ?>
  <div style="padding:80px 0;text-align:center;">
    <h1>Article not found</h1>
    <p>That article may have been moved or removed.</p>
    <p style="margin-top:20px;">
      <a class="btn btn-primary" href="news.php">All guides &amp; news</a>
      <a class="btn" href="auctions.php" style="margin-left:10px;">Live auctions</a>
    </p>
  </div>
<?php else: ?>
  <article class="ar-wrap">
    <nav class="ar-meta" style="margin-bottom:14px;" aria-label="Breadcrumb">
      <a href="news.php">Guides &amp; News</a>
      <?php if (!empty($post['cat_name'])): ?>
        &rsaquo; <a href="news.php?cat=<?= rawurlencode($post['cat_slug']) ?>"><?= htmlspecialchars($post['cat_name']) ?></a>
      <?php endif; ?>
    </nav>

    <h1><?= htmlspecialchars($post['title']) ?></h1>

    <div class="ar-meta" style="margin-top:12px;">
      <span><i class="far fa-calendar"></i>
        <?= $post['published_at'] ? date('j F Y', strtotime($post['published_at'])) : '' ?></span>
      <?php if (!empty($post['source_name'])): ?>
        <span><i class="far fa-user"></i> <?= htmlspecialchars($post['source_name']) ?></span>
      <?php endif; ?>
      <?php if (!empty($post['updated_at']) && strtotime($post['updated_at']) > strtotime($post['published_at'] ?: 'now') + 86400): ?>
        <span><i class="fas fa-rotate"></i> Updated <?= date('j M Y', strtotime($post['updated_at'])) ?></span>
      <?php endif; ?>
    </div>

    <?php if ($isSyndicated): ?>
      <p class="ar-src">
        <i class="fas fa-link"></i> This is a summary of an article published by
        <strong><?= htmlspecialchars($post['source_name'] ?: 'another publisher') ?></strong>.
        Follow the link below to read it in full at the source.
      </p>
    <?php endif; ?>

    <?php if (!empty($post['featured_image_url'])): ?>
      <img class="ar-hero" src="<?= htmlspecialchars($post['featured_image_url']) ?>"
           alt="<?= htmlspecialchars($post['title']) ?>" loading="eager" decoding="async">
    <?php endif; ?>

    <div class="ar-body"><?= $post['content'] ?></div>

    <?php if ($tags): ?>
      <div class="ar-tags">
        <?php foreach ($tags as $t): ?>
          <a href="tag.php?slug=<?= rawurlencode($t['slug']) ?>">#<?= htmlspecialchars($t['name']) ?></a>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>

    <?php if ($lots): ?>
      <div class="ar-box">
        <h3 style="margin-top:0;">On auction right now</h3>
        <div class="ar-rel">
          <?php foreach ($lots as $l): ?>
            <a href="auction.php?id=<?= (int)$l['id'] ?>">
              <?php if (!empty($l['image_url'])): ?>
                <img src="<?= htmlspecialchars($l['image_url']) ?>"
                     alt="<?= htmlspecialchars($l['item_name']) ?>" loading="lazy">
              <?php endif; ?>
              <strong><?= htmlspecialchars(($l['year'] && !str_contains($l['item_name'], (string)$l['year']))
                        ? $l['year'] . ' ' . $l['item_name'] : $l['item_name']) ?></strong><br>
              <span class="ar-meta">R<?= number_format((float)$l['current_bid'], 0, '.', ' ') ?></span>
            </a>
          <?php endforeach; ?>
        </div>
        <p style="margin:18px 0 0;">
          <a class="btn btn-primary" href="auctions.php">See every live lot</a>
          <a class="btn" href="register.php" style="margin-left:10px;">Register free to bid</a>
        </p>
      </div>
    <?php endif; ?>

    <?php if ($related): ?>
      <h3>Read next</h3>
      <div class="ar-rel">
        <?php foreach ($related as $r): ?>
          <a href="news-post.php?slug=<?= rawurlencode($r['slug']) ?>">
            <?php if (!empty($r['featured_image_url'])): ?>
              <img src="<?= htmlspecialchars($r['featured_image_url']) ?>"
                   alt="<?= htmlspecialchars($r['title']) ?>" loading="lazy">
            <?php endif; ?>
            <strong><?= htmlspecialchars($r['title']) ?></strong>
          </a>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </article>
<?php endif; ?>
</div>

<?php require __DIR__ . '/footer.php'; ?>
</body>
</html>
