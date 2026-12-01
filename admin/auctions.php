<?php
require_once dirname(__DIR__) . '/config.php';
require_admin();

$pdo = db();
$editId = (int) input('id');
$event = null;
if ($editId > 0) {
    $stmt = $pdo->prepare('SELECT * FROM auction_events WHERE id = ?');
    $stmt->execute([$editId]);
    $event = $stmt->fetch() ?: null;
}
$errors = [];

if (is_post()) {
    require_csrf();
    $action = input('action');

    if ($action === 'autopilot') {
        $on = isset($_POST['autopilot_on']);
        if ($on && setting('autopilot_on') !== '1') {
            // Only closings from now on: auctions that closed before today are left as they are.
            $pdo->exec('UPDATE auction_events SET autopilot_done_at = NOW() - INTERVAL 1 SECOND WHERE autopilot_done_at IS NULL AND ends_at <= NOW()');
            set_setting('autopilot_since', date('Y-m-d H:i:s'));
        }
        set_setting('autopilot_on', $on ? '1' : '0');
        set_setting('autopilot_days', (string) max(1, min(30, (int) input('autopilot_days', '7'))));
        set_setting('autopilot_title', mb_substr(trim(input('autopilot_title')) ?: 'Weekly auction', 0, 120));
        $ran = $on ? autopilot_run(true) : [];
        flash('success', ($on ? 'Autopilot is on.' : 'Autopilot is off — auctions only open and relist when you do it.') . ($ran ? ' ' . implode(' ', $ran) : ''));
        redirect(url('admin/auctions.php'));
    }

    if ($action === 'wrap_up') {
        $done = auction_wrap_up(max(1, min(30, (int) input('days', '7'))));
        flash('success', $done['sold'] . ' lot(s) sold to their highest bidder (congratulation emails on their way). '
            . ($done['event'] ? $done['opened'] . ' upcoming lot(s) live in "' . $done['event']['title'] . '", lot 1 closing ' . format_datetime($done['event']['ends_at']) . '. ' : 'No upcoming lots to open. ')
            . $done['back'] . ' lot(s) with no bids moved to upcoming.');
        redirect(url('admin/auctions.php'));
    }

    if ($action === 'autopilot_yes' || $action === 'autopilot_no') {
        $done = autopilot_confirm((array) ($_POST['lot_ids'] ?? []), $action === 'autopilot_yes');
        flash($done ? 'success' : 'error', $done
            ? ($action === 'autopilot_yes' ? $done . ' lot(s) on Pre-Auction now; any not sold are relisted when the current auction closes.' : $done . ' lot(s) kept closed and left alone.')
            : 'Nothing changed — tick at least one lot' . ($action === 'autopilot_yes' ? ', and make sure an auction is booked.' : '.'));
        redirect(url('admin/auctions.php'));
    }

    if ($action === 'save') {
        $data = [
            'title'                => input('title'),
            'description'          => input('description') ?: null,
            'location'             => input('location') ?: 'Online · viewing at ' . COMPANY_ADDRESS,
            'starts_at'            => ($t = strtotime(input('starts_at'))) ? date('Y-m-d H:i:s', $t) : null,
            'ends_at'              => ($t = strtotime(input('ends_at'))) ? date('Y-m-d H:i:s', $t) : null,
            'lot_interval_seconds' => max(0, (int) input('interval_minutes', '2')) * 60,
            'is_published'         => isset($_POST['is_published']) ? 1 : 0,
        ];
        if ($data['title'] === '') {
            $errors['title'] = 'Give the auction a title.';
        }
        if (!$data['starts_at'] || !$data['ends_at']) {
            $errors['ends_at'] = 'Set both the opening time and when lot 1 closes.';
        } elseif (strtotime($data['ends_at']) <= strtotime($data['starts_at'])) {
            $errors['ends_at'] = 'Lot 1 must close after bidding opens.';
        }
        if (!$errors) {
            if ($event) {
                $sets = implode(', ', array_map(static fn($c) => "{$c} = ?", array_keys($data)));
                $pdo->prepare("UPDATE auction_events SET {$sets} WHERE id = ?")->execute([...array_values($data), (int) $event['id']]);
                $savedId = (int) $event['id'];
            } else {
                $data['slug'] = unique_slug('auction_events', slugify($data['title'] . ' ' . date('j F Y', strtotime($data['ends_at']))));
                $columns = array_keys($data);
                $pdo->prepare('INSERT INTO auction_events (' . implode(', ', $columns) . ') VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')')
                    ->execute(array_values($data));
                $savedId = (int) $pdo->lastInsertId();
            }
            flash('success', 'Auction saved. Use "Apply schedule" to update the closing times of its lots.');
            redirect(url('admin/auctions.php', ['id' => $savedId]));
        }
    } elseif ($action === 'feature' || $action === 'unfeature') {
        $pdo->prepare('UPDATE auction_events SET is_featured = ? WHERE id = ?')
            ->execute([$action === 'feature' ? 1 : 0, (int) input('event_id')]);
        flash('success', $action === 'feature' ? 'Auction pinned to the top.' : 'Auction unpinned.');
        redirect(url('admin/auctions.php'));
    } elseif ($action === 'add_vehicles') {
        $target = (int) input('event_id');
        $ids = array_values(array_filter(array_map('intval', (array) ($_POST['vehicle_ids'] ?? []))));
        if ($target > 0 && $ids) {
            $next = (int) $pdo->query("SELECT COALESCE(MAX(lot_number), 0) FROM vehicles WHERE auction_event_id = {$target}")->fetchColumn();
            $move = $pdo->prepare('UPDATE vehicles SET auction_event_id = ?, lot_number = ? WHERE id = ?');
            foreach ($ids as $vehicleId) {
                $move->execute([$target, ++$next, $vehicleId]);
            }
            flash('success', count($ids) . ' lot(s) moved into this auction. Press Apply schedule to set their closing times.');
        } else {
            flash('error', 'Pick an auction and at least one lot.');
        }
        redirect(url('admin/auctions.php', ['id' => $target]));
    } elseif ($action === 'remove_vehicle') {
        $pdo->prepare('UPDATE vehicles SET auction_event_id = NULL, lot_number = NULL WHERE id = ?')
            ->execute([(int) input('vehicle_id')]);
        flash('success', 'Lot taken out of the auction. It keeps its details and stays in the stock list.');
        redirect(url('admin/auctions.php', ['id' => (int) input('event_id')]));
    } elseif (in_array($action, ['schedule', 'renumber', 'delete'], true)) {
        $target = (int) input('event_id');
        $stmt = $pdo->prepare('SELECT * FROM auction_events WHERE id = ?');
        $stmt->execute([$target]);
        $row = $stmt->fetch();
        if (!$row) {
            flash('error', 'That auction no longer exists.');
        } elseif ($action === 'schedule') {
            $update = $pdo->prepare("UPDATE vehicles SET auction_starts_at = ?,
                    auction_ends_at = DATE_ADD(?, INTERVAL (COALESCE(lot_number, 1) - 1) * ? SECOND)
                WHERE auction_event_id = ? AND status IN ('active','coming_soon')");
            $update->execute([$row['starts_at'], $row['ends_at'], (int) $row['lot_interval_seconds'], $target]);
            flash('success', $update->rowCount() . ' open lot(s) rescheduled from ' . format_datetime($row['ends_at']) . '.');
        } elseif ($action === 'renumber') {
            $lots = $pdo->prepare('SELECT id FROM vehicles WHERE auction_event_id = ? ORDER BY lot_number IS NULL, lot_number, id');
            $lots->execute([$target]);
            $set = $pdo->prepare('UPDATE vehicles SET lot_number = ? WHERE id = ?');
            foreach ($lots->fetchAll(PDO::FETCH_COLUMN) as $i => $vehicleId) {
                $set->execute([$i + 1, (int) $vehicleId]);
            }
            flash('success', 'Lots renumbered 1 to ' . $lots->rowCount() . '.');
        } else {
            $pdo->prepare('DELETE FROM auction_events WHERE id = ?')->execute([$target]);
            flash('success', 'Auction deleted. Its vehicles were kept and are no longer linked to an auction.');
        }
        redirect(url('admin/auctions.php'));
    }
}

$events = auction_events_with_stats(true, true);
$form = static function (string $field, string $default = '') use ($event): string {
    if (is_post()) {
        return old($field, $default);
    }
    return $event !== null && isset($event[$field]) ? (string) $event[$field] : $default;
};
$dateField = static function (string $field, string $default) use ($event): string {
    $raw = is_post() ? old($field) : (string) ($event[$field] ?? $default);
    $time = $raw !== '' ? strtotime($raw) : false;
    return $time ? date('Y-m-d\TH:i', $time) : '';
};

$admin_title = 'Auction events';
$admin_nav = 'auctions';
require APP_ROOT . '/includes/admin-header.php';
?>

<?php $wrap = auction_wrap_up_preview(); if ($wrap['with_bids'] || $wrap['upcoming'] || $wrap['no_bids']): ?>
<form class="admin-card wrapup-card" method="post">
    <?= csrf_field() ?><input type="hidden" name="action" value="wrap_up">
    <h2 class="mb-0"><i class="fa-solid fa-flag-checkered"></i> Wrap up and reopen</h2>
    <p class="help">One click, in this order:</p>
    <ol class="wrapup-steps">
        <li><strong><?= count($wrap['with_bids']) ?></strong> closed lot(s) with bids → <strong>sold</strong> to the highest bidder at their bid, and each winner is emailed congratulations with what they pay and what happens next.
            <?php if ($wrap['with_bids']): ?><details><summary class="help">See them</summary><ul class="help">
                <?php foreach ($wrap['with_bids'] as $l): ?><li><?= e(trim($l['year'] . ' ' . $l['make'] . ' ' . $l['model'])) ?> — <?= e(format_rand((float) $l['current_bid'])) ?> — <?= e(trim($l['first_name'] . ' ' . $l['last_name'])) ?><?= $l['email'] ? '' : ' (no email)' ?><?= empty($l['deposit_paid_at']) && ($l['bid_mode'] ?? '') !== 'assisted' ? ' — <strong class="text-danger">deposit not paid</strong>' : '' ?></li><?php endforeach; ?>
            </ul></details><?php endif; ?></li>
        <?php $unpaidCount = count(array_filter($wrap['with_bids'], static fn($l) => empty($l['deposit_paid_at']) && ($l['bid_mode'] ?? '') !== 'assisted')); ?>
        <?php if ($unpaidCount): ?><li class="wrapup-note"><strong><?= $unpaidCount ?></strong> of these winners have not paid their registration deposit. After wrapping up, ask them for it on
            <a href="<?= url('admin/today.php') ?>#unpaid-winners">Today → Winning bids waiting for a deposit</a>.</li><?php endif; ?>
        <li><strong><?= count($wrap['upcoming']) ?></strong> upcoming lot(s) → a stock number (if missing) and a lot number, and <strong>live</strong> in a new auction for
            <input class="input wrapup-days" type="number" name="days" min="1" max="30" value="7"> days (lot 1 closes at the end, the rest a few minutes apart).</li>
        <li><strong><?= count($wrap['no_bids']) ?></strong> closed lot(s) with no bids → back to <strong>upcoming</strong>, ready for the next auction.</li>
    </ol>
    <button class="btn btn-brand" type="submit" data-confirm="Sell <?= count($wrap['with_bids']) ?> lot(s) to their highest bidders and email them, open <?= count($wrap['upcoming']) ?> upcoming lot(s) for bidding, and move <?= count($wrap['no_bids']) ?> to upcoming?"><i class="fa-solid fa-check"></i> Wrap up and reopen</button>
</form>
<?php endif; ?>

<?php if (autopilot_ready()): $outlook = autopilot_outlook(); ?>
<form class="admin-card autopilot-card<?= autopilot_on() ? ' is-on' : '' ?>" method="post">
    <?= csrf_field() ?><input type="hidden" name="action" value="autopilot">
    <div class="autopilot-head">
        <h2 class="mb-0"><i class="fa-solid fa-rotate"></i> Auction autopilot</h2>
        <label class="switch-row"><input type="checkbox" name="autopilot_on" value="1"<?= autopilot_on() ? ' checked' : '' ?>> <strong><?= autopilot_on() ? 'On' : 'Off' ?></strong></label>
    </div>
    <ol class="autopilot-steps">
        <li>When an auction's last lot closes, the <strong>highest paid-up bids win</strong>.</li>
        <li>The <strong>next auction opens straight away</strong> and runs for <input class="input autopilot-days" type="number" name="autopilot_days" min="1" max="30" value="<?= autopilot_days() ?>"> days. No next auction booked? One is made.</li>
        <li>Lots that closed with <strong>no bids</strong> wait for your OK below. Confirmed, they go on <strong>Pre-Auction</strong> at their opening bid while that auction runs (Stock → Show: Pre-Auction — available now).</li>
        <li>Still not sold when it closes? They are <strong>relisted</strong> in the auction after it. Lots that closed <strong>with bids</strong> are never moved — you decide.</li>
    </ol>
    <div class="autopilot-foot">
        <label>Name for auctions it makes <input class="input" name="autopilot_title" value="<?= e(setting('autopilot_title', 'Weekly auction')) ?>"></label>
        <button class="btn btn-brand" type="submit"><i class="fa-solid fa-floppy-disk"></i> Save</button>
    </div>
    <?php if (autopilot_on()): ?>
        <ul class="autopilot-now">
            <li><i class="fa-solid fa-gavel"></i> Open now: <?= $outlook['open'] ? '<strong>' . e($outlook['open']['title']) . '</strong>, ' . (int) $outlook['open']['lots'] . ' lot(s), last lot closes ' . e(format_datetime((string) $outlook['open']['closes_at'])) : '<span class="help">no auction open</span>' ?></li>
            <li><i class="fa-solid fa-forward"></i> Opens next: <?= $outlook['next'] ? '<strong>' . e($outlook['next']['title']) . '</strong>, ' . $outlook['next']['lots'] . ' lot(s) so far' : '<span class="help">made automatically when the open one closes</span>' ?></li>
            <li><i class="fa-solid fa-tag"></i> On Pre-Auction: <strong><?= $outlook['buy_now'] ?></strong> lot(s), relisted when the open auction closes if not sold</li>
        </ul>
    <?php endif; ?>
</form>
<?php $pending = autopilot_on() ? autopilot_pending() : ['nobids' => [], 'bids' => []]; ?>
<?php if ($pending['nobids']): ?>
<form class="admin-card autopilot-confirm" method="post">
    <?= csrf_field() ?>
    <h2 class="mb-0"><i class="fa-solid fa-circle-question"></i> Closed with no bids — relist them? (<?= count($pending['nobids']) ?>)</h2>
    <p class="help"><strong>These are already available on Pre-Auction and in-house finance</strong> at the opening bid, and stay that way until you decide. Yes: they move to <strong>Coming soon</strong> (not live), on Pre-Auction and in-house finance; you relist them on auction when you are ready. No: they are taken off Pre-Auction and finance and stay closed.</p>
    <label class="autopilot-all"><input type="checkbox" checked onchange="this.form.querySelectorAll('[name=&quot;lot_ids[]&quot;]').forEach(c => c.checked = this.checked)"> Select all</label>
    <ul class="autopilot-lots">
        <?php foreach ($pending['nobids'] as $lot): ?>
            <li><label><input type="checkbox" name="lot_ids[]" value="<?= (int) $lot['id'] ?>" checked>
                <img src="<?= e(media($lot['cover'])) ?>" alt="" loading="lazy">
                <span><strong><?= e(trim($lot['year'] . ' ' . $lot['make'] . ' ' . $lot['model'])) ?></strong>
                    <span class="help"><?= e((string) $lot['stock_code']) ?> · <?= e($lot['event_title']) ?> · Pre-Auction at <?= e(format_rand((float) $lot['starting_bid'])) ?></span></span></label></li>
        <?php endforeach; ?>
    </ul>
    <div class="row" style="gap:8px">
        <button class="btn btn-brand" name="action" value="autopilot_yes"><i class="fa-solid fa-check"></i> Yes — Coming soon (Pre-Auction &amp; finance)</button>
        <button class="btn btn-outline" name="action" value="autopilot_no" data-confirm="Keep the ticked lots closed? They come off Pre-Auction and in-house finance."><i class="fa-solid fa-xmark"></i> No — keep closed</button>
    </div>
</form>
<?php endif; ?>
<?php if ($pending['bids']): ?>
<div class="admin-card">
    <h2 class="mb-0"><i class="fa-solid fa-scale-balanced"></i> Closed with bids but not sold (<?= count($pending['bids']) ?>)</h2>
    <p class="help">Under the reserve, or the bidders never paid their registration. The autopilot leaves these to you: offer it to the highest bidder, or relist it yourself on Vehicles &amp; lots.</p>
    <ul class="autopilot-lots">
        <?php foreach ($pending['bids'] as $lot): ?>
            <li><a href="<?= url('admin/vehicle-edit.php', ['id' => $lot['id']]) ?>"><img src="<?= e(media($lot['cover'])) ?>" alt="" loading="lazy">
                <span><strong><?= e(trim($lot['year'] . ' ' . $lot['make'] . ' ' . $lot['model'])) ?></strong>
                    <span class="help"><?= (int) $lot['bid_count'] ?> bid(s), highest <?= e(format_rand((float) $lot['current_bid'])) ?><?= $lot['reserve_price'] !== null ? ' · reserve ' . e(format_rand((float) $lot['reserve_price'])) : '' ?> · <?= e($lot['event_title']) ?></span></span></a></li>
        <?php endforeach; ?>
    </ul>
</div>
<?php endif; ?>
<?php endif; ?>

<div class="admin-card table-wrap">
    <table class="table">
        <thead><tr><th>Auction</th><th>Lot 1 closes</th><th>Interval</th><th>Lots</th><th>Open</th><th>Bids</th><th>Published</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($events as $row): ?>
            <tr>
                <td><strong><?= e($row['title']) ?></strong><br><span class="help"><?= e($row['location']) ?></span></td>
                <td><?= e(format_datetime($row['ends_at'])) ?></td>
                <td><?= (int) ($row['lot_interval_seconds'] / 60) ?> min</td>
                <td><?= (int) $row['lot_count'] ?></td>
                <td><?= (int) $row['open_lots'] ?></td>
                <td><?= (int) $row['total_bids'] ?></td>
                <td><span class="status-tag <?= $row['is_published'] ? 'green' : '' ?>"><?= $row['is_published'] ? 'Yes' : 'No' ?></span><?= !empty($row['is_featured']) ? '<br><span class="status-tag navy">pinned</span>' : '' ?></td>
                <td>
                    <form method="post" class="row" style="flex-wrap:nowrap">
                        <?= csrf_field() ?><input type="hidden" name="event_id" value="<?= (int) $row['id'] ?>">
                        <a class="btn btn-outline btn-sm" href="<?= url('admin/auctions.php', ['id' => $row['id']]) ?>">Edit</a>
                        <button class="btn btn-outline btn-sm" name="action" value="schedule" data-confirm="Recalculate closing times for all open lots in this auction?">Apply schedule</button>
                        <button class="btn btn-outline btn-sm" name="action" value="renumber" data-confirm="Renumber the lots in this auction from 1?">Renumber</button>
                        <button class="btn btn-outline btn-sm" name="action" value="<?= !empty($row['is_featured']) ? 'unfeature' : 'feature' ?>"><?= !empty($row['is_featured']) ? 'Unpin' : 'Pin' ?></button>
                        <a class="btn btn-outline btn-sm" href="<?= e(event_url($row)) ?>" target="_blank" aria-label="View"><i class="fa-solid fa-arrow-up-right-from-square"></i></a>
                        <button class="btn btn-outline btn-sm" name="action" value="delete" data-confirm="Delete this auction? Its vehicles are kept." aria-label="Delete"><i class="fa-solid fa-trash"></i></button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$events): ?><tr><td colspan="8" class="text-muted">No auctions yet.</td></tr><?php endif; ?>
        </tbody>
    </table>
</div>

<?php if ($event): ?>
    <?php
    $eventLots = $pdo->prepare("SELECT id, slug, lot_number, year, make, model, stock_code, status, current_bid, starting_bid
        FROM vehicles WHERE auction_event_id = ? ORDER BY lot_number, id");
    $eventLots->execute([(int) $event['id']]);
    $eventLots = $eventLots->fetchAll();
    $spare = $pdo->query("SELECT id, year, make, model, stock_code, status FROM vehicles
        WHERE auction_event_id IS NULL AND status IN ('draft','coming_soon','active')
        ORDER BY created_at DESC LIMIT 200")->fetchAll();
    ?>
    <div class="form-grid" style="align-items:start">
        <div class="admin-card table-wrap">
            <h2>Lots in “<?= e($event['title']) ?>” (<?= count($eventLots) ?>)</h2>
            <table class="table">
                <thead><tr><th>Lot</th><th>Vehicle</th><th>Status</th><th>Bid</th><th></th></tr></thead>
                <tbody>
                <?php foreach (array_slice($eventLots, 0, 200) as $lot): ?>
                    <tr>
                        <td><?= (int) $lot['lot_number'] ?></td>
                        <td><a href="<?= url('admin/vehicle-edit.php', ['id' => $lot['id']]) ?>"><?= e(trim($lot['year'] . ' ' . $lot['make'] . ' ' . $lot['model'])) ?></a><br><span class="help"><?= e((string) $lot['stock_code']) ?></span></td>
                        <td><span class="status-tag"><?= e($lot['status']) ?></span></td>
                        <td><?= e(format_rand($lot['current_bid'] ?? $lot['starting_bid'])) ?></td>
                        <td>
                            <form method="post" class="inline-form">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="remove_vehicle">
                                <input type="hidden" name="event_id" value="<?= (int) $event['id'] ?>">
                                <input type="hidden" name="vehicle_id" value="<?= (int) $lot['id'] ?>">
                                <button class="btn btn-outline btn-sm" data-confirm="Take this lot out of the auction?">Remove</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$eventLots): ?><tr><td colspan="5" class="text-muted">No lots in this auction yet.</td></tr><?php endif; ?>
                </tbody>
            </table>
            <?php if (count($eventLots) > 200): ?><p class="help">Showing the first 200.</p><?php endif; ?>
        </div>

        <form class="admin-card" method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="add_vehicles">
            <input type="hidden" name="event_id" value="<?= (int) $event['id'] ?>">
            <h2>Add lots to this auction</h2>
            <p>These are vehicles that are not in any auction yet. Pick as many as you like, then press
               <strong>Apply schedule</strong> afterwards to give them closing times.</p>
            <div class="field">
                <label for="vehicle_ids">Unassigned vehicles (<?= count($spare) ?>)</label>
                <select class="select" id="vehicle_ids" name="vehicle_ids[]" multiple size="12" style="height:auto">
                    <?php foreach ($spare as $lot): ?>
                        <option value="<?= (int) $lot['id'] ?>"><?= e(trim($lot['year'] . ' ' . $lot['make'] . ' ' . $lot['model'])) ?><?= $lot['stock_code'] ? ' — ' . e($lot['stock_code']) : '' ?> (<?= e($lot['status']) ?>)</option>
                    <?php endforeach; ?>
                </select>
                <span class="help">Hold Ctrl (or Cmd) to pick more than one.</span>
            </div>
            <button class="btn btn-brand mt-2" type="submit"<?= $spare ? '' : ' disabled' ?>><i class="fa-solid fa-plus"></i> Add to this auction</button>
        </form>
    </div>
<?php endif; ?>

<form class="admin-card" method="post" style="max-width:860px">
    <?= csrf_field() ?><input type="hidden" name="action" value="save">
    <h2 class="form-section-title"><?= $event ? 'Edit auction' : 'Create an auction' ?></h2>
    <div class="form-grid">
        <div class="field field-full<?= isset($errors['title']) ? ' field-error' : '' ?>"><label for="title">Title</label><input class="input" id="title" name="title" value="<?= e($form('title')) ?>" required><?php if (isset($errors['title'])): ?><span class="error-text"><?= e($errors['title']) ?></span><?php endif; ?></div>
        <div class="field field-full"><label for="description">Description</label><textarea class="textarea" id="description" name="description" rows="3"><?= e($form('description')) ?></textarea></div>
        <div class="field field-full"><label for="location">Location</label><input class="input" id="location" name="location" value="<?= e($form('location', 'Online · viewing at ' . COMPANY_ADDRESS)) ?>"></div>
        <div class="field"><label for="starts_at">Bidding opens</label><input class="input" id="starts_at" name="starts_at" type="datetime-local" value="<?= e($dateField('starts_at', date('Y-m-d H:i'))) ?>"></div>
        <div class="field<?= isset($errors['ends_at']) ? ' field-error' : '' ?>"><label for="ends_at">Lot 1 closes</label><input class="input" id="ends_at" name="ends_at" type="datetime-local" value="<?= e($dateField('ends_at', date('Y-m-d 10:00', strtotime('+7 days')))) ?>"><?php if (isset($errors['ends_at'])): ?><span class="error-text"><?= e($errors['ends_at']) ?></span><?php endif; ?></div>
        <div class="field"><label for="interval_minutes">Minutes between lots</label><input class="input" id="interval_minutes" name="interval_minutes" type="number" min="0" max="60" value="<?= e(is_post() ? old('interval_minutes', '2') : (string) (int) (($event['lot_interval_seconds'] ?? 120) / 60)) ?>"></div>
        <label class="check" style="align-self:end"><input type="checkbox" name="is_published" value="1"<?= (is_post() ? isset($_POST['is_published']) : ($event ? (bool) $event['is_published'] : true)) ? ' checked' : '' ?>> Published on the website</label>
    </div>
    <div class="row mt-2">
        <button class="btn btn-brand" type="submit"><?= $event ? 'Save auction' : 'Create auction' ?></button>
        <?php if ($event): ?><a class="btn btn-outline" href="<?= url('admin/auctions.php') ?>">New auction</a><?php endif; ?>
    </div>
    <p class="help mt-1 mb-0">Assign vehicles to an auction and set lot numbers from the vehicle edit screen, then click "Apply schedule".</p>
</form>

<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
