<?php
require_once 'config/database.php';
require_once 'config/session.php';
require_once 'config/inventory.php';

requireRole(['admin', 'manager']);

$db = (new Database())->getConnection();
$isAdministrator = isAdmin();

$allowedActions = ['stock_in', 'stock_out', 'correction'];
$action = $_GET['action'] ?? '';
if (!is_string($action) || !in_array($action, $allowedActions, true)) {
    $action = '';
}

$where = [];
$params = [];
if ($action !== '') {
    $where[] = 'il.action = ?';
    $params[] = $action;
}

$from = $_GET['from'] ?? '';
if (is_string($from) && $from !== '' && DateTime::createFromFormat('!Y-m-d', $from) !== false) {
    $where[] = 'il.created_at >= ?';
    $params[] = $from . ' 00:00:00';
} else {
    $from = '';
}

$to = $_GET['to'] ?? '';
if (is_string($to) && $to !== '' && DateTime::createFromFormat('!Y-m-d', $to) !== false) {
    $where[] = 'il.created_at < DATE_ADD(?, INTERVAL 1 DAY)';
    $params[] = $to . ' 00:00:00';
} else {
    $to = '';
}

$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
$postAction = $_POST['action'] ?? '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($postAction, ['delete_selected', 'delete_all_matching'], true)) {
    if (!$isAdministrator) {
        http_response_code(403);
        exit('Only administrators can delete stock adjustment history.');
    }

    $redirectFilters = [];
    foreach (['action', 'from', 'to'] as $filter) {
        if (isset($_GET[$filter]) && is_string($_GET[$filter])) {
            $redirectFilters[$filter] = $_GET[$filter];
        }
    }
    $redirectUrl = 'stock_adjustment_history.php';
    if ($redirectFilters) {
        $redirectUrl .= '?' . http_build_query($redirectFilters);
    }

    $csrfToken = $_POST['csrf_token'] ?? '';
    if (!is_string($csrfToken) || !verifyCSRFToken($csrfToken)) {
        $_SESSION['history_error'] = 'Security token expired. Refresh the page and try again.';
        header('Location: ' . $redirectUrl);
        exit();
    }

    try {
        $db->beginTransaction();
        $unregisteredTokens = (int)$db->query(
            'SELECT COUNT(*)
             FROM inventory_logs il
             LEFT JOIN inventory_request_tokens token_registry
               ON token_registry.request_token = il.request_token
             WHERE il.request_token IS NOT NULL
               AND token_registry.request_token IS NULL'
        )->fetchColumn();
        if ($unregisteredTokens > 0) {
            throw new RuntimeException('History cannot be deleted until the stock request-token migration has preserved existing tokens.');
        }

        if ($postAction === 'delete_all_matching') {
            if (($_POST['confirm_delete_all'] ?? '') !== 'DELETE ALL') {
                throw new InvalidArgumentException('Type DELETE ALL in the confirmation prompt to remove all matching history entries.');
            }

            $stmt = $db->prepare('SELECT il.id FROM inventory_logs il' . $whereSql . ' FOR UPDATE');
            $stmt->execute($params);
            $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
            if (!$ids) {
                throw new RuntimeException('There are no matching history entries to delete.');
            }

            $delete = $db->prepare('DELETE il FROM inventory_logs il' . $whereSql);
            $delete->execute($params);
            $deletedCount = $delete->rowCount();
            $idChunks = array_chunk($ids, 500);
            foreach ($idChunks as $index => $chunk) {
                $details = 'Bulk deleted stock adjustment history entries (' . ($index + 1) . '/' . count($idChunks)
                    . ', ' . $deletedCount . ' total). IDs: ' . implode(',', $chunk);
                $db->prepare(
                    'INSERT INTO user_activity_log (user_id, action, details, ip_address, user_agent)
                     VALUES (?, ?, ?, ?, ?)'
                )->execute([
                    (int)$_SESSION['user_id'],
                    'delete_stock_history',
                    $details,
                    $_SERVER['REMOTE_ADDR'] ?? 'unknown',
                    $_SERVER['HTTP_USER_AGENT'] ?? 'unknown',
                ]);
            }
        } else {
            $ids = validatePostedInventoryLogIds($_POST['log_ids'] ?? '');
            $placeholders = implode(',', array_fill(0, count($ids), '?'));

            $stmt = $db->prepare(
                "SELECT id FROM inventory_logs WHERE id IN ($placeholders) FOR UPDATE"
            );
            $stmt->execute($ids);
            $foundIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
            sort($foundIds);
            $expectedIds = $ids;
            sort($expectedIds);
            if ($foundIds !== $expectedIds) {
                throw new RuntimeException('One or more selected history entries no longer exist. Refresh the page and try again.');
            }

            $db->prepare("DELETE FROM inventory_logs WHERE id IN ($placeholders)")->execute($ids);
            $details = 'Deleted stock adjustment history entries: ' . implode(',', $ids);
            $db->prepare(
                'INSERT INTO user_activity_log (user_id, action, details, ip_address, user_agent)
                 VALUES (?, ?, ?, ?, ?)'
            )->execute([
                (int)$_SESSION['user_id'],
                'delete_stock_history',
                $details,
                $_SERVER['REMOTE_ADDR'] ?? 'unknown',
                $_SERVER['HTTP_USER_AGENT'] ?? 'unknown',
            ]);
        }
        $db->commit();

        $deletedCount = $deletedCount ?? count($ids);
        $_SESSION['history_success'] = $deletedCount . ' stock history entr' . ($deletedCount === 1 ? 'y was' : 'ies were')
            . ' deleted. Product stock quantities were not changed.';
    } catch (Throwable $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        if ($exception instanceof PDOException) {
            error_log('Stock history deletion failed: ' . $exception->getMessage());
            $_SESSION['history_error'] = 'The selected history entries could not be deleted. No stock quantities were changed.';
        } elseif ($exception instanceof InvalidArgumentException || $exception instanceof RuntimeException) {
            $_SESSION['history_error'] = $exception->getMessage();
        } else {
            error_log('Stock history deletion failed: ' . $exception->getMessage());
            $_SESSION['history_error'] = 'The selected history entries could not be deleted. No stock quantities were changed.';
        }
    }

    header('Location: ' . $redirectUrl);
    exit();
}

$successMessage = $_SESSION['history_success'] ?? '';
$errorMessage = $_SESSION['history_error'] ?? '';
unset($_SESSION['history_success'], $_SESSION['history_error']);

$sql = 'SELECT il.id, il.action, il.quantity, il.stock_before, il.stock_after, il.notes, il.created_at,
               p.product_name, u.username
        FROM inventory_logs il
        LEFT JOIN products p ON p.id = il.product_id
        LEFT JOIN users u ON u.id = il.user_id';
$sql .= $whereSql;
$sql .= ' ORDER BY il.created_at DESC, il.id DESC LIMIT 500';
$stmt = $db->prepare($sql);
$stmt->execute($params);
$entries = $stmt->fetchAll(PDO::FETCH_ASSOC);
$countStmt = $db->prepare('SELECT COUNT(*) FROM inventory_logs il' . $whereSql);
$countStmt->execute($params);
$matchingCount = (int)$countStmt->fetchColumn();

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php
    $page_title = 'Stock Adjustment History — Classic POS';
    include 'includes/head.php';
    ?>
</head>
<body>
    <?php include 'includes/navbar.php'; ?>
    <div class="container-fluid">
        <?php include 'includes/sidebar.php'; ?>
        <main id="mainContent">
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
                <div>
                    <h1 class="h2"><i class="bi bi-clock-history me-2"></i>Stock Adjustment History</h1>
                    <p class="text-muted mb-0">Stock additions, removals, and corrections (latest 500 records).</p>
                </div>
                <a class="btn btn-outline-secondary" href="inventory.php">Back to Inventory</a>
            </div>

            <?php if ($successMessage !== ''): ?>
                <div class="alert alert-success" role="status"><?php echo htmlspecialchars($successMessage); ?></div>
            <?php endif; ?>
            <?php if ($errorMessage !== ''): ?>
                <div class="alert alert-danger" role="alert"><?php echo htmlspecialchars($errorMessage); ?></div>
            <?php endif; ?>

            <form method="GET" class="card card-body mb-3">
                <div class="row g-2 align-items-end">
                    <div class="col-12 col-md-3">
                        <label class="form-label" for="filter-action">Movement</label>
                        <select class="form-select" id="filter-action" name="action">
                            <option value="">All movements</option>
                            <?php foreach ($allowedActions as $option): ?>
                                <option value="<?php echo htmlspecialchars($option); ?>" <?php echo $action === $option ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars(ucwords(str_replace('_', ' ', $option))); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-6 col-md-3">
                        <label class="form-label" for="filter-from">From</label>
                        <input class="form-control" type="date" id="filter-from" name="from" value="<?php echo htmlspecialchars($from); ?>">
                    </div>
                    <div class="col-6 col-md-3">
                        <label class="form-label" for="filter-to">To</label>
                        <input class="form-control" type="date" id="filter-to" name="to" value="<?php echo htmlspecialchars($to); ?>">
                    </div>
                    <div class="col-12 col-md-3 d-flex gap-2">
                        <button class="btn btn-primary" type="submit">Filter</button>
                        <a class="btn btn-outline-secondary" href="stock_adjustment_history.php">Clear</a>
                    </div>
                </div>
            </form>

            <form method="POST" id="history-delete-form">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(generateCSRFToken()); ?>">
                <input type="hidden" name="log_ids" id="selected-log-ids">
                <input type="hidden" name="confirm_delete_all" id="confirm-delete-all">
                <div class="card">
                    <?php if ($isAdministrator): ?>
                        <div class="card-body border-bottom">
                            <div class="d-flex flex-wrap align-items-center gap-2">
                                <button class="btn btn-outline-danger" type="submit" name="action" value="delete_selected" id="delete-selected-logs" disabled>
                                    <i class="bi bi-trash me-1"></i>Delete selected history
                                </button>
                                <button class="btn btn-danger" type="submit" name="action" value="delete_all_matching" id="delete-all-logs" <?php echo $matchingCount === 0 ? 'disabled' : ''; ?>>
                                    <i class="bi bi-trash3 me-1"></i>Delete all matching logs (<?php echo $matchingCount; ?>)
                                </button>
                                <span class="small text-muted">All matching records: <?php echo $matchingCount; ?>. Clear filters to include every inventory log. Product stock is never changed.</span>
                            </div>
                            <?php if ($matchingCount > count($entries)): ?>
                                <div class="small text-muted mt-2">The table displays the latest 500 matching records; “Delete all matching logs” includes all <?php echo $matchingCount; ?> records.</div>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                <div class="table-responsive">
                    <table class="table table-hover mb-0">
                        <thead>
                            <tr>
                                <?php if ($isAdministrator): ?>
                                    <th><input class="form-check-input" type="checkbox" id="select-all-logs" aria-label="Select all displayed history"></th>
                                <?php endif; ?>
                                <th>Date</th>
                                <th>Product</th>
                                <th>Movement</th>
                                <th>Quantity</th>
                                <th>Before</th>
                                <th>After</th>
                                <th>User</th>
                                <th>Source / Notes</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (!$entries): ?>
                                <tr><td colspan="<?php echo $isAdministrator ? 9 : 8; ?>" class="text-center py-4 text-muted">No stock adjustments match these filters.</td></tr>
                            <?php endif; ?>
                            <?php foreach ($entries as $entry): ?>
                                <tr>
                                    <?php if ($isAdministrator): ?>
                                        <td><input class="form-check-input history-log-checkbox" type="checkbox" value="<?php echo (int)$entry['id']; ?>" aria-label="Select history entry <?php echo (int)$entry['id']; ?>"></td>
                                    <?php endif; ?>
                                    <td><?php echo htmlspecialchars(date('Y-m-d H:i', strtotime($entry['created_at']))); ?></td>
                                    <td><?php echo htmlspecialchars($entry['product_name'] ?? 'Product no longer available'); ?></td>
                                    <td><?php echo htmlspecialchars(ucwords(str_replace('_', ' ', $entry['action']))); ?></td>
                                    <td><?php echo (int)$entry['quantity']; ?></td>
                                    <td><?php echo $entry['stock_before'] === null ? '—' : (int)$entry['stock_before']; ?></td>
                                    <td><?php echo $entry['stock_after'] === null ? '—' : (int)$entry['stock_after']; ?></td>
                                    <td><?php echo htmlspecialchars($entry['username'] ?? 'System'); ?></td>
                                    <td><?php echo htmlspecialchars($entry['notes'] ?? ''); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                </div>
            </form>
        </main>
    </div>
    <?php if ($isAdministrator): ?>
        <script>
            (() => {
                const form = document.getElementById('history-delete-form');
                const checkboxes = Array.from(document.querySelectorAll('.history-log-checkbox'));
                const selectAll = document.getElementById('select-all-logs');
                const deleteButton = document.getElementById('delete-selected-logs');
                const selectedIds = document.getElementById('selected-log-ids');
                const deleteAllButton = document.getElementById('delete-all-logs');
                const confirmDeleteAll = document.getElementById('confirm-delete-all');

                const updateSelection = () => {
                    const checked = checkboxes.filter((checkbox) => checkbox.checked);
                    selectedIds.value = checked.map((checkbox) => checkbox.value).join(',');
                    deleteButton.disabled = checked.length === 0;
                    deleteButton.textContent = checked.length
                        ? `Delete selected history (${checked.length})`
                        : 'Delete selected history';
                    selectAll.checked = checkboxes.length > 0 && checked.length === checkboxes.length;
                    selectAll.indeterminate = checked.length > 0 && checked.length < checkboxes.length;
                };

                checkboxes.forEach((checkbox) => checkbox.addEventListener('change', updateSelection));
                selectAll.addEventListener('change', () => {
                    checkboxes.forEach((checkbox) => { checkbox.checked = selectAll.checked; });
                    updateSelection();
                });
                form.addEventListener('submit', (event) => {
                    if (event.submitter === deleteAllButton) {
                        const confirmation = window.prompt(
                            `This will permanently delete all ${<?php echo $matchingCount; ?>} matching stock history entries. Product stock will not change.\n\nType DELETE ALL to continue:`
                        );
                        if (confirmation !== 'DELETE ALL') {
                            event.preventDefault();
                            return;
                        }
                        confirmDeleteAll.value = confirmation;
                        return;
                    }

                    updateSelection();
                    if (!selectedIds.value || !window.confirm('Delete the selected stock history entries? Product stock will not change.')) {
                        event.preventDefault();
                    }
                });
            })();
        </script>
    <?php endif; ?>
</body>
</html>
