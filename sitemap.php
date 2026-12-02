<?php
/**
 * sitemap.xml — every page worth indexing, built from the database each time it is asked for.
 * Reachable as /sitemap.xml through the rewrite in .htaccess, and as /sitemap.php.
 */
require_once __DIR__ . '/config.php';

header('Content-Type: application/xml; charset=utf-8');
header('Cache-Control: public, max-age=3600');

$urls = [];
$add = static function (string $path, string $changefreq, string $priority, ?string $modified = null) use (&$urls): void {
    $urls[] = [
        'loc'        => absolute_link($path),
        'changefreq' => $changefreq,
        'priority'   => $priority,
        'lastmod'    => $modified ? date('Y-m-d', strtotime($modified)) : null,
    ];
};

$add('', 'daily', '1.0');
foreach (['inventory.php' => ['daily', '0.9'], 'auctions.php' => ['daily', '0.9'], 'closing-soon.php' => ['daily', '0.8'], 'sold.php' => ['weekly', '0.7'],
          'alerts.php' => ['monthly', '0.5'],
          'news.php' => ['daily', '0.6'], 'testimonials.php' => ['weekly', '0.5'],
          'how-it-works.php' => ['monthly', '0.6'], 'live-auction.php' => ['monthly', '0.6'],
          'buy-from-south-africa.php' => ['monthly', '0.6'],
          'pre-auction.php' => ['monthly', '0.7'], 'in-house-finance.php' => ['monthly', '0.7'],
          'bidder-number.php' => ['monthly', '0.6'],
          'about.php' => ['monthly', '0.4'], 'careers.php' => ['weekly', '0.5'], 'contact.php' => ['monthly', '0.5'],
          'terms.php' => ['yearly', '0.2'], 'privacy.php' => ['yearly', '0.2'], 'vin-policy.php' => ['yearly', '0.3'], 'register.php' => ['monthly', '0.4']] as $path => [$freq, $priority]) {
    $add($path, $freq, $priority);
}

foreach (array_keys(CATEGORIES) as $category) {
    $add('inventory.php?category=' . $category, 'daily', '0.8');
}

// Area and budget pages: "bakkies for sale Polokwane", "cars under R100 000".
foreach (seo_all_pages() as [$seoUrl]) {
    $add($seoUrl, 'daily', '0.7');
}

// Region landing pages: /auctions-in/<slug> (brought across from the old Momentum site).
require_once __DIR__ . '/includes/regions.php';
foreach (array_keys(region_all()) as $regionSlug) {
    $add(url('auctions-in/' . $regionSlug), 'weekly', '0.7');
}

// Buying guides: written to rank for what buyers search, each with lots to bid on under it.
$add(url('guides'), 'weekly', '0.8');
foreach (articles_latest(500) as $guide) {
    $add(article_url($guide), 'monthly', '0.7');
}

// A page per make, and per model within a make. These are the pages that answer a search
// like "toyota hilux auction", so they are worth more to us than a filtered list.
try {
    $makes = db()->query("SELECT make, COUNT(*) n FROM vehicles
        WHERE make <> '' AND status NOT IN ('draft','withdrawn')
        GROUP BY make ORDER BY n DESC LIMIT 120")->fetchAll();
    foreach ($makes as $row) {
        $add(make_url($row['make']), 'daily', '0.75');
    }

    // Every model we have a page for: anything still for sale — including lots that
    // closed below their reserve and can be bought outright — plus anything sold, which
    // is a price reference worth indexing.
    $models = db()->query("SELECT make, model FROM vehicles
        WHERE make <> '' AND model <> '' AND status IN ('active','coming_soon','ended','sold')")->fetchAll();
    $seen = [];
    foreach ($models as $row) {
        $family = model_family($row['model']);
        if ($family === '') {
            continue;
        }
        $key = slugify($row['make']) . '/' . slugify($family);
        if (isset($seen[$key]) || count($seen) >= 600) {
            continue;
        }
        $seen[$key] = true;
        $add(make_url($row['make'], $family), 'daily', '0.7');
    }
    // The sold price guide, which has a page per make and per model — but only where we
    // have sold enough of them to publish a figure, the same rule the page itself keeps.
    $sold = !SHOW_SOLD_PRICES ? [] : db()->query("SELECT make, model FROM vehicles
        WHERE status = 'sold' AND sold_price > 0 AND make <> ''")->fetchAll();
    $guideMakes = [];
    $guideModels = [];
    foreach ($sold as $row) {
        $makeSlug = slugify((string) $row['make']);
        $guideMakes[$makeSlug] = ($guideMakes[$makeSlug] ?? 0) + 1;
        $family = model_family((string) $row['model']);
        if ($family !== '') {
            $key = $makeSlug . '/' . slugify($family);
            $guideModels[$key] = ($guideModels[$key] ?? 0) + 1;
        }
    }
    foreach ($guideMakes as $makeSlug => $count) {
        if ($count >= PRICE_GUIDE_MIN_SOLD) {
            $add('price-guide.php?make=' . $makeSlug, 'weekly', '0.65');
        }
    }
    foreach ($guideModels as $key => $count) {
        if ($count >= PRICE_GUIDE_MIN_SOLD) {
            [$makeSlug, $modelSlug] = explode('/', $key, 2);
            $add('price-guide.php?make=' . $makeSlug . '&model=' . $modelSlug, 'weekly', '0.6');
        }
    }
} catch (Throwable $e) {
    error_log('Sitemap could not list makes: ' . $e->getMessage());
}

try {
    foreach (db()->query("SELECT slug, ends_at FROM auction_events WHERE is_published = 1 ORDER BY ends_at DESC LIMIT 50") as $event) {
        $add('auction.php?slug=' . rawurlencode((string) $event['slug']), 'daily', '0.7', (string) $event['ends_at']);
    }
    foreach (db()->query("SELECT slug, updated_at FROM vehicles
        WHERE status IN ('active','coming_soon','ended','sold') ORDER BY updated_at DESC LIMIT 5000") as $vehicle) {
        $add('vehicle.php?slug=' . rawurlencode((string) $vehicle['slug']), 'daily', '0.8', (string) $vehicle['updated_at']);
    }
} catch (Throwable $e) {
    error_log('Sitemap could not read the database: ' . $e->getMessage());
}

echo '<?xml version="1.0" encoding="UTF-8"?>', "\n";
echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">', "\n";
foreach ($urls as $url) {
    echo '  <url><loc>', e($url['loc']), '</loc>',
        $url['lastmod'] ? '<lastmod>' . $url['lastmod'] . '</lastmod>' : '',
        '<changefreq>', $url['changefreq'], '</changefreq>',
        '<priority>', $url['priority'], "</priority></url>\n";
}
echo '</urlset>', "\n";
