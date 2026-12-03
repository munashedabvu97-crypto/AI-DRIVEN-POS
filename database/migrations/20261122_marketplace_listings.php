<?php
/**
 * Adds marketplace_listings: Facebook Marketplace listings prepared in Classic POS.
 * Classic POS does not publish to Marketplace; staff publish on Facebook themselves. A row records the
 * prepared text (draft) and, when a user confirms it, that they published it ("listed") or took it down
 * ("removed"). Additive only: no existing table or record changes; safe to re-run.
 * No foreign key to products, so a listing record never blocks deleting a product; the product name and
 * price at the time are kept as a snapshot.
 *   php database/migrations/20261122_marketplace_listings.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../../config/database.php';

try {
    $db = (new Database())->getConnection();
    $db->exec(
        "CREATE TABLE IF NOT EXISTS marketplace_listings (
            id INT NOT NULL AUTO_INCREMENT,
            product_id INT NULL COMMENT 'products.id (no FK: a listing record must not block product deletion)',
            product_name VARCHAR(255) NOT NULL COMMENT 'snapshot when last saved',
            listing_type ENUM('item','vehicle','rental') NOT NULL DEFAULT 'item',
            title VARCHAR(150) NOT NULL,
            price DECIMAL(12,2) NULL,
            currency VARCHAR(12) NULL,
            item_condition VARCHAR(40) NULL,
            category_hint VARCHAR(100) NULL,
            description TEXT NULL,
            tags VARCHAR(600) NULL,
            status ENUM('draft','listed','removed') NOT NULL DEFAULT 'draft',
            listing_url VARCHAR(500) NULL COMMENT 'optional link a user pasted after publishing on Facebook',
            listed_at DATETIME NULL COMMENT 'when a user marked it as published on Facebook',
            removed_at DATETIME NULL,
            created_by INT NULL,
            updated_by INT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_marketplace_product (product_id),
            KEY idx_marketplace_status (status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
    );
    echo "marketplace_listings is ready. No existing records were changed.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Migration failed: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
