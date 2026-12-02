<?php
require_once __DIR__ . '/config.php';
close_expired_auctions();

$stats = site_stats();
$options = filter_options();

$page_title = 'About us';
$page_description = 'Momentum Auctions (Pty) Ltd auctions vehicles, trucks and equipment released by financial institutions. Established in 2010. Head office in Centurion, auction warehouse in Randfontein.';
$active_nav = 'about';
require __DIR__ . '/includes/header.php';
?>

<section class="page-banner page-banner-image" style="background-image:url('<?= asset('img/hero-truck-sunset.jpg') ?>')">
    <div class="container">
        <div class="crumbs"><a href="<?= url('index.php') ?>">Home</a><span>About us</span></div>
        <h1>About <?= e(SITE_NAME) ?></h1>
        <p>Excellence, honesty and integrity since <?= COMPANY_FOUNDED ?>.</p>
    </div>
</section>

<section class="section">
    <div class="container content-grid">
        <div>
            <span class="eyebrow"><i class="fa-solid fa-gavel"></i> Company overview</span>
            <h2>A Proudly South African auction house</h2>
            <p><?= e(COMPANY_LEGAL_NAME) ?> was established in <?= COMPANY_FOUNDED ?>. In 2015, management took the decision to convert the close corporation to a (Pty) Ltd to conform with B-BBEE standards.</p>
            <p>We are an experienced service provider specialising in the auctioning and selling of private vehicles, earthmoving equipment, trucks, commercial vehicles and construction equipment. Each deal is tailor-made by our specialist team of professional auctioneers and valuators, so that you have peace of mind buying through us and at one of our auctions.</p>
            <p>We do not buy vehicles or keep stock of our own. Financial institutions release vehicles to us from <strong>liquidations, insolvencies and repossessions</strong>, and we sell them on their behalf. Only what is advertised is available, and once a lot is sold it is gone. You bid, pay and collect through us.</p>
            <p>Our timed online auctions run every week. Registered bidders view the lots at our auction warehouse in Randfontein on viewing day; Pre-Auction and in-house finance clients test drive at our head office in Centurion. Documents, payment and handover are completed in one stop.</p>
            <div class="row mt-2">
                <a class="btn btn-brand" href="<?= url('auctions.php') ?>"><i class="fa-solid fa-gavel"></i> Browse auctions</a>
                <a class="btn btn-outline" href="<?= url('contact.php') ?>">Contact our team</a>
            </div>
        </div>
        <div class="panel" style="padding:1.5rem">
            <h3 style="margin-top:0">Our operation</h3>
            <ul class="check-list">
                <li>Timed online auctions every week, with live floor auctions in Randfontein</li>
                <li>More than 150 vehicles sold monthly, well below retail prices</li>
                <li>A sales team of 15 full-time consultants to sell vehicles promptly off the floor</li>
                <li>A comprehensive advertising programme behind every weekly auction</li>
                <li>Free delivery anywhere in South Africa; delivery quoted across the SADC region</li>
                <li>Experienced auctioneers and a computerised auction system for swift, accurate administration</li>
                <li>Dedicated auctions conducted for individual financial institutions</li>
            </ul>
            <p class="help" style="margin-bottom:0"><strong>Head office:</strong> <?= e(COMPANY_HEAD_OFFICE) ?><br><strong>Auction warehouse:</strong> <?= e(COMPANY_ADDRESS) ?><br><?= e(COMPANY_REGISTRATION) ?></p>
        </div>
    </div>
</section>

<section class="section section-alt">
    <div class="container">
        <div class="info-cards">
            <div class="info-card"><i class="fa-solid fa-eye"></i><div><h3>Our vision</h3><p>To remain the leading, commercially sustainable and innovative auctioneering company in Southern Africa: conducting business to the benefit of our clients, staff and shareholders, and producing productive, fair auctions with the highest level of professionalism and excellence.</p></div></div>
            <div class="info-card"><i class="fa-solid fa-bullseye"></i><div><h3>Our mission</h3><p>To deliver cost-effective and efficient services to all our clients by continuously developing and applying auctioneering strategies of the highest standard; to hold our position as a recognised brand in the auctioneering industry; and to contribute positively to the next generation of entrepreneurs.</p></div></div>
            <div class="info-card"><i class="fa-solid fa-key"></i><div><h3>Keys to success</h3><p>Experience has taught us that quality takes priority over quantity, and that transparency coupled with immaculate client service is imperative. We invest in every individual matter, so our service keeps improving and the risk of human error is kept to a minimum.</p></div></div>
            <div class="info-card"><i class="fa-solid fa-scale-balanced"></i><div><h3>Our values</h3><p>Excellence, honesty, integrity, customer focus, innovation and professionalism, in every auction and every transaction.</p></div></div>
        </div>
    </div>
</section>

<div class="source-band source-band-page" id="our-vehicles">
    <div class="container">
        <h2>Understanding our vehicles: what you see is what you get</h2>
        <p class="source-intro">We don't keep a retail showroom or order vehicles to spec. Every vehicle we auction comes to us through
            <strong>liquidation, repossession or insolvency</strong> — it was previously owned by a company or individual and is now being sold
            to settle debts or obligations. We auction exactly what we receive. There is no "ordering in" a specific model, colour or spec.</p>
        <p class="source-sub">What this means for you</p>
        <div class="source-points source-points-5">
            <?php foreach ([
                ['fa-fingerprint', 'Every vehicle is one of a kind', 'Each vehicle is unique in our yard. We can\'t source a second unit of the same vehicle if you miss one — once it\'s sold, it\'s gone.'],
                ['fa-shuffle', 'Availability is unpredictable', 'Stock depends entirely on what comes in through liquidations and repossessions. After a specific make or model? Watch our auctions regularly rather than expect it on demand.'],
                ['fa-magnifying-glass', 'Condition reflects prior use', 'Vehicles are sold as is (voetstoots). They may have wear, missing parts or unknown history — we recommend inspecting before bidding.'],
                ['fa-ban', 'No custom orders', 'We can\'t promise a future unit. The best strategy is to register, monitor upcoming auctions, and bid when your target appears.'],
                ['fa-scale-balanced', 'Fair, transparent pricing', 'Because these are forced sales, you often get below-market prices — but you compete with other bidders on the day.'],
            ] as [$icon, $head, $text]): ?>
                <div class="source-point"><i class="fa-solid <?= e($icon) ?>"></i><div><strong><?= e($head) ?></strong><span><?= e($text) ?></span></div></div>
            <?php endforeach; ?>
        </div>
        <div class="source-bottom">
            <p><strong>Bottom line:</strong> we are an auction channel for liquidated, repossessed and insolvent assets — not a dealership.
                What's in the auction is what's available, so if you want something specific, stay close to our auction schedule and be ready to act when it appears.</p>
            <div class="source-actions">
                <a class="btn btn-brand btn-sm" href="<?= url('auctions.php') ?>"><i class="fa-solid fa-calendar-days"></i> Upcoming auctions</a>
                <a class="btn btn-outline btn-sm" href="<?= url('alerts.php') ?>"><i class="fa-solid fa-bell"></i> Alert me when it comes in</a>
            </div>
        </div>
    </div>
</div>

<section class="stats-band" style="background-image:url('<?= asset('img/band-quarry.jpg') ?>')">
    <div class="container stats-grid">
        <div><div class="stat-num" data-count="<?= $stats['years'] ?>"><?= $stats['years'] ?></div><div class="stat-label">Years of experience</div></div>
        <div><div class="stat-num" data-count="<?= $stats['sold'] ?>"><?= number_format($stats['sold']) ?></div><div class="stat-label">Vehicles sold</div></div>
        <div><div class="stat-num" data-count="<?= $stats['auctions_held'] ?>"><?= number_format($stats['auctions_held']) ?></div><div class="stat-label">Auctions held</div></div>
        <div><div class="stat-num" data-count="<?= $stats['in_stock'] ?>"><?= number_format($stats['in_stock']) ?></div><div class="stat-label">Lots on auction now</div></div>
    </div>
</section>

<section class="section section-alt">
    <div class="container">
        <div class="section-head"><div><h2>What we do</h2><p>One team for buying, selling, financing and collecting.</p></div></div>
        <div class="info-cards">
            <div class="info-card"><i class="fa-solid fa-gavel"></i><div><h3>Timed online auctions</h3><p>Cars, bakkies, trucks, trailers and plant, all on a published closing schedule and open to registered bidders anywhere.</p></div></div>
            <div class="info-card"><i class="fa-solid fa-car-side"></i><div><h3>Viewing every <?= e(VIEWING_DAY) ?></h3><p>Registered bidders can drive a lot in our pre-auction area, <?= e(VIEWING_HOURS) ?>, then collect with documents and handover in one stop.</p></div></div>
            <div class="info-card"><i class="fa-solid fa-hand-holding-dollar"></i><div><h3>We sell for you</h3><p>One vehicle or a whole fleet — we handle the photos, the reserve, the sale and the paperwork.</p></div></div>
            <div class="info-card"><i class="fa-solid fa-handshake"></i><div><h3>Finance, through us</h3><p>We finance the vehicles on our auctions in house — no bank, no credit check, no ITC.</p></div></div>
        </div>
    </div>
</section>

<section class="cta-split">
    <div class="cta-dark">
        <h2>Looking for your next <span>vehicle?</span></h2>
        <p>Hatchbacks, SUVs, double cabs, trucks, trailers and plant closing on auction now.</p>
        <a class="btn btn-outline-accent" href="<?= url('inventory.php') ?>">See all stock</a>
    </div>
    <div class="cta-yellow">
        <h2>Want a specific vehicle?</h2>
        <p>Stock changes every week. Set an alert and we email you when the make, type or budget you want comes in.</p>
        <a class="btn btn-dark btn-lg" href="<?= url('alerts.php') ?>"><i class="fa-solid fa-bell"></i> Set a vehicle alert</a>
    </div>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
