<?php
/**
 * Vehicle alerts — "tell me when a Hilux comes in".
 *
 * A buyer who does not find what they want today leaves us one line: a make, perhaps a
 * model, the years they will take and what they are willing to spend. When a lot that
 * fits opens, they get one email with it in and a link straight to the lot.
 *
 * Two things make this worth having. It brings a buyer back without us paying for the
 * click, and the list itself says what people are actually hunting for, which is worth
 * reading before the next buying trip in a way a newsletter sign-up never is.
 *
 * The rules this file keeps to:
 *   - One email per person per run, not one per alert, with up to six lots in it.
 *   - Nobody hears about the same lot twice. A lot is only new to somebody while it
 *     arrived after the last time we wrote to them, and when an email goes out every
 *     alert on that address is stamped, so two alerts that overlap cannot bring the
 *     same lot back around.
 *   - A lot counts as new from the moment it landed in our database. Somebody who signs
 *     up today hears about what comes in next, not about stock that has been standing on
 *     the site for a month and that they have already scrolled past.
 *   - Every copy carries an unsubscribe link that works without logging in, the same way
 *     the mailing list in includes/newsletter.php does.
 */
declare(strict_types=1);

/** Six lots makes a readable email. Past that it is a catalogue, so the rest get a link. */
const ALERT_LOTS_PER_EMAIL = 6;

/** How many alerts one address may keep. It stops a bored visitor filling the table. */
const ALERT_MAX_PER_EMAIL = 12;

/** The budgets the sign-up forms offer, the same ones as the stock search. */
const ALERT_BUDGETS = [100000, 250000, 400000, 600000, 800000, 1200000];

// ── Reading what somebody asked for ───────────────────────────

/**
 * Every make we have ever had, spelled the way it is stored.
 *
 * @return list<string>
 */
function alert_known_makes(): array
{
    static $makes = null;
    if ($makes === null) {
        $makes = db()->query("SELECT DISTINCT make FROM vehicles WHERE make <> '' ORDER BY make")
            ->fetchAll(PDO::FETCH_COLUMN);
    }
    return $makes;
}

/**
 * Turns whatever was typed or clicked into the spelling we store, so that
 * "mercedes-benz" out of a web address and "Mercedes Benz" out of a form both find the
 * same stock. A make we have never had is kept the way they wrote it — one may yet come
 * in, and that is the whole point of the alert.
 */
function alert_make_value(string $value): string
{
    $value = trim($value);
    if ($value === '') {
        return '';
    }
    $slug = slugify($value);
    foreach (alert_known_makes() as $known) {
        if (slugify($known) === $slug) {
            return $known;
        }
    }
    return mb_substr(make_label($value), 0, 80);
}

/**
 * Reads a sign-up form into the columns of the table, dropping anything left blank.
 *
 * @param array<string, mixed> $fields
 * @return array<string, mixed>
 */
function alert_clean(array $fields): array
{
    $text = static fn(string $key): string => trim((string) preg_replace('/\s+/', ' ', (string) ($fields[$key] ?? '')));
    $year = static function (string $value): ?int {
        $digits = (int) preg_replace('/[^\d]/', '', $value);
        return $digits >= 1960 && $digits <= (int) date('Y') + 2 ? $digits : null;
    };

    $from = $year($text('year_min'));
    $to = $year($text('year_max'));
    if ($from !== null && $to !== null && $from > $to) {
        [$from, $to] = [$to, $from];   // the two boxes were filled in the wrong way round
    }
    $price = (float) preg_replace('/[^\d.]/', '', $text('max_price'));

    return [
        'email'     => mb_substr(mb_strtolower($text('email')), 0, 190),
        'make'      => alert_make_value($text('make')),
        'model'     => mb_substr($text('model'), 0, 80),
        'category'  => isset(CATEGORIES[$text('category')]) ? $text('category') : '',
        'max_price' => $price > 0 ? round($price, 2) : null,
        'year_min'  => $from,
        'year_max'  => $to,
    ];
}

/** What an alert is asking for, in words a person can read back to themselves. */
function vehicle_alert_describe(array $alert): string
{
    $make = trim((string) ($alert['make'] ?? ''));
    $model = trim((string) ($alert['model'] ?? ''));
    $category = (string) ($alert['category'] ?? '');

    $pieces = [];
    $what = trim(($make !== '' ? make_label($make) : '') . ' ' . $model);
    if ($what !== '') {
        $pieces[] = $what;
        if (isset(CATEGORIES[$category])) {
            $pieces[] = mb_strtolower(category_label($category));
        }
    } else {
        $pieces[] = isset(CATEGORIES[$category]) ? category_label($category) : 'Any vehicle';
    }

    $from = (int) ($alert['year_min'] ?? 0);
    $to = (int) ($alert['year_max'] ?? 0);
    if ($from > 0 && $to > 0) {
        $pieces[] = $from === $to ? (string) $from : $from . ' to ' . $to;
    } elseif ($from > 0) {
        $pieces[] = $from . ' or newer';
    } elseif ($to > 0) {
        $pieces[] = $to . ' or older';
    }
    if ((float) ($alert['max_price'] ?? 0) > 0) {
        $pieces[] = 'up to ' . format_rand((float) $alert['max_price']);
    }
    return implode(', ', $pieces);
}

/** The make and model on their own, short enough for a subject line. */
function alert_short_label(array $alert): string
{
    $make = trim((string) ($alert['make'] ?? ''));
    $what = trim(($make !== '' ? make_label($make) : '') . ' ' . trim((string) ($alert['model'] ?? '')));
    if ($what !== '') {
        return $what;
    }
    return isset(CATEGORIES[(string) ($alert['category'] ?? '')])
        ? mb_strtolower(category_label((string) $alert['category']))
        : 'vehicle';
}

// ── Saving, stopping and listing ──────────────────────────────

/**
 * Saves one alert. Asking for the same thing twice simply wakes the first one up again,
 * so somebody who fills the form in on two pages does not get two copies of every email.
 *
 * @param array<string, mixed> $fields email, make, model, category, max_price, year_min, year_max
 * @return array{ok: bool, message: string}
 */
function vehicle_alert_save(array $fields, ?int $userId = null): array
{
    if (!has_tables('vehicle_alerts')) {
        return ['ok' => false, 'message' => 'Vehicle alerts are not ready on this site yet. '
            . 'Please phone the office and we will write down what you are looking for.'];
    }
    $alert = alert_clean($fields);
    if (!filter_var($alert['email'], FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'message' => 'Please check that email address.'];
    }
    // An alert with nothing in it is a mailing-list sign-up by another name, and it would
    // write to them about every single lot we load.
    if ($alert['make'] === '' && $alert['model'] === '' && $alert['category'] === '' && $alert['max_price'] === null) {
        return ['ok' => false, 'message' => 'Tell us at least a make, a type of vehicle or a budget — '
            . 'otherwise we would be emailing you about everything we load.'];
    }

    $same = db()->prepare("SELECT id, is_active FROM vehicle_alerts
        WHERE email = ? AND COALESCE(make, '') = ? AND COALESCE(model, '') = ?
          AND COALESCE(category, '') = ? AND COALESCE(max_price, 0) = ?
          AND COALESCE(year_min, 0) = ? AND COALESCE(year_max, 0) = ?");
    $same->execute([$alert['email'], $alert['make'], $alert['model'], $alert['category'],
        (float) ($alert['max_price'] ?? 0), (int) ($alert['year_min'] ?? 0), (int) ($alert['year_max'] ?? 0)]);
    $existing = $same->fetch();

    if ($existing) {
        if ((int) $existing['is_active'] === 1) {
            return ['ok' => true, 'message' => 'You are already on the list for that one — we will email you when the next one comes in.'];
        }
        // The clock starts again today, so switching an old alert back on does not send
        // them a month of stock they have already been through.
        db()->prepare('UPDATE vehicle_alerts SET is_active = 1, last_sent_at = NOW(), user_id = COALESCE(?, user_id) WHERE id = ?')
            ->execute([$userId, (int) $existing['id']]);
        return ['ok' => true, 'message' => 'That alert is on again — we will email you when the next one comes in.'];
    }

    $count = db()->prepare('SELECT COUNT(*) FROM vehicle_alerts WHERE email = ? AND is_active = 1');
    $count->execute([$alert['email']]);
    if ((int) $count->fetchColumn() >= ALERT_MAX_PER_EMAIL) {
        return ['ok' => false, 'message' => 'That address already has ' . ALERT_MAX_PER_EMAIL
            . ' alerts on it. Stop one of them before you add another.'];
    }

    db()->prepare('INSERT INTO vehicle_alerts (email, user_id, make, model, category, max_price,
            year_min, year_max, unsubscribe_token) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([
        $alert['email'],
        $userId,
        $alert['make'] !== '' ? $alert['make'] : null,
        $alert['model'] !== '' ? $alert['model'] : null,
        $alert['category'] !== '' ? $alert['category'] : null,
        $alert['max_price'],
        $alert['year_min'],
        $alert['year_max'],
        bin2hex(random_bytes(16)),
    ]);

    // "as soon as a Toyota Hilux comes in" reads like a person wrote it; the same sentence
    // around "Plant & Machinery, up to R250 000" does not, so a broader alert is read back
    // as a list instead.
    $wanted = vehicle_alert_describe($alert);
    return ['ok' => true, 'message' => $alert['make'] !== '' || $alert['model'] !== ''
        ? 'Done — we will email you as soon as ' . a_or_an($wanted) . ' ' . $wanted . ' comes in.'
        : 'Done — we will email you when a lot comes in that matches: ' . $wanted . '.'];
}

/**
 * Stops the alert a link belongs to, or every alert on that address.
 *
 * Returns the alert the link pointed at, so the page can say what was stopped, or null
 * when the link means nothing to us.
 *
 * @return array<string, mixed>|null
 */
function vehicle_alert_unsubscribe(string $token, bool $everything = false): ?array
{
    if (strlen($token) !== 32 || !has_tables('vehicle_alerts')) {
        return null;
    }
    $stmt = db()->prepare('SELECT * FROM vehicle_alerts WHERE unsubscribe_token = ?');
    $stmt->execute([$token]);
    $alert = $stmt->fetch();
    if (!$alert) {
        return null;
    }
    if ($everything) {
        db()->prepare('UPDATE vehicle_alerts SET is_active = 0 WHERE email = ?')->execute([$alert['email']]);
    } else {
        db()->prepare('UPDATE vehicle_alerts SET is_active = 0 WHERE id = ?')->execute([(int) $alert['id']]);
    }
    return $alert;
}

/** @return list<array<string, mixed>> */
function vehicle_alerts_for_email(string $email, bool $activeOnly = true): array
{
    $email = trim(mb_strtolower($email));
    if ($email === '' || !has_tables('vehicle_alerts')) {
        return [];
    }
    $stmt = db()->prepare('SELECT * FROM vehicle_alerts WHERE email = ?'
        . ($activeOnly ? ' AND is_active = 1' : '') . ' ORDER BY is_active DESC, id DESC');
    $stmt->execute([$email]);
    return $stmt->fetchAll();
}

/**
 * A signed-in bidder's own alerts: the ones saved from their account, and the ones they
 * saved from a make page before they logged in, which are on the same address.
 *
 * @return list<array<string, mixed>>
 */
function vehicle_alerts_for_user(int $userId, string $email = '', bool $activeOnly = true): array
{
    if (!has_tables('vehicle_alerts')) {
        return [];
    }
    $stmt = db()->prepare('SELECT * FROM vehicle_alerts WHERE (user_id = ? OR email = ?)'
        . ($activeOnly ? ' AND is_active = 1' : '') . ' ORDER BY is_active DESC, id DESC');
    $stmt->execute([$userId, trim(mb_strtolower($email))]);
    return $stmt->fetchAll();
}

/** Switches off one of somebody's own alerts; it will not touch anybody else's. */
function vehicle_alert_stop(int $id, int $userId, string $email): bool
{
    if ($id <= 0 || !has_tables('vehicle_alerts')) {
        return false;
    }
    $stmt = db()->prepare('UPDATE vehicle_alerts SET is_active = 0 WHERE id = ? AND (user_id = ? OR email = ?)');
    $stmt->execute([$id, $userId, trim(mb_strtolower($email))]);
    return $stmt->rowCount() > 0;
}

function vehicle_alert_count(bool $activeOnly = true): int
{
    if (!has_tables('vehicle_alerts')) {
        return 0;
    }
    return (int) db()->query('SELECT COUNT(*) FROM vehicle_alerts'
        . ($activeOnly ? ' WHERE is_active = 1' : ''))->fetchColumn();
}

/** How many people are waiting, rather than how many alerts they have between them. */
function vehicle_alert_people(bool $activeOnly = true): int
{
    if (!has_tables('vehicle_alerts')) {
        return 0;
    }
    return (int) db()->query('SELECT COUNT(DISTINCT email) FROM vehicle_alerts'
        . ($activeOnly ? ' WHERE is_active = 1' : ''))->fetchColumn();
}

/**
 * What people are asking for, by make: how many are waiting, and how much of it we have.
 *
 * This is the list to read before a buying trip. A make with ten people waiting and
 * nothing on the floor is money sitting on the table.
 *
 * @return list<array<string, mixed>>
 */
function vehicle_alert_demand(int $limit = 25): array
{
    if (!has_tables('vehicle_alerts')) {
        return [];
    }
    return db()->query("SELECT a.make, COUNT(*) AS alerts, COUNT(DISTINCT a.email) AS people,
            (SELECT COUNT(*) FROM vehicles v WHERE v.make = a.make AND v.status IN ('active','coming_soon')) AS open_lots,
            (SELECT COUNT(*) FROM vehicles v WHERE v.make = a.make
                AND v.status IN ('active','coming_soon','ended')) AS available_lots,
            (SELECT COUNT(*) FROM vehicles v WHERE v.make = a.make AND v.status = 'sold') AS sold_lots
        FROM vehicle_alerts a
        WHERE a.is_active = 1 AND a.make IS NOT NULL AND a.make <> ''
        GROUP BY a.make
        ORDER BY people DESC, alerts DESC, a.make
        LIMIT " . max(1, $limit))->fetchAll();
}

/**
 * The same question by category, which is the other half of a buying decision: cars or
 * bakkies, trucks or plant.
 *
 * @return array<string, int>
 */
function vehicle_alert_demand_by_category(): array
{
    if (!has_tables('vehicle_alerts')) {
        return [];
    }
    $counts = array_fill_keys(array_keys(CATEGORIES), 0);
    foreach (db()->query("SELECT category, COUNT(*) n FROM vehicle_alerts
        WHERE is_active = 1 AND category IS NOT NULL GROUP BY category") as $row) {
        if (isset($counts[$row['category']])) {
            $counts[$row['category']] = (int) $row['n'];
        }
    }
    return $counts;
}

// ── Matching lots to alerts ───────────────────────────────────

/**
 * The lots one alert is about, as a WHERE fragment and its values, ready to hand to
 * fetch_vehicles() or to a COUNT.
 *
 * @return array{0: string, 1: list<mixed>}
 */
function alert_match_sql(array $alert, string $scope = 'biddable'): array
{
    // Two different questions, and they want different answers.
    //
    // "What do we email about?" is biddable only: an alert fires when something new opens
    // for bids, not when a lot quietly closes.
    //
    // "How many do we have?" is wider, because a lot that closed below its reserve is
    // still standing in the yard and can still be bought outright. Counting only biddable
    // lots told the office it had none of a model a few days after every auction, which
    // is precisely when somebody is asking for it.
    $where = [$scope === 'for_sale'
        ? "v.status IN ('active','coming_soon','ended')"
        : "v.status IN ('active','coming_soon')"];
    $params = [];

    if (trim((string) ($alert['make'] ?? '')) !== '') {
        $where[] = 'v.make = ?';
        $params[] = trim((string) $alert['make']);
    }
    $model = trim((string) ($alert['model'] ?? ''));
    if ($model !== '') {
        // "Hilux" has to find a "Hilux 2.8 GD-6 Legend RS 4x4", and somebody who typed
        // "GD-6" has to find it as well, so we look at the start and at each word.
        $like = addcslashes($model, '%_\\');
        $where[] = '(v.model LIKE ? OR v.model LIKE ?)';
        $params[] = $like . '%';
        $params[] = '% ' . $like . '%';
    }
    if (isset(CATEGORIES[(string) ($alert['category'] ?? '')])) {
        $where[] = 'v.category = ?';
        $params[] = (string) $alert['category'];
    }
    if ((float) ($alert['max_price'] ?? 0) > 0) {
        $where[] = 'COALESCE(v.current_bid, v.starting_bid) <= ?';
        $params[] = (float) $alert['max_price'];
    }
    if ((int) ($alert['year_min'] ?? 0) > 0) {
        $where[] = 'v.year >= ?';
        $params[] = (int) $alert['year_min'];
    }
    if ((int) ($alert['year_max'] ?? 0) > 0) {
        $where[] = 'v.year <= ?';
        $params[] = (int) $alert['year_max'];
    }
    return [implode(' AND ', $where), $params];
}

/** How many lots match this alert right now, new to them or not. */
function vehicle_alert_open_lots(array $alert, string $scope = 'biddable'): int
{
    [$where, $params] = alert_match_sql($alert, $scope);
    $stmt = db()->prepare("SELECT COUNT(*) FROM vehicles v WHERE {$where}");
    $stmt->execute($params);
    return (int) $stmt->fetchColumn();
}

/**
 * Everything matching this alert that we could sell somebody today — lots still taking
 * bids, plus lots that closed below their reserve and can be bought outright.
 */
function vehicle_alert_available_lots(array $alert): int
{
    return vehicle_alert_open_lots($alert, 'for_sale');
}

/**
 * The lots this alert has not been told about yet, newest arrival first.
 *
 * "New" is measured on the lot's created_at — the moment it landed in our database. That
 * is the one date that never moves: a partner lot carries a listing date from weeks ago,
 * and an auction date can be pushed out, but a lot only ever arrives here once.
 *
 * @return array{rows: list<array<string, mixed>>, total: int}
 */
function vehicle_alert_new_lots(array $alert, int $limit = ALERT_LOTS_PER_EMAIL): array
{
    [$where, $params] = alert_match_sql($alert);
    $where .= ' AND v.created_at > ?';
    $params[] = (string) (($alert['last_sent_at'] ?? null) ?: ($alert['created_at'] ?? date('Y-m-d H:i:s')));

    $count = db()->prepare("SELECT COUNT(*) FROM vehicles v WHERE {$where}");
    $count->execute($params);
    $total = (int) $count->fetchColumn();

    return [
        'total' => $total,
        'rows'  => $total === 0 ? [] : fetch_vehicles($where, $params, 'v.created_at DESC, v.id DESC', max(1, $limit)),
    ];
}

// ── Writing to them ───────────────────────────────────────────

function vehicle_alert_link(string $token, bool $everything = false): string
{
    return absolute_url('alerts.php') . '?u=' . rawurlencode($token) . ($everything ? '&all=1' : '');
}

/** The page on the site that shows what an alert is watching for. */
function vehicle_alert_url(array $alert): string
{
    $make = trim((string) ($alert['make'] ?? ''));
    $model = trim((string) ($alert['model'] ?? ''));
    if ($make !== '' && in_array($make, alert_known_makes(), true)) {
        return make_url($make, $model !== '' ? $model : null);
    }
    return url('inventory.php', [
        'q'         => trim($make . ' ' . $model),
        'category'  => (string) ($alert['category'] ?? ''),
        'price_max' => (int) ($alert['max_price'] ?? 0) ?: '',
        'year_min'  => (int) ($alert['year_min'] ?? 0) ?: '',
        'year_max'  => (int) ($alert['year_max'] ?? 0) ?: '',
    ]);
}

/** One lot as a row in the email: the photo, what it is, and what it is sitting at. */
function alert_email_row(array $lot): string
{
    $link = absolute_url('vehicle.php') . '?slug=' . rawurlencode((string) $lot['slug']);
    $facts = array_filter([
        (int) ($lot['mileage'] ?? 0) > 0 ? format_km($lot['mileage']) : '',
        nice_label((string) ($lot['transmission'] ?? '')),
        nice_label((string) ($lot['fuel_type'] ?? '')),
        trim((string) ($lot['dekra_grade'] ?? '')),
    ]);
    $price = (float) ($lot['current_bid'] ?? 0) > 0
        ? 'Current bid ' . format_rand((float) $lot['current_bid'])
        : 'Opening bid ' . format_rand((float) ($lot['starting_bid'] ?? 0));

    return '<tr>'
        . '<td style="padding:10px 0;border-bottom:1px solid #e4e8e5;width:108px">'
        . '<a href="' . e($link) . '"><img src="' . e(absolute_link(media($lot['cover'] ?? null)))
        . '" alt="" width="100" style="width:100px;border-radius:6px;display:block"></a></td>'
        . '<td style="padding:10px 0 10px 12px;border-bottom:1px solid #e4e8e5;font-family:Arial,Helvetica,sans-serif;font-size:14px">'
        . '<a href="' . e($link) . '" style="color:#0d1270;font-weight:700;text-decoration:none;font-size:15px">'
        . e(vehicle_title($lot)) . '</a><br>'
        . ($facts ? '<span style="color:#5f6b64">' . e(implode(' · ', $facts)) . '</span><br>' : '')
        . '<strong>' . e($price) . '</strong>'
        . (!empty($lot['auction_ends_at'])
            ? '<span style="color:#5f6b64"> · closes ' . e(format_datetime($lot['auction_ends_at'], 'D j M, H:i')) . '</span>'
            : '')
        . '</td></tr>';
}

/**
 * One email to one person: the lots, what they asked for, and how to stop it.
 *
 * @param list<array<string, mixed>> $lots
 * @param list<array<string, mixed>> $alerts the alerts of theirs these lots came from
 */
function vehicle_alert_email(string $email, array $lots, array $alerts, int $extra = 0): bool
{
    if (!$lots || !$alerts || !mail_notify('alert')) {
        return false;
    }
    $label = alert_short_label($alerts[0]);
    $subject = match (true) {
        count($lots) === 1   => vehicle_title($lots[0]) . ' has come in on auction',
        count($alerts) === 1 => count($lots) . ' new ' . $label . ' lots on auction',
        default              => count($lots) . ' new lots match what you are looking for',
    };

    $body = '<p>' . (count($lots) === 1
            ? 'This has just come in, and it is what you asked us to watch for:'
            : 'These have just come in, and they are what you asked us to watch for:')
        . '</p><table role="presentation" width="100%" cellpadding="0" cellspacing="0">'
        . implode('', array_map('alert_email_row', $lots))
        . '</table>';

    if ($extra > 0) {
        $body .= '<p style="margin-top:14px">There ' . ($extra === 1 ? 'is one more lot' : 'are ' . $extra . ' more lots')
            . ' on the site that match — the button below opens the rest.</p>';
    }
    $body .= '<p>Bidding closes at the time shown on each lot. Viewing is every ' . e(VIEWING_DAY) . ', '
        . e(VIEWING_HOURS) . ', for registered bidders — come and look at it properly before you bid. We finance our '
        . 'own stock too, with no credit check.</p>';

    $tail = '<p style="font-size:13px;color:#6b7280;margin-top:28px">You asked ' . e(SITE_NAME)
        . ' to let you know about:</p><ul style="font-size:13px;color:#6b7280;padding-left:18px;margin:0">';
    foreach ($alerts as $alert) {
        $tail .= '<li>' . e(vehicle_alert_describe($alert))
            . ' — <a href="' . e(vehicle_alert_link((string) $alert['unsubscribe_token'])) . '">stop this one</a></li>';
    }
    $tail .= '</ul><p style="font-size:13px;color:#6b7280;margin-top:10px"><a href="'
        . e(vehicle_alert_link((string) $alerts[0]['unsubscribe_token'], true))
        . '">Stop every alert on this address</a>.</p>';

    return mail_send($email, '', $subject,
        mail_template(count($lots) === 1 ? 'A lot you are waiting for' : 'Lots you are waiting for', $body . $tail,
            count($lots) === 1 ? 'See the lot' : 'See the lots', absolute_link(vehicle_alert_url($alerts[0]))),
        ['kind' => 'alert', 'user_id' => (int) ($alerts[0]['user_id'] ?? 0) ?: null]);
}

/**
 * One pass over the whole list: everybody with something new gets one email.
 *
 * Nothing is stamped until the mail server has taken the message, so a pass that runs
 * while email is switched off loses nobody — the same lots go out on the next run.
 *
 * @return array{people: int, sent: int, failed: int, lots: int, quiet: int}
 */
function vehicle_alerts_run(bool $pretend = false, int $pauseMs = 200): array
{
    $result = ['people' => 0, 'sent' => 0, 'failed' => 0, 'lots' => 0, 'quiet' => 0];
    if (!has_tables('vehicle_alerts')) {
        return $result;
    }

    $byPerson = [];
    foreach (db()->query('SELECT * FROM vehicle_alerts WHERE is_active = 1 ORDER BY email, id') as $row) {
        $byPerson[(string) $row['email']][] = $row;
    }
    $result['people'] = count($byPerson);

    foreach ($byPerson as $email => $alerts) {
        $lots = [];
        $matched = [];
        $extra = 0;
        foreach ($alerts as $alert) {
            $found = vehicle_alert_new_lots($alert);
            if ($found['total'] === 0) {
                continue;
            }
            $matched[] = $alert;
            $extra += $found['total'] - count($found['rows']);
            foreach ($found['rows'] as $lot) {
                $lots[(int) $lot['id']] ??= $lot;   // two alerts can land on the same lot
            }
        }
        if (!$matched) {
            $result['quiet']++;
            continue;
        }

        $lots = array_values($lots);
        usort($lots, static fn(array $a, array $b): int
            => [$b['created_at'], (int) $b['id']] <=> [$a['created_at'], (int) $a['id']]);
        if (count($lots) > ALERT_LOTS_PER_EMAIL) {
            $extra += count($lots) - ALERT_LOTS_PER_EMAIL;
            $lots = array_slice($lots, 0, ALERT_LOTS_PER_EMAIL);
        }

        if ($pretend) {
            $result['sent']++;
            $result['lots'] += count($lots);
            continue;
        }

        if (!vehicle_alert_email((string) $email, $lots, $matched, $extra)) {
            $result['failed']++;
            continue;
        }
        $result['sent']++;
        $result['lots'] += count($lots);
        // Every alert on the address is stamped, not only the ones that matched: once this
        // email has gone, everything we had at this moment has been covered, and an alert
        // that overlaps another cannot bring the same lot back around next time.
        db()->prepare('UPDATE vehicle_alerts SET last_sent_at = NOW() WHERE email = ? AND is_active = 1')
            ->execute([$email]);
        if ($pauseMs > 0) {
            usleep($pauseMs * 1000);
        }
    }
    return $result;
}
