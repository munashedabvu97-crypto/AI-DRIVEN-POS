<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/session.php';

header('Content-Type: application/json');
if (!isLoggedIn()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Please sign in to look up products.']);
    exit;
}

$barcode = $_GET['barcode'] ?? '';

if (!is_string($barcode) || trim($barcode) === '') {
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => 'Barcode is required']);
    exit;
}
$barcode = trim($barcode);

// The POS's own product QR codes (QR Codes page) hold JSON such as {"type":"product","id":106,"barcode":"123456789"},
// so a camera scan of one returns that text rather than a bare barcode. Accept both.
$productId = null;
if ($barcode[0] === '{') {
    $qr = json_decode($barcode, true);
    if (is_array($qr) && ($qr['type'] ?? '') === 'product') {
        $productId = (isset($qr['id']) && ctype_digit((string)$qr['id'])) ? (int)$qr['id'] : null;
        $barcode = trim((string)($qr['barcode'] ?? ''));
    }
}

try {
    $database = new Database();
    $db = $database->getConnection();

    $product = false;
    if ($productId !== null) {
        $stmt = $db->prepare("SELECT * FROM products WHERE id = ? AND is_active = 1 LIMIT 1");
        $stmt->execute([$productId]);
        $product = $stmt->fetch(PDO::FETCH_ASSOC);
    }
    if (!$product && $barcode !== '') {
        $stmt = $db->prepare("SELECT * FROM products WHERE barcode = ? AND is_active = 1 LIMIT 1");
        $stmt->execute([$barcode]);
        $product = $stmt->fetch(PDO::FETCH_ASSOC);
    }
    // Cameras read the printed code (EAN-13 "0195236160452", UPC-A "195236160452") while the stored value
    // may be the 14-digit GTIN "00195236160452": for numeric codes, match ignoring leading zeros.
    if (!$product && ctype_digit($barcode) && ltrim($barcode, '0') !== '') {
        $stmt = $db->prepare("SELECT * FROM products WHERE TRIM(LEADING '0' FROM barcode) = ? AND is_active = 1 ORDER BY id LIMIT 1");
        $stmt->execute([ltrim($barcode, '0')]);
        $product = $stmt->fetch(PDO::FETCH_ASSOC);
    }
    
    if ($product) {
        // Enforce the expected mapping for Invoice Cart
        echo json_encode([
            'success' => true,
            'product' => [
                'id' => $product['id'],
                'product_name' => $product['product_name'],
                'price' => $product['price'],
                'stock_quantity' => $product['stock_quantity']
            ]
        ]);
    } else {
        echo json_encode(['success' => false, 'message' => 'Product not found']);
    }
} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => 'Database error: ' . $e->getMessage()]);
}
?>
