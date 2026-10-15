<?php
header('Content-Type: application/json');
require_once __DIR__ . '/../classes/Database.php';

$db = Database::getInstance()->getConnection();

try {
    // Get all active auctions with current bid info
    $stmt = $db->query("
        SELECT 
            a.id,
            a.item_name,
            a.status,
            a.image_url,
            (SELECT MAX(bid_amount) FROM bids WHERE auction_id = a.id) as current_bid,
            (SELECT COUNT(*) FROM bids WHERE auction_id = a.id) as bid_count,
            (SELECT bidder_name FROM bids WHERE auction_id = a.id ORDER BY bid_amount DESC LIMIT 1) as highest_bidder,
            a.start_price
        FROM auctions a
        WHERE a.status = 'active'
        ORDER BY a.created_at DESC
    ");
    
    $auctions = $stmt->fetchAll();
    
    // Get recent bids for ticker
    $stmt = $db->query("
        SELECT 
            b.bidder_name,
            b.bid_amount,
            b.bid_time,
            a.item_name,
            a.is_sold,
            a.sold_to
        FROM bids b
        JOIN auctions a ON b.auction_id = a.id
        ORDER BY b.bid_time DESC
        LIMIT 30
    ");
    
    $recentBids = $stmt->fetchAll();
    
    // Get sold vehicles for ticker
    $stmt = $db->query("
        SELECT 
            a.item_name,
            a.sold_to,
            a.sold_date,
            (SELECT MAX(bid_amount) FROM bids WHERE auction_id = a.id) as final_price
        FROM auctions a
        WHERE a.is_sold = 1 AND a.status = 'closed'
        ORDER BY a.sold_date DESC
        LIMIT 10
    ");
    
    $soldVehicles = $stmt->fetchAll();
    
    echo json_encode([
        'success' => true,
        'auctions' => $auctions,
        'recent_bids' => $recentBids,
        'sold_vehicles' => $soldVehicles,
        'timestamp' => time()
    ]);
    
} catch(Exception $e) {
    error_log("Get auctions error: " . $e->getMessage());
    echo json_encode([
        'success' => false,
        'message' => 'Failed to fetch auctions'
    ]);
}