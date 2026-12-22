<?php
/**
 * Following up an unpaid invoice — Cash Deal commitments and in-house finance deposits.
 *
 * The office sends a friendly reminder (email, or WhatsApp) that puts the benefits back in front of
 * the client and gives them two easy answers on their page:
 *   - "I need more time": they ask for 1–3 more days and say why; the office is told and gives the
 *     time with one press (the invoice's due date moves, the client is emailed the new date).
 *   - "Cancel": the invoice is cancelled, the request closes, nothing is owed, and they are pointed
 *     to registering and bidding (Wednesday previews) instead.
 * The office can also give more time on its own, from the card.
 */
declare(strict_types=1);

/** Moves an unpaid invoice's due date on by $days (from now, or from its due date if that is later). */
function invoice_extend(int $invoiceId, int $days): ?string
{
    $invoice = $invoiceId ? find_invoice($invoiceId) : null;
    if (!$invoice || !in_array($invoice['status'], ['draft', 'sent', 'expired'], true)) {
        return null;
    }
    $from = max(time(), strtotime((string) ($invoice['expires_at'] ?? 'now')) ?: time());
    $until = date('Y-m-d 23:59:59', $from + max(1, min(14, $days)) * 86400);
    db()->prepare("UPDATE invoices SET expires_at = ?, status = IF(status = 'expired', 'sent', status) WHERE id = ?")->execute([$until, $invoiceId]);
    return $until;
}

function invoice_due_label(?string $at): string
{
    return $at ? date('l j F Y', strtotime($at)) : 'soon';
}

/** The kind of follow-up an application is: 'buynow' or 'finance', with what the pages and emails need. */
function followup_context(array $app): array
{
    if (isset($app['details']['bn'])) {
        $bn = $app['details']['bn'];
        $f = buynow_figures($bn);
        $invoice = !empty($bn['invoice_id']) ? find_invoice((int) $bn['invoice_id']) : null;
        return [
            'kind' => 'buynow', 'dept' => 'pre_auction', 'vehicle' => (string) $bn['vehicle'], 'invoice' => $invoice,
            'amount' => $f['commitment'], 'what' => 'Cash Deal commitment', 'link' => buynow_link($app),
            'benefits' => [
                'You get the vehicle at its <strong>opening-bid price of ' . format_rand($f['price']) . '</strong> — no bidding war.',
                'Once your commitment is paid, it comes <strong>off the auction</strong>: nobody can outbid you.',
                'Your commitment is <strong>part of the price</strong>, not an extra cost.',
                'A private <strong>inspection and test drive</strong> at our head office, with your mechanic.',
                '<strong>Not forced to buy</strong>: not for you after the test drive? Ask for your commitment back' . ($f['fee'] > 0 ? ' (less ' . format_rand($f['fee']) . ')' : '') . '.',
            ],
        ];
    }
    $d = $app['details'];
    $q = $d['quote'] ?? [];
    $choice = $d['choice'] ?? [];
    $invoice = !empty($d['invoice_id']) ? find_invoice((int) $d['invoice_id']) : null;
    return [
        'kind' => 'finance', 'dept' => 'finance', 'vehicle' => (string) ($q['vehicle'] ?? 'your vehicle'), 'invoice' => $invoice,
        'amount' => (float) ($q['deposit'] ?? 0), 'what' => 'start-up deposit', 'link' => !empty($q['token']) ? finance_inhouse_link($q) : absolute_url('in-house-finance.php'),
        'benefits' => [
            '<strong>No credit check</strong> — in-house finance straight from us.',
            !empty($choice['months']) ? 'Your plan: <strong>' . (int) $choice['months'] . ' months at R' . number_format((float) ($choice['monthly'] ?? 0), 2, '.', ' ') . ' a month</strong>.' : 'A monthly payment that suits you.',
            'Your deposit is <strong>part of the price</strong>, not an extra cost.',
            'Once it reflects, your <strong>approval letter</strong> comes and the vehicle is held in your name.',
            'You <strong>view and inspect it</strong> at our head office before you sign.',
        ],
    ];
}

function followup_save(array $app): void
{
    db()->prepare('UPDATE enquiries SET details = ? WHERE id = ?')->execute([json_encode($app['details'], JSON_UNESCAPED_UNICODE), (int) $app['id']]);
}

/** Where the follow-up state lives on an application (bn for Cash Deal, the details root for finance). */
function &followup_state(array &$app): array
{
    if (isset($app['details']['bn'])) {
        $app['details']['bn']['followup'] ??= [];
        return $app['details']['bn']['followup'];
    }
    $app['details']['followup'] ??= [];
    return $app['details']['followup'];
}

/** The Cash Deal request or finance application an invoice belongs to, if any. */
function invoice_owner_app(array $invoice): ?array
{
    $id = (int) $invoice['id'];
    if (!in_array($invoice['kind'], ['pre_auction', 'finance'], true)) {
        return null;
    }
    $type = $invoice['kind'] === 'finance' ? 'finance' : 'offer';
    $find = db()->prepare("SELECT id FROM enquiries WHERE type = ? AND (details LIKE ? OR details LIKE ?) ORDER BY id DESC LIMIT 5");
    $find->execute([$type, '%"invoice_id":' . $id . '%', '%"balance_invoice_id":' . $id . '%']);
    foreach ($find->fetchAll(PDO::FETCH_COLUMN) as $eid) {
        $app = $type === 'finance' ? finance_inhouse_get((int) $eid) : buynow_get((int) $eid);
        $d = $type === 'finance' ? ($app['details'] ?? []) : ($app['details']['bn'] ?? []);
        if ($app && ((int) ($d['invoice_id'] ?? 0) === $id || (int) ($d['balance_invoice_id'] ?? 0) === $id)) {
            return $app;
        }
    }
    return null;
}

/**
 * A gentle reminder, written for THIS invoice: what it is for, their own figures, what happens when it
 * reflects, and an easy way to say they need time or have changed their mind. No deadlines pressed, no
 * "others are interested" — the due date is mentioned once, plainly.
 */
function invoice_reminder(array $invoice): array
{
    $app = invoice_owner_app($invoice);
    $name = (string) ($app['name'] ?? $invoice['buyer_name']);
    $vehicle = trim((string) preg_replace(['~\s+—\s+balance after.*$~u', '~\s*\([^()]*\)$~'], '', (string) $invoice['vehicle_summary'])) ?: 'your vehicle';
    $amount = (float) ($invoice['status'] === 'deposit_paid' ? $invoice['balance'] : $invoice['deposit_amount']);
    $link = invoice_link($invoice);
    $dept = 'payments';
    $rows = ['Invoice' => (string) $invoice['invoice_number'], 'For' => $vehicle];
    $points = [];
    $options = 'Need a little more time, or have a question? Simply reply to this email or WhatsApp us on ' . COMPANY_PHONE . ' — we are happy to help.';
    $button = 'View my invoice';

    if ($invoice['kind'] === 'pre_auction' && str_contains((string) $invoice['vehicle_summary'], 'balance after')) {
        $f = $app ? buynow_figures($app['details']['bn']) : null;
        $dept = 'pre_auction';
        $intro = 'Thank you for choosing to buy the <strong>' . e($vehicle) . '</strong> after your test drive — we are delighted for you.';
        $rows += ['Cash Deal price' => $f ? format_rand($f['price']) : format_rand($amount), 'Commitment already paid' => $f ? '– ' . format_rand($f['commitment']) : '', 'Balance' => format_rand($amount)];
        $points = ['Your balance is the Cash Deal price less the commitment you have already paid — nothing has been added.',
            'Once it reflects, we prepare your paperwork and you collect with your ID and your Buyer\'s Code.'];
        if ($app) {
            $link = buynow_link($app);
            $button = 'My Cash Deal page';
            $options = 'Need a little more time? Simply reply to this email or WhatsApp us on ' . COMPANY_PHONE . ' — we are happy to help.';
        }
    } elseif ($invoice['kind'] === 'pre_auction') {
        $dept = 'pre_auction';
        $price = (float) $invoice['total_price'];
        $pct = $price > 0 ? (int) round($amount / $price * 100) : 0;
        $view = $app['details']['viewing'] ?? [];
        $fee = $app ? buynow_figures($app['details']['bn'])['fee'] : 0.0;
        $intro = 'Your Cash Deal commitment reserves the <strong>' . e($vehicle) . '</strong> for you at its opening-bid price.';
        $rows += ['Cash Deal price' => format_rand($price), 'Your commitment' => ($pct ? $pct . '% — ' : '') . format_rand($amount), 'Balance after your test drive' => format_rand((float) $invoice['balance'])];
        $points = ['Your commitment is part of the price, not an extra cost.',
            'Once it reflects, we take the vehicle off the auction, hold it in your name and send your Buyer\'s Code'
                . (appt_confirmed($view ?? []) ? ' for your test drive on ' . finance_viewing_label((string) $view['date'], (string) $view['time']) : '; we then confirm your test drive date and time with you before you come') . '.',
            'You inspect and test drive it first — and if it is not for you, you can ask for your commitment back' . ($fee > 0 ? ' (less ' . format_rand($fee) . ')' : '') . '.'];
        if ($app) {
            $link = buynow_link($app) . '#invoice-help';
            $button = 'My Cash Deal page';
            $options = 'Need a few more days, or changed your mind? You can tell us on your Cash Deal page — if you cancel, nothing is owed. Or simply reply to this email.';
        }
    } elseif ($invoice['kind'] === 'finance') {
        $dept = 'finance';
        $q = $app['details']['quote'] ?? [];
        $choice = $app['details']['choice'] ?? [];
        $intro = 'Your start-up deposit opens your in-house finance on the <strong>' . e($vehicle) . '</strong>.';
        $rows += ['Start-up deposit' => format_rand($amount), 'Your plan' => !empty($choice['months']) ? (int) $choice['months'] . ' months at R' . number_format((float) $choice['monthly'], 2, '.', ' ') . ' a month' : '',
            'Amount financed' => !empty($q['financed']) ? format_rand((float) $q['financed']) : format_rand((float) $invoice['balance'])];
        $points = ['Your deposit is part of the price, not an extra cost — and there is no credit check.',
            'Once it reflects, your approval letter comes to you, the vehicle is held in your name, and you book your viewing at our head office.'];
        if ($app && !empty($q['token'])) {
            $link = finance_inhouse_link($q) . '#invoice-help';
            $button = 'My finance page';
            $options = 'Need a few more days, or changed your mind? You can tell us on your finance page — if you cancel, nothing is owed. Or simply reply to this email.';
        }
    } elseif ($invoice['kind'] === 'deposit') {
        $dept = 'auction';
        $user = !empty($invoice['user_id']) ? db()->query('SELECT * FROM users WHERE id = ' . (int) $invoice['user_id'])->fetch() : null;
        $lots = [];
        if ($user) {
            $stmt = db()->prepare("SELECT DISTINCT v.* FROM bids b JOIN vehicles v ON v.id = b.vehicle_id WHERE b.user_id = ? AND v.status = 'active' AND v.auction_ends_at > NOW() LIMIT 5");
            $stmt->execute([(int) $user['id']]);
            $lots = $stmt->fetchAll();
        }
        $vehicle = 'Bidder registration';
        $rows = ['Invoice' => (string) $invoice['invoice_number'], 'Bidder number' => (string) ($user['bidder_number'] ?? ''), 'Registration deposit' => format_rand($amount)];
        $intro = 'Thank you for registering to bid with ' . e(SITE_NAME) . '. Your refundable registration deposit activates your bidder number.';
        $points = ['It goes towards your purchase, and it is refunded if you do not buy.',
            $lots ? 'Once it reflects, your bids count — including your bids on: ' . implode(', ', array_map(static fn($v) => vehicle_title($v), $lots)) . '.' : 'Once it reflects, your bids count and you can bid on any open lot.',
            'Previews are every ' . viewing_day_name() . ' at our auction warehouse — you are welcome to bring a trusted mechanic.'];
        $options = 'Decided not to bid after all, or have a question? Simply reply to this email — no problem at all.';
    } else {   // purchase: won at auction
        $dept = 'auction';
        $intro = 'Congratulations again on winning the <strong>' . e($vehicle) . '</strong> at our auction.';
        $rows += ['Total' => format_rand((float) $invoice['total_price']), 'Amount to pay' => format_rand($amount)];
        $points = ['Once it reflects, choose your collection date in My account — you are welcome to bring a trusted mechanic.',
            'Bring your ID when you collect. Payment terms are as set out in our auction terms (' . payment_window_label() . ' from the close).'];
    }

    $rows['Valid until'] = !empty($invoice['expires_at']) ? date('j F Y', strtotime((string) $invoice['expires_at'])) : '';
    return ['name' => $name, 'email' => (string) ($app['email'] ?? $invoice['buyer_email']), 'phone' => (string) ($app['phone'] ?? $invoice['buyer_phone']),
        'vehicle' => $vehicle, 'amount' => $amount, 'intro' => $intro, 'rows' => array_filter($rows, static fn($v) => $v !== ''), 'points' => $points,
        'options' => $options, 'link' => $link, 'button' => $button, 'dept' => $dept, 'kind' => INVOICE_KINDS[$invoice['kind']] ?? 'invoice'];
}

function mail_invoice_reminder(array $invoice): bool
{
    $r = invoice_reminder($invoice);
    if (!filter_var($r['email'], FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    $points = '';
    foreach ($r['points'] as $p) {
        $points .= '<li style="margin-bottom:5px">' . e($p) . '</li>';
    }
    $body = '<p>' . mail_finance_greeting($r['name']) . '</p>'
        . '<p>We hope you are well. This is just a friendly note about your invoice — no pressure at all. ' . $r['intro'] . '</p>'
        . mail_rows($r['rows'])
        . '<p style="margin:16px 0 6px"><strong>What happens next</strong></p><ul style="padding-left:18px;margin-top:0">' . $points . '</ul>'
        . '<p>' . e($r['options']) . '</p>'
        . '<p style="font-size:13px;color:#5f6b64">Please pay only into the account on your official invoice. Our banking details never change by email, SMS or WhatsApp.</p>';
    return mail_send($r['email'], $r['name'], 'A friendly note about your invoice ' . $invoice['invoice_number'] . ' — ' . $r['vehicle'],
        mail_template('A friendly note about your invoice', $body, $r['button'], $r['link'], $r['dept']),
        ['kind' => $r['dept'] === 'finance' ? 'finance' : ($r['dept'] === 'pre_auction' ? 'pre_auction' : 'invoice')]);
}

function invoice_reminder_whatsapp(array $invoice): string
{
    $r = invoice_reminder($invoice);
    $first = trim(explode(' ', trim($r['name']))[0] ?? '') ?: 'there';
    $rows = [];
    foreach ($r['rows'] as $k => $v) {
        $rows[] = $k . ': ' . $v;
    }
    $text = 'Hi ' . $first . ', hope you are well. A friendly note from ' . SITE_NAME . ' about your invoice — no pressure at all. ' . strip_tags($r['intro']) . "\n\n"
        . implode("\n", $rows) . "\n\n" . implode("\n", array_map(static fn($p) => '• ' . $p, $r['points'])) . "\n\n" . $r['options'] . "\n" . $r['link'];
    return wa_link_to($r['phone'], $text);
}

/** Kept for the Finance & Cash Deal cards: the reminder for the application's open invoice. */
function mail_invoice_followup(array $app): bool
{
    $invoice = followup_context($app)['invoice'];
    return $invoice ? mail_invoice_reminder($invoice) : false;
}

function followup_whatsapp(array $app): string
{
    $invoice = followup_context($app)['invoice'];
    return $invoice ? invoice_reminder_whatsapp($invoice) : '';
}

/** Client: asks for more time. The office is told and gives it with one press. */
function followup_ask_time(array $app, int $days, string $reason): void
{
    $state = &followup_state($app);
    $state['ask'] = ['days' => max(1, min(3, $days)), 'reason' => mb_substr(trim($reason), 0, 300), 'at' => date('Y-m-d H:i:s')];
    followup_save($app);
    $c = followup_context($app);
    $what = 'asked for ' . $state['ask']['days'] . ' more day' . ($state['ask']['days'] === 1 ? '' : 's') . ' to pay the ' . $c['what'] . ' invoice'
        . ($state['ask']['reason'] !== '' ? ' ("' . $state['ask']['reason'] . '")' : '') . '. Give the time on their card (one press), or call them.';
    mail_after_response(static function () use ($app, $c, $what): void {
        if ($c['kind'] === 'buynow') {
            mail_buynow_office($app, 'Cash Deal: client asks for more time', $what);
        } else {
            followup_office_mail($app, 'Finance: client asks for more time', $what);
        }
    });
}

/** Office: gives more time. The invoice's due date moves on and the client is emailed the new date. */
function followup_give_time(array $app, int $days): ?string
{
    $c = followup_context($app);
    if (!$c['invoice'] || !($until = invoice_extend((int) $c['invoice']['id'], $days))) {
        return null;
    }
    $state = &followup_state($app);
    $state['given'] = ['days' => $days, 'until' => $until, 'at' => date('Y-m-d H:i:s')];
    unset($state['ask']);
    if ($c['kind'] === 'buynow') {
        unset($app['details']['bn']['expired_at']);
    }
    followup_save($app);
    $body = '<p>' . mail_finance_greeting((string) $app['name']) . '</p>'
        . '<p>No problem — we have given you more time to pay your ' . e($c['what']) . ' for the <strong>' . e($c['vehicle']) . '</strong>.</p>'
        . mail_rows(['Invoice' => (string) $c['invoice']['invoice_number'], 'Amount' => format_rand($c['amount']), 'New date to pay by' => invoice_due_label($until)])
        . '<p>Pay only into the account on your official invoice, then upload your proof of payment on your page.</p>';
    $GLOBALS['followup_time_mailed'] = mail_send((string) $app['email'], (string) $app['name'], 'More time to pay — ' . $c['vehicle'],
        mail_template('We have given you more time', $body, 'My page', $c['link'], $c['dept']), ['kind' => $c['dept'] === 'finance' ? 'finance' : 'pre_auction']);
    return $until;
}

/** Client: cancels. The invoice is cancelled, the request closes, nothing is owed. */
function followup_cancel(array $app, string $reason): void
{
    $c = followup_context($app);
    if ($c['invoice'] && in_array($c['invoice']['status'], ['draft', 'sent', 'expired'], true)) {
        set_invoice_status((int) $c['invoice']['id'], 'cancelled');
    }
    $state = &followup_state($app);
    $state['cancelled'] = ['reason' => mb_substr(trim($reason), 0, 300), 'at' => date('Y-m-d H:i:s')];
    if ($c['kind'] === 'buynow') {
        followup_save($app);
        buynow_not_ready(buynow_get((int) $app['id']), 'cancelled the commitment invoice' . ($state['cancelled']['reason'] !== '' ? ': ' . $state['cancelled']['reason'] : ''));
        return;
    }
    $app['details']['cancelled_at'] = date('Y-m-d H:i:s');
    followup_save($app);
    db()->prepare("UPDATE enquiries SET status = 'closed' WHERE id = ?")->execute([(int) $app['id']]);
    $what = 'cancelled the deposit invoice' . ($state['cancelled']['reason'] !== '' ? ' ("' . $state['cancelled']['reason'] . '")' : '') . '. The application is closed; the vehicle stays on sale.';
    mail_after_response(static fn() => followup_office_mail($app, 'Finance: client cancelled', $what));
}

function followup_office_mail(array $app, string $subject, string $what): void
{
    $c = followup_context($app);
    $body = '<p><strong>' . e((string) $app['name']) . '</strong> ' . e($what) . '</p>'
        . mail_rows(['Vehicle' => $c['vehicle'], 'Amount' => format_rand($c['amount']), 'Phone' => (string) $app['phone'], 'Email' => (string) $app['email']]);
    mail_send((string) (mail_config()['finance'] ?: mail_config()['admin']), SITE_NAME . ' finance', $subject . ': ' . $app['name'],
        mail_template($subject, $body, 'Open Finance', absolute_url('admin/finance.php') . '#applications'),
        ['kind' => 'enquiry', 'reply_to' => (string) $app['email']]);
}

/** The client's box on their page, under the invoice: pay, more time, or cancel. */
function followup_client_box(array $app, string $actionUrl, string $tokenField): string
{
    $c = followup_context($app);
    $state = isset($app['details']['bn']) ? ($app['details']['bn']['followup'] ?? []) : ($app['details']['followup'] ?? []);
    $due = $c['invoice']['expires_at'] ?? null;
    $out = '<div class="fu-box" id="invoice-help"><h3><i class="fa-solid fa-hourglass-half"></i> Need more time, or changed your mind?</h3>'
        . '<p class="help">No pressure — just let us know. Your invoice ' . e((string) ($c['invoice']['invoice_number'] ?? '')) . ' of <strong>' . e(format_rand($c['amount'])) . '</strong> is valid until <strong>'
        . e(invoice_due_label($due)) . '</strong>.</p>';
    if (!empty($state['ask'])) {
        $out .= '<p class="bn-done"><i class="fa-solid fa-circle-check"></i> You asked for ' . (int) $state['ask']['days'] . ' more day' . ((int) $state['ask']['days'] === 1 ? '' : 's')
            . ' — we will let you know shortly.</p>';
    } elseif (!empty($state['given'])) {
        $out .= '<p class="bn-done"><i class="fa-solid fa-circle-check"></i> We gave you more time: please pay by ' . e(invoice_due_label($state['given']['until'])) . '.</p>';
    }
    $csrf = csrf_field() . $tokenField;
    $out .= '<div class="fu-grid">'
        . '<form method="post" action="' . e($actionUrl) . '#invoice-help" class="fu-card">' . $csrf . '<input type="hidden" name="action" value="more_time">'
        . '<strong>I need a few more days</strong><span class="help">We do our best to hold it for you.</span>'
        . '<select class="select" name="days"><option value="1">1 more day</option><option value="2" selected>2 more days</option><option value="3">3 more days</option></select>'
        . '<input class="input" name="reason" maxlength="300" placeholder="Why? (optional — e.g. waiting for my salary)">'
        . '<button class="btn btn-brand btn-sm" type="submit">Ask for more time</button></form>'
        . '<form method="post" action="' . e($actionUrl) . '" class="fu-card">' . $csrf . '<input type="hidden" name="action" value="cancel_invoice">'
        . '<strong>Cancel</strong><span class="help">Nothing is owed. The vehicle goes back on sale — you can still bid on it at auction.</span>'
        . '<input class="input" name="reason" maxlength="300" placeholder="Anything we should know? (optional)">'
        . '<button class="btn btn-outline btn-sm" type="submit" data-confirm="Cancel your ' . e($c['what']) . ' invoice? Nothing is owed, and the vehicle goes back on sale.">Cancel my invoice</button></form>'
        . '</div></div>';
    return $out;
}

/** The office's follow-up controls on a card with an unpaid invoice: due date, the client's ask, remind, give time. */
function followup_admin_html(array $app, string $hidden): string
{
    $c = followup_context($app);
    if (!$c['invoice'] || !in_array($c['invoice']['status'], ['sent', 'expired'], true)) {
        return '';
    }
    $state = isset($app['details']['bn']) ? ($app['details']['bn']['followup'] ?? []) : ($app['details']['followup'] ?? []);
    $due = $c['invoice']['expires_at'] ?? null;
    $last = !empty($state['reminded']) ? end($state['reminded']) : null;
    $out = '<div class="fu-admin"><span class="help" style="display:block;white-space:normal">Due ' . e(invoice_due_label($due))
        . ($last ? ' · reminded ' . e(format_datetime($last['at'], 'j M H:i')) . ' by ' . e($last['via']) : '') . '</span>';
    if (!empty($state['ask'])) {
        $out .= '<span class="badge" style="background:#fff3cd;color:#7a5a00;white-space:normal"><i class="fa-solid fa-hourglass-half"></i> Asked for ' . (int) $state['ask']['days']
            . ' more day' . ((int) $state['ask']['days'] === 1 ? '' : 's') . ($state['ask']['reason'] !== '' ? ': ' . e($state['ask']['reason']) : '') . '</span>';
    }
    $ask = (int) ($state['ask']['days'] ?? 2);
    $out .= '<div class="row" style="gap:.3rem;flex-wrap:wrap;margin-top:.3rem">'
        . '<form method="post" style="display:inline">' . $hidden . '<button class="btn btn-outline btn-sm" name="action" value="fu_email" title="Email a gentle reminder tailored to this invoice, with the options to ask for more time or cancel"><i class="fa-solid fa-envelope"></i> Remind</button></form>'
        . '<form method="post" target="_blank" style="display:inline">' . $hidden . '<button class="btn btn-sm" style="background:#25d366;color:#fff;border-color:#25d366" name="action" value="fu_wa"><i class="fa-brands fa-whatsapp"></i> Remind</button></form>'
        . '<form method="post" class="row" style="gap:.3rem;display:inline-flex">' . $hidden . '<select class="select" name="days" style="max-width:7.5rem">';
    foreach ([1, 2, 3, 7] as $d) {
        $out .= '<option value="' . $d . '"' . ($d === $ask ? ' selected' : '') . '>+' . $d . ' day' . ($d === 1 ? '' : 's') . '</option>';
    }
    return $out . '</select><button class="btn btn-' . (!empty($state['ask']) ? 'brand' : 'outline') . ' btn-sm" name="action" value="fu_time">Give more time</button></form></div></div>';
}

/** Tells the client their invoice was cancelled, and why. Sent only when the office typed a reason. */
function mail_invoice_cancelled(array $invoice, string $reason): bool
{
    $email = (string) ($invoice['buyer_email'] ?? '');
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || trim($reason) === '') {
        return false;
    }
    $name = (string) ($invoice['buyer_name'] ?? '');
    $what = trim((string) ($invoice['vehicle_summary'] ?? '')) ?: (INVOICE_KINDS[$invoice['kind']] ?? 'your invoice');
    $dept = ['finance' => 'finance', 'pre_auction' => 'pre_auction', 'purchase' => 'auction'][$invoice['kind']] ?? '';
    $body = '<p>' . mail_finance_greeting($name) . '</p>'
        . '<p>We are sorry to let you know that invoice <strong>' . e((string) $invoice['invoice_number']) . '</strong> for ' . e($what) . ' has been cancelled.</p>'
        . mail_rows(['Invoice' => (string) $invoice['invoice_number'], 'For' => $what, 'Reason' => trim($reason)])
        . '<p><strong>Please do not pay this invoice.</strong> If you have already paid anything on it, reply to this email with your proof of payment and we will arrange your refund.</p>'
        . '<p>If you would still like to buy, reply to this email or call us on ' . e(COMPANY_PHONE_LINES) . ' and we will help you with another option.</p>';
    return mail_send($email, $name, 'Your invoice ' . $invoice['invoice_number'] . ' has been cancelled',
        mail_template('Your invoice has been cancelled', $body, '', '', $dept),
        ['kind' => $dept === 'finance' ? 'finance' : ($dept === 'pre_auction' ? 'pre_auction' : 'invoice')]);
}

/** Tells a client (who has no account) that the slip they uploaded on their invoice was not accepted, and why. */
function mail_invoice_slip_declined(array $invoice, string $reason): bool
{
    $email = (string) ($invoice['buyer_email'] ?? '');
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    $name = (string) ($invoice['buyer_name'] ?? '');
    $dept = ['finance' => 'finance', 'pre_auction' => 'pre_auction', 'purchase' => 'auction'][$invoice['kind']] ?? '';
    $body = '<p>' . mail_finance_greeting($name) . '</p>'
        . '<p>Thank you for sending your proof of payment for invoice <strong>' . e((string) $invoice['invoice_number']) . '</strong>. '
        . 'Unfortunately our accounts team could not accept it.</p>'
        . mail_rows(['Invoice' => (string) $invoice['invoice_number'], 'Reason' => trim($reason)])
        . '<p>Please upload the correct proof of payment on your invoice, or reply to this email if you need help.</p>'
        . '<p style="font-size:13px;color:#5f6b64">Please pay only into the account on your official invoice. Our banking details never change by email, SMS or WhatsApp.</p>';
    return mail_send($email, $name, 'Your proof of payment for invoice ' . $invoice['invoice_number'],
        mail_template('We could not accept your proof of payment', $body, 'Open your invoice', invoice_link($invoice), $dept),
        ['kind' => $dept === 'finance' ? 'finance' : ($dept === 'pre_auction' ? 'pre_auction' : 'invoice')]);
}
