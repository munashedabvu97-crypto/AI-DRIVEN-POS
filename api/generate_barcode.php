<?php
/**
 * Returns a new unused product barcode (EAN-13, in-store "20" range) for the Add/Edit product forms.
 * GET, signed-in admin or manager only. Nothing is saved until the product form is submitted.
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/session.php';
require_once __DIR__ . '/../config/inventory.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');
if (!isLoggedIn()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Please sign in again.']);
    exit;
}
if (!hasRole(['admin', 'manager'])) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Only administrators and managers can create barcodes.']);
    exit;
}
try {
    $db = (new Database())->getConnection();
    echo json_encode(['success' => true, 'barcode' => generateUniqueBarcode($db)]);
} catch (Throwable $e) {
    error_log('Barcode generation failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Could not create a barcode. Please try again.']);
}
