<?php
/**
 * Admin → Vehicle alerts. What people have asked us to watch for, and the one button
 * that sends the emails.
 *
 * The table at the bottom is the list of everybody waiting. The one above it is the more
 * useful page: what people want by make, next to how many of that make we actually have
 * on the floor. A make with people waiting and nothing in stock is money sitting on the
 * table, and that is worth knowing before the next buying trip.
 */
require_once dirname(__DIR__) . '/config.php';
require_admin();

if (!has_tables('vehicle_alerts')) {
    $admin_title = 'Vehicle alerts';
    $admin_nav = 'alerts';
    require APP_ROOT . '/includes/admin-header.php';
    echo database_update_notice('Vehicle alerts');
    require APP_ROOT . '/includes/admin-footer.php';
    exit;
}

$pdo = db();

if (input('export') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="momentum-vehicle-alerts-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Email', 'Looking for', 'Make', 'Model', 'Type', 'Budget', 'Year from', 'Year to',
        'Asked', 'Last email', 'Still on']);
    foreach ($pdo->query('SELECT * FROM vehicle_alerts ORDER BY id') as $row) {
        fputcsv($out, [
            $row['email'], vehicle_alert_describe($row), $row['make'], $row['model'], $row['category'],
            $row['max_price'], $row['year_min'], $row['year_max'],
            $row['created_at'], $row['last_sent_at'], $row['is_active'] ? 'yes' : 'no',
        ]);
    }
    fclose($out);
    exit;
}

if (is_post()) {
    require_csrf();
    $action = input('action');
    $id = (int) input('id');

    if ($action === 'stop' && $id > 0) {
        $pdo->prepare('UPDATE vehicle_alerts SET is_active = 0 WHERE id = ?')->execute([$id]);
        flash('success', 'That alert is off.');
    } elseif ($action === 'restart' && $id > 0) {
        // The clock starts again today, so putting an alert back on does not post somebody
        // a month of stock they have already seen.
        $pdo->prepare('UPDATE vehicle_alerts SET is_active = 1, last_sent_at = NOW() WHERE id = ?')->execute([$id]);
        flash('success', 'That alert is on again.');
    } elseif ($action === 'delete' && $id > 0) {
        $pdo->prepare('DELETE FROM vehicle_alerts WHERE id = ?')->execute([$id]);
        flash('success', 'Deleted.');
    } elseif ($action === 'add') {
        $result = vehicle_alert_save($_POST);
        flash($result['ok'] ? 'success' : 'error', $result['message']);
    } elseif ($action === 'run') {
        job_queue('alerts_run');
        flash('success', job_queued_message('sending the vehicle alert emails'));
    } elseif ($action === 'pretend') {
        @set_time_limit(120);
        $stats = vehicle_alerts_run(true);
        if ($action === 'pretend') {
            flash('info', sprintf('Nothing was sent. %d of the %d people waiting have something new — %d lots between them.',
                $stats['sent'], $stats['people'], $stats['lots']));
        } else {
            flash($stats['failed'] > 0 ? 'error' : 'success',
                sprintf('%d email(s) sent with %d lot(s) in them. %d had nothing new, %d could not be sent.',
                    $stats['sent'], $stats['lots'], $stats['quiet'], $stats['failed']));
        }
    }
    redirect(url('admin/alerts.php'));
}

$alerts = $pdo->query('SELECT a.*, u.first_name, u.last_name, u.bidder_number
    FROM vehicle_alerts a LEFT JOIN users u ON u.id = a.user_id
    ORDER BY a.is_active DESC, a.id DESC LIMIT 500')->fetchAll();
$demand = vehicle_alert_demand();
$byCategory = vehicle_alert_demand_by_category();
$waiting = vehicle_alert_people();
$active = vehicle_alert_count(true);
$everAsked = vehicle_alert_count(false);
$lastSent = (string) ($pdo->query('SELECT MAX(last_sent_at) FROM vehicle_alerts')->fetchColumn() ?: '');

$admin_title = 'Vehicle alerts';
$admin_nav = 'alerts';
$admin_actions = '<a class="btn btn-outline btn-sm" href="' . url('admin/alerts.php', ['export' => 'csv'])
    . '">Download the list (CSV)</a>';
require APP_ROOT . '/includes/admin-header.php';
?>

<div class="stat-cards">
    <div class="stat-card"><div class="num"><?= number_format($waiting) ?></div><div class="label">People waiting</div></div>
    <div class="stat-card"><div class="num"><?= number_format($active) ?></div><div class="label">Alerts switched on</div></div>
    <div class="stat-card"><div class="num"><?= number_format($everAsked) ?></div><div class="label">Ever asked for</div></div>
    <div class="stat-card">
        <div class="num" style="font-size:1.7rem"><?= $lastSent !== '' ? e(format_datetime($lastSent, 'j M, H:i')) : 'Never' ?></div>
        <div class="label">Last alert email</div>
    </div>
</div>

<div class="admin-card">
    <h2>Send the alerts</h2>
    <p>Everybody whose make, model or budget has turned up since we last wrote to them gets one email, with up to
       <?= ALERT_LOTS_PER_EMAIL ?> lots in it. Nobody is sent the same lot twice, and anyone with nothing new gets
       nothing at all. Run it after new stock has been loaded.</p>
    <?php if (!mail_ready()): ?>
        <p class="help"><strong>Email is switched off.</strong> Nothing will go out until a mailbox is set up under
           <a href="<?= url('admin/email.php') ?>">Admin &rarr; Email</a>. You can still press the first button —
           every message is written to the email log as skipped, so you can see what would have gone.</p>
    <?php endif; ?>
    <form method="post" class="row">
        <?= csrf_field() ?>
        <button class="btn btn-brand" name="action" value="run"
                data-confirm="Send the alert emails now?"><i class="fa-solid fa-paper-plane"></i> Send them now</button>
        <button class="btn btn-outline" name="action" value="pretend"><i class="fa-solid fa-eye"></i> Show me who would get one</button>
    </form>
    <p class="help mt-2 mb-0">To send them automatically, run <code>php scripts/send_alerts.php</code> from a cron job
       once a day, in the morning.</p>
</div>

<div class="admin-card table-wrap">
    <h2>What people are asking for</h2>
    <p>Read this before you buy. The last column is the gap between what people want and what is standing on the
       floor.</p>
    <table class="table">
        <thead><tr><th>Make</th><th class="right">People waiting</th><th class="right">We can sell them</th><th class="right">Sold here before</th><th>What it says</th></tr></thead>
        <tbody>
        <?php foreach ($demand as $row): ?>
            <tr>
                <td><a class="view-all" href="<?= e(make_url((string) $row['make'])) ?>"><?= e(make_label((string) $row['make'])) ?></a></td>
                <td class="right"><strong><?= (int) $row['people'] ?></strong><?= (int) $row['alerts'] > (int) $row['people']
                    ? ' <span class="help">(' . (int) $row['alerts'] . ' alerts)</span>' : '' ?></td>
                <?php $available = (int) ($row['available_lots'] ?? $row['open_lots']); ?>
                <td class="right">
                    <strong><?= $available ?></strong>
                    <?php if ($available > (int) $row['open_lots']): ?>
                        <br><span class="help"><?= (int) $row['open_lots'] ?> on auction</span>
                    <?php endif; ?>
                </td>
                <td class="right"><?= (int) $row['sold_lots'] ?></td>
                <td>
                    <?php if ($available === 0): ?>
                        <span class="status-tag red">nothing in stock</span>
                    <?php elseif ((int) $row['people'] > $available): ?>
                        <span class="status-tag yellow">more buyers than lots</span>
                    <?php else: ?>
                        <span class="status-tag green">covered</span>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$demand): ?>
            <tr><td colspan="5" class="text-muted">Nobody has asked for a particular make yet. The form sits on every
                make page, on the stock search when it comes back empty, and on
                <a href="<?= url('alerts.php') ?>">the alerts page</a>.</td></tr>
        <?php endif; ?>
        </tbody>
    </table>
    <?php if (array_sum($byCategory) > 0): ?>
        <h2 class="mt-3">And by type of vehicle</h2>
        <div class="stat-cards mb-0">
            <?php foreach ($byCategory as $key => $count): ?>
                <div class="stat-card">
                    <div class="num"><?= (int) $count ?></div>
                    <div class="label"><i class="fa-solid <?= category_icon($key) ?>"></i> <?= e(category_label($key)) ?></div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<div class="admin-card table-wrap">
    <h2>Everybody waiting</h2>
    <table class="table">
        <thead><tr><th>Who</th><th>Looking for</th><th class="right">Matches now</th><th>Asked</th><th>Last email</th><th>Status</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($alerts as $row): ?>
            <tr>
                <td>
                    <?= e((string) $row['email']) ?>
                    <?php if (!empty($row['bidder_number'])): ?>
                        <br><span class="help"><?= e(trim($row['first_name'] . ' ' . $row['last_name'])) ?>
                            &middot; <?= e((string) $row['bidder_number']) ?></span>
                    <?php endif; ?>
                </td>
                <td><a class="view-all" href="<?= e(vehicle_alert_url($row)) ?>"><?= e(vehicle_alert_describe($row)) ?></a></td>
                <td class="right"><?= (int) $row['is_active'] === 1 ? vehicle_alert_available_lots($row) : '—' ?></td>
                <td><?= e(format_datetime($row['created_at'], 'j M Y')) ?></td>
                <td><?= $row['last_sent_at'] ? e(format_datetime($row['last_sent_at'], 'j M Y')) : '<span class="help">never</span>' ?></td>
                <td><span class="status-tag <?= (int) $row['is_active'] === 1 ? 'green' : '' ?>"><?= (int) $row['is_active'] === 1 ? 'on' : 'off' ?></span></td>
                <td>
                    <form method="post" class="inline-form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="id" value="<?= (int) $row['id'] ?>">
                        <?php if ((int) $row['is_active'] === 1): ?>
                            <button class="btn btn-outline btn-sm" name="action" value="stop">Stop</button>
                        <?php else: ?>
                            <button class="btn btn-outline btn-sm" name="action" value="restart">Put back</button>
                            <button class="btn btn-outline btn-sm" name="action" value="delete"
                                    data-confirm="Delete this alert for good?">Delete</button>
                        <?php endif; ?>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$alerts): ?>
            <tr><td colspan="7" class="text-muted">Nobody has asked for an alert yet.</td></tr>
        <?php endif; ?>
        </tbody>
    </table>
</div>

<div class="admin-card">
    <h2>Add one for somebody</h2>
    <p class="help">For a customer who phoned in and asked to be told when something comes in. Only with their
       permission — every email carries an unsubscribe link with their name on it.</p>
    <form method="post" class="form-grid">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="add">
        <div class="field"><label for="add-email">Their email</label><input class="input" id="add-email" name="email" type="email" required></div>
        <div class="field"><label for="add-make">Make</label><input class="input" id="add-make" name="make" placeholder="Toyota"></div>
        <div class="field"><label for="add-model">Model</label><input class="input" id="add-model" name="model" placeholder="Hilux"></div>
        <div class="field">
            <label for="add-category">Type</label>
            <select class="select" id="add-category" name="category">
                <option value="">Any type</option>
                <?php foreach (CATEGORIES as $key => $label): ?>
                    <option value="<?= e($key) ?>"><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field"><label for="add-price">Their ceiling (R)</label><input class="input" id="add-price" name="max_price" inputmode="numeric" placeholder="400000"></div>
        <div class="field"><label for="add-year-min">Year from</label><input class="input" id="add-year-min" name="year_min" inputmode="numeric" placeholder="2015"></div>
        <div class="field"><label for="add-year-max">Year to</label><input class="input" id="add-year-max" name="year_max" inputmode="numeric"></div>
        <div class="field"><label for="add-go">&nbsp;</label><button class="btn btn-outline" id="add-go" type="submit">Add the alert</button></div>
    </form>
</div>

<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
