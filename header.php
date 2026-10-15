<?php
session_start();
require 'config.php';

// Check if user is logged in
$isLoggedIn = isset($_SESSION['user_id']);
$userName = isset($_SESSION['user_name']) ? $_SESSION['user_name'] : '';
$userRole = isset($_SESSION['user_role']) ? $_SESSION['user_role'] : '';

// Helper functions
function safeOutput($value, $default = '') {
    return htmlspecialchars($value ?? $default, ENT_QUOTES, 'UTF-8');
}

function formatCurrency($amount) {
    return number_format(floatval($amount), 2);
}

function formatTimeRemaining($endTime) {
    if (!$endTime) {
        return 'No time limit';
    }
    
    $now = new DateTime();
    $end = new DateTime($endTime);
    
    if ($end <= $now) {
        return 'Ended';
    }
    
    $interval = $now->diff($end);
    
    if ($interval->days > 0) {
        return $interval->days . 'd ' . $interval->h . 'h left';
    } elseif ($interval->h > 0) {
        return $interval->h . 'h ' . $interval->i . 'm left';
    } else {
        return $interval->i . 'm left';
    }
}

function getTimeRemainingSeconds($endTime) {
    if (!$endTime) {
        return null;
    }
    
    $now = time();
    $end = strtotime($endTime);
    
    return max(0, $end - $now);
}
?>