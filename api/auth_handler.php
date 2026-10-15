<?php
// FILE: api/auth_handler.php
header('Content-Type: application/json');

// Start session only if not already started
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Include database config
require_once '../config.php';

$response = ['success' => false, 'message' => ''];

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        throw new Exception('Invalid request method');
    }

    $action = $_POST['action'] ?? '';

    if ($action === 'login') {
        $email = $_POST['email'] ?? '';
        $password = $_POST['password'] ?? '';

        // Validate input
        if (empty($email) || empty($password)) {
            throw new Exception('Please fill in all fields');
        }

        // Check user
        $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ?");
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if (!$user) {
            throw new Exception('Invalid email or password');
        }

        // Verify password
        if (!password_verify($password, $user['password'])) {
            throw new Exception('Invalid email or password');
        }

        // Check if user is active
        if ($user['status'] !== 'active') {
            throw new Exception('Account is suspended. Please contact administrator.');
        }

        // Set session data
        $_SESSION['user_id'] = $user['id'];
        $_SESSION['user_name'] = $user['full_name'] ?? $user['name'];
        $_SESSION['user_role'] = $user['role'];
        $_SESSION['user_email'] = $user['email'];

        // Return success
        $response['success'] = true;
        $response['message'] = 'Login successful!';
        $response['role'] = $user['role'];
        $response['redirect'] = $user['role'] === 'admin' ? 'admin_dashboard.php' : 'index.php';

    } else {
        throw new Exception('Invalid action');
    }

} catch (Exception $e) {
    $response['message'] = $e->getMessage();
} catch (PDOException $e) {
    $response['message'] = 'Database error: ' . $e->getMessage();
}

// Ensure no output before this point
echo json_encode($response);
exit();