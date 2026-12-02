<?php
/**
 * Admin → Newsletter. The mailing list people sign up to in the footer, and the one place
 * a campaign goes out from. Every copy carries its own unsubscribe link.
 */
require_once dirname(__DIR__) . '/config.php';
require_admin();

if (!has_tables('newsletter_subscribers')) {
    $admin_title = 'Newsletter';
    $admin_nav = 'newsletter';
    require APP_ROOT . '/includes/admin-header.php';
    echo database_update_notice('Newsletter');
    require APP_ROOT . '/includes/admin-footer.php';
    exit;
}

$pdo = db();

if (input('export') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="momentum-newsletter-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Email', 'Name', 'Signed up', 'Where from', 'On the list']);
    foreach ($pdo->query('SELECT email, name, created_at, source, is_active FROM newsletter_subscribers ORDER BY id') as $row) {
        fputcsv($out, [$row['email'], $row['name'], $row['created_at'], $row['source'], $row['is_active'] ? 'yes' : 'no']);
    }
    fclose($out);
    exit;
}

if (is_post()) {
    require_csrf();
    $action = input('action');

    if ($action === 'add') {
        $result = newsletter_subscribe(input('email'), input('name'), 'added by the office');
        flash($result['ok'] ? 'success' : 'error', $result['message']);
    } elseif ($action === 'remove' && (int) input('id') > 0) {
        $pdo->prepare('UPDATE newsletter_subscribers SET is_active = 0, unsubscribed_at = NOW() WHERE id = ?')
            ->execute([(int) input('id')]);
        flash('success', 'Taken off the list.');
    } elseif ($action === 'restore' && (int) input('id') > 0) {
        $pdo->prepare('UPDATE newsletter_subscribers SET is_active = 1, unsubscribed_at = NULL WHERE id = ?')
            ->execute([(int) input('id')]);
        flash('success', 'Back on the list.');
    } elseif ($action === 'delete' && (int) input('id') > 0) {
        $pdo->prepare('DELETE FROM newsletter_subscribers WHERE id = ?')->execute([(int) input('id')]);
        flash('success', 'Deleted.');
    } elseif ($action === 'add_bidders') {
        $added = newsletter_add_bidders();
        flash('success', $added === 1 ? 'One bidder added to the list.' : $added . ' bidders added to the list.'
            . ' Anybody who unsubscribed before was left off.');
    } elseif ($action === 'weekly') {
        job_queue('newsletter_weekly', ['user' => (int) current_user()['id'], 'force' => input('force') === '1']);
        flash('success', job_queued_message('sending this week\'s vehicles email'));
    } elseif ($action === 'ai_draft') {
        @set_time_limit(90);
        $error = '';
        $draft = newsletter_ai_draft(trim(input('brief')), $error);
        if ($draft) {
            $_SESSION['newsletter_draft'] = $draft;
            flash('success', 'Groq wrote a draft below. Read it, change anything you like, then send.');
        } else {
            flash('error', 'No draft: ' . $error);
        }
        redirect(url('admin/newsletter.php') . '#campaign');
    } elseif ($action === 'send') {
        $subject = trim(input('subject'));
        $body = trim((string) ($_POST['message'] ?? ''));
        if ($subject === '' || $body === '') {
            flash('error', 'A campaign needs a subject and a message.');
        } elseif (!mail_ready()) {
            flash('error', 'Email is not switched on yet — set the mailbox up under Admin → Email first.');
        } else {
            job_queue('newsletter_send', ['subject' => $subject, 'html' => nl2br(e($body)), 'user' => (int) current_user()['id']], 'Newsletter "' . mb_substr($subject, 0, 40) . '"');
            flash('success', job_queued_message('sending "' . $subject . '" to every subscriber'));
        }
    }
    redirect(url('admin/newsletter.php'));
}

$subscribers = $pdo->query('SELECT * FROM newsletter_subscribers ORDER BY is_active DESC, id DESC LIMIT 500')->fetchAll();
$campaigns = newsletter_campaigns();
$active = newsletter_count(true);
$total = newsletter_count(false);
$weekly = newsletter_weekly_lots();
$weeklyPreview = $weekly['lots']
    ? newsletter_email_html(newsletter_weekly_subject($weekly['total']), newsletter_weekly_body($weekly['lots'], $weekly['total']),
        'Thabo Mokoena', str_repeat('0', 32), ['title' => 'On auction this week', 'button_label' => 'See every lot',
        'button_url' => absolute_url('inventory.php'), 'campaign' => 'weekly_newsletter'])
    : '';
$weeklyLast = setting('newsletter_weekly_last');
$bidderGap = (int) $pdo->query("SELECT COUNT(*) FROM users u WHERE u.role = 'bidder' AND u.status = 'active'
    AND u.email NOT LIKE '%.invalid' AND NOT EXISTS (SELECT 1 FROM newsletter_subscribers s WHERE s.email = u.email)")->fetchColumn();

$admin_title = 'Newsletter';
$admin_nav = 'newsletter';
$admin_actions = '<a class="btn btn-outline btn-sm" href="' . url('admin/newsletter.php', ['export' => 'csv']) . '">Download the list (CSV)</a>';
require APP_ROOT . '/includes/admin-header.php';
?>

<div class="stat-cards">
    <div class="stat-card"><div class="num"><?= $active ?></div><div class="label">On the list</div></div>
    <div class="stat-card"><div class="num"><?= $total ?></div><div class="label">Ever signed up</div></div>
    <div class="stat-card"><div class="num" style="font-size:1.7rem"><?= mail_ready() ? 'Email on' : 'Email off' ?></div><div class="label">Sending</div></div>
</div>

<div class="admin-card">
    <h2>Weekly vehicles email</h2>
    <p>Every week the list gets the lots that are open for bidding — photo, opening or current bid and closing time —
       <?= $weekly['total'] ?> right now, the first <?= NEWSLETTER_WEEKLY_LOTS ?> shown in the email. It goes out by itself
       from the cron job <code>php scripts/send_weekly_newsletter.php</code>; this button sends it by hand.
       <?= $weeklyLast !== '' ? 'Last sent <strong>' . e(format_datetime($weeklyLast)) . '</strong>.' : 'It has not been sent yet.' ?></p>
    <form method="post" class="inline-form" style="gap:14px;align-items:center">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="weekly">
        <button class="btn btn-brand" type="submit" data-confirm="Send this week's vehicles to everyone on the list?"<?= $weekly['lots'] ? '' : ' disabled' ?>>
            <i class="fa-solid fa-car"></i> Send this week's vehicles now
        </button>
        <?php if (newsletter_weekly_sent_this_week()): ?>
            <label class="check"><input type="checkbox" name="force" value="1"> Already sent this week — send again</label>
        <?php endif; ?>
    </form>
    <?php if ($weeklyPreview !== ''): ?>
        <details class="mt-2">
            <summary>Preview what subscribers will get</summary>
            <iframe title="Weekly email preview" style="width:100%;height:720px;border:1px solid var(--line);border-radius:10px;background:#f3f5f3;margin-top:10px"
                    srcdoc="<?= e($weeklyPreview) ?>"></iframe>
        </details>
    <?php endif; ?>
    <?php if ($bidderGap > 0): ?>
        <form method="post" class="mt-2">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="add_bidders">
            <p class="help"><?= $bidderGap ?> registered <?= $bidderGap === 1 ? 'bidder is' : 'bidders are' ?> not on the list.
               New registrations are added automatically; this adds the ones from before. Anybody who unsubscribed stays off.</p>
            <button class="btn btn-outline btn-sm" type="submit">Add registered bidders to the list</button>
        </form>
    <?php endif; ?>
</div>

<div class="admin-card">
    <h2>Send a campaign</h2>
    <p>This goes to the <?= $active ?> <?= $active === 1 ? 'person' : 'people' ?> on the list, one at a time, with an
       unsubscribe link at the bottom of each copy. Bidders who unticked the weekly email when they registered
       are not on it — write to them from <a href="<?= url('admin/email.php') ?>">Admin &rarr; Email</a> instead.</p>
    <?php $draft = $_SESSION['newsletter_draft'] ?? null; unset($_SESSION['newsletter_draft']); ?>
    <form method="post" class="mb-2" id="campaign" style="padding:.9rem 1rem;border:1px dashed var(--line);border-radius:var(--radius-sm)">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="ai_draft">
        <label for="brief"><strong>Write it with AI</strong> <span class="help">(Groq — uses the lots on auction now and the newest guide)</span></label>
        <div class="row" style="gap:8px;flex-wrap:wrap;margin-top:.4rem">
            <input class="input" id="brief" name="brief" placeholder="Optional: what it is about, e.g. new truck auction opens Friday" style="flex:1;min-width:220px">
            <button class="btn btn-outline" type="submit"<?= groq_ready() ? '' : ' disabled title="Set up Groq on Social media first"' ?>><i class="fa-solid fa-wand-magic-sparkles"></i> Write a draft</button>
        </div>
    </form>
    <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="send">
        <div class="form-grid">
            <div class="field field-full">
                <label for="subject">Subject</label>
                <input class="input" id="subject" name="subject" maxlength="150" required
                       placeholder="New auction opens Friday — 120 lots" value="<?= e($draft['subject'] ?? '') ?>">
            </div>
            <div class="field field-full">
                <label for="message">Message</label>
                <textarea class="textarea" id="message" name="message" rows="<?= $draft ? 14 : 8 ?>" required><?= e($draft['message'] ?? '') ?></textarea>
                <span class="help">Plain writing is best. Line breaks are kept; the rest of the email is our template.</span>
            </div>
        </div>
        <button class="btn btn-brand mt-2" type="submit" data-confirm="Send this to everyone on the list?">
            <i class="fa-solid fa-paper-plane"></i> Send it
        </button>
    </form>
</div>

<?php if ($campaigns): ?>
<div class="admin-card table-wrap">
    <h2>What you have sent</h2>
    <table class="table">
        <thead><tr><th>Sent</th><th>Subject</th><th>Went to</th><th>By</th></tr></thead>
        <tbody>
        <?php foreach ($campaigns as $row): ?>
            <tr>
                <td><?= e(format_datetime($row['sent_at'], 'j M Y H:i')) ?></td>
                <td><?= e($row['subject']) ?></td>
                <td>
                    <strong><?= (int) $row['recipients'] ?></strong>
                    <?= (int) $row['failed'] ? ' <span class="status-tag red">' . (int) $row['failed'] . ' failed</span>' : '' ?>
                </td>
                <td><span class="help"><?= e(trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? '')) ?: '—') ?></span></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>

<div class="admin-card">
    <h2>Add somebody by hand</h2>
    <p class="help">Only with their permission — somebody who asked at the auction, for instance.</p>
    <form method="post" class="form-grid">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="add">
        <div class="field"><label for="name">Name</label><input class="input" id="name" name="name"></div>
        <div class="field"><label for="add-email">Email</label><input class="input" id="add-email" name="email" type="email" required></div>
        <div class="field"><label for="add-go">&nbsp;</label><button class="btn btn-outline" id="add-go" type="submit">Add</button></div>
    </form>
</div>

<div class="admin-card table-wrap">
    <h2>The list</h2>
    <table class="table">
        <thead><tr><th>Email</th><th>Name</th><th>Signed up</th><th>Where from</th><th>Status</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($subscribers as $row): ?>
            <tr>
                <td><?= e($row['email']) ?></td>
                <td><?= e((string) ($row['name'] ?: '—')) ?></td>
                <td><?= e(format_datetime($row['created_at'], 'j M Y')) ?></td>
                <td><span class="help"><?= e((string) ($row['source'] ?: '—')) ?></span></td>
                <td>
                    <span class="status-tag <?= $row['is_active'] ? 'green' : '' ?>"><?= $row['is_active'] ? 'on the list' : 'unsubscribed' ?></span>
                    <?= !$row['is_active'] && $row['unsubscribed_at'] ? '<br><span class="help">' . e(format_datetime($row['unsubscribed_at'], 'j M Y')) . '</span>' : '' ?>
                </td>
                <td>
                    <form method="post" class="inline-form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="id" value="<?= (int) $row['id'] ?>">
                        <?php if ($row['is_active']): ?>
                            <button class="btn btn-outline btn-sm" name="action" value="remove">Take off</button>
                        <?php else: ?>
                            <button class="btn btn-outline btn-sm" name="action" value="restore">Put back</button>
                            <button class="btn btn-outline btn-sm" name="action" value="delete" data-confirm="Delete this address for good?">Delete</button>
                        <?php endif; ?>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$subscribers): ?><tr><td colspan="6" class="text-muted">Nobody has signed up yet. The form is in the footer of every page.</td></tr><?php endif; ?>
        </tbody>
    </table>
</div>

<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
