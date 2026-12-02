<?php
/** Live auction state for one or more lots: GET ?ids=1,2,3 */
require_once dirname(__DIR__) . '/config.php';

$uid = user_id();
session_write_close();
close_expired_auctions();

$ids = array_slice(array_values(array_unique(array_filter(array_map('intval', explode(',', input('ids')))))), 0, 60);
if (!$ids) {
    json_response(['ok' => false, 'error' => 'No lots requested.'], 400);
}

$placeholders = implode(',', array_fill(0, count($ids), '?'));
$stmt = db()->prepare("SELECT id, status, category, starting_bid, reserve_price, current_bid, bid_count, high_bidder_id,
        auction_starts_at, auction_ends_at
    FROM vehicles WHERE id IN ({$placeholders})");
$stmt->execute($ids);

$states = array_map(static fn(array $v) => live_state($v, $uid), $stmt->fetchAll());
if (count($states) === 1) {
    $states[0]['last_bid'] = last_bid_info((int) $states[0]['id'], $uid);
}
json_response([
    'ok'          => true,
    'server_time' => date(DATE_ATOM),
    'states'      => $states,
]);
