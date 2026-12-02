<?php
/**
 * In-House Finance — buy a lot that has taken no bids on a Momentum payment plan,
 * with no credit, ITC or bureau checks. Stored as a "finance" enquiry.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/finance-check.php';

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
    ['Choose your monthly payment', 'On your quotation, pick the term that suits you — 6 to 96 months for every vehicle, up to 96 months for trucks, machinery and plant. We confirm the vehicle and send your deposit invoice.'],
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
$page_description = 'Momentum Auctions in-house vehicle finance: no credit checks, no ITC, no bureau inquiries. Deposits from R10 000, terms from 6 to 96 months, blacklisted and debt-review clients welcome.';
$page_image = absolute_link(asset('img/band-quarry.jpg'));
$active_nav = 'finance';
require __DIR__ . '/includes/header.php';
?>

<section class="page-banner page-banner-image" style="background-image:url('<?= asset('img/band-quarry.jpg') ?>')">
    <div class="container">
        <div class="crumbs"><a href="<?= url('index.php') ?>">Home</a><a href="<?= url('finance.php') ?>">Finance</a><span>In-house finance</span></div>
        <span class="eyebrow"><i class="fa-solid fa-handshake"></i> Finance from Momentum, not a bank &middot; Blacklisted or under debt review? You are welcome</span>
        <h1>Momentum in-house finance</h1>
        <p>Finance your auction vehicle directly with Momentum Auctions, from 6 to 96 months, at a fixed or linked rate. Check your score in two minutes, then apply.</p>
        <div class="row mt-1"><a class="btn btn-accent" href="#qualify"><i class="fa-solid fa-gauge-high"></i> Do I qualify?</a> <a class="btn btn-outline-light" href="#apply">Apply now</a></div>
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

<section class="section" id="options">
    <div class="container">
        <div class="section-head"><div><h2>Finance your vehicle with Momentum</h2><p>There are a number of ways to finance your vehicle through <?= e(COMPANY_LEGAL_NAME) ?>. The option you choose depends on your financial goals and your lifestyle.</p></div></div>
        <div class="mf-options">
            <?php foreach ([
                ['fa-file-contract', 'In-house finance agreement', 'The vehicle of your choice is financed by Momentum directly, over a negotiated period and at an agreed interest rate.'],
                ['fa-coins', 'Deposit', 'Clients with a low credit score, blacklisted or under debt review are welcome. The deposit is negotiable on the price, make and model of the vehicle.'],
                ['fa-calendar-days', 'Period', 'From 6 months to a maximum of 96 months, to suit your budget and needs.'],
                ['fa-percent', 'Interest rate', 'Market-related rates apply. Choose between a fixed or a linked interest rate.'],
                ['fa-id-card', 'Ownership', 'When the vehicle is paid up, Momentum Auctions hands you the documents. No need to visit the traffic department: we handle everything.'],
                ['fa-briefcase', 'Tax benefits', 'For business use, SARS sets out travel allowances, tax rebates and tax benefits.'],
                ['fa-flag-checkered', 'Settlement', 'Settle early whenever you choose, with no penalty on small and intermediate agreements.'],
                ['fa-scale-unbalanced', 'Balloon payment', 'Lower monthly repayments, with a lump sum at the end. Up to 35% of the price, subject to year, make, model and term.'],
            ] as [$icon, $head, $text]): ?>
                <div class="mf-option"><i class="fa-solid <?= e($icon) ?>"></i><h3><?= e($head) ?></h3><p><?= e($text) ?></p></div>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<?php
$fr = mom_fin_rules();
$checkLots = finance_inhouse_lots();
$chk = null;
if (input('check') === '1') {
    $chkVehicle = input('cv') !== '' ? find_vehicle(input('cv')) : null;
    $chkPrice = $chkVehicle ? finance_inhouse_price($chkVehicle) : (float) preg_replace('/[^\d.]/', '', input('cprice'));
    $chkDeposit = (float) preg_replace('/[^\d.]/', '', input('cdeposit'));
    if ($chkPrice > 0) {
        $chk = mom_fin_check($_GET, $chkPrice, $chkDeposit, $chkVehicle);
    }
}
$cv = static fn(string $k, string $d = ''): string => e(input($k, $d));
?>
<section class="section section-alt" id="qualify">
    <div class="container">
        <div class="section-head"><div><h2>How approval works</h2><p>Every application is assessed for affordability and credit, as responsible lending requires, and scored out of 100 the same way every time. Your score decides the deposit you need.</p></div></div>
        <div class="mf-weights">
            <?php foreach ([['30', 'Affordability'], ['25', 'Credit profile'], ['20', 'Employment'], ['15', 'Deposit'], ['10', 'Stability']] as [$w, $l]): ?>
                <div><b><?= $w ?></b><span><?= e($l) ?></span></div>
            <?php endforeach; ?>
        </div>
        <div class="mf-grades">
            <?php foreach ([
                ['A', (int) $fr['score_a'] . ' – 100', 'Approved in principle', 'At the normal minimum deposit of ' . format_rand(finance_inhouse_min_deposit('car')) . '. Needs a credit score of ' . (int) $fr['min_credit'] . ' or more.'],
                ['B', (int) $fr['score_b'] . ' – ' . ((int) $fr['score_a'] - 1), 'Start-up deposit', 'Approved with a start-up deposit from ' . (int) $fr['startup_b'] . '% of the price.'],
                ['C', (int) $fr['score_c'] . ' – ' . ((int) $fr['score_b'] - 1), 'Start-up deposit', 'Approved with a start-up deposit from ' . (int) $fr['startup_c'] . '% of the price.'],
                ['D', '0 – ' . ((int) $fr['score_c'] - 1), 'Larger start-up deposit', 'Approved with a start-up deposit from ' . (int) $fr['startup_d'] . '% of the price.'],
            ] as [$g, $range, $head, $text]): ?>
                <div class="mf-grade mf-grade-<?= strtolower($g) ?>"><b><?= $g ?></b><div><strong><?= e($head) ?></strong><small><?= e($range) ?> points · <?= e($text) ?></small></div></div>
            <?php endforeach; ?>
        </div>
        <p class="help mt-1">Every grade must also be affordable: the instalment may be at most <?= (int) $fr['afford_pct'] ?>% of your take-home pay and must fit what is left after your expenses. If it does not, the start-up deposit is raised until it does.</p>

        <div class="mf-check">
            <form class="form-card" method="get" action="<?= url('in-house-finance.php') ?>#qualify">
                <input type="hidden" name="check" value="1">
                <h2 class="form-section-title"><i class="fa-solid fa-gauge-high"></i> Do I qualify? 2-minute pre-check</h2>
                <p class="help">The same rules our finance team uses. Nothing is saved and there is no credit enquiry: it only uses your figures.</p>
                <div class="form-grid">
                    <div class="field field-full"><label for="cv">Vehicle</label>
                        <select class="select" id="cv" name="cv"><option value="">Any vehicle: I will type a price</option>
                            <?php foreach ($checkLots as $lot): ?><option value="<?= e($lot['slug']) ?>"<?= input('cv') === $lot['slug'] ? ' selected' : '' ?>><?= e(vehicle_title($lot)) ?> — <?= e(format_rand(finance_inhouse_price($lot))) ?></option><?php endforeach; ?>
                        </select></div>
                    <div class="field"><label for="cprice">Vehicle price (R)</label><input class="input" id="cprice" name="cprice" inputmode="numeric" value="<?= $cv('cprice') ?>"></div>
                    <div class="field"><label for="cdeposit">Deposit you can pay (R)</label><input class="input" id="cdeposit" name="cdeposit" inputmode="numeric" value="<?= $cv('cdeposit', '10000') ?>"></div>
                    <div class="field"><label for="net_income">Take-home pay (R / month)</label><input class="input" id="net_income" name="net_income" inputmode="numeric" value="<?= $cv('net_income') ?>" required></div>
                    <div class="field"><label for="other_income">Other income (R / month)</label><input class="input" id="other_income" name="other_income" inputmode="numeric" value="<?= $cv('other_income', '0') ?>"></div>
                    <div class="field"><label for="exp_housing">Rent or bond</label><input class="input" id="exp_housing" name="exp_housing" inputmode="numeric" value="<?= $cv('exp_housing', '0') ?>"></div>
                    <div class="field"><label for="exp_living">Living costs</label><input class="input" id="exp_living" name="exp_living" inputmode="numeric" value="<?= $cv('exp_living', '0') ?>"></div>
                    <div class="field"><label for="exp_debt">Loan and account repayments</label><input class="input" id="exp_debt" name="exp_debt" inputmode="numeric" value="<?= $cv('exp_debt', '0') ?>"></div>
                    <div class="field"><label for="dependants">Dependants</label><input class="input" id="dependants" name="dependants" inputmode="numeric" value="<?= $cv('dependants', '0') ?>"></div>
                    <div class="field"><label for="employment">Employment</label><select class="select" id="employment" name="employment"><?php foreach (MOM_EMPLOYMENT as $k => $l): ?><option value="<?= e($k) ?>"<?= input('employment') === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
                    <div class="field"><label for="months_employed">Months in this work</label><input class="input" id="months_employed" name="months_employed" inputmode="numeric" value="<?= $cv('months_employed', '12') ?>"></div>
                    <div class="field"><label for="credit_band">Credit score</label><select class="select" id="credit_band" name="credit_band"><?php foreach (MOM_CREDIT_BANDS as $k => $b): ?><option value="<?= e($k) ?>"<?= input('credit_band', 'unknown') === $k ? ' selected' : '' ?>><?= e($b[0]) ?></option><?php endforeach; ?></select>
                        <span class="help">Check yours free: <?php foreach (MOM_SCORE_CHECKS as $i => [$n, $u]): ?><?= $i ? ' · ' : '' ?><a href="<?= e($u) ?>" target="_blank" rel="noopener nofollow"><?= e($n) ?></a><?php endforeach; ?></span></div>
                    <div class="field"><label for="residence">Where you live</label><select class="select" id="residence" name="residence"><?php foreach (MOM_RESIDENCE as $k => $l): ?><option value="<?= e($k) ?>"<?= input('residence') === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
                    <div class="field"><label for="years_address">Years at your address</label><input class="input" id="years_address" name="years_address" inputmode="decimal" value="<?= $cv('years_address', '2') ?>"></div>
                    <div class="field"><label for="bank_years">Years with your bank</label><input class="input" id="bank_years" name="bank_years" inputmode="decimal" value="<?= $cv('bank_years', '2') ?>"></div>
                    <div class="field field-full">
                        <label class="check"><input type="checkbox" name="debt_review" value="1"<?= input('debt_review') ? ' checked' : '' ?>> <span>I am under debt review</span></label>
                        <label class="check"><input type="checkbox" name="judgments" value="1"<?= input('judgments') ? ' checked' : '' ?>> <span>I have judgments or adverse listings</span></label>
                    </div>
                </div>
                <button class="btn btn-brand btn-lg mt-1" type="submit"><i class="fa-solid fa-calculator"></i> Check my score</button>
            </form>

            <div class="mf-result<?= $chk ? ' is-' . strtolower($chk['grade']) : '' ?>">
                <?php if (!$chk): ?>
                    <i class="fa-solid fa-gauge-high mf-result-icon"></i>
                    <h3>Your score appears here</h3>
                    <p>Fill in your figures and press <strong>Check my score</strong>. You will see your grade, the deposit you would need and what your budget allows each month.</p>
                <?php else: ?>
                    <div class="mf-score"><b><?= (int) $chk['score'] ?></b><span>/ 100</span></div>
                    <h3>Grade <?= e($chk['grade']) ?>: <?= e($chk['label']) ?></h3>
                    <?php if ($chk['reasons']): ?>
                        <ul><?php foreach ($chk['reasons'] as $why): ?><li><?= e($why) ?></li><?php endforeach; ?></ul>
                        <p>Our finance team looks at every referred application personally. Send it anyway, or call us on <?= e(COMPANY_PHONE) ?>.</p>
                    <?php else: ?>
                        <ul class="spec-list">
                            <li><span>Deposit you need</span><span><strong><?= e(format_rand((float) $chk['required_deposit'])) ?></strong></span></li>
                            <li><span>Your budget allows</span><span><?= e(format_rand((float) $chk['max_instalment'])) ?> a month</span></li>
                            <li><span>Instalment over <?= (int) $chk['longest'] ?> months</span><span>about <?= e(format_rand((float) $chk['monthly'])) ?></span></li>
                        </ul>
                    <?php endif; ?>
                    <table class="mf-points"><?php foreach ($chk['points'] as [$label, $got, $of, $note]): ?>
                        <tr><td><?= e($label) ?><small><?= e($note) ?></small></td><td><?= (int) $got ?> / <?= (int) $of ?></td></tr>
                    <?php endforeach; ?></table>
                    <a class="btn btn-accent btn-block" href="#apply"><i class="fa-solid fa-file-signature"></i> Apply with this deposit</a>
                <?php endif; ?>
            </div>
        </div>
    </div>
</section>

<section class="section" id="apply">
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
                    <span class="help" id="fin-deposit-help">Minimum R10 000 (cars &amp; bakkies), R50 000 (trucks), R90 000 (plant). You may put down more — it lowers your instalment.</span></div>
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
                    vhelp.textContent = 'Cash Deal price ' + rand(price) + ' · terms from 6 to ' + o.dataset.maxTerm + ' months.';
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
                        <li><a href="<?= url('pre-auction.php') ?>">Cash Deal purchase</a></li>
                        <li><a href="<?= url('live-auction.php') ?>">Live &amp; online auctions</a></li>
                        <li><a href="<?= url('finance.php') ?>">Finance through a bank</a></li>
                    </ul>
                </div>
            </div>
        </aside>
    </div>
</section>

<section class="section section-alt" id="balloon">
    <div class="container content-grid" style="align-items:start">
        <div>
            <h2>At the end of a balloon agreement</h2>
            <p>The balloon payment option offers reduced monthly repayments, with a lump sum (the balloon) at the end of the agreement. The maximum balloon is 35%, subject to year, make, model and finance period. Terms and conditions apply.</p>
            <ul class="check-list">
                <li><strong>Refinance:</strong> apply to refinance the balloon amount over a further period.</li>
                <li><strong>Sell:</strong> sell the vehicle and settle the balloon from the proceeds.</li>
                <li><strong>Pay:</strong> pay the full balloon and take ownership of the vehicle.</li>
            </ul>
        </div>
        <div class="mf-rates">
            <div><h3><i class="fa-solid fa-chart-line"></i> Linked-rate option</h3><p>Your rate moves with market conditions: repayments rise when rates rise, and you benefit from lower repayments when rates fall.</p></div>
            <div><h3><i class="fa-solid fa-lock"></i> Fixed-rate option</h3><p>Peace of mind: your rate stays the same for the whole agreement, so repayments never change and budgeting is easy.</p></div>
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


<?php require __DIR__ . '/includes/footer.php'; ?>
