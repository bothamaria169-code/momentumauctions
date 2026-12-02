<?php
/**
 * Maximum bids for the bidders we bid for (Bid desk → Place bid → "Auto-bid up to").
 *
 * The caller says "I'll go up to R250 000 on lot 12". The office types it in once, and the
 * site bids for them the moment anyone outbids them — the next asking bid, never more than
 * needed — until their maximum is reached. Every bid it places goes through place_bid(),
 * recorded as the office's phone bid, so the history, extensions and emails are as usual.
 *
 * Two maximums on the same lot settle at once: the higher one leads at one step above the
 * lower (or at its own maximum), instead of trading bids one step at a time.
 *
 * When someone goes past a customer's maximum it is marked exhausted, and Admin → Today lists
 * them to phone: "you've been outbid, do you want to go higher?".
 */
declare(strict_types=1);

function max_bids_ready(): bool
{
    return has_tables('max_bids');
}

/** Sets (or changes) a customer's maximum on a lot, then bids for them straight away if needed. */
function max_bid_set(int $vehicleId, int $userId, float $max, string $channel, ?int $staffId): array
{
    $vehicle = find_vehicle(null, $vehicleId);
    if (!$vehicle || !is_biddable($vehicle)) {
        return ['ok' => false, 'error' => 'Bidding on this lot is closed.'];
    }
    $max = floor($max);
    $needed = (int) $vehicle['high_bidder_id'] === $userId ? (float) ($vehicle['current_bid'] ?? 0) : min_next_bid($vehicle);
    if ($max < $needed) {
        return ['ok' => false, 'error' => 'The maximum must be at least ' . format_rand($needed) . ' (the next bid).'];
    }
    $channel = isset(BID_CHANNELS[$channel]) && $channel !== 'online' ? $channel : 'phone';
    db()->prepare('INSERT INTO max_bids (vehicle_id, user_id, max_amount, channel, created_by, active, exhausted_at, called_at)
            VALUES (?, ?, ?, ?, ?, 1, NULL, NULL)
        ON DUPLICATE KEY UPDATE max_amount = VALUES(max_amount), channel = VALUES(channel), created_by = VALUES(created_by),
            active = 1, exhausted_at = NULL, called_at = NULL')
        ->execute([$vehicleId, $userId, $max, $channel, $staffId]);
    max_bids_respond($vehicleId);
    $after = find_vehicle(null, $vehicleId);
    return ['ok' => true, 'leading' => (int) ($after['high_bidder_id'] ?? 0) === $userId, 'current' => (float) ($after['current_bid'] ?? 0)];
}

function max_bid_cancel(int $vehicleId, int $userId): void
{
    db()->prepare('UPDATE max_bids SET active = 0 WHERE vehicle_id = ? AND user_id = ?')->execute([$vehicleId, $userId]);
}

/**
 * Lets every maximum on the lot answer the latest bid. Called by place_bid() after each bid.
 */
function max_bids_respond(int $vehicleId): void
{
    static $running = false;
    if ($running || !max_bids_ready()) {
        return;
    }
    $running = true;
    try {
        $pdo = db();
        $lot = $pdo->prepare('SELECT * FROM vehicles WHERE id = ?');
        $maxes = $pdo->prepare('SELECT * FROM max_bids WHERE vehicle_id = ? AND active = 1 ORDER BY max_amount DESC, created_at ASC, id ASC');
        for ($round = 0; $round < 40; $round++) {
            $lot->execute([$vehicleId]);
            $v = $lot->fetchAll()[0] ?? null;
            if (!$v || !is_biddable($v)) {
                break;
            }
            $next = min_next_bid($v);
            $leader = (int) ($v['high_bidder_id'] ?? 0);
            $maxes->execute([$vehicleId]);
            $c = null;
            $leaderMax = null;
            foreach ($maxes->fetchAll() as $row) {
                if ((int) $row['user_id'] === $leader) {
                    $leaderMax = (float) $row['max_amount'];
                } elseif ($c === null && (float) $row['max_amount'] >= $next) {
                    $c = $row;   // the highest maximum that can still bid
                }
            }
            if ($c === null) {
                break;
            }
            // Against another maximum, jump straight past it (or to our own limit) in one bid.
            $amount = $next;
            if ($leaderMax !== null) {
                $amount = max($next, min((float) $c['max_amount'], $leaderMax + bid_increment($leaderMax, $v['category'] ?? null)));
                $amount = min($amount, $next * 3);   // place_bid() refuses wild jumps; the next round carries on
            }
            $result = place_bid($vehicleId, (int) $c['user_id'], $amount, (string) $c['channel'], $c['created_by'] !== null ? (int) $c['created_by'] : null);
            if (empty($result['ok'])) {
                $pdo->prepare('UPDATE max_bids SET active = 0 WHERE id = ?')->execute([(int) $c['id']]);
                error_log('Max bid ' . $c['id'] . ' stopped: ' . ($result['error'] ?? ''));
            }
        }
        // Anyone now outbid past their maximum: the office phones them (Admin → Today).
        $lot->execute([$vehicleId]);
        if ($v = $lot->fetchAll()[0] ?? null) {
            $pdo->prepare('UPDATE max_bids SET exhausted_at = NOW() WHERE vehicle_id = ? AND active = 1 AND exhausted_at IS NULL
                    AND user_id <> ? AND max_amount < ?')
                ->execute([$vehicleId, (int) ($v['high_bidder_id'] ?? 0), min_next_bid($v)]);
        }
    } finally {
        $running = false;
    }
}

/** @return array<int, list<array<string, mixed>>> vehicle id => active maximums with names */
function max_bids_for(array $vehicleIds): array
{
    if (!$vehicleIds || !max_bids_ready()) {
        return [];
    }
    $in = implode(',', array_fill(0, count($vehicleIds), '?'));
    $stmt = db()->prepare("SELECT m.*, u.first_name, u.last_name FROM max_bids m JOIN users u ON u.id = m.user_id
        WHERE m.vehicle_id IN ({$in}) AND m.active = 1 ORDER BY m.max_amount DESC");
    $stmt->execute(array_map('intval', $vehicleIds));
    $out = [];
    foreach ($stmt->fetchAll() as $row) {
        $out[(int) $row['vehicle_id']][] = $row;
    }
    return $out;
}
