<?php
/**
 * Admin → Sales & money → Codes & test drives. See includes/appointments.php.
 *  - Buyer's Code outbox: check, then send by email (or WhatsApp) — nothing goes out by itself.
 *  - Test drives: approve the client's time, or offer open slots, or confirm a time agreed by phone.
 */
require_once dirname(__DIR__) . '/config.php';
require_admin();

$preview = null;
$previewRow = null;

if (is_post()) {
    require_csrf();
    $action = input('action');
    $kind = in_array(input('kind'), ['finance', 'buynow', 'invoice'], true) ? input('kind') : '';
    $id = (int) input('id');

    // ── Pre-Auction: decline a paid commitment (includes/buynow-review.php) ──
    if ($action === 'inst_save') {
        buynow_institutions_save((array) ($_POST['inst_name'] ?? []), (array) ($_POST['inst_pct'] ?? []));
        flash('success', 'Institution percentages saved.');
        redirect(url('admin/appointments.php') . '#institutions');
    }
    if (in_array($action, ['bn_decline_preview', 'bn_decline_send'], true) && ($app = buynow_get($id))) {
        $inst = trim(input('institution_other')) !== '' ? trim(input('institution_other')) : trim(input('institution'));
        $pct = (int) input('required_percent');
        $paidPct = buynow_figures($app['details']['bn'])['percent'];
        if ($inst === '' || $pct <= $paidPct || $pct > 100) {
            flash('error', 'Choose the institution and a required percentage above the ' . $paidPct . '% already paid (up to 100% for full settlement).');
            redirect(url('admin/appointments.php') . '#outbox');
        }
        if ($action === 'bn_decline_preview') {
            $declineReview = buynow_review_build($app, $inst, $pct, input('note'));
            $declineApp = $app;
            try {
                $preview = mail_preview(static fn() => mail_buynow_review_declined($app, find_vehicle(null, (int) $app['details']['bn']['vehicle_id']), $declineReview));
            } catch (Throwable $e) {
                error_log('Commitment declined preview: ' . $e->getMessage());
                $preview = null;
            }
            if (!$preview) {
                flash('error', 'The letter could not be built — the Pre-Auction emails may be switched off under Email.');
                redirect(url('admin/appointments.php') . '#outbox');
            }
        } else {
            $sent = buynow_review_decline($app, $inst, $pct, input('note'), (int) (current_user()['id'] ?? 0) ?: null);
            flash($sent ? 'success' : 'error', $sent
                ? 'Commitment declined letter sent to ' . $app['email'] . ' with the top-up invoice. Their Buyer\'s Code follows once the top-up is paid (or they ask for a full refund).'
                : 'Saved and the top-up invoice is ready, but the email did not go out — WhatsApp them their Pre-Auction link so they can choose.');
            redirect(url('admin/appointments.php') . '#outbox');
        }
    }

    // ── Delivery / border: the office sets this client's actual price (Momentum's own logistics) ──
    if ($action === 'fee_set' && ($app = appt_load($kind, $id)) && in_array($app['details']['viewing']['how'] ?? '', ['delivery', 'border'], true)) {
        $amount = round((float) str_replace([' ', ',', 'R', 'r'], ['', '.', '', ''], input('fee')));
        $app['details']['viewing']['fee'] = max(0, $amount);
        $app['details']['viewing']['fee_confirmed'] = 1;
        appt_save($kind, $app);
        flash('success', 'Delivery price for ' . $app['name'] . ' set to ' . ($amount > 0 ? format_rand($amount) : 'free') . ' — their page and invoice now show it.');
        redirect(url('admin/appointments.php') . '#drives');
    }

    if ($action === 'capacity_save') {
        set_setting('test_drive_capacity', (string) max(1, min(50, (int) input('capacity'))));
        flash('success', 'Each test-drive slot now takes up to ' . appt_capacity() . ' clients.');
        redirect(url('admin/appointments.php') . '#drives');
    }

    if ($action === 'outbox_toggle') {
        set_setting('code_outbox', code_outbox_on() ? '0' : '1');
        flash('success', code_outbox_on() ? 'Outbox on: Buyer\'s Codes wait here for you to send.' : 'Outbox off: Buyer\'s Codes are emailed as soon as a payment is marked paid.');
        redirect(url('admin/appointments.php'));
    }

    if (in_array($action, ['code_send', 'code_preview', 'code_handed'], true)) {
        $row = null;
        foreach (code_outbox() as $r) {
            if ($r['kind'] === $kind && $r['id'] === $id) {
                $row = $r;
            }
        }
        if (!$row) {
            flash('error', 'That Buyer\'s Code is no longer waiting — it may already have been sent.');
        } elseif ($action === 'code_preview') {
            try {
                $preview = mail_preview(static fn() => code_outbox_mail($row));
            } catch (Throwable $e) {
                error_log('Buyer\'s Code preview: ' . $e->getMessage());
                $preview = null;
            }
            $previewRow = $row;
            if (!$preview) {
                flash('error', 'This email could not be built — it may be switched off under Email. You can still send the code by WhatsApp.');
            }
        } elseif ($action === 'code_handed') {
            code_outbox_done($row, 'whatsapp');
            flash('success', 'Marked as sent by WhatsApp for ' . $row['name'] . '.');
        } else {
            try {
                $sent = code_outbox_mail($row);
            } catch (Throwable $e) {
                error_log('Buyer\'s Code send: ' . $e->getMessage());
                $sent = false;
            }
            if ($sent) {
                code_outbox_done($row, 'email');
                flash('success', 'Buyer\'s Code emailed to ' . $row['email'] . '.');
            } else {
                flash('error', 'The email did not go out' . (function_exists('mail_last_error') && mail_last_error() ? ' (' . mail_last_error() . ')' : '')
                    . '. Use "WhatsApp it", then "Sent by WhatsApp".');
            }
        }
        if (!$preview) {
            redirect(url('admin/appointments.php') . '#outbox');
        }
    }

    if (in_array($action, ['drive_ok', 'drive_offer', 'drive_set'], true) && in_array($kind, ['finance', 'buynow'], true) && ($app = appt_load($kind, $id))) {
        $answer = static function (string $status, array $slots, string $note) use ($kind, $app): void {
            $kind === 'finance' ? finance_viewing_answer($app, $status, $slots, $note) : buynow_viewing_answer($app, $status, $slots, $note);
        };
        $parse = static function ($raw): ?array {
            $ts = strtotime(str_replace('T', ' ', (string) $raw));
            return $ts && $ts > time() ? [date('Y-m-d', $ts), date('H:i', $ts)] : null;
        };
        $note = trim(input('note'));
        // No shortcuts: a head-office slot is 1h30 and cannot overlap another booking.
        $isHeadOffice = ($app['details']['viewing']['how'] ?? 'viewing') === 'viewing';
        $busy = static fn(array $s): string => $isHeadOffice ? appt_clash(appt_taken(appt_test_drives(), (int) $app['id']), $s[0], $s[1]) : '';
        $want = $action === 'drive_ok' ? [(string) ($app['details']['viewing']['date'] ?? ''), (string) ($app['details']['viewing']['time'] ?? '')]
            : ($action === 'drive_set' ? $parse(input('slot_set')) : null);
        if ($want && $want[0] !== '' && ($who = $busy($want)) !== '') {
            flash('error', finance_viewing_label($want[0], $want[1]) . ' is ' . $who . '. Offer them an open slot instead.');
            redirect(url('admin/appointments.php') . '#drives');
        }
        if ($action === 'drive_ok' && !empty($app['details']['viewing']['date'])) {
            $answer('confirmed', [], $note);
            flash('success', 'Test drive confirmed for ' . finance_viewing_label($app['details']['viewing']['date'], $app['details']['viewing']['time']) . '. ' . $app['name'] . ' has been emailed.');
        } elseif ($action === 'drive_set' && ($slot = $parse(input('slot_set')))) {
            $answer('confirmed', [$slot], $note);
            flash('success', 'Booked for ' . finance_viewing_label($slot[0], $slot[1]) . '. ' . $app['name'] . ' has been emailed.');
        } elseif ($action === 'drive_offer') {
            $slots = [];
            foreach (array_merge((array) ($_POST['slot'] ?? []), [input('slot_other')]) as $raw) {
                if ($raw !== '' && ($s = $parse($raw)) && !in_array($s, $slots, true)) {
                    $slots[] = $s;
                }
            }
            if ($slots) {
                $answer('offered', array_slice($slots, 0, 4), $note);
                flash('success', count(array_slice($slots, 0, 4)) . ' open slot(s) sent to ' . $app['name'] . '. They pick one on their page and you are told.');
            } else {
                flash('error', 'Tick at least one open slot (or add a date and time).');
            }
        } else {
            flash('error', 'Choose a time first.');
        }
        redirect(url('admin/appointments.php') . '#drives');
    }
}

$outbox = code_outbox();
$drives = appt_test_drives();
$toApprove = array_values(array_filter($drives, static fn($t) => $t['status'] === 'requested'));
$offeredDrives = array_values(array_filter($drives, static fn($t) => $t['status'] === 'offered'));
$bookedDrives = array_values(array_filter($drives, static fn($t) => $t['status'] === 'confirmed'));
$kindLabel = ['finance' => 'Finance', 'buynow' => 'Pre-Auction', 'invoice' => 'Pre-auction'];
$viewingText = static function (array $v): string {
    if (empty($v['date'])) {
        return 'No time chosen yet';
    }
    return finance_viewing_label((string) $v['date'], (string) $v['time']) . ' · ' . handover_where($v) . match ($v['status'] ?? '') {
        'confirmed' => ' — confirmed',
        'offered'   => ' — slots offered, waiting for the client',
        default     => ' — client\'s choice, not confirmed yet',
    };
};

$admin_title = 'Codes & test drives';
$admin_nav = 'appointments';
require APP_ROOT . '/includes/admin-header.php';
?>

<?php if ($preview && !empty($declineReview)): ?>
    <div class="admin-card">
        <h2>Check the Commitment Declined letter — <?= e($declineApp['name']) ?></h2>
        <p>To: <strong><?= e($preview['to']) ?></strong> · Subject: <strong><?= e($preview['subject']) ?></strong><br>
            <span class="help">Paid <?= e(format_rand($declineReview['paid'])) ?> · <?= e($declineReview['institution']) ?> requires <?= (int) $declineReview['percent'] ?>% (<?= e(format_rand($declineReview['required'])) ?>)
            · top-up invoice of <strong><?= e(format_rand($declineReview['topup'])) ?></strong> is made when you send. The PDF letter is attached to the email.</span></p>
        <iframe class="appt-preview" sandbox srcdoc="<?= e($preview['html']) ?>"></iframe>
        <form method="post" class="row mt-1" style="gap:.5rem;flex-wrap:wrap"><?= csrf_field() ?>
            <input type="hidden" name="id" value="<?= (int) $declineApp['id'] ?>">
            <input type="hidden" name="institution" value="<?= e($declineReview['institution']) ?>">
            <input type="hidden" name="required_percent" value="<?= (int) $declineReview['percent'] ?>">
            <input type="hidden" name="note" value="<?= e($declineReview['note']) ?>">
            <button class="btn btn-brand" name="action" value="bn_decline_send"><i class="fa-solid fa-paper-plane"></i> Send the letter &amp; top-up invoice</button>
            <a class="btn btn-outline" href="<?= url('admin/appointments.php') ?>#outbox">Back</a>
        </form>
    </div>
<?php endif; ?>

<?php if ($preview && $previewRow): ?>
    <div class="admin-card">
        <h2>Check before sending — <?= e($previewRow['name']) ?></h2>
        <p>To: <strong><?= e($preview['to']) ?></strong> · Subject: <strong><?= e($preview['subject']) ?></strong></p>
        <iframe class="appt-preview" sandbox srcdoc="<?= e($preview['html']) ?>"></iframe>
        <form method="post" class="row mt-1" style="gap:.5rem;flex-wrap:wrap"><?= csrf_field() ?>
            <input type="hidden" name="kind" value="<?= e($previewRow['kind']) ?>"><input type="hidden" name="id" value="<?= (int) $previewRow['id'] ?>">
            <button class="btn btn-brand" name="action" value="code_send"><i class="fa-solid fa-paper-plane"></i> Looks right — send it</button>
            <a class="btn btn-outline" href="<?= url('admin/appointments.php') ?>#outbox">Back</a>
        </form>
    </div>
<?php endif; ?>

<!-- ── 1. Buyer's Code outbox ─────────────────────────── -->
<div class="admin-card" id="outbox">
    <h2><i class="fa-solid fa-key"></i> Buyer's Code outbox (<?= count($outbox) ?>)</h2>
    <p class="help">When a Pre-Auction commitment or a finance deposit is marked paid, the Buyer's Code email waits here.
        <strong>Nothing goes to the client until you send it.</strong> Tip: approve or set the test drive below first, so the email shows a confirmed time.
        <?php if (!code_outbox_on()): ?><br><strong>The outbox is switched off</strong> — codes are emailed the moment a payment is marked paid.<?php endif; ?></p>
    <?php if (!$outbox): ?>
        <p class="mb-0 text-muted">Nothing waiting. 👍</p>
    <?php else: ?>
        <div class="table-wrap"><table class="table">
            <thead><tr><th>Client</th><th>Vehicle</th><th>Code</th><th>Test drive</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($outbox as $r): ?>
                <tr>
                    <td><strong><?= e($r['name']) ?></strong><br><span class="help"><?= e($kindLabel[$r['kind']]) ?> · paid <?= $r['at'] ? e(format_datetime($r['at'], 'j M H:i')) : '' ?><br><?= e($r['email']) ?> · <?= e($r['phone']) ?></span></td>
                    <td><?= e($r['vehicle']) ?></td>
                    <td><strong class="appt-code"><?= e($r['code']) ?></strong></td>
                    <td class="help"><?= e($viewingText($r['viewing'])) ?></td>
                    <td>
                        <form method="post" class="appt-actions"><?= csrf_field() ?>
                            <input type="hidden" name="kind" value="<?= e($r['kind']) ?>"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                            <button class="btn btn-brand btn-sm" name="action" value="code_preview"><i class="fa-solid fa-eye"></i> Check &amp; send</button>
                            <?php if ($r['phone'] !== ''): ?><a class="btn btn-whatsapp btn-sm" target="_blank" rel="noopener" href="<?= e(code_outbox_whatsapp($r)) ?>"><i class="fa-brands fa-whatsapp"></i> WhatsApp it</a><?php endif; ?>
                            <button class="btn btn-outline btn-sm" name="action" value="code_handed" data-confirm="Take this off the outbox as sent by WhatsApp? No email will go out.">Sent by WhatsApp</button>
                        </form>
                        <?php if ($r['kind'] === 'buynow'): $paidPct = buynow_figures($r['app']['details']['bn'])['percent']; ?>
                            <details class="appt-decline"><summary class="btn btn-outline btn-sm">Decline — higher % needed</summary>
                                <form method="post" class="appt-decline-form"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                                    <p class="help mb-0">Paid <?= $paidPct ?>%. Pick the institution that owns the vehicle; its percentage fills in (change it if needed, up to 100% = full settlement).</p>
                                    <select class="select" name="institution" data-inst-pick>
                                        <?php foreach (buynow_institutions() as $instName => $instPct): ?><option value="<?= e($instName) ?>" data-pct="<?= $instPct ?>"><?= e($instName) ?> — <?= $instPct ?>%</option><?php endforeach; ?>
                                    </select>
                                    <input class="input" name="institution_other" maxlength="60" placeholder="Or another institution">
                                    <label class="help">Required %
                                        <select class="select" name="required_percent" data-inst-pct>
                                            <?php for ($p = 5 * (intdiv($paidPct, 5) + 1); $p <= 100; $p += 5): ?><option value="<?= $p ?>"><?= $p === 100 ? '100% — full settlement' : $p . '%' ?></option><?php endfor; ?>
                                        </select></label>
                                    <input class="input" name="note" maxlength="500" placeholder="A line of your own (optional)">
                                    <button class="btn btn-brand btn-sm" name="action" value="bn_decline_preview"><i class="fa-solid fa-eye"></i> Check the letter</button>
                                </form></details>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    <?php endif; ?>
</div>

<!-- ── 2. Test drives waiting for the office ──────────── -->
<div class="admin-card" id="drives">
    <h2><i class="fa-solid fa-car-on"></i> Test drives &amp; deliveries to approve (<?= count($toApprove) ?>)</h2>
    <p class="help">The time the client chose is their preference. Approve it, or offer open slots — they pick one on their page and you are told.
        If you agreed a time by phone, use "Book this time". Head office, Monday to Saturday, 1h30 slots starting <?= e(implode(', ', finance_viewing_times())) ?>, up to <?= appt_capacity() ?> clients each (one per sales assistant) — a full slot cannot be booked.</p>
    <form method="post" class="toolbar" style="gap:.4rem;margin:-.3rem 0 .8rem"><?= csrf_field() ?><input type="hidden" name="action" value="capacity_save">
        <label class="help">Sales assistants on duty (clients per slot) <input class="input" type="number" min="1" max="50" name="capacity" value="<?= appt_capacity() ?>" style="width:5rem"></label>
        <button class="btn btn-outline btn-sm" type="submit">Save</button></form>
    <?php if (!$toApprove): ?>
        <p class="mb-0 text-muted">No test drives waiting for you.</p>
    <?php endif; ?>
    <?php foreach ($toApprove as $t):
        $taken = appt_taken($drives, $t['id']);
        $clash = appt_clash($taken, $t['date'], $t['time']);
        $open = appt_open_slots($taken, $t['date'], 8); ?>
        <div class="appt-item">
            <div class="appt-head">
                <div><strong><?= e($t['name']) ?></strong> <span class="badge"><?= e($kindLabel[$t['kind']]) ?></span><br>
                    <span class="help"><?= e($t['vehicle']) ?> · <?= e($t['phone']) ?></span></div>
                <div class="appt-when<?= $clash !== '' ? ' is-clash' : '' ?>">
                    <i class="fa-regular fa-calendar"></i> <?= $t['date'] !== '' ? e(finance_viewing_label($t['date'], $t['time'])) : 'No time chosen' ?>
                    <?php if ($clash !== ''): ?><br><small>⚠ That slot is <?= e($clash) ?></small><?php elseif ($t['date'] !== ''): ?><br><small>✓ Room in that slot — <?= count(appt_overlapping($taken, $t['date'], $t['time'])) ?> of <?= appt_capacity() ?> booked</small><?php endif; ?>
                    <?php if ($t['note'] !== ''): ?><br><small>“<?= e($t['note']) ?>”</small><?php endif; ?>
                    <br><small><strong><?= e(handover_where($t['viewing'])) ?></strong><?= ($hf = handover_fee_label($t['viewing'])) !== '' ? ' · ' . e(str_replace('your final invoice', 'the final invoice', $hf)) : '' ?></small>
                    <?php if (in_array($t['viewing']['how'] ?? '', ['delivery', 'border'], true)): ?>
                    <form method="post" class="toolbar" style="gap:.4rem;margin-top:.3rem"><?= csrf_field() ?><input type="hidden" name="action" value="fee_set"><input type="hidden" name="kind" value="<?= e($t['kind']) ?>"><input type="hidden" name="id" value="<?= (int) $t['id'] ?>">
                        <label class="help">Delivery price (our logistics) R <input class="input" name="fee" inputmode="numeric" value="<?= isset($t['viewing']['fee']) && $t['viewing']['fee'] !== null ? (int) $t['viewing']['fee'] : '' ?>" style="width:7rem"></label>
                        <button class="btn btn-outline btn-sm" type="submit"><?= !empty($t['viewing']['fee_confirmed']) ? 'Update price' : 'Confirm price' ?></button>
                    </form>
                    <?php endif; ?>
                </div>
            </div>
            <form method="post" class="appt-form"><?= csrf_field() ?>
                <input type="hidden" name="kind" value="<?= e($t['kind']) ?>"><input type="hidden" name="id" value="<?= (int) $t['id'] ?>">
                <?php if ($t['date'] !== ''): ?>
                    <button class="btn btn-brand btn-sm" name="action" value="drive_ok"><i class="fa-solid fa-check"></i> Approve their time</button>
                <?php endif; ?>
                <details class="appt-more"<?= $clash !== '' ? ' open' : '' ?>>
                    <summary class="btn btn-outline btn-sm">Suggest other times</summary>
                    <div class="appt-slots">
                        <?php foreach ($open as $i => [$d, $h]): ?>
                            <label><input type="checkbox" name="slot[]" value="<?= e($d . ' ' . $h) ?>"<?= $i < 3 ? ' checked' : '' ?>> <?= e(date('D j M', strtotime($d))) ?> · <?= e($h) ?></label>
                        <?php endforeach; ?>
                    </div>
                    <label class="help">Another time <input class="input" type="datetime-local" name="slot_other" step="1800"></label>
                    <input class="input" name="note" maxlength="300" placeholder="A line of your own (optional)">
                    <div class="row" style="gap:.4rem;flex-wrap:wrap">
                        <button class="btn btn-brand btn-sm" name="action" value="drive_offer"><i class="fa-solid fa-paper-plane"></i> Send the ticked slots (up to 4)</button>
                    </div>
                    <div class="row mt-1" style="gap:.4rem;flex-wrap:wrap;align-items:center">
                        <select class="select" name="slot_set" style="max-width:15rem">
                            <option value="">Agreed by phone…</option>
                            <?php foreach ($open as [$d, $h]): ?><option value="<?= e($d . ' ' . $h) ?>"><?= e(date('D j M', strtotime($d)) . ' · ' . $h) ?></option><?php endforeach; ?>
                        </select>
                        <button class="btn btn-outline btn-sm" name="action" value="drive_set">Book this time</button>
                    </div>
                </details>
            </form>
        </div>
    <?php endforeach; ?>
</div>

<!-- ── 3. Waiting for the client, and booked ─────────── -->
<div class="admin-card">
    <h2><i class="fa-solid fa-hourglass-half"></i> Slots offered — waiting for the client (<?= count($offeredDrives) ?>)</h2>
    <?php if (!$offeredDrives): ?><p class="mb-0 text-muted">None.</p><?php else: ?>
        <ul class="appt-list">
        <?php foreach ($offeredDrives as $t): ?>
            <li><strong><?= e($t['name']) ?></strong> · <?= e($t['vehicle']) ?> · <?= e($kindLabel[$t['kind']]) ?><br>
                <span class="help">Offered: <?= e(implode(' · ', array_map(static fn($s) => date('D j M', strtotime($s[0])) . ' ' . $s[1], $t['slots']))) ?></span>
                <?php if ($t['phone'] !== ''): ?> <a class="btn btn-whatsapp btn-sm" target="_blank" rel="noopener" href="<?= e(wa_link_to($t['phone'], 'Hi ' . (explode(' ', $t['name'])[0] ?? '') . ', this is ' . SITE_NAME . '. We sent you a few open times for your test drive of the ' . $t['vehicle'] . ' — please choose one on your page: ' . appt_link($t['kind'], $t['app']))) ?>"><i class="fa-brands fa-whatsapp"></i> Remind</a><?php endif; ?></li>
        <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</div>

<div class="admin-card">
    <h2><i class="fa-regular fa-calendar-check"></i> Booked test drives &amp; deliveries (<?= count($bookedDrives) ?>)</h2>
    <?php if (!$bookedDrives): ?><p class="mb-0 text-muted">None booked yet.</p><?php else: ?>
        <?php $day = ''; foreach ($bookedDrives as $t): ?>
            <?php if ($t['date'] !== $day): $day = $t['date']; ?><h3 class="appt-day"><?= e(date('l j F', strtotime($day))) ?></h3><?php endif; ?>
            <div class="appt-booked"><strong><?= e($t['time']) ?></strong> · <?= e($t['name']) ?> · <?= e($t['vehicle']) ?> <span class="badge"><?= e($kindLabel[$t['kind']]) ?></span>
                <span class="help"><?= e($t['phone']) ?><?= ($t['viewing']['how'] ?? 'viewing') !== 'viewing' ? ' · ' . e(handover_where($t['viewing'])) . (($hf = handover_fee_label($t['viewing'])) !== '' ? ' · ' . e(str_replace('your final invoice', 'the final invoice', $hf)) : '') : '' ?></span></div>
        <?php endforeach; ?>
    <?php endif; ?>
</div>
<div class="admin-card" id="institutions">
    <h2><i class="fa-solid fa-building-columns"></i> Pre-Auction: commitment each institution requires</h2>
    <p class="help">For the office only. When a vehicle's owner (the bank or institution) needs more than the buyer paid, decline the commitment from the outbox above:
        the buyer gets a Commitment Declined letter with two choices — top up to this percentage, or a full refund with no admin charge.</p>
    <form method="post"><?= csrf_field() ?>
        <div class="inst-grid">
            <?php $insts = buynow_institutions(); $insts[''] = 0; $insts[' '] = 0; foreach ($insts as $instName => $instPct): ?>
                <input class="input" name="inst_name[]" value="<?= e(trim((string) $instName)) ?>" placeholder="Institution">
                <select class="select" name="inst_pct[]"><option value="0">—</option><?php for ($p = 30; $p <= 100; $p += 5): ?><option value="<?= $p ?>"<?= $p === $instPct ? ' selected' : '' ?>><?= $p === 100 ? '100% (full settlement)' : $p . '%' ?></option><?php endfor; ?></select>
            <?php endforeach; ?>
        </div>
        <p class="help">Clear a name to remove it.</p>
        <button class="btn btn-brand btn-sm" name="action" value="inst_save">Save</button>
    </form>
</div>
<script>
document.querySelectorAll('.appt-decline-form').forEach(function (f) {
    var pick = f.querySelector('[data-inst-pick]'), pct = f.querySelector('[data-inst-pct]');
    function fill() { var o = pick.options[pick.selectedIndex]; if (o && o.dataset.pct) { var v = String(Math.max(+o.dataset.pct, +pct.options[0].value)); for (var i = 0; i < pct.options.length; i++) if (pct.options[i].value === v) pct.selectedIndex = i; } }
    pick.addEventListener('change', fill); fill();
});
</script>

<form method="post" class="help" style="margin:1rem 0"><?= csrf_field() ?>
    Buyer's Code outbox is <strong><?= code_outbox_on() ? 'on' : 'off' ?></strong>.
    <button class="link-btn" name="action" value="outbox_toggle"><?= code_outbox_on() ? 'Switch it off (email codes automatically)' : 'Switch it on (check before sending)' ?></button>
</form>
<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
