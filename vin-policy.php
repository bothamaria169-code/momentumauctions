<?php
/**
 * Why we don't display VINs online, and the verified channels through which a VIN is shared
 * (includes/vin.php). Linked from every lot page and the footer.
 */
require_once __DIR__ . '/config.php';

$page_title = 'Why we don\'t display VINs online';
$page_description = 'For your safety we do not publish VINs online. Here is why, and how registered bidders, approved finance clients and Pre-Auction buyers get the VIN.';
require __DIR__ . '/includes/header.php';
?>
<section class="page-banner">
    <div class="container">
        <div class="crumbs"><a href="<?= url('index.php') ?>">Home</a><span>VIN policy</span></div>
        <span class="eyebrow"><i class="fa-solid fa-shield-halved"></i> Your safety first</span>
        <h1>Why we don't display VINs online</h1>
        <p>For the privacy and security of our vehicles and customers, we do not publish VINs on our website.</p>
    </div>
</section>

<section class="section">
    <div class="container" style="max-width:860px">
        <article class="prose vin-policy">
            <?php require __DIR__ . '/includes/vin-policy-body.php'; ?>
        </article>

    </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
