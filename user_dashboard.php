<?php
session_start();
require_once __DIR__ . '/seo.php';
require 'config.php';

// Check if user is logged in
if(!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

$user_id = $_SESSION['user_id'];

// Get user's bids with user_id from bids table
$stmt = $pdo->prepare("
    SELECT b.*, a.item_name, a.description, a.status as auction_status, a.image_url,
    (SELECT MAX(bid_amount) FROM bids WHERE auction_id = a.id) as highest_bid,
    (SELECT u.full_name FROM bids hb JOIN users u ON hb.user_id = u.id WHERE hb.auction_id = a.id ORDER BY hb.bid_amount DESC LIMIT 1) as highest_bidder_name
    FROM bids b
    JOIN auctions a ON b.auction_id = a.id
    WHERE b.user_id = ?
    ORDER BY b.bid_time DESC
");
$stmt->execute([$user_id]);
$myBids = $stmt->fetchAll();

// Get purchases (completed purchase requests)
$stmt = $pdo->prepare("
    SELECT pr.*, a.item_name as vehicle_name, a.image_url
    FROM purchase_requests pr
    JOIN auctions a ON pr.auction_id = a.id
    WHERE pr.email = ? AND pr.status = 'completed'
    ORDER BY pr.created_at DESC
");
$stmt->execute([$_SESSION['user_email']]);
$myPurchases = $stmt->fetchAll();

// Bidder registration state (drives the registration panel)
$myStatus       = 'active';
$bidderStatus   = 'registered';
$bidderNumber   = null;
$popUploadedAt  = null;
try {
    $stmt = $pdo->prepare("SELECT status, bidder_status, bidder_number, pop_uploaded_at FROM users WHERE id = ?");
    $stmt->execute([$user_id]);
    if ($r = $stmt->fetch()) {
        $myStatus      = $r['status'] ?: 'active';
        $bidderStatus  = $r['bidder_status'] ?: 'registered';
        $bidderNumber  = $r['bidder_number'];
        $popUploadedAt = $r['pop_uploaded_at'];
    }
} catch (Throwable $e) { /* columns may not exist pre-migration */ }

$bidderMeta = bidderStatusMeta($bidderStatus);
$isVerifiedBidder = ($bidderStatus === 'verified_bidder');

// Reason a rejected submission was turned down (so the user can fix it)
$lastRejection = null;
try {
    $stmt = $pdo->prepare("SELECT admin_notes, reviewed_at FROM bidder_registrations
                           WHERE user_id = ? AND status = 'rejected' ORDER BY id DESC LIMIT 1");
    $stmt->execute([$user_id]);
    $lastRejection = $stmt->fetch();
} catch (Throwable $e) { $lastRejection = null; }

// Banking details to show once they have been released to this user
$bankDetails = getBankSettings();

// Latest banking-details request for this user
$bankRequest = null;
try {
    $stmt = $pdo->prepare("SELECT status, created_at, processed_at FROM bank_detail_requests WHERE user_id = ? ORDER BY id DESC LIMIT 1");
    $stmt->execute([$user_id]);
    $bankRequest = $stmt->fetch();
} catch (Throwable $e) { $bankRequest = null; }

// Get active auctions
$stmt = $pdo->query("
    SELECT a.*, 
    (SELECT MAX(bid_amount) FROM bids WHERE auction_id = a.id) as current_bid,
    (SELECT COUNT(*) FROM bids WHERE auction_id = a.id) as bid_count
    FROM auctions a 
    WHERE status = 'active' 
    ORDER BY created_at DESC
    LIMIT 6
");
$auctions = $stmt->fetchAll();

// Get user's watchlist (if you have that feature)
$watchlist = [];
?>
<!DOCTYPE html>
<html>
<head>
<?php seo_head([
    'title'   => 'My Dashboard',
    'noindex' => true,
]); ?>

    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
</head>
<body>
    <?php include 'live_ticker.php'; ?>
    <!-- Navigation -->
    <?php include __DIR__ . '/nav.php'; ?>

    <div class="container">
        <!-- Welcome Banner -->
        <div class="welcome-banner">
            <h1>Welcome back, <?= htmlspecialchars($_SESSION['user_name']) ?>! 👋</h1>
            <p>Track your bids, view purchases, and discover new auctions</p>
        </div>

        <!-- Statistics -->
        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-number"><?= count($myBids) ?></div>
                <div class="stat-label">Total Bids</div>
            </div>
            <div class="stat-card">
                <div class="stat-number"><?= count($myPurchases) ?></div>
                <div class="stat-label">Purchases</div>
            </div>
            <div class="stat-card">
                <div class="stat-number"><?= count($auctions) ?></div>
                <div class="stat-label">Live Auctions</div>
            </div>
        </div>

        <!-- ═══════════ BIDDER REGISTRATION ═══════════ -->
        <?php
        $steps = [
            1 => ['label' => 'Request banking details', 'done' => in_array($bidderStatus, ['pending_payment','pending_approval','verified_bidder'], true)],
            2 => ['label' => 'Pay ' . regFeeLabel(),     'done' => in_array($bidderStatus, ['pending_approval','verified_bidder'], true)],
            3 => ['label' => 'Upload proof of payment',  'done' => in_array($bidderStatus, ['pending_approval','verified_bidder'], true)],
            4 => ['label' => 'Approved — start bidding', 'done' => $isVerifiedBidder],
        ];
        $currentStep = $isVerifiedBidder ? 5
            : ($bidderStatus === 'pending_approval' ? 4
            : ($bidderStatus === 'pending_payment' ? 2 : 1));
        ?>
        <div class="card reg-panel" id="registrationPanel">
            <div class="reg-head">
                <div>
                    <h3 class="reg-title"><i class="fas fa-id-card"></i> Registration to Bid</h3>
                    <p class="reg-blurb"><?= htmlspecialchars($bidderMeta['blurb']) ?></p>
                </div>
                <span class="reg-badge tone-<?= $bidderMeta['tone'] ?>">
                    <?= htmlspecialchars($bidderMeta['label']) ?>
                </span>
            </div>

            <?php if ($isVerifiedBidder): ?>
                <div class="reg-verified">
                    <div>
                        <div class="reg-verified-label">Your Bidder Number</div>
                        <div class="reg-verified-number"><?= htmlspecialchars($bidderNumber ?: '—') ?></div>
                    </div>
                    <a href="auctions.php" class="btn"><i class="fas fa-gavel"></i> Browse &amp; Bid</a>
                </div>
            <?php else: ?>

                <!-- Progress -->
                <ol class="reg-steps">
                    <?php foreach ($steps as $n => $s): ?>
                        <li class="reg-step <?= $s['done'] ? 'is-done' : ($n === $currentStep ? 'is-current' : '') ?>">
                            <span class="reg-step-dot"><?= $s['done'] ? '<i class="fas fa-check"></i>' : $n ?></span>
                            <span class="reg-step-label"><?= htmlspecialchars($s['label']) ?></span>
                        </li>
                    <?php endforeach; ?>
                </ol>

                <?php if ($lastRejection && $bidderStatus !== 'pending_approval'): ?>
                    <div class="alert alert-warning">
                        <i class="fas fa-triangle-exclamation"></i>
                        <span><strong>Your last submission needs attention:</strong><br>
                        <?= htmlspecialchars($lastRejection['admin_notes']) ?></span>
                    </div>
                <?php endif; ?>

                <?php if ($bidderStatus === 'pending_approval'): ?>
                    <div class="alert alert-info">
                        <i class="fas fa-hourglass-half"></i>
                        <span>We received your proof of payment<?= $popUploadedAt ? ' on ' . date('d M Y', strtotime($popUploadedAt)) : '' ?>
                        and are verifying it. We'll email you as soon as it's approved.</span>
                    </div>
                    <p class="hint">Uploaded the wrong file? You can replace it below.</p>
                <?php endif; ?>

                <div class="reg-grid">
                    <!-- Step 1: banking details -->
                    <div class="reg-box">
                        <h4><span class="reg-num">1</span> Get our banking details</h4>
                        <?php if ($bankRequest && $bankRequest['status'] === 'approved'): ?>
                            <p class="hint">Approved — sent to your email<?= $bankRequest['processed_at'] ? ' on ' . date('d M Y', strtotime($bankRequest['processed_at'])) : '' ?>.</p>
                            <div class="bank-box">
                                <div><span>Bank</span><strong><?= htmlspecialchars($bankDetails['bank_name']) ?></strong></div>
                                <div><span>Account Name</span><strong><?= htmlspecialchars($bankDetails['bank_account_name']) ?></strong></div>
                                <div><span>Account No</span><strong><?= htmlspecialchars($bankDetails['bank_account_no']) ?></strong></div>
                                <div><span>Branch</span><strong><?= htmlspecialchars($bankDetails['bank_branch_code']) ?></strong></div>
                                <div><span>Reference</span><strong><?= htmlspecialchars(momPaymentRef($user_id)) ?></strong></div>
                                <div><span>Amount</span><strong><?= regFeeLabel() ?></strong></div>
                            </div>
                        <?php elseif ($bankRequest && $bankRequest['status'] === 'pending'): ?>
                            <p class="hint"><i class="fas fa-hourglass-half"></i> Request pending — we'll email the details shortly.</p>
                        <?php else: ?>
                            <p class="hint">We'll email you our account details and your payment reference.</p>
                        <?php endif; ?>
                        <div id="bankReqStatus"></div>
                        <button id="requestBankBtn" class="btn btn-block"
                            <?= ($bankRequest && in_array($bankRequest['status'], ['pending','approved'], true)) ? 'disabled' : '' ?>>
                            <i class="fas fa-paper-plane"></i>
                            <?= ($bankRequest && $bankRequest['status'] === 'approved') ? 'Details Sent' : 'Request Banking Details' ?>
                        </button>
                    </div>

                    <!-- Step 2/3: pay + upload POP -->
                    <div class="reg-box">
                        <h4><span class="reg-num">2</span> Pay &amp; upload your proof</h4>
                        <p class="hint">
                            Pay <strong><?= regFeeLabel() ?></strong> using reference
                            <strong><?= htmlspecialchars(momPaymentRef($user_id)) ?></strong>, then upload the receipt.
                            JPG, PNG or PDF, max 10&nbsp;MB.
                        </p>
                        <form id="popForm" enctype="multipart/form-data">
                            <label class="pop-drop" for="popFile">
                                <i class="fas fa-cloud-arrow-up"></i>
                                <span id="popFileName">Choose your proof of payment</span>
                            </label>
                            <input type="file" id="popFile" name="pop_file" accept="image/*,application/pdf" hidden>
                            <button type="submit" class="btn btn-block" id="popSubmit" disabled>
                                <i class="fas fa-upload"></i> Submit for Approval
                            </button>
                        </form>
                        <?php if ($popUploadedAt): ?>
                            <p class="hint mt-2">
                                <a href="serve_pop.php" target="_blank"><i class="fas fa-file-lines"></i> View what you submitted</a>
                            </p>
                        <?php endif; ?>
                    </div>
                </div>

                <p class="reg-foot">
                    <i class="fas fa-shield-halved"></i>
                    Your <?= regFeeLabel() ?> deposit is <strong>fully refundable</strong> — if you don't win it's returned,
                    and if you win it comes off your invoice.
                </p>
            <?php endif; ?>
        </div>

        <!-- Tabs -->
        <div class="tabs">
            <button class="tab active" onclick="showTab('mybids')">My Bids</button>
            <button class="tab" onclick="showTab('mypurchases')">My Purchases</button>
            <button class="tab" onclick="showTab('auctions')">Live Auctions</button>
        </div>

        <!-- My Bids Tab -->
        <div id="mybids" class="tab-content active">
            <?php if(empty($myBids)): ?>
                <div class="card empty-state">
                    <i class="fas fa-gavel"></i>
                    <h3>No Bids Yet</h3>
                    <p>You haven't placed any bids. Browse live auctions to get started!</p>
                    <br>
                    <button class="btn" onclick="showTab('auctions')">
                        <i class="fas fa-arrow-right"></i> View Auctions
                    </button>
                </div>
            <?php else: ?>
                <div class="auctions-grid">
                    <?php foreach($myBids as $bid): 
                        $isWinning = $bid['bid_amount'] >= $bid['highest_bid'];
                    ?>
                    <div class="auction-card">
                        <?php if($bid['image_url']): ?>
                            <img src="<?= htmlspecialchars($bid['image_url']) ?>" alt="Vehicle" class="auction-image">
                        <?php else: ?>
                            <div style="height: 180px; background: #f0f0f0; display: flex; align-items: center; justify-content: center; color: #999;">
                                <i class="fas fa-car" style="font-size: 48px;"></i>
                            </div>
                        <?php endif; ?>
                        
                        <div class="auction-content">
                            <h3 class="auction-title"><?= htmlspecialchars($bid['item_name']) ?></h3>
                            
                            <div class="price-info">
                                <div>
                                    <div style="font-size: 12px; color: #666;">Your Bid</div>
                                    <div style="font-size: 18px; font-weight: bold; color: #c8102e;">
                                        R<?= number_format($bid['bid_amount'], 2) ?>
                                    </div>
                                </div>
                                <div style="text-align: right;">
                                    <div style="font-size: 12px; color: #666;">Highest Bid</div>
                                    <div style="font-size: 18px; font-weight: bold;">
                                        R<?= number_format($bid['highest_bid'], 2) ?>
                                    </div>
                                     <small>by <?= htmlspecialchars($bid['highest_bidder_name']) ?></small>
                                </div>
                            </div>
                            
                            <?php if($bid['auction_status'] === 'closed'): ?>
                                <span class="bid-status bid-closed">Auction Closed</span>
                            <?php elseif($isWinning): ?>
                                <span class="bid-status bid-winning">
                                    <i class="fas fa-trophy"></i> Currently Winning
                                </span>
                            <?php else: ?>
                                <span class="bid-status bid-outbid">
                                    <i class="fas fa-arrow-down"></i> You've Been Outbid
                                </span>
                            <?php endif; ?>
                            
                            <p style="color: #666; font-size: 14px; margin-top: 10px;">
                                Bid placed: <?= date('M d, Y H:i', strtotime($bid['bid_time'])) ?>
                            </p>
                            
                            <a href="auction.php?id=<?= $bid['auction_id'] ?>" class="btn" style="width: 100%; margin-top: 15px;">
                                <i class="fas fa-eye"></i> View Auction
                            </a>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <!-- My Purchases Tab -->
        <div id="mypurchases" class="tab-content">
            <?php if(empty($myPurchases)): ?>
                <div class="card empty-state">
                    <i class="fas fa-shopping-bag"></i>
                    <h3>No Purchases Yet</h3>
                    <p>You haven't purchased any vehicles yet. Place a bid on an auction!</p>
                    <br>
                    <button class="btn" onclick="showTab('auctions')">
                        <i class="fas fa-arrow-right"></i> Browse Auctions
                    </button>
                </div>
            <?php else: ?>
                <div class="auctions-grid">
                    <?php foreach($myPurchases as $purchase): ?>
                    <div class="auction-card purchase-card">
                        <?php if($purchase['image_url']): ?>
                            <img src="<?= htmlspecialchars($purchase['image_url']) ?>" alt="Vehicle" class="auction-image">
                        <?php else: ?>
                            <div style="height: 180px; background: #f0f0f0; display: flex; align-items: center; justify-content: center; color: #999;">
                                <i class="fas fa-car" style="font-size: 48px;"></i>
                            </div>
                        <?php endif; ?>
                        
                        <div class="auction-content">
                            <h3 class="auction-title"><?= htmlspecialchars($purchase['vehicle_name']) ?></h3>
                            
                            <div style="margin: 15px 0; padding: 15px 0; border-top: 1px solid #eee; border-bottom: 1px solid #eee;">
                                <div style="font-size: 12px; color: #666;">Purchase Amount</div>
                                <div style="font-size: 24px; font-weight: bold; color: #28a745;">
                                    R<?= number_format($purchase['amount'], 2) ?>
                                </div>
                            </div>
                            
                            <div style="background: #f8f9fa; padding: 15px; border-radius: 8px; margin: 15px 0;">
                                <div style="font-size: 12px; color: #666;">Purchase Date</div>
                                <div style="font-weight: 500;">
                                    <?= date('M d, Y', strtotime($purchase['created_at'])) ?>
                                </div>
                            </div>
                            
                            <div style="color: #666; font-size: 14px;">
                                <i class="fas fa-check-circle" style="color: #28a745;"></i> 
                                Purchase completed successfully
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <!-- Live Auctions Tab -->
        <div id="auctions" class="tab-content">
            <?php if(empty($auctions)): ?>
                <div class="card empty-state">
                    <i class="fas fa-clock"></i>
                    <h3>No Live Auctions</h3>
                    <p>There are currently no live auctions. Check back soon!</p>
                </div>
            <?php else: ?>
                <div class="auctions-grid">
                    <?php foreach($auctions as $auction): 
                        $currentBid = $auction['current_bid'] ?? $auction['start_price'];
                        $bidCount = $auction['bid_count'] ?? 0;
                    ?>
                    <div class="auction-card">
                        <?php if($auction['image_url']): ?>
                            <img src="<?= htmlspecialchars($auction['image_url']) ?>" alt="Vehicle" class="auction-image">
                        <?php else: ?>
                            <div style="height: 180px; background: #f0f0f0; display: flex; align-items: center; justify-content: center; color: #999;">
                                <i class="fas fa-car" style="font-size: 48px;"></i>
                            </div>
                        <?php endif; ?>
                        
                        <div class="auction-content">
                            <h3 class="auction-title"><?= htmlspecialchars($auction['item_name']) ?></h3>
                            
                            <p style="color: #666; margin-bottom: 15px; min-height: 40px;">
                                <?= htmlspecialchars(substr($auction['description'], 0, 80)) ?>...
                            </p>
                            
                            <div class="price-info">
                                <div>
                                    <div style="font-size: 12px; color: #666;">Current Bid</div>
                                    <div style="font-size: 18px; font-weight: bold; color: #c8102e;">
                                        R<?= number_format($currentBid, 2) ?>
                                    </div>
                                </div>
                                <div style="text-align: right;">
                                    <div style="font-size: 12px; color: #666;"><?= $bidCount ?> Bids</div>
                                </div>
                            </div>
                            
                            <a href="auction.php?id=<?= $auction['id'] ?>" class="btn" style="display: block; width: 100%; text-align: center; margin-top: 10px;">
                                <i class="fas fa-gavel"></i> Place Bid
                            </a>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <script>
        function showTab(tabName) {
            document.querySelectorAll('.tab-content').forEach(tab => {
                tab.classList.remove('active');
            });
            document.querySelectorAll('.tab').forEach(btn => {
                btn.classList.remove('active');
            });
            
            document.getElementById(tabName).classList.add('active');
            event.target.classList.add('active');
        }

        // Mobile menu toggle
        function toggleMenu() {
            document.getElementById('navLinks').classList.toggle('active');
        }

        // ── Proof of payment upload ─────────────────────────
        const popFile   = document.getElementById('popFile');
        const popName   = document.getElementById('popFileName');
        const popSubmit = document.getElementById('popSubmit');
        const popForm   = document.getElementById('popForm');

        if (popFile) {
            popFile.addEventListener('change', function () {
                const f = this.files[0];
                if (!f) { popName.textContent = 'Choose your proof of payment'; popSubmit.disabled = true; return; }
                if (f.size > 10 * 1024 * 1024) {
                    alert('That file is larger than 10MB. Please upload a smaller file.');
                    this.value = ''; popSubmit.disabled = true; return;
                }
                popName.textContent = f.name;
                popSubmit.disabled = false;
                popFile.closest('.reg-box').querySelector('.pop-drop').classList.add('has-file');
            });

            popForm.addEventListener('submit', async function (e) {
                e.preventDefault();
                if (!popFile.files[0]) return;

                const fd = new FormData();
                fd.append('action', 'upload_pop');
                fd.append('pop_file', popFile.files[0]);

                popSubmit.disabled = true;
                popSubmit.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Uploading…';
                try {
                    const res = await fetch('process_bidder.php', { method: 'POST', body: fd });
                    const r = await res.json();
                    if (r.success) {
                        popSubmit.innerHTML = '<i class="fas fa-check"></i> Submitted';
                        alert(r.message);
                        location.reload();
                    } else {
                        alert(r.message);
                        popSubmit.disabled = false;
                        popSubmit.innerHTML = '<i class="fas fa-upload"></i> Submit for Approval';
                    }
                } catch (err) {
                    alert('Upload failed. Please try again.');
                    popSubmit.disabled = false;
                    popSubmit.innerHTML = '<i class="fas fa-upload"></i> Submit for Approval';
                }
            });
        }

        // Request banking details
        const requestBankBtn = document.getElementById('requestBankBtn');
        if (requestBankBtn && !requestBankBtn.disabled) {
            requestBankBtn.addEventListener('click', async function() {
                if (!confirm('Request banking details? Our team will review and email them to you.')) return;
                this.disabled = true;
                this.style.opacity = '.6';
                const fd = new FormData();
                fd.append('action', 'request_bank_details');
                try {
                    const res = await fetch('process_banking.php', { method: 'POST', body: fd });
                    const result = await res.json();
                    const box = document.getElementById('bankReqStatus');
                    if (result.success) {
                        box.innerHTML = '<span style="color:#e0a800;font-weight:600;"><i class="fas fa-hourglass-half"></i> ' + result.message + '</span>';
                        this.style.cursor = 'not-allowed';
                    } else {
                        box.innerHTML = '<span style="color:#dc3545;font-weight:600;">' + result.message + '</span>';
                        this.disabled = false;
                        this.style.opacity = '1';
                    }
                } catch (e) {
                    this.disabled = false;
                    this.style.opacity = '1';
                    alert('An error occurred. Please try again.');
                }
            });
        }
    </script>
</body>
</html>