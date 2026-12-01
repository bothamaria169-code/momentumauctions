<?php
/**
 * Sends the weekly vehicles email to everybody on the mailing list: the lots open for
 * bidding, closing soonest first, each with its photo, price and a "View & bid" button.
 *
 *   php scripts/send_weekly_newsletter.php
 *   php scripts/send_weekly_newsletter.php --pretend   (says what would go out, sends nothing)
 *   php scripts/send_weekly_newsletter.php --force     (sends again in a week that already had one)
 *   php scripts/send_weekly_newsletter.php --site=https://momentumauctions.co.za
 *
 * In cPanel → Cron Jobs, once a week — Monday 08:00 here:
 *
 *   0 8 * * 1  cd /home/momentumauctions/public_html && /usr/local/bin/php scripts/send_weekly_newsletter.php >> storage/logs/newsletter.log 2>&1
 *
 * It only sends once per week (Monday to Sunday) however often it runs, and nothing is
 * stamped while email is switched off, so the next run tries again.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit('Run this from the command line.');
}

$args = array_slice($argv, 1);
$pretend = in_array('--pretend', $args, true);
$force = in_array('--force', $args, true);
$site = 'https://momentumauctions.co.za';
foreach ($args as $arg) {
    if (str_starts_with($arg, '--site=')) {
        $site = rtrim(substr($arg, 7), '/');
    }
}

// From the command line there is no web request, so the links in the email would point at
// "localhost". Tell absolute_url() which site this is.
$parts = parse_url($site);
$_SERVER['HTTP_HOST'] = ($parts['host'] ?? 'momentumauctions.co.za') . (isset($parts['port']) ? ':' . $parts['port'] : '');
$_SERVER['HTTPS'] = ($parts['scheme'] ?? 'https') === 'https' ? 'on' : 'off';

require_once dirname(__DIR__) . '/config.php';

if (!has_tables('newsletter_subscribers', 'settings')) {
    exit('The newsletter tables are not there yet. Run php scripts/migrate.php first.' . PHP_EOL);
}

['lots' => $lots, 'total' => $total] = newsletter_weekly_lots();
echo date('Y-m-d H:i'), ' — ', $total, ' lots open, ', newsletter_count(), ' people on the list.', PHP_EOL;

if ($pretend) {
    echo 'Subject: ', newsletter_weekly_subject($total), PHP_EOL;
    foreach ($lots as $lot) {
        echo '  - ', vehicle_title($lot), ' (closes ', $lot['auction_ends_at'], ')', PHP_EOL;
    }
    echo newsletter_weekly_sent_this_week() ? 'This week\'s email has already gone out.' : 'Not sent this week yet.', PHP_EOL;
    exit(0);
}

$result = newsletter_send_weekly(null, $force);
echo match ($result['status']) {
    'sent'     => sprintf('Sent to %d, failed %d.', $result['sent'], $result['failed']),
    'already'  => 'Already sent this week — nothing to do. Use --force to send again.',
    'empty'    => 'No lots are open for bidding, so nothing was sent.',
    'mail_off' => 'Email is switched off or not set up (Admin → Email), so nothing was sent.',
    default    => $result['status'],
}, PHP_EOL;
