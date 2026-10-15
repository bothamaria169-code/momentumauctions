<?php
session_start();
require_once __DIR__ . '/seo.php';
require 'config.php';
require_once 'classes/DateTimeHelper.php';

// Initialize variables with default values
$selectedMake = isset($_GET['make']) ? trim($_GET['make']) : ''; // Changed to selectedMake to match index.php
$search = isset($_GET['search']) ? trim($_GET['search']) : ''; // Added general search parameter
$minPrice = isset($_GET['min_price']) ? trim($_GET['min_price']) : '';
$maxPrice = isset($_GET['max_price']) ? trim($_GET['max_price']) : '';
$selectedYear = isset($_GET['year']) ? trim($_GET['year']) : '';
$selectedFuelType = isset($_GET['fuel_type']) ? trim($_GET['fuel_type']) : '';
$selectedTransmission = isset($_GET['transmission']) ? trim($_GET['transmission']) : '';
$sortBy = isset($_GET['sort_by']) ? trim($_GET['sort_by']) : 'newest';

// ADD THIS CODE after line 20 (after $sortBy definition):
// Pagination setup
$carsPerPage = 50;
$currentPage = isset($_GET['page']) ? max(1, intval($_GET['page'])) : 1;
$offset = ($currentPage - 1) * $carsPerPage;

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

// Build WHERE clause safely
$whereConditions = ["a.status = 'upcoming'"];
$params = [];

if ($selectedMake) {
    // Support both ID and name search
    if (is_numeric($selectedMake)) {
        // Match the linked make_id OR the make name appearing in item_name,
        // so vehicles imported without a make_id link are still found.
        $whereConditions[] = "(a.make_id = :make_id
            OR CONCAT(' ', LOWER(a.item_name), ' ')
               LIKE CONCAT('% ', LOWER((SELECT name FROM makes WHERE id = :make_id2)), ' %'))";
        $params[':make_id']  = intval($selectedMake);
        $params[':make_id2'] = intval($selectedMake);
    } else {
        $whereConditions[] = "m.name LIKE :make_name";
        $params[':make_name'] = "%" . $selectedMake . "%";
    }
}

if ($search) { // General text search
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

$whereClause = !empty($whereConditions) ? implode(' AND ', $whereConditions) : "a.status = 'upcoming'";

// Validate and set sort order
$validSortOptions = ['newest', 'price_low', 'price_high', 'starting_soon'];
$validatedSortBy = in_array($sortBy, $validSortOptions) ? $sortBy : 'newest';

// Set ORDER BY clause
switch($validatedSortBy) {
    case 'price_low':
        $orderBy = 'a.start_price ASC';
        break;
    case 'price_high':
        $orderBy = 'a.start_price DESC';
        break;
    case 'starting_soon':
        $orderBy = 'a.start_time IS NULL, a.start_time ASC';
        break;
    case 'newest':
    default:
        $orderBy = 'a.created_at DESC';
        break;
}

// Get active auctions with error handling
$auctions = [];
try {
    $query = "
        SELECT 
            a.*,
            m.name as make_name,
            COALESCE((SELECT MAX(bid_amount) FROM bids WHERE auction_id = a.id), a.start_price) as current_bid,
            COALESCE((SELECT COUNT(*) FROM bids WHERE auction_id = a.id), 0) as bid_count,
            COALESCE((SELECT COUNT(DISTINCT user_id) FROM bids WHERE auction_id = a.id), 0) as unique_bidders,
            CASE 
                WHEN a.end_time IS NOT NULL AND a.end_time > NOW() THEN TIMESTAMPDIFF(SECOND, NOW(), a.end_time)
                ELSE NULL
            END as seconds_remaining
        FROM auctions a 
        LEFT JOIN makes m ON a.make_id = m.id
        WHERE $whereClause
        ORDER BY $orderBy
        LIMIT $carsPerPage OFFSET $offset
    ";
    
    $stmt = $pdo->prepare($query);
    $stmt->execute($params);
    $auctions = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
// ADD AFTER the main query execution (around line 85):
// Get total count for pagination
try {
    $countQuery = "SELECT COUNT(*) as total FROM auctions a LEFT JOIN makes m ON a.make_id = m.id WHERE $whereClause";
    $countStmt = $pdo->prepare($countQuery);
    $countStmt->execute($params);
    $totalCars = $countStmt->fetch()['total'];
    $totalPages = ceil($totalCars / $carsPerPage);
} catch (PDOException $e) {
    $totalCars = 0;
    $totalPages = 1;
}
    
} catch (PDOException $e) {
    error_log("Database error fetching auctions: " . $e->getMessage());
    // Continue with empty auctions array - will show empty state
}

// Get sold vehicles count from database for CTA
$soldCount = 50000; // Base number
try {
    $stmt = $pdo->query("SELECT COUNT(*) as sold_count FROM auctions WHERE is_sold = 1 AND status = 'closed'");
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($result && isset($result['sold_count'])) {
        $soldCount += (int)$result['sold_count'];
    }
} catch (PDOException $e) {
    error_log("Database error fetching sold count: " . $e->getMessage());
    // Keep base number
}

// Get statistics with error handling
$stats = [
    'total_auctions' => 0,
    'with_date' => 0,
    'without_date' => 0,
];

try {
    // Total upcoming auctions
    $stmt = $pdo->query("SELECT COUNT(*) as total_auctions FROM auctions WHERE status = 'upcoming'");
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    $stats['total_auctions'] = $result['total_auctions'] ?? 0;

    // Upcoming with a start date already set
    $stmt = $pdo->query("SELECT COUNT(*) as c FROM auctions WHERE status = 'upcoming' AND start_time IS NOT NULL");
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    $stats['with_date'] = $result['c'] ?? 0;

    // Upcoming with no date announced yet
    $stmt = $pdo->query("SELECT COUNT(*) as c FROM auctions WHERE status = 'upcoming' AND start_time IS NULL");
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    $stats['without_date'] = $result['c'] ?? 0;

} catch (PDOException $e) {
    error_log("Database error fetching statistics: " . $e->getMessage());
}



// Check if user is logged in
$isLoggedIn = isset($_SESSION['user_id']);
$userName = isset($_SESSION['user_name']) ? $_SESSION['user_name'] : '';
$userRole = isset($_SESSION['user_role']) ? $_SESSION['user_role'] : '';

// Helper function for safe output
function safeOutput($value, $default = '') {
    return htmlspecialchars($value ?? $default, ENT_QUOTES, 'UTF-8');
}

// Helper function to format currency
function formatCurrency($amount) {
    return number_format(floatval($amount), 2);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<?php seo_head([
    'title'       => 'Upcoming Car Auctions in South Africa | Dates & Lots',
    'title_raw'   => true,
    'description' => 'See which vehicles go under the hammer next. Preview upcoming auction lots, opening prices and closing times before bidding opens.',
    'canonical'   => 'upcoming-auctions.php',
    'schema'      => [seo_breadcrumbs([['name' => 'Upcoming Auctions', 'url' => 'upcoming-auctions.php']])],
]); ?>

    
    <!-- Primary Meta Tags -->

    <!-- Open Graph / Facebook -->

    <!-- Twitter -->

    <!-- Canonical URL -->
    
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
</head>
<body>
    <!-- NAVIGATION -->
    <?php include __DIR__ . '/nav.php'; ?>

    <!-- Page Header -->
    <section class="page-header">
        <div class="container">
            <h1>Upcoming Auctions</h1>
            <p>Get a first look at the vehicles coming up next - register now so you're ready to bid the moment they go live</p>
        </div>
    </section>

    <!-- CTA Banner -->
    <div class="container">
        <div class="cta-banner">
            <h2>Over <?php echo number_format(10000); ?> Vehicles Sold Since 2023</h2>
            <p>Create your account now so you're ready to bid the instant these auctions open</p>
            <a href="register.php" class="btn">
                <i class="fas fa-user-plus"></i> Register Now
            </a>
        </div>
    </div>

    <!-- Search & Filter Section -->
    <div class="container">
        <?php
        $searchFormAction = 'upcoming-auctions.php';
        $sortOptions = [
            'newest' => 'Newest First',
            'price_low' => 'Price: Low to High',
            'price_high' => 'Price: High to Low',
            'starting_soon' => 'Starting Soon',
        ];
        include 'search-filter.php';
        ?>
    </div>

    <!-- Stats Bar -->
    <div class="stats-bar">
        <div class="container">
            <div class="stats-container">
                <div class="stat-item">
                    <div class="stat-number"><?php echo $stats['total_auctions']; ?></div>
                    <div class="stat-label">Upcoming Auctions</div>
                </div>
                <div class="stat-item">
                    <div class="stat-number"><?php echo $stats['with_date']; ?></div>
                    <div class="stat-label">Date Confirmed</div>
                </div>
                <div class="stat-item">
                    <div class="stat-number"><?php echo $stats['without_date']; ?></div>
                    <div class="stat-label">Date To Be Announced</div>
                </div>
                <div class="stat-item">
                    <div class="stat-number"><?php echo count($auctions); ?></div>
                    <div class="stat-label">Showing Results</div>
                </div>
            </div>
        </div>
    </div>

    <!-- Auctions Section -->
    <section class="auctions-section">
        <div class="container">
            <div class="auctions-header">
                <h2>Upcoming Auctions</h2>
                <div class="results-count">
                    <?php echo count($auctions); ?> vehicle<?php echo count($auctions) !== 1 ? 's' : '' ?> found
                </div>
            </div>

            <?php if(empty($auctions)): ?>
                <div class="no-results">
                    <div class="no-results-icon">
                        <i class="fas fa-search"></i>
                    </div>
                    <h3>No Upcoming Vehicles Yet</h3>
                    <p>
                        <?php
                        $make = $make ?? ''; // Initialize to prevent warning
                        if($make || $minPrice !== '' || $maxPrice !== ''):
                        ?>
                            No vehicles match your search criteria. Try adjusting your filters or clear all filters.
                        <?php else: ?>
                            We're currently preparing new vehicles for upcoming auctions. Please check back soon, or browse what's already live!
                        <?php endif; ?>
                    </p>
                    <?php if($make || $minPrice !== '' || $maxPrice !== ''): ?>
                        <a href="upcoming-auctions.php" class="btn">
                            <i class="fas fa-times"></i> Clear All Filters
                        </a>
                    <?php else: ?>
                        <a href="index.php" class="btn">
                            <i class="fas fa-home"></i> Return to Home
                        </a>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <div class="auctions-grid">
                    <?php foreach($auctions as $auction):
                        // Upcoming auctions may legitimately have no date set yet
                        $auctionStartTime = !empty($auction['start_time']) ? new DateTime($auction['start_time']) : null;
                        $hasDate = $auctionStartTime !== null;
                    ?>
                    <div class="auction-card">
                        <div class="auction-image-container">
                            <?php if(!empty($auction['image_url'])): ?>
                                <img src="<?php echo safeOutput($auction['image_url']); ?>"
                                     alt="<?php echo safeOutput($auction['item_name']); ?>"
                                     class="auction-image"
                                     onerror="this.onerror=null; this.src='no-image.svg';">
                            <?php else: ?>
                                <img src="no-image.svg"
                                     alt="Vehicle Image"
                                     class="auction-image">
                            <?php endif; ?>
                            <span class="auction-badge upcoming">UPCOMING</span>
                        </div>

                        <div class="auction-content">
                            <div class="auction-header">
                                <h3><?php echo safeOutput($auction['item_name']); ?></h3>
                                <div class="auction-meta">
                                    <?php if(!empty($auction['make_name'])): ?>
                                        <span><i class="fas fa-industry"></i> <?php echo safeOutput($auction['make_name']); ?></span>
                                    <?php endif; ?>
                                    <?php if(!empty($auction['year'])): ?>
                                        <span><i class="fas fa-calendar"></i> <?php echo safeOutput($auction['year']); ?></span>
                                    <?php endif; ?>
                                    <?php if(!empty($auction['mileage'])): ?>
                                        <span><i class="fas fa-tachometer-alt"></i> <?php echo number_format($auction['mileage']); ?> km</span>
                                    <?php endif; ?>
                                </div>
                            </div>

                            <?php if($hasDate): ?>
                                <div class="auction-time upcoming" data-start-time="<?= htmlspecialchars($auction['start_time']) ?>" id="auction-countdown-<?= $auction['id'] ?>">
                                    <h4><i class="fas fa-clock"></i> Starts In</h4>
                                    <p class="countdown-timer">Loading countdown...</p>
                                </div>
                            <?php else: ?>
                                <div class="auction-time">
                                    <h4><i class="fas fa-question-circle"></i> Start Date</h4>
                                    <p>To Be Announced</p>
                                </div>
                            <?php endif; ?>

                            <div class="auction-stats">
                                <div class="auction-stat-row">
                                    <div class="auction-stat">
                                        <div class="stat-value">R<?php echo formatCurrency($auction['start_price']); ?></div>
                                        <div class="stat-label">Start Price</div>
                                    </div>
                                </div>
                            </div>

                            <div class="auction-actions">
                                <a href="auction.php?id=<?php echo $auction['id']; ?>" class="btn btn-bid btn-disabled">
                                    <i class="fas fa-clock"></i> Not Started
                                </a>
                                <a href="auction.php?id=<?php echo $auction['id']; ?>" class="btn btn-view">
                                    <i class="fas fa-eye"></i> View Details
                                </a>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
// ADD BEFORE the closing </div> of container (around line 580):
            <?php if($totalPages > 1): ?>
            <div class="pagination-container" style="margin-top: 40px; display: flex; justify-content: center; align-items: center; gap: 10px;">
                <?php if($currentPage > 1): ?>
                    <a href="?<?php echo http_build_query(array_merge($_GET, ['page' => $currentPage - 1])); ?>" 
                       class="btn" style="padding: 10px 20px;">
                        <i class="fas fa-chevron-left"></i> Previous
                    </a>
                <?php endif; ?>
                
                <div style="display: flex; gap: 5px; flex-wrap: wrap; align-items: center;">
                    <?php
                    $startPage = max(1, $currentPage - 2);
                    $endPage = min($totalPages, $currentPage + 2);
                    
                    if($startPage > 1): ?>
                        <a href="?<?php echo http_build_query(array_merge($_GET, ['page' => 1])); ?>" 
                           class="btn" style="padding: 8px 12px;">1</a>
                        <?php if($startPage > 2): ?>
                            <span style="padding: 8px;">...</span>
                        <?php endif; ?>
                    <?php endif; ?>
                    
                    <?php for($i = $startPage; $i <= $endPage; $i++): ?>
                        <a href="?<?php echo http_build_query(array_merge($_GET, ['page' => $i])); ?>" 
                           class="btn <?php echo $i == $currentPage ? 'btn-active' : ''; ?>" 
                           style="padding: 8px 12px; <?php echo $i == $currentPage ? 'background: #a00d25;' : ''; ?>">
                            <?php echo $i; ?>
                        </a>
                    <?php endfor; ?>
                    
                    <?php if($endPage < $totalPages): ?>
                        <?php if($endPage < $totalPages - 1): ?>
                            <span style="padding: 8px;">...</span>
                        <?php endif; ?>
                        <a href="?<?php echo http_build_query(array_merge($_GET, ['page' => $totalPages])); ?>" 
                           class="btn" style="padding: 8px 12px;"><?php echo $totalPages; ?></a>
                    <?php endif; ?>
                </div>
                
                <?php if($currentPage < $totalPages): ?>
                    <a href="?<?php echo http_build_query(array_merge($_GET, ['page' => $currentPage + 1])); ?>" 
                       class="btn" style="padding: 10px 20px;">
                        Next <i class="fas fa-chevron-right"></i>
                    </a>
                <?php endif; ?>
            </div>
            
            <div style="text-align: center; margin-top: 20px; color: #666;">
                Showing <?php echo $offset + 1; ?> - <?php echo min($offset + $carsPerPage, $totalCars); ?> 
                of <?php echo number_format($totalCars); ?> vehicles
            </div>
            <?php endif; ?>
        </div>
    </section>


    <script>
        // Toggle mobile menu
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

        // Remove filter from URL
        function removeFilter(filterName) {
            const url = new URL(window.location);
            url.searchParams.delete(filterName);
            window.location.href = url.toString();
        }

        // Close mobile menu when clicking outside
        document.addEventListener('click', function(event) {
            const navContainer = document.querySelector('.nav-container');
            const navLinks = document.getElementById('navLinks');
            
            if (!navContainer.contains(event.target)) {
                navLinks.classList.remove('active');
            }
        });

        // Update countdown timers in real-time
        function updateCountdowns() {
    document.querySelectorAll('.auction-time[data-end-time]').forEach(container => {
        const endTimeString = container.getAttribute('data-end-time');
        if (!endTimeString) return;
        
        const endTime = new Date(endTimeString).getTime();
        const now = new Date().getTime();
        const distance = endTime - now;
        const timerElement = container.querySelector('.countdown-timer');
        
        if (!timerElement) return;
        
        if (distance < 0) {
            timerElement.textContent = 'ENDED';
            container.classList.add('expired');
            return;
        }
        
        const days = Math.floor(distance / (1000 * 60 * 60 * 24));
        const hours = Math.floor((distance % (1000 * 60 * 60 * 24)) / (1000 * 60 * 60));
        const minutes = Math.floor((distance % (1000 * 60 * 60)) / (1000 * 60));
        const seconds = Math.floor((distance % (1000 * 60)) / 1000);
        
        timerElement.textContent = `${days}d ${hours.toString().padStart(2, '0')}:${minutes.toString().padStart(2, '0')}:${seconds.toString().padStart(2, '0')}`;
    });

    document.querySelectorAll('.auction-time[data-start-time]').forEach(container => {
        const startTimeString = container.getAttribute('data-start-time');
        if (!startTimeString) return;

        const startTime = new Date(startTimeString).getTime();
        const now = new Date().getTime();
        const distance = startTime - now;
        const timerElement = container.querySelector('.countdown-timer');

        if (!timerElement) return;

        if (distance < 0) {
            timerElement.textContent = 'Starting soon…';
            return;
        }

        const days = Math.floor(distance / (1000 * 60 * 60 * 24));
        const hours = Math.floor((distance % (1000 * 60 * 60 * 24)) / (1000 * 60 * 60));
        const minutes = Math.floor((distance % (1000 * 60 * 60)) / (1000 * 60));
        const seconds = Math.floor((distance % (1000 * 60)) / 1000);

        timerElement.textContent = `${days}d ${hours.toString().padStart(2, '0')}:${minutes.toString().padStart(2, '0')}:${seconds.toString().padStart(2, '0')}`;
    });
}

        // Initialize countdown timers
        updateCountdowns();
        setInterval(updateCountdowns, 1000);

        // Animate auction cards on scroll
        document.addEventListener('DOMContentLoaded', function() {
            const observerOptions = {
                threshold: 0.1,
                rootMargin: '0px 0px -50px 0px'
            };

            const observer = new IntersectionObserver(function(entries) {
                entries.forEach(entry => {
                    if (entry.isIntersecting) {
                        entry.target.style.opacity = '1';
                        entry.target.style.transform = 'translateY(0)';
                    }
                });
            }, observerOptions);

            document.querySelectorAll('.auction-card').forEach(card => {
                card.style.opacity = '0';
                card.style.transform = 'translateY(20px)';
                card.style.transition = 'opacity 0.6s ease, transform 0.6s ease';
                observer.observe(card);
            });
        });

        // Form validation
        document.getElementById('searchForm')?.addEventListener('submit', function(e) {
            const minPrice = document.getElementById('min_price');
            const maxPrice = document.getElementById('max_price');
            
            if (minPrice.value && maxPrice.value && parseFloat(minPrice.value) > parseFloat(maxPrice.value)) {
                alert('Minimum price cannot be greater than maximum price.');
                e.preventDefault();
                return false;
            }
            
            return true;
        });

        // Price input validation
        document.getElementById('min_price')?.addEventListener('input', function() {
            if (this.value && parseFloat(this.value) < 0) {
                this.value = 0;
            }
        });

        document.getElementById('max_price')?.addEventListener('input', function() {
            if (this.value && parseFloat(this.value) < 0) {
                this.value = 0;
            }
        });
    </script>
    <?php require 'footer.php'; ?>
</body>
</html>