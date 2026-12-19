<?php
/**
 * Momentum's region landing pages: /auctions-in/<slug> (region.php). The nine provinces, each with its own delivery routes, paperwork and questions — written per
 * region on purpose, because Google demotes pages that only swap the place name.
 * Brought across from the old Momentum site so the addresses Google knows keep working.
 */
declare(strict_types=1);

$GLOBALS['REGIONS'] = [

// ─────────────── SOUTH AFRICA — PROVINCES ───────────────────
'gauteng' => [
    'name'    => 'Gauteng',
    'type'    => 'province',
    'country' => 'South Africa',
    'cc'      => 'ZA',
    'cities'  => ['Johannesburg', 'Pretoria', 'Centurion', 'Sandton', 'Soweto', 'Vereeniging', 'Randfontein'],
    'kw'      => 'car auctions Gauteng',
    'title'   => 'Car Auctions in Gauteng | Bank Repossessed Vehicles Johannesburg & Pretoria',
    'intro'   => 'Gauteng is where our vehicles physically live. Both the Centurion head office and the Randfontein auction warehouse are inside the province, so Gauteng buyers can view a lot in person before bidding and collect the same day they pay.',
    'logistics' => 'Collection is free from our Randfontein warehouse (1 Leyland Rd, Aureus). Delivery anywhere inside Gauteng is free and usually happens within 48 hours of cleared payment.',
    'faq' => [
        ['q' => 'Can I view a car before I bid in Gauteng?',
         'a' => 'Yes. Registered bidders view the lots at our Randfontein warehouse every ' . VIEWING_DAY . ', ' . VIEWING_HOURS . '. Bring your ID and your bidder number, and quote the lot number.'],
        ['q' => 'How soon can I collect after winning?',
         'a' => 'Once payment reflects, usually the same working day. Bring your ID and proof of payment to the warehouse.'],
    ],
],

'kwazulu-natal' => [
    'name'    => 'KwaZulu-Natal',
    'type'    => 'province',
    'country' => 'South Africa',
    'cc'      => 'ZA',
    'cities'  => ['Durban', 'Pietermaritzburg', 'Newcastle', 'Richards Bay', 'Ladysmith'],
    'kw'      => 'car auctions KZN',
    'title'   => 'Car Auctions KZN | Bank Repossessed Vehicles Durban & Pietermaritzburg',
    'intro'   => 'KwaZulu-Natal buyers bid online and we road-freight the vehicle down the N3. Durban is also our handover point for buyers exporting through the port, so KZN sees a steady flow of both local and export-bound lots.',
    'logistics' => 'Vehicles move Johannesburg to Durban on the N3 corridor, typically 2-3 working days after cleared payment. Drop-off points are available in Durban, Pietermaritzburg and Richards Bay.',
    'faq' => [
        ['q' => 'Do you deliver to Durban?',
         'a' => 'Yes. We road-freight to Durban, Pietermaritzburg, Newcastle and Richards Bay. Quote the lot number and we will confirm the delivery date before you bid. Delivery is free anywhere in South Africa.'],
        ['q' => 'Can I export through Durban harbour?',
         'a' => 'Yes. We hand the vehicle over to your clearing agent at the port with the invoice, registration papers and SARS export documentation.'],
    ],
],

'western-cape' => [
    'name'    => 'Western Cape',
    'type'    => 'province',
    'country' => 'South Africa',
    'cc'      => 'ZA',
    'cities'  => ['Cape Town', 'Stellenbosch', 'Paarl', 'George', 'Worcester'],
    'kw'      => 'vehicle auctions Western Cape',
    'title'   => 'Vehicle Auctions Western Cape | Repossessed Cars Cape Town',
    'intro'   => 'Cape Town buyers consistently pay less at our auctions than at Western Cape dealer prices, because the stock originates from Gauteng bank repossessions where supply is highest. Delivery is free anywhere in South Africa, so the saving is yours.',
    'logistics' => 'Delivery runs Gauteng to Cape Town on the N1, generally 3-5 working days. We also drop in George and Worcester on the same route.',
    'faq' => [
        ['q' => 'Is it worth buying from Gauteng if I am in Cape Town?',
         'a' => 'Usually yes. Gauteng has far more repossession stock, so hammer prices are lower. Delivery is free, so compare the hammer price directly against local dealer pricing before you commit.'],
        ['q' => 'How long is delivery to Cape Town?',
         'a' => 'Typically 3-5 working days from cleared payment, using an insured car carrier on the N1.'],
    ],
],

'eastern-cape' => [
    'name'    => 'Eastern Cape',
    'type'    => 'province',
    'country' => 'South Africa',
    'cc'      => 'ZA',
    'cities'  => ['Gqeberha', 'Port Elizabeth', 'East London', 'Mthatha', 'Queenstown'],
    'kw'      => 'car auctions Eastern Cape',
    'title'   => 'Car Auctions Eastern Cape | Repossessed Vehicles Gqeberha & East London',
    'intro'   => 'Eastern Cape buyers bid online from Gqeberha, East London and Mthatha. Because local auction supply in the province is thin, buying from a Gauteng auction house widens the choice considerably at the same budget.',
    'logistics' => 'Delivery to Gqeberha and East London runs 3-4 working days. Mthatha and Queenstown are served on the same route with an extra day.',
    'faq' => [
        ['q' => 'Do you deliver to Gqeberha and East London?',
         'a' => 'Yes, on an insured carrier, typically 3-4 working days from cleared payment.'],
        ['q' => 'Can I bid without travelling to Gauteng?',
         'a' => 'Yes. Every lot has photographs, mileage, year, fuel type and transmission listed, and the whole auction runs online.'],
    ],
],

'free-state' => [
    'name'    => 'Free State',
    'type'    => 'province',
    'country' => 'South Africa',
    'cc'      => 'ZA',
    'cities'  => ['Bloemfontein', 'Welkom', 'Sasolburg', 'Bethlehem'],
    'kw'      => 'vehicle auctions Free State',
    'title'   => 'Vehicle Auctions Free State | Repossessed Cars Bloemfontein',
    'intro'   => 'The Free State sits on the N1 between our Gauteng warehouse and the Cape, which puts it on our regular delivery run.',
    'logistics' => 'Bloemfontein, Welkom and Sasolburg are on our regular N1 run. Expect 2-3 working days; delivery is free.',
    'faq' => [
        ['q' => 'What does delivery to Bloemfontein cost?',
         'a' => 'Nothing. Delivery is free anywhere in South Africa, and Bloemfontein is on our main N1 route, so it usually arrives within 2-3 working days of cleared payment.'],
    ],
],

'limpopo' => [
    'name'    => 'Limpopo',
    'type'    => 'province',
    'country' => 'South Africa',
    'cc'      => 'ZA',
    'cities'  => ['Polokwane', 'Tzaneen', 'Mokopane', 'Thohoyandou', 'Musina'],
    'kw'      => 'car auctions Limpopo',
    'title'   => 'Car Auctions Limpopo | Repossessed Bakkies & Cars Polokwane',
    'intro'   => 'Limpopo buyers lean heavily towards bakkies and double cabs, and that is exactly where bank repossession stock is deepest. Polokwane, Tzaneen and Mokopane buyers all get free delivery.',
    'logistics' => 'Polokwane is 3-4 hours from the warehouse on the N1 North, usually next-day or 2-day delivery. Musina and the far north are usually 2-3 working days.',
    'faq' => [
        ['q' => 'Do you have bakkies at auction?',
         'a' => 'Regularly. Hilux, Ranger, D-Max and NP200 come through repossession stock often. Filter by make on the auctions page or set an alert.'],
        ['q' => 'Do you deliver to Musina and Tzaneen?',
         'a' => 'Yes. Delivery is free anywhere in South Africa, Limpopo included — to your home, workplace or nearest police station.'],
    ],
],

'mpumalanga' => [
    'name'    => 'Mpumalanga',
    'type'    => 'province',
    'country' => 'South Africa',
    'cc'      => 'ZA',
    'cities'  => ['Mbombela', 'Nelspruit', 'Witbank', 'Emalahleni', 'Secunda', 'Ermelo'],
    'kw'      => 'vehicle auctions Mpumalanga',
    'title'   => 'Vehicle Auctions Mpumalanga | Repossessed Cars Mbombela & Witbank',
    'intro'   => 'Mpumalanga is close enough to Gauteng that many buyers simply drive through to view and collect. Witbank and Secunda are under two hours from the warehouse; Mbombela is a comfortable half-day.',
    'logistics' => 'Witbank, Secunda and Ermelo are short-haul. Mbombela and the Lowveld are next-day. Self-collection is popular and free.',
    'faq' => [
        ['q' => 'Can I drive through and collect myself?',
         'a' => 'Yes, and it is free. Witbank is roughly 90 minutes from the Randfontein warehouse. Bring your ID, bidder number and proof of payment.'],
    ],
],

'north-west' => [
    'name'    => 'North West',
    'type'    => 'province',
    'country' => 'South Africa',
    'cc'      => 'ZA',
    'cities'  => ['Rustenburg', 'Mahikeng', 'Potchefstroom', 'Klerksdorp', 'Brits'],
    'kw'      => 'car auctions North West',
    'title'   => 'Car Auctions North West | Repossessed Vehicles Rustenburg & Mahikeng',
    'intro'   => 'The Randfontein warehouse sits on the Gauteng side of the North West border, so Rustenburg, Potchefstroom and Brits buyers are among the closest in the country. Mahikeng buyers are also within reach of the Ramatlabama border for Botswana crossings.',
    'logistics' => 'Rustenburg, Brits, Potchefstroom and Klerksdorp are all short-haul from Randfontein. Mahikeng is a single-day run.',
    'faq' => [
        ['q' => 'How far is the warehouse from Rustenburg?',
         'a' => 'Roughly 90 minutes. Many North West buyers collect in person rather than paying for transport.'],
    ],
],

'northern-cape' => [
    'name'    => 'Northern Cape',
    'type'    => 'province',
    'country' => 'South Africa',
    'cc'      => 'ZA',
    'cities'  => ['Kimberley', 'Upington', 'Springbok', 'De Aar'],
    'kw'      => 'vehicle auctions Northern Cape',
    'title'   => 'Vehicle Auctions Northern Cape | Repossessed Cars Kimberley & Upington',
    'intro'   => 'The Northern Cape has almost no local auction supply, which is why buyers here rely on online bidding into Gauteng. Kimberley is the main delivery hub; Upington and Springbok are served on scheduled runs.',
    'logistics' => 'Kimberley is on the N12 and takes 2-3 working days. Upington and Springbok run on a scheduled basis, so ask for timing before you bid.',
    'faq' => [
        ['q' => 'Do you deliver to Upington?',
         'a' => 'Yes, on a scheduled run rather than daily. Confirm the next available slot with us before bidding so you can plan collection.'],
    ],
],

];

/** All regions, keyed by slug. */
function region_all(): array {
    return $GLOBALS['REGIONS'];
}

/** One region by slug, or null. */
function region_get(string $slug): ?array {
    return $GLOBALS['REGIONS'][$slug] ?? null;
}

/** Only the South African provinces. */
function region_provinces(): array {
    return array_filter(region_all(), fn($r) => $r['type'] === 'province');
}

/** Country pages: none any more (BidCo covers SADC); kept so older callers get an empty list. */
function region_countries(): array {
    return array_filter(region_all(), fn($r) => $r['type'] === 'country');
}
