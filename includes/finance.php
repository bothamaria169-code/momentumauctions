<?php
/**
 * In-house finance: the rules, the arithmetic and the quotation.
 *
 * We lend against our own stock, with no credit bureau check, so the decision comes down
 * to rules the office sets rather than a score from outside: a vehicle has to be worth at
 * least so much, the deposit has to be at least so much, and the term cannot run past so
 * many months. Those four numbers live in Admin → Email &amp; finance, not in this file, so
 * the office can move them without anyone touching code.
 *
 * Everything here is an estimate until the agreement is signed. That matters legally as
 * well as commercially, so every quotation this file produces says so in as many words.
 */
declare(strict_types=1);

/**
 * The lending rules, as the office has them set.
 *
 * @return array{min_price: float, min_deposit: float, deposit_percent: float, rate: float,
 *               terms: list<int>, valid_days: int, admin_fee: float, max_price: float}
 */
function finance_rules(): array
{
    $number = static fn(string $name, float $fallback): float => (float) (
        trim(setting($name, '')) !== '' ? (float) setting($name) : $fallback
    );

    $terms = array_values(array_filter(array_map(
        static fn($t) => (int) trim((string) $t),
        explode(',', setting('finance_terms', '') ?: '6,12,24,36,48,60')
    ), static fn(int $t): bool => $t >= 3 && $t <= 96));
    sort($terms);

    return [
        // Below this the paperwork costs more than the deal is worth, so we decline.
        'min_price'       => $number('finance_min_price', 65000),
        // The start-up deposit is a share of the price, not a flat figure: ten percent of
        // a R70 000 bakkie and ten percent of a R900 000 truck are very different sums,
        // and the risk scales the same way.
        'deposit_percent' => max(0.0, min(60.0, $number('finance_deposit_percent', 10))),
        // An optional floor underneath that percentage. Left at zero, the percentage
        // governs on its own.
        'min_deposit'     => $number('finance_min_deposit', 0),
        'rate'            => max(0.0, min(60.0, $number('finance_rate', (float) FINANCE_DEFAULT_RATE))),
        'terms'           => $terms ?: [6, 12, 24, 36, 48, 60],
        'valid_days'      => (int) max(1, $number('finance_quote_days', 7)),
        'admin_fee'       => max(0.0, $number('finance_admin_fee', 0)),
        // 0 = no ceiling.
        'max_price'       => max(0.0, $number('finance_max_price', 0)),
    ];
}

/**
 * The monthly instalment on an amortising loan.
 *
 * A balloon (residual) is the part of the capital that is not repaid over the term and
 * falls due at the end, so only the rest is spread across the months.
 */
function finance_instalment(float $principal, float $annualRate, int $months, float $balloonPercent = 0.0): float
{
    $months = max(1, $months);
    $balloon = $principal * max(0.0, min(45.0, $balloonPercent)) / 100;
    $monthlyRate = $annualRate / 100 / 12;

    if ($monthlyRate <= 0.0) {
        return round(($principal - $balloon) / $months + $balloon * 0, 2);
    }

    // Standard annuity, with the balloon discounted back to today so the instalment
    // carries the interest on it but not the capital.
    $factor = (1 + $monthlyRate) ** $months;
    $payment = ($principal - $balloon / $factor) * ($monthlyRate * $factor) / ($factor - 1);
    return round($payment, 2);
}

/**
 * The smallest deposit we will start a finance agreement on at this price: the
 * percentage, or the flat floor if the office has set one and it is higher.
 */
function finance_deposit_for(float $price, ?array $rules = null): float
{
    $rules ??= finance_rules();
    $percent = $price * $rules['deposit_percent'] / 100;
    return round(max($rules['min_deposit'], $percent), 2);
}

/** The minimum deposit as a sentence, for an email or a page. */
function finance_deposit_rule(?array $rules = null): string
{
    $rules ??= finance_rules();
    $percent = rtrim(rtrim(number_format($rules['deposit_percent'], 1, '.', ''), '0'), '.');
    return $rules['min_deposit'] > 0
        ? $percent . '% of the price, and never less than ' . format_rand($rules['min_deposit'])
        : $percent . '% of the price';
}

/**
 * A quotation number that means something at a glance: the date it was issued and a
 * short reference for the vehicle it is for.
 */
function finance_quote_number(string $reference = ''): string
{
    $tail = strtoupper((string) preg_replace('~[^A-Za-z0-9]~', '', $reference));
    $tail = $tail !== '' ? substr($tail, 0, 10) : strtoupper(substr(bin2hex(random_bytes(3)), 0, 5));
    return 'MA-FQ-' . date('Ymd') . '-' . $tail;
}

/**
 * Works out whether we would finance this vehicle, and on what terms.
 *
 * A decline is not a dead end — it comes back with the reason in plain words so the
 * office can tell the customer what would change the answer.
 *
 * @param  array{deposit?: float|null, reference?: string, balloon?: float, rate?: float|null} $options
 * @return array{approved: bool, reason: string, headline: string, price: float, deposit: float,
 *               financed: float, rate: float, admin_fee: float, valid_until: string, number: string,
 *               terms: list<array{months: int, monthly: float, total: float, interest: float}>,
 *               rules: array<string, mixed>}
 */
function finance_quote(float $price, array $options = []): array
{
    $rules = finance_rules();
    $price = round(max(0.0, $price), 2);
    $rate = isset($options['rate']) && $options['rate'] !== null
        ? max(0.0, (float) $options['rate'])
        : $rules['rate'];
    $balloon = max(0.0, min(45.0, (float) ($options['balloon'] ?? 0)));

    $deposit = isset($options['deposit']) && $options['deposit'] !== null && (float) $options['deposit'] > 0
        ? round((float) $options['deposit'], 2)
        : finance_deposit_for($price, $rules);
    $deposit = min($deposit, $price);

    $quote = [
        'approved'    => false,
        'reason'      => '',
        'headline'    => '',
        'price'       => $price,
        'deposit'     => $deposit,
        'financed'    => round(max(0.0, $price - $deposit), 2),
        'rate'        => $rate,
        'admin_fee'   => $rules['admin_fee'],
        'valid_until' => date('Y-m-d', strtotime('+' . $rules['valid_days'] . ' days')),
        'number'      => finance_quote_number((string) ($options['reference'] ?? '')),
        'terms'       => [],
        'rules'       => $rules,
    ];

    // ── The rules, in the order the office would apply them ──
    if ($price <= 0) {
        $quote['reason'] = 'We need the price of the vehicle before we can quote.';
        $quote['headline'] = 'We need a price first';
        return $quote;
    }
    if ($price < $rules['min_price']) {
        $quote['reason'] = 'We finance vehicles from ' . format_rand($rules['min_price'])
            . ' upwards. This one is ' . format_rand($price)
            . ', so it falls below what we can put on a finance agreement. We can still sell it to you '
            . 'for cash, and we would be glad to show you what else is in the yard above that figure.';
        $quote['headline'] = 'Below our finance minimum';
        return $quote;
    }
    if ($rules['max_price'] > 0 && $price > $rules['max_price']) {
        $quote['reason'] = 'We finance in house up to ' . format_rand($rules['max_price'])
            . '. Above that we work with the banks, and our team can arrange that for you.';
        $quote['headline'] = 'Above our in-house ceiling';
        return $quote;
    }
    $minimumDeposit = finance_deposit_for($price, $rules);
    if ($deposit < $minimumDeposit - 0.01) {
        $quote['reason'] = 'Our start-up deposit is ' . finance_deposit_rule($rules)
            . ', which on a vehicle at ' . format_rand($price) . ' comes to '
            . format_rand($minimumDeposit) . '. The deposit on this quotation is '
            . format_rand($deposit) . '. Bring it up to ' . format_rand($minimumDeposit)
            . ' and we can go ahead.';
        $quote['headline'] = 'The deposit is below our minimum';
        return $quote;
    }
    if ($quote['financed'] <= 0) {
        $quote['reason'] = 'The deposit covers the whole price, so there is nothing to finance — '
            . 'this is a cash purchase, which is simpler for everybody.';
        $quote['headline'] = 'Nothing left to finance';
        return $quote;
    }

    // ── Approved: what it costs over each term we offer ──
    foreach ($rules['terms'] as $months) {
        $monthly = finance_instalment($quote['financed'], $rate, $months, $balloon);
        $total = round($monthly * $months + ($quote['financed'] * $balloon / 100), 2);
        $quote['terms'][] = [
            'months'   => $months,
            'monthly'  => $monthly,
            'total'    => $total,
            'interest' => round($total - $quote['financed'], 2),
        ];
    }

    $cheapest = $quote['terms'][count($quote['terms']) - 1]['monthly'] ?? 0.0;
    $quote['approved'] = true;
    $quote['headline'] = 'Approved in principle';
    $quote['reason'] = 'Your deposit of ' . format_rand($deposit) . ' leaves '
        . format_rand($quote['financed']) . ' to finance, from '
        . format_rand($cheapest) . ' a month.';
    return $quote;
}

/**
 * What a customer has to send us before we can finalise an application.
 *
 * Kept here rather than written into each email so the list stays the same wherever it
 * appears — the website, the email and whatever the office prints.
 *
 * @return list<array{0: string, 1: string}> label and why we need it
 */
function finance_documents(): array
{
    return [
        ['A copy of your ID or passport', 'To confirm who you are, as the FICA rules require.'],
        ['Proof of residence, no older than three months', 'A municipal bill, a bank statement or a signed lease.'],
        ['Your three most recent payslips', 'Or six months of bank statements if you work for yourself.'],
        ['Three months of bank statements', 'Stamped by the bank, or downloaded straight from your banking app.'],
        ['A copy of your driving licence', 'Needed before you drive the vehicle off our premises.'],
    ];
}

/**
 * The commitment a buyer puts down to take a lot out of the sale.
 *
 * On a car or a bakkie we ask for the lot in full, because the money moves quickly and
 * the vehicle is easy to resell. Trucks, trailers and plant are a different proposition:
 * the figures are larger, the buyer usually needs time to arrange the rest, and the unit
 * is harder to move if they walk away — so we take a commitment of between 15% and 35%
 * and hold the lot on that. Where in the band depends on the buyer and the unit, which
 * is why it is a range the office picks from rather than one number.
 *
 * @return array{min: float, max: float, default: float, banded: bool}
 */
function commitment_band(array|string|null $vehicleOrCategory = null): array
{
    $category = is_array($vehicleOrCategory)
        ? (string) ($vehicleOrCategory['category'] ?? '')
        : (string) ($vehicleOrCategory ?? '');
    $category = strtolower(trim($category));

    // Pre-Auction on every kind of vehicle: a commitment of 30% to 50% of the price, which the buyer
    // chooses and the office approves (includes/buy-now.php). Settings: commitment_min/max_percent.
    $min = max(1.0, min(100.0, (float) (setting('commitment_min_percent', '') ?: 30)));
    $max = max($min, min(100.0, (float) (setting('commitment_max_percent', '') ?: 50)));
    return [
        'min'     => $min,
        'max'     => $max,
        // The middle of the band, rounded to something an invoice can carry.
        'default' => round(($min + $max) / 2),
        'banded'  => true,
    ];
}

/** The commitment rule as a sentence, for the admin page and for an email. */
function commitment_rule(array|string|null $vehicleOrCategory = null): string
{
    $band = commitment_band($vehicleOrCategory);
    $clean = static fn(float $v): string => rtrim(rtrim(number_format($v, 1, '.', ''), '0'), '.');
    return $band['banded']
        ? $clean($band['min']) . '% to ' . $clean($band['max']) . '% of the price'
        : 'the full price';
}

/**
 * What a Pre-Auction buyer owes, set out line by line.
 *
 * A buyer who has already paid a registration deposit has that taken off, and the office
 * can ask for a share of the balance up front rather than all of it. VAT is worked out on
 * the amount actually being charged.
 *
 * @param  array{deposit_paid?: float, percent?: float, admin_fee?: float, vat?: bool} $options
 * @return array{price: float, deposit_paid: float, balance: float, percent: float, payable: float,
 *               admin_fee: float, vat: float, total: float, lines: list<array{0: string, 1: float}>}
 */
function pre_auction_charges(float $price, array $options = []): array
{
    $price = round(max(0.0, $price), 2);
    $depositPaid = round(max(0.0, (float) ($options['deposit_paid'] ?? 0)), 2);
    $percent = max(1.0, min(100.0, (float) ($options['percent'] ?? 100)));
    $adminFee = round(max(0.0, (float) ($options['admin_fee'] ?? admin_fee())), 2);
    $chargeVat = $options['vat'] ?? true;

    $balance = round(max(0.0, $price - $depositPaid), 2);
    $payable = round($balance * $percent / 100, 2);
    $vat = $chargeVat ? round(($payable + $adminFee) * VAT_RATE, 2) : 0.0;
    $total = round($payable + $adminFee + $vat, 2);

    $lines = [['Purchase price', $price]];
    if ($depositPaid > 0) {
        $lines[] = ['Less: registration deposit already paid', -$depositPaid];
        $lines[] = ['Balance', $balance];
    }
    if ($percent < 100) {
        $lines[] = ['Amount payable now (' . rtrim(rtrim(number_format($percent, 1, '.', ''), '0'), '.') . '% of the balance)', $payable];
    }
    if ($adminFee > 0) {
        $lines[] = ['Administration fee', $adminFee];
    }
    if ($vat > 0) {
        $lines[] = ['VAT at ' . round(VAT_RATE * 100) . '%', $vat];
    }

    return [
        'price'        => $price,
        'deposit_paid' => $depositPaid,
        'balance'      => $balance,
        'percent'      => $percent,
        'payable'      => $payable,
        'admin_fee'    => $adminFee,
        'vat'          => $vat,
        'total'        => $total,
        'lines'        => $lines,
    ];
}
