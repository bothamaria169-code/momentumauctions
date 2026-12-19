<?php
/**
 * Admin → Bulk tools → Auction Hub stock. Brings the lots Momentum does not have across from
 * Auction Hub Group, with their photos, from the browser (shared hosting has no Terminal).
 * Auction Hub's database is only read. Safe to press twice.
 */
require_once dirname(__DIR__) . '/config.php';
require_once APP_ROOT . '/includes/auctionhub-import.php';
require_admin();

$defaultDb = setting('auctionhub_db', 'auctionhubgroupc_db');
$defaultOld = setting('old_site_db', 'momentumauctions_database');
$lines = [];
$error = '';
$done = null;

if (is_post() && input('from_file') === '1') {
    // A one-off pull from an export file: lots Auction Hub has since deleted, so no live database
    // holds them. The file is read here and thrown away; nothing keeps it or runs it again.
    require_csrf();
    $file = $_FILES['ahg_file'] ?? null;
    $data = null;
    if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $error = ($file['error'] ?? 0) === UPLOAD_ERR_INI_SIZE || ($file['error'] ?? 0) === UPLOAD_ERR_FORM_SIZE
            ? 'That file is bigger than this server takes (' . ini_get('upload_max_filesize') . ').'
            : 'Choose the export file (.json) first.';
    } else {
        $data = json_decode((string) file_get_contents($file['tmp_name']), true);
        if (!is_array($data)) {
            $error = 'That file is not an Auction Hub export (.json).';
        }
    }
    if ($error === '' && is_array($data)) {
        @set_time_limit(600);
        try {
            $done = auctionhub_import($data, [
                'pretend'  => input('pretend') === '1',
                'status'   => input('new_status'),
                'old'      => null,
                'location' => trim(input('location')) ?: 'Randfontein, Gauteng',
            ], static function (string $line) use (&$lines): void { $lines[] = $line; });
        } catch (RuntimeException | PDOException $e) {
            $error = $e->getMessage();
        }
    }
} elseif (is_post()) {
    require_csrf();
    $name = static fn(string $key, string $fallback = ''): string => trim(input($key)) !== '' ? trim(input($key)) : $fallback;
    $ahgDb = $name('ahg_db');
    $oldDb = input('pair') === '1' ? $name('old_db') : '';
    $user = $name('ahg_user', DB_USER);
    $pass = input('ahg_pass') !== '' ? input('ahg_pass') : DB_PASS;
    $open = static fn(string $db): PDO => new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', DB_HOST, DB_PORT, $db), $user, $pass,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );

    if (!preg_match('/^[A-Za-z0-9_]+$/', $ahgDb)) {
        $error = 'Give the Auction Hub database name, e.g. ' . e($defaultDb) . '.';
    } elseif ($ahgDb === DB_NAME) {
        $error = 'That is this site\'s own database. Give Auction Hub\'s.';
    } elseif ($oldDb !== '' && !preg_match('/^[A-Za-z0-9_]+$/', $oldDb)) {
        $error = 'Give the old Momentum database name, or untick the box above it.';
    } else {
        @set_time_limit(600);
        try {
            $done = auctionhub_import($open($ahgDb), [
                'pretend'  => input('pretend') === '1',
                'status'   => input('new_status'),
                'old'      => $oldDb !== '' ? $open($oldDb) : null,
                'location' => trim(input('location')) ?: 'Randfontein, Gauteng',
            ], static function (string $line) use (&$lines): void { $lines[] = $line; });
            if (input('pretend') !== '1') {
                set_setting('auctionhub_db', $ahgDb);
            }
        } catch (PDOException $e) {
            $error = match (true) {
                str_contains($e->getMessage(), '[1044]'), str_contains($e->getMessage(), '[1045]') =>
                    'This site\'s database user may not open "' . $ahgDb . '". In cPanel → MySQL® Databases → Add User To Database, '
                    . 'add ' . DB_USER . ' to it with ALL PRIVILEGES, then press the button again. If Auction Hub is on a different '
                    . 'cPanel account, fill in its own database user and password below instead.',
                str_contains($e->getMessage(), '[1049]') =>
                    'There is no database called "' . $ahgDb . '" on this server. Check the name in cPanel → MySQL® Databases.',
                default => 'It stopped: ' . $e->getMessage(),
            };
        } catch (RuntimeException $e) {
            $error = $e->getMessage();
        }
    }
}

$admin_title = 'Auction Hub stock';
$admin_nav = 'tools';
require APP_ROOT . '/includes/admin-header.php';
?>
<div class="admin-card">
    <h2>Bring Auction Hub's stock across</h2>
    <p>Copies the lots Momentum does not already have from Auction Hub Group, with their photos.
       Auction Hub's database is only read, never changed, and pressing this twice is safe: a lot
       brought over before is refreshed, not doubled.</p>
    <p class="help">Neither site records a VIN, so a lot already here is recognised by pairing it with the
       old Momentum site's listing of the same name. Auction Hub really does hold several separate cars of the
       same model, and those all come across — they are not duplicates. Check
       <a href="<?= e(url('admin/duplicates.php')) ?>">Duplicates</a> afterwards if you want to be sure.</p>

    <?php if ($error !== ''): ?><div class="flash flash-error mb-1"><?= e($error) ?></div><?php endif; ?>
    <?php if ($lines): ?>
        <div class="callout callout-ok">
            <h3><i class="fa-solid fa-circle-check"></i> <?= input('pretend') === '1' ? 'What it would do' : 'Done' ?></h3>
            <ul class="mb-0"><?php foreach ($lines as $line): ?><li><?= e($line) ?></li><?php endforeach; ?></ul>
        </div>
        <?php if (input('pretend') !== '1' && ($done['added'] ?? 0) > 0): ?>
            <p><a class="btn btn-brand" href="<?= url('admin/vehicles.php', ['status' => 'any', 'q' => '']) ?>">See them in Vehicles &amp; lots</a>
               <a class="btn btn-outline" href="<?= url('admin/vehicles.php', ['view' => 'upcoming']) ?>">Just the upcoming ones</a></p>
        <?php endif; ?>
    <?php endif; ?>

    <form method="post" class="form-grid">
        <?= csrf_field() ?>
        <div class="field field-full"><label for="ahg_db">Auction Hub database name</label>
            <input class="input" id="ahg_db" name="ahg_db" value="<?= e(input('ahg_db', $defaultDb)) ?>" required>
            <span class="help">cPanel → MySQL® Databases shows it. On this computer it is <code>parkvillageauctions_db</code>;
                on the server it is <code>auctionhubgroupc_db</code>.</span></div>
        <div class="field"><label for="ahg_user">Its database user <span class="help">(optional)</span></label>
            <input class="input" id="ahg_user" name="ahg_user" value="<?= e(input('ahg_user')) ?>" placeholder="<?= e(DB_USER) ?>" autocomplete="off"></div>
        <div class="field"><label for="ahg_pass">Its password <span class="help">(optional)</span></label>
            <input class="input" id="ahg_pass" name="ahg_pass" type="password" autocomplete="new-password"></div>
        <p class="help field-full mb-0">Leave both blank to use this site's own database user. That works once it has been
            added to the Auction Hub database in cPanel, which only works if both sites are on the same cPanel account.</p>

        <div class="field field-full">
            <label class="check"><input type="checkbox" name="pair" value="1"<?= input('pair', '1') === '1' ? ' checked' : '' ?>>
                <span>Leave out the lots Momentum already has, matched through the old Momentum database:</span></label>
            <input class="input" name="old_db" value="<?= e(input('old_db', $defaultOld)) ?>" style="max-width:320px">
            <span class="help">On this computer that is <code>momentum_auction</code>. Untick only if that database is gone —
                the names are then rebuilt instead, and a handful can come in twice.</span></div>

        <div class="field"><label for="new_status">Bring them in as</label>
            <select class="select" id="new_status" name="new_status">
                <option value="coming_soon"<?= input('new_status') === 'coming_soon' ? ' selected' : '' ?>>Upcoming — not on auction yet (recommended)</option>
                <option value="draft"<?= input('new_status') === 'draft' ? ' selected' : '' ?>>Draft — hidden until you approve them</option>
                <option value="active"<?= input('new_status') === 'active' ? ' selected' : '' ?>>Live, keeping Auction Hub's closing times</option>
            </select>
            <span class="help">Upcoming is the safe one: nothing goes on the website until you open the auction.</span></div>
        <div class="field"><label for="location">Where they stand <span class="help">(when Auction Hub has no branch)</span></label>
            <input class="input" id="location" name="location" value="<?= e(input('location', 'Randfontein, Gauteng')) ?>"></div>

        <div class="field field-full row">
            <button class="btn btn-outline btn-lg" type="submit" name="pretend" value="1"><i class="fa-solid fa-eye"></i> Show me what it would do</button>
            <button class="btn btn-brand btn-lg" type="submit" data-confirm="Bring the Auction Hub lots Momentum does not have across now?"><i class="fa-solid fa-download"></i> Bring the stock across</button>
        </div>
    </form>
</div>

<div class="admin-card">
    <h2>Or from an export file (one-off)</h2>
    <p>For lots Auction Hub has since deleted, which no live database holds any more: an export (.json) made from an
       older copy. Only the lots in the file are touched, the file is not kept, and nothing runs it again.</p>
    <form method="post" enctype="multipart/form-data" class="form-grid">
        <?= csrf_field() ?>
        <input type="hidden" name="from_file" value="1">
        <div class="field field-full"><label for="ahg_file">Export file</label>
            <input class="input" id="ahg_file" name="ahg_file" type="file" accept=".json,application/json" required>
            <span class="help">Largest file this server takes: <?= e(ini_get('upload_max_filesize')) ?>.</span></div>
        <div class="field"><label for="file_status">Bring them in as</label>
            <select class="select" id="file_status" name="new_status">
                <option value="coming_soon">Upcoming — not on auction yet (recommended)</option>
                <option value="draft">Draft — hidden until you approve them</option>
            </select></div>
        <div class="field"><label for="file_location">Where they stand <span class="help">(when Auction Hub has no branch)</span></label>
            <input class="input" id="file_location" name="location" value="Randfontein, Gauteng"></div>
        <div class="field field-full row">
            <button class="btn btn-outline btn-lg" type="submit" name="pretend" value="1"><i class="fa-solid fa-eye"></i> Show me what it would do</button>
            <button class="btn btn-brand btn-lg" type="submit" data-confirm="Bring the lots in this file across now?"><i class="fa-solid fa-file-import"></i> Bring these lots across</button>
        </div>
    </form>
</div>

<div class="admin-card">
    <h2>Afterwards</h2>
    <ul class="mb-0">
        <li>They come in as <strong>Upcoming</strong>. Vehicles &amp; lots → <strong>Put on auction</strong> starts them (all, or a random share).</li>
        <li>The photos are served from the same picture service as the rest of the site, so nothing is uploaded here.</li>
        <li>Prices and closing times are Auction Hub's. Fix them in bulk from <strong>List &amp; bulk actions</strong>.</li>
    </ul>
</div>
<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
