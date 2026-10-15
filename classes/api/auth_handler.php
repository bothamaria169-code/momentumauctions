<?php
// FILE: api/auth_handler.php
error_reporting(E_ALL);
ini_set('display_errors', 1);

session_start();

// Check if config.php exists
if (!file_exists('../config.php')) {
    die(json_encode(['success' => false, 'message' => 'Config file not found']));
}

require_once '../config.php';

// Check if we can connect to database
try {
    $pdo->query("SELECT 1");
} catch (PDOException $e) {
    die(json_encode(['success' => false, 'message' => 'Database connection failed: ' . $e->getMessage()]));
}

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *'); // For development

// Log the request for debugging
error_log("Auth Handler - Action: " . ($_POST['action'] ?? 'none'));

$action = $_POST['action'] ?? null;

if (!$action) {
    echo json_encode(['success' => false, 'message' => 'No action specified.']);
    exit;
}

$response = ['success' => false, 'message' => 'Action failed.'];

try {
    switch ($action) {
        
        case 'login':
            $email = $_POST['email'] ?? null;
            $password = $_POST['password'] ?? null;
            
            error_log("Login attempt for: " . $email);
            
            if (!$email || !$password) {
                $response['message'] = 'Please fill all fields.';
                break;
            }
            
            // Check user
            $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ?");
            $stmt->execute([$email]);
            $user = $stmt->fetch();
            
            if (!$user) {
                $response['message'] = 'Invalid email or password.';
                break;
            }
            
            if (!password_verify($password, $user['password'])) {
                $response['message'] = 'Invalid email or password.';
                break;
            }
            
            // Check if user is verified
            if (isset($user['is_verified']) && !$user['is_verified']) {
                $response['message'] = 'Please verify your email first.';
                break;
            }
            
            // Set session
            $_SESSION['user_id'] = $user['id'];
            $_SESSION['user_name'] = $user['full_name'];
            $_SESSION['user_role'] = $user['role'];
            $_SESSION['user_email'] = $user['email'];
            
            $response = [
                'success' => true,
                'message' => 'Login successful!',
                'role' => $user['role'],
                'name' => $user['full_name']
            ];
            break;
            
        case 'register':
            $fullName = $_POST['fullName'] ?? null;
            $email = $_POST['email'] ?? null;
            $phone = $_POST['phone'] ?? null;
            $password = $_POST['password'] ?? null;
            
            error_log("Registration attempt: " . $email);
            
            if (!$fullName || !$email || !$password) {
                $response['message'] = 'All fields are required.';
                break;
            }
            
            // Check if email exists
            $stmt = $pdo->prepare("SELECT id FROM users WHERE email = ?");
            $stmt->execute([$email]);
            if ($stmt->fetch()) {
                $response['message'] = 'Email already registered.';
                break;
            }
            
            // Generate OTP
            $otp = str_pad(random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            $otp_expiry = date('Y-m-d H:i:s', strtotime('+10 minutes'));
            
            // Insert user
            $hashed_password = password_hash($password, PASSWORD_DEFAULT);
            $stmt = $pdo->prepare("
                INSERT INTO users (full_name, email, phone, password, role) 
                VALUES (?, ?, ?, ?, 'user')
            ");
            
            if ($stmt->execute([$fullName, $email, $phone, $hashed_password])) {
                $userId = $pdo->lastInsertId();
                
                // Store OTP in session for testing (in production, send via email)
                $_SESSION['otp_' . $email] = $otp;
                
                $response = [
                    'success' => true,
                    'message' => 'Registration successful!',
                    'email' => $email,
                    'otp' => $otp, // For testing only
                    'redirect' => 'verify_otp.php?email=' . urlencode($email)
                ];
            } else {
                $response['message'] = 'Registration failed. Please try again.';
                error_log("Registration failed for: " . $email);
            }
            break;
            
        case 'verify_otp':
            $email = $_POST['email'] ?? null;
            $otp = $_POST['otp'] ?? null;
            
            if (!$email || !$otp) {
                $response['message'] = 'Invalid verification data.';
                break;
            }
            
            // Check OTP from session (for testing)
            $sessionOtp = $_SESSION['otp_' . $email] ?? null;
            
            if ($sessionOtp && $sessionOtp === $otp) {
                // Mark as verified
                $stmt = $pdo->prepare("UPDATE users SET is_verified = 1 WHERE email = ?");
                $stmt->execute([$email]);
                
                // Get user data
                $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ?");
                $stmt->execute([$email]);
                $user = $stmt->fetch();
                
                if ($user) {
                    // Auto login after verification
                    $_SESSION['user_id'] = $user['id'];
                    $_SESSION['user_name'] = $user['full_name'];
                    $_SESSION['user_role'] = $user['role'];
                    $_SESSION['user_email'] = $user['email'];
                    
                    $response = [
                        'success' => true,
                        'message' => 'Email verified successfully!',
                        'role' => $user['role']
                    ];
                } else {
                    $response['message'] = 'User not found.';
                }
            } else {
                $response['message'] = 'Invalid OTP code.';
            }
            break;
            
        case 'resend_otp':
            $email = $_POST['email'] ?? null;
            
            if (!$email) {
                $response['message'] = 'Email required.';
                break;
            }
            
            // Generate new OTP
            $otp = str_pad(random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            
            // Store in session
            $_SESSION['otp_' . $email] = $otp;
            
            $response = [
                'success' => true,
                'message' => 'New verification code sent to your email.',
                'otp' => $otp // For testing
            ];
            break;
            
        default:
            $response['message'] = 'Unknown action: ' . $action;
            break;
    }
} catch (Exception $e) {
    $response['message'] = 'Server error: ' . $e->getMessage();
    error_log("Auth handler error: " . $e->getMessage());
}

echo json_encode($response);
exit;
?>