<?php
/**
 * Adds products.description so administrators can record a product description in the
 * Database section. Additive only (nullable column, no existing values change); safe to re-run.
 *   php database/migrations/20261118_product_description.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../../config/database.php';

try {
    $db = (new Database())->getConnection();
    $exists = $db->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'products' AND column_name = 'description'")->fetchColumn();
    if (!(int)$exists) {
        $db->exec("ALTER TABLE products ADD COLUMN description TEXT NULL DEFAULT NULL COMMENT 'Product description (Database section)' AFTER product_name");
        echo "Added products.description. No existing records were changed.\n";
    } else {
        echo "products.description already exists.\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Migration failed: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
