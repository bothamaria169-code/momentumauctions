<?php
/**
 * Email — SMTP sending through PHPMailer, with the branded template and every message
 * the site sends out.
 *
 * Settings come from Admin → Email first, then from .env (MAIL_HOST, MAIL_USERNAME,
 * MAIL_PASSWORD …). Until a mail host is set, nothing is sent: messages are written to
 * the email log as "skipped", so you can see what would have gone out.
 *
 * Every send is recorded in the email_log table.
 */
declare(strict_types=1);

use PHPMailer\PHPMailer\PHPMailer;

/** PHPMailer is only parsed when something is actually sent. */
function mail_library(): void
{
    static $loaded = false;
    if (!$loaded) {
        require_once __DIR__ . '/phpmailer/Exception.php';
        require_once __DIR__ . '/phpmailer/PHPMailer.php';
        require_once __DIR__ . '/phpmailer/SMTP.php';
        $loaded = true;
    }
}

/** @return array<string, string|int|bool> */
function mail_config(): array
{
    return [
        'enabled'    => setting('mail_enabled', MAIL_ENABLED ? '1' : '0') === '1',
        'host'       => setting('mail_host', MAIL_HOST),
        'port'       => (int) setting('mail_port', (string) MAIL_PORT),
        'encryption' => setting('mail_encryption', MAIL_ENCRYPTION ?: 'ssl'),
        'username'   => setting('mail_username', MAIL_USERNAME),
        'password'   => setting('mail_password', MAIL_PASSWORD),
        'from_email' => setting('mail_from_email', MAIL_FROM_EMAIL ?: company_email()),
        'from_name'  => setting('mail_from_name', MAIL_FROM_NAME ?: SITE_NAME),
        'admin'      => setting('mail_admin', MAIL_ADMIN ?: company_email()),
        'finance'    => setting('mail_finance', MAIL_FINANCE ?: COMPANY_EMAIL_FINANCE),
    ];
}

/** Can we actually send? */
function mail_ready(): bool
{
    $config = mail_config();
    return $config['enabled']
        && trim((string) $config['host']) !== ''
        && trim((string) $config['username']) !== ''
        && filter_var($config['from_email'], FILTER_VALIDATE_EMAIL) !== false;
}

/** Is a particular notification switched on? They default to on. */
function mail_notify(string $kind): bool
{
    return setting('mail_notify_' . $kind, '1') === '1';
}

/**
 * Each department writes to customers on its own letterhead: the label and colour under
 * the logo, the sign-off, the address replies go to, and the key terms that apply to
 * what the email is about. An email with no department gets the plain company letterhead.
 *
 * The terms are a summary of what the site already says on the terms page and on the
 * department's own page, with a link to the full text; they are not new terms.
 */
const MAIL_DEPARTMENTS = [
    'auction' => [
        'label'  => 'Auctions',
        'accent' => '#f2b705',
        'team'   => 'Auctions team',
        'about'  => 'your bidding and purchases on our auctions',
        'terms_link' => 'terms.php#bidding',
        'terms'  => [
            'A bid is a binding offer to buy the lot at that amount and cannot be withdrawn.',
            'A bid in the last two minutes extends the lot by two minutes. Our system clock is the official record of bid times.',
            'Lots may carry a confidential reserve. A lot that closes below reserve may be offered to the highest bidder, subject to the seller\'s approval.',
            'Vehicles are sold as they stand (voetstoots). Please inspect and confirm every detail in a listing before you bid.',
            'A lot is released once payment has been received and cleared, and must be collected within the period agreed with us.',
        ],
    ],
    'pre_auction' => [
        'label'  => 'Cash Deal Sales',
        'accent' => '#5aa9e6',
        'team'   => 'Cash Deal Sales team',
        'about'  => 'your Cash Deal purchase',
        'terms_link' => 'terms.php#pre-auction',
        'terms'  => [
            'A Cash Deal sale is concluded only once our sales team confirms it in writing.',
            'Until your reservation amount reflects, the lot stays on auction and may be bid on or sold to someone else.',
            'The price is held only until the date on your offer or invoice. After that the lot goes back into the sale.',
            'Vehicles are sold as they stand (voetstoots). Once you have your Buyer\'s Code we book your inspection and test drive at our head office, ' . COMPANY_HEAD_OFFICE . ' (not the auction warehouse), or deliver it and you test drive it on delivery — before you pay the balance.',
            'Your Buyer\'s Code is issued only after we have received and confirmed your proof of payment. No Buyer\'s Code, no entry — viewings are by appointment only.',
            'Your commitment is deducted from the price — it is not an extra cost. If you do not go ahead after your test drive, it is refunded as set out in your commitment letter.',
        ],
    ],
    'finance' => [
        'label'  => 'In-House Finance',
        'accent' => '#e0b84c',
        'team'   => 'In-House Finance team',
        'about'  => 'your in-house finance application',
        'terms_link' => 'in-house-finance.php',
        'terms'  => [
            'Approval is in principle only, subject to the supporting documents and a signed finance agreement.',
            'Figures are estimates. They exclude licensing, delivery and auction fees, and are confirmed in writing before you sign.',
            'The approval deposit comes off the purchase price. It is refundable until you sign the agreement.',
            'Vehicles are sold as they stand (voetstoots). Once you have your Buyer\'s Code we book your inspection and test drive at our head office, ' . COMPANY_HEAD_OFFICE . ' (not the auction warehouse), or deliver it and you test drive it on delivery — before anything is signed.',
            'Our banking details never change by email, SMS or WhatsApp. If you receive different details, call us before you pay.',
        ],
    ],
];

/** The address a department's customers write back to. */
function mail_department_email(string $department): string
{
    return in_array($department, ['finance', 'pre_auction'], true)
        ? (string) mail_config()['finance']
        : company_email();
}

/**
 * Tags a link to the site so visits from an email show up as email traffic in the
 * site's analytics. Links to anywhere else are left alone.
 */
function mail_track_link(string $url, string $campaign): string
{
    $host = parse_url($url, PHP_URL_HOST);
    if ($url === '' || $host === null || $host !== parse_url(absolute_url(), PHP_URL_HOST)
        || str_contains($url, 'utm_source=')) {
        return $url;
    }
    $fragment = '';
    if (($hash = strpos($url, '#')) !== false) {
        [$url, $fragment] = [substr($url, 0, $hash), substr($url, $hash)];
    }
    return $url . (str_contains($url, '?') ? '&' : '?')
        . http_build_query(['utm_source' => 'email', 'utm_medium' => 'email', 'utm_campaign' => $campaign ?: 'notification'])
        . $fragment;
}

/**
 * A strip of up to three lots closing soonest, with a photo and the current bid, so an
 * email about one lot always shows a reason to come back for another.
 *
 * @param list<int> $exclude lot ids not to show (usually the one the email is about)
 */
function mail_closing_soon(array $exclude = [], int $limit = 3): string
{
    try {
        $where = "v.status = 'active' AND v.auction_ends_at > NOW()";
        $params = [];
        $exclude = array_values(array_filter(array_map('intval', $exclude)));
        if ($exclude !== []) {
            $where .= ' AND v.id NOT IN (' . implode(',', array_fill(0, count($exclude), '?')) . ')';
            $params = $exclude;
        }
        $lots = fetch_vehicles($where, $params, 'v.auction_ends_at ASC', $limit);
    } catch (Throwable) {
        return '';
    }
    if ($lots === []) {
        return '';
    }
    $cells = '';
    foreach ($lots as $lot) {
        $link = mail_track_link(absolute_url('vehicle.php') . '?slug=' . rawurlencode((string) $lot['slug']), 'closing_soon');
        $bid = (float) ($lot['current_bid'] ?: $lot['starting_bid']);
        $cells .= '<td width="33%" style="padding:0 5px;vertical-align:top">'
            . '<a href="' . e($link) . '" style="text-decoration:none;color:#1f2421">'
            . '<img src="' . e(absolute_link(media($lot['cover'] ?? null))) . '" width="170" alt="' . e(vehicle_title($lot)) . '" '
            . 'style="display:block;width:100%;max-width:170px;height:110px;object-fit:cover;border-radius:8px;border:0;background:#e3e8e5">'
            . '<span style="display:block;margin-top:6px;font-size:13px;font-weight:700;line-height:1.3">' . e(vehicle_title($lot)) . '</span>'
            . '<span style="display:block;font-size:13px;color:#0d1270;font-weight:700">'
            . ((int) $lot['bid_count'] > 0 ? 'Bid ' : 'Opens at ') . e(format_rand($bid)) . '</span>'
            . '<span style="display:block;font-size:12px;color:#5f6b64">Closes ' . e(format_datetime($lot['auction_ends_at'], 'D j M, H:i')) . '</span>'
            . '</a></td>';
    }
    return MAIL_MORE . '<div style="padding-top:18px;border-top:1px solid #e3e8e5">'
        . '<p style="margin:0 0 10px;font-size:13px;font-weight:700;letter-spacing:1.5px;text-transform:uppercase;color:#5f6b64">'
        . 'Closing soon on ' . e(SITE_NAME) . '</p>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 -5px"><tr>' . $cells . '</tr></table>'
        . '</div>';
}

/**
 * Anything in a body after this marker is drawn below the button and the sign-off, so the
 * message itself stays together and extras such as the closing-soon strip come after it.
 */
const MAIL_MORE = '<!--mail-more-->';

/** The key terms box at the foot of a department's email. */
function mail_terms(string $department): string
{
    $dept = MAIL_DEPARTMENTS[$department] ?? null;
    if (!$dept) {
        return '';
    }
    $items = '';
    foreach ($dept['terms'] as $term) {
        $items .= '<li style="margin-bottom:4px">' . e($term) . '</li>';
    }
    return '<tr><td style="padding:4px 32px 26px;font-family:Arial,Helvetica,sans-serif">'
        . '<div style="padding:14px 18px;background:#f6f7f6;border:1px solid #e3e8e5;border-radius:8px;color:#5f6b64;font-size:12px;line-height:1.55">'
        . '<strong style="display:block;margin-bottom:6px;color:#1f2421;font-size:12px;letter-spacing:1px;text-transform:uppercase">'
        . 'Key terms &middot; ' . e($dept['label']) . '</strong>'
        . '<ul style="margin:0;padding-left:16px">' . $items . '</ul>'
        . '<p style="margin:8px 0 0">These are a summary. The full <a href="'
        . e(mail_track_link(absolute_url($dept['terms_link']), 'terms')) . '" style="color:#0d1270">terms and conditions</a> '
        . 'apply to every sale. By bidding, paying or signing you accept them.</p>'
        . '</div></td></tr>';
}

/** The branded HTML wrapper every message uses. */
function mail_template(string $title, string $bodyHtml, string $buttonLabel = '', string $buttonUrl = '',
                       string $department = '', string $campaign = ''): string
{
    $dept = MAIL_DEPARTMENTS[$department] ?? null;
    $accent = $dept['accent'] ?? '#b8b8e3';
    $replyTo = $dept ? mail_department_email($department) : company_email();
    $campaign = $campaign !== '' ? $campaign : ($department !== '' ? $department : 'notification');
    $home = mail_track_link(absolute_url(), $campaign);
    $font = 'font-family:Arial,Helvetica,sans-serif;';
    [$bodyHtml, $moreHtml] = array_pad(explode(MAIL_MORE, $bodyHtml, 2), 2, '');

    $button = '';
    if ($buttonLabel !== '' && $buttonUrl !== '') {
        $button = '<tr><td style="padding:8px 32px 28px"><a href="' . e(mail_track_link($buttonUrl, $campaign)) . '" style="display:inline-block;'
            . 'background:#0d1270;color:#ffffff;text-decoration:none;font-weight:700;padding:14px 28px;border-radius:8px;'
            . $font . 'font-size:15px">' . e($buttonLabel) . ' &rarr;</a></td></tr>';
    }

    $signOff = $dept
        ? '<p style="margin:24px 0 0">Kind regards,<br><strong>The ' . e($dept['team']) . '</strong><br>'
          . e(SITE_NAME) . ' &middot; ' . e(COMPANY_PHONE_LINES) . '</p>'
        : '';

    $social = '<a href="' . e(whatsapp_url('Hi ' . SITE_NAME . ', I have a question.')) . '" style="color:#b8b8e3;text-decoration:none">WhatsApp us</a>'
        . (COMPANY_FACEBOOK !== '' ? ' &middot; <a href="' . e(COMPANY_FACEBOOK) . '" style="color:#b8b8e3;text-decoration:none">Facebook</a>' : '')
        . ' &middot; <a href="' . e($home) . '" style="color:#b8b8e3;text-decoration:none">' . e(parse_url(absolute_url(), PHP_URL_HOST) ?: SITE_NAME) . '</a>';

    return '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width">'
        . '<meta name="color-scheme" content="light only"><title>' . e($title) . '</title></head>'
        . '<body style="margin:0;padding:0;background:#eef1ee">'
        . '<span style="display:none;max-height:0;overflow:hidden;opacity:0">' . e($title) . ' &middot; ' . e(SITE_NAME) . '</span>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#eef1ee;padding:24px 12px">'
        . '<tr><td align="center">'
        . '<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;'
        . 'background:#ffffff;border-radius:12px;overflow:hidden;box-shadow:0 2px 12px rgba(20,21,26,.08)">'
        // Letterhead: the logo on white, then the department band in the brand green.
        . '<tr><td style="padding:20px 32px 16px;background:#ffffff">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>'
        . '<td><a href="' . e($home) . '"><img src="' . e(absolute_link(asset('img/momentum-logo.png'))) . '" width="168" height="59" '
        . 'alt="' . e(SITE_NAME) . '" style="display:block;border:0;width:130px;height:auto"></a></td>'
        . '<td align="right" style="' . $font . 'font-size:12px;color:#5f6b64;line-height:1.5">'
        . e(COMPANY_PHONE_LINES) . '<br>' . e($replyTo) . '</td>'
        . '</tr></table></td></tr>'
        . '<tr><td style="background:#0d1270;padding:12px 32px;border-bottom:4px solid ' . $accent . ';' . $font . '">'
        . '<span style="color:#ffffff;font-size:13px;font-weight:700;letter-spacing:2px;text-transform:uppercase">'
        . e($dept['label'] ?? SITE_NAME) . '</span>'
        . '<span style="color:#b8b8e3;font-size:12px;letter-spacing:1px;float:right">' . e(SITE_MOTTO) . '</span></td></tr>'
        . '<tr><td style="padding:28px 32px 8px;' . $font . 'color:#1f2421">'
        . '<h1 style="margin:0 0 14px;font-size:22px;line-height:1.3;color:#14151a">' . e($title) . '</h1>'
        . '<div style="font-size:15px;line-height:1.65">' . $bodyHtml . $signOff . '</div></td></tr>'
        . $button
        . ($moreHtml !== '' ? '<tr><td style="padding:0 32px 22px;' . $font . 'color:#1f2421">' . $moreHtml . '</td></tr>' : '')
        . mail_terms($department)
        . '<tr><td style="background:#14151a;padding:22px 32px;' . $font . 'color:#9fb3a6;font-size:12px;line-height:1.7">'
        . '<strong style="color:#ffffff">' . e(COMPANY_LEGAL_NAME) . ($dept ? ' &middot; ' . e($dept['label']) : '') . '</strong><br>'
        . e(function_exists('company_registration_line') ? company_registration_line() : COMPANY_REGISTRATION) . '<br>'
        . e(COMPANY_ADDRESS) . '<br>'
        . e(COMPANY_PHONE_LINES) . ' &middot; <a href="mailto:' . e($replyTo) . '" style="color:#b8b8e3">' . e($replyTo) . '</a><br>'
        . 'Viewing every ' . e(VIEWING_DAY) . ', ' . e(VIEWING_HOURS) . '<br>'
        . $social
        . '<p style="margin:12px 0 0;color:#6f8277;font-size:11px">'
        . ($dept ? 'You are receiving this email about ' . e($dept['about']) . '. Please quote your reference in every reply. ' : '')
        . 'Our banking details never change by email, SMS or WhatsApp &mdash; if in doubt, call us before you pay. '
        . 'We handle your personal information in line with POPIA; see our <a href="'
        . e(mail_track_link(absolute_url('terms.php#privacy'), $campaign)) . '" style="color:#9fb3a6">privacy terms</a>.</p>'
        . '</td></tr>'
        . '</table></td></tr></table></body></html>';
}

function mail_log(array $row): void
{
    if (!has_tables('email_log')) {
        return;
    }
    db()->prepare('INSERT INTO email_log (kind, recipient, name, subject, status, error, user_id, vehicle_id)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)')->execute([
        mb_substr($row['kind'] ?? 'custom', 0, 40),
        mb_substr($row['recipient'] ?? '', 0, 190),
        isset($row['name']) ? mb_substr((string) $row['name'], 0, 150) : null,
        mb_substr($row['subject'] ?? '', 0, 255),
        $row['status'] ?? 'sent',
        isset($row['error']) ? mb_substr((string) $row['error'], 0, 255) : null,
        $row['user_id'] ?? null,
        $row['vehicle_id'] ?? null,
    ]);
}

/**
 * Holds a message instead of sending it, so the office can read what a customer would
 * get before anybody presses send.
 *
 * Only mail_preview() below should use this directly. It is a plain static rather than a
 * class because the rest of this file is plain functions, and because a preview must not
 * outlive the request that asked for one.
 *
 * @internal
 */
function mail_capture(string $mode, array $message = []): array|bool|null
{
    static $capturing = false;
    static $held = null;

    return match ($mode) {
        'start' => (function () use (&$capturing, &$held) { $capturing = true; $held = null; return null; })(),
        'stop'  => (function () use (&$capturing, &$held) { $capturing = false; return $held; })(),
        // mail_send asks whether to hand the message over instead of sending it.
        'offer' => (function () use (&$capturing, &$held, $message): bool {
            if (!$capturing) {
                return false;
            }
            $held ??= $message;
            return true;
        })(),
        default => $held,
    };
}

/**
 * The office's own wording for the next email. Review & send lets staff correct the subject and the text
 * before it goes; mail_override([...]) hands that to the very next mail_send(), which uses it once.
 * Called with nothing, it takes the waiting wording (and clears it).
 *
 * @param array{subject?: string, html?: string}|null $set
 * @return array{subject?: string, html?: string}|null
 */
function mail_override(?array $set = null): ?array
{
    static $next = null;
    if ($set !== null) {
        $next = $set;
        return null;
    }
    $taken = $next;
    $next = null;
    return $taken;
}

/** Wording typed by staff, made safe to send: no scripts, frames, forms or event handlers. */
function mail_clean_html(string $html): string
{
    $html = mb_substr($html, 0, 400000);
    $html = preg_replace('~<(script|iframe|object|embed|form|style\s[^>]*src)[^>]*>.*?</\1>~is', '', $html) ?? '';
    $html = preg_replace('~<(script|iframe|object|embed|form|input|button|textarea|select|link|meta\s+http-equiv)[^>]*>~i', '', $html) ?? '';
    $html = preg_replace('~\son[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)~i', '', $html) ?? '';
    $html = preg_replace('~(href|src)\s*=\s*(["\']?)\s*(javascript|data|vbscript):~i', '$1=$2#', $html) ?? '';
    return str_ireplace([' contenteditable="true"', ' contenteditable=""', ' spellcheck="false"'], '', $html);
}

/**
 * Runs $job and returns the message it would have sent, without sending anything.
 *
 * @return array{to: string, name: string, subject: string, html: string, kind: string}|null
 */
function mail_preview(callable $job): ?array
{
    mail_capture('start');
    try {
        $job();
    } finally {
        $message = mail_capture('stop');
    }
    return $message;
}

/**
 * Sends one message.
 *
 * @param array{kind?: string, user_id?: ?int, vehicle_id?: ?int, reply_to?: string, copy_admin?: bool, list_unsubscribe?: string,
 *              attachments?: list<array{0: string, 1: string, 2?: string}>} $options
 */
function mail_send(string $to, string $name, string $subject, string $bodyHtml, array $options = []): bool
{
    $kind = $options['kind'] ?? 'custom';

    // A preview takes the message and stops here: nothing is sent and nothing is logged.
    if (mail_capture('offer', ['to' => $to, 'name' => $name, 'subject' => $subject,
            'html' => $bodyHtml, 'kind' => $kind]) === true) {
        return false;
    }
    // Wording the office corrected on Review & send replaces what was written here, for this one message.
    if ($own = mail_override()) {
        $subject = trim((string) ($own['subject'] ?? '')) !== '' ? trim((string) $own['subject']) : $subject;
        $bodyHtml = trim((string) ($own['html'] ?? '')) !== '' ? (string) $own['html'] : $bodyHtml;
    }
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        mail_log(['kind' => $kind, 'recipient' => $to, 'name' => $name, 'subject' => $subject,
            'status' => 'failed', 'error' => 'Not a valid email address'] + $options);
        mail_last_error('Not a valid email address');
        return false;
    }
    if (str_ends_with(strtolower($to), '.invalid')) {
        mail_log(['kind' => $kind, 'recipient' => $to, 'name' => $name, 'subject' => $subject,
            'status' => 'skipped', 'error' => 'Demo account — nothing sent'] + $options);
        mail_last_error('Demo account — nothing sent');
        return false;
    }
    if (!mail_ready()) {
        mail_log(['kind' => $kind, 'recipient' => $to, 'name' => $name, 'subject' => $subject,
            'status' => 'skipped', 'error' => 'Email is switched off or not set up yet'] + $options);
        mail_last_error('Email is switched off or not set up yet');
        return false;
    }

    $config = mail_config();
    // One message, sent through the mailbox's SMTP server; if that connection fails (a changed password,
    // a blocked port, the server busy), it goes once more through the web server's own mail, the way
    // cPanel sends. Only if both fail is the office told it did not go out — with the reason.
    $build = static function (bool $smtp) use ($config, $to, $name, $subject, $bodyHtml, $options): PHPMailer {
        $mailer = new PHPMailer(true);
        if ($smtp) {
            $mailer->isSMTP();
            $mailer->Host = (string) $config['host'];
            $mailer->Port = (int) $config['port'];
            $mailer->SMTPAuth = true;
            $mailer->Username = (string) $config['username'];
            $mailer->Password = (string) $config['password'];
            $mailer->SMTPSecure = $config['encryption'] === 'tls'
                ? PHPMailer::ENCRYPTION_STARTTLS
                : PHPMailer::ENCRYPTION_SMTPS;
            $mailer->Timeout = 20;
        } else {
            $mailer->isMail();
        }
        $mailer->CharSet = 'UTF-8';
        $mailer->XMailer = ' ';   // do not advertise the library version
        $mailer->setFrom((string) $config['from_email'], (string) $config['from_name']);
        $mailer->Sender = (string) $config['from_email'];   // Return-Path must match the mailbox
        $mailer->addAddress($to, $name !== '' ? $name : $to);
        if (!empty($options['reply_to']) && filter_var($options['reply_to'], FILTER_VALIDATE_EMAIL)) {
            $mailer->addReplyTo($options['reply_to']);
        }
        if (!empty($options['copy_admin']) && filter_var($config['admin'], FILTER_VALIDATE_EMAIL)) {
            $mailer->addBCC((string) $config['admin']);
        }
        if (!empty($options['list_unsubscribe'])) {
            // Lets Gmail and Outlook show their own Unsubscribe button, which keeps the list out of spam.
            $mailer->addCustomHeader('List-Unsubscribe', '<' . $options['list_unsubscribe'] . '>');
        }
        foreach ($options['attachments'] ?? [] as $file) {   // [bytes, file name, mime type]
            $mailer->addStringAttachment((string) $file[0], (string) $file[1], PHPMailer::ENCODING_BASE64, (string) ($file[2] ?? 'application/pdf'));
        }
        $mailer->isHTML(true);
        $mailer->Subject = $subject;
        $mailer->Body = $bodyHtml;
        $mailer->AltBody = trim(preg_replace('~\s*\n\s*~', "\n", html_entity_decode(strip_tags(
            preg_replace('~<(br|/p|/div|/tr)[^>]*>~i', "\n", $bodyHtml) ?? ''
        ), ENT_QUOTES, 'UTF-8')) ?? '');
        return $mailer;
    };
    $logBase = ['kind' => $kind, 'recipient' => $to, 'name' => $name, 'subject' => $subject] + $options;
    try {
        mail_library();
        $build(true)->send();
        mail_log(['status' => 'sent'] + $logBase);
        mail_last_error('');
        return true;
    } catch (Throwable $e) {
        $smtpError = $e->getMessage();
        error_log('Email to ' . $to . ' failed over SMTP: ' . $smtpError);
    }
    // Some hosts switch PHP's own mail() off; then there is no second route, only the mailbox.
    if (setting('mail_fallback', '1') === '1' && function_exists('mail')) {
        try {
            $build(false)->send();
            mail_log(['status' => 'sent', 'error' => 'Sent through the web server (the mailbox SMTP failed: ' . mb_substr($smtpError, 0, 200) . ')'] + $logBase);
            mail_last_error('');
            return true;
        } catch (Throwable $e) {
            error_log('Email to ' . $to . ' failed through the web server too: ' . $e->getMessage());
            $smtpError .= ' | Web server mail also failed: ' . $e->getMessage();
        }
    }
    mail_log(['status' => 'failed', 'error' => mb_substr($smtpError, 0, 500)] + $logBase);
    mail_last_error($smtpError);
    return false;
}

/** Why the last email did not go out ('' when it did), for the office in plain words. Pass a value to set it. */
function mail_last_error(?string $set = null): string
{
    static $last = '';
    if ($set !== null) {
        $last = $set;
    }
    return $last === '' ? '' : mail_reason($last);
}

/**
 * Why an email just did not go out, in plain words, for the office's message. When
 * mail_send() was never reached, that kind of email is switched off in Admin → Email.
 */
function mail_why_not(): string
{
    return mail_last_error() !== '' ? mail_last_error()
        : 'this kind of email is switched off under notifications in Admin → Email.';
}

/** A mail server's error in plain words for the office. */
function mail_reason(string $last): string
{
    return match (true) {
        str_contains($last, 'switched off or not set up') => 'email is switched off or not set up in Admin → Email.',
        str_contains($last, 'Not a valid email address') => 'the client\'s email address is not valid. Check it for a typo on their application.',
        str_contains($last, 'Demo account') => 'this is a demo or test email address, so nothing is sent.',
        (bool) preg_match('~authenticat|password|535|credentials~i', $last) => 'the email server refused the mailbox password. Update it in Admin → Email.',
        (bool) preg_match('~connect|timed? ?out|refused|resolve|getaddrinfo~i', $last) => 'the email server could not be reached. Check the server name and port in Admin → Email.',
        (bool) preg_match('~recipient|550|553|rejected~i', $last) => 'the client\'s email address was refused. Check it for a typo.',
        default => mb_substr($last, 0, 160),
    };
}

/**
 * Why the mailbox's own SMTP is failing right now, in plain words — or '' when it is fine.
 * Looks at the newest logged message: if it only went out through the web server's mail
 * (or not at all), the mailbox settings need attention even though clients may still get mail.
 */
function mail_smtp_problem(): string
{
    if (!has_tables('email_log')) {
        return '';
    }
    $row = db()->query("SELECT status, error FROM email_log WHERE status IN ('sent','failed') ORDER BY id DESC LIMIT 1")->fetch();
    if (!$row || ($row['status'] === 'sent' && !str_contains((string) $row['error'], 'SMTP failed'))) {
        return '';
    }
    // Only the mailbox's own faults count — a client's mistyped address is not a settings problem.
    $error = (string) $row['error'];
    return preg_match('~authenticat|password|535|credentials|connect|timed? ?out|resolve|getaddrinfo~i', $error) ? mail_reason($error) : '';
}

// ── Sending after the page has gone out ───────────────────────

/** @param ?callable $job @return list<callable> */
function mail_queue(?callable $job = null): array
{
    static $jobs = [];
    if ($job !== null) {
        $jobs[] = $job;
    }
    return $jobs;
}

/**
 * Runs an email job once the visitor already has the page, so a bid or a form never
 * waits for the mail server.
 */
function mail_after_response(callable $job): void
{
    static $registered = false;
    mail_queue($job);
    if ($registered) {
        return;
    }
    $registered = true;
    register_shutdown_function(static function (): void {
        if (function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request();
        }
        @ignore_user_abort(true);
        @set_time_limit(120);
        foreach (mail_queue() as $job) {
            try {
                $job();
            } catch (Throwable $e) {
                error_log('Email job failed: ' . $e->getMessage());
            }
        }
    });
}

/** Tells the winners of the lots that have just closed. */
function mail_winners(array $vehicleIds): void
{
    if (!$vehicleIds || !mail_notify('won')) {
        return;
    }
    $in = implode(',', array_map('intval', $vehicleIds));
    $extra = (has_column('users', 'deposit_paid_at') ? ', u.deposit_paid_at' : ', NOW() AS deposit_paid_at') . (has_column('users', 'bid_mode') ? ', u.bid_mode' : '');
    $rows = db()->query("SELECT v.*, u.id AS winner_id, u.email, u.first_name, u.last_name, u.bidder_number{$extra}
        FROM vehicles v JOIN users u ON u.id = v.high_bidder_id
        WHERE v.id IN ({$in}) AND v.status = 'sold' AND u.email IS NOT NULL")->fetchAll();
    foreach ($rows as $row) {
        mail_won([
            'id' => (int) $row['winner_id'], 'email' => $row['email'], 'first_name' => $row['first_name'],
            'last_name' => $row['last_name'], 'bidder_number' => $row['bidder_number'],
            'deposit_paid_at' => $row['deposit_paid_at'], 'bid_mode' => $row['bid_mode'] ?? 'self',
        ], $row);
    }
}

// ── The messages the site sends ───────────────────────────────

function mail_user_name(array $user): string
{
    return trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? '')) ?: 'there';
}

/** A viewing booking to the bidder: confirmed (with what to bring), or the open slots to choose from. */
function mail_viewing_client(array $b): bool
{
    if (!mail_notify('welcome') || !filter_var($b['email'] ?? '', FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    $what = viewing_subject($b);
    $link = absolute_url('account.php') . '?tab=viewings';
    $note = trim((string) ($b['office_note'] ?? ''));
    if ($b['status'] === 'offered') {
        $list = '';
        foreach ($b['slots'] as [$d, $t]) {
            $list .= '<li><strong>' . e(viewing_label((string) $d, (string) $t)) . '</strong></li>';
        }
        $body = '<p>Hi ' . e((string) $b['first_name']) . ',</p><p>Thank you for choosing a date for the <strong>' . e($what)
            . '</strong>. That time is not available, but these are open:</p><ul style="padding-left:18px">' . $list . '</ul>'
            . ($note !== '' ? '<p>' . nl2br(e($note)) . '</p>' : '') . '<p>Please choose one in My account → Viewings.</p>';
        return mail_send((string) $b['email'], trim($b['first_name'] . ' ' . $b['last_name']), 'Please choose your viewing time — ' . SITE_NAME,
            mail_template('Choose your viewing time', $body, 'Choose a time', $link, 'auction'), ['kind' => 'viewing', 'user_id' => (int) $b['user_id']]);
    }
    if ($b['status'] === 'cancelled') {
        $body = '<p>Hi ' . e((string) $b['first_name']) . ',</p><p>Your viewing booking for ' . e(viewing_label((string) $b['visit_date'], (string) $b['visit_time']))
            . ' has been cancelled.' . ($note !== '' ? ' ' . nl2br(e($note)) : '') . ' Please book another time, or call us on ' . e(COMPANY_PHONE_LINES) . '.</p>';
        return mail_send((string) $b['email'], trim($b['first_name'] . ' ' . $b['last_name']), 'Your viewing booking — ' . SITE_NAME,
            mail_template('Viewing booking cancelled', $body, 'Book another time', $link, 'auction'), ['kind' => 'viewing', 'user_id' => (int) $b['user_id']]);
    }
    $when = viewing_label((string) $b['visit_date'], (string) $b['visit_time']);
    $body = '<p>Hi ' . e((string) $b['first_name']) . ',</p>'
        . '<p>Your ' . ($b['kind'] === 'preview' ? 'preview' : 'viewing and collection') . ' is <strong>confirmed</strong>.</p>'
        . '<div style="margin:14px 0;padding:14px 16px;background:#e9eaf6;border-radius:8px">'
        . mail_rows(['When' => $when, 'What' => $what, 'Where' => COMPANY_ADDRESS]) . '</div>'
        . ($note !== '' ? '<p>' . nl2br(e($note)) . '</p>' : '')
        . '<p><strong>Please bring</strong> your ID and your bidder number' . ($b['kind'] === 'collect' ? ' — and proof of payment if it has not reflected yet' : '') . '. '
        . ((int) $b['mechanic'] ? 'Your mechanic is welcome.' : 'You are welcome to bring a trusted mechanic to inspect the vehicle with you.') . '</p>'
        . '<p>Need to change it? Book a new time in My account → Viewings, or call ' . e(COMPANY_PHONE_LINES) . '.</p>';
    return mail_send((string) $b['email'], trim($b['first_name'] . ' ' . $b['last_name']), 'Viewing confirmed: ' . $when,
        mail_template('Your viewing is confirmed', $body, 'My viewings', $link, 'auction'), ['kind' => 'viewing', 'user_id' => (int) $b['user_id']]);
}

/** Tells the office about a booking: a preview (for the list), a collection date to approve, or a slot accepted. */
function mail_viewing_office(array $b, string $what): void
{
    $when = viewing_label((string) $b['visit_date'], (string) $b['visit_time']);
    $head = match ($what) {
        'requested' => 'asked to view and collect their vehicle — approve it or suggest open slots.',
        'accepted'  => 'accepted the slot you offered — it is confirmed.',
        default     => 'booked a ' . viewing_day_name() . ' preview.',
    };
    $body = '<p><strong>' . e(trim($b['first_name'] . ' ' . $b['last_name'])) . '</strong> ' . $head . '</p>'
        . mail_rows(['When' => $when, 'Vehicle' => viewing_subject($b), 'Bidder number' => (string) ($b['bidder_number'] ?? ''),
            'Mechanic' => (int) $b['mechanic'] ? 'Bringing a mechanic' : '', 'Phone' => (string) $b['phone']])
        . (!empty($b['note']) ? '<p style="padding:10px;background:#f3f5f3;border-radius:8px">' . nl2br(e((string) $b['note'])) . '</p>' : '');
    mail_send((string) (mail_config()['admin'] ?? ''), SITE_NAME . ' admin', ($what === 'requested' ? 'Collection date to approve: ' : 'Viewing: ') . trim($b['first_name'] . ' ' . $b['last_name']) . ' · ' . $when,
        mail_template($what === 'requested' ? 'A buyer chose a date to view and collect' : 'Viewing booked', $body, 'Open viewings', absolute_url('admin/viewings.php')),
        ['kind' => 'enquiry', 'reply_to' => (string) $b['email']]);
}

/** A bidder asked for their registration invoice: the draft is ready for the office to check and send. */
function mail_registration_invoice_request(array $user, int $invoiceId): void
{
    $body = '<p><strong>' . e(trim($user['first_name'] . ' ' . $user['last_name'])) . '</strong> asked for their registration invoice. '
        . 'It is drafted — check it and send it with the banking details.</p>'
        . mail_rows(['Email' => (string) $user['email'], 'Phone' => (string) ($user['phone'] ?? '')]);
    mail_send((string) (mail_config()['finance'] ?: mail_config()['admin']), SITE_NAME . ' admin',
        'Registration invoice requested: ' . trim($user['first_name'] . ' ' . $user['last_name']),
        mail_template('Registration invoice requested', $body, 'Review and send it',
            absolute_url('admin/invoice-review.php') . '?id=' . $invoiceId . '&mode=invoice_bank'),
        ['kind' => 'enquiry', 'reply_to' => (string) $user['email']]);
}

function mail_welcome(array $user): bool
{
    if (!mail_notify('welcome')) {
        return false;
    }
    $hasNumber = trim((string) ($user['bidder_number'] ?? '')) !== '';
    $body = '<p>Hi ' . e($user['first_name'] ?? 'there') . ',</p>'
        . '<p>Thank you for registering with ' . e(SITE_NAME) . '. You can bid on any open lot straight away.</p>'
        . ($hasNumber
            ? '<p>Your bidder number is <strong>' . e((string) $user['bidder_number']) . '</strong>. Keep it handy — '
              . 'you need it for payments and at the gate.</p>'
            : '<p><strong>One more step before a bid can take a vehicle home.</strong> Your bidder number is issued '
              . 'with your registration deposit of ' . e(registration_deposit_range()) . '. Our team will email you the '
              . 'registration invoice with our banking details. Until that deposit is with us your bids show on the lot '
              . 'but fall away when it closes, so pay it before the lots you want close. Want finance on our own paper, '
              . 'with no credit check? Just reply and ask.</p>')
        . '<p style="margin-top:16px"><strong>How buying at ' . e(SITE_NAME) . ' works</strong></p>'
        . bidder_guide_email()
        . (!empty($user['newsletter'])
            ? '<p>Every week we will email you the vehicles going under the hammer, with photos and opening bids. '
              . 'Each one has an unsubscribe link at the bottom if you would rather not get them.</p>'
            : '')
        . mail_verify_block(!$hasNumber)
        . mail_closing_soon();
    return mail_send((string) $user['email'], mail_user_name($user), 'Welcome to ' . SITE_NAME,
        mail_template('Welcome to ' . SITE_NAME, $body,
            $hasNumber ? 'Browse the auctions' : 'Get your bidder number',
            absolute_url($hasNumber ? 'auctions.php' : 'bidder-number.php'), 'auction'),
        ['kind' => 'welcome', 'user_id' => (int) ($user['id'] ?? 0) ?: null]);
}

function mail_bid_placed(array $user, array $vehicle, float $amount): bool
{
    if (!mail_notify('bid')) {
        return false;
    }
    $title = vehicle_title($vehicle);
    $body = '<p>Hi ' . e($user['first_name'] ?? 'there') . ',</p>'
        . '<p>Your bid of <strong>' . e(format_rand($amount)) . '</strong> on the <strong>' . e($title)
        . '</strong> has been placed.</p>'
        . '<p>Lot closes ' . e(format_datetime($vehicle['auction_ends_at'])) . '. A bid in the last two minutes '
        . 'extends the lot, so keep an eye on it near the end.</p>';
    // Not paid up yet: say so plainly, so nobody believes a bid will win that cannot.
    $unpaid = array_key_exists('deposit_paid_at', $user) && !bidder_verified($user);
    if ($unpaid) {
        $body .= mail_registration_due_box($user, registration_deposit($vehicle));
    }
    return mail_send((string) $user['email'], mail_user_name($user), ($unpaid ? 'Action needed: your bid on the ' : 'Your bid on the ') . $title,
        mail_template('Bid placed', $body, $unpaid ? 'Pay my registration' : 'View the lot',
            $unpaid ? mail_registration_link($user) : absolute_url('vehicle.php') . '?slug=' . rawurlencode((string) $vehicle['slug']), 'auction'),
        ['kind' => 'bid', 'user_id' => (int) ($user['id'] ?? 0) ?: null, 'vehicle_id' => (int) ($vehicle['id'] ?? 0) ?: null]);
}

/** Where an unpaid bidder pays: their open registration invoice if there is one, otherwise the bidder-number page. */
function mail_registration_link(array $user): string
{
    if (function_exists('has_tables') && has_tables('invoices') && !empty($user['id'])) {
        $stmt = db()->prepare("SELECT * FROM invoices WHERE user_id = ? AND kind = 'deposit' AND status IN ('draft','sent') ORDER BY id DESC LIMIT 1");
        $stmt->execute([(int) $user['id']]);
        if ($invoice = $stmt->fetch()) {
            return invoice_link($invoice);
        }
    }
    return absolute_url('bidder-number.php');
}

/** The yellow 'your bids do not count yet' box. */
function mail_registration_due_box(array $user, float $amount): string
{
    return '<p style="margin:16px 0;padding:14px;background:#fff6cc;border-radius:8px"><strong>Your bids do not count yet.</strong> '
        . 'Your registration deposit of <strong>' . e(format_rand($amount)) . '</strong> has not been paid, so this bid falls away '
        . 'when the lot closes — even if it is the highest. Pay it before the lot closes and your bids count straight away; '
        . 'your bidder number is issued the day it reflects. The deposit is refunded in full if you do not buy.</p>';
}

/**
 * Reminds a registered bidder to pay their registration deposit, listing the open lots they
 * have bid on (those bids fall away at the close until they pay).
 */
function mail_registration_reminder(array $user, ?array $closingLot = null): bool
{
    $lots = [];
    if (!empty($user['id'])) {
        $stmt = db()->prepare("SELECT v.*, MAX(b.amount) AS my_bid FROM bids b JOIN vehicles v ON v.id = b.vehicle_id
            WHERE b.user_id = ? AND v.status = 'active' AND v.auction_ends_at > NOW() GROUP BY v.id ORDER BY v.auction_ends_at LIMIT 6");
        $stmt->execute([(int) $user['id']]);
        $lots = $stmt->fetchAll();
    }
    $list = '';
    foreach ($lots as $lot) {
        $list .= '<li>' . e(vehicle_title($lot)) . ' — your bid ' . e(format_rand((float) $lot['my_bid']))
            . ', closes ' . e(format_datetime($lot['auction_ends_at'], 'D j M H:i')) . '</li>';
    }
    $heavy = false;
    foreach ($lots as $lot) {
        $heavy = $heavy || in_array((string) $lot['category'], HEAVY_CATEGORIES, true);
    }
    $body = '<p>Hi ' . e($user['first_name'] ?? 'there') . ',</p>'
        . '<p>Thank you for registering with ' . e(SITE_NAME) . '. To make your bids count, please pay your registration deposit.</p>'
        . ($list !== '' ? '<p><strong>You are bidding on:</strong></p><ul>' . $list . '</ul>' : '')
        . mail_registration_due_box($user, registration_deposit($heavy ? 'truck' : 'car'))
        . '<p>Questions? Call us on ' . e(COMPANY_PHONE_LINES) . ' or reply to this email.</p>';
    $subject = $closingLot
        ? 'Your bid on the ' . vehicle_title($closingLot) . ' will not count — it closes ' . format_datetime($closingLot['auction_ends_at'], 'D H:i')
        : 'Pay your registration so your bids count';
    return mail_send((string) $user['email'], mail_user_name($user), $subject,
        mail_template('Make your bids count', $body, 'Pay my registration', mail_registration_link($user), 'auction'),
        ['kind' => $closingLot ? 'registration_closing' : 'registration_reminder', 'user_id' => (int) ($user['id'] ?? 0) ?: null,
         'vehicle_id' => $closingLot ? (int) $closingLot['id'] : null]);
}

function mail_outbid(array $user, array $vehicle, float $newAmount): bool
{
    if (!mail_notify('outbid')) {
        return false;
    }
    $title = vehicle_title($vehicle);
    $body = '<p>Hi ' . e($user['first_name'] ?? 'there') . ',</p>'
        . '<p>Someone has bid <strong>' . e(format_rand($newAmount)) . '</strong> on the <strong>' . e($title)
        . '</strong>, so you are no longer the highest bidder.</p>'
        . '<p>The lot closes ' . e(format_datetime($vehicle['auction_ends_at'])) . ' — there is still time to bid again.</p>'
        . mail_closing_soon([(int) ($vehicle['id'] ?? 0)]);
    return mail_send((string) $user['email'], mail_user_name($user), 'You have been outbid on the ' . $title,
        mail_template('You have been outbid', $body, 'Bid again', absolute_url('vehicle.php') . '?slug=' . rawurlencode((string) $vehicle['slug']), 'auction'),
        ['kind' => 'outbid', 'user_id' => (int) ($user['id'] ?? 0) ?: null, 'vehicle_id' => (int) ($vehicle['id'] ?? 0) ?: null]);
}

/** "How you will be charged" for a winning bid: bid, premium, admin fee, VAT, estimated total. */
function mail_win_charges(float $price): string
{
    $charges = auction_win_charges($price);
    $cell = 'padding:6px 10px 6px 0;border-top:1px solid #e3e8e5';
    $lines = '';
    foreach ($charges['lines'] as [$label, $amount]) {
        $lines .= '<tr><td style="' . $cell . '">' . e($label) . '</td><td style="' . $cell . ';text-align:right' . ($amount < 0 ? ';color:#8f1022' : '') . '">'
            . ($amount < 0 ? '− ' : '') . e(format_rand(abs($amount))) . '</td></tr>';
    }
    $lines .= '<tr><td style="padding:10px 10px 10px 0;border-top:2px solid #0d1270"><strong>Estimated total to pay</strong></td>'
        . '<td style="padding:10px 0;border-top:2px solid #0d1270;text-align:right;font-size:18px"><strong>' . e(format_rand($charges['total'])) . '</strong></td></tr>';
    return '<p style="margin-top:16px"><strong>How you will be charged</strong></p>'
        . '<table style="width:100%;border-collapse:collapse">' . $lines . '</table>'
        . '<p style="color:#5f6b64;font-size:13px">Your invoice from ' . e(COMPANY_LEGAL_NAME) . ' confirms the final figure. '
        . 'Licensing, roadworthy and delivery are not included.</p>';
}

/** Has this bidder's registration deposit been paid (or does the office bid for them)? */
function mail_bidder_paid(array $user): bool
{
    return !empty($user['deposit_paid_at']) || ($user['bid_mode'] ?? '') === 'assisted' || !has_column('users', 'deposit_paid_at');
}

/** The box that tells an unpaid winner their bid becomes valid once the registration deposit is in. */
function mail_win_validity_box(array $vehicle): string
{
    return '<p style="margin:16px 0;padding:14px 16px;background:#fff7e0;border:1px solid #f0dc8a;border-radius:8px">'
        . '<strong>Make your winning bid valid.</strong> Your registration deposit of <strong>' . e(format_rand(registration_deposit($vehicle)))
        . '</strong> has not reflected yet. As soon as it is paid, your bid is valid and confirmed, your bidder number is issued, '
        . 'and we send you the invoice for the vehicle. We are emailing you the registration invoice with our banking details.</p>';
}

function mail_won(array $user, array $vehicle): bool
{
    if (!mail_notify('won')) {
        return false;
    }
    $title = vehicle_title($vehicle);
    $price = (float) ($vehicle['sold_price'] ?? $vehicle['current_bid'] ?? 0);
    $paid = mail_bidder_paid($user);
    $days = auction_term_int('collection_days');
    $storage = auction_term('storage_per_day');
    $reference = payment_reference(trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? '')));
    $uid = (int) ($user['id'] ?? 0);
    $body = '<p>Hi ' . e($user['first_name'] ?? 'there') . ',</p>'
        . '<p>Congratulations — you are the winning bidder on the <strong>' . e($title) . '</strong>'
        . (!empty($vehicle['stock_code']) ? ' (stock ' . e((string) $vehicle['stock_code']) . ')' : '')
        . ' with a bid of <strong>' . e(format_rand($price)) . '</strong>.</p>'
        . ($paid ? '' : mail_win_validity_box($vehicle))
        . ($uid > 0 ? '<p style="margin:16px 0;padding:14px 16px;background:#e9eaf6;border:1px solid #cfcfe1;border-radius:8px"><strong>One thing we need from you.</strong> '
            . 'Please confirm that we should go ahead with your invoice, and tell us when you can come through for the vehicle. You have <strong>' . WIN_CONFIRM_DAYS . ' days</strong>, until '
            . e(date('l j F, H:i', win_deadline($vehicle))) . '.<br><a href="' . e(win_link($vehicle, $uid)) . '" style="display:inline-block;margin-top:10px;background:#0d1270;color:#fff;font-weight:700;padding:10px 18px;border-radius:6px;text-decoration:none">Confirm and choose my date</a></p>' : '')
        . mail_win_charges($price)
        . '<p style="margin-top:16px"><strong>What happens next</strong></p>'
        . '<ol style="padding-left:18px;margin-top:4px">'
        . ($paid ? '' : '<li><strong>Pay your registration deposit</strong> of ' . e(format_rand(registration_deposit($vehicle))) . ' — this makes your winning bid valid.</li>')
        . ($uid > 0 ? '<li><strong>Confirm within ' . WIN_CONFIRM_DAYS . ' days</strong> that we should go ahead with your invoice, and give the date you can come through: <a href="' . e(win_link($vehicle, $uid)) . '" style="color:#0d1270">confirm here</a>.</li>' : '')
        . '<li>We email your invoice for the vehicle with our banking details.</li>'
        . '<li>Pay by EFT within <strong>' . payment_window_label() . '</strong> of the auction closing' . ($reference !== '' ? ', using your name and surname <strong>' . e($reference) . '</strong> as the reference' : '') . '. Unpaid after that, the sale can be cancelled.</li>'
        . '<li>Send your proof of payment by replying to this email, or upload it under My account → Payments.</li>'
        . '<li>You are welcome to bring a trusted mechanic when you come. You can change your date under <a href="' . e(absolute_url('account.php') . '?tab=viewings') . '" style="color:#0d1270">My account → Viewings</a>.</li>'
        . '<li>Once it has cleared, collect within <strong>' . $days . ' days</strong> at ' . e(COMPANY_ADDRESS) . ' with your ID'
            . ($storage > 0 ? '; after that storage is ' . e(format_rand($storage)) . ' a day plus VAT' : '') . '.</li>'
        . '</ol>'
        . '<p>Step by step, with the documents you need and the laws that protect you: <a href="' . e(absolute_url('after-you-win.php')) . '" style="color:#0d1270">After you win — what happens next</a>.</p>'
        . mail_verify_block(true)
        . mail_closing_soon([(int) ($vehicle['id'] ?? 0)]);
    return mail_send((string) $user['email'], mail_user_name($user), 'You won the ' . $title . ' — what you pay and what happens next',
        mail_template('You won the auction', $body, $uid > 0 ? 'Confirm and choose my date' : 'See the lot', $uid > 0 ? win_link($vehicle, $uid) : absolute_url('vehicle.php') . '?slug=' . rawurlencode((string) $vehicle['slug']), 'auction'),
        ['kind' => 'won', 'user_id' => (int) ($user['id'] ?? 0) ?: null, 'vehicle_id' => (int) ($vehicle['id'] ?? 0) ?: null]);
}

/** Tells the office a new enquiry has arrived. */
function mail_enquiry_admin(string $type, array $data, ?array $vehicle = null): bool
{
    if (!mail_notify('enquiry')) {
        return false;
    }
    $config = mail_config();
    $rows = [
        'Type'    => nice_label(str_replace('_', ' ', $type)),
        'Name'    => $data['name'] ?? '',
        'Phone'   => $data['phone'] ?? '',
        'Email'   => $data['email'] ?? '',
        'Subject' => $data['subject'] ?? '',
        'Lot'     => $vehicle ? vehicle_title($vehicle) . ' (' . ($vehicle['stock_code'] ?? '') . ')' : '',
    ];
    $list = '';
    foreach (array_filter($rows, static fn($v) => trim((string) $v) !== '') as $label => $value) {
        $list .= '<tr><td style="padding:4px 12px 4px 0;color:#5f6b64">' . e($label) . '</td>'
            . '<td style="padding:4px 0"><strong>' . e((string) $value) . '</strong></td></tr>';
    }
    $body = '<p>A new enquiry came in through the website.</p><table>' . $list . '</table>'
        . (trim((string) ($data['message'] ?? '')) !== ''
            ? '<p style="margin-top:14px;padding:12px;background:#f3f5f3;border-radius:8px">' . nl2br(e($data['message'])) . '</p>'
            : '');
    $to = in_array($type, ['finance', 'offer', 'buy_now'], true) ? (string) $config['finance'] : (string) $config['admin'];
    return mail_send($to, SITE_NAME . ' admin', 'New enquiry: ' . ($data['subject'] ?? $type),
        mail_template('New website enquiry', $body, 'Open the admin', absolute_url('admin/enquiries.php')),
        ['kind' => 'enquiry', 'vehicle_id' => $vehicle ? (int) $vehicle['id'] : null,
         'reply_to' => (string) ($data['email'] ?? '')]);
}

/** Thanks the person who sent an enquiry. */
function mail_enquiry_ack(array $data): bool
{
    if (!mail_notify('enquiry_ack') || !filter_var($data['email'] ?? '', FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    $body = '<p>Hi ' . e(explode(' ', trim((string) ($data['name'] ?? 'there')))[0]) . ',</p>'
        . '<p>Thank you for getting in touch with ' . e(SITE_NAME) . '. Our team has your message and will come back '
        . 'to you shortly.</p>'
        . '<p>If it is urgent, call us on ' . e(COMPANY_PHONE_LINES) . '.</p>';
    return mail_send((string) $data['email'], (string) ($data['name'] ?? ''), 'We have your message',
        mail_template('Thank you for your message', $body, 'Browse the stock', absolute_url('inventory.php')),
        ['kind' => 'enquiry_ack']);
}

/**
 * The first reply to a Cash Deal (pre-auction) request, before any invoice: what the vehicle
 * will cost line by line, how the reservation and the Buyer's Code work, the key terms, and
 * our company details so they can check it is really us. The quote and invoice follow from
 * the office once the lot is confirmed free of bids.
 */
function mail_pre_auction_ack(array $data, array $vehicle): bool
{
    if (!mail_notify('pre_auction_ack') || !filter_var($data['email'] ?? '', FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    $title = vehicle_title($vehicle);
    $offer = pre_auction_offer($vehicle);
    $first = e(explode(' ', trim((string) ($data['name'] ?? 'there')))[0]);
    $body = '<p>Hi ' . $first . ',</p>'
        . '<p>Thank you for your Cash Deal request for the <strong>' . e($title) . '</strong>'
        . (!empty($vehicle['stock_code']) ? ' (stock ' . e((string) $vehicle['stock_code']) . ')' : '') . '. '
        . 'Our Cash Deal Sales team is checking that the lot is still free of bids and will send your quote and invoice, usually within the hour.</p>';
    if ($offer['can']) {
        $charges = pre_auction_charges($offer['price']);
        $cell = 'padding:6px 10px 6px 0;border-top:1px solid #e3e8e5';
        $rows = '';
        foreach ($charges['lines'] as [$label, $amount]) {
            $rows .= '<tr><td style="' . $cell . '">' . e($label) . '</td><td style="' . $cell . ';text-align:right">' . e(format_rand($amount)) . '</td></tr>';
        }
        $rows .= '<tr><td style="padding:10px 10px 10px 0;border-top:2px solid #0d1270"><strong>Total price</strong></td>'
            . '<td style="padding:10px 0;border-top:2px solid #0d1270;text-align:right;font-size:18px"><strong>' . e(format_rand($charges['total'])) . '</strong></td></tr>';
        $body .= '<p style="margin-top:16px"><strong>How you will be charged</strong></p>'
            . '<table style="width:100%;border-collapse:collapse">' . $rows . '</table>'
            . '<p style="color:#5f6b64;font-size:13px">The purchase price is the lot\'s ' . ($offer['reason'] === 'reserve' || $offer['reason'] === 'unverified' ? 'highest bid' : 'opening bid')
            . '. Your quote confirms the final figures and the reservation amount due now; the rest is paid before you drive away. '
            . 'Licensing, roadworthy and delivery are not included.</p>';
    } else {
        $body .= '<p style="padding:12px;background:#fff7e0;border-radius:8px">This lot may already have bids, which would take it off Cash Deal. '
            . 'We will confirm — and if it has, you can still bid on it, or we can suggest a similar vehicle.</p>';
    }
    $body .= '<p style="margin-top:16px"><strong>How it works — and how you get your Buyer&rsquo;s Code</strong></p>'
        . '<ol style="padding-left:18px;margin-top:4px">'
        . '<li><strong>Your quote and invoice.</strong> We email them with our banking details. Check the company details below before paying.</li>'
        . '<li><strong>Pay the reservation amount.</strong> The moment it reflects, the vehicle comes off the auction and is held in your name.</li>'
        . '<li><strong>Your Buyer&rsquo;s Code.</strong> Once your payment has cleared, we send you a six-digit Buyer&rsquo;s Code by email and to your phone. Keep it private.</li>'
        . '<li><strong>Test drive at our head office</strong>' . (defined('COMPANY_HEAD_OFFICE') ? ', ' . e(COMPANY_HEAD_OFFICE) : '') . ', or on delivery, booked with you. Have the code, your ID and your licence ready.</li>'
        . '<li><strong>Happy?</strong> Pay the balance and drive away. Not quite right? Switch to a back-up vehicle or step away; only a small admin charge is kept.</li>'
        . '</ol>'
        . mail_verify_block(true);
    return mail_send((string) $data['email'], (string) ($data['name'] ?? ''), 'Your Cash Deal request: ' . $title . ' — how it works and what you pay',
        mail_template('Your Cash Deal request', $body, 'See the vehicle', absolute_url('vehicle.php') . '?slug=' . rawurlencode((string) $vehicle['slug']), 'pre_auction'),
        ['kind' => 'pre_auction_ack', 'vehicle_id' => (int) $vehicle['id'], 'reply_to' => mail_department_email('pre_auction')]);
}

/** Tells the finance department that a bidder has asked for banking details. */
function mail_bank_request_admin(array $user, string $reason = ''): bool
{
    $config = mail_config();
    $body = '<p><strong>' . e(mail_user_name($user)) . '</strong> has asked for our banking details.</p>'
        . mail_rows([
            'Bidder number' => (string) ($user['bidder_number'] ?? ''),
            'Email'         => (string) ($user['email'] ?? ''),
            'Phone'         => (string) ($user['phone'] ?? ''),
            'Paying for'    => $reason,
        ])
        . '<p>Fill in the details for this payment and approve the request. The bidder sees them on their '
        . 'account page and gets them by email.</p>';
    return mail_send((string) $config['finance'], SITE_NAME . ' finance', 'Banking details requested by ' . mail_user_name($user),
        mail_template('Banking details requested', $body, 'Open the request', absolute_url('admin/bank-requests.php')),
        ['kind' => 'bank', 'user_id' => (int) ($user['id'] ?? 0) ?: null, 'reply_to' => (string) ($user['email'] ?? '')]);
}

/**
 * Sends the banking details once finance has approved the request.
 *
 * @param array<string, string>|null $details what finance filled in on the request; null = the saved defaults
 */
function mail_bank_details(array $user, string $note = '', ?array $details = null): bool
{
    $details ??= bank_details();
    $rows = '';
    foreach ($details as $label => $value) {
        $rows .= '<tr><td style="padding:5px 14px 5px 0;color:#5f6b64">' . e($label) . '</td>'
            . '<td style="padding:5px 0"><strong>' . e($value) . '</strong></td></tr>';
    }
    $rows .= '<tr><td style="padding:5px 14px 5px 0;color:#5f6b64">Your reference</td>'
        . '<td style="padding:5px 0"><strong>' . e(payment_reference(trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? '')))) . '</strong></td></tr>';

    $body = '<p>Hi ' . e($user['first_name'] ?? 'there') . ',</p>'
        . ($details !== []
            ? '<p>Here are our banking details, as requested.</p><table>' . $rows . '</table>'
            : '<p>Your request has been approved. Please call us on ' . e(COMPANY_PHONE_LINES)
              . ' and we will give you our banking details.</p>')
        . ($note !== '' ? '<p>' . nl2br(e($note)) . '</p>' : '')
        . mail_verify_block(true);
    return mail_send((string) $user['email'], mail_user_name($user), SITE_NAME . ' banking details',
        mail_template('Our banking details', $body, 'Open my account', absolute_url('account.php') . '?tab=banking'),
        ['kind' => 'bank', 'user_id' => (int) ($user['id'] ?? 0) ?: null]);
}

function mail_bidder_approved(array $user): bool
{
    $body = '<p>Hi ' . e($user['first_name'] ?? 'there') . ',</p>'
        . '<p>Your registration is paid up and your bidder number is <strong>'
        . e((string) ($user['bidder_number'] ?? '')) . '</strong>. From now on every bid you place counts when the '
        . 'lot closes, and you can buy at the hammer like anybody else on the floor.</p>'
        . '<p>Keep the number handy: you quote it at the gate. On every payment, use your name and surname as the reference. Viewing is '
        . 'every ' . e(VIEWING_DAY) . ', ' . e(VIEWING_HOURS) . ' — bring it with you.</p>';
    return mail_send((string) $user['email'], mail_user_name($user), 'Your bidder number is active',
        mail_template('You are verified to bid', $body, 'See what is open', absolute_url('auctions.php'), 'auction'),
        ['kind' => 'approved', 'user_id' => (int) ($user['id'] ?? 0) ?: null]);
}

/** Tells the office that a slip has come in. */
function mail_payment_uploaded(array $payment, array $user): bool
{
    if (!mail_notify('payment')) {
        return false;
    }
    $config = mail_config();
    $what = PAYMENT_KINDS[$payment['kind'] ?? 'purchase'] ?? 'Payment';
    $body = '<p><strong>' . e(mail_user_name($user)) . '</strong> (' . e((string) ($user['bidder_number'] ?? '')) . ')'
        . ' has uploaded proof of payment.</p>'
        . '<table><tr><td style="padding:4px 12px 4px 0;color:#5f6b64">For</td><td style="padding:4px 0"><strong>'
        . e($what) . '</strong></td></tr>'
        . ($payment['amount'] ? '<tr><td style="padding:4px 12px 4px 0;color:#5f6b64">Amount</td><td style="padding:4px 0"><strong>'
            . e(format_rand((float) $payment['amount'])) . '</strong></td></tr>' : '')
        . ($payment['reference'] ? '<tr><td style="padding:4px 12px 4px 0;color:#5f6b64">Reference</td><td style="padding:4px 0"><strong>'
            . e((string) $payment['reference']) . '</strong></td></tr>' : '')
        . '</table>';
    return mail_send((string) $config['finance'], SITE_NAME . ' finance', 'Proof of payment from ' . mail_user_name($user),
        mail_template('Proof of payment uploaded', $body, 'Review it', absolute_url('admin/payments.php')),
        ['kind' => 'payment', 'user_id' => (int) ($user['id'] ?? 0) ?: null]);
}

/** Tells the bidder whether their slip was accepted. */
function mail_payment_decision(array $payment, string $decision, string $note = ''): bool
{
    $approved = $decision === 'approved';
    $lot = trim(($payment['year'] ?? '') . ' ' . ($payment['make'] ?? '') . ' ' . ($payment['model'] ?? ''));
    $body = '<p>Hi ' . e($payment['first_name'] ?? 'there') . ',</p>'
        . ($approved
            ? '<p>Thank you — your proof of payment has been <strong>accepted</strong>'
              . ($lot !== '' ? ' for the <strong>' . e($lot) . '</strong>' : '') . '.</p>'
              . '<p>Our team will be in touch about collection. Please bring your ID and your bidder number '
              . e((string) ($payment['bidder_number'] ?? '')) . '.</p>'
            : '<p>We could not accept the proof of payment you sent'
              . ($lot !== '' ? ' for the <strong>' . e($lot) . '</strong>' : '') . '.</p>')
        . ($note !== '' ? '<p><strong>Our note:</strong> ' . nl2br(e($note)) . '</p>' : '')
        . (!$approved ? '<p>Please upload a clearer copy from <em>My account → Payments</em>, or call us on '
            . e(COMPANY_PHONE_LINES) . '.</p>' : '');
    return mail_send((string) $payment['email'], trim(($payment['first_name'] ?? '') . ' ' . ($payment['last_name'] ?? '')),
        $approved ? 'Payment received — ' . SITE_NAME : 'We need another copy of your payment',
        mail_template($approved ? 'Payment accepted' : 'Payment not accepted', $body,
            'My payments', absolute_url('account.php') . '?tab=payments'),
        ['kind' => 'payment', 'user_id' => (int) ($payment['user_id'] ?? 0) ?: null,
         'vehicle_id' => (int) ($payment['vehicle_id'] ?? 0) ?: null]);
}

/**
 * Sends a buyer their invoice and the link to it, on the letterhead of the department it
 * comes from. The Buyer's Code follows once the POP is accepted.
 */
/** Our banking details as an email block, with the fraud warning. Empty when none are set. */
function mail_bank_block(string $reference = ''): string
{
    $details = bank_details();
    if ($details === []) {
        return '';
    }
    $rows = '';
    foreach ($details + ($reference !== '' ? ['Reference' => $reference] : []) as $label => $value) {
        $rows .= '<tr><td style="padding:5px 14px 5px 0;color:#5f6b64">' . e((string) $label) . '</td>'
            . '<td style="padding:5px 0"><strong>' . e((string) $value) . '</strong></td></tr>';
    }
    return '<p style="margin-top:18px"><strong>Our banking details</strong></p><table>' . $rows . '</table>'
        . mail_verify_block(true);
}

/** Banking details on their own, to anyone (an enquiry or an invoice buyer), with an optional note. */
function mail_bank_details_only(string $email, string $name, string $reference = '', string $note = '', ?string $link = null): bool
{
    $block = mail_bank_block($reference);
    if ($block === '') {
        return false;
    }
    $body = '<p>Dear ' . e(explode(' ', trim($name))[0] ?: 'Customer') . ',</p>'
        . '<p>As requested, here are our banking details' . ($reference !== '' ? '. Please use <strong>' . e($reference) . '</strong> as your payment reference' : '') . '.</p>'
        . ($note !== '' ? '<p>' . nl2br(e($note)) . '</p>' : '')
        . $block
        . '<p>Once you have paid, please send us your proof of payment by replying to this email or on WhatsApp.</p>';
    return mail_send($email, $name, SITE_NAME . ' banking details' . ($reference !== '' ? ' — ' . $reference : ''),
        mail_template('Our banking details', $body, $link ? 'Open my invoice' : '', $link ?? ''),
        ['kind' => 'bank']);
}

function mail_invoice(array $invoice, string $link, bool $withBank = false): bool
{
    $kind = (string) ($invoice['kind'] ?? 'pre_auction');
    $department = match ($kind) {
        'finance'     => 'finance',
        'pre_auction' => 'pre_auction',
        default       => 'auction',
    };
    $lot = trim((string) ($invoice['vehicle_summary'] ?? ''));

    [, $intro] = match ($kind) {
        'finance' => [
            'In-house finance invoice',
            'Thank you for choosing in-house finance with ' . SITE_NAME . '. Please find your invoice below for the '
                . 'approval deposit on your vehicle. The deposit comes off the purchase price; it is not an extra charge.',
            'Approval deposit',
            'Balance on the finance agreement',
        ],
        'purchase' => [
            'Auction purchase invoice',
            'Congratulations on your successful bid. Please find your invoice below for the lot you won at auction.',
            'Amount due now',
            'Balance before collection',
        ],
        'deposit' => [
            'Bidder registration invoice',
            'Thank you for registering to bid with ' . SITE_NAME . '. Please find your invoice below for the '
                . 'registration deposit. As soon as it reflects, your bidder number is activated and you can bid on any lot.',
            'Registration deposit',
            'Balance',
        ],
        default => [
            'Cash Deal invoice',
            'Thank you for your interest in buying before the auction. Please find your invoice below. Once the '
                . 'reservation amount reflects, the vehicle is taken off the auction and held for you.',
            'Reservation amount',
            'Balance before collection',
        ],
    };

    // The figures and the steps come from invoice_layout(), the same as the invoice page, so a
    // registration shows its deposit and bidder number and a Cash Deal invoice its reservation.
    $layout = invoice_layout(['created_at' => date('Y-m-d H:i:s'), 'status' => 'sent'] + $invoice);
    $heading = $layout['title'];
    $cell = 'padding:7px 14px 7px 0;border-top:1px solid #e3e8e5';
    $rows = '<tr><td style="' . $cell . ';color:#5f6b64">Invoice number</td><td style="' . $cell . ';text-align:right"><strong>'
        . e((string) ($invoice['invoice_number'] ?? '')) . '</strong></td></tr>'
        . '<tr><td style="' . $cell . ';color:#5f6b64">Date</td><td style="' . $cell . ';text-align:right">'
        . e(format_datetime($invoice['created_at'] ?? date('Y-m-d H:i:s'), 'j F Y')) . '</td></tr>';
    foreach ($layout['lines'] as [$label, $amount]) {
        if ($amount <= 0 && $label !== $layout['lines'][0][0]) {
            continue;
        }
        $rows .= '<tr><td style="' . $cell . ';color:#5f6b64">' . e((string) $label) . '</td>'
            . '<td style="' . $cell . ';text-align:right"><strong>' . e(format_rand($amount)) . '</strong></td></tr>';
    }

    $steps = '';
    foreach ($layout['steps'] as $step) {
        $steps .= '<li>' . e($step) . '</li>';
    }
    // A registration invoice to somebody who has the highest bid: their win, the calculation, and
    // that the bid becomes valid once this deposit reflects.
    $wonLot = null;
    if ($kind === 'deposit' && !empty($invoice['user_id'])) {
        $won = db()->prepare("SELECT v.id FROM vehicles v WHERE v.high_bidder_id = ? AND v.bid_count > 0
            AND (v.status = 'ended' OR (v.status = 'sold' AND COALESCE(v.sold_at, v.auction_ends_at) > NOW() - INTERVAL 30 DAY))
            ORDER BY v.auction_ends_at DESC LIMIT 1");
        $won->execute([(int) $invoice['user_id']]);
        $wonLot = ($wonId = (int) $won->fetchColumn()) ? find_vehicle(null, $wonId) : null;
    }
    $winBlock = $wonLot
        ? '<p>Congratulations — you are the highest bidder on the <strong>' . e(vehicle_title($wonLot)) . '</strong> at <strong>'
            . e(format_rand((float) ($wonLot['sold_price'] ?? $wonLot['current_bid']))) . '</strong>. <strong>Your bid becomes valid as soon as '
            . 'this registration deposit is paid</strong>; we then confirm your win and send the invoice for the vehicle.</p>'
            . mail_win_charges((float) ($wonLot['sold_price'] ?? $wonLot['current_bid']))
        : '';
    $body = '<p>Dear ' . e(explode(' ', trim((string) $invoice['buyer_name']))[0] ?: 'Customer') . ',</p>'
        . $winBlock
        . '<p>' . e($intro) . '</p>'
        . '<table style="width:100%;border-collapse:collapse;margin:8px 0 4px">' . $rows . '</table>'
        . '<p style="margin:18px 0;padding:18px;background:#e9eaf6;border-radius:10px;text-align:center">'
        . '<span style="display:block;color:#5f6b64;font-size:13px;text-transform:uppercase;letter-spacing:2px">'
        . e($layout['due_label']) . '</span>'
        . '<strong style="font-size:28px;color:#0d1270">' . e(format_rand($layout['pay_now'])) . '</strong>'
        . '<span style="display:block;margin-top:6px;color:#5f6b64;font-size:13px">Payment reference: <strong>'
        . e(invoice_payment_reference($invoice)) . '</strong> · Invoice ' . e((string) ($invoice['invoice_number'] ?? '')) . '</span></p>'
        . (($refundNote = invoice_refund_note($invoice)) !== '' ? '<p style="margin:0 0 16px;padding:12px 14px;background:#fdf6e3;border-left:4px solid #c9a24b;border-radius:6px"><strong>' . e($refundNote) . '</strong></p>' : '')
        . ($invoice['expires_at'] ? '<p>' . e($layout['until']) . ' <strong>'
            . e(format_datetime($invoice['expires_at'], 'j F Y')) . '</strong>.</p>' : '')
        . (trim((string) ($invoice['notes'] ?? '')) !== ''
            ? '<p>' . nl2br(e((string) $invoice['notes'])) . '</p>' : '')
        . '<p><strong>What happens next</strong></p>'
        . '<ol style="padding-left:18px;margin-top:4px">' . $steps . '</ol>'
        . ($withBank ? mail_bank_block(invoice_payment_reference($invoice)) : mail_verify_block(true))
        . '<p style="color:#5f6b64;font-size:13px">' . e($layout['note']) . '</p>'
        . '<p>Should you have any questions, please contact us on ' . e(COMPANY_PHONE_LINES) . ' or reply to this email.</p>';

    // The invoice as a PDF on the letterhead, attached, so the client can save, print or forward it.
    $files = [];
    if (!empty($invoice['id']) && !empty($invoice['access_token']) && function_exists('invoice_pdf')) {
        try {
            $files[] = [invoice_pdf($invoice, $withBank), invoice_pdf_name($invoice), 'application/pdf'];
        } catch (Throwable $e) {
            error_log('Invoice PDF for the email failed: ' . $e->getMessage());
        }
    }
    return mail_send((string) $invoice['buyer_email'], (string) $invoice['buyer_name'],
        $heading . ' ' . $invoice['invoice_number'] . ' — ' . SITE_NAME,
        mail_template($heading . ' ' . $invoice['invoice_number'], $body, 'Open my invoice', $link, $department),
        ['kind' => 'invoice', 'user_id' => !empty($invoice['user_id']) ? (int) $invoice['user_id'] : null,
         'vehicle_id' => !empty($invoice['vehicle_id']) ? (int) $invoice['vehicle_id'] : null,
         'reply_to' => mail_department_email($department), 'attachments' => $files]);
}

// ── In-house finance ──────────────────────────────────────────

/** A table of label/value rows, for the figures in a finance or Cash Deal email. */
function mail_rows(array $rows): string
{
    $html = '';
    foreach ($rows as $label => $value) {
        if (trim((string) $value) === '') {
            continue;
        }
        $html .= '<tr><td style="padding:5px 14px 5px 0;color:#5f6b64">' . e((string) $label) . '</td>'
            . '<td style="padding:5px 0;text-align:right"><strong>' . e((string) $value) . '</strong></td></tr>';
    }
    return $html === '' ? '' : '<table style="width:100%;border-collapse:collapse">' . $html . '</table>';
}

/** The line at the foot of every client finance email: follow up on WhatsApp, with their progress link filled in. */
function mail_finance_followup(array $app): string
{
    return '<p style="margin-top:16px;font-size:13px;color:#5f6b64">Waiting on us for longer than a working day? '
        . '<a href="' . e(finance_whatsapp_url($app)) . '" style="color:#128c4b;font-weight:700">Follow up on WhatsApp</a> '
        . '&mdash; your reference and progress link are filled in for you.</p>';
}

/** Someone asked for a VIN: why we do not publish VINs, and the verified ways to get one. */
function mail_vin_request(array $person, ?array $vehicle): bool
{
    $channels = '';
    foreach (vin_channels() as [, $title, $text]) {
        $channels .= '<li style="margin-bottom:6px"><strong>' . e($title) . '.</strong> ' . e($text) . '</li>';
    }
    $body = '<p>' . mail_finance_greeting((string) ($person['name'] ?? '')) . '</p>'
        . '<p>Thank you for asking about the VIN' . ($vehicle ? ' of the <strong>' . e(vehicle_title($vehicle)) . '</strong>' : '') . '. '
        . 'For the privacy and security of our vehicles and customers, <strong>we do not publish or send VINs to unverified enquiries</strong>.</p>'
        . '<p><strong>Why?</strong> A VIN in the wrong hands can be used for vehicle cloning — copying a genuine vehicle&rsquo;s VIN onto a stolen one — '
        . 'and can expose the details of current and previous owners. Some advertised vehicles are also not yet allocated as a specific unit, '
        . 'and verifying buyers first keeps scammers and identity thieves away from our records.</p>'
        . '<p style="margin-bottom:6px"><strong>A VIN can only be trusted when you receive it through one of these verified channels:</strong></p>'
        . '<ul style="padding-left:18px;margin-top:0">' . $channels . '</ul>'
        . '<p>A VIN obtained through any other channel should not be relied upon. You are always welcome to do a background check on our company: '
        . '<strong>Momentum Auctions (Pty) Ltd</strong>, registration no. ' . COMPANY_REG_NO . ', VAT no. ' . COMPANY_TAX_NO . '.</p>'
        . '<p>Our team will contact you to help you further, or call us on ' . e(COMPANY_PHONE_LINES) . '.</p>';
    return mail_send((string) ($person['email'] ?? ''), (string) ($person['name'] ?? ''), 'About the VIN you asked for — ' . SITE_NAME,
        mail_template('Why we don\'t share VINs online', $body, 'Read our VIN policy', absolute_url('vin-policy.php'), 'auction'),
        ['kind' => 'enquiry', 'vehicle_id' => $vehicle['id'] ?? null]);
}

/** A first name for a greeting, or "Client" when we have none. */
function mail_finance_greeting(string $name): string
{
    $first = trim(explode(' ', trim($name))[0] ?? '');
    return 'Dear ' . ($first !== '' ? e(nice_label($first)) : 'Client') . ',';
}

/**
 * The first reply to an in-house finance application.
 *
 * With a quotation (the client chose a vehicle and a start-up deposit on the site) it is the
 * quotation itself: the figures for every term, the approved 3-page PDF attached, and a link to
 * choose the monthly plan. The deposit invoice follows only once they have chosen and the office
 * has checked it. Without one, it acknowledges the application and lists the documents.
 */
function mail_finance_received(array $applicant, ?array $vehicle = null, ?array $stored = null): bool
{
    if (!mail_notify('finance')) {
        return false;
    }
    $name = (string) ($applicant['name'] ?? '');
    $documents = '';
    foreach (finance_documents() as [$label]) {
        $documents .= '<li style="margin-bottom:4px">' . e($label) . '</li>';
    }

    if ($stored === null) {
        $body = '<p>' . mail_finance_greeting($name) . '</p>'
            . '<p>Thank you for applying for in-house finance with ' . e(SITE_NAME)
            . ($vehicle ? ' on the <strong>' . e(vehicle_title($vehicle)) . '</strong>' : '') . '. '
            . 'Our finance team has your application and will send your personalised quotation, normally within one working day.</p>'
            . '<p><strong>Documents we will need</strong></p><ul style="padding-left:18px;margin-top:0">' . $documents . '</ul>'
            . '<p>Please send them only once your vehicle is confirmed, by replying to this email or on WhatsApp to ' . e(COMPANY_PHONE_LINES) . '.</p>';
        return mail_send((string) ($applicant['email'] ?? ''), $name, 'Your in-house finance application — ' . SITE_NAME,
            mail_template('Thank you for your application', $body, 'How in-house finance works', absolute_url('in-house-finance.php'), 'finance'),
            ['kind' => 'finance', 'vehicle_id' => $vehicle['id'] ?? null]);
    }

    $q = finance_quotation_data($stored, $vehicle, $name);
    $link = finance_inhouse_link($stored);
    $rate = rtrim(rtrim(number_format($q['rate'], 2, '.', ''), '0'), '.');
    $cell = 'padding:9px 10px;border-top:1px solid #e3e8e5;';
    $plans = '<table role="presentation" style="width:100%;border-collapse:collapse;font-size:14px">'
        . '<tr style="background:#14143b;color:#ffffff">'
        . '<th style="padding:9px 10px;text-align:left;font-size:12px">Term</th>'
        . '<th style="padding:9px 10px;text-align:right;font-size:12px">Est. monthly</th>'
        . '<th style="padding:9px 10px;text-align:right;font-size:12px">Total repayment</th>'
        . '<th style="padding:9px 10px"></th></tr>';
    foreach ($q['plans'] as $i => $p) {
        $plans .= '<tr style="background:' . ($i % 2 ? '#faf3e0' : '#ffffff') . '">'
            . '<td style="' . $cell . '"><strong>' . (int) $p['months'] . ' months</strong></td>'
            . '<td style="' . $cell . 'text-align:right;color:#14143b"><strong>R' . number_format($p['monthly'], 2, '.', ' ') . '</strong></td>'
            . '<td style="' . $cell . 'text-align:right;color:#5f6b64">' . e(format_rand($p['total'])) . '</td>'
            . '<td style="' . $cell . 'text-align:right"><a href="' . e(mail_track_link($link . '&m=' . (int) $p['months'], 'finance'))
            . '" style="color:#0d1270;font-weight:700;text-decoration:none">Choose&nbsp;&rarr;</a></td></tr>';
    }
    $plans .= '</table>';

    $counter = $stored['counter'] ?? null;
    $body = '<p>' . mail_finance_greeting($name) . '</p>'
        . ($counter
            ? '<p>Thank you for your in-house finance application on the <strong>' . e($q['vehicle']) . '</strong>. We are not able to approve a start-up deposit of '
              . e(format_rand((float) $counter['from'])) . ' on this vehicle, but we <strong>can approve it with a deposit of ' . e(format_rand($q['deposit'])) . '</strong>. '
              . 'Our letter and your updated quotation are attached.</p>' . ($counter['note'] !== '' ? '<p>' . nl2br(e((string) $counter['note'])) . '</p>' : '')
              . '<p>A bigger deposit also means a lower monthly payment. If it suits you, simply choose your monthly payment below.</p>'
            : '<p>Thank you for applying for in-house finance with ' . e(SITE_NAME) . '. Please find attached your personalised '
              . 'quotation for the <strong>' . e($q['vehicle']) . '</strong>, based on your start-up deposit of '
              . '<strong>' . e(format_rand($q['deposit'])) . '</strong>. Your deposit is subject to approval by our finance team.</p>')
        . '<div style="margin:18px 0;padding:14px 16px;background:#faf3e0;border:1px solid #c9a24b;border-radius:8px">'
        . mail_rows([
            'Quotation number' => $q['number'],
            'Vehicle'          => $q['vehicle'],
            'Cash Deal price'    => format_rand($q['price']),
            'Your deposit'     => format_rand($q['deposit']),
            'Amount financed'  => format_rand($q['financed']),
            'Interest rate'    => $rate . '% p.a., compounded monthly',
        ]) . '</div>'
        . '<p style="margin-bottom:8px"><strong>Your repayment options</strong></p>'
        . $plans
        . '<p style="margin-top:20px"><strong>Your next step: choose your monthly payment.</strong> Press the button below (or '
        . '&ldquo;Choose&rdquo; next to a term), or simply reply with the term you prefer. Once you have chosen, our finance '
        . 'team confirms the vehicle is still available and sends your deposit invoice.</p>'
        . MAIL_MORE . '<div style="font-size:14px;line-height:1.6">'
        . '<p style="margin:0 0 6px"><strong>Documents to finalise your application</strong></p>'
        . '<ul style="padding-left:18px;margin-top:0">' . $documents . '</ul>'
        . '<p style="margin:0 0 14px">Upload them securely on your finance page (the button above), together with your proof of payment '
        . 'once you have paid the deposit. Never send them to anyone who contacts you claiming to be from us.</p>'
        . '<p style="margin:0;padding:12px 14px;background:#f2f4f3;border-radius:8px;font-size:13px;color:#5f6b64">'
        . 'No credit, ITC or bureau checks. Figures are estimates and exclude licensing, delivery and auction fees; they are '
        . 'confirmed in writing before you sign. Finance applies only while the vehicle has no bids. Pay only into the '
        . 'account on your official invoice &mdash; if in doubt, call us on ' . e(COMPANY_PHONE_LINES) . ' first.</p></div>';

    $body .= mail_finance_followup(['name' => $name, 'details' => ['quote' => $stored]]);
    $pdf = [];
    try {
        $pdf[] = [finance_quotation_pdf($q), finance_quotation_filename($q), 'application/pdf'];
    } catch (Throwable $e) {
        error_log('Finance quotation PDF failed: ' . $e->getMessage());   // the email still goes, with the link
    }
    if ($counter) {   // the deposit letter goes with the updated quotation
        try {
            $pdf[] = [finance_counter_pdf($applicant + ['details' => ['quote' => $stored]]), 'Momentum In-House Finance - Deposit Letter.pdf', 'application/pdf'];
        } catch (Throwable $e) {
            error_log('Finance deposit letter failed: ' . $e->getMessage());
        }
    }
    return mail_send((string) ($applicant['email'] ?? ''), $name,
        ($counter ? 'Your updated finance quotation — deposit ' . format_rand($q['deposit']) . ' · ' : 'Your finance quotation ' . $q['number'] . ' · ') . $q['vehicle'],
        mail_template($counter ? 'A deposit we can approve' : 'Your personalised finance quotation', $body, 'Choose my monthly payment', $link, 'finance'),
        ['kind' => 'finance', 'vehicle_id' => $vehicle['id'] ?? null, 'attachments' => $pdf]);
}

/** The office declined an in-house finance application: polite, with the reason and other ways to buy. */
function mail_finance_declined(array $app): bool
{
    if (!mail_notify('finance')) {
        return false;
    }
    $d = $app['details'];
    $vehicle = (string) ($d['quote']['vehicle'] ?? 'the vehicle');
    $note = trim((string) ($d['decline_note'] ?? ''));
    $body = '<p>' . mail_finance_greeting((string) $app['name']) . '</p>'
        . '<p>Thank you for your in-house finance application on the <strong>' . e($vehicle) . '</strong>. We are sorry — we are not able to approve it this time. Our letter is attached.'
        . ($note !== '' ? '</p><p>' . nl2br(e($note)) : '') . '</p>'
        . '<p>You are welcome to apply again with a bigger start-up deposit or on another vehicle, or to buy the auction way: register as a bidder, view on a '
        . e(viewing_day_name()) . ' at our auction warehouse, and bid.</p>';
    // Gently: vehicles their deposit does cover. Only when there are some.
    $fits = function_exists('finance_budget_suggestions')
        ? finance_budget_suggestions((float) ($d['quote']['deposit'] ?? 0), (int) ($d['quote']['vehicle_id'] ?? 0), (float) ($d['quote']['price'] ?? 0)) : [];
    if ($fits) {
        $body .= '<p style="margin-bottom:6px"><strong>Vehicles your deposit of ' . e(format_rand((float) $d['quote']['deposit'])) . ' can start on</strong> (if you would like to look, no obligation):</p><ul style="padding-left:18px;margin-top:0">';
        foreach ($fits as $v) {
            $body .= '<li style="margin-bottom:4px"><a href="' . e(absolute_url('vehicle.php') . '?slug=' . rawurlencode((string) $v['slug'])) . '" style="color:#0d1270;font-weight:700">' . e(vehicle_title($v)) . '</a> &middot; ' . e(format_rand((float) $v['finance_price'])) . '</li>';
        }
        $body .= '</ul><p style="font-size:13px;color:#5f6b64">Every application is subject to approval by our finance team.</p>';
    }
    $files = [];
    try {
        $files[] = [finance_decline_pdf($app), 'Momentum In-House Finance - Letter of Decline.pdf', 'application/pdf'];
    } catch (Throwable $e) {
        error_log('Finance decline letter failed: ' . $e->getMessage());
    }
    return mail_send((string) $app['email'], (string) $app['name'], 'About your finance application — ' . $vehicle,
        mail_template('About your finance application', $body, 'See vehicles on finance', absolute_url('in-house-finance.php') . '#apply', 'finance'),
        ['kind' => 'finance', 'vehicle_id' => $d['quote']['vehicle_id'] ?? null, 'attachments' => $files]);
}

/** The client chose a monthly plan: a short thank-you, and a note to the finance office to prepare the invoice. */
function mail_finance_plan_chosen(array $application, ?array $vehicle): void
{
    if (!mail_notify('finance')) {
        return;
    }
    $d = $application['details'];
    $stored = $d['quote'];
    $choice = $d['choice'];
    $title = $vehicle ? vehicle_title($vehicle) : (string) ($stored['vehicle'] ?? 'your vehicle');
    $monthly = 'R' . number_format((float) $choice['monthly'], 2, '.', ' ');
    $rows = mail_rows([
        'Quotation number' => $stored['number'],
        'Vehicle'          => $title,
        'Deposit'          => format_rand($stored['deposit']),
        'Term'             => (int) $choice['months'] . ' months',
        'Est. monthly'     => $monthly,
    ]);
    $body = '<p>' . mail_finance_greeting((string) $application['name']) . '</p>'
        . '<p>Thank you &mdash; we have your choice. Our finance team will confirm the vehicle is still available and '
        . 'send your invoice for the <strong>' . e(format_rand($stored['deposit'])) . '</strong> deposit, normally within one working day.</p>'
        . $rows
        . '<p style="margin-top:16px">Please pay only into the bank account printed on that invoice. Want a different term? '
        . 'You can change it on your quotation page until the invoice is sent.</p>';
    $body .= mail_finance_followup($application);
    mail_send((string) $application['email'], (string) $application['name'], 'We have your choice: ' . (int) $choice['months'] . ' months · ' . $stored['number'],
        mail_template('Thank you — your plan is noted', $body, 'View my quotation', finance_inhouse_link($stored), 'finance'),
        ['kind' => 'finance', 'vehicle_id' => $vehicle['id'] ?? null]);

    $office = '<p><strong>' . e((string) $application['name']) . '</strong> chose a plan on their in-house finance quotation. '
        . 'Prepare and check the deposit invoice, then send it.</p>'
        . mail_rows(['Phone' => (string) $application['phone'], 'Email' => (string) $application['email']]) . $rows
        . ($vehicle && (int) ($vehicle['bid_count'] ?? 0) > 0 ? '<p style="color:#b42318"><strong>Note: this lot has taken a bid since.</strong></p>' : '');
    mail_send((string) (mail_config()['finance'] ?: mail_config()['admin']), SITE_NAME . ' finance', 'Plan chosen: ' . $title . ' · ' . (int) $choice['months'] . ' months',
        mail_template('A finance client chose a plan', $office, 'Prepare the deposit invoice',
            absolute_url('admin/enquiries.php') . '?id=' . (int) $application['id'] . '#draft-invoice'),
        ['kind' => 'enquiry', 'vehicle_id' => $vehicle['id'] ?? null, 'reply_to' => (string) $application['email']]);
}

/** Step 3: the approval letter (PDF attached), once the start-up deposit is in, with the link to book a viewing. */
function mail_finance_approval(array $app, ?array $vehicle): bool
{
    if (!mail_notify('finance')) {
        return false;
    }
    ['q' => $q, 'a' => $a] = finance_approval_data($app, $vehicle);
    $link = finance_inhouse_link($app['details']['quote']) . '#viewing';
    $body = '<p>' . mail_finance_greeting((string) $app['name']) . '</p>'
        . '<p><strong>Congratulations &mdash; your in-house finance is approved.</strong> We have received your start-up deposit of '
        . '<strong>' . e(format_rand($q['deposit'])) . '</strong>, and the <strong>' . e($q['vehicle']) . '</strong> is now held in your name '
        . 'while we finalise your agreement. Your approval letter is attached.</p>'
        . '<div style="margin:18px 0;padding:14px 16px;background:#faf3e0;border:1px solid #c9a24b;border-radius:8px">'
        . mail_rows([
            'Approval reference' => $a['number'],
            'Vehicle'            => $q['vehicle'],
            'Deposit received'   => format_rand($q['deposit']),
            'Amount financed'    => format_rand($q['financed']),
            'Repayment term'     => $a['months'] . ' months',
            'Monthly instalment' => 'R' . number_format($a['monthly'], 2, '.', ' ') . ' (estimate)',
        ]) . '</div>'
        . ($a['code'] !== '' ? '<p style="margin:20px 0;padding:18px;background:#e9eaf6;border-radius:10px;text-align:center">'
            . '<span style="display:block;color:#5f6b64;font-size:12px;letter-spacing:2px;text-transform:uppercase">Your Buyer&rsquo;s Code</span>'
            . '<strong style="font-size:32px;letter-spacing:8px;color:#0d1270">' . e($a['code']) . '</strong>'
            . '<span style="display:block;color:#5f6b64;font-size:13px;margin-top:6px">Your gate pass for the viewing. Keep it private &mdash; we never ask for it by phone.</span></p>' : '')
        . '<p><strong>Your next step: book your viewing and test drive.</strong> Choose a date and time that suits you and we will '
        . 'confirm it, or offer you the nearest open slots. Finance viewings take place at our head office, ' . e(COMPANY_HEAD_OFFICE) . '.</p>'
        . MAIL_MORE . '<div style="font-size:14px;line-height:1.6">'
        . '<p style="margin:0 0 6px"><strong>On the day, bring</strong></p>'
        . '<ul style="padding-left:18px;margin-top:0"><li>Your ID and driver&rsquo;s licence</li><li>Your six-digit Buyer&rsquo;s Code &mdash; no code, no entry</li>'
        . '<li>Any documents you have not yet uploaded on your finance page</li></ul></div>';
    $body .= mail_finance_followup($app);
    $files = [];
    try {
        $files[] = [finance_approval_pdf($app, $vehicle), 'Momentum Finance Approval - ' . trim((string) preg_replace('~[^A-Za-z0-9 .\-]+~', '', $q['vehicle'])) . '.pdf', 'application/pdf'];
    } catch (Throwable $e) {
        error_log('Approval letter PDF failed: ' . $e->getMessage());
    }
    return mail_send((string) $app['email'], (string) $app['name'], 'Finance approved: ' . $q['vehicle'] . ' — book your viewing',
        mail_template('Your finance is approved', $body, 'Book my viewing', $link, 'finance'),
        ['kind' => 'finance', 'vehicle_id' => $vehicle['id'] ?? null, 'attachments' => $files]);
}

/** Tells the finance office a client asked for a viewing time, or accepted one of the slots offered. */
function mail_finance_viewing_office(array $app, string $what): void
{
    $v = $app['details']['viewing'] ?? [];
    $title = (string) ($app['details']['quote']['vehicle'] ?? 'vehicle');
    $when = finance_viewing_label((string) ($v['date'] ?? ''), (string) ($v['time'] ?? ''));
    $body = '<p><strong>' . e((string) $app['name']) . '</strong> '
        . ($what === 'accepted' ? 'accepted the slot you offered &mdash; it is confirmed.' : 'asked for a ' . e(handover_noun($v)) . '. Approve it, or suggest open slots.') . '</p>'
        . mail_rows(['When' => $when, 'Where' => handover_where($v), 'Charge' => handover_fee_label($v), 'Vehicle' => $title, 'Phone' => (string) $app['phone'], 'Email' => (string) $app['email']])
        . (!empty($v['note']) ? '<p style="padding:10px;background:#f3f5f3;border-radius:8px">' . nl2br(e((string) $v['note'])) . '</p>' : '');
    mail_send((string) (mail_config()['finance'] ?: mail_config()['admin']), SITE_NAME . ' finance',
        ($what === 'accepted' ? 'Viewing confirmed: ' : 'Viewing requested: ') . $app['name'] . ' · ' . $when,
        mail_template($what === 'accepted' ? 'Viewing confirmed by the client' : 'A finance client asked for a viewing', $body,
            'Open finance applications', absolute_url('admin/finance.php') . '#applications'),
        ['kind' => 'enquiry', 'reply_to' => (string) $app['email']]);
}

/** Tells the client the office confirmed their viewing, or offers open slots to choose from. */
function mail_finance_viewing_client(array $app): bool
{
    if (!mail_notify('finance')) {
        return false;
    }
    $v = $app['details']['viewing'] ?? [];
    $title = (string) ($app['details']['quote']['vehicle'] ?? 'your vehicle');
    $link = finance_inhouse_link($app['details']['quote']) . '#viewing';
    $note = trim((string) ($v['office_note'] ?? ''));
    if (($v['status'] ?? '') === 'offered') {
        $list = '';
        foreach ($v['slots'] ?? [] as [$d, $t]) {
            $list .= '<li style="margin-bottom:4px"><strong>' . e(finance_viewing_label((string) $d, (string) $t)) . '</strong></li>';
        }
        $body = '<p>' . mail_finance_greeting((string) $app['name']) . '</p>'
            . '<p>Thank you for booking your viewing of the <strong>' . e($title) . '</strong>. Unfortunately the time you asked for is not available, '
            . 'but these slots are open:</p><ul style="padding-left:18px">' . $list . '</ul>'
            . ($note !== '' ? '<p>' . nl2br(e($note)) . '</p>' : '')
            . '<p>Please choose the one that suits you (or suggest another) using the button below.</p>';
        $body .= mail_finance_followup($app);
        return mail_send((string) $app['email'], (string) $app['name'], 'Please choose your viewing time — ' . $title,
            mail_template('Choose your viewing time', $body, 'Choose a viewing time', $link, 'finance'),
            ['kind' => 'finance']);
    }
    $when = finance_viewing_label((string) ($v['date'] ?? ''), (string) ($v['time'] ?? ''));
    $body = '<p>' . mail_finance_greeting((string) $app['name']) . '</p>'
        . '<p>Your ' . e(handover_noun($v)) . ' is <strong>confirmed</strong>.</p>'
        . '<div style="margin:16px 0;padding:14px 16px;background:#e9eaf6;border-radius:8px">'
        . mail_rows(['When' => $when, 'Vehicle' => $title, 'Where' => handover_where($v), 'Charge' => handover_fee_label($v)]) . '</div>'
        . ($note !== '' ? '<p>' . nl2br(e($note)) . '</p>' : '')
        . (($v['how'] ?? 'viewing') === 'viewing' ? '<p><strong>Please bring</strong> your ID, your driver&rsquo;s licence and your six-digit Buyer&rsquo;s Code. ' : (handover_days($v) !== '' ? '<p>' . e(handover_days($v)) . '</p>' : '') . '<p>Have your ID and your six-digit Buyer&rsquo;s Code ready — we hand the vehicle over only against the code. ')
        . 'If you need to change the time, call us on ' . e(COMPANY_PHONE_LINES) . ' or reply to this email.</p>';
    return mail_send((string) $app['email'], (string) $app['name'], 'Viewing confirmed: ' . $when,
        mail_template('Your viewing is confirmed', $body, 'View my finance', $link, 'finance'),
        ['kind' => 'finance']);
}

/** Tells the finance office a client uploaded a document — proof of payment first and foremost. */
function mail_finance_doc_office(array $app, string $kind): void
{
    $label = FINANCE_DOCS[$kind][0] ?? $kind;
    $sum = finance_doc_summary($app['details']);
    $isPayment = $kind === 'payment';
    $body = '<p><strong>' . e((string) $app['name']) . '</strong> uploaded their <strong>' . e($label) . '</strong>'
        . ' for the ' . e((string) ($app['details']['quote']['vehicle'] ?? 'vehicle')) . '.</p>'
        . ($isPayment ? '<p style="padding:12px 14px;background:#fff7e0;border-radius:8px"><strong>Check the bank first.</strong> When the '
            . e(format_rand((float) ($app['details']['quote']['deposit'] ?? 0))) . ' deposit has reflected, mark the invoice paid '
            . '(or press <em>Deposit paid → approve</em>) and the approval letter goes out.</p>' : '')
        . mail_rows(['Documents received' => $sum['received'] . ' of ' . $sum['total'], 'Accepted so far' => (string) $sum['ok'],
            'Phone' => (string) $app['phone'], 'Email' => (string) $app['email']]);
    mail_send((string) (mail_config()['finance'] ?: mail_config()['admin']), SITE_NAME . ' finance',
        ($isPayment ? 'Proof of payment uploaded: ' : 'Finance document uploaded: ') . $app['name'] . ' · ' . $label,
        mail_template($isPayment ? 'Proof of payment uploaded' : 'A finance document was uploaded', $body,
            'Review the documents', absolute_url('admin/finance.php') . '#applications'),
        ['kind' => 'enquiry', 'reply_to' => (string) $app['email']]);
}

/** Asks the client for a document again, with the office's reason. */
function mail_finance_doc_redo(array $app, string $kind): bool
{
    if (!mail_notify('finance')) {
        return false;
    }
    $doc = $app['details']['docs'][$kind] ?? [];
    $label = FINANCE_DOCS[$kind][0] ?? $kind;
    $body = '<p>' . mail_finance_greeting((string) $app['name']) . '</p>'
        . '<p>Thank you for uploading your <strong>' . e($label) . '</strong>. Unfortunately we need it again'
        . (trim((string) ($doc['note'] ?? '')) !== '' ? ':</p><p style="padding:12px 14px;background:#fff7e0;border-radius:8px">' . nl2br(e((string) $doc['note'])) . '</p>' : '.</p>')
        . '<p>Please upload a new copy on your finance page &mdash; a clear photo or PDF where every corner is visible works best.</p>';
    $body .= mail_finance_followup($app);
    return mail_send((string) $app['email'], (string) $app['name'], 'Please upload again: ' . $label . ' — ' . SITE_NAME,
        mail_template('One document needs another look', $body, 'Upload it again', finance_inhouse_link($app['details']['quote']) . '#documents', 'finance'),
        ['kind' => 'finance']);
}

/**
 * The quotation itself: approved with the figures over every term we offer, or declined
 * with the reason put plainly enough that the customer knows what would change it.
 */
function mail_finance_quote(array $applicant, array $quote, ?array $vehicle = null, string $note = ''): bool
{
    if (!mail_notify('finance')) {
        return false;
    }
    $name = (string) ($applicant['name'] ?? '');
    $first = explode(' ', trim($name))[0] ?: 'there';

    if (!$quote['approved']) {
        $body = '<p>Hi ' . e($first) . ',</p>'
            . '<p>Thank you for asking us about in-house finance'
            . ($vehicle ? ' on the <strong>' . e(vehicle_title($vehicle)) . '</strong>' : '') . '.</p>'
            . '<p><strong>' . e($quote['headline']) . '.</strong> ' . e($quote['reason']) . '</p>'
            . ($note !== '' ? '<p>' . nl2br(e($note)) . '</p>' : '')
            . '<p>This is not a credit record of any kind and it does not count against you anywhere — '
            . 'it is simply how we lend against the vehicle. Call us on ' . e(COMPANY_PHONE_LINES)
            . ' and we will go through what else is in the yard.</p>';

        return mail_send((string) ($applicant['email'] ?? ''), $name,
            'About your finance application — ' . SITE_NAME,
            mail_template('Your finance application', $body, 'See what else is on auction',
                absolute_url('inventory.php'), 'finance'),
            ['kind' => 'finance', 'vehicle_id' => $vehicle['id'] ?? null]);
    }

    $terms = '<table style="width:100%;border-collapse:collapse;margin-top:8px">'
        . '<tr style="background:#e9eaf6">'
        . '<th style="padding:7px 10px;text-align:left;font-size:13px">Term</th>'
        . '<th style="padding:7px 10px;text-align:right;font-size:13px">Monthly</th>'
        . '<th style="padding:7px 10px;text-align:right;font-size:13px">Total repayable</th></tr>';
    foreach ($quote['terms'] as $term) {
        $terms .= '<tr><td style="padding:7px 10px;border-top:1px solid #e3e8e5">'
            . (int) $term['months'] . ' months</td>'
            . '<td style="padding:7px 10px;border-top:1px solid #e3e8e5;text-align:right"><strong>'
            . e(format_rand($term['monthly'])) . '</strong></td>'
            . '<td style="padding:7px 10px;border-top:1px solid #e3e8e5;text-align:right;color:#5f6b64">'
            . e(format_rand($term['total'])) . '</td></tr>';
    }
    $terms .= '</table>';

    $documents = '';
    foreach (finance_documents() as [$label, $why]) {
        $documents .= '<li style="margin-bottom:5px"><strong>' . e($label) . '</strong> — '
            . '<span style="color:#5f6b64">' . e($why) . '</span></li>';
    }

    $body = '<p>Hi ' . e($first) . ',</p>'
        . '<p>Good news — <strong>' . e($quote['headline']) . '</strong>'
        . ($vehicle ? ' on the <strong>' . e(vehicle_title($vehicle)) . '</strong>' : '') . '.</p>'
        . mail_rows([
            'Quotation'       => $quote['number'],
            'Vehicle'         => $vehicle ? vehicle_title($vehicle) : '',
            'Purchase price'  => format_rand($quote['price']),
            'Deposit'         => format_rand($quote['deposit']),
            'Amount financed' => format_rand($quote['financed']),
            'Interest rate'   => rtrim(rtrim(number_format($quote['rate'], 2, '.', ''), '0'), '.') . '% a year',
        ])
        . '<p style="margin-top:18px"><strong>What it comes to each month</strong></p>'
        . $terms
        . ($note !== '' ? '<p style="margin-top:16px">' . nl2br(e($note)) . '</p>' : '')
        . '<p style="margin-top:18px;padding:14px;background:#fff7e0;border-radius:8px">'
        . 'This quotation holds until <strong>' . e(format_datetime($quote['valid_until'], 'j F Y')) . '</strong>. '
        . 'Vehicles on auction sell quickly, so tell us early if you want it held.</p>'
        . '<p style="margin-top:18px"><strong>To finalise it, send us:</strong></p>'
        . '<ul style="padding-left:18px">' . $documents . '</ul>'
        . '<p style="color:#5f6b64;font-size:13px;margin-top:18px">Approved in principle, subject to the paperwork '
        . 'above and to a signed agreement. The figures are an estimate: they exclude licensing, delivery and '
        . 'any auction fees, and they are confirmed in writing before you sign.</p>';

    return mail_send((string) ($applicant['email'] ?? ''), $name,
        'Your finance quotation ' . $quote['number'] . ' — ' . SITE_NAME,
        mail_template('Finance quotation ' . $quote['number'], $body,
            $vehicle ? 'View the vehicle' : 'See our stock',
            $vehicle ? absolute_url('vehicle.php') . '?slug=' . rawurlencode((string) $vehicle['slug'])
                     : absolute_url('inventory.php'), 'finance'),
        ['kind' => 'finance', 'vehicle_id' => $vehicle['id'] ?? null]);
}

/**
 * Step two of in-house finance: the approval deposit.
 *
 * The quotation tells somebody what the vehicle would cost them a month. This asks them
 * to commit, and it is deliberately a separate message — the first one is a decision to
 * think about, this one is an invoice to pay, and running the two together got them
 * confused with one another.
 *
 * The deposit is not an extra charge. It comes off the price, which this says in as many
 * words, because that is the question the office is asked every time.
 */
function mail_finance_deposit(array $applicant, array $quote, ?array $vehicle = null, array $options = []): bool
{
    if (!mail_notify('finance')) {
        return false;
    }
    $name = (string) ($applicant['name'] ?? '');
    $dueDays = max(1, (int) ($options['due_days'] ?? 7));
    $reference = trim((string) ($options['reference'] ?? ''));
    $note = trim((string) ($options['note'] ?? ''));
    $deposit = (float) ($options['deposit'] ?? $quote['deposit']);

    $banking = bank_details() !== [] ? mail_rows(bank_details() + [
        'Reference'      => payment_reference($name) ?: ($reference !== '' ? $reference : $quote['number']),
    ]) : '<p>Call us on ' . e(COMPANY_PHONE_LINES) . ' and we will send you the banking details.</p>';

    $steps = [
        ['You pay the approval deposit', 'The figure below, by EFT, within ' . $dueDays . ' days.'],
        ['Your application is finalised', 'Once it reflects we finalise the paperwork and send you a six-digit '
            . 'Buyer&rsquo;s Code confirming your vehicle and your appointment.'],
        ['You come and drive it', 'Bring your Buyer&rsquo;s Code, your ID and your licence. Inspect it on your own '
            . 'terms, at our warehouse, before anything is signed.'],
        ['You sign and drive away', 'We sign the agreement, settle the balance against the finance, and the vehicle '
            . 'is yours.'],
    ];
    $stepsHtml = '';
    foreach ($steps as $i => [$heading, $detail]) {
        $stepsHtml .= '<tr><td style="padding:9px 12px 9px 0;vertical-align:top;width:30px">'
            . '<span style="display:inline-block;width:24px;height:24px;border-radius:50%;background:#0d1270;'
            . 'color:#fff;text-align:center;line-height:24px;font-weight:700;font-size:13px">' . ($i + 1) . '</span></td>'
            . '<td style="padding:9px 0"><strong>' . $heading . '</strong><br>'
            . '<span style="color:#5f6b64">' . $detail . '</span></td></tr>';
    }

    $body = '<p>Hi ' . e(explode(' ', trim($name))[0] ?: 'there') . ',</p>'
        . '<p>Your finance on the <strong>' . ($vehicle ? e(vehicle_title($vehicle)) : 'vehicle')
        . '</strong> is approved in principle. To hold it and finalise the application, here is your '
        . 'approval deposit.</p>'
        . mail_rows([
            'Quotation'      => $quote['number'],
            'Vehicle'        => $vehicle ? vehicle_title($vehicle) : '',
            'Purchase price' => format_rand($quote['price']),
        ])
        . '<p style="margin:18px 0;padding:18px;background:#e9eaf6;border-radius:10px;text-align:center">'
        . '<span style="display:block;color:#5f6b64;font-size:13px;text-transform:uppercase;letter-spacing:2px">'
        . 'Approval deposit</span>'
        . '<strong style="font-size:28px;color:#0d1270">' . e(format_rand($deposit)) . '</strong>'
        . '<span style="display:block;margin-top:6px;color:#5f6b64;font-size:13px">'
        . 'Due within ' . $dueDays . ' days</span></p>'
        . '<p style="padding:12px 14px;background:#fff7e0;border-radius:8px"><strong>This is not an extra cost.</strong> '
        . 'It comes off the purchase price, which leaves <strong>'
        . e(format_rand(max(0, $quote['price'] - $deposit))) . '</strong> on the finance agreement.</p>'
        . '<p style="margin-top:18px"><strong>What happens next</strong></p>'
        . '<table style="width:100%;border-collapse:collapse">' . $stepsHtml . '</table>'
        . '<p style="margin-top:18px"><strong>Where to pay</strong></p>'
        . $banking
        . mail_verify_block(bank_details() !== [])
        . ($note !== '' ? '<p style="margin-top:16px">' . nl2br(e($note)) . '</p>' : '')
        . '<p style="color:#5f6b64;font-size:13px;margin-top:18px">Sold voetstoots — as it stands, with whatever '
        . 'faults it has, which is why we want you to inspect it yourself before you sign. Your deposit is '
        . 'refundable until you sign the agreement.</p>';

    return mail_send((string) ($applicant['email'] ?? ''), $name,
        'Your approval deposit for ' . $quote['number'] . ' — ' . SITE_NAME,
        mail_template('Finance approval deposit', $body, 'How in-house finance works',
            absolute_url('in-house-finance.php'), 'finance'),
        ['kind' => 'finance', 'vehicle_id' => $vehicle['id'] ?? null]);
}

// ── Cash Deal requests (includes/buy-now.php) ─────────────────

/** The five Cash Deal steps for an email, with the current one in bold. */
function mail_buynow_steps(int $current): string
{
    $steps = ['Request', 'Approval', 'Commitment payment', 'Buyer\'s Code &amp; test drive', 'Your decision'];
    $html = '<table role="presentation" style="width:100%;border-collapse:collapse;margin:14px 0"><tr>';
    foreach ($steps as $i => $label) {
        $n = $i + 1;
        $bg = $n < $current ? '#e6f4ea' : ($n === $current ? '#14143b' : '#f2f4f3');
        $fg = $n === $current ? '#ffffff' : ($n < $current ? '#12125e' : '#6f8277');
        $html .= '<td style="padding:7px 4px;background:' . $bg . ';color:' . $fg . ';font-size:11px;text-align:center;border:2px solid #fff;font-weight:700">'
            . $n . '. ' . $label . '</td>';
    }
    return $html . '</tr></table>';
}

function mail_buynow_followup(array $app): string
{
    $wa = whatsapp_url('Hi ' . SITE_NAME . ', I am following up on my Cash Deal request for the ' . ($app['details']['bn']['vehicle'] ?? 'vehicle')
        . '. Name: ' . $app['name'] . '. My link: ' . buynow_link($app));
    return '<p style="margin-top:16px;font-size:13px;color:#5f6b64">Waiting on us for longer than a working day? '
        . '<a href="' . e($wa) . '" style="color:#128c4b;font-weight:700">Follow up on WhatsApp</a> — your link is filled in for you.</p>';
}

/** Step 1: we have your request — what happens next, in short. */
function mail_buynow_received(array $app, ?array $vehicle): bool
{
    if (!mail_notify('pre_auction')) {
        return false;
    }
    $bn = $app['details']['bn'];
    $f = buynow_figures($bn);
    $v = $app['details']['viewing'] ?? [];
    $body = '<p>' . mail_finance_greeting((string) $app['name']) . '</p>'
        . '<p>Thank you for your Cash Deal request on the <strong>' . e((string) $bn['vehicle']) . '</strong> — a great deal, and nobody can outbid you once it is yours.</p>'
        . mail_buynow_steps(2)
        . '<div style="margin:14px 0;padding:14px 16px;background:#faf3e0;border:1px solid #c9a24b;border-radius:8px">'
        . mail_rows(['Cash Deal price' => format_rand($f['price']), 'Commitment you asked for' => (int) $bn['percent'] . '% — ' . format_rand(buynow_money($f['price'], (int) $bn['percent'])),
            'Time you asked for' => !empty($v['date']) ? finance_viewing_label((string) $v['date'], (string) $v['time']) . ' — not booked yet; we confirm it after your Buyer\'s Code' : '']) . '</div>'
        . '<p><strong>Your commitment letter is attached.</strong> Please read it, then <strong>confirm on your Cash Deal page</strong> that you understand it and are going ahead, '
        . 'and give the details security needs for your gate pass. Buyers who confirm are approved first — the first to pay their commitment gets the vehicle.</p>'
        . '<p>Our team approves your commitment (or suggests one we can approve), normally within one working day. Once you have confirmed and we have approved, '
        . 'your invoice comes straight to you. Nothing is payable until then. Not ready to pay a commitment? You can also register and bid at auction — the link is on your page.</p>'
        . '<p style="padding:12px 14px;background:#f2f4f3;border-radius:8px;font-size:14px">Your commitment is <strong>not an extra cost</strong> — it comes off the price. '
        . 'After your inspection and test drive you choose: pay the balance, or ask for it back.</p>'
        . mail_buynow_followup($app);
    $files = [];
    try {
        $files[] = [buynow_letter_pdf($app, $vehicle), 'Momentum Cash Deal Commitment Letter - ' . trim((string) preg_replace('~[^A-Za-z0-9 .\-]+~', '', (string) $bn['vehicle'])) . '.pdf', 'application/pdf'];
    } catch (Throwable $e) {
        error_log('Cash Deal letter PDF failed: ' . $e->getMessage());
    }
    return mail_send((string) $app['email'], (string) $app['name'], 'Your Cash Deal request — please confirm — ' . $bn['vehicle'],
        mail_template('We have your Cash Deal request', $body, 'Read and confirm', buynow_link($app) . '#confirm', 'pre_auction'),
        ['kind' => 'pre_auction', 'vehicle_id' => $vehicle['id'] ?? null, 'attachments' => $files]);
}

/** Step 2: approved (letter attached, invoice to follow), a suggested percentage (letter attached), or declined. */
function mail_buynow_decision(array $app, ?array $vehicle): bool
{
    if (!mail_notify('pre_auction')) {
        return false;
    }
    $bn = $app['details']['bn'];
    $f = buynow_figures($bn);
    $note = trim((string) ($bn['office_note'] ?? ''));
    $link = buynow_link($app);
    if ($bn['status'] === 'declined') {
        $body = '<p>' . mail_finance_greeting((string) $app['name']) . '</p><p>Thank you for your Cash Deal request on the <strong>' . e((string) $bn['vehicle'])
            . '</strong>. We are sorry — we are unable to approve it this time.' . ($note !== '' ? '</p><p>' . nl2br(e($note)) : '') . '</p>'
            . '<p>We are sorry for the disappointment. Our letter is attached, with the other ways you can still buy: bid on it at auction (previews every '
            . e(viewing_day_name()) . ' at our auction warehouse), choose another Cash Deal vehicle, or apply for in-house finance. No commitment was charged — you owe us nothing.</p>';
        $files = [];
        try {
            $files[] = [buynow_decline_pdf($app, $vehicle), 'Momentum Cash Deal - Letter of Decline.pdf', 'application/pdf'];
        } catch (Throwable $e) {
            error_log('Cash Deal decline letter failed: ' . $e->getMessage());
        }
        return mail_send((string) $app['email'], (string) $app['name'], 'Your Cash Deal request — ' . $bn['vehicle'],
            mail_template('About your Cash Deal request', $body, 'Register to bid', absolute_url('register.php'), 'pre_auction'),
            ['kind' => 'pre_auction', 'vehicle_id' => $vehicle['id'] ?? null, 'attachments' => $files]);
    }
    $countered = $bn['status'] === 'countered';
    $body = '<p>' . mail_finance_greeting((string) $app['name']) . '</p>'
        . ($countered
            ? '<p>Thank you for your Cash Deal request. We can approve a commitment of <strong>' . $f['percent'] . '%</strong> on the <strong>' . e((string) $bn['vehicle'])
              . '</strong> (you asked for ' . (int) $bn['percent'] . '%). Please accept it on your Cash Deal page, confirm you are going ahead, and your invoice comes straight to you.</p>'
            : (!empty($bn['office_offered'])
                ? '<p>Following your Cash Deal enquiry, we are pleased to offer you the <strong>' . e((string) $bn['vehicle']) . '</strong> at its Cash Deal price of <strong>'
                  . e(format_rand($f['price'])) . '</strong>, with a commitment of <strong>' . $f['percent'] . '%</strong>. Your commitment letter is attached.</p>'
                : '<p>Good news — your commitment of <strong>' . $f['percent'] . '%</strong> on the <strong>' . e((string) $bn['vehicle'])
                  . '</strong> is <strong>approved</strong>. Your commitment letter is attached.</p>')
              . '<p><strong>One last step:</strong> confirm on your Cash Deal page that you are going ahead, and give the details security needs for your gate pass. '
              . 'Your commitment invoice then comes straight to you. Cash Deal only holds while the vehicle has no bids — the first buyer to pay their commitment gets it.</p>')
        . mail_buynow_steps($countered ? 2 : 3)
        . '<div style="margin:14px 0;padding:14px 16px;background:#faf3e0;border:1px solid #c9a24b;border-radius:8px">'
        . mail_rows(['Cash Deal price' => format_rand($f['price']), 'Commitment (' . $f['percent'] . '%)' => format_rand($f['commitment']),
            'Balance after your test drive' => format_rand($f['balance'])]) . '</div>'
        . ($note !== '' ? '<p>' . nl2br(e($note)) . '</p>' : '')
        . '<p style="font-size:14px">Not an extra cost: it comes off the price. Not forced to buy: after your inspection and test drive you can ask for it back.'
        . ' <strong>No Buyer\'s Code, no entry</strong> — your code is sent once your commitment has reflected.</p>'
        . mail_buynow_followup($app);
    $files = [];
    try {
        $files[] = [buynow_letter_pdf($app, $vehicle), 'Momentum Cash Deal Commitment Letter - ' . trim((string) preg_replace('~[^A-Za-z0-9 .\-]+~', '', (string) $bn['vehicle'])) . '.pdf', 'application/pdf'];
    } catch (Throwable $e) {
        error_log('Cash Deal letter PDF failed: ' . $e->getMessage());
    }
    return mail_send((string) $app['email'], (string) $app['name'],
        ($countered ? 'Your Cash Deal commitment proposal — ' : 'Cash Deal approved — ') . $bn['vehicle'],
        mail_template($countered ? 'A commitment we can approve' : 'Your Cash Deal is approved', $body,
            $countered ? 'Accept and continue' : 'Confirm and get my invoice', $link, 'pre_auction'),
        ['kind' => 'pre_auction', 'vehicle_id' => $vehicle['id'] ?? null, 'attachments' => $files]);
}

/** Step 4: paid — the Buyer's Code letter (PDF) and the appointment. */
function mail_buynow_code(array $app, ?array $vehicle, string $code): bool
{
    if (!mail_notify('buyer_code')) {
        return false;
    }
    $bn = $app['details']['bn'];
    $f = buynow_figures($bn);
    $v = $app['details']['viewing'] ?? [];
    $when = !empty($v['date']) ? finance_viewing_label((string) $v['date'], (string) $v['time']) : '';
    $body = '<p>' . mail_finance_greeting((string) $app['name']) . '</p>'
        . '<p>Thank you — your commitment of <strong>' . e(format_rand($f['commitment'])) . '</strong> has reflected. The <strong>' . e((string) $bn['vehicle'])
        . '</strong> is withdrawn from the auction and held in your name.</p>'
        . mail_buynow_steps(4)
        . '<p style="margin:18px 0;padding:18px;background:#e9eaf6;border-radius:10px;text-align:center">'
        . '<span style="display:block;color:#5f6b64;font-size:13px;text-transform:uppercase;letter-spacing:2px">Your Buyer&rsquo;s Code</span>'
        . '<strong style="font-size:32px;letter-spacing:6px;color:#14143b">' . e($code) . '</strong>'
        . '<span style="display:block;margin-top:6px;color:#5f6b64;font-size:13px">No code, no entry. Keep it safe and never share it.</span></p>'
        . mail_rows(['Appointment' => $when !== '' ? $when . (($v['status'] ?? '') === 'confirmed' ? '' : ' (your preferred time: we will confirm it or agree a new time with you)') : 'We will agree a time with you',
            'Where' => 'Head office: ' . COMPANY_HEAD_OFFICE]
            + (!empty($bn['section']) ? ['Yard section' => (string) $bn['section']] : [])
            + (!empty($bn['gate']) ? ['Gate pass' => 'ID ending ' . $bn['gate']['id_last4'] . ' · ' . (int) $bn['gate']['people'] . ((int) $bn['gate']['people'] === 1 ? ' person' : ' people')] : [])
            + ['Bring' => 'ID, driver\'s licence and your Buyer\'s Code — security checks it at the gate'])
        . '<p>You are welcome to bring a trusted mechanic. After your inspection and test drive, tell us on your Cash Deal page whether you are buying it — '
        . 'then we send the balance invoice of ' . e(format_rand($f['balance'])) . ' — or whether you want your commitment back.</p>'
        . mail_buynow_followup($app);
    $files = [];
    try {
        $files[] = [buynow_code_pdf($app, $vehicle, $code), 'Momentum Buyer\'s Code Letter.pdf', 'application/pdf'];
    } catch (Throwable $e) {
        error_log('Buyer\'s Code letter PDF failed: ' . $e->getMessage());
    }
    return mail_send((string) $app['email'], (string) $app['name'], 'Your Buyer\'s Code — ' . $bn['vehicle'],
        mail_template('Your Buyer\'s Code', $body, 'My Cash Deal page', buynow_link($app), 'pre_auction'),
        ['kind' => 'buyer_code', 'vehicle_id' => $vehicle['id'] ?? null, 'attachments' => $files]);
}

/** The head-office viewing: confirmed, or open slots to choose from. */
function mail_buynow_viewing(array $app): bool
{
    if (!mail_notify('pre_auction')) {
        return false;
    }
    $v = $app['details']['viewing'] ?? [];
    $note = trim((string) ($v['office_note'] ?? ''));
    if (($v['status'] ?? '') === 'offered') {
        $list = '';
        foreach ($v['slots'] ?? [] as [$d, $t]) {
            $list .= '<li><strong>' . e(finance_viewing_label((string) $d, (string) $t)) . '</strong></li>';
        }
        $body = '<p>' . mail_finance_greeting((string) $app['name']) . '</p><p>The time you asked for at our head office is not available, but these are open:</p>'
            . '<ul style="padding-left:18px">' . $list . '</ul>' . ($note !== '' ? '<p>' . nl2br(e($note)) . '</p>' : '')
            . '<p>Please choose one on your Cash Deal page.</p>';
        return mail_send((string) $app['email'], (string) $app['name'], 'Choose your Cash Deal viewing time',
            mail_template('Choose your viewing time', $body, 'Choose a time', buynow_link($app, 'viewing'), 'pre_auction'), ['kind' => 'pre_auction']);
    }
    $when = finance_viewing_label((string) ($v['date'] ?? ''), (string) ($v['time'] ?? ''));
    $body = '<p>' . mail_finance_greeting((string) $app['name']) . '</p><p>Your Cash Deal ' . e(handover_noun($v)) . ' is <strong>confirmed</strong>.</p>'
        . '<div style="margin:14px 0;padding:14px 16px;background:#e9eaf6;border-radius:8px">'
        . mail_rows(['When' => $when, 'Where' => handover_where($v), 'Charge' => handover_fee_label($v), 'Vehicle' => (string) $app['details']['bn']['vehicle']]) . '</div>'
        . ($note !== '' ? '<p>' . nl2br(e($note)) . '</p>' : '')
        . (($v['how'] ?? 'viewing') === 'viewing'
            ? '<p>Bring your ID, driver&rsquo;s licence and your Buyer&rsquo;s Code — <strong>no code, no entry</strong>. A trusted mechanic is welcome.</p>'
            : (handover_days($v) !== '' ? '<p>' . e(handover_days($v)) . '</p>' : '') . '<p>Have your ID and your Buyer&rsquo;s Code ready — we hand the vehicle over only against the code.</p>');
    return mail_send((string) $app['email'], (string) $app['name'], 'Cash Deal viewing confirmed: ' . $when,
        mail_template('Your viewing is confirmed', $body, 'My Cash Deal page', buynow_link($app), 'pre_auction'), ['kind' => 'pre_auction']);
}

/** The commitment invoice lapsed unpaid: a short, friendly note with the way back. */
function mail_buynow_expired(array $app): bool
{
    if (!mail_notify('pre_auction')) {
        return false;
    }
    $bn = $app['details']['bn'];
    $body = '<p>' . mail_finance_greeting((string) $app['name']) . '</p>'
        . '<p>Your commitment invoice for the <strong>' . e((string) $bn['vehicle']) . '</strong> has expired unpaid, so the vehicle is still on sale and may be bought by someone else.</p>'
        . '<p>Still want it? Reply to this email or WhatsApp us and we will renew your invoice if the vehicle is still available. If you have already paid, please upload your proof of payment on your Cash Deal page straight away.</p>'
        . mail_buynow_followup($app);
    return mail_send((string) $app['email'], (string) $app['name'], 'Your Cash Deal invoice has expired — ' . $bn['vehicle'],
        mail_template('Your commitment invoice has expired', $body, 'My Cash Deal page', buynow_link($app), 'pre_auction'),
        ['kind' => 'pre_auction']);
}

/** A note to the office about a Cash Deal request, with the button to the list. */
function mail_buynow_office(array $app, string $subject, string $what): void
{
    $bn = $app['details']['bn'];
    $f = buynow_figures($bn);
    $v = $app['details']['viewing'] ?? [];
    $body = '<p><strong>' . e((string) $app['name']) . '</strong> ' . e($what) . '</p>'
        . mail_rows(['Vehicle' => (string) $bn['vehicle'], 'Price' => format_rand($f['price']), 'Commitment' => $f['percent'] . '% — ' . format_rand($f['commitment']),
            'Preferred time' => !empty($v['date']) ? finance_viewing_label((string) $v['date'], (string) $v['time']) . ((int) ($v['mechanic'] ?? 0) ? ' · with a mechanic' : '') . ' (confirm or reschedule after the Buyer\'s Code)' : '',
            'How' => !empty($v['date']) ? handover_where($v) : '',
            'Charge' => !empty($v['date']) ? handover_fee_label($v) : '',
            'Bank' => (string) ($app['details']['bank'] ?? ''), 'Phone' => (string) $app['phone'], 'Email' => (string) $app['email']]);
    mail_send((string) (mail_config()['finance'] ?: mail_config()['admin']), SITE_NAME . ' Cash Deal', $subject . ': ' . $app['name'] . ' · ' . $bn['vehicle'],
        mail_template($subject, $body, 'Open Cash Deal requests', absolute_url('admin/finance.php') . '?view=buynow#buynow'),
        ['kind' => 'enquiry', 'reply_to' => (string) $app['email'], 'vehicle_id' => (int) $bn['vehicle_id']]);
}

// ── Cash Deal ───────────────────────────────────────────────

/**
 * The Cash Deal offer: what the lot costs to take off the auction now, set out line by
 * line, with the banking details and how long the price is held.
 */
function mail_pre_auction_offer(array $buyer, array $vehicle, array $charges, array $options = []): bool
{
    if (!mail_notify('pre_auction')) {
        return false;
    }
    $name = (string) ($buyer['name'] ?? '');
    $holdUntil = (string) ($options['hold_until'] ?? '');
    $reference = (string) ($options['reference'] ?? '');
    $note = (string) ($options['note'] ?? '');

    $lines = '<table style="width:100%;border-collapse:collapse;margin-top:8px">';
    foreach ($charges['lines'] as [$label, $amount]) {
        $lines .= '<tr><td style="padding:6px 10px 6px 0;border-top:1px solid #e3e8e5">' . e($label) . '</td>'
            . '<td style="padding:6px 0;border-top:1px solid #e3e8e5;text-align:right'
            . ($amount < 0 ? ';color:#8f1022' : '') . '">'
            . ($amount < 0 ? '− ' : '') . e(format_rand(abs((float) $amount))) . '</td></tr>';
    }
    $lines .= '<tr><td style="padding:10px 10px 10px 0;border-top:2px solid #0d1270"><strong>Total due</strong></td>'
        . '<td style="padding:10px 0;border-top:2px solid #0d1270;text-align:right;font-size:18px">'
        . '<strong>' . e(format_rand($charges['total'])) . '</strong></td></tr></table>';

    $banking = bank_details() !== [] ? mail_rows(bank_details() + [
        'Reference'      => $reference !== '' ? $reference : 'Your name and the stock code',
    ]) : '<p>Call us on ' . e(COMPANY_PHONE_LINES) . ' and we will send you the banking details.</p>';

    $body = '<p>Hi ' . e(explode(' ', trim($name))[0] ?: 'there') . ',</p>'
        . '<p>Here is what it takes to buy the <strong>' . e(vehicle_title($vehicle))
        . '</strong> before it goes under the hammer'
        . ($vehicle['stock_code'] ? ' (stock ' . e((string) $vehicle['stock_code']) . ')' : '') . '.</p>'
        . $lines
        . ($holdUntil !== '' ? '<p style="margin-top:18px;padding:14px;background:#fff7e0;border-radius:8px">'
            . 'We will hold this lot off the auction until <strong>' . e(format_datetime($holdUntil))
            . '</strong>. After that it goes back into the sale.</p>' : '')
        . ($note !== '' ? '<p style="margin-top:16px">' . nl2br(e($note)) . '</p>' : '')
        . '<p style="margin-top:18px"><strong>Where to pay</strong></p>'
        . $banking
        . '<p style="margin-top:16px">Send your proof of payment to <a href="mailto:' . e(COMPANY_EMAIL_FINANCE) . '">'
        . e(COMPANY_EMAIL_FINANCE) . '</a> or upload it in your account. As soon as it reflects we will send you your '
        . 'Buyer&rsquo;s Code and book your collection.</p>';

    return mail_send((string) ($buyer['email'] ?? ''), $name,
        'Buying the ' . vehicle_title($vehicle) . ' before the auction — ' . SITE_NAME,
        mail_template('Your Cash Deal offer', $body, 'View the lot',
            absolute_url('vehicle.php') . '?slug=' . rawurlencode((string) $vehicle['slug']), 'pre_auction'),
        ['kind' => 'pre_auction', 'vehicle_id' => (int) $vehicle['id'],
         'user_id' => !empty($buyer['user_id']) ? (int) $buyer['user_id'] : null]);
}

/**
 * The Buyer's Code, once the money is in.
 *
 * It is the one thing in this whole chain the customer has to keep safe, so it gets an
 * email of its own rather than a line buried in a longer one.
 */
function mail_buyer_code(array $buyer, string $code, ?array $vehicle = null, array $options = []): bool
{
    if (!mail_notify('buyer_code')) {
        return false;
    }
    $name = (string) ($buyer['name'] ?? '');
    $appointment = (string) ($options['appointment'] ?? '');
    $department = isset(MAIL_DEPARTMENTS[$options['department'] ?? '']) ? $options['department'] : 'pre_auction';

    $body = '<p>Hi ' . e(explode(' ', trim($name))[0] ?: 'there') . ',</p>'
        . '<p>Your payment has reflected' . ($vehicle ? ' for the <strong>'
            . e(vehicle_title($vehicle)) . '</strong>' : '') . '. Here is your Buyer&rsquo;s Code.</p>'
        . '<p style="margin:20px 0;padding:22px;background:#e9eaf6;border-radius:10px;text-align:center">'
        . '<span style="display:block;color:#5f6b64;font-size:13px;letter-spacing:2px;text-transform:uppercase">'
        . 'Your Buyer&rsquo;s Code</span>'
        . '<strong style="font-size:34px;letter-spacing:8px;color:#0d1270">' . e($code) . '</strong></p>'
        . ($appointment !== '' ? '<p><strong>Your appointment:</strong> ' . e($appointment) . '</p>' : '')
        . '<p><strong>Quote this code at the gate.</strong> It confirms which vehicle is yours and when you are '
        . 'expected. Bring your ID and your driving licence with you.</p>'
        . '<p style="padding:14px;background:#fdecee;border-radius:8px;color:#8f1022">'
        . '<strong>Keep it private.</strong> Do not share this code with anyone, including anyone who phones '
        . 'claiming to be from ' . e(SITE_NAME) . '. We will never ask you for it over the phone.</p>'
        . ($department === 'pre_auction'
            ? '<p>Cash Deal viewings and test drives are at our head office, ' . e(COMPANY_HEAD_OFFICE)
              . ', by appointment — no walk-ins — or on delivery once your commitment is paid. No Buyer&rsquo;s Code, no entry. Your Buyer&rsquo;s Code is not a bidder number: it is your gate pass for this vehicle.</p><p>Any questions, call '
            : '<p>Where to find us: ' . e(COMPANY_ADDRESS) . '. Any questions, call ')
        . e(COMPANY_PHONE_LINES) . '.</p>'
        . mail_verify_block(false);

    return mail_send((string) ($buyer['email'] ?? ''), $name,
        'Your Buyer\'s Code — ' . SITE_NAME,
        mail_template('Your Buyer\'s Code', $body, 'How collection works',
            absolute_url('how-it-works.php'), $department),
        ['kind' => 'buyer_code', 'vehicle_id' => $vehicle['id'] ?? null,
         'user_id' => !empty($buyer['user_id']) ? (int) $buyer['user_id'] : null]);
}

/** Tells a bidder where their refund stands. */
function mail_refund_update(array $refund, string $status, string $note = ''): bool
{
    $heading = match ($status) {
        'approved' => 'Your refund has been approved',
        'paid'     => 'Your refund has been paid',
        'rejected' => 'About your refund request',
        default    => 'Your refund request',
    };
    $body = '<p>Hi ' . e($refund['first_name'] ?? 'there') . ',</p>'
        . match ($status) {
            'approved' => '<p>Your refund request has been approved and is with our accounts team for payment.</p>',
            'paid'     => '<p>Your refund has been paid into the account you gave us. Please allow a day or two for it to reflect.</p>',
            'rejected' => '<p>We were not able to process this refund request.</p>',
            default    => '<p>We have your refund request and will come back to you shortly.</p>',
        }
        . ($refund['amount'] ? '<p>Amount: <strong>' . e(format_rand((float) $refund['amount'])) . '</strong></p>' : '')
        . ($note !== '' ? '<p><strong>Our note:</strong> ' . nl2br(e($note)) . '</p>' : '')
        . '<p>Any questions, call us on ' . e(COMPANY_PHONE_LINES) . '.</p>';

    $buyNow = !empty($refund['enquiry_id']) && empty($refund['user_id']) && function_exists('buynow_get') ? buynow_get((int) $refund['enquiry_id']) : null;
    return mail_send((string) $refund['email'], trim(($refund['first_name'] ?? '') . ' ' . ($refund['last_name'] ?? '')),
        $heading, mail_template($heading, $body, $buyNow ? 'My Cash Deal page' : 'My account', $buyNow ? buynow_link($buyNow) : absolute_url('account.php') . '?tab=refunds'),
        ['kind' => 'refund', 'user_id' => (int) ($refund['user_id'] ?? 0) ?: null]);
}

/** The one-time link for setting a new password. */
function mail_password_reset(array $user, string $link): bool
{
    $body = '<p>Hi ' . e($user['first_name'] ?? 'there') . ',</p>'
        . '<p>Somebody asked to set a new password for your ' . e(SITE_NAME) . ' account. If that was you, use the '
        . 'button below. The link lasts one hour and works once.</p>'
        . '<p>If it was not you, ignore this message — your password stays as it is.</p>';
    return mail_send((string) $user['email'], mail_user_name($user), 'Set a new password for ' . SITE_NAME,
        mail_template('Set a new password', $body, 'Set my password', $link),
        ['kind' => 'password', 'user_id' => (int) ($user['id'] ?? 0) ?: null]);
}

/** A message an admin typed, to one person. */
function mail_custom(string $to, string $name, string $subject, string $message, array $options = []): bool
{
    $body = '<p>Hi ' . e(explode(' ', trim($name))[0] ?: 'there') . ',</p>' . nl2br(e($message));
    return mail_send($to, $name, $subject, mail_template($subject, $body,
        $options['button_label'] ?? '', $options['button_url'] ?? ''),
        ['kind' => $options['kind'] ?? 'custom'] + $options);
}

/**
 * The same message to many people, one at a time so the mailbox is not rate limited.
 *
 * @param  list<array{email: string, name?: string, id?: int}> $recipients
 * @return array{sent: int, failed: int, skipped: int}
 */
function mail_bulk(array $recipients, string $subject, string $message, int $pauseMs = 250): array
{
    $result = ['sent' => 0, 'failed' => 0, 'skipped' => 0];
    foreach ($recipients as $person) {
        $email = trim((string) ($person['email'] ?? ''));
        if ($email === '' || str_ends_with(strtolower($email), '.invalid')) {
            $result['skipped']++;
            continue;
        }
        $ok = mail_custom($email, (string) ($person['name'] ?? ''), $subject, $message,
            ['kind' => 'bulk', 'user_id' => isset($person['id']) ? (int) $person['id'] : null]);
        $ok ? $result['sent']++ : $result['failed']++;
        if ($pauseMs > 0) {
            usleep($pauseMs * 1000);
        }
    }
    return $result;
}

/**
 * Who an admin can write to, and how many of each.
 *
 * Accounts at the reserved office domain are left out of every list: nothing sent there
 * can arrive anywhere, so counting them would only make a send look worse than it was.
 * A bidder we bid for who gave us a real address is included like anybody else.
 *
 * @return array<string, array{label: string, sql: string}>
 */
function mail_audiences(): array
{
    $reachable = "email NOT LIKE '%@office-bidder.invalid' AND email NOT LIKE '%@demo-bidder.invalid'";
    return [
        'bidders'  => ['label' => 'Every bidder', 'sql' => "role = 'bidder' AND status = 'active' AND {$reachable}"],
        'approved' => ['label' => 'Approved bidders only', 'sql' => "role = 'bidder' AND status = 'active' AND bidder_status = 'approved' AND {$reachable}"],
        'pending'  => ['label' => 'Bidders awaiting approval', 'sql' => "role = 'bidder' AND bidder_status = 'pending' AND {$reachable}"],
        'active'   => ['label' => 'Bidders who have placed a bid', 'sql' => "role = 'bidder' AND id IN (SELECT user_id FROM bids) AND {$reachable}"],
        'winners'  => ['label' => 'Winning bidders', 'sql' => "role = 'bidder' AND id IN (SELECT high_bidder_id FROM vehicles WHERE status = 'sold' AND high_bidder_id IS NOT NULL) AND {$reachable}"],
        'staff'    => ['label' => 'Staff accounts', 'sql' => "role = 'admin'"],
    ];
}

/** @return list<array{id: int, email: string, name: string}> */
function mail_audience_members(string $key): array
{
    $audiences = mail_audiences();
    if (!isset($audiences[$key])) {
        return [];
    }
    $rows = db()->query('SELECT id, email, first_name, last_name FROM users WHERE ' . $audiences[$key]['sql'])->fetchAll();
    return array_map(static fn(array $row): array => [
        'id'    => (int) $row['id'],
        'email' => (string) $row['email'],
        'name'  => trim($row['first_name'] . ' ' . $row['last_name']),
    ], $rows);
}
