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
$whereConditions = ["a.status = 'active'"];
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

$whereClause = !empty($whereConditions) ? implode(' AND ', $whereConditions) : "a.status = 'active'";

// Validate and set sort order
$validSortOptions = ['newest', 'price_low', 'price_high', 'most_bids', 'ending_soon'];
$validatedSortBy = in_array($sortBy, $validSortOptions) ? $sortBy : 'newest';

// Set ORDER BY clause
switch($validatedSortBy) {
    case 'price_low':
        $orderBy = 'a.start_price ASC';
        break;
    case 'price_high':
        $orderBy = 'a.start_price DESC';
        break;
    case 'most_bids':
        $orderBy = 'bid_count DESC';
        break;
    case 'ending_soon':
        $orderBy = 'a.end_time IS NULL, a.end_time ASC';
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
    'total_bids' => 0,
    'active_bidders' => 0
];

try {
    // Total active auctions
    $stmt = $pdo->query("SELECT COUNT(*) as total_auctions FROM auctions WHERE status = 'active'");
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    $stats['total_auctions'] = $result['total_auctions'] ?? 0;
    
    // Total bids
    $stmt = $pdo->query("SELECT COUNT(*) as total_bids FROM bids");
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    $stats['total_bids'] = $result['total_bids'] ?? 0;
    
    // Active bidders (last 7 days)
    $stmt = $pdo->query("SELECT COUNT(DISTINCT user_id) as active_bidders FROM bids WHERE bid_time >= NOW() - INTERVAL 7 DAY");
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    $stats['active_bidders'] = $result['active_bidders'] ?? 0;
    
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
    'title'       => 'Live Car Auctions South Africa | Bid Online Today',
    'title_raw'   => true,
    'description' => 'Bid on bank-repossessed cars, bakkies and SUVs at live online auction. New lots weekly from R20 000. Delivery across SA, Botswana and Zimbabwe.',
    'canonical'   => 'auctions.php',
    'schema'      => [seo_breadcrumbs([['name' => 'Live Auctions', 'url' => 'auctions.php']])],
]); ?>

    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
</head>
<body>
<?php include __DIR__ . '/nav.php'; ?>

<!-- ═══════════════ HERO ═══════════════ -->
<section class="page-hero">
    <div class="container">
        <span class="eyebrow">Live Now</span>
        <h1>Find Your Next Vehicle</h1>
        <p>Quality vehicles under the hammer every week. Browse, bid and drive away for less.</p>

        <div class="hero-stats">
            <div>
                <div class="hero-stat-value"><?= number_format($stats['total_auctions']) ?></div>
                <div class="hero-stat-label">Live Auctions</div>
            </div>
            <div>
                <div class="hero-stat-value"><?= number_format($stats['total_bids']) ?></div>
                <div class="hero-stat-label">Bids Placed</div>
            </div>
            <div>
                <div class="hero-stat-value"><?= number_format($stats['active_bidders']) ?></div>
                <div class="hero-stat-label">Active Bidders</div>
            </div>
        </div>
    </div>
</section>

<!-- ═══════════════ FILTERS ═══════════════ -->
<section class="section-sm">
    <div class="container">
        <form method="GET" action="auctions.php" id="filterForm" class="search-bar">
            <div class="field">
                <label class="label" for="search">Search</label>
                <input type="text" class="input" name="search" id="search"
                       placeholder="Make, model or year…" value="<?= safeOutput($search) ?>">
            </div>

            <div class="field">
                <label class="label" for="make">Make</label>
                <select name="make" id="make" class="select">
                    <option value="">All Makes</option>
                    <?php foreach ($makes as $m): ?>
                        <option value="<?= safeOutput($m['id']) ?>" <?= ($selectedMake == $m['id']) ? 'selected' : '' ?>>
                            <?= safeOutput($m['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="field">
                <label class="label" for="year">Year</label>
                <select name="year" id="year" class="select">
                    <option value="">Any Year</option>
                    <?php foreach ($years as $y): ?>
                        <option value="<?= safeOutput($y) ?>" <?= ($selectedYear == $y) ? 'selected' : '' ?>><?= safeOutput($y) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <button type="submit" class="btn btn-lg"><i class="fas fa-magnifying-glass"></i> Search</button>

            <!-- Advanced filters -->
            <details class="mt-2" style="grid-column:1/-1;" <?= ($minPrice!==''||$maxPrice!==''||$selectedFuelType!==''||$selectedTransmission!=='') ? 'open' : '' ?>>
                <summary style="cursor:pointer;font-weight:700;font-size:var(--fs-sm);color:var(--text-muted);padding:6px 0;">
                    <i class="fas fa-sliders"></i> More filters
                </summary>
                <div class="form-grid cols-3 mt-4">
                    <div class="field">
                        <label class="label" for="min_price">Min Price</label>
                        <input type="number" class="input" name="min_price" id="min_price" placeholder="R 0" min="0" step="1000" value="<?= safeOutput($minPrice) ?>">
                    </div>
                    <div class="field">
                        <label class="label" for="max_price">Max Price</label>
                        <input type="number" class="input" name="max_price" id="max_price" placeholder="R 500,000" min="0" step="1000" value="<?= safeOutput($maxPrice) ?>">
                    </div>
                    <div class="field">
                        <label class="label" for="fuel_type">Fuel</label>
                        <select name="fuel_type" id="fuel_type" class="select">
                            <option value="">Any</option>
                            <?php foreach (['Petrol','Diesel','Hybrid','Electric'] as $ft): ?>
                                <option value="<?= $ft ?>" <?= ($selectedFuelType === $ft) ? 'selected' : '' ?>><?= $ft ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field">
                        <label class="label" for="transmission">Transmission</label>
                        <select name="transmission" id="transmission" class="select">
                            <option value="">Any</option>
                            <?php foreach (['Manual','Automatic'] as $tr): ?>
                                <option value="<?= $tr ?>" <?= ($selectedTransmission === $tr) ? 'selected' : '' ?>><?= $tr ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field">
                        <label class="label" for="sort_by">Sort By</label>
                        <select name="sort_by" id="sort_by" class="select" onchange="document.getElementById('filterForm').submit()">
                            <option value="newest"      <?= $validatedSortBy==='newest'?'selected':'' ?>>Newest First</option>
                            <option value="ending_soon" <?= $validatedSortBy==='ending_soon'?'selected':'' ?>>Ending Soon</option>
                            <option value="price_low"   <?= $validatedSortBy==='price_low'?'selected':'' ?>>Price: Low to High</option>
                            <option value="price_high"  <?= $validatedSortBy==='price_high'?'selected':'' ?>>Price: High to Low</option>
                            <option value="most_bids"   <?= $validatedSortBy==='most_bids'?'selected':'' ?>>Most Bids</option>
                        </select>
                    </div>
                    <div class="field" style="justify-content:flex-end;">
                        <a href="auctions.php" class="btn btn-outline btn-block"><i class="fas fa-rotate-left"></i> Reset</a>
                    </div>
                </div>
            </details>
        </form>

        <?php
        $hasFilters = $selectedMake || $search || $minPrice !== '' || $maxPrice !== '' || $selectedYear !== '' || $selectedFuelType !== '' || $selectedTransmission !== '';
        if ($hasFilters):
        ?>
        <div class="chip-row mt-4">
            <span class="text-muted" style="font-size:var(--fs-sm);font-weight:700;"><i class="fas fa-filter"></i> Filters:</span>
            <?php
            $activeFilters = [];
            if ($search)                   $activeFilters['search']       = '"' . $search . '"';
            if ($selectedMake) {
                $mn = '';
                foreach ($makes as $m) { if ($m['id'] == $selectedMake) { $mn = $m['name']; break; } }
                $activeFilters['make'] = $mn ?: $selectedMake;
            }
            if ($selectedYear !== '')      $activeFilters['year']         = $selectedYear;
            if ($minPrice !== '')          $activeFilters['min_price']    = 'Min R' . number_format((float)$minPrice);
            if ($maxPrice !== '')          $activeFilters['max_price']    = 'Max R' . number_format((float)$maxPrice);
            if ($selectedFuelType !== '')  $activeFilters['fuel_type']    = $selectedFuelType;
            if ($selectedTransmission!=='')$activeFilters['transmission'] = $selectedTransmission;
            foreach ($activeFilters as $key => $label):
                $qs = $_GET; unset($qs[$key], $qs['page']);
            ?>
                <a class="chip" href="auctions.php<?= $qs ? '?' . http_build_query($qs) : '' ?>">
                    <?= safeOutput($label) ?> <i class="fas fa-xmark"></i>
                </a>
            <?php endforeach; ?>
            <a class="chip active" href="auctions.php">Clear all</a>
        </div>
        <?php endif; ?>
    </div>
</section>

<!-- ═══════════════ RESULTS ═══════════════ -->
<section class="section-sm bg-surface" style="padding-top:var(--s-6);">
    <div class="container">
        <div class="row between wrap gap-4 mb-6">
            <div>
                <h2 class="section-title" style="font-size:var(--fs-2xl);margin:0;">
                    <?= $hasFilters ? 'Search Results' : 'Vehicles on Auction' ?>
                </h2>
                <p class="text-muted" style="font-size:var(--fs-sm);margin-top:4px;">
                    <?= number_format($totalCars ?? count($auctions)) ?> vehicle<?= (($totalCars ?? count($auctions)) === 1) ? '' : 's' ?> available
                </p>
            </div>
            <a href="sold_auctions.php" class="btn btn-outline btn-sm">
                <i class="fas fa-circle-check"></i> View Sold Vehicles
            </a>
        </div>

        <div class="vehicle-grid">
            <?php if (empty($auctions)): ?>
                <div class="empty-state">
                    <i class="fas fa-car-side"></i>
                    <h3>No vehicles found</h3>
                    <p>
                        <?= $hasFilters
                            ? 'No vehicles match your filters right now. Try widening your search.'
                            : 'There are no live auctions at the moment. New stock is added before every auction — check back soon.' ?>
                    </p>
                    <?php if ($hasFilters): ?>
                        <a href="auctions.php" class="btn"><i class="fas fa-rotate-left"></i> Clear Filters</a>
                    <?php else: ?>
                        <a href="sold_auctions.php" class="btn"><i class="fas fa-circle-check"></i> Browse Sold Vehicles</a>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <?php foreach ($auctions as $v): include __DIR__ . '/includes/vehicle-card.php'; endforeach; ?>
            <?php endif; ?>
        </div>

        <?php if (!empty($totalPages) && $totalPages > 1): ?>
        <nav class="pagination" aria-label="Pagination">
            <?php if ($currentPage > 1): ?>
                <a class="page-link" href="?<?= http_build_query(array_merge($_GET, ['page' => $currentPage - 1])) ?>">
                    <i class="fas fa-chevron-left"></i>
                </a>
            <?php endif; ?>

            <?php
            $startPage = max(1, $currentPage - 2);
            $endPage   = min($totalPages, $currentPage + 2);
            if ($startPage > 1): ?>
                <a class="page-link" href="?<?= http_build_query(array_merge($_GET, ['page' => 1])) ?>">1</a>
                <?php if ($startPage > 2): ?><span class="text-muted">…</span><?php endif; ?>
            <?php endif; ?>

            <?php for ($i = $startPage; $i <= $endPage; $i++): ?>
                <a class="page-link <?= $i == $currentPage ? 'active' : '' ?>"
                   href="?<?= http_build_query(array_merge($_GET, ['page' => $i])) ?>"><?= $i ?></a>
            <?php endfor; ?>

            <?php if ($endPage < $totalPages): ?>
                <?php if ($endPage < $totalPages - 1): ?><span class="text-muted">…</span><?php endif; ?>
                <a class="page-link" href="?<?= http_build_query(array_merge($_GET, ['page' => $totalPages])) ?>"><?= $totalPages ?></a>
            <?php endif; ?>

            <?php if ($currentPage < $totalPages): ?>
                <a class="page-link" href="?<?= http_build_query(array_merge($_GET, ['page' => $currentPage + 1])) ?>">
                    <i class="fas fa-chevron-right"></i>
                </a>
            <?php endif; ?>
        </nav>
        <p class="text-center text-muted mt-4" style="font-size:var(--fs-sm);">
            Showing <?= number_format($offset + 1) ?>–<?= number_format(min($offset + $carsPerPage, $totalCars)) ?>
            of <?= number_format($totalCars) ?>
        </p>
        <?php endif; ?>
    </div>
</section>

<!-- ═══════════════ CTA ═══════════════ -->
<section class="section-sm">
    <div class="container">
        <div class="cta-banner">
            <span class="eyebrow" style="color:rgba(255,255,255,.7);">Ready to bid?</span>
            <h2>Register to bid for <?= regFeeLabel(0) ?> — once-off</h2>
            <p>Pay once and bid on <strong>any</strong> vehicle in our auctions. Don't win? You get it back. Win? It comes straight off your invoice.</p>
            <div class="cta-actions">
                <?php if ($isLoggedIn): ?>
                    <a href="user_dashboard.php" class="btn btn-lg"><i class="fas fa-university"></i> Get Banking Details</a>
                <?php else: ?>
                    <a href="register.php" class="btn btn-lg"><i class="fas fa-user-plus"></i> Create Free Account</a>
                <?php endif; ?>
                <a href="auction-guide.php" class="btn btn-lg btn-outline" style="color:#fff;border-color:rgba(255,255,255,.4);">
                    <i class="fas fa-book"></i> How It Works
                </a>
            </div>
        </div>
    </div>
</section>

<?php require 'footer.php'; ?>
</body>
</html>
