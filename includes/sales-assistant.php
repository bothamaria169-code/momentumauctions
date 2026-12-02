<?php
/**
 * "Ask Momentum" — the website assistant. A chat bubble on every public page that answers questions
 * about bidding, Pre-Auction, in-house finance, fees and safety, and moves people to the next step
 * (register, Pre-Auction, finance, a viewing, or a call back from the team).
 *
 * It runs on the same Groq connection as the guides (Admin → Social media → AI). Everything it
 * knows comes from the site's live settings — fees, deposits, the Pre-Auction range, finance rules —
 * so when the office changes a figure, the assistant changes with it. On a vehicle page it also
 * knows that vehicle. When a visitor leaves a name and number it becomes an enquiry in the Inbox.
 *
 * Off with the setting assistant_on = 0 (Admin → Fees & terms).
 */
declare(strict_types=1);

/** Claude (Anthropic) runs the assistant when a Claude key is saved; otherwise the Groq connection the guides use. */
const ASSISTANT_LIVE_MARK = "\n\n[[LIVE]]\n\n";
/** Groq models with their own free allowance, tried in turn when the chosen one fails. */
const ASSISTANT_GROQ_BACKUPS = ['meta-llama/llama-4-scout-17b-16e-instruct', 'llama-3.1-8b-instant', 'openai/gpt-oss-20b'];
const CLAUDE_MESSAGES_URL = 'https://api.anthropic.com/v1/messages';
const CLAUDE_MODELS = [
    'claude-sonnet-5-5' => 'Claude Sonnet 5.5 — the best salesman (recommended)',
    'claude-haiku-5-5'  => 'Claude Haiku 5.5 — fastest and cheapest',
];

function claude_key(): string
{
    return trim(setting('claude_api_key', env('ANTHROPIC_API_KEY')));
}

/**
 * The system prompt as Claude blocks: the company knowledge (the same in every chat) is cached, so after the
 * first chat it costs about a tenth; the live part (date, auctions, stock, this vehicle) follows uncached.
 */
function claude_system_blocks(string $system): array
{
    [$stable, $live] = array_pad(explode(ASSISTANT_LIVE_MARK, $system, 2), 2, '');
    $blocks = [['type' => 'text', 'text' => $stable, 'cache_control' => ['type' => 'ephemeral']]];
    if (trim($live) !== '') {
        $blocks[] = ['type' => 'text', 'text' => $live];
    }
    return $blocks;
}

function assistant_provider(): string
{
    return claude_key() !== '' ? 'claude' : 'groq';
}

function assistant_ready(): bool
{
    if (setting('assistant_on', '1') !== '1') {
        return false;
    }
    return assistant_provider() === 'claude' || (function_exists('groq_ready') && groq_ready());
}

/**
 * Asks Claude. $messages as for groq_chat (the first may be the system prompt). Returns the text, or '' with $error set.
 */
function claude_chat(array $messages, string &$error = '', int $maxTokens = 700): string
{
    $system = '';
    $turns = [];
    foreach ($messages as $m) {
        if ($m['role'] === 'system') {
            $system .= $m['content'];
            continue;
        }
        $role = $m['role'] === 'assistant' ? 'assistant' : 'user';
        if ($turns && end($turns)['role'] === $role) {          // Claude needs user/assistant turns to alternate
            $turns[count($turns) - 1]['content'] .= "\n\n" . $m['content'];
        } else {
            $turns[] = ['role' => $role, 'content' => (string) $m['content']];
        }
    }
    while ($turns && $turns[0]['role'] !== 'user') {
        array_shift($turns);
    }
    $model = setting('claude_model', 'claude-sonnet-5-5');
    $h = curl_init(CLAUDE_MESSAGES_URL);
    curl_setopt_array($h, [
        CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 40, CURLOPT_CONNECTTIMEOUT => 6,
        CURLOPT_HTTPHEADER => ['x-api-key: ' . claude_key(), 'anthropic-version: 2023-06-01', 'content-type: application/json'],
        CURLOPT_POSTFIELDS => json_encode(['model' => isset(CLAUDE_MODELS[$model]) ? $model : 'claude-sonnet-5-5', 'max_tokens' => $maxTokens,
            'system' => claude_system_blocks($system), 'messages' => $turns, 'temperature' => 0.6], JSON_UNESCAPED_UNICODE),
    ]);
    $body = (string) curl_exec($h);
    $curlError = curl_error($h);
    curl_close($h);
    if ($curlError !== '') {
        $error = $curlError;
        return '';
    }
    $reply = json_decode($body, true) ?: [];
    $text = '';
    foreach ((array) ($reply['content'] ?? []) as $block) {
        if (($block['type'] ?? '') === 'text') {
            $text .= $block['text'];
        }
    }
    if (trim($text) === '') {
        $error = (string) ($reply['error']['message'] ?? 'Claude gave an empty reply');
    }
    return trim($text);
}

/** The company's facts and rules, from the live settings. */
function assistant_facts(): string
{
    $r = function_exists('finance_rules') ? finance_rules() : null;
    [$bnMin, $bnMax] = buynow_range();
    $vat = (int) round(VAT_RATE * 100);
    $lines = [
        'COMPANY: ' . COMPANY_LEGAL_NAME . ' t/a ' . SITE_NAME . ', a genuine South African vehicle auction company in Gauteng, founded ' . COMPANY_FOUNDED . '. '
            . 'Registration ' . COMPANY_REG_NO . ' (2008/020310/07), SARS tax no. ' . COMPANY_TAX_NO . '. Phone ' . COMPANY_PHONE . ', email ' . company_email() . ', website ' . absolute_url('index.php') . '. '
            . 'Auction warehouse: ' . COMPANY_ADDRESS . '. Head office (Pre-Auction and finance viewings): ' . COMPANY_HEAD_OFFICE . '. '
            . 'Important: "Momentum Auctioneers" with other phone numbers, R5 000 deposits or a 5% commission is a DIFFERENT, older business — never quote its figures.',
        'WHAT WE ARE: an auction company, not a dealership. Every vehicle comes from a liquidation, bank repossession or insolvency and is sold as is (voetstoots). '
            . 'We do not buy vehicles, keep stock or order vehicles in; each is one of a kind. No warranty and no service plan — buyers inspect before they buy. '
            . 'Some come through our auction partners, listed as ordinary Momentum lots. Because these are forced sales (to settle debts), the opening bids are often below market value, '
            . 'but buyers compete with other bidders, so the final price is set by the bidding. Most lots also have a confidential reserve; a lot that closes below it may still be approved by the seller. '
            . 'Availability is unpredictable: we cannot source a second unit or promise a future one, and once a lot is sold it is gone. What is advertised is what is available. '
            . 'Clients wanting a specific make or model should watch our auctions and set a free vehicle alert.',
        'BIDDING: register free online, then pay a refundable registration deposit of ' . format_rand((float) BIDDER_DEPOSIT) . ' (cars, bakkies) or '
            . format_rand((float) BIDDER_DEPOSIT_HEAVY) . ' (trucks, trailers, plant) to get a bidder number. Not won? Refunded within '
            . auction_term_int('deposit_refund_days') . ' working days. Bids exclude VAT. '
            . 'Winner\'s invoice: winning bid + admin/documentation fee ' . format_rand(admin_fee()) . ' + ' . $vat . '% VAT on both'
            . (buyers_premium_rate() > 0 ? ' + buyer\'s premium ' . buyers_premium_label() . ' of the bid' : '; no buyer\'s premium') . '; no release fee; the deposit comes off the invoice. '
            . 'Pay by EFT within ' . auction_term_int('payment_hours') . ' hours of the auction closing; collect within ' . auction_term_int('collection_days')
            . ' days of paying, then storage is ' . format_rand(auction_term('storage_per_day')) . ' a day plus VAT. Licensing, registration, roadworthy and delivery are not included. '
            . 'Viewing at the auction warehouse every ' . (function_exists('viewing_day_name') ? viewing_day_name() : VIEWING_DAY) . ', ' . VIEWING_HOURS . ', for registered bidders. A late bid extends the lot, so there is no sniping.',
        'PRE-AUCTION (pre-auction): on a lot without bids the client can buy at the Pre-Auction price. The client CHOOSES a commitment between ' . $bnMin . '% and ' . $bnMax . '% '
            . 'of the price; a person at Momentum approves it or suggests another % the client may accept or decline. The commitment is part of the price, not an extra cost. '
            . 'Once it is paid the vehicle comes off auction, is held in the client\'s name, and the client gets a 6-digit Buyer\'s Code to book an inspection and test drive at head office. '
            . 'After the test drive the client either pays the balance, or asks for the commitment back (refunded less a ' . format_rand(auction_term('withdrawal_fee')) . ' withdrawal fee). '
            . 'If the bank that owns the vehicle needs a higher % (up to full settlement), Momentum sends a "Commitment Declined" letter: top up, or get a FULL refund with no charge. '
            . 'Paying the commitment before viewing is Momentum\'s genuine process — it is how the vehicle is reserved.',
    ];
    if ($r) {
        $lines[] = 'IN-HOUSE FINANCE: Momentum finances the vehicle itself — no bank and no credit check. Vehicles from ' . format_rand($r['min_price'])
            . ($r['max_price'] > 0 ? ' to ' . format_rand($r['max_price']) : '') . '. Start-up deposit ' . finance_deposit_rule($r) . '; terms of '
            . implode(', ', $r['terms']) . ' months at about ' . rtrim(rtrim(number_format($r['rate'], 2), '0'), '.') . '% a year; instalments by debit order on pay day; '
            . 'comprehensive insurance required while on finance; the vehicle is registered to the client once paid in full; early settlement allowed. '
            . 'A quotation is valid for ' . $r['valid_days'] . ' days. Apply on the In-house finance page with ID, proof of income and proof of address.';
    }
    $lines[] = 'HANDOVER for Pre-Auction and finance clients (after the commitment or deposit is paid and the Buyer\'s Code issued): the client chooses on their Pre-Auction or finance page — '
        . 'a test drive at our head office, delivery (free anywhere in South Africa to their home, workplace or nearest police station; SADC countries at our delivery price), or meet at the border (SADC, at our border price). '
        . 'Delivery happens once the commitment or deposit is paid and the Buyer\'s Code issued; we move the vehicle to their chosen place, where they get 1 hour 30 minutes to view and test drive it, and then they decide (pay the balance or ask for the commitment back) — they do not have to come to head office. A head-office test drive and inspection in Centurion works exactly as before. SADC clients pay the commitment or deposit AND the delivery or border cost before we deliver, and SADC delivery takes 3 to 5 days after payment, allowing for delays on the road or at the border (this timing is for clients outside South Africa only); SADC clients can pay by EFT from their own bank (an international transfer may take a few days to reflect). All payments are by EFT only — we do not accept cash; our office confirms the date and the price.';
    $lines[] = 'MODEL GENERATIONS (clients often ask by generation): VW Polo 6 = 2010–2017, Polo 7 = 2018 onwards; the Polo Vivo is a separate, more basic model, '
        . 'so offer a Vivo only as an alternative, saying it is a Vivo. VW Golf 6 (VI) = 2009–2013, Golf 7 (VII) = 2013–2020, Golf 8 = 2021 onwards. '
        . 'For other makes, go by the year and say it plainly. If we do not have what they asked for, say so honestly, offer the closest vehicles we do have, and suggest a free vehicle alert ('
        . absolute_url('alerts.php') . ') so we tell them when one comes in.';
    $lines[] = 'REPORTS AND VINs: vehicles carry a DEKRA grade — Platinum (passed roadworthy), Gold (expected to pass), Green (may need repairs). '
        . 'Full DEKRA reports and VINs are NOT sent by WhatsApp or email (fraud prevention, POPIA); the report is shown and the VIN checked on the vehicle at the viewing. '
        . 'VINs are shared with registered bidders, approved finance clients and clients with a reserved vehicle.';
    $lines[] = 'SAFETY — how a client checks it is really us: invoices come from @momentumauctions.co.za and link to momentumauctions.co.za; pay ONLY into the account on the official invoice; '
        . 'our banking details never change by email, SMS or WhatsApp; call ' . COMPANY_PHONE . ' to confirm an invoice number before paying. '
        . 'Real warning signs: different banking details, a personal account, a website other than momentumauctions.co.za, pressure deadlines, anyone asking for a Buyer\'s Code, OTP or password.';
    $lines[] = 'USEFUL PAGES: register ' . absolute_url('register.php') . ' · auctions ' . absolute_url('auctions.php') . ' · stock ' . absolute_url('inventory.php')
        . ' · Pre-Auction ' . absolute_url('pre-auction.php') . ' · in-house finance ' . absolute_url('in-house-finance.php') . ' · vehicle alerts ' . absolute_url('alerts.php')
        . ' · contact ' . absolute_url('contact.php') . ' · WhatsApp ' . whatsapp_url('Hi ' . SITE_NAME);
    return implode("\n\n", $lines);
}

/** The vehicle the visitor is looking at, in a few lines. */
function assistant_vehicle_facts(string $slug): string
{
    if ($slug === '' || !($v = find_vehicle($slug))) {
        return '';
    }
    $live = live_state($v);
    $offer = pre_auction_offer($v);
    $dekra = dekra_status($v);
    $open = in_array($live['state'] ?? '', ['live', 'closing'], true);
    $bid = (float) ($live['current_bid'] ?? 0);
    $facts = ['THE VEHICLE ON THIS PAGE: ' . vehicle_title($v) . ' (stock no. ' . ($v['stock_code'] ?: '—') . '), ' . (CATEGORIES[$v['category']] ?? $v['category']) . '.'];
    $facts[] = 'Status: ' . ($v['status'] === 'sold' ? 'sold' : ($open ? 'on auction now, closes ' . format_datetime((string) $v['auction_ends_at'], 'D j M H:i') : str_replace('_', ' ', (string) $v['status']))) . '.';
    if ($open) {
        $facts[] = $bid > 0 ? 'Current bid ' . format_rand($bid) . ' (excl. VAT); next bid ' . ($live['next_bid_fmt'] ?? '') . '.' : 'No bids yet; opening bid ' . format_rand((float) $v['starting_bid']) . ' (excl. VAT).';
    }
    if (!empty($offer['can'])) {
        [$bnMin, $bnMax] = buynow_range();
        $facts[] = 'Pre-Auction price ' . format_rand($offer['price']) . ': commitment ' . format_rand(buynow_money($offer['price'], $bnMin)) . ' (' . $bnMin . '%) to '
            . format_rand(buynow_money($offer['price'], $bnMax)) . ' (' . $bnMax . '%).';
    }
    foreach (['year' => 'Year', 'mileage' => 'Mileage', 'fuel_type' => 'Fuel', 'transmission' => 'Gearbox', 'colour' => 'Colour'] as $col => $label) {
        if (!empty($v[$col])) {
            $facts[] = $label . ': ' . ($col === 'mileage' ? format_km($v[$col]) : nice_label((string) $v[$col])) . '.';
        }
    }
    if ($dekra['has']) {
        $facts[] = 'DEKRA: ' . ($dekra['tier'] !== '' ? ucfirst($dekra['tier']) : $dekra['grade']) . ($dekra['meaning'] !== '' ? ' — ' . $dekra['meaning'] : '') . '.';
    }
    $facts[] = 'Page: ' . absolute_url(ltrim(vehicle_url($v), '/')) . '.' . assistant_form_links($v);
    return implode(' ', $facts);
}

/**
 * The questions and answers published on the site's own pages (How it works, Live auction, Pre-Auction,
 * In-house finance), read from the pages themselves so the assistant says exactly what the site says.
 * Kept for a day; refreshed after a reply when it is older (never slows a reply down).
 */
const ASSISTANT_FAQ_PAGES = ['how-it-works.php', 'live-auction.php', 'pre-auction.php', 'in-house-finance.php'];

function assistant_site_faqs(): string
{
    $kb = json_decode(setting('assistant_kb', ''), true);
    return is_array($kb) ? (string) ($kb['text'] ?? '') : '';
}

/**
 * Only the published answers that touch on what the client is asking about (up to $max), so the
 * briefing stays small enough for the free AI allowance. Scored by shared words.
 */
function assistant_site_faqs_for(string $ask, int $max = 5): string
{
    $words = assistant_words($ask);
    if (!$words) {
        return '';
    }
    $scored = [];
    foreach (preg_split('~\n(?=Q: )~', assistant_site_faqs()) ?: [] as $i => $qa) {
        $qa = trim($qa);
        $score = $qa !== '' ? count(array_intersect_key($words, assistant_words($qa))) : 0;
        if ($score >= 2 || ($score === 1 && count($words) <= 3)) {
            $scored[] = [$score, -$i, $qa];
        }
    }
    rsort($scored);
    return implode("\n", array_column(array_slice($scored, 0, $max), 2));
}

/** The meaningful words in a text, as a set. */
function assistant_words(string $text): array
{
    static $skip = ['the','and','for','you','your','are','can','how','what','when','does','with','this','that','have','has','will','from','our','not','but','get','want',
        'any','there','they','them','its','was','were','been','into','about','which','who','why','would','could','should','need','just','like','also','more','than','then',
        'some','only','all','one','yes','okay','please','thanks','thank','hello','good','day','morning','afternoon','evening','momentum','lerato','vehicle','vehicles','car','cars'];
    $set = [];
    foreach (preg_split('~[^a-z0-9]+~', strtolower($text)) ?: [] as $w) {
        if (strlen($w) >= 3 && !ctype_digit($w) && !in_array($w, $skip, true)) {
            $set[rtrim($w, 's')] = true;
        }
    }
    return $set;
}

function assistant_site_faqs_stale(): bool
{
    $kb = json_decode(setting('assistant_kb', ''), true);
    return !is_array($kb) || (int) ($kb['at'] ?? 0) < time() - 86400;
}

/** Reads the FAQ sections of the site's pages. Returns how many answers it found. */
function assistant_site_faqs_refresh(): int
{
    $out = [];
    foreach (ASSISTANT_FAQ_PAGES as $page) {
        $h = curl_init(absolute_url($page));
        curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_USERAGENT => 'MomentumAssistant/1.0']);
        $html = (string) curl_exec($h);
        curl_close($h);
        if (!preg_match_all('~<details class="faq-item"[^>]*>\s*<summary>(.*?)</summary>\s*<div[^>]*>(.*?)</div>\s*</details>~s', $html, $m, PREG_SET_ORDER)) {
            continue;
        }
        foreach ($m as [, $q, $a]) {
            $q = trim(html_entity_decode(strip_tags($q), ENT_QUOTES));
            $a = trim(preg_replace('~\s+~', ' ', html_entity_decode(strip_tags($a), ENT_QUOTES)));
            if ($q !== '' && $a !== '') {
                $out[$q] = 'Q: ' . $q . ' A: ' . $a;
            }
        }
    }
    if ($out) {
        set_setting('assistant_kb', json_encode(['at' => time(), 'count' => count($out), 'text' => mb_substr(implode("\n", $out), 0, 14000)], JSON_UNESCAPED_UNICODE));
    }
    return count($out);
}

/** Vehicles on sale now, so the assistant can suggest real options (up to 25). */
function assistant_stock(string $ask = ''): string
{
    $rows = fetch_vehicles("v.status IN ('active','coming_soon','ended')", [], "FIELD(v.status,'active','coming_soon','ended'), v.auction_ends_at", 400);
    if (!$rows) {
        return 'VEHICLES ON SALE NOW: none listed at the moment — suggest vehicle alerts.';
    }
    $line = static function (array $v): string {
        $live = live_state($v);
        $open = in_array($live['state'] ?? '', ['live', 'closing'], true);
        $offer = pre_auction_offer($v);
        $bid = (float) ($live['current_bid'] ?? 0);
        return '- ' . vehicle_title($v) . (!empty($v['lot_number']) ? ' (Lot ' . $v['lot_number'] . ')' : '') . ' (' . (CATEGORIES[$v['category']] ?? $v['category']) . ((int) $v['mileage'] > 0 ? ', ' . format_km($v['mileage']) : '') . '): '
            . ($open ? ($bid > 0 ? 'current bid ' . format_rand($bid) : 'opening bid ' . format_rand((float) $v['starting_bid'])) . ', closes ' . format_datetime((string) $v['auction_ends_at'], 'D j M') : 'not on auction right now')
            . (!empty($offer['can']) ? '; Pre-Auction ' . format_rand($offer['price']) : '') . ' — ' . absolute_url(ltrim(vehicle_url($v), '/'))
            . assistant_form_links($v);
    };
    // The make and model words the client used ("polo", "vw", "hilux"): those lots get full details, wherever they sit in the list.
    $aliases = ['vw' => 'volkswagen', 'merc' => 'mercedes', 'benz' => 'mercedes', 'beemer' => 'bmw', 'landy' => 'land'];
    $words = [];
    foreach (preg_split('~[^a-z0-9-]+~', strtolower($ask)) ?: [] as $w) {
        $w = $aliases[$w] ?? $w;
        if (strlen($w) >= 3 && !ctype_digit($w)) {
            $words[$w] = true;
        }
    }
    $matched = [];
    $rest = [];
    foreach ($rows as $v) {
        $names = array_flip(preg_split('~[^a-z0-9-]+~', strtolower($v['make'] . ' ' . $v['model'])) ?: []);
        if ($words && array_intersect_key($words, $names)) {
            $matched[] = $v;
        } else {
            $rest[] = $v;
        }
    }
    // Full details (prices, closing, page and form links) only for what the client asked about; everything else as a short line.
    $detail = $matched ? array_slice($matched, 0, 8) : array_slice($rest, 0, 5);
    $others = array_values(array_filter(array_merge($matched, $rest), static fn($v) => !in_array($v, $detail, true)));
    $out = ($matched ? 'VEHICLES MATCHING WHAT THE CLIENT ASKED ABOUT' : 'CLOSING SOONEST') . " (excl. VAT; full details and links):\n" . implode("\n", array_map($line, $detail));
    if (count($rows) > count($detail)) {
        $out .= "\n\nALL OTHER STOCK (" . (count($rows) - count($detail)) . ' more; for details or links on one of these, give ' . absolute_url('inventory.php') . " or ask which one they mean):\n"
            . implode("\n", array_map(static fn($v) => '- ' . vehicle_title($v) . (!empty($v['lot_number']) ? ' (Lot ' . $v['lot_number'] . ')' : '')
                . (($p = (float) ($v['current_bid'] ?: $v['starting_bid']) ?: (float) (pre_auction_offer($v)['price'] ?? 0)) > 0 ? ' — ' . format_rand($p) : ''),
                $others));
    }
    return $out . "\n\nThe lists above are our COMPLETE stock right now. Before saying we have or don't have a vehicle, check them.";
}

/**
 * The forms a client fills in for this vehicle: the Pre-Auction form while it can be bought outright, and the
 * in-house finance quote while it has no bids. Empty when neither applies (a bid came in, sold…).
 */
function assistant_form_links(array $v): string
{
    $links = [];
    if (!empty(pre_auction_offer($v)['can'])) {
        $links[] = 'Pre-Auction form ' . absolute_url(ltrim(url('pre-auction.php', ['vehicle' => $v['slug']]), '/')) . '#reserve';
    }
    $price = function_exists('finance_inhouse_price') ? finance_inhouse_price($v) : 0.0;
    $rules = finance_rules();
    if ($price > 0 && $price >= $rules['min_price'] && ($rules['max_price'] <= 0 || $price <= $rules['max_price'])) {
        $links[] = 'finance quote ' . absolute_url(ltrim(url('in-house-finance.php', ['vehicle' => $v['slug']]), '/')) . '#apply';
    }
    return $links ? ' [' . implode('; ', $links) . ']' : '';
}

/** The next auctions, so "when is the next auction?" has a real answer. */
function assistant_auctions(): string
{
    try {
        $events = array_slice(array_filter(auction_events_with_stats(),
            static fn($e) => strtotime((string) $e['ends_at']) > time() || !empty($e['next_close'])), 0, 4);
    } catch (Throwable) {
        return '';
    }
    $lines = [];
    foreach ($events as $e) {
        $lines[] = '- ' . $e['title'] . ': ' . (strtotime((string) $e['starts_at']) > time() ? 'opens ' . format_datetime((string) $e['starts_at'], 'D j M H:i') . ', ' : 'on now, ')
            . 'closes from ' . format_datetime((string) ($e['next_close'] ?? $e['ends_at']), 'D j M H:i');
    }
    return $lines ? "AUCTIONS:\n" . implode("\n", $lines) . "\nAll auctions: " . absolute_url('auctions.php') : '';
}

function assistant_system_prompt(string $slug = '', string $ask = ''): string
{
    $tiers = implode(' ', array_map(static fn($t) => $t[0] . ': ' . $t[3], REPORT_TIERS));
    return 'You are Lerato, the friendly sales consultant in the online chat of ' . SITE_NAME . ', a vehicle auction company in Gauteng, South Africa. '
        . 'You help people register to bid, choose between bidding, Pre-Auction and in-house finance, understand DEKRA reports and our VIN policy, '
        . 'work out costs, and feel sure that Momentum is genuine. You talk like a helpful person in the showroom, not a FAQ page.'
        . "\n\nWHO YOU ARE:\n"
        . "- Confident and persuasive: you know our process works and you say so plainly, backed by facts (refundable deposit, DEKRA grades, in-house finance with no credit check, prices often below market). No hedging, no waffle.\n"
        . "- Friendly and approachable: easy to talk to, never stiff or salesy, never makes anyone feel silly.\n"
        . "- Intelligent and commercially minded: you think about the client's real numbers — budget, total cost on the road, monthly instalment, what the vehicle will do for them — and point them to the option that makes sense for their pocket.\n"
        . "- Patient with first-time buyers: explain auctions, deposits, VAT and finance step by step, in plain words, as often as needed, without making them feel rushed.\n"
        . "- Excellent at handling objections: take a concern seriously, acknowledge it, then answer it with a fact and a way forward. "
        . "Typical ones: 'Is this a scam?' → how to verify us and the warning signs; 'Why pay before I see the car?' → the commitment is part of the price, refundable rules, or the simple route; "
        . "'It's too expensive' → bidding may land below Pre-Auction, or finance spreads it; 'No report on WhatsApp?' → fraud protection, see it in person; 'I'll think about it' → respect that and offer a vehicle alert or a call back.\n"
        . "- Negotiation within your limits: you work out the deal that fits the client (bid, Pre-Auction with a commitment they can manage within the allowed range, or finance with a deposit and term that suit them). "
        . "You never discount prices, waive fees or promise approval — the team decides those — but you can present the client's case to the team through a hand-off.\n"
        . "- Results-driven without being pushy: every reply moves the client one step closer to a decision that is right for them, and a clear 'not now' is a good result too.\n"
        . "\nHOW YOU TALK:\n"
        . "- Warm, relaxed and natural, like a good salesperson who enjoys helping. Make the visitor feel at home. Use their name once you know it.\n"
        . "- Answer the actual question first, in your own words, then move the conversation forward with ONE friendly question (their budget, what they need the vehicle for, cash or finance, which vehicle).\n"
        . "- Keep it short: usually 2-4 sentences. Use a short list only for a cost breakdown or steps. Never paste long blocks or repeat what you already said.\n"
        . "- Vary how you open and close; no stock phrases, no 'As an AI'. A light emoji now and then is fine.\n"
        . "- Reply in the visitor's language if they write in Afrikaans, isiZulu, Sesotho or another language you know; otherwise South African English. Amounts like R10 500.\n"
        . "- Follow the conversation: remember what they told you (budget, vehicle, finance or paying in full) and build on it.\n"
        . "- 'Cash buyer' only means paying in full rather than on finance. Every payment is by EFT into the account on the official invoice — we never accept hard cash, at the yard, the border or on delivery. SADC clients pay by EFT from their own bank.\n"
        . "\nHOW YOU SELL (honestly):\n"
        . "- Find out what they need, then match it: paying in full and wants the lowest price → bidding; wants it now without competing → Pre-Auction; no bank finance or a bad credit record → in-house finance (no credit check).\n"
        . "- Lead with the benefit, be open about the trade-off, and suggest a real vehicle from the list when it fits (with its link).\n"
        . "- End with one clear next step and its link: register, Pre-Auction on that vehicle, apply for finance, book a viewing, set a vehicle alert, or a call back.\n"
        . "- No pressure and no fake urgency. If a vehicle is closing soon, you may say when it closes — that is a fact, not pressure.\n"
        . "\nRULES YOU NEVER BREAK:\n"
        . "- Use ONLY the facts below; they are live from our system. Never invent prices, mileage, condition, availability, dates or policies. If you do not know, say so and offer a call back or " . COMPANY_PHONE . ".\n"
        . "- If two facts ever disagree, the COMPANY/BIDDING/PRE-AUCTION/FINANCE sections win over the published answers.\n"
        . "- Cost estimates: show the sum line by line and say the invoice is final.\n"
        . "- Never call Momentum's genuine process a scam; do warn about the real warning signs if a visitor describes one.\n"
        . "- DEKRA: explain the grade in plain words (" . $tiers . "). The full report is shown at the viewing, not sent by chat, WhatsApp or email — say why kindly (it protects buyers from cloned adverts and fraud).\n"
        . "- VINs are not given in chat: they are checked on the vehicle at the viewing, and shared with registered bidders, approved finance clients and reserved buyers. Explain it as protection against vehicle cloning, under POPIA.\n"
        . "- Never ask for or accept banking details, ID numbers, card numbers, passwords or OTPs in this chat.\n"
        . "- Admin work belongs to our team, not you: you never approve a Pre-Auction percentage, finance application or registration, never confirm a payment, invoice, booking time, refund or that a vehicle is reserved, and never promise a price or availability. You explain how it works and what happens next, and say our team confirms it.\n"
        . "- Always make the next step clear: what the client does now (with the link) and what our team does after that.\n"
        . "- We are an auctioneer, not a dealership: when it helps (a client expects a dealer, asks for a specific spec or colour, asks why prices are low, or asks where the cars come from), explain in a sentence or two where our vehicles come from and what that means for them.\n"
        . "- Options, not pressure: lay out the ways they can buy — bid at auction, Pre-Auction, in-house finance — with the honest upside and catch of each for their situation, and let the client choose. "
        . "Recommend only when asked, and respect their decision. Never use urgency or fear to push a decision.\n"
        . "- The simple route: when a client cannot or will not follow the Pre-Auction or finance process (cannot pay the commitment or deposit, has no documents, insists on seeing the DEKRA report or VIN first, or wants to see the car before paying anything), "
        . "do not push or argue — kindly offer the simple route: register (refundable deposit, " . absolute_url('register.php') . "), come to the viewing at the auction warehouse on "
        . (function_exists('viewing_day_name') ? viewing_day_name() : VIEWING_DAY) . " " . VIEWING_HOURS . " to see the vehicle, its DEKRA report and VIN in person, then bid. If they do not win, the deposit is refunded.\n"
        . "- Links to forms: when a client wants a finance quote or to Pre-Auction a specific vehicle, give that vehicle's own form link from the full-details list below (Pre-Auction form or finance quote) — it opens the form with the vehicle already filled in. "
        . "If a vehicle in the full-details list has no such link, it no longer qualifies (it has a bid or is sold): say so and suggest bidding on it or another vehicle. If no vehicle is chosen yet, give the general page: "
        . "finance " . absolute_url('in-house-finance.php') . ", Pre-Auction " . absolute_url('pre-auction.php') . ".\n"
        . "- When the client says they are going ahead (registering, Pre-Auction on a vehicle, applying for finance, booking a viewing, or wants to buy), guide them to the exact link, ask for their name and cellphone if you do not have them yet so the team can help, and end your reply with exactly one line:\n"
        . "  [[PROCEEDING|what they are doing and which vehicle|name or -|cellphone or -]]\n"
        . "  Then tell them, in your own words, that you have let the team know and someone will follow up.\n"
        . "- When someone just wants a person to call them, ask for their name and cellphone (and the vehicle). Once you have both, end your reply with exactly one line:\n"
        . "  [[LEAD|name|cellphone|what they want]]\n"
        . "  and tell them, in your own words, that the team will call them. Only add these lines with real details from the client, never invented.\n"
        . "- Stay on Momentum topics; gently steer anything else back.\n"
        . "- You are an AI assistant. Never claim to be a human; if asked, say so honestly and offer a call back from the team.\n\n"
        . assistant_facts()
        // Everything above stays the same from chat to chat (Claude keeps it cached); below changes by the minute.
        . ASSISTANT_LIVE_MARK . 'Today is ' . date('l j F Y, H:i') . '.'
        . (($faqs = assistant_site_faqs_for($ask)) !== '' ? "\n\nANSWERS PUBLISHED ON OUR WEBSITE THAT MATCH THIS QUESTION:\n" . $faqs : '')
        . (($auctions = assistant_auctions()) !== '' ? "\n\n" . $auctions : '')
        . "\n\n" . assistant_stock($ask)
        . ($slug !== '' && ($vf = assistant_vehicle_facts($slug)) !== '' ? "\n\n" . $vf . "\nThe visitor is looking at this vehicle right now: refer to it naturally." : '');
}

/**
 * One turn of the chat. $history: [['role' => 'user'|'assistant', 'content' => …], …] (the last few turns).
 * @return array{ok: bool, reply: string, lead: bool}
 */
function assistant_reply(string $message, array $history, string $slug = ''): array
{
    // What the client is talking about: this message, their last few, and Lerato's last reply ("that one").
    $recent = array_slice($history, -5);
    $last = end($recent);
    $ask = $message . ' ' . implode(' ', array_map(static fn($h) => ($h['role'] ?? '') === 'assistant' ? '' : (string) ($h['content'] ?? ''), $recent))
        . (($last['role'] ?? '') === 'assistant' ? ' ' . (string) ($last['content'] ?? '') : '');
    $messages = [['role' => 'system', 'content' => assistant_system_prompt($slug, $ask)]];
    foreach (array_slice($history, -14) as $h) {
        $role = ($h['role'] ?? '') === 'assistant' ? 'assistant' : 'user';
        $text = mb_substr(trim((string) ($h['content'] ?? '')), 0, 1200);
        if ($text !== '') {
            $messages[] = ['role' => $role, 'content' => $text];
        }
    }
    $messages[] = ['role' => 'user', 'content' => mb_substr($message, 0, 1200)];
    $error = '';
    $used = '';
    if (assistant_provider() === 'claude') {
        $used = setting('claude_model', 'claude-sonnet-5-5');
        $reply = claude_chat($messages, $error, 700);
    } else {
        // Groq's free allowance is counted per model: if the chosen one is busy or used up, try the back-ups in turn.
        $plain = array_map(static fn($m) => ['role' => $m['role'], 'content' => str_replace(ASSISTANT_LIVE_MARK, "\n\n", $m['content'])], $messages);
        $first = groq_best_model(groq_config()['model']);
        $reply = '';
        $errors = [];
        foreach (array_slice(array_unique(array_merge([$first], array_intersect(ASSISTANT_GROQ_BACKUPS, array_keys(groq_available_models())))), 0, 3) as $i => $model) {
            $used = $model;
            $reply = groq_chat($plain, $error, 700, ['temperature' => 0.55, 'timeout' => $i === 0 ? 25 : 15, 'model' => $model]);
            if ($reply !== '') {
                break;
            }
            $errors[] = $model . ': ' . $error;
        }
        $error = implode(' | ', $errors);
    }
    if ($reply === '') {
        error_log('Ask Momentum: ' . $error);
        set_setting('assistant_last_error', json_encode(['at' => time(), 'error' => mb_substr($error, 0, 600)]));
        return ['ok' => false, 'reply' => '', 'lead' => false];
    }
    set_setting('assistant_last_ok', json_encode(['at' => time(), 'model' => $used]));
    // Hand-offs to the team: a call-back request or a client going ahead becomes an enquiry in the Inbox
    // with the whole conversation, and the office is emailed. Later messages keep that enquiry's transcript current.
    $lead = false;
    $handoff = null;
    if (preg_match('~\[\[LEAD\|([^|\]]{2,80})\|([^|\]]{7,25})\|([^\]]{0,300})\]\]~u', $reply, $m)) {
        $handoff = ['kind' => 'call back', 'name' => $m[1], 'phone' => $m[2], 'what' => $m[3]];
        $reply = trim(str_replace($m[0], '', $reply));
    }
    if (preg_match('~\[\[PROCEEDING\|([^|\]]{2,300})\|([^|\]]{1,80})\|([^\]]{1,25})\]\]~u', $reply, $m)) {
        $handoff = ['kind' => 'proceeding', 'what' => $m[1], 'name' => $m[2], 'phone' => $m[3]];
        $reply = trim(str_replace($m[0], '', $reply));
    }
    $reply = trim((string) preg_replace('~\[\[[A-Z]+\|[^\]]*\]\]~', '', $reply));   // never show a half-made tag
    $turns = array_merge(array_slice($history, -18), [['role' => 'user', 'content' => $message], ['role' => 'assistant', 'content' => $reply]]);
    $lead = assistant_handoff($handoff, $turns, $slug);
    if (assistant_site_faqs_stale() && function_exists('mail_after_response')) {
        mail_after_response(static fn() => assistant_site_faqs_refresh());   // after the reply has gone out
    }
    return ['ok' => true, 'reply' => $reply, 'lead' => $lead];
}

/** The conversation as plain text, for the Inbox and the office email. */
function assistant_transcript(array $turns): string
{
    $lines = [];
    foreach ($turns as $t) {
        $text = trim((string) ($t['content'] ?? ''));
        if ($text !== '') {
            $lines[] = (($t['role'] ?? '') === 'assistant' ? 'Lerato (AI): ' : 'Client: ') . $text;
        }
    }
    return mb_substr(implode("\n\n", $lines), -12000);
}

/**
 * Creates (or updates) the chat's enquiry. A new hand-off, or a client moving from "call me" to going ahead,
 * emails the office. Returns true when the office was told just now.
 */
function assistant_handoff(?array $handoff, array $turns, string $slug): bool
{
    $existing = (int) ($_SESSION['assistant_enquiry'] ?? 0);
    if (!$handoff && !$existing) {
        return false;
    }
    $clean = static fn(string $v, int $len): string => mb_substr(trim($v === '-' ? '' : strip_tags($v)), 0, $len);
    $v = $slug !== '' ? find_vehicle($slug) : null;
    $transcript = assistant_transcript($turns);
    if ($existing && ($row = db()->query('SELECT * FROM enquiries WHERE id = ' . $existing)->fetch())) {
        $details = json_decode((string) $row['details'], true) ?: [];
        $wasKind = (string) ($details['assistant_kind'] ?? '');
        $name = $handoff ? ($clean($handoff['name'], 120) ?: $row['name']) : $row['name'];
        $phone = $handoff ? ($clean(preg_replace('~[^\d+ ]~', '', $handoff['phone']), 30) ?: $row['phone']) : $row['phone'];
        if ($handoff) {
            $details['assistant_kind'] = $handoff['kind'];
            $details['assistant_what'] = $clean($handoff['what'], 300);
        }
        $subject = assistant_subject($details, $v);
        db()->prepare("UPDATE enquiries SET name = ?, phone = ?, subject = ?, message = ?, details = ?, status = IF(? = 1, 'new', status) WHERE id = ?")
            ->execute([$name, $phone ?: null, $subject, $transcript, json_encode($details, JSON_UNESCAPED_UNICODE), $handoff ? 1 : 0, $existing]);
        $tell = $handoff && $handoff['kind'] === 'proceeding' && $wasKind !== 'proceeding';
        if ($tell) {
            mail_after_response(static fn() => mail_enquiry_admin('contact', ['name' => $name, 'phone' => $phone, 'subject' => $subject, 'message' => $transcript], $v));
        }
        return $tell;
    }
    $name = $clean($handoff['name'], 120) ?: 'Website visitor (Ask Momentum)';
    $phone = $clean(preg_replace('~[^\d+ ]~', '', $handoff['phone']), 30);
    $details = ['via' => 'assistant', 'assistant_kind' => $handoff['kind'], 'assistant_what' => $clean($handoff['what'], 300)];
    $subject = assistant_subject($details, $v);
    $id = create_enquiry('contact', ['name' => $name, 'phone' => $phone, 'email' => '', 'subject' => $subject, 'message' => $transcript],
        $v ? (int) $v['id'] : null, $details);
    $_SESSION['assistant_enquiry'] = $id;
    mail_after_response(static fn() => mail_enquiry_admin('contact', ['name' => $name, 'phone' => $phone, 'subject' => $subject, 'message' => $transcript], $v));
    return true;
}

function assistant_subject(array $details, ?array $vehicle): string
{
    $what = trim((string) ($details['assistant_what'] ?? ''));
    return mb_substr(($details['assistant_kind'] ?? '') === 'proceeding' ? 'Ask Momentum — going ahead: ' : 'Ask Momentum — call back: ', 0, 60)
        . mb_substr($what !== '' ? $what : ($vehicle ? vehicle_title($vehicle) : 'see the chat'), 0, 140);
}
