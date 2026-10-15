<?php
session_start();
require_once __DIR__ . '/seo.php';
require 'config.php';
require_once 'classes/DateTimeHelper.php';

// Initialize variables with default values
$selectedMake = isset($_GET['make']) ? trim($_GET['make']) : '';
$search = isset($_GET['search']) ? trim($_GET['search']) : '';
$minPrice = isset($_GET['min_price']) ? trim($_GET['min_price']) : '';
$maxPrice = isset($_GET['max_price']) ? trim($_GET['max_price']) : '';
$sortBy = isset($_GET['sort_by']) ? trim($_GET['sort_by']) : 'recent';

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
}

// Build WHERE clause for sold vehicles
$whereConditions = ["a.is_sold = 1"];
$params = [];

if ($selectedMake) {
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

if ($search) {
    $whereConditions[] = "(a.item_name LIKE :search OR a.description LIKE :search OR CAST(a.year AS CHAR) LIKE :search)";
    $params[':search'] = "%$search%";
}

if ($minPrice !== '') {
    $whereConditions[] = "COALESCE(a.final_price, a.sold_price) >= :min_price";
    $params[':min_price'] = floatval($minPrice);
}

if ($maxPrice !== '') {
    $whereConditions[] = "COALESCE(a.final_price, a.sold_price) <= :max_price";
    $params[':max_price'] = floatval($maxPrice);
}

$whereClause = implode(' AND ', $whereConditions);

// Validate and set sort order
$validSortOptions = ['recent', 'price_low', 'price_high', 'oldest'];
$validatedSortBy = in_array($sortBy, $validSortOptions) ? $sortBy : 'recent';

// Set ORDER BY clause
switch($validatedSortBy) {
    case 'price_low':
        $orderBy = 'COALESCE(a.final_price, a.sold_price) ASC';
        break;
    case 'price_high':
        $orderBy = 'COALESCE(a.final_price, a.sold_price) DESC';
        break;
    case 'oldest':
        $orderBy = 'COALESCE(a.sold_at, a.sold_date) ASC';
        break;
    case 'recent':
    default:
        $orderBy = 'COALESCE(a.sold_at, a.sold_date) DESC';
        break;
}

// Get sold auctions
$soldAuctions = [];
try {
    $query = "
        SELECT 
            a.*,
            m.name as make_name,
            COALESCE(a.final_price, a.sold_price) as sold_amount,
            COALESCE(a.sold_at, a.sold_date) as sale_date,
            COALESCE((SELECT COUNT(*) FROM bids WHERE auction_id = a.id), 0) as bid_count
        FROM auctions a 
        LEFT JOIN makes m ON a.make_id = m.id
        WHERE $whereClause
        ORDER BY $orderBy
        LIMIT $carsPerPage OFFSET $offset
    ";
    
    $stmt = $pdo->prepare($query);
    $stmt->execute($params);
    $soldAuctions = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Get total count for pagination
    $countQuery = "SELECT COUNT(*) as total FROM auctions a LEFT JOIN makes m ON a.make_id = m.id WHERE $whereClause";
    $countStmt = $pdo->prepare($countQuery);
    $countStmt->execute($params);
    $totalCars = $countStmt->fetch()['total'];
    $totalPages = ceil($totalCars / $carsPerPage);
    
} catch (PDOException $e) {
    error_log("Database error fetching sold auctions: " . $e->getMessage());
    $totalCars = 0;
    $totalPages = 1;
}

// Get statistics
$stats = [
    'total_sold' => 0,
    'total_revenue' => 0,
    'avg_price' => 0
];

try {
    $stmt = $pdo->query("SELECT COUNT(*) as total_sold FROM auctions WHERE is_sold = 1");
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    $stats['total_sold'] = $result['total_sold'] ?? 0;
    
    $stmt = $pdo->query("SELECT SUM(COALESCE(final_price, sold_price)) as total_revenue FROM auctions WHERE is_sold = 1");
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    $stats['total_revenue'] = $result['total_revenue'] ?? 0;
    
    $stmt = $pdo->query("SELECT AVG(COALESCE(final_price, sold_price)) as avg_price FROM auctions WHERE is_sold = 1");
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    $stats['avg_price'] = $result['avg_price'] ?? 0;
    
} catch (PDOException $e) {
    error_log("Database error fetching statistics: " . $e->getMessage());
}

$isLoggedIn = isset($_SESSION['user_id']);
$userName = isset($_SESSION['user_name']) ? $_SESSION['user_name'] : '';
$userRole = isset($_SESSION['user_role']) ? $_SESSION['user_role'] : '';

function safeOutput($value, $default = '') {
    return htmlspecialchars($value ?? $default, ENT_QUOTES, 'UTF-8');
}

function formatCurrency($amount) {
    return number_format(floatval($amount), 2);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<?php seo_head([
    'title'       => 'Sold Vehicle Prices | What Cars Sell For at Auction',
    'title_raw'   => true,
    'description' => 'Real hammer prices from recent Momentum Auctions sales. See what buyers actually paid for cars, bakkies and SUVs before you set your own maximum bid.',
    'canonical'   => 'sold_auctions.php',
    'schema'      => [seo_breadcrumbs([['name' => 'Sold Vehicles', 'url' => 'sold_auctions.php']])],
]); ?>

    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
</head>
<body>
<?php include __DIR__ . '/nav.php'; ?>

<!-- ═══════════════ HERO ═══════════════ -->
<section class="page-hero">
    <div class="container">
        <span class="eyebrow">Results</span>
        <h1>Sold Vehicles</h1>
        <p>Real vehicles, real prices. See what buyers actually paid at recent Momentum auctions.</p>

        <div class="hero-stats">
            <div>
                <div class="hero-stat-value"><?= number_format($stats['total_sold']) ?></div>
                <div class="hero-stat-label">Vehicles Sold</div>
            </div>
            <div>
                <div class="hero-stat-value">R<?= number_format($stats['total_revenue'], 0) ?></div>
                <div class="hero-stat-label">Total Value</div>
            </div>
            <div>
                <div class="hero-stat-value">R<?= number_format($stats['avg_price'], 0) ?></div>
                <div class="hero-stat-label">Average Price</div>
            </div>
        </div>
    </div>
</section>

<!-- ═══════════════ FILTERS ═══════════════ -->
<section class="section-sm">
    <div class="container">
        <form method="GET" action="sold_auctions.php" id="searchForm" class="search-bar">
            <div class="field">
                <label class="label" for="search-text">Search</label>
                <input type="text" class="input" name="search" id="search-text"
                       placeholder="Make, model or year…" value="<?= safeOutput($search) ?>">
            </div>
            <div class="field">
                <label class="label" for="make-select">Make</label>
                <select name="make" id="make-select" class="select">
                    <option value="">All Makes</option>
                    <?php foreach ($makes as $makeOption): ?>
                        <option value="<?= safeOutput($makeOption['id']) ?>" <?= ($selectedMake == $makeOption['id']) ? 'selected' : '' ?>>
                            <?= safeOutput($makeOption['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label class="label" for="sort_by">Sort</label>
                <select name="sort_by" id="sort_by" class="select" onchange="document.getElementById('searchForm').submit()">
                    <option value="recent"     <?= $validatedSortBy==='recent'?'selected':'' ?>>Recently Sold</option>
                    <option value="price_high" <?= $validatedSortBy==='price_high'?'selected':'' ?>>Price: High to Low</option>
                    <option value="price_low"  <?= $validatedSortBy==='price_low'?'selected':'' ?>>Price: Low to High</option>
                    <option value="oldest"     <?= $validatedSortBy==='oldest'?'selected':'' ?>>Oldest First</option>
                </select>
            </div>
            <button type="submit" class="btn btn-lg"><i class="fas fa-magnifying-glass"></i> Search</button>

            <details class="mt-2" style="grid-column:1/-1;" <?= ($minPrice!==''||$maxPrice!=='') ? 'open' : '' ?>>
                <summary style="cursor:pointer;font-weight:700;font-size:var(--fs-sm);color:var(--text-muted);padding:6px 0;">
                    <i class="fas fa-sliders"></i> Price range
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
                    <div class="field" style="justify-content:flex-end;">
                        <a href="sold_auctions.php" class="btn btn-outline btn-block"><i class="fas fa-rotate-left"></i> Reset</a>
                    </div>
                </div>
            </details>
        </form>
    </div>
</section>

<!-- ═══════════════ RESULTS ═══════════════ -->
<section class="section-sm bg-surface" style="padding-top:var(--s-6);">
    <div class="container">
        <div class="row between wrap gap-4 mb-6">
            <div>
                <h2 class="section-title" style="font-size:var(--fs-2xl);margin:0;">Previously Sold</h2>
                <p class="text-muted" style="font-size:var(--fs-sm);margin-top:4px;">
                    <?= number_format($totalCars ?? count($soldAuctions)) ?> vehicle<?= (($totalCars ?? count($soldAuctions)) === 1) ? '' : 's' ?>
                </p>
            </div>
            <a href="auctions.php" class="btn btn-sm"><i class="fas fa-gavel"></i> Bid on Live Auctions</a>
        </div>

        <div class="vehicle-grid">
            <?php if (empty($soldAuctions)): ?>
                <div class="empty-state">
                    <i class="fas fa-car-side"></i>
                    <h3>No sold vehicles found</h3>
                    <p><?= ($selectedMake || $search || $minPrice !== '' || $maxPrice !== '')
                        ? 'Nothing matches those filters. Try widening your search.'
                        : 'No vehicles have been sold through the platform yet.' ?></p>
                    <a href="auctions.php" class="btn"><i class="fas fa-gavel"></i> View Live Auctions</a>
                </div>
            <?php else: ?>
                <?php $cardVariant = 'sold'; ?>
                <?php foreach ($soldAuctions as $v): include __DIR__ . '/includes/vehicle-card.php'; endforeach; ?>
                <?php $cardVariant = 'auction'; ?>
            <?php endif; ?>
        </div>

        <?php if (!empty($totalPages) && $totalPages > 1): ?>
        <nav class="pagination" aria-label="Pagination">
            <?php if ($currentPage > 1): ?>
                <a class="page-link" href="?<?= http_build_query(array_merge($_GET, ['page' => $currentPage - 1])) ?>"><i class="fas fa-chevron-left"></i></a>
            <?php endif; ?>
            <?php
            $startPage = max(1, $currentPage - 2);
            $endPage   = min($totalPages, $currentPage + 2);
            for ($i = $startPage; $i <= $endPage; $i++): ?>
                <a class="page-link <?= $i == $currentPage ? 'active' : '' ?>"
                   href="?<?= http_build_query(array_merge($_GET, ['page' => $i])) ?>"><?= $i ?></a>
            <?php endfor; ?>
            <?php if ($currentPage < $totalPages): ?>
                <a class="page-link" href="?<?= http_build_query(array_merge($_GET, ['page' => $currentPage + 1])) ?>"><i class="fas fa-chevron-right"></i></a>
            <?php endif; ?>
        </nav>
        <?php endif; ?>
    </div>
</section>

<!-- ═══════════════ CTA ═══════════════ -->
<section class="section-sm">
    <div class="container">
        <div class="cta-banner">
            <span class="eyebrow" style="color:rgba(255,255,255,.7);">Your turn</span>
            <h2>The next one could be yours</h2>
            <p>Register to bid for <?= regFeeLabel(0) ?> — fully refundable, and it comes off your invoice when you win.</p>
            <div class="cta-actions">
                <a href="auctions.php" class="btn btn-lg"><i class="fas fa-gavel"></i> Browse Live Auctions</a>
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
