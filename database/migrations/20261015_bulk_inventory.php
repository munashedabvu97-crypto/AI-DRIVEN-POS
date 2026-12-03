<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../../config/database.php';

try {
    $db = (new Database())->getConnection();

    $columnExists = static function (PDO $db, string $table, string $column): bool {
        $stmt = $db->prepare(
            'SELECT COUNT(*) FROM information_schema.columns
             WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?'
        );
        $stmt->execute([$table, $column]);
        return (int)$stmt->fetchColumn() > 0;
    };

    $indexExists = static function (PDO $db, string $table, string $index): bool {
        $stmt = $db->prepare(
            'SELECT COUNT(*) FROM information_schema.statistics
             WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?'
        );
        $stmt->execute([$table, $index]);
        return (int)$stmt->fetchColumn() > 0;
    };

    if (!$columnExists($db, 'products', 'is_active')) {
        $db->exec(
            'ALTER TABLE products
             ADD COLUMN is_active TINYINT(1) NOT NULL DEFAULT 1 AFTER stock_quantity'
        );
        echo "Added products.is_active; existing products remain active.\n";
    } else {
        echo "products.is_active already exists.\n";
    }

    foreach (['stock_before' => 'INT NULL', 'stock_after' => 'INT NULL', 'request_token' => 'CHAR(64) NULL'] as $column => $definition) {
        if (!$columnExists($db, 'inventory_logs', $column)) {
            $db->exec("ALTER TABLE inventory_logs ADD COLUMN `$column` $definition");
            echo "Added inventory_logs.$column.\n";
        } else {
            echo "inventory_logs.$column already exists.\n";
        }
    }

    $actionColumn = $db->query("SHOW COLUMNS FROM inventory_logs LIKE 'action'")->fetch(PDO::FETCH_ASSOC);
    if (!$actionColumn || strpos($actionColumn['Type'], "'correction'") === false) {
        $db->exec(
            "ALTER TABLE inventory_logs
             MODIFY COLUMN action ENUM('stock_in','stock_out','correction') NOT NULL"
        );
        echo "Enabled correction entries in inventory_logs.action.\n";
    } else {
        echo "inventory_logs.action already supports corrections.\n";
    }

    if (!$indexExists($db, 'inventory_logs', 'uq_inventory_logs_request_token')) {
        $db->exec(
            'ALTER TABLE inventory_logs
             ADD UNIQUE KEY uq_inventory_logs_request_token (request_token)'
        );
        echo "Added unique stock request-token index.\n";
    } else {
        echo "Stock request-token index already exists.\n";
    }

    echo "Migration completed. Existing stock quantities and history were not deleted or overwritten.\n";
} catch (Throwable $exception) {
    fwrite(STDERR, "Migration failed: " . $exception->getMessage() . PHP_EOL);
    exit(1);
}
