<?php
session_start();
require 'config.php';

// Check if user is admin
if(!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'admin') {
    header('Location: login.php');
    exit;
}

// Get all users
$search = $_GET['search'] ?? '';
$role = $_GET['role'] ?? '';
$status = $_GET['status'] ?? '';

$query = "SELECT * FROM users WHERE role != 'bot'";
$params = [];

if(!empty($search)) {
    $query .= " AND (full_name LIKE ? OR email LIKE ? OR phone LIKE ?)";
    $searchTerm = "%$search%";
    $params = array_merge($params, [$searchTerm, $searchTerm, $searchTerm]);
}

if(!empty($role) && $role !== 'all') {
    $query .= " AND role = ?";
    $params[] = $role;
}

if(!empty($status) && $status !== 'all') {
    $query .= " AND status = ?";
    $params[] = $status;
}

$query .= " ORDER BY created_at DESC";
$stmt = $pdo->prepare($query);
$stmt->execute($params);
$users = $stmt->fetchAll();

// Get statistics
$stmt = $pdo->query("SELECT COUNT(*) as total FROM users WHERE role != 'bot'");
$totalUsers = $stmt->fetch()['total'];

$stmt = $pdo->query("SELECT COUNT(*) as active FROM users WHERE status = 'active' AND role != 'bot'");
$activeUsers = $stmt->fetch()['active'];

$stmt = $pdo->query("SELECT COUNT(*) as suspended FROM users WHERE status = 'suspended' AND role != 'bot'");
$suspendedUsers = $stmt->fetch()['suspended'];

$stmt = $pdo->query("SELECT COUNT(DISTINCT user_id) as bidders FROM bids");
$totalBidders = $stmt->fetch()['bidders'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Users - Admin | Momentum Auctions</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
</head>
<body>
    <?php include 'live_ticker.php'; ?>
    <!-- Navigation -->
    <?php include __DIR__ . '/nav.php'; ?>

    <div class="container">
        <!-- Alert Box -->
        <div id="alertBox" class="alert"></div>

        <!-- Page Header -->
        <div class="page-header">
            <h1 class="page-title">
                <i class="fas fa-users"></i>
                Manage Users
            </h1>
            <button class="btn btn-primary" onclick="openAddUserModal()">
                <i class="fas fa-user-plus"></i> Add New User
            </button>
        </div>

        <!-- Statistics -->
        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-number"><?= $totalUsers ?></div>
                <div class="stat-label">Total Users</div>
            </div>
            <div class="stat-card">
                <div class="stat-number"><?= $activeUsers ?></div>
                <div class="stat-label">Active Users</div>
            </div>
            <div class="stat-card">
                <div class="stat-number"><?= $suspendedUsers ?></div>
                <div class="stat-label">Suspended Users</div>
            </div>
            <div class="stat-card">
                <div class="stat-number"><?= $totalBidders ?></div>
                <div class="stat-label">Active Bidders</div>
            </div>
        </div>

        <!-- Filters -->
        <div class="filters-card">
            <form id="filterForm" method="GET">
                <div class="filters-grid">
                    <div class="filter-group">
                        <label><i class="fas fa-search"></i> Search</label>
                        <input type="text" 
                               name="search" 
                               placeholder="Search by name, email or phone..."
                               value="<?= htmlspecialchars($search) ?>">
                    </div>
                    
                    <div class="filter-group">
                        <label><i class="fas fa-user-tag"></i> Role</label>
                        <select name="role">
                            <option value="all">All Roles</option>
                            <option value="admin" <?= $role === 'admin' ? 'selected' : '' ?>>Admin</option>
                            <option value="user" <?= $role === 'user' ? 'selected' : '' ?>>User</option>
                        </select>
                    </div>
                    
                    <div class="filter-group">
                        <label><i class="fas fa-circle"></i> Status</label>
                        <select name="status">
                            <option value="all">All Status</option>
                            <option value="active" <?= $status === 'active' ? 'selected' : '' ?>>Active</option>
                            <option value="suspended" <?= $status === 'suspended' ? 'selected' : '' ?>>Suspended</option>
                            <option value="pending" <?= $status === 'pending' ? 'selected' : '' ?>>Pending</option>
                        </select>
                    </div>
                    
                    <div class="filter-group">
                        <button type="submit" class="btn btn-primary">
                            <i class="fas fa-filter"></i> Apply Filters
                        </button>
                    </div>
                </div>
            </form>
        </div>

        <!-- Users Table -->
        <div class="users-card">
            <table>
                <thead>
                    <tr>
                        <th>User</th>
                        <th>Contact</th>
                        <th>Role</th>
                        <th>Status</th>
                        <th>Joined</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach($users as $user): 
                        $initials = substr($user['full_name'], 0, 2);
                        $joinedDate = date('M d, Y', strtotime($user['created_at']));
                    ?>
                    <tr>
                        <td>
                            <div class="user-info">
                                <div class="user-avatar"><?= strtoupper($initials) ?></div>
                                <div class="user-details">
                                    <span class="user-name"><?= htmlspecialchars($user['full_name']) ?></span>
                                    <span class="user-email"><?= htmlspecialchars($user['email']) ?></span>
                                </div>
                            </div>
                        </td>
                        <td>
                            <div class="user-details">
                                <span class="user-email"><?= htmlspecialchars($user['email']) ?></span>
                                <span class="user-phone"><?= htmlspecialchars($user['phone'] ?? 'Not provided') ?></span>
                            </div>
                        </td>
                        <td>
                            <span class="role-badge role-<?= $user['role'] ?>">
                                <?= ucfirst($user['role']) ?>
                            </span>
                        </td>
                        <td>
                            <span class="status-badge status-<?= $user['status'] ?>">
                                <?= ucfirst($user['status']) ?>
                            </span>
                        </td>
                        <td><?= $joinedDate ?></td>
                        <td>
                            <div class="action-buttons">
                                <button class="btn btn-warning btn-small" onclick="editUser(<?= $user['id'] ?>)">
                                    <i class="fas fa-edit"></i> Edit
                                </button>
                                <?php if($user['role'] !== 'admin'): ?>
                                    <?php if($user['status'] === 'active'): ?>
                                        <button class="btn btn-secondary btn-small" onclick="updateUserStatus(<?= $user['id'] ?>, 'suspended')">
                                            <i class="fas fa-ban"></i> Suspend
                                        </button>
                                    <?php else: ?>
                                        <button class="btn btn-success btn-small" onclick="updateUserStatus(<?= $user['id'] ?>, 'active')">
                                            <i class="fas fa-check"></i> Activate
                                        </button>
                                    <?php endif; ?>
                                    <button class="btn btn-danger btn-small" onclick="deleteUser(<?= $user['id'] ?>)">
                                        <i class="fas fa-trash"></i> Delete
                                    </button>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    
                    <?php if(empty($users)): ?>
                    <tr>
                        <td colspan="6" style="text-align: center; padding: 40px;">
                            <div style="font-size: 48px; color: #ddd; margin-bottom: 20px;">
                                <i class="fas fa-users-slash"></i>
                            </div>
                            <h3 style="color: var(--secondary); margin-bottom: 10px;">No Users Found</h3>
                            <p style="color: var(--gray);">Try adjusting your search filters or add new users.</p>
                        </td>
                    </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Add/Edit User Modal -->
    <div class="modal" id="userModal">
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="modal-title" id="modalTitle">Add New User</h2>
                <button class="modal-close" onclick="closeModal()">×</button>
            </div>
            <form id="userForm" class="modal-form">
                <input type="hidden" name="user_id" id="userId">
                <input type="hidden" name="action" id="formAction" value="add">
                
                <div class="form-group">
                    <label>Full Name *</label>
                    <input type="text" name="full_name" id="fullName" required>
                </div>
                
                <div class="form-group">
                    <label>Email Address *</label>
                    <input type="email" name="email" id="email" required>
                </div>
                
                <div class="form-group">
                    <label>Phone Number</label>
                    <input type="tel" name="phone" id="phone">
                </div>
                
                <div class="form-group">
                    <label>Password <?php if(isset($_GET['edit'])): ?><small>(leave blank to keep current)</small><?php endif; ?></label>
                    <input type="password" name="password" id="password" <?= !isset($_GET['edit']) ? 'required' : '' ?>>
                </div>
                
                <div class="form-group">
                    <label>Confirm Password</label>
                    <input type="password" name="confirm_password" id="confirmPassword">
                </div>
                
                <div class="form-group">
                    <label>Role</label>
                    <select name="role" id="role">
                        <option value="user">User</option>
                        <option value="admin">Admin</option>
                    </select>
                </div>
                
                <div class="form-group">
                    <label>Status</label>
                    <select name="status" id="status">
                        <option value="active">Active</option>
                        <option value="suspended">Suspended</option>
                        <option value="pending">Pending</option>
                    </select>
                </div>
                
                <div class="modal-actions">
                    <button type="submit" class="btn btn-primary" id="submitBtn">
                        <i class="fas fa-save"></i> Save User
                    </button>
                    <button type="button" class="btn btn-secondary" onclick="closeModal()">
                        <i class="fas fa-times"></i> Cancel
                    </button>
                </div>
            </form>
        </div>
    </div>

    <script>
        // Global variables
        const alertBox = document.getElementById('alertBox');
        const userModal = document.getElementById('userModal');
        const modalTitle = document.getElementById('modalTitle');
        const userForm = document.getElementById('userForm');
        const submitBtn = document.getElementById('submitBtn');
        const formAction = document.getElementById('formAction');

        // Show alert
        function showAlert(type, message, duration = 5000) {
            alertBox.className = `alert alert-${type} show`;
            alertBox.innerHTML = `
                <i class="fas fa-${type === 'success' ? 'check-circle' : 'exclamation-circle'}"></i>
                <span>${message}</span>
            `;
            
            if(duration > 0) {
                setTimeout(() => {
                    alertBox.classList.remove('show');
                }, duration);
            }
        }

        // Open add user modal
        function openAddUserModal() {
            modalTitle.textContent = 'Add New User';
            formAction.value = 'add';
            userForm.reset();
            userModal.classList.add('show');
        }

        // Edit user
        async function editUser(userId) {
            try {
                const response = await fetch(`get_user.php?id=${userId}`);
                const data = await response.json();
                
                if(data.success) {
                    const user = data.user;
                    modalTitle.textContent = 'Edit User';
                    formAction.value = 'edit';
                    
                    document.getElementById('userId').value = user.id;
                    document.getElementById('fullName').value = user.full_name;
                    document.getElementById('email').value = user.email;
                    document.getElementById('phone').value = user.phone || '';
                    document.getElementById('role').value = user.role;
                    document.getElementById('status').value = user.status;
                    
                    // Clear password fields for editing
                    document.getElementById('password').value = '';
                    document.getElementById('confirmPassword').value = '';
                    document.getElementById('password').removeAttribute('required');
                    
                    userModal.classList.add('show');
                } else {
                    showAlert('error', data.message);
                }
            } catch(error) {
                showAlert('error', 'An error occurred. Please try again.');
            }
        }

        // Close modal
        function closeModal() {
            userModal.classList.remove('show');
        }

        // Update user status
        async function updateUserStatus(userId, status) {
            const action = status === 'active' ? 'activate' : 'suspend';
            if(confirm(`Are you sure you want to ${action} this user?`)) {
                const formData = new FormData();
                formData.append('action', 'update_user_status');
                formData.append('user_id', userId);
                formData.append('status', status);
                
                try {
                    const response = await fetch('process_users.php', {
                        method: 'POST',
                        body: formData
                    });
                    
                    const result = await response.json();
                    
                    if(result.success) {
                        showAlert('success', result.message);
                        setTimeout(() => location.reload(), 1500);
                    } else {
                        showAlert('error', result.message);
                    }
                } catch(error) {
                    showAlert('error', 'An error occurred. Please try again.');
                }
            }
        }

        // Delete user
        async function deleteUser(userId) {
            if(confirm('Are you sure you want to delete this user? This action cannot be undone.')) {
                const formData = new FormData();
                formData.append('action', 'delete_user');
                formData.append('user_id', userId);
                
                try {
                    const response = await fetch('process_users.php', {
                        method: 'POST',
                        body: formData
                    });
                    
                    const result = await response.json();
                    
                    if(result.success) {
                        showAlert('success', result.message);
                        setTimeout(() => location.reload(), 1500);
                    } else {
                        showAlert('error', result.message);
                    }
                } catch(error) {
                    showAlert('error', 'An error occurred. Please try again.');
                }
            }
        }

        // Handle form submission
        userForm.addEventListener('submit', async (e) => {
            e.preventDefault();
            
            submitBtn.disabled = true;
            submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Processing...';
            
            const formData = new FormData(userForm);
            
            // Validate passwords if they are provided
            const password = formData.get('password');
            const confirmPassword = formData.get('confirm_password');
            
            if(password && password !== confirmPassword) {
                showAlert('error', 'Passwords do not match');
                submitBtn.disabled = false;
                submitBtn.innerHTML = '<i class="fas fa-save"></i> Save User';
                return;
            }
            
            try {
                const response = await fetch('process_users.php', {
                    method: 'POST',
                    body: formData
                });
                
                const result = await response.json();
                
                if(result.success) {
                    showAlert('success', result.message);
                    closeModal();
                    setTimeout(() => location.reload(), 1500);
                } else {
                    showAlert('error', result.message);
                    submitBtn.disabled = false;
                    submitBtn.innerHTML = '<i class="fas fa-save"></i> Save User';
                }
            } catch(error) {
                showAlert('error', 'An error occurred. Please try again.');
                submitBtn.disabled = false;
                submitBtn.innerHTML = '<i class="fas fa-save"></i> Save User';
            }
        });

        // Check for URL parameters
        const urlParams = new URLSearchParams(window.location.search);
        if(urlParams.get('message')) {
            showAlert('success', urlParams.get('message'));
        }
    </script>
</body>
</html>