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
    $start_time = $_POST['start_time'] ?? null;
    $end_time = $_POST['end_time'] ?? null;

    if (!$start_time || !$end_time) {
        echo json_encode(['success' => false, 'message' => 'Please provide both start and end times.']);
        exit;
    }

    try {
        $stmt = $pdo->prepare("UPDATE auctions SET start_time = ?, end_time = ?");
        $stmt->execute([$start_time, $end_time]);
        
        echo json_encode(['success' => true, 'message' => 'All auction times have been updated successfully.']);
    } catch (PDOException $e) {
        error_log("Error updating auction times: " . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'Database error. Could not update auction times.']);
    }
} else {
    echo json_encode(['success' => false, 'message' => 'Invalid request method.']);
}
