<?php
/**
 * Admin → Marketing & website → Traffic. Who visits the site, which pages and vehicles they
 * look at, where they come from and on what device. From the site's own count (includes/traffic.php),
 * so it works without Google Analytics, and keeps no names or IP addresses.
 */
require_once dirname(__DIR__) . '/config.php';
require_once APP_ROOT . '/includes/traffic.php';
require_admin();

$pdo = db();
$days = (int) input('days', '30');
$days = in_array($days, [1, 7, 30, 90, 365], true) ? $days : 30;
$ready = has_tables('page_views');
$since = "viewed_on >= CURDATE() - INTERVAL " . ($days - 1) . " DAY";

$q = static function (string $sql) use ($pdo, $ready): array {
    return $ready ? $pdo->query($sql)->fetchAll() : [];
};
$totals = $ready ? $pdo->query("SELECT COUNT(*) views, COUNT(DISTINCT viewed_on, visitor) visitors FROM page_views WHERE {$since}")->fetch() : ['views' => 0, 'visitors' => 0];
$prev = $ready ? $pdo->query("SELECT COUNT(DISTINCT viewed_on, visitor) FROM page_views WHERE viewed_on >= CURDATE() - INTERVAL " . (2 * $days - 1) . " DAY AND viewed_on < CURDATE() - INTERVAL " . ($days - 1) . " DAY")->fetchColumn() : 0;
$today = $ready ? (int) $pdo->query("SELECT COUNT(DISTINCT visitor) FROM page_views WHERE viewed_on = CURDATE()")->fetchColumn() : 0;
$daily = $q("SELECT viewed_on d, COUNT(DISTINCT visitor) v, COUNT(*) p FROM page_views WHERE {$since} GROUP BY viewed_on ORDER BY viewed_on");
$pages = $q("SELECT path, COUNT(*) n, COUNT(DISTINCT viewed_on, visitor) u FROM page_views WHERE {$since} AND vehicle_id IS NULL GROUP BY path ORDER BY n DESC LIMIT 15");
$lots = $q("SELECT pv.vehicle_id, COUNT(*) n, COUNT(DISTINCT pv.viewed_on, pv.visitor) u FROM page_views pv WHERE {$since} AND pv.vehicle_id IS NOT NULL GROUP BY pv.vehicle_id ORDER BY n DESC LIMIT 12");
$sources = $q("SELECT source, COUNT(DISTINCT viewed_on, visitor) u FROM page_views WHERE {$since} AND source <> 'internal' GROUP BY source ORDER BY u DESC");
$referrers = $q("SELECT ref_host, COUNT(*) n FROM page_views WHERE {$since} AND ref_host IS NOT NULL AND ref_host <> '' GROUP BY ref_host ORDER BY n DESC LIMIT 10");
$devices = $q("SELECT device, COUNT(DISTINCT viewed_on, visitor) u FROM page_views WHERE {$since} GROUP BY device ORDER BY u DESC");
$hours = $q("SELECT HOUR(viewed_at) h, COUNT(*) n FROM page_views WHERE {$since} GROUP BY HOUR(viewed_at)");
$lotInfo = [];
foreach ($lots as $row) {
    $lotInfo[(int) $row['vehicle_id']] = find_vehicle(null, (int) $row['vehicle_id']);
}
$maxDay = max([1, ...array_map(static fn($r) => (int) $r['v'], $daily)]);
$sourceTotal = max(1, array_sum(array_map(static fn($r) => (int) $r['u'], $sources)));
$deviceTotal = max(1, array_sum(array_map(static fn($r) => (int) $r['u'], $devices)));
$hourly = array_fill(0, 24, 0);
foreach ($hours as $h) {
    $hourly[(int) $h['h']] = (int) $h['n'];
}
$maxHour = max(1, ...$hourly);
$change = $prev > 0 ? round(((int) $totals['visitors'] - (int) $prev) / (int) $prev * 100) : null;
$pageLabel = static fn(string $path): string => match (true) {
    $path === '/' => 'Home',
    default => ucfirst(str_replace(['.php', '-', '_', '/'], ['', ' ', ' ', ' › '], ltrim($path, '/'))),
};

$admin_title = 'Traffic';
$admin_nav = 'traffic';
require APP_ROOT . '/includes/admin-header.php';
?>
<div class="row mb-1" style="gap:.4rem">
    <?php foreach ([1 => 'Today', 7 => '7 days', 30 => '30 days', 90 => '90 days', 365 => '12 months'] as $d => $name): ?>
        <a class="btn btn-sm <?= $d === $days ? 'btn-brand' : 'btn-outline' ?>" href="<?= url('admin/traffic.php', ['days' => $d]) ?>"><?= e($name) ?></a>
    <?php endforeach; ?>
</div>

<?php if (!$ready): ?>
    <div class="admin-card"><p>The traffic count is not switched on yet. Open <a href="<?= url('admin/system.php') ?>">System check</a> and press <strong>Run database update</strong>.</p></div>
<?php else: ?>
<div class="tr-tiles">
    <div><span>Visitors</span><b><?= number_format((int) $totals['visitors']) ?></b><small><?= $change === null ? 'first period' : ($change >= 0 ? '▲ ' : '▼ ') . abs($change) . '% on the period before' ?></small></div>
    <div><span>Page views</span><b><?= number_format((int) $totals['views']) ?></b><small><?= (int) $totals['visitors'] ? number_format((int) $totals['views'] / (int) $totals['visitors'], 1) : '0' ?> pages per visitor</small></div>
    <div><span>Visitors today</span><b><?= number_format($today) ?></b><small>since midnight</small></div>
    <div><span>Top source</span><b style="font-size:1.4rem"><?= e(ucfirst((string) ($sources[0]['source'] ?? '—'))) ?></b><small><?= $sources ? round((int) $sources[0]['u'] / $sourceTotal * 100) . '% of visitors' : 'no visits yet' ?></small></div>
</div>

<div class="admin-card">
    <h2>Visitors per day</h2>
    <?php if (!$daily): ?><p class="help">No visits counted in this period yet. Visits are counted from the moment this was switched on.</p><?php else: ?>
    <div class="tr-bars">
        <?php foreach ($daily as $row): ?>
            <div title="<?= e(date('D j M', strtotime($row['d']))) ?>: <?= (int) $row['v'] ?> visitors, <?= (int) $row['p'] ?> page views"><i style="height:<?= max(3, round((int) $row['v'] / $maxDay * 100)) ?>%"></i><small><?= e(date($days > 31 ? 'j/n' : 'j', strtotime($row['d']))) ?></small></div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
</div>

<div class="tr-grid">
    <div class="admin-card">
        <h2>Where visitors come from</h2>
        <?php foreach ($sources as $row): $pct = round((int) $row['u'] / $sourceTotal * 100); ?>
            <div class="tr-meter"><span><?= e(ucfirst((string) $row['source'])) ?></span><i><b style="width:<?= $pct ?>%"></b></i><em><?= number_format((int) $row['u']) ?> · <?= $pct ?>%</em></div>
        <?php endforeach; ?>
        <?php if (!$sources): ?><p class="help">Nothing yet.</p><?php endif; ?>
        <?php if ($referrers): ?>
            <h3 class="mt-2">Websites that sent visitors</h3>
            <table class="table"><?php foreach ($referrers as $row): ?><tr><td><?= e((string) $row['ref_host']) ?></td><td class="right"><?= number_format((int) $row['n']) ?></td></tr><?php endforeach; ?></table>
        <?php endif; ?>
    </div>
    <div class="admin-card">
        <h2>Devices</h2>
        <?php foreach ($devices as $row): $pct = round((int) $row['u'] / $deviceTotal * 100); ?>
            <div class="tr-meter"><span><i class="fa-solid <?= ['phone' => 'fa-mobile-screen', 'tablet' => 'fa-tablet-screen-button'][$row['device']] ?? 'fa-desktop' ?>"></i> <?= e(ucfirst((string) $row['device'])) ?></span><i><b style="width:<?= $pct ?>%"></b></i><em><?= $pct ?>%</em></div>
        <?php endforeach; ?>
        <h3 class="mt-2">Busiest hours</h3>
        <div class="tr-hours"><?php foreach ($hourly as $h => $n): ?><div title="<?= sprintf('%02d:00', $h) ?> — <?= $n ?> page views"><i style="height:<?= max(2, round($n / $maxHour * 100)) ?>%"></i><?php if ($h % 6 === 0): ?><small><?= sprintf('%02d', $h) ?>h</small><?php endif; ?></div><?php endforeach; ?></div>
    </div>
</div>

<div class="tr-grid">
    <div class="admin-card">
        <h2>Most viewed pages</h2>
        <table class="table"><thead><tr><th>Page</th><th class="right">Views</th><th class="right">Visitors</th></tr></thead>
            <?php foreach ($pages as $row): ?><tr><td><a href="<?= e(url(ltrim((string) $row['path'], '/'))) ?>" target="_blank"><?= e($pageLabel((string) $row['path'])) ?></a></td><td class="right"><?= number_format((int) $row['n']) ?></td><td class="right"><?= number_format((int) $row['u']) ?></td></tr><?php endforeach; ?>
        </table>
    </div>
    <div class="admin-card">
        <h2>Most viewed vehicles</h2>
        <?php foreach ($lots as $row): $lot = $lotInfo[(int) $row['vehicle_id']] ?? null; if (!$lot) { continue; } ?>
            <a class="tr-lot" href="<?= url('admin/vehicle-edit.php', ['id' => $lot['id']]) ?>">
                <img src="<?= e(media($lot['cover'])) ?>" alt="" loading="lazy">
                <span><strong><?= e(vehicle_title($lot)) ?></strong><small><?= number_format((int) $row['n']) ?> views · <?= number_format((int) $row['u']) ?> visitors · <?= e(state_badge($lot)[0] ?? '') ?></small></span>
            </a>
        <?php endforeach; ?>
        <?php if (!$lots): ?><p class="help">No vehicle pages viewed in this period yet.</p><?php endif; ?>
    </div>
</div>
<p class="help">Counted by the website itself: bots, admins and admin pages are left out, and no names or IP addresses are stored. A person counts once a day.</p>
<?php endif; ?>
<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
