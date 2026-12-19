<?php
require_once dirname(__DIR__) . '/config.php';
require_admin();

$pdo = db();
$id = (int) input('id');
$vehicle = null;
if ($id > 0) {
    $stmt = $pdo->prepare('SELECT * FROM vehicles WHERE id = ?');
    $stmt->execute([$id]);
    $vehicle = $stmt->fetch() ?: null;
    if (!$vehicle) {
        flash('error', 'That vehicle no longer exists.');
        redirect(url('admin/vehicles.php'));
    }
}

// Filled in from a partner's screenshot (Admin → Add stock → From a screenshot): only ever a starting point for a new vehicle.
$assist = (!$vehicle && input('assist') !== '' && !empty($_SESSION['stock_assist'])) ? $_SESSION['stock_assist'] : null;

$events = $pdo->query('SELECT id, title, ends_at, lot_interval_seconds FROM auction_events ORDER BY ends_at DESC')->fetchAll();
$errors = [];

$toDateTime = static function (string $value): ?string {
    $time = $value !== '' ? strtotime($value) : false;
    return $time ? date('Y-m-d H:i:s', $time) : null;
};
$money = static function (string $value): ?float {
    $clean = preg_replace('/[^\d.]/', '', $value);
    return $clean === '' ? null : round((float) $clean, 2);
};

if (is_post() && $vehicle && input('action') === 'delete_vehicle') {
    require_csrf();
    vehicle_delete([(int) $vehicle['id']]);
    flash('success', vehicle_title($vehicle) . ' deleted.');
    redirect(url('admin/vehicles.php'));
}

if (is_post() && $vehicle && input('action') === 'unsell') {
    require_csrf();
    $changed = vehicle_unsell([(int) $vehicle['id']]);
    flash($changed ? 'success' : 'error', $changed
        ? 'Taken off the Sold list and put back. The bids are still there.'
        : 'This lot was not marked sold.');
    redirect(url('admin/vehicle-edit.php', ['id' => $vehicle['id']]));
}

if (is_post()) {
    require_csrf();
    // "Delete the repeated photos": only those go, nothing else on the form is saved.
    if ($vehicle && input('delete_repeats') !== '') {
        $gone = photo_delete((int) $vehicle['id'], array_keys(photo_repeats([(int) $vehicle['id']])[(int) $vehicle['id']] ?? []));
        flash($gone ? 'success' : 'info', $gone ? $gone . ' repeated photo(s) deleted. The other photos stay — check the vehicle and save or approve it.' : 'No repeated photos to delete.');
        redirect(url('admin/vehicle-edit.php', ['id' => (int) $vehicle['id']]) . '#photos');
    }

    $highlights = [];
    foreach (preg_split('/\R/', input('highlights')) ?: [] as $line) {
        if (str_contains($line, ':')) {
            [$label, $value] = array_map('trim', explode(':', $line, 2));
            if ($label !== '' && $value !== '') {
                $highlights[] = [$label, $value];
            }
        }
    }

    $data = [
        'make'              => mb_strtoupper(input('make')),
        'model'             => input('model'),
        'year'              => input('year') !== '' ? (int) input('year') : null,
        'category'          => isset(CATEGORIES[input('category')]) ? input('category') : 'truck',
        'body_type'         => mb_strtoupper(input('body_type')) ?: null,
        'mileage'           => input('mileage') !== '' ? (int) preg_replace('/\D/', '', input('mileage')) : null,
        'fuel_type'         => mb_strtoupper(input('fuel_type')) ?: null,
        'transmission'      => mb_strtoupper(input('transmission')) ?: null,
        'vehicle_condition' => mb_strtoupper(input('vehicle_condition')) ?: null,
        'dekra_grade'       => mb_substr(input('dekra_grade'), 0, 40) ?: null,
        'dekra_url'         => filter_var(input('dekra_url'), FILTER_VALIDATE_URL) ? mb_substr(input('dekra_url'), 0, 255) : null,
        'stock_code'        => input('stock_code') ?: null,
        'location'          => input('location') ?: 'Randfontein',
        'description'       => input('description') ?: null,
        'highlights'        => $highlights ? json_encode($highlights, JSON_UNESCAPED_UNICODE) : null,
        'featured'          => isset($_POST['featured']) ? 1 : 0,
        'status'            => in_array(input('status'), ['draft', 'coming_soon', 'active', 'ended', 'sold', 'withdrawn'], true) ? input('status') : 'draft',
        'auction_event_id'  => (int) input('auction_event_id') > 0 ? (int) input('auction_event_id') : null,
        'lot_number'        => input('lot_number') !== '' ? (int) input('lot_number') : null,
        'starting_bid'      => $money(input('starting_bid')) ?? 0,
        'reserve_price'     => $money(input('reserve_price')),
        'buy_now_enabled'   => isset($_POST['buy_now_enabled']) ? 1 : 0,
        'auction_starts_at' => $toDateTime(input('auction_starts_at')),
        'auction_ends_at'   => $toDateTime(input('auction_ends_at')),
        'sold_price'        => $money(input('sold_price')),
        'sold_via'          => isset(SOLD_VIA[input('sold_via')]) ? input('sold_via') : null,
        'sold_at'           => $toDateTime(input('sold_at')),
    ];

    if (has_column('vehicles', 'vin')) {   // private: never published (includes/vin.php)
        $data['vin'] = looks_like_vin(input('vin')) ? strtoupper(input('vin')) : null;
    }
    // No reserve: shown to buyers as "No reserve — highest bid wins", so there is no reserve figure.
    if (has_column('vehicles', 'no_reserve')) {
        $data['no_reserve'] = isset($_POST['no_reserve']) ? 1 : 0;
        if ($data['no_reserve']) {
            $data['reserve_price'] = null;
        }
    }

    // Marking a lot sold without filling in the price: fall back to the bid, then the opening bid.
    if ($data['status'] === 'sold') {
        $data['sold_price'] ??= $money(input('starting_bid'));
        $data['sold_at'] ??= date('Y-m-d H:i:s');
        $data['sold_via'] ??= 'auction';
    } else {
        // Not sold any more: drop the "how" so it cannot contradict the status.
        $data['sold_via'] = null;
    }

    if ($data['make'] === '') {
        $errors['make'] = 'Make is required.';
    }
    if ($data['model'] === '') {
        $errors['model'] = 'Model is required.';
    }
    if ($data['year'] !== null && ($data['year'] < 1950 || $data['year'] > (int) date('Y') + 1)) {
        $errors['year'] = 'Enter a valid year.';
    }
    if ($data['status'] === 'active' && $data['auction_ends_at'] === null) {
        $errors['auction_ends_at'] = 'An active lot needs a closing time.';
    }
    if ($data['auction_starts_at'] && $data['auction_ends_at'] && strtotime($data['auction_ends_at']) <= strtotime($data['auction_starts_at'])) {
        $errors['auction_ends_at'] = 'Closing time must be after the opening time.';
    }
    // One price: a Cash Deal is always at the opening bid (what buyers see and pay), never a separate figure.
    $data['price'] = $data['buy_now_enabled'] && (float) $data['starting_bid'] > 0 ? (float) $data['starting_bid'] : null;
    if ($data['buy_now_enabled'] && $data['price'] === null) {
        $errors['starting_bid'] = 'Set the opening bid — a Cash Deal is at the opening bid — or untick Cash Deal.';
    }

    // A vehicle that is already on the site (same VIN or stock code, or same year, make, model and km)
    // is never saved a second time, new or edited into a copy: the office updates the one that is there.
    $dupMatches = [];
    $identity = static fn(array $r): string => implode('|', [vehicle_make_key((string) ($r['make'] ?? '')), vehicle_model_key((string) ($r['model'] ?? '')),
        (int) ($r['year'] ?? 0), (int) ($r['mileage'] ?? 0), strtoupper(trim((string) ($r['stock_code'] ?? '')))]);
    $identityChanged = !$vehicle || $identity($vehicle) !== $identity($data);   // a price or date edit is never blocked
    if ($identityChanged && function_exists('vehicle_find_matches')) {
        $dupMatches = vehicle_find_matches($data + ['vin' => input('vin')], $vehicle ? (int) $vehicle['id'] : 0);
        if (array_filter($dupMatches, static fn($m) => $m['sure'])) {
            $errors['duplicate'] = 'This vehicle is already on the site — see the list at the top. Update that one instead.';
        }
    }

    // Putting a lot up (active or coming soon) here is approving it: the admin has confirmed its
    // opening bid, so it leaves Approve new stock.
    $priceChecked = price_check_ready() && in_array($data['status'], ['active', 'coming_soon'], true) && !$errors;

    if (!$errors) {
        if ($vehicle) {
            $sets = implode(', ', array_map(static fn($c) => "{$c} = ?", array_keys($data)));
            $pdo->prepare("UPDATE vehicles SET {$sets} WHERE id = ?")->execute([...array_values($data), $id]);
        } else {
            $data['slug'] = unique_slug('vehicles', slugify("{$data['make']} {$data['model']} {$data['year']}"));
            $columns = array_keys($data);
            $pdo->prepare('INSERT INTO vehicles (' . implode(', ', $columns) . ') VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')')
                ->execute(array_values($data));
            $id = (int) $pdo->lastInsertId();
            $assistPhotos = (array) ($_SESSION['stock_assist']['photos'] ?? []);
            unset($_SESSION['stock_assist']);
            $assistAdded = $assistPhotos ? stock_assist_attach_photos($id, $assistPhotos) : 0;
        }
        if ($priceChecked) {
            $pdo->prepare('UPDATE vehicles SET price_checked_at = COALESCE(price_checked_at, NOW()) WHERE id = ?')->execute([$id]);
        }

        // Existing photos: order and deletions.
        $removeIds = array_map('intval', (array) ($_POST['delete_images'] ?? []));
        foreach ((array) ($_POST['image_order'] ?? []) as $imageId => $order) {
            $pdo->prepare('UPDATE vehicle_images SET sort_order = ? WHERE id = ? AND vehicle_id = ?')->execute([(int) $order, (int) $imageId, $id]);
        }
        if ($removeIds) {
            $find = $pdo->prepare('SELECT * FROM vehicle_images WHERE id = ? AND vehicle_id = ?');
            foreach ($removeIds as $imageId) {
                $find->execute([$imageId, $id]);
                if ($image = $find->fetch()) {
                    foreach ([$image['path'], $image['thumb_path']] as $file) {
                        if ($file && !preg_match('~^https?://~', $file)) {
                            @unlink(APP_ROOT . '/' . $file);
                        }
                    }
                    $pdo->prepare('DELETE FROM vehicle_images WHERE id = ?')->execute([$imageId]);
                }
            }
        }

        // New uploads go to the end of the gallery.
        $nextOrder = $pdo->prepare('SELECT COALESCE(MAX(sort_order), -1) + 1 FROM vehicle_images WHERE vehicle_id = ?');
        $nextOrder->execute([$id]);
        $order = (int) $nextOrder->fetchColumn();
        $added = 0;
        $insertImage = $pdo->prepare('INSERT INTO vehicle_images (vehicle_id, path, thumb_path, sort_order) VALUES (?, ?, ?, ?)');
        foreach (uploaded_files('photos') as $file) {
            if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            $stored = store_uploaded_image($file, 'uploads/vehicles/' . $id);
            if ($stored) {
                $insertImage->execute([$id, $stored['path'], $stored['thumb_path'], $order++]);
                photo_fp_note((int) $pdo->lastInsertId(), photo_fp_ready() && is_file(APP_ROOT . '/' . $stored['path'])
                    ? photo_fp_bytes((string) file_get_contents(APP_ROOT . '/' . $stored['path'])) : null);
                $added++;
            }
        }

        $added += $assistAdded ?? 0;
        flash('success', ($vehicle ? 'Vehicle updated' : 'Vehicle created') . ($added ? " with {$added} new photo" . ($added === 1 ? '' : 's') : '') . '.');
        redirect(url('admin/vehicle-edit.php', ['id' => $id]));
    }
}

$images = $id > 0 ? vehicle_images($id) : [];
// Photos already on another vehicle, or twice on this one (the same check as Approve new stock).
$photoRepeats = [];
if ($id > 0 && $images && photo_fp_ready()) {
    photo_fp_fill(60, 8.0, [$id]);
    $photoRepeats = photo_repeats([$id])[$id] ?? [];
}
$value = static function (string $field, string $default = '') use ($vehicle, $assist): string {
    if (is_post()) {
        return old($field, $default);
    }
    if ($assist && isset($assist['fields'][$field])) {
        return (string) $assist['fields'][$field];
    }
    if ($assist && $field === 'description' && ($assist['description'] ?? '') !== '') {
        return (string) $assist['description'];
    }
    if ($assist && $field === 'starting_bid' && !empty($assist['buy_now']) && !empty($assist['price'])) {
        return (string) (int) $assist['price'];
    }
    return $vehicle !== null && $vehicle[$field] !== null ? (string) $vehicle[$field] : $default;
};
$dateValue = static function (string $field) use ($vehicle): string {
    $raw = is_post() ? old($field) : (string) ($vehicle[$field] ?? '');
    $time = $raw !== '' ? strtotime($raw) : false;
    return $time ? date('Y-m-d\TH:i', $time) : '';
};
$highlightText = implode("\n", array_map(static fn($h) => $h[0] . ': ' . $h[1], $vehicle ? vehicle_highlights($vehicle) : []));
if ($assist && !is_post()) {
    $highlightText = implode("\n", $assist['highlights']);
}
$checked = static fn(string $field, bool $default) => (is_post() ? isset($_POST[$field]) : ($vehicle ? (bool) $vehicle[$field] : ($assist && $field === 'buy_now_enabled' ? !empty($assist['buy_now']) : $default))) ? ' checked' : '';
$err = static fn(string $field): string => isset($errors[$field]) ? '<span class="error-text">' . e($errors[$field]) . '</span>' : '';

$admin_title = $vehicle ? 'Edit ' . vehicle_title($vehicle) : 'Add vehicle';
$admin_nav = 'vehicles';
$admin_actions = $vehicle ? '<a class="btn btn-outline" href="' . e(vehicle_url($vehicle)) . '" target="_blank"><i class="fa-solid fa-arrow-up-right-from-square"></i> View on site</a>' : '';
require APP_ROOT . '/includes/admin-header.php';
?>

<?php if ($errors): ?><div class="flash flash-error" style="margin-bottom:1rem"><i class="fa-solid fa-circle-exclamation"></i><span>Please fix the highlighted fields.</span></div><?php endif; ?>
<?php if ($vehicle && !is_post() && ($todo = listing_checklist($vehicle, count($images)))): ?>
    <details class="admin-card listing-todo" open>
        <summary><i class="fa-solid fa-list-check"></i> <strong><?= count($todo) ?> thing<?= count($todo) === 1 ? '' : 's' ?> would make this listing complete</strong> <span class="help">— buyers decide on what they can read and see</span></summary>
        <ul>
            <?php foreach ($todo as [$what, $how]): ?><li><strong><?= e($what) ?>.</strong> <?= e($how) ?></li><?php endforeach; ?>
        </ul>
        <p class="help mb-0"><a href="<?= url('admin/descriptions.php') ?>">Admin → Descriptions</a> can write the description and fill what the model name gives away. The rest only you know.</p>
    </details>
<?php elseif ($vehicle && !is_post()): ?>
    <div class="admin-card listing-todo is-done"><i class="fa-solid fa-circle-check"></i> <strong>This listing is complete:</strong> details, description, condition, photos and report are all there.</div>
<?php endif; ?>
<?php if ($assist && !is_post()): $assistCheck = array_map(static fn($k) => STOCK_ASSIST_FIELDS[$k] ?? $k, $assist['check']); ?>
    <div class="admin-card assist-note">
        <h2><i class="fa-solid fa-wand-magic-sparkles"></i> Filled in from <?= e((string) $assist['source']) ?> — please check it</h2>
        <ul class="mb-0">
            <li><strong><?= (int) $assist['found'] ?> detail<?= (int) $assist['found'] === 1 ? '' : 's' ?> read.</strong> The partner's company details were left out. Nothing is saved until you press Save.</li>
            <?php if ($assistCheck): ?><li><strong>Look twice at: <?= e(implode(', ', $assistCheck)) ?></strong> (marked in gold below). Compare with the screenshot, character by character for the VIN.</li><?php endif; ?>
            <?php if (!empty($assist['price']) && !empty($assist['buy_now'])): ?><li>Opening bid (= Cash Deal price) filled in as given: <strong><?= e(format_rand((float) $assist['price'])) ?></strong>. Change it under Auction if you need to.</li>
            <?php elseif (!empty($assist['price'])): ?><li>Price in the details: <strong><?= e(format_rand((float) $assist['price'])) ?></strong>. It is not filled in anywhere — set your own opening bid and reserve.</li>
            <?php elseif (!empty($assist['buy_now'])): ?><li><strong>No price was found.</strong> Type the opening bid (= Cash Deal price) under Auction.</li><?php endif; ?>
            <?php if (($assist['description'] ?? '') !== '' && !empty($assist['rewritten'])): ?><li><strong>The description is written in Momentum's words</strong><?= $assist['rewritten'] === 'ai' ? '' : ' (standard wording — the AI was not available)' ?> from the vehicle's facts. Read it once and change anything you like.</li>
            <?php elseif (($assist['description'] ?? '') !== ''): ?><li>The description is kept as written, with the partner's lines taken out. Read it once to be sure.</li><?php endif; ?>
            <?php if (!empty($assist['photos'])): ?><li><strong><?= count($assist['photos']) ?> photo<?= count($assist['photos']) === 1 ? '' : 's' ?> ready</strong> — attached when you save. You can add more at the bottom.
                <div class="assist-photos"><?php foreach (array_slice($assist['photos'], 0, 12) as $ph): ?><img src="<?= e(media($ph['thumb_path'])) ?>" alt=""><?php endforeach; ?></div></li>
            <?php else: ?><li>Add the vehicle photos at the bottom.</li><?php endif; ?>
            <li>Give it your own stock code. It stays a <strong>draft</strong> until you change the status.</li>
        </ul>
        <?php if ($assist['check']): ?><style><?= implode(', ', array_map(static fn($k) => '#' . preg_replace('~[^a-z_]~', '', $k), $assist['check'])) ?> { border-color: #c9a24b; box-shadow: 0 0 0 3px rgba(201, 162, 75, .28); }</style><?php endif; ?>
    </div>
<?php endif; ?>
<?php if ($vehicle && (int) $vehicle['bid_count'] > 0): ?><div class="flash flash-info" style="margin-bottom:1rem"><i class="fa-solid fa-gavel"></i><span>This lot has <?= (int) $vehicle['bid_count'] ?> bid(s) — the highest is <?= e(format_rand($vehicle['current_bid'])) ?>. Changing the reserve or closing time affects live bidders.</span></div><?php endif; ?>
<?php if ($vehicle && $vehicle['source_id']): ?><p class="help">Imported from the original website (listing <?= e($vehicle['source_id']) ?>). Re-running the import updates the listing details but never your auction settings.</p><?php endif; ?>

<?php if ($vehicle): $state = auction_state($vehicle); $cover = $images[0] ?? null; ?>
<div class="admin-card vehicle-preview">
    <a class="vp-cover" href="<?= e(vehicle_url($vehicle)) ?>" target="_blank" title="View on site">
        <img src="<?= e(media($cover ? $cover['path'] : null)) ?>" alt="<?= e(vehicle_title($vehicle)) ?>">
        <span class="vp-count"><i class="fa-solid fa-images"></i> <?= count($images) ?> photo<?= count($images) === 1 ? '' : 's' ?></span>
    </a>
    <div class="vp-body">
        <div class="vp-head">
            <h2 class="mb-0"><?= e(vehicle_title($vehicle)) ?></h2>
            <span class="status-tag <?= in_array($state, ['live', 'sold'], true) ? 'green' : ($state === 'closing' ? 'red' : ($state === 'ended' ? 'yellow' : 'navy')) ?>"><?= e(str_replace('_', ' ', $state)) ?></span>
            <?php if ($vehicle['status'] === 'sold'): ?>
                <form method="post" class="inline-form">
                    <?= csrf_field() ?>
                    <button class="btn btn-outline btn-sm" type="submit" name="action" value="unsell"
                            data-confirm="Take this lot off the Sold list and put it back? Its sold price and date are cleared; bids are kept.">
                        <i class="fa-solid fa-rotate-left"></i> Not sold — undo</button>
                </form>
            <?php endif; ?>
        </div>
        <p class="help mb-0"><?= e(implode(' · ', array_filter([
            $vehicle['stock_code'] ?: 'No stock code',
            CATEGORIES[$vehicle['category']] ?? '',
            $vehicle['mileage'] ? format_km((int) $vehicle['mileage']) : '',
            $vehicle['location'] ?? '',
        ]))) ?></p>
        <ul class="vp-facts">
            <li><span>Opening bid</span><strong><?= e(format_rand($vehicle['starting_bid'])) ?></strong></li>
            <li><span>Reserve</span><strong><?= e($vehicle['reserve_price'] !== null ? format_rand($vehicle['reserve_price']) : '—') ?></strong></li>
            <li><span>Highest bid</span><strong><?= e($vehicle['current_bid'] !== null ? format_rand($vehicle['current_bid']) : 'No bids') ?></strong></li>
            <li><span>Closes</span><strong><?= e($vehicle['auction_ends_at'] ? format_datetime($vehicle['auction_ends_at'], 'D j M, H:i') : '—') ?></strong></li>
        </ul>
        <?php if (count($images) > 1): ?>
            <div class="vp-strip">
                <?php foreach (array_slice($images, 0, 12) as $image): ?>
                    <a href="<?= e(media($image['path'])) ?>" target="_blank"><img src="<?= e(media($image['thumb_path'] ?: $image['path'])) ?>" alt="" loading="lazy"></a>
                <?php endforeach; ?>
                <?php if (count($images) > 12): ?><a class="vp-more" href="#photos">+<?= count($images) - 12 ?></a><?php endif; ?>
            </div>
        <?php endif; ?>
        <div class="row mt-2">
            <a class="btn btn-outline btn-sm" href="#photos"><i class="fa-solid fa-images"></i> Manage photos</a>
            <a class="btn btn-outline btn-sm" href="<?= e(vehicle_url($vehicle)) ?>" target="_blank"><i class="fa-solid fa-arrow-up-right-from-square"></i> View on site</a>
        </div>
    </div>
</div>
<?php endif; ?>

<?php
// Same vehicle already listed? Shown as soon as Add stock fills the form in, and again if saving was stopped.
if (!$vehicle && function_exists('vehicle_matches_html')) {
    if (is_post()) {
        echo vehicle_matches_html($dupMatches ?? [], true);
    } elseif ($assist) {
        echo vehicle_matches_html(vehicle_find_matches((array) $assist['fields']), true);
    }
}
?>
<form method="post" id="vehicle-form" enctype="multipart/form-data">
    <?= csrf_field() ?>
    <div class="form-grid" style="align-items:start">
        <div class="admin-card">
            <h2 class="form-section-title">Listing</h2>
            <div class="form-grid">
                <div class="field<?= isset($errors['make']) ? ' field-error' : '' ?>"><label for="make">Make</label><input class="input" id="make" name="make" value="<?= e($value('make')) ?>" required><?= $err('make') ?></div>
                <div class="field<?= isset($errors['model']) ? ' field-error' : '' ?>"><label for="model">Model</label><input class="input" id="model" name="model" value="<?= e($value('model')) ?>" required><?= $err('model') ?></div>
                <div class="field<?= isset($errors['year']) ? ' field-error' : '' ?>"><label for="year">Year</label><input class="input" id="year" name="year" inputmode="numeric" value="<?= e($value('year')) ?>"><?= $err('year') ?></div>
                <div class="field"><label for="category">Category</label><select class="select" id="category" name="category"><?php foreach (CATEGORIES as $key => $label): ?><option value="<?= $key ?>"<?= $value('category', 'truck') === $key ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
                <div class="field"><label for="body_type">Body type</label><input class="input" id="body_type" name="body_type" value="<?= e($value('body_type')) ?>" placeholder="e.g. HORSE, VAN BODY"></div>
                <div class="field"><label for="stock_code">Stock code</label><input class="input" id="stock_code" name="stock_code" value="<?= e($value('stock_code')) ?>" placeholder="e.g. B11/0280"></div>
                <?php if (has_column('vehicles', 'vin')): ?><div class="field"><label for="vin">VIN <span class="help">(private — never published)</span></label><input class="input" id="vin" name="vin" maxlength="17" value="<?= e($value('vin')) ?>" placeholder="17 characters" style="text-transform:uppercase"></div><?php endif; ?>
                <div class="field"><label for="mileage">Mileage (km)</label><input class="input" id="mileage" name="mileage" inputmode="numeric" value="<?= e($value('mileage')) ?>"></div>
                <div class="field"><label for="fuel_type">Fuel</label><input class="input" id="fuel_type" name="fuel_type" value="<?= e($value('fuel_type')) ?>"></div>
                <div class="field"><label for="transmission">Transmission</label><input class="input" id="transmission" name="transmission" value="<?= e($value('transmission')) ?>"></div>
                <div class="field"><label for="vehicle_condition">Condition</label><input class="input" id="vehicle_condition" name="vehicle_condition" value="<?= e($value('vehicle_condition', 'USED')) ?>"></div>
<?php $dekraNow = dekra_status(['dekra_grade' => $value('dekra_grade')]); $dekraPick = $dekraNow['tier'] !== '' ? 'DEKRA ' . REPORT_TIERS[$dekraNow['tier']][0] : $value('dekra_grade'); ?>
                <div class="field"><label for="dekra_grade">DEKRA report <span class="help">(puts its sticker on the vehicle)</span></label>
                    <select class="select" id="dekra_grade" name="dekra_grade">
                        <option value="">No DEKRA report</option>
                        <?php foreach (REPORT_TIERS as $tierKey => [$tierName]): ?><option value="DEKRA <?= e($tierName) ?>"<?= $dekraPick === 'DEKRA ' . $tierName ? ' selected' : '' ?>>DEKRA <?= e($tierName) ?></option><?php endforeach; ?>
                        <?php if ($dekraPick !== '' && $dekraNow['tier'] === ''): ?><option value="<?= e($dekraPick) ?>" selected><?= e($dekraPick) ?> (as imported)</option><?php endif; ?>
                    </select>
                    <span class="help"><?php foreach (REPORT_TIERS as [$tn, , , $tm]): ?><strong><?= e($tn) ?>:</strong> <?= e($tm) ?><br><?php endforeach; ?>Blank: no sticker and no report row.</span></div>
                <div class="field"><label for="dekra_url">Link to the report</label><input class="input" id="dekra_url" name="dekra_url" type="url" value="<?= e($value('dekra_url')) ?>" placeholder="https://…"></div>
                <div class="field field-full"><label for="location">Location</label><input class="input" id="location" name="location" value="<?= e($value('location', 'Randfontein')) ?>"></div>
                <div class="field field-full"><label for="description">Description<?php if ($vehicle): ?> <a href="<?= url('admin/descriptions.php?id=' . (int) $vehicle['id']) ?>" style="font-weight:400;margin-left:.4rem"><i class="fa-solid fa-wand-magic-sparkles"></i> Write a better one</a><?php endif; ?></label><textarea class="textarea" id="description" name="description" rows="6"><?= e($value('description')) ?></textarea></div>
                <div class="field field-full"><label for="highlights">Highlights</label><textarea class="textarea" id="highlights" name="highlights" rows="4" placeholder="One per line, e.g. Warranty: No"><?= e(is_post() ? old('highlights') : $highlightText) ?></textarea><span class="help">One "Label: value" per line.</span></div>
                <label class="check field-full"><input type="checkbox" name="featured" value="1"<?= $checked('featured', false) ?>> On the homepage <strong>Hot list</strong></label>
            </div>
        </div>

        <div>
            <div class="admin-card">
                <h2 class="form-section-title">Auction</h2>
                <div class="form-grid">
                    <div class="field"><label for="status">Status</label>
                        <select class="select" id="status" name="status">
                            <?php foreach (['active' => 'Active — open for bids', 'coming_soon' => 'Coming soon', 'draft' => 'Draft (hidden)', 'ended' => 'Closed below reserve', 'sold' => 'Sold', 'withdrawn' => 'Withdrawn'] as $key => $label): ?>
                                <option value="<?= $key ?>"<?= $value('status', 'draft') === $key ? ' selected' : '' ?>><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field"><label for="sold_via">How it sold</label>
                        <select class="select" id="sold_via" name="sold_via">
                            <?php foreach (SOLD_VIA as $key => [$label, , $note]): ?>
                                <option value="<?= e($key) ?>"<?= (string) $value('sold_via', 'auction') === $key ? ' selected' : '' ?>
                                        title="<?= e($note) ?>"><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <span class="help">Shown on the lot and on the Sold page. Only used when the status is Sold.</span>
                    </div>
                    <div class="field"><label for="sold_price">Sold for (R)</label>
                        <input class="input" id="sold_price" name="sold_price" inputmode="decimal" value="<?= e($value('sold_price')) ?>">
                        <span class="help">Only used when the status is Sold. Leave blank to use the highest bid.</span>
                    </div>
                    <div class="field"><label for="sold_at">Sold on</label>
                        <input class="input" id="sold_at" name="sold_at" type="datetime-local" value="<?= e($value('sold_at') ? date('Y-m-d\TH:i', strtotime((string) $value('sold_at'))) : '') ?>">
                    </div>
                    <div class="field"><label for="auction_event_id">Auction event</label>
                        <select class="select" id="auction_event_id" name="auction_event_id">
                            <option value="">None</option>
                            <?php foreach ($events as $event): ?><option value="<?= (int) $event['id'] ?>"<?= (int) $value('auction_event_id') === (int) $event['id'] ? ' selected' : '' ?>><?= e($event['title']) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field"><label for="lot_number">Lot number</label><input class="input" id="lot_number" name="lot_number" type="number" min="1" value="<?= e($value('lot_number')) ?>"></div>
                    <div class="field<?= isset($errors['starting_bid']) ? ' field-error' : '' ?>"><label for="starting_bid">Opening bid (R)</label><input class="input" id="starting_bid" name="starting_bid" inputmode="decimal" value="<?= e($value('starting_bid', '0')) ?>">
                        <?= $err('starting_bid') ?></div>
                    <div class="field"><label for="reserve_price">Reserve price (R)</label><input class="input" id="reserve_price" name="reserve_price" inputmode="decimal" value="<?= e($value('reserve_price')) ?>"><span class="help">Leave blank if there is none.</span></div>
                    <?php if (has_column('vehicles', 'no_reserve')): ?><label class="check field-full"><input type="checkbox" name="no_reserve" value="1"<?= $checked('no_reserve', false) ?>> <strong>No reserve</strong> — sells to the highest bid. Shown to buyers as a "No reserve" badge, which draws more bids.</label><?php endif; ?>
                    <label class="check field-full"><input type="checkbox" name="buy_now_enabled" value="1"<?= $checked('buy_now_enabled', true) ?>> Allow Cash Deal requests <span class="help">— at the opening bid, while the lot has no bids</span></label>
                    <div class="field"><label for="auction_starts_at">Bidding opens</label><input class="input" id="auction_starts_at" name="auction_starts_at" type="datetime-local" value="<?= e($dateValue('auction_starts_at')) ?>"></div>
                    <div class="field<?= isset($errors['auction_ends_at']) ? ' field-error' : '' ?>"><label for="auction_ends_at">Bidding closes</label><input class="input" id="auction_ends_at" name="auction_ends_at" type="datetime-local" value="<?= e($dateValue('auction_ends_at')) ?>"><?= $err('auction_ends_at') ?></div>
                </div>
            </div>

            <div class="admin-card" id="photos">
                <h2 class="form-section-title">Photos</h2>
                <?php if ($photoRepeats):
                    $others = [];
                    $twice = 0;
                    foreach ($photoRepeats as $on) {
                        if ($on['self']) {
                            $twice++;
                        } else {
                            $others[$on['vehicle_id']] = $on;
                        }
                    }
                    $keep = count($images) - count($photoRepeats); ?>
                    <div class="approve-dupe sure approve-repeats mb-1"><i class="fa-solid fa-images"></i>
                        <strong><?= count($photoRepeats) ?> of <?= count($images) ?> photos <?= count($photoRepeats) === 1 ? 'is a repeat' : 'are repeats' ?></strong> (marked in red below):
                        <?php if ($others): ?>already on
                            <?php foreach (array_slice(array_values($others), 0, 3) as $k => $on): ?><?= $k ? ', ' : '' ?><a href="<?= e($on['edit']) ?>" target="_blank" rel="noopener"><?= e($on['title']) ?></a> (<?= e(['sold' => 'SOLD', 'active' => 'on auction', 'coming_soon' => 'coming soon', 'draft' => 'draft', 'ended' => 'closed', 'withdrawn' => 'withdrawn'][$on['status']] ?? $on['status']) ?>)<?php endforeach; ?><?= count($others) > 3 ? ' and ' . (count($others) - 3) . ' more' : '' ?><?= $twice ? '; ' : '.' ?>
                        <?php endif; ?>
                        <?= $twice ? $twice . ' ' . ($twice === 1 ? 'is a second copy' : 'are extra copies') . ' of a photo on this vehicle.' : '' ?>
                        <br><button class="btn btn-outline btn-sm mt-1" type="submit" name="delete_repeats" value="1" formnovalidate data-confirm="Delete the <?= count($photoRepeats) ?> repeated photo(s)?<?= $keep ? ' The other ' . $keep . ' stay.' : ' It will have no photos left — add its own.' ?> Nothing else on this page is saved."><i class="fa-solid fa-trash"></i> <?= $keep ? 'Delete these ' . count($photoRepeats) . ', keep the other ' . $keep : 'Delete all ' . count($photoRepeats) . ' (no photos of its own)' ?></button>
                        <span class="help">Then check the vehicle and approve it as usual.</span>
                    </div>
                <?php endif; ?>
                <?php if ($images): ?>
                    <div class="image-admin-grid">
                        <?php foreach ($images as $image): $on = $photoRepeats[(int) $image['id']] ?? null; ?>
                            <div class="image-admin-item<?= $on ? ' is-repeat' : '' ?>" style="position:relative"<?= $on ? ' title="' . ($on['self'] ? 'This photo is on this vehicle already' : 'Already on ' . e($on['title'])) . '"' : '' ?>>
                                <?php if ($on): ?><span class="repeat-badge"><i class="fa-solid fa-clone"></i> <?= $on['self'] ? 'Same photo twice' : 'On another vehicle' ?></span><?php endif; ?>
                                <img src="<?= e(media($image['thumb_path'] ?: $image['path'])) ?>" alt="" loading="lazy" data-photo-id="<?= (int) $image['id'] ?>">
                                <button type="button" class="photo-edit-btn" data-photo-edit="<?= (int) $image['id'] ?>"><i class="fa-solid fa-pen"></i> Edit</button>
                                <div class="meta">
                                    <label title="Order">#<input type="number" name="image_order[<?= (int) $image['id'] ?>]" value="<?= (int) $image['sort_order'] ?>" style="width:52px"></label>
                                    <label class="check"><input type="checkbox" name="delete_images[]" value="<?= (int) $image['id'] ?>"> Delete</label>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <p class="help">The lowest number is the cover photo.</p>
                    <?php if ($photoRepeats): ?><style>
                        .image-admin-item.is-repeat { outline: 4px solid #d92d20; outline-offset: -4px; }
                        .image-admin-item.is-repeat img { opacity: .55; }
                        .image-admin-item .repeat-badge { position: absolute; left: 6px; bottom: 44px; z-index: 2; padding: .2rem .5rem; border-radius: 999px; background: #d92d20; color: #fff; font-size: .72rem; font-weight: 600; }
                    </style><?php endif; ?>
                <?php endif; ?>
                <label class="file-drop mt-1" data-file-drop="adminPreviews">
                    <i class="fa-solid fa-cloud-arrow-up"></i>
                    <div><strong>Add photos</strong> — click or drag JPG, PNG or WebP files here</div>
                    <div class="help" data-file-count></div>
                    <input type="file" name="photos[]" accept="image/jpeg,image/png,image/webp" multiple>
                </label>
                <div class="file-previews" id="adminPreviews"></div>
            </div>

            <div class="row">
                <button class="btn btn-brand btn-lg" type="submit"><i class="fa-solid fa-floppy-disk"></i> <?= $vehicle ? 'Save changes' : 'Create vehicle' ?></button>
                <a class="btn btn-outline btn-lg" href="<?= url('admin/vehicles.php') ?>">Cancel</a>
            </div>
        </div>
    </div>
</form>

<?php if ($vehicle): ?>
<form method="post" class="admin-card row" style="gap:12px;flex-wrap:wrap;align-items:center;border-left:4px solid var(--live)">
    <?= csrf_field() ?>
    <div style="flex:1;min-width:220px"><strong>Delete this vehicle</strong>
        <span class="help">For good — its photos and bids go too<?= !empty($vehicle['dealer_id']) ? ', and the dealer sync will not bring it back' : '' ?>. To keep it but hide it, set it to Draft or Withdrawn instead.</span></div>
    <button class="btn btn-live" type="submit" name="action" value="delete_vehicle" data-confirm="Delete <?= e(vehicle_title($vehicle)) ?> for good?"><i class="fa-solid fa-trash"></i> Delete vehicle</button>
</form>
<?php endif; ?>

<script src="<?= asset('js/photo-editor.js') ?>" data-endpoint="<?= url('admin/photo-edit.php') ?>" data-token="<?= e(csrf_token()) ?>"></script>
<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
