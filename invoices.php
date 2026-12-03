<?php
require_once 'config/database.php';
require_once 'config/session.php';

requireRole(['admin', 'manager', 'cashier']);

$database = new Database();
$db = $database->getConnection();

// Auto-create invoice tables if they don't exist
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
        INDEX idx_payment_status (payment_status),
        INDEX idx_created_at (created_at)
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
        INDEX idx_invoice_id (invoice_id),
        INDEX idx_product_id (product_id)
    )");
} catch (Exception $e) {
    error_log("Invoice tables creation error: " . $e->getMessage());
}

// Handle status update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'mark_paid') {
    if (!hasRole(['admin', 'manager'])) {
        http_response_code(403);
        exit('You are not authorized to change invoice payment status.');
    }

    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        header("Location: invoices.php?error=" . urlencode("Invalid security token. Please try again."));
        exit();
    }
    
    $invoice_id = filter_var($_POST['invoice_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!$invoice_id) {
        header("Location: invoices.php?error=" . urlencode("Select a valid invoice."));
        exit();
    }
    
    try {
        $stmt = $db->prepare("UPDATE invoices SET payment_status = 'paid' WHERE id = ? AND payment_status IN ('pending', 'partial')");
        $stmt->execute([$invoice_id]);
        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException('The invoice is missing or no longer awaiting payment.');
        }
        
        header("Location: invoices.php?success=" . urlencode("Invoice marked as paid successfully"));
        exit();
    } catch (Exception $e) {
        header("Location: invoices.php?error=" . urlencode("Failed to update invoice: " . $e->getMessage()));
        exit();
    }
}

// Permanently delete an invoice and its line items (admin only).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_invoice') {
    if (!isAdmin()) {
        http_response_code(403);
        exit('You are not authorized to delete invoices.');
    }

    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        header("Location: invoices.php?error=" . urlencode("Invalid security token. Please try again."));
        exit();
    }

    $invoice_id = filter_input(INPUT_POST, 'invoice_id', FILTER_VALIDATE_INT);
    if (!$invoice_id || $invoice_id < 1) {
        header("Location: invoices.php?error=" . urlencode("Invalid invoice selected."));
        exit();
    }

    try {
        $db->beginTransaction();
        $stmt = $db->prepare("SELECT invoice_number FROM invoices WHERE id = ? FOR UPDATE");
        $stmt->execute([$invoice_id]);
        $invoice_number = $stmt->fetchColumn();

        if ($invoice_number === false) {
            throw new Exception("Invoice not found.");
        }

        $stmt = $db->prepare("DELETE FROM invoice_items WHERE invoice_id = ?");
        $stmt->execute([$invoice_id]);

        $stmt = $db->prepare("DELETE FROM invoices WHERE id = ?");
        $stmt->execute([$invoice_id]);
        $db->commit();

        logUserActivity('invoice_deleted', "Deleted invoice: " . $invoice_number);
        header("Location: invoices.php?success=" . urlencode("Invoice " . $invoice_number . " deleted successfully."));
        exit();
    } catch (Exception $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        error_log("Invoice deletion error: " . $e->getMessage());
        header("Location: invoices.php?error=" . urlencode("Failed to delete the invoice. Please try again."));
        exit();
    }
}

// Get all invoices
$query = "SELECT i.*, u.username as created_by_name,
          (SELECT COUNT(*) FROM invoice_items WHERE invoice_id = i.id) as item_count
          FROM invoices i
          LEFT JOIN users u ON i.created_by = u.id
          " . (hasRole(['cashier']) ? 'WHERE i.created_by = :user_id ' : '') . "
          ORDER BY i.created_at DESC";
$stmt = $db->prepare($query);
$stmt->execute(hasRole(['cashier']) ? ['user_id' => (int)$_SESSION['user_id']] : []);
$invoices = $stmt->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Invoices - Inventory System</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    <link rel="stylesheet" href="css/style.css">
</head>
<body>
    <?php include 'includes/navbar.php'; ?>
    
    <div class="container-fluid">
        <div class="row">
            <?php include 'includes/sidebar.php'; ?>
            
            <main class="col-md-9 ms-sm-auto col-lg-10 px-md-4">
                <div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
                    <h1 class="h2"><i class="bi bi-receipt"></i> Invoices</h1>
                    <div class="btn-toolbar mb-2 mb-md-0">
                        <!-- Primary: Main action -->
                        <a href="create_invoice.php" class="btn btn-primary">
                            <i class="bi bi-plus-circle me-2"></i> Create Invoice
                        </a>
                    </div>
                </div>

                <?php if (isset($_GET['success'])): ?>
                    <div class="alert alert-success alert-dismissible fade show">
                        <?php echo htmlspecialchars($_GET['success']); ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                    </div>
                <?php endif; ?>
                
                <?php if (isset($_GET['error'])): ?>
                    <div class="alert alert-danger alert-dismissible fade show">
                        <?php echo htmlspecialchars($_GET['error']); ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                    </div>
                <?php endif; ?>

                <div class="card">
                    <div class="card-body">
                        <div class="table-responsive">
                            <table class="table table-hover">
                                <thead>
                                    <tr>
                                        <th>Invoice #</th>
                                        <th>Customer</th>
                                        <th>Items</th>
                                        <th>Total</th>
                                        <th>Status</th>
                                        <th>Date</th>
                                        <th>Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($invoices as $invoice): ?>
                                        <tr>
                                            <td><strong><?php echo htmlspecialchars($invoice['invoice_number']); ?></strong></td>
                                            <td><?php echo htmlspecialchars($invoice['customer_name']); ?></td>
                                            <td><?php echo $invoice['item_count']; ?> items</td>
                                            <td>$<?php echo number_format($invoice['total_amount'], 2); ?></td>
                                            <td>
                                                <?php
                                                $badge_class = [
                                                    'pending' => 'warning',
                                                    'paid' => 'success',
                                                    'partial' => 'info',
                                                    'cancelled' => 'danger'
                                                ];
                                                ?>
                                                <span class="badge bg-<?php echo $badge_class[$invoice['payment_status']]; ?>">
                                                    <?php echo ucfirst($invoice['payment_status']); ?>
                                                </span>
                                            </td>
                                            <td><?php echo date('M d, Y', strtotime($invoice['created_at'])); ?></td>
                                            <td>
                                                <div class="action-buttons">
                                                    <a href="view_invoice.php?id=<?php echo $invoice['id']; ?>" class="btn btn-icon" title="View Invoice">
                                                        <i class="bi bi-eye"></i>
                                                    </a>
                                                    <a href="print_invoice.php?id=<?php echo $invoice['id']; ?>" class="btn btn-icon" target="_blank" title="Print Invoice">
                                                        <i class="bi bi-printer"></i>
                                                    </a>
                                                    <?php if (isAdmin()): ?>
                                                        <form method="POST" class="d-inline" onsubmit="return confirm('Permanently delete this invoice and its line items? Stock quantities and inventory history will not be changed.');">
                                                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(generateCSRFToken()); ?>">
                                                            <input type="hidden" name="action" value="delete_invoice">
                                                            <input type="hidden" name="invoice_id" value="<?php echo (int)$invoice['id']; ?>">
                                                            <button type="submit" class="btn btn-icon btn-danger-hover" title="Delete Invoice" aria-label="Delete invoice <?php echo htmlspecialchars($invoice['invoice_number']); ?>">
                                                                <i class="bi bi-trash"></i>
                                                            </button>
                                                        </form>
                                                    <?php endif; ?>
                                                    <?php if (hasRole(['admin', 'manager']) && ($invoice['payment_status'] === 'pending' || $invoice['payment_status'] === 'partial')): ?>
                                                        <button type="button" class="btn btn-icon" onclick="markAsPaid(<?php echo $invoice['id']; ?>, '<?php echo htmlspecialchars($invoice['invoice_number']); ?>')" title="Mark as Paid">
                                                            <i class="bi bi-check-circle"></i>
                                                        </button>
                                                    <?php endif; ?>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                    <?php if (empty($invoices)): ?>
                                        <tr>
                                            <td colspan="7" class="text-center py-4">
                                                <i class="bi bi-inbox" style="font-size: 3rem; color: #ccc;"></i>
                                                <p class="mt-2">No invoices found. Create your first invoice!</p>
                                            </td>
                                        </tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </main>
        </div>
    </div>

    <?php if (hasRole(['admin', 'manager'])): ?>
    <!-- Mark as Paid Modal -->
    <div class="modal fade" id="markPaidModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <form method="POST" id="markPaidForm">
                    <input type="hidden" name="csrf_token" value="<?php echo generateCSRFToken(); ?>">
                    <input type="hidden" name="action" value="mark_paid">
                    <input type="hidden" name="invoice_id" id="mark_paid_invoice_id">
                    <div class="modal-header">
                        <h5 class="modal-title">
                            <i class="bi bi-check-circle text-success"></i> Mark Invoice as Paid
                        </h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <p>Are you sure you want to mark invoice <strong id="mark_paid_invoice_number"></strong> as paid?</p>
                        <div class="alert alert-info">
                            <i class="bi bi-info-circle"></i> This will update the payment status to "Paid" and cannot be undone.
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">
                            <i class="bi bi-x-lg"></i> Cancel
                        </button>
                        <button type="submit" class="btn btn-success">
                            <i class="bi bi-check-circle"></i> Mark as Paid
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        function markAsPaid(invoiceId, invoiceNumber) {
            document.getElementById('mark_paid_invoice_id').value = invoiceId;
            document.getElementById('mark_paid_invoice_number').textContent = invoiceNumber;
            
            const modal = new bootstrap.Modal(document.getElementById('markPaidModal'));
            modal.show();
        }
    </script>
</body>
</html>
