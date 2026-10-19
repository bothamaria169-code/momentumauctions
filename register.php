<?php
// register.php - WITH AUTH0 INTEGRATION
session_start();
require_once __DIR__ . '/seo.php';
require 'config.php';
require_once 'auth0_config.php';

// If user is already logged in, redirect to dashboard
if(isset($_SESSION['user_id'])) {
    if($_SESSION['user_role'] === 'admin') {
        header('Location: admin_dashboard.php');
    } else {
        header('Location: index.php');
    }
    exit;
}

$error = '';
$success = '';

// Handle form submission
if($_SERVER['REQUEST_METHOD'] === 'POST') {
    $full_name = trim($_POST['full_name'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $password = $_POST['password'] ?? '';
    $confirm_password = $_POST['confirm_password'] ?? '';
    
    // Validation
    if(empty($full_name) || empty($email) || empty($password) || empty($confirm_password)) {
        $error = 'Please fill in all required fields';
    } elseif(!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address';
    } elseif(strlen($password) < 6) {
        $error = 'Password must be at least 6 characters long';
    } elseif($password !== $confirm_password) {
        $error = 'Passwords do not match';
    } else {
        try {
            // Check if email already exists
            $stmt = $pdo->prepare("SELECT id FROM users WHERE email = ?");
            $stmt->execute([$email]);
            
            if($stmt->rowCount() > 0) {
                $error = 'Email already registered. Please use a different email or login.';
            } else {
                // Insert new user
                $hashed_password = password_hash($password, PASSWORD_DEFAULT);
                $stmt = $pdo->prepare("
                    INSERT INTO users (full_name, email, phone, password, role, status) 
                    VALUES (?, ?, ?, ?, 'user', 'active')
                ");
                
                if($stmt->execute([$full_name, $email, $phone, $hashed_password])) {
                    $success = 'Registration successful! You can now login.';
                    // Welcome email; a mail failure must not fail the registration
                    try {
                        require_once __DIR__ . '/auction-email-helper.php';
                        sendWelcomeEmail(['email' => $email, 'name' => $full_name]);
                    } catch (Throwable $mailError) {
                        error_log('Welcome email failed: ' . $mailError->getMessage());
                    }
                    // Clear form
                    $full_name = $email = $phone = '';
                } else {
                    $error = 'Registration failed. Please try again.';
                }
            }
        } catch(PDOException $e) {
            $error = 'Database error: ' . $e->getMessage();
        }
    }
}

// Generate Auth0 login URL
$auth0LoginUrl = getAuth0LoginUrl();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<?php seo_head([
    'title'   => 'Register to Bid',
    'noindex' => true,
]); ?>

    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/main.css">
</head>
<body>
    <div class="register-container">
        <div class="logo">
            <div class="logo-icon">
                <i class="fas fa-car"></i>
            </div>
            <h1>Join Momentum Auctions</h1>
            <p>Create your account to start bidding</p>
        </div>
        
        <?php if($error): ?>
        <div class="alert alert-error">
            <i class="fas fa-exclamation-circle"></i>
            <span><?= htmlspecialchars($error) ?></span>
        </div>
        <?php endif; ?>
        
        <?php if($success): ?>
        <div class="alert alert-success">
            <i class="fas fa-check-circle"></i>
            <span><?= htmlspecialchars($success) ?></span>
        </div>
        <?php endif; ?>
        
        <!-- Auth0 Signup Button -->
        <a href="<?= htmlspecialchars($auth0LoginUrl) ?>" class="auth0-btn">
            <i class="fas fa-shield-alt"></i>
            Sign Up with Auth0
        </a>
        
        <div class="divider">
            <span>OR</span>
        </div>
        
        <!-- Traditional Registration Form -->
        <form method="POST" action="">
            <div class="form-group">
                <label for="full_name">Full Name *</label>
                <div class="input-with-icon">
                    <i class="fas fa-user"></i>
                    <input type="text" id="full_name" name="full_name" required 
                           placeholder="Enter your full name"
                           value="<?= htmlspecialchars($full_name ?? '') ?>">
                </div>
            </div>
            
            <div class="form-group">
                <label for="email">Email Address *</label>
                <div class="input-with-icon">
                    <i class="fas fa-envelope"></i>
                    <input type="email" id="email" name="email" required 
                           placeholder="Enter your email address"
                           value="<?= htmlspecialchars($email ?? '') ?>">
                </div>
            </div>
            
            <div class="form-group">
                <label for="phone">Phone Number (Optional)</label>
                <div class="input-with-icon">
                    <i class="fas fa-phone"></i>
                    <input type="tel" id="phone" name="phone" 
                           placeholder="Enter your phone number"
                           value="<?= htmlspecialchars($phone ?? '') ?>">
                </div>
            </div>
            
            <div class="form-group">
                <label for="password">Password *</label>
                <div class="input-with-icon">
                    <i class="fas fa-lock"></i>
                    <input type="password" id="password" name="password" required 
                           placeholder="Enter your password (min. 6 characters)">
                    <button type="button" class="password-toggle" onclick="togglePassword('password')">
                        <i class="fas fa-eye"></i>
                    </button>
                </div>
            </div>
            
            <div class="form-group">
                <label for="confirm_password">Confirm Password *</label>
                <div class="input-with-icon">
                    <i class="fas fa-lock"></i>
                    <input type="password" id="confirm_password" name="confirm_password" required 
                           placeholder="Confirm your password">
                    <button type="button" class="password-toggle" onclick="togglePassword('confirm_password')">
                        <i class="fas fa-eye"></i>
                    </button>
                </div>
            </div>
            
            <button type="submit" class="submit-btn">
                <i class="fas fa-user-plus"></i> Create Account
            </button>
        </form>
        
        <div class="login-link">
            Already have an account? <a href="login.php">Login here</a>
        </div>
    </div>
    
    <script>
        function togglePassword(inputId) {
            const input = document.getElementById(inputId);
            const button = input.nextElementSibling;
            const type = input.getAttribute('type') === 'password' ? 'text' : 'password';
            input.setAttribute('type', type);
            button.innerHTML = type === 'password' ? '<i class="fas fa-eye"></i>' : '<i class="fas fa-eye-slash"></i>';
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