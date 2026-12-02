<?php
/**
 * Admin → Settings & reports → Old site data. Brings the old Momentum site's lots, photos,
 * users, bids, testimonials, guides and open requests across, from the old database, with a
 * button (shared hosting has no Terminal). The old database is only read. Safe to run again.
 */
require_once dirname(__DIR__) . '/config.php';
require_once APP_ROOT . '/includes/momentum-import.php';
$me = require_admin();

$defaultOld = setting('old_site_db', 'momentumauctions_database');
$lines = [];
$error = '';
$nextThursday = date('Y-m-d', strtotime('next thursday', strtotime('+3 days'))) . ' 10:00';

if (is_post()) {
    require_csrf();
    $oldDb = trim(input('old_db'));
    $oldUser = trim(input('old_user')) ?: DB_USER;
    $oldPass = input('old_pass') !== '' ? input('old_pass') : DB_PASS;
    $relist = input('relist') === '1' ? trim(input('relist_at')) : '';
    if (!preg_match('/^[A-Za-z0-9_]+$/', $oldDb)) {
        $error = 'Give the old database name, e.g. momentumauctions_database.';
    } elseif ($oldDb === DB_NAME) {
        $error = 'That is this site\'s own database. Give the OLD site\'s database.';
    } elseif ($relist !== '' && strtotime($relist) === false) {
        $error = 'The closing date and time could not be read. Use e.g. ' . $nextThursday . '.';
    } else {
        @set_time_limit(300);
        try {
            $old = new PDO(sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', DB_HOST, DB_PORT, $oldDb), $oldUser, $oldPass,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
            momentum_import($old, ['relist_at' => $relist, 'pretend' => input('pretend') === '1'],
                static function (string $line) use (&$lines): void { $lines[] = $line; });
            set_setting('old_site_db', $oldDb);
        } catch (PDOException $e) {
            $error = match (true) {
                str_contains($e->getMessage(), '[1044]'), str_contains($e->getMessage(), '[1045]') =>
                    'This site\'s database user may not open "' . $oldDb . '". In cPanel → MySQL® Databases → Add User To Database, add '
                    . DB_USER . ' to ' . $oldDb . ' (ALL PRIVILEGES), then press the button again. Or fill in the old database\'s own user and password below.',
                str_contains($e->getMessage(), '[1049]') => 'There is no database called "' . $oldDb . '". Check the name in cPanel → MySQL® Databases.',
                default => 'The import stopped: ' . $e->getMessage(),
            };
        }
    }
}

$admin_title = 'Old site data';
$admin_nav = 'oldsite';
require APP_ROOT . '/includes/admin-header.php';
?>
<div class="admin-card">
    <h2>Bring the old site's data across</h2>
    <p>Copies the lots and their photos, users (their passwords keep working), bids, testimonials, guides and open
       requests from the old Momentum database. The old database is only read, never changed. Running it again is
       safe: rows already here are updated, not doubled.</p>

    <?php if ($error !== ''): ?><div class="flash flash-error mb-1"><?= e($error) ?></div><?php endif; ?>
    <?php if ($lines): ?>
        <div class="callout callout-ok"><h3><i class="fa-solid fa-circle-check"></i> Done</h3>
            <ul class="mb-0"><?php foreach ($lines as $line): ?><li><?= e($line) ?></li><?php endforeach; ?></ul></div>
        <p><a class="btn btn-outline" href="<?= url('admin/vehicles.php') ?>">See the vehicles</a>
           <a class="btn btn-outline" href="<?= url('index.php') ?>" target="_blank">Open the website</a></p>
    <?php endif; ?>

    <form method="post" class="form-grid">
        <?= csrf_field() ?>
        <div class="field field-full"><label for="old_db">Old database name</label>
            <input class="input" id="old_db" name="old_db" value="<?= e(input('old_db', $defaultOld)) ?>" required>
            <span class="help">cPanel → MySQL® Databases shows it. The old Momentum site used <code>momentumauctions_database</code>.</span></div>
        <div class="field"><label for="old_user">Old database user <span class="help">(optional)</span></label>
            <input class="input" id="old_user" name="old_user" value="<?= e(input('old_user')) ?>" placeholder="<?= e(DB_USER) ?>" autocomplete="off"></div>
        <div class="field"><label for="old_pass">Its password <span class="help">(optional)</span></label>
            <input class="input" id="old_pass" name="old_pass" type="password" autocomplete="new-password"></div>
        <p class="help field-full mb-0">Leave the user and password blank to use this site's own database user. That works once it has been added to the old database in cPanel.</p>
        <div class="field field-full">
            <label class="check"><input type="checkbox" name="relist" value="1" checked> <span>Put the unsold lots into a new weekly auction, first lot closing at:</span></label>
            <input class="input" name="relist_at" value="<?= e(input('relist_at', $nextThursday)) ?>" style="max-width:220px">
            <span class="help">Lots close two minutes apart. Untick to keep their old closing times.</span></div>
        <div class="field field-full row">
            <button class="btn btn-brand btn-lg" type="submit" data-confirm="Bring the old site's data across now?"><i class="fa-solid fa-database"></i> Bring the data across</button>
            <button class="btn btn-outline" type="submit" name="pretend" value="1">Only count what is there</button>
        </div>
    </form>
</div>

<div class="admin-card">
    <h2>Database updates</h2>
    <p>After each deploy, press <strong>Run database update</strong> on <a href="<?= url('admin/system.php') ?>">System check</a>.
       It adds anything new to the database and is safe to press twice.</p>
</div>
<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
