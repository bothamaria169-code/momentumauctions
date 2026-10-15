<?php session_start(); 
require_once __DIR__ . '/seo.php';
$isLoggedIn = isset($_SESSION['user_id']);
$userName = $_SESSION['user_name'] ?? '';
$userRole = $_SESSION['user_role'] ?? '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<?php seo_head([
    'title'       => 'Pre-Auction Car Deals | Buy Before the Bidding Starts',
    'title_raw'   => true,
    'description' => 'Secure a vehicle at the settlement balance before it reaches the auction floor. No bidding, no hidden costs — pre-auction deals across South Africa.',
    'canonical'   => 'preauction.php',
    'schema'      => [seo_breadcrumbs([['name' => 'Pre-Auction Deals', 'url' => 'preauction.php']])],
]); ?>

    <!-- Primary Meta Tags -->
    
    <!-- Open Graph / Facebook -->
    
    <!-- Twitter -->
    
    <!-- Canonical URL -->
    
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
</head>
<body>
    <!-- Navigation -->
    <?php include __DIR__ . '/nav.php'; ?>

    <!-- Header -->
    <div class="header">
        <h1>Pre-Auction Cash Deals</h1>
        <p>Get Your Vehicle Before the Auction - No Hidden Costs</p>
    </div>

    <div class="container">
        <!-- Main Description -->
        <div class="content-card">
            <h2>PRE-AUCTION CASH DEAL</h2>
            <p>This purchase is only valid within <strong>07 – 21 days prior to the vehicles auction date</strong>. It is a great deal with no additional or hidden cost. The vehicle needs to be dispatched and stretched out from the auction list.</p>
            
            <p>Due to the fact that we do not buy nor stock these vehicles, we are given vehicles by financial institutions as liquidated, insolvency or Impounded. We have to classify you as the potential buyer without having to bid or having to pay more on the vehicle.</p>
        </div>

        <!-- Process Steps -->
        <div class="content-card">
            <h2>How It Works</h2>
            <div class="steps-grid">
                <div class="step-card">
                    <div class="step-number">1</div>
                    <h3>Provide Your Details</h3>
                    <p>If you are willing to proceed with purchasing the vehicle out of auction, we will require the following details:</p>
                    <ul>
                        <li>Name & Surname</li>
                        <li>ID Number / Passport Number</li>
                        <li>Email address</li>
                        <li>Physical address</li>
                        <li>Mobile Number to receive buyer's code</li>
                        <li>Alternative Number</li>
                    </ul>
                </div>

                <div class="step-card">
                    <div class="step-number">2</div>
                    <h3>Legal Documentation</h3>
                    <p>Our finance and legal department will draft a legal binding document with the vehicle's details, Company details & Client details referred to as an offer to purchase with a sales agreement attached.</p>
                    <p><strong>You will be charged 30 – 50% of the asking price</strong> to convince the auction managers to consider the vehicle Pre-sold and removed from the auction list.</p>
                    <div class="highlight-box">
                        <p style="margin: 0;"><strong>NB:</strong> Once you've paid the commitment fee of 30-50%, our system will send you a 6 digital OTP (buyers code) via SMS. You can then come or request free delivery.</p>
                    </div>
                </div>

                <div class="step-card">
                    <div class="step-number">3</div>
                    <h3>Inspection & Completion</h3>
                    <p>Upon arrival or delivery, you will be offered <strong>1hr 30min to test drive and inspect</strong> the vehicle.</p>
                    <p>If you are not happy with the vehicle, your reservation fee will be <strong>fully reimbursed</strong>.</p>
                    <p>If satisfied and happy, you will then be required to pay the remaining balance due.</p>
                    <div class="highlight-box">
                        <ul style="margin: 15px 0; padding-left: 20px;">
                            <li><strong>No buyer's code = no entry!</strong></li>
                            <li><strong>No appointment = no entry!</strong></li>
                            <li><strong>No random walk-ins allowed!</strong></li>
                        </ul>
                    </div>
                </div>
            </div>
        </div>

       
    </div>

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