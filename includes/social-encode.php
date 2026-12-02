<?php
/**
 * Turning the site's own videos (Motion-JPEG AVI, includes/social-video.php) into the MP4
 * (H.264, with a sound track) that Facebook Reels, Instagram Reels and TikTok require.
 *
 *   1. ffmpeg on our own server — free and unlimited. Found on the server, or installed with
 *      Admin → Social media → "Install the video encoder", which downloads the standard static
 *      Linux build (johnvansickle.com, the one ffmpeg.org links to) into storage/bin.
 *   2. ImageKit's conversion — when the server cannot run ffmpeg. The free plan has 500 video
 *      units a month (1 per second of SD video), so these videos are made at SD (540×960) and
 *      a monthly budget keeps it from running out; past the budget, posts go out as photos.
 *
 * Finished MP4s are kept in uploads/social-videos for two days (the platforms fetch them
 * from there) and then deleted.
 */
declare(strict_types=1);

const FFMPEG_STATIC_URL = 'https://johnvansickle.com/ffmpeg/releases/ffmpeg-release-amd64-static.tar.xz';
const IMAGEKIT_VIDEO_BUDGET = 450;   // of the free plan's 500 units a month, leaving a margin

function social_video_dir(): string
{
    $dir = APP_ROOT . '/uploads/social-videos';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    return $dir;
}

/** Can this PHP start programs at all? (Some hosts switch it off.) */
function ffmpeg_can_exec(): bool
{
    $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
    return function_exists('proc_open') && !in_array('proc_open', $disabled, true);
}

/**
 * Runs a program, returns [exit code, output]. Arguments are passed as a list, so no shell
 * and no quoting are involved.
 *
 * @param list<string> $command
 * @return array{0: int, 1: string}
 */
function ffmpeg_run(array $command, int $timeout = 300): array
{
    if (!ffmpeg_can_exec()) {
        return [-1, 'proc_open is switched off on this server'];
    }
    $process = @proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        return [-1, 'could not start ' . basename($command[0])];
    }
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $output = '';
    $started = time();
    while (true) {
        $output .= (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        $status = proc_get_status($process);
        if (!$status['running']) {
            $output .= (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
            break;
        }
        if (time() - $started > $timeout) {
            proc_terminate($process);
            return [-1, 'timed out'];
        }
        usleep(100000);
    }
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);
    return [(int) $status['exitcode'], mb_substr($output, -2000)];
}

/** The ffmpeg to use, if one works: the saved path, our own copy, or the server's. Remembered for a day. */
function ffmpeg_path(bool $fresh = false): string
{
    $saved = json_decode(setting('ffmpeg_found', '{}'), true) ?: [];
    // A web page goes by the last answer, however old: probing can take 20 seconds a path and
    // used to hold the Social media page up once a day. The cron job re-checks daily.
    if (!$fresh && (($saved['at'] ?? 0) > time() - 86400 || (PHP_SAPI !== 'cli' && isset($saved['path'])))) {
        return (string) ($saved['path'] ?? '');
    }
    $candidates = array_filter([
        trim(setting('ffmpeg_path')),
        APP_ROOT . '/storage/bin/ffmpeg',
        '/usr/bin/ffmpeg',
        '/usr/local/bin/ffmpeg',
        '/opt/bin/ffmpeg',
    ]);
    $found = '';
    foreach ($candidates as $path) {
        if (@is_file($path) && ffmpeg_run([$path, '-hide_banner', '-version'], 20)[0] === 0) {
            $found = $path;
            break;
        }
    }
    set_setting('ffmpeg_found', json_encode(['path' => $found, 'at' => time()]));
    return $found;
}

/**
 * Downloads the static ffmpeg build into storage/bin (about 40 MB; Linux servers only).
 * Returns '' when it worked, or the reason it did not.
 */
function ffmpeg_install(): string
{
    if (PHP_OS_FAMILY !== 'Linux') {
        return 'The installer is for Linux servers; this one runs ' . PHP_OS_FAMILY . '.';
    }
    if (!ffmpeg_can_exec()) {
        return 'This server does not let PHP start programs (proc_open is switched off), so ffmpeg cannot run here. Ask the host to allow it, or the site uses ImageKit instead.';
    }
    @set_time_limit(600);
    $dir = APP_ROOT . '/storage/bin';
    if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
        return 'Could not create ' . $dir;
    }
    $archive = $dir . '/ffmpeg.tar.xz';
    $out = fopen($archive, 'wb');
    $handle = curl_init(FFMPEG_STATIC_URL);
    curl_setopt_array($handle, [CURLOPT_FILE => $out, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 300, CURLOPT_FAILONERROR => true]);
    $ok = curl_exec($handle);
    $error = curl_error($handle);
    curl_close($handle);
    fclose($out);
    if (!$ok) {
        @unlink($archive);
        return 'The download failed: ' . $error;
    }
    [$code, $output] = ffmpeg_run(['tar', '-xJf', $archive, '-C', $dir], 300);
    @unlink($archive);
    if ($code !== 0) {
        return 'Could not unpack it: ' . $output;
    }
    // The archive holds one folder (ffmpeg-7.x-amd64-static/); keep just the program.
    foreach (glob($dir . '/ffmpeg-*-static/ffmpeg') ?: [] as $binary) {
        rename($binary, $dir . '/ffmpeg');
        ffmpeg_run(['rm', '-rf', dirname($binary)], 60);
    }
    @chmod($dir . '/ffmpeg', 0755);
    set_setting('ffmpeg_path', $dir . '/ffmpeg');
    return ffmpeg_path(true) !== '' ? '' : 'Installed, but it would not run on this server.';
}

/** Which way videos will be made into MP4: 'ffmpeg', 'imagekit' (within budget) or ''. */
function social_encoder(): string
{
    if (ffmpeg_path() !== '') {
        return 'ffmpeg';
    }
    return imagekit_ready() && imagekit_budget_left() > 0 ? 'imagekit' : '';
}

/** The video profile to build for the encoder that will convert it. */
function social_reel_profile(): string
{
    return social_encoder() === 'ffmpeg' ? 'reel' : 'reel_sd';
}

/** ImageKit video units used this month, as counted by us. */
function imagekit_budget_used(): int
{
    $used = json_decode(setting('imagekit_video_units', '{}'), true) ?: [];
    return ($used['month'] ?? '') === date('Y-m') ? (int) $used['units'] : 0;
}

function imagekit_budget_left(): int
{
    return max(0, IMAGEKIT_VIDEO_BUDGET - imagekit_budget_used());
}

function imagekit_budget_spend(int $units): void
{
    set_setting('imagekit_video_units', json_encode(['month' => date('Y-m'), 'units' => imagekit_budget_used() + $units]));
}

/**
 * Turns a built video into an MP4 the platforms can fetch.
 *
 * @param array{ok: bool, path: string, seconds: float, error: string} $video
 * @return array{ok: bool, url: string, proxy: string, error: string, id: string}
 */
function social_video_mp4(array $video): array
{
    $fail = static fn(string $error): array => ['ok' => false, 'url' => '', 'proxy' => '', 'error' => $error, 'id' => ''];
    if (!$video['ok']) {
        return $fail('Could not make the video: ' . $video['error']);
    }
    social_video_cleanup();

    if (($ffmpeg = ffmpeg_path()) !== '') {
        $name = date('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '.mp4';
        $target = social_video_dir() . '/' . $name;
        // H.264 at 24 fps with a silent AAC track (Instagram and TikTok expect sound), and the
        // index at the front so the platforms can start reading it straight away.
        [$code, $output] = ffmpeg_run([$ffmpeg, '-y', '-hide_banner', '-loglevel', 'error',
            '-i', $video['path'], '-f', 'lavfi', '-i', 'anullsrc=channel_layout=stereo:sample_rate=44100',
            '-map', '0:v', '-map', '1:a', '-shortest',
            // Our JPEG frames are full-range; phones and Instagram expect standard (TV) range.
            '-vf', 'scale=in_range=full:out_range=tv,format=yuv420p',
            '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '24', '-r', '24', '-color_range', 'tv',
            '-c:a', 'aac', '-b:a', '64k', '-movflags', '+faststart', $target], 300);
        if ($code === 0 && is_file($target) && filesize($target) > 1000) {
            $url = absolute_url('uploads/social-videos/' . $name);
            return ['ok' => true, 'url' => $url, 'proxy' => $url, 'error' => '', 'id' => ''];
        }
        @unlink($target);
        error_log('ffmpeg failed: ' . $output);
        // Fall through to ImageKit.
    }

    if (!imagekit_ready()) {
        return $fail('No video encoder: install it on Admin → Social media, or set up ImageKit.');
    }
    $units = (int) ceil($video['seconds']);   // SD output: 1 unit a second
    if ($units > imagekit_budget_left()) {
        return $fail('This month\'s ImageKit video allowance is used up (' . imagekit_budget_used() . ' of ' . IMAGEKIT_VIDEO_BUDGET
            . ' units). Install the video encoder on Admin → Social media for unlimited videos.');
    }
    $result = social_video_to_mp4($video['path']);
    if ($result['ok']) {
        imagekit_budget_spend($units);
    }
    return $result;
}

/** Deletes our own MP4s older than two days (the platforms have long fetched them). */
function social_video_cleanup(): void
{
    foreach (glob(social_video_dir() . '/*.mp4') ?: [] as $file) {
        if (filemtime($file) < time() - 2 * 86400) {
            @unlink($file);
        }
    }
}

/**
 * Facebook Reels: start an upload, hand Facebook the MP4's address, then publish.
 *
 * @return array{ok: bool, id: string, error: string}
 */
function social_post_facebook_reel(string $mp4, string $caption): array
{
    $c = social_config();
    $start = social_http(SOCIAL_GRAPH . $c['facebook_page'] . '/video_reels', ['upload_phase' => 'start', 'access_token' => $c['facebook_token']]);
    $videoId = $start['id'] !== '' ? $start['id'] : '';
    if ($videoId === '') {
        return ['ok' => false, 'id' => '', 'error' => 'Facebook would not start the Reel: ' . $start['error']];
    }
    $handle = curl_init('https://rupload.facebook.com/video-upload/' . SOCIAL_GRAPH_VERSION . '/' . $videoId);
    curl_setopt_array($handle, [
        CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120, CURLOPT_POSTFIELDS => '',
        CURLOPT_HTTPHEADER => ['Authorization: OAuth ' . $c['facebook_token'], 'file_url: ' . $mp4],
    ]);
    $upload = json_decode((string) curl_exec($handle), true) ?: [];
    curl_close($handle);
    if (empty($upload['success'])) {
        return ['ok' => false, 'id' => '', 'error' => 'Facebook did not take the video: ' . ($upload['debug_info']['message'] ?? $upload['error']['message'] ?? 'no reply')];
    }
    $finish = social_http(SOCIAL_GRAPH . $c['facebook_page'] . '/video_reels', [
        'upload_phase' => 'finish', 'video_id' => $videoId, 'video_state' => 'PUBLISHED',
        'description' => $caption, 'access_token' => $c['facebook_token'],
    ]);
    // "finish" answers {success: true}, not an id; the Reel's id is the video id.
    return $finish['error'] === '' || str_starts_with($finish['error'], 'No post id')
        ? ['ok' => true, 'id' => $videoId, 'error' => '']
        : $finish;
}
