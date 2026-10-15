<?php
header('Content-Type: application/json');
require '../config.php';

// Get auction ID
$auction_id = filter_input(INPUT_GET, 'auction_id', FILTER_VALIDATE_INT);

if (!$auction_id) {
    echo json_encode(['success' => false, 'message' => 'Invalid auction ID']);
    exit;
}

try {
    // Get current highest bid
    $stmt = $pdo->prepare("
        SELECT b.*, u.full_name 
        FROM bids b 
        LEFT JOIN users u ON b.user_id = u.id 
        WHERE b.auction_id = ? 
        ORDER BY b.bid_amount DESC 
        LIMIT 1
    ");
    $stmt->execute([$auction_id]);
    $highest_bid = $stmt->fetch(PDO::FETCH_ASSOC);
    
    // Get bid count
    $stmt = $pdo->prepare("SELECT COUNT(*) as count FROM bids WHERE auction_id = ?");
    $stmt->execute([$auction_id]);
    $bid_count = $stmt->fetch(PDO::FETCH_ASSOC)['count'];
    
    // Get recent bids (last 5)
    $stmt = $pdo->prepare("
        SELECT b.*, u.full_name 
        FROM bids b 
        LEFT JOIN users u ON b.user_id = u.id 
        WHERE b.auction_id = ? 
        ORDER BY b.bid_time DESC 
        LIMIT 5
    ");
    $stmt->execute([$auction_id]);
    $recent_bids = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Get auction status
    $stmt = $pdo->prepare("SELECT status, is_sold, end_time FROM auctions WHERE id = ?");
    $stmt->execute([$auction_id]);
    $auction = $stmt->fetch(PDO::FETCH_ASSOC);
    
    // Calculate if auction is still active
    $is_active = false;
    if ($auction && $auction['status'] === 'active' && !$auction['is_sold']) {
        if ($auction['end_time']) {
            $is_active = strtotime($auction['end_time']) > time();
        } else {
            $is_active = true;
        }
    }
    
    echo json_encode([
        'success' => true,
        'highest_bid' => $highest_bid ? $highest_bid['bid_amount'] : null,
        'leading_bidder' => $highest_bid ? $highest_bid['full_name'] : null,
        'bid_count' => $bid_count,
        'recent_bids' => $recent_bids,
        'is_active' => $is_active,
        'timestamp' => time()
    ]);
    
} catch (PDOException $e) {
    error_log('Auction updates API error: ' . $e->getMessage());
    echo json_encode([
        'success' => false,
        'message' => 'Database error occurred'
    ]);
}