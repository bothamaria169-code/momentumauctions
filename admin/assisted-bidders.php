<?php
/**
 * Admin → Bidders we bid for.
 *
 * Register a customer who cannot bid online themselves, keep their details, and enter
 * their bids as they phone them in. On the website they are ordinary bidders — their
 * bids show in the ticker and the bid history like anybody else's.
 */
require_once dirname(__DIR__) . '/config.php';
require_admin();

if (!has_column('users', 'bid_mode')) {
    $admin_title = 'Bidders we bid for';
    $admin_nav = 'assisted';
    require APP_ROOT . '/includes/admin-header.php';
    echo database_update_notice('Bidders we bid for');
    require APP_ROOT . '/includes/admin-footer.php';
    exit;
}
require_once APP_ROOT . '/includes/assisted-bidders.php';

$pdo = db();
$staffId = user_id();
$practice = null;

if (is_post()) {
    require_csrf();
    $action = input('action');
    $id = (int) input('id');

    if ($action === 'add') {
        $result = assisted_add([
            'first_name'    => input('first_name'),
            'last_name'     => input('last_name'),
            'email'         => input('email'),
            'phone'         => input('phone'),
            'alt_phone'     => input('alt_phone'),
            'id_number'     => input('id_number'),
            'address'       => input('address'),
            'company'       => input('company'),
            'assist_reason' => input('assist_reason_other') !== '' ? input('assist_reason_other') : input('assist_reason'),
            'registered_on' => input('registered_on'),
        ]);
        flash($result['ok'] ? 'success' : 'error', $result['ok']
            ? trim(input('first_name') . ' ' . input('last_name')) . ' is registered as bidder '
                . $result['bidder_number'] . ', with their registration marked as paid, so every bid you enter '
                . 'for them counts when the lot closes.'
            : (string) $result['error']);
    } elseif ($action === 'save') {
        $ok = assisted_save($id, [
            'first_name'    => input('first_name'),
            'last_name'     => input('last_name'),
            'phone'         => input('phone'),
            'alt_phone'     => input('alt_phone'),
            'id_number'     => input('id_number'),
            'address'       => input('address'),
            'company'       => input('company'),
            'assist_reason' => input('assist_reason_other') !== '' ? input('assist_reason_other') : input('assist_reason'),
        ]);
        if ($ok) {
            assisted_set_registered($id, input('registered_on'));
        }
        flash($ok ? 'success' : 'error', $ok ? 'Details saved.' : 'That bidder could not be found.');
    } elseif ($action === 'activate' || $action === 'deactivate') {
        $ok = assisted_set_status($id, $action === 'activate' ? 'active' : 'suspended');
        flash($ok ? 'success' : 'error', $ok
            ? ($action === 'activate' ? 'Bidder reinstated.' : 'Bidder suspended — no more bids can be entered for them.')
            : 'That bidder could not be found.');
    } elseif ($action === 'hand_back') {
        $ok = assisted_set_mode($id, 'self');
        flash($ok ? 'success' : 'error', $ok
            ? 'Handed back. They keep their bidder number, their history and their paid-up registration, and now bid online themselves.'
            : 'That bidder could not be found.');
    } elseif ($action === 'take_over') {
        $ok = assisted_set_mode((int) input('take_over_id'), 'assisted');
        flash($ok ? 'success' : 'error', $ok
            ? 'Added. The office can now enter bids for them, and their registration is marked as paid so those bids count at the hammer.'
            : 'Choose a bidder from the list first.');
    } elseif ($action === 'delete') {
        $result = assisted_delete($id);
        flash($result['ok'] ? 'success' : 'error', $result['ok']
            ? 'Account deleted, along with ' . $result['bids'] . ' bid(s) it had placed.'
            : (string) $result['error']);
    } elseif ($action === 'create_batch') {
        $made = assisted_create_batch((int) input('count', '10'));
        flash('success', $made . ' office account(s) created. Rename each one as a real customer registers.');
    } elseif ($action === 'clear_practice') {
        $removed = assisted_clear_bids();
        flash('success', $removed . ' bid(s) taken back. The lots are where they were before.');
    } elseif ($action === 'bid' || $action === 'practice') {
        $lot = assisted_find_lot(input('lot_ref') !== '' ? input('lot_ref') : input('lot'));
        if (!$lot) {
            flash('error', 'Could not find that lot. Pick one from the list, or paste its stock code.');
        } elseif ($action === 'practice') {
            $practice = assisted_practice_round((int) $lot['id'], (int) input('rounds', '5'), $staffId);
            flash($practice['placed'] > 0 ? 'success' : 'error',
                $practice['placed'] . ' practice bid(s) placed on ' . vehicle_title($lot) . '.');
        } else {
            $bidderId = (int) input('bidder_id');
            $channel = isset(BID_CHANNELS[input('channel')]) ? input('channel') : 'phone';
            $state = live_state($lot);
            $amount = (float) preg_replace('/[^\d.]/', '', input('amount')) ?: (float) ($state['next_bid'] ?? 0);
            if ($bidderId <= 0) {
                flash('error', 'Choose who the bid is for.');
            } else {
                $result = place_bid((int) $lot['id'], $bidderId, $amount, $channel, $staffId);
                flash(!empty($result['ok']) ? 'success' : 'error', !empty($result['ok'])
                    ? 'Bid of ' . format_rand($result['amount']) . ' placed on ' . vehicle_title($lot)
                        . ' for that bidder' . (!empty($result['extended']) ? ' — the lot was extended by two minutes.' : '.')
                    : 'Bid refused: ' . ($result['error'] ?? 'unknown reason'));
            }
        }
    }
    if ($action !== 'practice') {
        redirect(url('admin/assisted-bidders.php'));
    }
}

$bidders = assisted_users();
$editing = null;
if ((int) input('edit') > 0) {
    foreach ($bidders as $row) {
        if ((int) $row['id'] === (int) input('edit')) {
            $editing = $row;
        }
    }
}

$lots = $pdo->query("SELECT id, slug, stock_code, lot_number, year, make, model, current_bid, starting_bid, auction_ends_at
    FROM vehicles WHERE status = 'active' ORDER BY auction_ends_at ASC LIMIT 200")->fetchAll();
$selfBidders = $pdo->query("SELECT id, bidder_number, first_name, last_name, email FROM users
    WHERE role = 'bidder' AND bid_mode = 'self' AND status = 'active'
    ORDER BY first_name, last_name LIMIT 500")->fetchAll();
$officeBids = (int) $pdo->query('SELECT COUNT(*) FROM bids b JOIN users u ON u.id = b.user_id
    WHERE u.is_demo = 1')->fetchColumn();
$assistedBids = (int) $pdo->query("SELECT COUNT(*) FROM bids WHERE placed_by IS NOT NULL")->fetchColumn();
$leading = (int) $pdo->query("SELECT COUNT(*) FROM vehicles v JOIN users u ON u.id = v.high_bidder_id
    WHERE v.status = 'active' AND u.bid_mode = 'assisted'")->fetchColumn();
$recent = assisted_recent_bids(25);
$currentReason = (string) ($editing['assist_reason'] ?? 'Bids by phone');

$admin_title = 'Bidders we bid for';
$admin_nav = 'assisted';
require APP_ROOT . '/includes/admin-header.php';
?>

<div class="stat-cards">
    <div class="stat-card"><div class="num"><?= count($bidders) ?></div><div class="label">Bidders on this list</div></div>
    <div class="stat-card"><div class="num"><?= number_format($assistedBids) ?></div><div class="label">Bids entered by staff</div></div>
    <div class="stat-card"><div class="num"><?= number_format($leading) ?></div><div class="label">Lots they are leading</div></div>
    <div class="stat-card"><div class="num"><?= number_format($officeBids) ?></div><div class="label">Bids from office accounts</div></div>
</div>

<div class="admin-card" style="border-left:4px solid var(--brand)">
    <h2>How this page works</h2>
    <p class="mb-0">Some of our buyers do not bid online — they phone, or they sit with us at the counter. Register each
       one here and the office enters their bids for them. <strong>On the website they are ordinary bidders:</strong> their
       bids appear in the ticker and in the bid history like everybody else's, and they count towards the registered-bidder
       figure on the home page. The only difference is in our own records, where every bid shows which staff member typed
       it in. A bidder who later wants to bid online themselves can be handed back without losing their number or their history.</p>
</div>

<div class="form-grid" style="align-items:start">
    <form class="admin-card" method="post" id="bidder-form">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="<?= $editing ? 'save' : 'add' ?>">
        <?php if ($editing): ?><input type="hidden" name="id" value="<?= (int) $editing['id'] ?>"><?php endif; ?>
        <h2><?= $editing ? 'Edit ' . e($editing['first_name'] . ' ' . $editing['last_name']) : 'Register a bidder we bid for' ?></h2>
        <p><?= $editing
            ? 'Their bidder number and their bid history stay as they are.'
            : 'Take their details over the phone or at the counter. They get a normal bidder number straight away.' ?></p>

        <div class="form-grid">
            <div class="field">
                <label for="first_name">First name</label>
                <input class="input" id="first_name" name="first_name" required maxlength="80"
                       value="<?= e($editing['first_name'] ?? '') ?>">
            </div>
            <div class="field">
                <label for="last_name">Surname</label>
                <input class="input" id="last_name" name="last_name" required maxlength="80"
                       value="<?= e($editing['last_name'] ?? '') ?>">
            </div>
            <div class="field">
                <label for="phone">Phone</label>
                <input class="input" id="phone" name="phone" type="tel" maxlength="40"
                       value="<?= e($editing['phone'] ?? '') ?>" placeholder="082 123 4567">
            </div>
            <div class="field">
                <label for="registered_on">Registered on</label>
                <input class="input" id="registered_on" name="registered_on" type="date" max="<?= date('Y-m-d') ?>"
                       value="<?= e(!empty($editing['created_at']) ? date('Y-m-d', strtotime((string) $editing['created_at'])) : '') ?>">
                <span class="help">The day they registered with us. Blank = today.</span>
            </div>
            <div class="field">
                <label for="alt_phone">Second number</label>
                <input class="input" id="alt_phone" name="alt_phone" type="tel" maxlength="40"
                       value="<?= e($editing['alt_phone'] ?? '') ?>" placeholder="Family member or office">
            </div>
            <?php if (!$editing): ?>
                <div class="field">
                    <label for="email">E-mail <span class="help">(optional)</span></label>
                    <input class="input" id="email" name="email" type="email" maxlength="190"
                           placeholder="Leave blank if they do not use e-mail">
                    <span class="help">Fill it in and they get outbid notices themselves. Leave it blank and the office
                        takes those calls — nothing can then be sent to them by mistake.</span>
                </div>
            <?php else: ?>
                <div class="field">
                    <label>E-mail</label>
                    <input class="input" value="<?= e($editing['email']) ?>" disabled>
                    <span class="help"><?= str_ends_with((string) $editing['email'], OFFICE_MAIL_DOMAIN)
                        ? 'A placeholder address — no e-mail can reach them, so phone them when they are outbid.'
                        : 'Change an e-mail address on Bidders &amp; staff.' ?></span>
                </div>
            <?php endif; ?>
            <div class="field">
                <label for="id_number">ID or passport number</label>
                <input class="input" id="id_number" name="id_number" maxlength="30"
                       value="<?= e($editing['id_number'] ?? '') ?>">
                <span class="help">Needed for FICA before they can collect a vehicle.</span>
            </div>
            <div class="field">
                <label for="company">Company <span class="help">(if they buy for one)</span></label>
                <input class="input" id="company" name="company" maxlength="150"
                       value="<?= e($editing['company'] ?? '') ?>">
            </div>
        </div>

        <div class="field">
            <label for="address">Address</label>
            <input class="input" id="address" name="address" maxlength="255" value="<?= e($editing['address'] ?? '') ?>">
        </div>

        <div class="form-grid">
            <div class="field">
                <label for="assist_reason">Why we bid for them</label>
                <select class="select" id="assist_reason" name="assist_reason">
                    <?php foreach (ASSIST_REASONS as $reason): ?>
                        <option value="<?= e($reason) ?>"<?= $currentReason === $reason ? ' selected' : '' ?>><?= e($reason) ?></option>
                    <?php endforeach; ?>
                </select>
                <span class="help">Staff see this next to their name so whoever answers the phone knows the arrangement.</span>
            </div>
            <div class="field">
                <label for="assist_reason_other">…or write your own</label>
                <input class="input" id="assist_reason_other" name="assist_reason_other" maxlength="190"
                       placeholder="<?= in_array($currentReason, ASSIST_REASONS, true) ? 'Leave blank to use the list' : e($currentReason) ?>">
            </div>
        </div>

        <div class="row mt-2">
            <button class="btn btn-brand" type="submit">
                <i class="fa-solid <?= $editing ? 'fa-floppy-disk' : 'fa-user-plus' ?>"></i>
                <?= $editing ? 'Save details' : 'Register this bidder' ?>
            </button>
            <?php if ($editing): ?>
                <a class="btn btn-outline" href="<?= url('admin/assisted-bidders.php') ?>">Cancel</a>
            <?php endif; ?>
        </div>
    </form>

    <div class="stack">
        <?php // The bids themselves are placed on the Bid desk: pick the vehicle by its photo, then who it is for.
        $deskLots = fetch_vehicles("v.status = 'active' AND v.auction_ends_at > NOW()", [], 'v.auction_ends_at ASC', 8); ?>
        <div class="admin-card">
            <h2 class="mb-0">Place a bid for somebody</h2>
            <p class="help">Tap the vehicle, then choose who it is for and the amount. Closing soonest first.</p>
            <?php if ($deskLots): ?>
                <div class="ab-lots">
                    <?php foreach ($deskLots as $v): $s = live_state($v); ?>
                        <a class="ab-lot" href="<?= e(url('admin/bid-desk.php', ['place' => $v['id']])) ?>">
                            <img src="<?= e(media($v['cover'])) ?>" alt="" loading="lazy">
                            <span class="ab-lot-body"><strong><?= e(vehicle_title($v)) ?></strong>
                                <span class="help"><?= $v['lot_number'] ? 'Lot ' . (int) $v['lot_number'] . ' · ' : '' ?><?= $v['current_bid'] !== null ? e(format_rand((float) $v['current_bid'])) : 'No bids' ?> · <?= e(time_left_label($v['auction_ends_at'])) ?></span>
                                <span class="btn btn-brand btn-sm"><i class="fa-solid fa-gavel"></i> Place bid · <?= e($s['next_bid_fmt']) ?></span></span>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php else: ?><p class="help">No lots are open right now.</p><?php endif; ?>
            <a class="btn btn-outline btn-block mt-1" href="<?= url('admin/bid-desk.php') ?>"><i class="fa-solid fa-magnifying-glass"></i> All open lots on the Bid desk — search by lot number or stock code</a>
        </div>

        <?php if ($selfBidders): ?>
            <form class="admin-card" method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="take_over">
                <h2>Add somebody who already has an account</h2>
                <p>A bidder who registered on the website and has since asked us to bid for them. Nothing they have
                   done is lost — they keep their number, their bids and their watchlist.</p>
                <div class="field">
                    <label for="take_over_id">Bidder</label>
                    <select class="select" id="take_over_id" name="take_over_id" required>
                        <option value="">Choose a bidder</option>
                        <?php foreach ($selfBidders as $row): ?>
                            <option value="<?= (int) $row['id'] ?>"><?= e(($row['bidder_number'] ?: 'no number') . ' — ' . $row['first_name'] . ' ' . $row['last_name'] . ' — ' . $row['email']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <button class="btn btn-dark mt-2" type="submit"><i class="fa-solid fa-user-check"></i> We bid for them</button>
            </form>
        <?php endif; ?>
    </div>
</div>

<div class="admin-card table-wrap">
    <h2>Bidders we bid for (<?= count($bidders) ?>)</h2>
    <?php if (!$bidders): ?>
        <p class="text-muted mb-0">Nobody on the list yet. Register your first one in the form above.</p>
    <?php else: ?>
        <table class="table">
            <thead><tr><th>Bidder</th><th>Contact</th><th>Arrangement</th><th>Bids</th><th>Leading</th><th>Status</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($bidders as $row): ?>
                <tr>
                    <td>
                        <strong><?= e((string) $row['bidder_number']) ?></strong><br>
                        <?= e($row['first_name'] . ' ' . $row['last_name']) ?>
                        <?php if ($row['company']): ?><br><span class="help"><?= e($row['company']) ?></span><?php endif; ?>
                    </td>
                    <td>
                        <?php if ($row['phone']): ?><a href="tel:<?= e($row['phone']) ?>"><?= e($row['phone']) ?></a><?php endif; ?>
                        <?php if ($row['alt_phone']): ?><br><a href="tel:<?= e($row['alt_phone']) ?>"><?= e($row['alt_phone']) ?></a><?php endif; ?>
                        <?php if (!str_ends_with((string) $row['email'], OFFICE_MAIL_DOMAIN)): ?>
                            <br><span class="help"><?= e($row['email']) ?></span>
                        <?php else: ?>
                            <br><span class="help">No e-mail — phone them</span>
                        <?php endif; ?>
                    </td>
                    <td><span class="help"><?= e((string) $row['assist_reason']) ?></span></td>
                    <td><?= (int) $row['bid_count'] ?>
                        <?php if ($row['last_bid_at']): ?><br><span class="help"><?= e(format_datetime($row['last_bid_at'], 'j M H:i')) ?></span><?php endif; ?>
                    </td>
                    <td><?= (int) $row['leading_lots'] > 0
                        ? '<span class="status-tag green">' . (int) $row['leading_lots'] . ' lot(s)</span>'
                        : '<span class="help">—</span>' ?></td>
                    <td><span class="status-tag <?= $row['status'] === 'active' ? 'green' : 'red' ?>"><?= e($row['status']) ?></span></td>
                    <td class="row" style="flex-wrap:wrap;gap:.3rem">
                        <a class="btn btn-outline btn-sm" href="<?= url('admin/assisted-bidders.php', ['edit' => $row['id']]) ?>#bidder-form">Edit</a>
                        <form method="post" class="inline-form">
                            <?= csrf_field() ?>
                            <input type="hidden" name="id" value="<?= (int) $row['id'] ?>">
                            <button class="btn btn-outline btn-sm" name="action" value="<?= $row['status'] === 'active' ? 'deactivate' : 'activate' ?>">
                                <?= $row['status'] === 'active' ? 'Suspend' : 'Reinstate' ?>
                            </button>
                            <button class="btn btn-outline btn-sm" name="action" value="hand_back"
                                    data-confirm="Hand this account back so they bid online themselves? They keep their number and their history.">Hand back</button>
                            <?php if ((int) $row['is_demo'] === 1): ?>
                                <button class="btn btn-outline btn-sm" name="action" value="delete"
                                        data-confirm="Delete this account and every bid it has placed? This cannot be undone.">Delete</button>
                            <?php endif; ?>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>

<?php if ($recent): ?>
    <div class="admin-card table-wrap">
        <h2>Bids the office has entered</h2>
        <p>Every bid a staff member typed in, and who typed it. This is the record to reach for if a bidder ever
           queries one.</p>
        <table class="table">
            <thead><tr><th>Time</th><th>Bidder</th><th>Lot</th><th>Amount</th><th>How</th><th>Entered by</th></tr></thead>
            <tbody>
            <?php foreach ($recent as $bid): ?>
                <tr>
                    <td><?= e(format_datetime($bid['created_at'], 'j M Y H:i')) ?></td>
                    <td><strong><?= e((string) $bid['bidder_number']) ?></strong><br><?= e($bid['first_name'] . ' ' . $bid['last_name']) ?></td>
                    <td><a href="<?= e(vehicle_url($bid)) ?>" target="_blank" rel="noopener"><?= e(vehicle_title($bid)) ?></a></td>
                    <td><strong><?= e(format_rand($bid['amount'])) ?></strong></td>
                    <td><?= e(BID_CHANNELS[$bid['channel']] ?? (string) $bid['channel']) ?></td>
                    <td><?= $bid['staff_first'] ? e($bid['staff_first'] . ' ' . $bid['staff_last']) : '<span class="help">—</span>' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>

<div class="admin-card">
    <h2>Office accounts &amp; rehearsing an auction</h2>
    <p>Create a batch of accounts in one go — rename each one as a real customer registers against it — and use them to
       rehearse before an auction opens: watch the asking bid climb, check that the last-two-minutes extension works, and
       confirm that outbid notices go out.</p>
    <p class="help"><strong>Practice bids are real bids on real lots.</strong> Clear them before the auction opens, or
       they will be standing against your stock when bidding starts.</p>

    <div class="form-grid" style="align-items:end">
        <form method="post" class="field">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="create_batch">
            <label for="count">How many accounts to create</label>
            <input class="input" id="count" name="count" type="number" min="1" max="60" value="10">
            <button class="btn btn-dark mt-2" type="submit"><i class="fa-solid fa-user-plus"></i> Create accounts</button>
        </form>

        <form method="post" class="field">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="practice">
            <label for="rounds">Bidders in a practice round</label>
            <input class="input" id="rounds" name="rounds" type="number" min="1" max="25" value="5">
            <div class="field mt-2">
                <label for="practice_lot">On this lot</label>
                <select class="select" id="practice_lot" name="lot">
                    <?php foreach ($lots as $row): ?>
                        <option value="<?= e($row['slug']) ?>">
                            <?= e(trim($row['year'] . ' ' . $row['make'] . ' ' . $row['model'])) ?>
                            — now <?= e(format_rand($row['current_bid'] ?? $row['starting_bid'])) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <button class="btn btn-dark mt-2" type="submit"><i class="fa-solid fa-users"></i> Run a practice round</button>
        </form>

        <form method="post" class="field">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="clear_practice">
            <label>Tidy up</label>
            <p class="help">Takes back every bid placed from an office account and puts the lots back where they were.</p>
            <button class="btn btn-outline" type="submit"
                    data-confirm="Take back every bid placed from an office account?">
                <i class="fa-solid fa-broom"></i> Clear office bids (<?= number_format($officeBids) ?>)
            </button>
        </form>
    </div>

    <?php if ($practice): ?>
        <hr class="divider">
        <h3>What happened</h3>
        <ul>
            <?php foreach ($practice['messages'] as $message): ?>
                <li><?= e($message) ?></li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>

    <hr class="divider">
    <p class="help mb-0">Office accounts log in with the password <code><?= e(office_password()) ?></code> and an address at
       <code>@<?= e(OFFICE_MAIL_DOMAIN) ?></code>, a reserved domain that can never reach anybody. Open one in a private
       window to see the auction exactly as a bidder sees it.</p>
</div>

<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
