<?php
/** Admin → search (the box at the top of every admin page). See admin_search() in includes/admin-tools.php. */
require_once dirname(__DIR__) . '/config.php';
require_admin();

$q = trim((string) input('q'));
$hits = admin_search($q);
$total = array_sum(array_map('count', $hits));
// One client and nothing else to choose from: go straight to their file.
if (count($hits['Clients']) === 1 && !$hits['Vehicles']) {
    redirect($hits['Clients'][0][2]);
}
$admin_title = $q !== '' ? 'Search: ' . $q : 'Search';
$admin_nav = 'search';
require APP_ROOT . '/includes/admin-header.php';
?>
<?php if (mb_strlen($q) < 2): ?>
    <div class="admin-card"><p class="mb-0">Type at least two letters or numbers in the box above.</p></div>
<?php elseif ($total === 0): ?>
    <div class="admin-card"><p class="mb-0">Nothing found for “<?= e($q) ?>”. Try the cellphone number, the email address, or part of the name.</p></div>
<?php else: ?>
    <?php foreach ($hits as $group => $rows): if (!$rows) continue; ?>
        <section class="admin-card search-group">
            <h2><?= e($group) ?> (<?= count($rows) ?>)</h2>
            <?php foreach ($rows as [$label, $detail, $link]): ?>
                <a class="search-hit" href="<?= e($link) ?>"><strong><?= e($label) ?></strong><span><?= e($detail) ?></span></a>
            <?php endforeach; ?>
        </section>
    <?php endforeach; ?>
<?php endif; ?>
<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
