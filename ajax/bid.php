<?php
/** Place a bid: POST vehicle_id, amount */
require_once dirname(__DIR__) . '/config.php';

if (!is_post()) {
    json_response(['ok' => false, 'error' => 'Method not allowed.'], 405);
}
if (!csrf_valid()) {
    json_response(['ok' => false, 'error' => 'Your session expired — refresh the page and try again.'], 403);
}
$uid = user_id();
if ($uid === null) {
    json_response(['ok' => false, 'login' => true, 'error' => 'Please log in to bid.'], 401);
}

$vehicleId = (int) input('vehicle_id');
$amount = (float) preg_replace('/[^\d.]/', '', input('amount'));
if ($amount <= 0) {
    json_response(['ok' => false, 'error' => 'Enter a valid bid amount.'], 422);
}

// Light per-session rate limit against runaway scripts.
$recent = array_values(array_filter($_SESSION['bid_times'] ?? [], static fn($t) => (int) $t > time() - 60));
if (count($recent) >= 20) {
    json_response(['ok' => false, 'error' => 'Too many bids in a short time. Please wait a moment.'], 429);
}
$recent[] = time();
$_SESSION['bid_times'] = $recent;
session_write_close();

close_expired_auctions();
$result = place_bid($vehicleId, $uid, $amount);
if (!$result['ok']) {
    $result['state'] = vehicle_live_state($vehicleId, $uid);
    json_response($result, 422);
}
json_response($result);
