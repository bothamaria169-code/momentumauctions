<?php
/**
 * Public page header. A page may set before including:
 *   $page_title, $page_description, $page_image, $active_nav, $body_class,
 *   $show_ticker (live bid ticker under the header),
 *   $page_schema (schema.org JSON-LD blocks, so the page can earn a rich result),
 *   $page_canonical (the address this page should be indexed under)
 */
close_expired_auctions();
require_once APP_ROOT . '/includes/traffic.php';
traffic_log(basename((string) ($_SERVER['SCRIPT_NAME'] ?? '')) === 'vehicle.php' && isset($v) && is_array($v) ? $v : null);   // Admin → Traffic
autopilot_run();          // the next weekly auction opens as soon as this one closes (at most once a minute)
buyer_messages_maybe();   // closing reminders and review requests, if the cron has not sent them

$user = current_user();
$full_title = isset($page_title) ? $page_title . ' | ' . SITE_NAME : SITE_NAME . ' | Vehicle, Truck & Equipment Auctions in South Africa';
$page_description ??= 'Momentum Auctions: weekly online auctions of vehicles, trucks and equipment released by financial institutions. Pre-Auction Cash Deals, in-house finance, free delivery in South Africa and delivery across SADC.';
$active_nav ??= '';
$messages = announcements();

$nav = [
    'home'      => ['Home', url('index.php')],
    'auctions'  => ['Auctions', url('auctions.php')],
    'inventory' => ['Stock', url('inventory.php')],
    'sold'      => ['Sold', url('sold.php')],
    'how'       => ['How to Bid', url('how-it-works.php')],
    'pre-auction' => ['Cash Deals', url('pre-auction.php')],
    'finance'   => ['Finance', url('in-house-finance.php')],
    'news'      => ['News', url('news.php')],
    'about'     => ['About', url('about.php')],
    'careers'   => ['Careers', url('careers.php')],
    'contact'   => ['Contact', url('contact.php')],
];

$flash_icons = ['success' => 'fa-circle-check', 'error' => 'fa-circle-exclamation', 'info' => 'fa-circle-info'];
$flashes = array_filter(['success' => flash('success'), 'error' => flash('error'), 'info' => flash('info')]);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($full_title) ?></title>
<meta name="description" content="<?= e($page_description) ?>">
<meta name="theme-color" content="#0d1270">
<?php if (site_noindex() || !empty($page_robots)): ?>
<meta name="robots" content="noindex, nofollow">
<?php endif; ?>
<meta name="csrf-token" content="<?= e(csrf_token()) ?>">
<meta property="og:site_name" content="<?= e(SITE_NAME) ?>">
<meta property="og:title" content="<?= e($full_title) ?>">
<meta property="og:description" content="<?= e($page_description) ?>">
<?php if (!empty($page_image)): ?>
<meta property="og:image" content="<?= e($page_image) ?>">
<?php endif; ?>
<meta property="og:type" content="website">
<meta property="og:url" content="<?= e($page_canonical ?? absolute_link(current_path())) ?>">
<meta name="twitter:card" content="<?= !empty($page_image) ? 'summary_large_image' : 'summary' ?>">
<link rel="canonical" href="<?= e($page_canonical ?? absolute_link(current_path())) ?>">
<?php if (!empty($page_schema)): ?>
<?= is_array($page_schema) ? implode("\n", $page_schema) : $page_schema ?>

<?php endif; ?>
<?= marketing_head_tags() ?>
<link rel="icon" href="<?= asset('img/favicon.ico') ?>" sizes="any">
<link rel="icon" type="image/png" sizes="32x32" href="<?= asset('img/favicon-32.png') ?>">
<link rel="apple-touch-icon" href="<?= asset('img/apple-touch-icon.png') ?>">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Montserrat:wght@600;700;800&family=Inter:wght@400;500;600;700&display=swap">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" referrerpolicy="no-referrer">
<link rel="stylesheet" href="<?= asset('css/style.css') ?>">
<link rel="stylesheet" href="<?= asset('css/momentum.css') ?>">
<link rel="stylesheet" href="<?= asset('css/momentum-layout.css') ?>">
</head>
<body class="<?= e($body_class ?? '') ?>" data-base="<?= e(BASE_PATH) ?>" data-logged-in="<?= $user ? '1' : '0' ?>" data-server-time="<?= time() * 1000 ?>">
<a class="skip-link" href="#main">Skip to content</a>

<div class="announce-bar">
    <div class="container announce-inner">
        <div class="announce-viewport">
            <div class="announce-track">
                <?php foreach (array_merge($messages, $messages) as $i => $message): ?>
                    <span<?= $i >= count($messages) ? ' aria-hidden="true"' : '' ?>><?= e($message) ?></span>
                <?php endforeach; ?>
            </div>
        </div>
        <div class="announce-contact">
            <a href="tel:<?= e(COMPANY_PHONE_INTL) ?>"><i class="fa-solid fa-phone"></i> <?= e(COMPANY_PHONE) ?></a>
            <a href="mailto:<?= e(company_email()) ?>"><i class="fa-solid fa-envelope"></i> <?= e(company_email()) ?></a>
            <a href="<?= e(COMPANY_FACEBOOK) ?>" target="_blank" rel="noopener" aria-label="<?= e(SITE_NAME) ?> on Facebook"><i class="fa-brands fa-facebook-f"></i></a>
        </div>
    </div>
</div>

<header class="site-header" id="siteHeader">
    <div class="header-top">
    <div class="container header-inner">
        <a href="<?= url('index.php') ?>" class="brand" aria-label="<?= e(SITE_NAME) ?> home">
            <img src="<?= asset('img/momentum-logo.png') ?>" alt="<?= e(SITE_NAME) ?>" width="142" height="50">
        </a>
        <a class="header-help" href="tel:<?= e(COMPANY_PHONE_INTL) ?>">
            <i class="fa-solid fa-headset"></i>
            <span><small>Need help? Talk to an expert</small><strong><?= e(COMPANY_PHONE) ?></strong></span>
        </a>
        <button class="nav-toggle" type="button" aria-controls="mainNav" aria-expanded="false" aria-label="Open menu"><i class="fa-solid fa-bars"></i></button>
        <div class="header-actions">
            <?php if ($user): ?>
                <?php if ($user['role'] === 'admin'): ?>
                    <a class="btn btn-dark btn-sm" href="<?= url('admin/index.php') ?>"><i class="fa-solid fa-gauge"></i> Admin</a>
                <?php endif; ?>
                <a class="user-chip" href="<?= url('account.php') ?>" title="My account"><i class="fa-solid fa-user"></i> <?= e($user['bidder_number'] ?: $user['first_name']) ?></a>
                <form method="post" action="<?= url('logout.php') ?>" class="inline-form">
                    <?= csrf_field() ?>
                    <button class="btn btn-outline btn-sm" type="submit">Log out</button>
                </form>
            <?php else: ?>
                <a class="btn btn-outline btn-sm" href="<?= url('login.php') ?>">Login</a>
                <a class="btn btn-brand btn-sm" href="<?= url('register.php') ?>">Register to bid</a>
            <?php endif; ?>
        </div>
    </div>
    </div>
    <div class="header-bar">
        <nav class="container main-nav" id="mainNav" aria-label="Main">
            <?php foreach ($nav as $key => [$label, $href]): ?>
                <a href="<?= e($href) ?>"<?= $active_nav === $key ? ' class="active" aria-current="page"' : '' ?>><?= e($label) ?></a>
            <?php endforeach; ?>
        </nav>
    </div>
</header>

<?php if (!empty($show_ticker)):
    $ticker = ticker_items();
    if ($ticker): ?>
<div class="live-ticker" aria-label="Live auction activity">
    <a class="ticker-label" href="<?= url('auctions.php') ?>">
        <span class="ticker-live"><span class="pulse-dot"></span> Live</span>
        <span class="ticker-count"><?php $tickerOpen = (int) site_stats()['open_lots']; ?><?= number_format($tickerOpen) ?> lot<?= $tickerOpen === 1 ? '' : 's' ?> open</span>
    </a>
    <div class="ticker-viewport">
        <div class="ticker-track">
            <?php foreach (array_merge($ticker, $ticker) as $i => $item): ?>
                <a class="ticker-item is-<?= e($item['kind']) ?>" href="<?= e($item['url']) ?>"<?= $i >= count($ticker) ? ' aria-hidden="true" tabindex="-1"' : '' ?>>
                    <span class="ticker-media">
                        <img class="ticker-thumb" src="<?= e($item['image']) ?>" alt="" width="84" height="63" loading="lazy">
                        <?php if (($item['lot'] ?? '') !== ''): ?><span class="ticker-lot">Lot <?= e($item['lot']) ?></span><?php endif; ?>
                    </span>
                    <span class="ticker-body">
                        <span class="ticker-who"><i class="fa-solid <?= ['bid' => 'fa-gavel', 'hot' => 'fa-fire'][$item['kind']] ?? 'fa-tag' ?>"></i> <?= e($item['label']) ?></span>
                        <span class="ticker-title"><?= e($item['title']) ?></span>
                        <span class="ticker-foot">
                            <span class="ticker-amount"><?= e($item['amount']) ?></span>
                            <?php if ($item['ends'] !== ''): ?>
                                <span class="ticker-meta"><i class="fa-regular fa-clock"></i> <span data-ends="<?= e($item['ends']) ?>"><?= e($item['meta']) ?></span></span>
                            <?php else: ?>
                                <span class="ticker-meta"><?= e($item['meta']) ?></span>
                            <?php endif; ?>
                        </span>
                    </span>
                </a>
            <?php endforeach; ?>
        </div>
    </div>
    <a class="ticker-cta" href="<?= url('auctions.php') ?>">View all <i class="fa-solid fa-arrow-right"></i></a>
</div>
<?php endif; endif; ?>

<?php if ($flashes): ?>
<div class="flash-stack" role="status">
    <?php foreach ($flashes as $type => $message): ?>
        <div class="flash flash-<?= e($type) ?>"><i class="fa-solid <?= $flash_icons[$type] ?>"></i><span><?= e($message) ?></span></div>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<main id="main">
