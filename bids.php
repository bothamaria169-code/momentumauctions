<?php
session_start();
require_once __DIR__ . '/seo.php';
require 'config.php';

// Check if user is admin
if(!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'admin') {
    header('Location: login.php');
    exit;
}

// Get filter parameters
$search = $_GET['search'] ?? '';
$auction_id = $_GET['auction_id'] ?? '';
$user_id = $_GET['user_id'] ?? '';
$status = $_GET['status'] ?? '';
$start_date = $_GET['start_date'] ?? '';
$end_date = $_GET['end_date'] ?? '';

// Build query
$query = "
    SELECT 
        b.*,
        a.item_name,
        a.image_url,
        a.status as auction_status,
        a.is_sold,
        u.full_name as user_full_name,
        u.email as user_email
    FROM bids b 
    LEFT JOIN auctions a ON b.auction_id = a.id 
    LEFT JOIN users u ON b.user_id = u.id 
    WHERE 1=1
";

$params = [];

if(!empty($search)) {
    $query .= " AND (a.item_name LIKE ? OR u.full_name LIKE ? OR u.email LIKE ?)";
    $searchTerm = "%$search%";
    $params = array_merge($params, [$searchTerm, $searchTerm, $searchTerm]);
}

if(!empty($auction_id)) {
    $query .= " AND b.auction_id = ?";
    $params[] = $auction_id;
}

if(!empty($user_id)) {
    $query .= " AND b.user_id = ?";
    $params[] = $user_id;
}

if(!empty($start_date)) {
    $query .= " AND DATE(b.bid_time) >= ?";
    $params[] = $start_date;
}

if(!empty($end_date)) {
    $query .= " AND DATE(b.bid_time) <= ?";
    $params[] = $end_date;
}

// Status filter
if(!empty($status)) {
    switch($status) {
        case 'winning':
            $query .= " AND b.bid_amount = (SELECT MAX(bid_amount) FROM bids b2 WHERE b2.auction_id = b.auction_id)";
            break;
        case 'outbid':
            $query .= " AND b.bid_amount < (SELECT MAX(bid_amount) FROM bids b2 WHERE b2.auction_id = b.auction_id)";
            break;
        case 'auction_closed':
            $query .= " AND a.status = 'closed'";
            break;
        case 'auction_active':
            $query .= " AND a.status = 'active'";
            break;
    }
}

$query .= " ORDER BY b.bid_time DESC";

$stmt = $pdo->prepare($query);
$stmt->execute($params);
$bids = $stmt->fetchAll();

// Get statistics
$stmt = $pdo->query("SELECT COUNT(*) as total FROM bids");
$totalBids = $stmt->fetch()['total'];

$stmt = $pdo->query("SELECT COUNT(DISTINCT user_id) as unique_bidders FROM bids");
$uniqueBidders = $stmt->fetch()['unique_bidders'];

$stmt = $pdo->query("SELECT SUM(bid_amount) as total_value FROM bids");
$totalValue = $stmt->fetch()['total_value'];

$stmt = $pdo->query("SELECT AVG(bid_amount) as avg_bid FROM bids");
$avgBid = $stmt->fetch()['avg_bid'];

// Get auctions for filter dropdown
$stmt = $pdo->query("SELECT id, item_name FROM auctions ORDER BY item_name");
$auctions = $stmt->fetchAll();

// Get users for filter dropdown
$stmt = $pdo->query("SELECT id, full_name FROM users WHERE role != 'bot' ORDER BY full_name");
$users = $stmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<?php seo_head([
    'title'   => 'My Bids',
    'noindex' => true,
]); ?>

    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
</head>
<body>
    <?php include 'live_ticker.php'; ?>
    <!-- Navigation -->
    <?php include __DIR__ . '/nav.php'; ?>

    <div class="container">
        <!-- Alert Box -->
        <div id="alertBox" class="alert"></div>

        <!-- Page Header -->
        <div class="page-header">
            <h1 class="page-title">
                <i class="fas fa-gavel"></i>
                Manage Bids
            </h1>
            <div class="export-buttons">
                <button class="btn btn-secondary" onclick="exportToCSV()">
                    <i class="fas fa-download"></i> Export CSV
                </button>
                <button class="btn btn-secondary" onclick="exportToExcel()">
                    <i class="fas fa-file-excel"></i> Export Excel
                </button>
            </div>
        </div>

        <!-- Statistics -->
        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-number"><?= $totalBids ?></div>
                <div class="stat-label">Total Bids</div>
            </div>
            <div class="stat-card">
                <div class="stat-number"><?= $uniqueBidders ?></div>
                <div class="stat-label">Unique Bidders</div>
            </div>
            <div class="stat-card">
                <div class="stat-number">R<?= number_format($totalValue, 2) ?></div>
                <div class="stat-label">Total Bid Value</div>
            </div>
            <div class="stat-card">
                <div class="stat-number">R<?= number_format($avgBid, 2) ?></div>
                <div class="stat-label">Average Bid</div>
            </div>
        </div>

        <!-- Filters -->
        <div class="filters-card">
            <form id="filterForm" method="GET">
                <div class="filters-grid">
                    <div class="filter-group">
                        <label><i class="fas fa-search"></i> Search</label>
                        <input type="text" 
                               name="search" 
                               placeholder="Search by bidder, vehicle or email..."
                               value="<?= htmlspecialchars($search) ?>">
                    </div>
                    
                    <div class="filter-group">
                        <label><i class="fas fa-car"></i> Auction</label>
                        <select name="auction_id">
                            <option value="">All Auctions</option>
                            <?php foreach($auctions as $auction): ?>
                                <option value="<?= $auction['id'] ?>" <?= $auction_id == $auction['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($auction['item_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div class="filter-group">
                        <label><i class="fas fa-user"></i> Bidder</label>
                        <select name="user_id">
                            <option value="">All Bidders</option>
                            <?php foreach($users as $user): ?>
                                <option value="<?= $user['id'] ?>" <?= $user_id == $user['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($user['full_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div class="filter-group">
                        <label><i class="fas fa-filter"></i> Status</label>
                        <select name="status">
                            <option value="">All Bids</option>
                            <option value="winning" <?= $status === 'winning' ? 'selected' : '' ?>>Winning Bids</option>
                            <option value="outbid" <?= $status === 'outbid' ? 'selected' : '' ?>>Outbid Bids</option>
                            <option value="auction_active" <?= $status === 'auction_active' ? 'selected' : '' ?>>Active Auctions</option>
                            <option value="auction_closed" <?= $status === 'auction_closed' ? 'selected' : '' ?>>Closed Auctions</option>
                        </select>
                    </div>
                    
                    <div class="filter-group">
                        <label><i class="fas fa-calendar"></i> Start Date</label>
                        <input type="date" name="start_date" value="<?= htmlspecialchars($start_date) ?>">
                    </div>
                    
                    <div class="filter-group">
                        <label><i class="fas fa-calendar"></i> End Date</label>
                        <input type="date" name="end_date" value="<?= htmlspecialchars($end_date) ?>">
                    </div>
                    
                    <div class="filter-group">
                        <button type="submit" class="btn btn-primary">
                            <i class="fas fa-filter"></i> Apply Filters
                        </button>
                        <a href="bids.php" class="btn btn-secondary" style="margin-top: 10px;">
                            <i class="fas fa-redo"></i> Clear Filters
                        </a>
                    </div>
                </div>
            </form>
        </div>

        <!-- Bids Table -->
        <div class="bids-card">
            <table>
                <thead>
                    <tr>
                        <th>Bid Details</th>
                        <th>Bidder</th>
                        <th>Auction</th>
                        <th>Status</th>
                        <th>Time</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach($bids as $bid): 
                        $bidTime = date('M d, Y H:i:s', strtotime($bid['bid_time']));
                        $timeAgo = time_elapsed_string($bid['bid_time']);
                        $bidderInitials = substr($bid['bidder_name'], 0, 2);
                        
                        // Determine status
                        $statusClass = '';
                        $statusText = '';
                        
                        if($bid['auction_status'] === 'closed') {
                            $statusClass = 'status-auction-closed';
                            $statusText = 'Auction Closed';
                        } else {
                            // Check if this is the winning bid
                            $checkWinningStmt = $pdo->prepare("
                                SELECT MAX(bid_amount) as max_bid 
                                FROM bids 
                                WHERE auction_id = ?
                            ");
                            $checkWinningStmt->execute([$bid['auction_id']]);
                            $maxBid = $checkWinningStmt->fetch()['max_bid'];
                            
                            if($bid['bid_amount'] == $maxBid) {
                                $statusClass = 'status-winning';
                                $statusText = 'Winning Bid';
                            } else {
                                $statusClass = 'status-outbid';
                                $statusText = 'Outbid';
                            }
                        }
                    ?>
                    <tr>
                        <td>
                            <div class="bid-info">
                                <div class="bid-amount">R<?= number_format($bid['bid_amount'], 2) ?></div>
                                <div class="bid-time">Bid ID: <?= $bid['id'] ?></div>
                            </div>
                        </td>
                        <td>
                            <div class="bidder-info">
                                <div class="bidder-avatar"><?= strtoupper(substr($bid['user_full_name'], 0, 2)) ?></div>
                                <div class="bidder-details">
                                    <div class="bidder-name"><?= htmlspecialchars($bid['bidder_name']) ?></div>
                                    <div class="bidder-email"><?= htmlspecialchars($bid['user_email']) ?></div>
                                </div>
                            </div>
                        </td>
                        <td>
                            <div class="auction-info">
                                <?php if(!empty($bid['image_url'])): ?>
                                    <img src="<?= htmlspecialchars($bid['image_url']) ?>" alt="Vehicle" class="auction-image">
                                <?php else: ?>
                                    <div class="auction-image" style="background: #f0f0f0; display: flex; align-items: center; justify-content: center; color: #999; font-size: 12px;">
                                        No Image
                                    </div>
                                <?php endif; ?>
                                <div class="auction-details">
                                    <div class="auction-name"><?= htmlspecialchars($bid['item_name']) ?></div>
                                    <div style="color: var(--gray); font-size: 13px;">Auction ID: <?= $bid['auction_id'] ?></div>
                                </div>
                            </div>
                        </td>
                        <td>
                            <span class="status-badge <?= $statusClass ?>">
                                <?= $statusText ?>
                            </span>
                        </td>
                        <td>
                            <div style="display: flex; flex-direction: column; gap: 3px;">
                                <div style="font-weight: 600;"><?= $bidTime ?></div>
                                <div style="color: var(--gray); font-size: 13px;"><?= $timeAgo ?></div>
                            </div>
                        </td>
                        <td>
                            <div style="display: flex; gap: 5px;">
                                <a href="auction.php?id=<?= $bid['auction_id'] ?>" class="btn btn-small btn-secondary" target="_blank">
                                    <i class="fas fa-eye"></i> View Auction
                                </a>
                                <?php if($bid['auction_status'] === 'active' && $statusClass === 'status-winning'): ?>
                                    <button class="btn btn-small btn-primary" onclick="assignWinner(<?= $bid['auction_id'] ?>, <?= $bid['user_id'] ?>)">
                                        <i class="fas fa-trophy"></i> Assign Winner
                                    </button>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    
                    <?php if(empty($bids)): ?>
                    <tr>
                        <td colspan="6" style="text-align: center; padding: 40px;">
                            <div style="font-size: 48px; color: #ddd; margin-bottom: 20px;">
                                <i class="fas fa-gavel"></i>
                            </div>
                            <h3 style="color: var(--secondary); margin-bottom: 10px;">No Bids Found</h3>
                            <p style="color: var(--gray);">Try adjusting your search filters.</p>
                        </td>
                    </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <script>
        // Show alert
        function showAlert(type, message, duration = 5000) {
            const alertBox = document.getElementById('alertBox');
            alertBox.className = `alert alert-${type} show`;
            alertBox.innerHTML = `
                <i class="fas fa-${type === 'success' ? 'check-circle' : 'exclamation-circle'}"></i>
                <span>${message}</span>
            `;
            
            if(duration > 0) {
                setTimeout(() => {
                    alertBox.classList.remove('show');
                }, duration);
            }
        }

        // Assign winner
        async function assignWinner(auctionId, userId) {
            if(confirm('Are you sure you want to assign this bidder as the winner and close the auction?')) {
                const formData = new FormData();
                formData.append('action', 'assign_winner');
                formData.append('auction_id', auctionId);
                formData.append('user_id', userId);
                
                try {
                    const response = await fetch('process_bids.php', {
                        method: 'POST',
                        body: formData
                    });
                    
                    const result = await response.json();
                    
                    if(result.success) {
                        showAlert('success', result.message);
                        setTimeout(() => location.reload(), 2000);
                    } else {
                        showAlert('error', result.message);
                    }
                } catch(error) {
                    showAlert('error', 'An error occurred. Please try again.');
                }
            }
        }

        // Export to CSV
        function exportToCSV() {
            const params = new URLSearchParams(window.location.search);
            window.open(`export_bids.php?format=csv&${params.toString()}`, '_blank');
        }

        // Export to Excel
        function exportToExcel() {
            const params = new URLSearchParams(window.location.search);
            window.open(`export_bids.php?format=excel&${params.toString()}`, '_blank');
        }

        // Check for URL parameters
        const urlParams = new URLSearchParams(window.location.search);
        if(urlParams.get('message')) {
            showAlert('success', urlParams.get('message'));
        }
    </script>
</body>
</html>
<?php
// Helper function for time ago
function time_elapsed_string($datetime, $full = false) {
    $now = new DateTime;
    $ago = new DateTime($datetime);
    $diff = $now->diff($ago);

    $diff->w = floor($diff->d / 7);
    $diff->d -= $diff->w * 7;

    $string = array(
        'y' => 'year',
        'm' => 'month',
        'w' => 'week',
        'd' => 'day',
        'h' => 'hour',
        'i' => 'minute',
        's' => 'second',
    );
    
    foreach ($string as $k => &$v) {
        if ($diff->$k) {
            $v = $diff->$k . ' ' . $v . ($diff->$k > 1 ? 's' : '');
        } else {
            unset($string[$k]);
        }
    }

    if (!$full) $string = array_slice($string, 0, 1);
    return $string ? implode(', ', $string) . ' ago' : 'just now';
}
?>