<?php
// NO OUTPUT BEFORE THIS LINE - Critical for header() redirects
session_start();
require 'config.php';
require_once 'classes/DateTimeHelper.php';

// ============================================ 
// GLOBAL ERROR HANDLER - Prevents WSOD
// ============================================ 
set_error_handler(function($errno, $errstr, $errfile, $errline) {
    error_log("PHP Error [$errno]: $errstr in $errfile on line $errline");
    return false;
});

set_exception_handler(function($e) {
    error_log("Uncaught Exception: " . $e->getMessage() . " in " . $e->getFile() . " on line " . $e->getLine());
    if (!headers_sent()) {
        http_response_code(500);
    }
    echo "<!DOCTYPE html><html><body><h1>System Error</h1><p>An error occurred. Please contact support.</p></body></html>";
    exit;
});

// ============================================ 
// AUTHENTICATION CHECK
// ============================================ 
if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'admin') {
    header('Location: login.php');
    exit;
}

$auction_id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

// ============================================ 
// MARK AS SOLD HANDLER - Bulletproof Version
// ============================================ 
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mark_sold'])) {
    $winnerId  = filter_input(INPUT_POST, 'winner_id', FILTER_VALIDATE_INT);
    $auctionId = filter_input(INPUT_POST, 'auction_id', FILTER_VALIDATE_INT);

    if (!$auctionId || !$winnerId) {
        $_SESSION['error'] = 'Invalid auction or winner ID.';
        header("Location: edit_auction.php?id=" . $auctionId);
        exit;
    }

    try {
        $pdo->beginTransaction();

        // 1. Verify auction exists and is not already sold
        $stmt = $pdo->prepare("
            SELECT id, status, is_sold 
            FROM auctions 
            WHERE id = ? 
            FOR UPDATE
        ");
        $stmt->execute([$auctionId]);
        $auction = $stmt->fetch();

        if (!$auction) {
            throw new Exception('Auction not found.');
        }

        if ($auction['is_sold'] == 1 || $auction['status'] === 'closed') {
            throw new Exception('Auction is already sold/closed.');
        }

        // 2. Get highest bid - MUST exist
        $stmt = $pdo->prepare("
            SELECT MAX(bid_amount) as highest_bid, user_id
            FROM bids 
            WHERE auction_id = ?
            GROUP BY auction_id
        ");
        $stmt->execute([$auctionId]);
        $bidData = $stmt->fetch();

        if (!$bidData || !$bidData['highest_bid']) {
            throw new Exception('No bids found. Cannot mark as sold without bids.');
        }

        $highestBid = $bidData['highest_bid'];

        // 3. Verify winner exists
        $stmt = $pdo->prepare("SELECT id FROM users WHERE id = ? AND role = 'user'");
        $stmt->execute([$winnerId]);
        if (!$stmt->fetch()) {
            throw new Exception('Selected winner does not exist or is not a valid user.');
        }

        // 4. Update auction - ALL required fields (matches your exact schema)
        $stmt = $pdo->prepare("
            UPDATE auctions
            SET 
                status = 'closed',
                is_sold = 1,
                sold_to_user_id = ?,
                sold_price = ?,
                final_price = ?,
                sold_date = NOW()
            WHERE id = ?
        ");
        $updated = $stmt->execute([$winnerId, $highestBid, $highestBid, $auctionId]);

        if (!$updated || $stmt->rowCount() === 0) {
            throw new Exception('Failed to update auction record.');
        }

        // 5. Insert win notification (matches your table structure)
        try {
            $stmt = $pdo->prepare("
                INSERT INTO user_win_notifications (user_id, auction_id, notified_at)
                VALUES (?, ?, NOW())
            ");
            $stmt->execute([$winnerId, $auctionId]);
        } catch (PDOException $e) {
            // Non-critical - log but don't fail the transaction
            error_log("Win notification insert failed (non-critical): " . $e->getMessage());
        }

        $pdo->commit();

        $_SESSION['message'] = 'Auction successfully marked as SOLD for ' . formatCurrency($highestBid) . '.';
        header("Location: edit_auction.php?id=" . $auctionId);
        exit;

    } catch (PDOException $e) {
        $pdo->rollBack();
        error_log("PDO Error marking sold: " . $e->getMessage());
        $_SESSION['error'] = 'Database error: ' . $e->getMessage();
        header("Location: edit_auction.php?id=" . $auctionId);
        exit;
        
    } catch (Exception $e) {
        $pdo->rollBack();
        error_log("Error marking sold: " . $e->getMessage());
        $_SESSION['error'] = $e->getMessage();
        header("Location: edit_auction.php?id=" . $auctionId);
        exit;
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
        $stmt = $pdo->prepare("
            SELECT a.*, m.name as make 
            FROM auctions a 
            LEFT JOIN makes m ON a.make_id = m.id 
            WHERE a.id = ?
        ");
        $stmt->execute([$auction_id]);
        $auction = $stmt->fetch();
        
        if (!$auction) {
            $_SESSION['error'] = "Auction not found!";
            header('Location: admin_dashboard.php');
            exit;
        }
        
        // Process time status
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
        
        // Fetch gallery images
        $stmt = $pdo->prepare("
            SELECT image_url 
            FROM auction_gallery 
            WHERE auction_id = ? 
            ORDER BY id ASC 
            LIMIT 20
        ");
        $stmt->execute([$auction_id]);
        $gallery_images = $stmt->fetchAll(PDO::FETCH_COLUMN);
        
        // Fetch stats
        $stats_stmt = $pdo->prepare("
            SELECT 
                COUNT(*) as total_bids, 
                COALESCE(MAX(bid_amount), 0) as highest_bid 
            FROM bids 
            WHERE auction_id = ?
        ");
        $stats_stmt->execute([$auction_id]);
        $stats = $stats_stmt->fetch();

        // Fetch highest bidder
        $bidder_stmt = $pdo->prepare("
            SELECT u.full_name 
            FROM bids b
            JOIN users u ON b.user_id = u.id
            WHERE b.auction_id = ?
            ORDER BY b.bid_amount DESC
            LIMIT 1
        ");
        $bidder_stmt->execute([$auction_id]);
        $stats['highest_bidder_name'] = $bidder_stmt->fetchColumn() ?: 'N/A';
        
    } catch (PDOException $e) {
        error_log("Database error in edit_auction.php: " . $e->getMessage());
        $_SESSION['error'] = "Database error occurred.";
        header('Location: admin_dashboard.php');
        exit;
    }
}

// Fetch users for winner selection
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

$isLocked = $auction && ($auction['is_sold'] == 1 || $auction['status'] === 'closed');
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

        <?php if ($isLocked): ?>
            <div class="locked-banner">
                <h3><i class="fas fa-lock"></i> Auction Locked</h3>
                <p>This auction has been marked as sold and can no longer be edited.</p>
            </div>
        <?php endif; ?>

        <div class="form-container">
            <div>
                <div class="form-card <?= $isLocked ? 'locked' : '' ?>">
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
                                <select name="status" <?= $isLocked ? 'disabled' : '' ?>>
                                    <option value="active" <?= ($auction['status'] ?? '') == 'active' ? 'selected' : '' ?>>Active</option>
                                    <option value="upcoming" <?= ($auction['status'] ?? '') == 'upcoming' ? 'selected' : '' ?>>Upcoming</option>
                                    <option value="closed" <?= ($auction['status'] ?? '') == 'closed' ? 'selected' : '' ?>>Closed</option>
                                </select>
                                <?php if ($isLocked): ?>
                                    <input type="hidden" name="status" value="<?= $auction['status'] ?>">
                                <?php endif; ?>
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
                            <input type="file" name="image" accept="image/*" <?= !$auction ? 'required' : '' ?>>
                            <?php if ($auction && $auction['image_url']): ?>
                                <img src="<?= escapeHtml($auction['image_url']) ?>" 
                                     style="max-width: 200px; margin-top: 10px; border-radius: 8px;">
                            <?php endif; ?>
                        </div>

                        <div class="form-group">
                            <label><i class="fas fa-images"></i> Gallery Images (Multiple)</label>
                            <input type="file" name="gallery[]" accept="image/*" multiple>
                        </div>

                        <button type="submit" class="btn btn-primary" style="width: 100%; margin-top: 20px; justify-content: center;" <?= $isLocked ? 'disabled' : '' ?>>
                            <i class="fas fa-save"></i> <?= $auction ? 'Update Auction' : 'Create Auction' ?>
                        </button>
                    </form>
                </div>
            </div>

            <div>
                <?php if ($auction_id): ?>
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

                    <?php if ($auction && !$isLocked): ?>
                        <?php if ($stats['total_bids'] > 0): ?>
                        <div class="stats-card">
                            <h2><i class="fas fa-check-circle"></i> Mark as Sold</h2>
                            <form method="POST" onsubmit="return confirm('Are you sure you want to mark this auction as SOLD? This action cannot be undone!');">
                                <p style="margin-bottom: 15px; color: var(--gray);">
                                    Close this auction and record the winner. The highest bid (<?= formatCurrency($stats['highest_bid']) ?>) will be the sale price.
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
                        <?php else: ?>
                        <div class="alert alert-warning">
                            <i class="fas fa-exclamation-triangle"></i>
                            <div>
                                <strong>No Bids Yet</strong><br>
                                Cannot mark as sold without bids.
                            </div>
                        </div>
                        <?php endif; ?>
                    <?php elseif ($auction && $isLocked): ?>
                    <div class="stats-card">
                        <h2><i class="fas fa-check-circle"></i> Sale Confirmed</h2>
                        <div class="stat-item" style="background: #d4edda;">
                            <div class="stat-value" style="color: var(--success);"><?= formatCurrency($auction['sold_price'] ?? 0) ?></div>
                            <div class="stat-label">Final Sale Price</div>
                        </div>
                        <?php if ($auction['sold_date']): ?>
                        <p style="text-align: center; color: var(--gray); margin-top: 15px;">
                            <i class="fas fa-calendar"></i> 
                            Sold on <?= date('F j, Y \a\t g:i A', strtotime($auction['sold_date'])) ?>
                        </p>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>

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

            if (now < auctionStartTime) {
                distance = auctionStartTime - now;
                labelText = 'Starts In';
                labelIcon = 'clock';
                timerCard.classList.remove('timer-expired');
            } else if (now < auctionEndTime) {
                distance = auctionEndTime - now;
                labelText = 'Time Remaining';
                labelIcon = 'hourglass-half';
                timerCard.classList.remove('timer-expired');
            } else {
                labelText = 'Auction Ended';
                labelIcon = 'times-circle';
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