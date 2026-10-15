<?php
// FILE: api.php
// Start the session BEFORE config.php so this endpoint shares the same
// session cookie as the rest of the site (every page calls session_start()
// first). Loading config first would name the session differently and this
// endpoint would never see a logged-in user.
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require 'config.php';
require_once __DIR__ . '/classes/Database.php';

header('Content-Type: application/json');

// Check for required action
$action = $_REQUEST['action'] ?? null;
if (!$action) {
    echo json_encode(['success' => false, 'message' => 'No action specified.']);
    exit;
}

// Use OOP database connection
$db = Database::connect();
$response = ['success' => false, 'message' => 'Action failed.'];

try {
    switch ($action) {
        
        // ===============================================
        // Real-Time Update for auction.php
        // ===============================================
        case 'updates':
            $auctionId = $_GET['id'] ?? null;
            if (!$auctionId) {
                $response['message'] = 'Auction ID required.';
                break;
            }
            
            // 1. Get current highest bid and count
            $stmt = $db->prepare("
                SELECT 
                    MAX(bid_amount) as high, 
                    COUNT(*) as count 
                FROM bids WHERE auction_id = ?
            ");
            $stmt->execute([$auctionId]);
            $stats = $stmt->fetch();
            
            // 2. Get recent bids for the feed
            $stmt = $db->prepare("
                SELECT u.full_name AS bidder_name, b.bid_amount, b.bid_time
                FROM bids b
                LEFT JOIN users u ON u.id = b.user_id
                WHERE b.auction_id = ?
                ORDER BY b.bid_time DESC
                LIMIT 15
            ");
            $stmt->execute([$auctionId]);
            $feed = $stmt->fetchAll();
            
            $response = [
                'success' => true,
                'high' => $stats['high'],
                'count' => $stats['count'],
                'feed' => $feed
            ];
            break;

        // ===============================================
        // Place Bid Action from auction.php
        // ===============================================
        case 'place_bid':
            if (!isset($_SESSION['user_id'])) {
                $response['message'] = 'You must be logged in to bid.';
                break;
            }

            // Only registered bidders (registration deposit paid) may bid
            $bidGate = canUserBid($pdo, (int)$_SESSION['user_id']);
            if (!$bidGate['allowed']) {
                $response['message']     = $bidGate['reason'];
                $response['reason_code'] = $bidGate['status'];
                break;
            }

            $userId = $_SESSION['user_id'];
            $bidderName = $_SESSION['user_name'] ?? 'Anonymous'; // Get name from session
            $userEmail = $_SESSION['user_email'] ?? null; // Get email from session
            $auctionId = $_POST['auction_id'] ?? null;
            $amount = $_POST['amount'] ?? null;

            if (!$auctionId || !$amount || !is_numeric($amount)) {
                $response['message'] = 'Invalid bid data.';
                break;
            }

            // --- Validation Logic ---
            $stmt = $db->prepare("SELECT item_name, start_price, min_increment, end_time, status FROM auctions WHERE id = ?");
            $stmt->execute([$auctionId]);
            $auction = $stmt->fetch();

            if (!$auction) { $response['message'] = 'Auction not found.'; break; }
            if ($auction['status'] !== 'active') { $response['message'] = 'Auction is not active.'; break; }
            if (strtotime($auction['end_time']) < time()) { $response['message'] = 'Auction has ended.'; break; }

            // Get current highest bid
            $stmt = $db->prepare("SELECT MAX(bid_amount) as max_bid FROM bids WHERE auction_id = ?");
            $stmt->execute([$auctionId]);
            $maxBid = $stmt->fetch()['max_bid'] ?? $auction['start_price'];
            
            $minRequired = $maxBid + $auction['min_increment'];

            if ($amount < $minRequired) {
                $response['message'] = 'Bid must be at least R' . number_format($minRequired, 2);
                break;
            }

            // --- Insert Bid ---
            $stmt = $db->prepare("
                INSERT INTO bids (auction_id, user_id, bid_amount)
                VALUES (?, ?, ?)
            ");
            if ($stmt->execute([$auctionId, $userId, $amount])) {
                // Get total bid count
                $stmt = $db->prepare("SELECT COUNT(*) as total FROM bids WHERE auction_id = ?");
                $stmt->execute([$auctionId]);
                $bidCount = $stmt->fetch()['total'];
                
                // Send bid confirmation email
                if ($userEmail) {
                    require_once 'auction-email-helper.php';
                    sendBidConfirmationEmail([
                        'email' => $userEmail,
                        'name' => $bidderName,
                        'vehicle_name' => $auction['item_name'],
                        'bid_amount' => $amount,
                        'current_high_bid' => $amount, // User's bid is now the highest
                        'bid_count' => $bidCount,
                        'auction_end_time' => $auction['end_time'],
                        'is_winning' => true // Since bid was successful, they're currently winning
                    ]);
                }
                
                $response = ['success' => true, 'message' => 'Bid successfully placed.'];
            } else {
                $response['message'] = 'Database error inserting bid.';
            }
            break;
            
        // ===============================================
        // Live Ticker Update for auctions.php
        // ===============================================
        case 'ticker':
            // Get recent high bids (live activity) and recently closed sales
            $liveActivity = $db->query("
                SELECT
                    a.item_name,
                    u.full_name AS bidder_name,
                    b.bid_amount,
                    'bid' as type
                FROM bids b
                LEFT JOIN auctions a ON b.auction_id = a.id
                LEFT JOIN users u ON u.id = b.user_id
                WHERE a.status = 'active'
                ORDER BY b.bid_time DESC
                LIMIT 10
            ")->fetchAll();

            $soldActivity = $db->query("
                SELECT 
                    item_name, 
                    sold_to as bidder_name,
                    final_price as bid_amount,
                    'sold' as type
                FROM auctions
                WHERE is_sold = 1
                ORDER BY sold_date DESC
                LIMIT 5
            ")->fetchAll();
            
            // Combine and shuffle the feeds for a dynamic ticker
            $combinedFeed = array_merge($liveActivity, $soldActivity);
            shuffle($combinedFeed);
            
            $response = ['success' => true, 'data' => $combinedFeed];
            break;
            
        // ===============================================
        // Registration Action (if you use API for this)
        // ===============================================
        case 'register':
            // This is just a placeholder for the registration logic
            // You would normally validate input, hash password, and insert into users table here.
            
            $fullName = $_POST['full_name'] ?? null;
            $email = $_POST['email'] ?? null;
            $password = $_POST['password'] ?? null;
            
            if (!$fullName || !$email || !$password) {
                 $response['message'] = 'All fields are required.';
                 break;
            }
            
            // Example: Insert user
            $hashed_password = password_hash($password, PASSWORD_DEFAULT);
            $stmt = $db->prepare("INSERT INTO users (full_name, email, password, role) VALUES (?, ?, ?, 'user')");
            if ($stmt->execute([$fullName, $email, $hashed_password])) {
                 $response = ['success' => true, 'message' => 'Registration successful.', 'redirect' => 'login.php'];
            } else {
                 $response['message'] = 'Email already registered or database error.';
            }

            break;

        // ===============================================
        // Send Custom Email (for email dashboard)
        // ===============================================
        case 'send_email':
            if (!isset($_SESSION['user_role']) || $_SESSION['user_role'] !== 'admin') {
                $response['message'] = 'Unauthorized. Admin access required.';
                break;
            }
            
            $recipientEmail = $_POST['recipient_email'] ?? null;
            $recipientName = $_POST['recipient_name'] ?? 'Valued Customer';
            $subject = $_POST['subject'] ?? null;
            $message = $_POST['message'] ?? null;
            
            if (!$recipientEmail || !$subject || !$message) {
                $response['message'] = 'All fields are required.';
                break;
            }
            
            require_once 'auction-email-helper.php';
            $emailSent = sendCustomEmail([
                'to' => $recipientEmail,
                'name' => $recipientName,
                'subject' => $subject,
                'message' => $message
            ]);
            
            if ($emailSent) {
                $response = ['success' => true, 'message' => 'Email sent successfully!'];
            } else {
                $response['message'] = 'Failed to send email.';
            }
            break;

        default:
            $response['message'] = 'Unknown action.';
            break;
    }
} catch (Exception $e) {
    $response['message'] = 'Server exception: ' . $e->getMessage();
}

echo json_encode($response);
exit;
?>
