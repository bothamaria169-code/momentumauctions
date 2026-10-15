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
    'title'       => 'About Momentum Auctions | Vehicle Auctioneers Since 2010',
    'title_raw'   => true,
    'description' => 'Momentum Auctions (Pty) Ltd auctions vehicles, trucks and equipment across Southern Africa. Head office in Centurion, auction warehouse in Randfontein.',
    'canonical'   => 'about.php',
    'schema'      => [seo_breadcrumbs([['name' => 'About Us', 'url' => 'about.php']])],
]); ?>

    
    <!-- Primary Meta Tags -->
    
    <!-- Open Graph / Facebook -->
    
    <!-- Twitter -->
    
    <!-- Canonical URL -->
    
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
</head>
<body>
    <!-- NAVIGATION -->
    <?php include __DIR__ . '/nav.php'; ?>

    <!-- Header -->
    <div class="header">
        <h1>About Momentum Auctions</h1>
        <p>Excellence, Honesty & Integrity Since 2010</p>
    </div>

    <div class="container">
        <!-- Company Description -->
        <div class="content-card">
            <h2>Company Overview</h2>
            <p>Momentum Auctions (Pty) Ltd was established in 2010. In 2015, management took the decision to change the CC to a (Pty) Ltd to conform with BBEEE standards.</p>
            
            <p>Momentum Auctions (Pty) Ltd is an experienced service provider that specializes in the auctioning and selling of Private Vehicles, earthmoving equipment, trucks, commercial vehicles, and construction equipment.</p>
            
            <p>We will tailor make each deal through our specialist team of professional auctioneers and valuators, ensuring you get peace of mind buying through us and at one of our prestigious auctions.</p>
            
            <p>We deal with world renowned brand names such as <strong>CAT, Bell, Komatsu, Mercedes Benz, Scania, Volvo, Hyundai and BMW</strong> to name a few. This enables us to supply both local and international cross southern Africa border clients with quality products.</p>
            
            <p>Our staff compliment consists of trained specialists working in various fields along with personalizing customer service by having a qualified specialist for every client need. Momentum Auctions (Pty) Ltd result-driven marketing strategies deliver faster results with customer satisfaction. Our success and growth are due, in part, to our staff's determination, expertise, and professionalism coupled with successfully blending traditional vehicle auctioneering with our unique auction & marketing methods.</p>
        </div>

        <!-- Vision & Mission -->
        <div class="content-card">
            <h2>Our Vision & Mission</h2>
            
            <div class="highlight-box">
                <h3><i class="fas fa-eye"></i> Vision</h3>
                <p>To remain the leading, commercially sustainable, and innovative auctioneering company in Southern Africa for many years to come. To conduct business in a manner that it is to the benefit of our clients, staff and shareholders and to produce productive and fair auctions with the highest level of professionalism and excellence.</p>
            </div>

            <div class="highlight-box">
                <h3><i class="fas fa-bullseye"></i> Mission</h3>
                <p>To deliver cost effective and efficient services to all our clients by continuously developing and applying divergent auctioneering strategies of the highest standards. To hold our position as a recognized and formidable player & brand in the auctioneering industry. To positively contribute to the new generation of industry entrepreneurship and enterprises.</p>
            </div>
        </div>

        <!-- Keys to Success -->
        <div class="content-card">
            <h2>Keys to Success</h2>
            <p>Experience has taught us that <strong>quality should always take priority over quantity</strong> and that <strong>transparency coupled with immaculate client service is imperative</strong>. As such, we invest a vast amount of resources into each individual matter. As a result, our client service continues to improve in quality and the risk associated with human error is minimized.</p>
        </div>

        <!-- Operations -->
        <div class="content-card">
            <h2>More About Our Operation</h2>
            <ul>
                <li>Live & Online Auctions weekly</li>
                <li>More than 150 vehicles are sold monthly at well below market prices</li>
                <li>A Sales team consisting of 15x Full-time Sales Consultants to promote and sell your vehicle promptly off the floor</li>
                <li>A Comprehensive advertising programme to promote sales to our weekly auctions</li>
                <li>Free delivery courtesy for South African citizens</li>
                <li>We also deliver within the SADC Region</li>
                <li>One of the biggest independent vehicle auction companies in South Africa</li>
                <li>Top Auctioneers with many years of experience</li>
                <li>A unique computerized auctioneering system for swift and efficient completion of administration</li>
                <li>Ability to conduct individual auctions for any financial institutions</li>
            </ul>
        </div>

        <!-- Why Choose Us -->
        <div class="content-card">
            <h2>Why Choose Momentum Auctions?</h2>
            <p>We are a <strong>Proudly South African</strong> auction house whose company policy is built on the foundations of excellence, honesty and integrity in all its dealings. We have identified the need in the market and we continuously strive to fulfill this need by utilizing our expertise in liquidations and sequestrations. We operate in a cost effective and efficient manner. We understand that time is invaluable and costs should be kept to a minimum. Our staff are educated, professional and experienced in the Insolvency & Liquidated Industry.</p>
            
            <p>Our pre-auction sales are an excellent way to get a top quality vehicle at an affordable price. At Momentum Auctions (Pty) Ltd, we believe in giving our customers access to a great selection of makes and models that will meet your driving needs.</p>
        </div>

        <!-- Core Values -->
        <div class="content-card">
            <h2>Our Core Values</h2>
            <div class="values-grid">
                <div class="value-card">
                    <h3><i class="fas fa-handshake"></i> Excellence</h3>
                    <p>We strive for the highest standards in everything we do, from vehicle selection to customer service.</p>
                </div>

                <div class="value-card">
                    <h3><i class="fas fa-heart"></i> Honesty</h3>
                    <p>Transparency and truthfulness form the foundation of our relationships with clients and partners.</p>
                </div>

                <div class="value-card">
                    <h3><i class="fas fa-shield-alt"></i> Integrity</h3>
                    <p>We conduct business ethically and maintain the highest moral principles in all dealings.</p>
                </div>

                <div class="value-card">
                    <h3><i class="fas fa-users"></i> Customer Focus</h3>
                    <p>Our clients' needs drive our decisions and shape our personalized service approach.</p>
                </div>

                <div class="value-card">
                    <h3><i class="fas fa-chart-line"></i> Innovation</h3>
                    <p>We blend traditional auctioneering with modern marketing methods for optimal results.</p>
                </div>

                <div class="value-card">
                    <h3><i class="fas fa-award"></i> Professionalism</h3>
                    <p>Our team's expertise and dedication ensure smooth, efficient auction experiences.</p>
                </div>
            </div>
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
