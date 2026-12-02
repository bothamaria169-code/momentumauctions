<?php
/**
 * Auction calculator — what a lot actually costs once the auction fees and VAT are on.
 *
 * A buyer who bids R200 000 does not pay R200 000, and the time to find that out is
 * before the hammer, not when the invoice arrives. It sits in the modal on a lot page
 * and on the bidder's dashboard, which is why it lives in one file.
 *
 * Optional variables before including:
 *   $calc_bid     float   the bid to start from (a lot's asking bid, say)
 *   $calc_intro   string  the line above the fields, '' for none
 *   $calc_note    bool    show the "estimate only" line (default true)
 *
 * The arithmetic lives in assets/js/main.js, keyed off [data-auction-calc].
 */
$calc_bid = isset($calc_bid) ? max(0.0, (float) $calc_bid) : 0.0;
$calc_intro ??= 'Put in what you plan to bid and see what the invoice comes to.';
$calc_note = !isset($calc_note) || $calc_note;
$calc_id = 'ac' . substr(md5((string) mt_rand()), 0, 6);
?>
<div class="finance-calc" data-auction-calc
     data-premium="<?= e((string) buyers_premium_rate()) ?>"
     data-admin-fee="<?= e((string) admin_fee()) ?>"
     data-vat="<?= e((string) VAT_RATE) ?>">
    <?php if ($calc_intro !== ''): ?>
        <p class="text-muted"><?= e($calc_intro) ?></p>
    <?php endif; ?>
    <div class="field">
        <label for="<?= $calc_id ?>-bid">Your bid (R)</label>
        <input class="input" id="<?= $calc_id ?>-bid" data-calc-bid type="number" min="0" step="1000" value="<?= (int) $calc_bid ?>">
    </div>
    <label class="check mt-1">
        <input type="checkbox" data-calc-vat-toggle checked>
        <span>Add VAT (<?= (int) round(VAT_RATE * 100) ?>%)</span>
    </label>
    <div class="calc-out mt-2">
        <?php if (buyers_premium_rate() > 0): ?>
            <div class="calc-row">
                <span>Buyer's premium (<?= e(buyers_premium_label()) ?>)</span>
                <span data-calc-premium>&mdash;</span>
            </div>
        <?php endif; ?>
        <?php if (admin_fee() > 0): ?>
            <div class="calc-row"><span>Admin fee</span><span data-calc-admin>&mdash;</span></div>
        <?php endif; ?>
        <div class="calc-row"><span>Subtotal</span><span data-calc-subtotal>&mdash;</span></div>
        <div class="calc-row"><span>VAT</span><span data-calc-vat>&mdash;</span></div>
        <div class="calc-row total"><span>Estimated total</span><span data-calc-total>&mdash;</span></div>
    </div>
    <?php if ($calc_note): ?>
        <p class="help mt-1 mb-0">An estimate. Your invoice from <?= e(COMPANY_LEGAL_NAME) ?> is the final word, and
           licensing, roadworthy and delivery are not in this figure.</p>
    <?php endif; ?>
</div>
