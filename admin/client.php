<?php
/**
 * Admin → Client file. Everything about one person on one page: their applications, invoices,
 * payments, refunds and the emails we sent them. Found by email, cellphone or name.
 * A client who paid and changes their mind is switched here in one step: the new invoice is made
 * and their payment is moved onto it.
 */
require_once dirname(__DIR__) . '/config.php';
$me = require_admin();
$q = trim((string) input('q'));

if (is_post()) {
    require_csrf();
    $action = input('action');
    if ($action === 'switch') {
        $done = client_switch((int) input('id'), (string) input('to'), (int) $me['id']);
        flash($done['ok'] ? 'success' : 'error', $done['message']);
    } elseif ($action === 'move') {
        $done = invoice_transfer((int) input('id'), (int) input('move_to'), (int) $me['id']);
        flash($done['ok'] ? 'success' : 'error', $done['message']);
    } elseif (in_array($action, ['app_done', 'app_reopen'], true)) {
        enquiry_set_done((int) input('app_id'), $action === 'app_done');
        flash('success', $action === 'app_done' ? 'Marked done.' : 'Reopened.');
    } elseif ($action === 'app_delete') {
        $done = enquiry_delete((int) input('app_id'), (int) $me['id']);
        flash($done['ok'] ? 'success' : 'error', $done['message']);
    } elseif ($action === 'app_keep_only') {
        flash('success', 'Kept this one; ' . enquiry_keep_only((int) input('app_id')) . ' other application(s) of the same kind marked done.');
    } elseif ($action === 'inv_delete') {
        $ok = invoice_delete((int) input('id'));
        flash($ok ? 'success' : 'error', $ok ? 'Invoice deleted.' : 'Only an expired or cancelled invoice with no money on it can be deleted.');
    } elseif ($action === 'file_delete') {
        // The whole file: invoices, applications, refund requests and the website account. DELETE must be typed.
        if (trim(input('confirm_word')) !== 'DELETE') {
            flash('error', 'Not deleted: type DELETE in capitals in the box to remove a whole client file.');
        } else {
            $done = client_file_delete($q, (int) $me['id']);
            flash($done['ok'] ? 'success' : 'error', $done['message']);
            if ($done['ok']) {
                redirect(url('admin/client.php'));
            }
        }
    } elseif ($action === 'clear_dead') {
        // Expired and cancelled: the applications that went nowhere and their empty invoices.
        $file = client_file($q);
        $apps = 0;
        $invs = 0;
        foreach ($file['applications'] as $row) {
            if (application_is_dead($row) && enquiry_delete((int) $row['id'], (int) $me['id'])['ok']) {
                $apps++;
            }
        }
        foreach (client_file($q)['invoices'] as $inv) {
            if (invoice_delete((int) $inv['id'])) {
                $invs++;
            }
        }
        flash('success', 'Cleared ' . $apps . ' application(s) and ' . $invs . ' invoice(s) that had expired or were cancelled. Anything with money on it was kept.');
    } elseif ($action === 'remind') {
        $due = reminder_date(input('when'), input('date'));
        if ($due === null || trim(input('note')) === '') {
            flash('error', 'Write what to do and pick when.');
        } else {
            reminder_add($due, input('note'), $q, (string) input('name'), trim(($me['first_name'] ?? '') . ' ' . ($me['last_name'] ?? '')));
            flash('success', 'Reminder set for ' . date('l j F', strtotime($due)) . ' — it shows on Today that morning.');
        }
    } elseif ($action === 'all_done') {
        $n = 0;
        foreach (array_filter(array_map('intval', (array) ($_POST['ids'] ?? []))) as $id) {
            $n += enquiry_set_done($id, true) ? 1 : 0;
        }
        flash('success', $n . ' marked done.');
    }
    redirect(url('admin/client.php', ['q' => $q]));
}

$file = client_file($q);
// Nothing is switched or moved straight from a button: the office sees what will happen first.
$reviewId = (int) input('review');
$reviewTo = (string) input('to');
$review = $reviewId > 0 ? client_switch_preview($reviewId, $reviewTo, (int) input('move_to')) : null;
$admin_title = 'Client file';
$admin_nav = 'client';
require APP_ROOT . '/includes/admin-header.php';
$statusTag = ['draft' => '', 'sent' => 'yellow', 'deposit_paid' => 'navy', 'paid' => 'green', 'cancelled' => 'red', 'expired' => 'red'];
?>

<form class="admin-card today-find" method="get">
    <label for="client-q"><i class="fa-solid fa-address-card"></i> <strong>Client file</strong></label>
    <input class="input" id="client-q" name="q" value="<?= e($q) ?>" placeholder="Email, cellphone or name" required>
    <button class="btn btn-dark" type="submit">Open</button>
</form>

<?php if ($review && !$review['ok']): ?>
    <div class="admin-card"><strong><?= e($review['message']) ?></strong></div>
<?php elseif ($review): ?>
    <section class="admin-card cf-review" id="review">
        <h2><i class="fa-solid fa-eye"></i> Review: <?= e($review['title']) ?></h2>
        <p class="help">Nothing has changed yet. Check this, then confirm.</p>
        <table class="table"><tbody>
            <?php foreach ($review['rows'] as $label => $value): ?><tr><th style="width:190px"><?= e($label) ?></th><td><?= e($value) ?></td></tr><?php endforeach; ?>
        </tbody></table>
        <p class="mb-0"><strong>What happens when you confirm</strong></p>
        <ul><?php foreach ($review['effects'] as $line): ?><li><?= e($line) ?></li><?php endforeach; ?></ul>
        <form method="post" class="cf-switch">
            <?= csrf_field() ?>
            <input type="hidden" name="id" value="<?= $reviewId ?>">
            <input type="hidden" name="to" value="<?= e($reviewTo) ?>">
            <input type="hidden" name="move_to" value="<?= (int) input('move_to') ?>">
            <input type="hidden" name="action" value="<?= $reviewTo === 'move' ? 'move' : 'switch' ?>">
            <button class="btn btn-brand" type="submit"><i class="fa-solid fa-check"></i> Confirm and send</button>
            <a class="btn btn-outline" href="<?= e(url('admin/client.php', ['q' => $q])) ?>">Cancel — change nothing</a>
        </form>
    </section>
<?php endif; ?>

<?php if ($q !== '' && !$file['found']): ?>
    <div class="admin-card"><strong>Nobody found for &ldquo;<?= e($q) ?>&rdquo;.</strong> Try their email address or cellphone number exactly as they gave it.</div>
<?php elseif ($file['found']):
    $open = array_filter($file['invoices'], static fn($i) => in_array($i['status'], ['sent', 'deposit_paid'], true));
    $paidTotal = array_sum(array_map(static fn($i) => invoice_paid_amount($i), $file['invoices']));
    $first = explode(' ', trim($file['name']))[0] ?? ''; ?>
    <section class="admin-card">
        <div class="cf-head">
            <div><h2><?= e($file['name'] ?: 'Client') ?></h2>
                <span class="help"><?= e($file['email']) ?><?= $file['email'] !== '' && $file['phone'] !== '' ? ' · ' : '' ?><?= e($file['phone']) ?>
                    <?= $file['user'] ? ' · ' . (!empty($file['user']['bidder_number']) ? 'Bidder ' . e((string) $file['user']['bidder_number']) : 'Has a website account, no bidder number yet') : ' · No website account' ?></span></div>
            <div class="today-actions">
                <?php if ($file['phone'] !== ''): ?>
                    <a class="btn btn-sm btn-dark" href="tel:<?= e($file['phone']) ?>"><i class="fa-solid fa-phone"></i> Call</a>
                    <a class="btn btn-sm btn-whatsapp" href="<?= e(wa_to($file['phone'], 'Hi ' . $first . ', this is ' . SITE_NAME . '. ')) ?>" target="_blank" rel="noopener"><i class="fa-brands fa-whatsapp"></i> WhatsApp</a>
                <?php endif; ?>
                <?php if ($file['email'] !== ''): ?><a class="btn btn-sm btn-outline" href="mailto:<?= e($file['email']) ?>"><i class="fa-solid fa-envelope"></i> Email</a><?php endif; ?>
            </div>
        </div>
        <div class="cf-grid">
            <div><small>Applications</small><strong><?= count($file['applications']) ?></strong></div>
            <div><small>Invoices</small><strong><?= count($file['invoices']) ?></strong> <span class="help"><?= count($open) ?> open</span></div>
            <div><small>Paid with us now</small><strong><?= e(format_rand($paidTotal)) ?></strong></div>
            <div><small>Refunds</small><strong><?= count($file['refunds']) ?></strong></div>
        </div>
        <?php $deadApps = array_filter($file['applications'], 'application_is_dead'); $deadInvs = array_filter($file['invoices'], 'invoice_can_delete'); ?>
        <?php if ($deadApps || $deadInvs): ?>
            <form method="post" class="mt-1"><?= csrf_field() ?><input type="hidden" name="action" value="clear_dead">
                <button class="btn btn-outline btn-sm danger" data-confirm="Delete <?= count($deadApps) ?> application(s) and <?= count($deadInvs) ?> invoice(s) that expired or were cancelled? Anything with money on it is kept.">
                    <i class="fa-solid fa-broom"></i> Clear expired &amp; cancelled (<?= count($deadApps) ?> application<?= count($deadApps) === 1 ? '' : 's' ?>, <?= count($deadInvs) ?> invoice<?= count($deadInvs) === 1 ? '' : 's' ?>)</button></form>
        <?php endif; ?>
        <?php $wipe = client_file_delete_preview($file); ?>
        <?php if ($wipe['blocked'] !== ''): ?>
            <p class="help mt-1 mb-0"><i class="fa-solid fa-lock"></i> This client file cannot be deleted: <?= e($wipe['blocked']) ?></p>
        <?php else: ?>
            <form method="post" class="mt-1" data-file-delete="<?= e($file['name']) ?>"
                  data-what="<?= e($wipe['invoices'] . ' invoice' . ($wipe['invoices'] === 1 ? '' : 's') . ($wipe['money'] ? ' (' . $wipe['money'] . ' with money on ' . ($wipe['money'] === 1 ? 'it' : 'them') . ')' : '') . ', ' . $wipe['applications'] . ' application' . ($wipe['applications'] === 1 ? '' : 's') . ($wipe['account'] ? ' and the website account' : '')) ?>">
                <?= csrf_field() ?><input type="hidden" name="action" value="file_delete"><input type="hidden" name="confirm_word" value="">
                <button class="btn btn-outline btn-sm danger"><i class="fa-regular fa-trash-can"></i> Delete this client file</button>
                <span class="help">Removes every invoice, application and their website account. Cannot be undone.</span>
            </form>
            <script>
            document.querySelector('[data-file-delete]').addEventListener('submit', function (e) {
                var typed = window.prompt('Delete the whole client file of ' + this.dataset.fileDelete + '?\n\nThis removes ' + this.dataset.what + '. It cannot be undone.\n\nType DELETE in capitals to go ahead.');
                if (typed === null || typed.trim() !== 'DELETE') { e.preventDefault(); if (typed !== null) window.alert('Not deleted: the word was not DELETE.'); return; }
                this.querySelector('input[name="confirm_word"]').value = 'DELETE';
            });
            </script>
        <?php endif; ?>
        <form method="post" class="cf-remind mt-1"><?= csrf_field() ?><input type="hidden" name="action" value="remind"><input type="hidden" name="name" value="<?= e($file['name']) ?>">
            <i class="fa-regular fa-bell"></i>
            <input class="input" name="note" maxlength="300" placeholder="Remind me to… (e.g. call back about the top-up)" required>
            <select class="select" name="when" style="max-width:10rem"><option value="tomorrow">Tomorrow</option><option value="3">In 3 days</option><option value="7">In a week</option><option value="monday">Next Monday</option><option value="date">On a date…</option></select>
            <input class="input" type="date" name="date" min="<?= date('Y-m-d') ?>" style="max-width:11rem">
            <button class="btn btn-dark btn-sm">Remind me</button>
        </form>
    </section>

    <?php $timeline = client_timeline($file); ?>
    <?php if ($timeline): ?>
    <section class="admin-card">
        <h2><i class="fa-solid fa-timeline"></i> Timeline</h2>
        <?php $tlItem = static fn(array $t): string => '<li><i class="fa-solid ' . e($t[1]) . '"></i>' . e($t[2]) . '<small>' . e(format_datetime($t[0], 'D j M Y · H:i')) . '</small></li>'; ?>
        <ul class="cf-timeline"><?= implode('', array_map($tlItem, array_slice($timeline, 0, 8))) ?></ul>
        <?php if (count($timeline) > 8): ?>
            <details class="mt-1"><summary class="btn btn-outline btn-sm">Show all <?= min(count($timeline), 80) ?></summary>
                <ul class="cf-timeline"><?= implode('', array_map($tlItem, array_slice($timeline, 8, 72))) ?></ul></details>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <section class="admin-card">
        <h2>Invoices</h2>
        <?php if (!$file['invoices']): ?><p class="text-muted mb-0">No invoices yet.</p><?php else: ?>
        <table class="table">
            <thead><tr><th>Invoice</th><th>For</th><th>Money</th><th>Status</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($file['invoices'] as $row): $mv = invoice_moved((int) $row['id']); ?>
                <tr>
                    <td><strong><?= e($row['invoice_number']) ?></strong><br><span class="help"><?= e(INVOICE_KINDS[$row['kind']] ?? $row['kind']) ?> · <?= e(format_datetime($row['created_at'], 'j M Y')) ?></span></td>
                    <td><?= e((string) ($row['vehicle_summary'] ?: '—')) ?></td>
                    <td><strong><?= e(format_rand((float) $row['total_price'])) ?></strong><br><span class="help">due now <?= e(format_rand((float) $row['deposit_amount'])) ?> · paid <?= e(format_rand(invoice_paid_amount($row))) ?></span>
                        <?php foreach (invoice_credits((int) $row['id']) as $cr): ?><br><span class="help"><?= e(format_rand((float) $cr['amount'])) ?> moved in from <?= e((string) $cr['from']) ?></span><?php endforeach; ?></td>
                    <td><span class="status-tag <?= $statusTag[$row['status']] ?? '' ?>"><?= e(INVOICE_STATUSES[$row['status']] ?? $row['status']) ?></span>
                        <?php if ($mv): ?><br><span class="help">Payment moved to <strong><?= e((string) $mv['to']) ?></strong><?= (float) $mv['left'] > 0 ? ' · refund ' . e(format_rand((float) $mv['left'])) : '' ?></span><?php endif; ?></td>
                    <td>
                        <a class="btn btn-outline btn-sm" href="<?= e(url('invoice.php', ['n' => $row['invoice_number'], 't' => $row['access_token']])) ?>" target="_blank">View</a>
                        <a class="btn btn-outline btn-sm" href="<?= e(url('invoice.php', ['n' => $row['invoice_number'], 't' => $row['access_token'], 'pdf' => 1])) ?>" target="_blank" title="Open the invoice PDF — save it or send it on WhatsApp"><i class="fa-solid fa-file-pdf"></i> PDF</a>
                        <?php if (invoice_can_delete($row)): ?>
                            <form method="post" class="inline-form"><?= csrf_field() ?><input type="hidden" name="action" value="inv_delete"><input type="hidden" name="id" value="<?= (int) $row['id'] ?>">
                                <button class="btn btn-outline btn-sm danger" data-confirm="Delete invoice <?= e($row['invoice_number']) ?>? It has no money on it."><i class="fa-regular fa-trash-can"></i> Delete</button></form>
                        <?php endif; ?>
                        <?php if (in_array($row['status'], ['draft', 'sent', 'expired'], true)): ?>
                            <a class="btn btn-outline btn-sm" href="<?= e(url('admin/invoice-review.php', ['id' => $row['id'], 'mode' => 'invoice_bank', 'back' => url('admin/client.php', ['q' => $q])])) ?>">Review &amp; send</a>
                        <?php endif; ?>
                        <?php if (invoice_can_move($row)): $targets = invoice_transfer_targets($row); ?>
                            <form method="get" class="cf-switch" action="<?= url('admin/client.php') ?>#review">
                                <input type="hidden" name="q" value="<?= e($q) ?>"><input type="hidden" name="review" value="<?= (int) $row['id'] ?>">
                                <span class="help" style="flex-basis:100%">Changed their mind? Their <?= e(format_rand(invoice_paid_amount($row))) ?> goes with them — no second payment.</span>
                                <?php if ($row['kind'] === 'finance' && !empty($row['vehicle_id'])): ?>
                                    <button class="btn btn-brand btn-sm" name="to" value="buynow"><i class="fa-solid fa-right-left"></i> Switch to Cash Deal</button>
                                <?php endif; ?>
                                <button class="btn btn-outline btn-sm" name="to" value="registration"><i class="fa-solid fa-id-card"></i> Switch to registration</button>
                            </form>
                            <?php if ($targets): ?>
                                <form method="get" class="cf-switch" action="<?= url('admin/client.php') ?>#review">
                                    <input type="hidden" name="q" value="<?= e($q) ?>"><input type="hidden" name="review" value="<?= (int) $row['id'] ?>"><input type="hidden" name="to" value="move">
                                    <select class="select" name="move_to" required aria-label="Move the payment to" style="max-width:240px;padding:6px 8px;font-size:.85rem">
                                        <option value="">Or move it to an invoice…</option>
                                        <?php foreach ($targets as $t): ?><option value="<?= (int) $t['id'] ?>"><?= e($t['invoice_number'] . ' · ' . (INVOICE_KINDS[$t['kind']] ?? $t['kind']) . ' · due ' . format_rand((float) $t['deposit_amount'])) ?></option><?php endforeach; ?>
                                    </select>
                                    <button class="btn btn-outline btn-sm">Review move</button>
                                </form>
                            <?php endif; ?>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </section>

    <section class="admin-card">
        <?php $openApps = array_filter($file['applications'], static fn($r) => $r['status'] !== 'closed');
              $kinds = array_count_values(array_map(static fn($r) => $r['type'] === 'buy_now' ? 'offer' : $r['type'], $openApps)); ?>
        <div class="cf-head"><h2>Applications and enquiries</h2>
            <?php if (count($openApps) > 1): ?>
                <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="all_done">
                    <?php foreach ($openApps as $r): ?><input type="hidden" name="ids[]" value="<?= (int) $r['id'] ?>"><?php endforeach; ?>
                    <button class="btn btn-outline btn-sm" data-confirm="Mark all <?= count($openApps) ?> open items done? They stay on file."><i class="fa-solid fa-check-double"></i> Mark all done</button></form>
            <?php endif; ?></div>
        <?php if (array_filter($kinds, static fn($n) => $n > 1)): ?>
            <p class="help">This client has more than one open application of the same kind. Use <strong>Keep this one</strong> on the right one: the others are marked done (not deleted).</p>
        <?php endif; ?>
        <?php if (!$file['applications']): ?><p class="text-muted mb-0">None.</p><?php else: ?>
        <ul class="today-list">
            <?php foreach ($file['applications'] as $row): $d = $row['details'];
                $isFin = $row['type'] === 'finance'; $isBn = $row['type'] === 'offer' && !empty($d['bn']);
                $label = $isFin ? 'In-house finance' : ($isBn ? 'Cash Deal' : (['bidder' => 'Registration', 'sell' => 'Wants to sell', 'contact' => 'Question'][$row['type']] ?? ucfirst((string) $row['type'])));
                $vehicle = $isFin ? (string) ($d['quote']['vehicle'] ?? '') : ($isBn ? (string) ($d['bn']['vehicle'] ?? '') : '');
                $stage = $isFin ? finance_inhouse_stage($d)['label'] : ($isBn ? buynow_stage($d)['label'] : ucfirst(str_replace('_', ' ', (string) $row['status']))); ?>
                <?php $isDone = $row['status'] === 'closed'; $kindKey = $row['type'] === 'buy_now' ? 'offer' : $row['type'];
                      $tool = static fn(string $action, string $label, string $class, string $confirm = '') => '<form method="post" class="inline-form">' . csrf_field()
                          . '<input type="hidden" name="action" value="' . $action . '"><input type="hidden" name="app_id" value="' . (int) $row['id'] . '">'
                          . '<button class="btn btn-sm ' . $class . '"' . ($confirm !== '' ? ' data-confirm="' . e($confirm) . '"' : '') . '>' . $label . '</button></form>'; ?>
                <li<?= $isDone ? ' class="is-done"' : '' ?>>
                    <div class="today-main"><strong><?= e($label) ?></strong><?= $vehicle !== '' ? ' · ' . e($vehicle) : '' ?><?= $isDone ? ' <span class="status-tag green">Done</span>' : '' ?>
                        <span class="help"><?= e($stage) ?> · <?= e(format_datetime($row['created_at'], 'j M Y')) ?></span></div>
                    <div class="today-actions">
                        <?php if ($isFin && !empty($d['quote']['token'])): ?><a class="btn btn-sm btn-outline" href="<?= e(url('finance-quote.php', ['t' => $d['quote']['token']])) ?>" target="_blank">Their page</a><?php endif; ?>
                        <a class="btn btn-sm btn-brand" href="<?= e($isFin ? url('admin/finance.php', ['view' => 'finance', 'show' => $isDone ? 'done' : 'open']) . '#app-' . (int) $row['id']
                            : ($isBn ? url('admin/finance.php', ['view' => 'buynow', 'show' => $isDone ? 'done' : 'open']) . '#app-' . (int) $row['id'] : url('admin/enquiries.php', ['id' => (int) $row['id']]))) ?>"><?= $isFin || $isBn ? 'Open to approve' : 'Open' ?></a>
                        <?php if (!$isDone && ($kinds[$kindKey] ?? 0) > 1): ?><?= $tool('app_keep_only', '<i class="fa-solid fa-star"></i> Keep this one', 'btn-dark', 'Keep this application and mark the client\'s other ' . strtolower($label) . ' applications done?') ?><?php endif; ?>
                        <?= $isDone ? $tool('app_reopen', 'Reopen', 'btn-outline') : $tool('app_done', '<i class="fa-solid fa-check"></i> Done', 'btn-outline') ?>
                        <?= $tool('app_delete', '<i class="fa-regular fa-trash-can"></i> Delete', 'btn-outline danger', 'Delete this ' . strtolower($label) . '? Unpaid invoices are cancelled and documents removed. Refused if the client has paid.') ?>
                    </div>
                </li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>
    </section>

    <?php if ($file['payments'] || $file['refunds']): ?>
    <section class="admin-card">
        <h2>Proofs of payment and refunds</h2>
        <ul class="today-list compact">
            <?php foreach ($file['payments'] as $p): ?>
                <li><div class="today-main">Proof of payment · <?= $p['amount'] !== null ? e(format_rand((float) $p['amount'])) : 'no amount given' ?>
                    <span class="help"><?= e(ucfirst((string) $p['status'])) ?> · <?= e(format_datetime($p['created_at'], 'j M Y')) ?></span></div>
                    <a class="btn btn-sm btn-outline" href="<?= url('admin/payments.php') ?>">Payments</a></li>
            <?php endforeach; ?>
            <?php foreach ($file['refunds'] as $r): ?>
                <li><div class="today-main">Refund · <?= $r['amount'] !== null ? e(format_rand((float) $r['amount'])) : 'amount to confirm' ?>
                    <span class="help"><?= e(REFUND_STATUSES[$r['status']] ?? (string) $r['status']) ?> · <?= e((string) ($r['reason'] ?? '')) ?></span></div>
                    <a class="btn btn-sm btn-outline" href="<?= url('admin/refunds.php') ?>">Refunds</a></li>
            <?php endforeach; ?>
        </ul>
    </section>
    <?php endif; ?>

    <?php if ($file['emails']): ?>
    <section class="admin-card">
        <h2>Emails we sent them (latest <?= count($file['emails']) ?>)</h2>
        <ul class="today-list compact">
            <?php foreach ($file['emails'] as $m): ?>
                <li><div class="today-main"><?= e((string) $m['subject']) ?><span class="help"><?= e(format_datetime($m['created_at'], 'D j M H:i')) ?> · <?= $m['status'] === 'sent' ? 'sent' : '<strong>' . e((string) $m['status']) . '</strong> — did not go out' ?></span></div></li>
            <?php endforeach; ?>
        </ul>
    </section>
    <?php endif; ?>
<?php endif; ?>

<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
