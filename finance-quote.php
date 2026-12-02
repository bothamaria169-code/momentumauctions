<?php
/**
 * The client's in-house finance quotation: the figures for every term, the PDF, and where they
 * choose their monthly payment. Reached from the link in the quotation email (?t=…), and straight
 * after applying on the in-house finance page. Choosing a plan tells the finance office, who then
 * prepare and check the deposit invoice (Admin → Enquiries) before it is sent.
 */
require_once __DIR__ . '/config.php';

$application = finance_inhouse_find((string) input('t'));
if (!$application) {
    http_response_code(404);
    $page_title = 'Quotation not found';
    $page_robots = 'noindex, nofollow';
    require __DIR__ . '/includes/header.php';
    echo '<section class="section"><div class="container" style="max-width:640px"><h1>We could not find that quotation</h1>'
        . '<p>The link may be incomplete. Please use the button in your quotation email, or call us on ' . e(COMPANY_PHONE_LINES) . '.</p>'
        . '<a class="btn btn-brand" href="' . e(url('in-house-finance.php')) . '#apply">Get a new quotation</a></div></section>';
    require __DIR__ . '/includes/footer.php';
    exit;
}

$details = $application['details'];
$stored = $details['quote'];

if (input('letter') === 'decline' && !empty($details['declined_at'])) {   // the apologetic decline letter, opened from the page
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="Momentum In-House Finance - Letter of Decline.pdf"');
    header('X-Robots-Tag: noindex');
    echo finance_decline_pdf($application);
    exit;
}
if (input('letter') === 'deposit' && !empty($stored['counter'])) {   // the deposit letter (office suggested a higher deposit)
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="Momentum In-House Finance - Deposit Letter.pdf"');
    header('X-Robots-Tag: noindex');
    echo finance_counter_pdf($application);
    exit;
}
$vehicle = $stored['vehicle_id'] ? find_vehicle(null, (int) $stored['vehicle_id']) : null;
$q = finance_quotation_data($stored, $vehicle, (string) $application['name']);
$stillOpen = $vehicle && (int) ($vehicle['bid_count'] ?? 0) === 0 && !in_array((string) $vehicle['status'], ['sold', 'withdrawn'], true);

if (input('pdf') !== '') {
    $bytes = finance_quotation_pdf($q);
    header('Content-Type: application/pdf');
    header('Content-Disposition: ' . (input('download') !== '' ? 'attachment' : 'inline') . '; filename="' . finance_quotation_filename($q) . '"');
    header('Content-Length: ' . strlen($bytes));
    header('X-Robots-Tag: noindex');
    echo $bytes;
    exit;
}

$error = '';
$viewError = '';
$invoiced = finance_inhouse_invoice_sent($details);
$approved = !empty($details['approved_at']);
if (is_post()) {
    require_csrf();
    $action = input('action', 'choose');
    $back = url('finance-quote.php', ['t' => $stored['token']]);
    if ($action === 'doc' && !empty($details['choice'])) {
        [$saved, $docError] = finance_doc_upload($application, input('doc'), $_FILES['files'] ?? []);
        if ($saved > 0) {
            $label = FINANCE_DOCS[input('doc')][0];
            flash('success', 'Thank you — uploaded: ' . $label . ($saved > 1 ? ' (' . $saved . ' files)' : '') . '. '
                . (input('doc') === 'payment' ? 'We check it against our bank account and send your approval letter as soon as the deposit reflects.' : 'Our finance team will check it and let you know if anything is missing.'));
        } else {
            flash('error', $docError);
        }
        redirect($back . '#documents');
    }
    if ($action === 'change_vehicle' && !$approved) {
        $new = find_vehicle(input('vehicle'));
        $changeError = $new ? finance_change_vehicle($application, $new) : 'Please choose a vehicle.';
        if ($changeError !== '') {
            flash('error', $changeError);
            redirect($back . '#change-vehicle');
        }
        $office = (string) (mail_config()['finance'] ?: mail_config()['admin']);
        mail_after_response(static fn() => mail_custom($office, SITE_NAME . ' finance', 'Finance: client changed vehicle — ' . $application['name'],
            $application['name'] . ' changed their finance application to the ' . vehicle_title($new) . ' (same application, new quotation). They choose their term again; then prepare the deposit invoice as usual.',
            ['button_label' => 'Open finance applications', 'button_url' => absolute_url('admin/finance.php')]));
        flash('success', 'Done — here is your new quotation for the ' . vehicle_title($new) . '. Choose your monthly payment below. Any unpaid deposit invoice for the old vehicle is cancelled.');
        redirect($back);
    }
    if ($action === 'viewing' && $approved) {
        $date = input('date');
        $time = input('time');
        [$handover, $handoverError] = handover_from_input($details);
        if ($handoverError !== null) {
            $viewError = $handoverError;
        } elseif (($viewError = (string) finance_viewing_error($date, $time)) === '') {
            finance_viewing_request($application, $date, $time, input('note'), $handover);
            flash('success', 'Thank you — we have your request for ' . finance_viewing_label($date, $time) . ' (' . handover_where($handover) . '). It is not booked yet: please wait for our confirmation before you come.');
            redirect($back . '#viewing');
        }
    } elseif ($action === 'accept_slot' && $approved && ($details['viewing']['status'] ?? '') === 'offered') {
        $slot = $details['viewing']['slots'][(int) input('slot')] ?? null;
        if ($slot) {
            finance_viewing_answer($application, 'confirmed', [$slot], '', 'client');
            flash('success', 'Your viewing is confirmed for ' . finance_viewing_label($slot[0], $slot[1]) . '. We look forward to seeing you.');
            redirect($back . '#viewing');
        }
        $viewError = 'Please choose one of the slots.';
    } elseif ($action === 'more_time' && $invoiced && !$approved) {
        followup_ask_time($application, (int) input('days', '2'), input('reason'));
        flash('success', 'Thank you — we have your request for more time and will confirm shortly.');
        redirect(finance_inhouse_link($stored) . '#invoice-help');
    } elseif ($action === 'cancel_invoice' && $invoiced && !$approved) {
        followup_cancel($application, input('reason'));
        flash('success', 'Your deposit invoice is cancelled — nothing is owed. You are welcome to apply again, or register and bid at auction.');
        redirect(finance_inhouse_link($stored));
    } elseif ($action === 'choose' && !$invoiced) {
        $months = (int) input('months');
        if (!empty($details['declined_at'])) {
            $error = 'This application was not approved. Please call us on ' . COMPANY_PHONE_LINES . ' or apply again.';
        } elseif (!$stillOpen) {
            $error = 'This vehicle has taken a bid since your quotation, so it can no longer be financed. Please call us on ' . COMPANY_PHONE_LINES . ' and we will help you find another.';
        } elseif (input('confirm') === '') {
            $error = 'Please tick the box to confirm you can pay the ' . format_rand($q['deposit']) . ' deposit.';
        } elseif (!finance_inhouse_choose($application, $months)) {
            $error = 'Please choose one of the terms.';
        } else {
            $application = finance_inhouse_find((string) input('t'));
            mail_after_response(static function () use ($application, $vehicle): void {
                mail_finance_plan_chosen($application, $vehicle);
            });
            flash('success', 'Thank you — you chose ' . $months . ' months. Our finance team will confirm the vehicle and send your deposit invoice.');
            redirect($back);
        }
    }
}

$choice = $application['details']['choice'] ?? null;
$picked = (int) (input('months') ?: input('m') ?: ($choice['months'] ?? 0));
$stage = finance_inhouse_stage($application['details']);
$viewing = $application['details']['viewing'] ?? [];
if ($approved) {   // the vehicle is held for them once the deposit is in
    $stillOpen = true;
}
$rate = rtrim(rtrim(number_format($q['rate'], 2, '.', ''), '0'), '.');
$cents = static fn(float $v): string => 'R' . number_format($v, 2, '.', ' ');

$page_title = 'Your finance quotation ' . $q['number'];
$page_robots = 'noindex, nofollow';
$active_nav = 'finance';
require __DIR__ . '/includes/header.php';
?>
<style>
    .fq-wrap { max-width: 860px; }
    .fq-head { display: flex; justify-content: space-between; gap: 1rem; flex-wrap: wrap; align-items: flex-end; }
    .fq-sum { display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: .75rem; margin: 1.25rem 0; }
    .fq-sum div { background: #faf3e0; border: 1px solid #c9a24b; border-radius: 10px; padding: .8rem 1rem; }
    .fq-sum small { display: block; color: #5f6b64; }
    .fq-sum strong { font-size: 1.25rem; color: #14143b; }
    .fq-plans { display: grid; grid-template-columns: repeat(auto-fill, minmax(190px, 1fr)); gap: .75rem; }
    .fq-plan { position: relative; display: block; border: 2px solid var(--line, #d5ddd7); border-radius: 12px; padding: 1rem; cursor: pointer; background: #fff; }
    .fq-plan input { position: absolute; opacity: 0; }
    .fq-plan .m { font-weight: 700; }
    .fq-plan .pm { display: block; font-size: 1.35rem; font-weight: 800; color: #14143b; margin: .2rem 0; }
    .fq-plan .t { font-size: .85rem; color: #5f6b64; }
    .fq-plan:has(input:checked) { border-color: #14143b; background: #e8e8f2; box-shadow: 0 0 0 3px rgba(201,162,75,.35); }
    .fq-plan:has(input:focus-visible) { outline: 2px solid #c9a24b; outline-offset: 2px; }
    .fq-steps { display: grid; grid-template-columns: repeat(3, 1fr); gap: .5rem; margin: 1.25rem 0 .5rem; padding: 0; }
    .fq-steps li { list-style: none; padding: .7rem .8rem; border-radius: 10px; background: #f2f4f3; color: #5f6b64; font-size: .9rem; line-height: 1.3; }
    .fq-steps li strong { display: block; color: inherit; }
    .fq-steps li.done { background: #e6f4ea; color: #12125e; }
    .fq-steps li.now { background: #14143b; color: #fff; box-shadow: inset 0 -4px 0 #c9a24b; }
    .fq-slots { display: grid; gap: .5rem; }
    .fq-docs { display: grid; gap: .6rem; }
    .fq-doc { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: .5rem 1rem; align-items: center; min-width: 0; border: 1px solid var(--line, #d5ddd7); border-radius: 10px; padding: .8rem 1rem; background: #fff; }
    .fq-doc.pay { border: 2px solid #c9a24b; background: #fffaf0; }
    .fq-doc h3 { font-size: 1rem; margin: 0; }
    .fq-doc .help { margin: .1rem 0 0; }
    .fq-doc form { grid-column: 1 / -1; display: flex; gap: .5rem; flex-wrap: wrap; align-items: center; }
    .fq-doc input[type=file] { max-width: 100%; font-size: .85rem; }
    .fq-tag { font-size: .78rem; font-weight: 700; padding: .25rem .6rem; border-radius: 99px; background: #f2f4f3; color: #5f6b64; white-space: nowrap; }
    .fq-tag.pending { background: #fff3cd; color: #7a5a00; } .fq-tag.ok { background: #e6f4ea; color: #12125e; } .fq-tag.redo { background: #fdecee; color: #8f1022; }
    .fq-files { grid-column: 1 / -1; font-size: .85rem; display: flex; gap: .75rem; flex-wrap: wrap; }
    .fq-doc input[type=file] { padding: .55rem; border: 1px dashed #b9c6bd; border-radius: 8px; background: #f8f8fa; flex: 1 1 220px; min-height: 44px; }
    .fq-doc .btn-sm { min-height: 40px; }
    @media (max-width: 640px) {
        .fq-steps { gap: .35rem; }
        .fq-steps li { padding: .55rem .5rem; font-size: .8rem; text-align: center; }
        .fq-steps li span { display: none; }
        .fq-doc { grid-template-columns: minmax(0, 1fr); }
        .fq-doc input[type=file] { flex: none; width: 100%; box-sizing: border-box; }
        .fq-doc .fq-tag { justify-self: start; }
        .fq-doc form { flex-direction: column; align-items: stretch; }
        .fq-doc form .btn { width: 100%; justify-content: center; }
        .fq-plans { grid-template-columns: 1fr 1fr; }
        .fq-plan { padding: .75rem; }
        .fq-plan .pm { font-size: 1.15rem; }
        .fq-sum { grid-template-columns: 1fr 1fr; }
        .fq-head .row { width: 100%; }
        .fq-head .row .btn { flex: 1; justify-content: center; }
    }
    .fq-wa { display: flex; gap: .75rem 1rem; align-items: center; justify-content: space-between; flex-wrap: wrap; margin: 1rem 0; padding: .85rem 1rem; border-radius: 10px; background: #f2f4f3; }
    .fq-wa div { flex: 1 1 260px; }
    .fq-wa strong { display: block; }
    .fq-wa span { font-size: .9rem; color: #5f6b64; }
    .fq-wa.late { background: #fff7e0; border: 1px solid #c9a24b; }
    .btn-wa { background: #25d366; color: #fff; border-color: #25d366; white-space: nowrap; }
    .btn-wa:hover { background: #1ebe5a; color: #fff; }
    @media (max-width: 640px) { .fq-wa .btn-wa { width: 100%; justify-content: center; } }
    .fq-chosen { background: #e6f4ea; border-left: 4px solid var(--brand); padding: 1rem 1.2rem; border-radius: 8px; margin: 1rem 0; }
</style>

<section class="section">
    <div class="container fq-wrap">
        <div class="fq-head">
            <div>
                <span class="eyebrow"><i class="fa-solid fa-handshake"></i> In-house finance · no credit check</span>
                <h1 class="mb-0">Your finance quotation</h1>
                <p class="text-muted mb-0">Prepared for <strong><?= e($q['client']) ?></strong> · <?= e($q['date']) ?> · Ref. <?= e($q['number']) ?></p>
            </div>
            <div class="row" style="gap:.5rem">
                <a class="btn btn-outline" href="<?= e(url('finance-quote.php', ['t' => $stored['token'], 'pdf' => 1])) ?>" target="_blank" rel="noopener"><i class="fa-solid fa-file-pdf"></i> View PDF</a>
                <a class="btn btn-outline" href="<?= e(url('finance-quote.php', ['t' => $stored['token'], 'pdf' => 1, 'download' => 1])) ?>"><i class="fa-solid fa-download"></i> Download</a>
            </div>
        </div>

        <ol class="fq-steps" aria-label="Your finance in three steps">
            <?php foreach ([1 => ['Quotation', 'Choose your monthly payment'], 2 => ['Deposit', 'Pay your start-up deposit invoice'], 3 => ['Approval & viewing', 'Approval letter, then book your test drive']] as $n => [$h, $sub]): ?>
                <li class="<?= $stage['step'] > $n || ($n === 3 && $stage['key'] === 'viewing_confirmed') ? 'done' : ($stage['step'] === $n ? 'now' : '') ?>"><strong><?= $n ?>. <?= e($h) ?></strong><span><?= e($sub) ?></span></li>
            <?php endforeach; ?>
        </ol>

        <h2 class="mt-2 mb-0"><?php if ($vehicle): ?><a href="<?= e(vehicle_url($vehicle)) ?>"><?= e($q['vehicle']) ?></a><?php else: ?><?= e($q['vehicle']) ?><?php endif; ?></h2>
        <?php if ($q['description'] !== ''): ?><p class="text-muted"><?= e($q['description']) ?></p><?php endif; ?>

        <?php if (!$approved) {
            $cvLots = finance_inhouse_lots(); $cvPrice = static fn(array $v): float => finance_inhouse_price($v); $cvToken = (string) $stored['token']; $cvCurrentId = (int) ($stored['vehicle_id'] ?? 0);
            $cvNote = 'Your deposit of ' . format_rand((float) $stored['deposit']) . ' carries over (raised to the new vehicle\'s minimum if needed). You get a new quotation straight away and choose your monthly payment again.';
            require APP_ROOT . '/includes/change-vehicle-form.php';
        } ?>
        <div class="fq-sum">
            <div><small>Pre-Auction price</small><strong><?= e(format_rand($q['price'])) ?></strong></div>
            <div><small>Your deposit</small><strong><?= e(format_rand($q['deposit'])) ?></strong></div>
            <div><small>Amount financed</small><strong><?= e(format_rand($q['financed'])) ?></strong></div>
            <div><small>Interest rate</small><strong><?= e($rate) ?>%</strong><small>p.a., compounded monthly</small></div>
        </div>

        <?php if (!empty($application['details']['declined_at'])): ?>
            <div class="flash flash-error">We are sorry — we are not able to approve this finance application. <?= e((string) ($application['details']['decline_note'] ?? '')) ?>
                <a href="<?= e(url('finance-quote.php', ['t' => $stored['token'], 'letter' => 'decline'])) ?>" target="_blank" rel="noopener"><strong>Read our letter (PDF)</strong></a>.
                You are welcome to <a href="<?= e(url('in-house-finance.php')) ?>#apply">apply again</a> with a bigger deposit or on another vehicle, or
                <a href="<?= e(url('register.php')) ?>">register and bid</a> — previews every <?= e(viewing_day_name()) ?> at our auction warehouse.</div>
            <?php if ($fits = finance_budget_suggestions((float) $stored['deposit'], (int) ($stored['vehicle_id'] ?? 0), (float) $stored['price'])): ?>
                <div class="fin-fit"><strong>Vehicles your deposit of <?= e(format_rand((float) $stored['deposit'])) ?> can start on</strong> <span class="help">— only if you would like to look. Every application is subject to approval.</span>
                    <ul><?php foreach ($fits as $fv): ?><li><a href="<?= e(vehicle_url($fv)) ?>"><strong><?= e(vehicle_title($fv)) ?></strong></a> · <?= e(format_rand((float) $fv['finance_price'])) ?></li><?php endforeach; ?></ul></div>
            <?php endif; ?>
        <?php elseif (!empty($stored['counter']) && empty($details['choice'])): ?>
            <div class="flash flash-success"><strong>A deposit we can approve:</strong> we could not approve <?= e(format_rand((float) $stored['counter']['from'])) ?>,
                but we can approve this vehicle with a start-up deposit of <strong><?= e(format_rand($q['deposit'])) ?></strong>. Your figures below are updated — a bigger deposit also lowers your monthly payment.
                <?= !empty($stored['counter']['note']) ? e((string) $stored['counter']['note']) : '' ?>
                <a href="<?= e(url('finance-quote.php', ['t' => $stored['token'], 'letter' => 'deposit'])) ?>" target="_blank" rel="noopener"><strong>Read our letter (PDF)</strong></a>.</div>
        <?php endif; ?>

        <?php if (!$stillOpen): ?>
            <div class="flash flash-error">This vehicle has taken a bid (or been sold) since your quotation, so it can no longer be financed.
                Call us on <?= e(COMPANY_PHONE_LINES) ?> or <a href="<?= e(url('in-house-finance.php')) ?>#apply">get a quotation on another vehicle</a>.</div>
        <?php endif; ?>

        <?php $waiting = finance_inhouse_waiting($application['details']); $waUrl = finance_whatsapp_url($application); ?>
        <div class="fq-wa<?= $waiting && $waiting['late'] ? ' late' : '' ?>">
            <div>
                <?php if ($waiting && $waiting['late']): ?>
                    <strong>Still waiting for <?= e($waiting['what']) ?>?</strong>
                    <span>Sorry for the delay — we normally reply within one working day. Send us a WhatsApp and we will look into it straight away.</span>
                <?php elseif ($waiting): ?>
                    <strong>Next: we send <?= e($waiting['what']) ?>.</strong>
                    <span>We normally reply within one working day. Any questions, WhatsApp us — your details and progress link are filled in for you.</span>
                <?php else: ?>
                    <strong>Questions about your finance?</strong>
                    <span>WhatsApp us — your details and progress link are filled in for you.</span>
                <?php endif; ?>
            </div>
            <a class="btn btn-wa" href="<?= e($waUrl) ?>" target="_blank" rel="noopener"><i class="fa-brands fa-whatsapp"></i> <?= $waiting && $waiting['late'] ? 'Follow up on WhatsApp' : 'WhatsApp us' ?></a>
        </div>

        <?php if ($approved): ?>
            <div class="form-card mt-2" id="viewing">
                <h2 class="form-section-title"><i class="fa-solid fa-circle-check"></i> Approved — book your test drive or delivery</h2>
                <p>Congratulations! Your deposit is in and your finance is approved for <?= (int) ($choice['months'] ?? 0) ?> months at <?= e($cents((float) ($choice['monthly'] ?? 0))) ?> a month.
                   Your approval letter is in your email<?php if (!empty($application['details']['approval_number'])): ?> (ref. <?= e($application['details']['approval_number']) ?>)<?php endif; ?>.
                   Test drives for finance clients are at our head office, <?= e(COMPANY_HEAD_OFFICE) ?> — or choose delivery (free in South Africa to your home, work or nearest police station) or to meet at the border, and test drive it on delivery.</p>
                <?php if (($vin = vehicle_vin((int) $stored['vehicle_id'])) !== ''): ?><p class="bn-done mb-1"><i class="fa-solid fa-barcode"></i> VIN: <strong><?= e($vin) ?></strong> <span class="help">— shared with you as an approved finance client. Check it against the vehicle on the day.</span></p><?php endif; ?>
                <?php if ($viewError !== ''): ?><div class="flash flash-error mb-1"><?= e($viewError) ?></div><?php endif; ?>
                <?php if (($viewing['status'] ?? '') === 'confirmed'): ?>
                    <div class="fq-chosen"><strong><i class="fa-solid fa-calendar-check"></i> Your <?= e(handover_noun($viewing)) ?> is confirmed: <?= e(finance_viewing_label($viewing['date'], $viewing['time'])) ?>.</strong><br>
                        <?= e(handover_where($viewing)) ?><?= ($hf = handover_fee_label($viewing)) !== '' ? ' · ' . e($hf) : '' ?><br>
                        <?= ($viewing['how'] ?? 'viewing') === 'viewing' ? "Bring your ID, driver's licence and your six-digit Buyer's Code." : "Have your ID and your six-digit Buyer's Code ready at handover." ?>
                        Need to change the time, or switch between a test drive and delivery? Use the form below — no need to apply again.
                        <?php if (!empty($viewing['office_note'])): ?><br><em><?= e($viewing['office_note']) ?></em><?php endif; ?></div>
                <?php endif; ?>
                <?php if (($viewing['status'] ?? '') !== 'confirmed'): ?>
                    <?php if (($viewing['status'] ?? '') === 'requested'): ?>
                        <div class="appt-pending"><strong><i class="fa-solid fa-hourglass-half"></i> Not booked yet — waiting for our approval.</strong>
                            You asked for <?= e(finance_viewing_label($viewing['date'], $viewing['time'])) ?> · <?= e(handover_where($viewing)) ?><?= ($hf = handover_fee_label($viewing)) !== '' ? ' · ' . e($hf) : '' ?>.
                            <br>Please <strong>do not come in</strong> until you receive our confirmation — our finance team confirms this time or offers you another. You can change your request below.</div>
                    <?php elseif (($viewing['status'] ?? '') === 'offered'): ?>
                        <form method="post" class="mb-2">
                            <?= csrf_field() ?><input type="hidden" name="t" value="<?= e($stored['token']) ?>"><input type="hidden" name="action" value="accept_slot">
                            <p><strong>The time you asked for is not available — these slots are open:</strong></p>
                            <?php if (!empty($viewing['office_note'])): ?><p class="help"><?= e($viewing['office_note']) ?></p><?php endif; ?>
                            <div class="fq-slots">
                                <?php foreach ($viewing['slots'] as $i => [$d, $t]): ?>
                                    <label class="fq-plan"><input type="radio" name="slot" value="<?= $i ?>" required<?= $i === 0 ? ' checked' : '' ?>><span class="m"><?= e(finance_viewing_label($d, $t)) ?></span></label>
                                <?php endforeach; ?>
                            </div>
                            <button class="btn btn-brand mt-1" type="submit"><i class="fa-solid fa-calendar-check"></i> Accept this time</button>
                        </form>
                        <p class="help mb-0">None of these suit you? Suggest another time:</p>
                    <?php endif; ?>
                <?php endif; ?>
                <?php $vConfirmed = ($viewing['status'] ?? '') === 'confirmed'; ?>
                <details class="mt-1"<?= $vConfirmed && $viewError === '' ? '' : ' open' ?>><summary class="help" style="cursor:pointer"><?= $vConfirmed ? 'Change my time, or switch to delivery / meet at the border' : 'Your choice, date and time' ?></summary>
                    <form method="post">
                        <?= csrf_field() ?><input type="hidden" name="t" value="<?= e($stored['token']) ?>"><input type="hidden" name="action" value="viewing">
                        <div class="form-grid">
                            <?php $hv = $viewing; $hvHeavy = handover_heavy($application['details']); require APP_ROOT . '/includes/handover-fields.php'; ?>
                            <div class="field"><label for="v-date">Date</label><input class="input" type="date" id="v-date" name="date" required
                                min="<?= e(date('Y-m-d', strtotime('tomorrow'))) ?>" max="<?= e(date('Y-m-d', strtotime('+60 days'))) ?>" value="<?= e(input('date', (string) ($viewing['date'] ?? ''))) ?>"></div>
                            <div class="field"><label for="v-time">Time</label><select class="select" id="v-time" name="time" required>
                                <?php foreach (finance_viewing_times() as $t): ?><option value="<?= e($t) ?>"<?= input('time', (string) ($viewing['time'] ?? '09:30')) === $t ? ' selected' : '' ?>><?= e($t . '–' . date('H:i', strtotime($t) + VIEWING_SLOT_MINUTES * 60)) ?></option><?php endforeach; ?>
                            </select></div>
                            <div class="field field-full"><label for="v-note">Anything we should know? <span class="help">(optional)</span></label><input class="input" id="v-note" name="note" maxlength="300" placeholder="e.g. I will come with my mechanic"></div>
                        </div>
                        <button class="btn btn-brand mt-1" type="submit"><i class="fa-solid fa-calendar-plus"></i> <?= in_array($viewing['status'] ?? '', ['requested', 'confirmed'], true) ? 'Send my change' : 'Send my request' ?></button>
                        <p class="help mt-1 mb-0">Monday to Saturday, 1 hour 30 minute slots from 08:00 (last slot 14:00–15:30). This is your <strong>preferred</strong> time, not yet a booking — we confirm it (or offer the nearest open slot) by email, so please don't come in until you have our confirmation. Changing your choice does not affect your approval.</p>
                    </form>
                </details>
            </div>
        <?php elseif ($invoiced): ?>
            <div class="fq-chosen"><strong><i class="fa-solid fa-file-invoice"></i> Your deposit invoice has been sent: <?= (int) ($choice['months'] ?? 0) ?> months at <?= e($cents((float) ($choice['monthly'] ?? 0))) ?> a month.</strong><br>
                Pay the <?= e(format_rand($q['deposit'])) ?> deposit only into the bank account on that invoice, then <a href="#documents">upload your proof of payment below</a>. As soon as it reflects,
                we email your approval letter and you can book your viewing here.</div>
            <?php if (empty($application['details']['cancelled_at'])): ?><?= followup_client_box($application, finance_inhouse_link($stored), '<input type="hidden" name="t" value="' . e($stored['token']) . '">') ?><?php endif; ?>
        <?php endif; ?>
        <?php if (!empty($application['details']['cancelled_at'])): ?>
            <div class="flash flash-error mt-2">You cancelled your deposit invoice — nothing is owed. You are welcome to <a href="<?= e(url('in-house-finance.php')) ?>#apply">apply again</a>,
                or <a href="<?= e(url('register.php')) ?>">register and bid</a> — previews every <?= e(viewing_day_name()) ?> at our auction warehouse.</div>
        <?php endif; ?>

        <?php if (!$invoiced && $choice): ?>
            <div class="fq-chosen"><strong><i class="fa-solid fa-circle-check"></i> You chose <?= (int) $choice['months'] ?> months at <?= e($cents((float) $choice['monthly'])) ?> a month.</strong><br>
                Our finance team will confirm the vehicle and send your invoice for the <?= e(format_rand($q['deposit'])) ?> deposit. Please pay only into the bank account on that invoice.
                You can change your term below until then.</div>
        <?php endif; ?>

        <?php if ($choice): $docs = $application['details']['docs'] ?? []; $sum = finance_doc_summary($application['details']); ?>
            <div class="form-card mt-2" id="documents">
                <h2 class="form-section-title"><i class="fa-solid fa-folder-open"></i> Your documents <small class="help">(<?= $sum['received'] ?> of <?= $sum['total'] ?> uploaded)</small></h2>
                <p class="help">Upload a clear photo or PDF of each (up to 8 MB). Your documents are stored privately and only our finance team can open them.
                    <?= $invoiced || $approved ? '' : 'Your proof of payment can be uploaded once your deposit invoice has been sent.' ?></p>
                <div class="fq-docs">
                    <?php foreach (FINANCE_DOCS as $key => [$label, $hint, $max]):
                        if ($key === 'payment' && !$invoiced && !$approved) { continue; }
                        $doc = $docs[$key] ?? null; $st = $doc['status'] ?? ''; ?>
                        <div class="fq-doc<?= $key === 'payment' ? ' pay' : '' ?>">
                            <div><h3><?= e($label) ?></h3><p class="help"><?= e($key === 'payment' ? 'The bank\'s confirmation for your ' . format_rand($q['deposit']) . ' deposit — pay only into the account on your invoice' : $hint) ?></p></div>
                            <span class="fq-tag <?= e($st) ?>"><?= e(['pending' => 'Received · being checked', 'ok' => 'Accepted ✓', 'redo' => 'Please upload again'][$st] ?? 'Not uploaded') ?></span>
                            <?php if ($st === 'redo' && !empty($doc['note'])): ?><p class="help fq-files" style="color:#8f1022"><?= e($doc['note']) ?></p><?php endif; ?>
                            <?php if (!empty($doc['carried_from']) && $st !== 'redo'): ?><p class="help fq-files" style="color:#12125e"><i class="fa-solid fa-rotate"></i> From your earlier application — no need to upload again.</p><?php endif; ?>
                            <?php if (!empty($doc['files'])): ?><div class="fq-files"><?php foreach ($doc['files'] as $i => $f): ?>
                                <a href="<?= e(finance_doc_url($stored, $key, $i)) ?>" target="_blank" rel="noopener"><i class="fa-solid fa-paperclip"></i> <?= e($f['name'] ?: 'File ' . ($i + 1)) ?></a>
                            <?php endforeach; ?></div><?php endif; ?>
                            <?php if ($st !== 'ok'): ?>
                                <form method="post" enctype="multipart/form-data">
                                    <?= csrf_field() ?><input type="hidden" name="t" value="<?= e($stored['token']) ?>"><input type="hidden" name="action" value="doc"><input type="hidden" name="doc" value="<?= e($key) ?>">
                                    <input type="file" name="files[]" accept="image/jpeg,image/png,image/webp,application/pdf"<?= $max > 1 ? ' multiple' : '' ?> required aria-label="<?= e($label) ?>">
                                    <button class="btn btn-<?= $key === 'payment' ? 'brand' : 'outline' ?> btn-sm" type="submit"><i class="fa-solid fa-upload"></i> <?= $doc ? 'Upload again' : 'Upload' ?></button>
                                    <?php if ($max > 1): ?><span class="help">up to <?= (int) $max ?> files</span><?php endif; ?>
                                </form>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>

        <?php if (!$invoiced && empty($application['details']['declined_at']) && empty($application['details']['cancelled_at'])): ?>
        <form class="form-card mt-2" method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="t" value="<?= e($stored['token']) ?>">
            <h2 class="form-section-title"><?= $choice ? 'Change your monthly payment' : 'Choose your monthly payment' ?></h2>
            <?php if ($error !== ''): ?><div class="flash flash-error mb-1"><?= e($error) ?></div><?php endif; ?>
            <div class="fq-plans">
                <?php foreach ($q['plans'] as $p): ?>
                    <label class="fq-plan">
                        <input type="radio" name="months" value="<?= (int) $p['months'] ?>"<?= $picked === (int) $p['months'] ? ' checked' : '' ?> required>
                        <span class="m"><?= (int) $p['months'] ?> months</span>
                        <span class="pm"><?= e($cents($p['monthly'])) ?></span>
                        <span class="t">a month · total <?= e(format_rand($p['total'])) ?></span>
                    </label>
                <?php endforeach; ?>
            </div>
            <label class="check mt-2" style="display:flex;gap:.5rem;align-items:flex-start">
                <input type="checkbox" name="confirm" value="1" required<?= $choice ? ' checked' : '' ?>>
                <span>I confirm that I am able to pay the deposit of <strong><?= e(format_rand($q['deposit'])) ?></strong> to secure and activate my finance agreement for the <?= e($q['vehicle']) ?>.</span>
            </label>
            <button class="btn btn-brand btn-lg mt-2" type="submit"<?= $stillOpen ? '' : ' disabled' ?>><i class="fa-solid fa-circle-check"></i> Confirm my plan</button>
            <p class="help mt-1 mb-0">Nothing is payable yet. Once you confirm, we check the vehicle is still available and send your deposit invoice.
                Instalments are estimates at <?= e($rate) ?>% p.a., compounded monthly; they exclude licensing, delivery and any auction fees and are confirmed in writing before you sign.</p>
        </form>
        <?php endif; ?>

        <div class="panel mt-2">
            <div class="panel-head">What happens next</div>
            <div class="panel-body">
                <ol style="margin:0;padding-left:1.2rem;line-height:1.8">
                    <li><strong>Quotation:</strong> you choose your monthly payment.</li>
                    <li><strong>Deposit &amp; documents:</strong> we confirm the vehicle and email your deposit invoice (it comes off the price — it is not an extra cost). You upload your proof of payment and documents on this page.</li>
                    <li><strong>Approval &amp; viewing:</strong> once it reflects, we email your approval letter and you book your viewing and test drive at our head office, <?= e(COMPANY_HEAD_OFFICE) ?>, or delivery with a test drive on delivery. We confirm it or offer you open slots.</li>
                    <li>Bring your ID, licence and Buyer's Code, inspect the vehicle, sign your agreement and drive away.</li>
                </ol>
                <p class="help mt-1 mb-0">Questions? Call <a href="tel:<?= e(COMPANY_PHONE_INTL) ?>"><?= e(COMPANY_PHONE_LINES) ?></a> or
                    <a href="<?= e($waUrl) ?>" target="_blank" rel="noopener">WhatsApp us</a>.
                    We never ask for payment without an official invoice.</p>
            </div>
        </div>
        <?php $others = array_values(array_filter(client_applications((string) $application['email']), static fn($a) => $a['link'] !== finance_inhouse_link($stored)));
        if ($others): ?>
            <div class="mt-2">
                <h2 class="form-section-title" style="font-size:1.1rem"><i class="fa-solid fa-layer-group"></i> Your other applications</h2>
                <div class="my-apps">
                    <?php foreach ($others as $ap): ?>
                        <a class="my-app<?= $ap['open'] ? '' : ' is-closed' ?>" href="<?= e($ap['link']) ?>"><i class="fa-solid <?= e($ap['icon']) ?>"></i>
                            <span><small><?= e($ap['kind']) ?> · <?= e(format_datetime($ap['date'], 'j M Y')) ?></small><strong><?= e($ap['vehicle']) ?></strong><em><?= e($ap['text']) ?></em></span>
                            <span class="btn btn-outline btn-sm">Open</span></a>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>
    </div>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
