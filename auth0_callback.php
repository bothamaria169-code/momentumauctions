<?php
/**
 * Auth0 Callback Handler
 * Fixed version using cookie-based state validation
 */
session_start();
require_once 'config.php';
require_once 'auth0_config.php';

// Debug logging
error_log('=== Auth0 Callback Started ===');
error_log('GET params: ' . print_r($_GET, true));
error_log('Cookies: ' . print_r($_COOKIE, true));

// Check if we have an authorization code
if (!isset($_GET['code'])) {
    error_log('ERROR: No authorization code received');
    die('Error: No authorization code received from Auth0');
}

// Verify state to prevent CSRF attacks
// Changed from session to cookie-based validation
if (!isset($_GET['state'])) {
    error_log('ERROR: No state parameter in callback');
    die('Error: No state parameter received');
}

if (!isset($_COOKIE['auth0_state'])) {
    error_log('ERROR: No auth0_state cookie found');
    die('Error: State cookie not found. Please enable cookies and try again.');
}

if ($_GET['state'] !== $_COOKIE['auth0_state']) {
    error_log('ERROR: State mismatch - GET: ' . $_GET['state'] . ' vs COOKIE: ' . $_COOKIE['auth0_state']);
    die('Error: Invalid state parameter. Please try logging in again.');
}

error_log('State validation passed');

// Clear the state cookie
setcookie('auth0_state', '', time() - 3600, '/');

try {
    // Exchange authorization code for tokens
    error_log('Attempting token exchange...');
    $tokens = exchangeCodeForTokens($_GET['code']);
    
    if (!$tokens || !isset($tokens['access_token'])) {
        error_log('Token exchange failed: ' . print_r($tokens, true));
        die('Error: Failed to obtain access token from Auth0. Please try again.');
    }
    
    error_log('Token exchange successful');
    
    // Get user information from Auth0
    error_log('Fetching user info...');
    $userInfo = getUserInfo($tokens['access_token']);
    
    if (!$userInfo) {
        error_log('Failed to get user info');
        die('Error: Failed to retrieve user information from Auth0');
    }
    
    error_log('User info retrieved: ' . print_r($userInfo, true));
    
    // Extract user data
    $auth0_user_id = $userInfo['sub'];
    $email = $userInfo['email'] ?? '';
    $name = $userInfo['name'] ?? '';
    $picture = $userInfo['picture'] ?? '';
    
    if (empty($email)) {
        error_log('ERROR: No email provided by Auth0');
        die('Error: Email not provided by Auth0. Please ensure your Auth0 profile has an email address.');
    }
    
    error_log('Processing user: ' . $email);
    
    // Check if user exists in database
    $stmt = $pdo->prepare("SELECT * FROM users WHERE auth0_user_id = ? OR email = ?");
    $stmt->execute([$auth0_user_id, $email]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if ($user) {
        error_log('Existing user found: ID ' . $user['id']);
        
        // Update existing user
        $stmt = $pdo->prepare("
            UPDATE users 
            SET auth0_user_id = ?, 
                profile_picture = ?, 
                last_login = NOW(),
                full_name = COALESCE(NULLIF(full_name, ''), ?)
            WHERE id = ?
        ");
        $stmt->execute([$auth0_user_id, $picture, $name, $user['id']]);
        
        $userId = $user['id'];
        $userRole = $user['role'];
        $userStatus = $user['status'];
    } else {
        error_log('Creating new user for: ' . $email);
        
        // Create new user
        $stmt = $pdo->prepare("
            INSERT INTO users (auth0_user_id, email, full_name, profile_picture, role, status, last_login) 
            VALUES (?, ?, ?, ?, 'user', 'active', NOW())
        ");
        $stmt->execute([$auth0_user_id, $email, $name, $picture]);
        
        $userId = $pdo->lastInsertId();
        $userRole = 'user';
        $userStatus = 'active';
        
        error_log('New user created: ID ' . $userId);
    }
    
    // Check if user account is active
    if ($userStatus !== 'active') {
        error_log('ERROR: User account not active: ' . $userStatus);
        die('Error: Your account is not active. Please contact support.');
    }
    
    // Set session variables
    $_SESSION['user_id'] = $userId;
    $_SESSION['user_email'] = $email;
    $_SESSION['user_name'] = $name;
    $_SESSION['user_role'] = $userRole;
    $_SESSION['user_picture'] = $picture;
    $_SESSION['auth0_user_id'] = $auth0_user_id;
    $_SESSION['logged_in'] = true;
    
    error_log('Session created for user ID: ' . $userId . ' Role: ' . $userRole);
    
    // Redirect based on role
    if ($userRole === 'admin') {
        error_log('Redirecting to admin dashboard');
        header('Location: admin_dashboard.php');
    } else {
        error_log('Redirecting to index page');
        header('Location: index.php');
    }
    exit;
    
} catch (Exception $e) {
    error_log('Auth0 callback error: ' . $e->getMessage());
    error_log('Stack trace: ' . $e->getTraceAsString());
    die('Error: Authentication failed. ' . $e->getMessage());
}
?>