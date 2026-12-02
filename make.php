<?php
/**
 * A page per make, and per model within a make: /make/toyota and /make/toyota/hilux.
 *
 * Somebody who searches "Toyota Hilux auction South Africa" is looking for a page about
 * Hiluxes, not a filtered list with a question mark in the address. This gives them one,
 * with what we have open now, what the same model has fetched before, and the questions
 * a buyer asks before they bid.
 *
 * Reached through the rewrite in .htaccess, and directly as make.php?make=toyota.
 */
require_once __DIR__ . '/config.php';
close_expired_auctions();

$makeSlug = strtolower(trim((string) input('make')));
$modelSlug = strtolower(trim((string) input('model')));

if ($makeSlug === '') {
    redirect(url('inventory.php'));
}

// Match on the slug so "Mercedes-Benz" and "mercedes benz" both land here.
$all = db()->query("SELECT DISTINCT make FROM vehicles
    WHERE make <> '' AND status NOT IN ('draft','withdrawn')")->fetchAll(PDO::FETCH_COLUMN);
$make = null;
foreach ($all as $candidate) {
    if (slugify((string) $candidate) === $makeSlug) {
        $make = (string) $candidate;
        break;
    }
}
if ($make === null) {
    http_response_code(404);
    $page_title = 'Make not found';
    require __DIR__ . '/includes/header.php';
    echo '<section class="section"><div class="container"><div class="empty-state">'
        . '<i class="fa-solid fa-car-side"></i><h3>We have nothing by that make right now</h3>'
        . '<p class="text-muted">It may have sold, or we may simply not have one in at the moment.</p>'
        . '<a class="btn btn-brand mt-2" href="' . url('inventory.php') . '">Browse all stock</a>'
        . '</div></div></section>';
    require __DIR__ . '/includes/footer.php';
    exit;
}

$makeName = make_label($make);

// ── Models we have by this make ───────────────────────────────
$modelRows = db()->prepare("SELECT model, status, sold_price FROM vehicles
    WHERE make = ? AND status NOT IN ('draft','withdrawn')");
$modelRows->execute([$make]);
$families = [];
foreach ($modelRows->fetchAll() as $row) {
    $family = model_family($row['model']);
    if ($family === '') {
        continue;
    }
    $key = slugify($family);
    $families[$key] ??= ['name' => $family, 'open' => 0, 'sold' => 0, 'closed' => 0];
    if ($row['status'] === 'sold') {
        $families[$key]['sold']++;
    } elseif (in_array($row['status'], ['active', 'coming_soon'], true)) {
        $families[$key]['open']++;
    } else {
        // Closed below reserve. Still on the site, and still ours to sell: a lot that
        // closed without meeting its reserve can be bought outright before the next
        // auction, so it counts as stock, not as history.
        $families[$key]['closed']++;
    }
}
// Models we have in come first, then ones we can still sell, then ones we have only sold
// before — so the strip of links leads with the pages that have something to bid on.
uasort($families, static fn($a, $b) => [$b['open'], $b['closed'], $b['sold']]
    <=> [$a['open'], $a['closed'], $a['sold']]);

$model = null;
if ($modelSlug !== '' && isset($families[$modelSlug])) {
    $model = $families[$modelSlug]['name'];
} elseif ($modelSlug !== '') {
    // A model we have never had. Send both the visitor and the search engine to the
    // make, permanently, rather than show a 404.
    header('Location: ' . make_url($make), true, 301);
    exit;
}

// ── The stock itself ──────────────────────────────────────────
// "For sale" is wider than "open for bids": a lot whose auction closed below its reserve
// is still standing in the yard and can still be bought. Leaving those out emptied these
// pages a few days after every auction, which is exactly when somebody is searching for
// the model they just missed.
$forSale = "v.status IN ('active','coming_soon','ended')";
$biddable = "v.status IN ('active','coming_soon')";

$where = 'v.make = ?';
$params = [$make];
if ($model !== null) {
    $where .= ' AND v.model LIKE ?';
    $params[] = $model . '%';
}

$page = max(1, (int) input('page', '1'));
$perPage = 24;
$countStmt = db()->prepare("SELECT COUNT(*) FROM vehicles v WHERE {$where} AND {$forSale}");
$countStmt->execute($params);
$total = (int) $countStmt->fetchColumn();

$openStmt = db()->prepare("SELECT COUNT(*) FROM vehicles v WHERE {$where} AND {$biddable}");
$openStmt->execute($params);
$openCount = (int) $openStmt->fetchColumn();

$pages = max(1, (int) ceil($total / $perPage));
$page = min($page, $pages);

// Lots still taking bids first, then the ones that can be bought outright.
$open = fetch_vehicles("{$where} AND {$forSale}", $params,
    "v.status <> 'active', v.auction_ends_at IS NULL, v.auction_ends_at ASC", $perPage, ($page - 1) * $perPage);
$sold = fetch_vehicles("{$where} AND v.status = 'sold'", $params, 'COALESCE(v.sold_at, v.auction_ends_at) DESC', 8);

// ── What this make has fetched ────────────────────────────────
$priceStmt = db()->prepare("SELECT COUNT(*) lots, MIN(sold_price) low, MAX(sold_price) high,
        AVG(sold_price) average, MIN(year) oldest, MAX(year) newest
    FROM vehicles v WHERE {$where} AND v.status = 'sold' AND v.sold_price > 0");
$priceStmt->execute($params);
$prices = $priceStmt->fetch();

$rangeStmt = db()->prepare("SELECT MIN(COALESCE(current_bid, starting_bid)) low,
        MAX(COALESCE(current_bid, starting_bid)) high, AVG(mileage) mileage
    FROM vehicles v WHERE {$where} AND {$forSale}");
$rangeStmt->execute($params);
$range = $rangeStmt->fetch();

$watched = watched_ids(user_id());
$heading = $model !== null ? $makeName . ' ' . $model : $makeName;

$page_title = $heading . ' on auction';
$page_description = $total > 0
    ? "{$total} {$heading} lot" . ($total === 1 ? '' : 's') . ' available at ' . SITE_NAME
        . ($range && $range['low'] ? ', from ' . format_rand($range['low']) : '')
        . '. Bid online, view it on a ' . VIEWING_DAY . ' at our Randfontein warehouse, drive away once payment reflects.'
    : "{$heading} on auction at " . SITE_NAME . '. See what the model has fetched before, and tell us what you are after.';
$page_canonical = absolute_link(make_url($make, $model));
$page_image = $open ? absolute_link((string) media($open[0]['cover'])) : null;
$page_schema = [
    breadcrumb_structured_data(array_values(array_filter([
        ['Home', 'index.php'],
        ['Stock', 'inventory.php'],
        [$makeName, make_url($make)],
        $model !== null ? [$model, make_url($make, $model)] : null,
    ]))),
];
$active_nav = 'inventory';
require __DIR__ . '/includes/header.php';
?>

<section class="page-banner">
    <div class="container">
        <div class="crumbs">
            <a href="<?= url('index.php') ?>">Home</a>
            <span><a href="<?= url('inventory.php') ?>">Stock</a></span>
            <?php if ($model !== null): ?><span><a href="<?= e(make_url($make)) ?>"><?= e($makeName) ?></a></span><?php endif; ?>
            <span><?= e($model ?? $makeName) ?></span>
        </div>
        <h1><?= e($heading) ?> on auction</h1>
        <p>
            <?php if ($openCount > 0): ?>
                <?= number_format($openCount) ?> <?= e($heading) ?> lot<?= $openCount === 1 ? '' : 's' ?> open for bids right now<?php
                    if ($total > $openCount): ?>, and <?= number_format($total - $openCount) ?> more you can buy
                    outright without waiting for the next auction<?php endif; ?>.
                Every one is inspected, you can drive it at our Randfontein warehouse before the lot closes, and finance can be
                arranged on site.
            <?php elseif ($total > 0): ?>
                <?= number_format($total) ?> <?= e($heading) ?> lot<?= $total === 1 ? '' : 's' ?> in the yard, each one
                closed below its reserve and buyable outright today — no bidding, no waiting. Every one is inspected, you
                can drive it at our Randfontein warehouse, and finance can be arranged on site.
            <?php else: ?>
                We have no <?= e($heading) ?> in at the moment. New stock arrives every week — tell us what you are
                after and we will call you when one comes in.
            <?php endif; ?>
        </p>
    </div>
</section>

<div class="trust-strip">
    <div class="container trust-items">
        <div class="trust-item"><i class="fa-solid fa-gavel"></i><div>
            <strong><?= number_format($total) ?> available</strong>
            <span><?= $openCount > 0
                ? number_format($openCount) . ' open for bids now'
                : 'All buyable outright today' ?></span></div></div>
        <?php if ($range && $range['low'] !== null): ?>
            <div class="trust-item"><i class="fa-solid fa-tag"></i><div>
                <strong>From <?= e(format_rand($range['low'])) ?></strong>
                <span><?= $openCount > 0 ? 'Current asking bids' : 'Buy-it-now prices' ?></span></div></div>
        <?php endif; ?>
        <?php if ($prices && (int) $prices['lots'] > 0 && sold_prices_visible()): ?>
            <div class="trust-item"><i class="fa-solid fa-chart-line"></i><div>
                <strong><?= e(format_rand($prices['average'])) ?></strong><span>Average sold price</span></div></div>
            <div class="trust-item"><i class="fa-solid fa-circle-check"></i><div>
                <strong><?= number_format((int) $prices['lots']) ?> sold</strong><span>Through our auctions</span></div></div>
        <?php else: ?>
            <div class="trust-item"><i class="fa-solid fa-clipboard-check"></i><div>
                <strong>DEKRA inspected</strong><span>Report on every lot</span></div></div>
            <div class="trust-item"><i class="fa-solid fa-building-columns"></i><div>
                <strong>In-house finance</strong><span>No banks, no ITC checks</span></div></div>
        <?php endif; ?>
    </div>
</div>

<?php if (count($families) > 1): ?>
    <nav class="category-strip" aria-label="<?= e($makeName) ?> models">
        <div class="container chips-row">
            <a class="cat-pill<?= $model === null ? ' active' : '' ?>" href="<?= e(make_url($make)) ?>">
                All <?= e($makeName) ?> <small><?= array_sum(array_column($families, 'open')) ?></small>
            </a>
            <?php foreach (array_slice($families, 0, 18, true) as $key => $family): ?>
                <a class="cat-pill<?= $modelSlug === $key ? ' active' : '' ?>" href="<?= e(make_url($make, $family['name'])) ?>"
                   title="<?= $family['open'] > 0
                       ? e($family['open'] . ' open for bids')
                       : ($family['closed'] > 0
                           ? e($family['closed'] . ' you can buy outright today')
                           : e($family['sold'] . ' sold through us — see what they fetched')) ?>">
                    <?= e($family['name']) ?>
                    <small><?= $family['open'] > 0
                        ? (int) $family['open']
                        : ($family['closed'] > 0
                            ? (int) $family['closed']
                            : (int) $family['sold'] . ' sold') ?></small>
                </a>
            <?php endforeach; ?>
        </div>
    </nav>
<?php endif; ?>

<section class="section">
    <div class="container">
        <?php if ($open): ?>
            <div class="results-bar">
                <div><strong><?= number_format($total) ?></strong> <?= e($heading) ?>
                    <?= $openCount > 0 ? 'available' : 'to buy outright' ?></div>
                <a class="view-all" href="<?= url('inventory.php', ['make' => $make]) ?>">Search with filters</a>
            </div>
            <div class="vehicle-grid">
                <?php foreach ($open as $v) { include __DIR__ . '/includes/vehicle-card.php'; } ?>
            </div>
            <?= pagination_links($page, $pages, ['make' => $makeSlug, 'model' => $modelSlug]) ?>
        <?php else: ?>
            <div class="empty-state">
                <i class="fa-solid fa-car-side"></i>
                <h3>No <?= e($heading) ?> in at the moment</h3>
                <p class="text-muted">We run a new auction every week. Leave us your email below and we will tell you
                   the day one comes in.</p>
                <div class="row" style="justify-content:center">
                    <a class="btn btn-brand mt-2" href="#alerts">Email me when one comes in</a>
                    <a class="btn btn-outline mt-2" href="<?= url('inventory.php') ?>">Browse all stock</a>
                </div>
            </div>
        <?php endif; ?>
    </div>
</section>

<?php if ($sold): ?>
    <section class="section section-alt">
        <div class="container">
            <div class="section-head">
                <div>
                    <h2><?= sold_prices_visible() ? 'What a ' . e($heading) . ' has fetched' : e($heading) . ' units we have sold' ?></h2>
                    <?php if (!sold_prices_visible()): ?>
                    <p>Buyers keep coming back for this model. Set an alert so you hear first when the next one arrives.</p>
                    <?php else: ?>
                    <p>Real prices from our own auctions
                        <?php if ($prices && (int) $prices['lots'] > 1): ?>
                            — <?= number_format((int) $prices['lots']) ?> sold between
                            <?= e(format_rand($prices['low'])) ?> and <?= e(format_rand($prices['high'])) ?>.
                        <?php else: ?>
                            . Use them to judge what to bid.
                        <?php endif; ?>
                    </p>
                    <?php endif; ?>
                </div>
                <a class="view-all" href="<?= url('sold.php') ?>">All sold vehicles</a>
            </div>
            <div class="vehicle-grid">
                <?php foreach ($sold as $v) { include __DIR__ . '/includes/vehicle-card.php'; } ?>
            </div>
        </div>
    </section>
<?php endif; ?>

<section class="section" id="alerts">
    <div class="container content-grid" style="align-items:start">
        <div>
            <h2>Buying a <?= e($heading) ?> on auction</h2>
            <p>Every lot is sold on a timed online auction. Bidding closes at a published time, a bid in the last two
               minutes pushes that time out by two more, and the highest bid above the reserve wins.</p>
            <ul class="tick-list">
                <li><strong>Look before you bid.</strong> Viewing is every <?= e(VIEWING_DAY) ?>, <?= e(VIEWING_HOURS) ?>,
                    for registered bidders — come and drive it while the lot is still open.</li>
                <li><strong>Read the inspection report.</strong> Most lots carry a DEKRA grade; ask us for the full
                    report on any lot that does not.</li>
                <?php if (sold_prices_visible()): ?><li><strong>Know your ceiling.</strong> The prices above are what this model has actually fetched here.</li><?php endif; ?>
                <li><strong>We finance it ourselves.</strong> No bank, no credit check, no ITC — a deposit, a term and
                    the lot is yours.</li>
                <li><strong>No bids yet?</strong> Any lot that has not taken a bid can be bought outright at its
                    opening bid, without waiting for the auction.</li>
                <li><strong>Your registration has to be paid.</strong> Anyone can bid, but when a lot closes the
                    hammer falls on the highest bid from a bidder whose deposit is with us.</li>
            </ul>
            <div class="row mt-2">
                <a class="btn btn-brand" href="<?= url('how-it-works.php') ?>"><i class="fa-solid fa-circle-info"></i> How bidding works</a>
                <a class="btn btn-outline" href="<?= url('register.php') ?>">Register to bid</a>
            </div>
        </div>
        <div class="stack">
            <?php
            // Somebody on this page has already told us what they want by being here, so
            // the form arrives with the make and the model filled in. All we still need
            // is an email address.
            $alert_defaults = ['make' => $make, 'model' => $model ?? ''];
            $alert_heading = 'Email me when ' . a_or_an($heading) . ' ' . $heading . ' comes in';
            $alert_intro = 'New stock lands every week and the clean ones go quickly. Leave your address and we will '
                . 'write to you the day ' . a_or_an($heading) . ' ' . $heading . ' opens for bids — not before, and nothing else.';
            $alert_button = 'Watch for ' . a_or_an($heading) . ' ' . $heading;
            require __DIR__ . '/includes/alert-form.php';
            ?>
            <div class="panel">
                <div class="panel-head dark">Would rather talk to somebody?</div>
                <div class="panel-body stack">
                    <p class="mb-0">Tell us the model, the year and your budget and we will call you when one comes
                       through — often before it reaches the website.</p>
                    <a class="btn btn-outline btn-block" href="<?= url('contact.php', ['subject' => 'Buy A Vehicle']) ?>">
                        <i class="fa-solid fa-envelope"></i> Tell us what you want
                    </a>
                    <a class="btn btn-outline btn-block" target="_blank" rel="noopener"
                       href="<?= e(whatsapp_url('Hi ' . SITE_NAME . ', I am looking for a ' . $heading . '. What do you have?')) ?>">
                        <i class="fa-brands fa-whatsapp"></i> WhatsApp us
                    </a>
                    <?php if (SHOW_SOLD_PRICES): ?>
                    <a class="btn btn-outline btn-block" href="<?= e(url('price-guide.php', ['make' => $makeSlug, 'model' => $modelSlug])) ?>">
                        <i class="fa-solid fa-chart-line"></i> What <?= e(a_or_an($heading) . ' ' . $heading) ?> sells for
                    </a>
                    <?php endif; ?>
                    <?php if (count($families) > 1): ?>
                        <hr class="divider">
                        <strong>Other <?= e($makeName) ?> models</strong>
                        <div class="chips-row" style="flex-wrap:wrap">
                            <?php foreach (array_slice($families, 0, 10, true) as $key => $family): ?>
                                <?php if ($key !== $modelSlug): ?>
                                    <a class="chip" href="<?= e(make_url($make, $family['name'])) ?>"><?= e($family['name']) ?></a>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
