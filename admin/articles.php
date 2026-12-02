<?php
/**
 * Admin → Guides (AI). Buying guides written by Groq for search traffic (includes/articles.php):
 * settings, "write one now", the list, and an editor for checking a guide before or after it
 * goes live.
 */
require_once dirname(__DIR__) . '/config.php';
require_admin();

if (!has_tables('blog_posts', 'settings')) {
    $admin_title = 'Guides (AI)';
    $admin_nav = 'articles';
    require APP_ROOT . '/includes/admin-header.php';
    echo database_update_notice('Guides');
    require APP_ROOT . '/includes/admin-footer.php';
    exit;
}

$pdo = db();
$editId = (int) input('edit');

if (is_post()) {
    require_csrf();
    $action = input('action');
    $id = (int) input('id');

    if ($action === 'settings') {
        if (input('clear_unsplash') !== '') {
            set_setting('unsplash_access_key', '');
        } elseif (trim((string) ($_POST['unsplash_access_key'] ?? '')) !== '') {
            set_setting('unsplash_access_key', trim((string) $_POST['unsplash_access_key']));
        }
        if (input('clear_hf') !== '') {
            set_setting('hf_token', '');
        } elseif (trim((string) ($_POST['hf_token'] ?? '')) !== '') {
            set_setting('hf_token', trim((string) $_POST['hf_token']));
        }
        set_setting('hf_model', preg_replace('~[^A-Za-z0-9._/-]~', '', trim(input('hf_model'))) ?? '');
        set_setting('articles_auto', in_array(input('articles_auto'), ['publish', 'draft', 'off'], true) ? input('articles_auto') : 'publish');
        set_setting('articles_per_week', (string) max(1, min(7, (int) input('articles_per_week', '2'))));
        $test = '';
        if (unsplash_key() !== '') {
            $photo = unsplash_pick('truck', [], $test);
            $test = $photo ? ' Unsplash is answering.' : ' But Unsplash did not answer: ' . $test;
        }
        flash(str_contains($test, 'did not') ? 'error' : 'success', 'Saved.' . $test);
        redirect(url('admin/articles.php'));
    }

    if ($action === 'write') {
        $topic = trim(input('custom_topic')) !== '' ? trim(input('custom_topic')) : input('topic');
        job_queue('article_write', ['topic' => $topic, 'status' => input('publish') !== '' ? 'published' : 'draft'], 'Write a guide: ' . mb_substr((string) $topic, 0, 50));
        flash('success', job_queued_message('writing the guide') . ' Open it from that box when it is done.');
        redirect(url('admin/articles.php'));
    }

    if ($action === 'save' && $id > 0) {
        $pdo->prepare('UPDATE blog_posts SET title = ?, meta_title = ?, meta_description = ?, excerpt = ?, body_html = ? WHERE id = ?')->execute([
            mb_substr(trim(input('title')), 0, 190),
            mb_substr(trim(input('meta_title')), 0, 70),
            mb_substr(trim(input('meta_description')), 0, 170),
            mb_substr(trim(input('excerpt')), 0, 500),
            article_clean_html((string) ($_POST['body_html'] ?? '')),
            $id,
        ]);
        flash('success', 'Saved.');
        redirect(url('admin/articles.php', ['edit' => $id]));
    }

    if ($action === 'photo' && $id > 0) {
        $used = $pdo->query('SELECT image_source_id FROM blog_posts WHERE image_source_id IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN);
        $error = '';
        $photo = unsplash_pick(trim(input('photo_query')) ?: 'vehicle auction', $used, $error);
        if ($photo) {
            unsplash_track($photo['download_location']);
            $pdo->prepare('UPDATE blog_posts SET image_url = ?, image_alt = ?, image_credit = ?, image_credit_url = ?, image_source_id = ? WHERE id = ?')
                ->execute([$photo['url'], $photo['alt'], $photo['name'], $photo['profile'], $photo['id'], $id]);
            flash('success', 'New photo by ' . $photo['name'] . '.');
        } else {
            flash('error', 'No photo: ' . $error);
        }
        redirect(url('admin/articles.php', ['edit' => $id]));
    }

    if ($action === 'ai_photo' && $id > 0) {
        $guide = $pdo->query('SELECT title, slug FROM blog_posts WHERE id = ' . $id)->fetch();
        $prompt = trim(input('ai_prompt')) ?: 'Photorealistic editorial photo for an article titled "' . ($guide['title'] ?? '') . '", South Africa, natural light, no text, no logos';
        job_queue('article_photo', ['id' => $id, 'prompt' => $prompt], 'AI picture for "' . mb_substr((string) ($guide['title'] ?? ''), 0, 40) . '"');
        flash('success', job_queued_message('making the AI picture'));
        redirect(url('admin/articles.php', ['edit' => $id]));
    }

    if ($action === 'publish' && $id > 0) {
        $pdo->prepare("UPDATE blog_posts SET status = 'published', published_at = COALESCE(published_at, NOW()) WHERE id = ?")->execute([$id]);
        flash('success', 'Published.');
    } elseif ($action === 'unpublish' && $id > 0) {
        $pdo->prepare("UPDATE blog_posts SET status = 'draft' WHERE id = ?")->execute([$id]);
        flash('success', 'Back to draft — no longer on the site.');
    } elseif ($action === 'delete' && $id > 0) {
        $pdo->prepare('DELETE FROM blog_posts WHERE id = ?')->execute([$id]);
        flash('success', 'Deleted. Its topic can be written again.');
    }
    redirect(url('admin/articles.php'));
}

$guides = $pdo->query('SELECT id, slug, title, focus_keyword, status, views, image_url, written_by, published_at, created_at
    FROM blog_posts ORDER BY COALESCE(published_at, created_at) DESC LIMIT 200')->fetchAll();
$editing = $editId ? $pdo->query('SELECT * FROM blog_posts WHERE id = ' . $editId)->fetch() : null;
$topics = article_topics();
$done = $pdo->query('SELECT topic_key FROM blog_posts WHERE topic_key IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN);
$next = article_next_topic();
$auto = setting('articles_auto', 'publish');
$perWeek = (int) setting('articles_per_week', '7');

$admin_title = 'Guides (AI)';
$admin_nav = 'articles';
require APP_ROOT . '/includes/admin-header.php';
?>

<div class="stat-cards">
    <div class="stat-card"><div class="num"><?= count(array_filter($guides, static fn($g) => $g['status'] === 'published')) ?></div><div class="label">Guides live</div></div>
    <div class="stat-card"><div class="num"><?= count(array_filter($guides, static fn($g) => $g['status'] === 'draft')) ?></div><div class="label">Drafts</div></div>
    <div class="stat-card"><div class="num"><?= number_format(array_sum(array_column($guides, 'views'))) ?></div><div class="label">Reads</div></div>
    <div class="stat-card"><div class="num" style="font-size:1.4rem"><?= groq_ready() ? ($auto === 'off' ? 'Off' : $perWeek . '/week') : 'No AI' ?></div><div class="label"><?= groq_ready() ? ($auto === 'draft' ? 'Written as drafts' : ($auto === 'off' ? 'Automatic writing' : 'Published by themselves')) : 'Set up Groq on Social media' ?></div></div>
</div>

<?php if ($editing): ?>
<form class="admin-card" method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save">
    <input type="hidden" name="id" value="<?= (int) $editing['id'] ?>">
    <div class="row" style="justify-content:space-between;flex-wrap:wrap;gap:8px">
        <h2 class="mb-0">Editing: <?= e($editing['title']) ?></h2>
        <div class="row" style="gap:8px">
            <a class="btn btn-outline btn-sm" href="<?= e(article_url($editing)) ?>" target="_blank" rel="noopener"><i class="fa-solid fa-eye"></i> View</a>
            <a class="btn btn-outline btn-sm" href="<?= url('admin/articles.php') ?>">Close</a>
        </div>
    </div>
    <p class="help">Written for the search <strong>"<?= e((string) $editing['focus_keyword']) ?>"</strong> · <?= e((string) $editing['written_by']) ?> ·
        <?= $editing['status'] === 'published' ? '<span class="status-tag green">live</span>' : '<span class="status-tag">draft</span>' ?></p>
    <div class="form-grid">
        <div class="field field-full"><label for="title">Title (the heading on the page)</label>
            <input class="input" id="title" name="title" value="<?= e($editing['title']) ?>" maxlength="190"></div>
        <div class="field"><label for="meta_title">Title on Google <span class="help">(up to 60 characters)</span></label>
            <input class="input" id="meta_title" name="meta_title" value="<?= e((string) $editing['meta_title']) ?>" maxlength="70"></div>
        <div class="field"><label for="meta_description">Description on Google <span class="help">(up to 155 characters)</span></label>
            <input class="input" id="meta_description" name="meta_description" value="<?= e((string) $editing['meta_description']) ?>" maxlength="170"></div>
        <div class="field field-full"><label for="excerpt">Summary on the guides page</label>
            <textarea class="textarea" id="excerpt" name="excerpt" rows="2"><?= e((string) $editing['excerpt']) ?></textarea></div>
        <div class="field field-full"><label for="body_html">The guide <span class="help">(HTML: &lt;h2&gt;, &lt;h3&gt;, &lt;p&gt;, &lt;ul&gt;, &lt;li&gt;, &lt;strong&gt;)</span></label>
            <textarea class="textarea" id="body_html" name="body_html" rows="18" style="font-family:monospace;font-size:.85rem"><?= e($editing['body_html']) ?></textarea></div>
    </div>
    <div class="row mt-2" style="gap:8px;flex-wrap:wrap">
        <button class="btn btn-brand" type="submit"><i class="fa-solid fa-floppy-disk"></i> Save</button>
        <?php if ($editing['status'] === 'published'): ?>
            <button class="btn btn-outline" type="submit" name="action" value="unpublish">Take off the site</button>
        <?php else: ?>
            <button class="btn btn-brand" type="submit" name="action" value="publish"><i class="fa-solid fa-globe"></i> Publish</button>
        <?php endif; ?>
    </div>
</form>

<form class="admin-card" method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="photo">
    <input type="hidden" name="id" value="<?= (int) $editing['id'] ?>">
    <h2>Photo</h2>
    <?php if ($editing['image_url']): ?>
        <img src="<?= e($editing['image_url']) ?>" alt="" style="max-width:420px;width:100%;border-radius:8px;display:block">
        <p class="help"><?= unsplash_credit_html($editing['image_credit'], $editing['image_credit_url']) ?></p>
    <?php else: ?>
        <p class="help">No photo yet<?= unsplash_key() === '' ? ' — add the Unsplash key under Settings below' : '' ?>.</p>
    <?php endif; ?>
    <div class="row" style="gap:8px;flex-wrap:wrap">
        <input class="input" name="photo_query" placeholder="Search Unsplash, e.g. truck highway" style="max-width:320px">
        <button class="btn btn-outline" type="submit"<?= unsplash_key() === '' ? ' disabled' : '' ?>><i class="fa-solid fa-image"></i> Find another photo</button>
    </div>
</form>

<form class="admin-card" method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="ai_photo">
    <input type="hidden" name="id" value="<?= (int) $editing['id'] ?>">
    <h2>Or make a header picture with AI</h2>
    <p class="help">Describe the picture, or leave it empty to let the title describe it. Made by Hugging Face (<?= e(hf_model()) ?>) — takes up to a minute.
        For guides and banners only: vehicle photos on lots are always the real vehicle.</p>
    <div class="row" style="gap:8px;flex-wrap:wrap">
        <input class="input" name="ai_prompt" placeholder="e.g. a red tipper truck on a gravel road at sunset, photorealistic, no text" style="flex:1;min-width:240px">
        <button class="btn btn-brand" type="submit"<?= hf_ready() ? '' : ' disabled' ?> data-confirm="Make a new AI picture for this guide? It replaces the current header picture."><i class="fa-solid fa-wand-magic-sparkles"></i> Make picture</button>
    </div>
    <?php if (!hf_ready()): ?><p class="help mt-1">Add the Hugging Face access token under Settings below first.</p><?php endif; ?>
</form>
<?php endif; ?>

<form class="admin-card" method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="write">
    <h2>Write a guide now</h2>
    <?php if (!groq_ready()): ?>
        <p class="flash flash-info">Groq is not set up yet — add the key under <a href="<?= url('admin/social.php') ?>#groq">Social media → Caption writer</a>.</p>
    <?php endif; ?>
    <div class="form-grid">
        <div class="field"><label for="topic">Planned topic</label>
            <select class="select" id="topic" name="topic">
                <?php foreach ($topics as $key => [$keyword, $working]): ?>
                    <option value="<?= e($key) ?>"<?= $key === $next ? ' selected' : '' ?>><?= in_array($key, $done, true) ? '✓ ' : '' ?><?= e($working) ?></option>
                <?php endforeach; ?>
            </select>
            <span class="help">✓ already written. The selected one is next in line.</span></div>
        <div class="field"><label for="custom_topic">…or your own topic</label>
            <input class="input" id="custom_topic" name="custom_topic" placeholder="e.g. best bakkies for farm work">
            <span class="help">Write it the way someone would search Google.</span></div>
    </div>
    <label class="check"><input type="checkbox" name="publish" value="1"> Publish straight away (otherwise it is saved as a draft to read first)</label>
    <button class="btn btn-brand mt-2" type="submit"<?= groq_ready() ? '' : ' disabled' ?> data-confirm="Write the guide now? It takes about a minute."><i class="fa-solid fa-wand-magic-sparkles"></i> Write the guide</button>
</form>

<div class="admin-card table-wrap">
    <h2>Guides</h2>
    <?php if (!$guides): ?>
        <p class="text-muted mb-0">No guides yet.</p>
    <?php else: ?>
    <table class="table">
        <thead><tr><th></th><th>Guide</th><th>Search it targets</th><th>Status</th><th>Reads</th><th>Date</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($guides as $guide): ?>
            <tr>
                <td><?php if ($guide['image_url']): ?><img class="thumb" src="<?= e($guide['image_url']) ?>" alt=""><?php endif; ?></td>
                <td><strong><?= e($guide['title']) ?></strong></td>
                <td><?= e((string) $guide['focus_keyword']) ?></td>
                <td><?= $guide['status'] === 'published' ? '<span class="status-tag green">live</span>' : '<span class="status-tag">draft</span>' ?></td>
                <td><?= number_format((int) $guide['views']) ?></td>
                <td><?= e(format_datetime($guide['published_at'] ?? $guide['created_at'], 'j M Y')) ?></td>
                <td>
                    <form method="post" class="row" style="gap:6px;flex-wrap:wrap">
                        <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $guide['id'] ?>">
                        <a class="btn btn-outline btn-sm" href="<?= url('admin/articles.php', ['edit' => $guide['id']]) ?>">Edit</a>
                        <a class="btn btn-outline btn-sm" href="<?= e(article_url($guide)) ?>" target="_blank" rel="noopener">View</a>
                        <?php if ($guide['status'] === 'published'): ?>
                            <button class="btn btn-outline btn-sm" name="action" value="unpublish">Unpublish</button>
                        <?php else: ?>
                            <button class="btn btn-brand btn-sm" name="action" value="publish">Publish</button>
                        <?php endif; ?>
                        <button class="btn btn-outline btn-sm" name="action" value="delete" data-confirm="Delete this guide for good?"><i class="fa-solid fa-trash"></i></button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php endif; ?>
</div>

<form class="admin-card" method="post" id="settings">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="settings">
    <h2>Settings</h2>
    <div class="form-grid">
        <div class="field"><label for="articles_auto">Automatic guides</label>
            <select class="select" id="articles_auto" name="articles_auto">
                <option value="publish"<?= $auto === 'publish' ? ' selected' : '' ?>>Write and publish by themselves</option>
                <option value="draft"<?= $auto === 'draft' ? ' selected' : '' ?>>Write them as drafts for me to read first</option>
                <option value="off"<?= $auto === 'off' ? ' selected' : '' ?>>Off — only when I press Write</option>
            </select></div>
        <div class="field"><label for="articles_per_week">Guides a week</label>
            <select class="select" id="articles_per_week" name="articles_per_week">
                <?php foreach ([7 => '7 (every day)', 5 => '5 (weekdays)', 3 => '3 (Mon, Wed, Fri)', 2 => '2 (Tuesday, Friday)', 1 => '1 (Tuesday)'] as $n => $label): ?>
                    <option value="<?= $n ?>"<?= $perWeek === $n ? ' selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
            <span class="help">Written between 09:00 and 11:00 by the social-media cron job.</span></div>
        <div class="field field-full"><label for="unsplash_access_key">Unsplash access key</label>
            <input class="input" id="unsplash_access_key" name="unsplash_access_key" type="password" autocomplete="new-password" data-lpignore="true"
                   placeholder="<?= unsplash_key() !== '' ? 'Saved — type to replace' : 'From unsplash.com/developers' ?>">
            <?php if (unsplash_key() !== ''): ?><label class="check mt-1"><input type="checkbox" name="clear_unsplash" value="1"> Remove the saved key</label><?php endif; ?>
            <span class="help"><strong>unsplash.com/developers</strong> → Your apps → New application → accept the terms → name it "Momentum Auctions guides"
                → copy the <em>Access Key</em>. New apps allow 50 photo searches an hour — plenty. Each photo is credited and its use
                reported to Unsplash, which is what they check when you apply for production (Apply for production on the app page).</span></div>
        <div class="field"><label for="hf_token">Hugging Face access token <span class="help">(AI pictures)</span></label>
            <input class="input" id="hf_token" name="hf_token" type="password" autocomplete="new-password" data-lpignore="true"
                   placeholder="<?= hf_ready() ? 'Saved — type to replace' : 'hf_…' ?>">
            <?php if (hf_ready()): ?><label class="check mt-1"><input type="checkbox" name="clear_hf" value="1"> Remove the saved token</label><?php endif; ?>
            <span class="help"><strong>huggingface.co</strong> → sign up free → Settings → Access Tokens → Create new token → type <em>Read</em> → copy it here.
                Free accounts get a small monthly allowance — enough for a few pictures a day.</span></div>
        <div class="field"><label for="hf_model">Picture model <span class="help">(optional)</span></label>
            <input class="input" id="hf_model" name="hf_model" value="<?= e(setting('hf_model')) ?>" placeholder="<?= e(HF_DEFAULT_MODEL) ?>">
            <span class="help">Leave empty for <?= e(HF_DEFAULT_MODEL) ?> (fast, good photos).</span></div>
    </div>
    <button class="btn btn-brand mt-2" type="submit"><i class="fa-solid fa-floppy-disk"></i> Save settings</button>
</form>

<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
