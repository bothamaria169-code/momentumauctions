<?php
/**
 * Sends the vehicle alerts: one email to each person whose make, model or budget has
 * turned up in the stock since we last wrote to them.
 *
 *   php scripts/send_alerts.php
 *   php scripts/send_alerts.php --pretend     (says what would go out, sends nothing)
 *
 * Run it from a cron job after the stock has been loaded — once a day is plenty, and
 * straight after scripts/import_partner.php is the natural place:
 *
 *   0 7 * * *  cd /home/you/public_html && php scripts/send_alerts.php >> storage/logs/alerts.log 2>&1
 *
 * Nothing is marked as sent until the mail server has taken the message, so a run that
 * happens while email is switched off is safe to repeat.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit('Run this from the command line.');
}

require_once dirname(__DIR__) . '/config.php';

$pretend = in_array('--pretend', array_slice($argv, 1), true);

if (!has_tables('vehicle_alerts')) {
    exit('The vehicle_alerts table is not there yet. Run php scripts/migrate.php first.' . PHP_EOL);
}

$mailOff = !$pretend && !mail_ready();
if ($mailOff) {
    // Not an error: the pass still runs, every message is written to the email log as
    // skipped, and nobody's alerts are stamped, so nothing is lost.
    echo 'Note: email is switched off or not set up (Admin → Email), so nothing will actually be sent.', PHP_EOL;
}

$started = microtime(true);
$stats = vehicle_alerts_run($pretend);

printf('%s %d person(s) waiting, %d email(s)%s with %d lot(s), %d had nothing new, %d failed (%.1fs)%s',
    $pretend ? 'Pretend run:' : 'Sent:',
    $stats['people'],
    $stats['sent'],
    $pretend ? ' to send' : '',
    $stats['lots'],
    $stats['quiet'],
    $stats['failed'],
    microtime(true) - $started,
    PHP_EOL);

// While email is switched off every message is refused on purpose, so that is not a
// failure worth waking anybody up over.
exit($stats['failed'] > 0 && !$mailOff ? 1 : 0);
