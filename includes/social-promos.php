<?php
/**
 * Promo pictures — Momentum's own posters ("SOLD" with a client review, "Cash deal" offers, …)
 * uploaded on Admin → Social media → Promo pictures and posted in the daily schedule: two of the
 * twelve slots (SOCIAL_SCHEDULE "promo") post the next picture in the queue to Facebook,
 * Instagram and Telegram. With the queue empty the slot posts a lot as usual — or, when
 * "post them again" is on, the picture posted longest ago (not within two weeks).
 */
declare(strict_types=1);

const PROMO_PLATFORMS = ['facebook', 'instagram', 'telegram'];
const PROMO_REPEAT_DAYS = 14;

/**
 * Saves an uploaded picture as a JPEG Instagram accepts (at most 1440 px wide, between 4:5 and
 * 1.91:1 — padded with white when it is taller or wider), on ImageKit when it is set up, else
 * in uploads/social. Returns its public address, or null with $error.
 */
function promo_save_image(string $tmpFile, string $name, string &$error = ''): ?string
{
    $source = @imagecreatefromstring((string) file_get_contents($tmpFile));
    if (!$source) {
        $error = $name . ' is not a picture (JPG, PNG or WebP).';
        return null;
    }
    [$w, $h] = [imagesx($source), imagesy($source)];
    $k = min(1, 1440 / $w, 1800 / $h);
    [$dw, $dh] = [(int) round($w * $k), (int) round($h * $k)];
    // The canvas: the picture, padded to Instagram's limits when it falls outside them.
    [$cw, $ch] = [$dw, $dh];
    if ($dw / $dh > 1.91) {
        $ch = (int) ceil($dw / 1.91);
    } elseif ($dw / $dh < 0.8) {
        $cw = (int) ceil($dh * 0.8);
    }
    $canvas = imagecreatetruecolor($cw, $ch);
    imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
    imagecopyresampled($canvas, $source, (int) (($cw - $dw) / 2), (int) (($ch - $dh) / 2), 0, 0, $dw, $dh, $w, $h);
    imagedestroy($source);

    $dir = APP_ROOT . '/uploads/social';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $file = 'promo-' . date('YmdHis') . '-' . bin2hex(random_bytes(3)) . '.jpg';
    imagejpeg($canvas, $dir . '/' . $file, 88);
    imagedestroy($canvas);
    if (function_exists('imagekit_ready') && imagekit_ready() && ($uploaded = imagekit_upload($dir . '/' . $file, $file, 'social'))) {
        @unlink($dir . '/' . $file);
        return (string) $uploaded['url'];
    }
    return absolute_link(url('uploads/social/' . $file));
}

/** Adds pictures to the end of the queue. Returns how many were added. */
function promo_add(array $urls, string $caption = ''): int
{
    $pdo = db();
    $position = (int) $pdo->query('SELECT COALESCE(MAX(position), 0) FROM social_promos')->fetchColumn();
    $insert = $pdo->prepare('INSERT INTO social_promos (image_url, caption, position) VALUES (?, ?, ?)');
    foreach ($urls as $url) {
        $insert->execute([$url, trim($caption) !== '' ? trim($caption) : null, ++$position]);
    }
    return count($urls);
}

/** The next picture to post: the first queued one, else (when repeating is on) the one posted longest ago. */
function promo_next(): ?array
{
    if (!has_tables('social_promos')) {
        return null;
    }
    $pdo = db();
    $next = $pdo->query("SELECT * FROM social_promos WHERE status = 'queued' ORDER BY position, id LIMIT 1")->fetch();
    if (!$next && setting('promo_repeat', '1') === '1') {
        $next = $pdo->query("SELECT * FROM social_promos WHERE status = 'posted' AND posted_at < NOW() - INTERVAL " . PROMO_REPEAT_DAYS . " DAY
            ORDER BY posted_at, id LIMIT 1")->fetch();
    }
    return $next ?: null;
}

/** The words that go with a picture: its own caption, else Momentum's line, with the site and WhatsApp. */
function promo_caption(array $promo, string $platform): string
{
    $caption = trim((string) ($promo['caption'] ?? ''));
    if ($caption === '') {
        $caption = 'Excellence, honesty and integrity. Every auction, every week. 🚗🔨';
    }
    $link = absolute_link(url('inventory.php')) . '?utm_source=' . $platform . '&utm_medium=social&utm_campaign=promo';
    return $caption . "\n\n👉 See what is on auction: " . ($platform === 'instagram' ? 'link in bio (momentumauctions.co.za)' : $link)
        . "\n💬 WhatsApp: " . whatsapp_url()
        . "\n\n#MomentumAuctions #VehicleAuctions #CarsForSale #BakkiesForSale #TrucksForSale #SouthAfrica";
}

/**
 * Posts a picture (the next one, or the one given) to Facebook, Instagram and Telegram.
 *
 * @return array<string, string> platform => what happened
 */
function promo_post(?int $id = null): array
{
    $promo = $id !== null && has_tables('social_promos')
        ? (db()->query('SELECT * FROM social_promos WHERE id = ' . (int) $id)->fetch() ?: null)
        : promo_next();
    if (!$promo) {
        return ['all' => 'No promo picture waiting.'];
    }
    $c = social_config();
    $report = [];
    foreach (PROMO_PLATFORMS as $platform) {
        if (!social_connected($platform) || !$c['auto'][$platform]) {
            continue;
        }
        $caption = promo_caption($promo, $platform);
        $result = social_post_to($platform, [(string) $promo['image_url']], $caption);
        social_log($platform, 'promo', null, $result, $caption);
        $report[$platform] = $result['ok'] ? 'posted promo picture #' . $promo['id'] : 'failed: ' . $result['error'];
    }
    if (!$report) {
        return ['all' => 'No platform connected to post the promo picture to.'];
    }
    if (array_filter($report, static fn($r) => str_starts_with($r, 'posted'))) {
        db()->prepare("UPDATE social_promos SET status = 'posted', posted_at = NOW(), post_count = post_count + 1 WHERE id = ?")->execute([(int) $promo['id']]);
    }
    return $report;
}
