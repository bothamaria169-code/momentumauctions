<?php
/**
 * Background jobs. Work that takes minutes (making and uploading videos, posting to every
 * platform, reading a dealer's website, sending emails to everyone, writing an AI guide) must
 * not run inside a web request: shared hosting cuts a page off after a minute or two
 * ("Request Timeout"), and long requests use up the hosting account's PHP processes so
 * visitors get "503 Service Unavailable".
 *
 * So the admin button queues the job (a small JSON file in storage/jobs) and returns at once;
 * the cron (scripts/social_autopost.php --schedule) runs queued jobs, one copy at a time, and
 * the admin header shows how each one went.
 */
declare(strict_types=1);

const JOBS_DIR_NAME = 'storage/jobs';

/** What each kind of job is called on screen. */
const JOB_LABELS = [
    'social_post'      => 'Post to social media',
    'youtube_showcase' => 'Upload the website showcase Short',
    'share_guide'      => 'Share the newest guide',
    'share_news'       => 'Share a motoring story',
    'share_results'    => 'Post the weekly results card',
    'share_spotlight'  => 'Post an area or budget spotlight',
    'promo_post'       => 'Post a promo picture',
    'dealer_read'      => 'Read dealer stock',
    'dealer_sync'      => 'Sync dealer stock',
    'imagekit'         => 'Move new photos to ImageKit',
    'alerts_run'       => 'Send vehicle alert emails',
    'email_bulk'       => 'Send an email to a group',
    'newsletter_weekly'=> 'Send the weekly vehicles email',
    'newsletter_send'  => 'Send a newsletter campaign',
    'news_refresh'     => 'Read the news feeds',
    'article_write'    => 'Write a buying guide',
    'article_photo'    => 'Make an AI picture for a guide',
    'assist_tidy'      => 'Tidy a quick-saved vehicle draft',
    'photo_fingerprints' => 'Check photos for repeats',
];

function jobs_dir(): string
{
    $dir = APP_ROOT . '/' . JOBS_DIR_NAME;
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
        @file_put_contents($dir . '/.htaccess', "Require all denied\n");
    }
    return $dir;
}

/**
 * Queues a job and returns its id. The same job already waiting is not queued twice.
 *
 * @param array<string, mixed> $args
 */
function job_queue(string $type, array $args = [], string $label = ''): string
{
    foreach (jobs_list() as $job) {
        if ($job['status'] === 'queued' && $job['type'] === $type && $job['args'] == $args) {
            return $job['id'];
        }
    }
    $id = date('YmdHis') . '-' . bin2hex(random_bytes(3));
    job_save([
        'id' => $id, 'type' => $type, 'args' => $args,
        'label' => $label !== '' ? $label : (JOB_LABELS[$type] ?? $type),
        'status' => 'queued', 'queued_at' => date('Y-m-d H:i:s'), 'started_at' => null, 'finished_at' => null,
        'result' => '', 'ok' => null, 'link' => null,
        'by' => function_exists('current_user') && current_user() ? (int) current_user()['id'] : null,
    ]);
    job_kick();
    return $id;
}

/**
 * Starts the queued jobs right after this page has been sent, so they do not wait for the cron:
 * the browser gets its page at once (litespeed_finish_request / fastcgi_finish_request) and this
 * PHP process carries on with the jobs. The cron lock keeps it to one runner at a time; where the
 * server cannot detach a request like that, the cron does the work as before.
 */
function job_kick(): void
{
    static $kicked = false;
    if ($kicked || PHP_SAPI === 'cli' || (!function_exists('litespeed_finish_request') && !function_exists('fastcgi_finish_request'))) {
        return;
    }
    $kicked = true;
    register_shutdown_function(static function (): void {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();   // the admin's next page must not wait for this one
        }
        ignore_user_abort(true);
        function_exists('litespeed_finish_request') ? litespeed_finish_request() : fastcgi_finish_request();
        $lock = fopen(jobs_dir() . '/cron.lock', 'c');
        if ($lock && flock($lock, LOCK_EX | LOCK_NB)) {
            jobs_run(600);
            flock($lock, LOCK_UN);
        }
        if ($lock) {
            fclose($lock);
        }
    });
}

/** When the cron last ran (scripts/social_autopost.php --schedule writes it), or null if never. */
function jobs_cron_seen(): ?int
{
    $file = jobs_dir() . '/cron.seen';
    return is_file($file) ? (int) file_get_contents($file) : null;
}

/** @param array<string, mixed> $job */
function job_save(array $job): void
{
    $file = jobs_dir() . '/' . preg_replace('/[^0-9a-f-]/', '', $job['id']) . '.json';
    file_put_contents($file . '.tmp', json_encode($job, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    rename($file . '.tmp', $file);   // never half-written when read
}

/** @return list<array<string, mixed>> newest first; jobs older than a week are deleted */
function jobs_list(): array
{
    $jobs = [];
    foreach (glob(jobs_dir() . '/*.json') ?: [] as $file) {
        if (filemtime($file) < time() - 7 * 86400) {
            @unlink($file);
            continue;
        }
        $job = json_decode((string) @file_get_contents($file), true);
        if (is_array($job) && isset($job['id'])) {
            $jobs[] = $job;
        }
    }
    usort($jobs, static fn($a, $b) => strcmp($b['id'], $a['id']));
    return $jobs;
}

/** Jobs to show in the admin header: waiting, running, or finished in the last two hours. */
function jobs_recent(): array
{
    return array_values(array_filter(jobs_list(), static fn($j) => in_array($j['status'], ['queued', 'running'], true)
        || strtotime((string) $j['finished_at']) > time() - 7200));
}

/** The flash message every queuing button shows. */
function job_queued_message(string $what): string
{
    return 'Queued: ' . $what . '. It runs in the background within about 5 minutes — the progress box at the top of the admin shows when it is done.';
}

/**
 * Runs queued jobs, oldest first, for at most $seconds (the cron calls this). A job left
 * "running" for over an hour died with its process and is marked failed.
 *
 * @return list<string> what happened, for the cron log
 */
function jobs_run(int $seconds = 600): array
{
    $started = time();
    $log = [];
    $jobs = array_reverse(jobs_list());
    foreach ($jobs as $job) {
        if ($job['status'] === 'running' && strtotime((string) $job['started_at']) < time() - 3600) {
            $job['status'] = 'failed';
            $job['ok'] = false;
            $job['finished_at'] = date('Y-m-d H:i:s');
            $job['result'] = 'Stopped part-way (the server ended it). Please try again.';
            job_save($job);
        }
    }
    foreach ($jobs as $job) {
        if ($job['status'] !== 'queued') {
            continue;
        }
        if (time() - $started > $seconds) {
            $log[] = 'Out of time: the rest wait for the next run.';
            break;
        }
        $job['status'] = 'running';
        $job['started_at'] = date('Y-m-d H:i:s');
        job_save($job);
        try {
            [$ok, $result, $link] = job_execute($job['type'], (array) $job['args']) + [2 => null];
        } catch (Throwable $e) {
            [$ok, $result, $link] = [false, 'Error: ' . $e->getMessage(), null];
        }
        $job['status'] = $ok ? 'done' : 'failed';
        $job['ok'] = $ok;
        $job['result'] = mb_substr((string) $result, 0, 1500);
        $job['link'] = $link;
        $job['finished_at'] = date('Y-m-d H:i:s');
        job_save($job);
        $log[] = $job['label'] . ': ' . ($ok ? 'done' : 'failed') . ' — ' . mb_substr((string) $result, 0, 300);
    }
    return $log;
}

/** Turns a platform => outcome report into one line, and whether all of it worked. */
function job_report(array $report): array
{
    $lines = [];
    foreach ($report as $platform => $what) {
        $lines[] = (SOCIAL_PLATFORMS[$platform] ?? ($platform === 'all' ? '' : ucfirst((string) $platform))) . ($platform === 'all' ? '' : ': ') . $what;
    }
    $failed = (bool) array_filter($report, static fn($w) => str_starts_with((string) $w, 'failed'));
    return [!$failed, implode(' · ', $lines) ?: 'Nothing to do.'];
}

/**
 * Does one job. Returns [ok, what happened, optional link to follow up].
 *
 * @param array<string, mixed> $a
 * @return array{0: bool, 1: string, 2?: ?string}
 */
function job_execute(string $type, array $a): array
{
    @set_time_limit(900);
    $pdo = db();
    switch ($type) {
        case 'social_post':
            return job_report(social_run(($a['kind'] ?? 'lot') === 'closing' ? 'closing' : 'lot', ($a['platform'] ?? '') ?: null, true));
        case 'youtube_showcase':
            $r = social_youtube_showcase();
            return [$r['ok'], $r['ok'] ? 'Uploaded: https://youtube.com/shorts/' . $r['id'] : $r['error'], $r['ok'] ? 'https://youtube.com/shorts/' . $r['id'] : null];
        case 'share_guide':
            return job_report(social_share_guide());
        case 'share_news':
            return job_report(social_share_news());
        case 'share_results':
            return job_report(social_post_results());
        case 'share_spotlight':
            return job_report(social_post_spotlight());
        case 'promo_post':
            $report = promo_post((int) ($a['id'] ?? 0));
            return [(bool) array_filter($report, static fn($r) => str_starts_with((string) $r, 'posted')),
                implode(' · ', array_map(static fn($p, $r) => ($p === 'all' ? '' : ucfirst((string) $p) . ': ') . $r, array_keys($report), $report))];
        case 'dealer_read':
            $error = '';
            $dealerId = (int) ($a['dealer'] ?? 0);
            $batch = dealer_load_link($dealerId, (string) $a['url'], $error);
            if ($batch === '') {
                return [false, $error ?: 'Nothing could be read from that link.'];
            }
            $count = count(dealer_batch($batch)['vehicles'] ?? []);
            $link = $dealerId ? url('admin/dealers.php', ['dealer' => $dealerId, 'batch' => $batch]) : url('admin/dealers.php', ['grabbed' => $batch]) . '#grab';
            return [true, 'Read ' . $count . ' vehicle(s) — open the list to pick which to take.', $link];
        case 'dealer_sync':
            $dealer = $pdo->query('SELECT * FROM dealers WHERE id = ' . (int) ($a['dealer'] ?? 0))->fetch();
            if (!$dealer) {
                return [false, 'That dealer no longer exists.'];
            }
            $r = dealer_sync($dealer);
            if (imagekit_ready()) {
                imagekit_transfer(300, 600);
            }
            return [$r['ok'], 'Synced ' . $dealer['name'] . ': ' . $r['report']];
        case 'imagekit':
            if (!imagekit_ready()) {
                return [true, 'ImageKit is not set up; photos stay on the original site.'];
            }
            $r = imagekit_transfer(480, 1000);
            return [$r['failed'] === 0, sprintf('%d photo(s) moved, %d failed, %d still waiting.', $r['moved'], $r['failed'], $r['left'])];
        case 'alerts_run':
            $s = vehicle_alerts_run(false);
            return [$s['failed'] === 0, sprintf('%d email(s) sent with %d lot(s) in them. %d had nothing new, %d could not be sent.', $s['sent'], $s['lots'], $s['quiet'], $s['failed'])];
        case 'email_bulk':
            $people = mail_audience_members((string) $a['audience']);
            if (!$people) {
                return [false, 'Nobody is in that group.'];
            }
            $r = mail_bulk(array_slice($people, 0, 200), (string) $a['subject'], (string) $a['message']);
            return [$r['failed'] === 0, sprintf('%d sent, %d skipped, %d failed%s.', $r['sent'], $r['skipped'], $r['failed'],
                count($people) > 200 ? ' (first 200 of ' . count($people) . ')' : '')];
        case 'newsletter_weekly':
            $r = newsletter_send_weekly((int) ($a['user'] ?? 0), !empty($a['force']));
            return match ($r['status']) {
                'sent'    => [true, sprintf('This week\'s vehicles email went to %d (%d failed).', $r['sent'], $r['failed'])],
                'already' => [false, 'This week\'s email had already gone out. Tick "send again" to send it a second time.'],
                'empty'   => [false, 'There are no lots open for bidding, so there was nothing to send.'],
                default   => [false, 'Email is not switched on yet — set the mailbox up under Admin → Email first.'],
            };
        case 'newsletter_send':
            $r = newsletter_send((string) $a['subject'], (string) $a['html'], (int) ($a['user'] ?? 0));
            return [$r['failed'] === 0, sprintf('Sent to %d, failed %d.', $r['sent'], $r['failed'])];
        case 'news_refresh':
            require_once __DIR__ . '/news.php';
            $s = news_refresh();
            return [true, sprintf('Read %d feed(s): %d new article(s), %d updated, %d preview image(s) found.', $s['feeds'], $s['added'], $s['updated'], $s['images'])];
        case 'photo_fingerprints':
            $n = photo_fp_fill(3000, 240);
            $left = photo_fp_waiting();
            if ($left > 0) {
                job_queue('photo_fingerprints', [], 'Check photos for repeats');
            }
            return [true, $n . ' photo(s) checked' . ($left ? ', ' . $left . ' still to do (queued again).' : '; every photo is checked.')];
        case 'assist_tidy':
            return stock_assist_tidy($a);
        case 'article_write':
            $error = '';
            $newId = article_write((string) $a['topic'], ($a['status'] ?? 'draft') === 'published' ? 'published' : 'draft', $error);
            return $newId
                ? [$error === '', 'The guide is written' . ($error !== '' ? ' — ' . $error : '') . '. Read it before or after publishing.', url('admin/articles.php', ['edit' => $newId])]
                : [false, $error ?: 'The guide could not be written.'];
        case 'article_photo':
            require_once __DIR__ . '/huggingface.php';
            $id = (int) ($a['id'] ?? 0);
            $guide = $pdo->query('SELECT title, slug FROM blog_posts WHERE id = ' . $id)->fetch();
            if (!$guide) {
                return [false, 'That guide no longer exists.'];
            }
            $error = '';
            $bytes = hf_text_to_image((string) $a['prompt'], $error);
            $saved = $bytes !== null ? hf_save_image($bytes, (string) $guide['slug'], $error) : null;
            if (!$saved) {
                return [false, 'No AI picture: ' . $error, url('admin/articles.php', ['edit' => $id])];
            }
            $pdo->prepare('UPDATE blog_posts SET image_url = ?, image_alt = ?, image_credit = NULL, image_credit_url = NULL, image_source_id = ? WHERE id = ?')
                ->execute([$saved, mb_substr((string) $guide['title'], 0, 190), 'ai-' . date('YmdHis'), $id]);
            return [true, 'New AI picture made and set as the guide\'s header.', url('admin/articles.php', ['edit' => $id])];
    }
    return [false, 'Unknown job type ' . $type . '.'];
}
