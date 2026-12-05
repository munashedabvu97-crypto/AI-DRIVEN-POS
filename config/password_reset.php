<?php
/**
 * Admin-assisted password recovery (no email needed).
 * A user who forgot their password files a request on forgot_password.php; administrators see it on
 * User Management, set a temporary password, and the user must choose their own password at next sign-in.
 */

function prEnsure(PDO $db): void
{
    $db->exec("CREATE TABLE IF NOT EXISTS password_reset_requests (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        note VARCHAR(300) NULL,
        ip_address VARCHAR(45) NULL,
        status ENUM('pending','resolved','dismissed') NOT NULL DEFAULT 'pending',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        resolved_by INT NULL,
        resolved_at DATETIME NULL,
        INDEX (status), INDEX (user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    prEnsureMustChangeColumn($db);
}

function prEnsureMustChangeColumn(PDO $db): void
{
    $has = $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'must_change_password'")->fetchColumn();
    if ((int)$has === 0) {
        $db->exec("ALTER TABLE users ADD COLUMN must_change_password TINYINT(1) NOT NULL DEFAULT 0");
    }
}

function prPending(PDO $db): array
{
    return $db->query("SELECT r.id, r.user_id, r.note, r.ip_address, r.created_at, u.username, u.first_name, u.last_name, u.role
                       FROM password_reset_requests r JOIN users u ON u.id = r.user_id
                       WHERE r.status = 'pending' ORDER BY r.created_at")->fetchAll(PDO::FETCH_ASSOC);
}

function prClose(PDO $db, int $userId, string $status, ?int $requestId = null): void
{
    $sql = "UPDATE password_reset_requests SET status = ?, resolved_by = ?, resolved_at = NOW()
            WHERE status = 'pending' AND user_id = ?" . ($requestId ? " AND id = ?" : "");
    $params = [$status, $_SESSION['user_id'] ?? null, $userId];
    if ($requestId) {
        $params[] = $requestId;
    }
    $db->prepare($sql)->execute($params);
}

/** Where a signed-in user normally lands. */
function prHomeFor(string $role): string
{
    return $role === 'cashier' ? 'create_invoice.php' : 'dashboard.php';
}
