<?php
/**
 * In-house finance quotations, made by the website the moment somebody applies.
 *
 * The client picks a vehicle from the site (one with no bids yet) and enters their start-up
 * deposit. We work out every term at the in-house rate, store it with their application,
 * email it as the approved 3-page PDF (the same layout as deploy/quotations/finance_quotation.py),
 * and give them a page where they choose the monthly payment they want. Only then does the
 * office prepare the deposit invoice (Admin → Enquiries → Draft an invoice), checked before it goes.
 *
 *   finance_inhouse_lots()          vehicles that can be financed right now
 *   finance_inhouse_min_deposit()   R10 500 standard, R50 000 trucks/trailers, R90 000 plant/farm
 *   finance_inhouse_terms()         6–48 months standard, 6–72 months heavy
 *   finance_inhouse_issue()         works it out and stores it on the application
 *   finance_quotation_pdf()         the PDF itself (FPDF, no server software needed)
 */
declare(strict_types=1);

const FINANCE_INHOUSE_RATE = 24.5;   // % a year, compounded monthly — as on the approved quotation

/** 'standard', 'truck' or 'plant': the deposit and term rules on the in-house finance page. */
function finance_inhouse_class(array|string|null $vehicleOrCategory): string
{
    $category = strtolower(trim(is_array($vehicleOrCategory) ? (string) ($vehicleOrCategory['category'] ?? '') : (string) $vehicleOrCategory));
    return match ($category) {
        'truck', 'trailer' => 'truck',
        'plant', 'farm'    => 'plant',
        default            => 'standard',
    };
}

/** The smallest start-up deposit for this vehicle, as the in-house finance page states it. */
function finance_inhouse_min_deposit(array|string|null $vehicleOrCategory = null): float
{
    $standard = defined('FINANCE_MIN_DEPOSIT') ? (float) FINANCE_MIN_DEPOSIT : 10500.0;
    return match (finance_inhouse_class($vehicleOrCategory)) {
        'truck' => (float) (setting('finance_min_deposit_truck', '') ?: 50000),
        'plant' => (float) (setting('finance_min_deposit_plant', '') ?: 90000),
        default => (float) (setting('finance_min_deposit_standard', '') ?: $standard),
    };
}

/** @return list<int> the terms offered: up to 48 months standard, up to 72 for trucks, machinery and plant. */
function finance_inhouse_terms(array|string|null $vehicleOrCategory = null): array
{
    return finance_inhouse_class($vehicleOrCategory) === 'standard'
        ? [6, 12, 24, 36, 48]
        : [6, 12, 24, 36, 48, 60, 72];
}

/** How long a finance quotation holds, in days (and only while the vehicle has no bid). */
const FINANCE_QUOTE_VALID_DAYS = 7;

/**
 * The agreement in plain words: what a finance client agrees to. Shown on the finance page and in the
 * quotation. Information only — the process itself is unchanged.
 * @return list<array{0: string, 1: string, 2: string}> [icon, heading, text]
 */
function finance_agreement_terms(): array
{
    return [
        ['fa-file-signature', 'An instalment sale agreement', 'Your deposit, term, rate and instalment are set out in writing, and you sign before you collect.'],
        ['fa-key', 'Ours until paid in full', 'The vehicle stays the property of ' . SITE_NAME . ' until the last instalment is paid. Then it is registered in your name.'],
        ['fa-shield-halved', 'Comprehensive insurance', 'The vehicle must be comprehensively insured for the length of the agreement.'],
        ['fa-building-columns', 'Debit order on pay day', 'Instalments are collected by debit order on the day you are paid.'],
        ['fa-flag-checkered', 'Settle early at any time', 'You may pay off the balance early whenever you choose.'],
        ['fa-rotate-left', 'Declined after paying? Refunded in full', 'If we cannot approve your finance after your deposit is paid, your deposit is refunded in full.'],
    ];
}

function finance_inhouse_rate(): float
{
    $rate = (float) (setting('finance_inhouse_rate', '') ?: FINANCE_INHOUSE_RATE);
    return max(0.0, min(60.0, $rate));
}

/** The Pre-Auction price we finance on, or 0 when the lot cannot be financed (it has bids, it is sold…). */
function finance_inhouse_price(array $vehicle): float
{
    if ((int) ($vehicle['bid_count'] ?? 0) > 0) {
        return 0.0;
    }
    $offer = pre_auction_offer($vehicle);
    return $offer['can'] ? (float) $offer['price'] : 0.0;
}

/** @return list<array> every vehicle that can be financed now, by make and model. */
function finance_inhouse_lots(): array
{
    $lots = fetch_vehicles("v.status IN ('active','coming_soon','ended') AND v.bid_count = 0 AND v.starting_bid > 0",
        [], 'v.make ASC, v.model ASC, v.year DESC', 400);
    return array_values(array_filter($lots, static fn(array $v): bool => finance_inhouse_price($v) > 0));
}

/**
 * Every term, worked out as on the approved quotation: the instalment to the cent, and the total
 * as the unrounded instalment times the months, to the rand.
 *
 * @return list<array{months: int, monthly: float, total: float, interest: float}>
 */
function finance_inhouse_plans(float $financed, float $rate, array $terms): array
{
    $plans = [];
    $r = $rate / 100 / 12;
    foreach ($terms as $n) {
        $n = (int) $n;
        $exact = $r == 0.0 ? $financed / $n : $financed * $r / (1 - (1 + $r) ** -$n);
        $total = round($exact * $n);
        $plans[] = ['months' => $n, 'monthly' => round($exact, 2), 'total' => $total, 'interest' => $total - $financed];
    }
    return $plans;
}

/** Checks a deposit for a vehicle: null when it is fine, otherwise what to tell the client. */
function finance_inhouse_deposit_error(array $vehicle, float $deposit): ?string
{
    $min = finance_inhouse_min_deposit($vehicle);
    $price = finance_inhouse_price($vehicle);
    if ($deposit < $min) {
        return 'The minimum start-up deposit on this vehicle is ' . format_rand($min) . '. You are welcome to put down more.';
    }
    if ($price > 0 && $deposit >= $price) {
        return 'Your deposit covers the full price (' . format_rand($price) . ') — use Pre-Auction on the vehicle page instead.';
    }
    return null;
}

/**
 * Everything the quotation needs, from a stored quote and the vehicle.
 *
 * @param array{number: string, price: float, deposit: float, rate: float, terms: list<int>, issued: string, client?: string} $stored
 */
function finance_quotation_data(array $stored, ?array $vehicle, string $client = ''): array
{
    $price = (float) $stored['price'];
    $deposit = (float) $stored['deposit'];
    $financed = max(0.0, $price - $deposit);
    $rate = (float) $stored['rate'];
    $title = $vehicle ? vehicle_title($vehicle) : (string) ($stored['vehicle'] ?? 'Your selected vehicle');
    $make = $vehicle ? make_label((string) $vehicle['make']) : '';
    $body = $vehicle ? strtolower(trim((string) ($vehicle['body_type'] ?? ''))) : '';
    $gearbox = $vehicle ? strtolower(trim((string) ($vehicle['transmission'] ?? ''))) : '';
    $description = $vehicle
        ? trim('A ' . trim(($vehicle['year'] ?: '') . ' ' . $make . ' ' . $vehicle['model'])
            . ($body !== '' ? ' ' . $body : '')
            . ($gearbox !== '' ? ' with ' . ($gearbox === 'automatic' || $gearbox === 'auto' ? 'an automatic' : 'a ' . $gearbox) . ' gearbox' : '')
            . ', offered at the Pre-Auction price below.')
        : '';
    $client = trim($client);
    return [
        'number'      => (string) $stored['number'],
        'client'      => $client !== '' ? $client : 'Dear Client',
        'date'        => date('j F Y', strtotime((string) $stored['issued']) ?: time()),
        'vehicle'     => $title,
        'description' => $description,
        'year'        => (string) ($vehicle['year'] ?? '—'),
        'mileage'     => isset($vehicle['mileage']) && $vehicle['mileage'] !== null ? number_format((int) $vehicle['mileage']) . ' km' : '—',
        'transmission'=> nice_label((string) ($vehicle['transmission'] ?? '')) ?: '—',
        'body_type'   => nice_label((string) ($vehicle['body_type'] ?? '')) ?: (nice_label((string) ($vehicle['category'] ?? '')) ?: '—'),
        'model'       => (string) ($vehicle['model'] ?? '—'),
        'location'    => (string) ($vehicle['location'] ?? 'Randfontein') ?: 'Randfontein',
        'price'       => $price,
        'deposit'     => $deposit,
        'financed'    => $financed,
        'rate'        => $rate,
        'plans'       => finance_inhouse_plans($financed, $rate, $stored['terms']),
    ];
}

/**
 * Works out the quotation and stores it on the finance application, so the client's page,
 * the PDF, the email and the admin all show the same figures.
 *
 * @return array the stored quote: number, token, price, deposit, rate, terms, issued, vehicle_id
 */
function finance_inhouse_issue(int $enquiryId, array $vehicle, float $deposit, ?float $rate = null): array
{
    $pdo = db();
    $find = $pdo->prepare('SELECT details FROM enquiries WHERE id = ?');
    $find->execute([$enquiryId]);
    $details = json_decode((string) $find->fetchColumn(), true) ?: [];
    $price = finance_inhouse_price($vehicle) ?: (float) ($details['price'] ?? 0);
    $stored = [
        'number'     => finance_quote_number((string) ($vehicle['stock_code'] ?? '') ?: (string) $enquiryId),
        'token'      => $details['quote']['token'] ?? bin2hex(random_bytes(16)),
        'price'      => $price,
        'deposit'    => round($deposit, 2),
        'rate'       => $rate ?? finance_inhouse_rate(),
        'terms'      => finance_inhouse_terms($vehicle),
        'issued'     => date('Y-m-d'),
        'vehicle_id' => (int) $vehicle['id'],
        'vehicle'    => vehicle_title($vehicle),
    ];
    $details['quote'] = $stored;
    $details['price'] = $price;          // the invoice draft reads these
    $details['deposit'] = $stored['deposit'];
    $details['lot'] = $vehicle['stock_code'] ?? ($details['lot'] ?? null);
    unset($details['choice']);           // a new quotation needs a new choice
    $pdo->prepare('UPDATE enquiries SET details = ?, vehicle_id = ? WHERE id = ?')
        ->execute([json_encode($details, JSON_UNESCAPED_UNICODE), (int) $vehicle['id'], $enquiryId]);
    return $stored;
}

/**
 * The client picks another vehicle on their own quotation page — no new application. Allowed until
 * the deposit is paid / the application approved. Their deposit carries over (raised to the new
 * vehicle's minimum if needed), any unpaid deposit invoice is cancelled, a fresh quotation is made
 * and they choose their term again. Returns an error message, or ''.
 */
function finance_change_vehicle(array $app, array $vehicle): string
{
    $d = $app['details'];
    if (!empty($d['approved_at'])) {
        return 'Your deposit is already paid and approved on this vehicle — please call us on ' . COMPANY_PHONE_LINES . ' to change it.';
    }
    if (finance_inhouse_price($vehicle) <= 0) {
        return vehicle_title($vehicle) . ' has taken a bid, so it can no longer be financed. Please choose another.';
    }
    if (!empty($d['invoice_id']) && ($old = find_invoice((int) $d['invoice_id']))) {
        if (in_array($old['status'], ['deposit_paid', 'paid'], true)) {
            return 'Your deposit is already paid on this vehicle — please call us on ' . COMPANY_PHONE_LINES . ' to change it.';
        }
        if (in_array($old['status'], ['draft', 'sent', 'expired'], true)) {
            set_invoice_status((int) $old['id'], 'cancelled');
        }
    }
    $deposit = max((float) ($d['quote']['deposit'] ?? 0), finance_inhouse_min_deposit($vehicle));
    if (($why = finance_inhouse_deposit_error($vehicle, $deposit)) !== null) {
        return $why;
    }
    $from = (string) ($d['quote']['vehicle'] ?? '');
    $stored = finance_inhouse_issue((int) $app['id'], $vehicle, $deposit);
    $fresh = finance_inhouse_get((int) $app['id']);
    unset($fresh['details']['invoice_id'], $fresh['details']['followup'], $fresh['details']['declined_at']);
    $fresh['details']['vehicle_changes'][] = ['at' => date('Y-m-d H:i:s'), 'from' => $from, 'to' => $stored['vehicle'], 'by' => 'client'];
    db()->prepare('UPDATE enquiries SET details = ? WHERE id = ?')->execute([json_encode($fresh['details'], JSON_UNESCAPED_UNICODE), (int) $app['id']]);
    return '';
}

/** A made-up stored quote on a lot, for email previews. */
/**
 * Did the client get their quotation by email? Every send (automatic or from admin) is recorded on
 * the application as quote.emailed = [at, ok, by]. Applications from before this was recorded fall
 * back to the email log. Returns ['state' => 'sent'|'failed'|'unknown'|'none', 'at' => ?string].
 */
function finance_quote_mark_emailed(int $enquiryId, bool $ok, string $by = 'auto'): void
{
    $pdo = db();
    $find = $pdo->prepare('SELECT details FROM enquiries WHERE id = ?');
    $find->execute([$enquiryId]);
    $details = json_decode((string) $find->fetchColumn(), true) ?: [];
    if (empty($details['quote'])) {
        return;
    }
    $details['quote']['emailed'] = ['at' => date('Y-m-d H:i:s'), 'ok' => $ok, 'by' => $by];
    if ($ok) {
        $details['quote']['emailed_ok_at'] = date('Y-m-d H:i:s');
    }
    $pdo->prepare('UPDATE enquiries SET details = ? WHERE id = ?')->execute([json_encode($details, JSON_UNESCAPED_UNICODE), $enquiryId]);
}

function finance_quote_email_state(array $details, string $email): array
{
    if (empty($details['quote']['token'])) {
        return ['state' => 'none', 'at' => null];
    }
    if (!empty($details['quote']['emailed_ok_at'])) {
        return ['state' => 'sent', 'at' => $details['quote']['emailed_ok_at']];
    }
    if (!empty($details['quote']['emailed'])) {
        return ['state' => 'failed', 'at' => $details['quote']['emailed']['at'] ?? null];
    }
    // Older applications: look for the quotation email in the log.
    $stmt = db()->prepare("SELECT status, created_at FROM email_log WHERE recipient = ? AND kind = 'finance'
        AND (subject LIKE 'Your in-house finance application%' OR subject LIKE 'Your finance quotation%' OR subject LIKE 'Your updated finance quotation%')
        ORDER BY (status = 'sent') DESC, id DESC LIMIT 1");
    $stmt->execute([$email]);
    $log = $stmt->fetch();
    if (!$log) {
        return ['state' => 'unknown', 'at' => null];
    }
    return ['state' => $log['status'] === 'sent' ? 'sent' : 'failed', 'at' => $log['created_at']];
}

/**
 * Not every deposit is approved: the office suggests a higher start-up deposit. A new quotation is
 * issued at that amount (their plan choice is cleared), marked as the office's suggestion, and
 * emailed with the PDF. Returns an error message, or '' when done.
 */
function finance_inhouse_counter(array $app, float $deposit, string $note = ''): string
{
    $d = $app['details'];
    if (empty($d['quote']['vehicle_id'])) {
        return 'This application has no quotation yet — send the quotation first.';
    }
    if (!empty($d['invoice_id']) || !empty($d['approved_at'])) {
        return 'The deposit invoice already exists — cancel it in Admin → Invoices first, then suggest the new deposit.';
    }
    $vehicle = find_vehicle(null, (int) $d['quote']['vehicle_id']);
    if (!$vehicle || finance_inhouse_price($vehicle) <= 0) {
        return 'This vehicle is no longer on finance (it has bids) — offer them another vehicle with "Quote by hand".';
    }
    if (($why = finance_inhouse_deposit_error($vehicle, $deposit)) !== null) {
        return $why;
    }
    $old = (float) $d['quote']['deposit'];
    $stored = finance_inhouse_issue((int) $app['id'], $vehicle, $deposit);
    $stored['counter'] = ['from' => $old, 'note' => mb_substr(trim($note), 0, 400), 'at' => date('Y-m-d H:i:s')];
    $fresh = finance_inhouse_get((int) $app['id']);
    $fresh['details']['quote'] = $stored;
    db()->prepare('UPDATE enquiries SET details = ? WHERE id = ?')->execute([json_encode($fresh['details'], JSON_UNESCAPED_UNICODE), (int) $app['id']]);
    $ok = mail_finance_received(['id' => $app['id'], 'name' => $app['name'], 'email' => $app['email'], 'phone' => $app['phone'] ?? ''], $vehicle, $stored);
    finance_quote_mark_emailed((int) $app['id'], $ok, 'admin');
    return $ok ? '' : 'The new quotation is ready, but the email did not go out — ' . mail_why_not() . ' WhatsApp them their quotation link.';
}

/**
 * The deposit letter (PDF) sent when the office cannot approve the client's deposit but can approve a
 * higher one: politely says the first amount was not approved, sets out the new deposit and monthly
 * options, and what to do next. Goes with the updated quotation.
 */
function finance_counter_pdf(array $app): string
{
    $stored = $app['details']['quote'] ?? [];
    $counter = $stored['counter'] ?? [];
    $q = finance_quotation_data($stored, null, (string) $app['name']);
    $first = nice_label(trim(explode(' ', trim((string) $app['name']))[0] ?? '')) ?: 'Client';
    $title = str_replace(['<', '>'], '', (string) ($stored['vehicle'] ?? 'the vehicle'));
    $rand = static fn($v) => 'R' . number_format((float) $v, 0, '.', ',');
    $note = trim((string) ($counter['note'] ?? ''));
    $plans = [];
    foreach ($q['plans'] ?? [] as $p) {
        $plans[] = '<b>' . (int) $p['months'] . ' months:</b> R' . number_format((float) $p['monthly'], 0, '.', ',');
    }
    $plans = $plans ? [implode('  ·  ', $plans) . ' per month (estimates).'] : [];
    $L = [
        'doc'      => 'In-House Finance Deposit Letter',
        'title'    => 'About your start-up deposit',
        'refs'     => ['Date: ' . date('j F Y'), 'Ref.: ' . ($stored['number'] ?? 'FIN-' . (int) ($app['id'] ?? 0))],
        'to'       => array_values(array_filter(['<b>' . str_replace(['<', '>'], '', (string) $app['name']) . '</b>', (string) ($app['phone'] ?? ''), (string) ($app['email'] ?? '')])),
        'greeting' => 'Dear ' . $first . ',',
        're'       => 'RE: IN-HOUSE FINANCE — ' . strtoupper($title),
        'intro'    => 'Thank you for applying for in-house finance with ' . SITE_NAME . '. We are sorry to let you know that we are <b>not able to approve a start-up deposit of '
            . $rand($counter['from'] ?? 0) . '</b> on this vehicle. The good news is that we <b>can approve your finance with a deposit of ' . $rand($stored['deposit'] ?? 0) . '</b>. '
            . 'Your updated quotation is attached. Nothing has been charged, and there is no obligation.',
        'table_title' => 'YOUR UPDATED FINANCE',
        'rows'     => array_values(array_filter([
            ['Vehicle', $title],
            !empty($stored['price']) ? ['Pre-Auction price', $rand($stored['price'])] : null,
            ['Deposit you asked for', $rand($counter['from'] ?? 0) . ' (not approved)'],
            ['Deposit we can approve', $rand($stored['deposit'] ?? 0)],
            !empty($q['financed']) ? ['Amount financed', $rand($q['financed'])] : null,
        ])),
        'highlight' => ['Deposit we can approve', $rand($stored['deposit'] ?? 0)],
        'sections' => array_values(array_filter([
            ['WHY THE DEPOSIT CHANGED', $note !== ''
                ? [str_replace(['<', '>'], '', $note)]
                : ['In-house finance depends on the vehicle, its price and the start-up deposit we can approve on it. On this vehicle we need a bigger deposit. A bigger deposit also lowers your monthly payment.']],
            $plans ? ['YOUR MONTHLY OPTIONS', $plans] : null,
            ['WHAT YOU CAN DO NEXT', [
                '<b>If it suits you,</b> choose your monthly payment on your finance page (the link in our email), or reply with the term you prefer. We then send your deposit invoice.',
                '<b>If it does not suit you,</b> simply let us know. You are welcome to choose another vehicle with no bids, or buy at auction: register as a bidder and view on a '
                    . viewing_day_name() . ' at our auction warehouse, ' . COMPANY_ADDRESS . '.',
                '<b>Talk to us.</b> Call ' . COMPANY_PHONE . ' or reply to this letter, and we will gladly help.',
            ]],
        ])),
        'note'     => 'Figures are estimates and are confirmed in writing before you sign. Pay only into the account on your official invoice. Our banking details never change by email, SMS or WhatsApp.',
        'from'     => 'In-House Finance Department',
    ];
    return (new FinanceQuotationPdf(['plans' => []]))->renderLetter($L);
}

/** The apologetic decline letter (PDF) for an in-house finance application we cannot approve. */
function finance_decline_pdf(array $app): string
{
    $d = $app['details'];
    $q = $d['quote'] ?? [];
    $first = nice_label(trim(explode(' ', trim((string) $app['name']))[0] ?? '')) ?: 'Client';
    $title = (string) ($q['vehicle'] ?? 'the vehicle');
    $note = trim((string) ($d['decline_note'] ?? ''));
    $L = [
        'doc'      => 'In-House Finance Letter of Decline',
        'title'    => 'About your finance application',
        'refs'     => ['Date: ' . date('j F Y'), 'Ref.: ' . ($q['number'] ?? 'FIN-' . (int) $app['id'])],
        'to'       => array_values(array_filter(['<b>' . str_replace(['<', '>'], '', (string) $app['name']) . '</b>', (string) $app['phone'], (string) $app['email']])),
        'greeting' => 'Dear ' . $first . ',',
        're'       => 'RE: IN-HOUSE FINANCE — ' . strtoupper($title),
        'intro'    => 'Thank you for applying for in-house finance with ' . SITE_NAME . '. We are sorry to let you know that we are <b>unable to approve your application</b> at this time. '
            . 'We understand this is disappointing, and we sincerely apologise for any inconvenience. No deposit has been charged, so <b>you owe us nothing</b>.',
        'table_title' => 'YOUR APPLICATION',
        'rows'     => array_values(array_filter([
            ['Vehicle', str_replace(['<', '>'], '', $title)],
            !empty($q['price']) ? ['Pre-Auction price', 'R' . number_format((float) $q['price'], 0, '.', ',')] : null,
            !empty($q['deposit']) ? ['Start-up deposit', 'R' . number_format((float) $q['deposit'], 0, '.', ',')] : null,
            ['Applied on', date('j F Y', strtotime((string) ($app['created_at'] ?? 'now')))],
        ])),
        'sections' => [
            ['WHY WE COULD NOT APPROVE IT', $note !== ''
                ? [str_replace(['<', '>'], '', $note)]
                : ['In-house finance depends on the vehicle, its price and the start-up deposit we can approve on it. On this application we are not able to go ahead this time.']],
            ['WHAT YOU CAN DO NEXT', [
                '<b>Apply again</b> with a bigger start-up deposit, or on another vehicle with no bids — a bigger deposit also lowers your monthly payment.',
                '<b>Buy at auction.</b> Register as a bidder — your registration deposit is refundable and goes towards your purchase. View on a ' . viewing_day_name()
                    . ' at our auction warehouse, ' . COMPANY_ADDRESS . ', and bid online.',
                '<b>Talk to us.</b> Call ' . COMPANY_PHONE . ' or reply to this letter, and we will gladly help you find a vehicle that suits your budget.',
            ]],
        ],
        'note'     => 'Thank you for your understanding. We value your interest and hope to help you soon. Our banking details never change by email, SMS or WhatsApp.',
        'from'     => 'In-House Finance Department',
    ];
    return (new FinanceQuotationPdf(['plans' => []]))->renderLetter($L);
}

/** The office declines the application: the client is told politely, with other ways to buy. */
function finance_inhouse_decline(array $app, string $note = ''): bool
{
    $app['details']['declined_at'] = date('Y-m-d H:i:s');
    $app['details']['decline_note'] = mb_substr(trim($note), 0, 400);
    db()->prepare("UPDATE enquiries SET details = ?, status = 'closed' WHERE id = ?")
        ->execute([json_encode($app['details'], JSON_UNESCAPED_UNICODE), (int) $app['id']]);
    return mail_finance_declined($app);
}

/**
 * Email the client their quotation (PDF attached) now — issuing one first for an application that
 * has none (older enquiries), from its vehicle and deposit (at least the minimum). Records the result.
 */
function finance_quote_send(int $enquiryId, string $by = 'admin'): array
{
    $stmt = db()->prepare("SELECT * FROM enquiries WHERE id = ? AND type = 'finance'");
    $stmt->execute([$enquiryId]);
    $row = $stmt->fetch();
    if (!$row) {
        return ['ok' => false, 'message' => 'That finance application was not found.'];
    }
    if (!filter_var((string) $row['email'], FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'message' => $row['name'] . ' has no valid email address — WhatsApp the quotation link instead.'];
    }
    $details = json_decode((string) $row['details'], true) ?: [];
    $quote = $details['quote'] ?? null;
    $made = false;
    if (empty($quote['token'])) {
        $vehicle = $row['vehicle_id'] ? find_vehicle(null, (int) $row['vehicle_id']) : null;
        if (!$vehicle) {
            return ['ok' => false, 'message' => 'No vehicle on this application — use "Quote" to work one out by hand.'];
        }
        if (finance_inhouse_price($vehicle) <= 0) {
            return ['ok' => false, 'message' => vehicle_title($vehicle) . ' is no longer on in-house finance (it has bids, or no Pre-Auction price). Offer ' . $row['name'] . ' another vehicle with "Quote by hand".'];
        }
        $deposit = max((float) ($details['deposit'] ?? 0), finance_inhouse_min_deposit($vehicle));
        $quote = finance_inhouse_issue($enquiryId, $vehicle, $deposit);
        $made = true;
    }
    $lot = !empty($quote['vehicle_id']) ? find_vehicle(null, (int) $quote['vehicle_id']) : null;
    $ok = mail_finance_received(['name' => $row['name'], 'email' => $row['email']], $lot, $quote);
    finance_quote_mark_emailed($enquiryId, $ok, $by);
    return ['ok' => $ok, 'message' => $ok
        ? 'Quotation ' . $quote['number'] . ($made ? ' created and' : '') . ' emailed to ' . $row['email'] . ' with the PDF attached.'
        : ($made ? 'Quotation ' . $quote['number'] . ' created, but the email ' : 'The email ') . 'did not go out — ' . mail_why_not() . ' WhatsApp them the link instead.'];
}

function finance_inhouse_sample(array $vehicle): array
{
    return ['number' => finance_quote_number((string) ($vehicle['stock_code'] ?? '')), 'token' => str_repeat('0', 32),
        'price' => finance_inhouse_price($vehicle) ?: (float) ($vehicle['starting_bid'] ?? 100000),
        'deposit' => finance_inhouse_min_deposit($vehicle), 'rate' => finance_inhouse_rate(),
        'terms' => finance_inhouse_terms($vehicle), 'issued' => date('Y-m-d'), 'vehicle_id' => (int) ($vehicle['id'] ?? 0),
        'vehicle' => vehicle_title($vehicle)];
}

/** A made-up approved application on a lot, for email previews. */
function finance_inhouse_sample_app(array $vehicle, array $viewing = []): array
{
    $quote = finance_inhouse_sample($vehicle);
    $plans = finance_quotation_data($quote, $vehicle)['plans'];
    $plan = $plans[3] ?? end($plans);
    return ['id' => 0, 'name' => 'Thabo Mokoena', 'email' => 'thabo@example.com', 'phone' => '082 123 4567',
        'details' => ['quote' => $quote, 'choice' => ['months' => $plan['months'], 'monthly' => $plan['monthly']],
            'approved_at' => date('Y-m-d H:i:s'), 'approval_number' => 'MA-FA-' . date('Ymd') . '-0', 'viewing' => $viewing]];
}

/** The finance application a quotation link belongs to, with its details decoded. */
function finance_inhouse_find(string $token): ?array
{
    if (!preg_match('~^[a-f0-9]{32}$~', $token)) {
        return null;
    }
    $find = db()->prepare("SELECT * FROM enquiries WHERE type = 'finance' AND details LIKE ? ORDER BY id DESC LIMIT 1");
    $find->execute(['%"token":"' . $token . '"%']);
    $row = $find->fetch() ?: null;
    if (!$row) {
        return null;
    }
    $row['details'] = json_decode((string) $row['details'], true) ?: [];
    return ($row['details']['quote']['token'] ?? '') === $token ? $row : null;
}

function finance_inhouse_link(array $stored, bool $pdf = false): string
{
    return absolute_url('finance-quote.php') . '?t=' . $stored['token'] . ($pdf ? '&pdf=1' : '');
}

/** "Momentum Finance Quotation - 2019 Kia Picanto 1.0 Street.pdf" */
function finance_quotation_filename(array $q): string
{
    $name = trim((string) preg_replace('~[^A-Za-z0-9 .\-]+~', '', $q['vehicle']));
    return 'Momentum Finance Quotation - ' . ($name !== '' ? $name : $q['number']) . '.pdf';
}

/** Records the monthly plan the client chose. */
function finance_inhouse_choose(array $application, int $months): ?array
{
    $details = $application['details'];
    $plan = null;
    $q = finance_quotation_data($details['quote'], null);
    foreach ($q['plans'] as $p) {
        if ($p['months'] === $months) {
            $plan = $p;
        }
    }
    if ($plan === null) {
        return null;
    }
    $details['choice'] = ['months' => $months, 'monthly' => $plan['monthly'], 'at' => date('Y-m-d H:i:s')];
    $details['term'] = $months . ' months';
    db()->prepare("UPDATE enquiries SET details = ?, status = IF(status = 'new', 'in_progress', status) WHERE id = ?")
        ->execute([json_encode($details, JSON_UNESCAPED_UNICODE), (int) $application['id']]);
    return $details['choice'];
}

// ── Step 2 → 3: deposit paid, approval letter, viewing ─────

/** Saves an application's details back. */
function finance_inhouse_save(int $enquiryId, array $details): void
{
    db()->prepare('UPDATE enquiries SET details = ? WHERE id = ?')
        ->execute([json_encode($details, JSON_UNESCAPED_UNICODE), $enquiryId]);
}

/** An application by id, with its details decoded. */
function finance_inhouse_get(int $enquiryId): ?array
{
    $find = db()->prepare("SELECT * FROM enquiries WHERE id = ? AND type = 'finance'");
    $find->execute([$enquiryId]);
    $row = $find->fetch() ?: null;
    if ($row) {
        $row['details'] = json_decode((string) $row['details'], true) ?: [];
    }
    return $row;
}

/**
 * Where an application stands, for the client's page and the admin list:
 * 1 quotation → 2 deposit → 3 approved & viewing.
 *
 * @return array{step: int, key: string, label: string}
 */
function finance_inhouse_stage(array $details): array
{
    $viewing = $details['viewing']['status'] ?? '';
    return match (true) {
        !empty($details['moved_at'])      => ['step' => 2, 'key' => 'cancelled', 'label' => 'Switched — payment moved to invoice ' . ($details['moved_to'] ?? '')],
        !empty($details['declined_at'])   => ['step' => 1, 'key' => 'declined', 'label' => 'Declined'],
        !empty($details['cancelled_at'])  => ['step' => 2, 'key' => 'cancelled', 'label' => 'Cancelled by the client — invoice cancelled'],
        $viewing === 'confirmed'          => ['step' => 3, 'key' => 'viewing_confirmed', 'label' => 'Viewing confirmed'],
        $viewing === 'offered'            => ['step' => 3, 'key' => 'viewing_offered', 'label' => 'Slots offered — waiting for the client'],
        $viewing === 'requested'          => ['step' => 3, 'key' => 'viewing_requested', 'label' => 'Viewing requested — approve or suggest'],
        !empty($details['approved_at'])   => ['step' => 3, 'key' => 'approved', 'label' => 'Approved — waiting for a viewing booking'],
        finance_inhouse_invoice_sent($details) => ['step' => 2, 'key' => 'invoiced', 'label' => 'Deposit invoice sent — waiting for payment' . (!empty($details['followup']['ask']) ? ' · ASKED FOR ' . (int) $details['followup']['ask']['days'] . ' MORE DAY(S)' : '')],
        !empty($details['invoice_id'])    => ['step' => 2, 'key' => 'chosen', 'label' => 'Deposit invoice drafted — review and send it'],
        !empty($details['choice'])        => ['step' => 2, 'key' => 'chosen', 'label' => 'Plan chosen — prepare the deposit invoice'],
        !empty($details['quote']['counter']) => ['step' => 1, 'key' => 'quoted', 'label' => 'Suggested a deposit of ' . format_rand((float) $details['quote']['deposit']) . ' — waiting for their choice'],
        !empty($details['quote'])         => ['step' => 1, 'key' => 'quoted', 'label' => 'Quotation sent — waiting for their choice'],
        default                           => ['step' => 1, 'key' => 'new', 'label' => 'New — no quotation yet'],
    };
}

/** Has the deposit invoice actually gone to the client (not just drafted)? */
function finance_inhouse_invoice_sent(array $details): bool
{
    if (empty($details['invoice_id'])) {
        return false;
    }
    $find = db()->prepare('SELECT status FROM invoices WHERE id = ?');
    $find->execute([(int) $details['invoice_id']]);
    return in_array((string) $find->fetchColumn(), ['sent', 'deposit_paid', 'paid'], true);
}

/**
 * When it is the office's turn, what the client is waiting for and since when — so the page can
 * offer a WhatsApp follow-up when it is taking long. Null when nothing is waiting on us.
 *
 * @return ?array{what: string, since: string, late: bool}
 */
function finance_inhouse_waiting(array $details): ?array
{
    $stage = finance_inhouse_stage($details)['key'];
    $payment = $details['docs']['payment'] ?? null;
    [$what, $since] = match (true) {
        $stage === 'viewing_requested' => ['confirmation of your viewing', (string) ($details['viewing']['at'] ?? '')],
        $stage === 'invoiced' && $payment && ($payment['status'] ?? '') === 'pending'
            => ['confirmation of your deposit and your approval letter', (string) (end($payment['files'])['at'] ?? '')],
        $stage === 'chosen' => ['your deposit invoice', (string) ($details['choice']['at'] ?? '')],
        default => ['', ''],
    };
    if ($what === '' || $since === '' || !($ts = strtotime($since))) {
        return null;
    }
    // Late after one working day: Saturday and Sunday do not count.
    $hours = 0;
    for ($t = $ts; $t < time(); $t += 3600) {
        if ((int) date('N', $t) < 6) {
            $hours++;
        }
    }
    return ['what' => $what, 'since' => $since, 'late' => $hours >= 24];
}

/** A WhatsApp link to the office, filled in with who they are, where they stand and their progress link. */
function finance_whatsapp_url(array $app): string
{
    $d = $app['details'];
    $stage = finance_inhouse_stage($d);
    $wait = finance_inhouse_waiting($d);
    $lines = [
        'Hi Momentum, I am following up on my in-house finance application' . ($wait ? ' — I am waiting for ' . str_replace('your ', 'my ', $wait['what']) . '.' : '.'),
        'Name: ' . trim((string) $app['name']),
        'Quotation: ' . ($d['quote']['number'] ?? ''),
        'Vehicle: ' . ($d['quote']['vehicle'] ?? ''),
        'Stage: step ' . $stage['step'] . ' of 3 — ' . [1 => 'Quotation', 2 => 'Deposit', 3 => 'Approval & viewing'][$stage['step']],
        'My progress link: ' . finance_inhouse_link($d['quote']),
    ];
    return whatsapp_url(implode("\n", $lines));
}

/** The office's WhatsApp to the client: what is next for them at this stage, with their progress link. '' without a number. */
function finance_admin_whatsapp(array $app): string
{
    $d = $app['details'];
    $first = trim(explode(' ', trim((string) $app['name']))[0] ?? '') ?: 'there';
    $link = finance_inhouse_link($d['quote']);
    $vehicle = (string) ($d['quote']['vehicle'] ?? 'vehicle');
    $deposit = format_rand((float) ($d['quote']['deposit'] ?? 0));
    $viewing = !empty($d['viewing']['date']) ? finance_viewing_label((string) $d['viewing']['date'], (string) $d['viewing']['time']) : '';
    $payment = $d['docs']['payment'] ?? null;
    $text = match (finance_inhouse_stage($d)['key']) {
        'quoted'            => "your finance quotation {$d['quote']['number']} for the {$vehicle} is ready. Please choose your monthly payment here:",
        'chosen'            => "thank you for choosing your plan on the {$vehicle}. We are preparing your deposit invoice and will send it shortly. Your progress:",
        'invoiced'          => $payment && ($payment['status'] ?? '') === 'pending'
            ? "thank you for your proof of payment. We are confirming the {$deposit} deposit with the bank and will send your approval letter as soon as it reflects. Your progress:"
            : "a friendly reminder that your deposit invoice of {$deposit} for the {$vehicle} is waiting. Once paid, please upload your proof of payment here:",
        'approved'          => "congratulations, your finance on the {$vehicle} is approved! Please book your viewing and test drive here:",
        'viewing_requested' => "we have your viewing request for {$viewing} and will confirm it shortly. Your progress:",
        'viewing_offered'   => "please choose one of the viewing times we offered for the {$vehicle}:",
        'viewing_confirmed' => "see you on {$viewing} at our head office, " . COMPANY_HEAD_OFFICE . ". Please bring your ID, licence and Buyer's Code. Details:",
        default             => "about your in-house finance application. Your progress:",
    };
    $missing = [];
    if (!empty($d['choice'])) {
        foreach (FINANCE_DOCS as $key => [$label]) {
            if ($key !== 'payment' && (empty($d['docs'][$key]['files']) || ($d['docs'][$key]['status'] ?? '') === 'redo')) {
                $missing[] = $label;
            }
        }
    }
    $message = "Hi {$first}, this is " . SITE_NAME . " In-House Finance — {$text}\n{$link}"
        . ($missing ? "\n\nStill needed on your finance page: " . implode(', ', $missing) . '.' : '');
    return wa_link_to((string) $app['phone'], $message);
}

/** Remembers which invoice is the deposit invoice for an application (Admin → Enquiries → Draft an invoice). */
function finance_inhouse_link_invoice(int $enquiryId, int $invoiceId): void
{
    $app = finance_inhouse_get($enquiryId);
    if ($app && !empty($app['details']['quote'])) {
        $app['details']['invoice_id'] = $invoiceId;
        finance_inhouse_save($enquiryId, $app['details']);
    }
}

/** Called when an invoice is marked paid: a finance deposit invoice approves its application. */
function finance_inhouse_on_invoice_paid(int $invoiceId): void
{
    $find = db()->prepare("SELECT id FROM enquiries WHERE type = 'finance' AND details LIKE ? ORDER BY id DESC");
    $find->execute(['%"invoice_id":' . $invoiceId . '%']);
    foreach ($find->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $app = finance_inhouse_get((int) $id);
        if ($app && (int) ($app['details']['invoice_id'] ?? 0) === $invoiceId && empty($app['details']['approved_at'])) {
            // With the outbox on, the approval letter (it carries the Buyer's Code) waits for the office to send it.
            finance_inhouse_approve((int) $id, !(function_exists('code_outbox_on') && code_outbox_on()));
        }
    }
}

/** The approval letter's figures. */
function finance_approval_data(array $app, ?array $vehicle): array
{
    $d = $app['details'];
    $q = finance_quotation_data($d['quote'], $vehicle, (string) $app['name']);
    $months = (int) ($d['choice']['months'] ?? 0);
    $monthly = (float) ($d['choice']['monthly'] ?? 0);
    if ($months === 0 && $q['plans']) {
        $last = end($q['plans']);
        [$months, $monthly] = [$last['months'], $last['monthly']];
    }
    $first = trim(explode(' ', trim((string) $app['name']))[0] ?? '');
    return ['q' => $q, 'a' => [
        'number'  => (string) ($d['approval_number'] ?? ('MA-FA-' . date('Ymd') . '-' . (int) $app['id'])),
        'date'    => date('j F Y', strtotime((string) ($d['approved_at'] ?? 'now')) ?: time()),
        'client'  => trim((string) $app['name']) !== '' ? trim((string) $app['name']) : 'Client',
        'first'   => $first !== '' ? nice_label($first) : 'Client',
        'phone'   => (string) ($app['phone'] ?? ''),
        'email'   => (string) ($app['email'] ?? ''),
        'stock'   => (string) ($vehicle['stock_code'] ?? ''),
        'vin'     => $vehicle ? vehicle_vin((int) $vehicle['id']) : '',
        'code'    => !empty($d['approved_at']) ? finance_buyer_code($app) : '',
        'months'  => $months,
        'monthly' => $monthly,
    ]];
}

function finance_approval_pdf(array $app, ?array $vehicle): string
{
    ['q' => $q, 'a' => $a] = finance_approval_data($app, $vehicle);
    return (new FinanceQuotationPdf($q))->renderApproval($a, $vehicle ? letter_photos((int) $vehicle['id']) : []);
}

/**
 * Up to $count photos of a vehicle as small JPEG files for a PDF letter: local or online images,
 * any format GD reads (WebP included), cropped to 3:2. Temporary files, removed at the end of the request.
 *
 * @return list<string>
 */
function letter_photos(int $vehicleId, int $count = 4): array
{
    if ($vehicleId <= 0 || !function_exists('imagecreatefromstring')) {
        return [];
    }
    static $made = [];
    if (!$made) {
        register_shutdown_function(static function () use (&$made): void {
            foreach ($made as $file) {
                @unlink($file);
            }
        });
    }
    $files = [];
    foreach (vehicle_images($vehicleId) as $img) {
        if (count($files) >= $count) {
            break;
        }
        $path = (string) ($img['path'] ?: $img['thumb_path']);
        $bytes = false;
        if (preg_match('~^https?://~i', $path)) {
            $bytes = ini_get('allow_url_fopen')
                ? @file_get_contents($path, false, stream_context_create(['http' => ['timeout' => 6], 'https' => ['timeout' => 6]]), 0, 6 * 1024 * 1024)
                : false;
            if (!$bytes && function_exists('curl_init')) {   // hosts that switch off allow_url_fopen still have cURL
                $ch = curl_init($path);
                curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 8, CURLOPT_MAXREDIRS => 3]);
                $bytes = curl_exec($ch);
                curl_close($ch);
            }
        } elseif (is_file($local = APP_ROOT . '/' . ltrim($path, '/'))) {
            $bytes = @file_get_contents($local);
        }
        $src = $bytes ? @imagecreatefromstring($bytes) : false;
        if (!$src) {
            continue;
        }
        [$sw, $sh] = [imagesx($src), imagesy($src)];
        // Centre crop to 3:2, then 600 x 400.
        if ($sw / $sh > 1.5) {
            $cw = (int) round($sh * 1.5);
            [$cx, $cy, $ch] = [(int) (($sw - $cw) / 2), 0, $sh];
        } else {
            $ch = (int) round($sw / 1.5);
            [$cx, $cy, $cw] = [0, (int) (($sh - $ch) / 2), $sw];
        }
        $dst = imagecreatetruecolor(600, 400);
        imagecopyresampled($dst, $src, 0, 0, $cx, $cy, 600, 400, $cw, $ch);
        $base = tempnam(sys_get_temp_dir(), 'bcph');
        @unlink($base);
        $file = $base . '.jpg';
        imagejpeg($dst, $file, 82);
        imagedestroy($src);
        imagedestroy($dst);
        $made[] = $file;
        $files[] = $file;
    }
    return $files;
}

/**
 * A finance client's Buyer's Code: the six-digit code on their deposit invoice, made unique if an
 * older invoice shared it. It is their gate pass for the head-office viewing (gate.php).
 */
function finance_buyer_code(array $app): string
{
    $invoiceId = (int) ($app['details']['invoice_id'] ?? 0);
    if (!$invoiceId || !($invoice = find_invoice($invoiceId))) {
        return (string) ($app['details']['buyer_code'] ?? '');
    }
    $code = (string) $invoice['buyer_code'];
    $dupe = db()->prepare('SELECT COUNT(*) FROM invoices WHERE buyer_code = ? AND id <> ?');
    $dupe->execute([$code, $invoiceId]);
    if (!preg_match('~^[1-9]\d{5}$~', $code) || (int) $dupe->fetchColumn() > 0) {
        $code = buyer_code_unique();
        db()->prepare('UPDATE invoices SET buyer_code = ? WHERE id = ?')->execute([$code, $invoiceId]);
    }
    return $code;
}

/** A finance client by their Buyer's Code (approved, deposit paid), for the gate check. */
function finance_gate_lookup(string $code): ?array
{
    $code = preg_replace('~\D~', '', $code);
    if (strlen($code) !== 6) {
        return null;
    }
    // The approval is what counts (the office approves from the card even when the invoice was not marked paid).
    $stmt = db()->prepare("SELECT id FROM invoices WHERE buyer_code = ? AND kind = 'finance' AND status <> 'cancelled' ORDER BY id DESC LIMIT 1");
    $stmt->execute([$code]);
    $invoiceId = (int) $stmt->fetchColumn();
    if (!$invoiceId) {
        return null;
    }
    $find = db()->prepare("SELECT id FROM enquiries WHERE type = 'finance' AND details LIKE ?");
    $find->execute(['%"invoice_id":' . $invoiceId . '%']);
    foreach ($find->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $app = finance_inhouse_get((int) $id);
        if ($app && (int) ($app['details']['invoice_id'] ?? 0) === $invoiceId && !empty($app['details']['approved_at']) && empty($app['details']['cancelled_at'])) {
            return $app;
        }
    }
    return null;
}

/** Approved finance clients with a viewing on a day (Y-m-d), for the gate's expected list. */
function finance_expected(string $date): array
{
    $out = [];
    foreach (db()->query("SELECT id FROM enquiries WHERE type = 'finance' AND details LIKE '%\"approved_at\"%' AND created_at >= NOW() - INTERVAL 90 DAY") as $row) {
        $app = finance_inhouse_get((int) $row['id']);
        if ($app && ($app['details']['viewing']['date'] ?? '') === $date) {
            $out[] = $app;
        }
    }
    return $out;
}

/** The Buyer's Code and visit details on WhatsApp, for a finance client (Pre-Auction has its own). */
function finance_code_whatsapp(array $app): string
{
    $d = $app['details'];
    $code = finance_buyer_code($app);
    $first = trim(explode(' ', trim((string) $app['name']))[0] ?? '') ?: 'there';
    $v = $d['viewing'] ?? [];
    $text = 'Hi ' . $first . ', this is ' . SITE_NAME . ' In-House Finance. Congratulations again on your approval for the ' . ($d['quote']['vehicle'] ?? 'vehicle') . ".\n\n"
        . "Your Buyer's Code: *" . $code . "*\n"
        . (!empty($v['date']) ? appt_client_line($v, true) . "\n" : "Book your test drive on your finance page — we confirm the time before you come.\n")
        . 'Where: our head office, ' . COMPANY_HEAD_OFFICE . "\n"
        . (!empty($d['section']) ? 'Your vehicle is in: ' . $d['section'] . "\n" : '')
        . "\nQuote the code at the gate with your ID and driver's licence — no code, no entry. Keep it private: we never ask for it by phone.\n"
        . finance_inhouse_link($d['quote']);
    return wa_link_to((string) $app['phone'], $text);
}

/** Step 3 begins: marks the application approved and sends the approval letter. */
function finance_inhouse_approve(int $enquiryId, bool $send = true): bool
{
    $app = finance_inhouse_get($enquiryId);
    if (!$app || empty($app['details']['quote'])) {
        return false;
    }
    $app['details']['approved_at'] = $app['details']['approved_at'] ?? date('Y-m-d H:i:s');
    if (!isset($app['details']['held']) && function_exists('vehicle_hold')) {
        $app['details']['held'] = vehicle_hold((int) $app['details']['quote']['vehicle_id']);   // deposit in: off the auction
    }
    $app['details']['approval_number'] = $app['details']['approval_number'] ?? ('MA-FA-' . date('Ymd') . '-' . $enquiryId);
    if (!$send) {
        $app['details']['code_pending'] = date('Y-m-d H:i:s');   // Admin → Codes & test drives
        finance_inhouse_save($enquiryId, $app['details']);
        return true;
    }
    finance_inhouse_save($enquiryId, $app['details']);
    $vehicle = find_vehicle(null, (int) $app['details']['quote']['vehicle_id']);
    return mail_finance_approval($app, $vehicle);
}

/** Every viewing and test drive slot lasts 1 hour 30 minutes. */
const VIEWING_SLOT_MINUTES = 90;

/** Head-office slots a client can ask for, Monday to Saturday: back-to-back 1h30 blocks. */
function finance_viewing_times(): array
{
    return ['08:00', '09:30', '11:00', '12:30', '14:00'];
}

/** null when the date and time are fine, otherwise what to tell the client. */
function finance_viewing_error(string $date, string $time): ?string
{
    $ts = strtotime($date . ' ' . $time);
    if (!preg_match('~^\d{4}-\d{2}-\d{2}$~', $date) || $ts === false || !in_array($time, finance_viewing_times(), true)) {
        return 'Please choose a date and a time.';
    }
    if ($ts < strtotime('tomorrow')) {
        return 'Please choose a date from tomorrow onwards.';
    }
    if ($ts > strtotime('+60 days')) {
        return 'Please choose a date within the next two months.';
    }
    if ((int) date('N', $ts) === 7) {
        return 'Our head office is closed on Sundays — please choose Monday to Saturday.';
    }
    return null;
}

function finance_viewing_label(string $date, string $time): string
{
    $end = ($ts = strtotime($date . ' ' . $time)) ? date('H:i', $ts + VIEWING_SLOT_MINUTES * 60) : '';
    return date('l j F Y', strtotime($date) ?: time()) . ' at ' . $time . ($end !== '' && preg_match('~^\d\d:\d\d$~', $time) ? '–' . $end : '');
}

/** The client asks for a date and time. */
function finance_viewing_request(array $app, string $date, string $time, string $note = '', array $handover = []): void
{
    $app['details']['viewing'] = ['status' => 'requested', 'date' => $date, 'time' => $time,
        'note' => mb_substr(trim($note), 0, 300), 'at' => date('Y-m-d H:i:s')] + $handover;
    finance_inhouse_save((int) $app['id'], $app['details']);
    mail_finance_viewing_office($app, 'requested');
}

/**
 * The office answers: confirms one time (the client's, or a slot the client accepted), or
 * offers open slots to choose from.
 *
 * @param list<array{0: string, 1: string}> $slots [date, time] pairs, for 'offered'
 */
function finance_viewing_answer(array $app, string $status, array $slots = [], string $note = '', string $by = 'office'): void
{
    $viewing = $app['details']['viewing'] ?? [];
    if ($status === 'confirmed' && $slots) {
        [$viewing['date'], $viewing['time']] = $slots[0];
    }
    $viewing['status'] = $status;
    $viewing['slots'] = $status === 'offered' ? $slots : [];
    $viewing['office_note'] = mb_substr(trim($note), 0, 400);
    $viewing['answered_at'] = date('Y-m-d H:i:s');
    $app['details']['viewing'] = $viewing;
    finance_inhouse_save((int) $app['id'], $app['details']);
    mail_finance_viewing_client($app);
    if ($by === 'client') {
        mail_finance_viewing_office($app, 'accepted');
    }
}

// ── Documents and proof of payment ─────────────────────────

/**
 * What a finance client uploads on their quotation page: key => [label, hint, most files].
 * Stored privately in uploads/finance/{application id}/ (blocked by .htaccess) and served by
 * finance-file.php to the client (with their link) and to the office.
 */
const FINANCE_DOCS = [
    'payment' => ['Proof of payment (deposit)', 'The bank\'s payment confirmation for your start-up deposit', 2],
    'id'      => ['ID or passport', 'A clear copy — both sides of a smart ID card', 2],
    'address' => ['Proof of address', 'Not older than three months: a municipal bill, bank statement or lease', 2],
    'bank'    => ['3 months\' bank statements', 'One PDF, or up to three files', 3],
    'income'  => ['Payslip or proof of income', 'Your most recent payslip, or proof of income if self-employed', 3],
    'licence' => ['Driver\'s licence', 'Needed before you drive the vehicle', 2],
];

const FINANCE_DOC_MAX_BYTES = 8 * 1024 * 1024;

/** Saves one uploaded document (images re-encoded, which strips metadata; PDFs checked). Returns an error or the stored entry. */
function finance_doc_store(array $file, int $enquiryId, string $kind): array
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'] ?? '')) {
        return ['error' => 'Please choose a file to upload.'];
    }
    if (($file['size'] ?? 0) > FINANCE_DOC_MAX_BYTES) {
        return ['error' => 'That file is larger than 8 MB. Please upload a smaller copy.'];
    }
    $dir = 'uploads/finance/' . $enquiryId;
    if (!is_dir(APP_ROOT . '/' . $dir) && !@mkdir(APP_ROOT . '/' . $dir, 0755, true)) {
        return ['error' => 'The upload folder could not be created. Please call the office.'];
    }
    $type = (string) (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $stem = $dir . '/' . $kind . '-' . date('Ymd-His') . '-' . bin2hex(random_bytes(6));
    if (str_starts_with($type, 'image/')) {
        if (!resize_image($file['tmp_name'], APP_ROOT . '/' . $stem . '.jpg', 2000, 85)) {
            return ['error' => 'That photo could not be read. Please try a JPG or PNG.'];
        }
        [$path, $type] = [$stem . '.jpg', 'image/jpeg'];
    } elseif ($type === 'application/pdf' && file_get_contents($file['tmp_name'], false, null, 0, 5) === '%PDF-') {
        if (!move_uploaded_file($file['tmp_name'], APP_ROOT . '/' . $stem . '.pdf')) {
            return ['error' => 'The file could not be saved. Please try again.'];
        }
        [$path, $type] = [$stem . '.pdf', 'application/pdf'];
    } else {
        return ['error' => 'Please upload a photo (JPG or PNG) or a PDF.'];
    }
    return ['path' => $path, 'type' => $type, 'name' => mb_substr((string) ($file['name'] ?? ''), 0, 120), 'at' => date('Y-m-d H:i:s')];
}

/**
 * Takes the files a client chose for one document. Returns [saved count, error].
 * The document goes back to "waiting for review"; the office is told.
 */
function finance_doc_upload(array $app, string $kind, array $files): array
{
    if (!isset(FINANCE_DOCS[$kind])) {
        return [0, 'Please choose which document this is.'];
    }
    // Normalise one or many files from $_FILES.
    $list = [];
    if (is_array($files['name'] ?? null)) {
        foreach ($files['name'] as $i => $name) {
            $list[] = ['name' => $name, 'type' => $files['type'][$i] ?? '', 'tmp_name' => $files['tmp_name'][$i] ?? '',
                'error' => $files['error'][$i] ?? UPLOAD_ERR_NO_FILE, 'size' => $files['size'][$i] ?? 0];
        }
    } elseif ($files) {
        $list[] = $files;
    }
    $list = array_values(array_filter($list, static fn($f) => ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE));
    if (!$list) {
        return [0, 'Please choose a file to upload.'];
    }
    $doc = $app['details']['docs'][$kind] ?? ['files' => [], 'status' => 'pending'];
    if (($doc['status'] ?? '') === 'redo') {
        $doc['files'] = [];   // asked for again: the new upload replaces the old one
    }
    $max = (int) FINANCE_DOCS[$kind][2];
    $saved = 0;
    $error = '';
    foreach (array_slice($list, 0, $max) as $f) {
        $stored = finance_doc_store($f, (int) $app['id'], $kind);
        if (isset($stored['error'])) {
            $error = $stored['error'];
            continue;
        }
        $doc['files'][] = $stored;
        $saved++;
    }
    if ($saved > 0) {
        $doc['files'] = array_slice($doc['files'], -$max);   // keep the latest
        $doc['status'] = 'pending';
        $doc['note'] = '';
        $app['details']['docs'][$kind] = $doc;
        finance_inhouse_save((int) $app['id'], $app['details']);
        mail_after_response(static function () use ($app, $kind): void {
            mail_finance_doc_office($app, $kind);
        });
    }
    return [$saved, $error];
}

/**
 * A client who applies again (another vehicle) keeps the documents they already gave us: the latest
 * copy of each, from their earlier applications (same email or cellphone), is copied into the new
 * application with its status. Not carried over: proof of payment (it belongs to one deposit), anything
 * we asked for again, files already deleted, and proof of address or bank statements over 3 months old.
 * Files are copied, not shared, so the POPIA clean-up of one application never empties another.
 *
 * @return string[] the document names carried over
 */
function finance_docs_carry_over(int $newId, string $email, string $phone): array
{
    $app = finance_inhouse_get($newId);
    if (!$app) {
        return [];
    }
    $stmt = db()->prepare("SELECT id, details FROM enquiries WHERE type = 'finance' AND id <> ? AND (email = ? OR (phone <> '' AND phone = ?))
        AND details LIKE '%\"docs\"%' ORDER BY id DESC LIMIT 10");
    $stmt->execute([$newId, $email, $phone]);
    $carried = [];
    foreach ($stmt->fetchAll() as $old) {
        $docs = (json_decode((string) $old['details'], true) ?: [])['docs'] ?? [];
        foreach ($docs as $kind => $doc) {
            if ($kind === 'payment' || isset($carried[$kind]) || !isset(FINANCE_DOCS[$kind]) || !empty($app['details']['docs'][$kind]['files'])
                || ($doc['status'] ?? '') === 'redo' || !empty($doc['deleted_at']) || empty($doc['files'])) {
                continue;
            }
            $newest = max(array_map(static fn($f) => strtotime((string) ($f['at'] ?? '')) ?: 0, $doc['files']));
            if (in_array($kind, ['address', 'bank'], true) && $newest < strtotime('-90 days')) {
                continue;   // must be recent: they upload a fresh one
            }
            $dir = 'uploads/finance/' . $newId;
            if (!is_dir(APP_ROOT . '/' . $dir) && !@mkdir(APP_ROOT . '/' . $dir, 0755, true)) {
                return array_values($carried);
            }
            $files = [];
            foreach ($doc['files'] as $f) {
                $src = APP_ROOT . '/' . ltrim((string) ($f['path'] ?? ''), '/');
                $dest = $dir . '/' . $kind . '-' . date('Ymd-His') . '-' . bin2hex(random_bytes(6)) . '.' . pathinfo($src, PATHINFO_EXTENSION);
                if (is_file($src) && @copy($src, APP_ROOT . '/' . $dest)) {
                    $files[] = ['path' => $dest] + $f;
                }
            }
            if ($files) {
                $app['details']['docs'][$kind] = ['files' => $files, 'status' => ($doc['status'] ?? '') === 'ok' ? 'ok' : 'pending', 'note' => '',
                    'carried_from' => (int) $old['id'], 'carried_at' => date('Y-m-d H:i:s')];
                $carried[$kind] = FINANCE_DOCS[$kind][0];
            }
        }
    }
    if ($carried) {
        finance_inhouse_save($newId, $app['details']);
    }
    return array_values($carried);
}

/** The office accepts a document, or asks for it again with a reason (the client is emailed). */
function finance_doc_decide(array $app, string $kind, string $status, string $note = ''): bool
{
    if (!isset($app['details']['docs'][$kind]) || !in_array($status, ['ok', 'redo'], true)) {
        return false;
    }
    $app['details']['docs'][$kind]['status'] = $status;
    $app['details']['docs'][$kind]['note'] = mb_substr(trim($note), 0, 300);
    finance_inhouse_save((int) $app['id'], $app['details']);
    if ($status === 'redo') {
        mail_finance_doc_redo($app, $kind);
    }
    return true;
}

/** Counts for the admin list: received, accepted, to review; and whether proof of payment is in. */
function finance_doc_summary(array $details): array
{
    $docs = $details['docs'] ?? [];
    $count = static fn(string $st) => count(array_filter($docs, static fn($d) => ($d['status'] ?? '') === $st));
    return ['received' => count(array_filter($docs, static fn($d) => !empty($d['files']))), 'total' => count(FINANCE_DOCS),
        'ok' => $count('ok'), 'pending' => $count('pending'), 'redo' => $count('redo'),
        'payment' => !empty($docs['payment']['files'])];
}

/** The link to one uploaded file (needs the application's quotation link). */
function finance_doc_url(array $stored, string $kind, int $index): string
{
    return url('finance-file.php', ['t' => $stored['token'], 'd' => $kind, 'i' => $index]);
}

// ── The PDF ──────────────────────────────────────────────────

/** The approved 3-page quotation, as PDF bytes. */
function finance_quotation_pdf(array $q): string
{
    require_once __DIR__ . '/fpdf/fpdf.php';
    $pdf = new FinanceQuotationPdf($q);
    return $pdf->render();
}

if (is_file(__DIR__ . '/fpdf/fpdf.php')) {
    require_once __DIR__ . '/fpdf/fpdf.php';

    /**
     * Draws the quotation in points from the top-left, matching the ReportLab template's layout.
     */
    class FinanceQuotationPdf extends FPDF
    {
        private const GREEN = [21, 58, 38];
        private const GOLD = [201, 162, 75];
        private const CREAM = [250, 243, 224];
        private const MINT = [232, 242, 234];
        private const GREYBG = [242, 244, 243];
        private const RULE = [213, 221, 215];
        private const INK = [34, 34, 34];
        private const MUTED = [102, 102, 102];
        private const CTA = [47, 107, 69];
        private const WHITE = [255, 255, 255];
        private const M = 42.51969;
        private const W = 510.24;
        private const TOP = 59.5;

        private array $q;
        private string $docTitle = 'Finance Quotation';
        private int $pageTotal = 3;

        public function __construct(array $q)
        {
            parent::__construct('P', 'pt', 'A4');
            $this->q = $q;
            $this->SetAutoPageBreak(false);
            $this->SetMargins(self::M, self::TOP, self::M);
            $this->SetTitle('Momentum Finance Quotation - ' . ($q['client'] ?? ''), true);
            $this->SetAuthor('Momentum Auctions', true);
        }

        // ── helpers ──
        private static function t(string $s): string
        {
            $s = str_replace(["\u{00A0}", '’', '‘', '“', '”'], [' ', "'", "'", '"', '"'], $s);
            $out = @iconv('UTF-8', 'CP1252//TRANSLIT//IGNORE', $s);
            return $out === false ? $s : $out;
        }

        private static function rand(float $x, bool $cents = false): string
        {
            return 'R' . number_format($x, $cents ? 2 : 0, '.', ',');
        }

        private function fill(array $c): void { $this->SetFillColor(...$c); }
        private function ink(array $c): void { $this->SetTextColor(...$c); }
        private function stroke(array $c): void { $this->SetDrawColor(...$c); }

        private function box(float $x, float $y, float $w, float $h, ?array $fill, ?array $line = null, float $lw = .5): void
        {
            if ($fill) {
                $this->fill($fill);
            }
            if ($line) {
                $this->stroke($line);
                $this->SetLineWidth($lw);
            }
            $this->Rect($x, $y, $w, $h, ($fill ? 'F' : '') . ($line ? 'D' : ''));
        }

        private function hline(float $x1, float $x2, float $y, array $c, float $lw): void
        {
            $this->stroke($c);
            $this->SetLineWidth($lw);
            $this->Line($x1, $y, $x2, $y);
        }

        /** Starts a new page when $need points will not fit above the footer; returns where to carry on. */
        private function room(float $y, float $need): float
        {
            if ($y + $need <= 780) {
                return $y;
            }
            $this->AddPage();
            return self::TOP;
        }

        /** Up to four vehicle photos side by side (JPEG files from letter_photos()). Returns the height used. */
        private function photoStrip(float $y, array $files): float
        {
            $files = array_slice(array_values($files), 0, 4);
            if (!$files) {
                return 0.0;
            }
            $gap = 6.0;
            $w = (self::W - $gap * 3) / 4;
            $h = $w * 0.62;
            foreach ($files as $i => $file) {
                $x = self::M + $i * ($w + $gap);
                try {
                    $this->Image($file, $x, $y, $w, $h, 'JPG');
                    $this->box($x, $y, $w, $h, null, self::GOLD, .8);
                } catch (Throwable) {
                    $this->box($x, $y, $w, $h, self::GREYBG, self::RULE);
                }
            }
            return $h;
        }

        private function checkbox(float $x, float $y, float $size): void
        {
            $this->box($x, $y, $size, $size, null, self::GREEN, 1);
        }

        /**
         * Rich text with <b>…</b> and <br>, wrapped to $w. Returns the height used.
         * $draw = false only measures.
         */
        private function rich(float $x, float $y, float $w, string $text, float $size, float $leading, array $color,
                              string $align = 'L', bool $bold = false, bool $draw = true): float
        {
            $lines = [[]];
            $parts = preg_split('~(<b>|</b>|<br\s*/?>)~', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];
            $isBold = $bold;
            $lineWidth = 0.0;
            foreach ($parts as $part) {
                if ($part === '<b>') { $isBold = true; continue; }
                if ($part === '</b>') { $isBold = $bold; continue; }
                if (preg_match('~^<br~', $part)) { $lines[] = []; $lineWidth = 0.0; continue; }
                foreach (preg_split('~(\s+)~', self::t($part), -1, PREG_SPLIT_DELIM_CAPTURE) ?: [] as $word) {
                    if ($word === '') {
                        continue;
                    }
                    $this->SetFont('Helvetica', $isBold ? 'B' : '', $size);
                    $isSpace = trim($word) === '';
                    $ww = $this->GetStringWidth($isSpace ? ' ' : $word);
                    if ($isSpace) {
                        if ($lines[count($lines) - 1]) {
                            $lines[count($lines) - 1][] = [' ', $isBold, $ww];
                            $lineWidth += $ww;
                        }
                        continue;
                    }
                    if ($lineWidth + $ww > $w + .01 && $lines[count($lines) - 1]) {
                        $last = &$lines[count($lines) - 1];
                        while ($last && end($last)[0] === ' ') { array_pop($last); }
                        unset($last);
                        $lines[] = [];
                        $lineWidth = 0.0;
                    }
                    $lines[count($lines) - 1][] = [$word, $isBold, $ww];
                    $lineWidth += $ww;
                }
            }
            if ($draw) {
                $this->ink($color);
                foreach ($lines as $i => $line) {
                    while ($line && end($line)[0] === ' ') { array_pop($line); }
                    $total = array_sum(array_column($line, 2));
                    $cx = $align === 'R' ? $x + $w - $total : ($align === 'C' ? $x + ($w - $total) / 2 : $x);
                    $base = $y + $i * $leading + ($leading + $size * .7) / 2;
                    foreach ($line as [$word, $b, $ww]) {
                        if ($word !== ' ') {
                            $this->SetFont('Helvetica', $b ? 'B' : '', $size);
                            $this->Text($cx, $base, $word);
                        }
                        $cx += $ww;
                    }
                }
            }
            return count($lines) * $leading;
        }

        private function bar(float $y, string $text): float
        {
            $this->box(self::M, $y, self::W, 22.5, self::GREEN);
            $this->hline(self::M, self::M + self::W, $y + 22.5 + .75, self::GOLD, 1.5);
            $this->ink(self::WHITE);
            $this->SetFont('Helvetica', 'B', 9.5);
            $this->Text(self::M + 8, $y + 22.5 - 7.5, self::t($text));
            return $y + 22.5 + 1.5;
        }

        /** Two-column label table; $heights fixes the row heights (values centred), otherwise rows grow. */
        private function labelTable(float $y, array $rows, array $labelBg, ?array $heights = null): float
        {
            $lw = 113.3858;
            $vw = self::W - $lw;
            foreach ($rows as $i => [$label, $value]) {
                $hVal = $this->rich(0, 0, $vw - 12, $value, 8.8, 11.5, self::INK, 'L', false, false);
                $hLab = $this->rich(0, 0, $lw - 12, $label, 8.8, 11.5, self::INK, 'L', true, false);
                $h = $heights[$i] ?? max($hVal, $hLab) + 12;
                $this->box(self::M, $y, $lw, $h, $labelBg, self::RULE);
                $this->box(self::M + $lw, $y, $vw, $h, null, self::RULE);
                $ty = $heights !== null ? $y + ($h - 11.5) / 2 : $y + 6;
                $this->rich(self::M + 6, $heights !== null ? $y + ($h - $hLab) / 2 : $ty, $lw - 12, $label, 8.8, 11.5, self::INK, 'L', true);
                if ($value !== '') {
                    $this->rich(self::M + $lw + 6, $heights !== null ? $y + ($h - $hVal) / 2 : $ty, $vw - 12, $value, 8.8, 11.5, self::INK);
                }
                $y += $h;
            }
            return $y;
        }

        private function letterhead(float $y): void
        {
            $M = self::M;
            $W = self::W;
            $this->Image(APP_ROOT . '/assets/img/momentum-quote-logo.png', $M, $y, 73.7, 73.7);
            $tx = $M + 85.04;
            $tw = $W - 85.04;
            $ty = $y + (73.7 - 62) / 2;
            $this->rich($tx, $ty, $tw, 'Momentum Auctions (Pty) Ltd', 15, 18, self::GREEN, 'L', true);
            $this->rich($tx, $ty + 18, $tw, COMPANY_REGISTRATION . '<br>' . self::GROUNDS
                . '<br>' . COMPANY_PHONE . ' · info@momentumauctions.co.za · momentumauctions.co.za', 8, 11, self::MUTED);
            $this->ink(self::GREEN);
            $this->SetFont('Helvetica', 'B', 7);
            $cx = $tx;
            foreach (str_split('TRADING AS MOMENTUM AUCTIONS') as $ch) {   // letter-spaced, as on the approved quotation
                if ($ch !== ' ') {
                    $this->Text($cx, $ty + 51 + 8.3, $ch);
                }
                $cx += ($ch === ' ' ? 7 : $this->GetStringWidth($ch)) + 2;
            }
            $this->hline($M, $M + $W, $y + 79.7, self::GOLD, 1);
        }

        public function Header(): void
        {
            $this->box(0, 0, 595.28, 36.85, self::GREEN);
            $this->box(0, 36.85, 595.28, 2.83, self::GOLD);
            $x = self::M;
            if ($this->PageNo() > 1) {
                $this->Image(APP_ROOT . '/assets/img/momentum-quote-logo.png', self::M, 4.25, 31.18, 31.18);
                $x = 82.2;
            }
            $this->ink(self::WHITE);
            $this->SetFont('Helvetica', 'B', 9);
            $this->Text($x, 22.11, 'Momentum Auctions  |  ' . $this->docTitle);
            $this->SetFont('Helvetica', '', 8);
            $right = self::t(COMPANY_PHONE . '  ·  info@momentumauctions.co.za');
            $this->Text(595.28 - self::M - $this->GetStringWidth($right), 22.11, $right);
        }

        public function Footer(): void
        {
            $this->hline(self::M, 595.28 - self::M, 793.7, self::GOLD, .8);
            $this->ink(self::MUTED);
            $this->SetFont('Helvetica', 'B', 7);
            $this->Text(self::M, 803.62, 'Momentum Auctions (Pty) Ltd');
            $this->SetFont('Helvetica', '', 7);
            $this->Text(self::M, 812.13, self::t(COMPANY_REGISTRATION . ' · Auction warehouse: ' . self::GROUNDS));
            $this->Text(self::M, 820.63, self::t(COMPANY_PHONE . ' · info@momentumauctions.co.za · momentumauctions.co.za'));
            $p = 'Page ' . $this->PageNo() . ' of ' . ($this->pageTotal > 0 ? $this->pageTotal : '{nb}');
            $this->Text(595.28 - self::M - $this->GetStringWidth($p), 820.63, $p);
        }

        private const GROUNDS = COMPANY_ADDRESS;
        private const HEAD_OFFICE = COMPANY_HEAD_OFFICE;

        public function render(): string
        {
            $q = $this->q;
            $M = self::M;
            $W = self::W;
            $dep = self::rand($q['deposit']);
            $rate = rtrim(rtrim(number_format($q['rate'], 2, '.', ''), '0'), '.');
            $plans = $q['plans'];
            $first = $plans[0]['months'] ?? 6;
            $lastTerm = $plans ? end($plans)['months'] : 48;
            $esc = static fn(string $s): string => str_replace(['<', '>'], ['‹', '›'], $s);

            // ── Page 1 ──
            $this->AddPage();
            $y = self::TOP;
            $this->letterhead($y);
            $y += 80.2 + 8;
            $y += $this->rich($M, $y, $W, 'Your personalised finance quotation', 20, 24, self::GREEN, 'L', true) + 3;
            $y += $this->rich($M, $y, $W, 'Prepared for <b>' . $esc($q['client']) . '</b>  ·  Quotation date: ' . $q['date']
                . '  ·  Ref. ' . $q['number'], 9, 12.5, self::INK) + 3;
            $y += $this->rich($M, $y, $W, 'Here is your personalised in-house finance quotation for the vehicle you have selected, with flexible '
                . 'repayment terms from ' . $first . ' to ' . $lastTerm . ' months, structured around an approved deposit of <b>' . $dep
                . '</b>. Please confirm your deposit and preferred term on page 3.', 9, 12.5, self::INK) + 8;
            $y = $this->bar($y, 'YOUR SELECTED VEHICLE') + 6;
            $y += $this->rich($M, $y, $W, $esc($q['vehicle']), 15, 19, self::GREEN, 'L', true) + 3;
            if ($q['description'] !== '') {
                $y += $this->rich($M, $y, $W, $esc($q['description']), 9, 12.5, self::INK);
            }
            $y += 6;
            // Specs
            $cols = [79.37008, 175.74802, 79.37008, 175.74802];
            $specs = [['Year', $q['year'], 'Mileage', $q['mileage']], ['Transmission', $q['transmission'], 'Body type', $q['body_type']],
                      ['Model', $q['model'], 'Location', $q['location']]];
            foreach ($specs as $row) {
                $x = $M;
                foreach ($row as $i => $cell) {
                    $this->box($x, $y, $cols[$i], 21.5, $i % 2 === 0 ? self::MINT : null, self::RULE);
                    $this->SetFont('Helvetica', $i % 2 ? 'B' : '', $i % 2 ? 8.8 : 8.5);
                    $this->ink($i % 2 ? self::INK : self::MUTED);
                    $s = self::t((string) $cell);
                    while ($this->GetStringWidth($s) > $cols[$i] - 12 && strlen($s) > 3) {
                        $s = substr($s, 0, -2) . '.';
                    }
                    $this->Text($x + 6, $y + 13.8, $s);
                    $x += $cols[$i];
                }
                $y += 21.5;
            }
            $y += 8;
            // Price box
            $lw = 331.6535;
            $this->box($M, $y, $W, 80, self::CREAM, self::GOLD, 1);
            $this->hline($M, $M + $W, $y + 31, self::GOLD, .4);
            $this->hline($M, $M + $W, $y + 55.5, self::GOLD, .4);
            $this->rich($M + 9, $y + 9.25, $lw, 'Pre-Auction / cash price', 10, 12.5, self::INK);
            $this->rich($M + $lw, $y + 6, $W - $lw - 9, self::rand($q['price']), 16, 19, self::GREEN, 'R', true);
            $this->rich($M + 9, $y + 31 + 6, $lw, 'Approved deposit (deducted from the price)', 9.5, 12.5, self::INK);
            $this->rich($M + $lw, $y + 31 + 6, $W - $lw - 9, $dep, 12, 12.5, self::GREEN, 'R', true);
            $this->rich($M + 9, $y + 55.5 + 6, $lw, 'Amount financed', 9.5, 12.5, self::INK, 'L', true);
            $this->rich($M + $lw, $y + 55.5 + 6, $W - $lw - 9, self::rand($q['financed']), 12, 12.5, self::GREEN, 'R', true);
            $y += 80 + 9;
            // Terms table
            $widths = array_map(static fn($f) => $W * $f, [.14, .14, .17, .20, .18, .17]);
            $heads = ['Term', 'Deposit', 'Amount financed', 'Est. monthly<br>instalment', 'Total repayment', 'Total interest'];
            $this->box($M, $y, $W, 34, self::GREEN);
            $x = $M;
            foreach ($heads as $i => $h) {
                $hh = $this->rich(0, 0, $widths[$i] - 12, $h, 8.5, 11, self::WHITE, 'C', true, false);
                $this->rich($x + 6, $y + (34 - $hh) / 2, $widths[$i] - 12, $h, 8.5, 11, self::WHITE, 'C', true);
                $x += $widths[$i];
            }
            $y += 34;
            foreach ($plans as $i => $p) {
                if ($i % 2 === 1) {
                    $this->box($M, $y, $W, 24.5, self::CREAM);
                }
                $this->hline($M, $M + $W, $y + 24.5, self::RULE, .4);
                $cells = [[$p['months'] . ' months', true, self::INK], [$dep, false, self::INK], [self::rand($q['financed']), false, self::INK],
                          [self::rand($p['monthly'], true), true, self::GREEN], [self::rand($p['total']), false, self::INK], [self::rand($p['interest']), false, self::INK]];
                $x = $M;
                foreach ($cells as $c => [$text, $b, $color]) {
                    $this->rich($x + 6, $y + 6, $widths[$c] - 12, $text, 9, 12.5, $color, 'C', $b);
                    $x += $widths[$c];
                }
                $y += 24.5;
            }
            $y += 4;
            $this->rich($M, $y, $W, 'Instalments are estimates calculated at ' . $rate . '% p.a., compounded monthly, over the amount financed. '
                . 'Total repayment and total interest exclude the ' . $dep . ' deposit. Figures exclude licensing, delivery and any '
                . 'auction fees. The final rate, term and instalment are confirmed in writing by Momentum Auctions.', 7.5, 10, self::MUTED);

            // ── Page 2 ──
            $this->AddPage();
            $y = $this->bar(self::TOP, 'YOUR ' . $dep . " DEPOSIT: WHAT IT DOES AND DOESN'T COMMIT YOU TO") + 5;
            $y = $this->labelTable($y, [
                ['Purpose', 'Your deposit of ' . $dep . ' secures the vehicle in your name and activates your in-house finance agreement. '
                    . 'It is not an additional cost: it is deducted from the vehicle price and counts directly toward what you owe.'],
                ['Test drive & inspection', 'You are entitled to view the vehicle and take a supervised test drive before any deal is '
                    . 'finalised. Finance test drives take place at our head office, ' . self::HEAD_OFFICE . ". Bring your Buyer's Code."],
                ["Buyer's Code", "Once your deposit clears, we send a unique six-digit Buyer's Code to your phone. It is your entry pass: "
                    . 'no code, no entry. Keep it safe and do not share it.'],
                ['No credit checks', 'No credit, ITC or bureau checks are run. Blacklisted and debt-review clients are welcome.'],
                ['If you change your mind', 'Any admin charge retained on withdrawal is confirmed by Momentum Auctions before you pay your deposit.'],
            ], self::CREAM) + 10;
            $y = $this->bar($y, 'DOCUMENTS WE NEED FROM YOU TO FINALISE YOUR APPLICATION') + 5;
            $half = $W / 2;
            $docs = '<b>Documents required</b><br>Required: Copy of valid South African ID document<br>'
                . 'Required: Proof of residential address, not older than three months<br>'
                . "Required: 3 months' bank statements<br>Required: Recent payslip or proof of income";
            $why = '<b>Why our in-house finance</b><br>No credit checks, ITC checks or bureau inquiries of any kind<br>'
                . 'Blacklisted and debt-review clients welcome<br>Flexible repayment terms: you choose<br>'
                . 'Your deposit is deducted from the price<br>Pay more than the minimum to lower your instalment';
            $noteText = 'Upload these securely on your finance page (the link in your email), with your proof of payment once the deposit is paid.';
            $h = max($this->rich(0, 0, $half - 18, $docs, 8.8, 11.5, self::INK, 'L', false, false) + 11.5
                     + $this->rich(0, 0, $half - 18, $noteText, 7.5, 11.5, self::MUTED, 'L', false, false),
                     $this->rich(0, 0, $half - 18, $why, 8.8, 11.5, self::INK, 'L', false, false)) + 16;
            $this->box($M, $y, $half, $h, self::GREYBG, self::RULE);
            $this->box($M + $half, $y, $half, $h, self::CREAM, self::GOLD, 1);
            $dh = $this->rich($M + 9, $y + 8, $half - 18, $docs, 8.8, 11.5, self::INK);
            $this->rich($M + 9, $y + 8 + $dh + 11.5, $half - 18, $noteText, 7.5, 11.5, self::MUTED);
            $this->rich($M + $half + 9, $y + 8, $half - 18, $why, 8.8, 11.5, self::INK);
            $y += $h + 10;
            $y = $this->bar($y, 'GENERAL TERMS') + 5;
            foreach ([
                'All figures in this quotation are estimates for planning purposes and are subject to the final agreement, lender terms, and confirmation at the point of sale.',
                'This offer only applies while the vehicle has not received a bid. The moment a lot receives its first bid, it moves into competitive auction and can no longer be financed this way.',
                'Instalments are calculated at ' . $rate . '% p.a., compounded monthly. The rate, term and instalment are set out in writing before you sign.',
                'Figures exclude licensing, delivery and any auction fees.',
                'This quotation is valid for ' . FINANCE_QUOTE_VALID_DAYS . ' days from its date, and only while the vehicle has no bid.',
                'The vehicle stays the property of Momentum Auctions until paid in full. Comprehensive insurance is required; instalments are collected by debit order on pay day, and you may settle early at any time.',
                'If we cannot approve your finance after your deposit is paid, your deposit is refunded in full.',
                'Momentum Auctions will never pressure you into a decision or request payment without proper verification. If anything about this process feels off, contact us directly using the details on page 3.',
            ] as $line) {
                $this->rich($M, $y, 10, '•', 9, 12.5, self::INK);
                $y += $this->rich($M + 10, $y, $W - 10, $line, 9, 12.5, self::INK) + 3;
            }

            // ── Page 3 ──
            $this->AddPage();
            $y = $this->bar(self::TOP, 'CONFIRM YOUR DEPOSIT & PREFERRED TERM') + 5;
            $y += $this->rich($M, $y, $W, 'To move your application forward, please choose your monthly plan on the link in your email, or complete '
                . 'this page and return it to us by email or WhatsApp. Once you have confirmed, we will send you your invoice for the '
                . $dep . ' deposit.', 9, 12.5, self::INK) + 6;
            $this->box($M, $y, $W, 39, self::CREAM, self::GOLD, 1);
            $this->checkbox($M + 8, $y + 14.5, 10);
            $ct = '<b>Deposit confirmation.</b> I confirm that I am able to pay the approved deposit of <b>' . $dep
                . '</b> to secure and activate my finance agreement for the ' . $esc($q['vehicle']) . '.';
            $ch = $this->rich(0, 0, $W - 34.35 - 8, $ct, 8.8, 11.5, self::INK, 'L', false, false);
            $this->rich($M + 34.35, $y + (39 - $ch) / 2, $W - 34.35 - 8, $ct, 8.8, 11.5, self::INK);
            $y += 39 + 8;
            $y += $this->rich($M, $y, $W, '<b>My preferred repayment term</b> (tick one):', 9, 12.5, self::INK) + 4;
            $cw = $W / 4;
            $rows = (int) ceil(count($plans) / 4);
            for ($i = 0; $i < $rows * 4; $i++) {
                $cx = $M + ($i % 4) * $cw;
                $cy = $y + intdiv($i, 4) * 40;
                $this->box($cx, $cy, $cw, 40, self::GREYBG, self::RULE);
                if (isset($plans[$i])) {
                    $this->checkbox($cx + 7, $cy + 7 + 2.5, 8);
                    $this->rich($cx + 7 + 12.34, $cy + 7, 103, $plans[$i]['months'] . ' months', 8.8, 13, self::INK, 'L', true);
                    $this->rich($cx + 7 + 12.34, $cy + 20, 103, self::rand($plans[$i]['monthly'], true) . ' / month', 7.5, 13, self::MUTED);
                }
            }
            $y += $rows * 40 + 8;
            $y = $this->labelTable($y, [['Full name', $q['client'] === 'Dear Client' ? '' : $esc($q['client'])], ['Signature', ''], ['Date', '']],
                self::GREYBG, [25.51181, 36.85039, 25.51181]) + 10;
            $y = $this->bar($y, 'VERIFY OUR COMPANY DETAILS');
            $y = $this->labelTable($y, [
                ['Registered name', 'Momentum Auctions (Pty) Ltd'], ['Registration No.', COMPANY_REG_NO],
                ['VAT No.', COMPANY_TAX_NO], ['Auction warehouse', self::GROUNDS], ['Head office', self::HEAD_OFFICE],
                ['Phone', COMPANY_PHONE], ['Email', 'info@momentumauctions.co.za'], ['Website', 'momentumauctions.co.za'],
            ], self::GREYBG, array_fill(0, 8, 19.5)) + 3;
            $y += $this->rich($M, $y, $W, 'You are welcome to verify these details with us directly. Banking details are issued only on your official tax '
                . 'invoice. Please confirm them with us by phone before making any payment.', 7.5, 10, self::MUTED) + 8;
            $ctaText = 'Choose your monthly plan on the link in your email, or return this page with your deposit confirmation and preferred '
                . 'term, and send through the required documents so we can finalise your file.';
            $h = 8 + 12.5 + 6 + $this->rich(0, 0, $W - 18, $ctaText, 9, 12.5, self::WHITE, 'L', false, false) + 9;
            $this->box($M, $y, $W, $h, self::CTA);
            $this->rich($M + 9, $y + 8, $W - 18, 'READY TO MAKE IT YOURS?', 9.5, 12.5, self::WHITE, 'L', true);
            $this->rich($M + 9, $y + 8 + 12.5 + 6, $W - 18, $ctaText, 9, 12.5, self::WHITE);

            return $this->Output('S');
        }

        /**
         * A one-page letter on the company letterhead.
         *
         * @param array{doc: string, title: string, refs: list<string>, to: list<string>, greeting: string, re: string,
         *              intro: string, table_title?: string, rows?: list<array{0: string, 1: string}>, highlight?: array{0: string, 1: string},
         *              sections?: list<array{0: string, 1: list<string>}>, note?: string, closing?: string} $L
         */
        public function renderLetter(array $L): string
        {
            $this->docTitle = $L['doc'];
            $this->pageTotal = 0;   // one page, or two when the photos push it over
            $this->AliasNbPages();
            $this->SetTitle('Momentum ' . $L['doc'], true);
            $M = self::M;
            $W = self::W;
            $this->SetAutoPageBreak(false);
            $this->AddPage();
            $y = self::TOP;
            $this->letterhead($y);
            $y += 80.2 + 10;
            $top = $y;
            $this->rich($M, $y, $W, implode('<br>', $L['refs']), 9, 12.5, self::INK, 'R');
            $y += $this->rich($M, $y, $W * .6, implode('<br>', $L['to']), 9, 12.5, self::INK) + 4;
            $y = max($y, $top + 12.5 * count($L['refs'])) + 5;
            $y += $this->rich($M, $y, $W, $L['title'], 19, 23, self::GREEN, 'L', true) + 3;
            $y += $this->rich($M, $y, $W, $L['greeting'], 9.5, 13, self::INK) + 4;
            $y += $this->rich($M, $y, $W, '<b>' . $L['re'] . '</b>', 9.5, 13, self::INK) + 4;
            $y += $this->rich($M, $y, $W, $L['intro'], 9.5, 13, self::INK) + 6;
            if (!empty($L['highlight'])) {
                [$label, $value] = $L['highlight'];
                $this->box($M, $y, $W, 40, self::CREAM, self::GOLD, 1);
                $this->rich($M + 12, $y + 13, $W * .6, $label, 10, 13, self::INK, 'L', true);
                $this->rich($M + $W * .45, $y + 9, $W * .55 - 12, $value, 17, 21, self::GREEN, 'R', true);
                $y += 40 + 6;
            }
            if (!empty($L['photos'])) {
                $y += $this->photoStrip($y, $L['photos']) + 6;
            }
            if (!empty($L['rows'])) {
                $y = $this->room($y, 30 + 18 * count($L['rows']));
                $y = $this->bar($y, $L['table_title'] ?? 'DETAILS') + 4;
                $y = $this->labelTable($y, $L['rows'], self::CREAM, !empty($L['grow']) ? null : array_fill(0, count($L['rows']), 18)) + 8;   // grow: long rows wrap
            }
            foreach ($L['sections'] ?? [] as [$heading, $lines]) {
                $y = $this->room($y, 60);
                $y = $this->bar($y, $heading) + 5;
                foreach ($lines as $line) {
                    $y = $this->room($y, $this->rich(0, 0, $W - 12, $line, 8.8, 12, self::INK, 'L', false, false) + 3);
                    $this->rich($M, $y, 10, '•', 9, 12.5, self::GREEN, 'L', true);
                    $y += $this->rich($M + 12, $y, $W - 12, $line, 8.8, 11.5, self::INK) + 2;
                }
                $y += 4;
            }
            if (!empty($L['note'])) {
                $y = $this->room($y, 32);
                $y += $this->rich($M, $y, $W, $L['note'], 7.5, 10, self::MUTED) + 6;
            }
            $y = $this->room($y, 27);
            $this->rich($M, $y, $W, ($L['closing'] ?? 'Yours sincerely,') . ' <b>' . ($L['from'] ?? 'Pre-Auction Department') . '</b><br>Momentum Auctions (Pty) Ltd · '
                . COMPANY_PHONE . ' · info@momentumauctions.co.za', 9, 12.5, self::INK);
            return $this->Output('S');
        }

        /**
         * A careers employment contract: letterhead, the parties, numbered clauses under green bars,
         * and a signature block. $C = career_contract_data().
         */
        public function renderContract(array $C): string
        {
            $this->docTitle = 'Employment Contract';
            $this->pageTotal = 0;
            $this->AliasNbPages();
            $this->SetTitle('Momentum Employment Contract - ' . $C['name'], true);
            $M = self::M;
            $W = self::W;
            $this->SetAutoPageBreak(false);
            $this->AddPage();
            $y = self::TOP;
            $this->letterhead($y);
            $y += 80.2 + 10;
            $y += $this->rich($M, $y, $W, $C['title'], 19, 23, self::GREEN, 'L', true) + 2;
            $y += $this->rich($M, $y, $W, $C['subtitle'], 9.5, 13, self::MUTED) + 8;
            $y = $this->bar($y, '1. THE PARTIES') + 5;
            $y += $this->rich($M, $y, $W, $C['employer'], 9, 12.5, self::INK) + 6;
            $y = $this->labelTable($y, $C['employee'], self::CREAM) + 4;
            $y += $this->rich($M, $y, $W, '("the Employee")', 9, 12.5, self::INK) + 8;
            foreach ($C['sections'] as [$heading, $paras]) {
                $y = $this->room($y, 60);
                $y = $this->bar($y, $heading) + 6;
                foreach ($paras as $para) {
                    $bullet = str_starts_with($para, '- ');
                    $text = $bullet ? substr($para, 2) : $para;
                    $indent = $bullet ? 14 : 0;
                    $y = $this->room($y, $this->rich(0, 0, $W - $indent, $text, 8.8, 11.8, self::INK, 'L', false, false) + 3);
                    if ($bullet) {
                        $this->rich($M + 4, $y, 10, '•', 9, 11.8, self::GREEN, 'L', true);
                    }
                    $y += $this->rich($M + $indent, $y, $W - $indent, $text, 8.8, 11.8, self::INK) + ($bullet ? 2 : 4);
                }
                $y += 4;
            }
            $y = $this->room($y, 150);
            $y = $this->bar($y, (count($C['sections']) + 2) . '. SIGNATURES') + 12;
            $y += $this->rich($M, $y, $W, 'Signed at ______________________________ on ______ / ______ / __________', 9, 12.5, self::INK) + 22;
            $colW = ($W - 24) / 3;
            foreach ([['For Momentum Auctions', $C['signatory']], ['Employee', $C['name']], ['Witness', '']] as $i => [$who, $printed]) {
                $x = $M + $i * ($colW + 12);
                $this->hline($x, $x + $colW, $y + 30, self::INK, .6);
                $this->rich($x, $y + 34, $colW, '<b>' . $who . '</b>', 8.5, 11, self::GREEN);
                $this->rich($x, $y + 47, $colW, 'Name: ' . ($printed !== '' ? $printed : '______________________'), 8, 11, self::INK);
                $this->rich($x, $y + 60, $colW, 'Date: ______________', 8, 11, self::INK);
            }
            $y += 82;
            $this->rich($M, $y, $W, $C['closing'], 7.8, 10.5, self::MUTED);
            return $this->Output('S');
        }

        /** The one-page approval letter, sent once the start-up deposit is in. */
        public function renderApproval(array $a, array $photos = []): string
        {
            $this->docTitle = 'Finance Approval Letter';
            $this->pageTotal = 0;
            $this->AliasNbPages();
            $this->SetTitle('Momentum Finance Approval - ' . $a['client'], true);
            $q = $this->q;
            $M = self::M;
            $W = self::W;
            $esc = static fn(string $s): string => str_replace(['<', '>'], ['‹', '›'], $s);
            $rate = rtrim(rtrim(number_format($q['rate'], 2, '.', ''), '0'), '.');
            $this->AddPage();
            $y = self::TOP;
            $this->letterhead($y);
            $y += 80.2 + 10;
            $this->rich($M, $y, $W, 'Date: ' . $a['date'] . '<br>Ref.: ' . $a['number'] . '<br>Quotation: ' . $q['number'], 9, 12.5, self::INK, 'R');
            $y += $this->rich($M, $y, $W, '<b>' . $esc($a['client']) . '</b>' . ($a['phone'] !== '' ? '<br>' . $esc($a['phone']) : '')
                . ($a['email'] !== '' ? '<br>' . $esc($a['email']) : ''), 9, 12.5, self::INK) + 4;
            $y = max($y, self::TOP + 80.2 + 10 + 37.5) + 8;
            $y += $this->rich($M, $y, $W, 'Your finance approval', 20, 24, self::GREEN, 'L', true) + 6;
            $y += $this->rich($M, $y, $W, 'Dear ' . $esc($a['first']) . ',', 9.5, 13, self::INK) + 5;
            $y += $this->rich($M, $y, $W, '<b>RE: IN-HOUSE FINANCE APPROVAL — ' . $esc(strtoupper($q['vehicle'])) . '</b>', 9.5, 13, self::INK) + 5;
            $y += $this->rich($M, $y, $W, 'We are pleased to confirm that your application for Momentum Auctions in-house finance has been <b>approved</b>, '
                . 'and that we have received your start-up deposit of <b>' . self::rand($q['deposit']) . '</b>. The vehicle below is now held in your name '
                . 'while we finalise your agreement. The approved terms are:', 9.5, 13, self::INK) + 8;
            if ($photos) {
                $y += $this->photoStrip($y, $photos) + 9;
            }
            $y = $this->room($y, 160);
            $y = $this->bar($y, 'APPROVED FINANCE DETAILS') + 5;
            $y = $this->labelTable($y, [
                ['Vehicle', $esc($q['vehicle']) . ($a['stock'] !== '' ? '  (stock no. ' . $esc($a['stock']) . ')' : '')],
                ...(($a['vin'] ?? '') !== '' ? [['VIN', $a['vin'] . ' (approved clients only)']] : []),
                ['Pre-Auction price', self::rand($q['price'])],
                ['Deposit received', self::rand($q['deposit'])],
                ['Amount financed', self::rand($q['financed'])],
                ['Repayment term', $a['months'] . ' months'],
                ['Monthly instalment', '<b>' . self::rand($a['monthly'], true) . '</b> (estimate at ' . $rate . '% p.a., compounded monthly)'],
                ...(($a['code'] ?? '') !== '' ? [['Buyer\'s Code', '<b>' . $a['code'] . '</b>  (your gate pass for the viewing — keep it private)']] : []),
            ], self::CREAM, array_fill(0, 6 + (($a['vin'] ?? '') !== '' ? 1 : 0) + (($a['code'] ?? '') !== '' ? 1 : 0), 18)) + 8;
            $y = $this->room($y, 60);
            $y = $this->bar($y, 'YOUR NEXT STEPS') + 7;
            foreach ([
                '<b>Book your viewing and test drive.</b> Choose a date and time on your quotation page (link in your email). We confirm it, or offer you the nearest open slots. Viewings for finance clients take place at our head office, ' . self::HEAD_OFFICE . '.',
                "<b>Bring</b> your ID, your driver's licence and your six-digit Buyer's Code. No code, no entry.",
                "<b>Documents.</b> If you have not yet uploaded them on your finance page: a copy of your ID, proof of address (not older than three months), 3 months' bank statements and a recent payslip or proof of income.",
                '<b>Sign and drive away.</b> Inspect the vehicle on your own terms, sign your finance agreement, and it is yours.',
            ] as $i => $line) {
                $y = $this->room($y, 30);
                $this->rich($M, $y, 14, ($i + 1) . '.', 9, 12.5, self::GREEN, 'L', true);
                $y += $this->rich($M + 14, $y, $W - 14, $line, 9, 12, self::INK) + 2;
            }
            $y = $this->room($y + 4, 110);
            $y += $this->rich($M, $y, $W, 'This approval is subject to your supporting documents and a signed finance agreement. Figures exclude licensing, '
                . 'delivery and any auction fees and are confirmed in writing before you sign. Vehicles are sold as they stand (voetstoots), which is why we '
                . 'ask you to inspect it before signing. Instalments are payable only into the account on your official invoice; our banking details never change '
                . 'by email, SMS or WhatsApp.', 7.5, 10, self::MUTED) + 8;
            $y += $this->rich($M, $y, $W, 'Congratulations, and thank you for choosing Momentum Auctions. Yours sincerely,', 9.5, 13, self::INK) + 2;
            $y += $this->rich($M, $y, $W, '<b>In-House Finance Department</b><br>Momentum Auctions (Pty) Ltd<br>' . COMPANY_PHONE
                . ' · info@momentumauctions.co.za', 9, 12.5, self::INK) + 4;
            $this->rich($M, $y, $W, 'This letter is issued electronically and is valid without a signature. Verify it with us on ' . COMPANY_PHONE . '.', 7.5, 10, self::MUTED);
            return $this->Output('S');
        }
    }
}
