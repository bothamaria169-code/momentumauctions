<?php
require_once __DIR__ . '/config.php';

$redirectTo = safe_redirect(input('redirect'), url('account.php'));
if (current_user()) {
    redirect($redirectTo);
}

// Signed in with Google but new here: name and email come from Google, and there is no password.
$google = google_pending_profile();
if (input('google') === 'cancel') {
    unset($_SESSION['google_pending']);
    redirect(url('register.php', ['redirect' => input('redirect')]));
}

$errors = [];
if (is_post()) {
    require_csrf();
    $data = [
        'first_name' => input('first_name'),
        'last_name'  => input('last_name'),
        'email'      => strtolower(input('email')),
        'phone'      => input('phone'),
        'alt_phone'  => input('alt_phone'),
        'id_number'  => input('id_number'),
        'address'    => input('address'),
        'company'    => input('company'),
        'country'    => strtoupper(input('country', 'ZA')),
    ];
    if (!isset(REGISTER_COUNTRIES[$data['country']])) {
        $data['country'] = 'ZA';
    }
    $password = (string) ($_POST['password'] ?? '');
    if ($google) {
        $data['email'] = $google['email'];
        $password = $_POST['password_confirm'] = bin2hex(random_bytes(24));   // never used: they log in with Google
    }

    if (is_spam_submission()) {
        redirect(url('index.php'));
    }
    foreach (['first_name' => 'Please enter your first name.', 'last_name' => 'Please enter your surname.'] as $field => $message) {
        if ($data[$field] === '') {
            $errors[$field] = $message;
        }
    }
    if (!filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
        $errors['email'] = 'Please enter a valid email address.';
    }
    if (!valid_phone($data['phone'])) {
        $errors['phone'] = 'Please enter a valid cellphone number.';
    }
    $bank = bank_choice(input('bank'));
    if ($bank === '') {
        $errors['bank'] = 'Please tell us which bank you are with.';
    }
    // Clients outside South Africa have no SA ID, so a passport number is how we know them.
    if ($data['country'] !== 'ZA' && !preg_match('/^[A-Za-z0-9]{6,20}$/', str_replace(' ', '', $data['id_number']))) {
        $errors['id_number'] = 'Clients outside South Africa need to give their passport number to register.';
    }
    if (strlen($password) < 8) {
        $errors['password'] = 'Use at least 8 characters.';
    } elseif ($password !== (string) ($_POST['password_confirm'] ?? '')) {
        $errors['password_confirm'] = 'The passwords do not match.';
    }
    if (empty($_POST['terms'])) {
        $errors['terms'] = 'Please accept the auction terms to register.';
    }

    if (!$errors) {
        $exists = db()->prepare('SELECT COUNT(*) FROM users WHERE email = ?');
        $exists->execute([$data['email']]);
        if ((int) $exists->fetchColumn() > 0) {
            $errors['email'] = 'An account with this email already exists — please log in instead.';
        }
    }

    if (!$errors) {
        try {
            db()->prepare('INSERT INTO users (first_name, last_name, email, phone, alt_phone, id_number, address, company, password_hash, bidder_status)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([
                    mb_substr($data['first_name'], 0, 80),
                    mb_substr($data['last_name'], 0, 80),
                    $data['email'],
                    mb_substr($data['phone'], 0, 40),
                    $data['alt_phone'] !== '' ? mb_substr($data['alt_phone'], 0, 40) : null,
                    $data['id_number'] !== '' ? mb_substr($data['id_number'], 0, 30) : null,
                    $data['address'] !== '' ? mb_substr($data['address'], 0, 255) : null,
                    $data['company'] !== '' ? mb_substr($data['company'], 0, 150) : null,
                    password_hash($password, PASSWORD_DEFAULT),
                    REQUIRE_BIDDER_APPROVAL ? 'pending' : 'approved',
                ]);
            $newId = (int) db()->lastInsertId();
            if (has_column('users', 'country')) {
                db()->prepare('UPDATE users SET country = ? WHERE id = ?')->execute([$data['country'], $newId]);
            }
            if (has_column('users', 'bank')) {
                db()->prepare('UPDATE users SET bank = ? WHERE id = ?')->execute([$bank, $newId]);
            }
            referral_apply($newId);   // came through somebody's Bring a buyer link?
            try {
                career_lead_from_user($newId);   // or a careers applicant's link?
            } catch (Throwable) {
            }
            if ($google && has_column('users', 'google_id')) {
                db()->prepare('UPDATE users SET google_id = ? WHERE id = ?')->execute([$google['sub'], $newId]);
                unset($_SESSION['google_pending']);
            }
            // No bidder number yet. It is issued with the registration deposit, which is
            // what makes a bid able to take a vehicle home — see bidder-number.php.

            $stmt = db()->prepare('SELECT * FROM users WHERE id = ?');
            $stmt->execute([$newId]);
            $account = $stmt->fetch();
            login_user($account);
            // Every new bidder gets the weekly vehicles email unless they untick the box.
            if (!empty($_POST['newsletter'])) {
                $account['newsletter'] = newsletter_subscribe($data['email'],
                    trim($data['first_name'] . ' ' . $data['last_name']), 'registration')['ok'];
            }
            if (!empty($_POST['whatsapp_alerts']) && has_column('users', 'whatsapp_alerts')) {
                db()->prepare('UPDATE users SET whatsapp_alerts = 1 WHERE id = ?')->execute([$newId]);
            }
            $previewNote = '';
            if (input('preview_date') !== '' && viewings_ready()) {   // booked a viewing-day preview while registering
                $booked = viewing_book($account, 'preview', null, input('preview_date'), input('preview_time'), !empty($_POST['mechanic']));
                $previewNote = is_int($booked) ? ' Your preview is booked for ' . viewing_label(input('preview_date'), input('preview_time')) . '.' : '';
            }
            // Their registration goes straight onto Admin → Registrations, with what they will bid on,
            // so the office only has to review and send the invoice; the office is told by email.
            $bidOn = input('bid_on') === 'heavy' ? 'Trucks, trailers, plant & farm equipment' : 'Cars, bakkies & SUVs';
            if (has_tables('enquiries')) {
                db()->prepare("INSERT INTO enquiries (type, user_id, name, email, phone, subject, message, details)
                    VALUES ('bidder', ?, ?, ?, ?, 'New registration — send the registration invoice', ?, ?)")
                    ->execute([$newId, trim($data['first_name'] . ' ' . $data['last_name']), $data['email'], mb_substr($data['phone'], 0, 40),
                        'Registered on the website. Will bid on: ' . $bidOn . '.',
                        json_encode(['looking_for' => $bidOn, 'id_number' => $data['id_number'], 'bank' => $bank] + (referral_cookie() !== '' ? ['ref' => referral_cookie()] : []) + (lead_source() !== '' ? ['source' => lead_source()] : []), JSON_UNESCAPED_UNICODE)]);
            }
            $officeNote = ['name' => trim($data['first_name'] . ' ' . $data['last_name']), 'email' => $data['email'], 'phone' => $data['phone'],
                'subject' => 'New registration — send the registration invoice', 'message' => 'Will bid on: ' . $bidOn . '. Open Admin → Registrations to send their invoice.'];
            mail_after_response(static function () use ($account, $officeNote): void {
                mail_welcome($account);
                mail_enquiry_admin('bidder', $officeNote, null);
            });
            track_event('sign_up', ['method' => $google ? 'google' : 'website']);
            flash('success', 'Welcome to ' . SITE_NAME . '! You can bid on any open lot right away. We will email your '
                . 'registration invoice with our banking details — your bids count, and your bidder number is issued, '
                . 'the day the deposit reflects.' . $previewNote);
            redirect($redirectTo);
        } catch (PDOException $e) {
            $errors['email'] = 'We could not create your account. Please try again or call us on ' . COMPANY_PHONE . '.';
        }
    }
}

$fieldError = static fn(string $field): string => isset($errors[$field]) ? '<span class="error-text">' . e($errors[$field]) . '</span>' : '';
$fieldClass = static fn(string $field): string => isset($errors[$field]) ? 'field field-error' : 'field';

$page_title = 'Register to bid';
$page_description = 'Create your ' . SITE_NAME . ' bidder account to bid online on cars, bakkies, trucks, trailers and plant equipment.';
require __DIR__ . '/includes/header.php';
?>

<section class="auth-wrap">
    <div class="auth-form-col">
        <div class="auth-card form-card" style="max-width:560px">
            <span class="eyebrow"><i class="fa-solid fa-user-plus"></i> Bidder registration</span>
            <h1 style="font-size:2.2rem">Register to bid</h1>
            <p class="text-muted">Creating your account is free. Your registration deposit (<?= e(registration_deposit_range()) ?>) then activates your
               bidder number for online and live bidding. It is not a fee: it goes towards your purchase when you win, and is refunded in full if you do not.</p>
            <details class="reg-guide-mobile">
                <summary><i class="fa-solid fa-route"></i> How buying works — 7 simple steps</summary>
                <?= bidder_guide_html(true) ?>
            </details>

            <?php if ($google): ?>
                <div class="flash flash-info" style="margin:1rem 0 0"><i class="fa-brands fa-google"></i><span>Signed in with Google as
                    <strong><?= e($google['email']) ?></strong> — you will log in with Google, so there is no password to choose.
                    <a class="view-all" href="<?= url('register.php', ['google' => 'cancel', 'redirect' => input('redirect')]) ?>">Use a different email</a></span></div>
            <?php else: ?>
                <div class="mt-2"><?= google_login_button(input('redirect'), 'Sign up with Google') ?></div>
            <?php endif; ?>

            <form method="post" class="mt-2" novalidate data-steps>
                <?= csrf_field() ?><?= honeypot_field() ?>
                <input type="hidden" name="redirect" value="<?= e(input('redirect')) ?>">
                <div class="form-step" data-step-title="Your details">
                <div class="form-grid">
                    <div class="<?= $fieldClass('first_name') ?>">
                        <label for="first_name">First name</label>
                        <input class="input" id="first_name" name="first_name" autocomplete="given-name" value="<?= e(old('first_name', $google['first_name'] ?? '')) ?>" required>
                        <?= $fieldError('first_name') ?>
                    </div>
                    <div class="<?= $fieldClass('last_name') ?>">
                        <label for="last_name">Surname</label>
                        <input class="input" id="last_name" name="last_name" autocomplete="family-name" value="<?= e(old('last_name', $google['last_name'] ?? '')) ?>" required>
                        <?= $fieldError('last_name') ?>
                    </div>
                    <div class="<?= $fieldClass('email') ?>">
                        <label for="email">Email address</label>
                        <input class="input" id="email" type="email" name="email" autocomplete="email" value="<?= e($google['email'] ?? old('email')) ?>"<?= $google ? ' readonly' : '' ?> required>
                        <?= $fieldError('email') ?>
                    </div>
                    <div class="<?= $fieldClass('phone') ?>">
                        <label for="phone">Cellphone</label>
                        <input class="input" id="phone" type="tel" name="phone" autocomplete="tel" value="<?= e(old('phone')) ?>" placeholder="e.g. 082 123 4567" required data-register-start>
                        <?= $fieldError('phone') ?>
                        <span class="help">If you get stuck, we keep your name and number so our team can help you finish.</span>
                    </div>
                    <?= bank_field_html(old('bank'), $errors['bank'] ?? '') ?>
                    <div class="field">
                        <label for="alt_phone">Alternative number (optional)</label>
                        <input class="input" id="alt_phone" type="tel" name="alt_phone" value="<?= e(old('alt_phone')) ?>">
                    </div>
                </div>
                </div>
                <div class="form-step" data-step-title="ID &amp; address">
                <div class="form-grid">
                    <div class="field">
                        <label for="country">Country you live in</label>
                        <select class="select" id="country" name="country" data-country>
                            <?php foreach (REGISTER_COUNTRIES as $code => $name): ?>
                                <option value="<?= e($code) ?>"<?= old('country', 'ZA') === $code ? ' selected' : '' ?>><?= e($name) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <span class="help" data-delivery-note>Free delivery anywhere in South Africa.</span>
                    </div>
                    <div class="<?= $fieldClass('id_number') ?>">
                        <label for="id_number" data-id-label>ID or passport number</label>
                        <input class="input" id="id_number" name="id_number" value="<?= e(old('id_number')) ?>" autocomplete="off">
                        <?= $fieldError('id_number') ?: '<span class="help" data-id-help>Required by law before you can bid. Leave it blank and send it to us later if you prefer.</span>' ?>
                    </div>
                    <div class="field field-full">
                        <label for="address">Residential address</label>
                        <input class="input" id="address" name="address" autocomplete="street-address" value="<?= e(old('address')) ?>" placeholder="Street, suburb, town, postal code">
                    </div>
                    <div class="field field-full">
                        <label for="company">Company (optional)</label>
                        <input class="input" id="company" name="company" autocomplete="organization" value="<?= e(old('company')) ?>">
                    </div>
                </div>
                </div>
                <div class="form-step" data-step-title="Bidding &amp; account">
                <div class="form-grid">
                    <?php if (!$google): ?>
                    <div class="<?= $fieldClass('password') ?>">
                        <label for="password">Password</label>
                        <input class="input" id="password" type="password" name="password" autocomplete="new-password" minlength="8" required>
                        <?= $fieldError('password') ?: '<span class="help">At least 8 characters</span>' ?>
                    </div>
                    <div class="<?= $fieldClass('password_confirm') ?>">
                        <label for="password_confirm">Confirm password</label>
                        <input class="input" id="password_confirm" type="password" name="password_confirm" autocomplete="new-password" required>
                        <?= $fieldError('password_confirm') ?>
                    </div>
                    <?php endif; ?>
                    <div class="field field-full">
                        <span class="field-label">What will you bid on?</span>
                        <?php $bidOn = old('bid_on', 'light'); ?>
                        <label class="check"><input type="radio" name="bid_on" value="light"<?= $bidOn !== 'heavy' ? ' checked' : '' ?>> <span>Cars, bakkies &amp; SUVs — registration deposit <?= e(format_rand(registration_deposit('car'))) ?></span></label>
                        <label class="check"><input type="radio" name="bid_on" value="heavy"<?= $bidOn === 'heavy' ? ' checked' : '' ?>> <span>Trucks, trailers, plant &amp; farm equipment — registration deposit <?= e(format_rand(registration_deposit('truck'))) ?></span></label>
                        <span class="help">Refunded in full if you do not buy. We email you the invoice with our banking details, and your bidder number is issued the day it reflects.</span>
                    </div>
                    <div class="field field-full reg-preview">
                        <span class="field-label">Come and view? <span class="help">(optional)</span></span>
                        <div class="form-grid">
                            <div class="field"><label for="preview_date">Preview day</label>
                                <select class="select" id="preview_date" name="preview_date">
                                    <option value="">Not now — I will book later</option>
                                    <?php foreach (preview_dates(4) as $d): ?><option value="<?= e($d) ?>"<?= old('preview_date') === $d ? ' selected' : '' ?>><?= e(date('l j F', strtotime($d))) ?></option><?php endforeach; ?>
                                </select></div>
                            <div class="field"><label for="preview_time">Time</label>
                                <select class="select" id="preview_time" name="preview_time"><?php foreach (preview_times() as $t): ?><option<?= old('preview_time') === $t ? ' selected' : '' ?>><?= e($t) ?></option><?php endforeach; ?></select></div>
                        </div>
                        <label class="check"><input type="checkbox" name="mechanic" value="1"<?= !empty($_POST['mechanic']) ? ' checked' : '' ?>> <span>I will bring a trusted mechanic (you are welcome to)</span></label>
                        <span class="help">Previews are every <?= e(viewing_day_name()) ?> at our yard. Winners choose their own date to view and collect.</span>
                    </div>
                    <div class="field field-full">
                        <label class="check"><input type="checkbox" name="whatsapp_alerts" value="1"<?= !is_post() || !empty($_POST['whatsapp_alerts']) ? ' checked' : '' ?>> <span><i class="fa-brands fa-whatsapp" style="color:#25d366"></i> WhatsApp me when a vehicle I bid on or watch receives a new bid.</span></label>
                    </div>
                    <div class="field field-full">
                        <label class="check"><input type="checkbox" name="terms" value="1"<?= !empty($_POST['terms']) ? ' checked' : '' ?>> <span>I accept the <a class="view-all" href="<?= url('terms.php') ?>" target="_blank">auction terms &amp; conditions</a> and understand that bids are binding offers.</span></label>
                        <?= $fieldError('terms') ?>
                    </div>
                    <div class="field field-full">
                        <label class="check"><input type="checkbox" name="newsletter" value="1"<?= !is_post() || !empty($_POST['newsletter']) ? ' checked' : '' ?>> <span>Email me the vehicles on auction every week. You can unsubscribe from any of them.</span></label>
                    </div>
                </div>
                <button class="btn btn-brand btn-block btn-lg mt-2" type="submit">Create bidder account</button>
                </div>
            </form>
            <p class="mt-2 mb-0 text-center">Already registered? <a class="view-all" href="<?= url('login.php', ['redirect' => input('redirect')]) ?>">Log in</a></p>
        </div>
    </div>
    <div class="auth-side" style="background-image:url('<?= asset('img/hero-truck-sunset.jpg') ?>')">
        <div>
            <h2>How buying at Momentum works</h2>
            <?= bidder_guide_html(true) ?>
        </div>
    </div>
</section>

<script>
(function () {
    var country = document.querySelector('[data-country]');
    if (!country) return;
    var label = document.querySelector('[data-id-label]'), help = document.querySelector('[data-id-help]'),
        note = document.querySelector('[data-delivery-note]'), input = document.getElementById('id_number');
    function update() {
        var local = country.value === 'ZA';
        label.textContent = local ? 'ID or passport number' : 'Passport number';
        input.required = !local;
        if (help) help.textContent = local
            ? 'Required by law before you can bid. Leave it blank and send it to us later if you prefer.'
            : 'Required for clients outside South Africa.';
        note.textContent = local ? 'Free delivery anywhere in South Africa.'
            : 'We deliver to you at a cost we quote per vehicle. Delivery is free only within South Africa.';
    }
    country.addEventListener('change', update);
    update();
})();
</script>

<script>
// A registration that is never finished can still be followed up: once the name and phone are
// in, they are saved as a lead (ajax/register-start.php), as the note under the phone field says.
(function () {
    var phone = document.querySelector('[data-register-start]');
    if (!phone) return;
    var sent = false;
    phone.addEventListener('change', function () {
        var f = phone.form, digits = phone.value.replace(/\D/g, '');
        if (sent || digits.length < 9 || !f.first_name.value.trim()) return;
        sent = true;
        var body = new FormData();
        ['first_name', 'last_name', 'phone', 'email'].forEach(function (n) { if (f[n]) body.append(n, f[n].value); });
        body.append('_token', (document.querySelector('meta[name="csrf-token"]') || {}).content || '');
        fetch('<?= url('ajax/register-start.php') ?>', { method: 'POST', body: body, credentials: 'same-origin' }).catch(function () {});
    });
})();
</script>
<?php require __DIR__ . '/includes/footer.php'; ?>
