<?php
/**
 * Buying guides written by AI (Groq), for search traffic: /guides and /guides/<slug>.
 *
 * SEO plan: each guide is written to rank for one search South African buyers actually make
 * (ARTICLE_TOPICS, plus a guide for every make and model with several lots in stock), with
 * its own search title and description, Article + FAQ structured data, a place in the sitemap,
 * links to the auctions, finance and registration pages, and — the reason it exists — the
 * matching lots on auction listed underneath, so a reader can bid there and then.
 *
 * Accuracy: the AI gets Momentum's real terms (ARTICLE_FACTS) and is told not to invent numbers,
 * prices, laws or claims. Admin → Guides (AI) can hold guides as drafts for reading first.
 * Header photos come from Unsplash (includes/unsplash.php), credited and tracked.
 */
declare(strict_types=1);

require_once __DIR__ . '/unsplash.php';
require_once __DIR__ . '/huggingface.php';

/**
 * Planned topics: key => [search to rank for, working title, lots to list under it, photo search].
 * A topic is written once; the order is the order they go out in.
 */
const ARTICLE_TOPICS = [
    // Auction company, not a dealership — written next. The fifth item is the angle the guide must take.
    'auction-vs-dealership' => ['vehicle auction vs dealership', 'Auction or dealership: where should you buy your next vehicle?', [], 'car auction yard',
        'A fair, side-by-side comparison. Be honest about what a dealership offers (you can order a model or colour, choose from repeat stock, often a warranty and trade-in) '
        . 'and what an auction offers (forced-sale prices that are often below market, a wide mix of vehicles, transparent bidding, Pre-Auction and in-house finance on lots with no bids). '
        . 'Include a comparison as a list of points per topic: price, choice and availability, condition and inspection, warranty, speed, finance. '
        . 'Explain that Momentum is an auction company, not a dealership, and who each route suits. Do not claim auction is always cheaper.'],
    'auction-benefits' => ['benefits of buying a car at auction', 'Why buy at auction? The real benefits and the trade-offs', [], 'auction gavel cars',
        'The genuine benefits of buying at a vehicle auction, each with its trade-off stated plainly (e.g. lower prices but you compete with other bidders; '
        . 'sold as is, so inspect first). End with how to get the most out of it: register, inspect on viewing day, set a maximum, use vehicle alerts.'],
    'what-you-see' => ['liquidated and repossessed vehicles for sale', 'What you see is what you get: buying liquidated and repossessed vehicles', [], 'used vehicles yard',
        'Explain where auction vehicles come from (liquidation, repossession, insolvency), why every vehicle is one of a kind, why stock is unpredictable, '
        . 'why there are no custom orders, and what voetstoots means for the buyer. Practical: how to follow auctions and act when the right vehicle appears.'],
    // Our services, one article each — written first, and shared on social media.
    'service-in-house-finance' => ['in-house vehicle finance', 'In-house finance at Momentum: how it works and who it suits', [], 'car keys handshake'],
    'service-free-delivery' => ['free vehicle delivery South Africa', 'Free delivery anywhere in South Africa when you buy on auction', [], 'car transporter truck'],
    'service-viewing-day' => ['vehicle auction viewing day Randfontein', 'Viewing day: registered bidders see the lots every Wednesday before they bid', [], 'test drive car'],
    'service-farm' => ['tractors and farm equipment for sale', 'Buying tractors and farm equipment on auction', ['category' => 'farm'], 'tractor farm field'],
    'service-heavy' => ['heavy equipment for sale South Africa', 'Excavators, loaders and dozers on auction: buying heavy equipment', ['category' => 'plant'], 'excavator construction'],
    'service-dealers' => ['vehicle stock for dealerships', 'Dealers: where Momentum stock and dealership stock meet', [], 'car dealership lot'],
    'how-auctions-work' => ['vehicle auctions South Africa', 'How online vehicle auctions work in South Africa: a first-timer\'s guide', [], 'car auction'],
    'used-truck-checklist' => ['used trucks for sale South Africa', 'Buying a used truck on auction: the checklist', ['category' => 'truck'], 'truck fleet'],
    'repossessed' => ['repossessed vehicles for sale', 'Buying a repossessed or bank vehicle on auction: what to know', [], 'used cars parking lot'],
    'dekra' => ['DEKRA vehicle inspection report', 'What a DEKRA report tells you before you bid', [], 'mechanic inspecting car'],
    'bakkie-guide' => ['used bakkies for sale', 'Buying a used bakkie on auction', ['category' => 'bakkie'], 'pickup truck'],
    'finance' => ['finance a vehicle bought on auction', 'Can you finance a vehicle bought on auction?', [], 'car keys'],
    'export-sadc' => ['buy a vehicle in South Africa and export it', 'Buying on auction from Namibia, Botswana, Zimbabwe, Zambia or Mozambique', [], 'truck on african highway'],
    'trailer-guide' => ['side tipper trailers for sale', 'Side tippers, flat decks and other trailers on auction: a buyer\'s guide', ['category' => 'trailer'], 'truck trailer'],
    'pre-auction' => ['buy a vehicle before auction', 'Pre-Auction or live bidding: which suits you?', [], 'auction gavel'],
    'plant-guide' => ['TLB and plant equipment for sale', 'Buying a TLB or plant equipment on auction', ['category' => 'plant'], 'backhoe loader construction'],
    'bidding-tips' => ['how to bid at a vehicle auction', 'Ten bidding tips from the auction floor', [], 'auction bidding'],
    'registration' => ['register to bid online auction', 'Registering to bid: the deposit, the bidder number and the rules', [], 'laptop online'],
    'fleet' => ['commercial vehicle auctions', 'Replacing fleet vehicles through auctions', ['category' => 'truck'], 'delivery trucks'],
    'first-car' => ['cheap used cars for sale', 'Buying your first car on auction on a budget', ['category' => 'car'], 'used car'],
];

/** Momentum's real terms: the only facts about the business a guide may state. */
const ARTICLE_FACTS = <<<'TXT'
- Momentum Auctions runs timed online auctions for cars, bakkies, trucks, trailers and plant from its auction warehouse in Randfontein (1 Leyland Road, Aureus, Randfontein). Head office: 53 Sterling Road, Samrand Business Park, Centurion. Founded in 2010 as Momentum Auctions (Pty) Ltd. Vehicles come from financial institutions: liquidated, insolvent and repossessed estates.
- Anyone can browse and register free. A refundable registration deposit (R10 500, or R20 000 for trucks, trailers and plant) activates a bidder number; without it a bid cannot take the vehicle home.
- Lots close one after another; a bid in the last two minutes extends that lot by two minutes (anti-sniping).
- A lot with no bids yet can be bought outright before the auction at its opening bid (Pre-Auction). The option ends at the first bid.
- Viewing at the auction warehouse every Wednesday, for registered bidders only (bring your bidder number). Pre-Auction and in-house finance buyers test drive at the head office in Centurion once they have their six-digit Buyer's Code, not at the auction warehouse.
- Finance is in-house only: no banks, no credit checks, no ITC. The decision rests on the vehicle and the deposit.
- Free delivery anywhere in South Africa. Delivery to other SADC countries (Namibia, Botswana, Zimbabwe, Zambia, Mozambique, Malawi and others) at a quoted cost; buyers outside South Africa register with a passport.
- In-house finance, like Pre-Auction, applies only to lots that have not received a bid yet; the finance team handles the application.
- Momentum supplies vehicles to dealerships, and lists stock from dealers it works with; every lot is checked before it goes on the website.
- Momentum is an auction company, not a dealership: it keeps no retail showroom and does not order vehicles to spec. Every vehicle comes through a liquidation, repossession or insolvency and is auctioned exactly as received. Each vehicle is one of a kind — once sold it is gone, and a second unit cannot be sourced. Stock is unpredictable; there are no custom orders. Vehicles are sold as is (voetstoots) and may have wear, missing parts or unknown history, so buyers should inspect before bidding. Because these are forced sales, prices are often below market, but buyers compete with other bidders.
- Stock is listed in three groups: Cars & Bakkies, Trucks & Trailers, and Farm & Heavy Equipment (tractors and farm machinery; excavators, loaders, dozers and TLBs).
- Phone 010 516 0683, WhatsApp, email info@momentumauctions.co.za.
TXT;

// ── Reading ───────────────────────────────────────────────────

function article_url(array|string $article): string
{
    return url('guides/' . (is_array($article) ? $article['slug'] : $article));
}

/** @return list<array<string, mixed>> */
function articles_latest(int $limit = 12, int $offset = 0): array
{
    if (!has_tables('blog_posts')) {
        return [];
    }
    $stmt = db()->prepare("SELECT * FROM blog_posts WHERE status = 'published' ORDER BY published_at DESC, id DESC LIMIT ? OFFSET ?");
    $stmt->bindValue(1, $limit, PDO::PARAM_INT);
    $stmt->bindValue(2, $offset, PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll();
}

function articles_count(): int
{
    return has_tables('blog_posts') ? (int) db()->query("SELECT COUNT(*) FROM blog_posts WHERE status = 'published'")->fetchColumn() : 0;
}

function article_find(string $slug, bool $includeDrafts = false): ?array
{
    if (!has_tables('blog_posts')) {
        return null;
    }
    $stmt = db()->prepare('SELECT * FROM blog_posts WHERE slug = ?' . ($includeDrafts ? '' : " AND status = 'published'"));
    $stmt->execute([$slug]);
    return $stmt->fetch() ?: null;
}

/**
 * The lots listed under a guide: the ones it is about (category / make / model), soonest to
 * close first, topped up with whatever closes soonest so the list is never empty.
 *
 * @return list<array<string, mixed>>
 */
function article_lots(array $article, int $limit = 6): array
{
    $filter = json_decode((string) ($article['lot_filter'] ?? ''), true) ?: [];
    $where = ["v.status = 'active'", 'v.auction_ends_at > NOW()'];
    $params = [];
    foreach (['category', 'make', 'model'] as $field) {
        if (!empty($filter[$field])) {
            $where[] = "v.{$field} = ?";
            $params[] = $filter[$field];
        }
    }
    $lots = $params ? fetch_vehicles(implode(' AND ', $where), $params, 'v.auction_ends_at ASC', $limit) : [];
    if (count($lots) < $limit) {
        $have = array_map(static fn($lot) => (int) $lot['id'], $lots) ?: [0];
        $more = fetch_vehicles("v.status = 'active' AND v.auction_ends_at > NOW() AND v.id NOT IN (" . implode(',', $have) . ')'
            . ' AND EXISTS (SELECT 1 FROM vehicle_images vi WHERE vi.vehicle_id = v.id)', [], 'v.auction_ends_at ASC', $limit - count($lots));
        $lots = array_merge($lots, $more);
    }
    return $lots;
}

// ── Topics ────────────────────────────────────────────────────

/**
 * Every topic, planned ones first, then a guide per make and model with three or more open
 * lots (people search for the model they want, and those lots are right there to bid on).
 *
 * @return array<string, array{0: string, 1: string, 2: array<string, string>, 3: string}>
 */
function article_topics(): array
{
    $topics = ARTICLE_TOPICS;
    // Every week a new "on auction this week" guide: fresh, sales-led content once the planned topics are written.
    $topics['week-' . date('o-W')] = ['vehicles on auction this week South Africa', 'On auction at Momentum this week: ' . date('j F Y', strtotime('monday this week')), [], 'vehicle auction yard',
        'Sell this week\'s auction: the kinds of vehicles on the floor now (use the lots listed), who they suit, how to inspect them on viewing day, '
        . 'how Pre-Auction and in-house finance work on lots with no bids, and how to register in time to bid before they close.'];
    if (has_tables('vehicles')) {
        $rows = db()->query("SELECT category, make, model, COUNT(*) n FROM vehicles
            WHERE status = 'active' AND auction_ends_at > NOW() AND make <> '' AND model <> ''
            GROUP BY category, make, model HAVING n >= 3 ORDER BY n DESC LIMIT 25")->fetchAll();
        foreach ($rows as $row) {
            $name = ucwords(mb_strtolower($row['make'] . ' ' . $row['model']));
            $topics['model-' . slugify($row['make'] . '-' . $row['model'])] = [
                'used ' . mb_strtolower($row['make'] . ' ' . $row['model']) . ' for sale',
                'Buying a used ' . $name . ' on auction',
                ['category' => $row['category'], 'make' => $row['make'], 'model' => $row['model']],
                mb_strtolower($row['make'] . ' ' . ($row['category'] === 'car' ? 'car' : $row['category'])),
            ];
        }
    }
    return $topics;
}

/** The next topic nobody has written yet, alternating planned and make/model guides. */
function article_next_topic(): ?string
{
    $done = has_tables('blog_posts')
        ? db()->query('SELECT topic_key FROM blog_posts WHERE topic_key IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN) : [];
    $planned = $models = [];
    foreach (article_topics() as $key => $topic) {
        if (in_array($key, $done, true)) {
            continue;
        }
        if (str_starts_with($key, 'model-')) {
            $models[] = $key;
        } else {
            $planned[] = $key;
        }
    }
    $written = count($done);
    $first = $written % 2 === 0 ? $planned : $models;
    $second = $written % 2 === 0 ? $models : $planned;
    return $first[0] ?? $second[0] ?? null;
}

// ── Writing ───────────────────────────────────────────────────

/** Only plain structure survives: headings, paragraphs, lists, bold, italics, quotes. */
function article_clean_html(string $html): string
{
    $html = preg_replace('~<(script|style)\b.*?</>~is', '', $html) ?? $html;
    $html = preg_replace('~<h1\b[^>]*>(.*?)</h1>~is', '<h2>$1</h2>', $html) ?? $html;
    $html = strip_tags($html, '<h2><h3><p><ul><ol><li><strong><em><blockquote><br>');
    $html = preg_replace('~<(h2|h3|p|ul|ol|li|strong|em|blockquote|br)\b[^>]*>~i', '<$1>', $html) ?? $html;
    return trim($html);
}

function article_unique_slug(string $title): string
{
    $base = mb_substr(slugify($title), 0, 120) ?: 'guide';
    $slug = $base;
    for ($i = 2; article_find($slug, true); $i++) {
        $slug = $base . '-' . $i;
    }
    return $slug;
}

/**
 * Writes a guide on a topic (a key from article_topics(), or free text from the admin) and
 * saves it as a draft or published. Returns the new id, or 0 with $error set.
 */
function article_write(string $topic, string $status = 'draft', string &$error = ''): int
{
    if (!groq_ready()) {
        $error = 'Groq is not set up (Admin → Social media → Caption writer).';
        return 0;
    }
    $topics = article_topics();
    if (isset($topics[$topic])) {
        [$keyword, $working, $filter, $imageQuery] = $topics[$topic];
        $angle = (string) ($topics[$topic][4] ?? '');
        $topicKey = $topic;
    } else {
        $keyword = mb_substr(trim($topic), 0, 120);
        $working = $keyword;
        $filter = [];
        $imageQuery = $keyword;
        $topicKey = null;
        $angle = '';
    }
    if ($keyword === '') {
        $error = 'No topic given.';
        return 0;
    }

    $lots = article_lots(['lot_filter' => json_encode($filter)], 4);
    $lotLines = implode("\n", array_map(static fn($lot) => '- ' . vehicle_title($lot) . ', opening bid '
        . format_rand((float) ($lot['current_bid'] ?? $lot['starting_bid'])) . ', closes ' . format_datetime($lot['auction_ends_at'], 'j M'), $lots));

    $raw = groq_chat([
        ['role' => 'system', 'content' => 'You are the marketing copywriter for ' . SITE_NAME . ', a South African vehicle auction company (not a dealership). '
            . 'Every guide is marketing: it ranks on Google, then sells. Lead with what the reader gains, show why buying through Momentum suits them, '
            . 'and move them to act — register free for a bidder number, Pre-Auction on lots with no bids, apply for in-house finance, or set a vehicle alert. '
            . 'Persuasive but honest: real benefits with their trade-offs, no pressure tactics, no fake urgency or scarcity, no invented claims or prices. '
            . 'Practical, useful buying advice is what earns the sale. South African English '
            . '(bakkie, R for rand, km). Clear, warm, expert; short paragraphs; no fluff, no clichés, no exclamation marks in headings. '
            . 'ACCURACY RULES: state facts about Momentum only from the facts list; do not invent statistics, prices, percentages, laws, '
            . 'fees, dates or quotes; general buying advice is fine. No links or URLs in the text. '
            . 'Reply with JSON only.'],
        ['role' => 'user', 'content' => "Write a guide aimed at people searching Google for: \"{$keyword}\".\nWorking title: {$working}\n\n"
            . ($angle !== '' ? "The angle this guide must take: {$angle}\n\n" : '')
            . "Momentum facts you may use:\n" . ARTICLE_FACTS . "\n\n"
            . ($lotLines !== '' ? "Lots on auction right now that fit (you may mention them by name only):\n{$lotLines}\n\n" : '')
            . "Return a JSON object with exactly these keys:\n"
            . "\"title\": the H1, natural and specific, containing the search phrase or a close variant (max 70 characters);\n"
            . "\"meta_title\": the title for Google, max 58 characters, search phrase first;\n"
            . "\"meta_description\": max 150 characters, a reason to click;\n"
            . "\"excerpt\": two sentences for the guide listing;\n"
            . "\"image_query\": 2-4 words to find a fitting stock photo (no brand names);\n"
            . "\"body_html\": 900-1300 words of HTML using only <h2>, <h3>, <p>, <ul>, <ol>, <li>, <strong>; open with a short paragraph "
            . "that answers the search straight away and names the benefit; 5-7 <h2> sections; a practical checklist as a list; "
            . "after the second section, one short <p><strong> line inviting the reader to register free and start bidding; "
            . "finish with an <h2> section that sells Momentum as the place to buy (registration, Pre-Auction, in-house finance, free delivery in South Africa, "
            . "vehicle alerts) and ends with a clear next step; do not add a FAQ section here;\n"
            . "\"faq\": 4 objects {\"q\": a question people search, \"a\": a 1-3 sentence answer}.\n"],
    ], $error, 4000, ['json' => true, 'timeout' => 90, 'temperature' => 0.7]);
    if ($raw === '') {
        $error = 'Groq did not write it: ' . $error;
        return 0;
    }
    $data = json_decode($raw, true);
    $body = article_clean_html((string) ($data['body_html'] ?? ''));
    if (!is_array($data) || empty($data['title']) || mb_strlen(strip_tags($body)) < 2500) {
        $error = 'The guide Groq wrote was incomplete; try again.';
        return 0;
    }
    $faq = [];
    foreach ((array) ($data['faq'] ?? []) as $item) {
        if (!empty($item['q']) && !empty($item['a'])) {
            $faq[] = ['q' => mb_substr(strip_tags((string) $item['q']), 0, 200), 'a' => mb_substr(strip_tags((string) $item['a']), 0, 600)];
        }
    }

    // Header photo from Unsplash: the AI's search first, then the topic's own, never one used before.
    $usedPhotos = db()->query('SELECT image_source_id FROM blog_posts WHERE image_source_id IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN);
    $photoError = '';
    $photo = unsplash_pick(mb_substr(strip_tags((string) ($data['image_query'] ?? '')), 0, 60) ?: $imageQuery, $usedPhotos, $photoError)
        ?? unsplash_pick($imageQuery, $usedPhotos, $photoError);
    if ($photo) {
        unsplash_track($photo['download_location']);
    }

    $title = mb_substr(strip_tags((string) $data['title']), 0, 190);
    db()->prepare('INSERT INTO blog_posts (slug, title, meta_title, meta_description, focus_keyword, topic_key, excerpt, body_html,
            faq_json, lot_filter, image_url, image_alt, image_credit, image_credit_url, image_source_id, status, written_by, published_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([
        article_unique_slug($title),
        $title,
        mb_substr(strip_tags((string) ($data['meta_title'] ?? $title)), 0, 70),
        mb_substr(strip_tags((string) ($data['meta_description'] ?? '')), 0, 170),
        $keyword,
        $topicKey,
        mb_substr(strip_tags((string) ($data['excerpt'] ?? '')), 0, 500),
        $body,
        json_encode($faq, JSON_UNESCAPED_UNICODE),
        json_encode($filter, JSON_UNESCAPED_UNICODE),
        $photo['url'] ?? null,
        $photo['alt'] ?? null,
        $photo['name'] ?? null,
        $photo['profile'] ?? null,
        $photo['id'] ?? null,
        $status === 'published' ? 'published' : 'draft',
        'Groq · ' . groq_config()['model'],
        $status === 'published' ? date('Y-m-d H:i:s') : null,
    ]);
    if (!$photo) {
        $error = 'Written, but without a photo: ' . $photoError;
    }
    return (int) db()->lastInsertId();
}

/**
 * The automatic guides: called from the every-15-minutes cron (scripts/social_autopost.php --schedule).
 * Writes the next topic in the morning — every day by default, for the two article posts a day
 * (settings: articles_auto = publish, draft or off; articles_per_week = 1-7 picks the days), once per day.
 */
function articles_maybe_auto(?int $now = null): ?string
{
    $now ??= time();
    $mode = setting('articles_auto', 'publish');
    if ($mode === 'off' || !groq_ready() || !has_tables('blog_posts')) {
        return null;
    }
    $days = [1 => [2], 2 => [2, 5], 3 => [1, 3, 5], 4 => [1, 2, 4, 5], 5 => [1, 2, 3, 4, 5], 6 => [1, 2, 3, 4, 5, 6], 7 => [1, 2, 3, 4, 5, 6, 7]];
    $perWeek = max(1, min(7, (int) setting('articles_per_week', '7')));
    $hour = (int) date('G', $now);
    if (!in_array((int) date('N', $now), $days[$perWeek], true) || $hour < 9 || $hour > 11
        || setting('articles_last_day') === date('Y-m-d', $now)) {
        return null;
    }
    set_setting('articles_last_day', date('Y-m-d', $now));   // claimed first: one attempt a day
    $topic = article_next_topic();
    if ($topic === null) {
        return 'Every planned topic has a guide.';
    }
    $error = '';
    $id = article_write($topic, $mode === 'draft' ? 'draft' : 'published', $error);
    return $id ? 'Wrote guide #' . $id . ' (' . $topic . ')' . ($error !== '' ? ' — ' . $error : '') : 'Guide failed: ' . $error;
}

// ── Newsletters ───────────────────────────────────────────────

/** What is on the floor right now, in lines the AI may use. */
function newsletter_ai_facts(): string
{
    $open = has_tables('vehicles') ? (int) db()->query("SELECT COUNT(*) FROM vehicles WHERE status = 'active' AND auction_ends_at > NOW()")->fetchColumn() : 0;
    $lines = ["Lots open for bidding now: {$open}"];
    foreach (social_closing_lots(72, 6) as $lot) {
        $hasBid = (float) ($lot['current_bid'] ?? 0) > 0;
        $lines[] = '- ' . vehicle_title($lot) . ': ' . ($hasBid ? 'current bid ' : 'opening bid ')
            . format_rand((float) ($hasBid ? $lot['current_bid'] : $lot['starting_bid'])) . ', closes ' . format_datetime($lot['auction_ends_at'], 'l j M H:i');
    }
    if ($guide = articles_latest(1)[0] ?? null) {
        $lines[] = 'Newest buying guide on the website: "' . $guide['title'] . '" — ' . $guide['excerpt'];
    }
    return implode("\n", $lines);
}

/**
 * A newsletter written by Groq from what is on the floor (and an optional brief), for the
 * admin to read and send from Admin → Newsletter. Links are added by the site, not the AI.
 *
 * @return array{subject: string, message: string}|null
 */
function newsletter_ai_draft(string $brief, string &$error = ''): ?array
{
    if (!groq_ready()) {
        $error = 'Groq is not set up (Admin → Social media → Caption writer).';
        return null;
    }
    $raw = groq_chat([
        ['role' => 'system', 'content' => 'You write the email newsletter for ' . SITE_NAME . ', a South African vehicle auction house. '
            . 'South African English, friendly and to the point, short paragraphs, a few emojis at most. Use ONLY the facts given; '
            . 'do not invent lots, prices, dates, discounts or events. No links, no web addresses, no markdown. Reply with JSON only.'],
        ['role' => 'user', 'content' => ($brief !== '' ? "What this newsletter is about: {$brief}\n\n" : "Write this week's newsletter.\n\n")
            . "Facts you may use:\n" . newsletter_ai_facts() . "\n\nMomentum terms you may mention:\n" . ARTICLE_FACTS . "\n\n"
            . "Return JSON: {\"subject\": an email subject line under 60 characters that makes people open it, "
            . "\"message\": 120-220 words of plain text in short paragraphs, ending with an invitation to bid}"],
    ], $error, 1200, ['json' => true, 'timeout' => 45, 'temperature' => 0.7]);
    $data = json_decode($raw, true);
    if (!is_array($data) || empty($data['subject']) || empty($data['message'])) {
        $error = $error ?: 'Groq did not write a usable newsletter; try again.';
        return null;
    }
    $message = trim(strip_tags((string) $data['message']));
    $message .= "\n\nSee every lot on auction: " . absolute_url('inventory.php');
    if ($guide = articles_latest(1)[0] ?? null) {
        $message .= "\nRead our latest buying guide, \"" . $guide['title'] . '": ' . absolute_link(article_url($guide));
    }
    return ['subject' => mb_substr(strip_tags((string) $data['subject']), 0, 150), 'message' => $message];
}

/**
 * Two or three friendly sentences to open the weekly vehicles email, written once a week by
 * Groq. '' when the AI is not set up, so the email keeps its usual opening.
 */
function newsletter_ai_intro(): string
{
    if (!groq_ready()) {
        return '';
    }
    $week = date('o-W');
    $saved = json_decode(setting('newsletter_ai_intro', '{}'), true) ?: [];
    if (($saved['week'] ?? '') === $week) {
        return (string) $saved['text'];
    }
    $error = '';
    $text = groq_chat([
        ['role' => 'system', 'content' => 'You write for ' . SITE_NAME . ', a South African vehicle auction house. South African English, warm, '
            . 'brief. Use ONLY the facts given; no invented lots, prices or events; no links; no greeting line; no sign-off. Plain text.'],
        ['role' => 'user', 'content' => "Write 2-3 sentences to open this week's email listing the vehicles on auction. Facts:\n" . newsletter_ai_facts()],
    ], $error, 300, ['timeout' => 20]);
    $text = trim(strip_tags($text));
    if ($text === '' || mb_strlen($text) > 700 || preg_match('~https?://|www\.~i', $text)) {
        return '';
    }
    set_setting('newsletter_ai_intro', json_encode(['week' => $week, 'text' => $text], JSON_UNESCAPED_UNICODE));
    return $text;
}