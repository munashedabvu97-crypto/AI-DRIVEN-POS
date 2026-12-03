<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../../config/database.php';

try {
    $db = (new Database())->getConnection();

    $db->exec(
        'CREATE TABLE IF NOT EXISTS inventory_request_tokens (
            request_token CHAR(64) NOT NULL PRIMARY KEY,
            product_id INT NOT NULL,
            action VARCHAR(20) NOT NULL,
            quantity INT NOT NULL,
            user_id INT NULL,
            stock_before INT NULL,
            stock_after INT NULL,
            created_at TIMESTAMP NULL,
            INDEX idx_inventory_request_tokens_created_at (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci'
    );

    $collation = $db->prepare(
        'SELECT TABLE_COLLATION
         FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
    );
    $collation->execute(['inventory_request_tokens']);
    if ($collation->fetchColumn() !== 'utf8mb4_general_ci') {
        $db->exec(
            'ALTER TABLE inventory_request_tokens
             CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci'
        );
        echo "Aligned the request-token registry collation with inventory_logs.\n";
    }

    $stmt = $db->exec(
        'INSERT IGNORE INTO inventory_request_tokens
            (request_token, product_id, action, quantity, user_id, stock_before, stock_after, created_at)
         SELECT request_token, product_id, action, quantity, user_id, stock_before, stock_after, created_at
         FROM inventory_logs
         WHERE request_token IS NOT NULL'
    );

    echo 'Request-token registry is ready. Preserved ' . $stmt . " existing stock request token(s).\n";
} catch (Throwable $exception) {
    fwrite(STDERR, 'Migration failed: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
