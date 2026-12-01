<?php
/**
 * Automatic posts that send people to the pages that turn visitors into leads, run by the same
 * cron as the daily lot posts (SOCIAL_WEEKLY in includes/social-reels.php):
 *
 *   Monday 08:15        the weekly results card (includes/weekly-results.php): picture + text.
 *   Thursday, Sunday    a "spotlight" on one area or budget page (includes/seo-pages.php), with up to
 *   12:15               four lot photos — "Bakkies under R150 000: 7 on auction now", "Buying from
 *                       Botswana?" — linking to that page, where the alert form catches the lead.
 *
 * Posted to Facebook, Instagram and Telegram, wherever the platform is connected and its
 * "post automatically" switch is on (Admin → Social media). Each post is logged like the others.
 */
declare(strict_types=1);

const SOCIAL_GROWTH_PLATFORMS = ['facebook', 'instagram', 'telegram'];

/** Pages the spotlight rotates through: budgets first (most searched), then areas people buy from. */
function social_spotlight_pages(): array
{
    $pages = [];
    foreach (SEO_TYPES as $type => [, , , $budgets]) {
        foreach ($budgets as $b) {
            $pages[] = ['type' => $type, 'under' => $b, 'place' => null];
        }
    }
    foreach (['pretoria', 'polokwane', 'rustenburg', 'mbombela', 'botswana', 'zimbabwe', 'namibia', 'mozambique', 'zambia', 'durban'] as $place) {
        foreach (['bakkies', 'cars', 'trucks'] as $type) {
            $pages[] = ['type' => $type, 'under' => null, 'place' => $place];
        }
    }
    // Interleave budgets and areas so consecutive posts differ.
    $budgets = array_values(array_filter($pages, static fn($p) => $p['under'] !== null));
    $areas = array_values(array_filter($pages, static fn($p) => $p['place'] !== null));
    $mixed = [];
    for ($i = 0; $i < max(count($budgets), count($areas)); $i++) {
        if (isset($budgets[$i])) {
            $mixed[] = $budgets[$i];
        }
        if (isset($areas[$i])) {
            $mixed[] = $areas[$i];
        }
    }
    return $mixed;
}

/** Link with tracking, so Analytics shows which posts bring visitors. */
function social_growth_link(string $path, string $platform, string $campaign): string
{
    $url = absolute_link($path);
    return $url . (str_contains($url, '?') ? '&' : '?') . 'utm_source=' . $platform . '&utm_medium=social&utm_campaign=' . $campaign;
}

/** Posts one picture (or a few) with a caption per platform. */
function social_growth_post(string $kind, callable $photosFor, callable $captionFor): array
{
    $c = social_config();
    $report = [];
    foreach (SOCIAL_GROWTH_PLATFORMS as $platform) {
        if (!social_connected($platform) || !$c['auto'][$platform]) {
            continue;
        }
        $caption = $captionFor($platform);
        $result = social_post_to($platform, $photosFor($platform), $caption);
        social_log($platform, $kind, null, $result, $caption);
        $report[$platform] = $result['ok'] ? 'posted ' . $kind : 'failed: ' . $result['error'];
    }
    return $report ?: ['all' => 'No platform connected with automatic posting on.'];
}

/** Monday: last week's results card. Skipped when nothing sold. */
function social_post_results(bool $pretend = false): array
{
    $d = weekly_results_data();
    if ($d['sold_count'] === 0) {
        return ['all' => 'Nothing sold in the last 7 days — no results card this week.'];
    }
    if ($pretend) {
        return ['all' => 'would post the results card (' . $d['sold_count'] . ' sold)'];
    }
    $prices = sold_prices_visible() || setting('results_prices', '0') === '1';
    $png = weekly_results_image($prices);
    $error = '';
    $image = $png ? promo_save_image($png, 'Weekly results', $error) : null;
    if (!$image) {
        return ['all' => 'The results card could not be made: ' . ($error ?: 'no GD/fonts on the server')];
    }
    return social_growth_post('results', static fn() => [$image], static function (string $platform) use ($prices): string {
        $text = weekly_results_text($prices, social_growth_link(url('auctions.php'), $platform, 'results'));
        if ($platform === 'instagram') {   // links are not clickable on Instagram
            $text = preg_replace('~https?://\S+~', 'link in bio (momentumauctions.co.za)', $text) . "\n\n#MomentumAuctions #VehicleAuctions #CarsForSale #BakkiesForSale #TrucksForSale #SouthAfrica";
        }
        return $text;
    });
}

/** Thursday and Sunday: the next area or budget page in the rotation that has at least 3 lots. */
function social_post_spotlight(bool $pretend = false): array
{
    $pages = social_spotlight_pages();
    $start = (int) setting('social_spotlight_next', '0');
    for ($i = 0; $i < count($pages); $i++) {
        $idx = ($start + $i) % count($pages);
        $pg = $pages[$idx];
        [$total, $lots] = seo_stock($pg['type'], $pg['under'], 12);
        $lots = array_values(array_filter($lots, static fn($v) => !empty($v['cover'])));   // a post needs photos
        if ($total < 3 || !$lots) {
            continue;
        }
        if (!$pretend) {
            set_setting('social_spotlight_next', (string) ($idx + 1));
        }
        [, $plural, $singular] = SEO_TYPES[$pg['type']];
        $place = $pg['place'] !== null ? SEO_PLACES[$pg['place']] : null;
        $path = seo_page_url($pg['type'], $pg['place'], $pg['under']);
        $from = min(array_map(static fn($v) => (float) ($v['current_bid'] ?: $v['starting_bid']), $lots) ?: [0]);
        $headline = match (true) {
            $pg['under'] !== null => $plural . ' under ' . seo_rand($pg['under']) . ' — ' . $total . ' available now',
            $place[1] === 'sadc' => 'Buying ' . strtolower($plural) . ' from ' . $place[0] . '? ' . $total . ' available, delivered to ' . $place[0],
            $place[1] === 'near' => $plural . ' for sale in ' . $place[0] . ' — ' . $total . ' on auction, a short drive away',
            default => $plural . ' for ' . $place[0] . ' buyers — ' . $total . ' on auction, delivered free',
        };
        if ($pretend) {
            return ['all' => 'would post spotlight: ' . $headline];
        }
        $lines = [];
        foreach (array_slice($lots, 0, 4) as $v) {
            $lines[] = '✅ ' . vehicle_title($v) . ' — ' . ($v['current_bid'] ? 'bid ' . format_rand((float) $v['current_bid']) : 'from ' . format_rand((float) $v['starting_bid']));
        }
        $body = static function (string $platform) use ($headline, $lines, $from, $path, $place): string {
            $link = social_growth_link($path, $platform, 'spotlight');
            $text = '🔎 ' . $headline . "\n\n" . implode("\n", $lines)
                . ($from > 0 ? "\n\nPrices start at " . format_rand($from) . '. The auction decides the price — bid what you want to pay.' : '')
                . "\n\n" . ($place && $place[1] === 'sadc' ? '🌍 We help with export papers and quote delivery.' : '🚚 Free delivery anywhere in South Africa.')
                . ' 💳 In-house finance available.'
                . "\n\n👉 See them all and set a free alert: " . ($platform === 'instagram' ? 'link in bio (momentumauctions.co.za)' : $link);
            if ($platform === 'instagram') {
                $text .= "\n\n#MomentumAuctions #VehicleAuctions #CarsForSale #BakkiesForSale #SouthAfrica"
                    . ($place ? ' #' . preg_replace('/[^A-Za-z]/', '', explode(' ', $place[0])[0]) : '');
            }
            return $text;
        };
        return social_growth_post('spotlight', static fn(string $platform) => social_photos(array_slice($lots, 0, 4), $platform), $body);
    }
    return ['all' => 'No area or budget page has 3 or more lots right now — skipped.'];
}
