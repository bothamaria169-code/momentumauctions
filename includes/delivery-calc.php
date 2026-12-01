<?php
/**
 * Delivery calculator: pick a country, see the estimate (or "we quote") and a WhatsApp button
 * with the lot and country typed in. On a lot page pass $calc_vehicle; on the SADC page leave
 * it out and the buyer also picks the vehicle type. The arithmetic is in assets/js/main.js,
 * keyed off [data-delivery-calc].
 */
$calc_vehicle ??= null;
$delivery_id = 'dc' . substr(md5((string) mt_rand()), 0, 6);
?>
<div class="finance-calc" data-delivery-calc="<?= e(json_encode(delivery_calc_data($calc_vehicle), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) ?>">
    <div class="form-grid">
        <div class="field">
            <label for="<?= $delivery_id ?>-country">Deliver to</label>
            <select class="select" id="<?= $delivery_id ?>-country" data-delivery-country>
                <option value="ZA">South Africa</option>
                <?php foreach (delivery_countries() as $code => $name): ?>
                    <option value="<?= e($code) ?>"><?= e($name) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php if (!$calc_vehicle): ?>
            <div class="field">
                <label for="<?= $delivery_id ?>-type">Vehicle</label>
                <select class="select" id="<?= $delivery_id ?>-type" data-delivery-type>
                    <option value="light">Car, bakkie or SUV</option>
                    <option value="heavy">Truck, trailer, plant or farm equipment</option>
                </select>
            </div>
        <?php endif; ?>
    </div>
    <div class="calc-out mt-2">
        <div class="calc-row total"><span>Delivery</span><span data-delivery-price>Free</span></div>
    </div>
    <p class="help mt-1" data-delivery-note>Free delivery anywhere in South Africa.</p>
    <a class="btn btn-outline btn-sm" href="<?= e(whatsapp_url('')) ?>" target="_blank" rel="noopener" data-delivery-ask hidden>
        <i class="fa-brands fa-whatsapp"></i> Ask for a delivery quote
    </a>
</div>
