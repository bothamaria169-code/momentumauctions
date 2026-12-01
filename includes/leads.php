<?php
/**
 * The potential buyers database (Admin → Buyer database) and the weekly WhatsApp campaign.
 *
 * Everybody who asks about a vehicle is a future customer, whether or not they register.
 * buyer_leads keeps one row per WhatsApp number: name, the vehicle they asked about, what
 * they are interested in (cars, trucks or plant) and, worked out live, whether they have
 * registered and paid. It fills itself from the website's enquiries (leads_sync()), and the
 * office adds people who WhatsApp or phone in.
 *
 * The campaign: WhatsApp does not let a website send bulk messages without the paid Business
 * API, so the site writes this week's message for each group — new stock, five vehicles worth
 * a look, the viewing day, closing times, and a line about the vehicle that person asked
 * about — and opens WhatsApp with it ready for each person. Opted-out numbers are never shown.
 */
declare(strict_types=1);

const LEAD_INTERESTS = [
    'cars'   => ['Cars & bakkies', ['car', 'bakkie'], 'fa-car-side'],
    'trucks' => ['Trucks & trailers', ['truck', 'trailer'], 'fa-truck'],
    'plant'  => ['Plant & farm', ['plant', 'farm'], 'fa-tractor'],
];

/** cars / trucks / plant from a vehicle category, or failing that from words like "tipper" or "TLB". */
function lead_interest_for(?string $category, string $text = ''): ?string
{
    foreach (LEAD_INTERESTS as $key => [, $categories]) {
        if ($category !== null && in_array($category, $categories, true)) {
            return $key;
        }
    }
    $text = strtolower($text);
    return match (true) {
        (bool) preg_match('/\b(plant|tlb|excavator|loader|grader|dozer|forklift|tractor|farm|harvester|crane)\b/', $text) => 'plant',
        (bool) preg_match('/\b(truck|trucks|trailer|tipper|horse|superlink|lowbed|tautliner|rigid|fridge|reefer)\b/', $text) => 'trucks',
        (bool) preg_match('/\b(car|cars|bakkie|bakkies|suv|sedan|hatch|hilux|ranger|polo|corolla)\b/', $text) => 'cars',
        default => null,
    };
}

/** Adds a person, or brings an existing number up to date. Returns the lead id, 0 when the number is not usable. */
function lead_upsert(array $lead): int
{
    $phone = wa_number((string) ($lead['phone'] ?? ''));
    if ($phone === '') {
        return 0;
    }
    $pdo = db();
    $find = $pdo->prepare('SELECT * FROM buyer_leads WHERE phone = ?');
    $find->execute([$phone]);
    $row = $find->fetch();
    $name = trim(mb_substr((string) ($lead['name'] ?? ''), 0, 150));
    $email = trim(mb_substr((string) ($lead['email'] ?? ''), 0, 190));
    $seen = (string) ($lead['seen_at'] ?? date('Y-m-d H:i:s'));
    if ($row) {
        $pdo->prepare('UPDATE buyer_leads SET name = COALESCE(NULLIF(?, \'\'), name), email = COALESCE(NULLIF(?, \'\'), email),
                interest = COALESCE(?, interest), vehicle_id = COALESCE(?, vehicle_id), vehicle_title = COALESCE(NULLIF(?, \'\'), vehicle_title),
                enquiries = enquiries + ?, notes = COALESCE(NULLIF(?, \'\'), notes), last_seen_at = GREATEST(last_seen_at, ?),
                referred_code = COALESCE(referred_code, NULLIF(?, \'\')) WHERE id = ?')
            ->execute([$name, $email, $lead['interest'] ?? null, $lead['vehicle_id'] ?? null, (string) ($lead['vehicle_title'] ?? ''),
                (int) ($lead['count'] ?? 0), (string) ($lead['notes'] ?? ''), $seen, lead_referred($lead, (string) ($row['ref_code'] ?? '')), (int) $row['id']]);
        return (int) $row['id'];
    }
    $pdo->prepare('INSERT INTO buyer_leads (phone, name, email, interest, vehicle_id, vehicle_title, source, enquiries, notes, referred_code, first_seen_at, last_seen_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$phone, $name !== '' ? $name : 'Buyer', $email ?: null, $lead['interest'] ?? null, $lead['vehicle_id'] ?? null,
            mb_substr((string) ($lead['vehicle_title'] ?? ''), 0, 190) ?: null, mb_substr((string) ($lead['source'] ?? 'enquiry'), 0, 40),
            (int) ($lead['count'] ?? 0), mb_substr((string) ($lead['notes'] ?? ''), 0, 255) ?: null, lead_referred($lead, '') ?: null, $seen, $seen]);
    return (int) $pdo->lastInsertId();
}

/** The Bring a buyer code a lead arrived with — never their own. */
function lead_referred(array $lead, string $ownCode): string
{
    $code = strtoupper(trim((string) ($lead['referred_code'] ?? '')));
    return preg_match('/^[A-Z0-9]{5,12}$/', $code) && $code !== $ownCode ? $code : '';
}

function lead_by_ref(string $code): ?array
{
    $stmt = db()->prepare('SELECT * FROM buyer_leads WHERE ref_code = ?');
    $stmt->execute([$code]);
    return $stmt->fetch() ?: null;
}

/**
 * A lead's own share code. A lead who is also a bidder uses their account's code, so the
 * reward lands in one place.
 */
function lead_ref_code(array $lead): string
{
    $local = '0' . substr((string) $lead['phone'], 2);   // 27821234567 → 0821234567, as most people type it
    $stmt = db()->prepare("SELECT id FROM users WHERE role = 'bidder' AND ((email <> '' AND email = ?) OR REPLACE(phone, ' ', '') IN (?, ?, ?)) LIMIT 1");
    $stmt->execute([(string) $lead['email'], (string) $lead['phone'], '+' . $lead['phone'], $local]);
    if (($uid = (int) $stmt->fetchColumn()) && has_column('users', 'referral_code')) {
        return referral_code_for($uid);
    }
    if (!empty($lead['ref_code'])) {
        return (string) $lead['ref_code'];
    }
    $code = referral_new_code();
    db()->prepare('UPDATE buyer_leads SET ref_code = ? WHERE id = ? AND ref_code IS NULL')->execute([$code, (int) $lead['id']]);
    return $code;
}

/** Share link for a code: any page works, the home page reads best in a message. */
function lead_ref_link(string $code): string
{
    return absolute_url('') . '?ref=' . rawurlencode($code);
}

/**
 * Brings in every website enquiry since the last run (sellers excluded: they are selling).
 * Cheap enough to run each time the page opens.
 */
function leads_sync(): int
{
    if (!has_tables('buyer_leads', 'enquiries')) {
        return 0;
    }
    $since = (int) setting('leads_synced_enquiry', '0');
    $stmt = db()->prepare("SELECT e.*, v.category, v.year, v.make, v.model FROM enquiries e
        LEFT JOIN vehicles v ON v.id = e.vehicle_id
        WHERE e.id > ? AND e.type <> 'sell' AND e.phone IS NOT NULL AND e.phone <> '' ORDER BY e.id LIMIT 2000");
    $stmt->execute([$since]);
    $added = 0;
    $last = $since;
    foreach ($stmt->fetchAll() as $e) {
        $details = json_decode((string) $e['details'], true) ?: [];
        $text = implode(' ', [(string) $e['subject'], (string) $e['message'], (string) ($details['looking_for'] ?? '')]);
        $added += lead_upsert([
            'phone'         => $e['phone'],
            'name'          => $e['name'],
            'email'         => $e['email'],
            'interest'      => lead_interest_for($e['category'] ?? null, $text),
            'vehicle_id'    => $e['vehicle_id'] ? (int) $e['vehicle_id'] : null,
            'vehicle_title' => $e['make'] ? trim($e['year'] . ' ' . $e['make'] . ' ' . $e['model']) : '',
            'source'        => (string) $e['type'],
            'count'         => 1,
            'seen_at'       => $e['created_at'],
            'referred_code' => (string) ($details['ref'] ?? ''),
        ]) > 0 ? 1 : 0;
        $last = (int) $e['id'];
    }
    if ($last > $since) {
        set_setting('leads_synced_enquiry', (string) $last);
    }
    return $added;
}

/**
 * Who has an account, and who has paid: keyed by WhatsApp number and by email.
 *
 * @return array{phone: array<string, string>, email: array<string, string>}  value 'paid' or 'registered'
 */
function leads_accounts(): array
{
    $map = ['phone' => [], 'email' => []];
    $paid = has_column('users', 'deposit_paid_at') ? 'deposit_paid_at' : 'NULL AS deposit_paid_at';
    foreach (db()->query("SELECT email, phone, alt_phone, {$paid} FROM users WHERE role = 'bidder'") as $u) {
        $status = !empty($u['deposit_paid_at']) ? 'paid' : 'registered';
        foreach ([$u['phone'], $u['alt_phone']] as $phone) {
            if (($n = wa_number((string) $phone)) !== '') {
                $map['phone'][$n] = $status;
            }
        }
        if ($u['email']) {
            $map['email'][strtolower((string) $u['email'])] = $status;
        }
    }
    return $map;
}

/** 'paid', 'registered' or 'none' for one lead. */
function lead_status(array $lead, array $accounts): string
{
    return $accounts['phone'][(string) $lead['phone']]
        ?? ($lead['email'] ? ($accounts['email'][strtolower((string) $lead['email'])] ?? null) : null)
        ?? 'none';
}

/** This week's campaign key, e.g. 2026-W44. */
function campaign_week(?int $time = null): string
{
    return date('o-\WW', $time ?? time());
}

/** @return list<string> vehicle categories for an interest, all of them for null */
function campaign_categories(?string $interest): array
{
    return $interest !== null && isset(LEAD_INTERESTS[$interest])
        ? LEAD_INTERESTS[$interest][1]
        : array_merge(...array_map(static fn($i) => $i[1], array_values(LEAD_INTERESTS)));
}

/**
 * Five open vehicles worth a look for a group: most watched and most bid on first, then the
 * newest, only lots with photos and at least a day left so there is time to act.
 *
 * @return list<array<string, mixed>>
 */
function campaign_picks(?string $interest, int $limit = 5): array
{
    $cats = campaign_categories($interest);
    $in = implode(',', array_fill(0, count($cats), '?'));
    return fetch_vehicles("v.status = 'active' AND v.auction_ends_at > NOW() + INTERVAL 1 DAY AND v.category IN ({$in})
        AND EXISTS (SELECT 1 FROM vehicle_images i WHERE i.vehicle_id = v.id)", $cats,
        'watch_count DESC, v.bid_count DESC, COALESCE(v.source_created_at, v.created_at) DESC', $limit);
}

/** Open lots added in the last 7 days, for the "new stock" line. */
function campaign_new_count(?string $interest): int
{
    $cats = campaign_categories($interest);
    $in = implode(',', array_fill(0, count($cats), '?'));
    $stmt = db()->prepare("SELECT COUNT(*) FROM vehicles WHERE status IN ('active','coming_soon') AND category IN ({$in})
        AND COALESCE(source_created_at, created_at) > NOW() - INTERVAL 7 DAY");
    $stmt->execute($cats);
    return (int) $stmt->fetchColumn();
}

/** The open lots in a group closing in the next 3 days, soonest first. */
function campaign_closing(?string $interest, int $limit = 3): array
{
    $cats = campaign_categories($interest);
    $in = implode(',', array_fill(0, count($cats), '?'));
    return fetch_vehicles("v.status = 'active' AND v.auction_ends_at > NOW() AND v.auction_ends_at < NOW() + INTERVAL 3 DAY AND v.category IN ({$in})",
        $cats, 'v.auction_ends_at ASC', $limit);
}

/**
 * This week's WhatsApp message for a group, and for one person when $lead is given: it opens
 * with their name and, if the vehicle they asked about is still on auction, its closing time
 * and current bid (or a line saying it has gone, with the picks as alternatives).
 */
function campaign_message(?string $interest, ?array $lead = null, ?array $picks = null): string
{
    $picks ??= campaign_picks($interest, 6);   // one spare, in case their own vehicle is among them
    $new = campaign_new_count($interest);
    $group = $interest !== null ? strtolower(LEAD_INTERESTS[$interest][0]) : 'vehicles';
    $first = $lead ? trim(explode(' ', trim((string) $lead['name']))[0]) : '';
    $lines = [];
    $lines[] = ($first !== '' && strtolower($first) !== 'buyer' ? 'Hi ' . $first . ', ' : 'Hi, ') . 'this week at *' . SITE_NAME . '* 🔨';
    if ($new > 0) {
        $lines[] = '🆕 *' . $new . ' new ' . $group . '* on auction this week.';
    }
    // Their vehicle first, when we know it.
    if ($lead && !empty($lead['vehicle_id'])) {
        $theirs = find_vehicle(null, (int) $lead['vehicle_id']);
        if ($theirs && is_biddable($theirs)) {
            $bid = (float) ($theirs['current_bid'] ?? $theirs['starting_bid']);
            $lines[] = '';
            $lines[] = '⏰ The *' . vehicle_title($theirs) . '* you asked about closes *' . format_datetime($theirs['auction_ends_at'], 'D j M \a\t H:i')
                . '* — ' . ($theirs['current_bid'] !== null ? 'current bid ' : 'opening bid ') . format_rand($bid) . '.';
            $lines[] = absolute_url('vehicle.php') . '?slug=' . rawurlencode((string) $theirs['slug']);
        } elseif ($theirs || !empty($lead['vehicle_title'])) {
            $lines[] = '';
            $lines[] = 'The ' . ($theirs ? vehicle_title($theirs) : $lead['vehicle_title']) . ' you asked about has gone — here are similar ones:';
        }
    }
    // Their own vehicle is already above: don't list it twice.
    $picks = array_values(array_filter($picks, static fn(array $v): bool => !$lead || (int) $v['id'] !== (int) ($lead['vehicle_id'] ?? 0)));
    if ($picks) {
        $lines[] = '';
        $lines[] = '⭐ *' . min(5, count($picks)) . ' worth a look:*';
        foreach (array_slice($picks, 0, 5) as $i => $v) {
            $bid = $v['current_bid'] !== null ? 'bid ' . format_rand((float) $v['current_bid']) : 'opens at ' . format_rand((float) $v['starting_bid']);
            $lines[] = ($i + 1) . '. ' . vehicle_title($v) . ' — ' . $bid . ' · closes ' . format_datetime($v['auction_ends_at'], 'D H:i');
            $lines[] = '   ' . absolute_url('vehicle.php') . '?slug=' . rawurlencode((string) $v['slug']);
        }
    }
    $closing = campaign_closing($interest);
    if ($closing) {
        $lines[] = '';
        $lines[] = '⏳ *Closing soon:* ' . implode('; ', array_map(static fn($v) => vehicle_title($v) . ' ' . format_datetime($v['auction_ends_at'], 'D H:i'), $closing));
    }
    $lines[] = '';
    $lines[] = '👀 *Viewing:* every ' . VIEWING_DAY . ', ' . VIEWING_HOURS . ' — registered bidders, bring your bidder number. Drive the lot before you bid.';
    $status = $lead['_status'] ?? 'none';
    $lines[] = $status === 'paid'
        ? '🔨 Bid online: ' . absolute_url('auctions.php')
        : '📝 Register to bid (2 minutes): ' . absolute_url('register.php');
    if ($lead && !empty($lead['id']) && referrals_on()) {
        $lines[] = '';
        $lines[] = '🎁 *Bring a buyer:* know someone looking? Send them your link — you get ' . referral_reward() . ' when they buy: '
            . lead_ref_link(lead_ref_code($lead));
    }
    $lines[] = '';
    $lines[] = 'Reply STOP and we will not message you again.';
    return implode("\n", $lines);
}

/* ---------------------------------------------------------------- follow-ups (Admin → Buyer database → Follow-ups) */

/** What a person asked about, from their latest enquiry type. */
const LEAD_WANTS = [
    'buynow'  => ['Pre-Auction', 'fa-bolt'],
    'finance' => ['In-house finance', 'fa-hand-holding-dollar'],
    'bidding' => ['Bidding / registration', 'fa-gavel'],
    'general' => ['General & chat', 'fa-comments'],
];

/** The follow-up stages, in order. */
const LEAD_STAGES = [
    'new'       => ['New — not contacted', ''],
    'contacted' => ['Contacted', 'yellow'],
    'hot'       => ['Hot — ready to buy', 'green'],
    'waiting'   => ['Waiting on them', ''],
    'won'       => ['Bought / paid', 'green'],
    'lost'      => ['Not interested', 'red'],
];

function lead_want_for(string $type): string
{
    return match ($type) {
        'offer', 'buy_now' => 'buynow',
        'finance'          => 'finance',
        'bidder'           => 'bidding',
        default            => 'general',
    };
}

/** The office's follow-up record for a lead (setting lf_<id>): stage, next date, who, when. */
function lead_followup(int $id): array
{
    $saved = json_decode(setting('lf_' . $id, ''), true);
    return (is_array($saved) ? $saved : []) + ['stage' => 'new', 'next' => '', 'by' => '', 'at' => ''];
}

function lead_followup_save(int $id, array $f): void
{
    set_setting('lf_' . $id, (string) json_encode(array_intersect_key($f, array_flip(['stage', 'next', 'by', 'at']))));
}

/** Latest enquiry per WhatsApp number: phone => [type, vehicle_id, created_at, enquiry id]. */
function lead_latest_enquiries(): array
{
    $out = [];
    foreach (db()->query("SELECT id, phone, type, vehicle_id, created_at FROM enquiries WHERE phone IS NOT NULL AND phone <> '' AND type <> 'sell' ORDER BY id DESC LIMIT 5000") as $e) {
        $n = wa_number((string) $e['phone']);
        if ($n !== '' && !isset($out[$n])) {
            $out[$n] = $e;
        }
    }
    return $out;
}

/** A ready WhatsApp follow-up for what they asked about. Friendly, no pressure. */
function lead_followup_message(array $lead, string $want): string
{
    $first = trim(explode(' ', (string) $lead['name'])[0]) ?: 'there';
    $car = trim((string) $lead['vehicle_title']);
    $link = !empty($lead['vehicle_id']) && ($v = find_vehicle(null, (int) $lead['vehicle_id'])) ? absolute_url(ltrim(vehicle_url($v), '/')) : absolute_url('inventory.php');
    $about = $car !== '' ? ' the ' . $car : ' a vehicle';
    return 'Hi ' . $first . ', this is ' . SITE_NAME . ' following up on your enquiry about' . $about . '. ' . match ($want) {
        'buynow'  => 'Do you have any questions about Pre-Auction, or would you like help with the next step? ' . $link,
        'finance' => 'Can I help you with your in-house finance quotation or the documents? No credit check. ' . absolute_url('in-house-finance.php'),
        'bidding' => 'Can I help you register to bid, or tell you when the next auction closes? ' . absolute_url('register.php'),
        default   => 'How can we help? Here is our current stock: ' . $link,
    } . ' — ' . SITE_NAME;
}

/** How many follow-ups are due today or overdue (for Today). */
function lead_followups_due(): int
{
    $n = 0;
    $today = date('Y-m-d');
    foreach (settings_all() as $name => $value) {
        if (str_starts_with($name, 'lf_') && is_array($f = json_decode((string) $value, true))
            && ($f['next'] ?? '') !== '' && $f['next'] <= $today && !in_array($f['stage'] ?? '', ['won', 'lost'], true)) {
            $n++;
        }
    }
    return $n;
}
