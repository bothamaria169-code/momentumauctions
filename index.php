<?php
session_start();
require 'config.php';
require_once __DIR__ . '/seo.php';
require_once 'classes/DateTimeHelper.php';

// Get all available makes from the database
$makes = [];
try {
    $stmt = $pdo->query("SELECT id, name FROM makes ORDER BY name ASC");
    $makes = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Database error fetching makes: " . $e->getMessage());
    // Fallback or handle error gracefully
}

// Get all available years from the database (for the Year filter dropdown)
$years = [];
try {
    $stmt = $pdo->query("SELECT DISTINCT year FROM auctions WHERE year IS NOT NULL ORDER BY year DESC");
    $years = $stmt->fetchAll(PDO::FETCH_COLUMN);
} catch (PDOException $e) {
    error_log("Database error fetching years: " . $e->getMessage());
}

// Get search parameters
$selectedMake = $_GET['make'] ?? ''; // New parameter for selected make
$search = $_GET['search'] ?? '';
$minPrice = $_GET['min_price'] ?? '';
$maxPrice = $_GET['max_price'] ?? '';
$selectedYear = $_GET['year'] ?? '';
$selectedFuelType = $_GET['fuel_type'] ?? '';
$selectedTransmission = $_GET['transmission'] ?? '';
$sortBy = isset($_GET['sort_by']) ? trim($_GET['sort_by']) : 'newest';

// Pagination for homepage - show only 6 cars
$carsPerPage = 6;
$currentPage = 1; // Homepage always shows first page
$offset = 0;

// Helper function for safe output
function safeOutput($value, $default = '') {
    return htmlspecialchars($value ?? $default, ENT_QUOTES, 'UTF-8');
}

// Build WHERE clause
$whereConditions = ["a.status = 'active'"];
$params = [];

if ($selectedMake) {
    if (is_numeric($selectedMake)) {
        $whereConditions[] = "a.make_id = :make_id";
        $params[':make_id'] = intval($selectedMake);
    } else {
        $whereConditions[] = "m.name LIKE :make_name";
        $params[':make_name'] = "%" . $selectedMake . "%";
    }
}

if ($search) {
    // Only search on item_name, description, and year for text search
    $whereConditions[] = "(a.item_name LIKE :search1 OR a.description LIKE :search2 OR CAST(a.year AS CHAR) LIKE :search3)";
    $params[':search1'] = "%$search%";
    $params[':search2'] = "%$search%";
    $params[':search3'] = "%$search%";
}

if ($minPrice !== '') {
    $whereConditions[] = "a.start_price >= :min_price";
    $params[':min_price'] = floatval($minPrice);
}

if ($maxPrice !== '') {
    $whereConditions[] = "a.start_price <= :max_price";
    $params[':max_price'] = floatval($maxPrice);
}

if ($selectedYear !== '') {
    $whereConditions[] = "a.year = :year";
    $params[':year'] = intval($selectedYear);
}

if ($selectedFuelType !== '') {
    $whereConditions[] = "a.fuel_type = :fuel_type";
    $params[':fuel_type'] = $selectedFuelType;
}

if ($selectedTransmission !== '') {
    $whereConditions[] = "a.transmission = :transmission";
    $params[':transmission'] = $selectedTransmission;
}

$whereClause = count($whereConditions) > 0 ? implode(' AND ', $whereConditions) : "a.status = 'active'";

// Get active auctions with bid information and time calculations
$query = "
    SELECT 
        a.*,
        m.name as make_name,
        (SELECT MAX(bid_amount) FROM bids WHERE auction_id = a.id) as current_bid,
        (SELECT u.full_name FROM bids b JOIN users u ON b.user_id = u.id WHERE b.auction_id = a.id ORDER BY b.bid_amount DESC LIMIT 1) as highest_bidder,
        (SELECT COUNT(*) FROM bids WHERE auction_id = a.id) as bid_count,
        (SELECT COUNT(DISTINCT user_id) FROM bids WHERE auction_id = a.id) as unique_bidders,
        CASE 
            WHEN a.end_time IS NULL THEN NULL
            WHEN a.end_time > NOW() THEN TIMESTAMPDIFF(SECOND, NOW(), a.end_time)
            ELSE 0
        END as seconds_remaining,
        CASE 
            WHEN a.end_time IS NOT NULL AND a.end_time <= NOW() THEN 1
            ELSE 0
        END as is_expired,
        CASE 
            WHEN a.start_time IS NOT NULL AND a.start_time > NOW() THEN 1
            ELSE 0
        END as is_upcoming
    FROM auctions a 
    LEFT JOIN makes m ON a.make_id = m.id
    WHERE $whereClause
    ORDER BY a.created_at DESC
    LIMIT $carsPerPage
";

try {
    $stmt = $pdo->prepare($query);
    $stmt->execute($params);
    $auctions = $stmt->fetchAll();
} catch (PDOException $e) {
    error_log("Database error: " . $e->getMessage());
    $auctions = [];
}

// Get recent winning bids for the ticker
try {
    $stmt = $pdo->query("
        SELECT 
            b.*,
            a.item_name,
            a.image_url,
            CASE 
                WHEN a.status = 'closed' THEN 'win'
                ELSE 'bid'
            END as type
        FROM bids b 
        LEFT JOIN auctions a ON b.auction_id = a.id 
        WHERE b.bid_amount = (
            SELECT MAX(bid_amount) 
            FROM bids 
            WHERE auction_id = b.auction_id
        )
        ORDER BY b.bid_time DESC 
        LIMIT 15
    ");
    $recentWins = $stmt->fetchAll();
} catch (PDOException $e) {
    error_log("Database error: " . $e->getMessage());
    $recentWins = [];
}

// Get statistics
$totalAuctions = 0;
$totalBids = 0;
$activeBidders = 0;
$totalValue = 0;

try {
    $stmt = $pdo->query("SELECT COUNT(*) as total_auctions FROM auctions WHERE status = 'active'");
    $totalAuctions = $stmt->fetch()['total_auctions'];
    
    $stmt = $pdo->query("SELECT COUNT(*) as total_bids FROM bids");
    $totalBids = $stmt->fetch()['total_bids'];
    
    $stmt = $pdo->query("SELECT COUNT(DISTINCT user_id) as active_bidders FROM bids WHERE bid_time >= NOW() - INTERVAL 7 DAY");
    $activeBidders = $stmt->fetch()['active_bidders'];
    
    $stmt = $pdo->query("SELECT SUM(bid_amount) as total_value FROM bids WHERE bid_amount = (SELECT MAX(bid_amount) FROM bids b2 WHERE b2.auction_id = bids.auction_id)");
    $result = $stmt->fetch();
    $totalValue = $result['total_value'] ?: 0;
} catch (PDOException $e) {
    error_log("Database error: " . $e->getMessage());
}

// Check if user is logged in
$isLoggedIn = isset($_SESSION['user_id']);
$userName = $_SESSION['user_name'] ?? '';
$userRole = $_SESSION['user_role'] ?? '';


?>
<!DOCTYPE html>
<html lang="en">
<head>
<?php seo_head([
    'title'       => 'Car Auctions South Africa | Bank Repossessed Vehicles from R20 000',
    'title_raw'   => true,
    'description' => 'Live online vehicle auctions in South Africa. Bid on bank-repossessed cars, bakkies and SUVs from R20 000. Delivery across SA, Botswana and Zimbabwe.',
    'canonical'   => '',
]); ?>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
</head>
<body>
 <!-- NAVIGATION -->
    <?php include __DIR__ . '/nav.php'; ?>


<!-- NAVIGATION - COPY THIS TO ALL PAGES -->



    <!-- Hero Section -->
    <section class="hero">
        <div class="container">
            <div class="hero-content">
                <h1>Live Vehicle Auctions<br>Real People, Real Wins</h1>
                <p>Join thousands of bidders competing for premium bank-repossessed vehicles. Place your bid and drive away with your dream car at unbeatable prices.</p>
            </div>
        </div>
    </section>

    <!-- Search & Filter Section -->
    <div class="container">
        <?php
        $searchFormAction = 'auctions.php';
        $sortOptions = [
            'newest' => 'Newest First',
            'price_low' => 'Price: Low to High',
            'price_high' => 'Price: High to Low',
            'most_bids' => 'Most Bids',
            'ending_soon' => 'Ending Soon',
        ];
        include 'search-filter.php';
        ?>
    </div>

    <!-- Stats -->
    <section class="hero" style="padding: 40px 0; background: linear-gradient(135deg, #1a1a2e 0%, #16213e 100%);">
        <div class="container">
            <div class="hero-stats">
                <div class="hero-stat">
                    <div class="hero-stat-number"><?= $totalAuctions ?></div>
                    <div class="hero-stat-label">Live Auctions</div>
                </div>
                <div class="hero-stat">
                    <div class="hero-stat-number"><?= $totalBids ?></div>
                    <div class="hero-stat-label">Total Bids</div>
                </div>
                <div class="hero-stat">
                    <div class="hero-stat-number"><?= $activeBidders ?></div>
                    <div class="hero-stat-label">Active Bidders</div>
                </div>
                <div class="hero-stat">
                    <div class="hero-stat-number">R<?= number_format($totalValue ?: 0, 2) ?></div>
                    <div class="hero-stat-label">Total Value</div>
                </div>
            </div>
        </div>
    </section>


    <!-- Live Bidding Updates -->
    <section class="section-sm">
        <div class="container">
    <!-- Live Bidding Ticker -->
    <div class="live-ticker">
        <div class="ticker-header">
            <i class="fas fa-bolt"></i>
            LIVE BIDDING UPDATES
        </div>
        <div class="ticker-container">
            <div class="ticker-content" id="tickerContent">
                <?php if(empty($recentWins)): ?>
                    <!-- Fallback data if no bids in database -->
                    <div class="ticker-item">
                        <div class="ticker-avatar">MW</div>
                        <div class="ticker-info">
                            <div class="ticker-bidder">Mike Wilson</div>
                            <div class="ticker-amount">R245,000.00</div>
                            <div class="ticker-vehicle">2017 Ford Ranger</div>
                            <div class="ticker-win">LEADING</div>
                        </div>
                    </div>
                    <div class="ticker-item">
                        <div class="ticker-avatar">JS</div>
                        <div class="ticker-info">
                            <div class="ticker-bidder">John Smith</div>
                            <div class="ticker-amount">R180,500.00</div>
                            <div class="ticker-vehicle">2020 VW Polo</div>
                            <div class="ticker-win">LEADING</div>
                        </div>
                    </div>
                    <div class="ticker-item">
                        <div class="ticker-avatar">SJ</div>
                        <div class="ticker-info">
                            <div class="ticker-bidder">Sarah Johnson</div>
                            <div class="ticker-amount">R130,250.00</div>
                            <div class="ticker-vehicle">2018 Toyota Corolla</div>
                            <div class="ticker-win">LEADING</div>
                        </div>
                    </div>
                <?php else: ?>
                    <?php foreach(array_merge($recentWins, $recentWins) as $bid): 
                        $initials = substr($bid['bidder_name'] ?? 'AU', 0, 2);
                        $bidderName = htmlspecialchars($bid['bidder_name'] ?? 'Anonymous User');
                        $bidAmount = number_format($bid['bid_amount'] ?? 0, 2);
                        $itemName = htmlspecialchars($bid['item_name'] ?? 'Vehicle');
                        $type = $bid['type'] ?? 'bid';
                    ?>
                    <div class="ticker-item">
                        <div class="ticker-avatar"><?= strtoupper($initials) ?></div>
                        <div class="ticker-info">
                            <div class="ticker-bidder"><?= $bidderName ?></div>
                            <div class="ticker-amount">R<?= $bidAmount ?></div>
                            <div class="ticker-vehicle"><?= $itemName ?></div>
                            <div class="ticker-win"><?= $type === 'win' ? 'WON' : 'LEADING' ?></div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
        </div>
    </section>

    <!-- Features Section -->
    <section class="features">
        <div class="container">
            <div class="section-header">
                <h2 class="section-title">Why Choose Momentum Auctions</h2>
                <p class="section-subtitle">Experience the thrill of live bidding with confidence and security</p>
            </div>
            <div class="features-grid">
                <div class="feature-card">
                    <div class="feature-icon">
                        <i class="fas fa-bolt"></i>
                    </div>
                    <h3 class="feature-title">Live Bidding</h3>
                    <p class="feature-desc">Real-time bidding against other users. Watch as bids come in and react instantly to stay competitive.</p>
                </div>
                <div class="feature-card">
                    <div class="feature-icon">
                        <i class="fas fa-shield-alt"></i>
                    </div>
                    <h3 class="feature-title">Verified Vehicles</h3>
                    <p class="feature-desc">All vehicles are thoroughly inspected and verified. Complete service history and condition reports available.</p>
                </div>
                <div class="feature-card">
                    <div class="feature-icon">
                        <i class="fas fa-trophy"></i>
                    </div>
                    <h3 class="feature-title">Instant Wins</h3>
                    <p class="feature-desc">When you win, you get immediate confirmation. No waiting - know instantly if you're the highest bidder.</p>
                </div>
            </div>
        </div>
    </section>

    <!-- Live Auctions Section -->
    <section class="live-auctions">
        <div class="container">
            <div class="auctions-header">
                <h2>Live Auctions Now</h2>
                <a href="auctions.php" class="btn">View All Auctions</a>
            </div>
            <div class="auctions-grid">
                <?php if(empty($auctions)): ?>
                    <div style="grid-column: 1 / -1; text-align: center; padding: 60px; background: white; border-radius: 16px;">
                        <div style="font-size: 80px; color: #ccc; margin-bottom: 20px;">
                            <i class="fas fa-search"></i>
                        </div>
                        <h3 style="color: #1a1a2e; margin-bottom: 15px; font-size: 24px;">No Active Auctions Found</h3>
                        <p style="color: #666; max-width: 500px; margin: 0 auto 30px;">
                            <?php if($search || $minPrice !== '' || $maxPrice !== ''): ?>
                                No active auctions match your search criteria. Try adjusting your filters or <a href="index.php" style="color: #c8102e;">clear all filters</a>.
                            <?php else: ?>
                                We're preparing new premium vehicles for auction. Check back soon!
                            <?php endif; ?>
                        </p>
                        <a href="auctions.php" class="btn">
                            <i class="fas fa-car"></i> Browse All Auctions
                        </a>
                    </div>
                <?php else: ?>
                    <?php foreach($auctions as $auction): 
                        $currentBid = $auction['current_bid'] ?? $auction['start_price'];
                        $isUpcoming = (bool)$auction['is_upcoming'];
                        $isExpired = (bool)$auction['is_expired'];
                        $secondsRemaining = $auction['seconds_remaining'] ?? null;
                        
                        // Determine badge text and class
                        $badgeText = 'LIVE';
                        $badgeClass = '';
                        if ($isUpcoming) {
                            $badgeText = 'UPCOMING';
                            $badgeClass = 'upcoming';
                        } elseif ($isExpired) {
                            $badgeText = 'ENDED';
                        } elseif ($secondsRemaining !== null && $secondsRemaining > 0 && $secondsRemaining < 3600) {
                            $badgeText = 'ENDING SOON';
                            $badgeClass = 'ending-soon';
                        }
                    ?>
                    <div class="auction-card">
                        <div style="position: relative;">
                            <span class="auction-badge <?= $badgeClass ?>"><?= $badgeText ?></span>
                            <?php if(!empty($auction['image_url'])): ?>
                                <img src="<?= htmlspecialchars($auction['image_url']) ?>" alt="<?= htmlspecialchars($auction['item_name']) ?>" class="auction-image" onerror="this.onerror=null; this.src='no-image.svg';">
                            <?php else: ?>
                                <div style="height: 200px; background: #f0f0f0; display: flex; align-items: center; justify-content: center; color: #999;">
                                    <i class="fas fa-car" style="font-size: 64px;"></i>
                                </div>
                            <?php endif; ?>
                        </div>
                        <div class="auction-content">
                            <div class="auction-header">
                                <h3><?= htmlspecialchars($auction['item_name']) ?></h3>
                                <div class="auction-meta">
                                    <?php if(isset($auction['make_name'])): ?><span><i class="fas fa-industry"></i> <?= htmlspecialchars($auction['make_name']) ?></span><?php endif; ?>
                                    <?php if($auction['year']): ?><span><i class="fas fa-calendar"></i> <?= $auction['year'] ?></span><?php endif; ?>
                                    <?php if($auction['mileage']): ?><span><i class="fas fa-tachometer-alt"></i> <?= number_format($auction['mileage']) ?> km</span><?php endif; ?>
                                </div>
                            </div>
                            
                            <!-- Time Information -->
                            <?php if ($isUpcoming && !empty($auction['start_time'])): ?>
                                <div class="auction-time-info upcoming" data-start-time="<?= htmlspecialchars($auction['start_time']) ?>" id="auction-countdown-<?= $auction['id'] ?>">
                                    <h4><i class="fas fa-clock"></i> Starts In</h4>
                                    <p class="countdown-timer">Loading countdown...</p>
                                </div>
                            <?php elseif ($isExpired): ?>
                                <div class="auction-time-info expired">
                                    <h4><i class="fas fa-times-circle"></i> Auction Ended</h4>
                                    <p>CLOSED</p>
                                </div>
                            <?php elseif ($secondsRemaining !== null && !empty($auction['end_time'])): ?>
                                <div class="auction-time-info" data-end-time="<?= htmlspecialchars($auction['end_time']) ?>" id="auction-countdown-<?= $auction['id'] ?>">
                                    <h4><i class="fas fa-hourglass-half"></i> Time Remaining</h4>
                                    <p class="countdown-timer">Loading countdown...</p>
                                </div>
                            <?php else: ?>
                                <div class="auction-time-info">
                                    <h4><i class="fas fa-infinity"></i> Auction Status</h4>
                                    <p style="font-size: 16px;">No Time Limit</p>
                                </div>
                            <?php endif; ?>
                            
                            <div class="auction-stats">
                                <div class="auction-stat">
                                    <div class="stat-value">R<?= number_format($auction['start_price'], 2) ?></div>
                                    <div class="stat-label">Start Price</div>
                                </div>
                                <div class="auction-stat">
                                    <div class="stat-value">R<?= number_format($currentBid, 2) ?></div>
                                    <div class="stat-label">Current Bid</div>
                                </div>
                                <div class="auction-stat">
                                    <div class="stat-value"><?= $auction['bid_count'] ?></div>
                                    <div class="stat-label">Total Bids</div>
                                </div>
                            </div>
                                            
                            <?php if($auction['highest_bidder'] && !$isExpired && !$isUpcoming): ?>
                            <div class="current-bidder">
                                <h4>Current Leader</h4>
                                <p><i class="fas fa-crown"></i> <?= htmlspecialchars($auction['highest_bidder']) ?></p>
                            </div>
                            <?php endif; ?>
                            
                            <div class="auction-actions">
                                <?php if ($isUpcoming): ?>
                                    <a href="auction.php?id=<?= $auction['id'] ?>" class="btn btn-bid btn-disabled">
                                        <i class="fas fa-clock"></i> Not Started
                                    </a>
                                <?php elseif ($isExpired): ?>
                                    <a href="auction.php?id=<?= $auction['id'] ?>" class="btn btn-bid btn-disabled">
                                        <i class="fas fa-ban"></i> Ended
                                    </a>
                                <?php else: ?>
                                    <a href="auction.php?id=<?= $auction['id'] ?>" class="btn btn-bid">
                                        <i class="fas fa-gavel"></i> Place Bid
                                    </a>
                                <?php endif; ?>
                                <a href="auction.php?id=<?= $auction['id'] ?>" class="btn btn-view">
                                    View Details
                                </a>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </section>

    <script>
        function toggleMenu() {
            const navLinks = document.getElementById('navLinks');
            navLinks.classList.toggle('active');
        }

        function removeFilter(filterName) {
            const url = new URL(window.location);
            url.searchParams.delete(filterName);
            window.location = url;
        }

        document.addEventListener('click', function(event) {
            const navLinks = document.getElementById('navLinks');
            if (!event.target.closest('.nav-container')) {
                navLinks.classList.remove('active');
            }
        });

        // Update countdown timers
        function updateCountdowns() {
            document.querySelectorAll('.auction-time-info[data-start-time], .auction-time-info[data-end-time]').forEach(container => {
                const startTimeString = container.getAttribute('data-start-time');
                const endTimeString = container.getAttribute('data-end-time');
                const timerElement = container.querySelector('.countdown-timer');

                if (!timerElement) return;

                let targetTime, now, distance, isUpcoming = false;

                if (startTimeString) {
                    isUpcoming = true;
                    // For cross-browser compatibility, replace space with 'T'
                    targetTime = new Date(startTimeString.replace(' ', 'T')).getTime();
                } else if (endTimeString) {
                    targetTime = new Date(endTimeString.replace(' ', 'T')).getTime();
                } else {
                    return;
                }

                now = new Date().getTime();
                distance = targetTime - now;

                if (distance < 0) {
                    // If it was an upcoming auction that just started, refresh to show it as active
                    if (isUpcoming) {
                        window.location.reload();
                        return;
                    }
                    timerElement.textContent = 'ENDED';
                    container.classList.remove('upcoming');
                    container.classList.add('expired');
                    // Stop the timer for this element
                    container.removeAttribute('data-end-time');
                    return;
                }

                const days = Math.floor(distance / (1000 * 60 * 60 * 24));
                const hours = Math.floor((distance % (1000 * 60 * 60 * 24)) / (1000 * 60 * 60));
                const minutes = Math.floor((distance % (1000 * 60 * 60)) / (1000 * 60));
                const seconds = Math.floor((distance % (1000 * 60)) / 1000);

                let parts = [];
                if (days > 0) parts.push(days + 'd');
                if (hours > 0 || days > 0) parts.push(hours.toString().padStart(2, '0') + 'h');
                parts.push(minutes.toString().padStart(2, '0') + 'm');
                parts.push(seconds.toString().padStart(2, '0') + 's');

                timerElement.textContent = `${days}d ${hours.toString().padStart(2, '0')}:${minutes.toString().padStart(2, '0')}:${seconds.toString().padStart(2, '0')}`;
            });
        }

        // Initial call and update every second
        updateCountdowns();
        setInterval(updateCountdowns, 1000);

        // Animate auction cards and feature cards on scroll
        const observer = new IntersectionObserver((entries) => {
            entries.forEach(entry => {
                if (entry.isIntersecting) {
                    entry.target.style.opacity = '1';
                    entry.target.style.transform = 'translateY(0)';
                }
            });
        });

        document.querySelectorAll('.feature-card, .auction-card').forEach(el => {
            el.style.opacity = '0';
            el.style.transform = 'translateY(20px)';
            el.style.transition = 'opacity 0.5s ease, transform 0.5s ease';
            observer.observe(el);
        });
    </script>

    <!-- NAVIGATION JAVASCRIPT - ADD THIS TO YOUR <script> TAG -->
    <script>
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
    </script>

    <?php require 'footer.php'; ?>

</body>
</html>