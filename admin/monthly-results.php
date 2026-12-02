<?php
/**
 * Admin → Marketing & website → Monthly results: a ready-made post about last month's sales,
 * built from the sold lots, for the WhatsApp Channel, Facebook, Instagram and the newsletter.
 * Real figures from the site only; prices appear only when the office ticks "show prices".
 */
require_once dirname(__DIR__) . '/config.php';
require_admin();

// Which month: ?m=2026-10, default the month that just ended.
$m = preg_match('/^\d{4}-\d{2}$/', input('m')) ? input('m') : date('Y-m', strtotime('first day of last month'));
$from = $m . '-01 00:00:00';
$to = date('Y-m-d 00:00:00', strtotime($from . ' +1 month'));
$monthName = date('F Y', strtotime($from));
$prices = input('prices') === '1';

$sold = fetch_vehicles("v.status = 'sold' AND COALESCE(v.sold_at, v.auction_ends_at) >= ? AND COALESCE(v.sold_at, v.auction_ends_at) < ?",
    [$from, $to], 'v.sold_price DESC', 1000);
$count = count($sold);
$byVia = array_fill_keys(array_keys(SOLD_VIA), 0);
$byType = [];
$makes = [];
$value = 0.0;
foreach ($sold as $v) {
    $byVia[sold_via($v)['key']]++;
    $type = CATEGORIES[$v['category']] ?? 'Other';
    $byType[$type] = ($byType[$type] ?? 0) + 1;
    $make = make_label((string) $v['make']);
    if ($make !== '') {
        $makes[$make] = ($makes[$make] ?? 0) + 1;
    }
    $value += (float) $v['sold_price'];
}
arsort($byType);
arsort($makes);
$link = absolute_url('register.php') . '?utm_source=whatsapp&utm_medium=social&utm_campaign=monthly_results';

// The post (WhatsApp Channel, status, Facebook, Instagram caption).
$lines = ['🔨 ' . $monthName . ' at ' . SITE_NAME . ': ' . $count . ' vehicle' . ($count === 1 ? '' : 's') . ' sold' . ($prices && $value > 0 ? ' (' . format_rand($value) . ' in sales)' : '') . '. Thank you to every buyer! 🙌'];
if ($count > 0) {
    $lines[] = '';
    foreach (array_slice($byType, 0, 5, true) as $type => $n) {
        $lines[] = '✅ ' . $n . ' × ' . $type;
    }
    $how = [];
    foreach ($byVia as $key => $n) {
        if ($n > 0) {
            $how[] = $n . ' ' . strtolower(str_replace('Sold ', '', SOLD_VIA[$key][0]));
        }
    }
    $lines[] = '';
    $lines[] = '📊 How they sold: ' . implode(' · ', $how) . '.';
    $topMakes = array_slice(array_filter($makes, static fn($n) => $n >= 2), 0, 3, true);   // a make sold once is not "popular"
    if ($topMakes) {
        $lines[] = '🏆 Most popular: ' . implode(', ', array_map(static fn($mk, $n) => $mk . ' (' . $n . ')', array_keys($topMakes), $topMakes)) . '.';
    }
    $lines[] = '';
    $lines[] = '⭐ Top sales this month:';
    foreach (array_slice($sold, 0, 3) as $v) {
        $lines[] = '• ' . weekly_results_name($v, 60) . ($prices && (float) $v['sold_price'] > 0 ? ' — ' . format_rand((float) $v['sold_price']) : '');
    }
}
$lines[] = '';
$lines[] = 'Liquidated and bank-repossessed vehicles, every week. Register free and bid from your phone 👇';
$lines[] = $link;
$post = implode("\n", $lines);

// A short paragraph for the newsletter.
$news = $count > 0
    ? 'In ' . $monthName . ', ' . $count . ' vehicle' . ($count === 1 ? '' : 's') . ' found new owners through ' . SITE_NAME
      . ($byType ? ', most of them ' . strtolower((string) array_key_first($byType)) : '') . '. '
      . ($makes && reset($makes) >= 2 ? array_key_first($makes) . ' was the most popular make. ' : '')
      . 'New stock from liquidations and bank repossessions comes in every week — register free so you are ready to bid when the right one comes up.'
    : 'No sales were recorded for ' . $monthName . ' yet.';

$admin_title = 'Monthly results';
$admin_nav = 'monthly';
require APP_ROOT . '/includes/admin-header.php';
?>
<div class="admin-card">
    <form method="get" class="row" style="gap:.6rem;align-items:center;flex-wrap:wrap">
        <label><strong>Month</strong> <input class="input" type="month" name="m" value="<?= e($m) ?>" max="<?= date('Y-m') ?>" style="max-width:11rem;display:inline-block"></label>
        <label style="display:flex;gap:.3rem;align-items:center"><input type="checkbox" name="prices" value="1"<?= $prices ? ' checked' : '' ?>> Show prices</label>
        <button class="btn btn-brand btn-sm" type="submit">Update</button>
    </form>
    <p class="help mt-1 mb-0">Built from the lots marked sold in that month — only real figures. Prices stay out unless you tick "Show prices".
        <?= $count ?> sold in <?= e($monthName) ?>.</p>
</div>

<div class="admin-card">
    <h2><i class="fa-brands fa-whatsapp"></i> Post for the WhatsApp Channel, status, Facebook and Instagram</h2>
    <textarea class="textarea" id="mr-post" rows="<?= min(22, count($lines) + 1) ?>" readonly><?= e($post) ?></textarea>
    <div class="row mt-1" style="gap:.5rem;flex-wrap:wrap">
        <button class="btn btn-brand btn-sm" type="button" data-copy-from="mr-post"><i class="fa-regular fa-copy"></i> Copy</button>
        <a class="btn btn-whatsapp btn-sm" target="_blank" rel="noopener" href="https://wa.me/?text=<?= rawurlencode($post) ?>"><i class="fa-brands fa-whatsapp"></i> Send on WhatsApp</a>
        <a class="btn btn-outline btn-sm" href="<?= url('results-card.php') ?>?download=1"><i class="fa-solid fa-image"></i> This week's results picture</a>
    </div>
</div>

<div class="admin-card">
    <h2><i class="fa-solid fa-paper-plane"></i> Paragraph for the newsletter</h2>
    <textarea class="textarea" id="mr-news" rows="4" readonly><?= e($news) ?></textarea>
    <div class="row mt-1" style="gap:.5rem;flex-wrap:wrap">
        <button class="btn btn-brand btn-sm" type="button" data-copy-from="mr-news"><i class="fa-regular fa-copy"></i> Copy</button>
        <a class="btn btn-outline btn-sm" href="<?= url('admin/newsletter.php') ?>">Open the newsletter</a>
    </div>
</div>
<script>
document.querySelectorAll('[data-copy-from]').forEach(function (b) {
    b.addEventListener('click', function () {
        var t = document.getElementById(b.dataset.copyFrom);
        t.select();
        (navigator.clipboard ? navigator.clipboard.writeText(t.value) : Promise.reject()).catch(function () { document.execCommand('copy'); });
        b.innerHTML = '<i class="fa-solid fa-check"></i> Copied';
    });
});
</script>
<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
