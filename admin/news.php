<?php
/**
 * Admin → Auto news. Switch the section on or off, choose how many articles show,
 * how often the feeds are read, and which feeds to read.
 */
require_once dirname(__DIR__) . '/config.php';
require_admin();

if (!has_tables('news_articles', 'settings')) {
    $admin_title = 'Auto news';
    $admin_nav = 'news';
    require APP_ROOT . '/includes/admin-header.php';
    echo database_update_notice('Auto news');
    require APP_ROOT . '/includes/admin-footer.php';
    exit;
}
require_once APP_ROOT . '/includes/news.php';

$pdo = db();
$refreshStats = null;

if (is_post()) {
    require_csrf();
    $action = input('action');

    if ($action === 'settings') {
        set_setting('news_enabled', input('news_enabled') !== '' ? '1' : '0');
        set_setting('news_home_count', (string) max(0, min(12, (int) input('news_home_count', '3'))));
        set_setting('news_page_count', (string) max(3, min(60, (int) input('news_page_count', '12'))));
        set_setting('news_interval', (string) max(15, min(10080, (int) input('news_interval', '180'))));

        $feeds = [];
        foreach (preg_split('/[\r\n]+/', input('news_feeds')) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '' && filter_var($line, FILTER_VALIDATE_URL) && preg_match('~^https?://~i', $line)) {
                $feeds[] = $line;
            }
        }
        set_setting('news_feeds', implode("\n", $feeds));
        flash('success', 'Saved.' . ($feeds ? '' : ' No valid feeds were given, so the built-in list is used.'));
        redirect(url('admin/news.php'));
    }

    if ($action === 'refresh') {
        job_queue('news_refresh');
        flash('success', job_queued_message('reading the news feeds'));
    } elseif ($action === 'hide' || $action === 'show') {
        $pdo->prepare('UPDATE news_articles SET status = ? WHERE id = ?')
            ->execute([$action === 'hide' ? 'hidden' : 'visible', (int) input('id')]);
        flash('success', $action === 'hide' ? 'Article hidden from the site.' : 'Article shown again.');
    } elseif ($action === 'delete') {
        $pdo->prepare('DELETE FROM news_articles WHERE id = ?')->execute([(int) input('id')]);
        flash('success', 'Article removed. It comes back if it is still in the feed at the next refresh.');
    } elseif ($action === 'clear') {
        $pdo->exec('TRUNCATE TABLE news_articles');
        set_setting('news_last_refresh', '0');
        flash('success', 'All stored articles were cleared.');
    }
    if ($action !== 'refresh') {
        redirect(url('admin/news.php'));
    }
}

$articles = $pdo->query('SELECT * FROM news_articles ORDER BY COALESCE(published_at, fetched_at) DESC LIMIT 60')->fetchAll();
$bySource = $pdo->query('SELECT source, COUNT(*) n, SUM(image_url IS NOT NULL) img FROM news_articles GROUP BY source ORDER BY n DESC')->fetchAll();
$lastResult = json_decode(setting('news_last_result', ''), true);
$feedsInUse = news_feeds();
$usingDefaults = trim(setting('news_feeds', '')) === '';

$admin_title = 'Auto news';
$admin_nav = 'news';
require APP_ROOT . '/includes/admin-header.php';
?>

<div class="form-grid" style="align-items:start">
    <form class="admin-card" method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="settings">
        <h2>Settings</h2>
        <label class="check"><input type="checkbox" name="news_enabled" value="1"<?= news_enabled() ? ' checked' : '' ?>> Show the news section on the website</label>
        <div class="form-grid mt-2">
            <div class="field">
                <label for="news_home_count">Articles on the home page</label>
                <input class="input" id="news_home_count" name="news_home_count" type="number" min="0" max="12" value="<?= news_home_count() ?>">
                <span class="help">0 hides it from the home page but keeps the news page.</span>
            </div>
            <div class="field">
                <label for="news_page_count">Articles per page on /news.php</label>
                <input class="input" id="news_page_count" name="news_page_count" type="number" min="3" max="60" value="<?= news_page_count() ?>">
            </div>
            <div class="field field-full">
                <label for="news_interval">Check the feeds every (minutes)</label>
                <input class="input" id="news_interval" name="news_interval" type="number" min="15" max="10080" value="<?= news_interval_minutes() ?>">
                <span class="help">The first visitor after this much time triggers a refresh in the background. 180 = every three hours.</span>
            </div>
            <div class="field field-full">
                <label for="news_feeds">Feeds, one web address per line</label>
                <textarea class="textarea" id="news_feeds" name="news_feeds" rows="5" spellcheck="false"><?= e(setting('news_feeds', implode("\n", NEWS_DEFAULT_FEEDS))) ?></textarea>
                <span class="help">Leave blank to use the built-in list. Any RSS or Atom feed works.</span>
            </div>
        </div>
        <button class="btn btn-brand mt-2" type="submit"><i class="fa-solid fa-floppy-disk"></i> Save settings</button>
    </form>

    <div class="stack">
        <div class="admin-card">
            <h2>Feeds in use</h2>
            <ul class="spec-list">
                <?php foreach ($feedsInUse as $feed): ?>
                    <li><span style="word-break:break-all"><?= e($feed) ?></span><span><?= $usingDefaults ? 'built in' : 'yours' ?></span></li>
                <?php endforeach; ?>
            </ul>
            <?php if ($bySource): ?>
                <h3 class="mt-2">Stored now</h3>
                <ul class="spec-list">
                    <?php foreach ($bySource as $row): ?>
                        <li><span><?= e($row['source']) ?></span><span><?= (int) $row['n'] ?> articles, <?= (int) $row['img'] ?> with images</span></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <p class="help mt-1">
                Last checked:
                <?= news_last_refresh() > 0 ? e(format_datetime(date('Y-m-d H:i:s', news_last_refresh()))) : 'never' ?>.
                <?php if (is_array($lastResult) && !empty($lastResult['errors'])): ?>
                    <br><strong>Last run reported:</strong> <?= e(implode('; ', $lastResult['errors'])) ?>
                <?php endif; ?>
            </p>
            <form method="post" class="row">
                <?= csrf_field() ?>
                <button class="btn btn-dark" type="submit" name="action" value="refresh"><i class="fa-solid fa-rotate"></i> Refresh now</button>
                <button class="btn btn-outline" type="submit" name="action" value="clear" data-confirm="Delete every stored article? They come back at the next refresh.">Clear stored articles</button>
            </form>
            <p class="help mt-1 mb-0">Command line: <code>php scripts/fetch_news.php</code> — useful if you would rather run it from a cron job.</p>
        </div>

        <div class="admin-card">
            <h2>About AutoTrader</h2>
            <p class="mb-0">AutoTrader South Africa does not publish a public news feed or news API — their
               news pages are ordinary web pages, and copying the articles or their images would not be
               permitted. The feeds above are the official RSS feeds of South African motoring publishers,
               and each card credits the publisher and links to their article. If AutoTrader gives you a feed
               address or a syndication agreement, paste the address into the box and it will be used
               alongside the others.</p>
        </div>
    </div>
</div>

<div class="admin-card table-wrap">
    <h2>Articles</h2>
    <table class="table">
        <thead><tr><th></th><th>Headline</th><th>Source</th><th>Published</th><th>Status</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($articles as $article): ?>
            <tr>
                <td><img class="thumb" src="<?= e(news_image($article['image_url'])) ?>" alt="" loading="lazy" style="width:88px;height:56px;object-fit:cover;border-radius:6px"></td>
                <td>
                    <a href="<?= e($article['url']) ?>" target="_blank" rel="noopener"><strong><?= e($article['title']) ?></strong></a>
                    <br><span class="help"><?= e(mb_strimwidth((string) $article['excerpt'], 0, 120, '…')) ?></span>
                </td>
                <td><?= e($article['source']) ?><?= $article['image_url'] ? '' : '<br><span class="help">placeholder image</span>' ?></td>
                <td><?= e(format_datetime($article['published_at'] ?? $article['fetched_at'], 'j M Y H:i')) ?></td>
                <td><span class="status-tag <?= $article['status'] === 'visible' ? 'green' : 'red' ?>"><?= e($article['status']) ?></span></td>
                <td>
                    <form method="post" class="inline-form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="id" value="<?= (int) $article['id'] ?>">
                        <button class="btn btn-outline btn-sm" name="action" value="<?= $article['status'] === 'visible' ? 'hide' : 'show' ?>"><?= $article['status'] === 'visible' ? 'Hide' : 'Show' ?></button>
                        <button class="btn btn-outline btn-sm" name="action" value="delete" data-confirm="Remove this article?">Delete</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$articles): ?><tr><td colspan="6" class="text-muted">Nothing stored yet — press <strong>Refresh now</strong>.</td></tr><?php endif; ?>
        </tbody>
    </table>
</div>

<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
