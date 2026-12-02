<?php
/**
 * The buyer's private Pre-Auction page (link in every Pre-Auction email): where the request stands in five
 * steps, accept a suggested commitment, confirm they are going ahead (with their gate-pass details)
 * before any invoice, upload proof of payment, the head-office viewing, and the decision after the
 * test drive — pay the balance or ask for the commitment back. Not ready to commit? Register and bid.
 */
require_once __DIR__ . '/config.php';

expire_old_invoices();   // an unpaid commitment invoice lapses after 3 days
$app = buynow_find((string) input('t'));
if (!$app) {
    http_response_code(404);
    $page_title = 'Request not found';
    $page_robots = 'noindex, nofollow';
    require __DIR__ . '/includes/header.php';
    echo '<section class="section"><div class="container" style="max-width:640px"><h1>We could not find that Pre-Auction request</h1>'
        . '<p>Please use the button in your Pre-Auction email, or call us on ' . e(COMPANY_PHONE_LINES) . '.</p>'
        . '<a class="btn btn-brand" href="' . e(url('pre-auction.php')) . '#reserve">Make a Pre-Auction request</a></div></section>';
    require __DIR__ . '/includes/footer.php';
    exit;
}

$bn = $app['details']['bn'];
$vehicle = find_vehicle(null, (int) $bn['vehicle_id']);
$back = url('buy-now-request.php', ['t' => $bn['token']]);

// The letters, opened from the page: the commitment letter (to read before confirming) and, once paid, the Buyer's Code letter.
if (in_array(input('letter'), ['commitment', 'code', 'decline', 'review'], true)) {
    $which = input('letter');
    $codeReady = !empty($bn['paid_at']) && empty($bn['code_pending']) && !in_array($bn['review']['status'] ?? '', ['declined', 'refund'], true);
    if (($which === 'code' && !$codeReady) || ($which === 'review' && empty($bn['review'])) || ($which === 'decline' && ($bn['status'] ?? '') !== 'declined')) {
        redirect($back);
    }
    $isCode = $which === 'code';
    $pdf = match ($which) { 'code' => buynow_code_pdf($app, $vehicle, buynow_code($app)), 'decline' => buynow_decline_pdf($app, $vehicle), 'review' => buynow_review_pdf($app, $vehicle), default => buynow_letter_pdf($app, $vehicle) };
    $file = 'Momentum ' . ($which === 'decline' ? 'Pre-Auction Letter of Decline' : ($isCode ? 'Buyers Code' : 'Pre-Auction Commitment Letter')) . ' - ' . trim((string) preg_replace('~[^A-Za-z0-9 .\-]+~', '', (string) $bn['vehicle'])) . '.pdf';
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . $file . '"');
    header('X-Robots-Tag: noindex');
    echo $pdf;
    exit;
}

$confirmErrors = [];
if (is_post()) {
    require_csrf();
    $action = input('action');
    $stage = buynow_stage($app['details'])['key'];
    if ($action === 'change_vehicle' && in_array($stage, ['requested', 'countered', 'confirm', 'approved', 'invoiced', 'expired', 'declined', 'not_ready'], true)) {
        $new = find_vehicle(input('vehicle'));
        [$error] = $new ? buynow_change_vehicle((int) $app['id'], (int) $new['id'], true) : ['Please choose a vehicle.'];
        if ($error !== '') {
            flash('error', $error);
        } else {
            $app = buynow_get((int) $app['id']);
            mail_after_response(static fn() => mail_buynow_office($app, 'Pre-Auction: client changed vehicle',
                'changed their Pre-Auction request to this vehicle (same request, no new application). Approve, suggest or decline it for the new vehicle.'));
            flash('success', 'Done — your request is now for the ' . vehicle_title($new) . '. Any unpaid invoice for the old vehicle is cancelled. We approve it for this vehicle shortly and your commitment invoice follows.');
        }
        redirect($back);
    }
    if ($action === 'accept' && $stage === 'countered') {
        buynow_accept_counter($app);
        flash('success', 'Approved at ' . (int) $app['details']['bn']['office_percent'] . '%. One last step: confirm below that you are going ahead.');
        redirect($back . '#confirm');
    } elseif ($action === 'confirm' && ($stage === 'confirm' || ($stage === 'requested' && empty($app['details']['bn']['confirmed_at'])))) {
        [$confirmErrors, $gate] = buynow_gate_input($_POST);
        if (!$confirmErrors) {
            buynow_confirm($app, $gate);
            flash('success', $stage === 'requested'
                ? 'Thank you for confirming! You are at the front of the queue — once we approve, your commitment invoice comes straight to you.'
                : 'You are in! Your commitment invoice is being prepared and comes to you by email shortly. Pay within 3 days to lock the vehicle in your name.');
        }
    } elseif ($action === 'more_time' && $stage === 'invoiced') {
        followup_ask_time($app, (int) input('days', '2'), input('reason'));
        flash('success', 'Thank you — we have your request for more time and will confirm shortly.');
        redirect($back . '#invoice-help');
    } elseif ($action === 'cancel_invoice' && in_array($stage, ['invoiced', 'approved', 'expired'], true)) {
        followup_cancel($app, input('reason'));
        flash('success', 'Your invoice is cancelled — nothing is owed. You can still get a great deal at auction: register, view on a ' . viewing_day_name() . ' and bid.');
    } elseif ($action === 'not_ready' && in_array($stage, ['confirm', 'countered', 'requested'], true)) {
        buynow_not_ready($app, input('reason'));
        flash('success', 'Thank you for letting us know. You can still get a great deal at auction — register, view on a ' . viewing_day_name() . ' and bid.');
    } elseif ($action === 'pop' && in_array($stage, ['approved', 'invoiced'], true)) {
        $stored = finance_doc_store($_FILES['file'] ?? [], (int) $app['id'], 'payment');
        if (isset($stored['error'])) {
            flash('error', $stored['error']);
        } else {
            $app['details']['docs']['payment']['files'][] = $stored;
            $app['details']['docs']['payment']['status'] = 'pending';
            buynow_save($app);
            mail_after_response(static fn() => mail_buynow_office($app, 'Pre-Auction: proof of payment uploaded',
                'uploaded proof of payment for the commitment. Check the bank; once it has reflected, mark the invoice "Reservation paid" — the Buyer\'s Code letter then goes out by itself.'));
            flash('success', 'Thank you — we check it against our bank account and send your Buyer\'s Code as soon as it reflects.');
        }
    } elseif ($action === 'viewing' && !in_array($stage, ['declined', 'buying', 'refund'], true)) {
        [$handover, $handoverError] = handover_from_input($app['details']);
        if (($error = $handoverError ?? finance_viewing_error(input('date'), input('time'))) !== null) {
            flash('error', $error);
        } else {
            $app['details']['viewing'] = ['status' => 'requested', 'date' => input('date'), 'time' => input('time'),
                'mechanic' => input('mechanic') !== '' ? 1 : 0, 'at' => date('Y-m-d H:i:s')] + $handover;
            buynow_save($app);
            mail_after_response(static fn() => mail_buynow_office($app, 'Pre-Auction: ' . handover_noun($handover) . ' requested',
                'asked for a ' . handover_noun($handover) . ': ' . handover_where($handover) . (($hf = handover_fee_label($handover)) !== '' ? ' (' . $hf . ')' : '') . '.'));
            flash('success', 'Thank you — we confirm your new time, or offer you the nearest open slots.');
        }
    } elseif ($action === 'slot' && ($app['details']['viewing']['status'] ?? '') === 'offered') {
        $slot = $app['details']['viewing']['slots'][(int) input('slot')] ?? null;
        if ($slot) {
            buynow_viewing_answer($app, 'confirmed', [$slot], '', 'client');
            flash('success', 'Confirmed: ' . finance_viewing_label($slot[0], $slot[1]) . ' — ' . handover_where($app['details']['viewing'] ?? []) . '.');
        }
    } elseif ($action === 'review_refund' && $stage === 'topup') {
        if (trim(input('account_holder')) === '' || trim(input('account_number')) === '' || trim(input('bank')) === '') {
            flash('error', 'Please give the account holder, bank and account number so we can pay your money back.');
        } else {
            buynow_review_refund($app, ['bank' => input('bank'), 'holder' => input('account_holder'), 'number' => input('account_number'), 'branch' => input('branch')]);
            flash('success', 'Thank you. We refund the full ' . format_rand((float) $app['details']['bn']['review']['paid']) . ' with no admin charge, normally within '
                . auction_term_int('deposit_refund_days') . ' working days.');
        }
    } elseif ($action === 'buy' && $stage === 'paid') {
        $app['details']['bn']['buying_at'] = date('Y-m-d H:i:s');
        buynow_save($app);
        mail_after_response(static fn() => mail_buynow_office($app, 'Pre-Auction: going ahead', 'inspected the vehicle and is going ahead. Send the balance invoice.'));
        flash('success', buynow_figures($app['details']['bn'])['balance'] > 0
            ? 'Congratulations! Your balance invoice follows by email. Pay only into the account on that invoice.'
            : 'Congratulations! Your vehicle is paid in full — we will be in touch to arrange collection.');
    } elseif ($action === 'refund' && $stage === 'paid') {
        if (trim(input('account_holder')) === '' || trim(input('account_number')) === '' || trim(input('bank')) === '') {
            flash('error', 'Please give the account holder, bank and account number so we can pay your commitment back.');
        } else {
            $fig = buynow_figures($app['details']['bn']);
            $app['details']['bn']['refund_at'] = date('Y-m-d H:i:s');
            $app['details']['bn']['refund_id'] = has_column('refund_requests', 'enquiry_id') ? create_guest_refund($app, [
                'enquiry_id'     => (int) $app['id'],
                'invoice_id'     => (int) ($app['details']['bn']['invoice_id'] ?? 0),
                'reason'         => 'Pre-Auction commitment on the ' . $app['details']['bn']['vehicle'] . ' — not going ahead after the test drive.'
                    . (trim(input('reason')) !== '' ? ' ' . input('reason') : ''),
                'amount'         => max(0, $fig['commitment'] - $fig['fee']),
                'bank_name'      => input('bank'),
                'account_holder' => input('account_holder'),
                'account_number' => preg_replace('~\D~', '', input('account_number')),
                'branch_code'    => input('branch'),
            ]) : null;
            buynow_save($app);
            mail_after_response(static fn() => mail_buynow_office($app, 'Pre-Auction: refund requested', 'decided not to go ahead and asked for the commitment back. Their bank details are on the Pre-Auction request in the admin.'));
            flash('success', 'Thank you for letting us know. We process your refund to the account you gave, normally within ' . auction_term_int('deposit_refund_days') . ' working days.');
        }
    }
    if (!$confirmErrors) {
        redirect($back);
    }
}

$stage = buynow_stage($app['details']);
$f = buynow_figures($bn);
$view = $app['details']['viewing'] ?? [];
$pop = $app['details']['docs']['payment']['files'] ?? [];
$wa = whatsapp_url('Hi ' . SITE_NAME . ', I am following up on my Pre-Auction request for the ' . $bn['vehicle'] . '. Name: ' . $app['name'] . '. My link: ' . buynow_link($app));

$page_title = 'Your Pre-Auction request';
$page_robots = 'noindex, nofollow';
$active_nav = 'pre-auction';
require __DIR__ . '/includes/header.php';
?>
<section class="section">
    <div class="container bn-wrap">
        <span class="eyebrow"><i class="fa-solid fa-bolt"></i> Pre-Auction · no bidding war</span>
        <h1 class="mb-0">Your Pre-Auction request</h1>
        <p class="text-muted">For <strong><?= e((string) $app['name']) ?></strong> · requested <?= e(format_datetime((string) $bn['at'], 'j M Y')) ?></p>

        <ol class="bn-steps" aria-label="Pre-Auction in five steps">
            <?php foreach (['Request', 'Approval', 'Commitment', 'Buyer\'s Code & test drive', 'Your decision'] as $i => $label): $n = $i + 1; ?>
                <li class="<?= $stage['step'] > $n ? 'done' : ($stage['step'] === $n ? 'now' : '') ?>"><strong><?= $n ?></strong><span><?= e($label) ?></span></li>
            <?php endforeach; ?>
        </ol>

        <div class="bn-card">
            <div class="bn-veh">
                <h2 class="mb-0"><?= $vehicle ? '<a href="' . e(vehicle_url($vehicle)) . '">' . e(vehicle_title($vehicle)) . '</a>' : e((string) $bn['vehicle']) ?></h2>
                <p class="text-muted mb-0"><?= e($stage['client']) ?></p>
            </div>
            <div class="bn-figs">
                <div><small>Pre-Auction price</small><strong data-zar="<?= (int) round($f['price']) ?>"><?= e(format_rand($f['price'])) ?></strong></div>
                <div><small>Commitment (<?= $f['percent'] ?>%)</small><strong data-zar="<?= (int) round($f['commitment']) ?>"><?= e(format_rand($f['commitment'])) ?></strong></div>
                <div><small>Balance after your test drive</small><strong data-zar="<?= (int) round($f['balance']) ?>"><?= e(format_rand($f['balance'])) ?></strong></div>
            </div>
            <?= fx_selector_html((string) ($app['details']['viewing']['country'] ?? '')) ?>
            <p class="help mb-0"><i class="fa-solid fa-circle-info"></i> Your commitment is <strong>not an extra cost</strong> — it comes off the price. After your inspection and test drive you choose: pay the balance, or ask for it back.</p>
        </div>

        <?php if (in_array($stage['key'], ['requested', 'countered', 'confirm', 'approved', 'invoiced', 'expired', 'declined', 'not_ready'], true)) {
            $cvLots = buynow_lots(); $cvPrice = static fn(array $v): float => buynow_price($v); $cvToken = (string) $bn['token']; $cvCurrentId = (int) $bn['vehicle_id'];
            $cvNote = 'Your commitment percentage stays the same. Any unpaid invoice for the current vehicle is cancelled, and we approve your request for the new vehicle before your commitment invoice is sent.';
            require APP_ROOT . '/includes/change-vehicle-form.php';
        } ?>
        <?php if ($stage['key'] === 'countered'): ?>
            <form class="form-card mt-2" method="post"><?= csrf_field() ?><input type="hidden" name="action" value="accept"><input type="hidden" name="t" value="<?= e($bn['token']) ?>">
                <h2 class="form-section-title">We can approve <?= (int) $bn['office_percent'] ?>%</h2>
                <p>You asked for <?= (int) $bn['percent'] ?>%. We can approve a commitment of <strong><?= (int) $bn['office_percent'] ?>% (<?= e(format_rand($f['commitment'])) ?>)</strong>.
                   <?= !empty($bn['office_note']) ? e((string) $bn['office_note']) : '' ?></p>
                <button class="btn btn-brand btn-lg" type="submit"><i class="fa-solid fa-circle-check"></i> Accept <?= (int) $bn['office_percent'] ?>% and continue</button>
                <p class="help mt-1 mb-0">Prefer not to? Simply leave it — nothing is payable, and you can <a href="<?= e($wa) ?>" target="_blank" rel="noopener">WhatsApp us</a> to talk it through.</p>
            </form>
        <?php elseif ($stage['key'] === 'declined'): ?>
            <div class="flash flash-error mt-2">We are sorry — we are unable to approve this request. <?= e((string) ($bn['office_note'] ?? '')) ?> No commitment was charged.</div>
            <div class="bn-letters mt-2">
                <a class="bn-letter" href="<?= e(url('buy-now-request.php', ['t' => $bn['token'], 'letter' => 'decline'])) ?>" target="_blank" rel="noopener">
                    <i class="fa-solid fa-file-pdf"></i><span><strong>Our letter to you</strong><small>Why, and the other ways you can still buy</small></span><em>Open PDF</em></a>
            </div>
        <?php endif; ?>

        <?php $confirmNow = $stage['key'] === 'confirm' || ($stage['key'] === 'requested' && empty($bn['confirmed_at'])); ?>
        <?php if (!$confirmNow && !in_array($stage['key'], ['declined', 'not_ready'], true)): ?>
            <div class="bn-letters mt-2">
                <a class="bn-letter" href="<?= e(url('buy-now-request.php', ['t' => $bn['token'], 'letter' => 'commitment'])) ?>" target="_blank" rel="noopener">
                    <i class="fa-solid fa-file-pdf"></i><span><strong>Commitment letter</strong><small>Price, commitment and terms</small></span><em>Open PDF</em></a>
                <?php if (!empty($bn['paid_at']) && empty($bn['code_pending']) && !in_array($bn['review']['status'] ?? '', ['declined', 'refund'], true)): ?>
                    <a class="bn-letter is-code" href="<?= e(url('buy-now-request.php', ['t' => $bn['token'], 'letter' => 'code'])) ?>" target="_blank" rel="noopener">
                        <i class="fa-solid fa-key"></i><span><strong>Buyer's Code letter</strong><small>Your gate pass for the head-office viewing</small></span><em>Open PDF</em></a>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <?php if ($stage['key'] === 'requested' && !empty($bn['confirmed_at'])): ?>
            <p class="bn-done mt-2"><i class="fa-solid fa-circle-check"></i> <strong>You have confirmed</strong> — thank you. We review your request shortly; once approved, your commitment invoice comes straight to you.</p>
        <?php endif; ?>
        <?php if ($confirmNow):
            $others = vehicle_open_requests((int) $bn['vehicle_id'], (int) $app['id']);
            $ce = static fn(string $k): string => isset($confirmErrors[$k]) ? '<span class="error-text">' . e($confirmErrors[$k]) . '</span>' : ''; ?>
            <form class="form-card mt-2 bn-confirm" method="post" id="confirm" novalidate><?= csrf_field() ?><input type="hidden" name="action" value="confirm"><input type="hidden" name="t" value="<?= e($bn['token']) ?>">
                <a class="bn-letter" href="<?= e(url('buy-now-request.php', ['t' => $bn['token'], 'letter' => 'commitment'])) ?>" target="_blank" rel="noopener">
                    <i class="fa-solid fa-file-pdf"></i><span><strong>Your commitment letter</strong><small>Read it before you confirm — it sets out the price, your commitment and the terms</small></span>
                    <em>Open PDF</em></a>
                <?php if ($stage['key'] === 'requested'): ?>
                    <span class="bn-confirm-tag"><i class="fa-solid fa-hourglass-half"></i> Requested at <?= $f['percent'] ?>% — confirm to be approved first</span>
                    <h2 class="form-section-title">Lock it in at <?= e(format_rand($f['price'])) ?></h2>
                    <p class="bn-confirm-lead">Read your commitment letter (above, and in your email), then confirm below that you understand it and are going ahead. Buyers who confirm are approved first —
                       and once we approve, your commitment invoice of <strong><?= e(format_rand($f['commitment'])) ?></strong> comes straight to you.</p>
                <?php else: ?>
                    <span class="bn-confirm-tag"><i class="fa-solid fa-circle-check"></i> Approved at <?= $f['percent'] ?>%</span>
                    <h2 class="form-section-title">Lock it in at <?= e(format_rand($f['price'])) ?></h2>
                    <p class="bn-confirm-lead">You are one step from having this vehicle taken off the auction and held in your name — at the opening-bid price, with no bidding war.
                       Confirm you are going ahead and your commitment invoice of <strong><?= e(format_rand($f['commitment'])) ?></strong> comes straight to you.</p>
                <?php endif; ?>
                <?php if ($others > 0): ?>
                    <p class="bn-confirm-hot"><i class="fa-solid fa-fire"></i> <strong><?= $others ?> other buyer<?= $others === 1 ? ' has' : 's have' ?> asked about this vehicle.</strong> The first to pay their commitment gets it.</p>
                <?php else: ?>
                    <p class="bn-confirm-hot"><i class="fa-solid fa-hourglass-half"></i> Pre-Auction only holds while the vehicle has <strong>no bids</strong>. Once a bid lands, it goes to auction.</p>
                <?php endif; ?>

                <div class="bn-confirm-perks">
                    <div><i class="fa-solid fa-tags"></i><strong>Opening-bid price</strong><span>A bargain, fixed now</span></div>
                    <div><i class="fa-solid fa-lock"></i><strong>Yours alone</strong><span>Off the auction once paid</span></div>
                    <div><i class="fa-solid fa-car-side"></i><strong>Private viewing</strong><span>Head office, by appointment</span></div>
                    <div><i class="fa-solid fa-rotate-left"></i><strong>Not forced to buy</strong><span>Inspect first, then decide</span></div>
                </div>

                <div class="bn-confirm-why">
                    <h3><i class="fa-solid fa-shield-halved"></i> Why the commitment is required</h3>
                    <p>The Pre-Auction commitment is <strong>mandatory</strong> — it is what reserves the vehicle for you. Once it reflects, we issue your
                       <strong>Buyer's Code</strong>. That code is your gate pass: it tells our security team who you are, which vehicle you are coming for,
                       and where it stands in our yard, so your vehicle is ready and guarded when you arrive. <strong>No commitment, no code — no code, no entry.</strong></p>
                </div>

                <h3 class="bn-confirm-h">Your gate pass details</h3>
                <p class="help">Security uses these to check you in at our head office.</p>
                <div class="form-grid">
                    <div class="field<?= isset($confirmErrors['id_number']) ? ' field-error' : '' ?>"><label for="id_number">SA ID or passport number</label>
                        <input class="input" id="id_number" name="id_number" autocomplete="off" inputmode="text" value="<?= e(old('id_number')) ?>" required>
                        <span class="help">We keep only the last four digits — security matches them to your ID.</span><?= $ce('id_number') ?></div>
                    <div class="field<?= isset($confirmErrors['people']) ? ' field-error' : '' ?>"><label for="people">People coming, including you</label>
                        <select class="select" id="people" name="people"><?php for ($n = 1; $n <= 4; $n++): ?><option<?= (int) old('people', '1') === $n ? ' selected' : '' ?>><?= $n ?></option><?php endfor; ?></select><?= $ce('people') ?></div>
                    <div class="field"><label for="mechanic">Your mechanic's name <span class="help">(optional)</span></label>
                        <input class="input" id="mechanic" name="mechanic" maxlength="80" value="<?= e(old('mechanic')) ?>"></div>
                    <div class="field"><label for="car_reg">Registration of the car you arrive in <span class="help">(optional)</span></label>
                        <input class="input" id="car_reg" name="car_reg" maxlength="20" value="<?= e(old('car_reg')) ?>" style="text-transform:uppercase"></div>
                </div>
                <?php if (!empty($view['date'])): ?><p class="help mt-1"><i class="fa-regular fa-calendar"></i> Time you asked for: <strong><?= e(finance_viewing_label((string) $view['date'], (string) $view['time'])) ?></strong> — <strong>not booked yet</strong>. Once you have your Buyer's Code, we confirm it or agree a new time with you. Please don't come in before that.</p><?php endif; ?>

                <div class="bn-confirm-acks<?= isset($confirmErrors['ack']) ? ' field-error' : '' ?>">
                    <label><input type="checkbox" name="ack_mandatory" value="1"<?= old('ack_mandatory') ? ' checked' : '' ?>> <span>I understand the commitment of <strong><?= e(format_rand($f['commitment'])) ?></strong> is required to reserve the vehicle and receive my Buyer's Code — and that it comes off the price, it is not an extra cost.</span></label>
                    <label><input type="checkbox" name="ack_pay" value="1"<?= old('ack_pay') ? ' checked' : '' ?>> <span>I will pay within 3 days of receiving my invoice, only into the bank account on the invoice.</span></label>
                    <label><input type="checkbox" name="ack_code" value="1"<?= old('ack_code') ? ' checked' : '' ?>> <span>I will view by appointment with my Buyer's Code — at the head office or on delivery. No walk-ins.</span></label>
                    <?= $ce('ack') ?>
                </div>
                <button class="btn btn-brand btn-lg btn-block" type="submit"><i class="fa-solid fa-bolt"></i> <?= $stage['key'] === 'requested' ? 'Yes — I understand and I\'m going ahead' : 'Yes — I\'m going ahead. Send my invoice' ?></button>
                <p class="help mt-1 mb-0 text-center">After your test drive you still decide: pay the balance of <?= e(format_rand($f['balance'])) ?>, or ask for your commitment back<?= $f['fee'] > 0 ? ' (less ' . e(format_rand($f['fee'])) . ')' : '' ?>.</p>
            </form>
        <?php endif; ?>

        <?php if (in_array($stage['key'], ['confirm', 'countered', 'not_ready', 'declined'], true) || $confirmNow): ?>
            <?php $altOpen = in_array($stage['key'], ['not_ready', 'declined'], true); ?>
            <<?= $altOpen ? 'div' : 'details' ?> class="bn-alt mt-2"<?= $altOpen ? '' : ' id="not-ready"' ?>>
                <?php if (!$altOpen): ?><summary><i class="fa-solid fa-gavel"></i> Not ready to pay a commitment? Bid on it instead</summary><?php else: ?><h2 class="form-section-title"><i class="fa-solid fa-gavel"></i> Get your deal at auction</h2><?php endif; ?>
                <p><?= $stage['key'] === 'declined' ? 'You can still buy from our yard the auction way:' : 'No problem. Pre-Auction needs a commitment, but you can still buy from our yard the auction way:' ?></p>
                <ol class="bn-alt-steps">
                    <li><strong>Register as a bidder</strong> — your registration deposit is refundable and goes towards your purchase.</li>
                    <li><strong>View on a <?= e(viewing_day_name()) ?></strong> — previews at our auction warehouse<?php $pt = preview_times(); echo $pt ? ', ' . e($pt[0]) . '–' . e(end($pt)) : ''; ?>, <?= e(COMPANY_ADDRESS) ?>. Bring a trusted mechanic.</li>
                    <li><strong>Bid online</strong> — the highest bid when the auction closes wins. Lots with no bids go to live bidding.</li>
                </ol>
                <div class="bn-alt-btns">
                    <a class="btn btn-brand" href="<?= url('register.php') ?>"><i class="fa-solid fa-user-plus"></i> Register to bid</a>
                    <?php if ($vehicle): ?><a class="btn btn-outline" href="<?= e(vehicle_url($vehicle)) ?>">See this vehicle</a><?php endif; ?>
                    <a class="btn btn-outline" href="<?= url('auctions.php') ?>">Upcoming auctions</a>
                </div>
                <?php if (!$altOpen): ?>
                    <form method="post" class="bn-alt-close"><?= csrf_field() ?><input type="hidden" name="action" value="not_ready"><input type="hidden" name="t" value="<?= e($bn['token']) ?>">
                        <input class="input" name="reason" maxlength="300" placeholder="Anything we should know? (optional)">
                        <button class="btn btn-outline btn-sm" type="submit" data-confirm="Close your Pre-Auction request? The vehicle stays on sale.">Close my Pre-Auction request</button>
                    </form>
                <?php endif; ?>
            </<?= $altOpen ? 'div' : 'details' ?>>
        <?php endif; ?>

        <?php if ($stage['key'] === 'expired'): ?>
            <div class="flash flash-error mt-2">Your commitment invoice expired unpaid, so the vehicle is still on sale. Still want it?
                <a href="<?= e($wa) ?>" target="_blank" rel="noopener">WhatsApp us</a> and we renew your invoice if it is still available.</div>
        <?php endif; ?>

        <?php if (in_array($stage['key'], ['approved', 'invoiced'], true)): ?>
            <form class="form-card mt-2" method="post" enctype="multipart/form-data"><?= csrf_field() ?><input type="hidden" name="action" value="pop"><input type="hidden" name="t" value="<?= e($bn['token']) ?>">
                <h2 class="form-section-title"><i class="fa-solid fa-file-invoice-dollar"></i> Pay your commitment</h2>
                <p><?= $stage['key'] === 'invoiced' ? 'Your commitment invoice is in your email.' : 'Your commitment invoice is on its way by email.' ?>
                   Pay <strong><?= e(format_rand($f['commitment'])) ?></strong> only into the bank account on that invoice, then upload your proof of payment here.
                   Your Buyer's Code is sent as soon as it reflects.</p>
                <?php if ($pop): ?><p class="help"><i class="fa-solid fa-circle-check" style="color:var(--brand)"></i> Proof of payment received — we are checking it.</p><?php endif; ?>
                <div class="bn-upload"><input type="file" name="file" accept="image/jpeg,image/png,image/webp,application/pdf" required aria-label="Proof of payment">
                    <button class="btn btn-brand" type="submit"><i class="fa-solid fa-upload"></i> Upload proof of payment</button></div>
            </form>
        <?php endif; ?>
        <?php if ($stage['key'] === 'invoiced'): ?>
            <?= followup_client_box($app, url('buy-now-request.php', ['t' => $bn['token']]), '<input type="hidden" name="t" value="' . e($bn['token']) . '">') ?>
        <?php endif; ?>

        <?php if (!empty($bn['paid_at']) && ($vin = vehicle_vin((int) $bn['vehicle_id'])) !== ''): ?><p class="bn-done mt-2"><i class="fa-solid fa-barcode"></i> VIN: <strong><?= e($vin) ?></strong> <span class="help">— shared with you because the vehicle is reserved in your name. Check it against the vehicle on the day.</span></p><?php endif; ?>
        <?php if ($stage['key'] === 'topup'): $rv = $bn['review']; $rvFull = (int) $rv['percent'] >= 100;
            $rvInvoice = !empty($rv['topup_invoice_id']) ? find_invoice((int) $rv['topup_invoice_id']) : null; ?>
            <div class="form-card mt-2 bn-review" id="review">
                <h2 class="form-section-title"><i class="fa-solid fa-circle-info"></i> A higher commitment is needed on this vehicle</h2>
                <p>Your commitment of <strong><?= e(format_rand((float) $rv['paid'])) ?></strong> has reflected and is safe in your name. The vehicle is sold on behalf of
                    <strong><?= e((string) $rv['institution']) ?></strong>, which requires <?= $rvFull ? '<strong>full settlement</strong>' : 'a commitment of at least <strong>' . (int) $rv['percent'] . '%</strong>' ?>
                    before we can issue your Buyer's Code.<?= trim((string) $rv['note']) !== '' ? ' ' . e((string) $rv['note']) : '' ?></p>
                <div class="bn-review-figs">
                    <div><small>Paid</small><strong><?= e(format_rand((float) $rv['paid'])) ?></strong></div>
                    <div><small><?= $rvFull ? 'Full settlement' : 'Required (' . (int) $rv['percent'] . '%)' ?></small><strong><?= e(format_rand((float) $rv['required'])) ?></strong></div>
                    <div class="is-key"><small>Top-up to go ahead</small><strong><?= e(format_rand((float) $rv['topup'])) ?></strong></div>
                </div>
                <div class="bn-letters mt-1">
                    <a class="bn-letter" href="<?= e(url('buy-now-request.php', ['t' => $bn['token'], 'letter' => 'review'])) ?>" target="_blank" rel="noopener">
                        <i class="fa-solid fa-file-pdf"></i><span><strong>Our letter to you</strong><small>Your figures and your two choices</small></span><em>Open PDF</em></a>
                </div>
                <p class="mt-2"><strong>You decide — take the time you need:</strong></p>
                <div class="bn-decide">
                    <?php if ($rvInvoice): ?>
                        <a class="btn btn-brand btn-lg" href="<?= e(invoice_link($rvInvoice)) ?>"><i class="fa-solid fa-file-invoice"></i> Go ahead — view my top-up invoice</a>
                    <?php endif; ?>
                    <details><summary class="btn btn-outline">Not going ahead — refund everything</summary>
                        <form method="post" class="mt-1 form-grid"><?= csrf_field() ?><input type="hidden" name="action" value="review_refund"><input type="hidden" name="t" value="<?= e($bn['token']) ?>">
                            <p class="help field-full mb-0">Because we declined the commitment, you get the <strong>full <?= e(format_rand((float) $rv['paid'])) ?></strong> back — no admin charge — into an account in your own name, within <?= auction_term_int('deposit_refund_days') ?> working days.</p>
                            <div class="field"><label>Account holder</label><input class="input" name="account_holder" required value="<?= e((string) $app['name']) ?>"></div>
                            <div class="field"><label>Bank</label><select class="select" name="bank" required><?php foreach (BANK_OPTIONS as $bk): ?><option<?= ($app['details']['bank'] ?? '') === $bk ? ' selected' : '' ?>><?= e($bk) ?></option><?php endforeach; ?></select></div>
                            <div class="field"><label>Account number</label><input class="input" name="account_number" inputmode="numeric" required></div>
                            <div class="field"><label>Branch code</label><input class="input" name="branch" inputmode="numeric"></div>
                            <button class="btn btn-outline field-full" type="submit">Request my full refund</button>
                        </form></details>
                </div>
                <p class="help mt-1 mb-0">The top-up comes off the price — it is not an extra cost. Your Buyer's Code follows once it reflects. Pay only into the account on your official invoice.</p>
            </div>
        <?php endif; ?>
        <?php if ($stage['key'] === 'paid'): ?>
            <div class="form-card mt-2">
                <h2 class="form-section-title"><i class="fa-solid fa-key"></i> <?= !empty($bn['code_pending']) ? 'Payment received — your Buyer\'s Code follows shortly by email' : 'Your Buyer\'s Code is in your email' ?></h2>
                <p><strong>No Buyer's Code, no entry.</strong> Bring it with your ID and driver's licence to our head office. A trusted mechanic is welcome.
                   After your inspection and test drive, tell us your decision:</p>
                <div class="bn-decide">
                    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="buy"><input type="hidden" name="t" value="<?= e($bn['token']) ?>">
                        <button class="btn btn-brand btn-lg" type="submit" data-confirm="<?= $f['balance'] > 0 ? 'Go ahead and receive your balance invoice of ' . e(format_rand($f['balance'])) . '?' : 'Confirm you are buying it? It is already paid in full.' ?>"><i class="fa-solid fa-car-side"></i> <?= $f['balance'] > 0 ? 'I\'m buying it — send my balance invoice' : 'I\'m buying it — it is paid in full' ?></button></form>
                    <details><summary class="btn btn-outline">Not for me — refund my commitment</summary>
                        <form method="post" class="mt-1 form-grid"><?= csrf_field() ?><input type="hidden" name="action" value="refund"><input type="hidden" name="t" value="<?= e($bn['token']) ?>">
                            <p class="help field-full mb-0">Refunded <?= $f['fee'] > 0 ? 'less an admin charge of ' . e(format_rand($f['fee'])) : 'in full' ?>, into an account in your own name, within <?= auction_term_int('deposit_refund_days') ?> working days.</p>
                            <div class="field"><label>Account holder</label><input class="input" name="account_holder" required value="<?= e((string) $app['name']) ?>"></div>
                            <div class="field"><label>Bank</label><select class="select" name="bank" required><?php foreach (BANK_OPTIONS as $bk): ?><option<?= ($app['details']['bank'] ?? '') === $bk ? ' selected' : '' ?>><?= e($bk) ?></option><?php endforeach; ?></select></div>
                            <div class="field"><label>Account number</label><input class="input" name="account_number" inputmode="numeric" required></div>
                            <div class="field"><label>Branch code</label><input class="input" name="branch" inputmode="numeric"></div>
                            <div class="field field-full"><label>Anything you would like us to know? <span class="help">(optional)</span></label><input class="input" name="reason" maxlength="400"></div>
                            <button class="btn btn-outline field-full" type="submit">Request my refund</button>
                        </form></details>
                </div>
            </div>
        <?php elseif (in_array($stage['key'], ['buying', 'refund'], true)): ?>
            <?php $refundRow = !empty($bn['refund_id']) ? find_refund((int) $bn['refund_id']) : null; ?>
            <div class="bn-done mt-2"><i class="fa-solid fa-circle-check"></i> <?= e($stage['client']) ?>
                <?php if ($refundRow): ?><br><span class="help">Refund of <?= e(format_rand((float) $refundRow['amount'])) ?>: <strong><?= e(REFUND_STATUSES[$refundRow['status']] ?? $refundRow['status']) ?></strong><?= $refundRow['admin_note'] ? ' — ' . e($refundRow['admin_note']) : '' ?></span><?php endif; ?></div>
        <?php endif; ?>

        <?php if (!in_array($stage['key'], ['declined', 'buying', 'refund'], true)): ?>
            <div class="form-card mt-2" id="viewing">
                <h2 class="form-section-title"><i class="fa-solid fa-calendar-check"></i> Your test drive or delivery</h2>
                <?php if (($view['status'] ?? '') === 'confirmed'): ?>
                    <p class="bn-done mb-1"><i class="fa-solid fa-calendar-check"></i> Confirmed: <?= e(finance_viewing_label($view['date'], $view['time'])) ?> · <?= e(handover_where($view)) ?><?= ($hf = handover_fee_label($view)) !== '' ? ' · ' . e($hf) : '' ?></p>
                <?php elseif (($view['status'] ?? '') === 'offered'): ?>
                    <form method="post" class="stack" style="gap:.4rem"><?= csrf_field() ?><input type="hidden" name="action" value="slot"><input type="hidden" name="t" value="<?= e($bn['token']) ?>">
                        <p class="mb-0">The time you asked for is taken. Choose an open slot:</p>
                        <?php foreach ($view['slots'] as $i => [$d, $t]): ?><button class="btn btn-outline" name="slot" value="<?= $i ?>" type="submit"><?= e(finance_viewing_label($d, $t)) ?></button><?php endforeach; ?>
                    </form>
                <?php elseif (!empty($view['date'])): ?>
                    <div class="appt-pending"><strong><i class="fa-solid fa-hourglass-half"></i> Not booked yet — waiting for our approval.</strong>
                        You asked for <?= e(finance_viewing_label($view['date'], $view['time'])) ?><?= (int) ($view['mechanic'] ?? 0) ? ', with your mechanic' : '' ?> · <?= e(handover_where($view)) ?><?= ($hf = handover_fee_label($view)) !== '' ? ' · ' . e($hf) : '' ?>.
                        <br>Please <strong>do not come in</strong> until you receive our confirmation by email or WhatsApp — we confirm this time or offer you another.</div>
                <?php endif; ?>
                <p class="help">Test drive at our head office, <?= e(COMPANY_HEAD_OFFICE) ?>, by appointment — no walk-ins. Or we deliver it once your commitment is paid and you have your Buyer's Code (free in South Africa to your home, work or nearest police station), and you test drive it on delivery before you decide. SADC? Delivery or meet at the border. Choose below.
                   (The <?= e(viewing_day_name()) ?> previews at the auction warehouse are for auction bidders.)</p>
                <details><summary class="help" style="cursor:pointer">Change my time, or switch to delivery / meet at the border — no need to apply again</summary>
                    <form method="post" class="form-grid mt-1"><?= csrf_field() ?><input type="hidden" name="action" value="viewing"><input type="hidden" name="t" value="<?= e($bn['token']) ?>">
                        <?php $hv = $view; $hvHeavy = handover_heavy($app['details']); require APP_ROOT . '/includes/handover-fields.php'; ?>
                        <div class="field"><label>Date</label><input class="input" type="date" name="date" required min="<?= e(date('Y-m-d', strtotime('tomorrow'))) ?>" max="<?= e(date('Y-m-d', strtotime('+60 days'))) ?>"></div>
                        <div class="field"><label>Time</label><select class="select" name="time"><?php foreach (finance_viewing_times() as $t): ?><option value="<?= e($t) ?>"<?= $t === '09:30' ? ' selected' : '' ?>><?= e($t . '–' . date('H:i', strtotime($t) + VIEWING_SLOT_MINUTES * 60)) ?></option><?php endforeach; ?></select></div>
                        <label class="check field-full"><input type="checkbox" name="mechanic" value="1"<?= (int) ($view['mechanic'] ?? 0) ? ' checked' : '' ?>> <span>I will bring a trusted mechanic</span></label>
                        <p class="help field-full mb-0">This is your <strong>preferred</strong> time, not yet a booking — we confirm it or offer another slot, so please don't come in until you have our confirmation.</p>
                        <button class="btn btn-outline field-full" type="submit">Send my request</button>
                    </form></details>
            </div>
        <?php endif; ?>

        <div class="fq-wa mt-2"><div><strong>Questions, or waiting on us?</strong><span>WhatsApp us — your link is filled in for you.</span></div>
            <a class="btn btn-wa" href="<?= e($wa) ?>" target="_blank" rel="noopener"><i class="fa-brands fa-whatsapp"></i> WhatsApp us</a></div>
    </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
