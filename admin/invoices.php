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
        $isWin = input('kind') === 'purchase';
        if ($price <= 0 && $lot) {
            // Won at auction: the price the lot sold for. Anything else: its Cash Deal price.
            $price = $isWin ? (float) (($lot['sold_price'] ?? 0) ?: ($lot['current_bid'] ?? 0)) : (float) pre_auction_offer($lot)['price'];
        }
        // Won at auction: what was typed (or filled in) is the winning bid; premium, admin fee and VAT go on top.
        $winBid = 0.0;
        if ($isWin && $price > 0) {
            $winBid = $price;
            $price = auction_win_charges($winBid)['total'];
        }
        $dueNow = (float) preg_replace('/[^\d.]/', '', input('deposit_amount'));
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
                'deposit_amount'  => $dueNow > 0 ? $dueNow : ($isWin ? $price : 0.0),   // a won lot is due in full unless a part is typed
                'notes'           => input('notes'),
                'valid_days'      => (int) input('valid_days', '7'),
            ], (int) $me['id']);
            if ($winBid > 0) {
                set_setting('invoice_bid_' . (int) $made['id'], (string) $winBid);   // the invoice shows bid, premium, fee and VAT
            }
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

    // A slip on the invoice. Approving it marks the invoice paid exactly as the Paid buttons do;
    // declining needs a reason, and the client is told.
    if ($id > 0 && in_array($action, ['slip_approve', 'slip_decline'], true)) {
        $slipInvoice = find_invoice($id);
        $slip = $slipInvoice ? invoice_slip($id) : null;
        $here = url('admin/invoices.php', ['status' => input('status_filter')]);
        if (!$slip || $slip['status'] !== 'pending') {
            flash('error', 'That slip has already been dealt with.');
            redirect($here);
        }
        if ($action === 'slip_decline') {
            $why = mb_substr(trim(input('slip_reason')), 0, 255);
            if ($why === '') {
                flash('error', 'Not declined: type the reason, so the client knows what to fix.');
                redirect($here);
            }
            invoice_slip_save($id, ['status' => 'declined', 'note' => $why] + $slip);
            $told = !empty($slip['payment_id'])
                ? decide_payment((int) $slip['payment_id'], 'rejected', $why, (int) $me['id'])
                : mail_invoice_slip_declined($slipInvoice, $why);
            flash($told ? 'success' : 'info', 'Slip on invoice ' . $slipInvoice['invoice_number'] . ' declined. '
                . ($told ? 'The client has been told why.' : 'No email went out: check the email address, and Admin → Email.'));
            redirect($here);
        }
        if (!in_array($slipInvoice['status'], ['draft', 'sent', 'expired', 'deposit_paid'], true)) {
            flash('error', 'Invoice ' . $slipInvoice['invoice_number'] . ' is ' . strtolower(INVOICE_STATUSES[$slipInvoice['status']] ?? $slipInvoice['status']) . ', so its slip cannot be approved.');
            redirect($here);
        }
        invoice_slip_save($id, ['status' => 'approved'] + $slip);
        if (!empty($slip['payment_id'])) {
            $pdo->prepare("UPDATE payments SET status = 'approved', decided_at = NOW(), decided_by = ? WHERE id = ? AND status = 'pending'")
                ->execute([(int) $me['id'], (int) $slip['payment_id']]);
        }
        // From here it is the same as pressing the Paid button: a registration issues the bidder number, and so on.
        $settles = $slipInvoice['kind'] !== 'deposit' && ($slipInvoice['status'] === 'deposit_paid' || (float) $slipInvoice['balance'] <= 0);
        $action = $settles ? 'paid' : 'deposit_paid';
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
        // Cancelled with a reason: it is kept on the invoice and the client is told why.
        if ($action === 'cancelled' && $invoice && ($reason = mb_substr(trim(input('cancel_reason')), 0, 300)) !== '') {
            $pdo->prepare('UPDATE invoices SET notes = ? WHERE id = ?')->execute([mb_substr('Cancelled: ' . $reason, 0, 500), $id]);
            $told = mail_invoice_cancelled($invoice, $reason);
            flash($told ? 'success' : 'info', 'Invoice ' . $invoice['invoice_number'] . ' cancelled. '
                . ($told ? 'The reason was emailed to ' . $invoice['buyer_email'] . '.' : 'The reason is saved, but no email went out: check the email address, and Admin → Email.'));
            redirect(url('admin/invoices.php', ['status' => input('status_filter')]));
        }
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
        // Any invoice can go. One with money on it needs DELETE typed in the box that pops up.
        $invoice = find_invoice($id);
        $number = $invoice['invoice_number'] ?? '';
        $done = invoice_delete_any($id, trim(input('confirm_word')) === 'DELETE');
        flash($done === 'deleted' ? 'success' : 'error', match ($done) {
            'deleted' => 'Invoice ' . $number . ' deleted.',
            'money'   => 'Invoice ' . $number . ' has money on it. Press Delete again and type DELETE in capitals to remove it.',
            'blocked' => 'Invoice ' . $number . ' could not be deleted: the database refused. Tell Claude the invoice number.',
            default   => 'That invoice is already gone.',
        });
    } elseif ($action === 'delete_ticked') {
        $withMoney = trim(input('confirm_word')) === 'DELETE';
        $gone = 0;
        $kept = [];
        foreach (array_unique(array_filter(array_map('intval', (array) ($_POST['ids'] ?? [])))) as $one) {
            $invoice = find_invoice($one);
            $done = invoice_delete_any($one, $withMoney);
            if ($done === 'deleted') {
                $gone++;
            } elseif ($invoice && $done !== 'gone') {
                $kept[] = $invoice['invoice_number'];
            }
        }
        flash($gone ? 'success' : 'error', $gone . ' invoice' . ($gone === 1 ? '' : 's') . ' deleted.'
            . ($kept ? ' Kept because money is on them: ' . implode(', ', $kept) . '. Tick them again and type DELETE to remove them.' : ''));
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
if (trim(input('lot')) !== '' && !in_array(input('lot'), array_column($lots, 'slug'), true) && ($picked = find_vehicle(trim(input('lot'))))) {
    array_unshift($lots, $picked);   // a lot that has sold: "Make the invoice" on a won lot lands here
}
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
        if (total) total.textContent = reg ? 'Registration deposit (R)' : (kind.value === 'purchase' ? 'Winning bid (R): premium, fee and VAT are added' : 'Total price (R)');
        var due = document.querySelector('label[for="deposit_amount"]');
        if (due) due.textContent = kind.value === 'purchase' ? 'Amount due now (R): leave empty for the full total' : 'Reservation amount (R)';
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
    <form method="post" id="inv-bulk" class="row" style="gap:10px;flex-wrap:wrap;align-items:center;margin-bottom:1rem">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="delete_ticked">
        <input type="hidden" name="confirm_word" value="">
        <input type="hidden" name="status_filter" value="<?= e($filter === 'all' ? '' : $filter) ?>">
        <?php if (isset($desk)): ?><input type="hidden" name="kind_filter" value="<?= e($desk === 'all' ? '' : $desk) ?>"><?php endif; ?>
        <label style="display:inline-flex;gap:6px;align-items:center;cursor:pointer"><input type="checkbox" data-inv-all> <strong>Tick all on this page</strong></label>
        <button class="btn btn-outline btn-sm danger" type="button" data-inv-bulk><i class="fa-regular fa-trash-can"></i> Delete ticked (<span data-inv-count>0</span>)</button>
        <span class="help">Tick the invoices you want gone, then press Delete ticked.</span>
    </form>
    <table class="table">
        <thead><tr><th></th><th>Invoice</th><th>Buyer</th><th>Vehicle</th><th>Money</th><th>Status</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($invoices as $row): ?>
            <?php $hasMoney = invoice_has_money($row); ?>
            <tr>
                <td><input type="checkbox" name="ids[]" value="<?= (int) $row['id'] ?>" form="inv-bulk" data-inv-tick data-money="<?= $hasMoney ? '1' : '0' ?>" aria-label="Tick invoice <?= e($row['invoice_number']) ?>"></td>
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
                    <?php if ($rowSlip = invoice_slip((int) $row['id'])): ?><br><span class="help"><strong><i class="fa-solid fa-receipt"></i> <?= ['pending' => 'Slip received', 'approved' => 'Slip approved', 'declined' => 'Slip declined'][$rowSlip['status']] ?? 'Slip' ?></strong>
                        <?= e(format_datetime($rowSlip['at'], 'j M, H:i')) ?><?= $rowSlip['amount'] ? ' · ' . e(format_rand((float) $rowSlip['amount'])) : '' ?><?= $rowSlip['status'] === 'declined' && $rowSlip['note'] !== '' ? '<br>' . e($rowSlip['note']) : '' ?></span><?php endif; ?>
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
                            <button class="btn btn-outline btn-sm" name="action" value="cancelled" data-inv-cancel="<?= e($row['invoice_number']) ?>">Cancel</button>
                        <?php endif; ?>
                        <?php if ($row['status'] === 'sent' || ($row['status'] === 'deposit_paid' && (float) $row['balance'] > 0 && $row['kind'] === 'purchase')): ?>
                            <button class="btn btn-outline btn-sm" name="action" value="remind_email" title="A gentle reminder tailored to this invoice"><i class="fa-solid fa-envelope"></i> Remind</button>
                            <button class="btn btn-sm" style="background:#25d366;color:#fff;border-color:#25d366" name="action" value="remind_wa" formtarget="_blank"><i class="fa-brands fa-whatsapp"></i> Remind</button>
                        <?php endif; ?>
                        <?php if ($rowSlip): ?>
                            <a class="btn btn-outline btn-sm" href="<?= e(url('admin/proof.php', ['invoice' => $row['id']])) ?>" target="_blank"><i class="fa-solid fa-receipt"></i> View slip</a>
                            <?php if ($rowSlip['status'] === 'pending'): ?>
                                <button class="btn btn-brand btn-sm" name="action" value="slip_approve" data-confirm="Approve this slip and mark invoice <?= e($row['invoice_number']) ?> as paid?"><i class="fa-solid fa-check"></i> Approve slip</button>
                                <button class="btn btn-outline btn-sm danger" name="action" value="slip_decline" data-inv-slip-decline="<?= e($row['invoice_number']) ?>">Decline slip</button>
                            <?php endif; ?>
                        <?php endif; ?>
                        <input type="hidden" name="confirm_word" value=""><input type="hidden" name="cancel_reason" value=""><input type="hidden" name="slip_reason" value="">
                        <button class="btn btn-outline btn-sm danger" name="action" value="delete" data-inv-delete="<?= e($row['invoice_number']) ?>" data-money="<?= $hasMoney ? '1' : '0' ?>" data-status="<?= e(INVOICE_STATUSES[$row['status']] ?? $row['status']) ?>"><i class="fa-regular fa-trash-can"></i> Delete</button>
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
        <?php if (!$invoices): ?><tr><td colspan="7" class="text-muted">No invoices yet.</td></tr><?php endif; ?>
        </tbody>
    </table>
    <p class="help mt-1 mb-0">The buyer opens their invoice with the link in the email — no account needed — and
       uploads proof of payment against it. Anything they send lands in <strong>Admin → Payments</strong>.</p>
    <p class="help mt-1 mb-0"><strong>Delete</strong> is on every invoice. One with money on it (paid, reservation paid, or a payment moved)
       asks you to type DELETE first. To clear several, tick them and press <strong>Delete ticked</strong>.
       <strong>Cancel</strong> asks for a reason and emails it to the client.</p>
    <script>
    // Invoices: Delete on every row, and Delete ticked. Money on an invoice means DELETE must be typed.
    (function () {
        var ticks = function () { return Array.prototype.slice.call(document.querySelectorAll('[data-inv-tick]')); };
        var count = document.querySelector('[data-inv-count]');
        var all = document.querySelector('[data-inv-all]');
        var sync = function () { if (count) count.textContent = ticks().filter(function (t) { return t.checked; }).length; };
        document.addEventListener('change', function (e) {
            if (e.target === all) ticks().forEach(function (t) { t.checked = all.checked; });
            if (e.target === all || e.target.matches('[data-inv-tick]')) sync();
        });
        document.addEventListener('click', function (e) {
            var no = e.target.closest('[data-inv-slip-decline]');
            if (no) {
                var reason = window.prompt('Decline the slip on invoice ' + no.dataset.invSlipDecline + '?\n\nType the reason. The client is emailed it so they can send the right slip.');
                if (reason === null || reason.trim() === '') { e.preventDefault(); if (reason !== null) window.alert('Not declined: a reason is needed.'); return; }
                no.form.querySelector('input[name="slip_reason"]').value = reason.trim();
                return;
            }
            var stop = e.target.closest('[data-inv-cancel]');
            if (stop) {
                var why = window.prompt('Cancel invoice ' + stop.dataset.invCancel + '?\n\nType the reason. It is saved on the invoice and emailed to the client.\nLeave it empty and press OK to cancel without an email.');
                if (why === null) { e.preventDefault(); return; }
                stop.form.querySelector('input[name="cancel_reason"]').value = why.trim();
                return;
            }
            var one = e.target.closest('[data-inv-delete]');
            if (one) {
                var word = one.form.querySelector('input[name="confirm_word"]');
                if (one.dataset.money === '1') {
                    var typed = window.prompt('Invoice ' + one.dataset.invDelete + ' (' + one.dataset.status + ') has money on it.\nDeleting it removes the record of that payment and cannot be undone.\n\nType DELETE in capitals to delete it.');
                    if (typed === null || typed.trim() !== 'DELETE') { e.preventDefault(); if (typed !== null) window.alert('Not deleted: the word was not DELETE.'); return; }
                    word.value = 'DELETE';
                } else if (!window.confirm('Delete invoice ' + one.dataset.invDelete + ' (' + one.dataset.status + ') for good?')) {
                    e.preventDefault();
                }
                return;
            }
            var bulk = e.target.closest('[data-inv-bulk]');
            if (!bulk) return;
            var picked = ticks().filter(function (t) { return t.checked; });
            var money = picked.filter(function (t) { return t.dataset.money === '1'; }).length;
            if (!picked.length) { window.alert('Nothing is ticked yet. Tick the invoices you want gone, then press the button again.'); return; }
            var form = document.getElementById('inv-bulk');
            var word = form.querySelector('input[name="confirm_word"]');
            word.value = '';
            if (money) {
                var typed = window.prompt(picked.length + ' ticked, and ' + money + ' of them ' + (money === 1 ? 'has' : 'have') + ' money on ' + (money === 1 ? 'it' : 'them') + '.\n\nType DELETE in capitals to delete all ' + picked.length + '.\nLeave it empty and press OK to delete only the ' + (picked.length - money) + ' with no money.');
                if (typed === null) return;
                if (typed.trim() === 'DELETE') word.value = 'DELETE';
                else if (typed.trim() !== '') { window.alert('Nothing deleted: the word was not DELETE.'); return; }
                else if (picked.length === money) { window.alert('Nothing deleted: every ticked invoice has money on it.'); return; }
            } else if (!window.confirm('Delete ' + picked.length + ' ticked invoice' + (picked.length === 1 ? '' : 's') + ' for good? This cannot be undone.')) {
                return;
            }
            form.submit();
        });
        sync();
    })();
    </script>
</div>

<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
