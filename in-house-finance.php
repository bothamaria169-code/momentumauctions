<?php
/**
 * In-House Finance — buy a lot that has taken no bids on a Momentum payment plan,
 * with no credit, ITC or bureau checks. Stored as a "finance" enquiry.
 */
require_once __DIR__ . '/config.php';

$user = current_user();
$lots = finance_inhouse_lots();
$vehicle = input('vehicle') !== '' ? find_vehicle(input('vehicle')) : null;
$vehicleNotEligible = $vehicle && finance_inhouse_price($vehicle) <= 0;   // took a bid, sold…
if ($vehicleNotEligible) {
    $vehicle = null;
}
$errors = [];

if (is_post()) {
    require_csrf();
    if (is_spam_submission()) {
        flash('success', 'Thank you — our finance team will be in touch.');
        redirect(url('in-house-finance.php'));
    }
    $data = [
        'name'    => input('name'),
        'phone'   => input('phone'),
        'email'   => input('email'),
        'message' => input('message'),
    ];
    $deposit = (float) preg_replace('/[^\d.]/', '', str_replace(',', '', input('deposit')));
    if ($data['name'] === '') {
        $errors['name'] = 'Please enter your name.';
    }
    if (!valid_phone($data['phone'])) {
        $errors['phone'] = 'Please enter a valid contact number.';
    }
    if (!filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
        $errors['email'] = 'Please enter a valid email address — your quotation is sent there.';
    }
    $bank = bank_choice(input('bank'));
    if ($bank === '') {
        $errors['bank'] = 'Please tell us which bank you are with.';
    }
    if (!$vehicle) {
        $errors['vehicle'] = 'Please choose the vehicle you would like to finance.';
    } elseif (($why = finance_inhouse_deposit_error($vehicle, $deposit)) !== null) {
        $errors['deposit'] = $why;
    }
    if (!$errors) {
        $data['subject'] = 'In-house finance: ' . vehicle_title($vehicle) . ' · deposit ' . format_rand($deposit);
        $enquiryId = create_enquiry('finance', $data, (int) $vehicle['id'], [
            'request' => 'in-house finance (no credit check)',
            'lot'     => $vehicle['stock_code'] ?? null,
            'deposit' => $deposit,
            'bank'    => $bank,
            'whatsapp_ok' => input('whatsapp_ok') !== '' ? 1 : 0,
        ]);
        $stored = finance_inhouse_issue($enquiryId, $vehicle, $deposit);
        // The quotation goes out straight away, with the PDF attached.
        mail_after_response(static function () use ($data, $vehicle, $stored, $enquiryId): void {
            finance_quote_mark_emailed($enquiryId, mail_finance_received($data, $vehicle, $stored));
        });
        $kept = finance_docs_carry_over($enquiryId, (string) $data['email'], (string) $data['phone']);
        flash('success', 'Your quotation is ready — we have also emailed it to you with the PDF attached.'
            . ($kept ? ' We already have your ' . (count($kept) > 1 ? implode(', ', array_slice($kept, 0, -1)) . ' and ' . end($kept) : $kept[0])
                . ' from your earlier application, so there is no need to upload ' . (count($kept) === 1 ? 'it' : 'them') . ' again.' : ''));
        redirect(finance_inhouse_link($stored));
    }
}

$fieldClass = static fn(string $field, string $extra = ''): string => trim('field ' . $extra . (isset($errors[$field]) ? ' field-error' : ''));
$fieldError = static fn(string $field): string => isset($errors[$field]) ? '<span class="error-text">' . e($errors[$field]) . '</span>' : '';

$steps = [
    ['Choose a vehicle and your deposit', 'Pick any vehicle that has no bids yet and enter the start-up deposit you can put down. Your personalised quotation is ready immediately and emailed to you as a PDF.'],
    ['Choose your monthly payment', 'On your quotation, pick the term that suits you — 6 to 48 months for standard vehicles, up to 72 months for trucks, machinery and plant. We confirm the vehicle and send your deposit invoice.'],
    ['Submit your documents', 'Provide a copy of your SA ID, proof of residential address no older than three months, three months\' bank statements, and a recent payslip or proof of income.'],
    ['Pay your deposit', 'Your minimum deposit secures the asset in your name and activates your finance agreement with immediate effect — no credit checks, no ITC, no bureau inquiries. It is deducted from the total price, not an extra cost, and paying more than the minimum lowers your monthly instalment.'],
    ['Get your Buyer\'s Code and test drive', 'Once your deposit clears we send a six-digit Buyer\'s Code to your phone and book your test drive at our head office, ' . COMPANY_HEAD_OFFICE . ' — or we deliver it to you and you test drive it on delivery. Not at the auction warehouse — keep your code ready.'],
    ['Sign and drive away', 'Inspect it on your own terms, sign your agreement, and drive away.'],
];

$faqs = [
    'Do I need a good credit score?' => 'No. In-house finance requires no credit checks, no ITC checks and no bureau inquiries of any kind. Blacklisted clients, clients under debt review and first-time buyers are all welcome.',
    'What if the vehicle already has a bid on it?' => 'Then it is no longer eligible for in-house finance — it is already live on the auction floor. You are welcome to bid on it there instead.',
    'What if no one has bid on it yet?' => 'Then it qualifies. You can apply for in-house finance on it at any point before its first bid comes in.',
    'How long is my quotation valid?' => 'For ' . FINANCE_QUOTE_VALID_DAYS . ' days from its date, and only while the vehicle has no bid. After that, ask us for a fresh quotation.',
    'What if I am declined after paying my deposit?' => 'Your deposit is refunded in full.',
    'Is the deposit an extra cost?' => 'No. Every deposit is deducted from the total price of the vehicle. Paying more than the minimum simply reduces what is left to repay.',
];

$page_title = 'In-house finance';
$page_description = 'Momentum Auctions in-house vehicle finance: no credit checks, no ITC, no bureau inquiries. Deposits from R10 500, terms from 6 to 72 months, blacklisted and debt-review clients welcome.';
$page_image = absolute_link(asset('img/band-quarry.jpg'));
$active_nav = 'finance';
require __DIR__ . '/includes/header.php';
?>

<section class="page-banner page-banner-image" style="background-image:url('<?= asset('img/band-quarry.jpg') ?>')">
    <div class="container">
        <div class="crumbs"><a href="<?= url('index.php') ?>">Home</a><a href="<?= url('finance.php') ?>">Finance</a><span>In-house finance</span></div>
        <span class="eyebrow"><i class="fa-solid fa-handshake"></i> Finance from us, not a bank &middot; Your credit record is not checked</span>
        <h1>Momentum in-house finance</h1>
        <p>Finance your auction vehicle directly with Momentum Auctions. Approval rests on the vehicle and your deposit rather than your credit history.</p>
    </div>
</section>

<?php $myFinance = current_user() ? array_values(array_filter(client_applications((string) current_user()['email'], (int) current_user()['id']), static fn($a) => $a['kind'] === 'In-house finance')) : []; ?>
<div class="container">
    <div class="fin-track">
        <i class="fa-solid fa-route"></i>
        <div><strong>Already applied? Track your finance application</strong>
            <span class="help"><?= $myFinance ? 'You have ' . count($myFinance) . ' finance application' . (count($myFinance) === 1 ? '' : 's') . ' — see where each one stands.'
                : 'Your quotation, monthly plan, documents, invoice, approval and Buyer\'s Code — all on your own finance page.' ?></span></div>
        <?php if ($myFinance): ?>
            <a class="btn btn-brand btn-sm" href="<?= e(count($myFinance) === 1 ? $myFinance[0]['link'] : url('account.php', ['tab' => 'enquiries'])) ?>"><?= count($myFinance) === 1 ? 'Open my application' : 'My applications' ?></a>
        <?php else: ?>
            <a class="btn btn-brand btn-sm" href="<?= url('my-applications.php') ?>">Find my application</a>
        <?php endif; ?>
    </div>
</div>

<section class="section section-alt" id="apply">
    <div class="container content-grid" style="align-items:start">
        <form class="form-card" method="post" novalidate>
            <?= csrf_field() ?><?= honeypot_field() ?>
            <h2 class="form-section-title">Request your finance quotation</h2>
            <p class="help">Choose the vehicle from those on auction and enter the start-up deposit you can put down. Your quotation, with the
               monthly payment for every term, is ready the moment you send this — and emailed to you as a PDF.</p>
            <?php if ($vehicleNotEligible): ?>
                <div class="flash flash-error mb-1">That vehicle has already taken a bid, so it can no longer be financed — please choose another one.</div>
            <?php endif; ?>
            <div class="form-grid">
                <div class="<?= $fieldClass('vehicle', 'field-full') ?>"><label for="fin-vehicle">Vehicle</label>
                    <select class="select" id="fin-vehicle" name="vehicle" required>
                        <option value="">Choose a vehicle</option>
                        <?php foreach (CATEGORIES as $cat => $catLabel):
                            $group = array_filter($lots, static fn($v) => $v['category'] === $cat);
                            if (!$group) { continue; } ?>
                            <optgroup label="<?= e($catLabel) ?>">
                                <?php foreach ($group as $lot): $price = finance_inhouse_price($lot); ?>
                                    <option value="<?= e($lot['slug']) ?>" data-photo="<?= !empty($lot['cover']) ? e(media($lot['cover'])) : '' ?>" data-km="<?= !empty($lot['mileage']) ? e(format_km($lot['mileage'])) : '' ?>" data-price="<?= (int) round($price) ?>" data-min="<?= (int) finance_inhouse_min_deposit($lot) ?>"
                                            data-max-term="<?= max(finance_inhouse_terms($lot)) ?>"<?= ($vehicle && (int) $vehicle['id'] === (int) $lot['id']) ? ' selected' : '' ?>>
                                        <?= e(vehicle_title($lot)) ?> — <?= e(format_rand($price)) ?>
                                    </option>
                                <?php endforeach; ?>
                            </optgroup>
                        <?php endforeach; ?>
                    </select><?= $fieldError('vehicle') ?>
                    <?php $pickerFor = 'fin-vehicle'; require APP_ROOT . '/includes/vehicle-photo-picker.php'; ?>
                    <span class="help" id="fin-vehicle-help"><?= count($lots) ?> vehicles available — only vehicles without bids can be financed.</span></div>
                <div class="<?= $fieldClass('deposit') ?>"><label for="deposit">Start-up deposit (R)</label>
                    <input class="input" id="deposit" name="deposit" inputmode="decimal" required
                           value="<?= e(old('deposit', $vehicle ? (string) (int) finance_inhouse_min_deposit($vehicle) : '')) ?>" placeholder="<?= (int) FINANCE_MIN_DEPOSIT ?>"><?= $fieldError('deposit') ?>
                    <span class="help" id="fin-deposit-help">Minimum R10 500 (cars &amp; bakkies), R50 000 (trucks), R90 000 (plant). You may put down more — it lowers your instalment.</span></div>
                <div class="<?= $fieldClass('name') ?>"><label for="name">Full name</label><input class="input" id="name" name="name" autocomplete="name" value="<?= e(old('name', $user ? trim($user['first_name'] . ' ' . $user['last_name']) : '')) ?>" required><?= $fieldError('name') ?></div>
                <div class="<?= $fieldClass('phone') ?>"><label for="phone">Contact number</label><input class="input" id="phone" type="tel" name="phone" autocomplete="tel" value="<?= e(old('phone', (string) ($user['phone'] ?? ''))) ?>" required><?= $fieldError('phone') ?></div>
                <div class="<?= $fieldClass('email') ?>"><label for="email">Email</label><input class="input" id="email" type="email" name="email" autocomplete="email" value="<?= e(old('email', $user['email'] ?? '')) ?>" required><?= $fieldError('email') ?></div>
                <?= bank_field_html(old('bank'), $errors['bank'] ?? '') ?>
                <label class="check mt-1" style="align-items:flex-start"><input type="checkbox" name="whatsapp_ok" value="1"<?= old('whatsapp_ok', '1') ? ' checked' : '' ?>>
                    <span><i class="fa-brands fa-whatsapp" style="color:#25d366"></i> Send me updates on WhatsApp too <span class="help">— your letters, invoice reminders and Buyer's Code</span></span></label>
                <div class="field field-full"><label for="message">Anything else we should know? <span class="help">(optional)</span></label><textarea class="textarea" id="message" name="message" rows="2"><?= e(old('message')) ?></textarea></div>
            </div>
            <script>
            (function () {
                var sel = document.getElementById('fin-vehicle'), dep = document.getElementById('deposit');
                var help = document.getElementById('fin-deposit-help'), vhelp = document.getElementById('fin-vehicle-help');
                var rand = function (n) { return 'R' + Number(n).toLocaleString('en-ZA').replace(/,/g, ' '); };
                function update(setMin) {
                    var o = sel.options[sel.selectedIndex];
                    if (!o || !o.value) { return; }
                    var min = +o.dataset.min, price = +o.dataset.price;
                    help.textContent = 'Minimum ' + rand(min) + ' on this vehicle. You may put down more — it lowers your instalment.';
                    vhelp.textContent = 'Pre-Auction price ' + rand(price) + ' · terms from 6 to ' + o.dataset.maxTerm + ' months.';
                    var cur = +String(dep.value).replace(/[^\d.]/g, '');
                    if (setMin && (!cur || cur < min)) { dep.value = min; }
                    dep.min = min;
                }
                sel.addEventListener('change', function () { update(true); });
                update(false);
            })();
            </script>
            <button class="btn btn-brand btn-lg mt-2" type="submit"><i class="fa-solid fa-file-invoice"></i> Get my quotation</button>
            <p class="help mt-1 mb-0"><i class="fa-solid fa-link"></i> Already applied? <a href="<?= url(current_user() ? 'account.php' : 'my-applications.php', current_user() ? ['tab' => 'enquiries'] : []) ?>">Find my applications</a></p>
            <p class="help mt-1 mb-0">No credit check is run and there is no obligation: you choose your monthly payment on the quotation,
               and only then do we send your deposit invoice. Your ID, address and income documents are uploaded afterwards on your private finance page, not on this form.</p>
        </form>

        <aside class="stack">
            <div class="panel">
                <div class="panel-head">Quick questions</div>
                <div class="panel-body">
                    <div class="faq-list">
                        <?php foreach ($faqs as $question => $answer): ?>
                            <details class="faq-item"><summary><?= e($question) ?></summary><div><?= e($answer) ?></div></details>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
            <div class="panel">
                <div class="panel-head">Talk to us</div>
                <div class="panel-body">
                    <ul class="spec-list">
                        <li><span>Call</span><span><a href="tel:<?= e(COMPANY_PHONE_INTL) ?>"><?= e(COMPANY_PHONE_LINES) ?></a></span></li>
                        <li><span>Email</span><span><a href="mailto:<?= e(company_email()) ?>"><?= e(company_email()) ?></a></span></li>
                        <li><span>Visit</span><span><?= e(COMPANY_ADDRESS_SHORT) ?></span></li>
                    </ul>
                </div>
            </div>
            <div class="panel">
                <div class="panel-head">Other ways to buy</div>
                <div class="panel-body">
                    <ul class="footer-links" style="color:inherit">
                        <li><a href="<?= url('pre-auction.php') ?>">Pre-Auction purchase</a></li>
                        <li><a href="<?= url('live-auction.php') ?>">Live &amp; online auctions</a></li>
                        <li><a href="<?= url('finance.php') ?>">Finance through a bank</a></li>
                    </ul>
                </div>
            </div>
        </aside>
    </div>
</section>

<section class="section">
    <div class="container content-grid" style="align-items:start">
        <div>
            <h2>Drive away without the bank</h2>
            <p>In-house finance lets you buy your auction vehicle on your own terms. We do not run a credit,
               ITC or bureau check of any kind. If a bank has turned you down, you are listed with a bureau or you are
               under debt review, you can still apply.</p>
            <p>A single minimum deposit secures your vehicle and activates your finance agreement on the spot. It is not an
               extra cost — it is deducted from the total price, so it counts directly toward what you owe. From there you
               choose a repayment term that suits your budget, sign your agreement, and drive away — the same day, if you
               are ready.</p>
            <div class="row mt-2">
                <a class="btn btn-brand" href="#apply"><i class="fa-solid fa-arrow-up"></i> Back to the application form</a>
                <a class="btn btn-outline" href="<?= url('finance.php') ?>">Bank finance instead</a>
            </div>
        </div>
        <div class="guide-stats">
            <div class="guide-stat"><strong>From R10 500</strong><span>Deposit, deducted from the price — varies by asset</span></div>
            <div class="guide-stat"><strong>0</strong><span>Credit, ITC or bureau checks run</span></div>
            <div class="guide-stat"><strong>6&ndash;72</strong><span>Months to choose a repayment term over</span></div>
        </div>
    </div>
</section>

<section class="section section-alt">
    <div class="container content-grid" style="align-items:start">
        <div>
            <h2>Why buyers choose in-house finance</h2>
            <ul class="check-list">
                <li><strong>Your credit record is not checked.</strong> No ITC, no bureau inquiries — your credit history plays no part in the decision.</li>
                <li><strong>A bureau listing or debt review does not count against you.</strong> Nor does having no credit record at all.</li>
                <li><strong>One deposit, agreement signed the same visit.</strong> Your minimum deposit secures the asset immediately, and it is deducted from the price.</li>
                <li><strong>Flexible terms.</strong> 6, 12, 24, 36 or 48 months on standard vehicles, or up to 72 months on trucks, machinery and plant.</li>
                <li><strong>Pay more, owe less.</strong> Any amount above your minimum deposit reduces your monthly instalment.</li>
            </ul>
        </div>
        <div class="panel">
            <div class="panel-head">In-house finance vs. bank finance</div>
            <div class="panel-body table-wrap">
                <table class="table">
                    <thead><tr><th></th><th>Bank finance</th><th>Momentum in-house</th></tr></thead>
                    <tbody>
                        <tr><td>Credit check</td><td>Required</td><td>None</td></tr>
                        <tr><td>ITC / bureau check</td><td>Required</td><td>None</td></tr>
                        <tr><td>Blacklisted or debt review</td><td>Usually declined</td><td>Welcome</td></tr>
                        <tr><td>Deposit</td><td>Varies by lender</td><td>From R10 500, by asset</td></tr>
                        <tr><td>Repayment term</td><td>Set by the bank</td><td>Your choice, up to 72 months</td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</section>

<section class="section">
    <div class="container">
        <div class="section-head">
            <div><h2>From enquiry to driveway in 4 steps</h2><p>Clear and documented at every stage.</p></div>
        </div>
        <ol class="step-list">
            <?php foreach ($steps as $i => [$title, $body]): ?>
                <li>
                    <span class="step-num"><?= $i + 1 ?></span>
                    <div><h3><?= e($title) ?></h3><p><?= e($body) ?></p></div>
                </li>
            <?php endforeach; ?>
        </ol>

        <div class="callout callout-warn mt-3">
            <div class="callout-icon"><i class="fa-solid fa-circle-exclamation"></i></div>
            <div>
                <h3>Eligibility — no bids yet</h3>
                <p>Just like Pre-Auction purchase, in-house finance only applies to vehicles that have not received a bid.
                   If a lot has no bids at all you can apply at any time. The moment a lot receives its first bid it moves
                   fully into competitive auction and can no longer be financed this way.</p>
            </div>
        </div>
    </div>
</section>

<section class="section section-alt">
    <div class="container">
        <div class="section-head">
            <div><h2>Understanding your deposit</h2><p>Your deposit counts toward the vehicle&rsquo;s price and is what activates the agreement.</p></div>
        </div>
        <div class="content-grid" style="align-items:start">
            <div class="panel">
                <div class="panel-head">Minimum deposit by asset</div>
                <div class="panel-body">
                    <ul class="spec-list">
                        <li><span>Standard vehicles (cars, bakkies)</span><span>R10 500</span></li>
                        <li><span>Trucks</span><span>R50 000</span></li>
                        <li><span>Machinery &amp; plant</span><span>R90 000</span></li>
                    </ul>
                    <p class="help mt-1 mb-0">These are minimums. Pay more on any asset to reduce your monthly instalment —
                       every deposit is deducted from the total price and is never an added cost.</p>
                </div>
            </div>
            <div class="panel">
                <div class="panel-head">Repayment terms</div>
                <div class="panel-body">
                    <ul class="spec-list">
                        <li><span>Standard vehicles</span><span>6, 12, 24, 36 or 48 months</span></li>
                        <li><span>Trucks, machinery &amp; plant</span><span>Up to 72 months</span></li>
                        <li><span>Approval basis</span><span>No credit, ITC or bureau checks</span></li>
                    </ul>
                </div>
            </div>
        </div>

        <div class="content-grid mt-3" style="align-items:start">
            <div class="panel">
                <div class="panel-head">Worked example</div>
                <div class="panel-body">
                    <ul class="spec-list">
                        <li><span>Vehicle</span><span>2021 Suzuki Ertiga 1.5 GA</span></li>
                        <li><span>Total purchase price</span><span>R66 000</span></li>
                        <li><span>Minimum deposit</span><span>R10 500</span></li>
                        <li><span>Amount financed</span><span>R55 500, over your chosen term</span></li>
                    </ul>
                    <p class="help mt-1 mb-0">Illustrative example only. Your instalment depends on the vehicle price, the
                       deposit paid and the term selected, and is confirmed on your personalised quote.</p>
                </div>
            </div>
            <div class="panel">
                <div class="panel-head">Documents required</div>
                <div class="panel-body">
                    <ul class="check-list mb-0">
                        <li>Copy of your valid South African ID document</li>
                        <li>Proof of residential address, not older than three months</li>
                        <li>Three months&rsquo; bank statements</li>
                        <li>A recent payslip or proof of income</li>
                    </ul>
                    <p class="help mt-1 mb-0">Upload these securely on your finance page once you have chosen your plan — the link is in your quotation email.</p>
                </div>
            </div>
        </div>

        <div class="info-cards mt-3">
            <div class="info-card"><i class="fa-solid fa-bolt"></i><div><h3>A quick answer</h3><p>No waiting on a credit bureau. Our finance team looks at the vehicle and your deposit, and comes back to you.</p></div></div>
            <div class="info-card"><i class="fa-solid fa-file-contract"></i><div><h3>A fixed agreement</h3><p>Your deposit, term and instalment are set out in writing before you sign.</p></div></div>
            <div class="info-card"><i class="fa-solid fa-key"></i><div><h3>A vehicle that is already yours</h3><p>Once your deposit clears and your agreement is signed, the vehicle is registered in your name.</p></div></div>
        </div>
    </div>
</section>

<section class="section" id="agreement">
    <div class="container">
        <div class="section-head"><div><h2>Your agreement, in plain words</h2><p>What you agree to when you finance with us — so there are no surprises later.</p></div></div>
        <div class="fin-terms">
            <?php foreach (finance_agreement_terms() as [$icon, $head, $text]): ?>
                <div class="fin-term"><i class="fa-solid <?= e($icon) ?>"></i><div><strong><?= e($head) ?></strong><span><?= e($text) ?></span></div></div>
            <?php endforeach; ?>
        </div>
        <p class="help mt-2 mb-0">Your quotation is valid for <?= FINANCE_QUOTE_VALID_DAYS ?> days, and only while the vehicle has no bid.</p>
    </div>
</section>

<section class="section section-alt">
    <div class="container content-grid" style="align-items:start">
        <div>
            <h2>Work out your instalment</h2>
            <p>Put in the price of the lot you want and the deposit you can put down, and the calculator spreads what is
               left over the term you choose. The deposit starts at our minimum of
               <?= e(format_rand(FINANCE_MIN_DEPOSIT)) ?> for a standard vehicle &mdash; push it higher and the monthly
               figure drops.</p>
            <p class="mb-0">The rate starts at zero because your rate is set on your individual quote, not by a credit
               score. Put the rate from your quote in to see the exact figure.</p>
        </div>
        <div class="panel">
            <div class="panel-head">In-house finance calculator</div>
            <div class="panel-body">
                <?php
                $calc_price   = $vehicle ? (float) ($vehicle['current_bid'] ?? $vehicle['starting_bid']) : 0.0;
                $calc_label   = $vehicle ? 'Lot price' : 'Purchase price';
                $calc_lot     = $vehicle ? vehicle_title($vehicle) : '';
                $calc_deposit = FINANCE_MIN_DEPOSIT;
                $calc_rate    = 0;
                require __DIR__ . '/includes/finance-calculator.php';
                ?>
            </div>
        </div>
    </div>
</section>

<section class="section" id="afford">
    <div class="container content-grid" style="align-items:start">
        <div>
            <h2>What can I comfortably afford?</h2>
            <p>A quick guide before you apply. Put in what you take home and what goes out each month, and we show an
               instalment that leaves you room to breathe, and the vehicle price it can cover.</p>
            <p class="help mb-0">Nothing is saved or sent, and nothing is checked. It is a guide only: your quotation confirms the figures,
               and every application is subject to approval.</p>
        </div>
        <form class="panel" data-afford onsubmit="return false">
            <div class="panel-head">Affordability guide</div>
            <div class="panel-body">
                <div class="form-grid">
                    <div class="field"><label for="af-pay">Take-home pay (per month)</label><input class="input" id="af-pay" type="number" min="0" step="100" inputmode="numeric" placeholder="e.g. 18000"></div>
                    <div class="field"><label for="af-out">Monthly expenses <span class="help">(rent, food, transport, accounts)</span></label><input class="input" id="af-out" type="number" min="0" step="100" inputmode="numeric" placeholder="e.g. 9000"></div>
                    <div class="field"><label for="af-dep">Deposit you can put down</label><input class="input" id="af-dep" type="number" min="0" step="500" inputmode="numeric" value="<?= (int) FINANCE_MIN_DEPOSIT ?>"></div>
                    <div class="field"><label for="af-term">Term</label><select class="select" id="af-term"><?php foreach (finance_inhouse_terms('car') as $t): ?><option value="<?= $t ?>"<?= $t === 36 ? ' selected' : '' ?>><?= $t ?> months</option><?php endforeach; ?></select></div>
                </div>
                <div class="afford-out" data-afford-out hidden>
                    <div><span>A comfortable instalment</span><strong data-af-inst>—</strong></div>
                    <div><span>Vehicle price it can cover</span><strong data-af-price>—</strong></div>
                    <p class="help mb-0" data-af-note></p>
                </div>
            </div>
        </form>
    </div>
</section>
<script>
(function () {
    // Instalment at most 30% of take-home pay, and never more than what is left after expenses.
    // Price covered = deposit + what that instalment repays over the term at our usual rate.
    var box = document.querySelector('[data-afford]'); if (!box) return;
    var rate = <?= json_encode(finance_inhouse_rate()) ?> / 100 / 12, minDep = <?= (int) FINANCE_MIN_DEPOSIT ?>;
    var rand = function (v) { return 'R' + Math.round(v).toString().replace(/\B(?=(\d{3})+(?!\d))/g, ' '); };
    var num = function (id) { return Math.max(0, parseFloat(document.getElementById(id).value) || 0); };
    var run = function () {
        var pay = num('af-pay'), out = num('af-out'), dep = num('af-dep'), n = parseInt(document.getElementById('af-term').value, 10);
        var res = box.querySelector('[data-afford-out]'), note = box.querySelector('[data-af-note]');
        if (!pay) { res.hidden = true; return; }
        res.hidden = false;
        var inst = Math.max(0, Math.min(pay * 0.30, pay - out));
        var financed = rate > 0 ? inst * (1 - Math.pow(1 + rate, -n)) / rate : inst * n;
        box.querySelector('[data-af-inst]').textContent = inst > 0 ? rand(inst) + ' a month' : 'R0';
        box.querySelector('[data-af-price]').textContent = inst > 0 ? 'up to about ' + rand(dep + financed) : '—';
        note.textContent = inst <= 0 ? 'Your expenses use up your take-home pay, so a monthly instalment would be a strain. A bigger deposit, or buying for cash at auction, may suit you better.'
            : (dep < minDep ? 'Our minimum deposit is ' + rand(minDep) + '. ' : '') + 'Based on our usual rate. A bigger deposit or a longer term covers a dearer vehicle.';
    };
    box.addEventListener('input', run); box.addEventListener('change', run);
})();
</script>

<?php require __DIR__ . '/includes/footer.php'; ?>
