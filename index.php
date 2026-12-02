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

<section class="hero hero-home" style="background-image:url('<?= asset('img/hero-trucks-dark.jpg') ?>')">
    <div class="container hero-inner">
        <div>
            <span class="eyebrow"><i class="fa-solid fa-gavel"></i> Momentum Auctions &middot; Est. <?= COMPANY_FOUNDED ?></span>
            <h1>Quality vehicles, <em>honestly auctioned</em></h1>
            <p class="hero-lead">Vehicles released by financial institutions, sold every week at prices the bidders decide. Bid online on any lot, view it on a <?= e(VIEWING_DAY) ?> viewing day, and drive away once payment reflects.</p>
            <div class="hero-actions">
                <a class="btn btn-accent btn-lg" href="<?= url('auctions.php') ?>"><i class="fa-solid fa-gavel"></i> See this week's auction</a>
                <?php if (!current_user()): ?>
                    <a class="btn btn-outline-light btn-lg" href="<?= url('register.php') ?>">Become a bidder</a>
                <?php else: ?>
                    <a class="btn btn-outline-light btn-lg" href="<?= url('account.php') ?>">My bids &amp; watchlist</a>
                <?php endif; ?>
            </div>
            <?php if ($showCounters): ?>
            <div class="hero-stats">
                <div class="hero-stat"><strong data-count="<?= $stats['open_lots'] ?>"><?= number_format($stats['open_lots']) ?></strong><span>Lots on offer</span></div>
                <div class="hero-stat"><strong data-count="<?= $stats['sold'] ?>"><?= number_format($stats['sold']) ?></strong><span>Vehicles sold</span></div>
                <div class="hero-stat"><strong data-count="<?= $stats['auctions_held'] ?>"><?= number_format($stats['auctions_held']) ?></strong><span>Auctions held</span></div>
                <div class="hero-stat"><strong data-count="<?= $stats['years'] ?>"><?= $stats['years'] ?></strong><span>Years in business</span></div>
            </div>
            <?php endif; ?>
            <ul class="home-promises">
                <li><i class="fa-solid fa-building-columns"></i> Released by financial institutions</li>
                <li><i class="fa-solid fa-truck-fast"></i> Free delivery in South Africa</li>
                <li><i class="fa-solid fa-hand-holding-dollar"></i> In-house finance, no ITC</li>
            </ul>
        </div>
        <?php $spot = $closing[0] ?? ($buyNow[0] ?? null); ?>
        <?php if ($spot): ?>
        <a class="home-spotlight" href="<?= e(vehicle_url($spot)) ?>">
            <span class="home-spotlight-tag"><i class="fa-solid fa-bolt"></i> Next lot to close</span>
            <img src="<?= e(media($spot['cover'])) ?>" alt="<?= e(vehicle_title($spot)) ?>" width="640" height="480">
            <span class="home-spotlight-body">
                <strong><?= e(vehicle_title($spot)) ?></strong>
                <span class="home-spotlight-meta">
                    <span><small>Opening bid</small><b><?= e(format_rand((float) ($spot['current_bid'] ?: $spot['starting_bid']))) ?></b></span>
                    <?php if (!empty($spot['auction_ends_at'])): ?><span><small>Closes in</small><b class="countdown" data-ends="<?= e(iso_datetime($spot['auction_ends_at'])) ?>"><?= e(time_left_label($spot['auction_ends_at'])) ?></b></span><?php endif; ?>
                </span>
                <span class="btn btn-accent btn-block">View and bid <i class="fa-solid fa-arrow-right"></i></span>
            </span>
        </a>
        <?php endif; ?>

        <form class="search-card" method="get" action="<?= url('inventory.php') ?>">
            <div class="search-card-head">
                <h2><i class="fa-solid fa-magnifying-glass"></i> Search the auction floor</h2>
                <a href="<?= url('inventory.php') ?>">All <?= $stats['in_stock'] ?> lots</a>
            </div>
            <div class="search-card-body">
                <div class="field">
                    <label for="hs-q">What are you looking for?</label>
                    <input class="input" id="hs-q" type="search" name="q" placeholder="Make, model or keyword, e.g. Ranger, Polo, Fortuner">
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
                    <label for="hs-price">Budget</label>
                    <select class="select" id="hs-price" name="price_max">
                        <option value="">No limit</option>
                        <?php foreach ([50000, 100000, 150000, 250000, 500000, 1000000] as $amount): ?>
                            <option value="<?= $amount ?>">Up to <?= e(format_rand($amount)) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <button class="btn btn-brand btn-block btn-lg" type="submit"><i class="fa-solid fa-magnifying-glass"></i> Show matching lots</button>
            </div>
        </form>
    </div>
</section>

<div class="trust-strip">
    <div class="container trust-items">
        <div class="trust-item"><i class="fa-solid fa-award"></i><div><strong>Established <?= COMPANY_FOUNDED ?></strong><span><?= $stats['years'] ?> years of auctioneering</span></div></div>
        <div class="trust-item"><i class="fa-solid fa-key"></i><div><strong><?= e(VIEWING_DAY) ?> viewing day</strong><span><?= e(VIEWING_HOURS) ?>, for registered bidders</span></div></div>
        <div class="trust-item"><i class="fa-solid fa-hand-holding-dollar"></i><div><strong>In-house finance</strong><span>No banks, no ITC checks</span></div></div>
        <div class="trust-item"><i class="fa-solid fa-shield-halved"></i><div><strong>Excellence, honesty &amp; integrity</strong><span>Every bid logged, every lot as described</span></div></div>
    </div>
</div>

<nav class="category-strip" aria-label="Browse by category">
    <div class="container category-tiles">
        <?php foreach (CATEGORY_GROUPS as $key => [$label, $groupCategories, $icon]): ?>
            <a class="category-tile" href="<?= url('inventory.php', ['group' => $key]) ?>">
                <i class="fa-solid <?= e($icon) ?>"></i>
                <div><strong><?= e($label) ?></strong><span><?= array_sum(array_map(static fn($c) => (int) ($options['categories'][$c] ?? 0), $groupCategories)) ?> lots available</span></div>
            </a>
        <?php endforeach; ?>
        <a class="category-tile" href="<?= url('inventory.php') ?>">
            <i class="fa-solid fa-table-cells-large"></i>
            <div><strong>Browse everything</strong><span><?= $stats['in_stock'] ?> lots &middot; <?= count($options['makes']) ?> makes</span></div>
        </a>
    </div>
</nav>

<section class="section">
    <div class="container">
        <?php $carousel('Ending next', 'Lots close two minutes apart, so keep an eye on each timer.', $closing, url('inventory.php', ['sort' => 'ending']), 'View all'); ?>
        <?php $carousel('Pre-Auction Cash Deals', 'Secure one of these before the auction at the price shown, or finance it with us.', $buyNow, url('inventory.php', ['show' => 'buy_now']), 'View all'); ?>
    </div>
</section>

<section class="section section-alt" id="how">
    <div class="container">
        <div class="section-head">
            <div><h2>Three ways to buy from Momentum</h2><p>Whichever you choose, it takes four steps from account to keys.</p></div>
            <a class="view-all" href="<?= url('how-it-works.php') ?>">Bidder's guide</a>
        </div>
        <div class="buy-options">
            <a class="buy-option" href="<?= url('live-auction.php') ?>">
                <i class="fa-solid fa-gavel"></i>
                <h3>Live &amp; online auctions</h3>
                <p>One registration, two ways to bid: online from anywhere, or on the auction floor in Randfontein.</p>
                <span class="view-all">About our auctions</span>
            </a>
            <a class="buy-option" href="<?= url('pre-auction.php') ?>">
                <i class="fa-solid fa-lock"></i>
                <h3>Pre-Auction Cash Deal</h3>
                <p>Secure a lot that has taken no bids at its opening price, before the auction. Inspect and test drive it, then decide.</p>
                <span class="view-all">About Cash Deal deals</span>
            </a>
            <a class="buy-option" href="<?= url('in-house-finance.php') ?>">
                <i class="fa-solid fa-handshake"></i>
                <h3>In-house finance</h3>
                <p>Momentum finances its own auction vehicles. We look at the vehicle and your deposit rather than your credit record. Deposits start at R10 500 and terms run to 72 months.</p>
                <span class="view-all">About our finance</span>
            </a>
        </div>
        <div class="steps mt-3">
            <div class="step"><div class="step-icon"><i class="fa-solid fa-user-plus"></i></div><h3>Open an account</h3><p>Sign up online in a minute. A refundable deposit of R10 500 activates your bidder number.</p></div>
            <div class="step"><div class="step-icon"><i class="fa-solid fa-car-side"></i></div><h3>View the vehicle</h3><p>Go through the photos and specifications, then see it in person on a <?= e(VIEWING_DAY) ?> viewing day.</p></div>
            <div class="step"><div class="step-icon"><i class="fa-solid fa-gavel"></i></div><h3>Place your bids</h3><p>Bid from your phone or computer. A bid in the final two minutes adds two minutes, so every bidder can respond.</p></div>
            <div class="step"><div class="step-icon"><i class="fa-solid fa-key"></i></div><h3>Pay and collect</h3><p>Pay the balance, sign for your documents and drive off, or let us deliver free anywhere in South Africa.</p></div>
        </div>
    </div>
</section>

<?php if ($events): ?>
<section class="section section-alt">
    <div class="container">
        <div class="section-head">
            <div><h2>This week's auctions</h2><p>Open a catalogue and place your bids before the first lot closes.</p></div>
            <a class="view-all" href="<?= url('auctions.php') ?>">Auction calendar</a>
        </div>
        <div class="event-grid">
            <?php foreach ($events as $event) { include __DIR__ . '/includes/event-card.php'; } ?>
        </div>
    </div>
</section>
<?php endif; ?>

<div class="source-band" id="our-vehicles">
    <div class="container">
        <h2>Where our vehicles come from</h2>
        <p class="source-intro">Banks and financial institutions release vehicles to Momentum Auctions from <strong>liquidations, insolvencies and repossessions</strong>. We sell each one on their behalf, exactly as it was received: there is no showroom stock and nothing can be ordered in.</p>
        <div class="source-points source-points-5">
            <?php foreach ([
                ['fa-fingerprint', 'A single unit', 'When it is sold, there is no second one.'],
                ['fa-shuffle', 'New lots every week', 'What arrives depends on the institutions.'],
                ['fa-magnifying-glass', 'Voetstoots', 'View it on viewing day before you bid.'],
                ['fa-ban', 'Nothing to order', 'Set an alert and act when it comes in.'],
                ['fa-scale-balanced', 'Bidders set the price', 'Forced sales, decided on the auction floor.'],
            ] as [$icon, $head, $text]): ?>
                <div class="source-point"><i class="fa-solid <?= e($icon) ?>"></i><div><strong><?= e($head) ?></strong><span><?= e($text) ?></span></div></div>
            <?php endforeach; ?>
        </div>
        <div class="source-bottom">
            <p><strong>We are auctioneers, not a dealership.</strong> The lots on the floor are the only vehicles available.
                <a href="<?= url('about.php') ?>#our-vehicles">Read more</a></p>
            <div class="source-actions">
                <a class="btn btn-brand btn-sm" href="<?= url('auctions.php') ?>"><i class="fa-solid fa-calendar-days"></i> Auction calendar</a>
                <a class="btn btn-outline btn-sm" href="<?= url('alerts.php') ?>"><i class="fa-solid fa-bell"></i> Notify me</a>
            </div>
        </div>
    </div>
</div>

<section class="section">
    <div class="container">
        <?php $carousel('Specialist picks', 'Lots our valuators rate as the best value on the floor this week.', $hotList, url('inventory.php', ['sort' => 'most_bids']), 'View all'); ?>
        <?php // A row per group, newest first, without the lots already shown above.
        foreach (CATEGORY_GROUPS as $groupKey => [$groupName, $groupCategories]) {
            $groupLots = array_values(array_filter(
                fetch_vehicles("v.status IN ('active','coming_soon') AND " . category_group_sql($groupKey), [], 'COALESCE(v.source_created_at, v.created_at) DESC, v.id DESC', 20),
                static fn(array $lot): bool => !isset($shown[(int) $lot['id']])));
            $carousel($groupName, 'Recently added ' . mb_strtolower(implode(' and ', array_map(static fn($c) => CATEGORIES[$c], $groupCategories))) . ' on auction.',
                array_slice($groupLots, 0, 10), url('inventory.php', ['group' => $groupKey]), 'View all');
        } ?>
    </div>
</section>

<?php require __DIR__ . '/includes/winners-strip.php'; ?>

<?php if (!current_user()): ?>
<div class="container">
    <div class="finance-band register-band">
        <div>
            <h3>Opening a bidder account costs nothing.</h3>
            <p>A refundable registration deposit activates your bidder number. If you win, it counts towards the price; if you don't buy, it comes back to you in full.</p>
        </div>
        <a class="btn btn-brand" href="<?= url('register.php') ?>">Open an account</a>
    </div>
</div>
<?php endif; ?>

<section class="section">
    <div class="container">
        <div class="section-head">
            <div><h2>Visit Momentum Auctions</h2><p>Viewing every <?= e(VIEWING_DAY) ?> at the auction warehouse is for <strong>registered bidders only</strong>. Cash Deal and in-house finance buyers test drive at our head office in Centurion, or on delivery, once they have their Buyer&rsquo;s Code.</p></div>
            <a class="view-all" href="<?= url('contact.php') ?>">Directions</a>
        </div>
        <div class="location-cards">
            <article class="location-card">
                <iframe title="Map of our head office in Centurion" src="https://maps.google.com/maps?q=53%20Sterling%20Road%2C%20Samrand%20Business%20Park%2C%20Centurion&amp;z=14&amp;output=embed" style="display:block;width:100%;height:270px;border:0" loading="lazy" referrerpolicy="no-referrer-when-downgrade"></iframe>
                <div>
                    <span class="eyebrow"><i class="fa-solid fa-building"></i> Head office</span>
                    <h3>Samrand Business Park, Centurion</h3>
                    <p><?= e(COMPANY_HEAD_OFFICE) ?></p>
                    <p class="location-note">Client services, finance and administration. <strong>Cash Deal and in-house finance test drives</strong>, booked once you have your Buyer&rsquo;s Code.</p>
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
            <div><h2>Client testimonials</h2><p>In the words of buyers who bid, won and drove away.</p>
                <?php if ($google): ?><p class="mb-0"><?= google_rating_badge($google) ?></p><?php endif; ?></div>
            <a class="view-all" href="<?= url('testimonials.php') ?>">Read more</a>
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
            <div><h2>Motoring news</h2><p>The latest from South Africa's motoring press.</p></div>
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
        <span class="eyebrow" style="color:var(--accent)">After a particular vehicle?</span>
        <h2>Let the right lot <span>find you.</span></h2>
        <p>Give us the make, type or budget and we will email you as soon as a matching vehicle is released to us.</p>
        <a class="btn btn-outline-accent" href="<?= url('alerts.php') ?>">Create an alert</a>
    </div>
    <div class="cta-yellow">
        <h2>Bid with Momentum</h2>
        <ul class="check-list">
            <li>Private vehicles, SUVs and bakkies</li>
            <li>Trucks and commercial vehicles</li>
            <li>Trailers of every type</li>
            <li>Earthmoving, construction and farm equipment</li>
        </ul>
        <a class="btn btn-dark btn-lg" href="<?= url('register.php') ?>"><i class="fa-solid fa-gavel"></i> Create a free account</a>
    </div>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
