<?php
require_once dirname(__DIR__) . '/config.php';
require_admin();

$stats = db()->query("SELECT
        (SELECT COUNT(*) FROM vehicles WHERE status = 'active') AS open_lots,
        (SELECT COUNT(*) FROM vehicles WHERE status = 'ended') AS awaiting,
        (SELECT COUNT(*) FROM vehicles WHERE status = 'sold') AS sold,
        (SELECT COUNT(*) FROM bids) AS bids,
        (SELECT COUNT(*) FROM bids WHERE created_at >= CURDATE()) AS bids_today,
        (SELECT COUNT(*) FROM users WHERE role = 'bidder') AS bidders,
        (SELECT COUNT(*) FROM enquiries WHERE status = 'new') AS new_enquiries,
        (SELECT COALESCE(SUM(current_bid), 0) FROM vehicles WHERE status = 'active') AS bid_value")->fetch();
$closing = fetch_vehicles("v.status = 'active'", [], 'v.auction_ends_at ASC', 8);
$latestBids = db()->query('SELECT b.amount, b.created_at, u.bidder_number, u.first_name, u.last_name, v.slug, v.year, v.make, v.model, v.lot_number
    FROM bids b JOIN users u ON u.id = b.user_id JOIN vehicles v ON v.id = b.vehicle_id ORDER BY b.id DESC LIMIT 10')->fetchAll();
$latestEnquiries = db()->query('SELECT * FROM enquiries ORDER BY id DESC LIMIT 6')->fetchAll();
$lastImport = db()->query('SELECT * FROM import_runs ORDER BY id DESC LIMIT 1')->fetch();

$admin_title = 'Dashboard';
$admin_nav = 'dashboard';
$admin_actions = '<a class="btn btn-brand" href="' . url('admin/vehicle-edit.php') . '"><i class="fa-solid fa-plus"></i> Add vehicle</a>';
require APP_ROOT . '/includes/admin-header.php';
$everyone = input('bids') === 'all';
$myBids = staff_bids((int) user_id(), $everyone);
$resultTag = ['outbid' => ['Outbid', 'red'], 'leading' => ['Leading', 'green'], 'won' => ['Won', 'green'], 'lost' => ['Lost', ''], 'closed' => ['Closed, not sold', '']];
?>

<section class="admin-card my-bids">
    <div class="my-bids-head">
        <h2 class="mb-0"><i class="fa-solid fa-gavel"></i> <?= $everyone ? 'Bids the office placed for customers' : 'Bids I placed for customers' ?></h2>
        <a class="btn btn-outline btn-sm" href="<?= url('admin/index.php', $everyone ? [] : ['bids' => 'all']) ?>"><?= $everyone ? 'Only mine' : 'Whole office' ?></a>
    </div>
    <?php if ($myBids): $open = array_filter($myBids, static fn($b) => in_array($b['result'], ['outbid', 'leading'], true)); ?>
        <p class="help"><?= count($open) ?> open · <?= count(array_filter($open, static fn($b) => $b['result'] === 'outbid')) ?> outbid · open lots and the last 7 days</p>
        <div class="my-bids-grid">
            <?php foreach ($myBids as $b): $v = $b['lot']; $u = $b['user']; [$tag, $tone] = $resultTag[$b['result']]; $isOpen = in_array($b['result'], ['outbid', 'leading'], true); ?>
                <article class="my-bid is-<?= e($b['result']) ?>">
                    <a href="<?= e(vehicle_url($v)) ?>" target="_blank" rel="noopener"><img src="<?= e(media($v['cover'])) ?>" alt="" loading="lazy"></a>
                    <div class="my-bid-body">
                        <strong><?= e(vehicle_title($v)) ?></strong>
                        <span class="help"><?= $v['lot_number'] ? 'Lot ' . (int) $v['lot_number'] . ' · ' : '' ?>for <b><?= e(trim($u['first_name'] . ' ' . $u['last_name'])) ?></b></span>
                        <span><span class="status-tag <?= $tone ?>"><?= e($tag) ?></span>
                            <?= $isOpen ? 'Now ' . e(format_rand((float) $v['current_bid'])) . ' · their bid ' . e(format_rand($b['my_top'])) : ($b['result'] === 'won' ? 'at ' . e(format_rand((float) ($v['sold_price'] ?? $v['current_bid']))) : 'their bid ' . e(format_rand($b['my_top']))) ?></span>
                        <span class="help"><?= $isOpen ? 'Closes ' . e(format_datetime($v['auction_ends_at'], 'D H:i')) . ' (' . e(time_left_label($v['auction_ends_at'])) . ')' : 'Closed ' . e(format_datetime($v['auction_ends_at'], 'D j M')) ?></span>
                        <?php if ($isOpen): ?>
                            <div class="my-bid-actions">
                                <a class="btn btn-sm <?= $b['result'] === 'outbid' ? 'btn-brand' : 'btn-outline' ?>" href="<?= e(url('admin/bid-desk.php', ['place' => $v['id'], 'bidder' => $u['id']])) ?>"><i class="fa-solid fa-gavel"></i> <?= $b['result'] === 'outbid' ? 'Bid again' : 'Bid' ?></a>
                                <?php if ($u['phone']): ?><a class="btn btn-sm btn-dark" href="tel:<?= e((string) $u['phone']) ?>"><i class="fa-solid fa-phone"></i></a><?php endif; ?>
                            </div>
                        <?php elseif ($b['result'] === 'won'): ?>
                            <div class="my-bid-actions"><a class="btn btn-sm btn-outline" href="<?= e(url('admin/invoices.php', ['kind' => 'purchase', 'lot' => $v['slug'], 'user_id' => $u['id']])) ?>#create"><i class="fa-solid fa-file-invoice"></i> Invoice</a></div>
                        <?php endif; ?>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    <?php else: ?>
        <p class="help mb-0"><?= $everyone ? 'Nobody in the office has bid for a customer in the last 7 days.' : 'You have not bid for a customer in the last 7 days.' ?>
            <a href="<?= url('admin/bid-desk.php') ?>">Open the Bid desk</a></p>
    <?php endif; ?>
</section>

<div class="stat-cards">
    <div class="stat-card"><div class="num"><?= (int) $stats['open_lots'] ?></div><div class="label">Open lots</div></div>
    <div class="stat-card"><div class="num"><?= (int) $stats['bids_today'] ?></div><div class="label">Bids today (<?= (int) $stats['bids'] ?> total)</div></div>
    <div class="stat-card"><div class="num" style="font-size:1.7rem"><?= e(format_rand($stats['bid_value'])) ?></div><div class="label">Current bids on open lots</div></div>
    <div class="stat-card"><div class="num"><?= (int) $stats['bidders'] ?></div><div class="label">Registered bidders</div></div>
    <div class="stat-card"><div class="num"><?= (int) $stats['new_enquiries'] ?></div><div class="label">New enquiries</div></div>
    <div class="stat-card"><div class="num"><?= (int) $stats['awaiting'] ?></div><div class="label">Closed below reserve</div></div>
    <div class="stat-card"><div class="num"><?= (int) $stats['sold'] ?></div><div class="label">Sold on auction</div></div>
</div>

<?php $byType = [];
foreach (db()->query("SELECT category, SUM(status IN ('active','coming_soon')) AS live, SUM(status = 'draft') AS waiting,
        SUM(status = 'sold') AS sold, SUM(status NOT IN ('sold','draft','active','coming_soon')) AS other FROM vehicles GROUP BY category") as $row) {
    $byType[$row['category']] = $row;
} ?>
<div class="admin-card">
    <h2>Stock by type</h2>
    <div class="type-cards">
        <?php foreach (CATEGORY_GROUPS as $groupKey => [$groupName, $groupCategories, $groupIcon]):
            $sum = static fn(string $field): int => array_sum(array_map(static fn($c) => (int) ($byType[$c][$field] ?? 0), $groupCategories)); ?>
            <div class="type-card">
                <div class="type-card-head"><i class="fa-solid <?= e($groupIcon) ?>"></i><strong><?= e($groupName) ?></strong></div>
                <div class="type-card-figures">
                    <a href="<?= url('admin/vehicles.php', ['group' => $groupKey, 'status' => 'active']) ?>"><b><?= $sum('live') ?></b><span>on auction</span></a>
                    <a href="<?= url('admin/price-check.php', ['group' => $groupKey]) ?>"><b><?= $sum('waiting') ?></b><span>waiting approval</span></a>
                    <a href="<?= url('admin/sold.php', ['group' => $groupKey]) ?>"><b><?= $sum('sold') ?></b><span>sold</span></a>
                </div>
                <div class="type-card-links">
                    <a class="btn btn-outline btn-sm" href="<?= url('admin/vehicles.php', ['group' => $groupKey]) ?>">Open in admin</a>
                    <a class="btn btn-outline btn-sm" href="<?= url('inventory.php', ['group' => $groupKey]) ?>" target="_blank" rel="noopener">See on website</a>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
</div>

<?php if (has_tables('social_posts')):
    $social = social_dashboard_stats(7);
    $socialPosts = array_slice(social_recent_posts(8), 0, 8);
    $sent = array_sum(array_column($social, 'posted'));
    $failedCount = array_sum(array_column($social, 'failed'));
    $guidesLive = articles_count(); ?>
<div class="admin-card">
    <div class="section-head" style="margin-bottom:.8rem">
        <h2 class="mb-0">Social media — last 7 days</h2>
        <a class="view-all" href="<?= url('admin/social.php') ?>">Social media</a>
    </div>
    <div class="social-stats">
        <div class="social-stat total">
            <strong><?= number_format($sent) ?></strong><span>posts went out</span>
            <?php if ($failedCount > 0): ?><em><?= $failedCount ?> failed — see below</em><?php else: ?><em>none failed</em><?php endif; ?>
        </div>
        <?php foreach (SOCIAL_PLATFORMS as $platform => $label):
            $row = $social[$platform];
            if (!social_connected($platform) && $row['posted'] === 0 && $row['failed'] === 0) { continue; } ?>
            <div class="social-stat<?= $row['failed'] > 0 ? ' has-failed' : '' ?>">
                <strong><?= $row['posted'] ?></strong><span><?= e($label) ?></span>
                <em><?= $row['today'] ?> today<?= $row['failed'] > 0 ? ' · ' . $row['failed'] . ' failed' : '' ?><?= $row['last'] ? ' · last ' . e(format_datetime($row['last'], 'D H:i')) : '' ?></em>
            </div>
        <?php endforeach; ?>
        <div class="social-stat">
            <strong><?= $guidesLive ?></strong><span>Buying guides live</span>
            <em><a href="<?= url('admin/articles.php') ?>">Guides (AI)</a></em>
        </div>
    </div>
    <?php if ($socialPosts): ?>
        <div class="table-wrap mt-2">
            <table class="table">
                <thead><tr><th>When</th><th>Where</th><th>What</th><th>Result</th></tr></thead>
                <tbody>
                <?php foreach ($socialPosts as $post): ?>
                    <tr>
                        <td><?= e(format_datetime($post['created_at'], 'D j M H:i')) ?></td>
                        <td><?= e(SOCIAL_PLATFORMS[$post['platform']] ?? $post['platform']) ?></td>
                        <td><?= match ($post['kind']) {
                                'closing' => 'Closing-soon roundup',
                                'showcase' => 'Website showcase',
                                'news' => 'News share',
                                'guide' => 'Buying guide',
                                'promo' => 'Promo picture',
                                'video' => 'Weekly video',
                                default => $post['make'] ? e(vehicle_title($post)) : 'Lot of the day',
                            } ?></td>
                        <td><?= $post['status'] === 'posted'
                                ? '<span class="status-tag green">posted</span>'
                                : '<span class="status-tag red">failed</span> <span class="help">' . e(mb_substr((string) $post['error'], 0, 90)) . '</span>' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php else: ?>
        <p class="text-muted mb-0 mt-1">Nothing posted yet. Connect the accounts on <a href="<?= url('admin/social.php') ?>">Social media</a>.</p>
    <?php endif; ?>
</div>
<?php endif; ?>

<div class="admin-card">
    <div class="section-head" style="margin-bottom:.8rem"><h2 class="mb-0">Closing next</h2><a class="view-all" href="<?= url('admin/vehicles.php') ?>">All lots</a></div>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Lot</th><th>Vehicle</th><th>Current bid</th><th>Reserve</th><th>Bids</th><th>Closes in</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($closing as $v): ?>
                <tr>
                    <td><?= (int) $v['lot_number'] ?></td>
                    <td><a href="<?= e(vehicle_url($v)) ?>" target="_blank"><strong><?= e(vehicle_title($v)) ?></strong></a><br><span class="help"><?= e($v['stock_code']) ?> · <?= e($v['event_title']) ?></span></td>
                    <td><?= e(format_rand($v['current_bid'])) ?></td>
                    <td><?= e(format_rand($v['reserve_price'])) ?> <?= $v['current_bid'] !== null ? '<span class="status-tag ' . (reserve_met($v) ? 'green">Met' : 'yellow">' . reserve_progress($v) . '%') . '</span>' : '' ?></td>
                    <td><?= (int) $v['bid_count'] ?></td>
                    <td><span class="countdown" data-ends="<?= e(iso_datetime($v['auction_ends_at'])) ?>"><?= e(time_left_label($v['auction_ends_at'])) ?></span></td>
                    <td><a class="btn btn-outline btn-sm" href="<?= url('admin/vehicle-edit.php', ['id' => $v['id']]) ?>">Edit</a></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$closing): ?><tr><td colspan="7" class="text-muted">No open lots.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php
$dashReviews = testimonials(0, 'all');
$reviewCounts = array_count_values(array_column($dashReviews, 'status')) + ['published' => 0, 'pending' => 0, 'hidden' => 0];
?>
<div class="admin-card">
    <div class="section-head" style="margin-bottom:.8rem">
        <h2 class="mb-0">Testimonials</h2>
        <a class="view-all" href="<?= url('admin/testimonials.php') ?>">Manage reviews</a>
    </div>
    <p>
        <span class="status-tag green"><?= $reviewCounts['published'] ?> live</span>
        <span class="status-tag yellow"><?= $reviewCounts['pending'] ?> waiting</span>
        <span class="status-tag red"><?= $reviewCounts['hidden'] ?> hidden</span>
        &nbsp;<a href="<?= url('testimonials.php') ?>" target="_blank">See the reviews page</a>
    </p>
    <?php if ($dashGoogle = google_reviews()): ?>
        <p><?= google_rating_badge($dashGoogle) ?></p>
    <?php elseif (google_reviews_key() === ''): ?>
        <p class="help">Google reviews are not connected yet. <a href="<?= url('admin/testimonials.php') ?>#google">Add the review link and API key</a>.</p>
    <?php endif; ?>
    <?php if ($dashReviews): ?>
        <div class="review-grid">
            <?php foreach (array_slice($dashReviews, 0, 6) as $review): ?>
                <figure class="review-card">
                    <?= review_photo($review) ?>
                    <?= rating_stars((int) $review['rating']) ?>
                    <blockquote><?= e($review['quote']) ?></blockquote>
                    <figcaption>
                        <strong><?= e($review['name']) ?></strong>
                        <span><?= e(implode(' · ', array_filter([$review['location'], $review['bought']]))) ?></span>
                        <span class="status-tag <?= ['published' => 'green', 'pending' => 'yellow', 'hidden' => 'red'][$review['status']] ?? '' ?>" style="justify-self:start"><?= e(['published' => 'live', 'pending' => 'waiting', 'hidden' => 'hidden'][$review['status']] ?? $review['status']) ?></span>
                    </figcaption>
                </figure>
            <?php endforeach; ?>
        </div>
        <?php if (count($dashReviews) > 6): ?>
            <p class="help mt-1 mb-0">Showing 6 of <?= count($dashReviews) ?> — <a href="<?= url('admin/testimonials.php') ?>">see them all</a>.</p>
        <?php endif; ?>
    <?php else: ?>
        <p class="text-muted mb-0">No reviews yet.</p>
    <?php endif; ?>
</div>

<div class="form-grid" style="align-items:start">
    <div class="admin-card">
        <div class="section-head" style="margin-bottom:.8rem"><h2 class="mb-0">Latest bids</h2><a class="view-all" href="<?= url('admin/bids.php') ?>">All bids</a></div>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Time</th><th>Bidder</th><th>Lot</th><th>Amount</th></tr></thead>
                <tbody>
                <?php foreach ($latestBids as $bid): ?>
                    <tr>
                        <td><?= e(format_datetime($bid['created_at'], 'j M H:i:s')) ?></td>
                        <td><?= e($bid['bidder_number']) ?><br><span class="help"><?= e($bid['first_name'] . ' ' . $bid['last_name']) ?></span></td>
                        <td><a href="<?= e(vehicle_url($bid)) ?>" target="_blank"><?= e(vehicle_title($bid)) ?></a></td>
                        <td><strong><?= e(format_rand($bid['amount'])) ?></strong></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$latestBids): ?><tr><td colspan="4" class="text-muted">No bids yet.</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
    <div>
        <div class="admin-card">
            <div class="section-head" style="margin-bottom:.8rem"><h2 class="mb-0">Latest enquiries</h2><a class="view-all" href="<?= url('admin/enquiries.php') ?>">All enquiries</a></div>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Date</th><th>Type</th><th>From</th><th>Status</th></tr></thead>
                    <tbody>
                    <?php foreach ($latestEnquiries as $enquiry): ?>
                        <tr>
                            <td><?= e(format_datetime($enquiry['created_at'], 'j M H:i')) ?></td>
                            <td><?= e(nice_label(str_replace('_', ' ', $enquiry['type']))) ?></td>
                            <td><a href="<?= url('admin/enquiries.php', ['id' => $enquiry['id']]) ?>"><?= e($enquiry['name']) ?></a><br><span class="help"><?= e($enquiry['subject']) ?></span></td>
                            <td><span class="status-tag <?= ['new' => 'yellow', 'in_progress' => 'navy', 'closed' => 'green'][$enquiry['status']] ?>"><?= e(str_replace('_', ' ', $enquiry['status'])) ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$latestEnquiries): ?><tr><td colspan="4" class="text-muted">No enquiries yet.</td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <div class="admin-card">
            <h2>Inventory sync</h2>
            <?php if ($lastImport): ?>
                <p class="mb-0">Last import <strong><?= e(format_datetime($lastImport['created_at'])) ?></strong>: <?= (int) $lastImport['vehicles_found'] ?> listings found, <?= (int) $lastImport['vehicles_created'] ?> created, <?= (int) $lastImport['vehicles_updated'] ?> updated, <?= (int) $lastImport['images_downloaded'] ?> photos downloaded.</p>
            <?php else: ?>
                <p class="mb-0">No imports yet.</p>
            <?php endif; ?>
            <a class="btn btn-outline btn-sm mt-1" href="<?= url('admin/tools.php') ?>"><i class="fa-solid fa-file-csv"></i> Import a spreadsheet of lots</a>
        </div>
    </div>
</div>

<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
