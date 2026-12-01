<?php
/**
 * Closing soon — one link to share anywhere (WhatsApp, Facebook groups, TikTok bio): every
 * lot that ends in the next 48 hours, soonest first, with live countdowns.
 */
require_once __DIR__ . '/config.php';
close_expired_auctions();

$lots = social_closing_lots(48, 48);
$watched = watched_ids(user_id());
$first = $lots[0] ?? null;

$page_title = count($lots) > 0
    ? count($lots) . ' vehicles closing in the next 48 hours'
    : 'Closing soon';
$page_description = 'Last chance to bid: cars, bakkies, trucks, trailers and plant closing in the next 48 hours at '
    . SITE_NAME . '. Free delivery anywhere in South Africa, delivery across SADC.';
$page_image = $first ? social_photo($first) : absolute_link(asset('img/hero-trucks-dark.jpg'));
$page_canonical = absolute_url('closing-soon.php');
$active_nav = 'auctions';
$show_ticker = true;
require __DIR__ . '/includes/header.php';
$shareText = '⏰ Last chance to bid — vehicles closing in the next 48 hours at ' . SITE_NAME
    . '. Free delivery anywhere in SA, delivery across SADC: ' . $page_canonical;
?>

<section class="page-banner page-banner-image" style="background-image:url('<?= asset('img/hero-trucks-dark.jpg') ?>')">
    <div class="container">
        <div class="crumbs"><a href="<?= url('index.php') ?>">Home</a><span>Closing soon</span></div>
        <h1><i class="fa-solid fa-hourglass-end"></i> Closing soon</h1>
        <p><?= count($lots) ?> <?= count($lots) === 1 ? 'lot ends' : 'lots end' ?> in the next 48 hours. Bid now —
           <strong>free delivery anywhere in South Africa</strong>, and we deliver across SADC.</p>
        <div class="share-row" style="margin-top:14px">
            <a class="share-btn share-whatsapp" target="_blank" rel="noopener" href="https://wa.me/?text=<?= rawurlencode($shareText) ?>"><i class="fa-brands fa-whatsapp"></i> Share on WhatsApp</a>
            <a class="share-btn share-facebook" target="_blank" rel="noopener" href="https://www.facebook.com/sharer/sharer.php?u=<?= rawurlencode($page_canonical) ?>"><i class="fa-brands fa-facebook-f"></i> Share on Facebook</a>
        </div>
    </div>
</section>

<section class="section">
    <div class="container">
        <?php if ($lots): ?>
            <div class="vehicle-grid">
                <?php foreach ($lots as $v) { include __DIR__ . '/includes/vehicle-card.php'; } ?>
            </div>
        <?php else: ?>
            <div class="empty-state">
                <i class="fa-solid fa-hourglass-start"></i>
                <h2>Nothing closes in the next 48 hours</h2>
                <p class="text-muted">There is still plenty open for bidding.</p>
                <div class="row" style="justify-content:center">
                    <a class="btn btn-brand" href="<?= url('inventory.php') ?>">See every lot</a>
                    <a class="btn btn-outline" href="<?= url('alerts.php') ?>">Get vehicle alerts</a>
                </div>
            </div>
        <?php endif; ?>
    </div>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
