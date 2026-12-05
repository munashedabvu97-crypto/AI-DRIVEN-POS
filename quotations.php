<?php
/**
 * Quotations: every price offer sent to a customer, with its status and what to do next.
 */
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/session.php';
require_once __DIR__ . '/config/quotations.php';
requireRole(['admin', 'manager', 'cashier']);

$db = (new Database())->getConnection();
$rows = $db->query(
    "SELECT id, quote_number, customer_name, customer_phone, total_amount, status, valid_until, converted_invoice_id, created_at
     FROM quotations
     ORDER BY created_at DESC
     LIMIT 200"
)->fetchAll(PDO::FETCH_ASSOC);
$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$today = date('Y-m-d');
$page_title = 'Quotations — Classic POS';
$badge = ['sent' => 'text-bg-secondary', 'accepted' => 'text-bg-primary', 'declined' => 'text-bg-danger', 'converted' => 'text-bg-success'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php include __DIR__ . '/includes/head.php'; ?>
</head>
<body>
    <?php include __DIR__ . '/includes/navbar.php'; ?>
    <div class="container-fluid">
        <?php include __DIR__ . '/includes/sidebar.php'; ?>
        <main id="mainContent">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
                <h1 class="h3 mb-0"><i class="bi bi-file-earmark-text"></i> Quotations</h1>
                <a class="btn btn-primary btn-sm" href="inventory.php"><i class="bi bi-plus-lg"></i> New quotation</a>
            </div>

            <?php if (!$rows): ?>
                <div class="alert alert-light border">No quotations yet. Create one from the Inventory page with the Quotation button.</div>
            <?php else: ?>
                <div class="card">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead>
                                <tr><th>Number</th><th>Customer</th><th class="text-end">Total</th><th>Valid until</th><th>Status</th><th>Actions</th></tr>
                            </thead>
                            <tbody>
                            <?php foreach ($rows as $q):
                                $expired = $q['status'] === 'sent' && $q['valid_until'] < $today;
                                $statusText = $expired ? 'expired' : $q['status'];
                                $badgeClass = $expired ? 'text-bg-warning' : ($badge[$q['status']] ?? 'text-bg-secondary');
                            ?>
                                <tr>
                                    <td class="fw-semibold"><?php echo $h($q['quote_number']); ?></td>
                                    <td><?php echo $q['customer_name'] !== '' ? $h($q['customer_name']) : '<span class="text-muted">No name</span>'; ?><?php if ($q['customer_phone']): ?><div class="small text-muted"><?php echo $h($q['customer_phone']); ?></div><?php endif; ?></td>
                                    <td class="text-end">$<?php echo number_format((float)$q['total_amount'], 2); ?></td>
                                    <td><?php echo $h(date('j M Y', strtotime($q['valid_until']))); ?></td>
                                    <td><span class="badge <?php echo $badgeClass; ?>"><?php echo $h(ucfirst($statusText)); ?></span></td>
                                    <td class="d-flex flex-wrap gap-1">
                                        <a class="btn btn-sm btn-outline-secondary" href="quotation.php?id=<?php echo (int)$q['id']; ?>">View</a>
                                        <?php if (in_array($q['status'], ['sent', 'accepted'], true) && !$expired): ?>
                                            <a class="btn btn-sm btn-success" href="checkout.php?quote=<?php echo (int)$q['id']; ?>">Convert to sale</a>
                                        <?php elseif ($q['status'] === 'converted' && $q['converted_invoice_id']): ?>
                                            <a class="btn btn-sm btn-outline-success" href="view_invoice.php?id=<?php echo (int)$q['converted_invoice_id']; ?>">View invoice</a>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endif; ?>
        </main>
    </div>
</body>
</html>
