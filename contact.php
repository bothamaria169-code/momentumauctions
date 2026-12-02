<?php
require_once __DIR__ . '/config.php';

const CONTACT_SUBJECTS = ['Buy A Vehicle', 'Auctions & Bidding', 'Help with Finance', 'Other'];

$user = current_user();
$errors = [];

if (is_post()) {
    require_csrf();
    if (is_spam_submission()) {
        flash('success', 'Thank you for your message — we will be in touch.');
        redirect(url('contact.php'));
    }
    $data = [
        'name'     => input('name'),
        'phone'    => input('phone'),
        'email'    => input('email'),
        'location' => input('location'),
        'subject'  => in_array(input('subject'), CONTACT_SUBJECTS, true) ? input('subject') : '',
        'message'  => input('message'),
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
    if ($data['subject'] === '') {
        $errors['subject'] = 'Please choose a subject.';
    }
    if (mb_strlen($data['message']) < 5) {
        $errors['message'] = 'Please tell us a little more.';
    }
    if (!$errors) {
        create_enquiry($data['subject'] === 'Help with Finance' ? 'finance' : ($data['subject'] === 'Sell A Vehicle' ? 'sell' : 'contact'), $data);
        flash('success', 'Thank you, ' . $data['name'] . '! Your message has been sent and our team will get back to you shortly.');
        redirect(url('contact.php'));
    }
}

$selectedSubject = old('subject', in_array(input('subject'), CONTACT_SUBJECTS, true) ? input('subject') : '');
$fieldClass = static fn(string $field, string $extra = ''): string => trim('field ' . $extra . (isset($errors[$field]) ? ' field-error' : ''));
$fieldError = static fn(string $field): string => isset($errors[$field]) ? '<span class="error-text">' . e($errors[$field]) . '</span>' : '';

$page_title = 'Contact us';
$page_description = 'Contact Momentum Auctions: call ' . COMPANY_PHONE . ', email ' . company_email() . ', visit our auction warehouse in Randfontein or our head office in Centurion.';
$active_nav = 'contact';
require __DIR__ . '/includes/header.php';
?>

<section class="page-banner">
    <div class="container">
        <div class="crumbs"><a href="<?= url('index.php') ?>">Home</a><span>Contact us</span></div>
        <h1>Contact us</h1>
        <p>Questions about a lot, bidding, a pre-auction purchase or finance? Our specialist team is ready to assist. Office hours: Monday to Friday, 08:00 – 17:00.</p>
    </div>
</section>

<section class="section-tight">
    <div class="container info-cards">
        <div class="info-card"><i class="fa-solid fa-phone"></i><div><h3>Call the office</h3><p><a href="tel:<?= e(COMPANY_PHONE_INTL) ?>"><?= e(COMPANY_PHONE_LINES) ?></a></p></div></div>
        <div class="info-card"><i class="fa-solid fa-envelope"></i><div><h3>Email</h3><p><a href="mailto:<?= e(company_email()) ?>"><?= e(company_email()) ?></a></p></div></div>
        <div class="info-card"><i class="fa-brands fa-whatsapp"></i><div><h3>WhatsApp</h3><p><a href="<?= e(whatsapp_url('Hi ' . SITE_NAME . ', I have a question.')) ?>" target="_blank" rel="noopener">Chat to us now</a></p></div></div>
        <div class="info-card"><i class="fa-solid fa-location-dot"></i><div><h3>Auction warehouse</h3><p><?= e(COMPANY_ADDRESS) ?></p></div></div>
        <div class="info-card"><i class="fa-solid fa-building"></i><div><h3>Head office</h3><p><?= e(COMPANY_HEAD_OFFICE) ?><br><small class="text-muted"><?= e(COMPANY_LEGAL_NAME) ?> · <?= e(COMPANY_REGISTRATION) ?></small></p></div></div>
        <div class="info-card"><i class="fa-brands fa-facebook-f"></i><div><h3>Follow us</h3><p><a href="<?= e(COMPANY_FACEBOOK) ?>" target="_blank" rel="noopener">Facebook</a> · <a href="<?= e(COMPANY_INSTAGRAM) ?>" target="_blank" rel="noopener">Instagram</a></p></div></div>
    </div>
</section>

<section class="section section-alt">
    <div class="container content-grid" style="align-items:start">
        <form class="form-card" method="post" novalidate>
            <?= csrf_field() ?><?= honeypot_field() ?>
            <h2 class="form-section-title">Send us a message</h2>
            <div class="form-grid">
                <div class="<?= $fieldClass('name') ?>"><label for="name">Name</label><input class="input" id="name" name="name" autocomplete="name" value="<?= e(old('name', $user ? trim($user['first_name'] . ' ' . $user['last_name']) : '')) ?>" required><?= $fieldError('name') ?></div>
                <div class="<?= $fieldClass('phone') ?>"><label for="phone">Contact number</label><input class="input" id="phone" type="tel" name="phone" autocomplete="tel" value="<?= e(old('phone', (string) ($user['phone'] ?? ''))) ?>" required><?= $fieldError('phone') ?></div>
                <div class="<?= $fieldClass('email') ?>"><label for="email">Email</label><input class="input" id="email" type="email" name="email" autocomplete="email" value="<?= e(old('email', $user['email'] ?? '')) ?>" required><?= $fieldError('email') ?></div>
                <div class="field"><label for="location">Location</label><input class="input" id="location" name="location" value="<?= e(old('location')) ?>" placeholder="Town or country"></div>
                <div class="<?= $fieldClass('subject', 'field-full') ?>"><label for="subject">Subject</label>
                    <select class="select" id="subject" name="subject" required>
                        <option value="">Select your subject</option>
                        <?php foreach (CONTACT_SUBJECTS as $subject): ?><option<?= $selectedSubject === $subject ? ' selected' : '' ?>><?= e($subject) ?></option><?php endforeach; ?>
                    </select><?= $fieldError('subject') ?>
                </div>
                <div class="<?= $fieldClass('message', 'field-full') ?>"><label for="message">Message</label><textarea class="textarea" id="message" name="message" required><?= e(old('message')) ?></textarea><?= $fieldError('message') ?></div>
            </div>
            <button class="btn btn-brand btn-lg mt-2" type="submit"><i class="fa-solid fa-paper-plane"></i> Send message</button>
            <a class="btn btn-whatsapp btn-lg mt-2" href="<?= e(whatsapp_url('Hi ' . SITE_NAME . ', I have a question.')) ?>" target="_blank" rel="noopener"><i class="fa-brands fa-whatsapp"></i> Or chat on WhatsApp</a>
        </form>

        <div class="stack">
            <iframe class="panel" title="Map of our Randfontein auction warehouse" src="https://maps.google.com/maps?q=1%20Leyland%20Road%2C%20Aureus%2C%20Randfontein&amp;z=13&amp;output=embed" style="width:100%;height:360px;border:0" loading="lazy" referrerpolicy="no-referrer-when-downgrade"></iframe>
            <div class="panel">
                <div class="panel-head">Visiting the auction warehouse</div>
                <div class="panel-body">
                    <p>Viewing is every <?= e(VIEWING_DAY) ?>, <?= e(VIEWING_HOURS) ?>, at <?= e(COMPANY_ADDRESS) ?>, and is for <strong>registered bidders only</strong> — bring your bidder number.
                       Buying on Pre-Auction or in-house finance? Your test drive is at our head office, <?= e(COMPANY_HEAD_OFFICE) ?>, or on delivery, once you have your Buyer&rsquo;s Code. Collection is by arrangement on any working day — please call ahead so a member of our team can meet you.</p>
                    <a class="btn btn-outline btn-block" href="https://www.google.com/maps/search/?api=1&amp;query=1+Leyland+Road+Aureus+Randfontein" target="_blank" rel="noopener"><i class="fa-solid fa-diamond-turn-right"></i> Get directions</a>
                </div>
            </div>
        </div>
    </div>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
