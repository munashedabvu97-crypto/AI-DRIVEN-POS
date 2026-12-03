<?php
/**
 * Dashboard figures, calculated only from database records.
 *
 * Sales come from BOTH places Classic POS records a sale:
 *   - invoices        (New Sale / create_invoice.php), excluding cancelled invoices
 *   - sales           (Inventory page till sales; one row per transaction, its total in total_price;
 *                      multi-item sales have their lines in sale_items)
 * Neither flow writes to the other table, so nothing is counted twice.
 * Text columns are converted to one collation because invoices uses a different table collation.
 *
 * All dates come from MySQL (CURDATE/NOW), the clock the records are stamped with, so "today"
 * matches the shop's local day even though PHP itself runs on UTC.
 */

/** One row per sale: source, id, created_at, amount. */
const DASH_SALES_SQL = "(
    SELECT CONVERT('invoice' USING utf8mb4) COLLATE utf8mb4_general_ci AS source, i.id, i.created_at, i.total_amount AS amount, CONVERT(i.payment_status USING utf8mb4) COLLATE utf8mb4_general_ci AS status, CONVERT(i.customer_name USING utf8mb4) COLLATE utf8mb4_general_ci AS customer_name
    FROM invoices i WHERE i.payment_status <> 'cancelled'
    UNION ALL
    SELECT CONVERT('till' USING utf8mb4) COLLATE utf8mb4_general_ci, s.id, s.created_at, s.total_price, CONVERT('paid' USING utf8mb4) COLLATE utf8mb4_general_ci, CONVERT(s.customer_name USING utf8mb4) COLLATE utf8mb4_general_ci
    FROM sales s
) AS all_sales";

function dashTableExists(PDO $db, string $table): bool
{
    static $cache = [];
    if (!isset($cache[$table])) {
        $stmt = $db->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
        $stmt->execute([$table]);
        $cache[$table] = (int)$stmt->fetchColumn() > 0;
    }
    return $cache[$table];
}

/** The database's local date/time (matches the timestamps on every record). */
function dashClock(PDO $db): array
{
    $row = $db->query('SELECT CURDATE() AS today, NOW() AS now')->fetch(PDO::FETCH_ASSOC);
    return ['today' => $row['today'], 'now' => $row['now']];
}

function dashInventory(PDO $db): array
{
    $r = $db->query(
        "SELECT
            COALESCE(SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END), 0) AS active,
            COALESCE(SUM(CASE WHEN is_active = 0 THEN 1 ELSE 0 END), 0) AS archived,
            COALESCE(SUM(CASE WHEN is_active = 1 AND stock_quantity <= 0 THEN 1 ELSE 0 END), 0) AS out_of_stock,
            COALESCE(SUM(CASE WHEN is_active = 1 AND stock_quantity > 0 AND stock_quantity <= reorder_level THEN 1 ELSE 0 END), 0) AS low_stock,
            COALESCE(SUM(CASE WHEN is_active = 1 AND stock_quantity > 0 THEN stock_quantity END), 0) AS units,
            COALESCE(SUM(CASE WHEN is_active = 1 AND stock_quantity > 0 THEN stock_quantity * price END), 0) AS value_price,
            COALESCE(SUM(CASE WHEN is_active = 1 AND stock_quantity > 0 THEN stock_quantity * COALESCE(cost_price, 0) END), 0) AS value_cost
         FROM products"
    )->fetch(PDO::FETCH_ASSOC);
    $active = (int)$r['active'];
    $low = (int)$r['low_stock'];
    $out = (int)$r['out_of_stock'];
    return [
        'active' => $active,
        'archived' => (int)$r['archived'],
        'low_stock' => $low,
        'out_of_stock' => $out,
        'healthy' => max(0, $active - $low - $out),
        'units' => (int)$r['units'],
        'value_price' => (float)$r['value_price'],
        'value_cost' => (float)$r['value_cost'],
    ];
}

function dashSales(PDO $db, string $today): array
{
    $stmt = $db->prepare(
        "SELECT
            COALESCE(SUM(CASE WHEN DATE(created_at) = ? THEN amount END), 0) AS today,
            COALESCE(SUM(CASE WHEN DATE(created_at) = ? - INTERVAL 1 DAY THEN amount END), 0) AS yesterday,
            COALESCE(SUM(DATE(created_at) = ?), 0) AS today_count,
            COALESCE(SUM(DATE(created_at) = ? AND source = 'invoice'), 0) AS today_invoices,
            COALESCE(SUM(DATE(created_at) = ? AND source = 'till'), 0) AS today_till,
            COALESCE(SUM(CASE WHEN DATE(created_at) = ? AND status IN ('pending','partial') THEN amount END), 0) AS today_unpaid
         FROM " . DASH_SALES_SQL
    );
    $stmt->execute([$today, $today, $today, $today, $today, $today]);
    $r = $stmt->fetch(PDO::FETCH_ASSOC);

    // Last 7 days (labels built from the database date, not PHP's UTC clock)
    $days = [];
    $base = new DateTimeImmutable($today);
    for ($i = 6; $i >= 0; $i--) {
        $d = $base->modify("-$i days");
        $days[$d->format('Y-m-d')] = ['date' => $d->format('Y-m-d'), 'label' => $d->format('D j'), 'total' => 0.0];
    }
    $w = $db->prepare("SELECT DATE(created_at) AS d, SUM(amount) AS total FROM " . DASH_SALES_SQL . "
                       WHERE created_at >= ? - INTERVAL 6 DAY AND created_at < ? + INTERVAL 1 DAY GROUP BY DATE(created_at)");
    $w->execute([$today, $today]);
    foreach ($w->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (isset($days[$row['d']])) {
            $days[$row['d']]['total'] = (float)$row['total'];
        }
    }

    $today_total = (float)$r['today'];
    $yesterday = (float)$r['yesterday'];
    return [
        'today' => $today_total,
        'yesterday' => $yesterday,
        'change' => $yesterday > 0 ? ($today_total - $yesterday) / $yesterday * 100 : null,
        'today_count' => (int)$r['today_count'],
        'today_invoices' => (int)$r['today_invoices'],
        'today_till' => (int)$r['today_till'],
        'today_unpaid' => (float)$r['today_unpaid'],
        'week' => array_values($days),
        'week_total' => array_sum(array_column($days, 'total')),
    ];
}

/**
 * Revenue (what customers were charged) and estimated gross profit per month for the last
 * 6 calendar months, including the whole first month. Profit = line revenue − invoice discounts
 * − quantity × the product's current cost price (historical cost prices are not stored).
 */
function dashMonthly(PDO $db, string $today): array
{
    $base = (new DateTimeImmutable($today))->modify('first day of this month');
    $start = $base->modify('-5 months')->format('Y-m-d');
    $months = [];
    for ($i = 5; $i >= 0; $i--) {
        $m = $base->modify("-$i months");
        $months[$m->format('Y-m')] = ['month' => $m->format('M Y'), 'total' => 0.0, 'profit' => 0.0];
    }

    $rev = $db->prepare("SELECT DATE_FORMAT(created_at, '%Y-%m') AS ym, SUM(amount) AS total FROM " . DASH_SALES_SQL . "
                         WHERE created_at >= ? GROUP BY ym");
    $rev->execute([$start]);
    foreach ($rev->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (isset($months[$row['ym']])) {
            $months[$row['ym']]['total'] = (float)$row['total'];
        }
    }

    $profitSql = "
        SELECT ym, SUM(p) AS profit FROM (
            SELECT DATE_FORMAT(i.created_at, '%Y-%m') AS ym,
                   COALESCE((SELECT SUM(ii.subtotal - ii.quantity * COALESCE(pr.cost_price, 0))
                             FROM invoice_items ii LEFT JOIN products pr ON pr.id = ii.product_id
                             WHERE ii.invoice_id = i.id), 0) - i.discount_amount AS p
            FROM invoices i WHERE i.payment_status <> 'cancelled' AND i.created_at >= ?
            UNION ALL
            SELECT DATE_FORMAT(s.created_at, '%Y-%m'), si.total_price - si.quantity * COALESCE(pr.cost_price, 0)
            FROM sale_items si JOIN sales s ON s.id = si.sale_id LEFT JOIN products pr ON pr.id = si.product_id
            WHERE s.created_at >= ?
            UNION ALL
            SELECT DATE_FORMAT(s.created_at, '%Y-%m'), s.total_price - s.quantity * COALESCE(pr.cost_price, 0)
            FROM sales s LEFT JOIN products pr ON pr.id = s.product_id
            WHERE s.product_id <> 0 AND s.created_at >= ?
              AND NOT EXISTS (SELECT 1 FROM sale_items x WHERE x.sale_id = s.id)
        ) t GROUP BY ym";
    $pr = $db->prepare($profitSql);
    $pr->execute([$start, $start, $start]);
    foreach ($pr->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (isset($months[$row['ym']])) {
            $months[$row['ym']]['profit'] = (float)$row['profit'];
        }
    }
    return array_values($months);
}

/** Latest sales from both channels. */
function dashRecentSales(PDO $db, int $limit = 6): array
{
    $stmt = $db->prepare(
        "SELECT CONVERT('invoice' USING utf8mb4) COLLATE utf8mb4_general_ci AS source, i.id, CONVERT(i.invoice_number USING utf8mb4) COLLATE utf8mb4_general_ci AS reference, CONVERT(i.customer_name USING utf8mb4) COLLATE utf8mb4_general_ci AS customer_name, CONVERT(i.payment_status USING utf8mb4) COLLATE utf8mb4_general_ci AS status,
                i.total_amount AS amount, i.created_at,
                (SELECT COALESCE(SUM(quantity), 0) FROM invoice_items WHERE invoice_id = i.id) AS items
         FROM invoices i
         UNION ALL
         SELECT CONVERT('till' USING utf8mb4) COLLATE utf8mb4_general_ci, s.id, CONVERT(CONCAT('Sale #', s.id) USING utf8mb4) COLLATE utf8mb4_general_ci, CONVERT(s.customer_name USING utf8mb4) COLLATE utf8mb4_general_ci, CONVERT('paid' USING utf8mb4) COLLATE utf8mb4_general_ci, s.total_price, s.created_at,
                CASE WHEN s.product_id <> 0 THEN s.quantity
                     ELSE (SELECT COALESCE(SUM(quantity), 0) FROM sale_items WHERE sale_id = s.id) END
         FROM sales s
         ORDER BY created_at DESC, id DESC LIMIT ?"
    );
    $stmt->bindValue(1, $limit, PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function dashLowStock(PDO $db, int $limit = 6): array
{
    $stmt = $db->prepare(
        "SELECT id, product_name, stock_quantity, reorder_level, price
         FROM products WHERE is_active = 1 AND stock_quantity <= reorder_level
         ORDER BY stock_quantity <= 0 DESC, stock_quantity - reorder_level ASC, product_name LIMIT ?"
    );
    $stmt->bindValue(1, $limit, PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function dashCategories(PDO $db): array
{
    return $db->query(
        "SELECT MIN(c.name) AS name, COUNT(p.id) AS count, COALESCE(SUM(GREATEST(p.stock_quantity, 0) * p.price), 0) AS value
         FROM products p JOIN categories c ON c.id = p.category_id
         WHERE p.is_active = 1
         GROUP BY LOWER(TRIM(c.name))
         ORDER BY count DESC, name"
    )->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Recent business activity from real records: sales, invoices, manual stock movements and
 * product / invoice changes. Page views, logins and the sale-generated stock deductions are left
 * out (the sale itself is listed once).
 */
function dashRecentActivity(PDO $db, int $limit = 8): array
{
    $parts = [
        "SELECT CONVERT('invoice' USING utf8mb4) COLLATE utf8mb4_general_ci AS kind, i.created_at AS at, CONVERT(u.username USING utf8mb4) COLLATE utf8mb4_general_ci AS username, CONVERT(CONCAT('Invoice ', i.invoice_number, ' · ', COALESCE(NULLIF(i.customer_name, ''), 'Walk-in')) USING utf8mb4) COLLATE utf8mb4_general_ci AS text,
                i.total_amount AS amount, CONVERT(CONCAT('view_invoice.php?id=', i.id) USING utf8mb4) COLLATE utf8mb4_general_ci AS url, CONVERT(i.payment_status USING utf8mb4) COLLATE utf8mb4_general_ci AS extra
         FROM invoices i LEFT JOIN users u ON u.id = i.created_by",
        "SELECT CONVERT('sale' USING utf8mb4) COLLATE utf8mb4_general_ci, s.created_at, NULL, CONVERT(CONCAT('Till sale #', s.id, ' · ', COALESCE(NULLIF(s.customer_name, ''), 'Walk-in')) USING utf8mb4) COLLATE utf8mb4_general_ci,
                s.total_price, NULL, CONVERT(s.payment_method USING utf8mb4) COLLATE utf8mb4_general_ci
         FROM sales s",
        "SELECT CONVERT(CONCAT('stock_', l.action) USING utf8mb4) COLLATE utf8mb4_general_ci, l.created_at, CONVERT(u.username USING utf8mb4) COLLATE utf8mb4_general_ci,
                CONVERT(CONCAT(COALESCE(p.product_name, CONCAT('Product #', l.product_id)), ': ', COALESCE(l.stock_before, '?'), ' → ', COALESCE(l.stock_after, '?'),
                       CASE WHEN l.notes IS NOT NULL AND l.notes <> '' THEN CONCAT(' (', LEFT(l.notes, 80), ')') ELSE '' END) USING utf8mb4) COLLATE utf8mb4_general_ci,
                NULL, CONVERT(CONCAT('product_detail.php?id=', l.product_id) USING utf8mb4) COLLATE utf8mb4_general_ci, NULL
         FROM inventory_logs l LEFT JOIN products p ON p.id = l.product_id LEFT JOIN users u ON u.id = l.user_id
         WHERE l.notes IS NULL OR (l.notes NOT LIKE 'Invoice: %' AND l.notes NOT LIKE 'Sale #%')",
        "SELECT CONVERT(a.action USING utf8mb4) COLLATE utf8mb4_general_ci, a.created_at, CONVERT(u.username USING utf8mb4) COLLATE utf8mb4_general_ci, CONVERT(LEFT(a.details, 160) USING utf8mb4) COLLATE utf8mb4_general_ci, NULL, NULL, NULL
         FROM user_activity_log a LEFT JOIN users u ON u.id = a.user_id
         WHERE a.action LIKE 'product\\_%' OR a.action LIKE 'bulk\\_product%' OR a.action LIKE 'invoice\\_%'
            OR a.action IN ('delete_stock_history', 'bulk_category_delete')",
    ];
    $stmt = $db->prepare('SELECT * FROM (' . implode(' UNION ALL ', $parts) . ') t ORDER BY at DESC LIMIT ?');
    $stmt->bindValue(1, $limit, PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/** Label and icon for an activity kind. */
function dashActivityLabel(string $kind): array
{
    $map = [
        'invoice' => ['Invoice created', 'receipt', 'green'],
        'sale' => ['Till sale', 'cart-check', 'green'],
        'stock_stock_in' => ['Stock added', 'box-arrow-in-down', 'blue'],
        'stock_stock_out' => ['Stock removed', 'box-arrow-up', 'amber'],
        'stock_correction' => ['Stock corrected', 'pencil-square', 'violet'],
        'product_added' => ['Product added', 'plus-square', 'blue'],
        'product_updated' => ['Product edited', 'pencil', 'violet'],
        'product_archived' => ['Product archived', 'archive', 'amber'],
        'product_restored' => ['Product restored', 'arrow-counterclockwise', 'blue'],
        'product_deleted' => ['Product deleted', 'trash', 'rose'],
        'bulk_product_removal' => ['Products removed', 'trash', 'rose'],
        'bulk_category_delete' => ['Categories deleted', 'tags', 'rose'],
        'invoice_deleted' => ['Invoice deleted', 'receipt-cutoff', 'rose'],
        'delete_stock_history' => ['Stock history cleared', 'clock-history', 'rose'],
    ];
    return $map[$kind] ?? [ucfirst(str_replace('_', ' ', $kind)), 'dot', 'muted'];
}

/** Communication Centre: unread conversations and whether any account is connected. */
function dashMessages(PDO $db): array
{
    $out = ['available' => false, 'unread' => 0, 'connected' => 0, 'recent' => []];
    if (!dashTableExists($db, 'comm_conversations')) {
        return $out;
    }
    $out['available'] = true;
    $out['unread'] = (int)$db->query('SELECT COUNT(*) FROM comm_conversations WHERE unread_count > 0')->fetchColumn();
    $out['connected'] = (int)$db->query("SELECT COUNT(*) FROM comm_accounts WHERE status = 'connected'")->fetchColumn();
    $out['recent'] = $db->query(
        "SELECT c.id, c.platform, c.thread_type, c.unread_count, c.last_message_preview, c.last_message_at, ct.name, ct.phone
         FROM comm_conversations c JOIN comm_contacts ct ON ct.id = c.contact_id
         ORDER BY c.last_message_at DESC LIMIT 5"
    )->fetchAll(PDO::FETCH_ASSOC);
    return $out;
}

/**
 * A short fingerprint of everything the dashboard shows. The page polls it and reloads its
 * figures when a sale, invoice, stock change, product change or message happens.
 */
function dashSignature(PDO $db): string
{
    $parts = $db->query(
        "SELECT
            (SELECT CONCAT(COUNT(*), ':', COALESCE(MAX(id), 0), ':', COALESCE(MAX(updated_at), ''), ':', COALESCE(SUM(total_amount), 0)) FROM invoices),
            (SELECT CONCAT(COUNT(*), ':', COALESCE(MAX(id), 0), ':', COALESCE(SUM(total_price), 0)) FROM sales),
            (SELECT CONCAT(COUNT(*), ':', COALESCE(SUM(is_active), 0), ':', COALESCE(SUM(stock_quantity), 0), ':', COALESCE(SUM(price * stock_quantity), 0), ':',
                    COALESCE(SUM(reorder_level), 0), ':', COALESCE(SUM(cost_price), 0), ':', COALESCE(SUM(COALESCE(category_id, 0)), 0)) FROM products),
            (SELECT CONCAT(COUNT(*), ':', COALESCE(MAX(id), 0)) FROM inventory_logs),
            (SELECT COALESCE(MAX(id), 0) FROM user_activity_log WHERE action NOT IN ('view_page', 'login', 'logout', 'login_failed'))"
    )->fetch(PDO::FETCH_NUM);
    if (dashTableExists($db, 'comm_conversations')) {
        $parts[] = $db->query('SELECT CONCAT(COUNT(*), ":", COALESCE(SUM(unread_count), 0), ":", COALESCE(MAX(last_message_at), "")) FROM comm_conversations')->fetchColumn();
        $parts[] = $db->query("SELECT COALESCE(SUM(status = 'connected'), 0) FROM comm_accounts")->fetchColumn();
    }
    $parts[] = $db->query('SELECT CURDATE()')->fetchColumn(); // the day rolling over changes "today"
    return substr(hash('sha256', implode('|', $parts)), 0, 20);
}
