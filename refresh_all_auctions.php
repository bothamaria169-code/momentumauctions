<?php
session_start();
require 'config.php';

header('Content-Type: application/json');

// Check if user is admin
if(!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'admin') {
    echo json_encode(['success' => false, 'message' => 'Unauthorized access.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $stmt = $pdo->prepare("
            UPDATE auctions
            SET
                status     = 'active',
                start_time = NOW(),
                end_time   = DATE_ADD(NOW(), INTERVAL 14 DAY),
                is_sold    = 0
            WHERE is_sold = 0
        ");
        $stmt->execute();

        echo json_encode(['success' => true, 'message' => $stmt->rowCount() . ' vehicle(s) refreshed successfully.']);
    } catch (PDOException $e) {
        error_log("Error refreshing all auctions: " . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'Database error. Could not refresh vehicles.']);
    }
} else {
    echo json_encode(['success' => false, 'message' => 'Invalid request method.']);
}
