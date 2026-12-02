<?php
/**
 * Admin → Bid desk. For staff bidding on behalf of customers (phone, counter, the bidders
 * we bid for): every open lot is a big photo card; Place bid opens a short picker — who for
 * (bidders we bid for, recent customers, people already on this lot, or type a name) and
 * how much (next bid, +1 or +2 steps, or an own amount). The last customer stays one tap away.
 *
 * Bids go through place_bid() exactly like a bid on the website — the asking bid climbs,
 * the two-minute extension and the outbid email all work — and are recorded against the
 * staff member. The chosen customer and channel stay picked for the session.
 */
require_once dirname(__DIR__) . '/config.php';
require_admin();

$pdo = db();
$staffId = user_id();
$back = static fn(array $extra = []): string => url('admin/bid-desk.php', array_filter([
    'q' => input('q'), 'category' => input('category'), 'mine' => input('mine'),
] + $extra, static fn($v) => $v !== '' && $v !== null));

// Who we are bidding for, and how the bid reached us: picked once, kept for the session.
if (input('bidder') !== '') {
    $_SESSION['desk_bidder'] = (int) input('bidder');
}
if (isset(BID_CHANNELS[input('channel')]) && input('channel') !== 'online') {
    $_SESSION['desk_channel'] = input('channel');
}
$bidderId = (int) ($_SESSION['desk_bidder'] ?? 0);
$channel = $_SESSION['desk_channel'] ?? 'phone';
// The last few customers, one tap apart: phone bids for several people at once.
$recent = array_values(array_filter(array_map('intval', (array) ($_SESSION['desk_recent'] ?? []))));
if ($bidderId > 0) {
    $recent = array_slice(array_values(array_unique(array_merge([$bidderId], $recent))), 0, 6);
    $_SESSION['desk_recent'] = $recent;
}

// A phone caller who is not on the system yet: registered here with their name and address,
// verified (the office has them on the line), and picked straight away.
if (is_post() && input('action') === 'desk_add') {
    require_csrf();
    require_once APP_ROOT . '/includes/assisted-bidders.php';
    $added = assisted_add([
        'first_name' => input('first_name'), 'last_name' => input('last_name'), 'phone' => input('phone'),
        'id_number' => input('id_number'), 'address' => input('address'), 'email' => input('email'),
        'assist_reason' => 'Bids by phone',
    ]);
    if (!empty($added['ok'])) {
        $_SESSION['desk_bidder'] = (int) $added['id'];
        flash('success', trim(input('first_name') . ' ' . input('last_name')) . ' added as a phone bidder, number '
            . $added['bidder_number'] . '. You are now bidding for them.');
    } else {
        flash('error', $added['error'] ?? 'The bidder could not be added.');
    }
    redirect($back());
}

// The customer's name, phone, ID and address, kept up to date while they are on the phone.
if (is_post() && input('action') === 'desk_details') {
    require_csrf();
    $first = trim(mb_substr(input('first_name'), 0, 80));
    $last = trim(mb_substr(input('last_name'), 0, 80));
    if ($bidderId <= 0 || $first === '' || $last === '') {
        flash('error', 'Give the customer a first name and a surname.');
    } else {
        $pdo->prepare("UPDATE users SET first_name = ?, last_name = ?, phone = ?, id_number = ?, address = ?
            WHERE id = ? AND role = 'bidder'")->execute([
            $first, $last,
            trim(mb_substr(input('phone'), 0, 40)) ?: null,
            trim(mb_substr(input('id_number'), 0, 30)) ?: null,
            trim(mb_substr(input('address'), 0, 255)) ?: null,
            $bidderId,
        ]);
        flash('success', 'Details saved for ' . $first . ' ' . $last . '.');
    }
    redirect($back());
}

// Auto-bid: the customer's maximum on a lot, set or cancelled (includes/max-bids.php).
if (is_post() && in_array(input('action'), ['desk_max', 'desk_max_cancel'], true)) {
    require_csrf();
    $lotId = (int) input('vehicle_id');
    $forId = (int) input('bidder_id') ?: $bidderId;
    $lot = find_vehicle(null, $lotId);
    $who = $pdo->prepare('SELECT first_name, last_name FROM users WHERE id = ?');
    $who->execute([$forId]);
    $forName = trim(implode(' ', (array) ($who->fetch() ?: [])));
    if (!$lot || $forId <= 0 || !max_bids_ready()) {
        flash('error', !max_bids_ready() ? 'Run the database update first (Admin → System check).' : 'Choose the lot and the customer.');
    } elseif (input('action') === 'desk_max_cancel') {
        max_bid_cancel($lotId, $forId);
        flash('success', 'Auto-bid for ' . $forName . ' on ' . vehicle_title($lot) . ' stopped. Bids already placed stand.');
    } else {
        $_SESSION['desk_bidder'] = $forId;
        $_SESSION['desk_recent'] = array_slice(array_values(array_unique(array_merge([$forId], $recent))), 0, 6);
        $max = (float) preg_replace('/[^\d.]/', '', input('amount'));
        $result = max_bid_set($lotId, $forId, $max, input('channel', $channel), $staffId);
        flash(!empty($result['ok']) ? 'success' : 'error', !empty($result['ok'])
            ? 'Auto-bid set: the site bids for ' . $forName . ' on ' . vehicle_title($lot) . ' up to ' . format_rand($max) . '. '
                . ($result['leading'] ? 'They are leading at ' . format_rand($result['current']) . '.' : 'Someone is already above that — call them.')
            : 'Not set: ' . ($result['error'] ?? ''));
    }
    redirect($back() . '#lot-' . $lotId);
}

if (is_post() && input('action') === 'desk_bid') {
    require_csrf();
    if ((int) input('bidder_id') > 0) {   // chosen in the Place bid picker
        $bidderId = (int) input('bidder_id');
        $_SESSION['desk_bidder'] = $bidderId;
        $_SESSION['desk_recent'] = array_slice(array_values(array_unique(array_merge([$bidderId], $recent))), 0, 6);
    }
    if (isset(BID_CHANNELS[input('channel')]) && input('channel') !== 'online') {
        $channel = $_SESSION['desk_channel'] = input('channel');
    }
    $lot = find_vehicle(null, (int) input('vehicle_id'));
    $amount = (float) preg_replace('/[^\d.]/', '', input('amount'));
    if (!$lot) {
        flash('error', 'That lot is no longer there.');
    } elseif ($bidderId <= 0) {
        flash('error', 'Choose who you are bidding for.');
    } else {
        $amount = $amount > 0 ? $amount : (float) live_state($lot)['next_bid'];
        $result = place_bid((int) $lot['id'], $bidderId, $amount, $channel, $staffId);
        $for = $pdo->prepare('SELECT first_name, last_name FROM users WHERE id = ?');
        $for->execute([$bidderId]);
        $forName = trim(implode(' ', (array) ($for->fetch() ?: [])));
        flash(!empty($result['ok']) ? 'success' : 'error', !empty($result['ok'])
            ? 'Bid of ' . format_rand($result['amount']) . ' for ' . $forName . ' placed on ' . vehicle_title($lot)
                . (!empty($result['extended']) ? ' — the lot was extended by two minutes.' : '.')
            : 'Bid refused on ' . vehicle_title($lot) . ': ' . ($result['error'] ?? 'unknown reason'));
    }
    redirect($back() . '#lot-' . (int) input('vehicle_id'));
}

// Customers, paid-up first: a paid (or office) bidder's bids count at the close; an unpaid one's fall away.
$modeColumn = has_column('users', 'bid_mode') ? 'bid_mode' : "'self' AS bid_mode";
$paidColumn = has_column('users', 'deposit_paid_at') ? 'deposit_paid_at' : 'NOW() AS deposit_paid_at';
$countryColumn = has_column('users', 'country') ? 'country' : "'ZA' AS country";
$people = $pdo->query("SELECT id, first_name, last_name, bidder_number, phone, alt_phone, email, id_number, address, {$countryColumn},
        {$modeColumn}, {$paidColumn} FROM users
    WHERE role = 'bidder' AND status = 'active'
    ORDER BY first_name, last_name LIMIT 2000")->fetchAll();
$byId = [];
foreach ($people as &$row) {
    $row['paid'] = !empty($row['deposit_paid_at']) || ($row['bid_mode'] ?? '') === 'assisted';
    $row['town'] = bidder_town((string) $row['address'], (string) $row['country']);
    $byId[(int) $row['id']] = $row;
}
unset($row);
usort($people, static fn($a, $b) => [$b['paid'], $a['first_name']] <=> [$a['paid'], $b['first_name']]);
$bidder = $byId[$bidderId] ?? null;
$personLabel = static fn(array $p): string => trim($p['first_name'] . ' ' . $p['last_name'])
    . ($p['bidder_number'] ? ' — ' . $p['bidder_number'] : '') . ($p['phone'] ? ' — ' . $p['phone'] : '')
    . ($p['town'] !== '' ? ' — ' . $p['town'] : '');

// Open lots, closing soonest first, with who is leading (staff can see names here).
$where = ["v.status = 'active'", 'v.auction_ends_at > NOW()'];
$params = [];
if (input('q') !== '') {
    $like = '%' . addcslashes(input('q'), '%_\\') . '%';
    $words = preg_split('/\s+/', trim(input('q'))) ?: [];
    // Every word must match somewhere (so "hilux 2019" finds a 2019 Hilux), or the lot number / stock code exactly.
    $wordSql = [];
    foreach ($words as $word) {
        $wordSql[] = "CONCAT_WS(' ', v.year, v.make, v.model, v.stock_code, v.colour, v.body_type) LIKE ?";
        $params[] = '%' . addcslashes($word, '%_\\') . '%';
    }
    $where[] = '((' . implode(' AND ', $wordSql) . ') OR v.lot_number = ? OR v.stock_code = ?)';
    array_push($params, (int) preg_replace('/\D/', '', input('q')), trim(input('q')));
}
if (isset(CATEGORIES[input('category')])) {
    $where[] = 'v.category = ?';
    $params[] = input('category');
}
if (input('mine') !== '' && $bidderId > 0) {
    $where[] = 'v.id IN (SELECT vehicle_id FROM bids WHERE user_id = ?)';
    $params[] = $bidderId;
}
$order = 'v.auction_ends_at ASC, v.id';
if (input('q') !== '') {
    $order = 'v.lot_number = ' . (int) preg_replace('/\D/', '', input('q')) . ' DESC, v.stock_code = ' . $pdo->quote(trim(input('q'))) . ' DESC, ' . $order;
}
$lots = fetch_vehicles(implode(' AND ', $where), $params, $order, 60);
// Arrived from a photo elsewhere (Bidders we bid for): that lot first, its Place bid form open.
$placeId = (int) input('place');
if ($placeId > 0 && !in_array($placeId, array_map(static fn($l) => (int) $l['id'], $lots), true)) {
    array_unshift($lots, ...fetch_vehicles("v.id = ? AND v.status = 'active' AND v.auction_ends_at > NOW()", [$placeId], 'v.id', 1));
}
$leaders = [];
$ids = array_values(array_filter(array_map(static fn($l) => (int) $l['high_bidder_id'], $lots)));
if ($ids) {
    $in = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare("SELECT id, first_name, last_name, bidder_number, address, {$countryColumn} FROM users WHERE id IN ({$in})");
    $stmt->execute($ids);
    foreach ($stmt->fetchAll() as $row) {
        // Staff see the leader's full name and town, so they can tell the caller who they are up against.
        $town = bidder_town((string) $row['address'], (string) $row['country']);
        $leaders[(int) $row['id']] = trim($row['first_name'] . ' ' . $row['last_name']) . ($town !== '' ? ', ' . $town : '')
            . (($byId[(int) $row['id']]['paid'] ?? true) ? '' : ' (not paid)');
    }
}

// Who has already bid on each lot: usually the person on the phone is one of them.
$lotBidders = [];
if ($lots) {
    $in = implode(',', array_fill(0, count($lots), '?'));
    $stmt = $pdo->prepare("SELECT vehicle_id, user_id, MAX(amount) AS top FROM bids WHERE vehicle_id IN ({$in}) GROUP BY vehicle_id, user_id ORDER BY top DESC");
    $stmt->execute(array_map(static fn($l) => (int) $l['id'], $lots));
    foreach ($stmt->fetchAll() as $row) {
        $lotBidders[(int) $row['vehicle_id']][] = (int) $row['user_id'];
    }
}
$maxBids = max_bids_for(array_map(static fn($l) => (int) $l['id'], $lots));
$pickerPeople = [];
foreach ($people as $p) {
    $pickerPeople[(int) $p['id']] = ['label' => $personLabel($p), 'name' => trim($p['first_name'] . ' ' . $p['last_name']),
        'number' => (string) $p['bidder_number'], 'town' => (string) $p['town'], 'paid' => $p['paid'], 'assisted' => ($p['bid_mode'] ?? '') === 'assisted'];
}

// The helper panel: every bidder we bid for, where they are, and how they stand on the open lots.
$assistedPeople = array_values(array_filter($people, static fn($p) => ($p['bid_mode'] ?? '') === 'assisted'));
usort($assistedPeople, static fn($a, $b) => [$a['first_name'], $a['last_name']] <=> [$b['first_name'], $b['last_name']]);
$assistedLots = [];
if ($assistedPeople) {
    $in = implode(',', array_fill(0, count($assistedPeople), '?'));
    $stmt = $pdo->prepare("SELECT b.user_id, b.vehicle_id, MAX(b.amount) AS top FROM bids b
        WHERE b.user_id IN ({$in}) GROUP BY b.user_id, b.vehicle_id");
    $stmt->execute(array_map(static fn($p) => (int) $p['id'], $assistedPeople));
    $their = $stmt->fetchAll();
    $openIds = array_values(array_unique(array_map(static fn($r) => (int) $r['vehicle_id'], $their)));
    $open = [];
    if ($openIds) {
        foreach (fetch_vehicles("v.id IN (" . implode(',', $openIds) . ") AND v.status = 'active' AND v.auction_ends_at > NOW()", [], 'v.auction_ends_at ASC', 500) as $lot) {
            $open[(int) $lot['id']] = $lot;
        }
    }
    foreach ($their as $r) {
        if (isset($open[(int) $r['vehicle_id']])) {
            $lot = $open[(int) $r['vehicle_id']];
            $assistedLots[(int) $r['user_id']][] = ['lot' => $lot, 'top' => (float) $r['top'],
                'leading' => (int) $lot['high_bidder_id'] === (int) $r['user_id']];
        }
    }
    // Outbid first (they need a call), then those leading, then the rest — each by name.
    $rank = static function (array $p) use (&$assistedLots): int {
        $mine = $assistedLots[(int) $p['id']] ?? [];
        return !$mine ? 2 : (array_filter($mine, static fn($m) => !$m['leading']) ? 0 : 1);
    };
    usort($assistedPeople, static fn($a, $b) => [$rank($a), $a['first_name'], $a['last_name']] <=> [$rank($b), $b['first_name'], $b['last_name']]);
    foreach ($assistedLots as &$list) {
        usort($list, static fn($a, $b) => [$a['leading'], $a['lot']['auction_ends_at']] <=> [$b['leading'], $b['lot']['auction_ends_at']]);
    }
    unset($list);
}

$admin_title = 'Bid desk';
$admin_nav = 'biddesk';
require APP_ROOT . '/includes/admin-header.php';
?>

<form class="admin-card desk-bar" method="get">
    <div class="field">
        <label for="desk-channel">Bid came in</label>
        <select class="select" id="desk-channel" name="channel" onchange="this.form.submit()">
            <?php foreach (BID_CHANNELS as $key => $label): if ($key === 'online') { continue; } ?>
                <option value="<?= e($key) ?>"<?= $channel === $key ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="field desk-search desk-who"><label for="desk-q">Find the vehicle <span class="help">— from the client's screenshot</span></label><input class="input" id="desk-q" name="q" value="<?= e(input('q')) ?>" placeholder="Lot no., stock code, or make + model + year"></div>
    <div class="field">
        <label for="desk-cat">Category</label>
        <select class="select" id="desk-cat" name="category" onchange="this.form.submit()">
            <option value="">All</option>
            <?php foreach (CATEGORIES as $key => $label): ?><option value="<?= e($key) ?>"<?= input('category') === $key ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
        </select>
    </div>
    <?php if ($bidder): ?><label class="desk-mine"><input type="checkbox" name="mine" value="1"<?= input('mine') !== '' ? ' checked' : '' ?> onchange="this.form.submit()"> Only lots <?= e($bidder['first_name']) ?> has bid on</label><?php endif; ?>
    <button class="btn btn-dark" type="submit">Show</button>
</form>

<datalist id="desk-people">
    <?php foreach ($people as $row): ?>
        <option value="<?= e($personLabel($row)) ?>" data-id="<?= (int) $row['id'] ?>"><?= $row['paid'] ? 'Paid — bids count' : 'NOT PAID — bids will not count' ?></option>
    <?php endforeach; ?>
</datalist>

<?php if (count($recent) > 1): ?>
    <div class="desk-recent">
        <span class="help">Last customers:</span>
        <?php foreach ($recent as $rid): if (!isset($byId[$rid])) { continue; } $r = $byId[$rid]; ?>
            <a class="desk-chip<?= $rid === $bidderId ? ' is-current' : '' ?><?= $r['paid'] ? '' : ' is-unpaid' ?>"
               href="<?= e(url('admin/bid-desk.php', array_filter(['bidder' => $rid, 'q' => input('q'), 'category' => input('category')]))) ?>">
                <i class="fa-solid <?= $r['paid'] ? 'fa-circle-check' : 'fa-triangle-exclamation' ?>"></i>
                <?= e($r['first_name'] . ' ' . mb_substr((string) $r['last_name'], 0, 1) . '.') ?>
            </a>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php if ($bidder): ?>
    <div class="desk-banner<?= $bidder['paid'] ? '' : ' is-unpaid' ?>">
        <i class="fa-solid <?= $bidder['paid'] ? 'fa-circle-check' : 'fa-triangle-exclamation' ?>"></i>
        <div><strong>Last customer: <?= e(trim($bidder['first_name'] . ' ' . $bidder['last_name'])) ?></strong>
            <?= $bidder['bidder_number'] ? '· ' . e($bidder['bidder_number']) : '' ?><?= $bidder['phone'] ? ' · ' . e($bidder['phone']) : '' ?>
            <span class="desk-paid"><?= $bidder['paid'] ? 'PAID — bids count' : 'NOT PAID — their bids fall away at the close' ?></span>
            <span class="help">· <?= e(BID_CHANNELS[$channel]) ?> · recorded against you</span></div>
        <?php if (!$bidder['paid']): ?><a class="btn btn-sm btn-dark" href="<?= url('admin/registrations.php') ?>">Registrations</a><?php endif; ?>
    </div>
    <?php $realEmail = $bidder['email'] && !str_ends_with(strtolower((string) $bidder['email']), '.invalid'); ?>
    <div class="admin-card desk-person">
        <ul class="desk-person-facts">
            <li><i class="fa-solid fa-user"></i> <strong><?= e(trim($bidder['first_name'] . ' ' . $bidder['last_name'])) ?></strong></li>
            <li><i class="fa-solid fa-location-dot"></i> <?= $bidder['address'] ? e((string) $bidder['address']) : '<span class="desk-missing">No address — add it below</span>' ?></li>
            <li><i class="fa-solid fa-id-card"></i> <?= $bidder['id_number'] ? e((($bidder['country'] ?? 'ZA') !== 'ZA' ? 'Passport ' : 'ID ') . $bidder['id_number']) : '<span class="desk-missing">No ID number</span>' ?></li>
            <li><i class="fa-solid fa-phone"></i> <?= $bidder['phone'] ? '<a href="tel:' . e((string) $bidder['phone']) . '">' . e((string) $bidder['phone']) . '</a>' : '<span class="desk-missing">No phone</span>' ?><?= $bidder['alt_phone'] ? ' · ' . e((string) $bidder['alt_phone']) : '' ?></li>
            <li><i class="fa-solid fa-envelope"></i> <?= $realEmail ? e((string) $bidder['email']) : '<span class="help">No email — phone them when outbid</span>' ?></li>
        </ul>
        <details class="desk-edit"<?= $bidder['address'] ? '' : ' open' ?>>
            <summary><i class="fa-solid fa-pen"></i> Edit name, phone, ID and address</summary>
            <form method="post" action="<?= e($back()) ?>" class="desk-form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="desk_details">
                <label><span>First name</span><input class="input" name="first_name" value="<?= e((string) $bidder['first_name']) ?>" required></label>
                <label><span>Surname</span><input class="input" name="last_name" value="<?= e((string) $bidder['last_name']) ?>" required></label>
                <label><span>Phone</span><input class="input" name="phone" value="<?= e((string) $bidder['phone']) ?>" inputmode="tel"></label>
                <label><span>ID or passport</span><input class="input" name="id_number" value="<?= e((string) $bidder['id_number']) ?>"></label>
                <label class="desk-wide"><span>Address</span><input class="input" name="address" value="<?= e((string) $bidder['address']) ?>" placeholder="Street, suburb, town"></label>
                <button class="btn btn-brand btn-sm" type="submit"><i class="fa-solid fa-floppy-disk"></i> Save details</button>
            </form>
        </details>
    </div>
<?php else: ?>
    <div class="desk-banner is-empty"><i class="fa-solid fa-hand-pointer"></i><div><strong>Find the vehicle, press Place bid</strong> — then choose who it is for and the amount.</div></div>
<?php endif; ?>

<?php if ($assistedPeople): ?>
<details class="admin-card desk-helper" open>
    <summary><i class="fa-solid fa-people-group"></i> Bidders we bid for <span class="desk-helper-count"><?= count($assistedPeople) ?></span>
        <span class="help">— where they are and how they stand on the open lots</span></summary>
    <input class="input desk-helper-find" type="search" placeholder="Find by name, number, phone or town" data-helper-find aria-label="Find a bidder we bid for">
    <div class="desk-helper-list">
        <?php foreach ($assistedPeople as $p): $pid = (int) $p['id']; $mine = $assistedLots[$pid] ?? [];
            $outbid = count(array_filter($mine, static fn($m) => !$m['leading'])); $lead = count($mine) - $outbid; ?>
            <div class="desk-helper-row<?= $pid === $bidderId ? ' is-current' : '' ?><?= $outbid ? ' has-outbid' : '' ?>"
                 data-helper-text="<?= e(mb_strtolower(trim($p['first_name'] . ' ' . $p['last_name'] . ' ' . $p['bidder_number'] . ' ' . $p['phone'] . ' ' . $p['alt_phone'] . ' ' . $p['town'] . ' ' . $p['address']))) ?>">
                <div class="desk-helper-who">
                    <span><strong><?= e(trim($p['first_name'] . ' ' . $p['last_name'])) ?></strong><?= $p['bidder_number'] ? ' <span class="help">· ' . e((string) $p['bidder_number']) . '</span>' : '' ?></span>
                    <span class="desk-helper-town"><i class="fa-solid fa-location-dot"></i> <?= $p['town'] !== '' ? e($p['town']) : '<span class="desk-missing">No address</span>' ?></span>
                    <?php if ($p['address'] && $p['town'] !== '' && mb_strtolower(trim((string) $p['address'])) !== mb_strtolower($p['town'])): ?><span class="help desk-helper-addr"><?= e((string) $p['address']) ?></span><?php endif; ?>
                    <?php if ($p['phone']): ?><a class="desk-helper-tel" href="tel:<?= e((string) $p['phone']) ?>"><i class="fa-solid fa-phone"></i> <?= e((string) $p['phone']) ?></a><?php endif; ?>
                </div>
                <div class="desk-helper-lots">
                    <?php if (!$mine): ?><span class="help">No bids on open lots</span><?php endif; ?>
                    <?php foreach ($mine as $m): $lot = $m['lot']; ?>
                        <a class="desk-helper-lot <?= $m['leading'] ? 'is-leading' : 'is-outbid' ?>" href="<?= e(url('admin/bid-desk.php', ['bidder' => $pid, 'place' => (int) $lot['id']])) ?>#lot-<?= (int) $lot['id'] ?>"
                           title="<?= $m['leading'] ? 'Leading' : 'Outbid — tap to bid again for ' . e((string) $p['first_name']) ?>">
                            <i class="fa-solid <?= $m['leading'] ? 'fa-trophy' : 'fa-arrow-trend-down' ?>"></i>
                            <?= $lot['lot_number'] ? 'Lot ' . (int) $lot['lot_number'] . ' · ' : '' ?><?= e(trim($lot['year'] . ' ' . $lot['make'] . ' ' . mb_strimwidth((string) $lot['model'], 0, 18, '…'))) ?>
                            · <?= $m['leading'] ? 'leading ' . e(format_rand((float) $lot['current_bid'])) : 'their ' . e(format_rand($m['top'])) . ', now ' . e(format_rand((float) $lot['current_bid'])) ?>
                        </a>
                    <?php endforeach; ?>
                </div>
                <div class="desk-helper-act">
                    <?php if ($mine): ?><span class="desk-helper-sum"><?= $lead ?> leading<?= $outbid ? ' · <strong>' . $outbid . ' outbid</strong>' : '' ?></span><?php endif; ?>
                    <a class="btn btn-sm <?= $pid === $bidderId ? 'btn-dark' : 'btn-brand' ?>" href="<?= e(url('admin/bid-desk.php', ['bidder' => $pid])) ?>"><?= $pid === $bidderId ? 'Bidding for them' : 'Bid for them' ?></a>
                    <?php if ($mine): ?><a class="btn btn-sm btn-outline" href="<?= e(url('admin/bid-desk.php', ['bidder' => $pid, 'mine' => 1])) ?>">Their lots</a><?php endif; ?>
                </div>
            </div>
        <?php endforeach; ?>
        <p class="help mb-0" data-helper-none hidden>Nobody matches.</p>
    </div>
</details>
<?php endif; ?>

<details class="admin-card desk-add">
    <summary><i class="fa-solid fa-user-plus"></i> New phone bidder <span class="help">— not on the system yet? Add them with their name and address and bid for them straight away</span></summary>
    <form method="post" action="<?= e($back()) ?>" class="desk-form">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="desk_add">
        <label><span>First name</span><input class="input" name="first_name" required></label>
        <label><span>Surname</span><input class="input" name="last_name" required></label>
        <label><span>Phone</span><input class="input" name="phone" inputmode="tel" required></label>
        <label><span>ID or passport</span><input class="input" name="id_number"></label>
        <label class="desk-wide"><span>Address</span><input class="input" name="address" placeholder="Street, suburb, town" required></label>
        <label class="desk-wide"><span>Email <span class="help">(optional — leave blank if they don't use email)</span></span><input class="input" type="email" name="email"></label>
        <button class="btn btn-brand btn-sm" type="submit"><i class="fa-solid fa-user-plus"></i> Add and bid for them</button>
        <span class="help desk-wide">They get a bidder number and count as registered, like the bidders on Bidders we bid for.</span>
    </form>
</details>

<p class="help"><?= count($lots) ?> open lot<?= count($lots) === 1 ? '' : 's' ?>, closing soonest first. Prices refresh by themselves every few seconds.</p>

<div class="desk-grid" data-desk>
    <?php foreach ($lots as $v): $s = live_state($v); $leader = $leaders[(int) $v['high_bidder_id']] ?? null; $ours = $bidderId > 0 && (int) $v['high_bidder_id'] === $bidderId; ?>
        <article class="desk-card<?= $ours ? ' is-leading' : '' ?>" id="lot-<?= (int) $v['id'] ?>" data-desk-lot="<?= (int) $v['id'] ?>"
                 data-title="<?= e(vehicle_title($v)) ?>" data-lotno="<?= (int) $v['lot_number'] ?>" data-cover="<?= e(media($v['cover'])) ?>"
                 data-next="<?= (int) $s['next_bid'] ?>" data-inc="<?= (int) $s['increment'] ?>" data-leader="<?= (int) $v['high_bidder_id'] ?>"
                 data-bidders="<?= e(implode(',', $lotBidders[(int) $v['id']] ?? [])) ?>">
            <a class="desk-photo" href="<?= e(vehicle_url($v)) ?>" target="_blank" rel="noopener">
                <img src="<?= e(media($v['cover'])) ?>" alt="" loading="lazy">
                <?php if ($v['lot_number']): ?><span class="desk-lotno">Lot <?= (int) $v['lot_number'] ?></span><?php endif; ?>
                <span class="desk-clock"><i class="fa-regular fa-clock"></i> <span data-ends="<?= e($s['ends_at']) ?>"><?= e(time_left_label($v['auction_ends_at'])) ?></span></span>
            </a>
            <div class="desk-body">
                <strong class="desk-title"><?= e(vehicle_title($v)) ?></strong>
                <span class="desk-ids"><?= $v['stock_code'] ? '<b>' . e($v['stock_code']) . '</b>' : '' ?><?= (int) $v['mileage'] > 0 ? ' · ' . e(format_km($v['mileage'])) : '' ?><?= $v['colour'] ? ' · ' . e((string) $v['colour']) : '' ?></span>
                <div class="desk-figures">
                    <div><small data-desk-label><?= $s['current_bid'] === null ? 'Opening' : 'Current' ?></small><b data-desk-current><?= e($s['current_bid_fmt'] ?? format_rand($v['starting_bid'])) ?></b></div>
                    <div><small>Next bid</small><b data-desk-next><?= e($s['next_bid_fmt']) ?></b></div>
                    <div><small>Step</small><b>+<span data-desk-inc><?= e($s['increment_fmt']) ?></span></b></div>
                </div>
                <div class="desk-leader" data-desk-leader><?= $ours ? '<i class="fa-solid fa-trophy"></i> This customer is leading' : ($leader ? 'Leading: ' . e($leader) . ' · ' . (int) $v['bid_count'] . ' bids' : 'No bids yet') ?></div>
                <?php if (!empty($maxBids[(int) $v['id']])): ?>
                    <ul class="desk-max">
                        <?php foreach ($maxBids[(int) $v['id']] as $m): ?>
                            <li class="<?= $m['exhausted_at'] ? 'is-out' : '' ?>"><i class="fa-solid fa-robot"></i>
                                <?= e($m['first_name'] . ' ' . mb_substr((string) $m['last_name'], 0, 1) . '.') ?> up to <strong><?= e(format_rand((float) $m['max_amount'])) ?></strong><?= $m['exhausted_at'] ? ' — passed, call them' : '' ?>
                                <form method="post" action="<?= e($back()) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="desk_max_cancel">
                                    <input type="hidden" name="vehicle_id" value="<?= (int) $v['id'] ?>"><input type="hidden" name="bidder_id" value="<?= (int) $m['user_id'] ?>">
                                    <button class="desk-max-x" type="submit" title="Stop auto-bidding" data-confirm="Stop auto-bidding for <?= e($m['first_name']) ?> on this lot?">&times;</button></form></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
                <div class="desk-actions">
                    <button class="btn btn-brand btn-lg desk-place" type="button" data-desk-place="<?= (int) $v['id'] ?>"><i class="fa-solid fa-gavel"></i> Place bid</button>
                    <?php if ($bidder): ?>
                        <form method="post" action="<?= e($back()) ?>" class="desk-again">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="desk_bid">
                            <input type="hidden" name="vehicle_id" value="<?= (int) $v['id'] ?>">
                            <button class="btn btn-outline" type="submit" name="amount" value="<?= (int) $s['next_bid'] ?>" data-desk-step="0"
                                    data-confirm="Bid <?= e($s['next_bid_fmt']) ?> on <?= e(vehicle_title($v)) ?> for <?= e(trim($bidder['first_name'] . ' ' . $bidder['last_name']) . ($bidder['paid'] ? '' : ' (NOT PAID — this bid will not count at the close)')) ?>?">
                                <?= e($bidder['first_name']) ?> again: <span><?= e($s['next_bid_fmt']) ?></span></button>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
        </article>
    <?php endforeach; ?>
</div>
<?php if (!$lots): ?><p class="text-muted">No open lots match.</p><?php endif; ?>

<dialog class="desk-dialog" id="desk-dialog">
    <form method="post" action="<?= e($back()) ?>" id="desk-pick">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="desk_bid">
        <input type="hidden" name="vehicle_id" value="">
        <input type="hidden" name="bidder_id" value="">
        <input type="hidden" name="amount" value="">
        <header class="desk-dlg-head">
            <img src="" alt="" data-dlg-cover>
            <div><strong data-dlg-title></strong><span class="help" data-dlg-lot></span>
                <span>Next bid <b data-dlg-next></b> · step <span data-dlg-inc></span></span></div>
            <button class="desk-dlg-x" type="button" data-dlg-close aria-label="Close">&times;</button>
        </header>

        <h3>1. Who is it for?</h3>
        <input class="input" list="desk-people" autocomplete="off" placeholder="Type a name, bidder number, phone or town" data-dlg-find>
        <div class="desk-dlg-group" data-dlg-onlot><span class="help">Already bidding on this lot</span><div class="desk-dlg-chips"></div></div>
        <div class="desk-dlg-group" data-dlg-recent><span class="help">Recent customers</span><div class="desk-dlg-chips"></div></div>
        <div class="desk-dlg-group" data-dlg-assisted><span class="help">Bidders we bid for</span><div class="desk-dlg-chips"></div></div>
        <p class="desk-dlg-who" data-dlg-who>Nobody chosen yet.</p>
        <p class="help"><a href="#" data-dlg-new><i class="fa-solid fa-user-plus"></i> Not on the system? Add a new phone bidder</a></p>

        <h3>2. How much?</h3>
        <div class="desk-dlg-amounts">
            <button class="btn btn-outline" type="button" data-dlg-step="0"></button>
            <button class="btn btn-outline" type="button" data-dlg-step="1"></button>
            <button class="btn btn-outline" type="button" data-dlg-step="2"></button>
            <input class="input" inputmode="numeric" placeholder="Own amount" aria-label="Own amount" data-dlg-own>
        </div>
        <label class="desk-dlg-channel">Bid came in
            <select class="select" name="channel">
                <?php foreach (BID_CHANNELS as $key => $label): if ($key === 'online') { continue; } ?>
                    <option value="<?= e($key) ?>"<?= $channel === $key ? ' selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <button class="btn btn-brand btn-lg desk-dlg-go" type="submit" disabled data-dlg-go>Choose who it is for</button>
        <button class="btn btn-outline desk-dlg-go mt-1" type="submit" disabled data-dlg-max><i class="fa-solid fa-robot"></i> Or: auto-bid for them up to this amount</button>
        <p class="help mb-0">Auto-bid: the site bids for them the moment someone outbids them, one step at a time, up to the amount — no need to watch the lot.</p>
    </form>
</dialog>

<script>
// Bidders we bid for: filter as you type.
(function () {
    var find = document.querySelector('[data-helper-find]');
    if (!find) return;
    var rows = document.querySelectorAll('[data-helper-text]'), none = document.querySelector('[data-helper-none]');
    find.addEventListener('input', function () {
        var words = find.value.toLowerCase().trim().split(/\s+/).filter(Boolean), shown = 0;
        rows.forEach(function (r) {
            var ok = words.every(function (w) { return r.dataset.helperText.indexOf(w) !== -1; });
            r.hidden = !ok; if (ok) shown++;
        });
        none.hidden = shown > 0;
    });
})();
</script>
<script>
// Place bid: who for, how much, done.
(function () {
    var dlg = document.getElementById('desk-dialog');
    if (!dlg || !dlg.showModal) return;
    var form = document.getElementById('desk-pick');
    var people = <?= json_encode((object) $pickerPeople, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
    var recent = <?= json_encode(array_values($recent)) ?>;
    var assisted = Object.keys(people).filter(function (id) { return people[id].assisted; });
    var rand = function (n) { return 'R' + Math.round(n).toLocaleString('en-ZA').replace(/,/g, ' '); };
    var q = function (sel) { return dlg.querySelector(sel); };
    var card = null, who = 0, amount = 0;

    var refresh = function () {
        var p = people[who];
        q('[data-dlg-who]').innerHTML = p
            ? '<i class="fa-solid ' + (p.paid ? 'fa-circle-check' : 'fa-triangle-exclamation') + '"></i> <strong></strong> ' + (p.paid ? '<span class="desk-tag-paid">PAID</span>' : '<span class="desk-tag-unpaid">NOT PAID — bid will not count at the close</span>')
            : 'Nobody chosen yet.';
        if (p) q('[data-dlg-who] strong').textContent = p.label;
        dlg.querySelectorAll('.desk-dlg-chips button').forEach(function (b) { b.classList.toggle('is-current', Number(b.dataset.id) === who); });
        dlg.querySelectorAll('[data-dlg-step]').forEach(function (b) { b.classList.toggle('is-current', Number(b.dataset.value) === amount); });
        var go = q('[data-dlg-go]');
        go.disabled = !(p && amount > 0);
        go.textContent = !p ? 'Choose who it is for' : (amount > 0 ? 'Place ' + rand(amount) + ' for ' + p.name : 'Choose the amount');
        var mx = q('[data-dlg-max]');
        mx.disabled = go.disabled;
        mx.innerHTML = '<i class="fa-solid fa-robot"></i> ' + (p && amount > 0 ? 'Or: auto-bid for ' + p.name.split(' ')[0] + ' up to ' + rand(amount) : 'Or: auto-bid for them up to this amount');
        form.bidder_id.value = who || '';
        form.amount.value = amount || '';
    };
    var chips = function (box, ids) {
        var wrap = q(box), list = wrap.querySelector('.desk-dlg-chips');
        list.innerHTML = '';
        ids = ids.filter(function (id, i) { return people[id] && ids.indexOf(id) === i; });
        wrap.hidden = !ids.length;
        ids.forEach(function (id) {
            var p = people[id], b = document.createElement('button');
            b.type = 'button'; b.dataset.id = id; b.className = 'desk-chip' + (p.paid ? '' : ' is-unpaid');
            b.textContent = p.name + (p.number ? ' · ' + p.number : '') + (p.town ? ' · ' + p.town : '') + (Number(id) === Number(card.dataset.leader) ? ' (leading)' : '');
            b.addEventListener('click', function () { who = Number(id); q('[data-dlg-find]').value = ''; refresh(); });
            list.appendChild(b);
        });
    };
    var open = function (c) {
        card = c; who = 0;
        var next = Number(c.dataset.next), inc = Number(c.dataset.inc);
        amount = next;
        form.vehicle_id.value = c.dataset.deskLot;
        q('[data-dlg-cover]').src = c.dataset.cover;
        q('[data-dlg-title]').textContent = c.dataset.title;
        q('[data-dlg-lot]').textContent = Number(c.dataset.lotno) ? 'Lot ' + c.dataset.lotno : '';
        q('[data-dlg-next]').textContent = rand(next);
        q('[data-dlg-inc]').textContent = rand(inc);
        dlg.querySelectorAll('[data-dlg-step]').forEach(function (b) {
            var value = next + Number(b.dataset.dlgStep) * inc;
            b.dataset.value = value;
            b.textContent = (b.dataset.dlgStep === '0' ? 'Next bid ' : '+' + b.dataset.dlgStep + ' step' + (b.dataset.dlgStep === '1' ? ' ' : 's ')) + rand(value);
        });
        q('[data-dlg-own]').value = '';
        q('[data-dlg-find]').value = '';
        chips('[data-dlg-onlot]', (c.dataset.bidders ? c.dataset.bidders.split(',') : []).map(Number).filter(function (id) { return id !== Number(c.dataset.leader); })
            .concat(c.dataset.leader !== '0' ? [Number(c.dataset.leader)] : []));
        chips('[data-dlg-recent]', recent);
        chips('[data-dlg-assisted]', assisted.map(Number));
        refresh();
        dlg.showModal();
        q('[data-dlg-find]').focus();
    };
    document.querySelectorAll('[data-desk-place]').forEach(function (b) {
        b.addEventListener('click', function () { open(b.closest('[data-desk-lot]')); });
    });
    var placeNow = document.querySelector('[data-desk-lot="<?= (int) $placeId ?>"]');
    if (placeNow) {
        placeNow.scrollIntoView({ block: 'center' }); open(placeNow);
        <?php if (input('bidder') !== '' && $bidderId > 0): ?>if (people[<?= (int) $bidderId ?>]) { who = <?= (int) $bidderId ?>; refresh(); }<?php endif; ?>
    }
    q('[data-dlg-find]').addEventListener('change', function () {
        var v = this.value;
        var match = Array.prototype.find.call(document.querySelectorAll('#desk-people option'), function (o) { return o.value === v; });
        if (match) { who = Number(match.dataset.id); refresh(); }
    });
    dlg.querySelectorAll('[data-dlg-step]').forEach(function (b) {
        b.addEventListener('click', function () { amount = Number(b.dataset.value); q('[data-dlg-own]').value = ''; refresh(); });
    });
    q('[data-dlg-own]').addEventListener('input', function () { amount = Number(this.value.replace(/\D/g, '')) || 0; refresh(); });
    q('[data-dlg-close]').addEventListener('click', function () { dlg.close(); });
    q('[data-dlg-new]').addEventListener('click', function (e) {
        e.preventDefault(); dlg.close();
        var add = document.querySelector('.desk-add'); add.open = true; add.scrollIntoView({ behavior: 'smooth' });
        add.querySelector('input[name="first_name"]').focus();
    });
    q('[data-dlg-max]').addEventListener('click', function () { form.action.value = 'desk_max'; });
    q('[data-dlg-go]').addEventListener('click', function () { form.action.value = 'desk_bid'; });
    form.addEventListener('submit', function (e) {
        var p = people[who];
        if (!p || !amount) { e.preventDefault(); return; }
        if (!p.paid && !confirm(p.name + ' has NOT paid their registration — this bid will not count at the close. Place it anyway?')) e.preventDefault();
    });
    dlg.addEventListener('click', function (e) { if (e.target === dlg) dlg.close(); });
})();

// Keep every card's figures and Bid buttons current without reloading the page.
(function () {
    var desk = document.querySelector('[data-desk]');
    if (!desk) return;
    var rand = function (n) { return 'R' + Math.round(n).toLocaleString('en-ZA').replace(/,/g, ' '); };
    var mine = <?= (int) $bidderId ?>;
    var cards = Array.prototype.slice.call(desk.querySelectorAll('[data-desk-lot]'));
    var ids = cards.map(function (c) { return c.dataset.deskLot; });
    if (!ids.length) return;
    var poll = function () {
        if (document.hidden) return;
        fetch('<?= url('ajax/state.php') ?>?ids=' + ids.join(','), { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                (res.states || []).forEach(function (st) {
                    var card = desk.querySelector('[data-desk-lot="' + st.id + '"]');
                    if (!card) return;
                    var cur = card.querySelector('[data-desk-current]');
                    var shown = st.current_bid_fmt || cur.textContent;
                    if (cur.textContent !== shown) { card.classList.remove('desk-flash'); void card.offsetWidth; card.classList.add('desk-flash'); }
                    cur.textContent = shown;
                    card.querySelector('[data-desk-label]').textContent = st.current_bid === null ? 'Opening' : 'Current';
                    card.querySelector('[data-desk-next]').textContent = st.next_bid_fmt;
                    card.querySelector('[data-desk-inc]').textContent = st.increment_fmt;
                    card.dataset.next = st.next_bid;
                    card.dataset.inc = st.increment;
                    if (!st.biddable) { var pb = card.querySelector('[data-desk-place]'); if (pb) { pb.disabled = true; pb.textContent = 'Closed'; } }
                    card.querySelectorAll('[data-desk-step]').forEach(function (b) {
                        var value = st.next_bid + Number(b.dataset.deskStep) * st.increment;
                        b.value = value;
                        b.querySelector('span').textContent = rand(value);
                        b.dataset.confirm = b.dataset.confirm.replace(/^Bid R[\d\s ]+/, 'Bid ' + rand(value));
                        if (!st.biddable) b.disabled = true;
                    });
                });
            })
            .catch(function () {});
    };
    setInterval(poll, 6000);
})();
</script>

<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
