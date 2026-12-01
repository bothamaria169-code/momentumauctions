<?php
/**
 * The in-house finance and Pre-Auction invoices, in the client-facing layout: bill-to and dates, the
 * vehicle banner, the line, the balance due, the four next steps, banking details and terms.
 * Included by invoice.php for kinds 'finance' and 'pre_auction' (Pre-Auction commitment, and the
 * Pre-Auction balance after the test drive); $invoice, $bank, $statusClass come from there.
 * Prints cleanly to A4 (Print or save as PDF).
 */
require_once __DIR__ . '/invoice-styled-data.php';
extract(invoice_styled_data($invoice));
?>
<div class="fin-inv<?= $finPaid ? ' is-paid' : '' ?><?= $finIsBuyNow ? ' is-buynow' : '' ?>">
    <div class="fin-inv-top">
        <div class="fin-inv-brand">
            <img src="<?= asset('img/momentum-quote-logo.png') ?>" alt="<?= e(SITE_NAME) ?>" width="64" height="64">
            <div>
                <strong><?= e(COMPANY_LEGAL_NAME) ?></strong>
                <span><?= e(COMPANY_REGISTRATION) ?></span>
                <span><?= e(COMPANY_ADDRESS) ?></span>
                <span><?= e(COMPANY_PHONE) ?> · <?= e(company_email()) ?></span>
            </div>
        </div>
        <div class="fin-inv-title">
            <span><?= e($finCfg['title']) ?></span>
            <strong><?= e($invoice['invoice_number']) ?></strong>
            <em class="status-tag <?= $statusClass ?>"><?= e(INVOICE_STATUSES[$invoice['status']] ?? $invoice['status']) ?></em>
        </div>
    </div>

    <div class="fin-inv-boxes">
        <div class="fin-inv-box is-gold">
            <span class="fin-inv-label">Bill to</span>
            <strong class="fin-inv-big"><?= e($invoice['buyer_name']) ?></strong>
            <span class="fin-inv-sub">Payment reference: <strong><?= e(invoice_payment_reference($invoice)) ?></strong></span>
            <span class="fin-inv-sub"><?= e(implode(' · ', array_filter([(string) $invoice['buyer_phone'], (string) $invoice['buyer_email']]))) ?></span>
        </div>
        <div class="fin-inv-box is-green">
            <div class="fin-inv-dates">
                <div><span class="fin-inv-label">Invoice date</span><strong class="fin-inv-big"><?= e(date('Y/m/d', $finIssued)) ?></strong></div>
                <?php if ($finDue): ?><div><span class="fin-inv-label">Due date</span><strong class="fin-inv-big is-due"><?= e(date('Y/m/d', $finDue)) ?></strong></div><?php endif; ?>
            </div>
            <span class="fin-inv-sub"><?= $finDays ? 'Payable by EFT within ' . $finDays . ' day' . ($finDays === 1 ? '' : 's') . ' — ' . $finCfg['held'] : 'Payable by EFT' ?></span>
        </div>
    </div>

    <div class="fin-inv-vehicle">
        <span class="fin-inv-label"><?= $finIsBuyNow ? 'Pre-Auction · reserved at the opening bid' : 'Vehicle' ?></span>
        <h2><?= e($finTitle) ?></h2>
        <?php if ($finPills): ?><div class="fin-inv-pills"><?php foreach ($finPills as $pill): ?><span><?= e($pill) ?></span><?php endforeach; ?></div><?php endif; ?>
    </div>

    <?php if ($finPhotos): ?>
        <div class="fin-inv-photos fin-inv-photos-<?= count($finPhotos) ?>"><?php foreach ($finPhotos as $src): ?><img src="<?= e($src) ?>" alt="" loading="eager"><?php endforeach; ?></div>
    <?php endif; ?>
    <?php if (!empty($finCfg['privileges'])): ?>
        <div class="fin-inv-perks"><?php foreach ($finCfg['privileges'] as [$icon, $head, $text]): ?>
            <div><i class="fa-solid <?= e($icon) ?>"></i><strong><?= e($head) ?></strong><span><?= e($text) ?></span></div>
        <?php endforeach; ?></div>
    <?php endif; ?>

    <table class="fin-inv-table">
        <thead><tr><th>Description</th><th class="c">Qty</th><th class="r">Amount (ZAR)</th></tr></thead>
        <tbody><tr>
            <td><strong><?= e($finCfg['line']) ?></strong>
                <span><?= e($finIsBuyNow ? $finCfg['note'] : (trim((string) $invoice['notes']) ?: $finCfg['note'])) ?></span>
                <?php if (!empty($invoice['slug'])): ?><a class="fin-inv-link" href="<?= url('vehicle.php', ['slug' => $invoice['slug']]) ?>">See the vehicle and its photos</a><?php endif; ?></td>
            <td class="c">1</td>
            <td class="r"><?= e($finRand($finDeposit)) ?></td>
        </tr></tbody>
    </table>

    <div class="fin-inv-totals">
        <table class="fin-inv-summary">
            <?php foreach ($finCfg['rows'] as $row): ?>
                <tr><td><?= !empty($row[2]) ? '<strong>' . e($row[0]) . '</strong>' : e($row[0]) ?></td>
                    <td><?= ($row[1] < 0 ? '– ' : '') . (!empty($row[2]) ? '<strong>' . e($finRand(abs($row[1]))) . '</strong>' : e($finRand(abs($row[1])))) ?></td></tr>
            <?php endforeach; ?>
        </table>
        <div class="fin-inv-due">
            <span><?= $finPaid ? 'Payment received' : 'Balance due' ?></span>
            <strong><?= $finPaid ? e($finRand($finDeposit)) : 'ZAR ' . e(number_format($finDeposit, 2, '.', ' ')) ?></strong>
        </div>
    </div>

    <?php if (($finRefund = invoice_refund_note($invoice)) !== ''): ?>
        <p class="fin-inv-refund"><i class="fa-solid fa-rotate-left"></i> <?= e($finRefund) ?></p>
    <?php endif; ?>
    <h3 class="fin-inv-h">What happens next</h3>
    <div class="fin-inv-steps is-<?= count($finCfg['steps']) ?>">
        <?php foreach ($finCfg['steps'] as $i => $step): [$head, $text] = $step; ?>
            <div<?= !empty($step[2]) ? ' class="is-done"' : '' ?>><b><?= !empty($step[2]) ? '✓' : $i + 1 ?></b><strong><?= e($head) ?></strong><span><?= e($text) ?></span></div>
        <?php endforeach; ?>
    </div>

    <div class="fin-inv-cols">
        <div>
            <h3 class="fin-inv-h">Banking details</h3>
            <table class="fin-inv-bank">
                <?php foreach ($bank as $label => $value): ?><tr><th><?= e($label) ?></th><td><?= e($value) ?></td></tr><?php endforeach; ?>
                <tr><th>Reference</th><td><?= e(invoice_payment_reference($invoice)) ?></td></tr>
            </table>
        </div>
        <div>
            <h3 class="fin-inv-h">Terms</h3>
            <ol class="fin-inv-terms">
                <?php foreach ($finCfg['terms'] as $term): ?><li><?= e($term) ?></li><?php endforeach; ?>
            </ol>
        </div>
    </div>

    <div class="fin-inv-foot">Thank you for choosing <?= e(SITE_NAME) ?> <i>|</i> <?= e(COMPANY_LEGAL_NAME) ?> <i>|</i> <?= e($finSite) ?></div>
</div>
