<?php
// FILE: place_bid.php
session_start();
require 'config.php';

header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'You must be logged in to bid.']);
    exit;
}

// Only registered bidders (registration deposit paid) may bid
$bidGate = canUserBid($pdo, (int)$_SESSION['user_id']);
if (!$bidGate['allowed']) {
    echo json_encode(['success' => false, 'message' => $bidGate['reason'], 'reason_code' => $bidGate['status']]);
    exit;
}

$auctionId = $_POST['auction_id'] ?? null;
$amount = $_POST['bid_amount'] ?? null;

if (!$auctionId || !$amount || !is_numeric($amount)) {
    echo json_encode(['success' => false, 'message' => 'Invalid bid data.']);
    exit;
}

$userId = $_SESSION['user_id'];
$bidderName = $_SESSION['user_name'];

try {
    // Get auction details
    $stmt = $pdo->prepare("SELECT start_price, min_increment, status FROM auctions WHERE id = ?");
    $stmt->execute([$auctionId]);
    $auction = $stmt->fetch();

    if (!$auction) {
        echo json_encode(['success' => false, 'message' => 'Auction not found.']);
        exit;
    }

    if ($auction['status'] !== 'active') {
        echo json_encode(['success' => false, 'message' => 'Auction is not active.']);
        exit;
    }

    // Get current highest bid
    $stmt = $pdo->prepare("SELECT MAX(bid_amount) as max_bid FROM bids WHERE auction_id = ?");
    $stmt->execute([$auctionId]);
    $maxBid = $stmt->fetch()['max_bid'] ?? $auction['start_price'];
    
    $minRequired = $maxBid + $auction['min_increment'];

    if ($amount < $minRequired) {
        echo json_encode(['success' => false, 'message' => 'Bid must be at least R' . number_format($minRequired, 2)]);
        exit;
    }

    // Insert bid
    $stmt = $pdo->prepare("
        INSERT INTO bids (auction_id, user_id, bidder_name, bid_amount) 
        VALUES (?, ?, ?, ?)
    ");
    
    if ($stmt->execute([$auctionId, $userId, $bidderName, $amount])) {
        // Get updated bid count
        $stmt = $pdo->prepare("SELECT COUNT(*) as bid_count FROM bids WHERE auction_id = ?");
        $stmt->execute([$auctionId]);
        $bidCount = $stmt->fetch()['bid_count'];
        
        echo json_encode([
            'success' => true, 
            'message' => 'Bid placed successfully!',
            'bid_amount' => $amount,
            'bid_count' => $bidCount
        ]);
    } else {
        echo json_encode(['success' => false, 'message' => 'Failed to place bid.']);
    }
    
} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => 'Server error: ' . $e->getMessage()]);
}
?>