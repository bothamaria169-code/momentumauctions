<?php
/**
 * Admin → Viewings. Viewing-day previews bidders booked (confirmed automatically), and the dates
 * winners chose to view and collect their vehicle, which the office approves or answers with
 * open slots. Each has a one-tap WhatsApp to the bidder.
 */
require_once dirname(__DIR__) . '/config.php';
require_admin();

if (!viewings_ready()) {
    $admin_title = 'Viewings';
    $admin_nav = 'viewings';
    require APP_ROOT . '/includes/admin-header.php';
    echo database_update_notice('Viewings');
    require APP_ROOT . '/includes/admin-footer.php';
    exit;
}

if (is_post()) {
    require_csrf();
    $id = (int) input('id');
    $action = input('action');
    if ($action === 'confirm') {
        viewing_answer($id, 'confirmed', [], input('note'));
        flash('success', 'Confirmed — the bidder has been emailed.');
    } elseif ($action === 'cancel') {
        viewing_answer($id, 'cancelled', [], input('note'));
        flash('success', 'Cancelled — the bidder has been emailed.');
    } elseif ($action === 'offer') {
        $slots = [];
        foreach ((array) ($_POST['slot'] ?? []) as $raw) {
            $ts = strtotime((string) $raw);
            if ($ts && $ts > time()) {
                $slots[] = [date('Y-m-d', $ts), date('H:i', $ts)];
            }
        }
        if ($slots) {
            viewing_answer($id, 'offered', array_slice($slots, 0, 4), input('note'));
            flash('success', count($slots) . ' open slot(s) sent. The bidder chooses one in My account → Viewings.');
        } else {
            flash('error', 'Add at least one open slot.');
        }
    }
    redirect(url('admin/viewings.php'));
}

$rows = viewings_for_office();
$byDay = [];
foreach ($rows as $b) {
    $byDay[$b['status'] === 'requested' || $b['status'] === 'offered' ? 'Waiting for you or the bidder' : date('l j F', strtotime($b['visit_date']))][] = $b;
}

$admin_title = 'Viewings';
$admin_nav = 'viewings';
require APP_ROOT . '/includes/admin-header.php';
?>

<div class="admin-card">
    <p class="mb-0">Bidders book a <strong><?= e(viewing_day_name()) ?> preview</strong> when they register or from their account — those are confirmed
       straight away. Winners choose a <strong>date to view and collect</strong>: approve it, or suggest open slots and they pick one.
       Everyone may bring a trusted mechanic; the list shows who said they will.</p>
</div>

<?php if (!$rows): ?>
    <div class="admin-card"><p class="text-muted mb-0">No upcoming viewings yet.</p></div>
<?php endif; ?>

<?php foreach ($byDay as $day => $list): ?>
    <div class="admin-card table-wrap">
        <h2><?= e($day) ?> <small class="help">(<?= count($list) ?>)</small></h2>
        <table class="table">
            <thead><tr><th>When</th><th>Bidder</th><th>What</th><th>Status</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($list as $b): $wa = viewing_whatsapp($b); ?>
                <tr>
                    <td><strong><?= e(date('D j M', strtotime($b['visit_date']))) ?></strong><br><?= e($b['visit_time']) ?></td>
                    <td><strong><?= e(trim($b['first_name'] . ' ' . $b['last_name'])) ?></strong>
                        <?= $b['bidder_number'] ? '<span class="help">(' . e($b['bidder_number']) . ')</span>' : '' ?><br>
                        <span class="help"><?= e((string) $b['phone']) ?></span></td>
                    <td><?= e($b['kind'] === 'preview' ? 'Preview' : 'View & collect') ?>: <?= !empty($b['slug']) ? '<a href="' . e(vehicle_url($b)) . '" target="_blank" rel="noopener">' . e(vehicle_title($b)) . '</a>' : e(viewing_subject($b)) ?>
                        <?= (int) $b['mechanic'] ? '<br><span class="badge" style="background:#e6f4ea;color:#12125e"><i class="fa-solid fa-screwdriver-wrench"></i> bringing a mechanic</span>' : '' ?>
                        <?= !empty($b['note']) ? '<br><span class="help">"' . e($b['note']) . '"</span>' : '' ?></td>
                    <td><span class="status-tag <?= ['requested' => 'yellow', 'offered' => 'navy', 'confirmed' => 'green'][$b['status']] ?? '' ?>"><?= e(VIEWING_STATUSES[$b['status']] ?? $b['status']) ?></span>
                        <?php if ($b['status'] === 'offered'): ?><br><span class="help">offered: <?= e(implode(', ', array_map(static fn($s) => date('D j M', strtotime($s[0])) . ' ' . $s[1], $b['slots']))) ?></span><?php endif; ?></td>
                    <td style="white-space:nowrap">
                        <?php if ($wa !== ''): ?><a class="btn btn-sm" style="background:#25d366;color:#fff;border-color:#25d366" href="<?= e($wa) ?>" target="_blank" rel="noopener"><i class="fa-brands fa-whatsapp"></i> WhatsApp</a><?php endif; ?>
                        <?php if ($b['status'] === 'requested'): ?>
                            <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $b['id'] ?>">
                                <button class="btn btn-brand btn-sm" name="action" value="confirm">Approve</button></form>
                        <?php endif; ?>
                        <details style="margin-top:.35rem"><summary class="btn btn-outline btn-sm">Suggest slots / cancel</summary>
                            <form method="post" class="mt-1" style="display:grid;gap:.35rem;min-width:220px"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $b['id'] ?>">
                                <?php for ($i = 0; $i < 3; $i++): ?><input class="input" type="datetime-local" name="slot[]" step="1800"><?php endfor; ?>
                                <input class="input" name="note" maxlength="300" placeholder="A line of your own (optional)">
                                <button class="btn btn-brand btn-sm" name="action" value="offer">Send these slots</button>
                                <button class="btn btn-outline btn-sm" name="action" value="cancel" data-confirm="Cancel this booking and tell the bidder?">Cancel booking</button>
                            </form></details>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endforeach; ?>

<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
