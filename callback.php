<?php
/**
 * Auth0 Callback Handler - Fixed Version
 * Handles session state properly
 */

// Configure session BEFORE starting it
ini_set('session.cookie_samesite', 'Lax');
ini_set('session.cookie_httponly', 1);
ini_set('session.use_strict_mode', 1);
ini_set('session.use_cookies', 1);
ini_set('session.use_only_cookies', 1);

// Start session
session_start();

require_once 'config.php';
require_once 'auth0_config.php';

// Enhanced logging
error_log('=== Auth0 Callback Started ===');
error_log('Session ID: ' . session_id());
error_log('Session data: ' . print_r($_SESSION, true));
error_log('GET parameters: ' . print_r($_GET, true));
error_log('Cookies: ' . print_r($_COOKIE, true));

// Check for error from Auth0
if (isset($_GET['error'])) {
    $error = $_GET['error'];
    $errorDescription = $_GET['error_description'] ?? 'No description provided';
    error_log('Auth0 returned error: ' . $error . ' - ' . $errorDescription);
    die('Authentication Error: ' . htmlspecialchars($error) . '<br>Description: ' . htmlspecialchars($errorDescription));
}

// Check if we have an authorization code
if (!isset($_GET['code'])) {
    error_log('ERROR: No authorization code received');
    die('Error: No authorization code received from Auth0.');
}

$authCode = $_GET['code'];
error_log('Authorization code received: ' . substr($authCode, 0, 20) . '...');

// Check for state parameter
if (!isset($_GET['state'])) {
    error_log('ERROR: No state parameter in callback');
    die('Error: No state parameter received.');
}

$receivedState = $_GET['state'];
error_log('Received state: ' . $receivedState);

// Check if session state exists
if (!isset($_SESSION['auth0_state'])) {
    error_log('ERROR: No auth0_state in session');
    error_log('Available session keys: ' . print_r(array_keys($_SESSION), true));
    
    // Show helpful error page
    ?>
    <!DOCTYPE html>
    <html>
    <head>
        <title>Session Error</title>
        <style>
            body { font-family: Arial; max-width: 600px; margin: 50px auto; padding: 20px; }
            .error { background: #f8d7da; color: #721c24; padding: 20px; border-radius: 5px; border-left: 4px solid #dc3545; }
            .solution { background: #d4edda; color: #155724; padding: 20px; border-radius: 5px; margin-top: 20px; }
            code { background: #f4f4f4; padding: 2px 6px; border-radius: 3px; }
            h2 { margin-top: 0; }
        </style>
    </head>
    <body>
        <div class="error">
            <h2>❌ Session State Lost</h2>
            <p>Your session state was not preserved during the Auth0 redirect.</p>
            <p><strong>Session ID:</strong> <?= session_id() ?></p>
            <p><strong>Received State:</strong> <?= htmlspecialchars($receivedState) ?></p>
        </div>
        
        <div class="solution">
            <h2>🔧 Solutions to Try:</h2>
            <ol>
                <li><strong>Check php.ini session settings:</strong>
                    <ul>
                        <li><code>session.cookie_samesite = Lax</code></li>
                        <li><code>session.save_path</code> is writable</li>
                    </ul>
                </li>
                <li><strong>Clear your browser cookies and try again</strong></li>
                <li><strong>Try in a different browser or incognito mode</strong></li>
                <li><strong>Check if sessions are working:</strong> Visit <a href="test_session.php">test_session.php</a></li>
            </ol>
        </div>
        
        <p style="text-align: center; margin-top: 30px;">
            <a href="login.php" style="background: #c8102e; color: white; padding: 12px 24px; text-decoration: none; border-radius: 5px; display: inline-block;">← Back to Login</a>
        </p>
    </body>
    </html>
    <?php
    exit;
}

$sessionState = $_SESSION['auth0_state'];
error_log('Session state: ' . $sessionState);

// Verify state matches
if ($receivedState !== $sessionState) {
    error_log('ERROR: State mismatch');
    error_log('Received: ' . $receivedState);
    error_log('Expected: ' . $sessionState);
    die('Error: Invalid state parameter. Possible CSRF attack detected.');
}

error_log('✓ State verification passed');

// Clear the state from session
unset($_SESSION['auth0_state']);

try {
    // Exchange authorization code for tokens
    error_log('Attempting token exchange...');
    $tokens = exchangeCodeForTokens($authCode);
    
    if (!$tokens || !isset($tokens['access_token'])) {
        error_log('ERROR: Token exchange failed');
        error_log('Token response: ' . print_r($tokens, true));
        die('Error: Failed to obtain access token from Auth0.');
    }
    
    error_log('✓ Access token obtained');
    
    // Get user information from Auth0
    error_log('Fetching user information...');
    $userInfo = getUserInfo($tokens['access_token']);
    
    if (!$userInfo) {
        error_log('ERROR: Failed to get user info');
        die('Error: Failed to retrieve user information from Auth0');
    }
    
    error_log('✓ User info retrieved: ' . print_r($userInfo, true));
    
    // Extract user data
    $auth0_user_id = $userInfo['sub'] ?? null;
    $email = $userInfo['email'] ?? '';
    $name = $userInfo['name'] ?? '';
    $picture = $userInfo['picture'] ?? '';
    
    if (!$auth0_user_id) {
        die('Error: User ID not provided by Auth0');
    }
    
    if (empty($email)) {
        die('Error: Email not provided by Auth0.');
    }
    
    error_log('Processing user: ' . $email);
    
    // Check if user exists in database
    $stmt = $pdo->prepare("SELECT * FROM users WHERE auth0_user_id = ? OR email = ?");
    $stmt->execute([$auth0_user_id, $email]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if ($user) {
        // Update existing user
        error_log('Updating existing user ID: ' . $user['id']);
        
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
        // Create new user
        error_log('Creating new user: ' . $email);
        
        $stmt = $pdo->prepare("
            INSERT INTO users (auth0_user_id, email, full_name, profile_picture, role, status, last_login) 
            VALUES (?, ?, ?, ?, 'user', 'active', NOW())
        ");
        $stmt->execute([$auth0_user_id, $email, $name, $picture]);
        
        $userId = $pdo->lastInsertId();
        $userRole = 'user';
        $userStatus = 'active';
        
        error_log('New user created with ID: ' . $userId);
    }
    
    // Check if user account is active
    if ($userStatus !== 'active') {
        error_log('ERROR: User account not active. Status: ' . $userStatus);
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
    
    error_log('✓ Session variables set for user ID: ' . $userId);
    error_log('✓ User role: ' . $userRole);
    
    // Redirect based on role
    if ($userRole === 'admin') {
        error_log('Redirecting to admin dashboard');
        header('Location: admin_dashboard.php');
    } else {
        error_log('Redirecting to index page');
        header('Location: index.php');
    }
    exit;
    
} catch (PDOException $e) {
    error_log('Database error: ' . $e->getMessage());
    die('Error: Database error occurred. Please contact support.');
} catch (Exception $e) {
    error_log('Auth0 callback error: ' . $e->getMessage());
    error_log('Stack trace: ' . $e->getTraceAsString());
    die('Error: Authentication failed. ' . htmlspecialchars($e->getMessage()));
}
?>