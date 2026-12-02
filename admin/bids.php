<?php
require_once dirname(__DIR__) . '/config.php';
require_admin();

$pdo = db();

if (is_post() && input('action') === 'place') {
    require_csrf();
    $lot = find_vehicle(trim(input('lot')));
    if (!$lot) {
        $find = $pdo->prepare('SELECT * FROM vehicles WHERE stock_code = ? LIMIT 1');
        $find->execute([trim(input('lot'))]);
        $lot = $find->fetch() ?: null;
    }
    $bidderId = (int) input('bidder_id');
    if (!$lot) {
        flash('error', 'Could not find that lot — use its web address slug or its stock code.');
    } elseif ($bidderId <= 0) {
        flash('error', 'Choose who the bid is for.');
    } else {
        $state = live_state($lot);
        $amount = (float) preg_replace('/[^\d.]/', '', input('amount')) ?: (float) ($state['next_bid'] ?? 0);
        $channel = isset(BID_CHANNELS[input('channel')]) ? input('channel') : 'phone';
        $result = place_bid((int) $lot['id'], $bidderId, $amount, $channel, user_id());
        flash(!empty($result['ok']) ? 'success' : 'error', !empty($result['ok'])
            ? 'Bid of ' . format_rand($result['amount']) . ' placed on ' . vehicle_title($lot) . ' on the bidder\'s behalf.'
            : 'Bid refused: ' . ($result['error'] ?? 'unknown reason'));
    }
    redirect(url('admin/bids.php'));
}

if (is_post()) {
    require_csrf();
    $stmt = $pdo->prepare('SELECT vehicle_id FROM bids WHERE id = ?');
    $stmt->execute([(int) input('delete_bid')]);
    $vehicleId = (int) $stmt->fetchColumn();
    if ($vehicleId > 0) {
        $pdo->beginTransaction();
        $pdo->prepare('DELETE FROM bids WHERE id = ?')->execute([(int) input('delete_bid')]);
        // Recalculate the lot from the bids that remain.
        $top = $pdo->prepare('SELECT user_id, amount FROM bids WHERE vehicle_id = ? ORDER BY amount DESC, id ASC LIMIT 1');
        $top->execute([$vehicleId]);
        $best = $top->fetch();
        $count = $pdo->prepare('SELECT COUNT(*) FROM bids WHERE vehicle_id = ?');
        $count->execute([$vehicleId]);
        $pdo->prepare('UPDATE vehicles SET current_bid = ?, high_bidder_id = ?, bid_count = ? WHERE id = ?')
            ->execute([$best['amount'] ?? null, $best['user_id'] ?? null, (int) $count->fetchColumn(), $vehicleId]);
        $pdo->commit();
        flash('success', 'Bid removed and the lot recalculated.');
    }
    redirect(url('admin/bids.php', ['q' => input('q')]));
}

$assistedColumn = has_column('users', 'bid_mode') ? 'bid_mode' : "'self' AS bid_mode";
$bidders = $pdo->query("SELECT id, first_name, last_name, bidder_number, {$assistedColumn} FROM users
    WHERE role = 'bidder' AND status = 'active' ORDER BY bidder_number LIMIT 500")->fetchAll();
$openLots = $pdo->query("SELECT slug, stock_code, year, make, model, current_bid, starting_bid
    FROM vehicles WHERE status = 'active' ORDER BY auction_ends_at LIMIT 60")->fetchAll();

$q = input('q');
$where = '1=1';
$params = [];
if ($q !== '') {
    $like = '%' . addcslashes($q, '%_\\') . '%';
    $where = "(u.bidder_number LIKE ? OR CONCAT_WS(' ', u.first_name, u.last_name) LIKE ? OR u.email LIKE ? OR CONCAT_WS(' ', v.year, v.make, v.model) LIKE ? OR v.stock_code LIKE ?)";
    $params = array_fill(0, 5, $like);
}
$count = $pdo->prepare("SELECT COUNT(*) FROM bids b JOIN users u ON u.id = b.user_id JOIN vehicles v ON v.id = b.vehicle_id WHERE {$where}");
$count->execute($params);
$total = (int) $count->fetchColumn();
$perPage = 50;
$pages = max(1, (int) ceil($total / $perPage));
$page = min(max(1, (int) input('page', '1')), $pages);
$offset = ($page - 1) * $perPage;

$staffJoin = has_column('bids', 'placed_by')
    ? ', s.first_name AS staff_first, s.last_name AS staff_last'
    : ", NULL AS staff_first, NULL AS staff_last, 'online' AS channel";
$staffTable = has_column('bids', 'placed_by') ? ' LEFT JOIN users s ON s.id = b.placed_by' : '';
$stmt = $pdo->prepare("SELECT b.*, u.bidder_number, u.first_name, u.last_name, u.email, u.phone,
        v.slug, v.year, v.make, v.model, v.lot_number, v.stock_code, v.status, v.current_bid, v.high_bidder_id
        {$staffJoin}
    FROM bids b JOIN users u ON u.id = b.user_id JOIN vehicles v ON v.id = b.vehicle_id{$staffTable}
    WHERE {$where} ORDER BY b.id DESC LIMIT {$perPage} OFFSET {$offset}");
$stmt->execute($params);
$bids = $stmt->fetchAll();

$admin_title = 'Bids';
$admin_nav = 'bids';
require APP_ROOT . '/includes/admin-header.php';
?>

<form class="admin-card" method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="place">
    <h2>Place a bid for a bidder</h2>
    <p><a class="btn btn-brand" href="<?= url('admin/bid-desk.php') ?>"><i class="fa-solid fa-gavel"></i> Faster: the Bid desk</a></p>
    <p>For bids taken over the phone or on the floor. It goes through exactly like a bid placed on the website, so the
       asking bid, the anti-sniping extension and the outbid email all work — and it is recorded against your name.
       For a customer you bid for regularly, <a href="<?= url('admin/assisted-bidders.php') ?>">Bidders we bid for</a>
       keeps their details to hand.</p>
    <div class="form-grid">
        <div class="field">
            <label for="lot">Lot</label>
            <select class="select" id="lot" name="lot">
                <?php foreach ($openLots as $row): ?>
                    <option value="<?= e($row['slug']) ?>"><?= e(trim($row['year'] . ' ' . $row['make'] . ' ' . $row['model'])) ?> — <?= e((string) $row['stock_code']) ?> — now <?= e(format_rand($row['current_bid'] ?? $row['starting_bid'])) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field">
            <label for="bidder_id">Bidder</label>
            <select class="select" id="bidder_id" name="bidder_id">
                <option value="">Choose a bidder</option>
                <?php foreach ($bidders as $row): ?>
                    <option value="<?= (int) $row['id'] ?>"><?= e($row['bidder_number'] . ' — ' . $row['first_name'] . ' ' . $row['last_name']) ?><?= ($row['bid_mode'] ?? '') === 'assisted' ? ' — we bid for them' : '' ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field">
            <label for="channel">How the bid reached us</label>
            <select class="select" id="channel" name="channel">
                <?php foreach (BID_CHANNELS as $key => $label): ?>
                    <?php if ($key !== 'online'): ?><option value="<?= e($key) ?>"><?= e($label) ?></option><?php endif; ?>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field">
            <label for="amount">Amount (blank = the asking bid)</label>
            <input class="input" id="amount" name="amount" inputmode="decimal">
        </div>
    </div>
    <button class="btn btn-brand mt-2" type="submit"><i class="fa-solid fa-gavel"></i> Place the bid</button>
</form>

<form class="admin-card toolbar" method="get">
    <div class="field" style="min-width:320px"><label for="q">Search bidder or vehicle</label><input class="input" id="q" name="q" value="<?= e($q) ?>" placeholder="Bidder number, name, email, vehicle or stock code"></div>
    <button class="btn btn-dark" type="submit">Search</button>
    <span class="help" style="margin-left:auto"><?= $total ?> bid<?= $total === 1 ? '' : 's' ?></span>
</form>

<form method="post" class="admin-card table-wrap">
    <?= csrf_field() ?><input type="hidden" name="q" value="<?= e($q) ?>">
    <table class="table">
        <thead><tr><th>Time</th><th>Bidder</th><th>Contact</th><th>Vehicle</th><th>Amount</th><th>How</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($bids as $bid): $isTop = (int) $bid['high_bidder_id'] === (int) $bid['user_id'] && (float) $bid['current_bid'] === (float) $bid['amount']; ?>
            <tr>
                <td><?= e(format_datetime($bid['created_at'], 'j M Y H:i:s')) ?></td>
                <td><strong><?= e($bid['bidder_number']) ?></strong><br><?= e($bid['first_name'] . ' ' . $bid['last_name']) ?></td>
                <td><a href="mailto:<?= e($bid['email']) ?>"><?= e($bid['email']) ?></a><br><a href="tel:<?= e($bid['phone']) ?>"><?= e($bid['phone']) ?></a></td>
                <td><a href="<?= e(vehicle_url($bid)) ?>" target="_blank"><?= e(vehicle_title($bid)) ?></a><br><span class="help">Lot <?= (int) $bid['lot_number'] ?> · <?= e($bid['stock_code']) ?></span></td>
                <td><strong><?= e(format_rand($bid['amount'])) ?></strong><?= $isTop ? ' <span class="status-tag green">Highest</span>' : '' ?></td>
                <td class="help">
                    <?= e(BID_CHANNELS[$bid['channel'] ?? 'online'] ?? 'Online') ?>
                    <?php if (!empty($bid['staff_first'])): ?>
                        <br>by <?= e($bid['staff_first'] . ' ' . $bid['staff_last']) ?>
                    <?php elseif (!empty($bid['ip_address'])): ?>
                        <br><?= e($bid['ip_address']) ?>
                    <?php endif; ?>
                </td>
                <td><button class="btn btn-outline btn-sm" name="delete_bid" value="<?= (int) $bid['id'] ?>" data-confirm="Remove this bid? The lot's highest bid will be recalculated." aria-label="Remove bid"><i class="fa-solid fa-trash"></i></button></td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$bids): ?><tr><td colspan="7" class="text-muted">No bids found.</td></tr><?php endif; ?>
        </tbody>
    </table>
    <?= pagination_links($page, $pages, ['q' => $q]) ?>
</form>

<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
