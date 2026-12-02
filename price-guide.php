<?php
/**
 * The sold price guide: what a model actually fetches on our floor.
 *
 * "What is a 2018 Hilux worth?" is the question every buyer asks before they bid, and
 * the honest answer is not a dealer's asking price — it is what the last few sold for
 * under the hammer. Nobody in the South African auction trade publishes that, and we
 * already have it: every lot stays on the site after it sells, with its price on it.
 *
 * Three views, all of them from the same set of sold lots:
 *   price-guide.php                        the makes we have sold enough of
 *   price-guide.php?make=toyota            the models within one make
 *   price-guide.php?make=toyota&model=hilux   the guide itself
 *
 * A make or model with fewer than three sales is left out rather than shown with a
 * single price next to it, because one sale says nothing and reads as noise. Those
 * addresses send the visitor up a level instead of showing them an empty page.
 */
require_once __DIR__ . '/config.php';

// Sold prices are private: buyers who land here (old links, search results) go to Sold vehicles.
if (!sold_prices_visible()) {
    header('Location: ' . url('sold.php'), true, 301);
    exit;
}
close_expired_auctions();

$makeSlug = strtolower(trim((string) input('make')));
$modelSlug = strtolower(trim((string) input('model')));

// Every lot we have sold for a known price. The grouping is done here rather than in SQL
// because a model family — "Hilux" out of "Hilux 2.8 GD-6 Legend RS 4x4" — is worked out
// in PHP, and the counts have to match the ones on the make pages exactly.
$soldLots = db()->query("SELECT v.id, v.slug, v.make, v.model, v.year, v.mileage, v.category,
        v.dekra_grade, v.sold_price, v.sold_via, COALESCE(v.sold_at, v.auction_ends_at) AS sold_on
    FROM vehicles v
    WHERE v.status = 'sold' AND v.sold_price > 0
    ORDER BY COALESCE(v.sold_at, v.auction_ends_at) DESC, v.id DESC")->fetchAll();

$byMake = [];
foreach ($soldLots as $lot) {
    $slug = slugify((string) $lot['make']);
    $byMake[$slug] ??= ['make' => (string) $lot['make'], 'lots' => [], 'models' => []];
    $byMake[$slug]['lots'][] = $lot;

    $family = model_family((string) $lot['model']);
    if ($family === '') {
        continue;
    }
    $familySlug = slugify($family);
    $byMake[$slug]['models'][$familySlug] ??= ['name' => $family, 'lots' => []];
    $byMake[$slug]['models'][$familySlug]['lots'][] = $lot;
}

/** Low, average and high across a set of sold lots. */
$figures = static function (array $lots): array {
    $prices = [];
    foreach ($lots as $lot) {
        $prices[] = (float) $lot['sold_price'];
    }
    sort($prices);
    $count = count($prices);
    return [
        'lots'    => $count,
        'low'     => $count ? $prices[0] : 0.0,
        'high'    => $count ? $prices[$count - 1] : 0.0,
        'average' => $count ? array_sum($prices) / $count : 0.0,
    ];
};

/** The sold lots of this make, or of one model within it, sorted newest sale first. */
$enough = static fn(array $lots): bool => count($lots) >= PRICE_GUIDE_MIN_SOLD;

// ── Which view are we on ──────────────────────────────────────
$make = $byMake[$makeSlug] ?? null;
$model = $make !== null ? ($make['models'][$modelSlug] ?? null) : null;

if ($makeSlug !== '' && ($make === null || !$enough($make['lots']))) {
    // Not enough sales of this make to say anything. Send them to the list of the makes
    // we can speak for, permanently, rather than show a page with nothing on it.
    header('Location: ' . url('price-guide.php'), true, 301);
    exit;
}
if ($modelSlug !== '' && ($model === null || !$enough($model['lots']))) {
    header('Location: ' . url('price-guide.php', ['make' => $makeSlug]), true, 301);
    exit;
}

$lots = $model !== null ? $model['lots'] : ($make !== null ? $make['lots'] : $soldLots);
$stats = $figures($lots);
$makeName = $make !== null ? make_label($make['make']) : '';
$heading = $model !== null ? $makeName . ' ' . $model['name'] : $makeName;

// The makes and models worth a page of their own, busiest first.
$guideMakes = array_filter($byMake, static fn(array $row): bool => $enough($row['lots']));
uasort($guideMakes, static fn(array $a, array $b): int => count($b['lots']) <=> count($a['lots']));
$guideModels = $make !== null
    ? array_filter($make['models'], static fn(array $row): bool => $enough($row['lots']))
    : [];
uasort($guideModels, static fn(array $a, array $b): int => count($b['lots']) <=> count($a['lots']));

// ── How the price moves with mileage and with year ────────────
/**
 * Mileage bands that suit the stock in front of us: 50 000 km steps for a car, far
 * bigger ones for a truck that has 900 000 km on it.
 *
 * @return list<array{0: int, 1: int, 2: string}>
 */
$mileageBands = static function (array $lots): array {
    $highest = 0;
    foreach ($lots as $lot) {
        $highest = max($highest, (int) $lot['mileage']);
    }
    if ($highest <= 0) {
        return [];
    }
    $step = max(50000, (int) (ceil($highest / 5 / 50000) * 50000));
    $bands = [];
    for ($i = 0; $i < 5; $i++) {
        $from = $i * $step;
        $to = $i === 4 ? 0 : ($i + 1) * $step;   // the last band is open ended
        $bands[] = [$from, $to, $i === 0
            ? 'Under ' . format_km($step)
            : ($to === 0 ? 'Over ' . format_km($from) : format_number($from) . ' – ' . format_km($to))];
    }
    return $bands;
};

$byMileage = [];
foreach ($mileageBands($lots) as [$from, $to, $label]) {
    $band = array_filter($lots, static fn(array $lot): bool
        => (int) $lot['mileage'] > 0 && (int) $lot['mileage'] >= $from && ($to === 0 || (int) $lot['mileage'] < $to));
    if ($band) {
        $byMileage[$label] = $figures($band);
    }
}

$byYear = [];
foreach ($lots as $lot) {
    if ((int) $lot['year'] > 0) {
        $byYear[(int) $lot['year']][] = $lot;
    }
}
krsort($byYear);
$byYear = array_map($figures, $byYear);

$byRoute = [];
foreach (SOLD_VIA as $key => [$label, $icon, $note]) {
    $route = array_filter($lots, static fn(array $lot): bool => (string) ($lot['sold_via'] ?: 'auction') === $key);
    if ($route) {
        $byRoute[$key] = ['label' => $label, 'icon' => $icon, 'note' => $note, 'figures' => $figures($route)];
    }
}

// The tallest bar on either table, so the two read against their own scale.
$topAverage = max(array_merge([1.0], array_column($byYear, 'average'), array_column($byMileage, 'average')));

// What we have open right now, so somebody who has just read the prices can go and bid.
$openNow = 0;
if ($make !== null) {
    $where = 'make = ?';
    $params = [$make['make']];
    if ($model !== null) {
        $where .= ' AND model LIKE ?';
        $params[] = addcslashes($model['name'], '%_\\') . '%';
    }
    $openStmt = db()->prepare("SELECT COUNT(*) FROM vehicles WHERE {$where} AND status IN ('active','coming_soon')");
    $openStmt->execute($params);
    $openNow = (int) $openStmt->fetchColumn();
}

$page_title = $make !== null ? 'What ' . a_or_an($heading) . ' ' . $heading . ' sells for' : 'Sold price guide';
$page_description = $make !== null
    ? 'What ' . a_or_an($heading) . ' ' . $heading . ' fetches on auction in South Africa: ' . $stats['lots'] . ' sold at '
        . SITE_NAME . ' between ' . format_rand($stats['low']) . ' and ' . format_rand($stats['high'])
        . ', average ' . format_rand($stats['average']) . ', with how the price moves by year and mileage.'
    : 'What vehicles actually fetch on auction in South Africa — real hammer prices from '
        . count($soldLots) . ' lots sold at ' . SITE_NAME . ', by make, model, year and mileage.';
$page_canonical = absolute_link(url('price-guide.php', array_filter(['make' => $makeSlug, 'model' => $modelSlug])));
$page_schema = [
    breadcrumb_structured_data(array_values(array_filter([
        ['Home', 'index.php'],
        ['Sold price guide', url('price-guide.php')],
        $make !== null ? [$makeName, url('price-guide.php', ['make' => $makeSlug])] : null,
        $model !== null ? [$model['name'], url('price-guide.php', ['make' => $makeSlug, 'model' => $modelSlug])] : null,
    ]))),
];
$active_nav = 'sold';
require __DIR__ . '/includes/header.php';
?>

<section class="page-banner">
    <div class="container">
        <div class="crumbs">
            <a href="<?= url('index.php') ?>">Home</a>
            <?php if ($make !== null): ?>
                <span><a href="<?= url('price-guide.php') ?>">Sold price guide</a></span>
                <?php if ($model !== null): ?>
                    <span><a href="<?= url('price-guide.php', ['make' => $makeSlug]) ?>"><?= e($makeName) ?></a></span>
                <?php endif; ?>
                <span><?= e($model !== null ? $model['name'] : $makeName) ?></span>
            <?php else: ?>
                <span>Sold price guide</span>
            <?php endif; ?>
        </div>
        <h1><?= $make !== null ? 'What ' . e(a_or_an($heading) . ' ' . $heading) . ' sells for' : 'Sold price guide' ?></h1>
        <p>
            <?php if ($make !== null): ?>
                Hammer prices from our own auction floor — <?= number_format($stats['lots']) ?>
                <?= e($heading) ?> lot<?= $stats['lots'] === 1 ? '' : 's' ?> sold, what each one fetched, and how the
                price moves with the year and the kilometres. No asking prices, no trade book: what buyers paid.
            <?php else: ?>
                What vehicles actually fetch under the hammer, worked out from every lot we have sold. Pick a make to
                see the models, the low and the high, and how much a year or a hundred thousand kilometres is worth.
            <?php endif; ?>
        </p>
    </div>
</section>

<?php if ($make !== null): ?>
    <div class="trust-strip">
        <div class="container trust-items">
            <div class="trust-item"><i class="fa-solid fa-circle-check"></i><div>
                <strong><?= number_format($stats['lots']) ?> sold</strong><span>Through our auctions</span></div></div>
            <div class="trust-item"><i class="fa-solid fa-arrow-down"></i><div>
                <strong><?= e(format_rand($stats['low'])) ?></strong><span>Lowest it has gone for</span></div></div>
            <div class="trust-item"><i class="fa-solid fa-equals"></i><div>
                <strong><?= e(format_rand($stats['average'])) ?></strong><span>Average sold price</span></div></div>
            <div class="trust-item"><i class="fa-solid fa-arrow-up"></i><div>
                <strong><?= e(format_rand($stats['high'])) ?></strong><span>Highest it has gone for</span></div></div>
        </div>
    </div>
<?php endif; ?>

<?php if ($guideModels && $make !== null): ?>
    <nav class="category-strip" aria-label="<?= e($makeName) ?> models with sold prices">
        <div class="container chips-row">
            <a class="cat-pill<?= $model === null ? ' active' : '' ?>" href="<?= url('price-guide.php', ['make' => $makeSlug]) ?>">
                All <?= e($makeName) ?> <small><?= count($make['lots']) ?></small>
            </a>
            <?php foreach ($guideModels as $key => $row): ?>
                <a class="cat-pill<?= $modelSlug === $key ? ' active' : '' ?>"
                   href="<?= e(url('price-guide.php', ['make' => $makeSlug, 'model' => $key])) ?>">
                    <?= e($row['name']) ?> <small><?= count($row['lots']) ?></small>
                </a>
            <?php endforeach; ?>
        </div>
    </nav>
<?php endif; ?>

<?php if ($make === null): ?>
    <section class="section">
        <div class="container">
            <?php if (!$guideMakes): ?>
                <div class="empty-state">
                    <i class="fa-solid fa-chart-line"></i>
                    <h3>The guide is still filling up</h3>
                    <p class="text-muted">A make appears here once we have sold <?= PRICE_GUIDE_MIN_SOLD ?> or more of
                       them, so that the figures mean something. In the meantime every lot we have sold is on the sold
                       page with the price it fetched.</p>
                    <a class="btn btn-brand mt-2" href="<?= url('sold.php') ?>">See the sold vehicles</a>
                </div>
            <?php else: ?>
                <div class="results-bar">
                    <div>
                        <h2>Pick a make</h2>
                        <span class="text-muted"><?= count($guideMakes) ?> makes with enough sales to go on, out of
                            <?= number_format(count($soldLots)) ?> lots sold</span>
                    </div>
                    <a class="view-all" href="<?= url('sold.php') ?>">Every sold vehicle</a>
                </div>
                <div class="panel table-wrap">
                    <table class="table">
                        <thead>
                            <tr><th>Make</th><th class="right">Sold</th><th class="right">Low</th>
                                <th class="right">Average</th><th class="right">High</th><th></th></tr>
                        </thead>
                        <tbody>
                        <?php foreach ($guideMakes as $slug => $row): $f = $figures($row['lots']); ?>
                            <tr>
                                <td><strong><?= e(make_label($row['make'])) ?></strong></td>
                                <td class="right"><?= number_format($f['lots']) ?></td>
                                <td class="right"><?= e(format_rand($f['low'])) ?></td>
                                <td class="right"><strong><?= e(format_rand($f['average'])) ?></strong></td>
                                <td class="right"><?= e(format_rand($f['high'])) ?></td>
                                <td><a class="btn btn-outline btn-sm" href="<?= url('price-guide.php', ['make' => $slug]) ?>">Prices</a></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </section>
<?php else: ?>

    <section class="section">
        <div class="container">
            <?php if ($byYear): ?>
                <div class="section-head">
                    <div>
                        <h2>What the year is worth</h2>
                        <p>The average <?= e(a_or_an($heading) . ' ' . $heading) ?> of each year has fetched here.</p>
                    </div>
                </div>
                <div class="panel table-wrap">
                    <table class="table pg-table">
                        <thead><tr><th>Year</th><th class="right">Sold</th><th class="right">Average</th><th>Range</th></tr></thead>
                        <tbody>
                        <?php foreach ($byYear as $year => $f): ?>
                            <tr>
                                <td><strong><?= (int) $year ?></strong></td>
                                <td class="right"><?= $f['lots'] ?></td>
                                <td class="right"><strong><?= e(format_rand($f['average'])) ?></strong></td>
                                <td>
                                    <span class="pg-bar"><span style="width:<?= max(4, (int) round($f['average'] / $topAverage * 100)) ?>%"></span></span>
                                    <span class="help"><?= e(format_rand($f['low'])) ?> – <?= e(format_rand($f['high'])) ?></span>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

            <?php if ($byMileage): ?>
                <div class="section-head mt-3">
                    <div>
                        <h2>What the kilometres are worth</h2>
                        <p>The same lots grouped by what was on the odometer.</p>
                    </div>
                </div>
                <div class="panel table-wrap">
                    <table class="table pg-table">
                        <thead><tr><th>On the clock</th><th class="right">Sold</th><th class="right">Average</th><th>Range</th></tr></thead>
                        <tbody>
                        <?php foreach ($byMileage as $label => $f): ?>
                            <tr>
                                <td><strong><?= e($label) ?></strong></td>
                                <td class="right"><?= $f['lots'] ?></td>
                                <td class="right"><strong><?= e(format_rand($f['average'])) ?></strong></td>
                                <td>
                                    <span class="pg-bar"><span style="width:<?= max(4, (int) round($f['average'] / $topAverage * 100)) ?>%"></span></span>
                                    <span class="help"><?= e(format_rand($f['low'])) ?> – <?= e(format_rand($f['high'])) ?></span>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </section>

    <section class="section section-alt">
        <div class="container">
            <div class="section-head">
                <div>
                    <h2>Every <?= e($heading) ?> we have sold</h2>
                    <p>Newest sale first. The lot pages are still there, photographs and all.</p>
                </div>
                <a class="view-all" href="<?= url('sold.php') ?>">All sold vehicles</a>
            </div>
            <div class="panel table-wrap">
                <table class="table pg-lots">
                    <thead>
                        <tr><th>Lot</th><th class="right">On the clock</th><th class="right">Sold for</th>
                            <th>How it sold</th><th>When</th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($lots as $lot): $route = sold_via($lot); ?>
                        <tr>
                            <td>
                                <a class="view-all" href="<?= url('vehicle.php', ['slug' => $lot['slug']]) ?>">
                                    <?= e(trim(($lot['year'] ? $lot['year'] . ' ' : '') . make_label((string) $lot['make']) . ' ' . $lot['model'])) ?>
                                </a>
                                <?= !empty($lot['dekra_grade']) ? '<br><span class="help">' . e((string) $lot['dekra_grade']) . '</span>' : '' ?>
                            </td>
                            <td class="right"><?= e(format_km($lot['mileage'])) ?></td>
                            <td class="right"><strong><?= e(format_rand($lot['sold_price'])) ?></strong></td>
                            <td><span class="help"><i class="fa-solid <?= e($route['icon']) ?>"></i> <?= e($route['label']) ?></span></td>
                            <td><span class="help"><?= $lot['sold_on'] ? e(format_datetime($lot['sold_on'], 'M Y')) : '—' ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>

    <section class="section">
        <div class="container content-grid" style="align-items:start">
            <div>
                <h2>How to read these figures</h2>
                <p>Every price on this page is a hammer price from our own floor: what the winning bidder paid, or
                   what the buyer paid to take the lot off the market before the auction. It is not an asking price
                   and it is not a trade book value.</p>
                <ul class="check-list">
                    <li><span><strong>Condition moves the price more than the year does.</strong> Two lots of the same age
                        can be R80 000 apart on the strength of a service history and a DEKRA grade.</span></li>
                    <li><span><strong>Watch the number in the Sold column.</strong> Three sales is a hint; twenty is a market
                        rate. We leave a model out of the guide entirely until there are
                        <?= PRICE_GUIDE_MIN_SOLD ?>.</span></li>
                    <li><span><strong>Buyer's costs sit on top.</strong> The figures here are the hammer price, before the
                        documentation and licensing costs quoted on each lot.</span></li>
                    <li><span><strong>Our floor, not the whole country.</strong> These are the prices paid at
                        <?= e(SITE_NAME) ?>, which is what you can actually bid against here.</span></li>
                </ul>

                <?php if ($byRoute): ?>
                    <h2 class="mt-3">How they changed hands</h2>
                    <ul class="spec-list">
                        <?php foreach ($byRoute as $route): ?>
                            <li>
                                <span>
                                    <i class="fa-solid <?= e($route['icon']) ?>"></i> <?= e($route['label']) ?><br>
                                    <span class="help"><?= e($route['note']) ?></span>
                                </span>
                                <span>
                                    <?= $route['figures']['lots'] ?> lot<?= $route['figures']['lots'] === 1 ? '' : 's' ?><br>
                                    <span class="help">average <?= e(format_rand($route['figures']['average'])) ?></span>
                                </span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>

            <div class="stack">
                <div class="panel">
                    <div class="panel-head green">
                        <?= $openNow > 0
                            ? $openNow . ' ' . e($heading) . ' open for bids'
                            : 'Nothing open right now' ?>
                    </div>
                    <div class="panel-body stack">
                        <?php if ($openNow > 0): ?>
                            <p class="mb-0">Now that you know what one fetches, there <?= $openNow === 1 ? 'is one' : 'are ' . $openNow ?>
                               on auction. Bidding opens below what they sell for, and a lot with no bids on it can be
                               bought outright at its opening bid.</p>
                            <a class="btn btn-brand btn-block" href="<?= e(make_url($make['make'], $model !== null ? $model['name'] : null)) ?>">
                                <i class="fa-solid fa-gavel"></i> See the <?= e($heading) ?> lots
                            </a>
                        <?php else: ?>
                            <p class="mb-0">We have no <?= e($heading) ?> open for bids this minute. They come through
                               regularly — leave us your address and we will write to you the day one does.</p>
                            <a class="btn btn-brand btn-block" href="<?= e(make_url($make['make'], $model !== null ? $model['name'] : null)) ?>#alerts">
                                <i class="fa-solid fa-bell"></i> Tell me when one comes in
                            </a>
                        <?php endif; ?>
                    </div>
                </div>

                <?php
                $alert_defaults = ['make' => $make['make'], 'model' => $model !== null ? $model['name'] : ''];
                $alert_heading = 'Watch for ' . a_or_an($heading) . ' ' . $heading;
                $alert_intro = 'An alert tells you the day one opens for bids, so you can bid against the prices on '
                    . 'this page instead of reading about them afterwards.';
                $alert_button = 'Email me when one comes in';
                require __DIR__ . '/includes/alert-form.php';
                ?>
            </div>
        </div>
    </section>
<?php endif; ?>

<?php require __DIR__ . '/includes/footer.php'; ?>
