<?php
// login.php - WITH AUTH0 INTEGRATION
session_start();
require_once __DIR__ . '/seo.php';
require_once 'auth0_config.php';

// ONLY redirect if already logged in AND trying to access login page
if(isset($_SESSION['user_id']) && isset($_SESSION['user_role'])) {
    // Redirect to appropriate page
    if($_SESSION['user_role'] === 'admin') {
        header('Location: admin_dashboard.php');
        exit;
    } else {
        header('Location: index.php');
        exit;
    }
}

// Get message from URL
$message = isset($_GET['message']) ? $_GET['message'] : '';

// Generate Auth0 login URL
$auth0LoginUrl = getAuth0LoginUrl();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<?php seo_head([
    'title'   => 'Log In',
    'noindex' => true,
]); ?>

    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/main.css">
</head>
<body>
    <div class="login-container">
        <div class="logo">
            <div class="logo-icon">
                <i class="fas fa-car"></i>
            </div>
            <h1>Welcome Back</h1>
            <p>Login to Momentum Auctions</p>
        </div>
        
        <?php if($message): ?>
        <div class="alert alert-success">
            <i class="fas fa-check-circle"></i>
            <span><?= htmlspecialchars($message) ?></span>
        </div>
        <?php endif; ?>
        
        <div id="alertBox" class="alert"></div>
        
        <!-- Auth0 Login Button -->
        <a href="<?= htmlspecialchars($auth0LoginUrl) ?>" class="auth0-btn">
            <i class="fas fa-shield-alt"></i>
            Continue with Auth0
        </a>
        
        <div class="divider">
            <span>OR</span>
        </div>
        
        <!-- Traditional Login Form -->
        <form id="loginForm">
            <div class="form-group">
                <label for="email">Email Address</label>
                <div class="input-with-icon">
                    <i class="fas fa-envelope"></i>
                    <input type="email" id="email" name="email" required placeholder="Enter your email address">
                </div>
            </div>
            
            <div class="form-group">
                <label for="password">Password</label>
                <div class="input-with-icon">
                    <i class="fas fa-lock"></i>
                    <input type="password" id="password" name="password" required placeholder="Enter your password">
                    <button type="button" class="password-toggle" id="togglePassword">
                        <i class="fas fa-eye"></i>
                    </button>
                </div>
            </div>
            
            <button type="submit" class="submit-btn" id="submitBtn">
                <i class="fas fa-sign-in-alt"></i> Login with Email
            </button>
        </form>
        
        <div class="register-link">
            Don't have an account? <a href="register.php">Register here</a>
        </div>
    </div>
    
    <script>
        const form = document.getElementById('loginForm');
        const alertBox = document.getElementById('alertBox');
        const submitBtn = document.getElementById('submitBtn');
        const togglePassword = document.getElementById('togglePassword');
        const passwordInput = document.getElementById('password');
        
        // Toggle password visibility
        togglePassword.addEventListener('click', function() {
            const type = passwordInput.getAttribute('type') === 'password' ? 'text' : 'password';
            passwordInput.setAttribute('type', type);
            this.innerHTML = type === 'password' ? '<i class="fas fa-eye"></i>' : '<i class="fas fa-eye-slash"></i>';
        });
        
        form.addEventListener('submit', async (e) => {
            e.preventDefault();
            
            const email = document.getElementById('email').value;
            const password = document.getElementById('password').value;
            
            if (!email || !password) {
                showAlert('error', 'Please fill in all fields');
                return;
            }
            
            submitBtn.disabled = true;
            submitBtn.innerHTML = '<span class="loading"></span> Logging in...';
            
            try {
                const formData = new FormData();
                formData.append('action', 'login');
                formData.append('email', email);
                formData.append('password', password);
                
                const response = await fetch('process_login.php', {
                    method: 'POST',
                    body: formData
                });
                
                const result = await response.json();
                
                if (result.success) {
                    showAlert('success', result.message);
                    
                    // Redirect based on role
                    setTimeout(() => {
                        if (result.role === 'admin') {
                            window.location.href = 'admin_dashboard.php';
                        } else {
                            window.location.href = 'index.php';
                        }
                    }, 1000);
                } else {
                    showAlert('error', result.message || 'Login failed');
                    submitBtn.disabled = false;
                    submitBtn.innerHTML = '<i class="fas fa-sign-in-alt"></i> Login with Email';
                }
            } catch (error) {
                console.error('Login error:', error);
                showAlert('error', 'Network error. Please try again.');
                submitBtn.disabled = false;
                submitBtn.innerHTML = '<i class="fas fa-sign-in-alt"></i> Login with Email';
            }
        });
        
        function showAlert(type, message) {
            alertBox.className = `alert alert-${type} show`;
            alertBox.innerHTML = `
                <i class="fas fa-${type === 'success' ? 'check-circle' : 'exclamation-circle'}"></i>
                <span>${message}</span>
            `;
            
            // Auto-hide alerts after 5 seconds
            setTimeout(() => {
                alertBox.classList.remove('show');
            }, 5000);
        }
        
        // Add subtle animation to form elements
        document.addEventListener('DOMContentLoaded', function() {
            const formElements = document.querySelectorAll('.auth0-btn, .divider, .form-group, .submit-btn');
            formElements.forEach((el, index) => {
                el.style.opacity = '0';
                el.style.transform = 'translateY(20px)';
                
                setTimeout(() => {
                    el.style.transition = 'opacity 0.5s ease, transform 0.5s ease';
                    el.style.opacity = '1';
                    el.style.transform = 'translateY(0)';
                }, index * 100);
            });
        });
    </script>
</body>
</html>