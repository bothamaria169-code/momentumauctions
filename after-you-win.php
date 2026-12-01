<?php
/**
 * "After you win" — the auction winner's guide: what happens, when to pay, documents, collection
 * or delivery, what to know before bidding, and the South African laws behind each step.
 * Fees and deadlines come from Admin → Fees & terms, like the terms page.
 */
require_once __DIR__ . '/config.php';

$adminFee = admin_fee();
$premium = buyers_premium_rate();
$collectionDays = auction_term_int('collection_days');
$storage = auction_term('storage_per_day');
$vat = (int) round(VAT_RATE * 100);

$page_title = 'After you win — what happens next';
$page_description = 'What happens after you win a vehicle on ' . SITE_NAME . ': your invoice, paying by EFT, the documents you need, collection or delivery, and the laws that protect you.';
require __DIR__ . '/includes/header.php';
?>

<section class="page-banner">
    <div class="container">
        <div class="crumbs"><a href="<?= url('index.php') ?>">Home</a><a href="<?= url('how-it-works.php') ?>">How to bid</a><span>After you win</span></div>
        <h1>You won — what happens next</h1>
        <p>Six simple steps from the fall of the hammer to driving away, and the laws that guide each one.</p>
    </div>
</section>

<section class="section">
    <div class="container legal">

        <h2 id="steps">1. From winning bid to driving away</h2>
        <ol>
            <li><strong>You win.</strong> When the lot closes with your bid on top, we email you "You won" with the price and the full cost.
                If the lot had a reserve that was not met, your bid goes to the seller for approval first and we tell you the outcome.
                Your winning bid is a binding sale.</li>
            <li><strong>Confirm within <?= WIN_CONFIRM_DAYS ?> days.</strong> Open the link in the email (or My account → Won), confirm that we should go
                ahead with your invoice and choose the day you will come for the vehicle.</li>
            <li><strong>Your invoice.</strong> We email your invoice with the vehicle price<?= $premium > 0 ? ', buyer\'s premium of ' . e(buyers_premium_label()) : '' ?><?= $adminFee > 0 ? ', the ' . e(format_rand($adminFee)) . ' admin and documentation fee' : '' ?>,
                VAT at <?= $vat ?>% where it applies, the total due, our banking details and your payment reference. Our office checks every invoice before it is sent.</li>
            <li><strong>Pay the full amount by EFT within <?= e(payment_window_label()) ?></strong> of the auction closing, into the account on your official invoice only,
                and upload your proof of payment on the invoice page. We do not accept cash.</li>
            <li><strong>Payment clears, vehicle released.</strong> Once the money reflects in our account and your documents are in order, we release the vehicle.
                A proof of payment on its own does not release a vehicle.</li>
            <li><strong>Collect or receive it.</strong> Collect at <?= e(COMPANY_ADDRESS) ?> within <?= $collectionDays ?> days of payment clearing, or ask for delivery:
                free anywhere in South Africa (to your home, workplace or nearest police station), or to SADC countries and border posts at the price our office confirms.
                We help you with the change of ownership paperwork (see section 5).</li>
        </ol>

        <h2 id="payment">2. Paying — the rules that keep you safe</h2>
        <ul>
            <li>Pay the <strong>full invoice amount</strong>, by EFT only, within <?= e(payment_window_label()) ?>. Use the reference on your invoice.</li>
            <li>Only pay into the account on your <strong>official Momentum invoice</strong>. Our staff and sales associates never ask you to pay into any other account,
                and never take cash. If anything looks different, phone <?= e(COMPANY_PHONE) ?> before you pay.</li>
            <li>Late payment: if the invoice is not paid in time, the sale may be cancelled, the lot offered again and your registration deposit applied as set out in
                our <a class="view-all" href="<?= url('terms.php') ?>#payment">terms</a>.</li>
            <li>Buying from outside South Africa? Pay by EFT from your own bank; an international transfer can take a few days to reflect, so send your proof of payment.</li>
        </ul>

        <h2 id="documents">3. Documents to have ready</h2>
        <ul>
            <li>Your South African ID, or passport for buyers from other countries.</li>
            <li>Proof of residential address, not older than 3 months.</li>
            <li>Your cellphone number and email address.</li>
            <li>Buying for a company: the company registration documents and a resolution or letter authorising you to buy for it.</li>
        </ul>
        <p class="help">We ask for these to confirm who you are before a vehicle is released (FICA) and to register the vehicle in your name (see section 6).</p>

        <h2 id="collection">4. On collection day</h2>
        <ul>
            <li>Bring your original ID, passport or driver's licence. The vehicle is released only to you, or to someone with your signed letter of authority and a copy of your ID.</li>
            <li>Check the vehicle and sign the delivery (release) note.</li>
            <li>Collect within <?= $collectionDays ?> days of payment clearing.<?= $storage > 0 ? ' After that, storage is ' . e(format_rand($storage)) . ' a day plus VAT, payable before release.' : '' ?>
                Once paid for, the vehicle is at your risk.</li>
            <li>Arrange your own insurance from the moment you collect, and bring trade plates or arrange towing if the vehicle is not licensed or roadworthy.</li>
        </ul>

        <h2 id="papers">5. Registration and change of ownership</h2>
        <p>The vehicle must be registered in your name. The seller notifies the change of ownership and you, as the new owner, register the vehicle at a
           registering authority (licensing department) within 21 days. Licensing, registration and roadworthy costs are for your account unless your invoice says otherwise.
           Our office gives you the documents you need and helps with the process — ask us for the details on your vehicle.</p>

        <h2 id="before">6. Know this before you bid</h2>
        <ul>
            <li>Vehicles are <strong>sold voetstoots</strong> (as they stand), and many come from liquidations and repossessions. Inspect before you bid:
                come to the viewing for registered bidders (<?= e(viewing_day_name()) ?>, <?= e(VIEWING_HOURS) ?>) and bring a mechanic if you like.</li>
            <li>Read the DEKRA grade and the description on each lot. Full DEKRA reports and VINs are shown in person, never sent by WhatsApp.</li>
            <li>Use the cost calculator on the lot page: it adds the fees and VAT so you know the full price before you bid.</li>
            <li>Your accepted bid is a binding contract. Only bid what you can pay within <?= e(payment_window_label()) ?>.</li>
        </ul>

        <h2 id="laws">7. The laws that guide your purchase</h2>
        <ul>
            <li><strong>Consumer Protection Act, 2008 (section 45 and its auction regulations)</strong> — sets the rules for auctions: the rules of the auction must be
                available before it starts, a sale is complete when the auctioneer announces it (the fall of the hammer or the lot closing online), and any reserve
                price must be disclosed as such. Nothing in our terms takes away your rights under this Act.</li>
            <li><strong>Financial Intelligence Centre Act, 2001 (FICA)</strong> — requires us to identify and verify every buyer, which is why we ask for your ID and proof of address.</li>
            <li><strong>Protection of Personal Information Act, 2013 (POPIA)</strong> — governs how we keep and use your personal details; read our
                <a class="view-all" href="<?= url('privacy.php') ?>">privacy policy</a>.</li>
            <li><strong>National Road Traffic Act, 1996 and its regulations</strong> — covers registering the vehicle in your name, licensing and roadworthiness.</li>
            <li><strong>Electronic Communications and Transactions Act, 2002 (ECTA)</strong> — online bids and electronic invoices and signatures are valid and binding.</li>
            <li><strong>Value-Added Tax Act, 1991</strong> — VAT at <?= $vat ?>% is added where it applies and shown on your invoice.</li>
        </ul>
        <p class="help">This page is a plain-language guide. Our <a class="view-all" href="<?= url('terms.php') ?>">terms and conditions</a> are the full agreement; the law
           always applies over anything on this page.</p>

        <p class="mt-2"><a class="btn btn-brand" href="<?= url('auctions.php') ?>"><i class="fa-solid fa-gavel"></i> See the live auctions</a>
           <a class="btn btn-outline" href="<?= url('how-it-works.php') ?>">How to bid</a></p>
    </div>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
