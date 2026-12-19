<?php
/**
 * A region landing page: /auctions-in/<slug>, e.g. /auctions-in/gauteng.
 * Each region's text, routes, paperwork and questions live in includes/regions.php.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/regions.php';

$slug = strtolower(trim(input('r')));
// The SADC country pages are gone (BidCo Auctions covers SADC; Momentum is South Africa only).
// Their old addresses go to the auctions, so links and search results still land somewhere.
if (in_array($slug, ['botswana', 'zimbabwe', 'namibia', 'mozambique', 'zambia', 'lesotho', 'eswatini'], true)) {
    header('Location: ' . url('auctions.php'), true, 301);
    exit;
}
$region = region_get($slug);
if ($region === null) {
    http_response_code(404);
    require __DIR__ . '/404.php';
    exit;
}

close_expired_auctions();
$name = $region['name'];
$isCountry = $region['type'] === 'country';
$cities = $region['cities'] ?? [];
$cityList = implode(', ', array_slice($cities, 0, 4));

// The stock: open for bids, coming up, or closed without a bid and buyable before the next auction.
$where = "v.status IN ('active','coming_soon','ended') AND NOT (v.status = 'ended' AND v.bid_count > 0)";
$lots = fetch_vehicles($where, [], "v.status <> 'active', v.auction_ends_at IS NULL, v.auction_ends_at ASC", 12);
$totalLive = (int) db()->query("SELECT COUNT(*) FROM vehicles v WHERE {$where}")->fetchColumn();
$watched = watched_ids(user_id());

$faq = $region['faq'] ?? [];
$faq[] = ['q' => 'How do I register to bid from ' . $name . '?',
    'a' => 'Registration is free and online. Open an account, then apply for a bidder number: a refundable registration deposit of ' . registration_deposit_range() . ' activates it, and only a verified bidder\'s bid can take a vehicle home.'];
$faq[] = ['q' => 'What condition are the vehicles in?',
    'a' => 'Every vehicle is released to us by a financial institution from a liquidation, insolvency or repossession, and is sold voetstoots (as is). Each lot lists its year, mileage, fuel type and transmission with photographs, and registered bidders may view it at our Randfontein warehouse every ' . VIEWING_DAY . '.'];
$faq[] = ['q' => 'Can I buy before the auction?',
    'a' => 'Yes. Any lot without a bid can be secured as a Pre-Auction Cash Deal at its opening price, with a commitment of ' . implode('% to ', buynow_range()) . '% deducted from the price. You inspect and test drive it before you pay the balance.'];

$schemaFaq = '<script type="application/ld+json">' . json_encode([
    '@context' => 'https://schema.org',
    '@type' => 'FAQPage',
    'mainEntity' => array_map(static fn($q) => [
        '@type' => 'Question',
        'name' => $q['q'],
        'acceptedAnswer' => ['@type' => 'Answer', 'text' => $q['a']],
    ], $faq),
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . '</script>';
$schemaService = '<script type="application/ld+json">' . json_encode([
    '@context' => 'https://schema.org',
    '@type' => 'Service',
    'name' => 'Vehicle auctions serving ' . $name,
    'provider' => ['@type' => 'Organization', 'name' => COMPANY_LEGAL_NAME, 'url' => absolute_link(url('index.php'))],
    'serviceType' => 'Online vehicle auction and delivery',
    'areaServed' => $isCountry ? ['@type' => 'Country', 'name' => $name] : ['@type' => 'State', 'name' => $name],
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . '</script>';

$page_title = $region['title'];
$page_description = $isCountry
    ? 'Buy repossessed and liquidated vehicles on South African auction and import them to ' . $name . '. Online bidding, export paperwork prepared, delivery to ' . ($cities[0] ?? $name) . ' and across ' . $name . '.'
    : 'Bid on repossessed and liquidated cars, bakkies and SUVs delivered free across ' . $name . ' — ' . $cityList . '. Weekly online vehicle auctions from Momentum Auctions.';
$page_canonical = absolute_link(url('auctions-in/' . $slug));
$page_schema = [
    breadcrumb_structured_data([['Home', url('index.php')], ['Auctions', url('auctions.php')], [$name, url('auctions-in/' . $slug)]]),
    $schemaFaq,
    $schemaService,
];
$active_nav = 'auctions';
require __DIR__ . '/includes/header.php';
?>

<section class="page-banner page-banner-image" style="background-image:url('<?= asset('img/hero-trucks-dark.jpg') ?>')">
    <div class="container">
        <div class="crumbs"><a href="<?= url('index.php') ?>">Home</a><a href="<?= url('auctions.php') ?>">Auctions</a><span><?= e($name) ?></span></div>
        <span class="eyebrow"><i class="fa-solid fa-location-dot"></i> <?= $isCountry ? 'Cross-border buyers' : 'South Africa' ?></span>
        <h1><?= $isCountry ? 'Vehicle auctions for buyers in ' . e($name) : 'Vehicle auctions in ' . e($name) ?></h1>
        <p><?= e($region['intro']) ?></p>
        <div class="row mt-1">
            <a class="btn btn-accent" href="<?= url('auctions.php') ?>"><i class="fa-solid fa-gavel"></i> View current auctions</a>
            <a class="btn btn-outline-light" href="<?= url('register.php') ?>">Register to bid</a>
        </div>
    </div>
</section>

<section class="section">
    <div class="container content-grid" style="align-items:start">
        <div>
            <h2><?= $isCountry ? 'Getting your vehicle to ' . e($name) : 'Delivery and collection in ' . e($name) ?></h2>
            <p><?= e($region['logistics']) ?></p>
            <?php if ($cities): ?>
                <p><strong><?= $isCountry ? 'Buyers we deliver to:' : 'Towns we serve:' ?></strong> <?= e(implode(', ', $cities)) ?>.</p>
            <?php endif; ?>
            <?php if (!empty($region['export'])): ?>
                <h3 class="mt-2">Export paperwork</h3>
                <ul class="check-list">
                    <?php foreach ($region['export'] as $line): ?><li><?= e($line) ?></li><?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
        <div class="panel">
            <div class="panel-head">Buying from <?= e($name) ?></div>
            <div class="panel-body">
                <ul class="spec-list mb-0">
                    <li><span>Lots on offer now</span><span><?= number_format($totalLive) ?></span></li>
                    <li><span>Bidding</span><span>Online, from anywhere</span></li>
                    <li><span>Viewing</span><span><?= e(VIEWING_DAY_LABEL) ?></span></li>
                    <li><span>Delivery</span><span><?= $isCountry ? 'Quoted per vehicle' : 'Free in South Africa' ?></span></li>
                    <li><span>Finance</span><span>In-house, no ITC checks</span></li>
                </ul>
                <a class="btn btn-whatsapp btn-block mt-1" href="<?= e(whatsapp_url('Hi ' . SITE_NAME . ', I am in ' . $name . ' and would like to buy a vehicle.')) ?>" target="_blank" rel="noopener"><i class="fa-brands fa-whatsapp"></i> Ask us on WhatsApp</a>
            </div>
        </div>
    </div>
</section>

<?php if ($lots): ?>
<section class="section section-alt">
    <div class="container">
        <div class="section-head">
            <div><h2>On auction now</h2><p>The next lots to close. Every one can be delivered <?= $isCountry ? 'to ' . e($name) : 'free across ' . e($name) ?>.</p></div>
            <a class="view-all" href="<?= url('inventory.php') ?>">All <?= number_format($totalLive) ?> lots</a>
        </div>
        <div class="vehicle-grid">
            <?php foreach ($lots as $v) { include __DIR__ . '/includes/vehicle-card.php'; } ?>
        </div>
    </div>
</section>
<?php endif; ?>

<section class="section">
    <div class="container" style="max-width:900px">
        <h2>Questions from buyers in <?= e($name) ?></h2>
        <div class="faq-list">
            <?php foreach ($faq as $q): ?>
                <details class="faq-item"><summary><?= e($q['q']) ?></summary><div><?= e($q['a']) ?></div></details>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<section class="section section-alt">
    <div class="container">
        <h2>Other areas we serve</h2>
        <p class="chips-row">
            <?php foreach (region_all() as $otherSlug => $other): if ($otherSlug === $slug) { continue; } ?>
                <a class="chip" href="<?= url('auctions-in/' . $otherSlug) ?>"><?= e($other['name']) ?></a>
            <?php endforeach; ?>
        </p>
    </div>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
