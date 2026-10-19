<?php
session_start();
header('Content-Type: application/json');
require 'config.php';

function jsonResponse($success, $message = '', $data = []) {
    echo json_encode(array_merge([
        'success' => (bool)$success,
        'message' => (string)$message
    ], $data));
    exit;
}

if (!isset($_SESSION['user_id'])) {
    jsonResponse(false, 'You must be logged in to place a bid.');
}

// Only registered bidders (registration deposit paid) may bid
$bidGate = canUserBid($pdo, (int)$_SESSION['user_id']);
if (!$bidGate['allowed']) {
    jsonResponse(false, $bidGate['reason'], ['reason_code' => $bidGate['status']]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(false, 'Invalid request method.');
}

if (($_POST['action'] ?? '') !== 'place_bid') {
    jsonResponse(false, 'Invalid action.');
}

$auction_id = (int)($_POST['auction_id'] ?? 0);
$bid_amount = isset($_POST['bid_amount']) ? (float)$_POST['bid_amount'] : 0;
$user_id    = (int)$_SESSION['user_id'];
$user_name  = $_SESSION['user_name'] ?? 'Anonymous';

if ($auction_id <= 0 || $bid_amount <= 0) {
    jsonResponse(false, 'Invalid auction or bid amount.');
}

try {
    $pdo->beginTransaction();

    $stmt = $pdo->prepare("SELECT * FROM auctions WHERE id = ? FOR UPDATE");
    $stmt->execute([$auction_id]);
    $auction = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$auction) {
        $pdo->rollBack();
        jsonResponse(false, 'Auction not found.');
    }

    if ($auction['status'] !== 'active' || $auction['is_sold']) {
        $pdo->rollBack();
        jsonResponse(false, 'Auction is not active.');
    }

    if ($auction['end_time'] && new DateTime() > new DateTime($auction['end_time'])) {
        $pdo->rollBack();
        jsonResponse(false, 'Auction has ended.');
    }

    $stmt = $pdo->prepare("SELECT MAX(bid_amount) FROM bids WHERE auction_id = ?");
    $stmt->execute([$auction_id]);
    $highest = $stmt->fetchColumn();

    // Who was leading before this bid, so they can be told they've been outbid
    $stmt = $pdo->prepare("SELECT user_id, bid_amount FROM bids WHERE auction_id = ? ORDER BY bid_amount DESC, bid_time ASC LIMIT 1");
    $stmt->execute([$auction_id]);
    $previousLeader = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

    $start_price = isset($auction['start_price']) ? (float)$auction['start_price'] : 0;
    $current_highest = $highest !== null ? (float)$highest : $start_price;

    $min_increment = isset($auction['min_increment']) && $auction['min_increment'] > 0
        ? (float)$auction['min_increment']
        : 100;

    $min_required = $current_highest + $min_increment;

    if ($bid_amount < $min_required) {
        $pdo->rollBack();
        jsonResponse(false, "Minimum bid is R" . number_format($min_required, 2));
    }

    $stmt = $pdo->prepare(
        "INSERT INTO bids (auction_id, user_id, bid_amount, bid_time)
         VALUES (?, ?, ?, NOW())"
    );
    $stmt->execute([$auction_id, $user_id, $bid_amount]);

    $pdo->commit();

    $stmt = $pdo->prepare("
        SELECT b.bid_amount, u.full_name
        FROM bids b
        JOIN users u ON u.id = b.user_id
        WHERE b.auction_id = ?
        ORDER BY b.bid_amount DESC
        LIMIT 1
    ");
    $stmt->execute([$auction_id]);
    $topBid = $stmt->fetch(PDO::FETCH_ASSOC);

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM bids WHERE auction_id = ?");
    $stmt->execute([$auction_id]);
    $bidCount = (int)$stmt->fetchColumn();

    // Answer the browser first, then send the emails, so bidding never waits on SMTP
    $payload = json_encode([
        'success'         => true,
        'message'         => 'Bid placed successfully',
        'highest_bid'     => $topBid['bid_amount'],
        'leading_bidder'  => $topBid['full_name'],
        'bid_count'       => $bidCount,
        'new_min_bid'     => $topBid['bid_amount'] + $min_increment,
        'timestamp'       => time()
    ]);
    session_write_close();
    ignore_user_abort(true);
    header('Content-Length: ' . strlen($payload));
    header('Connection: close');
    echo $payload;
    while (ob_get_level() > 0) {
        ob_end_flush();
    }
    flush();

    try {
        require_once __DIR__ . '/auction-email-helper.php';
        $vehicleName = trim(($auction['year'] ?? '') . ' ' . $auction['item_name']);
        $userStmt = $pdo->prepare("SELECT full_name, email FROM users WHERE id = ? AND role <> 'bot'");

        $userStmt->execute([$user_id]);
        if ($bidder = $userStmt->fetch(PDO::FETCH_ASSOC)) {
            sendBidConfirmationEmail([
                'email' => $bidder['email'], 'name' => $bidder['full_name'],
                'vehicle_name' => $vehicleName, 'auction_id' => $auction_id,
                'bid_amount' => $bid_amount, 'current_high_bid' => $topBid['bid_amount'],
                'bid_count' => $bidCount, 'auction_end_time' => $auction['end_time'],
                'is_winning' => true,
            ]);
        }

        if ($previousLeader && (int)$previousLeader['user_id'] !== $user_id) {
            $userStmt->execute([(int)$previousLeader['user_id']]);
            if ($outbid = $userStmt->fetch(PDO::FETCH_ASSOC)) {
                sendBidConfirmationEmail([
                    'email' => $outbid['email'], 'name' => $outbid['full_name'],
                    'vehicle_name' => $vehicleName, 'auction_id' => $auction_id,
                    'bid_amount' => $previousLeader['bid_amount'], 'current_high_bid' => $topBid['bid_amount'],
                    'bid_count' => $bidCount, 'auction_end_time' => $auction['end_time'],
                    'is_winning' => false,
                ]);
            }
        }
    } catch (Throwable $mailError) {
        error_log('Bid email failed: ' . $mailError->getMessage());
    }
    exit;

} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($e->getMessage());
    jsonResponse(false, 'Server error.');
}
