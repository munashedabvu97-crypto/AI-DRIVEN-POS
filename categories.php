<?php
require_once 'config/database.php';
require_once 'config/session.php';
requireRole(['admin']);

$database = new Database();
$db = $database->getConnection();

$success_message = '';
$error_message = '';

/**
 * Deletes one supplier, whatever is linked to it. Products are moved to $move_to_supplier
 * (or left with no supplier when 0), purchase orders are kept with the supplier's name saved.
 * Returns ['ok' => bool, 'message' => string].
 */
function deleteSupplierCompletely(PDO $db, int $supplier_id, int $move_to_supplier = 0): array
{
    $success_message = '';
    $error_message = '';
                        $countRefs = function (string $sql) use ($db, $supplier_id): int {
            try {
                $q = $db->prepare($sql);
                $q->execute([':id' => $supplier_id]);
                return (int)$q->fetchColumn();
            } catch (PDOException $e) {
                return 0; // table not present on this installation
            }
        };

        try {
            $stmt = $db->prepare("SELECT name FROM suppliers WHERE id = :id");
            $stmt->execute([':id' => $supplier_id]);
            $supplier = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$supplier) {
                $error_message = "Supplier not found.";
            } elseif ($move_to_supplier === $supplier_id) {
                $error_message = "Choose a different supplier to move the products to.";
            } else {
                // Every column in the database that points at suppliers.id (products, purchase orders, reorder rules, ...)
                $refs = $db->query(
                    "SELECT k.TABLE_NAME AS tbl, k.COLUMN_NAME AS col, c.COLUMN_TYPE AS coltype, c.IS_NULLABLE AS nullable
                     FROM information_schema.KEY_COLUMN_USAGE k
                     JOIN information_schema.COLUMNS c
                       ON c.TABLE_SCHEMA = k.TABLE_SCHEMA AND c.TABLE_NAME = k.TABLE_NAME AND c.COLUMN_NAME = k.COLUMN_NAME
                     WHERE k.TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME = 'suppliers' AND k.REFERENCED_COLUMN_NAME = 'id'"
                )->fetchAll(PDO::FETCH_ASSOC);

                // Schema changes must happen before the transaction (MySQL commits them on its own).
                $orderCount = $countRefs("SELECT COUNT(*) FROM purchase_orders WHERE supplier_id = :id");
                if ($orderCount > 0) {
                    $hasNameCol = (int)$db->query(
                        "SELECT COUNT(*) FROM information_schema.COLUMNS
                         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchase_orders' AND COLUMN_NAME = 'supplier_name'"
                    )->fetchColumn();
                    if (!$hasNameCol) {
                        $db->exec("ALTER TABLE purchase_orders ADD COLUMN supplier_name VARCHAR(100) NULL AFTER supplier_id");
                    }
                }
                foreach ($refs as $ref) {
                    if ($ref['nullable'] === 'NO' && preg_match('/^[A-Za-z0-9_]+$/', $ref['tbl'] . $ref['col'])
                        && $countRefs("SELECT COUNT(*) FROM `{$ref['tbl']}` WHERE `{$ref['col']}` = :id") > 0) {
                        $db->exec("ALTER TABLE `{$ref['tbl']}` MODIFY `{$ref['col']}` {$ref['coltype']} NULL");
                    }
                }

                $db->beginTransaction();
                $productCount = $countRefs("SELECT COUNT(*) FROM products WHERE supplier_id = :id");
                $note = '';
                if ($productCount > 0 && $move_to_supplier > 0) {
                    $dest = $db->prepare("SELECT name FROM suppliers WHERE id = :id");
                    $dest->execute([':id' => $move_to_supplier]);
                    $destName = $dest->fetchColumn();
                    if ($destName === false) {
                        throw new RuntimeException('The supplier chosen to receive the products no longer exists.');
                    }
                    $db->prepare("UPDATE products SET supplier_id = :new_id WHERE supplier_id = :old_id")
                       ->execute([':new_id' => $move_to_supplier, ':old_id' => $supplier_id]);
                    $note .= " {$productCount} product" . ($productCount === 1 ? ' was' : 's were') . " moved to '" . htmlspecialchars($destName) . "'.";
                } elseif ($productCount > 0) {
                    $note .= " {$productCount} product" . ($productCount === 1 ? ' now has' : 's now have') . " no supplier.";
                }

                if ($orderCount > 0) {
                    // Keep the orders as history, remembering who the supplier was
                    $db->prepare("UPDATE purchase_orders SET supplier_name = COALESCE(supplier_name, :name) WHERE supplier_id = :id")
                       ->execute([':name' => $supplier['name'], ':id' => $supplier_id]);
                    $note .= " {$orderCount} purchase order" . ($orderCount === 1 ? ' was' : 's were') . " kept as history under the supplier's name.";
                }

                // Unlink everything else that still points at this supplier
                foreach ($refs as $ref) {
                    if (preg_match('/^[A-Za-z0-9_]+$/', $ref['tbl'] . $ref['col'])) {
                        $db->prepare("UPDATE `{$ref['tbl']}` SET `{$ref['col']}` = NULL WHERE `{$ref['col']}` = :id")
                           ->execute([':id' => $supplier_id]);
                    }
                }
                // Fallback for installations without foreign keys
                $db->prepare("UPDATE products SET supplier_id = NULL WHERE supplier_id = :id")->execute([':id' => $supplier_id]);
                $db->prepare("DELETE FROM suppliers WHERE id = :id")->execute([':id' => $supplier_id]);
                $db->commit();
                $success_message = "Supplier '" . htmlspecialchars($supplier['name']) . "' deleted." . $note;
            }
        } catch (Exception $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            $error_message = "Error deleting supplier: " . htmlspecialchars($e->getMessage());
        }
    return ['ok' => $error_message === '', 'message' => $error_message !== '' ? $error_message : $success_message];
}

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        die('Invalid CSRF token');
    }
    
    // Categories are no longer created, renamed or deleted here. A product's category is set in the
    // Database section (database.php); this panel only shows categories that products use.
    if (in_array($_POST['action'], ['add', 'edit', 'delete', 'bulk_delete'], true)) {
        $error_message = 'Categories are now managed through products: assign or create a category when adding or editing a product in the Database section.';
    }

    // Supplier management actions
    if ($_POST['action'] === 'add_supplier') {
        $name = trim($_POST['supplier_name']);
        $contact_person = trim($_POST['contact_person']);
        $email = trim($_POST['email']);
        $phone = trim($_POST['phone']);
        $address = trim($_POST['address']);
        
        if (!empty($name)) {
            try {
                $db->beginTransaction();
                
                // Add supplier
                $stmt = $db->prepare("INSERT INTO suppliers (name, contact_person, email, phone, address) VALUES (:name, :contact_person, :email, :phone, :address)");
                $stmt->execute([
                    ':name' => $name, 
                    ':contact_person' => $contact_person, 
                    ':email' => $email, 
                    ':phone' => $phone, 
                    ':address' => $address
                ]);
                
                // Check if admin wants to also add as location
                if (isAdmin() && isset($_POST['also_add_location_sup']) && (!empty($_POST['location_code']) || !empty($address))) {
                    // Create locations table if it doesn't exist
                    $db->exec("CREATE TABLE IF NOT EXISTS locations (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        name VARCHAR(100) NOT NULL,
                        code VARCHAR(20) UNIQUE NOT NULL,
                        type ENUM('warehouse', 'store', 'outlet') DEFAULT 'store',
                        address TEXT NULL,
                        phone VARCHAR(20) NULL,
                        email VARCHAR(100) NULL,
                        status ENUM('active', 'inactive') DEFAULT 'active',
                        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                    )");
                    
                    $location_code = !empty($_POST['location_code']) ? strtoupper(trim($_POST['location_code'])) : 'SUP' . rand(10, 99);
                    $location_type = $_POST['location_type'] ?? 'warehouse';
                    
                    try {
                        $stmt = $db->prepare("INSERT INTO locations (name, code, type, address, phone, email) VALUES (?, ?, ?, ?, ?, ?)");
                        $stmt->execute([$name, $location_code, $location_type, $address, $phone, $email]);
                    } catch (Exception $e) {
                        // If code already exists, try with different suffix
                        $location_code = 'SUP' . rand(100, 999);
                        $stmt = $db->prepare("INSERT INTO locations (name, code, type, address, phone, email) VALUES (?, ?, ?, ?, ?, ?)");
                        $stmt->execute([$name, $location_code, $location_type, $address, $phone, $email]);
                    }
                }
                
                $db->commit();
                $success_message = "Supplier '" . htmlspecialchars($name) . "' added successfully!" . (isset($_POST['also_add_location_sup']) ? " Also added as location." : "");
            } catch (Exception $e) {
                $db->rollback();
                $error_message = "Error adding supplier: " . $e->getMessage();
            }
        } else {
            $error_message = "Supplier name is required.";
        }
    }
    
    if ($_POST['action'] === 'edit_supplier' && isAdmin()) {
        $supplier_id = (int)$_POST['supplier_id'];
        $name = trim($_POST['supplier_name']);
        $contact_person = trim($_POST['contact_person']);
        $email = trim($_POST['email']);
        $phone = trim($_POST['phone']);
        $address = trim($_POST['address']);
        
        if (!empty($name)) {
            try {
                $stmt = $db->prepare("UPDATE suppliers SET name = :name, contact_person = :contact_person, email = :email, phone = :phone, address = :address WHERE id = :id");
                $stmt->execute([
                    ':name' => $name, 
                    ':contact_person' => $contact_person, 
                    ':email' => $email, 
                    ':phone' => $phone, 
                    ':address' => $address, 
                    ':id' => $supplier_id
                ]);
                $success_message = "Supplier updated successfully!";
            } catch (Exception $e) {
                $error_message = "Error updating supplier: " . $e->getMessage();
            }
        } else {
            $error_message = "Supplier name is required.";
        }
    }
    
    if ($_POST['action'] === 'delete_supplier' && isAdmin()) {
        $r = deleteSupplierCompletely($db, (int)($_POST['supplier_id'] ?? 0), (int)($_POST['move_to_supplier'] ?? 0));
        if ($r['ok']) { $success_message = $r['message']; } else { $error_message = $r['message']; }
    }

    if ($_POST['action'] === 'bulk_delete_suppliers' && isAdmin()) {
        $ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['supplier_ids'] ?? [])))));
        $moveTo = (int)($_POST['move_to_supplier'] ?? 0);
        if (in_array($moveTo, $ids, true)) {
            $error_message = 'The supplier chosen to receive the products is also selected for deletion. Choose another one.';
        } elseif (!$ids) {
            $error_message = 'Tick at least one supplier to delete.';
        } else {
            $done = 0; $failed = [];
            foreach ($ids as $id) {
                $r = deleteSupplierCompletely($db, $id, $moveTo);
                if ($r['ok']) { $done++; } else { $failed[] = $r['message']; }
            }
            if ($done) {
                $success_message = "Deleted {$done} supplier" . ($done === 1 ? '' : 's') . '. '
                    . ($moveTo > 0 ? 'Their products were moved to the chosen supplier.' : 'Their products now have no supplier.')
                    . ' Any purchase orders were kept as history.';
            }
            if ($failed) { $error_message = implode('<br>', $failed); }
        }
    }
    
    // Location management actions
    if ($_POST['action'] === 'add_location') {
        $name = trim($_POST['location_name']);
        $code = strtoupper(trim($_POST['location_code']));
        $type = $_POST['location_type'];
        $address = trim($_POST['location_address']);
        $phone = trim($_POST['location_phone']);
        $email = trim($_POST['location_email']);
        
        if (!empty($name) && !empty($code)) {
            try {
                // Create locations table if it doesn't exist
                $db->exec("CREATE TABLE IF NOT EXISTS locations (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    name VARCHAR(100) NOT NULL,
                    code VARCHAR(20) UNIQUE NOT NULL,
                    type ENUM('warehouse', 'store', 'outlet') DEFAULT 'store',
                    address TEXT NULL,
                    phone VARCHAR(20) NULL,
                    email VARCHAR(100) NULL,
                    status ENUM('active', 'inactive') DEFAULT 'active',
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                )");
                
                $stmt = $db->prepare("INSERT INTO locations (name, code, type, address, phone, email) VALUES (:name, :code, :type, :address, :phone, :email)");
                $stmt->execute([
                    ':name' => $name, 
                    ':code' => $code, 
                    ':type' => $type, 
                    ':address' => $address, 
                    ':phone' => $phone, 
                    ':email' => $email
                ]);
                $success_message = "Location '{$name}' added successfully!";
            } catch (Exception $e) {
                $error_message = "Error adding location: " . $e->getMessage();
            }
        } else {
            $error_message = "Location name and code are required.";
        }
    }
    
    if ($_POST['action'] === 'edit_location' && isAdmin()) {
        $location_id = (int)$_POST['location_id'];
        $name = trim($_POST['location_name']);
        $code = strtoupper(trim($_POST['location_code']));
        $type = $_POST['location_type'];
        $address = trim($_POST['location_address']);
        $phone = trim($_POST['location_phone']);
        $email = trim($_POST['location_email']);
        
        if (!empty($name) && !empty($code)) {
            try {
                $stmt = $db->prepare("UPDATE locations SET name = :name, code = :code, type = :type, address = :address, phone = :phone, email = :email WHERE id = :id");
                $stmt->execute([
                    ':name' => $name, 
                    ':code' => $code, 
                    ':type' => $type, 
                    ':address' => $address, 
                    ':phone' => $phone, 
                    ':email' => $email, 
                    ':id' => $location_id
                ]);
                $success_message = "Location updated successfully!";
            } catch (Exception $e) {
                $error_message = "Error updating location: " . $e->getMessage();
            }
        } else {
            $error_message = "Location name and code are required.";
        }
    }
    
    if ($_POST['action'] === 'delete_location' && isAdmin()) {
        $location_id = (int)$_POST['location_id'];
        
        try {
            $db->beginTransaction();
            
            // Get location name for confirmation
            $stmt = $db->prepare("SELECT name FROM locations WHERE id = :id");
            $stmt->execute([':id' => $location_id]);
            $location = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if ($location) {
                // Check if location has any stock
                $stmt = $db->prepare("SELECT COUNT(*) as count FROM product_locations WHERE location_id = :id");
                $stmt->execute([':id' => $location_id]);
                $stock_count = $stmt->fetch(PDO::FETCH_ASSOC)['count'];
                
                if ($stock_count > 0) {
                    $error_message = "Cannot delete location '{$location['name']}' - it has stock allocated. Please transfer stock first.";
                } else {
                    // Delete the location
                    $stmt = $db->prepare("DELETE FROM locations WHERE id = :id");
                    $stmt->execute([':id' => $location_id]);
                    
                    $success_message = "Location '{$location['name']}' deleted successfully.";
                    $db->commit();
                }
            } else {
                $error_message = "Location not found.";
            }
        } catch (Exception $e) {
            if ($db->inTransaction()) {
                $db->rollback();
            }
            $error_message = "Error deleting location: " . $e->getMessage();
        }
    }
}

// Categories overview: only categories that registered products actually use. INNER JOIN drops empty
// categories; grouping by the normalised name returns each category name once (DISTINCT names).
$stmt = $db->query(
    "SELECT MIN(c.id) AS id, MIN(c.name) AS name, COUNT(DISTINCT p.id) AS product_count,
            COUNT(DISTINCT CASE WHEN p.is_active = 1 THEN p.id END) AS active_count,
            COUNT(DISTINCT CASE WHEN p.is_active = 0 THEN p.id END) AS archived_count,
            COALESCE(SUM(CASE WHEN p.is_active = 1 THEN p.stock_quantity END), 0) AS units_in_stock
     FROM categories c
     INNER JOIN products p ON p.category_id = c.id
     GROUP BY LOWER(TRIM(c.name))
     ORDER BY MIN(c.name)"
);
$categories = $stmt->fetchAll(PDO::FETCH_ASSOC);
$uncategorised_count = (int)$db->query('SELECT COUNT(*) FROM products WHERE category_id IS NULL')->fetchColumn();

// Which tab to open: the one the last action was on, or ?tab=suppliers / ?tab=locations
$activeTab = $_GET['tab'] ?? 'categories';
if (isset($_POST['action'])) {
    if (strpos($_POST['action'], 'supplier') !== false) { $activeTab = 'suppliers'; }
    elseif (strpos($_POST['action'], 'location') !== false) { $activeTab = 'locations'; }
}
if (!in_array($activeTab, ['categories', 'suppliers', 'locations'], true)) { $activeTab = 'categories'; }

// Get all suppliers with product counts
$stmt = $db->query("SELECT s.*, COUNT(p.id) as product_count 
                    FROM suppliers s 
                    LEFT JOIN products p ON s.id = p.supplier_id 
                    GROUP BY s.id 
                    ORDER BY s.name");
$suppliers = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Get all locations
try {
    // Create locations table if it doesn't exist
    $db->exec("CREATE TABLE IF NOT EXISTS locations (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(100) NOT NULL,
        code VARCHAR(20) UNIQUE NOT NULL,
        type ENUM('warehouse', 'store', 'outlet') DEFAULT 'store',
        address TEXT NULL,
        phone VARCHAR(20) NULL,
        email VARCHAR(100) NULL,
        status ENUM('active', 'inactive') DEFAULT 'active',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");
    
    $stmt = $db->query("SELECT l.*, 
                        COALESCE(SUM(pl.stock_quantity), 0) as total_stock,
                        COUNT(DISTINCT pl.product_id) as product_count
                        FROM locations l 
                        LEFT JOIN product_locations pl ON l.id = pl.location_id 
                        GROUP BY l.id 
                        ORDER BY l.name");
    $locations = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $locations = [];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Categories - Inventory System</title>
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
        
        /* Enhanced Action Buttons Styling */
        .action-buttons {
            display: flex;
            gap: 12px;
            flex-wrap: wrap;
            align-items: center;
        }
        
        .action-buttons .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 12px 24px;
            font-size: 0.875rem;
            font-weight: 600;
            line-height: 1.5;
            border-radius: 25px;
            transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
            text-decoration: none;
            white-space: nowrap;
            min-height: 44px;
            border: 2px solid transparent;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.1);
            position: relative;
            overflow: hidden;
        }
        
        .action-buttons .btn::before {
            content: '';
            position: absolute;
            top: 0;
            left: -100%;
            width: 100%;
            height: 100%;
            background: linear-gradient(90deg, transparent, rgba(255, 255, 255, 0.2), transparent);
            transition: left 0.5s ease;
        }
        
        .action-buttons .btn:hover::before {
            left: 100%;
        }
        
        .action-buttons .btn i {
            margin-right: 8px;
            font-size: 1.1rem;
            position: relative;
            z-index: 1;
        }
        
        .action-buttons .btn span {
            position: relative;
            z-index: 1;
        }
        
        .action-buttons .btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 6px 20px rgba(0, 0, 0, 0.15);
        }
        
        .action-buttons .btn:active {
            transform: translateY(0);
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.1);
        }
        
        /* Specific button styles */
        .action-buttons .btn-primary {
            color: #fff;
            background: linear-gradient(135deg, #007bff 0%, #0056b3 100%);
            border-color: #007bff;
        }
        
        .action-buttons .btn-primary:hover {
            background: linear-gradient(135deg, #0056b3 0%, #004085 100%);
            border-color: #0056b3;
            color: #fff;
        }
        
        .action-buttons .btn-success {
            color: #fff;
            background: linear-gradient(135deg, #28a745 0%, #1e7e34 100%);
            border-color: #28a745;
        }
        
        .action-buttons .btn-success:hover {
            background: linear-gradient(135deg, #1e7e34 0%, #155724 100%);
            border-color: #1e7e34;
            color: #fff;
        }
        
        /* Responsive adjustments */
        @media (max-width: 768px) {
            .action-buttons {
                justify-content: center;
                width: 100%;
                margin-top: 15px;
                gap: 8px;
            }
            
            .action-buttons .btn {
                font-size: 0.8rem;
                padding: 10px 20px;
                min-height: 40px;
                border-radius: 20px;
            }
            
            .action-buttons .btn i {
                margin-right: 6px;
                font-size: 1rem;
            }
        }
        
        @media (max-width: 576px) {
            .action-buttons {
                flex-direction: column;
                gap: 10px;
            }
            
            .action-buttons .btn {
                width: 100%;
                max-width: 280px;
            }
        }
        
        /* Modal button consistency */
        .modal-footer .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 10px 20px;
            font-size: 0.875rem;
            font-weight: 500;
            line-height: 1.5;
            border-radius: 8px;
            transition: all 0.2s ease-in-out;
            text-decoration: none;
            white-space: nowrap;
            min-height: 40px;
            border: 1px solid transparent;
        }
        
        .modal-footer .btn i {
            margin-right: 6px;
        }
        
        .modal-footer .btn:hover {
            transform: translateY(-1px);
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.15);
        }
        
        /* Table action buttons */
        .table .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 4px 8px;
            font-size: 0.8rem;
            font-weight: 500;
            line-height: 1.4;
            border-radius: 6px;
            transition: all 0.2s ease-in-out;
            text-decoration: none;
            white-space: nowrap;
            min-height: 32px;
            margin: 0 2px;
        }
        
        .table .btn i {
            margin-right: 4px;
            font-size: 0.9rem;
        }
        
        .table .btn:hover {
            transform: translateY(-1px);
            box-shadow: 0 2px 4px rgba(0, 0, 0, 0.1);
        }
        
        /* Ensure consistent button spacing */
        .btn i {
            margin-right: 0.375rem;
        }
        
        .btn i:only-child {
            margin-right: 0;
        }
        
        /* Fix button group alignment */
        .d-flex.gap-2 .btn {
            margin: 0;
        }
        
        /* Ensure buttons don't wrap unnecessarily */
        .btn {
            flex-shrink: 0;
        }
        
        /* Enhanced table styling */
        .table-hover tbody tr:hover {
            background: linear-gradient(135deg, rgba(59, 130, 246, 0.05) 0%, rgba(37, 99, 235, 0.05) 100%) !important;
            transform: translateX(2px);
            transition: all 0.3s ease;
        }
        
        .table thead th {
            background: linear-gradient(135deg, #f8f9fa 0%, #e9ecef 100%);
            border-bottom: 2px solid #dee2e6;
            font-weight: 600;
            text-transform: uppercase;
            font-size: 0.875rem;
            letter-spacing: 0.5px;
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
        .btn-outline-warning:hover,
        .btn-danger:hover {
            transform: translateY(-1px);
            box-shadow: 0 2px 4px rgba(0, 0, 0, 0.1);
        }
    </style>
</head>
<body>
    <?php include 'includes/navbar.php'; ?>
    
    <div class="container-fluid">
        <div class="sidebar-overlay"></div>
        <?php include 'includes/sidebar.php'; ?>
        
        <main>
            <?php if ($success_message): ?>
                <div class="alert alert-success alert-dismissible fade show" role="alert">
                    <i class="bi bi-check-circle"></i> <?php echo $success_message; ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>
            
            <?php if ($error_message): ?>
                <div class="alert alert-danger alert-dismissible fade show" role="alert">
                    <i class="bi bi-exclamation-triangle"></i> <?php echo $error_message; ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

                <div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
                <h1 class="h2"><i class="bi bi-tags"></i> Categories, Suppliers &amp; Locations</h1>
                <div class="d-flex gap-2 align-items-center">
                    <!-- Context-aware buttons - show only relevant one -->
                    <button class="btn btn-primary add-btn" data-tab="suppliers" data-bs-toggle="modal" data-bs-target="#addSupplierModal" style="display: none;">
                        <i class="bi bi-plus-lg me-2"></i> Add Supplier
                    </button>
                    <button class="btn btn-primary add-btn" data-tab="locations" data-bs-toggle="modal" data-bs-target="#addLocationModal" style="display: none;">
                        <i class="bi bi-plus-lg me-2"></i> Add Location
                    </button>
                </div>
            </div>

            <!-- Navigation Tabs -->
            <ul class="nav nav-tabs mb-4" id="managementTabs" role="tablist">
                <li class="nav-item" role="presentation">
                    <button class="nav-link active" id="categories-tab" data-bs-toggle="tab" data-bs-target="#categories-pane" type="button" role="tab" data-tab-name="categories">
                        <i class="bi bi-tags"></i> Categories (<?php echo count($categories); ?>)
                    </button>
                </li>
                <li class="nav-item" role="presentation">
                    <button class="nav-link" id="suppliers-tab" data-bs-toggle="tab" data-bs-target="#suppliers-pane" type="button" role="tab" data-tab-name="suppliers">
                        <i class="bi bi-truck"></i> Suppliers (<?php echo count($suppliers); ?>)
                    </button>
                </li>
                <li class="nav-item" role="presentation">
                    <button class="nav-link" id="locations-tab" data-bs-toggle="tab" data-bs-target="#locations-pane" type="button" role="tab" data-tab-name="locations">
                        <i class="bi bi-geo-alt"></i> Locations (<?php echo count($locations); ?>)
                    </button>
                </li>
            </ul>

            <!-- Tab Content -->
            <div class="tab-content" id="managementTabsContent">
                <!-- Categories Tab -->
                <div class="tab-pane fade show active" id="categories-pane" role="tabpanel">
                    <div class="card">
                        <div class="card-header">
                            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                                <h5 class="mb-0"><i class="bi bi-tags"></i> Categories in use</h5>
                                <a class="btn btn-sm btn-outline-primary" href="database.php"><i class="bi bi-database me-1"></i> Assign categories in Database</a>
                            </div>
                        </div>
                        <div class="card-body">
                            <p class="text-muted small mb-3">
                                This overview is built automatically from your products. A category appears here only when at least one product uses it,
                                and each name is shown once. To create or change a category, add or edit a product in the
                                <a href="database.php">Database</a> section and choose or type its category.
                            </p>
                            <?php if (empty($categories)): ?>
                                <div class="text-center text-muted py-5">
                                    <i class="bi bi-tags" style="font-size: 3rem;"></i>
                                    <p class="mt-2">No product has a category yet. Assign categories to products in the <a href="database.php">Database</a> section.</p>
                                </div>
                            <?php else: ?>
                                <div class="table-responsive">
                                    <table class="table table-striped table-hover" id="categoriesTable">
                                        <thead class="table-dark">
                                            <tr>
                                                <th>Category</th>
                                                <th class="text-end">Products</th>
                                                <th class="text-end">Active</th>
                                                <th class="text-end">Archived</th>
                                                <th class="text-end">Units in stock</th>
                                                <th>View</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($categories as $category): ?>
                                                <tr>
                                                    <td><strong><?php echo htmlspecialchars($category['name']); ?></strong></td>
                                                    <td class="text-end"><span class="badge bg-primary"><?php echo (int)$category['product_count']; ?></span></td>
                                                    <td class="text-end"><?php echo (int)$category['active_count']; ?></td>
                                                    <td class="text-end"><?php echo (int)$category['archived_count']; ?></td>
                                                    <td class="text-end"><?php echo number_format((int)$category['units_in_stock']); ?></td>
                                                    <td>
                                                        <div class="d-flex flex-wrap gap-1">
                                                            <a class="btn btn-sm btn-outline-secondary" href="products.php?status_filter=all&amp;category_filter=<?php echo (int)$category['id']; ?>" title="View products in this category"><i class="bi bi-box-seam"></i> Products</a>
                                                            <a class="btn btn-sm btn-outline-primary" href="database.php?status=all&amp;category=<?php echo (int)$category['id']; ?>" title="Manage these products in Database"><i class="bi bi-database"></i> Database</a>
                                                        </div>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            <?php endif; ?>
                            <?php if ($uncategorised_count > 0): ?>
                                <p class="small text-muted mb-0 mt-2">
                                    <i class="bi bi-info-circle"></i> <?php echo $uncategorised_count; ?> product<?php echo $uncategorised_count === 1 ? ' has' : 's have'; ?> no category.
                                    <a href="database.php?status=all&amp;category=none">Assign them in Database</a>.
                                </p>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- Suppliers Tab -->
                <div class="tab-pane fade" id="suppliers-pane" role="tabpanel">
                    <div class="card">
                        <div class="card-header">
                            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                                <h5 class="mb-0"><i class="bi bi-truck"></i> Manage Suppliers</h5>
                                <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#addSupplierModal">
                                    <i class="bi bi-plus-lg me-1"></i> Add Supplier
                                </button>
                            </div>
                        </div>
                        <div class="card-body">
                            <?php if (empty($suppliers)): ?>
                                <div class="text-center text-muted py-5">
                                    <i class="bi bi-truck" style="font-size: 3rem;"></i>
                                    <p class="mt-2">No suppliers found. Add your first supplier!</p>
                                </div>
                            <?php else: ?>
                                <div class="table-responsive">
                                    <style>
                                        #suppliersTable td, #suppliersTable th { vertical-align: middle; }
                                        #suppliersTable td.sup-email { overflow-wrap: anywhere; }
                                        #suppliersTable td.sup-phone { white-space: nowrap; }
                                        #suppliersTable .sup-actions { white-space: nowrap; }
                                        #suppliersTable .sup-actions .btn { padding: .3rem .65rem; font-size: .82rem; }
                                    </style>
                                    <form method="POST" id="bulkSupplierForm" onsubmit="return confirmBulkSupplierDelete();">
                                    <input type="hidden" name="csrf_token" value="<?php echo generateCSRFToken(); ?>">
                                    <input type="hidden" name="action" value="bulk_delete_suppliers">
                                    <div class="d-flex flex-wrap align-items-center gap-2 mb-3 p-2 border rounded" id="bulkSupplierBar">
                                        <span class="fw-semibold"><span id="bulkSupplierCount">0</span> selected</span>
                                        <select name="move_to_supplier" id="bulkMoveTo" class="form-select form-select-sm" style="width:auto;max-width:320px;">
                                            <option value="0">Products of deleted suppliers: keep with no supplier</option>
                                            <?php foreach ($suppliers as $sup): ?>
                                                <option value="<?php echo (int)$sup['id']; ?>">Products of deleted suppliers: move to <?php echo htmlspecialchars($sup['name']); ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                        <button type="submit" class="btn btn-sm btn-danger" id="bulkSupplierDelete" disabled>
                                            <i class="bi bi-trash"></i> Delete selected
                                        </button>
                                    </div>
                                    <table class="table table-striped table-hover" id="suppliersTable">
                                        <thead class="table-dark">
                                            <tr>
                                                <th style="width:42px;"><input type="checkbox" class="form-check-input" id="supSelectAll" title="Select all suppliers"></th>
                                                <th>Name</th>
                                                <th>Actions</th>
                                                <th>Contact Person</th>
                                                <th>Email</th>
                                                <th>Phone</th>
                                                <th>Products</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($suppliers as $supplier):
                                                $supArgs = htmlspecialchars(json_encode([(int)$supplier['id'], $supplier['name'], $supplier['contact_person'] ?? '', $supplier['email'] ?? '', $supplier['phone'] ?? '', $supplier['address'] ?? '']), ENT_QUOTES, 'UTF-8');
                                                $delArgs = htmlspecialchars(json_encode([(int)$supplier['id'], $supplier['name'], (int)$supplier['product_count']]), ENT_QUOTES, 'UTF-8');
                                            ?>
                                                <tr>
                                                    <td><input type="checkbox" class="form-check-input sup-check" name="supplier_ids[]" value="<?php echo (int)$supplier['id']; ?>" data-name="<?php echo htmlspecialchars($supplier['name']); ?>"></td>
                                                    <td><strong><?php echo htmlspecialchars($supplier['name']); ?></strong></td>
                                                    <td class="sup-actions">
                                                        <button type="button" class="btn btn-sm btn-outline-primary me-1" title="Edit this supplier (fix typing errors)"
                                                                onclick="editSupplier.apply(null, <?php echo $supArgs; ?>)">
                                                            <i class="bi bi-pencil-square"></i> Edit
                                                        </button>
                                                        <button type="button" class="btn btn-sm btn-outline-danger" title="Delete this supplier"
                                                                onclick="showDeleteSupplierModal.apply(null, <?php echo $delArgs; ?>)">
                                                            <i class="bi bi-trash"></i> Delete
                                                        </button>
                                                    </td>
                                                    <td><?php echo htmlspecialchars($supplier['contact_person'] ?? ''); ?></td>
                                                    <td class="sup-email"><?php echo htmlspecialchars($supplier['email'] ?? ''); ?></td>
                                                    <td class="sup-phone"><?php echo htmlspecialchars($supplier['phone'] ?? ''); ?></td>
                                                    <td><span class="badge bg-success"><?php echo (int)$supplier['product_count']; ?> products</span></td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                    </form>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- Locations Tab -->
                <div class="tab-pane fade" id="locations-pane" role="tabpanel">
                    <div class="card">
                        <div class="card-header">
                            <h5 class="mb-0"><i class="bi bi-geo-alt"></i> Manage Locations</h5>
                        </div>
                        <div class="card-body">
                            <?php if (empty($locations)): ?>
                                <div class="text-center text-muted py-5">
                                    <i class="bi bi-geo-alt" style="font-size: 3rem;"></i>
                                    <p class="mt-2">No locations found. Add your first location!</p>
                                </div>
                            <?php else: ?>
                                <div class="table-responsive">
                                    <table class="table table-striped table-hover" id="locationsTable">
                                        <thead class="table-dark">
                                            <tr>
                                                <th>ID</th>
                                                <th>Name</th>
                                                <th>Code</th>
                                                <th>Type</th>
                                                <th>Address</th>
                                                <th>Stock</th>
                                                <th>Products</th>
                                                <th>Actions</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($locations as $location): ?>
                                                <tr>
                                                    <td><?php echo $location['id']; ?></td>
                                                    <td>
                                                        <strong><?php echo htmlspecialchars($location['name']); ?></strong>
                                                    </td>
                                                    <td>
                                                        <span class="badge bg-secondary"><?php echo htmlspecialchars($location['code']); ?></span>
                                                    </td>
                                                    <td>
                                                        <span class="badge bg-<?php echo $location['type'] === 'warehouse' ? 'primary' : ($location['type'] === 'store' ? 'success' : 'info'); ?>">
                                                            <?php echo ucfirst($location['type']); ?>
                                                        </span>
                                                    </td>
                                                    <td><?php echo htmlspecialchars($location['address'] ?? 'Not specified'); ?></td>
                                                    <td>
                                                        <span class="badge bg-warning"><?php echo $location['total_stock']; ?> units</span>
                                                    </td>
                                                    <td>
                                                        <span class="badge bg-info"><?php echo $location['product_count']; ?> products</span>
                                                    </td>
                                                    <td>
                                                        <?php if (isAdmin()): ?>
                                                            <div class="action-buttons">
                                                                <button class="btn btn-icon" 
                                                                        title="Edit Location"
                                                                        onclick="editLocation(<?php echo $location['id']; ?>, '<?php echo htmlspecialchars($location['name']); ?>', '<?php echo htmlspecialchars($location['code']); ?>', '<?php echo $location['type']; ?>', '<?php echo htmlspecialchars($location['address'] ?? ''); ?>', '<?php echo htmlspecialchars($location['phone'] ?? ''); ?>', '<?php echo htmlspecialchars($location['email'] ?? ''); ?>')">
                                                                    <i class="bi bi-pencil"></i>
                                                                </button>
                                                                
                                                                <?php if ($location['total_stock'] == 0): ?>
                                                                    <form method="POST" style="display: inline;">
                                                                        <input type="hidden" name="csrf_token" value="<?php echo generateCSRFToken(); ?>">
                                                                        <input type="hidden" name="action" value="delete_location">
                                                                        <input type="hidden" name="location_id" value="<?php echo $location['id']; ?>">
                                                                        <button type="submit" class="btn btn-icon btn-danger-hover" 
                                                                                title="Delete Location"
                                                                                onclick="return confirm('Delete this location? This action cannot be undone.')">
                                                                            <i class="bi bi-trash"></i>
                                                                        </button>
                                                                    </form>
                                                                <?php else: ?>
                                                                    <button class="btn btn-icon" disabled title="Cannot delete location with stock">
                                                                        <i class="bi bi-exclamation-triangle me-1"></i> Has Stock
                                                                    </button>
                                                                <?php endif; ?>
                                                            </div>
                                                        <?php endif; ?>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        </main>
    </div>

    <!-- Add Supplier Modal -->
    <div class="modal fade" id="addSupplierModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <form method="POST">
                    <input type="hidden" name="csrf_token" value="<?php echo generateCSRFToken(); ?>">
                    <input type="hidden" name="action" value="add_supplier">
                    <div class="modal-header">
                        <h5 class="modal-title">
                            <i class="bi bi-plus-circle"></i> Add New Supplier
                        </h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label class="form-label">Supplier Name *</label>
                                    <input type="text" name="supplier_name" class="form-control" required placeholder="Enter supplier name">
                                </div>
                                <div class="mb-3">
                                    <label class="form-label">Contact Person</label>
                                    <input type="text" name="contact_person" class="form-control" placeholder="Contact person name">
                                </div>
                                <div class="mb-3">
                                    <label class="form-label">Email</label>
                                    <input type="email" name="email" class="form-control" placeholder="supplier@example.com">
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label class="form-label">Phone</label>
                                    <input type="text" name="phone" class="form-control" placeholder="Phone number">
                                </div>
                                <div class="mb-3">
                                    <label class="form-label">Address</label>
                                    <textarea name="address" class="form-control" rows="4" placeholder="Full address"></textarea>
                                </div>
                                <?php if (isAdmin()): ?>
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" id="also_add_location_sup" onchange="toggleLocationFields('sup')">
                                    <label class="form-check-label" for="also_add_location_sup">
                                        <small>Also add as location</small>
                                    </label>
                                </div>
                                <?php endif; ?>
                            </div>
                        </div>
                        
                        <?php if (isAdmin()): ?>
                        <!-- Location Fields (Hidden by default) -->
                        <div id="location_fields_sup" style="display: none;">
                            <hr>
                            <h6 class="text-muted"><i class="bi bi-geo-alt"></i> Location Details</h6>
                            <div class="row">
                                <div class="col-md-6">
                                    <div class="mb-3">
                                        <label class="form-label">Location Code</label>
                                        <input type="text" name="location_code" class="form-control" placeholder="e.g., SUP01, WH02" maxlength="20">
                                        <small class="text-muted">Will auto-generate if empty</small>
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <div class="mb-3">
                                        <label class="form-label">Location Type</label>
                                        <select name="location_type" class="form-select">
                                            <option value="warehouse">Warehouse</option>
                                            <option value="store">Store</option>
                                            <option value="outlet">Outlet</option>
                                        </select>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <?php endif; ?>
                    </div>
                    <div class="modal-footer d-flex justify-content-end gap-2">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-success">
                            <i class="bi bi-check-lg"></i> Add Supplier
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Edit Supplier Modal -->
    <div class="modal fade" id="editSupplierModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <form method="POST">
                    <input type="hidden" name="csrf_token" value="<?php echo generateCSRFToken(); ?>">
                    <input type="hidden" name="action" value="edit_supplier">
                    <input type="hidden" name="supplier_id" id="edit_supplier_id">
                    <div class="modal-header">
                        <h5 class="modal-title">
                            <i class="bi bi-pencil"></i> Edit Supplier
                        </h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label class="form-label">Supplier Name *</label>
                                    <input type="text" name="supplier_name" id="edit_supplier_name" class="form-control" required>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label">Contact Person</label>
                                    <input type="text" name="contact_person" id="edit_contact_person" class="form-control">
                                </div>
                                <div class="mb-3">
                                    <label class="form-label">Email</label>
                                    <input type="email" name="email" id="edit_supplier_email" class="form-control">
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label class="form-label">Phone</label>
                                    <input type="text" name="phone" id="edit_supplier_phone" class="form-control">
                                </div>
                                <div class="mb-3">
                                    <label class="form-label">Address</label>
                                    <textarea name="address" id="edit_supplier_address" class="form-control" rows="4"></textarea>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer d-flex justify-content-end gap-2">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-check-lg"></i> Update Supplier
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Delete Supplier Modal -->
    <div class="modal fade" id="deleteSupplierModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <form method="POST">
                    <input type="hidden" name="csrf_token" value="<?php echo generateCSRFToken(); ?>">
                    <input type="hidden" name="action" value="delete_supplier">
                    <input type="hidden" name="supplier_id" id="delete_supplier_id">
                    <div class="modal-header">
                        <h5 class="modal-title text-danger">
                            <i class="bi bi-exclamation-triangle"></i> Delete Supplier
                        </h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <p>Delete supplier <strong id="delete_supplier_name"></strong>? This cannot be undone.</p>
                        <div id="delete_supplier_products_block">
                            <div class="alert alert-warning">
                                <i class="bi bi-exclamation-triangle"></i>
                                This supplier is linked to <strong id="delete_supplier_product_count"></strong> product(s). The products are kept.
                            </div>
                            <div class="mb-3">
                                <label class="form-label">What should happen to those products?</label>
                                <select name="move_to_supplier" class="form-select">
                                <option value="0">Keep them with no supplier</option>
                                <?php foreach ($suppliers as $sup): ?>
                                    <option value="<?php echo $sup['id']; ?>">Move them to <?php echo htmlspecialchars($sup['name']); ?></option>
                                <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer d-flex justify-content-end gap-2">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-danger">
                            <i class="bi bi-trash"></i> Delete Supplier
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Edit Location Modal -->
    <div class="modal fade" id="editLocationModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <form method="POST">
                    <input type="hidden" name="csrf_token" value="<?php echo generateCSRFToken(); ?>">
                    <input type="hidden" name="action" value="edit_location">
                    <input type="hidden" name="location_id" id="edit_location_id">
                    <div class="modal-header">
                        <h5 class="modal-title">
                            <i class="bi bi-pencil"></i> Edit Location
                        </h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <div class="row">
                            <div class="col-md-8">
                                <div class="mb-3">
                                    <label class="form-label">Location Name</label>
                                    <input type="text" name="location_name" id="edit_location_name" class="form-control" required>
                                </div>
                            </div>
                            <div class="col-md-4">
                                <div class="mb-3">
                                    <label class="form-label">Code</label>
                                    <input type="text" name="location_code" id="edit_location_code" class="form-control" required maxlength="20">
                                </div>
                            </div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Type</label>
                            <select name="location_type" id="edit_location_type" class="form-select" required>
                                <option value="store">Store</option>
                                <option value="warehouse">Warehouse</option>
                                <option value="outlet">Outlet</option>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Address</label>
                            <textarea name="location_address" id="edit_location_address" class="form-control" rows="3"></textarea>
                        </div>
                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label class="form-label">Phone</label>
                                    <input type="tel" name="location_phone" id="edit_location_phone" class="form-control">
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label class="form-label">Email</label>
                                    <input type="email" name="location_email" id="edit_location_email" class="form-control">
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer d-flex justify-content-end gap-2">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-check-lg"></i> Update Location
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <?php include 'includes/chatbot.php'; ?>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="js/chatbot.js?v=<?php echo time(); ?>"></script>
    <script src="js/mobile.js?v=<?php echo time(); ?>"></script>
    
    <script>
        // Context-aware button switching
        function updateActionButtons(activeTab) {
            // Hide all add buttons
            document.querySelectorAll('.add-btn').forEach(btn => {
                btn.style.display = 'none';
            });
            
            // Show only relevant button
            const relevantBtn = document.querySelector(`.add-btn[data-tab="${activeTab}"]`);
            if (relevantBtn) {
                relevantBtn.style.display = 'inline-flex';
            }
        }

        // Initialize on page load
        document.addEventListener('DOMContentLoaded', function() {
            // Set up tab change listeners
            document.querySelectorAll('.nav-link[data-tab-name]').forEach(tab => {
                tab.addEventListener('click', function() {
                    updateActionButtons(this.dataset.tabName);
                });
            });
            
            // Open the tab the last action was on (or ?tab=...)
            const startTab = <?php echo json_encode($activeTab); ?>;
            const startBtn = document.querySelector('.nav-link[data-tab-name="' + startTab + '"]');
            if (startBtn && startTab !== 'categories') { bootstrap.Tab.getOrCreateInstance(startBtn).show(); }
            updateActionButtons(startTab);
        });

        // Bulk supplier selection
        document.addEventListener('DOMContentLoaded', function () {
            const all = document.getElementById('supSelectAll');
            if (!all) return;
            const boxes = () => Array.from(document.querySelectorAll('.sup-check'));
            const refresh = () => {
                const ticked = boxes().filter(b => b.checked);
                document.getElementById('bulkSupplierCount').textContent = ticked.length;
                document.getElementById('bulkSupplierDelete').disabled = ticked.length === 0;
                all.checked = ticked.length > 0 && ticked.length === boxes().length;
                all.indeterminate = ticked.length > 0 && ticked.length < boxes().length;
                const ids = ticked.map(b => b.value);
                const move = document.getElementById('bulkMoveTo');
                Array.from(move.options).forEach(o => { o.hidden = ids.includes(o.value); });
                if (ids.includes(move.value)) move.value = '0';
            };
            all.addEventListener('change', () => { boxes().forEach(b => b.checked = all.checked); refresh(); });
            boxes().forEach(b => b.addEventListener('change', refresh));
            refresh();
        });

        function confirmBulkSupplierDelete() {
            const names = Array.from(document.querySelectorAll('.sup-check:checked')).map(b => b.dataset.name);
            if (!names.length) return false;
            const shown = names.slice(0, 10).join('\n• ') + (names.length > 10 ? '\n…and ' + (names.length - 10) + ' more' : '');
            return confirm('Delete these ' + names.length + ' supplier(s)? This cannot be undone.\n\n• ' + shown);
        }

        function editSupplier(id, name, contactPerson, email, phone, address) {
            document.getElementById('edit_supplier_id').value = id;
            document.getElementById('edit_supplier_name').value = name;
            document.getElementById('edit_contact_person').value = contactPerson;
            document.getElementById('edit_supplier_email').value = email;
            document.getElementById('edit_supplier_phone').value = phone;
            document.getElementById('edit_supplier_address').value = address;
            
            const modal = new bootstrap.Modal(document.getElementById('editSupplierModal'));
            modal.show();
        }
        
        function showDeleteSupplierModal(id, name, productCount) {
            document.getElementById('delete_supplier_id').value = id;
            document.getElementById('delete_supplier_name').textContent = name;
            document.getElementById('delete_supplier_product_count').textContent = productCount;
            document.getElementById('delete_supplier_products_block').style.display = productCount > 0 ? '' : 'none';
            
            // Remove the supplier being deleted from the dropdown
            const select = document.querySelector('#deleteSupplierModal select[name="move_to_supplier"]');
            select.value = '0';
            const options = select.querySelectorAll('option');
            options.forEach(option => {
                if (option.value == id) {
                    option.style.display = 'none';
                } else {
                    option.style.display = '';
                }
            });
            
            const modal = new bootstrap.Modal(document.getElementById('deleteSupplierModal'));
            modal.show();
        }

        function editLocation(id, name, code, type, address, phone, email) {
            document.getElementById('edit_location_id').value = id;
            document.getElementById('edit_location_name').value = name;
            document.getElementById('edit_location_code').value = code;
            document.getElementById('edit_location_type').value = type;
            document.getElementById('edit_location_address').value = address;
            document.getElementById('edit_location_phone').value = phone;
            document.getElementById('edit_location_email').value = email;
            
            const modal = new bootstrap.Modal(document.getElementById('editLocationModal'));
            modal.show();
        }

        function toggleLocationFields(type) {
            const checkbox = document.getElementById('also_add_location_' + type);
            const fields = document.getElementById('location_fields_' + type);
            
            if (checkbox.checked) {
                fields.style.display = 'block';
            } else {
                fields.style.display = 'none';
            }
        }
    </script>
</body>
</html>