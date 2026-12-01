<?php
/**
 * One buying guide: /guides/<slug> (rewritten here by .htaccess and router.php).
 * The guide, its FAQ, then the matching lots on auction — and Article, FAQPage and
 * BreadcrumbList structured data so it can earn rich results on Google.
 */
require_once __DIR__ . '/config.php';

$article = article_find((string) input('slug'), is_admin());
if (!$article) {
    http_response_code(404);
    require __DIR__ . '/404.php';
    exit;
}
if ($article['status'] === 'published' && !is_admin()) {
    db()->prepare('UPDATE blog_posts SET views = views + 1 WHERE id = ?')->execute([(int) $article['id']]);
}

$faq = json_decode((string) $article['faq_json'], true) ?: [];
$lots = article_lots($article);
$watched = watched_ids(user_id());
$canonical = absolute_link(article_url($article));
$published = $article['published_at'] ?? $article['created_at'];

$schema = [
    '@context' => 'https://schema.org',
    '@type' => 'Article',
    'headline' => $article['title'],
    'description' => $article['meta_description'] ?: $article['excerpt'],
    'datePublished' => date('c', strtotime((string) $published)),
    'dateModified' => date('c', strtotime((string) $article['updated_at'])),
    'mainEntityOfPage' => $canonical,
    'author' => ['@type' => 'Organization', 'name' => SITE_NAME, 'url' => absolute_url('')],
    'publisher' => ['@type' => 'Organization', 'name' => SITE_NAME, 'logo' => ['@type' => 'ImageObject', 'url' => absolute_link(asset('img/momentum-logo.png'))]],
] + ($article['image_url'] ? ['image' => [$article['image_url']]] : []);
$page_schema = ['<script type="application/ld+json">' . json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . '</script>'];
if ($faq) {
    $page_schema[] = '<script type="application/ld+json">' . json_encode([
        '@context' => 'https://schema.org',
        '@type' => 'FAQPage',
        'mainEntity' => array_map(static fn($item) => ['@type' => 'Question', 'name' => $item['q'],
            'acceptedAnswer' => ['@type' => 'Answer', 'text' => $item['a']]], $faq),
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . '</script>';
}
$page_schema[] = '<script type="application/ld+json">' . json_encode([
    '@context' => 'https://schema.org',
    '@type' => 'BreadcrumbList',
    'itemListElement' => [
        ['@type' => 'ListItem', 'position' => 1, 'name' => 'Home', 'item' => absolute_url('')],
        ['@type' => 'ListItem', 'position' => 2, 'name' => 'Buying guides', 'item' => absolute_link(url('guides'))],
        ['@type' => 'ListItem', 'position' => 3, 'name' => $article['title'], 'item' => $canonical],
    ],
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . '</script>';

$page_title = $article['meta_title'] ?: $article['title'];
$page_description = $article['meta_description'] ?: (string) $article['excerpt'];
$page_image = $article['image_url'] ?: null;
$page_canonical = $canonical;
$active_nav = 'news';
require __DIR__ . '/includes/header.php';
?>

<section class="page-banner guide-banner">
    <div class="container">
        <div class="crumbs"><a href="<?= url('index.php') ?>">Home</a><a href="<?= url('guides') ?>">Buying guides</a><span><?= e($article['title']) ?></span></div>
        <?php if ($article['status'] !== 'published'): ?><span class="status-tag">draft — only admins can see this</span><?php endif; ?>
        <h1><?= e($article['title']) ?></h1>
        <p class="guide-meta"><i class="fa-regular fa-calendar"></i> <?= e(format_datetime($published, 'j F Y')) ?> · <?= e(SITE_NAME) ?> buying guide</p>
    </div>
</section>

<section class="section">
    <div class="container guide-layout">
        <article class="guide-body">
            <?php if ($article['image_url']): ?>
                <figure class="guide-photo">
                    <img src="<?= e($article['image_url']) ?>" alt="<?= e((string) $article['image_alt']) ?>" width="1600" height="900">
                    <?php if ($credit = unsplash_credit_html($article['image_credit'], $article['image_credit_url'])): ?>
                        <figcaption><?= $credit ?></figcaption>
                    <?php endif; ?>
                </figure>
            <?php endif; ?>

            <div class="legal guide-text"><?= $article['body_html'] ?></div>

            <?php if ($faq): ?>
                <div class="guide-faq">
                    <h2>Frequently asked questions</h2>
                    <?php foreach ($faq as $item): ?>
                        <details>
                            <summary><?= e($item['q']) ?></summary>
                            <p><?= e($item['a']) ?></p>
                        </details>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </article>

        <aside class="guide-aside">
            <div class="panel">
                <div class="panel-head">Ready to bid?</div>
                <div class="panel-body">
                    <ul class="check-list">
                        <li><a href="<?= url('auctions.php') ?>">See the auctions running now</a></li>
                        <li><a href="<?= url('how-it-works.php') ?>">How bidding works</a></li>
                        <li><a href="<?= url('in-house-finance.php') ?>">Finance and in-house finance</a></li>
                        <li><a href="<?= url('pre-auction.php') ?>">Buy before the auction</a></li>
                    </ul>
                    <a class="btn btn-brand btn-block mt-2" href="<?= url('register.php') ?>"><i class="fa-solid fa-gavel"></i> Register to bid</a>
                    <a class="btn btn-outline btn-block mt-1" href="tel:<?= e(COMPANY_PHONE_INTL) ?>"><i class="fa-solid fa-phone"></i> <?= e(COMPANY_PHONE) ?></a>
                </div>
            </div>
        </aside>
    </div>
</section>

<?php if ($lots): ?>
<section class="section section-alt">
    <div class="container">
        <div class="section-head">
            <div>
                <span class="eyebrow"><i class="fa-solid fa-gavel"></i> On auction now</span>
                <h2>Vehicles you can bid on today</h2>
            </div>
            <a class="view-all" href="<?= url('inventory.php') ?>">All stock <i class="fa-solid fa-arrow-right"></i></a>
        </div>
        <div class="vehicle-grid">
            <?php foreach ($lots as $v) { include __DIR__ . '/includes/vehicle-card.php'; } ?>
        </div>
    </div>
</section>
<?php endif; ?>

<?php $more = array_values(array_filter(articles_latest(4), static fn($a) => (int) $a['id'] !== (int) $article['id'])); ?>
<?php if ($more): ?>
<section class="section">
    <div class="container">
        <h2>More buying guides</h2>
        <div class="news-grid">
            <?php foreach (array_slice($more, 0, 3) as $guide) { include __DIR__ . '/includes/guide-card.php'; } ?>
        </div>
    </div>
</section>
<?php endif; ?>

<?php require __DIR__ . '/includes/footer.php'; ?>
