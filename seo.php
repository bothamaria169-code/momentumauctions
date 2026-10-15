<?php
// ============================================================
// seo.php — Momentum Auctions shared SEO layer
// ------------------------------------------------------------
// Include once per public page, immediately after config.php,
// then call seo_head([...]) as the FIRST thing inside <head>.
//
//   require_once __DIR__ . '/seo.php';
//   ...
//   inside <head>, first line:
//       seo_head(['title' => '...', 'description' => '...']);
//
// Canonicals always point at the live domain, so testing on
// localhost never leaks a localhost URL into Google's index.
// ============================================================

// ── Site identity ────────────────────────────────────────────
define('SEO_SITE_URL',  'https://momentumauctions.co.za');
define('SEO_SITE_NAME', 'Momentum Auctions');
define('SEO_LOGO',      SEO_SITE_URL . '/logo.png');
define('SEO_OG_IMAGE',  SEO_SITE_URL . '/logo-rectangle.png');
define('SEO_PHONE',     '+27105160683');
define('SEO_EMAIL',     'info@momentumauctions.co.za');

// ── Tracking IDs — paste yours here, leave '' to disable ─────
// GA4:        Analytics -> Admin -> Data Streams -> "G-XXXXXXXXXX"
// Google Ads: Ads -> Goals -> Conversions -> Tag -> "AW-XXXXXXXXX"
// GSC:        Search Console -> Settings -> Ownership -> HTML tag
define('SEO_GA4_ID',        '');   // e.g. 'G-ABC1234XYZ'
define('SEO_GOOGLE_ADS_ID', '');   // e.g. 'AW-123456789'
define('SEO_GSC_TOKEN',     '');   // the content="..." value only
define('SEO_BING_TOKEN',    '');   // Bing Webmaster Tools (free extra traffic)

// ── Markets we target (drives hreflang + areaServed) ─────────
// One English site serving several countries. x-default catches
// everyone else; each entry tells Google the page is meant for that
// market so it can surface on google.co.bw / google.co.zw too.
$SEO_MARKETS = [
    'en-ZA' => 'South Africa',
    'en-BW' => 'Botswana',
    'en-ZW' => 'Zimbabwe',
    'en-NA' => 'Namibia',
    'en-MZ' => 'Mozambique',
    'en-LS' => 'Lesotho',
    'en-SZ' => 'Eswatini',
    'en-ZM' => 'Zambia',
];

/**
 * Absolute production URL for a site-relative path.
 * Anything already absolute (Cloudinary images, external links) is
 * returned untouched — otherwise we'd emit
 * https://momentumauctions.co.za/https://res.cloudinary.com/...
 */
function seo_url(string $path = ''): string {
    if (preg_match('#^(https?:)?//#i', $path) || str_starts_with($path, 'data:')) {
        return $path;
    }
    return SEO_SITE_URL . '/' . ltrim($path, '/');
}

/** Current request path + query, for a self-referencing canonical. */
function seo_current_path(): string {
    $uri   = $_SERVER['REQUEST_URI'] ?? '/';
    $parts = parse_url($uri);
    $path  = $parts['path'] ?? '/';
    $keep  = [];
    // Drop ad/tracking params so ?gclid=... never splits the canonical.
    if (!empty($parts['query'])) {
        parse_str($parts['query'], $q);
        $drop = ['gclid','fbclid','msclkid','ref','utm_source','utm_medium',
                 'utm_campaign','utm_term','utm_content'];
        foreach ($q as $k => $v) {
            if (!in_array($k, $drop, true)) $keep[$k] = $v;
        }
    }
    // Strip the local /mom/ prefix when developing under XAMPP.
    $path = preg_replace('#^/mom/#', '/', $path);
    if ($path === '/index.php') $path = '/';
    return $path . ($keep ? '?' . http_build_query($keep) : '');
}

/** Squash HTML/whitespace and hard-truncate for a meta description. */
function seo_text(?string $raw, int $max = 155): string {
    $s = trim(preg_replace('/\s+/', ' ', strip_tags((string)$raw)));
    if ($s === '') return '';
    if (mb_strlen($s) <= $max) return $s;
    $cut = mb_substr($s, 0, $max - 1);
    $sp  = mb_strrpos($cut, ' ');
    return rtrim($sp ? mb_substr($cut, 0, $sp) : $cut, " ,.;:-") . '...';
}

/** Escape for an HTML attribute. */
function seo_attr(?string $s): string {
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

/** Emit a JSON-LD script block. */
function seo_jsonld(array $data): void {
    echo "\n<script type=\"application/ld+json\">\n"
       . json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)
       . "\n</script>\n";
}

/**
 * BreadcrumbList schema. Pass [['name'=>'Auctions','url'=>'auctions.php'], ...]
 * Breadcrumbs replace the raw URL in Google's result — a real CTR win.
 */
function seo_breadcrumbs(array $trail): array {
    array_unshift($trail, ['name' => 'Home', 'url' => '']);
    $items = [];
    $pos   = 1;
    foreach ($trail as $t) {
        $items[] = [
            '@type'    => 'ListItem',
            'position' => $pos++,
            'name'     => $t['name'],
            'item'     => seo_url($t['url'] ?? ''),
        ];
    }
    return ['@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => $items];
}

/** FAQPage schema from [['q'=>'...','a'=>'...'], ...] — wins the FAQ rich result. */
function seo_faq_schema(array $qa): array {
    $out = [];
    foreach ($qa as $item) {
        $out[] = [
            '@type'          => 'Question',
            'name'           => $item['q'],
            'acceptedAnswer' => ['@type' => 'Answer', 'text' => $item['a']],
        ];
    }
    return ['@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => $out];
}

/**
 * Vehicle + Offer schema for a single lot. This is what makes a lot
 * eligible for price/availability rich results and Google's free
 * vehicle-listing surfaces.
 */
function seo_vehicle_schema(array $a, ?string $makeName = null, float $currentBid = 0): array {
    $url   = seo_url('auction.php?id=' . (int)$a['id']);
    $img   = !empty($a['image_url']) ? seo_url($a['image_url']) : SEO_OG_IMAGE;
    $price = $currentBid > 0 ? $currentBid : (float)($a['start_price'] ?? 0);
    $sold  = !empty($a['is_sold']);
    $ended = !empty($a['end_time']) && strtotime($a['end_time']) < time();

    $schema = [
        '@context'    => 'https://schema.org',
        '@type'       => 'Vehicle',
        'name'        => $a['item_name'],
        'url'         => $url,
        'image'       => $img,
        'description' => seo_text($a['description'] ?? $a['item_name'], 300),
        'offers'      => [
            '@type'         => 'Offer',
            'url'           => $url,
            'priceCurrency' => 'ZAR',
            'price'         => number_format($price, 2, '.', ''),
            'availability'  => ($sold || $ended)
                                 ? 'https://schema.org/SoldOut'
                                 : 'https://schema.org/InStock',
            'itemCondition' => 'https://schema.org/UsedCondition',
            'seller'        => ['@type' => 'AutoDealer', 'name' => SEO_SITE_NAME, 'url' => SEO_SITE_URL],
            'areaServed'    => ['South Africa', 'Botswana', 'Zimbabwe', 'Namibia'],
        ],
    ];

    if (!empty($a['end_time'])) {
        $schema['offers']['priceValidUntil'] = date('Y-m-d', strtotime($a['end_time']));
    }
    if ($makeName)                  $schema['brand']               = ['@type' => 'Brand', 'name' => $makeName];
    if (!empty($a['year']))         $schema['vehicleModelDate']    = (string)$a['year'];
    if (!empty($a['color']))        $schema['color']               = $a['color'];
    if (!empty($a['fuel_type']))    $schema['fuelType']            = $a['fuel_type'];
    if (!empty($a['transmission'])) $schema['vehicleTransmission'] = $a['transmission'];
    if (!empty($a['mileage'])) {
        $schema['mileageFromOdometer'] = [
            '@type'    => 'QuantitativeValue',
            'value'    => (float)$a['mileage'],
            'unitCode' => 'KMT',
        ];
    }
    return $schema;
}

/** Organisation / AutoDealer schema — emitted site-wide from seo_head(). */
function seo_org_schema(): array {
    global $SEO_MARKETS;
    return [
        '@context'      => 'https://schema.org',
        '@type'         => 'AutoDealer',
        '@id'           => SEO_SITE_URL . '/#organization',
        'name'          => 'Momentum Auctions (Pty) Ltd',
        'alternateName' => 'Momentum Auctions',
        'url'           => SEO_SITE_URL,
        'logo'          => SEO_LOGO,
        'image'         => SEO_OG_IMAGE,
        'telephone'     => SEO_PHONE,
        'email'         => SEO_EMAIL,
        'priceRange'    => 'R20 000 - R500 000',
        'currenciesAccepted' => 'ZAR',
        'address' => [
            '@type'           => 'PostalAddress',
            'streetAddress'   => '53 Sterling Road, Samrand Business Park',
            'addressLocality' => 'Centurion',
            'addressRegion'   => 'Gauteng',
            'postalCode'      => '0187',
            'addressCountry'  => 'ZA',
        ],
        'geo' => ['@type' => 'GeoCoordinates', 'latitude' => -25.9564, 'longitude' => 28.1436],
        'openingHoursSpecification' => [
            ['@type' => 'OpeningHoursSpecification',
             'dayOfWeek' => ['Monday','Tuesday','Wednesday','Thursday','Friday'],
             'opens' => '08:00', 'closes' => '17:00'],
            ['@type' => 'OpeningHoursSpecification',
             'dayOfWeek' => 'Saturday', 'opens' => '09:00', 'closes' => '13:00'],
        ],
        'areaServed' => array_map(
            fn($c) => ['@type' => 'Country', 'name' => $c],
            array_values($SEO_MARKETS)
        ),
        'sameAs' => [
            'https://www.facebook.com/momentumauctions',
            'https://www.instagram.com/momentumauctions',
        ],
    ];
}

/** WebSite schema with SearchAction — enables the sitelinks search box. */
function seo_website_schema(): array {
    return [
        '@context'  => 'https://schema.org',
        '@type'     => 'WebSite',
        '@id'       => SEO_SITE_URL . '/#website',
        'url'       => SEO_SITE_URL,
        'name'      => SEO_SITE_NAME,
        'publisher' => ['@id' => SEO_SITE_URL . '/#organization'],
        'potentialAction' => [
            '@type'       => 'SearchAction',
            'target'      => ['@type' => 'EntryPoint',
                              'urlTemplate' => SEO_SITE_URL . '/auctions.php?search={search_term_string}'],
            'query-input' => 'required name=search_term_string',
        ],
    ];
}

/**
 * The whole <head> SEO block. Options:
 *   title       string  page title (site name appended unless title_raw)
 *   title_raw   bool    use title verbatim
 *   description string  meta description (auto-truncated to 155)
 *   canonical   string  path override, e.g. 'auctions.php'
 *   image       string  absolute OG image URL
 *   noindex     bool    keep out of Google (login, dashboards, checkout)
 *   type        string  og:type — 'website' (default) | 'article' | 'product'
 *   schema      array   extra JSON-LD blocks (each itself an array)
 *   nohreflang  bool    skip hreflang on ZA-only pages
 */
function seo_head(array $o = []): void {
    global $SEO_MARKETS;

    $title = $o['title'] ?? 'Vehicle Auctions in South Africa';
    if (empty($o['title_raw']) && stripos($title, SEO_SITE_NAME) === false) {
        $title .= ' | ' . SEO_SITE_NAME;
    }
    $desc    = seo_text($o['description'] ?? 'Bid on bank-repossessed and quality used vehicles at live online auction. Cars, bakkies and SUVs from R20 000, with delivery across South Africa, Botswana, Zimbabwe and Namibia.');
    $path    = $o['canonical'] ?? seo_current_path();
    $canon   = seo_url($path);
    $image   = $o['image'] ?? SEO_OG_IMAGE;
    $noindex = !empty($o['noindex']);
    $ogType  = $o['type'] ?? 'website';
    ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= seo_attr($title) ?></title>
    <meta name="description" content="<?= seo_attr($desc) ?>">
    <link rel="canonical" href="<?= seo_attr($canon) ?>">
<?php if ($noindex): ?>
    <meta name="robots" content="noindex, nofollow">
<?php else: ?>
    <meta name="robots" content="index, follow, max-image-preview:large, max-snippet:-1, max-video-preview:-1">
<?php endif; ?>
    <meta name="author" content="Momentum Auctions (Pty) Ltd">
<?php if (SEO_GSC_TOKEN): ?>
    <meta name="google-site-verification" content="<?= seo_attr(SEO_GSC_TOKEN) ?>">
<?php endif; ?>
<?php if (SEO_BING_TOKEN): ?>
    <meta name="msvalidate.01" content="<?= seo_attr(SEO_BING_TOKEN) ?>">
<?php endif; ?>
<?php if (!$noindex && empty($o['nohreflang'])):
        foreach ($SEO_MARKETS as $code => $_): ?>
    <link rel="alternate" hreflang="<?= $code ?>" href="<?= seo_attr($canon) ?>">
<?php   endforeach; ?>
    <link rel="alternate" hreflang="x-default" href="<?= seo_attr($canon) ?>">
<?php endif; ?>

    <!-- Geo -->
    <meta name="geo.region" content="ZA-GP">
    <meta name="geo.placename" content="Centurion, Gauteng, South Africa">
    <meta name="geo.position" content="-25.9564;28.1436">
    <meta name="ICBM" content="-25.9564, 28.1436">

    <!-- Open Graph -->
    <meta property="og:type" content="<?= seo_attr($ogType) ?>">
    <meta property="og:site_name" content="<?= seo_attr(SEO_SITE_NAME) ?>">
    <meta property="og:locale" content="en_ZA">
    <meta property="og:url" content="<?= seo_attr($canon) ?>">
    <meta property="og:title" content="<?= seo_attr($title) ?>">
    <meta property="og:description" content="<?= seo_attr($desc) ?>">
    <meta property="og:image" content="<?= seo_attr($image) ?>">
    <meta property="og:image:alt" content="<?= seo_attr($title) ?>">

    <!-- Twitter / X -->
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="<?= seo_attr($title) ?>">
    <meta name="twitter:description" content="<?= seo_attr($desc) ?>">
    <meta name="twitter:image" content="<?= seo_attr($image) ?>">

    <link rel="icon" href="<?= seo_attr(seo_url('logo.png')) ?>" type="image/png">
    <link rel="apple-touch-icon" href="<?= seo_attr(seo_url('logo.png')) ?>">

    <!-- Speed: warm up the third-party origins we actually use -->
    <link rel="preconnect" href="https://cdnjs.cloudflare.com" crossorigin>
    <link rel="dns-prefetch" href="https://cdnjs.cloudflare.com">
<?php if (SEO_GA4_ID || SEO_GOOGLE_ADS_ID): ?>
    <link rel="preconnect" href="https://www.googletagmanager.com">
<?php endif;

    // Site-wide entity graph, once per page.
    seo_jsonld(seo_org_schema());
    seo_jsonld(seo_website_schema());
    foreach (($o['schema'] ?? []) as $block) {
        if (is_array($block) && $block) seo_jsonld($block);
    }
    seo_analytics();
}

/**
 * GA4 + Google Ads global tag. Safe no-op until the IDs above are set.
 * Called automatically by seo_head().
 */
function seo_analytics(): void {
    $ids = array_values(array_filter([SEO_GA4_ID, SEO_GOOGLE_ADS_ID]));
    if (!$ids) return;
    ?>
<!-- Google tag (gtag.js) -->
<script async src="https://www.googletagmanager.com/gtag/js?id=<?= seo_attr($ids[0]) ?>"></script>
<script>
  window.dataLayer = window.dataLayer || [];
  function gtag(){dataLayer.push(arguments);}
  gtag('js', new Date());
<?php foreach ($ids as $id): ?>
  gtag('config', '<?= seo_attr($id) ?>');
<?php endforeach; ?>
</script>
<?php
}

/**
 * Fire a Google Ads conversion. Call on the *success* branch only —
 * after registration completes, after a bid is accepted, after a
 * purchase request is submitted. Mirrors the event into GA4 too.
 *
 *   seo_ads_conversion('AbC-D_efGh', 0, 'ZAR', 'sign_up');
 */
function seo_ads_conversion(string $label, float $value = 0, string $currency = 'ZAR', string $ga4Event = ''): void {
    if (!SEO_GOOGLE_ADS_ID && !SEO_GA4_ID) return;
    ?>
<script>
  window.dataLayer = window.dataLayer || [];
  function gtag(){dataLayer.push(arguments);}
<?php if (SEO_GOOGLE_ADS_ID && $label): ?>
  gtag('event', 'conversion', {
    'send_to': '<?= seo_attr(SEO_GOOGLE_ADS_ID . '/' . $label) ?>',
    'value': <?= (float)$value ?>,
    'currency': '<?= seo_attr($currency) ?>'
  });
<?php endif; ?>
<?php if (SEO_GA4_ID && $ga4Event): ?>
  gtag('event', '<?= seo_attr($ga4Event) ?>', {
    'value': <?= (float)$value ?>,
    'currency': '<?= seo_attr($currency) ?>'
  });
<?php endif; ?>
</script>
<?php
}
