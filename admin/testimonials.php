<?php
/**
 * Admin → Testimonials. Reviews sent from the website arrive here as "pending" and are
 * only public once published. Admins can also write one in themselves.
 */
require_once dirname(__DIR__) . '/config.php';
require_admin();

if (!has_tables('testimonials')) {
    $admin_title = 'Testimonials';
    $admin_nav = 'testimonials';
    require APP_ROOT . '/includes/admin-header.php';
    echo database_update_notice('Testimonials');
    require APP_ROOT . '/includes/admin-footer.php';
    exit;
}

$pdo = db();

if (is_post()) {
    require_csrf();
    $id = (int) input('id');
    $action = input('action');

    // ── Google reviews ──
    if ($action === 'google_save') {
        $link = trim(input('google_review_link'));
        if ($link !== '' && !preg_match('~^https://~i', $link)) {
            flash('error', 'The review link should start with https:// — copy it from Google Business Profile → Ask for reviews.');
            redirect(url('admin/testimonials.php') . '#google');
        }
        set_setting('google_review_link', mb_substr($link, 0, 300));
        if (input('clear_google_key') !== '') {
            set_setting('google_places_api_key', '');
        } elseif (trim((string) ($_POST['google_places_api_key'] ?? '')) !== '') {
            set_setting('google_places_api_key', mb_substr(trim((string) $_POST['google_places_api_key']), 0, 120));
        }
        // A review link of the …?placeid=… kind names the business, so no search is needed.
        if (($placeId = google_place_id_from_link($link)) !== '') {
            set_setting('google_place_id', $placeId);
        }
        if (google_reviews_key() !== '' && setting('google_place_id') !== '') {
            $result = google_reviews_refresh();
            flash($result['ok'] ? 'success' : 'error', $result['ok'] ? 'Saved, and the Google reviews are in.' : 'Saved, but ' . $result['error']);
        } else {
            flash('success', google_reviews_key() === '' ? 'Saved. Add the API key next.' : 'Saved. Now press Find my business.');
        }
        redirect(url('admin/testimonials.php') . '#google');
    }
    if ($action === 'google_find') {
        $found = google_places_search(input('google_query') ?: SITE_NAME);
        if (!$found['ok'] || !$found['places']) {
            flash('error', $found['error'] ?: 'Google found no business by that name. Try the name exactly as it shows on Google Maps, with the town.');
            redirect(url('admin/testimonials.php') . '#google');
        }
        $_SESSION['google_places_found'] = $found['places'];
        redirect(url('admin/testimonials.php') . '#google');
    }
    if ($action === 'google_pick') {
        $placeId = (string) input('place_id');
        if (!preg_match('~^[A-Za-z0-9_-]{10,}$~', $placeId)) {
            flash('error', 'That business could not be chosen. Please search again.');
            redirect(url('admin/testimonials.php') . '#google');
        }
        unset($_SESSION['google_places_found']);
        set_setting('google_place_id', $placeId);
        $result = google_reviews_refresh();
        flash($result['ok'] ? 'success' : 'error', $result['ok'] ? 'Business chosen, and its Google reviews are in.' : $result['error']);
        redirect(url('admin/testimonials.php') . '#google');
    }
    if ($action === 'google_fetch') {
        $result = google_reviews_refresh();
        flash($result['ok'] ? 'success' : 'error', $result['ok'] ? 'Google reviews brought up to date.' : $result['error']);
        redirect(url('admin/testimonials.php') . '#google');
    }

    if ($action === 'save') {
        $fields = [
            'name'     => mb_substr(input('name'), 0, 120) ?: 'Anonymous',
            'location' => mb_substr(input('location'), 0, 120) ?: null,
            'bought'   => mb_substr(input('bought'), 0, 150) ?: null,
            'rating'   => max(1, min(5, (int) input('rating', '5'))),
            'quote'    => mb_substr(input('quote'), 0, 2000),
            'status'   => in_array(input('status'), ['pending', 'published', 'hidden'], true) ? input('status') : 'published',
            'featured' => input('featured') !== '' ? 1 : 0,
        ];
        $photo = null;
        if (!empty($_FILES['photo']['name'])) {
            $photo = store_uploaded_image($_FILES['photo'], 'uploads/testimonials');
            if ($photo === null) {
                flash('error', 'That photo could not be used — upload a JPG, PNG or WebP under 12 MB.');
                redirect(url('admin/testimonials.php', $id > 0 ? ['edit' => $id] : []));
            }
        }
        if (trim($fields['quote']) === '') {
            flash('error', 'A review needs some words in it.');
        } elseif ($id > 0) {
            $pdo->prepare('UPDATE testimonials SET name = ?, location = ?, bought = ?, rating = ?, quote = ?, status = ?,
                featured = ?, published_at = CASE WHEN ? = \'published\' AND published_at IS NULL THEN NOW() ELSE published_at END
                WHERE id = ?')->execute([...array_values($fields), $fields['status'], $id]);
            if ($photo !== null || input('remove_photo') !== '') {
                $pdo->prepare('UPDATE testimonials SET photo = ? WHERE id = ?')->execute([$photo['path'] ?? null, $id]);
            }
            flash('success', 'Review updated.');
        } else {
            $pdo->prepare('INSERT INTO testimonials (name, location, bought, rating, quote, status, featured, published_at, photo)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([...array_values($fields), $fields['status'] === 'published' ? date('Y-m-d H:i:s') : null, $photo['path'] ?? null]);
            flash('success', 'Review added.');
        }
        redirect(url('admin/testimonials.php'));
    }

    if ($action === 'publish_pending') {
        $done = $pdo->exec("UPDATE testimonials SET status = 'published', published_at = COALESCE(published_at, NOW()) WHERE status = 'pending'");
        flash('success', $done . ' review' . ($done === 1 ? '' : 's') . ' published — now live on the site.');
        redirect(url('admin/testimonials.php'));
    }

    if ($id > 0) {
        match ($action) {
            'publish' => $pdo->prepare("UPDATE testimonials SET status = 'published',
                    published_at = COALESCE(published_at, NOW()) WHERE id = ?")->execute([$id]),
            'hide'     => $pdo->prepare("UPDATE testimonials SET status = 'hidden' WHERE id = ?")->execute([$id]),
            'feature'  => $pdo->prepare('UPDATE testimonials SET featured = 1 WHERE id = ?')->execute([$id]),
            'unfeature' => $pdo->prepare('UPDATE testimonials SET featured = 0 WHERE id = ?')->execute([$id]),
            'delete'   => $pdo->prepare('DELETE FROM testimonials WHERE id = ?')->execute([$id]),
            default    => null,
        };
        flash('success', match ($action) {
            'publish'   => 'Review published — it is now live on the site.',
            'hide'      => 'Review hidden from the site.',
            'feature'   => 'Review pinned to the top.',
            'unfeature' => 'Review unpinned.',
            'delete'    => 'Review deleted.',
            default     => 'Nothing to do.',
        });
    }
    redirect(url('admin/testimonials.php', ['status' => input('status_filter')]));
}

$filter = in_array(input('status'), ['pending', 'published', 'hidden'], true) ? input('status') : 'all';
$rows = testimonials(0, $filter);
$counts = ['pending' => 0, 'published' => 0, 'hidden' => 0];
foreach ($pdo->query('SELECT status, COUNT(*) n FROM testimonials GROUP BY status') as $row) {
    $counts[$row['status']] = (int) $row['n'];
}

$editing = null;
if ((int) input('edit') > 0) {
    $stmt = $pdo->prepare('SELECT * FROM testimonials WHERE id = ?');
    $stmt->execute([(int) input('edit')]);
    $editing = $stmt->fetch() ?: null;
}

$admin_title = 'Testimonials';
$admin_nav = 'testimonials';
require APP_ROOT . '/includes/admin-header.php';
$google = google_reviews();
$googleFound = $_SESSION['google_places_found'] ?? [];
$googleError = setting('google_reviews_error');
?>

<div class="admin-card" id="google">
    <div class="section-head" style="margin-bottom:.8rem">
        <h2 class="mb-0">Google reviews <?= $google ? '<span class="status-tag green">on</span>' : '<span class="status-tag">off</span>' ?></h2>
        <?php if ($google): ?><?= google_rating_badge($google) ?><?php endif; ?>
    </div>
    <p>Shows Momentum's Google star rating and latest Google reviews on the reviews page and the home page, with a
       <strong>Review us on Google</strong> button. They are refreshed once a day. Google hands out five reviews at most.</p>
    <?php if ($google): ?>
        <p class="help">Last brought in <?= e(date('j M Y H:i', (int) $google['fetched_at'])) ?> ·
           <?= count($google['reviews']) ?> review<?= count($google['reviews']) === 1 ? '' : 's' ?> shown on the site</p>
    <?php endif; ?>
    <?php if ($googleError !== ''): ?>
        <div class="flash flash-error" style="font-weight:400"><i class="fa-solid fa-triangle-exclamation"></i><div>Last try: <?= e($googleError) ?></div></div>
    <?php endif; ?>

    <form method="post" class="form-grid mt-1">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="google_save">
        <div class="field field-full">
            <label for="google_review_link">Review link</label>
            <input class="input" id="google_review_link" name="google_review_link" value="<?= e(setting('google_review_link')) ?>" placeholder="https://g.page/r/…/review">
            <span class="help">Google Business Profile → <em>Ask for reviews</em> (or <em>Read reviews → Get more reviews</em>) → copy the link.</span>
        </div>
        <div class="field field-full">
            <label for="google_places_api_key">Google API key</label>
            <input class="input" id="google_places_api_key" name="google_places_api_key" type="password" autocomplete="new-password" data-lpignore="true"
                   placeholder="<?= google_reviews_key() !== '' ? 'Saved — type to replace' : 'AIza…' ?>">
            <?php if (google_reviews_key() !== ''): ?><label class="check mt-1"><input type="checkbox" name="clear_google_key" value="1"> Remove the saved key</label><?php endif; ?>
        </div>
        <div class="field-full"><button class="btn btn-brand" type="submit"><i class="fa-solid fa-floppy-disk"></i> Save</button></div>
    </form>

    <?php if (google_reviews_key() !== ''): ?>
        <form method="post" class="mt-2" style="display:flex;gap:.5rem;flex-wrap:wrap;align-items:end">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="google_find">
            <div class="field" style="flex:1;min-width:220px;margin:0">
                <label for="google_query">Business <?= setting('google_place_id') !== '' ? '<span class="status-tag green">chosen</span>' : '' ?></label>
                <input class="input" id="google_query" name="google_query" value="<?= e($google['name'] ?? SITE_NAME) ?>">
            </div>
            <button class="btn btn-outline" type="submit"><i class="fa-solid fa-magnifying-glass"></i> Find my business</button>
        </form>
        <?php if ($googleFound): ?>
            <div class="table-wrap mt-1">
                <table class="table">
                    <thead><tr><th>Business on Google</th><th>Rating</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($googleFound as $place): ?>
                        <tr>
                            <td><strong><?= e($place['name']) ?></strong><br><span class="help"><?= e($place['address']) ?></span></td>
                            <td><?= $place['count'] > 0 ? e(number_format($place['rating'], 1)) . ' ★ (' . $place['count'] . ')' : '—' ?></td>
                            <td>
                                <form method="post" class="inline-form">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="google_pick">
                                    <input type="hidden" name="place_id" value="<?= e($place['id']) ?>">
                                    <button class="btn btn-brand btn-sm">This is us</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
        <?php if (setting('google_place_id') !== ''): ?>
            <form method="post" class="mt-1">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="google_fetch">
                <button class="btn btn-outline btn-sm" type="submit"><i class="fa-solid fa-rotate"></i> Bring the reviews in now</button>
            </form>
        <?php endif; ?>
    <?php endif; ?>

    <details class="mt-2">
        <summary><strong>How to get the API key (about 10 minutes)</strong></summary>
        <ol class="mb-0">
            <li>Go to <strong>console.cloud.google.com</strong>. Use the <em>Momentum Auctions</em> project (the one made for Login with Google) or create one.</li>
            <li><strong>Billing</strong>: link a billing account. Google asks for a card even though one look-up a day stays inside the free monthly allowance.</li>
            <li><strong>APIs &amp; Services → Library</strong> → search <em>Places API (New)</em> → <strong>Enable</strong>.</li>
            <li><strong>APIs &amp; Services → Credentials → Create credentials → API key</strong>. Then <em>Edit API key</em> →
                API restrictions → <em>Restrict key</em> → tick only <em>Places API (New)</em> → Save. Leave application restrictions on <em>None</em>: the website's server uses the key, not the browser.</li>
            <li>Paste the key above, Save, then press <strong>Find my business</strong> and choose Momentum Auctions.</li>
        </ol>
    </details>
</div>

<div class="form-grid" style="align-items:start">
    <form class="admin-card" method="post" enctype="multipart/form-data">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="id" value="<?= (int) ($editing['id'] ?? 0) ?>">
        <h2><?= $editing ? 'Edit review' : 'Add a review' ?></h2>
        <p>Use this for reviews that come in by phone, email or WhatsApp. Anything added here goes straight onto the site
           unless you set it to pending.</p>
        <div class="form-grid">
            <div class="field"><label for="name">Customer name</label><input class="input" id="name" name="name" value="<?= e($editing['name'] ?? '') ?>" required></div>
            <div class="field"><label for="location">Town or city</label><input class="input" id="location" name="location" value="<?= e($editing['location'] ?? '') ?>"></div>
            <div class="field"><label for="bought">What they bought</label><input class="input" id="bought" name="bought" value="<?= e($editing['bought'] ?? '') ?>" placeholder="e.g. 2021 Toyota Hilux"></div>
            <div class="field"><label for="rating">Rating</label>
                <select class="select" id="rating" name="rating">
                    <?php foreach ([5, 4, 3, 2, 1] as $star): ?>
                        <option value="<?= $star ?>"<?= (int) ($editing['rating'] ?? 5) === $star ? ' selected' : '' ?>><?= $star ?> star<?= $star > 1 ? 's' : '' ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field field-full"><label for="photo">Photo <span class="help">(optional — the buyer with the vehicle, or a SOLD poster)</span></label>
                <?php if (!empty($editing['photo'])): ?>
                    <img src="<?= e(media($editing['photo'])) ?>" alt="" style="max-width:220px;border-radius:8px;display:block;margin-bottom:.4rem">
                    <label class="check"><input type="checkbox" name="remove_photo" value="1"> Remove this photo</label>
                <?php endif; ?>
                <input class="input" type="file" id="photo" name="photo" accept="image/jpeg,image/png,image/webp">
            </div>
            <div class="field field-full"><label for="quote">Review</label><textarea class="textarea" id="quote" name="quote" rows="4" required><?= e($editing['quote'] ?? '') ?></textarea></div>
            <div class="field"><label for="status">Status</label>
                <select class="select" id="status" name="status">
                    <?php foreach (['published' => 'Published (live on the site)', 'pending' => 'Pending', 'hidden' => 'Hidden'] as $key => $label): ?>
                        <option value="<?= $key ?>"<?= ($editing['status'] ?? 'published') === $key ? ' selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <label class="check field-full"><input type="checkbox" name="featured" value="1"<?= !empty($editing['featured']) ? ' checked' : '' ?>> Pin to the top of the reviews page</label>
        </div>
        <button class="btn btn-brand mt-2" type="submit"><i class="fa-solid fa-floppy-disk"></i> <?= $editing ? 'Save changes' : 'Add review' ?></button>
        <?php if ($editing): ?>
            <a class="btn btn-outline mt-2" href="<?= url('admin/testimonials.php') ?>">Cancel</a>
        <?php endif; ?>
    </form>

    <div class="admin-card table-wrap">
        <h2>Reviews</h2>
        <div class="chips-row mb-0" style="margin-bottom:1rem">
            <?php foreach (['all' => 'All', 'pending' => 'Pending (' . $counts['pending'] . ')', 'published' => 'Published (' . $counts['published'] . ')', 'hidden' => 'Hidden (' . $counts['hidden'] . ')'] as $key => $label): ?>
                <a class="cat-pill<?= $filter === $key ? ' active' : '' ?>" href="<?= url('admin/testimonials.php', ['status' => $key === 'all' ? '' : $key]) ?>"><?= e($label) ?></a>
            <?php endforeach; ?>
        </div>
        <?php if ($counts['pending'] > 0): ?>
            <form method="post" class="flash flash-info" style="display:block;font-weight:400;margin-bottom:1rem">
                <?= csrf_field() ?>
                <p class="mb-0"><strong><?= $counts['pending'] ?> review<?= $counts['pending'] === 1 ? '' : 's' ?> waiting.</strong>
                   Publish only reviews from real buyers, in their own words.</p>
                <button class="btn btn-brand btn-sm mt-1" name="action" value="publish_pending" data-confirm="Publish all <?= $counts['pending'] ?> waiting reviews?"><i class="fa-solid fa-check-double"></i> Publish all waiting</button>
            </form>
        <?php endif; ?>
        <table class="table">
            <thead><tr><th>Customer</th><th>Review</th><th>Status</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($rows as $row): ?>
                <tr>
                    <td>
                        <?php if (!empty($row['photo'])): ?>
                            <a href="<?= e(media($row['photo'])) ?>" target="_blank"><img src="<?= e(media($row['photo'])) ?>" alt="" loading="lazy" style="width:120px;border-radius:6px;display:block;margin-bottom:.3rem"></a>
                        <?php endif; ?>
                        <strong><?= e($row['name']) ?></strong><br>
                        <small class="text-muted">
                            <?= $row['location'] ? e($row['location']) . ' · ' : '' ?><?= e(format_datetime($row['created_at'], 'j M Y')) ?>
                            <?= $row['bought'] ? '<br>' . e($row['bought']) : '' ?>
                        </small>
                    </td>
                    <td style="max-width:420px">
                        <?= rating_stars((int) $row['rating']) ?>
                        <div><?= e(mb_strimwidth($row['quote'], 0, 220, '…')) ?></div>
                    </td>
                    <td>
                        <span class="status-tag <?= ['published' => 'green', 'pending' => 'yellow', 'hidden' => 'red'][$row['status']] ?? '' ?>"><?= e($row['status']) ?></span>
                        <?php if ($row['featured']): ?><br><span class="status-tag navy">pinned</span><?php endif; ?>
                    </td>
                    <td>
                        <form method="post" class="inline-form">
                            <?= csrf_field() ?>
                            <input type="hidden" name="id" value="<?= (int) $row['id'] ?>">
                            <input type="hidden" name="status_filter" value="<?= e($filter === 'all' ? '' : $filter) ?>">
                            <?php if ($row['status'] !== 'published'): ?>
                                <button class="btn btn-brand btn-sm" name="action" value="publish">Publish</button>
                            <?php else: ?>
                                <button class="btn btn-outline btn-sm" name="action" value="hide">Hide</button>
                            <?php endif; ?>
                            <button class="btn btn-outline btn-sm" name="action" value="<?= $row['featured'] ? 'unfeature' : 'feature' ?>"><?= $row['featured'] ? 'Unpin' : 'Pin' ?></button>
                            <a class="btn btn-outline btn-sm" href="<?= url('admin/testimonials.php', ['edit' => $row['id']]) ?>">Edit</a>
                            <button class="btn btn-outline btn-sm" name="action" value="delete" data-confirm="Delete this review for good?">Delete</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$rows): ?><tr><td colspan="4" class="text-muted">No reviews<?= $filter !== 'all' ? ' with that status' : ' yet' ?>.</td></tr><?php endif; ?>
            </tbody>
        </table>
        <p class="help mt-1 mb-0">Published reviews appear on <a href="<?= url('testimonials.php') ?>" target="_blank">the reviews page</a> and on the home page.</p>
    </div>
</div>

<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
