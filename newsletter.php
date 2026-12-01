<?php
/**
 * Auction alerts: the footer form posts here, and the unsubscribe link in every mailing
 * lands here too (newsletter.php?u=token).
 */
require_once __DIR__ . '/config.php';

$done = null;

if (is_post()) {
    require_csrf();
    if (is_spam_submission()) {
        redirect(url('newsletter.php'));
    }
    $result = newsletter_subscribe(input('email'), input('name'), input('source') ?: 'footer');
    flash($result['ok'] ? 'success' : 'error', $result['message']);
    redirect(safe_redirect(input('back'), url('newsletter.php')));
}

if (input('u') !== '') {
    $done = newsletter_unsubscribe(input('u'));
}

$page_title = $done === null ? 'Auction alerts' : ($done ? 'You are unsubscribed' : 'Link not recognised');
$page_description = 'Get an email when ' . SITE_NAME . ' opens a new auction, with the lots that are coming up.';
$active_nav = '';
require APP_ROOT . '/includes/header.php';
?>

<section class="section">
    <div class="container narrow">
        <?php if ($done === true): ?>
            <div class="empty-state">
                <i class="fa-solid fa-circle-check"></i>
                <h3>Done — you are off the list</h3>
                <p class="text-muted">You will not get any more auction alerts from us. Nothing else about your
                   account changes, and you can sign up again below whenever you like.</p>
            </div>
        <?php elseif ($done === false): ?>
            <div class="empty-state">
                <i class="fa-solid fa-link-slash"></i>
                <h3>We do not recognise that link</h3>
                <p class="text-muted">It may have been cut short by your email program. Copy the whole address, or
                   email <a href="mailto:<?= e(company_email()) ?>"><?= e(company_email()) ?></a> and we will take you off by hand.</p>
            </div>
        <?php endif; ?>

        <div class="panel">
            <div class="panel-head">Auction alerts</div>
            <div class="panel-body">
                <p>One email when a new auction opens: the dates, the kind of stock on it and a link to the catalogue.
                   No more than that, and every mail has an unsubscribe link in it.</p>
                <form method="post" class="form-grid">
                    <?= csrf_field() ?><?= honeypot_field() ?>
                    <input type="hidden" name="source" value="newsletter-page">
                    <div class="field">
                        <label for="name">Your name (optional)</label>
                        <input class="input" id="name" name="name" autocomplete="name">
                    </div>
                    <div class="field">
                        <label for="email">Email address</label>
                        <input class="input" id="email" name="email" type="email" required autocomplete="email">
                    </div>
                    <div class="field field-full">
                        <button class="btn btn-brand" type="submit"><i class="fa-solid fa-bell"></i> Send me auction alerts</button>
                    </div>
                </form>
                <p class="help mb-0">We keep your address for this one purpose and do not sell or share it.
                   See our <a href="<?= url('terms.php') ?>">terms and privacy notice</a>.</p>
            </div>
        </div>
    </div>
</section>

<?php require APP_ROOT . '/includes/footer.php'; ?>
