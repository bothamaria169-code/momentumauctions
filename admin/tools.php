<?php
/**
 * Admin → Settings & reports → Bulk tools. The once-in-a-while jobs, kept off the menu so the
 * everyday pages stand out: importing a spreadsheet or the old site, and closing out a category.
 */
require_once dirname(__DIR__) . '/config.php';
require_admin();

$tools = [
    ['admin/old-site.php', 'fa-clock-rotate-left', 'Old site data', 'Bring the old Momentum site lots, photos and users across.'],
    ['admin/auction-hub.php', 'fa-truck-arrow-right', 'Auction Hub stock', 'Bring across the Auction Hub lots Momentum does not have, with their photos.'],
    ['admin/import-csv.php', 'fa-file-csv', 'Spreadsheet import', 'Upload a CSV of lots, see exactly what it would do, then import.'],
    ['admin/close-out.php', 'fa-box-archive', 'Close out stock', 'Mark a whole category sold in one go before new stock comes in.'],
    ['admin/clear-stock.php', 'fa-broom', 'Clear the stock', 'Delete every vehicle and keep one as an example, before adding new stock fresh.'],
    ['admin/email-templates.php', 'fa-envelopes-bulk', 'Email templates', 'See every message the website sends, with sample details.'],
    ['admin/news.php', 'fa-newspaper', 'Auto news', 'Switch the motoring news section on or off.'],
];
$admin_title = 'Bulk tools';
$admin_nav = 'tools';
require APP_ROOT . '/includes/admin-header.php';
?>
<div class="tool-grid">
    <?php foreach ($tools as [$path, $icon, $label, $what]): ?>
        <a href="<?= url($path) ?>"><i class="fa-solid <?= $icon ?>"></i><strong><?= e($label) ?></strong><span><?= e($what) ?></span></a>
    <?php endforeach; ?>
</div>
<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
