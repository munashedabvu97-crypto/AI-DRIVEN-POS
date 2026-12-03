<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/session.php';

header('Content-Type: application/json');

if (!isLoggedIn()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit();
}

$query = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';

if (strlen($query) < 2) {
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => 'Query too short']);
    exit();
}

try {
    $database = new Database();
    $db = $database->getConnection();
    
    $search_term = "%{$query}%";
    
    $stmt = $db->prepare("
        SELECT p.id, p.product_name, p.barcode, p.stock_quantity, p.reorder_level, p.price, c.name as category_name
        FROM products p
        LEFT JOIN categories c ON p.category_id = c.id
        WHERE p.is_active = 1
          AND (p.product_name LIKE ? 
           OR p.barcode LIKE ?
           OR c.name LIKE ?)
        ORDER BY 
            CASE 
                WHEN p.product_name LIKE ? THEN 1
                WHEN p.barcode LIKE ? THEN 2
                ELSE 3
            END,
            p.product_name
        LIMIT 10
    ");
    
    $stmt->execute([$search_term, $search_term, $search_term, $search_term, $search_term]);
    $products = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    echo json_encode([
        'success' => true,
        'products' => $products
    ]);
    
} catch (Exception $e) {
    error_log("Search products error: " . $e->getMessage());
    echo json_encode([
        'success' => false,
        'message' => 'Search error'
    ]);
}