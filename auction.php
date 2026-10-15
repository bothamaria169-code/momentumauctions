<?php
// ==================== INITIALIZATION ====================
session_start();
require 'config.php';
require_once __DIR__ . '/seo.php';
require_once 'classes/DateTimeHelper.php';

$auction_id = $_GET['id'] ?? null;
if (!$auction_id) {
    header('Location: auctions.php', true, 301);
    exit;
}

// Fetch auction (with make name, used for the Vehicle schema + page title)
$stmt = $pdo->prepare("
    SELECT a.*, m.name AS make_name
    FROM auctions a
    LEFT JOIN makes m ON m.id = a.make_id
    WHERE a.id = ?
");
$stmt->execute([$auction_id]);
$auction = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$auction) {
    // 301 rather than the default 302: tells Google the lot URL is gone
    // for good instead of leaving a soft 404 in the coverage report.
    $_SESSION['error'] = "Auction not found!";
    header('Location: auctions.php', true, 301);
    exit;
}

// ==================== DETERMINE AUCTION STATE (FIXED) ====================
$now = new DateTime();
$auctionStartTime = !empty($auction['start_time']) ? new DateTime($auction['start_time']) : null;
$auctionEndTime = !empty($auction['end_time']) ? new DateTime($auction['end_time']) : null;

// Initialize status flags
$isUpcoming = false;
$isActive = false;
$isExpired = false;
$isSold = (bool)$auction['is_sold'];

// CRITICAL: Check time-based status FIRST
if ($auctionStartTime && $auctionEndTime) {
    if ($now < $auctionStartTime) {
        $isUpcoming = true;
        $isActive = false;
        $isExpired = false;
    } elseif ($now >= $auctionStartTime && $now < $auctionEndTime) {
        $isUpcoming = false;
        $isActive = true;
        $isExpired = false;
    } else {
        $isUpcoming = false;
        $isActive = false;
        $isExpired = true;
    }
} else {
    // No time limits - rely on status field only
    if ($auction['status'] === 'upcoming' && !$isSold) {
        $isUpcoming = true;
    } elseif ($auction['status'] === 'active' && !$isSold) {
        $isActive = true;
    } elseif ($auction['status'] === 'closed' || $isSold) {
        $isExpired = true;
    }
}

// Override: If sold, always treat as closed
if ($isSold) {
    $isActive = false;
    $isExpired = true;
}

// FIXED: Final bidding permission logic
$canBid = ($isActive && !$isSold && $auction['status'] === 'active');

// Debug logging (remove in production)
error_log("Auction #{$auction_id} Status - Active: " . ($isActive ? 'YES' : 'NO') . 
          ", Expired: " . ($isExpired ? 'YES' : 'NO') . 
          ", CanBid: " . ($canBid ? 'YES' : 'NO') . 
          ", DB Status: {$auction['status']}");

// Determine if bidding should be allowed
$canBid = $isActive && !$isSold && $auction['status'] === 'active';

// Get highest bid
$stmt = $pdo->prepare("
    SELECT b.*, u.full_name 
    FROM bids b 
    LEFT JOIN users u ON b.user_id = u.id 
    WHERE auction_id = ? 
    ORDER BY bid_amount DESC 
    LIMIT 1
");
$stmt->execute([$auction_id]);
$highestBid = $stmt->fetch(PDO::FETCH_ASSOC);

// Get bid count
$stmt = $pdo->prepare("SELECT COUNT(*) as count FROM bids WHERE auction_id = ?");
$stmt->execute([$auction_id]);
$bidCount = $stmt->fetch(PDO::FETCH_ASSOC)['count'];

// Get recent bids (last 10)
$stmt = $pdo->prepare("
    SELECT b.*, u.full_name 
    FROM bids b 
    LEFT JOIN users u ON b.user_id = u.id 
    WHERE b.auction_id = ? 
    ORDER BY b.bid_time DESC 
    LIMIT 10
");
$stmt->execute([$auction_id]);
$recentBids = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Get gallery images
$stmt = $pdo->prepare("SELECT * FROM auction_gallery WHERE auction_id = ? ORDER BY id ASC");
$stmt->execute([$auction_id]);
$gallery_images = $stmt->fetchAll(PDO::FETCH_ASSOC);

$all_images = [];
if ($auction['image_url']) $all_images[] = $auction['image_url'];
foreach ($gallery_images as $img) $all_images[] = $img['image_url'];

$isLoggedIn = isset($_SESSION['user_id']);
$currentUserId = $_SESSION['user_id'] ?? null;
$userName = $_SESSION['user_name'] ?? '';
$userEmail = $_SESSION['user_email'] ?? '';
$userRole = $_SESSION['user_role'] ?? '';

$isWinning = false;
if ($isLoggedIn && $highestBid && $highestBid['user_id'] == $currentUserId) {
    $isWinning = true;
}

// Is this user registered to bid (registration deposit paid)?
$bidGate = $isLoggedIn
    ? canUserBid($pdo, (int)$currentUserId)
    : ['allowed' => false, 'status' => 'guest', 'reason' => 'Please log in to place a bid.'];
$isRegisteredBidder = $bidGate['allowed'];

$success_msg = $_SESSION['success'] ?? '';
$error_msg = $_SESSION['error'] ?? '';
unset($_SESSION['success'], $_SESSION['error']);

// Helper function for time elapsed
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

// ==================== SEO ====================
// A lot page is the most valuable URL on the site: it is the only page
// that can rank for "2019 Ford Ranger auction South Africa". Build the
// title and description from the vehicle's own data so every lot is
// unique, and emit Vehicle + Offer schema for the price rich result.

$seoYear  = !empty($auction['year']) ? (int)$auction['year'] : null;
$seoName  = trim((string)$auction['item_name']);
// Avoid "2019 2019 Ford Ranger" when the year is already in the name.
$seoLabel = ($seoYear && strpos($seoName, (string)$seoYear) === false)
    ? "$seoYear $seoName" : $seoName;

$seoCurrentBid = (float)($highestBid['bid_amount'] ?? $auction['start_price'] ?? 0);

if ($isSold) {
    $seoTitle = "$seoLabel — Sold at Auction | Momentum Auctions";
    $seoDesc  = "$seoLabel sold at Momentum Auctions for R"
              . number_format((float)($auction['sold_price'] ?: $seoCurrentBid), 0, '.', ' ')
              . '. See similar bank-repossessed vehicles on auction now.';
} elseif ($isUpcoming) {
    $seoTitle = "$seoLabel — Upcoming Auction Lot | Momentum Auctions";
    $seoDesc  = "$seoLabel goes under the hammer soon at Momentum Auctions. Opening bid R"
              . number_format((float)$auction['start_price'], 0, '.', ' ')
              . '. Register free to bid from anywhere in South Africa, Botswana or Zimbabwe.';
} else {
    $seoTitle = "$seoLabel for Sale at Auction | Momentum Auctions";
    $seoDesc  = "Bid on this $seoLabel at Momentum Auctions. Current bid R"
              . number_format($seoCurrentBid, 0, '.', ' ')
              . ($auction['mileage'] ? ', ' . number_format((float)$auction['mileage'], 0, '.', ' ') . ' km' : '')
              . ($auction['transmission'] ? ', ' . $auction['transmission'] : '')
              . '. Delivery across South Africa and SADC.';
}

$seoSchema = [
    seo_vehicle_schema($auction, $auction['make_name'] ?? null, $seoCurrentBid),
    seo_breadcrumbs([
        ['name' => 'Live Auctions', 'url' => 'auctions.php'],
        ['name' => $seoLabel,       'url' => 'auction.php?id=' . (int)$auction['id']],
    ]),
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<?php seo_head([
    'title'       => $seoTitle,
    'title_raw'   => true,
    'description' => $seoDesc,
    'canonical'   => 'auction.php?id=' . (int)$auction['id'],
    'image'       => !empty($auction['image_url']) ? seo_url($auction['image_url']) : SEO_OG_IMAGE,
    'type'        => 'product',
    'schema'      => $seoSchema,
]); ?>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
</head>
<body>
    <!-- NAVIGATION -->
    <?php include __DIR__ . '/nav.php'; ?>

    <div class="container">
        <!-- Page Header -->
        <div class="page-header">
            <h1 class="page-title">
                <?= htmlspecialchars($auction['item_name']) ?>
                <span class="auction-id">ID: <?= $auction['id'] ?></span>
                <?php if($isSold): ?>
                    <span style="background: #28a745; color: white; padding: 4px 10px; border-radius: 20px; font-size: 14px;">
                        <i class="fas fa-check"></i> Sold
                    </span>
                <?php elseif($isExpired): ?>
                    <span style="background: #dc3545; color: white; padding: 4px 10px; border-radius: 20px; font-size: 14px;">
                        <i class="fas fa-ban"></i> Closed
                    </span>
                <?php elseif($isUpcoming): ?>
                    <span style="background: #17a2b8; color: white; padding: 4px 10px; border-radius: 20px; font-size: 14px;">
                        <i class="fas fa-clock"></i> Upcoming
                    </span>
                <?php else: ?>
                    <span style="background: #28a745; color: white; padding: 4px 10px; border-radius: 20px; font-size: 14px;">
                        <i class="fas fa-circle"></i> Live
                    </span>
                <?php endif; ?>
            </h1>
            <p style="color: #666;">
                <i class="fas fa-map-marker-alt"></i> Johannesburg, South Africa
            </p>
        </div>

        <!-- Display Messages -->
        <?php if($success_msg): ?>
            <div class="alert alert-success">
                <i class="fas fa-check-circle"></i> <?= htmlspecialchars($success_msg) ?>
            </div>
        <?php endif; ?>
        
        <?php if($error_msg): ?>
            <div class="alert alert-error">
                <i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($error_msg) ?>
            </div>
        <?php endif; ?>
        
        <!-- Auction Status Banner -->
        <div class="status-banner <?= $isUpcoming ? 'upcoming' : ($isExpired ? 'expired' : '') ?>" id="statusBanner">
            <div class="status-item">
                <span class="status-label" id="timeLabel">
                    <?php if($isUpcoming): ?>
                        <i class="fas fa-clock"></i> Starts In
                    <?php elseif($isExpired): ?>
                        <i class="fas fa-times-circle"></i> Auction Ended
                    <?php else: ?>
                        <i class="fas fa-hourglass-half"></i> Time Remaining
                    <?php endif; ?>
                </span>
                <span class="status-value timer" id="auctionTimer">
                    <?php if($auctionStartTime && $auctionEndTime): ?>
                        Loading...
                    <?php else: ?>
                        No Time Limit
                    <?php endif; ?>
                </span>
            </div>
            
            <div class="status-item">
                <span class="status-label">Current Highest Bid</span>
                <span class="status-value bid-amount" id="highestBid">
                    R<?= number_format($highestBid['bid_amount'] ?? $auction['start_price'], 2) ?>
                </span>
                <div style="font-size: 14px; opacity: 0.9; margin-top: 5px;">
                    <i class="fas fa-gavel"></i> <span id="bidCount"><?= $bidCount ?></span> Bids
                    <?php if($highestBid): ?>
                        | <i class="fas fa-user"></i> <?= htmlspecialchars($highestBid['full_name'] ?? 'Anonymous') ?>
                    <?php endif; ?>
                </div>
            </div>
            
            <?php if($auction['buy_now_price'] && $auction['allow_buy_now'] && $canBid): ?>
            <div class="status-item">
                <button onclick="buyNow()" class="buy-now-btn">
                    <i class="fas fa-bolt"></i> Buy Now R<?= number_format($auction['buy_now_price'], 0) ?>
                </button>
            </div>
            <?php endif; ?>
        </div>

        <!-- Gallery -->
        <div class="gallery-container">
            <?php if(!empty($all_images)): ?>
                <img src="<?= htmlspecialchars($all_images[0]) ?>" alt="<?= htmlspecialchars($auction['item_name']) ?>" class="main-image" id="mainImage" onerror="this.onerror=null; this.src='no-image.svg';">
                <?php if(count($all_images) > 1): ?>
                    <div class="thumbnail-grid">
                        <?php foreach($all_images as $index => $img): ?>
                            <img src="<?= htmlspecialchars($img) ?>"
                                 class="thumbnail <?= $index === 0 ? 'active' : '' ?>"
                                 onclick="setMainImage(<?= $index ?>)"
                                 alt="Thumbnail <?= $index + 1 ?>"
                                 onerror="this.onerror=null; this.src='no-image.svg';">
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            <?php else: ?>
                <div style="height: 300px; background: #f0f0f0; display: flex; align-items: center; justify-content: center; color: #999;">
                    <i class="fas fa-car" style="font-size: 64px;"></i>
                </div>
            <?php endif; ?>
        </div>

        <!-- Bid Form -->
        <?php if($canBid): ?>
        <div class="bid-card">
            <h2 class="card-title"><i class="fas fa-dollar-sign"></i> Place Your Bid</h2>
            
            <?php if($isLoggedIn && !$isRegisteredBidder): ?>
                <!-- Logged in but not registered to bid -->
                <div style="text-align:center;padding:8px 4px;">
                    <div style="font-size:40px;color:#e0a800;margin-bottom:12px;">
                        <i class="fas fa-lock"></i>
                    </div>
                    <h3 style="color:#1a1a2e;margin-bottom:10px;font-size:19px;">
                        <?= $bidGate['status'] === 'suspended' ? 'Bidding unavailable' : 'Register to start bidding' ?>
                    </h3>
                    <p style="color:#666;font-size:15px;line-height:1.6;margin-bottom:18px;">
                        <?= htmlspecialchars($bidGate['reason']) ?>
                    </p>
                    <?php if($bidGate['status'] !== 'suspended'): ?>
                        <div style="background:#fffdf5;border:1px solid #ffe8a1;border-radius:10px;padding:16px;margin-bottom:20px;text-align:left;">
                            <div style="font-weight:700;color:#a17800;margin-bottom:6px;">
                                <i class="fas fa-circle-info"></i> Registration deposit: <?= regFeeLabel() ?> once-off
                            </div>
                            <div style="font-size:14px;color:#7a6a3a;line-height:1.6;">
                                Pay once and bid on <strong>any</strong> vehicle — fully refundable if you don't win, or it comes off your invoice if you do.
                            </div>
                        </div>
                        <a href="user_dashboard.php" class="btn" style="display:inline-flex;align-items:center;gap:10px;">
                            <i class="fas fa-university"></i> Get Banking Details
                        </a>
                        <a href="auction-guide.php" class="btn btn-secondary" style="display:inline-flex;align-items:center;gap:10px;margin-left:8px;">
                            <i class="fas fa-book"></i> How It Works
                        </a>
                    <?php else: ?>
                        <a href="contact.php" class="btn" style="display:inline-flex;align-items:center;gap:10px;">
                            <i class="fas fa-envelope"></i> Contact Us
                        </a>
                    <?php endif; ?>
                </div>
            <?php elseif($isLoggedIn): ?>
                <?php if($isWinning): ?>
                    <div class="alert alert-success">
                        <i class="fas fa-trophy"></i> <strong>You are currently winning this auction!</strong>
                    </div>
                <?php endif; ?>

                <form id="bidForm" class="bid-form">
                    <div class="input-group">
                        <span class="input-prefix">R</span>
                        <input type="number" 
                               id="bidAmount" 
                               class="bid-input"
                               step="0.01" 
                               min="<?= ($highestBid['bid_amount'] ?? $auction['start_price']) + $auction['min_increment'] ?>"
                               placeholder="Enter bid amount..."
                               required>
                    </div>

                    <div class="quick-buttons">
                        <button type="button" class="quick-btn" onclick="addIncrement(500)">+ R500</button>
                        <button type="button" class="quick-btn" onclick="addIncrement(1000)">+ R1K</button>
                        <button type="button" class="quick-btn" onclick="addIncrement(2000)">+ R2K</button>
                        <button type="button" class="quick-btn" onclick="addIncrement(5000)">+ R5K</button>
                    </div>

                    <button type="submit" class="submit-btn" id="submitBtn">
                        <i class="fas fa-arrow-up"></i> Place Bid Now
                    </button>
                </form>
            <?php else: ?>
                <div style="text-align: center; padding: 20px;">
                    <p style="margin-bottom: 20px; color: #666; font-size: 16px;">
                        Please login to participate in this auction
                    </p>
                    <a href="login.php" class="btn" style="display: inline-flex; align-items: center; gap: 10px;">
                        <i class="fas fa-sign-in-alt"></i> Login to Bid
                    </a>
                </div>
            <?php endif; ?>
        </div>
        <?php elseif($isUpcoming): ?>
        <div class="bid-card">
            <h2 class="card-title"><i class="fas fa-clock"></i> Auction Not Started</h2>
            <div class="alert alert-warning">
                <i class="fas fa-info-circle"></i>
                This auction hasn't started yet. Please check back when the auction begins.
            </div>
        </div>
        <?php elseif($isExpired || $isSold): ?>
        <div class="bid-card">
            <h2 class="card-title"><i class="fas fa-ban"></i> Auction Closed</h2>
            <div class="alert alert-error">
                <i class="fas fa-times-circle"></i>
                This auction has ended and is no longer accepting bids.
            </div>
        </div>
        <?php endif; ?>

        <!-- Vehicle Specifications -->
        <div class="bid-card">
            <h2 class="card-title"><i class="fas fa-cogs"></i> Vehicle Specifications</h2>
            <div class="specs-grid">
                <div class="spec-item">
                    <div class="spec-label">Year</div>
                    <div class="spec-value"><?= $auction['year'] ?? 'N/A' ?></div>
                </div>
                <div class="spec-item">
                    <div class="spec-label">Mileage</div>
                    <div class="spec-value"><?= $auction['mileage'] ? number_format($auction['mileage']) . ' km' : 'N/A' ?></div>
                </div>
                <div class="spec-item">
                    <div class="spec-label">Transmission</div>
                    <div class="spec-value"><?= ucfirst($auction['transmission'] ?? 'N/A') ?></div>
                </div>
                <div class="spec-item">
                    <div class="spec-label">Fuel Type</div>
                    <div class="spec-value"><?= ucfirst($auction['fuel_type'] ?? 'N/A') ?></div>
                </div>
                <div class="spec-item">
                    <div class="spec-label">Color</div>
                    <div class="spec-value"><?= ucfirst($auction['color'] ?? 'N/A') ?></div>
                </div>
                <div class="spec-item">
                    <div class="spec-label">Starting Price</div>
                    <div class="spec-value">R<?= number_format($auction['start_price'], 2) ?></div>
                </div>
            </div>
        </div>

        <!-- Description -->
        <div class="bid-card">
            <h2 class="card-title"><i class="fas fa-align-left"></i> Description</h2>
            <div style="color: #555; line-height: 1.6; white-space: pre-line;">
                <?= nl2br(htmlspecialchars($auction['description'])) ?>
            </div>
        </div>

        <!-- Live Bidding Updates -->
        <div class="live-updates">
            <h2 class="card-title"><i class="fas fa-bolt"></i> Live Bidding Updates</h2>
            <div class="updates-list" id="updatesList">
                <?php if(empty($recentBids)): ?>
                    <div style="text-align: center; padding: 40px; color: #666;">
                        <i class="fas fa-comment-slash" style="font-size: 48px; margin-bottom: 15px;"></i>
                        <p>No bids have been placed yet.</p>
                        <p style="font-size: 14px; margin-top: 10px;">Be the first to bid!</p>
                    </div>
                <?php else: ?>
                    <?php foreach($recentBids as $bid): ?>
                        <div class="update-item <?= $bid['user_id'] == $currentUserId ? 'highlight-new' : '' ?>">
                            <div>
                                <span class="update-user">
                                    <?= htmlspecialchars($bid['full_name'] ?? 'Anonymous') ?>
                                </span>
                                <span class="update-time">
                                    <?= time_elapsed_string($bid['bid_time']) ?>
                                </span>
                                <?php if($bid['user_id'] == $currentUserId): ?>
                                    <span class="winning-badge">You</span>
                                <?php endif; ?>
                            </div>
                            <div class="update-amount">
                                R<?= number_format($bid['bid_amount'], 2) ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <script>
        // Menu toggle
        function toggleMenu() {
            const navLinks = document.getElementById('navLinks');
            navLinks.classList.toggle('active');
        }

        function toggleDropdown(event) {
            if (window.innerWidth <= 768) {
                event.stopPropagation();
                const dropdown = event.currentTarget;
                dropdown.classList.toggle('active');
            }
        }

        // Close mobile menu when clicking outside
        document.addEventListener('click', function(event) {
            const navLinks = document.getElementById('navLinks');
            if (!event.target.closest('.nav-container')) {
                navLinks.classList.remove('active');
            }
        });

        // Gallery functionality
        const allImages = <?= json_encode($all_images) ?>;
        
        function setMainImage(index) {
            const mainImage = document.getElementById('mainImage');
            if (mainImage && allImages[index]) {
                mainImage.src = allImages[index];
            }
            
            // Update active thumbnail
            document.querySelectorAll('.thumbnail').forEach((thumb, i) => {
                thumb.classList.toggle('active', i === index);
            });
        }

        // Quick bid increments
        function addIncrement(amount) {
            const input = document.getElementById('bidAmount');
            if (!input) return;
            
            const currentBidText = document.getElementById('highestBid').innerText.replace(/[R,\s]/g, '');
            const currentBid = parseFloat(currentBidText) || <?= $auction['start_price'] ?>;
            const minRequired = currentBid + <?= $auction['min_increment'] ?>;
            
            let newBid = currentBid + amount;
            if (newBid < minRequired) {
                newBid = minRequired;
            }
            
            input.value = newBid.toFixed(2);
            input.focus();
            
            // Visual feedback
            input.style.borderColor = '#28a745';
            setTimeout(() => input.style.borderColor = '#ddd', 1000);
        }

        // Bid submission
        <?php if($isLoggedIn && $canBid && $isRegisteredBidder): ?>
        document.getElementById('bidForm').addEventListener('submit', async (e) => {
            e.preventDefault();
            
            const bidAmountInput = document.getElementById('bidAmount');
            const submitBtn = document.getElementById('submitBtn');
            const bidAmount = parseFloat(bidAmountInput.value);
            
            // Validation
            const currentBidText = document.getElementById('highestBid').innerText.replace(/[R,\s]/g, '');
            const currentBid = parseFloat(currentBidText) || <?= $auction['start_price'] ?>;
            const minRequired = currentBid + <?= $auction['min_increment'] ?>;
            
            if (isNaN(bidAmount) || bidAmount < minRequired) {
                showAlert('error', `Bid must be at least R${minRequired.toLocaleString('en-ZA', {minimumFractionDigits: 2})}`);
                return;
            }
            
            // Loading state
            const originalText = submitBtn.innerHTML;
            submitBtn.disabled = true;
            submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Processing...';
            
            try {
                const formData = new FormData();
                formData.append('auction_id', <?= $auction_id ?>);
                formData.append('bid_amount', bidAmount.toFixed(2));
                formData.append('action', 'place_bid');
                
                const response = await fetch('process_bid.php', {
                    method: 'POST',
                    body: formData
                });
                
                const result = await response.json();
                
                if (result.success) {
                    showAlert('success', 'Bid placed successfully!');
                    bidAmountInput.value = '';
                    
                    // Update display
                    updateBidDisplay(result.highest_bid, result.bid_count);
                    
                    // Add to updates list
                    addBidUpdate('<?= htmlspecialchars($userName) ?>', result.highest_bid);
                    
                } else {
                    showAlert('error', result.message || 'Failed to place bid');
                }
            } catch (error) {
                showAlert('error', 'Network error. Please try again.');
                console.error('Bid error:', error);
            } finally {
                submitBtn.disabled = false;
                submitBtn.innerHTML = originalText;
            }
        });
        <?php endif; ?>

        

        // Live updates polling.
        // Guarded by document.hidden: without it this fetch fired every
        // 3s forever — about 1,200 requests an hour per open tab, still
        // running with the phone in a pocket and the screen off. It burned
        // the visitor's mobile data and hammered the shared VPS. Live
        // bidding does need a 3s cadence, so the interval stays; it simply
        // skips while the page is not being looked at, and catches up the
        // moment it is.
        async function pollAuctionUpdates() {
            try {
                const response = await fetch(`api/get_auction_updates.php?auction_id=<?= $auction_id ?>`);
                const data = await response.json();
                
                if (data.success) {
                    if (data.highest_bid) {
                        const currentBidText = document.getElementById('highestBid').innerText.replace(/[R,\s]/g, '');
                        const currentBid = parseFloat(currentBidText);
                        const newBid = parseFloat(data.highest_bid);
                        
                        if (newBid > currentBid) {
                            updateBidDisplay(data.highest_bid, data.bid_count);
                            
                            // Add new bids to updates list
                            if (data.recent_bids && data.recent_bids.length > 0) {
                                data.recent_bids.forEach(bid => {
                                    if (bid.is_new) {
                                        addBidUpdate(bid.full_name, bid.bid_amount, bid.bid_time);
                                    }
                                });
                            }
                        }
                    }
                }
            } catch (error) {
                console.error('Polling error:', error);
            }
        }

        setInterval(() => {
            if (!document.hidden) pollAuctionUpdates();
        }, 3000);

        // Returning to the tab should show the current bid immediately,
        // not up to three seconds later.
        document.addEventListener('visibilitychange', () => {
            if (!document.hidden) pollAuctionUpdates();
        });

        // Helper functions
        function updateBidDisplay(amount, count) {
            document.getElementById('highestBid').innerText = 
                'R' + parseFloat(amount).toLocaleString('en-ZA', {minimumFractionDigits: 2});
            document.getElementById('bidCount').innerText = count;
            
            // Update input min value
            const input = document.getElementById('bidAmount');
            if (input) {
                const minRequired = parseFloat(amount) + <?= $auction['min_increment'] ?>;
                input.min = minRequired;
                input.placeholder = `Min: R${minRequired.toLocaleString('en-ZA', {minimumFractionDigits: 2})}`;
            }
        }

        function addBidUpdate(name, amount, time = null) {
            const updatesList = document.getElementById('updatesList');
            if (!updatesList) return;
            
            const updateItem = document.createElement('div');
            updateItem.className = 'update-item highlight-new';
            
            const timeText = time ? formatTimeAgo(time) : 'just now';
            
            updateItem.innerHTML = `
                <div>
                    <span class="update-user">${name}</span>
                    <span class="update-time">${timeText}</span>
                    ${name === '<?= htmlspecialchars($userName) ?>' ? '<span class="winning-badge">You</span>' : ''}
                </div>
                <div class="update-amount">R${parseFloat(amount).toLocaleString('en-ZA', {minimumFractionDigits: 2})}</div>
            `;
            
            updatesList.insertBefore(updateItem, updatesList.firstChild);
            
            // Remove highlight after animation
            setTimeout(() => {
                updateItem.classList.remove('highlight-new');
            }, 2000);
            
            // Limit list to 20 items
            if (updatesList.children.length > 20) {
                updatesList.removeChild(updatesList.lastChild);
            }
        }

        function formatTimeAgo(timestamp) {
            const now = new Date();
            const time = new Date(timestamp);
            const diffMs = now - time;
            const diffSec = Math.floor(diffMs / 1000);
            const diffMin = Math.floor(diffSec / 60);
            const diffHour = Math.floor(diffMin / 60);
            
            if (diffHour > 0) return `${diffHour}h ago`;
            if (diffMin > 0) return `${diffMin}m ago`;
            if (diffSec > 30) return `${diffSec}s ago`;
            return 'just now';
        }

        function showAlert(type, message) {
            const toastContainer = document.getElementById('toastContainer');
            if (!toastContainer) return;

            const toast = document.createElement('div');
            const icon = type === 'success' ? 'fa-check-circle' : 'fa-exclamation-circle';
            
            toast.className = `toast toast-${type}`;
            toast.innerHTML = `<i class="fas ${icon}"></i> <span>${message}</span>`;
            
            toastContainer.appendChild(toast);

            // Animate in
            setTimeout(() => {
                toast.classList.add('show');
            }, 100);

            // Animate out and remove
            setTimeout(() => {
                toast.classList.remove('show');
                toast.addEventListener('transitionend', () => toast.remove());
            }, 5000);
        }

        function buyNow() {
            if (confirm(`Are you sure you want to buy this vehicle for R<?= number_format($auction['buy_now_price'], 0) ?>?`)) {
                window.location.href = `buy_now.php?auction_id=<?= $auction_id ?>`;
            }
        }

        // Auto-focus bid input if user is logged in
        <?php if($isLoggedIn && $canBid && $isRegisteredBidder): ?>
        document.addEventListener('DOMContentLoaded', function() {
            const bidInput = document.getElementById('bidAmount');
            if (bidInput) {
                setTimeout(() => bidInput.focus(), 500);
            }
        });
        <?php endif; ?>
    </script>

    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const auctionTimer = document.getElementById('auctionTimer');
            const timeLabel = document.getElementById('timeLabel');
            const statusBanner = document.getElementById('statusBanner');

            const startTime = <?= $auctionStartTime ? '"' . $auctionStartTime->format('Y-m-d H:i:s') . '"' : 'null' ?>;
            const endTime = <?= $auctionEndTime ? '"' . $auctionEndTime->format('Y-m-d H:i:s') . '"' : 'null' ?>;
            
            let intervalId;

            function updateTimer() {
                const now = new Date();
                let targetDate, isUpcoming = false;

                if (startTime && new Date(startTime.replace(' ', 'T')) > now) {
                    targetDate = new Date(startTime.replace(' ', 'T'));
                    isUpcoming = true;
                } else if (endTime) {
                    targetDate = new Date(endTime.replace(' ', 'T'));
                } else {
                    auctionTimer.textContent = 'No Time Limit';
                    clearInterval(intervalId);
                    return;
                }

                const distance = targetDate.getTime() - now.getTime();

                if (distance < 0) {
                    if (isUpcoming) {
                        // If it was upcoming, it's now active. Reload to get new state from server.
                        location.reload();
                        return;
                    }
                    auctionTimer.textContent = 'ENDED';
                    timeLabel.innerHTML = '<i class="fas fa-times-circle"></i> Auction Ended';
                    statusBanner.classList.add('expired');
                    clearInterval(intervalId);
                    // You might want to disable bidding forms here as well
                    const bidForm = document.getElementById('bidForm');
                    if(bidForm) bidForm.style.display = 'none';

                    return;
                }

                const days = Math.floor(distance / (1000 * 60 * 60 * 24));
                const hours = Math.floor((distance % (1000 * 60 * 60 * 24)) / (1000 * 60 * 60));
                const minutes = Math.floor((distance % (1000 * 60 * 60)) / (1000 * 60));
                const seconds = Math.floor((distance % (1000 * 60)) / 1000);
                
                let timerString = '';
                if (days > 0) {
                    timerString += days + 'd ';
                }
                timerString += ('0' + hours).slice(-2) + ':' + ('0' + minutes).slice(-2) + ':' + ('0' + seconds).slice(-2);

                auctionTimer.textContent = timerString;
            }

            if (startTime || endTime) {
                updateTimer();
                intervalId = setInterval(updateTimer, 1000);
            }
        });
    </script>
    <div id="toastContainer" class="toast-container"></div>
    <?php require 'footer.php'; ?>
</body>
</html>
                    