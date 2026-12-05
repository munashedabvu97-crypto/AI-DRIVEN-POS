<?php
/**
 * Database — the central product management section (administrators only).
 * All product records are added, edited, re-priced, re-stocked, archived, deleted and restored here.
 * Data comes directly from the existing inventory database (products, categories, suppliers).
 */
require_once 'config/database.php';
require_once 'config/session.php';
require_once 'config/rate_limiter.php';
require_once 'config/file_handler.php';
require_once 'config/inventory.php';
require_once 'includes/product_management.php';

requireLogin();
requireRole(['admin']);

$database = new Database();
$db = $database->getConnection();


if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    handleProductManagementPost($db, new FileHandler(), new RateLimiter($db)); // always redirects
}

// ── Filters ──
$q = trim(is_string($_GET['q'] ?? null) ? $_GET['q'] : '');
$q = function_exists('mb_substr') ? mb_substr($q, 0, 100) : substr($q, 0, 100);
$categoryFilter = is_string($_GET['category'] ?? null) && preg_match('/^(\d+|none)$/', $_GET['category']) ? $_GET['category'] : '';
$status = in_array($_GET['status'] ?? '', ['active', 'archived'], true) ? $_GET['status'] : 'all'; // default: every product
$perPage = 25;
$page = max(1, (int)($_GET['page'] ?? 1));

$where = [];
$params = [];
if ($status === 'active') {
    $where[] = 'p.is_active = 1';
} elseif ($status === 'archived') {
    $where[] = 'p.is_active = 0';
}
if ($q !== '') {
    $where[] = '(p.product_name LIKE ? OR p.barcode LIKE ? OR p.description LIKE ? OR c.name LIKE ?)';
    array_push($params, "%$q%", "%$q%", "%$q%", "%$q%");
}
if ($categoryFilter === 'none') {
    $where[] = 'p.category_id IS NULL';
} elseif ($categoryFilter !== '') {
    $where[] = 'p.category_id = ?';
    $params[] = (int)$categoryFilter;
}
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$countStmt = $db->prepare("SELECT COUNT(*) FROM products p LEFT JOIN categories c ON c.id = p.category_id $whereSql");
$countStmt->execute($params);
$totalRows = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($totalRows / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$listStmt = $db->prepare(
    "SELECT p.id, p.product_name, p.description, p.category_id, p.supplier_id, p.price, p.cost_price, p.stock_quantity,
            p.reorder_level, p.barcode, p.image, p.is_active, p.date_added, c.name AS category_name, s.name AS supplier_name
     FROM products p
     LEFT JOIN categories c ON c.id = p.category_id
     LEFT JOIN suppliers s ON s.id = p.supplier_id
     $whereSql
     ORDER BY p.is_active DESC, p.product_name
     LIMIT $perPage OFFSET $offset"
);
$listStmt->execute($params);
$products = $listStmt->fetchAll(PDO::FETCH_ASSOC);
// Products linked to invoices, sales, stock movements etc. may only be archived, never deleted.
$withHistory = productsWithHistory($db, array_column($products, 'id'));

// Summary figures
$summary = $db->query(
    "SELECT COUNT(*) AS total,
            SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END) AS active,
            SUM(CASE WHEN is_active = 0 THEN 1 ELSE 0 END) AS archived,
            SUM(CASE WHEN is_active = 1 AND stock_quantity <= " . STOCK_LOW_THRESHOLD . " THEN 1 ELSE 0 END) AS low_stock,
            COALESCE(SUM(CASE WHEN is_active = 1 THEN stock_quantity * cost_price END), 0) AS stock_value
     FROM products"
)->fetch(PDO::FETCH_ASSOC);

// Category filter: only categories that products actually use (DISTINCT, no empty ones)
$usedCategories = $db->query(
    "SELECT DISTINCT c.id, c.name FROM categories c INNER JOIN products p ON p.category_id = c.id ORDER BY c.name"
)->fetchAll(PDO::FETCH_ASSOC);
$uncategorisedCount = (int)$db->query('SELECT COUNT(*) FROM products WHERE category_id IS NULL')->fetchColumn();
// Product form: every existing category name once (case-insensitive), so it can be reused
$formCategories = $db->query(
    "SELECT MIN(id) AS id, MIN(name) AS name FROM categories GROUP BY LOWER(TRIM(name)) ORDER BY MIN(name)"
)->fetchAll(PDO::FETCH_ASSOC);
$suppliers = $db->query('SELECT id, name FROM suppliers ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);

// database.php?edit=ID opens that product's edit form (used by Product Details and the Products list)
$editProduct = null;
if (ctype_digit((string)($_GET['edit'] ?? ''))) {
    $st = $db->prepare('SELECT id, product_name, description, category_id, supplier_id, price, cost_price, reorder_level, barcode, image, stock_quantity, is_active FROM products WHERE id = ?');
    $st->execute([(int)$_GET['edit']]);
    if ($row = $st->fetch(PDO::FETCH_ASSOC)) {
        $editProduct = ['id' => (int)$row['id'], 'product_name' => $row['product_name'], 'description' => (string)$row['description'],
            'category_id' => $row['category_id'] === null ? '' : (string)$row['category_id'], 'supplier_id' => $row['supplier_id'] === null ? '' : (string)$row['supplier_id'],
            'price' => number_format((float)$row['price'], 2, '.', ''), 'cost_price' => number_format((float)$row['cost_price'], 2, '.', ''),
            'reorder_level' => (int)$row['reorder_level'], 'barcode' => (string)$row['barcode'], 'image' => (string)$row['image'], 'stock_quantity' => (int)$row['stock_quantity'], 'is_active' => (int)$row['is_active'] === 1];
    }
}

$csrf = generateCSRFToken();
$returnQuery = http_build_query(array_filter(['q' => $q, 'category' => $categoryFilter, 'status' => $status === 'all' ? '' : $status, 'page' => $page > 1 ? $page : ''], fn($v) => $v !== '' && $v !== null));
$pageUrl = function (array $changes) use ($q, $categoryFilter, $status, $page): string {
    $state = array_merge(['q' => $q, 'category' => $categoryFilter, 'status' => $status === 'all' ? '' : $status, 'page' => $page], $changes);
    if ((int)($state['page'] ?? 1) <= 1) {
        unset($state['page']);
    }
    return 'database.php?' . http_build_query(array_filter($state, fn($v) => $v !== '' && $v !== null));
};
$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Database - Product Management</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    <link rel="stylesheet" href="css/style.css">
    <style>
        /* Nine columns sized to fit the card: no sideways scrolling */
        #dbProductsTable { table-layout: fixed; width: 100%; }
        #dbProductsTable > :not(caption) > * > * { padding: .6rem .45rem; font-size: .9rem; vertical-align: middle; }
        #dbProductsTable .db-c-check { width: 4%; }
        #dbProductsTable th:nth-child(2) { width: 27%; }
        #dbProductsTable th:nth-child(3), #dbProductsTable th:nth-child(4) { width: 12%; }
        #dbProductsTable th:nth-child(5), #dbProductsTable th:nth-child(6) { width: 9%; }
        #dbProductsTable th:nth-child(7) { width: 8%; }
        #dbProductsTable th:nth-child(8) { width: 9%; }
        #dbProductsTable .db-c-act { width: 7%; }
        .db-product { display: flex; align-items: center; gap: .5rem; min-width: 0; }
        .db-product-text { min-width: 0; }
        .db-product-text a { overflow-wrap: anywhere; }
        /* Vertical three-dot button; its actions slide out to the left */
        .db-c-act { position: relative; text-align: right; }
        .db-row { position: relative; display: inline-flex; align-items: center; justify-content: flex-end; }
        .db-kebab { width: 32px; height: 32px; display: inline-grid; place-items: center; border: 1px solid var(--bs-border-color); background: var(--bs-body-bg); color: var(--bs-body-color); border-radius: .375rem; }
        .db-kebab:hover { background: rgba(127,127,127,.15); }
        .db-strip { position: absolute; top: 50%; right: 40px; display: flex; gap: 4px; padding: 4px; background: var(--bs-body-bg); border: 1px solid var(--bs-border-color); border-radius: .5rem; box-shadow: 0 6px 18px rgba(0,0,0,.18); white-space: nowrap; transform: translate(18px, -50%); opacity: 0; pointer-events: none; transition: transform .22s ease, opacity .18s ease; z-index: 5; }
        .db-row.db-open { z-index: 10; }
        .db-row.db-open .db-strip { transform: translate(0, -50%); opacity: 1; pointer-events: auto; }
        .db-icon { width: 30px; height: 30px; display: inline-grid; place-items: center; border: 0; background: transparent; border-radius: .375rem; color: var(--bs-body-color); text-decoration: none; }
        .db-icon:hover { background: rgba(127,127,127,.15); }
        @media (prefers-reduced-motion: reduce) { .db-strip { transition: none; } }
    </style>
</head>
<body>
    <?php include 'includes/navbar.php'; ?>

    <div class="container-fluid">
        <div class="sidebar-overlay"></div>
            <?php include 'includes/sidebar.php'; ?>

            <main>
                <div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
                    <div>
                        <h1 class="h2 mb-0"><i class="bi bi-database"></i> Database</h1>
                        <div class="text-muted small">Central product management: add, edit, price, stock, categories and removal.</div>
                    </div>
                    <div class="d-flex flex-wrap gap-2 page-actions align-items-center">
                        <span class="badge text-bg-light border fs-6 fw-normal px-3 py-2" id="dbBulkCount" aria-live="polite">0 selected</span>
                        <div class="dropdown">
                            <button type="button" class="btn btn-primary dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false" id="dbActionsBtn">
                                <i class="bi bi-three-dots"></i> Actions
                            </button>
                            <ul class="dropdown-menu dropdown-menu-end shadow">
                                <li><button class="dropdown-item" type="button" onclick="dbScanToAdd()"><i class="bi bi-upc-scan me-2"></i>Add product (scan barcode)</button></li>
                                <li><hr class="dropdown-divider"></li>
                                <li><button class="dropdown-item" type="button" onclick="dbSelectArchivedOnPage()"><i class="bi bi-check2-square me-2"></i>Select all archived on this page</button></li>
                                <li><button class="dropdown-item" type="button" onclick="dbClearSelection()"><i class="bi bi-square me-2"></i>Clear selection</button></li>
                                <li><hr class="dropdown-divider"></li>
                                <li><button class="dropdown-item" type="button" id="dbMenuRestore" onclick="dbBulkRestore()"><i class="bi bi-arrow-counterclockwise me-2"></i>Restore selected</button></li>
                                <li><button class="dropdown-item text-danger" type="button" id="dbMenuPurge" onclick="dbOpenPurgeBulk()"><i class="bi bi-trash-fill me-2"></i>Delete selected permanently</button></li>
                                <li><hr class="dropdown-divider"></li>
                                <li><button class="dropdown-item text-danger fw-semibold" type="button" id="dbMenuPurgeAll" onclick="dbOpenPurgeAll()"><i class="bi bi-exclamation-octagon me-2"></i>Delete ALL archived permanently</button></li>
                            </ul>
                        </div>
                    </div>
                </div>

                <?php if (isset($_GET['success'])): ?>
                    <div class="alert alert-success alert-dismissible fade show" role="alert">
                        <i class="bi bi-check-circle"></i> <?php echo $h($_GET['success']); ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                    </div>
                <?php endif; ?>
                <?php if (isset($_GET['error'])): ?>
                    <div class="alert alert-danger alert-dismissible fade show" role="alert">
                        <i class="bi bi-exclamation-triangle"></i> <?php echo $h($_GET['error']); ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                    </div>
                <?php endif; ?>

                <!-- Summary -->
                <div class="row g-3 mb-3 db-summary">
                    <?php foreach ([
                        ['Products', (int)$summary['total'], 'bi-box-seam', ''],
                        ['Active', (int)$summary['active'], 'bi-check-circle', 'text-success'],
                        ['Archived', (int)$summary['archived'], 'bi-archive', 'text-secondary'],
                        ['Low stock', (int)$summary['low_stock'], 'bi-exclamation-triangle', 'text-warning'],
                        ['Stock value (cost)', '$' . number_format((float)$summary['stock_value'], 2), 'bi-cash-stack', 'text-primary'],
                    ] as [$label, $value, $icon, $cls]): ?>
                        <div class="col-6 col-md-4 col-xl">
                            <div class="card h-100"><div class="card-body py-3">
                                <div class="text-muted small"><i class="bi <?php echo $icon; ?> <?php echo $cls; ?>"></i> <?php echo $label; ?></div>
                                <div class="fs-4 fw-semibold"><?php echo $h($value); ?></div>
                            </div></div>
                        </div>
                    <?php endforeach; ?>
                </div>

                <!-- Search & filters -->
                <form method="GET" class="card mb-3" role="search">
                    <div class="card-body">
                        <div class="row g-2 align-items-end">
                            <div class="col-md-5">
                                <label class="form-label small mb-1" for="dbSearch">Search</label>
                                <input type="search" class="form-control" id="dbSearch" name="q" value="<?php echo $h($q); ?>" placeholder="Name, barcode, description or category">
                            </div>
                            <div class="col-6 col-md-3">
                                <label class="form-label small mb-1" for="dbCategory">Category</label>
                                <select class="form-select" id="dbCategory" name="category">
                                    <option value="">All categories</option>
                                    <?php foreach ($usedCategories as $cat): ?>
                                        <option value="<?php echo (int)$cat['id']; ?>" <?php echo $categoryFilter === (string)$cat['id'] ? 'selected' : ''; ?>><?php echo $h($cat['name']); ?></option>
                                    <?php endforeach; ?>
                                    <?php if ($uncategorisedCount > 0): ?>
                                        <option value="none" <?php echo $categoryFilter === 'none' ? 'selected' : ''; ?>>No category (<?php echo $uncategorisedCount; ?>)</option>
                                    <?php endif; ?>
                                </select>
                            </div>
                            <div class="col-6 col-md-2">
                                <label class="form-label small mb-1" for="dbStatus">Status</label>
                                <select class="form-select" id="dbStatus" name="status">
                                    <option value="all" <?php echo $status === 'all' ? 'selected' : ''; ?>>All products</option>
                                    <option value="active" <?php echo $status === 'active' ? 'selected' : ''; ?>>Active only</option>
                                    <option value="archived" <?php echo $status === 'archived' ? 'selected' : ''; ?>>Archived only</option>
                                </select>
                            </div>
                            <div class="col-md-2 d-flex gap-2">
                                <button class="btn btn-primary flex-grow-1" type="submit"><i class="bi bi-search"></i> Search</button>
                                <a class="btn btn-outline-secondary" href="database.php" title="Clear filters" aria-label="Clear filters"><i class="bi bi-x-lg"></i></a>
                            </div>
                        </div>
                    </div>
                </form>

                <!-- Products table -->
                <div class="card">
                    <div class="card-header d-flex justify-content-between flex-wrap gap-2 align-items-center">
                        <h5 class="mb-0"><i class="bi bi-table"></i> <?php echo $totalRows; ?> product<?php echo $totalRows === 1 ? '' : 's'; ?></h5>
                        <small class="text-muted">Page <?php echo $page; ?> of <?php echo $totalPages; ?></small>
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0" id="dbProductsTable">
                                <thead>
                                    <tr>
                                        <th class="db-c-check"><input type="checkbox" id="dbSelectAll" aria-label="Select all archived products on this page" onchange="dbToggleAll(this)"></th>
                                        <th>Product</th>
                                        <th>Category</th>
                                        <th>Supplier</th>
                                        <th class="text-end">Cost</th>
                                        <th class="text-end">Price</th>
                                        <th class="text-end">Stock</th>
                                        <th>Status</th>
                                        <th class="db-c-act"><span class="visually-hidden">Actions</span></th>
                                    </tr>
                                </thead>
                                <tbody>
                                <?php if (!$products): ?>
                                    <tr><td colspan="9" class="text-center text-muted py-5">
                                        <i class="bi bi-inbox fs-1 d-block"></i>
                                        <?php echo ($q !== '' || $categoryFilter !== '') ? 'No products match your search.' : ($status === 'archived' ? 'There are no archived products.' : 'No products yet. Press "Add Product" to create one.'); ?>
                                    </td></tr>
                                <?php endif; ?>
                                <?php foreach ($products as $p):
                                    $active = (int)$p['is_active'] === 1;
                                    $low = $active && stockStatus($p['stock_quantity']) !== 'in';
                                    $locked = !empty($withHistory[(int)$p['id']]);
                                    $nm = $h($p['product_name']);
                                    $json = json_encode([
                                        'id' => (int)$p['id'], 'product_name' => $p['product_name'], 'description' => (string)$p['description'],
                                        'category_id' => $p['category_id'] === null ? '' : (string)$p['category_id'],
                                        'supplier_id' => $p['supplier_id'] === null ? '' : (string)$p['supplier_id'],
                                        'price' => number_format((float)$p['price'], 2, '.', ''), 'cost_price' => number_format((float)$p['cost_price'], 2, '.', ''),
                                        'reorder_level' => (int)$p['reorder_level'], 'barcode' => (string)$p['barcode'], 'image' => (string)$p['image'],
                                        'stock_quantity' => (int)$p['stock_quantity'], 'is_active' => (int)$p['is_active'] === 1,
                                    ], JSON_UNESCAPED_UNICODE);
                                ?>
                                    <tr data-product="<?php echo $h($json); ?>">
                                        <td class="db-c-check"><?php if (!$active): ?><input type="checkbox" class="db-archived-check" value="<?php echo (int)$p['id']; ?>" aria-label="Select <?php echo $nm; ?>" onchange="dbUpdateBulk()"><?php endif; ?></td>
                                        <td>
                                            <div class="db-product">
                                                <?php if ($p['image']): ?>
                                                    <img src="uploads/<?php echo $h($p['image']); ?>" alt="" width="36" height="36" class="rounded flex-shrink-0" style="object-fit:cover" loading="lazy">
                                                <?php else: ?>
                                                    <span class="d-inline-flex align-items-center justify-content-center rounded bg-light text-muted flex-shrink-0" style="width:36px;height:36px"><i class="bi bi-image"></i></span>
                                                <?php endif; ?>
                                                <div class="db-product-text">
                                                    <a href="product_detail.php?id=<?php echo (int)$p['id']; ?>" class="fw-semibold text-decoration-none"><?php echo $nm; ?></a>
                                                    <div class="small text-muted">ID <?php echo (int)$p['id']; ?> · <i class="bi bi-upc"></i> <?php echo $h($p['barcode'] ?: 'no barcode'); ?></div>
                                                </div>
                                            </div>
                                        </td>
                                        <td><?php echo $p['category_name'] !== null ? $h($p['category_name']) : '<span class="text-muted">None</span>'; ?></td>
                                        <td><?php echo $p['supplier_name'] !== null ? $h($p['supplier_name']) : '<span class="text-muted">None</span>'; ?></td>
                                        <td class="text-end">$<?php echo number_format((float)$p['cost_price'], 2); ?></td>
                                        <td class="text-end fw-semibold">$<?php echo number_format((float)$p['price'], 2); ?></td>
                                        <td class="text-end"><?php echo $active ? stockBadge($p['stock_quantity']) : '<span class="badge db-badge-archived">' . (int)$p['stock_quantity'] . '</span>'; ?></td>
                                        <td><span class="badge <?php echo $active ? 'bg-success' : 'db-badge-archived'; ?>"><?php echo $active ? 'Active' : 'Archived'; ?></span></td>
                                        <td class="db-c-act">
                                            <div class="db-row" data-db-row>
                                                <div class="db-strip" role="group" aria-label="Actions for <?php echo $nm; ?>">
                                                    <a class="db-icon" href="product_detail.php?id=<?php echo (int)$p['id']; ?>" title="View details" aria-label="View <?php echo $nm; ?>"><i class="bi bi-eye"></i></a>
                                                    <button type="button" class="db-icon" onclick="dbOpenProductForm(this)" title="Edit" aria-label="Edit <?php echo $nm; ?>"><i class="bi bi-pencil"></i></button>
                                                    <?php if ($active): ?>
                                                        <button type="button" class="db-icon" onclick="dbOpenStock(this)" title="Change stock" aria-label="Change stock for <?php echo $nm; ?>"><i class="bi bi-plus-slash-minus"></i></button>
                                                        <button type="button" class="db-icon" onclick="dbOpenConfirm(this, 'archive')" title="Archive" aria-label="Archive <?php echo $nm; ?>"><i class="bi bi-archive"></i></button>
                                                        <?php if (!$locked): ?>
                                                            <button type="button" class="db-icon text-danger" onclick="dbOpenConfirm(this, 'delete')" title="Delete permanently" aria-label="Delete <?php echo $nm; ?> permanently"><i class="bi bi-trash"></i></button>
                                                        <?php endif; ?>
                                                    <?php else: ?>
                                                        <button type="button" class="db-icon text-success" onclick="dbRestoreOne(<?php echo (int)$p['id']; ?>)" title="Restore" aria-label="Restore <?php echo $nm; ?>"><i class="bi bi-arrow-counterclockwise"></i></button>
                                                        <button type="button" class="db-icon text-danger" onclick="dbOpenPurge(this)" title="Delete permanently" aria-label="Delete <?php echo $nm; ?> permanently"><i class="bi bi-trash-fill"></i></button>
                                                    <?php endif; ?>
                                                </div>
                                                <button type="button" class="db-kebab" aria-expanded="false" aria-label="More actions for <?php echo $nm; ?>"><i class="bi bi-three-dots-vertical"></i></button>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                    <?php if ($totalPages > 1): ?>
                        <div class="card-footer">
                            <nav aria-label="Product pages">
                                <ul class="pagination pagination-sm mb-0 flex-wrap">
                                    <li class="page-item <?php echo $page <= 1 ? 'disabled' : ''; ?>"><a class="page-link" href="<?php echo $h($pageUrl(['page' => $page - 1])); ?>">Previous</a></li>
                                    <?php for ($i = max(1, $page - 2); $i <= min($totalPages, $page + 2); $i++): ?>
                                        <li class="page-item <?php echo $i === $page ? 'active' : ''; ?>"><a class="page-link" href="<?php echo $h($pageUrl(['page' => $i])); ?>"><?php echo $i; ?></a></li>
                                    <?php endfor; ?>
                                    <li class="page-item <?php echo $page >= $totalPages ? 'disabled' : ''; ?>"><a class="page-link" href="<?php echo $h($pageUrl(['page' => $page + 1])); ?>">Next</a></li>
                                </ul>
                            </nav>
                        </div>
                    <?php endif; ?>
                </div>
            </main>

    </div>

    <!-- Add / Edit product -->
    <div class="modal fade" id="dbProductModal" tabindex="-1" aria-labelledby="dbProductTitle" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-scrollable">
            <div class="modal-content">
                <form method="POST" enctype="multipart/form-data" id="dbProductForm">
                    <input type="hidden" name="csrf_token" value="<?php echo $h($csrf); ?>">
                    <input type="hidden" name="action" id="dbAction" value="add">
                    <input type="hidden" name="product_id" id="dbProductId" value="">
                    <input type="hidden" name="return_query" value="<?php echo $h($returnQuery); ?>">
                    <input type="hidden" name="request_token" value="<?php echo bin2hex(random_bytes(32)); ?>">
                    <div class="modal-header">
                        <h5 class="modal-title" id="dbProductTitle"><i class="bi bi-box-seam"></i> Add Product</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div class="row g-3">
                            <div class="col-12">
                                <label class="form-label" for="dbName">Product name</label>
                                <input type="text" class="form-control" id="dbName" name="product_name" maxlength="200" required>
                            </div>
                            <div class="col-12">
                                <label class="form-label" for="dbDescription">Description <span class="text-muted small">(optional)</span></label>
                                <textarea class="form-control" id="dbDescription" name="description" rows="2" maxlength="2000" placeholder="Size, colour, material, what is included…"></textarea>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" for="dbPrice">Selling price ($)</label>
                                <input type="number" class="form-control" id="dbPrice" name="price" min="0" max="99999999.99" step="0.01" required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" for="dbCost">Cost price ($)</label>
                                <input type="number" class="form-control" id="dbCost" name="cost_price" min="0" max="99999999.99" step="0.01" required>
                            </div>
                            <div class="col-12"><div class="small" id="dbProfit" aria-live="polite"></div></div>
                            <div class="col-md-6">
                                <label class="form-label" for="dbCategorySelect">Category</label>
                                <select class="form-select" id="dbCategorySelect" name="category_id">
                                    <option value="">No category</option>
                                    <?php foreach ($formCategories as $cat): ?>
                                        <option value="<?php echo (int)$cat['id']; ?>"><?php echo $h($cat['name']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" for="dbNewCategory">…or new category</label>
                                <input type="text" class="form-control" id="dbNewCategory" name="new_category_name" maxlength="100" placeholder="Type a new category name">
                                <div class="form-text">Used instead of the list when filled in. Existing names are reused.</div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" for="dbSupplier">Supplier</label>
                                <select class="form-select" id="dbSupplier" name="supplier_id">
                                    <option value="">No supplier</option>
                                    <?php foreach ($suppliers as $sup): ?>
                                        <option value="<?php echo (int)$sup['id']; ?>"><?php echo $h($sup['name']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" for="dbBarcode">Barcode</label>
                                <div class="input-group">
                                    <input type="text" class="form-control" id="dbBarcode" name="barcode" maxlength="100" autocomplete="off" placeholder="Scan, type, or Generate">
                                    <button type="button" class="btn btn-outline-primary" onclick="dbScanIntoForm()" title="Scan with the phone camera"><i class="bi bi-upc-scan"></i> Scan</button>
                                    <button type="button" class="btn btn-outline-secondary" onclick="posGenerateBarcode('dbBarcode', this)" title="Create a new barcode for a product without one"><i class="bi bi-upc"></i> Generate</button>
                                </div>
                                <div class="form-text" id="dbBarcodeHelp">Leave empty to create one automatically.</div>
                            </div>
                            <div class="col-md-6" id="dbOpeningWrap">
                                <label class="form-label" for="dbOpening">Opening stock (units)</label>
                                <input type="number" class="form-control" id="dbOpening" name="stock_quantity" min="0" step="1" value="0">
                                <div class="form-text">Recorded in Stock History as "Opening stock".</div>
                            </div>
                            <div class="col-md-6" id="dbCurrentStockWrap" hidden>
                                <label class="form-label" for="dbStockTarget">Stock quantity (units)</label>
                                <input type="number" class="form-control" id="dbStockTarget" name="stock_quantity_target" min="0" step="1">
                                <div class="form-text" id="dbStockTargetHelp">Change it only after a stock count; the change is recorded in Stock History. For deliveries use <a href="#" onclick="dbSwitchToStock(); return false;">Add / remove stock</a>.</div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" for="dbReorder">Reorder level (units)</label>
                                <input type="number" class="form-control" id="dbReorder" name="reorder_level" min="0" step="1" value="10" required>
                                <div class="form-text">Low-stock alert at or below this number.</div>
                            </div>
                            <div class="col-12">
                                <label class="form-label" for="dbImage">Photo</label>
                                <div class="d-flex align-items-center gap-3 flex-wrap">
                                    <img id="dbPreview" alt="" class="rounded border" style="width:80px;height:80px;object-fit:cover" hidden>
                                    <div class="flex-grow-1">
                                        <input type="file" class="form-control" id="dbImage" name="image" accept=".jpg,.jpeg,.png,.gif,.webp,image/jpeg,image/png,image/gif,image/webp">
                                        <div class="form-text">JPG, PNG, GIF or WEBP, up to 5 MB. Leave empty to keep the current photo.</div>
                                        <div class="form-check mt-1" id="dbRemoveWrap" hidden>
                                            <input class="form-check-input" type="checkbox" name="remove_image" value="1" id="dbRemoveImage">
                                            <label class="form-check-label" for="dbRemoveImage">Remove the current photo</label>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary" id="dbSave"><i class="bi bi-check-lg"></i> Save</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Change stock quantity -->
    <div class="modal fade" id="dbStockModal" tabindex="-1" aria-labelledby="dbStockTitle" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <form method="POST" id="dbStockForm">
                    <input type="hidden" name="csrf_token" value="<?php echo $h($csrf); ?>">
                    <input type="hidden" name="action" value="adjust_stock">
                    <input type="hidden" name="product_id" id="dbStockProductId">
                    <input type="hidden" name="request_token" value="<?php echo bin2hex(random_bytes(32)); ?>">
                    <input type="hidden" name="return_query" value="<?php echo $h($returnQuery); ?>">
                    <div class="modal-header">
                        <h5 class="modal-title" id="dbStockTitle"><i class="bi bi-plus-slash-minus"></i> Change stock</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <p class="mb-2"><strong id="dbStockName"></strong><br><span class="text-muted">Current stock: <span id="dbStockCurrent"></span> units</span></p>
                        <div class="mb-3">
                            <label class="form-label" for="dbStockType">What do you want to do?</label>
                            <select class="form-select" id="dbStockType" name="adjust_type" required>
                                <option value="add">Add units (delivery / stock in)</option>
                                <option value="remove">Remove units (damaged / lost)</option>
                                <option value="set">Set the exact quantity (stock count)</option>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="dbStockQty">Quantity</label>
                            <input type="number" class="form-control" id="dbStockQty" name="quantity" min="0" step="1" required>
                        </div>
                        <div class="mb-0">
                            <label class="form-label" for="dbStockNotes">Reason <span class="text-muted small">(optional)</span></label>
                            <input type="text" class="form-control" id="dbStockNotes" name="notes" maxlength="500" placeholder="e.g. Delivery from supplier, stock count">
                        </div>
                        <div class="form-text mt-2">Every change is saved in Stock History. Sales reduce stock automatically.</div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-success"><i class="bi bi-check-lg"></i> Save stock</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Confirm archive / permanent delete -->
    <div class="modal fade" id="dbConfirmModal" tabindex="-1" aria-labelledby="dbConfirmTitle" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <form method="POST" id="dbConfirmForm">
                    <input type="hidden" name="csrf_token" value="<?php echo $h($csrf); ?>">
                    <input type="hidden" name="action" id="dbConfirmAction" value="archive">
                    <input type="hidden" name="product_id" id="dbConfirmId">
                    <input type="hidden" name="return_query" value="<?php echo $h($returnQuery); ?>">
                    <div class="modal-header">
                        <h5 class="modal-title" id="dbConfirmTitle"></h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <p class="mb-2" id="dbConfirmQuestion"></p>
                        <div class="small mb-3" id="dbConfirmExplain"></div>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="dbConfirmCheck" required>
                            <label class="form-check-label" for="dbConfirmCheck" id="dbConfirmCheckLabel">Yes, I am sure</label>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn" id="dbConfirmSubmit"></button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <form method="POST" id="dbBulkForm" hidden>
        <input type="hidden" name="csrf_token" value="<?php echo $h($csrf); ?>">
        <input type="hidden" name="action" value="bulk_restore">
        <input type="hidden" name="product_ids" id="dbBulkIds">
        <input type="hidden" name="return_query" value="<?php echo $h($returnQuery); ?>">
    </form>

    <!-- Permanently delete ONE archived product: the exact name must be typed -->
    <div class="modal fade" id="dbPurgeModal" tabindex="-1" aria-labelledby="dbPurgeTitle" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <form method="POST" id="dbPurgeForm">
                    <input type="hidden" name="csrf_token" value="<?php echo $h($csrf); ?>">
                    <input type="hidden" name="action" value="purge_permanently">
                    <input type="hidden" name="product_id" id="dbPurgeId">
                    <input type="hidden" name="return_query" value="<?php echo $h($returnQuery); ?>">
                    <div class="modal-header">
                        <h5 class="modal-title text-danger" id="dbPurgeTitle"><i class="bi bi-trash-fill"></i> Delete permanently</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <p class="mb-2">This deletes <strong id="dbPurgeName"></strong> from the database, along with its stock history and its sales and purchase records. Those sales and purchase records are kept but no longer linked to the product.</p>
                        <p class="small mb-3">Before anything is removed, a backup of all of it is saved to the <code>backups/products</code> folder. <strong>The product itself cannot be restored from the POS.</strong></p>
                        <label class="form-label" for="dbPurgeConfirm">Type the product name to confirm</label>
                        <input type="text" class="form-control" id="dbPurgeConfirm" name="confirm_name" autocomplete="off" required>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-danger" id="dbPurgeSubmit" disabled><i class="bi bi-trash-fill"></i> Delete permanently</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Permanently delete several archived products: type DELETE -->
    <div class="modal fade" id="dbPurgeBulkModal" tabindex="-1" aria-labelledby="dbPurgeBulkTitle" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <form method="POST" id="dbPurgeBulkForm">
                    <input type="hidden" name="csrf_token" value="<?php echo $h($csrf); ?>">
                    <input type="hidden" name="action" id="dbPurgeBulkAction" value="purge_bulk">
                    <input type="hidden" name="product_ids" id="dbPurgeBulkIds">
                    <input type="hidden" name="return_query" value="<?php echo $h($returnQuery); ?>">
                    <div class="modal-header">
                        <h5 class="modal-title text-danger" id="dbPurgeBulkTitle"><i class="bi bi-trash-fill"></i> Delete selected permanently</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <p class="mb-2">Permanently delete <strong id="dbPurgeBulkCount"></strong> archived product(s), with their stock history. Their sales and purchase records are kept, unlinked from the products.</p>
                        <p class="small mb-3">A backup of each product is saved to <code>backups/products</code> first. If any one fails, none of them are deleted. <strong>This cannot be undone from the POS.</strong></p>
                        <label class="form-label" for="dbPurgeBulkConfirm">Type DELETE to confirm</label>
                        <input type="text" class="form-control" id="dbPurgeBulkConfirm" name="confirm_text" autocomplete="off" required>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-danger" id="dbPurgeBulkSubmit" disabled><i class="bi bi-trash-fill"></i> Delete permanently</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Restore an archived product found by scanning -->
    <form method="POST" id="dbRestoreForm" hidden>
        <input type="hidden" name="csrf_token" value="<?php echo $h($csrf); ?>">
        <input type="hidden" name="action" value="restore">
        <input type="hidden" name="product_id" id="dbRestoreId">
        <input type="hidden" name="return_query" value="<?php echo $h($returnQuery); ?>">
    </form>

    <?php include 'includes/chatbot.php'; ?>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
    (function () {
        const productModal = () => bootstrap.Modal.getOrCreateInstance(document.getElementById('dbProductModal'));
        const $ = (id) => document.getElementById(id);
        let current = null;

        function rowData(el) {
            if (el && !(el instanceof Element)) return el; // already product data
            const tr = el && el.closest('tr');
            return tr ? JSON.parse(tr.dataset.product) : null;
        }

        window.dbOpenProductForm = function (button) {
            const p = rowData(button);
            current = p;
            const form = $('dbProductForm');
            form.reset();
            $('dbAction').value = p ? 'update' : 'add';
            $('dbProductId').value = p ? p.id : '';
            $('dbProductTitle').innerHTML = p ? '<i class="bi bi-pencil-square"></i> Edit Product' : '<i class="bi bi-box-seam"></i> Add Product';
            $('dbName').value = p ? p.product_name : '';
            $('dbDescription').value = p ? p.description : '';
            $('dbPrice').value = p ? p.price : '';
            $('dbCost').value = p ? p.cost_price : '';
            $('dbCategorySelect').value = p ? p.category_id : '';
            $('dbNewCategory').value = '';
            $('dbSupplier').value = p ? p.supplier_id : '';
            $('dbBarcode').value = p ? p.barcode : '';
            $('dbBarcodeHelp').textContent = p ? 'Change only if the product label changes.' : 'Leave empty to create one automatically.';
            $('dbReorder').value = p ? p.reorder_level : 10;
            $('dbOpeningWrap').hidden = !!p;
            $('dbOpening').disabled = !!p;
            $('dbCurrentStockWrap').hidden = !p;
            $('dbStockTarget').value = p ? p.stock_quantity : '';
            $('dbStockTarget').disabled = !p || !p.is_active;
            $('dbStockTargetHelp').hidden = !(p && p.is_active);
            if (p && !p.is_active) { $('dbStockTarget').title = 'Restore this product before changing its stock.'; }
            $('dbRemoveWrap').hidden = !(p && p.image);
            const prev = $('dbPreview');
            prev.hidden = !(p && p.image);
            if (p && p.image) prev.src = 'uploads/' + encodeURIComponent(p.image);
            prev.style.opacity = 1;
            updateProfit();
            productModal().show();
        };

        window.dbSwitchToStock = function () {
            if (!current) return;
            productModal().hide();
            openStock(current);
        };

        function openStock(p) {
            $('dbStockProductId').value = p.id;
            $('dbStockName').textContent = p.product_name;
            $('dbStockCurrent').textContent = p.stock_quantity;
            $('dbStockType').value = 'add';
            $('dbStockQty').value = '';
            $('dbStockNotes').value = '';
            bootstrap.Modal.getOrCreateInstance($('dbStockModal')).show();
        }
        window.dbOpenStock = (button) => openStock(rowData(button));

        // Archive or permanently delete, always after an explicit confirmation
        window.dbOpenConfirm = function (button, kind) {
            const p = rowData(button);
            const del = kind === 'delete';
            $('dbConfirmAction').value = del ? 'delete_permanently' : 'archive';
            $('dbConfirmId').value = p.id;
            $('dbConfirmTitle').innerHTML = del ? '<i class="bi bi-trash"></i> Delete permanently' : '<i class="bi bi-archive"></i> Archive product';
            $('dbConfirmQuestion').textContent = (del ? 'Permanently delete "' : 'Archive "') + p.product_name + '"?';
            $('dbConfirmExplain').innerHTML = del
                ? 'This product has no sales, invoices or stock history. Deleting removes it and its photo for good and <strong>cannot be undone</strong>. If you might sell it again, archive it instead.'
                : 'The product is hidden from sales, invoices and the catalogue. Its sales, invoices and stock history are kept, and you can restore it at any time.';
            $('dbConfirmCheckLabel').textContent = del ? 'I understand this cannot be undone' : 'Yes, archive this product';
            $('dbConfirmCheck').checked = false;
            const btn = $('dbConfirmSubmit');
            btn.className = 'btn ' + (del ? 'btn-danger' : 'btn-warning');
            btn.innerHTML = del ? '<i class="bi bi-trash"></i> Delete permanently' : '<i class="bi bi-archive"></i> Archive';
            bootstrap.Modal.getOrCreateInstance($('dbConfirmModal')).show();
        };

        function updateProfit() {
            const price = parseFloat($('dbPrice').value), cost = parseFloat($('dbCost').value), out = $('dbProfit');
            if (isNaN(price) || isNaN(cost)) { out.textContent = ''; return; }
            const profit = price - cost, margin = price > 0 ? (profit / price) * 100 : 0;
            out.className = 'small ' + (profit < 0 ? 'text-danger' : 'text-success');
            out.textContent = profit < 0 ? `Warning: you would lose $${(-profit).toFixed(2)} on every unit.` : `Profit: $${profit.toFixed(2)} per unit (${margin.toFixed(1)}% margin).`;
        }
        $('dbPrice').addEventListener('input', updateProfit);
        $('dbCost').addEventListener('input', updateProfit);

        $('dbNewCategory').addEventListener('input', function () { $('dbCategorySelect').disabled = this.value.trim() !== ''; });
        $('dbProductModal').addEventListener('hidden.bs.modal', () => { $('dbCategorySelect').disabled = false; });

        $('dbImage').addEventListener('change', function () {
            const f = this.files && this.files[0], prev = $('dbPreview');
            if (f) { prev.src = URL.createObjectURL(f); prev.hidden = false; prev.style.opacity = 1; $('dbRemoveImage').checked = false; }
        });
        $('dbRemoveImage').addEventListener('change', function () {
            if (this.checked) $('dbImage').value = '';
            $('dbPreview').style.opacity = this.checked ? 0.3 : 1;
        });
        $('dbStockType').addEventListener('change', function () { $('dbStockQty').min = this.value === 'set' ? 0 : 1; });

        document.querySelectorAll('#dbProductForm, #dbStockForm').forEach((f) => f.addEventListener('submit', function () {
            const btn = this.querySelector('[type=submit]');
            setTimeout(() => { btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Saving…'; }, 0);
        }));

        // Permanent deletion: the submit button stays disabled until the typed text matches exactly
        window.dbOpenPurge = function (button) {
            const p = rowData(button);
            $('dbPurgeId').value = p.id;
            $('dbPurgeName').textContent = p.product_name;
            $('dbPurgeConfirm').value = '';
            $('dbPurgeConfirm').dataset.expected = p.product_name;
            $('dbPurgeSubmit').disabled = true;
            bootstrap.Modal.getOrCreateInstance($('dbPurgeModal')).show();
        };
        $('dbPurgeConfirm').addEventListener('input', function () {
            $('dbPurgeSubmit').disabled = this.value.trim() !== this.dataset.expected;
        });
        $('dbPurgeForm').addEventListener('submit', function (e) {
            if ($('dbPurgeConfirm').value.trim() !== $('dbPurgeConfirm').dataset.expected) e.preventDefault();
        });

        window.dbOpenPurgeBulk = function () {
            const ids = [...document.querySelectorAll('.db-archived-check:checked')].map((c) => c.value);
            if (!ids.length) return;
            $('dbPurgeBulkAction').value = 'purge_bulk';
            $('dbPurgeBulkIds').value = ids.join(',');
            $('dbPurgeBulkCount').textContent = ids.length + ' selected archived product(s)';
            $('dbPurgeBulkConfirm').value = '';
            $('dbPurgeBulkSubmit').disabled = true;
            bootstrap.Modal.getOrCreateInstance($('dbPurgeBulkModal')).show();
        };
        $('dbPurgeBulkConfirm').addEventListener('input', function () {
            $('dbPurgeBulkSubmit').disabled = this.value.trim() !== 'DELETE';
        });
        $('dbPurgeBulkForm').addEventListener('submit', function (e) {
            if ($('dbPurgeBulkConfirm').value.trim() !== 'DELETE') e.preventDefault();
        });

        // Action menus open on top of everything (not clipped by the scrolling table)
        bootstrap.Dropdown.getOrCreateInstance($('dbActionsBtn'), { popperConfig: (def) => ({ ...def, strategy: 'fixed' }) });

        // Row actions: the three-dot button slides that row's actions out to the left (one row open at a time)
        function closeRowActions(except) {
            document.querySelectorAll('[data-db-row].db-open').forEach((r) => {
                if (r === except) return;
                r.classList.remove('db-open');
                r.querySelector('.db-kebab').setAttribute('aria-expanded', 'false');
            });
        }
        document.querySelectorAll('[data-db-row] .db-kebab').forEach((kebab) => {
            kebab.addEventListener('click', (e) => {
                e.stopPropagation();
                const row = kebab.closest('[data-db-row]');
                const open = !row.classList.contains('db-open');
                closeRowActions(row);
                row.classList.toggle('db-open', open);
                kebab.setAttribute('aria-expanded', String(open));
            });
        });
        document.addEventListener('click', (e) => {
            if (!e.target.closest('[data-db-row]')) closeRowActions(null);
        });
        document.addEventListener('keydown', (e) => { if (e.key === 'Escape') closeRowActions(null); });

        // Selection of archived products on this page (the Actions menu uses these)
        window.dbUpdateBulk = function () {
            const n = document.querySelectorAll('.db-archived-check:checked').length;
            const total = document.querySelectorAll('.db-archived-check').length;
            $('dbBulkCount').textContent = n + ' selected';
            ['dbMenuRestore', 'dbMenuPurge'].forEach((id) => { $(id).disabled = n === 0; });
            const all = $('dbSelectAll');
            all.checked = total > 0 && n === total;
            all.indeterminate = n > 0 && n < total;
        };
        window.dbSelectArchivedOnPage = function () {
            document.querySelectorAll('.db-archived-check').forEach((c) => { c.checked = true; });
            dbUpdateBulk();
        };
        window.dbClearSelection = function () {
            document.querySelectorAll('.db-archived-check').forEach((c) => { c.checked = false; });
            dbUpdateBulk();
        };
        window.dbToggleAll = function (box) {
            document.querySelectorAll('.db-archived-check').forEach((c) => { c.checked = box.checked; });
            dbUpdateBulk();
        };
        window.dbBulkRestore = function () {
            const ids = [...document.querySelectorAll('.db-archived-check:checked')].map((c) => c.value);
            if (!ids.length || !confirm(`Restore ${ids.length} archived product(s)? They will be on sale again.`)) return;
            $('dbBulkIds').value = ids.join(',');
            $('dbBulkForm').submit();
        };
        // Restore one archived product (from its row's Actions menu)
        window.dbRestoreOne = function (id) {
            $('dbRestoreId').value = id;
            $('dbRestoreForm').submit();
        };
        // Delete EVERY archived product, whatever the page or filter. Needs the word DELETE.
        window.dbOpenPurgeAll = function () {
            const total = <?php echo (int)$summary['archived']; ?>;
            if (total === 0) { alert('There are no archived products to delete.'); return; }
            $('dbPurgeBulkAction').value = 'purge_all_archived';
            $('dbPurgeBulkIds').value = '';
            $('dbPurgeBulkCount').textContent = 'all ' + total + ' archived';
            $('dbPurgeBulkConfirm').value = '';
            $('dbPurgeBulkSubmit').disabled = true;
            bootstrap.Modal.getOrCreateInstance($('dbPurgeBulkModal')).show();
        };
        if (!document.querySelector('.db-archived-check')) { $('dbSelectAll').hidden = true; }
        dbUpdateBulk();

        /* ── Adding products by scanning the barcode with the phone camera ── */
        let afterScanner = null; // what to open once the scanner has finished closing
        const scannerClosed = () => { const next = afterScanner; afterScanner = null; if (next) next(); };
        const thenClose = (ctrl, next) => { afterScanner = next; ctrl.close(); };

        function lookup(code) {
            return fetch('api/get_product_by_barcode.php?mode=manage&barcode=' + encodeURIComponent(code), { credentials: 'same-origin', cache: 'no-store' })
                .then((r) => r.json().catch(() => ({ success: false, message: 'The server sent an unexpected reply.' })));
        }

        // A result box: a line of text plus buttons.
        function resultBox(lines, buttons) {
            const box = document.createElement('div');
            lines.forEach((line, i) => {
                const d = document.createElement('div');
                if (i === 0) d.className = 'fw-semibold';
                d.textContent = line;
                box.append(d);
            });
            const row = document.createElement('div');
            row.className = 'd-flex flex-wrap gap-2 mt-2';
            buttons.forEach(([label, cls, onClick]) => {
                const b = document.createElement('button');
                b.type = 'button';
                b.className = 'btn btn-sm ' + cls;
                b.textContent = label;
                b.addEventListener('click', onClick);
                row.append(b);
            });
            box.append(row);
            return box;
        }

        function openAddForm(barcode) {
            dbOpenProductForm(null);
            if (barcode) {
                $('dbBarcode').value = barcode;
                $('dbBarcodeHelp').textContent = 'Scanned from the product label.';
            }
            setTimeout(() => $('dbName').focus(), 400);
        }

        window.dbScanToAdd = function () {
            POSScanner.open({
                title: 'Add product: scan its barcode',
                hint: 'Point the back camera at the barcode on the product or its box.',
                manualLabel: 'Continue',
                onClose: scannerClosed,
                buttons: [{ label: 'Product has no barcode', className: 'btn-outline-primary', onClick: (ctrl) => thenClose(ctrl, () => openAddForm('')) }],
                onScan(code, ctrl) {
                    ctrl.busy(true);
                    lookup(code).then((data) => {
                        ctrl.busy(false);
                        const p = data.product;
                        if (data.status === 'not_found') {
                            thenClose(ctrl, () => openAddForm(data.barcode));
                        } else if (data.status === 'active') {
                            ctrl.status(resultBox(
                                [p.product_name + ' is already in the system.', 'Barcode ' + p.barcode + ' · ' + p.stock_quantity + ' in stock · $' + p.price],
                                [['Add stock', 'btn-success', () => thenClose(ctrl, () => openStock(p))],
                                 ['Edit product', 'btn-outline-primary', () => thenClose(ctrl, () => dbOpenProductForm(p))],
                                 ['Scan another', 'btn-outline-secondary', () => { ctrl.status(''); ctrl.resume(); }]]
                            ), 'info');
                        } else if (data.status === 'archived') {
                            ctrl.status(resultBox(
                                [p.product_name + ' is archived (hidden from sale).', 'Barcode ' + p.barcode + '. Restore it to sell it again instead of adding it twice.'],
                                [['Restore', 'btn-success', () => { $('dbRestoreId').value = p.id; $('dbRestoreForm').submit(); }],
                                 ['Edit product', 'btn-outline-primary', () => thenClose(ctrl, () => dbOpenProductForm(p))],
                                 ['Scan another', 'btn-outline-secondary', () => { ctrl.status(''); ctrl.resume(); }]]
                            ), 'warning');
                        } else {
                            ctrl.status(data.message || 'The barcode could not be looked up. Try again.', 'danger');
                            ctrl.resume();
                        }
                    }).catch(() => { ctrl.busy(false); ctrl.status('Network error. Check the connection and scan again.', 'danger'); ctrl.resume(); });
                },
            });
        };

        // "Scan" next to the barcode box: fill it from the camera, refusing a barcode another product already has.
        window.dbScanIntoForm = function () {
            const editingId = $('dbProductId').value ? parseInt($('dbProductId').value, 10) : null;
            const pm = document.getElementById('dbProductModal');
            pm.addEventListener('hidden.bs.modal', function openScanner() {
                pm.removeEventListener('hidden.bs.modal', openScanner);
                afterScanner = () => productModal().show(); // back to the form however the scanner closes
                POSScanner.open({
                    title: 'Scan the product barcode',
                    manualLabel: 'Use this barcode',
                    onClose: scannerClosed,
                    onScan(code, ctrl) {
                        ctrl.busy(true);
                        lookup(code).then((data) => {
                            ctrl.busy(false);
                            const p = data.product;
                            if (p && data.status !== 'not_found' && p.id !== editingId) {
                                ctrl.status('Barcode ' + p.barcode + ' already belongs to "' + p.product_name + '"' + (p.is_active ? '' : ' (archived)') + '. Scan a different barcode.', 'danger');
                                ctrl.resume();
                                return;
                            }
                            if (!data.barcode && data.status !== 'not_found' && !p) { ctrl.status(data.message || 'Try again.', 'danger'); ctrl.resume(); return; }
                            $('dbBarcode').value = data.barcode || code;
                            $('dbBarcodeHelp').textContent = 'Scanned from the product label.';
                            ctrl.close();
                        }).catch(() => { ctrl.busy(false); ctrl.status('Network error. Check the connection and scan again.', 'danger'); ctrl.resume(); });
                    },
                });
            });
            productModal().hide();
        };

        // Open the Add flow directly from links such as database.php?new=1
        if (new URLSearchParams(location.search).get('new') === '1') dbScanToAdd();
        const editProduct = <?php echo json_encode($editProduct, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        if (editProduct) dbOpenProductForm(editProduct);
    })();
    </script>
</body>
</html>
