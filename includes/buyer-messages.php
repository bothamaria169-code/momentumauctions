<?php
/**
 * Messages the site sends buyers on its own, from the cron (scripts/social_autopost.php --schedule):
 *
 *   closing — "The <lot> closes in under 2 hours" to everyone who watches the lot or bid on it
 *             and is not leading. Bidders who are outbid also get the outbid email at the time
 *             (notify_bid); this one brings them back for the last minutes.
 *   review  — a few days after a lot is sold, "How was it?" to the buyer, with the Google review
 *             link and the site's own review form.
 *
 * Each is sent once per person and lot (table buyer_messages), and listed in Admin → Buyer
 * messages with a ready-written WhatsApp for the office to send as well.
 *
 * Settings: buyer_closing_hours (2), buyer_review_days (3), and the mail_notify_closing /
 * mail_notify_review switches on Admin → Email.
 */

const BUYER_CLOSING_HOURS = 2;
const BUYER_REVIEW_DAYS = 3;

function buyer_closing_hours(): int
{
    return max(1, min(24, (int) setting('buyer_closing_hours', (string) BUYER_CLOSING_HOURS)));
}

function buyer_review_days(): int
{
    return max(1, min(30, (int) setting('buyer_review_days', (string) BUYER_REVIEW_DAYS)));
}

/** A phone number as wa.me wants it: 27821234567. South African numbers may start with 0. */
function wa_number(?string $phone): string
{
    $digits = preg_replace('/\D+/', '', (string) $phone) ?? '';
    if (str_starts_with($digits, '00')) {
        $digits = substr($digits, 2);
    } elseif (preg_match('/^0\d{9}$/', $digits)) {
        $digits = '27' . substr($digits, 1);
    }
    return strlen($digits) >= 10 ? $digits : '';
}

/** A WhatsApp link to a buyer with the message typed in, or '' without a usable number. */
function wa_link_to(?string $phone, string $message): string
{
    $number = wa_number($phone);
    return $number === '' ? '' : 'https://wa.me/' . $number . '?text=' . rawurlencode($message);
}

/** Records that a message went out. False when this person already had it for this lot. */
function buyer_message_claim(string $kind, int $vehicleId, array $person): bool
{
    $email = strtolower(trim((string) ($person['email'] ?? ''))) ?: ('phone:' . wa_number($person['phone'] ?? ''));
    $stmt = db()->prepare('INSERT IGNORE INTO buyer_messages (kind, vehicle_id, user_id, name, email, phone) VALUES (?, ?, ?, ?, ?, ?)');
    $stmt->execute([$kind, $vehicleId, ($person['id'] ?? null) ?: null, mb_substr((string) ($person['name'] ?? ''), 0, 150),
        mb_substr($email, 0, 190), mb_substr((string) ($person['phone'] ?? ''), 0, 40) ?: null]);
    return $stmt->rowCount() > 0;
}

function buyer_message_mark(string $kind, int $vehicleId, string $email, bool $sent): void
{
    db()->prepare("UPDATE buyer_messages SET email_status = ? WHERE kind = ? AND vehicle_id = ? AND email = ?")
        ->execute([$sent ? 'sent' : 'skipped', $kind, $vehicleId, strtolower($email)]);
}

// ── Closing soon ──────────────────────────────────────────────

/**
 * Sends the closing reminders that are due. Returns how many went out (0 when switched off).
 */
function buyer_messages_closing(int $limit = 100): int
{
    if (!has_tables('buyer_messages', 'watchlist') || !mail_notify('closing')) {
        return 0;
    }
    // Watchers, and bidders who are not leading, of every open lot closing within the window.
    $rows = db()->prepare("SELECT DISTINCT v.id AS vehicle_id, u.id, u.first_name, u.last_name, u.email, u.phone
        FROM vehicles v
        JOIN (SELECT vehicle_id, user_id FROM watchlist UNION SELECT vehicle_id, user_id FROM bids) p ON p.vehicle_id = v.id
        JOIN users u ON u.id = p.user_id
        WHERE v.status = 'active' AND v.auction_ends_at > NOW() AND v.auction_ends_at <= NOW() + INTERVAL ? HOUR
          AND u.status = 'active' AND u.role = 'bidder' AND (v.high_bidder_id IS NULL OR v.high_bidder_id <> u.id)
          AND NOT EXISTS (SELECT 1 FROM buyer_messages m WHERE m.kind = 'closing' AND m.vehicle_id = v.id AND m.email = LOWER(u.email))
        LIMIT " . max(1, $limit));
    $rows->execute([buyer_closing_hours()]);
    $sent = 0;
    $lots = [];
    foreach ($rows->fetchAll() as $row) {
        $vehicleId = (int) $row['vehicle_id'];
        $lots[$vehicleId] ??= find_vehicle(null, $vehicleId);
        $person = ['id' => (int) $row['id'], 'name' => trim($row['first_name'] . ' ' . $row['last_name']),
            'email' => (string) $row['email'], 'phone' => (string) $row['phone']];
        if (!$lots[$vehicleId] || !buyer_message_claim('closing', $vehicleId, $person)) {
            continue;
        }
        $ok = mail_closing_reminder($row, $lots[$vehicleId]);
        buyer_message_mark('closing', $vehicleId, $person['email'], $ok);
        $sent += $ok ? 1 : 0;
    }
    return $sent;
}

function mail_closing_reminder(array $user, array $vehicle): bool
{
    if (!mail_notify('closing')) {
        return false;
    }
    $title = vehicle_title($vehicle);
    $bid = (float) ($vehicle['current_bid'] ?: $vehicle['starting_bid']);
    $body = '<p>Hi ' . e($user['first_name'] ?? 'there') . ',</p>'
        . '<p>The <strong>' . e($title) . '</strong> closes <strong>' . e(format_datetime($vehicle['auction_ends_at'], 'l \a\t H:i'))
        . '</strong>. The ' . ((float) $vehicle['current_bid'] > 0 ? 'highest bid' : 'opening bid') . ' is <strong>'
        . e(format_rand($bid)) . '</strong>.</p>'
        . '<p>A bid in the last two minutes adds two more minutes, so nobody can snatch it in the final second.</p>'
        . mail_closing_soon([(int) $vehicle['id']]);
    return mail_send((string) $user['email'], mail_user_name($user), 'Closing soon: the ' . $title,
        mail_template('This lot closes soon', $body, 'Bid now',
            absolute_url('vehicle.php') . '?slug=' . rawurlencode((string) $vehicle['slug']), 'auction'),
        ['kind' => 'closing', 'user_id' => (int) ($user['id'] ?? 0) ?: null, 'vehicle_id' => (int) $vehicle['id']]);
}

/** The WhatsApp the office can send alongside the email. */
function buyer_closing_whatsapp(array $message, array $vehicle): string
{
    $first = strtok((string) $message['name'], ' ') ?: 'there';
    return 'Hi ' . $first . ', this is ' . SITE_NAME . '. The ' . vehicle_title($vehicle) . ' you were looking at closes '
        . format_datetime($vehicle['auction_ends_at'], 'l \a\t H:i') . '. Bid here: '
        . absolute_url('vehicle.php') . '?slug=' . rawurlencode((string) $vehicle['slug']);
}

// ── WhatsApp bid updates ──────────────────────────────────────

/**
 * A vehicle received a bid: everyone who asked for WhatsApp updates (users.whatsapp_alerts) and
 * bid on or watches it — except the bidder — goes on the list in Admin → Buyer messages → Bid
 * updates, one row per person and vehicle, brought back to the top on each new bid.
 */
function buyer_bid_updates(int $vehicleId, int $bidderId): int
{
    if (!has_tables('buyer_messages') || !has_column('users', 'whatsapp_alerts')) {
        return 0;
    }
    $stmt = db()->prepare("SELECT u.id, u.first_name, u.last_name, u.email, u.phone FROM users u
        WHERE u.whatsapp_alerts = 1 AND u.id <> ? AND u.phone IS NOT NULL AND u.phone <> ''
          AND (u.id IN (SELECT user_id FROM bids WHERE vehicle_id = ?) OR u.id IN (SELECT user_id FROM watchlist WHERE vehicle_id = ?))");
    $stmt->execute([$bidderId, $vehicleId, $vehicleId]);
    $n = 0;
    foreach ($stmt->fetchAll() as $u) {
        db()->prepare("INSERT INTO buyer_messages (kind, vehicle_id, user_id, name, email, phone) VALUES ('bid', ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE created_at = NOW(), whatsapp_at = NULL")
            ->execute([$vehicleId, (int) $u['id'], mb_substr(trim($u['first_name'] . ' ' . $u['last_name']), 0, 150),
                mb_substr(strtolower((string) $u['email']), 0, 190), mb_substr((string) $u['phone'], 0, 40)]);
        $n++;
    }
    return $n;
}

/** Bid updates from the last two days still to be sent, for the admin menu. */
function buyer_bid_updates_waiting(): int
{
    return has_tables('buyer_messages') ? (int) db()->query("SELECT COUNT(*) FROM buyer_messages WHERE kind = 'bid' AND whatsapp_at IS NULL AND created_at >= NOW() - INTERVAL 2 DAY")->fetchColumn() : 0;
}

/** The bid update as a WhatsApp: the current bid, when it closes, and the link. */
function buyer_bid_whatsapp(array $message, array $vehicle): string
{
    $first = strtok((string) $message['name'], ' ') ?: 'there';
    return 'Hi ' . $first . ', update from ' . SITE_NAME . ': the ' . vehicle_title($vehicle) . ' just received a bid. '
        . 'It is now at ' . format_rand((float) ($vehicle['current_bid'] ?? 0))
        . (!empty($vehicle['auction_ends_at']) ? ' and closes ' . format_datetime((string) $vehicle['auction_ends_at'], 'l \a\t H:i') : '')
        . '. Bid here: ' . absolute_url('vehicle.php') . '?slug=' . rawurlencode((string) $vehicle['slug'])
        . "\n\n(Reply STOP to stop these updates.)";
}

// ── Review requests ───────────────────────────────────────────

/**
 * Who bought a sold lot: the winning bidder for an auction sale, otherwise the buyer on its
 * pre-auction or finance invoice. Null for a lot with no known buyer (e.g. a close-out).
 *
 * @return array{id: ?int, name: string, first_name: string, email: string, phone: string}|null
 */
function sale_buyer(array $vehicle): ?array
{
    if (($vehicle['sold_via'] ?? 'auction') === 'auction' && !empty($vehicle['high_bidder_id'])) {
        $stmt = db()->prepare("SELECT id, first_name, last_name, email, phone FROM users WHERE id = ? AND role = 'bidder'");
        $stmt->execute([(int) $vehicle['high_bidder_id']]);
        if ($u = $stmt->fetch()) {
            return ['id' => (int) $u['id'], 'name' => trim($u['first_name'] . ' ' . $u['last_name']),
                'first_name' => (string) $u['first_name'], 'email' => (string) $u['email'], 'phone' => (string) $u['phone']];
        }
    }
    if (has_tables('invoices')) {
        $stmt = db()->prepare("SELECT user_id, buyer_name, buyer_email, buyer_phone FROM invoices
            WHERE vehicle_id = ? AND status IN ('paid','deposit_paid','sent') ORDER BY FIELD(status,'paid','deposit_paid','sent'), id DESC LIMIT 1");
        $stmt->execute([(int) $vehicle['id']]);
        if ($i = $stmt->fetch()) {
            return ['id' => $i['user_id'] ? (int) $i['user_id'] : null, 'name' => (string) $i['buyer_name'],
                'first_name' => strtok((string) $i['buyer_name'], ' ') ?: 'there',
                'email' => (string) $i['buyer_email'], 'phone' => (string) $i['buyer_phone']];
        }
    }
    return null;
}

/** Sends the review requests that are due. Returns how many went out. */
function buyer_messages_reviews(int $limit = 30): int
{
    $since = setting('buyer_messages_since');
    if (!has_tables('buyer_messages') || $since === '' || !mail_notify('review')) {
        return 0;
    }
    $days = buyer_review_days();
    $stmt = db()->prepare("SELECT v.* FROM vehicles v
        WHERE v.status = 'sold' AND v.sold_at >= ? AND v.sold_at <= NOW() - INTERVAL ? DAY
          AND NOT EXISTS (SELECT 1 FROM buyer_messages m WHERE m.kind = 'review' AND m.vehicle_id = v.id)
        ORDER BY v.sold_at LIMIT " . max(1, $limit));
    $stmt->execute([$since, $days]);
    $sent = 0;
    foreach ($stmt->fetchAll() as $vehicle) {
        $buyer = sale_buyer($vehicle);
        if (!$buyer) {
            // No buyer to ask; record it so it is not looked at again every five minutes.
            buyer_message_claim('review', (int) $vehicle['id'], ['name' => '(no buyer on record)', 'email' => 'none']);
            continue;
        }
        if (!buyer_message_claim('review', (int) $vehicle['id'], $buyer)) {
            continue;
        }
        $ok = $buyer['email'] !== '' && mail_review_request($buyer, $vehicle);
        buyer_message_mark('review', (int) $vehicle['id'], $buyer['email'], $ok);
        $sent += $ok ? 1 : 0;
    }
    return $sent;
}

function mail_review_request(array $buyer, array $vehicle): bool
{
    if (!mail_notify('review')) {
        return false;
    }
    $title = vehicle_title($vehicle);
    $google = function_exists('google_review_link') ? google_review_link() : '';
    $site = absolute_url('testimonials.php') . '?vehicle=' . rawurlencode((string) $vehicle['slug']) . '#write';
    $body = '<p>Hi ' . e($buyer['first_name'] ?? 'there') . ',</p>'
        . '<p>Thank you for buying the <strong>' . e($title) . '</strong> from ' . e(SITE_NAME) . '. We hope it is serving you well.</p>'
        . '<p>Would you take a minute to tell other buyers how it went? A few honest words help people decide, '
        . 'and they help us see what to do better.</p>'
        . ($google !== ''
            ? '<p><a href="' . e($google) . '"><strong>Leave a review on Google</strong></a> (it takes under a minute), or '
              . '<a href="' . e($site) . '">write one on our website</a>.</p>'
            : '')
        . '<p>Something not right? Reply to this email and our team will sort it out.</p>';
    return mail_send($buyer['email'], (string) $buyer['name'], 'How is your ' . $title . '?',
        mail_template('How was it?', $body, $google !== '' ? 'Review us on Google' : 'Write a review', $google !== '' ? $google : $site, 'auction'),
        ['kind' => 'review', 'user_id' => $buyer['id'] ?? null, 'vehicle_id' => (int) $vehicle['id']]);
}

function buyer_review_whatsapp(array $message, array $vehicle): string
{
    $first = strtok((string) $message['name'], ' ') ?: 'there';
    $google = function_exists('google_review_link') ? google_review_link() : '';
    return 'Hi ' . $first . ', thank you for buying the ' . vehicle_title($vehicle) . ' from ' . SITE_NAME . '! '
        . 'Would you leave us a quick review? It really helps other buyers. '
        . ($google !== '' ? $google : absolute_url('testimonials.php') . '?vehicle=' . rawurlencode((string) $vehicle['slug']) . '#write');
}

/**
 * A backstop for hosting where the cron is not running: after a public page has been sent,
 * at most once every five minutes. The cron does the same job, so the two never double up
 * (buyer_messages has one row per person and lot).
 */
function buyer_messages_maybe(): void
{
    if (PHP_SAPI === 'cli' || !has_tables('buyer_messages', 'settings') || (int) setting('buyer_messages_last') > time() - 300) {
        return;
    }
    set_setting('buyer_messages_last', (string) time());
    register_shutdown_function(static function (): void {
        if (function_exists('litespeed_finish_request')) {
            @litespeed_finish_request();
        } elseif (function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request();
        }
        @ignore_user_abort(true);
        buyer_messages_run();
    });
}

/** Both kinds, for the cron. @return array{closing: int, review: int} */
function buyer_messages_run(): array
{
    try {
        return ['closing' => buyer_messages_closing(), 'review' => buyer_messages_reviews(), 'registration' => registration_reminders_run(),
            'first_bid' => first_bid_nudges_run()];
    } catch (Throwable $e) {
        error_log('Buyer messages failed: ' . $e->getMessage());
        return ['closing' => 0, 'review' => 0, 'registration' => 0, 'first_bid' => 0];
    }
}

/**
 * Automatic "pay your registration" reminders, from the same cron. Bidders we bid for and
 * office accounts are left out. Each kind is sent at most once per its rule (email_log):
 *
 *   1. A day after registering, if still unpaid; again 3 days and 7 days after — three in all.
 *   2. When a lot they have bid on closes within 24 hours and they are still unpaid:
 *      once per lot ("your bid on the … will not count — it closes Fri 14:00").
 *
 * Switch: mail_notify_registration on Admin → Email.
 */
function registration_reminders_run(): int
{
    if (!mail_notify('registration') || !mail_ready() || !has_tables('email_log') || !has_column('users', 'deposit_paid_at')) {
        return 0;
    }
    $pdo = db();
    $notOffice = (has_column('users', 'bid_mode') ? " AND u.bid_mode <> 'assisted'" : '') . (has_column('users', 'is_demo') ? ' AND u.is_demo = 0' : '');
    $sent = 0;

    // 2. Lots closing within a day that they are bidding on.
    $closing = $pdo->query("SELECT DISTINCT u.*, v.id AS lot_id FROM users u
        JOIN bids b ON b.user_id = u.id JOIN vehicles v ON v.id = b.vehicle_id
        WHERE u.role = 'bidder' AND u.status = 'active' AND u.deposit_paid_at IS NULL{$notOffice}
          AND v.status = 'active' AND v.auction_ends_at > NOW() AND v.auction_ends_at < NOW() + INTERVAL 24 HOUR
          AND NOT EXISTS (SELECT 1 FROM email_log l WHERE l.kind = 'registration_closing' AND l.user_id = u.id AND l.vehicle_id = v.id)
        LIMIT 50")->fetchAll();
    foreach ($closing as $row) {
        $lot = find_vehicle(null, (int) $row['lot_id']);
        if ($lot && mail_registration_reminder($row, $lot)) {
            $sent++;
        }
    }

    // 1. After registering: 1, 3 and 7 days on, three reminders at most.
    $due = $pdo->query("SELECT u.*, (SELECT COUNT(*) FROM email_log l WHERE l.kind = 'registration_reminder' AND l.user_id = u.id AND l.status = 'sent') AS sent_before
        FROM users u
        WHERE u.role = 'bidder' AND u.status = 'active' AND u.deposit_paid_at IS NULL{$notOffice}
          AND u.email NOT LIKE '%.invalid'
          AND u.created_at < NOW() - INTERVAL 1 DAY AND u.created_at > NOW() - INTERVAL 30 DAY
        LIMIT 200")->fetchAll();
    foreach ($due as $row) {
        $days = (time() - (int) strtotime((string) $row['created_at'])) / 86400;
        $needed = $days >= 7 ? 3 : ($days >= 3 ? 2 : 1);
        if ((int) $row['sent_before'] < $needed) {
            $sent += mail_registration_reminder($row) ? 1 : 0;
        }
    }
    return $sent;
}

// ── Registered but never bid: one friendly note, no pressure ─────────────

/** cars / trucks / plant from what they said they would bid on when registering, null when unknown. */
function first_bid_interest(int $userId): ?string
{
    if (!has_tables('enquiries') || !function_exists('lead_interest_for')) {
        return null;
    }
    $stmt = db()->prepare("SELECT details FROM enquiries WHERE user_id = ? AND type = 'bidder' ORDER BY id DESC LIMIT 1");
    $stmt->execute([$userId]);
    $details = json_decode((string) $stmt->fetchColumn(), true) ?: [];
    return lead_interest_for(null, (string) ($details['looking_for'] ?? ''));
}

/** Three open lots worth a first look for this person: their type, with photos, closing soonest. */
function first_bid_picks(int $userId, int $limit = 3): array
{
    if (function_exists('bidder_find_request') && bidder_find_request($userId) !== []) {
        $own = array_map(static fn($r) => $r['lot'], bidder_recommendations($userId, $limit));
        if ($own) {
            return $own;
        }
    }
    $interest = first_bid_interest($userId);
    $picks = function_exists('campaign_picks') ? campaign_picks($interest, $limit) : [];
    if (count($picks) < $limit && $interest !== null && function_exists('campaign_picks')) {
        $picks = campaign_picks(null, $limit);
    }
    if (!$picks) {   // nothing with photos and a day left: the next lots to close, whatever they are
        $picks = fetch_vehicles("v.status = 'active' AND v.auction_ends_at > NOW()", [], 'v.auction_ends_at ASC', $limit);
    }
    return $picks;
}

/**
 * Once, 5 days after registering, to a bidder who has not bid yet: a few vehicles they may
 * like and the easy ways to start (bid online, ask us to bid, come to the viewing, watch a
 * lot). Never repeated. Not to bidders we bid for. Skipped while a "pay your registration"
 * reminder went out in the last two days, so nobody gets two in a row.
 * Switch: mail_notify_first_bid on Admin → Email.
 */
function first_bid_nudges_run(): int
{
    if (!mail_notify('first_bid') || !mail_ready() || !has_tables('email_log')) {
        return 0;
    }
    $notOffice = (has_column('users', 'bid_mode') ? " AND u.bid_mode <> 'assisted'" : '') . (has_column('users', 'is_demo') ? ' AND u.is_demo = 0' : '');
    $rows = db()->query("SELECT u.* FROM users u
        WHERE u.role = 'bidder' AND u.status = 'active'{$notOffice} AND u.email NOT LIKE '%.invalid'
          AND u.created_at < NOW() - INTERVAL 5 DAY AND u.created_at > NOW() - INTERVAL 45 DAY
          AND NOT EXISTS (SELECT 1 FROM bids b WHERE b.user_id = u.id)
          AND NOT EXISTS (SELECT 1 FROM email_log l WHERE l.user_id = u.id AND l.kind = 'first_bid')
          AND NOT EXISTS (SELECT 1 FROM email_log l WHERE l.user_id = u.id AND l.kind LIKE 'registration%' AND l.created_at > NOW() - INTERVAL 2 DAY)
        LIMIT 40")->fetchAll();
    $sent = 0;
    foreach ($rows as $user) {
        $sent += mail_first_bid($user) ? 1 : 0;
    }
    return $sent;
}

function mail_first_bid(array $user, ?array $picks = null): bool
{
    if (!mail_notify('first_bid')) {
        return false;
    }
    $picks ??= first_bid_picks((int) ($user['id'] ?? 0));
    $list = '';
    foreach ($picks as $v) {
        $bid = $v['current_bid'] !== null ? 'Current bid ' . format_rand((float) $v['current_bid']) : 'Opens at ' . format_rand((float) $v['starting_bid']);
        $list .= '<tr><td style="padding:8px 0;border-top:1px solid #e3e8e5"><a href="' . e(mail_track_link(absolute_link(vehicle_url($v)), 'first_bid')) . '" style="color:#0d1270;font-weight:700;text-decoration:none">'
            . e(vehicle_title($v)) . '</a><br><span style="color:#5f6b64;font-size:13px">' . e($bid) . ' &middot; closes ' . e(format_datetime($v['auction_ends_at'], 'D j M, H:i'))
            . (!empty($v['no_reserve']) ? ' &middot; <strong style="color:#8a6d00">No reserve</strong>' : '') . '</span></td></tr>';
    }
    $body = '<p>Hi ' . e($user['first_name'] ?? 'there') . ',</p>'
        . '<p>Thanks again for registering with ' . e(SITE_NAME) . '. Whenever you are ready, here are a few vehicles you may like — no rush.</p>'
        . ($list !== '' ? '<table style="width:100%;border-collapse:collapse;margin:6px 0 14px">' . $list . '</table>' : '')
        . '<p style="margin-top:14px"><strong>Ways to start, whichever suits you</strong></p>'
        . '<ul style="padding-left:18px;margin-top:4px">'
        . '<li><strong>Bid online</strong> — open a vehicle and press Bid. The highest bid when it closes wins. A bid is binding, so bid what you are happy to pay.</li>'
        . '<li><strong>Let us bid for you</strong> — tell us the vehicle and your limit on WhatsApp or by phone (' . e(COMPANY_PHONE_LINES) . '), and we place the bids.</li>'
        . '<li><strong>See it first</strong> — viewing is every ' . e(VIEWING_DAY) . ', ' . e(VIEWING_HOURS) . '.</li>'
        . '<li><strong>Just watch</strong> — tap the heart on a vehicle and we remind you before it closes.</li>'
        . '<li><strong>Tell us what you need</strong> — what it is for, the make and your budget, and we look out for it: <a href="'
            . e(mail_track_link(absolute_url('account.php') . '?tab=find', 'first_bid')) . '" style="color:#0d1270">Find me a vehicle</a>.</li>'
        . '</ul>'
        . '<p style="color:#5f6b64;font-size:13px">This is the only reminder of this kind we send.</p>';
    return mail_send((string) $user['email'], mail_user_name($user), 'A few vehicles for when you are ready — ' . SITE_NAME,
        mail_template('Ready when you are', $body, 'Browse the auctions', absolute_url('auctions.php'), 'auction'),
        ['kind' => 'first_bid', 'user_id' => (int) ($user['id'] ?? 0) ?: null]);
}
