<?php
/**
 * Admin → Banking requests. A registered bidder asks for the company's banking details
 * from their account page; nothing is shown to them until it is approved here.
 */
require_once dirname(__DIR__) . '/config.php';
require_admin();

if (!has_tables('bank_requests')) {
    $admin_title = 'Banking requests';
    $admin_nav = 'bank';
    require APP_ROOT . '/includes/admin-header.php';
    echo database_update_notice('Banking requests');
    require APP_ROOT . '/includes/admin-footer.php';
    exit;
}

$pdo = db();
$me = current_user();

if (is_post()) {
    require_csrf();
    $id = (int) input('id');
    $action = input('action');
    $note = mb_substr(input('note'), 0, 255) ?: null;

    if ($action === 'bank_settings') {
        foreach (['bank_name', 'bank_account_name', 'bank_account_number', 'bank_account_type',
                  'bank_branch_code', 'bank_swift'] as $key) {
            set_setting($key, mb_substr(input($key), 0, 120));
        }
        flash('success', 'Banking details saved. Only bidders whose request you approve can see them.');
        redirect(url('admin/bank-requests.php'));
    }

    if ($id > 0 && in_array($action, ['approve', 'decline'], true)) {
        // Finance fills in the details for this payment; they are kept with the request so
        // the bidder always sees exactly what they were given.
        $filled = [];
        foreach (array_keys(BANK_FIELDS) as $key) {
            $filled[$key] = mb_substr(input($key), 0, 120);
        }
        if ($action === 'approve' && ($filled['bank_name'] === '' || $filled['bank_account_number'] === '')) {
            flash('error', 'Fill in at least the bank and the account number before you approve the request.');
            redirect(url('admin/bank-requests.php', ['status' => input('status_filter')]));
        }
        $pdo->prepare('UPDATE bank_requests SET status = ?, note = ?, details = ?, decided_at = NOW(), decided_by = ? WHERE id = ?')
            ->execute([$action === 'approve' ? 'approved' : 'declined', $note,
                $action === 'approve' ? json_encode($filled, JSON_UNESCAPED_UNICODE) : null, (int) $me['id'], $id]);
        if ($action === 'approve') {
            $who = $pdo->prepare('SELECT u.*, r.details AS request_details FROM users u JOIN bank_requests r ON r.user_id = u.id WHERE r.id = ?');
            $who->execute([$id]);
            if ($bidder = $who->fetch()) {
                $released = bank_request_details(['details' => $bidder['request_details']]);
                mail_after_response(static fn() => mail_bank_details($bidder, (string) $note, $released));
                // Not registered yet: their registration invoice goes with the banking details, so they know what to pay.
                if (empty($bidder['bidder_number']) && has_tables('invoices') && filter_var((string) $bidder['email'], FILTER_VALIDATE_EMAIL)) {
                    $regInvoice = find_invoice(registration_invoice_for($bidder, 'light', (int) $me['id']));
                    if ($regInvoice && in_array($regInvoice['status'], ['draft', 'sent'], true)) {
                        set_invoice_status((int) $regInvoice['id'], 'sent', (int) $me['id']);
                        mail_after_response(static fn() => mail_invoice($regInvoice, invoice_link($regInvoice), false));
                        $sentInvoice = (string) $regInvoice['invoice_number'];
                    }
                }
            }
        }
        flash('success', $action === 'approve'
            ? 'Approved — the bidder can now see the banking details on their account page.' . (isset($sentInvoice) ? ' Registration invoice ' . $sentInvoice . ' was emailed with them.' : '')
            : 'Declined. The bidder sees your note and can ask again.');
    }
    redirect(url('admin/bank-requests.php', ['status' => input('status_filter')]));
}

$filter = in_array(input('status'), ['pending', 'approved', 'declined', 'all'], true) ? input('status') : 'pending';
$where = $filter === 'all' ? '1=1' : 'r.status = ' . $pdo->quote($filter);
$rows = $pdo->query("SELECT r.*, u.first_name, u.last_name, u.email, u.phone, u.bidder_number, u.bidder_status,
        u.id_number, v.slug AS vehicle_slug, v.make, v.model, v.year, a.first_name AS admin_name
    FROM bank_requests r
    JOIN users u ON u.id = r.user_id
    LEFT JOIN vehicles v ON v.id = r.vehicle_id
    LEFT JOIN users a ON a.id = r.decided_by
    WHERE {$where} ORDER BY r.created_at DESC LIMIT 200")->fetchAll();

$counts = ['pending' => 0, 'approved' => 0, 'declined' => 0];
foreach ($pdo->query('SELECT status, COUNT(*) n FROM bank_requests GROUP BY status') as $row) {
    $counts[$row['status']] = (int) $row['n'];
}

$admin_title = 'Banking requests';
$admin_nav = 'bank';
require APP_ROOT . '/includes/admin-header.php';
?>

<form class="admin-card" method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="bank_settings">
    <h2>Usual banking details</h2>
    <p>Optional. Whatever you save here is filled in for you on every new request, and it is what the
       pre-auction and finance emails quote. Finance can still change the details on each request before
       approving it. Leave it blank and finance fills in every request by hand.</p>
    <div class="form-grid">
        <div class="field"><label for="bank_name">Bank</label><input class="input" id="bank_name" name="bank_name" value="<?= e(setting('bank_name', BANK_NAME)) ?>" placeholder="e.g. FNB"></div>
        <div class="field"><label for="bank_account_name">Account name</label><input class="input" id="bank_account_name" name="bank_account_name" value="<?= e(setting('bank_account_name', BANK_ACCOUNT_NAME)) ?>"></div>
        <div class="field"><label for="bank_account_number">Account number</label><input class="input" id="bank_account_number" name="bank_account_number" value="<?= e(setting('bank_account_number', BANK_ACCOUNT_NUMBER)) ?>"></div>
        <div class="field"><label for="bank_account_type">Account type</label><input class="input" id="bank_account_type" name="bank_account_type" value="<?= e(setting('bank_account_type', BANK_ACCOUNT_TYPE)) ?>" placeholder="Cheque / Current"></div>
        <div class="field"><label for="bank_branch_code">Branch code</label><input class="input" id="bank_branch_code" name="bank_branch_code" value="<?= e(setting('bank_branch_code', BANK_BRANCH_CODE)) ?>"></div>
        <div class="field"><label for="bank_swift">SWIFT / BIC</label><input class="input" id="bank_swift" name="bank_swift" value="<?= e(setting('bank_swift', BANK_SWIFT)) ?>"></div>
    </div>
    <button class="btn btn-brand mt-2" type="submit"><i class="fa-solid fa-floppy-disk"></i> Save usual details</button>
    <p class="help mt-1 mb-0">They are kept in the database. To keep them out of it, leave these blank and set
       <code>BANK_NAME</code>, <code>BANK_ACCOUNT_NUMBER</code> and the rest in the <code>.env</code> file instead.</p>
</form>

<div class="admin-card table-wrap">
    <h2>Requests</h2>
    <div class="chips-row" style="margin-bottom:1rem">
        <?php foreach (['pending' => 'Pending (' . $counts['pending'] . ')', 'approved' => 'Approved (' . $counts['approved'] . ')', 'declined' => 'Declined (' . $counts['declined'] . ')', 'all' => 'All'] as $key => $label): ?>
            <a class="cat-pill<?= $filter === $key ? ' active' : '' ?>" href="<?= url('admin/bank-requests.php', ['status' => $key]) ?>"><?= e($label) ?></a>
        <?php endforeach; ?>
    </div>

    <table class="table">
        <thead><tr><th>Bidder</th><th>Asked for</th><th>When</th><th>Status</th><th>Decision</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $row): ?>
            <tr>
                <td>
                    <strong><?= e($row['first_name'] . ' ' . $row['last_name']) ?></strong><br>
                    <small class="text-muted">
                        <?= e($row['bidder_number'] ?: 'no bidder number') ?>
                        &middot; <?= e(bidder_status_label($row['bidder_status'])) ?><br>
                        <a href="mailto:<?= e($row['email']) ?>"><?= e($row['email']) ?></a>
                        <?= $row['phone'] ? '<br><a href="tel:' . e($row['phone']) . '">' . e($row['phone']) . '</a>' : '' ?>
                        <?= $row['id_number'] ? '<br>ID ' . e($row['id_number']) : '' ?>
                    </small>
                </td>
                <td>
                    <?= $row['reason'] ? e($row['reason']) : '<span class="text-muted">Not stated</span>' ?>
                    <?php if ($row['vehicle_slug']): ?>
                        <br><a class="view-all" href="<?= url('vehicle.php', ['slug' => $row['vehicle_slug']]) ?>" target="_blank"><?= e(trim($row['year'] . ' ' . $row['make'] . ' ' . $row['model'])) ?></a>
                    <?php endif; ?>
                </td>
                <td><?= e(format_datetime($row['created_at'], 'j M Y H:i')) ?></td>
                <td><span class="status-tag <?= ['pending' => 'yellow', 'approved' => 'green', 'declined' => 'red'][$row['status']] ?? '' ?>"><?= e($row['status']) ?></span></td>
                <td>
                    <?php if ($row['status'] === 'pending'): ?>
                        <form method="post" class="stack" style="gap:.4rem;min-width:240px">
                            <?= csrf_field() ?>
                            <input type="hidden" name="id" value="<?= (int) $row['id'] ?>">
                            <input type="hidden" name="status_filter" value="<?= e($filter) ?>">
                            <?php foreach (BANK_FIELDS as $key => $label): ?>
                                <input class="input" name="<?= e($key) ?>" maxlength="120" aria-label="<?= e($label) ?>"
                                       placeholder="<?= e($label) ?>" value="<?= e(setting($key, (string) constant(strtoupper($key)))) ?>">
                            <?php endforeach; ?>
                            <input class="input" name="note" maxlength="255" placeholder="Note for the bidder (optional)">
                            <div class="row" style="gap:.4rem">
                                <button class="btn btn-brand btn-sm" name="action" value="approve" data-confirm="Release the banking details to this bidder?">Approve</button>
                                <button class="btn btn-outline btn-sm" name="action" value="decline">Decline</button>
                            </div>
                        </form>
                    <?php else: ?>
                        <small class="text-muted">
                            <?= e(format_datetime($row['decided_at'], 'j M Y H:i')) ?>
                            <?= $row['admin_name'] ? '<br>by ' . e($row['admin_name']) : '' ?>
                            <?= $row['note'] ? '<br>“' . e($row['note']) . '”' : '' ?>
                            <?php if ($row['status'] === 'approved'): foreach (bank_request_details($row) as $label => $value): ?>
                                <br><?= e($label) ?>: <?= e($value) ?>
                            <?php endforeach; endif; ?>
                        </small>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$rows): ?><tr><td colspan="5" class="text-muted">No <?= e($filter === 'all' ? '' : $filter) ?> requests.</td></tr><?php endif; ?>
        </tbody>
    </table>
    <p class="help mt-1 mb-0">Bidders ask from <strong>My account → Banking details</strong>. They never see an account
       number until you approve the request here.</p>
</div>

<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
