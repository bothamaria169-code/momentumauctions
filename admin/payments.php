<?php
/**
 * Admin → Payments. Proof of payment slips uploaded by bidders: look at them,
 * accept or reject, and the bidder is told either way.
 */
require_once dirname(__DIR__) . '/config.php';
require_admin();

if (!has_tables('payments')) {
    $admin_title = 'Payments';
    $admin_nav = 'payments';
    require APP_ROOT . '/includes/admin-header.php';
    echo database_update_notice('Payments');
    require APP_ROOT . '/includes/admin-footer.php';
    exit;
}

$pdo = db();
$me = current_user();

if (is_post()) {
    require_csrf();
    $id = (int) input('id');
    $action = input('action');
    if ($id > 0 && $action === 'reject' && trim(input('note')) === '') {
        flash('error', 'Not rejected: type the reason in the note box, so the bidder knows what to fix.');
        redirect(url('admin/payments.php', ['status' => input('status_filter')]));
    }
    if ($id > 0 && in_array($action, ['approve', 'reject'], true)) {
        $done = decide_payment($id, $action === 'approve' ? 'approved' : 'rejected', input('note'), (int) $me['id']);
        $linked = $GLOBALS['buynow_payment_linked'] ?? null;
        flash($done ? 'success' : 'error', !$done ? 'That payment could not be found.' : ($linked
            ? 'Payment accepted for Cash Deal invoice ' . $linked['invoice'] . ($linked['balance']
                ? ' — the balance is paid; mark the vehicle sold once it is collected (Finance & Cash Deal).'
                : (function_exists('code_outbox_on') && code_outbox_on()
                    ? ' — the vehicle is off the auction. The Buyer\'s Code is waiting in Sales & money → Codes & test drives: check it and send.'
                    : ' — the vehicle is off the auction and the Buyer\'s Code letter has gone to the client.'))
            : ($action === 'approve' ? 'Payment accepted — the bidder has been told.' : 'Payment rejected — the bidder has been told why.')));
    } elseif ($id > 0 && $action === 'delete') {
        $find = $pdo->prepare('SELECT file_path FROM payments WHERE id = ?');
        $find->execute([$id]);
        if ($path = $find->fetchColumn()) {
            @unlink(APP_ROOT . '/' . $path);
        }
        $pdo->prepare('DELETE FROM payments WHERE id = ?')->execute([$id]);
        flash('success', 'Payment record deleted, along with the uploaded file.');
    }
    redirect(url('admin/payments.php', ['status' => input('status_filter')]));
}

$filter = in_array(input('status'), ['pending', 'approved', 'rejected', 'all'], true) ? input('status') : 'pending';
$where = $filter === 'all' ? '1=1' : 'p.status = ' . $pdo->quote($filter);
$rows = $pdo->query("SELECT p.*, u.first_name, u.last_name, u.email, u.phone, u.bidder_number,
        v.slug, v.year, v.make, v.model, v.stock_code, v.sold_price, a.first_name AS admin_name
    FROM payments p
    JOIN users u ON u.id = p.user_id
    LEFT JOIN vehicles v ON v.id = p.vehicle_id
    LEFT JOIN users a ON a.id = p.decided_by
    WHERE {$where} ORDER BY p.created_at DESC LIMIT 200")->fetchAll();

$counts = ['pending' => 0, 'approved' => 0, 'rejected' => 0];
foreach ($pdo->query('SELECT status, COUNT(*) n FROM payments GROUP BY status') as $row) {
    $counts[$row['status']] = (int) $row['n'];
}

$admin_title = 'Payments';
$admin_nav = 'payments';
require APP_ROOT . '/includes/admin-header.php';
?>

<div class="admin-card table-wrap">
    <h2>Proof of payment</h2>
    <div class="chips-row" style="margin-bottom:1rem">
        <?php foreach (['pending' => 'Waiting (' . $counts['pending'] . ')', 'approved' => 'Accepted (' . $counts['approved'] . ')',
                        'rejected' => 'Rejected (' . $counts['rejected'] . ')', 'all' => 'All'] as $key => $label): ?>
            <a class="cat-pill<?= $filter === $key ? ' active' : '' ?>" href="<?= url('admin/payments.php', ['status' => $key]) ?>"><?= e($label) ?></a>
        <?php endforeach; ?>
    </div>

    <table class="table">
        <thead><tr><th>Slip</th><th>Bidder</th><th>For</th><th>Amount</th><th>Status</th><th>Decision</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $row): ?>
            <tr>
                <td>
                    <?php if (str_starts_with((string) $row['file_type'], 'image/')): ?>
                        <a href="<?= url('admin/proof.php', ['id' => $row['id']]) ?>" target="_blank">
                            <img src="<?= url('admin/proof.php', ['id' => $row['id']]) ?>" alt="Proof of payment" loading="lazy"
                                 style="width:110px;height:80px;object-fit:cover;border-radius:6px;border:1px solid var(--line)">
                        </a>
                    <?php else: ?>
                        <a class="btn btn-outline btn-sm" href="<?= url('admin/proof.php', ['id' => $row['id']]) ?>" target="_blank">
                            <i class="fa-solid fa-file-pdf"></i> Open PDF
                        </a>
                    <?php endif; ?>
                    <br><span class="help"><?= e(format_datetime($row['created_at'], 'j M H:i')) ?></span>
                </td>
                <td>
                    <strong><?= e($row['first_name'] . ' ' . $row['last_name']) ?></strong><br>
                    <span class="help">
                        <?= e((string) $row['bidder_number']) ?><br>
                        <a href="mailto:<?= e($row['email']) ?>"><?= e($row['email']) ?></a><br>
                        <?= e((string) $row['phone']) ?>
                    </span>
                </td>
                <td>
                    <?= e(PAYMENT_KINDS[$row['kind']] ?? $row['kind']) ?>
                    <?php if ($row['status'] === 'pending' && $row['kind'] !== 'deposit' && ($bnInv = buynow_invoice_for_payment($row, (string) $row['email']))): ?>
                        <br><span class="badge" style="background:#e8f1fb;color:#1d4f86"><i class="fa-solid fa-bolt"></i> Cash Deal <?= e((string) $bnInv['invoice_number']) ?> · <?= e(format_rand((float) $bnInv['deposit_amount'])) ?><?= str_contains((string) $bnInv['vehicle_summary'], 'balance after') ? ' (balance) — approving settles it' : ' — approving sends the Buyer\'s Code' ?></span>
                    <?php endif; ?>
                    <?php if ($row['slug']): ?>
                        <br><a class="view-all" href="<?= url('vehicle.php', ['slug' => $row['slug']]) ?>" target="_blank"><?= e(trim($row['year'] . ' ' . $row['make'] . ' ' . $row['model'])) ?></a>
                        <?= $row['sold_price'] !== null ? '<br><span class="help">sold for ' . e(format_rand((float) $row['sold_price'])) . '</span>' : '' ?>
                    <?php endif; ?>
                    <?= $row['reference'] ? '<br><span class="help">ref ' . e($row['reference']) . '</span>' : '' ?>
                </td>
                <td><?= $row['amount'] !== null ? '<strong>' . e(format_rand((float) $row['amount'])) . '</strong>' : '<span class="help">not stated</span>' ?></td>
                <td><span class="status-tag <?= ['pending' => 'yellow', 'approved' => 'green', 'rejected' => 'red'][$row['status']] ?? '' ?>"><?= e($row['status']) ?></span></td>
                <td>
                    <?php if ($row['status'] === 'pending'): ?>
                        <form method="post" class="stack" style="gap:.4rem;min-width:230px">
                            <?= csrf_field() ?>
                            <input type="hidden" name="id" value="<?= (int) $row['id'] ?>">
                            <input type="hidden" name="status_filter" value="<?= e($filter) ?>">
                            <input class="input" name="note" maxlength="255" placeholder="Note for the bidder (needed to reject)">
                            <div class="row" style="gap:.4rem">
                                <button class="btn btn-brand btn-sm" name="action" value="approve" data-confirm="Accept this payment?">Accept</button>
                                <button class="btn btn-outline btn-sm" name="action" value="reject" data-confirm="Reject this payment?">Reject</button>
                            </div>
                        </form>
                    <?php else: ?>
                        <small class="text-muted">
                            <?= e(format_datetime($row['decided_at'], 'j M H:i')) ?>
                            <?= $row['admin_name'] ? '<br>by ' . e($row['admin_name']) : '' ?>
                            <?= $row['note'] ? '<br>“' . e($row['note']) . '”' : '' ?>
                        </small>
                        <form method="post" class="inline-form mt-1">
                            <?= csrf_field() ?>
                            <input type="hidden" name="id" value="<?= (int) $row['id'] ?>">
                            <input type="hidden" name="status_filter" value="<?= e($filter) ?>">
                            <button class="btn btn-outline btn-sm" name="action" value="delete" data-confirm="Delete this record and the uploaded file?">Delete</button>
                        </form>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$rows): ?><tr><td colspan="6" class="text-muted">No <?= e($filter === 'all' ? '' : $filter) ?> payments.</td></tr><?php endif; ?>
        </tbody>
    </table>
    <p class="help mt-1 mb-0">Bidders upload these from <strong>My account → Payments</strong>. The files are private:
       they can only be opened from this page, and the folder is blocked on the web server.</p>
</div>

<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
