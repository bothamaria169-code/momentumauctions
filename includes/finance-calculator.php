<?php
/**
 * Finance calculator — works out an estimated monthly instalment.
 *
 * Optional variables before including:
 *   $calc_price   float   price to start from (a lot's opening bid, say)
 *   $calc_label   string  what that price is, e.g. "Opening bid"
 *   $calc_lot     string  lot name shown above the calculator
 *   $calc_compact bool    hide the intro line (inside a modal)
 *   $calc_deposit float   deposit to start from (default: 10% of the price)
 *   $calc_rate    float   annual interest rate to start from (default: FINANCE_DEFAULT_RATE)
 *
 * The arithmetic lives in assets/js/main.js, keyed off [data-finance-calc].
 */
$calc_price   = isset($calc_price) ? max(0.0, (float) $calc_price) : 0.0;
$calc_label ??= 'Purchase price';
$calc_lot   ??= '';
$calc_compact = !empty($calc_compact);
$calc_deposit = isset($calc_deposit)
    ? max(0.0, min((float) $calc_deposit, $calc_price ?: (float) $calc_deposit))
    : ($calc_price > 0 ? max(0, floor($calc_price * 0.1 / 500) * 500) : 0);
$calc_rate = isset($calc_rate) ? max(0.0, (float) $calc_rate) : (float) FINANCE_DEFAULT_RATE;
$calc_uid = 'fc' . substr(md5((string) mt_rand()), 0, 6);
?>
<div class="finance-calc" data-finance-calc>
    <?php if (!$calc_compact): ?>
        <p class="text-muted">Enter a price, a deposit and a term to see what the monthly instalment would look like.</p>
    <?php endif; ?>
    <?php if ($calc_lot !== ''): ?>
        <div class="chip mb-0"><i class="fa-solid fa-car-side"></i> <?= e($calc_lot) ?></div>
    <?php endif; ?>
    <div class="form-grid mt-1">
        <div class="field">
            <label for="<?= $calc_uid ?>-price"><?= e($calc_label) ?> (R)</label>
            <input class="input" id="<?= $calc_uid ?>-price" data-calc-price type="number" min="0" step="500" value="<?= (int) $calc_price ?>">
        </div>
        <div class="field">
            <label for="<?= $calc_uid ?>-deposit">Deposit (R)</label>
            <input class="input" id="<?= $calc_uid ?>-deposit" data-calc-deposit type="number" min="0" step="500" value="<?= (int) $calc_deposit ?>">
        </div>
        <div class="field">
            <label for="<?= $calc_uid ?>-term">Repayment term</label>
            <select class="select" id="<?= $calc_uid ?>-term" data-calc-term>
                <?php foreach ([6, 12, 24, 36, 48, 60, 72] as $months): ?>
                    <option value="<?= $months ?>"<?= $months === FINANCE_DEFAULT_TERM ? ' selected' : '' ?>><?= $months ?> months</option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field">
            <label for="<?= $calc_uid ?>-rate">Interest rate (% a year)</label>
            <input class="input" id="<?= $calc_uid ?>-rate" data-calc-rate type="number" min="0" max="40" step="0.25" value="<?= e(rtrim(rtrim(number_format($calc_rate, 2, '.', ''), '0'), '.')) ?>">
        </div>
        <div class="field field-full">
            <label for="<?= $calc_uid ?>-balloon">Balloon / residual at the end (%)</label>
            <input class="input" id="<?= $calc_uid ?>-balloon" data-calc-balloon type="number" min="0" max="45" step="5" value="0">
            <span class="help">Leave at 0 to pay the vehicle off in full over the term.</span>
        </div>
    </div>

    <div class="calc-out mt-2">
        <div class="calc-row total"><span>Estimated monthly instalment</span><span data-calc-monthly>&mdash;</span></div>
        <div class="calc-row"><span>Amount financed</span><span data-calc-financed>&mdash;</span></div>
        <div class="calc-row" data-calc-balloon-row hidden><span>Balloon due at the end</span><span data-calc-balloon-amount>&mdash;</span></div>
        <div class="calc-row"><span>Total interest</span><span data-calc-interest>&mdash;</span></div>
        <div class="calc-row"><span>Total repayable (excluding the deposit)</span><span data-calc-total>&mdash;</span></div>
    </div>

    <p class="help mt-1 mb-0">Estimate only — not a quote or an offer of credit. Your rate, term and instalment are
       confirmed in writing by the lender, or by our team for <a href="<?= url('in-house-finance.php') ?>">in-house finance</a>,
       and exclude licensing, delivery and any auction fees.</p>
</div>
