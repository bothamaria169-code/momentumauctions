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
if (input('clear') !== '') {
    unset($_SESSION['assist_drafts']);
    redirect(url('admin/stock-assist.php'));
}

if (is_post() && input('action') === 'partners') {
    require_csrf();
    set_setting('partner_names', mb_substr(trim((string) input('partner_names')), 0, 2000));
    flash('success', 'Partner names saved — they are taken out of every vehicle added here.');
    redirect(url('admin/stock-assist.php'));
}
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
    if (input('go') === 'quick') {
        // Quick: saved at once, the assistant tidies it in the background (no waiting here).
        $saved = stock_assist_quick_save($text, $text === '' ? uploaded_files('screenshots') : [], input('sell') !== 'auction', input('rewrite') !== '',
            stock_assist_photo_files(), false);
        if ($saved['ok']) {
            $_SESSION['assist_drafts'][] = ['id' => $saved['id'], 'title' => $saved['message']];
            unset($_SESSION['assist_text']);
            flash('success', $saved['message'] . ' The assistant is tidying it in the background (a few minutes) — add the next one.');
        } else {
            $_SESSION['assist_text'] = $text;
            $_SESSION['assist_dupe'] = $saved['matches'] ?? [];
            flash('error', $saved['message']);
        }
        redirect(url('admin/stock-assist.php'));
    }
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
        // Rewrite the description in Momentum's own words, from the vehicle's facts (the partner's wording is not used).
        if (input('rewrite') !== '') {
            $result = stock_assist_rewrite($result);
        }
        stock_assist_discard_photos((array) ($_SESSION['stock_assist']['photos'] ?? []));   // from a vehicle that was never saved
        if (input('go') === 'draft') {
            // Quick: straight in as a draft (never public), duplicate-checked, then the next one.
            $photos = stock_assist_stash_photos(stock_assist_photo_files());
            $saved = stock_assist_save_draft($result, input('sell') !== 'auction', $photos, false);
            if ($saved['ok']) {
                $_SESSION['assist_drafts'][] = ['id' => $saved['id'], 'title' => $saved['message']];
                unset($_SESSION['assist_text']);
                flash('success', $saved['message'] . ' Add the next one, or review them all when you are done.');
            } else {
                stock_assist_discard_photos($photos);
                $_SESSION['assist_text'] = $text;   // so the details need not be pasted again
                $_SESSION['assist_dupe'] = $saved['matches'] ?? [];
                flash('error', $saved['message']);
            }
            redirect(url('admin/stock-assist.php'));
        }
        $_SESSION['stock_assist'] = $result + ['source' => $source, 'buy_now' => input('sell') !== 'auction', 'photos' => stock_assist_stash_photos(stock_assist_photo_files())];
        redirect(url('admin/vehicle-edit.php', ['assist' => 1]));
    }
    flash('error', $error !== '' ? $error : 'No vehicle details could be found in that. Try a clearer screenshot that shows the make, model and year, or paste the details as text.');
    redirect(url('admin/stock-assist.php'));
}

$admin_title = 'Add a vehicle';
$admin_nav = 'assist';
require APP_ROOT . '/includes/admin-header.php';
?>

<?php if (!$status['ok']): ?>
    <div class="flash flash-info" style="margin-bottom:1rem"><i class="fa-solid fa-circle-info"></i><span><?= e($status['why']) ?></span></div>
<?php endif; ?>

<?php $sessionDrafts = (array) ($_SESSION['assist_drafts'] ?? []); $dupes = (array) ($_SESSION['assist_dupe'] ?? []); unset($_SESSION['assist_dupe']);
$prefill = (string) ($_SESSION['assist_text'] ?? ''); unset($_SESSION['assist_text']); ?>
<?php if ($sessionDrafts): ?>
<div class="admin-card assist-batch">
    <h2 style="margin-top:0"><i class="fa-solid fa-layer-group"></i> Added as drafts so far (<?= count($sessionDrafts) ?>)</h2>
    <ol><?php foreach ($sessionDrafts as $d): ?><li><a href="<?= e(url('admin/vehicle-edit.php', ['id' => $d['id']])) ?>"><?= e($d['title']) ?></a></li><?php endforeach; ?></ol>
    <p class="help">Drafts are not on the website. When you have added them all, review each one and approve it — set the opening bid, and it goes up.</p>
    <div class="row" style="gap:.5rem;flex-wrap:wrap">
        <a class="btn btn-brand" href="<?= e(url('admin/price-check.php')) ?>"><i class="fa-solid fa-check-double"></i> Review &amp; approve them</a>
        <a class="btn btn-outline" href="<?= e(url('admin/stock-assist.php', ['clear' => 1])) ?>">Clear this list</a>
    </div>
</div>
<?php endif; ?>
<form class="admin-card" method="post" enctype="multipart/form-data" id="assist-form">
    <?= csrf_field() ?>
    <h2><i class="fa-solid fa-wand-magic-sparkles"></i> Add a vehicle in three steps</h2>
    <p class="help">Paste what the partner sent, select all the photos at once, and press <strong>Quick save</strong>. It is saved as a draft at once;
        the assistant keeps the vehicle's facts, leaves out the partner's company details and writes the description in Momentum's own words in the background. Review and approve when you are done.</p>

    <div class="assist-step">
        <span class="assist-n">1</span>
        <div class="field field-full">
            <label for="details">Paste the vehicle details</label>
            <textarea class="textarea" id="details" name="details" rows="8" autofocus placeholder="Paste here, straight from WhatsApp, an email or a web page, e.g.&#10;2019 Toyota Hilux 2.4 GD-6 Raider 4x4 A/T&#10;Mileage: 142 500 km · Diesel · White&#10;VIN: AHTKB8CD102912345&#10;Price: R329 900"><?= e($prefill) ?></textarea>
            <details class="mt-1"><summary class="help">Only have a screenshot of the details?</summary>
                <input class="mt-1" type="file" id="screenshots" name="screenshots[]" accept="image/jpeg,image/png,image/webp" multiple<?= $status['ok'] ? '' : ' disabled' ?>>
                <span class="help">Up to 4 screenshots of the same vehicle. Used when nothing is pasted above.</span></details>
        </div>
    </div>

    <div class="assist-step">
        <span class="assist-n">2</span>
        <div class="field field-full">
            <label for="photos">Add the vehicle's photos</label>
            <label class="assist-drop" for="photos"><i class="fa-solid fa-images"></i> <strong>Choose photos</strong> or drop them here <span class="help">— select them all at once; the first is the cover</span></label>
            <input type="file" id="photos" name="photos[]" accept="image/jpeg,image/png,image/webp" multiple hidden>
            <div class="assist-thumbs" id="assist-thumbs"></div>
        </div>
    </div>

    <div class="assist-step">
        <span class="assist-n">3</span>
        <div class="field field-full">
            <label>Choose how it sells</label>
            <label class="check"><input type="radio" name="sell" value="buynow" checked> <span><strong>Cash Deal</strong> — the price in the details becomes the Cash Deal price.</span></label>
            <label class="check"><input type="radio" name="sell" value="auction"> <span><strong>Auction lot</strong> — the price is only shown to you; you set the opening bid and reserve.</span></label>
            <label class="check mt-1"><input type="checkbox" name="rewrite" value="1" checked> <span><strong>Write the description in Momentum's words</strong> (recommended) — sales-driven and honest, using only the vehicle's facts. Untick to keep the partner's wording, with their company lines taken out.</span></label>
        </div>
    </div>

    <?php if ($dupes): ?>
        <div class="approve-dupe sure"><i class="fa-solid fa-clone"></i> <strong>Already on the site — not added.</strong>
            <?php foreach (array_slice($dupes, 0, 3) as $m): ?><a href="<?= e($m['edit']) ?>" target="_blank" rel="noopener"><?= e($m['title']) ?></a> (<?= e($m['status']) ?> · <?= e($m['reason']) ?>) <?php endforeach; ?>
            <span class="help" style="display:block">Open it and update it there. If it really is another vehicle, the details that differ (kilometres, year, stock code) must say so.</span>
        </div>
    <?php endif; ?>
    <div class="row" style="gap:.6rem;flex-wrap:wrap">
        <button class="btn btn-brand" type="submit" name="go" value="quick" id="assist-go"><i class="fa-solid fa-bolt"></i> Quick save &amp; add the next</button>
        <button class="btn btn-outline" type="submit" name="go" value="draft"><i class="fa-solid fa-hourglass-half"></i> Save as draft (wait for the assistant)</button>
        <button class="btn btn-outline" type="submit" name="go" value="form"><i class="fa-solid fa-wand-magic-sparkles"></i> Open it in the vehicle form instead</button>
    </div>
    <p class="help mt-1 mb-0"><strong>Quick save</strong> saves the draft at once with its photos — no waiting. The assistant then reads the details properly,
        writes the description in Momentum's words and fills in the draft in the background (a few minutes); anything you have changed on the draft is left as you set it.
        <br><strong>Save as draft</strong> keeps the vehicle facts only, takes out partner names, numbers and links, checks it is not a vehicle we already have or already sold,
        and saves it as a draft (not on the website). Add as many as you like, then <strong>Review &amp; approve</strong> them.</p>
</form>

<form class="admin-card mt-2" method="post">
    <?= csrf_field() ?><input type="hidden" name="action" value="partners">
    <details><summary><strong>Partner names to take out</strong> <span class="help">— always removed: auction partners, dealer feeds, phone numbers, emails and links</span></summary>
        <textarea class="textarea mt-1" name="partner_names" rows="3" placeholder="One per line, e.g. a dealership or another auction house's name"><?= e(setting('partner_names', '')) ?></textarea>
        <button class="btn btn-outline btn-sm mt-1" type="submit">Save names</button>
    </details>
</form>
<style>
    .assist-step{display:grid;grid-template-columns:2.2rem 1fr;gap:.8rem;padding:1rem 0;border-top:1px dashed #dcdeec}
    .assist-step .field-full{grid-column:auto}
    .assist-n{width:2rem;height:2rem;border-radius:50%;background:var(--brand);color:#fff;display:grid;place-items:center;font-weight:700}
    .assist-drop{display:block;border:2px dashed #b9bcdc;border-radius:12px;padding:1.2rem;text-align:center;cursor:pointer;background:#f5f6fb}
    .assist-drop.is-over{border-color:var(--brand);background:var(--brand-tint)}
    .assist-thumbs{display:grid;grid-template-columns:repeat(auto-fill,minmax(90px,1fr));gap:.5rem;margin-top:.6rem}
    .assist-thumbs figure{margin:0;position:relative}
    .assist-thumbs img{width:100%;aspect-ratio:4/3;object-fit:cover;border-radius:8px}
    .assist-thumbs figcaption{position:absolute;left:4px;top:4px;background:#f3c94b;color:#2a2406;font-size:.7rem;font-weight:700;padding:0 .35rem;border-radius:4px}
</style>
<script>
(function () {
    var input = document.getElementById('photos'), drop = document.querySelector('.assist-drop'), box = document.getElementById('assist-thumbs');
    function show() {
        box.innerHTML = '';
        Array.prototype.forEach.call(input.files, function (f, i) {
            var fig = document.createElement('figure'), img = document.createElement('img');
            img.src = URL.createObjectURL(f); fig.appendChild(img);
            box.appendChild(fig);
        });
        drop.querySelector('strong').textContent = input.files.length ? input.files.length + ' photo' + (input.files.length === 1 ? '' : 's') + ' chosen' : 'Choose photos';
    }
    input.addEventListener('change', show);
    ['dragenter', 'dragover'].forEach(function (t) { drop.addEventListener(t, function (e) { e.preventDefault(); drop.classList.add('is-over'); }); });
    ['dragleave', 'drop'].forEach(function (t) { drop.addEventListener(t, function (e) { e.preventDefault(); drop.classList.remove('is-over'); }); });
    drop.addEventListener('drop', function (e) { if (e.dataTransfer.files.length) { input.files = e.dataTransfer.files; show(); } });
    document.getElementById('assist-form').addEventListener('submit', function (e) {
        // Keep which button was pressed (a disabled button is not sent), then show that we are busy.
        var form = this, by = e.submitter, keep = document.createElement('input');
        keep.type = 'hidden'; keep.name = 'go'; keep.value = by && by.name === 'go' ? by.value : 'quick'; form.appendChild(keep);
        setTimeout(function () { form.querySelectorAll('button[name=go]').forEach(function (b) { b.disabled = true; }); if (by) { by.textContent = by.value === 'quick' ? 'Saving…' : 'Reading and writing…'; } }, 0);
    });
})();
</script>

<div class="admin-card">
    <h2>Good to know</h2>
    <ul class="mb-0">
        <li><strong>Always check the VIN and the mileage.</strong> Long numbers are the easiest to misread; they are marked on the form for a second look.</li>
        <li><strong>The price</strong> is filled in as the Cash Deal price only when you choose "Cash Deal". You can still change it before saving.</li>
        <li><strong>The description</strong> is written fresh in Momentum's words from the vehicle's facts — no mileage, condition or extras are invented. Untick the box to keep the partner's wording instead (their contact details, links, finance offers and stock numbers are still taken out).</li>
        <li><strong>Vehicle photos</strong>: select them all at once — the first one is the cover. They can also be added later on the vehicle form. A logo printed on a partner's photo is not removed, so use clean photos.</li>
        <li><strong>One vehicle at a time.</strong> For a whole list, use <a href="<?= url('admin/import-csv.php') ?>">Spreadsheet</a>.</li>
    </ul>
</div>

<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
