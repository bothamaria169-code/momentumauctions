<?php
/**
 * Admin → Bulk tools → Clear the stock. Deletes every vehicle on the site except the one the
 * office keeps as an example, so new stock can be added fresh through Add stock.
 *
 * Sold vehicles are kept unless the box is ticked: they carry the sold results, invoices and
 * payments. Deleting a vehicle also deletes its photos, bids and watchlist entries; enquiries,
 * invoices and payments stay, without the link to the vehicle.
 */
require_once dirname(__DIR__) . '/config.php';
$me = require_admin();
$pdo = db();

$statusLabels = VEHICLE_STATUS_LABELS;
$all = $pdo->query("SELECT v.id, v.slug, v.year, v.make, v.model, v.status, v.stock_code,
        (SELECT COUNT(*) FROM vehicle_images i WHERE i.vehicle_id = v.id) AS photos
    FROM vehicles v ORDER BY (v.status = 'sold'), v.id DESC")->fetchAll();

// The suggested example: the newest unsold vehicle with the most photos.
$suggest = 0;
$best = -1;
foreach ($all as $v) {
    if ($v['status'] !== 'sold' && (int) $v['photos'] > $best) {
        [$suggest, $best] = [(int) $v['id'], (int) $v['photos']];
    }
}

if (is_post()) {
    require_csrf();
    $keep = (int) input('keep');   // 0 means keep none: delete every vehicle
    $withSold = input('with_sold') === '1';
    if ($keep !== 0 && !in_array($keep, array_map(static fn($v) => (int) $v['id'], $all), true)) {
        flash('error', 'Choose the vehicle to keep, or "Keep none".');
    } elseif (strtoupper(trim(input('confirm'))) !== 'DELETE') {
        flash('error', 'Type DELETE in the box to confirm. Nothing was deleted.');
    } else {
        $ids = array_map(static fn($v) => (int) $v['id'],
            array_filter($all, static fn($v) => (int) $v['id'] !== $keep && ($withSold || $v['status'] !== 'sold')));
        @set_time_limit(300);
        $gone = 0;
        foreach (array_chunk($ids, 200) as $chunk) {
            $gone += vehicle_delete($chunk);
        }
        if ($keep !== 0) {
            // The kept vehicle stays a hidden draft until the office puts it up again.
            $pdo->prepare("UPDATE vehicles SET status = 'draft' WHERE id = ? AND status <> 'sold'")->execute([$keep]);
        }
        flash('success', $gone . ' vehicle(s) deleted.' . ($keep !== 0
            ? ' One vehicle is kept as a draft for reference.'
            : ' Nothing was kept — the stock is empty.'));
        redirect(url('admin/clear-stock.php'));
    }
    redirect(url('admin/clear-stock.php'));
}

$counts = ['unsold' => 0, 'sold' => 0];
foreach ($all as $v) {
    $counts[$v['status'] === 'sold' ? 'sold' : 'unsold']++;
}

$admin_title = 'Clear the stock';
$admin_nav = 'clearstock';
require APP_ROOT . '/includes/admin-header.php';
?>
<div class="admin-card">
    <h2><i class="fa-solid fa-broom"></i> Delete all the stock and keep one for reference</h2>
    <p>There are <strong><?= $counts['unsold'] ?></strong> vehicle(s) not sold and <strong><?= $counts['sold'] ?></strong> sold.
       This deletes them all except the one you choose below — or every last one, if you pick <em>Keep none</em>. Their photos, bids and watchlist entries go with them.
       It cannot be undone, so make a backup in cPanel first if you may want them back.</p>
    <p class="help">The vehicle you keep is set to <strong>Draft (hidden)</strong>, so it stays as an example for the office and is not on the website.
       After this, add new stock under <a href="<?= e(url('admin/stock-assist.php')) ?>">Add stock</a>.
       Don't run <em>Old site data</em> again afterwards, or it brings the old lots back.</p>

    <?php if (!$all): ?>
        <p class="mb-0"><strong>There is no stock on the site.</strong></p>
    <?php else: ?>
    <form method="post" class="form-grid">
        <?= csrf_field() ?>
        <div class="field field-full">
            <label for="keep">Vehicle to keep</label>
            <select class="input" id="keep" name="keep" required>
                <option value="0">Keep none — delete every vehicle</option>
                <?php foreach ($all as $v): ?>
                    <option value="<?= (int) $v['id'] ?>"<?= (int) $v['id'] === $suggest ? ' selected' : '' ?>>
                        <?= e(vehicle_title($v)) ?><?= $v['stock_code'] ? ' · ' . e($v['stock_code']) : '' ?> — <?= e($statusLabels[$v['status']] ?? $v['status']) ?>, <?= (int) $v['photos'] ?> photo(s)
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <label class="check field-full"><input type="checkbox" name="with_sold" value="1"> Delete the <?= $counts['sold'] ?> sold vehicle(s) too
            <span class="help">— leave it unticked to keep the sold results, invoices and payments linked</span></label>
        <div class="field field-full">
            <label for="confirm">Type DELETE to confirm</label>
            <input class="input" id="confirm" name="confirm" autocomplete="off" required>
        </div>
        <div class="field-full">
            <button class="btn btn-brand" type="submit" data-confirm="Delete the stock, keeping only the vehicle chosen above? Their photos, bids and watchlist entries go too, and this cannot be undone."><i class="fa-solid fa-trash"></i> Delete the stock</button>
        </div>
    </form>
    <?php endif; ?>
</div>
<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
