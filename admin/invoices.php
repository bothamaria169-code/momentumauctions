<?php
/**
 * Admin → Invoices. Write a pre-auction quote for a buyer, email it with their Buyer's
 * Code, and track it through to paid.
 */
require_once dirname(__DIR__) . '/config.php';
require_admin();

if (!has_tables('invoices')) {
    $admin_title = 'Invoices';
    $admin_nav = 'invoices';
    require APP_ROOT . '/includes/admin-header.php';
    echo database_update_notice('Invoices');
    require APP_ROOT . '/includes/admin-footer.php';
    exit;
}

$pdo = db();
$me = current_user();
expire_old_invoices();

if (is_post()) {
    require_csrf();
    $action = input('action');
    $id = (int) input('id');

    // Banking details: saved as the company default (the same ones Banking requests uses).
    if ($action === 'bank_settings' || input('save_bank') !== '') {
        bank_details_save($_POST, current_user());   // logged, and the office is told
        if ($action === 'bank_settings') {
            flash('success', 'Banking details saved.');
            redirect(url('admin/invoices.php') . '#banking');
        }
    }

    if ($action === 'create') {
        $lot = null;
        if (trim(input('lot')) !== '') {
            $lot = find_vehicle(trim(input('lot')));
        }
        $price = (float) preg_replace('/[^\d.]/', '', input('total_price'));
        if ($price <= 0 && $lot) {
            $offer = pre_auction_offer($lot);
            $price = $offer['price'];
        }
        if (trim(input('buyer_name')) === '') {
            flash('error', 'The invoice needs a buyer name.');
        } elseif ($price <= 0) {
            flash('error', 'Give a total price, or pick a lot so the price can come from it.');
        } else {
            $made = create_invoice([
                'kind'            => input('kind'),
                'user_id'         => (int) input('user_id') ?: null,
                'vehicle_id'      => $lot['id'] ?? null,
                'buyer_name'      => input('buyer_name'),
                'buyer_email'     => input('buyer_email'),
                'buyer_phone'     => input('buyer_phone'),
                'buyer_id_number' => input('buyer_id_number'),
                'buyer_address'   => input('buyer_address'),
                'vehicle_summary' => $lot ? trim(vehicle_title($lot) . ($lot['stock_code'] ? ' (' . $lot['stock_code'] . ')' : '')) : input('vehicle_summary'),
                'total_price'     => $price,
                'deposit_amount'  => (float) preg_replace('/[^\d.]/', '', input('deposit_amount')),
                'notes'           => input('notes'),
                'valid_days'      => (int) input('valid_days', '7'),
            ], (int) $me['id']);
            // Drafted from an enquiry: that enquiry is now being handled.
            if ((int) input('enquiry_id') > 0) {
                $pdo->prepare("UPDATE enquiries SET status = 'in_progress' WHERE id = ? AND status = 'new'")->execute([(int) input('enquiry_id')]);
                if (input('kind') === 'finance') {
                    finance_inhouse_link_invoice((int) input('enquiry_id'), (int) $made['id']);   // paying it starts step 3
                }
            }
            // Nothing is emailed from here: 'Create & review' opens the review screen first.
            $send = input('send');   // '', 'invoice' or 'invoice_bank'
            if (in_array($send, ['invoice', 'invoice_bank', 'bank'], true)) {
                redirect(url('admin/invoice-review.php', ['id' => $made['id'], 'mode' => $send,
                    'back' => safe_redirect(input('back'), url('admin/invoices.php'))]));
            }
            flash('success', 'Invoice ' . $made['invoice_number'] . ' saved as a draft.'
                . (input('kind') === 'deposit' ? '' : ' The Buyer\'s Code is ' . $made['buyer_code'] . '.') . ' Press Review & send when you are ready.');
        }
        redirect(safe_redirect(input('back'), url('admin/invoices.php')));
    }

    if ($id > 0 && in_array($action, ['send', 'send_bank', 'bank_only'], true)) {
        $invoice = find_invoice($id);
        if (!$invoice || !filter_var($invoice['buyer_email'] ?? '', FILTER_VALIDATE_EMAIL)) {
            flash('error', 'That invoice has no email address on it.');
        } elseif ($action === 'bank_only') {
            $sent = mail_bank_details_only((string) $invoice['buyer_email'], (string) $invoice['buyer_name'],
                invoice_payment_reference($invoice), '', invoice_link($invoice));
            flash($sent ? 'success' : 'error', $sent
                ? 'Banking details emailed to ' . $invoice['buyer_email'] . '.'
                : 'Not sent — fill in the banking details below, and check Admin → Email.');
        } else {
            $sent = mail_invoice($invoice, invoice_link($invoice), $action === 'send_bank');
            if ($invoice['status'] === 'draft' || $invoice['status'] === 'expired') {
                set_invoice_status($id, 'sent', (int) $me['id']);
            }
            flash($sent ? 'success' : 'info', $sent
                ? 'Invoice emailed to ' . $invoice['buyer_email'] . ($action === 'send_bank' ? ' with the banking details.' : '.')
                : 'Marked as sent, but the email did not go out — check Admin → Email.');
        }
    } elseif ($id > 0 && in_array($action, ['deposit_paid', 'paid', 'cancelled'], true)) {
        set_invoice_status($id, $action, (int) $me['id']);
        $invoice = find_invoice($id);
        // A paid registration invoice issues the bidder number, exactly like Registration paid on Bidders.
        if ($invoice && $invoice['kind'] === 'deposit' && $action !== 'cancelled' && !empty($invoice['user_id'])) {
            $userId = (int) $invoice['user_id'];
            if (mark_deposit_paid($userId)) {
                $who = $pdo->prepare('SELECT * FROM users WHERE id = ?');
                $who->execute([$userId]);
                if ($bidder = $who->fetch()) {
                    mail_after_response(static fn() => mail_bidder_approved($bidder));
                    flash('success', 'Registration paid. Bidder number ' . $bidder['bidder_number'] . ' is active and has been emailed to them.');
                    redirect(url('admin/invoices.php', ['status' => input('status_filter')]));
                }
            }
        }
        flash('success', 'Invoice marked ' . strtolower(INVOICE_STATUSES[$action]) . '.'
            . ($action !== 'cancelled' && $invoice && in_array($invoice['kind'], ['finance', 'pre_auction'], true) && function_exists('code_outbox_on') && code_outbox_on() && appt_waiting() > 0
                ? ' The Buyer\'s Code is waiting in Sales & money → Codes & test drives: check it and send.' : ''));
    } elseif ($id > 0 && in_array($action, ['remind_email', 'remind_wa'], true) && ($invoice = find_invoice($id))) {
        if ($action === 'remind_wa') {
            $wa = invoice_reminder_whatsapp($invoice);
            if ($wa !== '') {
                header('Location: ' . $wa);
                exit;
            }
            flash('error', 'No valid cellphone number on this invoice — send the reminder by email instead.');
        } else {
            $sent = mail_invoice_reminder($invoice);
            flash($sent ? 'success' : 'error', $sent ? 'A gentle reminder, written for invoice ' . $invoice['invoice_number'] . ', went to ' . $invoice['buyer_email'] . '.'
                : 'The reminder did not go out — no valid email, or email is switched off. Use WhatsApp instead.');
        }
    } elseif ($id > 0 && $action === 'move') {
        $done = invoice_transfer($id, (int) input('move_to'), (int) $me['id']);
        flash($done['ok'] ? 'success' : 'error', $done['message']);
    } elseif ($id > 0 && $action === 'delete') {
        // A draft goes straight away; an expired or cancelled one goes when no money sits on it.
        $invoice = find_invoice($id);
        if ($invoice && $invoice['status'] === 'draft') {
            $pdo->prepare("DELETE FROM invoices WHERE id = ? AND status = 'draft'")->execute([$id]);
            flash('success', 'Draft invoice ' . $invoice['invoice_number'] . ' deleted.');
        } elseif ($invoice && invoice_delete($id)) {
            flash('success', 'Invoice ' . $invoice['invoice_number'] . ' deleted.');
        } elseif ($invoice && in_array($invoice['status'], ['sent', 'deposit_paid', 'paid'], true)) {
            flash('error', $invoice['status'] === 'sent'
                ? 'Invoice ' . $invoice['invoice_number'] . ' is still open. Press Cancel on it first, then Delete.'
                : 'Invoice ' . $invoice['invoice_number'] . ' has money on it, so it is kept.');
        } else {
            flash('error', $invoice ? 'Invoice ' . $invoice['invoice_number'] . ' had a payment moved on or off it, so it is kept.' : 'That invoice is already gone.');
        }
    }
    redirect(url('admin/invoices.php', ['status' => input('status_filter')]));
}

$filter = in_array(input('status'), array_keys(INVOICE_STATUSES), true) ? input('status') : 'all';
$where = $filter === 'all' ? '1=1' : 'i.status = ' . $pdo->quote($filter);
$invoices = $pdo->query("SELECT i.*, v.slug, u.bidder_number FROM invoices i
    LEFT JOIN vehicles v ON v.id = i.vehicle_id
    LEFT JOIN users u ON u.id = i.user_id
    WHERE {$where} ORDER BY i.id DESC LIMIT 200")->fetchAll();
$counts = $pdo->query('SELECT status, COUNT(*) n FROM invoices GROUP BY status')->fetchAll(PDO::FETCH_KEY_PAIR);
$lots = $pdo->query("SELECT slug, stock_code, year, make, model, starting_bid, current_bid, status
    FROM vehicles WHERE status IN ('active','coming_soon','ended') ORDER BY auction_ends_at LIMIT 80")->fetchAll();
$bidders = $pdo->query("SELECT id, first_name, last_name, bidder_number, email FROM users
    WHERE role = 'bidder' ORDER BY bidder_number LIMIT 400")->fetchAll();

$admin_title = 'Invoices';
$admin_nav = 'invoices';
require APP_ROOT . '/includes/admin-header.php';
?>

<form class="admin-card" method="post" id="create">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="create">
    <h2>New invoice</h2>
    <p>For a buyer taking a lot off the auction. The reservation amount defaults to half the price under
       R100 000, as in the pre-auction guide, and a six-digit Buyer&rsquo;s Code is generated for the gate.</p>
    <div class="form-grid">
        <div class="field">
            <label for="kind">What for</label>
            <select class="select" id="kind" name="kind">
                <?php foreach (INVOICE_KINDS as $key => $label): ?>
                    <option value="<?= e($key) ?>"<?= input('kind') === $key ? ' selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field">
            <label for="lot">Lot</label>
            <select class="select" id="lot" name="lot">
                <option value="">No particular lot</option>
                <?php foreach ($lots as $row): ?>
                    <option value="<?= e($row['slug']) ?>"<?= input('lot') === $row['slug'] ? ' selected' : '' ?>><?= e(trim($row['year'] . ' ' . $row['make'] . ' ' . $row['model'])) ?><?= $row['stock_code'] ? ' — ' . e($row['stock_code']) : '' ?></option>
                <?php endforeach; ?>
            </select>
            <span class="help">The price fills itself in from the lot if you leave it blank.</span>
        </div>
        <div class="field">
            <label for="user_id">Existing bidder (optional)</label>
            <select class="select" id="user_id" name="user_id">
                <option value="">Not a registered bidder</option>
                <?php foreach ($bidders as $row): ?>
                    <option value="<?= (int) $row['id'] ?>"<?= (int) input('user_id') === (int) $row['id'] ? ' selected' : '' ?>><?= e($row['bidder_number'] . ' — ' . $row['first_name'] . ' ' . $row['last_name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field"><label for="buyer_name">Buyer name</label><input class="input" id="buyer_name" name="buyer_name" value="<?= e(input('buyer_name')) ?>" required></div>
        <div class="field"><label for="buyer_email">Buyer email</label><input class="input" id="buyer_email" name="buyer_email" type="email" value="<?= e(input('buyer_email')) ?>"></div>
        <div class="field"><label for="buyer_phone">Buyer phone</label><input class="input" id="buyer_phone" name="buyer_phone" type="tel" value="<?= e(input('buyer_phone')) ?>"></div>
        <div class="field"><label for="buyer_id_number">ID or passport</label><input class="input" id="buyer_id_number" name="buyer_id_number"></div>
        <div class="field field-full"><label for="buyer_address">Address</label><input class="input" id="buyer_address" name="buyer_address"></div>
        <div class="field"><label for="total_price">Total price (R)</label><input class="input" id="total_price" name="total_price" inputmode="decimal" placeholder="From the lot"></div>
        <div class="field"><label for="deposit_amount">Reservation amount (R)</label><input class="input" id="deposit_amount" name="deposit_amount" inputmode="decimal" placeholder="Half, under R100 000"></div>
        <div class="field"><label for="valid_days">Quote holds for (days)</label><input class="input" id="valid_days" name="valid_days" type="number" min="1" max="60" value="7"></div>
        <div class="field field-full"><label for="notes">Note on the invoice</label><textarea class="textarea" id="notes" name="notes" rows="2"></textarea></div>
    </div>
    <button class="btn btn-brand mt-2" type="submit"><i class="fa-solid fa-file-invoice"></i> Create the invoice</button>
</form>

<div class="admin-card row" id="banking" style="gap:12px;flex-wrap:wrap;align-items:center;justify-content:space-between">
    <div><strong><i class="fa-solid fa-building-columns"></i> Our banking details</strong><br>
        <span class="help"><?= bank_details() ? e(implode(' · ', bank_details())) : 'Not filled in yet — invoices cannot carry banking details.' ?></span></div>
    <a class="btn btn-dark" href="<?= url('admin/company.php') ?>#banking"><i class="fa-solid fa-pen"></i> Change banking details</a>
</div>

<script>
// New invoice: a registration has no lot and no reservation, just one amount.
(function () {
    var kind = document.getElementById('kind');
    if (!kind) return;
    var sync = function () {
        var reg = kind.value === 'deposit';
        ['lot', 'deposit_amount'].forEach(function (id) { var f = document.getElementById(id); if (f) f.closest('.field').hidden = reg; });
        var total = document.querySelector('label[for="total_price"]');
        if (total) total.textContent = reg ? 'Registration deposit (R)' : 'Total price (R)';
    };
    kind.addEventListener('change', sync); sync();
})();
</script>

<div class="admin-card table-wrap">
    <h2>Invoices</h2>
    <div class="chips-row" style="margin-bottom:1rem">
        <a class="cat-pill<?= $filter === 'all' ? ' active' : '' ?>" href="<?= url('admin/invoices.php') ?>">All</a>
        <?php foreach (INVOICE_STATUSES as $key => $label): ?>
            <a class="cat-pill<?= $filter === $key ? ' active' : '' ?>" href="<?= url('admin/invoices.php', ['status' => $key]) ?>"><?= e($label) ?> (<?= (int) ($counts[$key] ?? 0) ?>)</a>
        <?php endforeach; ?>
    </div>
    <table class="table">
        <thead><tr><th>Invoice</th><th>Buyer</th><th>Vehicle</th><th>Money</th><th>Status</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($invoices as $row): ?>
            <tr>
                <td>
                    <strong><?= e($row['invoice_number']) ?></strong><br>
                    <span class="help">
                        <?= $row['kind'] === 'deposit' ? 'Registration' . ($row['bidder_number'] ? '' : ' — number on payment') : 'Code <strong>' . e($row['buyer_code']) . '</strong>' ?><br>
                        <?= e(format_datetime($row['created_at'], 'j M Y')) ?>
                        <?= $row['expires_at'] ? '<br>holds to ' . e(format_datetime($row['expires_at'], 'j M')) : '' ?>
                    </span>
                </td>
                <td>
                    <a href="<?= e(client_file_url((string) $row['buyer_email'], (string) $row['buyer_phone'])) ?>" title="Open the client file"><?= e($row['buyer_name']) ?></a><br>
                    <span class="help">
                        <?= $row['buyer_email'] ? e($row['buyer_email']) . '<br>' : '' ?>
                        <?= e((string) $row['buyer_phone']) ?>
                        <?= $row['bidder_number'] ? '<br>' . e($row['bidder_number']) : '' ?>
                    </span>
                </td>
                <td>
                    <?= e((string) ($row['vehicle_summary'] ?: '—')) ?>
                    <?= $row['slug'] ? '<br><a class="view-all" href="' . url('vehicle.php', ['slug' => $row['slug']]) . '" target="_blank">open the lot</a>' : '' ?>
                </td>
                <td>
                    <strong><?= e(format_rand((float) $row['total_price'])) ?></strong><br>
                    <span class="help">
                        reserve <?= e(format_rand((float) $row['deposit_amount'])) ?><br>
                        balance <?= e(format_rand((float) $row['balance'])) ?>
                    </span>
                </td>
                <td><span class="status-tag <?= ['draft' => '', 'sent' => 'yellow', 'deposit_paid' => 'navy', 'paid' => 'green', 'cancelled' => 'red', 'expired' => 'red'][$row['status']] ?? '' ?>"><?= e(INVOICE_STATUSES[$row['status']] ?? $row['status']) ?></span><?php if ($mv = invoice_moved((int) $row['id'])): ?><br><span class="help">Payment of <?= e(format_rand((float) $mv['amount'])) ?> moved to <strong><?= e((string) $mv['to']) ?></strong><?= (float) $mv['left'] > 0 ? '<br><strong>Refund ' . e(format_rand((float) $mv['left'])) . ' to the client</strong>' : '' ?></span><?php endif; ?>
                    <?php foreach (invoice_credits((int) $row['id']) as $cr): ?><br><span class="help"><?= e(format_rand((float) $cr['amount'])) ?> moved in from <?= e((string) $cr['from']) ?></span><?php endforeach; ?></td>
                <td>
                    <form method="post" class="inline-form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="id" value="<?= (int) $row['id'] ?>">
                        <input type="hidden" name="status_filter" value="<?= e($filter === 'all' ? '' : $filter) ?>">
                        <a class="btn btn-outline btn-sm" href="<?= e(url('invoice.php', ['n' => $row['invoice_number'], 't' => $row['access_token']])) ?>" target="_blank">View</a>
                        <a class="btn btn-outline btn-sm" href="<?= e(url('invoice.php', ['n' => $row['invoice_number'], 't' => $row['access_token'], 'pdf' => 1])) ?>" target="_blank" title="Open the invoice PDF — save it or send it on WhatsApp"><i class="fa-solid fa-file-pdf"></i> PDF</a>
                        <?php if (in_array($row['status'], ['draft', 'sent', 'expired'], true)): ?>
                            <a class="btn btn-brand btn-sm" href="<?= e(url('admin/invoice-review.php', ['id' => $row['id'], 'mode' => 'invoice_bank'])) ?>"><i class="fa-solid fa-eye"></i> Review &amp; send</a>
                        <?php endif; ?>
                        <?php if (!in_array($row['status'], ['cancelled'], true)): ?>
                            <a class="btn btn-outline btn-sm" href="<?= e(url('admin/invoice-review.php', ['id' => $row['id'], 'mode' => 'bank'])) ?>">Banking only</a>
                        <?php endif; ?>
                        <?php if ($row['status'] === 'sent'): ?>
                            <button class="btn btn-outline btn-sm" name="action" value="deposit_paid"><?= $row['kind'] === 'deposit' ? 'Registration paid' : ($row['kind'] === 'finance' ? 'Deposit paid (approve finance)' : 'Reservation paid') ?></button>
                        <?php endif; ?>
                        <?php if (in_array($row['status'], ['sent', 'deposit_paid'], true)): ?>
                            <button class="btn btn-outline btn-sm" name="action" value="paid">Paid in full</button>
                            <button class="btn btn-outline btn-sm" name="action" value="cancelled" data-confirm="Cancel this invoice?">Cancel</button>
                        <?php endif; ?>
                        <?php if ($row['status'] === 'sent' || ($row['status'] === 'deposit_paid' && (float) $row['balance'] > 0 && $row['kind'] === 'purchase')): ?>
                            <button class="btn btn-outline btn-sm" name="action" value="remind_email" title="A gentle reminder tailored to this invoice"><i class="fa-solid fa-envelope"></i> Remind</button>
                            <button class="btn btn-sm" style="background:#25d366;color:#fff;border-color:#25d366" name="action" value="remind_wa" formtarget="_blank"><i class="fa-brands fa-whatsapp"></i> Remind</button>
                        <?php endif; ?>
                        <?php if ($row['status'] === 'draft'): ?>
                            <button class="btn btn-outline btn-sm" name="action" value="delete" data-confirm="Delete this draft?">Delete</button>
                        <?php elseif (invoice_can_delete($row)): ?>
                            <button class="btn btn-outline btn-sm danger" name="action" value="delete" data-confirm="Delete invoice <?= e($row['invoice_number']) ?>? It has no money on it."><i class="fa-regular fa-trash-can"></i> Delete</button>
                        <?php endif; ?>
                    </form>
                    <?php if (invoice_can_move($row)): $targets = invoice_transfer_targets($row); ?>
                        <form method="get" action="<?= url('admin/client.php') ?>#review" class="inline-form inv-move" title="The client switched? Move what they paid onto their new invoice — no second payment, no refund wait.">
                            <input type="hidden" name="q" value="<?= e(trim((string) $row['buyer_email']) !== '' ? (string) $row['buyer_email'] : (string) $row['buyer_phone']) ?>">
                            <input type="hidden" name="review" value="<?= (int) $row['id'] ?>">
                            <input type="hidden" name="to" value="move">
                            <?php if ($targets): ?>
                                <select class="select" name="move_to" required aria-label="Move the payment to">
                                    <option value="">Client switched? Move <?= e(format_rand(invoice_paid_amount($row))) ?> to…</option>
                                    <?php foreach ($targets as $t): ?>
                                        <option value="<?= (int) $t['id'] ?>"><?= e($t['invoice_number'] . ' · ' . (INVOICE_KINDS[$t['kind']] ?? $t['kind']) . ' · due ' . format_rand((float) $t['deposit_amount'])) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <button class="btn btn-brand btn-sm"><i class="fa-solid fa-right-left"></i> Review move</button>
                            <?php else: ?>
                                <span class="help"><i class="fa-solid fa-right-left"></i> Client switching? <a href="<?= e(client_file_url((string) $row['buyer_email'], (string) $row['buyer_phone'])) ?>">Open their client file</a> to switch in one step, or create their new invoice and you can move this <?= e(format_rand(invoice_paid_amount($row))) ?> onto it here.</span>
                            <?php endif; ?>
                        </form>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$invoices): ?><tr><td colspan="6" class="text-muted">No invoices yet.</td></tr><?php endif; ?>
        </tbody>
    </table>
    <p class="help mt-1 mb-0">The buyer opens their invoice with the link in the email — no account needed — and
       uploads proof of payment against it. Anything they send lands in <strong>Admin → Payments</strong>.</p>
    <p class="help mt-1 mb-0"><strong>Delete</strong> shows on drafts and on expired or cancelled invoices with no money on them.
       A sent invoice: press <strong>Cancel</strong> first, then Delete. A paid invoice is always kept.</p>
</div>

<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
