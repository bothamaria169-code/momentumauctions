<?php
// ============================================================
// regions.php — Momentum Auctions region data
// ------------------------------------------------------------
// Powers region.php (the landing pages), sitemap.php and the
// footer link block.
//
// Each entry must carry genuinely different information — real
// delivery routes, real paperwork, real prices. Google demotes
// "doorway pages" that are the same text with the city swapped,
// so the `intro`, `logistics` and `faq` fields below are written
// per region on purpose. Keep it that way when you add more.
// ============================================================

$REGIONS = [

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
    'logistics' => 'Collection is free from our Randfontein warehouse (1 Leyland Rd, Aureus). Delivery anywhere inside Gauteng is a flat short-haul rate and usually happens within 48 hours of cleared payment.',
    'faq' => [
        ['q' => 'Can I view a car before I bid in Gauteng?',
         'a' => 'Yes. Viewing at our Randfontein warehouse runs on weekdays 08:00-17:00 and Saturdays 09:00-13:00. Bring your ID and quote the lot number.'],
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
         'a' => 'Yes. We road-freight to Durban, Pietermaritzburg, Newcastle and Richards Bay. Quote the lot number and we will confirm the exact transport cost before you bid.'],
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
    'intro'   => 'Cape Town buyers consistently pay less at our auctions than at Western Cape dealer prices, because the stock originates from Gauteng bank repossessions where supply is highest. The transport cost is usually still well under the price gap.',
    'logistics' => 'Delivery runs Gauteng to Cape Town on the N1, generally 3-5 working days. We also drop in George and Worcester on the same route.',
    'faq' => [
        ['q' => 'Is it worth buying from Gauteng if I am in Cape Town?',
         'a' => 'Usually yes. Gauteng has far more repossession stock, so hammer prices are lower. Add the transport quote to your maximum bid and compare against local dealer pricing before you commit.'],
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
    'intro'   => 'The Free State sits on the N1 between our Gauteng warehouse and the Cape, which makes it one of the cheapest provinces to deliver into. Bloemfontein buyers often pay the lowest transport add-on of any province outside Gauteng.',
    'logistics' => 'Bloemfontein, Welkom and Sasolburg are on our regular N1 run. Expect 2-3 working days and a low transport rate.',
    'faq' => [
        ['q' => 'What does delivery to Bloemfontein cost?',
         'a' => 'Bloemfontein is on our main N1 route so it carries one of our lowest transport rates. Request a quote with the lot number before bidding.'],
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
    'intro'   => 'Limpopo buyers lean heavily towards bakkies and double cabs, and that is exactly where bank repossession stock is deepest. Musina buyers are also within an hour of Beitbridge, which makes Limpopo a common staging point for Zimbabwe exports.',
    'logistics' => 'Polokwane is 3-4 hours from the warehouse on the N1 North, usually next-day or 2-day delivery. Musina deliveries can be timed with Beitbridge border crossings.',
    'faq' => [
        ['q' => 'Do you have bakkies at auction?',
         'a' => 'Regularly. Hilux, Ranger, D-Max and NP200 come through repossession stock often. Filter by make on the auctions page or set an alert.'],
        ['q' => 'Can I collect in Musina before crossing to Zimbabwe?',
         'a' => 'Yes. Tell us at invoicing and we will route the vehicle to Musina and prepare the SARS export paperwork for Beitbridge.'],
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
         'a' => 'Yes, and it is free. Witbank is roughly 90 minutes from the Randfontein warehouse. Bring ID and proof of payment.'],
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

// ─────────────── SADC — CROSS-BORDER MARKETS ────────────────
'botswana' => [
    'name'    => 'Botswana',
    'type'    => 'country',
    'country' => 'Botswana',
    'cc'      => 'BW',
    'cities'  => ['Gaborone', 'Francistown', 'Maun', 'Palapye', 'Lobatse'],
    'kw'      => 'car auctions Botswana',
    'title'   => 'Car Auctions Botswana | Buy Repossessed Cars from South Africa',
    'intro'   => 'Botswana buyers import from South African auctions because the local used-vehicle market is small and priced off SA anyway. Gaborone is under four hours from our warehouse via the Tlokweng or Pioneer Gate border, which makes Botswana the easiest cross-border market we serve.',
    'logistics' => 'Most Botswana buyers cross at Tlokweng Gate (Gaborone) or Ramatlabama (via Mahikeng). Francistown buyers usually cross at Martins Drift. We prepare the export paperwork; your clearing agent handles the BURS side.',
    'export'  => [
        'Vehicle registration papers and a tax invoice from Momentum Auctions',
        'SARS export declaration (we lodge this once payment clears)',
        'SAPS police clearance certificate for the vehicle',
        'Your Omang or passport, and a clearing agent appointed at the Botswana side',
        'BURS import duty and VAT, calculated on the vehicle value at the border',
    ],
    'faq' => [
        ['q' => 'Can someone in Botswana bid on a South African car auction?',
         'a' => 'Yes. Registration and bidding are fully online, so you can bid from Gaborone or Francistown. You only need to be physically involved at collection or border clearance.'],
        ['q' => 'Which border post should I use?',
         'a' => 'Gaborone buyers normally use Tlokweng Gate or Pioneer Gate. Francistown buyers use Martins Drift. We will route the vehicle to whichever post your clearing agent prefers.'],
        ['q' => 'What duties will I pay in Botswana?',
         'a' => 'BURS charges import duty and VAT calculated on the vehicle value at the border. Your clearing agent will quote the exact figure before you commit, so build it into your maximum bid.'],
        ['q' => 'Do you help with police clearance?',
         'a' => 'Yes. SAPS police clearance is part of the export pack we prepare after payment clears. It is required at the border, so do not travel without it.'],
    ],
],

'zimbabwe' => [
    'name'    => 'Zimbabwe',
    'type'    => 'country',
    'country' => 'Zimbabwe',
    'cc'      => 'ZW',
    'cities'  => ['Harare', 'Bulawayo', 'Gweru', 'Mutare', 'Masvingo'],
    'kw'      => 'car auctions Zimbabwe',
    'title'   => 'Car Auctions Zimbabwe | Import Repossessed Cars from South Africa',
    'intro'   => 'Zimbabwean buyers have imported from South African auctions for years, and Beitbridge remains the busiest route. Because ZIMRA duty is calculated on vehicle value and age, the low hammer prices at a repossession auction matter twice over: you pay less for the car and less at the border.',
    'logistics' => 'Harare and Masvingo buyers cross at Beitbridge; Bulawayo buyers often use Plumtree via Botswana. We can stage the vehicle in Musina, an hour from Beitbridge, so your clearing agent collects at the border.',
    'export'  => [
        'Vehicle registration papers and a tax invoice from Momentum Auctions',
        'SARS export declaration (we lodge this once payment clears)',
        'SAPS police clearance certificate for the vehicle',
        'Your passport and a ZIMRA-registered clearing agent',
        'ZIMRA duty, surtax and VAT — the surtax is much higher on vehicles over five years old, so check the age band before you bid',
    ],
    'faq' => [
        ['q' => 'Can I buy a car at a South African auction from Zimbabwe?',
         'a' => 'Yes. Registration and bidding happen online, so you can bid from Harare or Bulawayo. You appoint a clearing agent for the ZIMRA side and we prepare the South African export documents.'],
        ['q' => 'How does vehicle age affect what I pay at the border?',
         'a' => 'ZIMRA applies a surtax that steps up sharply on vehicles older than five years. A newer lot with a slightly higher hammer price can land cheaper once duty is added, so compare landed cost rather than bid price.'],
        ['q' => 'Do you deliver to Beitbridge?',
         'a' => 'We can stage the vehicle in Musina, about an hour from Beitbridge, so your agent takes over at the border. Tell us at invoicing.'],
        ['q' => 'What paperwork do I need at Beitbridge?',
         'a' => 'The tax invoice, registration papers, SARS export declaration and SAPS police clearance, plus your passport. Your clearing agent handles the ZIMRA import entry.'],
    ],
],

'namibia' => [
    'name'    => 'Namibia',
    'type'    => 'country',
    'country' => 'Namibia',
    'cc'      => 'NA',
    'cities'  => ['Windhoek', 'Walvis Bay', 'Swakopmund', 'Oshakati', 'Rundu'],
    'kw'      => 'car auctions Namibia',
    'title'   => 'Car Auctions Namibia | Import Repossessed Cars from South Africa',
    'intro'   => 'Namibia sits inside SACU with South Africa, which makes importing simpler here than anywhere else we ship: no import duty between member states, and the Namibian dollar is pegged to the rand so pricing is directly comparable.',
    'logistics' => 'Windhoek buyers usually cross at Nakop or Ariamsvlei on the N10 route through the Northern Cape. Walvis Bay is served on the same run.',
    'export'  => [
        'Vehicle registration papers and a tax invoice from Momentum Auctions',
        'SARS export declaration',
        'SAPS police clearance certificate for the vehicle',
        'Namibian ID or passport, and a clearing agent at the border',
        'Namibian VAT on import — but no SACU import duty, since Namibia and South Africa are in the same customs union',
    ],
    'faq' => [
        ['q' => 'Do I pay import duty bringing a car into Namibia?',
         'a' => 'No SACU import duty applies between South Africa and Namibia, but Namibian VAT is charged on import. That makes Namibia one of the cheaper markets to import into.'],
        ['q' => 'Which border post do Windhoek buyers use?',
         'a' => 'Most cross at Nakop or Ariamsvlei on the route through Upington.'],
    ],
],

'mozambique' => [
    'name'    => 'Mozambique',
    'type'    => 'country',
    'country' => 'Mozambique',
    'cc'      => 'MZ',
    'cities'  => ['Maputo', 'Matola', 'Beira', 'Nampula'],
    'kw'      => 'car auctions Mozambique',
    'title'   => 'Car Auctions Mozambique | Import Vehicles from South Africa',
    'intro'   => 'Maputo is one of the shortest cross-border runs we do — roughly five hours from the warehouse via the Lebombo border at Komatipoort. That short distance keeps transport costs low relative to the vehicle price.',
    'logistics' => 'Maputo and Matola buyers cross at Lebombo/Ressano Garcia. Beira and Nampula are longer hauls and are quoted per trip.',
    'export'  => [
        'Vehicle registration papers and a tax invoice from Momentum Auctions',
        'SARS export declaration',
        'SAPS police clearance certificate for the vehicle',
        'Passport and a clearing agent registered with Mozambican customs',
        'Mozambican import duty and VAT at the border',
    ],
    'faq' => [
        ['q' => 'How far is Maputo from your warehouse?',
         'a' => 'About five hours by road via Komatipoort and the Lebombo border post, which makes it one of our cheapest cross-border deliveries.'],
    ],
],

'zambia' => [
    'name'    => 'Zambia',
    'type'    => 'country',
    'country' => 'Zambia',
    'cc'      => 'ZM',
    'cities'  => ['Lusaka', 'Kitwe', 'Ndola', 'Livingstone'],
    'kw'      => 'car auctions Zambia',
    'title'   => 'Car Auctions Zambia | Import Repossessed Cars from South Africa',
    'intro'   => 'Zambian buyers reach us through Zimbabwe or Botswana, most commonly via Chirundu or Kazungula. It is a longer haul than Botswana or Zimbabwe, so it makes most sense on higher-value lots where the saving covers the freight.',
    'logistics' => 'Lusaka is typically routed through Beitbridge and Chirundu. Livingstone buyers often use Kazungula. Freight is quoted per trip.',
    'export'  => [
        'Vehicle registration papers and a tax invoice from Momentum Auctions',
        'SARS export declaration',
        'SAPS police clearance certificate for the vehicle',
        'Passport and a ZRA-registered clearing agent',
        'ZRA customs duty, excise and VAT at the border',
    ],
    'faq' => [
        ['q' => 'Is it worth importing to Lusaka from a South African auction?',
         'a' => 'It works best on higher-value vehicles where the auction saving comfortably covers the longer freight run. Ask for a landed-cost estimate before you bid.'],
    ],
],

'lesotho' => [
    'name'    => 'Lesotho',
    'type'    => 'country',
    'country' => 'Lesotho',
    'cc'      => 'LS',
    'cities'  => ['Maseru', 'Teyateyaneng', 'Mafeteng'],
    'kw'      => 'car auctions Lesotho',
    'title'   => 'Car Auctions Lesotho | Buy Repossessed Cars from South Africa',
    'intro'   => 'Lesotho is inside SACU and completely surrounded by South Africa, so importing is about as simple as cross-border gets: no SACU import duty, a short run through the Free State, and the loti pegged to the rand.',
    'logistics' => 'Maseru buyers cross at Maseru Bridge, roughly a day from the warehouse via Bloemfontein on the N1.',
    'export'  => [
        'Vehicle registration papers and a tax invoice from Momentum Auctions',
        'SARS export declaration',
        'SAPS police clearance certificate for the vehicle',
        'Lesotho ID or passport',
        'Lesotho VAT on import — no SACU import duty',
    ],
    'faq' => [
        ['q' => 'Do I pay import duty into Lesotho?',
         'a' => 'No SACU import duty, since Lesotho and South Africa share a customs union. Lesotho VAT is charged on import.'],
    ],
],

'eswatini' => [
    'name'    => 'Eswatini',
    'type'    => 'country',
    'country' => 'Eswatini',
    'cc'      => 'SZ',
    'cities'  => ['Mbabane', 'Manzini', 'Big Bend'],
    'kw'      => 'car auctions Eswatini',
    'title'   => 'Car Auctions Eswatini | Buy Repossessed Cars from South Africa',
    'intro'   => 'Eswatini is a SACU member, so there is no import duty from South Africa and the lilangeni is pegged to the rand. Mbabane is a half-day run through Mpumalanga, which keeps freight cheap.',
    'logistics' => 'Most buyers cross at Ngwenya/Oshoek near Mbabane. Manzini and Big Bend are served on the same route.',
    'export'  => [
        'Vehicle registration papers and a tax invoice from Momentum Auctions',
        'SARS export declaration',
        'SAPS police clearance certificate for the vehicle',
        'Eswatini ID or passport',
        'Eswatini VAT on import — no SACU import duty',
    ],
    'faq' => [
        ['q' => 'Which border post serves Mbabane?',
         'a' => 'Ngwenya/Oshoek is the usual crossing, about half a day from our warehouse through Mpumalanga.'],
    ],
],

];

/** All regions, keyed by slug. */
function region_all(): array {
    global $REGIONS;
    return $REGIONS;
}

/** One region by slug, or null. */
function region_get(string $slug): ?array {
    global $REGIONS;
    return $REGIONS[$slug] ?? null;
}

/** Only the South African provinces. */
function region_provinces(): array {
    return array_filter(region_all(), fn($r) => $r['type'] === 'province');
}

/** Only the cross-border countries. */
function region_countries(): array {
    return array_filter(region_all(), fn($r) => $r['type'] === 'country');
}
