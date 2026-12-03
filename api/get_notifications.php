<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/session.php';

header('Content-Type: application/json');

if (!isLoggedIn()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit();
}
if (!hasRole(['admin', 'manager', 'viewer'])) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'You are not authorized to view notifications.']);
    exit();
}

$database = new Database();
$db = $database->getConnection();

$low_stock_count = 0;
$out_of_stock_count = 0;

try {
    $low_stock_stmt = $db->query("SELECT COUNT(*) FROM products WHERE is_active = 1 AND stock_quantity <= reorder_level AND stock_quantity > 0");
    if ($low_stock_stmt) {
        $low_stock_count = $low_stock_stmt->fetchColumn();
    }

    $out_of_stock_stmt = $db->query("SELECT COUNT(*) FROM products WHERE is_active = 1 AND stock_quantity = 0");
    if ($out_of_stock_stmt) {
        $out_of_stock_count = $out_of_stock_stmt->fetchColumn();
    }
} catch (Exception $e) {
    // If the table doesn't exist, we can just return 0 notifications
    // This prevents errors on a fresh install
}

$total_notifications = $low_stock_count + $out_of_stock_count;

echo json_encode([
    'low_stock_count' => $low_stock_count,
    'out_of_stock_count' => $out_of_stock_count,
    'total_notifications' => $total_notifications
]);
