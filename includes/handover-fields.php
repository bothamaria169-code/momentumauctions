<?php
/**
 * "How would you like to receive the vehicle?" — inside the Cash Deal and finance appointment forms.
 * Head-office test drive, or free delivery anywhere in South Africa (home, work or nearest police station).
 * Expects $hv (the current viewing record, may be empty). $hvHeavy is accepted and no longer needed.
 */
$hv = is_array($hv ?? null) ? $hv : [];
$hvHow = input('how', (string) ($hv['how'] ?? 'viewing'));
if (!isset(HANDOVER_KINDS[$hvHow])) {
    $hvHow = 'viewing';
}
?>
<div class="field field-full handover">
    <label>How would you like to receive the vehicle?</label>
    <?php foreach (HANDOVER_KINDS as $key => $label): ?>
        <label class="check"><input type="radio" name="how" value="<?= e($key) ?>"<?= $hvHow === $key ? ' checked' : '' ?>> <span><?= e($label) ?></span></label>
    <?php endforeach; ?>
    <div class="handover-where form-grid mt-1"<?= $hvHow === 'viewing' ? ' style="display:none"' : '' ?>>
        <input type="hidden" name="country" value="ZA">
        <div class="field handover-spot"><label>Deliver to</label><select class="select" name="spot">
            <?php foreach (HANDOVER_SA_SPOTS as $key => $label): ?><option value="<?= e($key) ?>"<?= input('spot', (string) ($hv['spot'] ?? 'home')) === $key ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
        </select></div>
        <div class="field"><label class="handover-place-label">Town and address</label>
            <input class="input" name="place" maxlength="160" value="<?= e(input('place', (string) ($hv['place'] ?? ''))) ?>"></div>
        <p class="help field-full mb-0"><strong>Free delivery anywhere in South Africa.</strong>
            The date and time below are your preferred day; our office confirms it with you. Once your commitment or deposit is paid and you have your Buyer's Code, we move the vehicle to your chosen place, where you get 1 hour 30 minutes to view and test drive it, then decide.</p>
    </div>
</div>
<script>
(function () {
    var box = document.currentScript.previousElementSibling;
    var where = box.querySelector('.handover-where'), place = box.querySelector('[name=place]'), label = box.querySelector('.handover-place-label');
    function update() {
        var how = (box.querySelector('[name=how]:checked') || {}).value || 'viewing', spot = box.querySelector('[name=spot]').value;
        where.style.display = how === 'viewing' ? 'none' : '';
        place.required = how !== 'viewing';
        label.textContent = spot === 'police' ? 'Police station (name and town)' : (spot === 'work' ? 'Workplace name and address' : 'Town and address');
        place.placeholder = spot === 'police' ? 'e.g. Polokwane SAPS' : 'e.g. 14 Oak Street, Polokwane';
    }
    box.addEventListener('change', update);
    update();
})();
</script>
