<?php
// ============================================================
// region.php — Momentum Auctions region landing page
// ------------------------------------------------------------
// /region.php?r=botswana, ?r=gauteng, ?r=zimbabwe ...
//
// One indexable page per market, each carrying its own delivery
// routes, border posts, paperwork and live inventory. This is
// what ranks for "car auctions Botswana", "vehicle auctions
// Durban" and the rest of the long tail.
// ============================================================

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/seo.php';
require_once __DIR__ . '/regions.php';

$slug   = strtolower(trim($_GET['r'] ?? ''));
$region = region_get($slug);

if (!$region) {
    http_response_code(404);
    $regionsList = region_all();
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head><?php seo_head([
        'title'       => 'Where We Deliver',
        'description' => 'Momentum Auctions delivers across all nine South African provinces and into Botswana, Zimbabwe, Namibia, Mozambique, Zambia, Lesotho and Eswatini.',
        'canonical'   => 'region.php',
        'noindex'     => true,
    ]); ?>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    </head>
    <body>
    <?php include __DIR__ . '/nav.php'; ?>
    <section class="page-hero"><div class="container">
        <h1>Where We Deliver</h1>
        <p>Pick your province or country to see delivery routes, paperwork and live stock.</p>
    </div></section>
    <div class="container" style="padding:40px 0;">
        <ul style="columns:3;list-style:none;padding:0;line-height:2.2;">
        <?php foreach ($regionsList as $s => $r): ?>
            <li><a href="region.php?r=<?= $s ?>"><?= htmlspecialchars($r['name']) ?></a></li>
        <?php endforeach; ?>
        </ul>
    </div>
    <?php require __DIR__ . '/footer.php'; ?>
    </body></html>
    <?php
    exit;
}

$isCountry = $region['type'] === 'country';
$rName     = $region['name'];
$cityList  = implode(', ', $region['cities']);

// ── Live stock, so the page is never thin content ───────────
$lots = [];
try {
    $stmt = $pdo->query("
        SELECT a.*, m.name AS make_name,
               COALESCE((SELECT MAX(bid_amount) FROM bids WHERE auction_id = a.id), a.start_price) AS current_bid,
               COALESCE((SELECT COUNT(*)        FROM bids WHERE auction_id = a.id), 0)             AS bid_count
        FROM auctions a
        LEFT JOIN makes m ON m.id = a.make_id
        WHERE a.status = 'active' AND (a.is_sold IS NULL OR a.is_sold = 0)
        ORDER BY a.end_time IS NULL, a.end_time ASC
        LIMIT 12
    ");
    $lots = $stmt->fetchAll();
} catch (PDOException $e) {
    error_log('region.php stock query failed: ' . $e->getMessage());
}

$totalLive = 0;
try {
    $totalLive = (int)$pdo->query("SELECT COUNT(*) FROM auctions WHERE status = 'active'")->fetchColumn();
} catch (PDOException $e) { /* non-fatal */ }

// ── SEO ──────────────────────────────────────────────────────
$metaDesc = $isCountry
    ? "Buy bank-repossessed cars and bakkies at South African auction and import them to {$rName}. Live online bidding, export paperwork prepared, delivery to {$region['cities'][0]} and across {$rName}."
    : "Bid on bank-repossessed cars, bakkies and SUVs delivered across {$rName} — {$cityList}. Live online vehicle auctions from R20 000, with transport quoted before you bid.";

$faq = $region['faq'] ?? [];
// A couple of shared questions every region page can answer honestly.
$faq[] = ['q' => "How do I register to bid from {$rName}?",
          'a' => 'Registration is free and online. Create an account, verify your email and mobile number, and you can bid on any live lot immediately.'];
$faq[] = ['q' => "What condition are the vehicles in?",
          'a' => 'Most stock is bank-repossessed and sold voetstoots (as-is). Every lot lists year, mileage, fuel type and transmission with photographs, and you are welcome to arrange a pre-bid inspection at our Randfontein warehouse.'];

$schema = [
    seo_breadcrumbs([
        ['name' => 'Vehicle Auctions', 'url' => 'auctions.php'],
        ['name' => $rName,             'url' => 'region.php?r=' . $slug],
    ]),
    seo_faq_schema($faq),
    [
        '@context'   => 'https://schema.org',
        '@type'      => 'Service',
        'name'       => "Vehicle auctions serving {$rName}",
        'provider'   => ['@id' => SEO_SITE_URL . '/#organization'],
        'serviceType'=> 'Online vehicle auction and delivery',
        'areaServed' => $isCountry
            ? ['@type' => 'Country', 'name' => $rName]
            : ['@type' => 'State',   'name' => $rName],
        'availableChannel' => [
            '@type'      => 'ServiceChannel',
            'serviceUrl' => seo_url('region.php?r=' . $slug),
        ],
    ],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<?php seo_head([
    'title'       => $region['title'],
    'title_raw'   => true,
    'description' => $metaDesc,
    'canonical'   => 'region.php?r=' . $slug,
    'schema'      => $schema,
]); ?>
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
<style>
  .rg-section { padding: 48px 0; }
  .rg-grid    { display:grid; grid-template-columns:repeat(auto-fit,minmax(260px,1fr)); gap:24px; }
  .rg-card    { background:var(--surface,#fff); border:1px solid rgba(0,0,0,.08);
                border-radius:14px; padding:24px; }
  .rg-card h3 { margin:0 0 10px; font-size:1.05rem; }
  .rg-list    { margin:0; padding-left:1.1rem; line-height:1.9; }
  .rg-faq     { border-bottom:1px solid rgba(0,0,0,.08); padding:16px 0; }
  .rg-faq summary { cursor:pointer; font-weight:700; }
  .rg-faq p   { margin:10px 0 0; color:var(--text-muted,#5a5a5a); }
  .rg-cities  { display:flex; flex-wrap:wrap; gap:8px; margin-top:14px; }
  .rg-cities span { background:rgba(0,0,0,.05); border-radius:999px; padding:5px 13px; font-size:.85rem; }
  .rg-cta     { text-align:center; padding:56px 0; }
</style>
</head>
<body>
<?php include __DIR__ . '/nav.php'; ?>

<section class="page-hero">
  <div class="container">
    <span class="eyebrow"><?= $isCountry ? 'Cross-border' : 'South Africa' ?></span>
    <h1><?= htmlspecialchars($isCountry
            ? "Car Auctions for {$rName} Buyers"
            : "Vehicle Auctions in {$rName}") ?></h1>
    <p><?= htmlspecialchars($region['intro']) ?></p>
    <div class="rg-cities">
      <?php foreach ($region['cities'] as $c): ?>
        <span><?= htmlspecialchars($c) ?></span>
      <?php endforeach; ?>
    </div>
    <p style="margin-top:22px;">
      <a class="btn btn-primary" href="auctions.php">
        Browse <?= $totalLive ?: '' ?> live lots
      </a>
      <a class="btn" href="register.php" style="margin-left:10px;">Register free to bid</a>
    </p>
  </div>
</section>

<!-- ── Getting the vehicle to you ── -->
<section class="rg-section">
  <div class="container">
    <h2>Getting your vehicle to <?= htmlspecialchars($rName) ?></h2>
    <p><?= htmlspecialchars($region['logistics']) ?></p>

    <div class="rg-grid" style="margin-top:28px;">
      <div class="rg-card">
        <h3><i class="fas fa-gavel"></i> 1. Bid online</h3>
        <p>Register free, verify your details and bid on any live lot from
           <?= htmlspecialchars($region['cities'][0]) ?> — no need to travel.
           Read the <a href="auction-guide.php">bidding guide</a> first if it is your first auction.</p>
      </div>
      <div class="rg-card">
        <h3><i class="fas fa-file-invoice"></i> 2. Pay and get documents</h3>
        <p>Win the lot, settle the invoice, and we release the registration papers
           <?= $isCountry ? 'along with the full export pack' : 'and roadworthy documentation' ?>.
           <a href="financing.php">Finance options</a> are available on qualifying vehicles.</p>
      </div>
      <div class="rg-card">
        <h3><i class="fas fa-truck"></i> 3. Collect or have it delivered</h3>
        <p>Collection from our Randfontein warehouse is free.
           <?= $isCountry
                ? 'For cross-border buyers we can stage the vehicle at your preferred border post.'
                : "Insured road transport into {$rName} is quoted per lot before you bid." ?></p>
      </div>
    </div>
  </div>
</section>

<?php if ($isCountry && !empty($region['export'])): ?>
<!-- ── Export paperwork ── -->
<section class="rg-section" style="background:rgba(0,0,0,.03);">
  <div class="container">
    <h2>What you need to import a car from South Africa to <?= htmlspecialchars($rName) ?></h2>
    <p>Have these ready before the vehicle reaches the border. Missing paperwork is the single
       most common reason a cross-border collection gets held up.</p>
    <ul class="rg-list" style="margin-top:16px;">
      <?php foreach ($region['export'] as $item): ?>
        <li><?= htmlspecialchars($item) ?></li>
      <?php endforeach; ?>
    </ul>
    <p style="margin-top:18px;"><strong>Budget the landed cost, not the hammer price.</strong>
       Add transport, border duties and clearing fees to your maximum bid before the auction
       starts, so you know exactly where to stop.</p>
  </div>
</section>
<?php endif; ?>

<!-- ── Live stock ── -->
<?php if ($lots): ?>
<section class="rg-section">
  <div class="container">
    <h2>Vehicles on auction now</h2>
    <p>Live lots available to <?= htmlspecialchars($rName) ?> buyers right now.</p>
    <div class="v-grid" style="margin-top:26px;">
      <?php foreach ($lots as $v) { include __DIR__ . '/includes/vehicle-card.php'; } ?>
    </div>
    <p style="margin-top:28px;text-align:center;">
      <a class="btn btn-primary" href="auctions.php">See every live auction</a>
    </p>
  </div>
</section>
<?php endif; ?>

<!-- ── FAQ (matches the FAQPage schema in the head) ── -->
<section class="rg-section" style="background:rgba(0,0,0,.03);">
  <div class="container" style="max-width:820px;">
    <h2><?= htmlspecialchars($rName) ?> buyers ask</h2>
    <?php foreach ($faq as $item): ?>
      <details class="rg-faq">
        <summary><?= htmlspecialchars($item['q']) ?></summary>
        <p><?= htmlspecialchars($item['a']) ?></p>
      </details>
    <?php endforeach; ?>
    <p style="margin-top:24px;">
      More answers on the <a href="faq.php">general FAQ</a>, or
      <a href="contact.php">contact the team</a> directly.
    </p>
  </div>
</section>

<!-- ── Other regions: internal linking, spreads crawl equity ── -->
<section class="rg-section">
  <div class="container">
    <h2>We also deliver to</h2>
    <div class="rg-grid" style="margin-top:20px;">
      <div class="rg-card">
        <h3>South African provinces</h3>
        <p style="line-height:2;">
        <?php foreach (region_provinces() as $s => $r):
            if ($s === $slug) continue; ?>
          <a href="region.php?r=<?= $s ?>"><?= htmlspecialchars($r['name']) ?></a> &nbsp;
        <?php endforeach; ?>
        </p>
      </div>
      <div class="rg-card">
        <h3>Cross-border markets</h3>
        <p style="line-height:2;">
        <?php foreach (region_countries() as $s => $r):
            if ($s === $slug) continue; ?>
          <a href="region.php?r=<?= $s ?>"><?= htmlspecialchars($r['name']) ?></a> &nbsp;
        <?php endforeach; ?>
        </p>
      </div>
    </div>
  </div>
</section>

<section class="rg-cta">
  <div class="container">
    <h2>Ready to bid from <?= htmlspecialchars($rName) ?>?</h2>
    <p>Registration is free and takes a few minutes.</p>
    <p style="margin-top:18px;">
      <a class="btn btn-primary" href="register.php">Create your bidder account</a>
      <a class="btn" href="auctions.php" style="margin-left:10px;">Browse live auctions</a>
    </p>
  </div>
</section>

<?php require __DIR__ . '/footer.php'; ?>
</body>
</html>
