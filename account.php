<?php
require_once __DIR__ . '/config.php';
close_expired_auctions();

$user = require_login();
$uid = (int) $user['id'];
$tabs = ['bids' => 'My bids', 'find' => 'Find me a vehicle', 'guide' => 'Auction guide', 'watchlist' => 'Watchlist', 'alerts' => 'Vehicle alerts',
    'won' => 'Won', 'viewings' => 'Viewings', 'enquiries' => 'My applications', 'invoices' => 'Invoices', 'payments' => 'Payments',
    'refunds' => 'Refunds', 'banking' => 'Banking details', 'profile' => 'Profile'];
if (referrals_on()) {
    $tabs = array_slice($tabs, 0, -1, true) + ['refer' => 'Bring a buyer'] + array_slice($tabs, -1, null, true);
}
$tab = isset($tabs[input('tab')]) ? input('tab') : 'bids';
$errors = [];

if (is_post()) {
    require_csrf();
    if (input('action') === 'payment') {
        $stored = store_payment_proof($_FILES['proof'] ?? [], $uid);
        if (isset($stored['error'])) {
            flash('error', $stored['error']);
        } else {
            $payment = [
                'vehicle_id' => (int) input('vehicle_id') ?: null,
                'kind'       => input('kind'),
                'amount'     => preg_replace('/[^\d.]/', '', input('amount')),
                'reference'  => input('reference') ?: payment_reference(trim($user['first_name'] . ' ' . $user['last_name'])),
                'file_path'  => $stored['path'],
                'file_type'  => $stored['type'],
            ];
            create_payment($uid, $payment);
            mail_after_response(static fn() => mail_payment_uploaded($payment, $user));
            flash('success', 'Thank you — your proof of payment is with our team. You will see the outcome on this page.');
        }
        redirect(url('account.php', ['tab' => 'payments']));
    }
    if (input('action') === 'find_request') {
        // "Find me a vehicle": what it is for and what they like. The office gets it as an
        // enquiry; a vehicle alert emails them when a match is loaded.
        $find = [
            'request'  => 'find_vehicle',
            'purpose'  => mb_substr(trim(input('purpose')), 0, 80),
            'category' => isset(CATEGORIES[input('category')]) ? input('category') : '',
            'make'     => mb_substr(trim(input('make')), 0, 60),
            'model'    => mb_substr(trim(input('model')), 0, 80),
            'budget'   => preg_replace('/[^\d]/', '', input('budget')),
            'finance'  => input('finance') === 'yes' ? 'yes' : (input('finance') === 'maybe' ? 'maybe' : 'no'),
            'notes'    => mb_substr(trim(input('notes')), 0, 1000),
        ];
        if ($find['purpose'] === '' && $find['category'] === '' && $find['make'] === '') {
            flash('error', 'Tell us at least what the vehicle is for, the type or a make.');
            redirect(url('account.php', ['tab' => 'find']));
        }
        $wants = trim($find['make'] . ' ' . $find['model']) ?: ($find['category'] !== '' ? CATEGORIES[$find['category']] : 'a vehicle');
        create_enquiry('contact', [
            'name' => trim($user['first_name'] . ' ' . $user['last_name']), 'email' => $user['email'], 'phone' => $user['phone'],
            'subject' => 'Find me a vehicle: ' . $wants,
            'message' => 'For: ' . ($find['purpose'] ?: '—') . "\nType: " . ($find['category'] !== '' ? CATEGORIES[$find['category']] : '—')
                . "\nMake / model: " . (trim($find['make'] . ' ' . $find['model']) ?: '—')
                . "\nBudget: " . ($find['budget'] !== '' ? format_rand((float) $find['budget']) : '—')
                . "\nFinance: " . $find['finance'] . ($find['notes'] !== '' ? "\n\n" . $find['notes'] : ''),
        ], null, $find);
        if (function_exists('vehicle_alert_save') && ($find['make'] !== '' || $find['category'] !== '' || $find['budget'] !== '')) {
            vehicle_alert_save(['email' => $user['email'], 'make' => $find['make'], 'model' => $find['model'],
                'category' => $find['category'], 'max_price' => $find['budget']], $uid);
        }
        flash('success', 'Thank you — our team will look out for ' . $wants . ' for you, and we will email you when a match comes in.');
        redirect(url('account.php', ['tab' => 'find']));
    }
    if (input('action') === 'refund') {
        if (!has_tables('refund_requests')) {
            flash('error', 'Refund requests are not switched on yet. Please phone the office.');
        } elseif (trim(input('account_number')) === '' || trim(input('account_holder')) === '') {
            flash('error', 'We need the account holder and the account number to pay money back.');
        } else {
            create_refund($uid, [
                'invoice_id'     => (int) input('invoice_id') ?: null,
                'reason'         => input('reason'),
                'amount'         => preg_replace('/[^\d.]/', '', input('amount')),
                'bank_name'      => input('bank_name'),
                'account_holder' => input('account_holder'),
                'account_number' => input('account_number'),
                'branch_code'    => input('branch_code'),
                'account_type'   => input('account_type'),
            ]);
            flash('success', 'Your refund request is with our accounts team. You will see it move on this page.');
        }
        redirect(url('account.php', ['tab' => 'refunds']));
    }
    if (input('action') === 'reg_invoice') {
        // The bidder asks for their registration invoice; it is drafted for the office to check and send.
        if (bidder_verified($user)) {
            flash('info', 'Your registration is already paid — your bidder number is active.');
        } else {
            $invoiceId = registration_invoice_for($user, input('size') === 'heavy' ? 'heavy' : 'light');
            $status = (string) db()->query('SELECT status FROM invoices WHERE id = ' . (int) $invoiceId)->fetchColumn();
            if ($status === 'draft') {
                mail_after_response(static fn() => mail_registration_invoice_request($user, $invoiceId));
                flash('success', 'Thank you — your registration invoice is on its way. Our team checks it and emails it with our banking details, normally within one working day.');
            } else {
                flash('info', 'Your registration invoice has already been sent — open it below.');
            }
        }
        redirect(url('account.php', ['tab' => 'guide']) . '#registration');
    }
    if (input('action') === 'viewing_book') {
        $kind = input('kind') === 'collect' ? 'collect' : 'preview';
        $vehicleId = (int) input('vehicle_id') ?: null;
        if ($kind === 'collect') {
            $own = db()->prepare("SELECT COUNT(*) FROM vehicles WHERE id = ? AND status = 'sold' AND high_bidder_id = ?");
            $own->execute([(int) $vehicleId, $uid]);
            if (!(int) $own->fetchColumn()) {
                $vehicleId = 0;
            }
        }
        $result = $kind === 'collect' && !$vehicleId ? 'Please choose the vehicle you won.'
            : viewing_book($user, $kind, $vehicleId, input('date'), input('time'), input('mechanic') !== '', input('note'));
        if (is_int($result)) {
            flash('success', $kind === 'preview'
                ? 'Your preview is booked for ' . viewing_label(input('date'), input('time')) . '. We have emailed you the details.'
                : 'Thank you — we have your date (' . viewing_label(input('date'), input('time')) . '). We confirm it by email, or offer you the nearest open slots.');
        } else {
            flash('error', $result);
        }
        redirect(url('account.php', ['tab' => 'viewings']));
    }
    if (input('action') === 'viewing_accept') {
        $ok = viewing_accept_slot($uid, (int) input('id'), (int) input('slot'));
        flash($ok ? 'success' : 'error', $ok ? 'Confirmed — we have emailed you the details. See you then!' : 'That slot is no longer available. Please choose another or book a new time.');
        redirect(url('account.php', ['tab' => 'viewings']));
    }
    if (input('action') === 'whatsapp_alerts' && has_column('users', 'whatsapp_alerts')) {
        db()->prepare('UPDATE users SET whatsapp_alerts = ? WHERE id = ?')->execute([input('on') !== '' ? 1 : 0, $uid]);
        flash('success', input('on') !== '' ? 'Done — we will WhatsApp you when a vehicle you bid on or watch receives a new bid.' : 'WhatsApp bid updates switched off.');
        redirect(url('account.php', ['tab' => input('back_tab') ?: 'profile']));
    }
    if (input('action') === 'move_deposit') {
        // The registration deposit is money we already hold. A buyer who would rather
        // take a lot off the floor than bid for it can have it moved across, which the
        // office does by hand on an invoice, so this is a request, not a transfer.
        $lot = input('lot') !== '' ? find_vehicle(input('lot')) : null;
        create_enquiry('offer', [
            'name'    => trim($user['first_name'] . ' ' . $user['last_name']),
            'email'   => (string) $user['email'],
            'phone'   => (string) ($user['phone'] ?? ''),
            'subject' => 'Move my registration deposit to a Pre-Auction purchase',
            'message' => input('message'),
        ], $lot ? (int) $lot['id'] : null, [
            'request'       => 'move the registration deposit to a Pre-Auction purchase',
            'bidder_number' => $user['bidder_number'] ?: null,
            'deposit'       => registration_deposit($lot),
            'lot'           => $lot['stock_code'] ?? null,
        ]);
        flash('success', 'Thank you — our team will put your registration deposit against that purchase and send you '
            . 'an invoice for the balance. Nothing is taken off your account until you accept it.');
        redirect(url('account.php', ['tab' => 'guide']));
    }
    if (input('action') === 'bank_request') {
        $open = latest_bank_request($uid);
        if ($open && $open['status'] === 'pending') {
            flash('info', 'You already have a request with our team — we will come back to you shortly.');
        } else {
            create_bank_request($uid, null, input('reason'));
            flash('success', 'Request sent. Our team releases banking details once they have checked your registration, and you will see them on this page.');
        }
        redirect(url('account.php', ['tab' => 'banking']));
    }
    if (input('action') === 'profile') {
        $first = input('first_name');
        $last = input('last_name');
        $phone = input('phone');
        if ($first === '' || $last === '') {
            $errors['name'] = 'Please enter your first name and surname.';
        }
        if (!valid_phone($phone)) {
            $errors['phone'] = 'Please enter a valid cellphone number.';
        }
        if (!$errors) {
            db()->prepare('UPDATE users SET first_name = ?, last_name = ?, phone = ?, company = ? WHERE id = ?')
                ->execute([mb_substr($first, 0, 80), mb_substr($last, 0, 80), mb_substr($phone, 0, 40), input('company') ?: null, $uid]);
            flash('success', 'Your details have been updated.');
            redirect(url('account.php', ['tab' => 'profile']));
        }
    } elseif (input('action') === 'password') {
        $new = (string) ($_POST['new_password'] ?? '');
        if (!password_verify((string) ($_POST['current_password'] ?? ''), $user['password_hash'])) {
            $errors['current_password'] = 'Your current password is incorrect.';
        } elseif (strlen($new) < 8) {
            $errors['new_password'] = 'Use at least 8 characters.';
        } elseif ($new !== (string) ($_POST['new_password_confirm'] ?? '')) {
            $errors['new_password'] = 'The new passwords do not match.';
        }
        if (!$errors) {
            db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([password_hash($new, PASSWORD_DEFAULT), $uid]);
            session_regenerate_id(true);
            flash('success', 'Your password has been changed.');
            redirect(url('account.php', ['tab' => 'profile']));
        }
    }
    $tab = 'profile';
}

$bidRows = db()->prepare("SELECT v.*, mine.my_bid, mine.my_bid_count, mine.last_bid_at,
        (SELECT COALESCE(i.thumb_path, i.path) FROM vehicle_images i WHERE i.vehicle_id = v.id ORDER BY i.sort_order, i.id LIMIT 1) AS cover
    FROM (SELECT vehicle_id, MAX(amount) AS my_bid, COUNT(*) AS my_bid_count, MAX(created_at) AS last_bid_at
            FROM bids WHERE user_id = ? GROUP BY vehicle_id) AS mine
    JOIN vehicles v ON v.id = mine.vehicle_id
    ORDER BY mine.last_bid_at DESC");
$bidRows->execute([$uid]);
$myBids = $bidRows->fetchAll();

$watchlist = fetch_vehicles('v.id IN (SELECT vehicle_id FROM watchlist WHERE user_id = ?)', [$uid], "v.status <> 'active', v.auction_ends_at ASC", 200);
$won = fetch_vehicles("v.status = 'sold' AND v.high_bidder_id = ?", [$uid], 'v.sold_at DESC', 200);

$enquiryRows = db()->prepare('SELECT e.*, v.slug, v.year, v.make, v.model FROM enquiries e LEFT JOIN vehicles v ON v.id = e.vehicle_id WHERE e.user_id = ? ORDER BY e.id DESC');
$enquiryRows->execute([$uid]);
$enquiries = $enquiryRows->fetchAll();

$leading = count(array_filter($myBids, static fn($v) => is_biddable($v) && (int) $v['high_bidder_id'] === $uid));
$watched = watched_ids($uid);
// Is their registration paid? It decides whether their bids can take a lot home, so it
// is the first thing this page says and it colours half of what is on it.
$verified = bidder_verified($user);

$bidStatus = static function (array $v) use ($uid): array {
    $mine = (int) $v['high_bidder_id'] === $uid;
    return match (auction_state($v)) {
        'live', 'closing' => $mine ? ['Leading' . (reserve_met($v) ? '' : ' · below reserve'), 'green'] : ['Outbid', 'red'],
        'sold'            => $mine ? ['Won', 'green'] : ['Sold to another bidder', ''],
        'ended'           => $mine ? ['Highest — awaiting approval', 'yellow'] : ['Closed', ''],
        default           => [nice_label(auction_state($v)), 'navy'],
    };
};

// The live bidding board: open lots they have bid on, and open lots they watch but have not bid on.
$liveBids = array_values(array_filter($myBids, 'is_biddable'));
$pastBids = array_values(array_filter($myBids, static fn($v) => !is_biddable($v)));
$bidIds = array_flip(array_map(static fn($v) => (int) $v['id'], $myBids));
$watchLive = array_values(array_filter($watchlist, static fn($v) => is_biddable($v) && !isset($bidIds[(int) $v['id']])));
$leadingCount = count(array_filter($liveBids, static fn($v) => (int) $v['high_bidder_id'] === $uid));
$outbidCount = count($liveBids) - $leadingCount;
$todayCount = count(array_filter(array_merge($liveBids, $watchLive), static fn($v) => strtotime((string) $v['auction_ends_at']) < strtotime('tomorrow')));

$page_title = 'My account';
require __DIR__ . '/includes/header.php';
?>

<section class="page-banner">
    <div class="container">
        <div class="crumbs"><a href="<?= url('index.php') ?>">Home</a><span>My account</span></div>
        <h1>Hello, <?= e($user['first_name']) ?></h1>
        <p>Your bids, the lots you watch and everything else, in one place. Bid right from here.</p>
        <?php if ($liveBids || $watchLive): ?>
            <div class="board-summary">
                <span class="is-good"><i class="fa-solid fa-trophy"></i> Leading on <?= $leadingCount ?></span>
                <span class="<?= $outbidCount ? 'is-bad' : '' ?>"><i class="fa-solid fa-arrow-trend-down"></i> Outbid on <?= $outbidCount ?></span>
                <span><i class="fa-regular fa-clock"></i> <?= $todayCount ?> closing today</span>
            </div>
        <?php endif; ?>
    </div>
</section>

<section class="section-tight section-alt">
    <div class="container">
        <?php if (!$verified): ?>
            <div class="callout callout-warn mb-0" style="margin-bottom:1.2rem">
                <div class="callout-icon"><i class="fa-solid fa-triangle-exclamation"></i></div>
                <div>
                    <h3>Register to make your bids count</h3>
                    <?= registration_box_html($user, false) ?>
                </div>
            </div>
        <?php endif; ?>

        <?php if ($won && viewings_ready()):
            $collectBooked = db()->prepare("SELECT vehicle_id FROM viewing_bookings WHERE user_id = ? AND kind = 'collect' AND status <> 'cancelled'");
            $collectBooked->execute([$uid]);
            $collectIds = array_map('intval', $collectBooked->fetchAll(PDO::FETCH_COLUMN));
            $needDate = array_filter($won, static fn($v) => !in_array((int) $v['id'], $collectIds, true) && strtotime((string) ($v['sold_at'] ?? 'now')) > strtotime('-30 days'));
            if ($needDate && $tab !== 'viewings'): ?>
            <div class="callout mb-0" style="margin-bottom:1.2rem">
                <div class="callout-icon"><i class="fa-solid fa-trophy"></i></div>
                <div><h3>Congratulations — choose your date to view and collect</h3>
                    <p>Pay within <?= e(payment_window_label()) ?> of the auction closing, then come and collect. You are welcome to bring a trusted mechanic.</p>
                    <a class="btn btn-brand btn-sm" href="<?= url('account.php', ['tab' => 'viewings']) ?>"><i class="fa-solid fa-calendar-plus"></i> Choose my date</a></div>
            </div>
        <?php endif; endif; ?>

        <?php $myApps = client_applications((string) $user['email'], $uid);
        foreach (array_filter($myApps, static fn($a) => $a['open']) as $ap): ?>
            <div class="account-buynow">
                <div class="account-buynow-main">
                    <span class="account-buynow-tag"><i class="fa-solid <?= e($ap['icon']) ?>"></i> Your <?= e($ap['kind']) ?> <?= $ap['kind'] === 'Pre-Auction' ? 'reservation' : 'application' ?> · step <?= (int) $ap['step'] ?> of <?= (int) $ap['steps'] ?></span>
                    <strong><?= e($ap['vehicle']) ?></strong>
                    <span class="help"><?= e($ap['text']) ?></span>
                </div>
                <?php if ($ap['code'] !== ''): ?>
                    <div class="account-buynow-code"><small>Your Buyer's Code</small><b><?= e($ap['code']) ?></b><small>Your gate pass at our head office, or on delivery — not a bidder number</small></div>
                <?php endif; ?>
                <a class="btn btn-brand btn-sm" href="<?= e($ap['link']) ?>">Open</a>
            </div>
        <?php endforeach; ?>

        <div class="account-head">
            <div class="bidder-card">
                <i class="fa-solid fa-id-card fa-2x" style="color:var(--accent)"></i>
                <div>
                    <small><?= $verified ? 'Your bidder number' : 'Bidder number' ?></small>
                    <strong><?= e($user['bidder_number'] ?: 'Not issued yet') ?></strong>
                    <?php if ($verified): ?><a class="help" href="<?= url('account.php', ['tab' => 'refunds', 'refund' => 'deposit']) ?>">Deposit refund</a><?php endif; ?>
                </div>
            </div>
            <div class="stat-cards account-stats mb-0">
                <div class="stat-card"><div class="num"><?= count($myBids) ?></div><div class="label">Lots bid on</div></div>
                <div class="stat-card"><div class="num"><?= $leading ?></div><div class="label">Currently leading</div></div>
                <div class="stat-card"><div class="num"><?= count($watchlist) ?></div><div class="label">Watching</div></div>
                <div class="stat-card"><div class="num"><?= count($won) ?></div><div class="label">Won</div></div>
            </div>
        </div>

        <nav class="tabs" aria-label="Account sections">
            <?php foreach ($tabs as $key => $label): ?>
                <a href="<?= url('account.php', ['tab' => $key]) ?>"<?= $tab === $key ? ' class="active" aria-current="page"' : '' ?>><?= e($label) ?></a>
            <?php endforeach; ?>
        </nav>

        <?php if ($tab === 'bids'): ?>
            <?php
            // One card per open lot: photo, Leading/Outbid, the figures, a countdown and one-tap bids.
            $boardCard = static function (array $v, bool $hasBid) use ($uid): void {
                $st = live_state($v, $uid);
                $leading = $hasBid && (int) $v['high_bidder_id'] === $uid;
                ?>
                <article class="board-card<?= $hasBid ? ($leading ? ' is-leading' : ' is-outbid') : '' ?>" data-board-lot="<?= (int) $v['id'] ?>" data-has-bid="<?= $hasBid ? 1 : 0 ?>">
                    <a class="board-photo" href="<?= e(vehicle_url($v)) ?>"><img src="<?= e(media($v['cover'])) ?>" alt="" loading="lazy">
                        <span class="board-clock"><i class="fa-regular fa-clock"></i> <span class="countdown" data-ends="<?= e($st['ends_at']) ?>"><?= e(time_left_label($v['auction_ends_at'])) ?></span></span></a>
                    <div class="board-body">
                        <a class="board-title" href="<?= e(vehicle_url($v)) ?>"><?= e(vehicle_title($v)) ?></a>
                        <span class="board-status" data-board-status><?= $hasBid ? ($leading ? '<i class="fa-solid fa-trophy"></i> You are leading' : '<i class="fa-solid fa-triangle-exclamation"></i> You have been outbid') : '<i class="fa-regular fa-heart"></i> Watching' ?></span>
                        <div class="board-figures">
                            <div><small>Current bid</small><b data-board-current><?= e($st['current_bid_fmt'] ?? format_rand($v['starting_bid'])) ?></b></div>
                            <?php if ($hasBid): ?><div><small>Your bid</small><b><?= e(format_rand($v['my_bid'])) ?></b></div><?php endif; ?>
                            <div><small>Step</small><b>+<span data-board-inc><?= e($st['increment_fmt']) ?></span></b></div>
                        </div>
                        <div class="board-actions">
                            <button class="btn btn-accent" type="button" data-board-bid="0" data-amount="<?= (int) $st['next_bid'] ?>"><i class="fa-solid fa-gavel"></i> Bid <span><?= e($st['next_bid_fmt']) ?></span></button>
                            <button class="btn btn-outline" type="button" data-board-bid="1" data-amount="<?= (int) ($st['next_bid'] + $st['increment']) ?>">+1 <span><?= e(format_rand($st['next_bid'] + $st['increment'])) ?></span></button>
                        </div>
                    </div>
                </article>
                <?php
            };
            ?>
            <?php if ($liveBids): ?>
                <h2 class="board-heading">Your live bids</h2>
                <div class="board-grid" data-board><?php foreach ($liveBids as $v) { $boardCard($v, true); } ?></div>
            <?php endif; ?>
            <?php if ($watchLive): ?>
                <h2 class="board-heading">Lots you are watching <span class="help">— bid in one tap</span></h2>
                <div class="board-grid" data-board><?php foreach ($watchLive as $v) { $boardCard($v, false); } ?></div>
            <?php endif; ?>
            <?php $recommended = bidder_recommendations($uid); if ($recommended): $hasRequest = bidder_find_request($uid) !== []; ?>
                <section class="for-you">
                    <div class="for-you-head">
                        <h2 class="board-heading mb-0">Bids to consider for you</h2>
                        <a class="help" href="<?= url('account.php', ['tab' => 'find']) ?>"><?= $hasRequest ? 'Change what you are looking for' : 'Tell us what you are looking for' ?></a>
                    </div>
                    <p class="help">Picked from <?= $hasRequest ? 'what you told us you need' : 'the vehicles you watched and bid on' ?>. No obligation.</p>
                    <div class="vehicle-grid">
                        <?php foreach ($recommended as $rec): $v = $rec['lot']; ?>
                            <div class="for-you-item">
                                <span class="for-you-why"><i class="fa-solid fa-thumbs-up"></i> <?= e(ucfirst(implode(' · ', $rec['reasons']))) ?></span>
                                <?php include __DIR__ . '/includes/vehicle-card.php'; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </section>
            <?php endif; ?>
            <?php if ($myBids && empty($recommended)): ?>
                <a class="find-strip" href="<?= url('account.php', ['tab' => 'find']) ?>"><i class="fa-solid fa-magnifying-glass"></i>
                    <span><strong>Looking for something specific?</strong> Tell us what it's for, the make and your budget — we'll look out for it.</span><i class="fa-solid fa-chevron-right"></i></a>
            <?php endif; ?>
            <?php if (!$myBids): $firstPicks = first_bid_picks($uid); ?>
                <div class="first-bid">
                    <h2 class="mb-0">Ready when you are</h2>
                    <p class="text-muted"><?= empty($recommended) ? 'A few vehicles you may like. ' : '' ?>No rush — bid when one feels right.</p>
                    <?php if ($firstPicks && empty($recommended)): ?>
                        <div class="vehicle-grid first-bid-grid"><?php foreach ($firstPicks as $v) { include __DIR__ . '/includes/vehicle-card.php'; } ?></div>
                    <?php endif; ?>
                    <div class="first-bid-ways">
                        <div><i class="fa-solid fa-gavel"></i><strong>Bid online</strong><span>Open a vehicle and press Bid. The highest bid when it closes wins.</span></div>
                        <div><i class="fa-brands fa-whatsapp"></i><strong>Let us bid for you</strong><span><a href="<?= e(whatsapp_url('Hi ' . SITE_NAME . ', please bid for me on a vehicle.')) ?>" target="_blank" rel="noopener">WhatsApp us</a> the vehicle and your limit.</span></div>
                        <div><i class="fa-solid fa-key"></i><strong>See it first</strong><span>Viewing every <?= e(VIEWING_DAY) ?>, <?= e(VIEWING_HOURS) ?>.</span></div>
                        <div><i class="fa-regular fa-heart"></i><strong>Just watch</strong><span>Tap the heart and we remind you before it closes.</span></div>
                    </div>
                    <div class="row" style="gap:.5rem;flex-wrap:wrap">
                        <a class="btn btn-brand" href="<?= url('account.php', ['tab' => 'find']) ?>"><i class="fa-solid fa-magnifying-glass"></i> Tell us what you're looking for</a>
                        <a class="btn btn-outline" href="<?= url('auctions.php') ?>">Browse all auctions</a>
                    </div>
                </div>
            <?php elseif (!$liveBids && !$watchLive): ?>
                <div class="empty-state"><i class="fa-solid fa-gavel"></i>
                    <h3>No live bids right now</h3>
                    <p class="text-muted">Tap the heart on any lot to follow it here, and bid on it in one tap.</p>
                    <a class="btn btn-brand" href="<?= url('inventory.php') ?>">See what's on auction</a></div>
            <?php endif; ?>
            <?php if ($pastBids): ?>
                <h2 class="board-heading">Finished</h2>
                <div class="panel table-wrap">
                    <table class="table">
                        <thead><tr><th>Lot</th><th>My highest bid</th><th>Final bid</th><th>Result</th></tr></thead>
                        <tbody>
                        <?php foreach ($pastBids as $v): [$label, $colour] = $bidStatus($v); ?>
                            <tr>
                                <td><a class="row" href="<?= e(vehicle_url($v)) ?>"><img class="thumb" src="<?= e(media($v['cover'])) ?>" alt=""><strong><?= e(vehicle_title($v)) ?></strong></a></td>
                                <td><?= e(format_rand($v['my_bid'])) ?></td>
                                <td><?= e(format_rand($v['current_bid'])) ?></td>
                                <td><span class="status-tag <?= $colour ?>"><?= e($label) ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

        <?php elseif ($tab === 'watchlist' || $tab === 'won'): $list = $tab === 'won' ? $won : $watchlist; ?>
            <?php if ($tab === 'won'): foreach ($won as $wv): if (strtotime((string) ($wv['sold_at'] ?? '')) < strtotime('-30 days')) { continue; }
                $wst = win_state((int) $wv['id']); $wok = !empty($wst['confirmed_at']) && (int) ($wst['user_id'] ?? 0) === $uid; ?>
                <div class="callout" style="margin-bottom:1rem"><div>
                    <?php if ($wok): ?>
                        <strong><i class="fa-solid fa-circle-check"></i> <?= e(vehicle_title($wv)) ?>:</strong> confirmed. Your invoice is emailed to you. You said you can come <?= e(viewing_label((string) $wst['date'], (string) $wst['time'])) ?>.
                        <a href="<?= e(url('win.php', ['v' => (int) $wv['id']])) ?>">Change my date</a>
                    <?php else: ?>
                        <strong><i class="fa-solid fa-trophy"></i> Congratulations — you won the <?= e(vehicle_title($wv)) ?>.</strong>
                        Please confirm that we should go ahead with your invoice and tell us when you can come through<?= time() < win_deadline($wv) ? ' — by ' . e(date('l j F', win_deadline($wv))) : '' ?>.
                        <a class="btn btn-brand btn-sm" href="<?= e(url('win.php', ['v' => (int) $wv['id']])) ?>">Confirm and choose my date</a>
                    <?php endif; ?>
                </div></div>
            <?php endforeach; endif; ?>
            <?php if ($list): ?>
                <div class="vehicle-grid">
                    <?php foreach ($list as $v) { include __DIR__ . '/includes/vehicle-card.php'; } ?>
                </div>
            <?php else: ?>
                <div class="empty-state">
                    <i class="fa-solid <?= $tab === 'won' ? 'fa-trophy' : 'fa-heart' ?>"></i>
                    <h3><?= $tab === 'won' ? 'No wins yet' : 'Your watchlist is empty' ?></h3>
                    <p class="text-muted"><?= $tab === 'won' ? 'Lots you win will appear here with next steps.' : 'Tap the heart on any lot to follow it here.' ?></p>
                    <a class="btn btn-brand" href="<?= url('inventory.php') ?>">Browse stock</a>
                </div>
            <?php endif; ?>

        <?php elseif ($tab === 'guide'): ?>
            <?php
            // Lots they are watching that can still be bought outright, for the deposit
            // transfer below: there is no point offering a lot that is already on bids.
            $preAuctionLots = array_filter($watchlist, static fn(array $lot): bool => pre_auction_offer($lot)['can']);
            $rules = [
                'Opening bid'      => 'Where bidding starts. A lot nobody has bid on can be bought outright at that figure.',
                'Increment'        => 'Cars & bakkies: R2 500 a bid. Trucks, trailers, plant & farm: R5 000 a bid.',
                'Reserve'          => 'Confidential. The bar on the lot turns green when the bidding passes it.',
                'Anti-sniping'     => 'A bid in the last ' . (int) (ANTI_SNIPE_SECONDS / 60) . ' minutes pushes the closing time out by ' . (int) (ANTI_SNIPE_SECONDS / 60) . ' more.',
                'Who wins'         => 'The highest bid from a bidder whose registration is paid. Unpaid bids fall away at the close.',
                'Viewing'          => VIEWING_DAY_LABEL . '. Bring your bidder number.',
                'Registration'     => registration_deposit_range() . ', paid once. It is what makes your bids count.',
                'On the invoice'   => 'Your bid'
                    . (buyers_premium_rate() > 0 ? ', buyer\'s premium of ' . buyers_premium_label() : '')
                    . (admin_fee() > 0 ? ', admin fee of ' . format_rand(admin_fee()) : '')
                    . ' and VAT at ' . (int) round(VAT_RATE * 100) . '%.',
            ];
            $steps = [
                ['Get your number', $verified
                    ? 'Done — your registration is paid and your bids count at the hammer.'
                    : 'Send us a motivation, we quote you the ' . registration_deposit_range() . ' registration (and finance if you want it), and the number is issued the day it reflects.'],
                ['Look before you bid', 'Viewing is every ' . VIEWING_DAY . ', ' . VIEWING_HOURS . ', for registered bidders. Photographs and a DEKRA grade tell you a lot, but not everything.'],
                ['Work out your ceiling', 'Use the calculator below so the figure in your head is the invoice figure, not the hammer figure. Then stop at it.'],
                ['Bid', 'Bid any time while the lot is open. A bid in the last ' . (int) (ANTI_SNIPE_SECONDS / 60) . ' minutes extends the lot, so there is no advantage in waiting for the last second.'],
                ['Win and pay', 'We invoice you, you pay, and you collect at the warehouse with your bidder number and your ID.'],
            ];
            ?>
            <div class="content-grid" style="align-items:start">
                <div>
                    <h2 class="mb-0">How buying at <?= e(SITE_NAME) ?> works</h2>
                    <p class="text-muted">Seven steps from registering to driving away, and the rules underneath.</p>
                    <?= bidder_guide_html() ?>

                    <div class="panel mt-2">
                        <div class="panel-head dark">The rules in short</div>
                        <div class="panel-body">
                            <ul class="spec-list mb-0">
                                <?php foreach ($rules as $rule => $what): ?>
                                    <li><span><?= e($rule) ?></span><span style="font-weight:400;text-align:right"><?= e($what) ?></span></li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    </div>
                    <p class="help mt-1">The full terms are on the <a href="<?= url('terms.php') ?>">terms page</a>, and
                       <a href="<?= url('how-it-works.php') ?>">How to bid</a> answers the questions we get asked most.</p>
                </div>

                <div class="stack">
                    <div class="panel">
                        <div class="panel-head <?= $verified ? 'green' : 'dark' ?>">Your registration deposit</div>
                        <div class="panel-body stack">
                            <div id="registration"><?= registration_box_html($user, $verified) ?></div>

                            <hr class="divider">
                            <strong>Would rather buy than bid?</strong>
                            <p class="mb-0">Any lot that has taken no bids can be bought outright at its opening bid,
                               and we can move your registration deposit across to it instead of holding it against
                               your bidding. Ask and we will invoice you the balance.</p>
                            <form method="post" class="stack">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="move_deposit">
                                <div class="field">
                                    <label for="lot">Which lot?</label>
                                    <select class="select" id="lot" name="lot">
                                        <option value="">Tell us below</option>
                                        <?php foreach ($preAuctionLots as $lot): ?>
                                            <option value="<?= e((string) $lot['slug']) ?>">
                                                <?= e(vehicle_title($lot)) ?> — <?= e(format_rand(pre_auction_offer($lot)['price'])) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <span class="help"><?= $preAuctionLots
                                        ? 'From your watchlist — lots nobody has bid on yet.'
                                        : 'Nothing on your watchlist can be bought outright at the moment, so tell us what you are after.' ?></span>
                                </div>
                                <div class="field">
                                    <label for="move-message">Anything we should know</label>
                                    <textarea class="textarea" id="move-message" name="message" rows="3"
                                              placeholder="The lot, or what you are looking for."></textarea>
                                </div>
                                <button class="btn btn-outline btn-block" type="submit">
                                    <i class="fa-solid fa-right-left"></i> Move my deposit to a purchase
                                </button>
                            </form>
                        </div>
                    </div>

                    <div class="panel">
                        <div class="panel-head">Auction calculator</div>
                        <div class="panel-body">
                            <?php
                            $calc_bid = 0.0;
                            $calc_intro = 'What a winning bid actually costs you, fees and VAT on.';
                            require __DIR__ . '/includes/auction-calculator.php';
                            ?>
                        </div>
                    </div>

                    <div class="panel">
                        <div class="panel-head">What it costs a month</div>
                        <div class="panel-body">
                            <?php
                            $calc_price = 0.0;
                            $calc_label = 'Purchase price';
                            $calc_compact = true;
                            require __DIR__ . '/includes/finance-calculator.php';
                            ?>
                        </div>
                    </div>

                    <div class="panel">
                        <div class="panel-head dark">Viewing day</div>
                        <div class="panel-body">
                            <p class="mb-0"><strong><?= e(VIEWING_DAY) ?>s, <?= e(VIEWING_HOURS) ?></strong>, at
                               <?= e(COMPANY_ADDRESS_SHORT) ?>. Registered bidders only — bring your bidder number.
                               Phone <a href="tel:<?= e(COMPANY_PHONE_INTL) ?>"><?= e(COMPANY_PHONE) ?></a> if you need
                               a lot pulled out for you to look at.</p>
                        </div>
                    </div>
                </div>
            </div>

        <?php elseif ($tab === 'alerts'): $myAlerts = vehicle_alerts_for_user($uid, (string) $user['email'], false); ?>
            <div class="content-grid" style="align-items:start">
                <div class="panel">
                    <div class="panel-head">What we are watching for you</div>
                    <div class="panel-body">
                        <?php if (!$myAlerts): ?>
                            <p class="mb-0 text-muted">Nothing yet. Fill the form in and we will
                               email you the day a lot that fits it opens for bids — you do not have to keep coming back
                               to look.</p>
                        <?php else: ?>
                            <ul class="spec-list">
                                <?php foreach ($myAlerts as $alert): ?>
                                    <li>
                                        <span>
                                            <strong><?= e(vehicle_alert_describe($alert)) ?></strong><br>
                                            <span class="help">
                                                <?php if ((int) $alert['is_active'] === 1): ?>
                                                    <?php
                                                    $alertOpen = vehicle_alert_open_lots($alert);
                                                    $alertAvailable = vehicle_alert_available_lots($alert);
                                                    ?>
                                                    <?= $alertOpen ?> on auction now<?php
                                                        if ($alertAvailable > $alertOpen): ?>,
                                                        <?= $alertAvailable - $alertOpen ?> to buy outright<?php
                                                        endif; ?> ·
                                                    <?= $alert['last_sent_at']
                                                        ? 'last email ' . e(format_datetime($alert['last_sent_at'], 'j M Y'))
                                                        : 'nothing sent yet' ?>
                                                <?php else: ?>
                                                    stopped — fill the form in again to switch it back on
                                                <?php endif; ?>
                                            </span>
                                        </span>
                                        <span>
                                            <?php if ((int) $alert['is_active'] === 1): ?>
                                                <a class="btn btn-outline btn-sm" href="<?= e(vehicle_alert_url($alert)) ?>">See them</a>
                                                <form class="inline-form" method="post" action="<?= url('alerts.php') ?>">
                                                    <?= csrf_field() ?>
                                                    <input type="hidden" name="action" value="stop">
                                                    <input type="hidden" name="id" value="<?= (int) $alert['id'] ?>">
                                                    <input type="hidden" name="back" value="<?= e(url('account.php', ['tab' => 'alerts'])) ?>">
                                                    <button class="btn btn-outline btn-sm" type="submit">Stop</button>
                                                </form>
                                            <?php else: ?>
                                                <span class="status-tag">off</span>
                                            <?php endif; ?>
                                        </span>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                            <p class="help mb-0">Every alert email carries the same off switch, so you never have to log
                               in to stop one.</p>
                        <?php endif; ?>
                    </div>
                </div>
                <?php
                $alert_heading = 'Add an alert';
                $alert_intro = 'One email when a lot that fits comes in, with up to six lots in it. Nothing in a quiet '
                    . 'week, and never the same lot twice.';
                require __DIR__ . '/includes/alert-form.php';
                ?>
            </div>

        <?php elseif ($tab === 'viewings'): $bookings = viewings_for_user($uid);
            $booked = array_map(static fn($b) => (int) $b['vehicle_id'], array_filter($bookings, static fn($b) => $b['kind'] === 'collect' && $b['status'] !== 'cancelled'));
            $toCollect = array_values(array_filter($won, static fn($v) => !in_array((int) $v['id'], $booked, true) && strtotime((string) ($v['sold_at'] ?? 'now')) > strtotime('-30 days'))); ?>
            <div class="content-grid" style="align-items:start">
                <div class="stack">
                    <?php if ($bookings): ?>
                        <div class="panel">
                            <div class="panel-head">Your bookings</div>
                            <div class="panel-body stack">
                                <?php foreach ($bookings as $b): ?>
                                    <div class="viewing-row">
                                        <div><strong><?= e(viewing_label($b['visit_date'], $b['visit_time'])) ?></strong>
                                            <span class="status-tag <?= ['requested' => 'yellow', 'offered' => 'navy', 'confirmed' => 'green', 'cancelled' => 'red'][$b['status']] ?? '' ?>"><?= e(VIEWING_STATUSES[$b['status']] ?? $b['status']) ?></span><br>
                                            <span class="help"><?= e($b['kind'] === 'preview' ? 'Preview' : 'View & collect') ?> · <?= e(viewing_subject($b)) ?><?= (int) $b['mechanic'] ? ' · with your mechanic' : '' ?></span>
                                            <?php if (!empty($b['office_note'])): ?><br><em class="help"><?= e($b['office_note']) ?></em><?php endif; ?></div>
                                        <?php if ($b['status'] === 'offered'): ?>
                                            <form method="post" class="stack" style="gap:.4rem"><?= csrf_field() ?><input type="hidden" name="action" value="viewing_accept"><input type="hidden" name="id" value="<?= (int) $b['id'] ?>">
                                                <span class="help">That time is taken — choose an open slot:</span>
                                                <?php foreach ($b['slots'] as $i => [$d, $t]): ?>
                                                    <button class="btn btn-outline btn-sm" name="slot" value="<?= $i ?>" type="submit"><?= e(viewing_label($d, $t)) ?></button>
                                                <?php endforeach; ?>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endif; ?>

                    <?php foreach ($toCollect as $v): ?>
                        <form class="panel" method="post"><?= csrf_field() ?>
                            <input type="hidden" name="action" value="viewing_book"><input type="hidden" name="kind" value="collect"><input type="hidden" name="vehicle_id" value="<?= (int) $v['id'] ?>">
                            <div class="panel-head green"><i class="fa-solid fa-trophy"></i> You won the <?= e(vehicle_title($v)) ?> — choose your date</div>
                            <div class="panel-body">
                                <p>When would you like to come and view and collect it? Monday to Saturday. Pay within <?= e(payment_window_label()) ?> of the auction closing; collect within <?= auction_term_int('collection_days') ?> days of paying.</p>
                                <div class="form-grid">
                                    <div class="field"><label>Date</label><input class="input" type="date" name="date" required min="<?= e(date('Y-m-d', strtotime('tomorrow'))) ?>" max="<?= e(date('Y-m-d', strtotime('+30 days'))) ?>"></div>
                                    <div class="field"><label>Time</label><select class="select" name="time"><?php foreach (collect_times() as $t): ?><option<?= $t === '10:00' ? ' selected' : '' ?>><?= e($t) ?></option><?php endforeach; ?></select></div>
                                    <div class="field field-full"><label class="check"><input type="checkbox" name="mechanic" value="1"> <span>I will bring a trusted mechanic</span></label></div>
                                    <div class="field field-full"><label>Anything we should know? <span class="help">(optional)</span></label><input class="input" name="note" maxlength="300"></div>
                                </div>
                                <button class="btn btn-brand mt-1" type="submit"><i class="fa-solid fa-calendar-plus"></i> Send my date</button>
                                <p class="help mt-1 mb-0">We confirm it by email, or offer you the nearest open slots.</p>
                            </div>
                        </form>
                    <?php endforeach; ?>
                </div>

                <form class="panel" method="post"><?= csrf_field() ?>
                    <input type="hidden" name="action" value="viewing_book"><input type="hidden" name="kind" value="preview">
                    <div class="panel-head">Book a <?= e(viewing_day_name()) ?> preview</div>
                    <div class="panel-body">
                        <p>Come and see the stock before you bid — every <?= e(viewing_day_name()) ?><?= defined('VIEWING_HOURS') ? ', ' . e(VIEWING_HOURS) : '' ?>, at <?= e(COMPANY_ADDRESS) ?>.
                           You are welcome to bring a trusted mechanic.</p>
                        <div class="form-grid">
                            <div class="field"><label>Day</label><select class="select" name="date"><?php foreach (preview_dates(4) as $d): ?><option value="<?= e($d) ?>"><?= e(date('l j F', strtotime($d))) ?></option><?php endforeach; ?></select></div>
                            <div class="field"><label>Time</label><select class="select" name="time"><?php foreach (preview_times() as $t): ?><option><?= e($t) ?></option><?php endforeach; ?></select></div>
                            <div class="field field-full"><label class="check"><input type="checkbox" name="mechanic" value="1"> <span>I will bring a trusted mechanic</span></label></div>
                            <div class="field field-full"><label>Which vehicles do you want to see? <span class="help">(optional)</span></label><input class="input" name="note" maxlength="300" placeholder="e.g. the Hilux and the Ranger"></div>
                        </div>
                        <button class="btn btn-brand mt-1" type="submit"><i class="fa-solid fa-calendar-check"></i> Book my preview</button>
                        <p class="help mt-1 mb-0">Confirmed straight away by email. Bring your ID<?= $verified ? ' and bidder number' : '' ?>.</p>
                    </div>
                </form>
            </div>

        <?php elseif ($tab === 'enquiries'): $allApps = client_applications((string) $user['email'], $uid); ?>
            <?php if ($allApps): ?>
                <div class="my-apps">
                    <?php foreach ($allApps as $ap): ?>
                        <a class="my-app<?= $ap['open'] ? '' : ' is-closed' ?>" href="<?= e($ap['link']) ?>">
                            <i class="fa-solid <?= e($ap['icon']) ?>"></i>
                            <span><small><?= e($ap['kind']) ?> · <?= e(format_datetime($ap['date'], 'j M Y')) ?><?= $ap['open'] ? ' · step ' . (int) $ap['step'] . ' of ' . (int) $ap['steps'] : '' ?></small>
                                <strong><?= e($ap['vehicle']) ?></strong><em><?= e($ap['text']) ?></em></span>
                            <?php if ($ap['code'] !== ''): ?><b class="my-app-code"><?= e($ap['code']) ?></b><?php endif; ?>
                            <span class="btn btn-outline btn-sm">Open</span>
                        </a>
                        <?php if ($ap['open']): ?><a class="help my-app-wa" href="<?= e(whatsapp_url('Hi ' . SITE_NAME . ', I am following up on my ' . $ap['kind'] . ' application for the ' . $ap['vehicle'] . '. Name: ' . trim($user['first_name'] . ' ' . $user['last_name']) . '. My link: ' . $ap['link'])) ?>" target="_blank" rel="noopener"><i class="fa-brands fa-whatsapp"></i> Follow up on WhatsApp</a><?php endif; ?>
                    <?php endforeach; ?>
                </div>
                <h3 class="mt-2 mb-1" style="font-size:1rem">Other enquiries</h3>
            <?php endif; ?>
            <?php $enquiries = array_values(array_filter($enquiries, static fn($q) => !in_array($q['type'], ['finance', 'offer'], true))); ?>
            <?php if ($enquiries): ?>
                <div class="panel table-wrap">
                    <table class="table">
                        <thead><tr><th>Date</th><th>Type</th><th>Subject</th><th>Status</th><th></th></tr></thead>
                        <tbody>
                        <?php foreach ($enquiries as $enquiry): ?>
                            <tr>
                                <td><?= e(format_datetime($enquiry['created_at'], 'j M Y, H:i')) ?></td>
                                <td><?= e(nice_label(str_replace('_', ' ', $enquiry['type']))) ?></td>
                                <td><?= $enquiry['slug'] ? '<a class="view-all" href="' . e(vehicle_url($enquiry)) . '">' . e($enquiry['subject'] ?: vehicle_title($enquiry)) . '</a>' : e($enquiry['subject'] ?: '—') ?></td>
                                <td><span class="status-tag <?= ['new' => 'yellow', 'in_progress' => 'navy', 'closed' => 'green'][$enquiry['status']] ?? '' ?>"><?= e(nice_label(str_replace('_', ' ', $enquiry['status']))) ?></span></td>
                                <td><?php if ($enquiry['status'] !== 'closed'): ?><a class="btn btn-outline btn-sm" href="<?= e(whatsapp_url('Hi ' . SITE_NAME . ', I am following up on my enquiry of ' . format_datetime($enquiry['created_at'], 'j M Y') . ': ' . ($enquiry['subject'] ?: ($enquiry['slug'] ? vehicle_title($enquiry) : 'general enquiry')) . '. Name: ' . trim($user['first_name'] . ' ' . $user['last_name']) . '.')) ?>" target="_blank" rel="noopener"><i class="fa-brands fa-whatsapp"></i> Follow up</a><?php endif; ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <div class="empty-state"><i class="fa-solid fa-envelope-open-text"></i><h3><?= $allApps ? 'No other enquiries' : 'No applications or enquiries yet' ?></h3><p class="text-muted">Pre-Auction requests, questions and sell requests you send while logged in appear here.</p></div>
            <?php endif; ?>

        <?php elseif ($tab === 'invoices'): $invoices = invoices_for_user($uid); ?>
            <?php if (!$invoices): ?>
                <div class="empty-state">
                    <i class="fa-solid fa-file-invoice"></i>
                    <h3>No invoices yet</h3>
                    <p class="text-muted">When you buy a lot before the auction, or win one, we write you an invoice
                       with your Buyer&rsquo;s Code on it and it appears here.</p>
                    <a class="btn btn-brand" href="<?= url('pre-auction.php') ?>">How buying before the auction works</a>
                </div>
            <?php else: ?>
                <div class="panel table-wrap">
                    <table class="table">
                        <thead><tr><th>Invoice</th><th>Vehicle</th><th>Amount</th><th>Status</th><th></th></tr></thead>
                        <tbody>
                        <?php foreach ($invoices as $row): ?>
                            <tr>
                                <td>
                                    <strong><?= e($row['invoice_number']) ?></strong><br>
                                    <span class="help">
                                        <?= e(format_datetime($row['created_at'], 'j M Y')) ?><br>
                                        <?php if (in_array($row['status'], ['deposit_paid', 'paid'], true)): ?>
                                            Code <strong><?= e($row['buyer_code']) ?></strong>
                                        <?php else: ?>
                                            Code follows once your payment is confirmed
                                        <?php endif; ?>
                                    </span>
                                </td>
                                <td>
                                    <?= e((string) ($row['vehicle_summary'] ?: '—')) ?>
                                    <?= $row['slug'] ? '<br><a class="view-all" href="' . url('vehicle.php', ['slug' => $row['slug']]) . '">See the lot</a>' : '' ?>
                                </td>
                                <td>
                                    <strong><?= e(format_rand((float) $row['total_price'])) ?></strong><br>
                                    <span class="help">
                                        reserve <?= e(format_rand((float) $row['deposit_amount'])) ?><br>
                                        balance <?= e(format_rand((float) $row['balance'])) ?>
                                    </span>
                                </td>
                                <td><span class="status-tag <?= ['sent' => 'yellow', 'deposit_paid' => 'navy', 'paid' => 'green', 'cancelled' => 'red', 'expired' => 'red'][$row['status']] ?? '' ?>"><?= e(INVOICE_STATUSES[$row['status']] ?? $row['status']) ?></span></td>
                                <td><a class="btn btn-outline btn-sm" href="<?= e(url('invoice.php', ['n' => $row['invoice_number'], 't' => $row['access_token']])) ?>">Open it</a> <a class="btn btn-outline btn-sm" href="<?= e(url('invoice.php', ['n' => $row['invoice_number'], 't' => $row['access_token'], 'pdf' => 1, 'dl' => 1])) ?>"><i class="fa-solid fa-file-pdf"></i> PDF</a></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

        <?php elseif ($tab === 'payments'): $payments = payments_for($uid); $won = won_lots_for($uid); ?>
            <div class="content-grid" style="align-items:start">
                <form class="panel" method="post" enctype="multipart/form-data">
                    <div class="panel-head">Send proof of payment</div>
                    <div class="panel-body">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="payment">
                        <div class="form-grid">
                            <div class="field">
                                <label for="kind">What is it for?</label>
                                <select class="select" id="kind" name="kind">
                                    <?php foreach (PAYMENT_KINDS as $key => $label): ?>
                                        <option value="<?= e($key) ?>"><?= e($label) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="field">
                                <label for="vehicle_id">Which lot? (if it is for one)</label>
                                <select class="select" id="vehicle_id" name="vehicle_id">
                                    <option value="">Not for a specific lot</option>
                                    <?php foreach ($won as $lot): ?>
                                        <option value="<?= (int) $lot['id'] ?>"><?= e(trim($lot['year'] . ' ' . $lot['make'] . ' ' . $lot['model'])) ?><?= $lot['stock_code'] ? ' (' . e($lot['stock_code']) . ')' : '' ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="field"><label for="amount">Amount paid (R)</label><input class="input" id="amount" name="amount" inputmode="decimal"></div>
                            <div class="field"><label for="reference">Reference used</label><input class="input" id="reference" name="reference" value="<?= e(payment_reference(trim($user['first_name'] . ' ' . $user['last_name']))) ?>"></div>
                            <div class="field field-full">
                                <label for="proof">The slip</label>
                                <input class="input" id="proof" name="proof" type="file" accept="image/jpeg,image/png,image/webp,application/pdf" required>
                                <span class="help">A photo or a PDF of the bank slip, up to 8 MB. Only our staff can open it.</span>
                            </div>
                        </div>
                        <button class="btn btn-brand mt-2" type="submit"><i class="fa-solid fa-upload"></i> Upload proof of payment</button>
                    </div>
                </form>

                <div class="panel">
                    <div class="panel-head">What you have sent</div>
                    <div class="panel-body">
                        <?php if (!$payments): ?>
                            <p class="mb-0 text-muted">Nothing yet. Upload a slip and our team will confirm it here.</p>
                        <?php else: ?>
                            <ul class="spec-list mb-0">
                                <?php foreach ($payments as $payment): ?>
                                    <li>
                                        <span>
                                            <?= e(format_datetime($payment['created_at'], 'j M Y')) ?><br>
                                            <span class="help"><?= e(PAYMENT_KINDS[$payment['kind']] ?? $payment['kind']) ?><?= $payment['slug'] ? ' · ' . e(trim($payment['year'] . ' ' . $payment['make'] . ' ' . $payment['model'])) : '' ?></span>
                                            <?= !empty($payment['note']) ? '<br><span class="help">' . e($payment['note']) . '</span>' : '' ?>
                                        </span>
                                        <span>
                                            <?= $payment['amount'] !== null ? '<strong>' . e(format_rand((float) $payment['amount'])) . '</strong><br>' : '' ?>
                                            <span class="status-tag <?= ['pending' => 'yellow', 'approved' => 'green', 'rejected' => 'red'][$payment['status']] ?? '' ?>"><?= e($payment['status']) ?></span>
                                        </span>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

        <?php elseif ($tab === 'refunds'): $refunds = refunds_for($uid); $myInvoices = invoices_for_user($uid); ?>
            <div class="content-grid" style="align-items:start">
                <form class="panel" method="post">
                    <div class="panel-head">Ask for a refund</div>
                    <div class="panel-body">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="refund">
                        <p>For a registration deposit you want back, or money paid on a lot that did not go through.
                           We pay into the account you give here, and only into an account in your own name.</p>
                        <div class="form-grid">
                            <div class="field">
                                <label for="refund-amount">Amount (R)</label>
                                <input class="input" id="refund-amount" name="amount" inputmode="decimal" value="<?= input('refund') === 'deposit' && $verified ? (int) round(registration_paid_amount($user)) : '' ?>">
                            </div>
                            <div class="field">
                                <label for="invoice_id">Against an invoice? (optional)</label>
                                <select class="select" id="invoice_id" name="invoice_id">
                                    <option value="">Not about an invoice</option>
                                    <?php foreach ($myInvoices as $row): ?>
                                        <option value="<?= (int) $row['id'] ?>"><?= e($row['invoice_number']) ?><?= $row['vehicle_summary'] ? ' — ' . e($row['vehicle_summary']) : '' ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="field"><label for="account_holder">Account holder</label><input class="input" id="account_holder" name="account_holder" required value="<?= e(trim($user['first_name'] . ' ' . $user['last_name'])) ?>"></div>
                            <div class="field"><label for="bank_name">Bank</label><input class="input" id="bank_name" name="bank_name"></div>
                            <div class="field"><label for="account_number">Account number</label><input class="input" id="account_number" name="account_number" required inputmode="numeric"></div>
                            <div class="field"><label for="branch_code">Branch code</label><input class="input" id="branch_code" name="branch_code" inputmode="numeric"></div>
                            <div class="field">
                                <label for="account_type">Account type</label>
                                <select class="select" id="account_type" name="account_type">
                                    <option>Cheque / current</option>
                                    <option>Savings</option>
                                    <option>Transmission</option>
                                    <option>Business</option>
                                </select>
                            </div>
                            <div class="field field-full">
                                <label for="reason">Why are you asking?</label>
                                <textarea class="textarea" id="reason" name="reason" rows="3" maxlength="500"><?= input('refund') === 'deposit' ? 'Registration deposit — I am not buying at the moment. Please refund it.' : '' ?></textarea>
                            </div>
                        </div>
                        <button class="btn btn-brand mt-2" type="submit"><i class="fa-solid fa-rotate-left"></i> Send the request</button>
                    </div>
                </form>

                <div class="panel">
                    <div class="panel-head">Your requests</div>
                    <div class="panel-body">
                        <?php if (!$refunds): ?>
                            <p class="text-muted">You have not asked for a refund.</p>
                        <?php else: ?>
                            <ul class="spec-list">
                                <?php foreach ($refunds as $row): ?>
                                    <li>
                                        <span>
                                            <?= e(format_datetime($row['created_at'], 'j M Y')) ?><br>
                                            <span class="help">
                                                <?= $row['invoice_number'] ? e($row['invoice_number']) . '<br>' : '' ?>
                                                <?= $row['admin_note'] ? e($row['admin_note']) : '' ?>
                                            </span>
                                        </span>
                                        <span>
                                            <strong><?= $row['amount'] !== null ? e(format_rand((float) $row['amount'])) : 'to confirm' ?></strong><br>
                                            <span class="status-tag <?= ['pending' => 'yellow', 'approved' => 'navy', 'paid' => 'green', 'rejected' => 'red'][$row['status']] ?? '' ?>"><?= e(REFUND_STATUSES[$row['status']] ?? $row['status']) ?></span>
                                        </span>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                        <p class="help mb-0">Approved refunds are paid into the account you gave, within seven working
                           days. We do not pay cash and we do not pay into somebody else&rsquo;s account.</p>
                    </div>
                </div>
            </div>

        <?php elseif ($tab === 'find'):
            $lastFind = null;
            $finds = db()->prepare("SELECT * FROM enquiries WHERE user_id = ? AND details LIKE '%find_vehicle%' ORDER BY id DESC LIMIT 1");
            $finds->execute([$uid]);
            if ($row = $finds->fetch()) {
                $lastFind = (json_decode((string) $row['details'], true) ?: []) + ['created_at' => $row['created_at'], 'status' => $row['status']];
            }
            $f = static fn(string $k): string => (string) ($lastFind[$k] ?? '');
            $purposes = ['Work / business', 'Transport & logistics', 'Construction', 'Farming', 'Personal / family', 'To resell', 'Other']; ?>
            <div class="form-card">
                <h2 class="mb-0">Find me a vehicle</h2>
                <p class="text-muted">Tell us what you need it for and what you like. Our team looks out for it, suggests lots
                   that fit, and we email you when a match comes in. No obligation.</p>
                <?php if ($lastFind): ?>
                    <p class="callout mb-1"><i class="fa-solid fa-circle-check"></i> We are looking out for
                        <strong><?= e(trim($f('make') . ' ' . $f('model')) ?: ($f('category') !== '' ? (CATEGORIES[$f('category')] ?? '') : 'a vehicle')) ?></strong>
                        <?= $f('purpose') !== '' ? 'for ' . e(strtolower($f('purpose'))) : '' ?> since <?= e(format_datetime($f('created_at'), 'j M')) ?>. Change it below any time.</p>
                <?php endif; ?>
                <form method="post" class="stack">
                    <?= csrf_field() ?><input type="hidden" name="action" value="find_request">
                    <div class="form-grid">
                        <div class="field"><label for="fPurpose">What is the vehicle for?</label>
                            <select class="select" id="fPurpose" name="purpose"><option value="">Choose…</option>
                                <?php foreach ($purposes as $p): ?><option<?= $f('purpose') === $p ? ' selected' : '' ?>><?= e($p) ?></option><?php endforeach; ?></select></div>
                        <div class="field"><label for="fCat">Type of vehicle</label>
                            <select class="select" id="fCat" name="category"><option value="">Any</option>
                                <?php foreach (CATEGORIES as $key => $label): ?><option value="<?= e($key) ?>"<?= $f('category') === $key ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
                        <div class="field"><label for="fMake">Make</label><input class="input" id="fMake" name="make" value="<?= e($f('make')) ?>" placeholder="e.g. Isuzu, Toyota"></div>
                        <div class="field"><label for="fModel">Model</label><input class="input" id="fModel" name="model" value="<?= e($f('model')) ?>" placeholder="e.g. FTR tipper, Hilux"></div>
                        <div class="field"><label for="fBudget">Budget, up to (R)</label><input class="input" id="fBudget" name="budget" inputmode="numeric" value="<?= e($f('budget')) ?>" placeholder="e.g. 350000"></div>
                        <div class="field"><label for="fFin">Would you like finance?</label>
                            <select class="select" id="fFin" name="finance">
                                <?php foreach (['no' => 'No, cash', 'maybe' => 'Maybe', 'yes' => 'Yes, in-house finance'] as $key => $label): ?><option value="<?= $key ?>"<?= $f('finance') === $key ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
                        <div class="field field-full"><label for="fNotes">Anything else? <span class="help">(year, mileage, load, body, when you need it)</span></label>
                            <textarea class="textarea" id="fNotes" name="notes" rows="3"><?= e($f('notes')) ?></textarea></div>
                    </div>
                    <button class="btn btn-brand" type="submit"><i class="fa-solid fa-magnifying-glass"></i> <?= $lastFind ? 'Update my request' : 'Help me find it' ?></button>
                </form>
            </div>
        <?php elseif ($tab === 'refer'):
            $refLink = referral_link(referral_code_for($uid));
            $refPeople = referrals_of($uid);
            $refBought = count(array_filter($refPeople, static fn(array $p): bool => $p['bought'] > 0));
            $refText = 'I buy my vehicles on auction at ' . SITE_NAME . ': cars, bakkies, trucks and plant, bid online from anywhere. Register here: ' . $refLink; ?>
            <div class="form-card">
                <h2 class="mb-0">Bring a buyer</h2>
                <p>Know someone looking for a car, bakkie, truck or plant? Send them your link. When they register through it and buy a
                   vehicle from us, you earn a reward. There is no limit: one reward for every buyer you bring.</p>
                <p class="chip"><i class="fa-solid fa-gift"></i> Your reward per buyer: <strong><?= e(referral_reward()) ?></strong></p>
                <div class="field">
                    <label for="refLink">Your link</label>
                    <input class="input" id="refLink" value="<?= e($refLink) ?>" readonly onclick="this.select()">
                </div>
                <div class="share-row mt-1">
                    <a class="share-btn share-whatsapp" target="_blank" rel="noopener" href="https://wa.me/?text=<?= rawurlencode($refText) ?>"><i class="fa-brands fa-whatsapp"></i> Share on WhatsApp</a>
                    <a class="share-btn share-facebook" target="_blank" rel="noopener" href="https://www.facebook.com/sharer/sharer.php?u=<?= rawurlencode($refLink) ?>"><i class="fa-brands fa-facebook-f"></i> Facebook</a>
                    <button class="share-btn" type="button" data-copy="<?= e($refLink) ?>"><i class="fa-solid fa-link"></i> Copy link</button>
                </div>
                <div class="stat-cards mt-2">
                    <div class="stat-card"><div class="num"><?= count($refPeople) ?></div><div class="label">Registered through your link</div></div>
                    <div class="stat-card"><div class="num"><?= $refBought ?></div><div class="label">Bought a vehicle</div></div>
                    <div class="stat-card"><div class="num"><?= count(array_filter($refPeople, static fn(array $p): bool => $p['rewarded_at'] !== null)) ?></div><div class="label">Rewards paid</div></div>
                </div>
                <?php if ($refPeople): ?>
                    <table class="table mt-2">
                        <thead><tr><th>Who</th><th>Registered</th><th>Status</th></tr></thead>
                        <tbody>
                        <?php foreach ($refPeople as $person): ?>
                            <tr><td><?= e($person['name']) ?></td><td><?= e(format_datetime($person['created_at'], 'j M Y')) ?></td>
                                <td><?= $person['rewarded_at'] ? '<span class="status-tag green">reward paid</span>'
                                    : ($person['bought'] > 0 ? '<span class="status-tag yellow">reward on its way</span>' : '<span class="help">registered, not bought yet</span>') ?></td></tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
                <p class="help mt-2 mb-0">The link counts if they register within 30 days of opening it. Our team contacts you when a reward is due.</p>
            </div>
        <?php elseif ($tab === 'banking'): $request = latest_bank_request($uid); $details = $request ? bank_request_details($request) : []; ?>
            <div class="content-grid" style="align-items:start">
                <div class="panel">
                    <div class="panel-head">Our banking details</div>
                    <div class="panel-body stack">
                        <?php if ($request && $request['status'] === 'approved'): ?>
                            <?php if ($details): ?>
                                <ul class="spec-list">
                                    <?php foreach ($details as $label => $value): ?>
                                        <li><span><?= e($label) ?></span><span><strong><?= e($value) ?></strong></span></li>
                                    <?php endforeach; ?>
                                    <li><span>Payment reference</span><span><strong><?= e(payment_reference(trim($user['first_name'] . ' ' . $user['last_name'])) ?: ($user['bidder_number'] ?: ('BID' . $uid))) ?></strong></span></li>
                                </ul>
                                <p class="help mb-0">Released <?= e(format_datetime($request['decided_at'] ?? $request['created_at'])) ?>.
                                   Always use your name and surname as the payment reference so we can match the money to you.</p>
                            <?php else: ?>
                                <p class="mb-0">Your request has been approved, but the details have not been loaded onto the
                                   site yet. Please call <a href="tel:<?= e(COMPANY_PHONE_INTL) ?>"><?= e(COMPANY_PHONE_LINES) ?></a>
                                   and we will give them to you.</p>
                            <?php endif; ?>
                            <?php if (!empty($request['note'])): ?>
                                <p class="mb-0"><strong>From our team:</strong> <?= e($request['note']) ?></p>
                            <?php endif; ?>
                        <?php elseif ($request && $request['status'] === 'pending'): ?>
                            <p class="mb-0"><strong>Your request is with our team.</strong> We check every request before
                               releasing banking details, so nobody can be sent an account by mistake. You will see the
                               details on this page as soon as it is approved.</p>
                            <p class="help mb-0">Requested <?= e(format_datetime($request['created_at'])) ?>.
                               In a hurry? Call <a href="tel:<?= e(COMPANY_PHONE_INTL) ?>"><?= e(COMPANY_PHONE_LINES) ?></a>.</p>
                        <?php else: ?>
                            <?php if ($request && $request['status'] === 'declined'): ?>
                                <p class="mb-0"><strong>Your last request was not approved.</strong>
                                   <?= !empty($request['note']) ? e($request['note']) : 'Please call us so we can sort it out.' ?></p>
                            <?php else: ?>
                                <p class="mb-0">Banking details are released to registered bidders on request, so that they
                                   only ever come from us through this page.</p>
                            <?php endif; ?>
                            <form method="post" class="stack">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="bank_request">
                                <div class="field">
                                    <label for="reason">What is the payment for? (optional)</label>
                                    <input class="input" id="reason" name="reason" maxlength="190" placeholder="e.g. registration deposit, or lot AHG-521">
                                </div>
                                <button class="btn btn-brand" type="submit"><i class="fa-solid fa-building-columns"></i> Request banking details</button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="stack">
                    <div class="panel">
                        <div class="panel-head">Your bidder registration</div>
                        <div class="panel-body">
                            <ul class="spec-list mb-0">
                                <li><span>Bidder number</span><span><strong><?= e($user['bidder_number'] ?: 'Not issued yet') ?></strong></span></li>
                                <li><span>Status</span><span><?= e(bidder_status_label($user['bidder_status'] ?? 'approved')) ?></span></li>
                                <li><span>Registered</span><span><?= e(format_datetime($user['created_at'], 'j F Y')) ?></span></li>
                            </ul>
                        </div>
                    </div>
                    <div class="callout callout-warn">
                        <div class="callout-icon"><i class="fa-solid fa-shield-halved"></i></div>
                        <div>
                            <h3>Watch out for payment fraud</h3>
                            <p>Our banking details never change by email, SMS or WhatsApp. If you receive an account number
                               that differs from the one on this page, do not pay it — call us on
                               <?= e(COMPANY_PHONE_LINES) ?> first.</p>
                        </div>
                    </div>
                </div>
            </div>

        <?php else: ?>
            <div class="form-grid" style="align-items:start">
                <?php if (has_column('users', 'whatsapp_alerts')): ?>
                <form class="panel mb-0" method="post" style="grid-column:1 / -1"><?= csrf_field() ?><input type="hidden" name="action" value="whatsapp_alerts">
                    <div class="panel-body row" style="gap:1rem;justify-content:space-between;align-items:center;flex-wrap:wrap">
                        <div><strong><i class="fa-brands fa-whatsapp" style="color:#25d366"></i> WhatsApp bid updates</strong><br>
                            <span class="help">We WhatsApp you on <?= e((string) $user['phone']) ?> when a vehicle you bid on or watch receives a new bid.</span></div>
                        <?php if (!empty($user['whatsapp_alerts'])): ?>
                            <button class="btn btn-outline btn-sm" type="submit">Switch off</button>
                        <?php else: ?>
                            <button class="btn btn-brand btn-sm" name="on" value="1" type="submit">Switch on</button>
                        <?php endif; ?>
                    </div>
                </form>
                <?php endif; ?>
                <form class="form-card" method="post">
                    <?= csrf_field() ?><input type="hidden" name="action" value="profile">
                    <h2 class="form-section-title">Your details</h2>
                    <div class="form-grid">
                        <div class="field"><label for="first_name">First name</label><input class="input" id="first_name" name="first_name" value="<?= e(old('first_name', $user['first_name'])) ?>" required></div>
                        <div class="field"><label for="last_name">Surname</label><input class="input" id="last_name" name="last_name" value="<?= e(old('last_name', $user['last_name'])) ?>" required></div>
                        <div class="field field-full"><label for="email">Email</label><input class="input" id="email" value="<?= e($user['email']) ?>" disabled><span class="help">Call us to change the email on your bidder account.</span></div>
                        <div class="field<?= isset($errors['phone']) ? ' field-error' : '' ?>"><label for="phone">Cellphone</label><input class="input" id="phone" name="phone" type="tel" value="<?= e(old('phone', (string) $user['phone'])) ?>" required><?php if (isset($errors['phone'])): ?><span class="error-text"><?= e($errors['phone']) ?></span><?php endif; ?></div>
                        <div class="field"><label for="company">Company</label><input class="input" id="company" name="company" value="<?= e(old('company', (string) $user['company'])) ?>"></div>
                    </div>
                    <?php if (isset($errors['name'])): ?><p class="error-text"><?= e($errors['name']) ?></p><?php endif; ?>
                    <button class="btn btn-brand mt-2" type="submit">Save details</button>
                </form>
                <form class="form-card" method="post">
                    <?= csrf_field() ?><input type="hidden" name="action" value="password">
                    <h2 class="form-section-title">Change password</h2>
                    <div class="stack">
                        <div class="field<?= isset($errors['current_password']) ? ' field-error' : '' ?>"><label for="current_password">Current password</label><input class="input" id="current_password" type="password" name="current_password" autocomplete="current-password" required><?php if (isset($errors['current_password'])): ?><span class="error-text"><?= e($errors['current_password']) ?></span><?php endif; ?></div>
                        <div class="field<?= isset($errors['new_password']) ? ' field-error' : '' ?>"><label for="new_password">New password</label><input class="input" id="new_password" type="password" name="new_password" autocomplete="new-password" minlength="8" required><?php if (isset($errors['new_password'])): ?><span class="error-text"><?= e($errors['new_password']) ?></span><?php endif; ?></div>
                        <div class="field"><label for="new_password_confirm">Confirm new password</label><input class="input" id="new_password_confirm" type="password" name="new_password_confirm" autocomplete="new-password" required></div>
                    </div>
                    <button class="btn btn-dark mt-2" type="submit">Update password</button>
                </form>
            </div>
        <?php endif; ?>
    </div>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
