<?php
session_start();
require 'config.php';

// Check if user is admin
if(!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'admin') {
    header('Location: login.php');
    exit;
}

// Get statistics
try {
    $stmt = $pdo->query("SELECT COUNT(*) as total_auctions FROM auctions");
    $totalAuctions = $stmt->fetch()['total_auctions'];
} catch (PDOException $e) {
    $totalAuctions = 0;
    error_log("Error counting auctions: " . $e->getMessage());
}

try {
    $stmt = $pdo->query("SELECT COUNT(*) as total_users FROM users WHERE role != 'bot'");
    $totalUsers = $stmt->fetch()['total_users'];
} catch (PDOException $e) {
    $totalUsers = 0;
    error_log("Error counting users: " . $e->getMessage());
}

try {
    $stmt = $pdo->query("SELECT COUNT(*) as total_bids FROM bids");
    $totalBids = $stmt->fetch()['total_bids'];
} catch (PDOException $e) {
    $totalBids = 0;
    error_log("Error counting bids: " . $e->getMessage());
}

// Get recent activity (last 24 hours)
try {
    $stmt = $pdo->query("
        SELECT a.item_name, u.full_name as bidder_name, b.bid_amount, b.bid_time 
        FROM bids b 
        LEFT JOIN auctions a ON b.auction_id = a.id 
        JOIN users u ON b.user_id = u.id
        WHERE b.bid_time >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
        ORDER BY b.bid_time DESC 
        LIMIT 10
    ");
    $recentActivity = $stmt->fetchAll();
} catch (PDOException $e) {
    $recentActivity = [];
    error_log("Error fetching recent activity: " . $e->getMessage());
}

// Get all auctions with bid counts
try {
    $stmt = $pdo->query("
        SELECT a.*, 
        (SELECT COUNT(*) FROM bids WHERE auction_id = a.id) as bid_count,
        (SELECT MAX(bid_amount) FROM bids WHERE auction_id = a.id) as highest_bid,
        (SELECT u.full_name FROM bids b JOIN users u ON b.user_id = u.id WHERE b.auction_id = a.id ORDER BY b.bid_amount DESC LIMIT 1) as highest_bidder
        FROM auctions a 
        ORDER BY a.created_at DESC
    ");
    $auctions = $stmt->fetchAll();
} catch (PDOException $e) {
    $auctions = [];
    error_log("Error fetching auctions: " . $e->getMessage());
}

// Get all users (non-bots)
try {
    $stmt = $pdo->query("SELECT * FROM users WHERE role != 'bot' ORDER BY created_at DESC");
    $users = $stmt->fetchAll();
} catch (PDOException $e) {
    $users = [];
    error_log("Error fetching users: " . $e->getMessage());
}

// User counts per segment (Active / Inactive / Suspended)
$userCounts = ['all' => 0, 'active' => 0, 'inactive' => 0, 'suspended' => 0];
foreach ($users as $u) {
    $userCounts['all']++;
    if (isset($userCounts[$u['status']])) {
        $userCounts[$u['status']]++;
    }
}

// Banking settings + pending bank-detail requests (Feature: Banking)
$bankSettings = getBankSettings();
$pendingBankRequests = [];
try {
    $pendingBankRequests = $pdo->query("
        SELECT br.id, br.created_at, br.reason, u.full_name, u.email
        FROM bank_detail_requests br
        JOIN users u ON u.id = br.user_id
        WHERE br.status = 'pending'
        ORDER BY br.created_at ASC
    ")->fetchAll();
} catch (Throwable $e) { $pendingBankRequests = []; }

// Bidder registrations awaiting approval (Feature: Bidder Registration)
$pendingBidders = [];
$bidderCounts   = ['pending_approval' => 0, 'verified_bidder' => 0, 'registered' => 0, 'pending_payment' => 0];
try {
    $pendingBidders = $pdo->query("
        SELECT u.id, u.full_name, u.email, u.phone, u.bidder_status,
               u.pop_uploaded_at, u.pop_original_name, u.pop_file_type,
               br.id AS reg_id, br.bank_reference, br.payment_amount, br.submitted_at
        FROM users u
        LEFT JOIN bidder_registrations br
               ON br.user_id = u.id AND br.status IN ('pending','under_review')
        WHERE u.bidder_status = 'pending_approval'
        ORDER BY COALESCE(br.submitted_at, u.pop_uploaded_at) ASC
    ")->fetchAll();

    foreach ($pdo->query("SELECT bidder_status, COUNT(*) n FROM users WHERE role <> 'bot' GROUP BY bidder_status") as $r) {
        $bidderCounts[$r['bidder_status']] = (int)$r['n'];
    }
} catch (Throwable $e) { $pendingBidders = []; }

// Verified bidders (for the roster)
$verifiedBidders = [];
try {
    $verifiedBidders = $pdo->query("
        SELECT id, full_name, email, bidder_number, pop_approved_at
        FROM users WHERE bidder_status = 'verified_bidder' AND role <> 'bot'
        ORDER BY pop_approved_at DESC, id DESC LIMIT 50
    ")->fetchAll();
} catch (Throwable $e) { $verifiedBidders = []; }

// Testimonials (Feature: Testimonials)
$allTestimonials = [];
try {
    $allTestimonials = $pdo->query("SELECT * FROM testimonials ORDER BY sort_order ASC, id DESC")->fetchAll();
} catch (Throwable $e) { $allTestimonials = []; }
?>
<!DOCTYPE html>
<html>
<head>
    <title>Admin Dashboard - Momentum Auctions</title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="icon" href="logo.png" type="image/png">  
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
</head>
<body>
    <?php include 'live_ticker.php'; ?>
    <!-- Navigation -->
    <?php include __DIR__ . '/nav.php'; ?>

    <div class="container">
        <div id="alertBox" class="alert"></div>

        <!-- Statistics -->
        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-number"><?= $totalAuctions ?></div>
                <div class="stat-label">Total Auctions</div>
            </div>
            <div class="stat-card">
                <div class="stat-number"><?= $totalUsers ?></div>
                <div class="stat-label">Registered Users</div>
            </div>
            <div class="stat-card">
                <div class="stat-number"><?= $totalBids ?></div>
                <div class="stat-label">Total Bids</div>
            </div>
            <div class="stat-card highlight">
                <div class="stat-number"><?= count($recentActivity) ?></div>
                <div class="stat-label">Recent Bids</div>
                <div style="font-size: 12px; margin-top: 5px; opacity: 0.8;">
                    Last 24 hours
                </div>
            </div>
            <div class="stat-card" style="border-top:4px solid #e0a800;">
                <div class="stat-number" style="color:#e0a800;"><?= $userCounts['inactive'] ?></div>
                <div class="stat-label">Inactive List</div>
                <div style="font-size:12px;margin-top:5px;">
                    <a href="admin_email_centre.php?segment=inactive" style="color:#c8102e;text-decoration:none;font-weight:600;">
                        Send newsletter →
                    </a>
                </div>
            </div>
            <div class="stat-card" style="border-top:4px solid #17a2b8;">
                <div class="stat-number" style="color:#17a2b8;"><?= count($pendingBankRequests) ?></div>
                <div class="stat-label">Banking Requests</div>
                <div style="font-size:12px;margin-top:5px;color:#888;">Awaiting approval</div>
            </div>
        </div>

        <!-- Recent Activity -->
        <div class="recent-activity">
            <h3 style="color: #c8102e; margin-bottom: 20px;"><i class="fas fa-fire"></i> Live Bidding Activity</h3>
            <div class="activity-list">
                <?php if(empty($recentActivity)): ?>
                    <p style="color: #666; text-align: center; padding: 20px;">No recent bidding activity</p>
                <?php else: ?>
                    <?php foreach($recentActivity as $activity): ?>
                        <div class="activity-item">
                            <div class="activity-info">
                                <span class="activity-bidder"><?= htmlspecialchars($activity['bidder_name']) ?></span>
                                <span style="color: #666;">bid R<?= number_format($activity['bid_amount'], 2) ?> on</span>
                                <span style="font-weight: 500;"><?= htmlspecialchars($activity['item_name']) ?></span>
                            </div>
                            <div class="activity-time"><?= date('H:i:s', strtotime($activity['bid_time'])) ?></div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>

        <!-- Tabs -->
        <div class="tabs">
            <button class="tab active" onclick="showTab('auctions')">Auctions</button>
            <button class="tab" onclick="showTab('users')">Users</button>
            <button class="tab" onclick="showTab('bidders')">
                Bidders
                <?php if (count($pendingBidders) > 0): ?>
                    <span class="count-badge"><?= count($pendingBidders) ?></span>
                <?php endif; ?>
            </button>
            <button class="tab" onclick="showTab('banking')">Banking</button>
            <button class="tab" onclick="showTab('testimonials')">Testimonials</button>
            <a href="admin_email_centre.php" class="tab"><i class="fas fa-envelope"></i> Email Centre</a>
        </div>

        <!-- Auctions Tab -->
        <div id="auctions" class="tab-content active">
            <div class="card">
                <div class="card-header">
                    <h2>Manage Auctions</h2>
                    <div class="action-buttons">
                    <a href="manage_auction.php" class="btn"><i class="fas fa-plus"></i> Add New Auction</a>
                    <button class="btn btn-secondary" id="set-all-times-btn"><i class="fas fa-clock"></i> Set All Times</button>
                    <button class="btn btn-secondary" id="refresh-all-btn"><i class="fas fa-sync"></i> Refresh All Cars</button>
                    <button class="btn btn-secondary" id="reset-all-bids-btn" style="background:#e67e22;color:#fff;"><i class="fas fa-undo"></i> Reset All Bids</button>
                    </div>
                </div>

                <!-- Bulk action toolbar (shown when vehicles are selected) -->
                <div id="bulkBar" class="bulk-bar" style="display:none;">
                    <span><span class="bulk-count" id="bulkCount">0</span> selected</span>
                    <button class="btn btn-small" onclick="bulkSetTimes()"><i class="fas fa-clock"></i> Set Times</button>
                    <button class="btn btn-small" onclick="bulkSetStatus('active')"><i class="fas fa-play"></i> Set Active</button>
                    <button class="btn btn-small" onclick="bulkSetStatus('upcoming')"><i class="fas fa-hourglass-half"></i> Set Upcoming</button>
                    <button class="btn btn-small" onclick="bulkSetStatus('closed')"><i class="fas fa-lock"></i> Set Closed</button>
                    <button class="btn btn-small" style="background:#28a745;" onclick="bulkMarkSold()"><i class="fas fa-check-circle"></i> Add to Sold</button>
                    <button class="btn btn-small" style="background:#e67e22;" onclick="bulkResetBids()"><i class="fas fa-undo"></i> Reset Bids</button>
                    <button class="btn btn-small btn-danger" onclick="bulkDelete()"><i class="fas fa-trash"></i> Delete</button>
                    <span class="bulk-spacer"></span>
                    <button class="btn btn-small" style="background:#6c757d;" onclick="clearSelection()"><i class="fas fa-times"></i> Clear</button>
                </div>

                <table>
                    <thead>
                        <tr>
                            <th style="width:36px;"><input type="checkbox" id="selectAllAuctions" title="Select all"></th>
                            <th>Image</th>
                            <th>Vehicle</th>
                            <th>Start Price</th>
                            <th>Current Bid</th>
                            <th>Highest Bidder</th>
                            <th>Bids</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if(empty($auctions)): ?>
                            <tr>
                                <td colspan="9" style="text-align: center; padding: 20px;">No vehicles found. Have you added any auctions?</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach($auctions as $auction): ?>
                            <tr>
                                <td><input type="checkbox" class="row-check" value="<?= $auction['id'] ?>"></td>
                                <td>
                                    <?php if(!empty($auction['image_url'])): ?>
                                        <img src="<?= htmlspecialchars($auction['image_url']) ?>" alt="Vehicle" class="auction-image">
                                    <?php else: ?>
                                        <div style="width: 60px; height: 40px; background: #f0f0f0; border-radius: 4px; display: flex; align-items: center; justify-content: center; color: #999; font-size: 12px;">
                                            No Image
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <strong><?= htmlspecialchars($auction['item_name']) ?></strong><br>
                                    <small style="color: #666;"><?= substr(htmlspecialchars($auction['description']), 0, 50) ?>...</small>
                                </td>
                                <td>R<?= number_format($auction['start_price'], 2) ?></td>
                                <td>
                                    R<?= number_format($auction['highest_bid'] ?? $auction['start_price'], 2) ?>
                                </td>
                                <td>
                                    <?php if(!empty($auction['highest_bidder'])): ?>
                                        <span style="color: #c8102e; font-weight: 600;">
                                            <?= htmlspecialchars($auction['highest_bidder']) ?>
                                        </span>
                                    <?php else: ?>
                                        <span style="color: #666;">No bids yet</span>
                                    <?php endif; ?>
                                </td>
                                <td><?= $auction['bid_count'] ?></td>
                                <td>
                                    <span class="status-<?= $auction['status'] ?>">
                                        <?= ucfirst($auction['status']) ?>
                                    </span>
                                    <?php if($auction['is_sold']): ?>
                                        <br><small style="color: #28a745;">✓ Sold</small>
                                    <?php endif; ?>
                                </td>
                                <td>
    <div class="action-buttons">
        <a href="edit_auction.php?id=<?= $auction['id'] ?>"
           class="btn btn-secondary btn-small">
            <i class="fas fa-edit"></i> Edit
        </a>
        <?php if ((int)($auction['bid_count'] ?? 0) > 0): ?>
        <button class="btn btn-secondary btn-small" style="background:#e67e22;color:#fff;"
                onclick="resetAuctionBids(<?= $auction['id'] ?>)" title="Delete all bids and return this vehicle to its starting price">
            <i class="fas fa-undo"></i> Reset Bids
        </button>
        <?php endif; ?>
        <button class="btn btn-danger btn-small"
                onclick="deleteAuction(<?= $auction['id'] ?>)">
            <i class="fas fa-trash"></i> Delete
        </button>
    </div>
</td>
                            </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Users Tab -->
        <div id="users" class="tab-content">
            <div class="card">
                <div class="card-header">
                    <h2>Manage Users</h2>
                    <a href="admin_email_centre.php?segment=inactive" class="btn btn-small">
                        <i class="fas fa-envelope"></i> Email the Inactive list
                    </a>
                </div>

                <!-- Segment filters -->
                <div class="seg-bar">
                    <button class="seg active" data-seg="all">All <span class="seg-n"><?= $userCounts['all'] ?></span></button>
                    <button class="seg" data-seg="active">Active <span class="seg-n"><?= $userCounts['active'] ?></span></button>
                    <button class="seg" data-seg="inactive">Inactive <span class="seg-n"><?= $userCounts['inactive'] ?></span></button>
                    <button class="seg" data-seg="suspended">Suspended <span class="seg-n"><?= $userCounts['suspended'] ?></span></button>
                    <input type="text" id="userSearchAdmin" placeholder="Search name, email or phone..." style="flex:1;min-width:180px;padding:8px 12px;border:1px solid #ddd;border-radius:6px;font-size:14px;">
                </div>

                <!-- Bulk toolbar -->
                <div id="userBulkBar" class="bulk-bar" style="display:none;">
                    <span><span class="bulk-count" id="userBulkCount">0</span> selected</span>
                    <button class="btn btn-small" style="background:#28a745;" onclick="bulkUserStatus('active')"><i class="fas fa-user-check"></i> Move to Active</button>
                    <button class="btn btn-small" style="background:#e0a800;" onclick="bulkUserStatus('inactive')"><i class="fas fa-user-clock"></i> Move to Inactive</button>
                    <button class="btn btn-small btn-danger" onclick="bulkUserStatus('suspended')"><i class="fas fa-user-slash"></i> Suspend</button>
                    <span class="bulk-spacer"></span>
                    <button class="btn btn-small" style="background:#6c757d;" onclick="clearUserSelection()"><i class="fas fa-times"></i> Clear</button>
                </div>

                <table>
                    <thead>
                        <tr>
                            <th style="width:36px;"><input type="checkbox" id="selectAllUsers" title="Select all"></th>
                            <th>Name</th>
                            <th>Email</th>
                            <th>Phone</th>
                            <th>Role</th>
                            <th>Status</th>
                            <th>Joined</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach($users as $user): ?>
                        <tr class="user-row-tr" data-status="<?= htmlspecialchars($user['status']) ?>"
                            data-search="<?= htmlspecialchars(strtolower($user['full_name'].' '.$user['email'].' '.($user['phone'] ?? ''))) ?>">
                            <td>
                                <?php if($user['role'] !== 'admin'): ?>
                                    <input type="checkbox" class="user-row-check" value="<?= (int)$user['id'] ?>">
                                <?php endif; ?>
                            </td>
                            <td><strong><?= htmlspecialchars($user['full_name']) ?></strong></td>
                            <td><a href="mailto:<?= htmlspecialchars($user['email']) ?>"><?= htmlspecialchars($user['email']) ?></a></td>
                            <td><?= htmlspecialchars($user['phone'] ?? 'N/A') ?></td>
                            <td>
                                <?php if($user['role'] === 'admin'): ?>
                                    <i class="fas fa-user-shield"></i>
                                <?php else: ?>
                                    <i class="fas fa-user"></i>
                                <?php endif; ?>
                                <?= ucfirst($user['role']) ?>
                            </td>
                            <td>
                                <?php
                                $stMap = [
                                    'active'    => ['status-active',    'check-circle', 'Active'],
                                    'inactive'  => ['status-pending',   'user-clock',   'Inactive'],
                                    'suspended' => ['status-suspended', 'ban',          'Suspended'],
                                ];
                                [$stCls, $stIcon, $stLbl] = $stMap[$user['status']] ?? $stMap['active'];
                                ?>
                                <span class="<?= $stCls ?>">
                                    <i class="fas fa-<?= $stIcon ?>"></i> <?= $stLbl ?>
                                </span>
                            </td>
                            <td><?= date('M d, Y', strtotime($user['created_at'])) ?></td>
                            <td>
                                <div class="action-buttons">
                                    <?php if($user['role'] !== 'admin'): ?>
                                        <?php if($user['status'] !== 'active'): ?>
                                            <button class="btn btn-small" style="background:#28a745;" onclick="updateUserStatus(<?= $user['id'] ?>, 'active')" title="Move to Active">
                                                <i class="fas fa-user-check"></i> Activate
                                            </button>
                                        <?php endif; ?>
                                        <?php if($user['status'] !== 'inactive'): ?>
                                            <button class="btn btn-small" style="background:#e0a800;" onclick="updateUserStatus(<?= $user['id'] ?>, 'inactive')" title="Move to the Inactive mailing list">
                                                <i class="fas fa-user-clock"></i> Inactive
                                            </button>
                                        <?php endif; ?>
                                        <?php if($user['status'] !== 'suspended'): ?>
                                            <button class="btn btn-secondary btn-small" onclick="updateUserStatus(<?= $user['id'] ?>, 'suspended')">
                                                <i class="fas fa-user-slash"></i> Suspend
                                            </button>
                                        <?php endif; ?>
                                        <button class="btn btn-danger btn-small" onclick="deleteUser(<?= $user['id'] ?>)">
                                            <i class="fas fa-trash"></i> Delete
                                        </button>
                                    <?php else: ?>
                                        <span style="color: #666; font-size: 12px;">Admin User</span>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Banking Tab -->
        <!-- Bidders Tab -->
        <div id="bidders" class="tab-content">
            <!-- Registration funnel -->
            <div class="stat-grid" style="margin-bottom:var(--s-6);">
                <div class="stat accent-amber">
                    <div class="stat-value"><?= $bidderCounts['pending_approval'] ?></div>
                    <div class="stat-label">Awaiting Approval</div>
                    <div class="stat-foot">Proof of payment submitted</div>
                </div>
                <div class="stat accent-green">
                    <div class="stat-value"><?= $bidderCounts['verified_bidder'] ?></div>
                    <div class="stat-label">Verified Bidders</div>
                    <div class="stat-foot">Can place bids</div>
                </div>
                <div class="stat accent-blue">
                    <div class="stat-value"><?= $bidderCounts['pending_payment'] ?></div>
                    <div class="stat-label">Awaiting Payment</div>
                    <div class="stat-foot">Banking details sent</div>
                </div>
                <div class="stat">
                    <div class="stat-value"><?= $bidderCounts['registered'] ?></div>
                    <div class="stat-label">Not Registered</div>
                    <div class="stat-foot">Haven't started</div>
                </div>
            </div>

            <!-- Approval queue -->
            <div class="card">
                <div class="card-header">
                    <h2><i class="fas fa-user-check"></i> Registration Approvals
                        <?php if (count($pendingBidders) > 0): ?>
                            <span class="count-badge"><?= count($pendingBidders) ?></span>
                        <?php endif; ?>
                    </h2>
                    <span class="text-muted" style="font-size:var(--fs-sm);">
                        Approving assigns a bidder number and emails the buyer.
                    </span>
                </div>

                <?php if (empty($pendingBidders)): ?>
                    <div class="empty-state" style="padding:var(--s-10) var(--s-5);">
                        <i class="fas fa-inbox"></i>
                        <h3>Nothing waiting</h3>
                        <p>Proof-of-payment submissions will appear here for review.</p>
                    </div>
                <?php else: ?>
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Buyer</th>
                                <th>Reference</th>
                                <th>Amount</th>
                                <th>Submitted</th>
                                <th>Proof</th>
                                <th>Decision</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($pendingBidders as $b): ?>
                            <tr id="bidderRow-<?= (int)$b['id'] ?>">
                                <td>
                                    <div class="user-info">
                                        <div class="user-avatar"><?= strtoupper(mb_substr($b['full_name'], 0, 1)) ?></div>
                                        <div class="user-details">
                                            <div class="user-name"><?= htmlspecialchars($b['full_name']) ?></div>
                                            <div class="user-email"><?= htmlspecialchars($b['email']) ?></div>
                                            <?php if (!empty($b['phone'])): ?>
                                                <div class="user-email"><?= htmlspecialchars($b['phone']) ?></div>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </td>
                                <td><strong><?= htmlspecialchars($b['bank_reference'] ?: momPaymentRef((int)$b['id'])) ?></strong></td>
                                <td><?= 'R' . number_format((float)($b['payment_amount'] ?: regFee()), 2) ?></td>
                                <td><?= $b['submitted_at'] || $b['pop_uploaded_at']
                                        ? date('d M Y H:i', strtotime($b['submitted_at'] ?: $b['pop_uploaded_at']))
                                        : '—' ?></td>
                                <td>
                                    <a href="serve_pop.php?user_id=<?= (int)$b['id'] ?>" target="_blank"
                                       class="btn btn-outline btn-small">
                                        <i class="fas fa-file-lines"></i> View
                                    </a>
                                </td>
                                <td>
                                    <div class="action-buttons">
                                        <button class="btn btn-small" style="background:var(--success);"
                                                onclick="approveBidder(<?= (int)$b['id'] ?>, '<?= htmlspecialchars(addslashes($b['full_name'])) ?>')">
                                            <i class="fas fa-check"></i> Approve
                                        </button>
                                        <button class="btn btn-danger btn-small"
                                                onclick="rejectBidder(<?= (int)$b['id'] ?>, '<?= htmlspecialchars(addslashes($b['full_name'])) ?>')">
                                            <i class="fas fa-xmark"></i> Reject
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>

            <!-- Verified roster -->
            <div class="card">
                <div class="card-header">
                    <h2><i class="fas fa-id-card"></i> Verified Bidders</h2>
                </div>
                <?php if (empty($verifiedBidders)): ?>
                    <p class="text-muted">No verified bidders yet.</p>
                <?php else: ?>
                    <table class="table">
                        <thead><tr><th>Bidder No.</th><th>Name</th><th>Email</th><th>Approved</th></tr></thead>
                        <tbody>
                        <?php foreach ($verifiedBidders as $v): ?>
                            <tr>
                                <td><strong style="color:var(--red);"><?= htmlspecialchars($v['bidder_number'] ?: '—') ?></strong></td>
                                <td><?= htmlspecialchars($v['full_name']) ?></td>
                                <td><?= htmlspecialchars($v['email']) ?></td>
                                <td><?= $v['pop_approved_at'] ? date('d M Y', strtotime($v['pop_approved_at'])) : '—' ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>
        </div>

        <div id="banking" class="tab-content">
            <div class="card bank-form">
                <div class="card-header">
                    <h2><i class="fas fa-university"></i> Banking Details</h2>
                </div>
                <p style="color:#666;margin-bottom:16px;">These details are emailed to users when you approve their request. Use <strong>Save &amp; Send to Pending</strong> to update the details and immediately email them to everyone currently waiting.</p>
                <form id="bankSettingsForm" style="max-width:680px;">
                    <div class="form-grid-2">
                        <div><label>Bank Name</label><input type="text" name="bank_name" value="<?= htmlspecialchars($bankSettings['bank_name']) ?>"></div>
                        <div><label>Account Name</label><input type="text" name="bank_account_name" value="<?= htmlspecialchars($bankSettings['bank_account_name']) ?>"></div>
                        <div><label>Account Number</label><input type="text" name="bank_account_no" value="<?= htmlspecialchars($bankSettings['bank_account_no']) ?>"></div>
                        <div><label>Branch Code</label><input type="text" name="bank_branch_code" value="<?= htmlspecialchars($bankSettings['bank_branch_code']) ?>"></div>
                        <div><label>Account Type</label><input type="text" name="bank_account_type" value="<?= htmlspecialchars($bankSettings['bank_account_type']) ?>"></div>
                        <div><label>Reference Note</label><input type="text" name="bank_reference_note" value="<?= htmlspecialchars($bankSettings['bank_reference_note']) ?>"></div>
                    </div>
                    <div style="margin-top:18px;display:flex;gap:10px;flex-wrap:wrap;">
                        <button type="submit" class="btn"><i class="fas fa-save"></i> Save</button>
                        <button type="button" id="saveSendBtn" class="btn btn-secondary"><i class="fas fa-paper-plane"></i> Save &amp; Send to Pending</button>
                    </div>
                </form>
            </div>

            <div class="card">
                <div class="card-header">
                    <h2>Pending Requests <span class="count-badge" id="bankReqCount"><?= count($pendingBankRequests) ?></span></h2>
                </div>
                <table>
                    <thead>
                        <tr><th>User</th><th>Email</th><th>Reason</th><th>Requested</th><th>Actions</th></tr>
                    </thead>
                    <tbody id="bankReqBody">
                        <?php if (empty($pendingBankRequests)): ?>
                            <tr><td colspan="5" style="text-align:center;padding:20px;color:#666;">No pending banking-detail requests.</td></tr>
                        <?php else: foreach ($pendingBankRequests as $r): ?>
                            <tr id="bankReq-<?= (int)$r['id'] ?>">
                                <td><strong><?= htmlspecialchars($r['full_name']) ?></strong></td>
                                <td><a href="mailto:<?= htmlspecialchars($r['email']) ?>"><?= htmlspecialchars($r['email']) ?></a></td>
                                <td><?= htmlspecialchars($r['reason'] ?: '—') ?></td>
                                <td><?= date('d M Y H:i', strtotime($r['created_at'])) ?></td>
                                <td>
                                    <div class="action-buttons">
                                        <button class="btn btn-small" style="background:#28a745;" onclick="approveBank(<?= (int)$r['id'] ?>)"><i class="fas fa-check"></i> Approve &amp; Send</button>
                                        <button class="btn btn-danger btn-small" onclick="rejectBank(<?= (int)$r['id'] ?>)"><i class="fas fa-times"></i> Reject</button>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Testimonials Tab -->
        <div id="testimonials" class="tab-content">
            <div class="card">
                <div class="card-header">
                    <h2><i class="fas fa-star"></i> Testimonials</h2>
                    <a href="testimonials.php" target="_blank" class="btn btn-secondary btn-small"><i class="fas fa-external-link-alt"></i> View public page</a>
                </div>

                <!-- Add / Edit form -->
                <form id="testimonialForm" class="bank-form" style="border-bottom:2px solid #f0f0f0;padding-bottom:20px;margin-bottom:20px;">
                    <input type="hidden" name="id" id="t_id" value="">
                    <div class="form-grid-2">
                        <div><label>Author Name *</label><input type="text" name="author_name" id="t_author_name" required></div>
                        <div><label>Author Role / Location</label><input type="text" name="author_role" id="t_author_role" placeholder="e.g. Verified Buyer — Centurion"></div>
                    </div>
                    <label style="margin-top:12px;">Testimonial *</label>
                    <textarea name="content" id="t_content" rows="3" required style="width:100%;padding:10px 12px;border:1px solid #ddd;border-radius:6px;font-family:inherit;font-size:14px;"></textarea>
                    <div class="form-grid-3" style="margin-top:12px;">
                        <div><label>Rating</label>
                            <select name="rating" id="t_rating" style="width:100%;padding:10px;border:1px solid #ddd;border-radius:6px;">
                                <option value="5">5 ★</option><option value="4">4 ★</option><option value="3">3 ★</option><option value="2">2 ★</option><option value="1">1 ★</option>
                            </select>
                        </div>
                        <div><label>Image URL (optional)</label><input type="text" name="image_url" id="t_image_url" placeholder="https://..."></div>
                        <div><label>Sort Order</label><input type="number" name="sort_order" id="t_sort_order" value="0"></div>
                    </div>
                    <div style="margin-top:16px;display:flex;gap:10px;">
                        <button type="submit" class="btn" id="t_submit"><i class="fas fa-plus"></i> Add Testimonial</button>
                        <button type="button" class="btn btn-secondary" id="t_cancel" style="display:none;" onclick="resetTestimonialForm()">Cancel edit</button>
                    </div>
                </form>

                <table>
                    <thead>
                        <tr><th>Author</th><th>Testimonial</th><th>Rating</th><th>Active</th><th>Order</th><th>Actions</th></tr>
                    </thead>
                    <tbody id="testimonialBody">
                        <?php if (empty($allTestimonials)): ?>
                            <tr><td colspan="6" style="text-align:center;padding:20px;color:#666;">No testimonials yet. Add one above.</td></tr>
                        <?php else: foreach ($allTestimonials as $t): ?>
                            <tr>
                                <td><strong><?= htmlspecialchars($t['author_name']) ?></strong><br><small style="color:#888;"><?= htmlspecialchars($t['author_role'] ?? '') ?></small></td>
                                <td><small><?= htmlspecialchars(mb_strimwidth($t['content'], 0, 90, '…')) ?></small></td>
                                <td style="color:#f5a623;white-space:nowrap;"><?= str_repeat('★', (int)$t['rating']) ?></td>
                                <td>
                                    <?php if ($t['is_active']): ?>
                                        <span class="status-active"><i class="fas fa-check-circle"></i> Yes</span>
                                    <?php else: ?>
                                        <span class="status-suspended"><i class="fas fa-eye-slash"></i> No</span>
                                    <?php endif; ?>
                                </td>
                                <td><?= (int)$t['sort_order'] ?></td>
                                <td>
                                    <div class="action-buttons">
                                        <button class="btn btn-secondary btn-small" onclick='editTestimonial(<?= json_encode($t, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'><i class="fas fa-edit"></i></button>
                                        <button class="btn btn-small" style="background:#6c757d;" onclick="toggleTestimonial(<?= (int)$t['id'] ?>)"><i class="fas fa-eye"></i></button>
                                        <button class="btn btn-danger btn-small" onclick="deleteTestimonial(<?= (int)$t['id'] ?>)"><i class="fas fa-trash"></i></button>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <div id="setTimesModal" style="display:none; position:fixed; z-index:1001; left:0; top:0; width:100%; height:100%; overflow:auto; background-color:rgba(0,0,0,0.4);">
        <div style="background-color:#fefefe; margin:15% auto; padding:20px; border:1px solid #888; width:80%; max-width:500px; border-radius:8px;">
            <span id="closeModal" style="color:#aaa; float:right; font-size:28px; font-weight:bold; cursor:pointer;">&times;</span>
            <h2>Set Auction Times for All Vehicles</h2>
            <form id="setTimesForm">
                <div style="margin-bottom:15px;">
                    <label for="start_time">Start Time:</label>
                    <input type="datetime-local" id="start_time" name="start_time" required style="width:100%; padding:8px; border:1px solid #ccc; border-radius:4px;">
                </div>
                <div style="margin-bottom:15px;">
                    <label for="end_time">End Time:</label>
                    <input type="datetime-local" id="end_time" name="end_time" required style="width:100%; padding:8px; border:1px solid #ccc; border-radius:4px;">
                </div>
                <button type="submit" class="btn">Set Times</button>
            </form>
        </div>
    </div>

    <!-- Bulk Set Times Modal (selected vehicles only) -->
    <div id="bulkTimesModal" style="display:none; position:fixed; z-index:1001; left:0; top:0; width:100%; height:100%; overflow:auto; background-color:rgba(0,0,0,0.4);">
        <div style="background-color:#fefefe; margin:12% auto; padding:20px; border:1px solid #888; width:90%; max-width:500px; border-radius:8px;">
            <span id="closeBulkTimes" style="color:#aaa; float:right; font-size:28px; font-weight:bold; cursor:pointer;">&times;</span>
            <h2>Set Times — <span id="bulkTimesCount">0</span> Selected</h2>
            <p style="color:#666; font-size:14px; margin:6px 0 14px;">Applies to the selected vehicles. Sold vehicles are skipped.</p>
            <form id="bulkTimesForm">
                <div style="margin-bottom:15px;">
                    <label for="bulk_start_time">Start Time:</label>
                    <input type="datetime-local" id="bulk_start_time" name="start_time" required style="width:100%; padding:8px; border:1px solid #ccc; border-radius:4px;">
                </div>
                <div style="margin-bottom:15px;">
                    <label for="bulk_end_time">End Time:</label>
                    <input type="datetime-local" id="bulk_end_time" name="end_time" required style="width:100%; padding:8px; border:1px solid #ccc; border-radius:4px;">
                </div>
                <button type="submit" class="btn">Apply to Selected</button>
            </form>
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

        async function deleteAuction(auctionId) {
            if(confirm('Are you sure you want to delete this auction? This will also delete all associated bids.')) {
                const formData = new FormData();
                formData.append('action', 'delete');
                formData.append('auction_id', auctionId);
                
                try {
                    const response = await fetch('process_auction.php', {
                        method: 'POST',
                        body: formData
                    });
                    
                    const result = await response.json();
                    
                    if(result.success) {
                        showAlert('success', result.message);
                        setTimeout(() => location.reload(), 1500);
                    } else {
                        showAlert('error', result.message);
                    }
                } catch(error) {
                    showAlert('error', 'An error occurred. Please try again.');
                }
            }
        }

        async function resetAuctionBids(auctionId) {
            if(confirm('Delete all bids on this vehicle and return it to its starting price? This cannot be undone.')) {
                const formData = new FormData();
                formData.append('action', 'reset_bids');
                formData.append('auction_id', auctionId);

                try {
                    const response = await fetch('process_auction.php', {
                        method: 'POST',
                        body: formData
                    });

                    const result = await response.json();

                    if(result.success) {
                        showAlert('success', result.message);
                        setTimeout(() => location.reload(), 1500);
                    } else {
                        showAlert('error', result.message);
                    }
                } catch(error) {
                    showAlert('error', 'An error occurred. Please try again.');
                }
            }
        }

        async function updateUserStatus(userId, status) {
            const action = status === 'active' ? 'activate' : 'suspend';
            if(confirm(`Are you sure you want to ${action} this user?`)) {
                const formData = new FormData();
                formData.append('action', 'update_user_status');
                formData.append('user_id', userId);
                formData.append('status', status);
                
                try {
                    const response = await fetch('process_auction.php', {
                        method: 'POST',
                        body: formData
                    });
                    
                    const result = await response.json();
                    
                    if(result.success) {
                        showAlert('success', result.message);
                        setTimeout(() => location.reload(), 1500);
                    } else {
                        showAlert('error', result.message);
                    }
                } catch(error) {
                    showAlert('error', 'An error occurred. Please try again.');
                }
            }
        }

        async function deleteUser(userId) {
            if(confirm('Are you sure you want to delete this user? This action cannot be undone.')) {
                const formData = new FormData();
                formData.append('action', 'delete_user');
                formData.append('user_id', userId);
                
                try {
                    const response = await fetch('process_auction.php', {
                        method: 'POST',
                        body: formData
                    });
                    
                    const result = await response.json();
                    
                    if(result.success) {
                        showAlert('success', result.message);
                        setTimeout(() => location.reload(), 1500);
                    } else {
                        showAlert('error', result.message);
                    }
                } catch(error) {
                    showAlert('error', 'An error occurred. Please try again.');
                }
            }
        }

        function showAlert(type, message) {
            const alertBox = document.getElementById('alertBox');
            alertBox.className = 'alert alert-' + type + ' show';
            alertBox.textContent = message;
            
            setTimeout(() => {
                alertBox.classList.remove('show');
            }, 5000);
        }

        // Check for URL parameters to show alerts
        const urlParams = new URLSearchParams(window.location.search);
        if(urlParams.get('message')) {
            showAlert('success', urlParams.get('message'));
        }

        const setTimesModal = document.getElementById('setTimesModal');
        const setAllTimesBtn = document.getElementById('set-all-times-btn');
        const closeModal = document.getElementById('closeModal');

        setAllTimesBtn.onclick = () => setTimesModal.style.display = 'block';
        closeModal.onclick = () => setTimesModal.style.display = 'none';
        window.onclick = (event) => {
            if (event.target == setTimesModal) {
                setTimesModal.style.display = 'none';
    }
}

document.getElementById('refresh-all-btn').addEventListener('click', async function() {
    if (!confirm('Refresh ALL unsold vehicles? This will set them active, reset their timers to 14 days from now, and clear any sold flag.')) {
        return;
    }
    try {
        const response = await fetch('refresh_all_auctions.php', {
            method: 'POST'
        });
        const result = await response.json();
        if (result.success) {
            showAlert('success', result.message);
            setTimeout(() => location.reload(), 1500);
        } else {
            showAlert('error', result.message);
        }
    } catch (error) {
        showAlert('error', 'An error occurred. Please try again.');
    }
});

document.getElementById('reset-all-bids-btn').addEventListener('click', async function() {
    if (!confirm('Delete ALL bids on every unsold vehicle and return them to their starting price? This cannot be undone.')) {
        return;
    }
    try {
        const formData = new FormData();
        formData.append('action', 'reset_all_bids');
        const response = await fetch('process_auction.php', { method: 'POST', body: formData });
        const result = await response.json();
        if (result.success) {
            showAlert('success', result.message);
            setTimeout(() => location.reload(), 1500);
        } else {
            showAlert('error', result.message);
        }
    } catch (error) {
        showAlert('error', 'An error occurred. Please try again.');
    }
});

document.getElementById('setTimesForm').addEventListener('submit', async function(e) {
    e.preventDefault();
    if (confirm('Are you sure you want to set these times for ALL auctions?')) {
        const formData = new FormData();
        formData.append('start_time', document.getElementById('start_time').value);
        formData.append('end_time', document.getElementById('end_time').value);
        
        try {
            const response = await fetch('set_all_auctions_time.php', {
                method: 'POST',
                body: formData
            });
            const result = await response.json();
            if (result.success) {
                showAlert('success', result.message);
                setTimesModal.style.display = 'none';
                setTimeout(() => location.reload(), 1500);
            } else {
                showAlert('error', result.message);
            }
        } catch(error) {
            showAlert('error', 'An error occurred. Please try again.');
        }
    }
});

// ===================================================
// BULK AUCTION MANAGEMENT
// ===================================================
const selectAllAuctions = document.getElementById('selectAllAuctions');
const bulkBar = document.getElementById('bulkBar');
const bulkCountEl = document.getElementById('bulkCount');

function rowChecks() {
    return Array.from(document.querySelectorAll('.row-check'));
}
function getSelectedIds() {
    return rowChecks().filter(c => c.checked).map(c => c.value);
}
function updateBulkBar() {
    const all = rowChecks();
    const selected = all.filter(c => c.checked);
    if (bulkCountEl) bulkCountEl.textContent = selected.length;
    if (bulkBar) bulkBar.style.display = selected.length ? 'flex' : 'none';
    if (selectAllAuctions) {
        selectAllAuctions.checked = all.length > 0 && selected.length === all.length;
        selectAllAuctions.indeterminate = selected.length > 0 && selected.length < all.length;
    }
    all.forEach(c => c.closest('tr').classList.toggle('row-selected', c.checked));
}
if (selectAllAuctions) {
    selectAllAuctions.addEventListener('change', () => {
        rowChecks().forEach(c => c.checked = selectAllAuctions.checked);
        updateBulkBar();
    });
}
rowChecks().forEach(c => c.addEventListener('change', updateBulkBar));

function clearSelection() {
    rowChecks().forEach(c => c.checked = false);
    if (selectAllAuctions) selectAllAuctions.checked = false;
    updateBulkBar();
}

async function postBulk(action, extra, confirmMsg) {
    const ids = getSelectedIds();
    if (!ids.length) { showAlert('error', 'Please select at least one vehicle.'); return; }
    if (confirmMsg && !confirm(confirmMsg)) return;
    const fd = new FormData();
    fd.append('action', action);
    ids.forEach(id => fd.append('ids[]', id));
    if (extra) Object.keys(extra).forEach(k => fd.append(k, extra[k]));
    try {
        const res = await fetch('process_auction.php', { method: 'POST', body: fd });
        const result = await res.json();
        if (result.success) {
            showAlert('success', result.message);
            setTimeout(() => location.reload(), 1200);
        } else {
            showAlert('error', result.message);
        }
    } catch (e) {
        showAlert('error', 'An error occurred. Please try again.');
    }
}

function bulkDelete() {
    const n = getSelectedIds().length;
    postBulk('bulk_delete', {}, `Delete ${n} selected vehicle(s)? This also removes their bids and images and cannot be undone.`);
}
function bulkMarkSold() {
    const n = getSelectedIds().length;
    postBulk('bulk_mark_sold', {}, `Add ${n} selected vehicle(s) to Sold Vehicles? Each is closed and marked sold at its highest bid.`);
}
function bulkSetStatus(status) {
    const n = getSelectedIds().length;
    postBulk('bulk_set_status', { status: status }, `Set ${n} selected vehicle(s) to "${status}"? (sold vehicles are skipped)`);
}
function bulkResetBids() {
    const n = getSelectedIds().length;
    postBulk('bulk_reset_bids', {}, `Delete all bids on ${n} selected vehicle(s) and return them to their starting price? This cannot be undone.`);
}

// Bulk Set Times modal
const bulkTimesModal = document.getElementById('bulkTimesModal');
function bulkSetTimes() {
    if (!getSelectedIds().length) { showAlert('error', 'Please select at least one vehicle.'); return; }
    document.getElementById('bulkTimesCount').textContent = getSelectedIds().length;
    bulkTimesModal.style.display = 'block';
}
document.getElementById('closeBulkTimes').onclick = () => bulkTimesModal.style.display = 'none';
window.addEventListener('click', (event) => {
    if (event.target === bulkTimesModal) bulkTimesModal.style.display = 'none';
});
document.getElementById('bulkTimesForm').addEventListener('submit', function(e) {
    e.preventDefault();
    const start = document.getElementById('bulk_start_time').value;
    const end = document.getElementById('bulk_end_time').value;
    if (!start || !end) { showAlert('error', 'Please provide both start and end time.'); return; }
    bulkTimesModal.style.display = 'none';
    postBulk('bulk_set_times', { start_time: start, end_time: end });
});

updateBulkBar();

// ===================================================
// USER SEGMENTS + BULK USER ACTIONS
// ===================================================
let currentSeg = 'all';

function applyUserFilter() {
    const q = (document.getElementById('userSearchAdmin')?.value || '').trim().toLowerCase();
    document.querySelectorAll('.user-row-tr').forEach(tr => {
        const segOk = currentSeg === 'all' || tr.dataset.status === currentSeg;
        const qOk = !q || (tr.dataset.search || '').includes(q);
        tr.style.display = (segOk && qOk) ? '' : 'none';
        // Never keep a hidden row selected
        if (!(segOk && qOk)) {
            const c = tr.querySelector('.user-row-check');
            if (c) c.checked = false;
        }
    });
    updateUserBulkBar();
}

document.querySelectorAll('.seg').forEach(btn => {
    btn.addEventListener('click', function () {
        document.querySelectorAll('.seg').forEach(b => b.classList.remove('active'));
        this.classList.add('active');
        currentSeg = this.dataset.seg;
        applyUserFilter();
    });
});
document.getElementById('userSearchAdmin')?.addEventListener('input', applyUserFilter);

function userChecksAll() { return Array.from(document.querySelectorAll('.user-row-check')); }
function visibleUserChecks() {
    return userChecksAll().filter(c => c.closest('tr').style.display !== 'none');
}
function getSelectedUserIds() { return userChecksAll().filter(c => c.checked).map(c => c.value); }

function updateUserBulkBar() {
    const sel = getSelectedUserIds();
    const bar = document.getElementById('userBulkBar');
    const cnt = document.getElementById('userBulkCount');
    if (cnt) cnt.textContent = sel.length;
    if (bar) bar.style.display = sel.length ? 'flex' : 'none';
    const all = visibleUserChecks();
    const selAll = document.getElementById('selectAllUsers');
    if (selAll) {
        const selVisible = all.filter(c => c.checked);
        selAll.checked = all.length > 0 && selVisible.length === all.length;
        selAll.indeterminate = selVisible.length > 0 && selVisible.length < all.length;
    }
    userChecksAll().forEach(c => c.closest('tr').classList.toggle('row-selected', c.checked));
}

document.getElementById('selectAllUsers')?.addEventListener('change', function () {
    visibleUserChecks().forEach(c => c.checked = this.checked);
    updateUserBulkBar();
});
userChecksAll().forEach(c => c.addEventListener('change', updateUserBulkBar));

function clearUserSelection() {
    userChecksAll().forEach(c => c.checked = false);
    const s = document.getElementById('selectAllUsers');
    if (s) s.checked = false;
    updateUserBulkBar();
}

async function bulkUserStatus(status) {
    const ids = getSelectedUserIds();
    if (!ids.length) { showAlert('error', 'Please select at least one user.'); return; }
    const label = status === 'inactive' ? 'the Inactive mailing list' : status;
    if (!confirm(`Move ${ids.length} selected user(s) to ${label}?`)) return;

    const fd = new FormData();
    fd.append('action', 'bulk_user_status');
    fd.append('status', status);
    ids.forEach(id => fd.append('ids[]', id));
    try {
        const res = await fetch('process_auction.php', { method: 'POST', body: fd });
        const r = await res.json();
        showAlert(r.success ? 'success' : 'error', r.message);
        if (r.success) setTimeout(() => location.reload(), 1200);
    } catch (e) {
        showAlert('error', 'An error occurred. Please try again.');
    }
}

updateUserBulkBar();

// ===================================================
// BIDDER REGISTRATION APPROVALS
// ===================================================
async function approveBidder(userId, name) {
    const num = prompt(
        'Approve ' + name + ' as a verified bidder?\n\n' +
        'Bidder number (leave blank to auto-assign the next one):',
        ''
    );
    if (num === null) return;   // cancelled

    const fd = new FormData();
    fd.append('action', 'approve_pop');
    fd.append('user_id', userId);
    fd.append('bidder_number', num.trim());

    try {
        const res = await fetch('process_bidder.php', { method: 'POST', body: fd });
        const r = await res.json();
        showAlert(r.success ? 'success' : 'error', r.message);
        if (r.success) {
            const row = document.getElementById('bidderRow-' + userId);
            if (row) row.remove();
            setTimeout(() => location.reload(), 1600);
        }
    } catch (e) {
        showAlert('error', 'An error occurred. Please try again.');
    }
}

async function rejectBidder(userId, name) {
    const reason = prompt(
        'Reject ' + name + '’s proof of payment?\n\n' +
        'Tell them what to fix — this is emailed to them:',
        ''
    );
    if (reason === null) return;
    if (!reason.trim()) {
        showAlert('error', 'A reason is required so the buyer knows what to correct.');
        return;
    }

    const fd = new FormData();
    fd.append('action', 'reject_pop');
    fd.append('user_id', userId);
    fd.append('reason', reason.trim());

    try {
        const res = await fetch('process_bidder.php', { method: 'POST', body: fd });
        const r = await res.json();
        showAlert(r.success ? 'success' : 'error', r.message);
        if (r.success) {
            const row = document.getElementById('bidderRow-' + userId);
            if (row) row.remove();
            setTimeout(() => location.reload(), 1600);
        }
    } catch (e) {
        showAlert('error', 'An error occurred. Please try again.');
    }
}

// ===================================================
// BANKING
// ===================================================
async function postJSON(url, data, confirmMsg) {
    if (confirmMsg && !confirm(confirmMsg)) return null;
    const fd = new FormData();
    Object.keys(data).forEach(k => fd.append(k, data[k]));
    try {
        const res = await fetch(url, { method: 'POST', body: fd });
        return await res.json();
    } catch (e) {
        showAlert('error', 'A network error occurred.');
        return null;
    }
}

const bankSettingsForm = document.getElementById('bankSettingsForm');
if (bankSettingsForm) {
    bankSettingsForm.addEventListener('submit', async function(e) {
        e.preventDefault();
        const fd = new FormData(this);
        fd.append('action', 'save_bank_settings');
        try {
            const res = await fetch('process_banking.php', { method: 'POST', body: fd });
            const r = await res.json();
            showAlert(r.success ? 'success' : 'error', r.message);
        } catch (_) { showAlert('error', 'An error occurred.'); }
    });
    document.getElementById('saveSendBtn').addEventListener('click', async function() {
        if (!confirm('Save banking details and email them to ALL pending requesters now?')) return;
        const fd = new FormData(bankSettingsForm);
        fd.append('action', 'save_and_send');
        try {
            const res = await fetch('process_banking.php', { method: 'POST', body: fd });
            const r = await res.json();
            showAlert(r.success ? 'success' : 'error', r.message);
            if (r.success) setTimeout(() => location.reload(), 1600);
        } catch (_) { showAlert('error', 'An error occurred.'); }
    });
}

async function approveBank(id) {
    const r = await postJSON('process_banking.php', { action: 'approve_bank_request', request_id: id }, 'Approve this request and email the banking details to the user?');
    if (!r) return;
    showAlert(r.success ? 'success' : 'error', r.message);
    if (r.success) removeBankRow(id);
}
async function rejectBank(id) {
    const r = await postJSON('process_banking.php', { action: 'reject_bank_request', request_id: id }, 'Reject this request?');
    if (!r) return;
    showAlert(r.success ? 'success' : 'error', r.message);
    if (r.success) removeBankRow(id);
}
function removeBankRow(id) {
    const row = document.getElementById('bankReq-' + id);
    if (row) row.remove();
    const c = document.getElementById('bankReqCount');
    if (c) c.textContent = Math.max(0, parseInt(c.textContent || '0') - 1);
    const body = document.getElementById('bankReqBody');
    if (body && !body.querySelector('tr[id^="bankReq-"]')) {
        body.innerHTML = '<tr><td colspan="5" style="text-align:center;padding:20px;color:#666;">No pending banking-detail requests.</td></tr>';
    }
}

// ===================================================
// TESTIMONIALS
// ===================================================
const testimonialForm = document.getElementById('testimonialForm');
if (testimonialForm) {
    testimonialForm.addEventListener('submit', async function(e) {
        e.preventDefault();
        const fd = new FormData(this);
        fd.append('action', document.getElementById('t_id').value ? 'update' : 'create');
        try {
            const res = await fetch('process_testimonials.php', { method: 'POST', body: fd });
            const r = await res.json();
            showAlert(r.success ? 'success' : 'error', r.message);
            if (r.success) setTimeout(() => location.reload(), 1000);
        } catch (_) { showAlert('error', 'An error occurred.'); }
    });
}
function editTestimonial(t) {
    document.getElementById('t_id').value = t.id;
    document.getElementById('t_author_name').value = t.author_name || '';
    document.getElementById('t_author_role').value = t.author_role || '';
    document.getElementById('t_content').value = t.content || '';
    document.getElementById('t_rating').value = t.rating || 5;
    document.getElementById('t_image_url').value = t.image_url || '';
    document.getElementById('t_sort_order').value = t.sort_order || 0;
    document.getElementById('t_submit').innerHTML = '<i class="fas fa-save"></i> Update Testimonial';
    document.getElementById('t_cancel').style.display = 'inline-flex';
    testimonialForm.scrollIntoView({ behavior: 'smooth' });
}
function resetTestimonialForm() {
    testimonialForm.reset();
    document.getElementById('t_id').value = '';
    document.getElementById('t_submit').innerHTML = '<i class="fas fa-plus"></i> Add Testimonial';
    document.getElementById('t_cancel').style.display = 'none';
}
async function toggleTestimonial(id) {
    const r = await postJSON('process_testimonials.php', { action: 'toggle', id: id });
    if (!r) return;
    showAlert(r.success ? 'success' : 'error', r.message);
    if (r.success) setTimeout(() => location.reload(), 800);
}
async function deleteTestimonial(id) {
    const r = await postJSON('process_testimonials.php', { action: 'delete', id: id }, 'Delete this testimonial?');
    if (!r) return;
    showAlert(r.success ? 'success' : 'error', r.message);
    if (r.success) setTimeout(() => location.reload(), 800);
}
    </script>
</body>
</html>
