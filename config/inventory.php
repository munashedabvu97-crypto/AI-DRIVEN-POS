<?php
function productHasHistory(PDO $db, int $productId): bool
{
    $references = [
        ['sale_items', 'product_id'],
        ['sales', 'product_id'],
        ['invoice_items', 'product_id'],
        ['inventory_logs', 'product_id'],
        ['purchase_order_items', 'product_id'],
        ['reservations', 'product_id'],
        ['stock_transfer_items', 'product_id'],
        ['product_locations', 'product_id'],
        ['reorder_rules', 'product_id'],
        ['forecast_data', 'product_id'],
        ['forecast_data_advanced', 'product_id'],
    ];

    $columnExists = $db->prepare(
        'SELECT 1 FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
    );
    $existingReferences = [];
    foreach ($references as [$table, $column]) {
        $columnExists->execute([$table, $column]);
        if ($columnExists->fetchColumn()) {
            $existingReferences[$table . '.' . $column] = [$table, $column];
        }
    }

    $foreignKeys = $db->prepare(
        'SELECT TABLE_NAME, COLUMN_NAME
         FROM information_schema.KEY_COLUMN_USAGE
         WHERE TABLE_SCHEMA = DATABASE()
           AND REFERENCED_TABLE_NAME = ?
           AND REFERENCED_COLUMN_NAME = ?'
    );
    $foreignKeys->execute(['products', 'id']);
    foreach ($foreignKeys->fetchAll(PDO::FETCH_ASSOC) as $foreignKey) {
        $table = $foreignKey['TABLE_NAME'];
        $column = $foreignKey['COLUMN_NAME'];
        if (preg_match('/^[A-Za-z0-9_]+$/', $table) && preg_match('/^[A-Za-z0-9_]+$/', $column)) {
            $existingReferences[$table . '.' . $column] = [$table, $column];
        }
    }

    foreach ($existingReferences as [$table, $column]) {
        $stmt = $db->prepare("SELECT 1 FROM `$table` WHERE `$column` = ? LIMIT 1");
        $stmt->execute([$productId]);
        if ($stmt->fetchColumn()) {
            return true;
        }
    }

    return false;
}

function archiveOrDeleteProduct(PDO $db, int $productId): array
{
    if (!$db->inTransaction()) {
        throw new LogicException('Product removal must run inside a database transaction.');
    }
    if ($productId < 1) {
        throw new InvalidArgumentException('Invalid product ID.');
    }

    $stmt = $db->prepare('SELECT product_name, image, is_active FROM products WHERE id = ? FOR UPDATE');
    $stmt->execute([$productId]);
    $product = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$product) {
        throw new RuntimeException('A selected product no longer exists.');
    }

    if (productHasHistory($db, $productId)) {
        $db->prepare('UPDATE products SET is_active = 0 WHERE id = ?')->execute([$productId]);
        return [
            'product_name' => $product['product_name'],
            'image' => $product['image'],
            'archived' => true,
        ];
    }

    $db->prepare('DELETE FROM products WHERE id = ?')->execute([$productId]);
    return [
        'product_name' => $product['product_name'],
        'image' => $product['image'],
        'archived' => false,
    ];
}

function validatePostedProductIds($rawIds, int $maximum = 100): array
{
    if (!is_string($rawIds) || $rawIds === '') {
        throw new InvalidArgumentException('Select at least one product.');
    }

    $parts = explode(',', $rawIds);
    if (count($parts) > $maximum) {
        throw new InvalidArgumentException('Select no more than ' . $maximum . ' products at a time.');
    }

    $ids = [];
    foreach ($parts as $part) {
        if (!preg_match('/^[1-9][0-9]*$/', $part)) {
            throw new InvalidArgumentException('The selected product list contains an invalid ID.');
        }
        $id = filter_var($part, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false || in_array($id, $ids, true)) {
            throw new InvalidArgumentException('The selected product list contains an invalid or duplicate ID.');
        }
        $ids[] = $id;
    }

    return $ids;
}

function validatePostedInventoryLogIds($rawIds, int $maximum = 500): array
{
    if (!is_string($rawIds) || $rawIds === '') {
        throw new InvalidArgumentException('Select at least one stock history entry.');
    }

    $parts = explode(',', $rawIds);
    if (count($parts) > $maximum) {
        throw new InvalidArgumentException('Select no more than ' . $maximum . ' stock history entries at a time.');
    }

    $ids = [];
    foreach ($parts as $part) {
        if (!preg_match('/^[1-9][0-9]*$/', $part)) {
            throw new InvalidArgumentException('The selected history list contains an invalid ID.');
        }
        $id = filter_var($part, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false || in_array($id, $ids, true)) {
            throw new InvalidArgumentException('The selected history list contains an invalid or duplicate ID.');
        }
        $ids[] = $id;
    }

    return $ids;
}

function adjustProductStock(
    PDO $db,
    int $productId,
    string $action,
    int $quantity,
    int $userId,
    string $notes,
    ?string $requestToken = null
): array {
    if (!$db->inTransaction()) {
        throw new LogicException('Stock adjustments must run inside a database transaction.');
    }
    if (!in_array($action, ['stock_in', 'stock_out', 'correction'], true)) {
        throw new InvalidArgumentException('Unsupported stock adjustment type.');
    }
    if ($productId < 1 || $userId < 1 || $quantity < 0 || ($action !== 'correction' && $quantity < 1)) {
        throw new InvalidArgumentException('Invalid stock adjustment values.');
    }
    if ($requestToken !== null && !preg_match('/^[a-f0-9]{64}$/', $requestToken)) {
        throw new InvalidArgumentException('Invalid stock request token.');
    }

    if ($requestToken !== null) {
        $stmt = $db->prepare(
            'SELECT product_id, action, quantity, user_id, stock_before, stock_after
             FROM inventory_request_tokens WHERE request_token = ?'
        );
        $stmt->execute([$requestToken]);
        $previous = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($previous) {
            return [
                'duplicate' => true,
                'product_id' => (int)$previous['product_id'],
                'action' => $previous['action'],
                'quantity' => (int)$previous['quantity'],
                'user_id' => (int)$previous['user_id'],
                'stock_before' => $previous['stock_before'] === null ? null : (int)$previous['stock_before'],
                'stock_after' => $previous['stock_after'] === null ? null : (int)$previous['stock_after'],
            ];
        }
    }

    $stmt = $db->prepare('SELECT product_name, stock_quantity, is_active FROM products WHERE id = ? FOR UPDATE');
    $stmt->execute([$productId]);
    $product = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$product || (int)$product['is_active'] !== 1) {
        throw new RuntimeException('The selected product is missing or archived.');
    }

    $before = (int)$product['stock_quantity'];
    if ($action === 'stock_in') {
        $after = $before + $quantity;
    } elseif ($action === 'stock_out') {
        if ($quantity > $before) {
            throw new RuntimeException('Insufficient stock for ' . $product['product_name'] . '.');
        }
        $after = $before - $quantity;
    } else {
        $after = $quantity;
    }

    if ($after === $before) {
        throw new RuntimeException('The adjustment would not change stock.');
    }

    $logQuantity = $action === 'correction' ? abs($after - $before) : $quantity;
    $db->prepare('UPDATE products SET stock_quantity = ? WHERE id = ?')->execute([$after, $productId]);
    if ($requestToken !== null) {
        $db->prepare(
            'INSERT INTO inventory_request_tokens
                (request_token, product_id, action, quantity, user_id, stock_before, stock_after, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)'
        )->execute([$requestToken, $productId, $action, $logQuantity, $userId, $before, $after]);
    }
    $db->prepare(
        'INSERT INTO inventory_logs
            (product_id, action, quantity, user_id, notes, stock_before, stock_after, request_token)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([$productId, $action, $logQuantity, $userId, $notes, $before, $after, $requestToken]);

    return [
        'duplicate' => false,
        'product_id' => $productId,
        'product_name' => $product['product_name'],
        'stock_before' => $before,
        'stock_after' => $after,
    ];
}

/**
 * Create a new, unused barcode for a product: EAN-13 starting with "20" (the GS1 range reserved for
 * in-store use, so it can never clash with a manufacturer's barcode) plus a valid check digit.
 * Every barcode scanner reads EAN-13.
 */
function generateUniqueBarcode(PDO $db): string
{
    $check = $db->prepare('SELECT 1 FROM products WHERE barcode = ?');
    for ($attempt = 0; $attempt < 50; $attempt++) {
        $body = '20' . str_pad((string)random_int(0, 9999999999), 10, '0', STR_PAD_LEFT);
        $sum = 0;
        for ($i = 0; $i < 12; $i++) {
            $sum += (int)$body[$i] * ($i % 2 === 0 ? 1 : 3);
        }
        $code = $body . ((10 - $sum % 10) % 10);
        $check->execute([$code]);
        if (!$check->fetchColumn()) {
            return $code;
        }
    }
    throw new RuntimeException('Could not create a unique barcode. Please try again.');
}

/** Folder where permanent-delete backups are written (blocked from web access by its .htaccess). */
function productBackupDir(): string
{
    return dirname(__DIR__) . DIRECTORY_SEPARATOR . 'backups' . DIRECTORY_SEPARATOR . 'products';
}

/** Tables whose rows keep a record of sales or purchases: they are unlinked from the product, never deleted. */
const PRODUCT_HISTORY_UNLINK_TABLES = ['sale_items', 'sales', 'invoice_items', 'purchase_order_items', 'stock_transfer_items', 'reservations'];

/** Tables that belong to the product itself: deleted together with it (the database cascades). */
const PRODUCT_OWNED_TABLES = ['inventory_logs', 'product_locations', 'reorder_rules', 'forecast_data', 'forecast_data_advanced', 'comm_conversation_products'];

function productTableExists(PDO $db, string $table): bool
{
    $stmt = $db->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
    $stmt->execute([$table]);
    return (bool)$stmt->fetchColumn();
}

/**
 * Permanently deletes an ARCHIVED product, including its sales, invoice and stock history.
 *  - Writes a JSON backup of the product and every row that referenced it, BEFORE anything is removed.
 *  - Sales, invoice and purchase rows are kept, but unlinked (product_id = NULL). Invoice lines already
 *    keep the product name and price, so totals and reports stay correct.
 *  - Stock logs, locations, reorder rules and forecasts for the product are deleted.
 * Must run inside a transaction. Returns what was removed or unlinked, and the image file to delete after commit.
 */
function purgeArchivedProduct(PDO $db, int $productId, string $backupDir): array
{
    if (!$db->inTransaction()) {
        throw new LogicException('Permanent deletion must run inside a database transaction.');
    }
    if ($productId < 1) {
        throw new InvalidArgumentException('Invalid product ID.');
    }

    $stmt = $db->prepare('SELECT * FROM products WHERE id = ? FOR UPDATE');
    $stmt->execute([$productId]);
    $product = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$product) {
        throw new RuntimeException('Product not found. It may already have been deleted.');
    }
    if ((int)$product['is_active'] === 1) {
        throw new RuntimeException('"' . $product['product_name'] . '" is still active. Archive it first, then delete it permanently.');
    }

    // 1. Backup: everything that references this product, written to disk before any row changes.
    $backup = ['deleted_at' => date('c'), 'product' => $product, 'tables' => []];
    $counts = [];
    foreach (array_merge(PRODUCT_HISTORY_UNLINK_TABLES, PRODUCT_OWNED_TABLES) as $table) {
        if (!productTableExists($db, $table)) {
            continue;
        }
        $rows = $db->prepare("SELECT * FROM `$table` WHERE product_id = ?");
        $rows->execute([$productId]);
        $found = $rows->fetchAll(PDO::FETCH_ASSOC);
        $counts[$table] = count($found);
        if ($found) {
            $backup['tables'][$table] = $found;
        }
    }
    if (!is_dir($backupDir) && !mkdir($backupDir, 0775, true) && !is_dir($backupDir)) {
        throw new RuntimeException('The backup folder could not be created. Nothing was deleted.');
    }
    $file = $backupDir . DIRECTORY_SEPARATOR . 'product_' . $productId . '_' . date('Ymd_His') . '.json';
    if (file_put_contents($file, json_encode($backup, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)) === false) {
        throw new RuntimeException('The backup could not be saved. Nothing was deleted.');
    }

    // 2. Keep sales, invoices and purchases; only remove the link to the product.
    $unlinked = [];
    foreach (PRODUCT_HISTORY_UNLINK_TABLES as $table) {
        if (!productTableExists($db, $table)) {
            continue;
        }
        $upd = $db->prepare("UPDATE `$table` SET product_id = NULL WHERE product_id = ?");
        $upd->execute([$productId]);
        $unlinked[$table] = $upd->rowCount();
    }

    // 3. Delete the product; the database removes its owned rows (stock logs, locations, forecasts...).
    $db->prepare('DELETE FROM products WHERE id = ? AND is_active = 0')->execute([$productId]);

    return [
        'product_name' => $product['product_name'],
        'image' => $product['image'],
        'backup_file' => $file,
        'owned_removed' => array_intersect_key($counts, array_flip(PRODUCT_OWNED_TABLES)),
        'history_unlinked' => $unlinked,
    ];
}
