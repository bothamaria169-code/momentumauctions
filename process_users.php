<?php
session_start();
require 'config.php';

header('Content-Type: application/json');

// Check if user is admin
if(!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'admin') {
    echo json_encode(['success' => false, 'message' => 'Unauthorized access']);
    exit;
}

$action = $_POST['action'] ?? '';

switch($action) {
    case 'add':
    case 'edit':
        handleAddEditUser();
        break;
        
    case 'update_user_status':
        updateUserStatus();
        break;
        
    case 'delete_user':
        deleteUser();
        break;
        
    default:
        echo json_encode(['success' => false, 'message' => 'Invalid action']);
}

function handleAddEditUser() {
    global $pdo;
    
    $userId = $_POST['user_id'] ?? null;
    $fullName = trim($_POST['full_name']);
    $email = trim($_POST['email']);
    $phone = trim($_POST['phone'] ?? '');
    $password = $_POST['password'] ?? '';
    $role = $_POST['role'] ?? 'user';
    $status = $_POST['status'] ?? 'active';
    $isEdit = !empty($userId);
    
    // Validation
    if(empty($fullName) || empty($email)) {
        echo json_encode(['success' => false, 'message' => 'Full name and email are required']);
        return;
    }
    
    if(!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        echo json_encode(['success' => false, 'message' => 'Invalid email format']);
        return;
    }
    
    // Check if email already exists (for new users or when email is changed)
    $checkEmailStmt = $pdo->prepare("SELECT id FROM users WHERE email = ? AND id != ?");
    $checkEmailStmt->execute([$email, $userId ?? 0]);
    if($checkEmailStmt->fetch()) {
        echo json_encode(['success' => false, 'message' => 'Email already exists']);
        return;
    }
    
    if($isEdit) {
        // Update existing user
        if(!empty($password)) {
            // Update with new password
            $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
            $stmt = $pdo->prepare("
                UPDATE users 
                SET full_name = ?, email = ?, phone = ?, password = ?, role = ?, status = ?, updated_at = NOW() 
                WHERE id = ?
            ");
            $stmt->execute([$fullName, $email, $phone, $hashedPassword, $role, $status, $userId]);
        } else {
            // Update without changing password
            $stmt = $pdo->prepare("
                UPDATE users 
                SET full_name = ?, email = ?, phone = ?, role = ?, status = ?, updated_at = NOW() 
                WHERE id = ?
            ");
            $stmt->execute([$fullName, $email, $phone, $role, $status, $userId]);
        }
        
        echo json_encode(['success' => true, 'message' => 'User updated successfully']);
    } else {
        // Create new user
        if(empty($password)) {
            echo json_encode(['success' => false, 'message' => 'Password is required for new users']);
            return;
        }
        
        $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
        $stmt = $pdo->prepare("
            INSERT INTO users (full_name, email, phone, password, role, status, created_at, updated_at) 
            VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())
        ");
        
        try {
            $stmt->execute([$fullName, $email, $phone, $hashedPassword, $role, $status]);
            echo json_encode(['success' => true, 'message' => 'User created successfully']);
        } catch(PDOException $e) {
            echo json_encode(['success' => false, 'message' => 'Error creating user: ' . $e->getMessage()]);
        }
    }
}

function updateUserStatus() {
    global $pdo;
    
    $userId = $_POST['user_id'];
    $status = $_POST['status'];
    
    $stmt = $pdo->prepare("UPDATE users SET status = ?, updated_at = NOW() WHERE id = ?");
    $stmt->execute([$status, $userId]);
    
    $action = $status === 'active' ? 'activated' : 'suspended';
    echo json_encode(['success' => true, 'message' => "User {$action} successfully"]);
}

function deleteUser() {
    global $pdo;
    
    $userId = $_POST['user_id'];
    
    // Check if user has any bids
    $checkBidsStmt = $pdo->prepare("SELECT COUNT(*) FROM bids WHERE user_id = ?");
    $checkBidsStmt->execute([$userId]);
    $hasBids = $checkBidsStmt->fetchColumn() > 0;
    
    if($hasBids) {
        echo json_encode(['success' => false, 'message' => 'Cannot delete user with existing bids. Suspend instead.']);
        return;
    }
    
    $stmt = $pdo->prepare("DELETE FROM users WHERE id = ?");
    $stmt->execute([$userId]);
    
    echo json_encode(['success' => true, 'message' => 'User deleted successfully']);
}
?>