<?php
/**
 * For buyers in the rest of the SADC: how to buy a vehicle from Momentum in South Africa and
 * have it delivered. The landing page for the "buy from South Africa" Google Ads ad group.
 * Only what the site and the terms already promise: passport registration, online bidding,
 * EFT in Rand, delivery at a quoted cost, duties and paperwork for the buyer.
 */
require_once __DIR__ . '/config.php';

$countries = array_values(array_diff_key(SADC_COUNTRIES, ['ZA' => '']));
$wa = whatsapp_url('Hi Momentum Auctions, I am in ____ and would like a delivery quote for a vehicle.');

$page_title = 'Buy a vehicle from South Africa';
$page_description = 'Buy cars, bakkies, trucks, trailers and plant on auction in South Africa from anywhere in the SADC. Register with your passport, bid online, and we deliver to your country at a quoted cost.';
require __DIR__ . '/includes/header.php';
?>

<section class="page-banner">
    <div class="container">
        <div class="crumbs"><a href="<?= url('index.php') ?>">Home</a><span>Buying from outside South Africa</span></div>
        <h1>Cross-border buyers: South African auctions, delivered</h1>
        <p>Cars, bakkies, trucks, trailers and plant on auction in Randfontein, bought online from anywhere in the SADC.
           We deliver to your country at a cost we quote per vehicle.</p>
        <div class="mt-2" style="display:flex;gap:.6rem;flex-wrap:wrap">
            <a class="btn btn-brand btn-lg" href="<?= url('inventory.php') ?>"><i class="fa-solid fa-car-side"></i> See the vehicles</a>
            <a class="btn btn-outline-accent btn-lg" href="<?= e($wa) ?>" target="_blank" rel="noopener"><i class="fa-brands fa-whatsapp"></i> Ask for a delivery quote</a>
        </div>
    </div>
</section>

<section class="section">
    <div class="container content-grid" style="align-items:start">
        <div>
            <h2>Buying from outside South Africa</h2>
            <ol class="check-list">
                <li><strong>Choose a vehicle.</strong> Every lot has photos, specifications, the opening bid and the closing time.
                    <a class="view-all" href="<?= url('inventory.php', ['group' => 'cars-bakkies']) ?>">Cars &amp; bakkies</a> ·
                    <a class="view-all" href="<?= url('inventory.php', ['group' => 'trucks-trailers']) ?>">Trucks &amp; trailers</a> ·
                    <a class="view-all" href="<?= url('inventory.php', ['group' => 'farm-heavy']) ?>">Farm &amp; plant</a></li>
                <li><strong>Ask for a delivery quote</strong> on WhatsApp before you bid, so you know the full cost to your door.</li>
                <li><strong>Register with your passport.</strong> Choose your country when you register. The registration deposit of
                    <?= e(registration_deposit_range()) ?> activates your bidder number, and is refunded in full if you do not win.</li>
                <li><strong>Bid online</strong> from wherever you are, or reserve a lot that has no bids yet at its opening bid.</li>
                <li><strong>Pay by EFT in Rand.</strong> Your deposit comes off the invoice.</li>
                <li><strong>We deliver</strong> to your country at the quoted cost. Cross-border paperwork, duties and taxes are the buyer's
                    responsibility. Our team tells you what is needed.</li>
            </ol>
            <p class="mb-0">Full details: <a class="view-all" href="<?= url('terms.php') ?>#deposit">auction terms</a> ·
               <a class="view-all" href="<?= url('how-it-works.php') ?>">how our auctions work</a></p>
        </div>
        <div class="form-card">
            <h3>What will delivery cost?</h3>
            <?php require __DIR__ . '/includes/delivery-calc.php'; ?>
            <p class="help mt-2">We deliver to <?= e(implode(', ', $countries)) ?>. Delivery within South Africa is free.</p>
            <h3>Prefer to see it first?</h3>
            <p>View at our auction warehouse in Randfontein: <?= e(VIEWING_DAY_LABEL) ?>, for <strong>registered bidders only</strong>.</p>
            <a class="btn btn-brand" href="<?= url('register.php') ?>"><i class="fa-solid fa-user-plus"></i> Register to bid</a>
            <a class="btn btn-outline mt-1" href="<?= e($wa) ?>" target="_blank" rel="noopener"><i class="fa-brands fa-whatsapp"></i> WhatsApp us</a>
        </div>
    </div>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
