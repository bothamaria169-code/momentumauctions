<?php
/**
 * More bidders from the visitors we already have:
 *
 *  - "Get updates on WhatsApp" on every lot (lot-follow.php): a name and a number, no
 *    account. The person lands in the buyer database with that vehicle, and Admin → Today
 *    lists them with a ready message when the lot is about to close.
 *  - Registrations that were started but not finished (ajax/register-start.php): the name
 *    and number are kept as a lead, and Today lists them to phone.
 *  - Watchers shown publicly once a lot has a few ("12 watching"), and "No reserve" lots
 *    badged and filterable — both make people bid.
 *  - What similar vehicles sold for, on the lot page (only when sold prices are public).
 *  - A ready-to-post "closing today" message for the WhatsApp Channel / status (Today).
 */
declare(strict_types=1);

/** Shown publicly from this many watchers; fewer would make a lot look quiet. */
const WATCHERS_PUBLIC_FROM = 3;

function lot_followers_ready(): bool
{
    return has_tables('lot_followers', 'buyer_leads');
}

/** Saves "keep me posted on this lot". Returns the lead id, 0 when the number is not usable. */
function lot_follow_add(array $vehicle, string $name, string $phone): int
{
    $leadId = lead_upsert([
        'phone' => $phone, 'name' => $name, 'source' => 'lot_updates', 'count' => 1,
        'interest' => lead_interest_for((string) $vehicle['category']),
        'vehicle_id' => (int) $vehicle['id'], 'vehicle_title' => vehicle_title($vehicle),
        'referred_code' => function_exists('referral_cookie') ? referral_cookie() : '',
    ]);
    if ($leadId > 0) {
        db()->prepare('INSERT IGNORE INTO lot_followers (vehicle_id, lead_id) VALUES (?, ?)')->execute([(int) $vehicle['id'], $leadId]);
    }
    return $leadId;
}

/** People to message: their lot closes within the next 24 hours and nobody has told them yet. */
function lot_followers_due(): array
{
    if (!lot_followers_ready()) {
        return [];
    }
    return db()->query("SELECT f.id AS follow_id, l.name, l.phone, l.opted_out_at, v.*
        FROM lot_followers f JOIN buyer_leads l ON l.id = f.lead_id JOIN vehicles v ON v.id = f.vehicle_id
        WHERE f.notified_at IS NULL AND l.opted_out_at IS NULL AND v.status = 'active'
          AND v.auction_ends_at > NOW() AND v.auction_ends_at < NOW() + INTERVAL 1 DAY
        ORDER BY v.auction_ends_at LIMIT 60")->fetchAll();
}

/** The WhatsApp message for somebody following a lot that closes soon. */
function lot_follow_message(array $row): string
{
    $first = trim(explode(' ', trim((string) $row['name']))[0]) ?: 'there';
    $bid = $row['current_bid'] !== null ? 'The bid is ' . format_rand((float) $row['current_bid']) : 'Nobody has bid yet — it opens at ' . format_rand((float) $row['starting_bid']);
    return 'Hi ' . $first . ', ' . SITE_NAME . ' here. The ' . vehicle_title($row) . ' you asked about closes '
        . format_datetime($row['auction_ends_at'], 'D \a\t H:i') . '. ' . $bid . ".\n" . absolute_link(vehicle_url($row))
        . "\nRegister to bid (2 minutes): " . absolute_url('register.php') . "\nReply STOP to stop these messages.";
}

/** Somebody typed a name and number on the registration form and has not finished yet. */
function register_started_save(string $name, string $phone, string $email = ''): int
{
    if (!has_tables('buyer_leads') || wa_number($phone) === '' || mb_strlen(trim($name)) < 2) {
        return 0;
    }
    return lead_upsert(['phone' => $phone, 'name' => $name, 'email' => $email, 'source' => 'register_started',
        'notes' => 'Started registering on the website',
        'referred_code' => function_exists('referral_cookie') ? referral_cookie() : '']);
}

/** Started registering in the last 7 days, still no account: phone them. */
function registrations_unfinished(): array
{
    if (!has_tables('buyer_leads')) {
        return [];
    }
    $done = json_decode(setting('today_called', '{}'), true) ?: [];
    $accounts = leads_accounts();
    $out = [];
    foreach (db()->query("SELECT * FROM buyer_leads WHERE source = 'register_started' AND opted_out_at IS NULL
            AND last_seen_at > NOW() - INTERVAL 7 DAY AND last_seen_at < NOW() - INTERVAL 30 MINUTE ORDER BY last_seen_at DESC LIMIT 40") as $lead) {
        if (lead_status($lead, $accounts) === 'none' && !isset($done['reg' . $lead['id']])) {
            $out[] = $lead;
        }
    }
    return $out;
}

/** "No reserve" for a lot the office marked so. */
function lot_no_reserve(array $v): bool
{
    return !empty($v['no_reserve']);
}

/** "12 watching", or '' while there are too few to show. */
function watchers_label(array $v): string
{
    $n = (int) ($v['watch_count'] ?? 0);
    return $n >= WATCHERS_PUBLIC_FROM ? $n . ' watching' : '';
}

/**
 * What vehicles of the same make and model family sold for — only when sold prices are
 * public, and only with at least two sales to go on.
 *
 * @return array{count: int, low: float, high: float, avg: float, link: string, name: string}|null
 */
function sold_price_hint(array $v): ?array
{
    if (!SHOW_SOLD_PRICES || !function_exists('model_family')) {
        return null;
    }
    $family = model_family((string) $v['model']);
    if ($family === '') {
        return null;
    }
    $stmt = db()->prepare("SELECT model, sold_price FROM vehicles WHERE status = 'sold' AND sold_price > 0 AND make = ? AND id <> ?
        AND COALESCE(sold_at, auction_ends_at) > NOW() - INTERVAL 24 MONTH");
    $stmt->execute([(string) $v['make'], (int) $v['id']]);
    $prices = [];
    foreach ($stmt->fetchAll() as $row) {
        if (model_family((string) $row['model']) === $family) {
            $prices[] = (float) $row['sold_price'];
        }
    }
    if (count($prices) < 2) {
        return null;
    }
    return ['count' => count($prices), 'low' => min($prices), 'high' => max($prices), 'avg' => array_sum($prices) / count($prices),
        'name' => trim($v['make'] . ' ' . $family),
        'link' => url('price-guide.php', ['make' => slugify((string) $v['make']), 'model' => slugify($family)])];
}

/** Today's post for the WhatsApp Channel or status: what closes today, and how to bid. */
function channel_post_text(): string
{
    $lots = fetch_vehicles("v.status = 'active' AND v.auction_ends_at > NOW() AND v.auction_ends_at < CURDATE() + INTERVAL 1 DAY",
        [], 'v.bid_count = 0, v.auction_ends_at ASC', 8);
    $lines = [];
    if ($lots) {
        $lines[] = '🔨 *Closing today at ' . SITE_NAME . '*';
        $lines[] = '';
        foreach ($lots as $v) {
            $lines[] = '• ' . vehicle_title($v) . ' — ' . ($v['current_bid'] !== null ? 'bid ' . format_rand((float) $v['current_bid']) : 'opens at ' . format_rand((float) $v['starting_bid']))
                . (lot_no_reserve($v) ? ' · NO RESERVE' : '') . ' · ' . format_datetime($v['auction_ends_at'], 'H:i');
            $lines[] = '  ' . absolute_link(vehicle_url($v));
        }
    } else {
        $picks = fetch_vehicles("v.status = 'active' AND v.auction_ends_at > NOW()", [], 'v.bid_count DESC, v.auction_ends_at ASC', 5);
        if (!$picks) {
            return '';
        }
        $lines[] = '🔨 *On auction now at ' . SITE_NAME . '*';
        $lines[] = '';
        foreach ($picks as $v) {
            $lines[] = '• ' . vehicle_title($v) . ' — closes ' . format_datetime($v['auction_ends_at'], 'D H:i');
            $lines[] = '  ' . absolute_link(vehicle_url($v));
        }
    }
    $lines[] = '';
    $lines[] = '📝 Register to bid: ' . absolute_url('register.php');
    $lines[] = '👀 Viewing every ' . VIEWING_DAY . ', ' . VIEWING_HOURS . ' (registered bidders).';
    return implode("\n", $lines);
}

// ── Bids to consider: open lots for one bidder, from what they told us and what they did ──

/** What the bidder asked for on My account → Find me a vehicle (latest), [] when nothing. */
function bidder_find_request(int $userId): array
{
    if (!has_tables('enquiries')) {
        return [];
    }
    $stmt = db()->prepare("SELECT details FROM enquiries WHERE user_id = ? AND details LIKE '%find_vehicle%' ORDER BY id DESC LIMIT 1");
    $stmt->execute([$userId]);
    return json_decode((string) $stmt->fetchColumn(), true) ?: [];
}

/**
 * Open lots this bidder is likely to want, best first, each with the reasons it was picked.
 * Scored on their Find me a vehicle answers (make, model, type, budget), the categories and
 * makes they have watched or bid on, and the type they chose when registering. Lots they
 * already bid on or watch are left out (they are on the board already).
 *
 * @return list<array{lot: array, reasons: list<string>}>
 */
function bidder_recommendations(int $userId, int $limit = 6): array
{
    $want = bidder_find_request($userId);
    $make = mb_strtolower(trim((string) ($want['make'] ?? '')));
    $family = function_exists('model_family') ? mb_strtolower(model_family((string) ($want['model'] ?? ''))) : '';
    $category = (string) ($want['category'] ?? '');
    $budget = (float) ($want['budget'] ?? 0);

    // What they have looked at closely: watched or bid on.
    $pdo = db();
    $seen = $pdo->prepare("SELECT v.id, v.category, v.make FROM vehicles v WHERE v.id IN (
            SELECT vehicle_id FROM bids WHERE user_id = ? UNION SELECT vehicle_id FROM watchlist WHERE user_id = ?)");
    $seen->execute([$userId, $userId]);
    $skip = $cats = $makes = [];
    foreach ($seen->fetchAll() as $row) {
        $skip[(int) $row['id']] = true;
        $cats[$row['category']] = ($cats[$row['category']] ?? 0) + 1;
        $makes[mb_strtolower((string) $row['make'])] = true;
    }
    $signup = function_exists('first_bid_interest') ? first_bid_interest($userId) : null;
    $signupCats = $signup !== null && isset(LEAD_INTERESTS[$signup]) ? LEAD_INTERESTS[$signup][1] : [];
    if ($make === '' && $category === '' && !$cats && !$signupCats) {
        return [];   // nothing to go on yet: the first-bid card covers this bidder
    }

    $out = [];
    foreach (fetch_vehicles("v.status = 'active' AND v.auction_ends_at > NOW()", [], 'v.auction_ends_at ASC', 300) as $v) {
        if (isset($skip[(int) $v['id']])) {
            continue;
        }
        $price = (float) ($v['current_bid'] ?? $v['starting_bid']);
        if ($budget > 0 && $price > $budget * 1.1) {
            continue;   // already well over what they said they can spend
        }
        $score = 0;
        $why = [];
        $vMake = mb_strtolower((string) $v['make']);
        if ($make !== '' && $vMake === $make) {
            $score += 5;
            $why[] = (string) $v['make'];
            if ($family !== '' && function_exists('model_family') && mb_strtolower(model_family((string) $v['model'])) === $family) {
                $score += 4;
                $why[0] = trim($v['make'] . ' ' . model_family((string) $v['model']));
            }
        } elseif (isset($makes[$vMake])) {
            $score += 2;
            $why[] = 'a make you watched';
        }
        if ($category !== '' && $v['category'] === $category) {
            $score += 3;
            if (!$why) {
                $why[] = category_label($v['category']);
            }
        } elseif (isset($cats[$v['category']])) {
            $score += 2;
            if (!$why) {
                $why[] = 'like the ' . strtolower(category_label($v['category'])) . ' you watched';
            }
        } elseif (in_array($v['category'], $signupCats, true)) {
            $score += 1;
            if (!$why) {
                $why[] = category_label($v['category']);
            }
        }
        if ($score === 0) {
            continue;
        }
        if ($budget > 0 && $price <= $budget) {
            $score += 2;
            $why[] = 'within your budget';
        }
        if (!empty($v['no_reserve'])) {
            $score += 1;
            $why[] = 'no reserve';
        }
        if ((int) $v['bid_count'] === 0) {
            $why[] = 'no bids yet';
        }
        $out[] = ['lot' => $v, 'reasons' => array_slice($why, 0, 3), 'score' => $score + (strtotime((string) $v['auction_ends_at']) < time() + 2 * 86400 ? 1 : 0)];
    }
    usort($out, static fn($a, $b) => [$b['score'], strtotime((string) $a['lot']['auction_ends_at'])] <=> [$a['score'], strtotime((string) $b['lot']['auction_ends_at'])]);
    return array_map(static fn($r) => ['lot' => $r['lot'], 'reasons' => $r['reasons']], array_slice($out, 0, $limit));
}
