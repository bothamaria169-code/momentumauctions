<?php
/**
 * The careers candidate's (and, once hired, the employee's) own dashboard: their private link
 * (?t=TOKEN) is how they sign in. Tabs: Overview, Vehicles to post, Leads, Proof of work,
 * My details (CV and bank account), and Sales & commission once hired. See includes/careers.php.
 */
require_once __DIR__ . '/config.php';

if (!careers_ready()) {
    http_response_code(404);
    require __DIR__ . '/404.php';
    exit;
}
career_auto_confirm();
$app = career_by_token(input('t'));
if (!$app) {
    flash('error', 'That dashboard link is not valid. Enter your email below and we will send your link again.');
    redirect(url('careers.php') . '#lost');
}

// Their private files: screenshots and CV, only with their own link.
if (input('file') !== '') {
    if (input('file') === 'cv') {
        career_send_file((string) $app['cv_path']);
    }
    if (input('file') === 'doc') {
        foreach (career_documents((int) $app['id']) as $doc) {
            if ((int) $doc['id'] === (int) input('id')) {
                career_send_file((string) $doc['file_path']);
            }
        }
    }
    foreach (career_proofs((int) $app['id']) as $proof) {
        if ((int) $proof['id'] === (int) input('file')) {
            career_send_file((string) (input('thumb') !== '' && $proof['thumb_path'] ? $proof['thumb_path'] : $proof['file_path']));
        }
    }
    http_response_code(404);
    exit;
}

$working = in_array($app['status'], CAREER_WORKING, true);
if (is_post()) {
    require_csrf();
    $do = input('do');
    if ($do === 'lead_send' && $working) {
        $problem = career_lead_send($app, $_POST);
        if ($problem !== '') {
            $_SESSION['career_lead_old'] = array_intersect_key($_POST, array_flip(['lead_name', 'lead_phone', 'lead_vehicle', 'lead_want', 'lead_note']));
        } else {
            unset($_SESSION['career_lead_old']);
        }
        flash($problem === '' ? 'success' : (str_starts_with($problem, 'Thank you') ? 'info' : 'error'),
            $problem === '' ? 'Lead sent — it is on your list and our team will contact the client. Great work!' : $problem);
        redirect(career_progress_url($app, 'leads') . '#send');
    }
    if ($do === 'proof' && $working) {
        $n = !empty($_FILES['proof']) ? career_proof_save($app, $_FILES['proof'], input('platform'), (int) input('vehicle_id') ?: null, input('note')) : 0;
        flash($n ? 'success' : 'error', $n ? $n . ' screenshot' . ($n === 1 ? '' : 's') . ' uploaded — nice work! Keep going.' : 'Please choose screenshots (JPG, PNG or WebP, up to 12 MB each).');
        redirect(career_progress_url($app, 'proof'));
    }
    if ($do === 'doc' && career_docs_open($app)) {
        $problem = !empty($_FILES['doc']) ? career_doc_store($app, $_FILES['doc'], input('kind')) : 'Choose the file first.';
        flash($problem === '' ? 'success' : 'error', $problem === '' ? 'Uploaded — we check it within two working days.' : $problem);
        redirect(career_progress_url($app, 'documents'));
    }
    if ($do === 'tax' && career_docs_open($app)) {
        $tax = preg_replace('/\s+/', '', input('tax_number')) ?? '';
        $ok = $tax === '' || preg_match('/^[0-9A-Za-z\/-]{5,30}$/', $tax);
        if ($ok) {
            db()->prepare('UPDATE career_applications SET tax_number = ? WHERE id = ?')->execute([$tax !== '' ? $tax : null, $app['id']]);
        }
        flash($ok ? 'success' : 'error', $ok ? 'Tax number saved.' : 'That tax number does not look right — use only numbers (and letters for other countries).');
        redirect(career_progress_url($app, 'documents'));
    }
    if ($do === 'delete_me') {
        if (mb_strtoupper(trim(input('confirm'))) !== 'DELETE' || $app['status'] === 'hired') {
            flash('error', $app['status'] === 'hired' ? 'As an employee your records are kept by law — please speak to the office.' : 'Type DELETE to confirm.');
            redirect(career_progress_url($app, 'details') . '#privacy');
        }
        career_delete_all($app);
        flash('success', 'Your application and everything you uploaded have been deleted. Thank you for your interest in ' . SITE_NAME . '.');
        redirect(url('careers.php'));
    }
    if ($do === 'cv') {
        $cv = !empty($_FILES['cv']) ? career_store_cv($_FILES['cv']) : ['error' => 'Choose your CV first.'];
        if (isset($cv['path'])) {
            if ($app['cv_path']) {
                @unlink(APP_ROOT . '/' . $app['cv_path']);
            }
            db()->prepare('UPDATE career_applications SET cv_path = ? WHERE id = ?')->execute([$cv['path'], $app['id']]);
        }
        flash(isset($cv['path']) ? 'success' : 'error', $cv['error'] ?? 'CV uploaded.');
        redirect(career_progress_url($app, 'details'));
    }
    if ($do === 'quiz') {
        $key = input('module');
        $r = career_academy_submit($app, $key, (array) ($_POST['a'] ?? []));
        $_SESSION['academy_result'] = ['module' => $key, 'answers' => (array) ($_POST['a'] ?? [])] + $r;
        flash($r['passed'] ? 'success' : 'info', $r['passed']
            ? $r['score'] . '/' . $r['total'] . ' — lesson passed! +30 points.'
            : $r['score'] . '/' . $r['total'] . ' — nearly there. Read the answers below and try again.');
        redirect(career_progress_url($app, 'academy') . '&m=' . rawurlencode($key) . '#quiz');
    }
    if ($do === 'bank') {
        $problem = in_array($app['status'], CAREER_WORKING, true) ? career_bank_save($app, $_POST) : 'Bank details open once you are approved.';
        flash($problem === '' ? 'success' : 'error', $problem === '' ? 'Bank details saved. Thank you.' : $problem);
        redirect(career_progress_url($app, 'details') . '#bank');
    }
    redirect(career_progress_url($app));
}

$p = career_progress($app);
$intake = $app['intake_id'] ? career_intake((int) $app['intake_id']) : null;
$vacancy = career_vacancy((int) ($app['vacancy_id'] ?? 0));
$proofs = career_proofs((int) $app['id']);
$hired = $app['status'] === 'hired';
if ($hired) {
    career_commission_sync($app);
}
$sales = $hired ? career_commissions((int) $app['id']) : [];
$docsOpen = career_docs_open($app);
$docs = $docsOpen ? career_docs_status($app) : null;
$link = career_link($app);
$bankOk = career_bank_ready($app);
$tabs = ['overview' => ['Overview', 'fa-house'], 'academy' => ['Academy', 'fa-graduation-cap'], 'vehicles' => ['Vehicles to post', 'fa-car-side'], 'leads' => ['Leads', 'fa-user-plus'],
    'proof' => ['Proof of work', 'fa-images'], 'details' => ['My details', 'fa-id-card']];
if ($docsOpen) {
    $tabs['documents'] = ['Hiring documents', 'fa-folder-open'];
}
if ($hired) {
    $tabs['sales'] = ['Sales & commission', 'fa-sack-dollar'];
}
$tab = array_key_exists(input('tab'), $tabs) ? input('tab') : 'overview';
$picks = $working && in_array($tab, ['vehicles', 'proof'], true) ? career_vehicles($app) : [];
$friends = career_friends($app);
$score = career_score($app, $p, $proofs, $friends);
$modules = career_academy_modules();
$academy = career_academy_progress($app);
$pct = min(100, (int) round($p['successful'] / max(1, $p['needed']) * 100));
$daysLeft = $intake ? max(0, (int) ceil((strtotime($intake['closes_on'] . ' 23:59:59') - time()) / 86400)) : 0;
$share = 'Looking for a car, bakkie, truck or plant? ' . SITE_NAME . ' has vehicles on auction every week — bid online from anywhere in SADC. Have a look: ' . $link;
$statusLine = match ($app['status']) {
    'pending'   => ['fa-hourglass-half', 'Your application is being reviewed — usually within two working days. We ask for your bank details once you are approved.'],
    'earned'    => ['fa-trophy', 'You have earned your interview. We will contact you on WhatsApp to set the date.'],
    'interview' => ['fa-calendar-check', 'Interview booked: ' . format_datetime((string) $app['interview_at'], 'l j F, H:i') . ($app['interview_where'] ? ' · ' . $app['interview_where'] : '')],
    'hired'     => ['fa-handshake', 'Team member · commission ' . rtrim(rtrim(number_format((float) $app['commission_rate'], 2), '0'), '.') . '% of the selling price on the sales you bring.'],
    'closed'    => ['fa-flag-checkered', 'This application is closed. Thank you for every lead you brought.'],
    'rejected'  => ['fa-circle-xmark', 'This application was not approved. You are welcome to apply again in a future intake.'],
    default     => ['fa-bullhorn', max(0, $p['needed'] - $p['successful']) . ' more successful lead' . ($p['needed'] - $p['successful'] === 1 ? '' : 's') . ' to earn your interview.'],
};
$commission = array_sum(array_column($sales, 'amount'));
$tabUrl = static fn(string $t): string => career_progress_url($app, $t);

$page_title = ($hired ? 'My dashboard' : 'Candidate dashboard') . ' — Careers';
$page_description = SITE_NAME . ' Careers dashboard.';
$page_robots = 'noindex, nofollow';
$active_nav = '';
require __DIR__ . '/includes/header.php';
?>
<section class="career-hero career-hero-me">
    <div class="container">
        <div class="career-me">
            <?php if ($hired): ?>
                <div class="career-ring" style="--pct: 100"><div><strong><?= count($sales) ?></strong><span>sale<?= count($sales) === 1 ? '' : 's' ?></span></div></div>
            <?php else: ?>
                <div class="career-ring" style="--pct: <?= $pct ?>"><div><strong><?= $p['successful'] ?></strong><span>of <?= $p['needed'] ?></span></div></div>
            <?php endif; ?>
            <div>
                <p class="career-kicker"><?= e($hired ? SITE_NAME . ' team' : ($intake['title'] ?? 'Careers')) ?> · <?= e(CAREER_STATUSES[$app['status']][0]) ?></p>
                <h1>Hi <?= e($app['first_name']) ?>, results count here.</h1>
                <?php if ($vacancy && !$hired): ?><p class="career-towards"><i class="fa-solid fa-bullseye"></i> Working towards: <strong><?= e($vacancy['title']) ?></strong> — every role starts at entry level.</p><?php endif; ?>
                <p class="career-status"><i class="fa-solid <?= $statusLine[0] ?>"></i> <?= e($statusLine[1]) ?></p>
                <?php if (!$hired && $working): ?>
                <div class="career-dots" aria-hidden="true">
                    <?php for ($i = 1; $i <= $p['needed']; $i++): ?><span class="<?= $i <= $p['successful'] ? 'on' : '' ?>"><?= $i <= $p['successful'] ? '<i class="fa-solid fa-check"></i>' : $i ?></span><?php endfor; ?>
                    <span class="goal"><i class="fa-solid fa-briefcase"></i></span>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</section>

<nav class="cand-tabs" aria-label="Dashboard">
    <div class="container">
        <?php foreach ($tabs as $key => [$label, $icon]): ?>
            <a href="<?= e($tabUrl($key)) ?>"<?= $tab === $key ? ' class="active" aria-current="page"' : '' ?>><i class="fa-solid <?= $icon ?>"></i> <?= e($label) ?>
                <?php if (($key === 'details' && !$bankOk) || ($key === 'documents' && $docs && $docs['done'] < $docs['total'])): ?><b>!</b><?php endif; ?></a>
        <?php endforeach; ?>
    </div>
</nav>

<section class="section cand-body">
    <div class="container narrow stack">

<?php if ($tab === 'overview'): ?>
        <?php if ($working): ?><div class="career-cheer"><i class="fa-solid fa-fire-flame-curved"></i> <?= e(career_encouragement($app, $p, count($proofs))) ?></div><?php endif; ?>
        <div class="cand-stats">
            <?php if ($hired): ?>
                <div><strong><?= count($sales) ?></strong><span>Sales from your buyers</span></div>
                <div><strong><?= e(format_rand($commission)) ?></strong><span>Commission (all sales)</span></div>
            <?php else: ?>
                <div><strong><?= $p['successful'] ?>/<?= $p['needed'] ?></strong><span>Successful leads</span></div>
                <div><strong><?= $p['pending'] ?></strong><span>Leads waiting</span></div>
            <?php endif; ?>
            <div><strong><?= count($proofs) ?></strong><span>Screenshots</span></div>
            <div><strong><?= $hired ? count($p['leads']) : $daysLeft ?></strong><span><?= $hired ? 'People brought' : 'Days left in intake' ?></span></div>
        </div>

        <?php if ($working): $act = career_activity($app); ?>
        <div class="form-card">
            <h2 class="mb-0"><i class="fa-solid fa-chart-line"></i> This month — your activity</h2>
            <div class="cand-stats cand-stats-3" style="margin-top:.6rem">
                <div><strong><?= $act['active_days'] ?><?= $act['min_days'] ? '/' . $act['min_days'] : '' ?></strong><span>Active days</span></div>
                <div><strong><?= $act['proofs'] ?></strong><span>Screenshots</span></div>
                <div><strong><?= $act['leads'] ?><?= $act['min_leads'] ? '/' . $act['min_leads'] : '' ?></strong><span>Leads</span></div>
            </div>
            <?php if ($act['on_track'] !== null): ?><p class="mb-0"><strong style="color:<?= $act['on_track'] ? 'var(--brand)' : '#b42318' ?>"><?= $act['on_track'] ? 'On track for the basic this month. Keep going!' : 'Not on track for the basic yet this month.' ?></strong></p><?php endif; ?>
            <p class="help mb-0"><?= e(career_basic_rule()) ?> An active day is a day you upload proof of work or a lead comes in.
                <a href="<?= e($tabUrl('proof')) ?>">Upload proof</a> · <a href="<?= e($tabUrl('leads')) ?>#send">Send a lead</a></p>
        </div>
        <?php endif; ?>
        <div class="form-card cand-level">
            <div class="cand-level-top">
                <div><span class="cand-level-name"><?= e($score['level']) ?></span><strong><?= $score['points'] ?> points</strong></div>
                <?php if ($score['streak'] > 0): ?><span class="cand-streak"><i class="fa-solid fa-fire"></i> <?= $score['streak'] ?>-day streak</span><?php endif; ?>
            </div>
            <?php if ($score['next']): $prev = 0; foreach (array_keys(CAREER_LEVELS) as $min) { if ($min <= $score['points']) { $prev = $min; } } ?>
                <div class="cand-bar"><span style="width: <?= min(100, (int) round(($score['points'] - $prev) / max(1, $score['next'][0] - $prev) * 100)) ?>%"></span></div>
                <p class="help mb-0"><?= $score['next'][0] - $score['points'] ?> points to <strong><?= e($score['next'][1]) ?></strong> · successful lead +100 · lead +20 · screenshot +10 · Academy lesson +30 · friend approved +25</p>
            <?php else: ?><p class="help mb-0">Top level. Legend status. 🔥</p><?php endif; ?>
            <div class="cand-badges">
                <?php foreach ($score['badges'] as [$label, $icon, $got, $how]): ?>
                    <div class="cand-badge<?= $got ? ' got' : '' ?>" title="<?= e($how) ?>"><i class="fa-solid <?= $icon ?>"></i><span><?= e($label) ?></span><small><?= $got ? 'Unlocked' : e($how) ?></small></div>
                <?php endforeach; ?>
            </div>
        </div>

        <div class="form-card">
            <h2 class="mb-0">Your next steps</h2>
            <?php
            $steps = [
                ['Application approved', !in_array($app['status'], ['pending', 'rejected'], true), 'We review every application.', ''],
                ['Bank account details', $bankOk, 'An account in your own name — needed before anyone is paid.', 'details'],
                ['Finish the Momentum Academy (' . $score['passed'] . '/' . $score['modules'] . ')', $score['passed'] >= $score['modules'], 'Short lessons on how we work — know it before you talk to buyers.', 'academy'],
                ['Post your first vehicle and upload a screenshot', count($proofs) > 0, 'Copy a caption from Vehicles to post.', 'vehicles'],
                ['Your first lead', count($p['leads']) > 0, 'Someone registers or enquires through your link.', 'leads'],
                [$p['needed'] . ' successful leads — interview earned', $p['successful'] >= $p['needed'] || in_array($app['status'], ['earned', 'interview', 'hired'], true), 'Then we invite you to an interview.', 'leads'],
                ...($docsOpen ? [['Hiring documents (' . $docs['done'] . '/' . $docs['total'] . ')', $docs['done'] >= $docs['total'], 'ID copy, proof of address, bank letter, tax number and your signed contract.', 'documents']] : []),
                ['Hired: ' . ($vacancy ? $vacancy['title'] : career_pay()), $hired, $vacancy ? 'The role you are working towards.' : 'A permanent position in our team.', ''],
            ]; ?>
            <ol class="cand-steps">
                <?php foreach ($steps as [$label, $done, $hint, $go]): ?>
                    <li class="<?= $done ? 'done' : '' ?>"><span><?= $done ? '<i class="fa-solid fa-check"></i>' : '' ?></span>
                        <div><strong><?= e($label) ?></strong><small><?= e($hint) ?><?php if (!$done && $go !== '' && ($working || in_array($go, ['details', 'academy', 'documents'], true))): ?> <a href="<?= e($tabUrl($go)) ?>">Go →</a><?php endif; ?></small></div></li>
                <?php endforeach; ?>
            </ol>
        </div>

        <?php if ($working): ?>
        <div class="form-card">
            <h2 class="mb-0">Your link</h2>
            <p class="help">Anyone who opens it and registers or enquires in the next 30 days is your lead.</p>
            <div class="field"><label for="myLink">Share this</label><input class="input" id="myLink" value="<?= e($link) ?>" readonly onclick="this.select()"></div>
            <div class="share-row mt-1">
                <a class="share-btn share-whatsapp" target="_blank" rel="noopener" href="https://wa.me/?text=<?= rawurlencode($share) ?>"><i class="fa-brands fa-whatsapp"></i> WhatsApp</a>
                <a class="share-btn share-facebook" target="_blank" rel="noopener" href="https://www.facebook.com/sharer/sharer.php?u=<?= rawurlencode($link) ?>"><i class="fa-brands fa-facebook-f"></i> Facebook</a>
                <button class="share-btn" type="button" data-copy="<?= e($link) ?>"><i class="fa-solid fa-link"></i> Copy link</button>
            </div>
        </div>
        <?php elseif ($app['status'] === 'pending'): ?>
        <div class="form-card"><h2 class="mb-0">While we review your application</h2>
            <p>Your own link, 3 vehicles to post with ready captions, and your scoreboard open here as soon as you are approved — we email you too.
               Meanwhile, start the Momentum Academy lessons. We ask for your bank details once you are approved.</p></div>
        <?php endif; ?>
        <div class="form-card cand-squad">
            <h2 class="mb-0"><i class="fa-solid fa-people-group"></i> Bring a friend <span class="help" style="font-weight:400">(optional)</span></h2>
            <p class="help">Know someone hungry to work? Send them your invite. When a friend you invited is approved, you get +25 points and the Squad builder badge.</p>
            <div class="share-row">
                <a class="share-btn share-whatsapp" target="_blank" rel="noopener" href="https://wa.me/?text=<?= rawurlencode(SITE_NAME . ' is hiring — entry level, Grade 10 and up, results first. Apply here: ' . career_friend_link($app)) ?>"><i class="fa-brands fa-whatsapp"></i> Invite on WhatsApp</a>
                <button class="share-btn" type="button" data-copy="<?= e(career_friend_link($app)) ?>"><i class="fa-solid fa-link"></i> Copy invite link</button>
            </div>
            <?php if ($friends): ?>
                <ul class="career-leads" style="margin-top:.7rem">
                    <?php foreach ($friends as $f): ?><li><span class="career-lead-name"><?= e($f['first_name']) ?></span><span class="text-muted">applied <?= e(format_datetime((string) $f['created_at'], 'j M')) ?></span>
                        <span class="career-pill <?= in_array($f['status'], CAREER_WORKING, true) ? 'successful' : '' ?>"><?= e(in_array($f['status'], CAREER_WORKING, true) ? 'Approved' : ($f['status'] === 'pending' ? 'In review' : 'Applied')) ?></span></li><?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
        <p class="help text-center">Bookmark this page — this private link is how you sign in. Lost it? Ask for it again on the <a href="<?= url('careers.php') ?>#lost">Careers page</a>.</p>

<?php elseif (!$working && in_array($tab, ['vehicles', 'leads', 'proof'], true)): ?>
        <div class="form-card text-center"><i class="fa-solid fa-lock" style="font-size:2rem;color:var(--muted)"></i>
            <h2><?= $app['status'] === 'pending' ? 'Opens when you are approved' : 'Not available' ?></h2>
            <p class="mb-0"><?= $app['status'] === 'pending' ? 'We review every application, usually within two working days. We email you the moment you are approved.' : e($statusLine[1]) ?></p></div>

<?php elseif ($tab === 'vehicles'): ?>
        <div class="form-card" id="vehicles">
            <h2 class="mb-0">Your 3 vehicles to post today</h2>
            <p class="help">Each link below has your code in it, so anyone who opens it counts for you. Copy a caption, save the photo, post it. Three new vehicles every day — come back tomorrow for the next ones.</p>
            <?php if (!$picks): ?><p class="text-muted mb-0">The next auction is being loaded — check back tomorrow, or share <a href="<?= url('auctions.php') ?>?ref=<?= e($app['ref_code']) ?>">all auctions</a> with your link meanwhile.</p><?php endif; ?>
            <div class="career-cars">
                <?php foreach ($picks as $n => $v): $caps = career_captions($app, $v); $vlink = career_vehicle_link($app, $v); ?>
                <article class="career-car">
                    <a href="<?= e($vlink) ?>" target="_blank" rel="noopener" class="career-car-photo"><img src="<?= e(media($v['cover'])) ?>" alt="<?= e(vehicle_title($v)) ?>" loading="lazy"><span><?= $n + 1 ?></span></a>
                    <div class="career-car-body">
                        <h3><?= e(vehicle_title($v)) ?></h3>
                        <p class="help"><?= e(CATEGORIES[$v['category']] ?? '') ?> · <?= !empty($v['auction_ends_at']) && $v['status'] === 'active' ? 'closes ' . e(format_datetime((string) $v['auction_ends_at'], 'D j M, H:i')) : 'coming soon' ?></p>
                        <div class="career-car-tools">
                            <a class="btn btn-outline btn-sm" href="<?= e(media($v['cover'])) ?>" target="_blank" rel="noopener" download><i class="fa-solid fa-image"></i> Photo</a>
                            <button class="btn btn-outline btn-sm" type="button" data-copy="<?= e($vlink) ?>"><i class="fa-solid fa-link"></i> Copy link</button>
                            <a class="btn btn-whatsapp btn-sm" href="https://wa.me/?text=<?= rawurlencode($caps['whatsapp'][1]) ?>" target="_blank" rel="noopener"><i class="fa-brands fa-whatsapp"></i> Share</a>
                        </div>
                        <?php foreach ($caps as $key => [$label, $text]): ?>
                        <details class="career-caption"<?= $key === 'whatsapp' ? ' open' : '' ?>>
                            <summary><i class="<?= CAREER_PLATFORMS[$key][1] ?>"></i> <?= e($label) ?> caption</summary>
                            <textarea class="textarea" rows="<?= $key === 'facebook' ? 9 : 5 ?>" readonly><?= e($text) ?></textarea>
                            <button class="btn btn-brand btn-sm" type="button" data-copy="<?= e($text) ?>"><i class="fa-solid fa-copy"></i> Copy caption</button>
                        </details>
                        <?php endforeach; ?>
                    </div>
                </article>
                <?php endforeach; ?>
            </div>
        </div>
        <?php $resPrices = sold_prices_visible() || setting('results_prices', '0') === '1'; $resText = weekly_results_text($resPrices, $link); ?>
        <div class="form-card cand-results">
            <img src="<?= url('results-card.php', ['v' => date('Ymd')]) ?>" alt="This week's results at <?= e(SITE_NAME) ?>" loading="lazy">
            <div>
                <h2 class="mb-0">This week's results — post it!</h2>
                <p class="help">Real results convince people. Post this picture with the text on your status and in your groups — the text already has your link in it.</p>
                <textarea class="textarea" rows="6" readonly><?= e($resText) ?></textarea>
                <div class="career-car-tools">
                    <a class="btn btn-outline btn-sm" href="<?= url('results-card.php', ['download' => 1]) ?>"><i class="fa-solid fa-image"></i> Save picture</a>
                    <button class="btn btn-brand btn-sm" type="button" data-copy="<?= e($resText) ?>"><i class="fa-solid fa-copy"></i> Copy text</button>
                    <a class="btn btn-whatsapp btn-sm" href="https://wa.me/?text=<?= rawurlencode($resText) ?>" target="_blank" rel="noopener"><i class="fa-brands fa-whatsapp"></i> Share</a>
                </div>
            </div>
        </div>

        <div class="form-card">
            <h2 class="mb-0">How to advertise so it works</h2>
            <ol class="career-tips">
                <li><strong>Post every day, not once.</strong> One vehicle on your WhatsApp status each morning. Buyers often need to see a vehicle 3 or 4 times before they act.</li>
                <li><strong>Pick the right crowd.</strong> Bakkies and trucks: farmers, builders, transporters, taxi owners. Cars: young workers, families, first-time buyers.</li>
                <li><strong>Say it your way.</strong> Change the caption into your own words and your own language — Setswana, Shona, Portuguese, isiZulu… People trust a real person.</li>
                <li><strong>Use buy-and-sell groups.</strong> Join local Facebook and WhatsApp groups in your town and post where the rules allow. Never spam the same group many times a day.</li>
                <li><strong>Reply fast and kindly.</strong> When someone asks, answer within the hour. Help them open your link and register — that is what makes a lead successful.</li>
                <li><strong>Be honest.</strong> Never promise a price, a condition or a delivery date. Send them to the vehicle page and to our team for anything you are unsure of.</li>
                <li><strong>Screenshot your posts</strong> and upload them under <a href="<?= e($tabUrl('proof')) ?>">Proof of work</a>.</li>
            </ol>
        </div>

<?php elseif ($tab === 'leads'):
    $lo = $_SESSION['career_lead_old'] ?? [];
    $lots = $working ? fetch_vehicles("v.status IN ('active','coming_soon')", [], 'v.make, v.model', 300) : []; ?>
        <?php if ($working): ?>
        <div class="form-card" id="send">
            <h2 class="mb-0"><i class="fa-solid fa-paper-plane"></i> Send us a lead</h2>
            <p class="help">Spoke to someone who wants a vehicle? Send us their details — it counts as your lead and our team contacts them. Only send people who agreed to be contacted.</p>
            <form method="post" class="form-grid"><?= csrf_field() ?><input type="hidden" name="do" value="lead_send">
                <div class="field"><label for="ldName">Client's name and surname</label><input class="input" id="ldName" name="lead_name" required value="<?= e((string) ($lo['lead_name'] ?? '')) ?>" placeholder="e.g. Sipho Dlamini"></div>
                <div class="field"><label for="ldPhone">Client's cellphone</label><input class="input" id="ldPhone" name="lead_phone" type="tel" required value="<?= e((string) ($lo['lead_phone'] ?? '')) ?>" placeholder="e.g. 082 123 4567"></div>
                <div class="field"><label for="ldVeh">Vehicle they are interested in</label><select class="select" id="ldVeh" name="lead_vehicle">
                    <option value="">Not on the list / something else</option>
                    <?php foreach ($lots as $lv): ?><option value="<?= (int) $lv['id'] ?>"<?= (int) ($lo['lead_vehicle'] ?? 0) === (int) $lv['id'] ? ' selected' : '' ?>><?= e(vehicle_title($lv)) ?><?= !empty($lv['lot_number']) ? ' (Lot ' . e((string) $lv['lot_number']) . ')' : '' ?></option><?php endforeach; ?>
                </select></div>
                <div class="field"><label for="ldWant">Or what they are looking for</label><input class="input" id="ldWant" name="lead_want" value="<?= e((string) ($lo['lead_want'] ?? '')) ?>" placeholder="e.g. a Hilux double cab under R200 000"></div>
                <div class="field field-full"><label for="ldNote">Note <span class="help">(optional)</span></label><input class="input" id="ldNote" name="lead_note" maxlength="300" value="<?= e((string) ($lo['lead_note'] ?? '')) ?>" placeholder="e.g. wants finance, best time to call after 5pm"></div>
                <label class="check field-full"><input type="checkbox" name="lead_ok" value="1" required> <span>The client agreed that <?= e(SITE_NAME) ?> may contact them.</span></label>
                <div class="field-full"><button class="btn btn-brand" type="submit"><i class="fa-solid fa-paper-plane"></i> Send lead</button></div>
            </form>
        </div>

        <div class="form-card" id="redirect">
            <h2 class="mb-0"><i class="fa-solid fa-route"></i> How to send buyers to us</h2>
            <p class="help">Two easy ways — both count for you: send them <strong>your link</strong>, or let them contact our team directly and say <strong><?= e($app['first_name']) ?> (<?= e($app['ref_code']) ?>)</strong> sent them. Or send us their details above.</p>
            <ul class="spec-list">
                <li><span>Your link</span><span><a href="<?= e($link) ?>" target="_blank" rel="noopener"><?= e($link) ?></a></span></li>
                <li><span>Call our office</span><span><a href="tel:<?= e(COMPANY_PHONE_INTL) ?>"><?= e(COMPANY_PHONE_LINES) ?></a></span></li>
                <li><span>WhatsApp line</span><span><a href="<?= e(whatsapp_url('Hi ' . SITE_NAME . ', ' . $app['first_name'] . ' ' . $app['last_name'] . ' (' . $app['ref_code'] . ') sent me.')) ?>" target="_blank" rel="noopener">Open WhatsApp</a></span></li>
                <?php if (company_email() !== ''): ?><li><span>Email</span><span><a href="mailto:<?= e(company_email()) ?>"><?= e(company_email()) ?></a></span></li><?php endif; ?>
                <li><span>Your code</span><span><strong><?= e($app['ref_code']) ?></strong></span></li>
                <?php $cc = career_contact(); if ($cc['phone'] !== ''): ?><li><span>Your team contact</span><span><strong><?= e($cc['name']) ?></strong> ·
                    <a href="<?= e(wa_link_to($cc['phone'], 'Hi ' . $cc['name'] . ', this is ' . $app['first_name'] . ' ' . $app['last_name'] . ' (' . $app['ref_code'] . ') from the ' . SITE_NAME . ' careers team.')) ?>" target="_blank" rel="noopener"><i class="fa-brands fa-whatsapp"></i> WhatsApp <?= e($cc['phone']) ?></a>
                    <small class="help" style="display:block">For your questions, daily check-ins and leads you want to discuss.</small></span></li><?php endif; ?>
            </ul>
            <p class="help mb-0 mt-1"><strong>Ready-made message to send a client:</strong></p>
            <textarea class="textarea" rows="4" readonly onclick="this.select()"><?= e(career_client_message($app)) ?></textarea>
            <button class="share-btn mt-1" type="button" data-copy="<?= e(career_client_message($app)) ?>"><i class="fa-solid fa-copy"></i> Copy message</button>
            <p class="help mb-0 mt-1">Never take money from a client and never give out banking details — buyers pay only into the account on their official invoice.</p>
        </div>
        <?php endif; ?>
        <div class="form-card">
            <h2 class="mb-0">Your leads <span class="help" style="font-weight:400"><?= $p['successful'] ?> successful · <?= $p['pending'] ?> waiting</span></h2>
            <?php if (!$p['leads']): ?>
                <p class="text-muted mb-0">No leads yet — your first one is one good WhatsApp status away. <a href="<?= e($tabUrl('vehicles')) ?>">Pick a vehicle to post →</a></p>
            <?php else: ?>
                <ul class="career-leads">
                    <?php foreach ($p['leads'] as $l): ?>
                        <li>
                            <span class="career-lead-name"><?= e(explode(' ', trim((string) $l['name']))[0] ?: 'Someone') ?></span>
                            <span class="text-muted"><?= e((string) ($l['detail'] ?: ucfirst($l['kind']))) ?> · <?= e(format_datetime((string) $l['created_at'], 'j M')) ?></span>
                            <span class="career-pill <?= e($l['status']) ?>"><?= e(['pending' => 'Waiting', 'successful' => 'Successful', 'rejected' => 'Not counted'][$l['status']]) ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <p class="help mb-0">"Waiting" turns into "Successful" when they pay their registration deposit to bid, or when our team confirms a serious buyer.</p>
            <?php endif; ?>
        </div>

<?php elseif ($tab === 'proof'): ?>
        <div class="form-card" id="proof">
            <h2 class="mb-0">Proof of work</h2>
            <p class="help">Upload screenshots of your posts, statuses, group adverts and chats with buyers (hide other people's numbers if you like). We look at these with your results.</p>
            <form method="post" enctype="multipart/form-data" class="form-grid">
                <?= csrf_field() ?><input type="hidden" name="do" value="proof">
                <div class="field"><label for="pfPlatform">Where did you post?</label>
                    <select class="select" id="pfPlatform" name="platform"><?php foreach (CAREER_PLATFORMS as $k => [$label]): ?><option value="<?= $k ?>"><?= e($label) ?></option><?php endforeach; ?></select></div>
                <div class="field"><label for="pfVehicle">Which vehicle?</label>
                    <select class="select" id="pfVehicle" name="vehicle_id"><option value="">Several / other</option><?php foreach ($picks as $v): ?><option value="<?= (int) $v['id'] ?>"><?= e(vehicle_title($v)) ?></option><?php endforeach; ?></select></div>
                <div class="field field-full"><label for="pfFiles">Screenshots <span class="help">(up to 6 at a time)</span></label><input class="input" id="pfFiles" name="proof[]" type="file" accept="image/jpeg,image/png,image/webp" multiple required></div>
                <div class="field field-full"><label for="pfNote">Note <span class="help">(optional)</span></label><input class="input" id="pfNote" name="note" maxlength="250" placeholder="e.g. Posted in 'Gaborone Cars for Sale' — 12 000 members"></div>
                <div class="field field-full"><button class="btn btn-brand" type="submit"><i class="fa-solid fa-upload"></i> Upload proof</button></div>
            </form>
            <?php if ($proofs): ?>
                <p class="help" style="margin:.8rem 0 .4rem"><?= count($proofs) ?> screenshot<?= count($proofs) === 1 ? '' : 's' ?> uploaded</p>
                <div class="career-proofs">
                    <?php foreach (array_slice($proofs, 0, 30) as $pf): ?>
                        <a href="<?= e(career_progress_url($app)) ?>&amp;file=<?= (int) $pf['id'] ?>" target="_blank" title="<?= e(CAREER_PLATFORMS[$pf['platform']][0] ?? '') ?> · <?= e(format_datetime((string) $pf['created_at'], 'j M')) ?>">
                            <img src="<?= e(career_progress_url($app)) ?>&amp;file=<?= (int) $pf['id'] ?>&amp;thumb=1" alt="Screenshot" loading="lazy"><i class="<?= CAREER_PLATFORMS[$pf['platform']][1] ?? '' ?>"></i></a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

<?php elseif ($tab === 'details'): ?>
        <?php if (!in_array($app['status'], CAREER_WORKING, true)): ?>
        <div class="form-card" id="bank"><h2 class="mb-0">Bank account</h2>
            <p class="help mb-0">We ask for your bank details only <strong>after you are approved</strong> — they open here then. We never ask for them on WhatsApp, and we never ask you to pay anything.</p></div>
        <?php else: ?>
        <div class="form-card" id="bank">
            <h2 class="mb-0">Bank account <?= $bankOk ? '<span class="career-pill successful">Saved</span>' : '<span class="career-pill">Needed</span>' ?></h2>
            <p class="help">An account <strong>in your own name</strong> at a bank in <?= e(SADC_COUNTRIES[$app['country']] ?? 'your country') ?>. Your basic pay and commission are paid here. Only our finance team can see these details.</p>
            <?php if ($bankOk): ?>
                <p class="cand-bank-now"><i class="fa-solid fa-building-columns"></i> <strong><?= e((string) $app['bank_name']) ?></strong> · <?= e((string) $app['bank_holder']) ?> · <?= e(career_mask((string) $app['bank_account'])) ?>
                    <span class="help">saved <?= e(format_datetime((string) $app['bank_updated_at'], 'j M Y')) ?></span></p>
                <details><summary class="career-sub-summary">Change bank details</summary>
            <?php endif; ?>
            <form method="post" class="form-grid" autocomplete="off"><?= csrf_field() ?><input type="hidden" name="do" value="bank">
                <div class="field"><label for="bHolder">Account holder (your name)</label><input class="input" id="bHolder" name="bank_holder" required value="<?= e((string) ($app['bank_holder'] ?: $app['first_name'] . ' ' . $app['last_name'])) ?>"></div>
                <div class="field"><label for="bName">Bank</label><input class="input" id="bName" name="bank_name" required list="sadcBanks" value="<?= e((string) $app['bank_name']) ?>" placeholder="e.g. Capitec, FNB, Stanbic, CBZ, BancABC">
                    <datalist id="sadcBanks"><?php foreach (['Absa', 'Capitec', 'FNB', 'Nedbank', 'Standard Bank', 'TymeBank', 'African Bank', 'Discovery Bank', 'Stanbic Bank', 'FNB Botswana', 'FNB Namibia', 'Bank Windhoek', 'CBZ Bank', 'Ecobank', 'BancABC', 'Zanaco', 'NMB Bank', 'CRDB Bank', 'Millennium bim', 'BCI', 'National Bank of Malawi', 'Standard Lesotho Bank', 'Nedbank Eswatini', 'MCB'] as $b): ?><option value="<?= e($b) ?>"><?php endforeach; ?></datalist></div>
                <div class="field"><label for="bAcc">Account number</label><input class="input" id="bAcc" name="bank_account" required inputmode="numeric" value=""></div>
                <div class="field"><label for="bType">Account type</label><select class="select" id="bType" name="bank_type">
                    <?php foreach (['savings' => 'Savings', 'cheque' => 'Cheque / current', 'transmission' => 'Transmission', 'business' => 'Business'] as $k => $l): ?><option value="<?= $k ?>"<?= ($app['bank_type'] ?? '') === $k ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></div>
                <div class="field"><label for="bBranch">Branch code<?= $app['country'] === 'ZA' ? '' : ' <span class="help">(if your bank uses one)</span>' ?></label><input class="input" id="bBranch" name="bank_branch" inputmode="numeric" value="<?= e((string) $app['bank_branch']) ?>"<?= $app['country'] === 'ZA' ? ' required placeholder="e.g. 470010"' : '' ?>></div>
                <div class="field"><label for="bSwift">SWIFT / BIC <span class="help">(outside South Africa)</span></label><input class="input" id="bSwift" name="bank_swift" value="<?= e((string) $app['bank_swift']) ?>" placeholder="e.g. SBICBWGX"></div>
                <div class="field field-full"><button class="btn btn-brand" type="submit"><i class="fa-solid fa-lock"></i> Save bank details</button>
                    <span class="help">We will never ask you to pay anything into an account. If anyone does, it is not us.</span></div>
            </form>
            <?php if ($bankOk): ?></details><?php endif; ?>
        </div>
        <?php endif; ?>

        <div class="form-card" id="cv">
            <h2 class="mb-0">Your CV</h2>
            <?php if ($app['cv_path']): ?><p><i class="fa-solid fa-circle-check" style="color:var(--brand)"></i> We have your CV. <a href="<?= e(career_progress_url($app)) ?>&amp;file=cv" target="_blank">View it</a> — or upload a newer one.</p>
            <?php else: ?><p class="help">Please upload your CV — a simple one is fine, even a clear photo. Grade 10 and up, matric not required.</p><?php endif; ?>
            <form method="post" enctype="multipart/form-data" class="career-cv-form"><?= csrf_field() ?><input type="hidden" name="do" value="cv">
                <input class="input" name="cv" type="file" accept=".pdf,.doc,.docx,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" required>
                <button class="btn btn-outline" type="submit"><i class="fa-solid fa-file-arrow-up"></i> <?= $app['cv_path'] ? 'Replace CV' : 'Upload CV' ?></button>
            </form>
            <p class="help mb-0">PDF, Word or a clear photo (JPG/PNG), up to 5 MB.</p>
        </div>

        <div class="form-card">
            <h2 class="mb-0">Your details</h2>
            <dl class="cand-dl">
                <dt>Name</dt><dd><?= e($app['first_name'] . ' ' . $app['last_name']) ?></dd>
                <dt>WhatsApp</dt><dd>+<?= e($app['phone']) ?></dd>
                <dt>Email</dt><dd><?= e($app['email']) ?></dd>
                <dt>Country</dt><dd><?= e(trim((SADC_COUNTRIES[$app['country']] ?? $app['country']) . ($app['city'] ? ' · ' . $app['city'] : ''))) ?></dd>
                <dt>Link code</dt><dd><?= e($app['ref_code']) ?></dd>
            </dl>
            <p class="help mb-0">Something wrong? WhatsApp us on <?= e(COMPANY_PHONE_LINES) ?> and we will fix it.</p>
        </div>

        <div class="form-card" id="privacy">
            <h2 class="mb-0"><i class="fa-solid fa-shield-halved"></i> Your privacy</h2>
            <div class="career-privacy" style="background:none;border:0;padding:0"><dl><?php foreach (career_privacy_points() as [$h, $t]): ?><dt><?= e($h) ?></dt><dd><?= e($t) ?></dd><?php endforeach; ?></dl></div>
            <?php if (!empty($app['consent_at'])): ?><p class="help">You agreed to this on <?= e(format_datetime((string) $app['consent_at'], 'j F Y')) ?>.</p><?php endif; ?>
            <?php if ($app['status'] !== 'hired'): ?>
            <details><summary class="career-sub-summary" style="color:#a33">Delete my application and all my information</summary>
                <form method="post" class="career-cv-form"><?= csrf_field() ?><input type="hidden" name="do" value="delete_me">
                    <input class="input" name="confirm" placeholder="Type DELETE to confirm" autocomplete="off" required>
                    <button class="btn btn-outline" type="submit" style="color:#a33;border-color:#a33">Delete everything</button>
                </form>
                <p class="help mb-0">This removes your application, CV, screenshots, bank details and leads for good. It cannot be undone.</p>
            </details>
            <?php endif; ?>
        </div>

<?php elseif ($tab === 'academy'):
    $m = array_key_exists(input('m'), $modules) ? input('m') : '';
    $result = $_SESSION['academy_result'] ?? null;
    unset($_SESSION['academy_result']);
    if ($result && ($result['module'] ?? '') !== $m) { $result = null; } ?>
    <?php if ($m === ''): ?>
        <div class="form-card">
            <h2 class="mb-0">Momentum Academy</h2>
            <p class="help"><?= count($modules) ?> short lessons: how <?= e(SITE_NAME) ?> works — what we sell, bidding, Pre-Auction and finance, after a sale, advertising the right way —
               plus how to sell on Facebook, Instagram and TikTok. About 2–3 minutes each, with 3 quick questions. Know this and buyers will trust you.</p>
            <div class="cand-bar" style="margin:.4rem 0 1rem"><span style="width: <?= (int) round($score['passed'] / max(1, $score['modules']) * 100) ?>%"></span></div>
            <div class="academy-list">
                <?php $n = 0; foreach ($modules as $key => [$title, $icon, $mins]): $n++; $done = $academy[$key] ?? null; ?>
                    <a class="academy-item<?= !empty($done['passed']) ? ' done' : '' ?>" href="<?= e($tabUrl('academy')) ?>&amp;m=<?= e($key) ?>">
                        <span class="academy-num"><?= !empty($done['passed']) ? '<i class="fa-solid fa-check"></i>' : $n ?></span>
                        <span><strong><?= e($title) ?></strong><small><i class="<?= str_contains($icon, 'fa-brands') ? $icon : 'fa-solid ' . $icon ?>"></i> <?= $mins ?> min<?= $done ? ' · best ' . (int) $done['score'] . '/' . (int) $done['total'] : '' ?></small></span>
                        <i class="fa-solid fa-chevron-right"></i>
                    </a>
                <?php endforeach; ?>
            </div>
            <?php if ($score['passed'] >= $score['modules']): ?><p class="career-cheer mt-1"><i class="fa-solid fa-graduation-cap"></i> Academy complete — you know Momentum better than most buyers. Go and show them.</p><?php endif; ?>
        </div>
    <?php else: [$title, $icon, $mins, $lesson, $quiz] = $modules[$m]; $keys = array_keys($modules); $next = $keys[array_search($m, $keys, true) + 1] ?? null; ?>
        <p><a href="<?= e($tabUrl('academy')) ?>"><i class="fa-solid fa-arrow-left"></i> All lessons</a></p>
        <article class="form-card academy-lesson">
            <p class="career-kicker dark"><i class="<?= str_contains($icon, 'fa-brands') ? $icon : 'fa-solid ' . $icon ?>"></i> Lesson · <?= $mins ?> min</p>
            <h2><?= e($title) ?></h2>
            <?= $lesson ?>
        </article>
        <form method="post" class="form-card academy-quiz" id="quiz"><?= csrf_field() ?><input type="hidden" name="do" value="quiz"><input type="hidden" name="module" value="<?= e($m) ?>">
            <h2 class="mb-0">Quick check</h2>
            <p class="help">3 questions — get 2 right to pass. You can try again as often as you like.</p>
            <?php foreach ($quiz as $i => [$q, $opts, $correct, $why]): $mine = $result['answers'][$i] ?? null; ?>
                <fieldset class="academy-q<?= $result ? (!empty($result['results'][$i]) ? ' right' : ' wrong') : '' ?>">
                    <legend><?= $i + 1 ?>. <?= e($q) ?></legend>
                    <?php foreach ($opts as $oi => $opt): ?>
                        <label class="check"><input type="radio" name="a[<?= $i ?>]" value="<?= $oi ?>" required<?= $mine !== null && (int) $mine === $oi ? ' checked' : '' ?>> <span><?= e($opt) ?></span></label>
                    <?php endforeach; ?>
                    <?php if ($result): ?><p class="academy-why"><?= !empty($result['results'][$i]) ? '<i class="fa-solid fa-circle-check"></i> Correct. ' : '<i class="fa-solid fa-circle-info"></i> ' ?><?= e($why) ?></p><?php endif; ?>
                </fieldset>
            <?php endforeach; ?>
            <div class="toolbar" style="gap:.5rem;flex-wrap:wrap">
                <button class="btn btn-brand" type="submit"><?= $result ? 'Try again' : 'Check my answers' ?></button>
                <?php if ($result && $result['passed'] && $next): ?><a class="btn btn-outline" href="<?= e($tabUrl('academy')) ?>&amp;m=<?= e($next) ?>">Next lesson <i class="fa-solid fa-arrow-right"></i></a><?php endif; ?>
            </div>
        </form>
    <?php endif; ?>

<?php elseif ($tab === 'documents'):
    $latest = career_documents_latest((int) $app['id']);
    $contract = array_values(array_filter(career_documents((int) $app['id']), static fn($d) => $d['kind'] === 'contract')); ?>
        <div class="form-card">
            <h2 class="mb-0">Hiring documents <span class="help" style="font-weight:400"><?= $docs['done'] ?>/<?= $docs['total'] ?> done</span></h2>
            <p class="help">We need these before you can start. Upload a PDF or a clear photo (up to 8 MB). Only our careers and payroll team can see them.</p>
            <div class="cand-bar"><span style="width: <?= (int) round($docs['done'] / max(1, $docs['total']) * 100) ?>%"></span></div>
            <?php if ($contract): ?>
                <p class="cand-bank-now"><i class="fa-solid fa-file-signature"></i> <strong>Your contract is ready.</strong>
                    <a href="<?= e(career_progress_url($app)) ?>&amp;file=doc&amp;id=<?= (int) $contract[0]['id'] ?>" target="_blank">Download it</a>, fill in your ID number and address, initial every page, sign it, and upload it below as "Signed contract".</p>
            <?php endif; ?>
            <div class="cand-docs">
                <?php foreach (career_docs_required($app) as $kind): [$label, $how] = CAREER_DOC_KINDS[$kind]; $d = $latest[$kind] ?? null; $st = $d['status'] ?? 'none'; ?>
                <div class="cand-doc <?= e($st) ?>">
                    <i class="fa-solid <?= ['accepted' => 'fa-check', 'pending' => 'fa-hourglass-half', 'rejected' => 'fa-rotate-right'][$st] ?? 'fa-upload' ?>"></i>
                    <div>
                        <strong><?= e($label) ?></strong> <span class="career-pill <?= $st === 'accepted' ? 'successful' : ($st === 'rejected' ? 'rejected' : '') ?>"><?= e(['accepted' => 'Accepted', 'pending' => 'Being checked', 'rejected' => 'Please redo', 'none' => 'Needed'][$st]) ?></span>
                        <div class="help"><?= e($how) ?><?= $st === 'rejected' && $d['note'] ? ' — ' . e($d['note']) : '' ?></div>
                        <?php if ($kind === 'contract_signed' && !$contract && $st !== 'accepted'): ?><div class="help">Your contract appears here when your application is approved — download it, fill in your ID number and address, initial every page, sign it and upload it as your formal agreement.</div>
                        <?php elseif ($st !== 'accepted'): ?>
                        <form method="post" enctype="multipart/form-data"><?= csrf_field() ?><input type="hidden" name="do" value="doc"><input type="hidden" name="kind" value="<?= e($kind) ?>">
                            <input class="input" type="file" name="doc" accept="application/pdf,image/jpeg,image/png" required>
                            <button class="btn btn-brand btn-sm" type="submit"><i class="fa-solid fa-upload"></i> <?= $d ? 'Upload again' : 'Upload' ?></button>
                        </form>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endforeach; ?>
                <div class="cand-doc <?= trim((string) $app['tax_number']) !== '' ? 'accepted' : 'none' ?>">
                    <i class="fa-solid <?= trim((string) $app['tax_number']) !== '' ? 'fa-check' : 'fa-hashtag' ?>"></i>
                    <div><strong>Tax number</strong> <span class="help">— your SARS income tax reference number<?= $app['country'] !== 'ZA' ? ' (or your country\'s tax number)' : '' ?>. No number yet? We help you register.</span>
                        <form method="post"><?= csrf_field() ?><input type="hidden" name="do" value="tax">
                            <input class="input" name="tax_number" value="<?= e((string) $app['tax_number']) ?>" inputmode="numeric" placeholder="e.g. 0123456789">
                            <button class="btn btn-outline btn-sm" type="submit">Save</button></form></div>
                </div>
            </div>
        </div>

<?php elseif ($tab === 'sales'):
    $byStatus = ['estimate' => 0.0, 'confirmed' => 0.0, 'paid' => 0.0];
    $months = [];
    foreach ($sales as $c) {
        $byStatus[$c['status']] = ($byStatus[$c['status']] ?? 0) + (float) $c['amount'];
        if ($c['status'] === 'paid') {
            $months[substr((string) $c['paid_at'], 0, 7)][] = $c;
        }
    }
    krsort($months); ?>
        <div class="cand-stats cand-stats-3">
            <div><strong><?= e(format_rand($byStatus['estimate'])) ?></strong><span>Estimated</span></div>
            <div><strong><?= e(format_rand($byStatus['confirmed'])) ?></strong><span>Confirmed — next pay</span></div>
            <div><strong><?= e(format_rand($byStatus['paid'])) ?></strong><span>Paid to you</span></div>
        </div>
        <div class="form-card">
            <h2 class="mb-0">Sales & commission</h2>
            <p class="help">Vehicles bought by people you brought, at your rate of <?= e(rtrim(rtrim(number_format((float) $app['commission_rate'], 2), '0'), '.')) ?>% of the selling price.
               <strong>Estimated</strong> → the office checks the sale → <strong>Confirmed</strong> → <strong>Paid</strong> into your bank account.</p>
            <?php if (!$sales): ?><p class="text-muted mb-0">No sales yet. Keep your buyers close — help them register and bid.</p><?php else: ?>
            <div class="table-wrap"><table class="table">
                <thead><tr><th>Vehicle</th><th>Buyer</th><th>Sold</th><th style="text-align:right">Price</th><th style="text-align:right">Commission</th><th>Status</th></tr></thead>
                <tbody>
                <?php foreach ($sales as $c): ?>
                    <tr><td><?= e($c['vehicle']) ?></td><td><?= e((string) $c['buyer']) ?></td><td><?= e($c['sold_at'] ? format_datetime((string) $c['sold_at'], 'j M Y') : '') ?></td>
                        <td style="text-align:right"><?= e(format_rand((float) $c['sale_price'])) ?></td><td style="text-align:right"><strong><?= e(format_rand((float) $c['amount'])) ?></strong></td>
                        <td><span class="career-pill <?= e($c['status']) ?>"><?= e(['estimate' => 'Estimated', 'confirmed' => 'Confirmed', 'paid' => 'Paid ' . format_datetime((string) $c['paid_at'], 'j M')][$c['status']] ?? $c['status']) ?></span></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <?php endif; ?>
        </div>
        <?php foreach ($months as $ym => $rows): ?>
        <div class="form-card cand-statement cand-print">
            <h3><span>Commission statement — <?= e(format_datetime($ym . '-01', 'F Y')) ?></span>
                <button class="btn btn-outline btn-sm no-print" type="button" onclick="var c=this.closest('.cand-print');c.classList.add('printing');window.print();setTimeout(function(){c.classList.remove('printing');},800)"><i class="fa-solid fa-print"></i> Print / save PDF</button></h3>
            <p class="help"><?= e(SITE_NAME) ?> · <?= e($app['first_name'] . ' ' . $app['last_name']) ?><?= $app['bank_account'] ? ' · account ending ' . e(substr((string) $app['bank_account'], -4)) : '' ?></p>
            <div class="table-wrap"><table class="table">
                <thead><tr><th>Vehicle</th><th>Paid</th><th>Reference</th><th style="text-align:right">Amount</th></tr></thead>
                <tbody><?php foreach ($rows as $c): ?><tr><td><?= e($c['vehicle']) ?></td><td><?= e(format_datetime((string) $c['paid_at'], 'j M Y')) ?></td><td><?= e((string) $c['paid_ref']) ?></td><td style="text-align:right"><?= e(format_rand((float) $c['amount'])) ?></td></tr><?php endforeach; ?></tbody>
                <tfoot><tr><th colspan="3">Total</th><th style="text-align:right"><?= e(format_rand(array_sum(array_map(static fn($c) => (float) $c['amount'], $rows)))) ?></th></tr></tfoot>
            </table></div>
        </div>
        <?php endforeach; ?>
<?php endif; ?>
    </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
