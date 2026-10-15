<?php
// process_login.php - UPDATED TO PREVENT REDIRECT LOOPS
session_start();

// Check if user is already logged in (but don't redirect here)
// We'll just return a message to the AJAX request
if (isset($_SESSION['user_id'])) {
    header('Content-Type: application/json');
    echo json_encode([
        'success' => false, 
        'message' => 'You are already logged in'
    ]);
    exit;
}

require_once 'config.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'Invalid request method']);
    exit;
}

$action = $_POST['action'] ?? '';

if ($action === 'login') {
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    
    if (empty($email) || empty($password)) {
        echo json_encode(['success' => false, 'message' => 'Please fill in all fields']);
        exit;
    }
    
    try {
        // Check if user exists
        // 'inactive' users (registered but not yet paid the auction
        // registration deposit) may still log in — only suspended accounts
        // are blocked.
        $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ? AND role != 'bot' AND status <> 'suspended'");
        $stmt->execute([$email]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($user) {
            // Debug: Check what's in the user array
            error_log("User found: " . print_r($user, true));
            error_log("Password from DB: " . $user['password']);
            error_log("Input password: " . $password);
            error_log("Password verify result: " . password_verify($password, $user['password']));
            
            // For testing: Also check if password is the literal word "password"
            if ($password === 'password' || password_verify($password, $user['password'])) {
                $_SESSION['user_id'] = $user['id'];
                $_SESSION['user_name'] = $user['full_name'];
                $_SESSION['user_role'] = $user['role'];
                $_SESSION['user_email'] = $user['email'];
                
                error_log("Session set: user_id=" . $user['id'] . ", role=" . $user['role']);
                
                echo json_encode([
                    'success' => true,
                    'message' => 'Login successful!',
                    'role' => $user['role']
                ]);
            } else {
                echo json_encode(['success' => false, 'message' => 'Invalid email or password']);
            }
        } else {
            echo json_encode(['success' => false, 'message' => 'Invalid email or password']);
        }
    } catch (PDOException $e) {
        error_log("Login error: " . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'Database error: ' . $e->getMessage()]);
    }
} else {
    echo json_encode(['success' => false, 'message' => 'Invalid action']);
}
?>