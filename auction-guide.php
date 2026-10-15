<?php
session_start();
require_once __DIR__ . '/seo.php';
require_once __DIR__ . '/config.php';   // regFee() / regFeeLabel()
$isLoggedIn = isset($_SESSION['user_id']);
$userName = $_SESSION['user_name'] ?? '';
$userRole = $_SESSION['user_role'] ?? '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<?php seo_head([
    'title'       => 'How to Buy a Car at Auction in South Africa | Guide',
    'title_raw'   => true,
    'description' => 'Step by step: how to buy a car at auction in South Africa. Registering, setting a maximum bid, what voetstoots means, fees and collection.',
    'canonical'   => 'auction-guide.php',
    'schema'      => [seo_breadcrumbs([['name' => 'Auction Guide', 'url' => 'auction-guide.php']])],
]); ?>

    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
</head>
<body>
    <!-- NAVIGATION -->
    <?php include __DIR__ . '/nav.php'; ?>

    <!-- Header -->
    <div class="header">
        <h1>Auction Guide</h1>
        <p>Everything you need to know about bidding at our auctions</p>
    </div>

    <div class="container">
        <!-- General Information -->
        <div class="guide-card">
            <h2><i class="fas fa-info-circle"></i> General Information</h2>
            <ul>
                <li>The final catalogue at the auction is subject to change. The list should be used as a guide only.</li>
                <li>Momentum Auctions (Pty) Ltd reserves the right to remove a vehicle from the catalogue without notice.</li>
                <li>The Auction Guide contains detailed information about bidding at an auction.</li>
            </ul>
        </div>

        <!-- Registration Deposit -->
        <div class="guide-card">
            <h2><i class="fas fa-money-check-alt"></i> Registration Deposit</h2>
            <div class="highlight-box">
                <p style="font-size: 20px; font-weight: 600; color: #c8102e; margin-bottom: 10px;">
                    <?= regFeeLabel() ?> once-off registration deposit
                </p>
                <p>Pay this once and you're a verified bidder — free to bid on <strong>any</strong> vehicle across our auctions. No need to pay again for additional vehicles.</p>
            </div>

            <h3>Payment of the Deposit</h3>
            <div class="warning-box">
                <p><strong>NO CASH OR PRIVATE/COMPANY CHEQUES are accepted on our premises for payment.</strong></p>
            </div>
            
            <ul>
                <li><strong>CHEQUES</strong> are NOT accepted.</li>
                <li><strong>CASH</strong> is NOT accepted on our premises</li>
                <li><strong>ELECTRONIC TRANSFERS</strong> – must reflect in Momentum Auctions (Pty) Ltd bank account on the day of the auction.</li>
                <li><strong>CREDIT OR DEBIT CARD PAYMENTS</strong> are accepted (For registration deposit of <?= regFeeLabel() ?> only) and not for payment of the balance of the vehicle.</li>
            </ul>

            <h3>Payment of the Balance of the Vehicle</h3>
            <ul>
                <li><strong>CHEQUES</strong> are NOT accepted.</li>
                <li><strong>ELECTRONIC TRANSFERS</strong> – must reflect in Momentum Auctions (Pty) Ltd bank account before any vehicles will be released.</li>
                <li><strong>Bank Deposits</strong> - must reflect in Momentum Auctions (Pty) Ltd bank account before any vehicles will be released.</li>
            </ul>
        </div>

        <!-- Refunds -->
        <div class="guide-card">
            <h2><i class="fas fa-undo"></i> Should Your Bids Not Be Successful</h2>
            <ul>
                <li>EFT refunds will be refunded after 7 working days</li>
                <li>Credit card refunds are done immediately after the auction – which will reflect after 7 to 10 working days</li>
            </ul>
        </div>

        <!-- FICA Documents -->
        <div class="guide-card">
            <h2><i class="fas fa-file-alt"></i> Compulsory FICA Documents</h2>
            <ul>
                <li>All individuals are required to submit specific documentation participating in an auction.</li>
                <li>The documentation required is detailed once you've registered.</li>
                <li>Only ORIGINAL OR CERTIFIED COPIES of the document will be accepted.</li>
            </ul>
        </div>

        <!-- Bidding Costs -->
        <div class="guide-card">
            <h2><i class="fas fa-gavel"></i> Bidding on an Auction</h2>
            <ul>
                <li>All bids EXCLUDE an ADMIN FEE OF R2,500.00 (excluding VAT)</li>
                <li>All bids EXCLUDE 15% VAT</li>
                <li>NO buyers commission is payable on cars purchased on auction</li>
            </ul>

            <?php
            // Worked example — derived so the figures always agree with
            // the current registration deposit.
            $exHammer   = 60000.00;
            $exAdminFee = 2600.00;
            $exVat      = ($exHammer + $exAdminFee) * 0.15;
            $exTotal    = $exHammer + $exAdminFee + $exVat;
            $exDeposit  = regFee();
            $exOwing    = $exTotal - $exDeposit;
            ?>
            <div class="example-box">
                <h4>Example Calculation:</h4>
                <div class="calculation">
                    <div class="calculation-row">
                        <span>Hammer Price:</span>
                        <span>R<?= number_format($exHammer, 2) ?></span>
                    </div>
                    <div class="calculation-row">
                        <span>Plus: Admin Fee:</span>
                        <span>R<?= number_format($exAdminFee, 2) ?></span>
                    </div>
                    <div class="calculation-row">
                        <span>Plus: VAT (15%):</span>
                        <span>R<?= number_format($exVat, 2) ?></span>
                    </div>
                    <div class="calculation-row">
                        <span>Total:</span>
                        <span>R<?= number_format($exTotal, 2) ?></span>
                    </div>
                    <div class="calculation-row">
                        <span>Less: Deposit:</span>
                        <span>(R<?= number_format($exDeposit, 2) ?>)</span>
                    </div>
                    <div class="calculation-row">
                        <span>Amount Owing:</span>
                        <span>R<?= number_format($exOwing, 2) ?></span>
                    </div>
                </div>
            </div>
        </div>

        <!-- Process After Auction -->
        <div class="guide-card">
            <h2><i class="fas fa-clipboard-check"></i> Process After Auction</h2>
            <ul>
                <li>You will receive your invoice via email after the auction — no need to collect it</li>
                <li>EFT Payments must reflect as CLEARED IN Momentum Auctions (Pty) Ltd BANK ACCOUNT before releasing of any vehicles will take place</li>
                <li>No credit or debit card payments can be done for the balance of the vehicle</li>
                <li>No cash accepted on-premises</li>
            </ul>
        </div>

        <!-- Terms and Conditions -->
        <div class="guide-card">
            <h2><i class="fas fa-file-contract"></i> Terms and Conditions</h2>
            <ul>
                <li>Please note the last day of payment is as per Pro Forma Invoice received</li>
                <li>Ensure all documents have been submitted upon collection of the vehicle</li>
                <li>The vehicle can only be collected once payment has cleared in Momentum Auctions (Pty) Ltd bank account and once storage has been settled, should there be any storage charges.</li>
                <li>Vehicles are sold as-is with no duty to repair</li>
                <li>No cancellations are allowed or accepted</li>
                <li>Should the client buy more than one vehicle, he has to pay for all the vehicles</li>
                <li>The client has 21 days to register the vehicle in his/her name</li>
                <li>Momentum Auctions (Pty) Ltd will do notification of change of ownership</li>
                <li>Please be advised that the description and mileage is purely an indication and should be used as a guide only</li>
                <li>You are responsible for validating the correct description & mileage.</li>
                <li>Please note that the year of manufacture is unknown.</li>
                <li>Due to the nature in which the vehicle was received the Odometer reading cannot be guaranteed.</li>
                <li>The retail price is not guaranteed.</li>
                <li>The Engine number, Chassis / VIN number and Registration number can be found on the License disc. Where no License disc is available the information can be obtained from the Registration Office.</li>
            </ul>

            <div class="warning-box">
                <p><strong>Failure to make the deadline and failure to pay for the vehicle will result in:</strong></p>
                <ul style="margin-top: 10px;">
                    <li>The sale being cancelled</li>
                    <li>Deposit of <?= regFeeLabel() ?> being forfeited</li>
                    <li>Being banned from the Auction Centre</li>
                    <li>You will be liable to pay 10% of the purchase price</li>
                    <li>Momentum Auctions (Pty) Ltd will not entertain any claims for FAULTS AFTER THE SALE.</li>
                </ul>
            </div>
        </div>

        <!-- CTA -->
        <div class="guide-card" style="text-align: center; background: linear-gradient(135deg, #c8102e 0%, #a00d25 100%); color: white;">
            <h2 style="color: white; border-bottom: 3px solid white;">Ready to Start Bidding?</h2>
            <p style="color: white; font-size: 18px; margin: 20px 0;">Register now and start bidding on premium vehicles at unbeatable prices!</p>
            <a href="register.php" class="btn btn-secondary" style="background: white; color: #c8102e; font-size: 18px; padding: 15px 40px;">
                <i class="fas fa-user-plus"></i> Register Now
            </a>
        </div>
    </div>

    <!-- Footer -->
        <?php require 'footer.php'; ?>

    <script>
        function toggleMenu() {
            const navLinks = document.getElementById('navLinks');
            navLinks.classList.toggle('active');
        }

        function toggleDropdown(event) {
            if (window.innerWidth <= 768) {
                event.stopPropagation();
                const dropdown = event.currentTarget;
                dropdown.classList.toggle('active');
            }
        }

        document.addEventListener('click', function(event) {
            const navLinks = document.getElementById('navLinks');
            if (!event.target.closest('.nav-container')) {
                navLinks.classList.remove('active');
            }
        });
    </script>
</body>
</html>