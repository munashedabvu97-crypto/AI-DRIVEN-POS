<?php
/**
 * Creates the view pos_sale_lines: one row per product sold, from every place a sale is recorded:
 *   - invoices (Checkout and New Sale), excluding cancelled invoices
 *   - till sales on the Inventory page (sale_items, plus single-line sales with no sale_items)
 * The reports read this view, so their totals match the dashboard. Nothing is copied or changed.
 * Works on MySQL/MariaDB and PostgreSQL (Neon). Safe to re-run: CREATE OR REPLACE VIEW.
 *   php database/migrations/20261127_sale_lines_view.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../../config/database.php';

$sql = "CREATE OR REPLACE VIEW pos_sale_lines AS
    SELECT CONVERT(CONCAT('inv-', i.id) USING utf8mb4) COLLATE utf8mb4_general_ci AS sale_id,
           ii.product_id, ii.quantity, ii.unit_price,
           -- The line's share of the invoice after discount and tax, so lines add up to the dashboard's total
           ROUND(ii.subtotal * CASE WHEN i.subtotal > 0 THEN i.total_amount / i.subtotal ELSE 1 END, 2) AS total_price,
           i.created_at,
           CONVERT(i.customer_name USING utf8mb4) COLLATE utf8mb4_general_ci AS customer_name,
           CONVERT(COALESCE(i.payment_method, '') USING utf8mb4) COLLATE utf8mb4_general_ci AS payment_method
    FROM invoice_items ii
    JOIN invoices i ON i.id = ii.invoice_id
    WHERE i.payment_status <> 'cancelled'
    UNION ALL
    SELECT CONVERT(CONCAT('till-', si.sale_id) USING utf8mb4) COLLATE utf8mb4_general_ci,
           si.product_id, si.quantity, si.unit_price, si.total_price, si.created_at,
           CONVERT(s.customer_name USING utf8mb4) COLLATE utf8mb4_general_ci,
           CONVERT(COALESCE(s.payment_method, '') USING utf8mb4) COLLATE utf8mb4_general_ci
    FROM sale_items si
    JOIN sales s ON s.id = si.sale_id
    UNION ALL
    SELECT CONVERT(CONCAT('till-', s.id) USING utf8mb4) COLLATE utf8mb4_general_ci,
           s.product_id, s.quantity,
           CASE WHEN s.quantity > 0 THEN s.total_price / s.quantity ELSE s.total_price END,
           s.total_price, s.created_at,
           CONVERT(s.customer_name USING utf8mb4) COLLATE utf8mb4_general_ci,
           CONVERT(COALESCE(s.payment_method, '') USING utf8mb4) COLLATE utf8mb4_general_ci
    FROM sales s
    WHERE s.product_id > 0 AND NOT EXISTS (SELECT 1 FROM sale_items x WHERE x.sale_id = s.id)";

$pgSql = "CREATE OR REPLACE VIEW pos_sale_lines AS
    SELECT ('inv-' || i.id)::text AS sale_id,
           ii.product_id, ii.quantity, ii.unit_price,
           ROUND(ii.subtotal * CASE WHEN i.subtotal > 0 THEN i.total_amount / i.subtotal ELSE 1 END, 2) AS total_price,
           i.created_at,
           i.customer_name::text AS customer_name,
           COALESCE(i.payment_method, '')::text AS payment_method
    FROM invoice_items ii
    JOIN invoices i ON i.id = ii.invoice_id
    WHERE i.payment_status <> 'cancelled'
    UNION ALL
    SELECT ('till-' || si.sale_id)::text, si.product_id, si.quantity, si.unit_price, si.total_price, si.created_at,
           s.customer_name::text, COALESCE(s.payment_method, '')::text
    FROM sale_items si
    JOIN sales s ON s.id = si.sale_id
    UNION ALL
    SELECT ('till-' || s.id)::text, s.product_id, s.quantity,
           CASE WHEN s.quantity > 0 THEN s.total_price / s.quantity ELSE s.total_price END,
           s.total_price, s.created_at, s.customer_name::text, COALESCE(s.payment_method, '')::text
    FROM sales s
    WHERE s.product_id > 0 AND NOT EXISTS (SELECT 1 FROM sale_items x WHERE x.sale_id = s.id)";

try {
    $db = (new Database())->getConnection();
    // PostgreSQL (Neon) has no CONVERT ... USING / COLLATE: it gets its own definition.
    $db->exec($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql' ? $pgSql : $sql);
    $count = (int)$db->query('SELECT COUNT(*) FROM pos_sale_lines')->fetchColumn();
    echo "pos_sale_lines is ready: $count sale lines.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Migration failed: ' . $e->getMessage() . "\n");
    exit(1);
}
