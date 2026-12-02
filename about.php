<?php
/**
 * About us: Momentum Auctions' own story, word for word from the original site,
 * in the new layout.
 */
require_once __DIR__ . '/config.php';
close_expired_auctions();

$page_title = 'About us';
$page_description = 'Momentum Auctions (Pty) Ltd: vehicle auctioneers since 2010. Head office in Centurion, auction warehouse in Randfontein. Excellence, honesty and integrity.';
$active_nav = 'about';
require __DIR__ . '/includes/header.php';
?>

<section class="page-banner page-banner-image" style="background-image:url('<?= asset('img/hero-truck-sunset.jpg') ?>')">
    <div class="container">
        <div class="crumbs"><a href="<?= url('index.php') ?>">Home</a><span>About us</span></div>
        <h1>About Momentum Auctions</h1>
        <p>Excellence, Honesty &amp; Integrity Since 2010</p>
    </div>
</section>

<section class="section">
    <div class="container content-grid" style="align-items:start">
        <div>
            <span class="eyebrow"><i class="fa-solid fa-building"></i> Company Overview</span>
            <h2>Company Overview</h2>
            <p>Momentum Auctions (Pty) Ltd was established in 2010. In 2015, management took the decision to change the CC to a (Pty) Ltd to conform with BBEEE standards.</p>
            <p>Momentum Auctions (Pty) Ltd is an experienced service provider that specializes in the auctioning and selling of Private Vehicles, earthmoving equipment, trucks, commercial vehicles, and construction equipment.</p>
            <p>We will tailor make each deal through our specialist team of professional auctioneers and valuators, ensuring you get peace of mind buying through us and at one of our prestigious auctions.</p>
            <p>We deal with world renowned brand names such as <strong>CAT, Bell, Komatsu, Mercedes Benz, Scania, Volvo, Hyundai and BMW</strong> to name a few. This enables us to supply both local and international cross southern Africa border clients with quality products.</p>
            <p>Our staff compliment consists of trained specialists working in various fields along with personalizing customer service by having a qualified specialist for every client need. Momentum Auctions (Pty) Ltd result-driven marketing strategies deliver faster results with customer satisfaction. Our success and growth are due, in part, to our staff's determination, expertise, and professionalism coupled with successfully blending traditional vehicle auctioneering with our unique auction & marketing methods.</p>
        </div>
        <div class="panel" style="padding:1.5rem">
            <h3 style="margin-top:0">More About Our Operation</h3>
            <ul class="check-list">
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
            <p class="help" style="margin-bottom:0"><strong>Head office:</strong> <?= e(COMPANY_HEAD_OFFICE) ?><br><strong>Auction warehouse:</strong> <?= e(COMPANY_ADDRESS) ?><br><?= e(COMPANY_REGISTRATION) ?></p>
        </div>
    </div>
</section>

<section class="section section-alt">
    <div class="container">
        <div class="section-head"><div><h2>Our Vision &amp; Mission</h2></div></div>
        <div class="about-vm">
            <div class="mf-option"><i class="fa-solid fa-eye"></i><h3>Vision</h3>
                <p>To remain the leading, commercially sustainable, and innovative auctioneering company in Southern Africa for many years to come. To conduct business in a manner that it is to the benefit of our clients, staff and shareholders and to produce productive and fair auctions with the highest level of professionalism and excellence.</p>
            </div>
            <div class="mf-option"><i class="fa-solid fa-bullseye"></i><h3>Mission</h3>
                <p>To deliver cost effective and efficient services to all our clients by continuously developing and applying divergent auctioneering strategies of the highest standards. To hold our position as a recognized and formidable player & brand in the auctioneering industry. To positively contribute to the new generation of industry entrepreneurship and enterprises.</p>
            </div>
        </div>
    </div>
</section>

<section class="section">
    <div class="container content-grid" style="align-items:start">
        <div>
            <h2>Keys to Success</h2>
            <p>Experience has taught us that <strong>quality should always take priority over quantity</strong> and that <strong>transparency coupled with immaculate client service is imperative</strong>. As such, we invest a vast amount of resources into each individual matter. As a result, our client service continues to improve in quality and the risk associated with human error is minimized.</p>
        </div>
        <div>
            <h2>Why Choose Momentum Auctions?</h2>
            <p>We are a <strong>Proudly South African</strong> auction house whose company policy is built on the foundations of excellence, honesty and integrity in all its dealings. We have identified the need in the market and we continuously strive to fulfill this need by utilizing our expertise in liquidations and sequestrations. We operate in a cost effective and efficient manner. We understand that time is invaluable and costs should be kept to a minimum. Our staff are educated, professional and experienced in the Insolvency & Liquidated Industry.</p>
            <p>Our pre-auction sales are an excellent way to get a top quality vehicle at an affordable price. At Momentum Auctions (Pty) Ltd, we believe in giving our customers access to a great selection of makes and models that will meet your driving needs.</p>
        </div>
    </div>
</section>

<section class="section section-alt">
    <div class="container">
        <div class="section-head"><div><h2>Our Core Values</h2></div></div>
        <div class="mf-options">
            <div class="mf-option"><i class="fa-solid fa-handshake"></i><h3>Excellence</h3><p>We strive for the highest standards in everything we do, from vehicle selection to customer service.</p></div>
            <div class="mf-option"><i class="fa-solid fa-heart"></i><h3>Honesty</h3><p>Transparency and truthfulness form the foundation of our relationships with clients and partners.</p></div>
            <div class="mf-option"><i class="fa-solid fa-shield-halved"></i><h3>Integrity</h3><p>We conduct business ethically and maintain the highest moral principles in all dealings.</p></div>
            <div class="mf-option"><i class="fa-solid fa-users"></i><h3>Customer Focus</h3><p>Our clients' needs drive our decisions and shape our personalized service approach.</p></div>
            <div class="mf-option"><i class="fa-solid fa-chart-line"></i><h3>Innovation</h3><p>We blend traditional auctioneering with modern marketing methods for optimal results.</p></div>
            <div class="mf-option"><i class="fa-solid fa-award"></i><h3>Professionalism</h3><p>Our team's expertise and dedication ensure smooth, efficient auction experiences.</p></div>
        </div>
    </div>
</section>

<section class="cta-split">
    <div class="cta-dark">
        <h2>Looking for your next <span>vehicle?</span></h2>
        <p>See this week&rsquo;s lots, or secure one before the auction with a Pre-Auction Cash Deal.</p>
        <a class="btn btn-outline-accent" href="<?= url('auctions.php') ?>">See this week&rsquo;s auction</a>
    </div>
    <div class="cta-yellow">
        <h2>Talk to our team</h2>
        <p>Call <?= e(COMPANY_PHONE) ?> or email <?= e(company_email()) ?>. Monday to Friday, 08:00 – 17:00.</p>
        <a class="btn btn-dark btn-lg" href="<?= url('contact.php') ?>"><i class="fa-solid fa-phone"></i> Contact us</a>
    </div>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
