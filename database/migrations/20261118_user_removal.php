<?php
/**
 * Adds users.deleted_at so staff who have sales/stock history can be removed from the system
 * while their name stays on past invoices and stock records. Additive only; safe to re-run.
 *   php database/migrations/20261118_user_removal.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../../config/database.php';

try {
    $db = (new Database())->getConnection();
    $exists = $db->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'users' AND column_name = 'deleted_at'")->fetchColumn();
    if (!(int)$exists) {
        $db->exec("ALTER TABLE users ADD COLUMN deleted_at DATETIME NULL DEFAULT NULL COMMENT 'Removed from the system (history kept)', ADD INDEX idx_users_deleted (deleted_at)");
        echo "Added users.deleted_at. No existing records were changed.\n";
    } else {
        echo "users.deleted_at already exists.\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Migration failed: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
