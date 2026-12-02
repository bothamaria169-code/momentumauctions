<?php
require_once __DIR__ . '/config.php';
close_expired_auctions();

$filters = [
    'q'         => input('q'),
    'group'     => isset(CATEGORY_GROUPS[input('group')]) ? input('group') : '',
    'category'  => input('category'),
    'make'      => input('make'),
    'body'      => input('body'),
    'year_min'  => input('year_min'),
    'year_max'  => input('year_max'),
    'price_max' => input('price_max'),
    'event'     => input('event'),
    'show'      => input('show'),
    'sort'      => isset(SORT_OPTIONS[input('sort')]) ? input('sort') : 'mixed',   // all stock shuffled, a new mix each day ("By auction" groups them)
];
// Live and coming-soon stock are kept apart: Live now first (Coming soon when nothing is live), or All.
if ($filters['show'] === '') {
    $filters['show'] = (int) db()->query("SELECT COUNT(*) FROM vehicles WHERE status = 'active'")->fetchColumn() > 0 ? 'live' : 'soon';
} elseif ($filters['show'] === 'all') {
    $filters['show'] = '';
}
$stockTab = in_array($filters['show'], ['live', 'soon'], true) ? $filters['show'] : ($filters['show'] === '' ? 'all' : '');
$tabCounts = db()->query("SELECT SUM(status = 'active') AS live, SUM(status = 'coming_soon' OR (status = 'ended' AND bid_count = 0 AND starting_bid > 0)) AS soon FROM vehicles")->fetch();
if ($filters['category'] !== '' && $filters['group'] === '') {
    $filters['group'] = category_group_of($filters['category']);   // a category link opens its group's tab
}
$result = search_vehicles($filters, (int) input('page', '1'), 12);
$options = filter_options();
$watched = watched_ids(user_id());

$heading = match (true) {
    $filters['show'] === 'sold'   => 'Sold vehicles',
    $filters['show'] === 'closed' => 'Closed lots',
    $filters['show'] === 'buy_now' => 'Pre-Auction — available now',
    $filters['show'] === 'no_reserve' => 'No reserve — highest bid wins',
    $filters['show'] === 'live'   => 'Live on auction now',
    $filters['show'] === 'soon'   => 'Coming soon — Pre-Auction & finance',
    $filters['category'] !== ''   => category_label($filters['category']),
    $filters['group'] !== ''      => CATEGORY_GROUPS[$filters['group']][0],
    default                       => 'All stock on auction',
};
$activeFilters = count(array_filter(array_diff_key($filters, ['sort' => 1, 'category' => 1, 'group' => 1] + (in_array($filters['show'], ['live', 'soon'], true) ? ['show' => 1] : []))));
$linkFilters = ['show' => $filters['show'] !== '' ? $filters['show'] : 'all'] + $filters;   // links keep the Live / Coming soon / All tab
$years = range((int) ($options['years']['max_year'] ?? date('Y')), (int) ($options['years']['min_year'] ?? 1990));

$page_title = $heading;
$page_description = 'Search cars, bakkies, trucks, trailers, farm and heavy equipment on auction at ' . SITE_NAME . ' — filter by category, make, body type, year and budget.';
// A category is a page worth indexing in its own right; every other filter is a view of
// that page, so it points back at the category it is filtering.
$page_canonical = absolute_link(url('inventory.php', $filters['category'] !== ''
    ? ['category' => $filters['category']] : ($filters['group'] !== '' ? ['group' => $filters['group']] : [])));
// A search by make belongs to that make's own page, which says far more about the make
// than a filtered list ever can.
if ($filters['make'] !== '' && $filters['q'] === '') {
    $page_canonical = absolute_link(make_url($filters['make']));
}
$active_nav = 'inventory';
require __DIR__ . '/includes/header.php';
?>

<section class="page-banner">
    <div class="container">
        <div class="crumbs"><a href="<?= url('index.php') ?>">Home</a><span>Our stock</span></div>
        <h1>Vehicles on the auction floor</h1>
        <p>Cars, bakkies, trucks, trailers, farm and heavy equipment — every lot is sold on a timed online auction, and any lot that has not taken a bid yet can be bought outright at its opening bid.</p>
    </div>
</section>

<section class="section-tight section-alt">
    <div class="container">
        <div class="chips-row mb-1 stock-split">
            <?php foreach (['live' => ['Live now', 'fa-gavel', (int) $tabCounts['live']], 'soon' => ['Coming soon', 'fa-calendar-days', (int) $tabCounts['soon']], 'all' => ['All stock', 'fa-layer-group', (int) $tabCounts['live'] + (int) $tabCounts['soon']]] as $k => [$label, $icon, $n]): ?>
                <a class="cat-pill<?= $stockTab === $k ? ' active' : '' ?>" href="<?= e(url('inventory.php', ['show' => $k] + array_filter(['group' => $filters['group'], 'category' => $filters['category'], 'q' => $filters['q']]))) ?>"><i class="fa-solid <?= $icon ?>"></i> <?= e($label) ?> <small><?= $n ?></small></a>
            <?php endforeach; ?>
        </div>
        <?php if ($stockTab === 'soon'): ?><p class="help mb-1">Not on auction yet: buy any of these now or finance them in-house, or bid when they go live in the next auction.</p><?php endif; ?>
        <?= category_group_tabs('inventory.php', $linkFilters, $options['categories']) ?>

        <div class="inventory-layout">
            <aside class="filters" id="filters">
                <div class="filters-head">
                    <span><i class="fa-solid fa-sliders"></i> Filters<?= $activeFilters ? " ({$activeFilters})" : '' ?></span>
                    <a href="<?= url('inventory.php') ?>">Reset</a>
                </div>
                <form class="filters-body" method="get" action="<?= url('inventory.php') ?>">
                    <input type="hidden" name="sort" value="<?= e($filters['sort']) ?>">
                    <input type="hidden" name="category" value="<?= e($filters['category']) ?>">
                    <input type="hidden" name="group" value="<?= e($filters['group']) ?>">
                    <?php if ($filters['event'] !== ''): ?><input type="hidden" name="event" value="<?= e($filters['event']) ?>"><?php endif; ?>
                    <div class="field">
                        <label for="f-q">Keyword or stock code</label>
                        <input class="input" id="f-q" type="search" name="q" value="<?= e($filters['q']) ?>" placeholder="e.g. Actros, reefer">
                    </div>
                    <div class="field">
                        <label for="f-make">Make</label>
                        <select class="select" id="f-make" name="make">
                            <option value="">All makes</option>
                            <?php foreach ($options['makes'] as $make => $count): ?>
                                <option value="<?= e($make) ?>"<?= $filters['make'] === $make ? ' selected' : '' ?>><?= e(nice_label($make)) ?> (<?= (int) $count ?>)</option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field">
                        <label for="f-body">Body type</label>
                        <select class="select" id="f-body" name="body">
                            <option value="">All body types</option>
                            <?php foreach ($options['bodies'] as $body => $count): ?>
                                <option value="<?= e($body) ?>"<?= $filters['body'] === $body ? ' selected' : '' ?>><?= e(nice_label($body)) ?> (<?= (int) $count ?>)</option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-grid">
                        <div class="field">
                            <label for="f-ymin">Year from</label>
                            <select class="select" id="f-ymin" name="year_min">
                                <option value="">Any</option>
                                <?php foreach ($years as $year): ?><option value="<?= $year ?>"<?= (int) $filters['year_min'] === $year ? ' selected' : '' ?>><?= $year ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <div class="field">
                            <label for="f-ymax">Year to</label>
                            <select class="select" id="f-ymax" name="year_max">
                                <option value="">Any</option>
                                <?php foreach ($years as $year): ?><option value="<?= $year ?>"<?= (int) $filters['year_max'] === $year ? ' selected' : '' ?>><?= $year ?></option><?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="field">
                        <label for="f-price">Maximum current bid</label>
                        <select class="select" id="f-price" name="price_max">
                            <option value="">Any budget</option>
                            <?php foreach ([100000, 250000, 400000, 600000, 800000, 1200000] as $amount): ?>
                                <option value="<?= $amount ?>"<?= (int) $filters['price_max'] === $amount ? ' selected' : '' ?>>Up to <?= e(format_rand($amount)) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field">
                        <label for="f-show">Show</label>
                        <select class="select" id="f-show" name="show">
                            <option value="live"<?= $filters['show'] === 'live' ? ' selected' : '' ?>>Live now</option>
                            <option value="soon"<?= $filters['show'] === 'soon' ? ' selected' : '' ?>>Coming soon</option>
                            <option value="all"<?= $filters['show'] === '' ? ' selected' : '' ?>>All stock</option>
                            <option value="no_reserve"<?= $filters['show'] === 'no_reserve' ? ' selected' : '' ?>>No reserve — highest bid wins</option>
                            <option value="buy_now"<?= $filters['show'] === 'buy_now' ? ' selected' : '' ?>>Pre-Auction — available now</option>
                            <option value="closed"<?= $filters['show'] === 'closed' ? ' selected' : '' ?>>Closed lots</option>
                            <option value="sold"<?= $filters['show'] === 'sold' ? ' selected' : '' ?>>Sold vehicles</option>
                        </select>
                    </div>
                    <button class="btn btn-brand btn-block" type="submit"><i class="fa-solid fa-magnifying-glass"></i> Apply filters</button>
                </form>
            </aside>

            <div>
                <div class="results-bar">
                    <div>
                        <h2><?= e($heading) ?></h2>
                        <span class="text-muted"><?= $result['total'] ?> result<?= $result['total'] === 1 ? '' : 's' ?> found</span>
                    </div>
                    <div class="row">
                        <button class="btn btn-dark btn-sm filter-toggle" type="button" data-filter-toggle><i class="fa-solid fa-sliders"></i> Filters</button>
                        <form class="sort-form" method="get" action="<?= url('inventory.php') ?>" data-autosubmit>
                            <?php foreach ($filters as $key => $value): if ($key === 'sort' || $value === '') { continue; } ?>
                                <input type="hidden" name="<?= e($key) ?>" value="<?= e($value) ?>">
                            <?php endforeach; ?>
                            <label class="visually-hidden" for="sort">Order by</label>
                            <select class="select" id="sort" name="sort">
                                <?php foreach (SORT_OPTIONS as $key => [$label]): ?>
                                    <option value="<?= e($key) ?>"<?= $filters['sort'] === $key ? ' selected' : '' ?>><?= e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <noscript><button class="btn btn-outline btn-sm" type="submit">Sort</button></noscript>
                        </form>
                    </div>
                </div>

                <?php if ($result['rows']): ?>
                    <?php if ($filters['sort'] === 'event'):
                        // One heading per auction, its lots under it in lot order.
                        $groups = [];
                        foreach ($result['rows'] as $v) {
                            $key = $v['status'] === 'ended' ? 'buynow' : ($v['auction_event_id'] && $v['event_title'] ? 'e' . $v['auction_event_id'] : ($v['status'] === 'active' ? 'open' : 'soon'));
                            $groups[$key][] = $v;
                        }
                        foreach ($groups as $key => $lots): $first = $lots[0]; ?>
                            <div class="event-group-head">
                                <?php if ($key[0] === 'e'): $opens = strtotime((string) $first['event_starts_at']); ?>
                                    <div><h3><i class="fa-solid fa-gavel"></i> <?= e((string) $first['event_title']) ?></h3>
                                        <span class="text-muted"><?= $opens > time() ? 'Bidding opens ' . e(format_datetime($first['event_starts_at'], 'D j M, H:i')) . ' · ' : '' ?>Lot 1 closes <?= e(format_datetime($first['event_ends_at'], 'D j M, H:i')) ?>, the rest a few minutes apart</span></div>
                                    <a class="btn btn-outline btn-sm" href="<?= e(url('auction.php', ['slug' => $first['event_slug']])) ?>">Full catalogue</a>
                                <?php elseif ($key === 'buynow'): ?>
                                    <div><h3><i class="fa-solid fa-tag"></i> Upcoming — Pre-Auction &amp; in-house finance</h3><span class="text-muted">No bids last auction: buy it now or finance it, or bid on it in the next auction.</span></div>
                                <?php elseif ($key === 'open'): ?>
                                    <div><h3><i class="fa-solid fa-gavel"></i> More lots on auction</h3></div>
                                <?php else: ?>
                                    <div><h3><i class="fa-solid fa-calendar-days"></i> Coming soon</h3><span class="text-muted">Not in an auction yet — a lot with no bids can be bought now.</span></div>
                                <?php endif; ?>
                            </div>
                            <div class="vehicle-grid">
                                <?php foreach ($lots as $v) { include __DIR__ . '/includes/vehicle-card.php'; } ?>
                            </div>
                        <?php endforeach; ?>
                    <?php else: ?>
                    <div class="vehicle-grid">
                        <?php foreach ($result['rows'] as $v) { include __DIR__ . '/includes/vehicle-card.php'; } ?>
                    </div>
                    <?php endif; ?>
                    <?= pagination_links($result['page'], $result['pages'], $linkFilters) ?>
                <?php else: ?>
                    <div class="empty-state">
                        <i class="fa-solid fa-truck-fast"></i>
                        <h3>No lots match those filters</h3>
                        <p class="text-muted">Nothing on the floor fits that today. Try a broader search, or leave the
                           search with us and we will email you the day one arrives.</p>
                        <div class="row" style="justify-content:center">
                            <a class="btn btn-outline" href="<?= url('inventory.php') ?>">Clear filters</a>
                            <a class="btn btn-brand" href="<?= url('contact.php', ['subject' => 'Buy A Vehicle']) ?>">Request a unit</a>
                        </div>
                    </div>
                    <?php
                    // A search that comes back empty is the one moment we know exactly what
                    // somebody wants and cannot give it to them, so the form arrives carrying
                    // the search they just ran.
                    $alert_defaults = [
                        'make'      => $filters['make'],
                        'model'     => $filters['q'],
                        'category'  => $filters['category'],
                        'max_price' => $filters['price_max'],
                        'year_min'  => $filters['year_min'],
                        'year_max'  => $filters['year_max'],
                    ];
                    $alert_heading = 'Tell us to watch for it';
                    $alert_intro = 'We load new stock every week. Leave this search with us and we will email you the '
                        . 'day a lot that fits it opens for bids.';
                    $alert_button = 'Email me when one arrives';
                    echo '<div class="mt-3">';
                    require __DIR__ . '/includes/alert-form.php';
                    echo '</div>';
                    ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
