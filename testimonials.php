<?php
session_start();
require_once __DIR__ . '/seo.php';
require 'config.php';

// Fetch active testimonials
$testimonials = [];
try {
    $testimonials = $pdo->query("
        SELECT author_name, author_role, content, rating, image_url
        FROM testimonials
        WHERE is_active = 1
        ORDER BY sort_order ASC, id DESC
    ")->fetchAll();
} catch (Throwable $e) {
    $testimonials = [];
}

$isLoggedIn = isset($_SESSION['user_id']);
$userName   = $_SESSION['user_name'] ?? '';
$userRole   = $_SESSION['user_role'] ?? '';

function safeOutput($value, $default = '') {
    return htmlspecialchars($value ?? $default, ENT_QUOTES, 'UTF-8');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<?php seo_head([
    'title'       => 'Reviews & Testimonials | Momentum Auctions',
    'title_raw'   => true,
    'description' => 'What buyers say after winning a vehicle at Momentum Auctions — on pricing, transparency, collection and delivery across South Africa.',
    'canonical'   => 'testimonials.php',
    'schema'      => [seo_breadcrumbs([['name' => 'Testimonials', 'url' => 'testimonials.php']])],
]); ?>

    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
</head>
<body>
    <?php include __DIR__ . '/nav.php'; ?>

    <section class="page-header">
        <div class="container">
            <div class="badge"><i class="fas fa-star"></i> Testimonials</div>
            <h1>What Our Buyers Say</h1>
            <p>Real stories from real buyers. Trusted vehicle auctions with quality, transparency and excellent service.</p>
            <div class="header-stats">
                <div><div class="num"><?= count($testimonials) ?>+</div><div class="lbl">Happy Buyers</div></div>
                <div><div class="num"><?= date('Y') - 2010 ?>+</div><div class="lbl">Years Trusted</div></div>
                <div><div class="num">100%</div><div class="lbl">Transparent</div></div>
            </div>
        </div>
    </section>

    <div class="container">
        <div class="grid">
            <?php if (empty($testimonials)): ?>
                <div class="empty">
                    <i class="fas fa-comment-dots"></i>
                    <h3>Testimonials Coming Soon</h3>
                    <p>We're collecting stories from our happy buyers. Check back soon!</p>
                </div>
            <?php else: foreach ($testimonials as $t):
                $initials = strtoupper(mb_substr(trim($t['author_name']), 0, 1));
            ?>
                <div class="t-card">
                    <div class="t-quote"><i class="fas fa-quote-left"></i></div>
                    <div class="t-stars">
                        <?php for ($i = 0; $i < 5; $i++): ?>
                            <i class="fa<?= $i < (int)$t['rating'] ? 's' : 'r' ?> fa-star"></i>
                        <?php endfor; ?>
                    </div>
                    <div class="t-content"><?= nl2br(safeOutput($t['content'])) ?></div>
                    <div class="t-author">
                        <?php if (!empty($t['image_url'])): ?>
                            <img src="<?= safeOutput($t['image_url']) ?>" alt="<?= safeOutput($t['author_name']) ?>" class="t-avatar" style="background:none;" onerror="this.style.display='none';this.nextElementSibling.style.display='flex';">
                            <div class="t-avatar" style="display:none;"><?= safeOutput($initials) ?></div>
                        <?php else: ?>
                            <div class="t-avatar"><?= safeOutput($initials) ?></div>
                        <?php endif; ?>
                        <div>
                            <div class="t-name"><?= safeOutput($t['author_name']) ?></div>
                            <?php if (!empty($t['author_role'])): ?>
                                <div class="t-role"><?= safeOutput($t['author_role']) ?></div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            <?php endforeach; endif; ?>
        </div>
    </div>

    <section class="cta">
        <div class="container">
            <h2>Ready to find your next vehicle?</h2>
            <p>Join thousands of satisfied buyers bidding on quality vehicles.</p>
            <a href="auctions.php" class="btn"><i class="fas fa-gavel"></i> Browse Live Auctions</a>
        </div>
    </section>

    <script>
        function toggleMenu() {
            document.getElementById('navLinks').classList.toggle('active');
        }
        function toggleDropdown(event) {
            if (window.innerWidth <= 768) {
                event.stopPropagation();
                event.currentTarget.classList.toggle('active');
            }
        }
    </script>
    <?php require 'footer.php'; ?>
</body>
</html>
