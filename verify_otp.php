<?php
require_once __DIR__ . '/seo.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<?php seo_head([
    'title'   => 'Verify Your Account',
    'noindex' => true,
]); ?>

    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="assets/css/main.css">
</head>
<body>
    <div class="verify-container">
        <div class="logo">
            <i class="fas fa-envelope-open-text"></i>
        </div>
        
        <h1>Verify Your Email</h1>
        
        <div class="email-display" id="emailDisplay"></div>
        
        <p class="info-text">
            We've sent a 6-digit verification code to your email. Please enter it below to verify your account.
        </p>
        
        <div id="alertBox" class="alert"></div>
        
        <form id="otpForm">
            <div class="otp-input-group">
                <input type="text" class="otp-input" maxlength="1" pattern="[0-9]" required>
                <input type="text" class="otp-input" maxlength="1" pattern="[0-9]" required>
                <input type="text" class="otp-input" maxlength="1" pattern="[0-9]" required>
                <input type="text" class="otp-input" maxlength="1" pattern="[0-9]" required>
                <input type="text" class="otp-input" maxlength="1" pattern="[0-9]" required>
                <input type="text" class="otp-input" maxlength="1" pattern="[0-9]" required>
            </div>
            
            <button type="submit" class="submit-btn" id="submitBtn">
                <i class="fas fa-check-circle"></i> Verify Code
            </button>
        </form>
        
        <div class="resend-section">
            <p>Didn't receive the code?</p>
            <button class="resend-btn" id="resendBtn" onclick="resendOTP()">
                Resend Code
            </button>
            <span id="timerDisplay"></span>
        </div>
    </div>
    
    <script>
        const urlParams = new URLSearchParams(window.location.search);
        const email = urlParams.get('email');
        const otpInputs = document.querySelectorAll('.otp-input');
        const form = document.getElementById('otpForm');
        const alertBox = document.getElementById('alertBox');
        const submitBtn = document.getElementById('submitBtn');
        const resendBtn = document.getElementById('resendBtn');
        const timerDisplay = document.getElementById('timerDisplay');
        
        let resendTimer = 60;
        let timerInterval;
        
        // Display email
        document.getElementById('emailDisplay').textContent = email || 'your email';
        
        // Auto-focus and auto-advance OTP inputs
        otpInputs.forEach((input, index) => {
            input.addEventListener('input', (e) => {
                if (e.target.value.length === 1 && index < otpInputs.length - 1) {
                    otpInputs[index + 1].focus();
                }
            });
            
            input.addEventListener('keydown', (e) => {
                if (e.key === 'Backspace' && e.target.value === '' && index > 0) {
                    otpInputs[index - 1].focus();
                }
            });
            
            // Only allow numbers
            input.addEventListener('keypress', (e) => {
                if (!/[0-9]/.test(e.key)) {
                    e.preventDefault();
                }
            });
        });
        
        // Focus first input
        otpInputs[0].focus();
        
        // Start resend timer
        startResendTimer();
        
        form.addEventListener('submit', async (e) => {
            e.preventDefault();
            
            // Collect OTP
            const otp = Array.from(otpInputs).map(input => input.value).join('');
            
            if (otp.length !== 6) {
                showAlert('error', 'Please enter all 6 digits');
                return;
            }
            
            const formData = new FormData();
            formData.append('action', 'verify_otp');
            formData.append('email', email);
            formData.append('otp', otp);
            
            submitBtn.disabled = true;
            submitBtn.innerHTML = '<span class="loading"></span> Verifying...';
            
            try {
                const response = await fetch('api/auth_handler.php', {
                    method: 'POST',
                    body: formData
                });
                
                const result = await response.json();
                
                if (result.success) {
                    showAlert('success', result.message);
                    setTimeout(() => {
                        if (result.role === 'admin') {
                            window.location.href = 'admin_dashboard.php';
                        } else {
                            window.location.href = 'user_dashboard.php';
                        }
                    }, 1500);
                } else {
                    showAlert('error', result.message);
                    submitBtn.disabled = false;
                    submitBtn.innerHTML = '<i class="fas fa-check-circle"></i> Verify Code';
                    // Clear inputs
                    otpInputs.forEach(input => input.value = '');
                    otpInputs[0].focus();
                }
            } catch (error) {
                showAlert('error', 'Network error. Please try again.');
                submitBtn.disabled = false;
                submitBtn.innerHTML = '<i class="fas fa-check-circle"></i> Verify Code';
            }
        });
        
        async function resendOTP() {
            const formData = new FormData();
            formData.append('action', 'resend_otp');
            formData.append('email', email);
            
            resendBtn.disabled = true;
            resendBtn.textContent = 'Sending...';
            
            try {
                const response = await fetch('api/auth_handler.php', {
                    method: 'POST',
                    body: formData
                });
                
                const result = await response.json();
                
                if (result.success) {
                    showAlert('success', result.message);
                    resendTimer = 60;
                    startResendTimer();
                } else {
                    showAlert('error', result.message);
                    resendBtn.disabled = false;
                    resendBtn.textContent = 'Resend Code';
                }
            } catch (error) {
                showAlert('error', 'Network error. Please try again.');
                resendBtn.disabled = false;
                resendBtn.textContent = 'Resend Code';
            }
        }
        
        function startResendTimer() {
            resendBtn.disabled = true;
            
            timerInterval = setInterval(() => {
                resendTimer--;
                timerDisplay.innerHTML = `<span class="timer">(${resendTimer}s)</span>`;
                
                if (resendTimer <= 0) {
                    clearInterval(timerInterval);
                    resendBtn.disabled = false;
                    resendBtn.textContent = 'Resend Code';
                    timerDisplay.textContent = '';
                }
            }, 1000);
        }
        
        function showAlert(type, message) {
            alertBox.className = `alert alert-${type} show`;
            alertBox.innerHTML = `
                <i class="fas fa-${type === 'success' ? 'check-circle' : 'exclamation-circle'}"></i>
                <span>${message}</span>
            `;
            
            setTimeout(() => {
                if (type === 'error') {
                    alertBox.classList.remove('show');
                }
            }, 5000);
        }
    </script>
</body>
</html>