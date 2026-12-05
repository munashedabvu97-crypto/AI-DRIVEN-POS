<?php
/**
 * Manage Sales (administrators only): tick sales and delete them after a confirmation pop-up.
 * A permanent read-only copy of every deleted sale is kept (deleted_sales_archive).
 * Sold items can be returned to stock; each return is written to the stock history.
 */
require_once 'config/database.php';
require_once 'config/session.php';
require_once 'config/inventory.php';
require_once 'ai/revenue_reset_security.php';
requireRole(['admin']);

$db = (new Database())->getConnection();
rrsEnsureTables($db);
$db->exec("CREATE TABLE IF NOT EXISTS deleted_sales_archive (
    id INT AUTO_INCREMENT PRIMARY KEY,
    source ENUM('invoice','till') NOT NULL,
    original_id INT NOT NULL,
    reference VARCHAR(60) NULL,
    customer_name VARCHAR(255) NULL,
    amount DECIMAL(14,2) NULL,
    sold_at DATETIME NULL,
    snapshot LONGTEXT NOT NULL,
    stock_returned TINYINT(1) NOT NULL DEFAULT 0,
    reason VARCHAR(500) NOT NULL,
    deleted_by INT NULL,
    deleted_by_name VARCHAR(50) NULL,
    ip_address VARCHAR(45) NULL,
    deleted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX (deleted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$flash = $_SESSION['sm_flash'] ?? null;
unset($_SESSION['sm_flash']);
$back = function (string $type, string $msg) {
    $_SESSION['sm_flash'] = [$type, $msg];
    header('Location: sales_manager.php');
    exit;
};

/** Columns elsewhere in the database that point at a table (other than its own item table). */
function smReferences(PDO $db, string $table, array $skipTables): array
{
    $st = $db->prepare("SELECT k.TABLE_NAME AS tbl, k.COLUMN_NAME AS col, c.COLUMN_TYPE AS coltype, c.IS_NULLABLE AS nullable
        FROM information_schema.KEY_COLUMN_USAGE k
        JOIN information_schema.COLUMNS c ON c.TABLE_SCHEMA = k.TABLE_SCHEMA AND c.TABLE_NAME = k.TABLE_NAME AND c.COLUMN_NAME = k.COLUMN_NAME
        WHERE k.TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME = ?");
    $st->execute([$table]);
    return array_values(array_filter($st->fetchAll(PDO::FETCH_ASSOC), fn($r) =>
        !in_array($r['tbl'], $skipTables, true) && preg_match('/^[A-Za-z0-9_]+$/', $r['tbl'] . $r['col'])));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_sales') {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        $back('danger', 'Your session expired. Try again.');
    }
    $picked = [];
    foreach ((array)($_POST['sales'] ?? []) as $v) {
        if (is_string($v) && preg_match('/^(invoice|till):(\d+)$/', $v, $m)) {
            $picked[$m[1] . ':' . $m[2]] = [$m[1], (int)$m[2]];
        }
    }
    $reason = trim(is_string($_POST['reason'] ?? null) ? $_POST['reason'] : '');
    $returnStock = !empty($_POST['return_stock']);
    if (!$picked) {
        $back('danger', 'Tick at least one sale.');
    }
    if (count($picked) > 200) {
        $back('danger', 'Delete at most 200 sales at a time.');
    }
    $reason = mb_substr($reason, 0, 500);
    if ($reason === '') {
        $reason = 'No reason given';
    }

    // Make anything else that points at invoices / sales nullable (schema changes run outside transactions)
    $refs = ['invoice' => smReferences($db, 'invoices', ['invoice_items']), 'till' => smReferences($db, 'sales', ['sale_items'])];
    foreach ($refs as $list) {
        foreach ($list as $r) {
            if ($r['nullable'] === 'NO') {
                $db->exec("ALTER TABLE `{$r['tbl']}` MODIFY `{$r['col']}` {$r['coltype']} NULL");
            }
        }
    }

    $me = $db->prepare('SELECT username FROM users WHERE id = ?');
    $me->execute([$_SESSION['user_id']]);
    $myName = $me->fetchColumn() ?: null;
    $ip = substr($_SERVER['REMOTE_ADDR'] ?? '', 0, 45);
    $deleted = 0; $total = 0.0; $skippedStock = []; $errors = [];

    foreach ($picked as [$type, $id]) {
        try {
            $db->beginTransaction();
            if ($type === 'invoice') {
                $q = $db->prepare('SELECT * FROM invoices WHERE id = ? FOR UPDATE');
                $q->execute([$id]);
                $sale = $q->fetch(PDO::FETCH_ASSOC);
                if (!$sale) { throw new RuntimeException("Invoice #$id no longer exists."); }
                $q = $db->prepare('SELECT * FROM invoice_items WHERE invoice_id = ?');
                $q->execute([$id]);
                $items = $q->fetchAll(PDO::FETCH_ASSOC);
                $ref = 'Invoice ' . $sale['invoice_number'];
                $amount = (float)$sale['total_amount'];
                $stockLines = $sale['payment_status'] === 'cancelled' ? [] : $items;
            } else {
                $q = $db->prepare('SELECT * FROM sales WHERE id = ? FOR UPDATE');
                $q->execute([$id]);
                $sale = $q->fetch(PDO::FETCH_ASSOC);
                if (!$sale) { throw new RuntimeException("Till sale #$id no longer exists."); }
                $q = $db->prepare('SELECT * FROM sale_items WHERE sale_id = ?');
                $q->execute([$id]);
                $items = $q->fetchAll(PDO::FETCH_ASSOC);
                if (!$items && (int)$sale['product_id'] > 0) {
                    $items = [['product_id' => $sale['product_id'], 'quantity' => $sale['quantity'], 'total_price' => $sale['total_price']]];
                }
                $ref = 'Sale #' . $id;
                $amount = (float)$sale['total_price'];
                $stockLines = $items;
            }

            $returned = false;
            if ($returnStock) {
                foreach ($stockLines as $line) {
                    $pid = (int)($line['product_id'] ?? 0); $qty = (int)($line['quantity'] ?? 0);
                    if ($pid < 1 || $qty < 1) { continue; }
                    try {
                        $db->exec('SAVEPOINT sm_line');
                        adjustProductStock($db, $pid, 'stock_in', $qty, (int)$_SESSION['user_id'], "Returned to stock: {$ref} deleted");
                        $db->exec('RELEASE SAVEPOINT sm_line');
                        $returned = true;
                    } catch (Throwable $e) {
                        $db->exec('ROLLBACK TO SAVEPOINT sm_line');
                        $skippedStock[] = ($line['product_name'] ?? "product #$pid") . " ($ref)";
                    }
                }
            }

            $db->prepare('INSERT INTO deleted_sales_archive (source, original_id, reference, customer_name, amount, sold_at, snapshot, stock_returned, reason, deleted_by, deleted_by_name, ip_address)
                          VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
               ->execute([$type, $id, $ref, $sale['customer_name'] ?? null, $amount, $sale['created_at'] ?? null,
                          json_encode(['sale' => $sale, 'items' => $items], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                          $returned ? 1 : 0, $reason, $_SESSION['user_id'], $myName, $ip]);

            foreach ($refs[$type] as $r) {
                $db->prepare("UPDATE `{$r['tbl']}` SET `{$r['col']}` = NULL WHERE `{$r['col']}` = ?")->execute([$id]);
            }
            if ($type === 'invoice') {
                try { $db->prepare('UPDATE quotations SET converted_invoice_id = NULL WHERE converted_invoice_id = ?')->execute([$id]); } catch (PDOException $e) {}
                $db->prepare('DELETE FROM invoice_items WHERE invoice_id = ?')->execute([$id]);
                $db->prepare('DELETE FROM invoices WHERE id = ?')->execute([$id]);
            } else {
                $db->prepare('DELETE FROM sale_items WHERE sale_id = ?')->execute([$id]);
                $db->prepare('DELETE FROM sales WHERE id = ?')->execute([$id]);
            }
            $db->commit();
            $deleted++; $total += $amount;
        } catch (Throwable $e) {
            if ($db->inTransaction()) { $db->rollBack(); }
            $errors[] = $e->getMessage();
        }
    }

    if ($deleted) {
        rrsAudit($db, 'sale_deleted', "Deleted {$deleted} sale(s). Reason: {$reason}", $total);
        logUserActivity('sales_deleted', "Deleted {$deleted} sale(s) worth " . number_format($total, 2) . ". Reason: {$reason}");
    }
    $msg = $deleted
        ? "Deleted {$deleted} sale" . ($deleted === 1 ? '' : 's') . ' worth $' . number_format($total, 2) . '.'
          . ($returnStock ? ' Sold items were returned to stock.' : ' Stock was not changed.')
          . ' A full copy is kept under "Deleted sales".'
        : 'No sales were deleted.';
    if ($skippedStock) { $msg .= ' Not returned to stock (product archived or missing): ' . implode(', ', array_slice($skippedStock, 0, 10)) . '.'; }
    if ($errors) { $msg .= ' Problems: ' . implode(' ', array_slice($errors, 0, 5)); }
    $back($deleted && !$errors ? 'success' : 'warning', $msg);
}

// ── List ──
$perPage = 50;
$page = max(1, (int)($_GET['page'] ?? 1));
$type = in_array($_GET['type'] ?? '', ['invoice', 'till'], true) ? $_GET['type'] : '';
$parts = [];
if ($type !== 'till') {
    $parts[] = "SELECT CONVERT('invoice' USING utf8mb4) COLLATE utf8mb4_general_ci AS source, i.id, CONVERT(i.invoice_number USING utf8mb4) COLLATE utf8mb4_general_ci AS reference,
                       CONVERT(i.customer_name USING utf8mb4) COLLATE utf8mb4_general_ci AS customer_name, CONVERT(i.payment_status USING utf8mb4) COLLATE utf8mb4_general_ci AS status,
                       i.total_amount AS amount, i.created_at,
                       (SELECT COALESCE(SUM(quantity), 0) FROM invoice_items WHERE invoice_id = i.id) AS items
                FROM invoices i";
}
if ($type !== 'invoice') {
    $parts[] = "SELECT CONVERT('till' USING utf8mb4) COLLATE utf8mb4_general_ci, s.id, CONVERT(CONCAT('Sale #', s.id) USING utf8mb4) COLLATE utf8mb4_general_ci,
                       CONVERT(s.customer_name USING utf8mb4) COLLATE utf8mb4_general_ci, CONVERT('paid' USING utf8mb4) COLLATE utf8mb4_general_ci, s.total_price, s.created_at,
                       CASE WHEN s.product_id <> 0 THEN s.quantity ELSE (SELECT COALESCE(SUM(quantity), 0) FROM sale_items WHERE sale_id = s.id) END
                FROM sales s";
}
$union = implode(' UNION ALL ', $parts);
$totalRows = (int)$db->query("SELECT COUNT(*) FROM ($union) x")->fetchColumn();
$pages = max(1, (int)ceil($totalRows / $perPage));
$page = min($page, $pages);
$st = $db->prepare("SELECT * FROM ($union) x ORDER BY created_at DESC, id DESC LIMIT ? OFFSET ?");
$st->bindValue(1, $perPage, PDO::PARAM_INT);
$st->bindValue(2, ($page - 1) * $perPage, PDO::PARAM_INT);
$st->execute();
$rows = $st->fetchAll(PDO::FETCH_ASSOC);
$archive = $db->query('SELECT reference, customer_name, amount, sold_at, stock_returned, reason, deleted_by_name, ip_address, deleted_at
                       FROM deleted_sales_archive ORDER BY id DESC LIMIT 100')->fetchAll(PDO::FETCH_ASSOC);
$page_title = 'Manage Sales — Classic POS';
$extra_head = '<style>
  #smTable td, #smTable th { vertical-align: middle; }
  #smBar { position: sticky; top: 70px; z-index: 5; background: var(--bg-card, #fff); }
</style>';
?>
<!DOCTYPE html>
<html lang="en">
<head><?php include 'includes/head.php'; ?></head>
<body>
<?php include 'includes/navbar.php'; ?>
<div class="container-fluid">
    <div class="sidebar-overlay"></div>
    <?php include 'includes/sidebar.php'; ?>
    <main>
        <div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
            <div>
                <h1 class="h2 mb-0"><i class="bi bi-receipt-cutoff"></i> Manage Sales</h1>
                <div class="text-muted small">Tick the sales you want to delete. A full copy of each deleted sale is kept under "Deleted sales".</div>
            </div>
            <div class="btn-group">
                <a class="btn btn-sm btn-outline-secondary <?php echo $type === '' ? 'active' : ''; ?>" href="sales_manager.php">All</a>
                <a class="btn btn-sm btn-outline-secondary <?php echo $type === 'till' ? 'active' : ''; ?>" href="sales_manager.php?type=till">Till sales</a>
                <a class="btn btn-sm btn-outline-secondary <?php echo $type === 'invoice' ? 'active' : ''; ?>" href="sales_manager.php?type=invoice">Invoices</a>
            </div>
        </div>

        <?php if ($flash): ?>
            <div class="alert alert-<?php echo $h($flash[0]); ?>"><?php echo $h($flash[1]); ?></div>
        <?php endif; ?>
        <form method="POST" id="smForm" autocomplete="off">
            <input type="hidden" name="csrf_token" value="<?php echo $h(generateCSRFToken()); ?>">
            <input type="hidden" name="action" value="delete_sales">

            <div class="card mb-3" id="smBar">
                <div class="card-body py-2 d-flex flex-wrap align-items-center gap-2">
                    <strong><span id="smCount">0</span> selected</strong>
                    <span class="text-muted small">· total <span id="smSum">$0.00</span></span>
                    <button type="button" class="btn btn-sm btn-outline-secondary" id="smClear">Clear selection</button>
                    <button type="button" class="btn btn-sm btn-danger ms-auto" id="smOpen" disabled>
                        <i class="bi bi-trash"></i> Delete selected
                    </button>
                </div>
                <div class="card-body border-top" id="smPanel" hidden>
                    <h2 class="h6 text-danger"><i class="bi bi-trash"></i> Confirm deletion</h2>
                    <div class="row g-2">
                        <div class="col-md-8"><label class="form-label small" for="smReason">Reason <span class="text-muted">(optional)</span></label>
                            <input type="text" class="form-control" id="smReason" name="reason" maxlength="500" placeholder="Optional — you can leave this empty"></div>
                        <div class="col-12 form-check ms-2">
                            <input class="form-check-input" type="checkbox" name="return_stock" value="1" id="smReturn" checked>
                            <label class="form-check-label small" for="smReturn">Return the sold items to stock (recorded in stock history)</label>
                        </div>
                        <div class="col-12 d-flex gap-2">
                            <button type="submit" class="btn btn-danger btn-sm"><i class="bi bi-trash"></i> Delete <span id="smCount2">0</span> sale(s)</button>
                            <button type="button" class="btn btn-secondary btn-sm" id="smCancel">Cancel</button>
                        </div>
                    </div>
                </div>
            </div>

            <div class="card mb-4">
                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table table-hover" id="smTable">
                            <thead><tr>
                                <th style="width:42px"><input type="checkbox" class="form-check-input" id="smAll" title="Select all on this page"></th>
                                <th>Sale</th><th>Customer</th><th>Items</th><th>Status</th><th>Date</th><th class="text-end">Total</th>
                            </tr></thead>
                            <tbody>
                            <?php if (!$rows): ?>
                                <tr><td colspan="7" class="text-center text-muted py-4">No sales recorded.</td></tr>
                            <?php endif; ?>
                            <?php foreach ($rows as $r): $isInv = $r['source'] === 'invoice'; ?>
                                <tr>
                                    <td><input type="checkbox" class="form-check-input sm-check" name="sales[]"
                                               value="<?php echo $h($r['source'] . ':' . (int)$r['id']); ?>" data-amount="<?php echo (float)$r['amount']; ?>"></td>
                                    <td><strong><?php echo $h($isInv ? 'Invoice ' . $r['reference'] : $r['reference']); ?></strong>
                                        <br><small class="text-muted text-uppercase"><?php echo $isInv ? 'Invoice' : 'Till sale'; ?></small></td>
                                    <td><?php echo $h(($r['customer_name'] ?? '') !== '' ? $r['customer_name'] : 'Walk-in'); ?></td>
                                    <td><?php echo (int)$r['items']; ?></td>
                                    <td><span class="badge <?php echo $r['status'] === 'paid' ? 'bg-success' : ($r['status'] === 'cancelled' ? 'bg-secondary' : 'bg-warning text-dark'); ?>"><?php echo $h(ucfirst($r['status'])); ?></span></td>
                                    <td><small><?php echo $h(date('M d, Y H:i', strtotime($r['created_at']))); ?></small></td>
                                    <td class="text-end fw-semibold">$<?php echo number_format((float)$r['amount'], 2); ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php if ($pages > 1): ?>
                        <nav><ul class="pagination pagination-sm mb-0">
                            <?php for ($p = 1; $p <= $pages; $p++): ?>
                                <li class="page-item <?php echo $p === $page ? 'active' : ''; ?>">
                                    <a class="page-link" href="?<?php echo $h(http_build_query(array_filter(['type' => $type, 'page' => $p]))); ?>"><?php echo $p; ?></a></li>
                            <?php endfor; ?>
                        </ul></nav>
                    <?php endif; ?>
                </div>
            </div>
        </form>

        <div class="card mb-4">
            <div class="card-header"><i class="bi bi-archive"></i> Deleted sales <small class="text-muted">(permanent record — cannot be cleared from the system)</small></div>
            <div class="card-body">
                <div class="table-responsive"><table class="table table-sm mb-0">
                    <thead><tr><th>Deleted</th><th>Sale</th><th>Customer</th><th class="text-end">Amount</th><th>Sold on</th><th>Stock returned</th><th>By</th><th>Reason</th></tr></thead>
                    <tbody>
                    <?php if (!$archive): ?><tr><td colspan="8" class="text-muted">No sales have been deleted.</td></tr><?php endif; ?>
                    <?php foreach ($archive as $a): ?>
                        <tr>
                            <td><small><?php echo $h($a['deleted_at']); ?></small></td>
                            <td><?php echo $h($a['reference']); ?></td>
                            <td><?php echo $h($a['customer_name'] ?: 'Walk-in'); ?></td>
                            <td class="text-end">$<?php echo number_format((float)$a['amount'], 2); ?></td>
                            <td><small><?php echo $h($a['sold_at']); ?></small></td>
                            <td><?php echo $a['stock_returned'] ? 'Yes' : 'No'; ?></td>
                            <td><?php echo $h($a['deleted_by_name'] ?? '—'); ?><br><small class="text-muted"><?php echo $h($a['ip_address']); ?></small></td>
                            <td><?php echo $h($a['reason']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table></div>
            </div>
        </div>
    </main>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
(function () {
    const boxes = () => Array.from(document.querySelectorAll('.sm-check'));
    const all = document.getElementById('smAll');
    function refresh() {
        const ticked = boxes().filter(b => b.checked);
        const sum = ticked.reduce((t, b) => t + Number(b.dataset.amount || 0), 0);
        document.getElementById('smCount').textContent = ticked.length;
        document.getElementById('smCount2').textContent = ticked.length;
        document.getElementById('smSum').textContent = '$' + sum.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        document.getElementById('smOpen').disabled = ticked.length === 0;
        if (all) {
            all.checked = ticked.length > 0 && ticked.length === boxes().length;
            all.indeterminate = ticked.length > 0 && ticked.length < boxes().length;
        }
        if (!ticked.length) document.getElementById('smPanel').hidden = true;
        boxes().forEach(b => b.closest('tr').classList.toggle('table-danger', b.checked));
    }
    all && all.addEventListener('change', () => { boxes().forEach(b => b.checked = all.checked); refresh(); });
    boxes().forEach(b => b.addEventListener('change', refresh));
    document.getElementById('smClear').addEventListener('click', () => { boxes().forEach(b => b.checked = false); refresh(); });
    document.getElementById('smOpen').addEventListener('click', () => { document.getElementById('smPanel').hidden = false; });
    document.getElementById('smCancel').addEventListener('click', () => { document.getElementById('smPanel').hidden = true; });
    document.getElementById('smForm').addEventListener('submit', e => {
        const n = boxes().filter(b => b.checked).length;
        if (!n || !confirm('Delete ' + n + ' sale(s)? A copy is kept in "Deleted sales", but the sales will no longer count in your totals.')) e.preventDefault();
    });
    refresh();
})();
</script>
</body>
</html>
