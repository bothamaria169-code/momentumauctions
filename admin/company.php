<?php
/**
 * Admin → Company & banking. One place for the banking details every invoice, registration
 * and Cash Deal email uses, and for the company details buyers can check us against
 * (includes/company.php). Changing the banking details is logged and emailed to the office.
 */
require_once dirname(__DIR__) . '/config.php';
$me = require_admin();

if (is_post()) {
    require_csrf();
    if (input('action') === 'bank') {
        $changed = bank_details_save($_POST, $me);
        flash('success', $changed
            ? 'Banking details saved (' . implode(', ', array_keys($changed)) . '). Every email and invoice uses them from now on; the office has been emailed about the change.'
            : 'Nothing changed.');
    } elseif (input('action') === 'signature') {
        $done = invoice_signature_store($_FILES['signature'] ?? []);
        flash($done['ok'] ? 'success' : 'error', $done['message']);
    } elseif (input('action') === 'signature_remove') {
        invoice_signature_remove();
        flash('success', 'Signature removed. Invoices no longer show one.');
    } elseif (input('action') === 'verify') {
        foreach (array_keys(company_verify_fields()) as $key) {
            set_setting($key, mb_substr(trim(input($key)), 0, 190));
        }
        flash('success', 'Company details saved. They show in the "Check it\'s really us" box in emails.');
    }
    redirect(url('admin/company.php'));
}

$bank = [];
foreach (BANK_FIELDS as $key => $label) {
    $bank[$key] = setting($key, defined(strtoupper($key)) ? (string) constant(strtoupper($key)) : '');
}
$history = json_decode(setting('bank_history', '[]'), true) ?: [];

$admin_title = 'Company & banking details';
$admin_nav = 'company';
require APP_ROOT . '/includes/admin-header.php';
?>

<div class="form-grid" style="align-items:start">
    <form class="admin-card" method="post" id="banking">
        <?= csrf_field() ?><input type="hidden" name="action" value="bank">
        <h2 class="mb-0"><i class="fa-solid fa-building-columns"></i> Our banking details</h2>
        <p class="help">Used in every invoice, registration and Cash Deal email, on the invoice page and in Banking requests.
            Change them here and they change everywhere at once.</p>
        <div class="form-grid">
            <?php foreach (BANK_FIELDS as $key => $label): ?>
                <div class="field"><label for="b-<?= e($key) ?>"><?= e($label) ?></label>
                    <input class="input" id="b-<?= e($key) ?>" name="<?= e($key) ?>" value="<?= e($bank[$key]) ?>"<?= $key === 'bank_account_number' ? ' inputmode="numeric"' : '' ?>></div>
            <?php endforeach; ?>
        </div>
        <button class="btn btn-brand mt-1" type="submit" data-confirm="Change the banking details on every invoice and email? The office will be emailed about the change.">
            <i class="fa-solid fa-floppy-disk"></i> Save banking details</button>
        <?php if ($history): ?>
            <details class="mt-1"><summary class="help">Change history (<?= count($history) ?>)</summary>
                <ul class="help">
                    <?php foreach ($history as $h): ?>
                        <li><?= e(format_datetime($h['at'], 'j M Y H:i')) ?> by <?= e($h['by']) ?>:
                            <?= e(implode('; ', array_map(static fn($label, $c) => $label . ' ' . $c[0] . ' → ' . $c[1], array_keys($h['changes']), $h['changes']))) ?></li>
                    <?php endforeach; ?>
                </ul>
            </details>
        <?php endif; ?>
    </form>

    <form class="admin-card" method="post">
        <?= csrf_field() ?><input type="hidden" name="action" value="verify">
        <h2 class="mb-0"><i class="fa-solid fa-shield-halved"></i> Company details for verification</h2>
        <p class="help">Shown in a "Check it's really us" box in the registration, Cash Deal, auction-win, invoice, banking and
            Buyer's Code emails, so buyers can confirm they are dealing with the real company before they pay.</p>
        <div class="form-grid">
            <?php foreach (company_verify_fields() as $key => [$label, $default]): ?>
                <div class="field<?= in_array($key, ['verify_head_office', 'verify_yard'], true) ? ' field-full' : '' ?>"><label for="v-<?= e($key) ?>"><?= e($label) ?></label>
                    <input class="input" id="v-<?= e($key) ?>" name="<?= e($key) ?>" value="<?= e(setting($key, $default)) ?>"></div>
            <?php endforeach; ?>
        </div>
        <button class="btn btn-brand mt-1" type="submit"><i class="fa-solid fa-floppy-disk"></i> Save company details</button>
    </form>
</div>

<div class="admin-card" id="signature">
    <h2 class="mb-0"><i class="fa-solid fa-signature"></i> Authorised signature on invoices</h2>
    <p class="help">One picture of the signature, shown at the bottom of every invoice and invoice PDF. PNG, JPG or WebP, up to 500 KB. A PNG or JPG also shows on the PDF.</p>
    <?php $sigNow = invoice_signature(); ?>
    <?php if ($sigNow !== ''): ?>
        <p><img src="<?= e(url($sigNow)) ?>" alt="The signature on invoices now" style="max-height:80px;max-width:260px;background:#fff;border:1px solid #d9dfdb;padding:6px"></p>
    <?php else: ?>
        <p class="text-muted">No signature loaded yet.</p>
    <?php endif; ?>
    <form method="post" enctype="multipart/form-data" class="row" style="gap:10px;flex-wrap:wrap;align-items:center">
        <?= csrf_field() ?><input type="hidden" name="action" value="signature">
        <input class="input" type="file" name="signature" accept="image/png,image/jpeg,image/webp" required style="max-width:20rem">
        <button class="btn btn-brand" type="submit"><i class="fa-solid fa-upload"></i> <?= $sigNow !== '' ? 'Replace the signature' : 'Load the signature' ?></button>
    </form>
    <?php if ($sigNow !== ''): ?>
        <form method="post" class="mt-1"><?= csrf_field() ?><input type="hidden" name="action" value="signature_remove">
            <button class="btn btn-outline btn-sm danger" data-confirm="Remove the signature from every invoice?"><i class="fa-regular fa-trash-can"></i> Remove the signature</button></form>
    <?php endif; ?>
</div>

<div class="admin-card">
    <h2 class="mb-0">How it looks in an email</h2>
    <iframe class="review-mail" title="Preview" sandbox="" style="height:340px" srcdoc="<?= e('<body style="font-family:Arial,sans-serif;margin:12px">' . mail_bank_block('INV-0042') . '</body>') ?>"></iframe>
</div>

<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
