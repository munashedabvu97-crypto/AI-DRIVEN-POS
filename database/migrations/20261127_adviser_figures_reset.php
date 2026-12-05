<?php
/**
 * Adds figures_since to business_adviser_profile. The Business Adviser's figures count only sales and
 * invoices from this moment on. Resetting sets it to now; nothing is deleted. NULL = count all records.
 * Safe to re-run.
 *   php database/migrations/20261127_adviser_figures_reset.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../../config/database.php';

try {
    $db = (new Database())->getConnection();
    // information_schema works on MySQL/MariaDB and PostgreSQL (DATABASE() is translated for PostgreSQL)
    $exists = $db->query(
        "SELECT COUNT(*) FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = 'business_adviser_profile' AND column_name = 'figures_since'"
    )->fetchColumn();
    if ((int)$exists > 0) {
        echo "figures_since already exists.\n";
    } else {
        $db->exec("ALTER TABLE business_adviser_profile ADD COLUMN figures_since DATETIME NULL DEFAULT NULL");
        echo "Added business_adviser_profile.figures_since.\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Migration failed: ' . $e->getMessage() . "\n");
    exit(1);
}
