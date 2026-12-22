<?php
/**
 * The in-house finance and Cash Deal invoices, in the client-facing layout: bill-to and dates, the
 * vehicle banner, the line, the balance due, the four next steps, banking details and terms.
 * Included by invoice.php for kinds 'finance' and 'pre_auction' (Cash Deal commitment, and the
 * Cash Deal balance after the test drive); $invoice, $bank, $statusClass come from there.
 * Prints cleanly to A4 (Print or save as PDF).
 */
require_once __DIR__ . '/invoice-styled-data.php';
extract(invoice_styled_data($invoice));
?>
<div class="fin-inv mi-inv<?= $finPaid ? ' is-paid' : '' ?><?= $finIsBuyNow ? ' is-buynow' : '' ?>">
    <header class="mi-band">
        <div class="mi-band-brand">
            <img src="<?= asset('img/momentum-logo-white.png') ?>" alt="<?= e(SITE_NAME) ?>" width="171" height="60">
        </div>
        <div class="mi-band-title">
            <span><?= e($finCfg['title']) ?></span>
            <strong><?= e($invoice['invoice_number']) ?></strong>
            <em class="status-tag <?= $statusClass ?>"><?= e(INVOICE_STATUSES[$invoice['status']] ?? $invoice['status']) ?></em>
        </div>
    </header>
    <div class="mi-from">
        <strong><?= e(COMPANY_LEGAL_NAME) ?></strong>
        <span><?= e(COMPANY_REGISTRATION) ?></span>
        <span><?= e(COMPANY_ADDRESS) ?></span>
        <span><?= e(COMPANY_PHONE) ?> · <?= e(company_email()) ?></span>
    </div>

    <div class="mi-strip">
        <div class="mi-strip-bill">
            <span class="fin-inv-label">Bill to</span>
            <strong><?= e($invoice['buyer_name']) ?></strong>
            <small><?= e(implode(' · ', array_filter([(string) $invoice['buyer_phone'], (string) $invoice['buyer_email']]))) ?></small>
        </div>
        <div><span class="fin-inv-label">Invoice date</span><strong><?= e(date('j M Y', $finIssued)) ?></strong></div>
        <?php if ($finDue): ?><div><span class="fin-inv-label">Due date</span><strong class="is-due"><?= e(date('j M Y', $finDue)) ?></strong></div><?php endif; ?>
        <div><span class="fin-inv-label">Payment reference</span><strong><?= e(invoice_payment_reference($invoice)) ?></strong></div>
    </div>
    <p class="mi-terms-line"><?= $finDays ? 'Payable by EFT within ' . $finDays . ' day' . ($finDays === 1 ? '' : 's') . ' — ' . e($finCfg['held']) : 'Payable by EFT' ?></p>

    <section class="mi-vehicle">
        <?php if ($finPhotos): ?>
            <div class="mi-vehicle-photos mi-photos-<?= count($finPhotos) ?>"><?php foreach ($finPhotos as $src): ?><img src="<?= e($src) ?>" alt="" loading="eager"><?php endforeach; ?></div>
        <?php endif; ?>
        <div class="mi-vehicle-text">
            <span class="fin-inv-label"><?= $finIsBuyNow ? 'Cash Deal · reserved at the opening bid' : 'Vehicle' ?></span>
            <h2><?= e($finTitle) ?></h2>
            <?php if ($finPills): ?><div class="fin-inv-pills"><?php foreach ($finPills as $pill): ?><span><?= e($pill) ?></span><?php endforeach; ?></div><?php endif; ?>
        </div>
    </section>

    <?php if (!empty($finCfg['privileges'])): ?>
        <div class="fin-inv-perks mi-perks"><?php foreach ($finCfg['privileges'] as [$icon, $head, $text]): ?>
            <div><i class="fa-solid <?= e($icon) ?>"></i><strong><?= e($head) ?></strong><span><?= e($text) ?></span></div>
        <?php endforeach; ?></div>
    <?php endif; ?>

    <div class="mi-money">
        <table class="fin-inv-table mi-lines">
            <thead><tr><th>Description</th><th class="c">Qty</th><th class="r">Amount (ZAR)</th></tr></thead>
            <tbody><tr>
                <td><strong><?= e($finCfg['line']) ?></strong>
                    <span><?= e($finIsBuyNow ? $finCfg['note'] : (trim((string) $invoice['notes']) ?: $finCfg['note'])) ?></span>
                    <?php if (!empty($invoice['slug'])): ?><a class="fin-inv-link" href="<?= url('vehicle.php', ['slug' => $invoice['slug']]) ?>">See the vehicle and its photos</a><?php endif; ?></td>
                <td class="c">1</td>
                <td class="r"><?= e($finRand($finDeposit)) ?></td>
            </tr></tbody>
        </table>
        <div class="mi-totals">
            <table class="fin-inv-summary">
                <?php foreach ($finCfg['rows'] as $row): ?>
                    <tr><td><?= !empty($row[2]) ? '<strong>' . e($row[0]) . '</strong>' : e($row[0]) ?></td>
                        <td><?= ($row[1] < 0 ? '– ' : '') . (!empty($row[2]) ? '<strong>' . e($finRand(abs($row[1]))) . '</strong>' : e($finRand(abs($row[1])))) ?></td></tr>
                <?php endforeach; ?>
            </table>
            <div class="fin-inv-due mi-due">
                <span><?= $finPaid ? 'Payment received' : 'Balance due' ?></span>
                <strong><?= $finPaid ? e($finRand($finDeposit)) : 'ZAR ' . e(number_format($finDeposit, 2, '.', ' ')) ?></strong>
            </div>
        </div>
    </div>

    <?php if (($finRefund = invoice_refund_note($invoice)) !== ''): ?>
        <p class="fin-inv-refund mi-refund"><i class="fa-solid fa-rotate-left"></i> <?= e($finRefund) ?></p>
    <?php endif; ?>

    <h3 class="mi-h">What happens next</h3>
    <ol class="mi-timeline">
        <?php foreach ($finCfg['steps'] as $i => $step): [$head, $text] = $step; ?>
            <li<?= !empty($step[2]) ? ' class="is-done"' : '' ?>><b><?= !empty($step[2]) ? '✓' : $i + 1 ?></b><div><strong><?= e($head) ?></strong><span><?= e($text) ?></span></div></li>
        <?php endforeach; ?>
    </ol>

    <div class="mi-cols">
        <div class="mi-bankbox">
            <h3 class="mi-h">Banking details</h3>
            <table class="fin-inv-bank">
                <?php foreach ($bank as $label => $value): ?><tr><th><?= e($label) ?></th><td><?= e($value) ?></td></tr><?php endforeach; ?>
                <tr><th>Reference</th><td><?= e(invoice_payment_reference($invoice)) ?></td></tr>
            </table>
        </div>
        <div>
            <h3 class="mi-h">Terms</h3>
            <ol class="fin-inv-terms">
                <?php foreach ($finCfg['terms'] as $term): ?><li><?= e($term) ?></li><?php endforeach; ?>
            </ol>
        </div>
    </div>

    <?php if (($sig = invoice_signature()) !== ''): ?>
        <div class="invoice-signature" style="padding:0 1.5rem 1rem">
            <img src="<?= e(url($sig)) ?>" alt="Authorised signature" style="max-height:70px;max-width:220px;display:block">
            <span style="border-top:1px solid #c9d1cc;display:inline-block;padding-top:4px;min-width:200px;font-size:.8rem;color:#5f6b64">Authorised signature · <?= e(COMPANY_LEGAL_NAME) ?></span>
        </div>
    <?php endif; ?>

    <footer class="mi-foot">Thank you for choosing <?= e(SITE_NAME) ?> <i>·</i> <?= e(COMPANY_LEGAL_NAME) ?> <i>·</i> <?= e($finSite) ?></footer>
</div>
