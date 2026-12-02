<?php
/**
 * Pre-Auction requests, in five clear steps (pre-auction.php → buy-now-request.php → Admin → Finance & Pre-Auction):
 *
 *   1. Request    the buyer picks a vehicle with no bids, the commitment they want to pay up front
 *                 (30%–50% of the price), and when they want to view it at our head office.
 *   2. Approval   the office approves their percentage, or suggests one it can approve (they accept it
 *                 on their page), or declines. Approved: a commitment letter (PDF) goes to the buyer.
 *      Confirm    before any invoice, the buyer confirms on their page that they are going ahead (the
 *                 commitment is mandatory) and gives their gate-pass details for security. Only then is
 *                 the commitment invoice drafted for the office to check and send. Not ready to commit?
 *                 They are pointed to registering and bidding, with the Wednesday previews.
 *   3. Payment    the buyer pays only into the account on the invoice and uploads proof of payment.
 *   4. Code       when the office marks it paid, the Buyer's Code letter goes out: six-digit code and the
 *                 head-office appointment. No Buyer's Code, no entry. No walk-ins.
 *   5. Decision   after inspecting and test-driving (a trusted mechanic is welcome), the buyer pays the
 *                 balance, or asks for the commitment back. It is never an extra cost: it comes off the price.
 *
 * Everything is stored on the enquiry (type 'offer') in details['bn'] and details['viewing'].
 */
declare(strict_types=1);

/** @return array{0: int, 1: int} the commitment range in % of the price. */
function buynow_range(): array
{
    $min = (int) (setting('commitment_min_percent', '') ?: 30);
    $max = (int) (setting('commitment_max_percent', '') ?: 50);
    $min = max(5, min(100, $min));
    return [$min, max($min, min(100, $max))];
}

/** The Pre-Auction price, or 0 when the lot cannot be bought this way. */
function buynow_price(array $vehicle): float
{
    if ((int) ($vehicle['bid_count'] ?? 0) > 0) {
        return 0.0;
    }
    $offer = pre_auction_offer($vehicle);
    return $offer['can'] ? (float) $offer['price'] : 0.0;
}

/** @return list<array> vehicles that can be bought with Pre-Auction right now. */
function buynow_lots(): array
{
    $lots = fetch_vehicles("v.status IN ('active','coming_soon','ended') AND v.bid_count = 0 AND v.starting_bid > 0",
        [], 'v.make ASC, v.model ASC', 400);
    return array_values(array_filter($lots, static fn(array $v): bool => buynow_price($v) > 0));
}

function buynow_money(float $price, int $percent): float
{
    return round($price * $percent / 100, -2);   // to the R100, so the invoice is a clean figure
}

function buynow_withdrawal_fee(): float
{
    // Kept when a buyer withdraws (terms, section 7). Set in Admin → Fees & terms; the office can change it per request.
    return auction_term('withdrawal_fee');
}

/** Creates the request and returns its private token. */
function buynow_create(array $data, array $vehicle, int $percent, string $date, string $time, bool $mechanic, string $backup = '', string $bank = '', array $handover = []): string
{
    $price = buynow_price($vehicle);
    $token = bin2hex(random_bytes(16));
    $data['subject'] = 'Pre-Auction: ' . vehicle_title($vehicle) . ' · ' . $percent . '% commitment';
    create_enquiry('offer', $data, (int) $vehicle['id'], [
        'request'           => 'Pre-Auction with a ' . $percent . '% commitment',
        'lot'               => $vehicle['stock_code'] ?? null,
        'pre_auction_price' => $price,
        'backup'            => $backup !== '' ? $backup : null,
        'bank'              => $bank !== '' ? $bank : null,
        'bn'                => ['token' => $token, 'price' => $price, 'percent' => $percent, 'status' => 'requested',
                                'at' => date('Y-m-d H:i:s'), 'vehicle' => vehicle_title($vehicle), 'vehicle_id' => (int) $vehicle['id']],
        'viewing'           => ['status' => 'requested', 'date' => $date, 'time' => $time, 'mechanic' => $mechanic ? 1 : 0, 'at' => date('Y-m-d H:i:s')] + $handover,
    ]);
    $app = buynow_find($token);
    if ($app) {
        mail_after_response(static function () use ($app, $vehicle): void {
            buynow_mark_letter((int) $app['id'], mail_buynow_received($app, $vehicle));
            mail_buynow_office($app, 'New Pre-Auction request', 'asked to Pre-Auction with a ' . (int) $app['details']['bn']['percent']
                . '% commitment. Approve it, suggest a percentage, or decline.');
        });
    }
    return $token;
}

function buynow_find(string $token): ?array
{
    if (!preg_match('~^[a-f0-9]{32}$~', $token)) {
        return null;
    }
    $stmt = db()->prepare("SELECT * FROM enquiries WHERE type = 'offer' AND details LIKE ? ORDER BY id DESC LIMIT 1");
    $stmt->execute(['%"token":"' . $token . '"%']);
    $row = $stmt->fetch() ?: null;
    if (!$row) {
        return null;
    }
    $row['details'] = json_decode((string) $row['details'], true) ?: [];
    return ($row['details']['bn']['token'] ?? '') === $token ? $row : null;
}

function buynow_get(int $id): ?array
{
    $stmt = db()->prepare("SELECT * FROM enquiries WHERE id = ? AND type = 'offer'");
    $stmt->execute([$id]);
    $row = $stmt->fetch() ?: null;
    if ($row) {
        $row['details'] = json_decode((string) $row['details'], true) ?: [];
    }
    return $row && !empty($row['details']['bn']) ? $row : null;
}

function buynow_save(array $app): void
{
    db()->prepare('UPDATE enquiries SET details = ? WHERE id = ?')
        ->execute([json_encode($app['details'], JSON_UNESCAPED_UNICODE), (int) $app['id']]);
}

function buynow_link(array $app, string $anchor = ''): string
{
    return absolute_url('buy-now-request.php') . '?t=' . $app['details']['bn']['token'] . ($anchor !== '' ? '#' . $anchor : '');
}

/** The approved (or suggested) percentage and the money it comes to. */
function buynow_figures(array $bn): array
{
    $percent = (int) ($bn['approved_percent'] ?? $bn['office_percent'] ?? $bn['percent']);
    $price = (float) $bn['price'];
    $commitment = buynow_money($price, $percent);
    return ['price' => $price, 'percent' => $percent, 'commitment' => $commitment, 'balance' => max(0.0, $price - $commitment),
        'fee' => (float) ($bn['withdrawal_fee'] ?? buynow_withdrawal_fee())];
}

/**
 * Where a request stands. Step 1 request · 2 approval · 3 commitment payment · 4 Buyer's Code & test drive · 5 decision.
 *
 * @return array{step: int, key: string, label: string, client: string}
 */
function buynow_stage(array $d): array
{
    $bn = $d['bn'];
    $invoiceStatus = !empty($bn['invoice_id']) ? (string) db()->query('SELECT status FROM invoices WHERE id = ' . (int) $bn['invoice_id'])->fetchColumn() : '';
    $invoiceSent = in_array($invoiceStatus, ['sent', 'deposit_paid', 'paid'], true);
    return match (true) {
        !empty($bn['moved_at'])           => ['step' => 3, 'key' => 'not_ready', 'label' => 'Switched — payment moved to invoice ' . ($bn['moved_to'] ?? ''), 'client' => 'You switched — we moved your payment to invoice ' . ($bn['moved_to'] ?? '') . '. Nothing more is owed here.'],
        ($bn['review']['status'] ?? '') === 'declined' && empty($bn['refund_at'])
                                          => ['step' => 4, 'key' => 'topup', 'label' => 'Commitment declined (' . ($bn['review']['institution'] ?? '') . ' needs ' . (int) ($bn['review']['percent'] ?? 0) . '%) — waiting: top-up of ' . format_rand((float) ($bn['review']['topup'] ?? 0)) . ' or full refund', 'client' => 'A higher commitment is needed on this vehicle — choose below.'],
        !empty($bn['refund_at'])          => ['step' => 5, 'key' => 'refund', 'label' => 'Asked for the commitment back', 'client' => 'We are processing your refund.'],
        !empty($bn['buying_at'])          => ['step' => 5, 'key' => 'buying', 'label' => 'Buying — send the balance invoice', 'client' => 'Your balance invoice is on its way.'],
        !empty($bn['paid_at'])            => ['step' => 4, 'key' => 'paid', 'label' => 'Paid — Buyer\'s Code sent, test drive', 'client' => 'Your Buyer\'s Code is in your email. Inspect, test drive, then decide.'],
        $bn['status'] === 'declined'      => ['step' => 2, 'key' => 'declined', 'label' => 'Declined', 'client' => 'Not approved this time.'],
        !empty($bn['followup']['cancelled']) => ['step' => 3, 'key' => 'not_ready', 'label' => 'Cancelled by the buyer — invoice cancelled, vehicle back on sale', 'client' => 'You cancelled your invoice — nothing is owed. You can still get a great deal at auction.'],
        !empty($bn['not_ready_at'])       => ['step' => 3, 'key' => 'not_ready', 'label' => 'Not ready to pay a commitment — pointed to registration and the ' . viewing_day_name() . ' previews', 'client' => 'No problem — you can still get this kind of deal by registering and bidding.'],
        $bn['status'] === 'countered'     => ['step' => 2, 'key' => 'countered', 'label' => 'Suggested ' . (int) $bn['office_percent'] . '% — waiting for the buyer', 'client' => 'We suggested a commitment — please answer below.'],
        $bn['status'] === 'requested'     => ['step' => 2, 'key' => 'requested',
            'label'  => !empty($bn['confirmed_at']) ? 'New — buyer has confirmed ✓ — approve, suggest or decline' : 'New — approve, suggest or decline (buyer not confirmed yet)',
            'client' => !empty($bn['confirmed_at']) ? 'Thank you for confirming — our team is reviewing your request. Once approved, your invoice comes straight to you.' : 'Our team is reviewing your request. Confirm below that you are going ahead, so we can approve you first.'],
        $bn['status'] === 'approved' && empty($bn['confirmed_at']) && (empty($bn['invoice_id']) || (!empty($bn['confirm_requested_at']) && !$invoiceSent))
                                          => ['step' => 3, 'key' => 'confirm', 'label' => 'Approved — waiting for the buyer to confirm and give gate-pass details', 'client' => 'Approved! Confirm below that you are going ahead, and your commitment invoice comes straight to you.'],
        $invoiceStatus === 'expired'      => ['step' => 3, 'key' => 'expired', 'label' => 'Invoice expired unpaid — renew it, or close', 'client' => 'Your commitment invoice has expired. Ask us to renew it if you still want the vehicle.'],
        $invoiceSent                      => ['step' => 3, 'key' => 'invoiced', 'label' => 'Commitment invoice sent — waiting for payment' . (!empty($bn['followup']['ask']) ? ' · ASKED FOR ' . (int) $bn['followup']['ask']['days'] . ' MORE DAY(S)' : ''), 'client' => 'Pay your commitment using the invoice in your email.'],
        default                           => ['step' => 3, 'key' => 'approved', 'label' => 'Confirmed — review and send the commitment invoice', 'client' => 'Confirmed! Your commitment invoice is on its way.'],
    };
}

/** Drafts the commitment invoice (the office checks and sends it). */
function buynow_draft_invoice(array &$app): int
{
    $bn = $app['details']['bn'];
    if (!empty($bn['invoice_id'])) {
        return (int) $bn['invoice_id'];
    }
    $f = buynow_figures($bn);
    $vehicle = find_vehicle(null, (int) $bn['vehicle_id']);
    $made = create_invoice([
        'kind'            => 'pre_auction',
        'vehicle_id'      => (int) $bn['vehicle_id'],
        'user_id'         => (int) ($app['user_id'] ?? 0) ?: null,
        'buyer_name'      => (string) $app['name'],
        'buyer_email'     => (string) $app['email'],
        'buyer_phone'     => (string) $app['phone'],
        'vehicle_summary' => $vehicle ? trim(vehicle_title($vehicle) . (!empty($vehicle['stock_code']) ? ' (' . $vehicle['stock_code'] . ')' : '')) : (string) $bn['vehicle'],
        'total_price'     => $f['price'],
        'deposit_amount'  => $f['commitment'],
        'notes'           => 'Pre-Auction commitment of ' . $f['percent'] . '%. It comes off the price — it is not an extra cost. The balance of '
            . format_rand($f['balance']) . ' is due only if you go ahead after your inspection and test drive.',
        'valid_days'      => 3,
    ]);
    $app['details']['bn']['invoice_id'] = (int) $made['id'];
    buynow_save($app);
    return (int) $made['id'];
}

/** The office decides: 'approve' their percentage, 'counter' with another, or 'decline'. */
function buynow_decide(array $app, string $decision, int $percent = 0, string $note = '', ?float $fee = null): bool
{
    [$min, $max] = buynow_range();
    $bn = &$app['details']['bn'];
    $bn['office_note'] = mb_substr(trim($note), 0, 400);
    $bn['decided_at'] = date('Y-m-d H:i:s');
    $bn['withdrawal_fee'] = $fee ?? buynow_withdrawal_fee();
    if ($decision === 'approve') {
        $bn['status'] = 'approved';
        $bn['approved_percent'] = (int) $bn['percent'];
    } elseif ($decision === 'counter') {
        $bn['status'] = 'countered';
        $bn['office_percent'] = max($min, min(100, $percent));
        unset($bn['approved_percent']);
    } elseif ($decision === 'decline') {
        $bn['status'] = 'declined';
    } else {
        return false;
    }
    unset($bn);
    buynow_save($app);   // approved: the buyer confirms on their page before any invoice (buynow_confirm)
    if ($decision === 'approve' && !empty($app['details']['bn']['confirmed_at'])) {
        $app['details']['bn']['invoice_id'] = buynow_draft_invoice($app);   // they confirmed when they asked: straight to the invoice
    }
    $vehicle = find_vehicle(null, (int) $app['details']['bn']['vehicle_id']);
    mail_after_response(static function () use ($app, $vehicle, $decision): void {
        $ok = mail_buynow_decision($app, $vehicle);
        if ($decision !== 'decline') {
            buynow_mark_letter((int) $app['id'], $ok);   // approved / suggested: the commitment letter is attached
        }
    });
    return true;
}

/** The buyer accepts the percentage the office suggested: it is approved; they confirm next (buynow_confirm). */
function buynow_accept_counter(array $app): void
{
    $app['details']['bn']['status'] = 'approved';
    $app['details']['bn']['approved_percent'] = (int) $app['details']['bn']['office_percent'];
    $app['details']['bn']['accepted_at'] = date('Y-m-d H:i:s');
    buynow_save($app);
    if (!empty($app['details']['bn']['confirmed_at'])) {   // confirmed already: accepting the new % is enough
        buynow_draft_invoice($app);
        mail_after_response(static fn() => mail_buynow_office($app, 'Pre-Auction: suggested commitment accepted',
            'accepted the ' . (int) $app['details']['bn']['approved_percent'] . '% commitment you suggested (already confirmed, gate pass given). The commitment invoice is drafted — check it and send it.'));
    }
}

/**
 * The office (re)sends the commitment letter and asks the buyer to confirm they understood before going
 * further: the approval email with the letter attached and the "Confirm and get my invoice" button.
 * Works for older approved requests too (their drafted invoice waits until they confirm).
 */
function buynow_request_confirmation(array $app): bool
{
    $app['details']['bn']['confirm_requested_at'] = date('Y-m-d H:i:s');
    buynow_save($app);
    $vehicle = find_vehicle(null, (int) $app['details']['bn']['vehicle_id']);
    $ok = ($app['details']['bn']['status'] ?? '') === 'requested'
        ? mail_buynow_received($app, $vehicle)    // not decided yet: the request letter, "please confirm"
        : mail_buynow_decision($app, $vehicle);
    buynow_mark_letter((int) $app['id'], $ok);
    return $ok;
}

/** Records whether the commitment letter reached the client by email (letter_sent_at only on success). */
function buynow_mark_letter(int $enquiryId, bool $ok): void
{
    $app = buynow_get($enquiryId);
    if (!$app) {
        return;
    }
    if ($ok) {
        $app['details']['bn']['letter_sent_at'] = date('Y-m-d H:i:s');
        unset($app['details']['bn']['letter_failed_at']);
    } else {
        $app['details']['bn']['letter_failed_at'] = date('Y-m-d H:i:s');
    }
    buynow_save($app);
}

/**
 * Pre-Auction requests still waiting on the client whose commitment letter never reached them: older
 * requests from before the letter went out automatically, and ones whose email failed. Not those
 * who have already confirmed, or that are closed, paid or past the commitment.
 */
function buynow_letter_missing(): array
{
    $out = [];
    foreach (db()->query("SELECT id FROM enquiries WHERE type = 'offer' AND status <> 'closed' AND details LIKE '%\"bn\"%' AND created_at >= NOW() - INTERVAL 60 DAY ORDER BY id DESC") as $row) {
        $app = buynow_get((int) $row['id']);
        if (!$app) {
            continue;
        }
        $bn = $app['details']['bn'];
        $key = buynow_stage($app['details'])['key'];
        $waiting = in_array($key, ['requested', 'countered', 'confirm'], true) || ($key === 'approved' && empty($bn['confirmed_at']));
        if ($waiting && empty($bn['confirmed_at']) && empty($bn['letter_sent_at']) && filter_var((string) $app['email'], FILTER_VALIDATE_EMAIL)) {
            // Sent before this was recorded? The "please confirm" email in the log counts.
            $log = db()->prepare("SELECT 1 FROM email_log WHERE recipient = ? AND status = 'sent' AND subject LIKE ? LIMIT 1");
            $log->execute([(string) $app['email'], 'Your Pre-Auction request — please confirm — %']);
            if (!$log->fetchColumn()) {
                $out[] = $app;
            }
        }
    }
    return $out;
}

/**
 * An older Pre-Auction enquiry where the client never chose a percentage: the office offers one. The enquiry
 * becomes a Pre-Auction request approved at that percentage, and the commitment letter goes out asking them
 * to confirm they understood (buynow_request_confirmation). Returns an error message, or '' when sent.
 */
function buynow_offer_percent(int $enquiryId, int $percent): string
{
    $stmt = db()->prepare("SELECT * FROM enquiries WHERE id = ? AND type IN ('offer','buy_now')");
    $stmt->execute([$enquiryId]);
    $row = $stmt->fetch();
    if (!$row) {
        return 'That request was not found.';
    }
    $details = json_decode((string) $row['details'], true) ?: [];
    if (!empty($details['bn'])) {
        return 'This one is already a Pre-Auction request — use the buttons on it.';
    }
    $vehicle = $row['vehicle_id'] ? find_vehicle(null, (int) $row['vehicle_id']) : null;
    if (!$vehicle) {
        return 'No vehicle on this request — use "Offer" to choose one.';
    }
    $price = buynow_price($vehicle);
    if ($price <= 0) {
        return vehicle_title($vehicle) . ' is no longer on Pre-Auction (it has bids, or no Pre-Auction price). Offer them another vehicle.';
    }
    if (!filter_var((string) $row['email'], FILTER_VALIDATE_EMAIL)) {
        return $row['name'] . ' has no valid email address — phone or WhatsApp them instead.';
    }
    [$min, $max] = buynow_range();
    $percent = max($min, min($max, $percent));
    $details['bn'] = ['token' => bin2hex(random_bytes(16)), 'price' => $price, 'percent' => $percent, 'status' => 'approved',
        'approved_percent' => $percent, 'office_offered' => true, 'at' => (string) $row['created_at'], 'decided_at' => date('Y-m-d H:i:s'),
        'withdrawal_fee' => buynow_withdrawal_fee(), 'vehicle' => vehicle_title($vehicle), 'vehicle_id' => (int) $vehicle['id']];
    $details['pre_auction_price'] = $price;
    db()->prepare("UPDATE enquiries SET type = 'offer', details = ? WHERE id = ?")->execute([json_encode($details, JSON_UNESCAPED_UNICODE), $enquiryId]);
    $app = buynow_get($enquiryId);
    return $app && buynow_request_confirmation($app) ? '' : 'The Pre-Auction offer is set up, but the email did not go out — ' . mail_why_not() . ' WhatsApp them their Pre-Auction link.';
}

/**
 * A proof of payment uploaded in My account → Payments may be for a Pre-Auction invoice: the client's
 * commitment (or balance) on that vehicle, or one quoting the invoice number. Returns the open invoice
 * row, or null. Approving the payment then marks it paid — the commitment issues the Buyer's Code.
 */
function buynow_invoice_for_payment(array $payment, string $email): ?array
{
    $ref = strtoupper(trim((string) ($payment['reference'] ?? '')));
    $stmt = db()->prepare("SELECT * FROM invoices WHERE kind = 'pre_auction' AND status IN ('draft','sent')
        AND ((buyer_email = ? AND vehicle_id = ?) OR (invoice_number <> '' AND UPPER(invoice_number) = ?))
        ORDER BY (UPPER(invoice_number) = ?) DESC, id DESC LIMIT 1");
    $stmt->execute([$email, (int) ($payment['vehicle_id'] ?? 0), $ref, $ref]);
    $invoice = $stmt->fetch();
    return $invoice ?: null;
}

/** The Buyer's Code and visit details on WhatsApp, for a Pre-Auction buyer whose commitment is paid. */
function buynow_code_whatsapp(array $app): string
{
    $bn = $app['details']['bn'];
    $first = trim(explode(' ', trim((string) $app['name']))[0] ?? '') ?: 'there';
    $v = $app['details']['viewing'] ?? [];
    $text = 'Hi ' . $first . ', this is ' . SITE_NAME . ' Pre-Auction. Your commitment for the ' . $bn['vehicle'] . " has reflected — it is off the auction and held in your name.\n\n"
        . "Your Buyer's Code: *" . buynow_code($app) . "*\n"
        . (!empty($v['date']) ? appt_client_line($v, true) . "\n" : "Your test drive is not booked yet — we will confirm a time with you.\n")
        . 'Where: our head office, ' . COMPANY_HEAD_OFFICE . "\n"
        . (!empty($bn['section']) ? 'Your vehicle is in: ' . $bn['section'] . "\n" : '')
        . "\nQuote the code at the gate with your ID and driver's licence — no code, no entry. Keep it private: we never ask for it by phone.\n" . buynow_link($app);
    return wa_link_to((string) $app['phone'], $text);
}

/** The commitment letter as a link anyone with it can open (the buyer's private token). */
function buynow_letter_link(array $app, string $which = 'commitment'): string
{
    return absolute_url('buy-now-request.php') . '?t=' . rawurlencode((string) $app['details']['bn']['token']) . '&letter=' . $which;
}

/** The office sends the commitment letter on WhatsApp: the PDF link, what it asks of them, and the way back if they are not ready. */
function buynow_whatsapp_letter(array $app): string
{
    $first = trim(explode(' ', trim((string) $app['name']))[0] ?? '') ?: 'there';
    $bn = $app['details']['bn'];
    $f = buynow_figures($bn);
    $text = 'Hi ' . $first . ', this is ' . SITE_NAME . ' Pre-Auction. Here is your commitment letter for the ' . $bn['vehicle']
        . ' (Pre-Auction price ' . format_rand($f['price']) . ', commitment ' . $f['percent'] . '% = ' . format_rand($f['commitment']) . ', deducted from the price — not an extra cost):'
        . "\n" . buynow_letter_link($app)
        . "\n\nPlease read it, then confirm on your Pre-Auction page that you understand it and are going ahead:\n" . buynow_link($app) . '#confirm'
        . "\n\nThe commitment is required to reserve the vehicle and receive your Buyer's Code — viewings at our head office by appointment only (no walk-ins), or a test drive on delivery."
        . ' Not ready to commit? You can register and bid at auction instead, with previews every ' . viewing_day_name() . ' at our auction warehouse.';
    return wa_link_to((string) $app['phone'], $text);
}

/** A signed-in client's Pre-Auction requests (by their email), newest first — for My account. */
function buynow_for_email(string $email): array
{
    if ($email === '') {
        return [];
    }
    $stmt = db()->prepare("SELECT id FROM enquiries WHERE type = 'offer' AND email = ? AND details LIKE '%\"bn\"%' ORDER BY id DESC LIMIT 10");
    $stmt->execute([$email]);
    return array_values(array_filter(array_map(static fn($id) => buynow_get((int) $id), $stmt->fetchAll(PDO::FETCH_COLUMN))));
}

/** The gate-pass details a buyer gives when confirming, as cleaned data, or a list of errors. */
function buynow_gate_input(array $in): array
{
    $errors = [];
    $id = strtoupper(preg_replace('~[^A-Za-z0-9]~', '', (string) ($in['id_number'] ?? '')));
    if (strlen($id) < 6) {
        $errors['id_number'] = 'Please give your SA ID or passport number — security checks it against your ID at the gate.';
    }
    $people = (int) ($in['people'] ?? 1);
    if ($people < 1 || $people > 4) {
        $errors['people'] = 'Up to four people per appointment, including you.';
    }
    foreach (['ack_mandatory', 'ack_pay', 'ack_code'] as $ack) {
        if (empty($in[$ack])) {
            $errors['ack'] = 'Please tick all three to confirm you are going ahead.';
        }
    }
    return [$errors, [
        'id_last4' => substr($id, -4),          // only the last four are kept (POPIA): security matches them to the ID
        'people'   => $people,
        'mechanic' => mb_substr(trim((string) ($in['mechanic'] ?? '')), 0, 80),
        'car_reg'  => mb_strtoupper(mb_substr(trim((string) ($in['car_reg'] ?? '')), 0, 20)),
    ]];
}

/** Step 3a: the buyer confirms they are going ahead (the commitment is mandatory) — the invoice is drafted for the office. */
function buynow_confirm(array $app, array $gate): int
{
    $app['details']['bn']['confirmed_at'] = date('Y-m-d H:i:s');
    $app['details']['bn']['gate'] = $gate;
    buynow_save($app);
    if (($app['details']['bn']['status'] ?? '') !== 'approved') {   // confirmed while we review: the invoice follows on approval
        mail_after_response(static fn() => mail_buynow_office($app, 'Pre-Auction: buyer confirmed — ready to approve',
            'read the commitment letter and confirmed they are going ahead, with their gate-pass details. Approve it (or suggest a %) and the invoice is drafted straight away.'));
        return 0;
    }
    $invoiceId = buynow_draft_invoice($app);
    $f = buynow_figures($app['details']['bn']);
    mail_after_response(static fn() => mail_buynow_office($app, 'Pre-Auction: buyer confirmed — send the commitment invoice',
        'confirmed they are going ahead with the ' . format_rand($f['commitment']) . ' commitment and gave their gate-pass details. The commitment invoice is drafted — check it and send it.'));
    return $invoiceId;
}

/** The buyer is not ready to pay a commitment: the request closes and they are pointed to registering and bidding. */
function buynow_not_ready(array $app, string $reason = ''): void
{
    $app['details']['bn']['not_ready_at'] = date('Y-m-d H:i:s');
    $app['details']['bn']['not_ready_reason'] = mb_substr(trim($reason), 0, 300);
    buynow_save($app);
    db()->prepare("UPDATE enquiries SET status = 'closed' WHERE id = ?")->execute([(int) $app['id']]);
    mail_after_response(static fn() => mail_buynow_office($app, 'Pre-Auction: buyer not ready to commit',
        'is not ready to pay the Pre-Auction commitment' . ($reason !== '' ? ' (' . $reason . ')' : '') . '. They were pointed to registering and bidding, with the ' . viewing_day_name() . ' previews.'));
}

/**
 * The gate pass security checks at head office: who, which vehicle, where it stands, when, and how many.
 * Looked up by Buyer's Code (gate.php). Only codes on a paid commitment, not refunded or sold.
 */
function buynow_gate_lookup(string $code): ?array
{
    $code = preg_replace('~\D~', '', $code);
    if (strlen($code) < 4) {
        return null;
    }
    $stmt = db()->prepare("SELECT id FROM invoices WHERE buyer_code = ? AND kind = 'pre_auction' AND status IN ('deposit_paid','paid') ORDER BY id DESC LIMIT 1");
    $stmt->execute([$code]);
    $invoiceId = (int) $stmt->fetchColumn();
    if (!$invoiceId) {
        return null;
    }
    $find = db()->prepare("SELECT id FROM enquiries WHERE type = 'offer' AND details LIKE ?");
    $find->execute(['%"invoice_id":' . $invoiceId . '%']);
    foreach ($find->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $app = buynow_get((int) $id);
        if ($app && (int) ($app['details']['bn']['invoice_id'] ?? 0) === $invoiceId) {
            return $app;
        }
    }
    return null;
}

/** Pre-Auction visitors expected at head office on a day (Y-m-d): paid, with a viewing that day. */
function buynow_expected(string $date): array
{
    $out = [];
    foreach (db()->query("SELECT id FROM enquiries WHERE type = 'offer' AND details LIKE '%\"paid_at\"%' AND created_at >= NOW() - INTERVAL 60 DAY") as $row) {
        $app = buynow_get((int) $row['id']);
        if ($app && ($app['details']['viewing']['date'] ?? '') === $date && empty($app['details']['bn']['refund_at']) && empty($app['details']['bn']['sold_at'])) {
            $out[] = $app;
        }
    }
    usort($out, static fn($a, $b) => strcmp((string) ($a['details']['viewing']['time'] ?? ''), (string) ($b['details']['viewing']['time'] ?? '')));
    return $out;
}

/** The secret link for the security guard's phone (gate.php?k=…). */
function gate_key(): string
{
    $key = (string) setting('gate_key', '');
    if ($key === '') {
        $key = bin2hex(random_bytes(12));
        set_setting('gate_key', $key);
    }
    return $key;
}

function gate_link(): string
{
    return absolute_url('gate.php') . '?k=' . gate_key();
}

/** A paid commitment invoice: send the Buyer's Code letter (step 4). Called from set_invoice_status(). */
function buynow_on_invoice_paid(int $invoiceId): void
{
    // A paid top-up after a declined commitment (includes/buynow-review.php): the Buyer's Code follows.
    if (function_exists('buynow_review_topup_paid') && buynow_review_topup_paid($invoiceId)) {
        return;
    }
    $stmt = db()->prepare("SELECT id FROM enquiries WHERE type = 'offer' AND details LIKE ?");
    $stmt->execute(['%"invoice_id":' . $invoiceId . '%']);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $app = buynow_get((int) $id);
        if ($app && (int) ($app['details']['bn']['invoice_id'] ?? 0) === $invoiceId && empty($app['details']['bn']['paid_at'])) {
            $app['details']['bn']['paid_at'] = date('Y-m-d H:i:s');
            $app['details']['bn']['held'] = vehicle_hold((int) $app['details']['bn']['vehicle_id']);   // off the auction, in their name
            if (function_exists('code_outbox_on') && code_outbox_on()) {
                $app['details']['bn']['code_pending'] = date('Y-m-d H:i:s');   // waits on Admin → Codes & test drives for the office to send
                buynow_save($app);
                return;
            }
            buynow_save($app);
            $invoice = find_invoice($invoiceId);
            $vehicle = find_vehicle(null, (int) $app['details']['bn']['vehicle_id']);
            mail_buynow_code($app, $vehicle, (string) ($invoice['buyer_code'] ?? ''));
            return;
        }
    }
    // An invoice from the older "Offer" tool, not linked to a Pre-Auction request: still hold the vehicle and send the Buyer's Code.
    $invoice = find_invoice($invoiceId);
    if ($invoice && $invoice['kind'] === 'pre_auction' && !str_contains((string) $invoice['vehicle_summary'], 'balance after')
        && !empty($invoice['buyer_code']) && !empty($invoice['vehicle_id']) && setting('buyer_code_sent_' . $invoiceId, '') === '') {
        set_setting('buyer_code_sent_' . $invoiceId, date('Y-m-d H:i:s'));
        vehicle_hold((int) $invoice['vehicle_id']);
        if (function_exists('code_outbox_on') && code_outbox_on()) {
            code_outbox_invoice_add($invoiceId);   // waits on Admin → Codes & test drives
            return;
        }
        $vehicle = find_vehicle(null, (int) $invoice['vehicle_id']);
        mail_buyer_code(['name' => $invoice['buyer_name'], 'email' => $invoice['buyer_email']], (string) $invoice['buyer_code'], $vehicle ?: [],
            ['invoice' => $invoice['invoice_number']]);
    }
}

/**
 * Takes a lot off the auction for a buyer who has paid (Pre-Auction commitment or finance deposit): status
 * 'withdrawn' hides it from the site and from bidding. Only lots that still have no bids are held.
 */
function vehicle_hold(int $vehicleId): bool
{
    $stmt = db()->prepare("UPDATE vehicles SET status = 'withdrawn' WHERE id = ? AND bid_count = 0 AND status IN ('active','coming_soon','ended')");
    $stmt->execute([$vehicleId]);
    return $stmt->rowCount() > 0;
}

/** Back on sale after a buyer withdrew: as a closed lot with no bids, so Pre-Auction works and the autopilot relists it. */
function vehicle_release(int $vehicleId): bool
{
    $stmt = db()->prepare("UPDATE vehicles SET status = 'ended' WHERE id = ? AND status = 'withdrawn'");
    $stmt->execute([$vehicleId]);
    return $stmt->rowCount() > 0;
}

/** The sale went through: Pre-Auction ('pre_auction') or in-house finance ('finance'). */
function vehicle_mark_sold(int $vehicleId, float $price, string $via): void
{
    db()->prepare("UPDATE vehicles SET status = 'sold', sold_price = ?, sold_via = ?, sold_at = NOW() WHERE id = ?")
        ->execute([$price, in_array($via, ['pre_auction', 'finance'], true) ? $via : 'pre_auction', $vehicleId]);
}

/** Step 5: the balance invoice (price less the commitment already paid), drafted for the office to check and send. */
function buynow_balance_invoice(array &$app): int
{
    $bn = $app['details']['bn'];
    if (!empty($bn['balance_invoice_id'])) {
        return (int) $bn['balance_invoice_id'];
    }
    $f = buynow_figures($bn);
    $made = create_invoice([
        'kind'            => 'pre_auction',
        'vehicle_id'      => (int) $bn['vehicle_id'],
        'buyer_name'      => (string) $app['name'],
        'buyer_email'     => (string) $app['email'],
        'buyer_phone'     => (string) $app['phone'],
        'vehicle_summary' => $bn['vehicle'] . ' — balance after your ' . format_rand($f['commitment']) . ' commitment',
        'total_price'     => $f['balance'],
        'deposit_amount'  => $f['balance'],
        'notes'           => 'Pre-Auction price ' . format_rand($f['price']) . ', less your commitment of ' . format_rand($f['commitment'])
            . ' already paid = balance of ' . format_rand($f['balance']) . '. Pay only into the account on this invoice; bring your Buyer\'s Code to collect.',
        'valid_days'      => 3,
    ]);
    $app['details']['bn']['balance_invoice_id'] = (int) $made['id'];
    buynow_save($app);
    return (int) $made['id'];
}

/** Other open Pre-Auction or finance requests on the same vehicle (first to pay gets it), for the admin warning. */
function vehicle_open_requests(int $vehicleId, int $exceptId): int
{
    $stmt = db()->prepare("SELECT COUNT(*) FROM enquiries WHERE vehicle_id = ? AND id <> ? AND type IN ('offer','finance') AND status <> 'closed'
        AND created_at >= NOW() - INTERVAL 30 DAY");
    $stmt->execute([$vehicleId, $exceptId]);
    return (int) $stmt->fetchColumn();
}

/** Finance and Pre-Auction requests waiting on the office, for the admin menu badge. */
function buynow_finance_waiting(string $only = ''): int
{
    $n = 0;
    foreach (db()->query("SELECT type, details FROM enquiries WHERE type IN ('offer','finance') AND status <> 'closed' AND created_at >= NOW() - INTERVAL 60 DAY") as $row) {
        $d = json_decode((string) $row['details'], true) ?: [];
        if (!empty($d['bn'])) {
            if ($only === 'finance') {
                continue;
            }
            $key = buynow_stage($d)['key'];
            $n += in_array($key, ['requested', 'approved', 'buying'], true) || (($d['viewing']['status'] ?? '') === 'requested' && $key === 'paid')
                || ($key === 'invoiced' && !empty($d['docs']['payment']['files'])) ? 1 : 0;
        } elseif ($row['type'] === 'finance' && !empty($d['quote']) && $only !== 'buynow') {
            $n += finance_inhouse_waiting($d) !== null ? 1 : 0;
        }
    }
    return $n;
}

/** The Buyer's Code for a request (from its invoice), or ''. */
function buynow_code(array $app): string
{
    $id = (int) ($app['details']['bn']['invoice_id'] ?? 0);
    $invoice = $id ? find_invoice($id) : null;
    return (string) ($invoice['buyer_code'] ?? '');
}

/** Viewing at head office: the office confirms the buyer's time, or offers slots; the buyer can accept one. */
function buynow_viewing_answer(array $app, string $status, array $slots = [], string $note = '', string $by = 'office'): void
{
    $v = $app['details']['viewing'] ?? [];
    if ($status === 'confirmed' && $slots) {
        [$v['date'], $v['time']] = $slots[0];
    }
    $v['status'] = $status;
    $v['slots'] = $status === 'offered' ? $slots : [];
    $v['office_note'] = mb_substr(trim($note), 0, 400);
    $app['details']['viewing'] = $v;
    buynow_save($app);
    mail_after_response(static function () use ($app, $by): void {
        mail_buynow_viewing($app);
        if ($by === 'client') {
            mail_buynow_office($app, 'Pre-Auction: viewing slot accepted', 'accepted the head-office viewing slot you offered: '
                . finance_viewing_label((string) $app['details']['viewing']['date'], (string) $app['details']['viewing']['time']) . '.');
        }
    });
}

/** The apologetic decline letter (PDF) for a Pre-Auction request we cannot approve: the reason, and the other ways to buy. */
function buynow_decline_pdf(array $app, ?array $vehicle): string
{
    require_once __DIR__ . '/fpdf/fpdf.php';
    $bn = $app['details']['bn'];
    $f = buynow_figures(['percent' => (int) $bn['percent'], 'approved_percent' => (int) $bn['percent']] + $bn);
    $first = nice_label(trim(explode(' ', trim((string) $app['name']))[0] ?? '')) ?: 'Client';
    $title = $vehicle ? vehicle_title($vehicle) : (string) $bn['vehicle'];
    $note = trim((string) ($bn['office_note'] ?? ''));
    $L = [
        'doc'      => 'Pre-Auction Letter of Decline',
        'title'    => 'About your Pre-Auction request',
        'refs'     => ['Date: ' . date('j F Y'), 'Ref.: BN-' . date('Ymd') . '-' . (int) $app['id']],
        'to'       => array_values(array_filter(['<b>' . str_replace(['<', '>'], '', (string) $app['name']) . '</b>', (string) $app['phone'], (string) $app['email']])),
        'greeting' => 'Dear ' . $first . ',',
        're'       => 'RE: PRE-AUCTION — ' . strtoupper($title),
        'intro'    => 'Thank you for choosing ' . SITE_NAME . ' and for your interest in this vehicle. We are sorry to let you know that we are <b>unable to approve your Pre-Auction request</b> at this time. '
            . 'We understand this is disappointing, and we sincerely apologise for any inconvenience. No commitment has been charged, so <b>you owe us nothing</b>.',
        'table_title' => 'YOUR REQUEST',
        'rows'     => [
            ['Vehicle', str_replace(['<', '>'], '', $title) . (!empty($vehicle['stock_code']) ? '  (stock no. ' . $vehicle['stock_code'] . ')' : '')],
            ['Pre-Auction price', 'R' . number_format($f['price'], 0, '.', ',')],
            ['Commitment asked for', (int) $bn['percent'] . '% — R' . number_format($f['commitment'], 0, '.', ',')],
            ['Requested on', date('j F Y', strtotime((string) ($bn['at'] ?? $app['created_at'] ?? 'now')))],
        ],
        'sections' => [
            ['WHY WE COULD NOT APPROVE IT', $note !== ''
                ? [str_replace(['<', '>'], '', $note)]
                : ['Pre-Auction is only possible while a vehicle has no bids and the seller accepts a sale before the auction. On this vehicle we are not able to go ahead this time — '
                   . 'for example because it has received a bid, another buyer\'s commitment was paid first, or the seller has not accepted a Pre-Auction sale.']],
            ['WHAT YOU CAN DO NEXT', [
                '<b>Bid on it at auction.</b> Register as a bidder — your registration deposit is refundable and goes towards your purchase. View on a ' . viewing_day_name()
                    . ' at our auction warehouse, ' . COMPANY_ADDRESS . ', with a trusted mechanic, and bid online: the highest bid when the auction closes wins.',
                '<b>Choose another Pre-Auction vehicle.</b> New stock arrives every week. Reply to this letter or call ' . COMPANY_PHONE . ' and we will suggest vehicles that suit your budget.',
                '<b>In-house finance.</b> No credit check, on vehicles with no bids — get an instant quotation on our website.',
            ]],
        ],
        'note'     => 'Thank you for your understanding. We value your interest and hope to help you find the right vehicle soon. '
            . 'Our banking details never change by email, SMS or WhatsApp.',
        'from'     => 'Pre-Auction Department',
    ];
    return (new FinanceQuotationPdf(['plans' => []]))->renderLetter($L);
}

/** The commitment letter (approved or suggested percentage) as PDF bytes. */
function buynow_letter_pdf(array $app, ?array $vehicle): string
{
    require_once __DIR__ . '/fpdf/fpdf.php';
    $bn = $app['details']['bn'];
    $f = buynow_figures($bn);
    $countered = $bn['status'] === 'countered';
    $requested = $bn['status'] === 'requested';
    $first = nice_label(trim(explode(' ', trim((string) $app['name']))[0] ?? '')) ?: 'Client';
    $v = $app['details']['viewing'] ?? [];
    $title = $vehicle ? vehicle_title($vehicle) : (string) $bn['vehicle'];
    $refund = $f['fee'] > 0 ? 'refunded less an admin charge of R' . number_format($f['fee'], 0, '.', ',') : 'refunded in full';
    $L = [
        'doc'      => 'Pre-Auction Commitment Letter',
        'title'    => $requested ? 'Your Pre-Auction request — please confirm' : ($countered ? 'Your Pre-Auction commitment proposal' : 'Your Pre-Auction commitment is approved'),
        'refs'     => ['Date: ' . date('j F Y'), 'Ref.: BN-' . date('Ymd') . '-' . (int) $app['id']],
        'to'       => array_values(array_filter(['<b>' . str_replace(['<', '>'], '', (string) $app['name']) . '</b>', (string) $app['phone'], (string) $app['email']])),
        'greeting' => 'Dear ' . $first . ',',
        're'       => 'RE: PRE-AUCTION — ' . strtoupper($title),
        'intro'    => $requested
            ? 'Thank you for your Pre-Auction request with a commitment of <b>' . $f['percent'] . '%</b>. Our team reviews it shortly, normally within one working day. '
              . 'Please read this letter and confirm on your Pre-Auction page that you understand it and are going ahead — buyers who confirm are approved first, '
              . 'and once approved your invoice comes straight to you. The moment your commitment is paid, the vehicle is withdrawn from the auction and held in your name.'
            : ($countered
            ? 'Thank you for your Pre-Auction request. We are able to approve a commitment of <b>' . $f['percent'] . '%</b> on this vehicle (you asked for '
              . (int) $bn['percent'] . '%). If you accept and confirm the points below on your Pre-Auction page, your commitment invoice follows and the vehicle is held in your name the moment it is paid.'
            : (!empty($bn['office_offered'])
                ? 'Thank you for your Pre-Auction enquiry. We are pleased to offer you this vehicle at its Pre-Auction price with a commitment of <b>' . $f['percent'] . '%</b>. Before we send your invoice, please read this letter '
                : 'Thank you for choosing Pre-Auction. We are pleased to approve your commitment of <b>' . $f['percent'] . '%</b>. Before we send your invoice, please read this letter ')
              . 'and confirm on your Pre-Auction page that you understand it and are going ahead. The moment your commitment is paid, the vehicle is withdrawn from the auction and held in your name.'),
        'highlight'   => [($requested ? 'Commitment requested (' : 'Commitment payable (') . $f['percent'] . '%)', 'R' . number_format($f['commitment'], 0, '.', ',')],
        'table_title' => $requested ? 'REQUESTED TERMS (SUBJECT TO APPROVAL)' : ($countered ? 'PROPOSED TERMS' : 'APPROVED TERMS'),
        'rows'     => [
            ['Vehicle', str_replace(['<', '>'], '', $title) . (!empty($vehicle['stock_code']) ? '  (stock no. ' . $vehicle['stock_code'] . ')' : '')],
            ['Pre-Auction price', 'R' . number_format($f['price'], 0, '.', ',')],
            ['Commitment', $f['percent'] . '% — R' . number_format($f['commitment'], 0, '.', ',') . ' (deducted from the price)'],
            ['Balance', 'R' . number_format($f['balance'], 0, '.', ',') . ' — only if you go ahead after your test drive'],
            ['Preferred viewing', !empty($v['date']) ? finance_viewing_label((string) $v['date'], (string) $v['time']) . ' at our head office (confirmed or rescheduled once you have your Buyer\'s Code)' : 'To be booked'],
        ],
        'sections' => [
            ['WHAT YOUR COMMITMENT MEANS', [
                '<b>Not an extra or hidden cost.</b> It is deducted from the Pre-Auction price and counts directly toward what you pay.',
                '<b>You are not forced to take the vehicle.</b> After your inspection and test drive, pay the balance and drive away — or ask for your commitment back: it is ' . $refund . '.',
                '<b>The vehicle is yours alone.</b> Once paid, it is withdrawn from the auction: nobody else can bid on it or buy it.',
            ]],
            ['PLEASE CONFIRM — BEFORE YOUR INVOICE IS SENT', [
                'On your Pre-Auction page, confirm that you understand: <b>(1)</b> the commitment of R' . number_format($f['commitment'], 0, '.', ',') . ' is required to reserve the vehicle and to receive your Buyer\'s Code; '
                    . '<b>(2)</b> you pay within 3 days of your invoice, only into the account on it; <b>(3)</b> viewings are at our head office only, by appointment, with your Buyer\'s Code.',
                'Give your gate-pass details (ID or passport number — we keep only the last four digits — and who is coming with you), so our security team knows who you are, '
                    . 'which vehicle you are coming for and where it stands in our yard.',
                'Not ready to pay a commitment? You can register as a bidder, view on a ' . viewing_day_name() . ' at our auction warehouse and bid instead.',
            ]],
            ['YOUR NEXT STEPS', [
                'Pay the commitment only into the bank account on your official invoice, and upload your proof of payment on your Pre-Auction page.',
                'We then send your six-digit <b>Buyer\'s Code</b>, and confirm your preferred time or agree a new one with you, at our head office, ' . COMPANY_HEAD_OFFICE
                    . '. <b>No Buyer\'s Code, no entry</b> — no walk-ins. A trusted mechanic is welcome.',
            ]],
        ],
        'note'     => 'Vehicles are sold as they stand (voetstoots), which is why we ask you to inspect and test drive before you pay the balance. '
            . 'Our banking details never change by email, SMS or WhatsApp.',
        'from'     => 'Pre-Auction Department',
        'photos'   => letter_photos((int) $bn['vehicle_id']),
    ];
    return (new FinanceQuotationPdf(['plans' => []]))->renderLetter($L);
}

/** The Buyer's Code letter as PDF bytes. */
function buynow_code_pdf(array $app, ?array $vehicle, string $code): string
{
    require_once __DIR__ . '/fpdf/fpdf.php';
    $bn = $app['details']['bn'];
    $f = buynow_figures($bn);
    $v = $app['details']['viewing'] ?? [];
    $first = nice_label(trim(explode(' ', trim((string) $app['name']))[0] ?? '')) ?: 'Client';
    $title = $vehicle ? vehicle_title($vehicle) : (string) $bn['vehicle'];
    $confirmed = ($v['status'] ?? '') === 'confirmed';
    $L = [
        'doc'      => 'Buyer\'s Code Letter',
        'title'    => 'Your Buyer\'s Code',
        'refs'     => ['Date: ' . date('j F Y'), 'Ref.: BN-' . date('Ymd') . '-' . (int) $app['id']],
        'to'       => array_values(array_filter(['<b>' . str_replace(['<', '>'], '', (string) $app['name']) . '</b>', (string) $app['phone']])),
        'greeting' => 'Dear ' . $first . ',',
        're'       => 'RE: PRE-AUCTION — ' . strtoupper($title),
        'intro'    => 'Thank you — your commitment of <b>R' . number_format($f['commitment'], 0, '.', ',') . '</b> has reflected. The ' . str_replace(['<', '>'], '', $title)
            . ' is now withdrawn from the auction and held in your name. Below is your six-digit Buyer\'s Code: it is your entry pass to our head office.',
        'highlight'   => ['Buyer\'s Code', $code !== '' ? implode(' ', str_split($code, 3)) : 'Sent by SMS'],
        'table_title' => 'YOUR APPOINTMENT',
        'rows'     => [
            ['When', !empty($v['date']) ? finance_viewing_label((string) $v['date'], (string) $v['time']) . ($confirmed ? '' : ' (your preferred time: we confirm it or agree a new time with you)') : 'We agree a time with you'],
            ['Where', 'Head office: ' . COMPANY_HEAD_OFFICE],
            ['Vehicle', str_replace(['<', '>'], '', $title) . (!empty($vehicle['stock_code']) ? '  (stock no. ' . $vehicle['stock_code'] . ')' : '')],
            ...(($vin = vehicle_vin((int) $bn['vehicle_id'])) !== '' ? [['VIN', $vin . ' (reserved for you)']] : []),
            ...(!empty($bn['section']) ? [['Yard section', (string) $bn['section']]] : []),
            ...(!empty($bn['gate']) ? [['Gate pass', 'ID ending ' . $bn['gate']['id_last4'] . ' · ' . (int) $bn['gate']['people'] . ((int) $bn['gate']['people'] === 1 ? ' person' : ' people')
                . ($bn['gate']['mechanic'] !== '' ? ' incl. mechanic ' . $bn['gate']['mechanic'] : '') . ($bn['gate']['car_reg'] !== '' ? ' · car ' . $bn['gate']['car_reg'] : '')]] : []),
            ['Paid (commitment)', 'R' . number_format($f['commitment'], 0, '.', ',')],
            ['Balance if you go ahead', 'R' . number_format($f['balance'], 0, '.', ',')],
        ],
        'sections' => [
            ['ON THE DAY', [
                '<b>No Buyer\'s Code, no entry.</b> Keep it safe and never share it. We do not accept walk-ins.',
                'Bring your ID and your driver\'s licence. You are welcome to bring a trusted mechanic to inspect the vehicle.',
                'Inspect it and take a supervised test drive. Then decide: pay the balance and drive away, or ask for your commitment back.',
            ]],
        ],
        'note'     => 'Pre-Auction viewings take place at our head office or on delivery; the ' . viewing_day_name() . ' previews at the auction warehouse are for auction bidders. '
            . 'Pay the balance only into the account on your official invoice.',
        'from'     => 'Pre-Auction Department',
        'photos'   => letter_photos((int) $bn['vehicle_id']),
    ];
    return (new FinanceQuotationPdf(['plans' => []]))->renderLetter($L);
}

/** The office's one-tap WhatsApp to the buyer: their next step and their link. */
function buynow_whatsapp(array $app): string
{
    $first = trim(explode(' ', trim((string) $app['name']))[0] ?? '') ?: 'there';
    $bn = $app['details']['bn'];
    $f = buynow_figures($bn);
    $text = match (buynow_stage($app['details'])['key']) {
        'requested' => 'we have your Pre-Auction request for the ' . $bn['vehicle'] . ' and are reviewing your ' . (int) $bn['percent'] . '% commitment.'
            . (empty($bn['confirmed_at']) ? ' Please read your commitment letter and confirm on your Pre-Auction page that you are going ahead:' : ''),
        'confirm'   => 'your ' . $f['percent'] . '% commitment on the ' . $bn['vehicle'] . ' is approved. Please read your commitment letter and confirm on your Pre-Auction page that you are going ahead — your invoice then comes straight to you:',
        'countered' => 'we can approve a ' . $f['percent'] . '% commitment (R' . number_format($f['commitment'], 0, '.', ' ') . ') on the ' . $bn['vehicle'] . '. Please accept it on your Pre-Auction page:',
        'approved'  => 'your ' . $f['percent'] . '% commitment on the ' . $bn['vehicle'] . ' is approved — your invoice is on its way.',
        'invoiced'  => 'a reminder that your commitment invoice of R' . number_format($f['commitment'], 0, '.', ' ') . ' is waiting. After paying, please upload your proof of payment:',
        'paid'      => 'your Buyer\'s Code is in your email. ' . (appt_confirmed($app['details']['viewing'] ?? []) ? 'See you on ' . finance_viewing_label((string) $app['details']['viewing']['date'], (string) $app['details']['viewing']['time']) . '. No code, no entry.' : 'Your test drive is not booked yet — please wait for our confirmation of the date and time before you come.'),
        'declined'  => 'thank you for your Pre-Auction request. We could not approve it this time — we are happy to suggest other vehicles.',
        default     => 'about your Pre-Auction request:',
    };
    return wa_link_to((string) $app['phone'], 'Hi ' . $first . ', this is ' . SITE_NAME . ' Pre-Auction — ' . $text . "\n" . buynow_link($app));
}

/** A made-up request on a lot, for the email previews. */
function buynow_sample(array $vehicle, string $status = 'requested'): array
{
    $price = buynow_price($vehicle) ?: (float) ($vehicle['starting_bid'] ?? 120000);
    return ['id' => 0, 'name' => 'Thabo Mokoena', 'email' => 'thabo@example.com', 'phone' => '082 123 4567', 'user_id' => null,
        'details' => ['bn' => ['token' => str_repeat('0', 32), 'price' => $price, 'percent' => 30, 'status' => $status, 'approved_percent' => $status === 'approved' ? 30 : null,
            'office_percent' => $status === 'countered' ? 40 : null, 'at' => date('Y-m-d H:i:s'), 'vehicle' => vehicle_title($vehicle), 'vehicle_id' => (int) ($vehicle['id'] ?? 0)],
            'viewing' => ['status' => 'requested', 'date' => date('Y-m-d', strtotime('next friday')), 'time' => '10:00', 'mechanic' => 1]]];
}

// ── Expiry: an unpaid commitment invoice lapses (3 days) ─────

/** Expires overdue invoices and tells Pre-Auction buyers (and the office) once. Runs from the cron and when the pages load. */
function buynow_expire_run(): int
{
    if (!has_tables('invoices')) {
        return 0;
    }
    expire_old_invoices();
    $n = 0;
    $invoices = db()->query("SELECT id FROM invoices WHERE kind = 'pre_auction' AND status = 'expired' AND expires_at >= NOW() - INTERVAL 30 DAY")->fetchAll(PDO::FETCH_COLUMN);
    $rows = [];
    $find = db()->prepare("SELECT id FROM enquiries WHERE type = 'offer' AND status <> 'closed' AND details LIKE ?");
    foreach ($invoices as $invoiceId) {
        $find->execute(['%"invoice_id":' . (int) $invoiceId . '%']);   // checked exactly below (buynow_stage)
        $rows = array_merge($rows, $find->fetchAll(PDO::FETCH_COLUMN));
    }
    foreach (array_unique($rows) as $id) {
        $app = buynow_get((int) $id);
        if (!$app || !empty($app['details']['bn']['paid_at']) || !empty($app['details']['bn']['expired_at']) || buynow_stage($app['details'])['key'] !== 'expired') {
            continue;
        }
        $app['details']['bn']['expired_at'] = date('Y-m-d H:i:s');
        buynow_save($app);
        mail_buynow_expired($app);
        mail_buynow_office($app, 'Pre-Auction: commitment invoice expired', 'did not pay the commitment invoice in time, so it has expired. Renew it if they still want the vehicle, or close the request.');
        $n++;
    }
    return $n;
}

/**
 * The office puts another vehicle on a client's Pre-Auction enquiry — no need for them to apply again.
 * The new vehicle must still be on Pre-Auction (no bids). Any unpaid commitment invoice for the old
 * vehicle is cancelled and, if the request was already approved, a fresh one is drafted for the new
 * vehicle at the same percentage. Returns [error, new invoice id or 0].
 *
 * @return array{0: string, 1: int}
 */
function buynow_change_vehicle(int $enquiryId, int $vehicleId, bool $byClient = false): array
{
    $stmt = db()->prepare("SELECT * FROM enquiries WHERE id = ? AND type IN ('offer','buy_now')");
    $stmt->execute([$enquiryId]);
    $row = $stmt->fetch();
    if (!$row) {
        return ['That request was not found.', 0];
    }
    $vehicle = find_vehicle(null, $vehicleId);
    if (!$vehicle) {
        return ['That vehicle was not found.', 0];
    }
    $price = buynow_price($vehicle);
    if ($price <= 0) {
        return [vehicle_title($vehicle) . ' is not on Pre-Auction (it has bids, or no opening bid set). Choose another vehicle.', 0];
    }
    $details = json_decode((string) $row['details'], true) ?: [];
    $bn = $details['bn'] ?? null;
    if ($bn && (!empty($bn['paid_at']) || !empty($bn['buying_at']) || !empty($bn['refund_at']))) {
        return ['They have already paid a commitment on ' . ($bn['vehicle'] ?? 'the first vehicle') . ' — use "Switch" on their client file so the payment moves with them.', 0];
    }
    if ($bn && !empty($bn['invoice_id']) && ($old = find_invoice((int) $bn['invoice_id']))) {
        if (in_array($old['status'], ['deposit_paid', 'paid'], true)) {
            return ['The commitment invoice ' . $old['invoice_number'] . ' is already paid — use "Switch" on their client file.', 0];
        }
        if (in_array($old['status'], ['draft', 'sent', 'expired'], true)) {
            set_invoice_status((int) $old['id'], 'cancelled');
        }
    }
    $was = !$bn && $row['vehicle_id'] ? find_vehicle(null, (int) $row['vehicle_id']) : null;
    $from = $bn['vehicle'] ?? ($was ? vehicle_title($was) : '');
    $details['vehicle_changes'][] = ['at' => date('Y-m-d H:i:s'), 'from' => $from, 'to' => vehicle_title($vehicle)];
    $details['pre_auction_price'] = $price;
    $invoiceId = 0;
    if ($bn) {
        $hadInvoice = !empty($bn['invoice_id']) && !$byClient;
        unset($bn['invoice_id'], $bn['expired_at'], $bn['held'], $bn['followup']);
        if ($byClient) {   // the client chose another vehicle: it goes back to the office to approve for that vehicle
            $bn['status'] = 'requested';
            unset($bn['approved_percent'], $bn['office_percent'], $bn['decided_at'], $bn['confirm_requested_at'], $bn['not_ready_at'], $bn['office_note']);
            $bn['changed_by_client_at'] = date('Y-m-d H:i:s');
        }
        $bn['vehicle_id'] = (int) $vehicle['id'];
        $bn['vehicle'] = vehicle_title($vehicle);
        $bn['price'] = $price;
        $details['bn'] = $bn;
    }
    db()->prepare('UPDATE enquiries SET vehicle_id = ?, details = ? WHERE id = ?')
        ->execute([(int) $vehicle['id'], json_encode($details, JSON_UNESCAPED_UNICODE), $enquiryId]);
    if ($bn && !$byClient && ($hadInvoice || ($bn['status'] === 'approved' && !empty($bn['confirmed_at'])))) {
        $app = buynow_get($enquiryId);
        $invoiceId = $app ? buynow_draft_invoice($app) : 0;
    }
    return ['', $invoiceId];
}

/**
 * Vehicles the office can put on a Pre-Auction enquiry, with a photo, so the right one is picked.
 *
 * @return list<array{id: int, title: string, stock: string, price: float, photo: string, km: string}>
 */
function buynow_picker_lots(): array
{
    $out = [];
    foreach (buynow_lots() as $v) {
        $out[] = ['id' => (int) $v['id'], 'title' => vehicle_title($v), 'stock' => (string) ($v['stock_code'] ?? ''),
            'price' => buynow_price($v), 'photo' => !empty($v['cover']) ? media($v['cover']) : '',
            'km' => !empty($v['mileage']) ? format_km($v['mileage']) : ''];
    }
    return $out;
}

/** The office renews an expired request: a fresh commitment invoice is drafted to review and send. */
function buynow_renew(array $app): int
{
    unset($app['details']['bn']['invoice_id'], $app['details']['bn']['expired_at']);
    buynow_save($app);
    return buynow_draft_invoice($app);
}

// ── POPIA: client documents are not kept longer than needed ──

function popia_keep_days(): int
{
    return max(7, min(730, (int) (setting('popia_keep_days', '') ?: 90)));
}

/** When a finance or Pre-Auction deal finished (sold, refunded, declined, expired), or null while it is still open. */
function deal_finished_at(array $enquiry, array $d): ?string
{
    $dates = array_filter([$d['sold_at'] ?? null, $d['bn']['sold_at'] ?? null, $d['bn']['refund_at'] ?? null, $d['bn']['expired_at'] ?? null,
        ($d['bn']['status'] ?? '') === 'declined' ? ($d['bn']['decided_at'] ?? null) : null]);
    if ($dates) {
        return max($dates);
    }
    // Abandoned: nothing has happened on it for a year.
    return strtotime((string) $enquiry['created_at']) < strtotime('-365 days') ? (string) $enquiry['created_at'] : null;
}

/** Deletes the uploaded documents of one application (files and the list), keeping a note of when. */
function documents_delete(array $enquiry, array $d): array
{
    $count = 0;
    foreach ($d['docs'] ?? [] as $kind => $doc) {
        foreach ($doc['files'] ?? [] as $file) {
            $real = realpath(APP_ROOT . '/' . ltrim((string) ($file['path'] ?? ''), '/'));
            $base = realpath(APP_ROOT . '/uploads/finance');
            if ($real && $base && str_starts_with($real, $base . DIRECTORY_SEPARATOR) && @unlink($real)) {
                $count++;
            }
        }
        $d['docs'][$kind]['files'] = [];
        $d['docs'][$kind]['deleted_at'] = date('Y-m-d H:i:s');
    }
    @rmdir(APP_ROOT . '/uploads/finance/' . (int) $enquiry['id']);
    db()->prepare('UPDATE enquiries SET details = ? WHERE id = ?')->execute([json_encode($d, JSON_UNESCAPED_UNICODE), (int) $enquiry['id']]);
    return [$count, $d];
}

/**
 * The daily clean-up: documents of deals finished more than popia_keep_days() ago are deleted, and
 * the account numbers on paid or declined refunds are masked to the last four digits.
 *
 * @return array{documents: int, refunds: int}
 */
function popia_cleanup_run(bool $force = false): array
{
    if (!$force && setting('popia_last_run', '') === date('Y-m-d')) {
        return ['documents' => 0, 'refunds' => 0];
    }
    set_setting('popia_last_run', date('Y-m-d'));
    $cutoff = strtotime('-' . popia_keep_days() . ' days');
    $files = 0;
    foreach (db()->query("SELECT id, created_at, details FROM enquiries WHERE type IN ('finance','offer') AND details LIKE '%\"files\":[{%'") as $row) {
        $d = json_decode((string) $row['details'], true) ?: [];
        $finished = deal_finished_at($row, $d);
        if ($finished !== null && strtotime($finished) < $cutoff) {
            $files += documents_delete($row, $d)[0];
        }
    }
    $refunds = 0;
    if (has_tables('refund_requests')) {
        $stmt = db()->prepare("SELECT id, account_number FROM refund_requests WHERE status IN ('paid','rejected') AND COALESCE(decided_at, created_at) < ?
            AND account_number IS NOT NULL AND account_number NOT LIKE '••••%'");
        $stmt->execute([date('Y-m-d H:i:s', $cutoff)]);
        foreach ($stmt->fetchAll() as $r) {
            db()->prepare('UPDATE refund_requests SET account_number = ? WHERE id = ?')->execute(['••••' . substr((string) $r['account_number'], -4), (int) $r['id']]);
            $refunds++;
        }
    }
    return ['documents' => $files, 'refunds' => $refunds];
}

