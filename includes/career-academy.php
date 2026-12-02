<?php
/**
 * Momentum Academy (candidate dashboard → Academy): bite-size lessons on how the company works —
 * product knowledge every candidate needs before talking to buyers — each with a 3-question quiz.
 * Plus the game layer: points, levels, badges, a posting streak and "Bring a friend".
 *
 * The lessons quote the same rules and figures as the How to bid page (constants and settings),
 * so they stay true when those change.
 */
declare(strict_types=1);

/**
 * key => [title, icon, minutes, lesson HTML, quiz: list of [question, options, correct index, why]]
 *
 * @return array<string, array{0: string, 1: string, 2: int, 3: string, 4: list<array{0: string, 1: list<string>, 2: int, 3: string}>}>
 */
function career_academy_modules(): array
{
    $dep = registration_deposit_range();
    $viewing = VIEWING_DAY . ', ' . VIEWING_HOURS;
    return [
        'welcome' => ['Welcome to ' . SITE_NAME, 'fa-flag', 2,
            '<p><strong>' . e(SITE_NAME) . '</strong> runs <strong>timed online auctions every week</strong> for cars, bakkies, trucks, trailers, plant and farm equipment.</p>'
            . '<ul><li>We <strong>do not buy or keep stock</strong>. Every vehicle comes to auction from a <strong>liquidation or a bank repossession</strong>, some through our auction partners. Only what is advertised is available.</li>'
            . '<li>Buyers <strong>register once</strong> and bid from their phone, anywhere.</li>'
            . '<li>Vehicles can be seen on <strong>viewing day: ' . e($viewing) . '</strong> at our auction warehouse, ' . e(COMPANY_ADDRESS) . ' — registered bidders only.</li>'
            . '<li>We sell to buyers <strong>all over South Africa and across SADC</strong>.</li></ul>'
            . '<p>Your job as a candidate: bring us real buyers. Everything below helps you explain the company properly.</p>',
            [
                ['How often do our auctions run?', ['Once a month', 'Every week', 'Only on public holidays'], 1, 'New timed auctions run every week.'],
                ['Who may come to viewing day?', ['Anyone walking past', 'Registered bidders', 'Only dealers'], 1, 'Viewing is for registered bidders, so help your buyers register first.'],
                ['Which of these do we NOT sell?', ['Bakkies', 'Trucks and trailers', 'Houses'], 2, 'We sell vehicles and equipment: cars, bakkies, trucks, trailers, plant and farm equipment.'],
            ]],
        'bidding' => ['How bidding works', 'fa-gavel', 3,
            '<ol><li><strong>Register</strong> — free. Browsing and bidding cost nothing.</li>'
            . '<li><strong>Registration deposit</strong> — a refundable deposit of ' . e($dep) . ' issues the <strong>bidder number</strong>. That is what makes bids count when the lot closes.</li>'
            . '<li><strong>Bid</strong> — the asking bid is the highest bid plus one increment: <strong>R2 500</strong> for cars and bakkies, <strong>R5 000</strong> for trucks, trailers, plant and farm equipment.</li>'
            . '<li><strong>The clock</strong> — lots close a minute or two apart. A bid in the last two minutes adds two minutes (no sniping).</li>'
            . '<li><strong>Highest bid wins</strong> when the lot closes — if it meets the reserve, or the office approves it.</li></ol>'
            . '<p><strong>Important:</strong> a bid is binding. It is an offer to buy at that amount and cannot be withdrawn. Never tell a buyer "just bid, you can cancel later".</p>'
            . '<p>Buyers who prefer not to bid online can let our office bid for them up to a maximum they choose.</p>',
            [
                ['What makes a buyer\'s bids count at the close?', ['Liking the vehicle', 'The registration deposit and bidder number', 'Calling the office'], 1, 'The refundable registration deposit issues the bidder number.'],
                ['What is the bid increment on a truck?', ['R500', 'R2 500', 'R5 000'], 2, 'Trucks, trailers, plant and farm equipment go up in R5 000 steps; cars and bakkies in R2 500.'],
                ['A buyer wants to cancel a bid. What do you tell them?', ['No problem, it is free to cancel', 'A bid is binding and cannot be withdrawn', 'Bid lower next time to cancel it'], 1, 'Bids are binding — be honest with buyers before they bid.'],
            ]],
        'buy_finance' => ['Pre-Auction & in-house finance', 'fa-handshake', 2,
            '<p><strong>Pre-Auction:</strong> a lot that has not taken a bid yet can be bought outright at its opening bid. The buyer presses Pre-Auction and our team confirms it is still unbid. Once a lot has a bid, it can only be won on the auction.</p>'
            . '<p><strong>In-house finance:</strong> we finance the vehicles on our auctions ourselves — <strong>no bank, no credit check, no ITC, no bureau inquiry</strong>. Deposits from R10 500 and terms up to 72 months. The buyer tells us what they can put down and pay a month, and we send a quote.</p>'
            . '<p>This is a big selling point for buyers who were turned down by a bank. Explain it — but never promise approval; our finance team decides.</p>',
            [
                ['When can a lot be bought with Pre-Auction?', ['Any time', 'Only while it has no bids', 'Only after it closes'], 1, 'Pre-Auction is only possible while the lot has taken no bids.'],
                ['What does our in-house finance NOT need?', ['A deposit', 'A credit check or ITC', 'The buyer\'s contact details'], 1, 'No bank, no credit check, no ITC — but there is a deposit.'],
                ['A buyer asks: "Will I be approved?" You say:', ['Yes, 100%', 'Our finance team will quote and decide — let me help you apply', 'Only if you bid first'], 1, 'Never promise approval. Help them apply.'],
            ]],
        'after_sale' => ['After the hammer', 'fa-key', 2,
            '<ul><li>The winning bidder is congratulated and our sales team confirms the <strong>invoice, payment and collection</strong>.</li>'
            . '<li>Buyers pay into our <strong>official bank account on the invoice only</strong> — never into a personal account, and never to you.</li>'
            . '<li>Once paid, the buyer gets a six-digit <strong>Buyer\'s Code</strong> on their phone. It books their inspection, documents and collection.</li>'
            . '<li><strong>Delivery:</strong> free anywhere in South Africa; to other SADC countries at a cost we quote per vehicle.</li></ul>'
            . '<p>Your role after a sale: stay in touch, congratulate them, and ask happy buyers to tell their friends — repeat buyers are gold.</p>',
            [
                ['Where does a buyer pay?', ['Into your personal account', 'Into the official account on the invoice', 'Cash at the gate'], 1, 'Only the official account on the invoice. Never handle buyers\' money.'],
                ['What is the Buyer\'s Code?', ['A discount code', 'A six-digit code sent after payment for collection', 'Your referral link'], 1, 'It is sent once the buyer has paid and is used for inspection and collection.'],
                ['Delivery inside South Africa is…', ['Free', 'R5 000', 'Not possible'], 0, 'Delivery is free anywhere in South Africa; SADC deliveries are quoted.'],
            ]],
        'honest' => ['Advertising the right way', 'fa-scale-balanced', 2,
            '<ul><li><strong>Be honest.</strong> Never promise a price, a condition, a mileage or a delivery date. Send buyers to the vehicle page and to our team.</li>'
            . '<li><strong>No money.</strong> Never take money or deposits from anyone. Payments only go to our official account on the invoice.</li>'
            . '<li><strong>Respect privacy.</strong> Do not share other people\'s numbers or ID details. Hide them in your screenshots.</li>'
            . '<li><strong>No spam.</strong> Follow the rules of every group. One good post beats ten annoying ones.</li>'
            . '<li><strong>Represent us well.</strong> Be polite online and offline — you carry our name.</li></ul>'
            . '<p>Scammers copy auction companies. If a buyer is unsure, tell them to call our office on ' . e(COMPANY_PHONE_LINES) . ' — that builds trust and makes the sale.</p>',
            [
                ['A buyer wants to pay you a deposit to "hold" a car. You:', ['Take it and pass it on', 'Say no — payments only go to the official account on the invoice', 'Take half'], 1, 'Never take money. Ever.'],
                ['A buyer asks if the bakkie has no rust. You are not sure. You:', ['Say "it\'s perfect"', 'Send them the vehicle page and suggest viewing day', 'Make up an answer'], 1, 'Never guess about condition — viewing day and our team answer that.'],
                ['Before uploading a screenshot of a chat you should:', ['Hide other people\'s numbers', 'Add more contacts', 'Nothing'], 0, 'Respect privacy — hide other people\'s details.'],
            ]],
        'facebook' => ['Selling on Facebook', 'fa-brands fa-facebook-f', 3,
            '<p>Facebook is where most South African vehicle buyers still look first — especially buy-and-sell groups and Marketplace.</p>'
            . '<ul><li><strong>Join local groups.</strong> Search "cars for sale Gauteng", "bakkies for sale Gauteng", "trucks for sale South Africa", "farm equipment for sale" and your own town. Read each group\'s rules before you post.</li>'
            . '<li><strong>One great post beats ten rushed ones.</strong> 3–5 clear photos, the year, make and model, the current bid or opening bid, the closing date and your link. Use the Facebook caption on your dashboard.</li>'
            . '<li><strong>Post when people scroll:</strong> early morning (6–8), lunch (12–1) and evenings (6–9). Sundays and month-end are strong.</li>'
            . '<li><strong>Marketplace:</strong> be clear that the vehicle is <em>on auction at ' . e(SITE_NAME) . '</em> — never pretend it is your own car or give a fixed price that is not true.</li>'
            . '<li><strong>Reply in Messenger fast</strong> — within the hour. Answer the question, then send your link and help them register.</li>'
            . '<li><strong>Your own profile counts:</strong> share one vehicle a day to your timeline and your Facebook Story. Friends of friends become buyers.</li></ul>',
            [
                ['Before posting in a buy-and-sell group you should:', ['Post in all groups at once', 'Read the group\'s rules', 'Change the price to get attention'], 1, 'Every group has its own rules — break them and you get removed.'],
                ['On Marketplace, how do you describe the vehicle?', ['As your own car for sale', 'As on auction at ' . SITE_NAME . ', with honest details', 'With a made-up low price'], 1, 'Be honest: it is on auction at ' . SITE_NAME . '.'],
                ['Someone asks a question on Messenger. You reply:', ['Within the hour, then send your link', 'Next week', 'Only if they ask twice'], 0, 'Fast replies win buyers.'],
            ]],
        'instagram' => ['Selling on Instagram', 'fa-brands fa-instagram', 2,
            '<p>Instagram is about looking good and being seen every day.</p>'
            . '<ul><li><strong>Stories every day:</strong> one vehicle a day with the bid, the closing time and a <strong>link sticker</strong> to your link. Stories are where your followers actually look.</li>'
            . '<li><strong>Reels for reach:</strong> a 15–30 second walk-around — front, side, inside, engine — with the price on screen. Reels reach people who do not follow you yet.</li>'
            . '<li><strong>Hook in 2 seconds:</strong> start with the most exciting thing — "R85 000 bakkie closing Friday?"</li>'
            . '<li><strong>Use local hashtags</strong> (5–10): #Randfontein #Gauteng #carsforsale #bakkies #trucksforsale #southafrica plus the make (#Toyota #Hilux).</li>'
            . '<li><strong>Bio:</strong> "Vehicles on auction at ' . e(SITE_NAME) . ' — DM me" and your link.</li>'
            . '<li><strong>Answer every DM</strong> and comment. Move serious buyers to WhatsApp and your link.</li></ul>',
            [
                ['Where should your link go on an Instagram Story?', ['In a link sticker', 'Nowhere', 'Only in the comments'], 0, 'Add a link sticker so viewers can tap straight through.'],
                ['What should the first 2 seconds of a Reel show?', ['A blank screen', 'The most exciting thing, e.g. the price and closing day', 'Your logo for 10 seconds'], 1, 'Hook people fast or they scroll past.'],
                ['Which hashtags work best?', ['Random popular ones like #love', 'Local and vehicle ones like #Randfontein #bakkies #Hilux', 'None at all'], 1, 'Local, vehicle-specific hashtags reach real buyers.'],
            ]],
        'tiktok' => ['Selling on TikTok', 'fa-brands fa-tiktok', 3,
            '<p>TikTok can put a video in front of thousands of people who do not know you — if it is short, real and fun.</p>'
            . '<ul><li><strong>Short and real:</strong> 15–30 seconds, filmed on your phone at the yard on viewing day — walk around, open the doors, start the engine (with our team\'s OK).</li>'
            . '<li><strong>Hook first:</strong> "Would you bid on this?", "Guess what this bakkie is going for…", "Truck owners, look at this."</li>'
            . '<li><strong>Put the facts on screen:</strong> year, make, model, current bid and closing day in big text.</li>'
            . '<li><strong>Trending sounds help,</strong> but keep your voice where people need to hear the details.</li>'
            . '<li><strong>Post often:</strong> 1–3 videos a day beats one a week. Try different vehicles, times and hooks — then do more of what works.</li>'
            . '<li><strong>Reply to comments with a video</strong> — it is free content and buyers love being answered.</li>'
            . '<li><strong>Your link:</strong> put it in your bio when TikTok allows it, or ask people to DM you or WhatsApp you for the link.</li></ul>'
            . '<p>Always be honest on camera — no fake prices, no "guaranteed finance", no pretending the vehicle is yours.</p>',
            [
                ['How long should most of your TikToks be?', ['15–30 seconds', '10 minutes', '2 seconds'], 0, 'Short, punchy videos get watched to the end.'],
                ['A good opening line is:', ['"Hi, my name is…" for 20 seconds', '"Would you bid on this?"', 'Nothing — just silence'], 1, 'Start with a hook that makes people stay.'],
                ['Someone comments "How much?". Best move:', ['Ignore it', 'Reply with a short video showing the current bid and how to bid', 'Make up a lower price'], 1, 'A video reply answers them and makes new content.'],
            ]],
        'buyers' => ['Finding buyers that buy', 'fa-bullseye', 2,
            '<ul><li><strong>Who buys what:</strong> bakkies — builders, farmers, small businesses; trucks — transporters and contractors; cars — workers, families, first-time buyers; plant — contractors and farms.</li>'
            . '<li><strong>Where they are:</strong> taxi ranks, workshops, farms, churches, local buy-and-sell groups, transport companies, your own WhatsApp status.</li>'
            . '<li><strong>The follow-up wins:</strong> reply within the hour, help them open your link, register and pay their registration deposit — that is a successful lead.</li>'
            . '<li><strong>Post daily:</strong> people need to see a vehicle three or four times before they act.</li></ul>',
            [
                ['Who is most likely to buy a truck?', ['A student', 'A transporter or contractor', 'A first-time car buyer'], 1, 'Trucks earn money — transporters and contractors buy them.'],
                ['When does a lead become successful?', ['When they like your post', 'When they register and pay their registration deposit (or the office confirms them)', 'When they save the photo'], 1, 'Registration plus deposit, or confirmed by our team.'],
                ['How fast should you reply to an interested buyer?', ['Within the hour', 'Next week', 'Only if they message twice'], 0, 'Fast, friendly replies turn interest into buyers.'],
            ]],
    ];
}

function career_academy_progress(array $app): array
{
    $done = json_decode((string) ($app['academy'] ?? ''), true);
    return is_array($done) ? $done : [];
}

/** Marks a quiz. Returns ['score' => n, 'total' => n, 'passed' => bool, 'results' => [i => bool]]. Saves the best result. */
function career_academy_submit(array $app, string $key, array $answers): array
{
    $modules = career_academy_modules();
    if (!isset($modules[$key])) {
        return ['score' => 0, 'total' => 0, 'passed' => false, 'results' => []];
    }
    $quiz = $modules[$key][4];
    $results = [];
    foreach ($quiz as $i => $q) {
        $results[$i] = isset($answers[$i]) && (int) $answers[$i] === $q[2];
    }
    $score = count(array_filter($results));
    $passed = $score >= count($quiz) - 1;   // 2 out of 3 passes — it is for learning, not to catch people out
    $done = career_academy_progress($app);
    if (!isset($done[$key]) || $score > (int) $done[$key]['score']) {
        $done[$key] = ['score' => $score, 'total' => count($quiz), 'passed' => $passed || !empty($done[$key]['passed']), 'at' => date('Y-m-d H:i')];
        db()->prepare('UPDATE career_applications SET academy = ? WHERE id = ?')->execute([json_encode($done), (int) $app['id']]);
    }
    return ['score' => $score, 'total' => count($quiz), 'passed' => $passed, 'results' => $results];
}

function career_academy_passed(array $app): int
{
    return count(array_filter(career_academy_progress($app), static fn($m) => !empty($m['passed'])));
}

/* ---------------------------------------------------------------- bring a friend */

/** careers.php?friend=CODE: remembered for 30 days, so the friend's application is linked to them. */
function career_friend_capture(): void
{
    $code = strtoupper(trim((string) ($_GET['friend'] ?? '')));
    if ($code !== '' && preg_match('/^J[A-Z0-9]{6}$/', $code) && !headers_sent()) {
        setcookie('momentum_friend', $code, ['expires' => time() + 30 * 86400, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax',
            'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off']);
        $_COOKIE['momentum_friend'] = $code;
    }
}

/** The candidate who sent this visitor, by the friend cookie. */
function career_friend_from(): ?array
{
    $code = strtoupper(trim((string) ($_COOKIE['momentum_friend'] ?? '')));
    if (!preg_match('/^J[A-Z0-9]{6}$/', $code)) {
        return null;
    }
    $stmt = db()->prepare('SELECT * FROM career_applications WHERE ref_code = ?');
    $stmt->execute([$code]);
    return $stmt->fetch() ?: null;
}

function career_friend_link(array $app): string
{
    return absolute_url('careers.php') . '?friend=' . rawurlencode((string) $app['ref_code']);
}

/** @return list<array> friends who applied through this candidate */
function career_friends(array $app): array
{
    if (!has_column('career_applications', 'referred_by')) {
        return [];
    }
    $stmt = db()->prepare('SELECT first_name, last_name, status, created_at FROM career_applications WHERE referred_by = ? ORDER BY id DESC');
    $stmt->execute([(int) $app['id']]);
    return $stmt->fetchAll();
}

/* ---------------------------------------------------------------- points, levels, badges, streak */

const CAREER_LEVELS = [0 => 'Rookie', 150 => 'Hustler', 400 => 'Closer', 800 => 'Legend'];

/** Days in a row (up to today) with at least one screenshot uploaded. */
function career_streak(array $proofs): int
{
    $days = [];
    foreach ($proofs as $pf) {
        $days[substr((string) $pf['created_at'], 0, 10)] = true;
    }
    $streak = 0;
    $day = strtotime('today');
    if (!isset($days[date('Y-m-d', $day)])) {
        $day -= 86400;   // a streak still counts until the end of today
    }
    while (isset($days[date('Y-m-d', $day)])) {
        $streak++;
        $day -= 86400;
    }
    return $streak;
}

/**
 * Points: successful lead 100, any lead 20, screenshot 10 (up to 3 a day), Academy lesson 30,
 * friend approved 25. Returns points, level, next level, badges and the streak.
 */
function career_score(array $app, array $progress, array $proofs, array $friends): array
{
    $perDay = [];
    foreach ($proofs as $pf) {
        $d = substr((string) $pf['created_at'], 0, 10);
        $perDay[$d] = min(3, ($perDay[$d] ?? 0) + 1);
    }
    $passed = career_academy_passed($app);
    $friendsIn = count(array_filter($friends, static fn($f) => in_array($f['status'], CAREER_WORKING, true)));
    $points = $progress['successful'] * 100 + count($progress['leads']) * 20 + array_sum($perDay) * 10 + $passed * 30 + $friendsIn * 25;
    $level = 'Rookie';
    $next = null;
    foreach (CAREER_LEVELS as $min => $name) {
        if ($points >= $min) {
            $level = $name;
        } elseif ($next === null) {
            $next = [$min, $name];
        }
    }
    $streak = career_streak($proofs);
    $modules = count(career_academy_modules());
    $badges = [
        ['First post', 'fa-camera', count($proofs) > 0, 'Upload your first screenshot'],
        ['On fire', 'fa-fire', $streak >= 5, 'Post 5 days in a row'],
        ['First lead', 'fa-user-plus', count($progress['leads']) > 0, 'Someone comes through your link'],
        ['Hat-trick', 'fa-trophy', $progress['successful'] >= 3, '3 successful leads'],
        ['Academy grad', 'fa-graduation-cap', $passed >= $modules, 'Pass every Academy lesson'],
        ['Squad builder', 'fa-people-group', $friendsIn > 0, 'A friend you invited gets approved'],
    ];
    return ['points' => $points, 'level' => $level, 'next' => $next, 'badges' => $badges, 'streak' => $streak, 'passed' => $passed, 'modules' => $modules];
}
