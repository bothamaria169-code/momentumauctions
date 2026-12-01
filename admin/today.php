<?php
/**
 * Admin → Today. The office's to-do list, built live: who to phone, who to invoice, what
 * money came in, what is closing, what needs a yes or no. Every line has its button.
 */
require_once dirname(__DIR__) . '/config.php';
$me = require_admin();
$pdo = db();

if (is_post()) {
    require_csrf();
    $action = input('action');
    if ($action === 'called_max' && max_bids_ready()) {
        $pdo->prepare('UPDATE max_bids SET called_at = NOW() WHERE id = ?')->execute([(int) input('id')]);
    } elseif ($action === 'called') {
        $done = json_decode(setting('today_called', '{}'), true) ?: [];
        $done[mb_substr(input('id'), 0, 60)] = time();
        $done = array_filter($done, static fn($t) => $t > time() - 14 * 86400);   // keep two weeks
        set_setting('today_called', json_encode($done));
    } elseif ($action === 'follow_send' && lot_followers_ready()) {
        // Ticks the person off and hands over to WhatsApp with the message ready.
        $row = $pdo->prepare("SELECT f.id AS follow_id, l.name, l.phone, v.* FROM lot_followers f JOIN buyer_leads l ON l.id = f.lead_id
            JOIN vehicles v ON v.id = f.vehicle_id WHERE f.id = ?");
        $row->execute([(int) input('id')]);
        if ($r = $row->fetch()) {
            $pdo->prepare('UPDATE lot_followers SET notified_at = NOW() WHERE id = ?')->execute([(int) $r['follow_id']]);
            unset($_SESSION['today_badge']);
            header('Location: ' . wa_to((string) $r['phone'], lot_follow_message($r)));
            exit;
        }
    } elseif ($action === 'follow_skip' && lot_followers_ready()) {
        $pdo->prepare('UPDATE lot_followers SET notified_at = NOW() WHERE id = ?')->execute([(int) input('id')]);
    } elseif ($action === 'deposit_request') {
        // A winning bidder who has not paid their registration deposit: the registration invoice
        // with our banking details, through the review screen like every invoice.
        foreach (unpaid_winners() as $w) {
            if ((int) $w['lot']['id'] !== (int) input('id')) {
                continue;
            }
            $lot = $w['lot'];
            $invoiceId = registration_invoice_for($w['user'], in_array((string) $lot['category'], HEAVY_CATEGORIES, true) ? 'heavy' : 'light', (int) $me['id']);
            $pdo->prepare("UPDATE invoices SET notes = ? WHERE id = ? AND status = 'draft' AND (notes IS NULL OR notes = '')")->execute([
                'Your winning bid on the ' . vehicle_title($lot) . (!empty($lot['stock_code']) ? ' (stock ' . $lot['stock_code'] . ')' : '')
                    . ' at ' . format_rand((float) ($lot['sold_price'] ?? $lot['current_bid'])) . ' is approved as soon as this deposit reflects.',
                $invoiceId,
            ]);
            redirect(url('admin/invoice-review.php', ['id' => $invoiceId, 'mode' => 'invoice_bank', 'back' => url('admin/today.php') . '#unpaid-winners']));
        }
        flash('error', 'That winning bid is no longer waiting for a deposit.');
    } elseif ($action === 'reminder_done') {
        reminder_update((string) input('rid'), null);
        flash('success', 'Reminder done.');
    } elseif ($action === 'reminder_move') {
        if ($due = reminder_date(input('when'))) {
            reminder_update((string) input('rid'), $due);
            flash('success', 'Moved to ' . date('l j F', strtotime($due)) . '.');
        }
    } elseif ($action === 'enquiry_done') {
        $pdo->prepare("UPDATE enquiries SET status = 'closed' WHERE id = ? AND status = 'new'")->execute([(int) input('id')]);
    } elseif ($action === 'enquiries_all_done') {
        // Time-wasters and old questions: one click clears them. Finance and Pre-Auction applications are
        // left alone (they have money attached) — tick those one by one. Everything stays in the Inbox under All.
        $n = $pdo->exec("UPDATE enquiries SET status = 'closed' WHERE status = 'new' AND type IN ('contact','sell','bidder')");
        flash('success', $n . ' enquiries marked done. Finance and Pre-Auction applications were left for you to check. Everything is still in the Inbox under All.');
    } elseif ($action === 'winner_paid' || $action === 'winners_all_paid') {
        // The office confirms the winner has paid: their registration counts as paid (so the win is
        // approved and shows on the public winners list) and the lot drops off Today.
        $all = $action === 'winners_all_paid';
        $n = 0;
        foreach (unpaid_winners() as $w) {
            if ($all || (int) $w['lot']['id'] === (int) input('id')) {
                mark_deposit_paid((int) $w['user']['id']);
                $n++;
            }
        }
        foreach (today_winners_to_invoice() as $w) {
            if ($all || (int) $w['id'] === (int) input('id')) {
                today_clear('inv' . (int) $w['id']);
                mark_deposit_paid((int) $w['user_id']);
                $n++;
            }
        }
        flash('success', $all ? 'All winning bids marked paid — Today is clear of them.' : 'Marked paid.');
    }
    unset($_SESSION['today_badge']);
    redirect(url('admin/today.php'));
}

$calls = today_calls();
$unpaidWins = unpaid_winners();
$followers = lot_followers_due();
$unfinished = registrations_unfinished();
$channelPost = channel_post_text();
$winners = today_winners_to_invoice();
$enquiries = today_enquiries();
$desk = desk_todo();   // finance and Pre-Auction applications where the next move is ours
$c = today_counts();
$closing = fetch_vehicles("v.status = 'active' AND v.auction_ends_at > NOW() AND v.auction_ends_at < CURDATE() + INTERVAL 1 DAY", [], 'v.auction_ends_at ASC', 8);
$campaign = null;
if (has_tables('buyer_leads')) {
    $campaign = $pdo->prepare('SELECT COUNT(*) AS total, SUM(last_campaign = ?) AS sent FROM buyer_leads WHERE opted_out_at IS NULL');
    $campaign->execute([campaign_week()]);
    $campaign = $campaign->fetch();
}
$typeLabel = ['contact' => 'Question', 'sell' => 'Wants to sell', 'finance' => 'Finance', 'buy_now' => 'Pre-Auction', 'offer' => 'Pre-Auction', 'bidder' => 'Registration'];
$tiles = array_filter([
    ['Proof of payment to check', $c['payments'], 'fa-receipt', 'admin/payments.php'],
    ['Registrations to invoice', $c['registrations'], 'fa-id-card', 'admin/registrations.php'],
    ['Banking requests', $c['bank'], 'fa-building-columns', 'admin/bank-requests.php'],
    ['Refunds to pay', $c['refunds'], 'fa-rotate-left', 'admin/refunds.php'],
    ['No-bid lots: your OK', $c['autopilot'], 'fa-circle-question', 'admin/auctions.php'],
    ['New stock to approve', $c['stock'], 'fa-user-check', 'admin/price-check.php'],
    ['Leads to follow up', function_exists('lead_followups_due') ? lead_followups_due() : 0, 'fa-bell', 'admin/leads.php?tab=follow&stage=due'],
    ['Vehicles without mileage', function_exists('missing_details_lots') ? count(missing_details_lots(true)) : 0, 'fa-gauge-high', 'admin/missing-details.php'],
    ['Referral rewards due', $c['referrals'], 'fa-gift', 'admin/referrals.php'],
    ['Reviews to approve', $c['reviews'], 'fa-star', 'admin/testimonials.php'],
    ['Buyer\'s Codes & test drives to sort', $c['appointments'], 'fa-key', 'admin/appointments.php'],
    ['WhatsApp bid updates to send', $c['buyermsgs'], 'fa-comment-dots', 'admin/buyer-messages.php'],
], static fn($t) => $t[1] > 0);
$reminders = reminders_due();
$olderEnquiries = (int) $pdo->query("SELECT COUNT(*) FROM enquiries WHERE status = 'new' AND created_at < CURDATE() - INTERVAL 1 DAY")->fetchColumn();
$allClear = !$reminders && !$desk && !$calls && !$winners && !$enquiries && !$tiles && !$followers && !$unfinished && !$unpaidWins;

$admin_title = 'Today';
$admin_nav = 'today';
$admin_actions = '<a class="btn btn-brand" href="' . url('admin/bid-desk.php') . '"><i class="fa-solid fa-gavel"></i> Bid desk</a>';
require APP_ROOT . '/includes/admin-header.php';
?>

<?php if ($allClear): ?>
    <div class="admin-card today-clear"><i class="fa-solid fa-mug-hot"></i><div><strong>All clear.</strong> Nothing is waiting on the office right now.</div></div>
<?php endif; ?>

<?php if ($tiles): ?>
<div class="today-tiles">
    <?php foreach ($tiles as [$label, $n, $icon, $href]): ?>
        <a class="today-tile" href="<?= url($href) ?>"><i class="fa-solid <?= e($icon) ?>"></i><b><?= (int) $n ?></b><span><?= e($label) ?></span></a>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<?php if ($reminders): ?>
<section class="admin-card today-section today-urgent" id="reminders">
    <h2><i class="fa-regular fa-bell"></i> Your reminders (<?= count($reminders) ?>)</h2>
    <ul class="today-list">
        <?php foreach ($reminders as $r): ?>
            <li>
                <div class="today-main"><strong><?= e($r['note']) ?></strong>
                    <span class="help"><?= $r['name'] !== '' ? e($r['name']) . ' · ' : '' ?><?= $r['due'] < date('Y-m-d') ? '<strong>overdue since ' . e(date('D j M', strtotime($r['due']))) . '</strong>' : 'today' ?><?= $r['by'] !== '' ? ' · set by ' . e($r['by']) : '' ?></span></div>
                <div class="today-actions">
                    <?php if ($r['q'] !== ''): ?><a class="btn btn-sm btn-brand" href="<?= e(url('admin/client.php', ['q' => $r['q']])) ?>">Client file</a><?php endif; ?>
                    <form method="post"><?= csrf_field() ?><input type="hidden" name="rid" value="<?= e($r['id']) ?>"><input type="hidden" name="action" value="reminder_move">
                        <select class="select" name="when" onchange="this.form.submit()" style="max-width:9rem;padding:5px 8px;font-size:.85rem"><option value="">Move to…</option><option value="tomorrow">Tomorrow</option><option value="3">In 3 days</option><option value="7">In a week</option><option value="monday">Next Monday</option></select></form>
                    <form method="post"><?= csrf_field() ?><input type="hidden" name="rid" value="<?= e($r['id']) ?>"><button class="btn btn-sm btn-outline" name="action" value="reminder_done"><i class="fa-solid fa-check"></i> Done</button></form>
                </div>
            </li>
        <?php endforeach; ?>
    </ul>
</section>
<?php endif; ?>

<form class="admin-card today-find" method="get" action="<?= url('admin/client.php') ?>">
    <label for="client-q"><i class="fa-solid fa-address-card"></i> <strong>Client file</strong></label>
    <input class="input" id="client-q" name="q" placeholder="Email, cellphone or name — everything about one client on one page" required>
    <button class="btn btn-dark" type="submit">Open</button>
</form>

<?php if ($desk): ?>
<section class="admin-card today-section" id="desk">
    <h2><i class="fa-solid fa-handshake"></i> Finance &amp; Pre-Auction — waiting on us (<?= count($desk) ?>)</h2>
    <ul class="today-list">
        <?php foreach ($desk as $it): ?>
            <li>
                <div class="today-main"><strong><?= e($it['who']) ?></strong><?= $it['vehicle'] !== '' ? ' · ' . e($it['vehicle']) : '' ?>
                    <span class="help"><?= e($it['what']) ?> · since <?= e(format_datetime($it['since'], 'D j M')) ?></span></div>
                <div class="today-actions">
                    <?php if ($it['phone'] !== ''): ?><a class="btn btn-sm btn-dark" href="tel:<?= e($it['phone']) ?>"><i class="fa-solid fa-phone"></i></a><?php endif; ?>
                    <a class="btn btn-sm btn-outline" href="<?= e(client_file_url($it['email'], $it['phone'])) ?>"><i class="fa-solid fa-address-card"></i> Client file</a>
                    <a class="btn btn-sm btn-brand" href="<?= e($it['href']) ?>">Open</a>
                </div>
            </li>
        <?php endforeach; ?>
    </ul>
</section>
<?php endif; ?>

<?php if ($calls): ?>
<section class="admin-card today-section today-urgent">
    <h2><i class="fa-solid fa-phone"></i> Call now — phone bidders who were outbid (<?= count($calls) ?>)</h2>
    <ul class="today-list">
        <?php foreach ($calls as $it): $lot = $it['lot']; $title = vehicle_title($lot);
            $msg = 'Hi ' . explode(' ', $it['name'])[0] . ', this is ' . SITE_NAME . '. You have been outbid on the ' . $title
                . (!empty($lot['lot_number']) ? ' (lot ' . $lot['lot_number'] . ')' : '') . '. The bid is now ' . format_rand((float) $lot['current_bid'])
                . ' and it closes ' . format_datetime($lot['auction_ends_at'], 'D H:i') . '. Would you like us to bid higher for you?'; ?>
            <li>
                <div class="today-main"><strong><?= e($it['name']) ?></strong> · <?= e($title) ?><?= !empty($lot['lot_number']) ? ' · lot ' . (int) $lot['lot_number'] : '' ?>
                    <span class="help"><?= e($it['why']) ?> · closes <?= e(format_datetime($lot['auction_ends_at'], 'D H:i')) ?> (<?= e(time_left_label($lot['auction_ends_at'])) ?>)</span></div>
                <div class="today-actions">
                    <?php if ($it['phone'] !== ''): ?>
                        <a class="btn btn-sm btn-dark" href="tel:<?= e($it['phone']) ?>"><i class="fa-solid fa-phone"></i> <?= e($it['phone']) ?></a>
                        <a class="btn btn-sm btn-whatsapp" href="<?= e(wa_to($it['phone'], $msg)) ?>" target="_blank" rel="noopener"><i class="fa-brands fa-whatsapp"></i></a>
                    <?php endif; ?>
                    <a class="btn btn-sm btn-brand" href="<?= e(url('admin/bid-desk.php', ['q' => $lot['stock_code'] ?: (string) $lot['lot_number'], 'bidder' => $it['user_id']])) ?>"><i class="fa-solid fa-gavel"></i> Bid / raise</a>
                    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="<?= $it['kind'] === 'max' ? 'called_max' : 'called' ?>"><input type="hidden" name="id" value="<?= e((string) $it['id']) ?>">
                        <button class="btn btn-sm btn-outline" type="submit"><i class="fa-solid fa-check"></i> Called</button></form>
                </div>
            </li>
        <?php endforeach; ?>
    </ul>
</section>
<?php endif; ?>

<?php if ($unpaidWins): ?>
<section class="admin-card today-section today-urgent" id="unpaid-winners">
    <h2><i class="fa-solid fa-hourglass-half"></i> Winning bids waiting for a deposit (<?= count($unpaidWins) ?>)</h2>
    <form method="post" class="today-bulk" onsubmit="return confirm('Mark every winning bid on Today as paid?')"><?= csrf_field() ?><input type="hidden" name="action" value="winners_all_paid">
        <button class="btn btn-sm btn-outline" type="submit"><i class="fa-solid fa-check-double"></i> All paid</button></form>
    <p class="help">These bidders have the highest bid but have not paid their registration deposit. Send the registration invoice with our banking details — you review it before it goes — and their bid is approved once it reflects.</p>
    <ul class="today-list">
        <?php foreach ($unpaidWins as $w): $v = $w['lot']; $u = $w['user']; $first = explode(' ', trim((string) $u['first_name']))[0];
            $dep = registration_deposit($v); $bid = (float) ($v['sold_price'] ?? $v['current_bid']);
            $msg = 'Hi ' . $first . ', congratulations from ' . SITE_NAME . ' — yours is the highest bid on the ' . vehicle_title($v) . ' at ' . format_rand($bid)
                . '. To approve your winning bid, please pay your registration deposit of ' . format_rand($dep) . '. We have emailed you the invoice with our banking details.'; ?>
            <li>
                <div class="today-main"><strong><?= e(trim($u['first_name'] . ' ' . $u['last_name'])) ?></strong> · <?= e(vehicle_title($v)) ?>
                    <span class="help"><?= e(format_rand($bid)) ?> · deposit due <?= e(format_rand($dep)) ?> · <?= $v['status'] === 'sold' ? 'sold ' . e(format_datetime((string) ($v['sold_at'] ?? $v['auction_ends_at']), 'j M')) : 'closed, not wrapped up yet' ?>
                        <?= $w['asked'] ? ' · invoice sent ' . e(format_datetime($w['asked'], 'j M H:i')) : '' ?></span></div>
                <div class="today-actions">
                    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="deposit_request"><input type="hidden" name="id" value="<?= (int) $v['id'] ?>">
                        <button class="btn btn-sm btn-brand" type="submit"><i class="fa-solid fa-file-invoice"></i> <?= $w['asked'] ? 'Send invoice again' : 'Send invoice + banking' ?></button></form>
                    <?php if (!empty($u['phone'])): ?><a class="btn btn-sm btn-whatsapp" href="<?= e(wa_to((string) $u['phone'], $msg)) ?>" target="_blank" rel="noopener"><i class="fa-brands fa-whatsapp"></i></a><?php endif; ?>
                    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="winner_paid"><input type="hidden" name="id" value="<?= (int) $v['id'] ?>">
                        <button class="btn btn-sm btn-outline" type="submit"><i class="fa-solid fa-check"></i> Paid</button></form>
                </div>
            </li>
        <?php endforeach; ?>
    </ul>
</section>
<?php endif; ?>

<?php if ($followers): ?>
<section class="admin-card today-section today-urgent">
    <h2><i class="fa-brands fa-whatsapp"></i> WhatsApp before it closes — people following a lot (<?= count($followers) ?>)</h2>
    <p class="help">They asked for updates on the lot page. Open WhatsApp sends the message below, ready to go, and ticks them off.</p>
    <ul class="today-list">
        <?php foreach ($followers as $f): ?>
            <li>
                <div class="today-main"><strong><?= e((string) $f['name']) ?></strong> · <?= e(vehicle_title($f)) ?>
                    <span class="help">+<?= e((string) $f['phone']) ?> · closes <?= e(format_datetime($f['auction_ends_at'], 'D H:i')) ?> · <?= $f['current_bid'] !== null ? e(format_rand((float) $f['current_bid'])) : 'no bids yet' ?></span></div>
                <div class="today-actions">
                    <form method="post" target="_blank" class="today-follow"><?= csrf_field() ?><input type="hidden" name="action" value="follow_send"><input type="hidden" name="id" value="<?= (int) $f['follow_id'] ?>">
                        <button class="btn btn-sm btn-whatsapp" type="submit"><i class="fa-brands fa-whatsapp"></i> Open WhatsApp</button></form>
                    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="follow_skip"><input type="hidden" name="id" value="<?= (int) $f['follow_id'] ?>">
                        <button class="btn btn-sm btn-outline" type="submit" title="Skip">Skip</button></form>
                </div>
            </li>
        <?php endforeach; ?>
    </ul>
    <script>document.querySelectorAll('.today-follow').forEach(f => f.addEventListener('submit', () => setTimeout(() => location.reload(), 1500)));</script>
</section>
<?php endif; ?>

<?php if ($unfinished): ?>
<section class="admin-card today-section">
    <h2><i class="fa-solid fa-user-clock"></i> Started registering but didn't finish (<?= count($unfinished) ?>)</h2>
    <ul class="today-list">
        <?php foreach ($unfinished as $u): $first = explode(' ', trim((string) $u['name']))[0]; ?>
            <li>
                <div class="today-main"><strong><?= e((string) $u['name']) ?></strong>
                    <span class="help">+<?= e((string) $u['phone']) ?><?= $u['email'] ? ' · ' . e((string) $u['email']) : '' ?> · <?= e(format_datetime($u['last_seen_at'], 'D j M H:i')) ?></span></div>
                <div class="today-actions">
                    <a class="btn btn-sm btn-dark" href="tel:+<?= e((string) $u['phone']) ?>"><i class="fa-solid fa-phone"></i></a>
                    <a class="btn btn-sm btn-whatsapp" href="<?= e(wa_to((string) $u['phone'], 'Hi ' . $first . ', this is ' . SITE_NAME . '. We saw you started registering to bid — can we help you finish? It takes 2 minutes: ' . absolute_url('register.php'))) ?>" target="_blank" rel="noopener"><i class="fa-brands fa-whatsapp"></i></a>
                    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="called"><input type="hidden" name="id" value="reg<?= (int) $u['id'] ?>">
                        <button class="btn btn-sm btn-outline" type="submit"><i class="fa-solid fa-check"></i> Done</button></form>
                </div>
            </li>
        <?php endforeach; ?>
    </ul>
</section>
<?php endif; ?>

<?php if ($winners): ?>
<section class="admin-card today-section">
    <h2><i class="fa-solid fa-file-invoice"></i> Winners to invoice (<?= count($winners) ?>)</h2>
    <form method="post" class="today-bulk" onsubmit="return confirm('Mark every winning bid on Today as paid?')"><?= csrf_field() ?><input type="hidden" name="action" value="winners_all_paid">
        <button class="btn btn-sm btn-outline" type="submit"><i class="fa-solid fa-check-double"></i> All paid</button></form>
    <ul class="today-list">
        <?php foreach ($winners as $w): ?>
            <li>
                <div class="today-main"><strong><?= e(trim($w['first_name'] . ' ' . $w['last_name'])) ?></strong> won the <?= e(trim($w['year'] . ' ' . $w['make'] . ' ' . $w['model'])) ?>
                    <span class="help"><?= e(format_rand((float) $w['sold_price'])) ?> · <?= e((string) $w['stock_code']) ?> · <?= e(format_datetime($w['sold_at'], 'D j M')) ?></span>
                    <?php $ws = win_status($w); ?><span class="win-status win-<?= e($ws['key']) ?>"><i class="fa-solid <?= $ws['key'] === 'confirmed' ? 'fa-circle-check' : ($ws['key'] === 'overdue' ? 'fa-phone' : 'fa-hourglass-half') ?>"></i> <?= e($ws['label']) ?></span></div>
                <div class="today-actions">
                    <?php if ($w['phone']): ?><a class="btn btn-sm btn-dark" href="tel:<?= e($w['phone']) ?>"><i class="fa-solid fa-phone"></i></a><?php endif; ?>
                    <?php if ($ws['key'] !== 'confirmed' && $w['phone']): ?><a class="btn btn-sm btn-whatsapp" href="<?= e(wa_to($w['phone'], 'Hi ' . $w['first_name'] . ', congratulations again on winning the ' . trim($w['year'] . ' ' . $w['make'] . ' ' . $w['model']) . '. When you are ready, please confirm here that we should go ahead with your invoice and tell us when you can come through: ' . win_link($w, (int) $w['user_id']))) ?>" target="_blank" rel="noopener" title="Send them their confirmation link"><i class="fa-brands fa-whatsapp"></i></a><?php endif; ?>
                    <a class="btn btn-sm btn-brand" href="<?= e(url('admin/invoices.php', ['kind' => 'purchase', 'lot' => $w['slug'], 'user_id' => $w['user_id']])) ?>#create"><i class="fa-solid fa-file-invoice"></i> Make the invoice</a>
                    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="winner_paid"><input type="hidden" name="id" value="<?= (int) $w['id'] ?>">
                        <button class="btn btn-sm btn-outline" type="submit" title="Already paid — take it off Today"><i class="fa-solid fa-check"></i> Paid</button></form>
                </div>
            </li>
        <?php endforeach; ?>
    </ul>
</section>
<?php endif; ?>

<?php if ($enquiries): ?>
<section class="admin-card today-section">
    <h2><i class="fa-solid fa-envelope"></i> New enquiries today and yesterday (<?= count($enquiries) ?><?= count($enquiries) === 15 ? '+' : '' ?>)</h2>
    <form method="post" class="today-bulk" onsubmit="return confirm('Mark every new question done? Finance and Pre-Auction applications are left alone. Everything stays in the Inbox under All.')"><?= csrf_field() ?><input type="hidden" name="action" value="enquiries_all_done">
        <button class="btn btn-sm btn-outline" type="submit"><i class="fa-solid fa-check-double"></i> All done</button></form>
    <ul class="today-list">
        <?php foreach ($enquiries as $q): $first = explode(' ', trim((string) $q['name']))[0];
            $about = $q['make'] ? trim($q['year'] . ' ' . $q['make'] . ' ' . $q['model']) : ''; ?>
            <li>
                <div class="today-main"><span class="status-tag <?= in_array($q['type'], ['offer', 'buy_now', 'finance'], true) ? 'yellow' : '' ?>"><?= e(str_starts_with((string) $q['subject'], 'Find me a vehicle') ? 'Find a vehicle' : ($typeLabel[$q['type']] ?? $q['type'])) ?></span>
                    <strong><?= e((string) $q['name']) ?></strong><?= $about !== '' ? ' · ' . e($about) : '' ?>
                    <span class="help"><?= e(mb_strimwidth(trim((string) ($q['message'] ?: $q['subject'])), 0, 110, '…')) ?> · <?= e(format_datetime($q['created_at'], 'D H:i')) ?></span></div>
                <div class="today-actions">
                    <?php if ($q['phone']): ?>
                        <a class="btn btn-sm btn-dark" href="tel:<?= e((string) $q['phone']) ?>"><i class="fa-solid fa-phone"></i></a>
                        <a class="btn btn-sm btn-whatsapp" href="<?= e(wa_to((string) $q['phone'], 'Hi ' . $first . ', this is ' . SITE_NAME . ' about your enquiry' . ($about !== '' ? ' on the ' . $about : '') . '.')) ?>" target="_blank" rel="noopener"><i class="fa-brands fa-whatsapp"></i></a>
                    <?php endif; ?>
                    <a class="btn btn-sm btn-brand" href="<?= e(url('admin/enquiries.php', ['id' => $q['id']])) ?>"><?= in_array($q['type'], ['offer', 'buy_now', 'finance', 'bidder'], true) ? '<i class="fa-solid fa-file-invoice"></i> Open &amp; invoice' : 'Open' ?></a>
                    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="enquiry_done"><input type="hidden" name="id" value="<?= (int) $q['id'] ?>">
                        <button class="btn btn-sm btn-outline" type="submit" title="Mark done"><i class="fa-solid fa-check"></i> Done</button></form>
                </div>
            </li>
        <?php endforeach; ?>
    </ul>
</section>
<?php endif; ?>
<?php if ($olderEnquiries > 0): ?>
    <p class="help"><i class="fa-solid fa-inbox"></i> <?= $olderEnquiries ?> older enquir<?= $olderEnquiries === 1 ? 'y is' : 'ies are' ?> not on Today — <a href="<?= url('admin/enquiries.php') ?>">see them in the Inbox</a> (you can clear old ones there in one click).</p>
<?php endif; ?>

<div class="form-grid" style="align-items:start">
    <section class="admin-card today-section">
        <h2><i class="fa-solid fa-hourglass-half"></i> Closing today (<?= (int) $c['closing'] ?>)</h2>
        <?php if ($closing): ?>
            <ul class="today-list compact">
                <?php foreach ($closing as $v): ?>
                    <li><div class="today-main"><strong><?= e(vehicle_title($v)) ?></strong>
                        <span class="help"><?= $v['current_bid'] !== null ? e(format_rand((float) $v['current_bid'])) . ' · ' . (int) $v['bid_count'] . ' bids' : 'No bids yet' ?> · <?= e(format_datetime($v['auction_ends_at'], 'H:i')) ?></span></div></li>
                <?php endforeach; ?>
            </ul>
            <a class="btn btn-outline btn-sm" href="<?= url('admin/bid-desk.php') ?>">Open the Bid desk</a>
        <?php else: ?><p class="help mb-0">Nothing closes today.</p><?php endif; ?>
    </section>
    <?php if ($campaign && (int) $campaign['total'] > 0): ?>
    <section class="admin-card today-section">
        <h2><i class="fa-brands fa-whatsapp"></i> This week's WhatsApp campaign</h2>
        <p><strong><?= (int) $campaign['sent'] ?> of <?= (int) $campaign['total'] ?></strong> potential buyers messaged this week.</p>
        <progress class="campaign-progress" max="<?= (int) $campaign['total'] ?>" value="<?= (int) $campaign['sent'] ?>"></progress>
        <a class="btn btn-outline btn-sm" href="<?= url('admin/leads.php', ['tab' => 'campaign']) ?>">Carry on sending</a>
    </section>
    <?php endif; ?>
</div>

<?php if (date('N') === '1' && function_exists('weekly_results_data') && weekly_results_data()['sold_count'] > 0): ?>
<section class="admin-card today-section" style="border-left:4px solid #f2b705">
    <h2><i class="fa-solid fa-trophy"></i> It's Monday: post last week's results</h2>
    <p class="help mb-0">The results card is ready — <?= weekly_results_data()['sold_count'] ?> sold last week. Post the picture and text everywhere today.
        <a href="<?= url('admin/social-promos.php') ?>#results">Open the results card →</a></p>
</section>
<?php endif; ?>

<?php if ($channelPost !== ''): ?>
<section class="admin-card today-section">
    <h2><i class="fa-brands fa-whatsapp"></i> Today's post for the WhatsApp Channel and status</h2>
    <p class="help">Copy and post it on the Momentum WhatsApp Channel, your WhatsApp status and Facebook groups. It changes through the day as lots close.</p>
    <textarea class="textarea campaign-text" id="channelPost" rows="10" readonly><?= e($channelPost) ?></textarea>
    <button class="btn btn-brand mt-1" type="button" onclick="var t=document.getElementById('channelPost');t.select();(navigator.clipboard?navigator.clipboard.writeText(t.value):Promise.reject()).catch(function(){document.execCommand('copy')});this.textContent='Copied'"><i class="fa-solid fa-copy"></i> Copy</button>
</section>
<?php endif; ?>

<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
