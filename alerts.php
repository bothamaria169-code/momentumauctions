<?php
/**
 * Vehicle alerts: the sign-up forms on the make pages, the stock search and the account
 * area all post here, and the "stop this alert" link in every one of those emails lands
 * here too (alerts.php?u=token, or ?u=token&all=1 to stop the lot of them).
 *
 * The link has to work for somebody who has never had an account, which is why it is a
 * token in the address and not a login — the same way newsletter.php does it.
 */
require_once __DIR__ . '/config.php';

$user = current_user();
$stopped = null;      // the alert a link switched off
$notFound = false;

if (is_post()) {
    require_csrf();
    if (is_spam_submission()) {
        redirect(url('alerts.php'));
    }
    $back = safe_redirect(input('back'), url('alerts.php'));

    if (input('action') === 'stop') {
        // Only ever somebody's own alert: their account, or the address on it.
        if ($user && vehicle_alert_stop((int) input('id'), (int) $user['id'], (string) $user['email'])) {
            flash('success', 'That alert is off. We will not email you about it again.');
        } else {
            flash('error', 'We could not find that alert.');
        }
        redirect($back);
    }

    $result = vehicle_alert_save($_POST, $user ? (int) $user['id'] : null);
    flash($result['ok'] ? 'success' : 'error', $result['message']);
    redirect($back);
}

if (input('u') !== '') {
    $stopped = vehicle_alert_unsubscribe(input('u'), input('all') === '1');
    $notFound = $stopped === null;
}

// The alerts already on this visitor's address, so they can see what they asked for.
$mine = $user ? vehicle_alerts_for_user((int) $user['id'], (string) $user['email']) : [];

$page_title = match (true) {
    $stopped !== null => 'Your alert is off',
    $notFound         => 'Link not recognised',
    default           => 'Vehicle alerts',
};
$page_description = 'Tell ' . SITE_NAME . ' which vehicle you are after — make, model, year and budget — and we will '
    . 'email you when a matching lot opens on auction.';
$page_canonical = absolute_link(url('alerts.php'));
$active_nav = '';
require __DIR__ . '/includes/header.php';
?>

<section class="page-banner">
    <div class="container">
        <div class="crumbs"><a href="<?= url('index.php') ?>">Home</a><span>Vehicle alerts</span></div>
        <h1>Vehicle alerts: tell us what you need</h1>
        <p>Stock comes in every week and the good lots go quickly. Leave us the make, the model and your budget, and
           we will email you the day one opens for bids — before you have to go looking for it.</p>
    </div>
</section>

<section class="section">
    <div class="container narrow stack">
        <?php if ($stopped !== null): ?>
            <div class="empty-state">
                <i class="fa-solid fa-circle-check"></i>
                <h3><?= input('all') === '1' ? 'Every alert on that address is off' : 'That alert is off' ?></h3>
                <p class="text-muted">
                    <?php if (input('all') === '1'): ?>
                        We will not email you about new stock again. Nothing else about your account changes, and you
                        can set a new alert up below whenever you like.
                    <?php else: ?>
                        You will hear nothing more from us about
                        <strong><?= e(vehicle_alert_describe($stopped)) ?></strong>.
                        Any other alerts you set up are untouched —
                        <a href="<?= e(vehicle_alert_link((string) $stopped['unsubscribe_token'], true)) ?>">stop those as well</a>
                        if you would rather hear nothing at all.
                    <?php endif; ?>
                </p>
            </div>
        <?php elseif ($notFound): ?>
            <div class="empty-state">
                <i class="fa-solid fa-link-slash"></i>
                <h3>We do not recognise that link</h3>
                <p class="text-muted">It may have been cut short by your email program. Copy the whole address out of
                   the email, or write to <a href="mailto:<?= e(company_email()) ?>"><?= e(company_email()) ?></a> and we
                   will take you off by hand.</p>
            </div>
        <?php endif; ?>

        <?php require __DIR__ . '/includes/alert-form.php'; ?>

        <?php if ($mine): ?>
            <div class="panel">
                <div class="panel-head green">What we are watching for you</div>
                <div class="panel-body">
                    <ul class="spec-list">
                        <?php foreach ($mine as $alert): ?>
                            <li>
                                <span>
                                    <strong><?= e(vehicle_alert_describe($alert)) ?></strong><br>
                                    <span class="help">
                                        <?= vehicle_alert_open_lots($alert) ?> on auction now ·
                                        asked <?= e(format_datetime($alert['created_at'], 'j M Y')) ?>
                                    </span>
                                </span>
                                <span>
                                    <a class="btn btn-outline btn-sm" href="<?= e(vehicle_alert_url($alert)) ?>">See them</a>
                                    <form method="post" class="inline-form">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="stop">
                                        <input type="hidden" name="id" value="<?= (int) $alert['id'] ?>">
                                        <input type="hidden" name="back" value="<?= e(url('alerts.php')) ?>">
                                        <button class="btn btn-outline btn-sm" type="submit">Stop</button>
                                    </form>
                                </span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                    <p class="help mb-0">These also sit under <a href="<?= url('account.php', ['tab' => 'alerts']) ?>">My
                       account &rarr; Vehicle alerts</a>.</p>
                </div>
            </div>
        <?php endif; ?>

        <div class="panel">
            <div class="panel-head dark">What you will get</div>
            <div class="panel-body">
                <ul class="check-list mb-0">
                    <li><span><strong>One email per batch of stock</strong>, with up to six matching lots in it — the photo,
                        the mileage, what it is sitting at and when it closes.</span></li>
                    <li><span><strong>Nothing when nothing matches.</strong> A quiet week means no email at all.</span></li>
                    <li><span><strong>No lot twice.</strong> Once we have shown you a lot we do not send it again.</span></li>
                    <li><span><strong>Stop it from any email</strong>, one alert at a time or all of them, without logging in.</span></li>
                </ul>
            </div>
        </div>

        <div class="panel">
            <div class="panel-head">While you wait</div>
            <div class="panel-body stack">
                <p class="mb-0">An alert tells you when something arrives. These tell you what to pay for it, and what
                   the same model has fetched here before.</p>
                <div class="row">
                    <?php if (SHOW_SOLD_PRICES): ?><a class="btn btn-outline" href="<?= url('price-guide.php') ?>"><i class="fa-solid fa-chart-line"></i> Sold price guide</a><?php endif; ?>
                    <a class="btn btn-outline" href="<?= url('inventory.php') ?>">Browse all stock</a>
                    <a class="btn btn-outline" target="_blank" rel="noopener"
                       href="<?= e(whatsapp_url('Hi ' . SITE_NAME . ', I am looking for a specific vehicle. Can you let me know when one comes in?')) ?>">
                        <i class="fa-brands fa-whatsapp"></i> Ask on WhatsApp
                    </a>
                </div>
            </div>
        </div>
    </div>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
