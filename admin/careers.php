<?php
/**
 * Admin → Careers: intakes, applicants and the leads they bring. Three successful leads earn an
 * interview; the office books it here and the applicant is emailed at every step.
 * See includes/careers.php and careers.php.
 */
require_once dirname(__DIR__) . '/config.php';
require_admin();

if (!careers_ready()) {
    $admin_title = 'Careers';
    $admin_nav = 'careers';
    require APP_ROOT . '/includes/admin-header.php';
    echo database_update_notice('Careers');
    require APP_ROOT . '/includes/admin-footer.php';
    exit;
}
$pdo = db();
career_auto_confirm();

// A hiring document.
if (input('doc') !== '' && has_tables('career_documents')) {
    $stmt = $pdo->prepare('SELECT file_path FROM career_documents WHERE id = ?');
    $stmt->execute([(int) input('doc')]);
    career_send_file((string) $stmt->fetchColumn());
}
// A screenshot an applicant uploaded.
if (input('proof') !== '' && has_tables('career_proofs')) {
    $stmt = $pdo->prepare('SELECT * FROM career_proofs WHERE id = ?');
    $stmt->execute([(int) input('proof')]);
    $proof = $stmt->fetch();
    career_send_file($proof ? (string) (input('thumb') !== '' && $proof['thumb_path'] ? $proof['thumb_path'] : $proof['file_path']) : '');
}
// A CV, straight from the protected folder.
if (input('cv') !== '') {
    $app = career_application((int) input('cv'));
    career_send_file($app ? (string) $app['cv_path'] : '');
}

$intakeFilter = (int) input('intake');
$statusFilter = array_key_exists(input('status'), CAREER_STATUSES) ? input('status') : '';
$vacancyFilter = (int) input('vacancy');
$back = url('admin/careers.php', array_filter(['intake' => $intakeFilter ?: null, 'status' => $statusFilter ?: null, 'vacancy' => $vacancyFilter ?: null]));

if (is_post()) {
    require_csrf();
    $do = input('do');
    $appId = (int) input('app');
    $app = $appId ? career_application($appId) : null;
    $anchor = $app ? '#app' . $app['id'] : '';

    $rating = max(0, min(5, (int) input('rating')));
    if ($app && $rating && in_array($do, ['approve', 'reject'], true) && has_column('career_applications', 'review_rating')) {
        $pdo->prepare('UPDATE career_applications SET review_rating = ? WHERE id = ?')->execute([$rating, $app['id']]);
    }
    if ($app && $do === 'interview_rate' && has_column('career_applications', 'interview_rating')) {
        $pdo->prepare('UPDATE career_applications SET interview_rating = ?, interview_notes = ? WHERE id = ?')
            ->execute([$rating ?: null, trim(input('interview_notes')) ?: null, $app['id']]);
        flash('success', 'Interview rating saved' . ($rating ? ': ' . career_stars($rating) : '') . '.');
        redirect($back . $anchor);
    }
    if ($app && $do === 'approve') {
        career_approve($app);
        flash('success', $app['first_name'] . ' is approved — their link, vehicles, welcome email and personal contract to sign have gone out.');
        redirect(input('from') === 'review' ? $back . '#review' : $back . $anchor);
    }
    if ($app && $do === 'reject') {
        career_reject($app, input('reject_note'));
        flash('success', $app['first_name'] . '\'s application was declined and they were told kindly.');
        redirect(input('from') === 'review' ? $back . '#review' : $back . $anchor);
    }
    if ($do === 'doc_decide') {
        career_doc_decide((int) input('doc_id'), input('to'), input('doc_note'));
        flash('success', input('to') === 'accepted' ? 'Document accepted.' : 'Document rejected — they were asked to upload it again.');
        redirect($back . $anchor);
    }
    if ($app && $do === 'contract_make') {
        $problem = career_contract_issue($app);
        flash($problem === '' ? 'success' : 'error', $problem === '' ? 'A fresh contract was made and sent — ' . $app['first_name'] . ' can download it on their dashboard.' : $problem);
        redirect($back . $anchor);
    }
    if ($do === 'contract_settings') {
        set_setting('career_contract_hod', mb_substr(trim(input('contract_hod')), 0, 120));
        set_setting('career_contract_basic', mb_substr(trim(input('contract_basic')), 0, 40) ?: 'R4 800');
        set_setting('career_contract_hours', (string) max(1, min(45, (int) input('contract_hours') ?: 35)));
        flash('success', 'Contract details saved — new contracts use them.');
        redirect($back . '#intakes');
    }
    if ($app && $do === 'contract') {
        $problem = !empty($_FILES['contract']) ? career_doc_store($app, $_FILES['contract'], 'contract', true) : 'Choose the contract file.';
        if ($problem === '') {
            mail_send((string) $app['email'], $app['first_name'] . ' ' . $app['last_name'], 'Your contract is ready to sign — ' . SITE_NAME,
                mail_template('Your contract', '<p>Hi ' . e($app['first_name']) . ',</p><p>Your contract is ready. Download it from your dashboard, sign every page, and upload the signed copy there.</p>',
                    'Open my documents', career_progress_url($app, 'documents')), ['kind' => 'career_contract']);
        }
        flash($problem === '' ? 'success' : 'error', $problem === '' ? 'Contract sent — ' . $app['first_name'] . ' can download it on their dashboard.' : $problem);
        redirect($back . $anchor);
    }
    if ($do === 'commission_confirm' && has_tables('career_commissions')) {
        $amount = round(max(0, (float) str_replace([' ', ','], ['', '.'], input('amount'))), 2);
        $pdo->prepare("UPDATE career_commissions SET status = 'confirmed', amount = ?, confirmed_at = NOW(), note = ? WHERE id = ? AND status = 'estimate'")
            ->execute([$amount, trim(input('note')) ?: null, (int) input('commission_id')]);
        flash('success', 'Commission confirmed: ' . format_rand($amount) . ' — it is in the next pay run.');
        redirect($back . $anchor);
    }
    if ($do === 'commission_cancel' && has_tables('career_commissions')) {
        $pdo->prepare("UPDATE career_commissions SET status = 'cancelled', note = ? WHERE id = ? AND status <> 'paid'")->execute([trim(input('note')) ?: 'Cancelled by the office', (int) input('commission_id')]);
        flash('success', 'Commission cancelled.');
        redirect($back . $anchor);
    }
    if ($do === 'pay_run' && has_tables('career_commissions')) {
        $ids = array_values(array_filter(array_map('intval', explode(',', input('ids')))));
        $date = input('paid_at') ?: date('Y-m-d');
        $ref = mb_substr(trim(input('paid_ref')), 0, 60);
        if ($ids && $app) {
            $in = implode(',', $ids);
            $total = (float) $pdo->query("SELECT SUM(amount) FROM career_commissions WHERE id IN ({$in}) AND status = 'confirmed' AND application_id = " . (int) $app['id'])->fetchColumn();
            $pdo->prepare("UPDATE career_commissions SET status = 'paid', paid_at = ?, paid_ref = ? WHERE id IN ({$in}) AND status = 'confirmed' AND application_id = ?")
                ->execute([$date, $ref ?: null, (int) $app['id']]);
            career_commission_paid_mail($app, $total, $date, $ref);
            flash('success', format_rand($total) . ' marked paid to ' . $app['first_name'] . ' — they were emailed and their statement is updated.');
        }
        redirect($back . '#payrun');
    }
    if ($app && $do === 'delete_all') {
        $ok = career_delete_all($app);
        flash($ok ? 'success' : 'error', $ok ? 'All of ' . $app['first_name'] . '\'s information was deleted.' : 'Employees\' records are kept by law and cannot be deleted here.');
        redirect($back);
    }
    if ($do === 'cleanup') {
        $n = 0;
        foreach (career_old_applications() as $old) {
            $n += career_delete_all($old) ? 1 : 0;
        }
        flash('success', $n . ' old declined or closed application' . ($n === 1 ? '' : 's') . ' deleted (POPIA).');
        redirect($back);
    }
    if ($app && $do === 'commission') {
        $rate = max(0, min(100, (float) str_replace(',', '.', input('commission_rate'))));
        $pdo->prepare('UPDATE career_applications SET commission_rate = ? WHERE id = ?')->execute([$rate, $app['id']]);
        flash('success', 'Commission rate set to ' . $rate . '%.');
        redirect($back . $anchor);
    }
    if ($do === 'vacancy_save' && has_tables('career_vacancies')) {
        career_vacancy_save($_POST, (int) input('vacancy_id'));
        flash('success', 'Vacancy saved — ' . (input('is_open') !== '' ? 'it shows on the Careers page.' : 'it is hidden from the Careers page.'));
        redirect($back . '#vacancies');
    }
    if ($do === 'vacancy_delete' && has_tables('career_vacancies')) {
        $pdo->prepare('UPDATE career_applications SET vacancy_id = NULL WHERE vacancy_id = ?')->execute([(int) input('vacancy_id')]);
        $pdo->prepare('DELETE FROM career_vacancies WHERE id = ?')->execute([(int) input('vacancy_id')]);
        flash('success', 'Vacancy deleted. Candidates working towards it stay on the entry-level route.');
        redirect($back . '#vacancies');
    }
    if ($do === 'pay_save') {
        set_setting('career_auto_approve', input('auto_approve') !== '' ? '1' : '0');
        set_setting('career_pay', mb_substr(trim(input('career_pay')), 0, 150));
        set_setting('career_basic_days', (string) max(0, min(31, (int) input('basic_days'))));
        set_setting('career_basic_leads', (string) max(0, min(100, (int) input('basic_leads'))));
        flash('success', 'Pay line saved — it shows on the Careers page and in the emails.');
        redirect($back . '#intakes');
    }
    if ($do === 'intake_save') {
        $data = [
            mb_substr(trim(input('title')), 0, 150) ?: 'New intake',
            mb_substr(trim(input('role')), 0, 150) ?: 'Advertising Associate (entry level)',
            mb_substr(trim(input('location')), 0, 150) ?: 'Work from anywhere in South Africa · Centurion head office',
            trim(input('summary')) ?: null,
            input('opens_on') ?: date('Y-m-d'),
            input('closes_on') ?: date('Y-m-d', strtotime('+30 days')),
            max(1, (int) input('places', '20')),
            max(1, min(20, (int) input('leads_needed', '3'))),
            input('is_open') !== '' ? 1 : 0,
        ];
        if ((int) input('intake_id')) {
            $pdo->prepare('UPDATE career_intakes SET title = ?, role = ?, location = ?, summary = ?, opens_on = ?, closes_on = ?, places = ?, leads_needed = ?, is_open = ? WHERE id = ?')
                ->execute([...$data, (int) input('intake_id')]);
            flash('success', 'Intake saved.');
        } else {
            $pdo->prepare('INSERT INTO career_intakes (title, role, location, summary, opens_on, closes_on, places, leads_needed, is_open) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute($data);
            flash('success', 'Intake created — it shows on the Careers page from ' . format_datetime($data[4], 'j F') . '.');
        }
        redirect($back . '#intakes');
    }
    if ($do === 'lead' && in_array(input('to'), ['successful', 'rejected', 'pending'], true)) {
        career_lead_decide((int) input('lead'), input('to'));
        flash('success', input('to') === 'successful' ? 'Lead confirmed — the applicant has been emailed.' : 'Lead updated.');
        redirect(input('from') === 'queue' ? $back . '#queue' : $back . $anchor);
    }
    if ($app && $do === 'add_lead') {
        $id = career_lead_record('manual', input('lead_name'), input('lead_phone'), input('lead_email'), [], mb_substr(input('lead_note'), 0, 255) ?: 'Added by the office', $app);
        flash($id ? 'success' : 'error', $id ? 'Lead added. Confirm it when it is successful.' : 'Not added — that person is already counted (or it is the applicant\'s own number).');
        redirect($back . $anchor);
    }
    if ($app && $do === 'interview') {
        $at = input('interview_at');
        if (!strtotime($at)) {
            flash('error', 'Pick a date and time for the interview.');
            redirect($back . $anchor);
        }
        $pdo->prepare("UPDATE career_applications SET status = 'interview', interview_at = ?, interview_where = ? WHERE id = ?")
            ->execute([date('Y-m-d H:i:s', strtotime($at)), mb_substr(trim(input('interview_where')), 0, 190) ?: 'Online (link sent on WhatsApp)', $app['id']]);
        $sent = mail_career_interview(career_application($app['id']));
        flash('success', 'Interview booked' . ($sent ? ' and emailed to ' . $app['first_name'] . '.' : ' — the email could not be sent, so tell them on WhatsApp.'));
        redirect($back . $anchor);
    }
    if ($app && in_array($do, ['hired', 'closed'], true)) {
        $pdo->prepare('UPDATE career_applications SET status = ? WHERE id = ?')->execute([$do, $app['id']]);
        if (input('notify') !== '') {
            mail_career_outcome($app, $do, input('outcome_note'));
        }
        flash('success', $do === 'hired' ? $app['first_name'] . ' is hired — congratulations to the team!' : 'Application closed.');
        redirect($back . $anchor);
    }
    if ($app && $do === 'reopen') {
        $pdo->prepare("UPDATE career_applications SET status = 'active' WHERE id = ?")->execute([$app['id']]);
        flash('success', 'Back to advertising.');
        redirect($back . $anchor);
    }
    if ($app && $do === 'notes') {
        $pdo->prepare('UPDATE career_applications SET notes = ? WHERE id = ?')->execute([trim(input('notes')) ?: null, $app['id']]);
        flash('success', 'Notes saved.');
        redirect($back . $anchor);
    }
    if ($app && $do === 'resend') {
        $in = $app['intake_id'] ? career_intake((int) $app['intake_id']) : null;
        $in = $in ?: ['title' => 'Careers', 'leads_needed' => 3];
        $sent = in_array($app['status'], CAREER_WORKING, true) ? mail_career_welcome($app, $in) : mail_career_received($app, $in);
        flash($sent ? 'success' : 'error', $sent ? 'Their link email was sent again.' : 'The email could not be sent — check Admin → Email, or send their page link on WhatsApp.');
        redirect($back . $anchor);
    }
}

$intakes = $pdo->query('SELECT i.*, (SELECT COUNT(*) FROM career_applications a WHERE a.intake_id = i.id) AS applicants FROM career_intakes i ORDER BY i.opens_on DESC')->fetchAll();
$open = career_open_intake();
$where = ['1=1'];
$params = [];
if ($intakeFilter) {
    $where[] = 'a.intake_id = ?';
    $params[] = $intakeFilter;
}
if ($vacancyFilter && has_column('career_applications', 'vacancy_id')) {
    $where[] = 'a.vacancy_id = ?';
    $params[] = $vacancyFilter;
}
if ($statusFilter !== '') {
    $where[] = 'a.status = ?';
    $params[] = $statusFilter;
}
$stmt = $pdo->prepare("SELECT a.*, i.leads_needed, i.title AS intake_title,
        (SELECT COUNT(*) FROM career_leads l WHERE l.application_id = a.id AND l.status = 'successful') AS wins,
        (SELECT COUNT(*) FROM career_leads l WHERE l.application_id = a.id AND l.status = 'pending') AS waiting
    FROM career_applications a LEFT JOIN career_intakes i ON i.id = a.intake_id
    WHERE " . implode(' AND ', $where) . "
    ORDER BY FIELD(a.status, 'pending', 'earned', 'interview', 'active', 'hired', 'closed', 'rejected'), wins DESC" . (has_column('career_applications', 'review_rating') ? ', COALESCE(a.interview_rating, a.review_rating, 0) DESC' : '') . ", a.id DESC LIMIT 300");
$stmt->execute($params);
$apps = $stmt->fetchAll();
$leadsBy = [];
if ($apps) {
    foreach ($pdo->query('SELECT * FROM career_leads WHERE application_id IN (' . implode(',', array_map(static fn($a) => (int) $a['id'], $apps)) . ') ORDER BY id DESC') as $l) {
        $leadsBy[(int) $l['application_id']][] = $l;
    }
}
$proofsBy = [];
if ($apps && has_tables('career_proofs')) {
    foreach ($pdo->query('SELECT * FROM career_proofs WHERE application_id IN (' . implode(',', array_map(static fn($a) => (int) $a['id'], $apps)) . ') ORDER BY id DESC') as $pf) {
        $proofsBy[(int) $pf['application_id']][] = $pf;
    }
}
$queue = $pdo->query("SELECT l.*, a.first_name AS app_first, a.last_name AS app_last, a.id AS app_id
    FROM career_leads l JOIN career_applications a ON a.id = l.application_id
    WHERE l.status = 'pending' ORDER BY (l.kind = 'registration'), l.id LIMIT 60")->fetchAll();
$allVacancies = career_vacancies(true);
$vacancyNames = array_column($allVacancies, 'title', 'id');
$roleOf = static fn(array $a): string => $vacancyNames[(int) ($a['vacancy_id'] ?? 0)] ?? 'Advertising Associate (entry level)';
$review = $pdo->query("SELECT a.*, i.title AS intake_title FROM career_applications a LEFT JOIN career_intakes i ON i.id = a.intake_id
    WHERE a.status = 'pending' ORDER BY a.id LIMIT 100")->fetchAll();
$tiles = $pdo->query("SELECT SUM(status = 'pending') AS pending, SUM(status = 'active') AS active, SUM(status = 'earned') AS earned, SUM(status = 'interview') AS interview, SUM(status = 'hired') AS hired FROM career_applications")->fetch();

$admin_title = 'Careers';
$admin_nav = 'careers';
$admin_actions = '<a class="btn btn-outline" href="' . url('careers.php') . '" target="_blank" rel="noopener"><i class="fa-solid fa-arrow-up-right-from-square"></i> Careers page</a>';
require APP_ROOT . '/includes/admin-header.php';
/** Five clickable stars (radio buttons) named "rating". */
$starPicker = static function (?int $current, string $id): string {
    $html = '<span class="star-pick" role="radiogroup" aria-label="Rating">';
    for ($i = 5; $i >= 1; $i--) {   // reversed in the markup so CSS can light up the stars to the left
        $html .= '<input type="radio" name="rating" value="' . $i . '" id="' . $id . '-' . $i . '"' . ((int) $current === $i ? ' checked' : '') . '>'
            . '<label for="' . $id . '-' . $i . '" title="' . $i . ' star' . ($i === 1 ? '' : 's') . '">★</label>';
    }
    return $html . '</span>';
};
$qa = static function (array $a): string {
    $out = '';
    foreach (career_answer_list($a['answers'] ?? null) as [$q, $ans]) {
        $out .= '<div class="career-qa"><span>' . e($q) . '</span><strong>' . nl2br(e($ans)) . '</strong></div>';
    }
    return $out !== '' ? '<div class="career-qas">' . $out . '</div>' : '';
};
?>
<div class="career-admin-tiles">
    <a href="#review" class="<?= (int) $tiles['pending'] ? 'hot' : '' ?>"><strong><?= (int) $tiles['pending'] ?></strong><span>To review</span></a>
    <a href="<?= url('admin/careers.php', ['status' => 'active']) ?>"><strong><?= (int) $tiles['active'] ?></strong><span>Advertising</span></a>
    <a href="#queue"><strong><?= count(array_filter($queue, static fn($l) => $l['kind'] !== 'registration')) ?></strong><span>Leads to confirm</span></a>
    <a href="<?= url('admin/careers.php', ['status' => 'earned']) ?>" class="<?= (int) $tiles['earned'] ? 'hot' : '' ?>"><strong><?= (int) $tiles['earned'] ?></strong><span>Interviews to book</span></a>
    <a href="<?= url('admin/careers.php', ['status' => 'interview']) ?>"><strong><?= (int) $tiles['interview'] ?></strong><span>Interviews booked</span></a>
    <a href="<?= url('admin/careers.php', ['status' => 'hired']) ?>"><strong><?= (int) $tiles['hired'] ?></strong><span>Hired</span></a>
</div>

<?php if (!$open): ?>
<div class="admin-card" style="border-left:4px solid #f2b705">
    <strong><i class="fa-solid fa-circle-info"></i> No intake is open, so the Careers page shows "No intake open right now".</strong>
    <span class="text-muted">Create one below to start taking applications.</span>
</div>
<?php endif; ?>

<?php if ($review): ?>
<div class="admin-card mt-2" id="review" style="border-left:4px solid #f2b705">
    <h2 style="margin-top:0">Applications to review (<?= count($review) ?>)</h2>
    <p class="text-muted">Approve to send their link, 3 vehicles and the welcome email. Decline sends a kind "not this intake" email.</p>
    <?php foreach ($review as $r): ?>
    <div class="career-review">
        <div class="career-review-who">
            <strong><?= e($r['first_name'] . ' ' . $r['last_name']) ?> <span class="status-tag navy"><?= e($roleOf($r)) ?></span></strong>
            <span class="help"><?= e(trim((SADC_COUNTRIES[$r['country']] ?? $r['country']) . ($r['city'] ? ' · ' . $r['city'] : ''))) ?> · applied <?= e(format_datetime($r['created_at'], 'j M H:i')) ?></span>
            <span class="help"><?= $r['has_bank'] ? '<i class="fa-solid fa-building-columns"></i> Has a bank account' . ($r['bank_name'] ? ' (' . e($r['bank_name']) . ')' : '') : '<span style="color:#a33">No bank account</span>' ?>
                <?= career_bank_ready($r) ? ' · details filled in' : '' ?><?= $r['languages'] ? ' · ' . e($r['languages']) : '' ?>
                · <i class="fa-solid fa-graduation-cap"></i> Academy <?= career_academy_passed($r) ?>/<?= count(career_academy_modules()) ?>
                <?= !empty($r['referred_by']) && ($inv = career_application((int) $r['referred_by'])) ? ' · invited by ' . e($inv['first_name'] . ' ' . $inv['last_name']) : '' ?></span>
            <p style="margin:.35rem 0"><strong>How they'll bring buyers:</strong> <?= nl2br(e((string) $r['pitch'])) ?></p>
            <?= $qa($r) ?>
            <div class="career-app-contact">
                <?php if ($wa = wa_to((string) $r['phone'], 'Hi ' . $r['first_name'] . ', this is ' . SITE_NAME . ' Careers about your application. ')): ?><a class="btn btn-sm btn-whatsapp" href="<?= e($wa) ?>" target="_blank" rel="noopener"><i class="fa-brands fa-whatsapp"></i> +<?= e($r['phone']) ?></a><?php endif; ?>
                <a class="btn btn-sm btn-outline" href="mailto:<?= e($r['email']) ?>"><i class="fa-solid fa-envelope"></i> <?= e($r['email']) ?></a>
                <?php if ($r['cv_path']): ?><a class="btn btn-sm btn-outline" href="<?= url('admin/careers.php', ['cv' => $r['id']]) ?>" target="_blank"><i class="fa-solid fa-file-lines"></i> CV</a><?php endif; ?>
            </div>
        </div>
        <form method="post" class="career-review-do"><?= csrf_field() ?><input type="hidden" name="app" value="<?= (int) $r['id'] ?>"><input type="hidden" name="from" value="review">
            <span class="help">Your rating (quick gut feel)</span>
            <?= $starPicker(isset($r['review_rating']) ? (int) $r['review_rating'] : null, 'rv' . (int) $r['id']) ?>
            <button class="btn btn-brand" name="do" value="approve"><i class="fa-solid fa-check"></i> Approve</button>
            <details><summary class="help" style="cursor:pointer">Decline…</summary>
                <textarea class="textarea" name="reject_note" rows="2" placeholder="Optional reason, added to the email"></textarea>
                <button class="btn btn-outline btn-sm" name="do" value="reject" data-confirm="Decline <?= e($r['first_name']) ?>'s application?">Decline and email them</button>
            </details>
        </form>
    </div>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<?php if ($queue): ?>
<div class="admin-card mt-2" id="queue">
    <h2 style="margin-top:0">Leads waiting (<?= count($queue) ?>)</h2>
    <p class="text-muted">Registrations turn successful by themselves once the person pays the registration deposit. Enquiries and leads you added need your yes or no.</p>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>Lead</th><th>What</th><th>Brought by</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($queue as $l): ?>
            <tr>
                <td><strong><?= e($l['name']) ?></strong><br><span class="help"><?= e(trim(($l['phone'] ? '+' . $l['phone'] : '') . ' ' . ($l['email'] ?? ''))) ?></span></td>
                <td><?= e((string) ($l['detail'] ?: ucfirst($l['kind']))) ?><br><span class="help"><?= e(format_datetime((string) $l['created_at'], 'j M H:i')) ?></span></td>
                <td><a href="#app<?= (int) $l['app_id'] ?>"><?= e($l['app_first'] . ' ' . $l['app_last']) ?></a></td>
                <td style="white-space:nowrap">
                    <form method="post" class="inline-form"><?= csrf_field() ?><input type="hidden" name="do" value="lead"><input type="hidden" name="from" value="queue"><input type="hidden" name="lead" value="<?= (int) $l['id'] ?>">
                        <button class="btn btn-brand btn-sm" name="to" value="successful"><i class="fa-solid fa-check"></i> Successful</button>
                        <button class="btn btn-outline btn-sm" name="to" value="rejected">Not counted</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
</div>
<?php endif; ?>

<div class="admin-card mt-2">
    <form method="get" class="toolbar" style="gap:.6rem;flex-wrap:wrap;margin-bottom:.8rem">
        <h2 style="margin:0;flex:1 1 auto">Applicants</h2>
        <select class="select" name="intake" style="width:auto" onchange="this.form.submit()"><option value="">All intakes</option>
            <?php foreach ($intakes as $i): ?><option value="<?= (int) $i['id'] ?>"<?= $intakeFilter === (int) $i['id'] ? ' selected' : '' ?>><?= e($i['title']) ?></option><?php endforeach; ?></select>
        <?php if ($allVacancies): ?><select class="select" name="vacancy" style="width:auto" onchange="this.form.submit()"><option value="">Every role</option>
            <?php foreach ($allVacancies as $vac): ?><option value="<?= (int) $vac['id'] ?>"<?= $vacancyFilter === (int) $vac['id'] ? ' selected' : '' ?>><?= e($vac['title']) ?></option><?php endforeach; ?></select><?php endif; ?>
        <select class="select" name="status" style="width:auto" onchange="this.form.submit()"><option value="">Every status</option>
            <?php foreach (CAREER_STATUSES as $k => [$label]): ?><option value="<?= $k ?>"<?= $statusFilter === $k ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select>
    </form>
    <?php if (!$apps): ?><p class="text-muted mb-0">No applicants yet<?= $open ? ' — share the Careers page: ' . e(absolute_url('careers.php')) : '' ?>.</p><?php endif; ?>
    <?php foreach ($apps as $a): $needed = (int) ($a['leads_needed'] ?: 3); $leads = $leadsBy[(int) $a['id']] ?? []; ?>
    <details class="career-app" id="app<?= (int) $a['id'] ?>"<?= $a['status'] === 'earned' ? ' open' : '' ?>>
        <summary>
            <span class="career-app-name"><strong><?= e($a['first_name'] . ' ' . $a['last_name']) ?></strong>
                <span class="help"><?= e($roleOf($a)) ?> · <?= e(trim((SADC_COUNTRIES[$a['country']] ?? $a['country']) . ($a['city'] ? ' · ' . $a['city'] : ''))) ?> · applied <?= e(format_datetime($a['created_at'], 'j M')) ?></span></span>
            <span class="career-dots small" title="<?= (int) $a['wins'] ?> of <?= $needed ?> successful"><?php for ($d = 1; $d <= $needed; $d++): ?><span class="<?= $d <= (int) $a['wins'] ? 'on' : '' ?>"></span><?php endfor; ?></span>
            <span class="help" title="Momentum Academy lessons passed"><i class="fa-solid fa-graduation-cap"></i> <?= career_academy_passed($a) ?>/<?= count(career_academy_modules()) ?></span>
            <span class="help"><?= (int) $a['wins'] ?>/<?= $needed ?><?= (int) $a['waiting'] ? ' · ' . (int) $a['waiting'] . ' waiting' : '' ?><?= !empty($proofsBy[(int) $a['id']]) ? ' · <i class="fa-solid fa-image"></i> ' . count($proofsBy[(int) $a['id']]) : '' ?></span>
            <?php if (!empty($a['review_rating']) || !empty($a['interview_rating'])): ?><span class="career-rated" title="Review rating<?= !empty($a['interview_rating']) ? ' · interview rating' : '' ?>"><?= e(career_stars((int) ($a['interview_rating'] ?: $a['review_rating']))) ?></span><?php endif; ?>
            <span class="status-tag <?= CAREER_STATUSES[$a['status']][1] ?>"><?= e(CAREER_STATUSES[$a['status']][0]) ?></span>
        </summary>
        <div class="career-app-body">
            <div class="career-app-contact">
                <?php if ($wa = wa_to((string) $a['phone'], 'Hi ' . $a['first_name'] . ', this is ' . SITE_NAME . ' Careers. ')): ?><a class="btn btn-sm btn-whatsapp" href="<?= e($wa) ?>" target="_blank" rel="noopener"><i class="fa-brands fa-whatsapp"></i> +<?= e($a['phone']) ?></a><?php endif; ?>
                <a class="btn btn-sm btn-outline" href="mailto:<?= e($a['email']) ?>"><i class="fa-solid fa-envelope"></i> <?= e($a['email']) ?></a>
                <?php if ($a['cv_path']): ?><a class="btn btn-sm btn-outline" href="<?= url('admin/careers.php', ['cv' => $a['id']]) ?>" target="_blank"><i class="fa-solid fa-file-lines"></i> CV</a><?php endif; ?>
                <a class="btn btn-sm btn-outline" href="<?= e(career_progress_url($a)) ?>" target="_blank" rel="noopener"><i class="fa-solid fa-chart-simple"></i> Their page</a>
                <span class="help">Link code <strong><?= e($a['ref_code']) ?></strong></span>
            </div>
            <p style="margin:.6rem 0"><strong>How they'll bring buyers:</strong> <?= nl2br(e((string) $a['pitch'])) ?></p>
            <?= $qa($a) ?>
            <?php if (!empty($a['review_rating'])): ?><p class="help" style="margin:0 0 .5rem">Review rating: <span class="career-rated"><?= e(career_stars((int) $a['review_rating'])) ?></span></p><?php endif; ?>
            <p class="help" style="margin:0 0 .6rem">
                <?= $a['channels'] ? 'Channels: ' . e(implode(', ', array_map(static fn($c) => CAREER_CHANNELS[$c] ?? $c, explode(',', (string) $a['channels'])))) . ' · ' : '' ?>
                <?= $a['languages'] ? 'Languages: ' . e($a['languages']) . ' · ' : '' ?><?= e((string) $a['intake_title']) ?>
            </p>

            <div class="career-bank-admin">
                <i class="fa-solid fa-building-columns"></i>
                <?php if (career_bank_ready($a)): ?>
                    <span><strong><?= e((string) $a['bank_name']) ?></strong> · <?= e((string) $a['bank_holder']) ?> · acc <strong><?= e((string) $a['bank_account']) ?></strong>
                        <?= $a['bank_branch'] ? ' · branch ' . e((string) $a['bank_branch']) : '' ?><?= $a['bank_swift'] ? ' · SWIFT ' . e((string) $a['bank_swift']) : '' ?><?= $a['bank_type'] ? ' · ' . e((string) $a['bank_type']) : '' ?>
                        <span class="help">updated <?= e(format_datetime((string) $a['bank_updated_at'], 'j M Y')) ?></span>
                        <?php if (mb_strtolower(trim((string) $a['bank_holder'])) !== mb_strtolower(trim($a['first_name'] . ' ' . $a['last_name']))): ?><span class="status-tag yellow">Holder name differs — check</span><?php endif; ?></span>
                <?php else: ?>
                    <span class="help"><?= $a['has_bank'] ? 'Has a bank account' . ($a['bank_name'] ? ' (' . e((string) $a['bank_name']) . ')' : '') . ' — details not filled in on their dashboard yet.' : 'No bank account details.' ?></span>
                <?php endif; ?>
            </div>
            <?php if ($a['status'] === 'hired'): $sales = career_sales($a); ?>
            <div class="career-box" style="margin:.6rem 0">
                <form method="post" class="toolbar" style="gap:.5rem;flex-wrap:wrap"><?= csrf_field() ?><input type="hidden" name="do" value="commission"><input type="hidden" name="app" value="<?= (int) $a['id'] ?>">
                    <strong><i class="fa-solid fa-sack-dollar"></i> Commission rate</strong>
                    <input class="input" name="commission_rate" type="number" step="0.5" min="0" max="100" value="<?= e(rtrim(rtrim((string) $a['commission_rate'], '0'), '.')) ?>" style="width:6rem"> %
                    <button class="btn btn-outline btn-sm" type="submit">Save</button>
                </form>
                <?php career_commission_sync($a); $coms = career_commissions((int) $a['id']); ?>
                <?php if ($coms): ?>
                    <?php foreach ($coms as $c): ?>
                    <div class="career-com">
                        <span><?= e($c['vehicle']) ?> → <?= e((string) $c['buyer']) ?> · sold <?= e(format_rand((float) $c['sale_price'])) ?> at <?= e(rtrim(rtrim((string) $c['rate'], '0'), '.')) ?>%</span>
                        <?php if ($c['status'] === 'estimate'): ?>
                        <form method="post" class="career-com-do"><?= csrf_field() ?><input type="hidden" name="app" value="<?= (int) $a['id'] ?>"><input type="hidden" name="commission_id" value="<?= (int) $c['id'] ?>">
                            R <input class="input" name="amount" value="<?= e(number_format((float) $c['amount'], 2, '.', '')) ?>" style="width:8rem">
                            <input class="input" name="note" placeholder="Note (optional)" style="width:10rem">
                            <button class="btn btn-brand btn-sm" name="do" value="commission_confirm">Confirm</button>
                            <button class="btn btn-outline btn-sm" name="do" value="commission_cancel" data-confirm="Cancel this commission (e.g. the sale fell through)?">Cancel</button>
                        </form>
                        <?php else: ?><span class="career-pill <?= e($c['status']) ?>"><?= e(format_rand((float) $c['amount'])) ?> · <?= e($c['status'] === 'paid' ? 'paid ' . format_datetime((string) $c['paid_at'], 'j M Y') : 'confirmed') ?></span><?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                <?php else: ?><span class="help">No sales from their buyers yet.</span><?php endif; ?>
            </div>
            <?php endif; ?>
            <?php if (career_docs_open($a) && has_tables('career_documents')): $ds = career_docs_status($a); $all = career_documents((int) $a['id']); ?>
            <div class="career-box" style="margin:.6rem 0">
                <strong><i class="fa-solid fa-folder-open"></i> Hiring documents <?= $ds['done'] ?>/<?= $ds['total'] ?><?= $ds['missing'] ? ' <span class="help" style="font-weight:400">— missing: ' . e(implode(', ', $ds['missing'])) . '</span>' : ' ✓' ?></strong>
                <?php if (!empty($a['tax_number'])): ?><span class="help">Tax number: <strong><?= e((string) $a['tax_number']) ?></strong></span><?php endif; ?>
                <?php foreach ($all as $d): ?>
                    <div class="career-com">
                        <span><a href="<?= url('admin/careers.php', ['doc' => $d['id']]) ?>" target="_blank"><i class="fa-solid fa-file"></i> <?= e($d['kind'] === 'contract' ? 'Contract (sent by us)' : (CAREER_DOC_KINDS[$d['kind']][0] ?? $d['kind'])) ?></a>
                            <span class="help"><?= e(format_datetime((string) $d['created_at'], 'j M H:i')) ?></span></span>
                        <?php if ($d['status'] === 'pending'): ?>
                        <form method="post" class="career-com-do"><?= csrf_field() ?><input type="hidden" name="do" value="doc_decide"><input type="hidden" name="app" value="<?= (int) $a['id'] ?>"><input type="hidden" name="doc_id" value="<?= (int) $d['id'] ?>">
                            <button class="btn btn-brand btn-sm" name="to" value="accepted">Accept</button>
                            <input class="input" name="doc_note" placeholder="Why not? (if rejecting)" style="width:12rem">
                            <button class="btn btn-outline btn-sm" name="to" value="rejected">Reject</button>
                        </form>
                        <?php else: ?><span class="career-pill <?= $d['status'] === 'accepted' ? 'successful' : 'rejected' ?>"><?= e(ucfirst($d['status'])) ?></span><?php endif; ?>
                    </div>
                <?php endforeach; ?>
                <form method="post" enctype="multipart/form-data" class="career-com-do" style="margin-top:.3rem"><?= csrf_field() ?><input type="hidden" name="do" value="contract"><input type="hidden" name="app" value="<?= (int) $a['id'] ?>">
                    <span class="help">Or upload your own contract (PDF):</span><input class="input" type="file" name="contract" accept="application/pdf" required style="width:auto"><button class="btn btn-outline btn-sm" type="submit">Send contract</button>
                </form>
                <form method="post" class="career-com-do" style="margin-top:.3rem"><?= csrf_field() ?><input type="hidden" name="do" value="contract_make"><input type="hidden" name="app" value="<?= (int) $a['id'] ?>">
                    <button class="btn btn-brand btn-sm" type="submit" data-confirm="Make and send a fresh contract to <?= e($a['first_name']) ?>?"><i class="fa-solid fa-file-signature"></i> Make &amp; send their contract</button>
                    <span class="help">Filled in with their name, contact details, code and start date.</span>
                </form>
            </div>
            <?php endif; ?>
            <?php if (in_array($a['status'], CAREER_WORKING, true)): $act = career_activity($a); ?>
            <p class="help" style="margin:.6rem 0 0"><i class="fa-solid fa-chart-line"></i> <strong>This month (for the basic):</strong>
                <?= $act['active_days'] ?> active day<?= $act['active_days'] === 1 ? '' : 's' ?> · <?= $act['proofs'] ?> screenshot<?= $act['proofs'] === 1 ? '' : 's' ?> · <?= $act['leads'] ?> lead<?= $act['leads'] === 1 ? '' : 's' ?> (<?= $act['successful'] ?> successful)
                <?= $act['last'] !== '' ? ' · last active ' . e(format_datetime($act['last'], 'j M')) : ' · <strong style="color:#b42318">no activity yet</strong>' ?>
                <?php if ($act['on_track'] !== null): ?> · <strong style="color:<?= $act['on_track'] ? 'var(--brand)' : '#b42318' ?>"><?= $act['on_track'] ? 'On track' : 'Below target' ?></strong><?php endif; ?></p>
            <?php endif; ?>
            <?php $pfs = $proofsBy[(int) $a['id']] ?? []; ?>
            <h4 style="margin:.8rem 0 .4rem">Proof of work <span class="help" style="font-weight:400"><?= count($pfs) ?> screenshot<?= count($pfs) === 1 ? '' : 's' ?><?= $pfs ? ' · last ' . e(format_datetime((string) $pfs[0]['created_at'], 'j M H:i')) : '' ?></span></h4>
            <?php if ($pfs): ?>
            <div class="career-proofs" style="margin-bottom:.6rem">
                <?php foreach (array_slice($pfs, 0, 18) as $pf): ?>
                    <a href="<?= url('admin/careers.php', ['proof' => $pf['id']]) ?>" target="_blank" title="<?= e((CAREER_PLATFORMS[$pf['platform']][0] ?? '') . ($pf['note'] ? ' — ' . $pf['note'] : '') . ' · ' . format_datetime((string) $pf['created_at'], 'j M')) ?>">
                        <img src="<?= url('admin/careers.php', ['proof' => $pf['id'], 'thumb' => 1]) ?>" alt="Screenshot" loading="lazy"><i class="<?= CAREER_PLATFORMS[$pf['platform']][1] ?? '' ?>"></i></a>
                <?php endforeach; ?>
            </div>
            <?php else: ?><p class="text-muted" style="margin:0 0 .5rem">No screenshots yet.</p><?php endif; ?>

            <h4 style="margin:.8rem 0 .4rem">Leads</h4>
            <?php if (!$leads): ?><p class="text-muted" style="margin:0 0 .5rem">None yet.</p><?php else: ?>
            <ul class="career-leads">
                <?php foreach ($leads as $l): ?>
                <li>
                    <span class="career-lead-name"><?= e($l['name']) ?></span>
                    <span class="text-muted"><?= e((string) ($l['detail'] ?: ucfirst($l['kind']))) ?> · <?= e(trim(($l['phone'] ? '+' . $l['phone'] : '') . ' ' . ($l['email'] ?? ''))) ?> · <?= e(format_datetime((string) $l['created_at'], 'j M')) ?></span>
                    <form method="post" class="inline-form" style="white-space:nowrap"><?= csrf_field() ?><input type="hidden" name="do" value="lead"><input type="hidden" name="app" value="<?= (int) $a['id'] ?>"><input type="hidden" name="lead" value="<?= (int) $l['id'] ?>">
                        <span class="career-pill <?= e($l['status']) ?>"><?= e(['pending' => 'Waiting', 'successful' => 'Successful', 'rejected' => 'Not counted'][$l['status']]) ?></span>
                        <?php if ($l['status'] !== 'successful'): ?><button class="btn btn-brand btn-sm" name="to" value="successful" title="Successful"><i class="fa-solid fa-check"></i></button><?php endif; ?>
                        <?php if ($l['status'] !== 'rejected'): ?><button class="btn btn-outline btn-sm" name="to" value="rejected" title="Not counted"><i class="fa-solid fa-xmark"></i></button><?php endif; ?>
                    </form>
                </li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>
            <details class="career-sub"><summary><i class="fa-solid fa-plus"></i> Add a lead they brought (phoned in, walked in…)</summary>
                <form method="post" class="form-grid" style="margin-top:.5rem"><?= csrf_field() ?><input type="hidden" name="do" value="add_lead"><input type="hidden" name="app" value="<?= (int) $a['id'] ?>">
                    <div class="field"><label>Name</label><input class="input" name="lead_name" required></div>
                    <div class="field"><label>Phone</label><input class="input" name="lead_phone" type="tel"></div>
                    <div class="field"><label>Email</label><input class="input" name="lead_email" type="email"></div>
                    <div class="field"><label>What happened</label><input class="input" name="lead_note" placeholder="e.g. Came to viewing, bought the Hilux"></div>
                    <div class="field field-full"><button class="btn btn-outline btn-sm" type="submit">Add lead</button></div>
                </form>
            </details>

            <div class="career-app-actions">
                <?php if (in_array($a['status'], ['pending', 'rejected'], true)): ?>
                <form method="post" class="career-box"><?= csrf_field() ?><input type="hidden" name="app" value="<?= (int) $a['id'] ?>">
                    <strong><i class="fa-solid fa-user-check"></i> Review</strong>
                    <?= $starPicker(isset($a['review_rating']) ? (int) $a['review_rating'] : null, 'rb' . (int) $a['id']) ?>
                    <button class="btn btn-brand btn-sm" name="do" value="approve"><i class="fa-solid fa-check"></i> Approve and send their link</button>
                    <?php if ($a['status'] === 'pending'): ?><textarea class="textarea" name="reject_note" rows="2" placeholder="Optional reason, added to the email"></textarea>
                    <button class="btn btn-outline btn-sm" name="do" value="reject">Decline</button><?php endif; ?>
                </form>
                <?php endif; ?>
                <?php if (in_array($a['status'], ['active', 'earned', 'interview'], true)): ?>
                <form method="post" class="career-box"><?= csrf_field() ?><input type="hidden" name="do" value="interview"><input type="hidden" name="app" value="<?= (int) $a['id'] ?>">
                    <strong><i class="fa-solid fa-calendar-check"></i> <?= $a['status'] === 'interview' ? 'Interview: ' . e(format_datetime((string) $a['interview_at'], 'D j M H:i')) : 'Book the interview' ?></strong>
                    <?php if ($a['status'] === 'active' && (int) $a['wins'] < $needed): ?><span class="help">They have <?= (int) $a['wins'] ?> of <?= $needed ?> — you can still invite them early.</span><?php endif; ?>
                    <div class="form-grid">
                        <div class="field"><label>Date and time</label><input class="input" type="datetime-local" name="interview_at" value="<?= e($a['interview_at'] ? date('Y-m-d\TH:i', strtotime((string) $a['interview_at'])) : '') ?>" required></div>
                        <div class="field"><label>Where</label><input class="input" name="interview_where" value="<?= e((string) $a['interview_where']) ?>" placeholder="Centurion head office, or Online (WhatsApp video)"></div>
                    </div>
                    <button class="btn btn-brand btn-sm" type="submit"><i class="fa-solid fa-paper-plane"></i> <?= $a['status'] === 'interview' ? 'Change and email them' : 'Book and email them' ?></button>
                </form>
                <?php endif; ?>
                <?php if (in_array($a['status'], ['interview', 'hired', 'closed'], true) && has_column('career_applications', 'interview_rating')): ?>
                <form method="post" class="career-box"><?= csrf_field() ?><input type="hidden" name="do" value="interview_rate"><input type="hidden" name="app" value="<?= (int) $a['id'] ?>">
                    <strong><i class="fa-solid fa-star"></i> How did the interview go?</strong>
                    <?= $starPicker(isset($a['interview_rating']) ? (int) $a['interview_rating'] : null, 'iv' . (int) $a['id']) ?>
                    <textarea class="textarea" name="interview_notes" rows="2" placeholder="A line or two — attitude, how they talk to people, their results"><?= e((string) ($a['interview_notes'] ?? '')) ?></textarea>
                    <button class="btn btn-outline btn-sm" type="submit">Save rating</button>
                </form>
                <?php endif; ?>
                <form method="post" class="career-box"><?= csrf_field() ?><input type="hidden" name="app" value="<?= (int) $a['id'] ?>">
                    <strong><i class="fa-solid fa-flag-checkered"></i> Outcome</strong>
                    <textarea class="textarea" name="outcome_note" rows="2" placeholder="Optional message added to the email"></textarea>
                    <label class="check"><input type="checkbox" name="notify" value="1" checked> Email them</label>
                    <div class="toolbar" style="gap:.4rem;flex-wrap:wrap">
                        <?php if ($a['status'] !== 'hired'): ?><button class="btn btn-brand btn-sm" name="do" value="hired" data-confirm="Mark <?= e($a['first_name']) ?> as hired?<?php $ds = career_docs_status($a); echo $ds['missing'] ? ' Still missing: ' . e(implode(', ', $ds['missing'])) . '.' : ''; echo career_bank_ready($a) ? '' : ' No bank details yet.'; ?>"><i class="fa-solid fa-handshake"></i> Hired</button><?php endif; ?>
                        <?php if ($a['status'] !== 'closed'): ?><button class="btn btn-outline btn-sm" name="do" value="closed" data-confirm="Close <?= e($a['first_name']) ?>'s application?">Not this time</button><?php endif; ?>
                        <?php if (in_array($a['status'], ['closed', 'hired', 'earned'], true)): ?><button class="btn btn-outline btn-sm" name="do" value="reopen" formnovalidate>Back to advertising</button><?php endif; ?>
                        <button class="btn btn-outline btn-sm" name="do" value="resend" formnovalidate><i class="fa-solid fa-envelope"></i> Re-send their link</button>
                        <?php if ($a['status'] !== 'hired'): ?><button class="btn btn-outline btn-sm" name="do" value="delete_all" formnovalidate data-confirm="Delete ALL of <?= e($a['first_name']) ?>'s information for good (POPIA request)? This cannot be undone." style="color:#a33"><i class="fa-solid fa-trash"></i> Delete all data</button><?php endif; ?>
                    </div>
                </form>
                <form method="post" class="career-box"><?= csrf_field() ?><input type="hidden" name="do" value="notes"><input type="hidden" name="app" value="<?= (int) $a['id'] ?>">
                    <strong><i class="fa-solid fa-note-sticky"></i> Office notes</strong>
                    <textarea class="textarea" name="notes" rows="3"><?= e((string) $a['notes']) ?></textarea>
                    <button class="btn btn-outline btn-sm" type="submit">Save notes</button>
                </form>
            </div>
        </div>
    </details>
    <?php endforeach; ?>
</div>

<?php $payRun = career_pay_run(); if ($payRun): ?>
<div class="admin-card mt-2" id="payrun" style="border-left:4px solid var(--brand)">
    <h2 style="margin-top:0"><i class="fa-solid fa-sack-dollar"></i> Commission to pay</h2>
    <p class="text-muted">Confirmed commission not paid yet. Pay it from the office bank, then mark it paid here — the employee is emailed and their statement updates.</p>
    <?php foreach ($payRun as $pr): ?>
    <form method="post" class="career-payrun"><?= csrf_field() ?><input type="hidden" name="do" value="pay_run"><input type="hidden" name="app" value="<?= (int) $pr['id'] ?>"><input type="hidden" name="ids" value="<?= e((string) $pr['ids']) ?>">
        <div><strong><?= e($pr['first_name'] . ' ' . $pr['last_name']) ?></strong> · <?= (int) $pr['sales'] ?> sale<?= (int) $pr['sales'] === 1 ? '' : 's' ?> · <strong><?= e(format_rand((float) $pr['total'])) ?></strong>
            <div class="help"><?= $pr['bank_account'] ? e($pr['bank_name'] . ' · ' . $pr['bank_holder'] . ' · ' . $pr['bank_account'] . ($pr['bank_branch'] ? ' · branch ' . $pr['bank_branch'] : '') . ($pr['bank_swift'] ? ' · SWIFT ' . $pr['bank_swift'] : '')) : '<span style="color:#a33">No bank details yet</span>' ?></div></div>
        <input class="input" type="date" name="paid_at" value="<?= date('Y-m-d') ?>" aria-label="Paid on">
        <input class="input" name="paid_ref" placeholder="Payment reference" aria-label="Reference">
        <button class="btn btn-brand btn-sm" type="submit" data-confirm="Mark <?= e(format_rand((float) $pr['total'])) ?> as paid to <?= e($pr['first_name']) ?>?">Mark paid</button>
    </form>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<?php $oldApps = career_old_applications(); if ($oldApps): ?>
<div class="admin-card mt-2" style="border-left:4px solid #a33">
    <form method="post" class="toolbar" style="gap:.6rem;flex-wrap:wrap"><?= csrf_field() ?><input type="hidden" name="do" value="cleanup">
        <span><i class="fa-solid fa-shield-halved"></i> <strong><?= count($oldApps) ?> declined or closed application<?= count($oldApps) === 1 ? '' : 's' ?></strong> older than <?= CAREER_KEEP_MONTHS ?> months. POPIA: we promised to delete these.</span>
        <button class="btn btn-outline btn-sm" type="submit" data-confirm="Delete these <?= count($oldApps) ?> applications and their files for good?" style="margin-left:auto">Delete them now</button>
    </form>
</div>
<?php endif; ?>

<?php if (has_tables('career_vacancies')): ?>
<div class="admin-card mt-2" id="vacancies">
    <h2 style="margin-top:0">Vacancies</h2>
    <p class="text-muted">Roles on the Careers page. Whatever the role, every candidate starts at entry level: approval, their own link and <?= (int) ($open['leads_needed'] ?? 3) ?> successful leads earn the interview for it.</p>
    <?php foreach ($allVacancies as $vac): $count = (int) $pdo->query('SELECT COUNT(*) FROM career_applications WHERE vacancy_id = ' . (int) $vac['id'])->fetchColumn(); ?>
    <details class="career-sub" style="margin-bottom:.5rem">
        <summary><strong><?= e($vac['title']) ?></strong> · <?= e($vac['location']) ?> · <?php $pl = career_vacancy_places($vac); ?><?= $pl['taken'] ?>/<?= $pl['places'] ?> places taken<?= $count > $pl['taken'] ? ' (' . $count . ' applied in total)' : '' ?>
            <?= $pl['left'] === 0 ? '<span class="status-tag yellow">Full</span>' : '' ?>
            <?= (int) $vac['is_open'] && (!$vac['closes_on'] || $vac['closes_on'] >= date('Y-m-d')) ? '<span class="status-tag green">On the Careers page</span>' : '<span class="status-tag">Hidden</span>' ?></summary>
        <?php $form = $vac; include __DIR__ . '/../includes/career-vacancy-form.php'; ?>
        <form method="post" style="margin-top:.4rem"><?= csrf_field() ?><input type="hidden" name="do" value="vacancy_delete"><input type="hidden" name="vacancy_id" value="<?= (int) $vac['id'] ?>">
            <button class="btn btn-outline btn-sm" type="submit" data-confirm="Delete this vacancy for good?"><i class="fa-solid fa-trash"></i> Delete</button></form>
    </details>
    <?php endforeach; ?>
    <details class="career-sub"<?= $allVacancies ? '' : ' open' ?>>
        <summary><i class="fa-solid fa-plus"></i> New vacancy</summary>
        <?php $form = ['id' => 0, 'title' => '', 'department' => '', 'location' => 'Randfontein', 'job_type' => 'Permanent', 'pay' => '', 'summary' => '', 'duties' => '', 'requirements' => '', 'closes_on' => '', 'is_open' => 1, 'sort_order' => 0];
        include __DIR__ . '/../includes/career-vacancy-form.php'; ?>
    </details>
</div>
<?php endif; ?>

<div class="admin-card mt-2" id="intakes">
    <h2 style="margin-top:0">Intakes</h2>
    <form method="post" class="toolbar" style="gap:.5rem;flex-wrap:wrap;margin-bottom:.8rem"><?= csrf_field() ?><input type="hidden" name="do" value="pay_save">
        <label for="careerPay" style="font-weight:600">Entry-level pay shown to candidates</label>
        <input class="input" id="careerPay" name="career_pay" value="<?= e(career_pay()) ?>" style="flex:1 1 18rem;width:auto">
        <label class="check"><input type="checkbox" name="auto_approve" value="1"<?= career_auto_approve() ? ' checked' : '' ?>> Approve applications automatically (no review)</label>
        <span class="help" style="flex-basis:100%">Basic is paid only to active associates. Optional monthly targets they see on their dashboard (0 = you decide case by case):</span>
        <label class="help">Active days <input class="input" type="number" min="0" max="31" name="basic_days" value="<?= (int) setting('career_basic_days', '0') ?>" style="width:5rem"></label>
        <label class="help">Leads <input class="input" type="number" min="0" max="100" name="basic_leads" value="<?= (int) setting('career_basic_leads', '0') ?>" style="width:5rem"></label>
        <button class="btn btn-outline btn-sm" type="submit">Save</button>
    </form>
    <form method="post" class="toolbar" style="gap:.5rem;flex-wrap:wrap;margin-bottom:.8rem"><?= csrf_field() ?><input type="hidden" name="do" value="contract_settings">
        <span style="font-weight:600;flex-basis:100%"><i class="fa-solid fa-file-signature"></i> Employment contract (made automatically on approval)</span>
        <label class="help">Signs for Momentum / Sales Head <input class="input" name="contract_hod" value="<?= e(setting('career_contract_hod', '')) ?>" placeholder="Name and surname" style="width:14rem"></label>
        <label class="help">Basic a month <input class="input" name="contract_basic" value="<?= e(setting('career_contract_basic', 'R4 800')) ?>" style="width:7rem"></label>
        <label class="help">Hours a week (up to) <input class="input" type="number" min="1" max="45" name="contract_hours" value="<?= (int) setting('career_contract_hours', '35') ?>" style="width:5rem"></label>
        <button class="btn btn-outline btn-sm" type="submit">Save</button>
        <span class="help" style="flex-basis:100%">Keep the basic at or above the national minimum wage (R30.23 an hour from 1 March 2026) for the hours set.</span>
    </form>
    <?php foreach ($intakes as $i): $live = $open && (int) $open['id'] === (int) $i['id']; ?>
    <details class="career-sub" style="margin-bottom:.5rem">
        <summary><strong><?= e($i['title']) ?></strong> · <?= e(format_datetime($i['opens_on'], 'j M')) ?> – <?= e(format_datetime($i['closes_on'], 'j M Y')) ?> · <?= (int) $i['applicants'] ?> applied
            <?= $live ? '<span class="status-tag green">Taking applications</span>' : (!(int) $i['is_open'] ? '<span class="status-tag">Switched off</span>' : '') ?></summary>
        <?php $form = $i; include __DIR__ . '/../includes/career-intake-form.php'; ?>
    </details>
    <?php endforeach; ?>
    <details class="career-sub"<?= $intakes ? '' : ' open' ?>>
        <summary><i class="fa-solid fa-plus"></i> New intake</summary>
        <?php $form = ['id' => 0, 'title' => date('F Y') . ' intake', 'role' => 'Advertising Associate (entry level)', 'location' => 'Work from anywhere in South Africa · Centurion head office',
            'summary' => '', 'opens_on' => date('Y-m-d'), 'closes_on' => date('Y-m-d', strtotime('+30 days')), 'places' => 20, 'leads_needed' => 3, 'is_open' => 1];
        include __DIR__ . '/../includes/career-intake-form.php'; ?>
    </details>
</div>
<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
