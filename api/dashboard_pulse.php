<?php
/**
 * Dashboard change detector: returns a fingerprint of the records the dashboard shows.
 * The dashboard polls this (only while visible) and refreshes its figures when it changes.
 * Read-only; returns no business data.
 */
ob_start();
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/session.php';
require_once __DIR__ . '/../includes/dashboard_data.php';
ob_end_clean();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');

if (!isLoggedIn()) {
    http_response_code(401);
    echo json_encode(['error' => 'Please sign in again.']);
    exit;
}
if (!in_array($_SESSION['role'] ?? '', ['admin', 'manager', 'viewer'], true)) {
    http_response_code(403);
    echo json_encode(['error' => 'Access denied.']);
    exit;
}
session_write_close(); // never hold the session lock while querying

try {
    echo json_encode(['signature' => dashSignature((new Database())->getConnection())]);
} catch (Throwable $e) {
    error_log('Dashboard pulse failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Could not check for changes.']);
}
