<?php
/**
 * Admin → Email templates. Every message the website sends, rendered with sample details
 * exactly as a customer or the office would receive it. Nothing here is sent.
 *
 * The wording lives in includes/mail.php (and includes/newsletter.php for the weekly
 * vehicles email); this page only shows it.
 */
require_once dirname(__DIR__) . '/config.php';
require_admin();

$lot = fetch_vehicles("v.status = 'active'", [], 'v.auction_ends_at DESC', 1)[0]
    ?? fetch_vehicles('1=1', [], 'v.id DESC', 1)[0]
    ?? ['id' => 0, 'slug' => 'sample', 'year' => 2019, 'make' => 'Toyota', 'model' => 'Hilux 2.8 GD-6',
        'stock_code' => 'BC1234', 'auction_ends_at' => date('Y-m-d H:i:s', strtotime('+3 days')),
        'current_bid' => 285000, 'starting_bid' => 250000, 'cover' => null, 'mileage' => 98000];
$price = (float) ($lot['current_bid'] ?: $lot['starting_bid'] ?: 250000);
$person = ['id' => 0, 'first_name' => 'Thabo', 'last_name' => 'Mokoena', 'email' => 'thabo@example.com',
           'phone' => '082 123 4567', 'bidder_number' => 'MA-1042', 'newsletter' => true];
$applicant = ['name' => 'Thabo Mokoena', 'email' => 'thabo@example.com'];
$quote = finance_quote($price, ['reference' => (string) ($lot['stock_code'] ?? '')]);
$soldLot = ['sold_price' => $price] + $lot;

$careerApp = ['id' => 0, 'token' => str_repeat('a', 32), 'ref_code' => 'JSAMPLE', 'first_name' => 'Tendai', 'last_name' => 'Moyo',
    'email' => 'tendai@example.com', 'phone' => '263712345678', 'country' => 'ZW', 'status' => 'active'];
$careerIntake = ['title' => date('F Y') . ' intake', 'leads_needed' => 3];
/** key => [group, label, who gets it, job that sends it] */
$templates = [
    'welcome'       => ['Bidders', 'Welcome', 'Every new registration', fn() => mail_welcome($person)],
    'approved'      => ['Bidders', 'Bidder number active', 'Bidder once the deposit is in', fn() => mail_bidder_approved($person)],
    'bid'           => ['Bidders', 'Bid placed', 'Bidder, after each bid', fn() => mail_bid_placed($person, $lot, $price)],
    'outbid'        => ['Bidders', 'Outbid', 'Previous leader', fn() => mail_outbid($person, $lot, $price + 5000)],
    'won'           => ['Bidders', 'Auction won', 'Winning bidder (deposit paid)', fn() => mail_won($person + ['deposit_paid_at' => date('Y-m-d')], $soldLot)],
    'won_unpaid'    => ['Bidders', 'Auction won — deposit not paid yet', 'Winning bidder whose registration deposit is not in', fn() => mail_won($person + ['deposit_paid_at' => null, 'bid_mode' => 'self'], $soldLot)],
    'closing'       => ['Bidders', 'Closing soon reminder', 'Watchers and outbid bidders, before the close', fn() => mail_closing_reminder($person, ['auction_ends_at' => date('Y-m-d H:i:s', strtotime('+2 hours'))] + $lot)],
    'reg_reminder'  => ['Bidders', 'Pay your registration', 'Unpaid bidders, after registering and before a lot they bid on closes', fn() => mail_registration_reminder($person)],
    'first_bid'     => ['Bidders', 'Ready when you are (no bids yet)', 'Once, 5 days after registering, if they have not bid', fn() => mail_first_bid($person, [$lot])],
    'review'        => ['Bidders', 'Review request', 'Buyer, a few days after the sale', fn() => mail_review_request($person + ['name' => 'Thabo Mokoena'], $soldLot)],
    'password'      => ['Bidders', 'Password reset', 'Anyone who forgot their password', fn() => mail_password_reset($person, absolute_url('reset-password.php') . '?t=sample')],
    'weekly'        => ['Marketing', 'Weekly vehicles newsletter', 'Everyone on the mailing list, weekly', null],
    'viewing_ok'    => ['Bidders', 'Viewing confirmed (preview or collection)', 'Bidder, when a preview is booked or a collection date approved', fn() => mail_viewing_client(['status' => 'confirmed', 'kind' => 'collect', 'visit_date' => date('Y-m-d', strtotime('next friday')), 'visit_time' => '10:00', 'mechanic' => 1, 'office_note' => '', 'slots' => [], 'user_id' => 0, 'first_name' => 'Thabo', 'last_name' => 'Mokoena', 'email' => 'thabo@example.com', 'year' => $lot['year'] ?? 2019, 'make' => $lot['make'] ?? 'Toyota', 'model' => $lot['model'] ?? 'Hilux'])],
    'enquiry_ack'   => ['Enquiries', 'Enquiry received', 'Person who filled in a form', fn() => mail_enquiry_ack($applicant)],
    'enquiry'       => ['Enquiries', 'New enquiry (office)', 'Admin address', fn() => mail_enquiry_admin('contact', $applicant + ['phone' => '082 123 4567', 'subject' => 'Viewing on Saturday', 'message' => 'Can I view this lot on Saturday?'], $lot)],
    'finance_rcv'   => ['Finance', 'Finance quotation (automatic, PDF attached)', 'Applicant', fn() => mail_finance_received($applicant, $lot, $lot ? finance_inhouse_sample($lot) : null)],
    'finance_ok'    => ['Finance', 'Finance approved — approval letter (step 3)', 'Applicant, once the start-up deposit is paid', fn() => mail_finance_approval(finance_inhouse_sample_app($lot), $lot)],
    'finance_slots' => ['Finance', 'Viewing — open slots offered', 'Applicant, when the time they asked for is taken', fn() => mail_finance_viewing_client(finance_inhouse_sample_app($lot, ['status' => 'offered', 'slots' => [[date('Y-m-d', strtotime('next tuesday')), '10:00'], [date('Y-m-d', strtotime('next wednesday')), '14:00']]]))],
    'finance_view'  => ['Finance', 'Viewing confirmed', 'Applicant, once the office approves the time', fn() => mail_finance_viewing_client(finance_inhouse_sample_app($lot, ['status' => 'confirmed', 'date' => date('Y-m-d', strtotime('next tuesday')), 'time' => '10:00']))],
    'finance_quote' => ['Finance', 'Finance quotation (worked out by hand)', 'Applicant', fn() => mail_finance_quote($applicant, $quote, $lot)],
    'finance_dep'   => ['Finance', 'Finance approval deposit', 'Applicant', fn() => mail_finance_deposit($applicant, $quote, $lot)],
    'bn_received'   => ['Pre-Auction', 'Pre-Auction request received (step 1)', 'Buyer, straight away', fn() => mail_buynow_received(buynow_sample($lot), $lot)],
    'bn_approved'   => ['Pre-Auction', 'Pre-Auction approved — commitment letter (step 2)', 'Buyer, when you approve their %', fn() => mail_buynow_decision(buynow_sample($lot, 'approved'), $lot)],
    'bn_countered'  => ['Pre-Auction', 'Pre-Auction — a % we can approve (step 2)', 'Buyer, when you suggest a %', fn() => mail_buynow_decision(buynow_sample($lot, 'countered'), $lot)],
    'bn_code'       => ['Pre-Auction', 'Buyer\'s Code letter (step 4)', 'Buyer, when the commitment is paid', fn() => mail_buynow_code(buynow_sample($lot, 'approved'), $lot, '483920')],
    'pre_ack'       => ['Payments', 'Pre-Auction request received', 'Person who asked to Pre-Auction, straight away', fn() => mail_pre_auction_ack($applicant, ['current_bid' => null, 'bid_count' => 0, 'status' => 'active', 'auction_starts_at' => date('Y-m-d H:i:s', strtotime('+2 days'))] + $lot)],
    'pre_auction'   => ['Payments', 'Pre-auction offer', 'Buyer', fn() => mail_pre_auction_offer($applicant, $lot, pre_auction_charges($price))],
    'buyer_code'    => ['Payments', 'Buyer\'s Code', 'Buyer once paid', fn() => mail_buyer_code($applicant, '483920', $lot, ['appointment' => 'Saturday 09:00'])],
    'bank_details'  => ['Payments', 'Banking details', 'Bidder, once finance approves', fn() => mail_bank_details($person)],
    'bank_request'  => ['Payments', 'Banking details requested (finance)', 'Finance address', fn() => mail_bank_request_admin($person, 'Registration deposit')],
    'invoice'       => ['Payments', 'Invoice', 'Buyer', fn() => mail_invoice(['kind' => 'pre_auction', 'invoice_number' => 'MA-' . date('Y') . '-0042', 'vehicle_summary' => vehicle_title($lot), 'total_price' => $price, 'deposit_amount' => round($price * 0.3), 'balance' => $price - round($price * 0.3), 'buyer_name' => 'Thabo Mokoena', 'buyer_email' => 'thabo@example.com', 'buyer_code' => '483920', 'expires_at' => date('Y-m-d H:i:s', strtotime('+3 days')), 'notes' => '', 'user_id' => null, 'vehicle_id' => $lot['id'] ?? null], absolute_url('invoice.php') . '?n=sample')],
    'pay_upload'    => ['Payments', 'Proof of payment uploaded (finance)', 'Finance address', fn() => mail_payment_uploaded(['kind' => 'purchase', 'amount' => $price, 'reference' => 'MA-1042'], $person)],
    'pay_ok'        => ['Payments', 'Payment accepted', 'Bidder', fn() => mail_payment_decision($person + ['user_id' => 0] + $lot, 'approved')],
    'pay_no'        => ['Payments', 'Payment not accepted', 'Bidder', fn() => mail_payment_decision($person + ['user_id' => 0] + $lot, 'rejected', 'The slip was cut off at the bottom.')],
    'career_rcv'    => ['Careers', 'Application received (under review)', 'Applicant, straight away', fn() => mail_career_received($careerApp, $careerIntake)],
    'career_in'     => ['Careers', 'Approved — your link and vehicles', 'Applicant, once approved', fn() => mail_career_welcome($careerApp, $careerIntake)],
    'career_lead'   => ['Careers', 'A successful lead', 'Applicant, each confirmed lead', fn() => mail_career_lead($careerApp, ['name' => 'Thabo Mokoena'], ['successful' => 2, 'needed' => 3])],
    'career_earned' => ['Careers', 'Interview earned', 'Applicant, at the target', fn() => mail_career_earned($careerApp, ['successful' => 3, 'needed' => 3])],
    'career_int'    => ['Careers', 'Interview booked', 'Applicant', fn() => mail_career_interview($careerApp + ['interview_at' => date('Y-m-d 10:00:00', strtotime('+3 days')), 'interview_where' => 'Centurion head office'])],
    'career_hired'  => ['Careers', 'Hired', 'Applicant', fn() => mail_career_outcome($careerApp, 'hired')],
    'career_no'     => ['Careers', 'Not this time', 'Applicant', fn() => mail_career_outcome($careerApp, 'closed')],
    'refund'        => ['Payments', 'Refund paid', 'Bidder', fn() => mail_refund_update($person + ['amount' => 10500, 'user_id' => 0], 'paid')],
];

$tplKey = input('t', 'welcome');
if (!isset($templates[$tplKey])) {
    $tplKey = 'welcome';
}
[$tplGroup, $tplLabel, $tplAudience, $tplJob] = $templates[$tplKey];

if ($tplKey === 'weekly') {
    $weekly = newsletter_weekly_lots();
    $preview = $weekly['lots'] ? [
        'subject' => newsletter_weekly_subject($weekly['total']),
        'to'      => 'Everyone on the mailing list (' . newsletter_count() . ')',
        'html'    => newsletter_email_html(newsletter_weekly_subject($weekly['total']),
            newsletter_weekly_body($weekly['lots'], $weekly['total']), 'Thabo Mokoena', str_repeat('0', 32),
            ['title' => 'On auction this week', 'button_label' => 'See every lot', 'button_url' => absolute_url('inventory.php'),
             'campaign' => 'weekly_newsletter']),
    ] : null;
} else {
    $preview = mail_preview($tplJob);
}

$admin_title = 'Email templates';
$admin_nav = 'templates';
$admin_actions = '<a class="btn btn-outline btn-sm" href="' . url('admin/email.php') . '">Email settings &amp; log</a>';
require APP_ROOT . '/includes/admin-header.php';
?>

<div class="admin-card">
    <p class="mb-0">Every email the website sends, filled in with sample details so you can see exactly what arrives.
       Nothing on this page is sent. Switch individual messages on or off under
       <a href="<?= url('admin/email.php') ?>">Admin &rarr; Email</a>; the weekly newsletter is sent from
       <a href="<?= url('admin/newsletter.php') ?>">Admin &rarr; Newsletter</a>.</p>
</div>

<div class="form-grid" style="grid-template-columns:minmax(220px,280px) 1fr;align-items:start">
    <nav class="admin-card">
        <?php $lastGroup = ''; foreach ($templates as $k => [$g, $l]): ?>
            <?php if ($g !== $lastGroup): $lastGroup = $g; ?>
                <h3 style="margin:14px 0 6px;font-size:.8rem;text-transform:uppercase;letter-spacing:1px;color:var(--muted)"><?= e($g) ?></h3>
            <?php endif; ?>
            <a href="<?= url('admin/email-templates.php', ['t' => $k]) ?>"
               style="display:block;padding:6px 10px;border-radius:6px;text-decoration:none;<?= $k === $tplKey ? 'background:var(--brand);color:#fff;font-weight:700' : 'color:inherit' ?>"><?= e($l) ?></a>
        <?php endforeach; ?>
    </nav>

    <div class="admin-card">
        <h2><?= e($tplLabel) ?></h2>
        <?php if ($preview): ?>
            <table class="table" style="margin-bottom:12px">
                <tr><td style="width:110px">Goes to</td><td><?= e($tplAudience) ?></td></tr>
                <tr><td>Subject</td><td><strong><?= e($preview['subject']) ?></strong></td></tr>
            </table>
            <iframe title="<?= e($tplLabel) ?> preview" style="width:100%;height:820px;border:1px solid var(--line);border-radius:10px;background:#f3f5f3"
                    srcdoc="<?= e($preview['html']) ?>"></iframe>
        <?php elseif ($tplKey === 'weekly'): ?>
            <p>No lots are open for bidding right now, so the weekly email would have nothing in it.</p>
        <?php else: ?>
            <p>This message is switched off under <a href="<?= url('admin/email.php') ?>">Admin &rarr; Email</a>, so the
               site does not send it. Switch it on there to see it here.</p>
        <?php endif; ?>
    </div>
</div>

<?php require APP_ROOT . '/includes/admin-footer.php'; ?>
