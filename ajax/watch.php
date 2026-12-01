<?php
/** Toggle a lot on the signed-in bidder's watchlist: POST vehicle_id */
require_once dirname(__DIR__) . '/config.php';

if (!is_post()) {
    json_response(['ok' => false, 'error' => 'Method not allowed.'], 405);
}
if (!csrf_valid()) {
    json_response(['ok' => false, 'error' => 'Your session expired — refresh the page and try again.'], 403);
}
$uid = user_id();
if ($uid === null) {
    json_response(['ok' => false, 'login' => true, 'error' => 'Please log in to use your watchlist.'], 401);
}

$vehicleId = (int) input('vehicle_id');
$exists = db()->prepare('SELECT COUNT(*) FROM vehicles WHERE id = ?');
$exists->execute([$vehicleId]);
if ((int) $exists->fetchColumn() === 0) {
    json_response(['ok' => false, 'error' => 'That lot no longer exists.'], 404);
}

json_response(['ok' => true] + toggle_watch($uid, $vehicleId));
