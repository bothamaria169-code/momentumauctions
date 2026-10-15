<?php
class AuctionLogic {
    private $db;

    public function __construct() {
        $this->db = Database::connect();
    }

    public function getTicker() {
        // Active Bids
        $bids = $this->db->query("SELECT b.bid_amount, b.bidder_name, a.item_name, 'bid' as type FROM bids b JOIN auctions a ON b.auction_id = a.id WHERE a.status='active' ORDER BY b.bid_time DESC LIMIT 5")->fetchAll();
        // Sold Items
        $sold = $this->db->query("SELECT a.sold_to as bidder_name, a.item_name, 'sold' as type, a.sold_date FROM auctions a WHERE is_sold=1 ORDER BY sold_date DESC LIMIT 5")->fetchAll();
        return array_merge($bids, $sold);
    }

    public function placeBid($userId, $auctionId, $amount) {
        // Validation logic
        $stmt = $this->db->prepare("SELECT start_price, min_increment, status FROM auctions WHERE id = ?");
        $stmt->execute([$auctionId]);
        $auction = $stmt->fetch();

        if ($auction['status'] !== 'active') return ['success' => false, 'message' => 'Auction closed'];

        $stmt = $this->db->prepare("SELECT MAX(bid_amount) as high FROM bids WHERE auction_id = ?");
        $stmt->execute([$auctionId]);
        $highest = $stmt->fetch()['high'] ?? $auction['start_price'];

        if ($amount < ($highest + $auction['min_increment'])) return ['success' => false, 'message' => 'Bid too low'];

        $user = $this->db->query("SELECT full_name FROM users WHERE id = $userId")->fetch();
        $stmt = $this->db->prepare("INSERT INTO bids (auction_id, user_id, bidder_name, bid_amount) VALUES (?, ?, ?, ?)");
        $stmt->execute([$auctionId, $userId, $user['full_name'], $amount]);

        return ['success' => true];
    }

    public function markSold($auctionId, $userId) {
        $user = $this->db->query("SELECT full_name FROM users WHERE id = $userId")->fetch();
        $stmt = $this->db->prepare("UPDATE auctions SET status='closed', is_sold=1, sold_to=?, sold_date=NOW() WHERE id=?");
        $stmt->execute([$user['full_name'], $auctionId]);
        return ['success' => true];
    }
    
    public function logView($userId, $auctionId) {
        $stmt = $this->db->prepare("INSERT INTO user_views (user_id, auction_id) VALUES (?, ?) ON DUPLICATE KEY UPDATE viewed_at=NOW()");
        $stmt->execute([$userId, $auctionId]);
    }
}
?>