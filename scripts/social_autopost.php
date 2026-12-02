<?php
/**
 * Posts to the connected social accounts (Facebook Page, Instagram, Telegram).
 *
 *   php scripts/social_autopost.php --schedule       whatever SOCIAL_SCHEDULE has due now (for cron)
 *   php scripts/social_autopost.php                  lot of the day, now
 *   php scripts/social_autopost.php --kind=closing   closing-soon roundup, now
 *   php scripts/social_autopost.php --pretend        says what it would post, posts nothing
 *   php scripts/social_autopost.php --site=https://momentumauctions.co.za
 *
 * In cPanel → Cron Jobs, one line, every 5 minutes (it also runs the jobs queued from the admin):
 *
 *   0,5,10,15,20,25,30,35,40,45,50,55 * * * *  cd /home/momentumauctions/public_html && mkdir -p storage/logs && /usr/local/bin/php scripts/social_autopost.php --schedule >> storage/logs/social.log 2>&1
 *
 * The times live in SOCIAL_SCHEDULE (includes/social.php) in Johannesburg time, so the
 * server's own clock does not matter, and each slot posts once a day. Platforms are
 * connected and switched on in Admin → Social media.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit('Run this from the command line.');
}

$args = array_slice($argv, 1);
$pretend = in_array('--pretend', $args, true);
$kind = 'lot';
$site = 'https://momentumauctions.co.za';
foreach ($args as $arg) {
    if (str_starts_with($arg, '--kind=')) {
        $kind = substr($arg, 7) === 'closing' ? 'closing' : 'lot';
    }
    if (str_starts_with($arg, '--site=')) {
        $site = rtrim(substr($arg, 7), '/');
    }
}

// No web request from cron, so tell absolute_url() which site the links are for.
$parts = parse_url($site);
$_SERVER['HTTP_HOST'] = ($parts['host'] ?? 'momentumauctions.co.za') . (isset($parts['port']) ? ':' . $parts['port'] : '');
$_SERVER['HTTPS'] = ($parts['scheme'] ?? 'https') === 'https' ? 'on' : 'off';

require_once dirname(__DIR__) . '/config.php';

if (!has_tables('social_posts', 'settings')) {
    exit('The social_posts table is not there yet. Run the database update first.' . PHP_EOL);
}

$schedule = in_array('--schedule', $args, true);
// Whatever the office queued in the admin (buttons that would time out a web page): includes/jobs.php.
$runJobs = static function () use ($pretend): void {
    foreach ($pretend ? [] : jobs_run(600) as $line) {
        echo date('Y-m-d H:i'), ' — job ', $line, PHP_EOL;
    }
};

if ($schedule) {
    @file_put_contents(jobs_dir() . '/cron.seen', (string) time());   // shown in the admin's job box
    // One copy at a time: a run still busy (a video, a dealer website) is left to finish, so runs
    // never pile up and use the hosting account's PHP processes (which shows visitors a 503).
    $lock = fopen(jobs_dir() . '/cron.lock', 'c');
    if (!$pretend && (!$lock || !flock($lock, LOCK_EX | LOCK_NB))) {
        exit;
    }
    // Dealer feeds: once a night after 02:00 (dealer_sync_nightly).
    if (!$pretend && ($dealers = dealer_sync_nightly()) !== null) {
        foreach ($dealers as $name => $what) {
            echo date('Y-m-d H:i'), ' — dealer sync ', $name, ': ', $what, PHP_EOL;
        }
    }
    // The same vehicle listed twice: removed automatically, once an hour (vehicle_duplicates_maybe).
    if (!$pretend && ($removed = vehicle_duplicates_maybe())) {
        echo date('Y-m-d H:i'), ' — duplicates: ', $removed, ' removed', PHP_EOL;
    }
    // Auction autopilot: the next auction opens when this one closes, unsold lots go to Pre-Auction, then relist.
    if (!$pretend) {
        foreach (autopilot_run(true) as $line) {
            echo date('Y-m-d H:i'), ' — autopilot: ', $line, PHP_EOL;
        }
    }
    // "Your lot closes soon" and "How was it?" emails to buyers (includes/buyer-messages.php).
    if (!$pretend) {
        $messages = buyer_messages_run();
        if (($messages['first_bid'] ?? 0) > 0) {
            echo date('Y-m-d H:i'), ' — first-bid notes: ', $messages['first_bid'], PHP_EOL;
        }
        if ($messages['closing'] + $messages['review'] + ($messages['registration'] ?? 0) > 0) {
            echo date('Y-m-d H:i'), ' — buyer messages: ', $messages['closing'], ' closing reminder(s), ', $messages['review'], ' review request(s), ',
                $messages['registration'] ?? 0, ' registration reminder(s)', PHP_EOL;
        }
    }
    // Pre-Auction: unpaid commitment invoices lapse after 3 days (buyer and office told); POPIA: old client
    // documents deleted and refund account numbers masked once a day (includes/buy-now.php).
    if (!$pretend) {
        try {
            if (($expired = buynow_expire_run()) > 0) {
                echo date('Y-m-d H:i'), ' — Pre-Auction invoices expired: ', $expired, PHP_EOL;
            }
            $clean = popia_cleanup_run();
            if ($clean['documents'] + $clean['refunds'] > 0) {
                echo date('Y-m-d H:i'), ' — POPIA clean-up: ', $clean['documents'], ' document(s) deleted, ', $clean['refunds'], ' refund account number(s) masked', PHP_EOL;
            }
        } catch (Throwable $e) {
            echo date('Y-m-d H:i'), ' — Pre-Auction / POPIA: ', $e->getMessage(), PHP_EOL;
        }
    }
    // Careers: leads whose buyer has paid the registration deposit count straight away, so the
    // candidate's "successful lead" and "interview earned" emails go out without anyone opening a page.
    if (!$pretend && function_exists('career_auto_confirm')) {
        try {
            career_auto_confirm();
        } catch (Throwable $e) {
            echo date('Y-m-d H:i'), ' — careers: ', $e->getMessage(), PHP_EOL;
        }
    }
    // The buying guides ride on the same cron: Tuesday and Friday mornings (articles_maybe_auto).
    if (!$pretend && ($guide = articles_maybe_auto()) !== null) {
        echo date('Y-m-d H:i'), ' — guides: ', $guide, PHP_EOL;
    }

    if (($weekly = social_run_weekly(null, $pretend)) !== null) {
        echo date('Y-m-d H:i'), ' — weekly ', $weekly['kind'], ' (', $weekly['slot'], ')', PHP_EOL;
        foreach ($weekly['report'] as $platform => $what) {
            echo '  ', str_pad($platform, 10), ' ', $what, PHP_EOL;
        }
    }
    $run = social_run_schedule($pretend);
    if ($run === null) {
        $runJobs();
        exit;   // nothing due: stay quiet so the log only shows real posts and jobs
    }
    $kind = $run['kind'];
    $report = $run['report'];
    echo date('Y-m-d H:i'), ' — ', $run['slot'], ' slot, ';
} else {
    $report = social_run($kind, null, false, $pretend);
    echo date('Y-m-d H:i'), ' — ';
}
echo ['closing' => 'closing-soon roundup', 'article' => 'article', 'promo' => 'promo picture'][$kind] ?? 'lot of the day', $pretend ? ' (pretend)' : '', PHP_EOL;
foreach ($report as $platform => $what) {
    echo '  ', str_pad($platform, 10), ' ', $what, PHP_EOL;
}
if ($schedule) {
    $runJobs();
}
