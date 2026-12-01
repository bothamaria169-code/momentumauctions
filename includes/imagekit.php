<?php
/**
 * Photos live on ImageKit, not on this server.
 *
 * The hosting account only has to carry the code, so the site stays a few megabytes
 * however much stock goes through it. ImageKit stores each photo once and resizes it
 * on the fly: a row in vehicle_images holds the same file twice, with ?tr=w-1600 for
 * the gallery and ?tr=w-640 for cards and thumbnails. ImageKit also picks WebP or AVIF
 * for browsers that take them, so a card photo is typically 30–40 KB.
 *
 * Needs IMAGEKIT_PRIVATE_KEY and IMAGEKIT_URL_ENDPOINT in .env (ImageKit dashboard →
 * Developer options). Until they are there, photos are stored on this server as before
 * and imagekit_transfer() moves them across later.
 *
 * Only vehicle photos and the site's own pictures go to ImageKit. Proof of payment and
 * the photos people send with a "sell my vehicle" enquiry are private and stay here.
 */
declare(strict_types=1);

const IMAGEKIT_FULL = 'w-1600';
const IMAGEKIT_THUMB = 'w-640';
const IMAGEKIT_UPLOAD_API = 'https://upload.imagekit.io/api/v1/files/upload';
const IMAGEKIT_ASSET_MAP = APP_ROOT . '/assets/img/imagekit.json';

function imagekit_ready(): bool
{
    return IMAGEKIT_PRIVATE_KEY !== '' && imagekit_endpoint() !== '';
}

function imagekit_endpoint(): string
{
    return rtrim(IMAGEKIT_URL_ENDPOINT, '/');
}

/** True for a photo already in our own ImageKit library. */
function imagekit_is_ours(string $url): bool
{
    return imagekit_ready() && str_starts_with($url, imagekit_endpoint() . '/');
}

/** True for any ImageKit URL — ours, or the account the old Momentum site used. */
function imagekit_is_imagekit(string $url): bool
{
    $host = (string) parse_url($url, PHP_URL_HOST);
    return $host === 'ik.imagekit.io' || ($host !== '' && imagekit_endpoint() !== ''
        && $host === parse_url(imagekit_endpoint(), PHP_URL_HOST));
}

/** The same ImageKit photo at another size: imagekit_variant($url, 'w-640'). */
function imagekit_variant(string $url, string $transform): string
{
    $base = (string) preg_replace('~[?&]tr=[^&]*~', '', $url);
    return $base . (str_contains($base, '?') ? '&' : '?') . 'tr=' . $transform;
}

/**
 * Uploads one file — a local path or a public URL — and returns its ImageKit URL.
 *
 * @return array{url: string, fileId: string}|null
 */
function imagekit_upload(string $source, string $fileName, string $folder): ?array
{
    $result = imagekit_upload_many(['one' => [$source, $fileName, $folder]], 1);
    return $result['one'] ?? null;
}

/**
 * Uploads several files at once.
 *
 * @param array<string|int, array{0: string, 1: string, 2: string}> $jobs key => [source, file name, folder]
 * @return array<string|int, array{url: string, fileId: string}|null>
 */
function imagekit_upload_many(array $jobs, int $concurrency = 6): array
{
    $results = array_fill_keys(array_keys($jobs), null);
    if (!imagekit_ready() || !$jobs) {
        return $results;
    }
    $multi = curl_multi_init();
    $queue = $jobs;
    $active = [];

    $start = static function () use (&$queue, &$active, $multi): void {
        $key = array_key_first($queue);
        [$source, $fileName, $folder] = $queue[$key];
        unset($queue[$key]);
        $handle = curl_init(IMAGEKIT_UPLOAD_API);
        curl_setopt_array($handle, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_USERPWD        => IMAGEKIT_PRIVATE_KEY . ':',
            CURLOPT_TIMEOUT        => 90,
            CURLOPT_POSTFIELDS     => [
                // A URL is fetched by ImageKit itself; a local file is sent from here.
                'file'              => preg_match('~^https?://~i', $source) ? $source : new CURLFile($source, 'image/jpeg'),
                'fileName'          => $fileName,
                'folder'            => '/' . trim($folder, '/'),
                'useUniqueFileName' => 'true',
            ],
        ]);
        curl_multi_add_handle($multi, $handle);
        $active[spl_object_id($handle)] = [$key, $handle];
    };

    while ($queue && count($active) < $concurrency) {
        $start();
    }
    do {
        curl_multi_exec($multi, $running);
        curl_multi_select($multi, 1.0);
        while ($info = curl_multi_info_read($multi)) {
            $handle = $info['handle'];
            $id = spl_object_id($handle);
            [$key] = $active[$id];
            $body = json_decode((string) curl_multi_getcontent($handle), true);
            if ($info['result'] === CURLE_OK && curl_getinfo($handle, CURLINFO_RESPONSE_CODE) === 200
                && is_array($body) && !empty($body['url'])) {
                $results[$key] = ['url' => (string) $body['url'], 'fileId' => (string) ($body['fileId'] ?? '')];
            } else {
                error_log('ImageKit upload failed: ' . substr((string) curl_multi_getcontent($handle), 0, 300));
            }
            curl_multi_remove_handle($multi, $handle);
            curl_close($handle);
            unset($active[$id]);
            if ($queue) {
                $start();
            }
        }
    } while ($active);
    curl_multi_close($multi);
    return $results;
}

/** Vehicle photos not yet in our ImageKit library. */
function imagekit_waiting(): int
{
    if (!imagekit_ready()) {
        return (int) db()->query("SELECT COUNT(*) FROM vehicle_images WHERE path NOT LIKE 'https://ik.imagekit.io/%'")->fetchColumn();
    }
    $stmt = db()->prepare('SELECT COUNT(*) FROM vehicle_images WHERE path NOT LIKE ?');
    $stmt->execute([imagekit_endpoint() . '/%']);
    return (int) $stmt->fetchColumn();
}

/**
 * Moves vehicle photos into ImageKit, a batch at a time so it always finishes inside a
 * web request. Run it again to carry on. A photo on this server is uploaded from here;
 * a partner photo is fetched by ImageKit straight from the partner, at full size.
 * Local copies are deleted once ImageKit has them.
 *
 * @return array{moved: int, failed: int, left: int}
 */
function imagekit_transfer(int $seconds = 45, int $limit = 300, ?callable $say = null): array
{
    $say ??= static fn(string $line) => null;
    if (!imagekit_ready()) {
        $say('ImageKit is not set up: add IMAGEKIT_PRIVATE_KEY and IMAGEKIT_URL_ENDPOINT to .env.');
        return ['moved' => 0, 'failed' => 0, 'left' => imagekit_waiting()];
    }
    $pdo = db();
    $deadline = microtime(true) + max(5, $seconds);
    $update = $pdo->prepare('UPDATE vehicle_images SET path = ?, thumb_path = ? WHERE id = ?');
    $skip = [0];
    $moved = $failed = 0;

    while ($moved + $failed < $limit && microtime(true) < $deadline) {
        $batch = (int) min(24, $limit - $moved - $failed);
        $stmt = $pdo->prepare('SELECT i.id, i.vehicle_id, i.path, i.thumb_path, i.source_url, v.slug
            FROM vehicle_images i JOIN vehicles v ON v.id = i.vehicle_id
            WHERE i.path NOT LIKE ? AND i.id NOT IN (' . implode(',', $skip) . ')
            ORDER BY i.vehicle_id, i.sort_order, i.id LIMIT ' . $batch);
        $stmt->execute([imagekit_endpoint() . '/%']);
        $rows = $stmt->fetchAll();
        if (!$rows) {
            break;
        }
        $jobs = [];
        foreach ($rows as $row) {
            $path = (string) $row['path'];
            $local = APP_ROOT . '/' . ltrim($path, '/');
            $source = match (true) {
                !preg_match('~^https?://~i', $path) && is_file($local) => $local,
                // Partner and old-site photos: the original, not a resized copy.
                (string) $row['source_url'] !== ''                     => imagekit_original((string) $row['source_url']),
                default                                                => imagekit_original($path),
            };
            if (!preg_match('~^https?://~i', $source) && !is_file($source)) {
                $skip[] = (int) $row['id'];
                $failed++;
                continue;
            }
            $jobs[(int) $row['id']] = [$source, ($row['slug'] ?: 'lot-' . $row['vehicle_id']) . '.jpg',
                'vehicles/' . (int) $row['vehicle_id']];
        }
        foreach (imagekit_upload_many($jobs) as $imageId => $uploaded) {
            if ($uploaded === null) {
                $skip[] = (int) $imageId;
                $failed++;
                continue;
            }
            $update->execute([imagekit_variant($uploaded['url'], IMAGEKIT_FULL),
                imagekit_variant($uploaded['url'], IMAGEKIT_THUMB), $imageId]);
            foreach ($rows as $row) {
                if ((int) $row['id'] === (int) $imageId) {
                    imagekit_forget_local((string) $row['path'], (string) $row['thumb_path']);
                }
            }
            $moved++;
        }
    }
    $left = imagekit_waiting();
    $say(sprintf('Moved %d photos to ImageKit%s. %d still to go.', $moved, $failed ? " ({$failed} could not be fetched)" : '', $left));
    return ['moved' => $moved, 'failed' => $failed, 'left' => $left];
}

/**
 * Lots brought across from the old Momentum site already have their photos on ImageKit.
 * This points them there straight away, with no keys needed; imagekit_transfer() later
 * copies them into our own library.
 */
function imagekit_link_existing(): int
{
    $rows = db()->query("SELECT id, source_url FROM vehicle_images
        WHERE source_url LIKE 'https://ik.imagekit.io/%' AND path NOT LIKE 'https://ik.imagekit.io/%'")->fetchAll();
    $update = db()->prepare('UPDATE vehicle_images SET path = ?, thumb_path = ? WHERE id = ?');
    foreach ($rows as $row) {
        $url = imagekit_original((string) $row['source_url']);
        $update->execute([imagekit_variant($url, IMAGEKIT_FULL), imagekit_variant($url, IMAGEKIT_THUMB), (int) $row['id']]);
    }
    return count($rows);
}

/** The full-size original behind a resized ImageKit or Cloudinary URL. */
function imagekit_original(string $url): string
{
    if (str_contains($url, '/image/upload/')) {   // Cloudinary: drop the sizing, keep the version and file
        [$prefix, $rest] = explode('/image/upload/', $url, 2);
        $parts = explode('/', $rest);
        while ($parts && !preg_match('~^v\d+$~', $parts[0])) {
            array_shift($parts);
        }
        return $parts ? $prefix . '/image/upload/' . implode('/', $parts) : $url;
    }
    return imagekit_is_imagekit($url) ? (string) preg_replace('~[?&]tr=[^&]*~', '', $url) : $url;
}

/** Deletes the server's copy of a photo once ImageKit has it. */
function imagekit_forget_local(string ...$paths): void
{
    foreach ($paths as $path) {
        if ($path !== '' && !preg_match('~^https?://~i', $path) && str_starts_with(ltrim($path, '/'), 'uploads/vehicles/')) {
            @unlink(APP_ROOT . '/' . ltrim($path, '/'));
        }
    }
}

/**
 * The site's own pictures (hero, brand photos, logo) on ImageKit.
 *
 * @return array<string, string> assets-relative path => ImageKit URL
 */
function imagekit_asset_map(): array
{
    static $map = null;
    if ($map === null) {
        $map = is_file(IMAGEKIT_ASSET_MAP) ? (json_decode((string) file_get_contents(IMAGEKIT_ASSET_MAP), true) ?: []) : [];
    }
    return $map;
}

/** Uploads assets/img/*.jpg|png to ImageKit and records where they went. @return int uploaded */
function imagekit_upload_assets(?callable $say = null): int
{
    $say ??= static fn(string $line) => null;
    if (!imagekit_ready()) {
        return 0;
    }
    $map = imagekit_asset_map();
    $jobs = [];
    foreach (glob(APP_ROOT . '/assets/img/*.{jpg,jpeg,png,webp}', GLOB_BRACE) ?: [] as $file) {
        $relative = 'img/' . basename($file);
        if (!isset($map[$relative]) || !str_starts_with($map[$relative], imagekit_endpoint() . '/')) {
            $jobs[$relative] = [$file, basename($file), 'site'];
        }
    }
    $count = 0;
    foreach (imagekit_upload_many($jobs) as $relative => $uploaded) {
        if ($uploaded !== null) {
            // The logo never shows wider than about 150px; photos fill a phone or a laptop.
            $map[$relative] = imagekit_variant($uploaded['url'], str_contains($relative, 'logo') ? 'w-320' : 'w-1920');
            $count++;
        }
    }
    ksort($map);
    file_put_contents(IMAGEKIT_ASSET_MAP, json_encode($map, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    $say(sprintf('Uploaded %d site pictures to ImageKit (%d in total).', $count, count($map)));
    return $count;
}
