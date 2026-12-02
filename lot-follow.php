<?php
/**
 * "Get updates on this vehicle on WhatsApp" (lot page): name + WhatsApp number, no account.
 * Saved to the buyer database with the lot (includes/growth.php); Admin → Today lists the
 * person with a ready message when the lot is about to close.
 */
require_once __DIR__ . '/config.php';

$vehicle = find_vehicle(null, (int) input('vehicle_id'));
$back = $vehicle ? vehicle_url($vehicle) : url('inventory.php');
if (!is_post() || !$vehicle) {
    redirect($back);
}
require_csrf();
if (is_spam_submission()) {
    redirect($back);
}
if (!lot_followers_ready()) {
    flash('error', 'Please WhatsApp us instead — this is not switched on yet.');
    redirect($back);
}
$name = trim(mb_substr(input('name'), 0, 120));
$phone = input('phone');
if ($name === '' || wa_number($phone) === '') {
    flash('error', 'Please give your name and a WhatsApp number, e.g. 082 123 4567.');
    redirect($back . '#lot-updates');
}
lot_follow_add($vehicle, $name, $phone);
$_SESSION['followed'][(int) $vehicle['id']] = true;
track_event('generate_lead', ['enquiry_type' => 'lot_updates']);
flash('success', 'Done — we will WhatsApp you before the ' . vehicle_title($vehicle) . ' closes. Reply STOP any time.');
redirect($back . '#lot-updates');
