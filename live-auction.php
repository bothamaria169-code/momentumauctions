<?php
/**
 * Live & Online Auctions — how registration, the bidder number and the two sale
 * formats work. The bidding rules themselves live on how-it-works.php.
 */
require_once __DIR__ . '/config.php';
close_expired_auctions();

$events = auction_events_with_stats();

$steps = array_map(static fn(array $step): array => [$step[1], $step[2]], bidder_guide_steps());   // the same guide new bidders get

$faqs = [
    'Do I need to register separately for live and online bidding?' => 'No. One registration and one bidder number let you bid either way, on any Momentum auction.',
    'Is my registration deposit refundable?' => 'Yes — in full, if you do not win a lot. If you do win, it is applied directly toward your purchase price.',
    'Can online bidders win against floor bidders?' => 'Yes. The auctioneer takes bids from both the floor and the online platform in the same live auction — the highest bid wins, wherever it came from.',
    'What happens if I win and do not pay?' => 'Pay within ' . payment_window_label() . ' of the auction closing. Unpaid after that, the sale can be cancelled and your registration deposit may be forfeited.',
    'What happens to a vehicle with no bids?' => 'A vehicle that receives no bids on the online auction moves to live bidding at our next live auction. Until then you can buy it outright with Pre-Auction.',
    'Can I bring a mechanic?' => 'Yes. You are welcome to bring a trusted mechanic to your preview, and again when you come to view and collect a vehicle you have won.',
    'Can I walk in to view a vehicle?' => 'No. Previews and test drives happen on one day a week — every ' . VIEWING_DAY . ', ' . VIEWING_HOURS . ' — and are limited to registered bidders, so bring your bidder number. Photos and inspection reports stay open online to everybody, any day of the week.',
];

$page_title = 'Live & online auctions';
$page_description = 'How Momentum Auctions live and online auctions work: one registration, one bidder number, a refundable R10 500 registration deposit, weekly online sales and live floor auctions every week in Randfontein.';
$page_image = absolute_link(asset('img/hero-trucks-dark.jpg'));
$active_nav = 'how';
require __DIR__ . '/includes/header.php';
?>

<section class="page-banner page-banner-image" style="background-image:url('<?= asset('img/hero-trucks-dark.jpg') ?>')">
    <div class="container">
        <div class="crumbs"><a href="<?= url('index.php') ?>">Home</a><a href="<?= url('how-it-works.php') ?>">How to bid</a><span>Live &amp; online auctions</span></div>
        <span class="eyebrow"><i class="fa-solid fa-gavel"></i> Register &middot; Bid &middot; Win</span>
        <h1>Live and online auctions at Momentum</h1>
        <p>Register once, then bid on the auction floor in Randfontein or online from wherever you are.</p>
    </div>
</section>

<section class="section">
    <div class="container content-grid" style="align-items:start">
        <div>
            <h2>One bidder number, two auction rooms</h2>
            <p>Momentum Auctions holds live and online auctions every week. Online bidding gives you first pick of fresh stock,
               the flexibility to bid from anywhere and a lot that closes on a published schedule. Register once and you can bid
               online any week, or join us on the auction floor in Randfontein for the live sale.</p>
            <p>Registration is quick and only needs to be done once to take part in any of our auctions. A single
               registration deposit secures your bidder number and confirms you are a serious buyer before you open the
               online bidding portal or step onto the floor.</p>
            <div class="row mt-2">
                <?php if (!current_user()): ?>
                    <a class="btn btn-brand" href="<?= url('register.php') ?>"><i class="fa-solid fa-user-plus"></i> Create your bidder account</a>
                <?php else: ?>
                    <a class="btn btn-brand" href="<?= url('account.php') ?>"><i class="fa-solid fa-user"></i> My bids &amp; watchlist</a>
                <?php endif; ?>
                <a class="btn btn-outline" href="<?= url('auctions.php') ?>">See the catalogues</a>
            </div>
        </div>
        <div class="guide-stats">
            <div class="guide-stat"><strong>Weekly</strong><span>Online auctions — new stock every week</span></div>
            <div class="guide-stat"><strong>Every week</strong><span>Live floor auctions in Randfontein</span></div>
            <div class="guide-stat"><strong>R10 500</strong><span>Minimum registration deposit, either way</span></div>
        </div>
    </div>
</section>

<section class="section section-alt">
    <div class="container content-grid" style="align-items:start">
        <div>
            <h2>The advantages of bidding online</h2>
            <ul class="check-list">
                <li><strong>Four times the opportunities.</strong> A new online auction every week against two live sales a month means far more chances to find and win the right vehicle.</li>
                <li><strong>Fresh stock, every week.</strong> Online catalogues turn over weekly, so you always see the newest arrivals.</li>
                <li><strong>Bid from anywhere.</strong> No travel to Randfontein and no waiting for a sale date that suits your diary.</li>
                <li><strong>One registration, every auction.</strong> Register once and your bidder number works for every online and live Momentum auction.</li>
                <li><strong>Your deposit works for you.</strong> It is refundable if you do not win a lot, and it counts toward your purchase if you do.</li>
            </ul>
        </div>
        <div class="panel">
            <div class="panel-head">Online vs. live floor auctions</div>
            <div class="panel-body table-wrap">
                <table class="table">
                    <thead><tr><th></th><th>Online</th><th>Live floor</th></tr></thead>
                    <tbody>
                        <tr><td>Frequency</td><td>Every week</td><td>Every week</td></tr>
                        <tr><td>Where you bid from</td><td>Anywhere, by phone or computer</td><td>Our Randfontein auction warehouse</td></tr>
                        <tr><td>Registration</td><td>Same bidder number</td><td>Same bidder number</td></tr>
                        <tr><td>Preview the vehicle</td><td>Full photos and inspection report online; in-person preview by appointment</td><td>In-person preview by appointment, registered clients only</td></tr>
                        <tr><td>Compete against</td><td>Floor and online bidders together</td><td>Floor and online bidders together</td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</section>

<section class="section">
    <div class="container">
        <div class="section-head">
            <div><h2>Five steps from account to keys</h2><p>Clear and documented at every stage.</p></div>
            <a class="view-all" href="<?= url('how-it-works.php') ?>">Bidding rules &amp; FAQ</a>
        </div>
        <ol class="step-list">
            <?php foreach ($steps as $i => [$title, $body]): ?>
                <li>
                    <span class="step-num"><?= $i + 1 ?></span>
                    <div><h3><?= e($title) ?></h3><p><?= e($body) ?></p></div>
                </li>
            <?php endforeach; ?>
        </ol>

        <div class="callout mt-3">
            <div class="callout-icon"><i class="fa-solid fa-wallet"></i></div>
            <div>
                <h3>Your registration deposit</h3>
                <p>A minimum of R10 500 is required to register as a bidder, whether you bid from the floor or online. It is
                   refunded in full if you do not win a lot at that auction. If you win and do not complete payment, the
                   deposit may be forfeited.</p>
            </div>
        </div>

        <div class="callout callout-warn">
            <div class="callout-icon"><i class="fa-solid fa-calendar-check"></i></div>
            <div>
                <h3>Previews — registered clients only</h3>
                <p>Vehicle previews and test drives are every <?= e(VIEWING_DAY) ?>, <?= e(VIEWING_HOURS) ?>, and strictly limited to registered bidders.
                   No walk-ins. Online photos and inspection reports stay open to every registered client, any day of the week.</p>
            </div>
        </div>
    </div>
</section>

<section class="section section-alt">
    <div class="container">
        <div class="section-head">
            <div><h2>Inside our online bidding system</h2><p>Online bidders take part in the same auction as the floor, not a separate sale.</p></div>
        </div>
        <p>Every bid placed online appears to the auctioneer and the floor in real time, and every floor bid appears to
           online bidders just as fast.</p>
        <div class="content-grid mt-2" style="align-items:start">
            <div class="panel">
                <div class="panel-head">How online bidding works</div>
                <div class="panel-body">
                    <ul class="spec-list">
                        <li><span>Frequency</span><span>A new online auction every week</span></li>
                        <li><span>Access</span><span>Log in with your bidder number on auction day</span></li>
                        <li><span>Viewing</span><span>Photos and inspection report per lot; in-person by appointment</span></li>
                        <li><span>Placing a bid</span><span>One click confirms your bid at the next increment</span></li>
                        <li><span>Winning a lot</span><span>Invoice emailed the same day, deposit applied automatically</span></li>
                    </ul>
                </div>
            </div>
            <div class="panel">
                <div class="panel-head">Documents required to register</div>
                <div class="panel-body">
                    <ul class="check-list mb-0">
                        <li>Copy of your valid South African ID document</li>
                        <li>Proof of residential address, not older than three months</li>
                        <li>Contact details — primary number, alternative number and email</li>
                    </ul>
                    <p class="help mt-1 mb-0">Create your account online, then send these to our team to activate your bidder number.</p>
                </div>
            </div>
        </div>

        <div class="info-cards mt-3">
            <div class="info-card"><i class="fa-solid fa-file-invoice"></i><div><h3>Same-day invoice</h3><p>Floor or online, your invoice is issued the same day with your registration deposit already applied.</p></div></div>
            <div class="info-card"><i class="fa-solid fa-building-columns"></i><div><h3>Settle the balance</h3><p>Pay the remaining balance within the timeframe stated on your invoice to secure collection.</p></div></div>
            <div class="info-card"><i class="fa-solid fa-key"></i><div><h3>Collect your vehicle</h3><p>Bring your bidder number and ID to collect at our Randfontein warehouse once your balance clears.</p></div></div>
            <div class="info-card"><i class="fa-solid fa-rotate-left"></i><div><h3>If you do not win</h3><p>Your deposit is refunded in full and your bidder number stays active for future auctions.</p></div></div>
        </div>
    </div>
</section>

<?php if ($events): ?>
<section class="section">
    <div class="container">
        <div class="section-head">
            <div><h2>Open for bidding</h2><p>Browse a catalogue and pre-bid before the lots start closing.</p></div>
            <a class="view-all" href="<?= url('auctions.php') ?>">All auctions</a>
        </div>
        <div class="event-grid">
            <?php foreach (array_slice($events, 0, 3) as $event) { include __DIR__ . '/includes/event-card.php'; } ?>
        </div>
    </div>
</section>
<?php endif; ?>

<section class="section section-alt">
    <div class="container content-grid" style="align-items:start">
        <div>
            <h2>Short answers</h2>
            <div class="faq-list">
                <?php foreach ($faqs as $question => $answer): ?>
                    <details class="faq-item"><summary><?= e($question) ?></summary><div><?= e($answer) ?></div></details>
                <?php endforeach; ?>
            </div>
            <p class="mt-2">Still have a question? <a class="view-all" href="<?= url('contact.php', ['subject' => 'Auctions & Bidding']) ?>">Contact our team</a> or call <?= e(COMPANY_PHONE_LINES) ?>.</p>
        </div>
        <aside class="stack">
            <div class="panel">
                <div class="panel-head">Ready to register?</div>
                <div class="panel-body">
                    <p>Share your details ahead of the next auction date and we will issue your bidder number as soon as your
                       registration deposit clears.</p>
                    <?php if (!current_user()): ?>
                        <a class="btn btn-brand btn-block" href="<?= url('register.php') ?>"><i class="fa-solid fa-user-plus"></i> Create your account</a>
                    <?php endif; ?>
                    <a class="btn btn-outline btn-block mt-1" href="<?= url('contact.php', ['subject' => 'Auctions & Bidding']) ?>">Ask about registering</a>
                </div>
            </div>
            <div class="panel">
                <div class="panel-head">Other ways to buy</div>
                <div class="panel-body">
                    <ul class="footer-links" style="color:inherit">
                        <li><a href="<?= url('pre-auction.php') ?>">Pre-auction purchase — no bidding</a></li>
                        <li><a href="<?= url('in-house-finance.php') ?>">In-house finance — no credit checks</a></li>
                        <li><a href="<?= url('how-it-works.php') ?>">Bidding rules, increments &amp; FAQ</a></li>
                    </ul>
                </div>
            </div>
        </aside>
    </div>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
