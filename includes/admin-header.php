<?php
/**
 * Admin shell. Pages call require_admin() first, then set $admin_title, $admin_nav
 * and optionally $admin_actions (HTML for the top-right buttons) before including.
 */
close_expired_auctions();
if ($autopilotLog = autopilot_run()) {
    flash('info', 'Auction autopilot: ' . implode(' ', $autopilotLog));
}

$admin = current_user();
// The extra counts are asked for separately so that the admin still works before the
// database update has been run.
$admin_counts = db()->query("SELECT
        (SELECT COUNT(*) FROM enquiries WHERE status = 'new') AS enquiries,
        (SELECT COUNT(*) FROM vehicles WHERE status = 'ended') AS awaiting")->fetch();
$admin_counts['reviews'] = testimonials_pending();
$admin_counts['bank'] = bank_requests_pending();
$admin_counts['bidders'] = has_column('users', 'bidder_status')
    ? (int) db()->query("SELECT COUNT(*) FROM users WHERE bidder_status = 'pending'")->fetchColumn()
    : 0;
// The menu, kept short: the four desks used every day pinned on top, then seven sections of like
// with like. Keys are what each page sets as $admin_nav, so pages never need to know where they sit.
// A page's section also shows as a row of tabs above it, so its sister pages are one tap away.
$admin_pinned = ['today', 'enquiries', 'vehicles', 'biddesk'];
$fw = static fn(string $only) => function_exists('buynow_finance_waiting') ? buynow_finance_waiting($only) : 0;
$admin_sections = [
    'Daily' => ['fa-bolt', [
        'today'     => ['Today', 'fa-list-check', 'admin/today.php', today_badge()],
        'enquiries' => ['Inbox', 'fa-envelope', 'admin/enquiries.php', (int) $admin_counts['enquiries']],
    ]],
    'Stock' => ['fa-truck', [
        'vehicles'   => ['Vehicles & lots', 'fa-truck', 'admin/vehicles.php', (int) $admin_counts['awaiting']],
        'quickedit'  => ['Quick edit (bulk)', 'fa-table-list', 'admin/quick-edit.php', 0],
        'assist'     => ['Add stock', 'fa-camera', 'admin/stock-assist.php', 0],
        'pricecheck' => ['Approve new stock', 'fa-user-check', 'admin/price-check.php', price_check_pending_count()],
        'dealers'    => ['Dealer stock', 'fa-store', 'admin/dealers.php', function_exists('dealer_new_waiting') ? dealer_new_waiting() : 0],
        'writer'     => ['Descriptions', 'fa-wand-magic-sparkles', 'admin/descriptions.php', function_exists('writer_pending_count') ? writer_pending_count() : 0],
        'missing'    => ['Missing details', 'fa-clipboard-question', 'admin/missing-details.php', function_exists('missing_details_lots') ? count(missing_details_lots(true)) : 0],
        'duplicates' => ['Duplicates', 'fa-clone', 'admin/duplicates.php', 0],
        'group-cars-bakkies'    => ['Cars & Bakkies', 'fa-car-side', 'admin/vehicles.php?group=cars-bakkies', 0],
        'group-trucks-trailers' => ['Trucks & Trailers', 'fa-trailer', 'admin/vehicles.php?group=trucks-trailers', 0],
        'group-farm-heavy'      => ['Farm & Heavy', 'fa-tractor', 'admin/vehicles.php?group=farm-heavy', 0],
    ]],
    'Auctions' => ['fa-gavel', [
        'auctions' => ['Auction events', 'fa-calendar-days', 'admin/auctions.php', function_exists('autopilot_pending_count') ? autopilot_pending_count() : 0],
        'biddesk'  => ['Bid desk', 'fa-gavel', 'admin/bid-desk.php', 0],
        'bids'     => ['Bids', 'fa-list-ol', 'admin/bids.php', 0],
        'sold'     => ['Sold', 'fa-tag', 'admin/sold.php', 0],
        'viewings' => ['Viewings', 'fa-calendar-check', 'admin/viewings.php', function_exists('viewings_waiting') ? viewings_waiting() : 0],
        'assisted' => ['We bid for', 'fa-headset', 'admin/assisted-bidders.php', 0],
    ]],
    'Sales & money' => ['fa-wallet', [
        'finance'  => ['Finance', 'fa-handshake-angle', 'admin/finance.php?view=finance', $fw('finance')],
        'buynow'   => ['Cash Deal', 'fa-tag', 'admin/finance.php?view=buynow', $fw('buynow')],
        'appointments' => ['Codes & test drives', 'fa-key', 'admin/appointments.php', function_exists('appt_waiting') ? appt_waiting() : 0],
        'invoices' => ['Invoices', 'fa-file-invoice', 'admin/invoices.php', invoices_open()],
        'payments' => ['Payments', 'fa-receipt', 'admin/payments.php', payments_pending()],
        'refunds'  => ['Refunds', 'fa-rotate-left', 'admin/refunds.php', refunds_pending()],
        'bank'     => ['Banking requests', 'fa-building-columns', 'admin/bank-requests.php', (int) $admin_counts['bank']],
    ]],
    'Clients' => ['fa-users', [
        'client'        => ['Client file', 'fa-folder-open', 'admin/client.php', 0],
        'registrations' => ['Bidders', 'fa-id-card', 'admin/registrations.php', (int) $admin_counts['bidders']],
        'leads'         => ['Buyer database', 'fa-address-book', 'admin/leads.php', 0],
        'alerts'        => ['Vehicle alerts', 'fa-bell', 'admin/alerts.php', 0],
        'testimonials'  => ['Testimonials', 'fa-star', 'admin/testimonials.php', (int) $admin_counts['reviews']],
        'referrals'     => ['Bring a buyer', 'fa-user-plus', 'admin/referrals.php', function_exists('referrals_due') ? referrals_due() : 0],
    ]],
    'Marketing & website' => ['fa-bullhorn', [
        'traffic'       => ['Traffic', 'fa-chart-column', 'admin/traffic.php', 0],
        'social'        => ['Social media', 'fa-share-nodes', 'admin/social.php', 0],
        'promos'        => ['Promo pictures', 'fa-images', 'admin/social-promos.php', 0],
        'newsletter'    => ['Newsletter', 'fa-paper-plane', 'admin/newsletter.php', 0],
        'monthly'       => ['Monthly results', 'fa-trophy', 'admin/monthly-results.php', 0],
        'announcements' => ['Announcements', 'fa-bullhorn', 'admin/announcements.php', 0],
        'homepage'      => ['Home page figures', 'fa-house-chimney', 'admin/homepage.php', 0],
        'articles'      => ['Guides & news', 'fa-pen-nib', 'admin/articles.php', 0],
        'careers'       => ['Careers', 'fa-briefcase', 'admin/careers.php', function_exists('careers_waiting') ? careers_waiting() : 0],
    ]],
    'Settings & reports' => ['fa-gear', [
        'analytics' => ['Reports', 'fa-chart-line', 'admin/analytics.php', 0],
        'leadsources' => ['Lead sources', 'fa-route', 'admin/lead-sources.php', 0],
        'company'   => ['Company & banking', 'fa-landmark', 'admin/company.php', 0],
        'fees'      => ['Fees & terms', 'fa-scale-balanced', 'admin/fees.php', 0],
        'email'     => ['Email', 'fa-envelope-open-text', 'admin/email.php', 0],
        'marketing' => ['Tracking', 'fa-bullseye', 'admin/marketing.php', 0],
        'tools'     => ['Bulk tools', 'fa-toolbox', 'admin/tools.php', 0],
        'system'    => ['System check & database update', 'fa-stethoscope', 'admin/system.php', 0],
        'oldsite'   => ['Old site data', 'fa-clock-rotate-left', 'admin/old-site.php', 0],
    ]],
];
// Pages not in the menu: each is opened from its parent page, and lights up the parent's tab.
$admin_hidden = [
    'templates' => ['Email templates', 'admin/email-templates.php'],
    'news'      => ['Auto news', 'admin/news.php'],
    'csv'       => ['Spreadsheet import', 'admin/import-csv.php'],
    'closeout'  => ['Close out stock', 'admin/close-out.php'],
    'clearstock' => ['Clear the stock', 'admin/clear-stock.php'],
    'auctionhub' => ['Auction Hub stock', 'admin/auction-hub.php'],
    'dashboard' => ['Dashboard', 'admin/index.php'],
    'users'     => ['All accounts & staff', 'admin/users.php'],
    'buyermsgs' => ['Buyer messages', 'admin/buyer-messages.php'],
];
$admin_parent = ['templates' => 'email', 'news' => 'articles', 'csv' => 'tools', 'closeout' => 'tools', 'clearstock' => 'tools', 'dashboard' => 'analytics', 'users' => 'registrations', 'buyermsgs' => 'today'];
$admin_groups = array_map(static fn($s) => $s[1], $admin_sections);
$admin_menu = array_merge(...array_values($admin_groups));   // flat, for anything that looks a page up by key
$admin_nav ??= '';
$admin_nav = $admin_parent[$admin_nav] ?? $admin_nav;
$admin_here = '';   // the section the open page sits in
foreach ($admin_groups as $g => $items) { if (isset($items[$admin_nav])) { $admin_here = $g; break; } }
$admin_flash_icons = ['success' => 'fa-circle-check', 'error' => 'fa-circle-exclamation', 'info' => 'fa-circle-info'];
$admin_flashes = array_filter(['success' => flash('success'), 'error' => flash('error'), 'info' => flash('info')]);
?>
<!DOCTYPE html>
<html lang="en-ZA">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="csrf-token" content="<?= e(csrf_token()) ?>">
<title><?= e(($admin_title ?? 'Admin') . ' | ' . SITE_NAME . ' Admin') ?></title>
<link rel="icon" href="<?= asset('img/favicon.ico') ?>" sizes="any">
<link rel="icon" type="image/png" sizes="32x32" href="<?= asset('img/favicon-32.png') ?>">
<link rel="apple-touch-icon" href="<?= asset('img/apple-touch-icon.png') ?>">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Montserrat:wght@600;700;800&family=Inter:wght@400;500;600;700&display=swap">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" referrerpolicy="no-referrer">
<link rel="stylesheet" href="<?= asset('css/style.css') ?>">
<link rel="stylesheet" href="<?= asset('css/momentum.css') ?>">
</head>
<body class="admin-body" data-base="<?= e(BASE_PATH) ?>" data-logged-in="1" data-server-time="<?= time() * 1000 ?>">
<div class="admin-mobilebar">
    <img src="<?= asset('img/momentum-logo-white.png') ?>" alt="<?= e(SITE_NAME) ?>" width="97" height="34">
    <span class="amb-title"><?= e($admin_title ?? 'Admin') ?></span>
    <button type="button" data-admin-menu aria-expanded="false" aria-controls="adminNav" aria-label="Open the admin menu">
        <i class="fa-solid fa-bars"></i>
    </button>
</div>
<div class="admin-menu-backdrop" data-admin-menu-close></div>
<div class="admin-shell">
    <aside class="admin-sidebar" id="adminNav">
        <a class="brand" href="<?= url('admin/today.php') ?>"><img src="<?= asset('img/momentum-logo-white.png') ?>" alt="<?= e(SITE_NAME) ?>" width="131" height="46"></a>
        <nav class="admin-nav" aria-label="Admin">
            <div class="admin-pins">
                <?php foreach ($admin_pinned as $key): [$navLabel, $navIcon, $navPath, $navCount] = $admin_menu[$key]; ?>
                    <a href="<?= url($navPath) ?>" class="admin-pin<?= $admin_nav === $key ? ' active' : '' ?>"<?= $admin_nav === $key ? ' aria-current="page"' : '' ?>>
                        <i class="fa-solid <?= $navIcon ?>"></i><span><?= e($navLabel) ?></span>
                        <?php if ($navCount > 0): ?><b class="count"><?= $navCount > 99 ? '99+' : $navCount ?></b><?php endif; ?>
                    </a>
                <?php endforeach; ?>
            </div>
            <?php foreach ($admin_sections as $group => [$groupIcon, $items]):
                $items = array_diff_key($items, array_flip($admin_pinned));   // pinned ones are on top already
                if (!$items) { continue; }
                $here = $group === $admin_here;
                $waiting = array_sum(array_column($items, 3)); ?>
                <details class="admin-group" data-admin-group="<?= e($group) ?>"<?= $here ? ' open data-here' : '' ?>>
                    <summary>
                        <i class="fa-solid <?= $groupIcon ?> group-icon"></i>
                        <span><?= e($group) ?></span>
                        <?php if ($waiting > 0): ?><span class="count group-count"><?= $waiting > 99 ? '99+' : $waiting ?></span><?php endif; ?>
                        <i class="fa-solid fa-chevron-down"></i>
                    </summary>
                    <?php foreach ($items as $key => [$navLabel, $navIcon, $navPath, $navCount]): ?>
                        <a href="<?= url($navPath) ?>"<?= $admin_nav === $key ? ' class="active" aria-current="page"' : '' ?>>
                            <i class="fa-solid <?= $navIcon ?>"></i> <?= e($navLabel) ?>
                            <?php if ($navCount > 0): ?><span class="count"><?= $navCount ?></span><?php endif; ?>
                        </a>
                    <?php endforeach; ?>
                </details>
            <?php endforeach; ?>
        </nav>
        <div class="admin-sidebar-foot">
            <a href="<?= url('index.php') ?>" target="_blank" rel="noopener"><i class="fa-solid fa-arrow-up-right-from-square"></i> View website</a>
            <span>Signed in as <?= e($admin['first_name'] . ' ' . $admin['last_name']) ?></span>
            <form method="post" action="<?= url('logout.php') ?>" class="inline-form">
                <?= csrf_field() ?>
                <button type="submit"><i class="fa-solid fa-right-from-bracket"></i> Log out</button>
            </form>
        </div>
    </aside>
    <main class="admin-main">
        <form class="admin-search" method="get" action="<?= url('admin/search.php') ?>" role="search">
            <i class="fa-solid fa-magnifying-glass"></i>
            <input type="search" name="q" value="<?= e(($admin_nav ?? '') === 'search' ? (string) input('q') : '') ?>" placeholder="Find: name, cellphone, email, invoice no., Buyer's Code, bidder or stock no." aria-label="Search admin">
        </form>
        <div class="admin-topbar">
            <h1><?= e($admin_title ?? 'Admin') ?></h1>
            <?php if (!empty($admin_actions)): ?><div class="row"><?= $admin_actions ?></div><?php endif; ?>
        </div>
        <?php $admin_tabs = $admin_here !== '' && $admin_here !== 'Daily' ? $admin_groups[$admin_here] : [];
        // The stock-type views already have their own buttons on Vehicles & lots.
        $admin_tabs = array_filter($admin_tabs, static fn($k) => !str_starts_with((string) $k, 'group-') || $k === $admin_nav, ARRAY_FILTER_USE_KEY);
        // The hidden pages that belong to the open one, shown as small links under the tabs.
        $admin_subs = array_keys(array_filter($admin_parent, static fn($p) => $p === $admin_nav));
        if (count($admin_tabs) > 1): ?>
            <nav class="admin-tabs" aria-label="<?= e($admin_here) ?>">
                <?php foreach ($admin_tabs as $key => [$navLabel, $navIcon, $navPath, $navCount]): ?>
                    <a href="<?= url($navPath) ?>"<?= $admin_nav === $key ? ' class="active" aria-current="page"' : '' ?>><i class="fa-solid <?= $navIcon ?>"></i> <?= e($navLabel) ?><?php if ($navCount > 0): ?> <b><?= $navCount > 99 ? '99+' : $navCount ?></b><?php endif; ?></a>
                <?php endforeach; ?>
            </nav>
        <?php endif; ?>
        <?php if ($admin_subs && $admin_nav !== 'tools'): ?>
            <p class="admin-sublinks">Also here:
                <?php foreach ($admin_subs as $k): ?><a href="<?= url($admin_hidden[$k][1]) ?>"><?= e($admin_hidden[$k][0]) ?></a><?php endforeach; ?>
            </p>
        <?php endif; ?>
        <?php foreach ($admin_flashes as $type => $message): ?>
            <div class="flash flash-<?= e($type) ?>" style="margin-bottom:1rem"><i class="fa-solid <?= $admin_flash_icons[$type] ?>"></i><span><?= e($message) ?></span></div>
        <?php endforeach; ?>
        <?php $admin_jobs = function_exists('jobs_recent') ? jobs_recent() : [];
        // Anything still waiting starts as soon as this page is sent (not only on the cron).
        if (array_filter($admin_jobs, static fn($j) => $j['status'] === 'queued')) { job_kick(); }
        $admin_cron = function_exists('jobs_cron_seen') ? jobs_cron_seen() : null; ?>
        <?php if ($admin_jobs): ?>
            <div class="admin-card job-box" style="margin-bottom:1rem;padding:.8rem 1rem">
                <strong style="font-size:.9rem"><i class="fa-solid fa-gears"></i> Background jobs</strong>
                <span class="help" style="margin-left:.4rem">they start in the background — refresh to see progress · cron last ran: <?= $admin_cron ? e(format_datetime(date('Y-m-d H:i:s', $admin_cron), 'D H:i')) : 'not yet seen' ?></span>
                <ul style="list-style:none;margin:.5rem 0 0;padding:0;display:grid;gap:.35rem">
                    <?php foreach (array_slice($admin_jobs, 0, 6) as $job): ?>
                        <li style="display:flex;gap:.5rem;align-items:baseline;flex-wrap:wrap;font-size:.88rem">
                            <span class="status-tag <?= ['queued' => 'yellow', 'running' => 'navy', 'done' => 'green', 'failed' => 'red'][$job['status']] ?? '' ?>"><?= e(['queued' => 'waiting', 'running' => 'running…'][$job['status']] ?? $job['status']) ?></span>
                            <strong><?= e($job['label']) ?></strong>
                            <span class="help"><?= e($job['status'] === 'queued' ? 'queued ' . format_datetime($job['queued_at'], 'H:i') : ($job['status'] === 'running' ? 'started ' . format_datetime((string) $job['started_at'], 'H:i') : format_datetime((string) $job['finished_at'], 'H:i'))) ?></span>
                            <?php if ($job['result'] !== ''): ?><span><?= e(mb_substr($job['result'], 0, 300)) ?></span><?php endif; ?>
                            <?php if (!empty($job['link'])): ?><a href="<?= e($job['link']) ?>" class="btn btn-outline btn-sm" <?= str_starts_with($job['link'], 'http') ? 'target="_blank" rel="noopener"' : '' ?>>Open</a><?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>
