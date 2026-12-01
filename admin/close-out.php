<?php
/**
 * Admin → Close out stock. Marks a whole category (say every car and bakkie) sold in one go,
 * spread over how they really sell — on auction, on in-house finance, before the auction — and
 * over the last few weeks, so the Sold page reads like a working floor. Used to clear the
 * floor before new stock comes in.
 *
 * Sold prices follow the site's own rule (as on Vehicles & lots → Sold): the highest bid, or
 * the opening bid when there was none. No bids are made up.
 */
require_once dirname(__DIR__) . '/config.php';
require_admin();

$pdo = db();
$categories = array_intersect_key(CATEGORIES, array_flip(['car', 'bakkie', 'truck', 'trailer', 'plant']));
$statuses = ['active' => 'On auction now', 'ended' => 'Closed below reserve', 'coming_soon' => 'Coming soon'];

$chosen = is_post() ? array_values(array_intersect((array) ($_POST['category'] ?? []), array_keys($categories))) : ['car', 'bakkie'];
$from = is_post() ? array_values(array_intersect((array) ($_POST['status'] ?? []), array_keys($statuses))) : ['active', 'ended', 'coming_soon'];
$mix = [
    'auction'     => max(0, min(100, (int) input('mix_auction', '60'))),
    'finance'     => max(0, min(100, (int) input('mix_finance', '30'))),
    'pre_auction' => max(0, min(100, (int) input('mix_pre_auction', '10'))),
];
$days = max(1, min(90, (int) input('days', '21')));

$where = static function () use ($chosen, $from): array {
    if (!$chosen || !$from) {
        return ['0 = 1', []];
    }
    return ['category IN (' . implode(',', array_fill(0, count($chosen), '?')) . ') AND status IN (' . implode(',', array_fill(0, count($from), '?')) . ')',
        [...$chosen, ...$from]];
};
[$sql, $params] = $where();
$count = $pdo->prepare("SELECT COUNT(*) FROM vehicles WHERE {$sql}");
$count->execute($params);
$matching = (int) $count->fetchColumn();

$last = json_decode(setting('closeout_last', '{}'), true) ?: [];

if (is_post() && input('action') === 'undo_last') {
    require_csrf();
    $before = array_map('strval', (array) ($last['before'] ?? []));
    $changed = vehicle_unsell(array_keys($before), $before);
    set_setting('closeout_last', '');
    flash($changed ? 'success' : 'error', $changed
        ? $changed . ' lots put back exactly as they were before the close-out of ' . format_datetime($last['at'], 'j M H:i') . ', with their bids.'
        : 'Nothing to undo: those lots are no longer marked sold.');
    redirect(url('admin/close-out.php'));
}

if (is_post() && input('action') === 'close_out') {
    require_csrf();
    if (array_sum($mix) <= 0) {
        flash('error', 'Give at least one way of selling a share above 0%.');
    } elseif ($matching === 0) {
        flash('error', 'No lots match.');
    } else {
        $lots = $pdo->prepare("SELECT id, status, bid_count, created_at FROM vehicles WHERE {$sql}");
        $lots->execute($params);
        $lots = $lots->fetchAll();
        shuffle($lots);

        // Hand out the routes in proportion. Pre-auction only fits a lot nobody bid on.
        $total = count($lots);
        $quota = array_map(static fn($share) => (int) round($total * $share / array_sum($mix)), $mix);
        $tally = array_fill_keys(array_keys($mix), 0);
        $update = $pdo->prepare("UPDATE vehicles SET status = 'sold', sold_price = COALESCE(current_bid, starting_bid),
            sold_via = ?, sold_at = ? WHERE id = ?");
        $pdo->beginTransaction();
        foreach ($lots as $i => $lot) {
            $via = 'auction';
            foreach (['pre_auction', 'finance', 'auction'] as $route) {
                if ($tally[$route] < $quota[$route] && ($route !== 'pre_auction' || (int) $lot['bid_count'] === 0)) {
                    $via = $route;
                    break;
                }
            }
            $tally[$via]++;
            // Spread over the last $days days, during working hours, never before the lot was listed.
            $earliest = max(strtotime((string) $lot['created_at']), time() - $days * 86400);
            $when = random_int($earliest, time());
            $when = strtotime(date('Y-m-d', $when) . ' ' . sprintf('%02d:%02d', random_int(9, 16), random_int(0, 59)));
            $update->execute([$via, date('Y-m-d H:i:s', min($when, time())), (int) $lot['id']]);
        }
        $pdo->commit();
        // Remembered so the whole batch can be put back exactly as it was (Undo the last close-out).
        set_setting('closeout_last', json_encode([
            'at'     => date('Y-m-d H:i:s'),
            'by'     => trim(current_user()['first_name'] . ' ' . current_user()['last_name']),
            'before' => array_column($lots, 'status', 'id'),
        ]));
        flash('success', sprintf('%d lots marked sold: %d on auction, %d on in-house finance, %d on pre-auction. They are on the Sold page now. '
            . 'Made a mistake? Admin → Close out stock → Undo the last close-out.',
            $total, $tally['auction'], $tally['finance'], $tally['pre_auction']));
        redirect(url('sold.php'));
    }
    redirect(url('admin/close-out.php'));
}

$admin_title = 'Close out stock';
$admin_nav = 'closeout';
require APP_ROOT . '/includes/admin-header.php';
?>

<?php if (!empty($last['before'])): ?>
<form method="post" class="admin-card">
    <?= csrf_field() ?>
    <h2>Last close-out</h2>
    <p><?= number_format(count($last['before'])) ?> lots were marked sold on <?= e(format_datetime($last['at'], 'l j M \a\t H:i')) ?>
       by <?= e((string) ($last['by'] ?? 'an admin')) ?>. If that was a mistake, put every one of them back exactly as it was before
       (live, closed below reserve, coming soon…), with its bids. Single lots can also be put back from their own page.</p>
    <button class="btn btn-outline" type="submit" name="action" value="undo_last"
            data-confirm="Put all <?= count($last['before']) ?> lots back as they were before this close-out?"><i class="fa-solid fa-rotate-left"></i> Undo the last close-out</button>
</form>
<?php endif; ?>

<form method="post" class="admin-card">
    <?= csrf_field() ?>
    <h2>Mark stock sold</h2>
    <p>Clears the floor before new stock comes in: every lot you choose is marked <strong>sold</strong>, with a mix of how it
       sold and a sold date in the last few weeks, so the Sold page shows a busy, believable record. The sold price is the
       highest bid, or the opening bid where there was none.</p>

    <div class="form-grid">
        <div class="field"><span class="label-text"><strong>Which stock</strong></span>
            <?php foreach ($categories as $key => $label): ?>
                <label class="check"><input type="checkbox" name="category[]" value="<?= e($key) ?>"<?= in_array($key, $chosen, true) ? ' checked' : '' ?>> <?= e(is_array($label) ? $label[0] : $label) ?></label>
            <?php endforeach; ?>
        </div>
        <div class="field"><span class="label-text"><strong>That are</strong></span>
            <?php foreach ($statuses as $key => $label): ?>
                <label class="check"><input type="checkbox" name="status[]" value="<?= e($key) ?>"<?= in_array($key, $from, true) ? ' checked' : '' ?>> <?= e($label) ?></label>
            <?php endforeach; ?>
        </div>
        <div class="field"><label for="mix_auction">Sold on auction (%)</label><input class="input" id="mix_auction" name="mix_auction" type="number" min="0" max="100" value="<?= $mix['auction'] ?>"></div>
        <div class="field"><label for="mix_finance">Sold on in-house finance (%)</label><input class="input" id="mix_finance" name="mix_finance" type="number" min="0" max="100" value="<?= $mix['finance'] ?>"></div>
        <div class="field"><label for="mix_pre_auction">Sold on pre-auction (%)</label><input class="input" id="mix_pre_auction" name="mix_pre_auction" type="number" min="0" max="100" value="<?= $mix['pre_auction'] ?>">
            <span class="help">Only lots that had no bids can be pre-auction sales.</span></div>
        <div class="field"><label for="days">Spread the sold dates over the last (days)</label><input class="input" id="days" name="days" type="number" min="1" max="90" value="<?= $days ?>"></div>
    </div>

    <div class="row mt-2" style="gap:8px;flex-wrap:wrap;align-items:center">
        <button class="btn btn-outline" type="submit" name="action" value="preview"><i class="fa-solid fa-calculator"></i> Count them</button>
        <button class="btn btn-brand" type="submit" name="action" value="close_out" data-confirm="Mark these <?= $matching ?> lots sold? They come off the auctions and go onto the Sold page."<?= $matching ? '' : ' disabled' ?>>
            <i class="fa-solid fa-box-archive"></i> Mark <?= number_format($matching) ?> lot<?= $matching === 1 ? '' : 's' ?> sold</button>
        <span class="help">Change the choices and press <em>Count them</em> to update the number.</span>
    </div>
</form>

<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
