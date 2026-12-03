<?php
/**
 * Communication Centre permissions.
 *
 *   view   – read conversations and customer details
 *   reply  – send replies, use the AI assistant, assign / update conversations
 *   manage – connect / disconnect Facebook and WhatsApp, edit settings, grant staff access
 *
 * Defaults: admin = all; manager = view + reply.
 * Cashiers and viewers have no access unless an administrator grants
 * comm_view or comm_reply (stored in the existing user_permissions table).
 */

require_once __DIR__ . '/../../config/database.php';

function commUserGrants(int $userId): array
{
    static $cache = [];
    if (!isset($cache[$userId])) {
        $cache[$userId] = [];
        try {
            $stmt = (new Database())->getConnection()->prepare(
                "SELECT permission FROM user_permissions WHERE user_id = ? AND permission IN ('comm_view','comm_reply')"
            );
            $stmt->execute([$userId]);
            $cache[$userId] = $stmt->fetchAll(PDO::FETCH_COLUMN);
        } catch (Throwable $e) {
            error_log('Communication permission lookup failed: ' . $e->getMessage());
        }
    }
    return $cache[$userId];
}

function commCan(string $ability): bool
{
    if (!isset($_SESSION['user_id'], $_SESSION['role'])) {
        return false;
    }
    $role = $_SESSION['role'];
    if ($role === 'admin') {
        return true;
    }
    if ($ability === 'manage') {
        return false;
    }
    if ($role === 'manager') {
        return in_array($ability, ['view', 'reply'], true);
    }
    $grants = commUserGrants((int)$_SESSION['user_id']);
    if ($ability === 'reply') {
        return in_array('comm_reply', $grants, true);
    }
    if ($ability === 'view') {
        return in_array('comm_view', $grants, true) || in_array('comm_reply', $grants, true);
    }
    return false;
}

/** For pages: redirect to login or stop with 403. */
function commRequirePage(string $ability): void
{
    requireLogin();
    if (!commCan($ability)) {
        logUserActivity('access_denied', 'Communication Centre (' . $ability . ') blocked for role ' . ($_SESSION['role'] ?? 'unknown'));
        http_response_code(403);
        exit('Access denied. Your account does not have permission to use this part of the Communication Centre.');
    }
}
