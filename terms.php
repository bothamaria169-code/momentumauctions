<?php
require_once __DIR__ . '/config.php';

// The fees and deadlines come from Admin → Fees & terms (includes/auction-terms.php).
$adminFee = admin_fee();
$premium = buyers_premium_rate();
$paymentHours = auction_term_int('payment_hours');
$collectionDays = auction_term_int('collection_days');
$storage = auction_term('storage_per_day');
$refundDays = auction_term_int('deposit_refund_days');
$vat = (int) round(VAT_RATE * 100);

$page_title = 'Terms & conditions';
$page_description = 'Auction terms and conditions for ' . SITE_NAME . ': registration deposit, bidding, pre-auction reservations, in-house finance, fees, payment and collection.';
require __DIR__ . '/includes/header.php';
?>

<section class="page-banner">
    <div class="container">
        <div class="crumbs"><a href="<?= url('index.php') ?>">Home</a><span>Terms &amp; conditions</span></div>
        <h1>Auction terms &amp; conditions</h1>
        <p>Please read these terms before registering, bidding or reserving a vehicle.</p>
    </div>
</section>

<section class="section">
    <div class="container legal">
        <?php if (is_admin()): ?>
            <div class="flash flash-info"><i class="fa-solid fa-circle-info"></i><span>Staff note: rewritten on 23 October 2026 to match how the site works, with the fees from
                <a href="<?= url('admin/fees.php') ?>">Fees &amp; terms</a>. Send this version to your lawyer before relying on it. Only admins see this note.</span></div>
        <?php endif; ?>

        <h2>1. About these terms</h2>
        <p>This website is operated by <?= e(COMPANY_LEGAL_NAME) ?> (registration no. <?= e(COMPANY_REG_NO) ?>, SARS tax no. <?= e(COMPANY_TAX_NO) ?>),
           trading as <?= e(SITE_NAME) ?> ("we", "us"). These terms apply when you register as a bidder, place a bid, reserve a vehicle
           through pre-auction, or apply for in-house finance. By doing any of these you agree to them. Nothing in these terms takes away
           the rights you have under the Consumer Protection Act, 2008.</p>

        <h2 id="registration">2. Registration and your bidder number</h2>
        <p>Register with your own, accurate details. South African buyers give their ID number; buyers from other SADC countries give their
           passport number. You are responsible for every bid placed from your account, so keep your password to yourself. We may suspend an
           account that gives false details or misuses the site.</p>
        <p>Your bidder number becomes active once your registration deposit is paid. Bids placed before then are shown on the lot, but only
           bids from bidders with a paid registration count when a lot closes.</p>

        <h2 id="deposit">3. Registration deposit</h2>
        <p>The registration deposit is <?= e(registration_deposit_range()) ?>, paid once.</p>
        <ul>
            <li><strong>If you do not win a lot,</strong> the deposit is refundable in full. Ask for it under <em>My account → Refunds</em> and we pay it
                back within <?= $refundDays ?> working days, into the account it came from.</li>
            <li><strong>If you win,</strong> the deposit is taken off the amount on your invoice.</li>
            <li><strong>If you win and do not pay</strong> within the time in section 10, the sale may be cancelled and the deposit kept to cover our
                costs and the cost of offering the lot again.</li>
        </ul>

        <h2 id="bidding">4. Bidding</h2>
        <p>A bid is a binding offer to buy the lot at the amount bid, plus the fees in section 9. It cannot be withdrawn. Each bid must be at least
           the asking bid shown on the lot. Bids go up in steps of R2 500 on cars and bakkies, and R5 000 on trucks,
           trailers, plant and farm equipment, at every price.</p>
        <p>Every lot closes at the time shown. A bid in the last <?= (int) (ANTI_SNIPE_SECONDS / 60) ?> minutes extends that lot by another
           <?= (int) (ANTI_SNIPE_SECONDS / 60) ?> minutes, so nobody can win by bidding in the final second. Our system clock is the official record
           of bid times. We may cancel a bid that was clearly placed in error, or after a technical fault, and will tell the bidder if we do.</p>
        <p>Other bidders appear in a lot's bid history as "Bidder A", "Bidder B" and so on. Names and bidder numbers are never shown to the public.</p>

        <h2 id="assisted">5. Bidding through our office</h2>
        <p>Customers who cannot bid online, such as elderly or disabled buyers, can phone us, and our staff will bid for them on their instruction.
           These bids are treated exactly like online bids, and the customer is bound by them in the same way.</p>

        <h2 id="reserve">6. Reserve prices</h2>
        <p>A lot may have a confidential reserve price. If the highest bid meets the reserve when the lot closes, the lot is sold to that bidder.
           If it closes below the reserve, we may offer it to the highest bidder at that bid, subject to the seller's approval.</p>

        <h2 id="pre-auction">7. Pre-auction reservations</h2>
        <p>A lot that has not received a bid can be reserved at its opening bid, with no bidding. You do not need a bidder account or a
           registration deposit.</p>
        <ul>
            <li>You choose the commitment you want to pay up front, between <?= e(implode('% and ', buynow_range())) ?>% of the price. We approve it, or suggest a percentage we can approve, and confirm it in a commitment letter.</li>
            <li>The commitment is not an extra or hidden cost: it is deducted from the price. Pay it only into the account on your official invoice.</li>
            <li>Once your reservation payment clears, the vehicle is withdrawn from the auction and nobody else can buy, bid on or reserve it.
                We send a six-digit Buyer's Code to your phone. With it we book your inspection and supervised test drive at our head office, <?= e(COMPANY_HEAD_OFFICE) ?>, or deliver the vehicle and you test drive it on delivery — not at the auction warehouse.
                No Buyer's Code, no entry: Pre-Auction viewings are by appointment only, with no walk-ins.</li>
            <li>If you are not happy after the test drive, you can switch to the back-up vehicle you nominated, or withdraw.
                <?= ($wFee = buynow_withdrawal_fee()) > 0 ? 'If you withdraw, we keep a charge of ' . e(format_rand($wFee)) . ' and refund the rest of your reservation.' : 'If you withdraw, we refund your reservation.' ?></li>
            <li>The balance is due before the vehicle is released, within the time in section 10.</li>
        </ul>
        <p>Once a lot receives its first bid, it can only be bought on auction.</p>

        <h2 id="finance">8. In-house finance</h2>
        <p>Lots that have not received a bid can also be bought on our in-house finance, with no credit or ITC checks. The deposit, repayment
           term (6 to 48 months for standard vehicles, up to 72 months for trucks, machinery and plant) and instalments are set out in a separate
           written finance agreement. Where that agreement differs from these terms, the finance agreement applies.</p>

        <h2 id="fees">9. Fees and your invoice</h2>
        <p>Your invoice is made up of:</p>
        <ul>
            <li>the winning bid, or the pre-auction price;</li>
            <?php if ($premium > 0): ?>
                <li>a buyer's premium of <?= e(buyers_premium_label()) ?> of the winning bid;</li>
            <?php endif; ?>
            <?php if ($adminFee > 0): ?>
                <li>an admin and documentation fee of <?= e(format_rand($adminFee)) ?> per vehicle;</li>
            <?php endif; ?>
            <li>VAT at <?= $vat ?>% where it applies.</li>
        </ul>
        <p>Licensing, registration, roadworthy certificates and fuel are not included unless your invoice says so. The auction calculator on each
           lot page shows the estimated total before you bid.</p>

        <h2 id="payment">10. Payment</h2>
        <p>We send your invoice and our banking details after the sale. Pay the full amount by EFT within <?= e(payment_window_label()) ?> of the lot closing
           (or of your quote, for pre-auction balances), and upload your proof of payment on the invoice page or send it to
           <a class="view-all" href="mailto:<?= e(COMPANY_EMAIL_FINANCE) ?>"><?= e(COMPANY_EMAIL_FINANCE) ?></a>. Only use banking details that come from
           us through the website or from our finance team. If you are unsure, phone us before paying. A vehicle is released only once the payment
           has cleared in our account.</p>
        <p>If payment is not made in time, we may cancel the sale and offer the lot again, and section 3 applies to your registration deposit.</p>

        <h2 id="collection">11. Collection and delivery</h2>
        <p>Collect your vehicle from our auction warehouse at <?= e(COMPANY_ADDRESS) ?> within <?= $collectionDays ?> days of payment clearing. Bring your ID or
           passport. If someone else is collecting, they need your signed letter of authority and a copy of your ID.</p>
        <?php if ($storage > 0): ?>
            <p>After <?= $collectionDays ?> days, storage is charged at <?= e(format_rand($storage)) ?> per day plus VAT, and must be paid before the vehicle is
               released. The vehicle stays at the buyer's risk once it is paid for.</p>
        <?php endif; ?>
        <p>Delivery anywhere in South Africa is free. We deliver to other SADC countries at a cost we quote per vehicle; cross-border paperwork,
           duties and taxes are the buyer's responsibility.</p>

        <h2 id="condition">12. Vehicle information and condition</h2>
        <p>Descriptions, photos, mileage and specifications are given in good faith from the information we have. Vehicles are used and are sold
           in the condition they are in on the day of the sale. We encourage every buyer to view the vehicle and test drive it at our auction
           warehouse before bidding (<?= e(VIEWING_DAY_LABEL) ?>), and to confirm any detail that matters to them with our team. This does not limit
           your rights under the Consumer Protection Act.</p>

        <h2 id="privacy">13. Privacy</h2>
        <p>We use your personal information to run your account, process bids, reservations, finance applications and payments, and contact you
           about them, in line with the Protection of Personal Information Act (POPIA). Our <a class="view-all" href="<?= url('privacy.php') ?>">privacy
           policy</a> explains what we keep and how to ask us to delete it.</p>

        <h2>14. General</h2>
        <p>We may update these terms. The version on this page when you place a bid or make a reservation is the one that applies to that sale.
           These terms are governed by the law of the Republic of South Africa.</p>

        <h2>15. Contact</h2>
        <p><?= e(COMPANY_LEGAL_NAME) ?> · <?= e(COMPANY_REGISTRATION) ?> · <?= e(COMPANY_ADDRESS) ?> · <?= e(COMPANY_PHONE_LINES) ?> · <a class="view-all" href="mailto:<?= e(company_email()) ?>"><?= e(company_email()) ?></a></p>
    </div>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
