<?php
/**
 * Admin → Vehicles → Quick edit (bulk). Every lot on one screen with its photo: change the
 * opening bid, reserve, Cash Deal price, status, category, location and featured flag
 * straight in the table, then save all the changed rows at once. Rows you did not touch are
 * left alone. For one lot in full detail, the photo opens its edit page.
 */
require_once dirname(__DIR__) . '/config.php';
require_admin();

$pdo = db();
const QE_STATUSES = VEHICLE_STATUS_LABELS;

if (is_post()) {
    require_csrf();
    $rows = $_POST['v'] ?? [];
    $saved = 0;
    $update = $pdo->prepare('UPDATE vehicles SET starting_bid = ?, reserve_price = ?, price = ?, buy_now_enabled = ?, status = ?, category = ?,
        location = ?, featured = ? WHERE id = ?');
    foreach (is_array($rows) ? $rows : [] as $id => $row) {
        if (!is_array($row) || empty($row['changed'])) {
            continue;
        }
        $money = static fn($v): ?float => trim((string) $v) === '' ? null : max(0.0, (float) preg_replace('/[^\d.]/', '', (string) $v));
        $status = isset(QE_STATUSES[$row['status'] ?? '']) ? $row['status'] : null;
        $category = isset(CATEGORIES[$row['category'] ?? '']) ? $row['category'] : null;
        if ($status === null || $category === null) {
            continue;
        }
        $price = $money($row['price'] ?? '');
        $update->execute([
            $money($row['starting_bid'] ?? '') ?? 0, $money($row['reserve_price'] ?? ''), $price, $price ? 1 : 0,
            $status, $category, mb_substr(trim((string) ($row['location'] ?? '')), 0, 120) ?: 'Randfontein, Gauteng',
            !empty($row['featured']) ? 1 : 0, (int) $id,
        ]);
        $saved += $update->rowCount();
    }
    flash('success', $saved ? $saved . ' vehicle' . ($saved === 1 ? '' : 's') . ' saved.' : 'Nothing was changed.');
    redirect(url('admin/quick-edit.php', array_filter(['q' => input('q'), 'view' => input('fview'), 'status' => input('fstatus'), 'category' => input('fcategory'), 'page' => input('page')])));
}

$q = trim(input('q'));
$fStatus = isset(QE_STATUSES[input('status')]) ? input('status') : '';
$fView = isset(VEHICLE_VIEWS[input('view')]) ? input('view') : '';
$fCategory = isset(CATEGORIES[input('category')]) ? input('category') : '';
$where = ['1=1'];
$params = [];
if ($q !== '') {
    $where[] = '(v.make LIKE ? OR v.model LIKE ? OR v.stock_code LIKE ? OR CONCAT(v.year, " ", v.make, " ", v.model) LIKE ?)';
    array_push($params, "%$q%", "%$q%", "%$q%", "%$q%");
}
if ($fView !== '') {
    $where[] = '(' . VEHICLE_VIEWS[$fView][1] . ')';
}
if ($fStatus !== '') {
    $where[] = 'v.status = ?';
    $params[] = $fStatus;
}
if ($fCategory !== '') {
    $where[] = 'v.category = ?';
    $params[] = $fCategory;
}
$whereSql = implode(' AND ', $where);
$count = $pdo->prepare("SELECT COUNT(*) FROM vehicles v WHERE {$whereSql}");
$count->execute($params);
$total = (int) $count->fetchColumn();
$perPage = 40;
$pages = max(1, (int) ceil($total / $perPage));
$page = min(max(1, (int) input('page', '1')), $pages);
$lots = fetch_vehicles($whereSql, $params, "FIELD(v.status, 'active','coming_soon','ended','draft','sold','withdrawn'), v.auction_ends_at IS NULL, v.auction_ends_at, v.id", $perPage, ($page - 1) * $perPage);

$admin_title = 'Quick edit (bulk)';
$admin_nav = 'quickedit';
require APP_ROOT . '/includes/admin-header.php';
?>
<div class="tabs-row mb-1 status-views">
    <a class="btn btn-sm <?= $fView === '' ? 'btn-brand' : 'btn-outline' ?>" href="<?= url('admin/quick-edit.php') ?>"><i class="fa-solid fa-layer-group"></i> Everything</a>
    <?php foreach (VEHICLE_VIEWS as $vk => [$vlabel, $vsql, $vicon]): ?>
        <a class="btn btn-sm <?= $fView === $vk ? 'btn-brand' : 'btn-outline' ?>" href="<?= url('admin/quick-edit.php', ['view' => $vk]) ?>"><i class="fa-solid <?= e($vicon) ?>"></i> <?= e($vlabel) ?> <small>(<?= number_format((int) $pdo->query("SELECT COUNT(*) FROM vehicles v WHERE {$vsql}")->fetchColumn()) ?>)</small></a>
    <?php endforeach; ?>
</div>
<div class="admin-card">
    <form method="get" class="row" style="gap:.6rem;align-items:flex-end">
        <?php if ($fView !== ''): ?><input type="hidden" name="view" value="<?= e($fView) ?>"><?php endif; ?>
        <div class="field" style="flex:1;min-width:200px"><label for="q">Search</label><input class="input" id="q" name="q" value="<?= e($q) ?>" placeholder="Make, model or stock number"></div>
        <div class="field"><label for="fs">Status</label><select class="select" id="fs" name="status"><option value="">All</option><?php foreach (QE_STATUSES as $k => $l): ?><option value="<?= e($k) ?>"<?= $fStatus === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
        <div class="field"><label for="fc">Category</label><select class="select" id="fc" name="category"><option value="">All</option><?php foreach (CATEGORIES as $k => $l): ?><option value="<?= e($k) ?>"<?= $fCategory === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
        <button class="btn btn-brand" type="submit"><i class="fa-solid fa-filter"></i> Show</button>
    </form>
    <p class="help mb-0 mt-1"><?= number_format($total) ?> vehicles. Change any box: the row turns yellow, and <strong>Save changes</strong> saves every yellow row at once. A blank Cash Deal price switches Cash Deal off for that lot.</p>
</div>

<form method="post" id="qe-form">
    <?= csrf_field() ?>
    <input type="hidden" name="q" value="<?= e($q) ?>"><input type="hidden" name="fview" value="<?= e($fView) ?>"><input type="hidden" name="fstatus" value="<?= e($fStatus) ?>"><input type="hidden" name="fcategory" value="<?= e($fCategory) ?>"><input type="hidden" name="page" value="<?= $page ?>">
    <div class="admin-card" style="padding:0;overflow-x:auto">
        <table class="table qe-table">
            <thead><tr><th>Photo</th><th>Vehicle</th><th>Opening bid (R)</th><th>Reserve (R)</th><th>Cash Deal price (R)</th><th>Status</th><th>Category</th><th>Location</th><th>Featured</th></tr></thead>
            <tbody>
            <?php foreach ($lots as $v): $id = (int) $v['id']; $n = "v[{$id}]"; ?>
                <tr data-qe-row>
                    <td><a href="<?= url('admin/vehicle-edit.php', ['id' => $id]) ?>" title="Open the full edit page"><img src="<?= e(media($v['cover'])) ?>" alt="" loading="lazy"></a></td>
                    <td><strong><?= e(vehicle_title($v)) ?></strong><br><span class="help"><?= e((string) ($v['stock_code'] ?? '')) ?><?= (int) $v['bid_count'] ? ' · ' . (int) $v['bid_count'] . ' bids, ' . e(format_rand($v['current_bid'])) : '' ?></span>
                        <input type="hidden" name="<?= $n ?>[changed]" value="" data-qe-changed></td>
                    <td><input class="input" type="number" min="0" step="100" name="<?= $n ?>[starting_bid]" value="<?= (int) $v['starting_bid'] ?>"></td>
                    <td><input class="input" type="number" min="0" step="100" name="<?= $n ?>[reserve_price]" value="<?= $v['reserve_price'] !== null ? (int) $v['reserve_price'] : '' ?>" placeholder="none"></td>
                    <td><input class="input" type="number" min="0" step="100" name="<?= $n ?>[price]" value="<?= $v['price'] !== null && (int) $v['buy_now_enabled'] ? (int) $v['price'] : '' ?>" placeholder="off"></td>
                    <td><select class="select" name="<?= $n ?>[status]"><?php foreach (QE_STATUSES as $k => $l): ?><option value="<?= e($k) ?>"<?= $v['status'] === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></td>
                    <td><select class="select" name="<?= $n ?>[category]"><?php foreach (CATEGORIES as $k => $l): ?><option value="<?= e($k) ?>"<?= $v['category'] === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></td>
                    <td><input class="input" name="<?= $n ?>[location]" value="<?= e((string) $v['location']) ?>" style="width:150px"></td>
                    <td style="text-align:center"><input type="checkbox" name="<?= $n ?>[featured]" value="1"<?= (int) $v['featured'] ? ' checked' : '' ?>></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$lots): ?><tr><td colspan="9" class="help">No vehicles match.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
    <div class="qe-bar">
        <span class="help" data-qe-count>No changes yet.</span>
        <span class="row" style="gap:.5rem">
            <?= pagination_links($page, $pages, array_filter(['q' => $q, 'view' => $fView, 'status' => $fStatus, 'category' => $fCategory])) ?>
            <button class="btn btn-brand" type="submit"><i class="fa-solid fa-floppy-disk"></i> Save changes</button>
        </span>
    </div>
</form>
<script>
(function () {
    var form = document.getElementById('qe-form'), counter = form.querySelector('[data-qe-count]');
    form.addEventListener('input', mark); form.addEventListener('change', mark);
    function mark(e) {
        var row = e.target.closest('[data-qe-row]'); if (!row) return;
        row.classList.add('is-changed'); row.querySelector('[data-qe-changed]').value = '1';
        var n = form.querySelectorAll('tr.is-changed').length;
        counter.textContent = n + ' vehicle' + (n === 1 ? '' : 's') + ' changed. Press Save changes.';
    }
    window.addEventListener('beforeunload', function (e) { if (form.querySelector('tr.is-changed') && !form.dataset.saving) { e.preventDefault(); e.returnValue = ''; } });
    form.addEventListener('submit', function () { form.dataset.saving = '1'; });
})();
</script>
<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
