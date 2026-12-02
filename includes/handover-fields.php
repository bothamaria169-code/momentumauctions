<?php
/**
 * "How would you like to receive the vehicle?" — inside the Pre-Auction and finance appointment forms.
 * Head-office test drive, delivery (South Africa free, SADC at the delivery price), or meet at the border (SADC, border price).
 * Expects $hv (the current viewing record, may be empty) and $hvHeavy (bool).
 */
$hv = is_array($hv ?? null) ? $hv : [];
$hvHow = input('how', (string) ($hv['how'] ?? 'viewing'));
$hvCountry = input('country', (string) ($hv['country'] ?? ''));
$hvSize = !empty($hvHeavy) ? 'heavy' : 'light';
$hvPrices = ['delivery' => ['ZA' => 0], 'border' => []];
foreach (delivery_rates() as $code => $r) {
    $hvPrices['delivery'][$code] = $r[$hvSize];
}
foreach (border_rates() as $code => $r) {
    $hvPrices['border'][$code] = $r[$hvSize];
}
?>
<div class="field field-full handover" data-prices="<?= e(json_encode($hvPrices)) ?>">
    <label>How would you like to receive the vehicle?</label>
    <?php foreach (HANDOVER_KINDS as $key => $label): ?>
        <label class="check"><input type="radio" name="how" value="<?= e($key) ?>"<?= $hvHow === $key ? ' checked' : '' ?>> <span><?= e($label) ?></span></label>
    <?php endforeach; ?>
    <div class="handover-where form-grid mt-1"<?= $hvHow === 'viewing' ? ' style="display:none"' : '' ?>>
        <div class="field"><label>Country</label><select class="select" name="country">
            <option value="">Choose…</option>
            <option value="ZA" data-only="delivery"<?= $hvCountry === 'ZA' ? ' selected' : '' ?>>South Africa</option>
            <?php foreach (delivery_countries() as $code => $name): ?><option value="<?= e($code) ?>"<?= $hvCountry === $code ? ' selected' : '' ?>><?= e($name) ?></option><?php endforeach; ?>
        </select></div>
        <div class="field handover-spot"><label>Deliver to</label><select class="select" name="spot">
            <?php foreach (HANDOVER_SA_SPOTS as $key => $label): ?><option value="<?= e($key) ?>"<?= input('spot', (string) ($hv['spot'] ?? 'home')) === $key ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
        </select></div>
        <div class="field"><label class="handover-place-label">Town and address</label>
            <input class="input" name="place" maxlength="160" value="<?= e(input('place', (string) ($hv['place'] ?? ''))) ?>"></div>
        <p class="help field-full mb-0"><strong class="handover-fee"></strong>
            <span class="handover-days"><?= e(HANDOVER_DAYS) ?></span> The date and time below are your preferred day; our office confirms it with you. Once your commitment or deposit is paid and you have your Buyer's Code, we move the vehicle to your chosen place, where you get 1 hour 30 minutes to view and test drive it, then decide.</p>
    </div>
</div>
<script>
(function () {
    var box = document.currentScript.previousElementSibling, prices = JSON.parse(box.dataset.prices);
    var where = box.querySelector('.handover-where'), country = box.querySelector('[name=country]'),
        place = box.querySelector('[name=place]'), label = box.querySelector('.handover-place-label'), fee = box.querySelector('.handover-fee');
    function rand(n) { return 'R' + Math.round(n).toString().replace(/\B(?=(\d{3})+(?!\d))/g, ' '); }
    function update() {
        var how = (box.querySelector('[name=how]:checked') || {}).value || 'viewing';
        where.style.display = how === 'viewing' ? 'none' : '';
        country.required = place.required = how !== 'viewing';
        country.querySelector('[data-only]').hidden = how !== 'delivery';
        if (how === 'border' && country.value === 'ZA') { country.value = ''; }
        var sa = how === 'delivery' && country.value === 'ZA', spot = box.querySelector('[name=spot]').value;
        box.querySelector('.handover-spot').style.display = sa ? '' : 'none';
        label.textContent = how === 'border' ? 'Which border post?' : (sa && spot === 'police' ? 'Police station (name and town)' : (sa && spot === 'work' ? 'Workplace name and address' : 'Town and address'));
        place.placeholder = how === 'border' ? 'e.g. Beitbridge' : (sa && spot === 'police' ? 'e.g. Polokwane SAPS' : (sa ? 'e.g. 14 Oak Street, Polokwane' : 'e.g. 12 Main Road, Bulawayo'));
        box.querySelector('.handover-days').style.display = country.value && country.value !== 'ZA' ? '' : 'none';
        var p = (prices[how] || {})[country.value];
        var fx = p && window.momentumFx ? ' (' + window.momentumFx(p) + ')' : '';
        fee.textContent = how === 'viewing' || !country.value ? '' : (p === 0 ? 'Free delivery in South Africa — to your home, work or nearest police station. ' : (p ? 'From ' + rand(p) + fx + ', confirmed by our office. ' : 'Our office quotes this price. ') + 'Outside South Africa, your commitment or deposit and this cost are both paid by EFT before we deliver — no cash. ');
    }
    box.addEventListener('change', update);
    document.addEventListener('fxchange', update);
    update();
})();
</script>
