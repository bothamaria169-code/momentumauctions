<?php
/**
 * Enhanced Logout Handler
 * Supports both Auth0 and traditional logout
 */

session_start();
require_once 'auth0_config.php';

// Log the logout attempt
error_log('=== Logout Process Started ===');
error_log('Session ID: ' . session_id());
error_log('User ID: ' . ($_SESSION['user_id'] ?? 'NOT SET'));
error_log('Auth0 User: ' . (isset($_SESSION['auth0_user_id']) ? 'YES' : 'NO'));

// Check if user logged in via Auth0
$isAuth0User = isset($_SESSION['auth0_user_id']);

// Store whether it was Auth0 before clearing session
if ($isAuth0User) {
    error_log('User logged in via Auth0 - will redirect to Auth0 logout');
} else {
    error_log('User logged in via traditional method - local logout only');
}

// Clear all session variables
$_SESSION = array();

// Destroy the session cookie
if (ini_get("session.use_cookies")) {
    $params = session_get_cookie_params();
    setcookie(
        session_name(),
        '',
        time() - 42000,
        $params["path"],
        $params["domain"],
        $params["secure"],
        $params["httponly"]
    );
}

// Destroy the session
session_destroy();

error_log('Session destroyed successfully');

// Clear any browser cache
header("Cache-Control: no-cache, no-store, must-revalidate");
header("Pragma: no-cache");
header("Expires: 0");

// If user was logged in via Auth0, redirect to Auth0 logout
if ($isAuth0User) {
    $auth0LogoutUrl = getAuth0LogoutUrl();
    error_log('Redirecting to Auth0 logout: ' . $auth0LogoutUrl);
    header('Location: ' . $auth0LogoutUrl);
    exit;
} else {
    // Regular logout - redirect to login page
    error_log('Redirecting to login page');
    header('Location: login.php?message=' . urlencode('Successfully logged out'));
    exit;
}
?>