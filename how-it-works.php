<?php
require_once __DIR__ . '/config.php';

$faqs = [
    'Does it cost anything to register?' => 'Browsing the catalogue, creating your account and placing a bid are all free. Taking a vehicle home is what costs: a registration deposit of ' . registration_deposit_range() . ' issues your bidder number and makes your bids count when a lot closes. It is refunded in full if you do not win a lot, and it goes towards your purchase if you do — it can also be moved across to a Pre-Auction purchase.',
    'Can I bid before my registration is paid?' => 'Yes, and you are welcome to. Your bids show on the lot and push the price along like anybody else' . "'" . 's. But when the lot closes the hammer falls on the highest bid from a bidder whose registration is paid, so an unpaid bid buys nothing. Pay before the lot you want closes and your bid counts.',
    'How do I get a bidder number?' => 'Send us a short motivation — what you are looking for, what you can put down and what you can manage a month. We come back with a quote for the registration deposit and, if you want it, finance on our own paper with no credit check. The number is issued the day the deposit reflects.',
    'Can I inspect or test drive a lot before I bid?' => 'Yes, and we encourage it. Viewing is every ' . VIEWING_DAY . ', ' . VIEWING_HOURS . ', at our auction warehouse at ' . COMPANY_ADDRESS . ', for registered bidders only — bring your bidder number. Buying on Pre-Auction or in-house finance? Your test drive is at our head office, ' . COMPANY_HEAD_OFFICE . ', once you have your Buyer\'s Code. Call ' . COMPANY_PHONE . ' if you need a particular lot pulled out for you, and please confirm everything in a listing before you bid.',
    'Is my bid binding?' => 'Yes. A bid is an offer to buy the unit at that amount, so please check the amount before confirming. Bids cannot be withdrawn.',
    'What does "on reserve" mean?' => 'Most lots have a confidential reserve price. The progress bar on a lot turns green once the highest bid meets the reserve. A lot that closes below reserve may still be approved by the seller — we will contact the highest bidder.',
    'Why did the closing time change?' => 'When a bid is placed in the final two minutes of a lot, that lot is extended by two minutes. This gives every bidder a fair chance to respond and stops last-second sniping.',
    'Can I bid against myself?' => 'Only until the reserve is met. Once your bid meets the reserve and you are the highest bidder, you can\'t raise your own bid.',
    'What is Pre-Auction?' => 'Any lot that has not taken a bid yet can be bought at its Pre-Auction price. You choose a commitment of ' . implode('% to ', buynow_range()) . '% of the price — part of the price, not an extra cost — and we approve it. Once it is paid the vehicle is held in your name and you get a Buyer\'s Code to inspect and test drive it at our head office. Then you pay the balance, or ask for your commitment back. Once a lot receives its first bid it is sold on auction only.',
    'What happens when I win?' => 'Our sales team contacts the winning bidder to confirm the invoice, payment and collection arrangements. You can follow lots you have won under My account.',
    'Can I get finance?' => 'Yes, from us. We finance the vehicles on our auctions in house: no bank, no credit check, no ITC and no bureau inquiry. Tell us what you are after and what you can put down, and we come back with a quote, so you know what you can spend before you bid.',
    'Do you sell to buyers outside South Africa?' => 'Yes — we regularly supply trucks and equipment to Botswana, Namibia, Zimbabwe, Zambia and Mozambique. Contact us to discuss cross-border arrangements.',
];
$increments = [
    ['Cars & bakkies', 2500],
    ['Trucks, trailers, plant & farm equipment', 5000],
];

$page_title = 'Bidder guide & FAQ';
$page_description = 'How Momentum Auctions timed online auctions work: registration and deposits, which bids count at the hammer, bid increments, reserve prices, anti-sniping, Wednesday viewing, in-house finance and collection.';
$active_nav = 'how';
require __DIR__ . '/includes/header.php';
?>

<section class="page-banner">
    <div class="container">
        <div class="crumbs"><a href="<?= url('index.php') ?>">Home</a><span>How to bid</span></div>
        <h1>The Momentum bidder's guide</h1>
        <p>From opening an account to collecting your keys: what to know before you place a bid with Momentum Auctions.</p>
    </div>
</section>

<section class="section">
    <div class="container">
        <div class="steps">
            <div class="step"><div class="step-icon"><i class="fa-solid fa-user-plus"></i></div><h3>Register</h3><p>Open an account and bid straight away. A refundable deposit of <?= e(registration_deposit_range()) ?> issues your bidder number and makes those bids count.</p></div>
            <div class="step"><div class="step-icon"><i class="fa-solid fa-car-side"></i></div><h3>Inspect &amp; test drive</h3><p>Study the photos and specs, then come to a <?= e(VIEWING_DAY) ?> viewing, <?= e(VIEWING_HOURS) ?> — registered bidders only.</p></div>
            <div class="step"><div class="step-icon"><i class="fa-solid fa-gavel"></i></div><h3>Bid online</h3><p>Enter the asking bid or more. Late bids extend the lot by two minutes.</p></div>
            <div class="step"><div class="step-icon"><i class="fa-solid fa-key"></i></div><h3>Pay &amp; drive</h3><p>Settle up, then collect your documents and your vehicle at the handover desk.</p></div>
        </div>
    </div>
</section>

<section class="section section-alt">
    <div class="container content-grid" style="align-items:start">
        <div class="stack">
            <div class="panel">
                <div class="panel-head">Bid increments</div>
                <div class="panel-body">
                    <p>The asking bid is the current highest bid plus one increment. You may bid more than the asking bid.
                       The increment is the same at every price:</p>
                    <ul class="spec-list">
                        <?php foreach ($increments as [$range, $increment]): ?>
                            <li><span><?= e($range) ?></span><span><?= e(format_rand($increment)) ?></span></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </div>
            <div class="info-cards">
                <div class="info-card"><i class="fa-solid fa-hourglass-half"></i><div><h3>Staggered closing</h3><p>Lots close a minute or two apart, in lot order.</p></div></div>
                <div class="info-card"><i class="fa-solid fa-shield-halved"></i><div><h3>Anti-sniping</h3><p>A bid in the last two minutes adds two minutes to that lot.</p></div></div>
            </div>
        </div>
        <div>
            <h2>Questions bidders ask us</h2>
            <div class="faq-list">
                <?php foreach ($faqs as $question => $answer): ?>
                    <details class="faq-item">
                        <summary><?= e($question) ?></summary>
                        <div><?= e($answer) ?></div>
                    </details>
                <?php endforeach; ?>
            </div>
            <p class="mt-2">Still have a question? <a class="view-all" href="<?= url('contact.php', ['subject' => 'Auctions & Bidding']) ?>">Contact our team</a> or call <?= e(COMPANY_PHONE_LINES) ?>.</p>
        </div>
    </div>
</section>

<section class="section">
    <div class="container">
        <div class="section-head">
            <div><h2>Ways to buy from Momentum</h2><p>Bid against the clock, reserve a lot before the bidding starts, or finance it in-house.</p></div>
        </div>
        <div class="buy-options">
            <a class="buy-option" href="<?= url('live-auction.php') ?>">
                <i class="fa-solid fa-gavel"></i>
                <h3>Live &amp; online auctions</h3>
                <p>One registration, two ways to bid: online every week, or on the Randfontein floor every week.</p>
                <span class="view-all">How auctions work</span>
            </a>
            <a class="buy-option" href="<?= url('pre-auction.php') ?>">
                <i class="fa-solid fa-lock"></i>
                <h3>Pre-Auction</h3>
                <p>Reserve a lot that has taken no bids at a fixed price, drive it on a viewing day, then decide.</p>
                <span class="view-all">How Pre-Auction works</span>
            </a>
            <a class="buy-option" href="<?= url('in-house-finance.php') ?>">
                <i class="fa-solid fa-handshake"></i>
                <h3>In-house finance</h3>
                <p>No credit checks, no ITC, no bureau inquiries. Deposits from R10 500, terms up to 72 months.</p>
                <span class="view-all">How in-house finance works</span>
            </a>
        </div>
    </div>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
