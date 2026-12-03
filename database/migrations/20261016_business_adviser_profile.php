<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../../config/database.php';

try {
    $db = (new Database())->getConnection();
    $db->exec(
        'CREATE TABLE IF NOT EXISTS business_adviser_profile (
            id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
            business_type VARCHAR(100) NULL,
            location VARCHAR(120) NULL,
            offerings TEXT NULL,
            target_customers TEXT NULL,
            investment_budget DECIMAL(12,2) NULL,
            challenges TEXT NULL,
            short_term_goals TEXT NULL,
            long_term_goals TEXT NULL,
            currency CHAR(5) NOT NULL DEFAULT \'USD\',
            updated_by INT NULL,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT fk_business_adviser_profile_user
                FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci'
    );

    echo "Business adviser profile table is ready. No existing POS records were changed.\n";
} catch (Throwable $exception) {
    fwrite(STDERR, 'Migration failed: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
