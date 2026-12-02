<?php
/**
 * Admin → Analytics. How the auction is doing: what is selling, who is bidding and
 * where the money is coming from. Everything is read straight from the database.
 */
require_once dirname(__DIR__) . '/config.php';
require_admin();

$pdo = db();
$days = max(7, min(180, (int) input('days', '30')));
$since = date('Y-m-d 00:00:00', strtotime("-{$days} days"));

$totals = $pdo->query("SELECT
        COUNT(*) AS lots,
        COALESCE(SUM(status = 'active'), 0) AS open_lots,
        COALESCE(SUM(status = 'sold'), 0) AS sold,
        COALESCE(SUM(status = 'ended'), 0) AS unsold,
        COALESCE(SUM(sold_price), 0) AS revenue,
        COALESCE(AVG(CASE WHEN status = 'sold' THEN sold_price END), 0) AS average_sale,
        COALESCE(SUM(bid_count), 0) AS bids,
        COALESCE(SUM(views), 0) AS views
    FROM vehicles")->fetch();

$people = $pdo->query("SELECT
        (SELECT COUNT(*) FROM users WHERE role = 'bidder') AS bidders,
        (SELECT COUNT(DISTINCT user_id) FROM bids) AS active_bidders,
        (SELECT COUNT(*) FROM users WHERE role = 'bidder' AND created_at >= " . $pdo->quote($since) . ") AS new_bidders,
        (SELECT COUNT(*) FROM enquiries WHERE created_at >= " . $pdo->quote($since) . ") AS enquiries")->fetch();

$sellThrough = ((int) $totals['sold'] + (int) $totals['unsold']) > 0
    ? (int) $totals['sold'] / ((int) $totals['sold'] + (int) $totals['unsold']) * 100
    : 0.0;

$bidsPerDay = $pdo->query("SELECT DATE(created_at) AS day, COUNT(*) AS n, COALESCE(MAX(amount), 0) AS top
    FROM bids WHERE created_at >= " . $pdo->quote($since) . "
    GROUP BY DATE(created_at) ORDER BY day")->fetchAll();
$byDay = [];
foreach ($bidsPerDay as $row) {
    $byDay[$row['day']] = (int) $row['n'];
}
$series = [];
for ($i = $days - 1; $i >= 0; $i--) {
    $day = date('Y-m-d', strtotime("-{$i} days"));
    $series[$day] = $byDay[$day] ?? 0;
}
$peak = max(1, max($series));

$byCategory = $pdo->query("SELECT category,
        COUNT(*) AS lots,
        COALESCE(SUM(status = 'sold'), 0) AS sold,
        COALESCE(SUM(sold_price), 0) AS revenue,
        COALESCE(SUM(bid_count), 0) AS bids
    FROM vehicles GROUP BY category ORDER BY lots DESC")->fetchAll();

$topMakes = $pdo->query("SELECT make, COUNT(*) AS lots, COALESCE(SUM(bid_count), 0) AS bids,
        COALESCE(SUM(status = 'sold'), 0) AS sold
    FROM vehicles GROUP BY make ORDER BY lots DESC LIMIT 10")->fetchAll();

$mostWanted = $pdo->query("SELECT slug, year, make, model, stock_code, bid_count, views, current_bid, starting_bid, status
    FROM vehicles WHERE bid_count > 0 ORDER BY bid_count DESC, views DESC LIMIT 10")->fetchAll();

$recentSales = $pdo->query("SELECT slug, year, make, model, sold_price, sold_at
    FROM vehicles WHERE status = 'sold' ORDER BY sold_at DESC LIMIT 10")->fetchAll();

$topBidders = $pdo->query("SELECT u.first_name, u.last_name, u.bidder_number, u.bid_mode,
        COUNT(b.id) AS bids, COALESCE(MAX(b.amount), 0) AS highest
    FROM bids b JOIN users u ON u.id = b.user_id
    GROUP BY u.id ORDER BY bids DESC LIMIT 10")->fetchAll();

$emails = has_tables('email_log')
    ? $pdo->query("SELECT status, COUNT(*) n FROM email_log WHERE created_at >= " . $pdo->quote($since) . " GROUP BY status")->fetchAll(PDO::FETCH_KEY_PAIR)
    : [];

$admin_title = 'Reports';
$admin_nav = 'analytics';
require APP_ROOT . '/includes/admin-header.php';
?>

<form class="admin-card toolbar" method="get">
    <div class="field" style="min-width:220px">
        <label for="days">Period</label>
        <select class="select" id="days" name="days" onchange="this.form.submit()">
            <?php foreach ([7 => 'Last 7 days', 30 => 'Last 30 days', 90 => 'Last 90 days', 180 => 'Last 6 months'] as $value => $label): ?>
                <option value="<?= $value ?>"<?= $days === $value ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <span class="help" style="margin-left:auto">Figures below the chart cover the whole catalogue.</span>
</form>

<div class="stat-cards">
    <div class="stat-card"><div class="num"><?= number_format((int) $totals['lots']) ?></div><div class="label">Lots in total</div></div>
    <div class="stat-card"><div class="num"><?= number_format((int) $totals['open_lots']) ?></div><div class="label">Open for bids</div></div>
    <div class="stat-card"><div class="num"><?= number_format((int) $totals['sold']) ?></div><div class="label">Sold</div></div>
    <div class="stat-card"><div class="num"><?= number_format($sellThrough, 1) ?>%</div><div class="label">Sell-through</div></div>
    <div class="stat-card"><div class="num"><?= e(format_rand((float) $totals['revenue'])) ?></div><div class="label">Hammer total</div></div>
    <div class="stat-card"><div class="num"><?= e(format_rand((float) $totals['average_sale'])) ?></div><div class="label">Average sale</div></div>
    <div class="stat-card"><div class="num"><?= number_format((int) $totals['bids']) ?></div><div class="label">Bids placed</div></div>
    <div class="stat-card"><div class="num"><?= number_format((int) $people['active_bidders']) ?></div><div class="label">Bidders who have bid</div></div>
</div>

<div class="admin-card">
    <h2>Bidding over the last <?= $days ?> days</h2>
    <?php if (array_sum($series) === 0): ?>
        <p class="text-muted mb-0">No bids in this period.</p>
    <?php else: ?>
        <div class="chart-bars" role="img" aria-label="Bids per day">
            <?php foreach ($series as $day => $count): ?>
                <div class="chart-bar" title="<?= e(date('j M Y', strtotime($day))) ?>: <?= $count ?> bid<?= $count === 1 ? '' : 's' ?>">
                    <span style="height:<?= max(2, (int) round($count / $peak * 100)) ?>%"></span>
                </div>
            <?php endforeach; ?>
        </div>
        <div class="row" style="justify-content:space-between">
            <span class="help"><?= e(date('j M', strtotime(array_key_first($series)))) ?></span>
            <span class="help">Busiest day: <?= $peak ?> bids</span>
            <span class="help"><?= e(date('j M', strtotime(array_key_last($series)))) ?></span>
        </div>
    <?php endif; ?>
    <p class="help mt-1 mb-0">
        New bidders in this period: <strong><?= number_format((int) $people['new_bidders']) ?></strong> &middot;
        enquiries: <strong><?= number_format((int) $people['enquiries']) ?></strong>
        <?php if ($emails): ?>
            &middot; emails sent: <strong><?= (int) ($emails['sent'] ?? 0) ?></strong>
            <?php if (!empty($emails['failed'])): ?>(<?= (int) $emails['failed'] ?> failed)<?php endif; ?>
        <?php endif; ?>
    </p>
</div>

<div class="form-grid" style="align-items:start">
    <div class="admin-card table-wrap">
        <h2>By category</h2>
        <table class="table">
            <thead><tr><th>Category</th><th>Lots</th><th>Sold</th><th>Bids</th><th>Hammer total</th></tr></thead>
            <tbody>
            <?php foreach ($byCategory as $row): ?>
                <tr>
                    <td><strong><?= e(CATEGORIES[$row['category']] ?? $row['category']) ?></strong></td>
                    <td><?= number_format((int) $row['lots']) ?></td>
                    <td><?= number_format((int) $row['sold']) ?></td>
                    <td><?= number_format((int) $row['bids']) ?></td>
                    <td><?= e(format_rand((float) $row['revenue'])) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <div class="admin-card table-wrap">
        <h2>Most stocked makes</h2>
        <table class="table">
            <thead><tr><th>Make</th><th>Lots</th><th>Sold</th><th>Bids</th></tr></thead>
            <tbody>
            <?php foreach ($topMakes as $row): ?>
                <tr>
                    <td><strong><?= e(nice_label($row['make'])) ?></strong></td>
                    <td><?= number_format((int) $row['lots']) ?></td>
                    <td><?= number_format((int) $row['sold']) ?></td>
                    <td><?= number_format((int) $row['bids']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="form-grid" style="align-items:start">
    <div class="admin-card table-wrap">
        <h2>Lots with the most interest</h2>
        <table class="table">
            <thead><tr><th>Lot</th><th>Bids</th><th>Views</th><th>Current</th></tr></thead>
            <tbody>
            <?php foreach ($mostWanted as $row): ?>
                <tr>
                    <td><a href="<?= url('vehicle.php', ['slug' => $row['slug']]) ?>" target="_blank"><?= e(trim($row['year'] . ' ' . $row['make'] . ' ' . $row['model'])) ?></a><br><span class="help"><?= e((string) $row['stock_code']) ?> · <?= e($row['status']) ?></span></td>
                    <td><?= (int) $row['bid_count'] ?></td>
                    <td><?= number_format((int) $row['views']) ?></td>
                    <td><?= e(format_rand($row['current_bid'] ?? $row['starting_bid'])) ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$mostWanted): ?><tr><td colspan="4" class="text-muted">No bids yet.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>

    <div class="admin-card table-wrap">
        <h2>Busiest bidders</h2>
        <table class="table">
            <thead><tr><th>Bidder</th><th>Bids</th><th>Highest</th></tr></thead>
            <tbody>
            <?php foreach ($topBidders as $row): ?>
                <tr>
                    <td><?= e($row['first_name'] . ' ' . $row['last_name']) ?><br><span class="help"><?= e((string) $row['bidder_number']) ?><?= ($row['bid_mode'] ?? 'self') === 'assisted' ? ' · we bid for them' : '' ?></span></td>
                    <td><?= (int) $row['bids'] ?></td>
                    <td><?= e(format_rand((float) $row['highest'])) ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$topBidders): ?><tr><td colspan="3" class="text-muted">Nobody has bid yet.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="admin-card table-wrap">
    <h2>Recent sales</h2>
    <table class="table">
        <thead><tr><th>Lot</th><th>Sold for</th><th>When</th></tr></thead>
        <tbody>
        <?php foreach ($recentSales as $row): ?>
            <tr>
                <td><a href="<?= url('vehicle.php', ['slug' => $row['slug']]) ?>" target="_blank"><?= e(trim($row['year'] . ' ' . $row['make'] . ' ' . $row['model'])) ?></a></td>
                <td><strong><?= e(format_rand((float) $row['sold_price'])) ?></strong></td>
                <td><?= e(format_datetime($row['sold_at'])) ?></td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$recentSales): ?><tr><td colspan="3" class="text-muted">Nothing sold yet.</td></tr><?php endif; ?>
        </tbody>
    </table>
</div>

<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
