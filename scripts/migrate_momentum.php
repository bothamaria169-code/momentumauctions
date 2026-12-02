<?php
/**
 * Brings the data of the old Momentum Auctions site across into this system.
 *
 * The old site keeps its own database (momentum_auction locally, momentumauctions_database
 * on cPanel); this script only READS it, so it stays as it is for a rollback. Rows keep their
 * old ids, so old links such as auction.php?id=7 still find their vehicle.
 *
 *   php scripts/migrate_momentum.php --from=momentum_auction
 *   php scripts/migrate_momentum.php --from=momentum_auction --fresh
 *   php scripts/migrate_momentum.php --from=momentum_auction --relist-at="2026-12-10 10:00"
 *
 * Options
 *   --from=NAME        the old database (required). Same server and login as DB_* in .env,
 *                      unless --from-user / --from-pass are given.
 *   --fresh            empty the tables this script fills first (users included). Run it on a
 *                      new database only.
 *   --relist-at=WHEN   lots still unsold go into a new weekly auction whose first lot closes at
 *                      WHEN, closing 2 minutes apart. Without it every lot keeps its old times
 *                      and the auction autopilot deals with the ones that already closed.
 *   --pretend          count what would be copied, change nothing.
 *
 * Running it twice is harmless: every row is matched on its id and updated.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/config.php';

$opts = getopt('', ['from:', 'from-user:', 'from-pass:', 'fresh', 'relist-at:', 'pretend']);
$from = (string) ($opts['from'] ?? '');
if (!preg_match('/^[A-Za-z0-9_]+$/', $from)) {
    fwrite(STDERR, "Say which database to read from, e.g. --from=momentum_auction\n");
    exit(1);
}
if ($from === DB_NAME) {
    fwrite(STDERR, "--from must be the OLD database, not " . DB_NAME . " (the one in .env).\n");
    exit(1);
}
$pretend = isset($opts['pretend']);

$old = new PDO(
    sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', DB_HOST, DB_PORT, $from),
    (string) ($opts['from-user'] ?? DB_USER),
    (string) ($opts['from-pass'] ?? DB_PASS),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);
$pdo = db();

$oldHas = static function (string $table) use ($old): bool {
    $stmt = $old->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
    $stmt->execute([$table]);
    return (bool) $stmt->fetchColumn();
};
$say = static function (string $line): void {
    echo $line, "\n";
};

// ── Helpers ────────────────────────────────────────────────────

/** Cloudinary account dkrfbur9f is switched off; every photo lives on ImageKit at the same path. */
function momentum_photo_url(?string $url): ?string
{
    $url = trim((string) $url);
    if ($url === '') {
        return null;
    }
    $url = (string) preg_replace('~^https?://res\.cloudinary\.com/dkrfbur9f/image/upload/(?:v\d+/)?~i', 'https://ik.imagekit.io/2f8m5mdk5/', $url);
    // Photos uploaded to the old server: uploads/... stays a local path.
    return ltrim($url, '/');
}

/** Car, bakkie, truck, trailer, plant or farm, from the listing name. */
function momentum_category(string $name): string
{
    $n = ' ' . strtolower($name) . ' ';
    // Whole words only: "dyna" (Toyota Dyna) must not match "Dynamique".
    $has = static fn(array $words): bool => (bool) array_filter($words,
        static fn($w) => (bool) preg_match('/(?<![a-z0-9])' . preg_quote(trim($w), '/') . '(?![a-z0-9])/', $n));
    if ($has(['trailer', 'tautliner', 'side tipper', 'lowbed', 'low bed', 'flat deck', 'interlink', 'tanker', 'semi-trailer'])) {
        return 'trailer';
    }
    if ($has(['tractor', 'harvester', 'baler', 'planter', 'john deere', 'new holland', 'massey ferguson', 'landini', 'kubota'])) {
        return 'farm';
    }
    if ($has(['excavator', 'tlb', 'loader', 'grader', 'dozer', 'forklift', 'roller', 'backhoe', 'bell ', ' cat ', 'caterpillar', 'komatsu', 'jcb', 'compactor', 'crane'])) {
        return 'plant';
    }
    if ($has(['truck', 'tipper', 'horse', 'rigid', 'actros', 'axor', 'atego', 'scania', 'volvo fh', 'volvo fm', 'hino', ' ud ', 'quester', 'man tgs', 'man tgx', 'isuzu n', 'isuzu f', 'fuso', 'canter', 'dyna', 'k2500', 'k2700', 'iveco', 'daf ', 'freightliner', 'int. ', 'international ', 'faw ', 'sinotruk', 'howo'])) {
        return 'truck';
    }
    if ($has(['bakkie', 'double cab', 'double-cab', 'single cab', 'single-cab', 'extended cab', 'super cab', 'supercab', 'club cab', 'xtra cab', 'king cab', 'p/u', 'pick-up', 'pickup', 'hilux', 'ranger', 'navara', 'np200', 'np300', 'd-max', 'dmax', 'kb ', 'amarok', 'bt-50', 'triton', 'hardbody', 'gwm steed', 'p-series', 'tunland', 'utility', 'corsa ute', 'bantam', 'ute'])) {
        return 'bakkie';
    }
    return 'car';
}

/** "2019 Ford Ranger 2.2 TDCi XL" with make "Ford" → model "Ranger 2.2 TDCi XL". */
function momentum_model(string $name, string $make, ?int $year): string
{
    $model = trim($name);
    // "2022 Renault Triber 1.0" and "Renault 2022 Triber" both become "Triber 1.0".
    for ($pass = 0; $pass < 2; $pass++) {
        $model = trim((string) preg_replace('/^(19|20)\d{2}\s+/', '', $model));
        if ($make !== '' && stripos($model, $make . ' ') === 0) {
            $model = trim(substr($model, strlen($make)));
        }
    }
    return $model !== '' ? $model : $name;
}

/** Split "Thandi van der Merwe" into first and last name. */
function momentum_split_name(string $full): array
{
    $full = trim((string) preg_replace('/\s+/', ' ', $full));
    if ($full === '') {
        return ['Momentum', 'Client'];
    }
    $parts = explode(' ', $full, 2);
    return [$parts[0], $parts[1] ?? '-'];
}

function momentum_slug(PDO $pdo, string $title, int $id): string
{
    $base = slugify($title);
    $stmt = $pdo->prepare('SELECT id FROM vehicles WHERE slug = ? AND id <> ?');
    $stmt->execute([$base, $id]);
    return $stmt->fetchColumn() ? $base . '-' . $id : $base;
}

// ── Counts first ───────────────────────────────────────────────

$count = static fn(string $t): int => $oldHas($t) ? (int) $old->query("SELECT COUNT(*) FROM `$t`")->fetchColumn() : 0;
$say("Reading {$from}: " . implode(', ', array_map(
    static fn($t) => "{$t} " . $count($t),
    ['users', 'auctions', 'auction_gallery', 'bids', 'testimonials', 'news_posts', 'purchase_requests', 'bank_detail_requests']
)));
if ($pretend) {
    $say('Pretend run: nothing changed.');
    exit(0);
}

if (isset($opts['fresh'])) {
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach (['bids', 'watchlist', 'vehicle_images', 'vehicles', 'auction_events', 'testimonials', 'blog_posts', 'news_articles', 'enquiries', 'bank_requests', 'users'] as $t) {
        $pdo->exec("TRUNCATE TABLE `$t`");
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    $say('Emptied the tables this script fills.');
}

// ── Users ──────────────────────────────────────────────────────

$userIds = [];
$upsertUser = $pdo->prepare('INSERT INTO users
    (id, first_name, last_name, email, phone, password_hash, role, status, bidder_number, bidder_status,
     is_demo, deposit_paid_at, approved_at, last_login_at, created_at)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ON DUPLICATE KEY UPDATE first_name = VALUES(first_name), last_name = VALUES(last_name), phone = VALUES(phone),
        role = VALUES(role), status = VALUES(status), bidder_status = VALUES(bidder_status), is_demo = VALUES(is_demo),
        deposit_paid_at = COALESCE(users.deposit_paid_at, VALUES(deposit_paid_at))');
$seenEmails = [];
foreach ($old->query('SELECT * FROM users ORDER BY id') as $u) {
    $email = strtolower(trim((string) $u['email']));
    if ($email === '' || isset($seenEmails[$email])) {
        continue;
    }
    $seenEmails[$email] = true;
    [$first, $last] = momentum_split_name((string) ($u['full_name'] ?: $u['name']));
    $hash = (string) ($u['password'] ?? '');
    if (!str_starts_with($hash, '$2y$') && !str_starts_with($hash, '$argon')) {
        // No usable password: they set one with "Forgot password".
        $hash = password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT);
    }
    $verified = ($u['bidder_status'] ?? '') === 'verified_bidder';
    $bidderStatus = match ($u['bidder_status'] ?? 'registered') {
        'pending_payment', 'pending_approval' => 'pending',
        'suspended' => 'declined',
        default => 'approved',
    };
    $paidAt = $verified ? ($u['pop_approved_at'] ?: $u['created_at']) : null;
    $upsertUser->execute([
        (int) $u['id'], $first, $last, $email, $u['phone'] ?: null, $hash,
        $u['role'] === 'admin' ? 'admin' : 'bidder',
        in_array($u['status'], ['suspended', 'inactive'], true) ? 'suspended' : 'active',
        $u['bidder_number'] ?: null, $bidderStatus,
        $u['role'] === 'bot' ? 1 : 0,                    // office-controlled accounts
        $paidAt, $verified ? $paidAt : null,
        $u['last_login'] ?: null, $u['created_at'] ?: date('Y-m-d H:i:s'),
    ]);
    $userIds[(int) $u['id']] = true;
}
$say('Users: ' . count($userIds));

// ── Vehicles and photos ────────────────────────────────────────

$makes = $oldHas('makes') ? $old->query('SELECT id, name FROM makes')->fetchAll(PDO::FETCH_KEY_PAIR) : [];
$upsertVehicle = $pdo->prepare('INSERT INTO vehicles
    (id, source_id, slug, stock_code, category, colour, make, model, year, mileage, fuel_type, transmission,
     description, location, price, buy_now_enabled, starting_bid, reserve_price, market_value, price_checked_at,
     auction_starts_at, auction_ends_at, status, sold_price, sold_via, sold_at, created_at)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?, ?, ?, ?, ?, ?, ?)
    ON DUPLICATE KEY UPDATE category = VALUES(category), colour = VALUES(colour), make = VALUES(make), model = VALUES(model),
        year = VALUES(year), mileage = VALUES(mileage), fuel_type = VALUES(fuel_type), transmission = VALUES(transmission),
        description = VALUES(description), price = VALUES(price), buy_now_enabled = VALUES(buy_now_enabled),
        market_value = VALUES(market_value)');
$addImage = $pdo->prepare('INSERT IGNORE INTO vehicle_images (vehicle_id, path, source_url, sort_order) VALUES (?, ?, ?, ?)');
$gallery = [];
if ($oldHas('auction_gallery')) {
    foreach ($old->query('SELECT auction_id, image_url FROM auction_gallery ORDER BY auction_id, id') as $g) {
        $gallery[(int) $g['auction_id']][] = $g['image_url'];
    }
}

$vehicleCount = 0;
$photoCount = 0;
$unsold = [];   // id => category, for --relist-at
foreach ($old->query('SELECT * FROM auctions ORDER BY id') as $a) {
    $id = (int) $a['id'];
    $make = trim((string) ($makes[$a['make_id']] ?? ''));
    $name = trim((string) $a['item_name']);
    if ($make === '') {
        $make = ucfirst(strtolower((string) strtok((string) preg_replace('/^\d{4}\s+/', '', $name), ' ')));
    }
    $year = $a['year'] ? (int) $a['year'] : (preg_match('/^(19|20)\d{2}\b/', $name, $m) ? (int) $m[0] : null);
    $buyNow = (float) ($a['buy_now_price'] ?? 0);
    $sold = (int) $a['is_sold'] === 1 || $a['sold_price'] !== null || $a['final_price'] !== null;
    $status = match (true) {
        $sold => 'sold',
        $a['status'] === 'upcoming' => 'coming_soon',
        $a['status'] === 'closed' => 'ended',
        default => 'active',
    };
    $category = momentum_category($name);
    $upsertVehicle->execute([
        $id, 'mom-' . $id, momentum_slug($pdo, $name, $id), sprintf('MA-%04d', $id), $category,
        $a['color'] ?: null, $make, momentum_model($name, $make, $year), $year,
        $a['mileage'] !== null ? (int) $a['mileage'] : null,
        $a['fuel_type'] ? ucfirst((string) $a['fuel_type']) : null,
        $a['transmission'] ? ucfirst((string) $a['transmission']) : null,
        $a['description'] ?: null, 'Randfontein, Gauteng',
        $buyNow > 0 ? $buyNow : null,
        ($a['allow_buy_now'] ?? 1) && ($a['auction_type'] ?? 'both') !== 'live' && $buyNow > 0 ? 1 : 0,
        (float) $a['start_price'],
        $buyNow > 0 ? $buyNow : null,                    // reserve: the listed price, as for BidCo's own lots
        $buyNow > 0 ? $buyNow : null,
        $a['start_time'] ?: null, $a['end_time'] ?: null,
        $status,
        $sold ? (float) ($a['sold_price'] ?? $a['final_price'] ?? 0) : null,
        $sold ? 'auction' : null,
        $sold ? ($a['sold_at'] ?: $a['sold_date'] ?: $a['end_time']) : null,
        $a['created_at'] ?: date('Y-m-d H:i:s'),
    ]);
    $vehicleCount++;
    if (!$sold && in_array($status, ['active', 'coming_soon', 'ended'], true)) {
        $unsold[$id] = $category;
    }

    $photos = $gallery[$id] ?? [];
    if ($a['image_url']) {
        array_unshift($photos, $a['image_url']);
    }
    $sort = 0;
    foreach (array_unique(array_filter(array_map('momentum_photo_url', $photos))) as $photo) {
        $addImage->execute([$id, $photo, $photo, $sort++]);
        $photoCount += $addImage->rowCount();
    }
}
$say("Vehicles: {$vehicleCount}, new photos: {$photoCount}");

// ── Bids ───────────────────────────────────────────────────────

$bidCount = 0;
if ($oldHas('bids')) {
    $addBid = $pdo->prepare('INSERT IGNORE INTO bids (id, vehicle_id, user_id, amount, channel, created_at) VALUES (?, ?, ?, ?, ?, ?)');
    foreach ($old->query('SELECT * FROM bids ORDER BY id') as $b) {
        if (!isset($userIds[(int) $b['user_id']])) {
            continue;
        }
        $addBid->execute([(int) $b['id'], (int) $b['auction_id'], (int) $b['user_id'], (float) $b['bid_amount'], 'online', $b['bid_time']]);
        $bidCount += $addBid->rowCount();
    }
    // Each lot's leading bid, bid count and high bidder, from its bids.
    $pdo->exec('UPDATE vehicles v JOIN (
            SELECT vehicle_id, COUNT(*) n, MAX(amount) top FROM bids GROUP BY vehicle_id
        ) s ON s.vehicle_id = v.id
        SET v.bid_count = s.n, v.current_bid = s.top,
            v.high_bidder_id = (SELECT b.user_id FROM bids b WHERE b.vehicle_id = v.id ORDER BY b.amount DESC, b.id LIMIT 1)');
}
$say("Bids: {$bidCount}");

// ── Weekly auctions ────────────────────────────────────────────

$groups = [
    'cars-bakkies'    => ['Cars & Bakkies', ['car', 'bakkie']],
    'trucks-trailers' => ['Trucks & Trailers', ['truck', 'trailer']],
    'farm-heavy'      => ['Farm & Heavy Equipment', ['farm', 'plant']],
];
$makeEvent = static function (string $group, string $endsAt, string $startsAt) use ($pdo, $groups): int {
    $title = 'Momentum Weekly Auction: ' . $groups[$group][0];
    $slug = slugify($title . ' ' . date('j F Y', strtotime($endsAt)));
    $find = $pdo->prepare('SELECT id FROM auction_events WHERE slug = ?');
    $find->execute([$slug]);
    if ($id = $find->fetchColumn()) {
        return (int) $id;
    }
    $pdo->prepare('INSERT INTO auction_events (title, slug, description, location, starts_at, ends_at, lot_interval_seconds)
        VALUES (?, ?, ?, ?, ?, ?, 120)')->execute([
        $title, $slug,
        'Timed online auction of ' . strtolower($groups[$group][0]) . ' released by financial institutions. Lots close two minutes apart; a bid in the final two minutes extends that lot.',
        'Online · viewing at our Randfontein auction warehouse',
        $startsAt, $endsAt,
    ]);
    return (int) $pdo->lastInsertId();
};

$relistAt = isset($opts['relist-at']) ? strtotime((string) $opts['relist-at']) : false;
$assign = $pdo->prepare("UPDATE vehicles SET auction_event_id = ?, lot_number = ?, auction_starts_at = ?, auction_ends_at = ?,
    status = IF(? = 1, 'active', status) WHERE id = ?");
$lots = 0;
$offset = 0;
foreach ($groups as $group => [, $cats]) {
    $ids = array_keys(array_filter($unsold, static fn($c) => in_array($c, $cats, true)));
    if (!$ids) {
        continue;
    }
    if ($relistAt) {
        // One new auction per group, the groups closing an hour apart, lots two minutes apart.
        $ends = date('Y-m-d H:i:s', $relistAt + 3600 * $offset++);
        $starts = date('Y-m-d H:i:s', min(time(), strtotime($ends) - 7 * 86400));
        $event = $makeEvent($group, $ends, $starts);
        foreach (array_values($ids) as $i => $id) {
            $assign->execute([$event, $i + 1, $starts, date('Y-m-d H:i:s', strtotime($ends) + 120 * $i), 1, $id]);
            $lots++;
        }
        continue;
    }
    // Keep the old times: one auction per group and closing day.
    $in = implode(',', array_map('intval', $ids));
    $byDay = [];
    foreach ($pdo->query("SELECT id, auction_starts_at, auction_ends_at FROM vehicles WHERE id IN ($in) ORDER BY auction_ends_at, id") as $v) {
        $byDay[substr((string) $v['auction_ends_at'], 0, 10)][] = $v;
    }
    foreach ($byDay as $day => $rows) {
        if ($day === '') {
            continue;
        }
        $event = $makeEvent($group, (string) $rows[0]['auction_ends_at'], (string) ($rows[0]['auction_starts_at'] ?: $rows[0]['auction_ends_at']));
        foreach ($rows as $i => $v) {
            $assign->execute([$event, $i + 1, $v['auction_starts_at'], $v['auction_ends_at'], 0, (int) $v['id']]);
            $lots++;
        }
    }
}
$say("Lots placed in weekly auctions: {$lots}" . ($relistAt ? ' (new auction from ' . date('j M Y H:i', $relistAt) . ')' : ''));

// ── Testimonials ───────────────────────────────────────────────

if ($oldHas('testimonials')) {
    $n = 0;
    $add = $pdo->prepare('INSERT INTO testimonials (id, name, location, rating, quote, photo, status, sort_order, created_at, published_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE quote = VALUES(quote), status = VALUES(status)');
    foreach ($old->query('SELECT * FROM testimonials ORDER BY id') as $t) {
        $add->execute([(int) $t['id'], $t['author_name'], $t['author_role'] ?: null, max(1, min(5, (int) ($t['rating'] ?: 5))),
            $t['content'], momentum_photo_url($t['image_url']), $t['is_active'] ? 'published' : 'hidden', (int) $t['sort_order'],
            $t['created_at'], $t['is_active'] ? $t['created_at'] : null]);
        $n++;
    }
    $say("Testimonials: {$n}");
}

// ── Articles: guides keep their /guides/<slug> address ────────

if ($oldHas('news_posts')) {
    $guides = 0;
    $news = 0;
    $addGuide = $pdo->prepare('INSERT INTO blog_posts (slug, title, meta_title, meta_description, excerpt, body_html, image_url, image_alt, status, views, written_by, published_at, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE title = VALUES(title), body_html = VALUES(body_html), status = VALUES(status)');
    $addNews = $pdo->prepare('INSERT IGNORE INTO news_articles (source, source_url, url, url_hash, title, excerpt, image_url, published_at, fetched_at, status)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?)');
    foreach ($old->query('SELECT * FROM news_posts ORDER BY id') as $p) {
        if ($p['post_type'] === 'rss') {
            $url = (string) $p['source_url'];
            if ($url !== '') {
                $addNews->execute([$p['source_name'] ?: 'News', $url, $url, md5($url), $p['title'], $p['excerpt'], $p['featured_image_url'],
                    $p['published_at'] ?: $p['created_at'], $p['is_active'] ? 'visible' : 'hidden']);
                $news += $addNews->rowCount();
            }
            continue;
        }
        $addGuide->execute([
            $p['slug'], $p['title'], mb_substr((string) ($p['meta_title'] ?: $p['title']), 0, 70),
            mb_substr((string) ($p['meta_description'] ?: $p['excerpt']), 0, 170), $p['excerpt'], $p['content'],
            $p['featured_image_url'] ?: null, $p['title'],
            $p['is_active'] ? 'published' : 'draft', (int) $p['view_count'], 'Momentum Auctions',
            $p['published_at'] ?: $p['created_at'], $p['created_at'],
        ]);
        $guides++;
    }
    $say("Guides: {$guides}, news items: {$news}");
}

// ── Open requests ──────────────────────────────────────────────

if ($oldHas('purchase_requests')) {
    $n = 0;
    $add = $pdo->prepare("INSERT INTO enquiries (type, vehicle_id, name, email, phone, subject, message, details, status, created_at)
        VALUES ('buy_now', ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    foreach ($old->query("SELECT * FROM purchase_requests WHERE status IN ('pending','approved')") as $r) {
        $add->execute([$r['auction_id'] ?: null, $r['full_name'], $r['email'], $r['phone'], 'Pre-auction request: ' . $r['vehicle_name'],
            trim((string) $r['notes']), json_encode(['id_number' => $r['id_number'], 'address' => $r['address'], 'amount' => $r['amount'], 'from_old_site' => (int) $r['id']]),
            $r['status'] === 'approved' ? 'in_progress' : 'new', $r['created_at']]);
        $n++;
    }
    $say("Open pre-auction requests: {$n}");
}
if ($oldHas('bank_detail_requests')) {
    $n = 0;
    $add = $pdo->prepare('INSERT INTO bank_requests (user_id, vehicle_id, reason, status, note, created_at, decided_at, decided_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    foreach ($old->query('SELECT * FROM bank_detail_requests') as $r) {
        if (!isset($userIds[(int) $r['user_id']])) {
            continue;
        }
        $add->execute([(int) $r['user_id'], $r['auction_id'] ?: null, mb_substr((string) ($r['reason'] ?: 'Banking details'), 0, 190),
            $r['status'] === 'rejected' ? 'declined' : $r['status'], $r['admin_note'] ? mb_substr((string) $r['admin_note'], 0, 255) : null,
            $r['created_at'], $r['processed_at'], isset($userIds[(int) $r['processed_by']]) ? (int) $r['processed_by'] : null]);
        $n++;
    }
    $say("Banking detail requests: {$n}");
}

$say('Done. Open the site: lots that already closed settle on the next page view.');
