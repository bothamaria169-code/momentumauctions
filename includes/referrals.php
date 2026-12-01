<?php
/**
 * Bring a buyer: every bidder gets a personal link (register.php?ref=CODE). Somebody who
 * arrives through it is remembered for 30 days (cookie), and when they register they are
 * stored as referred_by that bidder. Once the person they brought buys a vehicle, the reward
 * is due; the office pays it and ticks it off in Admin → Bring a buyer.
 *
 * The whole thing is off until the office types the reward (setting referral_reward, e.g.
 * "R500 fuel voucher") in Admin → Bring a buyer.
 */

const REFERRAL_COOKIE = 'momentum_ref';
const REFERRAL_DAYS = 30;

function referral_reward(): string
{
    return has_tables('settings') ? trim(setting('referral_reward')) : '';
}

function referrals_on(): bool
{
    return referral_reward() !== '' && has_column('users', 'referral_code');
}

/** The bidder's own code, made the first time it is needed. */
function referral_code_for(int $userId): string
{
    $stmt = db()->prepare('SELECT referral_code FROM users WHERE id = ?');
    $stmt->execute([$userId]);
    $code = (string) $stmt->fetchColumn();
    while ($code === '') {
        $try = '';
        for ($i = 0; $i < 7; $i++) {
            $try .= 'ABCDEFGHJKMNPQRSTUVWXYZ23456789'[random_int(0, 30)];
        }
        $set = db()->prepare('UPDATE users SET referral_code = ? WHERE id = ? AND referral_code IS NULL');
        try {
            $set->execute([$try, $userId]);
            $code = $set->rowCount() > 0 ? $try : '';
        } catch (PDOException) {
            $code = '';   // taken by somebody else: draw again
        }
    }
    return $code;
}

function referral_link(string $code): string
{
    return absolute_url('register.php') . '?ref=' . rawurlencode($code);
}

/** Remembers ?ref=CODE from any page for 30 days. Called on every request (functions.php). */
function referral_capture(): void
{
    $code = strtoupper(trim((string) ($_GET['ref'] ?? '')));
    if (PHP_SAPI === 'cli' || headers_sent() || !preg_match('/^[A-Z0-9]{5,12}$/', $code)) {
        return;
    }
    setcookie(REFERRAL_COOKIE, $code, ['expires' => time() + REFERRAL_DAYS * 86400, 'path' => '/',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off', 'httponly' => true, 'samesite' => 'Lax']);
    $_COOKIE[REFERRAL_COOKIE] = $code;
}

/** The Bring a buyer code this visitor arrived with, '' when none. */
function referral_cookie(): string
{
    $code = strtoupper(trim((string) ($_COOKIE[REFERRAL_COOKIE] ?? '')));
    return preg_match('/^[A-Z0-9]{5,12}$/', $code) ? $code : '';
}

/** A fresh random code that no bidder and no buyer-database person has yet. */
function referral_new_code(): string
{
    do {
        $try = '';
        for ($i = 0; $i < 7; $i++) {
            $try .= 'ABCDEFGHJKMNPQRSTUVWXYZ23456789'[random_int(0, 30)];
        }
        $taken = db()->prepare('SELECT 1 FROM users WHERE referral_code = ?');
        $taken->execute([$try]);
    } while ($taken->fetchColumn() || (has_tables('buyer_leads') && lead_by_ref($try)));
    return $try;
}

/**
 * The person behind a code: a bidder (users.referral_code) or somebody from the buyer database
 * who asked for a link on refer.php.
 *
 * @return array{name: string, phone: string, email: string, kind: string, id: int}|null
 */
function referrer_for(string $code): ?array
{
    if ($code === '') {
        return null;
    }
    $stmt = db()->prepare('SELECT id, first_name, last_name, phone, email FROM users WHERE referral_code = ?');
    $stmt->execute([$code]);
    if ($u = $stmt->fetch()) {
        return ['name' => trim($u['first_name'] . ' ' . $u['last_name']), 'phone' => (string) $u['phone'], 'email' => (string) $u['email'], 'kind' => 'bidder', 'id' => (int) $u['id']];
    }
    if (has_tables('buyer_leads') && ($l = lead_by_ref($code))) {
        return ['name' => (string) $l['name'], 'phone' => (string) $l['phone'], 'email' => (string) $l['email'], 'kind' => 'lead', 'id' => (int) $l['id']];
    }
    return null;
}

/** Links a brand-new account to whoever brought them. */
function referral_apply(int $newUserId): void
{
    $code = referral_cookie();
    if ($code === '' || !has_column('users', 'referred_by')) {
        return;
    }
    $stmt = db()->prepare('SELECT id FROM users WHERE referral_code = ? AND id <> ?');
    $stmt->execute([$code, $newUserId]);
    if ($referrer = (int) $stmt->fetchColumn()) {
        db()->prepare('UPDATE users SET referred_by = ? WHERE id = ? AND referred_by IS NULL')->execute([$referrer, $newUserId]);
    }
}

/** SQL: how many vehicles user u.id has bought (won on auction, or paid on an invoice). */
function referral_bought_sql(): string
{
    return "((SELECT COUNT(*) FROM vehicles bv WHERE bv.status = 'sold' AND bv.high_bidder_id = u.id
               AND COALESCE(bv.sold_via, 'auction') = 'auction')"
        . (has_tables('invoices') ? " + (SELECT COUNT(DISTINCT bi.vehicle_id) FROM invoices bi WHERE bi.user_id = u.id
               AND bi.status IN ('paid','deposit_paid'))" : '') . ')';
}

/** @return list<array{id: int, name: string, created_at: string, bought: int, rewarded_at: ?string}> */
function referrals_of(int $referrerId): array
{
    $stmt = db()->prepare('SELECT u.id, u.first_name, u.last_name, u.created_at, u.referral_rewarded_at, ' . referral_bought_sql() . ' AS bought
        FROM users u WHERE u.referred_by = ? ORDER BY u.created_at DESC');
    $stmt->execute([$referrerId]);
    return array_map(static fn(array $r): array => [
        'id' => (int) $r['id'], 'name' => trim($r['first_name'] . ' ' . mb_substr((string) $r['last_name'], 0, 1)) . '.',
        'created_at' => (string) $r['created_at'], 'bought' => (int) $r['bought'], 'rewarded_at' => $r['referral_rewarded_at'],
    ], $stmt->fetchAll());
}

/** Everyone who came through somebody's link, for the admin. */
function referrals_all(): array
{
    if (!has_column('users', 'referred_by')) {
        return [];
    }
    return db()->query('SELECT u.id, u.first_name, u.last_name, u.email, u.phone, u.created_at, u.referral_rewarded_at,
            r.id AS referrer_id, r.first_name AS r_first, r.last_name AS r_last, r.email AS r_email, r.phone AS r_phone,
            ' . referral_bought_sql() . ' AS bought
        FROM users u JOIN users r ON r.id = u.referred_by
        ORDER BY (u.referral_rewarded_at IS NULL) DESC, u.created_at DESC LIMIT 500')->fetchAll();
}

/** Rewards that are due and not yet paid: the admin menu badge. */
function referrals_due(): int
{
    if (!referrals_on()) {
        return 0;
    }
    return (int) db()->query('SELECT COUNT(*) FROM users u WHERE u.referred_by IS NOT NULL AND u.referral_rewarded_at IS NULL
        AND ' . referral_bought_sql() . ' > 0')->fetchColumn();
}
