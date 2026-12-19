<?php
/**
 * Database updates, in order. Each step reports true when it changed something, so the
 * whole list is safe to run as often as you like.
 *
 * Used by scripts/migrate.php (command line) and Admin → System check (a button).
 */
declare(strict_types=1);

function migration_column(PDO $pdo, string $table, string $column): ?string
{
    $stmt = $pdo->prepare('SELECT COLUMN_TYPE FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
    $stmt->execute([$table, $column]);
    $type = $stmt->fetchColumn();
    return $type === false ? null : (string) $type;
}

function migration_index(PDO $pdo, string $table, string $index): bool
{
    $stmt = $pdo->prepare('SELECT 1 FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?');
    $stmt->execute([$table, $index]);
    return (bool) $stmt->fetchColumn();
}

function migration_table(PDO $pdo, string $table): bool
{
    $stmt = $pdo->prepare('SELECT 1 FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
    $stmt->execute([$table]);
    return (bool) $stmt->fetchColumn();
}

/** Creates a table using its definition in database/schema.sql, so there is one source of truth. */
function migration_create(PDO $pdo, string $table): bool
{
    if (migration_table($pdo, $table)) {
        return false;
    }
    $schema = (string) file_get_contents(APP_ROOT . '/database/schema.sql');
    $pattern = '~CREATE TABLE IF NOT EXISTS ' . preg_quote($table, '~') . '\s*\(.*?\)\s*ENGINE=[^;]*;~s';
    if (!preg_match($pattern, $schema, $match)) {
        throw new RuntimeException("Could not find the {$table} table in database/schema.sql");
    }
    $pdo->exec($match[0]);
    return true;
}

/** @return array<string, Closure(PDO): bool> */
function migrations(): array
{
    return [
        'vehicles.partner — which auction partner a lot came from' => static function (PDO $pdo): bool {
            if (migration_column($pdo, 'vehicles', 'partner') !== null) {
                return false;
            }
            $pdo->exec("ALTER TABLE vehicles ADD COLUMN partner VARCHAR(80) NULL
                COMMENT 'Auction partner the lot was sourced from' AFTER source_id");
            return true;
        },
        'vehicles.colour' => static function (PDO $pdo): bool {
            if (migration_column($pdo, 'vehicles', 'colour') !== null) {
                return false;
            }
            $pdo->exec('ALTER TABLE vehicles ADD COLUMN colour VARCHAR(40) NULL AFTER body_type');
            return true;
        },
        'vehicles.category — cars and bakkies allowed' => static function (PDO $pdo): bool {
            $type = migration_column($pdo, 'vehicles', 'category');
            if ($type === null || str_contains($type, "'car'")) {
                return false;
            }
            $pdo->exec("ALTER TABLE vehicles MODIFY COLUMN category
                ENUM('car','bakkie','truck','trailer','plant') NOT NULL DEFAULT 'car'");
            return true;
        },
        'index on vehicles.partner' => static function (PDO $pdo): bool {
            if (migration_index($pdo, 'vehicles', 'idx_vehicles_partner')) {
                return false;
            }
            $pdo->exec('ALTER TABLE vehicles ADD KEY idx_vehicles_partner (partner)');
            return true;
        },
        'users.alt_phone' => static function (PDO $pdo): bool {
            if (migration_column($pdo, 'users', 'alt_phone') !== null) {
                return false;
            }
            $pdo->exec('ALTER TABLE users ADD COLUMN alt_phone VARCHAR(40) NULL AFTER bidder_number');
            return true;
        },
        'users.id_number' => static function (PDO $pdo): bool {
            if (migration_column($pdo, 'users', 'id_number') !== null) {
                return false;
            }
            $pdo->exec("ALTER TABLE users ADD COLUMN id_number VARCHAR(30) NULL
                COMMENT 'SA ID or passport, captured for FICA on bidder registration' AFTER alt_phone");
            return true;
        },
        'users.address' => static function (PDO $pdo): bool {
            if (migration_column($pdo, 'users', 'address') !== null) {
                return false;
            }
            $pdo->exec('ALTER TABLE users ADD COLUMN address VARCHAR(255) NULL AFTER id_number');
            return true;
        },
        'users.country — where the client lives; outside South Africa a passport is required' => static function (PDO $pdo): bool {
            if (migration_column($pdo, 'users', 'country') !== null) {
                return false;
            }
            $pdo->exec("ALTER TABLE users ADD COLUMN country CHAR(2) NOT NULL DEFAULT 'ZA'
                COMMENT 'ISO code; outside ZA the id_number is a passport' AFTER address");
            return true;
        },
        'users.google_id — accounts that log in with Google' => static function (PDO $pdo): bool {
            if (migration_column($pdo, 'users', 'google_id') !== null) {
                return false;
            }
            $pdo->exec("ALTER TABLE users ADD COLUMN google_id VARCHAR(64) NULL
                COMMENT 'Google account id (sub) for Continue with Google' AFTER password_hash,
                ADD UNIQUE KEY uq_users_google_id (google_id)");
            return true;
        },
        'users.bidder_status — pending / approved / declined' => static function (PDO $pdo): bool {
            if (migration_column($pdo, 'users', 'bidder_status') !== null) {
                return false;
            }
            // Everyone who already has an account stays approved, so nothing changes for them.
            $pdo->exec("ALTER TABLE users ADD COLUMN bidder_status
                ENUM('pending','approved','declined') NOT NULL DEFAULT 'approved' AFTER address");
            $pdo->exec('ALTER TABLE users ADD COLUMN approved_at DATETIME NULL AFTER bidder_status');
            $pdo->exec("UPDATE users SET bidder_status = 'approved', approved_at = created_at WHERE approved_at IS NULL");
            return true;
        },
        'vehicles.dekra_grade and dekra_url' => static function (PDO $pdo): bool {
            if (migration_column($pdo, 'vehicles', 'dekra_grade') !== null) {
                return false;
            }
            $pdo->exec("ALTER TABLE vehicles ADD COLUMN dekra_grade VARCHAR(40) NULL
                COMMENT 'e.g. DEKRA Grade A' AFTER vehicle_condition");
            $pdo->exec("ALTER TABLE vehicles ADD COLUMN dekra_url VARCHAR(255) NULL
                COMMENT 'Link to the inspection report, if there is one' AFTER dekra_grade");
            // Partner lots already carry their grade in the condition field.
            $pdo->exec("UPDATE vehicles SET dekra_grade = vehicle_condition
                WHERE dekra_grade IS NULL AND vehicle_condition LIKE 'DEKRA%'");
            return true;
        },
        'testimonials table' => static fn(PDO $pdo): bool => migration_create($pdo, 'testimonials'),
        'bank_requests table' => static fn(PDO $pdo): bool => migration_create($pdo, 'bank_requests'),
        'settings table' => static fn(PDO $pdo): bool => migration_create($pdo, 'settings'),
        'email_log table' => static fn(PDO $pdo): bool => migration_create($pdo, 'email_log'),
        'payments table' => static fn(PDO $pdo): bool => migration_create($pdo, 'payments'),
        'password_resets table' => static fn(PDO $pdo): bool => migration_create($pdo, 'password_resets'),
        'invoices table' => static fn(PDO $pdo): bool => migration_create($pdo, 'invoices'),
        'refund_requests table' => static fn(PDO $pdo): bool => migration_create($pdo, 'refund_requests'),
        'newsletter_subscribers table' => static fn(PDO $pdo): bool => migration_create($pdo, 'newsletter_subscribers'),
        'newsletter_campaigns table' => static fn(PDO $pdo): bool => migration_create($pdo, 'newsletter_campaigns'),
        'social_posts table — daily posts to Facebook, Instagram and Telegram' => static fn(PDO $pdo): bool => migration_create($pdo, 'social_posts'),
        'announcements table' => static fn(PDO $pdo): bool => migration_create($pdo, 'announcements'),
        'auction_events.is_featured' => static function (PDO $pdo): bool {
            if (migration_column($pdo, 'auction_events', 'is_featured') !== null) {
                return false;
            }
            $pdo->exec("ALTER TABLE auction_events ADD COLUMN is_featured TINYINT(1) NOT NULL DEFAULT 0
                COMMENT 'Pinned to the top of the auctions page' AFTER is_published");
            return true;
        },
        'news_articles table' => static fn(PDO $pdo): bool => migration_create($pdo, 'news_articles'),
        'blog_posts table — buying guides written by AI' => static fn(PDO $pdo): bool => migration_create($pdo, 'blog_posts'),
        'dealers table — dealerships we take stock from' => static fn(PDO $pdo): bool => migration_create($pdo, 'dealers'),
        'Auction Hub Group taken off the lots (stock codes, descriptions, auction names)' => static function (PDO $pdo): bool {
            $changed = 0;
            // AHG-521 → BC-521 (bidders and staff still quote the same number).
            $changed += $pdo->exec("UPDATE vehicles SET stock_code = CONCAT('BC-', SUBSTRING(stock_code, 5)) WHERE stock_code LIKE 'AHG-%'");
            // The closing sentence the import added to every description.
            $changed += $pdo->exec("UPDATE vehicles SET description = TRIM(REPLACE(description,
                'Sourced through Auction Hub Group, an auction partner of Momentum Auctions. Bidding, payment and collection are handled by Momentum Auctions.', ''))
                WHERE description LIKE '%Sourced through Auction Hub Group%'");
            // The "Sourced from: Auction Hub Group · lot 521" line in the specs.
            $rows = $pdo->query("SELECT id, highlights FROM vehicles WHERE highlights LIKE '%Auction Hub%'")->fetchAll();
            $update = $pdo->prepare('UPDATE vehicles SET highlights = ? WHERE id = ?');
            foreach ($rows as $row) {
                $pairs = array_values(array_filter((array) json_decode((string) $row['highlights'], true),
                    static fn($pair) => !is_array($pair) || stripos((string) ($pair[1] ?? ''), 'Auction Hub') === false));
                $update->execute([$pairs ? json_encode($pairs, JSON_UNESCAPED_UNICODE) : null, (int) $row['id']]);
                $changed++;
            }
            // "Partner Sale — Cars & SUVs" → "Cars & SUVs Timed Auction", and their descriptions.
            if (migration_table($pdo, 'auction_events')) {
                foreach ($pdo->query("SELECT id, title, description FROM auction_events WHERE title LIKE 'Partner Sale%' OR description LIKE '%Auction Hub%'")->fetchAll() as $event) {
                    $title = preg_replace('/^Partner Sale\s*\S\s*(.+)$/u', '$1 Timed Auction', (string) $event['title']) ?? $event['title'];
                    $description = preg_replace('/\s*sourced through Auction Hub Group, a Momentum Auctions auction partner\./i', '.', (string) $event['description']) ?? $event['description'];
                    $description = str_replace('..', '.', $description);
                    $pdo->prepare('UPDATE auction_events SET title = ?, description = ? WHERE id = ?')->execute([$title, $description, (int) $event['id']]);
                    $changed++;
                }
            }
            return $changed > 0;
        },
        'Auction Hub Group taken out of the lot descriptions too' => static function (PDO $pdo): bool {
            // Their own wording: "…repossessed vehicle at Auction Hub Group." → "…repossessed vehicle."
            return $pdo->exec("UPDATE vehicles SET description = REPLACE(description, ' at Auction Hub Group.', '.')
                WHERE description LIKE '% at Auction Hub Group.%'") > 0;
        },
        'Old-site lots waiting on Price check that already follow the rule go live' => static function (PDO $pdo): bool {
            if (migration_column($pdo, 'vehicles', 'price_checked_at') === null) {
                return false;
            }
            // Own stock from the old site arrived as drafts; its opening bid is half the listed
            // price already, so those within 50–60% below are put up (live if still to close).
            return $pdo->exec("UPDATE vehicles SET market_value = price, price_checked_at = NOW(),
                    status = CASE WHEN auction_ends_at > NOW() THEN 'active' ELSE 'coming_soon' END
                WHERE status = 'draft' AND price_checked_at IS NULL AND source_id IS NOT NULL AND partner IS NULL
                  AND dealer_id IS NULL AND price > 0 AND starting_bid BETWEEN price * 0.40 - 500 AND price * 0.50 + 500") > 0;
        },
        'social_promos — promo pictures posted in the daily schedule' => static function (PDO $pdo): bool {
            if (migration_table($pdo, 'social_promos')) {
                return false;
            }
            $pdo->exec("CREATE TABLE social_promos (
                id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                image_url   VARCHAR(500) NOT NULL,
                caption     TEXT NULL,
                status      VARCHAR(10)  NOT NULL DEFAULT 'queued' COMMENT 'queued, posted or paused',
                position    INT          NOT NULL DEFAULT 0 COMMENT 'Queue order: lowest goes first',
                post_count  INT UNSIGNED NOT NULL DEFAULT 0,
                posted_at   DATETIME     NULL,
                created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY idx_promo_queue (status, position)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            return true;
        },
        'Dealer vehicles waiting approval open at the dealer\'s price, as it is' => static function (PDO $pdo): bool {
            if (migration_column($pdo, 'vehicles', 'dealer_id') === null || migration_column($pdo, 'vehicles', 'market_value') === null) {
                return false;
            }
            // They came in at 55% below the dealer's price (kept as market_value); that rule is gone.
            return $pdo->exec("UPDATE vehicles SET starting_bid = market_value
                WHERE dealer_id IS NOT NULL AND status = 'draft' AND price_checked_at IS NULL
                  AND market_value > 0 AND starting_bid <> market_value") > 0;
        },
        'Articles written every day (for the two article posts a day)' => static function (PDO $pdo): bool {
            if (!migration_table($pdo, 'settings') || !function_exists('setting') || setting('articles_daily_set') === '1') {
                return false;
            }
            set_setting('articles_daily_set', '1');   // once: an admin can lower it again afterwards
            if (setting('articles_per_week', '7') === '2') {
                set_setting('articles_per_week', '7');
                return true;
            }
            return false;
        },
        'Duplicate vehicles removed (the best copy of each kept)' => static function (PDO $pdo): bool {
            return function_exists('vehicle_duplicates_maybe') && migration_table($pdo, 'vehicle_images')
                && (int) vehicle_duplicates_maybe(true) > 0;
        },
        'vehicles.category farm — Farming Equipment apart from Heavy Equipment' => static function (PDO $pdo): bool {
            $type = (string) ($pdo->query("SHOW COLUMNS FROM vehicles LIKE 'category'")->fetch()['Type'] ?? '');
            if (str_contains($type, "'farm'")) {
                return false;
            }
            $pdo->exec("ALTER TABLE vehicles MODIFY category ENUM('car','bakkie','truck','trailer','plant','farm') NOT NULL DEFAULT 'car'");
            if (migration_table($pdo, 'vehicle_alerts')) {
                $pdo->exec("ALTER TABLE vehicle_alerts MODIFY category ENUM('car','bakkie','truck','trailer','plant','farm') NULL COMMENT 'Empty means any category'");
            }
            $pdo->exec("UPDATE vehicles SET category = 'farm' WHERE category = 'plant' AND CONCAT_WS(' ', make, model, body_type) REGEXP
                'tractor|massey|john deere|new holland|landini|kubota|case ih|deutz|claas|baler|harvester|planter|plough|sprayer|ford [0-9]{4}'");
            return true;
        },
        'dealer_skips — dealer vehicles an admin deleted are not brought back' => static function (PDO $pdo): bool {
            if (migration_table($pdo, 'dealer_skips')) {
                return false;
            }
            $pdo->exec("CREATE TABLE dealer_skips (
                dealer_id  INT UNSIGNED NOT NULL,
                dealer_ref VARCHAR(80)  NOT NULL,
                created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (dealer_id, dealer_ref)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            return true;
        },
        'dealers sync columns — nightly feed sync' => static function (PDO $pdo): bool {
            if (!migration_table($pdo, 'dealers') || migration_column($pdo, 'dealers', 'sync_enabled') !== null) {
                return false;
            }
            $pdo->exec("ALTER TABLE dealers
                ADD COLUMN sync_enabled TINYINT(1) NOT NULL DEFAULT 1 COMMENT 'Fetch the feed link every night' AFTER notes,
                ADD COLUMN new_mode VARCHAR(10) NOT NULL DEFAULT 'flag' COMMENT 'New vehicles in the feed: flag (pick them) or draft (bring all in)' AFTER sync_enabled,
                ADD COLUMN new_waiting INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Vehicles in the latest feed not taken yet' AFTER new_mode,
                ADD COLUMN feed_count INT UNSIGNED NULL COMMENT 'Vehicles in the last good feed, to spot a broken one' AFTER new_waiting,
                ADD COLUMN last_batch VARCHAR(60) NULL COMMENT 'The latest loaded feed, for the picker' AFTER feed_count,
                ADD COLUMN last_synced_at DATETIME NULL AFTER last_batch,
                ADD COLUMN last_sync_report VARCHAR(600) NULL AFTER last_synced_at");
            return true;
        },
        'vehicles.dealer_id and dealer_ref — where dealer stock came from' => static function (PDO $pdo): bool {
            if (migration_column($pdo, 'vehicles', 'dealer_id') !== null) {
                return false;
            }
            $pdo->exec("ALTER TABLE vehicles
                ADD COLUMN dealer_id INT UNSIGNED NULL COMMENT 'The dealership the vehicle came from (Admin → Dealer stock)',
                ADD COLUMN dealer_ref VARCHAR(80) NULL COMMENT 'The dealer''s own stock number, so a re-import updates instead of duplicating',
                ADD UNIQUE KEY uq_vehicles_dealer_ref (dealer_id, dealer_ref)");
            return true;
        },
        'users.is_demo — office-controlled accounts' => static function (PDO $pdo): bool {
            if (migration_column($pdo, 'users', 'is_demo') !== null) {
                return false;
            }
            $pdo->exec("ALTER TABLE users ADD COLUMN is_demo TINYINT(1) NOT NULL DEFAULT 0
                COMMENT 'Office-controlled account: in public it looks like any other bidder' AFTER bidder_status");
            return true;
        },
        'users.bid_mode — we bid on their behalf' => static function (PDO $pdo): bool {
            if (migration_column($pdo, 'users', 'bid_mode') !== null) {
                return false;
            }
            $pdo->exec("ALTER TABLE users ADD COLUMN bid_mode ENUM('self','assisted') NOT NULL DEFAULT 'self'
                COMMENT 'assisted = the office places this bidder''s bids for them' AFTER is_demo");
            $pdo->exec("ALTER TABLE users ADD COLUMN assist_reason VARCHAR(190) NULL
                COMMENT 'Why we bid for them, e.g. bids by phone, no internet access' AFTER bid_mode");
            // Accounts the office already created are the ones it bids for.
            $pdo->exec("UPDATE users SET bid_mode = 'assisted',
                assist_reason = COALESCE(assist_reason, 'Bids taken by phone')
                WHERE is_demo = 1");
            return true;
        },
        'bids.channel and bids.placed_by — who entered the bid' => static function (PDO $pdo): bool {
            if (migration_column($pdo, 'bids', 'channel') !== null) {
                return false;
            }
            $pdo->exec("ALTER TABLE bids ADD COLUMN channel ENUM('online','phone','floor','office')
                NOT NULL DEFAULT 'online' COMMENT 'How the bid reached us' AFTER ip_address");
            $pdo->exec("ALTER TABLE bids ADD COLUMN placed_by INT UNSIGNED NULL
                COMMENT 'The staff member who entered it, when the bidder did not place it themselves' AFTER channel");
            $pdo->exec('ALTER TABLE bids ADD CONSTRAINT fk_bids_staff FOREIGN KEY (placed_by)
                REFERENCES users(id) ON DELETE SET NULL');
            return true;
        },
        'vehicles.market_value and price_checked_at — new stock waits for a price check' => static function (PDO $pdo): bool {
            if (migration_column($pdo, 'vehicles', 'price_checked_at') !== null) {
                return false;
            }
            $pdo->exec("ALTER TABLE vehicles
                ADD COLUMN market_value DECIMAL(12,2) NULL COMMENT 'What it is worth: the opening bid starts 50-60% below this' AFTER reserve_price,
                ADD COLUMN price_checked_at DATETIME NULL COMMENT 'When an admin checked the prices; new stock waits as a draft until then' AFTER market_value");
            // Everything already on the site counts as checked: only new stock joins the queue.
            $pdo->exec('UPDATE vehicles SET price_checked_at = created_at');
            return true;
        },
        'vehicles.sold_via — auction, pre-auction or finance' => static function (PDO $pdo): bool {
            if (migration_column($pdo, 'vehicles', 'sold_via') !== null) {
                return false;
            }
            $pdo->exec("ALTER TABLE vehicles ADD COLUMN sold_via ENUM('auction','pre_auction','finance') NULL
                COMMENT 'Sold on auction, before the auction, or on finance' AFTER sold_price");
            // Anything already sold went through the auction unless someone says otherwise.
            $pdo->exec("UPDATE vehicles SET sold_via = 'auction' WHERE status = 'sold' AND sold_via IS NULL");
            return true;
        },
        'vehicle_alerts table — what people are waiting for' => static fn(PDO $pdo): bool => migration_create($pdo, 'vehicle_alerts'),
        'users.deposit_paid_at — whose bids count at the hammer' => static function (PDO $pdo): bool {
            if (migration_column($pdo, 'users', 'deposit_paid_at') !== null) {
                return false;
            }
            $pdo->exec("ALTER TABLE users ADD COLUMN deposit_paid_at DATETIME NULL
                COMMENT 'Registration deposit received and approved: their bids count at the hammer' AFTER approved_at");
            // Anybody whose registration deposit the office has already approved is verified
            // from the day it was approved. Everybody else waits for the office to confirm,
            // which is one button on Bidders & staff.
            if (migration_table($pdo, 'payments')) {
                $pdo->exec("UPDATE users u SET u.deposit_paid_at = (
                        SELECT MIN(COALESCE(p.decided_at, p.created_at)) FROM payments p
                        WHERE p.user_id = u.id AND p.kind = 'deposit' AND p.status = 'approved')
                    WHERE u.deposit_paid_at IS NULL");
            }
            return true;
        },
        'enquiries.type — applications for a bidder number' => static function (PDO $pdo): bool {
            $type = migration_column($pdo, 'enquiries', 'type');
            if ($type === null || str_contains($type, "'bidder'")) {
                return false;
            }
            $pdo->exec("ALTER TABLE enquiries MODIFY COLUMN type
                ENUM('contact','sell','finance','buy_now','offer','bidder') NOT NULL");
            return true;
        },
        'invoices.kind — in-house finance invoices' => static function (PDO $pdo): bool {
            $kind = migration_table($pdo, 'invoices') ? migration_column($pdo, 'invoices', 'kind') : null;
            if ($kind === null || str_contains($kind, "'finance'")) {
                return false;
            }
            $pdo->exec("ALTER TABLE invoices MODIFY COLUMN kind
                ENUM('pre_auction','finance','purchase','deposit') NOT NULL DEFAULT 'pre_auction'");
            return true;
        },
        'bank_requests.details — finance fills in the banking details per request' => static function (PDO $pdo): bool {
            if (!migration_table($pdo, 'bank_requests') || migration_column($pdo, 'bank_requests', 'details') !== null) {
                return false;
            }
            $pdo->exec("ALTER TABLE bank_requests ADD COLUMN details TEXT NULL
                COMMENT 'JSON: the banking details finance released for this request' AFTER note");
            return true;
        },
        'buyer_messages table — closing reminders and review requests' => static function (PDO $pdo): bool {
            $made = migration_create($pdo, 'buyer_messages');
            // Only sales from today on get a review request, so old and closed-out lots are left alone.
            if ($made && function_exists('setting') && setting('buyer_messages_since') === '') {
                set_setting('buyer_messages_since', date('Y-m-d H:i:s'));
            }
            return $made;
        },
        'Bidder numbers from 00004532 (old BC numbers kept as old_bidder_number)' => static function (PDO $pdo): bool {
            if (migration_column($pdo, 'users', 'old_bidder_number') !== null) {
                return false;
            }
            $pdo->exec("ALTER TABLE users ADD COLUMN old_bidder_number VARCHAR(20) NULL
                COMMENT 'the number before the 00004532 sequence, for old payment references' AFTER bidder_number");
            // Every bidder with an old-style number moves into the new sequence, in the order they
            // were verified; admins keep theirs and do not use up a number.
            $start = max(BIDDER_NUMBER_START - 1, (int) $pdo->query("SELECT COALESCE(MAX(CAST(bidder_number AS UNSIGNED)), 0)
                FROM users WHERE bidder_number REGEXP '^[0-9]+$'")->fetchColumn());
            $rows = $pdo->query("SELECT id FROM users WHERE role = 'bidder' AND bidder_number IS NOT NULL AND bidder_number <> ''
                AND bidder_number NOT REGEXP '^[0-9]+$' ORDER BY COALESCE(deposit_paid_at, approved_at, created_at), id")->fetchAll(PDO::FETCH_COLUMN);
            $move = $pdo->prepare('UPDATE users SET old_bidder_number = bidder_number, bidder_number = ? WHERE id = ?');
            foreach ($rows as $i => $id) {
                $move->execute([sprintf('%08d', $start + 1 + $i), (int) $id]);
            }
            return true;
        },
        'users.referral_code and referred_by — Bring a buyer' => static function (PDO $pdo): bool {
            if (migration_column($pdo, 'users', 'referral_code') !== null) {
                return false;
            }
            $pdo->exec("ALTER TABLE users
                ADD COLUMN referral_code VARCHAR(12) NULL COMMENT 'their personal Bring a buyer link' AFTER bid_mode,
                ADD COLUMN referred_by INT UNSIGNED NULL COMMENT 'who brought them' AFTER referral_code,
                ADD COLUMN referral_rewarded_at DATETIME NULL COMMENT 'when the referrer was rewarded for this buyer' AFTER referred_by,
                ADD UNIQUE KEY uq_users_referral_code (referral_code),
                ADD KEY idx_users_referred_by (referred_by)");
            return true;
        },
        'buyer_leads table — the potential buyers database' => static fn(PDO $pdo): bool => migration_create($pdo, 'buyer_leads'),
        'vehicles.relist_after_event_id — auction autopilot: unsold lots sit out one auction on Cash Deal' => static function (PDO $pdo): bool {
            if (migration_column($pdo, 'vehicles', 'relist_after_event_id') !== null) {
                return false;
            }
            $pdo->exec("ALTER TABLE vehicles ADD COLUMN relist_after_event_id INT UNSIGNED NULL
                COMMENT 'Auction autopilot: on Cash Deal until this auction closes, then relisted in the next one' AFTER auction_event_id,
                ADD KEY idx_vehicles_relist (relist_after_event_id)");
            return true;
        },
        'vehicles.no_reserve — lots that sell to the highest bid' => static function (PDO $pdo): bool {
            if (migration_column($pdo, 'vehicles', 'no_reserve') !== null) {
                return false;
            }
            $pdo->exec("ALTER TABLE vehicles ADD COLUMN no_reserve TINYINT(1) NOT NULL DEFAULT 0
                COMMENT 'Sells to the highest bid, shown as No reserve' AFTER reserve_price");
            return true;
        },
        'lot_followers table — people who asked for WhatsApp updates on a lot' => static fn(PDO $pdo): bool => migration_create($pdo, 'lot_followers'),
        'dealer names removed from vehicle descriptions' => static function (PDO $pdo): bool {
            // Descriptions copied from a dealer's website ("… for sale in Vereeniging from EAE Motors").
            // Safe to run again: a clean description is left as it is.
            $changed = false;
            $update = $pdo->prepare('UPDATE vehicles SET description = ? WHERE id = ?');
            foreach ($pdo->query("SELECT id, description FROM vehicles WHERE description IS NOT NULL AND description <> ''") as $row) {
                $clean = dealer_text_clean((string) $row['description']);
                if ($clean !== (string) $row['description']) {
                    $update->execute([$clean !== '' ? $clean : null, (int) $row['id']]);
                    $changed = true;
                }
            }
            return $changed;
        },
        'max_bids table — automatic bids up to a phone bidder\'s maximum' => static fn(PDO $pdo): bool => migration_create($pdo, 'max_bids'),
        'career_intakes table — careers: intakes for entry-level advertisers' => static fn(PDO $pdo): bool => migration_create($pdo, 'career_intakes'),
        'career_applications table — careers: applicants and their own links' => static fn(PDO $pdo): bool => migration_create($pdo, 'career_applications'),
        'career_leads table — careers: leads each applicant brings' => static fn(PDO $pdo): bool => migration_create($pdo, 'career_leads'),
        'career_proofs table — careers: screenshots of the adverts applicants posted' => static fn(PDO $pdo): bool => migration_create($pdo, 'career_proofs'),
        'career_documents table — careers: hiring documents' => static fn(PDO $pdo): bool => migration_create($pdo, 'career_documents'),
        'career_commissions table — careers: commission from estimate to paid' => static fn(PDO $pdo): bool => migration_create($pdo, 'career_commissions'),
        'career_vacancies table — careers: open roles' => static fn(PDO $pdo): bool => migration_create($pdo, 'career_vacancies'),
        'career_applications.vacancy_id — the role a candidate works towards' => static function (PDO $pdo): bool {
            if (migration_column($pdo, 'career_applications', 'vacancy_id') !== null) {
                return false;
            }
            $pdo->exec("ALTER TABLE career_applications ADD COLUMN vacancy_id INT UNSIGNED NULL");
            return true;
        },
        'career_applications: interview answers, ratings, Academy, Bring a friend, POPIA consent, tax number' => static function (PDO $pdo): bool {
            $changed = false;
            foreach (['answers' => 'TEXT NULL', 'review_rating' => 'TINYINT UNSIGNED NULL', 'interview_rating' => 'TINYINT UNSIGNED NULL', 'interview_notes' => 'TEXT NULL',
                    'academy' => 'TEXT NULL', 'referred_by' => 'INT UNSIGNED NULL', 'consent_at' => 'DATETIME NULL', 'tax_number' => 'VARCHAR(30) NULL'] as $col => $def) {
                if (migration_column($pdo, 'career_applications', $col) === null) {
                    $pdo->exec("ALTER TABLE career_applications ADD COLUMN {$col} {$def}");
                    $changed = true;
                }
            }
            return $changed;
        },
        'career_vacancies.places — 30 places per role' => static function (PDO $pdo): bool {
            if (!migration_table($pdo, 'career_vacancies') || migration_column($pdo, 'career_vacancies', 'places') !== null) {
                return false;
            }
            $pdo->exec("ALTER TABLE career_vacancies ADD COLUMN places INT UNSIGNED NOT NULL DEFAULT 30");
            return true;
        },
        'career_vacancies: about the role and nice to have' => static function (PDO $pdo): bool {
            if (!migration_table($pdo, 'career_vacancies')) {
                return false;
            }
            $changed = false;
            foreach (['description' => 'TEXT NULL', 'nice_to_have' => 'TEXT NULL'] as $col => $def) {
                if (migration_column($pdo, 'career_vacancies', $col) === null) {
                    $pdo->exec("ALTER TABLE career_vacancies ADD COLUMN {$col} {$def}");
                    $changed = true;
                }
            }
            return $changed;
        },
        'career vacancies: the 10 Sales & Marketing roles' => static function (PDO $pdo): bool {
            // Once only, so a role the office deletes later does not come back.
            if (!migration_table($pdo, 'career_vacancies') || setting('career_vacancies_seeded') === '1') {
                return false;
            }
            $added = career_seed_vacancies();
            set_setting('career_vacancies_seeded', '1');
            return $added > 0;
        },
        'career vacancies: full descriptions for the Sales & Marketing roles' => static function (PDO $pdo): bool {
            return migration_table($pdo, 'career_vacancies') && career_vacancy_details_fill() > 0;
        },
        'career_applications: review before approval, bank account, commission rate' => static function (PDO $pdo): bool {
            $changed = false;
            if (!str_contains((string) migration_column($pdo, 'career_applications', 'status'), "'pending'")) {
                $pdo->exec("ALTER TABLE career_applications MODIFY status ENUM('pending','active','earned','interview','hired','closed','rejected') NOT NULL DEFAULT 'pending'");
                $changed = true;
            }
            $cols = [
                'has_bank' => "TINYINT(1) NOT NULL DEFAULT 0", 'bank_name' => 'VARCHAR(120) NULL', 'bank_holder' => 'VARCHAR(150) NULL',
                'bank_account' => 'VARCHAR(40) NULL', 'bank_branch' => 'VARCHAR(30) NULL', 'bank_swift' => 'VARCHAR(15) NULL',
                'bank_type' => 'VARCHAR(30) NULL', 'bank_updated_at' => 'DATETIME NULL', 'commission_rate' => 'DECIMAL(4,2) NOT NULL DEFAULT 8.00',
                'approved_at' => 'DATETIME NULL',
            ];
            foreach ($cols as $col => $def) {
                if (migration_column($pdo, 'career_applications', $col) === null) {
                    $pdo->exec("ALTER TABLE career_applications ADD COLUMN {$col} {$def}");
                    $changed = true;
                }
            }
            return $changed;
        },
        'vehicles.vin — the VIN kept private (never published; vin-policy.php); VIN-like stock codes moved into it' => static function (PDO $pdo): bool {
            if (migration_column($pdo, 'vehicles', 'vin') !== null) {
                return false;
            }
            $pdo->exec("ALTER TABLE vehicles ADD COLUMN vin VARCHAR(17) NULL COMMENT 'Private: shown only to the office and verified buyers'");
            // Dealer imports used the VIN as the public stock code when there was none: move it.
            $rows = $pdo->query("SELECT id, stock_code FROM vehicles WHERE stock_code IS NOT NULL AND CHAR_LENGTH(stock_code) = 17")->fetchAll();
            foreach ($rows as $r) {
                if (looks_like_vin((string) $r['stock_code'])) {
                    $pdo->prepare('UPDATE vehicles SET vin = ?, stock_code = ? WHERE id = ?')->execute([strtoupper((string) $r['stock_code']), 'BC-' . (int) $r['id'], (int) $r['id']]);
                }
            }
            return true;
        },
        'users.bank — which bank a bidder is with (asked when registering)' => static function (PDO $pdo): bool {
            if (migration_column($pdo, 'users', 'bank') !== null) {
                return false;
            }
            $pdo->exec("ALTER TABLE users ADD COLUMN bank VARCHAR(60) NULL COMMENT 'Which bank they are with' AFTER phone");
            return true;
        },
        'refund_requests for Cash Deal buyers without an account (enquiry_id, name, email, phone)' => static function (PDO $pdo): bool {
            if (!migration_table($pdo, 'refund_requests') || migration_column($pdo, 'refund_requests', 'enquiry_id') !== null) {
                return false;
            }
            $pdo->exec('ALTER TABLE refund_requests MODIFY user_id INT UNSIGNED NULL');
            foreach (['name' => 'VARCHAR(150) NULL', 'email' => 'VARCHAR(190) NULL', 'phone' => 'VARCHAR(40) NULL',
                      'enquiry_id' => "INT UNSIGNED NULL COMMENT 'A Cash Deal request (no account needed)'"] as $column => $type) {
                if (migration_column($pdo, 'refund_requests', $column) === null) {
                    $pdo->exec("ALTER TABLE refund_requests ADD COLUMN `{$column}` {$type}");
                }
            }
            return true;
        },
        'viewing_bookings table — bidders book viewing-day previews and collection dates' => static fn(PDO $pdo): bool => migration_create($pdo, 'viewing_bookings'),
        'users.whatsapp_alerts — bidders who want WhatsApp updates when their vehicles get bids' => static function (PDO $pdo): bool {
            if (migration_column($pdo, 'users', 'whatsapp_alerts') !== null) {
                return false;
            }
            $pdo->exec("ALTER TABLE users ADD COLUMN whatsapp_alerts TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'WhatsApp updates when a vehicle they bid on or watch gets a bid'");
            return true;
        },
        'auction_events.autopilot_done_at — auction autopilot: closings already handled' => static function (PDO $pdo): bool {
            if (migration_column($pdo, 'auction_events', 'autopilot_done_at') !== null) {
                return false;
            }
            $pdo->exec("ALTER TABLE auction_events ADD COLUMN autopilot_done_at DATETIME NULL
                COMMENT 'When the autopilot handled this auction closing' AFTER is_featured");
            return true;
        },
        'page_views table — Admin → Traffic' => static fn(PDO $pdo): bool => migration_create($pdo, 'page_views'),
        'vehicle_images.fingerprint — new stock: photos already on another vehicle' => static function (PDO $pdo): bool {
            if (migration_column($pdo, 'vehicle_images', 'fingerprint') !== null) {
                return false;
            }
            $pdo->exec("ALTER TABLE vehicle_images ADD COLUMN fingerprint CHAR(16) NULL
                COMMENT 'Difference hash of the picture, to spot the same photo on two vehicles' AFTER source_url");
            return true;
        },
    ];
}

/**
 * Runs every step and returns a line per step.
 *
 * @return array{changed: int, lines: list<array{0: bool, 1: string}>}
 */
function run_migrations(PDO $pdo): array
{
    $changed = 0;
    $lines = [];
    foreach (migrations() as $label => $step) {
        $did = $step($pdo);
        $changed += $did ? 1 : 0;
        $lines[] = [$did, $label];
    }
    return ['changed' => $changed, 'lines' => $lines];
}
