<?php
require_once 'config/database.php';
require_once 'config/session.php';
require_once 'config/rate_limiter.php';
require_once 'config/error_handler.php';
require_once 'config/password_reset.php';

// Admins manage users fully. Managers may open the page to remove cashier/viewer accounts only.
requireLogin();
if (!isAdmin() && !hasRole(['manager'])) {
    header("Location: dashboard.php?error=Access denied");
    exit();
}
$isAdminUser = isAdmin();

/** Who may delete whom: admins anyone but themselves; managers only cashiers and viewers. */
function umCanDelete(array $target): bool
{
    if ((int)$target['id'] === (int)($_SESSION['user_id'] ?? 0)) {
        return false;
    }
    if (isAdmin()) {
        return true;
    }
    return hasRole(['manager']) && in_array($target['role'], ['cashier', 'viewer'], true);
}

$database = new Database();
$db = $database->getConnection();
$rateLimiter = new RateLimiter($db);

// Check if database is properly set up
try {
    $db_check = $db->query("SHOW TABLES LIKE 'users'");
    if ($db_check->rowCount() == 0) {
        die('<div class="alert alert-warning m-3">
            <h4>Database Setup Required</h4>
            <p>The database tables have not been created yet.</p>
            <p class="mb-0">Import <code>database/inventory_db.sql</code> into MySQL (for example with HeidiSQL in Laragon), then reload this page.</p>
        </div>');
    }
    
    // Check if users table has required columns
    $columns_check = $db->query("SHOW COLUMNS FROM users");
    $existing_columns = $columns_check->fetchAll(PDO::FETCH_COLUMN);
    $required_columns = ['email', 'first_name', 'last_name', 'status', 'created_by'];
    $missing_columns = array_diff($required_columns, $existing_columns);
    
    if (!empty($missing_columns)) {
        die('<div class="alert alert-warning m-3">
            <h4>Database Update Required</h4>
            <p>The users table is missing required columns: ' . implode(', ', $missing_columns) . '</p>
            <p>Please update your database:</p>
            <p class="mb-0">Import the latest <code>database/inventory_db.sql</code> or run the files in <code>database/migrations/</code>, then reload this page.</p>
        </div>');
    }
    
} catch (Exception $e) {
    die('<div class="alert alert-danger m-3">
        <h4>Database Connection Error</h4>
        <p>Could not connect to the database. Please check your database configuration.</p>
        <small>' . htmlspecialchars($e->getMessage()) . '</small>
    </div>');
}

// Rate limiting function
function checkRateLimit($action, $maxAttempts = 5, $timeWindow = 300) {
    global $rateLimiter;
    return $rateLimiter->checkLimit($action, $maxAttempts, $timeWindow);
}

// Simple table creation without foreign key constraints
try {
    // First, let's check if the users table exists and get its structure
    $table_exists = $db->query("SHOW TABLES LIKE 'users'")->rowCount() > 0;
    
    if ($table_exists) {
        // Check current ENUM values (MySQL only; on PostgreSQL role is a plain text column)
        $columns = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql'
            ? false
            : $db->query("SHOW COLUMNS FROM users WHERE Field = 'role'")->fetch(PDO::FETCH_ASSOC);
        if ($columns) {
            error_log("Current role column definition: " . $columns['Type']);
            
            // If the ENUM doesn't have the right values, fix it
            if (strpos($columns['Type'], 'manager') === false || strpos($columns['Type'], 'cashier') === false) {
                error_log("Fixing role ENUM values...");
                $db->exec("ALTER TABLE users MODIFY COLUMN role ENUM('admin', 'manager', 'cashier', 'viewer') DEFAULT 'cashier'");
                error_log("Role ENUM fixed");
            }
        }
    } else {
        // Create table with proper ENUM
        $db->exec("CREATE TABLE users (
            id INT AUTO_INCREMENT PRIMARY KEY,
            username VARCHAR(50) UNIQUE NOT NULL,
            email VARCHAR(100) UNIQUE NOT NULL,
            password VARCHAR(255) NOT NULL,
            role ENUM('admin', 'manager', 'cashier', 'viewer') DEFAULT 'cashier',
            first_name VARCHAR(50),
            last_name VARCHAR(50),
            phone VARCHAR(20),
            status ENUM('active', 'inactive', 'suspended') DEFAULT 'active',
            last_login TIMESTAMP NULL,
            failed_login_attempts INT DEFAULT 0,
            locked_until TIMESTAMP NULL,
            two_factor_enabled BOOLEAN DEFAULT FALSE,
            two_factor_secret VARCHAR(32) NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            created_by INT NULL
        )");
        error_log("Users table created with proper ENUM");
    }
    
    $db->exec("CREATE TABLE IF NOT EXISTS user_permissions (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        permission VARCHAR(50) NOT NULL,
        granted_by INT NULL,
        granted_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY unique_user_permission (user_id, permission)
    )");
    
    $db->exec("CREATE TABLE IF NOT EXISTS user_activity_log (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NULL,
        action VARCHAR(100) NOT NULL,
        details TEXT NULL,
        ip_address VARCHAR(45),
        user_agent TEXT,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_user_date (user_id, created_at),
        INDEX idx_action (action)
    )");
    
    $db->exec("CREATE TABLE IF NOT EXISTS rate_limits (
        id INT AUTO_INCREMENT PRIMARY KEY,
        ip_address VARCHAR(45) NOT NULL,
        action VARCHAR(50) NOT NULL,
        attempts INT DEFAULT 1,
        last_attempt TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        blocked_until TIMESTAMP NULL,
        INDEX idx_ip_action (ip_address, action),
        INDEX idx_blocked_until (blocked_until)
    )");
    
} catch (Exception $e) {
    error_log("User management tables creation error: " . $e->getMessage());
}

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!checkRateLimit('user_management', 20, 300)) {
        die('Too many requests. Please wait before trying again.');
    }
    
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        die('Invalid CSRF token');
    }
    
    try {
        // Only administrators may create users, edit accounts or reset passwords.
        if (!$isAdminUser && in_array($_POST['action'], ['create_user', 'update_user', 'change_password'], true)) {
            throw new RuntimeException('Only administrators can create or edit user accounts.');
        }

        if ($_POST['action'] === 'dismiss_reset_request') {
            if (!$isAdminUser) {
                throw new RuntimeException('Only administrators can handle password requests.');
            }
            prEnsure($db);
            prClose($db, (int)($_POST['user_id'] ?? 0), 'dismissed', (int)($_POST['request_id'] ?? 0));
            logUserActivity('password_reset_dismissed', 'Dismissed a forgot-password request.');
            header('Location: user_management.php?success=' . urlencode('Request dismissed.'));
            exit();
        }

        if ($_POST['action'] === 'clear_activity') {
            if (!$isAdminUser) {
                throw new RuntimeException('Only administrators can clear the activity log.');
            }
            $range = $_POST['clear_range'] ?? 'all';
            $days = ['7' => 7, '30' => 30, '90' => 90][$range] ?? 0;
            if ($days > 0) {
                $stmt = $db->prepare('DELETE FROM user_activity_log WHERE created_at < DATE_SUB(NOW(), INTERVAL ? DAY)');
                $stmt->execute([$days]);
                $label = "older than {$days} days";
            } else {
                $stmt = $db->query('DELETE FROM user_activity_log');
                $label = 'all';
            }
            $n = $stmt->rowCount();
            header('Location: user_management.php?success=' . urlencode("Cleared {$n} activity record" . ($n === 1 ? '' : 's') . " ({$label})."));
            exit();
        }

        if ($_POST['action'] === 'delete_user') {
            $user_id = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!$user_id) {
                throw new InvalidArgumentException('Select a valid user.');
            }
            if ((int)$user_id === (int)$_SESSION['user_id']) {
                throw new RuntimeException('You cannot delete your own account.');
            }
            $stmt = $db->prepare('SELECT id, username, first_name, last_name, role, status, deleted_at FROM users WHERE id = ?');
            $stmt->execute([$user_id]);
            $target = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$target || !empty($target['deleted_at'])) {
                throw new RuntimeException('That user was not found or has already been removed.');
            }
            if (!umCanDelete($target)) {
                throw new RuntimeException('Managers can only delete cashier and viewer accounts.');
            }
            if ($target['role'] === 'admin') {
                $admins = $db->prepare("SELECT COUNT(*) FROM users WHERE role = 'admin' AND status = 'active' AND deleted_at IS NULL AND id <> ?");
                $admins->execute([$user_id]);
                if ((int)$admins->fetchColumn() === 0) {
                    throw new RuntimeException('You cannot delete the last administrator.');
                }
            }

            // Does this person appear in sales, stock or customer-message history?
            $historyColumns = [
                ['invoices', 'created_by'], ['inventory_logs', 'user_id'], ['purchase_orders', 'created_by'],
                ['stock_transfers', 'requested_by'], ['stock_transfers', 'approved_by'], ['comm_messages', 'sent_by_user_id'],
            ];
            $hasHistory = false;
            foreach ($historyColumns as [$table, $column]) {
                $exists = $db->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?');
                $exists->execute([$table, $column]);
                if ((int)$exists->fetchColumn() === 0) {
                    continue;
                }
                $count = $db->prepare("SELECT COUNT(*) FROM `$table` WHERE `$column` = ?");
                $count->execute([$user_id]);
                if ((int)$count->fetchColumn() > 0) {
                    $hasHistory = true;
                    break;
                }
            }

            $displayName = trim($target['first_name'] . ' ' . $target['last_name']) ?: $target['username'];
            $db->beginTransaction();
            if ($hasHistory) {
                // Keep the account row so past invoices and stock records still show who did them.
                $db->prepare(
                    "UPDATE users SET status = 'inactive', deleted_at = NOW(), email = NULL, two_factor_secret = NULL, two_factor_enabled = 0,
                            password = ?, username = CONCAT(LEFT(username, 30), ' (removed #', id, ')')
                     WHERE id = ?"
                )->execute([password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT), $user_id]);
                $db->prepare('DELETE FROM user_permissions WHERE user_id = ?')->execute([$user_id]);
                $db->prepare('DELETE FROM notifications WHERE user_id = ?')->execute([$user_id]);
                try {
                    $db->prepare('UPDATE comm_conversations SET assigned_user_id = NULL WHERE assigned_user_id = ?')->execute([$user_id]);
                } catch (PDOException $e) {
                    // Communication Centre not installed.
                }
                $message = "$displayName has been removed. They can no longer sign in; their past sales and stock records are kept.";
            } else {
                // No history: remove the account and its personal rows (not relying on database cascades).
                $db->prepare('DELETE FROM user_permissions WHERE user_id = ?')->execute([$user_id]);
                $db->prepare('DELETE FROM notifications WHERE user_id = ?')->execute([$user_id]);
                $db->prepare('DELETE FROM users WHERE id = ?')->execute([$user_id]);
                $message = "$displayName has been deleted.";
            }
            $db->commit();

            logUserActivity('delete_user', ($hasHistory ? 'Removed' : 'Deleted') . " account: {$target['username']} ({$target['role']})");
            header('Location: user_management.php?success=' . urlencode($message));
            exit();
        }

        if ($_POST['action'] === 'create_user') {
            $validation_rules = [
                'username' => ['required' => true, 'min_length' => 3, 'max_length' => 50],
                'email' => ['required' => true, 'type' => 'email'],
                'password' => ['required' => true, 'min_length' => 8],
                'first_name' => ['required' => true, 'max_length' => 50],
                'last_name' => ['required' => true, 'max_length' => 50],
                'role' => ['required' => true]
            ];
            
            $errors = ErrorHandler::validateInput($_POST, $validation_rules);
            if (!empty($errors)) {
                throw new Exception("Validation failed: " . implode(', ', $errors));
            }
            
            // Validate role is one of the allowed values
            $allowed_roles = ['admin', 'manager', 'cashier', 'viewer'];
            if (!in_array($_POST['role'], $allowed_roles, true)) {
                throw new InvalidArgumentException('Choose a valid user role.');
            }
            
            // Check if username or email already exists
            $stmt = $db->prepare("SELECT id FROM users WHERE username = ? OR email = ?");
            $stmt->execute([$_POST['username'], $_POST['email']]);
            if ($stmt->fetch()) {
                throw new Exception("Username or email already exists");
            }
            
            // Create user with explicit role validation
            $role_to_insert = trim($_POST['role']);
            
            $stmt = $db->prepare("INSERT INTO users (username, email, password, role, first_name, last_name, phone, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
            $result = $stmt->execute([
                trim($_POST['username']),
                trim($_POST['email']),
                password_hash($_POST['password'], PASSWORD_DEFAULT),
                $role_to_insert,
                trim($_POST['first_name']),
                trim($_POST['last_name']),
                trim($_POST['phone'] ?? ''),
                $_SESSION['user_id']
            ]);
            
            if (!$result) {
                $error_info = $stmt->errorInfo();
                throw new Exception("Failed to create user: " . implode(' - ', $error_info));
            }
            
            $user_id = $db->lastInsertId();
            
            // Add default permissions based on role
            $default_permissions = [
                'admin' => ['manage_users', 'manage_products', 'manage_inventory', 'view_reports', 'manage_settings'],
                'manager' => ['manage_products', 'manage_inventory', 'view_reports'],
                'cashier' => ['create_sales', 'view_products'],
                'viewer' => ['view_products', 'view_reports']
            ];
            
            if (isset($default_permissions[$_POST['role']])) {
                foreach ($default_permissions[$_POST['role']] as $permission) {
                    $stmt = $db->prepare("INSERT INTO user_permissions (user_id, permission, granted_by) VALUES (?, ?, ?)");
                    $stmt->execute([$user_id, $permission, $_SESSION['user_id']]);
                }
            }
            
            // Log activity
            $stmt = $db->prepare("INSERT INTO user_activity_log (user_id, action, details, ip_address) VALUES (?, ?, ?, ?)");
            $stmt->execute([
                $_SESSION['user_id'],
                'create_user',
                "Created user: {$_POST['username']} ({$_POST['role']})",
                $_SERVER['REMOTE_ADDR']
            ]);
            
            header("Location: user_management.php?success=" . urlencode("User created successfully"));
            exit();
        }
        
        if ($_POST['action'] === 'update_user') {
            $user_id = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!$user_id) {
                throw new InvalidArgumentException('Select a valid user.');
            }

            $targetQuery = $db->prepare('SELECT username, role, status FROM users WHERE id = ?');
            $targetQuery->execute([$user_id]);
            $targetUser = $targetQuery->fetch(PDO::FETCH_ASSOC);
            if (!$targetUser) {
                throw new RuntimeException('The selected user was not found.');
            }

            $updates = [];
            $params = [];
            
            if (!empty($_POST['first_name'])) {
                $updates[] = "first_name = ?";
                $params[] = trim($_POST['first_name']);
            }
            if (!empty($_POST['last_name'])) {
                $updates[] = "last_name = ?";
                $params[] = trim($_POST['last_name']);
            }
            if (!empty($_POST['email'])) {
                $email = trim($_POST['email']);
                if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    throw new InvalidArgumentException('Enter a valid email address.');
                }
                $emailCheck = $db->prepare('SELECT 1 FROM users WHERE email = ? AND id != ?');
                $emailCheck->execute([$email, $user_id]);
                if ($emailCheck->fetchColumn()) {
                    throw new InvalidArgumentException('That email address is already assigned to another account.');
                }
                $updates[] = "email = ?";
                $params[] = $email;
            }
            if (!empty($_POST['phone'])) {
                $updates[] = "phone = ?";
                $params[] = trim($_POST['phone']);
            }
            if (!empty($_POST['role'])) {
                if (!in_array($_POST['role'], ['admin', 'manager', 'cashier', 'viewer'], true)) {
                    throw new InvalidArgumentException('Choose a valid user role.');
                }
                $updates[] = "role = ?";
                $params[] = $_POST['role'];
            }
            if (!empty($_POST['status'])) {
                if (!in_array($_POST['status'], ['active', 'inactive', 'suspended'], true)) {
                    throw new InvalidArgumentException('Choose a valid account status.');
                }
                $updates[] = "status = ?";
                $params[] = $_POST['status'];
            }

            if ((int)$user_id === (int)$_SESSION['user_id']
                && (($_POST['role'] ?? $targetUser['role']) !== 'admin'
                    || ($_POST['status'] ?? $targetUser['status']) !== 'active')) {
                throw new RuntimeException('You cannot remove administrator access or deactivate your own account.');
            }

            $newPassword = is_string($_POST['new_password'] ?? null) ? $_POST['new_password'] : '';
            if ($newPassword !== '') {
                if (strlen($newPassword) < 8 || strlen($newPassword) > 255) {
                    throw new InvalidArgumentException('The password must be at least 8 characters.');
                }
                $me = $db->prepare('SELECT password FROM users WHERE id = ?');
                $me->execute([$_SESSION['user_id']]);
                $myHash = $me->fetchColumn();
                if (!is_string($myHash) || !password_verify((string)($_POST['admin_password'] ?? ''), $myHash)) {
                    logUserActivity('change_password_failed', 'Password change in Edit User refused: wrong administrator password.');
                    throw new RuntimeException('Your own password is wrong, so nothing was changed.');
                }
                prEnsure($db);
                $updates[] = "password = ?";
                $params[] = password_hash($newPassword, PASSWORD_DEFAULT);
                $updates[] = "must_change_password = 0";
                $updates[] = "failed_login_attempts = 0";
                $updates[] = "locked_until = NULL";
            }

            if (!empty($updates)) {
                $params[] = $user_id;
                $stmt = $db->prepare("UPDATE users SET " . implode(', ', $updates) . " WHERE id = ?");
                $stmt->execute($params);
            }

            if ($newPassword !== '') {
                prClose($db, (int)$user_id, 'resolved');
                if ((int)$user_id === (int)$_SESSION['user_id']) {
                    $pw = $db->prepare('SELECT password FROM users WHERE id = ?');
                    $pw->execute([$user_id]);
                    $_SESSION['pw_fp'] = substr(hash('sha256', (string)$pw->fetchColumn()), 0, 16);
                }
                logUserActivity('change_password', "Set a new password for {$targetUser['username']} in Edit User");
            }

            logUserActivity('update_user', "Updated account: {$targetUser['username']}");
            
            header("Location: user_management.php?success=" . urlencode("User updated successfully"));
            exit();
        }
        
        if ($_POST['action'] === 'change_password') {
            $user_id = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT);
            $new_password = $_POST['new_password'] ?? '';
            $confirm_password = $_POST['confirm_password'] ?? '';

            if (!$user_id || strlen($new_password) < 8 || strlen($new_password) > 255) {
                throw new Exception("Choose a password between 8 and 255 characters.");
            }
            if (!hash_equals($new_password, $confirm_password)) {
                throw new Exception("The passwords do not match.");
            }
            $me = $db->prepare("SELECT password FROM users WHERE id = ?");
            $me->execute([$_SESSION['user_id']]);
            $myHash = $me->fetchColumn();
            if (!is_string($myHash) || !password_verify((string)($_POST['admin_password'] ?? ''), $myHash)) {
                logUserActivity('change_password_failed', 'Password change refused: wrong administrator password.');
                throw new Exception("Your own password is wrong, so the password was not changed.");
            }

            $stmt = $db->prepare("SELECT username, role FROM users WHERE id = ?");
            $stmt->execute([$user_id]);
            $target_user = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$target_user) {
                throw new Exception("The selected user was not found.");
            }

            prEnsure($db); // creates the request table / must_change_password column if needed (before the transaction)
            $db->beginTransaction();
            try {
                $stmt = $db->prepare("UPDATE users SET password = ?, failed_login_attempts = 0, locked_until = NULL WHERE id = ?");
                $stmt->execute([password_hash($new_password, PASSWORD_DEFAULT), $user_id]);
                $forceChange = !empty($_POST['force_change']) && (int)$user_id !== (int)$_SESSION['user_id'];
                $db->prepare("UPDATE users SET must_change_password = ? WHERE id = ?")->execute([$forceChange ? 1 : 0, $user_id]);
                prClose($db, (int)$user_id, 'resolved');

                $stmt = $db->prepare("INSERT INTO user_activity_log (user_id, action, details, ip_address) VALUES (?, ?, ?, ?)");
                $stmt->execute([
                    $_SESSION['user_id'],
                    'change_password',
                    "Changed password for user: {$target_user['username']} ({$target_user['role']})",
                    $_SERVER['REMOTE_ADDR'] ?? 'unknown'
                ]);
                $db->commit();
            } catch (Exception $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                throw $e;
            }

            if ((int)$user_id === (int)$_SESSION['user_id']) {
                $pw = $db->prepare('SELECT password FROM users WHERE id = ?');
                $pw->execute([$user_id]);
                $_SESSION['pw_fp'] = substr(hash('sha256', (string)$pw->fetchColumn()), 0, 16); // keep yourself signed in
            }
            header("Location: user_management.php?success=" . urlencode("Password changed for " . $target_user['username'] . ". They have been signed out" . (!empty($forceChange) ? " and will choose their own password when they sign in with it." : " and must use the new password.")));
            exit();
        }
        
    } catch (Exception $e) {
        error_log("User management error: " . $e->getMessage());
        header("Location: user_management.php?error=" . urlencode($e->getMessage()));
        exit();
    }
}

// Get users with activity info
try {
    $users = $db->query("
        SELECT
            u.id, u.username, u.email, u.first_name, u.last_name, u.phone,
            u.role, u.status, u.last_login, u.created_at,
            (SELECT COUNT(*) FROM user_activity_log WHERE user_id = u.id AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)) as recent_activity
        FROM users u
        WHERE u.deleted_at IS NULL
        ORDER BY u.created_at DESC
    ")->fetchAll(PDO::FETCH_ASSOC);
    
} catch (Exception $e) {
    $users = [];
    error_log("Error fetching users: " . $e->getMessage());
}

// Get user permissions
$user_permissions = [];
foreach ($users as $user) {
    try {
        $stmt = $db->prepare("SELECT permission FROM user_permissions WHERE user_id = ?");
        $stmt->execute([$user['id']]);
        $user_permissions[$user['id']] = $stmt->fetchAll(PDO::FETCH_COLUMN);
    } catch (Exception $e) {
        $user_permissions[$user['id']] = [];
    }
}

// Get recent activity
try {
    $recent_activity = $db->query("
        SELECT 
            ual.*,
            u.username,
            u.first_name,
            u.last_name
        FROM user_activity_log ual
        LEFT JOIN users u ON ual.user_id = u.id
        ORDER BY ual.created_at DESC
        LIMIT 50
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $recent_activity = [];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>User Management - Inventory System</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    <link rel="stylesheet" href="css/style.css?v=<?php echo time(); ?>">
    <style>
        /* Fix table alignment issues */
        .table {
            table-layout: auto !important;
        }
        
        .table th,
        .table td {
            animation: none !important;
            transform: none !important;
            transition: none !important;
        }
        
        .table tbody tr {
            animation: none !important;
            animation-delay: 0s !important;
        }
        
        .table tbody tr::before {
            display: none !important;
        }
        
        /* Ensure proper column structure */
        .table-responsive {
            overflow-x: auto;
        }
        
        /* Reset any conflicting styles */
        .table .badge {
            display: inline-block;
            white-space: nowrap;
        }
        
        /* User management specific styling */
        .user-avatar {
            width: 40px;
            height: 40px;
            border-radius: 50%;
            background: linear-gradient(135deg, #3b82f6 0%, #2563eb 100%);
            display: flex;
            align-items: center;
            justify-content: center;
            color: white;
            font-weight: 600;
            margin-right: 0.75rem;
        }
        
        .activity-row {
            transition: all 0.3s ease;
        }
        
        .activity-row:hover {
            background: linear-gradient(135deg, rgba(59, 130, 246, 0.05) 0%, rgba(37, 99, 235, 0.05) 100%) !important;
            transform: translateX(2px);
        }
        
        /* Badge animations */
        .badge {
            transition: all 0.2s ease;
        }
        
        .badge:hover {
            transform: scale(1.05);
        }
        
        /* Button hover effects */
        .btn-outline-primary:hover,
        .btn-outline-warning:hover {
            transform: translateY(-1px);
            box-shadow: 0 2px 4px rgba(0, 0, 0, 0.1);
        }
        
        /* Auto-refresh indicator */
        .form-check-input:checked {
            background-color: #28a745;
            border-color: #28a745;
        }
        
        /* Connection status animation */
        .bi-circle-fill {
            animation: pulse 2s infinite;
        }
        
        @keyframes pulse {
            0% { opacity: 1; }
            50% { opacity: 0.5; }
            100% { opacity: 1; }
        }

        /* ===== STICKY NOTES STYLING ===== */
        .sticky-notes-container {
            background: linear-gradient(135deg, #f8f9fa 0%, #e9ecef 100%);
            border-radius: 15px;
            padding: 20px;
            margin-bottom: 25px;
            box-shadow: 0 4px 15px rgba(0, 0, 0, 0.1);
            border: 1px solid #dee2e6;
        }

        .sticky-notes-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 20px;
            padding-bottom: 15px;
            border-bottom: 2px solid #dee2e6;
        }

        .sticky-notes-header h5 {
            margin: 0;
            color: #495057;
            font-weight: 600;
        }

        .notes-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(280px, 1fr));
            gap: 20px;
            min-height: 200px;
        }

        .sticky-note {
            background: linear-gradient(135deg, #fff3cd 0%, #ffeaa7 100%);
            border-radius: 12px;
            padding: 15px;
            box-shadow: 0 3px 10px rgba(0, 0, 0, 0.15);
            position: relative;
            transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
            border: 1px solid #f1c40f;
            min-height: 150px;
            cursor: move;
        }

        .sticky-note:hover {
            transform: translateY(-3px) rotate(1deg);
            box-shadow: 0 6px 20px rgba(0, 0, 0, 0.2);
        }

        .sticky-note.priority-high {
            background: linear-gradient(135deg, #f8d7da 0%, #f5c6cb 100%);
            border-color: #dc3545;
        }

        .sticky-note.priority-medium {
            background: linear-gradient(135deg, #fff3cd 0%, #ffeaa7 100%);
            border-color: #ffc107;
        }

        .sticky-note.priority-low {
            background: linear-gradient(135deg, #d1ecf1 0%, #bee5eb 100%);
            border-color: #17a2b8;
        }

        .note-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 10px;
        }

        .note-priority {
            font-size: 0.75rem;
            padding: 2px 8px;
            border-radius: 10px;
            font-weight: 600;
        }

        .note-actions {
            display: flex;
            gap: 5px;
        }

        .note-actions button {
            background: none;
            border: none;
            padding: 2px 6px;
            border-radius: 4px;
            cursor: pointer;
            transition: all 0.2s ease;
        }

        .note-actions button:hover {
            background: rgba(0, 0, 0, 0.1);
        }

        .note-content {
            font-size: 0.9rem;
            line-height: 1.4;
            color: #495057;
            word-wrap: break-word;
        }

        .note-content textarea {
            width: 100%;
            border: none;
            background: transparent;
            resize: none;
            font-family: inherit;
            font-size: inherit;
            line-height: inherit;
            color: inherit;
            min-height: 60px;
        }

        .note-content textarea:focus {
            outline: none;
        }

        .note-footer {
            margin-top: 10px;
            padding-top: 8px;
            border-top: 1px solid rgba(0, 0, 0, 0.1);
            font-size: 0.75rem;
            color: #6c757d;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }

        .note-reminder {
            background: linear-gradient(135deg, #e2e3e5 0%, #d6d8db 100%);
            border: 1px solid #6c757d;
        }

        .note-reminder::before {
            content: '⏰';
            position: absolute;
            top: -5px;
            right: -5px;
            background: #ffc107;
            border-radius: 50%;
            width: 20px;
            height: 20px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 10px;
            animation: reminderPulse 2s infinite;
        }

        @keyframes reminderPulse {
            0%, 100% { transform: scale(1); }
            50% { transform: scale(1.1); }
        }

        .empty-notes {
            grid-column: 1 / -1;
            text-align: center;
            color: #6c757d;
            padding: 40px;
            border: 2px dashed #dee2e6;
            border-radius: 12px;
            background: rgba(255, 255, 255, 0.5);
        }

        .empty-notes i {
            font-size: 3rem;
            margin-bottom: 15px;
            opacity: 0.5;
        }

        /* Responsive design */
        @media (max-width: 768px) {
            .notes-grid {
                grid-template-columns: 1fr;
            }
            
            .sticky-notes-header {
                flex-direction: column;
                gap: 10px;
                align-items: stretch;
            }
        }
    </style>
</head>
<body>
    <?php include 'includes/navbar.php'; ?>
    
    <div class="container-fluid">
        <div class="sidebar-overlay"></div>
        <?php include 'includes/sidebar.php'; ?>
        
        <main>
            <?php if (isset($_GET['success'])): ?>
                <div class="alert alert-success alert-dismissible fade show" role="alert">
                    <i class="bi bi-check-circle"></i> <?php echo htmlspecialchars($_GET['success']); ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>
            
            <?php if (isset($_GET['error'])): ?>
                <div class="alert alert-danger alert-dismissible fade show" role="alert">
                    <i class="bi bi-exclamation-triangle"></i> <?php echo htmlspecialchars($_GET['error']); ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
                <div>
                    <h1 class="h2"><i class="bi bi-people"></i> User Management</h1>
                    <p class="text-muted mb-0">Manage passwords for accounts across all roles, including administrators, managers, cashiers, and viewers.</p>
                </div>
                <div class="d-flex gap-2 align-items-center">
                    <!-- Secondary: Supporting action -->
                    <button class="btn btn-outline-secondary" onclick="toggleStickyNotes()" id="notesToggle">
                        <i class="bi bi-sticky me-2"></i> Notes
                    </button>
                    <!-- Primary: Main action (administrators only) -->
                    <?php if ($isAdminUser): ?>
                    <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#createUserModal">
                        <i class="bi bi-person-plus me-2"></i> Add User
                    </button>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Sticky Notes Container -->
            <div id="stickyNotesContainer" class="sticky-notes-container" style="display: none;">
                <div class="sticky-notes-header">
                    <h5><i class="bi bi-sticky-fill"></i> Quick Notes & Reminders</h5>
                    <div class="d-flex gap-2 align-items-center">
                        <button class="btn btn-sm btn-success" onclick="addStickyNote()">
                            <i class="bi bi-plus me-1"></i> Add Note
                        </button>
                        <button class="btn btn-sm btn-outline-secondary" onclick="toggleStickyNotes()">
                            <i class="bi bi-x"></i>
                        </button>
                    </div>
                </div>
                <div id="notesGrid" class="notes-grid">
                    <!-- Notes will be dynamically added here -->
                </div>
            </div>

            <!-- Profit Performance Dashboard -->
            <div class="row mb-4">
                <div class="col-md-3">
                    <div class="card bg-success text-white">
                        <div class="card-body">
                            <div class="d-flex justify-content-between">
                                <div>
                                    <h6 class="card-title">Total Profit Potential</h6>
                                    <?php
                                    try {
                                        $profit_query = $db->query("
                                            SELECT 
                                                SUM((price - COALESCE(cost_price, 0)) * stock_quantity) as total_potential_profit,
                                                SUM(COALESCE(cost_price, 0) * stock_quantity) as total_investment,
                                                COUNT(*) as total_products
                                            FROM products 
                                            WHERE cost_price IS NOT NULL AND cost_price > 0
                                        ");
                                        $profit_data = $profit_query->fetch(PDO::FETCH_ASSOC);
                                        $total_potential_profit = $profit_data['total_potential_profit'] ?? 0;
                                        $total_investment = $profit_data['total_investment'] ?? 0;
                                        $total_products = $profit_data['total_products'] ?? 0;
                                    } catch (Exception $e) {
                                        $total_potential_profit = 0;
                                        $total_investment = 0;
                                        $total_products = 0;
                                    }
                                    ?>
                                    <h4>$<?php echo number_format($total_potential_profit, 0); ?></h4>
                                </div>
                                <div class="align-self-center">
                                    <i class="bi bi-graph-up fs-2"></i>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="card bg-info text-white">
                        <div class="card-body">
                            <div class="d-flex justify-content-between">
                                <div>
                                    <h6 class="card-title">Total Investment</h6>
                                    <h4>$<?php echo number_format($total_investment, 0); ?></h4>
                                </div>
                                <div class="align-self-center">
                                    <i class="bi bi-cash-stack fs-2"></i>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="card bg-warning text-white">
                        <div class="card-body">
                            <div class="d-flex justify-content-between">
                                <div>
                                    <h6 class="card-title">Avg Profit Margin</h6>
                                    <?php
                                    try {
                                        $margin_query = $db->query("
                                            SELECT AVG(
                                                CASE 
                                                    WHEN cost_price > 0 THEN ((price - cost_price) / cost_price) * 100 
                                                    ELSE 0 
                                                END
                                            ) as avg_margin
                                            FROM products 
                                            WHERE cost_price IS NOT NULL AND cost_price > 0
                                        ");
                                        $avg_margin = $margin_query->fetchColumn() ?? 0;
                                    } catch (Exception $e) {
                                        $avg_margin = 0;
                                    }
                                    ?>
                                    <h4><?php echo number_format($avg_margin, 1); ?>%</h4>
                                </div>
                                <div class="align-self-center">
                                    <i class="bi bi-percent fs-2"></i>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="card bg-primary text-white">
                        <div class="card-body">
                            <div class="d-flex justify-content-between">
                                <div>
                                    <h6 class="card-title">Products Tracked</h6>
                                    <h4><?php echo number_format($total_products); ?></h4>
                                </div>
                                <div class="align-self-center">
                                    <i class="bi bi-box-seam fs-2"></i>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <?php if ($isAdminUser):
                try { prEnsure($db); $resetRequests = prPending($db); } catch (PDOException $e) { $resetRequests = []; }
                if ($resetRequests): ?>
            <!-- Forgot-password requests -->
            <div class="card mb-4 border-warning" id="resetRequests">
                <div class="card-header bg-warning-subtle"><i class="bi bi-key-fill text-warning"></i> Password reset requests
                    <span class="badge bg-warning text-dark ms-1"><?php echo count($resetRequests); ?></span></div>
                <div class="card-body">
                    <p class="small text-muted">These users forgot their password. Confirm it is really them (in person or by phone), set a temporary password, then tell them what it is. They will choose their own when they sign in.</p>
                    <div class="table-responsive"><table class="table table-sm align-middle mb-0">
                        <thead><tr><th>User</th><th>Actions</th><th>Message</th><th>Requested</th><th>From IP</th></tr></thead>
                        <tbody>
                        <?php foreach ($resetRequests as $rq): ?>
                            <tr>
                                <td><strong><?php echo htmlspecialchars(trim($rq['first_name'] . ' ' . $rq['last_name']) ?: $rq['username']); ?></strong>
                                    <br><small class="text-muted">@<?php echo htmlspecialchars($rq['username']); ?> · <?php echo htmlspecialchars($rq['role']); ?></small></td>
                                <td class="text-nowrap">
                                    <button type="button" class="btn btn-sm btn-warning" data-bs-toggle="modal" data-bs-target="#changePasswordModal"
                                            data-user-id="<?php echo (int)$rq['user_id']; ?>" data-username="<?php echo htmlspecialchars($rq['username'], ENT_QUOTES, 'UTF-8'); ?>">
                                        <i class="bi bi-key"></i> Set temporary password
                                    </button>
                                    <form method="POST" class="d-inline" onsubmit="return confirm('Dismiss this request without changing the password?');">
                                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(generateCSRFToken(), ENT_QUOTES, 'UTF-8'); ?>">
                                        <input type="hidden" name="action" value="dismiss_reset_request">
                                        <input type="hidden" name="user_id" value="<?php echo (int)$rq['user_id']; ?>">
                                        <input type="hidden" name="request_id" value="<?php echo (int)$rq['id']; ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-secondary">Dismiss</button>
                                    </form>
                                </td>
                                <td><?php echo htmlspecialchars($rq['note'] ?? ''); ?></td>
                                <td><small><?php echo htmlspecialchars(date('M d, H:i', strtotime($rq['created_at']))); ?></small></td>
                                <td><small><?php echo htmlspecialchars($rq['ip_address'] ?? ''); ?></small></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table></div>
                </div>
            </div>
            <?php endif; endif; ?>

            <!-- Users Table -->
            <div class="card mb-4">
                <div class="card-header">System Users</div>
                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table table-striped table-hover" id="usersTable">
                            <thead class="table-dark">
                                <tr>
                                    <th>User</th>
                                    <th>Actions</th>
                                    <th>Email</th>
                                    <th>Role</th>
                                    <th>Status</th>
                                    <th>Last Login</th>
                                    <th>Activity (30d)</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($users as $user): ?>
                                    <tr class="user-row">
                                        <td>
                                            <div class="d-flex align-items-center">
                                                <div class="user-avatar">
                                                    <?php echo strtoupper(substr($user['first_name'], 0, 1) . substr($user['last_name'], 0, 1)); ?>
                                                </div>
                                                <div>
                                                    <strong><?php echo htmlspecialchars($user['first_name'] . ' ' . $user['last_name']); ?></strong>
                                                    <br><small class="text-muted">@<?php echo htmlspecialchars($user['username']); ?></small>
                                                </div>
                                                <?php if (umCanDelete($user)): ?>
                                                    <button type="button" class="btn btn-sm btn-delete-user ms-2"
                                                            data-bs-toggle="modal" data-bs-target="#deleteUserModal"
                                                            data-user-id="<?php echo (int)$user['id']; ?>"
                                                            data-user-name="<?php echo htmlspecialchars(trim($user['first_name'] . ' ' . $user['last_name']) ?: $user['username'], ENT_QUOTES, 'UTF-8'); ?>"
                                                            data-user-role="<?php echo htmlspecialchars($user['role'], ENT_QUOTES, 'UTF-8'); ?>"
                                                            title="Delete this user" aria-label="Delete <?php echo htmlspecialchars($user['username'], ENT_QUOTES, 'UTF-8'); ?>">
                                                        <i class="bi bi-trash3"></i>
                                                    </button>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                        <td>
                                            <div class="action-buttons d-flex flex-wrap gap-1">
                                                <?php if (!$isAdminUser): ?>
                                                    <?php if ($user['id'] == $_SESSION['user_id']): ?>
                                                        <span class="badge bg-secondary">Current User</span>
                                                    <?php elseif (!umCanDelete($user)): ?>
                                                        <small class="text-muted">Admin only</small>
                                                    <?php endif; ?>
                                                <?php elseif ($user['id'] != $_SESSION['user_id']): ?>
                                                    <button type="button" class="btn btn-sm btn-outline-primary" onclick="editUser(<?php echo htmlspecialchars(json_encode($user)); ?>)" title="Edit User">
                                                        <i class="bi bi-pencil"></i> Edit
                                                    </button>
                                                <?php else: ?>
                                                    <span class="badge bg-secondary">Current User</span>
                                                <?php endif; ?>
                                                <?php if ($isAdminUser): ?>
                                                <button type="button" class="btn btn-sm btn-outline-warning text-nowrap"
                                                        data-bs-toggle="modal" data-bs-target="#changePasswordModal"
                                                        data-user-id="<?php echo htmlspecialchars((string)$user['id'], ENT_QUOTES, 'UTF-8'); ?>"
                                                        data-username="<?php echo htmlspecialchars($user['username'], ENT_QUOTES, 'UTF-8'); ?>"
                                                        title="Change this user's password">
                                                    <i class="bi bi-key"></i> Change password
                                                </button>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                        <td><?php echo htmlspecialchars($user['email']); ?></td>
                                        <td>
                                            <?php 
                                            $role = trim(strtolower($user['role'] ?? ''));
                                            $role_colors = [
                                                'admin' => 'danger',
                                                'manager' => 'warning', 
                                                'cashier' => 'info',
                                                'viewer' => 'secondary'
                                            ];
                                            $role_color = $role_colors[$role] ?? 'dark';
                                            $role_display = ucfirst($role) ?: 'Unknown';
                                            ?>
                                            <span class="badge bg-<?php echo $role_color; ?>" title="Role: <?php echo htmlspecialchars($user['role']); ?>">
                                                <?php echo htmlspecialchars($role_display); ?>
                                            </span>
                                            <?php if (empty($user['role'])): ?>
                                                <small class="text-muted d-block">Role not set</small>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <span class="badge bg-<?php 
                                                echo $user['status'] === 'active' ? 'success' : 
                                                    ($user['status'] === 'inactive' ? 'secondary' : 'danger'); 
                                            ?>">
                                                <?php echo ucfirst($user['status']); ?>
                                            </span>
                                        </td>
                                        <td>
                                            <?php echo $user['last_login'] ? date('M d, Y H:i', strtotime($user['last_login'])) : 'Never'; ?>
                                        </td>
                                        <td>
                                            <span class="badge bg-info"><?php echo $user['recent_activity']; ?> actions</span>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- Recent Activity -->
            <div class="card">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <span>Recent User Activity</span>
                    <div class="d-flex gap-2 align-items-center">
                        <button class="btn btn-sm btn-outline-secondary" onclick="refreshActivity()" id="refresh-btn">
                            <i class="bi bi-arrow-clockwise me-1"></i> Refresh
                        </button>
                        <?php if ($isAdminUser): ?>
                        <button type="button" class="btn btn-sm btn-outline-danger" data-bs-toggle="modal" data-bs-target="#clearActivityModal" <?php echo empty($recent_activity) ? 'disabled' : ''; ?>>
                            <i class="bi bi-trash me-1"></i> Clear
                        </button>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table table-sm table-hover" id="activityTable">
                            <thead class="table-light">
                                <tr>
                                    <th>User</th>
                                    <th>Action</th>
                                    <th>Details</th>
                                    <th>Time</th>
                                </tr>
                            </thead>
                            <tbody id="activity-table-body">
                                <?php if (empty($recent_activity)): ?>
                                    <tr><td colspan="4" class="text-center text-muted py-4"><i class="bi bi-clock-history me-1"></i> No recent activity.</td></tr>
                                <?php endif; ?>
                                <?php foreach (array_slice($recent_activity, 0, 10) as $activity): ?>
                                    <tr class="activity-row" data-id="<?php echo $activity['id']; ?>">
                                        <td><?php echo htmlspecialchars($activity['username'] ?? 'System'); ?></td>
                                        <td>
                                            <span class="badge bg-<?php 
                                                $action_colors = [
                                                    'login' => 'success',
                                                    'logout' => 'secondary',
                                                    'create_user' => 'primary',
                                                    'update_user' => 'info',
                                                    'delete_user' => 'danger',
                                                    'reset_password' => 'warning',
                                                    'change_password' => 'warning'
                                                ];
                                                $badgeColor = $action_colors[$activity['action']] ?? 'neutral';
                                                echo $badgeColor;
                                            ?>"<?php echo $badgeColor === 'neutral' || $badgeColor === 'secondary' ? ' style="background:#e2e8f0 !important;color:#334155 !important;border:1px solid #cbd5e1;"' : ''; ?>>
                                                <?php echo htmlspecialchars($activity['action']); ?>
                                            </span>
                                        </td>
                                        <td><?php echo htmlspecialchars($activity['details'] ?? ''); ?></td>
                                        <td>
                                            <small><?php echo date('M d, H:i', strtotime($activity['created_at'])); ?></small>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </main>
    </div>

    <?php if ($isAdminUser): ?>
    <!-- Clear Activity Modal -->
    <div class="modal fade" id="clearActivityModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <form method="POST">
                    <input type="hidden" name="csrf_token" value="<?php echo generateCSRFToken(); ?>">
                    <input type="hidden" name="action" value="clear_activity">
                    <div class="modal-header">
                        <h5 class="modal-title text-danger"><i class="bi bi-trash"></i> Clear User Activity</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <label class="form-label" for="clearRange">What should be cleared?</label>
                        <select name="clear_range" id="clearRange" class="form-select">
                            <option value="all">All activity</option>
                            <option value="7">Activity older than 7 days</option>
                            <option value="30">Activity older than 30 days</option>
                            <option value="90">Activity older than 90 days</option>
                        </select>
                        <p class="text-muted small mt-2 mb-0">This permanently removes the selected records and cannot be undone. User accounts are not affected.</p>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-danger"><i class="bi bi-trash"></i> Clear Activity</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- Create User Modal -->
    <div class="modal fade" id="createUserModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <form method="POST">
                    <input type="hidden" name="csrf_token" value="<?php echo generateCSRFToken(); ?>">
                    <input type="hidden" name="action" value="create_user">
                    <div class="modal-header">
                        <h5 class="modal-title">Create New User</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="form-label">First Name</label>
                                <input type="text" name="first_name" class="form-control" required>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label">Last Name</label>
                                <input type="text" name="last_name" class="form-control" required>
                            </div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Username</label>
                            <input type="text" name="username" class="form-control" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Email</label>
                            <input type="email" name="email" class="form-control" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Phone</label>
                            <input type="tel" name="phone" class="form-control">
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Role</label>
                            <select name="role" class="form-select" required>
                                <option value="cashier">Cashier</option>
                                <option value="manager">Manager</option>
                                <option value="admin">Admin</option>
                                <option value="viewer">Viewer</option>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Password</label>
                            <input type="password" name="password" class="form-control" required minlength="8">
                            <div class="form-text">Minimum 8 characters</div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">
                            <i class="bi bi-x-lg me-2"></i> Cancel
                        </button>
                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-person-plus me-2"></i> Create User
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Edit User Modal -->
    <div class="modal fade" id="editUserModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <form method="POST">
                    <input type="hidden" name="csrf_token" value="<?php echo generateCSRFToken(); ?>">
                    <input type="hidden" name="action" value="update_user">
                    <input type="hidden" name="user_id" id="edit_user_id">
                    <div class="modal-header">
                        <h5 class="modal-title">Edit User</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="form-label">First Name</label>
                                <input type="text" name="first_name" id="edit_first_name" class="form-control">
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label">Last Name</label>
                                <input type="text" name="last_name" id="edit_last_name" class="form-control">
                            </div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Email</label>
                            <input type="email" name="email" id="edit_email" class="form-control">
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Phone</label>
                            <input type="tel" name="phone" id="edit_phone" class="form-control">
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="edit_new_password">Password</label>
                            <div class="input-group">
                                <input type="text" name="new_password" id="edit_new_password" class="form-control" minlength="8" maxlength="255"
                                       autocomplete="off" spellcheck="false" placeholder="Leave empty to keep the current password"
                                       oninput="document.getElementById('edit_admin_pw_wrap').hidden = this.value === ''; document.getElementById('edit_admin_password').required = this.value !== '';">
                                <button type="button" class="btn btn-outline-secondary" title="Generate a password" onclick="umGeneratePassword()"><i class="bi bi-shuffle"></i> Generate</button>
                            </div>
                            <div class="form-text">Type a new password for this user (at least 8 characters). The current password cannot be shown because it is stored scrambled.</div>
                        </div>
                        <div class="mb-3" id="edit_admin_pw_wrap" hidden>
                            <label class="form-label" for="edit_admin_password">Your own password (to confirm the password change)</label>
                            <input type="password" name="admin_password" id="edit_admin_password" class="form-control" autocomplete="current-password">
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Role</label>
                            <select name="role" id="edit_role" class="form-select">
                                <option value="cashier">Cashier</option>
                                <option value="manager">Manager</option>
                                <option value="admin">Admin</option>
                                <option value="viewer">Viewer</option>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Status</label>
                            <select name="status" id="edit_status" class="form-select">
                                <option value="active">Active</option>
                                <option value="inactive">Inactive</option>
                                <option value="suspended">Suspended</option>
                            </select>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">
                            <i class="bi bi-x-lg me-2"></i> Cancel
                        </button>
                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-pencil me-2"></i> Update User
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Change Password Modal -->
    <!-- Delete User Modal -->
    <div class="modal fade" id="deleteUserModal" tabindex="-1" aria-labelledby="deleteUserModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form method="POST">
                    <div class="modal-header">
                        <h5 class="modal-title" id="deleteUserModalLabel"><i class="bi bi-trash3 text-danger me-2"></i>Delete <span id="deleteUserName"></span>?</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="action" value="delete_user">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(generateCSRFToken(), ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="user_id" id="deleteUserId">
                        <p class="mb-2"><strong id="deleteUserName2"></strong> (<span id="deleteUserRole"></span>) will no longer be able to sign in and will be removed from the user list. Anyone signed in with this account will be signed out within a minute.</p>
                        <p class="small text-muted mb-3">Past invoices, sales and stock records are <strong>kept</strong> — if this person made any, their name stays on those records marked "(removed)".</p>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="deleteUserConfirm">
                            <label class="form-check-label" for="deleteUserConfirm">Yes, this person no longer needs access to the system</label>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-danger" id="deleteUserSubmit" disabled><i class="bi bi-trash3 me-1"></i> Delete user</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <script>
    (function () {
        const modal = document.getElementById('deleteUserModal');
        const confirmBox = document.getElementById('deleteUserConfirm');
        const submit = document.getElementById('deleteUserSubmit');
        modal.addEventListener('show.bs.modal', (event) => {
            const btn = event.relatedTarget;
            document.getElementById('deleteUserId').value = btn.dataset.userId;
            document.getElementById('deleteUserName').textContent = btn.dataset.userName;
            document.getElementById('deleteUserName2').textContent = btn.dataset.userName;
            document.getElementById('deleteUserRole').textContent = btn.dataset.userRole;
            confirmBox.checked = false;
            submit.disabled = true;
        });
        confirmBox.addEventListener('change', () => { submit.disabled = !confirmBox.checked; });
    })();
    </script>
    <style>
        .btn-delete-user { color: var(--accent-rose); background: rgba(225,29,72,0.08); border: 1px solid rgba(225,29,72,0.25); border-radius: 8px; padding: .2rem .45rem; line-height: 1; }
        .btn-delete-user:hover { color: #fff; background: var(--accent-rose); border-color: var(--accent-rose); }
    </style>

    <div class="modal fade" id="changePasswordModal" tabindex="-1" aria-labelledby="changePasswordModalLabel" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <form method="POST">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(generateCSRFToken(), ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="action" value="change_password">
                    <input type="hidden" name="user_id" id="change_password_user_id">
                    <div class="modal-header">
                        <h5 class="modal-title" id="changePasswordModalLabel">Change User Password</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <p>Set a new password for <strong id="change_password_username"></strong>. They will use it the next time they sign in.</p>
                        <div class="mb-3">
                            <label for="new_password" class="form-label">New Password</label>
                            <input type="password" name="new_password" id="new_password" class="form-control"
                                   minlength="8" maxlength="255" autocomplete="new-password" required>
                            <div class="form-text">Use at least 8 characters. The password is stored securely and cannot be viewed later.</div>
                        </div>
                        <div class="mb-3">
                            <label for="confirm_password" class="form-label">Confirm New Password</label>
                            <input type="password" name="confirm_password" id="confirm_password" class="form-control"
                                   minlength="8" maxlength="255" autocomplete="new-password" required>
                        </div>
                        <div class="form-check mb-3">
                            <input class="form-check-input" type="checkbox" id="showNewPasswords"
                                   onchange="['new_password','confirm_password'].forEach(id => document.getElementById(id).type = this.checked ? 'text' : 'password')">
                            <label class="form-check-label" for="showNewPasswords">Show passwords</label>
                        </div>
                        <div class="form-check mb-3">
                            <input class="form-check-input" type="checkbox" name="force_change" value="1" id="forceChange" checked>
                            <label class="form-check-label" for="forceChange">This is a temporary password — make them choose their own at next sign-in</label>
                        </div>
                        <hr>
                        <div class="mb-1">
                            <label for="admin_password_confirm" class="form-label">Your own password (to confirm it's you)</label>
                            <input type="password" name="admin_password" id="admin_password_confirm" class="form-control"
                                   autocomplete="current-password" required>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-key me-2"></i> Change Password
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Sticky Note Modal -->
    <div class="modal fade" id="stickyNoteModal" tabindex="-1" aria-labelledby="stickyNoteModalLabel" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="stickyNoteModalLabel">
                        <i class="bi bi-sticky-fill"></i> 
                        <span id="noteModalTitle">Add Note</span>
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <form id="stickyNoteForm">
                        <input type="hidden" id="noteId" value="">
                        <div class="mb-3">
                            <label for="noteContent" class="form-label">Note Content</label>
                            <textarea id="noteContent" class="form-control" rows="4" placeholder="Enter your note or reminder..." required></textarea>
                        </div>
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label for="notePriority" class="form-label">Priority</label>
                                <select id="notePriority" class="form-select">
                                    <option value="low">Low Priority</option>
                                    <option value="medium" selected>Medium Priority</option>
                                    <option value="high">High Priority</option>
                                </select>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label for="noteReminder" class="form-label">Reminder Date (Optional)</label>
                                <input type="datetime-local" id="noteReminder" class="form-control">
                            </div>
                        </div>
                        <div class="mb-3">
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" id="noteImportant">
                                <label class="form-check-label" for="noteImportant">
                                    Mark as Important
                                </label>
                            </div>
                        </div>
                    </form>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">
                        <i class="bi bi-x-lg me-2"></i> Cancel
                    </button>
                    <button type="button" class="btn btn-primary" onclick="saveNote()">
                        <i class="bi bi-save me-2"></i> Save Note
                    </button>
                </div>
            </div>
        </div>
    </div>

    <?php include 'includes/chatbot.php'; ?>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="js/chatbot.js"></script>
    <script>
        // ===== USER MANAGEMENT FUNCTIONS =====
        function umGeneratePassword() {
            const chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789';
            const bytes = crypto.getRandomValues(new Uint32Array(10));
            const el = document.getElementById('edit_new_password');
            el.value = Array.from(bytes, b => chars[b % chars.length]).join('');
            el.dispatchEvent(new Event('input'));
        }

        function editUser(user) {
            document.getElementById('edit_user_id').value = user.id;
            document.getElementById('edit_first_name').value = user.first_name;
            document.getElementById('edit_last_name').value = user.last_name;
            document.getElementById('edit_email').value = user.email;
            document.getElementById('edit_phone').value = user.phone;
            document.getElementById('edit_new_password').value = '';
            document.getElementById('edit_admin_password').value = '';
            document.getElementById('edit_admin_password').required = false;
            document.getElementById('edit_admin_pw_wrap').hidden = true;
            document.getElementById('edit_role').value = user.role;
            document.getElementById('edit_status').value = user.status;
            
            new bootstrap.Modal(document.getElementById('editUserModal')).show();
        }

        document.getElementById('changePasswordModal').addEventListener('show.bs.modal', function (event) {
            const button = event.relatedTarget;
            document.getElementById('change_password_user_id').value = button.getAttribute('data-user-id');
            document.getElementById('change_password_username').textContent = button.getAttribute('data-username');
            ['new_password', 'confirm_password', 'admin_password_confirm'].forEach(id => { const el = document.getElementById(id); el.value = ''; el.type = 'password'; });
            document.getElementById('showNewPasswords').checked = false;
            document.getElementById('forceChange').checked = button.getAttribute('data-user-id') != '<?php echo (int)$_SESSION['user_id']; ?>';
            document.getElementById('new_password').value = '';
            document.getElementById('confirm_password').value = '';
        });

        function refreshActivity() {
            const refreshBtn = document.getElementById('refresh-btn');
            const refreshIcon = refreshBtn.querySelector('i');
            
            refreshIcon.className = 'bi bi-arrow-clockwise spin';
            refreshBtn.disabled = true;
            
            // Simulate refresh - in a real app, this would fetch from API
            setTimeout(() => {
                refreshIcon.className = 'bi bi-arrow-clockwise';
                refreshBtn.disabled = false;
                
                // Add a simple visual feedback
                const tbody = document.getElementById('activity-table-body');
                tbody.style.opacity = '0.5';
                setTimeout(() => {
                    tbody.style.opacity = '1';
                }, 300);
            }, 1000);
        }

        // ===== STICKY NOTES FUNCTIONALITY =====
        let stickyNotes = JSON.parse(localStorage.getItem('userManagementNotes') || '[]');
        let noteIdCounter = parseInt(localStorage.getItem('noteIdCounter') || '1');

        function toggleStickyNotes() {
            const container = document.getElementById('stickyNotesContainer');
            const toggle = document.getElementById('notesToggle');
            
            if (container.style.display === 'none') {
                container.style.display = 'block';
                toggle.innerHTML = '<i class="bi bi-sticky-fill"></i> Hide Notes';
                renderNotes();
                checkReminders();
            } else {
                container.style.display = 'none';
                toggle.innerHTML = '<i class="bi bi-sticky"></i> Notes';
            }
        }

        function addStickyNote() {
            document.getElementById('noteModalTitle').textContent = 'Add Note';
            document.getElementById('noteId').value = '';
            document.getElementById('stickyNoteForm').reset();
            document.getElementById('notePriority').value = 'medium';
            
            new bootstrap.Modal(document.getElementById('stickyNoteModal')).show();
        }

        function editNote(id) {
            const note = stickyNotes.find(n => n.id == id);
            if (!note) return;

            document.getElementById('noteModalTitle').textContent = 'Edit Note';
            document.getElementById('noteId').value = note.id;
            document.getElementById('noteContent').value = note.content;
            document.getElementById('notePriority').value = note.priority;
            document.getElementById('noteImportant').checked = note.important || false;
            
            if (note.reminder) {
                const date = new Date(note.reminder);
                document.getElementById('noteReminder').value = date.toISOString().slice(0, 16);
            } else {
                document.getElementById('noteReminder').value = '';
            }

            const modal = new bootstrap.Modal(document.getElementById('stickyNoteModal'));
            modal.show();
        }

        function saveNote() {
            const id = document.getElementById('noteId').value;
            const content = document.getElementById('noteContent').value.trim();
            const priority = document.getElementById('notePriority').value;
            const reminder = document.getElementById('noteReminder').value;
            const important = document.getElementById('noteImportant').checked;

            if (!content) {
                alert('Please enter note content');
                return;
            }

            const noteData = {
                id: id || noteIdCounter++,
                content: content,
                priority: priority,
                reminder: reminder || null,
                important: important,
                created: id ? stickyNotes.find(n => n.id == id).created : new Date().toISOString(),
                updated: new Date().toISOString()
            };

            if (id) {
                const index = stickyNotes.findIndex(n => n.id == id);
                stickyNotes[index] = noteData;
            } else {
                stickyNotes.push(noteData);
            }

            localStorage.setItem('userManagementNotes', JSON.stringify(stickyNotes));
            localStorage.setItem('noteIdCounter', noteIdCounter.toString());

            bootstrap.Modal.getInstance(document.getElementById('stickyNoteModal')).hide();
            renderNotes();
            checkReminders();
        }

        function deleteNote(id) {
            if (confirm('Are you sure you want to delete this note?')) {
                stickyNotes = stickyNotes.filter(n => n.id != id);
                localStorage.setItem('userManagementNotes', JSON.stringify(stickyNotes));
                renderNotes();
            }
        }

        function renderNotes() {
            const grid = document.getElementById('notesGrid');
            
            if (stickyNotes.length === 0) {
                grid.innerHTML = `
                    <div class="empty-notes">
                        <i class="bi bi-sticky"></i>
                        <h5>No Notes Yet</h5>
                        <p>Click "Add Note" to create your first sticky note or reminder</p>
                    </div>
                `;
                return;
            }

            // Sort notes by priority and creation date
            const sortedNotes = stickyNotes.sort((a, b) => {
                const priorityOrder = { high: 3, medium: 2, low: 1 };
                if (priorityOrder[a.priority] !== priorityOrder[b.priority]) {
                    return priorityOrder[b.priority] - priorityOrder[a.priority];
                }
                return new Date(b.created) - new Date(a.created);
            });

            grid.innerHTML = sortedNotes.map(note => {
                const isReminder = note.reminder && new Date(note.reminder) > new Date();
                const isOverdue = note.reminder && new Date(note.reminder) <= new Date();
                
                return `
                    <div class="sticky-note priority-${note.priority} ${isReminder ? 'note-reminder' : ''}" 
                         data-id="${note.id}">
                        <div class="note-header">
                            <span class="note-priority badge bg-${getPriorityColor(note.priority)}">
                                ${note.priority.toUpperCase()}
                                ${note.important ? ' ⭐' : ''}
                            </span>
                            <div class="note-actions">
                                <button onclick="editNote('${note.id}')" title="Edit Note">
                                    <i class="bi bi-pencil"></i>
                                </button>
                                <button onclick="deleteNote('${note.id}')" title="Delete Note">
                                    <i class="bi bi-trash"></i>
                                </button>
                            </div>
                        </div>
                        <div class="note-content">
                            ${escapeHtml(note.content)}
                        </div>
                        <div class="note-footer">
                            <small>${formatDate(note.created)}</small>
                            ${note.reminder ? `
                                <small class="text-${isOverdue ? 'danger' : 'warning'}">
                                    <i class="bi bi-alarm"></i> 
                                    ${formatDateTime(note.reminder)}
                                    ${isOverdue ? ' (Overdue)' : ''}
                                </small>
                            ` : ''}
                        </div>
                    </div>
                `;
            }).join('');
        }

        function getPriorityColor(priority) {
            const colors = { high: 'danger', medium: 'warning', low: 'info' };
            return colors[priority] || 'secondary';
        }

        function formatDate(dateString) {
            return new Date(dateString).toLocaleDateString();
        }

        function formatDateTime(dateString) {
            return new Date(dateString).toLocaleString();
        }

        function escapeHtml(text) {
            const div = document.createElement('div');
            div.textContent = text;
            return div.innerHTML.replace(/\n/g, '<br>');
        }

        function checkReminders() {
            const now = new Date();
            const upcomingReminders = stickyNotes.filter(note => {
                if (!note.reminder) return false;
                const reminderTime = new Date(note.reminder);
                const timeDiff = reminderTime - now;
                return timeDiff > 0 && timeDiff <= 15 * 60 * 1000; // 15 minutes
            });

            upcomingReminders.forEach(note => {
                if (!note.notified) {
                    showReminderNotification(note);
                    note.notified = true;
                    localStorage.setItem('userManagementNotes', JSON.stringify(stickyNotes));
                }
            });
        }

        function showReminderNotification(note) {
            if ('Notification' in window && Notification.permission === 'granted') {
                new Notification('Reminder: User Management', {
                    body: note.content,
                    icon: '/favicon.ico'
                });
            } else {
                // Fallback to alert
                alert(`Reminder: ${note.content}`);
            }
        }

        // Request notification permission
        function requestNotificationPermission() {
            if ('Notification' in window && Notification.permission === 'default') {
                Notification.requestPermission();
            }
        }

        // Initialize on page load
        document.addEventListener('DOMContentLoaded', function() {
            requestNotificationPermission();
            
            // Check reminders every minute
            setInterval(checkReminders, 60000);
            
            // Add CSS for spinning animation
            const style = document.createElement('style');
            style.textContent = `
                .spin {
                    animation: spin 1s linear infinite;
                }
                @keyframes spin {
                    from { transform: rotate(0deg); }
                    to { transform: rotate(360deg); }
                }
            `;
            document.head.appendChild(style);
        });
    </script>
    <script src="js/chatbot.js?v=<?php echo time(); ?>"></script>
    <script src="js/mobile.js?v=<?php echo time(); ?>"></script>
</body>
</html>