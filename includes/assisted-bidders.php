<?php
/**
 * Bidders the office bids for.
 *
 * Some of our buyers do not bid online themselves — they phone the office, or come in
 * and sit at the counter. Older customers and customers with a disability make up most
 * of them. Each one still gets a normal bidder account with a normal bidder number, and
 * a staff member enters their bids for them.
 *
 * On the website these accounts are ordinary bidders. They show in the ticker, in the
 * bid history and in the registered-bidder count exactly like everybody else, because
 * that is what they are: real people, bidding real money, through a different door.
 * The only difference is internal — users.bid_mode is 'assisted', every bid they place
 * records which staff member typed it in, and the office can open, edit and bid from
 * the account.
 *
 * is_demo marks an account the office created rather than the customer. It keeps those
 * accounts out of bulk e-mail (nobody signed them up for a newsletter) and nothing else.
 */
declare(strict_types=1);

/** Reserved domain: a message sent here can never reach a real person. */
const OFFICE_MAIL_DOMAIN = 'office-bidder.invalid';
/**
 * The shared password of the office accounts. Set OFFICE_PASSWORD in .env; without it a random
 * one is made once and kept in settings. Never written in the code: this repository is public.
 */
function office_password(): string
{
    $fromEnv = trim(env('OFFICE_PASSWORD'));
    if ($fromEnv !== '') {
        return $fromEnv;
    }
    $saved = setting('office_password');
    if ($saved === '') {
        $saved = 'Office-' . bin2hex(random_bytes(5));
        set_setting('office_password', $saved);
    }
    return $saved;
}

/** Why we bid for somebody. Free text is allowed too. */
const ASSIST_REASONS = [
    'Bids by phone',
    'Elderly customer — bids by phone',
    'Customer with a disability — assisted at the counter',
    'No internet access',
    'Bids from the auction floor',
    'Office account',
];

const OFFICE_FIRST_NAMES = [
    'Thabo', 'Lerato', 'Johan', 'Nandi', 'Riaan', 'Zanele', 'Pieter', 'Ayanda', 'Michelle', 'Sipho',
    'Karabo', 'Elsabe', 'Mandla', 'Chantelle', 'Vusi', 'Anja', 'Tebogo', 'Grant', 'Nomsa', 'Deon',
    'Refilwe', 'Werner', 'Palesa', 'Shaun', 'Thandeka', 'Hennie', 'Bongani', 'Marize', 'Kagiso', 'Dirk',
];

const OFFICE_LAST_NAMES = [
    'Mokoena', 'van Niekerk', 'Dlamini', 'Botha', 'Nkosi', 'Pretorius', 'Khumalo', 'Fourie', 'Mahlangu',
    'Venter', 'Sithole', 'du Plessis', 'Ndlovu', 'Steyn', 'Molefe', 'Jacobs', 'Mabaso', 'Coetzee',
    'Zulu', 'Erasmus', 'Radebe', 'Kruger', 'Maseko', 'Swanepoel', 'Mthembu', 'Nel', 'Baloyi', 'Smit',
    'Shabalala', 'Louw',
];

const OFFICE_TOWNS = [
    'Centurion', 'Pretoria', 'Midrand', 'Benoni', 'Krugersdorp', 'Sandton', 'Polokwane', 'Nelspruit',
    'Rustenburg', 'Witbank', 'Vanderbijlpark', 'Soweto', 'Bloemfontein', 'Klerksdorp', 'Mahikeng',
];

const OFFICE_COMPANIES = [
    '', '', '', 'Highveld Logistics', 'Bosveld Transport', 'Kopano Haulage', 'Lowveld Plant Hire',
    'Maroela Civils', 'Thuto Fleet Services',
];

function assisted_count(): int
{
    return (int) db()->query("SELECT COUNT(*) FROM users WHERE bid_mode = 'assisted'")->fetchColumn();
}

/**
 * Every bidder the office bids for, with how busy each one has been.
 *
 * @return list<array<string, mixed>>
 */
function assisted_users(): array
{
    return db()->query("SELECT u.*,
            (SELECT COUNT(*) FROM bids b WHERE b.user_id = u.id) AS bid_count,
            (SELECT MAX(b.created_at) FROM bids b WHERE b.user_id = u.id) AS last_bid_at,
            (SELECT COUNT(*) FROM vehicles v WHERE v.high_bidder_id = u.id AND v.status = 'active') AS leading_lots
        FROM users u
        WHERE u.bid_mode = 'assisted'
        ORDER BY u.first_name, u.last_name")->fetchAll();
}

/** One bidder the office bids for, or null. */
function assisted_user(int $id): ?array
{
    $stmt = db()->prepare("SELECT * FROM users WHERE id = ? AND bid_mode = 'assisted'");
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

/** An address at the reserved domain, unique, built from the person's name. */
function assisted_placeholder_email(string $first, string $last): string
{
    $handle = strtolower((string) preg_replace('/[^a-z]/i', '', $first . '.' . str_replace(' ', '', $last)));
    $handle = $handle !== '' ? $handle : 'bidder';
    $check = db()->prepare('SELECT COUNT(*) FROM users WHERE email = ?');
    $email = $handle . '@' . OFFICE_MAIL_DOMAIN;
    $suffix = 1;
    $check->execute([$email]);
    while ((int) $check->fetchColumn() > 0) {
        $email = $handle . ++$suffix . '@' . OFFICE_MAIL_DOMAIN;
        $check->execute([$email]);
    }
    return $email;
}

/**
 * Registers one person the office will bid for.
 *
 * Leave the e-mail blank for somebody who does not use e-mail: they get an address at a
 * reserved domain so nothing can ever be sent to a stranger by mistake, and the office
 * takes their outbid calls instead.
 *
 * @param array<string, string> $fields
 * @return array{ok: bool, id?: int, bidder_number?: string, error?: string}
 */
function assisted_add(array $fields): array
{
    $first = trim(mb_substr($fields['first_name'] ?? '', 0, 80));
    $last  = trim(mb_substr($fields['last_name'] ?? '', 0, 80));
    if ($first === '' || $last === '') {
        return ['ok' => false, 'error' => 'Give the bidder a first name and a surname.'];
    }

    $email = strtolower(trim(mb_substr($fields['email'] ?? '', 0, 190)));
    if ($email === '') {
        $email = assisted_placeholder_email($first, $last);
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'error' => 'That e-mail address does not look right. Leave it blank if they do not use e-mail.'];
    } else {
        $taken = db()->prepare('SELECT COUNT(*) FROM users WHERE email = ?');
        $taken->execute([$email]);
        if ((int) $taken->fetchColumn() > 0) {
            return ['ok' => false, 'error' => 'There is already an account with that e-mail address. Open it on Bidders & staff instead.'];
        }
    }

    $pdo = db();
    $pdo->beginTransaction();
    $pdo->prepare("INSERT INTO users (first_name, last_name, email, phone, alt_phone, id_number, address, company,
            password_hash, role, status, bidder_status, approved_at, is_demo, bid_mode, assist_reason)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'bidder', 'active', 'approved', NOW(), 1, 'assisted', ?)")
        ->execute([
            $first, $last, $email,
            trim(mb_substr($fields['phone'] ?? '', 0, 40)) ?: null,
            trim(mb_substr($fields['alt_phone'] ?? '', 0, 40)) ?: null,
            trim(mb_substr($fields['id_number'] ?? '', 0, 30)) ?: null,
            trim(mb_substr($fields['address'] ?? '', 0, 255)) ?: null,
            trim(mb_substr($fields['company'] ?? '', 0, 150)) ?: null,
            password_hash(office_password(), PASSWORD_DEFAULT),
            trim(mb_substr($fields['assist_reason'] ?? '', 0, 190)) ?: 'Bids by phone',
        ]);
    $id = (int) $pdo->lastInsertId();
    $number = bidder_number_for($id);
    // Verified from the start. The office only opens one of these for a customer it has
    // in front of it or on the phone, and whose registration it has taken, so their
    // phone bids have to stand when the lot closes like anybody else's.
    $pdo->prepare('UPDATE users SET bidder_number = ?' . (has_column('users', 'deposit_paid_at')
            ? ', deposit_paid_at = COALESCE(deposit_paid_at, NOW())' : '') . ' WHERE id = ?')
        ->execute([$number, $id]);
    assisted_set_registered($id, (string) ($fields['registered_on'] ?? ''));
    $pdo->commit();

    return ['ok' => true, 'id' => $id, 'bidder_number' => $number];
}

/**
 * The day this customer registered with us (often at the counter, long before the office put
 * them on the website), so they read like any other registered bidder rather than all
 * sharing the day they were typed in. Not in the future; blank leaves it as it is.
 */
function assisted_set_registered(int $id, string $day): void
{
    $when = $day !== '' ? strtotime($day . ' 10:00') : false;
    if (!$when || $when > time()) {
        return;
    }
    $at = date('Y-m-d H:i:s', $when);
    db()->prepare("UPDATE users SET created_at = ?, approved_at = ?" . (has_column('users', 'deposit_paid_at') ? ', deposit_paid_at = ?' : '')
        . " WHERE id = ? AND bid_mode = 'assisted'")
        ->execute(has_column('users', 'deposit_paid_at') ? [$at, $at, $at, $id] : [$at, $at, $id]);
}

/** Updates the details the office keeps on a bidder it bids for. */
function assisted_save(int $id, array $fields): bool
{
    if (!assisted_user($id)) {
        return false;
    }
    db()->prepare("UPDATE users SET first_name = ?, last_name = ?, phone = ?, alt_phone = ?,
            id_number = ?, address = ?, company = ?, assist_reason = ?
        WHERE id = ? AND bid_mode = 'assisted'")
        ->execute([
            trim(mb_substr($fields['first_name'] ?? '', 0, 80)) ?: 'Bidder',
            trim(mb_substr($fields['last_name'] ?? '', 0, 80)) ?: 'Account',
            trim(mb_substr($fields['phone'] ?? '', 0, 40)) ?: null,
            trim(mb_substr($fields['alt_phone'] ?? '', 0, 40)) ?: null,
            trim(mb_substr($fields['id_number'] ?? '', 0, 30)) ?: null,
            trim(mb_substr($fields['address'] ?? '', 0, 255)) ?: null,
            trim(mb_substr($fields['company'] ?? '', 0, 150)) ?: null,
            trim(mb_substr($fields['assist_reason'] ?? '', 0, 190)) ?: 'Bids by phone',
            $id,
        ]);
    return true;
}

/**
 * Hands an account back to the person so they can bid online themselves, or takes it
 * over again. Their bidder number, their bids and their history stay exactly as they are.
 */
function assisted_set_mode(int $id, string $mode): bool
{
    if (!in_array($mode, ['self', 'assisted'], true)) {
        return false;
    }
    $stmt = db()->prepare("UPDATE users SET bid_mode = ? WHERE id = ? AND role = 'bidder'");
    $stmt->execute([$mode, $id]);
    if ($stmt->rowCount() === 0) {
        return false;
    }
    // Taking somebody over means the office is standing behind them and entering their
    // bids, so their registration counts as settled from that moment — otherwise a staff
    // member would be typing in bids that fall away at the close. Handing them back does
    // not undo it: the money is still ours to account for.
    if ($mode === 'assisted') {
        mark_deposit_paid($id);
    }
    return true;
}

/** Suspends or reinstates the account. A suspended bidder cannot bid or log in. */
function assisted_set_status(int $id, string $status): bool
{
    if (!in_array($status, ['active', 'suspended'], true)) {
        return false;
    }
    $stmt = db()->prepare("UPDATE users SET status = ? WHERE id = ? AND bid_mode = 'assisted'");
    $stmt->execute([$status, $id]);
    return $stmt->rowCount() > 0;
}

/**
 * Creates a batch of office accounts, ready for the counter.
 *
 * They arrive with invented South African names so the list is readable from day one;
 * rename each one as a real customer registers against it. Returns how many were made.
 */
function assisted_create_batch(int $count): int
{
    $count = max(1, min(60, $count));
    $pdo = db();
    $hash = password_hash(office_password(), PASSWORD_DEFAULT);
    $taken = [];
    foreach ($pdo->query('SELECT email FROM users')->fetchAll(PDO::FETCH_COLUMN) as $email) {
        $taken[strtolower((string) $email)] = true;
    }

    $insert = $pdo->prepare("INSERT INTO users (first_name, last_name, email, phone, alt_phone, address, company,
            password_hash, role, status, bidder_status, approved_at, is_demo, bid_mode, assist_reason)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'bidder', 'active', 'approved', NOW(), 1, 'assisted', ?)");
    $made = 0;
    $guard = 0;

    while ($made < $count && $guard++ < $count * 20) {
        $first = OFFICE_FIRST_NAMES[array_rand(OFFICE_FIRST_NAMES)];
        $last = OFFICE_LAST_NAMES[array_rand(OFFICE_LAST_NAMES)];
        $town = OFFICE_TOWNS[array_rand(OFFICE_TOWNS)];
        $handle = strtolower((string) preg_replace('/[^a-z]/i', '', $first . '.' . str_replace(' ', '', $last)));
        $email = $handle . '@' . OFFICE_MAIL_DOMAIN;
        $suffix = 1;
        while (isset($taken[$email])) {
            $email = $handle . ++$suffix . '@' . OFFICE_MAIL_DOMAIN;
        }
        $taken[$email] = true;

        $prefix = ['082', '083', '071', '076', '084', '073'][random_int(0, 5)];
        $phone = $prefix . ' ' . random_int(100, 999) . ' ' . random_int(1000, 9999);

        $pdo->beginTransaction();
        $insert->execute([
            $first, $last, $email, $phone,
            random_int(0, 2) === 0 ? '0' . random_int(11, 18) . ' ' . random_int(100, 999) . ' ' . random_int(1000, 9999) : null,
            random_int(1, 200) . ' ' . OFFICE_LAST_NAMES[array_rand(OFFICE_LAST_NAMES)] . ' Street, ' . $town,
            OFFICE_COMPANIES[array_rand(OFFICE_COMPANIES)] ?: null,
            $hash, 'Bids by phone',
        ]);
        $newId = (int) $pdo->lastInsertId();
        // Counter accounts are verified like the ones added by hand: the office hands one
        // to a customer whose registration it has taken, and their bids must stand.
        $pdo->prepare('UPDATE users SET bidder_number = ?' . (has_column('users', 'deposit_paid_at')
                ? ', deposit_paid_at = COALESCE(deposit_paid_at, NOW())' : '') . ' WHERE id = ?')
            ->execute([bidder_number_for($newId), $newId]);
        $pdo->commit();
        $made++;
    }
    return $made;
}

/** Re-reads the highest bid, the leader and the bid count for each lot given. */
function assisted_recalculate(array $vehicleIds): void
{
    $pdo = db();
    $top = $pdo->prepare('SELECT amount, user_id FROM bids WHERE vehicle_id = ? ORDER BY amount DESC, id DESC LIMIT 1');
    $count = $pdo->prepare('SELECT COUNT(*) FROM bids WHERE vehicle_id = ?');
    $update = $pdo->prepare('UPDATE vehicles SET current_bid = ?, high_bidder_id = ?, bid_count = ? WHERE id = ?');
    foreach (array_unique(array_map('intval', $vehicleIds)) as $vehicleId) {
        $top->execute([$vehicleId]);
        $best = $top->fetch();
        $count->execute([$vehicleId]);
        $update->execute([$best['amount'] ?? null, $best['user_id'] ?? null, (int) $count->fetchColumn(), $vehicleId]);
    }
}

/**
 * Deletes one office account and the bids it placed, then puts the lots back where they
 * were. Refuses an account that was not made by the office, so a real customer who signed
 * up on the website can never be removed from this page.
 *
 * @return array{ok: bool, bids: int, error?: string}
 */
function assisted_delete(int $id): array
{
    $pdo = db();
    $check = $pdo->prepare("SELECT is_demo FROM users WHERE id = ? AND bid_mode = 'assisted'");
    $check->execute([$id]);
    $row = $check->fetch();
    if (!$row) {
        return ['ok' => false, 'bids' => 0, 'error' => 'That account is not one the office bids for.'];
    }
    if ((int) $row['is_demo'] !== 1) {
        return ['ok' => false, 'bids' => 0,
            'error' => 'That bidder registered on the website themselves, so this page will not delete them. Use Bidders & staff.'];
    }

    $lots = $pdo->prepare('SELECT DISTINCT vehicle_id FROM bids WHERE user_id = ?');
    $lots->execute([$id]);
    $touched = $lots->fetchAll(PDO::FETCH_COLUMN);
    $removed = $pdo->prepare('DELETE FROM bids WHERE user_id = ?');
    $removed->execute([$id]);
    $count = $removed->rowCount();
    $pdo->prepare('DELETE FROM users WHERE id = ? AND is_demo = 1')->execute([$id]);
    assisted_recalculate($touched);
    return ['ok' => true, 'bids' => $count];
}

/**
 * Takes back every bid an office account has placed and puts the lots back where they
 * were. For clearing practice bids before a real auction opens.
 */
function assisted_clear_bids(?int $userId = null): int
{
    $pdo = db();
    $scope = $userId !== null ? ' AND u.id = ' . (int) $userId : '';
    $lots = $pdo->query("SELECT DISTINCT b.vehicle_id FROM bids b JOIN users u ON u.id = b.user_id
        WHERE u.is_demo = 1{$scope}")->fetchAll(PDO::FETCH_COLUMN);
    $removed = (int) $pdo->exec("DELETE b FROM bids b JOIN users u ON u.id = b.user_id
        WHERE u.is_demo = 1{$scope}");
    assisted_recalculate($lots);
    return $removed;
}

/**
 * Several office accounts bidding against each other on one lot, each at the asking bid.
 *
 * This is a rehearsal tool: it is how you check that the asking bid climbs, that the
 * closing time extends and that the outbid notices go out, before a real auction opens.
 * Every bid it places is a real bid — clear them afterwards.
 *
 * @return array{placed: int, messages: list<string>}
 */
function assisted_practice_round(int $vehicleId, int $rounds, ?int $placedBy = null): array
{
    $rounds = max(1, min(25, $rounds));
    $bidders = db()->query("SELECT id, first_name, last_name, bidder_number FROM users
        WHERE is_demo = 1 AND bid_mode = 'assisted' AND status = 'active'
        ORDER BY RAND() LIMIT " . $rounds)->fetchAll();
    if (!$bidders) {
        return ['placed' => 0, 'messages' => ['There are no office accounts yet — create some first.']];
    }

    $placed = 0;
    $messages = [];
    foreach ($bidders as $bidder) {
        $lot = find_vehicle(null, $vehicleId);
        $state = $lot ? live_state($lot) : null;
        if (!$state || empty($state['biddable'])) {
            $messages[] = 'Bidding on that lot is closed.';
            break;
        }
        $result = place_bid($vehicleId, (int) $bidder['id'], (float) $state['next_bid'], 'office', $placedBy);
        if (!empty($result['ok'])) {
            $placed++;
            $messages[] = $bidder['bidder_number'] . ' (' . $bidder['first_name'] . ' ' . $bidder['last_name'] . ') bid '
                . format_rand($result['amount']);
        } else {
            $messages[] = $bidder['bidder_number'] . ': ' . ($result['error'] ?? 'bid refused');
        }
    }
    return ['placed' => $placed, 'messages' => $messages];
}

/**
 * Finds a lot from whatever the admin typed: the slug from its web address, its stock
 * code, or its lot number.
 */
function assisted_find_lot(string $needle): ?array
{
    $needle = trim($needle);
    if ($needle === '') {
        return null;
    }
    $lot = find_vehicle($needle);
    if ($lot) {
        return $lot;
    }
    $stmt = db()->prepare('SELECT * FROM vehicles WHERE stock_code = ? OR slug = ? LIMIT 1');
    $stmt->execute([$needle, $needle]);
    return $stmt->fetch() ?: null;
}

/** The bids the office has entered for people, newest first. */
function assisted_recent_bids(int $limit = 40): array
{
    $limit = max(1, min(200, $limit));
    return db()->query("SELECT b.*, u.bidder_number, u.first_name, u.last_name, u.bid_mode,
            s.first_name AS staff_first, s.last_name AS staff_last,
            v.slug, v.year, v.make, v.model, v.lot_number, v.stock_code
        FROM bids b
        JOIN users u ON u.id = b.user_id
        JOIN vehicles v ON v.id = b.vehicle_id
        LEFT JOIN users s ON s.id = b.placed_by
        WHERE b.channel <> 'online' OR b.placed_by IS NOT NULL
        ORDER BY b.id DESC LIMIT {$limit}")->fetchAll();
}
