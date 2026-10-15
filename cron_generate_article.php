<?php
/**
 * MOMENTUM AUCTIONS — cron_generate_article.php
 * ----------------------------------------------------------------------------
 * Automated SEO article generator. Picks a topic from `article_topics`, asks
 * Groq (Llama 3.3 70B) for a full HTML article with tags and internal
 * backlinks, and inserts it into `news_posts` as a DRAFT (is_active = 0).
 *
 * Drafts are deliberate. Google's scaled-content-abuse policy (March 2024)
 * demotes sites that mass-publish auto-generated pages. A human approving
 * 2-4 strong articles a week beats 50 thin ones a day by a wide margin, and
 * it is the difference between ranking and getting the whole domain demoted.
 *
 *   cPanel cron (every second day, off-peak):
 *     0 6 * / 2 * * /usr/local/bin/php /home/<user>/public_html/cron_generate_article.php
 *
 *   Browser (manual test):
 *     https://momentumauctions.co.za/cron_generate_article.php?key=mom-gen-2026
 *
 *   More than one per run:
 *     php cron_generate_article.php --count=2
 *
 * Requires GROQ_API_KEY in config.php.
 * ----------------------------------------------------------------------------
 */
require_once __DIR__ . '/config.php';

$isCli = (php_sapi_name() === 'cli');
if (!$isCli && (($_GET['key'] ?? '') !== MOM_CRON_KEY)) {
    http_response_code(403);
    die('Forbidden');
}
$nl = $isCli ? "\n" : "<br>\n";
if (!$isCli) header('Content-Type: text/html; charset=utf-8');

function out(string $msg): void {
    global $nl;
    echo $msg . $nl;
    @flush();
}

// How many to draft this run. Capped low on purpose (see the note above).
$count = (int)($_GET['count'] ?? 0);
foreach ($argv ?? [] as $arg) {
    if (preg_match('/^--count=(\d+)$/', $arg, $m)) $count = (int)$m[1];
}
$count = max(1, min(3, $count ?: 1));

if (GROQ_API_KEY === '') {
    out('ERROR: GROQ_API_KEY is empty in config.php. Add your free Groq key first.');
    exit(1);
}

// ── Bootstrap tables so a fresh install just works ──────────────────────────
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS news_tags (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(80) NOT NULL,
        slug VARCHAR(80) NOT NULL UNIQUE,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS news_post_tags (
        post_id INT NOT NULL, tag_id INT NOT NULL,
        PRIMARY KEY (post_id, tag_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
} catch (Exception $e) {
    out('Table bootstrap warning: ' . $e->getMessage());
}

// ── Internal link menu: the ONLY hrefs the model may use ────────────────────
// Every article passes link equity to a money page. Constraining the menu
// stops the model inventing URLs that 404.
$linkMenu = [
    'Live vehicle auctions'      => 'auctions.php',
    'Upcoming auctions'          => 'upcoming-auctions.php',
    'Pre-auction deals'          => 'preauction.php',
    'Sold vehicle prices'        => 'sold_auctions.php',
    'How auctions work (guide)'  => 'auction-guide.php',
    'Vehicle finance'            => 'financing.php',
    'Frequently asked questions' => 'faq.php',
    'Register to bid (free)'     => 'register.php',
    'Contact us'                 => 'contact.php',
];
// Region pages give the model somewhere geographic to point.
if (is_file(__DIR__ . '/regions.php')) {
    require_once __DIR__ . '/regions.php';
    foreach (region_all() as $slug => $r) {
        $linkMenu['Auctions for ' . $r['name'] . ' buyers'] = 'region.php?r=' . $slug;
    }
}

$defaultCatId = null;
try {
    $defaultCatId = $pdo->query("SELECT id FROM news_categories WHERE slug='buying-guides' LIMIT 1")->fetchColumn() ?: null;
} catch (Exception $e) { /* category table optional */ }

// Published articles the model may cross-link to.
$existing = [];
try {
    $existing = $pdo->query("
        SELECT title, slug FROM news_posts
        WHERE is_active = 1 AND post_type IN ('article','review')
        ORDER BY published_at DESC LIMIT 6
    ")->fetchAll();
} catch (Exception $e) { /* first run */ }

// ── Helpers ─────────────────────────────────────────────────────────────────
function mom_slugify(string $text): string {
    $text = strtolower(trim($text));
    $text = preg_replace('/[^a-z0-9]+/', '-', $text);
    return trim($text, '-') ?: ('article-' . time());
}

function mom_unique_slug(PDO $pdo, string $slug): string {
    $base = substr($slug, 0, 280);
    $slug = $base;
    $i    = 2;
    $stmt = $pdo->prepare("SELECT 1 FROM news_posts WHERE slug = ? LIMIT 1");
    while (true) {
        $stmt->execute([$slug]);
        if (!$stmt->fetchColumn()) return $slug;
        $slug = $base . '-' . $i++;
    }
}

function mom_tag_id(PDO $pdo, string $name): ?int {
    $name = trim(mb_substr($name, 0, 80));
    if ($name === '') return null;
    $slug = mom_slugify($name);
    $sel  = $pdo->prepare("SELECT id FROM news_tags WHERE slug = ? LIMIT 1");
    $sel->execute([$slug]);
    if ($id = $sel->fetchColumn()) return (int)$id;
    $pdo->prepare("INSERT INTO news_tags (name, slug) VALUES (?,?)")->execute([$name, $slug]);
    return (int)$pdo->lastInsertId();
}

/**
 * Reject a near-duplicate of something we already published. Cheap guard
 * against the queue drifting into the same article twice.
 */
function mom_is_duplicate(PDO $pdo, string $title): bool {
    $rows = $pdo->query("SELECT title FROM news_posts ORDER BY id DESC LIMIT 200")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($rows as $t) {
        similar_text(strtolower($title), strtolower((string)$t), $pct);
        if ($pct > 85) return true;
    }
    return false;
}

/** Call Groq chat completions, return the assistant message string. */
function mom_groq(string $system, string $user): string {
    $payload = [
        'model'           => GROQ_MODEL,
        'messages'        => [
            ['role' => 'system', 'content' => $system],
            ['role' => 'user',   'content' => $user],
        ],
        'temperature'     => 0.6,
        'max_tokens'      => 6000,
        'response_format' => ['type' => 'json_object'],   // deterministic parsing
    ];
    $ch = curl_init('https://api.groq.com/openai/v1/chat/completions');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_TIMEOUT        => 120,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . GROQ_API_KEY,
            'Content-Type: application/json',
        ],
        CURLOPT_POSTFIELDS     => json_encode($payload),
    ]);
    $resp = curl_exec($ch);
    $err  = curl_error($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($resp === false) throw new RuntimeException("Groq request failed: $err");
    if ($code !== 200)   throw new RuntimeException("Groq HTTP $code: " . substr($resp, 0, 400));
    $msg = json_decode($resp, true)['choices'][0]['message']['content'] ?? '';
    if ($msg === '')     throw new RuntimeException('Groq returned empty content.');
    return $msg;
}

/** A real stock photo from Pexels (free API), or null. */
function mom_pexels_image(string $query): ?string {
    if (PEXELS_API_KEY === '') return null;
    $ch = curl_init('https://api.pexels.com/v1/search?orientation=landscape&per_page=1&query=' . rawurlencode($query));
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_HTTPHEADER     => ['Authorization: ' . PEXELS_API_KEY],
    ]);
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($resp === false || $code !== 200) return null;
    $d = json_decode($resp, true);
    return $d['photos'][0]['src']['large'] ?? $d['photos'][0]['src']['original'] ?? null;
}

/** Featured image URL: Pexels first, Pollinations (free AI) as fallback. */
function mom_featured_image(string $title, ?string $kw): ?string {
    if (!MOM_IMAGE_ENABLED) return null;

    if ($img = mom_pexels_image(trim(($kw ?: 'used car') . ' car South Africa'))) {
        out('  (image) source: Pexels');
        return $img;
    }
    $prompt = "Professional editorial photograph for an article titled \"{$title}\". "
            . "Theme: modern vehicles at a car auction in South Africa"
            . ($kw ? ", {$kw}" : '')
            . ". Realistic, high detail, natural daylight, sharp focus, no text, no watermark, no logos.";
    out('  (image) source: Pollinations (AI)');
    return 'https://image.pollinations.ai/prompt/' . rawurlencode($prompt)
         . '?width=1280&height=720&nologo=true&model=flux&seed=' . random_int(1, 999999);
}

// ── Prompts ─────────────────────────────────────────────────────────────────
$linkLines = '';
foreach ($linkMenu as $label => $href) $linkLines .= "- $label  ->  $href\n";

$existingLines = '';
foreach ($existing as $ex) $existingLines .= "- {$ex['title']}  ->  news-post.php?slug={$ex['slug']}\n";
if ($existingLines === '') $existingLines = "- (no published articles yet)\n";

$system =
    "You are a senior automotive SEO writer for Momentum Auctions (momentumauctions.co.za), " .
    "a South African vehicle auction house selling bank-repossessed and quality used cars, " .
    "bakkies and SUVs. Head office in Centurion, auction warehouse in Randfontein. Live online " .
    "bidding, a fixed-price pre-auction programme, and in-house finance on qualifying vehicles. " .
    "We deliver across all nine South African provinces and export to Botswana, Zimbabwe, " .
    "Namibia, Mozambique, Zambia, Lesotho and Eswatini.\n\n" .
    "Audience: car buyers in South Africa and neighbouring SADC countries. Use South African " .
    "English and the rand (R). Be accurate, specific and genuinely useful. NEVER invent " .
    "statistics, prices, duty rates or quotes — if you do not know a figure, describe how the " .
    "reader can find it instead of guessing. Write clean semantic HTML using <h2>, <h3>, <p>, " .
    "<ul>, <li>, <strong>. Do NOT include <h1>, <html>, <head> or <body> tags. " .
    "Respond ONLY with a single valid JSON object.";

// ── Generate loop ───────────────────────────────────────────────────────────
$pick = $pdo->prepare("
    SELECT * FROM article_topics
    WHERE status = 'queued'
    ORDER BY trend_score DESC, created_at ASC
    LIMIT 1
");

$made = 0;
for ($n = 0; $n < $count; $n++) {
    $pick->execute();
    $topic = $pick->fetch();
    if (!$topic) { out('No queued topics left. Add rows to article_topics (or run cron_fetch_rss.php).'); break; }

    out("-> Topic #{$topic['id']}: {$topic['topic']}");
    $catId = $topic['category_id'] ?: $defaultCatId;

    $user =
        "Write a complete, original SEO article for this topic:\n" .
        "TOPIC: {$topic['topic']}\n" .
        "PRIMARY KEYWORD (use naturally, including in the title and first paragraph): {$topic['primary_kw']}\n\n" .
        "REQUIREMENTS:\n" .
        "- 900-1400 words, scannable, with <h2>/<h3> subheadings.\n" .
        "- Include 3 to 6 internal links chosen from THIS menu only (use the relative hrefs exactly as shown), " .
        "at least one pointing to auctions.php or preauction.php:\n{$linkLines}" .
        "- You MAY also link to these existing articles where relevant:\n{$existingLines}" .
        "- Include one short FAQ section (2-3 Q&As as <h3> question + <p> answer).\n" .
        "- End with a short call-to-action paragraph linking to auctions.php and register.php.\n" .
        "- Assign 3 to 6 tags (make/model, body type, province or country, or intent such as " .
        "\"repossessed\", \"buying-guide\", \"cross-border\").\n\n" .
        "Return ONLY this JSON shape:\n" .
        "{\n" .
        "  \"title\": \"compelling title of 70 characters or fewer containing the keyword\",\n" .
        "  \"slug\": \"kebab-case-slug\",\n" .
        "  \"excerpt\": \"summary of 220 characters or fewer\",\n" .
        "  \"meta_title\": \"60 characters or fewer, ends with | Momentum Auctions\",\n" .
        "  \"meta_description\": \"155 characters or fewer\",\n" .
        "  \"content_html\": \"the article body as HTML\",\n" .
        "  \"tags\": [\"tag one\", \"tag two\", \"tag three\"]\n" .
        "}";

    try {
        $art = json_decode(mom_groq($system, $user), true);
        if (!is_array($art) || empty($art['title']) || empty($art['content_html'])) {
            throw new RuntimeException('Model JSON missing title/content_html.');
        }

        $title = trim($art['title']);
        if (mom_is_duplicate($pdo, $title)) {
            throw new RuntimeException("Too similar to an existing post: \"$title\"");
        }

        $slug    = mom_unique_slug($pdo, mom_slugify($art['slug'] ?? $title));
        $excerpt = trim(mb_substr($art['excerpt'] ?? '', 0, 480));
        $metaT   = trim(mb_substr($art['meta_title'] ?? $title, 0, 195));
        $metaD   = trim(mb_substr($art['meta_description'] ?? $excerpt, 0, 390));
        $body    = trim($art['content_html']);
        $tags    = array_slice(array_filter((array)($art['tags'] ?? [])), 0, 6);

        $featured = mom_featured_image($title, $topic['primary_kw']);
        if ($featured) out("  image: " . substr($featured, 0, 90) . '...');

        // DRAFT (is_active = 0). Approve in admin before it goes live.
        $pdo->prepare("INSERT INTO news_posts
            (title, slug, excerpt, content, featured_image_url, category_id, post_type,
             source_name, is_active, is_featured, meta_title, meta_description, published_at)
            VALUES (?,?,?,?,?,?, 'article', 'Momentum Auctions', 0, 0, ?, ?, NOW())")
            ->execute([$title, $slug, $excerpt, $body, $featured, $catId, $metaT, $metaD]);
        $postId = (int)$pdo->lastInsertId();

        $linkTag = $pdo->prepare("INSERT IGNORE INTO news_post_tags (post_id, tag_id) VALUES (?,?)");
        foreach ($tags as $t) {
            if ($tid = mom_tag_id($pdo, (string)$t)) $linkTag->execute([$postId, $tid]);
        }

        $pdo->prepare("UPDATE article_topics SET status='drafted', used_at=NOW() WHERE id=?")
            ->execute([$topic['id']]);

        $made++;
        out("  OK  DRAFT #{$postId}: \"{$title}\"  [tags: " . implode(', ', $tags) . ']');
        out("      Approve it:  UPDATE news_posts SET is_active=1 WHERE id={$postId};");
    } catch (Exception $e) {
        // Skip the topic so one bad row cannot block the queue forever.
        $pdo->prepare("UPDATE article_topics SET status='skipped', used_at=NOW() WHERE id=?")
            ->execute([$topic['id']]);
        out('  FAILED (topic marked skipped): ' . $e->getMessage());
    }
}

out("Done. {$made} draft(s) created. Approve them before they go live.");
