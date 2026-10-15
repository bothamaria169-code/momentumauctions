<?php 
session_start();
require_once __DIR__ . '/seo.php';
$isLoggedIn = isset($_SESSION['user_id']);
$userName = $_SESSION['user_name'] ?? '';
$userRole = $_SESSION['user_role'] ?? '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<?php seo_head([
    'title'       => 'Car Auction Finance South Africa | Vehicle Financing',
    'title_raw'   => true,
    'description' => 'Finance a vehicle bought at auction. See which lots qualify, what banks look for, what credit score you need and how to get pre-approved before you bid.',
    'canonical'   => 'financing.php',
    'schema'      => [seo_breadcrumbs([['name' => 'Financing', 'url' => 'financing.php']])],
]); ?>

    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
</head>
<body>
    <!-- NAVIGATION -->
    <?php include __DIR__ . '/nav.php'; ?>

    <!-- Header -->
    <div class="header">
        <h1>Financing Options</h1>
        <p>Flexible Vehicle Financing Solutions Tailored to Your Needs</p>
    </div>

    <div class="container">
        <!-- Introduction -->
        <div class="content-card">
            <h2>Finance Your Dream Vehicle</h2>
            <p>There are a number of ways to finance your car through Momentum Auctions (Pty) Ltd. The option you choose will depend on your financial goals and your lifestyle.</p>
        </div>

        <!-- In-House Finance -->
        <div class="content-card">
            <h2><i class="fas fa-handshake"></i> In-House Finance Agreement</h2>
            <p>An In-House Finance agreement offers you a financial facility to have the vehicle of your choice financed by the company directly using In-house financing over a negotiated period and at an agreed interest rates.</p>
            
            <div class="option-grid">
                <div class="option-card">
                    <div class="option-icon">
                        <i class="fas fa-money-bill-wave"></i>
                    </div>
                    <h3>Deposit</h3>
                    <p>Subject to clients with low credit score, blacklisted or under debt review. Negotiable based on price, make & model of vehicle.</p>
                </div>

                <div class="option-card">
                    <div class="option-icon">
                        <i class="fas fa-calendar-alt"></i>
                    </div>
                    <h3>Period</h3>
                    <p>Minimum 6 months to maximum 96 months financing period available to suit your budget and needs.</p>
                </div>

                <div class="option-card">
                    <div class="option-icon">
                        <i class="fas fa-percent"></i>
                    </div>
                    <h3>Interest Rate</h3>
                    <p>Market-related rates will apply. Choose between a fixed or a linked-interest rate option.</p>
                </div>

                <div class="option-card">
                    <div class="option-icon">
                        <i class="fas fa-key"></i>
                    </div>
                    <h3>Ownership</h3>
                    <p>When the vehicle is paid up, you will receive documentation from Momentum Auctions. No need to visit traffic department - we handle everything.</p>
                </div>

                <div class="option-card">
                    <div class="option-icon">
                        <i class="fas fa-file-invoice"></i>
                    </div>
                    <h3>Tax Benefits</h3>
                    <p>Should your vehicle be for business use, refer to SARS for details on travel allowances, tax rebates and tax benefits.</p>
                </div>

                <div class="option-card">
                    <div class="option-icon">
                        <i class="fas fa-check-circle"></i>
                    </div>
                    <h3>Settlement</h3>
                    <p>Early-settlement option available. No penalty on small and intermediate agreements.</p>
                </div>
            </div>
        </div>

        <!-- Balloon Payment -->
        <div class="content-card">
            <h2><i class="fas fa-chart-line"></i> Balloon Payment Option</h2>
            <p>The balloon payment option offers the benefit of reduced monthly repayments, with a lump sum repayment (referred to as the balloon payment) at the end of the agreement period.</p>
            
            <div class="highlight-box">
                <p><strong>Maximum balloon facility:</strong> 35% (subject to year, make, model and finance period). Terms and conditions apply.</p>
            </div>

            <h3>At the End of the Agreement Period</h3>
            <p>You have the following options:</p>
            <ul>
                <li><strong>Refinance:</strong> Apply to refinance the balloon payment amount for a further period. Terms and conditions will apply.</li>
                <li><strong>Sell:</strong> Sell the vehicle and settle the balloon payment from the proceeds.</li>
                <li><strong>Pay:</strong> Pay the full balloon payment amount and take ownership of the vehicle.</li>
            </ul>
        </div>

        <!-- Rate Payment Options -->
        <div class="content-card">
            <h2><i class="fas fa-sliders-h"></i> Rate Payment Options</h2>
            <p>Momentum Auctions (Pty) Ltd offers you the flexibility to select from one of two rate options:</p>

            <div class="option-grid" style="grid-template-columns: repeat(auto-fit, minmax(350px, 1fr));">
                <div class="option-card">
                    <h3><i class="fas fa-sync-alt"></i> Linked-Rate Option</h3>
                    <p>The linked-rate option provides you with the potential benefits of fluctuating interest rates.</p>
                    <ul>
                        <li>If interest rates <strong>increase</strong>, your repayments will increase accordingly</li>
                        <li>If interest rates <strong>decrease</strong>, you benefit from lower repayments</li>
                        <li>Your rate adjusts with market conditions</li>
                    </ul>
                </div>

                <div class="option-card">
                    <h3><i class="fas fa-lock"></i> Fixed-Rate Option</h3>
                    <p>The fixed-rate option provides you with peace of mind in terms of fluctuating interest rates.</p>
                    <ul>
                        <li>Your interest rate remains <strong>constant</strong> throughout the agreement</li>
                        <li>Repayments stay the same regardless of market changes</li>
                        <li>Easier to budget with predictable monthly payments</li>
                    </ul>
                </div>
            </div>
        </div>

        <!-- Credit Score Guide -->
        <div class="content-card">
            <h2><i class="fas fa-chart-bar"></i> Credit Score Guidelines</h2>
            <div class="highlight-box">
                <h3>Credit Rating Requirements</h3>
                <p><strong>Score between 760 and 899:</strong> You are rated as "very good" and likely to receive better than average interest rates from finance houses with zero deposit.</p>
            </div>
            <p><strong>Note:</strong> Different types of vehicles are classified as category (A) and category (B). Some are available for finance, although not from a zero slate.</p>
        </div>

        <!-- CTA -->
        <div class="content-card" style="text-align: center; background: linear-gradient(135deg, #c8102e 0%, #a00d25 100%); color: white;">
            <h2 style="color: white; border-bottom: none;">Ready to Finance Your Vehicle?</h2>
            <p style="color: rgba(255,255,255,0.9); font-size: 18px;">Contact us today to discuss your financing options</p>
            <a href="contact.php" class="btn btn-secondary" style="background: white; color: #c8102e; margin-top: 20px;">
                <i class="fas fa-phone"></i> Contact Us Now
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
