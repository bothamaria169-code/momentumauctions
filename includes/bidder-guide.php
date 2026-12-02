<?php
/**
 * The new bidder's guide, and viewing bookings.
 *
 * The guide is one list of steps, shown as they register, in their account (Auction guide), on
 * the live & online auctions page and in the welcome email — so a new bidder hears the same
 * rules everywhere: the deposit goes towards the purchase, the highest online bid wins, lots
 * with no bids go to live bidding, pay within 3 days, preview on the viewing day and bring a
 * trusted mechanic.
 *
 * Viewings (table viewing_bookings):
 *   preview  — a slot on the viewing day (VIEWING_DAY), booked when registering or from the
 *              account. Confirmed straight away: the yard is open for viewing that day anyway.
 *   collect  — after winning, the date the buyer wants to come and view and collect their
 *              vehicle (Monday to Saturday). The office approves it or offers open slots.
 */
declare(strict_types=1);

/** The viewing day as an ISO weekday (1 = Monday … 7 = Sunday). Wednesday unless VIEWING_DAY says otherwise. */
function viewing_day_number(): int
{
    $day = defined('VIEWING_DAY') ? trim((string) VIEWING_DAY) : '';
    $ts = $day !== '' ? strtotime('next ' . $day) : false;
    return $ts ? (int) date('N', $ts) : 3;
}

function viewing_day_name(): string
{
    return date('l', strtotime('Monday this week +' . (viewing_day_number() - 1) . ' days'));
}

/** @return list<string> the hourly slots on the viewing day, from VIEWING_HOURS ("09:00 – 15:00"), else 09:00–14:00. */
function preview_times(): array
{
    [$from, $to] = [9, 15];
    if (defined('VIEWING_HOURS') && preg_match_all('~(\d{1,2})(?::(\d{2}))?\s*(am|pm)?~i', (string) VIEWING_HOURS, $m, PREG_SET_ORDER) >= 2) {
        $hour = static fn(array $x): int => ((int) $x[1] % 12) + (strtolower($x[3] ?? '') === 'pm' ? 12 : ((int) $x[1] === 12 ? 12 : 0));
        [$a, $b] = [$hour($m[0]), $hour($m[1])];
        if ($a >= 6 && $b > $a && $b <= 20) {
            [$from, $to] = [$a, $b];
        }
    }
    $times = [];
    for ($h = $from; $h < $to; $h++) {
        $times[] = sprintf('%02d:00', $h);
    }
    return $times;
}

/** @return list<string> the next $count viewing days (Y-m-d), from tomorrow. */
function preview_dates(int $count = 4): array
{
    $dates = [];
    $ts = strtotime('tomorrow');
    while (count($dates) < $count) {
        if ((int) date('N', $ts) === viewing_day_number()) {
            $dates[] = date('Y-m-d', $ts);
        }
        $ts = strtotime('+1 day', $ts);
    }
    return $dates;
}

/** Collection / viewing times for a won vehicle. */
function collect_times(): array
{
    return ['08:00', '09:00', '10:00', '11:00', '12:00', '13:00', '14:00', '15:00'];
}

function viewing_label(string $date, string $time): string
{
    return date('l j F', strtotime($date) ?: time()) . ' at ' . $time;
}

/**
 * The new bidder's guide.
 *
 * @return list<array{0: string, 1: string, 2: string}> [icon, title, text]
 */
function bidder_guide_steps(): array
{
    $refund = auction_term_int('deposit_refund_days');
    $collect = auction_term_int('collection_days');
    $minutes = defined('ANTI_SNIPE_SECONDS') ? (int) (ANTI_SNIPE_SECONDS / 60) : 2;
    return [
        ['fa-user-plus', 'Open your account',
            'Browse and register for free. One account and one bidder number let you bid online every week and at our live auctions.'],
        ['fa-id-card', 'Pay your registration deposit',
            registration_deposit_range() . '. It activates your bidder number and is not an extra cost: it goes towards your purchase when you win, '
            . 'and is refunded in full within ' . $refund . ' working days if you do not.'],
        ['fa-magnifying-glass', 'Preview on a ' . viewing_day_name(),
            'Book a preview slot on our viewing day (every ' . viewing_day_name() . (defined('VIEWING_HOURS') ? ', ' . VIEWING_HOURS : '') . '). '
            . 'You are welcome to bring a trusted mechanic to inspect the vehicle with you. Photos and inspection reports are online any day.'],
        ['fa-gavel', 'Bid online — the highest bid wins',
            'The highest bid when the online auction closes wins. A bid in the last ' . $minutes . ' minutes extends the lot by ' . $minutes
            . ' minutes, so nobody is sniped. Tick "WhatsApp updates" and we tell you when a vehicle you bid on receives a new bid.'],
        ['fa-people-group', 'No bids? It goes to live bidding',
            'A vehicle that receives no bids on the online auction moves to live bidding at our next live auction. Until then you can buy it outright with Pre-Auction.'],
        ['fa-trophy', 'Won it? Confirm within ' . WIN_CONFIRM_DAYS . ' days',
            'We email you to congratulate you. Open the link in that email, confirm that we should go ahead with your invoice, and tell us when you can come through for the vehicle.'],
        ['fa-file-invoice-dollar', 'Pay within ' . payment_window_label(),
            'Your invoice follows your confirmation. Pay the balance by EFT within ' . payment_window_label()
            . ' of the auction closing, only into the bank account on your invoice. Unpaid after that, the sale can be cancelled.'],
        ['fa-calendar-check', 'View and collect',
            'Come through on the date you gave us — we confirm it by email, and you can change it under My account. You are welcome to bring your trusted mechanic. '
            . 'Collect within ' . $collect . ' days of paying, with your ID and bidder number.'],
    ];
}

/**
 * The law behind bidding, in short. Each entry: the Act, and what it means for a bidder here.
 * A plain-language summary for buyers, not legal advice.
 * @return list<array{0: string, 1: string}>
 */
function bidding_acts(): array
{
    return [
        ['Consumer Protection Act 68 of 2008, section 45',
            'The sale is complete when the lot is knocked down — online, when the lot closes. Until then a bid can be withdrawn. A reserve price, and any right of the owner or auctioneer to bid, must be made known beforehand, which is why every lot shows whether its reserve is met.'],
        ['Consumer Protection Act Regulations, 2011 (regulations 18 to 33)',
            'The auction and its rules must be advertised before it starts. Every bidder must register before bidding, with proof of identity and of address (regulation 26). Online auctions must run on a secure platform that is open to all registered bidders (regulation 30), and the auction records are kept for three years.'],
        ['Financial Intelligence Centre Act 38 of 2001 (FICA)',
            'We must confirm who you are. That is why registration asks for your ID or passport and proof of address before your bidder number is issued.'],
        ['Electronic Communications and Transactions Act 25 of 2002',
            'An agreement made electronically is as valid as one on paper. A bid you place online binds you just as a bid in the auction room would.'],
        ['Protection of Personal Information Act 4 of 2013 (POPIA)',
            'Your registration details are used to run the auction and meet our legal duties, and must be kept secure. You may ask to see or correct what we hold about you.'],
        ['National Road Traffic Act 93 of 1996',
            'Once the vehicle is yours, it must be registered in your name within 21 days of the change of ownership. We give you the documents you need at handover.'],
    ];
}

/** The guide as a numbered list; $compact for narrow places (the registration page, emails). */
function bidder_guide_html(bool $compact = false): string
{
    $html = '<ol class="bidder-guide' . ($compact ? ' compact' : '') . '">';
    foreach (bidder_guide_steps() as $i => [$icon, $title, $text]) {
        $html .= '<li><span class="bg-num">' . ($i + 1) . '</span><div><strong><i class="fa-solid ' . e($icon) . '"></i> ' . e($title) . '</strong>'
            . '<p>' . e($text) . '</p></div></li>';
    }
    return $html . '</ol>';
}

/** The guide for an email: simple numbered list, inline styles. */
function bidder_guide_email(): string
{
    $html = '<ol style="padding-left:18px;margin:6px 0 0">';
    foreach (bidder_guide_steps() as [, $title, $text]) {
        $html .= '<li style="margin-bottom:8px"><strong>' . e($title) . '.</strong> <span style="color:#5f6b64">' . e($text) . '</span></li>';
    }
    return $html . '</ol>';
}

// ── Viewing bookings ──────────────────────────────────────────

const VIEWING_STATUSES = ['requested' => 'Waiting for the office', 'offered' => 'Choose a time', 'confirmed' => 'Confirmed', 'cancelled' => 'Cancelled'];

function viewings_ready(): bool
{
    return has_tables('viewing_bookings');
}

/** What is wrong with a date and time for this kind of viewing, or null. */
function viewing_error(string $kind, string $date, string $time): ?string
{
    $ts = strtotime($date . ' ' . $time);
    if (!preg_match('~^\d{4}-\d{2}-\d{2}$~', $date) || $ts === false) {
        return 'Please choose a date and a time.';
    }
    if ($kind === 'preview') {
        if (!in_array($date, preview_dates(8), true)) {
            return 'Previews are on ' . viewing_day_name() . 's — please choose one of the dates listed.';
        }
        return in_array($time, preview_times(), true) ? null : 'Please choose one of the preview times.';
    }
    if (!in_array($time, collect_times(), true)) {
        return 'Please choose one of the times listed.';
    }
    if ($ts < strtotime('tomorrow')) {
        return 'Please choose a date from tomorrow onwards.';
    }
    if ($ts > strtotime('+30 days')) {
        return 'Please choose a date within the next 30 days.';
    }
    return (int) date('N', $ts) === 7 ? 'We are closed on Sundays — please choose Monday to Saturday.' : null;
}

/**
 * Books a viewing. A preview is confirmed straight away; a collection date waits for the office.
 * Returns the booking id, or an error string.
 */
function viewing_book(array $user, string $kind, ?int $vehicleId, string $date, string $time, bool $mechanic, string $note = ''): int|string
{
    if (!viewings_ready()) {
        return 'Bookings are not switched on yet. Please call us on ' . COMPANY_PHONE_LINES . '.';
    }
    if (($error = viewing_error($kind, $date, $time)) !== null) {
        return $error;
    }
    $pdo = db();
    // One open booking per person per kind and vehicle: a new one replaces it.
    $pdo->prepare("UPDATE viewing_bookings SET status = 'cancelled' WHERE user_id = ? AND kind = ? AND COALESCE(vehicle_id, 0) = ? AND status IN ('requested','offered','confirmed') AND visit_date >= CURDATE()")
        ->execute([(int) $user['id'], $kind, (int) $vehicleId]);
    $status = $kind === 'preview' ? 'confirmed' : 'requested';
    $pdo->prepare('INSERT INTO viewing_bookings (user_id, vehicle_id, kind, visit_date, visit_time, mechanic, note, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([(int) $user['id'], $vehicleId ?: null, $kind, $date, $time, $mechanic ? 1 : 0, mb_substr(trim($note), 0, 300) ?: null, $status]);
    $id = (int) $pdo->lastInsertId();
    $booking = viewing_find($id);
    mail_after_response(static function () use ($booking): void {
        if ($booking['kind'] === 'preview') {
            mail_viewing_client($booking);
        }
        mail_viewing_office($booking, $booking['kind'] === 'preview' ? 'preview' : 'requested');
    });
    return $id;
}

/** One booking with the person and the vehicle. */
function viewing_find(int $id): ?array
{
    $stmt = db()->prepare("SELECT b.*, u.first_name, u.last_name, u.email, u.phone, u.bidder_number,
            v.year, v.make, v.model, v.slug, v.stock_code
        FROM viewing_bookings b JOIN users u ON u.id = b.user_id LEFT JOIN vehicles v ON v.id = b.vehicle_id WHERE b.id = ?");
    $stmt->execute([$id]);
    $row = $stmt->fetch() ?: null;
    if ($row) {
        $row['slots'] = json_decode((string) ($row['slots'] ?? ''), true) ?: [];
    }
    return $row;
}

/** @return list<array> a person's bookings, newest first. */
function viewings_for_user(int $userId): array
{
    if (!viewings_ready()) {
        return [];
    }
    $stmt = db()->prepare("SELECT b.id FROM viewing_bookings b WHERE b.user_id = ? AND (b.visit_date >= CURDATE() - INTERVAL 7 DAY OR b.status IN ('requested','offered')) ORDER BY b.visit_date DESC, b.id DESC LIMIT 20");
    $stmt->execute([$userId]);
    return array_values(array_filter(array_map(static fn($id) => viewing_find((int) $id), $stmt->fetchAll(PDO::FETCH_COLUMN))));
}

/** @return list<array> bookings for the office: waiting first, then upcoming by date. */
function viewings_for_office(): array
{
    if (!viewings_ready()) {
        return [];
    }
    $ids = db()->query("SELECT id FROM viewing_bookings WHERE status <> 'cancelled' AND (visit_date >= CURDATE() OR status IN ('requested','offered'))
        ORDER BY status = 'requested' DESC, visit_date ASC, visit_time ASC LIMIT 200")->fetchAll(PDO::FETCH_COLUMN);
    return array_values(array_filter(array_map(static fn($id) => viewing_find((int) $id), $ids)));
}

function viewings_waiting(): int
{
    return viewings_ready() ? (int) db()->query("SELECT COUNT(*) FROM viewing_bookings WHERE status = 'requested'")->fetchColumn() : 0;
}

/**
 * The office answers a collection request: confirms it, offers open slots ([date, time] pairs),
 * or cancels it. The buyer is emailed.
 */
function viewing_answer(int $id, string $status, array $slots = [], string $note = ''): bool
{
    $booking = viewing_find($id);
    if (!$booking || !in_array($status, ['confirmed', 'offered', 'cancelled'], true)) {
        return false;
    }
    db()->prepare('UPDATE viewing_bookings SET status = ?, slots = ?, office_note = ? WHERE id = ?')
        ->execute([$status, $status === 'offered' ? json_encode(array_values($slots)) : null, mb_substr(trim($note), 0, 400) ?: null, $id]);
    $booking = viewing_find($id);
    mail_after_response(static fn() => mail_viewing_client($booking));
    return true;
}

/** The buyer accepts one of the slots the office offered. */
function viewing_accept_slot(int $userId, int $id, int $index): bool
{
    $booking = viewing_find($id);
    if (!$booking || (int) $booking['user_id'] !== $userId || $booking['status'] !== 'offered' || !isset($booking['slots'][$index])) {
        return false;
    }
    [$date, $time] = $booking['slots'][$index];
    db()->prepare("UPDATE viewing_bookings SET status = 'confirmed', visit_date = ?, visit_time = ?, slots = NULL WHERE id = ?")
        ->execute([$date, $time, $id]);
    $booking = viewing_find($id);
    mail_after_response(static function () use ($booking): void {
        mail_viewing_client($booking);
        mail_viewing_office($booking, 'accepted');
    });
    return true;
}

/** "2019 Toyota Hilux" or "Viewing-day preview". */
function viewing_subject(array $b): string
{
    return !empty($b['make']) ? vehicle_title($b) : ($b['kind'] === 'preview' ? 'Vehicles on auction' : 'Your vehicle');
}

/** The office's one-tap WhatsApp to the buyer about their booking. */
function viewing_whatsapp(array $b): string
{
    $when = viewing_label((string) $b['visit_date'], (string) $b['visit_time']);
    $where = COMPANY_ADDRESS;
    $text = match ($b['status']) {
        'confirmed' => "your {$b['kind']} booking is confirmed for {$when} at {$where}. Please bring your ID and bidder number"
            . ((int) $b['mechanic'] ? ' — your mechanic is welcome.' : '. You are welcome to bring a trusted mechanic.'),
        'offered'   => 'the time you asked for is taken — please choose one of the open slots in My account → Viewings: ' . absolute_url('account.php') . '?tab=viewings',
        default     => "we have your request for {$when} and will confirm it shortly.",
    };
    return wa_link_to((string) $b['phone'], 'Hi ' . $b['first_name'] . ', this is ' . SITE_NAME . ' — ' . $text);
}

// ── Registration: why it matters, the invoice, the refund ─────

/** The bidder's open registration invoice (draft or sent), or null. */
function registration_invoice_open(int $userId): ?array
{
    if (!has_tables('invoices')) {
        return null;
    }
    $stmt = db()->prepare("SELECT * FROM invoices WHERE user_id = ? AND kind = 'deposit' AND status IN ('draft','sent') ORDER BY id DESC LIMIT 1");
    $stmt->execute([$userId]);
    return $stmt->fetch() ?: null;
}

/** Why registration matters, in three lines. */
function registration_reasons(): array
{
    return [
        'Only bids from registered bidders count. When a lot closes, bids from unregistered bidders fall away and the vehicle goes to the highest registered bidder.',
        'It is not a fee: the deposit goes towards your purchase when you win.',
        'Not buying? It is refunded in full within ' . auction_term_int('deposit_refund_days') . ' working days — request it here in your account.',
    ];
}

/**
 * The registration box on the account page: why it matters and the next step — ask for the invoice,
 * open it, or (once paid) request the refund.
 */
function registration_box_html(array $user, bool $verified): string
{
    $uid = (int) $user['id'];
    if ($verified) {
        return '<p class="mb-0"><i class="fa-solid fa-circle-check" style="color:var(--brand)"></i> <strong>Registration paid</strong>'
            . (!empty($user['deposit_paid_at']) ? ' on ' . e(format_datetime((string) $user['deposit_paid_at'], 'j M Y')) : '')
            . ' — your bids count, and the deposit goes towards your purchase.</p>'
            . '<p class="help mb-0">Not buying any more? <a href="' . e(url('account.php', ['tab' => 'refunds', 'refund' => 'deposit'])) . '">Request your deposit refund</a>'
            . ' — paid within ' . auction_term_int('deposit_refund_days') . ' working days, once you have no open bids or unpaid wins.</p>';
    }
    $html = '<ul class="reg-why">';
    foreach (registration_reasons() as $line) {
        $html .= '<li>' . e($line) . '</li>';
    }
    $html .= '</ul>';
    $invoice = registration_invoice_open($uid);
    if ($invoice && $invoice['status'] === 'sent') {
        return $html . '<div class="row" style="gap:.5rem;flex-wrap:wrap"><a class="btn btn-brand" href="' . e(invoice_link($invoice)) . '"><i class="fa-solid fa-file-invoice"></i> Open my registration invoice ('
            . e(format_rand((float) $invoice['total_price'])) . ')</a>'
            . '<a class="btn btn-outline" href="' . e(url('account.php', ['tab' => 'payments'])) . '"><i class="fa-solid fa-upload"></i> Upload proof of payment</a></div>'
            . '<p class="help mb-0">Pay only into the bank account on the invoice. Your bidder number is issued the day it reflects.</p>';
    }
    if ($invoice) {
        $wa = whatsapp_url('Hi ' . SITE_NAME . ', I asked for my registration invoice on ' . format_datetime((string) $invoice['created_at'], 'j M')
            . '. Name: ' . trim($user['first_name'] . ' ' . $user['last_name']) . ', email: ' . $user['email'] . '.');
        return $html . '<p class="mb-0"><i class="fa-solid fa-clock"></i> <strong>Invoice requested</strong> on ' . e(format_datetime((string) $invoice['created_at'], 'j M, H:i'))
            . '. Our team checks it and emails it with our banking details, normally within one working day.</p>'
            . '<p class="help mb-0">Waiting longer? <a href="' . e($wa) . '" target="_blank" rel="noopener"><i class="fa-brands fa-whatsapp"></i> Follow up on WhatsApp</a></p>';
    }
    return $html . '<form method="post" action="' . e(url('account.php')) . '" class="reg-ask">' . csrf_field()
        . '<input type="hidden" name="action" value="reg_invoice"><strong>Send me my registration invoice:</strong>'
        . '<div class="row" style="gap:.5rem;flex-wrap:wrap">'
        . '<button class="btn btn-brand" name="size" value="light" type="submit"><i class="fa-solid fa-car-side"></i> Cars &amp; bakkies — ' . e(format_rand(registration_deposit('car'))) . '</button>'
        . '<button class="btn btn-outline" name="size" value="heavy" type="submit"><i class="fa-solid fa-truck"></i> Trucks, trailers &amp; plant — ' . e(format_rand(registration_deposit('truck'))) . '</button>'
        . '</div></form>';
}

/** What the bidder paid as registration deposit (from their paid deposit invoice), or the standard figure. */
function registration_paid_amount(array $user): float
{
    if (has_tables('invoices')) {
        $stmt = db()->prepare("SELECT total_price FROM invoices WHERE user_id = ? AND kind = 'deposit' AND status IN ('paid','deposit_paid') ORDER BY id DESC LIMIT 1");
        $stmt->execute([(int) $user['id']]);
        if (($amount = (float) $stmt->fetchColumn()) > 0) {
            return $amount;
        }
    }
    return registration_deposit('car');
}

// ── Which bank are you with? (registration, in-house finance and Pre-Auction forms) ──

const BANK_OPTIONS = ['ABSA', 'African Bank', 'Bank Zero', 'Capitec', 'Discovery Bank', 'FNB', 'Investec', 'Nedbank', 'Standard Bank', 'TymeBank', 'Other bank', 'Bank outside South Africa (SADC)'];

/** The bank they chose, or '' when it is not one of the options. */
function bank_choice(string $value): string
{
    if (!in_array($value, BANK_OPTIONS, true)) {
        return '';
    }
    // "Other bank" / a bank outside SA: keep the name they typed, e.g. "Bank outside South Africa (SADC): CBZ Bank, Zimbabwe".
    $name = mb_substr(trim(input('bank_other')), 0, 80);
    return in_array($value, ['Other bank', 'Bank outside South Africa (SADC)'], true) && $name !== '' ? $value . ': ' . $name : $value;
}

/** The required "Which bank are you with?" field. */
function bank_field_html(string $selected = '', string $error = ''): string
{
    $html = '<div class="field' . ($error !== '' ? ' field-error' : '') . '"><label for="bank">Which bank are you with?</label>'
        . '<select class="select" id="bank" name="bank" required><option value="">Choose your bank</option>';
    foreach (BANK_OPTIONS as $bank) {
        $html .= '<option' . ($selected === $bank ? ' selected' : '') . '>' . e($bank) . '</option>';
    }
    $other = in_array($selected, ['Other bank', 'Bank outside South Africa (SADC)'], true);
    return $html . '</select>' . ($error !== '' ? '<span class="error-text">' . e($error) . '</span>' : '')
        . '<input class="input mt-1 bank-other" name="bank_other" maxlength="80" value="' . e(input('bank_other')) . '" placeholder="Your bank\'s name (and country)"' . ($other ? '' : ' style="display:none"') . '>'
        . '<span class="help bank-sadc"' . ($selected === 'Bank outside South Africa (SADC)' ? '' : ' style="display:none"') . '>No problem — pay by EFT from your own bank into the account on your official invoice, using its reference. We do not accept cash. '
        . 'An international transfer can take a few days to reflect, so send us your proof of payment.</span>'
        . '<span class="help">So we can match your payment the same day. Payment is by EFT only (no cash), into the account on your official invoice.</span>'
        . '<script>(function(){var s=document.currentScript.parentNode,b=s.querySelector("[name=bank]"),o=s.querySelector(".bank-other"),n=s.querySelector(".bank-sadc");'
        . 'b.addEventListener("change",function(){var v=b.value;o.style.display=(v==="Other bank"||v==="Bank outside South Africa (SADC)")?"":"none";n.style.display=v==="Bank outside South Africa (SADC)"?"":"none";});})();</script></div>';
}
