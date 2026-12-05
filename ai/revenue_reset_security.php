<?php
/**
 * Security for resetting the Business Adviser figures (Total revenue etc.).
 *  - A secret key created by the owner is required for every reset. Only a hash is stored.
 *  - 5 wrong keys lock resets for 15 minutes.
 *  - Every reset and every failed attempt is written to revenue_reset_audit, which the
 *    application never deletes (it is separate from the user activity log).
 *  - A reset never deletes sales: it only moves the date the overview counts from.
 */

const RRS_MAX_ATTEMPTS = 5;
const RRS_LOCK_MINUTES = 15;
const RRS_MIN_KEY_LENGTH = 8;

function rrsEnsureTables(PDO $db): void
{
    $db->exec("CREATE TABLE IF NOT EXISTS revenue_reset_security (
        id TINYINT NOT NULL PRIMARY KEY,
        key_hash VARCHAR(255) NULL,
        key_set_by INT NULL,
        key_set_at DATETIME NULL,
        failed_attempts INT NOT NULL DEFAULT 0,
        locked_until DATETIME NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("INSERT IGNORE INTO revenue_reset_security (id) VALUES (1)");
    $db->exec("CREATE TABLE IF NOT EXISTS revenue_reset_audit (
        id INT AUTO_INCREMENT PRIMARY KEY,
        event VARCHAR(40) NOT NULL,
        user_id INT NULL,
        username VARCHAR(50) NULL,
        reason VARCHAR(500) NULL,
        revenue_before DECIMAL(14,2) NULL,
        counted_from_before DATETIME NULL,
        ip_address VARCHAR(45) NULL,
        user_agent VARCHAR(255) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $col = $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'business_adviser_profile' AND COLUMN_NAME = 'figures_since'")->fetchColumn();
    if ((int)$col === 0) {
        $db->exec("ALTER TABLE business_adviser_profile ADD COLUMN figures_since DATETIME NULL DEFAULT NULL");
    }
}

function rrsRow(PDO $db): array
{
    return $db->query("SELECT *, (locked_until IS NOT NULL AND locked_until > NOW()) AS is_locked
                       FROM revenue_reset_security WHERE id = 1")->fetch(PDO::FETCH_ASSOC) ?: [];
}

function rrsAudit(PDO $db, string $event, ?string $reason = null, ?float $revenueBefore = null, ?string $countedFrom = null): void
{
    $username = null;
    if (!empty($_SESSION['user_id'])) {
        $q = $db->prepare('SELECT username FROM users WHERE id = ?');
        $q->execute([$_SESSION['user_id']]);
        $username = $q->fetchColumn() ?: null;
    }
    $db->prepare("INSERT INTO revenue_reset_audit (event, user_id, username, reason, revenue_before, counted_from_before, ip_address, user_agent)
                  VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
       ->execute([$event, $_SESSION['user_id'] ?? null, $username, $reason, $revenueBefore, $countedFrom,
                  substr($_SERVER['REMOTE_ADDR'] ?? 'unknown', 0, 45), substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255)]);
}

function rrsStatus(PDO $db): array
{
    $row = rrsRow($db);
    $history = $db->query("SELECT event, username, reason, revenue_before, ip_address, created_at
                           FROM revenue_reset_audit ORDER BY id DESC LIMIT 20")->fetchAll(PDO::FETCH_ASSOC);
    return [
        'key_set' => !empty($row['key_hash']),
        'key_set_at' => $row['key_set_at'] ?? null,
        'locked' => !empty($row['is_locked']),
        'locked_until' => !empty($row['is_locked']) ? $row['locked_until'] : null,
        'history' => $history,
    ];
}

/** Records a wrong key / password and locks after RRS_MAX_ATTEMPTS. Returns the message to show. */
function rrsFail(PDO $db, string $event): string
{
    $db->exec("UPDATE revenue_reset_security SET failed_attempts = failed_attempts + 1 WHERE id = 1");
    $row = rrsRow($db);
    rrsAudit($db, $event);
    if ((int)$row['failed_attempts'] >= RRS_MAX_ATTEMPTS) {
        $db->exec("UPDATE revenue_reset_security SET failed_attempts = 0,
                   locked_until = DATE_ADD(NOW(), INTERVAL " . RRS_LOCK_MINUTES . " MINUTE) WHERE id = 1");
        rrsAudit($db, 'locked');
        return 'Too many wrong attempts. Actions that need the secret key are locked for ' . RRS_LOCK_MINUTES . ' minutes, and this has been recorded.';
    }
    $left = RRS_MAX_ATTEMPTS - (int)$row['failed_attempts'];
    return "Incorrect. {$left} attempt" . ($left === 1 ? '' : 's') . ' left before the secret key is locked. This attempt has been recorded.';
}

function rrsVerifyAccountPassword(PDO $db, string $password): bool
{
    $q = $db->prepare('SELECT password FROM users WHERE id = ?');
    $q->execute([$_SESSION['user_id'] ?? 0]);
    $hash = $q->fetchColumn();
    return is_string($hash) && $password !== '' && password_verify($password, $hash);
}
