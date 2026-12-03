<?php
/**
 * AI customer assistant (auto-replies + website chat). Additive only; safe to re-run.
 *   php database/migrations/20261117_ai_customer_assistant.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../../config/database.php';

try {
    $db = (new Database())->getConnection();
    $columnExists = static function (string $table, string $column) use ($db): bool {
        $stmt = $db->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?');
        $stmt->execute([$table, $column]);
        return (int)$stmt->fetchColumn() > 0;
    };

    $columns = [
        'ai_mode' => "ENUM('auto','paused') NOT NULL DEFAULT 'auto' COMMENT 'Per-conversation AI auto-reply switch'",
        'ai_handover_at' => "DATETIME NULL COMMENT 'When the AI handed this conversation to staff'",
        'ai_handover_reason' => 'VARCHAR(255) NULL',
    ];
    foreach ($columns as $column => $definition) {
        if (!$columnExists('comm_conversations', $column)) {
            $db->exec("ALTER TABLE comm_conversations ADD COLUMN $column $definition");
            echo "  added comm_conversations.$column\n";
        }
    }

    // Allow messages sent automatically by the AI assistant to be labelled as such.
    $type = $db->query("SELECT COLUMN_TYPE FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'comm_messages' AND column_name = 'source'")->fetchColumn();
    if (strpos((string)$type, "'ai_auto'") === false) {
        $db->exec("ALTER TABLE comm_messages MODIFY source ENUM('customer','pos','pos_ai_approved','external','ai_auto') NOT NULL DEFAULT 'customer'");
        echo "  added comm_messages.source value 'ai_auto'\n";
    }

    $db->exec("CREATE TABLE IF NOT EXISTS comm_webchat_messages (
        id INT AUTO_INCREMENT PRIMARY KEY,
        session_id CHAR(32) NOT NULL,
        role ENUM('customer','assistant') NOT NULL,
        body TEXT NOT NULL,
        products JSON NULL,
        handover TINYINT(1) NOT NULL DEFAULT 0,
        ip_hash CHAR(64) NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_webchat_session (session_id, id),
        KEY idx_webchat_created (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    echo "  comm_webchat_messages ready\n";

    echo "AI customer assistant schema is ready. No existing records were changed.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Migration failed: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
