<?php
/**
 * Router for PHP's built-in web server (local preview without Apache):
 *   php -S localhost:8090 router.php
 * Mirrors .htaccess: private folders, dotfiles, data files and scripts in uploads are never served.
 */
$path = rawurldecode((string) (parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/'));

$private = '~^/(includes|database|scripts|storage|deploy)(/|$)'  // private folders
    . '|/\.(?!well-known/)'                                       // dotfiles, except /.well-known/
    . '|\.(sql|md|log|bak|ini|env|ps1)$|/error_log$'             // data and log files
    . '|^/uploads/.*\.(php|phtml|phar)$~i';                       // scripts inside uploads
if (preg_match($private, $path)) {
    http_response_code(404);
    echo 'Not found';
    return true;
}

// Mirrors the sitemap rewrite in .htaccess: /sitemap.xml.
if ($path === '/sitemap.xml') {
    require __DIR__ . '/sitemap.php';
    return true;
}

// Mirrors the old-Momentum-address rules in .htaccess.
$legacy = [
    '/upcoming-auctions.php' => '/auctions.php',
    '/sold_auctions.php' => '/sold.php',
    '/preauction.php' => '/pre-auction.php',
    '/buy_now.php' => '/pre-auction.php',
    '/financing.php' => '/in-house-finance.php',
    '/user_dashboard.php' => '/account.php',
    '/bids.php' => '/account.php',
    '/faq.php' => '/how-it-works.php',
    '/auction-guide.php' => '/how-it-works.php',
    '/team.php' => '/about.php',
    '/search-filter.php' => '/inventory.php',
    '/tag.php' => '/guides',
    '/feed.php' => '/guides',
    '/news-sitemap.php' => '/sitemap.xml',
    '/admin_dashboard.php' => '/admin/',
    '/admin_email_centre.php' => '/admin/',
    '/manage_auction.php' => '/admin/',
    '/edit_auction.php' => '/admin/',
    '/users.php' => '/admin/',
    '/verify_otp.php' => '/login.php',
    '/verify.php' => '/login.php',
    '/auth0_callback.php' => '/login.php',
    '/callback.php' => '/login.php',
];
if (isset($legacy[$path])) {
    header('Location: ' . $legacy[$path], true, 301);
    return true;
}
if ($path === '/news-post.php' && preg_match('~^[a-z0-9-]+$~', (string) ($_GET['slug'] ?? ''))) {
    header('Location: /guides/' . $_GET['slug'], true, 301);
    return true;
}
if (preg_match('~^/(api|auth|get_latest_bid|get_ticker|live_ticker|place_bid|refresh_all_auctions|set_all_auctions_time|serve_pop|process_[a-z_]+)\.php$~', $path)) {
    http_response_code(410);
    echo 'Gone';
    return true;
}
if (preg_match('~^/auctions-in/([a-z0-9-]+)/?$~', $path, $m)) {
    $_GET['r'] = $m[1];
    require __DIR__ . '/region.php';
    return true;
}

// Mirrors the buying-guide rewrites in .htaccess: /guides and /guides/<slug>.
if (preg_match('~^/guides/?$~', $path)) {
    require __DIR__ . '/guides.php';
    return true;
}
if (preg_match('~^/guides/([a-z0-9-]+)/?$~', $path, $m)) {
    $_GET['slug'] = $m[1];
    require __DIR__ . '/guide.php';
    return true;
}

// Mirrors the TikTok domain check rewrite in .htaccess: /tiktokXXXX.txt.
if (preg_match('~^/(tiktok[A-Za-z0-9]+\.txt)$~', $path, $m) && !is_file(__DIR__ . $path)) {
    $_GET['file'] = $m[1];
    require __DIR__ . '/tiktok-verify.php';
    return true;
}

// Mirrors the area and budget rewrites in .htaccess: /for-sale, /for-sale/bakkies, /for-sale/bakkies/polokwane.
if (preg_match('~^/for-sale(?:/([a-z]+))?(?:/([a-z0-9-]+))?/?$~', $path, $m)) {
    $_GET['type'] = $m[1] ?? '';
    $_GET['place'] = $m[2] ?? '';
    require __DIR__ . '/for-sale.php';
    return true;
}

// Mirrors the make/model rewrite in .htaccess: /make/toyota, /make/toyota/hilux.
if (preg_match('~^/make/([A-Za-z0-9-]+)(?:/([A-Za-z0-9-]+))?/?$~', $path, $m)) {
    $_GET['make'] = $m[1];
    if (isset($m[2])) {
        $_GET['model'] = $m[2];
    }
    require __DIR__ . '/make.php';
    return true;
}

$target = __DIR__ . $path;
if ($path === '/' || is_file($target) || is_file(rtrim($target, '/') . '/index.php')) {
    return false;
}

http_response_code(404);
if (is_file(__DIR__ . '/404.php')) {
    require __DIR__ . '/404.php';
} else {
    echo 'Not found';
}
return true;
