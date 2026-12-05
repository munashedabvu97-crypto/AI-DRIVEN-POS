<?php
require_once 'config/database.php';
require_once 'config/session.php';
require_once 'config/inventory.php';
requireRole(['admin', 'manager', 'cashier']);

$db = (new Database())->getConnection();

// Auto-create invoice tables
try {
    $db->exec("CREATE TABLE IF NOT EXISTS invoices (
        id INT AUTO_INCREMENT PRIMARY KEY,
        invoice_number VARCHAR(50) NOT NULL UNIQUE,
        customer_name VARCHAR(255) NOT NULL,
        customer_email VARCHAR(255) DEFAULT NULL,
        customer_phone VARCHAR(20) DEFAULT NULL,
        customer_address TEXT DEFAULT NULL,
        subtotal DECIMAL(12,2) NOT NULL DEFAULT 0.00,
        tax_rate DECIMAL(5,2) NOT NULL DEFAULT 0.00,
        tax_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
        discount_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
        total_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
        payment_status ENUM('pending','paid','partial','cancelled') DEFAULT 'pending',
        payment_method VARCHAR(50) DEFAULT NULL,
        notes TEXT DEFAULT NULL,
        created_by INT DEFAULT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_invoice_number (invoice_number),
        INDEX idx_payment_status (payment_status)
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS invoice_items (
        id INT AUTO_INCREMENT PRIMARY KEY,
        invoice_id INT NOT NULL,
        product_id INT NOT NULL,
        product_name VARCHAR(255) NOT NULL,
        quantity INT NOT NULL,
        unit_price DECIMAL(10,2) NOT NULL,
        subtotal DECIMAL(12,2) NOT NULL,
        stock_status ENUM('in_stock','out_of_stock') DEFAULT 'in_stock',
        INDEX idx_invoice_id (invoice_id)
    )");
    // Auto-create customers table
    $db->exec("CREATE TABLE IF NOT EXISTS customers (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(255) NOT NULL,
        email VARCHAR(255) DEFAULT NULL,
        phone VARCHAR(30) DEFAULT NULL,
        address TEXT DEFAULT NULL,
        total_invoices INT NOT NULL DEFAULT 0,
        total_spent DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_name (name)
    )");
} catch (Exception $e) {
    error_log("Invoice/customer tables error: " . $e->getMessage());
}

// ── Handle form submission ──────────────────────────────────────────────
$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create_invoice') {

    // CSRF check
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        $error = 'Security token mismatch. Please refresh and try again.';
    } else {
        try {
            $items = json_decode($_POST['items'] ?? '[]', true);
            if (!is_array($items) || count($items) < 1 || count($items) > 100) {
                throw new InvalidArgumentException('Add between 1 and 100 invoice items.');
            }

            $customerNameInput = $_POST['customer_name'] ?? null;
            if (!is_string($customerNameInput)) {
                throw new InvalidArgumentException('Enter a valid customer name.');
            }
            $customerName = trim($customerNameInput);
            if ($customerName === '' || strlen($customerName) > 255) {
                throw new InvalidArgumentException('Enter a customer name of no more than 255 characters.');
            }
            $taxInput = $_POST['tax_rate'] ?? '0';
            $discountInput = $_POST['discount'] ?? '0';
            if (!is_numeric($taxInput) || !is_numeric($discountInput)) {
                throw new InvalidArgumentException('Tax and discount must be valid numbers.');
            }
            $tax_rate = round((float)$taxInput, 2);
            $discount = round((float)$discountInput, 2);
            if (!is_finite($tax_rate) || $tax_rate < 0 || $tax_rate > 100 || !is_finite($discount) || $discount < 0) {
                throw new InvalidArgumentException('Tax must be between 0 and 100, and discount cannot be negative.');
            }
            if (hasRole(['cashier']) && $discount > 0) {
                throw new InvalidArgumentException('Cashier accounts cannot apply discounts.');
            }

            $paymentStatus = $_POST['payment_status'] ?? 'pending';
            if (!in_array($paymentStatus, ['pending', 'paid', 'partial'], true)) {
                throw new InvalidArgumentException('Choose a valid payment status.');
            }
            $paymentMethod = $_POST['payment_method'] ?? '';
            if (!in_array($paymentMethod, ['', 'cash', 'card', 'bank_transfer', 'ecocash', 'gcash', 'paymaya'], true)) {
                throw new InvalidArgumentException('Choose a valid payment method.');
            }

            $validatedItems = [];
            $seenProductIds = [];
            foreach ($items as $item) {
                if (!is_array($item)) {
                    throw new InvalidArgumentException('An invoice item is invalid.');
                }
                $pid = filter_var($item['product_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                $qty = filter_var($item['quantity'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000000]]);
                if ($pid === false || $qty === false || in_array($pid, $seenProductIds, true)) {
                    throw new InvalidArgumentException('Invoice items must have unique products and positive whole-number quantities.');
                }
                $seenProductIds[] = $pid;
                $validatedItems[] = ['product_id' => $pid, 'quantity' => $qty];
            }

            // Generate unique invoice number
            $invoice_number = '';
            for ($attempt = 0; $attempt < 10; $attempt++) {
                $candidate = 'INV-' . date('Ymd') . '-' . str_pad(rand(1, 9999), 4, '0', STR_PAD_LEFT);
                $chk = $db->prepare("SELECT id FROM invoices WHERE invoice_number = ?");
                $chk->execute([$candidate]);
                if (!$chk->fetch()) { $invoice_number = $candidate; break; }
            }
            if (!$invoice_number) throw new Exception('Unable to generate a unique invoice number. Try again.');

            $db->beginTransaction();
            $subtotal = 0.0;
            $productStatement = $db->prepare('SELECT product_name, stock_quantity, price, is_active FROM products WHERE id = ? FOR UPDATE');
            foreach ($validatedItems as &$item) {
                $productStatement->execute([$item['product_id']]);
                $product = $productStatement->fetch(PDO::FETCH_ASSOC);
                if (!$product || (int)$product['is_active'] !== 1) {
                    throw new RuntimeException('A selected product is missing or archived.');
                }
                if ((int)$product['stock_quantity'] < $item['quantity']) {
                    throw new RuntimeException('Insufficient stock for ' . $product['product_name'] . '.');
                }
                $item['product_name'] = $product['product_name'];
                $item['price'] = round((float)$product['price'], 2);
                $subtotal += $item['quantity'] * $item['price'];
            }
            unset($item);
            $subtotal = round($subtotal, 2);
            if ($discount > $subtotal) {
                throw new InvalidArgumentException('Discount cannot exceed the invoice subtotal.');
            }
            $tax_amount = round(($subtotal - $discount) * ($tax_rate / 100), 2);
            $total = round($subtotal - $discount + $tax_amount, 2);

            // Insert invoice
            $stmt = $db->prepare("INSERT INTO invoices (invoice_number, customer_name, customer_email,
                customer_phone, customer_address, subtotal, tax_rate, tax_amount, discount_amount,
                total_amount, payment_status, payment_method, notes, created_by)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
            $stmt->execute([
                $invoice_number,
                trim($_POST['customer_name']),
                is_string($_POST['customer_email'] ?? null) ? (trim($_POST['customer_email']) ?: null) : null,
                is_string($_POST['customer_phone'] ?? null) ? (trim($_POST['customer_phone']) ?: null) : null,
                is_string($_POST['customer_address'] ?? null) ? (trim($_POST['customer_address']) ?: null) : null,
                $subtotal, $tax_rate, $tax_amount, $discount, $total,
                $paymentStatus,
                $paymentMethod ?: null,
                is_string($_POST['notes'] ?? null) ? (trim($_POST['notes']) ?: null) : null,
                $_SESSION['user_id'],
            ]);
            $invoice_id = $db->lastInsertId();

            // Insert items and record stock deductions in the same transaction.
            $ins_item   = $db->prepare("INSERT INTO invoice_items (invoice_id, product_id, product_name, quantity, unit_price, subtotal, stock_status) VALUES (?,?,?,?,?,?,?)");
            foreach ($validatedItems as $item) {
                adjustProductStock(
                    $db,
                    $item['product_id'],
                    'stock_out',
                    $item['quantity'],
                    (int)$_SESSION['user_id'],
                    "Invoice: $invoice_number"
                );
                $ins_item->execute([
                    $invoice_id,
                    $item['product_id'],
                    $item['product_name'],
                    $item['quantity'],
                    $item['price'],
                    $item['quantity'] * $item['price'],
                    'in_stock'
                ]);
            }

            // Upsert customer record
            $cust_name  = $customerName;
            $cust_email = is_string($_POST['customer_email'] ?? null) ? trim($_POST['customer_email']) : '';
            try {
                if ($cust_email) {
                    $cx = $db->prepare("SELECT id FROM customers WHERE email = ? LIMIT 1");
                    $cx->execute([$cust_email]);
                } else {
                    $cx = $db->prepare("SELECT id FROM customers WHERE name = ? LIMIT 1");
                    $cx->execute([$cust_name]);
                }
                $cust_row = $cx->fetch(PDO::FETCH_ASSOC);
                if ($cust_row) {
                    $db->prepare("UPDATE customers SET name=?, email=?, phone=?, address=?, total_invoices=total_invoices+1, total_spent=total_spent+?, updated_at=NOW() WHERE id=?")
                       ->execute([
                           $cust_name,
                           $cust_email ?: null,
                           is_string($_POST['customer_phone'] ?? null) ? (trim($_POST['customer_phone']) ?: null) : null,
                           is_string($_POST['customer_address'] ?? null) ? (trim($_POST['customer_address']) ?: null) : null,
                           $total,
                           $cust_row['id']
                       ]);
                } else {
                    $db->prepare("INSERT INTO customers (name, email, phone, address, total_invoices, total_spent) VALUES (?,?,?,?,1,?)")
                       ->execute([
                           $cust_name,
                           $cust_email ?: null,
                           is_string($_POST['customer_phone'] ?? null) ? (trim($_POST['customer_phone']) ?: null) : null,
                           is_string($_POST['customer_address'] ?? null) ? (trim($_POST['customer_address']) ?: null) : null,
                           $total
                       ]);
                }
            } catch (Exception $ce) {
                error_log('Invoice customer profile update failed: ' . $ce->getMessage());
            }

            // A sale made from an accepted quotation marks that quotation as converted, in the same transaction.
            $quoteId = filter_var($_POST['quotation_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($quoteId !== false) {
                $quoteStmt = $db->prepare("UPDATE quotations SET status = 'converted', converted_invoice_id = ?
                                           WHERE id = ? AND status IN ('sent', 'accepted') AND valid_until >= CURDATE()");
                $quoteStmt->execute([(int)$invoice_id, (int)$quoteId]);
                if ($quoteStmt->rowCount() !== 1) {
                    throw new RuntimeException('This quotation was already converted, declined, or has expired.');
                }
            }

            $db->commit();
            header("Location: view_invoice.php?id=$invoice_id&success=" . urlencode("Invoice $invoice_number created successfully!"));
            exit();

        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            error_log('Invoice creation failed: ' . $e->getMessage());
            $error = !($e instanceof PDOException)
                && ($e instanceof InvalidArgumentException || $e instanceof RuntimeException)
                ? $e->getMessage()
                : 'The invoice could not be created. Please check the details and try again.';
        }
    }
}

// Sales are made at Checkout. Opening this page any other way, or a failed save, goes there;
// a failed save sends the reason back so the cart can be restored from this browser.
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $error !== null) {
    header('Location: checkout.php' . ($error !== null ? '?error=' . urlencode($error) : ''));
    exit();
}

// Get products for selection
$products = $db->query(
    "SELECT p.id, p.product_name, p.barcode, p.stock_quantity, p.reorder_level, p.price,
            c.name AS category_name
     FROM products p
     LEFT JOIN categories c ON p.category_id = c.id
     WHERE p.is_active = 1
     ORDER BY p.product_name"
)->fetchAll(PDO::FETCH_ASSOC);
$csrf_token = generateCSRFToken();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<?php
$page_title = 'Create Invoice — ';
$extra_head = '<style>
.product-item {
    border: 1px solid var(--border-subtle);
    border-radius: var(--border-radius-md);
    padding: 14px 16px;
    margin-bottom: 8px;
    background: var(--bg-elevated);
    transition: border-color 0.15s, box-shadow 0.15s;
    cursor: pointer;
}
.product-item:hover { border-color: var(--accent-primary); box-shadow: 0 0 0 3px rgba(99,102,241,0.08); }

/* Invoice items table */
.invoice-item-row {
    display: grid;
    grid-template-columns: 1fr 90px 120px 90px 36px;
    gap: 0.5rem;
    align-items: center;
    padding: 0.6rem 0;
    border-bottom: 1px solid var(--border-subtle);
}
.invoice-item-row:last-child { border-bottom: none; }
.invoice-item-row > * { min-width: 0; }
.invoice-item-label { font-weight: 600; color: var(--text-primary); font-size: 0.875rem; }
.invoice-item-label small { display:block; color:var(--text-muted); font-weight:400; }
/* Phones: the fixed columns are wider than the card, which squeezed the product name to one letter
   per line. Name on its own line; price, quantity, total and remove underneath. */
@media (max-width: 575.98px) {
    .invoice-item-row {
        grid-template-columns: auto minmax(110px, 1fr) auto 36px;
        grid-template-areas: "name name name name" "price qty total remove";
        row-gap: 0.4rem;
    }
    .invoice-item-row > :nth-child(1) { grid-area: name; }
    .invoice-item-row > :nth-child(2) { grid-area: price; }
    .invoice-item-row > :nth-child(3) { grid-area: qty; }
    .invoice-item-row > :nth-child(4) { grid-area: total; }
    .invoice-item-row > :nth-child(5) { grid-area: remove; }
}

/* Totals panel */
.totals-row { display: flex; justify-content: space-between; padding: 0.4rem 0; font-size: 0.9rem; color: var(--text-secondary); }
.totals-row.total-final { padding-top: 0.75rem; border-top: 2px solid var(--border-default); font-size: 1.1rem; font-weight: 700; color: var(--text-primary); }
.totals-row .amount { color: var(--accent-emerald); font-variant-numeric: tabular-nums; }
.totals-row.total-final .amount { font-size: 1.25rem; }

/* Customer autocomplete */
#customerSuggestionsBox {
    position: absolute;
    top: 100%;
    left: 0; right: 0;
    background: var(--bg-elevated);
    border: 1px solid var(--border-default);
    border-radius: 0 0 var(--border-radius-md) var(--border-radius-md);
    z-index: 200;
    max-height: 220px;
    overflow-y: auto;
    box-shadow: var(--shadow-md);
    display: none;
}
.customer-suggestion {
    padding: 0.65rem 1rem;
    cursor: pointer;
    border-bottom: 1px solid var(--border-subtle);
    font-size: 0.85rem;
    transition: background 0.12s;
}
.customer-suggestion:last-child { border-bottom: none; }
.customer-suggestion:hover { background: rgba(99,102,241,0.1); }
.customer-suggestion .cust-name { font-weight: 600; color: var(--text-primary); }
.customer-suggestion .cust-meta { color: var(--text-muted); font-size: 0.78rem; }
</style>';
include 'includes/head.php';
?>
</head>
<body>
    <?php include 'includes/navbar.php'; ?>

    <div class="container-fluid">
        <?php include 'includes/sidebar.php'; ?>

        <main id="mainContent">

            <!-- Page header -->
            <div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center mb-4">
                <div>
                    <h1 style="font-size:1.5rem;font-weight:700;color:var(--text-primary);margin:0;">
                        <i class="bi bi-receipt-cutoff"></i> Create Invoice
                    </h1>
                    <p style="color:var(--text-muted);margin:0;font-size:0.85rem;">Fill in customer info and add products</p>
                </div>
                <a href="invoices.php" class="btn btn-outline-secondary btn-sm">
                    <i class="bi bi-arrow-left"></i> Back to Invoices
                </a>
            </div>

            <?php if ($error): ?>
            <div class="alert alert-danger alert-dismissible fade show">
                <i class="bi bi-exclamation-triangle me-2"></i><?php echo htmlspecialchars($error); ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
            <?php endif; ?>

            <form method="POST" id="invoiceForm">
                <input type="hidden" name="action" value="create_invoice">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                <input type="hidden" name="items" id="itemsData">

                <div class="row g-4">
                    <!-- ── LEFT: Customer + Payment ─────────────────── -->
                    <div class="col-xl-5">

                        <!-- Customer card -->
                        <div class="card mb-4">
                            <div class="card-header">
                                <h5 class="mb-0"><i class="bi bi-person-circle"></i> Customer Information</h5>
                            </div>
                            <div class="card-body">

                                <!-- Autocomplete name -->
                                <div class="mb-3 position-relative">
                                    <label class="form-label">Customer Name <span style="color:var(--accent-rose)">*</span></label>
                                    <div class="position-relative">
                                        <span style="position:absolute;left:12px;top:50%;transform:translateY(-50%);color:var(--text-muted);pointer-events:none;">
                                            <i class="bi bi-search" style="font-size:0.8rem;"></i>
                                        </span>
                                        <input type="text" class="form-control" name="customer_name" id="customerName"
                                               placeholder="Type to search or enter new..." required autocomplete="off"
                                               style="padding-left:2rem;">
                                        <div id="customerSuggestionsBox"></div>
                                    </div>
                                </div>

                                <div class="mb-3">
                                    <label class="form-label">Email</label>
                                    <input type="email" class="form-control" name="customer_email" id="customerEmail" placeholder="customer@email.com">
                                </div>
                                <div class="mb-3">
                                    <label class="form-label">Phone</label>
                                    <input type="text" class="form-control" name="customer_phone" id="customerPhone" placeholder="09XX-XXX-XXXX">
                                </div>
                                <div class="mb-3">
                                    <label class="form-label">Address</label>
                                    <textarea class="form-control" name="customer_address" id="customerAddress" rows="2" placeholder="Street, City, Province"></textarea>
                                </div>
                            </div>
                        </div>

                        <!-- Payment card -->
                        <div class="card">
                            <div class="card-header">
                                <h5 class="mb-0"><i class="bi bi-credit-card"></i> Payment Details</h5>
                            </div>
                            <div class="card-body">
                                <div class="mb-3">
                                    <label class="form-label">Payment Status</label>
                                    <select class="form-select" name="payment_status">
                                        <option value="pending">🕐 Pending</option>
                                        <option value="paid">✅ Paid</option>
                                        <option value="partial">⏳ Partial</option>
                                    </select>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label">Payment Method</label>
                                    <select class="form-select" name="payment_method">
                                        <option value="">— Select method —</option>
                                        <option value="cash">💵 Cash</option>
                                        <option value="card">💳 Credit / Debit Card</option>
                                        <option value="bank_transfer">🏦 Bank Transfer</option>
                                        <option value="gcash">📱 GCash</option>
                                        <option value="paymaya">📱 PayMaya</option>
                                    </select>
                                </div>
                                <div class="row g-3">
                                    <div class="col-6">
                                        <label class="form-label">Tax Rate (%)</label>
                                        <input type="number" class="form-control" name="tax_rate" id="taxRate" value="0" min="0" max="100" step="0.01">
                                    </div>
                                    <div class="col-6">
                                        <label class="form-label">Discount (admin/manager only)</label>
                                        <input type="number" class="form-control" name="discount" id="discount" value="0" min="0" step="0.01" <?php echo hasRole(['cashier']) ? 'readonly aria-readonly="true"' : ''; ?>>
                                    </div>
                                </div>
                                <div class="mt-3">
                                    <label class="form-label">Notes</label>
                                    <textarea class="form-control" name="notes" rows="2" placeholder="Optional remarks..."></textarea>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- ── RIGHT: Invoice Items ─────────────────────── -->
                    <div class="col-xl-7">
                        <div class="card h-100">
                            <div class="card-header d-flex justify-content-between align-items-center">
                                <h5 class="mb-0"><i class="bi bi-cart3"></i> Invoice Items</h5>
                                <div class="d-flex gap-2">
                                    <button type="button" class="btn btn-info btn-sm" onclick="invoiceScan()" id="openScannerBtn" title="Scan product barcodes with the phone camera">
                                        <i class="bi bi-upc-scan"></i> Scan
                                    </button>
                                    <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#addProductModal">
                                        <i class="bi bi-plus-circle"></i> Add
                                    </button>
                                </div>
                            </div>
                            <div class="card-body">

                                <!-- Item list -->
                                <div id="invoiceItems">
                                    <div class="empty-state" id="emptyState">
                                        <i class="bi bi-cart-x"></i>
                                        <p>No items yet</p>
                                        <small>Click "Add Product" to begin</small>
                                    </div>
                                </div>

                                <!-- Totals panel -->
                                <div id="totalsPanel" style="margin-top:1.5rem;display:none;">
                                    <div class="totals-row"><span>Subtotal</span><span class="amount" id="subtotalDisplay">0.00</span></div>
                                    <div class="totals-row" id="discountRow" style="display:none;"><span>Discount</span><span class="amount" style="color:var(--accent-rose);">−<span id="discountDisplay">0.00</span></span></div>
                                    <div class="totals-row" id="taxRow" style="display:none;"><span>Tax (<span id="taxRateDisplay">0</span>%)</span><span class="amount"><span id="taxDisplay">0.00</span></span></div>
                                    <div class="totals-row total-final"><span>Total</span><span class="amount" id="totalDisplay">0.00</span></div>
                                </div>
                            </div>
                            <div class="card-body pt-0">
                                <button type="submit" class="btn btn-primary w-100" id="submitBtn">
                                    <i class="bi bi-check-circle me-2"></i> Create Invoice
                                </button>
                                <a href="invoices.php" class="btn btn-outline-secondary w-100 mt-2">Cancel</a>
                            </div>
                        </div>
                    </div>
                </div>
            </form>
        </main>
    </div>

    <!-- Add Product Modal -->
    <div class="modal fade" id="addProductModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bi bi-boxes me-2"></i>Select Product</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="position-relative mb-3">
                        <i class="bi bi-search" style="position:absolute;left:12px;top:50%;transform:translateY(-50%);color:var(--text-muted);"></i>
                        <input type="text" class="form-control" id="productSearch" placeholder="Search by name or category..." style="padding-left:2rem;">
                    </div>
                    <div id="productList" style="max-height:440px;overflow-y:auto;display:flex;flex-direction:column;gap:0.5rem;">
                        <?php foreach ($products as $product): ?>
                        <div class="product-item" data-product='<?php echo htmlspecialchars(json_encode($product), ENT_QUOTES); ?>'>
                            <div class="d-flex justify-content-between align-items-center">
                                <div style="flex:1;min-width:0;">
                                    <div style="font-weight:600;color:var(--text-primary);font-size:0.9rem;">
                                        <?php echo htmlspecialchars($product['product_name']); ?>
                                    </div>
                                    <small style="color:var(--text-muted);">
                                        <i class="bi bi-tag me-1"></i><?php echo htmlspecialchars($product['category_name'] ?? 'Uncategorized'); ?>
                                    </small>
                                </div>
                                <div class="d-flex align-items-center gap-3">
                                    <?php echo stockBadge($product['stock_quantity']); ?>
                                    <span style="font-weight:700;color:var(--accent-emerald);min-width:70px;text-align:right;">
                                        $<?php echo number_format($product['price'], 2); ?>
                                    </span>
                                    <button type="button" class="btn btn-primary btn-sm add-product-btn" style="white-space:nowrap;">
                                        <i class="bi bi-plus me-1"></i>Add
                                    </button>
                                </div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <?php include 'includes/chatbot.php'; ?>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="js/chatbot.js"></script>
    <script src="js/ui-enhancements.js"></script>
    <script>
    /* ── Invoice Logic ─────────────────────────────────────────────── */
    let invoiceItems = [];

    /* ── Selling by scanning barcodes with the phone camera (js/scanner.js) ── */
    // The scanner stays open so items can be scanned one after another; each scan adds one unit.
    window.invoiceScan = function () {
        POSScanner.open({
            title: 'Scan items to sell',
            hint: 'Scan each item. Scanning the same item again adds another unit.',
            manualLabel: 'Add',
            onScan(code, ctrl) {
                ctrl.busy(true);
                fetch('api/get_product_by_barcode.php?barcode=' + encodeURIComponent(code), { credentials: 'same-origin', cache: 'no-store' })
                    .then(r => r.json().catch(() => ({ success: false, message: 'The server sent an unexpected reply.' })))
                    .then(data => {
                        ctrl.busy(false);
                        if (data.success && data.product) {
                            const result = processProductAdd(data.product);
                            ctrl.status(result.message, result.ok ? 'success' : 'warning');
                        } else {
                            ctrl.status(data.message || 'Product not found.', data.status === 'archived' ? 'warning' : 'danger');
                        }
                        setTimeout(() => ctrl.resume(), 1200);
                    })
                    .catch(() => {
                        ctrl.busy(false);
                        ctrl.status('Network error. Check the connection and scan again.', 'danger');
                        setTimeout(() => ctrl.resume(), 1200);
                    });
            },
        });
    };

    // Adds one unit of a product to the invoice. Returns {ok, message} for the scanner to show.
    function processProductAdd(product) {
        const stock = parseInt(product.stock_quantity);
        const existing = invoiceItems.find(i => i.product_id == product.id);
        if (existing) {
            if (existing.quantity >= stock) {
                return { ok: false, message: 'Only ' + stock + ' × ' + product.product_name + ' in stock — all are already on this invoice.' };
            }
            existing.quantity++;
            existing.stock = stock;
        } else {
            if (stock <= 0) {
                return { ok: false, message: product.product_name + ' is out of stock.' };
            }
            invoiceItems.push({
                product_id: product.id,
                name: product.product_name,
                price: parseFloat(product.price),
                quantity: 1,
                stock: stock
            });
        }
        renderItems();
        const qty = invoiceItems.find(i => i.product_id == product.id).quantity;
        return { ok: true, message: '✓ ' + product.product_name + ' added (' + qty + ' on invoice).' };
    }

    // Product modal search

    document.getElementById('productSearch').addEventListener('input', function () {
        const q = this.value.toLowerCase();
        document.querySelectorAll('.product-item').forEach(el => {
            el.style.display = el.textContent.toLowerCase().includes(q) ? '' : 'none';
        });
    });

    // Add product to invoice
    document.querySelectorAll('.add-product-btn').forEach(btn => {
        btn.addEventListener('click', function () {
            const p = JSON.parse(this.closest('.product-item').dataset.product);
            const existing = invoiceItems.find(i => i.product_id === p.id);
            if (existing) {
                existing.quantity++;
            } else {
                invoiceItems.push({
                    product_id: p.id,
                    name:  p.product_name,
                    price: parseFloat(p.price),
                    quantity: 1,
                    stock: parseInt(p.stock_quantity)
                });
            }
            renderItems();
            bootstrap.Modal.getInstance(document.getElementById('addProductModal')).hide();
            if (window.POS && typeof window.POS.toast === 'function') {
                window.POS.toast(p.product_name + ' added to invoice', 'success', 2500);
            }
        });
    });

    function renderItems() {
        const container = document.getElementById('invoiceItems');
        const empty     = document.getElementById('emptyState');
        const panel     = document.getElementById('totalsPanel');

        if (invoiceItems.length === 0) {
            container.innerHTML = '';
            container.appendChild(empty);
            panel.style.display = 'none';
            return;
        }

        container.innerHTML = invoiceItems.map((item, idx) => {
            const isLow = item.stock < item.quantity;
            return `
            <div class="invoice-item-row">
                <div class="invoice-item-label">
                    ${String(item.name ?? '').replace(/[&<>"']/g, ch => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch]))}
                    <small>${isLow
                        ? '<span style="color:var(--accent-rose);"><i class="bi bi-exclamation-triangle"></i> low stock</span>'
                        : `<span style="color:var(--text-muted);">Stock: ${item.stock}</span>`}
                    </small>
                </div>
                <div style="color:var(--text-muted);font-size:0.85rem;">${item.price.toFixed(2)}</div>
                <div>
                    <div class="input-group input-group-sm">
                        <button type="button" class="btn btn-outline-secondary" onclick="changeQty(${idx},-1)">−</button>
                        <input type="number" class="form-control text-center" value="${item.quantity}" min="1"
                               onchange="setQty(${idx},this.value)" style="min-width:50px;">
                        <button type="button" class="btn btn-outline-secondary" onclick="changeQty(${idx},1)">+</button>
                    </div>
                </div>
                <div style="font-weight:700;color:var(--accent-emerald);text-align:right;">${(item.price*item.quantity).toFixed(2)}</div>
                <button type="button" class="btn btn-icon" onclick="removeItem(${idx})" title="Remove" style="color:var(--accent-rose);">
                    <i class="bi bi-trash"></i>
                </button>
            </div>`;
        }).join('');

        panel.style.display = '';
        updateTotals();
    }

    function changeQty(idx, d)   { invoiceItems[idx].quantity = Math.max(1, invoiceItems[idx].quantity + d); renderItems(); }
    function setQty(idx, v)      { invoiceItems[idx].quantity = Math.max(1, parseInt(v) || 1); renderItems(); }
    function removeItem(idx)     { invoiceItems.splice(idx, 1); renderItems(); }

    function updateTotals() {
        const sub      = invoiceItems.reduce((s, i) => s + i.price * i.quantity, 0);
        const discount = parseFloat(document.getElementById('discount').value) || 0;
        const taxRate  = parseFloat(document.getElementById('taxRate').value)  || 0;
        const tax      = (sub - discount) * (taxRate / 100);
        const total    = sub - discount + tax;

        document.getElementById('subtotalDisplay').textContent = '' + sub.toFixed(2);
        document.getElementById('discountDisplay').textContent = discount.toFixed(2);
        document.getElementById('taxDisplay').textContent      = tax.toFixed(2);
        document.getElementById('taxRateDisplay').textContent  = taxRate;
        document.getElementById('totalDisplay').textContent    = '' + total.toFixed(2);

        document.getElementById('discountRow').style.display = discount > 0 ? '' : 'none';
        document.getElementById('taxRow').style.display      = taxRate  > 0 ? '' : 'none';
    }

    document.getElementById('taxRate').addEventListener('input', updateTotals);
    document.getElementById('discount').addEventListener('input', updateTotals);

    // Form submit
    document.getElementById('invoiceForm').addEventListener('submit', function (e) {
        if (invoiceItems.length === 0) {
            e.preventDefault();
            if (window.POS && typeof window.POS.toast === 'function') {
                window.POS.toast('Please add at least one product.', 'danger');
            }
            return;
        }
        document.getElementById('itemsData').value = JSON.stringify(invoiceItems);
        const btn = document.getElementById('submitBtn');
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Creating...';
    });

    /* ── Customer Autocomplete ─────────────────────────────────────── */
    const nameInput  = document.getElementById('customerName');
    const emailInput = document.getElementById('customerEmail');
    const phoneInput = document.getElementById('customerPhone');
    const addrInput  = document.getElementById('customerAddress');
    const sugBox     = document.getElementById('customerSuggestionsBox');
    let   sugTimeout = null;

    nameInput.addEventListener('input', function () {
        clearTimeout(sugTimeout);
        const q = this.value.trim();
        if (q.length === 0) { sugBox.style.display = 'none'; return; }
        sugTimeout = setTimeout(() => fetchSuggestions(q), 220);
    });

    function fetchSuggestions(q) {
        fetch('api/get_customers.php?q=' + encodeURIComponent(q))
            .then(r => r.json())
            .then(data => {
                if (!data.length) { sugBox.style.display = 'none'; return; }
                sugBox.innerHTML = data.map(c => `
                    <div class="customer-suggestion" data-customer='${JSON.stringify(c).replace(/'/g,"&#39;")}'>
                        <div class="cust-name">${c.name}</div>
                        <div class="cust-meta">${[c.email, c.phone].filter(Boolean).join(' · ') || 'No contact info'}</div>
                    </div>`).join('');
                sugBox.style.display = 'block';

                sugBox.querySelectorAll('.customer-suggestion').forEach(el => {
                    el.addEventListener('click', function () {
                        const c = JSON.parse(this.dataset.customer);
                        nameInput.value  = c.name    || '';
                        emailInput.value = c.email   || '';
                        phoneInput.value = c.phone   || '';
                        addrInput.value  = c.address || '';
                        sugBox.style.display = 'none';
                        if (window.POS && typeof window.POS.toast === 'function') {
                            window.POS.toast('Customer loaded: ' + c.name, 'info', 2000);
                        }
                    });
                });
            })
            .catch(() => sugBox.style.display = 'none');
    }

    // Close on outside click
    document.addEventListener('click', e => {
        if (!nameInput.contains(e.target) && !sugBox.contains(e.target))
            sugBox.style.display = 'none';
    });
    nameInput.addEventListener('keydown', e => { if (e.key === 'Escape') sugBox.style.display = 'none'; });
    </script>
</body>
</html>
