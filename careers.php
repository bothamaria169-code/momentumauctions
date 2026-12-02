<?php
/**
 * Careers: intakes for entry-level Advertising Associates, open to all SADC countries.
 * "It's not what your CV says, it's the results you bring": three successful leads through
 * your own link earn an interview for a permanent position. ?t=TOKEN shows an applicant's
 * own progress page. See includes/careers.php.
 */
require_once __DIR__ . '/config.php';

if (!careers_ready()) {
    http_response_code(404);
    require __DIR__ . '/404.php';
    exit;
}
career_auto_confirm();

career_friend_capture();   // ?friend=CODE: a candidate invited this visitor
$invitedBy = career_friend_from();
// Old progress links (careers.php?t=…) open the candidate dashboard.
if (input('t') !== '') {
    redirect(url('candidate.php', ['t' => input('t')]));
}
$intake = career_open_intake();

// "Lost my dashboard link": emailed again. Says nothing about whether the email applied.
if (is_post() && input('do') === 'lost') {
    require_csrf();
    if (!is_spam_submission()) {
        career_send_links(input('lost_email'));
    }
    flash('info', 'If that email has applied with us, its dashboard link is on its way. Check your inbox and spam folder.');
    redirect(url('careers.php') . '#lost');
}
if (is_post() && $intake) {
    require_csrf();
    if (is_spam_submission()) {
        redirect(url('careers.php'));
    }
    $_SESSION['career_old'] = array_intersect_key($_POST, array_flip(['first_name', 'last_name', 'email', 'phone', 'country', 'city', 'languages', 'pitch', 'channels', 'has_bank', 'bank_name', 'vacancy_id', 'q', 'consent']));
    $result = career_apply($_POST, $_FILES['cv'] ?? null, $intake);
    if (isset($result['error'])) {
        flash('error', $result['error']);
        redirect(url('careers.php') . '#apply');
    }
    unset($_SESSION['career_old']);
    $mine = $result['app'];
    if (!empty($result['again'])) {
        in_array($mine['status'], CAREER_WORKING, true) ? mail_career_welcome($mine, $intake) : mail_career_received($mine, $intake);
        flash('info', 'You already applied for this intake — here is your dashboard again. We have emailed you the link too.');
    } elseif ($mine['status'] === 'pending') {
        flash('success', 'Application received! We review it within two working days. Meanwhile, have a look at the Momentum Academy lessons on your dashboard.');
    } else {
        flash('success', 'You\'re in! Your link and your 3 vehicles are on your dashboard. Now go and bring results.');
    }
    redirect(career_progress_url($result['app']));
}

$old = $_SESSION['career_old'] ?? [];
$val = static fn(string $k, string $d = ''): string => (string) ($old[$k] ?? $d);

// One role on its own page: careers.php?role=sales-consultant
$role = career_vacancy_by_slug(input('role'));
if (input('role') !== '' && !$role) {
    redirect(url('careers.php') . '#vacancies');
}
if ($role) {
    $needed = (int) ($intake['leads_needed'] ?? 3);
    $page_title = $role['title'] . ' — Careers';
    $page_description = $role['summary'] ?: ($role['title'] . ' at ' . SITE_NAME . '. Every role starts at entry level: Grade 10 and up, results first.');
    $page_canonical = absolute_link(url('careers.php', ['role' => $role['slug']]));
    $active_nav = 'careers';
    require __DIR__ . '/includes/header.php';
    $applyUrl = career_vacancy_places($role)['left'] > 0 ? url('careers.php', ['vacancy' => $role['id']]) . '#apply' : url('careers.php') . '#vacancies';
    $roleFull = career_vacancy_places($role)['left'] === 0;
    $share = $role['title'] . ' at ' . SITE_NAME . ' — entry level, Grade 10 and up, results first. ' . absolute_link(url('careers.php', ['role' => $role['slug']]));
    ?>
<section class="career-hero career-hero-me">
    <div class="container">
        <p class="career-kicker"><a href="<?= url('careers.php') ?>#vacancies" style="color:inherit"><i class="fa-solid fa-arrow-left"></i> All vacancies</a><?= $role['department'] ? ' · ' . e($role['department']) : '' ?></p>
        <h1><?= e($role['title']) ?></h1>
        <p class="career-lede"><?= e((string) $role['summary']) ?></p>
        <p class="career-vac-meta light"><span><i class="fa-solid fa-location-dot"></i> <?= e($role['location']) ?></span><span><i class="fa-solid fa-briefcase"></i> <?= e($role['job_type']) ?></span>
            <span><i class="fa-solid fa-sack-dollar"></i> <?= e($role['pay'] ?: 'Starts at entry level' . (career_pay() !== '' ? ': ' . career_pay() : '')) ?></span>
            <?php if ($role['closes_on']): ?><span><i class="fa-regular fa-clock"></i> Closes <?= e(format_datetime($role['closes_on'], 'j F')) ?></span><?php endif; ?>
            <?php $rp = career_vacancy_places($role); ?><span><i class="fa-solid fa-users"></i> <?= $rp['left'] === 0 ? 'All ' . $rp['places'] . ' places taken' : $rp['left'] . ' of ' . $rp['places'] . ' places left' ?></span></p>
        <div class="career-cta" style="margin:0">
            <a class="btn btn-accent btn-lg" href="<?= $applyUrl ?>"><?= $roleFull ? 'Full — see other roles' : ($intake ? 'Apply for this role' : 'Applications open with the next intake') ?> <i class="fa-solid fa-arrow-right"></i></a>
            <a class="btn btn-outline-light btn-lg" href="https://wa.me/?text=<?= rawurlencode($share) ?>" target="_blank" rel="noopener"><i class="fa-brands fa-whatsapp"></i> Send to a friend</a>
        </div>
    </div>
</section>
<section class="section">
    <div class="container narrow stack">
        <?php if (!empty($role['description'])): ?>
        <div class="form-card"><h2 class="mb-0">About the role</h2>
            <?php foreach (preg_split('/\R+/', trim((string) $role['description'])) as $para): ?><p><?= e($para) ?></p><?php endforeach; ?></div>
        <?php endif; ?>
        <div class="career-role-grid">
            <?php if ($list = career_lines($role['duties'])): ?><div class="form-card"><h3><i class="fa-solid fa-list-check"></i> What you will do</h3><ul class="check-list"><?php foreach ($list as $li): ?><li><?= e($li) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
            <?php if ($list = career_lines($role['requirements'])): ?><div class="form-card"><h3><i class="fa-solid fa-user-check"></i> What you need</h3><ul class="check-list"><?php foreach ($list as $li): ?><li><?= e($li) ?></li><?php endforeach; ?></ul>
                <?php if ($nice = career_lines($role['nice_to_have'] ?? '')): ?><h4>Nice to have</h4><ul class="check-list"><?php foreach ($nice as $li): ?><li><?= e($li) ?></li><?php endforeach; ?></ul><?php endif; ?></div><?php endif; ?>
        </div>
        <div class="form-card"><h3><i class="fa-solid fa-gift"></i> What you get</h3>
            <ul class="check-list"><?php foreach (career_what_you_get() as $li): ?><li><?= e($li) ?></li><?php endforeach; ?></ul></div>
        <div class="career-everyone"><i class="fa-solid fa-stairs"></i>
            <p><strong>How you get this job:</strong> apply in 3 minutes → we review and approve → you get your own link, 3 vehicles a day to post and the Momentum Academy →
               bring <?= $needed ?> successful leads → interview for <?= e($role['title']) ?>. Everyone starts at entry level. Results first.</p></div>
        <p class="text-center"><a class="btn btn-brand btn-lg" href="<?= $applyUrl ?>"><?= $roleFull ? 'This role is full — see other roles' : ($intake ? 'Apply for ' . e($role['title']) : 'Applications open with the next intake') ?></a></p>
    </div>
</section>
<?php
    require __DIR__ . '/includes/footer.php';
    return;
}

$page_title = 'Careers — entry level, Grade 10 and up';
$page_description = 'Entry-level Advertising Associates anywhere in SADC: bring 3 successful leads to ' . SITE_NAME . ' and earn an interview for a permanent position. No CV needed.';
$page_canonical = absolute_link(url('careers.php'));
$active_nav = 'careers';
require __DIR__ . '/includes/header.php';


/* ======================================================= the public careers page */
$next = $intake ? null : career_next_intake();
$daysLeft = $intake ? max(0, (int) ceil((strtotime($intake['closes_on'] . ' 23:59:59') - time()) / 86400)) : 0;
$applied = $intake ? career_applicants_count((int) $intake['id']) : 0;
$needed = (int) ($intake['leads_needed'] ?? 3);
$vacancies = career_vacancies();
$wanted = (int) input('vacancy') ?: (int) $val('vacancy_id');   // "Apply for this role" pre-selects it
$board = $intake ? career_leaderboard((int) $intake['id']) : [];
?>
<section class="career-hero">
    <div class="container">
        <p class="career-kicker"><i class="fa-solid fa-circle career-live"></i> <?= $intake ? 'Intake open · ' . e($intake['title']) : 'Careers at ' . e(SITE_NAME) ?></p>
        <?php if ($invitedBy): ?><p class="career-invited"><i class="fa-solid fa-hands-clapping"></i> <?= e($invitedBy['first_name']) ?> invited you — welcome!</p><?php endif; ?>
        <h1>Your CV opens the door.<br><span>Your results get you the job.</span></h1>
        <p class="career-lede">We are hiring <strong>right here in Gauteng and across South Africa</strong> — and our SADC neighbours are welcome too.
            No matric needed — Grade 10 and up is welcome. Start at entry level: bring us <strong><?= $needed ?> successful leads</strong> with your own link and you earn an interview for a <strong>permanent position</strong>.</p>
        <?php if (career_pay() !== ''): ?><p class="career-pay"><i class="fa-solid fa-sack-dollar"></i> Entry level: <strong><?= e(career_pay()) ?></strong> <small style="display:block;opacity:.85">Basic paid to active associates — results and effort, every month.</small></p><?php endif; ?>
        <div class="career-cta">
            <a class="btn btn-accent btn-lg" href="#apply"><?= $intake ? 'Apply in 3 minutes' : 'See the next intake' ?> <i class="fa-solid fa-arrow-down"></i></a>
            <a class="btn btn-outline-light btn-lg" href="#how">How it works</a>
        </div>
        <div class="career-stats">
            <div><strong><?= $needed ?></strong><span>leads = interview</span></div>
            <div><strong>Local</strong><span>Gauteng &amp; all of SA first — SADC welcome too</span></div>
            <?php if (preg_match('/^(R\s?[\d\s,]+)\s*(.*)$/u', career_pay(), $payParts)): ?><div><strong><?= e(trim($payParts[1])) ?></strong><span><?= e(trim($payParts[2])) ?></span></div>
            <?php else: ?><div><strong>0</strong><span>years' experience needed</span></div><?php endif; ?>
            <?php if ($intake): ?><div><strong><?= $daysLeft ?></strong><span>day<?= $daysLeft === 1 ? '' : 's' ?> left to apply</span></div><?php endif; ?>
        </div>
    </div>
</section>

<section class="section career-welcome-strip">
    <div class="container">
        <div class="career-welcome">
            <div><i class="fa-solid fa-house-chimney"></i><h3>Live near Randfontein or Centurion?</h3>
                <p>Want to meet the team first? <a href="<?= e(whatsapp_url('Hi ' . SITE_NAME . ', I would like to book a time to meet the team about a career.')) ?>" target="_blank" rel="noopener">WhatsApp us to book a time</a> — we show you around and help you apply. (Viewing day is for registered bidders only, so please don't walk in.)</p></div>
            <div><i class="fa-solid fa-map-location-dot"></i><h3>Anywhere in South Africa</h3>
                <p>Advertise from your own town. Your link counts every buyer you bring, wherever they are.</p></div>
            <div><i class="fa-solid fa-handshake-angle"></i><h3>SADC neighbours too</h3>
                <p>Namibia, Botswana, Zimbabwe, Mozambique and more — many of our buyers are across the border.</p></div>
        </div>
    </div>
</section>

<?php if ($vacancies): ?>
<section class="section" id="vacancies">
    <div class="container">
        <h2 class="career-h2">Open vacancies</h2>
        <div class="career-everyone"><i class="fa-solid fa-stairs"></i>
            <p><strong>Whatever the role, everyone starts the same way: at entry level.</strong> Get approved, advertise our vehicles with your own link,
               and <?= $needed ?> successful leads earn your interview for the role you chose. Results first — for every vacancy.</p></div>
        <div class="career-vacancies">
            <?php foreach ($vacancies as $vac): $duties = career_lines($vac['duties']); $reqs = career_lines($vac['requirements']); ?>
            <article class="career-vacancy" id="role-<?= e($vac['slug']) ?>">
                <div class="career-vacancy-top">
                    <?php if ($vac['department']): ?><span class="career-vac-dept"><?= e($vac['department']) ?></span><?php endif; ?>
                    <h3><?= e($vac['title']) ?></h3>
                    <p class="career-vac-meta"><span><i class="fa-solid fa-location-dot"></i> <?= e($vac['location']) ?></span>
                        <span><i class="fa-solid fa-briefcase"></i> <?= e($vac['job_type']) ?></span>
                        <span><i class="fa-solid fa-sack-dollar"></i> <?= e($vac['pay'] ?: 'Starts at entry level' . (career_pay() !== '' ? ': ' . career_pay() : '')) ?></span>
                        <?php $pl = career_vacancy_places($vac); ?><span class="career-places<?= $pl['left'] === 0 ? ' full' : ($pl['left'] <= 5 ? ' few' : '') ?>"><i class="fa-solid fa-users"></i> <?= $pl['left'] === 0 ? 'Full' : $pl['left'] . ' of ' . $pl['places'] . ' places left' ?></span>
                        <?php if ($vac['closes_on']): ?><span><i class="fa-regular fa-clock"></i> Closes <?= e(format_datetime($vac['closes_on'], 'j M')) ?></span><?php endif; ?></p>
                    <?php if ($vac['summary']): ?><p><?= e($vac['summary']) ?></p><?php endif; ?>
                </div>
                <div class="career-vac-actions">
                    <a class="btn btn-outline btn-sm" href="<?= url('careers.php', ['role' => $vac['slug']]) ?>">Read the full role</a>
                    <?php if ($pl['left'] === 0): ?><span class="btn btn-outline btn-sm" aria-disabled="true" style="opacity:.6;cursor:default">All places taken</span>
                    <?php else: ?><a class="btn <?= $intake ? 'btn-brand' : 'btn-outline' ?> btn-sm" href="<?= url('careers.php', ['vacancy' => $vac['id']]) ?>#apply"><?= $intake ? 'Apply' : 'Opens with the next intake' ?> <i class="fa-solid fa-arrow-right"></i></a><?php endif; ?>
                </div>
            </article>
            <?php endforeach; ?>
        </div>
    </div>
</section>
<?php endif; ?>

<section class="section<?= $vacancies ? ' section-alt' : '' ?>" id="how">
    <div class="container">
        <h2 class="career-h2">The deal is simple</h2>
        <ol class="career-steps">
            <li><span>1</span><h3>Apply</h3><p>Name, WhatsApp number, your CV and how you will find buyers. A simple CV is fine — Grade 10 and up, matric not required.</p></li>
            <li><span>2</span><h3>Get approved</h3><p>We review it within two working days. Then you get your own link, 3 new vehicles to post every day and your dashboard.</p></li>
            <li><span>3</span><h3>Bring <?= $needed ?> leads</h3><p>Share our vehicles on WhatsApp, Facebook, TikTok or face to face. Buyers who come through you count.</p></li>
            <li><span><i class="fa-solid fa-briefcase"></i></span><h3>Earn the interview</h3><p>Hit <?= $needed ?> successful leads and you are invited to interview for a permanent position.</p></li>
        </ol>
    </div>
</section>

<section class="section<?= $vacancies ? '' : ' section-alt' ?>">
    <div class="container career-grid">
        <div class="form-card">
            <h3><i class="fa-solid fa-bullseye"></i> What counts as a successful lead</h3>
            <p>Someone who opens your link and, within 30 days:</p>
            <ul class="check-list">
                <li>registers as a bidder <strong>and pays their registration deposit</strong> — it counts automatically, or</li>
                <li>sends a serious enquiry, Pre-Auction request or finance application that our team confirms.</li>
            </ul>
            <p class="help mb-0">Your own details, and people already counted for someone else, do not count. Fair for everyone.</p>
        </div>
        <div class="form-card">
            <h3><i class="fa-solid fa-user-check"></i> Who we are looking for</h3>
            <ul class="check-list">
                <li>School leavers, graduates, side-hustlers, career changers — <strong>entry level is fine</strong></li>
                <li><strong>Grade 10 and up</strong> — no matric certificate needed</li>
                <li><strong>South Africans first</strong> — from Randfontein, Krugersdorp, Mohlakeng, Soweto, Centurion or anywhere in SA — and anyone living in a SADC country</li>
                <li>Sell in your own language: isiZulu, Sepedi, Setswana, Xitsonga, Afrikaans, English…</li>
                <li>A smartphone, WhatsApp and the hunger to talk to people</li>
                <li>Know people with taxis, farms, workshops or fleets? Even better</li>
            </ul>
        </div>
        <div class="form-card">
            <h3><i class="fa-solid fa-bullhorn"></i> What you will do</h3>
            <ul class="check-list">
                <li>Advertise our weekly auction stock — cars, bakkies, trucks, trailers and plant</li>
                <li>Point buyers to bid online, Pre-Auction or ask about finance</li>
                <li>Build your own following and keep the buyers you bring</li>
                <li>Send us leads (name, cellphone and the vehicle) and upload proof of your posts — <strong>that activity is what earns the basic</strong></li>
            </ul>
        </div>
    </div>
</section>

<?php if ($board): ?>
<section class="section">
    <div class="container narrow">
        <h2 class="career-h2">Front runners this intake</h2>
        <ol class="career-board">
            <?php foreach ($board as $i => $b): ?>
                <li><span class="pos"><?= $i + 1 ?></span><strong><?= e($b['first_name'] . ' ' . mb_substr((string) $b['last_name'], 0, 1) . '.') ?></strong>
                    <span class="text-muted"><?= e(SADC_COUNTRIES[$b['country']] ?? '') ?></span>
                    <span class="career-dots small"><?php for ($d = 1; $d <= $needed; $d++): ?><span class="<?= $d <= (int) $b['wins'] ? 'on' : '' ?>"></span><?php endfor; ?></span></li>
            <?php endforeach; ?>
        </ol>
    </div>
</section>
<?php endif; ?>

<section class="section section-alt" id="apply">
    <div class="container narrow">
        <?php if ($intake): ?>
        <div class="form-card career-form">
            <p class="career-kicker dark"><?= e($intake['title']) ?> · closes <?= e(format_datetime($intake['closes_on'], 'j F Y')) ?><?= $applied ? ' · ' . $applied . ' applied' : '' ?></p>
            <h2 class="mb-0">Apply — <?= e($intake['role']) ?></h2>
            <p class="help"><?= e($intake['location']) ?><?= $intake['summary'] ? ' · ' . e($intake['summary']) : '' ?></p>
            <form method="post" enctype="multipart/form-data" class="stack">
                <?= csrf_field() ?><?= honeypot_field() ?>
                <div class="form-grid">
                    <?php if ($vacancies): ?>
                    <div class="field field-full"><label for="cVacancy">Which role are you working towards?</label>
                        <select class="select" id="cVacancy" name="vacancy_id">
                            <option value="">Advertising Associate (entry level)</option>
                            <?php foreach ($vacancies as $vac): $pl = career_vacancy_places($vac); ?><option value="<?= (int) $vac['id'] ?>"<?= $wanted === (int) $vac['id'] && $pl['left'] > 0 ? ' selected' : '' ?><?= $pl['left'] === 0 ? ' disabled' : '' ?>><?= e($vac['title']) ?><?= $vac['location'] ? ' — ' . e($vac['location']) : '' ?> (<?= $pl['left'] === 0 ? 'full' : $pl['left'] . ' places left' ?>)</option><?php endforeach; ?>
                        </select>
                        <span class="help">Every role starts at entry level: <?= $needed ?> successful leads earn your interview for it.</span></div>
                    <?php endif; ?>
                    <div class="field"><label for="cFirst">First name</label><input class="input" id="cFirst" name="first_name" required autocomplete="given-name" value="<?= e($val('first_name')) ?>"></div>
                    <div class="field"><label for="cLast">Surname</label><input class="input" id="cLast" name="last_name" required autocomplete="family-name" value="<?= e($val('last_name')) ?>"></div>
                    <div class="field"><label for="cCountry">Country you live in</label>
                        <select class="select" id="cCountry" name="country">
                            <?php foreach (SADC_COUNTRIES as $code => $name): ?><option value="<?= $code ?>"<?= $val('country', 'ZA') === $code ? ' selected' : '' ?>><?= e($name) ?> (+<?= SADC_DIAL[$code] ?>)</option><?php endforeach; ?>
                        </select></div>
                    <div class="field"><label for="cCity">Town or city</label><input class="input" id="cCity" name="city" autocomplete="address-level2" placeholder="e.g. Randfontein, Krugersdorp, Soweto, Centurion" value="<?= e($val('city')) ?>"></div>
                    <div class="field"><label for="cPhone">WhatsApp number</label><input class="input" id="cPhone" name="phone" type="tel" required autocomplete="tel" placeholder="071 234 5678" value="<?= e($val('phone')) ?>">
                        <span class="help">Your local number is fine — we add the country code.</span></div>
                    <div class="field"><label for="cEmail">Email</label><input class="input" id="cEmail" name="email" type="email" required autocomplete="email" value="<?= e($val('email')) ?>">
                        <span class="help">Your link and progress page are sent here.</span></div>
                    <div class="field field-full"><label for="cLang">Languages you can sell in</label><input class="input" id="cLang" name="languages" placeholder="e.g. English, isiZulu, Sepedi, Setswana, Afrikaans" value="<?= e($val('languages')) ?>"></div>
                    <fieldset class="field field-full career-channels"><legend>Where will you find buyers? <span class="help">(tick any)</span></legend>
                        <?php foreach (CAREER_CHANNELS as $key => $label): ?>
                            <label class="check"><input type="checkbox" name="channels[]" value="<?= $key ?>"<?= in_array($key, (array) ($old['channels'] ?? []), true) ? ' checked' : '' ?>> <?= e($label) ?></label>
                        <?php endforeach; ?>
                    </fieldset>
                    <fieldset class="field field-full career-quick"><legend><i class="fa-solid fa-comments"></i> A few quick questions <span class="help">(2 minutes — no right or wrong answers)</span></legend>
                        <?php foreach (CAREER_QUESTIONS as $key => [$q, $choices, $required]): $qv = (string) ($old['q'][$key] ?? ''); ?>
                            <div class="field"><label for="q_<?= $key ?>"><?= e($q) ?><?= $required ? '' : ' <span class="help">(optional)</span>' ?></label>
                            <?php if ($choices): ?>
                                <select class="select" id="q_<?= $key ?>" name="q[<?= $key ?>]"<?= $required ? ' required' : '' ?>><option value="">Choose…</option>
                                    <?php foreach ($choices as $c): ?><option<?= $qv === $c ? ' selected' : '' ?>><?= e($c) ?></option><?php endforeach; ?></select>
                            <?php else: ?>
                                <textarea class="textarea" id="q_<?= $key ?>" name="q[<?= $key ?>]" rows="2"<?= $required ? ' required' : '' ?>><?= e($qv) ?></textarea>
                            <?php endif; ?></div>
                        <?php endforeach; ?>
                    </fieldset>
                    <fieldset class="field field-full career-bankq"><legend><i class="fa-solid fa-building-columns"></i> Bank account</legend>
                        <label class="check"><input type="checkbox" name="has_bank" value="1" required<?= $val('has_bank') !== '' ? ' checked' : '' ?>> <span>I have a bank account <strong>in my own name</strong> in my country</span></label>
                        <input class="input" name="bank_name" list="careerBanks" placeholder="Which bank? e.g. Capitec, FNB Botswana, CBZ, Zanaco, Millennium bim" value="<?= e($val('bank_name')) ?>" aria-label="Your bank">
                        <datalist id="careerBanks"><?php foreach (['Absa', 'Capitec', 'FNB', 'Nedbank', 'Standard Bank', 'TymeBank', 'Stanbic Bank', 'FNB Botswana', 'FNB Namibia', 'Bank Windhoek', 'CBZ Bank', 'Ecobank', 'BancABC', 'Zanaco', 'NMB Bank', 'CRDB Bank', 'Millennium bim', 'BCI', 'National Bank of Malawi', 'Standard Lesotho Bank', 'Nedbank Eswatini', 'MCB'] as $b): ?><option value="<?= e($b) ?>"><?php endforeach; ?></datalist>
                        <span class="help">Your pay goes into it. We only ask for the account details once you are approved, on your private dashboard — never on WhatsApp.</span>
                    </fieldset>
                    <div class="field field-full"><label for="cPitch">How will you bring us <?= $needed ?> buyers?</label>
                        <textarea class="textarea" id="cPitch" name="pitch" rows="4" required placeholder="e.g. I sell on two big Facebook groups in Gaborone and my uncle runs a taxi association…"><?= e($val('pitch')) ?></textarea>
                        <span class="help">This is what we read first. Be specific — names of groups, places, people.</span></div>
                    <div class="field field-full"><label for="cCv">Your CV</label><input class="input" id="cCv" name="cv" type="file" required accept=".pdf,.doc,.docx,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png">
                        <span class="help">PDF, Word or a clear photo (JPG/PNG), up to 5 MB. A simple one-page CV is perfect — no matric needed.</span></div>
                </div>
                <div class="career-privacy" id="privacy">
                    <details><summary><i class="fa-solid fa-shield-halved"></i> How we use your information (POPIA)</summary>
                        <dl><?php foreach (career_privacy_points() as [$h, $t]): ?><dt><?= e($h) ?></dt><dd><?= e($t) ?></dd><?php endforeach; ?></dl>
                    </details>
                    <label class="check"><input type="checkbox" name="consent" value="1" required<?= $val('consent') !== '' ? ' checked' : '' ?>>
                        <span>I agree that <?= e(SITE_NAME) ?> may use my information for this application, as set out above — including showing my first name, surname initial and country on the front-runners board.</span></label>
                </div>
                <button class="btn btn-brand btn-lg" type="submit"><i class="fa-solid fa-rocket"></i> Send my application</button>
                <p class="help mb-0">Our team reviews every application, usually within two working days. Once approved you get your own link, 3 vehicles to post and your dashboard.</p>
                <p class="help mb-0">Applying is free — <?= e(SITE_NAME) ?> will never ask you to pay to apply or to work for us. We use your details only for this application. <a href="<?= url('privacy.php') ?>">Privacy</a></p>
            </form>
        </div>
        <?php else: ?>
        <div class="form-card text-center">
            <h2>No intake is open right now</h2>
            <?php if ($next): ?>
                <p>The next intake, <strong><?= e($next['title']) ?></strong>, opens on <strong><?= e(format_datetime($next['opens_on'], 'l j F Y')) ?></strong>. Come back then — it takes 3 minutes to apply.</p>
            <?php else: ?>
                <p>We open intakes a few times a year. Follow us or send us a WhatsApp and we will tell you when the next one opens.</p>
            <?php endif; ?>
            <a class="btn btn-brand" href="https://wa.me/<?= e(whatsapp_number()) ?>?text=<?= rawurlencode('Hi, please let me know when the next ' . SITE_NAME . ' careers intake opens.') ?>" target="_blank" rel="noopener"><i class="fa-brands fa-whatsapp"></i> Tell me when it opens</a>
        </div>
        <?php endif; ?>
    </div>
</section>

<section class="section" id="lost">
    <div class="container narrow">
        <div class="form-card career-lost">
            <div><h3 class="mb-0"><i class="fa-solid fa-key"></i> Already applied?</h3><p class="help mb-0">Enter your email and we send your dashboard link again.</p></div>
            <form method="post" class="career-cv-form"><?= csrf_field() ?><?= honeypot_field() ?><input type="hidden" name="do" value="lost">
                <input class="input" type="email" name="lost_email" required placeholder="you@email.com" autocomplete="email" aria-label="Your email">
                <button class="btn btn-outline" type="submit">Send my link</button>
            </form>
        </div>
    </div>
</section>

<section class="section section-alt">
    <div class="container career-grid">
        <div class="form-card">
            <h3><i class="fa-solid fa-shield-halved"></i> How to know it is really us</h3>
            <ul class="check-list">
                <li>Applying is <strong>free</strong>. We never ask you to pay for a job, training, a uniform or "admin".</li>
                <li>We only email from <strong>@momentumauctions.co.za</strong>, and this website is <strong>momentumauctions.co.za</strong>.</li>
                <li>We only ask for bank details <strong>after you are approved</strong>, on your private dashboard — never on WhatsApp.</li>
                <li>Not sure? Call our office on <a href="tel:<?= e(COMPANY_PHONE_INTL) ?>"><?= e(COMPANY_PHONE_LINES) ?></a> to check.<?= defined('COMPANY_REGISTRATION') && COMPANY_REGISTRATION !== '' ? ' Company registration: ' . e(COMPANY_REGISTRATION) . '.' : '' ?></li>
            </ul>
        </div>
        <div class="form-card">
            <h3><i class="fa-solid fa-route"></i> After your interview</h3>
            <ul class="check-list">
                <li><strong>Training:</strong> the Momentum Academy on your dashboard — short lessons on auctions, Pre-Auction, finance and talking to buyers.</li>
                <li><strong>Your role:</strong> the duties, hours and contract for the permanent position are explained and agreed with you at the interview.</li>
                <?php if (career_pay() !== ''): ?><li><strong>Pay:</strong> <?= e(career_pay()) ?> — the basic is paid to associates who are active (proof of work, leads, staying in touch); the more vehicles sold through you, the more you earn.</li><?php endif; ?>
                <li><strong>Growth:</strong> every role starts at entry level, so the people who bring results move up.</li>
            </ul>
        </div>
    </div>
</section>

<section class="section">
    <div class="container narrow">
        <h2 class="career-h2">Questions</h2>
        <div class="faq-list">
            <details><summary>Do I need a CV, matric or experience?</summary><p>Please upload a CV — a simple one is fine, even a clear photo. Matric is <strong>not</strong> required: Grade 10 and up is welcome, and no experience is needed. The CV opens the door; the results you bring decide the rest.</p></details>
            <details><summary>I live in Gauteng. Can I come in?</summary><p>Yes — by appointment. <a href="<?= e(whatsapp_url('Hi ' . SITE_NAME . ', I would like to book a time to meet the team about a career.')) ?>" target="_blank" rel="noopener">WhatsApp us</a> to book a time and we will show you around and help you apply. Please don't walk in on viewing day — that day is for registered bidders only.</p></details>
            <details><summary>I live outside South Africa. Can I apply?</summary><p>Yes — anyone living in a SADC country can apply and advertise from home. Many of our buyers are across the border, so local knowledge is a real advantage. If the permanent position needs you in South Africa, we talk through what that means at the interview.</p></details>
            <details><summary>Does it cost anything?</summary><p>No. Applying is free and we will never ask you for money. If anyone asks you to pay on our behalf, it is not us — tell us on <?= e(COMPANY_PHONE_LINES) ?>.</p></details>
            <details><summary>What does it pay?</summary><p>The entry-level position pays <strong><?= e(career_pay()) ?></strong> — the commission is on the vehicles sold through you. <strong>The basic is earned by effort:</strong> it is paid only to associates who are active — posting our vehicles and uploading proof of work most days, bringing or sending us leads, and staying in touch with our team. Nobody is paid just for being signed up; your dashboard shows your activity every month. The full duties and terms are confirmed with you at your interview.</p></details>
            <details><summary>Do I need a bank account?</summary><p>Yes — an account in your own name, at a bank in your SADC country. Your basic pay and commission are paid into it. You add the details on your private dashboard, never on WhatsApp.</p></details>
            <details><summary>How do I know my leads are counted?</summary><p>Your dashboard shows every person who registers or enquires through your link, and turns them green when they count as successful. We also email you each time.</p></details>
        </div>
    </div>
</section>
<?php if ($intake && !$role): ?>
<a class="btn btn-brand career-sticky-apply" href="#apply"><i class="fa-solid fa-rocket"></i> Apply now</a>
<style>.career-sticky-apply{display:none}@media (max-width:720px){.career-sticky-apply{display:flex;justify-content:center;position:fixed;left:12px;right:84px;bottom:12px;z-index:60;box-shadow:0 6px 20px rgba(0,0,0,.2)}}</style>
<script>(function(){var b=document.querySelector('.career-sticky-apply'),f=document.getElementById('apply');if(!b||!f||!('IntersectionObserver' in window))return;new IntersectionObserver(function(e){b.style.visibility=e[0].isIntersecting?'hidden':'';}).observe(f);})();</script>
<?php endif; ?>
<?php unset($_SESSION['career_old']); require __DIR__ . '/includes/footer.php'; ?>
