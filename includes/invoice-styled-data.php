<?php
/**
 * Everything the styled invoice shows (finance and Pre-Auction): title, vehicle, photos, figures, steps
 * and terms. Shared by the invoice page (includes/invoice-styled.php) and the PDF (invoice_pdf()),
 * so the two always match.
 */

function invoice_styled_data(array $invoice): array
{
    $finVehicle = !empty($invoice['vehicle_id']) ? find_vehicle(null, (int) $invoice['vehicle_id']) : null;
    $finSummary = trim((string) ($invoice['vehicle_summary'] ?? ''));
    $finTitle = trim((string) preg_replace(['~\s+—\s+balance after.*$~u', '~\s*\([^()]*\)$~'], '', $finSummary)) ?: ($finVehicle ? vehicle_title($finVehicle) : 'Your vehicle');
    $finPills = [];
    if ($finVehicle) {
        $finPills = array_values(array_filter([
            (string) ($finVehicle['year'] ?? ''),
            !empty($finVehicle['mileage']) ? format_km($finVehicle['mileage']) : '',
            nice_label((string) ($finVehicle['transmission'] ?? '')),
            nice_label((string) ($finVehicle['fuel_type'] ?? '')),
            nice_label((string) ($finVehicle['body_type'] ?? '')),
            nice_label((string) ($finVehicle['colour'] ?? '')),
            nice_label((string) ($finVehicle['vehicle_condition'] ?? '')),
            !empty($finVehicle['stock_code']) ? 'Stock ' . $finVehicle['stock_code'] : '',
        ], static fn($p) => $p !== '' && $p !== '—'));
    }
    $finIssued = strtotime((string) $invoice['created_at']) ?: time();
    $finDue = !empty($invoice['expires_at']) ? (strtotime((string) $invoice['expires_at']) ?: null) : null;
    $finDays = $finDue ? max(1, (int) round(($finDue - $finIssued) / 86400)) : null;
    $finRand = static fn(float $n): string => 'R' . number_format($n, 2, '.', ' ');
    $finPrice = (float) $invoice['total_price'];
    $finDeposit = (float) $invoice['deposit_amount'];
    $finBalance = (float) $invoice['balance'];
    $finPaid = in_array($invoice['status'], ['deposit_paid', 'paid'], true);
    $finIsBuyNow = $invoice['kind'] === 'pre_auction';
    // Pre-Auction invoices show the vehicle: up to four photos under the banner.
    $finPhotos = [];
    if ($invoice['kind'] === 'pre_auction' && $finVehicle) {
        foreach (array_slice(vehicle_images((int) $finVehicle['id']), 0, 4) as $img) {
            $finPhotos[] = media($img['thumb_path'] ?: $img['path']);
        }
    }
    $finPct = $finPrice > 0 ? (int) round($finDeposit / $finPrice * 100) : 0;
    $finIsBalance = $finIsBuyNow && str_contains($finSummary, 'balance after');
    $finFee = $finIsBuyNow && function_exists('buynow_withdrawal_fee') ? buynow_withdrawal_fee() : 0.0;
    $finHead = defined('COMPANY_HEAD_OFFICE') ? COMPANY_HEAD_OFFICE : 'our head office';
    $finRef = 'EFT with ' . invoice_payment_reference($invoice) . ' as your reference';
    if ($finIsBalance) {
        $finCommitment = preg_match('~balance after your R\s?([\d\s.,]+) commitment~u', $finSummary, $mm) ? (float) preg_replace('~[^\d.]~', '', $mm[1]) : 0.0;
        $finCfg = [
            'title' => 'Pre-Auction balance invoice', 'line' => 'Pre-Auction balance: settle and collect',
            'note'  => 'You inspected and test drove the vehicle and chose to buy it. Your commitment already paid comes off the price.',
            'rows'  => [['Pre-Auction price (opening bid)', $finCommitment + $finDeposit], ['Less commitment already paid', -$finCommitment], ['Balance to pay now', $finDeposit, true]],
            'held'  => 'the vehicle stays reserved for you until then',
            'steps' => [['Pay balance', $finRef], ['Proof of payment', 'Upload it on your Pre-Auction page or send it to us'], ['Paperwork', 'We confirm payment and prepare your documents'], ['Collect', 'Bring your ID and Buyer\'s Code and drive away']],
            'terms' => [
                'This balance is the Pre-Auction price less the commitment you have already paid — nothing has been added. It is not an extra or hidden cost.',
                'Pay within ' . ($finDays ?: 3) . ' days, only into the account on this invoice, and upload your proof of payment on your Pre-Auction page (or email ' . company_email() . ').',
                'The vehicle is released to you once the balance reflects. Collect by appointment with your ID and your Buyer\'s Code — no code, no entry.',
                'If you can no longer go ahead, tell us before the due date so we can discuss your commitment with you.',
            ],
        ];
    } elseif ($finIsBuyNow) {
        $finCfg = [
            'title' => 'Pre-Auction invoice', 'line' => 'Pre-Auction commitment: reserve this vehicle',
            'note'  => ($finPct ? $finPct . '% of the Pre-Auction price. ' : '') . 'Takes the vehicle off the auction and holds it in your name at the opening bid. Deducted from the price — not an extra cost.',
            'rows'  => [['Pre-Auction price (opening bid)', $finPrice], ['Less this commitment' . ($finPct ? ' (' . $finPct . '%)' : ''), -$finDeposit], ['Balance only if you go ahead after your test drive', $finBalance, true]],
            'held'  => 'the vehicle is held for you until then',
            'privileges' => [['fa-tags', 'Opening-bid price', 'A bargain, fixed up front'], ['fa-lock', 'Off the auction', 'Yours alone once paid'],
                             ['fa-magnifying-glass', 'Test drive first', 'Bring a trusted mechanic'], ['fa-rotate-left', 'Not forced to buy', 'Ask for your commitment back']],
            'steps' => [['Approved', 'Your Pre-Auction request and commitment are approved', true], ['Pay commitment', $finRef], ['Buyer\'s Code', 'Vehicle comes off the auction; your code by email'],
                        ['Test drive', 'At our head office by appointment, or on delivery / at the border'], ['Your decision', 'Pay the balance and collect, or ask for your commitment back*']],
            'terms' => [
                'Your commitment' . ($finPct ? ' of ' . $finPct . '%' : '') . ' is part of the Pre-Auction price, not on top of it — there are no hidden costs. It comes straight off the price.',
                'Pay within ' . ($finDays ?: 3) . ' days, only into the account on this invoice, and upload your proof of payment on your Pre-Auction page. Unpaid by the due date, the invoice lapses and the vehicle may go back on auction.',
                'Once your commitment reflects, the vehicle comes off the auction, is reserved in your name, and we email your six-digit Buyer\'s Code.',
                'Viewings and test drives are at our head office, ' . $finHead . ', by appointment with your Buyer\'s Code, or on delivery or at the border if you chose that. No code, no entry or handover; no walk-ins. A trusted mechanic is welcome.',
                '*You are not forced to buy. After your inspection and test drive, pay the balance of ' . format_rand($finBalance) . ' to collect, or ask for your commitment back — it is ' . ($finFee > 0 ? 'refunded less a ' . format_rand($finFee) . ' administration fee' : 'refunded in full') . '.',
            ],
        ];
    } else {
        $finCfg = [
            'title' => 'In-house finance invoice', 'line' => 'Start-up deposit: in-house finance approval',
            'note'  => 'Secures the vehicle in your name and opens your finance approval. Forms part of the price, not an extra cost.',
            'rows'  => [['Vehicle price', $finPrice], ['Less this deposit', -$finDeposit], ['Balance on your finance agreement', $finBalance, true]],
            'held'  => 'the vehicle is held for you until then',
            'steps' => [['Pay deposit', $finRef], ['Approval', 'We check your documents and approve your finance — no credit check'], ['Test drive', 'At our head office, or on delivery / at the border'], ['You decide', 'Sign your agreement and drive away, or withdraw for a refund*']],
            'terms' => ['Upload your proof of payment on your finance page, or email it to ' . company_email() . ' quoting ' . $invoice['invoice_number'] . '.',
                        '*The deposit forms part of the vehicle price. It is refundable until you sign your finance agreement — if you are not satisfied after your test drive and inspection, ask us for it back.'],
        ];
    }
    // Delivery or meet at the border: their choice, the test drive there, the cost and (outside SA) the pay-first rule.
    if ($finHandover = invoice_handover($invoice)) {
        $finWhere = ($finHandover['how'] ?? '') === 'border' ? 'At the border: ' . ($finHandover['place'] ?? '') : 'On delivery: ' . ($finHandover['place'] ?? '');
        foreach ($finCfg['steps'] as $finI => $finStep) {
            if ($finStep[0] === 'Test drive') {
                $finCfg['steps'][$finI][1] = $finWhere . ' — 1 hour 30 minutes to view and test drive';
            }
        }
        array_unshift($finCfg['terms'], invoice_handover_text($finHandover + ['_kind' => (string) $invoice['kind']]));
    } else {
        $finCfg['terms'][] = 'Delivery (free in South Africa) or, outside South Africa, meet us at the border: once you have your Buyer\'s Code we move the vehicle there and you get 1 hour 30 minutes to view and test drive it. SADC clients: your ' . ($finIsBuyNow ? 'commitment' : 'deposit')
            . ' and the delivery or border cost are both paid by EFT before we deliver (no cash); allow 3 to 5 days after payment.';
    }
    // A payment moved here from an earlier invoice (the client switched): shown so the figures add up.
    foreach (invoice_credits((int) $invoice['id']) as $finCredit) {
        if (empty($finCredit['merged'])) {
            array_splice($finCfg['rows'], 1, 0, [['Already paid (moved from invoice ' . $finCredit['from'] . ')', -(float) $finCredit['amount']]]);
        } else {
            array_unshift($finCfg['terms'], format_rand((float) $finCredit['amount']) . ' was moved here from invoice ' . $finCredit['from'] . '. You did not need to pay it again.');
        }
    }
    $finCfg['terms'][] = 'Vehicles are sold as they stand (voetstoots)' . ($finIsBuyNow ? '; licensing and roadworthy are for the buyer\'s account' : '; no credit check') . '. All amounts in ZAR.';
    $finCfg['terms'][] = 'We never change our banking details by email. If in doubt, phone ' . COMPANY_PHONE . ' before you pay.';
    $finSite = (string) (parse_url(absolute_url(), PHP_URL_HOST) ?: 'momentumauctions.co.za');
    return compact('finVehicle', 'finSummary', 'finTitle', 'finPills', 'finIssued', 'finDue', 'finDays', 'finRand', 'finPrice',
        'finDeposit', 'finBalance', 'finPaid', 'finIsBuyNow', 'finPhotos', 'finPct', 'finIsBalance', 'finFee', 'finHead', 'finRef', 'finCfg', 'finSite');
}
