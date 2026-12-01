<?php
/**
 * Auction autopilot (Admin → Auction events): keeps the weekly auction running on its own.
 *
 * When every lot of an auction has closed:
 *   1. The highest bids from paid-up bidders win (close_expired_auctions(), as always).
 *   2. The next auction opens straight away and runs for 7 days (setting autopilot_days):
 *      its lots go live and get their closing times. If there is no next auction, one is made.
 *   3. Lots that closed with NO bids move to Coming soon by themselves, out of any auction: on
 *      Pre-Auction and in-house finance. Putting them back on auction is the office's decision.
 *      Lots that closed with bids (under the reserve, or bidders who never paid) are never moved.
 *   4. So: close → Coming soon (Pre-Auction & finance) → the office relists when ready.
 *   5. An empty auction after the one that just opened is made ready, so there is always a
 *      next one to add new stock to.
 *
 * Off until switched on (setting autopilot_on). Switching it on marks every auction that has
 * already closed as handled, so it only ever acts on closings from then on.
 */
declare(strict_types=1);

function autopilot_ready(): bool
{
    return has_column('auction_events', 'autopilot_done_at') && has_column('vehicles', 'relist_after_event_id');
}

function autopilot_on(): bool
{
    return autopilot_ready() && setting('autopilot_on') === '1';
}

function autopilot_days(): int
{
    return max(1, min(30, (int) setting('autopilot_days', '7')));
}

/** The published auction after this one that has not run yet. */
function autopilot_next_event(array $after): ?array
{
    $stmt = db()->prepare('SELECT * FROM auction_events WHERE is_published = 1 AND autopilot_done_at IS NULL AND id <> ?
        AND (starts_at > ? OR (starts_at = ? AND id > ?)) ORDER BY starts_at, id LIMIT 1');
    $stmt->execute([(int) $after['id'], $after['starts_at'], $after['starts_at'], (int) $after['id']]);
    return $stmt->fetch() ?: null;
}

/** A new weekly auction, copying the closing pattern of the one before it. */
function autopilot_create_event(array $like, string $startsAt, string $endsAt): array
{
    $title = trim(setting('autopilot_title', 'Weekly auction')) ?: 'Weekly auction';
    $title .= ' · closes ' . date('j M Y', strtotime($endsAt));
    $pdo = db();
    $pdo->prepare('INSERT INTO auction_events (title, slug, description, location, starts_at, ends_at, lot_interval_seconds, is_published)
        VALUES (?, ?, ?, ?, ?, ?, ?, 1)')->execute([
        $title, unique_slug('auction_events', slugify($title)), $like['description'] ?? null,
        $like['location'] ?? ('Online · viewing at ' . COMPANY_ADDRESS), $startsAt, $endsAt, (int) ($like['lot_interval_seconds'] ?? 120),
    ]);
    $stmt = $pdo->prepare('SELECT * FROM auction_events WHERE id = ?');
    $stmt->execute([(int) $pdo->lastInsertId()]);
    return $stmt->fetch();
}

/** Lots get the auction's times: lot 1 closes at ends_at, the rest lot_interval apart. */
function auction_event_schedule(array $event): int
{
    $stmt = db()->prepare("UPDATE vehicles SET auction_starts_at = ?,
            auction_ends_at = DATE_ADD(?, INTERVAL (COALESCE(lot_number, 1) - 1) * ? SECOND)
        WHERE auction_event_id = ? AND status IN ('active','coming_soon')");
    $stmt->execute([$event['starts_at'], $event['ends_at'], (int) $event['lot_interval_seconds'], (int) $event['id']]);
    return $stmt->rowCount();
}

/** Back on auction in $event, bids cleared, numbered after its last lot. */
function autopilot_relist(array $ids, array $event): int
{
    if (!$ids) {
        return 0;
    }
    $pdo = db();
    $in = implode(',', array_fill(0, count($ids), '?'));
    $pdo->prepare("DELETE FROM bids WHERE vehicle_id IN ({$in}) AND vehicle_id IN (SELECT id FROM vehicles WHERE bid_count = 0)")->execute($ids);
    $next = $pdo->prepare('SELECT COALESCE(MAX(lot_number), 0) FROM vehicles WHERE auction_event_id = ?');
    $next->execute([(int) $event['id']]);
    $lot = (int) $next->fetchColumn();
    $move = $pdo->prepare("UPDATE vehicles SET status = 'active', current_bid = NULL, bid_count = 0, high_bidder_id = NULL,
            sold_price = NULL, sold_via = NULL, sold_at = NULL, relist_after_event_id = NULL, auction_event_id = ?, lot_number = ?
        WHERE id = ? AND status = 'ended' AND bid_count = 0");
    $done = 0;
    foreach ($ids as $id) {
        $move->execute([(int) $event['id'], ++$lot, (int) $id]);
        $done += $move->rowCount();
    }
    return $done;
}

/**
 * Auctions whose lots have all closed and that the autopilot has not handled yet.
 *
 * @return list<array<string, mixed>>
 */
function autopilot_closed_events(): array
{
    return db()->query("SELECT e.*, (SELECT MAX(v.auction_ends_at) FROM vehicles v WHERE v.auction_event_id = e.id) AS closed_at
        FROM auction_events e
        WHERE e.autopilot_done_at IS NULL AND e.is_published = 1 AND e.ends_at <= NOW()
          AND EXISTS (SELECT 1 FROM vehicles v WHERE v.auction_event_id = e.id)
          AND NOT EXISTS (SELECT 1 FROM vehicles v WHERE v.auction_event_id = e.id AND v.status = 'active')   -- every lot settled: sold or closed
        ORDER BY e.ends_at, e.id")->fetchAll();
}

/**
 * Does the work for every auction that has closed. Safe to call as often as you like.
 *
 * @return list<string> what happened, for the cron log and the admin message
 */
function autopilot_run(bool $force = false): array
{
    if (!autopilot_ready()) {
        return [];
    }
    // Cheap enough for every admin page, but no need more than once a minute.
    if (!$force && (int) setting('autopilot_checked', '0') > time() - 60) {
        return [];
    }
    set_setting('autopilot_checked', (string) time());
    close_expired_auctions();   // the hammer falls first: winners are settled before anything moves
    if (!autopilot_on()) {
        // Even without the autopilot, closed lots with no bids go to Coming soon by themselves.
        $swept = autopilot_sweep_nobids();
        return $swept > 0 ? [$swept . ' closed lot(s) with no bids moved to Coming soon.'] : [];
    }

    $pdo = db();
    $log = [];
    $days = autopilot_days();
    foreach (autopilot_closed_events() as $closed) {
        $now = date('Y-m-d H:i:s');
        // The auction that opens now: the next one booked, or a new one.
        $next = autopilot_next_event($closed);
        $endsAt = date('Y-m-d H:i:s', max(strtotime((string) $closed['ends_at']) + $days * 86400, time() + 86400));
        if (!$next) {
            $next = autopilot_create_event($closed, $now, $endsAt);
            $log[] = 'Made "' . $next['title'] . '".';
        } elseif (strtotime((string) $next['starts_at']) > time()) {
            // An auction the autopilot made keeps its closing date in its name.
            $prefix = (trim(setting('autopilot_title', 'Weekly auction')) ?: 'Weekly auction') . ' · closes ';
            if (str_starts_with((string) $next['title'], $prefix)) {
                $next['title'] = $prefix . date('j M Y', strtotime($endsAt));
            }
            $pdo->prepare('UPDATE auction_events SET title = ?, starts_at = ?, ends_at = ? WHERE id = ?')->execute([$next['title'], $now, $endsAt, (int) $next['id']]);
            $next['starts_at'] = $now;
            $next['ends_at'] = $endsAt;
        }

        // Lots that sat out the auction that just closed on Pre-Auction and did not sell: back on auction.
        $waiting = $pdo->prepare("SELECT id FROM vehicles WHERE relist_after_event_id = ? AND status = 'ended' ORDER BY auction_event_id, lot_number, id");
        $waiting->execute([(int) $closed['id']]);
        $relisted = autopilot_relist(array_map('intval', $waiting->fetchAll(PDO::FETCH_COLUMN)), $next);
        $pdo->prepare('UPDATE vehicles SET relist_after_event_id = NULL WHERE relist_after_event_id = ?')->execute([(int) $closed['id']]);

        // This auction's unsold lots wait for the office: no-bid lots to confirm, lots with bids to decide.
        $unsold = $pdo->prepare("SELECT SUM(bid_count = 0) AS nobids, SUM(bid_count > 0) AS bids FROM vehicles
            WHERE auction_event_id = ? AND status = 'ended' AND relist_after_event_id IS NULL");
        $unsold->execute([(int) $closed['id']]);
        $unsold = $unsold->fetch();

        // The next auction goes live.
        $pdo->prepare("UPDATE vehicles SET status = 'active' WHERE auction_event_id = ? AND status = 'coming_soon'")->execute([(int) $next['id']]);
        $live = auction_event_schedule($next);

        // And the one after it is ready to take new stock.
        if (!autopilot_next_event($next)) {
            $after = autopilot_create_event($next, (string) $next['ends_at'], date('Y-m-d H:i:s', strtotime((string) $next['ends_at']) + $days * 86400));
            $log[] = 'Made "' . $after['title'] . '" ready for new stock.';
        }
        $pdo->prepare('UPDATE auction_events SET autopilot_done_at = NOW() WHERE id = ?')->execute([(int) $closed['id']]);
        // No bids: straight to Coming soon (Pre-Auction and finance meanwhile). Relisting on auction is the office's call.
        $back = autopilot_sweep_nobids();
        if ($back > 0) {
            $log[] = $back . ' lot(s) with no bids moved to Coming soon — on Pre-Auction and in-house finance; relist them on Vehicles when you are ready.';
        }

        $log[] = '"' . $closed['title'] . '" closed. "' . $next['title'] . '" is open with ' . $live . ' lot(s)'
            . ($relisted ? ', ' . $relisted . ' of them relisted' : '') . ', closing ' . format_datetime((string) $next['ends_at']) . '.'
            . ((int) $unsold['bids'] > 0 ? ' ' . (int) $unsold['bids'] . ' lot(s) closed with bids but did not sell: your decision.' : '');
    }
    // Any no-bid lots still sitting closed (for example from before this was automatic): Coming soon too.
    if (($swept = autopilot_sweep_nobids()) > 0) {
        $log[] = $swept . ' closed lot(s) with no bids moved to Coming soon.';
    }
    return $log;
}

/**
 * Every closed, unsold lot with no bids (and a price) goes to Coming soon in $event (default: the next
 * auction that has not opened). Lots the office chose to keep closed are left alone.
 */
function autopilot_sweep_nobids(?array $event = null): int
{
    $ids = db()->query("SELECT id FROM vehicles WHERE status = 'ended' AND bid_count = 0 AND starting_bid > 0
        AND (relist_after_event_id IS NULL OR relist_after_event_id > 0)")->fetchAll(PDO::FETCH_COLUMN);
    return $ids ? autopilot_to_coming_soon(array_map('intval', $ids), $event) : 0;
}

/**
 * What the autopilot will do next, for the admin card.
 *
 * @return array{open: ?array, next: ?array, buy_now: int, relist: array<int, int>}
 */
function autopilot_outlook(): array
{
    $pdo = db();
    $open = $pdo->query("SELECT e.*, (SELECT MAX(v.auction_ends_at) FROM vehicles v WHERE v.auction_event_id = e.id) AS closes_at,
            (SELECT COUNT(*) FROM vehicles v WHERE v.auction_event_id = e.id AND v.status = 'active') AS lots
        FROM auction_events e WHERE e.is_published = 1 AND e.starts_at <= NOW() AND e.autopilot_done_at IS NULL
        ORDER BY e.ends_at LIMIT 1")->fetch() ?: null;
    $next = $open ? autopilot_next_event($open) : null;
    if ($next) {
        $count = $pdo->prepare("SELECT COUNT(*) FROM vehicles WHERE auction_event_id = ? AND status IN ('active','coming_soon')");
        $count->execute([(int) $next['id']]);
        $next['lots'] = (int) $count->fetchColumn();
    }
    $relist = [];
    foreach ($pdo->query("SELECT relist_after_event_id AS e, COUNT(*) AS n FROM vehicles WHERE status = 'ended' AND relist_after_event_id > 0 GROUP BY relist_after_event_id") as $row) {
        $relist[(int) $row['e']] = (int) $row['n'];
    }
    return ['open' => $open, 'next' => $next, 'buy_now' => array_sum($relist), 'relist' => $relist];
}

/**
 * Unsold lots from auctions the autopilot handled, still waiting for the office.
 * relist_after_event_id: NULL = not decided, 0 = keep closed, > 0 = on Pre-Auction until that auction.
 *
 * @return array{nobids: list<array<string, mixed>>, bids: list<array<string, mixed>>}
 */
function autopilot_pending(): array
{
    if (!autopilot_ready()) {
        return ['nobids' => [], 'bids' => []];
    }
    $stmt = db()->prepare("SELECT v.id, v.slug, v.year, v.make, v.model, v.stock_code, v.lot_number, v.bid_count, v.current_bid, v.starting_bid,
            v.reserve_price, v.auction_ends_at, e.title AS event_title,
            (SELECT COALESCE(i.thumb_path, i.path) FROM vehicle_images i WHERE i.vehicle_id = v.id ORDER BY i.sort_order LIMIT 1) AS cover
        FROM vehicles v JOIN auction_events e ON e.id = v.auction_event_id
        WHERE v.status = 'ended' AND v.relist_after_event_id IS NULL AND e.autopilot_done_at IS NOT NULL AND e.autopilot_done_at >= ?
        ORDER BY e.ends_at, v.lot_number, v.id LIMIT 300");
    $stmt->execute([setting('autopilot_since', '2100-01-01 00:00:00')]);
    $out = ['nobids' => [], 'bids' => []];
    foreach ($stmt->fetchAll() as $row) {
        $out[(int) $row['bid_count'] === 0 ? 'nobids' : 'bids'][] = $row;
    }
    return $out;
}

function autopilot_pending_count(): int
{
    return autopilot_on() ? count(autopilot_pending()['nobids']) : 0;
}

/**
 * The office's answer for no-bid lots: yes = Pre-Auction while the open auction runs, then relisted
 * into the next one; no = they stay closed and are left alone. Returns how many changed.
 */
function autopilot_confirm(array $ids, bool $yes): int
{
    $ids = array_values(array_filter(array_map('intval', $ids)));
    if (!$ids) {
        return 0;
    }
    if ($yes) {
        return autopilot_to_coming_soon($ids);
    }
    $target = 0;
    $in = implode(',', array_fill(0, count($ids), '?'));
    $stmt = db()->prepare("UPDATE vehicles SET relist_after_event_id = ? WHERE id IN ({$in}) AND status = 'ended' AND bid_count = 0 AND relist_after_event_id IS NULL");
    $stmt->execute([$target, ...$ids]);
    return $stmt->rowCount();
}

// ── Wrap up and reopen (Admin → Auction events) ─────────────────────────────

/**
 * What "Wrap up and reopen" would do right now.
 *
 * @return array{with_bids: list<array>, upcoming: list<array>, no_bids: list<array>}
 */
function auction_wrap_up_preview(): array
{
    close_expired_auctions();   // lots past their closing time are settled first
    $pdo = db();
    return [
        'with_bids' => $pdo->query("SELECT v.id, v.year, v.make, v.model, v.current_bid, v.high_bidder_id, u.first_name, u.last_name, u.email"
            . (has_column('users', 'deposit_paid_at') ? ', u.deposit_paid_at' : ", NOW() AS deposit_paid_at") . (has_column('users', 'bid_mode') ? ', u.bid_mode' : '') . "
            FROM vehicles v LEFT JOIN users u ON u.id = v.high_bidder_id
            WHERE v.status = 'ended' AND v.bid_count > 0 AND v.high_bidder_id IS NOT NULL ORDER BY v.auction_ends_at")->fetchAll(),
        'upcoming' => $pdo->query("SELECT id, year, make, model, stock_code FROM vehicles WHERE status = 'coming_soon' ORDER BY category, make, model, id")->fetchAll(),
        'no_bids' => $pdo->query("SELECT id, year, make, model FROM vehicles WHERE status = 'ended' AND bid_count = 0 ORDER BY id")->fetchAll(),
    ];
}

/** A stock number for a lot that has none: MA-00123 from its id. */
function stock_code_for(int $id): string
{
    return 'MA-' . str_pad((string) $id, 5, '0', STR_PAD_LEFT);
}

/**
 * 1. Closed lots with bids: sold to the highest bidder at their bid, and each winner is
 *    emailed (mail_won: what they pay and what happens next).
 * 2. Every upcoming lot: a stock number if it has none, a lot number, and live in a new
 *    auction that runs for $days days (lot 1 closes at the end, the rest a few minutes apart).
 * 3. Closed lots with no bids: back to upcoming, ready for the next auction.
 *
 * @return array{sold: int, opened: int, back: int, event: ?array}
 */
function auction_wrap_up(int $days = 7): array
{
    $plan = auction_wrap_up_preview();
    $pdo = db();
    $hasVia = has_column('vehicles', 'sold_via');

    // 1. Sold to the highest bidder.
    $sell = $pdo->prepare("UPDATE vehicles SET status = 'sold', sold_price = current_bid, sold_at = COALESCE(auction_ends_at, NOW())"
        . ($hasVia ? ", sold_via = 'auction'" : '') . " WHERE id = ? AND status = 'ended' AND bid_count > 0");
    $soldIds = [];
    foreach ($plan['with_bids'] as $lot) {
        $sell->execute([(int) $lot['id']]);
        if ($sell->rowCount()) {
            $soldIds[] = (int) $lot['id'];
        }
    }
    if ($soldIds && function_exists('mail_after_response')) {
        mail_after_response(static fn() => mail_winners($soldIds));
    }

    // 2. Upcoming lots go live in a new auction for $days days.
    $opening = auction_open_lots(array_map(static fn($v) => (int) $v['id'], $plan['upcoming']), $days);
    $event = $opening['event'];
    $opened = $opening['opened'];

    // 3. No bids: back to upcoming (after step 2, so they wait for the next auction).
    $back = $pdo->prepare("UPDATE vehicles SET status = 'coming_soon', auction_event_id = NULL, lot_number = NULL,
            auction_starts_at = NULL, auction_ends_at = NULL" . (has_column('vehicles', 'relist_after_event_id') ? ', relist_after_event_id = NULL' : '') . "
        WHERE id = ? AND status = 'ended' AND bid_count = 0");
    $moved = 0;
    foreach ($plan['no_bids'] as $v) {
        $back->execute([(int) $v['id']]);
        $moved += $back->rowCount();
    }
    return ['sold' => count($soldIds), 'opened' => $opened, 'back' => $moved, 'event' => $event];
}

/**
 * Recent auction winners for the public site: first name, surname initial and town, the
 * vehicle and when. Never the price unless sold prices are public.
 *
 * @return list<array{name: string, vehicle: array, when: string}>
 */
function recent_winners(int $limit = 8, int $days = 60): array
{
    $rows = db()->query("SELECT v.id, u.first_name, u.last_name, u.address" . (has_column('users', 'country') ? ', u.country' : '') . "
        FROM vehicles v JOIN users u ON u.id = v.high_bidder_id
        WHERE v.status = 'sold'"
        // Only approved wins: the deposit is in, or the office bids for them.
        . (has_column('users', 'deposit_paid_at') ? ' AND (u.deposit_paid_at IS NOT NULL' . (has_column('users', 'bid_mode') ? " OR u.bid_mode = 'assisted'" : '') . ')' : '') . "
          AND " . (has_column('vehicles', 'sold_via') ? "(v.sold_via IS NULL OR v.sold_via = 'auction') AND " : '') . "
              COALESCE(v.sold_at, v.auction_ends_at) > NOW() - INTERVAL " . max(1, $days) . " DAY
        ORDER BY COALESCE(v.sold_at, v.auction_ends_at) DESC LIMIT " . (int) $limit)->fetchAll();
    if (!$rows) {
        return [];
    }
    $lots = [];
    foreach (fetch_vehicles('v.id IN (' . implode(',', array_map(static fn($r) => (int) $r['id'], $rows)) . ')', [], 'v.id', $limit) as $v) {
        $lots[(int) $v['id']] = $v;
    }
    $out = [];
    foreach ($rows as $r) {
        if (!isset($lots[(int) $r['id']])) {
            continue;
        }
        $initial = mb_strtoupper(mb_substr(trim((string) $r['last_name']), 0, 1));
        $town = bidder_town((string) $r['address'], (string) ($r['country'] ?? 'ZA'));
        $out[] = ['first' => trim((string) $r['first_name']), 'name' => trim(trim((string) $r['first_name']) . ($initial !== '' ? ' ' . $initial . '.' : '')) . ($town !== '' ? ' from ' . $town : ''),
            'vehicle' => $lots[(int) $r['id']], 'when' => (string) ($lots[(int) $r['id']]['sold_at'] ?? $lots[(int) $r['id']]['auction_ends_at'])];
    }
    return $out;
}

/**
 * Short congratulations for the public winners list. A different one on every card, and the
 * order changes each week, so the list never reads the same.
 *
 * @return list<string>
 */
function winner_quotes(): array
{
    $quotes = [
        'Congratulations — the keys are nearly yours!',
        'Well bid! Enjoy the road ahead.',
        'A smart buy. Congratulations!',
        'Patience paid off. Enjoy it!',
        'Congratulations on a great win — travel safe!',
        'The hammer fell your way. Well done!',
        'From bid to keys — congratulations!',
        'Another happy winner. Enjoy every trip!',
        'Great timing, great buy. Congratulations!',
        'Well done! May it serve you for many years.',
        'You bid, you won. Congratulations!',
        'Ready for work — congratulations on your win!',
        'Sharp bidding! Congratulations from all of us.',
        'Congratulations — a fine addition to your fleet!',
    ];
    mt_srand((int) date('oW'));   // the same order all week, a new one next week
    shuffle($quotes);
    mt_srand();
    return $quotes;
}

/**
 * Puts lots on auction now, in a new auction that runs for $days days: a stock number for any
 * lot without one, lot numbers in order, lot 1 closing at the end and the rest a few minutes
 * apart. Takes upcoming lots and closed lots that had no bids (their old dates are replaced);
 * anything else in $ids is left alone. Used by Wrap up and reopen and by Vehicles & lots.
 *
 * @return array{opened: int, event: ?array}
 */
function auction_open_lots(array $ids, int $days = 7): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (!$ids) {
        return ['opened' => 0, 'event' => null];
    }
    $pdo = db();
    $in = implode(',', $ids);
    $lots = $pdo->query("SELECT id FROM vehicles WHERE id IN ({$in}) AND (status = 'coming_soon' OR (status = 'ended' AND bid_count = 0))
        ORDER BY category, make, model, id")->fetchAll(PDO::FETCH_COLUMN);
    if (!$lots) {
        return ['opened' => 0, 'event' => null];
    }
    $days = max(1, min(30, $days));
    $ends = strtotime(date('Y-m-d H:00:00', time() + $days * 86400 + 3600));   // on the hour, $days days on
    // An auction already open that closes the same day takes the lots (numbered after its last lot),
    // so pressing the button twice doesn't make two auctions.
    $same = $pdo->prepare("SELECT * FROM auction_events WHERE DATE(ends_at) = ? AND is_published = 1 AND starts_at <= NOW() AND ends_at > NOW()
        ORDER BY id DESC LIMIT 1");
    $same->execute([date('Y-m-d', $ends)]);
    $event = $same->fetch() ?: null;
    $lotNo = 0;
    if ($event) {
        $next = $pdo->prepare('SELECT COALESCE(MAX(lot_number), 0) FROM vehicles WHERE auction_event_id = ?');
        $next->execute([(int) $event['id']]);
        $lotNo = (int) $next->fetchColumn();
    } else {
        $like = $pdo->query('SELECT * FROM auction_events ORDER BY id DESC LIMIT 1')->fetch() ?: [];
        $event = autopilot_create_event($like, date('Y-m-d H:i:s'), date('Y-m-d H:i:s', $ends));
    }
    $code = $pdo->prepare("UPDATE vehicles SET stock_code = ? WHERE id = ? AND (stock_code IS NULL OR stock_code = '')");
    $open = $pdo->prepare("UPDATE vehicles SET status = 'active', auction_event_id = ?, lot_number = ?, current_bid = NULL,
            high_bidder_id = NULL" . (has_column('vehicles', 'relist_after_event_id') ? ', relist_after_event_id = NULL' : '') . "
        WHERE id = ? AND (status = 'coming_soon' OR (status = 'ended' AND bid_count = 0))");
    $opened = 0;
    foreach ($lots as $id) {
        $code->execute([stock_code_for((int) $id), (int) $id]);
        $open->execute([(int) $event['id'], ++$lotNo, (int) $id]);
        $opened += $open->rowCount();
    }
    auction_event_schedule($event);
    return ['opened' => $opened, 'event' => $event];
}

/**
 * No bids: back to Coming soon (not live), out of any auction — on Pre-Auction and in-house finance
 * straight away. Relisting them on auction stays the office's decision (Vehicles → put on auction,
 * or Wrap up and reopen). Lots with bids are never moved. $event is ignored (kept for older calls).
 */
function autopilot_to_coming_soon(array $ids, ?array $event = null): int
{
    $ids = array_values(array_filter(array_map('intval', $ids)));
    if (!$ids) {
        return 0;
    }
    $move = db()->prepare("UPDATE vehicles SET status = 'coming_soon', current_bid = NULL, high_bidder_id = NULL, auction_event_id = NULL, lot_number = NULL,
            auction_starts_at = NULL, auction_ends_at = NULL" . (has_column('vehicles', 'relist_after_event_id') ? ', relist_after_event_id = NULL' : '') . "
        WHERE id = ? AND status IN ('ended','active') AND bid_count = 0");
    $done = 0;
    foreach ($ids as $id) {
        $move->execute([$id]);
        $done += $move->rowCount();
    }
    return $done;
}
