<?php
/**
 * Pre-Auction — buy a vehicle that has no bids yet, at its Pre-Auction price, without a bidding war.
 *
 * The buyer chooses the vehicle, the commitment they want to pay up front (30%–50% of the price)
 * and when they want to view it at our head office. The office approves, suggests a percentage or
 * declines; the rest happens on their private page (buy-now-request.php). See includes/buy-now.php.
 */
require_once __DIR__ . '/config.php';

$user = current_user();
[$minPct, $maxPct] = buynow_range();
$lots = buynow_lots();
$vehicle = input('vehicle') !== '' ? find_vehicle(input('vehicle')) : null;
$taken = $vehicle && buynow_price($vehicle) <= 0;   // took a bid or sold since
if ($taken) {
    $takenTitle = vehicle_title($vehicle);
    $vehicle = null;
}
$errors = [];

if (is_post()) {
    require_csrf();
    if (is_spam_submission()) {
        flash('success', 'Thank you — our team will be in touch.');
        redirect(url('pre-auction.php'));
    }
    $data = [
        'name'      => input('name'),
        'phone'     => input('phone'),
        'alt_phone' => input('alt_phone'),
        'email'     => input('email'),
        'message'   => input('message'),
    ];
    $percent = (int) input('percent');
    if ($data['name'] === '') {
        $errors['name'] = 'Please enter your name.';
    }
    if (!valid_phone($data['phone'])) {
        $errors['phone'] = 'Please enter the number your Buyer\'s Code should be sent to.';
    }
    if (!filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
        $errors['email'] = 'Please enter a valid email address — your letters and invoice go there.';
    }
    if (!$vehicle) {
        $errors['vehicle'] = 'Please choose the vehicle you would like to buy.';
    }
    if ($percent < $minPct || $percent > $maxPct) {
        $errors['percent'] = 'Choose a commitment between ' . $minPct . '% and ' . $maxPct . '%.';
    }
    [$handover, $handoverError] = handover_from_input($vehicle ? ['bn' => ['vehicle_id' => (int) $vehicle['id']]] : []);
    if ($handoverError !== null) {
        $errors['how'] = $handoverError;
    } elseif (($why = finance_viewing_error(input('date'), input('time'))) !== null) {
        $errors['date'] = $why;
    }
    $bank = bank_choice(input('bank'));
    if ($bank === '') {
        $errors['bank'] = 'Please tell us which bank you are with.';
    }
    if (input('understand') === '') {
        $errors['understand'] = 'Please confirm you understand how Pre-Auction works.';
    }
    if (!$errors) {
        $token = buynow_create($data, $vehicle, $percent, input('date'), input('time'), input('mechanic') !== '', input('backup'), $bank, $handover);
        if (input('whatsapp_ok') !== '' && ($bnApp = buynow_find($token))) {
            $bnApp['details']['whatsapp_ok'] = 1;
            buynow_save($bnApp);
        }
        flash('success', 'Your Pre-Auction request is in, and your commitment letter is on its way by email. One more step below: confirm you are going ahead — buyers who confirm are approved first.');
        redirect(url('buy-now-request.php', ['t' => $token]) . '#confirm');
    }
}

$fieldClass = static fn(string $field, string $extra = ''): string => trim('field ' . $extra . (isset($errors[$field]) ? ' field-error' : ''));
$fieldError = static fn(string $field): string => isset($errors[$field]) ? '<span class="error-text">' . e($errors[$field]) . '</span>' : '';
$fee = buynow_withdrawal_fee();
$refundWords = $fee > 0 ? 'refunded less a small admin charge of ' . format_rand($fee) : 'refunded in full';

$privileges = [
    ['fa-tags', 'A bargain price', 'Buy at the vehicle\'s Pre-Auction price — its opening bid, set well below what dealers ask. These are some of the best deals in our yard.'],
    ['fa-hand', 'No bidding war', 'No clock, no outbidding at the last second. One fixed price, agreed up front.'],
    ['fa-lock', 'Yours alone once paid', 'The moment your commitment reflects, the vehicle comes off the auction. Nobody else can bid on it or buy it.'],
    ['fa-magnifying-glass', 'Inspect before you commit fully', 'Take a supervised test drive at our head office, or test drive it on delivery once your commitment is paid — then decide. A trusted mechanic is welcome.'],
    ['fa-rotate-left', 'Not forced to buy', 'Not happy after the test drive? Ask for your commitment back — it is ' . $refundWords . '.'],
    ['fa-user-check', 'No bidder registration needed', 'Just your details. Need finance? We carry the paper ourselves — no bank, no credit check.'],
];
$steps = [
    ['fa-paper-plane', 'Request', 'Choose the vehicle, the commitment you want to pay up front (' . $minPct . '%–' . $maxPct . '%) and when you want to view it.'],
    ['fa-stamp', 'Approval', 'We approve your percentage, or suggest one we can approve. You get your commitment letter by email.'],
    ['fa-file-invoice-dollar', 'Commitment', 'Pay the commitment only into the account on your invoice, and upload your proof of payment.'],
    ['fa-key', 'Buyer\'s Code & test drive', 'We send your six-digit Buyer\'s Code, then confirm your preferred time or agree a new one with you. No code, no entry.'],
    ['fa-flag-checkered', 'Your decision', 'Happy? Pay the balance and drive away. Not for you? Ask for your commitment back.'],
];
$faqs = [
    'Is the commitment an extra cost?' => 'No. It is part of the price, not on top of it, and there are no hidden costs. It comes straight off the Pre-Auction price; the balance is all that is left.',
    'Am I forced to buy after I pay the commitment?' => 'No. You inspect and test drive first. If it is not right for you, ask for your commitment back on your Pre-Auction page — it is ' . $refundWords . '.',
    'How much is the commitment?' => 'You choose between ' . $minPct . '% and ' . $maxPct . '% of the price. We approve it, or suggest a percentage we can approve — you decide whether to go ahead.',
    'Where do I view a Pre-Auction vehicle?' => 'At our head office, ' . COMPANY_HEAD_OFFICE . ', by appointment, with your Buyer\'s Code — or we deliver it to you (free in South Africa) once your commitment is paid, and you test drive it on delivery. The ' . viewing_day_name() . ' previews at the auction warehouse are for auction bidders.',
    'Why no walk-ins?' => 'So your vehicle is ready, a staff member is free to take you through it, and nobody else is looking at "your" vehicle. Appointments keep every viewing calm, private and fair.',
    'What if the vehicle gets a bid first?' => 'Pre-Auction only applies while a vehicle has no bids. The moment it takes a bid it goes to competitive auction — you are welcome to bid on it there.',
];

$page_title = 'Pre-Auction Cash Deals';
$page_description = 'Pre-Auction Cash Deals at Momentum Auctions: secure a vehicle before it reaches the auction floor, with no bidding and no hidden costs. Choose a commitment of ' . $minPct . '%–' . $maxPct . '% (deducted from the price), get your Buyer\'s Code, inspect and test drive at our head office or on delivery, then decide.';
$page_image = absolute_link(asset('img/hero-truck-sunset.jpg'));
$active_nav = 'pre-auction';
require __DIR__ . '/includes/header.php';
?>

<section class="page-banner page-banner-image" style="background-image:url('<?= asset('img/hero-truck-sunset.jpg') ?>')">
    <div class="container">
        <div class="crumbs"><a href="<?= url('index.php') ?>">Home</a><span>Pre-Auction Cash Deals</span></div>
        <span class="eyebrow"><i class="fa-solid fa-bolt"></i> No bidding · no hidden costs</span>
        <h1>Pre-Auction Cash Deals</h1>
        <p>Secure your vehicle before it reaches the auction floor. Financial institutions release these vehicles to us from liquidations, insolvencies and repossessions; with a Pre-Auction Cash Deal we classify you as the buyer, so you need not bid or pay more.</p>
        <a class="btn btn-brand mt-1" href="#reserve"><i class="fa-solid fa-bolt"></i> Request Pre-Auction</a>
    </div>
</section>

<section class="section">
    <div class="container">
        <div class="section-head"><div><h2>Your Pre-Auction privileges</h2><p>Why a Pre-Auction Cash Deal is the most certain way to buy from Momentum Auctions.</p></div></div>
        <div class="bn-privileges">
            <?php foreach ($privileges as [$icon, $title, $text]): ?>
                <div><i class="fa-solid <?= e($icon) ?>"></i><h3><?= e($title) ?></h3><p><?= e($text) ?></p></div>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<section class="section section-alt">
    <div class="container">
        <div class="section-head"><div><h2>How it works: five clear steps</h2><p>Our finance and legal department confirms every step in writing: an offer to purchase with a sales agreement attached, followed on your own Pre-Auction page.</p></div></div>
        <ol class="bidder-guide">
            <?php foreach ($steps as $i => [$icon, $title, $text]): ?>
                <li><span class="bg-num"><?= $i + 1 ?></span><div><strong><i class="fa-solid <?= e($icon) ?>"></i> <?= e($title) ?></strong><p><?= e($text) ?></p></div></li>
            <?php endforeach; ?>
        </ol>
    </div>
</section>

<section class="section">
    <div class="container content-grid" style="align-items:start">
        <div>
            <h2>Your price: the opening bid</h2>
            <p>Every vehicle has an <strong>opening bid</strong> — the figure auction bidding starts from, set well below what dealers ask.
               With Pre-Auction you buy it at exactly that figure. On auction, bidders would push it higher; with Pre-Auction nobody can.</p>
            <h2 class="mt-2">The commitment, explained</h2>
            <p>To take a vehicle off the auction for you, we ask for a commitment of <strong><?= $minPct ?>% to <?= $maxPct ?>%</strong> of the price — you choose how much.</p>
            <ul class="check-list">
                <li><strong>Not an extra or hidden cost.</strong> It is deducted from the total price. You only ever pay the price.</li>
                <li><strong>Not a promise to buy.</strong> After your inspection and test drive you either pay the balance, or ask for it back.</li>
                <li><strong>Approved by a person.</strong> We approve your percentage, or suggest one we can approve — and you decide.</li>
            </ul>
        </div>
        <div class="panel">
            <div class="panel-head">Example: a R120 000 vehicle at 40%</div>
            <div class="panel-body">
                <ul class="spec-list mb-0">
                    <li><span>Pre-Auction price</span><span>R120 000</span></li>
                    <li><span>Commitment (40%) — paid up front</span><span>R48 000</span></li>
                    <li><span>Balance — only if you go ahead</span><span>R72 000</span></li>
                    <li><span>Total you pay</span><span><strong>R120 000</strong></span></li>
                </ul>
            </div>
        </div>
    </div>
</section>

<section class="section section-alt">
    <div class="container">
        <div class="section-head"><div><h2>Viewing: by appointment, with your Buyer's Code</h2><p>Clear rules keep it calm, fair and safe for everyone.</p></div></div>
        <div class="bn-rules">
            <div class="hot"><h3><i class="fa-solid fa-key"></i> No Buyer's Code, no entry</h3><p>Your six-digit code is sent once your commitment reflects. Keep it safe and never share it.</p></div>
            <div><h3><i class="fa-solid fa-building"></i> Pre-Auction viewings: head office</h3><p><?= e(COMPANY_HEAD_OFFICE) ?> — by appointment. Bring your ID, licence and a trusted mechanic if you like.</p></div>
            <div><h3><i class="fa-solid fa-warehouse"></i> <?= e(viewing_day_name()) ?> previews: auction warehouse</h3><p>The weekly previews at <?= e(COMPANY_ADDRESS_SHORT) ?> are for auction bidders, not Pre-Auction.</p></div>
            <div><h3><i class="fa-solid fa-ban"></i> No walk-ins</h3><p>Appointments mean your vehicle is ready and someone is free to take you through it. This keeps every viewing calm, private and safe.</p></div>
        </div>
    </div>
</section>

<section class="section" id="reserve">
    <div class="container content-grid" style="align-items:start">
        <form class="form-card" method="post" novalidate>
            <?= csrf_field() ?><?= honeypot_field() ?>
            <h2 class="form-section-title">Request Pre-Auction</h2>
            <?php if ($taken): ?>
                <div class="flash flash-error mb-1"><?= e($takenTitle) ?> has taken a bid, so it can no longer be bought with Pre-Auction. Choose another, or bid on it.</div>
            <?php endif; ?>
            <div class="form-grid">
                <div class="<?= $fieldClass('vehicle', 'field-full') ?>"><label for="bn-vehicle">Vehicle</label>
                    <select class="select" id="bn-vehicle" name="vehicle" required>
                        <option value="">Choose a vehicle</option>
                        <?php foreach (CATEGORIES as $cat => $catLabel): $group = array_filter($lots, static fn($v) => $v['category'] === $cat); if (!$group) { continue; } ?>
                            <optgroup label="<?= e($catLabel) ?>">
                                <?php foreach ($group as $lot): $p = buynow_price($lot); ?>
                                    <option value="<?= e($lot['slug']) ?>" data-photo="<?= !empty($lot['cover']) ? e(media($lot['cover'])) : '' ?>" data-km="<?= !empty($lot['mileage']) ? e(format_km($lot['mileage'])) : '' ?>" data-price="<?= (int) round($p) ?>" data-market="<?= (int) round((float) ($lot['market_value'] ?? 0)) ?>"<?= ($vehicle && (int) $vehicle['id'] === (int) $lot['id']) || old('vehicle') === $lot['slug'] ? ' selected' : '' ?>><?= e(vehicle_title($lot)) ?> — <?= e(format_rand($p)) ?></option>
                                <?php endforeach; ?>
                            </optgroup>
                        <?php endforeach; ?>
                    </select><?= $fieldError('vehicle') ?>
                    <?php $pickerFor = 'bn-vehicle'; require APP_ROOT . '/includes/vehicle-photo-picker.php'; ?>
                    <span class="help"><?= count($lots) ?> vehicles available — Pre-Auction applies only while a vehicle has no bids.</span></div>

                <div class="<?= $fieldClass('percent', 'field-full') ?>">
                    <div class="bn-percent">
                        <label for="bn-pct"><strong>Your commitment:</strong> what you are willing to pay up front</label>
                        <input type="range" id="bn-pct" name="percent" min="<?= $minPct ?>" max="<?= $maxPct ?>" step="5" value="<?= (int) (old('percent') ?: $minPct + 10) ?>">
                        <div class="bn-out"><span id="bn-pct-out"></span><span id="bn-amt-out"></span></div>
                        <table class="bn-calc" aria-live="polite">
                            <tr><td>Pre-Auction price <small>(the opening bid)</small></td><td id="c-price">—</td></tr>
                            <tr class="hl"><td>Commitment <span id="c-pct"></span> — pay now</td><td id="c-com">—</td></tr>
                            <tr><td>Balance — only if you go ahead after your test drive</td><td id="c-bal">—</td></tr>
                            <tr class="tot"><td>Total you pay</td><td id="c-tot">—</td></tr>
                            <tr id="c-fx-row" hidden><td>Commitment · total in your currency</td><td id="c-fx">—</td></tr>
                            <tr class="save" id="c-save-row" hidden><td>Estimated market value · you save</td><td id="c-save">—</td></tr>
                        </table>
                        <?= fx_selector_html() ?>
                        <span class="help">The commitment is deducted from the price — not an extra cost. Licensing and roadworthy are for your account. We approve your percentage, or suggest one we can approve.</span>
                    </div><?= $fieldError('percent') ?></div>

                <?php $hv = []; $hvHeavy = $vehicle ? delivery_is_heavy($vehicle['category'] ?? null) : false; require APP_ROOT . '/includes/handover-fields.php'; ?>
                <?= $fieldError('how') ?>
                <div class="<?= $fieldClass('date') ?>"><label for="bn-date">Preferred date</label>
                    <input class="input" type="date" id="bn-date" name="date" required min="<?= e(date('Y-m-d', strtotime('tomorrow'))) ?>" max="<?= e(date('Y-m-d', strtotime('+60 days'))) ?>" value="<?= e(old('date')) ?>"><?= $fieldError('date') ?></div>
                <div class="field"><label for="bn-time">Preferred time</label>
                    <select class="select" id="bn-time" name="time"><?php foreach (finance_viewing_times() as $t): ?><option value="<?= e($t) ?>"<?= old('time', '09:30') === $t ? ' selected' : '' ?>><?= e($t . '–' . date('H:i', strtotime($t) + VIEWING_SLOT_MINUTES * 60)) ?></option><?php endforeach; ?></select></div>
                <p class="help field-full" style="margin-top:-.4rem">Test drives are at our head office, <?= e(COMPANY_HEAD_OFFICE_SHORT) ?>, Monday to Saturday — or on delivery. This is your <strong>preferred</strong> time, not yet a booking: once your commitment is in and you have your Buyer's Code, we confirm it or agree a new time with you.</p>
                <label class="check field-full"><input type="checkbox" name="mechanic" value="1"<?= !empty($_POST['mechanic']) ? ' checked' : '' ?>> <span>I will bring a trusted mechanic</span></label>

                <div class="<?= $fieldClass('name', 'field-full') ?>"><label for="name">Full name and surname</label><input class="input" id="name" name="name" autocomplete="name" value="<?= e(old('name', $user ? trim($user['first_name'] . ' ' . $user['last_name']) : '')) ?>" required><?= $fieldError('name') ?></div>
                <div class="<?= $fieldClass('phone') ?>"><label for="phone">Cellphone</label><input class="input" id="phone" type="tel" name="phone" autocomplete="tel" value="<?= e(old('phone', (string) ($user['phone'] ?? ''))) ?>" required><?= $fieldError('phone') ?><span class="help">Your Buyer&rsquo;s Code is sent here.</span></div>
                <div class="field"><label for="alt_phone">Alternative number <span class="help">(optional)</span></label><input class="input" id="alt_phone" type="tel" name="alt_phone" value="<?= e(old('alt_phone')) ?>"></div>
                <div class="<?= $fieldClass('email', 'field-full') ?>"><label for="email">Email</label><input class="input" id="email" type="email" name="email" autocomplete="email" value="<?= e(old('email', $user['email'] ?? '')) ?>" required><?= $fieldError('email') ?></div>
                <?= bank_field_html(old('bank'), $errors['bank'] ?? '') ?>
                <label class="check mt-1" style="align-items:flex-start"><input type="checkbox" name="whatsapp_ok" value="1"<?= old('whatsapp_ok', '1') ? ' checked' : '' ?>>
                    <span><i class="fa-brands fa-whatsapp" style="color:#25d366"></i> Send me updates on WhatsApp too <span class="help">— your letters, invoice reminders and Buyer's Code</span></span></label>
                <div class="field field-full"><label for="backup">Back-up vehicle <span class="help">(optional)</span></label><input class="input" id="backup" name="backup" value="<?= e(old('backup')) ?>" placeholder="A second vehicle to fall back on"></div>
                <div class="field field-full"><label for="message">Anything else? <span class="help">(optional)</span></label><textarea class="textarea" id="message" name="message" rows="2"><?= e(old('message')) ?></textarea></div>
                <div class="<?= $fieldClass('understand', 'field-full') ?>">
                    <label class="check"><input type="checkbox" name="understand" value="1"<?= !empty($_POST['understand']) ? ' checked' : '' ?>> <span>I understand: the commitment comes off the price (no extra or hidden cost); for a test drive I view only at the head office by appointment with my Buyer&rsquo;s Code (no walk-ins), or I choose delivery or to meet at the border; and I then either pay the balance or ask for my commitment back.</span></label>
                    <?= $fieldError('understand') ?></div>
            </div>
            <button class="btn btn-brand btn-lg btn-block mt-2" type="submit"><i class="fa-solid fa-bolt"></i> Send my Pre-Auction request</button>
            <p class="help mt-1 mb-0"><i class="fa-solid fa-link"></i> Already applied? <a href="<?= url(current_user() ? 'account.php' : 'my-applications.php', current_user() ? ['tab' => 'enquiries'] : []) ?>">Find my applications</a></p>
            <p class="help mt-1 mb-0">Nothing is payable now. You get your commitment letter and invoice once we have approved it.</p>
        </form>

        <aside class="stack">
            <div class="panel">
                <div class="panel-head">Quick questions</div>
                <div class="panel-body"><div class="faq-list">
                    <?php foreach ($faqs as $question => $answer): ?>
                        <details class="faq-item"><summary><?= e($question) ?></summary><div><?= e($answer) ?></div></details>
                    <?php endforeach; ?>
                </div></div>
            </div>
            <div class="panel">
                <div class="panel-head">Talk to us</div>
                <div class="panel-body"><ul class="spec-list">
                    <li><span>Call</span><span><a href="tel:<?= e(COMPANY_PHONE_INTL) ?>"><?= e(COMPANY_PHONE_LINES) ?></a></span></li>
                    <li><span>WhatsApp</span><span><a href="<?= e(whatsapp_url('Hi ' . SITE_NAME . ', I have a question about Pre-Auction.')) ?>" target="_blank" rel="noopener">Message us</a></span></li>
                    <li><span>Head office</span><span><?= e(COMPANY_HEAD_OFFICE_SHORT) ?></span></li>
                </ul></div>
            </div>
            <div class="panel">
                <div class="panel-head">Other ways to buy</div>
                <div class="panel-body"><ul class="footer-links" style="color:inherit">
                    <li><a href="<?= url('live-auction.php') ?>">Live &amp; online auctions</a></li>
                    <li><a href="<?= url('in-house-finance.php') ?>">In-house finance — no credit checks</a></li>
                </ul></div>
            </div>
        </aside>
    </div>
</section>

<script>
(function () {
    var sel = document.getElementById('bn-vehicle'), pct = document.getElementById('bn-pct');
    var pOut = document.getElementById('bn-pct-out'), aOut = document.getElementById('bn-amt-out');
    var $ = function (id) { return document.getElementById(id); };
    var rand = function (n) { return 'R' + Math.round(n).toLocaleString('en-ZA').replace(/,/g, ' '); };
    function update() {
        var o = sel.options[sel.selectedIndex], price = o ? +o.dataset.price || 0 : 0, market = o ? +o.dataset.market || 0 : 0, p = +pct.value;
        pOut.textContent = p + '% up front';
        $('c-pct').textContent = '(' + p + '%)';
        if (!price) { aOut.textContent = 'choose a vehicle to see the figures'; ['c-price', 'c-com', 'c-bal', 'c-tot'].forEach(function (i) { $(i).textContent = '—'; }); $('c-save-row').hidden = true; return; }
        var c = Math.round(price * p / 10000) * 100;   // to the R100, as on the invoice
        aOut.textContent = rand(c) + ' now';
        $('c-price').textContent = rand(price); $('c-com').textContent = rand(c); $('c-bal').textContent = rand(price - c); $('c-tot').textContent = rand(price);
        var fxC = window.momentumFx ? window.momentumFx(c) : '', fxT = window.momentumFx ? window.momentumFx(price) : '';
        $('c-fx-row').hidden = !fxC; if (fxC) { $('c-fx').textContent = fxC.replace('≈ ', '≈ ') + ' · ' + fxT.replace('≈ ', ''); }
        $('c-save-row').hidden = !(market > price);
        if (market > price) { $('c-save').textContent = rand(market) + ' · ' + rand(market - price); }
    }
    sel.addEventListener('change', update); pct.addEventListener('input', update); document.addEventListener('fxchange', update); update();
})();
</script>

<?php require __DIR__ . '/includes/footer.php'; ?>
