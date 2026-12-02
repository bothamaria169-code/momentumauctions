<?php
/**
 * The winner's confirmation page. Opened from the signed link in the "You won" email (no login
 * needed) or from My account → Won. They confirm that we should go ahead with their invoice and say
 * when they can come through for the vehicle. They have WIN_CONFIRM_DAYS days from the close.
 */
require_once __DIR__ . '/config.php';

$vehicle = find_vehicle(null, (int) input('v'));
$winnerId = (int) ($vehicle['high_bidder_id'] ?? 0);
$token = (string) input('t');
$me = current_user();
$allowed = $vehicle && $vehicle['status'] === 'sold' && $winnerId > 0
    && (($token !== '' && hash_equals(win_token((int) $vehicle['id'], $winnerId), $token)) || ($me && (int) $me['id'] === $winnerId));
if (!$allowed) {
    http_response_code(404);
    $page_title = 'Link not valid';
    require __DIR__ . '/includes/header.php';
    echo '<div class="container section"><div class="empty-state"><i class="fa-solid fa-link-slash"></i><h3>This link is not valid</h3>'
        . '<p class="text-muted">Open the link in your "You won" email again, or log in and look under My account → Won. Need help? Call ' . e(COMPANY_PHONE) . '.</p></div></div>';
    require __DIR__ . '/includes/footer.php';
    exit;
}
$find = db()->prepare('SELECT * FROM users WHERE id = ?');
$find->execute([$winnerId]);
$winner = $find->fetch();
$self = url('win.php', ['v' => (int) $vehicle['id'], 't' => win_token((int) $vehicle['id'], $winnerId)]);
$state = win_state((int) $vehicle['id']);
$confirmed = !empty($state['confirmed_at']) && (int) ($state['user_id'] ?? 0) === $winnerId;

if (is_post() && input('action') === 'confirm') {
    require_csrf();
    $error = win_confirm($vehicle, $winner, (string) input('date'), (string) input('time'), (string) input('note'));
    flash($error === null ? 'success' : 'error', $error ?? 'Thank you — confirmed. We are preparing your invoice.');
    redirect($self);
}

$title = vehicle_title($vehicle);
$price = (float) ($vehicle['sold_price'] ?? 0);
$charges = auction_win_charges($price);
$deadline = win_deadline($vehicle);
$late = time() > $deadline;
$page_title = 'Confirm your winning bid';
$page_robots = 'noindex,nofollow';
header('X-Robots-Tag: noindex, nofollow');
require __DIR__ . '/includes/header.php';
?>
<div class="container section win-page">
    <div class="win-hero">
        <span class="eyebrow"><i class="fa-solid fa-trophy"></i> Congratulations<?= !empty($winner['first_name']) ? ', ' . e($winner['first_name']) : '' ?></span>
        <h1>You won the <?= e($title) ?></h1>
        <p>Your winning bid: <strong><?= e(format_rand($price)) ?></strong><?= !empty($vehicle['lot_number']) ? ' · Lot ' . (int) $vehicle['lot_number'] : '' ?></p>
    </div>

    <div class="content-grid" style="align-items:start">
        <div class="stack">
            <?php if ($confirmed): ?>
                <div class="panel">
                    <div class="panel-head green"><i class="fa-solid fa-circle-check"></i> Confirmed — thank you</div>
                    <div class="panel-body">
                        <p>You asked us to go ahead with your invoice on <?= e(format_datetime($state['confirmed_at'], 'l j F')) ?>. It is emailed to you with our banking details.</p>
                        <ul class="spec-list">
                            <li><span>You can come through</span><span><strong><?= e(viewing_label((string) $state['date'], (string) $state['time'])) ?></strong></span></li>
                            <?php if (!empty($state['note'])): ?><li><span>Your note</span><span><?= e((string) $state['note']) ?></span></li><?php endif; ?>
                        </ul>
                        <p class="help mb-0">We confirm your date by email, or offer the nearest open time. Need to change it? Choose a new date below, or call <?= e(COMPANY_PHONE) ?>.</p>
                    </div>
                </div>
            <?php endif; ?>

            <form class="panel" method="post" action="<?= e($self) ?>" id="confirm">
                <?= csrf_field() ?><input type="hidden" name="action" value="confirm">
                <div class="panel-head<?= $confirmed ? '' : ' green' ?>"><?= $confirmed ? 'Change the date you can come' : '<i class="fa-solid fa-file-signature"></i> Shall we go ahead with your invoice?' ?></div>
                <div class="panel-body">
                    <?php if (!$confirmed): ?>
                        <p>Please confirm that we should prepare your invoice, and tell us when you can come through for the vehicle.
                            <?php if (!$late): ?><strong>You have until <?= e(date('l j F, H:i', $deadline)) ?></strong> (<?= WIN_CONFIRM_DAYS ?> days from the close).
                            <?php else: ?>The <?= WIN_CONFIRM_DAYS ?> days to confirm have passed, but you can still confirm here — or call us on <?= e(COMPANY_PHONE) ?>.<?php endif; ?></p>
                    <?php endif; ?>
                    <div class="form-grid">
                        <div class="field"><label for="win-date">Date you can come</label><input class="input" type="date" id="win-date" name="date" required min="<?= e(date('Y-m-d', strtotime('tomorrow'))) ?>" max="<?= e(date('Y-m-d', strtotime('+30 days'))) ?>" value="<?= e((string) ($state['date'] ?? '')) ?>"></div>
                        <div class="field"><label for="win-time">Time</label><select class="select" id="win-time" name="time"><?php foreach (collect_times() as $t): ?><option<?= $t === ($state['time'] ?? '10:00') ? ' selected' : '' ?>><?= e($t) ?></option><?php endforeach; ?></select></div>
                        <div class="field field-full"><label for="win-note">Anything we should know? <span class="help">(optional)</span></label><input class="input" id="win-note" name="note" maxlength="300" value="<?= e((string) ($state['note'] ?? '')) ?>"></div>
                    </div>
                    <button class="btn btn-brand btn-lg mt-1" type="submit"><i class="fa-solid fa-check"></i> <?= $confirmed ? 'Update my date' : 'Yes, go ahead with my invoice' ?></button>
                    <p class="help mt-1 mb-0">Monday to Saturday. The vehicle is released once your payment has cleared. Questions first? Call <a href="tel:<?= e(COMPANY_PHONE_INTL) ?>"><?= e(COMPANY_PHONE) ?></a> or <a href="<?= e(wa_to(COMPANY_PHONE_INTL, 'Hi, I won the ' . $title . ' and have a question before I confirm.')) ?>" target="_blank" rel="noopener">WhatsApp us</a>.</p>
                </div>
            </form>
        </div>

        <aside class="stack">
            <div class="panel">
                <div class="panel-head">How you will be charged</div>
                <div class="panel-body">
                    <ul class="spec-list">
                        <?php foreach ($charges['lines'] as [$label, $amount]): ?>
                            <li><span><?= e($label) ?></span><span><?= $amount < 0 ? '− ' : '' ?><?= e(format_rand(abs($amount))) ?></span></li>
                        <?php endforeach; ?>
                        <li><span><strong>Estimated total to pay</strong></span><span><strong><?= e(format_rand($charges['total'])) ?></strong></span></li>
                    </ul>
                    <p class="help mb-0">Your invoice confirms the final figure. Licensing, roadworthy and delivery are not included. Pay only into the account on your official invoice.</p>
                </div>
            </div>
            <div class="panel">
                <div class="panel-head">What happens next</div>
                <div class="panel-body">
                    <ol class="mb-0" style="padding-left:1.1rem">
                        <li>You confirm here and give your date.</li>
                        <li>We email your invoice with our banking details.</li>
                        <li>You pay by EFT within <?= e(payment_window_label()) ?> and send your proof of payment.</li>
                        <li>Once it has cleared, you come through with your ID and collect.</li>
                    </ol>
                    <a class="btn btn-wa btn-sm mt-1" href="<?= e(whatsapp_url('Hi ' . SITE_NAME . ', I won the ' . vehicle_title($vehicle) . (!empty($vehicle['lot_number']) ? ' (Lot ' . $vehicle['lot_number'] . ')' : '') . ' and I am following up. Name: ' . trim(($winner['first_name'] ?? '') . ' ' . ($winner['last_name'] ?? '')) . '.')) ?>" target="_blank" rel="noopener"><i class="fa-brands fa-whatsapp"></i> Follow up on WhatsApp</a>
                    <p class="help mb-0 mt-1"><a class="view-all" href="<?= url('after-you-win.php') ?>">Full guide: documents, collection or delivery, and the laws that protect you</a></p>
                </div>
            </div>
        </aside>
    </div>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
