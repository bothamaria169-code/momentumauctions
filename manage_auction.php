<?php
session_start();
require 'config.php';
require_once 'classes/DateTimeHelper.php';


// Check if user is logged in and is an admin
if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'admin') {
    header('Location: login.php');
    exit;
}

$auction_id = $_GET['id'] ?? null;

// ============================================ 
// HANDLE POST REQUESTS
// ============================================ 
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mark_sold'])) {
    $winnerId = $_POST['winner_id'] ?? null;
    $auctionId = $_POST['auction_id'] ?? null;
    
    if ($auctionId && $winnerId) {
        try {
            // Use stored procedure for consistency
            $stmt = $pdo->prepare("CALL sp_mark_auction_sold(?, ?, @success, @message)");
            $stmt->execute([$auctionId, $winnerId]);
            
            $result = $pdo->query("SELECT @success as success, @message as message")->fetch();
            
            if ($result['success']) {
                $_SESSION['message'] = $result['message'];

                // Send email to winner
                try {
                    $stmt = $pdo->prepare("SELECT email, full_name FROM users WHERE id = ?");
                    $stmt->execute([$winnerId]);
                    $winner = $stmt->fetch();

                    $stmt = $pdo->prepare("SELECT item_name, final_price FROM auctions WHERE id = ?");
                    $stmt->execute([$auctionId]);
                    $auction_details = $stmt->fetch();

                    if ($winner && $auction_details) {
                        $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
                        $mail->isSMTP();
                        $mail->Host       = MAIL_HOST;
                        $mail->SMTPAuth   = true;
                        $mail->Username   = MAIL_USERNAME;
                        $mail->Password   = MAIL_PASSWORD;
                        $mail->SMTPSecure = MAIL_ENCRYPTION;
                        $mail->Port       = MAIL_PORT;

                        $mail->setFrom(MAIL_USERNAME, 'Momentum Auctions');
                        $mail->addAddress($winner['email'], $winner['full_name']);

                        $mail->isHTML(true);
                        $mail->Subject = 'Congratulations! You won an auction on Momentum Auctions';
                        $mail->Body    = "
                            <h1>Congratulations, {$winner['full_name']}!</h1>
                            <p>You are the winner of the auction for the following item:</p>
                            <h2>{$auction_details['item_name']}</h2>
                            <p><strong>Final Price:</strong> R" . number_format($auction_details['final_price'], 2) . "</p>
                            <p>Please log in to your dashboard to complete the purchase process.</p>
                            <p>Thank you for participating in our auction.</p>
                            <p><strong>Momentum Auctions</strong></p>
                        ";
                        $mail->AltBody = "Congratulations, {$winner['full_name']}!\n\nYou are the winner of the auction for {$auction_details['item_name']}.\n\nFinal Price: R" . number_format($auction_details['final_price'], 2) . "\n\nPlease log in to your dashboard to complete the purchase process.\n\nThank you for participating in our auction.\nMomentum Auctions";

                        $mail->send();
                    }
                } catch (Exception $e) {
                    error_log('Failed to send winner notification email: ' . $e->getMessage());
                    // Don't block the UI for this, just log it.
                }

            } else {
                $_SESSION['error'] = $result['message'];
            }
            
            header("Location: manage_auction.php?id=" . $auctionId);
            exit;
        } catch (PDOException $e) {
            error_log("Mark sold error: " . $e->getMessage());
            $_SESSION['error'] = "Failed to mark as sold. Please try again.";
        }
    }
}

// ============================================ 
// FETCH AUCTION DATA
// ============================================ 
$auction = null;
$gallery_images = [];
$stats = ['total_bids' => 0, 'highest_bid' => 0, 'highest_bidder_name' => 'N/A'];
$time_status = ['is_expired' => false, 'remaining_text' => '', 'end_time' => null];

if ($auction_id) {
    try {
        // Fetch auction with calculated time status
        $stmt = $pdo->prepare("SELECT a.*, m.name as make FROM auctions a LEFT JOIN makes m ON a.make_id = m.id WHERE a.id = ?");
        $stmt->execute([$auction_id]);
        $auction = $stmt->fetch();
        
        if (!$auction) {
            $_SESSION['error'] = "Auction not found!";
            header('Location: admin_dashboard.php');
            exit;
        }
        
        // Process time status using DateTimeHelper
        $time_status = [
            'end_time' => null, 
            'start_time' => null,
            'is_active' => false, 
            'is_upcoming' => false, 
            'is_expired' => false, 
            'remaining_text' => 'N/A'
        ];

        if (!empty($auction['start_time']) && !empty($auction['end_time'])) {
            $time_status['end_time'] = $auction['end_time'];
            $time_status['start_time'] = $auction['start_time'];
            
            $now = new DateTime();
            $startDateTime = new DateTime($auction['start_time']);
            $endDateTime = new DateTime($auction['end_time']);

            $time_status['is_upcoming'] = ($now < $startDateTime);
            $time_status['is_expired'] = ($now >= $endDateTime);
            $time_status['is_active'] = ($now >= $startDateTime && $now < $endDateTime);
            
            if ($time_status['is_active'] || $time_status['is_upcoming']) {
                $targetTime = $time_status['is_upcoming'] ? $auction['start_time'] : $auction['end_time'];
                $remaining = DateTimeHelper::getTimeRemaining($targetTime);
                $time_status['remaining_text'] = "{$remaining['days']}d {$remaining['hours']}h {$remaining['minutes']}m {$remaining['seconds']}s";
            } else {
                $time_status['remaining_text'] = 'EXPIRED';
            }
        }
        
        // Fetch gallery images (limit to prevent memory issues)
        $stmt = $pdo->prepare(" 
            SELECT image_url 
            FROM auction_gallery 
            WHERE auction_id = ? 
            ORDER BY id ASC 
            LIMIT 20
        ");
        $stmt->execute([$auction_id]);
        $gallery_images = $stmt->fetchAll(PDO::FETCH_COLUMN);
        
        // Fetch stats efficiently
        $stmt = $pdo->prepare(" 
            SELECT 
                COUNT(*) as total_bids,
                COALESCE(MAX(bid_amount), 0) as highest_bid,
                (SELECT bidder_name FROM bids WHERE auction_id = ? ORDER BY bid_amount DESC LIMIT 1) as highest_bidder_name
            FROM bids 
            WHERE auction_id = ?
        ");
        $stmt->execute([$auction_id, $auction_id]);
        $stats = $stmt->fetch();
        
    } catch (PDOException $e) {
        error_log("Database error in manage_auction.php: " . $e->getMessage());
        $_SESSION['error'] = "Database error occurred.";
        header('Location: admin_dashboard.php');
        exit;
    }
}

// Fetch users for winner selection (exclude bots and admins)
try {
    $users = $pdo->query(" 
        SELECT id, full_name 
        FROM users 
        WHERE role = 'user' 
        AND status = 'active'
        ORDER BY full_name
    ")->fetchAll();
} catch (PDOException $e) {
    error_log("Error fetching users: " . $e->getMessage());
    $users = [];
}

// Popular vehicle makes
$popular_makes = [
    'Toyota', 'Volkswagen', 'Ford', 'BMW', 'Mercedes-Benz', 'Audi', 
    'Nissan', 'Hyundai', 'Kia', 'Chevrolet', 'Mazda', 'Honda', 
    'Renault', 'Isuzu', 'Suzuki', 'Volvo', 'Land Rover', 'Jeep',
    'Mitsubishi', 'Subaru', 'Peugeot', 'Opel', 'Mahindra', 'GWM'
];

// ============================================ 
// HELPER FUNCTIONS
// ============================================ 
function formatCurrency($amount) {
    return 'R' . number_format((float)$amount, 2);
}

function escapeHtml($text) {
    return htmlspecialchars($text ?? '', ENT_QUOTES, 'UTF-8');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Auction - <?= escapeHtml($auction['item_name'] ?? 'New Auction') ?></title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
</head>
<body>
    <?php include 'live_ticker.php'; ?>
    <?php include __DIR__ . '/nav.php'; ?>

    <div class="container">
        <div class="page-header">
            <h1 class="page-title">
                <?= $auction ? 'Edit: ' . escapeHtml($auction['item_name']) : 'Create New Auction' ?>
            </h1>
            <a href="admin_dashboard.php" class="btn btn-primary">
                <i class="fas fa-arrow-left"></i> Back
            </a>
        </div>

        <?php if (isset($_SESSION['message'])): ?>
            <div class="alert alert-success">
                <i class="fas fa-check-circle"></i>
                <?= escapeHtml($_SESSION['message']); unset($_SESSION['message']); ?>
            </div>
        <?php endif; ?>
        
        <?php if (isset($_SESSION['error'])): ?>
            <div class="alert alert-error">
                <i class="fas fa-exclamation-circle"></i>
                <?= escapeHtml($_SESSION['error']); unset($_SESSION['error']); ?>
            </div>
        <?php endif; ?>

        <div class="form-container">
            <!-- Main Form -->
            <div>
                <div class="form-card">
                    <h2><i class="fas fa-edit"></i> Auction Details</h2>
                    <form action="process_auction.php" method="POST" enctype="multipart/form-data">
                        <input type="hidden" name="action" value="<?= $auction ? 'update' : 'create' ?>">
                        <input type="hidden" name="auction_id" value="<?= $auction['id'] ?? '' ?>">

                        <div class="form-grid">
                            <div class="form-group">
                                <label><i class="fas fa-industry"></i> Make/Manufacturer *</label>
                                <input type="text" name="make" list="makes-list" 
                                       value="<?= escapeHtml($auction['make'] ?? '') ?>" 
                                       required placeholder="e.g., Toyota">
                                <datalist id="makes-list">
                                    <?php foreach($popular_makes as $make): ?>
                                        <option value="<?= escapeHtml($make) ?>">
                                    <?php endforeach; ?>
                                </datalist>
                            </div>

                            <div class="form-group">
                                <label><i class="fas fa-car"></i> Model *</label>
                                <input type="text" name="item_name" 
                                       value="<?= escapeHtml($auction['item_name'] ?? '') ?>" 
                                       required placeholder="e.g., Corolla 1.8">
                            </div>
                        </div>

                        <div class="form-group">
                            <label><i class="fas fa-align-left"></i> Description *</label>
                            <textarea name="description" required><?= escapeHtml($auction['description'] ?? '') ?></textarea>
                        </div>

                        <div class="form-grid">
                            <div class="form-group">
                                <label><i class="fas fa-dollar-sign"></i> Starting Price (R) *</label>
                                <input type="number" name="start_price" step="0.01" 
                                       value="<?= $auction['start_price'] ?? '' ?>" required>
                            </div>

                            <div class="form-group">
                                <label><i class="fas fa-plus"></i> Minimum Increment (R)</label>
                                <input type="number" name="min_increment" step="0.01" 
                                       value="<?= $auction['min_increment'] ?? '500' ?>">
                            </div>

                            <div class="form-group">
                                <label><i class="fas fa-calendar"></i> Year</label>
                                <input type="number" name="year" 
                                       value="<?= $auction['year'] ?? '' ?>" 
                                       min="1900" max="<?= date('Y') + 1 ?>">
                            </div>

                            <div class="form-group">
                                <label><i class="fas fa-tachometer-alt"></i> Mileage (km)</label>
                                <input type="number" name="mileage" 
                                       value="<?= $auction['mileage'] ?? '' ?>">
                            </div>

                            <div class="form-group">
                                <label><i class="fas fa-gas-pump"></i> Fuel Type</label>
                                <select name="fuel_type">
                                    <option value="">Select</option>
                                    <option value="petrol" <?= ($auction['fuel_type'] ?? '') == 'petrol' ? 'selected' : '' ?>>Petrol</option>
                                    <option value="diesel" <?= ($auction['fuel_type'] ?? '') == 'diesel' ? 'selected' : '' ?>>Diesel</option>
                                    <option value="electric" <?= ($auction['fuel_type'] ?? '') == 'electric' ? 'selected' : '' ?>>Electric</option>
                                    <option value="hybrid" <?= ($auction['fuel_type'] ?? '') == 'hybrid' ? 'selected' : '' ?>>Hybrid</option>
                                </select>
                            </div>

                            <div class="form-group">
                                <label><i class="fas fa-cog"></i> Transmission</label>
                                <select name="transmission">
                                    <option value="">Select</option>
                                    <option value="manual" <?= ($auction['transmission'] ?? '') == 'manual' ? 'selected' : '' ?>>Manual</option>
                                    <option value="automatic" <?= ($auction['transmission'] ?? '') == 'automatic' ? 'selected' : '' ?>>Automatic</option>
                                </select>
                            </div>

                            <div class="form-group">
                                <label><i class="fas fa-palette"></i> Color</label>
                                <input type="text" name="color" 
                                       value="<?= escapeHtml($auction['color'] ?? '') ?>">
                            </div>

                            <div class="form-group">
                                <label><i class="fas fa-flag"></i> Status</label>
                                <select name="status">
                                    <option value="active" <?= ($auction['status'] ?? '') == 'active' ? 'selected' : '' ?>>Active</option>
                                    <option value="upcoming" <?= ($auction['status'] ?? '') == 'upcoming' ? 'selected' : '' ?>>Upcoming</option>
                                    <option value="closed" <?= ($auction['status'] ?? '') == 'closed' ? 'selected' : '' ?>>Closed</option>
                                </select>
                                <small>Upcoming can be set with no Start/End Time - just leave both blank below</small>
                            </div>
                        </div>

                        <div class="form-grid">
                            <div class="form-group">
                                <label><i class="fas fa-clock"></i> Start Time</label>
                                <input type="datetime-local" name="start_time"
                                       value="<?= DateTimeHelper::formatDateTime($auction['start_time'] ?? '', 'Y-m-d\TH:i') ?>">
                                <small>Leave empty for immediate start</small>
                            </div>

                            <div class="form-group">
                                <label><i class="fas fa-hourglass-end"></i> End Time</label>
                                <input type="datetime-local" name="end_time" 
                                       value="<?= DateTimeHelper::formatDateTime($auction['end_time'] ?? '', 'Y-m-d\TH:i') ?>">
                                <small>Leave empty for no time limit</small>
                            </div>
                        </div>

                        <div class="form-group">
                            <label><i class="fas fa-image"></i> Main Image <?= !$auction ? '*' : '(optional)' ?></label>
                            <input type="file" name="image" accept="image/*" <?= !$auction ? 'required' : '' ?> >
                            <?php if ($auction && $auction['image_url']): ?>
                                <img src="<?= escapeHtml($auction['image_url']) ?>" 
                                     style="max-width: 200px; margin-top: 10px; border-radius: 8px;">
                            <?php endif; ?>
                        </div>

                        <div class="form-group">
                            <label><i class="fas fa-images"></i> Gallery Images (Multiple)</label>
                            <input type="file" name="gallery[]" accept="image/*" multiple>
                        </div>

                        <button type="submit" class="btn btn-primary" style="width: 100%; margin-top: 20px; justify-content: center;">
                            <i class="fas fa-save"></i> <?= $auction ? 'Update Auction' : 'Create Auction' ?>
                        </button>
                    </form>
                </div>
            </div>

            <!-- Sidebar -->
            <div>
                <?php if ($auction_id): ?>
                    <!-- Timer Display -->
                    <?php if ($time_status['end_time']): ?>
                    <div class="timer-display <?= $time_status['is_expired'] ? 'timer-expired' : '' ?>" id="timerCard">
                        <h3>
                            <i class="fas fa-<?= $time_status['is_expired'] ? 'times-circle' : 'clock' ?>"></i> 
                            <?= $time_status['is_expired'] ? 'Auction Ended' : 'Time Remaining' ?>
                        </h3>
                        <div class="timer-value" id="countdown">
                            <?= $time_status['is_expired'] ? 'EXPIRED' : $time_status['remaining_text'] ?>
                        </div>
                        <?php if(!$time_status['is_expired']): ?>
                        <small style="color: #856404; margin-top: 10px; display: block;">
                            Ends: <?= DateTimeHelper::formatDateTime($time_status['end_time']) ?>
                        </small>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>

                    <!-- Stats Card -->
                    <div class="stats-card">
                        <h2><i class="fas fa-chart-bar"></i> Auction Stats</h2>
                        <div class="stat-item">
                            <div class="stat-value"><?= formatCurrency($stats['highest_bid']) ?></div>
                            <div class="stat-label">Highest Bid</div>
                        </div>
                        <div class="stat-item">
                            <div class="stat-value"><?= $stats['total_bids'] ?></div>
                            <div class="stat-label">Total Bids</div>
                        </div>
                        <div class="stat-item">
                            <div class="stat-value"><?= escapeHtml($stats['highest_bidder_name'] ?? 'N/A') ?></div>
                            <div class="stat-label">Highest Bidder</div>
                        </div>
                    </div>

                    <!-- Mark as Sold Section -->
                    <?php if ($auction && $auction['status'] !== 'closed'): ?>
                    <div class="stats-card">
                        <h2><i class="fas fa-check-circle"></i> Mark as Sold</h2>
                        <form method="POST">
                            <p style="margin-bottom: 15px; color: var(--gray);">
                                Close this auction and record the winner. The highest bid will be the sale price.
                            </p>
                            
                            <div class="form-group">
                                <label>Select Winner *</label>
                                <select name="winner_id" required>
                                    <option value="">-- Select User --</option>
                                    <?php foreach($users as $u): ?>
                                        <option value="<?= $u['id'] ?>">
                                            <?= escapeHtml($u['full_name']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <input type="hidden" name="auction_id" value="<?= $auction['id'] ?>">
                            <button type="submit" name="mark_sold" class="btn btn-success" 
                                    style="width: 100%; justify-content: center;">
                                <i class="fas fa-trophy"></i> Confirm Sale
                            </button>
                            <small style="color: var(--danger); display: block; margin-top: 10px; text-align: center;">
                                ⚠️ This action cannot be undone!
                            </small>
                        </form>
                    </div>
                    <?php elseif ($auction && $auction['status'] === 'closed'): ?>
                    <div class="alert alert-success">
                        <i class="fas fa-check-circle"></i>
                        <div>
                            <strong>Auction Closed</strong><br>
                            Sold to: <?= escapeHtml($auction['sold_to']) ?><br>
                            Date: <?= date('M d, Y', strtotime($auction['sold_date'])) ?>
                        </div>
                    </div>
                    <?php endif; ?>

                    <!-- Gallery Images -->
                    <?php if (!empty($gallery_images)): ?>
                    <div class="stats-card">
                        <h2><i class="fas fa-images"></i> Gallery (<?= count($gallery_images) ?>)</h2>
                        <div class="gallery-grid">
                            <?php foreach($gallery_images as $img): ?>
                                <div class="gallery-item">
                                    <img src="<?= escapeHtml($img) ?>" alt="Gallery">
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <script>
    <?php if ($auction && ($time_status['is_active'] || $time_status['is_upcoming'] || $time_status['is_expired'])): ?>
        const auctionEndTime = new Date("<?= htmlspecialchars($auction['end_time']) ?>").getTime();
        const auctionStartTime = new Date("<?= htmlspecialchars($auction['start_time']) ?>").getTime();
        const countdownElement = document.getElementById('countdown');
        const timerCard = document.getElementById('timerCard');
        
        function updateCountdown() {
            const now = new Date().getTime();
            let distance;
            let labelText = '';
            let labelIcon = '';
            let isExpired = false;

            if (now < auctionStartTime) { // Upcoming
                distance = auctionStartTime - now;
                labelText = 'Starts In';
                labelIcon = 'clock';
                timerCard.classList.remove('timer-expired'); // Ensure no expired class
            } else if (now < auctionEndTime) { // Active
                distance = auctionEndTime - now;
                labelText = 'Time Remaining';
                labelIcon = 'hourglass-half';
                timerCard.classList.remove('timer-expired'); // Ensure no expired class
            } else { // Expired
                distance = 0;
                labelText = 'Auction Ended';
                labelIcon = 'times-circle';
                isExpired = true;
                timerCard.classList.add('timer-expired');
                countdownElement.innerHTML = 'EXPIRED';
                clearInterval(countdownInterval);
                return;
            }
            
            const days = Math.floor(distance / (1000 * 60 * 60 * 24));
            const hours = Math.floor((distance % (1000 * 60 * 60 * 24)) / (1000 * 60 * 60));
            const minutes = Math.floor((distance % (1000 * 60 * 60)) / (1000 * 60));
            const seconds = Math.floor((distance % (1000 * 60)) / 1000);
            
            let timeText = '';
            if (days > 0) {
                timeText += days + "d ";
            }
            timeText += `${hours.toString().padStart(2, '0')}h ${minutes.toString().padStart(2, '0')}m ${seconds.toString().padStart(2, '0')}s`;
            
            countdownElement.innerHTML = timeText;
            timerCard.querySelector('h3').innerHTML = `<i class="fas fa-${labelIcon}"></i> ${labelText}`;
        }
        
        updateCountdown();
        const countdownInterval = setInterval(updateCountdown, 1000);
    <?php endif; ?>
    </script>
</body>
</html>
