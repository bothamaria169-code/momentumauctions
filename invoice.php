<?php
/**
 * A buyer's own invoice, opened with the link from the email: invoice.php?n=…&t=…
 * No account needed. What it shows depends on the kind (invoice_layout()): a registration
 * shows the deposit and the bidder number; Cash Deal, finance and auction invoices show the
 * vehicle, what is due now, the balance and the Buyer's Code. It also takes the proof of payment.
 */
require_once __DIR__ . '/config.php';

$number = input('n');
$token  = input('t');
if (has_tables('invoices')) {
    expire_old_invoices();
}
$invoice = has_tables('invoices') ? find_invoice_by_token($number, $token) : null;

if (!$invoice) {
    http_response_code(404);
    $page_title = 'Invoice not found';
    require APP_ROOT . '/includes/header.php';
    ?>
    <section class="section">
        <div class="container narrow">
            <div class="empty-state">
                <i class="fa-solid fa-file-circle-question"></i>
                <h3>We cannot find that invoice</h3>
                <p class="text-muted">The link may have been cut in half by your email program. Copy the whole
                   address, or call us on <a href="tel:<?= e(COMPANY_PHONE_INTL) ?>"><?= e(COMPANY_PHONE) ?></a>
                   and we will send it again.</p>
                <a class="btn btn-brand" href="<?= url('contact.php') ?>">Contact us</a>
            </div>
        </div>
    </section>
    <?php
    require APP_ROOT . '/includes/footer.php';
    exit;
}

// The invoice as a PDF file (same link and token), to save or send on WhatsApp.
if (input('pdf') === '1') {
    try {
        $pdfBytes = invoice_pdf($invoice);
    } catch (Throwable $e) {
        error_log('Invoice PDF failed: ' . $e->getMessage());
        http_response_code(500);
        exit('The PDF could not be made right now. Please use Print or save as PDF on the invoice page.');
    }
    header('Content-Type: application/pdf');
    header('Content-Disposition: ' . (input('dl') === '1' ? 'attachment' : 'inline') . '; filename="' . invoice_pdf_name($invoice) . '"');
    header('Content-Length: ' . strlen($pdfBytes));
    header('Cache-Control: private, no-store');
    echo $pdfBytes;
    exit;
}

$user = current_user();
$payer = (int) ($invoice['user_id'] ?: ($user['id'] ?? 0));

if (is_post() && input('action') === 'proof') {
    require_csrf();
    if (in_array($invoice['status'], ['paid', 'cancelled', 'expired'], true)) {
        flash('error', 'This invoice is closed, so it cannot take a slip. Please contact the office.');
    } else {
        $stored = store_payment_proof($_FILES['proof'] ?? [], $payer);   // no account: the slip is kept under 0, against the invoice
        if (isset($stored['error'])) {
            flash('error', $stored['error']);
        } else {
            $payment = [
                'vehicle_id' => $invoice['vehicle_id'],
                'kind'       => $invoice['kind'] === 'deposit' ? 'deposit' : 'purchase',
                'amount'     => input('amount') !== '' ? (float) preg_replace('/[^\d.]/', '', input('amount')) : null,
                'reference'  => input('reference') ?: invoice_payment_reference($invoice),
                'file_path'  => $stored['path'],
                'file_type'  => $stored['type'],
            ];
            $paymentId = $payer > 0 ? create_payment($payer, $payment) : 0;
            invoice_slip_save((int) $invoice['id'], $payment + ['payment_id' => $paymentId]);   // shows on the invoice's row in admin
            if (!$invoice['user_id'] && $payer > 0) {
                db()->prepare('UPDATE invoices SET user_id = ? WHERE id = ?')->execute([$payer, $invoice['id']]);
            }
            $lookup = db()->prepare('SELECT * FROM users WHERE id = ?');
            $lookup->execute([$payer]);
            $owner = $lookup->fetch();
            if ($owner) {
                mail_after_response(static fn() => mail_payment_uploaded($payment, $owner));
            } else {
                $guest = ['first_name' => (string) $invoice['buyer_name'], 'last_name' => '', 'bidder_number' => 'invoice ' . $invoice['invoice_number']];
                mail_after_response(static fn() => mail_payment_uploaded($payment, $guest));
            }
            flash('success', 'Thank you — your slip is with our accounts team. We will confirm it by email.');
        }
    }
    redirect(url('invoice.php', ['n' => $invoice['invoice_number'], 't' => $invoice['access_token']]));
}

$bank = bank_details();
// A registration deposit gives a bidder number, not a Buyer's Code.
$isReg = $invoice['kind'] === 'deposit';
$isFinance = in_array($invoice['kind'], ['finance', 'pre_auction'], true);   // the styled layout: finance and Cash Deal
$layout = invoice_layout($invoice);   // what this kind of invoice says (registration, Cash Deal, finance, auction)
$statusClass = ['draft' => '', 'sent' => 'yellow', 'deposit_paid' => 'navy', 'paid' => 'green',
    'cancelled' => 'red', 'expired' => 'red'][$invoice['status']] ?? '';
$live = !in_array($invoice['status'], ['cancelled', 'expired'], true);
$page_title = 'Invoice ' . $invoice['invoice_number'];
$page_description = 'Your invoice from ' . SITE_NAME . '.';
$body_class = 'has-invoice';
require APP_ROOT . '/includes/header.php';
?>

<section class="section">
    <div class="container narrow">
        <div class="invoice-sheet panel<?= $isFinance ? ' is-finance' : '' ?>">
            <?php if ($isFinance): ?>
                <?php require APP_ROOT . '/includes/invoice-styled.php'; ?>
            <?php else: ?>
            <div class="invoice-head">
                <div>
                    <img src="<?= asset('img/momentum-logo.png') ?>" alt="<?= e(SITE_NAME) ?>" width="193" height="68">
                    <p class="help mb-0">
                        <strong><?= e(COMPANY_LEGAL_NAME) ?></strong><br>
                        <?= e(COMPANY_REGISTRATION) ?><br>
                        <?= e(COMPANY_ADDRESS) ?><br>
                        <?= e(COMPANY_PHONE) ?> &middot; <?= e(company_email()) ?>
                    </p>
                </div>
                <div class="invoice-meta">
                    <h1><?= e($layout['title']) ?></h1>
                    <p class="invoice-number"><?= e($invoice['invoice_number']) ?></p>
                    <span class="status-tag <?= $statusClass ?>"><?= e(INVOICE_STATUSES[$invoice['status']] ?? $invoice['status']) ?></span>
                    <p class="help mb-0">
                        Issued <?= e(format_datetime($invoice['created_at'], 'j F Y')) ?>
                        <?php if ($invoice['expires_at'] && $live && $invoice['status'] !== 'paid'): ?>
                            <br><?= e($layout['until']) ?> <strong><?= e(format_datetime($invoice['expires_at'], 'j F Y')) ?></strong>
                        <?php endif; ?>
                    </p>
                </div>
            </div>

            <div class="invoice-parties">
                <div>
                    <h3><?= e($layout['party']) ?></h3>
                    <p class="mb-0">
                        <strong><?= e($invoice['buyer_name']) ?></strong><br>
                        <?= $invoice['buyer_id_number'] ? 'ID ' . e($invoice['buyer_id_number']) . '<br>' : '' ?>
                        <?= $invoice['buyer_phone'] ? e($invoice['buyer_phone']) . '<br>' : '' ?>
                        <?= $invoice['buyer_email'] ? e($invoice['buyer_email']) . '<br>' : '' ?>
                        <?= $invoice['buyer_address'] ? e($invoice['buyer_address']) : '' ?>
                        <?= !$isReg && $invoice['bidder_number'] ? '<br>Bidder ' . e($invoice['bidder_number']) : '' ?>
                    </p>
                </div>
                <?php if ($layout['code']): ?>
                <div class="buyer-code">
                    <span><?= e($layout['code']['label']) ?></span>
                    <?php if ($layout['code']['value'] !== ''): ?>
                        <strong><?= e($layout['code']['value']) ?></strong>
                        <p class="help mb-0"><?= e($layout['code']['ready']) ?></p>
                    <?php else: ?>
                        <p class="help mb-0"><?= e($layout['code']['pending']) ?></p>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
            </div>

            <table class="table invoice-lines">
                <thead><tr><th>Description</th><th class="right">Amount</th></tr></thead>
                <tbody>
                    <?php foreach ($layout['lines'] as $i => $line): ?>
                        <tr<?= !empty($line[2]) ? ' class="is-due"' : '' ?>>
                            <td>
                                <?= $i === 0 ? '<strong>' . e($line[0]) . '</strong>' : e($line[0]) ?>
                                <?php if ($i === 0 && !$isReg && $invoice['slug']): ?><br><a class="view-all" href="<?= url('vehicle.php', ['slug' => $invoice['slug']]) ?>">See the vehicle and its photos</a><?php endif; ?>
                                <?php if ($i === 0 && $invoice['notes']): ?><br><span class="help"><?= e($invoice['notes']) ?></span><?php endif; ?>
                            </td>
                            <td class="right"><?= $i === 0 || !empty($line[2]) ? '<strong>' . e(format_rand($line[1])) . '</strong>' : e(format_rand($line[1])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if ($isReg): ?>
                        <tr class="is-due"><td><strong>Amount due</strong></td><td class="right"><strong><?= e(format_rand($layout['pay_now'])) ?></strong></td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
            <p class="help"><?= e($layout['note']) ?></p>
            <?php if (($refundNote = invoice_refund_note($invoice)) !== ''): ?><p class="callout callout-ok"><i class="fa-solid fa-rotate-left"></i> <strong><?= e($refundNote) ?></strong></p><?php endif; ?>
            <?php endif; ?>

            <?php if (in_array($invoice['status'], $isReg ? ['deposit_paid', 'paid'] : ['paid'], true)): ?>
                <div class="callout callout-ok">
                    <h3><i class="fa-solid fa-circle-check"></i> <?= $isReg ? 'Registration paid' : 'Paid in full' ?></h3>
                    <p class="mb-0"><?= e($layout['paid']) ?></p>
                </div>
            <?php elseif (($moved = invoice_moved((int) $invoice['id'])) !== null): ?>
                <div class="callout">
                    <h3><i class="fa-solid fa-right-left"></i> Your payment was moved</h3>
                    <p class="mb-0">You switched, so we moved your payment of <strong><?= e(format_rand((float) $moved['amount'])) ?></strong> to invoice <strong><?= e((string) $moved['to']) ?></strong>. This invoice is closed and nothing more is owed on it.
                        <?= (float) $moved['left'] > 0 ? 'The remaining ' . e(format_rand((float) $moved['left'])) . ' is being refunded to you.' : '' ?></p>
                </div>
            <?php elseif (!$live): ?>
                <div class="callout">
                    <h3><?= $invoice['status'] === 'expired' ? 'This invoice has lapsed' : 'This invoice was cancelled' ?></h3>
                    <p class="mb-0"><?= $isReg ? 'We can send you a new registration invoice.' : 'The vehicle may have gone back on auction.' ?> Call us on
                       <a href="tel:<?= e(COMPANY_PHONE_INTL) ?>"><?= e(COMPANY_PHONE) ?></a> and we will check for you.</p>
                </div>
            <?php else: ?>
                <?php if (!$isFinance): ?>
                <div class="invoice-pay">
                    <div>
                        <h3>Where to pay</h3>
                        <table class="table table-plain">
                            <?php foreach ($bank as $label => $value): ?>
                                <tr><th><?= e($label) ?></th><td><?= e($value) ?></td></tr>
                            <?php endforeach; ?>
                            <tr><th>Payment reference</th><td><strong><?= e(invoice_payment_reference($invoice)) ?></strong></td></tr>
                        </table>
                        <p class="help mb-0">We never change our banking details by email. If an email says we have,
                           phone us on <?= e(COMPANY_PHONE) ?> before you pay a cent.</p>
                    </div>
                    <div>
                        <h3>What happens next</h3>
                        <ol class="invoice-steps">
                            <?php foreach ($layout['steps'] as $step): ?><li><?= e($step) ?></li><?php endforeach; ?>
                        </ol>
                    </div>
                </div>
                <?php endif; ?>

                <form class="invoice-proof" method="post" enctype="multipart/form-data">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="proof">
                    <h3>Send your proof of payment</h3>
                    <?php if ($mySlip = invoice_slip((int) $invoice['id'])): ?>
                        <p class="help"><strong><?= ['pending' => 'We have your slip', 'approved' => 'Your payment is confirmed', 'declined' => 'Your slip was not accepted'][$mySlip['status']] ?? 'We have your slip' ?></strong>
                            <?= $mySlip['status'] === 'pending' ? '— sent ' . e(format_datetime($mySlip['at'], 'j M Y, H:i')) . '. Our accounts team will confirm it by email. Send another only if this one was wrong.' : '' ?>
                            <?= $mySlip['status'] === 'declined' ? '— ' . e((string) $mySlip['note']) . ' Please upload the correct one below.' : '' ?></p>
                    <?php endif; ?>
                        <div class="form-grid">
                            <div class="field">
                                <label for="amount">Amount paid (R)</label>
                                <input class="input" id="amount" name="amount" inputmode="decimal" value="<?= e(number_format($layout['pay_now'], 2, '.', '')) ?>">
                            </div>
                            <div class="field">
                                <label for="reference">Reference used</label>
                                <input class="input" id="reference" name="reference" value="<?= e(invoice_payment_reference($invoice)) ?>">
                            </div>
                            <div class="field field-full">
                                <label for="proof">The slip</label>
                                <input class="input" id="proof" name="proof" type="file" accept="image/jpeg,image/png,image/webp,application/pdf" required>
                                <span class="help">A photo or PDF up to 8 MB. Only our accounts team can open it.</span>
                            </div>
                        </div>
                        <button class="btn btn-brand mt-2" type="submit"><i class="fa-solid fa-upload"></i> Upload the slip</button>
                </form>
            <?php endif; ?>

            <?php if (!$isFinance && ($sig = invoice_signature()) !== ''): ?>
                <div class="invoice-signature" style="margin-top:1.25rem">
                    <img src="<?= e(url($sig)) ?>" alt="Authorised signature" style="max-height:70px;max-width:220px;display:block">
                    <span class="help" style="border-top:1px solid #c9d1cc;display:inline-block;padding-top:4px;min-width:200px">Authorised signature · <?= e(COMPANY_LEGAL_NAME) ?></span>
                </div>
            <?php endif; ?>

            <div class="invoice-actions">
                <a class="btn btn-outline" href="<?= e(url('invoice.php', ['n' => $invoice['invoice_number'], 't' => $invoice['access_token'], 'pdf' => 1, 'dl' => 1])) ?>"><i class="fa-solid fa-file-pdf"></i> Download PDF</a>
                <button class="btn btn-outline" type="button" onclick="window.print()"><i class="fa-solid fa-print"></i> Print or save as PDF</button>
                <a class="btn btn-whatsapp" href="<?= e(whatsapp_url('Good day, I have a question about invoice ' . $invoice['invoice_number'] . '.')) ?>" target="_blank" rel="noopener"><i class="fa-brands fa-whatsapp"></i> Ask us on WhatsApp</a>
                <a class="btn btn-outline" href="<?= url('contact.php') ?>">Contact the office</a>
            </div>
        </div>
    </div>
</section>

<?php require APP_ROOT . '/includes/footer.php'; ?>
