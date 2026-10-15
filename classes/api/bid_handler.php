<?php
session_start();
header('Content-Type: application/json');

require_once __DIR__ . '/../classes/Bid.php';
require_once __DIR__ . '/../classes/Auction.php';

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'Please login to continue']);
    exit;
}

$bid = new Bid();
$auction = new Auction();
$action = $_POST['action'] ?? $_GET['action'] ?? '';

switch($action) {
    case 'place_bid':
        $auctionId = intval($_POST['auction_id'] ?? 0);
        $bidAmount = floatval($_POST['bid_amount'] ?? 0);
        $userId = $_SESSION['user_id'];
        $userName = $_SESSION['user_name'];
        
        if ($auctionId <= 0 || $bidAmount <= 0) {
            echo json_encode(['success' => false, 'message' => 'Invalid bid data']);
            exit;
        }
        
        $result = $bid->placeBid($auctionId, $userId, $userName, $bidAmount);
        echo json_encode($result);
        break;
        
    case 'get_user_bids':
        $userId = $_SESSION['user_id'];
        $result = $bid->getUserBids($userId);
        echo json_encode($result);
        break;
        
    case 'get_recent_bids':
        $limit = intval($_GET['limit'] ?? 20);
        $result = $bid->getRecentBids($limit);
        echo json_encode($result);
        break;
        
    case 'get_auction_bids':
        $auctionId = intval($_GET['auction_id'] ?? 0);
        $result = $bid->getAuctionBidDetails($auctionId);
        echo json_encode($result);
        break;
        
    case 'track_view':
        $auctionId = intval($_POST['auction_id'] ?? 0);
        $userId = $_SESSION['user_id'];
        
        if ($auctionId > 0) {
            $result = $auction->trackView($userId, $auctionId);
            echo json_encode($result);
        } else {
            echo json_encode(['success' => false, 'message' => 'Invalid auction ID']);
        }
        break;
        
    case 'get_user_views':
        $userId = $_SESSION['user_id'];
        $limit = intval($_GET['limit'] ?? 10);
        $result = $auction->getUserViews($userId, $limit);
        echo json_encode($result);
        break;
        
    default:
        echo json_encode(['success' => false, 'message' => 'Invalid action']);
        break;
}