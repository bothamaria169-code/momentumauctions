<?php
/**
 * Admin → Dealer stock. The dealerships Momentum supplies, their stock exports, and the picker
 * that brings chosen vehicles in as drafts for Price check. See includes/dealer-stock.php.
 */
require_once dirname(__DIR__) . '/config.php';
require_admin();

if (!has_tables('dealers') || !has_column('vehicles', 'dealer_id')) {
    $admin_title = 'Dealer stock';
    $admin_nav = 'dealers';
    require APP_ROOT . '/includes/admin-header.php';
    echo database_update_notice('Dealer stock');
    require APP_ROOT . '/includes/admin-footer.php';
    exit;
}

$pdo = db();
$dealerId = (int) input('dealer');
$batchName = (string) input('batch');
$findDealer = static function (int $id) use ($pdo): ?array {
    $stmt = $pdo->prepare('SELECT * FROM dealers WHERE id = ?');
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
};

if (is_post()) {
    require_csrf();
    $action = input('action');

    if ($action === 'save_dealer') {
        $fields = [
            mb_substr(trim(input('name')), 0, 150), mb_substr(trim(input('contact_name')), 0, 120) ?: null,
            filter_var(trim(input('email')), FILTER_VALIDATE_EMAIL) ?: null, mb_substr(trim(input('phone')), 0, 40) ?: null,
            preg_match('~^https?://~i', trim(input('feed_url'))) && !preg_match('~autotrader\.co\.za|cars\.co\.za|gumtree\.co\.za|webuycars\.co\.za~i', trim(input('feed_url')))
                ? mb_substr(trim(input('feed_url')), 0, 500) : null,
            trim(input('notes')) ?: null,
        ];
        if (preg_match('~autotrader\.co\.za|cars\.co\.za|gumtree\.co\.za|webuycars\.co\.za~i', trim(input('feed_url')))) {
            flash('error', 'That is a classifieds website, not the dealer\'s own stock feed — and those sites do not allow their listings or photos '
                . 'to be copied. Ask the dealer for the feed link or export from their dealer system.');
        }
        if ($fields[0] === '') {
            flash('error', 'The dealership needs a name.');
            redirect(url('admin/dealers.php', ['dealer' => $dealerId ?: null]));
        }
        if ($dealerId) {
            $pdo->prepare('UPDATE dealers SET name = ?, contact_name = ?, email = ?, phone = ?, feed_url = ?, notes = ? WHERE id = ?')->execute([...$fields, $dealerId]);
        } else {
            $pdo->prepare('INSERT INTO dealers (name, contact_name, email, phone, feed_url, notes) VALUES (?, ?, ?, ?, ?, ?)')->execute($fields);
            $dealerId = (int) $pdo->lastInsertId();
        }
        if (has_column('dealers', 'sync_enabled')) {
            $pdo->prepare('UPDATE dealers SET sync_enabled = ?, new_mode = ? WHERE id = ?')
                ->execute([input('sync_enabled') !== '' ? 1 : 0, input('new_mode') === 'draft' ? 'draft' : 'flag', $dealerId]);
        }
        flash('success', 'Saved. Now load their stock: upload the export they sent, or fetch their feed link.');
        redirect(url('admin/dealers.php', ['dealer' => $dealerId]));
    }

    if ($action === 'load' && ($dealer = $findDealer($dealerId))) {
        $error = '';
        $contents = null;
        if (!empty($_FILES['export']['tmp_name']) && is_uploaded_file($_FILES['export']['tmp_name'])) {
            if ($_FILES['export']['size'] > 20 * 1048576) {
                $error = 'That file is over 20 MB.';
            } else {
                $contents = [(string) file_get_contents($_FILES['export']['tmp_name']), (string) $_FILES['export']['name']];
            }
        } elseif (input('use_feed') !== '' && $dealer['feed_url']) {
            // A dealer website means opening every vehicle page: minutes, so the cron reads it.
            job_queue('dealer_read', ['dealer' => $dealerId, 'url' => $dealer['feed_url']], 'Read ' . $dealer['name'] . '\'s stock');
            flash('success', job_queued_message('reading ' . $dealer['name'] . '\'s stock') . ' Then open the list from that box to pick vehicles.');
            redirect(url('admin/dealers.php', ['dealer' => $dealerId]));
        } else {
            $error = 'Choose the export file to upload' . ($dealer['feed_url'] ? ', or fetch the feed link' : '') . '.';
        }
        $batch ??= $contents ? dealer_load($dealerId, $contents[0], $contents[1], $error) : '';
        if ($batch !== '') {
            redirect(url('admin/dealers.php', ['dealer' => $dealerId, 'batch' => $batch]));
        }
        flash('error', $error);
        redirect(url('admin/dealers.php', ['dealer' => $dealerId]));
    }

    if ($action === 'import' && ($batch = dealer_batch($batchName)) && (int) $batch['dealer'] === $dealerId) {
        @set_time_limit(300);
        $picked = array_map('strval', (array) ($_POST['pick'] ?? []));
        $chosen = array_values(array_filter($batch['vehicles'], static fn($v) => in_array((string) $v['ref'], $picked, true)));
        if (!$chosen) {
            flash('error', 'Tick at least one vehicle to take.');
            redirect(url('admin/dealers.php', ['dealer' => $dealerId, 'batch' => $batchName]));
        }
        $stats = dealer_import($dealerId, $chosen);
        if (has_column('dealers', 'new_waiting')) {
            $taken = dealer_existing($dealerId);
            $pdo->prepare('UPDATE dealers SET new_waiting = ? WHERE id = ?')->execute([
                count(array_filter($batch['vehicles'], static fn($v) => !isset($taken[$v['ref']]))), $dealerId]);
        }
        // Photos move to ImageKit in the background (a web page doing it would time out).
        if (imagekit_ready() && $stats['photos'] > 0) {
            job_queue('imagekit');
        }
        flash('success', sprintf('%d vehicle(s) added as drafts and %d updated, with %d new photo(s)%s%s. Approve them to put them up.',
            $stats['added'], $stats['updated'], $stats['photos'],
            $stats['photos'] > 0 && imagekit_ready() ? ' (copied to ImageKit in the background over the next few minutes)' : '',
            ($stats['duplicates'] ? '. ' . $stats['duplicates'] . ' already on the site were left out as duplicates' : '')
            . ($stats['deleted'] ? '. ' . $stats['deleted'] . ' you deleted before were left out' : '')));
        redirect(url('admin/price-check.php'));
    }

    if ($action === 'sync' && ($dealer = $findDealer($dealerId))) {
        job_queue('dealer_sync', ['dealer' => $dealerId], 'Sync ' . $dealer['name']);
        flash('success', job_queued_message('syncing ' . $dealer['name']));
        redirect(url('admin/dealers.php', ['dealer' => $dealerId]));
    }

    if ($action === 'min_year') {
        set_setting('dealer_min_year', (string) max(1950, min((int) date('Y'), (int) input('dealer_min_year', '2015'))));
        flash('success', 'Only vehicles from ' . dealer_min_year() . ' or newer are taken from dealers from now on.');
        redirect(url('admin/dealers.php'));
    }

    if ($action === 'grab') {
        @set_time_limit(300);   // a dealer website means opening every vehicle page
        $error = '';
        $link = trim(input('link'));
        if (preg_match('~autotrader\.co\.za|cars\.co\.za|gumtree\.co\.za|webuycars\.co\.za~i', $link)) {
            flash('error', 'Classifieds sites (AutoTrader, Cars.co.za, Gumtree, WeBuyCars) do not allow their listings or photos to be copied. Use the dealer\'s own website or feed link.');
            redirect(url('admin/dealers.php') . '#grab');
        }
        if (!preg_match('~^https?://~i', $link)) {
            flash('error', 'Paste the full link, starting with https://');
            redirect(url('admin/dealers.php') . '#grab');
        }
        job_queue('dealer_read', ['dealer' => 0, 'url' => $link], 'Read ' . (parse_url($link, PHP_URL_HOST) ?: 'the link'));
        flash('success', job_queued_message('reading ' . (parse_url($link, PHP_URL_HOST) ?: 'that link')) . ' Then open the list from that box.');
        redirect(url('admin/dealers.php') . '#grab');
    }

    if ($action === 'delete_dealer' && $dealerId) {
        $pdo->prepare('UPDATE vehicles SET dealer_id = NULL WHERE dealer_id = ?')->execute([$dealerId]);
        $pdo->prepare('DELETE FROM dealers WHERE id = ?')->execute([$dealerId]);
        flash('success', 'Dealer removed. Vehicles already taken from them stay on the site.');
        redirect(url('admin/dealers.php'));
    }
    redirect(url('admin/dealers.php'));
}

// Download a loaded list (from a dealer's link or file, or from "Get stock from a link").
if (input('download') !== '' && ($download = dealer_batch((string) input('download')))) {
    $format = in_array(input('format'), ['csv', 'xlsx', 'xml', 'json'], true) ? input('format') : 'csv';
    [$contents, $mime, $extension] = dealer_export($download['vehicles'], $format);
    $name = slugify((string) ($download['file'] ?: 'dealer-stock')) . '-' . date('Y-m-d') . '.' . $extension;
    header('Content-Type: ' . $mime);
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Content-Length: ' . strlen($contents));
    echo $contents;
    exit;
}

$dealer = $dealerId ? $findDealer($dealerId) : null;
$batch = $batchName !== '' ? dealer_batch($batchName) : null;
if ($batch && (int) $batch['dealer'] !== $dealerId) {
    $batch = null;
}
$dealers = $pdo->query('SELECT d.*, (SELECT COUNT(*) FROM vehicles v WHERE v.dealer_id = d.id) AS taken,
        (SELECT COUNT(*) FROM vehicles v WHERE v.dealer_id = d.id AND v.status = \'active\') AS live
    FROM dealers d ORDER BY d.name')->fetchAll();

$admin_title = $batch ? 'Pick vehicles — ' . $dealer['name'] : ($dealer ? $dealer['name'] : 'Dealer stock');
$admin_nav = 'dealers';
require APP_ROOT . '/includes/admin-header.php';
?>

<?php if ($batch && $dealer):
    $existing = dealer_existing($dealerId);
    $makes = array_unique(array_column($batch['vehicles'], 'make'));
    sort($makes); ?>
<form method="post" class="admin-card" id="picker">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="import">
    <input type="hidden" name="dealer" value="<?= $dealerId ?>">
    <input type="hidden" name="batch" value="<?= e($batchName) ?>">
    <div class="row" style="justify-content:space-between;flex-wrap:wrap;gap:8px">
        <div>
            <h2 class="mb-0"><?= count($batch['vehicles']) ?> vehicles in <?= e($batch['file'] ?: 'the feed') ?></h2>
            <p class="help mb-0"><?= e($batch['format']) ?> · loaded <?= e(format_datetime($batch['loaded'], 'j M H:i')) ?> ·
                <?= !empty($batch['skipped_old']) ? (int) $batch['skipped_old'] . ' older than ' . (int) $batch['min_year'] . ' (or with no year) left out · ' : '' ?>
                <?= !empty($batch['same_price']) ? '<strong style="color:var(--live)">' . (int) $batch['same_price']['count'] . ' showed the same price (' . e(format_rand($batch['same_price']['price'])) . ') — not their own, so left empty: enter each one on Approve new stock</strong> · ' : '' ?>
                ticked vehicles come in as <strong>drafts</strong> waiting on Price check, with the dealer's price as the market value.</p>
        </div>
        <div class="row" style="gap:6px;flex-wrap:wrap">
            <?php foreach (['csv' => 'CSV', 'xlsx' => 'Excel', 'xml' => 'XML', 'json' => 'JSON'] as $format => $label): ?>
                <a class="btn btn-outline btn-sm" href="<?= url('admin/dealers.php', ['download' => $batchName, 'format' => $format]) ?>"><i class="fa-solid fa-download"></i> <?= $label ?></a>
            <?php endforeach; ?>
            <a class="btn btn-outline btn-sm" href="<?= url('admin/dealers.php', ['dealer' => $dealerId]) ?>">Load another file</a>
        </div>
    </div>

    <div class="row mt-2" style="gap:8px;flex-wrap:wrap;align-items:flex-end">
        <div class="field" style="min-width:160px"><label for="f-q">Search</label><input class="input" id="f-q" data-filter="q" placeholder="e.g. Hilux"></div>
        <div class="field" style="min-width:150px"><label for="f-make">Make</label>
            <select class="select" id="f-make" data-filter="make"><option value="">All makes</option>
                <?php foreach ($makes as $make): ?><option><?= e($make) ?></option><?php endforeach; ?></select></div>
        <div class="field" style="min-width:140px"><label for="f-cat">Type</label>
            <select class="select" id="f-cat" data-filter="category"><option value="">All</option>
                <?php foreach (CATEGORIES as $key => $label): ?><option value="<?= e($key) ?>"><?= e($label) ?></option><?php endforeach; ?></select></div>
        <div class="field" style="min-width:110px"><label for="f-year">From year</label><input class="input" id="f-year" data-filter="year" inputmode="numeric" placeholder="2015"></div>
        <div class="field" style="min-width:130px"><label for="f-price">Price up to (R)</label><input class="input" id="f-price" data-filter="price" inputmode="numeric" placeholder="500000"></div>
        <label class="check"><input type="checkbox" data-filter="new"> Only ones not taken yet</label>
    </div>

    <div class="row mt-2" style="gap:8px;flex-wrap:wrap;align-items:center">
        <button type="button" class="btn btn-outline btn-sm" data-pick="all">Tick all shown</button>
        <button type="button" class="btn btn-outline btn-sm" data-pick="none">Untick all</button>
        <span class="help"><strong data-picked>0</strong> ticked · <span data-shown><?= count($batch['vehicles']) ?></span> shown</span>
        <button class="btn btn-brand" type="submit" style="margin-left:auto"><i class="fa-solid fa-file-import"></i> Bring in the ticked vehicles</button>
    </div>

    <div class="table-wrap mt-2">
        <table class="table">
            <thead><tr><th></th><th></th><th>Vehicle</th><th>Year</th><th>Km</th><th>Price</th><th>Photos</th><th>On Momentum</th></tr></thead>
            <tbody>
            <?php foreach ($batch['vehicles'] as $v):
                $taken = $existing[$v['ref']] ?? null; ?>
                <tr data-row data-make="<?= e($v['make']) ?>" data-category="<?= e($v['category']) ?>" data-year="<?= (int) $v['year'] ?>"
                    data-price="<?= (int) $v['price'] ?>" data-taken="<?= $taken ? '1' : '0' ?>" data-text="<?= e(mb_strtolower($v['make'] . ' ' . $v['model'] . ' ' . $v['ref'])) ?>">
                    <td><input type="checkbox" name="pick[]" value="<?= e($v['ref']) ?>" aria-label="Take <?= e($v['make'] . ' ' . $v['model']) ?>"></td>
                    <td><?php if ($v['images']): ?><img class="thumb" src="<?= e($v['images'][0]) ?>" alt="" loading="lazy" referrerpolicy="no-referrer"><?php endif; ?></td>
                    <td><strong><?= e(trim($v['make'] . ' ' . $v['model'])) ?></strong><br>
                        <span class="help"><?= e(trim(implode(' · ', array_filter([CATEGORIES[$v['category']] ?? '', $v['transmission'], $v['fuel'], $v['colour'], 'Stock ' . $v['ref']])))) ?></span></td>
                    <td><?= $v['year'] ?: '—' ?></td>
                    <td><?= $v['mileage'] ? number_format($v['mileage'], 0, '.', ' ') : '—' ?></td>
                    <td><?= $v['price'] > 0 ? e(format_rand($v['price'])) : '<span class="help">none</span>' ?></td>
                    <td><?= count($v['images']) ?></td>
                    <td><?= $taken ? '<span class="status-tag">' . e(str_replace('_', ' ', $taken[1])) . '</span><br><span class="help">ticking updates it</span>' : '—' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</form>
<script>
(function () {
    var form = document.getElementById('picker');
    var rows = Array.prototype.slice.call(form.querySelectorAll('[data-row]'));
    var get = function (name) { var el = form.querySelector('[data-filter="' + name + '"]'); return el.type === 'checkbox' ? el.checked : el.value.trim().toLowerCase(); };
    var count = function () {
        form.querySelector('[data-picked]').textContent = form.querySelectorAll('[name="pick[]"]:checked').length;
        form.querySelector('[data-shown]').textContent = rows.filter(function (r) { return !r.hidden; }).length;
    };
    var apply = function () {
        var q = get('q'), make = get('make'), cat = get('category'), year = +get('year') || 0, price = +String(get('price')).replace(/\D/g, '') || 0, onlyNew = get('new');
        rows.forEach(function (r) {
            r.hidden = (q && r.dataset.text.indexOf(q) < 0) || (make && r.dataset.make.toLowerCase() !== make) || (cat && r.dataset.category !== cat)
                || (year && +r.dataset.year < year) || (price && +r.dataset.price > price) || (onlyNew && r.dataset.taken === '1');
        });
        count();
    };
    form.querySelectorAll('[data-filter]').forEach(function (el) { el.addEventListener('input', apply); el.addEventListener('change', apply); });
    form.querySelectorAll('[data-pick]').forEach(function (b) { b.addEventListener('click', function () {
        rows.forEach(function (r) { if (!r.hidden || b.dataset.pick === 'none') r.querySelector('input').checked = b.dataset.pick === 'all'; });
        count();
    }); });
    form.addEventListener('change', function (e) { if (e.target.name === 'pick[]') count(); });
})();
</script>

<?php elseif ($dealer || input('new') !== ''): ?>
<form method="post" class="admin-card">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save_dealer">
    <h2><?= $dealer ? 'Dealer details' : 'Add a dealership' ?></h2>
    <div class="form-grid">
        <div class="field"><label for="name">Dealership</label><input class="input" id="name" name="name" required value="<?= e($dealer['name'] ?? '') ?>" placeholder="Nissan The Glen"></div>
        <div class="field"><label for="contact_name">Contact person</label><input class="input" id="contact_name" name="contact_name" value="<?= e($dealer['contact_name'] ?? '') ?>"></div>
        <div class="field"><label for="email">Email</label><input class="input" id="email" name="email" type="email" value="<?= e($dealer['email'] ?? '') ?>"></div>
        <div class="field"><label for="phone">Phone</label><input class="input" id="phone" name="phone" value="<?= e($dealer['phone'] ?? '') ?>"></div>
        <div class="field field-full"><label for="feed_url">Their website (or stock feed) link</label>
            <input class="input" id="feed_url" name="feed_url" value="<?= e($dealer['feed_url'] ?? '') ?>" placeholder="https://www.carandtrucksales.co.za/?taxonomy=location&amp;term=nelspruit">
            <span class="help">The page on the dealer's <strong>own</strong> website that lists all their stock (e.g. …/used-cars/ or …/product-catalogue/), or one
                branch of it — every vehicle page it links to is read — or their stock feed link (CSV, XML or JSON). Not classifieds sites such as AutoTrader.</span></div>
        <div class="field field-full"><label for="notes">Notes</label><textarea class="textarea" id="notes" name="notes" rows="2"><?= e($dealer['notes'] ?? '') ?></textarea></div>
        <?php if (has_column('dealers', 'sync_enabled')): ?>
            <div class="field"><span><strong>Every night (with a feed link)</strong></span>
                <label class="check"><input type="checkbox" name="sync_enabled" value="1"<?= ($dealer['sync_enabled'] ?? 1) ? ' checked' : '' ?>> Fetch the feed, refresh the vehicles we took and withdraw the ones they sold</label></div>
            <div class="field"><label for="new_mode">New vehicles in their feed</label>
                <select class="select" id="new_mode" name="new_mode">
                    <option value="flag"<?= ($dealer['new_mode'] ?? 'flag') === 'flag' ? ' selected' : '' ?>>Flag them for me to pick</option>
                    <option value="draft"<?= ($dealer['new_mode'] ?? '') === 'draft' ? ' selected' : '' ?>>Bring them all in as drafts (for Price check)</option>
                </select></div>
        <?php endif; ?>
    </div>
    <div class="row mt-2" style="gap:8px;flex-wrap:wrap">
        <button class="btn btn-brand" type="submit"><i class="fa-solid fa-floppy-disk"></i> Save</button>
        <a class="btn btn-outline" href="<?= url('admin/dealers.php') ?>">Back</a>
        <?php if ($dealer): ?>
            <button class="btn btn-outline" type="submit" name="action" value="delete_dealer" data-confirm="Remove this dealer? Vehicles already taken from them stay on the site." style="margin-left:auto"><i class="fa-solid fa-trash"></i></button>
        <?php endif; ?>
    </div>
</form>

<?php if ($dealer): ?>
<form method="post" class="admin-card" enctype="multipart/form-data">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="load">
    <h2>Load their stock</h2>
    <p>Upload the stock export they sent — <strong>CSV, Excel (.xlsx), XML or JSON</strong>, straight from their dealer system. The columns are
       recognised by name (stock number, make, model, variant, year, mileage, price, colour, photos…). You pick which vehicles to take next.</p>
    <?php if (!empty($dealer['last_synced_at'])): ?>
        <p class="flash flash-info" style="margin-bottom:1rem"><span><strong>Last sync <?= e(format_datetime($dealer['last_synced_at'], 'D j M H:i')) ?>:</strong>
            <?= e((string) $dealer['last_sync_report']) ?></span></p>
    <?php endif; ?>
    <?php if ((int) ($dealer['new_waiting'] ?? 0) > 0 && !empty($dealer['last_batch']) && dealer_batch((string) $dealer['last_batch'])): ?>
        <p><a class="btn btn-brand" href="<?= url('admin/dealers.php', ['dealer' => $dealerId, 'batch' => $dealer['last_batch']]) ?>">
            <i class="fa-solid fa-list-check"></i> <?= (int) $dealer['new_waiting'] ?> new vehicle<?= (int) $dealer['new_waiting'] === 1 ? '' : 's' ?> waiting — pick them</a></p>
    <?php endif; ?>
    <div class="row" style="gap:8px;flex-wrap:wrap;align-items:center">
        <input type="file" name="export" accept=".csv,.txt,.xlsx,.xml,.json">
        <button class="btn btn-brand" type="submit"><i class="fa-solid fa-upload"></i> Upload and choose vehicles</button>
        <?php if ($dealer['feed_url']): ?>
            <button class="btn btn-brand" type="submit" name="use_feed" value="1" data-confirm="Read their website now? A big site takes a minute or two the first time."><i class="fa-solid fa-globe"></i> Read their stock and choose vehicles</button>
            <button class="btn btn-outline" type="submit" name="action" value="sync" data-confirm="Sync now: refresh the vehicles we took from this dealer, bring in or flag new ones, and withdraw the ones they sold?"><i class="fa-solid fa-rotate"></i> Sync now</button>
        <?php endif; ?>
    </div>
</form>
<?php endif; ?>

<?php else: ?>
<div class="admin-card">
    <div class="row" style="justify-content:space-between;flex-wrap:wrap;gap:8px">
        <h2 class="mb-0">Dealerships</h2>
        <a class="btn btn-brand" href="<?= url('admin/dealers.php', ['new' => 1]) ?>"><i class="fa-solid fa-plus"></i> Add a dealership</a>
    </div>
    <form method="post" class="row mt-1" style="gap:8px;flex-wrap:wrap;align-items:center">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="min_year">
        <label for="dealer_min_year" class="help">Take vehicles from model year</label>
        <input class="input" id="dealer_min_year" name="dealer_min_year" type="number" min="1990" max="<?= date('Y') ?>" value="<?= dealer_min_year() ?>" style="width:110px">
        <span class="help">and newer (older ones, and ones with no year, are left out — in picking, downloads and the nightly sync)</span>
        <button class="btn btn-outline btn-sm" type="submit">Save</button>
    </form>
    <?php if (!$dealers): ?>
        <p class="text-muted mt-1 mb-0">No dealerships yet. Add the ones you supply, then load the stock export each sends you.</p>
    <?php else: ?>
        <div class="table-wrap mt-2"><table class="table">
            <thead><tr><th>Dealership</th><th>Contact</th><th>Vehicles taken</th><th>Live now</th><th>New waiting</th><th>Last sync</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($dealers as $row): ?>
                <tr>
                    <td><strong><?= e($row['name']) ?></strong><?= $row['feed_url'] ? '<br><span class="help">feed link saved</span>' : '' ?></td>
                    <td><?= e(trim(($row['contact_name'] ?? '') . ' ' . ($row['phone'] ?? ''))) ?: '—' ?></td>
                    <td><?= (int) $row['taken'] ?></td>
                    <td><?= (int) $row['live'] ?></td>
                    <td><?php if ((int) ($row['new_waiting'] ?? 0) > 0 && !empty($row['last_batch'])): ?>
                        <a class="status-tag red" href="<?= url('admin/dealers.php', ['dealer' => $row['id'], 'batch' => $row['last_batch']]) ?>"><?= (int) $row['new_waiting'] ?> to pick</a>
                        <?php else: ?>—<?php endif; ?></td>
                    <td><?= !empty($row['last_synced_at']) ? e(format_datetime($row['last_synced_at'], 'j M H:i')) . (empty($row['sync_enabled']) ? ' <span class="help">(off)</span>' : '')
                        : ($row['feed_url'] ? 'tonight' : '<span class="help">no feed link</span>') ?></td>
                    <td><a class="btn btn-brand btn-sm" href="<?= url('admin/dealers.php', ['dealer' => $row['id']]) ?>">Load stock</a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    <?php endif; ?>
</div>

<?php $grabbed = input('grabbed') !== '' ? dealer_batch((string) input('grabbed')) : null; ?>
<form method="post" class="admin-card" id="grab">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="grab">
    <h2>Get stock from a link</h2>
    <p>Paste a dealer's <strong>own website</strong> (the page listing their stock, or one branch) or their <strong>stock feed</strong> link, and
       download the vehicles as <strong>CSV, Excel, XML or JSON</strong> — to check, share, or keep. A big website takes a minute or two the first time.</p>
    <div class="row" style="gap:8px;flex-wrap:wrap">
        <input class="input" name="link" type="url" required placeholder="https://www.carandtrucksales.co.za/?taxonomy=location&amp;term=nelspruit" style="flex:1;min-width:260px">
        <button class="btn btn-brand" type="submit" data-confirm="Read that link now? A big website takes a minute or two."><i class="fa-solid fa-globe"></i> Read the link</button>
    </div>
    <?php if ($grabbed): ?>
        <div class="mt-2" style="padding:.9rem 1rem;border:1px solid var(--line);border-radius:var(--radius-sm)">
            <p class="mb-1"><strong><?= count($grabbed['vehicles']) ?> vehicles</strong><?= !empty($grabbed['skipped_old']) ? ' (' . (int) $grabbed['skipped_old'] . ' older than ' . (int) $grabbed['min_year'] . ' left out)' : '' ?><?= !empty($grabbed['same_price']) ? ' — <strong style="color:var(--live)">' . (int) $grabbed['same_price']['count'] . ' showed the same price, so it was left empty</strong>' : '' ?> read from <?= e((string) $grabbed['file']) ?>
               (<?= e((string) $grabbed['format']) ?>) at <?= e(format_datetime($grabbed['loaded'], 'H:i')) ?>. Download them as:</p>
            <div class="row" style="gap:6px;flex-wrap:wrap">
                <?php foreach (['csv' => 'CSV', 'xlsx' => 'Excel (.xlsx)', 'xml' => 'XML', 'json' => 'JSON'] as $format => $label): ?>
                    <a class="btn btn-brand btn-sm" href="<?= url('admin/dealers.php', ['download' => input('grabbed'), 'format' => $format]) ?>"><i class="fa-solid fa-download"></i> <?= $label ?></a>
                <?php endforeach; ?>
            </div>
            <div class="table-wrap mt-2"><table class="table">
                <thead><tr><th>Vehicle</th><th>Year</th><th>Km</th><th>Price</th><th>Photos</th></tr></thead>
                <tbody>
                <?php foreach (array_slice($grabbed['vehicles'], 0, 8) as $v): ?>
                    <tr><td><?= e(trim($v['make'] . ' ' . $v['model'])) ?></td><td><?= $v['year'] ?: '—' ?></td>
                        <td><?= $v['mileage'] ? number_format($v['mileage'], 0, '.', ' ') : '—' ?></td>
                        <td><?= $v['price'] > 0 ? e(format_rand($v['price'])) : '—' ?></td>
                        <td><?= count($v['images']) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <?php if (count($grabbed['vehicles']) > 8): ?><p class="help mb-0">…and <?= count($grabbed['vehicles']) - 8 ?> more in the download.</p><?php endif; ?>
        </div>
    <?php endif; ?>
</form>

<div class="admin-card">
    <h2>Asking a dealer for their stock</h2>
    <p>Every dealer system (the one that sends their stock to the classifieds) can export it. Send them this:</p>
    <textarea class="textarea" id="dealer-message" rows="13" readonly style="font-size:.9rem"><?= e(dealer_message()) ?></textarea>
    <button type="button" class="btn btn-outline btn-sm mt-1" data-copy-from="#dealer-message"><i class="fa-regular fa-copy"></i> Copy the message</button>
</div>
<script>
document.addEventListener('click', async function (event) {
    var button = event.target.closest('[data-copy-from]');
    if (!button) return;
    var box = document.querySelector(button.dataset.copyFrom), label = button.innerHTML;
    try { await navigator.clipboard.writeText(box.value); } catch (e) { box.select(); document.execCommand('copy'); }
    button.innerHTML = '<i class="fa-solid fa-check"></i> Copied';
    setTimeout(function () { button.innerHTML = label; }, 2000);
});
</script>
<?php endif; ?>

<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
