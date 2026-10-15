<?php
require 'config.php';

$auction_id = $_GET['auction_id'] ?? null;

if(!$auction_id) {
    echo json_encode(['error' => 'Invalid auction ID']);
    exit;
}

// Get highest bid
$stmt = $pdo->prepare("SELECT bid_amount FROM bids WHERE auction_id=? ORDER BY bid_amount DESC LIMIT 1");
$stmt->execute([$auction_id]);
$highestBid = $stmt->fetch();

// Get bid count
$stmt = $pdo->prepare("SELECT COUNT(*) as bid_count FROM bids WHERE auction_id=?");
$stmt->execute([$auction_id]);
$bidCount = $stmt->fetch()['bid_count'];

// Get recent bids with user info
$stmt = $pdo->prepare("
    SELECT b.bid_amount, b.bid_time, u.full_name 
    FROM bids b 
    JOIN users u ON b.user_id = u.id 
    WHERE b.auction_id=? 
    ORDER BY b.bid_time DESC 
    LIMIT 5
");
$stmt->execute([$auction_id]);
$recentBids = $stmt->fetchAll();

// Format recent bids for display
$formattedBids = array_map(function($bid) {
    return [
        'full_name' => htmlspecialchars($bid['full_name']),
        'bid_amount' => $bid['bid_amount'],
        'bid_time' => date('M d, Y H:i', strtotime($bid['bid_time']))
    ];
}, $recentBids);

echo json_encode([
    'bid_amount' => $highestBid['bid_amount'] ?? 0,
    'bid_count' => $bidCount,
    'recent_bids' => $formattedBids
]);
?>
