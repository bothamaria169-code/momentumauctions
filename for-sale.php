<?php
/**
 * Area and budget pages for Google (see includes/seo-pages.php):
 *   /for-sale, /for-sale/bakkies, /for-sale/bakkies/polokwane, /for-sale/cars/under-100000
 * Live stock, how a buyer in that place gets it, what similar lots sold for, the questions
 * buyers ask, and an alert so nobody leaves empty-handed.
 */
require_once __DIR__ . '/config.php';
close_expired_auctions();

$typeSlug = strtolower(trim((string) input('type')));
$second = strtolower(trim((string) input('place')));

/* ---------------------------------------------------------------- the hub: every link */
if ($typeSlug === '') {
    $page_title = 'Vehicles for sale on auction — by area and budget';
    $page_description = 'Cars, bakkies, trucks, trailers, heavy and farm equipment on auction at ' . SITE_NAME
        . ' — for buyers on the West Rand, in Gauteng, all of South Africa and SADC. Browse by area or by budget.';
    $page_canonical = absolute_link(url('for-sale'));
    $active_nav = 'inventory';
    require __DIR__ . '/includes/header.php';
    ?>
<section class="page-banner"><div class="container">
    <div class="crumbs"><a href="<?= url('index.php') ?>">Home</a><span>For sale</span></div>
    <h1>Vehicles for sale — by area and budget</h1>
    <p>Everything stands in our auction warehouse in Randfontein. Bid online from anywhere; delivery is free in South Africa and quoted to SADC countries.</p>
</div></section>
<section class="section"><div class="container seo-hub">
    <?php foreach (SEO_TYPES as $type => [, $plural, , $budgets]): ?>
    <div class="form-card">
        <h2 class="mb-0"><a href="<?= e(seo_page_url($type)) ?>"><?= e($plural) ?> for sale</a></h2>
        <p class="help" style="margin:.6rem 0 .3rem">By budget</p>
        <div class="chips-row" style="flex-wrap:wrap"><?php foreach ($budgets as $b): ?><a class="chip" href="<?= e(seo_page_url($type, null, $b)) ?>">Under <?= e(seo_rand($b)) ?></a><?php endforeach; ?></div>
        <p class="help" style="margin:.6rem 0 .3rem">By area</p>
        <div class="chips-row" style="flex-wrap:wrap"><?php foreach (SEO_PLACES as $place => [$name]): ?><a class="chip" href="<?= e(seo_page_url($type, $place)) ?>"><?= e($name) ?></a><?php endforeach; ?></div>
    </div>
    <?php endforeach; ?>
</div></section>
<?php
    require __DIR__ . '/includes/footer.php';
    return;
}

/* ---------------------------------------------------------------- one page */
if (!isset(SEO_TYPES[$typeSlug])) {
    header('Location: ' . url('for-sale'), true, 301);
    exit;
}
[$category, $plural, $singular, $budgets] = SEO_TYPES[$typeSlug];
$place = null;
$under = null;
if ($second !== '') {
    if (preg_match('/^under-(\d{4,7})$/', $second, $m)) {
        $under = (int) $m[1];
    } elseif (isset(SEO_PLACES[$second])) {
        $place = SEO_PLACES[$second];
    } else {
        header('Location: ' . seo_page_url($typeSlug), true, 301);
        exit;
    }
}

// The stock: open for bids, coming up, or closed without a sale and buyable now.
$where = "v.status IN ('active','coming_soon','ended') AND NOT (v.status = 'ended' AND v.bid_count > 0)";
$params = [];
if ($category !== '') {
    $where .= ' AND v.category = ?';
    $params[] = $category;
}
$price = 'COALESCE(NULLIF(v.current_bid, 0), v.starting_bid)';
if ($under !== null) {
    $where .= " AND {$price} > 0 AND {$price} <= ?";
    $params[] = $under;
}
$page = max(1, (int) input('page', '1'));
$perPage = 24;
$count = db()->prepare("SELECT COUNT(*), MIN(NULLIF({$price}, 0)) FROM vehicles v WHERE {$where}");
$count->execute($params);
[$total, $from] = $count->fetch(PDO::FETCH_NUM);
$total = (int) $total;
$pages = max(1, (int) ceil($total / $perPage));
$page = min($page, $pages);
$lots = fetch_vehicles($where, $params, "v.status <> 'active', v.auction_ends_at IS NULL, v.auction_ends_at ASC", $perPage, ($page - 1) * $perPage);

$soldWhere = "v.status = 'sold'" . ($category !== '' ? ' AND v.category = ?' : '') . ($under !== null ? ' AND v.sold_price > 0 AND v.sold_price <= ?' : '');
$soldParams = array_values(array_filter([$category !== '' ? $category : null, $under], static fn($x) => $x !== null));
$sold = fetch_vehicles($soldWhere, $soldParams, 'COALESCE(v.sold_at, v.auction_ends_at) DESC', 4);

// Words for this page.
$placeName = $place[0] ?? null;
$kind = $place[1] ?? null;
$heading = match (true) {
    $under !== null => $plural . ' under ' . seo_rand($under),
    $kind === 'sadc' => $plural . ' for sale to ' . $placeName,
    $kind === 'near' => $plural . ' for sale in ' . $placeName,
    $kind === 'sa' => $plural . ' for sale — delivered to ' . $placeName,
    default => $plural . ' for sale',
};
$lede = match (true) {
    $under !== null => 'Every ' . $singular . ' on auction at ' . SITE_NAME . ' with a current bid or Pre-Auction price of ' . seo_rand($under) . ' or less. Bid what you want to pay — the auction decides the price.',
    $kind === 'sadc' => 'Buy ' . strtolower($plural) . ' from South Africa and have them delivered to ' . $placeName . '. Bid online from ' . $placeName . ', we help with the export paperwork and quote delivery per vehicle.',
    $kind === 'near' => strtolower($plural) === 'vehicles' ? 'Vehicles on auction every week, a short drive from ' . $placeName . '. View them at our warehouse in Randfontein and bid from your phone.'
        : $plural . ' on auction every week, a short drive from ' . $placeName . '. View them at our warehouse in Randfontein every ' . VIEWING_DAY . ' and bid from your phone.',
    $kind === 'sa' => $plural . ' on auction every week for buyers in ' . $placeName . ' and ' . $place[2] . '. Bid online, and we deliver to ' . $placeName . ' for free.',
    default => $plural . ' on auction every week at ' . SITE_NAME . ' — inspected, sold on timed online auctions, delivered free anywhere in South Africa and to SADC at a quoted cost.',
};
$faq = seo_faq($plural, $singular, $place);
$canonical = seo_page_url($typeSlug, $place ? $second : null, $under);

$page_title = $heading . ($under === null && $place === null ? ' on auction' : '') . ' | ' . SITE_NAME;
$page_description = ($total > 0 ? $total . ' ' . strtolower($plural) . ' available' . ($from ? ' from ' . seo_rand((int) $from) : '') . '. ' : '') . $lede;
$page_canonical = absolute_link($canonical);
$page_image = $lots ? absolute_link((string) media($lots[0]['cover'])) : null;
$page_schema = [
    breadcrumb_structured_data(array_values(array_filter([
        ['Home', 'index.php'], ['For sale', url('for-sale')], [$plural, seo_page_url($typeSlug)],
        $place || $under ? [$placeName ?? ('Under ' . seo_rand($under)), $canonical] : null,
    ]))),
    seo_faq_schema($faq),
];
$active_nav = 'inventory';
$watched = watched_ids(user_id());
require __DIR__ . '/includes/header.php';
?>
<section class="page-banner">
    <div class="container">
        <div class="crumbs">
            <a href="<?= url('index.php') ?>">Home</a>
            <span><a href="<?= url('for-sale') ?>">For sale</a></span>
            <?php if ($place || $under): ?><span><a href="<?= e(seo_page_url($typeSlug)) ?>"><?= e($plural) ?></a></span><span><?= e($placeName ?? 'Under ' . seo_rand($under)) ?></span>
            <?php else: ?><span><?= e($plural) ?></span><?php endif; ?>
        </div>
        <h1><?= e($heading) ?></h1>
        <p><?= e($lede) ?></p>
    </div>
</section>

<div class="trust-strip">
    <div class="container trust-items">
        <div class="trust-item"><i class="fa-solid fa-gavel"></i><div><strong><?= number_format($total) ?> available</strong><span>New auction every week</span></div></div>
        <?php if ($from): ?><div class="trust-item"><i class="fa-solid fa-tag"></i><div><strong>From <?= e(seo_rand((int) $from)) ?></strong><span>Current bids &amp; Pre-Auction</span></div></div><?php endif; ?>
        <div class="trust-item"><i class="fa-solid fa-truck-fast"></i><div><strong><?= $kind === 'sadc' ? 'Delivery to ' . e($placeName) : 'Free delivery' ?></strong><span><?= $kind === 'sadc' ? 'Quoted per vehicle' : 'Anywhere in South Africa' ?></span></div></div>
        <div class="trust-item"><i class="fa-solid fa-hand-holding-dollar"></i><div><strong>In-house finance</strong><span>No bank, no credit check</span></div></div>
    </div>
</div>

<section class="section">
    <div class="container">
        <?php if ($lots): ?>
            <div class="results-bar">
                <div><strong><?= number_format($total) ?></strong> <?= e(strtolower($plural)) ?><?= $under !== null ? ' under ' . e(seo_rand($under)) : '' ?></div>
                <a class="view-all" href="<?= url('inventory.php', array_filter(['category' => $category ?: null, 'price_max' => $under])) ?>">Search with filters</a>
            </div>
            <div class="vehicle-grid">
                <?php foreach ($lots as $v) { include __DIR__ . '/includes/vehicle-card.php'; } ?>
            </div>
            <?= pagination_links($page, $pages, ['type' => $typeSlug, 'place' => $second]) ?>
        <?php else: ?>
            <div class="empty-state">
                <i class="fa-solid fa-car-side"></i>
                <h3>Nothing <?= $under !== null ? 'in this budget' : 'here' ?> right now</h3>
                <p class="text-muted">New stock arrives every week. Set an alert below and we email you the day one comes in.</p>
                <div class="row" style="justify-content:center">
                    <a class="btn btn-brand mt-2" href="#alerts">Alert me</a>
                    <a class="btn btn-outline mt-2" href="<?= url('inventory.php') ?>">Browse all stock</a>
                </div>
            </div>
        <?php endif; ?>
    </div>
</section>

<?php if ($sold): ?>
<section class="section section-alt">
    <div class="container">
        <div class="section-head"><div><h2>Recently sold<?= $under !== null ? ' in this budget' : '' ?></h2>
            <p>Real <?= e(strtolower($plural)) ?> sold through our auctions<?= sold_prices_visible() ? ' — use the prices to judge what to bid' : ' — buyers keep coming back, so set an alert for the next one' ?>.</p></div>
            <a class="view-all" href="<?= url('sold.php') ?>">All sold vehicles</a></div>
        <div class="vehicle-grid"><?php foreach ($sold as $v) { include __DIR__ . '/includes/vehicle-card.php'; } ?></div>
    </div>
</section>
<?php endif; ?>

<section class="section" id="alerts">
    <div class="container content-grid" style="align-items:start">
        <div>
            <h2>Questions buyers<?= $placeName ? ' in ' . e($placeName) : '' ?> ask</h2>
            <div class="faq-list">
                <?php foreach ($faq as $i => [$q, $a]): ?><details<?= $i === 0 ? ' open' : '' ?>><summary><?= e($q) ?></summary><p><?= e($a) ?></p></details><?php endforeach; ?>
            </div>
            <div class="row mt-2">
                <a class="btn btn-brand" href="<?= url('register.php') ?>">Register free</a>
                <a class="btn btn-outline" target="_blank" rel="noopener" href="<?= e(whatsapp_url('Hi ' . SITE_NAME . ', I am ' . ($placeName ? 'in ' . $placeName . ' and ' : '') . 'looking for ' . ($under !== null ? 'a ' . $singular . ' under ' . seo_rand($under) : 'a ' . $singular) . '. What do you have?')) ?>"><i class="fa-brands fa-whatsapp"></i> WhatsApp us</a>
            </div>
        </div>
        <div class="stack">
            <?php
            $ceiling = $under !== null ? (array_values(array_filter(ALERT_BUDGETS, static fn($b) => $b >= $under))[0] ?? '') : '';
            $alert_defaults = array_filter(['category' => $category, 'max_price' => $ceiling]);
            $alert_heading = 'Email me when ' . a_or_an($singular) . ' ' . $singular . ($under !== null ? ' under ' . seo_rand($under) : '') . ' comes in';
            $alert_button = 'Alert me';
            require __DIR__ . '/includes/alert-form.php';
            ?>
        </div>
    </div>
</section>

<section class="section section-alt">
    <div class="container seo-links">
        <div><h3><?= e($plural) ?> by budget</h3><div class="chips-row" style="flex-wrap:wrap">
            <?php foreach ($budgets as $b): ?><a class="chip<?= $under === $b ? ' active' : '' ?>" href="<?= e(seo_page_url($typeSlug, null, $b)) ?>">Under <?= e(seo_rand($b)) ?></a><?php endforeach; ?></div></div>
        <div><h3><?= e($plural) ?> by area</h3><div class="chips-row" style="flex-wrap:wrap">
            <?php foreach (SEO_PLACES as $slug => [$name]): ?><a class="chip<?= $second === $slug ? ' active' : '' ?>" href="<?= e(seo_page_url($typeSlug, $slug)) ?>"><?= e($name) ?></a><?php endforeach; ?></div></div>
        <div><h3>Other vehicles<?= $placeName ? ' for ' . e($placeName) : '' ?></h3><div class="chips-row" style="flex-wrap:wrap">
            <?php foreach (SEO_TYPES as $t => [, $pl]): if ($t === $typeSlug) { continue; } ?><a class="chip" href="<?= e(seo_page_url($t, $place ? $second : null)) ?>"><?= e($pl) ?></a><?php endforeach; ?></div></div>
    </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
