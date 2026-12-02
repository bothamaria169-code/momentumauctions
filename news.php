<?php
/**
 * Latest automotive news, gathered from South African motoring publishers' own RSS feeds.
 * Headlines, short excerpts and preview images only — every card links to the publisher.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/news.php';

if (!news_enabled()) {
    http_response_code(404);
    $page_title = 'Auto news';
    require __DIR__ . '/includes/header.php';
    echo '<section class="section"><div class="container"><div class="empty-state">'
        . '<i class="fa-solid fa-newspaper"></i><h3>The news section is switched off</h3>'
        . '<p class="text-muted">Please check back later.</p></div></div></section>';
    require __DIR__ . '/includes/footer.php';
    exit;
}

news_maybe_refresh();

$perPage = news_page_count();
$total = news_count();
$pages = max(1, (int) ceil($total / $perPage));
$page = min(max(1, (int) input('page', '1')), $pages);
$articles = news_latest($perPage, ($page - 1) * $perPage);

$sources = [];
if (has_tables('news_articles')) {
    foreach (db()->query("SELECT source, COUNT(*) n FROM news_articles WHERE status = 'visible' GROUP BY source ORDER BY n DESC") as $row) {
        $sources[] = $row['source'];
    }
}

$page_title = 'Auto news';
$page_description = 'The latest South African motoring news: new models, pricing, industry news and buying advice, gathered from the country\'s motoring publishers.';
$active_nav = 'news';
require __DIR__ . '/includes/header.php';
?>

<section class="page-banner">
    <div class="container">
        <div class="crumbs"><a href="<?= url('index.php') ?>">Home</a><span>Auto news</span></div>
        <h1>Latest automotive news</h1>
        <p>New models, pricing, industry news and buying advice from South Africa's motoring press,
           updated automatically through the day.</p>
    </div>
</section>

<section class="section">
    <div class="container">
        <?php if (!$articles): ?>
            <div class="empty-state">
                <i class="fa-solid fa-newspaper"></i>
                <h3>No articles yet</h3>
                <p class="text-muted">The news feed has not been read yet. An admin can fetch it from
                   Admin &rarr; Auto news.</p>
                <a class="btn btn-brand mt-2" href="<?= url('inventory.php') ?>">Browse the stock instead</a>
            </div>
        <?php else: ?>
            <?php $guides = articles_latest(3); ?>
            <?php if ($guides): ?>
                <div class="section-head">
                    <div><span class="eyebrow"><i class="fa-solid fa-book-open"></i> From the Momentum team</span><h2>Buying guides</h2></div>
                    <a class="view-all" href="<?= url('guides') ?>">All guides <i class="fa-solid fa-arrow-right"></i></a>
                </div>
                <div class="news-grid mb-3">
                    <?php foreach ($guides as $guide) { include __DIR__ . '/includes/guide-card.php'; } ?>
                </div>
                <h2>Motoring news</h2>
            <?php endif; ?>
            <div class="results-bar">
                <div><strong><?= number_format($total) ?></strong> articles<?= $sources ? ' from ' . e(implode(', ', $sources)) : '' ?></div>
                <span class="news-credit">Headlines and summaries only &mdash; each article opens on the publisher's own site.</span>
            </div>
            <div class="news-grid">
                <?php foreach ($articles as $article) { include __DIR__ . '/includes/news-card.php'; } ?>
            </div>
            <?= pagination_links($page, $pages) ?>
        <?php endif; ?>
    </div>
</section>

<section class="section section-alt">
    <div class="container content-grid" style="align-items:center">
        <div>
            <h2>Reading up before you bid?</h2>
            <p>Use the news to see where prices are heading, then put it to work: every lot on our floor
               is inspected, and anything that has not taken a bid yet can be bought outright at its
               opening bid.</p>
            <div class="row">
                <a class="btn btn-brand" href="<?= url('inventory.php') ?>"><i class="fa-solid fa-magnifying-glass"></i> Browse the stock</a>
                <a class="btn btn-outline" href="<?= url('sold.php') ?>">See what has sold</a>
            </div>
        </div>
        <div class="panel">
            <div class="panel-head">About these articles</div>
            <div class="panel-body">
                <p>We show the headline, a short summary and the publisher's own preview image, with a link
                   to the full article on their site. Copyright in each article stays with the publisher
                   that wrote it<?= $sources ? ': ' . e(implode(', ', $sources)) : '' ?>.</p>
                <p class="help mb-0">Updated automatically every <?= (int) round(news_interval_minutes() / 60) >= 1
                    ? (int) round(news_interval_minutes() / 60) . ' hour' . ((int) round(news_interval_minutes() / 60) === 1 ? '' : 's')
                    : news_interval_minutes() . ' minutes' ?>.
                   <?php if (news_last_refresh() > 0): ?>Last checked <?= e(format_datetime(date('Y-m-d H:i:s', news_last_refresh()))) ?>.<?php endif; ?>
                </p>
            </div>
        </div>
    </div>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
