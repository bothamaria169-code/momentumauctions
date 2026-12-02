<?php
/**
 * Admin → Descriptions assistant: stock with thin descriptions or empty details, a written
 * suggestion for each, and one button to save the ticked ones. See includes/vehicle-writer.php.
 */
require_once dirname(__DIR__) . '/config.php';
require_admin();

$back = url('admin/descriptions.php') . (input('id') !== '' ? '?id=' . (int) input('id') : '');
$suggestions = writer_suggestions();
/** The lots to work on; a lot opened from its edit page is included even when it has no gaps. */
$pool = static function (): array {
    $list = writer_candidates(1000);
    // Every unsold lot gets a sales description, not only the thin ones.
    $have = array_map(static fn($c) => (int) $c['lot']['id'], $list);
    foreach (writer_all_unsold() as $c) {
        if (!in_array((int) $c['lot']['id'], $have, true)) {
            $list[] = $c;
        }
    }
    $have = array_map(static fn($c) => (int) $c['lot']['id'], $list);
    foreach (array_diff(array_map('intval', array_keys(writer_suggestions())), $have) as $sid) {
        if ($v = find_vehicle(null, $sid)) {   // a suggestion asked for on a lot with nothing missing
            $list[] = ['lot' => $v, 'gaps' => ['fill' => ['description' => 'Rewrite on request'], 'you' => []]];
        }
    }
    $want = (int) (input('id') ?: input('rewrite'));
    if ($want && !array_filter($list, static fn($c) => (int) $c['lot']['id'] === $want) && ($v = find_vehicle(null, $want))) {
        $list[] = ['lot' => $v, 'gaps' => ['fill' => ['description' => 'Rewrite on request'], 'you' => []]];
    }
    return $list;
};

if (is_post()) {
    require_csrf();
    @set_time_limit(180);
    if (input('write_next') !== '') {
        // "Write all": the page calls this again and again, one lot per call, so nothing times out.
        $next = null;
        $left = 0;
        foreach ($pool() as $c) {
            if (!isset($suggestions[(int) $c['lot']['id']]) && $c['gaps']['fill']) {
                $next ??= $c;
                $left++;
            }
        }
        header('Content-Type: application/json');
        if (!$next) {
            echo json_encode(['left' => 0]);
            exit;
        }
        $error = '';
        $s = writer_suggest($next['lot'], $error);
        if ($error !== '' && preg_match('~429|rate.?limit|too many|quota|tokens per~i', $error)) {
            // The AI is busy: wait and try this lot again rather than saving the plain built-in text.
            echo json_encode(['left' => $left, 'retry' => true, 'wait' => 20, 'error' => mb_substr($error, 0, 160)]);
            exit;
        }
        writer_suggestion_put((int) $next['lot']['id'], $s);
        if (!isset(writer_suggestions()[(int) $next['lot']['id']])) {
            echo json_encode(['left' => 0, 'stop' => true, 'error' => 'The suggestion could not be saved — stopped so nothing is written twice.']);
            exit;
        }
        echo json_encode(['left' => $left - 1, 'title' => vehicle_title($next['lot']), 'by' => $s['by'] ?? '', 'error' => $error !== '' ? mb_substr($error, 0, 160) : '']);
        exit;
    }
    if (input('write') !== '' || input('rewrite') !== '') {
        // Write suggestions: one lot ("Rewrite"), or the next batch without one.
        $only = (int) input('rewrite');
        $batch = groq_ready() ? 8 : 200;
        $done = 0;
        $errors = [];
        foreach ($pool() as $c) {
            $id = (int) $c['lot']['id'];
            if ($only ? $id !== $only : (isset($suggestions[$id]) || !$c['gaps']['fill'])) {
                continue;
            }
            $error = '';
            $suggestions[$id] = writer_suggest($c['lot'], $error);
            if ($error !== '') {
                $errors[$error] = true;
            }
            writer_suggestions_save($suggestions);   // keep what's written if the page times out
            if (++$done >= $batch) {
                break;
            }
        }
        flash($done ? 'success' : 'info', $done ? $done . ' suggestion(s) written — read them, change what you like, tick and save.'
            . ($errors ? ' Some used the built-in writer because the AI said: ' . implode('; ', array_keys($errors)) : '')
            : 'Nothing new to write — every lot that needs one already has a suggestion below.');
        redirect($back);
    }
    if (input('save') !== '' || input('save_one') !== '' || input('save_all') !== '') {
        $rows = (array) ($_POST['s'] ?? []);
        $one = (int) input('save_one');
        $all = input('save_all') !== '';
        $saved = 0;
        foreach ($rows as $id => $row) {
            $id = (int) $id;
            if (($one ? $id !== $one : (!$all && empty($row['tick']))) || trim((string) ($row['description'] ?? '')) === '') {
                continue;
            }
            if (writer_apply($id, (string) $row['description'], (array) ($row['fields'] ?? []), writer_parse_highlights((string) ($row['highlights'] ?? '')))) {
                unset($suggestions[$id]);
                $saved++;
            }
        }
        writer_suggestions_save($suggestions);
        flash($saved ? 'success' : 'error', $saved ? $saved . ' lot(s) updated on the site.' : 'Tick the suggestions to save first.');
        redirect($back);
    }
    if (input('discard') !== '') {
        unset($suggestions[(int) input('discard')]);
        writer_suggestions_save($suggestions);
        flash('info', 'Suggestion discarded.');
        redirect($back);
    }
}

$candidates = $pool();
if (input('id') !== '') {
    $candidates = array_values(array_filter($candidates, static fn($c) => (int) $c['lot']['id'] === (int) input('id')));
}
$withSuggestion = array_values(array_filter($candidates, static fn($c) => isset($suggestions[(int) $c['lot']['id']])));
$toWrite = array_values(array_filter($candidates, static fn($c) => !isset($suggestions[(int) $c['lot']['id']]) && $c['gaps']['fill']));
$needYou = array_values(array_filter($candidates, static fn($c) => !isset($suggestions[(int) $c['lot']['id']]) && !$c['gaps']['fill']));
$fieldLabels = ['fuel_type' => 'Fuel', 'transmission' => 'Gearbox', 'body_type' => 'Body type'];

$admin_title = 'Descriptions assistant';
$admin_nav = 'writer';
require APP_ROOT . '/includes/admin-header.php';
?>
<div class="admin-card">
    <h2 style="margin-top:0"><i class="fa-solid fa-wand-magic-sparkles"></i> Better descriptions, missing details filled</h2>
    <p class="text-muted" style="margin-bottom:.6rem">The assistant writes a description for each lot and fills fuel, gearbox and body type from the model name.
        It keeps what you already wrote and never makes up mileage, colour, condition or history — those are listed for you to add.
        Nothing changes on the site until you tick and save.</p>
    <p class="text-muted" style="font-size:.9rem;margin:0 0 .8rem">
        <?php if (groq_ready()): ?><i class="fa-solid fa-circle-check" style="color:var(--success,#1a7f37)"></i> Writing with AI (Groq, set up under <a href="<?= url('admin/social.php') ?>">Social media</a>). <strong>Write all</strong> works through every lot one by one — keep this page open until it finishes.
        <?php else: ?><i class="fa-solid fa-circle-info"></i> Using the built-in writer. For richer wording, add a free Groq key under <a href="<?= url('admin/social.php') ?>">Social media</a>.<?php endif; ?>
    </p>
    <div class="toolbar" style="gap:.6rem;flex-wrap:wrap">
        <span><strong><?= count($toWrite) ?></strong> to write · <strong><?= count($withSuggestion) ?></strong> ready to check · <strong><?= count($needYou) ?></strong> need details from you</span>
        <?php if ($toWrite): ?>
        <?php if (count($toWrite) > 1 && input('id') === ''): ?>
        <?php $half = (int) ceil(count($toWrite) / 2); ?>
        <button class="btn btn-brand" type="button" data-write-all="<?= $half ?>" style="margin-left:auto"><i class="fa-solid fa-wand-magic-sparkles"></i> Write half today (<?= $half ?>)</button>
        <button class="btn btn-outline" type="button" data-write-all="<?= count($toWrite) ?>"><i class="fa-solid fa-wand-magic-sparkles"></i> Write all <?= count($toWrite) ?></button>
        <span id="writeAllStatus" class="help" style="flex-basis:100%"></span>
        <?php endif; ?>
        <form method="post"<?= count($toWrite) > 1 && input('id') === '' ? '' : ' style="margin-left:auto"' ?>><?= csrf_field() ?><input type="hidden" name="id" value="<?= e(input('id')) ?>">
            <button class="btn btn-outline" type="submit" name="write" value="1" data-busy="Writing…"><i class="fa-solid fa-pen-nib"></i> Write <?= groq_ready() ? min(8, count($toWrite)) : count($toWrite) ?> now</button>
        </form>
        <?php endif; ?>
    </div>
</div>

<?php if ($withSuggestion): ?>
<form method="post" class="writer-list">
    <?= csrf_field() ?>
    <div class="toolbar" style="margin:1rem 0 .5rem;gap:.6rem;flex-wrap:wrap">
        <label class="check"><input type="checkbox" data-tick-all> Tick all</label>
        <button class="btn btn-outline" type="submit" name="save" value="1" style="margin-left:auto"><i class="fa-solid fa-floppy-disk"></i> Save ticked to the site</button>
        <button class="btn btn-brand" type="submit" name="save_all" value="1" data-confirm="Approve and save all <?= count($withSuggestion) ?> suggestions to the site, as they are shown (with your edits)?"><i class="fa-solid fa-check-double"></i> Approve all <?= count($withSuggestion) ?></button>
    </div>
    <?php foreach ($withSuggestion as $c): $v = $c['lot']; $id = (int) $v['id']; $s = $suggestions[$id]; ?>
    <div class="admin-card writer-card">
        <div class="writer-head">
            <?php if (!empty($v['cover'])): ?><img src="<?= e(media($v['cover'])) ?>" alt="" loading="lazy"><?php else: ?><span class="writer-nophoto"><i class="fa-solid fa-car-side"></i></span><?php endif; ?>
            <div style="min-width:0">
                <label class="check" style="font-weight:700"><input type="checkbox" name="s[<?= $id ?>][tick]" value="1" data-tick> <?= e(vehicle_title($v)) ?></label>
                <div class="text-muted" style="font-size:.85rem"><?= e($v['stock_code'] ?: 'No stock no.') ?> · <?= e(nice_label($v['status'])) ?> · written by <?= e($s['by'] ?? 'assistant') ?> <?= e($s['at'] ?? '') ?>
                    · <a href="<?= url('admin/vehicle-edit.php?id=' . $id) ?>">Edit lot</a> · <a href="<?= url('vehicle.php?slug=' . rawurlencode((string) $v['slug'])) ?>" target="_blank" rel="noopener">View</a></div>
                <div class="writer-chips">
                    <?php foreach ($c['gaps']['fill'] as $label): ?><span class="chip"><?= e($label) ?></span><?php endforeach; ?>
                    <?php foreach ($c['gaps']['you'] as $label): ?><span class="chip chip-warn"><?= e($label) ?> — add yourself</span><?php endforeach; ?>
                </div>
            </div>
        </div>
        <?php if (trim((string) $v['description']) !== ''): ?>
        <details class="writer-old"><summary>Current description</summary><p><?= nl2br(e(dealer_text_clean((string) $v['description']))) ?></p></details>
        <?php endif; ?>
        <div class="field field-full"><label for="d<?= $id ?>">Suggested description</label>
            <textarea class="textarea" id="d<?= $id ?>" name="s[<?= $id ?>][description]" rows="7"><?= e($s['description']) ?></textarea></div>
        <div class="writer-fields">
            <?php foreach ($fieldLabels as $f => $label): if (trim((string) ($v[$f] ?? '')) !== '') { continue; } ?>
            <div class="field"><label for="f<?= $f . $id ?>"><?= $label ?></label>
                <input class="input" id="f<?= $f . $id ?>" name="s[<?= $id ?>][fields][<?= $f ?>]" value="<?= e($s['fields'][$f] ?? '') ?>" placeholder="leave empty if unsure"></div>
            <?php endforeach; ?>
        </div>
        <?php if (!empty($s['highlights'])): ?>
        <div class="field field-full"><label for="h<?= $id ?>">Highlights to add</label>
            <textarea class="textarea" id="h<?= $id ?>" name="s[<?= $id ?>][highlights]" rows="3"><?= e(implode("\n", array_map(static fn($h) => $h[0] . ': ' . $h[1], $s['highlights']))) ?></textarea>
            <span class="help">One "Label: value" per line. Delete any line you are not sure of.</span></div>
        <?php endif; ?>
        <div class="toolbar" style="gap:.5rem;flex-wrap:wrap">
            <button class="btn btn-brand btn-sm" type="submit" name="save_one" value="<?= $id ?>"><i class="fa-solid fa-check"></i> Save this one</button>
            <button class="btn btn-outline btn-sm" type="submit" name="rewrite" value="<?= $id ?>" formnovalidate><i class="fa-solid fa-rotate"></i> Write again</button>
            <button class="btn btn-outline btn-sm" type="submit" name="discard" value="<?= $id ?>"><i class="fa-solid fa-xmark"></i> Discard</button>
        </div>
    </div>
    <?php endforeach; ?>
    <div class="toolbar" style="margin-top:.5rem"><button class="btn btn-brand" type="submit" name="save" value="1" style="margin-left:auto"><i class="fa-solid fa-floppy-disk"></i> Save ticked to the site</button></div>
</form>
<?php endif; ?>

<?php if ($toWrite): ?>
<div class="admin-card mt-2">
    <h3 style="margin-top:0">Waiting for a suggestion (<?= count($toWrite) ?>)</h3>
    <ul class="writer-plain">
        <?php foreach (array_slice($toWrite, 0, 60) as $c): $v = $c['lot']; ?>
        <li><a href="<?= url('admin/vehicle-edit.php?id=' . (int) $v['id']) ?>"><?= e(vehicle_title($v)) ?></a>
            <span class="text-muted">— <?= e(implode(', ', array_merge(array_values($c['gaps']['fill']), array_map(static fn($l) => $l . ' missing', array_values($c['gaps']['you']))))) ?></span></li>
        <?php endforeach; ?>
    </ul>
</div>
<?php endif; ?>

<?php if ($needYou): ?>
<div class="admin-card mt-2">
    <h3 style="margin-top:0">Only you can fill these (<?= count($needYou) ?>)</h3>
    <p class="text-muted">The description is fine; these details are missing. Open the lot and add them.</p>
    <ul class="writer-plain">
        <?php foreach (array_slice($needYou, 0, 80) as $c): $v = $c['lot']; ?>
        <li><a href="<?= url('admin/vehicle-edit.php?id=' . (int) $v['id']) ?>"><?= e(vehicle_title($v)) ?></a>
            <span class="text-muted">— <?= e(implode(', ', array_values($c['gaps']['you']))) ?></span></li>
        <?php endforeach; ?>
    </ul>
</div>
<?php endif; ?>

<?php if (!$candidates): ?>
<div class="admin-card mt-2"><p style="margin:0"><i class="fa-solid fa-circle-check"></i> Every lot on auction and upcoming has a full description and its details. Nice.</p></div>
<?php endif; ?>

<script>
(function () {
    var st = document.getElementById('writeAllStatus');
    document.querySelectorAll('[data-write-all]').forEach(function (wb) {
        wb.addEventListener('click', function () {
            var total = +wb.dataset.writeAll, written = 0, stop = false, token = document.querySelector('input[name=_token]').value;
            document.querySelectorAll('[data-write-all]').forEach(function (x) { x.disabled = true; });
            window.addEventListener('beforeunload', function (e) { if (!stop) { e.preventDefault(); e.returnValue = ''; } });
            function step() {
                var body = new FormData(); body.append('_token', token); body.append('write_next', '1');
                fetch(location.href, { method: 'POST', body: body, credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (d) {
                    if (d.retry) {
                        st.textContent = 'The AI is busy — waiting ' + d.wait + ' seconds, then carrying on (' + written + ' of ' + total + ' written).';
                        setTimeout(step, d.wait * 1000); return;
                    }
                    if (d.stop) { stop = true; st.textContent = d.error + ' (' + written + ' written).'; wb.disabled = false; return; }
                    if (d.title) { written++; }
                    if (written >= total && d.left > 0) { stop = true; st.textContent = written + ' written — the rest (' + d.left + ') are for tomorrow. Loading them for you to check.'; location.reload(); return; }
                    st.textContent = d.left > 0 ? 'Writing… ' + written + ' of ' + total + ' done' + (d.title ? ' (last: ' + d.title + ')' : '') + '. Keep this page open.' : 'All written — loading them for you to check.';
                    wb.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> ' + written + ' / ' + total;
                    if (d.left > 0) { setTimeout(step, 1500); } else { stop = true; location.reload(); }
                }).catch(function () {
                    st.textContent = 'Connection hiccup — trying again in 10 seconds (' + written + ' of ' + total + ' written).';
                    setTimeout(step, 10000);
                });
            }
            step();
        });
    });
    var all = document.querySelector('[data-tick-all]');
    if (all) { all.addEventListener('change', function () { document.querySelectorAll('[data-tick]').forEach(function (b) { b.checked = all.checked; }); }); }
    document.querySelectorAll('[data-busy]').forEach(function (btn) {
        btn.form.addEventListener('submit', function () { setTimeout(function () { btn.disabled = true; btn.textContent = btn.getAttribute('data-busy'); }, 0); });
    });
})();
</script>
<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
