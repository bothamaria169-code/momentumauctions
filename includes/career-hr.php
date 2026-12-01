<?php
/**
 * Careers, the necessary part: POPIA (consent, deleting data, cleaning up old applications),
 * hiring documents (ID copy, proof of address, bank letter, tax number, signed contract, a work
 * permit for candidates from outside South Africa), and commission from estimate to paid.
 */
declare(strict_types=1);

/* ---------------------------------------------------------------- POPIA */

const CAREER_KEEP_MONTHS = 6;   // declined or closed applications are deleted after this

/** What we collect and why — shown with the consent tick on the application and on the dashboard. */
function career_privacy_points(): array
{
    return [
        ['What we collect', 'Your name, contact details, country and town, your answers, your CV, screenshots you upload, your bank details, and — if you are hired — your hiring documents.'],
        ['Why', 'To review your application, run your dashboard and leads, contact you about the role, and pay you if you are hired.'],
        ['Who sees it', 'Only the ' . SITE_NAME . ' team that handles careers and payroll. We do not sell or share it, except where the law requires it.'],
        ['How long', 'If your application is declined or closed, we delete it after ' . CAREER_KEEP_MONTHS . ' months. If you are hired, we keep what employment and tax law require.'],
        ['Your rights', 'You can see and correct your details on your dashboard, and delete your application at any time before you are hired. Questions: ' . company_email() . '.'],
    ];
}

/** Deletes everything about an application: files, leads, screenshots, documents and the application itself. */
function career_delete_all(array $app): bool
{
    if ($app['status'] === 'hired') {
        return false;   // employees' records are kept for employment and tax law
    }
    $pdo = db();
    $id = (int) $app['id'];
    $files = array_filter([(string) $app['cv_path']]);
    foreach (career_proofs($id) as $pf) {
        $files[] = (string) $pf['file_path'];
        $files[] = (string) $pf['thumb_path'];
    }
    if (has_tables('career_documents')) {
        foreach (career_documents($id) as $d) {
            $files[] = (string) $d['file_path'];
        }
        $pdo->prepare('DELETE FROM career_documents WHERE application_id = ?')->execute([$id]);
    }
    foreach (array_filter($files) as $f) {
        if (str_starts_with($f, 'uploads/careers/')) {
            @unlink(APP_ROOT . '/' . $f);
        }
    }
    if (has_tables('career_proofs')) {
        $pdo->prepare('DELETE FROM career_proofs WHERE application_id = ?')->execute([$id]);
    }
    if (has_tables('career_commissions')) {
        $pdo->prepare("DELETE FROM career_commissions WHERE application_id = ? AND status <> 'paid'")->execute([$id]);
    }
    $pdo->prepare('DELETE FROM career_leads WHERE application_id = ?')->execute([$id]);
    if (has_column('career_applications', 'referred_by')) {
        $pdo->prepare('UPDATE career_applications SET referred_by = NULL WHERE referred_by = ?')->execute([$id]);
    }
    $pdo->prepare('DELETE FROM career_applications WHERE id = ?')->execute([$id]);
    return true;
}

/** Declined or closed applications older than the keep period. */
function career_old_applications(): array
{
    $stmt = db()->prepare("SELECT * FROM career_applications WHERE status IN ('rejected','closed')
        AND COALESCE(updated_at, created_at) < NOW() - INTERVAL " . CAREER_KEEP_MONTHS . " MONTH");
    $stmt->execute();
    return $stmt->fetchAll();
}

/* ---------------------------------------------------------------- hiring documents */

/** key => [label, help] — the office's contract is 'contract' (sent by the office, not listed here). */
const CAREER_DOC_KINDS = [
    'id_copy'         => ['ID or passport copy', 'A clear copy or photo of your green ID book, smart ID card (both sides) or passport.'],
    'proof_address'   => ['Proof of address', 'Not older than 3 months: a bill, bank statement or letter from your ward councillor or chief.'],
    'bank_letter'     => ['Bank confirmation letter', 'A stamped letter or the bank app\'s account confirmation, in your own name.'],
    'contract_signed' => ['Signed contract', 'Download the contract we send you, sign every page, and upload it here.'],
    'work_permit'     => ['Work permit or visa', 'For candidates who are not South African: the permit or visa that allows you to work in South Africa.'],
];

/** The documents this person must give before they start. */
function career_docs_required(array $app): array
{
    $kinds = ['id_copy', 'proof_address', 'bank_letter', 'contract_signed'];
    if (($app['country'] ?? 'ZA') !== 'ZA') {
        $kinds[] = 'work_permit';
    }
    return $kinds;
}

/** Documents — including the contract to sign — are asked for as soon as the application is approved. */
function career_docs_open(array $app): bool
{
    return in_array($app['status'], ['active', 'earned', 'interview', 'hired'], true);
}

function career_documents(int $appId): array
{
    if (!has_tables('career_documents')) {
        return [];
    }
    $stmt = db()->prepare('SELECT * FROM career_documents WHERE application_id = ? ORDER BY id DESC');
    $stmt->execute([$appId]);
    return $stmt->fetchAll();
}

/** The newest document of each kind: kind => row. */
function career_documents_latest(int $appId): array
{
    $out = [];
    foreach (career_documents($appId) as $d) {
        $out[$d['kind']] ??= $d;
    }
    return $out;
}

/** Saves a PDF or photo (up to 8 MB). Returns '' or the problem. */
function career_doc_store(array $app, array $file, string $kind, bool $fromOffice = false): string
{
    if (!$fromOffice && !array_key_exists($kind, CAREER_DOC_KINDS)) {
        return 'Choose which document this is.';
    }
    if (($file['error'] ?? 1) !== UPLOAD_ERR_OK || ($file['size'] ?? 0) > 8 * 1024 * 1024) {
        return 'The file could not be uploaded — a PDF or a photo, up to 8 MB.';
    }
    $head = (string) file_get_contents($file['tmp_name'], false, null, 0, 8);
    $ext = match (true) {
        str_starts_with($head, '%PDF-') => 'pdf',
        str_starts_with($head, "\xFF\xD8\xFF") => 'jpg',
        str_starts_with($head, "\x89PNG") => 'png',
        default => '',
    };
    if ($ext === '') {
        return 'Please upload a PDF, JPG or PNG.';
    }
    $dir = 'uploads/careers/docs/' . (int) $app['id'];
    if (!is_dir(APP_ROOT . '/' . $dir)) {
        @mkdir(APP_ROOT . '/' . $dir, 0755, true);
    }
    $relative = $dir . '/' . $kind . '-' . bin2hex(random_bytes(8)) . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], APP_ROOT . '/' . $relative)) {
        return 'The file could not be saved. Please try again.';
    }
    db()->prepare('INSERT INTO career_documents (application_id, kind, file_path, original_name, from_office, status) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([(int) $app['id'], $kind, $relative, mb_substr((string) $file['name'], 0, 190), $fromOffice ? 1 : 0, $fromOffice ? 'accepted' : 'pending']);
    if (!$fromOffice) {
        mail_career_office('Document uploaded: ' . $app['first_name'] . ' ' . $app['last_name'],
            '<p>' . e($app['first_name'] . ' ' . $app['last_name']) . ' uploaded their <strong>' . e(CAREER_DOC_KINDS[$kind][0]) . '</strong>. Check it in Admin → Careers.</p>');
    }
    return '';
}

/** The office accepts or rejects a document; a rejection tells the candidate why. */
function career_doc_decide(int $docId, string $status, string $note = ''): bool
{
    if (!in_array($status, ['accepted', 'rejected'], true)) {
        return false;
    }
    $stmt = db()->prepare('SELECT * FROM career_documents WHERE id = ?');
    $stmt->execute([$docId]);
    $doc = $stmt->fetch();
    if (!$doc) {
        return false;
    }
    db()->prepare('UPDATE career_documents SET status = ?, note = ? WHERE id = ?')->execute([$status, trim($note) ?: null, $docId]);
    if ($status === 'rejected' && ($app = career_application((int) $doc['application_id']))) {
        $label = CAREER_DOC_KINDS[$doc['kind']][0] ?? 'document';
        mail_send((string) $app['email'], $app['first_name'] . ' ' . $app['last_name'], 'Please upload your ' . mb_strtolower($label) . ' again — ' . SITE_NAME . ' Careers',
            mail_template('One document to redo', '<p>Hi ' . e($app['first_name']) . ',</p><p>We could not accept your <strong>' . e($label) . '</strong>'
                . (trim($note) !== '' ? ': ' . e($note) : '.') . '</p><p>Please upload it again on your dashboard.</p>', 'Open my documents', career_progress_url($app, 'documents')),
            ['kind' => 'career_doc']);
    }
    return true;
}

/** @return array{done: int, total: int, missing: list<string>} accepted documents plus the tax number */
function career_docs_status(array $app): array
{
    $latest = career_documents_latest((int) $app['id']);
    $missing = [];
    $done = 0;
    foreach (career_docs_required($app) as $kind) {
        if (($latest[$kind]['status'] ?? '') === 'accepted') {
            $done++;
        } else {
            $missing[] = CAREER_DOC_KINDS[$kind][0];
        }
    }
    $total = count(career_docs_required($app)) + 1;
    if (trim((string) ($app['tax_number'] ?? '')) !== '') {
        $done++;
    } else {
        $missing[] = 'Tax number';
    }
    return ['done' => $done, 'total' => $total, 'missing' => $missing];
}

/* ---------------------------------------------------------------- commission: estimate → confirmed → paid */

/** Adds new sales by this person's buyers as estimates, and keeps estimates in line with their rate. */
function career_commission_sync(array $app): void
{
    if (!has_tables('career_commissions')) {
        return;
    }
    $rate = (float) ($app['commission_rate'] ?? 8);
    $ins = db()->prepare('INSERT IGNORE INTO career_commissions (application_id, vehicle_id, vehicle, buyer, sale_price, rate, amount, sold_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    $upd = db()->prepare("UPDATE career_commissions SET rate = ?, amount = ROUND(sale_price * ? / 100, 2) WHERE application_id = ? AND status = 'estimate' AND rate <> ?");
    foreach (career_sales_raw($app) as $vehicleId => $s) {
        $ins->execute([(int) $app['id'], $vehicleId, mb_substr($s['vehicle'], 0, 190), $s['buyer'], $s['price'], $rate, round($s['price'] * $rate / 100, 2), $s['date'] ?: null]);
    }
    $upd->execute([$rate, $rate, (int) $app['id'], $rate]);
}

/** @return list<array> commission rows, newest sale first */
function career_commissions(int $appId): array
{
    if (!has_tables('career_commissions')) {
        return [];
    }
    $stmt = db()->prepare("SELECT * FROM career_commissions WHERE application_id = ? AND status <> 'cancelled' ORDER BY COALESCE(sold_at, created_at) DESC");
    $stmt->execute([$appId]);
    return $stmt->fetchAll();
}

/** Confirmed and not yet paid, per employee — the next pay run. */
function career_pay_run(): array
{
    if (!has_tables('career_commissions')) {
        return [];
    }
    return db()->query("SELECT a.id, a.first_name, a.last_name, a.bank_name, a.bank_holder, a.bank_account, a.bank_branch, a.bank_swift,
            COUNT(*) AS sales, SUM(c.amount) AS total, GROUP_CONCAT(c.id) AS ids
        FROM career_commissions c JOIN career_applications a ON a.id = c.application_id
        WHERE c.status = 'confirmed' GROUP BY a.id, a.first_name, a.last_name, a.bank_name, a.bank_holder, a.bank_account, a.bank_branch, a.bank_swift
        ORDER BY a.first_name")->fetchAll();
}

function career_commission_paid_mail(array $app, float $total, string $date, string $ref): bool
{
    $body = '<p>Hi ' . e($app['first_name']) . ',</p><p>Your commission of <strong>' . e(format_rand($total)) . '</strong> was paid on '
        . e(format_datetime($date, 'j F Y')) . ($ref !== '' ? ' (reference ' . e($ref) . ')' : '')
        . ($app['bank_account'] ? ' into your account ending ' . e(substr((string) $app['bank_account'], -4)) : '') . '.</p><p>Your statement is on your dashboard. Well done — keep the buyers coming.</p>';
    return mail_send((string) $app['email'], $app['first_name'] . ' ' . $app['last_name'], 'Commission paid: ' . format_rand($total) . ' — ' . SITE_NAME,
        mail_template('Commission paid', $body, 'See my statement', career_progress_url($app, 'sales')), ['kind' => 'career_paid']);
}

/* ---------------------------------------------------------------- the employment contract */

/**
 * The contract's wording for one person (Admin → Careers can set the signatory, basic and hours).
 * Mirrors the approved draft "Momentum Auctions — Employment Contract (Entry-Level Sales & Advertising Associate)".
 */
function career_contract_data(array $app): array
{
    $clean = static fn(string $s): string => trim(str_replace(['<', '>'], ['‹', '›'], $s));
    $name = $clean($app['first_name'] . ' ' . $app['last_name']);
    $basic = trim(setting('career_contract_basic', 'R4 800')) ?: 'R4 800';
    $hours = (int) setting('career_contract_hours', '35') ?: 35;
    $hod = $clean(setting('career_contract_hod', ''));
    $contact = career_contact();
    $start = !empty($app['approved_at']) ? date('j F Y', strtotime((string) $app['approved_at'])) : date('j F Y');
    $country = SADC_COUNTRIES[$app['country'] ?? 'ZA'] ?? '';
    return [
        'name' => $name,
        'signatory' => $hod !== '' ? $hod : '',
        'title' => 'Employment Contract',
        'subtitle' => 'Entry-Level Sales & Advertising Associate · issued ' . date('j F Y'),
        'employer' => 'This contract of employment is entered into between <b>Momentum Auctions (Pty) Ltd</b> (registration number ' . COMPANY_REG_NO . '), '
            . 'of 1 Leyland Road, Aureus, Randfontein, 1706 ("<b>the Employer</b>" or "<b>Momentum</b>"), and:',
        'employee' => [
            ['Full name and surname', $name],
            ['ID or passport number', '______________________________'],
            ['Residential address', ($app['city'] ? $clean((string) $app['city']) . ($country !== '' ? ', ' . $country : '') . ' — ' : '') . 'street address: ______________________________'],
            ['Cellphone (WhatsApp)', '+' . $clean((string) $app['phone'])],
            ['Email', $clean((string) $app['email'])],
            ['Careers code', $clean((string) $app['ref_code'])],
            ['Start date', $start],
        ],
        'sections' => [
            ['2. POSITION, REPORTING AND PROBATION', [
                '2.1 The Employee is employed as an <b>Entry-Level Sales & Advertising Associate</b> from the start date above.',
                '2.2 The Employee reports to ' . ($hod !== '' ? '<b>' . $hod . '</b>' : 'the Sales Head of Department') . '. Day-to-day contact is through the careers team on WhatsApp'
                    . ($contact['phone'] !== '' ? ' (currently ' . $clean($contact['name']) . ', ' . $clean($contact['phone']) . ')' : '') . '.',
                '2.3 The Employee may work from home anywhere in South Africa or the SADC region, and at Momentum\'s premises when asked. Momentum may move the Employee to another area of the business after consulting them.',
                '2.4 The first <b>3 months</b> are a probation period. During probation Momentum gives the Employee guidance, training through the Momentum Academy and regular feedback, and then confirms the appointment, extends probation once, or ends the contract after a fair process.',
                '2.5 An Employee who reaches the required number of successful leads is invited to interview for a permanent or more senior position. Any new position is recorded in writing.',
            ]],
            ['3. DUTIES', [
                '3.1 The Employee\'s main task is to find and bring buyers for vehicles on Momentum\'s auctions, Pre-Auction and in-house finance. This includes:',
                '- posting Momentum\'s vehicles on WhatsApp, Facebook, TikTok and other platforms, using their own careers link;',
                '- talking to people who respond, and pointing them to register and bid, Pre-Auction or apply for finance;',
                '- sending Momentum leads through their careers dashboard: the client\'s name and surname, cellphone and the vehicle they want, only with the client\'s permission;',
                '- uploading screenshots of their posts and chats as proof of work;',
                '- staying in regular contact with the careers team and attending check-ins when asked;',
                '- passing client questions and concerns to the team quickly.',
                '3.2 The Employee sends clients only to Momentum\'s official channels: their own link, the office number, the official WhatsApp line or the official email shown on their dashboard.',
                '3.3 The Employee must not:',
                '- take money, deposits or fees from any client, in cash or otherwise;',
                '- give clients any banking details. Clients pay only into the account on their official Momentum invoice, by EFT;',
                '- promise prices, discounts, approvals, availability or delivery dates. Momentum\'s office confirms these;',
                '- create fake adverts, fake reviews or misleading posts, or advertise a vehicle as anything other than it is (sold as it stands, voetstoots).',
                '3.4 The Employee follows all lawful and reasonable instructions from Momentum and may be asked to do related tasks from time to time.',
            ]],
            ['4. HOURS OF WORK', [
                '4.1 The Employee\'s ordinary hours are <b>up to ' . $hours . ' hours a week</b>, worked flexibly between Monday and Saturday at times that suit reaching buyers.',
                '4.2 Sunday work is never compulsory. It may be agreed from time to time and is paid in terms of the Basic Conditions of Employment Act.',
                '4.3 Overtime is worked only by agreement and is paid or given as time off in terms of the Act.',
            ]],
            ['5. REMUNERATION', [
                '<b>Basic salary:</b> ' . $clean($basic) . ' a month, for active service (clause 5.2), paid on the 25th of each month.',
                '<b>Commission:</b> 8% (10% where agreed) of the selling price of each vehicle sold through the Employee (clause 5.3), paid on the 25th of the month after Momentum receives full payment for the vehicle.',
                '5.1 Pay goes into a bank account in the Employee\'s own name, captured on their careers dashboard. If the 25th falls on a weekend or public holiday, pay is made on the last working day before it. The basic salary is never less than the national minimum wage for the ordinary hours worked.',
                '5.2 <b>The basic salary is paid for active service.</b> Active service means that, in the month, the Employee:',
                '- posts Momentum\'s vehicles and uploads proof of work on most working days;',
                '- brings or sends Momentum leads; and',
                '- stays in contact with the careers team.',
                'Momentum checks each Employee\'s activity on the careers dashboard before paying the basic. Days on which the Employee did no work are treated as unpaid absence, but only after the Employee has been told and given a chance to explain. Continued inactivity is handled through Momentum\'s performance and disciplinary procedure.',
                '5.3 <b>Commission</b> is earned on a vehicle when a buyer the Employee brought (through their link, a lead they sent, or a client who names them) buys it and Momentum receives full payment. The rate is 8% of the selling price, or 10% on any vehicle for which Momentum has confirmed the higher rate to the Employee in writing before the sale. If a sale is cancelled or refunded, commission on it is not paid, or is recovered from the next commission with the Employee\'s written agreement.',
                '5.4 Momentum deducts PAYE, UIF and any other deduction required by law. No other deduction is made without the Employee\'s written agreement.',
                '5.5 Any bonus is at Momentum\'s discretion and is not a condition of employment.',
            ]],
            ['6. LEAVE AND PUBLIC HOLIDAYS', [
                '6.1 The Employee is entitled to annual leave, sick leave, family responsibility leave, and maternity or parental leave as set out in the Basic Conditions of Employment Act. Leave is applied for in writing (WhatsApp or email to the careers team is fine).',
                '6.2 The Employee is paid for South Africa\'s public holidays: New Year\'s Day, Human Rights Day, Good Friday, Family Day, Freedom Day, Workers\' Day, Youth Day, National Women\'s Day, Heritage Day, Day of Reconciliation, Christmas Day and Day of Goodwill, and any other day the government declares.',
                '6.3 Work on a public holiday is by agreement only and is paid at double the normal rate for the time worked.',
            ]],
            ['7. CONDUCT, CONFIDENTIALITY AND CLIENT INFORMATION', [
                '7.1 The Employee is honest with buyers at all times. Momentum is an auction company, not a dealership: its vehicles come from liquidations and repossessions, and only what is advertised is available. No pressure selling and no false urgency.',
                '7.2 Client details (names, numbers, vehicles of interest) belong to Momentum. The Employee uses them only to help that client buy from Momentum, keeps them private, and handles them in line with the Protection of Personal Information Act (POPIA).',
                '7.3 During and after employment, the Employee does not share Momentum\'s confidential information, including client lists, prices before publication, supplier and partner details, and internal processes, unless the law or a court requires it.',
                '7.4 When employment ends, the Employee deletes or returns all client details and Momentum material they hold, and stops advertising Momentum vehicles with their link.',
                '7.5 Posts about Momentum must be accurate and respectful. Anyone who asks a client or another person for money in Momentum\'s name is reported to Momentum immediately.',
            ]],
            ['8. POLICIES, GRIEVANCES AND DISCIPLINE', [
                '8.1 The Employee follows Momentum\'s policies and code of conduct, which Momentum shares with them and may update after consultation.',
                '8.2 A grievance is raised in writing with the person in clause 2.2. If it is not resolved within 10 working days, it goes to Momentum\'s management.',
                '8.3 Discipline follows a fair procedure in line with the Labour Relations Act and its Code of Good Practice: Dismissal. The Employee is told what they are accused of and may respond, with a representative, before any decision.',
            ]],
            ['9. ENDING THE CONTRACT', [
                '9.1 Either party may end this contract by giving written notice: <b>1 week</b> if employed for 6 months or less; <b>2 weeks</b> if employed for more than 6 months but less than 1 year; <b>4 weeks</b> if employed for 1 year or more.',
                '9.2 Momentum may pay the Employee for the notice period instead of having them work it.',
                '9.3 Momentum may dismiss without notice for serious misconduct, such as taking money from clients, fraud or dishonesty, but only after a fair disciplinary process.',
                '9.4 On termination, Momentum pays all money owed: salary to the last day worked, leave pay due, and commission on sales already paid in full by the buyer.',
            ]],
            ['10. GENERAL', [
                '10.1 This contract is the whole agreement between the parties. The Employee\'s conditions are also governed by the Basic Conditions of Employment Act and other South African labour law; where this contract conflicts with the law, the law applies and the rest of the contract stands.',
                '10.2 Changes to this contract are valid only in writing and signed by both parties.',
                '10.3 If Momentum does not enforce a right at some point, it has not given that right up.',
                '10.4 A signed copy uploaded to the Employee\'s careers dashboard, or a scanned or photographed signed copy, is as valid as the original.',
                '10.5 By signing, the Employee confirms they have read and understood this contract and received a copy.',
            ]],
        ],
        'closing' => 'Please fill in your ID number and street address, initial every page, sign above and upload the signed contract on your careers dashboard under Hiring documents → Signed contract.',
    ];
}

/** The contract as PDF bytes ('' if the PDF library is missing). */
function career_contract_pdf(array $app): string
{
    return class_exists('FinanceQuotationPdf') ? (new FinanceQuotationPdf(['plans' => []]))->renderContract(career_contract_data($app)) : '';
}

/**
 * Makes this person's contract, puts it on their dashboard (Hiring documents) and emails them.
 * Returns '' when done, otherwise what went wrong.
 */
function career_contract_issue(array $app, bool $email = true): string
{
    if (!has_tables('career_documents')) {
        return 'Hiring documents are not set up yet.';
    }
    $pdf = career_contract_pdf($app);
    if ($pdf === '') {
        return 'The contract PDF could not be made.';
    }
    $dir = 'uploads/careers/docs/' . (int) $app['id'];
    if (!is_dir(APP_ROOT . '/' . $dir)) {
        @mkdir(APP_ROOT . '/' . $dir, 0755, true);
    }
    $relative = $dir . '/contract-' . bin2hex(random_bytes(8)) . '.pdf';
    if (file_put_contents(APP_ROOT . '/' . $relative, $pdf) === false) {
        return 'The contract could not be saved.';
    }
    db()->prepare('INSERT INTO career_documents (application_id, kind, file_path, original_name, from_office, status) VALUES (?, ?, ?, ?, 1, ?)')
        ->execute([(int) $app['id'], 'contract', $relative, 'Momentum employment contract - ' . $app['first_name'] . ' ' . $app['last_name'] . '.pdf', 'accepted']);
    if ($email) {
        mail_send((string) $app['email'], $app['first_name'] . ' ' . $app['last_name'], 'Your contract is ready to sign — ' . SITE_NAME,
            mail_template('Your contract', '<p>Hi ' . e($app['first_name']) . ',</p><p>Your employment contract is ready. Download it from your dashboard, '
                . 'fill in your ID number and street address, initial every page, sign it and upload the signed copy there. It is our formal agreement of employment.</p>',
                'Open my documents', career_progress_url($app, 'documents')), ['kind' => 'career_contract']);
    }
    return '';
}
