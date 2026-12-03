<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/session.php';
require_once __DIR__ . '/../config/inventory.php';

header('Content-Type: application/json');

if (!isLoggedIn()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit();
}
if (!hasRole(['admin', 'manager'])) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'You are not authorized to change stock.']);
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Invalid request method']);
    exit();
}

if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Your session token has expired. Refresh and try again.']);
    exit();
}

$product_id = (int)($_POST['product_id'] ?? 0);
$action = $_POST['action'] ?? '';
$quantity = (int)($_POST['quantity'] ?? 0);
$notes = trim(is_string($_POST['notes'] ?? null) ? $_POST['notes'] : '');
$request_token = $_POST['request_token'] ?? '';

if ($product_id <= 0 || !in_array($action, ['stock_in', 'stock_out'], true) || $quantity <= 0
    || strlen($notes) > 500 || !is_string($request_token) || !preg_match('/^[a-f0-9]{64}$/', $request_token)) {
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => 'Invalid input data']);
    exit();
}

$db = null;
try {
    $database = new Database();
    $db = $database->getConnection();
    
    $db->beginTransaction();
    $adjustment = adjustProductStock(
        $db,
        $product_id,
        $action,
        $quantity,
        (int)$_SESSION['user_id'],
        $notes ?: 'Quick QR update via scanner',
        $request_token
    );
    
    $db->commit();
    if ($adjustment['duplicate']) {
        if ($adjustment['product_id'] !== $product_id
            || $adjustment['action'] !== $action
            || $adjustment['quantity'] !== $quantity
            || $adjustment['user_id'] !== (int)$_SESSION['user_id']) {
            throw new RuntimeException('This stock request token has already been used.');
        }

        echo json_encode([
            'success' => true,
            'message' => 'This stock update was already processed.',
            'data' => ['product_id' => $product_id, 'unchanged' => true]
        ]);
        exit();
    }

    logUserActivity('stock_updated', 'QR stock update for product ID: ' . $product_id);
    
    echo json_encode([
        'success' => true,
        'message' => 'Stock updated successfully',
        'data' => [
            'product_name' => $adjustment['product_name'],
            'old_stock' => $adjustment['stock_before'],
            'new_stock' => $adjustment['stock_after'],
            'action' => $action,
            'quantity' => $quantity
        ]
    ]);
    
} catch (Throwable $e) {
    if ($db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    
    error_log("Quick stock update error: " . $e->getMessage());
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => !($e instanceof PDOException)
            && ($e instanceof InvalidArgumentException || $e instanceof RuntimeException)
            ? $e->getMessage()
            : 'Stock update failed. Check the selected product and try again.'
    ]);
}