<?php
require_once dirname(__DIR__) . '/config.php';
require_admin();

$pdo = db();
const ENQUIRY_TYPES = ['contact' => 'Contact', 'sell' => 'Sell a vehicle', 'finance' => 'Finance', 'buy_now' => 'Pre-Auction', 'offer' => 'Offer / pre-auction', 'bidder' => 'Bidder number'];
const ENQUIRY_STATUSES = ['new' => 'New', 'in_progress' => 'In progress', 'closed' => 'Closed'];

if (is_post() && input('action') === 'bank_only') {
    require_csrf();
    $stmt = $pdo->prepare('SELECT * FROM enquiries WHERE id = ?');
    $stmt->execute([(int) input('enquiry_id')]);
    $enquiry = $stmt->fetch();
    if (!$enquiry || !filter_var((string) $enquiry['email'], FILTER_VALIDATE_EMAIL)) {
        flash('error', 'This enquiry has no valid email address.');
    } else {
        $sent = mail_bank_details_only((string) $enquiry['email'], (string) $enquiry['name'],
            mb_substr(trim(input('reference')) ?: payment_reference((string) $enquiry['name']), 0, 40), mb_substr(trim(input('note')), 0, 500));
        if ($sent) {
            $pdo->prepare("UPDATE enquiries SET status = 'in_progress' WHERE id = ? AND status = 'new'")->execute([(int) $enquiry['id']]);
        }
        flash($sent ? 'success' : 'error', $sent
            ? 'Banking details emailed to ' . $enquiry['email'] . '.'
            : 'Not sent — save our banking details in Admin → Invoices, and check Admin → Email.');
    }
    redirect(url('admin/enquiries.php', ['id' => (int) input('enquiry_id')]));
}

if (is_post() && in_array(input('action'), ['bulk_done', 'old_done'], true)) {
    require_csrf();
    if (input('action') === 'old_done') {
        $days = max(7, (int) input('days'));
        $n = $pdo->prepare("UPDATE enquiries SET status = 'closed' WHERE status <> 'closed' AND created_at < NOW() - INTERVAL $days DAY");
        $n->execute();
        flash('success', $n->rowCount() . ' enquiries older than ' . $days . ' days marked done. They are still here under Done.');
    } else {
        $n = 0;
        foreach (array_filter(array_map('intval', (array) ($_POST['ids'] ?? []))) as $id) {
            $n += enquiry_set_done($id, true) ? 1 : 0;
        }
        flash('success', $n . ' marked done.');
    }
    redirect(safe_redirect(input('back'), url('admin/enquiries.php')));
}

if (is_post()) {
    require_csrf();
    if (isset(ENQUIRY_STATUSES[input('status')])) {
        $pdo->prepare('UPDATE enquiries SET status = ? WHERE id = ?')->execute([input('status'), (int) input('enquiry_id')]);
        flash('success', 'Enquiry marked as ' . strtolower(ENQUIRY_STATUSES[input('status')]) . '.');
    }
    redirect(safe_redirect(input('back'), url('admin/enquiries.php')));
}

$detail = null;
if ((int) input('id') > 0) {
    $stmt = $pdo->prepare('SELECT e.*, v.slug, v.year, v.make, v.model, v.stock_code AS vehicle_stock, u.bidder_number
        FROM enquiries e LEFT JOIN vehicles v ON v.id = e.vehicle_id LEFT JOIN users u ON u.id = e.user_id WHERE e.id = ?');
    $stmt->execute([(int) input('id')]);
    $detail = $stmt->fetch() ?: null;
}

$type = isset(ENQUIRY_TYPES[input('type')]) ? input('type') : '';
// Open (new and in progress) unless the office asks for Done or All.
$status = isset(ENQUIRY_STATUSES[input('status_filter')]) || input('status_filter') === 'all' ? input('status_filter') : 'open';
$where = ['1=1'];
$params = [];
if ($type !== '') {
    $where[] = 'e.type = ?';
    $params[] = $type;
}
if ($status === 'open') {
    $where[] = "e.status <> 'closed'";
} elseif ($status !== 'all') {
    $where[] = 'e.status = ?';
    $params[] = $status;
}
$list = $pdo->prepare('SELECT e.*, v.slug, v.year, v.make, v.model, (SELECT COUNT(*) FROM enquiry_files f WHERE f.enquiry_id = e.id) AS files
    FROM enquiries e LEFT JOIN vehicles v ON v.id = e.vehicle_id WHERE ' . implode(' AND ', $where) . ' ORDER BY e.id DESC LIMIT 200');
$list->execute($params);
$enquiries = $list->fetchAll();

$statusTag = ['new' => 'yellow', 'in_progress' => 'navy', 'closed' => 'green'];
$admin_title = $detail ? 'Enquiry #' . $detail['id'] : 'Enquiries';
$admin_nav = 'enquiries';
$admin_actions = $detail ? '<a class="btn btn-outline" href="' . url('admin/enquiries.php') . '"><i class="fa-solid fa-arrow-left"></i> All enquiries</a>' : '';
require APP_ROOT . '/includes/admin-header.php';
?>

<?php if ($detail):
    $details = json_decode((string) $detail['details'], true) ?: [];
    $files = $pdo->prepare('SELECT * FROM enquiry_files WHERE enquiry_id = ?');
    $files->execute([(int) $detail['id']]);
    $photos = $files->fetchAll();
    $whatsapp = preg_replace('/\D/', '', (string) $detail['phone']);
    if (str_starts_with($whatsapp, '0')) {
        $whatsapp = '27' . substr($whatsapp, 1);
    }
?>
    <div class="form-grid" style="align-items:start">
        <div class="admin-card">
            <div class="row" style="justify-content:space-between">
                <h2 class="mb-0"><?= e($detail['subject'] ?: ENQUIRY_TYPES[$detail['type']]) ?></h2>
                <span class="status-tag <?= $statusTag[$detail['status']] ?>"><?= e(ENQUIRY_STATUSES[$detail['status']]) ?></span>
            </div>
            <p class="help"><?= e(ENQUIRY_TYPES[$detail['type']]) ?> · received <?= e(format_datetime($detail['created_at'])) ?></p>
            <ul class="spec-list">
                <li><span>Name</span><span><?= e($detail['name']) ?><?= $detail['bidder_number'] ? ' (' . e($detail['bidder_number']) . ')' : '' ?></span></li>
                <li><span>Phone</span><span><a href="tel:<?= e($detail['phone']) ?>"><?= e($detail['phone'] ?: '—') ?></a></span></li>
                <?php if ($detail['alt_phone']): ?><li><span>Alternative</span><span><?= e($detail['alt_phone']) ?></span></li><?php endif; ?>
                <li><span>Email</span><span><a href="mailto:<?= e($detail['email']) ?>"><?= e($detail['email'] ?: '—') ?></a></span></li>
                <?php if ($detail['location']): ?><li><span>Location</span><span><?= e($detail['location']) ?></span></li><?php endif; ?>
                <?php if ($detail['slug']): ?><li><span>Vehicle</span><span><a href="<?= e(vehicle_url($detail)) ?>" target="_blank"><?= e(vehicle_title($detail)) ?></a></span></li><?php endif; ?>
                <?php if (!empty($details['quote']['token'])): $fs = finance_inhouse_stage($details); ?>
                    <li><span>Finance</span><span><a href="<?= e(finance_inhouse_link($details['quote'], true)) ?>" target="_blank" rel="noopener"><?= e($details['quote']['number']) ?></a>
                        · step <?= $fs['step'] ?>/3 · <?= e($fs['label']) ?><?= !empty($details['choice']) ? ' · ' . (int) $details['choice']['months'] . ' months at R' . e(number_format((float) $details['choice']['monthly'], 2, '.', ' ')) : '' ?></span></li>
                <?php endif; ?>
                <?php foreach ($details as $label => $value): if ($value === null || $value === '' || is_array($value) || in_array($label, ['invoice_id', 'approved_at', 'approval_number'], true)) { continue; } ?>
                    <li><span><?= e(nice_label(str_replace('_', ' ', (string) $label))) ?></span><span><?= e(in_array($label, ['price', 'buy_now_price', 'current_bid', 'deposit'], true) && is_numeric($value) ? format_rand($value) : (string) $value) ?></span></li>
                <?php endforeach; ?>
            </ul>
            <?php if ($detail['message']): ?><h3 class="mt-2">Message</h3><p style="white-space:pre-line"><?= e($detail['message']) ?></p><?php endif; ?>
            <div class="row mt-2">
                <?php if ($detail['phone']): ?><a class="btn btn-brand btn-sm" href="tel:<?= e($detail['phone']) ?>"><i class="fa-solid fa-phone"></i> Call</a><a class="btn btn-outline btn-sm" href="https://wa.me/<?= e($whatsapp) ?>" target="_blank" rel="noopener"><i class="fa-brands fa-whatsapp"></i> WhatsApp</a><?php endif; ?>
                <?php if ($detail['email']): ?><a class="btn btn-outline btn-sm" href="mailto:<?= e($detail['email']) ?>?subject=<?= rawurlencode('Re: ' . ($detail['subject'] ?: 'Your enquiry')) ?>"><i class="fa-solid fa-envelope"></i> Email</a><?php endif; ?>
                <a class="btn btn-outline btn-sm" href="#draft-invoice"><i class="fa-solid fa-file-invoice"></i> Draft an invoice</a>
            </div>
        </div>
        <div>
            <form class="admin-card" method="post">
                <?= csrf_field() ?><input type="hidden" name="enquiry_id" value="<?= (int) $detail['id'] ?>"><input type="hidden" name="back" value="<?= e(url('admin/enquiries.php', ['id' => $detail['id']])) ?>">
                <h2>Status</h2>
                <div class="row">
                    <?php foreach (ENQUIRY_STATUSES as $key => $label): ?>
                        <button class="btn btn-sm <?= $detail['status'] === $key ? 'btn-dark' : 'btn-outline' ?>" name="status" value="<?= $key ?>"><?= e($label) ?></button>
                    <?php endforeach; ?>
                </div>
            </form>
            <?php
            // ── Draft invoice from this enquiry ──────────────────────
            // The registered account (linked, or found by email) supplies the buyer's details;
            // the enquiry type picks what the invoice is for and the amount.
            $account = null;
            if ($detail['user_id']) {
                $find = $pdo->prepare('SELECT * FROM users WHERE id = ?');
                $find->execute([(int) $detail['user_id']]);
                $account = $find->fetch() ?: null;
            } elseif ($detail['email']) {
                $find = $pdo->prepare("SELECT * FROM users WHERE email = ? AND role = 'bidder' LIMIT 1");
                $find->execute([(string) $detail['email']]);
                $account = $find->fetch() ?: null;
            }
            $lotRow = $detail['vehicle_id'] ? find_vehicle(null, (int) $detail['vehicle_id']) : null;
            $draft = invoice_draft_from_enquiry($detail, $details, $account, $lotRow);
            ['kind' => $kind, 'price' => $price, 'deposit' => $deposit, 'name' => $buyerName, 'id_number' => $idNumber,
             'address' => $address, 'note' => $noteText] = $draft;
            $bankSaved = [];
            foreach (BANK_FIELDS as $key => $label) {
                $bankSaved[$key] = setting($key, defined(strtoupper($key)) ? (string) constant(strtoupper($key)) : '');
            }
            ?>
            <form class="admin-card" method="post" action="<?= url('admin/invoices.php') ?>" id="draft-invoice">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="create">
                <input type="hidden" name="enquiry_id" value="<?= (int) $detail['id'] ?>">
                <input type="hidden" name="back" value="<?= e(url('admin/enquiries.php', ['id' => $detail['id']])) ?>">
                <h2><i class="fa-solid fa-file-invoice"></i> Draft an invoice</h2>
                <?php if ($detail['type'] === 'finance' && finance_quote_email_state($details, (string) $detail['email'])['state'] !== 'sent'): ?>
                    <div class="callout callout-warn mb-1"><i class="fa-solid fa-triangle-exclamation"></i>
                        <div><strong>This client has no quotation by email yet.</strong> Send it first, so they have the figures before the invoice —
                            <a href="<?= url('admin/finance.php') ?>#applications">Admin → Finance → Send quotation</a>.</div></div>
                <?php endif; ?>
                <p class="help">Filled in from this enquiry<?= $account ? ' and the client\'s registration' . ($account['bidder_number'] ? ' (' . e($account['bidder_number']) . ')' : '') : '' ?>. Check it, then save or send.</p>
                <div class="form-grid">
                    <div class="field"><label>What for</label>
                        <select class="select" name="kind">
                            <?php foreach (INVOICE_KINDS as $key => $label): ?><option value="<?= e($key) ?>"<?= $kind === $key ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
                        </select></div>
                    <div class="field"<?= $kind === 'deposit' ? ' hidden' : '' ?>><label>Lot</label>
                        <input class="input" name="lot" value="<?= e((string) ($lotRow['slug'] ?? '')) ?>" placeholder="No particular lot" readonly>
                        <?php if ($lotRow): ?><span class="help"><?= e(vehicle_title($lotRow)) ?></span><?php else: ?><input type="hidden" name="vehicle_summary" value="<?= e($kind === 'deposit' ? 'Bidder registration deposit' : (string) ($detail['subject'] ?? '')) ?>"><?php endif; ?></div>
                    <input type="hidden" name="user_id" value="<?= (int) ($account['id'] ?? 0) ?: '' ?>">
                    <div class="field"><label>Buyer name</label><input class="input" name="buyer_name" value="<?= e($buyerName) ?>" required></div>
                    <div class="field"><label>Email</label><input class="input" type="email" name="buyer_email" value="<?= e((string) ($account['email'] ?? $detail['email'])) ?>"></div>
                    <div class="field"><label>Phone</label><input class="input" name="buyer_phone" value="<?= e((string) ($account['phone'] ?? $detail['phone'])) ?>"></div>
                    <div class="field"><label>ID or passport</label><input class="input" name="buyer_id_number" value="<?= e($idNumber) ?>"></div>
                    <div class="field field-full"><label>Address</label><input class="input" name="buyer_address" value="<?= e($address) ?>"></div>
                    <div class="field"><label><?= $kind === 'deposit' ? 'Registration deposit (R)' : 'Vehicle price (R)' ?></label><input class="input" name="total_price" inputmode="decimal" value="<?= $price > 0 ? (int) round($price) : '' ?>" placeholder="Amount"></div>
                    <?php if ($kind !== 'deposit'): ?>
                    <div class="field"><label><?= $kind === 'finance' ? 'Approval deposit (R)' : 'Reservation amount (R)' ?></label><input class="input" name="deposit_amount" inputmode="decimal" value="<?= $deposit > 0 ? (int) round($deposit) : '' ?>" placeholder="Default"></div>
                    <?php endif; ?>
                    <div class="field"><label>Valid for (days)</label><input class="input" type="number" name="valid_days" min="1" max="60" value="7"></div>
                    <div class="field field-full"><label>Note on the invoice</label><textarea class="textarea" name="notes" rows="2"><?= e($noteText) ?></textarea></div>
                </div>
                <details class="mt-2">
                    <summary><strong>Banking details</strong> <span class="help">— sent with "invoice + banking"</span></summary>
                    <div class="form-grid mt-1">
                        <?php foreach (BANK_FIELDS as $key => $label): ?>
                            <div class="field"><label><?= e($label) ?></label><input class="input" name="<?= e($key) ?>" value="<?= e($bankSaved[$key]) ?>"></div>
                        <?php endforeach; ?>
                    </div>
                    <label class="mt-1" style="display:flex;gap:.4rem;align-items:center"><input type="checkbox" name="save_bank" value="1" checked> Save these as our banking details</label>
                </details>
                <div class="row mt-2" style="gap:8px;flex-wrap:wrap">
                    <button class="btn btn-brand" type="submit" name="send" value="invoice_bank"><i class="fa-solid fa-eye"></i> Create &amp; review (invoice + banking)</button>
                    <button class="btn btn-outline" type="submit" name="send" value="invoice"><i class="fa-solid fa-eye"></i> Create &amp; review (invoice only)</button>
                    <button class="btn btn-outline" type="submit" name="send" value=""><i class="fa-solid fa-floppy-disk"></i> Save as draft</button>
                </div>
                <p class="help mt-1 mb-0">Nothing is emailed until you have seen the email on the next screen and pressed Send.</p>
                <div>
                </div>
            </form>

            <form class="admin-card" method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="bank_only">
                <input type="hidden" name="enquiry_id" value="<?= (int) $detail['id'] ?>">
                <h2><i class="fa-solid fa-building-columns"></i> Send banking details only</h2>
                <p class="help">Emails our saved banking details to <?= e($detail['email'] ?: 'this client (no email on the enquiry)') ?>, with the fraud warning.</p>
                <div class="form-grid">
                    <div class="field"><label>Payment reference</label><input class="input" name="reference" value="<?= e(payment_reference((string) $detail['name']) ?: 'ENQ-' . (int) $detail['id']) ?>"></div>
                    <div class="field field-full"><label>Note (optional)</label><textarea class="textarea" name="note" rows="2" placeholder="e.g. Please pay the R10 500 registration deposit"></textarea></div>
                </div>
                <button class="btn btn-dark mt-1" type="submit"<?= $detail['email'] ? '' : ' disabled' ?>><i class="fa-solid fa-paper-plane"></i> Email banking details</button>
            </form>

            <?php if ($photos): ?>
                <div class="admin-card">
                    <h2>Photos (<?= count($photos) ?>)</h2>
                    <div class="image-admin-grid">
                        <?php foreach ($photos as $photo): ?>
                            <a class="image-admin-item" href="<?= e(media($photo['path'])) ?>" target="_blank"><img src="<?= e(media($photo['path'])) ?>" alt="<?= e($photo['original_name']) ?>" loading="lazy"></a>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </div>
<?php else: ?>
    <form class="admin-card toolbar" method="get">
        <div class="field"><label for="type">Type</label><select class="select" id="type" name="type"><option value="">All types</option><?php foreach (ENQUIRY_TYPES as $key => $label): ?><option value="<?= $key ?>"<?= $type === $key ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
        <div class="field"><label for="status_filter">Status</label><select class="select" id="status_filter" name="status_filter"><option value="open"<?= $status === 'open' ? ' selected' : '' ?>>Open (new and in progress)</option><option value="all"<?= $status === 'all' ? ' selected' : '' ?>>All</option><?php foreach (ENQUIRY_STATUSES as $key => $label): ?><option value="<?= $key ?>"<?= $status === $key ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
        <button class="btn btn-dark" type="submit">Filter</button>
    </form>
    <form class="admin-card inbox-old" method="post">
        <?= csrf_field() ?><input type="hidden" name="action" value="old_done"><input type="hidden" name="back" value="<?= e($_SERVER['REQUEST_URI'] ?? '') ?>">
        <span><i class="fa-solid fa-broom"></i> <strong>Clear the old ones:</strong> mark everything older than</span>
        <select class="select" name="days"><option value="14">2 weeks</option><option value="30" selected>30 days</option><option value="60">60 days</option><option value="90">90 days</option></select>
        <button class="btn btn-outline btn-sm" data-confirm="Mark every open enquiry older than this done? Nothing is deleted.">Mark done</button>
        <span class="help">Nothing is deleted — they move to Done.</span>
    </form>
    <form class="admin-card table-wrap" method="post" id="inbox-list">
        <?= csrf_field() ?><input type="hidden" name="action" value="bulk_done"><input type="hidden" name="back" value="<?= e($_SERVER['REQUEST_URI'] ?? '') ?>">
        <div class="inbox-bulk"><label class="check"><input type="checkbox" data-check-all> <span>Select all</span></label>
            <button class="btn btn-brand btn-sm" type="submit"><i class="fa-solid fa-check"></i> Mark ticked done</button></div>
        <table class="table">
            <thead><tr><th></th><th>Received</th><th>Type</th><th>From</th><th>Subject</th><th>Status</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($enquiries as $row): ?>
                <tr>
                    <td><?php if ($row['status'] !== 'closed'): ?><input type="checkbox" name="ids[]" value="<?= (int) $row['id'] ?>" aria-label="Select"><?php endif; ?></td>
                    <td><?= e(format_datetime($row['created_at'], 'j M Y H:i')) ?></td>
                    <td><span class="status-tag"><?= e(ENQUIRY_TYPES[$row['type']]) ?></span></td>
                    <td><strong><a href="<?= e(client_file_url((string) $row['email'], (string) $row['phone'])) ?>" title="Open the client file"><?= e($row['name']) ?></a></strong><br><span class="help"><?= e($row['phone']) ?> <?= e($row['email']) ?></span></td>
                    <td><?= e($row['subject'] ?: '—') ?><?= (int) $row['files'] ? ' <span class="chip"><i class="fa-solid fa-camera"></i> ' . (int) $row['files'] . '</span>' : '' ?></td>
                    <td><span class="status-tag <?= $statusTag[$row['status']] ?>"><?= e(ENQUIRY_STATUSES[$row['status']]) ?></span></td>
                    <td><a class="btn btn-outline btn-sm" href="<?= url('admin/enquiries.php', ['id' => $row['id']]) ?>">Open</a></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$enquiries): ?><tr><td colspan="7" class="text-muted"><?= $status === 'open' ? 'Inbox clear — nothing open.' : 'No enquiries match.' ?></td></tr><?php endif; ?>
            </tbody>
        </table>
    </form>
    <script>document.querySelector('[data-check-all]')?.addEventListener('change', e => document.querySelectorAll('#inbox-list input[name="ids[]"]').forEach(b => b.checked = e.target.checked));</script>
<?php endif; ?>

<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
