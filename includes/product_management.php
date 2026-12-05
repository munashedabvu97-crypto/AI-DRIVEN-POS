<?php
/**
 * Product management — the single place where product records are created, changed or removed.
 * Used by database.php (the Database section). The Products and Categories panels are read-only.
 *
 * Safeguards kept from the original Products page:
 *  - every change is CSRF-protected, rate-limited and uses prepared statements;
 *  - stock quantities only change through adjustProductStock(), so stock history is always recorded;
 *  - "archive" hides a product from sale and keeps all of its history (it can be restored);
 *  - "delete_permanently" is refused for any product linked to sales, invoices, stock movements,
 *    reservations or transfers (productHasHistory) — those can only be archived.
 */

require_once __DIR__ . '/../config/inventory.php';
require_once __DIR__ . '/../config/barcode.php';

/**
 * Refuses a barcode another product already has, including the same number written with more or
 * fewer leading zeros (a 12-digit box scan of a product stored as a 14-digit GTIN).
 */
function assertBarcodeAvailable(PDO $db, ?string $barcode, ?int $productId = null): void
{
    if ($barcode === null) {
        return;
    }
    $other = posFindProductByBarcode($db, $barcode, $productId);
    if ($other) {
        throw new InvalidArgumentException('Barcode ' . $barcode . ' already belongs to "' . $other['product_name'] . '"'
            . ((int)$other['is_active'] === 1 ? '' : ' (archived — restore it instead of adding it again)') . '.');
    }
}

/** Only administrators may change product records. */
function canManageProducts(): bool
{
    return function_exists('isAdmin') && isAdmin();
}

/**
 * Validate the Add/Edit product form. (Moved unchanged from products.php, plus description
 * and "new category" support.)
 */
function validateProductForm(array $input, PDO $db, bool $isUpdate = false): array
{
    $name = trim(is_string($input['product_name'] ?? null) ? $input['product_name'] : '');
    $nameLength = function_exists('mb_strlen') ? mb_strlen($name, 'UTF-8') : strlen($name);
    if ($name === '' || $nameLength > 200) {
        throw new InvalidArgumentException('Enter a product name of 1 to 200 characters.');
    }

    $description = trim(is_string($input['description'] ?? null) ? $input['description'] : '');
    if ((function_exists('mb_strlen') ? mb_strlen($description, 'UTF-8') : strlen($description)) > 2000) {
        throw new InvalidArgumentException('The description must be 2,000 characters or fewer.');
    }

    $priceValues = [];
    foreach (['cost_price' => 'Cost price', 'price' => 'Selling price'] as $field => $label) {
        $raw = $input[$field] ?? null;
        if (!is_string($raw) && !is_int($raw) && !is_float($raw)) {
            throw new InvalidArgumentException($label . ' is required.');
        }
        $raw = trim((string)$raw);
        if (!preg_match('/^\d{1,8}(?:\.\d{1,2})?$/', $raw)) {
            throw new InvalidArgumentException($label . ' must be a non-negative amount with up to two decimal places.');
        }
        $priceValues[$field] = $raw;
    }

    $integerValues = [];
    $integerFields = $isUpdate
        ? ['reorder_level' => 'Reorder level']
        : ['stock_quantity' => 'Opening stock', 'reorder_level' => 'Reorder level'];
    foreach ($integerFields as $field => $label) {
        $raw = $input[$field] ?? null;
        if (!is_string($raw) && !is_int($raw)) {
            throw new InvalidArgumentException($label . ' is required.');
        }
        $raw = (string)$raw;
        if (!preg_match('/^(0|[1-9][0-9]*)$/', $raw)) {
            throw new InvalidArgumentException($label . ' must be a whole number of zero or more.');
        }
        $value = filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 10000000]]);
        if ($value === false) {
            throw new InvalidArgumentException($label . ' is outside the supported range.');
        }
        $integerValues[$field] = $value;
    }

    $selectedIds = [];
    foreach (['category_id' => ['categories', 'category'], 'supplier_id' => ['suppliers', 'supplier']] as $field => [$table, $label]) {
        $raw = trim(is_string($input[$field] ?? null) ? $input[$field] : '');
        if ($raw === '') {
            $selectedIds[$field] = null;
            continue;
        }
        $id = filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            throw new InvalidArgumentException('Select a valid ' . $label . '.');
        }
        $stmt = $db->prepare('SELECT 1 FROM ' . $table . ' WHERE id = ?');
        $stmt->execute([$id]);
        if (!$stmt->fetchColumn()) {
            throw new InvalidArgumentException('The selected ' . $label . ' no longer exists. Refresh the page and try again.');
        }
        $selectedIds[$field] = $id;
    }

    // Typing a new category name assigns that category (created if it does not exist yet).
    $newCategory = trim(preg_replace('/\s+/u', ' ', is_string($input['new_category_name'] ?? null) ? $input['new_category_name'] : ''));
    if ($newCategory !== '' && (function_exists('mb_strlen') ? mb_strlen($newCategory, 'UTF-8') : strlen($newCategory)) > 100) {
        throw new InvalidArgumentException('A category name must be 100 characters or fewer.');
    }

    $barcode = trim(is_string($input['barcode'] ?? null) ? $input['barcode'] : '');
    if (strlen($barcode) > 100) {
        throw new InvalidArgumentException('Barcode must be 100 characters or fewer.');
    }

    return [
        'product_name' => $name,
        'description' => $description === '' ? null : $description,
        'category_id' => $selectedIds['category_id'],
        'new_category_name' => $newCategory,
        'supplier_id' => $selectedIds['supplier_id'],
        'price' => $priceValues['price'],
        'cost_price' => $priceValues['cost_price'],
        'stock_quantity' => $integerValues['stock_quantity'] ?? null,
        'reorder_level' => $integerValues['reorder_level'],
        'barcode' => $barcode === '' ? null : $barcode,
    ];
}

/**
 * Category for a product: a typed new name wins over the dropdown. An existing category with the
 * same name (ignoring case/spaces) is reused, so duplicate category names are never created.
 */
function resolveProductCategoryId(PDO $db, array $productInput): ?int
{
    $name = $productInput['new_category_name'] ?? '';
    if ($name === '') {
        return $productInput['category_id'];
    }
    $stmt = $db->prepare('SELECT id FROM categories WHERE LOWER(TRIM(name)) = LOWER(TRIM(?)) ORDER BY id LIMIT 1');
    $stmt->execute([$name]);
    $id = $stmt->fetchColumn();
    if ($id) {
        return (int)$id;
    }
    $db->prepare('INSERT INTO categories (name) VALUES (?)')->execute([$name]);
    return (int)$db->lastInsertId();
}

/** Where to go after an action: the Product Details page, or the Database list with its filters kept. */
function productReturnUrl(): string
{
    $id = filter_var($_POST['product_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (($_POST['return_to'] ?? '') === 'detail' && $id) {
        return 'product_detail.php?id=' . $id . '&';
    }
    parse_str(is_string($_POST['return_query'] ?? null) ? $_POST['return_query'] : '', $state);
    $keep = [];
    if (isset($state['q']) && is_string($state['q'])) {
        $keep['q'] = mb_substr($state['q'], 0, 100);
    }
    if (isset($state['category']) && is_string($state['category']) && preg_match('/^(\d+|none)$/', $state['category'])) {
        $keep['category'] = $state['category'];
    }
    if (isset($state['status']) && in_array($state['status'], ['active', 'archived'], true)) {
        $keep['status'] = $state['status'];
    }
    if (isset($state['page']) && ctype_digit((string)$state['page']) && (int)$state['page'] > 1) {
        $keep['page'] = (int)$state['page'];
    }
    return 'database.php?' . ($keep ? http_build_query($keep) . '&' : '');
}

/** Store an uploaded product image, or null when no file was chosen. */
function productUploadedImage(FileHandler $fileHandler): ?string
{
    if (!isset($_FILES['image']) || $_FILES['image']['error'] === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ($_FILES['image']['error'] !== UPLOAD_ERR_OK) {
        $messages = [
            UPLOAD_ERR_INI_SIZE => 'File is too large (exceeds server limit)',
            UPLOAD_ERR_FORM_SIZE => 'File is too large (exceeds form limit)',
            UPLOAD_ERR_PARTIAL => 'File was only partially uploaded',
            UPLOAD_ERR_NO_TMP_DIR => 'Missing temporary folder',
            UPLOAD_ERR_CANT_WRITE => 'Failed to write file to disk',
            UPLOAD_ERR_EXTENSION => 'File upload stopped by extension',
        ];
        throw new RuntimeException('Image upload error: ' . ($messages[$_FILES['image']['error']] ?? 'Unknown upload error'));
    }
    try {
        return $fileHandler->uploadImage($_FILES['image'], 'product_');
    } catch (Exception $e) {
        throw new RuntimeException('Image upload failed: ' . $e->getMessage());
    }
}

/** Write an entry to the existing user activity log (audit trail). */
function productAuditLog(PDO $db, int $userId, string $action, string $details): void
{
    $db->prepare(
        'INSERT INTO user_activity_log (user_id, action, details, ip_address, user_agent) VALUES (?, ?, ?, ?, ?)'
    )->execute([
        $userId, $action, $details,
        $_SERVER['REMOTE_ADDR'] ?? 'unknown',
        substr((string)($_SERVER['HTTP_USER_AGENT'] ?? 'unknown'), 0, 255),
    ]);
}

/**
 * Which of the given products have history (sales, invoices, stock movements, reservations, transfers…)
 * and therefore may only be archived, never deleted. One query per linked table, for a whole page at once.
 * Uses the same linked-table list as productHasHistory().
 * @return array<int,bool> product id => true when it has history
 */
function productsWithHistory(PDO $db, array $productIds): array
{
    $ids = array_values(array_unique(array_map('intval', $productIds)));
    if (!$ids) {
        return [];
    }
    $tables = ['sale_items', 'sales', 'invoice_items', 'inventory_logs', 'purchase_order_items', 'reservations',
        'stock_transfer_items', 'product_locations', 'reorder_rules', 'forecast_data', 'forecast_data_advanced'];
    $fk = [];
    foreach (dbForeignKeysTo($db, 'products', 'id') as [$fkTable, $fkColumn]) {
        if ($fkColumn === 'product_id') {
            $fk[] = $fkTable;
        }
    }
    $tables = array_unique(array_merge($tables, $fk));
    $existing = $db->query("SELECT TABLE_NAME FROM information_schema.COLUMNS
                            WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'product_id'")->fetchAll(PDO::FETCH_COLUMN);
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $found = [];
    foreach (array_intersect($tables, $existing) as $table) {
        if (!preg_match('/^[A-Za-z0-9_]+$/', $table)) {
            continue;
        }
        $stmt = $db->prepare("SELECT DISTINCT product_id FROM `$table` WHERE product_id IN ($placeholders)");
        $stmt->execute($ids);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $pid) {
            $found[(int)$pid] = true;
        }
    }
    return $found;
}

function productIdFromPost(): int
{
    $id = filter_var($_POST['product_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!$id) {
        throw new InvalidArgumentException('Invalid product ID.');
    }
    return (int)$id;
}

/**
 * Handle one product-management POST and redirect. Callers must have checked the user is signed in;
 * this function enforces CSRF, the administrator role and the rate limit itself.
 */
function handleProductManagementPost(PDO $db, FileHandler $fileHandler, RateLimiter $rateLimiter): void
{
    $pendingUploadedImage = null;
    try {
        if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
            throw new RuntimeException('Your security token has expired. Refresh the page and try again.');
        }
        if (!canManageProducts()) {
            throw new RuntimeException('Only administrators can change products.');
        }
        if (!$rateLimiter->checkLimit('product_action', 30, 60)) {
            throw new RuntimeException('Too many product changes in a short time. Wait a minute and try again.');
        }
        $userId = (int)$_SESSION['user_id'];
        $action = (string)($_POST['action'] ?? '');

        switch ($action) {
            case 'add': {
                $input = validateProductForm($_POST, $db);
                if ($input['barcode'] === null) {
                    $input['barcode'] = generateUniqueBarcode($db);
                }
                assertBarcodeAvailable($db, $input['barcode']);
                $pendingUploadedImage = productUploadedImage($fileHandler);

                $db->beginTransaction();
                $categoryId = resolveProductCategoryId($db, $input);
                $db->prepare(
                    'INSERT INTO products (product_name, description, category_id, supplier_id, price, cost_price, stock_quantity, reorder_level, barcode, image)
                     VALUES (?, ?, ?, ?, ?, ?, 0, ?, ?, ?)'
                )->execute([
                    $input['product_name'], $input['description'], $categoryId, $input['supplier_id'],
                    $input['price'], $input['cost_price'], $input['reorder_level'], $input['barcode'], $pendingUploadedImage,
                ]);
                $productId = (int)$db->lastInsertId();
                // QR details used by the QR Codes page and the product label.
                $db->prepare('UPDATE products SET qr_code = ?, qr_data = ? WHERE id = ?')->execute([
                    'qr_product_' . $productId . '.png',
                    json_encode(['type' => 'product', 'id' => $productId, 'name' => $input['product_name'], 'barcode' => $input['barcode'], 'created_at' => date('c')]),
                    $productId,
                ]);
                // Opening stock goes through the stock ledger so it appears in Stock History.
                if ((int)$input['stock_quantity'] > 0) {
                    adjustProductStock($db, $productId, 'stock_in', (int)$input['stock_quantity'], $userId, 'Opening stock (new product)');
                }
                $db->commit();
                $pendingUploadedImage = null;
                logUserActivity('product_added', 'Added new product: ' . $input['product_name']);
                header('Location: ' . productReturnUrl() . 'success=' . urlencode('Product "' . $input['product_name'] . '" added. Barcode: ' . $input['barcode']));
                exit();
            }

            case 'update': {
                $productId = productIdFromPost();
                $input = validateProductForm($_POST, $db, true);
                assertBarcodeAvailable($db, $input['barcode'], $productId);
                $stmt = $db->prepare('SELECT image FROM products WHERE id = ?');
                $stmt->execute([$productId]);
                $current = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$current) {
                    throw new RuntimeException('Product not found.');
                }
                $removeImage = ($_POST['remove_image'] ?? '') === '1';
                $pendingUploadedImage = productUploadedImage($fileHandler);
                if ($removeImage && $pendingUploadedImage !== null) {
                    throw new InvalidArgumentException('Choose either a replacement image or remove the current image, not both.');
                }
                $imagePath = $pendingUploadedImage ?? ($removeImage ? null : $current['image']);

                $db->beginTransaction();
                $categoryId = resolveProductCategoryId($db, $input);
                $db->prepare(
                    'UPDATE products SET product_name = ?, description = ?, category_id = ?, supplier_id = ?, price = ?, cost_price = ?,
                            reorder_level = ?, barcode = ?, image = ? WHERE id = ?'
                )->execute([
                    $input['product_name'], $input['description'], $categoryId, $input['supplier_id'], $input['price'],
                    $input['cost_price'], $input['reorder_level'], $input['barcode'], $imagePath, $productId,
                ]);

                // Optional new stock quantity typed in the edit form: saved as a stock correction so the
                // change (old -> new, who, when) is recorded in Stock History like every other movement.
                $stockNote = '';
                $rawTarget = trim((string)($_POST['stock_quantity_target'] ?? ''));
                if ($rawTarget !== '') {
                    if (!preg_match('/^(0|[1-9][0-9]{0,7})$/', $rawTarget)) {
                        throw new InvalidArgumentException('Stock quantity must be a whole number of zero or more.');
                    }
                    $stmt = $db->prepare('SELECT stock_quantity, is_active FROM products WHERE id = ? FOR UPDATE');
                    $stmt->execute([$productId]);
                    $now = $stmt->fetch(PDO::FETCH_ASSOC);
                    if ((int)$now['stock_quantity'] !== (int)$rawTarget) {
                        if ((int)$now['is_active'] !== 1) {
                            throw new InvalidArgumentException('Restore this archived product before changing its stock quantity.');
                        }
                        $token = $_POST['request_token'] ?? '';
                        $token = is_string($token) && preg_match('/^[a-f0-9]{64}$/', $token) ? hash('sha256', $token . ':' . $productId) : null;
                        $moved = adjustProductStock($db, $productId, 'correction', (int)$rawTarget, $userId, 'Stock quantity edited in Database section', $token);
                        if (empty($moved['duplicate'])) {
                            $stockNote = ' Stock changed from ' . $moved['stock_before'] . ' to ' . $moved['stock_after'] . ' (recorded in Stock History).';
                        }
                    }
                }
                $db->commit();
                if (($pendingUploadedImage !== null || $removeImage) && !empty($current['image'])) {
                    $fileHandler->deleteFile($current['image']);
                }
                $pendingUploadedImage = null;
                logUserActivity('product_updated', 'Updated product: ' . $input['product_name'] . $stockNote);
                header('Location: ' . productReturnUrl() . 'success=' . urlencode('Product "' . $input['product_name'] . '" updated.' . $stockNote));
                exit();
            }

            case 'adjust_stock': {
                $productId = productIdFromPost();
                $type = $_POST['adjust_type'] ?? '';
                $map = ['add' => 'stock_in', 'remove' => 'stock_out', 'set' => 'correction'];
                if (!isset($map[$type])) {
                    throw new InvalidArgumentException('Choose whether to add, remove or set the stock quantity.');
                }
                $rawQty = (string)($_POST['quantity'] ?? '');
                if (!preg_match('/^(0|[1-9][0-9]{0,7})$/', $rawQty) || ($type !== 'set' && (int)$rawQty < 1)) {
                    throw new InvalidArgumentException($type === 'set' ? 'Enter the new stock quantity (0 or more).' : 'Enter a quantity of 1 or more.');
                }
                $notes = trim(is_string($_POST['notes'] ?? null) ? $_POST['notes'] : '');
                if (strlen($notes) > 500) {
                    throw new InvalidArgumentException('Stock notes must be 500 characters or fewer.');
                }
                $token = $_POST['request_token'] ?? '';
                if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/', $token)) {
                    throw new InvalidArgumentException('Invalid stock submission. Refresh the page and try again.');
                }
                $db->beginTransaction();
                $result = adjustProductStock($db, $productId, $map[$type], (int)$rawQty, $userId,
                    'Database section' . ($notes !== '' ? ': ' . $notes : ''), $token);
                $db->commit();
                if (!empty($result['duplicate'])) {
                    $message = 'This stock change was already saved; it was not applied twice.';
                } else {
                    logUserActivity('stock_adjusted', 'Stock for product ID ' . $productId . ': ' . $result['stock_before'] . ' -> ' . $result['stock_after']);
                    $message = 'Stock for "' . $result['product_name'] . '" changed from ' . $result['stock_before'] . ' to ' . $result['stock_after'] . '.';
                }
                header('Location: ' . productReturnUrl() . 'success=' . urlencode($message));
                exit();
            }

            case 'archive': {
                // Hide from sale; every record (sales, invoices, stock history) stays intact and it can be restored.
                $productId = productIdFromPost();
                $stmt = $db->prepare('SELECT product_name FROM products WHERE id = ?');
                $stmt->execute([$productId]);
                $name = $stmt->fetchColumn();
                if ($name === false) {
                    throw new RuntimeException('Product not found.');
                }
                $stmt = $db->prepare('UPDATE products SET is_active = 0 WHERE id = ? AND is_active = 1');
                $stmt->execute([$productId]);
                if ($stmt->rowCount() !== 1) {
                    throw new RuntimeException('"' . $name . '" is already archived.');
                }
                productAuditLog($db, $userId, 'product_archived', 'Archived product: ' . $name);
                header('Location: ' . productReturnUrl() . 'success=' . urlencode('"' . $name . '" archived. It is hidden from sales, and all its history is kept. You can restore it at any time.'));
                exit();
            }

            case 'delete_permanently': {
                // Only allowed for products with no sales, invoice, stock, reservation or other history.
                $productId = productIdFromPost();
                $db->beginTransaction();
                $stmt = $db->prepare('SELECT product_name, image FROM products WHERE id = ? FOR UPDATE');
                $stmt->execute([$productId]);
                $product = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$product) {
                    throw new RuntimeException('Product not found. It may already have been deleted.');
                }
                if (productHasHistory($db, $productId)) {
                    throw new RuntimeException('"' . $product['product_name'] . '" is linked to invoices, sales or stock records, so it cannot be deleted. Archive it instead; its history stays intact.');
                }
                $db->prepare('DELETE FROM products WHERE id = ?')->execute([$productId]);
                productAuditLog($db, $userId, 'product_deleted', 'Permanently deleted product: ' . $product['product_name']);
                $db->commit();
                if (!empty($product['image'])) {
                    $fileHandler->deleteFile($product['image']);
                }
                $_POST['return_to'] = '';
                header('Location: ' . productReturnUrl() . 'success=' . urlencode('"' . $product['product_name'] . '" was permanently deleted.'));
                exit();
            }

            case 'purge_permanently': {
                // Permanent deletion of ONE archived product, including its sales/purchase/stock history.
                // The admin must type the product's exact name, which is checked here, not only in the browser.
                $productId = productIdFromPost();
                $typed = trim(is_string($_POST['confirm_name'] ?? null) ? $_POST['confirm_name'] : '');
                $stmt = $db->prepare('SELECT product_name FROM products WHERE id = ?');
                $stmt->execute([$productId]);
                $name = $stmt->fetchColumn();
                if ($name === false) {
                    throw new RuntimeException('Product not found. It may already have been deleted.');
                }
                if ($typed !== $name) {
                    throw new InvalidArgumentException('The name did not match. Type "' . $name . '" exactly to delete it.');
                }
                $db->beginTransaction();
                $result = purgeArchivedProduct($db, $productId, productBackupDir());
                productAuditLog($db, $userId, 'product_purged', 'Permanently deleted archived product "' . $name . '" (ID ' . $productId . ')'
                    . '. Backup: ' . basename($result['backup_file']) . '. History unlinked: ' . json_encode($result['history_unlinked']));
                $db->commit();
                if (!empty($result['image'])) {
                    $fileHandler->deleteFile($result['image']);
                }
                header('Location: ' . productReturnUrl() . 'success=' . urlencode('"' . $name . '" was permanently deleted. A backup was saved in the backups folder.'));
                exit();
            }

            case 'purge_bulk':
            case 'purge_all_archived': {
                // Permanent deletion of several archived products at once: all succeed or none do.
                // purge_all_archived takes every archived product, whatever page or filter is showing.
                if (trim((string)($_POST['confirm_text'] ?? '')) !== 'DELETE') {
                    throw new InvalidArgumentException('Type DELETE in the box to confirm permanent deletion.');
                }
                if ($action === 'purge_all_archived') {
                    $ids = array_map('intval', $db->query('SELECT id FROM products WHERE is_active = 0 ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
                    if (!$ids) {
                        throw new InvalidArgumentException('There are no archived products to delete.');
                    }
                } else {
                    $ids = validatePostedProductIds($_POST['product_ids'] ?? null);
                }
                $db->beginTransaction();
                $images = [];
                $names = [];
                foreach ($ids as $id) {
                    $result = purgeArchivedProduct($db, $id, productBackupDir());
                    $names[] = $result['product_name'];
                    if (!empty($result['image'])) {
                        $images[] = $result['image'];
                    }
                }
                productAuditLog($db, $userId, 'product_purged_bulk', count($ids) . ' archived product(s) permanently deleted: ' . implode(', ', $names));
                $db->commit();
                foreach ($images as $image) {
                    $fileHandler->deleteFile($image);
                }
                header('Location: ' . productReturnUrl() . 'success=' . urlencode(count($ids) . ' archived product(s) permanently deleted. Backups were saved in the backups folder.'));
                exit();
            }

            case 'restore': {
                $productId = productIdFromPost();
                $stmt = $db->prepare('UPDATE products SET is_active = 1 WHERE id = ? AND is_active = 0');
                $stmt->execute([$productId]);
                if ($stmt->rowCount() !== 1) {
                    throw new RuntimeException('The archived product could not be restored.');
                }
                logUserActivity('product_restored', 'Restored archived product ID: ' . $productId);
                header('Location: ' . productReturnUrl() . 'success=' . urlencode('Product restored. It is active again and can be sold.'));
                exit();
            }

            case 'bulk_restore': {
                $ids = validatePostedProductIds($_POST['product_ids'] ?? null);
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                $stmt = $db->prepare("UPDATE products SET is_active = 1 WHERE is_active = 0 AND id IN ($placeholders)");
                $stmt->execute($ids);
                logUserActivity('product_restored', 'Restored archived product IDs: ' . implode(',', $ids));
                header('Location: ' . productReturnUrl() . 'success=' . urlencode($stmt->rowCount() . ' product(s) restored.'));
                exit();
            }
        }
        throw new InvalidArgumentException('Unknown product action.');
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        if ($pendingUploadedImage !== null) {
            $fileHandler->deleteFile($pendingUploadedImage);
        }
        error_log('Product management error: ' . $e->getMessage());
        $message = $e->getMessage();
        if ($e instanceof PDOException) {
            // 23000 = MySQL/MariaDB duplicate key, 23505 = PostgreSQL unique violation
            $message = (in_array((string)$e->getCode(), ['23000', '23505'], true) && stripos($e->getMessage(), 'barcode') !== false)
                ? 'That barcode is already assigned to another product. Enter a unique barcode or press Generate.'
                : 'The database could not save this change. Please try again.';
        }
        header('Location: ' . productReturnUrl() . 'error=' . urlencode($message));
        exit();
    }
}
