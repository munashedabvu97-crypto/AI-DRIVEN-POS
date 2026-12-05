<?php
/**
 * One quotation: the printable offer, the WhatsApp message, and the customer's answer.
 */
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/session.php';
require_once __DIR__ . '/config/quotations.php';
requireRole(['admin', 'manager', 'cashier']);

$db = (new Database())->getConnection();
$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$stmt = $db->prepare('SELECT * FROM quotations WHERE id = ?');
$stmt->execute([(int)$id]);
$quote = $id ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
if (!$quote) {
    http_response_code(404);
    exit('Quotation not found.');
}
$itemsStmt = $db->prepare('SELECT product_name, quantity, unit_price, line_total FROM quotation_items WHERE quotation_id = ? ORDER BY id');
$itemsStmt->execute([(int)$id]);
$quote['items'] = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$expired = $quote['status'] === 'sent' && $quote['valid_until'] < date('Y-m-d');
$message = quotationMessage($quote);
$waLink = quotationWhatsAppLink($quote['customer_phone'], $message);
$csrf = generateCSRFToken();
$page_title = 'Quotation ' . $quote['quote_number'] . ' — Classic POS';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php include __DIR__ . '/includes/head.php'; ?>
    <style>
        @media print {
            .no-print, #navbar, .navbar, .sidebar, #sidebar { display: none !important; }
            main { margin: 0 !important; padding: 0 !important; }
            .quote-sheet { box-shadow: none !important; border: 0 !important; }
        }
        .quote-sheet { max-width: 720px; margin: 0 auto; background: #fff; color: #111; border: 1px solid #dee2e6; border-radius: 12px; padding: 2rem; }
        .quote-sheet table td, .quote-sheet table th { padding: .5rem .25rem; }
    </style>
</head>
<body>
    <?php include __DIR__ . '/includes/navbar.php'; ?>
    <div class="container-fluid">
        <?php include __DIR__ . '/includes/sidebar.php'; ?>
        <main id="mainContent">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom no-print">
                <a href="quotations.php" class="small"><i class="bi bi-arrow-left"></i> All quotations</a>
                <div class="d-flex flex-wrap gap-2">
                    <span class="badge fs-6 fw-normal <?php echo $expired ? 'text-bg-warning' : ($quote['status'] === 'converted' ? 'text-bg-success' : 'text-bg-secondary'); ?>"><?php echo $h($expired ? 'Expired' : ucfirst($quote['status'])); ?></span>
                    <button type="button" class="btn btn-outline-secondary btn-sm" onclick="window.print()"><i class="bi bi-printer"></i> Print</button>
                    <a class="btn btn-success btn-sm" href="<?php echo $h($waLink); ?>" target="_blank" rel="noopener noreferrer"><i class="bi bi-whatsapp"></i> Send on WhatsApp</a>
                    <?php if (in_array($quote['status'], ['sent', 'accepted'], true) && !$expired): ?>
                        <a class="btn btn-primary btn-sm" href="checkout.php?quote=<?php echo (int)$quote['id']; ?>"><i class="bi bi-cart-check"></i> Convert to sale</a>
                    <?php endif; ?>
                </div>
            </div>

            <div id="quoteStatus" class="alert alert-danger no-print" role="alert" hidden></div>

            <div class="quote-sheet">
                <div class="d-flex flex-wrap justify-content-between gap-3 mb-4">
                    <div>
                        <div class="fw-bold fs-4">Classic POS</div>
                        <div class="small text-muted">Quotation</div>
                    </div>
                    <div class="text-end">
                        <div class="fw-semibold"><?php echo $h($quote['quote_number']); ?></div>
                        <div class="small">Date: <?php echo $h(date('j M Y', strtotime($quote['created_at']))); ?></div>
                        <div class="small">Valid until: <?php echo $h(date('j M Y', strtotime($quote['valid_until']))); ?></div>
                    </div>
                </div>

                <div class="mb-3">
                    <div class="small text-muted">Prepared for</div>
                    <div class="fw-semibold"><?php echo $quote['customer_name'] !== '' ? $h($quote['customer_name']) : 'Customer'; ?></div>
                    <?php if ($quote['customer_phone']): ?><div class="small"><?php echo $h($quote['customer_phone']); ?></div><?php endif; ?>
                </div>

                <table class="table table-sm mb-3">
                    <thead><tr><th>Item</th><th class="text-end">Qty</th><th class="text-end">Unit price</th><th class="text-end">Amount</th></tr></thead>
                    <tbody>
                    <?php foreach ($quote['items'] as $item): ?>
                        <tr>
                            <td><?php echo $h($item['product_name']); ?></td>
                            <td class="text-end"><?php echo (int)$item['quantity']; ?></td>
                            <td class="text-end">$<?php echo number_format((float)$item['unit_price'], 2); ?></td>
                            <td class="text-end">$<?php echo number_format((float)$item['line_total'], 2); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <tr><th colspan="3" class="text-end">Total</th><th class="text-end fs-5">$<?php echo number_format((float)$quote['total_amount'], 2); ?></th></tr>
                    </tfoot>
                </table>

                <p class="small mb-1">Prices are valid until <?php echo $h(date('j M Y', strtotime($quote['valid_until']))); ?>. Stock is reserved only when the quotation is accepted and converted into a sale.</p>
                <p class="small text-muted mb-0">Payment and delivery details are agreed when you accept.</p>
            </div>

            <div class="card mt-4 no-print">
                <div class="card-body">
                    <h2 class="h6">WhatsApp message</h2>
                    <pre class="small bg-light p-3 rounded mb-3" style="white-space: pre-wrap;"><?php echo $h($message); ?></pre>
                    <?php if (in_array($quote['status'], ['sent'], true) && !$expired): ?>
                        <div class="d-flex flex-wrap gap-2">
                            <button type="button" class="btn btn-outline-success btn-sm" data-status="accepted">Customer accepted</button>
                            <button type="button" class="btn btn-outline-danger btn-sm" data-status="declined">Customer declined</button>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </main>
    </div>

    <script>
    document.querySelectorAll('[data-status]').forEach((button) => {
        button.addEventListener('click', async () => {
            const box = document.getElementById('quoteStatus');
            box.hidden = true;
            try {
                const response = await fetch('api/quotations.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': <?php echo json_encode($csrf); ?> },
                    body: JSON.stringify({ action: 'set_status', id: <?php echo (int)$quote['id']; ?>, status: button.dataset.status })
                });
                const data = await response.json();
                if (!data.success) throw new Error(data.message || 'The status could not be saved.');
                location.reload();
            } catch (error) {
                box.textContent = error.message;
                box.hidden = false;
            }
        });
    });
    </script>
</body>
</html>
