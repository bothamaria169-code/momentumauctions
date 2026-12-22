<?php
/**
 * Admin → Invoices → Review before sending.
 *
 * Every invoice email goes through here: the admin sees exactly what the client will get
 * (invoice with banking details, invoice only, or banking details only), can correct the
 * name, email, amounts, note and expiry, and only then presses Send.
 *
 *   admin/invoice-review.php?id=12               invoice + banking details
 *   admin/invoice-review.php?id=12&mode=invoice  invoice only
 *   admin/invoice-review.php?id=12&mode=bank     banking details only
 */
require_once dirname(__DIR__) . '/config.php';
$me = require_admin();
$pdo = db();

$id = (int) input('id');
$mode = in_array(input('mode'), ['invoice', 'bank'], true) ? input('mode') : 'invoice_bank';
$back = safe_redirect(input('back'), url('admin/invoices.php'));
$invoice = $id > 0 ? find_invoice($id) : null;
if (!$invoice) {
    flash('error', 'That invoice was not found.');
    redirect(url('admin/invoices.php'));
}
$self = static fn(array $extra = []): string => url('admin/invoice-review.php', ['id' => $id, 'mode' => $extra['mode'] ?? $mode, 'back' => $back]);
$isReg = $invoice['kind'] === 'deposit';
$bankNote = $isReg
    ? 'Please pay the registration deposit of ' . format_rand((float) $invoice['deposit_amount']) . '. Your bidder number is issued as soon as it reflects.'
    : '';

if (is_post()) {
    require_csrf();
    $action = input('action');

    if ($action === 'save') {
        // Corrections before sending. Only invoices not yet paid can change.
        if (!in_array($invoice['status'], ['draft', 'sent', 'expired'], true)) {
            flash('error', 'A paid or cancelled invoice cannot be changed.');
            redirect($self());
        }
        $money = static fn(string $v): float => round((float) preg_replace('/[^\d.]/', '', $v), 2);
        $total = $money(input('total_price'));
        $winBid = $invoice['kind'] === 'purchase' ? invoice_win_bid($id) : 0.0;
        $dueIn = $money(input('deposit_amount'));
        if ($winBid > 0 && $total > 0) {
            // A won lot: the box holds the winning bid, and premium, admin fee and VAT are worked out again.
            $wasFull = (float) $invoice['deposit_amount'] >= (float) $invoice['total_price'];
            $newBid = $total;
            $total = auction_win_charges($newBid)['total'];
            $dueIn = $wasFull && abs($dueIn - (float) $invoice['deposit_amount']) < 0.01 ? $total : $dueIn;
            set_setting('invoice_bid_' . $id, (string) $newBid);
        }
        $due = $isReg ? $total : min($dueIn, $total);   // a registration is paid in one go
        if ($total <= 0 || trim(input('buyer_name')) === '') {
            flash('error', 'The invoice needs a name and a total above R0.');
            redirect($self());
        }
        $expires = strtotime(input('expires_at'));
        $pdo->prepare('UPDATE invoices SET buyer_name = ?, buyer_email = ?, buyer_phone = ?, buyer_id_number = ?, buyer_address = ?, vehicle_summary = ?,
                total_price = ?, deposit_amount = ?, balance = ?, notes = ?, expires_at = ? WHERE id = ?')
            ->execute([
                mb_substr(trim(input('buyer_name')), 0, 150),
                mb_substr(trim(input('buyer_email')), 0, 190) ?: null,
                mb_substr(trim(input('buyer_phone')), 0, 40) ?: null,
                mb_substr(trim(input('buyer_id_number')), 0, 30) ?: null,
                mb_substr(trim(input('buyer_address')), 0, 255) ?: null,
                mb_substr(trim(input('vehicle_summary')), 0, 255) ?: null,
                $total, $due, round($total - $due, 2),
                mb_substr(trim(input('notes')), 0, 500) ?: null,
                $expires ? date('Y-m-d 23:59:00', $expires) : $invoice['expires_at'],
                $id,
            ]);
        flash('success', 'Saved. Check the preview, then send.');
        redirect($self());
    }

    if ($action === 'send') {
        if (!filter_var($invoice['buyer_email'] ?? '', FILTER_VALIDATE_EMAIL)) {
            flash('error', 'Add a valid email address first.');
            redirect($self());
        }
        if (input('checked') !== '1') {
            flash('error', 'Not sent: tick "I have checked this email" first.');
            redirect($self());
        }
        // The office corrected the subject or the wording in the preview: this one email goes out their way.
        $ownSubject = mb_substr(trim(input('mail_subject')), 0, 200);
        $ownHtml = isset($_POST['mail_html']) && is_string($_POST['mail_html']) ? mail_clean_html($_POST['mail_html']) : '';
        $edited = $ownHtml !== '' || ($ownSubject !== '' && $ownSubject !== input('mail_subject_was'));
        if ($edited) {
            mail_override(['subject' => $ownSubject, 'html' => $ownHtml]);
        }
        if ($mode === 'bank') {
            $sent = mail_bank_details_only((string) $invoice['buyer_email'], (string) $invoice['buyer_name'],
                invoice_payment_reference($invoice), mb_substr(trim(input('note', $bankNote)), 0, 500), invoice_link($invoice));
        } else {
            $sent = mail_invoice($invoice, invoice_link($invoice), $mode === 'invoice_bank');
            if (in_array($invoice['status'], ['draft', 'expired'], true)) {
                set_invoice_status($id, 'sent', (int) $me['id']);
            }
        }
        mail_override();   // never left waiting for another email
        flash($sent ? 'success' : 'error', $sent
            ? ($edited ? 'Your wording was used. ' : '') . ($mode === 'bank' ? 'Banking details' : 'Invoice ' . $invoice['invoice_number'] . ($mode === 'invoice_bank' ? ' with banking details' : ''))
                . ' emailed to ' . $invoice['buyer_email'] . '.'
            : 'Not sent: ' . (mail_last_error() !== '' ? mail_last_error() : 'the email did not go out.') . ' Your changes are saved — press Send again, or use WhatsApp below.');
        redirect($sent ? $back : $self());
    }
}

// What the client will receive, built exactly as it will be sent — nothing goes out here.
$note = input('note', $bankNote);
$preview = $mode === 'bank'
    ? mail_preview(fn() => mail_bank_details_only((string) ($invoice['buyer_email'] ?: 'client@example.com'), (string) $invoice['buyer_name'],
        invoice_payment_reference($invoice), $note, invoice_link($invoice)))
    : mail_preview(fn() => mail_invoice(['buyer_email' => $invoice['buyer_email'] ?: 'client@example.com'] + $invoice, invoice_link($invoice), $mode === 'invoice_bank'));
$noBank = $mode !== 'invoice' && bank_details() === [];
$editable = in_array($invoice['status'], ['draft', 'sent', 'expired'], true);

$admin_title = 'Review before sending';
$admin_nav = 'invoices';
$admin_actions = '<a class="btn btn-outline" href="' . e($back) . '"><i class="fa-solid fa-arrow-left"></i> Back</a>';
require APP_ROOT . '/includes/admin-header.php';
?>

<div class="chips-row mb-1">
    <?php foreach (['invoice_bank' => 'Invoice + banking', 'invoice' => 'Invoice only', 'bank' => 'Banking details only'] as $key => $label): ?>
        <a class="cat-pill<?= $mode === $key ? ' active' : '' ?>" href="<?= e($self(['mode' => $key])) ?>"><?= e($label) ?></a>
    <?php endforeach; ?>
</div>

<div class="form-grid review-grid" style="align-items:start">
    <div class="admin-card">
        <h2 class="mb-0"><?= e(INVOICE_KINDS[$invoice['kind']] ?? 'Invoice') ?> <?= e($invoice['invoice_number']) ?></h2>
        <p class="help">Status: <?= e(INVOICE_STATUSES[$invoice['status']] ?? $invoice['status']) ?><?= $isReg ? ' · registration (a bidder number is issued when paid, no Buyer\'s Code)' : '' ?></p>

        <?php if ($editable): ?>
        <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save">
            <div class="form-grid">
                <div class="field"><label>Name</label><input class="input" name="buyer_name" value="<?= e($invoice['buyer_name']) ?>" required></div>
                <div class="field"><label>Email</label><input class="input" type="email" name="buyer_email" value="<?= e((string) $invoice['buyer_email']) ?>"></div>
                <div class="field"><label>Phone</label><input class="input" name="buyer_phone" value="<?= e((string) $invoice['buyer_phone']) ?>"></div>
                <div class="field"><label>Valid until</label><input class="input" type="date" name="expires_at" value="<?= e($invoice['expires_at'] ? date('Y-m-d', strtotime((string) $invoice['expires_at'])) : '') ?>"></div>
                <div class="field"><label>ID or passport</label><input class="input" name="buyer_id_number" maxlength="30" value="<?= e((string) ($invoice['buyer_id_number'] ?? '')) ?>"></div>
                <div class="field field-full"><label>Address</label><input class="input" name="buyer_address" maxlength="255" value="<?= e((string) ($invoice['buyer_address'] ?? '')) ?>"></div>
                <div class="field field-full"><label><?= $isReg ? 'Registration for' : 'Vehicle' ?></label><input class="input" name="vehicle_summary" value="<?= e((string) $invoice['vehicle_summary']) ?>"></div>
                <?php if ($isReg): ?>
                    <div class="field"><label>Registration deposit (R)</label><input class="input" name="total_price" inputmode="decimal" value="<?= e((string) (0 + $invoice['total_price'])) ?>"></div>
                <?php else: ?>
                    <div class="field"><label><?= $invoice['kind'] === 'purchase' ? 'Winning bid (R)' : 'Vehicle price (R)' ?></label><input class="input" name="total_price" inputmode="decimal" value="<?= e((string) (0 + ($invoice['kind'] === 'purchase' && invoice_win_bid($id) > 0 ? invoice_win_bid($id) : $invoice['total_price']))) ?>"><?= $invoice['kind'] === 'purchase' && invoice_win_bid($id) > 0 ? '<span class="help">Premium, admin fee and VAT are added: total ' . e(format_rand((float) $invoice['total_price'])) . '.</span>' : '' ?></div>
                    <div class="field"><label><?= ['finance' => 'Approval deposit (R)', 'purchase' => 'Amount due now (R)'][$invoice['kind']] ?? 'Reservation amount (R)' ?></label><input class="input" name="deposit_amount" inputmode="decimal" value="<?= e((string) (0 + $invoice['deposit_amount'])) ?>"></div>
                <?php endif; ?>
                <div class="field field-full"><label>Note on the invoice</label><textarea class="textarea" name="notes" rows="2"><?= e((string) $invoice['notes']) ?></textarea></div>
            </div>
            <button class="btn btn-outline mt-1" type="submit"><i class="fa-solid fa-floppy-disk"></i> Save changes</button>
        </form>
        <?php endif; ?>

        <hr class="divider">
        <form method="post" action="<?= e($self()) ?>" id="send-form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="send">
            <input type="hidden" name="mail_html" value=""><input type="hidden" name="mail_subject_was" value="<?= e((string) ($preview['subject'] ?? '')) ?>">
            <?php if ($mode === 'bank'): ?>
                <div class="field"><label>Message with the banking details</label>
                    <textarea class="textarea" name="note" rows="2" onchange="location.href='<?= e($self()) ?>&note=' + encodeURIComponent(this.value)"><?= e($note) ?></textarea>
                    <span class="help">Change it and click outside the box to refresh the preview.</span></div>
            <?php endif; ?>
            <?php if ($noBank): ?>
                <p class="callout callout-warn mb-1">No banking details are saved yet. Add them in <a href="<?= url('admin/company.php') ?>#banking">Admin → Company &amp; banking</a> first.</p>
            <?php endif; ?>
            <p class="mb-1">To: <strong><?= e($invoice['buyer_email'] ?: 'no email address') ?></strong></p>
            <label class="check mb-1" style="display:flex;gap:8px;align-items:center"><input type="checkbox" name="checked" value="1" required> <strong>I have checked this email:</strong> the name, the amounts and the wording are right.</label>
            <button class="btn btn-brand btn-lg" type="submit"<?= $noBank || !$invoice['buyer_email'] ? ' disabled' : '' ?>
                    data-confirm="Send this to <?= e((string) $invoice['buyer_email']) ?>?"><i class="fa-solid fa-paper-plane"></i>
                Send <?= e(['invoice_bank' => 'invoice + banking', 'invoice' => 'invoice', 'bank' => 'banking details'][$mode]) ?></button>
            <a class="btn btn-outline btn-lg" href="<?= e(url('invoice.php', ['n' => $invoice['invoice_number'], 't' => $invoice['access_token']])) ?>" target="_blank"><i class="fa-solid fa-eye"></i> The invoice page they'll open</a>
            <?php if (!empty($invoice['buyer_phone'])): ?>
                <a class="btn btn-whatsapp btn-lg" target="_blank" rel="noopener" title="Send the invoice link on WhatsApp instead (or as well)"
                   href="<?= e(wa_to((string) $invoice['buyer_phone'], 'Good day ' . (explode(' ', trim((string) $invoice['buyer_name']))[0] ?: '') . ', here is your ' . SITE_NAME . ' invoice ' . $invoice['invoice_number']
                       . ' (' . format_rand((float) $invoice['deposit_amount']) . ' due). It shows our banking details and your payment reference: ' . invoice_link($invoice)
                       . ' Please pay only into the account on the invoice.')) ?>"><i class="fa-brands fa-whatsapp"></i> WhatsApp the link</a>
            <?php endif; ?>
            <a class="btn btn-outline btn-lg" href="<?= e(url('invoice.php', ['n' => $invoice['invoice_number'], 't' => $invoice['access_token'], 'pdf' => 1, 'dl' => 1])) ?>"><i class="fa-solid fa-file-pdf"></i> Download PDF</a>
            <?= invoice_share_button((int) $invoice['id'], 'Share PDF (WhatsApp)') ?>
            <p class="help mt-1 mb-0">On your phone, <strong>Share PDF</strong> attaches the invoice PDF — choose WhatsApp and the client. On a computer it downloads the PDF and opens their WhatsApp chat — drop the file in.</p>
        </form>
    </div>

    <div class="admin-card">
        <h2 class="mb-0">What the client receives</h2>
        <div class="field"><label for="mail_subject">Subject</label>
            <input class="input" id="mail_subject" name="mail_subject" form="send-form" maxlength="200" value="<?= e((string) ($preview['subject'] ?? '')) ?>"></div>
        <p class="mt-1 mb-1">
            <button class="btn btn-outline btn-sm" type="button" data-mail-edit><i class="fa-solid fa-pen"></i> Edit the wording</button>
            <button class="btn btn-outline btn-sm" type="button" data-mail-reset hidden><i class="fa-solid fa-rotate-left"></i> Put the original back</button>
            <span class="help" data-mail-hint hidden>Click in the email below and type. Change amounts, names and banking details in the boxes on the left, not here: saving those boxes reloads the email and your wording is lost.</span>
        </p>
        <iframe class="review-mail" title="Email preview" sandbox="allow-same-origin" srcdoc="<?= e((string) ($preview['html'] ?? '<p>No preview available.</p>')) ?>"></iframe>
        <script>
        // Review & send: the office can correct the wording in the preview; what they see is what goes out.
        (function () {
            var frame = document.querySelector('iframe.review-mail'), form = document.getElementById('send-form');
            var edit = document.querySelector('[data-mail-edit]'), reset = document.querySelector('[data-mail-reset]'), hint = document.querySelector('[data-mail-hint]');
            if (!frame || !form || !edit) return;
            var original = frame.getAttribute('srcdoc'), editing = false;
            var on = function () {
                try { frame.contentDocument.designMode = 'on'; } catch (e) { window.alert('This browser cannot edit the preview. The email will go out as shown.'); return; }
                editing = true; frame.style.outline = '2px solid #c8102e'; reset.hidden = false; hint.hidden = false; edit.hidden = true;
                frame.contentWindow.focus();
            };
            edit.addEventListener('click', on);
            reset.addEventListener('click', function () {
                editing = false; frame.setAttribute('srcdoc', original); frame.style.outline = ''; reset.hidden = true; hint.hidden = true; edit.hidden = false;
                form.querySelector('input[name="mail_html"]').value = '';
            });
            form.addEventListener('submit', function () {
                var box = form.querySelector('input[name="mail_html"]');
                box.value = '';
                if (editing) { try { box.value = '<!DOCTYPE html>' + frame.contentDocument.documentElement.outerHTML; } catch (e) { box.value = ''; } }
            });
        })();
        </script>
    </div>
</div>

<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
