<?php
require_once __DIR__ . '/config.php';
close_expired_auctions();

$allEvents = auction_events_with_stats(true);
$openEvents = array_values(array_filter($allEvents, static fn($e) => (int) $e['open_lots'] > 0));
// Trucks & Trailers etc.: every open lot of that type across the open auctions, bids first.
$group = isset(CATEGORY_GROUPS[input('group')]) ? input('group') : '';
$groupCounts = [];
foreach (db()->query("SELECT v.category, COUNT(*) AS n, SUM(v.bid_count > 0) AS with_bids FROM vehicles v JOIN auction_events e ON e.id = v.auction_event_id
        WHERE v.status = 'active' AND v.auction_ends_at > NOW() AND e.is_published = 1 GROUP BY v.category") as $row) {
    foreach (CATEGORY_GROUPS as $key => [, $cats]) {
        if (in_array($row['category'], $cats, true)) {
            $groupCounts[$key]['n'] = ($groupCounts[$key]['n'] ?? 0) + (int) $row['n'];
            $groupCounts[$key]['bids'] = ($groupCounts[$key]['bids'] ?? 0) + (int) $row['with_bids'];
        }
    }
}
$noReserveCount = has_column('vehicles', 'no_reserve')
    ? (int) db()->query("SELECT COUNT(*) FROM vehicles WHERE status = 'active' AND auction_ends_at > NOW() AND no_reserve = 1")->fetchColumn() : 0;
$groupLots = $group !== '' ? fetch_vehicles("v.status = 'active' AND v.auction_ends_at > NOW() AND e.is_published = 1 AND " . category_group_sql($group),
    [], 'v.bid_count = 0, v.auction_ends_at ASC, v.lot_number ASC, v.id ASC', 300) : [];
$watched = watched_ids(user_id());
$closedEvents = array_slice(array_values(array_filter($allEvents, static fn($e) => (int) $e['open_lots'] === 0 && (int) $e['lot_count'] > 0)), 0, 6);

$page_title = 'Current auctions';
$page_description = 'Timed online auctions of cars, bakkies, trucks, trailers and plant equipment. Browse the catalogues and pre-bid before the lots start closing.';
$active_nav = 'auctions';
$show_ticker = true;
require __DIR__ . '/includes/header.php';
?>

<section class="page-banner page-banner-image" style="background-image:url('<?= asset('img/hero-trucks-dark.jpg') ?>')">
    <div class="container">
        <div class="crumbs"><a href="<?= url('index.php') ?>">Home</a><span>Auctions</span></div>
        <h1>Current auctions</h1>
        <p>Timed online auctions straight from our Randfontein warehouse. Open a catalogue, place pre-bids and follow every lot as it closes.</p>
    </div>
</section>

<section class="section">
    <div class="container">
        <?php if ($groupCounts): ?>
            <div class="chips-row auction-groups">
                <a class="cat-pill<?= $group === '' ? ' active' : '' ?>" href="<?= url('auctions.php') ?>"><i class="fa-solid fa-calendar-days"></i> All auctions</a>
                <?php foreach (CATEGORY_GROUPS as $key => [$label, , $icon]): if (empty($groupCounts[$key]['n'])) { continue; } ?>
                    <a class="cat-pill<?= $group === $key ? ' active' : '' ?>" href="<?= url('auctions.php', ['group' => $key]) ?>"><i class="fa-solid <?= e($icon) ?>"></i> <?= e($label) ?> <small><?= (int) $groupCounts[$key]['n'] ?></small></a>
                <?php endforeach; ?>
                <?php if ($noReserveCount > 0): ?>
                    <a class="cat-pill pill-noreserve-tab" href="<?= url('inventory.php', ['show' => 'no_reserve']) ?>"><i class="fa-solid fa-bolt"></i> No reserve <small><?= $noReserveCount ?></small></a>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <?php if ($group !== ''): $withBids = count(array_filter($groupLots, static fn($v) => (int) $v['bid_count'] > 0)); ?>
            <div class="results-bar">
                <div><h2><?= e(CATEGORY_GROUPS[$group][0]) ?> on auction</h2>
                    <span class="text-muted"><?= count($groupLots) ?> lot<?= count($groupLots) === 1 ? '' : 's' ?><?= $withBids ? ' · ' . $withBids . ' with bids, shown first' : '' ?></span></div>
            </div>
            <?php if ($groupLots): ?>
                <div class="vehicle-grid" data-bids-first>
                    <?php foreach ($groupLots as $v) { include __DIR__ . '/includes/vehicle-card.php'; } ?>
                </div>
            <?php else: ?>
                <div class="empty-state"><i class="fa-solid fa-layer-group"></i><h3>Nothing of this type on auction right now</h3>
                    <a class="btn btn-outline" href="<?= url('alerts.php') ?>">Tell me when one comes in</a></div>
            <?php endif; ?>
        <?php elseif ($openEvents): ?>
            <div class="event-grid">
                <?php foreach ($openEvents as $event) { include __DIR__ . '/includes/event-card.php'; } ?>
            </div>
        <?php else: ?>
            <div class="empty-state">
                <i class="fa-solid fa-calendar-days"></i>
                <h2>No auctions are open right now</h2>
                <p class="text-muted">New stock arrives regularly. Register to bid and we'll have your bidder number ready for the next auction.</p>
                <div class="row" style="justify-content:center">
                    <a class="btn btn-brand" href="<?= url('register.php') ?>">Register to bid</a>
                    <a class="btn btn-outline" href="<?= url('contact.php') ?>">Contact sales</a>
                </div>
            </div>
        <?php endif; ?>
    </div>
</section>

<section class="section" id="guide">
    <div class="container">
        <div class="section-head">
            <div><h2>From registration to winning bid</h2><p>Every step, in order — and the law that sits behind it.</p></div>
            <a class="view-all" href="<?= url('how-it-works.php') ?>">Full auction guide &amp; FAQ</a>
        </div>
        <div class="content-grid" style="align-items:start">
            <div>
                <?= bidder_guide_html() ?>
                <?php if (!current_user()): ?><a class="btn btn-brand mt-2" href="<?= url('register.php') ?>"><i class="fa-solid fa-user-plus"></i> Register to bid</a><?php endif; ?>
            </div>
            <aside class="panel">
                <div class="panel-head"><i class="fa-solid fa-scale-balanced"></i> The law behind bidding, in short</div>
                <div class="panel-body">
                    <ul class="vin-acts bid-acts">
                        <?php foreach (bidding_acts() as [$act, $meaning]): ?>
                            <li><strong><?= e($act) ?></strong> — <?= e($meaning) ?></li>
                        <?php endforeach; ?>
                    </ul>
                    <p class="help mb-0">A plain-language summary for your information — not legal advice. Our full <a href="<?= url('terms.php') ?>">terms and conditions</a> apply to every auction.</p>
                </div>
            </aside>
        </div>
    </div>
</section>

<section class="section section-alt">
    <div class="container">
        <div class="section-head">
            <div><h2>How our timed auctions work</h2><p>Simple rules, applied to every lot.</p></div>
            <a class="view-all" href="<?= url('how-it-works.php') ?>">Full auction guide</a>
        </div>
        <div class="info-cards">
            <div class="info-card"><i class="fa-solid fa-hourglass-half"></i><div><h3>Staggered closing</h3><p>Lots close two minutes apart, so you can move on to the next unit if you're outbid.</p></div></div>
            <div class="info-card"><i class="fa-solid fa-shield-halved"></i><div><h3>No sniping</h3><p>A bid in a lot's final two minutes extends that lot by two minutes.</p></div></div>
            <div class="info-card"><i class="fa-solid fa-scale-balanced"></i><div><h3>Reserve prices</h3><p>The bar turns green once the reserve is met. Lots below reserve are subject to approval.</p></div></div>
            <div class="info-card"><i class="fa-solid fa-bolt"></i><div><h3>Pre-Auction</h3><p>A lot that has taken no bids can be bought outright at its opening bid, if you'd rather not wait for the hammer.</p></div></div>
        </div>
    </div>
</section>

<?php if ($closedEvents): ?>
<section class="section">
    <div class="container">
        <div class="section-head"><div><h2>Recently closed</h2><p>Results from our previous auctions.</p></div><a class="view-all" href="<?= url('inventory.php', ['show' => 'closed']) ?>">Closed lots</a></div>
        <div class="event-grid">
            <?php foreach ($closedEvents as $event) { include __DIR__ . '/includes/event-card.php'; } ?>
        </div>
    </div>
</section>
<?php endif; ?>

<?php require __DIR__ . '/includes/footer.php'; ?>
