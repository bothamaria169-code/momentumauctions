<?php
require_once __DIR__ . '/config.php';
close_expired_auctions();

// The old Momentum site used auction.php?id=N for a single lot. Those ids carried over.
if (input('slug') === '' && ($oldId = (int) input('id')) > 0) {
    $lot = find_vehicle(null, $oldId);
    header('Location: ' . ($lot ? absolute_link(vehicle_url($lot)) : absolute_link(url('auctions.php'))), true, 301);
    exit;
}

$find = db()->prepare('SELECT * FROM auction_events WHERE slug = ? AND is_published = 1');
$find->execute([input('slug')]);
$event = $find->fetch();

if (!$event) {
    http_response_code(404);
    $page_title = 'Auction not found';
    require __DIR__ . '/includes/header.php';
    echo '<section class="section"><div class="container"><div class="empty-state"><i class="fa-solid fa-calendar-xmark"></i><h2>That auction could not be found</h2>'
        . '<a class="btn btn-brand" href="' . url('auctions.php') . '">See current auctions</a></div></div></section>';
    require __DIR__ . '/includes/footer.php';
    exit;
}

$category = input('category');
$where = "v.auction_event_id = ? AND v.status NOT IN ('draft','withdrawn')";
$params = [(int) $event['id']];
if (isset(CATEGORIES[$category])) {
    $where .= ' AND v.category = ?';
    $params[] = $category;
}
// Lots with bids first (that is where the action is), then the rest; each half in closing order.
$lots = fetch_vehicles($where, $params, "v.status <> 'active', v.bid_count = 0, v.auction_ends_at ASC, v.lot_number ASC, v.id ASC", 500);

$summary = db()->prepare("SELECT COUNT(*) AS lots, COALESCE(SUM(status = 'active'), 0) AS open_lots, COALESCE(SUM(bid_count), 0) AS bids,
        MIN(CASE WHEN status = 'active' THEN auction_ends_at END) AS next_close, MAX(auction_ends_at) AS last_close,
        GROUP_CONCAT(DISTINCT category) AS categories
    FROM vehicles WHERE auction_event_id = ? AND status NOT IN ('draft','withdrawn')");
$summary->execute([(int) $event['id']]);
$stats = $summary->fetch();
$eventCategories = array_filter(explode(',', (string) $stats['categories']));
$watched = watched_ids(user_id());

$page_title = $event['title'];
$page_description = $event['description'] ?: 'Auction catalogue from ' . SITE_NAME . '.';
$active_nav = 'auctions';
require __DIR__ . '/includes/header.php';
?>

<section class="page-banner page-banner-image" style="background-image:url('<?= asset('img/hero-trucks-dark.jpg') ?>')">
    <div class="container">
        <div class="crumbs"><a href="<?= url('index.php') ?>">Home</a><span><a href="<?= url('auctions.php') ?>">Auctions</a></span><span><?= e($event['title']) ?></span></div>
        <h1><?= e($event['title']) ?></h1>
        <p><?= e($event['description']) ?></p>
        <div class="pdp-meta mt-2">
            <span><i class="fa-solid fa-layer-group"></i><?= (int) $stats['lots'] ?> lots</span>
            <span><i class="fa-solid fa-location-dot"></i><?= e($event['location']) ?></span>
            <span><i class="fa-regular fa-calendar"></i>Lot 1 closes <?= e(format_datetime($event['ends_at'])) ?></span>
            <span><i class="fa-solid fa-gavel"></i><?= (int) $stats['bids'] ?> bids</span>
            <?php if ($stats['next_close']): ?>
                <span><i class="fa-regular fa-clock"></i>Next lot closes in <span class="countdown" data-ends="<?= e(iso_datetime($stats['next_close'])) ?>"><?= e(time_left_label($stats['next_close'])) ?></span></span>
            <?php endif; ?>
        </div>
    </div>
</section>

<section class="section-tight section-alt">
    <div class="container">
        <div class="results-bar">
            <div class="chips-row mb-0">
                <a class="cat-pill<?= $category === '' ? ' active' : '' ?>" href="<?= e(event_url($event)) ?>">All lots <small><?= (int) $stats['lots'] ?></small></a>
                <?php if (count($eventCategories) > 1): foreach ($eventCategories as $key): ?>
                    <a class="cat-pill<?= $category === $key ? ' active' : '' ?>" href="<?= e(url('auction.php', ['slug' => $event['slug'], 'category' => $key])) ?>"><i class="fa-solid <?= category_icon($key) ?>"></i> <?= e(category_label($key)) ?></a>
                <?php endforeach; endif; ?>
            </div>
            <?php if (!current_user()): ?>
                <a class="btn btn-brand" href="<?= url('register.php', ['redirect' => event_url($event)]) ?>"><i class="fa-solid fa-user-plus"></i> Register to bid</a>
            <?php endif; ?>
        </div>

        <?php if ($lots): ?>
            <div class="vehicle-grid" data-bids-first>
                <?php foreach ($lots as $v) { include __DIR__ . '/includes/vehicle-card.php'; } ?>
            </div>
        <?php else: ?>
            <div class="empty-state"><i class="fa-solid fa-layer-group"></i><h3>No lots in this catalogue yet</h3></div>
        <?php endif; ?>
    </div>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
