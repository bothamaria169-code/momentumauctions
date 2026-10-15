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
    'title'       => 'Our Team | Momentum Auctions',
    'title_raw'   => true,
    'description' => 'Meet the auctioneers, valuations and logistics team behind Momentum Auctions in Centurion and Randfontein.',
    'canonical'   => 'team.php',
    'schema'      => [seo_breadcrumbs([['name' => 'Our Team', 'url' => 'team.php']])],
]); ?>

    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
</head>
<body>
    <!-- NAVIGATION -->
    <?php include __DIR__ . '/nav.php'; ?>

    <!-- Header -->
    <div class="header">
        <h1>Meet Our Team</h1>
        <p>The Dedicated Professionals Behind Momentum Auctions</p>
    </div>

    <div class="container">
        <!-- Senior Management -->
        <div class="team-section">
            <h2>Senior Management</h2>
            <div class="team-grid">
                <div class="team-member">
                    <div class="team-avatar">MG</div>
                    <h3>Mr M Grobler</h3>
                    <p class="position">Chief Executive Director</p>
                </div>

                <div class="team-member">
                    <div class="team-avatar">RH</div>
                    <h3>Mr R van Heerden</h3>
                    <p class="position">Chief Operating Officer</p>
                </div>

                <div class="team-member">
                    <div class="team-avatar">PM</div>
                    <h3>Ms P Molete</h3>
                    <p class="position">Chief Financial Officer</p>
                </div>
            </div>
        </div>

        <!-- Team Members -->
        <div class="team-section">
            <h2>Our Team Members</h2>
            <div class="team-grid">
                <div class="team-member">
                    <div class="team-avatar">SN</div>
                    <h3>Shakur Naaidoo</h3>
                    <p class="position">Finance Manager</p>
                </div>

                <div class="team-member">
                    <div class="team-avatar">WG</div>
                    <h3>Warren Gwebu</h3>
                    <p class="position">General Manager</p>
                </div>

                <div class="team-member">
                    <div class="team-avatar">ST</div>
                    <h3>Sphelele Tshabalala</h3>
                    <p class="position">Head of Department</p>
                </div>

                <div class="team-member">
                    <div class="team-avatar">HZ</div>
                    <h3>Happiness Zulu</h3>
                    <p class="position">Marketing Specialist</p>
                </div>

                <div class="team-member">
                    <div class="team-avatar">SN</div>
                    <h3>Samuel Ntuli</h3>
                    <p class="position">Sales Representative</p>
                </div>

                <div class="team-member">
                    <div class="team-avatar">BM</div>
                    <h3>Bernard Makhuba</h3>
                    <p class="position">Sales Representative</p>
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
