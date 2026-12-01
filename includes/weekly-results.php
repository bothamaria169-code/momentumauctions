<?php
/**
 * The weekly results card: a ready-to-post picture (1080 × 1350) and message — "Last week at
 * Momentum: 12 sold … 5 you can still buy now … new auction closing Tuesday". Real results are the
 * most convincing post an auction house can make, and it costs nothing.
 *
 * Admin → Social media → Promo pictures shows it, adds it to the posting queue, and gives the
 * WhatsApp / Facebook text. Careers candidates get it on their dashboard. Sold prices are only
 * shown when the office ticks "with prices" (or the site shows sold prices anyway).
 */
declare(strict_types=1);

/** @return array{sold: list<array>, sold_count: int, buy_now: int, open: int, closes: ?string, coming: int} */
function weekly_results_data(): array
{
    $pdo = db();
    $sold = fetch_vehicles("v.status = 'sold' AND COALESCE(v.sold_at, v.auction_ends_at) >= NOW() - INTERVAL 7 DAY", [], 'v.sold_price DESC', 50);
    $open = $pdo->query("SELECT COUNT(*), MIN(auction_ends_at) FROM vehicles WHERE status = 'active' AND auction_ends_at > NOW()")->fetch(PDO::FETCH_NUM);
    return [
        'sold'       => array_slice($sold, 0, 6),
        'sold_count' => count($sold),
        'buy_now'    => (int) $pdo->query("SELECT COUNT(*) FROM vehicles WHERE status = 'ended' AND bid_count = 0")->fetchColumn(),
        'open'       => (int) $open[0],
        'closes'     => $open[1] ?: null,
        'coming'     => (int) $pdo->query("SELECT COUNT(*) FROM vehicles WHERE status = 'coming_soon'")->fetchColumn(),
    ];
}

/** Short name for a lot on the card: "2019 Toyota Hilux 2.4 GD-6". */
function weekly_results_name(array $v, int $max = 34): string
{
    $name = trim(($v['year'] ?: '') . ' ' . make_label((string) $v['make']) . ' ' . $v['model']);
    return mb_strlen($name) > $max ? rtrim(mb_substr($name, 0, $max - 1)) . '…' : $name;
}

/** The message for WhatsApp status, groups, the channel and Facebook. $link: where it points (a candidate's own link). */
function weekly_results_text(bool $prices, string $link = ''): string
{
    $d = weekly_results_data();
    $link = $link !== '' ? $link : absolute_link(url('auctions.php'));
    $lines = [];
    if ($d['sold_count'] > 0) {
        $lines[] = '🔨 Last week at ' . SITE_NAME . ': ' . $d['sold_count'] . ' vehicle' . ($d['sold_count'] === 1 ? '' : 's') . ' sold';
        foreach (array_slice($d['sold'], 0, 5) as $v) {
            $lines[] = '✅ ' . weekly_results_name($v, 60) . ($prices && (float) $v['sold_price'] > 0 ? ' — ' . format_rand((float) $v['sold_price']) : ' — SOLD');
        }
    } else {
        $lines[] = '🔨 This week at ' . SITE_NAME;
    }
    if ($d['buy_now'] > 0) {
        $lines[] = '';
        $lines[] = '💡 ' . $d['buy_now'] . ' vehicle' . ($d['buy_now'] === 1 ? '' : 's') . ' with no bids can still be bought now with Pre-Auction.';
    }
    if ($d['open'] > 0) {
        $lines[] = '🚗 ' . $d['open'] . ' lot' . ($d['open'] === 1 ? '' : 's') . ' on auction now' . ($d['closes'] ? ' — first ones close ' . format_datetime((string) $d['closes'], 'D j M') : '') . '.';
    } elseif ($d['coming'] > 0) {
        $lines[] = '🚗 ' . $d['coming'] . ' lots coming up in the next auction.';
    }
    $lines[] = '';
    $lines[] = '📲 Register free and bid from your phone, anywhere in SA and SADC 👇';
    $lines[] = $link;
    return implode("\n", $lines);
}

/**
 * Draws the card and returns the PNG file (cached for the day). Null when GD or the fonts are missing.
 */
function weekly_results_image(bool $prices): ?string
{
    $fonts = APP_ROOT . '/assets/fonts/';
    if (!function_exists('imagettftext') || !is_file($fonts . 'BigShoulders-Bold.ttf')) {
        return null;
    }
    $dir = APP_ROOT . '/uploads/social';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $d = weekly_results_data();
    $file = $dir . '/results-' . date('Y-m-d') . ($prices ? '-p' : '') . '-' . substr(md5(json_encode([array_column($d['sold'], 'id'), $d['sold_count'], $d['buy_now'], $d['open']])), 0, 8) . '.png';
    if (is_file($file)) {
        return $file;
    }
    [$W, $H] = [1080, 1350];
    $im = imagecreatetruecolor($W, $H);
    imagealphablending($im, true);
    $green = imagecolorallocate($im, 18, 58, 36);
    $green2 = imagecolorallocate($im, 33, 96, 59);
    $yellow = imagecolorallocate($im, 242, 183, 5);
    $white = imagecolorallocate($im, 255, 255, 255);
    $soft = imagecolorallocate($im, 207, 231, 216);
    $line = imagecolorallocatealpha($im, 255, 255, 255, 100);
    // Background: dark green fading to brand green.
    for ($y = 0; $y < $H; $y++) {
        $t = $y / $H;
        imageline($im, 0, $y, $W, $y, imagecolorallocate($im, (int) (18 + 15 * $t), (int) (58 + 38 * $t), (int) (36 + 23 * $t)));
    }
    $big = $fonts . 'BigShoulders-Bold.ttf';
    $bold = $fonts . 'WorkSans-Bold.ttf';
    $reg = is_file($fonts . 'WorkSans-Regular.ttf') ? $fonts . 'WorkSans-Regular.ttf' : $bold;
    $text = static function ($size, $x, $y, $color, $font, $s) use ($im) {
        imagettftext($im, $size, 0, (int) $x, (int) $y, $color, $font, $s);
    };
    $right = static function ($size, $xr, $y, $color, $font, $s) use ($im) {
        $box = imagettfbbox($size, 0, $font, $s);
        imagettftext($im, $size, 0, (int) ($xr - ($box[2] - $box[0])), (int) $y, $color, $font, $s);
    };
    // Logo on a white pill.
    $logoFile = APP_ROOT . '/assets/img/momentum-logo.png';
    if (is_file($logoFile) && ($logo = @imagecreatefrompng($logoFile))) {
        $lw = 230;
        $lh = (int) round(imagesy($logo) * $lw / imagesx($logo));
        imagefilledrectangle($im, 60, 60, 60 + $lw + 40, 60 + $lh + 30, $white);
        imagecopyresampled($im, $logo, 80, 75, 0, 0, $lw, $lh, imagesx($logo), imagesy($logo));
        imagedestroy($logo);
    }
    $text(26, 60, 250, $soft, $bold, mb_strtoupper($d['sold_count'] > 0 ? 'Last week at our auctions' : 'This week at our auctions'));
    if ($d['sold_count'] > 0) {
        $text(150, 52, 420, $yellow, $big, (string) $d['sold_count']);
        $box = imagettfbbox(150, 0, $big, (string) $d['sold_count']);
        $text(80, 80 + ($box[2] - $box[0]), 420, $white, $big, 'SOLD');
        $y = 500;
        foreach ($d['sold'] as $v) {
            imagefilledellipse($im, 82, $y - 13, 30, 30, $yellow);
            imagesetthickness($im, 5);   // a drawn tick: the fonts have no check mark
            imageline($im, 72, $y - 13, 79, $y - 5, $green);
            imageline($im, 79, $y - 5, 92, $y - 21, $green);
            imagesetthickness($im, 1);
            $text(30, 112, $y, $white, $bold, weekly_results_name($v, $prices ? 26 : 34));
            $right(30, $W - 60, $y, $prices && (float) $v['sold_price'] > 0 ? $yellow : $soft, $bold,
                $prices && (float) $v['sold_price'] > 0 ? 'R' . number_format((float) $v['sold_price'], 0, '.', ' ') : 'SOLD');
            imageline($im, 60, $y + 26, $W - 60, $y + 26, $line);
            $y += 74;
        }
        if ($d['sold_count'] > count($d['sold'])) {
            $text(24, 112, $y - 10, $soft, $reg, '+ ' . ($d['sold_count'] - count($d['sold'])) . ' more sold');
            $y += 40;
        }
    } else {
        $text(110, 52, 420, $yellow, $big, (string) max($d['open'], $d['coming']));
        $text(40, 60, 480, $white, $bold, $d['open'] > 0 ? 'lots on auction now' : 'lots coming up next');
        $y = 560;
    }
    // Panel: what is on now.
    $rows = [];
    if ($d['buy_now'] > 0) {
        $rows[] = $d['buy_now'] . ' with no bids — buy them now';
    }
    if ($d['open'] > 0) {
        $rows[] = $d['open'] . ' on auction now' . ($d['closes'] ? ' · closing ' . format_datetime((string) $d['closes'], 'D j M') : '');
    } elseif ($d['coming'] > 0) {
        $rows[] = $d['coming'] . ' coming up in the next auction';
    }
    $rows = array_slice($rows ?: ['New auction every week'], 0, 2);
    $ph = 50 + 70 * count($rows);   // the panel fits its lines
    $py = max($y + 20, $H - 160 - $ph);
    imagefilledrectangle($im, 60, $py, $W - 60, $py + $ph, $green2);
    imagefilledrectangle($im, 60, $py, 72, $py + $ph, $yellow);
    foreach ($rows as $i => $r) {
        $text(32, 100, $py + 75 + $i * 70, $white, $bold, $r);
    }
    $text(30, 60, $H - 70, $yellow, $big, mb_strtoupper(preg_replace('~^https?://~', '', rtrim(absolute_link(url('')), '/'))));
    $right(24, $W - 60, $H - 72, $soft, $bold, 'Register free · bid from your phone');
    imagepng($im, $file, 6);
    imagedestroy($im);
    foreach (glob($dir . '/results-*.png') ?: [] as $old) {   // keep the folder tidy
        if (filemtime($old) < time() - 14 * 86400) {
            @unlink($old);
        }
    }
    return $file;
}
