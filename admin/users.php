<?php
require_once dirname(__DIR__) . '/config.php';
$me = require_admin();

$pdo = db();

if (is_post()) {
    require_csrf();
    $targetId = (int) input('user_id');
    $action = input('action');
    if ($targetId === (int) $me['id'] && in_array($action, ['suspend', 'make_bidder'], true)) {
        flash('error', 'You cannot suspend or demote your own account.');
    } elseif ($action === 'suspend' || $action === 'activate') {
        $pdo->prepare('UPDATE users SET status = ? WHERE id = ?')->execute([$action === 'suspend' ? 'suspended' : 'active', $targetId]);
        flash('success', $action === 'suspend' ? 'Account suspended — the user can no longer log in or bid.' : 'Account reactivated.');
    } elseif ($action === 'approve_bidder' || $action === 'decline_bidder') {
        $approve = $action === 'approve_bidder';
        $pdo->prepare('UPDATE users SET bidder_status = ?, approved_at = ? WHERE id = ?')
            ->execute([$approve ? 'approved' : 'declined', $approve ? date('Y-m-d H:i:s') : null, $targetId]);
        if ($approve) {
            $who = $pdo->prepare('SELECT * FROM users WHERE id = ?');
            $who->execute([$targetId]);
            if ($bidder = $who->fetch()) {
                mail_after_response(static fn() => mail_bidder_approved($bidder));
            }
        }
        flash('success', $approve
            ? 'Bidder approved — they can place bids straight away.'
            : 'Bidder not approved. They are told to call the office.');
    } elseif ($action === 'deposit_paid') {
        // For somebody who paid at the counter or by EFT without uploading a slip. It
        // issues their bidder number at the same time, because the two go together.
        if (mark_deposit_paid($targetId)) {
            $who = $pdo->prepare('SELECT * FROM users WHERE id = ?');
            $who->execute([$targetId]);
            if ($bidder = $who->fetch()) {
                mail_after_response(static fn() => mail_bidder_approved($bidder));
                flash('success', 'Registration marked as paid. Bidder number ' . $bidder['bidder_number']
                    . ' is active and their bids now count at the hammer.');
            }
        } else {
            flash('info', 'That registration was already marked as paid.');
        }
    } elseif ($action === 'reg_invoice' || $action === 'reg_bank') {
        // Registered but not paid: send the registration deposit invoice with our banking
        // details, or the banking details alone. One open registration invoice per person.
        $who = $pdo->prepare('SELECT * FROM users WHERE id = ?');
        $who->execute([$targetId]);
        $person = $who->fetch();
        if (!$person || !filter_var((string) $person['email'], FILTER_VALIDATE_EMAIL)) {
            flash('error', 'That account has no valid email address.');
        } elseif (!has_tables('invoices')) {
            flash('error', 'Run the database update first (Admin → System check).');
        } else {
            $invoiceId = registration_invoice_for($person, input('reg_size') === 'heavy' ? 'heavy' : 'light', (int) $me['id']);
            // Review first: the admin sees the email and presses Send there.
            redirect(url('admin/invoice-review.php', ['id' => $invoiceId, 'mode' => $action === 'reg_invoice' ? 'invoice_bank' : 'bank',
                'back' => url('admin/users.php', array_filter(['q' => input('q'), 'show' => input('show')]))]));
        }
    } elseif ($action === 'deposit_unpaid') {
        $pdo->prepare('UPDATE users SET deposit_paid_at = NULL WHERE id = ?')->execute([$targetId]);
        flash('success', 'Registration marked as unpaid — their bids no longer count when a lot closes.');
    } elseif ($action === 'make_admin' || $action === 'make_bidder') {
        $pdo->prepare('UPDATE users SET role = ? WHERE id = ?')->execute([$action === 'make_admin' ? 'admin' : 'bidder', $targetId]);
        flash('success', 'Role updated.');
    } elseif ($action === 'reset_password') {
        $password = substr(strtr(base64_encode(random_bytes(9)), '+/=', 'kMq'), 0, 12);
        $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([password_hash($password, PASSWORD_DEFAULT), $targetId]);
        flash('success', "New temporary password: {$password} — share it with the user securely; it won't be shown again.");
    }
    redirect(url('admin/users.php', array_filter(['q' => input('q'), 'show' => input('show')])));
}

$q = input('q');
$where = '1=1';
$params = [];
if ($q !== '') {
    $like = '%' . addcslashes($q, '%_\\') . '%';
    $where = "(CONCAT_WS(' ', first_name, last_name) LIKE ? OR email LIKE ? OR phone LIKE ? OR bidder_number LIKE ? OR company LIKE ?"
        . (has_column('users', 'old_bidder_number') ? " OR old_bidder_number LIKE ?" : '') . ')';
    $params = array_fill(0, has_column('users', 'old_bidder_number') ? 6 : 5, $like);
}
// Show: everyone, or the people who registered and have not paid yet (to send them the invoice).
$show = in_array(input('show'), ['unpaid', 'paid'], true) ? input('show') : '';
if ($show !== '' && has_column('users', 'deposit_paid_at')) {
    $where .= $show === 'unpaid' ? " AND u.role = 'bidder' AND u.deposit_paid_at IS NULL" : ' AND u.deposit_paid_at IS NOT NULL';
}
$unpaidCount = has_column('users', 'deposit_paid_at')
    ? (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'bidder' AND deposit_paid_at IS NULL AND status = 'active'")->fetchColumn() : 0;
$lastRegInvoice = [];
if (has_tables('invoices')) {
    foreach ($pdo->query("SELECT user_id, invoice_number, status, sent_at FROM invoices WHERE kind = 'deposit' AND user_id IS NOT NULL ORDER BY id") as $row) {
        $lastRegInvoice[(int) $row['user_id']] = $row;
    }
}
$stmt = $pdo->prepare("SELECT u.*, (SELECT COUNT(*) FROM bids b WHERE b.user_id = u.id) AS bid_count,
        (SELECT COUNT(*) FROM vehicles v WHERE v.high_bidder_id = u.id AND v.status = 'sold') AS won
    FROM users u WHERE {$where} ORDER BY u.id DESC LIMIT 300");
$stmt->execute($params);
$users = $stmt->fetchAll();

$admin_title = 'Bidders & staff';
$admin_nav = 'users';
require APP_ROOT . '/includes/admin-header.php';
?>

<?php $unverified = bidders_unverified(); ?>
<?php if ($unverified > 0): ?>
    <div class="admin-card" style="border-left:4px solid var(--live)">
        <h2><?= $unverified ?> bidder<?= $unverified === 1 ? '' : 's' ?> with bids but no registration on record</h2>
        <p class="mb-0">Their bids show on the lots but fall away when a lot closes, so the hammer goes to the bid
           behind them. If one of them has paid — at the counter, by EFT, or before this website — press
           <strong>Registration paid</strong> on their row. It issues their bidder number and their bids start
           counting straight away.</p>
    </div>
<?php endif; ?>

<p class="help mb-1"><i class="fa-solid fa-id-card"></i> Sending registration invoices and issuing bidder numbers has its own page: <a href="<?= url('admin/registrations.php') ?>">Registrations</a>.</p>
<div class="chips-row mb-1">
    <a class="cat-pill<?= $show === '' ? ' active' : '' ?>" href="<?= url('admin/users.php', array_filter(['q' => $q])) ?>">Everyone</a>
    <a class="cat-pill<?= $show === 'unpaid' ? ' active' : '' ?>" href="<?= url('admin/users.php', array_filter(['q' => $q, 'show' => 'unpaid'])) ?>">Registered, not paid (<?= $unpaidCount ?>)</a>
    <a class="cat-pill<?= $show === 'paid' ? ' active' : '' ?>" href="<?= url('admin/users.php', array_filter(['q' => $q, 'show' => 'paid'])) ?>">Paid, with bidder number</a>
</div>

<form class="admin-card toolbar" method="get">
    <?php if ($show !== ''): ?><input type="hidden" name="show" value="<?= e($show) ?>"><?php endif; ?>
    <div class="field" style="min-width:320px"><label for="q">Search</label><input class="input" id="q" name="q" value="<?= e($q) ?>" placeholder="Name, email, phone, bidder number or company"></div>
    <button class="btn btn-dark" type="submit">Search</button>
    <span class="help" style="margin-left:auto"><?= count($users) ?> account<?= count($users) === 1 ? '' : 's' ?></span>
</form>

<div class="admin-card table-wrap">
    <table class="table">
        <thead><tr><th>Bidder no.</th><th>Name</th><th>Contact</th><th>Role</th><th>Registration</th><th>Status</th><th>Bids</th><th>Won</th><th>Joined</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($users as $u): ?>
            <tr>
                <td><strong><?= e($u['bidder_number']) ?></strong><?= ($u['bid_mode'] ?? 'self') === 'assisted' ? '<br><span class="status-tag navy" title="The office enters their bids for them">we bid for them</span>' : '' ?></td>
                <td><?= e($u['first_name'] . ' ' . $u['last_name']) ?><?= $u['company'] ? '<br><span class="help">' . e($u['company']) . '</span>' : '' ?></td>
                <td>
                    <a href="mailto:<?= e($u['email']) ?>"><?= e($u['email']) ?></a><br>
                    <span class="help"><?= e($u['phone']) ?><?= !empty($u['alt_phone']) ? ' / ' . e($u['alt_phone']) : '' ?></span>
                    <?php if (!empty($u['id_number']) || !empty($u['address'])): ?>
                        <details class="help" style="margin-top:.3rem">
                            <summary>Registration details</summary>
                            <?= !empty($u['country']) && $u['country'] !== 'ZA' ? e(REGISTER_COUNTRIES[$u['country']] ?? $u['country']) . '<br>' : '' ?>
                            <?= !empty($u['id_number']) ? (!empty($u['country']) && $u['country'] !== 'ZA' ? 'Passport ' : 'ID ') . e($u['id_number']) . '<br>' : '' ?>
                            <?= !empty($u['address']) ? e($u['address']) : '' ?>
                        </details>
                    <?php endif; ?>
                </td>
                <td><span class="status-tag <?= $u['role'] === 'admin' ? 'navy' : '' ?>"><?= e($u['role']) ?></span></td>
                <td>
                    <?php if ($u['role'] === 'admin'): ?>
                        <span class="help">—</span>
                    <?php elseif (!empty($u['deposit_paid_at'])): ?>
                        <span class="status-tag green" title="Their bids count at the hammer">paid</span><br>
                        <span class="help"><?= e(format_datetime($u['deposit_paid_at'], 'j M Y')) ?></span>
                    <?php else: ?>
                        <span class="status-tag red" title="Their bids fall away when a lot closes">not paid</span>
                    <?php endif; ?>
                </td>
                <td>
                    <span class="status-tag <?= $u['status'] === 'active' ? 'green' : 'red' ?>"><?= e($u['status']) ?></span>
                    <?php if (($u['bidder_status'] ?? 'approved') !== 'approved' && $u['role'] !== 'admin'): ?>
                        <br><span class="status-tag <?= $u['bidder_status'] === 'pending' ? 'yellow' : 'red' ?>"><?= e(bidder_status_label($u['bidder_status'])) ?></span>
                    <?php endif; ?>
                </td>
                <td><?= (int) $u['bid_count'] ?></td>
                <td><?= (int) $u['won'] ?></td>
                <td><?= e(format_datetime($u['created_at'], 'j M Y')) ?><br><span class="help">Last login <?= e(format_datetime($u['last_login_at'], 'j M H:i')) ?></span></td>
                <td>
                    <form method="post" class="row" style="flex-wrap:wrap;gap:6px">
                        <?= csrf_field() ?><input type="hidden" name="user_id" value="<?= (int) $u['id'] ?>"><input type="hidden" name="q" value="<?= e($q) ?>"><input type="hidden" name="show" value="<?= e($show) ?>">
                        <?php if ($u['role'] !== 'admin' && empty($u['deposit_paid_at']) && $u['email']): ?>
                            <span class="reg-send">
                                <select class="select" name="reg_size" aria-label="Which registration deposit" style="width:auto">
                                    <option value="light"><?= e(format_rand(registration_deposit('car'))) ?> cars &amp; bakkies</option>
                                    <option value="heavy"><?= e(format_rand(registration_deposit('truck'))) ?> trucks &amp; plant</option>
                                </select>
                                <button class="btn btn-brand btn-sm" name="action" value="reg_invoice" ><i class="fa-solid fa-eye"></i> Invoice + banking</button>
                                <button class="btn btn-outline btn-sm" name="action" value="reg_bank" ><i class="fa-solid fa-building-columns"></i> Banking only</button>
                                <?php if (isset($lastRegInvoice[(int) $u['id']])): $ri = $lastRegInvoice[(int) $u['id']]; ?>
                                    <span class="help">Last: <?= e($ri['invoice_number']) ?> · <?= e(strtolower(INVOICE_STATUSES[$ri['status']] ?? $ri['status'])) ?></span>
                                <?php endif; ?>
                            </span>
                        <?php endif; ?>
                        <?php if (($u['bidder_status'] ?? 'approved') !== 'approved' && $u['role'] !== 'admin'): ?>
                            <button class="btn btn-brand btn-sm" name="action" value="approve_bidder" data-confirm="Approve this bidder? They will be able to place bids.">Approve</button>
                        <?php elseif ($u['role'] !== 'admin'): ?>
                            <button class="btn btn-outline btn-sm" name="action" value="decline_bidder" data-confirm="Stop this bidder from placing bids?">Hold</button>
                        <?php endif; ?>
                        <?php if ($u['role'] !== 'admin' && empty($u['deposit_paid_at'])): ?>
                            <button class="btn btn-brand btn-sm" name="action" value="deposit_paid"
                                    data-confirm="Mark the registration deposit as received? This issues their bidder number and their bids start counting at the hammer.">Registration paid</button>
                        <?php elseif ($u['role'] !== 'admin'): ?>
                            <button class="btn btn-outline btn-sm" name="action" value="deposit_unpaid"
                                    data-confirm="Mark the registration as unpaid? Their bids will stop counting when a lot closes.">Undo paid</button>
                        <?php endif; ?>
                        <?php if ($u['status'] === 'active'): ?>
                            <button class="btn btn-outline btn-sm" name="action" value="suspend" data-confirm="Suspend this account?">Suspend</button>
                        <?php else: ?>
                            <button class="btn btn-outline btn-sm" name="action" value="activate">Activate</button>
                        <?php endif; ?>
                        <?php if ($u['role'] === 'bidder'): ?>
                            <button class="btn btn-outline btn-sm" name="action" value="make_admin" data-confirm="Give this user full admin access?">Make admin</button>
                        <?php else: ?>
                            <button class="btn btn-outline btn-sm" name="action" value="make_bidder" data-confirm="Remove admin access?">Make bidder</button>
                        <?php endif; ?>
                        <button class="btn btn-outline btn-sm" name="action" value="reset_password" data-confirm="Generate a new temporary password for this user?">Reset password</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>

<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
