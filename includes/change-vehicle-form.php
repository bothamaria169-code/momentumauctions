<?php
/**
 * "Choose a different vehicle" on the client's own Pre-Auction or finance page: pick another vehicle
 * (with photos) on the same request instead of applying again. Set before including:
 * $cvLots (vehicle rows), $cvPrice (fn(array): float), $cvToken, $cvCurrentId, $cvNote.
 */
$cvLots = array_values(array_filter($cvLots, static fn(array $v): bool => (int) $v['id'] !== (int) $cvCurrentId && $cvPrice($v) > 0));
if (!$cvLots) {
    return;
}
?>
<details class="cv-box mt-2" id="change-vehicle"<?= input('change') !== '' ? ' open' : '' ?>>
    <summary><i class="fa-solid fa-right-left"></i> <strong>Prefer a different vehicle?</strong> Change it here — no need to apply again</summary>
    <form method="post" class="cv-form">
        <?= csrf_field() ?>
        <input type="hidden" name="t" value="<?= e($cvToken) ?>">
        <input type="hidden" name="action" value="change_vehicle">
        <label for="cv-vehicle">Choose the vehicle you want instead</label>
        <select class="select" id="cv-vehicle" name="vehicle" required>
            <option value="">Choose a vehicle</option>
            <?php foreach ($cvLots as $lot): ?>
                <option value="<?= e($lot['slug']) ?>" data-photo="<?= !empty($lot['cover']) ? e(media($lot['cover'])) : '' ?>" data-km="<?= !empty($lot['mileage']) ? e(format_km($lot['mileage'])) : '' ?>"><?= e(vehicle_title($lot)) ?> — <?= e(format_rand($cvPrice($lot))) ?></option>
            <?php endforeach; ?>
        </select>
        <?php $pickerFor = 'cv-vehicle'; require APP_ROOT . '/includes/vehicle-photo-picker.php'; ?>
        <p class="help mb-0"><?= e($cvNote) ?></p>
        <button class="btn btn-brand" type="submit"><i class="fa-solid fa-check"></i> Change to this vehicle</button>
    </form>
</details>
<style>
    .cv-box{border:1px solid #d9dfdb;border-radius:10px;padding:.8rem 1rem;background:#fff}
    .cv-box summary{cursor:pointer;color:#0d1270}
    .cv-form{display:flex;flex-direction:column;gap:.5rem;margin-top:.7rem;align-items:flex-start}
    .cv-form .select{width:100%}
</style>
