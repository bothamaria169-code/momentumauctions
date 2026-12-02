<?php
/**
 * Pre-Auction: the office's review of a PAID commitment. Two outcomes, decided on
 * Admin → Sales & money → Codes & test drives:
 *
 *  1. Approved: the Buyer's Code letter goes out (the existing step 4 — nothing changes there).
 *  2. Declined: the bank or institution that owns the vehicle wants a higher commitment (up to full
 *     settlement). The buyer gets a "Commitment Declined" letter (PDF) with two honest choices:
 *       a) top up to the required percentage — a top-up invoice for the difference; once it is paid the
 *          Buyer's Code is issued as normal; or
 *       b) not go ahead — the whole commitment is refunded, with no admin charge (we declined, not them).
 *     No deadlines tied to other offices, no pressure: the vehicle stays reserved while they decide.
 *
 * The required percentage per institution is set by the office (setting bn_institutions) and is shown
 * to the office only; the buyer's letter names the institution and the percentage it requires.
 * Stored on the request: details['bn']['review'] = [status, institution, percent, paid, required, topup,
 * note, at, topup_invoice_id, topup_paid_at].
 */
declare(strict_types=1);

/** @return array<string, int> institution => required commitment % (office information) */
function buynow_institutions(): array
{
    $map = json_decode(setting('bn_institutions', ''), true);
    if (!is_array($map) || !$map) {
        $map = ['WesBank' => 50, 'Absa' => 50, 'Standard Bank' => 50, 'Nedbank (MFC)' => 50, 'FNB' => 50];
    }
    $out = [];
    foreach ($map as $name => $pct) {
        $name = trim((string) $name);
        if ($name !== '') {
            $out[$name] = max(1, min(100, (int) $pct));
        }
    }
    return $out;
}

function buynow_institutions_save(array $names, array $percents): void
{
    $map = [];
    foreach ($names as $i => $name) {
        $name = mb_substr(trim((string) $name), 0, 60);
        $pct = (int) ($percents[$i] ?? 0);
        if ($name !== '' && $pct > 0) {
            $map[$name] = min(100, $pct);
        }
    }
    set_setting('bn_institutions', json_encode($map, JSON_UNESCAPED_UNICODE));
}

/** The money for a decline: what was paid, what the institution requires, the top-up. */
function buynow_review_figures(array $bn, int $requiredPercent): array
{
    $f = buynow_figures($bn);
    $required = $requiredPercent >= 100 ? $f['price'] : buynow_money($f['price'], $requiredPercent);
    return ['price' => $f['price'], 'paid' => $f['commitment'], 'paid_percent' => $f['percent'],
        'required' => $required, 'percent' => $requiredPercent, 'topup' => max(0.0, round($required - $f['commitment'], 2)),
        'balance_after' => max(0.0, round($f['price'] - $required, 2))];
}

/** The review as it would be saved, without saving (for the preview). */
function buynow_review_build(array $app, string $institution, int $percent, string $note): array
{
    $r = buynow_review_figures($app['details']['bn'], $percent);
    return ['status' => 'declined', 'institution' => mb_substr(trim($institution), 0, 60), 'percent' => $percent,
        'paid' => $r['paid'], 'paid_percent' => $r['paid_percent'], 'required' => $r['required'], 'topup' => $r['topup'], 'balance_after' => $r['balance_after'],
        'note' => mb_substr(trim($note), 0, 500), 'at' => date('Y-m-d H:i:s')];
}

/**
 * Declines the paid commitment: drafts the top-up invoice, takes the request off the Buyer's Code outbox
 * and emails the letter. Returns the email result.
 */
function buynow_review_decline(array $app, string $institution, int $percent, string $note, ?int $adminId = null): bool
{
    $review = buynow_review_build($app, $institution, $percent, $note);
    $bn = $app['details']['bn'];
    $vehicle = find_vehicle(null, (int) $bn['vehicle_id']);
    if ($review['topup'] > 0) {
        $made = create_invoice([
            'kind'            => 'pre_auction',
            'vehicle_id'      => (int) $bn['vehicle_id'],
            'user_id'         => (int) ($app['user_id'] ?? 0) ?: null,
            'buyer_name'      => (string) $app['name'],
            'buyer_email'     => (string) $app['email'],
            'buyer_phone'     => (string) $app['phone'],
            'vehicle_summary' => $bn['vehicle'] . ' — commitment top-up to ' . $percent . '%',
            'total_price'     => $review['topup'],
            'deposit_amount'  => $review['topup'],
            'notes'           => 'Top-up of your Pre-Auction commitment: ' . $review['institution'] . ' requires ' . $percent . '% (' . format_rand($review['required'])
                . '). You paid ' . format_rand($review['paid']) . ', so the difference is ' . format_rand($review['topup'])
                . '. It comes off the price — it is not an extra cost. Pay only if you want to go ahead; otherwise ask for a full refund on your Pre-Auction page.',
            'valid_days'      => 7,
        ], $adminId);
        $review['topup_invoice_id'] = (int) $made['id'];
        if (function_exists('set_invoice_status')) {
            set_invoice_status((int) $made['id'], 'sent', $adminId);
        }
    }
    unset($app['details']['bn']['code_pending']);
    $app['details']['bn']['review'] = $review;
    buynow_save($app);
    return mail_buynow_review_declined($app, $vehicle);
}

/** A paid top-up invoice: the commitment now meets the institution's percentage; the Buyer's Code follows. */
function buynow_review_topup_paid(int $invoiceId): bool
{
    $stmt = db()->prepare("SELECT id FROM enquiries WHERE type = 'offer' AND details LIKE ?");
    $stmt->execute(['%"topup_invoice_id":' . $invoiceId . '%']);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $app = buynow_get((int) $id);
        $review = $app['details']['bn']['review'] ?? [];
        if (!$app || (int) ($review['topup_invoice_id'] ?? 0) !== $invoiceId || ($review['status'] ?? '') !== 'declined') {
            continue;
        }
        $app['details']['bn']['review']['status'] = 'topped_up';
        $app['details']['bn']['review']['topup_paid_at'] = date('Y-m-d H:i:s');
        $app['details']['bn']['approved_percent'] = (int) $review['percent'];   // the commitment is now the required %
        if (code_outbox_on()) {
            $app['details']['bn']['code_pending'] = date('Y-m-d H:i:s');      // the office checks and sends the Buyer's Code
            buynow_save($app);
        } else {
            buynow_save($app);
            $vehicle = find_vehicle(null, (int) $app['details']['bn']['vehicle_id']);
            mail_buynow_code($app, $vehicle, buynow_code($app));
        }
        return true;
    }
    return false;
}

/** The buyer chose not to top up: the whole commitment is refunded, no admin charge. */
function buynow_review_refund(array $app, array $bank): ?int
{
    $review = $app['details']['bn']['review'];
    $app['details']['bn']['review']['status'] = 'refund';
    $app['details']['bn']['refund_at'] = date('Y-m-d H:i:s');
    $app['details']['bn']['withdrawal_fee'] = 0;   // we declined — they pay nothing
    $refundId = has_column('refund_requests', 'enquiry_id') ? create_guest_refund($app, [
        'enquiry_id'     => (int) $app['id'],
        'invoice_id'     => (int) ($app['details']['bn']['invoice_id'] ?? 0),
        'reason'         => 'Pre-Auction commitment on the ' . $app['details']['bn']['vehicle'] . ' — declined by us (' . $review['institution'] . ' requires '
            . (int) $review['percent'] . '%). The buyer chose not to top up: refund in full, no admin charge.',
        'amount'         => (float) $review['paid'],
        'bank_name'      => $bank['bank'],
        'account_holder' => $bank['holder'],
        'account_number' => preg_replace('~\D~', '', $bank['number']),
        'branch_code'    => $bank['branch'],
    ]) : null;
    $app['details']['bn']['refund_id'] = $refundId;
    if (!empty($review['topup_invoice_id'])) {
        set_invoice_status((int) $review['topup_invoice_id'], 'cancelled');
    }
    buynow_save($app);   // the office puts the vehicle back on sale from the Pre-Auction list, as with any refund
    mail_after_response(static fn() => mail_buynow_office($app, 'Pre-Auction: full refund after commitment declined',
        'chose not to top up the commitment and asked for the full ' . format_rand((float) $review['paid']) . ' back (no admin charge). It is on Admin → Refunds.'));
    return $refundId;
}

/** The Commitment Declined letter (PDF). */
function buynow_review_pdf(array $app, ?array $vehicle, ?array $review = null): string
{
    require_once __DIR__ . '/fpdf/fpdf.php';
    $bn = $app['details']['bn'];
    $r = $review ?? $bn['review'];
    $first = nice_label(trim(explode(' ', trim((string) $app['name']))[0] ?? '')) ?: 'Client';
    $title = $vehicle ? vehicle_title($vehicle) : (string) $bn['vehicle'];
    $clean = static fn(string $s): string => str_replace(['<', '>'], '', $s);
    $money = static fn(float $v): string => 'R' . number_format($v, 2, '.', ' ');
    $full = (int) $r['percent'] >= 100;
    $L = [
        'doc'      => 'Commitment Declined Letter',
        'title'    => $full ? 'Full settlement is required on this vehicle' : 'A higher commitment is required on this vehicle',
        'refs'     => ['Date: ' . date('j F Y', strtotime((string) ($r['at'] ?? 'now'))), 'Ref.: BN-CR-' . date('Ymd', strtotime((string) ($r['at'] ?? 'now'))) . '-' . (int) $app['id']],
        'to'       => array_values(array_filter(['<b>' . $clean((string) $app['name']) . '</b>', (string) $app['phone'], (string) $app['email']])),
        'greeting' => 'Dear ' . $first . ',',
        're'       => 'RE: PRE-AUCTION COMMITMENT — ' . strtoupper($clean($title)),
        'intro'    => 'Thank you for your commitment payment of <b>' . $money((float) $r['paid']) . '</b>. We have received it and it is <b>safe and recorded in your name</b>. '
            . 'After reviewing your Pre-Auction purchase, we are unable to accept a ' . (int) ($r['paid_percent'] ?? buynow_figures($bn)['percent']) . '% commitment on this vehicle: '
            . 'the vehicle is sold on behalf of <b>' . $clean((string) $r['institution']) . '</b>, which requires '
            . ($full ? '<b>full settlement</b>' : 'a commitment of at least <b>' . (int) $r['percent'] . '%</b>') . ' before a Buyer\'s Code can be issued.',
        'highlight' => [$full ? 'TO SETTLE IN FULL' : 'TOP-UP TO ' . (int) $r['percent'] . '%', $money((float) $r['topup'])],
        'table_title' => 'YOUR FIGURES',
        'rows'     => array_values(array_filter([
            ['Vehicle', $clean($title) . (!empty($vehicle['stock_code']) ? '  (stock no. ' . $vehicle['stock_code'] . ')' : '')],
            ['Pre-Auction price', $money((float) buynow_figures($bn)['price'])],
            ['Commitment received', $money((float) $r['paid'])],
            [$full ? 'Required (full settlement)' : 'Required by ' . $clean((string) $r['institution']) . ' (' . (int) $r['percent'] . '%)', $money((float) $r['required'])],
            ['Top-up to pay', $money((float) $r['topup'])],
            !$full ? ['Balance after your test drive', $money((float) $r['balance_after'])] : null,
        ])),
        'sections' => array_values(array_filter([
            trim((string) $r['note']) !== '' ? ['A NOTE FROM OUR TEAM', [$clean((string) $r['note'])]] : null,
            ['YOUR TWO CHOICES — YOU DECIDE', [
                '<b>1. Go ahead:</b> pay the top-up of ' . $money((float) $r['topup']) . ' using the top-up invoice on your Pre-Auction page. It comes off the price — it is not an extra cost. '
                    . 'Once it reflects, your <b>Buyer\'s Code</b> is issued and we confirm your inspection and test drive at our head office, or deliver it and you test drive it on delivery.'
                    . (!$full ? ' The balance of ' . $money((float) $r['balance_after']) . ' is only due if you decide to buy after your test drive.' : ''),
                '<b>2. Do not go ahead:</b> ask for your money back on your Pre-Auction page. Because we declined the commitment, we refund the <b>full ' . $money((float) $r['paid'])
                    . '</b> with <b>no admin charge</b>, into an account in your own name, within ' . auction_term_int('deposit_refund_days') . ' working days.',
            ]],
            ['PLEASE NOTE', [
                'The vehicle stays reserved in your name while you decide. Take the time you need, and call us on ' . COMPANY_PHONE . ' if you have any questions.',
                'Pay only into the account on your official invoice. Our banking details never change by email, SMS or WhatsApp. We will never ask for your Buyer\'s Code by phone.',
            ]],
        ])),
        'note'     => 'We apologise for the inconvenience, and thank you for your understanding.',
        'from'     => 'Pre-Auction Department',
    ];
    return (new FinanceQuotationPdf(['plans' => []]))->renderLetter($L);
}

/** The email with the letter attached. */
function mail_buynow_review_declined(array $app, ?array $vehicle, ?array $review = null): bool
{
    if (!mail_notify('pre_auction')) {
        return false;
    }
    $bn = $app['details']['bn'];
    $r = $review ?? $bn['review'];
    $full = (int) $r['percent'] >= 100;
    $body = '<p>' . mail_finance_greeting((string) $app['name']) . '</p>'
        . '<p>Thank you for your commitment payment of <strong>' . e(format_rand((float) $r['paid'])) . '</strong> for the <strong>' . e((string) $bn['vehicle'])
        . '</strong>. It has reflected and is safe in your name.</p>'
        . '<p>After reviewing your purchase, we are unable to accept this commitment: the vehicle is sold on behalf of <strong>' . e((string) $r['institution'])
        . '</strong>, which requires ' . ($full ? '<strong>full settlement</strong>' : 'a commitment of at least <strong>' . (int) $r['percent'] . '%</strong>')
        . ' before we can issue a Buyer&rsquo;s Code. Our letter with the details is attached.</p>'
        . mail_rows(array_filter([
            'Commitment received' => format_rand((float) $r['paid']),
            'Required' => ($full ? 'Full settlement — ' : (int) $r['percent'] . '% — ') . format_rand((float) $r['required']),
            'Top-up to go ahead' => format_rand((float) $r['topup']),
            'Note from our team' => trim((string) $r['note']),
        ]))
        . '<p><strong>You decide:</strong></p><ul style="padding-left:18px">'
        . '<li><strong>Go ahead</strong> — pay the top-up with the invoice on your Pre-Auction page. It comes off the price, it is not an extra cost. Your Buyer&rsquo;s Code follows once it reflects.</li>'
        . '<li><strong>Do not go ahead</strong> — ask for your money back on the same page. You get the <strong>full ' . e(format_rand((float) $r['paid'])) . '</strong> back, with no admin charge.</li></ul>'
        . '<p>The vehicle stays reserved in your name while you decide. If you have any questions, simply reply or call us on ' . e(COMPANY_PHONE) . '.</p>'
        . '<p style="font-size:13px;color:#5f6b64">Pay only into the account on your official invoice. Our banking details never change by email, SMS or WhatsApp.</p>';
    $files = [];
    try {
        $files[] = [buynow_review_pdf($app, $vehicle, $r), 'Momentum Commitment Declined Letter.pdf', 'application/pdf'];
    } catch (Throwable $e) {
        error_log('Commitment declined letter PDF failed: ' . $e->getMessage());
    }
    return mail_send((string) $app['email'], (string) $app['name'], 'About your Pre-Auction commitment — ' . $bn['vehicle'],
        mail_template('About your commitment', $body, 'Choose on my Pre-Auction page', buynow_link($app, 'review'), 'pre_auction'),
        ['kind' => 'pre_auction', 'vehicle_id' => $vehicle['id'] ?? null, 'attachments' => $files]);
}
