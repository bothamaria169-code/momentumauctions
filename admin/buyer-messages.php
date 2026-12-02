<?php
/**
 * Admin → Buyer messages. What the site has emailed buyers by itself (includes/buyer-messages.php):
 * "closes soon" reminders and "how was it?" review requests, each with a WhatsApp the office
 * can send too, because many buyers answer WhatsApp long before email.
 */
require_once dirname(__DIR__) . '/config.php';
require_admin();

if (!has_tables('buyer_messages')) {
    $admin_title = 'Buyer messages';
    $admin_nav = 'buyermsgs';
    require APP_ROOT . '/includes/admin-header.php';
    echo database_update_notice('Buyer messages');
    require APP_ROOT . '/includes/admin-footer.php';
    exit;
}

$pdo = db();
$kinds = ['bid' => 'Bid updates (WhatsApp)', 'closing' => 'Closing soon reminders', 'review' => 'Review requests'];
$kind = isset($kinds[input('kind')]) ? input('kind') : 'bid';

if (is_post()) {
    require_csrf();
    $action = input('action');
    if ($action === 'settings') {
        set_setting('buyer_closing_hours', (string) max(1, min(24, (int) input('closing_hours'))));
        set_setting('buyer_review_days', (string) max(1, min(30, (int) input('review_days'))));
        set_setting('mail_notify_closing', input('notify_closing') !== '' ? '1' : '0');
        set_setting('mail_notify_review', input('notify_review') !== '' ? '1' : '0');
        flash('success', 'Saved.');
    } elseif ($action === 'whatsapp' || $action === 'unwhatsapp') {
        $pdo->prepare('UPDATE buyer_messages SET whatsapp_at = ' . ($action === 'whatsapp' ? 'NOW()' : 'NULL') . ' WHERE id = ?')
            ->execute([(int) input('id')]);
    } elseif ($action === 'run') {
        $done = buyer_messages_run();
        flash('success', 'Checked now: ' . $done['closing'] . ' closing reminder(s) and ' . $done['review'] . ' review request(s) emailed.');
    }
    redirect(url('admin/buyer-messages.php', ['kind' => $kind]));
}

$stmt = $pdo->prepare("SELECT m.*, v.slug, v.year, v.make, v.model, v.auction_ends_at, v.status AS lot_status, v.sold_at, v.current_bid, v.bid_count
    FROM buyer_messages m JOIN vehicles v ON v.id = m.vehicle_id
    WHERE m.kind = ? AND m.email <> 'none' AND m.created_at >= NOW() - INTERVAL 60 DAY
    ORDER BY m.whatsapp_at IS NOT NULL, m.created_at DESC LIMIT 300");
$stmt->execute([$kind]);
$rows = $stmt->fetchAll();
$counts = [];
foreach ($pdo->query("SELECT kind, COUNT(*) n, SUM(email_status = 'sent') sent FROM buyer_messages
        WHERE email <> 'none' AND created_at >= NOW() - INTERVAL 30 DAY GROUP BY kind") as $row) {
    $counts[$row['kind']] = $row;
}

$admin_title = 'Buyer messages';
$admin_nav = 'buyermsgs';
require APP_ROOT . '/includes/admin-header.php';
?>

<div class="admin-card">
    <div class="section-head" style="margin-bottom:.6rem">
        <h2 class="mb-0">What the site sends buyers by itself</h2>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="kind" value="<?= e($kind) ?>">
            <button class="btn btn-outline btn-sm" name="action" value="run"><i class="fa-solid fa-rotate"></i> Check now</button></form>
    </div>
    <ul>
        <li><strong>Bid updates:</strong> bidders who ticked <em>WhatsApp updates</em> (when registering, or in My account → Profile) appear here when a vehicle
            they bid on or watch gets a new bid. One tap on <em>WhatsApp</em> opens the message with the current bid and the link.</li>
        <li><strong>Closing soon:</strong> <?= buyer_closing_hours() ?> hours before a lot closes, everyone watching it or outbid on it gets one email.
            Last 30 days: <?= (int) ($counts['closing']['sent'] ?? 0) ?> emailed.</li>
        <li><strong>Review request:</strong> <?= buyer_review_days() ?> days after a lot is marked sold, the buyer gets a "How was it?" email
            with <?= google_review_link() !== '' ? 'your Google review link' : 'the review form on this site (add your Google review link under Testimonials to send people to Google)' ?>.
            Last 30 days: <?= (int) ($counts['review']['sent'] ?? 0) ?> emailed.</li>
    </ul>
    <p class="help mb-0">Below, the <strong>WhatsApp</strong> button opens a ready-written message to that person. Send it, then press <em>Done</em> so the list shows who is left.
       Sales before <?= e(format_datetime(setting('buyer_messages_since') ?: date('Y-m-d H:i:s'), 'j M Y')) ?> are not asked for a review.</p>
</div>

<div class="chips-row" style="margin-bottom:1rem">
    <?php foreach ($kinds as $key => $label): ?>
        <a class="cat-pill<?= $kind === $key ? ' active' : '' ?>" href="<?= url('admin/buyer-messages.php', ['kind' => $key]) ?>"><?= e($label) ?></a>
    <?php endforeach; ?>
</div>

<div class="admin-card table-wrap">
    <table class="table">
        <thead><tr><th>When</th><th>Person</th><th>Lot</th><th>Email</th><th>WhatsApp</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $row):
            $message = match ($kind) { 'bid' => buyer_bid_whatsapp($row, $row), 'closing' => buyer_closing_whatsapp($row, $row), default => buyer_review_whatsapp($row, $row) };
            $wa = wa_link_to($row['phone'], $message); ?>
            <tr>
                <td><?= e(format_datetime($row['created_at'], 'j M H:i')) ?></td>
                <td><strong><?= e($row['name'] ?: '—') ?></strong><br><small class="text-muted"><?= e($row['phone'] ?: 'no phone') ?></small></td>
                <td><a href="<?= e(vehicle_url($row)) ?>" target="_blank"><?= e(vehicle_title($row)) ?></a>
                    <br><small class="text-muted"><?= $kind === 'review' ? 'sold ' . e(format_datetime($row['sold_at'], 'j M')) : ($kind === 'bid' ? 'now ' . e(format_rand((float) $row['current_bid'])) . ' · ' : '') . 'closes ' . e(format_datetime($row['auction_ends_at'], 'D H:i')) ?></small></td>
                <td><span class="status-tag <?= ['sent' => 'green', 'failed' => 'red', 'skipped' => ''][$row['email_status']] ?>"><?= e($row['email_status'] === 'skipped' ? 'not sent' : $row['email_status']) ?></span></td>
                <td>
                    <form method="post" class="inline-form">
                        <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $row['id'] ?>"><input type="hidden" name="kind" value="<?= e($kind) ?>">
                        <?php if ($row['whatsapp_at']): ?>
                            <span class="status-tag green">sent <?= e(format_datetime($row['whatsapp_at'], 'j M')) ?></span>
                            <button class="btn btn-outline btn-sm" name="action" value="unwhatsapp">Undo</button>
                        <?php elseif ($wa !== ''): ?>
                            <a class="btn btn-brand btn-sm" href="<?= e($wa) ?>" target="_blank" rel="noopener"><i class="fa-brands fa-whatsapp"></i> WhatsApp</a>
                            <button class="btn btn-outline btn-sm" name="action" value="whatsapp">Done</button>
                        <?php else: ?>
                            <span class="help">no number</span>
                        <?php endif; ?>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$rows): ?><tr><td colspan="5" class="text-muted">Nothing yet. <?= ['bid' => 'When a vehicle gets a bid, bidders who ticked "WhatsApp updates" and bid on or watch it appear here.', 'closing' => 'Reminders appear here as watched lots get close to closing.', 'review' => 'Review requests appear here a few days after a lot is marked sold.'][$kind] ?></td></tr><?php endif; ?>
        </tbody>
    </table>
</div>

<form class="admin-card" method="post">
    <?= csrf_field() ?><input type="hidden" name="action" value="settings"><input type="hidden" name="kind" value="<?= e($kind) ?>">
    <h2>Settings</h2>
    <div class="form-grid">
        <div class="field"><label for="closing_hours">Closing reminder, hours before the close</label>
            <input class="input" id="closing_hours" name="closing_hours" type="number" min="1" max="24" value="<?= buyer_closing_hours() ?>"></div>
        <div class="field"><label for="review_days">Review request, days after the sale</label>
            <input class="input" id="review_days" name="review_days" type="number" min="1" max="30" value="<?= buyer_review_days() ?>"></div>
        <label class="check"><input type="checkbox" name="notify_closing" value="1"<?= mail_notify('closing') ? ' checked' : '' ?>> Send closing reminders</label>
        <label class="check"><input type="checkbox" name="notify_review" value="1"<?= mail_notify('review') ? ' checked' : '' ?>> Send review requests</label>
    </div>
    <button class="btn btn-brand mt-2" type="submit"><i class="fa-solid fa-floppy-disk"></i> Save</button>
    <p class="help mt-1 mb-0">See what the emails look like under <a href="<?= url('admin/email-templates.php') ?>">Email templates</a>.</p>
</form>

<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
