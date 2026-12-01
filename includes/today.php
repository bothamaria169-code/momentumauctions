<?php
/**
 * Admin → Today: everything waiting on the office, in the order it matters, with the button
 * that does it. One screen instead of a dozen menu items.
 *
 * Each section is [key, title, icon, tone, items, link, link label]; items carry the person,
 * the call / WhatsApp buttons and the one action that clears them.
 */
declare(strict_types=1);

/** WhatsApp link to a customer (not to us), with a message ready. */
function wa_to(string $phone, string $message): string
{
    $n = wa_number($phone);
    return $n === '' ? '' : 'https://wa.me/' . $n . '?text=' . rawurlencode($message);
}

/** Phone bidders the office should call right now. */
function today_calls(): array
{
    $pdo = db();
    $items = [];
    $done = json_decode(setting('today_called', '{}'), true) ?: [];
    // Outbid past their maximum.
    if (max_bids_ready()) {
        foreach ($pdo->query("SELECT m.id AS max_id, m.max_amount, m.user_id, u.first_name, u.last_name, u.phone, v.*
                FROM max_bids m JOIN users u ON u.id = m.user_id JOIN vehicles v ON v.id = m.vehicle_id
                WHERE m.active = 1 AND m.exhausted_at IS NOT NULL AND m.called_at IS NULL
                  AND v.status = 'active' AND v.auction_ends_at > NOW() ORDER BY v.auction_ends_at LIMIT 50") as $r) {
            $items[] = ['kind' => 'max', 'id' => (int) $r['max_id'], 'user_id' => (int) $r['user_id'], 'lot' => $r,
                'name' => trim($r['first_name'] . ' ' . $r['last_name']), 'phone' => (string) $r['phone'],
                'why' => 'Outbid past their maximum of ' . format_rand((float) $r['max_amount']) . ' — now ' . format_rand((float) $r['current_bid'])];
        }
    }
    // Bidders we bid for who were outbid and have no maximum covering it.
    if (has_column('users', 'bid_mode')) {
        $maxJoin = max_bids_ready()
            ? "AND NOT EXISTS (SELECT 1 FROM max_bids m WHERE m.vehicle_id = v.id AND m.user_id = u.id AND m.active = 1)" : '';
        foreach ($pdo->query("SELECT DISTINCT u.id AS user_id, u.first_name, u.last_name, u.phone, v.*
                FROM bids b JOIN users u ON u.id = b.user_id JOIN vehicles v ON v.id = b.vehicle_id
                WHERE u.bid_mode = 'assisted' AND v.status = 'active' AND v.auction_ends_at > NOW()
                  AND COALESCE(v.high_bidder_id, 0) <> u.id {$maxJoin}
                ORDER BY v.auction_ends_at LIMIT 50") as $r) {
            $key = 'v' . $r['id'] . 'u' . $r['user_id'] . 'b' . (int) $r['current_bid'];
            if (isset($done[$key])) {
                continue;
            }
            $items[] = ['kind' => 'outbid', 'id' => $key, 'user_id' => (int) $r['user_id'], 'lot' => $r,
                'name' => trim($r['first_name'] . ' ' . $r['last_name']), 'phone' => (string) $r['phone'],
                'why' => 'Outbid — now ' . format_rand((float) $r['current_bid'])];
        }
    }
    return $items;
}

/** Takes an item off Today for good (the office ticked it paid or done). Kept for 120 days. */
function today_clear(string $key): void
{
    $done = today_cleared();
    $done[mb_substr($key, 0, 40)] = time();
    set_setting('today_cleared', json_encode(array_filter($done, static fn($t) => $t > time() - 120 * 86400)));
}

/** @return array<string, int> key => when it was cleared */
function today_cleared(): array
{
    return json_decode(setting('today_cleared', '{}'), true) ?: [];
}

/** Lots sold on auction in the last 30 days that have no invoice yet (and were not ticked paid). */
function today_winners_to_invoice(): array
{
    if (!has_tables('invoices')) {
        return [];
    }
    $cleared = today_cleared();
    return array_values(array_filter(db()->query("SELECT v.id, v.slug, v.year, v.make, v.model, v.stock_code, v.sold_price, v.sold_at, v.high_bidder_id, u.id AS user_id,
            u.first_name, u.last_name, u.phone
        FROM vehicles v JOIN users u ON u.id = v.high_bidder_id
        WHERE v.status = 'sold' AND (v.sold_via IS NULL OR v.sold_via = 'auction') AND v.sold_at > NOW() - INTERVAL 30 DAY
          AND NOT EXISTS (SELECT 1 FROM invoices i WHERE i.vehicle_id = v.id AND i.kind = 'purchase' AND i.status <> 'cancelled')
        ORDER BY v.sold_at DESC LIMIT 60")->fetchAll(), static fn($w) => !isset($cleared['inv' . (int) $w['id']])));
}

/** New enquiries from today and yesterday, newest first. Older ones wait in the Inbox, not on the daily list. */
function today_enquiries(): array
{
    return db()->query("SELECT e.*, v.year, v.make, v.model FROM enquiries e LEFT JOIN vehicles v ON v.id = e.vehicle_id
        WHERE e.status = 'new' AND e.created_at >= CURDATE() - INTERVAL 1 DAY ORDER BY (e.type IN ('offer','buy_now','finance')) DESC, e.id DESC LIMIT 15")->fetchAll();
}

/** @return array<string, int> the simple counts: key => number waiting */
function today_counts(): array
{
    $pdo = db();
    $c = [
        'payments'   => function_exists('payments_pending') ? payments_pending() : 0,
        'bank'       => bank_requests_pending(),
        'refunds'    => function_exists('refunds_pending') ? refunds_pending() : 0,
        'stock'      => function_exists('price_check_pending_count') ? price_check_pending_count() : 0,
        'autopilot'  => function_exists('autopilot_pending_count') ? autopilot_pending_count() : 0,
        'referrals'  => function_exists('referrals_due') ? referrals_due() : 0,
        'reviews'    => testimonials_pending(),
        'buyermsgs'  => function_exists('buyer_bid_updates_waiting') ? buyer_bid_updates_waiting() : 0,
        'appointments' => function_exists('appt_waiting') ? appt_waiting() : 0,
        'closing'    => (int) $pdo->query("SELECT COUNT(*) FROM vehicles WHERE status = 'active' AND auction_ends_at > NOW() AND auction_ends_at < CURDATE() + INTERVAL 1 DAY")->fetchColumn(),
        'registrations' => has_column('users', 'deposit_paid_at')
            ? (int) $pdo->query("SELECT COUNT(*) FROM users u WHERE u.role = 'bidder' AND u.status = 'active' AND u.deposit_paid_at IS NULL"
                . (has_column('users', 'bid_mode') ? " AND u.bid_mode <> 'assisted'" : '')
                . (has_tables('invoices') ? " AND NOT EXISTS (SELECT 1 FROM invoices i WHERE i.user_id = u.id AND i.kind = 'deposit')" : '')
                . " AND u.created_at > NOW() - INTERVAL 60 DAY")->fetchColumn()
            : 0,
    ];
    return $c;
}

/** The number on the "Today" menu item: things a person has to do. Cached for a minute. */
function today_badge(): int
{
    $cache = $_SESSION['today_badge'] ?? null;
    if (is_array($cache) && $cache['at'] > time() - 60) {
        return (int) $cache['n'];
    }
    try {
        $c = today_counts();
        $n = count(today_calls()) + count(today_winners_to_invoice())
            + (int) db()->query("SELECT COUNT(*) FROM enquiries WHERE status = 'new' AND created_at >= CURDATE() - INTERVAL 1 DAY")->fetchColumn()
            + (function_exists('reminders_due') ? count(reminders_due()) : 0)
            + $c['payments'] + $c['bank'] + $c['buyermsgs'] + $c['appointments'] + $c['refunds'] + $c['autopilot'] + $c['registrations']
            + (function_exists('lot_followers_due') ? count(lot_followers_due()) + count(registrations_unfinished()) : 0)
            + count(unpaid_winners())
            + (function_exists('desk_todo') ? count(desk_todo()) : 0);
    } catch (Throwable) {
        $n = 0;
    }
    $_SESSION['today_badge'] = ['at' => time(), 'n' => $n];
    return $n;
}

/**
 * The vehicles a staff member has bid on for customers: open lots, and lots closed in the
 * last 7 days with the result. One row per lot and customer.
 *
 * @return list<array{lot: array, user: array, my_top: float, last_at: string, result: string}>
 */
function staff_bids(int $staffId, bool $everyone = false): array
{
    if (!has_column('bids', 'placed_by')) {
        return [];
    }
    $pdo = db();
    $stmt = $pdo->prepare("SELECT b.vehicle_id, b.user_id, MAX(b.amount) AS my_top, MAX(b.created_at) AS last_at
        FROM bids b JOIN vehicles v ON v.id = b.vehicle_id
        WHERE " . ($everyone ? 'b.placed_by IS NOT NULL' : 'b.placed_by = ?') . "
          AND (v.status = 'active' OR COALESCE(v.sold_at, v.auction_ends_at) > NOW() - INTERVAL 7 DAY)
        GROUP BY b.vehicle_id, b.user_id ORDER BY MAX(b.created_at) DESC LIMIT 80");
    $stmt->execute($everyone ? [] : [$staffId]);
    $rows = $stmt->fetchAll();
    if (!$rows) {
        return [];
    }
    $vIds = array_values(array_unique(array_map(static fn($r) => (int) $r['vehicle_id'], $rows)));
    $uIds = array_values(array_unique(array_map(static fn($r) => (int) $r['user_id'], $rows)));
    $lots = [];
    foreach (fetch_vehicles('v.id IN (' . implode(',', $vIds) . ')', [], 'v.id', 100) as $v) {
        $lots[(int) $v['id']] = $v;
    }
    $users = [];
    foreach ($pdo->query('SELECT id, first_name, last_name, phone, bidder_number FROM users WHERE id IN (' . implode(',', $uIds) . ')') as $u) {
        $users[(int) $u['id']] = $u;
    }
    $out = [];
    foreach ($rows as $r) {
        $v = $lots[(int) $r['vehicle_id']] ?? null;
        $u = $users[(int) $r['user_id']] ?? null;
        if (!$v || !$u) {
            continue;
        }
        $leading = (int) $v['high_bidder_id'] === (int) $u['id'];
        $state = auction_state($v);
        $result = match (true) {
            $state === 'sold' && $leading => 'won',
            $state === 'sold' => 'lost',
            in_array($state, ['ended', 'withdrawn'], true) => 'closed',
            $leading => 'leading',
            default => 'outbid',
        };
        $out[] = ['lot' => $v, 'user' => $u, 'my_top' => (float) $r['my_top'], 'last_at' => (string) $r['last_at'], 'result' => $result];
    }
    // Open lots first (outbid before leading, closing soonest first), then the closed ones.
    $rank = ['outbid' => 0, 'leading' => 1, 'won' => 2, 'lost' => 3, 'closed' => 4];
    usort($out, static fn($a, $b) => [$rank[$a['result']], strtotime((string) $a['lot']['auction_ends_at'])] <=> [$rank[$b['result']], strtotime((string) $b['lot']['auction_ends_at'])]);
    return $out;
}

/**
 * Winning bids from bidders whose registration deposit is not in: lots sold on auction in the
 * last 30 days, or closed with bids and not yet wrapped up. Bidders we bid for are left out.
 *
 * @return list<array{lot: array, user: array, asked: ?string}>
 */
function unpaid_winners(): array
{
    if (!has_column('users', 'deposit_paid_at')) {
        return [];
    }
    $pdo = db();
    $assisted = has_column('users', 'bid_mode') ? " AND u.bid_mode <> 'assisted'" : '';
    $via = has_column('vehicles', 'sold_via') ? "(v.sold_via IS NULL OR v.sold_via = 'auction')" : '1=1';
    $rows = $pdo->query("SELECT v.id AS vid, u.* FROM vehicles v JOIN users u ON u.id = v.high_bidder_id
        WHERE u.role = 'bidder' AND u.deposit_paid_at IS NULL{$assisted}
          AND ((v.status = 'sold' AND {$via} AND COALESCE(v.sold_at, v.auction_ends_at) > NOW() - INTERVAL 30 DAY)
            OR (v.status = 'ended' AND v.bid_count > 0 AND v.auction_ends_at > NOW() - INTERVAL 30 DAY))
        ORDER BY v.auction_ends_at DESC LIMIT 60")->fetchAll();
    if (!$rows) {
        return [];
    }
    $lots = [];
    foreach (fetch_vehicles('v.id IN (' . implode(',', array_map(static fn($r) => (int) $r['vid'], $rows)) . ')', [], 'v.id', 60) as $v) {
        $lots[(int) $v['id']] = $v;
    }
    $asked = [];   // user id => when their registration invoice last went out
    if (has_tables('invoices')) {
        foreach ($pdo->query("SELECT user_id, MAX(COALESCE(sent_at, created_at)) AS at FROM invoices WHERE kind = 'deposit' AND status = 'sent' GROUP BY user_id") as $r) {
            $asked[(int) $r['user_id']] = $r['at'];
        }
    }
    $out = [];
    foreach ($rows as $r) {
        if (isset($lots[(int) $r['vid']])) {
            $out[] = ['lot' => $lots[(int) $r['vid']], 'user' => $r, 'asked' => $asked[(int) $r['id']] ?? null];
        }
    }
    return $out;
}
