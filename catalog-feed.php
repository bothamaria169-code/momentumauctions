<?php
/**
 * Vehicle catalogue feed for Facebook / Instagram (Meta Commerce Manager) and TikTok
 * catalogues, so the ad platforms can build carousel and retargeting ads from the lots.
 *
 *   /catalog-feed.php              Meta: id, title, description, availability, condition, price, link, image_link, brand
 *   /catalog-feed.php?for=tiktok   TikTok: the same columns, with sku_id in place of id
 *
 * Only lots open for bidding are listed. The platforms fetch it on the schedule set up
 * when the feed is added (daily is right), so it never needs uploading by hand.
 */
require_once __DIR__ . '/config.php';

$tiktok = input('for') === 'tiktok';

header('Content-Type: text/csv; charset=utf-8');
header('Cache-Control: public, max-age=1800');
header('X-Robots-Tag: noindex');

$out = fopen('php://output', 'w');
fputcsv($out, [$tiktok ? 'sku_id' : 'id', 'title', 'description', 'availability', 'condition', 'price',
    'link', 'image_link', 'brand', 'item_group_id']);

$lots = fetch_vehicles("v.status = 'active' AND v.auction_ends_at > NOW()", [], 'v.auction_ends_at ASC', 1000);
foreach ($lots as $v) {
    $price = (float) ($v['current_bid'] ?: $v['starting_bid']);
    if ($price <= 0 || empty($v['cover'])) {
        continue;   // both platforms reject a product without a price or a photo
    }
    $facts = implode(' · ', array_filter([
        (int) ($v['mileage'] ?? 0) > 0 ? format_km($v['mileage']) : '',
        nice_label((string) ($v['transmission'] ?? '')),
        nice_label((string) ($v['fuel_type'] ?? '')),
    ]));
    $about = trim((string) preg_replace('/\s+/', ' ', (string) ($v['description'] ?? '')));
    $description = trim(($facts !== '' ? $facts . '. ' : '')
        . ($about !== '' ? $about . ' ' : '')
        . 'On auction at ' . SITE_NAME . ', closes ' . format_datetime($v['auction_ends_at'], 'j M Y H:i')
        . '. Free delivery anywhere in South Africa; delivery to every SADC country.');

    fputcsv($out, [
        (string) ($v['stock_code'] ?: $v['id']),
        mb_substr(vehicle_title($v), 0, 150),
        mb_substr($description, 0, 4900),
        'in stock',
        'used',
        number_format($price, 2, '.', '') . ' ZAR',
        absolute_url('vehicle.php') . '?slug=' . rawurlencode((string) $v['slug']),
        str_replace('tr=w-640', 'tr=w-1080', absolute_link(media($v['cover']))),
        make_label($v['make']) ?: SITE_NAME,
        (string) ($v['category'] ?? ''),
    ]);
}
fclose($out);
