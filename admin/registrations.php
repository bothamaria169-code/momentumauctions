<?php
/**
 * Admin → Registrations. Everybody who registered to bid, on their own page:
 * waiting for payment, invoiced, and paid (with their bidder number).
 *
 * From here the office sends the registration invoice with the banking details (or the
 * banking details alone) — always through the review screen first — and marks the
 * registration paid, which issues the bidder number and emails it. A registration has
 * no Buyer's Code: that belongs to Pre-Auction and finance purchases.
 */
require_once dirname(__DIR__) . '/config.php';
$me = require_admin();
$pdo = db();

if (!has_column('users', 'deposit_paid_at') || !has_tables('invoices')) {
    $admin_title = 'Registrations';
    $admin_nav = 'registrations';
    require APP_ROOT . '/includes/admin-header.php';
    echo database_update_notice('Registrations');
    require APP_ROOT . '/includes/admin-footer.php';
    exit;
}

$show = in_array(input('show'), ['waiting', 'asked', 'invoiced', 'paid'], true) ? input('show') : 'waiting';
$back = url('admin/registrations.php', array_filter(['show' => $show, 'q' => input('q')]));

if (is_post() && input('action') === 'remind_bidding') {
    // Everyone not paid up who has a bid on an open lot: those bids fall away at the close.
    require_csrf();
    $rows = $pdo->query("SELECT DISTINCT u.* FROM users u JOIN bids b ON b.user_id = u.id JOIN vehicles v ON v.id = b.vehicle_id
        WHERE u.role = 'bidder' AND u.status = 'active' AND u.deposit_paid_at IS NULL AND v.status = 'active' AND v.auction_ends_at > NOW()"
        . (has_column('users', 'bid_mode') ? " AND u.bid_mode <> 'assisted'" : ''))->fetchAll();
    $sent = 0;
    foreach ($rows as $row) {
        $sent += mail_registration_reminder($row) ? 1 : 0;
    }
    flash($sent ? 'success' : 'info', $sent . ' of ' . count($rows) . ' unpaid bidder(s) reminded to pay their registration.');
    redirect($back);
}

if (is_post()) {
    require_csrf();
    $who = $pdo->prepare("SELECT * FROM users WHERE id = ? AND role = 'bidder'");
    $who->execute([(int) input('user_id')]);
    $person = $who->fetch();
    $action = input('action');
    if (!$person) {
        flash('error', 'That registration was not found.');
    } elseif ($action === 'invoice' || $action === 'bank') {
        if (!filter_var((string) $person['email'], FILTER_VALIDATE_EMAIL)) {
            flash('error', 'This person has no valid email address. Add one on Bidders & staff first.');
        } else {
            $invoiceId = registration_invoice_for($person, input('size') === 'heavy' ? 'heavy' : 'light', (int) $me['id']);
            redirect(url('admin/invoice-review.php', ['id' => $invoiceId, 'mode' => $action === 'invoice' ? 'invoice_bank' : 'bank', 'back' => $back]));
        }
    } elseif ($action === 'submit_bank') {
        // Auction Hub Group's way: the person registers, asks for our banking details, and the
        // office submits the account to them. It shows on their My account → Banking details
        // and goes out by email, with the registration deposit and the reference to use.
        $filled = [];
        foreach (array_keys(BANK_FIELDS) as $key) {
            $filled[$key] = mb_substr(trim(input($key)), 0, 120);
        }
        if ($filled['bank_name'] === '' || $filled['bank_account_number'] === '') {
            flash('error', 'Fill in at least the bank and the account number.');
        } else {
            foreach ($filled as $key => $value) {   // the company account: the next registration gets it filled in
                set_setting($key, $value);
            }
            $reference = mb_substr(trim(input('reference')), 0, 60);
            $amount = registration_deposit(input('size') === 'heavy' ? 'truck' : 'car');
            $note = 'This is for your registration deposit of ' . format_rand($amount) . '. It is refunded in full if you do not buy, '
                . 'and goes towards your purchase if you do. Your bidder number is issued as soon as it reflects.'
                . (trim(input('note')) !== '' ? "\n\n" . mb_substr(trim(input('note')), 0, 500) : '');
            $details = json_encode($filled, JSON_UNESCAPED_UNICODE);
            $open = latest_bank_request((int) $person['id']);
            if ($open && $open['status'] === 'pending') {
                $pdo->prepare("UPDATE bank_requests SET status = 'approved', note = ?, details = ?, decided_at = NOW(), decided_by = ? WHERE id = ?")
                    ->execute([mb_substr($note, 0, 255), $details, (int) $me['id'], (int) $open['id']]);
            } else {
                $pdo->prepare("INSERT INTO bank_requests (user_id, reason, status, note, details, decided_at, decided_by)
                    VALUES (?, 'Registration deposit', 'approved', ?, ?, NOW(), ?)")
                    ->execute([(int) $person['id'], mb_substr($note, 0, 255), $details, (int) $me['id']]);
            }
            $sent = filter_var((string) $person['email'], FILTER_VALIDATE_EMAIL)
                && mail_bank_details_only((string) $person['email'], trim($person['first_name'] . ' ' . $person['last_name']),
                    $reference, $note, absolute_url('account.php') . '?tab=banking');
            flash($sent ? 'success' : 'info', $sent
                ? 'Bank account sent to ' . $person['email'] . ' (reference ' . ($reference ?: 'none') . '). They also see it under My account → Banking details.'
                : 'Bank account saved to ' . $person['first_name'] . '\'s My account → Banking details, but the email did not go out — check Admin → Email.');
        }
    } elseif ($action === 'remind') {
        $sent = mail_registration_reminder($person);
        flash($sent ? 'success' : 'error', $sent
            ? 'Reminder sent to ' . $person['email'] . ': pay the registration so their bids count.'
            : 'Not sent — check Admin → Email.');
    } elseif ($action === 'paid') {
        if (mark_deposit_paid((int) $person['id'])) {
            $pdo->prepare("UPDATE invoices SET status = 'paid', paid_at = NOW() WHERE user_id = ? AND kind = 'deposit' AND status IN ('draft','sent')")
                ->execute([(int) $person['id']]);
            $who->execute([(int) $person['id']]);
            $fresh = $who->fetch();
            mail_after_response(static fn() => mail_bidder_approved($fresh));
            flash('success', 'Registration paid. Bidder number ' . $fresh['bidder_number'] . ' is active and has been emailed to '
                . $fresh['first_name'] . '.');
        } else {
            flash('info', 'That registration was already paid.');
        }
    }
    redirect($back);
}

// Latest registration invoice per person, and what they told us when they applied.
$invoices = [];
foreach ($pdo->query("SELECT id, user_id, invoice_number, status, total_price, sent_at, created_at FROM invoices
    WHERE kind = 'deposit' AND user_id IS NOT NULL ORDER BY id") as $row) {
    $invoices[(int) $row['user_id']] = $row;
}
$applications = [];
foreach ($pdo->query("SELECT user_id, email, details FROM enquiries WHERE type = 'bidder' ORDER BY id") as $row) {
    $details = json_decode((string) $row['details'], true) ?: [];
    if ($row['user_id']) {
        $applications['u' . $row['user_id']] = $details;
    }
    if ($row['email']) {
        $applications['e' . strtolower((string) $row['email'])] = $details;
    }
}

// Who asked for our banking details from My account, and is still waiting for them.
$asked = [];
if (has_tables('bank_requests')) {
    foreach ($pdo->query("SELECT r.user_id, r.created_at, r.reason FROM bank_requests r
        JOIN (SELECT user_id, MAX(id) AS id FROM bank_requests GROUP BY user_id) last ON last.id = r.id
        WHERE r.status = 'pending'") as $row) {
        $asked[(int) $row['user_id']] = $row;
    }
}

// Who is bidding without paying (their bids fall away at the close), and when they were last reminded.
$bidding = [];
foreach ($pdo->query("SELECT b.user_id, COUNT(DISTINCT b.vehicle_id) AS lots FROM bids b JOIN vehicles v ON v.id = b.vehicle_id
    WHERE v.status = 'active' AND v.auction_ends_at > NOW() GROUP BY b.user_id") as $row) {
    $bidding[(int) $row['user_id']] = (int) $row['lots'];
}
$reminded = [];
if (has_tables('email_log')) {
    foreach ($pdo->query("SELECT user_id, MAX(created_at) AS at FROM email_log WHERE kind = 'registration_reminder' AND status = 'sent' AND user_id IS NOT NULL GROUP BY user_id") as $row) {
        $reminded[(int) $row['user_id']] = (string) $row['at'];
    }
}

$where = ["role = 'bidder'", "status = 'active'"];
$params = [];
if ($show === 'paid') {
    $where[] = 'deposit_paid_at IS NOT NULL';
} else {
    $where[] = 'deposit_paid_at IS NULL';
    $invoiced = array_keys(array_filter($invoices, static fn($i) => in_array($i['status'], ['sent'], true)));
    if ($show === 'asked') {
        $where[] = $asked ? 'id IN (' . implode(',', array_keys($asked)) . ')' : '0';
    } elseif ($show === 'invoiced') {
        $where[] = $invoiced ? 'id IN (' . implode(',', array_map('intval', $invoiced)) . ')' : '0';
    } elseif ($invoiced) {
        $where[] = 'id NOT IN (' . implode(',', array_map('intval', $invoiced)) . ')';
    }
}
if (input('q') !== '') {
    $like = '%' . addcslashes(input('q'), '%_\\') . '%';
    $where[] = "(CONCAT_WS(' ', first_name, last_name) LIKE ? OR email LIKE ? OR phone LIKE ? OR id_number LIKE ? OR bidder_number LIKE ?)";
    array_push($params, $like, $like, $like, $like, $like);
}
$stmt = $pdo->prepare('SELECT * FROM users WHERE ' . implode(' AND ', $where) . ' ORDER BY ' . ($show === 'paid' ? 'deposit_paid_at DESC' : 'created_at DESC') . ' LIMIT 300');
$stmt->execute($params);
$people = $stmt->fetchAll();
if ($show !== 'paid') {
    // The ones bidding come first: they are the ones to chase.
    usort($people, static fn($a, $b) => [isset($asked[(int) $b['id']]), $bidding[(int) $b['id']] ?? 0]
        <=> [isset($asked[(int) $a['id']]), $bidding[(int) $a['id']] ?? 0]);
}
$biddingUnpaid = count(array_filter(array_keys($bidding), static function (int $id) use ($pdo): bool {
    static $unpaid = null;
    $unpaid ??= array_flip(array_map('intval', $pdo->query("SELECT id FROM users WHERE role = 'bidder' AND status = 'active' AND deposit_paid_at IS NULL"
        . (has_column('users', 'bid_mode') ? " AND bid_mode <> 'assisted'" : ''))->fetchAll(PDO::FETCH_COLUMN)));
    return isset($unpaid[$id]);
}));

$counts = [
    'waiting'  => 0,
    'asked'    => 0,
    'invoiced' => 0,
    'paid'     => (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'bidder' AND status = 'active' AND deposit_paid_at IS NOT NULL")->fetchColumn(),
];
foreach ($pdo->query("SELECT id FROM users WHERE role = 'bidder' AND status = 'active' AND deposit_paid_at IS NULL") as $row) {
    $sent = ($invoices[(int) $row['id']]['status'] ?? '') === 'sent';
    $counts[$sent ? 'invoiced' : 'waiting']++;
    $counts['asked'] += isset($asked[(int) $row['id']]) ? 1 : 0;
}
$bankDefaults = [];
foreach (array_keys(BANK_FIELDS) as $key) {
    $bankDefaults[$key] = setting($key, (string) constant(strtoupper($key)));
}
$light = registration_deposit('car');
$heavy = registration_deposit('truck');

$admin_title = 'Bidders';
$admin_nav = 'registrations';
require APP_ROOT . '/includes/admin-header.php';
?>

<div class="chips-row mb-1">
    <?php foreach (['waiting' => 'Waiting for an invoice', 'asked' => 'Asked for banking details', 'invoiced' => 'Invoiced, not paid yet', 'paid' => 'Paid — bidder number issued'] as $key => $label): ?>
        <a class="cat-pill<?= $show === $key ? ' active' : '' ?>" href="<?= url('admin/registrations.php', ['show' => $key]) ?>"><?= e($label) ?> (<?= $counts[$key] ?>)</a>
    <?php endforeach; ?>
</div>

<?php if ($biddingUnpaid > 0 && $show !== 'paid'): ?>
<form class="admin-card row" method="post" style="gap:12px;flex-wrap:wrap;align-items:center;border-left:4px solid var(--live)">
    <?= csrf_field() ?>
    <div style="flex:1;min-width:240px"><strong><?= $biddingUnpaid ?> registered bidder<?= $biddingUnpaid === 1 ? ' is' : 's are' ?> bidding without paying.</strong>
        <span class="help">Their bids fall away when the lots close. Remind them to pay their registration.</span></div>
    <button class="btn btn-brand" name="action" value="remind_bidding" data-confirm="Email all <?= $biddingUnpaid ?> a reminder to pay their registration?"><i class="fa-solid fa-bell"></i> Remind them all</button>
</form>
<?php endif; ?>

<form class="admin-card toolbar" method="get">
    <input type="hidden" name="show" value="<?= e($show) ?>">
    <div class="field" style="min-width:300px"><label for="q">Search</label><input class="input" id="q" name="q" value="<?= e(input('q')) ?>" placeholder="Name, email, phone, ID or bidder number"></div>
    <button class="btn btn-dark" type="submit">Search</button>
    <span class="help" style="margin-left:auto">Registration deposit: <?= e(format_rand($light)) ?> cars &amp; bakkies · <?= e(format_rand($heavy)) ?> trucks, trailers &amp; plant</span>
</form>

<div class="reg-grid">
    <?php foreach ($people as $p):
        $inv = $invoices[(int) $p['id']] ?? null;
        $app = $applications['u' . $p['id']] ?? $applications['e' . strtolower((string) $p['email'])] ?? [];
        $wantsHeavy = false;
        foreach (HEAVY_CATEGORIES as $cat) {
            $wantsHeavy = $wantsHeavy || str_contains(strtolower((string) ($app['looking_for'] ?? '')), $cat);
        }
    ?>
        <article class="reg-card">
            <header>
                <div>
                    <strong><?= e(trim($p['first_name'] . ' ' . $p['last_name'])) ?></strong>
                    <span class="help">Registered <?= e(format_datetime($p['created_at'], 'j M Y')) ?></span>
                </div>
                <?php if ($p['deposit_paid_at']): ?>
                    <span class="reg-number"><?= e((string) $p['bidder_number']) ?></span>
                <?php elseif ($inv && $inv['status'] === 'sent'): ?>
                    <span class="status-tag yellow">Invoiced</span>
                <?php else: ?>
                    <span class="status-tag">New</span>
                <?php endif; ?>
            </header>
            <ul class="reg-facts">
                <li><i class="fa-solid fa-id-card"></i> <?= $p['id_number'] ? e((($p['country'] ?? 'ZA') !== 'ZA' ? 'Passport ' : 'ID ') . $p['id_number']) : '<span class="help">No ID number</span>' ?></li>
                <li><i class="fa-solid fa-envelope"></i> <?= $p['email'] ? '<a href="mailto:' . e($p['email']) . '">' . e($p['email']) . '</a>' : '<span class="help">No email</span>' ?></li>
                <li><i class="fa-solid fa-phone"></i> <?= $p['phone'] ? '<a href="tel:' . e($p['phone']) . '">' . e($p['phone']) . '</a>' : '<span class="help">No phone</span>' ?></li>
                <?php if (!empty($p['bank'])): ?><li><i class="fa-solid fa-building-columns"></i> <?= e((string) $p['bank']) ?></li><?php endif; ?>
                <?php if ($p['address']): ?><li><i class="fa-solid fa-location-dot"></i> <?= e($p['address']) ?></li><?php endif; ?>
                <?php if (!empty($app['looking_for'])): ?><li><i class="fa-solid fa-car-side"></i> Looking for: <?= e((string) $app['looking_for']) ?></li><?php endif; ?>
                <?php if (!empty($app['finance'])): ?><li><i class="fa-solid fa-hand-holding-dollar"></i> <?= e((string) $app['finance']) ?></li><?php endif; ?>
                <?php if (isset($asked[(int) $p['id']]) && !$p['deposit_paid_at']): ?><li class="reg-alert"><i class="fa-solid fa-building-columns"></i> Asked for banking details <?= e(format_datetime($asked[(int) $p['id']]['created_at'], 'j M H:i')) ?><?= $asked[(int) $p['id']]['reason'] ? ' — ' . e($asked[(int) $p['id']]['reason']) : '' ?></li><?php endif; ?>
                <?php if ($inv): ?><li><i class="fa-solid fa-file-invoice"></i> <?= e($inv['invoice_number']) ?> · <?= e(format_rand((float) $inv['total_price'])) ?> · <?= e(strtolower(INVOICE_STATUSES[$inv['status']] ?? $inv['status'])) ?></li><?php endif; ?>
                <?php if ($p['deposit_paid_at']): ?><li><i class="fa-solid fa-circle-check"></i> Paid <?= e(format_datetime($p['deposit_paid_at'], 'j M Y')) ?></li><?php endif; ?>
                <?php if (!$p['deposit_paid_at'] && !empty($bidding[(int) $p['id']])): ?><li class="reg-alert"><i class="fa-solid fa-gavel"></i> Bidding on <?= (int) $bidding[(int) $p['id']] ?> open lot<?= $bidding[(int) $p['id']] === 1 ? '' : 's' ?> — bids won't count until paid</li><?php endif; ?>
                <?php if (!$p['deposit_paid_at'] && isset($reminded[(int) $p['id']])): ?><li><i class="fa-solid fa-bell"></i> Reminded <?= e(format_datetime($reminded[(int) $p['id']], 'j M H:i')) ?></li><?php endif; ?>
            </ul>
            <?php if (!$p['deposit_paid_at']): ?>
                <form method="post" class="reg-actions">
                    <?= csrf_field() ?>
                    <input type="hidden" name="user_id" value="<?= (int) $p['id'] ?>">
                    <select class="select" name="size" aria-label="Which registration deposit">
                        <option value="light"><?= e(format_rand($light)) ?> — cars &amp; bakkies</option>
                        <option value="heavy"<?= $wantsHeavy ? ' selected' : '' ?>><?= e(format_rand($heavy)) ?> — trucks, trailers &amp; plant</option>
                    </select>
                    <button class="btn btn-brand btn-sm" name="action" value="invoice"<?= $p['email'] ? '' : ' disabled' ?>><i class="fa-solid fa-eye"></i> <?= $inv && $inv['status'] === 'sent' ? 'Resend invoice' : 'Invoice + banking' ?></button>
                    <button class="btn btn-outline btn-sm" name="action" value="bank"<?= $p['email'] ? '' : ' disabled' ?>>Banking only</button>
                    <button class="btn btn-outline btn-sm" name="action" value="remind"<?= $p['email'] ? '' : ' disabled' ?> data-confirm="Email <?= e($p['first_name']) ?> a reminder to pay their registration?"><i class="fa-solid fa-bell"></i> Remind to pay</button>
                    <button class="btn btn-dark btn-sm" name="action" value="paid"
                            data-confirm="Registration deposit received from <?= e($p['first_name']) ?>? This issues their bidder number and emails it.">
                        <i class="fa-solid fa-circle-check"></i> Registration paid</button>
                </form>
                <details class="reg-bank"<?= isset($asked[(int) $p['id']]) ? ' open' : '' ?>>
                    <summary><i class="fa-solid fa-building-columns"></i> Submit bank account<?= isset($asked[(int) $p['id']]) ? ' — they asked for it' : '' ?></summary>
                    <form method="post" class="reg-bank-form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="user_id" value="<?= (int) $p['id'] ?>">
                        <input type="hidden" name="action" value="submit_bank">
                        <?php foreach (BANK_FIELDS as $key => $label): ?>
                            <label><span><?= e($label) ?></span><input class="input" name="<?= e($key) ?>" value="<?= e($bankDefaults[$key]) ?>"<?= in_array($key, ['bank_name', 'bank_account_number'], true) ? ' required' : '' ?>></label>
                        <?php endforeach; ?>
                        <label><span>Deposit</span><select class="select" name="size">
                            <option value="light"><?= e(format_rand($light)) ?> — cars &amp; bakkies</option>
                            <option value="heavy"<?= $wantsHeavy ? ' selected' : '' ?>><?= e(format_rand($heavy)) ?> — trucks, trailers &amp; plant</option>
                        </select></label>
                        <label><span>Payment reference</span><input class="input" name="reference" maxlength="60" value="<?= e(payment_reference(trim($p['first_name'] . ' ' . $p['last_name'])) ?: ($p['bidder_number'] ?: registration_reference_for($p))) ?>"></label>
                        <label class="reg-bank-note"><span>Note (optional)</span><input class="input" name="note" maxlength="500" placeholder="e.g. Pay by Friday to bid on Saturday's auction"></label>
                        <button class="btn btn-brand btn-sm" type="submit" data-confirm="Send our bank account to <?= e($p['first_name']) ?><?= $p['email'] ? ' at ' . e($p['email']) : '' ?>?">
                            <i class="fa-solid fa-paper-plane"></i> Submit bank account</button>
                        <span class="help">Also shows on their My account → Banking details. Changing the account here updates it for everyone.</span>
                    </form>
                </details>
            <?php elseif ($inv): ?>
                <a class="btn btn-outline btn-sm" href="<?= e(url('admin/invoices.php', ['status' => 'paid'])) ?>">See invoice</a>
            <?php endif; ?>
        </article>
    <?php endforeach; ?>
</div>
<?php if (!$people): ?><p class="text-muted">Nobody here<?= input('q') !== '' ? ' matches that search' : '' ?>.</p><?php endif; ?>

<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
