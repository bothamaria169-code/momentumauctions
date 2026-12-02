<?php
/**
 * Security gate check at head office (Pre-Auction and in-house finance viewings). The guard opens the secret link from
 * Admin → Finance & Pre-Auction on the gate phone, types the visitor's Buyer's Code, and sees who it is,
 * the last four digits of their ID, which vehicle they are coming for, its yard section, the
 * appointment and how many people may enter. "Arrived" logs them in and tells the office.
 * No valid code, no entry — walk-ins are pointed to registration and the auction-ground previews.
 */
require_once __DIR__ . '/config.php';

$key = (string) input('k');
if ($key === '' || !hash_equals(gate_key(), $key)) {
    http_response_code(403);
    exit('<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1"><title>Gate check</title>'
        . '<p style="font:18px system-ui;padding:24px">This gate link is not valid. Ask the office for the current gate check link.</p>');
}
header('X-Robots-Tag: noindex, nofollow');
$self = url('gate.php', ['k' => $key]);
$code = preg_replace('~\D~', '', (string) input('code'));
// A Buyer's Code belongs to a Pre-Auction buyer (paid commitment) or an approved in-house finance client.
$app = $code !== '' ? buynow_gate_lookup($code) : null;
$isFinance = false;
if (!$app && $code !== '' && ($app = finance_gate_lookup($code))) {
    $isFinance = true;
}
// The visit details, the same for both: who, which vehicle, where it stands, when, how many.
$visit = $isFinance ? $app['details'] : ($app['details']['bn'] ?? []);

if (is_post() && input('action') === 'arrived' && $app && empty($visit['arrived_at'])) {
    require_csrf();
    if ($isFinance) {
        $app['details']['arrived_at'] = date('Y-m-d H:i:s');
        finance_inhouse_save((int) $app['id'], $app['details']);
        mail_after_response(static fn() => followup_office_mail($app, 'Finance: client arrived at head office', 'has arrived at the head office gate for their viewing.'));
    } else {
        $app['details']['bn']['arrived_at'] = date('Y-m-d H:i:s');
        buynow_save($app);
        mail_after_response(static fn() => mail_buynow_office($app, 'Pre-Auction: buyer arrived at head office',
            'has arrived at the head office gate for their viewing of the ' . $app['details']['bn']['vehicle'] . '.'));
    }
    redirect($self . '&code=' . $code . '&in=1');
}

$today = date('Y-m-d');
$expected = array_merge(buynow_expected($today), finance_expected($today));
usort($expected, static fn($a, $b) => strcmp((string) ($a['details']['viewing']['time'] ?? ''), (string) ($b['details']['viewing']['time'] ?? '')));
$bn = $visit;
$view = $app['details']['viewing'] ?? [];
$gate = $bn['gate'] ?? [];
$vehicleId = $isFinance ? (int) ($app['details']['quote']['vehicle_id'] ?? 0) : (int) ($bn['vehicle_id'] ?? 0);
$vehicle = $app ? find_vehicle(null, $vehicleId) : null;
$bn['vehicle'] = $bn['vehicle'] ?? ($app['details']['quote']['vehicle'] ?? '');
$isBooked = $app && ($view['status'] ?? '') === 'confirmed';
$isToday = $isBooked && ($view['date'] ?? '') === $today;
$gone = $app && (!empty($bn['refund_at']) || !empty($bn['sold_at']) || !empty($bn['cancelled_at']));
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow">
<title>Gate check · <?= e(SITE_NAME) ?></title>
<style>
    :root { --deep: #05053a; --green: #0d1270; --gold: #c9a24b; --red: #b3261e; --amber: #8a6100; --soft: #f2f4f3; }
    * { box-sizing: border-box; }
    body { margin: 0; font: 16px/1.45 system-ui, -apple-system, "Segoe UI", sans-serif; background: var(--soft); color: #171720; }
    header { background: var(--deep); color: #fff; padding: 14px 16px; border-bottom: 4px solid var(--gold); display: flex; justify-content: space-between; align-items: center; }
    header strong { font-size: 1.05rem; } header span { opacity: .75; font-size: .85rem; }
    main { max-width: 560px; margin: 0 auto; padding: 16px; }
    form.check { display: flex; gap: 8px; }
    form.check input { flex: 1; font-size: 1.8rem; letter-spacing: .35em; text-align: center; padding: 12px; border: 2px solid #c5cdc8; border-radius: 10px; min-width: 0; }
    button, .btn { font: inherit; font-weight: 800; border: 0; border-radius: 10px; padding: 12px 18px; background: var(--green); color: #fff; cursor: pointer; text-decoration: none; display: inline-block; }
    .verdict { margin: 16px 0 12px; border-radius: 12px; padding: 16px; color: #fff; }
    .verdict b { display: block; font-size: 1.6rem; letter-spacing: .02em; }
    .ok { background: var(--green); } .warn { background: var(--amber); } .no { background: var(--red); }
    .card { background: #fff; border-radius: 12px; padding: 14px 16px; box-shadow: 0 1px 3px rgba(0,0,0,.08); }
    .row { display: flex; justify-content: space-between; gap: 12px; padding: 9px 0; border-bottom: 1px solid #e3e8e5; }
    .row:last-child { border-bottom: 0; } .row span { color: #5f6b64; } .row strong { text-align: right; }
    .section { background: #fbf7ec; border: 2px dashed var(--gold); border-radius: 12px; padding: 12px 16px; margin: 12px 0; text-align: center; }
    .section span { display: block; font-size: .8rem; text-transform: uppercase; letter-spacing: .08em; color: #6b5a2a; font-weight: 800; }
    .section strong { font-size: 1.5rem; color: var(--deep); }
    h2 { font-size: 1rem; text-transform: uppercase; letter-spacing: .05em; margin: 22px 0 8px; color: var(--deep); }
    .list .item { display: flex; justify-content: space-between; gap: 10px; background: #fff; border-radius: 10px; padding: 10px 14px; margin-bottom: 6px; color: inherit; text-decoration: none; }
    .muted { color: #5f6b64; font-size: .9rem; }
    .done { color: var(--green); font-weight: 800; }
</style>
</head>
<body>
<header><div><strong><?= e(SITE_NAME) ?> · Gate check</strong><br><span>Head office — Pre-Auction and finance viewings</span></div><span><?= e(date('D j M')) ?></span></header>
<main>
    <form class="check" method="get" action="<?= e(url('gate.php')) ?>">
        <input type="hidden" name="k" value="<?= e($key) ?>">
        <input name="code" inputmode="numeric" pattern="[0-9 ]*" maxlength="9" placeholder="Buyer's Code" value="<?= e($code) ?>" autofocus autocomplete="off" aria-label="Buyer's Code">
        <button type="submit">Check</button>
    </form>

    <?php if ($code !== '' && (!$app || $gone)): ?>
        <div class="verdict no"><b>NO ENTRY</b><?= $gone ? 'This Buyer\'s Code is no longer active (the deal is closed).' : 'This is not a valid Buyer\'s Code.' ?></div>
        <div class="card"><p style="margin:0">Head-office viewings (Pre-Auction and finance) are <strong>by appointment only, with a Buyer's Code</strong>. No walk-ins.</p>
            <p class="muted" style="margin:.6rem 0 0">Visitors without a code: they can register to bid on our website and view on a <?= e(viewing_day_name()) ?> at the auction warehouse, <?= e(COMPANY_ADDRESS) ?>.
                Questions: <a href="tel:<?= e(COMPANY_PHONE_INTL) ?>"><?= e(COMPANY_PHONE) ?></a>.</p></div>
    <?php elseif ($app): ?>
        <?php if (!empty($bn['arrived_at'])): ?>
            <div class="verdict ok"><b>CHECKED IN</b>Arrived <?= e(format_datetime($bn['arrived_at'], 'D j M H:i')) ?>.</div>
        <?php elseif ($isToday): ?>
            <div class="verdict ok"><b>VALID — LET IN</b>Check their ID first. Appointment today<?= !empty($view['time']) ? ' at ' . e((string) $view['time']) : '' ?>.</div>
        <?php elseif (!$isBooked): ?>
            <div class="verdict warn"><b>VALID CODE — NOT BOOKED</b>The office has not approved a test drive time<?= !empty($view['date']) ? ' (they asked for ' . e(finance_viewing_label((string) $view['date'], (string) $view['time'])) . ')' : '' ?>. Phone the office before letting them in.</div>
        <?php else: ?>
            <div class="verdict warn"><b>VALID CODE — NOT TODAY</b><?= !empty($view['date']) ? 'Their appointment is ' . e(finance_viewing_label((string) $view['date'], (string) $view['time'])) . '.' : 'No appointment confirmed yet.' ?> Phone the office before letting them in.</div>
        <?php endif; ?>

        <div class="section"><span>Vehicle is in</span><strong><?= !empty($bn['section']) ? e((string) $bn['section']) : 'Ask the office' ?></strong></div>

        <div class="card">
            <div class="row"><span>Name</span><strong><?= e((string) $app['name']) ?><br><span class="muted"><?= $isFinance ? 'In-house finance client' : 'Pre-Auction buyer' ?></span></strong></div>
            <div class="row"><span>ID ends in</span><strong><?= !empty($gate['id_last4']) ? '•••• ' . e((string) $gate['id_last4']) : 'Not given — check their ID' ?></strong></div>
            <div class="row"><span>Phone</span><strong><a href="tel:<?= e((string) $app['phone']) ?>"><?= e((string) $app['phone']) ?></a></strong></div>
            <div class="row"><span>Coming for</span><strong><?= e($vehicle ? vehicle_title($vehicle) : (string) $bn['vehicle']) ?><?= !empty($vehicle['stock_code']) ? '<br><span class="muted">Stock ' . e($vehicle['stock_code']) . '</span>' : '' ?><?= !empty($vehicle['colour']) ? ' <span class="muted">· ' . e(nice_label((string) $vehicle['colour'])) . '</span>' : '' ?></strong></div>
            <div class="row"><span>Appointment</span><strong><?= $isBooked ? e(finance_viewing_label((string) $view['date'], (string) $view['time'])) : 'Not booked' . (!empty($view['date']) ? '<br><span class="muted">asked for ' . e(finance_viewing_label((string) $view['date'], (string) $view['time'])) . '</span>' : '') ?></strong></div>
            <div class="row"><span>People allowed</span><strong><?= (int) ($gate['people'] ?? 1) ?><?= !empty($gate['mechanic']) ? '<br><span class="muted">incl. mechanic ' . e((string) $gate['mechanic']) . '</span>' : '' ?></strong></div>
            <?php if (!empty($gate['car_reg'])): ?><div class="row"><span>Arriving in</span><strong><?= e((string) $gate['car_reg']) ?></strong></div><?php endif; ?>
        </div>
        <?php if (empty($bn['arrived_at'])): ?>
            <form method="post" action="<?= e($self . '&code=' . $code) ?>" style="margin-top:12px"><?= csrf_field() ?><input type="hidden" name="action" value="arrived">
                <button type="submit" style="width:100%">Checked their ID — mark arrived</button></form>
        <?php endif; ?>
    <?php endif; ?>

    <h2>Expected today (<?= count($expected) ?>)</h2>
    <p class="muted" style="margin-top:-4px">Always type the code the visitor gives you — never let someone in from this list alone.</p>
    <?php if (!$expected): ?><p class="muted">No Pre-Auction visitors booked for today.</p><?php else: ?>
        <div class="list"><?php foreach ($expected as $x): $xb = $x['details']['bn'] ?? ($x['details'] + ['vehicle' => $x['details']['quote']['vehicle'] ?? '']); ?>
            <div class="item"><span><strong><?= e((string) ($x['details']['viewing']['time'] ?? '')) ?></strong> · <?= e((string) $x['name']) ?><br><span class="muted"><?= e((string) $xb['vehicle']) ?><?= !empty($xb['section']) ? ' · ' . e((string) $xb['section']) : '' ?></span></span>
                <span class="<?= !empty($xb['arrived_at']) ? 'done' : 'muted' ?>"><?= !empty($xb['arrived_at']) ? 'In ' . e(date('H:i', strtotime((string) $xb['arrived_at']))) : 'Expected' ?></span></div>
        <?php endforeach; ?></div>
    <?php endif; ?>
</main>
</body>
</html>
