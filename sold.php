<?php
/**
 * Sold vehicles — the sales history, open to everyone.
 * Lots stay visible after they sell, marked SOLD, with the price they fetched.
 */
require_once __DIR__ . '/config.php';
close_expired_auctions();

$category = isset(CATEGORIES[input('category')]) ? input('category') : '';
$group = isset(CATEGORY_GROUPS[input('group')]) ? input('group') : category_group_of($category);
$via = isset(SOLD_VIA[input('via')]) ? input('via') : '';
$page = max(1, (int) input('page', '1'));
$perPage = 24;

$where = "v.status = 'sold'";
$params = [];
if ($category !== '') {
    $where .= ' AND v.category = ?';
    $params[] = $category;
} elseif ($group !== '') {
    $where .= ' AND ' . category_group_sql($group);
}
if ($via !== '') {
    // Lots sold before we started recording the route went through the auction.
    $where .= $via === 'auction' ? " AND (v.sold_via = ? OR v.sold_via IS NULL)" : ' AND v.sold_via = ?';
    $params[] = $via;
}

$total = (int) (static function (string $where, array $params): int {
    $stmt = db()->prepare("SELECT COUNT(*) FROM vehicles v WHERE {$where}");
    $stmt->execute($params);
    return (int) $stmt->fetchColumn();
})($where, $params);

$pages = max(1, (int) ceil($total / $perPage));
$page = min($page, $pages);
$sold = fetch_vehicles($where, $params, 'COALESCE(v.sold_at, v.auction_ends_at) DESC, v.id DESC', $perPage, ($page - 1) * $perPage);

$summary = db()->query("SELECT COUNT(*) AS lots, COUNT(DISTINCT make) AS makes,
        SUM(COALESCE(sold_at, auction_ends_at) >= DATE_SUB(NOW(), INTERVAL 30 DAY)) AS recent
    FROM vehicles WHERE status = 'sold'")->fetch();
$byCategory = [];
foreach (db()->query("SELECT category, COUNT(*) n FROM vehicles WHERE status = 'sold' GROUP BY category") as $row) {
    $byCategory[$row['category']] = (int) $row['n'];
}
$byRoute = array_fill_keys(array_keys(SOLD_VIA), 0);
foreach (db()->query("SELECT COALESCE(sold_via, 'auction') AS via, COUNT(*) n
    FROM vehicles WHERE status = 'sold' GROUP BY COALESCE(sold_via, 'auction')") as $row) {
    if (isset($byRoute[$row['via']])) {
        $byRoute[$row['via']] = (int) $row['n'];
    }
}
$watched = watched_ids(user_id());

$page_title = 'Sold vehicles';
$page_description = 'Vehicles already sold at ' . SITE_NAME . ' — cars, bakkies, trucks, trailers and plant, found new owners through our weekly online auctions.';
$active_nav = 'sold';
require __DIR__ . '/includes/header.php';
?>

<section class="page-banner">
    <div class="container">
        <div class="crumbs"><a href="<?= url('index.php') ?>">Home</a><span>Sold vehicles</span></div>
        <h1>Recently sold at Momentum</h1>
        <?php if (SHOW_SOLD_PRICES): ?>
        <p>Every lot we have sold stays on the site with the price it fetched. Use it to see what the market is paying
           before you bid on something similar — or open the <a href="<?= url('price-guide.php') ?>">sold price
           guide</a>, which works the same figures out by make, model, year and mileage for you.</p>
        <?php else: ?>
        <p>Vehicles that found new owners through <?= e(SITE_NAME) ?>. Stock moves fast — bid on the next one before it is gone.</p>
        <?php endif; ?>
    </div>
</section>

<div class="trust-strip">
    <div class="container trust-items">
        <div class="trust-item"><i class="fa-solid fa-circle-check"></i><div><strong><?= number_format((int) site_stats()['sold']) ?> sold</strong><span>Vehicles sold since <?= COMPANY_FOUNDED ?></span></div></div>
        <div class="trust-item"><i class="fa-solid fa-tags"></i><div><strong><?= number_format((int) $summary['makes']) ?> makes</strong><span>From hatchbacks to plant</span></div></div>
        <div class="trust-item"><i class="fa-solid fa-calendar-check"></i><div><strong><?= number_format((int) $summary['recent']) ?></strong><span>Sold in the last 30 days</span></div></div>
        <div class="trust-item"><i class="fa-solid fa-award"></i><div><strong>Since <?= COMPANY_FOUNDED ?></strong><span><?= (int) date('Y') - COMPANY_FOUNDED ?> years on the floor</span></div></div>
    </div>
</div>

<nav class="category-strip" aria-label="Filter sold vehicles">
    <div class="container">
        <?= category_group_tabs('sold.php', ['group' => $group, 'category' => $category, 'via' => $via ?: null], $byCategory) ?>
    </div>
</nav>

<?php if (array_sum($byRoute) > 0): ?>
    <nav class="category-strip" aria-label="Filter by how each lot sold">
        <div class="container chips-row">
            <a class="cat-pill<?= $via === '' ? ' active' : '' ?>" href="<?= url('sold.php', ['group' => $group ?: null, 'category' => $category]) ?>">
                Every route <small><?= array_sum($byRoute) ?></small>
            </a>
            <?php foreach (SOLD_VIA as $key => [$label, $icon, $note]): ?>
                <?php if ($byRoute[$key] > 0): ?>
                    <a class="cat-pill<?= $via === $key ? ' active' : '' ?>" title="<?= e($note) ?>"
                       href="<?= url('sold.php', ['group' => $group ?: null, 'category' => $category, 'via' => $key]) ?>">
                        <i class="fa-solid <?= e($icon) ?>"></i> <?= e($label) ?> <small><?= $byRoute[$key] ?></small>
                    </a>
                <?php endif; ?>
            <?php endforeach; ?>
        </div>
    </nav>
<?php endif; ?>

<?php require __DIR__ . '/includes/winners-strip.php'; ?>

<section class="section">
    <div class="container">
        <?php if (!$sold): ?>
            <div class="empty-state">
                <i class="fa-solid fa-gavel"></i>
                <h3>No sold vehicles to show yet</h3>
                <p class="text-muted">As soon as a lot sells it appears here.</p>
                <a class="btn btn-brand mt-2" href="<?= url('inventory.php') ?>">See what is on auction now</a>
            </div>
        <?php else: ?>
            <div class="results-bar">
                <div><strong><?= number_format($total) ?></strong> sold <?= $category !== '' ? e(strtolower(category_label($category))) : ($group !== '' ? e(strtolower(CATEGORY_GROUPS[$group][0])) : 'vehicles') ?><?= $via !== '' ? ' &middot; ' . e(strtolower(SOLD_VIA[$via][0])) : '' ?></div>
                <a class="view-all" href="<?= url('inventory.php', ['group' => $group ?: null, 'category' => $category ?: null]) ?>">Browse what is still open</a>
            </div>
            <div class="vehicle-grid">
                <?php foreach ($sold as $v) { include __DIR__ . '/includes/vehicle-card.php'; } ?>
            </div>
            <?= pagination_links($page, $pages, ['group' => $group, 'category' => $category, 'via' => $via]) ?>
        <?php endif; ?>
    </div>
</section>

<section class="section section-alt">
    <div class="container content-grid" style="align-items:center">
        <div>
            <h2>Did you buy from Momentum?</h2>
            <p>Tell the next buyer how it went. Reviews are checked by our team before they appear on the site, and you
               can keep it to a sentence if that is all you have time for.</p>
            <a class="btn btn-brand" href="<?= url('testimonials.php') ?>#write"><i class="fa-solid fa-star"></i> Write a review</a>
        </div>
        <div class="panel">
            <div class="panel-head">Looking for something similar?</div>
            <div class="panel-body stack">
                <p class="mb-0">We run a new online auction every week. Tell us what you are after and we will email you
                   the day one comes in.</p>
                <a class="btn btn-brand btn-block" href="<?= url('alerts.php') ?>"><i class="fa-solid fa-bell"></i> Set a vehicle alert</a>
                <?php if (SHOW_SOLD_PRICES): ?><a class="btn btn-outline btn-block" href="<?= url('price-guide.php') ?>"><i class="fa-solid fa-chart-line"></i> Sold price guide</a><?php endif; ?>
                <a class="btn btn-outline btn-block" href="<?= url('contact.php', ['subject' => 'Buy A Vehicle']) ?>">Ask our team</a>
                <a class="btn btn-outline btn-block" href="<?= e(whatsapp_url('Hi ' . SITE_NAME . ', I am looking for a vehicle. Can you help?')) ?>" target="_blank" rel="noopener"><i class="fa-brands fa-whatsapp"></i> WhatsApp us</a>
            </div>
        </div>
    </div>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
