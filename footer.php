<?php include __DIR__ . '/live_ticker.php'; ?>
<?php
// Cache-bust on the file's own mtime. .htaccess tells browsers to keep
// CSS for a month, so without this a footer restyle would not reach
// anyone who had already visited until that month was up.
$__footCss = __DIR__ . '/footer-style.css';
$__footVer = is_file($__footCss) ? filemtime($__footCss) : time();
?>
<link rel="stylesheet" href="footer-style.css?v=<?= $__footVer ?>">

<footer>
    <div class="footer-container">
        <div class="footer-content">
            <div class="footer-section">
                <h3>Momentum Auctions</h3>
                <p>South Africa's leading vehicle auction house since 2010. Quality, transparency, and excellence in every transaction.</p>
            </div>
            
            <div class="footer-section">
                <h3>Quick Links</h3>
                <a href="about.php">About Us</a>
                <a href="auctions.php">Live Auctions</a>
                <a href="preauction.php">Pre-Auction Deals</a>
                <a href="financing.php">Financing</a>
                <a href="testimonials.php">Testimonials</a>
                <a href="careers.php">Careers</a>
                <a href="contact.php">Contact</a>
            </div>
            
            <div class="footer-section">
                <h3>Contact Us</h3>
                <p><i class="fas fa-phone"></i> +27 10 516 0683</p>
                <p><i class="fas fa-envelope"></i> info@momentumauctions.co.za</p>
                <p><i class="fas fa-envelope"></i> finance@momentumauctions.co.za</p>
                <p style="margin-top: 15px;"><i class="fas fa-map-marker-alt"></i> <strong>Head Office:</strong><br>53 Sterling Road, Samrand Business Park, Centurion 0187</p>
                <p style="margin-top: 15px;"><i class="fas fa-warehouse"></i> <strong>Auction Warehouse:</strong><br>1 Leyland Rd, Aureus, Randfontein 1706</p>
            </div>
        </div>
        
        <!-- ── Where we deliver ──────────────────────────────
             Sitewide internal links to the region landing pages.
             Without a link from every page these would be orphans
             and Google would rarely crawl them. -->
        <?php if (is_file(__DIR__ . '/regions.php')):
            require_once __DIR__ . '/regions.php'; ?>
        <div class="footer-regions">
            <h3>Vehicle auctions near you</h3>
            <p class="footer-regions-row">
                <?php foreach (region_provinces() as $slug => $r): ?>
                    <a href="region.php?r=<?= $slug ?>">Car auctions <?= htmlspecialchars($r['name']) ?></a>
                <?php endforeach; ?>
            </p>
            <h3 style="margin-top:16px;">Cross-border buyers</h3>
            <p class="footer-regions-row">
                <?php foreach (region_countries() as $slug => $r): ?>
                    <a href="region.php?r=<?= $slug ?>">Import to <?= htmlspecialchars($r['name']) ?></a>
                <?php endforeach; ?>
            </p>
        </div>
        <?php endif; ?>

        <div class="footer-bottom">
            <p>&copy; <?= date('Y') ?> Momentum Auctions (Pty) Ltd. All rights reserved.</p>
        </div>
    </div>
</footer>

<a href="https://wa.me/27719652014" class="whatsapp-float" target="_blank" title="Chat on WhatsApp">
    <i class="fab fa-whatsapp"></i>
</a>
