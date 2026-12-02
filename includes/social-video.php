<?php
/**
 * Builds a vertical 1080×1920 slideshow video of a lot (or of the lots closing soon), for
 * YouTube Shorts, with nothing but PHP's GD: no ffmpeg, which shared hosting rarely has.
 *
 * The video is Motion-JPEG in an AVI file — every frame a JPEG — which YouTube accepts and
 * converts like any upload. Layout: an opening card (what and how much), each photo slowly
 * zooming in under the lot's title, price and closing time, and a closing card (how to bid).
 * Fonts are Big Shoulders and Work Sans (SIL Open Font License) in assets/fonts.
 */
declare(strict_types=1);

const VIDEO_W = 1080;
const VIDEO_H = 1920;

/**
 * Two kinds of file from the same frames (always composed at 1080×1920):
 *   youtube — 6 fps at full size: YouTube takes the AVI as it is.
 *   reel    — 24 fps at 720×1280: Instagram Reels and TikTok need 23+ fps and MP4, so this is
 *             converted to H.264 MP4 by ImageKit (includes/social-reels.php). Smaller frames
 *             keep the upload to a few tens of MB.
 */
const VIDEO_PROFILES = [
    'youtube' => ['fps' => 6,  'w' => 1080, 'h' => 1920, 'quality' => 72],
    'reel'    => ['fps' => 24, 'w' => 720,  'h' => 1280, 'quality' => 55],
    // For ImageKit's conversion: under 1280×720 counts as SD there, half the video units.
    'reel_sd' => ['fps' => 24, 'w' => 540,  'h' => 960,  'quality' => 60],
];

function video_writer(string $profile): MjpegAviWriter
{
    $p = VIDEO_PROFILES[$profile] ?? VIDEO_PROFILES['youtube'];
    return new MjpegAviWriter($p['w'], $p['h'], $p['fps'], $p['quality']);
}
/**
 * The look of lot videos. 'sales' opens straight on the vehicle with a hook line, puts one
 * selling point on each photo and ends on a call to act; 'classic' is the original title
 * card, photos and contact card.
 */
const VIDEO_STYLE = 'sales';

const VIDEO_PHOTO_SECONDS = 3.2;
const VIDEO_MAX_PHOTOS = 6;

/**
 * How long each part of a lot video lasts. Reels and TikTok get a quick 15 seconds — short
 * videos are watched to the end, which is what the feeds reward; YouTube Shorts keep 25.
 */
const VIDEO_TIMING = [
    'long'  => ['intro' => 2.6, 'photo' => VIDEO_PHOTO_SECONDS, 'outro' => 3.0, 'photos' => VIDEO_MAX_PHOTOS],
    'short' => ['intro' => 2.0, 'photo' => 2.6, 'outro' => 2.4, 'photos' => 4],
];

/** @return array{display: string, bold: string, regular: string} */
function video_fonts(): array
{
    $dir = APP_ROOT . '/assets/fonts/';
    return ['display' => $dir . 'BigShoulders-Bold.ttf', 'bold' => $dir . 'WorkSans-Bold.ttf', 'regular' => $dir . 'WorkSans-Regular.ttf'];
}

/**
 * Builds the video file for a post.
 *
 * @param list<array<string, mixed>> $lots  one lot (lot of the day) or several (closing soon)
 * @return array{ok: bool, path: string, seconds: float, error: string}
 */
function video_build(array $lots, string $kind, string $profile = 'youtube', string $length = 'long'): array
{
    $timing = VIDEO_TIMING[$length] ?? VIDEO_TIMING['long'];
    if (!$lots) {
        return ['ok' => false, 'path' => '', 'seconds' => 0.0, 'error' => 'No lots to put in the video'];
    }
    if (!function_exists('imagettftext') || !is_file(video_fonts()['display'])) {
        return ['ok' => false, 'path' => '', 'seconds' => 0.0, 'error' => 'PHP GD with FreeType, or the fonts in assets/fonts, are missing'];
    }
    @set_time_limit(300);

    // What each slide shows: for the lot of the day its photos, for closing soon one per lot.
    $slides = [];
    if ($kind === 'closing') {
        // One lot per model, as in the photo posts: five identical tippers make a dull video.
        $seen = [];
        foreach ($lots as $lot) {
            $model = mb_strtolower(vehicle_title($lot));
            if (!isset($seen[$model]) && count($slides) < $timing['photos']) {
                $seen[$model] = true;
                $slides[] = [$lot, $lot['cover'] ?? null];
            }
        }
    } else {
        foreach (array_slice(array_column(vehicle_images((int) $lots[0]['id']), 'path'), 0, $timing['photos']) as $path) {
            $slides[] = [$lots[0], $path];
        }
    }
    $writer = video_writer($profile);
    $fps = $writer->rate();
    $frame = imagecreatetruecolor(VIDEO_W, VIDEO_H);
    $sales = VIDEO_STYLE === 'sales';

    if (!$sales) {
        video_card_intro($frame, $lots, $kind);
        $writer->addFrame($frame, (int) round($timing['intro'] * $fps));
    }
    $points = $sales && $kind !== 'closing' ? video_sales_points($lots[0]) : [];

    $photoFrames = (int) round($timing['photo'] * $fps);
    $k = $writer->width() / VIDEO_W;
    $small = imagecreatetruecolor($writer->width(), $writer->height());
    $used = 0;
    foreach ($slides as [$lot, $path]) {
        $photo = video_load_photo((string) $path);
        if (!$photo) {
            continue;
        }
        $overlay = video_overlay($lot, $kind === 'closing');
        $rects = [];
        if ($sales && $used === 0) {
            // The first second decides whether anyone keeps watching: open on the vehicle with a hook.
            $rects[] = video_hook_box($overlay, $kind === 'closing' ? video_closing_hook($lots) : video_hook($lot));
        } elseif ($points !== []) {
            $rects[] = video_callout($overlay, $points[($used - 1) % count($points)]);
        }
        $overlay = video_resize($overlay, $k);
        $rects = array_map(static fn(array $r) => array_map(static fn($n) => (int) round($n * $k), $r), $rects);
        $scaled = video_scale_photo($photo, $k);
        imagedestroy($photo);
        $pan = $used % 2 === 0 ? 1 : -1;   // alternate the direction from photo to photo
        // The hook photo stays up a little longer so the line can be read.
        $frames = $sales && $used === 0 ? (int) round($photoFrames * 1.25) : $photoFrames;
        for ($i = 0; $i < $frames; $i++) {
            video_photo_frame($small, $scaled, $overlay, $i / max(1, $frames - 1), $pan, $rects);
            $writer->addFrame($small);
        }
        imagedestroy($scaled);
        imagedestroy($overlay);
        $used++;
    }
    if ($used === 0) {
        $writer->discard();
        return ['ok' => false, 'path' => '', 'seconds' => 0.0, 'error' => 'None of the photos could be loaded'];
    }

    $sales ? video_card_outro_sales($frame, $kind === 'closing' ? null : $lots[0]) : video_card_outro($frame);
    $writer->addFrame($frame, (int) round($timing['outro'] * $fps));
    imagedestroy($frame);

    $path = $writer->finish();
    return ['ok' => true, 'path' => $path, 'seconds' => $writer->frames() / $fps, 'error' => ''];
}

/** Downloads a photo (full size, as JPEG) into a GD image. */
function video_load_photo(string $path): ?GdImage
{
    if ($path === '') {
        return null;
    }
    $url = social_image_url($path, 'youtube');
    $url = preg_replace('/([?&]tr=)w-1080/', '$1w-1400', $url) ?? $url;   // a little extra for the zoom
    $handle = curl_init($url);
    curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_FOLLOWLOCATION => true]);
    $body = (string) curl_exec($handle);
    $ok = curl_getinfo($handle, CURLINFO_RESPONSE_CODE) === 200;
    curl_close($handle);
    $image = $ok && $body !== '' ? @imagecreatefromstring($body) : false;
    return $image ?: null;
}

/** Colours on a frame (GD allocates per image). */
function video_colour(GdImage $im, string $hex, int $alpha = 0): int
{
    [$r, $g, $b] = sscanf(ltrim($hex, '#'), '%02x%02x%02x');
    return imagecolorallocatealpha($im, $r, $g, $b, $alpha);
}

/** Writes text, wrapped to $width, and returns the y below it. */
function video_text(GdImage $im, string $text, string $font, float $size, int $x, int $y, int $width, int $colour, int $maxLines = 3, string $align = 'left'): int
{
    $words = preg_split('/\s+/', trim($text)) ?: [];
    $lines = [];
    $line = '';
    foreach ($words as $word) {
        $try = $line === '' ? $word : $line . ' ' . $word;
        $box = imagettfbbox($size, 0, $font, $try);
        if ($box[2] - $box[0] > $width && $line !== '') {
            $lines[] = $line;
            $line = $word;
        } else {
            $line = $try;
        }
    }
    if ($line !== '') {
        $lines[] = $line;
    }
    if (count($lines) > $maxLines) {
        $lines = array_slice($lines, 0, $maxLines);
        $lines[$maxLines - 1] = rtrim($lines[$maxLines - 1], ' ,.-') . '…';
    }
    $lineHeight = (int) round($size * 1.22);
    foreach ($lines as $text) {
        $box = imagettfbbox($size, 0, $font, $text);
        $textWidth = $box[2] - $box[0];
        $left = match ($align) {
            'center' => $x + (int) (($width - $textWidth) / 2),
            'right'  => $x + $width - $textWidth,
            default  => $x,
        };
        $y += $lineHeight;
        imagettftext($im, $size, 0, $left, $y, $colour, $font, $text);
    }
    return $y;
}

/** A rounded, filled box. */
function video_box(GdImage $im, int $x1, int $y1, int $x2, int $y2, int $radius, int $colour): void
{
    imagefilledrectangle($im, $x1 + $radius, $y1, $x2 - $radius, $y2, $colour);
    imagefilledrectangle($im, $x1, $y1 + $radius, $x2, $y2 - $radius, $colour);
    foreach ([[$x1 + $radius, $y1 + $radius], [$x2 - $radius, $y1 + $radius], [$x1 + $radius, $y2 - $radius], [$x2 - $radius, $y2 - $radius]] as [$cx, $cy]) {
        imagefilledellipse($im, $cx, $cy, $radius * 2, $radius * 2, $colour);
    }
}

/** The Momentum logo, centred at the top of a frame. */
function video_logo(GdImage $im, int $y, int $height): void
{
    $logo = @imagecreatefrompng(APP_ROOT . '/assets/img/momentum-logo.png');
    if (!$logo) {
        return;
    }
    $width = (int) round(imagesx($logo) * $height / imagesy($logo));
    imagecopyresampled($im, $logo, (int) ((VIDEO_W - $width) / 2), $y, 0, 0, $width, $height, imagesx($logo), imagesy($logo));
    imagedestroy($logo);
}

/** The price line for a lot: "Opening bid R275 000" or "Current bid R301 000". */
function video_price(array $lot): array
{
    $hasBid = (float) ($lot['current_bid'] ?? 0) > 0;
    return [$hasBid ? 'CURRENT BID' : 'OPENING BID', format_rand((float) ($hasBid ? $lot['current_bid'] : $lot['starting_bid']))];
}

function video_card_intro(GdImage $im, array $lots, string $kind): void
{
    $f = video_fonts();
    imagefilledrectangle($im, 0, 0, VIDEO_W, VIDEO_H, video_colour($im, '#0e0e2b'));
    imagefilledrectangle($im, 0, 0, VIDEO_W, 14, video_colour($im, '#c8102e'));
    video_box($im, 250, 230, 830, 520, 140, video_colour($im, '#ffffff'));
    video_logo($im, 290, 170);

    $white = video_colour($im, '#ffffff');
    $green = video_colour($im, '#c8102e');
    $muted = video_colour($im, '#b8b8d0');
    if ($kind === 'closing') {
        $y = video_text($im, 'CLOSING SOON', $f['display'], 120, 80, 700, 920, $green, 1, 'center');
        $y = video_text($im, count($lots) . ' lots closing in the next day — last chance to bid', $f['bold'], 46, 100, $y + 40, 880, $white, 3, 'center');
        $first = $lots[0];
        video_text($im, 'First lot closes ' . format_datetime($first['auction_ends_at'], 'l j M \a\t H:i'), $f['regular'], 38, 100, $y + 60, 880, $muted, 2, 'center');
        return;
    }
    $lot = $lots[0];
    $y = video_text($im, 'LOT OF THE DAY', $f['display'], 96, 80, 690, 920, $green, 1, 'center');
    $y = video_text($im, vehicle_title($lot), $f['display'], 104, 80, $y + 40, 920, $white, 3, 'center');
    [$label, $amount] = video_price($lot);
    video_box($im, 190, $y + 80, 890, $y + 330, 28, $green);
    video_text($im, $label, $f['bold'], 36, 190, $y + 95, 700, video_colour($im, '#0e0e2b'), 1, 'center');
    video_text($im, $amount, $f['display'], 120, 190, $y + 150, 700, video_colour($im, '#0e0e2b'), 1, 'center');
    video_text($im, 'Closes ' . format_datetime($lot['auction_ends_at'], 'l j M \a\t H:i'), $f['regular'], 40, 100, $y + 400, 880, $muted, 2, 'center');
}

function video_card_outro(GdImage $im): void
{
    $f = video_fonts();
    imagefilledrectangle($im, 0, 0, VIDEO_W, VIDEO_H, video_colour($im, '#0e0e2b'));
    video_box($im, 250, 380, 830, 670, 140, video_colour($im, '#ffffff'));
    video_logo($im, 440, 170);
    $white = video_colour($im, '#ffffff');
    $green = video_colour($im, '#c8102e');
    $y = video_text($im, 'REGISTER · BID · DRIVE', $f['display'], 78, 40, 800, 1000, $green, 2, 'center');
    $y = video_text($im, 'Bid online at', $f['regular'], 44, 60, $y + 70, 960, $white, 1, 'center');
    $y = video_text($im, parse_url(absolute_url(''), PHP_URL_HOST) ?: 'momentumauctions.co.za', $f['bold'], 64, 60, $y + 10, 960, $white, 1, 'center');
    $y = video_text($im, 'Call ' . COMPANY_PHONE, $f['bold'], 52, 60, $y + 80, 960, $green, 1, 'center');
    video_text($im, 'Free delivery anywhere in South Africa', $f['regular'], 38, 60, $y + 60, 960, video_colour($im, '#b8b8d0'), 2, 'center');
}

/**
 * The text that sits over every photo of a lot: Momentum and the lot number at the top, the
 * title, price and closing time at the bottom, on dark bands so it reads on any photo.
 */
function video_overlay(array $lot, bool $closing): GdImage
{
    $f = video_fonts();
    $im = imagecreatetruecolor(VIDEO_W, VIDEO_H);

    // Top band: logo and lot number.
    imagefilledrectangle($im, 0, 0, VIDEO_W, 250, video_colour($im, '#0e0e2b'));
    video_box($im, 60, 55, 420, 195, 70, video_colour($im, '#ffffff'));
    $logo = @imagecreatefrompng(APP_ROOT . '/assets/img/momentum-logo.png');
    if ($logo) {
        imagecopyresampled($im, $logo, 90, 70, 0, 0, 300, (int) round(300 * imagesy($logo) / imagesx($logo)), imagesx($logo), imagesy($logo));
        imagedestroy($logo);
    }
    if (!empty($lot['lot_number'])) {
        video_box($im, 700, 80, 1020, 170, 18, video_colour($im, '#c8102e'));
        video_text($im, 'LOT ' . $lot['lot_number'], $f['display'], 54, 700, 82, 320, video_colour($im, '#0e0e2b'), 1, 'center');
    }

    // Bottom band: title, price tag, closing time.
    imagefilledrectangle($im, 0, 1300, VIDEO_W, VIDEO_H, video_colour($im, '#0e0e2b'));
    imagefilledrectangle($im, 0, 1300, VIDEO_W, 1306, video_colour($im, '#c8102e'));
    $white = video_colour($im, '#ffffff');
    $green = video_colour($im, '#c8102e');
    $y = video_text($im, vehicle_title($lot), $f['display'], 84, 60, 1320, 960, $white, 2);
    [$label, $amount] = video_price($lot);
    video_box($im, 60, $y + 40, 700, $y + 200, 20, $green);
    video_text($im, $label, $f['bold'], 30, 90, $y + 48, 600, video_colour($im, '#0e0e2b'), 1);
    video_text($im, $amount, $f['display'], 84, 90, $y + 82, 600, video_colour($im, '#0e0e2b'), 1);
    $closes = ($closing ? 'Closes ' . format_datetime($lot['auction_ends_at'], 'H:i \o\n l j M') : 'Closes ' . format_datetime($lot['auction_ends_at'], 'l j M \a\t H:i'));
    video_text($im, $closes, $f['bold'], 36, 60, $y + 240, 960, video_colour($im, '#b8b8d0'), 1);
    return $im;
}

/** The photo area: under the top band to the bottom band, plus a little behind both. */
const VIDEO_AREA_Y = 180;
const VIDEO_AREA_H = 1220;

/**
 * Scales a photo once to cover the photo area with room to spare, so each frame only has to
 * cut a window out of it (a slow pan) instead of resampling the whole photo every frame.
 */
function video_scale_photo(GdImage $photo, float $k = 1.0): GdImage
{
    $sw = imagesx($photo);
    $sh = imagesy($photo);
    $scale = max(VIDEO_W * $k * 1.12 / $sw, VIDEO_AREA_H * $k * 1.04 / $sh);
    $w = (int) ceil($sw * $scale);
    $h = (int) ceil($sh * $scale);
    $scaled = imagecreatetruecolor($w, $h);
    imagecopyresampled($scaled, $photo, 0, 0, 0, 0, $w, $h, $sw, $sh);
    return $scaled;
}

/** One frame of a photo, the window moved $t (0–1) of the way across, then the text bands. */
function video_photo_frame(GdImage $frame, GdImage $scaled, GdImage $overlay, float $t, int $direction, array $rects = []): void
{
    // Everything in the frame's own size: 1080 wide for YouTube, 720 for reels.
    $k = imagesx($frame) / VIDEO_W;
    $w = imagesx($frame);
    $areaY = (int) round(VIDEO_AREA_Y * $k);
    $areaH = (int) round(VIDEO_AREA_H * $k);
    $spareX = imagesx($scaled) - $w;
    $spareY = imagesy($scaled) - $areaH;
    $x = (int) round($spareX * ($direction > 0 ? $t : 1 - $t));
    imagecopy($frame, $scaled, 0, $areaY, $x, (int) ($spareY / 2), $w, $areaH);
    // Only the two bands carry text; copying just them keeps each frame quick.
    $top = (int) round(250 * $k);
    $bottom = (int) round(1300 * $k);
    imagecopy($frame, $overlay, 0, 0, 0, 0, $w, $top);
    imagecopy($frame, $overlay, 0, $bottom, 0, $bottom, $w, imagesy($frame) - $bottom);
    // Sales stickers (hook, selling point) drawn on the overlay over the photo area.
    foreach ($rects as [$x1, $y1, $x2, $y2]) {
        imagecopy($frame, $overlay, $x1, $y1, $x1, $y1, $x2 - $x1, $y2 - $y1);
    }
}

// ── Sales style ───────────────────────────────────────────────

/** The opening line over the first photo: the reason to keep watching. */
function video_hook(array $lot): string
{
    $hasBid = (float) ($lot['current_bid'] ?? 0) > 0;
    $price = format_rand((float) ($hasBid ? $lot['current_bid'] : $lot['starting_bid']));
    $hours = (int) floor(((int) strtotime((string) $lot['auction_ends_at']) - time()) / 3600);
    $bids = (int) ($lot['bid_count'] ?? 0);
    if ($hours >= 0 && $hours < 24) {
        return 'CLOSES IN ' . max(1, $hours) . ' HOUR' . ($hours === 1 ? '' : 'S') . ' - FROM ' . $price;
    }
    if ($bids >= 2) {
        return $bids . ' BIDS ALREADY - STILL ONLY ' . $price;
    }
    $hooks = $hasBid
        ? ['WOULD YOU PAY ' . $price . ' FOR THIS?', 'DEALER PRICE? NO. AUCTION PRICE.', 'THIS ONE WON\'T LAST']
        : ['NO BIDS YET - OPENING AT ' . $price, 'WOULD YOU PAY ' . $price . ' FOR THIS?', 'BIDDING OPENS AT ' . $price];
    return $hooks[(int) date('G') % count($hooks)];
}

/** The opening line for the closing-soon roundup. */
function video_closing_hook(array $lots): string
{
    return 'LAST CHANCE - ' . count($lots) . ' LOTS CLOSING SOON';
}

/** The largest font size (from $size down) at which $text fits on one line of $width. */
function video_fit(string $text, string $font, int $size, int $width): int
{
    while ($size > 30) {
        $box = imagettfbbox($size, 0, $font, $text);
        if ($box[2] - $box[0] <= $width) {
            break;
        }
        $size -= 4;
    }
    return $size;
}

/** Keeps a rand amount on one line when text wraps ("R185 000" never splits). */
function video_nowrap(string $text): string
{
    return (string) preg_replace('/(R\d{1,3})[ \x{00A0}](\d{3})/u', "$1\u{2009}$2", $text);
}

/** One selling point per photo, strongest first. @return list<string> */
function video_sales_points(array $lot): array
{
    // Live lots lead with bidding; Pre-Auction is only a selling point before a lot goes on auction.
    $offer = pre_auction_offer($lot);
    $live = in_array(auction_state($lot), ['live', 'closing'], true);
    return array_values(array_filter([
        $live ? 'BID ONLINE FROM YOUR PHONE' : ($offer['can'] ? 'PRE-AUCTION ' . format_rand($offer['price']) : ''),
        'FINANCE - NO CREDIT CHECK',
        (int) ($lot['mileage'] ?? 0) > 0 ? 'ONLY ' . strtoupper(format_km($lot['mileage'])) : '',
        'FREE DELIVERY ANYWHERE IN SA',
        !empty($lot['transmission']) ? strtoupper(nice_label((string) $lot['transmission'])) . (!empty($lot['fuel_type']) ? ' - ' . strtoupper(nice_label((string) $lot['fuel_type'])) : '') : '',
    ]));
}

/** A big yellow hook box across the middle of the photo. @return array{int,int,int,int} */
function video_hook_box(GdImage $im, string $text): array
{
    $f = video_fonts();
    [$x1, $y1, $x2, $y2] = [50, 420, 1030, 820];
    imagefilledrectangle($im, $x1, $y1, $x2, $y2, video_colour($im, '#ffd23f'));
    imagefilledrectangle($im, $x1, $y2 - 14, $x2, $y2, video_colour($im, '#e0b520'));
    $ink = video_colour($im, '#0e0e2b');
    // Vertically centre two or three lines of the hook in the box.
    $size = mb_strlen($text) > 34 ? 78 : 92;
    $lines = min(3, (int) ceil(mb_strlen($text) / ($size > 80 ? 16 : 20)));
    $top = $y1 + (int) (($y2 - $y1 - $lines * $size * 1.22) / 2) - 12;
    video_text($im, video_nowrap($text), $f['display'], $size, $x1 + 40, $top, $x2 - $x1 - 80, $ink, 3, 'center');
    return [$x1, $y1, $x2 + 1, $y2 + 1];
}

/** A green selling-point sticker near the top of the photo. @return array{int,int,int,int} */
function video_callout(GdImage $im, string $text): array
{
    $f = video_fonts();
    $size = video_fit($text, $f['display'], 60, 900);
    $box = imagettfbbox($size, 0, $f['display'], $text);
    $width = min(980, $box[2] - $box[0] + 80);
    [$x1, $y1] = [50, 300];
    [$x2, $y2] = [$x1 + $width, $y1 + 110];
    imagefilledrectangle($im, $x1, $y1, $x2, $y2, video_colour($im, '#c8102e'));
    imagefilledrectangle($im, $x1, $y1, $x1 + 12, $y2, video_colour($im, '#ffd23f'));
    video_text($im, $text, $f['display'], $size, $x1 + 40, $y1 + (int) ((110 - $size * 1.22) / 2) - 4, $width - 80, video_colour($im, '#0e0e2b'), 1, 'center');
    return [$x1, $y1, $x2 + 1, $y2 + 1];
}

/** The last card: three ways to buy and how to reach us. */
function video_card_outro_sales(GdImage $im, ?array $lot): void
{
    $f = video_fonts();
    imagefilledrectangle($im, 0, 0, VIDEO_W, VIDEO_H, video_colour($im, '#0e0e2b'));
    imagefilledrectangle($im, 0, 0, VIDEO_W, 14, video_colour($im, '#ffd23f'));
    video_box($im, 290, 170, 790, 420, 120, video_colour($im, '#ffffff'));
    video_logo($im, 220, 150);
    $white = video_colour($im, '#ffffff');
    $yellow = video_colour($im, '#ffd23f');
    $green = video_colour($im, '#c8102e');
    $ink = video_colour($im, '#0e0e2b');
    $y = video_text($im, $lot ? 'MAKE IT YOURS' : 'DON\'T MISS OUT', $f['display'], 124, 40, 500, 1000, $yellow, 1, 'center');
    $offer = $lot ? pre_auction_offer($lot) : ['can' => false];
    $live = $lot && in_array(auction_state($lot), ['live', 'closing'], true);
    $ways = array_values(array_filter([
        'BID ONLINE - PAY LESS',
        $offer['can'] && !$live ? 'PRE-AUCTION ' . format_rand($offer['price']) : 'REGISTER FOR YOUR BIDDER NUMBER',
        'FINANCE - NO CREDIT CHECK',
    ]));
    $y += 60;
    foreach ($ways as $i => $way) {
        video_box($im, 110, $y, 970, $y + 140, 26, $i === 1 ? $yellow : $green);
        $size = video_fit($way, $f['display'], 62, 800);
        video_text($im, $way, $f['display'], $size, 140, $y + (int) ((140 - $size * 1.22) / 2) - 6, 800, $ink, 1, 'center');
        $y += 175;
    }
    $y = video_text($im, 'LINK IN BIO  |  ' . (parse_url(absolute_url(''), PHP_URL_HOST) ?: 'momentumauctions.co.za'), $f['bold'], 44, 40, $y + 40, 1000, $white, 1, 'center');
    $y = video_text($im, 'Call ' . COMPANY_PHONE, $f['bold'], 56, 40, $y + 40, 1000, $green, 1, 'center');
    video_text($im, 'Free delivery anywhere in South Africa', $f['regular'], 38, 40, $y + 40, 1000, video_colour($im, '#b8b8d0'), 1, 'center');
}

/** A copy of $image at $k times its size (drawn once per photo, not once per frame). */
function video_resize(GdImage $image, float $k): GdImage
{
    if (abs($k - 1.0) < 0.001) {
        return $image;
    }
    $out = imagecreatetruecolor((int) round(imagesx($image) * $k), (int) round(imagesy($image) * $k));
    imagecopyresampled($out, $image, 0, 0, 0, 0, imagesx($out), imagesy($out), imagesx($image), imagesy($image));
    imagedestroy($image);
    return $out;
}

/**
 * The website showcase: tall phone screenshots of the main pages (assets/img/showcase, made
 * with headless Chrome at 500 px wide, 2.16× = 1080 px), each scrolled slowly from the top as
 * if someone were browsing, under a label saying what the page is for.
 */
const SHOWCASE_PAGES = [
    ['home.jpg',     'LIVE AUCTIONS EVERY WEEK', 'Cars, bakkies, trucks & plant — search every lot from your phone'],
    ['auctions.jpg', 'PICK AN AUCTION',          'Timed online auctions from our Randfontein warehouse'],
    ['lot.jpg',      'EVERY LOT IN DETAIL',      'Photos and full specs — then place your bid'],
    ['contact.jpg',  'TALK TO US',               'Call, email or WhatsApp — viewing every Wednesday'],
];
const SHOWCASE_PAGE_SECONDS = 5.0;

/**
 * @param list<array{0: string, 1: string, 2: string}>|null $pages  [image file, label, line under it];
 *        null = the stored screenshots in assets/img/showcase
 * @param array{0: string, 1: string, 2: string}|null $opening  [headline, line, small line] for the first card
 * @return array{ok: bool, path: string, seconds: float, error: string}
 */
function video_build_showcase(?array $pages = null, string $profile = 'youtube', ?array $opening = null): array
{
    if (!function_exists('imagettftext') || !is_file(video_fonts()['display'])) {
        return ['ok' => false, 'path' => '', 'seconds' => 0.0, 'error' => 'PHP GD with FreeType, or the fonts in assets/fonts, are missing'];
    }
    @set_time_limit(600);
    $pages ??= array_map(static fn($page) => [APP_ROOT . '/assets/img/showcase/' . $page[0], $page[1], $page[2]], SHOWCASE_PAGES);
    [$headline, $line, $small] = $opening ?? ['BID ONLINE ON CARS, BAKKIES, TRUCKS & PLANT', SITE_MOTTO, 'Here is how it works'];
    $f = video_fonts();
    $writer = video_writer($profile);
    $fps = $writer->rate();
    $frame = imagecreatetruecolor(VIDEO_W, VIDEO_H);

    // Opening card.
    imagefilledrectangle($frame, 0, 0, VIDEO_W, VIDEO_H, video_colour($frame, '#0e0e2b'));
    imagefilledrectangle($frame, 0, 0, VIDEO_W, 14, video_colour($frame, '#c8102e'));
    video_box($frame, 250, 300, 830, 590, 140, video_colour($frame, '#ffffff'));
    video_logo($frame, 360, 170);
    $y = video_text($frame, $headline, $f['display'], 100, 60, 700, 960, video_colour($frame, '#ffffff'), 4, 'center');
    $y = video_text($frame, $line, $f['regular'], 42, 60, $y + 50, 960, video_colour($frame, '#c8102e'), 2, 'center');
    video_text($frame, $small, $f['bold'], 44, 60, $y + 140, 960, video_colour($frame, '#b8b8d0'), 1, 'center');
    $writer->addFrame($frame, (int) round(3.0 * $fps));

    $areaY = 330;
    $areaH = 1260;
    $frames = (int) round(SHOWCASE_PAGE_SECONDS * $fps);
    $shown = 0;
    foreach ($pages as $n => [$file, $title, $sub]) {
        $shot = is_file($file) ? @imagecreatefromstring((string) file_get_contents($file)) : false;
        if (!$shot) {
            continue;
        }
        // Fit to the frame's width, then scroll down through up to two screens of the page.
        if (imagesx($shot) !== VIDEO_W) {
            $h = (int) round(imagesy($shot) * VIDEO_W / imagesx($shot));
            $scaled = imagecreatetruecolor(VIDEO_W, $h);
            imagecopyresampled($scaled, $shot, 0, 0, 0, 0, VIDEO_W, $h, imagesx($shot), imagesy($shot));
            imagedestroy($shot);
            $shot = $scaled;
        }
        $travel = max(0, min(imagesy($shot) - $areaH, (int) ($areaH * 1.6)));

        // The bands around the page: step number and what it is for.
        $bands = imagecreatetruecolor(VIDEO_W, VIDEO_H);
        imagefilledrectangle($bands, 0, 0, VIDEO_W, VIDEO_H, video_colour($bands, '#0e0e2b'));
        video_box($bands, 60, 70, 190, 200, 65, video_colour($bands, '#c8102e'));
        video_text($bands, (string) ($n + 1), $f['display'], 80, 60, 78, 130, video_colour($bands, '#0e0e2b'), 1, 'center');
        $size = 74;   // as large as fits on one line
        while ($size > 44 && (imagettfbbox($size, 0, $f['display'], $title)[2] - imagettfbbox($size, 0, $f['display'], $title)[0]) > 820) {
            $size -= 2;
        }
        video_text($bands, $title, $f['display'], $size, 220, 66 + (int) ((74 - $size) * 0.6), 820, video_colour($bands, '#ffffff'), 1);
        video_text($bands, $sub, $f['regular'], 34, 220, 160, 820, video_colour($bands, '#b8b8d0'), 2);
        imagefilledrectangle($bands, 0, $areaY + $areaH, VIDEO_W, $areaY + $areaH + 6, video_colour($bands, '#c8102e'));
        video_text($bands, parse_url(absolute_url(''), PHP_URL_HOST) ?: 'momentumauctions.co.za', $f['bold'], 54, 60, 1640, 960, video_colour($bands, '#ffffff'), 1, 'center');
        video_text($bands, 'Register · Bid · Drive', $f['display'], 60, 60, 1740, 960, video_colour($bands, '#c8102e'), 1, 'center');

        // At the output size: bands and page scaled once, each frame just a copy.
        $k = $writer->width() / VIDEO_W;
        $bands = video_resize($bands, $k);
        $shot = video_resize($shot, $k);
        $small = imagecreatetruecolor($writer->width(), $writer->height());
        [$sY, $sH, $sTravel] = [(int) round($areaY * $k), (int) round($areaH * $k), (int) round($travel * $k)];
        for ($i = 0; $i < $frames; $i++) {
            $t = $i / max(1, $frames - 1);
            $ease = $t < 0.15 ? 0 : (($t - 0.15) / 0.85);                     // rest on the top first
            $ease = $ease * $ease * (3 - 2 * $ease);                           // then glide down smoothly
            imagecopy($small, $bands, 0, 0, 0, 0, $writer->width(), $writer->height());
            imagecopy($small, $shot, 0, $sY, 0, (int) round($sTravel * $ease), $writer->width(), $sH);
            $writer->addFrame($small);
        }
        imagedestroy($small);
        imagedestroy($bands);
        imagedestroy($shot);
        $shown++;
    }
    if ($shown === 0) {
        $writer->discard();
        return ['ok' => false, 'path' => '', 'seconds' => 0.0, 'error' => 'None of the screenshots could be read'];
    }

    video_card_outro($frame);
    $writer->addFrame($frame, (int) round(3.5 * $fps));
    imagedestroy($frame);
    $path = $writer->finish();
    return ['ok' => true, 'path' => $path, 'seconds' => $writer->frames() / $fps, 'error' => ''];
}

/**
 * Writes Motion-JPEG frames into an AVI file. Frames are collected in a temporary file as they
 * come, so the whole video never sits in memory; finish() wraps them in the AVI headers and index.
 */
final class MjpegAviWriter
{
    /** @var resource */
    private $movi;
    private string $moviPath;
    /** @var list<array{0: int, 1: int}> offset and size of each frame inside the movi list */
    private array $index = [];
    private int $offset = 4;   // offsets count from the 'movi' fourcc
    private int $largest = 0;

    /** Frames scaled down to $width × $height, when that is smaller than what is drawn. */
    private ?GdImage $scaled = null;

    public function __construct(private int $width, private int $height, private int $fps, private int $quality = 72)
    {
        $this->moviPath = tempnam(sys_get_temp_dir(), 'momentum-movi');
        $this->movi = fopen($this->moviPath, 'wb');
    }

    /** Adds the frame as it is now, $repeat times (a still held on screen). */
    public function addFrame(GdImage $frame, int $repeat = 1): void
    {
        if (imagesx($frame) !== $this->width || imagesy($frame) !== $this->height) {
            $this->scaled ??= imagecreatetruecolor($this->width, $this->height);
            imagecopyresampled($this->scaled, $frame, 0, 0, 0, 0, $this->width, $this->height, imagesx($frame), imagesy($frame));
            $frame = $this->scaled;
        }
        ob_start();
        imagejpeg($frame, null, $this->quality);
        $jpeg = (string) ob_get_clean();
        $size = strlen($jpeg);
        $chunk = '00dc' . pack('V', $size) . $jpeg . ($size % 2 ? "\0" : '');
        $this->largest = max($this->largest, $size);
        for ($i = 0; $i < max(1, $repeat); $i++) {
            fwrite($this->movi, $chunk);
            $this->index[] = [$this->offset, $size];
            $this->offset += strlen($chunk);
        }
    }

    public function frames(): int
    {
        return count($this->index);
    }

    /** Frames per second the file plays at. */
    public function rate(): int
    {
        return $this->fps;
    }

    public function width(): int
    {
        return $this->width;
    }

    public function height(): int
    {
        return $this->height;
    }

    public function discard(): void
    {
        fclose($this->movi);
        @unlink($this->moviPath);
    }

    /** Writes the finished .avi and returns its path. */
    public function finish(): string
    {
        fclose($this->movi);
        $frames = count($this->index);
        $moviSize = filesize($this->moviPath);
        $buffer = $this->largest + 8;

        $rate = $this->rate();
        $avih = pack('V14', (int) round(1000000 / $rate), $buffer * $rate, 0, 0x10, $frames, 0, 1, $buffer,
            $this->width, $this->height, 0, 0, 0, 0);
        $strh = 'vids' . 'MJPG' . pack('VvvVVVVVVVV', 0, 0, 0, 0, 1, $rate, 0, $frames, $buffer, 0xFFFFFFFF, 0)
            . pack('v4', 0, 0, $this->width, $this->height);
        $strf = pack('VVVvv', 40, $this->width, $this->height, 1, 24) . 'MJPG' . pack('VVVVV', $this->width * $this->height * 3, 0, 0, 0, 0);
        $strl = 'strl' . 'strh' . pack('V', strlen($strh)) . $strh . 'strf' . pack('V', strlen($strf)) . $strf;
        $hdrl = 'hdrl' . 'avih' . pack('V', strlen($avih)) . $avih . 'LIST' . pack('V', strlen($strl)) . $strl;

        $idx = '';
        foreach ($this->index as [$offset, $size]) {
            $idx .= '00dc' . pack('VVV', 0x10, $offset, $size);
        }
        $riffSize = 4 + (8 + strlen($hdrl)) + (8 + 4 + $moviSize) + (8 + strlen($idx));

        $path = $this->moviPath . '.avi';
        $out = fopen($path, 'wb');
        fwrite($out, 'RIFF' . pack('V', $riffSize) . 'AVI ');
        fwrite($out, 'LIST' . pack('V', strlen($hdrl)) . $hdrl);
        fwrite($out, 'LIST' . pack('V', 4 + $moviSize) . 'movi');
        $in = fopen($this->moviPath, 'rb');
        stream_copy_to_stream($in, $out);
        fclose($in);
        fwrite($out, 'idx1' . pack('V', strlen($idx)) . $idx);
        fclose($out);
        @unlink($this->moviPath);
        return $path;
    }
}
