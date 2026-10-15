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
    'title'       => 'Car Auction FAQ | Momentum Auctions South Africa',
    'title_raw'   => true,
    'description' => 'Answers to the questions buyers ask most: how bidding works, buyer codes, pre-auction purchases, vehicle condition, registration and finance.',
    'canonical'   => 'faq.php',
    'schema'      => [
        seo_breadcrumbs([['name' => 'FAQ', 'url' => 'faq.php']]),
        seo_faq_schema(array_map(fn($f) => ['q' => $f['q'], 'a' => $f['a']], require __DIR__ . '/faq-data.php')),
    ],
]); ?>

    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
</head>
<body>
    <!-- Navigation -->
    <?php include __DIR__ . '/nav.php'; ?>

    <!-- Header -->
    <div class="header">
        <h1>Frequently Asked Questions</h1>
        <p>Find answers to common questions about our auction process</p>
    </div>

    <div class="container">
        <!-- Search Box -->
        <div class="search-box">
            <input type="text" id="searchFaq" placeholder="🔍 Search for answers...">
        </div>

        <!-- Category Filters -->
        <div class="faq-categories">
            <button class="category-btn active" onclick="filterCategory('all')">All</button>
            <button class="category-btn" onclick="filterCategory('bidding')">Bidding</button>
            <button class="category-btn" onclick="filterCategory('payment')">Payment</button>
            <button class="category-btn" onclick="filterCategory('vehicles')">Vehicles</button>
            <button class="category-btn" onclick="filterCategory('account')">Account</button>
        </div>

        <!-- FAQ List -->
        <div class="faq-list">
            <!-- Purchase Methods -->
            <div class="faq-item" data-category="bidding">
                <div class="faq-question" onclick="toggleFaq(this)">
                    <div>
                        <span class="category-tag">Bidding</span>
                        <h3>How can you purchase a vehicle?</h3>
                    </div>
                    <span class="faq-toggle">+</span>
                </div>
                <div class="faq-answer">
                    <div class="faq-answer-content">
                        We offer two ways which can get you driving with us: auction bidding or get it before auction at a bargain price at the remaining balance due on it as stipulated.
                    </div>
                </div>
            </div>

            <!-- Pre-Auction Additional Fee -->
            <div class="faq-item" data-category="payment">
                <div class="faq-question" onclick="toggleFaq(this)">
                    <div>
                        <span class="category-tag">Payment</span>
                        <h3>On Pre-Auction is there any additional fee?</h3>
                    </div>
                    <span class="faq-toggle">+</span>
                </div>
                <div class="faq-answer">
                    <div class="faq-answer-content">
                        You will purchase the vehicle at that exact advertised amount. This offer applies on given duration by court and banks.
                    </div>
                </div>
            </div>

            <!-- Pre-Auction Purchase -->
            <div class="faq-item" data-category="bidding">
                <div class="faq-question" onclick="toggleFaq(this)">
                    <div>
                        <span class="category-tag">Bidding</span>
                        <h3>Is it possible to purchase before the auction date?</h3>
                    </div>
                    <span class="faq-toggle">+</span>
                </div>
                <div class="faq-answer">
                    <div class="faq-answer-content">
                        First time buyers are to be created a client's profile which will enable them to obtain their FICA booking reference as the authentic code will also be required as you would have been classified as the potential buyer, seizing the vehicle for the remaining balance due without Balloon or hidden costs.
                    </div>
                </div>
            </div>

            <!-- Vehicle Condition -->
            <div class="faq-item" data-category="vehicles">
                <div class="faq-question" onclick="toggleFaq(this)">
                    <div>
                        <span class="category-tag">Vehicles</span>
                        <h3>Are these damaged vehicles?</h3>
                    </div>
                    <span class="faq-toggle">+</span>
                </div>
                <div class="faq-answer">
                    <div class="faq-answer-content">
                        No, all our vehicles undergo Dekra Inspection. Hence you are allowed to bring your own trusted third party to help inspect.
                    </div>
                </div>
            </div>

            <!-- Why Affordable -->
            <div class="faq-item" data-category="payment">
                <div class="faq-question" onclick="toggleFaq(this)">
                    <div>
                        <span class="category-tag">Payment</span>
                        <h3>Why is the vehicle so affordable?</h3>
                    </div>
                    <span class="faq-toggle">+</span>
                </div>
                <div class="faq-answer">
                    <div class="faq-answer-content">
                        We do not stock or buy our vehicles. We get our vehicles from the banks, meaning we do not price our vehicles. That would be the outstanding amount the previous owner was owing the bank, which can also be classified as the "Start Bidding Price" on the day of auction proceedings.
                    </div>
                </div>
            </div>

            <!-- Payment Prior -->
            <div class="faq-item" data-category="payment">
                <div class="faq-question" onclick="toggleFaq(this)">
                    <div>
                        <span class="category-tag">Payment</span>
                        <h3>Is there any money to be paid prior to viewing?</h3>
                    </div>
                    <span class="faq-toggle">+</span>
                </div>
                <div class="faq-answer">
                    <div class="faq-answer-content">
                        Only on Pre-Auction deals, there is a commitment charged to convince the auction management that we do have an interested potential client. You then can receive your BUYERS CODE authorizing them to release the vehicle from the auction warehouse.
                    </div>
                </div>
            </div>

            <!-- Buyer's Code -->
            <div class="faq-item" data-category="account">
                <div class="faq-question" onclick="toggleFaq(this)">
                    <div>
                        <span class="category-tag">Account</span>
                        <h3>What is a buyer's code?</h3>
                    </div>
                    <span class="faq-toggle">+</span>
                </div>
                <div class="faq-answer">
                    <div class="faq-answer-content">
                        A buyers code is a code sent to clients purchasing vehicles. Once the company receives your funds, automatically the system kicks out an OTP message which will gain you entry upon arrival as it will also allocate your appointment booking time. The buyers code enables us to dispatch a vehicle from our warehouse to the head office. <strong>DO NOT LOSE OR DELETE AS IT WILL BE YOUR ACCESS PASS AT THE PREMISES.</strong>
                    </div>
                </div>
            </div>

            <!-- Not Happy -->
            <div class="faq-item" data-category="account">
                <div class="faq-question" onclick="toggleFaq(this)">
                    <div>
                        <span class="category-tag">Account</span>
                        <h3>If I am not happy with the vehicle nor the service of the company?</h3>
                    </div>
                    <span class="faq-toggle">+</span>
                </div>
                <div class="faq-answer">
                    <div class="faq-answer-content">
                        Your funds are 100% refundable before you leave the premises. You can choose an alternative if we do have alternative vehicles that might catch your interest.
                    </div>
                </div>
            </div>

            <!-- Safety -->
            <div class="faq-item" data-category="account">
                <div class="faq-question" onclick="toggleFaq(this)">
                    <div>
                        <span class="category-tag">Account</span>
                        <h3>How do I know I am at the safe corporation?</h3>
                    </div>
                    <span class="faq-toggle">+</span>
                </div>
                <div class="faq-answer">
                    <div class="faq-answer-content">
                        We have a transparency policy that allows us to send validation business documents to validate the authenticity of the company prior to conducting business.
                    </div>
                </div>
            </div>

            <!-- Registration -->
            <div class="faq-item" data-category="account">
                <div class="faq-question" onclick="toggleFaq(this)">
                    <div>
                        <span class="category-tag">Account</span>
                        <h3>How to register for auction?</h3>
                    </div>
                    <span class="faq-toggle">+</span>
                </div>
                <div class="faq-answer">
                    <div class="faq-answer-content">
                        You can register to bid on an auction online or contact your friendly Sales team before the scheduled date. It's a quick and easy process. A once-off registration deposit of <?= regFeeLabel() ?> is required — it covers bidding on any vehicle, and it is refundable.
                    </div>
                </div>
            </div>

            <!-- Worthwhile -->
            <div class="faq-item" data-category="bidding">
                <div class="faq-question" onclick="toggleFaq(this)">
                    <div>
                        <span class="category-tag">Bidding</span>
                        <h3>Is buying a car on auction worthwhile?</h3>
                    </div>
                    <span class="faq-toggle">+</span>
                </div>
                <div class="faq-answer">
                    <div class="faq-answer-content">
                        Buying a used car is always a risk. But at an auction with other bidders vying for the same wheels, you have just a few moments to decide. Prior to auction day, view available cars. Full list becomes available at least a week before the scheduled auction date.
                    </div>
                </div>
            </div>

            <!-- Financing -->
            <div class="faq-item" data-category="payment">
                <div class="faq-question" onclick="toggleFaq(this)">
                    <div>
                        <span class="category-tag">Payment</span>
                        <h3>Can I get financed on your vehicle?</h3>
                    </div>
                    <span class="faq-toggle">+</span>
                </div>
                <div class="faq-answer">
                    <div class="faq-answer-content">
                        There are different types of classified vehicles in terms of being structured as category (A) and category (B). Some are available for finance, although not from a zero slate.
                    </div>
                </div>
            </div>

            <!-- Credit Score -->
            <div class="faq-item" data-category="payment">
                <div class="faq-question" onclick="toggleFaq(this)">
                    <div>
                        <span class="category-tag">Payment</span>
                        <h3>At what rating should my credit score be to be considered for finance?</h3>
                    </div>
                    <span class="faq-toggle">+</span>
                </div>
                <div class="faq-answer">
                    <div class="faq-answer-content">
                        Between 760 and 899, you are very good and likely to receive better than average interest rates from finance houses. Zero deposit may be available.
                    </div>
                </div>
            </div>
        </div>

        <!-- CTA Section -->
        <div class="cta-section">
            <h2>Still Have Questions?</h2>
            <p>Our customer support team is here to help you with any questions or concerns.</p>
            <a href="contact.php" class="btn" style="display: inline-block; text-decoration: none;">Contact Us</a>
        </div>
    </div>

     <?php require 'footer.php'; ?>

    <script>
        function toggleMenu() { document.getElementById('navLinks').classList.toggle('active'); }
        function toggleDropdown(event) {
            if (window.innerWidth <= 768) {
                event.stopPropagation();
                event.currentTarget.classList.toggle('active');
            }
        }
        document.addEventListener('click', function(e) {
            if (!document.querySelector('.nav-container').contains(e.target)) {
                document.getElementById('navLinks').classList.remove('active');
            }
        });

        function toggleFaq(element) {
            const faqItem = element.parentElement;
            const wasActive = faqItem.classList.contains('active');
            document.querySelectorAll('.faq-item').forEach(item => item.classList.remove('active'));
            if(!wasActive) { faqItem.classList.add('active'); }
        }

        function filterCategory(category) {
            const faqItems = document.querySelectorAll('.faq-item');
            const buttons = document.querySelectorAll('.category-btn');
            buttons.forEach(btn => btn.classList.remove('active'));
            event.target.classList.add('active');
            faqItems.forEach(item => {
                if(category === 'all' || item.dataset.category === category) {
                    item.style.display = 'block';
                } else {
                    item.style.display = 'none';
                    item.classList.remove('active');
                }
            });
        }

        document.getElementById('searchFaq').addEventListener('input', function(e) {
            const searchTerm = e.target.value.toLowerCase();
            const faqItems = document.querySelectorAll('.faq-item');
            faqItems.forEach(item => {
                const question = item.querySelector('h3').textContent.toLowerCase();
                const answer = item.querySelector('.faq-answer-content').textContent.toLowerCase();
                if(question.includes(searchTerm) || answer.includes(searchTerm)) {
                    item.style.display = 'block';
                    if(searchTerm.length > 0) { item.classList.add('active'); }
                } else {
                    item.style.display = 'none';
                    item.classList.remove('active');
                }
            });
        });
    </script>
</body>
</html>
