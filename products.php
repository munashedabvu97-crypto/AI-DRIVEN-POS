<?php
// basic includes
require_once 'config/database.php';
require_once 'config/session.php';
require_once 'config/error_handler.php';
require_once 'config/inventory.php';

requireLogin();
requireRole(['admin', 'manager']);

$database = new Database();
$db = $database->getConnection();

// Product changes (add, edit, delete, restore, stock) are made in the Database section (database.php).
// This page is read-only; any old form posted here is sent there.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Location: ' . (isAdmin() ? 'database.php' : 'products.php') . '?error=' . urlencode('Products are now managed in the Database section' . (isAdmin() ? '.' : '. Ask an administrator to make this change.')));
    exit();
}

// Check if user is searching for something
$search_term = $_GET['search'] ?? '';
$category_filter = $_GET['category_filter'] ?? '';
$stock_filter = $_GET['stock_filter'] ?? '';
$status_filter = $_GET['status_filter'] ?? 'active';
if (!in_array($status_filter, ['active', 'archived', 'all'], true)) {
    $status_filter = 'active';
}

$query = "SELECT p.*, c.name as category_name, s.name as supplier_name 
          FROM products p 
          LEFT JOIN categories c ON p.category_id = c.id 
          LEFT JOIN suppliers s ON p.supplier_id = s.id";

$conditions = [];
$params = [];

if ($status_filter === 'active') {
    $conditions[] = 'p.is_active = 1';
} elseif ($status_filter === 'archived') {
    $conditions[] = 'p.is_active = 0';
}

if (!empty($search_term)) {
    $conditions[] = "(p.product_name LIKE :search OR p.barcode LIKE :search)";
    $params[':search'] = "%$search_term%";
}

if (!empty($category_filter) && $category_filter !== '') {
    $conditions[] = "p.category_id = :category";
    $params[':category'] = $category_filter;
}

if (!empty($stock_filter) && $stock_filter !== '') {
    switch ($stock_filter) {
        case 'low':
            $conditions[] = "p.stock_quantity <= p.reorder_level AND p.stock_quantity > 0";
            break;
        case 'out':
            $conditions[] = "p.stock_quantity <= 0";
            break;
        case 'restock': // low + out of stock (the dashboard's "Needs restocking" list)
            $conditions[] = "p.stock_quantity <= p.reorder_level";
            break;
        case 'good':
            $conditions[] = "p.stock_quantity > p.reorder_level";
            break;
    }
}

if (!empty($conditions)) {
    $query .= " WHERE " . implode(" AND ", $conditions);
}

$query .= " ORDER BY p.date_added DESC";

$stmt = $db->prepare($query);
foreach ($params as $key => $value) {
    $stmt->bindValue($key, $value);
}
$stmt->execute();
$products = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Category filter: only categories that products actually use, each listed once
$categories = $db->query("SELECT DISTINCT c.id, c.name FROM categories c INNER JOIN products p ON p.category_id = c.id ORDER BY c.name")->fetchAll(PDO::FETCH_ASSOC);

// Counts for the Active / Archived / All tabs (so archived products are easy to find).
$status_counts = ['active' => 0, 'archived' => 0, 'all' => 0];
foreach ($db->query("SELECT is_active, COUNT(*) AS n FROM products GROUP BY is_active")->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $status_counts[(int)$row['is_active'] === 1 ? 'active' : 'archived'] += (int)$row['n'];
}
$status_counts['all'] = $status_counts['active'] + $status_counts['archived'];
$status_tab_url = function (string $status) use ($search_term, $category_filter, $stock_filter): string {
    return 'products.php?' . http_build_query(array_filter([
        'status_filter' => $status === 'active' ? '' : $status,
        'search' => $search_term,
        'category_filter' => $category_filter,
        'stock_filter' => $stock_filter,
    ], fn($v) => $v !== '' && $v !== null));
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Products - Inventory System</title>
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
        
        /* Clean table styling */
        .table-responsive {
            overflow-x: auto;
            border-radius: 8px;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.1);
        }
        
        .table tbody tr:hover {
            background-color: #f8f9fa !important;
        }
        
        /* Enhanced Action Buttons Styling */
        .action-buttons {
            white-space: nowrap;
            display: flex !important;
            flex-direction: row !important;
            gap: 0.5rem;
            align-items: center;
            justify-content: flex-start;
        }
        
        .action-buttons .btn {
            transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
            font-weight: 500;
            border: none;
            box-shadow: 0 2px 4px rgba(0, 0, 0, 0.1);
            position: relative;
            overflow: hidden;
            font-size: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            width: 32px;
            height: 32px;
            padding: 0;
            border-radius: 6px;
        }
        
        .action-buttons .btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.15);
        }
        
        .action-buttons .btn:active {
            transform: translateY(0);
            box-shadow: 0 2px 4px rgba(0, 0, 0, 0.1);
        }
        
        /* Specific button colors with enhanced styling */
        .action-buttons .btn-info {
            background: linear-gradient(135deg, #17a2b8, #138496);
            color: white;
        }
        
        .action-buttons .btn-info:hover {
            background: linear-gradient(135deg, #138496, #117a8b);
            color: white;
        }
        
        .action-buttons .btn-primary {
            background: linear-gradient(135deg, #007bff, #0056b3);
            color: white;
        }
        
        .action-buttons .btn-primary:hover {
            background: linear-gradient(135deg, #0056b3, #004085);
            color: white;
        }
        
        .action-buttons .btn-danger {
            background: linear-gradient(135deg, #dc3545, #c82333);
            color: white;
        }
        
        .action-buttons .btn-danger:hover {
            background: linear-gradient(135deg, #c82333, #bd2130);
            color: white;
        }
        
        .action-buttons .btn-warning {
            background: linear-gradient(135deg, #ffc107, #e0a800);
            color: #212529;
        }
        
        .action-buttons .btn-warning:hover {
            background: linear-gradient(135deg, #e0a800, #d39e00);
            color: #212529;
        }
        
        .action-buttons .btn-success {
            background: linear-gradient(135deg, #28a745, #1e7e34);
            color: white;
        }
        
        .action-buttons .btn-success:hover {
            background: linear-gradient(135deg, #1e7e34, #155724);
            color: white;
        }
        
        .action-buttons .btn-secondary {
            background: linear-gradient(135deg, #6c757d, #545b62);
            color: white;
        }
        
        .action-buttons .btn-secondary:hover {
            background: linear-gradient(135deg, #545b62, #495057);
            color: white;
        }
        
        /* Outline button styles */
        .action-buttons .btn-outline-secondary {
            border: 2px solid #6c757d;
            color: #6c757d;
            background: transparent;
        }
        
        .action-buttons .btn-outline-secondary:hover {
            background: linear-gradient(135deg, #6c757d, #545b62);
            border-color: #6c757d;
            color: white;
        }
        
        .action-buttons .btn-outline-success {
            border: 2px solid #28a745;
            color: #28a745;
            background: transparent;
        }
        
        .action-buttons .btn-outline-success:hover {
            background: linear-gradient(135deg, #28a745, #1e7e34);
            border-color: #28a745;
            color: white;
        }
        
        .action-buttons .btn-outline-warning {
            border: 2px solid #ffc107;
            color: #ffc107;
            background: transparent;
        }
        
        .action-buttons .btn-outline-warning:hover {
            background: linear-gradient(135deg, #ffc107, #e0a800);
            border-color: #ffc107;
            color: #212529;
        }
        
        .action-buttons .btn-outline-danger {
            border: 2px solid #dc3545;
            color: #dc3545;
            background: transparent;
        }
        
        .action-buttons .btn-outline-danger:hover {
            background: linear-gradient(135deg, #dc3545, #c82333);
            border-color: #dc3545;
            color: white;
        }
        
        /* Ripple effect for buttons */
        .action-buttons .btn::before {
            content: '';
            position: absolute;
            top: 50%;
            left: 50%;
            width: 0;
            height: 0;
            border-radius: 50%;
            background: rgba(255, 255, 255, 0.3);
            transform: translate(-50%, -50%);
            transition: width 0.3s, height 0.3s;
        }
        
        .action-buttons .btn:active::before {
            width: 300px;
            height: 300px;
        }
        
        /* Icon spacing */
        .action-buttons .btn i {
            margin-right: 4px;
        }
        
        /* Modal footer button styling */
        .modal-footer .btn {
            transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
            font-weight: 500;
            border: none;
            box-shadow: 0 2px 4px rgba(0, 0, 0, 0.1);
        }
        
        .modal-footer .btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.15);
        }
        
        /* Clean button styling */
        .btn-group .btn {
            transition: all 0.2s ease;
        }
        
        .btn-group .btn:hover {
            transform: translateY(-1px);
            box-shadow: 0 2px 4px rgba(0, 0, 0, 0.1);
        }
        
        /* Modal optimizations for no-scroll layout */
        .modal-dialog {
            max-height: calc(100vh - 40px);
            margin: 20px auto;
            display: flex;
            align-items: center;
        }
        
        .modal-content {
            max-height: calc(100vh - 40px);
            overflow: hidden;
            border-radius: 16px;
            border: none;
            box-shadow: 0 20px 60px rgba(0, 0, 0, 0.15);
        }
        
        .modal-header {
            padding: 24px 32px 16px;
            border-bottom: 1px solid #e5e7eb;
            background: #f9fafb;
            border-radius: 16px 16px 0 0;
        }
        
        .modal-title {
            font-size: 1.25rem;
            font-weight: 600;
            color: #111827;
        }
        
        .modal-body {
            overflow-y: auto;
            max-height: calc(100vh - 200px);
            padding: 24px 32px;
            background: white;
        }
        
        .modal-lg .modal-body {
            max-height: calc(100vh - 180px);
        }
        
        .modal-footer {
            padding: 16px 32px 24px;
            border-top: 1px solid #e5e7eb;
            background: #f9fafb;
            border-radius: 0 0 16px 16px;
            gap: 12px;
        }
        
        /* Compact form styling for modals */
        .modal .form-label {
            font-weight: 600;
            margin-bottom: 8px;
            font-size: 0.875rem;
            color: #374151;
        }
        
        .modal .form-control,
        .modal .form-select {
            font-size: 0.875rem;
            padding: 12px 16px;
            border: 1px solid #d1d5db;
            border-radius: 8px;
            background: white;
            transition: all 0.2s ease;
        }
        
        .modal .form-control:focus,
        .modal .form-select:focus {
            border-color: #3b82f6;
            box-shadow: 0 0 0 3px rgba(59, 130, 246, 0.1);
            outline: none;
        }
        
        .modal .mb-3 {
            margin-bottom: 1.25rem;
        }
        
        .modal .text-muted {
            font-size: 0.75rem;
            color: #6b7280;
            margin-top: 4px;
        }
        
        /* Consistent button styling for modals */
        .modal .btn {
            padding: 12px 24px;
            font-size: 0.875rem;
            font-weight: 600;
            border-radius: 8px;
            border: none;
            transition: all 0.2s ease;
            min-width: 120px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
        }
        
        .modal .btn-secondary {
            background: #6b7280;
            color: white;
        }
        
        .modal .btn-secondary:hover {
            background: #4b5563;
            color: white;
        }
        
        .modal .btn-primary {
            background: #3b82f6;
            color: white;
        }
        
        .modal .btn-primary:hover {
            background: #2563eb;
            color: white;
        }
        
        /* Modal buttons now use unified system */
        
        /* Two-column layout for modal forms */
        .modal .row .col-md-6 .mb-3:last-child {
            margin-bottom: 1.25rem;
        }
        
        /* Responsive modal adjustments */
        @media (max-width: 768px) {
            .modal-dialog {
                margin: 10px;
                max-width: calc(100vw - 20px);
            }
            
            .modal-body {
                max-height: calc(100vh - 160px);
                padding: 20px;
            }
            
            .modal-header,
            .modal-footer {
                padding-left: 20px;
                padding-right: 20px;
            }
            
            .modal-lg .modal-body {
                max-height: calc(100vh - 160px);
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
                        <i class="bi bi-check-circle"></i>
                        <?php echo htmlspecialchars(urldecode($_GET['success'])); ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                    </div>
                <?php endif; ?>
                
                <?php if (isset($_GET['error'])): ?>
                    <div class="alert alert-danger alert-dismissible fade show" role="alert">
                        <i class="bi bi-exclamation-triangle"></i>
                        <?php echo htmlspecialchars(urldecode($_GET['error'])); ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                    </div>
                <?php endif; ?>

                <div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
                    <h1 class="h2"><i class="bi bi-box-seam"></i> Products</h1>
                    <div class="d-flex gap-2 align-items-center page-actions">
                        <!-- Tertiary: Utility actions -->
                        <button onclick="printProducts()" class="btn btn-ghost" title="Print Products Report">
                            <i class="bi bi-printer"></i>
                        </button>
                        <button onclick="exportProductsCSV()" class="btn btn-ghost" title="Export Products to CSV">
                            <i class="bi bi-file-earmark-spreadsheet"></i>
                        </button>
                        <!-- Secondary: Supporting action -->
                        <button class="btn btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#qrScannerModal">
                            <i class="bi bi-camera me-2"></i> Scan QR
                        </button>
                        <a class="btn btn-outline-primary" href="facebook_marketing.php">
                            <i class="bi bi-facebook me-2"></i> Facebook Marketing
                        </a>
                        <?php if (isAdmin()): ?>
                            <a class="btn btn-outline-secondary" href="categories.php" title="Categories overview">
                                <i class="bi bi-tags me-2"></i> Categories
                            </a>
                            <!-- Primary: product changes are made in the Database section -->
                            <a class="btn btn-primary" href="database.php">
                                <i class="bi bi-database me-2"></i> Manage in Database
                            </a>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="alert alert-light border d-flex align-items-start gap-2 py-2 small">
                    <i class="bi bi-info-circle"></i>
                    <span>This list is for viewing and searching products.
                    <?php if (isAdmin()): ?>To add, edit, re-price, re-stock or remove products, use <a href="database.php" class="alert-link">Database</a>.
                    <?php else: ?>To change a product, ask an administrator (changes are made in the Database section).<?php endif; ?></span>
                </div>

                <ul class="nav nav-pills product-status-tabs mb-3" role="tablist">
                    <?php foreach (['active' => ['Active', 'bi-check-circle'], 'archived' => ['Archived', 'bi-archive'], 'all' => ['All', 'bi-collection']] as $tab => [$tabLabel, $tabIcon]): ?>
                        <li class="nav-item">
                            <a class="nav-link <?php echo $status_filter === $tab ? 'active' : ''; ?>"
                               href="<?php echo htmlspecialchars($status_tab_url($tab), ENT_QUOTES, 'UTF-8'); ?>"
                               <?php echo $status_filter === $tab ? 'aria-current="page"' : ''; ?>>
                                <i class="bi <?php echo $tabIcon; ?> me-1"></i><?php echo $tabLabel; ?>
                                <span class="badge rounded-pill ms-1"><?php echo (int)$status_counts[$tab]; ?></span>
                            </a>
                        </li>
                    <?php endforeach; ?>
                </ul>

                <?php if ($status_filter === 'archived' && $status_counts['archived'] > 0): ?>
                    <div class="alert alert-info d-flex align-items-start gap-2">
                        <i class="bi bi-info-circle"></i>
                        <span class="flex-grow-1">
                            Archived products are hidden from sales, invoices and the catalogue, but their history is kept.
                            <?php if (isAdmin()): ?>
                                Restore them in <a href="database.php?status=archived" class="alert-link">Database &rarr; Archived</a>.
                            <?php else: ?>
                                Ask an administrator to restore a product you need.
                            <?php endif; ?>
                        </span>
                    </div>
                <?php endif; ?>

                <form method="GET" class="mb-3">
                    <input type="hidden" name="status_filter" value="<?php echo htmlspecialchars($status_filter, ENT_QUOTES, 'UTF-8'); ?>">
                    <div class="row g-3">
                        <div class="col-md-5">
                            <input type="text" name="search" class="form-control" placeholder="🔍 Search products..." value="<?php echo htmlspecialchars($search_term); ?>">
                        </div>
                        <div class="col-md-2">
                            <select name="category_filter" class="form-select">
                                <option value="">All Categories</option>
                                <?php foreach ($categories as $cat): ?>
                                    <option value="<?php echo $cat['id']; ?>" <?php echo ($category_filter == $cat['id']) ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($cat['name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <select name="stock_filter" class="form-select">
                                <option value="">All Stock Levels</option>
                                <option value="restock" <?php echo ($stock_filter == 'restock') ? 'selected' : ''; ?>>Needs restocking</option>
                                <option value="low" <?php echo ($stock_filter == 'low') ? 'selected' : ''; ?>>Low Stock</option>
                                <option value="out" <?php echo ($stock_filter == 'out') ? 'selected' : ''; ?>>Out of Stock</option>
                                <option value="good" <?php echo ($stock_filter == 'good') ? 'selected' : ''; ?>>Good Stock</option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <div class="d-flex gap-1">
                                <button class="btn btn-outline-secondary" type="submit">
                                    <i class="bi bi-funnel me-1"></i> Filter
                                </button>
                                <a href="products.php<?php echo $status_filter !== 'active' ? '?status_filter=' . $status_filter : ''; ?>" class="btn btn-outline-danger" title="Clear Filters">
                                    <i class="bi bi-x-lg"></i>
                                </a>
                            </div>
                        </div>
                    </div>
                    <?php if (!empty($search_term) || !empty($category_filter) || !empty($stock_filter)): ?>
                        <div class="mt-2">
                            <small class="text-muted">
                                <i class="bi bi-funnel-fill"></i> 
                                Filters active: 
                                <?php if (!empty($search_term)): ?>
                                    <span class="badge bg-primary">Search: "<?php echo htmlspecialchars($search_term); ?>"</span>
                                <?php endif; ?>
                                <?php if (!empty($category_filter)): ?>
                                    <?php 
                                    $selected_cat = array_filter($categories, function($cat) use ($category_filter) {
                                        return $cat['id'] == $category_filter;
                                    });
                                    $selected_cat = reset($selected_cat);
                                    ?>
                                    <span class="badge bg-info">Category: <?php echo htmlspecialchars($selected_cat ? $selected_cat['name'] : '(none)'); ?></span>
                                <?php endif; ?>
                                <?php if (!empty($stock_filter)): ?>
                                    <span class="badge bg-warning">Stock: <?php echo htmlspecialchars($stock_filter === 'restock' ? 'Needs restocking' : ucfirst($stock_filter)); ?></span>
                                <?php endif; ?>
                                <a href="products.php<?php echo $status_filter !== 'active' ? '?status_filter=' . $status_filter : ''; ?>" class="ms-2 text-decoration-none">Clear all</a>
                            </small>
                        </div>
                    <?php endif; ?>
                </form>

                <div class="card">
                    <div class="card-header">
                        <h5 class="mb-0">
                            <i class="bi bi-list-ul"></i> 
                            Showing <?php echo count($products); ?> products
                            <?php if (!empty($search_term) || !empty($category_filter) || !empty($stock_filter)): ?>
                                <small class="text-muted">(filtered)</small>
                            <?php endif; ?>
                        </h5>
                        <small class="text-muted">Last updated: <?php echo date('M d, Y H:i'); ?></small>
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-striped table-hover mb-0">
                                <thead class="table-dark">
                                    <tr>
                                        <th style="color: white;">Image</th>
                                        <th style="color: white;">Product Name</th>
                                        <th style="color: white;">Category</th>
                                        <th style="color: white;">Supplier</th>
                                        <th style="color: white;">Cost Price</th>
                                        <th style="color: white;">Selling Price</th>
                                        <th style="color: white;">Profit/Unit</th>
                                        <th style="color: white;">Profit %</th>
                                        <th style="color: white;">Stock</th>
                                        <th style="color: white;">Reorder Level</th>
                                        <th style="color: white;">Barcode</th>
                                        <th style="color: white;">Status</th>
                                        <th style="color: white;">Actions</th>
                                    </tr>
                                </thead>
                        <tbody>
                            <?php if (empty($products)): ?>
                                <tr>
                                    <td colspan="13" class="text-center py-4">
                                        <div class="text-muted">
                                            <i class="bi bi-inbox fs-1"></i>
                                            <p class="mt-2">No products found</p>
                                            <?php if (!empty($search_term) || !empty($category_filter) || !empty($stock_filter)): ?>
                                                <p><small>Try adjusting your filters or <a href="products.php">clear all filters</a></small></p>
                                            <?php elseif ($status_filter === 'archived'): ?>
                                                <p><small>There are no archived products.</small></p>
                                            <?php elseif ($status_filter === 'active' && $status_counts['archived'] > 0): ?>
                                                <p><small>No active products. <a href="<?php echo htmlspecialchars($status_tab_url('archived'), ENT_QUOTES, 'UTF-8'); ?>">View the <?php echo (int)$status_counts['archived']; ?> archived products</a> to restore some, or add a new one.</small></p>
                                            <?php else: ?>
                                                <p><small>Start by adding your first product</small></p>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($products as $product): ?>
                                    <tr>
                                        <td>
                                            <?php if ($product['image']): ?>
                                                <img src="uploads/<?php echo htmlspecialchars($product['image']); ?>" width="50" height="50" class="img-thumbnail">
                                            <?php else: ?>
                                                <div class="bg-secondary d-flex align-items-center justify-content-center" style="width:50px;height:50px;">
                                                    <i class="bi bi-image text-white"></i>
                                                </div>
                                            <?php endif; ?>
                                        </td>
                                        <td><?php echo htmlspecialchars($product['product_name']); ?></td>
                                        <td><?php echo htmlspecialchars($product['category_name'] ?? 'No Category'); ?></td>
                                        <td><?php echo htmlspecialchars($product['supplier_name'] ?? 'No Supplier'); ?></td>
                                        <td>$<?php echo number_format($product['cost_price'] ?? 0, 2); ?></td>
                                        <td>$<?php echo number_format($product['price'], 2); ?></td>
                                        <td>
                                            <?php 
                                            $cost_price = $product['cost_price'] ?? 0;
                                            $selling_price = $product['price'];
                                            $profit_per_unit = $selling_price - $cost_price;
                                            ?>
                                            <span class="profit-amount">
                                                $<?php echo number_format($profit_per_unit, 2); ?>
                                            </span>
                                        </td>
                                        <td>
                                            <?php 
                                            $profit_percentage = $cost_price > 0 ? (($profit_per_unit / $cost_price) * 100) : 0;
                                            $badge_class = $profit_percentage > 30 ? 'high' : ($profit_percentage > 15 ? 'medium' : 'low');
                                            ?>
                                            <span class="profit-badge <?php echo $badge_class; ?>">
                                                <?php echo number_format($profit_percentage, 1); ?>%
                                            </span>
                                        </td>
                                        <td>
                                            <span class="badge <?php echo $product['stock_quantity'] <= $product['reorder_level'] ? 'bg-danger' : 'bg-success'; ?>">
                                                <?php echo $product['stock_quantity']; ?>
                                            </span>
                                        </td>
                                        <td><?php echo $product['reorder_level']; ?></td>
                                        <td><?php echo htmlspecialchars($product['barcode']); ?></td>
                                        <td>
                                            <span class="badge <?php echo (int)$product['is_active'] === 1 ? 'bg-success' : 'bg-secondary'; ?>">
                                                <?php echo (int)$product['is_active'] === 1 ? 'Active' : 'Archived'; ?>
                                            </span>
                                        </td>
                                        <td>
                                            <div class="action-buttons">
                                                <a href="product_detail.php?id=<?php echo $product['id']; ?>" 
                                                   class="btn btn-icon" 
                                                   title="View Details"
                                                   aria-label="View details for <?php echo htmlspecialchars($product['product_name']); ?>">
                                                    <i class="bi bi-eye"></i>
                                                </a>
                                                <?php if (isAdmin()): ?>
                                                    <a href="database.php?edit=<?php echo (int)$product['id']; ?>" class="btn btn-icon" title="Manage in Database"
                                                       aria-label="Manage <?php echo htmlspecialchars($product['product_name']); ?> in Database">
                                                        <i class="bi bi-database"></i>
                                                    </a>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                        </div>
                    </div>
                </div>
        </main>
    </div>

    <!-- QR Scanner Modal -->
    <div class="modal fade" id="qrScannerModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bi bi-camera"></i> QR Code Scanner</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="row">
                        <div class="col-md-6">
                            <h6>Camera Scanner</h6>
                            <div id="qrReader" style="width: 100%; min-height: 220px; background: #0f172a; border-radius: 8px; overflow: hidden;"></div>
                            <div class="mt-2 d-flex flex-wrap gap-2">
                                <button id="startScan" class="btn btn-primary btn-sm">
                                    <i class="bi bi-camera"></i> Start Camera
                                </button>
                                <button id="stopScan" class="btn btn-secondary btn-sm" style="display: none;">
                                    <i class="bi bi-stop"></i> Stop Camera
                                </button>
                                <button id="switchCamera" class="btn btn-outline-secondary btn-sm" style="display: none;">
                                    <i class="bi bi-arrow-repeat"></i> Switch camera
                                </button>
                            </div>
                            <div id="qrCameraStatus" class="alert alert-info py-2 mt-2 mb-0" role="status" aria-live="polite">
                                Start the camera to scan a product barcode or QR code (PC webcam or phone camera).
                            </div>
                        </div>
                        <div class="col-md-6">
                            <h6>Scan From a Photo</h6>
                            <input type="file" id="qrFileInput" class="form-control mb-3" accept="image/*" capture="environment">
                            
                            <div class="mt-3">
                                <h6>Quick Product Search</h6>
                                <input type="text" id="productSearch" class="form-control" placeholder="Search by name or barcode...">
                                <div id="searchResults" class="mt-2" style="max-height: 200px; overflow-y: auto;"></div>
                            </div>
                        </div>
                    </div>
                    
                    <div id="qrScanResult" class="mt-3" style="display: none;">
                        <div class="alert alert-success">
                            <h6><i class="bi bi-check-circle"></i> Product Found!</h6>
                            <div id="qrResultContent"></div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                    <button type="button" class="btn btn-info" onclick="window.location.href='qr_codes.php'">
                        <i class="bi bi-qr-code"></i> Manage QR Codes
                    </button>
                </div>
            </div>
        </div>
    </div>

    <?php include 'includes/chatbot.php'; ?>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/qrcode@1.5.1/build/qrcode.min.js"></script>
    <script src="js/vendor/html5-qrcode.min.js"></script>
    <script src="js/pos-scanner.js?v=4"></script>
    <script src="js/chatbot.js?v=<?php echo time(); ?>&cb=<?php echo rand(); ?>"></script>
    <script src="js/export.js?v=<?php echo time(); ?>"></script>
    <script src="js/mobile.js?v=<?php echo time(); ?>"></script>
    <script src="js/qr_codes.js?v=<?php echo time(); ?>"></script>
    
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            // Add scroll reveal animations
            const observerOptions = {
                threshold: 0.1,
                rootMargin: '0px 0px -50px 0px'
            };
            
            const observer = new IntersectionObserver((entries) => {
                entries.forEach(entry => {
                    if (entry.isIntersecting) {
                        entry.target.classList.add('revealed');
                    }
                });
            }, observerOptions);
            
            // Observe all stagger items
            document.querySelectorAll('.stagger-item').forEach(item => {
                item.classList.add('scroll-reveal');
                observer.observe(item);
            });
            
            // Add loading states to buttons
            document.querySelectorAll('form').forEach(form => {
                form.addEventListener('submit', function(e) {
                    const submitBtn = form.querySelector('button[type="submit"]');
                    if (submitBtn && !submitBtn.disabled) {
                        submitBtn.disabled = true;
                        const originalText = submitBtn.innerHTML;
                        submitBtn.innerHTML = '<span class="loading-spinner"></span> Processing...';
                        
                        // Re-enable after 3 seconds as fallback
                        setTimeout(() => {
                            submitBtn.disabled = false;
                            submitBtn.innerHTML = originalText;
                        }, 3000);
                    }
                });
            });
            
            // Add hover effects to table rows with staggered animation
            document.querySelectorAll('tbody tr').forEach((row, index) => {
                row.style.animationDelay = `${index * 0.05}s`;
                row.classList.add('fade-in-row');
                
                // Enhanced row hover effects
                row.addEventListener('mouseenter', function() {
                    this.style.transform = 'translateX(5px)';
                    this.style.transition = 'all 0.3s cubic-bezier(0.4, 0, 0.2, 1)';
                    this.style.boxShadow = '0 4px 12px rgba(0, 0, 0, 0.1)';
                });
                
                row.addEventListener('mouseleave', function() {
                    this.style.transform = 'translateX(0)';
                    this.style.boxShadow = 'none';
                });
            });
            
            // Add success animation for form submissions
            const urlParams = new URLSearchParams(window.location.search);
            if (urlParams.get('success')) {
                // Add success checkmark animation
                setTimeout(() => {
                    const alert = document.querySelector('.alert-success');
                    if (alert) {
                        alert.classList.add('micro-bounce');
                        
                        // Add floating success icon
                        const successIcon = document.createElement('div');
                        successIcon.innerHTML = '✓';
                        successIcon.style.cssText = `
                            position: fixed;
                            top: 20px;
                            right: 20px;
                            background: #28a745;
                            color: white;
                            width: 50px;
                            height: 50px;
                            border-radius: 50%;
                            display: flex;
                            align-items: center;
                            justify-content: center;
                            font-size: 24px;
                            font-weight: bold;
                            z-index: 9999;
                            animation: successFloat 2s ease-out forwards;
                        `;
                        document.body.appendChild(successIcon);
                        
                        setTimeout(() => {
                            successIcon.remove();
                        }, 2000);
                    }
                }, 100);
            }
            
            // Enhanced button click effects with ripple
            document.querySelectorAll('.btn').forEach(btn => {
                btn.addEventListener('click', function(e) {
                    // Create ripple effect
                    const ripple = document.createElement('span');
                    const rect = this.getBoundingClientRect();
                    const size = Math.max(rect.width, rect.height);
                    const x = e.clientX - rect.left - size / 2;
                    const y = e.clientY - rect.top - size / 2;
                    
                    ripple.style.width = ripple.style.height = size + 'px';
                    ripple.style.left = x + 'px';
                    ripple.style.top = y + 'px';
                    ripple.classList.add('ripple');
                    
                    this.appendChild(ripple);
                    
                    setTimeout(() => {
                        ripple.remove();
                    }, 600);
                    
                    // Add button press animation
                    this.style.transform = 'scale(0.95)';
                    setTimeout(() => {
                        this.style.transform = '';
                    }, 150);
                });
            });
            
            // Animate checkboxes
            document.querySelectorAll('input[type="checkbox"]').forEach(checkbox => {
                checkbox.addEventListener('change', function() {
                    if (this.checked) {
                        this.style.animation = 'checkboxPulse 0.3s ease';
                        setTimeout(() => {
                            this.style.animation = '';
                        }, 300);
                    }
                });
            });
            
            // Animate image thumbnails
            document.querySelectorAll('.img-thumbnail').forEach(img => {
                img.addEventListener('mouseenter', function() {
                    this.style.transform = 'scale(1.1) rotate(2deg)';
                    this.style.transition = 'all 0.3s cubic-bezier(0.4, 0, 0.2, 1)';
                });
                
                img.addEventListener('mouseleave', function() {
                    this.style.transform = 'scale(1) rotate(0deg)';
                });
            });
            
            // Animate badges on hover
            document.querySelectorAll('.badge').forEach(badge => {
                badge.addEventListener('mouseenter', function() {
                    this.style.transform = 'scale(1.1)';
                    this.style.transition = 'all 0.2s ease';
                });
                
                badge.addEventListener('mouseleave', function() {
                    this.style.transform = 'scale(1)';
                });
            });
            
            // Add floating animation to action buttons
            document.querySelectorAll('.action-buttons .btn').forEach((btn, index) => {
                btn.addEventListener('mouseenter', function() {
                    this.style.transform = 'translateY(-3px)';
                    this.style.transition = 'all 0.3s cubic-bezier(0.4, 0, 0.2, 1)';
                    this.style.zIndex = '10';
                });
                
                btn.addEventListener('mouseleave', function() {
                    this.style.transform = 'translateY(0)';
                    this.style.zIndex = '1';
                });
            });
            
            // Add pulse animation to primary buttons
            document.querySelectorAll('.btn-primary').forEach(btn => {
                if (btn.classList.contains('glow')) {
                    setInterval(() => {
                        btn.style.boxShadow = '0 0 20px rgba(0, 123, 255, 0.5)';
                        setTimeout(() => {
                            btn.style.boxShadow = '';
                        }, 1000);
                    }, 3000);
                }
            });
        });
        
        // Add CSS animations
        const animationStyle = document.createElement('style');
        animationStyle.textContent = `
            @keyframes successFloat {
                0% {
                    transform: translateY(100px) scale(0);
                    opacity: 0;
                }
                50% {
                    transform: translateY(0) scale(1.2);
                    opacity: 1;
                }
                100% {
                    transform: translateY(-20px) scale(1);
                    opacity: 0;
                }
            }
            
            @keyframes fadeInRow {
                from {
                    opacity: 0;
                    transform: translateX(-20px);
                }
                to {
                    opacity: 1;
                    transform: translateX(0);
                }
            }
            
            .fade-in-row {
                animation: fadeInRow 0.5s ease-out both;
            }
            
            @keyframes checkboxPulse {
                0% { transform: scale(1); }
                50% { transform: scale(1.2); }
                100% { transform: scale(1); }
            }
            
            .ripple {
                position: absolute;
                border-radius: 50%;
                background: rgba(255, 255, 255, 0.6);
                transform: scale(0);
                animation: ripple 0.6s linear;
                pointer-events: none;
            }
            
            @keyframes ripple {
                to {
                    transform: scale(4);
                    opacity: 0;
                }
            }
        `;
        document.head.appendChild(animationStyle);
    </script>
</body>
</html>
