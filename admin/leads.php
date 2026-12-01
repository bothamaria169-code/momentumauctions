<?php
/**
 * Admin → Buyer database. Everybody who has asked about a vehicle, registered or not, with
 * their WhatsApp number, the vehicle they asked about, cars / trucks / plant, and whether
 * they have registered and paid (includes/leads.php).
 *
 *   ?tab=people     the database: filter, edit, opt out, add someone who phoned, CSV export
 *   ?tab=campaign   this week's WhatsApp message per group, and one-tap sending per person
 *   ?tab=referrals  who came in through somebody's Bring a buyer link, and their rewards
 */
require_once dirname(__DIR__) . '/config.php';
$me = require_admin();
$pdo = db();

if (!has_tables('buyer_leads') || !has_column('buyer_leads', 'ref_code')) {
    $admin_title = 'Buyer database';
    $admin_nav = 'leads';
    require APP_ROOT . '/includes/admin-header.php';
    echo database_update_notice('Buyer database');
    require APP_ROOT . '/includes/admin-footer.php';
    exit;
}

leads_sync();
$tab = in_array(input('tab'), ['follow', 'people', 'campaign', 'referrals'], true) ? input('tab') : 'people';
$want = isset(LEAD_WANTS[input('want')]) ? input('want') : '';
$stageF = isset(LEAD_STAGES[input('stage')]) || input('stage') === 'due' ? input('stage') : '';
$interest = isset(LEAD_INTERESTS[input('interest')]) ? input('interest') : '';
$reg = in_array(input('reg'), ['none', 'registered', 'paid'], true) ? input('reg') : '';
$q = trim(input('q'));
$week = campaign_week();
$self = static fn(array $extra = []): string => url('admin/leads.php', array_filter($extra + ['tab' => $tab, 'interest' => $interest, 'reg' => $reg, 'q' => $q]));
$find = static function (int $id) use ($pdo): ?array {
    $stmt = $pdo->prepare('SELECT * FROM buyer_leads WHERE id = ?');
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
};

if (is_post()) {
    require_csrf();
    $action = input('action');
    $lead = $find((int) input('id'));

    if ($action === 'add') {
        $id = lead_upsert([
            'phone' => input('phone'), 'name' => input('name'), 'email' => input('email'),
            'interest' => isset(LEAD_INTERESTS[input('new_interest')]) ? input('new_interest') : null,
            'vehicle_title' => input('vehicle_title'), 'notes' => input('notes'), 'source' => 'office', 'count' => 1,
        ]);
        flash($id ? 'success' : 'error', $id ? 'Saved to the buyer database.' : 'That WhatsApp number does not look right.');
        redirect($self());
    }
    if ($lead && $action === 'follow_save') {
        $f = lead_followup((int) $lead['id']);
        $f['stage'] = isset(LEAD_STAGES[input('stage')]) ? input('stage') : $f['stage'];
        $next = input('next');
        $f['next'] = preg_match('~^\d{4}-\d{2}-\d{2}$~', $next) ? $next : '';
        $f['by'] = trim(($me['first_name'] ?? '') . ' ' . ($me['last_name'] ?? ''));
        $f['at'] = date('Y-m-d H:i');
        lead_followup_save((int) $lead['id'], $f);
        $pdo->prepare('UPDATE buyer_leads SET notes = ? WHERE id = ?')->execute([mb_substr(trim(input('notes')), 0, 500) ?: null, (int) $lead['id']]);
        flash('success', $lead['name'] . ': ' . LEAD_STAGES[$f['stage']][0] . ($f['next'] !== '' ? ', follow up ' . format_datetime($f['next'], 'D j M') : '') . '.');
        redirect(url('admin/leads.php', array_filter(['tab' => 'follow', 'want' => input('want'), 'stage' => input('stage_f')])) . '#lead-' . (int) $lead['id']);
    }
    if ($lead && $action === 'follow_wa') {
        // Follow-up WhatsApp: mark them contacted and open WhatsApp with the message for what they asked about.
        $f = lead_followup((int) $lead['id']);
        if ($f['stage'] === 'new') {
            $f['stage'] = 'contacted';
            $f['at'] = date('Y-m-d H:i');
            lead_followup_save((int) $lead['id'], $f);
        }
        $pdo->prepare('UPDATE buyer_leads SET last_contacted_at = NOW() WHERE id = ?')->execute([(int) $lead['id']]);
        header('Location: https://wa.me/' . $lead['phone'] . '?text=' . rawurlencode(lead_followup_message($lead, (string) input('want_of'))));
        exit;
    }
    if ($action === 'sent' && $lead) {
        // "Open WhatsApp" pressed: tick them off for this week and hand over to WhatsApp.
        $pdo->prepare('UPDATE buyer_leads SET last_campaign = ?, last_contacted_at = NOW() WHERE id = ?')->execute([$week, (int) $lead['id']]);
        $lead['_status'] = lead_status($lead, leads_accounts());
        header('Location: https://wa.me/' . $lead['phone'] . '?text=' . rawurlencode(campaign_message($lead['interest'], $lead)));
        exit;
    }
    if ($lead && $action === 'save') {
        $pdo->prepare('UPDATE buyer_leads SET name = ?, interest = ?, vehicle_title = ?, notes = ? WHERE id = ?')->execute([
            mb_substr(trim(input('name')) ?: $lead['name'], 0, 150),
            isset(LEAD_INTERESTS[input('lead_interest')]) ? input('lead_interest') : null,
            mb_substr(trim(input('vehicle_title')), 0, 190) ?: null,
            mb_substr(trim(input('notes')), 0, 255) ?: null,
            (int) $lead['id'],
        ]);
        flash('success', 'Saved.');
    } elseif ($lead && in_array($action, ['optout', 'optin'], true)) {
        $pdo->prepare('UPDATE buyer_leads SET opted_out_at = ' . ($action === 'optout' ? 'NOW()' : 'NULL') . ' WHERE id = ?')->execute([(int) $lead['id']]);
        flash('success', $action === 'optout' ? $lead['name'] . ' will not get campaign messages again.' : $lead['name'] . ' is back on the campaign list.');
    } elseif ($lead && in_array($action, ['rewarded', 'unrewarded'], true)) {
        $pdo->prepare('UPDATE buyer_leads SET reward_paid_at = ' . ($action === 'rewarded' ? 'NOW()' : 'NULL') . ' WHERE id = ?')->execute([(int) $lead['id']]);
        flash('success', $action === 'rewarded' ? 'Reward marked as paid.' : 'Reward marked as not paid.');
    }
    redirect($self());
}

// Everybody, with their registration worked out live.
$accounts = leads_accounts();
$where = ['1=1'];
$params = [];
if ($interest !== '') {
    $where[] = 'interest = ?';
    $params[] = $interest;
}
if ($q !== '') {
    $where[] = '(name LIKE ? OR phone LIKE ? OR email LIKE ? OR vehicle_title LIKE ?)';
    $like = '%' . $q . '%';
    array_push($params, $like, '%' . (wa_number($q) ?: $q) . '%', $like, $like);
}
$stmt = $pdo->prepare('SELECT * FROM buyer_leads WHERE ' . implode(' AND ', $where) . ' ORDER BY last_seen_at DESC LIMIT 3000');
$stmt->execute($params);
$all = [];
foreach ($stmt->fetchAll() as $row) {
    $row['_status'] = lead_status($row, $accounts);
    if ($reg === '' || $row['_status'] === $reg) {
        $all[] = $row;
    }
}
$statusLabel = ['none' => ['Not registered', ''], 'registered' => ['Registered, not paid', 'yellow'], 'paid' => ['Paid bidder', 'green']];

if (input('export') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="buyer-database-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Name', 'WhatsApp', 'Email', 'Interested in', 'Vehicle of interest', 'Registered', 'Enquiries', 'Last enquiry', 'Opted out']);
    foreach ($all as $r) {
        fputcsv($out, [$r['name'], '+' . $r['phone'], $r['email'], $r['interest'] ? LEAD_INTERESTS[$r['interest']][0] : '',
            $r['vehicle_title'], $statusLabel[$r['_status']][0], $r['enquiries'], substr((string) $r['last_seen_at'], 0, 10), $r['opted_out_at'] ? 'yes' : '']);
    }
    exit;
}

$counts = ['all' => 0, 'none' => 0, 'registered' => 0, 'paid' => 0, 'cars' => 0, 'trucks' => 0, 'plant' => 0];
foreach ($pdo->query('SELECT * FROM buyer_leads WHERE opted_out_at IS NULL') as $row) {
    $counts['all']++;
    $counts[lead_status($row, $accounts)]++;
    if ($row['interest']) {
        $counts[$row['interest']]++;
    }
}

$admin_title = 'Buyer database';
$admin_nav = 'leads';
$admin_actions = '<a class="btn btn-outline" href="' . e($self(['export' => 'csv'])) . '"><i class="fa-solid fa-file-csv"></i> Export CSV</a>';
require APP_ROOT . '/includes/admin-header.php';
?>

<div class="stat-cards mb-1">
    <div class="stat-card"><div class="num"><?= $counts['all'] ?></div><div class="label">Potential buyers</div></div>
    <div class="stat-card"><div class="num"><?= $counts['none'] ?></div><div class="label">Not registered yet</div></div>
    <div class="stat-card"><div class="num"><?= $counts['registered'] ?></div><div class="label">Registered, not paid</div></div>
    <div class="stat-card"><div class="num"><?= $counts['paid'] ?></div><div class="label">Paid bidders</div></div>
    <div class="stat-card"><div class="num"><?= $counts['cars'] ?> · <?= $counts['trucks'] ?> · <?= $counts['plant'] ?></div><div class="label">Cars · trucks · plant</div></div>
</div>

<div class="chips-row mb-1">
    <?php foreach (['follow' => 'Follow-ups', 'people' => 'The database', 'campaign' => 'Weekly WhatsApp campaign', 'referrals' => 'Referrals (Bring a buyer)'] as $key => $label): ?>
        <a class="cat-pill<?= $tab === $key ? ' active' : '' ?>" href="<?= e($self(['tab' => $key])) ?>"><?= e($label) ?></a>
    <?php endforeach; ?>
</div>

<?php if ($tab === 'people'): ?>

<form class="admin-card toolbar" method="get">
    <input type="hidden" name="tab" value="people">
    <div class="field" style="min-width:240px"><label for="q">Search</label><input class="input" id="q" name="q" value="<?= e($q) ?>" placeholder="Name, number, email or vehicle"></div>
    <div class="field"><label for="fi">Interested in</label><select class="select" id="fi" name="interest"><option value="">Everything</option>
        <?php foreach (LEAD_INTERESTS as $key => [$label]): ?><option value="<?= $key ?>"<?= $interest === $key ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
    <div class="field"><label for="fr">Registered?</label><select class="select" id="fr" name="reg"><option value="">Everyone</option>
        <?php foreach ($statusLabel as $key => [$label]): ?><option value="<?= $key ?>"<?= $reg === $key ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
    <button class="btn btn-dark" type="submit">Show</button>
</form>

<details class="admin-card">
    <summary><strong><i class="fa-solid fa-user-plus"></i> Add someone who phoned or WhatsApped</strong></summary>
    <form method="post" class="form-grid mt-1">
        <?= csrf_field() ?><input type="hidden" name="action" value="add">
        <div class="field"><label>Name</label><input class="input" name="name" required></div>
        <div class="field"><label>WhatsApp number</label><input class="input" name="phone" type="tel" required placeholder="082 123 4567"></div>
        <div class="field"><label>Interested in</label><select class="select" name="new_interest"><option value="">Not sure</option>
            <?php foreach (LEAD_INTERESTS as $key => [$label]): ?><option value="<?= $key ?>"><?= e($label) ?></option><?php endforeach; ?></select></div>
        <div class="field"><label>Vehicle of interest</label><input class="input" name="vehicle_title" placeholder="e.g. Isuzu tipper, Hilux 2018"></div>
        <div class="field"><label>Email (optional)</label><input class="input" type="email" name="email"></div>
        <div class="field"><label>Note</label><input class="input" name="notes" placeholder="e.g. budget R250k, needs finance"></div>
        <div class="field field-full"><button class="btn btn-brand" type="submit"><i class="fa-solid fa-floppy-disk"></i> Save</button></div>
    </form>
</details>

<div class="admin-card table-wrap">
    <table class="table">
        <thead><tr><th>Name</th><th>WhatsApp</th><th>Vehicle of interest</th><th>Interested in</th><th>Registered?</th><th>Last enquiry</th><th>Last messaged</th><th></th></tr></thead>
        <tbody>
        <?php foreach (array_slice($all, 0, 500) as $r): ?>
            <tr<?= $r['opted_out_at'] ? ' class="row-muted"' : '' ?>>
                <td><strong><?= e($r['name']) ?></strong><?= $r['email'] ? '<br><span class="help">' . e($r['email']) . '</span>' : '' ?>
                    <?= $r['notes'] ? '<br><span class="help">' . e($r['notes']) . '</span>' : '' ?></td>
                <td><a href="https://wa.me/<?= e($r['phone']) ?>" target="_blank" rel="noopener"><i class="fa-brands fa-whatsapp"></i> +<?= e($r['phone']) ?></a></td>
                <td><?= $r['vehicle_id'] ? '<a href="' . e(url('admin/vehicle-edit.php', ['id' => $r['vehicle_id']])) . '">' . e((string) $r['vehicle_title']) . '</a>' : e((string) $r['vehicle_title']) ?></td>
                <td><?= $r['interest'] ? e(LEAD_INTERESTS[$r['interest']][0]) : '<span class="help">—</span>' ?></td>
                <td><span class="status-tag <?= $statusLabel[$r['_status']][1] ?>"><?= e($statusLabel[$r['_status']][0]) ?></span></td>
                <td><?= e(format_datetime($r['last_seen_at'], 'j M Y')) ?><br><span class="help"><?= (int) $r['enquiries'] ?> enquir<?= (int) $r['enquiries'] === 1 ? 'y' : 'ies' ?> · <?= e($r['source']) ?></span></td>
                <td><?= $r['opted_out_at'] ? '<span class="status-tag red">Opted out</span>' : ($r['last_contacted_at'] ? e(format_datetime($r['last_contacted_at'], 'j M')) : '<span class="help">never</span>') ?></td>
                <td>
                    <details class="lead-edit"><summary class="btn btn-outline btn-sm">Edit</summary>
                        <form method="post" class="stack">
                            <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                            <input class="input" name="name" value="<?= e($r['name']) ?>" aria-label="Name">
                            <select class="select" name="lead_interest" aria-label="Interested in"><option value="">Not sure</option>
                                <?php foreach (LEAD_INTERESTS as $key => [$label]): ?><option value="<?= $key ?>"<?= $r['interest'] === $key ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select>
                            <input class="input" name="vehicle_title" value="<?= e((string) $r['vehicle_title']) ?>" placeholder="Vehicle of interest" aria-label="Vehicle of interest">
                            <input class="input" name="notes" value="<?= e((string) $r['notes']) ?>" placeholder="Note" aria-label="Note">
                            <div class="row" style="gap:6px">
                                <button class="btn btn-brand btn-sm" name="action" value="save">Save</button>
                                <?php if ($r['opted_out_at']): ?><button class="btn btn-outline btn-sm" name="action" value="optin">Opt back in</button>
                                <?php else: ?><button class="btn btn-outline btn-sm" name="action" value="optout" data-confirm="<?= e($r['name']) ?> replied STOP?">Replied STOP</button><?php endif; ?>
                            </div>
                        </form>
                    </details>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$all): ?><tr><td colspan="8" class="help">Nobody yet. Everyone who enquires on the website with a phone number lands here by themselves.</td></tr><?php endif; ?>
        </tbody>
    </table>
    <?php if (count($all) > 500): ?><p class="help">Showing the latest 500 of <?= count($all) ?> — search or export the CSV for everyone.</p><?php endif; ?>
</div>

<?php elseif ($tab === 'follow'):
    $latest = lead_latest_enquiries();
    $today = date('Y-m-d');
    $rows = [];
    $tally = ['due' => 0, 'new' => 0, 'hot' => 0] + array_fill_keys(array_keys(LEAD_WANTS), 0);
    foreach ($pdo->query('SELECT * FROM buyer_leads WHERE opted_out_at IS NULL ORDER BY last_seen_at DESC LIMIT 2000') as $r) {
        $e = $latest[(string) $r['phone']] ?? null;
        $r['_want'] = lead_want_for((string) ($e['type'] ?? $r['source']));
        $r['_f'] = lead_followup((int) $r['id']);
        $r['_due'] = $r['_f']['next'] !== '' && $r['_f']['next'] <= $today && !in_array($r['_f']['stage'], ['won', 'lost'], true);
        $tally[$r['_want']]++;
        $tally['due'] += $r['_due'] ? 1 : 0;
        $tally['new'] += $r['_f']['stage'] === 'new' ? 1 : 0;
        $tally['hot'] += $r['_f']['stage'] === 'hot' ? 1 : 0;
        if (($want !== '' && $r['_want'] !== $want) || ($stageF === 'due' && !$r['_due']) || ($stageF !== '' && $stageF !== 'due' && $r['_f']['stage'] !== $stageF)) {
            continue;
        }
        if ($q !== '' && stripos($r['name'] . ' ' . $r['phone'] . ' ' . $r['email'] . ' ' . $r['vehicle_title'], $q) === false) {
            continue;
        }
        $rows[] = $r;
    }
    // Due and overdue first, then hot, then new (newest first), then the rest.
    $rank = static fn(array $r): int => $r['_due'] ? 0 : (['hot' => 1, 'new' => 2, 'contacted' => 3, 'waiting' => 3, 'won' => 5, 'lost' => 6][$r['_f']['stage']] ?? 4);
    usort($rows, static fn($a, $b) => [$rank($a), $a['_f']['next'] ?: '9', -strtotime((string) $a['last_seen_at'])] <=> [$rank($b), $b['_f']['next'] ?: '9', -strtotime((string) $b['last_seen_at'])]);
    $fl = static fn(array $x): string => url('admin/leads.php', array_filter(['tab' => 'follow', 'want' => $want, 'stage' => $stageF] + $x, static fn($v) => $v !== ''));
?>
<div class="chips-row mb-1">
    <a class="cat-pill<?= $want === '' ? ' active' : '' ?>" href="<?= e($fl(['want' => ''])) ?>">Everyone</a>
    <?php foreach (LEAD_WANTS as $k => [$label, $icon]): ?>
        <a class="cat-pill<?= $want === $k ? ' active' : '' ?>" href="<?= e($fl(['want' => $k])) ?>"><i class="fa-solid <?= $icon ?>"></i> <?= e($label) ?> (<?= $tally[$k] ?>)</a>
    <?php endforeach; ?>
</div>
<div class="chips-row mb-1">
    <a class="cat-pill<?= $stageF === '' ? ' active' : '' ?>" href="<?= e($fl(['stage' => ''])) ?>">Any stage</a>
    <a class="cat-pill<?= $stageF === 'due' ? ' active' : '' ?>" href="<?= e($fl(['stage' => 'due'])) ?>"><i class="fa-solid fa-bell"></i> Due today (<?= $tally['due'] ?>)</a>
    <a class="cat-pill<?= $stageF === 'new' ? ' active' : '' ?>" href="<?= e($fl(['stage' => 'new'])) ?>">New (<?= $tally['new'] ?>)</a>
    <a class="cat-pill<?= $stageF === 'hot' ? ' active' : '' ?>" href="<?= e($fl(['stage' => 'hot'])) ?>">Hot (<?= $tally['hot'] ?>)</a>
    <?php foreach (['contacted', 'waiting', 'won', 'lost'] as $k): ?><a class="cat-pill<?= $stageF === $k ? ' active' : '' ?>" href="<?= e($fl(['stage' => $k])) ?>"><?= e(LEAD_STAGES[$k][0]) ?></a><?php endforeach; ?>
    <form method="get" class="row" style="gap:.4rem;margin-left:auto"><input type="hidden" name="tab" value="follow"><input type="hidden" name="want" value="<?= e($want) ?>"><input type="hidden" name="stage" value="<?= e($stageF) ?>">
        <input class="input" name="q" value="<?= e($q) ?>" placeholder="Name, number, vehicle" style="width:13rem"><button class="btn btn-outline btn-sm">Search</button></form>
</div>
<p class="help">Everyone who enquired, grouped by what they asked about. Press <strong>WhatsApp</strong> for a ready follow-up message (it marks them Contacted), set the stage and the next follow-up date, and open their <strong>client file</strong> for their applications, invoices and payments. Due follow-ups also show on Today.</p>

<div class="admin-card table-wrap">
    <table class="table">
        <thead><tr><th>Client</th><th>Asked about</th><th>Stage &amp; next follow-up</th><th></th></tr></thead>
        <tbody>
        <?php foreach (array_slice($rows, 0, 300) as $r): $f = $r['_f']; ?>
            <tr id="lead-<?= (int) $r['id'] ?>"<?= $r['_due'] ? ' style="background:#fff6db"' : '' ?>>
                <td><strong><?= e($r['name']) ?></strong> <span class="status-tag <?= $statusLabel[lead_status($r, $accounts)][1] ?>"><?= e($statusLabel[lead_status($r, $accounts)][0]) ?></span>
                    <br><a href="https://wa.me/<?= e($r['phone']) ?>" target="_blank" rel="noopener" class="help">+<?= e($r['phone']) ?></a><?= $r['email'] ? ' · <span class="help">' . e($r['email']) . '</span>' : '' ?>
                    <br><a class="view-all" href="<?= e(url('admin/client.php', ['q' => $r['email'] ?: $r['phone']])) ?>"><i class="fa-solid fa-folder-open"></i> Client file</a></td>
                <td><i class="fa-solid <?= LEAD_WANTS[$r['_want']][1] ?>"></i> <strong><?= e(LEAD_WANTS[$r['_want']][0]) ?></strong>
                    <br><?= $r['vehicle_id'] ? '<a href="' . e(url('admin/vehicle-edit.php', ['id' => $r['vehicle_id']])) . '">' . e((string) $r['vehicle_title']) . '</a>' : e((string) ($r['vehicle_title'] ?: '—')) ?>
                    <br><span class="help">Last enquiry <?= e(format_datetime((string) $r['last_seen_at'], 'j M Y')) ?> · <?= (int) $r['enquiries'] ?> in total<?= $r['last_contacted_at'] ? ' · messaged ' . e(format_datetime((string) $r['last_contacted_at'], 'j M')) : '' ?></span></td>
                <td>
                    <form method="post" class="row" style="gap:.35rem;flex-wrap:wrap;align-items:center"><?= csrf_field() ?>
                        <input type="hidden" name="action" value="follow_save"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>"><input type="hidden" name="want" value="<?= e($want) ?>"><input type="hidden" name="stage_f" value="<?= e($stageF) ?>">
                        <select class="select" name="stage" style="width:auto"><?php foreach (LEAD_STAGES as $k => [$label]): ?><option value="<?= $k ?>"<?= $f['stage'] === $k ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select>
                        <input class="input" type="date" name="next" value="<?= e($f['next']) ?>" style="width:auto" title="Next follow-up">
                        <input class="input" name="notes" value="<?= e((string) $r['notes']) ?>" placeholder="Note, e.g. wants finance, call after 5pm" style="flex:1;min-width:12rem">
                        <button class="btn btn-outline btn-sm" type="submit">Save</button>
                    </form>
                    <?php if ($r['_due']): ?><span class="help" style="color:#7a5a00"><i class="fa-solid fa-bell"></i> Follow up <?= $f['next'] < $today ? 'overdue since' : 'due' ?> <?= e(format_datetime($f['next'], 'D j M')) ?></span><?php elseif ($f['at'] !== ''): ?><span class="help">Updated <?= e(format_datetime($f['at'], 'j M H:i')) ?><?= $f['by'] !== '' ? ' by ' . e($f['by']) : '' ?></span><?php endif; ?>
                </td>
                <td><form method="post" target="_blank"><?= csrf_field() ?><input type="hidden" name="action" value="follow_wa"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>"><input type="hidden" name="want_of" value="<?= e($r['_want']) ?>">
                    <button class="btn btn-brand btn-sm" type="submit"><i class="fa-brands fa-whatsapp"></i> WhatsApp</button></form></td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$rows): ?><tr><td colspan="4" class="help">Nobody here with these filters.</td></tr><?php endif; ?>
        </tbody>
    </table>
    <?php if (count($rows) > 300): ?><p class="help">Showing the first 300 of <?= count($rows) ?> — filter or search to narrow it down.</p><?php endif; ?>
</div>

<?php elseif ($tab === 'campaign'):
    $groups = ['cars' => LEAD_INTERESTS['cars'][0], 'trucks' => LEAD_INTERESTS['trucks'][0], 'plant' => LEAD_INTERESTS['plant'][0], 'other' => 'Not sure what they want'];
    $group = isset($groups[input('group')]) ? input('group') : 'cars';
    $segment = $group === 'other' ? null : $group;
    $picks = campaign_picks($segment);
    $queue = array_values(array_filter($all, static fn(array $r): bool => !$r['opted_out_at']
        && ($group === 'other' ? $r['interest'] === null : $r['interest'] === $group)));
    $done = count(array_filter($queue, static fn(array $r): bool => $r['last_campaign'] === $week));
?>

<div class="admin-card">
    <h2 class="mb-0">Week <?= e(substr($week, -2)) ?> campaign</h2>
    <p class="help">One message a week per group: new stock, 5 vehicles worth a look, the <?= e(VIEWING_DAY) ?> viewing, and closing times.
        Each person's message opens with their name and the vehicle they asked about. WhatsApp only allows bulk sending through its paid Business API,
        so press <strong>Open WhatsApp</strong> for each person and then Send — or copy the group message into a WhatsApp Business broadcast list
        (Export CSV gives you the numbers). People who reply STOP: press <em>Replied STOP</em> on the database tab and they are never shown again.</p>
    <div class="chips-row">
        <?php foreach ($groups as $key => $label): ?>
            <a class="cat-pill<?= $group === $key ? ' active' : '' ?>" href="<?= e($self(['group' => $key])) ?>"><?= e($label) ?></a>
        <?php endforeach; ?>
    </div>
</div>

<div class="form-grid review-grid" style="align-items:start">
    <div class="admin-card">
        <h3 class="mb-0">This week's message — <?= e($groups[$group]) ?></h3>
        <p class="help">For a broadcast list or a status post. <?= count($picks) < 5 ? 'Only ' . count($picks) . ' open lot(s) with photos and a day left in this group right now.' : '' ?></p>
        <textarea class="textarea campaign-text" id="campaignText" rows="22" readonly><?= e(campaign_message($segment, null, $picks)) ?></textarea>
        <button class="btn btn-brand mt-1" type="button" data-copy-from="#campaignText"><i class="fa-solid fa-copy"></i> Copy message</button>
        <?php if ($picks): ?>
            <div class="campaign-picks mt-1">
                <?php foreach ($picks as $v): ?>
                    <a href="<?= e(vehicle_url($v)) ?>" target="_blank"><img src="<?= e(media($v['cover'])) ?>" alt="" loading="lazy"><span><?= e(vehicle_title($v)) ?></span></a>
                <?php endforeach; ?>
            </div>
            <p class="help">Send these photos with the message — pictures get far more replies than text alone.</p>
        <?php endif; ?>
    </div>

    <div class="admin-card">
        <h3 class="mb-0">Send to each person</h3>
        <p class="help"><strong><?= $done ?> of <?= count($queue) ?></strong> sent this week.</p>
        <?php if ($queue): ?>
            <progress class="campaign-progress" max="<?= count($queue) ?>" value="<?= $done ?>"></progress>
        <?php endif; ?>
        <ul class="campaign-queue">
            <?php foreach (array_slice($queue, 0, 200) as $r): $sent = $r['last_campaign'] === $week; ?>
                <li<?= $sent ? ' class="sent"' : '' ?>>
                    <div><strong><?= e($r['name']) ?></strong> <span class="status-tag <?= $statusLabel[$r['_status']][1] ?>"><?= e($statusLabel[$r['_status']][0]) ?></span>
                        <br><span class="help">+<?= e($r['phone']) ?><?= $r['vehicle_title'] ? ' · asked about ' . e((string) $r['vehicle_title']) : '' ?></span></div>
                    <form method="post" target="_blank" class="campaign-send">
                        <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                        <button class="btn <?= $sent ? 'btn-outline' : 'btn-whatsapp' ?> btn-sm" name="action" value="sent"><i class="fa-brands fa-whatsapp"></i> <?= $sent ? 'Sent — open again' : 'Open WhatsApp' ?></button>
                    </form>
                </li>
            <?php endforeach; ?>
            <?php if (!$queue): ?><li class="help">Nobody in this group yet.</li><?php endif; ?>
        </ul>
    </div>
</div>
<script>
document.querySelectorAll('.campaign-send').forEach(f => f.addEventListener('submit', () => {
    const li = f.closest('li'); li.classList.add('sent');
    const b = f.querySelector('button'); b.className = 'btn btn-outline btn-sm'; b.innerHTML = '<i class="fa-brands fa-whatsapp"></i> Sent — open again';
}));
document.querySelectorAll('[data-copy-from]').forEach(b => b.addEventListener('click', () => {
    const t = document.querySelector(b.dataset.copyFrom); t.select();
    (navigator.clipboard ? navigator.clipboard.writeText(t.value) : Promise.reject()).catch(() => document.execCommand('copy'));
    b.innerHTML = '<i class="fa-solid fa-check"></i> Copied';
}));
</script>

<?php else:
    // Everyone who arrived with somebody's code, whoever's code it was.
    $referred = array_values(array_filter($all, static fn(array $r): bool => !empty($r['referred_code'])));
    $board = [];
    foreach ($referred as $r) {
        $board[$r['referred_code']] ??= ['who' => referrer_for((string) $r['referred_code']), 'count' => 0, 'paid' => 0];
        $board[$r['referred_code']]['count']++;
        $board[$r['referred_code']]['paid'] += $r['_status'] === 'paid' ? 1 : 0;
    }
    uasort($board, static fn($a, $b) => $b['count'] <=> $a['count']);
?>

<div class="admin-card">
    <h2 class="mb-0">Bring a buyer</h2>
    <?php if (!referrals_on()): ?>
        <p class="callout callout-warn mb-0">Referrals are switched off. Type the reward (e.g. "R1 000 cash" or "R500 fuel voucher") in
            <a href="<?= url('admin/referrals.php') ?>">Admin → Bring a buyer</a> to switch them on.</p>
    <?php else: ?>
        <p class="help mb-0">Reward: <strong><?= e(referral_reward()) ?></strong> per buyer who buys. Anyone can get a link at
            <a href="<?= e(absolute_url('refer.php')) ?>" target="_blank"><?= e(absolute_url('refer.php')) ?></a>; bidders have theirs under My account,
            and it is added to every lot they share and to their weekly campaign message. Registrations from bidders' links are also on
            <a href="<?= url('admin/referrals.php') ?>">Bring a buyer</a>.</p>
    <?php endif; ?>
</div>

<?php if ($board): ?>
<div class="admin-card table-wrap">
    <h3>Top referrers</h3>
    <table class="table">
        <thead><tr><th>Referrer</th><th>WhatsApp</th><th>People brought</th><th>Paid bidders among them</th></tr></thead>
        <tbody>
        <?php foreach (array_slice($board, 0, 20, true) as $code => $b): ?>
            <tr><td><strong><?= e($b['who']['name'] ?? 'Unknown code') ?></strong> <span class="help"><?= e($code) ?> · <?= e($b['who']['kind'] ?? '') ?></span></td>
                <td><?= !empty($b['who']['phone']) ? '<a href="https://wa.me/' . e(wa_number($b['who']['phone'])) . '" target="_blank" rel="noopener">' . e($b['who']['phone']) . '</a>' : '—' ?></td>
                <td><?= $b['count'] ?></td><td><?= $b['paid'] ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>

<div class="admin-card table-wrap">
    <h3>People who came through a link</h3>
    <table class="table">
        <thead><tr><th>Who</th><th>Brought by</th><th>Registered?</th><th>First seen</th><th>Reward</th></tr></thead>
        <tbody>
        <?php foreach ($referred as $r): $by = $board[$r['referred_code']]['who'] ?? null; ?>
            <tr><td><strong><?= e($r['name']) ?></strong><br><span class="help">+<?= e($r['phone']) ?><?= $r['vehicle_title'] ? ' · ' . e((string) $r['vehicle_title']) : '' ?></span></td>
                <td><?= e($by['name'] ?? $r['referred_code']) ?></td>
                <td><span class="status-tag <?= $statusLabel[$r['_status']][1] ?>"><?= e($statusLabel[$r['_status']][0]) ?></span></td>
                <td><?= e(format_datetime($r['first_seen_at'], 'j M Y')) ?></td>
                <td><form method="post"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                    <?php if ($r['reward_paid_at']): ?>
                        <span class="status-tag green">Paid <?= e(format_datetime($r['reward_paid_at'], 'j M')) ?></span> <button class="btn btn-outline btn-sm" name="action" value="unrewarded">Undo</button>
                    <?php else: ?>
                        <button class="btn btn-outline btn-sm" name="action" value="rewarded" data-confirm="Did <?= e($r['name']) ?> buy, and has <?= e($by['name'] ?? 'the referrer') ?> been paid the reward?">Reward paid</button>
                    <?php endif; ?></form></td></tr>
        <?php endforeach; ?>
        <?php if (!$referred): ?><tr><td colspan="5" class="help">Nobody has come in through a link yet. Share refer.php in your WhatsApp status and Facebook groups to get it going.</td></tr><?php endif; ?>
        </tbody>
    </table>
</div>

<?php endif; ?>

<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
