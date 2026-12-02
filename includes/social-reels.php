<?php
/**
 * The weekly posts, on top of the daily lot posts (SOCIAL_SCHEDULE):
 *
 *   Wednesday 18:30  "This week at Momentum" video: fresh phone screenshots of the home page,
 *                    the auctions, the busiest lot and closing-soon (taken by Microlink's
 *                    free screenshot service), scrolled through — posted to the Facebook Page
 *                    (video), Instagram (Reel), TikTok and YouTube (Short).
 *   Tuesday, Friday  the newest buying guide, shared to Facebook, Instagram and Telegram.
 * (Two of the twelve daily slots also carry an article — see SOCIAL_SCHEDULE.)
 *   Monday, Saturday an interesting motoring story from the news feeds, shared as a link to
 *                    the publisher on Facebook and Telegram, with a line of our own.
 *   Monday 08:15     last week's results card; Thursday and Sunday 12:15 a spotlight on an area
 *                    or budget page with its lots (includes/social-growth.php).
 *
 * Reels and TikTok need MP4 (H.264) at 23+ fps. Shared hosting has no ffmpeg, so the site
 * writes the video itself (includes/social-video.php, "reel" profile: 24 fps, 720×1280),
 * uploads it to ImageKit, and hands the platforms ImageKit's MP4 conversion of it
 * (<file>/ik-video.mp4). The uploads are deleted from ImageKit after a few days.
 */
declare(strict_types=1);

const SOCIAL_WEEKLY = [
    'Mon 08:15' => 'results',     // last week's results card (includes/social-growth.php)
    'Mon 12:15' => 'news',
    'Thu 12:15' => 'spotlight',   // an area or budget page with its lots
    'Sun 12:15' => 'spotlight',
    'Tue 12:15' => 'guide',
    'Wed 18:30' => 'video',
    'Fri 12:15' => 'guide',
    'Sat 10:15' => 'news',
];
/** An article is not shared again within this many days. */
const SOCIAL_ARTICLE_RESHARE_DAYS = 14;
const SOCIAL_WEEKLY_GRACE_MINUTES = 60;
const IMAGEKIT_FILES_API = 'https://api.imagekit.io/v1/files';

/**
 * Runs whichever weekly slot is due (once per slot per week), or the video when an admin has
 * queued it. Called by the every-15-minutes cron. Returns what happened, or null.
 *
 * @return array{slot: string, kind: string, report: array<string, string>}|null
 */
function social_run_weekly(?int $now = null, bool $pretend = false): ?array
{
    $now ??= time();
    if (setting('social_video_queued') === '1' && !$pretend) {
        set_setting('social_video_queued', '0');
        return ['slot' => 'queued', 'kind' => 'video', 'report' => social_weekly_video()];
    }
    $week = date('o-W', $now);
    $done = json_decode(setting('social_weekly_done', '{}'), true) ?: [];
    foreach (SOCIAL_WEEKLY as $slot => $kind) {
        [$day, $time] = explode(' ', $slot);
        $at = strtotime(date('Y-m-d', $now) . ' ' . $time, $now);
        if (date('D', $now) !== $day || $now < $at || $now > $at + SOCIAL_WEEKLY_GRACE_MINUTES * 60 || ($done[$slot] ?? '') === $week) {
            continue;
        }
        if (!$pretend) {
            $done[$slot] = $week;   // claimed first, so overlapping cron runs cannot both post it
            set_setting('social_weekly_done', json_encode($done));
        }
        $report = $pretend ? match ($kind) {
            'results' => social_post_results(true),
            'spotlight' => social_post_spotlight(true),
            default => ['all' => 'would run the ' . $kind . ' slot'],
        } : match ($kind) {
            'video' => social_weekly_video(),
            'guide' => social_share_guide(),
            'news'  => social_share_news(),
            'results' => social_post_results(),
            'spotlight' => social_post_spotlight(),
        };
        return ['slot' => $slot, 'kind' => $kind, 'report' => $report];
    }
    return null;
}

// ── The weekly video ──────────────────────────────────────────

/**
 * Phone screenshots of the pages the video scrolls through, from Microlink (free, 50 a day,
 * no key). Pages that fail are skipped; with none at all, the stored showcase shots are used.
 *
 * @return list<array{0: string, 1: string, 2: string}> [file, label, line under it]
 */
function social_capture_pages(): array
{
    $lot = fetch_vehicles("v.status = 'active' AND v.auction_ends_at > NOW() + INTERVAL 1 DAY", [], 'v.bid_count DESC, v.views DESC', 1)[0] ?? null;
    $open = (int) db()->query("SELECT COUNT(*) FROM vehicles WHERE status = 'active' AND auction_ends_at > NOW()")->fetchColumn();
    $pages = [
        [absolute_url('index.php'), 'ON AUCTION THIS WEEK', number_format($open) . ' lots open — cars, bakkies, trucks & plant'],
        [absolute_url('auctions.php'), 'PICK AN AUCTION', 'Timed online auctions from our Randfontein warehouse'],
    ];
    if ($lot) {
        $pages[] = [absolute_link(vehicle_url($lot)), 'HOT LOT: ' . mb_strtoupper(vehicle_title($lot)), 'Photos, specs and bids — all on one page'];
    }
    $pages[] = [absolute_url('closing-soon.php'), 'CLOSING SOON', 'Last chance to bid on these lots'];

    $shots = [];
    foreach ($pages as [$url, $label, $sub]) {
        $file = social_screenshot($url);
        if ($file !== null) {
            $shots[] = [$file, $label, $sub];
        }
    }
    return $shots;
}

/** A 1080 px wide, 4320 px tall phone screenshot of a page, saved to a temporary file. */
function social_screenshot(string $url): ?string
{
    $api = 'https://api.microlink.io/?' . http_build_query([
        'url' => $url, 'screenshot' => 'true', 'meta' => 'false', 'viewport.width' => 500, 'viewport.height' => 2000,
        'viewport.deviceScaleFactor' => 2.16, 'viewport.isMobile' => 'true', 'waitForTimeout' => 2500,
    ]);
    $reply = json_decode((string) social_fetch($api, 60), true);
    $imageUrl = (string) ($reply['data']['screenshot']['url'] ?? '');
    if ($imageUrl === '') {
        error_log('Screenshot of ' . $url . ' failed: ' . ($reply['message'] ?? 'no reply'));
        return null;
    }
    $image = social_fetch($imageUrl, 60);
    if ($image === null || $image === '') {
        return null;
    }
    $file = tempnam(sys_get_temp_dir(), 'momentum-shot');
    file_put_contents($file, $image);
    return $file;
}

function social_fetch(string $url, int $timeout = 30): ?string
{
    $handle = curl_init($url);
    curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_FOLLOWLOCATION => true]);
    $body = curl_exec($handle);
    $ok = curl_getinfo($handle, CURLINFO_RESPONSE_CODE) === 200;
    curl_close($handle);
    return $ok && is_string($body) ? $body : null;
}

/**
 * Makes the weekly video and posts it everywhere it is connected and switched on.
 *
 * @return array<string, string> platform => what happened
 */
function social_weekly_video(): array
{
    @set_time_limit(900);
    $targets = array_values(array_filter(['facebook', 'instagram', 'tiktok', 'youtube'],
        static fn($p) => social_connected($p) && social_config()['auto'][$p]));
    if (!$targets) {
        return ['all' => 'No video platform is connected and switched on.'];
    }

    $shots = social_capture_pages();
    $usedStored = !$shots;
    $open = (int) db()->query("SELECT COUNT(*) FROM vehicles WHERE status = 'active' AND auction_ends_at > NOW()")->fetchColumn();
    $video = video_build_showcase($shots ?: null, social_reel_profile(), ['THIS WEEK AT MOMENTUM AUCTIONS', number_format($open) . ' lots on auction right now', 'Take a look']);
    foreach ($shots as [$file]) {
        @unlink($file);
    }
    if (!$video['ok']) {
        return social_log_all($targets, 'video', ['ok' => false, 'id' => '', 'error' => 'Could not make the video: ' . $video['error']]);
    }

    $report = [];
    $mp4 = null;
    foreach ($targets as $platform) {
        $caption = social_video_caption($platform, $open);
        if ($platform === 'youtube') {
            // YouTube takes the AVI itself; the rest need the MP4 from ImageKit.
            $error = '';
            $token = youtube_token($error);
            $result = $token === '' ? ['ok' => false, 'id' => '', 'error' => $error]
                : youtube_upload($video['path'], 'This week at ' . SITE_NAME . ': ' . $open . ' lots on auction #Shorts', $caption . "\n\n#Shorts",
                    ['Momentum Auctions', 'vehicle auction', 'South Africa', 'trucks for sale', 'cars for sale'], youtube_config()['privacy'], $token);
        } else {
            $mp4 ??= social_video_mp4($video);
            $result = $mp4['ok'] ? match ($platform) {
                'facebook'  => social_post_facebook_reel($mp4['url'], $caption),
                'instagram' => social_post_instagram_reel($mp4['url'], $caption),
                'tiktok'    => social_post_tiktok_video($mp4['proxy'], $caption),
            } : $mp4;
        }
        social_log($platform, 'video', null, $result, $caption);
        $report[$platform] = $result['ok'] ? 'posted the weekly video' . ($usedStored ? ' (stored screenshots)' : '') : 'failed: ' . $result['error'];
    }
    @unlink($video['path']);
    social_imagekit_cleanup();
    return $report;
}

/** @return array<string, string> */
function social_log_all(array $platforms, string $kind, array $result): array
{
    $report = [];
    foreach ($platforms as $platform) {
        social_log($platform, $kind, null, $result, '');
        $report[$platform] = 'failed: ' . $result['error'];
    }
    return $report;
}

function social_video_caption(string $platform, int $open): string
{
    $link = absolute_url('inventory.php') . '?utm_source=' . rawurlencode($platform) . '&utm_medium=social&utm_campaign=weekly_video';
    $cta = in_array($platform, ['instagram', 'tiktok'], true) ? '👉 Bid online — link in bio (momentumauctions.co.za)' : '👉 See every lot: ' . $link;
    return "🎬 This week at " . SITE_NAME . ": {$open} lots on auction — cars, bakkies, trucks, trailers and plant.\n\n"
        . "Bid online from anywhere, view on Wednesdays in Randfontein, and we deliver free anywhere in South Africa 🚚\n\n"
        . $cta . "\n📞 " . COMPANY_PHONE_LINES . "\n\n#MomentumAuctions #Auction #TrucksForSale #CarsForSale #Bakkie #SouthAfrica #Namibia #Botswana";
}

/**
 * Uploads the AVI to ImageKit and waits until ImageKit's MP4 of it is ready.
 *
 * @return array{ok: bool, url: string, proxy: string, error: string}
 */
function social_video_to_mp4(string $file): array
{
    if (!imagekit_ready()) {
        return ['ok' => false, 'url' => '', 'proxy' => '', 'error' => 'ImageKit is not set up, and Instagram and TikTok need it to turn the video into MP4.', 'id' => ''];
    }
    $handle = curl_init(IMAGEKIT_UPLOAD_API);
    curl_setopt_array($handle, [
        CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 300, CURLOPT_USERPWD => IMAGEKIT_PRIVATE_KEY . ':',
        CURLOPT_POSTFIELDS => ['file' => new CURLFile($file, 'video/x-msvideo', 'weekly.avi'), 'fileName' => 'weekly-' . date('Y-m-d') . '.avi',
            'folder' => '/social-videos', 'useUniqueFileName' => 'true'],
    ]);
    $reply = json_decode((string) curl_exec($handle), true) ?: [];
    curl_close($handle);
    if (empty($reply['url'])) {
        return ['ok' => false, 'url' => '', 'proxy' => '', 'error' => 'ImageKit upload failed: ' . ($reply['message'] ?? 'no reply'), 'id' => ''];
    }
    $mp4 = $reply['url'] . '/ik-video.mp4';
    // The first request starts the conversion; wait until an MP4 actually comes back.
    for ($try = 0; $try < 30; $try++) {
        $check = curl_init($mp4);
        curl_setopt_array($check, [CURLOPT_NOBODY => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30]);
        curl_exec($check);
        $type = (string) curl_getinfo($check, CURLINFO_CONTENT_TYPE);
        curl_close($check);
        if (str_starts_with($type, 'video/mp4')) {
            $path = (string) parse_url(substr($reply['url'], strlen(imagekit_endpoint()) + 1), PHP_URL_PATH);
            return ['ok' => true, 'url' => $mp4, 'proxy' => absolute_url('social-photo.php') . '?video=1&f=' . rawurlencode($path), 'error' => '', 'id' => ''];
        }
        sleep(5);
    }
    return ['ok' => false, 'url' => '', 'proxy' => '', 'error' => 'ImageKit did not finish the MP4 in time; it will be tried again next week.', 'id' => ''];
}

/** Deletes weekly videos older than three days from ImageKit (the platforms have them by then). */
function social_imagekit_cleanup(): void
{
    if (!imagekit_ready()) {
        return;
    }
    $handle = curl_init(IMAGEKIT_FILES_API . '?' . http_build_query(['path' => '/social-videos', 'limit' => 100]));
    curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_USERPWD => IMAGEKIT_PRIVATE_KEY . ':']);
    $files = json_decode((string) curl_exec($handle), true);
    curl_close($handle);
    foreach (is_array($files) ? $files : [] as $file) {
        if (!empty($file['fileId']) && strtotime((string) ($file['createdAt'] ?? 'now')) < time() - 3 * 86400) {
            $delete = curl_init(IMAGEKIT_FILES_API . '/' . rawurlencode((string) $file['fileId']));
            curl_setopt_array($delete, [CURLOPT_CUSTOMREQUEST => 'DELETE', CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_USERPWD => IMAGEKIT_PRIVATE_KEY . ':']);
            curl_exec($delete);
            curl_close($delete);
        }
    }
}

/** @return array{ok: bool, id: string, error: string} */
function social_post_facebook_video(string $mp4, string $caption): array
{
    $caption = social_with_register($caption, 'facebook');
    $c = social_config();
    return social_http(SOCIAL_GRAPH . $c['facebook_page'] . '/videos', [
        'file_url' => $mp4, 'description' => $caption, 'access_token' => $c['facebook_token'],
    ]);
}

/** @return array{ok: bool, id: string, error: string} */
function social_post_instagram_reel(string $mp4, string $caption): array
{
    $caption = social_with_register($caption, 'instagram');
    $c = social_config();
    $account = SOCIAL_GRAPH . $c['instagram_id'];
    $container = social_http($account . '/media', [
        'media_type' => 'REELS', 'video_url' => $mp4, 'caption' => mb_substr($caption, 0, 2100),
        'share_to_feed' => 'true', 'access_token' => $c['facebook_token'],
    ]);
    if (!$container['ok']) {
        return $container;
    }
    // Instagram processes video for a minute or two before it can be published.
    for ($try = 0; $try < 36; $try++) {
        sleep(5);
        $status = social_graph_get($container['id'], ['fields' => 'status_code,status', 'access_token' => $c['facebook_token']]);
        $code = (string) ($status['status_code'] ?? '');
        if ($code === 'FINISHED') {
            return social_http($account . '/media_publish', ['creation_id' => $container['id'], 'access_token' => $c['facebook_token']]);
        }
        if ($code === 'ERROR' || $code === 'EXPIRED') {
            return ['ok' => false, 'id' => '', 'error' => 'Instagram could not use the video: ' . ($status['status'] ?? $code)];
        }
    }
    return ['ok' => false, 'id' => '', 'error' => 'Instagram was still processing the Reel after 3 minutes'];
}

/** @return array{ok: bool, id: string, error: string} */
function social_post_tiktok_video(string $videoUrl, string $caption): array
{
    $caption = social_with_register($caption, 'tiktok');
    $error = '';
    $token = tiktok_token($error);
    if ($token === '') {
        return ['ok' => false, 'id' => '', 'error' => $error];
    }
    $source = ['source' => 'PULL_FROM_URL', 'video_url' => $videoUrl];
    if (tiktok_config()['mode'] === 'direct') {
        $creator = tiktok_request('post/publish/creator_info/query/', [], $token);
        $levels = (array) ($creator['data']['privacy_level_options'] ?? []);
        $reply = tiktok_request('post/publish/video/init/', [
            'post_info' => [
                'title' => mb_substr($caption, 0, 2200),
                'privacy_level' => in_array('PUBLIC_TO_EVERYONE', $levels, true) ? 'PUBLIC_TO_EVERYONE' : (string) ($levels[0] ?? 'SELF_ONLY'),
                'disable_comment' => false, 'disable_duet' => false, 'disable_stitch' => false,
            ],
            'source_info' => $source,
        ], $token);
    } else {
        $reply = tiktok_request('post/publish/inbox/video/init/', ['source_info' => $source], $token);
    }
    if (($message = tiktok_error($reply)) !== '') {
        return ['ok' => false, 'id' => '', 'error' => 'video: ' . $message];
    }
    $id = (string) ($reply['data']['publish_id'] ?? '');
    return ['ok' => $id !== '', 'id' => $id, 'error' => $id === '' ? 'TikTok gave no publish id' : ''];
}

// ── Sharing a guide ───────────────────────────────────────────


/**
 * When each article was last shared: id => 'Y-m-d H:i'. Articles shared before this was kept
 * count as shared long ago.
 *
 * @return array<int, string>
 */
function social_guides_last(): array
{
    $last = json_decode(setting('social_guides_last', '{}'), true) ?: [];
    foreach (json_decode(setting('social_guides_shared', '[]'), true) ?: [] as $id) {
        $last[(int) $id] ??= '2000-01-01 00:00';
    }
    return array_map('strval', $last);
}

/** The next article to share: one never shared (newest first), else the one shared longest ago — not within two weeks. */
function social_guide_pick(): ?array
{
    $last = social_guides_last();
    $articles = articles_latest(300);
    foreach ($articles as $article) {
        if (!isset($last[(int) $article['id']])) {
            return $article;
        }
    }
    $cutoff = date('Y-m-d H:i', strtotime('-' . SOCIAL_ARTICLE_RESHARE_DAYS . ' days'));
    $oldest = null;
    foreach ($articles as $article) {
        $when = $last[(int) $article['id']];
        if ($when < $cutoff && ($oldest === null || $when < $last[(int) $oldest['id']])) {
            $oldest = $article;
        }
    }
    return $oldest;
}

/** @return array<string, string> */
function social_share_guide(?int $guideId = null): array
{
    $last = social_guides_last();
    $guide = null;
    if ($guideId !== null) {
        foreach (articles_latest(300) as $candidate) {
            if ((int) $candidate['id'] === $guideId) {
                $guide = $candidate;
                break;
            }
        }
    } else {
        $guide = social_guide_pick();
    }
    if (!$guide) {
        return ['all' => 'No article to share (each one was shared in the last ' . SOCIAL_ARTICLE_RESHARE_DAYS . ' days).'];
    }
    $isNew = !isset($last[(int) $guide['id']]);
    $isService = str_starts_with((string) ($guide['topic_key'] ?? ''), 'service-');
    $report = [];
    foreach (['facebook', 'instagram', 'telegram'] as $platform) {
        if (!social_connected($platform) || !social_config()['auto'][$platform]) {
            continue;
        }
        if ($platform === 'instagram' && !$guide['image_url']) {
            continue;   // Instagram needs a photo
        }
        $link = absolute_link(article_url($guide)) . '?utm_source=' . $platform . '&utm_medium=social&utm_campaign=guide';
        $intro = ($isService ? '🔧 Our services: ' : ($isNew ? '📖 New buying guide: ' : '📖 From our buying guides: ')) . $guide['title'] . "\n\n" . $guide['excerpt'];
        $c = social_config();
        $result = match ($platform) {
            'facebook'  => social_http(SOCIAL_GRAPH . $c['facebook_page'] . '/feed', ['message' => $intro . "\n\n👉 Read it: " . $link, 'link' => $link, 'access_token' => $c['facebook_token']]),
            'instagram' => social_post_instagram([social_guide_photo($guide)], $intro . "\n\n👉 Read it — link in bio (momentumauctions.co.za/guides)\n\n#MomentumAuctions #BuyingGuide #CarsForSale #TrucksForSale #SouthAfrica"),
            'telegram'  => $guide['image_url']
                ? social_post_telegram([social_guide_photo($guide)], $intro . "\n\n👉 " . $link)
                : social_http('https://api.telegram.org/bot' . $c['telegram_token'] . '/sendMessage', ['chat_id' => $c['telegram_chat'], 'text' => $intro . "\n\n👉 " . $link]),
        };
        social_log($platform, 'guide', null, $result, $intro);
        $report[$platform] = $result['ok'] ? 'shared "' . $guide['title'] . '"' : 'failed: ' . $result['error'];
    }
    if (!$report) {
        return ['all' => 'No platform connected to share the guide to.'];   // left unshared for when one is
    }
    $last[(int) $guide['id']] = date('Y-m-d H:i');
    set_setting('social_guides_last', json_encode($last));
    return $report;
}

/** The guide's Unsplash photo as a JPEG Instagram accepts (Unsplash's CDN converts it). */
function social_guide_photo(array $guide): string
{
    $url = (string) $guide['image_url'];
    if (!str_contains($url, 'images.unsplash.com')) {
        return $url;   // our own or AI picture: already a JPEG
    }
    return preg_replace('/&auto=format/', '', $url) . '&fm=jpg';
}

// ── Sharing a news story ──────────────────────────────────────

/** @return array<string, string> */
function social_share_news(): array
{
    if (!has_tables('news_articles')) {
        return ['all' => 'The news feed is not set up.'];
    }
    $shared = json_decode(setting('social_news_shared', '[]'), true) ?: [];
    $stories = db()->query("SELECT * FROM news_articles WHERE status = 'visible' AND COALESCE(published_at, fetched_at) > NOW() - INTERVAL 4 DAY
        ORDER BY image_url IS NULL, COALESCE(published_at, fetched_at) DESC LIMIT 20")->fetchAll();
    $story = null;
    foreach ($stories as $candidate) {
        if (!in_array($candidate['url_hash'], $shared, true)) {
            $story = $candidate;
            break;
        }
    }
    if (!$story) {
        return ['all' => 'No new motoring story in the last few days.'];
    }

    // A line of our own about it (Groq, from the headline and summary only), else the summary.
    $take = '';
    if (groq_ready()) {
        $error = '';
        $take = trim(strip_tags(groq_chat([
            ['role' => 'system', 'content' => 'You run the social media of ' . SITE_NAME . ', a South African vehicle auction house. '
                . 'Write ONE or TWO short sentences reacting to a motoring news story for buyers of used vehicles. Use only what the '
                . 'headline and summary say; add no facts, numbers or claims. South African English. No hashtags, no links.'],
            ['role' => 'user', 'content' => 'Headline: ' . $story['title'] . "\nSummary: " . $story['excerpt']],
        ], $error, 150, ['timeout' => 15])));
        if (mb_strlen($take) > 400 || preg_match('~https?://|#\w~', $take)) {
            $take = '';
        }
    }
    $text = '📰 ' . $story['title'] . "\n\n" . ($take !== '' ? $take : (string) $story['excerpt']) . "\n\nvia " . $story['source'];

    $report = [];
    $c = social_config();
    foreach (['facebook', 'telegram'] as $platform) {
        if (!social_connected($platform) || !$c['auto'][$platform]) {
            continue;
        }
        $result = $platform === 'facebook'
            ? social_http(SOCIAL_GRAPH . $c['facebook_page'] . '/feed', ['message' => $text, 'link' => $story['url'], 'access_token' => $c['facebook_token']])
            : social_http('https://api.telegram.org/bot' . $c['telegram_token'] . '/sendMessage', ['chat_id' => $c['telegram_chat'], 'text' => $text . "\n\n" . $story['url']]);
        social_log($platform, 'news', null, $result, $text);
        $report[$platform] = $result['ok'] ? 'shared "' . $story['title'] . '"' : 'failed: ' . $result['error'];
    }
    if (!$report) {
        return ['all' => 'No platform connected to share news to.'];   // left unshared for when one is
    }
    $shared[] = $story['url_hash'];
    set_setting('social_news_shared', json_encode(array_slice($shared, -300)));
    return $report;
}
