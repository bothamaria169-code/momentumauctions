<?php
require_once dirname(__DIR__) . '/config.php';
require_admin();
require_once APP_ROOT . '/includes/migrations.php';

// "Run database update" — the same steps as scripts/migrate.php, for hosting without SSH.
$migration = null;
if (is_post() && input('action') === 'migrate') {
    require_csrf();
    try {
        $migration = run_migrations(db());
        flash($migration['changed'] > 0 ? 'success' : 'info', $migration['changed'] > 0
            ? $migration['changed'] . ' database change(s) applied.'
            : 'The database was already up to date — nothing to change.');
    } catch (Throwable $e) {
        flash('error', 'Database update failed: ' . $e->getMessage());
    }
}

$pdo = db();
$results = [];

$check = static function (string $group, string $label, string $level, string $detail) use (&$results): void {
    $results[$group][] = ['label' => $label, 'level' => $level, 'detail' => $detail];
};

/** "20M" → bytes; -1 means unlimited. */
$toBytes = static function (string $value): int {
    $value = trim($value);
    if ($value === '' || $value === '-1') {
        return -1;
    }
    $number = (int) $value;
    return match (strtolower(substr($value, -1))) {
        'g'     => $number * 1024 * 1024 * 1024,
        'm'     => $number * 1024 * 1024,
        'k'     => $number * 1024,
        default => $number,
    };
};

/** HTTP status of a URL as seen from this server (0 = could not connect). */
$httpStatus = static function (string $target, int $timeout = 6): int {
    if (!function_exists('curl_init')) {
        return 0;
    }
    $handle = curl_init($target);
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_RANGE          => '0-256',
        CURLOPT_USERAGENT      => 'MomentumAuctions-SystemCheck/1.0',
    ]);
    curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    curl_close($handle);
    return $status;
};

// ── Server ────────────────────────────────────────────────────
$check('Server', 'PHP version', PHP_VERSION_ID >= 80200 ? 'ok' : 'warn', PHP_VERSION . (PHP_VERSION_ID >= 80200 ? '' : ' — works, but PHP 8.2 is recommended'));
foreach (['pdo_mysql' => true, 'mbstring' => true, 'gd' => true, 'curl' => true, 'fileinfo' => true, 'openssl' => true, 'exif' => false, 'iconv' => false] as $extension => $required) {
    $loaded = extension_loaded($extension);
    $check('Server', "PHP extension: {$extension}", $loaded ? 'ok' : ($required ? 'fail' : 'warn'),
        $loaded ? 'Loaded' : ($required ? 'Missing — enable it in cPanel → Select PHP Version → Extensions' : 'Missing (optional)'));
}
$limits = [
    'upload_max_filesize' => ['8M', 'Larger photo uploads will be rejected'],
    'post_max_size'       => ['32M', 'Limits the total size of a form with several photos'],
    'memory_limit'        => ['128M', 'Needed to resize large photos'],
];
foreach ($limits as $setting => [$minimum, $why]) {
    $value = (string) ini_get($setting);
    $bytes = $toBytes($value);
    $enough = $bytes === -1 || $bytes >= $toBytes($minimum);
    $check('Server', $setting, $enough ? 'ok' : 'warn', $value . ($enough ? '' : " — at least {$minimum} recommended. {$why}."));
}
$https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
$check('Server', 'HTTPS', $https ? 'ok' : 'warn', $https ? 'Secure connection' : 'Loaded over plain http — once the SSL certificate is active (cPanel → SSL/TLS Status), uncomment "Force HTTPS" in .htaccess');
$check('Server', 'Debug mode', APP_DEBUG ? 'warn' : 'ok', APP_DEBUG ? 'ON — visitors see error details. Set APP_DEBUG=0 in .env' : 'Off — errors are logged to storage/logs');
$check('Server', 'Search engines', 'ok', site_noindex() ? 'Hidden from Google — switch it on under Admin → Marketing & tracking' : 'Visible to search engines');

// ── Database ──────────────────────────────────────────────────
$check('Database', 'Connection', 'ok', 'Connected to ' . DB_NAME . ' on ' . DB_HOST . ' — server version ' . $pdo->query('SELECT VERSION()')->fetchColumn());
$expected = ['users', 'auction_events', 'vehicles', 'vehicle_images', 'bids', 'watchlist', 'enquiries', 'enquiry_files', 'import_runs'];
$missingTables = array_values(array_diff($expected, array_map('strtolower', $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN))));
$check('Database', 'Tables', $missingTables ? 'fail' : 'ok', $missingTables
    ? 'Missing: ' . implode(', ', $missingTables) . ' — import the momentum-database.sql file with phpMyAdmin'
    : count($expected) . ' of ' . count($expected) . ' tables present');
if (!$missingTables) {
    $counts = $pdo->query("SELECT (SELECT COUNT(*) FROM vehicles) AS vehicles,
            (SELECT COUNT(*) FROM vehicles WHERE status = 'active') AS open_lots,
            (SELECT COUNT(*) FROM vehicle_images) AS photos,
            (SELECT COUNT(*) FROM auction_events) AS events,
            (SELECT COUNT(*) FROM users) AS accounts")->fetch();
    $check('Database', 'Content', (int) $counts['vehicles'] > 0 ? 'ok' : 'warn', sprintf(
        '%d vehicles (%d open lots), %d photos, %d auctions, %d accounts',
        $counts['vehicles'], $counts['open_lots'], $counts['photos'], $counts['events'], $counts['accounts']
    ));
}
$drift = abs((int) strtotime((string) $pdo->query('SELECT NOW()')->fetchColumn()) - time());
$check('Database', 'Clock', $drift <= 90 ? 'ok' : 'warn', $drift <= 90
    ? 'Database and PHP agree: ' . date('D j M Y, H:i') . ' (Johannesburg)'
    : "The database clock differs from PHP by {$drift} seconds, so closing times may be off");
$sqlMode = (string) $pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn();
$check('Database', 'SQL mode', 'ok', $sqlMode !== '' ? $sqlMode : '(empty)');

// ── Files ─────────────────────────────────────────────────────
foreach (['uploads/vehicles', 'uploads/enquiries', 'uploads/finance'] as $dir) {
    $path = APP_ROOT . '/' . $dir;
    if (!is_dir($path)) {
        @mkdir($path, 0775, true);
    }
    $writable = is_dir($path) && is_writable($path);
    $check('Files', $dir, $writable ? 'ok' : 'fail', $writable ? 'Writable' : 'Not writable — set this folder to permission 755 in File Manager');
}
if (!$missingTables) {
    $images = $pdo->query('SELECT path, thumb_path FROM vehicle_images')->fetchAll();
    $absent = 0;
    $remote = 0;
    $onImageKit = 0;
    foreach ($images as $image) {
        if (imagekit_is_imagekit((string) $image['path'])) {
            $onImageKit++;
            continue;
        }
        if (preg_match('~^https?://~i', (string) $image['path'])) {
            $remote++;   // a photo still served from another website
            continue;
        }
        if (!is_file(APP_ROOT . '/' . $image['path']) || ($image['thumb_path'] && !is_file(APP_ROOT . '/' . $image['thumb_path']))) {
            $absent++;
        }
    }
    $onDisk = count($images) - $remote - $onImageKit;
    $check('Files', 'ImageKit', imagekit_ready() ? 'ok' : 'warn', (imagekit_ready() ? 'Connected' : 'Not set up — add IMAGEKIT_PRIVATE_KEY and IMAGEKIT_URL_ENDPOINT to .env')
        . ' · ' . number_format($onImageKit) . ' photos load from ImageKit');
    $check('Files', 'Vehicle photos', $absent === 0 ? 'ok' : 'warn', $absent === 0
        ? $onDisk . ' photos found on disk'
        : "{$absent} of {$onDisk} photos are missing from uploads/ — re-upload them on the vehicle's edit page");
    if ($remote > 0) {
        $check('Files', 'Photos on other websites', 'warn', number_format($remote) . ' photos still load from another website — re-upload them on the vehicle\'s edit page');
    }
}

// ── Security (requests this server makes to its own URLs) ─────
if (PHP_SAPI === 'cli-server') {
    $check('Security', 'Private files', 'warn', "Not tested on PHP's built-in development server — run this check on the web host");
} else {
    $private = [
        '.env'                => 'Database password file',
        'database/schema.sql' => 'Database folder',
        'scripts/install.php' => 'Scripts folder',
        'uploads/vehicles/'   => 'Photo folder listing',
    ];
    foreach ($private as $path => $label) {
        $status = $httpStatus(absolute_url($path));
        $blocked = in_array($status, [401, 403, 404], true);
        $check('Security', "{$label} (/{$path})", $status === 0 ? 'warn' : ($blocked ? 'ok' : 'fail'), match (true) {
            $status === 0 => 'Could not test from the server itself',
            $blocked      => "Blocked (HTTP {$status})",
            default       => "PUBLICLY READABLE (HTTP {$status}) — the server is ignoring .htaccess; ask your host to allow .htaccess overrides",
        });
    }
}

$totals = ['ok' => 0, 'warn' => 0, 'fail' => 0];
foreach ($results as $items) {
    foreach ($items as $item) {
        $totals[$item['level']]++;
    }
}
$badges = ['ok' => ['fa-circle-check', 'green', 'OK'], 'warn' => ['fa-triangle-exclamation', 'yellow', 'Check'], 'fail' => ['fa-circle-xmark', 'red', 'Problem']];

$admin_title = 'System check';
$admin_nav = 'system';
$admin_actions = '<a class="btn btn-outline" href="' . url('admin/system.php') . '"><i class="fa-solid fa-rotate"></i> Run again</a>';
require APP_ROOT . '/includes/admin-header.php';
?>

<div class="admin-card">
    <h2>Database</h2>
    <p>After uploading a newer version of the site, run this once. It adds anything new to the database
       and does nothing if it has already run, so it is safe to press twice.</p>
    <form method="post" class="row">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="migrate">
        <button class="btn btn-brand" type="submit" data-confirm="Run the database update now?"><i class="fa-solid fa-database"></i> Run database update</button>
        <span class="help">Command line equivalent: <code>php scripts/migrate.php</code></span>
    </form>
    <?php if ($migration !== null): ?>
        <ul class="spec-list mt-2">
            <?php foreach ($migration['lines'] as [$did, $label]): ?>
                <li><span><?= e($label) ?></span><span><?= $did ? '<strong>applied</strong>' : 'already there' ?></span></li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</div>

<div class="stat-cards">
    <div class="stat-card"><div class="num"><?= $totals['ok'] ?></div><div class="label">Checks passed</div></div>
    <div class="stat-card"><div class="num" style="color:#b58900"><?= $totals['warn'] ?></div><div class="label">Worth a look</div></div>
    <div class="stat-card"><div class="num" style="color:var(--live)"><?= $totals['fail'] ?></div><div class="label">Problems to fix</div></div>
</div>

<?php foreach ($results as $group => $items): ?>
    <div class="admin-card table-wrap">
        <h2><?= e($group) ?></h2>
        <table class="table">
            <tbody>
            <?php foreach ($items as $item): [$icon, $colour, $word] = $badges[$item['level']]; ?>
                <tr data-level="<?= e($item['level']) ?>">
                    <td style="width:34%"><strong><?= e($item['label']) ?></strong></td>
                    <td style="width:120px"><span class="status-tag <?= $colour ?>"><i class="fa-solid <?= $icon ?>"></i> <?= $word ?></span></td>
                    <td><?= e($item['detail']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endforeach; ?>

<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
