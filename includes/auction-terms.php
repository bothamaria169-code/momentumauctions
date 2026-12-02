<?php
/**
 * The fees and deadlines in the auction terms, set in Admin → Fees & terms.
 *
 * They used to be fixed in config.php / .env, which the office cannot reach. Each one is
 * now a setting (terms_<name>) that falls back to the figure below, and the terms page,
 * the auction calculator, the bidder dashboard and pre-auction invoices all read them
 * from here — so changing a fee changes it everywhere at once.
 */

/** name => [default, label, unit, help] */
const AUCTION_TERMS = [
    'admin_fee'           => [2500, 'Admin / documentation fee', 'R per vehicle, excl. VAT', 'Added to every invoice: auction wins and pre-auction sales.'],
    'withdrawal_fee'      => [265, 'Charge deducted from a commitment refund', 'R', 'Kept when a Pre-Auction buyer withdraws after the test drive; the rest of the commitment is refunded.'],
    'buyers_premium'      => [0, 'Buyer\'s premium', '% of the hammer price', '0 = no buyer\'s premium.'],
    'payment_hours'       => [72, 'Pay within', 'hours of the auction closing', 'By EFT. 72 = 3 days. Unpaid after this, the sale can be cancelled.'],
    'collection_days'     => [7, 'Collect within', 'days of paying', 'After this, storage is charged.'],
    'storage_per_day'     => [150, 'Storage after that', 'R per day, excl. VAT', '0 = no storage charge.'],
    'deposit_refund_days' => [5, 'Deposit refunded within', 'working days', 'For bidders who did not win.'],
];

function auction_term(string $name): float
{
    $default = (float) (AUCTION_TERMS[$name][0] ?? 0);
    if (!has_tables('settings')) {
        return $default;
    }
    $saved = setting('terms_' . $name);
    return $saved === '' || !is_numeric($saved) ? $default : max(0.0, (float) $saved);
}

/** Rand, excl. VAT. Replaces the old ADMIN_FEE constant. */
function admin_fee(): float
{
    return auction_term('admin_fee');
}

/** As a fraction: 0.05 = 5 %. Replaces the old BUYERS_PREMIUM_RATE constant. */
function buyers_premium_rate(): float
{
    return auction_term('buyers_premium') / 100;
}

/** "5%" or "2.5%" */
function buyers_premium_label(): string
{
    return rtrim(rtrim(number_format(auction_term('buyers_premium'), 2), '0'), '.') . '%';
}

/** The payment window in words: "3 days" (72 hours), or "36 hours" when it is not whole days. */
function payment_window_label(): string
{
    $hours = auction_term_int('payment_hours');
    if ($hours >= 24 && $hours % 24 === 0) {
        $days = intdiv($hours, 24);
        return $days . ' day' . ($days === 1 ? '' : 's');
    }
    return $hours . ' hours';
}

/** A whole-number term for sentences: "48", "7". */
function auction_term_int(string $name): int
{
    return (int) round(auction_term($name));
}

/**
 * What a winning bid costs: hammer, buyer's premium, admin fee, VAT; less a registration
 * deposit already paid. The same arithmetic as the auction calculator on the lot page.
 *
 * @return array{lines: list<array{0: string, 1: float}>, total: float}
 */
function auction_win_charges(float $bid, float $depositPaid = 0.0): array
{
    $premium = round($bid * buyers_premium_rate(), 2);
    $fee = admin_fee();
    $vat = round(($bid + $premium + $fee) * VAT_RATE, 2);
    $lines = [['Winning bid', $bid]];
    if ($premium > 0) {
        $lines[] = ['Buyer\'s premium (' . buyers_premium_label() . ')', $premium];
    }
    if ($fee > 0) {
        $lines[] = ['Admin / documentation fee', $fee];
    }
    $lines[] = ['VAT at ' . round(VAT_RATE * 100) . '%', $vat];
    if ($depositPaid > 0) {
        $lines[] = ['Less: registration deposit already paid', -$depositPaid];
    }
    return ['lines' => $lines, 'total' => round($bid + $premium + $fee + $vat - $depositPaid, 2)];
}
