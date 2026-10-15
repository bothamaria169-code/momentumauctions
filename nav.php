<?php
// ============================================================
// nav.php — Momentum Auctions single shared site header
// Include once per page near the top of the body.
// Text-only menu (no icons) with dropdown carets; mobile hamburger;
// adapts to login state + role. All styles are scoped under
// #siteHeader so they stay consistent regardless of page CSS.
// ============================================================

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$__navLoggedIn = isset($_SESSION['user_id']);
$__navName     = $_SESSION['user_name'] ?? '';
$__navRole     = $_SESSION['user_role'] ?? '';
$__navDash     = ($__navRole === 'admin') ? 'admin_dashboard.php' : 'user_dashboard.php';
$__navCurrent  = basename($_SERVER['PHP_SELF'] ?? '');

if (!function_exists('navIsActive')) {
    function navIsActive(string $page): string {
        global $__navCurrent;
        return $__navCurrent === $page ? ' active' : '';
    }
    function navGroupActive(array $pages): string {
        global $__navCurrent;
        return in_array($__navCurrent, $pages, true) ? ' active' : '';
    }
}
?>
<?php
// Site-wide design system. nav.php is included by every page, so linking
// here rolls the stylesheet out everywhere in one place. The ?v= cache-bust
// uses the file's mtime so browsers pick up edits immediately.
$__cssPath = __DIR__ . '/assets/css/main.css';
$__cssVer  = is_file($__cssPath) ? filemtime($__cssPath) : time();
$__jsPath  = __DIR__ . '/assets/js/main.js';
$__jsVer   = is_file($__jsPath) ? filemtime($__jsPath) : time();
?>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="assets/css/main.css?v=<?= $__cssVer ?>">
<script defer src="assets/js/main.js?v=<?= $__jsVer ?>"></script>


<nav id="siteHeader" role="navigation" aria-label="Main navigation">
    <div class="nav-container">
        <a href="index.php" class="logo" aria-label="Momentum Auctions — Home">
            <img src="logo-rectangle.png" alt="Momentum Auctions"
                 onerror="this.onerror=null;this.src='logo.png';">
        </a>

        <button class="menu-toggle" id="navToggle" aria-label="Toggle menu" aria-expanded="false" onclick="toggleMenu()">
            <span></span><span></span><span></span>
        </button>

        <div class="nav-links" id="navLinks">
            <a href="index.php" class="<?= trim(navIsActive('index.php')) ?>">Home</a>
            <a href="auctions.php" class="<?= trim(navIsActive('auctions.php')) ?>">Auctions</a>
            <a href="upcoming-auctions.php" class="<?= trim(navIsActive('upcoming-auctions.php')) ?>">Upcoming Auctions</a>
            <a href="sold_auctions.php" class="<?= trim(navIsActive('sold_auctions.php')) ?>">Sold Vehicles</a>

            <div class="dropdown<?= navGroupActive(['about.php','team.php','testimonials.php','careers.php']) ?>" onclick="toggleDropdown(event)">
                <span class="dropdown-toggle">About Us<span class="dd-arrow"></span></span>
                <div class="dropdown-menu">
                    <a href="about.php" class="<?= trim(navIsActive('about.php')) ?>">Company Overview</a>
                    <a href="team.php" class="<?= trim(navIsActive('team.php')) ?>">Our Team</a>
                    <a href="testimonials.php" class="<?= trim(navIsActive('testimonials.php')) ?>">Testimonials</a>
                    <a href="careers.php" class="<?= trim(navIsActive('careers.php')) ?>">Careers</a>
                </div>
            </div>

            <div class="dropdown<?= navGroupActive(['preauction.php','auction-guide.php','financing.php','news.php','news-post.php','tag.php']) ?>" onclick="toggleDropdown(event)">
                <span class="dropdown-toggle">Services<span class="dd-arrow"></span></span>
                <div class="dropdown-menu">
                    <a href="preauction.php" class="<?= trim(navIsActive('preauction.php')) ?>">Pre-Auction Deals</a>
                    <a href="auction-guide.php" class="<?= trim(navIsActive('auction-guide.php')) ?>">Auction Guide</a>
                    <a href="financing.php" class="<?= trim(navIsActive('financing.php')) ?>">Financing Options</a>
                    <a href="news.php" class="<?= trim(navIsActive('news.php')) ?>">Guides &amp; News</a>
                </div>
            </div>

            <a href="faq.php" class="<?= trim(navIsActive('faq.php')) ?>">FAQ</a>
            <a href="contact.php" class="<?= trim(navIsActive('contact.php')) ?>">Contact</a>

            <div class="nav-auth">
                <?php if ($__navLoggedIn): ?>
                    <span class="user-name"><?= htmlspecialchars($__navName) ?></span>
                    <a href="<?= $__navDash ?>" class="btn btn-dark">Dashboard</a>
                    <a href="logout.php" class="btn btn-outline">Logout</a>
                <?php else: ?>
                    <a href="login.php" class="btn btn-outline">Login</a>
                    <a href="register.php" class="btn">Register</a>
                <?php endif; ?>
            </div>
        </div>
    </div>
</nav>

<script>
// Shared header behaviour (defined once; safe if a page also defines these)
function toggleMenu() {
    var links = document.getElementById('navLinks');
    var tgl = document.getElementById('navToggle');
    if (!links) return;
    var open = links.classList.toggle('active');
    if (tgl) tgl.setAttribute('aria-expanded', open ? 'true' : 'false');
}
function toggleDropdown(event) {
    // Only act as a click-toggle on mobile widths
    if (window.innerWidth <= 992) {
        var dd = event.currentTarget;
        // ignore clicks on the actual links inside the menu (let them navigate)
        if (event.target.closest('.dropdown-menu')) return;
        event.stopPropagation();
        dd.classList.toggle('active');
    }
}
document.addEventListener('click', function (e) {
    var header = document.getElementById('siteHeader');
    var links = document.getElementById('navLinks');
    if (header && links && !header.contains(e.target)) {
        links.classList.remove('active');
        document.querySelectorAll('#siteHeader .dropdown.active').forEach(function (d) { d.classList.remove('active'); });
    }
});
</script>
