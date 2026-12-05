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

/** A product row in the shape the Add/Edit and stock forms use. */
function dbFormProduct(array $row): array
{
    return ['id' => (int)$row['id'], 'product_name' => $row['product_name'], 'description' => (string)$row['description'],
        'category_id' => $row['category_id'] === null ? '' : (string)$row['category_id'],
        'supplier_id' => $row['supplier_id'] === null ? '' : (string)$row['supplier_id'],
        'price' => number_format((float)$row['price'], 2, '.', ''), 'cost_price' => number_format((float)$row['cost_price'], 2, '.', ''),
        'reorder_level' => (int)$row['reorder_level'], 'barcode' => (string)$row['barcode'], 'image' => (string)$row['image'],
        'stock_quantity' => (int)$row['stock_quantity'], 'is_active' => (int)$row['is_active'] === 1];
}

// database.php?lookup_barcode=CODE: which product (active or archived) has this barcode? Used by the camera scanner.
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['lookup_barcode'])) {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $code = trim(is_string($_GET['lookup_barcode']) ? $_GET['lookup_barcode'] : '');
    if ($code === '' || strlen($code) > 100) {
        echo json_encode(['found' => false]);
        exit;
    }
    $cols = 'id, product_name, description, category_id, supplier_id, price, cost_price, reorder_level, barcode, image, stock_quantity, is_active';
    $st = $db->prepare("SELECT $cols FROM products WHERE barcode = ? ORDER BY is_active DESC, id LIMIT 1");
    $st->execute([$code]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    // Cameras read a 14-digit GTIN such as 00195236160458 as the 13-digit EAN 195236160458 (and vice versa).
    if (!$row && ctype_digit($code) && ltrim($code, '0') !== '') {
        $st = $db->prepare("SELECT $cols FROM products WHERE TRIM(LEADING '0' FROM barcode) = ? ORDER BY is_active DESC, id LIMIT 1");
        $st->execute([ltrim($code, '0')]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
    }
    echo json_encode($row ? ['found' => true, 'product' => dbFormProduct($row)] : ['found' => false], JSON_UNESCAPED_UNICODE);
    exit;
}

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
            SUM(CASE WHEN is_active = 1 AND stock_quantity <= reorder_level THEN 1 ELSE 0 END) AS low_stock,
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
        $editProduct = dbFormProduct($row);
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
        .db-reader { width: 100%; max-width: 480px; margin: 0 auto; border-radius: .5rem; overflow: hidden; background: #111; }
        .db-reader:empty { display: none; }
        .db-reader video { width: 100% !important; height: auto !important; display: block; }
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
                    <div class="d-flex flex-wrap gap-2 page-actions">
                        <div class="btn-group" id="dbBulkRestore" hidden>
                            <span class="btn btn-outline-secondary" id="dbBulkCount">0 selected</span>
                            <button type="button" class="btn btn-success" onclick="dbBulkRestore()"><i class="bi bi-arrow-counterclockwise me-1"></i> Restore selected</button>
                        </div>
                        <button type="button" class="btn btn-outline-primary" onclick="dbOpenScanner()" title="Scan a product's barcode or QR code with the camera">
                            <i class="bi bi-upc-scan me-1"></i> Scan Product
                        </button>
                        <button type="button" class="btn btn-primary" onclick="dbOpenProductForm(null)">
                            <i class="bi bi-plus-lg me-1"></i> Add Product
                        </button>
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
                                        <th style="width:36px"><input type="checkbox" id="dbSelectAll" aria-label="Select all archived products on this page" onchange="dbToggleAll(this)"></th>
                                        <th>Image</th>
                                        <th>Product</th>
                                        <th>Category</th>
                                        <th>Supplier</th>
                                        <th class="text-end">Cost</th>
                                        <th class="text-end">Price</th>
                                        <th class="text-end">Stock</th>
                                        <th>Status</th>
                                        <th>Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                <?php if (!$products): ?>
                                    <tr><td colspan="10" class="text-center text-muted py-5">
                                        <i class="bi bi-inbox fs-1 d-block"></i>
                                        <?php echo ($q !== '' || $categoryFilter !== '') ? 'No products match your search.' : ($status === 'archived' ? 'There are no archived products.' : 'No products yet. Press "Add Product" to create one.'); ?>
                                    </td></tr>
                                <?php endif; ?>
                                <?php foreach ($products as $p):
                                    $active = (int)$p['is_active'] === 1;
                                    $low = $active && (int)$p['stock_quantity'] <= (int)$p['reorder_level'];
                                    $json = json_encode(dbFormProduct($p), JSON_UNESCAPED_UNICODE);
                                ?>
                                    <tr data-product="<?php echo $h($json); ?>">
                                        <td><?php if (!$active): ?><input type="checkbox" class="db-archived-check" value="<?php echo (int)$p['id']; ?>" aria-label="Select <?php echo $h($p['product_name']); ?>" onchange="dbUpdateBulk()"><?php endif; ?></td>
                                        <td>
                                            <?php if ($p['image']): ?>
                                                <img src="uploads/<?php echo $h($p['image']); ?>" alt="" width="48" height="48" class="rounded" style="object-fit:cover" loading="lazy">
                                            <?php else: ?>
                                                <span class="d-inline-flex align-items-center justify-content-center rounded bg-light text-muted" style="width:48px;height:48px"><i class="bi bi-image"></i></span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <a href="product_detail.php?id=<?php echo (int)$p['id']; ?>" class="fw-semibold text-decoration-none"><?php echo $h($p['product_name']); ?></a>
                                            <?php if ($p['description']): ?>
                                                <div class="small text-muted text-truncate" style="max-width:260px"><?php echo $h($p['description']); ?></div>
                                            <?php endif; ?>
                                            <div class="small text-muted">ID <?php echo (int)$p['id']; ?> · <i class="bi bi-upc"></i> <?php echo $h($p['barcode'] ?: 'no barcode'); ?></div>
                                        </td>
                                        <td><?php echo $p['category_name'] !== null ? $h($p['category_name']) : '<span class="text-muted">None</span>'; ?></td>
                                        <td><?php echo $p['supplier_name'] !== null ? $h($p['supplier_name']) : '<span class="text-muted">None</span>'; ?></td>
                                        <td class="text-end">$<?php echo number_format((float)$p['cost_price'], 2); ?></td>
                                        <td class="text-end fw-semibold">$<?php echo number_format((float)$p['price'], 2); ?></td>
                                        <td class="text-end"><span class="badge <?php echo !$active ? 'db-badge-archived' : ($low ? 'bg-warning text-dark' : 'bg-success'); ?>"><?php echo (int)$p['stock_quantity']; ?></span></td>
                                        <td><span class="badge <?php echo $active ? 'bg-success' : 'db-badge-archived'; ?>"><?php echo $active ? 'Active' : 'Archived'; ?></span></td>
                                        <td>
                                            <div class="d-flex flex-wrap gap-1">
                                                <a class="btn btn-sm btn-outline-secondary db-act" href="product_detail.php?id=<?php echo (int)$p['id']; ?>" title="View details" aria-label="View <?php echo $h($p['product_name']); ?>"><i class="bi bi-eye"></i></a>
                                                <button type="button" class="btn btn-sm btn-outline-secondary db-act text-primary" onclick="dbOpenProductForm(this)" title="Edit" aria-label="Edit <?php echo $h($p['product_name']); ?>"><i class="bi bi-pencil"></i></button>
                                                <?php $locked = !empty($withHistory[(int)$p['id']]); ?>
                                                <?php if ($active): ?>
                                                    <button type="button" class="btn btn-sm btn-outline-secondary db-act text-success" onclick="dbOpenStock(this)" title="Change stock quantity" aria-label="Change stock for <?php echo $h($p['product_name']); ?>"><i class="bi bi-plus-slash-minus"></i></button>
                                                    <button type="button" class="btn btn-sm btn-outline-secondary db-act text-warning" onclick="dbOpenConfirm(this, 'archive')" title="Archive (hide from sale, keep history)" aria-label="Archive <?php echo $h($p['product_name']); ?>"><i class="bi bi-archive"></i></button>
                                                <?php else: ?>
                                                    <form method="POST" class="d-inline">
                                                        <input type="hidden" name="csrf_token" value="<?php echo $h($csrf); ?>">
                                                        <input type="hidden" name="action" value="restore">
                                                        <input type="hidden" name="product_id" value="<?php echo (int)$p['id']; ?>">
                                                        <input type="hidden" name="return_query" value="<?php echo $h($returnQuery); ?>">
                                                        <button type="submit" class="btn btn-sm btn-outline-secondary db-act text-success" title="Restore" aria-label="Restore <?php echo $h($p['product_name']); ?>"><i class="bi bi-arrow-counterclockwise"></i></button>
                                                    </form>
                                                <?php endif; ?>
                                                <?php if ($locked): ?>
                                                    <span class="d-inline-block" tabindex="0" title="Linked to invoices, sales or stock records: it cannot be deleted. Archive it instead.">
                                                        <button type="button" class="btn btn-sm btn-outline-secondary db-act" disabled aria-label="Delete unavailable: product has history"><i class="bi bi-lock"></i></button>
                                                    </span>
                                                <?php else: ?>
                                                    <button type="button" class="btn btn-sm btn-outline-secondary db-act text-danger" onclick="dbOpenConfirm(this, 'delete')" title="Delete permanently (no history)" aria-label="Delete <?php echo $h($p['product_name']); ?> permanently"><i class="bi bi-trash"></i></button>
                                                <?php endif; ?>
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
                                    <button type="button" class="btn btn-outline-primary" id="dbBarcodeCameraBtn" onclick="dbScanIntoBarcode()" title="Scan the barcode with the camera" aria-label="Scan the barcode with the camera"><i class="bi bi-camera"></i></button>
                                    <button type="button" class="btn btn-outline-primary" onclick="posGenerateBarcode('dbBarcode', this)"><i class="bi bi-upc"></i> Generate</button>
                                </div>
                                <div class="form-text" id="dbBarcodeHelp">Leave empty to create one automatically.</div>
                                <div id="dbBarcodeScanWrap" class="mt-2" hidden>
                                    <div id="dbBarcodeReader" class="db-reader"></div>
                                    <div class="d-flex flex-wrap align-items-center gap-2 mt-2">
                                        <small id="dbBarcodeScanStatus" class="me-auto" role="status" aria-live="polite"></small>
                                        <button type="button" class="btn btn-sm btn-outline-secondary" id="dbBarcodeSwitch" hidden onclick="dbFieldScanner.switchCamera()"><i class="bi bi-arrow-repeat"></i> Switch camera</button>
                                        <button type="button" class="btn btn-sm btn-outline-secondary" onclick="dbStopBarcodeScan()">Close camera</button>
                                    </div>
                                </div>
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

    <!-- Scan a product with the camera: existing product -> add stock, new barcode -> Add Product -->
    <div class="modal fade" id="dbScanModal" tabindex="-1" aria-labelledby="dbScanTitle" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="dbScanTitle"><i class="bi bi-upc-scan"></i> Scan Product</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p class="small text-muted mb-2">Point the camera at the product's barcode or QR code. A product already in the system opens <strong>Add stock</strong>; a new barcode opens <strong>Add Product</strong> with the barcode filled in.</p>
                    <div id="dbScanReader" class="db-reader"></div>
                    <div id="dbScanStatus" class="small mt-2" role="status" aria-live="polite"></div>
                    <div class="d-flex flex-wrap gap-2 mt-2">
                        <button type="button" class="btn btn-sm btn-outline-secondary" id="dbScanSwitch" hidden onclick="dbModalScanner.switchCamera()"><i class="bi bi-arrow-repeat"></i> Switch camera</button>
                        <label class="btn btn-sm btn-outline-secondary mb-0">
                            <i class="bi bi-image"></i> Scan from a photo
                            <input type="file" id="dbScanPhoto" accept="image/*" capture="environment" hidden>
                        </label>
                    </div>
                    <form class="input-group input-group-sm mt-3" id="dbScanTypeForm">
                        <input type="text" class="form-control" id="dbScanTyped" maxlength="100" autocomplete="off" placeholder="…or type / use a USB scanner" aria-label="Barcode">
                        <button type="submit" class="btn btn-outline-primary">Look up</button>
                    </form>
                </div>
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

    <?php include 'includes/chatbot.php'; ?>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="js/vendor/html5-qrcode.min.js"></script>
    <script src="js/pos-scanner.js?v=4"></script>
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
            $('dbBarcodeHelp').textContent = p ? 'Change only if the product label changes.' : 'Leave empty to create one automatically.'; $('dbBarcodeHelp').classList.remove('text-danger');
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

        // Bulk restore of archived products
        window.dbUpdateBulk = function () {
            const n = document.querySelectorAll('.db-archived-check:checked').length;
            $('dbBulkRestore').hidden = n === 0;
            $('dbBulkCount').textContent = n + ' selected';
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
        if (!document.querySelector('.db-archived-check')) { $('dbSelectAll').hidden = true; }

        // ── Camera scanning ──
        function statusSetter(el) {
            return (message, type) => {
                el.className = (el.id === 'dbScanStatus' ? 'small mt-2 ' : 'me-auto ') +
                    ({ success: 'text-success', danger: 'text-danger', warning: 'text-warning' }[type] || 'text-muted');
                el.textContent = message;
            };
        }
        // Product QR codes made by this system hold JSON with the barcode or id; anything else is the code itself.
        function codeFromScan(text) {
            try {
                const data = JSON.parse(text);
                if (data && typeof data === 'object') return String(data.barcode || data.sku || data.code || data.id || text).trim();
            } catch (e) { /* plain barcode */ }
            return String(text).trim();
        }
        async function lookUp(code) {
            const r = await fetch('database.php?lookup_barcode=' + encodeURIComponent(code), { credentials: 'same-origin' });
            if (!r.ok) throw new Error('HTTP ' + r.status);
            return r.json();
        }

        // 1) "Scan Product": find the product, or start adding a new one
        const scanStatus = statusSetter($('dbScanStatus'));
        const dbModalScanner = window.dbModalScanner = window.POSScanner
            ? new POSScanner('dbScanReader', { onDecode: (t) => handleScanned(t), onStatus: scanStatus }) : null;
        let afterScan = null;
        window.dbOpenScanner = function () {
            $('dbScanTyped').value = '';
            scanStatus('', 'muted');
            bootstrap.Modal.getOrCreateInstance($('dbScanModal')).show();
        };
        $('dbScanModal').addEventListener('shown.bs.modal', async () => {
            if (!dbModalScanner) { scanStatus('The scanner could not load. Type the barcode instead.', 'warning'); return; }
            await dbModalScanner.start();
            $('dbScanSwitch').hidden = !dbModalScanner.canSwitch();
        });
        $('dbScanModal').addEventListener('hidden.bs.modal', () => {
            if (dbModalScanner) dbModalScanner.stop();
            const next = afterScan;
            afterScan = null;
            if (next) next();
        });
        async function handleScanned(text) {
            const code = codeFromScan(text);
            if (!code) { if (dbModalScanner) dbModalScanner.resume(); return; }
            scanStatus('Read ' + code + ' — looking it up…', 'muted');
            let result;
            try {
                result = await lookUp(code);
            } catch (e) {
                scanStatus('Could not look up ' + code + '. Check the connection and try again.', 'danger');
                setTimeout(() => dbModalScanner && dbModalScanner.resume(), 1500);
                return;
            }
            if (result.found && !result.product.is_active) {
                scanStatus('"' + result.product.product_name + '" has this barcode but is archived. Restore it before adding stock.', 'warning');
                afterScan = () => dbOpenProductForm(result.product);
                setTimeout(() => bootstrap.Modal.getOrCreateInstance($('dbScanModal')).hide(), 1800);
                return;
            }
            afterScan = result.found
                ? () => openStock(result.product)
                : () => {
                    dbOpenProductForm(null);
                    $('dbBarcode').value = code;
                    $('dbBarcodeHelp').textContent = 'Scanned from the product. Now fill in the name and prices.';
                    setTimeout(() => $('dbName').focus(), 300);
                };
            bootstrap.Modal.getOrCreateInstance($('dbScanModal')).hide();
        }
        $('dbScanTypeForm').addEventListener('submit', (e) => {
            e.preventDefault();
            const v = $('dbScanTyped').value.trim();
            if (v) handleScanned(v);
        });
        $('dbScanPhoto').addEventListener('change', async function () {
            const file = this.files && this.files[0];
            this.value = '';
            if (!file || !window.POSScanner) return;
            scanStatus('Reading the photo…', 'muted');
            try {
                handleScanned(await POSScanner.scanFile(file));
            } catch (e) {
                scanStatus('No barcode or QR code found in that photo. Try a sharper, closer picture.', 'warning');
            }
        });

        // 2) Camera button next to the Barcode box in the Add/Edit form
        const fieldStatus = statusSetter($('dbBarcodeScanStatus'));
        const dbFieldScanner = window.dbFieldScanner = window.POSScanner
            ? new POSScanner('dbBarcodeReader', { onDecode: (t) => fillBarcode(t), onStatus: fieldStatus }) : null;
        window.dbScanIntoBarcode = async function () {
            if (!dbFieldScanner) { alert('The scanner could not load. Type the barcode instead.'); return; }
            $('dbBarcodeScanWrap').hidden = false;
            await dbFieldScanner.start();
            $('dbBarcodeSwitch').hidden = !dbFieldScanner.canSwitch();
        };
        window.dbStopBarcodeScan = function () {
            if (dbFieldScanner) dbFieldScanner.stop();
            $('dbBarcodeScanWrap').hidden = true;
        };
        async function fillBarcode(text) {
            const code = codeFromScan(text);
            $('dbBarcode').value = code;
            dbStopBarcodeScan();
            $('dbBarcodeHelp').textContent = 'Scanned: ' + code; $('dbBarcodeHelp').classList.remove('text-danger');
            try {
                const result = await lookUp(code);
                const editingId = $('dbProductId').value;
                if (result.found && String(result.product.id) !== String(editingId)) {
                    $('dbBarcodeHelp').classList.add('text-danger');
                    $('dbBarcodeHelp').textContent = 'Warning: this barcode already belongs to "' + result.product.product_name + '"' +
                        (result.product.is_active ? '' : ' (archived)') + '. Each product needs its own barcode.';
                }
            } catch (e) { /* the save itself still checks for duplicates */ }
        }
        $('dbProductModal').addEventListener('hide.bs.modal', dbStopBarcodeScan);

        // Open the Add form directly from links such as database.php?new=1
        if (new URLSearchParams(location.search).get('new') === '1') dbOpenProductForm(null);
        const editProduct = <?php echo json_encode($editProduct, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        if (editProduct) dbOpenProductForm(editProduct);
    })();
    </script>
</body>
</html>
