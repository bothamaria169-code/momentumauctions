<?php
/**
 * Social media: ready-to-post captions for every lot, and the daily automatic posts.
 *
 * What can post by itself, through each platform's official API:
 *   - Facebook Page   (Graph API, a Page access token)
 *   - Instagram       (the Business account linked to that Page, same token)
 *   - TikTok          (photo carousels, includes/social-tiktok.php; to the app inbox until audited)
 *   - YouTube Shorts  (a slideshow video the site builds, includes/social-youtube.php)
 *   - Telegram channel (a bot that is an admin of the channel)
 *
 * What cannot, so Admin → Social media gives the caption, the photo and a share button:
 *   - WhatsApp Status and Channels: there is no posting API at all.
 *   - Facebook groups: Meta removed group posting from the API in 2024.
 *
 * Twelve posts a day, from cron (scripts/social_autopost.php --schedule, see SOCIAL_SCHEDULE):
 *   - "lot"     — one vehicle, its best photo, price and closing time;
 *   - "closing" — the closing-soon roundup, pointing at closing-soon.php;
 *   - "article" — an article (buying guide or one about our services) to Facebook, Instagram
 *                 and Telegram (social_share_guide); a lot instead when there is none to share;
 *   - "promo"   — the next promo picture from Admin → Promo pictures (includes/social-promos.php)
 *                 to Facebook, Instagram and Telegram; a lot instead when none is waiting.
 * Each slot posts once a day however often cron calls it, and a lot is not featured twice
 * until every open lot has had its turn.
 */
declare(strict_types=1);

const SOCIAL_PLATFORMS = [
    'facebook'  => 'Facebook Page',
    'instagram' => 'Instagram',
    'tiktok'    => 'TikTok',
    'youtube'   => 'YouTube Shorts',
    'telegram'  => 'Telegram channel',
];

/**
 * Platforms that post at only some of the SOCIAL_SCHEDULE slots. TikTok gets three a day: in
 * inbox mode each one waits for someone to tap Post, and TikTok caps posts per day anyway.
 * YouTube gets six Shorts a day, the most its free upload allowance takes (about 1,600 of
 * the 10,000 daily units per upload). Platforms not listed post at every slot.
 */
/** Where the lot of the day and the closing roundup go out as a short video (Reel) rather than photos. */
const SOCIAL_REEL_PLATFORMS = ['facebook', 'instagram', 'tiktok'];

/** Reels switched on (Admin → Social media) and a way to make them. */
function social_reels_on(): bool
{
    return setting('social_lot_format', 'reel') === 'reel' && function_exists('social_encoder') && social_encoder() !== '';
}

const SOCIAL_PLATFORM_SLOTS = [
    'tiktok'  => ['07:00', '13:00', '19:00'],
    'youtube' => ['06:00', '08:00', '13:00', '14:00', '20:00', '21:00'],
];

/** @return array{facebook_page: string, facebook_token: string, instagram_id: string, telegram_token: string, telegram_chat: string, auto: array<string, bool>} */
function social_config(): array
{
    $auto = [];
    foreach (array_keys(SOCIAL_PLATFORMS) as $platform) {
        $auto[$platform] = setting('social_auto_' . $platform) === '1';
    }
    return [
        'facebook_page'  => preg_replace('/\D/', '', setting('social_facebook_page')) ?? '',
        'facebook_token' => trim(setting('social_facebook_token')),
        'instagram_id'   => preg_replace('/\D/', '', setting('social_instagram_id')) ?? '',
        'telegram_token' => trim(setting('social_telegram_token')),
        'telegram_chat'  => trim(setting('social_telegram_chat')),
        'auto'           => $auto,
    ];
}

/** Has this platform got what it needs to post? */
function social_connected(string $platform): bool
{
    $c = social_config();
    return match ($platform) {
        'facebook'  => $c['facebook_page'] !== '' && $c['facebook_token'] !== '',
        'instagram' => $c['instagram_id'] !== '' && $c['facebook_token'] !== '',
        'telegram'  => $c['telegram_token'] !== '' && $c['telegram_chat'] !== '',
        'tiktok'    => tiktok_config()['refresh_token'] !== '' && tiktok_config()['client_key'] !== '',
        'youtube'   => youtube_config()['refresh_token'] !== '' && google_login_config()['client_secret'] !== '',
        default     => false,
    };
}

// ── Picking what to post ──────────────────────────────────────

/** The lot link with tracking, so Analytics shows which platform sent the visit. */
function social_link(array $lot, string $platform): string
{
    return absolute_url('vehicle.php') . '?slug=' . rawurlencode((string) $lot['slug'])
        . '&utm_source=' . rawurlencode($platform) . '&utm_medium=social&utm_campaign=lot_of_the_day';
}

/** Most photos in one post: the limit for both Facebook multi-photo posts and Instagram carousels. */
const SOCIAL_CAROUSEL_MAX = 10;

/**
 * A photo link the platforms accept: 1080 px wide and a JPEG (Instagram accepts nothing else,
 * and ImageKit would otherwise hand it WebP). For Instagram it is also fitted onto a square,
 * because Instagram rejects anything taller than 4:5 and crops a carousel to its first photo.
 */
function social_image_url(?string $path, string $platform = 'facebook'): string
{
    $url = absolute_link(media($path));
    if (!str_contains($url, 'ik.imagekit.io')) {
        return $url;
    }
    $tr = $platform === 'instagram' ? 'w-1080,h-1080,cm-pad_resize,bg-FFFFFF,f-jpg' : 'w-1080,f-jpg';
    $base = preg_replace('/([?&])tr=[^&]*&?/', '$1', $url) ?? $url;
    $base = rtrim($base, '?&');
    return $base . (str_contains($base, '?') ? '&' : '?') . 'tr=' . $tr;
}

/** The lot's cover photo (share previews, the admin page). */
function social_photo(array $lot, string $platform = 'facebook'): string
{
    return social_image_url($lot['cover'] ?? null, $platform);
}

/**
 * The photos for one post: every photo of the lot of the day, cover first, or for the
 * closing-soon roundup one cover per lot — up to SOCIAL_CAROUSEL_MAX either way.
 *
 * @param list<array<string, mixed>> $lots
 * @return list<string>
 */
function social_photos(array $lots, string $platform): array
{
    if (count($lots) > 1) {
        // One photo per model: five covers of identical side tippers make a dull carousel.
        $paths = [];
        foreach ($lots as $lot) {
            $paths[mb_strtolower(vehicle_title($lot))] ??= $lot['cover'] ?? null;
        }
    } else {
        $paths = array_column(vehicle_images((int) $lots[0]['id']), 'path');
    }
    $paths = array_values(array_filter($paths));
    if (!$paths && !empty($lots[0]['cover'])) {
        $paths = [$lots[0]['cover']];
    }
    return array_map(static fn($path) => social_image_url($path, $platform), array_slice($paths, 0, SOCIAL_CAROUSEL_MAX));
}

/**
 * Today's lot of the day: open, with a photo, not featured before, closing within the
 * next three days if possible (urgency sells), with bids first (activity sells too).
 */
function social_pick_lot(): ?array
{
    $notBefore = has_tables('social_posts')
        ? " AND v.id NOT IN (SELECT vehicle_id FROM social_posts WHERE kind = 'lot' AND vehicle_id IS NOT NULL)"
        : '';
    // An auction often has several lots of the same model (five identical side tippers, say).
    // Each is a different lot, but to followers it looks like the same post again, so a model
    // featured in the last two weeks waits until every other model has had a turn.
    $newModel = has_tables('social_posts')
        ? " AND CONCAT_WS('|', v.year, v.make, v.model) NOT IN (
                SELECT CONCAT_WS('|', v2.year, v2.make, v2.model) FROM social_posts p
                JOIN vehicles v2 ON v2.id = p.vehicle_id
                WHERE p.kind = 'lot' AND p.created_at > NOW() - INTERVAL 14 DAY)"
        : '';
    $base = "v.status = 'active' AND v.auction_ends_at > NOW() + INTERVAL 2 HOUR"
        . " AND EXISTS (SELECT 1 FROM vehicle_images i WHERE i.vehicle_id = v.id)";
    // Lots picked recently, even when the run posting them was cut off before it could log the
    // post (a timeout after Facebook had already published): never the same vehicle twice in a row.
    $claimed = social_recent_picks();
    $notClaimed = $claimed ? ' AND v.id NOT IN (' . implode(',', $claimed) . ')' : '';
    foreach ([
        $base . $notClaimed . $notBefore . $newModel . ' AND v.auction_ends_at < NOW() + INTERVAL 3 DAY',
        $base . $notClaimed . $notBefore . $newModel,
        $base . $notClaimed . $notBefore,
        $base . $notClaimed,
        $base,   // everything has been featured once: start the cycle again
    ] as $where) {
        $lots = fetch_vehicles($where, [], 'v.bid_count DESC, watch_count DESC, v.auction_ends_at ASC', 1);
        if ($lots) {
            return $lots[0];
        }
    }
    return null;
}

/** Vehicle ids picked for a lot post in the last 14 days (newest last). @return list<int> */
function social_recent_picks(): array
{
    $picks = json_decode(setting('social_recent_picks', '{}'), true) ?: [];
    $cutoff = time() - 14 * 86400;
    return array_values(array_map('intval', array_keys(array_filter($picks, static fn($at) => (int) $at > $cutoff))));
}

/** Claims a vehicle before anything is posted, so a run cut off part-way cannot pick it again. */
function social_claim_pick(int $vehicleId): void
{
    $picks = json_decode(setting('social_recent_picks', '{}'), true) ?: [];
    $picks[(string) $vehicleId] = time();
    arsort($picks);
    set_setting('social_recent_picks', json_encode(array_slice($picks, 0, 400, true)));
}

/** @return list<array<string, mixed>> lots closing in the next day or so */
function social_closing_lots(int $hours = 30, int $limit = 8): array
{
    return fetch_vehicles("v.status = 'active' AND v.auction_ends_at > NOW()"
        . ' AND v.auction_ends_at < NOW() + INTERVAL ' . max(1, $hours) . ' HOUR', [], 'v.auction_ends_at ASC', $limit);
}

// ── Facebook Marketplace ──────────────────────────────────────

/**
 * A Facebook Marketplace vehicle listing for one lot, field by field in the order the
 * Marketplace "Vehicle for sale" form asks for them. Meta has no API for Marketplace, so
 * this is copied in by hand from Admin → Social media.
 *
 * Price: the Pre-Auction price when there is one, otherwise the current or opening bid, with
 * the description saying it is on auction. No clickable link, since Marketplace can reject
 * listings that send buyers off Facebook; the site name and lot number are enough to find it.
 *
 * @return array{fields: array<string, string>, description: string}
 */
function social_marketplace_listing(array $lot): array
{
    $hasBid = (float) ($lot['current_bid'] ?? 0) > 0;
    // Pre-Auction is at the opening bid while nobody has bid. The listed price is the market value
    // and stays inside the admin — it is never posted.
    $buyNow = !$hasBid && (float) ($lot['starting_bid'] ?? 0) > 0;
    $amount = (float) ($hasBid ? $lot['current_bid'] : $lot['starting_bid']);

    $fields = array_filter([
        'Vehicle type' => match ((string) ($lot['category'] ?? '')) {
            'truck', 'plant', 'farm' => 'Commercial & Industrial',
            'trailer'        => 'Trailer',
            default          => 'Car/Truck',
        },
        'Location'     => (string) ($lot['location'] ?? 'Randfontein'),
        'Year'         => (string) ($lot['year'] ?? ''),
        'Make'         => (string) $lot['make'],
        'Model'        => (string) $lot['model'],
        'Mileage (km)' => (int) ($lot['mileage'] ?? 0) > 0 ? (string) (int) $lot['mileage'] : '',
        'Price (R)'    => $amount > 0 ? (string) (int) round($amount) : '',
        'Body style'   => (string) ($lot['body_type'] ?? ''),
        'Colour'       => (string) ($lot['colour'] ?? ''),
        'Condition'    => nice_label((string) ($lot['vehicle_condition'] ?? '')),
        'Fuel type'    => nice_label((string) ($lot['fuel_type'] ?? '')),
        'Transmission' => nice_label((string) ($lot['transmission'] ?? '')),
    ], static fn($v) => trim($v) !== '');

    $priceLine = $buyNow
        ? 'Opening bid ' . format_rand($lot['starting_bid']) . ' — bid on it on auction, or Pre-Auction at that price before the first bid.'
        : ($hasBid
            ? 'On auction: current bid ' . format_rand($lot['current_bid']) . '. The price shown is the current bid.'
            : 'On auction: opening bid ' . format_rand($lot['starting_bid']) . ', no bids yet. The price shown is the opening bid.');
    $about = trim((string) preg_replace('/\s+/', ' ', (string) ($lot['description'] ?? '')));

    $description = implode("\n", array_filter([
        vehicle_title($lot),
        '',
        $priceLine,
        'Auction closes ' . format_datetime($lot['auction_ends_at'], 'l j M \a\t H:i') . '.',
        $about !== '' ? "\n" . mb_strimwidth($about, 0, 600, '…') : null,
        '',
        '✅ Free delivery anywhere in South Africa, delivery across SADC',
        '✅ In-house finance available on selected vehicles',
        '',
        'Search "' . SITE_NAME . '"' . (!empty($lot['lot_number']) ? ' and look for Lot ' . (int) $lot['lot_number'] : '') . ' to register and bid.',
        '📞 ' . COMPANY_PHONE_LINES,
    ], static fn($line) => $line !== null));

    return ['fields' => $fields, 'description' => $description];
}

// ── Captions ──────────────────────────────────────────────────

/** Hashtags people actually search: the make, the kind of vehicle, the region. */
function social_hashtags(array $lot, int $max = 12): string
{
    $tag = static fn(string $s): string => '#' . preg_replace('/[^A-Za-z0-9]/', '', ucwords(strtolower($s)));
    $tags = ['#MomentumAuctions', $tag((string) $lot['make'])];
    $tags = array_merge($tags, match ((string) ($lot['category'] ?? '')) {
        'truck'   => ['#TrucksForSale', '#TruckAuction', '#Logistics'],
        'bakkie'  => ['#BakkiesForSale', '#Bakkie', '#4x4'],
        'car'     => ['#CarsForSale', '#UsedCars', '#CarAuction'],
        'trailer' => ['#TrailersForSale', '#Transport'],
        'plant'   => ['#PlantEquipment', '#Construction', '#EarthMoving'],
        'farm'    => ['#FarmEquipment', '#Tractors', '#Agriculture'],
        default   => ['#VehicleAuction'],
    });
    $tags = array_merge($tags, ['#Auction', '#SouthAfrica', '#Gauteng', '#Namibia', '#Botswana', '#Zimbabwe', '#Zambia']);
    return implode(' ', array_slice(array_values(array_unique(array_filter($tags, static fn($t) => strlen($t) > 2))), 0, $max));
}

/**
 * A caption for one lot, written for the platform it goes on.
 *
 *   facebook / telegram — the link in the text (it is clickable there)
 *   instagram / tiktok  — "link in bio", since links in captions are not clickable
 *   whatsapp            — short, link last, no hashtags
 *
 * The opening line rotates by the hour so posts on the same day do not all open alike.
 */
function social_caption(array $lot, string $platform, ?string $link = null, bool $cachedOnly = false): string
{
    $link ??= social_link($lot, $platform);
    // Written by Groq when it is set up (includes/social-ai.php), else the template below.
    // $cachedOnly: only a caption Groq has already written — never wait for it (web pages).
    $written = social_ai_caption($lot, $platform, $link, $cachedOnly);
    return $written !== '' ? $written : social_caption_template($lot, $platform, $link);
}

/** The written-out caption: always available, and the fallback whenever the AI is not. */
function social_caption_template(array $lot, string $platform, ?string $link = null): string
{
    $title = vehicle_title($lot);
    $hasBid = (float) ($lot['current_bid'] ?? 0) > 0;
    $price = format_rand((float) ($hasBid ? $lot['current_bid'] : $lot['starting_bid']));
    $bids = (int) ($lot['bid_count'] ?? 0);
    $closes = format_datetime($lot['auction_ends_at'], 'l j M \a\t H:i');
    $hoursLeft = max(0, (int) floor(((int) strtotime((string) $lot['auction_ends_at']) - time()) / 3600));
    $link ??= social_link($lot, $platform);

    $hooks = [
        "🔥 LOT OF THE DAY: {$title}",
        "🚨 What would you pay for this {$title}?",
        "👀 Just in on auction: {$title}",
        "💰 Bargain alert: {$title}",
        "⏳ Don't sleep on this {$title}",
        "🏁 Ready to work: {$title}",
        "⭐ Today's pick: {$title}",
    ];
    $hook = $hooks[((int) date('z') * 24 + (int) date('G')) % count($hooks)];

    $facts = array_filter([
        (int) ($lot['mileage'] ?? 0) > 0 ? '📍 ' . format_km($lot['mileage']) : '',
        !empty($lot['transmission']) ? '⚙️ ' . nice_label((string) $lot['transmission']) : '',
        !empty($lot['fuel_type']) ? '⛽ ' . nice_label((string) $lot['fuel_type']) : '',
        !empty($lot['lot_number']) ? '🏷️ Lot ' . (int) $lot['lot_number'] : '',
    ]);

    $priceLine = $hasBid
        ? "💵 Current bid: {$price} ({$bids} " . ($bids === 1 ? 'bid' : 'bids') . ' so far)'
        : "💵 Opening bid: {$price} — no bids yet, be first!";
    $urgency = $hoursLeft <= 24
        ? "⏰ Closes in {$hoursLeft} hours — {$closes}"
        : "⏰ Closes {$closes}";
    $delivery = '🚚 FREE delivery anywhere in South Africa · We deliver across SADC 🇳🇦🇧🇼🇿🇼🇿🇲🇲🇿';

    if ($platform === 'whatsapp') {
        return "*{$hook}*\n{$priceLine}\n{$urgency}\n🚚 Free delivery in SA · SADC delivery available\n👉 {$link}";
    }

    $cta = in_array($platform, ['instagram', 'tiktok'], true)
        ? "👉 Bid online — link in bio (momentumauctions.co.za)"
        : "👉 Bid online: {$link}";

    return implode("\n", array_filter([
        $hook,
        '',
        $facts ? implode(' · ', $facts) : null,
        $priceLine,
        $urgency,
        $delivery,
        '',
        $cta,
        '📞 ' . COMPANY_PHONE_LINES,
        '',
        social_hashtags($lot, $platform === 'tiktok' ? 6 : 12),
    ], static fn($line) => $line !== null));
}

/** The closing-soon roundup: a list of what ends next, pointing at one page. */
function social_closing_caption(array $lots, string $platform): string
{
    $link = absolute_url('closing-soon.php') . '?utm_source=' . rawurlencode($platform)
        . '&utm_medium=social&utm_campaign=closing_soon';
    $lines = [];
    foreach (array_slice($lots, 0, 6) as $lot) {
        $price = format_rand((float) ($lot['current_bid'] ?: $lot['starting_bid']));
        $lines[] = '▪️ ' . vehicle_title($lot) . ' — ' . $price . ' · ' . format_datetime($lot['auction_ends_at'], 'D H:i');
    }
    $more = count($lots) > 6 ? "\n…and " . (count($lots) - 6) . ' more' : '';
    $cta = in_array($platform, ['instagram', 'tiktok'], true)
        ? '👉 All lots: link in bio'
        : '👉 See them all: ' . $link;

    return "⏰ CLOSING SOON at " . SITE_NAME . " — last chance to bid!\n\n"
        . implode("\n", $lines) . $more . "\n\n"
        . "🚚 FREE delivery anywhere in South Africa · We deliver across SADC\n"
        . $cta . "\n📞 " . COMPANY_PHONE_LINES . "\n\n"
        . '#MomentumAuctions #Auction #ClosingSoon #TrucksForSale #CarsForSale #SouthAfrica #Namibia #Botswana';
}

/**
 * Every post and reel invites people to register for the auction. One short line, added just before the
 * hashtags (or at the end), on every platform. Added once: a caption that already has it is left alone.
 */
function social_with_register(string $caption, string $platform): string
{
    if (str_contains($caption, 'register.php') || str_contains($caption, 'Register to bid')) {
        return $caption;
    }
    $deposit = format_rand(registration_deposit());
    $link = absolute_url('register.php') . '?utm_source=' . rawurlencode($platform) . '&utm_medium=social&utm_campaign=register';
    $line = in_array($platform, ['instagram', 'tiktok', 'youtube'], true)
        ? "📝 Register to bid: momentumauctions.co.za (link in bio). Refundable {$deposit} deposit, back in full if you don't win."
        : "📝 Register to bid: {$link}
Refundable {$deposit} deposit, back in full if you don't win.";
    // Before the closing block of hashtags, if there is one.
    $lines = explode("
", rtrim($caption));
    $at = count($lines);
    while ($at > 0 && (str_starts_with(ltrim($lines[$at - 1]), '#') || trim($lines[$at - 1]) === '')) {
        $at--;
    }
    if ($at === 0 || $at === count($lines)) {
        return rtrim($caption) . "

" . $line;
    }
    array_splice($lines, $at, 0, ['', $line]);
    return implode("
", $lines);
}

// ── Posting ───────────────────────────────────────────────────

/** @return array{ok: bool, id: string, error: string} */
function social_http(string $url, array $fields): array
{
    $handle = curl_init($url);
    curl_setopt_array($handle, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query($fields),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 60,
        CURLOPT_CONNECTTIMEOUT => 15,
    ]);
    $body = (string) curl_exec($handle);
    $error = curl_error($handle);
    curl_close($handle);
    if ($error !== '') {
        return ['ok' => false, 'id' => '', 'error' => $error];
    }
    $json = json_decode($body, true) ?: [];
    if (isset($json['error'])) {   // Graph API
        return ['ok' => false, 'id' => '', 'error' => (string) ($json['error']['message'] ?? 'Facebook said no')];
    }
    if (isset($json['ok']) && $json['ok'] === false) {   // Telegram
        return ['ok' => false, 'id' => '', 'error' => (string) ($json['description'] ?? 'Telegram said no')];
    }
    $id = (string) ($json['post_id'] ?? $json['id'] ?? ($json['result']['message_id'] ?? ($json['result'][0]['message_id'] ?? '')));
    return ['ok' => $id !== '', 'id' => $id, 'error' => $id === '' ? 'No post id came back: ' . mb_substr($body, 0, 150) : ''];
}

const SOCIAL_GRAPH_VERSION = 'v21.0';
const SOCIAL_GRAPH = 'https://graph.facebook.com/' . SOCIAL_GRAPH_VERSION . '/';

// ── Connect with Facebook (admin/social-connect.php) ──────────

/** What the Momentum Meta app asks for: list the Pages, post to them, and publish to the linked Instagram. */
const SOCIAL_META_SCOPES = ['pages_show_list', 'pages_manage_posts', 'pages_read_engagement',
    'instagram_basic', 'instagram_content_publish', 'business_management'];

/**
 * config_id is only for apps on Facebook Login for Business, which take a saved
 * configuration (made under Facebook Login for Business → Configurations) instead of scopes.
 *
 * @return array{app_id: string, app_secret: string, config_id: string}
 */
function social_meta_config(): array
{
    return [
        'app_id'     => preg_replace('/\D/', '', setting('social_meta_app_id')) ?? '',
        'app_secret' => trim(setting('social_meta_app_secret')),
        'config_id'  => preg_replace('/\D/', '', setting('social_meta_config_id')) ?? '',
    ];
}

/** Must be listed under Facebook Login → Settings → Valid OAuth Redirect URIs, exactly. */
function social_meta_redirect_uri(): string
{
    return absolute_url('admin/social-connect.php');
}

function social_graph_get(string $path, array $query): array
{
    $handle = curl_init(SOCIAL_GRAPH . $path . '?' . http_build_query($query));
    curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 10]);
    $body = (string) curl_exec($handle);
    $error = curl_error($handle);
    curl_close($handle);
    if ($error !== '') {
        return ['error' => ['message' => $error]];
    }
    return json_decode($body, true) ?: ['error' => ['message' => 'Unexpected reply from Facebook']];
}

function social_graph_error(array $reply): string
{
    return (string) ($reply['error']['message'] ?? $reply['error'] ?? 'no reason given');
}

/** What posting needs: without the first three Facebook refuses every post ("…must be granted before impersonating a user's page"). */
const SOCIAL_META_NEEDED_PAGE = ['pages_show_list', 'pages_manage_posts', 'pages_read_engagement'];
const SOCIAL_META_NEEDED_INSTAGRAM = ['instagram_basic', 'instagram_content_publish'];

/**
 * Asks Facebook what a token may do (debug_token): whether it is still valid, whether it is a
 * Page token, and which of the permissions posting needs are missing. No token = the saved one.
 *
 * @return array{ok: bool, valid: bool, type: string, scopes: list<string>, missing: list<string>, missing_instagram: list<string>, expires: int, error: string}
 */
function social_meta_token_check(?string $token = null): array
{
    $token ??= social_config()['facebook_token'];
    $result = ['ok' => false, 'valid' => false, 'type' => '', 'scopes' => [], 'missing' => [], 'missing_instagram' => [], 'expires' => 0, 'error' => ''];
    if ($token === '') {
        return ['error' => 'No Facebook token is saved yet.'] + $result;
    }
    $meta = social_meta_config();
    // The app's own token can inspect any token issued to it; without the app details a token can inspect itself.
    $inspector = $meta['app_id'] !== '' && $meta['app_secret'] !== '' ? $meta['app_id'] . '|' . $meta['app_secret'] : $token;
    $reply = social_graph_get('debug_token', ['input_token' => $token, 'access_token' => $inspector]);
    $data = $reply['data'] ?? null;
    if (!is_array($data)) {
        return ['error' => 'Facebook would not check the token: ' . social_graph_error($reply)] + $result;
    }
    $scopes = array_values(array_map('strval', (array) ($data['scopes'] ?? [])));
    // A permission can be granted for some Pages only (the "choose Pages" step of the login):
    // granular_scopes then lists the Pages it covers. One that leaves out our Page — or our
    // Instagram account — fails with the same "impersonating" error, so count it as missing.
    $config = social_config();
    $page = (string) ($data['profile_id'] ?? '') ?: $config['facebook_page'];
    $granted = static function (array $needed, string $target) use ($scopes, $data): array {
        $have = array_intersect($needed, $scopes);
        if ($target !== '') {
            foreach ((array) ($data['granular_scopes'] ?? []) as $grant) {
                $ids = array_map('strval', (array) ($grant['target_ids'] ?? []));
                if ($ids && !in_array($target, $ids, true)) {
                    $have = array_diff($have, [(string) ($grant['scope'] ?? '')]);
                }
            }
        }
        return array_values(array_diff($needed, $have));
    };
    $result = [
        'valid'             => !empty($data['is_valid']),
        'type'              => (string) ($data['type'] ?? ''),
        'scopes'            => $scopes,
        'missing'           => $granted(SOCIAL_META_NEEDED_PAGE, $page),
        'missing_instagram' => $granted(SOCIAL_META_NEEDED_INSTAGRAM, $config['instagram_id']),
        'expires'           => (int) ($data['expires_at'] ?? 0),
        'error'             => (string) ($data['error']['message'] ?? ''),
    ] + $result;
    $result['ok'] = $result['valid'] && $result['missing'] === [];
    return $result;
}

/** The check above in a sentence or two, for the admin. */
function social_meta_token_report(array $check): string
{
    if ($check['type'] === '' && $check['error'] !== '') {
        return $check['error'];
    }
    if (!$check['valid']) {
        return 'The saved Facebook token no longer works' . ($check['error'] !== '' ? ' (' . $check['error'] . ')' : '')
            . '. Press "Save and connect with Facebook" to get a new one.';
    }
    $lines = [];
    if ($check['type'] !== 'PAGE') {
        $lines[] = 'The saved token is a ' . strtolower($check['type'] ?: 'unknown') . ' token, not a Page token — connect with Facebook again so the site saves the Page token.';
    }
    if ($check['missing']) {
        $lines[] = 'Facebook has NOT given the app ' . implode(', ', $check['missing']) . ' for the Momentum Page. Without these every post fails. '
            . 'If you use a Configuration ID, add these permissions to that configuration (Facebook Login for Business → Configurations). '
            . 'Then reconnect, and when Facebook asks which Pages and Instagram accounts to allow, choose "Opt in to all" (or tick the Momentum Page and @momentumauctions).';
    }
    if ($check['missing_instagram'] && social_config()['instagram_id'] !== '') {
        $lines[] = 'For Instagram it also needs: ' . implode(', ', $check['missing_instagram']) . '.';
    }
    if (!$lines) {
        return 'The Facebook connection is fine: a Page token with every permission posting needs'
            . ($check['expires'] > 0 ? ', valid until ' . date('j M Y', $check['expires']) : ' that does not expire') . '.';
    }
    return implode(' ', $lines);
}

/** Saves the Page the site posts to, and switches daily posting on for what is connected. */
function social_meta_save_page(array $page): void
{
    set_setting('social_facebook_page', $page['id']);
    set_setting('social_facebook_token', $page['token']);
    set_setting('social_facebook_name', mb_substr($page['name'], 0, 120));
    set_setting('social_instagram_id', $page['instagram']);
    set_setting('social_instagram_name', mb_substr($page['ig_name'], 0, 120));
    set_setting('social_auto_facebook', '1');
    set_setting('social_auto_instagram', $page['instagram'] !== '' ? '1' : '0');
    flash('success', 'Connected to the Facebook Page "' . $page['name'] . '"'
        . ($page['instagram'] !== ''
            ? ' and Instagram @' . $page['ig_name'] . '. Daily posting is on for both — press "Post lot of the day now" to test.'
            : '. No Instagram Business account is linked to that Page, so only Facebook is on. Link Instagram to the Page in Meta Business Suite and connect again.'));
    // The Page token itself, now that we know which Page and Instagram account it is for.
    $check = social_meta_token_check($page['token']);
    if ($check['valid'] && ($check['missing'] || ($page['instagram'] !== '' && $check['missing_instagram']))) {
        flash('error', social_meta_token_report($check));
    }
}

/**
 * Posts one or more photos with a caption. Several photos become a multi-photo post on
 * Facebook, a swipeable carousel on Instagram and an album on Telegram.
 *
 * @param list<string> $photos
 * @return array{ok: bool, id: string, error: string}
 */
function social_post_to(string $platform, array $photos, string $caption): array
{
    if (!$photos) {
        return ['ok' => false, 'id' => '', 'error' => 'No photo to post'];
    }
    $caption = social_with_register($caption, $platform);
    return match ($platform) {
        'facebook'  => social_post_facebook($photos, $caption),
        'instagram' => social_post_instagram($photos, $caption),
        'telegram'  => social_post_telegram($photos, $caption),
        'tiktok'    => social_post_tiktok($photos, $caption),
        default     => ['ok' => false, 'id' => '', 'error' => 'Unknown platform'],
    };
}

/** @param list<string> $photos */
function social_post_facebook(array $photos, string $caption): array
{
    $c = social_config();
    $page = SOCIAL_GRAPH . $c['facebook_page'];
    if (count($photos) === 1) {
        return social_http($page . '/photos', ['url' => $photos[0], 'caption' => $caption, 'access_token' => $c['facebook_token']]);
    }
    // Upload each photo unpublished, then publish one post that carries them all.
    $media = [];
    $lastError = '';
    foreach ($photos as $photo) {
        $upload = social_http($page . '/photos', ['url' => $photo, 'published' => 'false', 'access_token' => $c['facebook_token']]);
        if ($upload['ok']) {
            $media[] = json_encode(['media_fbid' => $upload['id']]);
        } else {
            $lastError = $upload['error'];
        }
    }
    if (!$media) {
        return ['ok' => false, 'id' => '', 'error' => $lastError ?: 'No photo could be uploaded'];
    }
    return social_http($page . '/feed', ['message' => $caption, 'attached_media' => $media, 'access_token' => $c['facebook_token']]);
}

/** @param list<string> $photos */
function social_post_instagram(array $photos, string $caption): array
{
    $c = social_config();
    $account = SOCIAL_GRAPH . $c['instagram_id'];
    $caption = mb_substr($caption, 0, 2100);

    // A carousel is built from item containers; a single photo is one container.
    $children = [];
    if (count($photos) > 1) {
        foreach ($photos as $photo) {
            $item = social_http($account . '/media', ['image_url' => $photo, 'is_carousel_item' => 'true', 'access_token' => $c['facebook_token']]);
            if ($item['ok']) {
                $children[] = $item['id'];
            }
        }
    }
    $container = count($children) >= 2
        ? social_http($account . '/media', ['media_type' => 'CAROUSEL', 'children' => implode(',', $children), 'caption' => $caption, 'access_token' => $c['facebook_token']])
        : social_http($account . '/media', ['image_url' => $photos[0], 'caption' => $caption, 'access_token' => $c['facebook_token']]);
    if (!$container['ok']) {
        return $container;
    }
    // Instagram fetches the photos in the background: wait until the container is ready.
    for ($try = 0; $try < 15; $try++) {
        sleep(2);
        $status = (string) (social_graph_get($container['id'], ['fields' => 'status_code', 'access_token' => $c['facebook_token']])['status_code'] ?? '');
        if ($status === 'FINISHED') {
            break;
        }
        if ($status === 'ERROR' || $status === 'EXPIRED') {
            return ['ok' => false, 'id' => '', 'error' => 'Instagram could not use the photos (' . $status . ')'];
        }
    }
    return social_http($account . '/media_publish', ['creation_id' => $container['id'], 'access_token' => $c['facebook_token']]);
}

/** @param list<string> $photos */
function social_post_telegram(array $photos, string $caption): array
{
    $c = social_config();
    $bot = 'https://api.telegram.org/bot' . $c['telegram_token'];
    if (count($photos) === 1) {
        return social_http($bot . '/sendPhoto', ['chat_id' => $c['telegram_chat'], 'photo' => $photos[0], 'caption' => mb_substr($caption, 0, 1024)]);
    }
    $media = [];
    foreach ($photos as $i => $photo) {
        $media[] = ['type' => 'photo', 'media' => $photo] + ($i === 0 ? ['caption' => mb_substr($caption, 0, 1024)] : []);
    }
    return social_http($bot . '/sendMediaGroup', ['chat_id' => $c['telegram_chat'], 'media' => json_encode($media)]);
}

function social_log(string $platform, string $kind, ?int $vehicleId, array $result, string $caption): void
{
    $caption = social_with_register($caption, $platform);   // as it went out
    if (!has_tables('social_posts')) {
        return;
    }
    db()->prepare('INSERT INTO social_posts (platform, kind, vehicle_id, status, remote_id, error, caption)
        VALUES (?, ?, ?, ?, ?, ?, ?)')->execute([
        $platform, $kind, $vehicleId, $result['ok'] ? 'posted' : 'failed',
        $result['id'] !== '' ? mb_substr($result['id'], 0, 120) : null,
        $result['error'] !== '' ? mb_substr($result['error'], 0, 255) : null, $caption,
    ]);
}

/** Has today's post of this kind already gone out on this platform? */
function social_posted_today(string $platform, string $kind): bool
{
    if (!has_tables('social_posts')) {
        return false;
    }
    $stmt = db()->prepare("SELECT COUNT(*) FROM social_posts
        WHERE platform = ? AND kind = ? AND status = 'posted' AND DATE(created_at) = CURDATE()");
    $stmt->execute([$platform, $kind]);
    return (int) $stmt->fetchColumn() > 0;
}

/**
 * Posts today's lot of the day ("lot") or the closing-soon roundup ("closing") to every
 * platform that is connected and switched on. $only limits it to one platform; $force
 * posts again on a day that already had one (the admin "Post now" button).
 *
 * @return array<string, string> platform => what happened, in words
 */
function social_run(string $kind = 'lot', ?string $only = null, bool $force = false, bool $pretend = false, ?string $slot = null): array
{
    $report = [];
    if ($kind === 'closing') {
        $lots = social_closing_lots();
        $lot = $lots[0] ?? null;
    } else {
        $lot = social_pick_lot();
        $lots = $lot ? [$lot] : [];
    }
    if (!$lot) {
        return ['all' => 'Nothing to post: no open lots with photos' . ($kind === 'closing' ? ' closing in the next day' : '') . '.'];
    }
    if ($kind !== 'closing' && !$pretend) {
        social_claim_pick((int) $lot['id']);
    }

    $config = social_config();
    // Reels: made once per run, the first time a platform wants one, and shared by all of them.
    $reel = null;
    $reels = social_reels_on();
    foreach (array_keys(SOCIAL_PLATFORMS) as $platform) {
        if ($only !== null && $only !== $platform) {
            continue;
        }
        if (!social_connected($platform)) {
            $report[$platform] = 'not connected';
            continue;
        }
        if ($only === null && !$config['auto'][$platform]) {
            $report[$platform] = 'connected, automatic posting switched off';
            continue;
        }
        if ($slot !== null && isset(SOCIAL_PLATFORM_SLOTS[$platform]) && !in_array($slot, SOCIAL_PLATFORM_SLOTS[$platform], true)) {
            $report[$platform] = 'posts at ' . implode(', ', SOCIAL_PLATFORM_SLOTS[$platform]) . ' only';
            continue;
        }
        if (!$force && social_posted_today($platform, $kind)) {
            $report[$platform] = 'already posted today';
            continue;
        }
        $caption = $kind === 'closing' ? social_closing_caption($lots, $platform) : social_caption($lot, $platform);
        $photos = social_photos($lots, $platform);
        $what = ($kind === 'closing' ? count($lots) . ' lots closing soon' : vehicle_title($lot))
            . ' (' . count($photos) . ' photo' . (count($photos) === 1 ? '' : 's') . ')';
        $asReel = $reels && in_array($platform, SOCIAL_REEL_PLATFORMS, true);
        if ($pretend) {
            $report[$platform] = 'would post ' . ($asReel ? 'a Reel of ' : '') . $what;
            continue;
        }
        $note = '';
        if ($asReel) {
            $reel ??= social_video_mp4(video_build($lots, $kind, social_reel_profile(), 'short'));
            if ($reel['ok']) {
                $result = match ($platform) {
                    'facebook'  => social_post_facebook_reel($reel['url'], $caption),
                    'instagram' => social_post_instagram_reel($reel['url'], $caption),
                    'tiktok'    => social_post_tiktok_video($reel['proxy'], $caption),
                };
                $what = 'a Reel of ' . ($kind === 'closing' ? count($lots) . ' lots closing soon' : vehicle_title($lot));
                if ($platform === 'tiktok' && !$result['ok']) {
                    // TikTok refused the video: the photo carousel still goes out.
                    $asReel = false;
                    $note = ' (as photos — TikTok refused the ' . $result['error'] . ')';
                    $what = ($kind === 'closing' ? count($lots) . ' lots closing soon' : vehicle_title($lot))
                        . ' (' . count($photos) . ' photo' . (count($photos) === 1 ? '' : 's') . ')';
                }
            } else {
                $asReel = false;   // no video this time: the photos still go out
                $note = ' (as photos — ' . $reel['error'] . ')';
            }
        }
        if (!$asReel) {
            // YouTube takes a video the site builds from the photos; the rest take the photos.
            $result = $platform === 'youtube'
                ? social_post_youtube($lots, $kind, $caption)
                : social_post_to($platform, $photos, $caption);
        }
        social_log($platform, $kind, (int) $lot['id'], $result, $caption);
        $report[$platform] = $result['ok'] ? 'posted ' . $what . $note : 'failed: ' . $result['error'];
    }
    return $report;
}

/**
 * Twelve posts a day, four in each of South Africa's busiest windows on Facebook and
 * Instagram (Johannesburg time, whatever clock the server keeps): the morning commute,
 * lunch into the afternoon, and the evening. One evening slot is the closing-soon roundup.
 */
const SOCIAL_SCHEDULE = [
    '06:00' => 'lot',
    '07:00' => 'lot',
    '08:00' => 'lot',
    '09:00' => 'article',
    '12:00' => 'promo',
    '13:00' => 'lot',
    '14:00' => 'lot',
    '15:00' => 'article',
    '18:00' => 'promo',
    '19:00' => 'closing',
    '20:00' => 'lot',
    '21:00' => 'lot',
];

/**
 * How late a slot may still go out, so a cron run that was missed or delayed still posts.
 * Kept under an hour so a late slot cannot bunch up with the next hourly one.
 */
const SOCIAL_SCHEDULE_GRACE_MINUTES = 45;

/**
 * Runs whichever slot of SOCIAL_SCHEDULE is due and has not gone out today. Cron calls this
 * every 15 minutes (scripts/social_autopost.php --schedule); each slot posts once a day.
 *
 * @return array{slot: string, kind: string, report: array<string, string>}|null  null when nothing is due
 */
function social_run_schedule(bool $pretend = false, ?int $now = null): ?array
{
    $now ??= time();
    $today = date('Y-m-d', $now);
    $done = json_decode(setting('social_schedule_done', '{}'), true) ?: [];
    foreach (SOCIAL_SCHEDULE as $slot => $kind) {
        $at = strtotime($today . ' ' . $slot, $now);
        if ($now < $at || $now > $at + SOCIAL_SCHEDULE_GRACE_MINUTES * 60 || ($done[$slot] ?? '') === $today) {
            continue;
        }
        if (!$pretend) {
            // Claimed before posting, so two overlapping cron runs cannot both post it.
            $done[$slot] = $today;
            set_setting('social_schedule_done', json_encode($done));
        }
        if ($kind === 'article') {
            $next = social_guide_pick();
            if ($next !== null) {
                return ['slot' => $slot, 'kind' => 'article', 'report' => $pretend
                    ? ['all' => 'would share "' . $next['title'] . '"'] : social_share_guide()];
            }
            $kind = 'lot';   // no article to share: the slot still goes out, with a lot
        }
        if ($kind === 'promo') {
            $next = promo_next();
            if ($next !== null) {
                return ['slot' => $slot, 'kind' => 'promo', 'report' => $pretend
                    ? ['all' => 'would post promo picture #' . $next['id']] : promo_post()];
            }
            $kind = 'lot';   // no promo picture waiting: a lot instead
        }
        return ['slot' => $slot, 'kind' => $kind, 'report' => social_run($kind, null, true, $pretend, $slot)];
    }
    return null;
}

/**
 * Posting over the last $days days, per platform: how many went out, how many failed, and
 * when the last one did. For the admin dashboard.
 *
 * @return array<string, array{posted: int, failed: int, today: int, last: ?string}>
 */
function social_dashboard_stats(int $days = 7): array
{
    $stats = [];
    foreach (SOCIAL_PLATFORMS as $platform => $label) {
        $stats[$platform] = ['posted' => 0, 'failed' => 0, 'today' => 0, 'last' => null];
    }
    if (!has_tables('social_posts')) {
        return $stats;
    }
    $stmt = db()->prepare("SELECT platform,
            SUM(status = 'posted') AS posted, SUM(status = 'failed') AS failed,
            SUM(status = 'posted' AND created_at >= CURDATE()) AS today,
            MAX(CASE WHEN status = 'posted' THEN created_at END) AS last
        FROM social_posts WHERE created_at >= NOW() - INTERVAL ? DAY GROUP BY platform");
    $stmt->execute([$days]);
    foreach ($stmt as $row) {
        $stats[$row['platform']] = ['posted' => (int) $row['posted'], 'failed' => (int) $row['failed'],
            'today' => (int) $row['today'], 'last' => $row['last']];
    }
    return $stats;
}

/** @return list<array<string, mixed>> */
function social_recent_posts(int $limit = 30): array
{
    if (!has_tables('social_posts')) {
        return [];
    }
    return db()->query('SELECT p.*, v.year, v.make, v.model, v.slug FROM social_posts p
        LEFT JOIN vehicles v ON v.id = p.vehicle_id ORDER BY p.id DESC LIMIT ' . max(1, $limit))->fetchAll();
}
