<?php
/**
 * Adds comm_adverts: a record of every product advert the Communication Centre really sent
 * (a Facebook Page post, or a product photo sent to one WhatsApp / Messenger customer).
 * Additive only: no existing table or record changes; safe to re-run.
 * There is deliberately no foreign key to products, so advertising a product never blocks
 * deleting it; the product name and price at the time of the advert are stored as a snapshot.
 *   php database/migrations/20261122_comm_adverts.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../../config/database.php';

try {
    $db = (new Database())->getConnection();
    $db->exec(
        "CREATE TABLE IF NOT EXISTS comm_adverts (
            id INT NOT NULL AUTO_INCREMENT,
            product_id INT NULL COMMENT 'products.id at the time (no FK: history must not block product deletion)',
            product_name VARCHAR(255) NOT NULL,
            price DECIMAL(10,2) NULL,
            channel ENUM('facebook_page','whatsapp_message','messenger_message') NOT NULL,
            account_id INT NULL,
            conversation_id INT NULL,
            message_id INT NULL,
            caption TEXT NULL,
            status ENUM('published','sent','failed') NOT NULL,
            external_id VARCHAR(191) NULL COMMENT 'Facebook post id or platform message id',
            permalink VARCHAR(500) NULL,
            error_message TEXT NULL,
            created_by INT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_comm_adverts_created (created_at),
            KEY idx_comm_adverts_product (product_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
    );
    echo "comm_adverts is ready. No existing records were changed.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Migration failed: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
