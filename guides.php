<?php
/** Buying guides: /guides (rewritten here by .htaccess and router.php). */
require_once __DIR__ . '/config.php';

$perPage = 12;
$total = articles_count();
$pages = max(1, (int) ceil($total / $perPage));
$page = min(max(1, (int) input('page', '1')), $pages);
$guides = articles_latest($perPage, ($page - 1) * $perPage);

$page_title = 'Vehicle auction buying guides';
$page_description = 'Practical guides to buying cars, bakkies, trucks, trailers and plant on auction in South Africa: inspections, finance, bidding and delivery across SADC.';
$page_canonical = absolute_link(url('guides'));
$active_nav = 'news';
require __DIR__ . '/includes/header.php';
?>

<section class="page-banner">
    <div class="container">
        <div class="crumbs"><a href="<?= url('index.php') ?>">Home</a><span>Buying guides</span></div>
        <h1>Buying guides</h1>
        <p>How to buy well on auction — what to check, how to bid, finance and delivery — from the team at <?= e(SITE_NAME) ?>.</p>
    </div>
</section>

<section class="section">
    <div class="container">
        <?php if (!$guides): ?>
            <div class="empty-state">
                <i class="fa-solid fa-book-open"></i>
                <h3>The first guides are on their way</h3>
                <p class="text-muted">In the meantime, see how bidding works or browse the stock.</p>
                <div class="row" style="justify-content:center">
                    <a class="btn btn-outline" href="<?= url('how-it-works.php') ?>">How it works</a>
                    <a class="btn btn-brand" href="<?= url('inventory.php') ?>">Browse the stock</a>
                </div>
            </div>
        <?php else: ?>
            <div class="news-grid">
                <?php foreach ($guides as $guide) { include __DIR__ . '/includes/guide-card.php'; } ?>
            </div>
            <?= pagination_links($page, $pages) ?>
        <?php endif; ?>
    </div>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
