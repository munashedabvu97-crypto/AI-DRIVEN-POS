<?php
/**
 * Creates the quotations and quotation_items tables. A quotation is a price offer to a customer:
 * it does not reduce stock, and it is not a sale until it is converted at Checkout.
 * Item names and prices are saved on the quotation, so later price changes do not change it.
 * Works on MySQL/MariaDB and PostgreSQL (Neon). Safe to re-run: CREATE TABLE IF NOT EXISTS.
 *   php database/migrations/20261127_quotations.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../../config/database.php';

try {
    $db = (new Database())->getConnection();
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
        $db->exec("CREATE TABLE IF NOT EXISTS quotations (
            id SERIAL PRIMARY KEY,
            quote_number VARCHAR(30) NOT NULL UNIQUE,
            customer_name VARCHAR(255) NOT NULL,
            customer_phone VARCHAR(30) DEFAULT NULL,
            subtotal NUMERIC(12,2) NOT NULL DEFAULT 0.00,
            total_amount NUMERIC(12,2) NOT NULL DEFAULT 0.00,
            status VARCHAR(20) NOT NULL DEFAULT 'sent' CHECK (status IN ('sent','accepted','declined','converted')),
            valid_until DATE NOT NULL,
            converted_invoice_id INT DEFAULT NULL,
            notes TEXT DEFAULT NULL,
            created_by INT DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_quote_status ON quotations (status)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_quote_created ON quotations (created_at)");
        $db->exec("CREATE TABLE IF NOT EXISTS quotation_items (
            id SERIAL PRIMARY KEY,
            quotation_id INT NOT NULL REFERENCES quotations(id) ON DELETE CASCADE,
            product_id INT DEFAULT NULL,
            product_name VARCHAR(255) NOT NULL,
            quantity INT NOT NULL,
            unit_price NUMERIC(12,2) NOT NULL,
            line_total NUMERIC(12,2) NOT NULL
        )");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_quote_item ON quotation_items (quotation_id)");
    } else {
        $db->exec("CREATE TABLE IF NOT EXISTS quotations (
            id INT AUTO_INCREMENT PRIMARY KEY,
            quote_number VARCHAR(30) NOT NULL UNIQUE,
            customer_name VARCHAR(255) NOT NULL,
            customer_phone VARCHAR(30) DEFAULT NULL,
            subtotal DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            total_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            status ENUM('sent','accepted','declined','converted') NOT NULL DEFAULT 'sent',
            valid_until DATE NOT NULL,
            converted_invoice_id INT DEFAULT NULL,
            notes TEXT DEFAULT NULL,
            created_by INT DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_quote_status (status),
            INDEX idx_quote_created (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $db->exec("CREATE TABLE IF NOT EXISTS quotation_items (
            id INT AUTO_INCREMENT PRIMARY KEY,
            quotation_id INT NOT NULL,
            product_id INT DEFAULT NULL,
            product_name VARCHAR(255) NOT NULL,
            quantity INT NOT NULL,
            unit_price DECIMAL(12,2) NOT NULL,
            line_total DECIMAL(12,2) NOT NULL,
            INDEX idx_quote_item (quotation_id),
            CONSTRAINT fk_quotation_items FOREIGN KEY (quotation_id) REFERENCES quotations(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }
    echo "Quotation tables are ready.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Migration failed: ' . $e->getMessage() . "\n");
    exit(1);
}
