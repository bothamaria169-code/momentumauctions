<?php
/**
 * End-to-end self test. Checks the public pages, bidding, pre-auction, the finance
 * calculator, reviews, banking requests and that private files stay private.
 *
 *   php scripts/selftest.php                      (tests http://localhost:8090)
 *   php scripts/selftest.php https://momentumauctions.co.za
 *   php scripts/selftest.php https://momentumauctions.co.za --admin=you@example.com --password=secret
 *
 * It creates a throwaway bidder, places one bid and sends one of each kind of request,
 * then deletes everything it made. Safe to run against a live site, but it will leave a
 * line in your admin logs.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit('Run this from the command line.');
}

require_once dirname(__DIR__) . '/config.php';

$base = 'http://localhost:8090';
$adminEmail = '';
$adminPassword = '';
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('~^--admin=(.+)$~', $arg, $m)) {
        $adminEmail = $m[1];
    } elseif (preg_match('~^--password=(.+)$~', $arg, $m)) {
        $adminPassword = $m[1];
    } elseif (!str_starts_with($arg, '--')) {
        $base = $arg;
    }
}
$base = rtrim($base, '/');
// The tests that register a bidder, bid, send requests and save an alert clean up through this
// computer's database (db()), so they only run against a site on this computer. Pointed at the
// live site they would leave a test bidder and a real-looking bid on a live lot behind.
$host = strtolower((string) parse_url($base, PHP_URL_HOST));
$writes = in_array($host, ['localhost', '127.0.0.1', '::1'], true) || str_ends_with($host, '.localhost') || str_ends_with($host, '.test');

$pass = 0;
$failures = [];
$jars = [];

function jar(string $who): string
{
    global $jars;
    return $jars[$who] ??= sys_get_temp_dir() . '/momentum-selftest-' . $who . '-' . getmypid() . '.txt';
}

function req(string $who, string $url, array $post = null, bool $follow = true): array
{
    $handle = curl_init($url);
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => $follow,
        CURLOPT_COOKIEJAR      => jar($who),
        CURLOPT_COOKIEFILE     => jar($who),
        CURLOPT_TIMEOUT        => 60,
        CURLOPT_USERAGENT      => 'Momentum-SelfTest/1.0',
    ]);
    if ($post !== null) {
        curl_setopt($handle, CURLOPT_POST, true);
        curl_setopt($handle, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $body = (string) curl_exec($handle);
    $code = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    curl_close($handle);
    return [$code, $body];
}

function token(string $html): string
{
    return preg_match('~name="_token" value="([^"]+)"~', $html, $m) ? $m[1] : '';
}

function check(string $label, bool $ok, string $detail = ''): void
{
    global $pass, $failures;
    if ($ok) {
        $pass++;
        echo '  ok   ', $label, PHP_EOL;
        return;
    }
    $failures[] = $label;
    echo '  FAIL ', $label, $detail !== '' ? ' — ' . $detail : '', PHP_EOL;
}

function clean(string $html): bool
{
    foreach (['Fatal error', 'Parse error', 'Warning:', 'Notice:', 'Deprecated:', 'Uncaught'] as $bad) {
        if (str_contains($html, $bad)) {
            return false;
        }
    }
    return true;
}

echo 'Testing ', $base, PHP_EOL, PHP_EOL, 'Public pages', PHP_EOL;
$pages = ['/', '/inventory.php', '/inventory.php?category=car', '/inventory.php?category=bakkie',
    '/inventory.php?q=hilux', '/auctions.php', '/sold.php', '/testimonials.php', '/how-it-works.php',
    '/live-auction.php', '/pre-auction.php', '/in-house-finance.php', '/finance.php', '/about.php',
    '/contact.php', '/terms.php', '/login.php', '/register.php', '/news.php',
    '/newsletter.php', '/alerts.php', '/price-guide.php', '/bidder-number.php'];
foreach ($pages as $path) {
    [$code, $html] = req('guest', $base . $path);
    check($path, $code === 200 && clean($html), 'HTTP ' . $code);
}

echo 'Private files stay private', PHP_EOL;
foreach (['/includes/functions.php', '/includes/migrations.php', '/includes/news.php', '/includes/assisted-bidders.php',
          '/database/schema.sql', '/.env',
          '/scripts/selftest.php', '/deploy/', '/storage/logs/php-errors.log'] as $path) {
    [$code] = req('guest', $base . $path, null, false);
    check($path, $code === 403 || $code === 404, 'HTTP ' . $code);
}

echo 'A lot with no bids', PHP_EOL;
[, $list] = req('guest', $base . '/inventory.php?sort=ending');
preg_match('~href="[^"]*vehicle\.php\?slug=([^"&]+)"~', $list, $m);
$slug = $m[1] ?? '';
check('found a lot to work with', $slug !== '');
check('cards show the opening bid, not a Cash Deal price', stripos($list, 'vc-buynow') === false && stripos($list, 'Opening bid') !== false);
[$code, $lot] = req('guest', $base . '/vehicle.php?slug=' . $slug);
check('the lot page opens', $code === 200 && clean($lot), 'HTTP ' . $code);
check('pre-auction is offered', str_contains($lot, 'Cash deal price') || str_contains($lot, 'preAuctionModal'));
check('the finance calculator is there', str_contains($lot, 'data-finance-calc'));
check('WhatsApp is there', str_contains($lot, 'wa.me/'));

echo 'Auto news', PHP_EOL;
[$code, $newsPage] = req('guest', $base . '/news.php');
if (stripos($newsPage, 'news section is switched off') !== false) {
    echo '  ..   news is switched off in the admin', PHP_EOL;
} else {
    check('the news page lists articles', $code === 200 && str_contains($newsPage, 'news-card'), 'HTTP ' . $code);
    check('each article credits its publisher', str_contains($newsPage, 'news-source'));
    check('read more leaves the site', preg_match('~class="btn btn-outline btn-sm" href="https?://~', $newsPage) === 1);
}

echo 'Finance and bidder numbers', PHP_EOL;
[$code] = req('guest', $base . '/finance.php', null, false);
check('the old bank-finance address points at our own finance', $code === 301, 'HTTP ' . $code);
[, $bidderPage] = req('guest', $base . '/bidder-number.php');
check('a bidder number is applied for with a motivation', str_contains($bidderPage, 'name="motivation"'));
check('and the viewing day is on it', stripos($bidderPage, VIEWING_DAY) !== false);

echo 'Vehicle alerts', PHP_EOL;
$alertEmail = 'selftest' . time() . '@example.invalid';
[, $alertPage] = req('guest', $base . '/alerts.php');
check('the sign-up form is on the alerts page', str_contains($alertPage, 'name="max_price"'));
if (!$writes) {
    echo '  ..   saving and stopping an alert is skipped on a live site (it would leave test data)', PHP_EOL;
} else {
[, $savedAlert] = req('guest', $base . '/alerts.php', ['_token' => token($alertPage), 'action' => 'save',
    'email' => $alertEmail, 'make' => 'Toyota', 'model' => 'Hilux', 'year_min' => '2015']);
check('an alert can be saved', stripos($savedAlert, 'we will email you') !== false);
$alertToken = (static function (string $email): string {
    $stmt = db()->prepare('SELECT unsubscribe_token FROM vehicle_alerts WHERE email = ? ORDER BY id DESC LIMIT 1');
    $stmt->execute([$email]);
    return (string) ($stmt->fetchColumn() ?: '');
})($alertEmail);
[, $stoppedAlert] = req('guest', $base . '/alerts.php?u=' . $alertToken);
check('the unsubscribe link works without logging in', stripos($stoppedAlert, 'alert is off') !== false);
}
[, $emptySearch] = req('guest', $base . '/inventory.php?q=zzznothingmatchesthis');
check('an empty search offers to watch for it', stripos($emptySearch, 'Tell us to watch for it') !== false);

$email = 'selftest' . time() . '@example.invalid';
if (!$writes) {
    echo PHP_EOL, 'Registering, bidding, requests and the admin checks are skipped on a live site:', PHP_EOL,
        '  they would leave a test bidder and a bid on a live lot. Run them against a local copy.', PHP_EOL;
} else {
echo 'Register and bid', PHP_EOL;
[, $form] = req('bidder', $base . '/register.php');
[$code, $after] = req('bidder', $base . '/register.php', [
    '_token' => token($form), 'first_name' => 'Self', 'last_name' => 'Test', 'email' => $email,
    'phone' => '0821234567', 'id_number' => '', 'address' => 'Test address',
    'password' => 'SelfTest12345', 'password_confirm' => 'SelfTest12345', 'terms' => '1', 'bank' => BANK_OPTIONS[0], 'country' => 'ZA',
]);
check('a bidder can register', $code === 200 && stripos($after, 'bidder number') !== false, 'HTTP ' . $code);
[, $lot] = req('bidder', $base . '/vehicle.php?slug=' . $slug);
preg_match('~name="amount"[^>]*value="([0-9.]+)"~', $lot, $m);
$amount = $m[1] ?? '';
if (REQUIRE_BIDDER_APPROVAL) {
    echo '  ..   bidding is skipped: REQUIRE_BIDDER_APPROVAL is on', PHP_EOL;
} else {
    check('the asking bid is shown', $amount !== '');
    check('an unregistered bidder is warned before they bid', stripos($lot, 'will not count yet') !== false);
    [, $bid] = req('bidder', $base . '/vehicle.php?slug=' . $slug, ['_token' => token($lot), 'action' => 'bid', 'amount' => $amount]);
    // A bid from somebody who has not paid their registration is taken, but it cannot
    // buy the lot, and they are told so with the closing time as the deadline.
    check('a bid is accepted', stripos($bid, 'is on the lot') !== false || stripos($bid, 'has been placed') !== false);
    check('and it is marked as not counting yet', stripos($bid, 'will not count') !== false);
    check('the bid history says which bids count', stripos($bid, 'Not paid') !== false);
    [, $low] = req('bidder', $base . '/vehicle.php?slug=' . $slug, ['_token' => token($bid), 'action' => 'bid', 'amount' => '1']);
    check('a bid below the asking bid is refused', stripos($low, 'at least') !== false || stripos($low, 'too low') !== false);
}
[$code] = req('bidder', $base . '/vehicle.php?slug=' . $slug, ['_token' => 'wrong', 'action' => 'bid', 'amount' => $amount], false);
check('a bad CSRF token gives 403', $code === 403, 'HTTP ' . $code);

echo 'Requests', PHP_EOL;
[, $banking] = req('bidder', $base . '/account.php?tab=banking');
check('the banking tab hides the account number', $code = !str_contains($banking, 'Account number'));
[, $sentBank] = req('bidder', $base . '/account.php?tab=banking', ['_token' => token($banking), 'action' => 'bank_request', 'reason' => 'Self test']);
check('a banking request can be sent', stripos($sentBank, 'with our team') !== false);
[, $reviews] = req('guest', $base . '/testimonials.php');
[, $sentReview] = req('guest', $base . '/testimonials.php', [
    '_token' => token($reviews), 'name' => 'Self Test', 'location' => 'Test',
    'rating' => '5', 'quote' => 'This review was created by the self test and is deleted again.',
]);
check('a review can be sent for approval', stripos($sentReview, 'once it is approved') !== false);
[, $reviewsAgain] = req('guest', $base . '/testimonials.php');
check('it is not published automatically', !str_contains($reviewsAgain, 'Self Test'));

if ($adminEmail !== '' && $adminPassword !== '') {
    echo 'Admin', PHP_EOL;
    [, $login] = req('admin', $base . '/login.php');
    [, $dash] = req('admin', $base . '/login.php', ['_token' => token($login), 'email' => $adminEmail, 'password' => $adminPassword]);
    check('admin can sign in', stripos($dash, 'Dashboard') !== false || stripos($dash, 'Today') !== false);
    foreach (['index.php', 'vehicles.php', 'auctions.php', 'bids.php', 'enquiries.php', 'users.php',
              'testimonials.php', 'bank-requests.php', 'payments.php', 'invoices.php', 'refunds.php',
              'newsletter.php', 'alerts.php', 'email.php', 'announcements.php', 'news.php', 'demo.php',
              'analytics.php', 'marketing.php', 'import-csv.php', 'system.php'] as $page) {
        [$code, $body] = req('admin', $base . '/admin/' . $page);
        check('admin/' . $page, $code === 200 && clean($body), 'HTTP ' . $code);
    }

    echo 'Banking details from finance', PHP_EOL;
    $request = db()->prepare('SELECT r.id FROM bank_requests r JOIN users u ON u.id = r.user_id
        WHERE u.email = ? AND r.status = \'pending\' ORDER BY r.id DESC LIMIT 1');
    $request->execute([$email]);
    $requestId = (int) ($request->fetchColumn() ?: 0);
    $told = db()->prepare("SELECT recipient FROM email_log WHERE kind = 'bank' AND subject LIKE 'Banking details requested%'
        ORDER BY id DESC LIMIT 1");
    $told->execute();
    check('finance is told about the request', (string) $told->fetchColumn() === (string) mail_config()['finance']);
    [, $bankPage] = req('admin', $base . '/admin/bank-requests.php');
    check('finance can fill in the details on the request', str_contains($bankPage, 'name="bank_account_number"'));
    $released = ['_token' => token($bankPage), 'id' => $requestId, 'action' => 'approve', 'status_filter' => 'pending',
        'bank_name' => 'Self Test Bank', 'bank_account_name' => 'Momentum Self Test', 'bank_account_number' => '123 456 789',
        'bank_account_type' => 'Cheque', 'bank_branch_code' => '250655', 'bank_swift' => '', 'note' => ''];
    [, $refused] = req('admin', $base . '/admin/bank-requests.php', ['bank_account_number' => ''] + $released);
    check('it cannot be approved without an account number', str_contains($refused, 'account number before you approve'));
    req('admin', $base . '/admin/bank-requests.php', $released);
    [, $bankingNow] = req('bidder', $base . '/account.php?tab=banking');
    check('the bidder sees what finance filled in', str_contains($bankingNow, '123 456 789')
        && str_contains($bankingNow, 'Self Test Bank'));

    echo 'Invoices, refunds and the mailing list', PHP_EOL;
    [, $invPage] = req('admin', $base . '/admin/invoices.php');
    check('an invoice can be written', str_contains($invPage, 'name="buyer_name"'));
    check('it offers the lots to pick from', str_contains($invPage, 'name="lot"'));
    [, $refPage] = req('admin', $base . '/admin/refunds.php');
    check('refunds are listed by status', str_contains($refPage, 'Waiting on us')
        && str_contains($refPage, 'Refund requests'));
    [, $newsPage] = req('admin', $base . '/admin/newsletter.php');
    check('a campaign can be written', str_contains($newsPage, 'name="subject"'));
    [, $csv] = req('admin', $base . '/admin/newsletter.php?export=csv');
    check('the mailing list exports', str_starts_with(ltrim($csv), 'Email,Name'));
    [$code, $missing] = req('guest', $base . '/invoice.php?n=MA-0000-0000&t=' . str_repeat('0', 32));
    check('an unknown invoice is a polite 404', $code === 404 && clean($missing), 'HTTP ' . $code);
}

}   // end of the tests that write

// Clean up everything this test created.
$pdo = db();
$find = $pdo->prepare('SELECT id FROM users WHERE email = ?');
$find->execute([$email]);
$testUser = (int) ($find->fetchColumn() ?: 0);
if ($testUser > 0) {
    $lots = $pdo->prepare('SELECT DISTINCT vehicle_id FROM bids WHERE user_id = ?');
    $lots->execute([$testUser]);
    $touched = $lots->fetchAll(PDO::FETCH_COLUMN);
    $pdo->prepare('DELETE FROM bids WHERE user_id = ?')->execute([$testUser]);
    $pdo->prepare('DELETE FROM bank_requests WHERE user_id = ?')->execute([$testUser]);
    $pdo->prepare('DELETE FROM enquiries WHERE user_id = ?')->execute([$testUser]);
    foreach ($touched as $vehicleId) {
        $top = $pdo->prepare('SELECT amount, user_id FROM bids WHERE vehicle_id = ? ORDER BY amount DESC LIMIT 1');
        $top->execute([$vehicleId]);
        $best = $top->fetch();
        $count = $pdo->prepare('SELECT COUNT(*) FROM bids WHERE vehicle_id = ?');
        $count->execute([$vehicleId]);
        $pdo->prepare('UPDATE vehicles SET current_bid = ?, high_bidder_id = ?, bid_count = ? WHERE id = ?')
            ->execute([$best['amount'] ?? null, $best['user_id'] ?? null, (int) $count->fetchColumn(), $vehicleId]);
    }
    $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$testUser]);
}
$pdo->exec("DELETE FROM testimonials WHERE name = 'Self Test'");
$pdo->prepare('DELETE FROM vehicle_alerts WHERE email = ?')->execute([$alertEmail]);
foreach ($jars as $file) {
    @unlink($file);
}

echo PHP_EOL, $pass, ' checks passed';
echo $failures ? ', ' . count($failures) . ' FAILED:' . PHP_EOL . '  - ' . implode(PHP_EOL . '  - ', $failures) . PHP_EOL : PHP_EOL;
exit($failures ? 1 : 0);
