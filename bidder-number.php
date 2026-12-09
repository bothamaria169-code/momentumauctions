<?php
/**
 * Getting a bidder number.
 *
 * Anybody may open an account and bid — we want the floor busy. But a bid only takes a
 * vehicle home once the registration deposit is with us, and the bidder number is what
 * says it is. The number is not handed out at sign-up for that reason: a buyer tells us
 * what they are after and what they can put down, we come back with a quote on our own
 * finance and the registration deposit, and the number is issued the day it is paid.
 *
 * The application is stored as an enquiry of type "bidder" so it lands in the same place
 * as everything else the office works through.
 */
require_once __DIR__ . '/config.php';

$user = current_user();
$errors = [];
$already = $user !== null && bidder_verified($user);

if (is_post()) {
    require_csrf();
    if (is_spam_submission()) {
        flash('success', 'Thank you — our team will come back to you with a quote.');
        redirect(url('bidder-number.php'));
    }
    $data = [
        'name'  => input('name'),
        'phone' => input('phone'),
        'email' => input('email'),
        'message' => input('motivation'),
    ];
    if ($data['name'] === '') {
        $errors['name'] = 'Please enter your name.';
    }
    if (!valid_phone($data['phone'])) {
        $errors['phone'] = 'Please enter a valid contact number.';
    }
    if (!filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
        $errors['email'] = 'Please enter a valid email address.';
    }
    if (mb_strlen(trim($data['message'])) < 10) {
        $errors['motivation'] = 'Tell us in a line or two what you are looking for — it is what we quote on.';
    }
    if (!$errors) {
        $data['subject'] = 'Bidder number application';
        create_enquiry('bidder', $data, null, [
            'looking_for'  => input('looking_for'),
            'budget'       => preg_replace('/[^\d.]/', '', input('budget')),
            'deposit'      => preg_replace('/[^\d.]/', '', input('deposit')),
            'monthly'      => preg_replace('/[^\d.]/', '', input('monthly')),
            'buying_when'  => input('buying_when'),
            'id_number'    => input('id_number'),
            'company'      => input('company'),
            'finance'      => input('finance') !== '' ? 'wants an in-house finance quote' : 'paying cash',
        ]);
        flash('success', 'Thank you — your application is with our team. We will come back to you with a quote for '
            . 'the registration deposit, and your finance if you asked for it, and your bidder number is issued the '
            . 'day that deposit reflects.');
        redirect(url('bidder-number.php'));
    }
}

$fieldClass = static fn(string $field, string $extra = ''): string => trim('field ' . $extra . (isset($errors[$field]) ? ' field-error' : ''));
$fieldError = static fn(string $field): string => isset($errors[$field]) ? '<span class="error-text">' . e($errors[$field]) . '</span>' : '';

$steps = [
    ['Open an account', 'Takes a minute and costs nothing. You can bid on any open lot straight away, and watch the ones you like.'],
    ['Send us a motivation', 'Tell us what you are after, what you can put down and what you can manage a month. It is the form on this page.'],
    ['We send you a quote', 'The registration deposit of ' . registration_deposit_range() . ', and a finance quote on our own paper if you want one — no bank, no credit check, no ITC.'],
    ['Pay and get your number', 'The day the deposit reflects, your bidder number is issued and every bid you place counts at the hammer. Come and see the stock on a ' . VIEWING_DAY . '.'],
];

$page_title = 'Apply for a bidder number';
$page_description = 'How to get a bidder number at ' . SITE_NAME . ': open an account, send a motivation with what you '
    . 'are looking for and what you can put down, and we quote you the registration deposit and in-house finance.';
$page_canonical = absolute_link(url('bidder-number.php'));
$active_nav = '';
require __DIR__ . '/includes/header.php';
?>

<section class="page-banner">
    <div class="container">
        <div class="crumbs"><a href="<?= url('index.php') ?>">Home</a><span>Bidder number</span></div>
        <h1>Apply for your bidder number</h1>
        <p>Anybody may register and bid on this site. A bidder number is the next step, and it is what turns a bid
           into a vehicle you can drive away: it says your registration deposit is with us, so your bid stands when
           the hammer falls.</p>
    </div>
</section>

<section class="section">
    <div class="container">
        <div class="steps">
            <?php foreach ($steps as $i => [$title, $copy]): ?>
                <div class="step">
                    <div class="step-num"><?= $i + 1 ?></div>
                    <h3><?= e($title) ?></h3>
                    <p><?= e($copy) ?></p>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<section class="section section-alt">
    <div class="container content-grid" style="align-items:start">
        <div>
            <h2>What to put in your motivation</h2>
            <p>Nothing formal. We are not a bank and there is no credit check — we are lending against the vehicle itself, so we
               work on what you tell us and what you can put down. Two or three honest lines is all it takes:</p>
            <ul class="check-list">
                <li><span><strong>What you are after.</strong> A bakkie for a small business, a truck for a contract,
                    a first car for your daughter.</span></li>
                <li><span><strong>What you can put down now.</strong> The registration deposit is
                    <?= e(registration_deposit_range()) ?>, and a finance deposit starts at
                    <?= e(finance_deposit_rule()) ?>.</span></li>
                <li><span><strong>What you can manage a month,</strong> if you want us to finance it.</span></li>
                <li><span><strong>When you want to buy.</strong> This week, this month, or when the right one comes in.</span></li>
            </ul>

            <div class="callout mt-2">
                <div class="callout-icon"><i class="fa-solid fa-circle-info"></i></div>
                <div>
                    <h3>Until the deposit is in</h3>
                    <p>Your bids show on the lot and push the price along, but they cannot buy the vehicle. When a lot
                       closes, the hammer falls on the highest bid from a bidder whose registration is paid. Pay before
                       the lot you want closes and your bid counts.</p>
                </div>
            </div>

            <div class="callout mt-2">
                <div class="callout-icon"><i class="fa-solid fa-calendar-day"></i></div>
                <div>
                    <h3>Viewing is on a <?= e(VIEWING_DAY) ?></h3>
                    <p>The yard is open for viewing every <?= e(VIEWING_DAY) ?>, <?= e(VIEWING_HOURS) ?>, for
                       registered bidders. Bring your bidder number. Come and look at a lot properly before you bid
                       on it — photographs only tell you so much.</p>
                </div>
            </div>
        </div>

        <?php if ($already): ?>
            <div class="panel">
                <div class="panel-head green">You are a verified bidder</div>
                <div class="panel-body stack">
                    <p class="mb-0">Your registration is paid and your bidder number is
                       <strong><?= e((string) ($user['bidder_number'] ?: bidder_number_for((int) $user['id']))) ?></strong>.
                       Every bid you place counts at the hammer.</p>
                    <a class="btn btn-brand btn-block" href="<?= url('inventory.php') ?>"><i class="fa-solid fa-gavel"></i> Go and bid</a>
                    <a class="btn btn-outline btn-block" href="<?= url('account.php', ['tab' => 'guide']) ?>">The auction guide</a>
                </div>
            </div>
        <?php else: ?>
            <form class="panel" method="post" data-steps>
                <div class="panel-head">Apply for your bidder number</div>
                <div class="panel-body">
                    <?= csrf_field() ?><?= honeypot_field() ?>
                    <div class="form-step" data-step-title="About you">
                    <div class="form-grid">
                        <div class="<?= $fieldClass('name') ?>">
                            <label for="name">Your name</label>
                            <input class="input" id="name" name="name" required autocomplete="name"
                                   value="<?= e(old('name', trim((string) (($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? ''))))) ?>">
                            <?= $fieldError('name') ?>
                        </div>
                        <div class="<?= $fieldClass('phone') ?>">
                            <label for="phone">Cellphone</label>
                            <input class="input" id="phone" name="phone" required autocomplete="tel"
                                   value="<?= e(old('phone', (string) ($user['phone'] ?? ''))) ?>">
                            <?= $fieldError('phone') ?>
                        </div>
                        <div class="<?= $fieldClass('email', 'field-full') ?>">
                            <label for="email">Email</label>
                            <input class="input" id="email" name="email" type="email" required autocomplete="email"
                                   value="<?= e(old('email', (string) ($user['email'] ?? ''))) ?>">
                            <?= $fieldError('email') ?>
                        </div>
                    </div>
                    </div>
                    <div class="form-step" data-step-title="What you want">
                    <div class="form-grid">
                        <div class="field">
                            <label for="looking_for">What are you looking for?</label>
                            <input class="input" id="looking_for" name="looking_for" placeholder="Toyota Hilux double cab"
                                   value="<?= e(old('looking_for')) ?>">
                        </div>
                        <div class="field">
                            <label for="budget">What can you spend (R)</label>
                            <input class="input" id="budget" name="budget" inputmode="numeric" placeholder="250000"
                                   value="<?= e(old('budget')) ?>">
                        </div>
                        <div class="field">
                            <label for="deposit">Deposit you can put down (R)</label>
                            <input class="input" id="deposit" name="deposit" inputmode="numeric"
                                   placeholder="<?= (int) FINANCE_MIN_DEPOSIT ?>" value="<?= e(old('deposit')) ?>">
                        </div>
                        <div class="field">
                            <label for="monthly">Monthly instalment you can manage (R)</label>
                            <input class="input" id="monthly" name="monthly" inputmode="numeric" placeholder="6500"
                                   value="<?= e(old('monthly')) ?>">
                        </div>
                        <div class="field">
                            <label for="buying_when">When do you want to buy?</label>
                            <select class="select" id="buying_when" name="buying_when">
                                <option>This week</option>
                                <option>This month</option>
                                <option>In the next three months</option>
                                <option>When the right one comes in</option>
                            </select>
                        </div>
                        <div class="field">
                            <label for="company">Company (if you are buying for one)</label>
                            <input class="input" id="company" name="company" value="<?= e(old('company', (string) ($user['company'] ?? ''))) ?>">
                        </div>
                        <div class="<?= $fieldClass('motivation', 'field-full') ?>">
                            <label for="motivation">Your motivation</label>
                            <textarea class="textarea" id="motivation" name="motivation" rows="4" required
                                      placeholder="What the vehicle is for, and anything we should know."><?= e(old('motivation')) ?></textarea>
                            <?= $fieldError('motivation') ?>
                        </div>
                        <div class="field field-full">
                            <label class="check">
                                <input type="checkbox" name="finance" value="1" checked>
                                <span>Quote me on in-house finance as well — no credit check, no ITC</span>
                            </label>
                        </div>
                    </div>
                    <button class="btn btn-brand btn-block mt-2" type="submit">
                        <i class="fa-solid fa-id-card"></i> Send it and get my quote
                    </button>
                    </div>
                    <p class="help mt-1 mb-0">We reply with the registration deposit of
                       <?= e(registration_deposit_range()) ?> and, if you asked, a finance quote. Nothing is owed until
                       you say yes.
                       <?php if (!$user): ?>
                           You will also need an <a href="<?= url('register.php') ?>">account</a> to bid.
                       <?php endif; ?>
                    </p>
                </div>
            </form>
        <?php endif; ?>
    </div>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
