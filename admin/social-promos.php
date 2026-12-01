<?php
/**
 * Admin → Marketing → Promo pictures. Momentum's own posters, uploaded in one go and posted in the
 * daily schedule (two of the twelve slots — see includes/social-promos.php): a queue that can be
 * reordered, paused, captioned, posted now or deleted.
 */
require_once dirname(__DIR__) . '/config.php';
require_admin();

if (!has_tables('social_promos')) {
    $admin_title = 'Promo pictures';
    $admin_nav = 'promos';
    require APP_ROOT . '/includes/admin-header.php';
    echo database_update_notice('Promo pictures');
    require APP_ROOT . '/includes/admin-footer.php';
    exit;
}

$pdo = db();
// The weekly results card (includes/weekly-results.php).
if (input('results_png') !== '') {
    $png = weekly_results_image(input('prices') === '1');
    if (!$png) {
        http_response_code(500);
        exit('The server cannot draw pictures (GD with FreeType is needed).');
    }
    header('Content-Type: image/png');
    if (input('download') !== '') {
        header('Content-Disposition: attachment; filename="momentum-results-' . date('Y-m-d') . '.png"');
    }
    readfile($png);
    exit;
}
if (is_post() && input('action') === 'results_queue') {
    require_csrf();
    set_setting('results_prices', input('prices') === '1' ? '1' : '0');
    $png = weekly_results_image(input('prices') === '1');
    $error = '';
    $saved = $png ? promo_save_image($png, 'Weekly results', $error) : null;
    if ($saved) {
        promo_add([$saved], weekly_results_text(input('prices') === '1'));
        flash('success', 'The weekly results card is in the posting queue below — it goes out in the next promo slot, or press Post now.');
    } else {
        flash('error', $error ?: 'The picture could not be made on this server.');
    }
    redirect(url('admin/social-promos.php'));
}

if (is_post()) {
    require_csrf();
    $action = input('action');
    $id = (int) input('id');

    if ($action === 'upload') {
        @set_time_limit(300);
        $files = $_FILES['pictures'] ?? null;
        $urls = $problems = [];
        foreach ((array) ($files['tmp_name'] ?? []) as $i => $tmp) {
            $name = (string) ($files['name'][$i] ?? 'picture');
            if (($files['error'][$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($tmp) || ($files['size'][$i] ?? 0) > 15 * 1024 * 1024) {
                $problems[] = $name . ' did not upload';
                continue;
            }
            $error = '';
            $url = promo_save_image($tmp, $name, $error);
            if ($url) {
                $urls[] = $url;
            } else {
                $problems[] = $error;
            }
        }
        if ($urls) {
            promo_add($urls, input('caption'));
            flash('success', count($urls) . ' picture(s) added to the queue — they go out at ' . implode(' and ', array_keys(array_filter(SOCIAL_SCHEDULE, static fn($k) => $k === 'promo'))) . ' each day.');
        }
        if ($problems || !$urls) {
            flash('error', $problems ? implode('; ', array_slice($problems, 0, 5)) : 'Choose the pictures to upload first.');
        }
    } elseif ($action === 'caption' && $id) {
        $pdo->prepare('UPDATE social_promos SET caption = ? WHERE id = ?')->execute([trim(input('caption')) ?: null, $id]);
        flash('success', 'Caption saved.');
    } elseif ($action === 'post_now' && $id) {
        job_queue('promo_post', ['id' => $id], 'Post promo picture #' . $id);
        flash('success', job_queued_message('posting this promo picture'));
    } elseif (in_array($action, ['up', 'down'], true) && $id) {
        // Swap places with the neighbour in the queue.
        $me = $pdo->query('SELECT id, position FROM social_promos WHERE id = ' . $id)->fetch();
        $other = $me ? $pdo->query("SELECT id, position FROM social_promos WHERE status = 'queued' AND position "
            . ($action === 'up' ? '< ' . (int) $me['position'] . ' ORDER BY position DESC' : '> ' . (int) $me['position'] . ' ORDER BY position')
            . ' LIMIT 1')->fetch() : null;
        if ($other) {
            $pdo->prepare('UPDATE social_promos SET position = ? WHERE id = ?')->execute([(int) $other['position'], (int) $me['id']]);
            $pdo->prepare('UPDATE social_promos SET position = ? WHERE id = ?')->execute([(int) $me['position'], (int) $other['id']]);
        }
    } elseif ($action === 'pause' && $id) {
        $pdo->prepare("UPDATE social_promos SET status = 'paused' WHERE id = ?")->execute([$id]);
    } elseif (in_array($action, ['resume', 'requeue'], true) && $id) {
        $last = (int) $pdo->query('SELECT COALESCE(MAX(position), 0) FROM social_promos')->fetchColumn();
        $pdo->prepare("UPDATE social_promos SET status = 'queued', position = ? WHERE id = ?")->execute([$last + 1, $id]);
        flash('success', 'Back in the queue, at the end.');
    } elseif ($action === 'delete' && $id) {
        $pdo->prepare('DELETE FROM social_promos WHERE id = ?')->execute([$id]);
        flash('success', 'Picture deleted.');
    } elseif ($action === 'settings') {
        set_setting('promo_repeat', input('promo_repeat') !== '' ? '1' : '0');
        flash('success', 'Saved.');
    }
    redirect(url('admin/social-promos.php') . ($id ? '#promo-' . $id : ''));
}

$promos = $pdo->query("SELECT * FROM social_promos ORDER BY FIELD(status, 'queued', 'paused', 'posted'), position, posted_at DESC, id")->fetchAll();
$queued = array_values(array_filter($promos, static fn($p) => $p['status'] === 'queued'));
$slots = array_keys(array_filter(SOCIAL_SCHEDULE, static fn($k) => $k === 'promo'));
$repeat = setting('promo_repeat', '1') === '1';
$next = promo_next();

$admin_title = 'Promo pictures';
$admin_nav = 'promos';
require APP_ROOT . '/includes/admin-header.php';
$resultsPrices = (input('_') !== '' || input('prices') !== '') ? input('prices') === '1' : setting('results_prices', sold_prices_visible() ? '1' : '0') === '1';
$resultsData = weekly_results_data();
?>
<div class="admin-card results-card" id="results">
    <div class="results-card-img">
        <img src="<?= url('admin/social-promos.php', ['results_png' => 1, 'prices' => $resultsPrices ? 1 : 0, 'v' => date('YmdH')]) ?>" alt="This week's results card" loading="lazy">
    </div>
    <div class="stack">
        <h2 class="mb-0"><i class="fa-solid fa-trophy"></i> Weekly results card</h2>
        <p class="help mb-0">Real results are the most convincing post an auction can make. Post it every Monday: WhatsApp status, buy-and-sell groups,
            the WhatsApp channel, Facebook and Instagram. Careers candidates get it on their dashboard too.</p>
        <p class="mb-0"><strong><?= $resultsData['sold_count'] ?></strong> sold in the last 7 days · <strong><?= $resultsData['buy_now'] ?></strong> to buy now · <strong><?= $resultsData['open'] ?></strong> on auction</p>
        <form method="get" class="toolbar" style="gap:.5rem"><label class="check"><input type="checkbox" name="prices" value="1"<?= $resultsPrices ? ' checked' : '' ?> onchange="this.form.submit()"> Show the sold prices</label><input type="hidden" name="_" value="1"></form>
        <textarea class="textarea" rows="9" readonly id="resultsText"><?= e(weekly_results_text($resultsPrices)) ?></textarea>
        <div class="toolbar" style="gap:.4rem;flex-wrap:wrap">
            <button class="btn btn-outline btn-sm" type="button" data-copy="<?= e(weekly_results_text($resultsPrices)) ?>"><i class="fa-solid fa-copy"></i> Copy text</button>
            <a class="btn btn-whatsapp btn-sm" target="_blank" rel="noopener" href="https://wa.me/?text=<?= rawurlencode(weekly_results_text($resultsPrices)) ?>"><i class="fa-brands fa-whatsapp"></i> WhatsApp</a>
            <a class="btn btn-outline btn-sm" href="<?= url('admin/social-promos.php', ['results_png' => 1, 'prices' => $resultsPrices ? 1 : 0, 'download' => 1]) ?>"><i class="fa-solid fa-download"></i> Download picture</a>
            <form method="post" class="inline-form"><?= csrf_field() ?><input type="hidden" name="action" value="results_queue"><input type="hidden" name="prices" value="<?= $resultsPrices ? 1 : 0 ?>">
                <button class="btn btn-brand btn-sm" type="submit"><i class="fa-solid fa-calendar-plus"></i> Add to the posting queue</button></form>
        </div>
    </div>
</div>
<?php
?>

<div class="stat-cards">
    <div class="stat-card"><div class="num"><?= count($queued) ?></div><div class="label">Waiting in the queue</div></div>
    <div class="stat-card"><div class="num" style="font-size:1.4rem"><?= e(implode(' & ', $slots)) ?></div><div class="label">Posted every day at</div></div>
    <div class="stat-card"><div class="num"><?= count(array_filter($promos, static fn($p) => $p['status'] === 'posted')) ?></div><div class="label">Already posted</div></div>
</div>

<form method="post" enctype="multipart/form-data" class="admin-card">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="upload">
    <h2>Add pictures</h2>
    <p class="help">Your posters — "SOLD" with a client review, Pre-Auction offers, auction dates. Choose as many as you like; they join the queue in this order
        and go to <strong>Facebook, Instagram and Telegram</strong> at <?= e(implode(' and ', $slots)) ?> each day (two of the twelve daily posts).
        Make sure what a poster says is true — a real sale, a real client who agreed to be quoted.</p>
    <label class="file-drop">
        <i class="fa-solid fa-images"></i>
        <div><strong>Choose pictures</strong> — JPG, PNG or WebP, up to 15 MB each</div>
        <div class="help" data-file-count></div>
        <input type="file" name="pictures[]" accept="image/jpeg,image/png,image/webp" multiple required>
    </label>
    <div class="field mt-1"><label for="caption">Caption for these pictures <span class="help">(optional — you can change each one later)</span></label>
        <textarea class="textarea" id="caption" name="caption" rows="2" placeholder="e.g. Another happy client! 🎉 This Hilux found its new home through Momentum Auctions."></textarea></div>
    <button class="btn btn-brand mt-1" type="submit"><i class="fa-solid fa-upload"></i> Add to the queue</button>
</form>

<?php if ($promos): ?>
<div class="admin-card">
    <div class="row" style="justify-content:space-between;gap:8px;flex-wrap:wrap;align-items:center">
        <h2 class="mb-0">The queue</h2>
        <?php if ($next): ?><span class="help">Next out: picture #<?= (int) $next['id'] ?></span><?php endif; ?>
    </div>
    <div class="promo-grid mt-1">
        <?php foreach ($promos as $p): $place = array_search($p, $queued, true); ?>
            <article class="promo-card<?= $p['status'] !== 'queued' ? ' is-' . e($p['status']) : '' ?>" id="promo-<?= (int) $p['id'] ?>">
                <a class="promo-photo" href="<?= e($p['image_url']) ?>" target="_blank" rel="noopener"><img src="<?= e($p['image_url']) ?>" alt="Promo picture <?= (int) $p['id'] ?>" loading="lazy"></a>
                <div class="promo-body">
                    <span class="status-tag <?= ['queued' => 'green', 'paused' => 'yellow', 'posted' => ''][$p['status']] ?? '' ?>">
                        <?= $p['status'] === 'queued' ? 'Queued · #' . ($place + 1) . ' in line' : ($p['status'] === 'paused' ? 'Paused' : 'Posted ' . e(format_datetime($p['posted_at'], 'j M H:i')) . ($p['post_count'] > 1 ? ' (' . (int) $p['post_count'] . '×)' : '')) ?>
                    </span>
                    <form method="post">
                        <?= csrf_field() ?>
                        <input type="hidden" name="id" value="<?= (int) $p['id'] ?>">
                        <textarea class="textarea" name="caption" rows="3" placeholder="No caption — Momentum's line is used"><?= e((string) $p['caption']) ?></textarea>
                        <div class="promo-actions">
                            <button class="btn btn-outline btn-sm" type="submit" name="action" value="caption"><i class="fa-solid fa-floppy-disk"></i> Save caption</button>
                            <button class="btn btn-brand btn-sm" type="submit" name="action" value="post_now" data-confirm="Post this picture now to Facebook, Instagram and Telegram?"><i class="fa-solid fa-paper-plane"></i> Post now</button>
                            <?php if ($p['status'] === 'queued'): ?>
                                <button class="btn btn-outline btn-sm" type="submit" name="action" value="up" aria-label="Earlier"><i class="fa-solid fa-arrow-up"></i></button>
                                <button class="btn btn-outline btn-sm" type="submit" name="action" value="down" aria-label="Later"><i class="fa-solid fa-arrow-down"></i></button>
                                <button class="btn btn-outline btn-sm" type="submit" name="action" value="pause"><i class="fa-solid fa-pause"></i> Pause</button>
                            <?php elseif ($p['status'] === 'paused'): ?>
                                <button class="btn btn-outline btn-sm" type="submit" name="action" value="resume"><i class="fa-solid fa-play"></i> Back in queue</button>
                            <?php else: ?>
                                <button class="btn btn-outline btn-sm" type="submit" name="action" value="requeue"><i class="fa-solid fa-rotate"></i> Queue again</button>
                            <?php endif; ?>
                            <button class="btn btn-outline btn-sm" type="submit" name="action" value="delete" data-confirm="Delete this picture from the queue?" aria-label="Delete"><i class="fa-solid fa-trash"></i></button>
                        </div>
                    </form>
                </div>
            </article>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>

<form method="post" class="admin-card">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="settings">
    <label class="check"><input type="checkbox" name="promo_repeat" value="1"<?= $repeat ? ' checked' : '' ?>>
        When the queue is empty, post them again — the one posted longest ago, never twice within <?= PROMO_REPEAT_DAYS ?> days</label>
    <p class="help mb-0">Off: with nothing queued, those two slots post a lot of the day instead.</p>
    <button class="btn btn-outline btn-sm mt-1" type="submit">Save</button>
</form>

<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
