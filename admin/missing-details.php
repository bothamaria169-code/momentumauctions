<?php
/**
 * Admin → Stock → Missing details. Every lot on sale (open, coming up, or closed unsold) that lacks
 * something only the office can supply — mileage first, then year, colour, and fuel / gearbox / body type
 * when the model name does not give them away. Fill them in right here, one lot or the whole page at once.
 * "Not known" (e.g. a broken odometer) takes a lot off the list without inventing a number.
 */
require_once dirname(__DIR__) . '/config.php';
require_admin();

if (is_post()) {
    require_csrf();
    $saved = 0;
    $errors = [];
    $unknown = missing_mileage_unknown();
    $noDekra = missing_dekra_none();
    $only = (int) input('only');   // one row's Save button
    foreach ((array) ($_POST['v'] ?? []) as $id => $fields) {
        $id = (int) $id;
        if ($only > 0 && $id !== $only) {
            continue;
        }
        $lot = find_vehicle(null, $id);
        if (!$lot || !is_array($fields)) {
            continue;
        }
        $set = [];
        $params = [];
        if (isset($fields['mileage']) && trim((string) $fields['mileage']) !== '') {
            $km = (int) preg_replace('~\D~', '', (string) $fields['mileage']);
            if ($km <= 0 || $km > 3000000) {
                $errors[] = vehicle_title($lot) . ': check the mileage.';
            } else {
                $set[] = 'mileage = ?';
                $params[] = $km;
            }
        }
        if (!empty($fields['mileage_unknown'])) {
            $unknown[$id] = date('Y-m-d');
        }
        if (isset($fields['year']) && trim((string) $fields['year']) !== '') {
            $year = (int) $fields['year'];
            if ($year < 1950 || $year > (int) date('Y') + 1) {
                $errors[] = vehicle_title($lot) . ': check the year.';
            } else {
                $set[] = 'year = ?';
                $params[] = $year;
            }
        }
        $dekra = trim((string) ($fields['dekra'] ?? ''));
        if ($dekra === 'none') {
            $noDekra[$id] = date('Y-m-d');
        } elseif ($dekra !== '' && in_array($dekra, array_map(static fn($t) => 'DEKRA ' . $t[0], REPORT_TIERS), true)) {
            $set[] = 'dekra_grade = ?';
            $params[] = $dekra;
        }
        foreach (['colour' => 40, 'fuel_type' => 30, 'transmission' => 30, 'body_type' => 40] as $col => $max) {
            if (isset($fields[$col]) && trim((string) $fields[$col]) !== '') {
                $set[] = $col . ' = ?';
                $params[] = mb_substr(nice_label(trim((string) $fields[$col])), 0, $max);
            }
        }
        if ($set) {
            $params[] = $id;
            db()->prepare('UPDATE vehicles SET ' . implode(', ', $set) . ' WHERE id = ?')->execute($params);
            $saved++;
        }
    }
    set_setting('mileage_unknown', json_encode($unknown));
    set_setting('dekra_none', json_encode($noDekra));
    flash($errors ? 'error' : 'success', ($saved ? $saved . ' lot' . ($saved === 1 ? '' : 's') . ' updated. ' : 'Nothing new to save. ') . implode(' ', $errors));
    redirect(url('admin/missing-details.php', ['show' => input('show')]) . ($only ? '#lot-' . $only : ''));
}

$show = in_array(input('show'), ['all', 'dekra'], true) ? input('show') : 'mileage';
$rows = missing_details_lots($show);
$admin_title = 'Missing details';
$admin_nav = 'missing';
require APP_ROOT . '/includes/admin-header.php';
$fuels = ['Petrol', 'Diesel', 'Hybrid', 'Electric', 'LPG'];
$boxes = ['Manual', 'Automatic'];
?>
<div class="admin-card">
    <div class="row" style="gap:.5rem;flex-wrap:wrap;align-items:center">
        <a class="btn btn-sm <?= $show === 'mileage' ? 'btn-brand' : 'btn-outline' ?>" href="<?= url('admin/missing-details.php') ?>">No mileage (<?= count(missing_details_lots(true)) ?>)</a>
        <a class="btn btn-sm <?= $show === 'dekra' ? 'btn-brand' : 'btn-outline' ?>" href="<?= url('admin/missing-details.php', ['show' => 'dekra']) ?>">No DEKRA grade (<?= count(missing_details_lots('dekra')) ?>)</a>
        <a class="btn btn-sm <?= $show === 'all' ? 'btn-brand' : 'btn-outline' ?>" href="<?= url('admin/missing-details.php', ['show' => 'all']) ?>">Anything missing (<?= count(missing_details_lots(false)) ?>)</a>
    </div>
    <p class="help mt-1 mb-0">Lots on sale that are missing what only you can supply. Buyers skip listings without mileage — read it off the dashboard photo, the report or the papers.
        Fill in what you have and press Save (or Save all at the bottom). Can't read it? Tick <strong>Not known</strong> and it leaves this list. Each tab shows only the boxes that are still empty; for DEKRA, pick Platinum, Gold or Green from the report, or <strong>No DEKRA report</strong>. Fuel, gearbox and body type the model name gives away are filled by <a href="<?= url('admin/descriptions.php') ?>">Descriptions</a>.</p>
</div>

<?php if (!$rows): ?>
    <div class="admin-card today-clear"><i class="fa-solid fa-circle-check"></i><div><strong>All filled in.</strong> No lot on sale is missing <?= ['mileage' => 'its mileage', 'dekra' => 'its DEKRA grade'][$show] ?? 'details only you can supply' ?>.</div></div>
<?php else: ?>
<style>.missing-pics{display:flex;flex-wrap:wrap;gap:4px;margin-top:.45rem;max-width:520px}.missing-pics img{width:92px;height:69px;object-fit:cover;border-radius:4px;border:1px solid #d5ddd7;display:block}.missing-pics a:hover img{outline:2px solid var(--brand)}</style>
<form method="post" class="admin-card"><?= csrf_field() ?><input type="hidden" name="show" value="<?= e($show) ?>">
    <div class="table-wrap"><table class="table missing-table">
        <thead><tr><th>Lot</th><th>Fill in</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($rows as [$v, $gaps]): $id = (int) $v['id']; $img = $v['image'] ?? ($v['main_image'] ?? ''); ?>
            <tr id="lot-<?= $id ?>">
                <td><strong><?= e(vehicle_title($v)) ?></strong><br><span class="help"><?= e((string) ($v['stock_code'] ?: 'No stock no.')) ?> · <?= e(CATEGORIES[$v['category']] ?? $v['category']) ?> · <?= e(ucfirst(str_replace('_', ' ', (string) $v['status']))) ?></span>
                    <br><a class="help" href="<?= url('admin/vehicle-edit.php', ['id' => $id]) ?>">Open the full form</a> · <a class="help" href="<?= e(vehicle_url($v)) ?>" target="_blank">photos on the site</a>
                    <?php $pics = vehicle_images($id); if ($pics): ?>
                    <div class="missing-pics" title="Click a photo to open it full size — read the odometer off the dashboard photo">
                        <?php foreach ($pics as $pic): ?><a href="<?= e(media($pic['path'])) ?>" target="_blank" rel="noopener"><img src="<?= e(media($pic['thumb_path'] ?: $pic['path'])) ?>" alt="" loading="lazy"></a><?php endforeach; ?>
                    </div>
                    <?php else: ?><br><span class="help" style="color:#b42318">No photos yet</span><?php endif; ?></td>
                <td><div class="missing-fields">
                    <?php if (isset($gaps['mileage'])): ?>
                        <label><?= e($gaps['mileage']) ?><input class="input" name="v[<?= $id ?>][mileage]" inputmode="numeric" placeholder="<?= in_array($v['category'], ['plant', 'farm'], true) ? 'e.g. 4 200' : 'e.g. 127 000' ?>"></label>
                        <label class="missing-unknown"><input type="checkbox" name="v[<?= $id ?>][mileage_unknown]" value="1"> Not known</label>
                    <?php endif; ?>
                    <?php if (isset($gaps['dekra'])): ?>
                        <label>DEKRA grade<select class="select" name="v[<?= $id ?>][dekra]"><option value="">—</option>
                            <?php foreach (REPORT_TIERS as [$tierName]): ?><option value="DEKRA <?= e($tierName) ?>">DEKRA <?= e($tierName) ?></option><?php endforeach; ?>
                            <option value="none">No DEKRA report</option></select></label>
                    <?php endif; ?>
                    <?php if (isset($gaps['year'])): ?><label>Year<input class="input" name="v[<?= $id ?>][year]" inputmode="numeric" maxlength="4" placeholder="e.g. 2018"></label><?php endif; ?>
                    <?php if (isset($gaps['colour'])): ?><label>Colour<input class="input" name="v[<?= $id ?>][colour]" maxlength="40" placeholder="e.g. White"></label><?php endif; ?>
                    <?php if (isset($gaps['fuel_type'])): ?><label>Fuel<select class="select" name="v[<?= $id ?>][fuel_type]"><option value="">—</option><?php foreach ($fuels as $o): ?><option><?= $o ?></option><?php endforeach; ?></select></label><?php endif; ?>
                    <?php if (isset($gaps['transmission'])): ?><label>Gearbox<select class="select" name="v[<?= $id ?>][transmission]"><option value="">—</option><?php foreach ($boxes as $o): ?><option><?= $o ?></option><?php endforeach; ?></select></label><?php endif; ?>
                    <?php if (isset($gaps['body_type'])): ?><label>Body type<input class="input" name="v[<?= $id ?>][body_type]" maxlength="40" placeholder="<?= e(['car' => 'e.g. Hatchback', 'bakkie' => 'e.g. Double cab', 'truck' => 'e.g. Tipper', 'trailer' => 'e.g. Flat deck'][$v['category'] ?? ''] ?? 'e.g. Tractor') ?>"></label><?php endif; ?>
                </div></td>
                <td><button class="btn btn-outline btn-sm" name="only" value="<?= $id ?>">Save</button></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <button class="btn btn-brand mt-1" type="submit"><i class="fa-solid fa-floppy-disk"></i> Save all</button>
</form>
<?php endif; ?>
<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
