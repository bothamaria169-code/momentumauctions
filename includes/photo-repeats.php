<?php
/**
 * Photos that are already on another vehicle. A dealer or partner often reuses a picture (a
 * stock photo, the same car listed twice, a photo copied from an older listing), so new stock
 * can arrive with photos Momentum already shows on a different vehicle.
 *
 * Each photo gets a fingerprint (vehicle_images.fingerprint): a 64-bit "difference hash" of the
 * picture shrunk to 9×8 grey pixels. A photo saved again, resized, re-compressed or moved to
 * ImageKit keeps nearly the same fingerprint; a different photo does not. Two photos count as
 * the same when at most PHOTO_SAME_BITS of the 64 bits differ.
 *
 * Admin → Approve new stock marks the repeated photos on each waiting lot and offers to delete
 * just those, so the rest can be approved. Fingerprints are worked out when a photo is added
 * from an upload, and for every other photo (imports, dealer stock, older stock) a few at a time:
 * on the approve page, and by the "photo_fingerprints" background job.
 */
declare(strict_types=1);

/** How many of the 64 bits may differ for two photos to count as the same picture. */
const PHOTO_SAME_BITS = 6;

/** Fingerprint stored when a photo could not be read, so it is not fetched again and again. */
const PHOTO_FP_UNREADABLE = '-';

function photo_fp_ready(): bool
{
    return has_column('vehicle_images', 'fingerprint') && function_exists('imagecreatefromstring');
}

/** The 16-hex-digit fingerprint of a picture, or null when it is not a readable image. */
function photo_fp_bytes(string $bytes): ?string
{
    $src = $bytes !== '' ? @imagecreatefromstring($bytes) : false;
    if (!$src) {
        return null;
    }
    $small = imagecreatetruecolor(9, 8);
    imagecopyresampled($small, $src, 0, 0, 0, 0, 9, 8, imagesx($src), imagesy($src));
    imagedestroy($src);
    $bits = '';
    for ($y = 0; $y < 8; $y++) {
        $row = [];
        for ($x = 0; $x < 9; $x++) {
            $c = imagecolorat($small, $x, $y);
            $row[] = (($c >> 16) & 255) * 299 + (($c >> 8) & 255) * 587 + ($c & 255) * 114;
        }
        for ($x = 0; $x < 8; $x++) {
            $bits .= $row[$x] > $row[$x + 1] ? '1' : '0';
        }
    }
    imagedestroy($small);
    return str_pad(base_convert(substr($bits, 0, 32), 2, 16), 8, '0', STR_PAD_LEFT)
        . str_pad(base_convert(substr($bits, 32), 2, 16), 8, '0', STR_PAD_LEFT);
}

/** How many bits two fingerprints differ by (64 when either is missing). */
function photo_fp_distance(string $a, string $b): int
{
    if (strlen($a) !== 16 || strlen($b) !== 16) {
        return 64;
    }
    return substr_count(decbin(hexdec(substr($a, 0, 8)) ^ hexdec(substr($b, 0, 8))), '1')
        + substr_count(decbin(hexdec(substr($a, 8)) ^ hexdec(substr($b, 8))), '1');
}

/** A small copy of the photo to fingerprint: the ImageKit thumbnail size, the address as it is, or the file here. */
function photo_fp_source(array $image): string
{
    $path = (string) ($image['thumb_path'] ?: $image['path']);
    if (preg_match('~^https?://~i', $path)) {
        return function_exists('imagekit_is_imagekit') && imagekit_is_imagekit($path) ? imagekit_variant($path, 'w-160') : $path;
    }
    return APP_ROOT . '/' . ltrim($path, '/');
}

/**
 * Works out missing fingerprints: the given vehicles' photos first, then any others, until
 * $limit photos or $seconds have gone. Returns how many were done.
 * @param list<int> $vehicleIds
 */
function photo_fp_fill(int $limit = 200, float $seconds = 20.0, array $vehicleIds = []): int
{
    if (!photo_fp_ready()) {
        return 0;
    }
    $pdo = db();
    $start = microtime(true);
    $save = $pdo->prepare('UPDATE vehicle_images SET fingerprint = ? WHERE id = ?');
    $done = 0;
    $ids = array_values(array_filter(array_map('intval', $vehicleIds)));
    $orders = $ids ? ['vehicle_id IN (' . implode(',', $ids) . ')', '1'] : ['1'];
    foreach ($orders as $where) {
        while ($done < $limit && microtime(true) - $start < $seconds) {
            $batch = $pdo->query("SELECT id, path, thumb_path FROM vehicle_images WHERE fingerprint IS NULL AND {$where} ORDER BY id DESC LIMIT 8")->fetchAll();
            if (!$batch) {
                break;
            }
            $remote = [];
            foreach ($batch as $image) {
                $source = photo_fp_source($image);
                if (preg_match('~^https?://~i', $source)) {
                    $remote[(int) $image['id']] = $source;
                } else {
                    $bytes = is_file($source) ? (string) file_get_contents($source) : '';
                    $save->execute([photo_fp_bytes($bytes) ?? PHOTO_FP_UNREADABLE, (int) $image['id']]);
                    $done++;
                }
            }
            if ($remote) {
                $got = dealer_http_get_many(array_values(array_unique($remote)), 15);
                foreach ($remote as $id => $url) {
                    $save->execute([photo_fp_bytes((string) ($got[$url] ?? '')) ?? PHOTO_FP_UNREADABLE, $id]);
                    $done++;
                }
            }
        }
    }
    return $done;
}

/** Saves a fingerprint worked out from an uploaded file (nothing when there is none). */
function photo_fp_note(int $imageId, ?string $fp): void
{
    if ($imageId > 0 && $fp !== null && photo_fp_ready()) {
        db()->prepare('UPDATE vehicle_images SET fingerprint = ? WHERE id = ?')->execute([$fp, $imageId]);
    }
}

/** Photos still without a fingerprint. */
function photo_fp_waiting(): int
{
    return photo_fp_ready() ? (int) db()->query('SELECT COUNT(*) FROM vehicle_images WHERE fingerprint IS NULL')->fetchColumn() : 0;
}

/**
 * The given vehicles' photos that are already on another vehicle, or twice on the same one.
 * @param list<int> $vehicleIds
 * @return array<int, array<int, array{vehicle_id: int, title: string, status: string, edit: string, self: bool}>>
 *         vehicle id => [image id => the other vehicle it is on]
 */
function photo_repeats(array $vehicleIds): array
{
    $ids = array_values(array_filter(array_map('intval', $vehicleIds)));
    if (!$ids || !photo_fp_ready()) {
        return [];
    }
    $pdo = db();
    $all = $pdo->query("SELECT i.id, i.vehicle_id, i.fingerprint FROM vehicle_images i WHERE i.fingerprint IS NOT NULL AND i.fingerprint <> '" . PHOTO_FP_UNREADABLE . "'")->fetchAll();
    $mine = array_flip($ids);
    // Two fingerprints at most 6 bits apart share at least 2 of their 8 bytes, so each photo is
    // only compared with the photos that share a byte with it in the same place.
    $index = [];
    foreach ($all as $n => $photo) {
        foreach (str_split((string) $photo['fingerprint'], 2) as $pos => $byte) {
            $index[$pos . $byte][] = $n;
        }
    }
    $out = [];
    $vehicles = [];
    foreach ($all as $photo) {
        $vid = (int) $photo['vehicle_id'];
        if (!isset($mine[$vid])) {
            continue;
        }
        $seen = [];
        foreach (str_split((string) $photo['fingerprint'], 2) as $pos => $byte) {
            foreach ($index[$pos . $byte] ?? [] as $n) {
                $seen[$n] = ($seen[$n] ?? 0) + 1;
            }
        }
        foreach ($seen as $n => $shared) {
            $other = $all[$n];
            $oid = (int) $other['vehicle_id'];
            // The same photo twice on one lot: the later copy is the repeat.
            $self = $oid === $vid;
            if ($shared < 2 || ($self && (int) $other['id'] >= (int) $photo['id']) || photo_fp_distance((string) $photo['fingerprint'], (string) $other['fingerprint']) > PHOTO_SAME_BITS) {
                continue;
            }
            // Between two waiting lots, the photo counts against the newer one only.
            if (isset($mine[$oid]) && $oid > $vid) {
                continue;
            }
            $vehicles[$oid] ??= $pdo->query('SELECT * FROM vehicles WHERE id = ' . $oid)->fetch() ?: null;
            if (!$vehicles[$oid]) {
                continue;
            }
            $out[$vid][(int) $photo['id']] = ['vehicle_id' => $oid, 'title' => vehicle_title($vehicles[$oid]),
                'status' => (string) $vehicles[$oid]['status'], 'edit' => url('admin/vehicle-edit.php', ['id' => $oid]), 'self' => $self];
            break;
        }
    }
    return $out;
}

/** Deletes some of one vehicle's photos (files here are removed too). Returns how many went. */
function photo_delete(int $vehicleId, array $imageIds): int
{
    $pdo = db();
    $find = $pdo->prepare('SELECT * FROM vehicle_images WHERE id = ? AND vehicle_id = ?');
    $gone = 0;
    foreach (array_map('intval', $imageIds) as $imageId) {
        $find->execute([$imageId, $vehicleId]);
        if ($image = $find->fetch()) {
            foreach ([$image['path'], $image['thumb_path']] as $file) {
                if ($file && !preg_match('~^https?://~', (string) $file)) {
                    @unlink(APP_ROOT . '/' . $file);
                }
            }
            $pdo->prepare('DELETE FROM vehicle_images WHERE id = ?')->execute([$imageId]);
            $gone++;
        }
    }
    return $gone;
}
