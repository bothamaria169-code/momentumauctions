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
    'title'       => 'Contact Momentum Auctions | Centurion & Randfontein',
    'title_raw'   => true,
    'description' => 'Call +27 10 516 0683 or email info@momentumauctions.co.za. Head office: 53 Sterling Road, Centurion. Auction warehouse: 1 Leyland Rd, Randfontein.',
    'canonical'   => 'contact.php',
    'schema'      => [seo_breadcrumbs([['name' => 'Contact', 'url' => 'contact.php']])],
]); ?>

    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
</head>
<body>
    <!-- Navigation -->
    <?php include __DIR__ . '/nav.php'; ?>

    <!-- Header -->
    <div class="header">
        <h1>Get In Touch</h1>
        <p>We're here to help with any questions or concerns</p>
    </div>

    <div class="container">
        <div class="contact-wrapper">
            <!-- Contact Information -->
            <div class="contact-info">
                <h2>Contact Information</h2>
                <p>Have a question about our auctions? Our friendly team is here to help. Reach out to us using any of the methods below.</p>

                <div class="info-item">
                    <div class="info-icon">📞</div>
                    <div class="info-content">
                        <h3>Phone</h3>
                        <p><a href="tel:+27719652014">+27 71 965 2014</a></p>
                        <p>Mon-Fri: 8AM - 5PM</p>
                    </div>
                </div>

                <div class="info-item">
                    <div class="info-icon">📧</div>
                    <div class="info-content">
                        <h3>Email</h3>
                        <p>info@momentumauctions.co.za</p>
                        <p>We'll respond within 24 hours</p>
                    </div>
                </div>

                <div class="info-item">
                    <div class="info-icon">📍</div>
                    <div class="info-content">
                        <h3>Head Office</h3>
                        <p>53 Sterling Road</p>
                        <p>Samrand Business Park</p>
                        <p>Centurion 0187</p>
                    </div>
                </div>

                <div class="info-item">
                    <div class="info-icon">🏭</div>
                    <div class="info-content">
                        <h3>Auction Warehouse</h3>
                        <p>1 Leyland Rd, Aureus</p>
                        <p>Randfontein 1706</p>
                    </div>
                </div>

                <div class="hours-section">
                    <h3>Business Hours</h3>
                    <div class="hours-item">
                        <span class="hours-day">Monday - Friday</span>
                        <span class="hours-time">8:00 AM - 5:00 PM</span>
                    </div>
                    <div class="hours-item">
                        <span class="hours-day">Saturday</span>
                        <span class="hours-time">9:00 AM - 1:00 PM</span>
                    </div>
                    <div class="hours-item">
                        <span class="hours-day">Sunday</span>
                        <span class="hours-time">Closed</span>
                    </div>
                </div>
            </div>

            <!-- Contact Form -->
            <div class="contact-form">
                <h2>Send Us a Message</h2>
                
                <div id="alertBox" class="alert"></div>

                <form id="contactForm">
                    <div class="form-group">
                        <label>Full Name *</label>
                        <input type="text" name="name" required placeholder="Your full name">
                    </div>

                    <div class="form-group">
                        <label>Email Address *</label>
                        <input type="email" name="email" required placeholder="your@email.com">
                    </div>

                    <div class="form-group">
                        <label>Phone Number</label>
                        <input type="tel" name="phone" placeholder="+27 XX XXX XXXX">
                    </div>

                    <div class="form-group">
                        <label>Subject *</label>
                        <select name="subject" required>
                            <option value="">Select a subject</option>
                            <option value="general">General Inquiry</option>
                            <option value="bidding">Bidding Question</option>
                            <option value="payment">Payment & Financing</option>
                            <option value="vehicle">Vehicle Inspection</option>
                            <option value="technical">Technical Support</option>
                            <option value="other">Other</option>
                        </select>
                    </div>

                    <div class="form-group">
                        <label>Message *</label>
                        <textarea name="message" required placeholder="Tell us how we can help..."></textarea>
                    </div>

                    <button type="submit" class="submit-btn" id="submitBtn">Send Message</button>
                </form>
            </div>
        </div>

        <!-- Map Section -->
        <div class="map-section">
            <h2>Visit Our Facility</h2>
            <div class="map-placeholder">
                📍 Centurion, South Africa
            </div>
            <p style="color: #666; margin-top: 15px; text-align: center;">
                Come visit us to inspect vehicles in person! Appointments recommended but walk-ins welcome during business hours.
            </p>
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
        document.addEventListener('click', function(event) {
            const nav = document.querySelector('.nav-container');
            const navLinks = document.getElementById('navLinks');
            if (!nav.contains(event.target)) {
                navLinks.classList.remove('active');
            }
        });

        const form = document.getElementById('contactForm');
        const alertBox = document.getElementById('alertBox');
        const submitBtn = document.getElementById('submitBtn');

        form.addEventListener('submit', async (e) => {
            e.preventDefault();
            
            submitBtn.disabled = true;
            submitBtn.textContent = 'Sending...';

            const formData = new FormData(form);

            try {
                const response = await fetch('process_contact.php', {
                    method: 'POST',
                    body: formData
                });

                const result = await response.json();

                if (result.success) {
                    alertBox.className = 'alert alert-success show';
                    alertBox.textContent = result.message;
                    form.reset();
                } else {
                    alertBox.className = 'alert alert-error show';
                    alertBox.textContent = result.message || 'An unknown error occurred.';
                }
            } catch (error) {
                alertBox.className = 'alert alert-error show';
                alertBox.textContent = 'A network error occurred. Please try again.';
            } finally {
                submitBtn.disabled = false;
                submitBtn.textContent = 'Send Message';

                setTimeout(() => {
                    alertBox.classList.remove('show');
                }, 5000);
            }
        });
    </script>
</body>
</html>
