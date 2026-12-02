<?php
/**
 * Careers: "It's not what your CV says, it's the results you bring."
 *
 * The office opens an intake (Admin → Careers). Anyone in SADC applies on careers.php in a few
 * minutes, a CV is optional. Each applicant gets their own advertising link (?ref=CODE, the same
 * 30-day memory as Bring a buyer) and a private progress page. People who register or enquire
 * through the link are recorded as their leads. A lead is successful when the person pays their
 * registration deposit, or when the office confirms it. Three successful leads (per intake) earn
 * an interview for a permanent position.
 */
declare(strict_types=1);

require_once __DIR__ . '/career-academy.php';
require_once __DIR__ . '/career-hr.php';

const CAREER_STATUSES = [
    'pending'   => ['Waiting for review', 'yellow'],
    'active'    => ['Advertising', 'navy'],
    'earned'    => ['Interview earned', 'yellow'],
    'interview' => ['Interview booked', 'green'],
    'hired'     => ['Hired', 'green'],
    'closed'    => ['Closed', ''],
    'rejected'  => ['Not approved', 'red'],
];
/** Statuses whose link counts leads and who see the vehicles to post. */
const CAREER_WORKING = ['active', 'earned', 'interview', 'hired'];
const SADC_DIAL = [
    'ZA' => '27', 'NA' => '264', 'BW' => '267', 'ZW' => '263', 'ZM' => '260', 'MZ' => '258', 'MW' => '265', 'SZ' => '268',
    'LS' => '266', 'AO' => '244', 'TZ' => '255', 'CD' => '243', 'MG' => '261', 'MU' => '230', 'SC' => '248', 'KM' => '269',
];

/** The pay line for the entry-level position, editable in Admin → Careers. */
function career_pay(): string
{
    return trim(setting('career_pay', 'R4 800 basic + 8–10% commission of the selling price'));
}

function careers_ready(): bool
{
    return has_tables('career_intakes') && has_tables('career_applications') && has_tables('career_leads');
}

/** The intake taking applications now, or null. */
function career_open_intake(): ?array
{
    if (!careers_ready()) {
        return null;
    }
    $row = db()->query("SELECT * FROM career_intakes WHERE is_open = 1 AND opens_on <= CURDATE() AND closes_on >= CURDATE()
        ORDER BY closes_on LIMIT 1")->fetch();
    return $row ?: null;
}

/** The next intake that has not opened yet, for "next intake opens on…". */
function career_next_intake(): ?array
{
    if (!careers_ready()) {
        return null;
    }
    $row = db()->query("SELECT * FROM career_intakes WHERE is_open = 1 AND opens_on > CURDATE() ORDER BY opens_on LIMIT 1")->fetch();
    return $row ?: null;
}

function career_intake(int $id): ?array
{
    $stmt = db()->prepare('SELECT * FROM career_intakes WHERE id = ?');
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

function career_applicants_count(int $intakeId): int
{
    $stmt = db()->prepare('SELECT COUNT(*) FROM career_applications WHERE intake_id = ?');
    $stmt->execute([$intakeId]);
    return (int) $stmt->fetchColumn();
}

/** International number from what was typed and the country: 071 234 5678 in Zimbabwe → 263712345678. */
function career_phone(string $phone, string $country): string
{
    $digits = preg_replace('/\D+/', '', $phone) ?? '';
    if (str_starts_with(trim($phone), '+') || str_starts_with($digits, '00')) {
        return ltrim(str_starts_with($digits, '00') ? substr($digits, 2) : $digits, '0');
    }
    $dial = SADC_DIAL[$country] ?? '27';
    if (str_starts_with($digits, $dial) && strlen($digits) > 9) {
        return $digits;
    }
    return $dial . ltrim($digits, '0');
}

function career_new_code(): string
{
    do {
        $try = 'J';
        for ($i = 0; $i < 6; $i++) {
            $try .= 'ABCDEFGHJKMNPQRSTUVWXYZ23456789'[random_int(0, 30)];
        }
        $taken = db()->prepare('SELECT (SELECT COUNT(*) FROM career_applications WHERE ref_code = ?) + (SELECT COUNT(*) FROM users WHERE referral_code = ?)');
        $taken->execute([$try, $try]);
    } while ((int) $taken->fetchColumn() > 0);
    return $try;
}

function career_by_token(string $token): ?array
{
    if (!preg_match('/^[a-f0-9]{32}$/', $token) || !careers_ready()) {
        return null;
    }
    $stmt = db()->prepare('SELECT * FROM career_applications WHERE token = ?');
    $stmt->execute([$token]);
    return $stmt->fetch() ?: null;
}

function career_application(int $id): ?array
{
    $stmt = db()->prepare('SELECT * FROM career_applications WHERE id = ?');
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

/** Their link: the home page, so it works for any buyer. ?ref= on any page of the site counts too. */
function career_link(array $app): string
{
    return absolute_url() . '?ref=' . rawurlencode((string) $app['ref_code']);
}

/** The candidate's dashboard (their private link). */
function career_progress_url(array $app, string $tab = ''): string
{
    return absolute_url('candidate.php') . '?t=' . $app['token'] . ($tab !== '' ? '&tab=' . $tab : '');
}

/**
 * Saves an application. Returns ['app' => row] or ['error' => message]. One application per email
 * per intake: applying again sends the same progress link instead.
 */
function career_apply(array $in, ?array $file, array $intake): array
{
    $first = trim((string) ($in['first_name'] ?? ''));
    $last = trim((string) ($in['last_name'] ?? ''));
    $email = strtolower(trim((string) ($in['email'] ?? '')));
    $country = array_key_exists((string) ($in['country'] ?? ''), SADC_COUNTRIES) ? (string) $in['country'] : 'ZA';
    $phone = career_phone((string) ($in['phone'] ?? ''), $country);
    if ($first === '' || $last === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($phone) < 10) {
        return ['error' => 'Please fill in your name, a working email address and your WhatsApp number.'];
    }
    $answers = career_answers($in);
    if (isset($answers['error'])) {
        return ['error' => $answers['error']];
    }
    if (empty($in['consent'])) {
        return ['error' => 'Please tick that you agree to how we use your information (the privacy note above the button).'];
    }
    if (empty($in['has_bank'])) {
        return ['error' => 'You need a bank account in your own name (in your SADC country) — that is where your pay goes. Tick the box to confirm.'];
    }
    if (trim((string) ($in['pitch'] ?? '')) === '') {
        return ['error' => 'Tell us in a line or two how you will find buyers — that is the part we read first.'];
    }
    $pdo = db();
    $same = $pdo->prepare('SELECT * FROM career_applications WHERE email = ? AND intake_id = ?');
    $same->execute([$email, (int) $intake['id']]);
    if ($old = $same->fetch()) {
        return ['app' => $old, 'again' => true];
    }
    // A CV is required — a simple one is fine, even a clear photo of a handwritten one.
    if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return ['error' => 'Please upload your CV — a simple one is fine (PDF, Word or a clear photo). No matric? No problem: Grade 10 and up is welcome.'];
    }
    $cv = career_store_cv($file);
    if (isset($cv['error'])) {
        return ['error' => $cv['error']];
    }
    $cv = $cv['path'];
    $channels = array_intersect((array) ($in['channels'] ?? []), array_keys(CAREER_CHANNELS));
    $withVacancy = has_column('career_applications', 'vacancy_id');
    if ($withVacancy && ($vac = career_vacancy((int) ($in['vacancy_id'] ?? 0))) && career_vacancy_places($vac)['left'] === 0) {
        return ['error' => 'Sorry — all ' . career_vacancy_places($vac)['places'] . ' places for ' . $vac['title'] . ' are taken. Please choose another role.'];
    }
    $pdo->prepare('INSERT INTO career_applications (intake_id, token, ref_code, first_name, last_name, email, phone, country, city,
            languages, channels, pitch, cv_path, has_bank, bank_name, status' . ($withVacancy ? ', vacancy_id' : '') . ')
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?' . ($withVacancy ? ', ?' : '') . ')')->execute([
        (int) $intake['id'], bin2hex(random_bytes(16)), career_new_code(),
        mb_substr($first, 0, 80), mb_substr($last, 0, 80), mb_substr($email, 0, 190), $phone, $country,
        mb_substr(trim((string) ($in['city'] ?? '')), 0, 120) ?: null,
        mb_substr(trim((string) ($in['languages'] ?? '')), 0, 190) ?: null,
        $channels ? implode(',', $channels) : null,
        mb_substr(trim((string) $in['pitch']), 0, 2000), $cv,
        mb_substr(trim((string) ($in['bank_name'] ?? '')), 0, 120) ?: null,
        career_auto_approve() ? 'active' : 'pending',
        ...($withVacancy ? [career_vacancy((int) ($in['vacancy_id'] ?? 0)) ? (int) $in['vacancy_id'] : null] : []),
    ]);
    $app = career_application((int) $pdo->lastInsertId());
    if (has_column('career_applications', 'referred_by') && ($friend = career_friend_from()) && strtolower((string) $friend['email']) !== $email) {
        $pdo->prepare('UPDATE career_applications SET referred_by = ? WHERE id = ?')->execute([(int) $friend['id'], (int) $app['id']]);
    }
    if (has_column('career_applications', 'consent_at')) {
        $pdo->prepare('UPDATE career_applications SET consent_at = NOW() WHERE id = ?')->execute([(int) $app['id']]);
    }
    if (has_column('career_applications', 'answers')) {
        $pdo->prepare('UPDATE career_applications SET answers = ? WHERE id = ?')->execute([json_encode($answers['answers'], JSON_UNESCAPED_UNICODE), (int) $app['id']]);
        $app['answers'] = json_encode($answers['answers'], JSON_UNESCAPED_UNICODE);
    }
    track_event('career_apply', ['country' => $country]);
    if (function_exists('mail_after_response')) {
        mail_after_response(static function () use ($app, $intake): void {
            $app['status'] === 'pending' ? mail_career_received($app, $intake) : mail_career_welcome($app, $intake);
            mail_career_office('Application to review: ' . $app['first_name'] . ' ' . $app['last_name'] . ' (' . (SADC_COUNTRIES[$app['country']] ?? $app['country']) . ')',
                '<p><strong>' . e($app['first_name'] . ' ' . $app['last_name']) . '</strong> applied for ' . e($intake['title']) . '. '
                . 'Approve or decline it in Admin → Careers.</p><p>' . nl2br(e((string) $app['pitch'])) . '</p>');
        });
    }
    return ['app' => $app];
}

const CAREER_CHANNELS = [
    'whatsapp' => 'WhatsApp groups & status',
    'facebook' => 'Facebook & Marketplace',
    'tiktok'   => 'TikTok / Instagram',
    'people'   => 'People I know (taxi ranks, workshops, farms, churches…)',
    'business' => 'Businesses & fleets',
    'other'    => 'Something else',
];

/** CV: PDF or Word, up to 5 MB, kept where the web cannot reach it (see .htaccess). */
function career_store_cv(array $file): array
{
    if (($file['error'] ?? 1) !== UPLOAD_ERR_OK || ($file['size'] ?? 0) > 5 * 1024 * 1024) {
        return ['error' => 'The CV could not be uploaded — PDF, Word or a photo (JPG or PNG), up to 5 MB.'];
    }
    $ext = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
    $head = (string) file_get_contents($file['tmp_name'], false, null, 0, 8);
    $ok = ($ext === 'pdf' && str_starts_with($head, '%PDF-')) || ($ext === 'docx' && str_starts_with($head, "PK\x03\x04"))
        || ($ext === 'doc' && str_starts_with($head, "\xD0\xCF\x11\xE0"))
        || (in_array($ext, ['jpg', 'jpeg'], true) && str_starts_with($head, "\xFF\xD8\xFF")) || ($ext === 'png' && str_starts_with($head, "\x89PNG"));
    if (!$ok) {
        return ['error' => 'Please upload the CV as a PDF, a Word document or a clear photo (JPG or PNG).'];
    }
    $dir = 'uploads/careers/' . date('Y-m');
    if (!is_dir(APP_ROOT . '/' . $dir)) {
        @mkdir(APP_ROOT . '/' . $dir, 0755, true);
    }
    $relative = $dir . '/' . bin2hex(random_bytes(10)) . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], APP_ROOT . '/' . $relative)) {
        return ['error' => 'The CV could not be saved. Please try again.'];
    }
    return ['path' => $relative];
}

/** The applicant whose link this visitor came through (cookie), or null. */
function career_from_cookie(): ?array
{
    if (!function_exists('referral_cookie') || !careers_ready()) {
        return null;
    }
    $code = referral_cookie();
    if (!str_starts_with($code, 'J')) {
        return null;
    }
    $stmt = db()->prepare("SELECT * FROM career_applications WHERE ref_code = ? AND status IN ('active','earned','interview','hired')");
    $stmt->execute([$code]);
    return $stmt->fetch() ?: null;
}

/**
 * Records a lead for the applicant behind the cookie. Somebody already counted (same phone or
 * email, for anyone) and the applicant themselves are not counted again.
 */
function career_lead_record(string $kind, string $name, string $phone, string $email, array $refs = [], string $detail = '', ?array $app = null): ?int
{
    $app ??= career_from_cookie();
    if (!$app) {
        return null;
    }
    $phone = wa_number($phone);
    $email = strtolower(trim($email));
    if (($phone !== '' && $phone === wa_number((string) $app['phone'])) || ($email !== '' && $email === strtolower((string) $app['email']))) {
        return null;   // their own details
    }
    $pdo = db();
    if ($phone !== '' || $email !== '') {
        $dup = $pdo->prepare("SELECT id, application_id FROM career_leads WHERE status <> 'rejected' AND ((? <> '' AND phone = ?) OR (? <> '' AND email = ?)) LIMIT 1");
        $dup->execute([$phone, $phone, $email, $email]);
        if ($row = $dup->fetch()) {
            // Same person again (e.g. enquired, then registered): keep one lead, add the account to it.
            if (!empty($refs['user_id']) && (int) $row['application_id'] === (int) $app['id']) {
                $pdo->prepare("UPDATE career_leads SET user_id = COALESCE(user_id, ?), kind = 'registration' WHERE id = ?")->execute([(int) $refs['user_id'], (int) $row['id']]);
            }
            return null;
        }
    }
    $pdo->prepare('INSERT INTO career_leads (application_id, kind, user_id, enquiry_id, name, phone, email, detail) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([(int) $app['id'], $kind, $refs['user_id'] ?? null, $refs['enquiry_id'] ?? null, mb_substr($name ?: 'Unknown', 0, 150),
            $phone ?: null, $email ?: null, mb_substr($detail, 0, 255) ?: null]);
    return (int) $pdo->lastInsertId();
}

/** Hooks: a new account (register.php) or an enquiry (create_enquiry) through an applicant's link. */
function career_lead_from_user(int $userId): void
{
    if (!careers_ready()) {
        return;
    }
    $stmt = db()->prepare('SELECT first_name, last_name, phone, email FROM users WHERE id = ?');
    $stmt->execute([$userId]);
    if ($u = $stmt->fetch()) {
        career_lead_record('registration', trim($u['first_name'] . ' ' . $u['last_name']), (string) $u['phone'], (string) $u['email'], ['user_id' => $userId], 'Registered as a bidder');
    }
}

function career_lead_from_enquiry(int $enquiryId, string $type, array $data, ?int $vehicleId): void
{
    if (!careers_ready()) {
        return;
    }
    $what = ['offer' => 'Pre-Auction request', 'buy_now' => 'Pre-Auction request', 'finance' => 'Finance application', 'contact' => 'Enquiry'][$type] ?? ucfirst(str_replace('_', ' ', $type));
    if ($vehicleId && ($v = find_vehicle(null, $vehicleId))) {
        $what .= ' — ' . vehicle_title($v);
    }
    career_lead_record('enquiry', (string) ($data['name'] ?? ''), (string) ($data['phone'] ?? ''), (string) ($data['email'] ?? ''), ['enquiry_id' => $enquiryId], $what);
}

/**
 * Leads whose person has paid the registration deposit count by themselves: marks them
 * successful and moves anyone who reached the target on. Cheap; run when careers pages load.
 */
function career_auto_confirm(): void
{
    if (!careers_ready() || !has_column('users', 'deposit_paid_at')) {
        return;
    }
    $rows = db()->query("SELECT l.id FROM career_leads l JOIN users u ON u.id = l.user_id
        WHERE l.status = 'pending' AND u.deposit_paid_at IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($rows as $id) {
        career_lead_decide((int) $id, 'successful');
    }
}

/** @return array{successful: int, pending: int, needed: int, leads: list<array>} */
function career_progress(array $app): array
{
    $stmt = db()->prepare('SELECT * FROM career_leads WHERE application_id = ? ORDER BY id DESC');
    $stmt->execute([(int) $app['id']]);
    $leads = $stmt->fetchAll();
    $intake = $app['intake_id'] ? career_intake((int) $app['intake_id']) : null;
    return [
        'successful' => count(array_filter($leads, static fn($l) => $l['status'] === 'successful')),
        'pending'    => count(array_filter($leads, static fn($l) => $l['status'] === 'pending')),
        'needed'     => (int) ($intake['leads_needed'] ?? 3),
        'leads'      => $leads,
    ];
}

/** The office confirms or turns down a lead; the applicant hears about a success, and about the interview at the target. */
function career_lead_decide(int $leadId, string $status): bool
{
    if (!in_array($status, ['successful', 'rejected', 'pending'], true)) {
        return false;
    }
    $pdo = db();
    $stmt = $pdo->prepare('SELECT * FROM career_leads WHERE id = ?');
    $stmt->execute([$leadId]);
    $lead = $stmt->fetch();
    if (!$lead || $lead['status'] === $status) {
        return false;
    }
    $pdo->prepare('UPDATE career_leads SET status = ?, decided_at = NOW() WHERE id = ?')->execute([$status, $leadId]);
    $app = career_application((int) $lead['application_id']);
    if (!$app || $status !== 'successful') {
        return true;
    }
    $p = career_progress($app);
    if ($p['successful'] >= $p['needed'] && $app['status'] === 'active') {
        $pdo->prepare("UPDATE career_applications SET status = 'earned' WHERE id = ?")->execute([(int) $app['id']]);
        $app['status'] = 'earned';
        mail_career_earned($app, $p);
        mail_career_office('Interview earned: ' . $app['first_name'] . ' ' . $app['last_name'],
            '<p><strong>' . e($app['first_name'] . ' ' . $app['last_name']) . '</strong> has brought ' . $p['successful']
            . ' successful leads and earned an interview. Book it in Admin → Careers.</p>');
    } elseif (in_array($app['status'], ['active'], true)) {
        mail_career_lead($app, $lead, $p);
    }
    return true;
}

/** Counts for the admin menu: leads waiting for a decision and interviews to book. */
function careers_waiting(): int
{
    if (!careers_ready()) {
        return 0;
    }
    return (int) db()->query("SELECT (SELECT COUNT(*) FROM career_applications WHERE status = 'pending')
        + (SELECT COUNT(*) FROM career_leads WHERE status = 'pending' AND kind <> 'registration')" . (has_tables('career_documents') ? "
        + (SELECT COUNT(*) FROM career_documents WHERE status = 'pending' AND from_office = 0)" : '') . "
        + (SELECT COUNT(*) FROM career_applications WHERE status = 'earned')")->fetchColumn();
}

/** Top advertisers in the open intake by successful leads — first name and initial only. */
function career_leaderboard(int $intakeId, int $limit = 5): array
{
    $stmt = db()->prepare("SELECT a.id, a.first_name, a.last_name, a.country,
            SUM(l.status = 'successful') AS wins
        FROM career_applications a JOIN career_leads l ON l.application_id = a.id
        WHERE a.intake_id = ? AND a.status IN ('active','earned','interview','hired') GROUP BY a.id, a.first_name, a.last_name, a.country HAVING wins > 0
        ORDER BY wins DESC, MIN(l.decided_at) LIMIT " . max(1, $limit));
    $stmt->execute([$intakeId]);
    return $stmt->fetchAll();
}

/* ---------------------------------------------------------------- emails */

function mail_career_office(string $subject, string $bodyHtml): void
{
    $to = (string) (mail_config()['admin'] ?? company_email());
    mail_send($to, SITE_NAME . ' office', $subject . ' — Careers',
        mail_template('Careers', $bodyHtml, 'Open Careers', absolute_url('admin/careers.php')), ['kind' => 'career_office']);
}

/** The applicant's link, share buttons and the rule, right after applying. */
function mail_career_welcome(array $app, array $intake): bool
{
    $link = career_link($app);
    $needed = (int) $intake['leads_needed'];
    $body = '<p>Hi ' . e($app['first_name']) . ',</p>'
        . '<p>Welcome to the ' . e($intake['title']) . ' intake at ' . e(SITE_NAME) . '. You are in — and from today, '
        . '<strong>your results decide how far you go.</strong></p>'
        . '<p style="background:#fff6cc;border-radius:8px;padding:14px 16px;margin:16px 0"><strong>First: your contract.</strong> We send your employment contract to your dashboard (Hiring documents). '
        . 'Download it, sign every page and upload the signed copy there, together with your ID copy, proof of address and bank confirmation letter. '
        . 'The signed contract is our formal agreement of employment — please return it as soon as you can.</p>'
        . '<p style="background:#eeeef6;border-radius:8px;padding:14px 16px;margin:16px 0"><strong>Your target: ' . $needed . ' successful leads.</strong><br>'
        . 'Reach it and you are invited to an interview for '
        . (($vac = career_vacancy((int) ($app['vacancy_id'] ?? 0))) ? 'the <strong>' . e($vac['title']) . '</strong> role — like everyone, you start at entry level'
            : 'a permanent position')
        . (!$vac && career_pay() !== '' ? ' — entry level: <strong>' . e(career_pay()) . '</strong>' : '') . '.</p>'
        . '<p><strong>Your own link</strong><br><a href="' . e($link) . '" style="color:#0d1270;font-weight:700">' . e($link) . '</a></p>'
        . '<p>Anyone who opens it and then registers or enquires within 30 days is counted as your lead. '
        . 'A lead is <strong>successful</strong> when that person pays their registration deposit to bid, or when our team confirms a serious buyer.</p>'
        . '<p><strong>Ideas that work</strong></p><ul style="padding-left:18px;margin-top:4px">'
        . '<li>Post a vehicle from our auctions on your WhatsApp status every day, with your link.</li>'
        . '<li>Share in local buy-and-sell groups — bakkies and trucks sell well across SADC.</li>'
        . '<li>Talk to workshops, taxi owners, farmers and small fleets: they buy more than once.</li>'
        . '<li>Add <code>?ref=' . e($app['ref_code']) . '</code> to the end of any vehicle link on our site and it counts too.</li>'
        . '</ul>'
        . '<p><strong>Ready to start?</strong> Your dashboard gives you <strong>3 new vehicles to post every day</strong> with captions you can copy for WhatsApp, Facebook and TikTok, '
        . 'tips that work, and a place to upload <strong>screenshots of your posts</strong> as proof of work.</p>'
        . '<p>Keep this email. Your page also shows every lead as it comes in:</p>';
    return mail_send((string) $app['email'], $app['first_name'] . ' ' . $app['last_name'], 'You\'re in — your link and your target — ' . SITE_NAME . ' Careers',
        mail_template('Results first', $body, 'See my progress', career_progress_url($app)), ['kind' => 'career_welcome']);
}

function mail_career_lead(array $app, array $lead, array $p): bool
{
    $left = max(0, $p['needed'] - $p['successful']);
    $body = '<p>Hi ' . e($app['first_name']) . ',</p>'
        . '<p>Good news: <strong>' . e(explode(' ', (string) $lead['name'])[0]) . '</strong> counts as a successful lead for you.</p>'
        . '<p style="font-size:22px;font-weight:700;color:#0d1270;margin:14px 0">' . $p['successful'] . ' of ' . $p['needed'] . '</p>'
        . '<p>' . ($left === 1 ? 'One more and the interview is yours.' : $left . ' more to go. Keep sharing your link.') . '</p>';
    return mail_send((string) $app['email'], $app['first_name'] . ' ' . $app['last_name'], $p['successful'] . ' of ' . $p['needed'] . ' — a successful lead! — ' . SITE_NAME . ' Careers',
        mail_template('A successful lead', $body, 'See my progress', career_progress_url($app)), ['kind' => 'career_lead']);
}

function mail_career_earned(array $app, array $p): bool
{
    $body = '<p>Hi ' . e($app['first_name']) . ',</p>'
        . '<p><strong>You did it — ' . $p['successful'] . ' successful leads.</strong> You have earned an interview for a permanent position at ' . e(SITE_NAME) . '.</p>'
        . '<p>Our team will contact you on WhatsApp (' . e('+' . $app['phone']) . ') within two working days to set a date and time. '
        . 'If you are outside Gauteng, the interview can be online.</p>'
        . '<p><strong>Get ready:</strong> please upload your hiring documents on your dashboard (ID copy, proof of address, bank confirmation letter, tax number'
        . (($app['country'] ?? 'ZA') !== 'ZA' ? ', and your work permit or visa' : '') . '). We need them before anyone can start.</p>'
        . '<p>Keep your link going in the meantime — results still count.</p>';
    return mail_send((string) $app['email'], $app['first_name'] . ' ' . $app['last_name'], 'You\'ve earned your interview — ' . SITE_NAME . ' Careers',
        mail_template('Interview earned', $body, 'See my progress', career_progress_url($app)), ['kind' => 'career_earned']);
}

function mail_career_interview(array $app): bool
{
    $body = '<p>Hi ' . e($app['first_name']) . ',</p>'
        . '<p>Your interview for a permanent position at ' . e(SITE_NAME) . ' is booked:</p>'
        . '<p style="background:#eeeef6;border-radius:8px;padding:14px 16px;margin:16px 0"><strong>'
        . e(format_datetime((string) $app['interview_at'], 'l j F Y, H:i')) . '</strong><br>' . e((string) $app['interview_where']) . '</p>'
        . '<p>Bring yourself and your results — we will talk about how you found your buyers. If the time does not suit you, reply to this email or WhatsApp us on '
        . e(COMPANY_PHONE_LINES) . '.</p>';
    return mail_send((string) $app['email'], $app['first_name'] . ' ' . $app['last_name'], 'Your interview — ' . SITE_NAME . ' Careers',
        mail_template('Interview booked', $body), ['kind' => 'career_interview']);
}

function mail_career_outcome(array $app, string $outcome, string $note = ''): bool
{
    if ($outcome === 'hired') {
        $title = 'Welcome to the team';
        $body = '<p>Hi ' . e($app['first_name']) . ',</p><p><strong>Congratulations — we would like you to join ' . e(SITE_NAME)
            . ' in a permanent position.</strong> Your results spoke for you.</p><p>We will be in touch about your start date and paperwork.</p>';
    } else {
        $title = 'Thank you';
        $body = '<p>Hi ' . e($app['first_name']) . ',</p><p>Thank you for advertising for ' . e(SITE_NAME)
            . ' this intake. We are not taking your application further this time, and we appreciate every lead you brought.</p>'
            . '<p>You are welcome to apply again in a future intake.</p>';
    }
    if (trim($note) !== '') {
        $body .= '<p>' . nl2br(e($note)) . '</p>';
    }
    return mail_send((string) $app['email'], $app['first_name'] . ' ' . $app['last_name'], $title . ' — ' . SITE_NAME . ' Careers',
        mail_template($title, $body), ['kind' => 'career_outcome']);
}

/* ---------------------------------------------------------------- vehicles to post, captions, proof */

const CAREER_PLATFORMS = [
    'whatsapp' => ['WhatsApp status / group', 'fa-brands fa-whatsapp'],
    'facebook' => ['Facebook / Marketplace', 'fa-brands fa-facebook-f'],
    'tiktok'   => ['TikTok / Instagram', 'fa-brands fa-tiktok'],
    'other'    => ['Somewhere else', 'fa-solid fa-bullhorn'],
];

/**
 * Three vehicles for this applicant to post today: open lots with a photo, a different type
 * each where possible. Each applicant goes through the stock in their own order, three new ones
 * a day, so nothing repeats until they have had them all.
 */
function career_vehicles(array $app, int $count = 3): array
{
    $lots = array_values(array_filter(
        fetch_vehicles("v.status = 'active' AND v.auction_ends_at > NOW() + INTERVAL 1 DAY", [], 'v.auction_ends_at', 80),
        static fn($v) => !empty($v['cover'])
    ));
    if (count($lots) < $count) {   // not enough open lots: upcoming and Pre-Auction stock may be shared too
        $lots = array_merge($lots, array_values(array_filter(fetch_vehicles("v.status IN ('coming_soon','active')", [], 'v.id DESC', 40), static fn($v) => !empty($v['cover']))));
        $lots = array_values(array_column($lots, null, 'id'));
    }
    usort($lots, static fn($a, $b) => (int) $a['id'] <=> (int) $b['id']);
    mt_srand((int) $app['id'] * 7919);   // this applicant's own order through the stock
    shuffle($lots);
    mt_srand();
    // Types taken in turn (car, truck, bakkie, car, truck…) so each day is a mix.
    $byType = [];
    foreach ($lots as $v) {
        $byType[$v['category']][] = $v;
    }
    $mixed = [];
    while ($byType) {
        foreach (array_keys($byType) as $type) {
            $mixed[] = array_shift($byType[$type]);
            if (!$byType[$type]) {
                unset($byType[$type]);
            }
        }
    }
    if (count($mixed) <= $count) {
        return $mixed;
    }
    // Three further along each day: nothing repeats until they have had all the stock.
    $start = (intdiv(time() + 7200, 86400) * $count) % count($mixed);
    return array_slice(array_merge(array_slice($mixed, $start), array_slice($mixed, 0, $start)), 0, $count);
}

/** The lot's own page with the applicant's code on it, so anyone who opens it counts for them. */
function career_vehicle_link(array $app, array $v): string
{
    return absolute_link(vehicle_url($v)) . (str_contains(vehicle_url($v), '?') ? '&' : '?') . 'ref=' . rawurlencode((string) $app['ref_code']);
}

/** Ready-to-post captions: [platform => [label, text]]. */
function career_captions(array $app, array $v): array
{
    $link = career_vehicle_link($app, $v);
    $title = vehicle_title($v);
    $icon = ['truck' => '🚛', 'trailer' => '🚚', 'plant' => '🚜', 'farm' => '🚜', 'bakkie' => '🛻'][$v['category']] ?? '🚗';
    $price = $v['current_bid'] !== null && (float) $v['current_bid'] > 0
        ? 'Current bid ' . format_rand((float) $v['current_bid'])
        : ((float) ($v['starting_bid'] ?? 0) > 0 ? 'Bidding opens at ' . format_rand((float) $v['starting_bid']) : 'Make your bid');
    $facts = array_filter([
        (int) ($v['mileage'] ?? 0) > 0 ? format_km($v['mileage']) : '',
        trim((string) ($v['transmission'] ?? '')) !== '' ? ucfirst((string) $v['transmission']) : '',
        trim((string) ($v['fuel_type'] ?? '')) !== '' ? ucfirst((string) $v['fuel_type']) : '',
    ]);
    $closes = !empty($v['auction_ends_at']) && $v['status'] === 'active' ? 'Closes ' . format_datetime((string) $v['auction_ends_at'], 'D j M') : 'Coming to auction soon';
    $noReserve = !empty($v['no_reserve']) ? ' · NO RESERVE' : '';
    $tag = '#' . preg_replace('/[^A-Za-z0-9]/', '', (string) $v['make']);
    return [
        'whatsapp' => ['WhatsApp status', $icon . ' ' . $title . "\n"
            . '💰 ' . $price . $noReserve . "\n"
            . ($facts ? '✅ ' . implode(' · ', $facts) . "\n" : '')
            . '⏰ ' . $closes . "\n"
            . '📲 Bid online from anywhere in SADC 👇' . "\n" . $link],
        'facebook' => ['Facebook group / Marketplace', $icon . ' ON AUCTION: ' . $title . $noReserve . "\n\n"
            . $price . ' — ' . $closes . '.' . "\n"
            . ($facts ? implode(', ', $facts) . '. ' : '') . 'Viewing at the warehouse in Randfontein every ' . VIEWING_DAY . ".\n\n"
            . '✔ Register once and bid online from your phone' . "\n"
            . '✔ Pre-Auction and in-house finance may be possible while it has no bids' . "\n"
            . '✔ Delivery across South Africa and to SADC countries' . "\n\n"
            . 'Full details and photos: ' . $link . "\n"
            . 'Questions? Inbox me 🙂'],
        'tiktok' => ['TikTok / Instagram', 'Would you bid on this? ' . $icon . ' ' . $title . ' — ' . mb_strtolower($price) . $noReserve . '. '
            . 'Link in comments / bio 👉 ' . $link . "\n"
            . '#auction #' . ($v['category'] === 'car' ? 'cars' : $v['category'] . 's') . ' ' . $tag . ' #southafrica #sadc #' . preg_replace('/\W/', '', strtolower(SITE_NAME))],
    ];
}

/** A line of encouragement that fits where they are. */
function career_encouragement(array $app, array $p, int $proofs): string
{
    $left = max(0, $p['needed'] - $p['successful']);
    return match (true) {
        $app['status'] === 'hired' => 'You did it. Keep bringing buyers — you know how now.',
        in_array($app['status'], ['earned', 'interview'], true) => 'You have earned your interview. Keep posting — results still count.',
        $p['successful'] > 0 && $left === 1 => 'One more successful lead and the interview is yours. Push this week!',
        $p['successful'] > 0 => $p['successful'] . ' down, ' . $left . ' to go. What worked for the first one? Do more of that.',
        $p['pending'] > 0 => 'People are already coming through your link. Follow up kindly — answer questions fast and help them register.',
        $proofs > 0 => 'Great start — you are posting. Keep it up every day; buyers often need to see a vehicle three or four times before they act.',
        default => 'Everyone starts at zero. Post your first vehicle today — it takes two minutes with the captions below.',
    };
}

/** @return list<array> the applicant's screenshots, newest first */
function career_proofs(int $appId): array
{
    if (!has_tables('career_proofs')) {
        return [];
    }
    $stmt = db()->prepare('SELECT * FROM career_proofs WHERE application_id = ? ORDER BY id DESC');
    $stmt->execute([$appId]);
    return $stmt->fetchAll();
}

/** Saves up to 6 screenshots at a time. Returns how many were saved. */
function career_proof_save(array $app, array $files, string $platform, ?int $vehicleId, string $note): int
{
    $platform = array_key_exists($platform, CAREER_PLATFORMS) ? $platform : 'other';
    $saved = 0;
    $names = (array) ($files['name'] ?? []);
    foreach (array_keys($names) as $i) {
        if ($saved >= 6) {
            break;
        }
        $one = ['name' => $files['name'][$i], 'type' => $files['type'][$i], 'tmp_name' => $files['tmp_name'][$i], 'error' => $files['error'][$i], 'size' => $files['size'][$i]];
        $img = store_uploaded_image($one, 'uploads/careers/proof/' . (int) $app['id']);
        if ($img) {
            db()->prepare('INSERT INTO career_proofs (application_id, vehicle_id, platform, note, file_path, thumb_path) VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([(int) $app['id'], $vehicleId ?: null, $platform, mb_substr(trim($note), 0, 255) ?: null, $img['path'], $img['thumb_path'] ?? null]);
            $saved++;
        }
    }
    return $saved;
}

/** Sends a private upload (CV or screenshot) to the browser. */
function career_send_file(string $relative): never
{
    $file = APP_ROOT . '/' . ltrim($relative, '/');
    if ($relative === '' || !is_file($file) || !str_starts_with(realpath($file) ?: '', realpath(APP_ROOT . '/uploads/careers') ?: '//')) {
        http_response_code(404);
        exit('Not found');
    }
    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    header('Content-Type: ' . (['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'pdf' => 'application/pdf', 'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'][$ext] ?? 'application/octet-stream'));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=86400');
    if (in_array($ext, ['doc', 'docx'], true)) {
        header('Content-Disposition: attachment; filename="cv.' . $ext . '"');
    }
    readfile($file);
    exit;
}


/* ---------------------------------------------------------------- review, bank account, sales */

/** Office switch: approve every application by itself (off: the office reviews each one). */
function career_auto_approve(): bool
{
    return setting('career_auto_approve', '0') === '1';
}

/** The office approves: the link starts counting and the welcome (link, vehicles, target) goes out. */
function career_approve(array $app): bool
{
    if ($app['status'] !== 'pending' && $app['status'] !== 'rejected') {
        return false;
    }
    db()->prepare("UPDATE career_applications SET status = 'active', approved_at = NOW() WHERE id = ?")->execute([(int) $app['id']]);
    $intake = $app['intake_id'] ? career_intake((int) $app['intake_id']) : null;
    $fresh = career_application((int) $app['id']);
    mail_career_welcome($fresh, $intake ?: ['title' => 'Careers', 'leads_needed' => 3]);
    // Their personal contract, ready to sign on the dashboard (once only).
    if (function_exists('career_contract_issue') && has_tables('career_documents')
        && !array_filter(career_documents((int) $app['id']), static fn($d) => $d['kind'] === 'contract')) {
        try {
            career_contract_issue($fresh);
        } catch (Throwable $e) {
            error_log('Career contract: ' . $e->getMessage());
        }
    }
    return true;
}

function career_reject(array $app, string $note = ''): bool
{
    db()->prepare("UPDATE career_applications SET status = 'rejected' WHERE id = ?")->execute([(int) $app['id']]);
    $body = '<p>Hi ' . e($app['first_name']) . ',</p><p>Thank you for applying to advertise for ' . e(SITE_NAME)
        . '. We are not able to approve your application for this intake.</p>'
        . (trim($note) !== '' ? '<p>' . nl2br(e($note)) . '</p>' : '')
        . '<p>You are welcome to apply again in a future intake.</p>';
    return mail_send((string) $app['email'], $app['first_name'] . ' ' . $app['last_name'], 'Your application — ' . SITE_NAME . ' Careers',
        mail_template('Thank you for applying', $body), ['kind' => 'career_rejected']);
}

/** Right after applying, while the office reviews. */
function mail_career_received(array $app, array $intake): bool
{
    $body = '<p>Hi ' . e($app['first_name']) . ',</p>'
        . '<p>Thank you for applying for the ' . e($intake['title']) . ' intake at ' . e(SITE_NAME)
        . (($vac = career_vacancy((int) ($app['vacancy_id'] ?? 0))) ? ', working towards the <strong>' . e($vac['title']) . '</strong> role' : '') . '. Our team reviews every application, '
        . 'usually within two working days.</p>'
        . '<p>As soon as you are approved you get your own advertising link, <strong>3 vehicles to post</strong> with ready captions, and your target: '
        . '<strong>' . (int) ($intake['leads_needed'] ?? 3) . ' successful leads</strong> for an interview for a permanent position.</p>'
        . '<p>While you wait, open your dashboard and fill in your <strong>bank account details</strong> (an account in your own name) — we need them before anyone can be paid.</p>';
    return mail_send((string) $app['email'], $app['first_name'] . ' ' . $app['last_name'], 'Application received — ' . SITE_NAME . ' Careers',
        mail_template('Application received', $body, 'Open my dashboard', career_progress_url($app)), ['kind' => 'career_received']);
}

/** "Lost my link": every application on that email gets its dashboard link again. Says nothing about whether one exists. */
function career_send_links(string $email): void
{
    $email = strtolower(trim($email));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || !careers_ready()) {
        return;
    }
    $stmt = db()->prepare('SELECT * FROM career_applications WHERE email = ? ORDER BY id DESC LIMIT 3');
    $stmt->execute([$email]);
    foreach ($stmt->fetchAll() as $app) {
        mail_send((string) $app['email'], $app['first_name'] . ' ' . $app['last_name'], 'Your dashboard link — ' . SITE_NAME . ' Careers',
            mail_template('Your dashboard', '<p>Hi ' . e($app['first_name']) . ',</p><p>Here is the link to your ' . e(SITE_NAME)
                . ' Careers dashboard. Keep it private — it is how you sign in.</p>', 'Open my dashboard', career_progress_url($app)), ['kind' => 'career_link']);
    }
}

/** Saves bank details. Returns '' or the problem. */
function career_bank_save(array $app, array $in): string
{
    $holder = trim((string) ($in['bank_holder'] ?? ''));
    $bank = trim((string) ($in['bank_name'] ?? ''));
    $account = strtoupper(preg_replace('/[\s-]+/', '', (string) ($in['bank_account'] ?? '')) ?? '');
    $branch = preg_replace('/\s+/', '', (string) ($in['bank_branch'] ?? '')) ?? '';
    $swift = strtoupper(preg_replace('/\s+/', '', (string) ($in['bank_swift'] ?? '')) ?? '');
    if ($holder === '' || $bank === '' || $account === '') {
        return 'Please fill in the account holder, the bank and the account number.';
    }
    if (!preg_match('/^[A-Z0-9]{6,34}$/', $account)) {
        return 'That account number does not look right — use only the numbers (and letters, for an IBAN).';
    }
    if ($app['country'] === 'ZA' && !preg_match('/^\d{6}$/', $branch)) {
        return 'South African accounts need the 6-digit branch code (universal branch codes work).';
    }
    if ($swift !== '' && !preg_match('/^[A-Z]{6}[A-Z0-9]{2}([A-Z0-9]{3})?$/', $swift)) {
        return 'The SWIFT / BIC code should be 8 or 11 letters and numbers, e.g. FIRNZAJJ.';
    }
    db()->prepare('UPDATE career_applications SET bank_holder = ?, bank_name = ?, bank_account = ?, bank_branch = ?, bank_swift = ?, bank_type = ?,
            bank_updated_at = NOW() WHERE id = ?')->execute([mb_substr($holder, 0, 150), mb_substr($bank, 0, 120), $account,
        $branch !== '' ? mb_substr($branch, 0, 30) : null, $swift !== '' ? $swift : null,
        in_array($in['bank_type'] ?? '', ['cheque', 'savings', 'transmission', 'business'], true) ? $in['bank_type'] : null, (int) $app['id']]);
    if (!empty($app['bank_updated_at'])) {   // a change of account: let the office know, as with any payroll change
        mail_career_office('Bank details changed: ' . $app['first_name'] . ' ' . $app['last_name'],
            '<p>' . e($app['first_name'] . ' ' . $app['last_name']) . ' changed their bank details on their dashboard. Check them in Admin → Careers before the next payment.</p>');
    }
    return '';
}

function career_bank_ready(array $app): bool
{
    return trim((string) ($app['bank_account'] ?? '')) !== '' && trim((string) ($app['bank_holder'] ?? '')) !== '';
}

/** ••••6789 */
function career_mask(string $account): string
{
    return $account === '' ? '' : str_repeat('•', max(0, min(6, strlen($account) - 4))) . substr($account, -4);
}

/**
 * Vehicles bought by people this candidate brought (won on auction or paid on an invoice), with
 * the commission at their rate. The office confirms the final amount.
 *
 * @return list<array{vehicle: string, buyer: string, price: float, date: string, commission: float}>
 */
function career_sales(array $app): array
{
    return array_values(career_sales_raw($app));
}

/** The same, keyed by vehicle id. */
function career_sales_raw(array $app): array
{
    $stmt = db()->prepare("SELECT DISTINCT user_id, name, created_at FROM career_leads WHERE application_id = ? AND user_id IS NOT NULL AND status <> 'rejected'");
    $stmt->execute([(int) $app['id']]);
    $buyers = [];
    foreach ($stmt->fetchAll() as $l) {
        $buyers[(int) $l['user_id']] = $l;
    }
    if (!$buyers) {
        return [];
    }
    $in = implode(',', array_keys($buyers));
    $rate = (float) ($app['commission_rate'] ?? 8) / 100;
    $out = [];
    foreach (db()->query("SELECT id, year, make, model, sold_price, sold_at, high_bidder_id FROM vehicles
            WHERE status = 'sold' AND high_bidder_id IN ({$in}) AND sold_price > 0 ORDER BY sold_at DESC") as $v) {
        $out[(int) $v['id']] = ['vehicle' => trim($v['year'] . ' ' . $v['make'] . ' ' . $v['model']), 'buyer' => explode(' ', (string) $buyers[(int) $v['high_bidder_id']]['name'])[0],
            'price' => (float) $v['sold_price'], 'date' => (string) $v['sold_at'], 'commission' => round((float) $v['sold_price'] * $rate, 2)];
    }
    if (has_tables('invoices')) {
        foreach (db()->query("SELECT vehicle_id, user_id, vehicle_summary, total_price, COALESCE(paid_at, created_at) AS at FROM invoices
                WHERE user_id IN ({$in}) AND status IN ('paid','deposit_paid') AND kind <> 'deposit' AND vehicle_id IS NOT NULL AND total_price > 0") as $i) {
            $out[(int) $i['vehicle_id']] ??= ['vehicle' => (string) $i['vehicle_summary'], 'buyer' => explode(' ', (string) $buyers[(int) $i['user_id']]['name'])[0],
                'price' => (float) $i['total_price'], 'date' => (string) $i['at'], 'commission' => round((float) $i['total_price'] * $rate, 2)];
        }
    }
    return $out;
}

/* ---------------------------------------------------------------- vacancies */

/** @return list<array> roles to show: open, not past their closing date */
function career_vacancies(bool $all = false): array
{
    if (!has_tables('career_vacancies')) {
        return [];
    }
    return db()->query('SELECT * FROM career_vacancies' . ($all ? '' : ' WHERE is_open = 1 AND (closes_on IS NULL OR closes_on >= CURDATE())')
        . ' ORDER BY is_open DESC, sort_order, id')->fetchAll();
}

function career_vacancy(int $id): ?array
{
    if (!$id || !has_tables('career_vacancies')) {
        return null;
    }
    $stmt = db()->prepare('SELECT * FROM career_vacancies WHERE id = ?');
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

/** Saves a vacancy from the admin form. Returns its id. */
function career_vacancy_save(array $in, int $id = 0): int
{
    $title = mb_substr(trim((string) ($in['title'] ?? '')), 0, 150) ?: 'New role';
    $clip = static fn(string $k, int $n): ?string => ($v = trim((string) ($in[$k] ?? ''))) === '' ? null : mb_substr($v, 0, $n);
    $data = [$title, $clip('department', 80), $clip('location', 150) ?? 'Randfontein', $clip('job_type', 40) ?? 'Permanent', $clip('pay', 150),
        $clip('summary', 255), $clip('duties', 5000), $clip('requirements', 5000), ($in['closes_on'] ?? '') ?: null,
        !empty($in['is_open']) ? 1 : 0, (int) ($in['sort_order'] ?? 0)];
    $pdo = db();
    if ($id) {
        $pdo->prepare('UPDATE career_vacancies SET title = ?, department = ?, location = ?, job_type = ?, pay = ?, summary = ?, duties = ?, requirements = ?,
            closes_on = ?, is_open = ?, sort_order = ? WHERE id = ?')->execute([...$data, $id]);
        career_vacancy_save_details($id, $in);
        return $id;
    }
    $pdo->prepare('INSERT INTO career_vacancies (title, department, location, job_type, pay, summary, duties, requirements, closes_on, is_open, sort_order, slug)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([...$data, unique_slug('career_vacancies', slugify($title))]);
    $id = (int) $pdo->lastInsertId();
    career_vacancy_save_details($id, $in);
    return $id;
}

/** "About the role" and "Nice to have", once the database update has added them. */
function career_vacancy_save_details(int $id, array $in): void
{
    if (!has_column('career_vacancies', 'description') || (!array_key_exists('description', $in) && !array_key_exists('nice', $in))) {
        return;
    }
    $clip = static fn(string $k): ?string => ($v = trim((string) ($in[$k] ?? ''))) === '' ? null : mb_substr($v, 0, 5000);
    db()->prepare('UPDATE career_vacancies SET description = ?, nice_to_have = ? WHERE id = ?')->execute([$clip('description'), $clip('nice'), $id]);
    if (has_column('career_vacancies', 'places') && isset($in['places']) && (int) $in['places'] > 0) {
        db()->prepare('UPDATE career_vacancies SET places = ? WHERE id = ?')->execute([min(10000, (int) $in['places']), $id]);
    }
}

/** Applicants holding a place in this role: everyone not declined or closed (hired ones included). */
function career_vacancy_taken(int $vacancyId): int
{
    static $counts = null;
    if ($counts === null) {
        $counts = [];
        if (has_column('career_applications', 'vacancy_id')) {
            foreach (db()->query("SELECT vacancy_id, COUNT(*) n FROM career_applications WHERE vacancy_id IS NOT NULL
                    AND status NOT IN ('rejected','closed') GROUP BY vacancy_id") as $r) {
                $counts[(int) $r['vacancy_id']] = (int) $r['n'];
            }
        }
    }
    return $counts[$vacancyId] ?? 0;
}

/** @return array{places: int, taken: int, left: int} */
function career_vacancy_places(array $vac): array
{
    $places = (int) ($vac['places'] ?? 30) ?: 30;
    $taken = career_vacancy_taken((int) $vac['id']);
    return ['places' => $places, 'taken' => $taken, 'left' => max(0, $places - $taken)];
}

/** "One per line" text → list items. */
function career_lines(?string $text): array
{
    return array_values(array_filter(array_map(static fn($l) => trim(ltrim(trim($l), '-•*')), preg_split('/\R/', (string) $text) ?: [])));
}

/* ---------------------------------------------------------------- the 10 Sales & Marketing roles */

/**
 * The Sales & Marketing roles: [title, where, one line, about the role, duties, what you need, nice to have].
 * Every role starts at entry level (approval, own link, 3 successful leads, then the interview).
 */
const CAREER_DEFAULT_VACANCIES = [
    ['Sales Representative', 'Gauteng', 'Bring in new buyers for cars, bakkies, trucks and plant — in person and on WhatsApp.',
        "You are the person who finds buyers. You go where people need vehicles — taxi ranks, workshops, farms, small businesses — and you bring them to our weekly auctions.\nYou are out and about, on your phone and at the yard on viewing day. The more people you talk to, the more you earn.",
        "Find new buyers in your area and on WhatsApp and Facebook\nShare our weekly auction stock with your own link\nFollow up every enquiry until the buyer registers and bids\nShow buyers our vehicles on viewing day\nKeep a simple list of your buyers and what they are looking for\nReach your weekly target of new registered buyers",
        "Matric (or busy finishing it)\nConfident talking to strangers\nA smartphone with WhatsApp and data\nLives in or can travel around Gauteng\nHungry to earn commission",
        "A driver's licence\nYou already sell something on the side"],
    ['Marketing Assistant', 'Gauteng', 'Help get our weekly auctions in front of more people.',
        "You help our marketing team make every auction busy. You prepare vehicle posts and flyers, share them in the right places and keep track of what brings buyers in.\nIt is a great first job if you love social media, design apps and seeing your work make a difference.",
        "Prepare vehicle posts, flyers and short videos for each auction\nShare our auctions in WhatsApp and Facebook groups and on our pages\nHelp with photos of vehicles at the yard\nKeep a simple record of which posts bring enquiries\nHelp at the yard on viewing and auction days\nSupport the team with admin when needed",
        "Matric\nGood with a phone, Canva or similar apps\nNeat, organised and on time\nGood written English",
        "A marketing or design course\nYour own social media page with followers"],
    ['Sales Consultant', 'Gauteng', 'Turn enquiries into buyers — by phone, WhatsApp and at the yard.',
        "Buyers find us online and ask questions. You answer them, explain how our auctions, Pre-Auction and in-house finance work, and help them all the way to their first bid.\nYou are patient, friendly and honest — the kind of person buyers come back to.",
        "Answer and follow up enquiries and registered bidders every day\nExplain bidding, deposits, Pre-Auction and in-house finance clearly\nHelp buyers register, pay their registration deposit and place their first bid\nMeet buyers on viewing day and show them the vehicles\nFollow up winners until they pay and collect\nRecord every buyer conversation in our system",
        "Matric\nFriendly, patient and clear on the phone\nComfortable with numbers and simple calculations\nHonest — never promises what we cannot deliver",
        "Sales or call-centre experience\nA second South African language"],
    ['Digital Marketing Officer', 'Gauteng or remote', 'Run our online adverts and grow the buyers who find us online.',
        "You make sure the right people see our vehicles online. You run and boost posts on Facebook, TikTok and Google, test what works, and bring in enquiries we can turn into buyers.\nYou like numbers as much as you like good content.",
        "Plan and post vehicle adverts on Facebook, TikTok, Instagram and Google\nRun small paid boosts and watch the cost per enquiry\nWrite short, honest captions that make people click\nGrow our WhatsApp channel and followers\nReport weekly on what worked and what did not\nWork with the sales team so every enquiry is followed up",
        "Matric\nKnows Facebook, TikTok and WhatsApp very well\nCan show pages, posts or adverts you have grown\nOrganised and able to work on your own",
        "A digital marketing course or certificate\nExperience with Meta Ads Manager or Google Ads"],
    ['Customer Service Representative', 'Gauteng', 'Be the friendly voice buyers reach when they have a question.',
        "When a buyer calls, WhatsApps or emails us, you are the first person they meet. You answer kindly, solve what you can and pass the rest to the right person quickly.\nGreat service turns a first-time bidder into a regular buyer — and that is your job.",
        "Answer calls, WhatsApps and emails quickly and politely\nHelp buyers with registration, deposits and their bidder number\nExplain invoices, Buyer's Codes and collection\nPass problems to the right team and follow up until they are solved\nKeep notes of every buyer you help\nAsk happy buyers for a review",
        "Matric\nClear in English and at least one other South African language\nCalm, patient and helpful\nGood with a computer and a phone",
        "Call-centre or front-desk experience"],
    ['Auction Sales Agent', 'Randfontein (auction warehouse)', 'Work the auction: help bidders on viewing day and while lots close.',
        "You are at the heart of the auction. On viewing day you welcome buyers at the yard and show them vehicles; while lots close you take phone bids for buyers who cannot bid online.\nIt is fast, exciting and very much about people.",
        "Welcome and register buyers at the yard on viewing day\nShow buyers vehicles and answer their questions honestly\nTake phone bids for bidders who cannot bid online\nFollow up winners until they pay and collect\nKeep the yard and lots ready for viewing\nHelp with auction-day admin",
        "Matric\nComfortable on your feet and with crowds\nGood with numbers\nCan get to our Randfontein warehouse on viewing and auction days",
        "A driver's licence (Code B)\nYou know cars, bakkies or trucks"],
    ['Telemarketing Agent', 'Gauteng or remote', 'Call interested buyers and help them find the right vehicle.',
        "You turn our buyer list into sales. You call people who enquired, registered or bought before, tell them about vehicles that match what they need, and help them take the next step.\nA good phone voice and a positive attitude go a long way here.",
        "Call buyers from our database and recent enquiries\nTell them about vehicles that match what they are looking for\nBook viewings and help them register and bid\nRemind bidders before their lots close\nRecord every call and next step\nReach your daily call and weekly booking targets",
        "Matric\nA clear, friendly phone voice\nHappy to make many calls a day\nGood with a phone and simple systems",
        "Telesales experience\nA second South African language"],
    ['Social Media Coordinator', 'Gauteng or remote', 'Keep our Facebook, TikTok, Instagram and WhatsApp channel busy every day.',
        "You are our voice online. You post every day, make short videos at the yard, reply to comments and make sure serious buyers reach the sales team.\nIf you already know what makes people stop scrolling, this is for you.",
        "Plan and post vehicles every day on Facebook, TikTok, Instagram and our WhatsApp channel\nFilm short walk-around videos at the yard\nReply to comments and messages, and pass on serious buyers\nShare buyer stories and reviews (with permission)\nKeep a simple content calendar\nWatch which posts bring enquiries and do more of those",
        "Matric\nYou already post well on social media\nCreative, consistent and on time\nGood written English",
        "Video editing on your phone (CapCut or similar)\nYour own following"],
    ['Client Relations Officer', 'Gauteng', 'Look after our buyers so they come back and bring friends.',
        "Most of our best buyers come back. You keep in touch with them, make sure they were happy, and turn them into fans who send us their friends and family.\nYou are warm, organised and good at remembering people.",
        "Keep in touch with past and regular buyers\nCall winners after collection to check they are happy\nAsk happy buyers for Google reviews and referrals\nTell regular buyers about vehicles they will like\nSort out questions or complaints after a sale\nKeep our buyer records up to date",
        "Matric\nA good listener, warm with people\nOrganised with follow-ups\nGood on the phone and on WhatsApp",
        "Customer care or sales experience"],
    ['Business Development Representative', 'Gauteng', 'Open doors with dealers, fleets, farmers and transport businesses.',
        "You find the businesses that buy and sell vehicles regularly — dealers, fleets, transporters, contractors, farms — and bring them to our auctions as buyers and sellers.\nOne good business relationship can mean many vehicles a year.",
        "Find and visit businesses that buy or sell vehicles\nPresent our auctions, Pre-Auction and in-house finance\nBring in regular business buyers and sellers\nFollow up meetings and keep a list of your accounts\nWork with the sales team on big deals\nReport weekly on new accounts",
        "Matric\nConfident with business owners and managers\nKnows your area and its businesses\nSelf-driven and organised",
        "A driver's licence and own transport\nB2B sales experience"],
];

/** Adds the default roles that are not there yet (by title). Returns how many were added. */
function career_seed_vacancies(): int
{
    $have = array_map('mb_strtolower', array_column(career_vacancies(true), 'title'));
    $added = 0;
    foreach (CAREER_DEFAULT_VACANCIES as $i => [$title, $where, $summary, $about, $duties, $reqs, $nice]) {
        if (in_array(mb_strtolower($title), $have, true)) {
            continue;
        }
        career_vacancy_save(['title' => $title, 'department' => 'Sales & Marketing', 'location' => $where, 'job_type' => 'Permanent',
            'summary' => $summary, 'description' => $about, 'duties' => $duties, 'requirements' => $reqs, 'nice' => $nice, 'is_open' => 1, 'sort_order' => $i + 1]);
        $added++;
    }
    return $added;
}

/* ---------------------------------------------------------------- the short interview and ratings */

/** The few easy questions on the application: key => [question, choices or null for a short answer, required]. */
const CAREER_QUESTIONS = [
    'about' => ['Tell us a bit about yourself', null, true],
    'school' => ['Highest grade or qualification (matric is not required — Grade 10 and up is welcome)',
        ['Grade 10', 'Grade 11', 'Grade 12 (no matric certificate)', 'Matric', 'Certificate or diploma', 'Degree', 'Other / outside South Africa'], true],
    'sold'  => ['Have you ever sold anything? Anything counts — airtime, clothes, food, cars…', null, false],
    'start' => ['When can you start?', ['Immediately', 'Within 2 weeks', 'Within a month', 'Later'], true],
    'hours' => ['What hours suit you?', ['Full time', 'Part time (mornings)', 'Part time (afternoons)', 'Weekends'], true],
    'yard'  => ['Can you get to our Randfontein warehouse?', ['Yes, easily', 'Sometimes', 'No — I would work from home'], true],
];

/** Clean answers from the form. Returns ['answers' => [...]] or ['error' => '...']. */
function career_answers(array $in): array
{
    $out = [];
    foreach (CAREER_QUESTIONS as $key => [$q, $choices, $required]) {
        $v = trim((string) ($in['q'][$key] ?? ''));
        if ($choices !== null && !in_array($v, $choices, true)) {
            $v = '';
        }
        if ($required && $v === '') {
            return ['error' => 'Please answer the quick questions — "' . $q . '".'];
        }
        if ($v !== '') {
            $out[$key] = mb_substr($v, 0, 1000);
        }
    }
    return ['answers' => $out];
}

/** @return list<array{0: string, 1: string}> [question, answer] for display */
function career_answer_list(?string $json): array
{
    $a = json_decode((string) $json, true) ?: [];
    $out = [];
    foreach (CAREER_QUESTIONS as $key => [$q]) {
        if (!empty($a[$key])) {
            $out[] = [$q, (string) $a[$key]];
        }
    }
    return $out;
}

function career_stars(?int $n): string
{
    $n = max(0, min(5, (int) $n));
    return $n ? str_repeat('★', $n) . str_repeat('☆', 5 - $n) : '';
}


/** Fills the full descriptions into the default roles that do not have one yet (by title). */
function career_vacancy_details_fill(): int
{
    if (!has_column('career_vacancies', 'description')) {
        return 0;
    }
    $n = 0;
    $set = db()->prepare("UPDATE career_vacancies SET description = ?, duties = ?, requirements = ?, nice_to_have = ?, summary = COALESCE(NULLIF(summary, ''), ?)
        WHERE LOWER(title) = ? AND (description IS NULL OR description = '')");
    foreach (CAREER_DEFAULT_VACANCIES as [$title, , $summary, $about, $duties, $reqs, $nice]) {
        $set->execute([$about, $duties, $reqs, $nice, $summary, mb_strtolower($title)]);
        $n += $set->rowCount();
    }
    return $n;
}

function career_vacancy_by_slug(string $slug): ?array
{
    if ($slug === '' || !has_tables('career_vacancies')) {
        return null;
    }
    $stmt = db()->prepare('SELECT * FROM career_vacancies WHERE slug = ? AND is_open = 1');
    $stmt->execute([$slug]);
    return $stmt->fetch() ?: null;
}

/** What every role offers — the same for everyone, from the pay line the office sets. */
function career_what_you_get(): array
{
    return array_values(array_filter([
        career_pay() !== '' ? 'Entry level: ' . career_pay() : '',
        'A permanent position once you earn it with results',
        'Training: the Momentum Academy and learning on the job from our team',
        'Real growth — your results decide how far you go, not your CV',
        'A young, fast-moving team selling vehicles across South Africa and SADC',
    ]));
}

/* ---------------------------------------------------------------- effort, leads sent in, basic pay */

/** The rule for the basic: it is earned by being active, not by being on the list. */
function career_basic_rule(): string
{
    return 'The basic is paid only to associates who are active: posting our vehicles and uploading proof of work most days, '
        . 'bringing or sending us leads, and staying in touch with our team. Our team checks your activity every month before the basic is paid.';
}

/**
 * This month's activity, as the office sees it before paying the basic.
 * Optional targets (Admin → Careers settings): career_basic_days (active days) and career_basic_leads (leads); 0 = the office decides.
 *
 * @return array{proofs: int, leads: int, successful: int, active_days: int, last: string, min_days: int, min_leads: int, on_track: ?bool}
 */
function career_activity(array $app, ?string $month = null): array
{
    $from = ($month ?? date('Y-m')) . '-01';
    $to = date('Y-m-d', strtotime($from . ' +1 month'));
    $days = [];
    $proofs = 0;
    if (has_tables('career_proofs')) {
        $stmt = db()->prepare('SELECT DATE(created_at) AS d FROM career_proofs WHERE application_id = ? AND created_at >= ? AND created_at < ?');
        $stmt->execute([(int) $app['id'], $from, $to]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $d) {
            $days[$d] = true;
            $proofs++;
        }
    }
    $stmt = db()->prepare('SELECT DATE(created_at) AS d, status FROM career_leads WHERE application_id = ? AND created_at >= ? AND created_at < ?');
    $stmt->execute([(int) $app['id'], $from, $to]);
    $leads = $stmt->fetchAll();
    foreach ($leads as $l) {
        $days[$l['d']] = true;
    }
    $minDays = (int) setting('career_basic_days', '0');
    $minLeads = (int) setting('career_basic_leads', '0');
    $active = count($days);
    $count = count($leads);
    krsort($days);
    return [
        'proofs' => $proofs, 'leads' => $count,
        'successful' => count(array_filter($leads, static fn($l) => $l['status'] === 'successful')),
        'active_days' => $active, 'last' => (string) (array_key_first($days) ?? ''),
        'min_days' => $minDays, 'min_leads' => $minLeads,
        'on_track' => $minDays || $minLeads ? ($active >= $minDays && $count >= $minLeads) : null,
    ];
}

/**
 * An associate sends us a buyer they spoke to: name and surname, cellphone and the vehicle.
 * It counts as their lead (unless somebody already brought that person) and lands in the Inbox for the team.
 * Returns '' when saved, otherwise what to tell them.
 */
function career_lead_send(array $app, array $in): string
{
    $name = trim(preg_replace('/\s+/', ' ', (string) ($in['lead_name'] ?? '')));
    $phone = trim((string) ($in['lead_phone'] ?? ''));
    $vehicleId = (int) ($in['lead_vehicle'] ?? 0);
    $vehicle = $vehicleId ? find_vehicle(null, $vehicleId) : null;
    $want = $vehicle ? vehicle_title($vehicle) : trim((string) ($in['lead_want'] ?? ''));
    $note = mb_substr(trim((string) ($in['lead_note'] ?? '')), 0, 300);
    if (count(explode(' ', $name)) < 2) {
        return 'Please give the client\'s name and surname.';
    }
    if (!valid_phone($phone)) {
        return 'Please give the client\'s cellphone number.';
    }
    if ($want === '') {
        return 'Please choose the vehicle they are interested in (or type what they are looking for).';
    }
    if (empty($in['lead_ok'])) {
        return 'Please confirm the client agreed that we may contact them.';
    }
    $who = $app['first_name'] . ' ' . $app['last_name'];
    $leadId = career_lead_record('manual', $name, $phone, '', [], mb_substr('Sent by you: ' . $want, 0, 255), $app);
    if (!$leadId) {
        return 'Thank you — that client is already on our list (they were brought in before), so they cannot be counted again.';
    }
    $data = ['name' => $name, 'phone' => $phone, 'subject' => 'Lead from ' . $who . ': ' . $want,
        'message' => 'Sent in by careers associate ' . $who . ' (code ' . $app['ref_code'] . ', +' . $app['phone'] . ").\nInterested in: " . $want
            . ($note !== '' ? "\nNote: " . $note : '') . "\nThe client agreed that we may contact them."];
    $enquiryId = create_enquiry('contact', $data, $vehicle ? (int) $vehicle['id'] : null, ['career_lead' => $leadId, 'associate' => (int) $app['id']]);
    db()->prepare('UPDATE career_leads SET enquiry_id = ? WHERE id = ?')->execute([$enquiryId, $leadId]);
    if (function_exists('mail_enquiry_admin')) {
        mail_after_response(static fn() => mail_enquiry_admin('contact', $data, $vehicle));
    }
    return '';
}

/** The ready-made message an associate sends a client, with their own code so the lead counts. */
function career_client_message(array $app): string
{
    return 'Hi! This is ' . $app['first_name'] . ' from ' . SITE_NAME . '. Here is the link to our vehicles and how to buy: ' . career_link($app)
        . "\nOr contact our team directly — call " . COMPANY_PHONE . ', WhatsApp ' . whatsapp_url('Hi ' . SITE_NAME . ', ' . $app['first_name'] . ' ' . $app['last_name']
        . ' (' . $app['ref_code'] . ') sent me.') . (company_email() !== '' ? ' or email ' . company_email() : '') . '. Tell them ' . $app['first_name'] . ' (' . $app['ref_code'] . ') sent you.';
}

/** The team member associates WhatsApp directly: setting career_contact = "Name|number". */
function career_contact(): array
{
    [$name, $phone] = array_pad(explode('|', setting('career_contact', 'Erick|065 731 9482'), 2), 2, '');
    return ['name' => trim($name), 'phone' => trim($phone)];
}
