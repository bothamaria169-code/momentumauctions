<?php
/**
 * Free Google traffic: a page for every vehicle type in every area we sell to, and for the
 * budgets people search ("bakkies for sale Polokwane", "cars under R100 000").
 *
 *   /for-sale                          the hub with every link
 *   /for-sale/bakkies                  a type, anywhere in South Africa
 *   /for-sale/bakkies/polokwane        a type for buyers in a town or a SADC country
 *   /for-sale/cars/under-100000        a type within a budget
 *
 * Every page shows the live stock (which stands in our Randfontein warehouse) and says honestly how a
 * buyer in that place gets it: free delivery in South Africa, quoted delivery to SADC.
 * Reached through .htaccess (and router.php locally), or directly as for-sale.php?type=…
 */
declare(strict_types=1);

/** slug => [category or '' for all, plural, singular, budgets in rand] */
const SEO_TYPES = [
    'vehicles' => ['',        'Vehicles',          'vehicle',          [50000, 100000, 150000, 250000]],
    'cars'     => ['car',     'Cars',              'car',              [50000, 80000, 100000, 150000, 200000]],
    'bakkies'  => ['bakkie',  'Bakkies',           'bakkie',           [80000, 100000, 150000, 200000, 300000]],
    'trucks'   => ['truck',   'Trucks',            'truck',            [150000, 250000, 400000, 600000]],
    'trailers' => ['trailer', 'Trailers',          'trailer',          [50000, 100000, 200000]],
    'plant'    => ['plant',   'Heavy equipment',   'machine',          [150000, 300000, 500000]],
    'farm'     => ['farm',    'Farm equipment',    'tractor or implement', [50000, 100000, 250000]],
];

/**
 * slug => [name, kind, region]: 'near' = Gauteng, within reach of the Randfontein warehouse (come and view), 'sa' = elsewhere in
 * South Africa (free delivery), 'sadc' = a neighbouring country (delivery quoted).
 */
const SEO_PLACES = [
    'randfontein'   => ['Randfontein', 'near', 'Gauteng'],
    'krugersdorp'   => ['Krugersdorp (Mogale City)', 'near', 'Gauteng'],
    'roodepoort'    => ['Roodepoort', 'near', 'Gauteng'],
    'soweto'        => ['Soweto', 'near', 'Gauteng'],
    'johannesburg'  => ['Johannesburg', 'near', 'Gauteng'],
    'centurion'     => ['Centurion', 'near', 'Gauteng'],
    'pretoria'      => ['Pretoria', 'near', 'Gauteng'],
    'midrand'       => ['Midrand', 'near', 'Gauteng'],
    'ekurhuleni'    => ['Ekurhuleni (East Rand)', 'near', 'Gauteng'],
    'polokwane'     => ['Polokwane', 'sa', 'Limpopo'],
    'rustenburg'    => ['Rustenburg', 'sa', 'North West'],
    'mbombela'      => ['Mbombela (Nelspruit)', 'sa', 'Mpumalanga'],
    'emalahleni'    => ['eMalahleni (Witbank)', 'sa', 'Mpumalanga'],
    'bloemfontein'  => ['Bloemfontein', 'sa', 'Free State'],
    'durban'        => ['Durban', 'sa', 'KwaZulu-Natal'],
    'cape-town'     => ['Cape Town', 'sa', 'Western Cape'],
    'gqeberha'      => ['Gqeberha (Port Elizabeth)', 'sa', 'Eastern Cape'],
    'kimberley'     => ['Kimberley', 'sa', 'Northern Cape'],
    'botswana'      => ['Botswana', 'sadc', 'SADC'],
    'zimbabwe'      => ['Zimbabwe', 'sadc', 'SADC'],
    'namibia'       => ['Namibia', 'sadc', 'SADC'],
    'mozambique'    => ['Mozambique', 'sadc', 'SADC'],
    'zambia'        => ['Zambia', 'sadc', 'SADC'],
    'lesotho'       => ['Lesotho', 'sadc', 'SADC'],
    'eswatini'      => ['Eswatini', 'sadc', 'SADC'],
    'malawi'        => ['Malawi', 'sadc', 'SADC'],
];

function seo_page_url(string $type, ?string $place = null, ?int $under = null): string
{
    $path = 'for-sale/' . $type;
    if ($place !== null) {
        $path .= '/' . $place;
    } elseif ($under !== null) {
        $path .= '/under-' . $under;
    }
    return url($path);
}

/** "R100 000" without cents, for headings. */
function seo_rand(int $amount): string
{
    return 'R' . number_format($amount, 0, '.', ' ');
}

/** Every page, for the sitemap and the hub: list of [url, title]. */
function seo_all_pages(): array
{
    $out = [[url('for-sale'), 'Vehicles for sale']];
    foreach (SEO_TYPES as $type => [, $plural, , $budgets]) {
        $out[] = [seo_page_url($type), $plural . ' for sale'];
        foreach (SEO_PLACES as $place => [$name]) {
            $out[] = [seo_page_url($type, $place), $plural . ' for sale — ' . $name];
        }
        foreach ($budgets as $b) {
            $out[] = [seo_page_url($type, null, $b), $plural . ' under ' . seo_rand($b)];
        }
    }
    return $out;
}

/** The questions people ask before they buy, answered for this page (also FAQ data for Google). */
function seo_faq(string $plural, string $singular, ?array $place): array
{
    $name = $place[0] ?? 'South Africa';
    $kind = $place[1] ?? 'sa';
    $faq = [];
    $faq[] = ['How do I buy ' . a_or_an($singular) . ' ' . $singular . ' on auction at ' . SITE_NAME . '?',
        'Register for free, pay the refundable registration deposit to get your bidder number, and bid online from your phone. '
        . 'The highest bid when the lot closes wins. Lots without bids can be bought outright with Pre-Auction.'];
    if ($kind === 'sadc') {
        $faq[] = ['Can I buy from ' . $name . '?',
            'Yes. Buyers from ' . $name . ' bid online like anyone else. We help with the export paperwork, and we quote delivery to ' . $name . ' per vehicle. You can also collect at our Randfontein warehouse.'];
    } elseif ($kind === 'near') {
        $faq[] = ['Can I see the ' . strtolower($plural) . ' before I bid?',
            'Yes. Our auction warehouse is in Randfontein, on the West Rand — viewing is every ' . VIEWING_DAY . ', ' . VIEWING_HOURS . ', for registered bidders. ' . $name . ' is a short drive away.'];
    } else {
        $faq[] = ['Do you deliver to ' . $name . '?',
            'Yes — delivery is free anywhere in South Africa, including ' . $name . '. You can also view and collect at our Randfontein warehouse.'];
    }
    $faq[] = ['Can I get finance?',
        'Yes. We finance the vehicles on our auctions ourselves: no bank, no credit check, no ITC. You choose the deposit and the term, and we send you a quote.'];
    $faq[] = ['How often are new ' . strtolower($plural) . ' added?',
        'Every week. Set a free alert on this page and we email you the day one that matches comes in.'];
    return $faq;
}

function seo_faq_schema(array $faq): string
{
    $data = ['@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => array_map(static fn($q) => [
        '@type' => 'Question', 'name' => $q[0], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $q[1]],
    ], $faq)];
    return '<script type="application/ld+json">' . json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . '</script>';
}


/**
 * The stock a page shows: open for bids, coming up, or closed without bids (buy now).
 * @return array{0: int, 1: list<array>} [total, lots]
 */
function seo_stock(string $type, ?int $under = null, int $limit = 24, int $offset = 0): array
{
    [$category] = SEO_TYPES[$type] ?? [''];
    $where = "v.status IN ('active','coming_soon','ended') AND NOT (v.status = 'ended' AND v.bid_count > 0)";
    $params = [];
    if ($category !== '') {
        $where .= ' AND v.category = ?';
        $params[] = $category;
    }
    $price = 'COALESCE(NULLIF(v.current_bid, 0), v.starting_bid)';
    if ($under !== null) {
        $where .= " AND {$price} > 0 AND {$price} <= ?";
        $params[] = $under;
    }
    $count = db()->prepare("SELECT COUNT(*) FROM vehicles v WHERE {$where}");
    $count->execute($params);
    return [(int) $count->fetchColumn(), fetch_vehicles($where, $params, "v.status <> 'active', v.auction_ends_at IS NULL, v.auction_ends_at ASC", $limit, $offset)];
}
