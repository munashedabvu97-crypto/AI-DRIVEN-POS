<?php
/**
 * Lets a product be deleted permanently even when it has sales, invoices or purchase history.
 *
 * Those history rows keep their own copy of what was sold (invoice_items already stores product_name
 * and unit_price), so totals and reports stay correct. Permanent deletion sets their product_id to NULL
 * instead of deleting them, so the sales and invoices themselves are never removed.
 *
 * Additive and safe to re-run: it only makes product_id nullable where it is currently NOT NULL.
 *   php database/migrations/20261126_permanent_product_delete.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../../config/database.php';

$tables = ['sale_items', 'sales', 'invoice_items', 'purchase_order_items', 'stock_transfer_items'];

try {
    $db = (new Database())->getConnection();
    $pg = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql';
    foreach ($tables as $table) {
        $stmt = $db->prepare($pg
            ? 'SELECT data_type AS "COLUMN_TYPE", is_nullable AS "IS_NULLABLE" FROM information_schema.columns
               WHERE table_schema = current_schema() AND table_name = ? AND column_name = ?'
            : 'SELECT COLUMN_TYPE, IS_NULLABLE FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
        );
        $stmt->execute([$table, 'product_id']);
        $col = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$col) {
            echo "$table: no product_id column, skipped\n";
            continue;
        }
        if ($col['IS_NULLABLE'] === 'YES') {
            echo "$table.product_id already allows NULL\n";
            continue;
        }
        dbAllowNull($db, $table, 'product_id', $col['COLUMN_TYPE']);
        echo "$table.product_id now allows NULL\n";
    }
    echo "Done.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Migration failed: ' . $e->getMessage() . "\n");
    exit(1);
}
