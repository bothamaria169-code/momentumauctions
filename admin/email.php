<?php
/**
 * Admin → Email. SMTP settings, which notifications go out, a test message,
 * writing to one bidder or to a group, and the log of everything sent.
 */
require_once dirname(__DIR__) . '/config.php';
require_admin();

if (!has_tables('settings', 'email_log')) {
    $admin_title = 'Email';
    $admin_nav = 'email';
    require APP_ROOT . '/includes/admin-header.php';
    echo database_update_notice('Email');
    require APP_ROOT . '/includes/admin-footer.php';
    exit;
}

$pdo = db();
$me = current_user();
$preview = null;

const MAIL_NOTIFICATIONS = [
    'welcome'      => ['Welcome message', 'Sent when somebody registers as a bidder.'],
    'bid'          => ['Bid confirmation', 'Sent to a bidder each time their bid goes through.'],
    'outbid'       => ['Outbid alert', 'Sent to the previous leader when somebody bids higher.'],
    'won'          => ['Auction won', 'Sent to the winning bidder when a lot closes and sells.'],
    'closing'      => ['Closing soon reminder', 'Sent once to everyone watching or outbid on a lot, a couple of hours before it closes.'],
    'review'       => ['Review request', 'Sent to the buyer a few days after a lot is sold, asking for a Google review.'],
    'registration' => ['Pay your registration', 'Reminds registered bidders who have not paid: 1, 3 and 7 days after registering, and when a lot they bid on closes within a day.'],
    'first_bid'    => ['Ready when you are', 'Once only, 5 days after registering, to a bidder who has not bid yet: a few vehicles of the type they chose and the easy ways to start. No pressure, never repeated.'],
    'enquiry'      => ['Enquiry alert to the office', 'Sent to the admin address for every form on the website.'],
    'enquiry_ack'  => ['Enquiry acknowledgement', 'Thanks the person who sent the form.'],
    'alert'        => ['Vehicle alerts', 'Sent to somebody waiting for a make or model when a matching lot opens.'],
    'payment'      => ['Proof of payment', 'Alerts the office when a slip is uploaded, and tells the bidder the outcome.'],
    'finance'      => ['In-house finance', 'Acknowledges a finance application, and carries the quotation or the decline.'],
    'pre_auction_ack' => ['Pre-Auction request received', 'The first reply to a Pre-Auction request: the price line by line, how the reservation and Buyer\'s Code work, the terms and our company details.'],
    'pre_auction'  => ['Pre-auction offer', 'The line-by-line price for taking a lot off the auction early.'],
    'buyer_code'   => ['Buyer\'s Code', 'The six-digit code, sent once the money has reflected.'],
];

if (is_post()) {
    require_csrf();
    $action = input('action');

    if ($action === 'settings') {
        set_setting('mail_enabled', input('mail_enabled') !== '' ? '1' : '0');
        foreach (['mail_host', 'mail_username', 'mail_from_email', 'mail_from_name', 'mail_admin', 'mail_finance'] as $key) {
            set_setting($key, mb_substr(input($key), 0, 190));
        }
        set_setting('mail_port', (string) max(1, min(65535, (int) input('mail_port', '465'))));
        set_setting('mail_encryption', input('mail_encryption') === 'tls' ? 'tls' : 'ssl');
        if (input('mail_password') !== '') {
            set_setting('mail_password', input('mail_password'));
        }
        foreach (array_keys(MAIL_NOTIFICATIONS) as $key) {
            set_setting('mail_notify_' . $key, input('notify_' . $key) !== '' ? '1' : '0');
        }
        flash('success', 'Email settings saved.' . (mail_ready() ? ' Sending is on.' : ' Sending stays off until a mail host, a username and a from address are filled in and the switch is on.'));
        redirect(url('admin/email.php'));
    }

    if ($action === 'test') {
        $to = input('test_to') !== '' ? input('test_to') : (string) ($me['email'] ?? '');
        @set_time_limit(60);
        $body = '<p>This is a test from your ' . e(SITE_NAME) . ' website.</p>'
            . '<p>If you are reading it, the mail settings are correct and the site can send '
            . 'welcome messages, bid confirmations, outbid alerts and the rest.</p>'
            . '<p style="color:#5f6b64">Sent ' . e(format_datetime(date('Y-m-d H:i:s'))) . '.</p>';
        $sent = mail_send($to, (string) ($me['first_name'] ?? ''), 'Test from ' . SITE_NAME,
            mail_template('Email is working', $body), ['kind' => 'test']);
        $smtp = $sent ? mail_smtp_problem() : '';
        flash($sent && $smtp === '' ? 'success' : 'error', $sent
            ? ($smtp === ''
                ? 'Test message sent to ' . $to . '. Check the inbox (and the spam folder).'
                : 'Test went to ' . $to . ' through the web server only — ' . $smtp . ' Until then mail is more likely to land in spam.')
            : 'Nothing was sent — see the log below for the reason.');
        redirect(url('admin/email.php'));
    }

    if ($action === 'preview' || $action === 'send') {
        $subject = trim(input('subject'));
        $message = trim(input('message'));
        $audience = input('audience');
        $single = trim(input('to'));

        if ($subject === '' || $message === '') {
            flash('error', 'A subject and a message are both needed.');
        } elseif ($action === 'preview') {
            $preview = ['subject' => $subject, 'html' => mail_template($subject,
                '<p>Hi <em>[first name]</em>,</p>' . nl2br(e($message)))];
        } elseif ($single !== '') {
            $sent = mail_custom($single, input('to_name'), $subject, $message, ['kind' => 'custom']);
            flash($sent ? 'success' : 'error', $sent ? 'Message sent to ' . $single . '.' : 'Could not send — see the log.');
            redirect(url('admin/email.php'));
        } else {
            $people = mail_audience_members($audience);
            if (!$people) {
                flash('error', 'Nobody is in that group yet.');
            } else {
                job_queue('email_bulk', ['audience' => $audience, 'subject' => $subject, 'message' => $message], 'Email "' . mb_substr($subject, 0, 40) . '" to ' . count($people));
                flash('success', job_queued_message('sending "' . $subject . '" to ' . min(200, count($people)) . ' people'));
            }
            redirect(url('admin/email.php'));
        }
    }
}

$config = mail_config();
$smtpProblem = mail_ready() ? mail_smtp_problem() : '';
$log = $pdo->query('SELECT * FROM email_log ORDER BY id DESC LIMIT 40')->fetchAll();
$counts = $pdo->query("SELECT status, COUNT(*) n FROM email_log GROUP BY status")->fetchAll(PDO::FETCH_KEY_PAIR);
$audienceSizes = [];
foreach (array_keys(mail_audiences()) as $key) {
    $audienceSizes[$key] = count(mail_audience_members($key));
}

$admin_title = 'Email';
$admin_nav = 'email';
require APP_ROOT . '/includes/admin-header.php';
?>

<div class="admin-card" style="border-left:4px solid <?= mail_ready() ? 'var(--brand)' : 'var(--accent-dark)' ?>">
    <h2><?= mail_ready() ? 'Email is on' : 'Email is not sending yet' ?></h2>
    <p class="mb-0">
        <?php if (mail_ready()): ?>
            Messages go out through <strong><?= e((string) $config['host']) ?></strong> as
            <strong><?= e((string) $config['from_email']) ?></strong>.
        <?php else: ?>
            Fill in your mailbox details below and tick <strong>Send email</strong>. Until then nothing is sent —
            every message is written to the log as <em>skipped</em> so you can still see what the site would have sent.
        <?php endif; ?>
        Sent: <strong><?= (int) ($counts['sent'] ?? 0) ?></strong> &middot;
        skipped: <strong><?= (int) ($counts['skipped'] ?? 0) ?></strong> &middot;
        failed: <strong><?= (int) ($counts['failed'] ?? 0) ?></strong>
    </p>
    <?php if ($smtpProblem !== ''): ?>
        <p class="mt-2 mb-0" style="color:var(--accent-dark)"><i class="fa-solid fa-triangle-exclamation"></i>
            <strong>The last message did not go through the mailbox:</strong> <?= e($smtpProblem) ?>
            Type the mailbox password again below, save, and press <strong>Send test message</strong>.</p>
    <?php endif; ?>
</div>

<div class="form-grid" style="align-items:start">
    <form class="admin-card" method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="settings">
        <h2>Mailbox</h2>
        <p>Use the mailbox your hosting gives you, the same details you would put into Outlook or your phone.
           On cPanel or DirectAdmin that is usually <code>mail.yourdomain.co.za</code>, port 465, with SSL.</p>
        <label class="check"><input type="checkbox" name="mail_enabled" value="1"<?= $config['enabled'] ? ' checked' : '' ?>> Send email</label>
        <div class="form-grid mt-2">
            <div class="field"><label for="mail_host">Mail host</label><input class="input" id="mail_host" name="mail_host" value="<?= e((string) $config['host']) ?>" placeholder="mail.momentumauctions.co.za"></div>
            <div class="field"><label for="mail_port">Port</label><input class="input" id="mail_port" name="mail_port" type="number" value="<?= (int) $config['port'] ?>"></div>
            <div class="field"><label for="mail_encryption">Encryption</label>
                <select class="select" id="mail_encryption" name="mail_encryption">
                    <option value="ssl"<?= $config['encryption'] !== 'tls' ? ' selected' : '' ?>>SSL (port 465)</option>
                    <option value="tls"<?= $config['encryption'] === 'tls' ? ' selected' : '' ?>>TLS (port 587)</option>
                </select>
            </div>
            <div class="field"><label for="mail_username">Mailbox / username</label><input class="input" id="mail_username" name="mail_username" value="<?= e((string) $config['username']) ?>" autocomplete="off"></div>
            <div class="field"><label for="mail_password">Password</label><input class="input" id="mail_password" name="mail_password" type="password" placeholder="<?= $config['password'] !== '' ? 'Unchanged — type to replace' : 'Mailbox password' ?>" autocomplete="new-password"></div>
            <div class="field"><label for="mail_from_email">Send from</label><input class="input" id="mail_from_email" name="mail_from_email" value="<?= e((string) $config['from_email']) ?>"><span class="help">Most hosts insist this matches the mailbox above.</span></div>
            <div class="field"><label for="mail_from_name">From name</label><input class="input" id="mail_from_name" name="mail_from_name" value="<?= e((string) $config['from_name']) ?>"></div>
            <div class="field"><label for="mail_admin">Office address for alerts</label><input class="input" id="mail_admin" name="mail_admin" value="<?= e((string) $config['admin']) ?>"></div>
            <div class="field"><label for="mail_finance">Finance department</label><input class="input" id="mail_finance" name="mail_finance" value="<?= e((string) $config['finance']) ?>"><span class="help">Banking requests, proof of payment, finance applications and pre-auction offers.</span></div>
        </div>

        <h2 class="mt-3">What goes out automatically</h2>
        <?php foreach (MAIL_NOTIFICATIONS as $key => [$label, $note]): ?>
            <label class="check" style="align-items:flex-start">
                <input type="checkbox" name="notify_<?= e($key) ?>" value="1"<?= mail_notify($key) ? ' checked' : '' ?>>
                <span><strong><?= e($label) ?></strong><br><span class="help"><?= e($note) ?></span></span>
            </label>
        <?php endforeach; ?>
        <button class="btn btn-brand mt-2" type="submit"><i class="fa-solid fa-floppy-disk"></i> Save email settings</button>
        <p class="help mt-1 mb-0">The password is kept in the database. If you would rather it was not, leave these blank
           and put <code>MAIL_HOST</code>, <code>MAIL_USERNAME</code>, <code>MAIL_PASSWORD</code> and
           <code>MAIL_FROM_EMAIL</code> in the <code>.env</code> file instead.</p>
    </form>

    <div class="stack">
        <form class="admin-card" method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="test">
            <h2>Send a test</h2>
            <div class="field">
                <label for="test_to">To</label>
                <input class="input" id="test_to" name="test_to" type="email" value="<?= e((string) ($me['email'] ?? '')) ?>">
            </div>
            <button class="btn btn-dark mt-2" type="submit"><i class="fa-solid fa-paper-plane"></i> Send test message</button>
        </form>

        <form class="admin-card" method="post">
            <?= csrf_field() ?>
            <h2>Write to your bidders</h2>
            <div class="form-grid">
                <div class="field field-full">
                    <label for="audience">Send to</label>
                    <select class="select" id="audience" name="audience">
                        <?php foreach (mail_audiences() as $key => $audience): ?>
                            <option value="<?= e($key) ?>"><?= e($audience['label']) ?> (<?= (int) ($audienceSizes[$key] ?? 0) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field field-full">
                    <label for="to">…or one address instead</label>
                    <input class="input" id="to" name="to" type="email" placeholder="someone@example.co.za">
                    <input class="input mt-1" name="to_name" placeholder="Their name (optional)">
                </div>
                <div class="field field-full"><label for="subject">Subject</label><input class="input" id="subject" name="subject" value="<?= e(old('subject')) ?>" maxlength="150"></div>
                <div class="field field-full"><label for="message">Message</label><textarea class="textarea" id="message" name="message" rows="7" placeholder="Plain words are fine — the Momentum letterhead is added for you."><?= e(old('message')) ?></textarea></div>
            </div>
            <div class="row mt-2">
                <button class="btn btn-outline" name="action" value="preview">Preview</button>
                <button class="btn btn-brand" name="action" value="send" data-confirm="Send this message now?"><i class="fa-solid fa-paper-plane"></i> Send</button>
            </div>
            <p class="help mt-1 mb-0">Demo accounts are skipped automatically. A group send goes out 200 at a time.</p>
        </form>
    </div>
</div>

<?php if ($preview): ?>
    <div class="admin-card">
        <h2>Preview — <?= e($preview['subject']) ?></h2>
        <iframe title="Email preview" style="width:100%;height:520px;border:1px solid var(--line);border-radius:10px;background:#f3f5f3"
                srcdoc="<?= e($preview['html']) ?>"></iframe>
    </div>
<?php endif; ?>

<div class="admin-card table-wrap">
    <h2>Recently sent</h2>
    <table class="table">
        <thead><tr><th>When</th><th>Type</th><th>To</th><th>Subject</th><th>Result</th></tr></thead>
        <tbody>
        <?php foreach ($log as $row): ?>
            <tr>
                <td><?= e(format_datetime($row['created_at'], 'j M H:i')) ?></td>
                <td><?= e($row['kind']) ?></td>
                <td><?= e($row['recipient']) ?><?= $row['name'] ? '<br><span class="help">' . e($row['name']) . '</span>' : '' ?></td>
                <td><?= e($row['subject']) ?></td>
                <td>
                    <span class="status-tag <?= ['sent' => 'green', 'failed' => 'red', 'skipped' => 'yellow'][$row['status']] ?? '' ?>"><?= e($row['status']) ?></span>
                    <?= $row['error'] ? '<br><span class="help">' . e($row['error']) . '</span>' : '' ?>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$log): ?><tr><td colspan="5" class="text-muted">Nothing sent yet.</td></tr><?php endif; ?>
        </tbody>
    </table>
</div>

<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
