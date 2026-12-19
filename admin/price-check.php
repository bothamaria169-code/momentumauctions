<?php
/**
 * Admin → Price check. New stock waits here as a draft until its prices are checked: what it
 * is worth, and an opening bid 50–60% below that. See includes/price-check.php.
 */
require_once dirname(__DIR__) . '/config.php';
require_admin();

if (!price_check_ready()) {
    $admin_title = 'Price check';
    $admin_nav = 'pricecheck';
    require APP_ROOT . '/includes/admin-header.php';
    echo database_update_notice('Price check');
    require APP_ROOT . '/includes/admin-footer.php';
    exit;
}

$pdo = db();
$money = static fn($v): ?float => ($v = preg_replace('/[^\d.]/', '', (string) $v)) === '' ? null : (float) $v;

if (is_post()) {
    require_csrf();
    $rows = (array) ($_POST['lot'] ?? []);
    $only = (int) input('approve');            // one row's button, or 0 for "approve all"
    $ticked = input('approve_ticked') !== '';  // only the rows with their box ticked
    // Photos already on another vehicle: delete them from one lot, or from every lot shown.
    if (input('delete_repeats') !== '') {
        $lotIds = input('delete_repeats') === 'all'
            ? array_map('intval', array_keys($rows))
            : [(int) input('delete_repeats')];
        $gone = 0;
        foreach (photo_repeats($lotIds) as $vehicleId => $photos) {
            $gone += photo_delete((int) $vehicleId, array_keys($photos));
        }
        flash($gone ? 'success' : 'info', $gone ? $gone . ' repeated photo(s) deleted. The other photos stay — approve the lot when you are happy.' : 'No repeated photos to delete.');
        redirect(url('admin/price-check.php', ['from' => input('from'), 'group' => input('group')]));
    }
    if (input('delete') !== '' || input('delete_ticked') !== '') {
        $ids = input('delete') !== '' ? [(int) input('delete')]
            : array_keys(array_filter($rows, static fn($row) => !empty($row['tick'])));
        $gone = vehicle_delete(array_map('intval', $ids));
        flash($gone ? 'success' : 'error', $gone ? $gone . ' vehicle(s) deleted — they will not come back from a dealer sync.' : 'Tick the lots to delete first.');
        redirect(url('admin/price-check.php', ['from' => input('from'), 'group' => input('group')]));
    }
    $publish = in_array(input('publish'), ['auto', 'coming_soon', 'draft'], true) ? input('publish') : 'auto';
    $done = $skipped = 0;
    $problems = [];
    foreach ($rows as $id => $row) {
        $id = (int) $id;
        if (($only && $id !== $only) || ($ticked && empty($row['tick']))) {
            continue;
        }
        $opening = $money($row['opening'] ?? '');
        if (!$opening) {
            $skipped++;   // no opening bid yet: left for later
            continue;
        }
        price_check_approve($id, $opening, $money($row['reserve'] ?? ''), $publish);
        $done++;
    }
    if ($done) {
        flash('success', $done === 1 ? 'One lot approved and put up.' : $done . ' lots approved and put up.');
    }
    if ($skipped) {
        flash('error', $skipped . ' without an opening bid were left for later — enter their opening bid and approve them.');
    }
    if ($ticked && !$done && !$skipped) {
        flash('error', 'Tick the lots to approve first.');
    }
    redirect(url('admin/price-check.php', ['from' => input('from'), 'group' => input('group')]));
}

// Which new stock: all of it, only what came in from dealer links, or the rest.
$from = in_array(input('from'), ['dealers', 'other'], true) ? input('from') : '';
$fromSql = match ($from) { 'dealers' => ' AND v.dealer_id IS NOT NULL', 'other' => ' AND v.dealer_id IS NULL', default => '' };
$typeGroup = isset(CATEGORY_GROUPS[input('group')]) ? input('group') : '';
$fromSql .= $typeGroup !== '' ? ' AND ' . category_group_sql($typeGroup) : '';
$lots = fetch_vehicles("v.price_checked_at IS NULL AND v.status IN ('draft','coming_soon','active')" . $fromSql, [], 'COALESCE(v.source_created_at, v.created_at) DESC, v.id DESC', 300);
$fromCounts = $pdo->query("SELECT SUM(dealer_id IS NOT NULL) AS dealers, SUM(dealer_id IS NULL) AS other FROM vehicles
    WHERE price_checked_at IS NULL AND status IN ('draft','coming_soon','active')")->fetch();
$dealerNames = $pdo->query('SELECT id, name FROM dealers')->fetchAll(PDO::FETCH_KEY_PAIR);
$checked = (int) $pdo->query('SELECT COUNT(*) FROM vehicles WHERE price_checked_at >= NOW() - INTERVAL 7 DAY')->fetchColumn();

$admin_title = 'Approve new stock';
$admin_nav = 'pricecheck';
require APP_ROOT . '/includes/admin-header.php';
?>

<div class="stat-cards">
    <div class="stat-card"><div class="num"><?= count($lots) ?></div><div class="label">Waiting approval — hidden from the public</div></div>
    <div class="stat-card"><div class="num"><?= $checked ?></div><div class="label">Approved in the last 7 days</div></div>
</div>

<details class="admin-card">
    <summary><strong>How it works</strong> <span class="help">— swipe or use the arrows to see every photo, tick the lots, then Approve ticked</span></summary>
    <p class="mb-0 mt-1">New stock — from dealer links, a spreadsheet or added by hand — waits here and <strong>only admins can see it</strong> until it is approved.
       Each lot's <strong>opening bid</strong> is filled in with the price it came with (a dealer's price, as it is) — confirm it or
       change it, add a reserve if you want one, then tick the lots and press <strong>Approve ticked</strong>, or approve everything shown at once.
       A lot goes live straight away if it has a closing time, or shows as <em>coming soon</em> until it is scheduled.</p>
</details>

<div class="tabs-row mb-1">
    <?php foreach (['' => ['All', (int) $fromCounts['dealers'] + (int) $fromCounts['other']], 'dealers' => ['From dealer links', (int) $fromCounts['dealers']], 'other' => ['Other new stock', (int) $fromCounts['other']]] as $key => [$label, $n]): ?>
        <a class="btn btn-sm <?= $from === $key ? 'btn-dark' : 'btn-outline' ?>" href="<?= url('admin/price-check.php', ['from' => $key ?: null, 'group' => $typeGroup ?: null]) ?>"><?= e($label) ?> <small>(<?= $n ?>)</small></a>
    <?php endforeach; ?>
</div>
<div class="tabs-row mb-1">
    <a class="btn btn-sm <?= $typeGroup === '' ? 'btn-dark' : 'btn-outline' ?>" href="<?= url('admin/price-check.php', ['from' => $from ?: null]) ?>"><i class="fa-solid fa-layer-group"></i> All types</a>
    <?php foreach (CATEGORY_GROUPS as $groupKey => [$groupName, , $groupIcon]): ?>
        <a class="btn btn-sm <?= $typeGroup === $groupKey ? 'btn-dark' : 'btn-outline' ?>" href="<?= url('admin/price-check.php', ['from' => $from ?: null, 'group' => $groupKey]) ?>"><i class="fa-solid <?= e($groupIcon) ?>"></i> <?= e($groupName) ?></a>
    <?php endforeach; ?>
</div>

<?php if (!$lots): ?>
    <div class="admin-card"><p class="mb-0"><i class="fa-solid fa-circle-check" style="color:var(--brand)"></i> Nothing waiting — every lot on the site has had its prices checked.</p></div>
<?php else: ?>
<form method="post" class="admin-card table-wrap" data-approve-form>
    <?= csrf_field() ?>
    <input type="hidden" name="from" value="<?= e($from) ?>">
    <input type="hidden" name="group" value="<?= e($typeGroup) ?>">
    <div class="approve-bar">
        <h2 class="mb-0"><?= count($lots) ?> lot<?= count($lots) === 1 ? '' : 's' ?> waiting</h2>
        <label class="check"><input type="checkbox" data-tick-all> Tick all</label>
        <div class="field" style="margin:0"><label for="publish" class="help">Put up as</label>
            <select class="select" id="publish" name="publish">
                <option value="auto">Live if it has a closing time, else coming soon</option>
                <option value="coming_soon">Coming soon</option>
                <option value="draft">Keep hidden (prices saved only)</option>
            </select></div>
        <button class="btn btn-brand" type="submit" name="approve_ticked" value="1"><i class="fa-solid fa-check"></i> Approve ticked <span data-tick-count></span></button>
        <button class="btn btn-outline" type="submit" name="approve" value="0" data-confirm="Approve every lot shown below with the prices shown?"><i class="fa-solid fa-check-double"></i> Approve all shown</button>
        <button class="btn btn-outline" type="submit" name="delete_ticked" value="1" data-confirm="Delete the ticked vehicles for good?"><i class="fa-solid fa-trash"></i> Delete ticked</button>
    </div>
    <?php
    // Photos already on another vehicle: work out the fingerprints these lots still need (a few
    // seconds at most; the rest of the site's photos are done by a background job), then mark them.
    $lotIds = array_map(static fn($v) => (int) $v['id'], $lots);
    photo_fp_fill(120, 12.0, $lotIds);
    $repeats = photo_repeats($lotIds);
    $fpLeft = photo_fp_waiting();
    if ($fpLeft > 0) {
        job_queue('photo_fingerprints', [], 'Check photos for repeats');
    }
    $repeatCount = array_sum(array_map('count', $repeats));
    ?>
    <?php if ($repeatCount || $fpLeft): ?>
        <div class="approve-repeats-bar">
            <?php if ($repeatCount): ?>
                <span><i class="fa-solid fa-images"></i> <strong><?= $repeatCount ?> repeated photo<?= $repeatCount === 1 ? '' : 's' ?></strong> (already on another vehicle, or twice on the same lot), on <?= count($repeats) ?> lot<?= count($repeats) === 1 ? '' : 's' ?> — marked in red below.</span>
                <button class="btn btn-outline btn-sm" type="submit" name="delete_repeats" value="all" data-confirm="Delete the <?= $repeatCount ?> repeated photo(s) from the lots shown? Their other photos stay."><i class="fa-solid fa-trash"></i> Delete all <?= $repeatCount ?> repeated photos</button>
            <?php endif; ?>
            <?php if ($fpLeft): ?>
                <span class="help"><i class="fa-solid fa-hourglass-half"></i> Still checking <?= number_format($fpLeft) ?> older photo<?= $fpLeft === 1 ? '' : 's' ?> on the site for repeats — more marks may appear when you reload.</span>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <?php
    // Every photo of each lot (up to 30), to scroll through before approving.
    $photoSql = db()->query('SELECT id, vehicle_id, COALESCE(thumb_path, path) AS src, path FROM vehicle_images WHERE vehicle_id IN ('
        . implode(',', array_map(static fn($v) => (int) $v['id'], $lots)) . ') ORDER BY vehicle_id, sort_order, id');
    $lotPhotos = [];
    foreach ($photoSql as $row) {
        if (count($lotPhotos[(int) $row['vehicle_id']] ?? []) < 30) {
            $lotPhotos[(int) $row['vehicle_id']][] = ['id' => (int) $row['id'], 'src' => (string) $row['src'], 'full' => (string) $row['path']];
        }
    }
    ?>
    <div class="approve-grid">
        <?php foreach ($lots as $v):
            $opening = price_check_opening($v);
            $name = 'lot[' . (int) $v['id'] . ']';
            $photos = $lotPhotos[(int) $v['id']] ?? [];
            $lotRepeats = $repeats[(int) $v['id']] ?? [];
            // Already on the site, or already sold? (VIN, stock code, or same year/make/model with the km within 500)
            $dupes = vehicle_find_matches(['make' => $v['make'], 'model' => $v['model'], 'year' => $v['year'], 'mileage' => $v['mileage'],
                'vin' => $v['vin'] ?? '', 'stock_code' => $v['stock_code'] ?? ''], (int) $v['id']);
            $sureDupe = array_values(array_filter($dupes, static fn($m) => $m['sure'])); ?>
            <article class="approve-card">
                <div class="approve-photo">
                    <?php if ($photos): ?>
                        <div class="approve-strip" data-strip>
                            <?php foreach ($photos as $i => $photo): ?>
                                <?php $on = $lotRepeats[$photo['id']] ?? null; ?>
                                <a href="<?= e(media($photo['full'])) ?>" target="_blank" rel="noopener" title="<?= $on ? ($on['self'] ? 'This photo is on this lot already' : 'Already on ' . e($on['title'])) : 'Open full size' ?>" data-photo-id="<?= $photo['id'] ?>"<?= $on ? ' class="is-repeat"' : '' ?>><img src="<?= e(media($photo['src'])) ?>" alt="<?= e(vehicle_title($v)) ?> — photo <?= $i + 1 ?>" loading="lazy" data-photo-id="<?= $photo['id'] ?>"><?php if ($on): ?><span class="repeat-badge"><i class="fa-solid fa-clone"></i> <?= $on['self'] ? 'Same photo twice' : 'Already on another vehicle' ?></span><?php endif; ?></a>
                            <?php endforeach; ?>
                        </div>
                        <button type="button" class="photo-edit-btn" data-photo-edit-strip><i class="fa-solid fa-pen"></i> Edit photo</button>
                        <?php if (count($photos) > 1): ?>
                            <button type="button" class="approve-nav prev" data-strip-go="-1" aria-label="Previous photo"><i class="fa-solid fa-chevron-left"></i></button>
                            <button type="button" class="approve-nav next" data-strip-go="1" aria-label="Next photo"><i class="fa-solid fa-chevron-right"></i></button>
                        <?php endif; ?>
                        <span class="approve-count"><i class="fa-solid fa-camera"></i> <span data-strip-at>1</span> / <?= count($photos) ?></span>
                    <?php else: ?>
                        <span class="approve-nophoto"><i class="fa-solid fa-image"></i> No photos</span>
                    <?php endif; ?>
                    <label class="approve-tick"><input type="checkbox" name="<?= $name ?>[tick]" value="1" data-tick> <span>Tick</span></label>
                </div>
                <div class="approve-body">
                    <strong class="approve-title"><a href="<?= e(vehicle_url($v)) ?>" target="_blank" rel="noopener"><?= e(vehicle_title($v)) ?></a></strong>
                    <span class="help"><?= e(trim(($v['stock_code'] ?: '') . ' · ' . (!empty($v['dealer_id']) ? 'From ' . ($dealerNames[$v['dealer_id']] ?? 'a dealer link') : ($v['partner'] ? 'Partner stock' : 'Own stock'))
                        . ((int) $v['mileage'] > 0 ? ' · ' . number_format((int) $v['mileage'], 0, '.', ' ') . ' km' : ''), ' ·')) ?></span>
                    <span class="help">Added <?= e(format_datetime($v['created_at'], 'j M H:i')) ?><?= $v['auction_ends_at'] ? ' · closes ' . e(format_datetime($v['auction_ends_at'], 'j M H:i')) : ' · not scheduled' ?></span>
                    <div class="approve-prices">
                        <label>Opening bid (R)<input class="input" name="<?= $name ?>[opening]" inputmode="decimal" value="<?= $opening > 0 ? e((string) (int) $opening) : '' ?>" placeholder="enter it"></label>
                        <label>Reserve (R)<input class="input" name="<?= $name ?>[reserve]" inputmode="decimal" value="<?= $v['reserve_price'] !== null ? e((string) (int) $v['reserve_price']) : '' ?>" placeholder="none"></label>
                    </div>
                    <?php if ($opening <= 0): ?><span class="help" style="color:var(--live)">No price came with this one — enter the opening bid.</span><?php endif; ?>
                    <?php if ($lotRepeats):
                        $numbers = [];
                        foreach ($photos as $i => $photo) {
                            if (isset($lotRepeats[$photo['id']])) {
                                $numbers[] = $i + 1;
                            }
                        }
                        $others = [];
                        $twice = 0;
                        foreach ($lotRepeats as $on) {
                            if ($on['self']) {
                                $twice++;
                            } else {
                                $others[$on['vehicle_id']] = $on;
                            }
                        } ?>
                        <div class="approve-dupe sure approve-repeats"><i class="fa-solid fa-images"></i>
                            <strong><?= count($lotRepeats) ?> of <?= count($photos) ?> photos <?= count($lotRepeats) === 1 ? 'is a repeat' : 'are repeats' ?></strong>
                            <?= $numbers ? '(photo ' . implode(', ', $numbers) . ')' : '' ?>:
                            <?php if ($others): ?>already on
                                <?php foreach (array_slice(array_values($others), 0, 3) as $k => $on): ?><?= $k ? ', ' : '' ?><a href="<?= e($on['edit']) ?>" target="_blank" rel="noopener"><?= e($on['title']) ?></a> (<?= e(['sold' => 'SOLD', 'active' => 'on auction', 'coming_soon' => 'coming soon', 'draft' => 'draft', 'ended' => 'closed', 'withdrawn' => 'withdrawn'][$on['status']] ?? $on['status']) ?>)<?php endforeach; ?><?= count($others) > 3 ? ' and ' . (count($others) - 3) . ' more' : '' ?><?= $twice ? '; ' : '.' ?>
                            <?php endif; ?>
                            <?= $twice ? $twice . ' ' . ($twice === 1 ? 'is a second copy' : 'are extra copies') . ' of a photo on this lot.' : '' ?>
                            <button class="btn btn-outline btn-sm mt-1" type="submit" name="delete_repeats" value="<?= (int) $v['id'] ?>" <?php $keep = count($photos) - count($lotRepeats); ?>data-confirm="Delete the <?= count($lotRepeats) ?> repeated photo(s) from <?= e(vehicle_title($v)) ?>?<?= $keep ? ' The other ' . $keep . ' stay.' : ' It will have no photos left — add its own before approving.' ?>"><i class="fa-solid fa-trash"></i> <?= $keep ? 'Delete these ' . count($lotRepeats) . ', keep the other ' . $keep : 'Delete all ' . count($lotRepeats) . ' (no photos of its own)' ?></button>
                        </div>
                    <?php endif; ?>
                    <?php if ($dupes): ?>
                        <div class="approve-dupe<?= $sureDupe ? ' sure' : '' ?>"><i class="fa-solid fa-clone"></i>
                            <?= $sureDupe ? '<strong>Duplicate?</strong> This looks like a vehicle we already have:' : 'Similar to:' ?>
                            <?php foreach (array_slice($sureDupe ?: $dupes, 0, 2) as $m): ?>
                                <a href="<?= e($m['edit']) ?>" target="_blank" rel="noopener"><?= e($m['title']) ?></a> (<?= e(['sold' => 'SOLD', 'active' => 'on auction', 'coming_soon' => 'coming soon', 'draft' => 'draft', 'ended' => 'closed', 'withdrawn' => 'withdrawn'][$m['status']] ?? $m['status']) ?> · <?= e($m['reason']) ?>)
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                    <div class="approve-actions">
                        <button class="btn btn-brand btn-sm" type="submit" name="approve" value="<?= (int) $v['id'] ?>"<?= $sureDupe ? ' data-confirm="This looks like ' . e($sureDupe[0]['title']) . ' (' . e($sureDupe[0]['status']) . '). Put it up anyway — it is a different vehicle?"' : '' ?>><i class="fa-solid fa-check"></i> Put up</button>
                        <a class="btn btn-outline btn-sm" href="<?= url('admin/vehicle-edit.php', ['id' => $v['id']]) ?>"><i class="fa-solid fa-pen"></i> Edit</a>
                        <button class="btn btn-outline btn-sm" type="submit" name="delete" value="<?= (int) $v['id'] ?>" data-confirm="Delete <?= e(vehicle_title($v)) ?> for good?"><i class="fa-solid fa-trash"></i></button>
                    </div>
                </div>
            </article>
        <?php endforeach; ?>
    </div>
    <div class="approve-float" data-approve-float hidden>
        <strong><span data-tick-count-float>0</span> ticked</strong>
        <button class="btn btn-brand" type="submit" name="approve_ticked" value="1"><i class="fa-solid fa-check"></i> Approve ticked</button>
        <button class="btn btn-outline" type="submit" name="delete_ticked" value="1" data-confirm="Delete the ticked vehicles for good?"><i class="fa-solid fa-trash"></i></button>
    </div>
</form>
<script>
(function () {
    var form = document.querySelector('[data-approve-form]');
    if (!form) { return; }
    var all = form.querySelector('[data-tick-all]'), count = form.querySelector('[data-tick-count]');
    var boxes = function () { return Array.prototype.slice.call(form.querySelectorAll('[data-tick]')); };
    var floatBar = form.querySelector('[data-approve-float]'), floatCount = form.querySelector('[data-tick-count-float]');
    var update = function () {
        var n = boxes().filter(function (b) { return b.checked; }).length;
        count.textContent = n ? '(' + n + ')' : '';
        all.checked = n > 0 && n === boxes().length;
        floatBar.hidden = n === 0;
        floatCount.textContent = n;
        boxes().forEach(function (b) { b.closest('.approve-card').classList.toggle('is-ticked', b.checked); });
    };
    all.addEventListener('change', function () { boxes().forEach(function (b) { b.checked = all.checked; }); update(); });
    form.addEventListener('change', function (e) { if (e.target.matches('[data-tick]')) { update(); } });
})();
</script>
<?php endif; ?>

<style>
.approve-repeats-bar { display: flex; flex-wrap: wrap; gap: .5rem 1rem; align-items: center; margin: .5rem 0 1rem; padding: .7rem .9rem; border-radius: 10px; background: #fdecec; border: 1px solid #f3b4b4; }
.approve-strip a.is-repeat { position: relative; outline: 4px solid #d92d20; outline-offset: -4px; }
.approve-strip a.is-repeat img { opacity: .55; }
.repeat-badge { position: absolute; left: 8px; bottom: 8px; padding: .25rem .55rem; border-radius: 999px; background: #d92d20; color: #fff; font-size: .78rem; font-weight: 600; }
.approve-repeats .btn { display: inline-flex; }
</style>
<script src="<?= asset('js/photo-editor.js') ?>" data-endpoint="<?= url('admin/photo-edit.php') ?>" data-token="<?= e(csrf_token()) ?>"></script>
<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
