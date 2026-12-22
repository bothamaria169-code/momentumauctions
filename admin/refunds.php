<?php
/**
 * Admin → Refunds. A bidder asks for a deposit or an overpayment back; this is where it is
 * approved, paid and recorded, and the bidder is told each time it moves.
 */
require_once dirname(__DIR__) . '/config.php';
require_admin();

if (!has_tables('refund_requests')) {
    $admin_title = 'Refunds';
    $admin_nav = 'refunds';
    require APP_ROOT . '/includes/admin-header.php';
    echo database_update_notice('Refunds');
    require APP_ROOT . '/includes/admin-footer.php';
    exit;
}

$me = current_user();

if (is_post()) {
    require_csrf();
    $id = (int) input('id');
    $status = input('status');
    $refund = $id > 0 ? find_refund($id) : null;
    if ($refund && $status === 'rejected' && trim(input('note')) === '') {
        flash('error', 'Not declined: type the reason in the note box, so the client knows why.');
        redirect(url('admin/refunds.php'));
    }
    if ($refund && decide_refund($id, $status, input('note'), (int) $me['id'])) {
        $refund['status'] = $status;
        $refund['admin_note'] = input('note');
        mail_after_response(static fn() => mail_refund_update($refund, $status, input('note')));
        flash('success', 'Refund marked ' . strtolower(REFUND_STATUSES[$status]) . ' and the bidder told.');
    } else {
        flash('error', 'That refund could not be updated.');
    }
    redirect(url('admin/refunds.php'));
}

$filter = in_array(input('status'), array_keys(REFUND_STATUSES), true) ? input('status') : 'all';
$where = $filter === 'all' ? '1=1' : 'r.status = ' . db()->quote($filter);
$guest = has_column('refund_requests', 'enquiry_id');
$refunds = db()->query("SELECT r.*, i.invoice_number, " . ($guest
        ? "COALESCE(u.first_name, r.name) AS first_name, COALESCE(u.last_name, '') AS last_name, COALESCE(u.email, r.email) AS email, COALESCE(u.phone, r.phone) AS phone,"
        : 'u.first_name, u.last_name, u.email, u.phone,') . " u.bidder_number
    FROM refund_requests r
    LEFT JOIN invoices i ON i.id = r.invoice_id
    LEFT JOIN users u ON u.id = r.user_id
    WHERE {$where} ORDER BY FIELD(r.status, 'pending','approved','paid','rejected'), r.id DESC LIMIT 200")->fetchAll();
$counts = db()->query('SELECT status, COUNT(*) n FROM refund_requests GROUP BY status')->fetchAll(PDO::FETCH_KEY_PAIR);

$admin_title = 'Refunds';
$admin_nav = 'refunds';
require APP_ROOT . '/includes/admin-header.php';
?>

<div class="admin-card">
    <h2>Refund requests</h2>
    <p>Bidders ask from <strong>My account → Refunds</strong>, and Cash Deal buyers from their Cash Deal page after the test drive (marked <em>Cash Deal</em>). The banking details they give are shown here
       so accounts can pay out, and every change emails them.</p>
    <div class="chips-row">
        <a class="cat-pill<?= $filter === 'all' ? ' active' : '' ?>" href="<?= url('admin/refunds.php') ?>">All</a>
        <?php foreach (REFUND_STATUSES as $key => $label): ?>
            <a class="cat-pill<?= $filter === $key ? ' active' : '' ?>" href="<?= url('admin/refunds.php', ['status' => $key]) ?>"><?= e($label) ?> (<?= (int) ($counts[$key] ?? 0) ?>)</a>
        <?php endforeach; ?>
    </div>
</div>

<div class="admin-card table-wrap">
    <table class="table">
        <thead><tr><th>Asked</th><th>Bidder</th><th>Why</th><th>Pay into</th><th>Status</th><th>Decide</th></tr></thead>
        <tbody>
        <?php foreach ($refunds as $row): ?>
            <tr>
                <td>
                    <?= e(format_datetime($row['created_at'], 'j M Y')) ?><br>
                    <strong><?= $row['amount'] !== null ? e(format_rand((float) $row['amount'])) : 'amount not given' ?></strong>
                    <?= $row['invoice_number'] ? '<br><span class="help">' . e($row['invoice_number']) . '</span>' : '' ?>
                </td>
                <td>
                    <?= e(trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? '')) ?: 'Deleted account') ?>
                    <?= !empty($row['enquiry_id']) ? '<span class="badge" style="background:#e8e8f2;color:#12125e">Cash Deal</span>' : '' ?><br>
                    <span class="help">
                        <?= e((string) $row['bidder_number']) ?><br>
                        <?= e((string) $row['email']) ?><br>
                        <?= e((string) $row['phone']) ?>
                    </span>
                </td>
                <td><?= nl2br(e((string) ($row['reason'] ?: '—'))) ?></td>
                <td>
                    <span class="help">
                        <?= e((string) $row['account_holder']) ?><br>
                        <?= e((string) $row['bank_name']) ?>
                        <?= $row['account_type'] ? ' · ' . e($row['account_type']) : '' ?><br>
                        acc <?= e((string) $row['account_number']) ?><br>
                        branch <?= e((string) $row['branch_code']) ?>
                    </span>
                </td>
                <td>
                    <span class="status-tag <?= ['pending' => 'yellow', 'approved' => 'navy', 'paid' => 'green', 'rejected' => 'red'][$row['status']] ?? '' ?>"><?= e(REFUND_STATUSES[$row['status']] ?? $row['status']) ?></span>
                    <?= $row['admin_note'] ? '<br><span class="help">' . e($row['admin_note']) . '</span>' : '' ?>
                    <?= $row['decided_at'] ? '<br><span class="help">' . e(format_datetime($row['decided_at'], 'j M H:i')) . '</span>' : '' ?>
                </td>
                <td>
                    <form method="post">
                        <?= csrf_field() ?>
                        <input type="hidden" name="id" value="<?= (int) $row['id'] ?>">
                        <input class="input input-sm" name="note" placeholder="Note for the bidder (needed to decline)" maxlength="255" value="<?= e((string) $row['admin_note']) ?>">
                        <div class="mt-1">
                            <?php foreach (['approved' => 'Approve', 'paid' => 'Paid', 'rejected' => 'Decline'] as $key => $label): ?>
                                <?php if ($row['status'] !== $key): ?>
                                    <button class="btn btn-<?= $key === 'rejected' ? 'outline' : 'brand' ?> btn-sm" name="status" value="<?= $key ?>"><?= $label ?></button>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </div>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$refunds): ?><tr><td colspan="6" class="text-muted">No refund requests.</td></tr><?php endif; ?>
        </tbody>
    </table>
</div>

<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
