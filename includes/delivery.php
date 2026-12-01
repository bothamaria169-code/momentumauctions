<?php
/**
 * Delivery estimates for the lot page and the SADC page (includes/delivery-calc.php).
 *
 * South Africa is free. For every other SADC country the office types a "from" price per
 * country in Admin → Fees & terms → Delivery, separately for light vehicles (cars, bakkies)
 * and heavy ones (trucks, trailers, plant, farm). A country with no price shows "we quote
 * this one" and a WhatsApp button, so the calculator is useful before any price is filled in.
 * Stored as JSON in the setting delivery_rates: {"ZW": {"light": 18000, "heavy": 45000}, ...}
 */

const DELIVERY_HEAVY_CATEGORIES = ['truck', 'trailer', 'plant', 'farm'];

/** @return array<string, array{light: ?float, heavy: ?float}> keyed by country code */
function delivery_rates(string $setting = 'delivery_rates'): array
{
    $saved = json_decode(has_tables('settings') ? setting($setting) : '', true);
    $rates = [];
    foreach (array_keys(delivery_countries()) as $code) {
        $row = is_array($saved[$code] ?? null) ? $saved[$code] : [];
        $rates[$code] = [
            'light' => isset($row['light']) && (float) $row['light'] > 0 ? (float) $row['light'] : null,
            'heavy' => isset($row['heavy']) && (float) $row['heavy'] > 0 ? (float) $row['heavy'] : null,
        ];
    }
    return $rates;
}

/** The SADC countries outside South Africa, in the order buyers most often come from. */
function delivery_countries(): array
{
    $first = ['ZW', 'ZM', 'BW', 'NA', 'MZ', 'MW', 'LS', 'SZ'];
    $all = array_diff_key(SADC_COUNTRIES, ['ZA' => '']);
    return array_intersect_key($all, array_flip($first)) + $all;
}

function delivery_is_heavy(?string $category): bool
{
    return in_array((string) $category, DELIVERY_HEAVY_CATEGORIES, true);
}

/** What the calculator needs, for the data-delivery attribute. */
function delivery_calc_data(?array $vehicle = null): array
{
    return [
        'heavy'     => $vehicle ? delivery_is_heavy($vehicle['category'] ?? null) : null,
        'countries' => delivery_countries(),
        'rates'     => delivery_rates(),
        'whatsapp'  => whatsapp_url(''),
        'lot'       => $vehicle ? vehicle_title($vehicle) . ' (' . absolute_url('vehicle.php') . '?slug=' . $vehicle['slug'] . ')' : '',
    ];
}

/** "Meet at the border" prices per country (light / heavy), in the setting border_rates. Same shape as delivery_rates(). */
function border_rates(): array
{
    return delivery_rates('border_rates');
}

// ── Handover for Pre-Auction and finance: test drive at head office, delivery, or meet at the border ──

const HANDOVER_KINDS = [
    'viewing'  => 'Test drive at our head office',
    'delivery' => 'Deliver it to me (free in South Africa to your home, work or nearest police station; SADC countries at our delivery price)',
    'border'   => 'Meet me at the border (SADC, at our border price)',
];

/** The price of this handover: 0.0 free, a figure, or null when we still have to quote it. */
function handover_fee(string $how, string $country, bool $heavy): ?float
{
    $size = $heavy ? 'heavy' : 'light';
    return match ($how) {
        'delivery' => $country === 'ZA' ? 0.0 : (delivery_rates()[$country][$size] ?? null),
        'border'   => border_rates()[$country][$size] ?? null,
        default    => 0.0,
    };
}

/** Is the vehicle on this application a heavy one (trucks, plant…), for the price column? */
function handover_heavy(array $details): bool
{
    $id = (int) ($details['quote']['vehicle_id'] ?? $details['bn']['vehicle_id'] ?? 0);
    $vehicle = $id ? find_vehicle(null, $id) : null;
    return $vehicle ? delivery_is_heavy($vehicle['category'] ?? null) : false;
}

/**
 * The client's handover choice from the form: [fields to keep on the viewing record, error or null].
 * @return array{0: array, 1: ?string}
 */
function handover_from_input(array $details): array
{
    $how = input('how', 'viewing');
    if (!isset(HANDOVER_KINDS[$how]) || $how === 'viewing') {
        return [['how' => 'viewing', 'country' => '', 'place' => '', 'fee' => 0.0], null];
    }
    $country = strtoupper(trim(input('country')));
    $countries = ($how === 'delivery' ? ['ZA' => SADC_COUNTRIES['ZA']] : []) + delivery_countries();
    if (!isset($countries[$country])) {
        return [[], 'Please choose the country.'];
    }
    $spot = $how === 'delivery' && $country === 'ZA' ? input('spot', 'home') : '';
    if ($spot !== '' && !isset(HANDOVER_SA_SPOTS[$spot])) {
        $spot = 'home';
    }
    $place = mb_substr(trim(input('place')), 0, 160);
    if (mb_strlen($place) < 3) {
        return [[], match (true) {
            $how === 'border'   => 'Please tell us which border post suits you.',
            $spot === 'police'  => 'Please give the name and town of your nearest police station.',
            $spot === 'work'    => 'Please give your workplace\'s name and address.',
            default             => 'Please give the town and address for delivery.',
        }];
    }
    return [['how' => $how, 'country' => $country, 'spot' => $spot, 'place' => $place, 'fee' => handover_fee($how, $country, handover_heavy($details))], null];
}

/** Where it happens, in one line: for pages, emails and the admin desk. */
function handover_where(array $v): string
{
    $country = SADC_COUNTRIES[$v['country'] ?? ''] ?? '';
    return match ($v['how'] ?? 'viewing') {
        'delivery' => 'Delivery to ' . (match ($v['spot'] ?? '') { 'work' => 'workplace: ', 'police' => 'police station: ', 'home' => 'home: ', default => '' })
            . ($v['place'] ?? '') . ($country !== '' ? ', ' . $country : ''),
        'border'   => 'Meet at the border: ' . ($v['place'] ?? '') . ($country !== '' ? ' (for ' . $country . ')' : ''),
        default    => 'Head office: ' . COMPANY_HEAD_OFFICE,
    };
}

/** What it costs, in words ('' for a head-office test drive). */
function handover_fee_label(array $v): string
{
    $how = $v['how'] ?? 'viewing';
    if ($how === 'viewing') {
        return '';
    }
    $fee = $v['fee'] ?? null;
    $sadc = ($v['country'] ?? '') !== 'ZA';
    $when = $sadc ? ' — paid by EFT before we deliver, together with your commitment or deposit (no cash)' : ' — added to your final invoice';
    if (!empty($v['fee_confirmed'])) {
        return (float) $fee <= 0 ? 'Free delivery (Momentum logistics)' : format_rand((float) $fee) . ' (Momentum logistics)' . $when;
    }
    if ($fee === null) {
        return 'Price to be quoted by our office' . $when;
    }
    return (float) $fee <= 0 ? 'Free delivery in South Africa' : 'From ' . format_rand((float) $fee) . ', confirmed by our office' . $when;
}

/** Where in South Africa we deliver free. */
const HANDOVER_SA_SPOTS = ['home' => 'My home address', 'work' => 'My workplace', 'police' => 'My nearest police station'];

const HANDOVER_DAYS = 'Outside South Africa, delivery takes 3 to 5 days after payment, allowing for any delays on the road or at the border — our office confirms the day with you.';

/** The 3-to-5-day note, for SADC clients only ('' in South Africa and for a head-office test drive). */
function handover_days(array $v): string
{
    return ($v['how'] ?? 'viewing') !== 'viewing' && ($v['country'] ?? '') !== 'ZA' && ($v['country'] ?? '') !== '' ? HANDOVER_DAYS : '';
}

/** "viewing and test drive", "delivery" or "handover at the border", for sentences. */
function handover_noun(array $v): string
{
    return match ($v['how'] ?? 'viewing') {
        'delivery' => 'delivery',
        'border'   => 'handover at the border',
        default    => 'viewing and test drive',
    };
}

/**
 * The handover the client chose on the Pre-Auction or finance application behind this invoice
 * (delivery or meet at the border), or null for a head-office test drive / no application.
 */
function invoice_handover(array $invoice): ?array
{
    if (empty($invoice['id']) || !in_array($invoice['kind'] ?? '', ['pre_auction', 'finance'], true)) {
        return null;
    }
    $type = $invoice['kind'] === 'finance' ? 'finance' : 'offer';
    $find = db()->prepare('SELECT details FROM enquiries WHERE type = ? AND details LIKE ? ORDER BY id DESC LIMIT 5');
    $find->execute([$type, '%"invoice_id":' . (int) $invoice['id'] . '%']);
    foreach ($find->fetchAll(PDO::FETCH_COLUMN) as $json) {
        $d = json_decode((string) $json, true) ?: [];
        $linked = (int) ($type === 'finance' ? ($d['invoice_id'] ?? 0) : ($d['bn']['invoice_id'] ?? 0));
        if ($linked === (int) $invoice['id']) {
            $v = (array) ($d['viewing'] ?? []);
            return in_array($v['how'] ?? 'viewing', ['delivery', 'border'], true) ? $v : null;
        }
    }
    return null;
}

/** One sentence for the invoice: where the client receives and test drives the vehicle, the cost and, outside SA, the pay-first rule. */
function invoice_handover_text(array $v): string
{
    $sadc = ($v['country'] ?? 'ZA') !== 'ZA';
    $test = 'Once you have your Buyer\'s Code, we move the vehicle to ' . (($v['how'] ?? '') === 'border' ? 'the border post you chose' : 'your chosen address')
        . ', where you get 1 hour 30 minutes to view, inspect and test drive it, then decide.';
    $fee = $v['fee'] ?? null;
    $cost = !empty($v['fee_confirmed'])
        ? ((float) $fee <= 0 ? 'Delivery by Momentum\'s own logistics is free' : 'The cost, with Momentum\'s own logistics, is ' . format_rand((float) $fee))
        : ($fee === null ? 'The cost is quoted by our office' : ((float) $fee <= 0 ? 'Delivery is free' : 'The cost is from ' . format_rand((float) $fee) . ', confirmed by our office'));
    return 'Your choice: ' . handover_where($v) . '. ' . $test . ' ' . $cost
        . ($sadc ? ', and is paid by EFT together with your ' . (($v['_kind'] ?? '') === 'finance' ? 'deposit' : 'commitment') . ' before we deliver (no cash). Allow 3 to 5 days after payment for delays on the road or at the border.' : '.');
}
