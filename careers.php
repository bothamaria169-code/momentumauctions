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
    'title'       => 'Careers at Momentum Auctions | Vacancies',
    'title_raw'   => true,
    'description' => 'Open roles at Momentum Auctions in sales, valuations, logistics and administration. Based in Centurion and Randfontein, Gauteng.',
    'canonical'   => 'careers.php',
    'schema'      => [seo_breadcrumbs([['name' => 'Careers', 'url' => 'careers.php']])],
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
        <h1>Join Our Team</h1>
        <p>Build Your Career with Momentum Auctions</p>
    </div>

    <div class="container">
        <!-- About Working With Us -->
        <div class="content-card">
            <h2>Careers at Momentum Auctions Pty Ltd</h2>
            <p>Taking a job at Momentum Auctions Pty Ltd gives you the chance to grow your career within a diverse culture of collaboration, innovation and transformation.</p>
            
            <h3>What to Expect at Momentum Auctions</h3>
            
            <div class="values-grid">
                <div class="value-card">
                    <div class="value-icon">
                        <i class="fas fa-users"></i>
                    </div>
                    <h3>Great People | Great Culture</h3>
                    <p>A focus on equality, inclusivity, and diversity. Increased representation of women in top and senior roles.</p>
                </div>

                <div class="value-card">
                    <div class="value-icon">
                        <i class="fas fa-award"></i>
                    </div>
                    <h3>Rewards and Recognition</h3>
                    <p>Innovation awards, performance awards, and unique employee benefits for outstanding contributions.</p>
                </div>

                <div class="value-card">
                    <div class="value-icon">
                        <i class="fas fa-graduation-cap"></i>
                    </div>
                    <h3>Learning & Growth</h3>
                    <p>On-the-go skills development, learnerships up to NQF level 10, and company bursaries for higher education.</p>
                </div>

                <div class="value-card">
                    <div class="value-icon">
                        <i class="fas fa-heart"></i>
                    </div>
                    <h3>Strong Values</h3>
                    <p>My work is my signature. My word is my bond. We strengthens me. I get better and better.</p>
                </div>
            </div>
        </div>

        <!-- Open Positions -->
        <div class="content-card">
            <h2>Current Openings</h2>
            <p>Explore our available positions and find your perfect fit:</p>
            
            <div class="jobs-grid">
                <div class="job-item">
                    <h4><i class="fas fa-laptop"></i> Junior Digital Marketing</h4>
                    <p>Full-time position</p>
                </div>

                <div class="job-item">
                    <h4><i class="fas fa-headset"></i> Customer Care Service Advisor</h4>
                    <p>Full-time position</p>
                </div>

                <div class="job-item">
                    <h4><i class="fas fa-chart-line"></i> Marketing Intern</h4>
                    <p>Internship opportunity</p>
                </div>

                <div class="job-item">
                    <h4><i class="fas fa-calculator"></i> F&I Assistant</h4>
                    <p>Full-time position</p>
                </div>

                <div class="job-item">
                    <h4><i class="fas fa-handshake"></i> Dealer Sales Executive</h4>
                    <p>Full-time position</p>
                </div>

                <div class="job-item">
                    <h4><i class="fas fa-money-check-alt"></i> Junior Payroll Administrator</h4>
                    <p>Full-time position</p>
                </div>

                <div class="job-item">
                    <h4><i class="fas fa-user-graduate"></i> Sales Cadet</h4>
                    <p>Entry-level position</p>
                </div>

                <div class="job-item">
                    <h4><i class="fas fa-chalkboard-teacher"></i> Regional Sales Trainer</h4>
                    <p>Full-time position</p>
                </div>

                <div class="job-item">
                    <h4><i class="fas fa-car-side"></i> Used Vehicle Sales Executive</h4>
                    <p>Full-time position</p>
                </div>

                <div class="job-item">
                    <h4><i class="fas fa-desk"></i> Receptionist/Junior Administrator</h4>
                    <p>Full-time position</p>
                </div>

                <div class="job-item">
                    <h4><i class="fas fa-warehouse"></i> Warehouse Manager</h4>
                    <p>Full-time position</p>
                </div>

                <div class="job-item">
                    <h4><i class="fas fa-clipboard-list"></i> Product Administrator</h4>
                    <p>Full-time position</p>
                </div>
            </div>
        </div>

        <!-- Application Form -->
        <div class="content-card">
            <h2>Apply Now</h2>
            <p>If you feel you can contribute to Momentum Auctions in any way from having Knowledge to Sales, Marketing or Development, please fill out the form below and we will get back to you once we have reviewed the related information.</p>
            
            <div class="application-form">
                <div id="careerAlertBox" class="alert"></div>
                <form id="careerForm" enctype="multipart/form-data">
                    <div class="form-group">
                        <label for="fullName">Full Name *</label>
                        <input type="text" id="fullName" name="fullName" required placeholder="Your full name">
                    </div>

                    <div class="form-group">
                        <label for="email">Email Address *</label>
                        <input type="email" id="email" name="email" required placeholder="your@email.com">
                    </div>

                    <div class="form-group">
                        <label for="phone">Phone Number *</label>
                        <input type="tel" id="phone" name="phone" required placeholder="+27 XX XXX XXXX">
                    </div>

                    <div class="form-group">
                        <label for="position">Position Applying For *</label>
                        <select id="position" name="position" required>
                            <option value="">Select a position</option>
                            <option value="Junior Digital Marketing">Junior Digital Marketing</option>
                            <option value="Customer Care Service Advisor">Customer Care Service Advisor</option>
                            <option value="Marketing Intern">Marketing Intern</option>
                            <option value="F&I Assistant">F&I Assistant</option>
                            <option value="Dealer Sales Executive">Dealer Sales Executive</option>
                            <option value="Junior Payroll Administrator">Junior Payroll Administrator</option>
                            <option value="Sales Cadet">Sales Cadet</option>
                            <option value="Regional Sales Trainer">Regional Sales Trainer</option>
                            <option value="Used Vehicle Sales Executive">Used Vehicle Sales Executive</option>
                            <option value="Receptionist/Junior Administrator">Receptionist/Junior Administrator</option>
                            <option value="Warehouse Manager">Warehouse Manager</option>
                            <option value="Product Administrator">Product Administrator</option>
                            <option value="Other">Other</option>
                        </select>
                    </div>

                    <div class="form-group">
                        <label for="experience">Years of Experience *</label>
                        <select id="experience" name="experience" required>
                            <option value="">Select experience</option>
                            <option value="0-1">0-1 years</option>
                            <option value="1-3">1-3 years</option>
                            <option value="3-5">3-5 years</option>
                            <option value="5+">5+ years</option>
                        </select>
                    </div>

                    <div class="form-group">
                        <label for="cv">Upload CV/Resume (PDF, DOC, DOCX) *</label>
                        <input type="file" id="cv" name="cv" accept=".pdf,.doc,.docx" required>
                    </div>

                    <div class="form-group">
                        <label for="message">Cover Letter / Message *</label>
                        <textarea id="message" name="message" required placeholder="Tell us about yourself and why you'd be a great fit for this position..."></textarea>
                    </div>

                    <button type="submit" class="submit-btn">
                        <i class="fas fa-paper-plane"></i> Submit Application
                    </button>
                </form>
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

        // Handle form submission
        const careerForm = document.getElementById('careerForm');
        const careerAlertBox = document.getElementById('careerAlertBox');
        const careerSubmitBtn = careerForm.querySelector('.submit-btn');

        careerForm.addEventListener('submit', async function(e) {
            e.preventDefault();
            
            careerSubmitBtn.disabled = true;
            careerSubmitBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Submitting...';

            const formData = new FormData(this);

            try {
                const response = await fetch('process_career.php', {
                    method: 'POST',
                    body: formData
                });

                const result = await response.json();

                if (result.success) {
                    careerAlertBox.className = 'alert alert-success show';
                    careerAlertBox.textContent = result.message;
                    this.reset();
                } else {
                    careerAlertBox.className = 'alert alert-error show';
                    careerAlertBox.textContent = result.message || 'An unknown error occurred.';
                }
            } catch (error) {
                careerAlertBox.className = 'alert alert-error show';
                careerAlertBox.textContent = 'A network error occurred. Please try again.';
            } finally {
                careerSubmitBtn.disabled = false;
                careerSubmitBtn.innerHTML = '<i class="fas fa-paper-plane"></i> Submit Application';
                
                setTimeout(() => {
                    if (careerAlertBox.classList.contains('show')) {
                        careerAlertBox.classList.remove('show');
                    }
                }, 5000);
            }
        });
    </script>
</body>
</html>