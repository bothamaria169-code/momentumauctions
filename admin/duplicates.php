<?php
/**
 * Admin → Duplicates. The same vehicle listed twice (see includes/vehicle-cleanup.php):
 * exact ones removed in one go (also every night), possible ones checked by hand.
 */
require_once dirname(__DIR__) . '/config.php';
require_admin();

if (is_post()) {
    require_csrf();
    if (input('remove_exact') !== '') {
        $removed = vehicle_remove_duplicates();
        flash($removed ? 'success' : 'info', $removed ? $removed . ' duplicate vehicle(s) removed — the best copy of each was kept.' : 'No exact duplicates to remove.');
    } elseif ((int) input('delete') > 0) {
        vehicle_delete([(int) input('delete')]);
        flash('success', 'Vehicle deleted.');
    }
    redirect(url('admin/duplicates.php'));
}

$groups = vehicle_duplicate_groups();
$exact = array_values(array_filter($groups, static fn($g) => $g['exact']));
$possible = array_values(array_filter($groups, static fn($g) => !$g['exact']));
$ids = array_merge([0], ...array_column($groups, 'ids'));
$lots = [];
foreach (fetch_vehicles('v.id IN (' . implode(',', array_map('intval', $ids)) . ')', [], 'v.id', 1000) as $v) {
    $lots[(int) $v['id']] = $v;
}
$dealerNames = has_tables('dealers') ? db()->query('SELECT id, name FROM dealers')->fetchAll(PDO::FETCH_KEY_PAIR) : [];

$admin_title = 'Duplicates';
$admin_nav = 'duplicates';
require APP_ROOT . '/includes/admin-header.php';

$card = static function (array $v, bool $keep) use ($dealerNames): void { ?>
    <div class="dup-lot<?= $keep ? ' is-keep' : '' ?>">
        <a href="<?= url('admin/vehicle-edit.php', ['id' => $v['id']]) ?>"><img src="<?= e(media($v['cover'])) ?>" alt="" loading="lazy"></a>
        <div class="dup-lot-body">
            <?php if ($keep): ?><span class="status-tag green">Keep</span><?php endif; ?>
            <strong><a href="<?= url('admin/vehicle-edit.php', ['id' => $v['id']]) ?>"><?= e(vehicle_title($v)) ?></a></strong>
            <span class="help"><?= e(trim(($v['stock_code'] ?: 'No stock code') . ' · ' . str_replace('_', ' ', (string) $v['status'])
                . ' · ' . (!empty($v['dealer_id']) ? 'from ' . ($dealerNames[$v['dealer_id']] ?? 'a dealer') : 'own stock'))) ?></span>
            <span class="help"><?= $v['mileage'] ? number_format((int) $v['mileage'], 0, '.', ' ') . ' km · ' : '' ?><?= e(format_rand($v['current_bid'] ?? $v['starting_bid'])) ?>
                · <?= (int) $v['image_count'] ?> photos · <?= (int) $v['bid_count'] ?> bids · added <?= e(format_datetime($v['created_at'], 'j M Y')) ?></span>
            <?php if (!$keep): ?>
                <form method="post"><?= csrf_field() ?>
                    <button class="btn btn-outline btn-sm" type="submit" name="delete" value="<?= (int) $v['id'] ?>" data-confirm="Delete <?= e(vehicle_title($v)) ?> for good?"><i class="fa-solid fa-trash"></i> Delete</button>
                </form>
            <?php endif; ?>
        </div>
    </div>
<?php };
?>

<div class="stat-cards">
    <div class="stat-card"><div class="num"><?= count($exact) ?></div><div class="label">Vehicles listed more than once</div></div>
    <div class="stat-card"><div class="num"><?= count($possible) ?></div><div class="label">Possible duplicates to check</div></div>
</div>

<div class="admin-card">
    <h2>How duplicates are found</h2>
    <p>A vehicle is listed twice when two lots share the same photos, or have the same year, make, model and kilometres.
       Those are removed automatically every night, keeping the best copy (the one with bids, or live, or with the most photos).
       Sold lots are never touched, and new stock from dealer links that is already on the site is not brought in again.</p>
    <?php if ($exact): ?>
        <form method="post"><?= csrf_field() ?>
            <button class="btn btn-brand" type="submit" name="remove_exact" value="1" data-confirm="Remove the extra copies of <?= count($exact) ?> vehicle(s), keeping the best one of each?"><i class="fa-solid fa-broom"></i> Remove duplicates now</button>
        </form>
    <?php else: ?>
        <p class="mb-0"><i class="fa-solid fa-circle-check" style="color:var(--brand)"></i> No vehicle is listed twice.</p>
    <?php endif; ?>
</div>

<?php foreach ([['Listed more than once', $exact], ['Possible duplicates — check these', $possible]] as [$heading, $list]): if (!$list) { continue; } ?>
    <div class="admin-card">
        <h2><?= e($heading) ?></h2>
        <?php foreach ($list as $group): ?>
            <div class="dup-group">
                <p class="help mb-0"><i class="fa-solid fa-clone"></i> <?= e(ucfirst($group['reason'])) ?></p>
                <div class="dup-lots">
                    <?php foreach ($group['ids'] as $i => $id): if (!isset($lots[$id])) { continue; } $card($lots[$id], $i === 0 && $group['exact']); endforeach; ?>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
<?php endforeach; ?>

<?php require APP_ROOT . '/includes/admin-footer.php'; ?>