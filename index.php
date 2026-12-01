<?php
require_once __DIR__ . '/config.php';
close_expired_auctions();

$watched = watched_ids(user_id());
$closing = fetch_vehicles("v.status = 'active' AND v.auction_ends_at > NOW()", [], 'v.auction_ends_at ASC', 10);
// The Hot list (see hot_list()) — not the lots already under "Closing soon", so the two rows differ.
$hotList = hot_list(10, array_map('intval', array_column($closing, 'id')));
// Closed with no bids: can be bought or financed straight away, until the office relists them or keeps them closed.
$buyNow = fetch_vehicles("v.status = 'ended' AND v.bid_count = 0 AND v.starting_bid > 0"
    . (has_column('vehicles', 'relist_after_event_id') ? ' AND (v.relist_after_event_id IS NULL OR v.relist_after_event_id > 0)' : ''), [], 'v.auction_ends_at DESC', 10);
// A lot appears in one row only: each row leaves out what the rows above it already show.
$shown = array_fill_keys(array_map('intval', array_merge(array_column($closing, 'id'), array_column($hotList, 'id'), array_column($buyNow, 'id'))), true);
$events = auction_events_with_stats();
$reviews = testimonials(3);
$google = google_reviews();
google_reviews_maybe_refresh();
require_once __DIR__ . '/includes/news.php';
news_maybe_refresh();
$news = news_enabled() ? news_latest(news_home_count()) : [];
$stats = site_stats();
// Counters only when they say something: a young site with small numbers is better served by its vehicles.
$showCounters = (int) $stats['sold'] >= 100 && (int) $stats['open_lots'] >= 10;
$options = filter_options();

$page_description = 'Online vehicle auctions for cars, bakkies, trucks, trailers, farm and heavy equipment, with free delivery in South Africa and delivery to Namibia, Botswana, Zimbabwe, Zambia, Mozambique and all of SADC. Bid online from anywhere.';
$page_image = absolute_link(asset('img/hero-trucks-dark.jpg'));
$page_schema = [organization_schema()];
$active_nav = 'home';
$show_ticker = true;
require __DIR__ . '/includes/header.php';

$carousel = static function (string $title, string $subtitle, array $vehicles, string $link, string $linkLabel) use ($watched): void {
    if (!$vehicles) {
        return;
    }
    ?>
    <div class="section-head">
        <div><h2><?= e($title) ?></h2><p><?= e($subtitle) ?></p></div>
        <a class="view-all" href="<?= e($link) ?>"><?= e($linkLabel) ?></a>
    </div>
    <div class="carousel-wrap">
        <button class="carousel-btn prev" type="button" aria-label="Scroll back"><i class="fa-solid fa-chevron-left"></i></button>
        <div class="carousel">
            <?php foreach ($vehicles as $v) { include __DIR__ . '/includes/vehicle-card.php'; } ?>
        </div>
        <button class="carousel-btn next" type="button" aria-label="Scroll forward"><i class="fa-solid fa-chevron-right"></i></button>
    </div>
    <?php
};
?>

<section class="hero" style="background-image:url('<?= asset('img/hero-trucks-dark.jpg') ?>')">
    <div class="container hero-inner">
        <div>
            <span class="eyebrow"><i class="fa-solid fa-gavel"></i> Register &middot; Bid &middot; Drive</span>
            <h1>Vehicles, trucks &amp; equipment <em>on auction</em></h1>
            <p class="hero-lead">Quality vehicles released by financial institutions, sold well below retail every week. Bid online on any lot, view it on a <?= e(VIEWING_DAY) ?> viewing day, and drive away once payment reflects.</p>
            <div class="hero-actions">
                <a class="btn btn-accent btn-lg" href="<?= url('auctions.php') ?>"><i class="fa-solid fa-gavel"></i> View current auctions</a>
                <?php if (!current_user()): ?>
                    <a class="btn btn-outline-light btn-lg" href="<?= url('register.php') ?>">Register to bid</a>
                <?php else: ?>
                    <a class="btn btn-outline-light btn-lg" href="<?= url('account.php') ?>">My bids &amp; watchlist</a>
                <?php endif; ?>
            </div>
            <?php if ($showCounters): ?>
            <div class="hero-stats">
                <div class="hero-stat"><strong data-count="<?= $stats['open_lots'] ?>"><?= number_format($stats['open_lots']) ?></strong><span>Lots open now</span></div>
                <div class="hero-stat"><strong data-count="<?= $stats['sold'] ?>"><?= number_format($stats['sold']) ?></strong><span>Vehicles sold</span></div>
                <div class="hero-stat"><strong data-count="<?= $stats['auctions_held'] ?>"><?= number_format($stats['auctions_held']) ?></strong><span>Auctions held</span></div>
                <div class="hero-stat"><strong data-count="<?= $stats['years'] ?>"><?= $stats['years'] ?></strong><span>Years trading</span></div>
            </div>
            <?php endif; ?>
        </div>

        <form class="search-card" method="get" action="<?= url('inventory.php') ?>">
            <div class="search-card-head">
                <h2><i class="fa-solid fa-magnifying-glass"></i> Find your next vehicle</h2>
                <a href="<?= url('inventory.php') ?>">All <?= $stats['in_stock'] ?> lots</a>
            </div>
            <div class="search-card-body">
                <div class="field">
                    <label for="hs-q">Keyword</label>
                    <input class="input" id="hs-q" type="search" name="q" placeholder="e.g. Hilux double cab, Polo, Volvo FH">
                </div>
                <div class="form-grid">
                    <div class="field">
                        <label for="hs-cat">Category</label>
                        <select class="select" id="hs-cat" name="category">
                            <option value="">All categories</option>
                            <?php foreach (CATEGORIES as $key => $label): ?>
                                <option value="<?= e($key) ?>"><?= e($label) ?> (<?= (int) ($options['categories'][$key] ?? 0) ?>)</option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field">
                        <label for="hs-make">Make</label>
                        <select class="select" id="hs-make" name="make">
                            <option value="">All makes</option>
                            <?php foreach ($options['makes'] as $make => $count): ?>
                                <option value="<?= e($make) ?>"><?= e(nice_label($make)) ?> (<?= (int) $count ?>)</option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="field">
                    <label for="hs-price">Maximum bid</label>
                    <select class="select" id="hs-price" name="price_max">
                        <option value="">Any budget</option>
                        <?php foreach ([50000, 100000, 150000, 250000, 500000, 1000000] as $amount): ?>
                            <option value="<?= $amount ?>">Up to <?= e(format_rand($amount)) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <button class="btn btn-brand btn-block btn-lg" type="submit"><i class="fa-solid fa-magnifying-glass"></i> Search stock</button>
            </div>
        </form>
    </div>
</section>

<nav class="category-strip" aria-label="Browse by category">
    <div class="container category-tiles">
        <?php foreach (CATEGORY_GROUPS as $key => [$label, $groupCategories, $icon]): ?>
            <a class="category-tile" href="<?= url('inventory.php', ['group' => $key]) ?>">
                <i class="fa-solid <?= e($icon) ?>"></i>
                <div><strong><?= e($label) ?></strong><span><?= array_sum(array_map(static fn($c) => (int) ($options['categories'][$c] ?? 0), $groupCategories)) ?> on auction</span></div>
            </a>
        <?php endforeach; ?>
        <a class="category-tile" href="<?= url('inventory.php') ?>">
            <i class="fa-solid fa-table-cells-large"></i>
            <div><strong>All stock</strong><span><?= $stats['in_stock'] ?> lots &middot; <?= count($options['makes']) ?> makes</span></div>
        </a>
    </div>
</nav>

<div class="source-band" id="our-vehicles">
    <div class="container">
        <h2>Our vehicles: what you see is what you get</h2>
        <p class="source-intro">Every vehicle comes from a <strong>liquidation, repossession or insolvency</strong>. We auction exactly what we receive — we don't keep a showroom or order in a model, colour or spec.</p>
        <div class="source-points source-points-5">
            <?php foreach ([
                ['fa-fingerprint', 'One of a kind', 'Once it\'s sold, it\'s gone.'],
                ['fa-shuffle', 'Unpredictable stock', 'Watch our auctions for the make you want.'],
                ['fa-magnifying-glass', 'Sold as is (voetstoots)', 'Inspect before you bid.'],
                ['fa-ban', 'No custom orders', 'Register, watch, and bid when it appears.'],
                ['fa-scale-balanced', 'Often below market', 'Forced sales — you compete with other bidders.'],
            ] as [$icon, $head, $text]): ?>
                <div class="source-point"><i class="fa-solid <?= e($icon) ?>"></i><div><strong><?= e($head) ?></strong><span><?= e($text) ?></span></div></div>
            <?php endforeach; ?>
        </div>
        <div class="source-bottom">
            <p><strong>An auction channel, not a dealership:</strong> what's on auction is what's available — stay close to our schedule.
                <a href="<?= url('about.php') ?>#our-vehicles">Read more</a></p>
            <div class="source-actions">
                <a class="btn btn-brand btn-sm" href="<?= url('auctions.php') ?>"><i class="fa-solid fa-calendar-days"></i> Upcoming auctions</a>
                <a class="btn btn-outline btn-sm" href="<?= url('alerts.php') ?>"><i class="fa-solid fa-bell"></i> Alert me when it comes in</a>
            </div>
        </div>
    </div>
</div>

<section class="section">
    <div class="container">
        <?php $carousel('Closing soon', 'Lots close one after another — watch the timers.', $closing, url('inventory.php', ['sort' => 'ending']), 'View all'); ?>
        <?php $carousel('Available now on Pre-Auction', 'No bidding and no waiting: buy at the price shown, or apply for in-house finance on it.', $buyNow, url('inventory.php', ['show' => 'buy_now']), 'View all'); ?>
    </div>
</section>

<?php require __DIR__ . '/includes/winners-strip.php'; ?>

<?php if ($events): ?>
<section class="section section-alt">
    <div class="container">
        <div class="section-head">
            <div><h2>Current auctions</h2><p>Browse a full catalogue and pre-bid before the lots start closing.</p></div>
            <a class="view-all" href="<?= url('auctions.php') ?>">All auctions</a>
        </div>
        <div class="event-grid">
            <?php foreach ($events as $event) { include __DIR__ . '/includes/event-card.php'; } ?>
        </div>
    </div>
</section>
<?php endif; ?>

<section class="section">
    <div class="container">
        <?php $carousel('🔥 Hot list', 'Our pick of the live lots to bid on right now.', $hotList, url('inventory.php', ['sort' => 'most_bids']), 'View all'); ?>
        <?php // A row per group, newest first, without the lots already shown above.
        foreach (CATEGORY_GROUPS as $groupKey => [$groupName, $groupCategories]) {
            $groupLots = array_values(array_filter(
                fetch_vehicles("v.status IN ('active','coming_soon') AND " . category_group_sql($groupKey), [], 'COALESCE(v.source_created_at, v.created_at) DESC, v.id DESC', 20),
                static fn(array $lot): bool => !isset($shown[(int) $lot['id']])));
            $carousel($groupName, 'The newest ' . mb_strtolower(implode(' and ', array_map(static fn($c) => CATEGORIES[$c], $groupCategories))) . ' on auction.',
                array_slice($groupLots, 0, 10), url('inventory.php', ['group' => $groupKey]), 'View all');
        } ?>
    </div>
</section>

<?php if (!current_user()): ?>
<div class="container">
    <div class="finance-band register-band">
        <div>
            <h3>Ready to bid? Registering is free.</h3>
            <p>Your registration deposit activates your bidder number. It goes towards your purchase when you win, and is refunded in full if you do not buy.</p>
        </div>
        <a class="btn btn-brand" href="<?= url('register.php') ?>">Register to bid</a>
    </div>
</div>
<?php endif; ?>

<section class="section section-alt" id="how">
    <div class="container">
        <div class="section-head">
            <div><h2>How to buy</h2><p>Three ways to buy, and four steps from registering to driving away.</p></div>
            <a class="view-all" href="<?= url('how-it-works.php') ?>">Auction guide &amp; FAQ</a>
        </div>
        <div class="buy-options">
            <a class="buy-option" href="<?= url('live-auction.php') ?>">
                <i class="fa-solid fa-gavel"></i>
                <h3>Live &amp; online auctions</h3>
                <p>One registration, two ways to bid: online from anywhere, or on the auction floor in Randfontein.</p>
                <span class="view-all">How auctions work</span>
            </a>
            <a class="buy-option" href="<?= url('pre-auction.php') ?>">
                <i class="fa-solid fa-lock"></i>
                <h3>Pre-Auction Cash Deal</h3>
                <p>Secure a lot that has taken no bids at its opening price, before the auction. Inspect and test drive it, then decide.</p>
                <span class="view-all">How Pre-Auction Cash Deals work</span>
            </a>
            <a class="buy-option" href="<?= url('in-house-finance.php') ?>">
                <i class="fa-solid fa-handshake"></i>
                <h3>In-house finance</h3>
                <p>We finance the vehicles on our auctions ourselves. The decision rests on the vehicle and your deposit, not your credit record. Deposits from R10 500, terms up to 72 months.</p>
                <span class="view-all">How in-house finance works</span>
            </a>
        </div>
        <div class="steps mt-3">
            <div class="step"><div class="step-icon"><i class="fa-solid fa-user-plus"></i></div><h3>Register</h3><p>Open a bidder account online in a minute, or at a self-service kiosk at the warehouse. A refundable R10 500 deposit activates your bidder number.</p></div>
            <div class="step"><div class="step-icon"><i class="fa-solid fa-car-side"></i></div><h3>Inspect &amp; test drive</h3><p>Study every photo and spec online, then come to a <?= e(VIEWING_DAY) ?> viewing — registered bidders only.</p></div>
            <div class="step"><div class="step-icon"><i class="fa-solid fa-gavel"></i></div><h3>Bid online</h3><p>Bid against the clock. A late bid extends the lot, so nobody gets sniped.</p></div>
            <div class="step"><div class="step-icon"><i class="fa-solid fa-key"></i></div><h3>Pay &amp; drive</h3><p>Settle the balance, collect your documents at the handover desk and drive away. Free delivery anywhere in South Africa.</p></div>
        </div>
    </div>
</section>

<div class="trust-strip">
    <div class="container trust-items">
        <div class="trust-item"><i class="fa-solid fa-award"></i><div><strong>Trading since <?= COMPANY_FOUNDED ?></strong><span><?= $stats['years'] ?> years of auctions</span></div></div>
        <div class="trust-item"><i class="fa-solid fa-key"></i><div><strong>Viewing every <?= e(VIEWING_DAY) ?></strong><span><?= e(VIEWING_HOURS) ?>, registered bidders</span></div></div>
        <div class="trust-item"><i class="fa-solid fa-hand-holding-dollar"></i><div><strong>In-house finance</strong><span>No banks, no ITC checks</span></div></div>
        <div class="trust-item"><i class="fa-solid fa-shield-halved"></i><div><strong>Excellence, honesty &amp; integrity</strong><span>Every bid logged, every lot as described</span></div></div>
    </div>
</div>

<section class="section">
    <div class="container">
        <div class="section-head">
            <div><h2>Where to find us</h2><p>Viewing every <?= e(VIEWING_DAY) ?> at the auction warehouse is for <strong>registered bidders only</strong>. Pre-Auction and in-house finance buyers test drive at our head office in Centurion, or on delivery, once they have their Buyer&rsquo;s Code.</p></div>
            <a class="view-all" href="<?= url('contact.php') ?>">Contact &amp; directions</a>
        </div>
        <div class="location-cards">
            <article class="location-card">
                <iframe title="Map of our head office in Centurion" src="https://maps.google.com/maps?q=53%20Sterling%20Road%2C%20Samrand%20Business%20Park%2C%20Centurion&amp;z=14&amp;output=embed" style="display:block;width:100%;height:270px;border:0" loading="lazy" referrerpolicy="no-referrer-when-downgrade"></iframe>
                <div>
                    <span class="eyebrow"><i class="fa-solid fa-building"></i> Head office</span>
                    <h3>Samrand Business Park, Centurion</h3>
                    <p><?= e(COMPANY_HEAD_OFFICE) ?></p>
                    <p class="location-note">Client services, finance and administration. <strong>Pre-Auction and in-house finance test drives</strong>, booked once you have your Buyer&rsquo;s Code.</p>
                </div>
            </article>
            <article class="location-card">
                <iframe title="Map of our auction warehouse in Randfontein" src="https://maps.google.com/maps?q=1%20Leyland%20Road%2C%20Aureus%2C%20Randfontein&amp;z=14&amp;output=embed" style="display:block;width:100%;height:270px;border:0" loading="lazy" referrerpolicy="no-referrer-when-downgrade"></iframe>
                <div>
                    <span class="eyebrow"><i class="fa-solid fa-location-dot"></i> Auction warehouse</span>
                    <h3>Randfontein</h3>
                    <p><?= e(COMPANY_ADDRESS) ?></p>
                    <p class="location-note">Viewing every <?= e(VIEWING_DAY) ?>, <?= e(VIEWING_HOURS) ?> — <strong>registered bidders only</strong>, bring your bidder number. Auction days and collection by arrangement.</p>
                </div>
            </article>
        </div>
    </div>
</section>

<?php if ($reviews): ?>
<section class="section section-alt">
    <div class="container">
        <div class="section-head">
            <div><h2>What our buyers say</h2><p>Reviews from people who have registered, bid and driven away.</p>
                <?php if ($google): ?><p class="mb-0"><?= google_rating_badge($google) ?></p><?php endif; ?></div>
            <a class="view-all" href="<?= url('testimonials.php') ?>">All reviews</a>
        </div>
        <div class="review-grid">
            <?php foreach ($reviews as $review): ?>
                <figure class="review-card<?= $review['featured'] ? ' is-featured' : '' ?>">
                    <?= review_photo($review) ?>
                    <?= rating_stars((int) $review['rating']) ?>
                    <blockquote><?= e($review['quote']) ?></blockquote>
                    <figcaption>
                        <strong><?= e($review['name']) ?></strong>
                        <span><?= $review['location'] ? e($review['location']) : e(SITE_NAME . ' buyer') ?><?= $review['bought'] ? ' &middot; ' . e($review['bought']) : '' ?></span>
                    </figcaption>
                </figure>
            <?php endforeach; ?>
        </div>
    </div>
</section>
<?php endif; ?>

<?php if ($news): ?>
<section class="section">
    <div class="container">
        <div class="section-head">
            <div><h2>Latest automotive news</h2><p>New models, pricing and industry news from South Africa's motoring press.</p></div>
            <a class="view-all" href="<?= url('news.php') ?>">View all news</a>
        </div>
        <div class="news-grid">
            <?php foreach ($news as $article) { include __DIR__ . '/includes/news-card.php'; } ?>
        </div>
    </div>
</section>
<?php endif; ?>

<section class="cta-split">
    <div class="cta-dark">
        <span class="eyebrow" style="color:var(--accent)">Looking for something specific?</span>
        <h2>Every vehicle is one of a kind. <span>Be first to know.</span></h2>
        <p>Tell us the make, type or budget you want and we email you the moment one comes in from a liquidation or repossession.</p>
        <a class="btn btn-outline-accent" href="<?= url('alerts.php') ?>">Set a vehicle alert</a>
    </div>
    <div class="cta-yellow">
        <h2>Register to bid</h2>
        <ul class="check-list">
            <li>Cars, bakkies and SUVs</li>
            <li>Trucks, truck-tractors and rigids</li>
            <li>Tipper, tautliner, flat deck and link trailers</li>
            <li>TLBs, plant and farm equipment</li>
        </ul>
        <a class="btn btn-dark btn-lg" href="<?= url('register.php') ?>"><i class="fa-solid fa-gavel"></i> Register free</a>
    </div>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
