<?php
/**
 * Admin → Add stock → From a screenshot. Upload the screenshot of a vehicle's details (or paste the
 * text) from a partner; the site keeps only the vehicle facts, leaves the partner's company details
 * out, and opens the normal Add vehicle form filled in for the office to check. Nothing is saved or
 * published from this page.
 */
require_once dirname(__DIR__) . '/config.php';
require_admin();
$status = stock_assist_status();

if (is_post()) {
    require_csrf();
    set_time_limit(90);
    $error = '';
    $result = null;
    $paths = [];
    foreach (uploaded_files('screenshots') as $file) {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && is_uploaded_file((string) $file['tmp_name']) && (int) $file['size'] <= 12 * 1024 * 1024) {
            $paths[] = (string) $file['tmp_name'];
        }
    }
    $text = trim((string) ($_POST['details'] ?? ''));
    $source = '';
    if ($paths) {
        $result = stock_assist_read_images($paths, $error);
        $source = count($paths) === 1 ? 'your screenshot' : 'your screenshots';
    }
    if (!$result && $text !== '') {
        $error = '';
        $result = stock_assist_read_text($text, $error);
        $source = 'the text you pasted';
    }
    if (!$paths && $text === '') {
        $error = 'Choose a screenshot or paste the vehicle details first.';
    }
    if ($result && $result['found'] >= 1 && (!empty($result['fields']['make']) || !empty($result['fields']['model']) || !empty($result['fields']['vin']))) {
        stock_assist_discard_photos((array) ($_SESSION['stock_assist']['photos'] ?? []));   // from a vehicle that was never saved
        $_SESSION['stock_assist'] = $result + ['source' => $source, 'buy_now' => input('sell') !== 'auction', 'photos' => stock_assist_stash_photos(uploaded_files('photos'))];
        redirect(url('admin/vehicle-edit.php', ['assist' => 1]));
    }
    flash('error', $error !== '' ? $error : 'No vehicle details could be found in that. Try a clearer screenshot that shows the make, model and year, or paste the details as text.');
    redirect(url('admin/stock-assist.php'));
}

$admin_title = 'Add a vehicle from a screenshot or text';
$admin_nav = 'assist';
require APP_ROOT . '/includes/admin-header.php';
?>

<?php if (!$status['ok']): ?>
    <div class="flash flash-info" style="margin-bottom:1rem"><i class="fa-solid fa-circle-info"></i><span><?= e($status['why']) ?></span></div>
<?php endif; ?>

<form class="admin-card" method="post" enctype="multipart/form-data">
    <?= csrf_field() ?>
    <h2><i class="fa-solid fa-camera"></i> Upload what the partner sent</h2>
    <p class="help">The details as a screenshot <strong>or</strong> as text, plus the vehicle's photos. The site arranges it into our own layout and keeps the vehicle's information as it is.
        The partner's company name, logo, phone numbers, addresses, their stock numbers and their sales wording are left out.</p>
    <div class="form-grid">
        <div class="field field-full">
            <label for="screenshots">Screenshots of the details <span class="help">(up to 4 of the same vehicle · JPG, PNG or WebP)</span></label>
            <input type="file" id="screenshots" name="screenshots[]" accept="image/jpeg,image/png,image/webp" multiple<?= $status['ok'] ? '' : ' disabled' ?>>
        </div>
        <div class="field field-full">
            <label for="details">Or paste the details as text <span class="help">(copied from a web page, an email or WhatsApp)</span></label>
            <textarea class="textarea" id="details" name="details" rows="7" placeholder="e.g.&#10;2019 Toyota Hilux 2.4 GD-6 Raider 4x4 A/T&#10;Mileage: 142 500 km&#10;Fuel: Diesel&#10;Colour: White&#10;VIN: AHTKB8CD102912345"></textarea>
        </div>
        <div class="field field-full">
            <label for="photos">The vehicle's photos <span class="help">(optional · choose them all at once · they are attached when you save the vehicle)</span></label>
            <input type="file" id="photos" name="photos[]" accept="image/jpeg,image/png,image/webp" multiple>
        </div>
        <div class="field field-full">
            <label>How will it sell?</label>
            <label class="check"><input type="radio" name="sell" value="buynow" checked> <span><strong>Pre-Auction, as it is</strong> — the price in the details becomes the Pre-Auction price. The details and description are kept as written; only the partner's information is taken out.</span></label>
            <label class="check"><input type="radio" name="sell" value="auction"> <span><strong>Auction lot</strong> — the price is only shown to you as a note. You set the opening bid and reserve.</span></label>
        </div>
    </div>
    <button class="btn btn-brand" type="submit"><i class="fa-solid fa-wand-magic-sparkles"></i> Read it and fill in the vehicle form</button>
    <p class="help mt-2 mb-0">Reading takes a few seconds. Next you see the Add vehicle form, filled in. <strong>You check it, add the photos and save.</strong> Nothing is saved or published before that.</p>
</form>

<div class="admin-card">
    <h2>Good to know</h2>
    <ul class="mb-0">
        <li><strong>Always check the VIN and the mileage.</strong> Long numbers are the easiest to misread; they are marked on the form for a second look.</li>
        <li><strong>The price</strong> is filled in as the Pre-Auction price only when you choose "Pre-Auction, as it is". You can still change it before saving.</li>
        <li><strong>The description is not rewritten.</strong> Lines with contact details, links, addresses, finance offers and the partner's stock numbers are taken out; the rest stays word for word.</li>
        <li><strong>Vehicle photos</strong> can be uploaded here or on the next form. A logo printed on a partner's photo is not removed, so use clean photos.</li>
        <li><strong>One vehicle at a time.</strong> For a whole list, use <a href="<?= url('admin/import-csv.php') ?>">Spreadsheet</a>.</li>
    </ul>
</div>

<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
