<?php
/**
 * Look up a product from a scanned (or typed) barcode or POS product QR code.
 *
 * GET barcode=<scanned text>            → for selling: only active products count as found.
 * GET barcode=<scanned text>&mode=manage → for the Database page (administrators): the full product,
 *                                         active or archived, so it can be edited, restocked or restored.
 *
 * Response: {success, status: "active"|"archived"|"not_found", product?, barcode, message?}
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/session.php';
require_once __DIR__ . '/../config/barcode.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');
if (!isLoggedIn()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Please sign in to look up products.']);
    exit;
}

$scanned = $_GET['barcode'] ?? '';
if (!is_string($scanned) || trim($scanned) === '' || strlen($scanned) > 500) {
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => 'Barcode is required']);
    exit;
}
$manage = ($_GET['mode'] ?? '') === 'manage';
if ($manage && !hasRole(['admin'])) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Only administrators can manage products.']);
    exit;
}

[$productId, $barcode] = posParseScannedCode($scanned);

try {
    $db = (new Database())->getConnection();

    $product = null;
    if ($productId !== null) {
        $stmt = $db->prepare('SELECT * FROM products WHERE id = ? LIMIT 1');
        $stmt->execute([$productId]);
        $product = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    if (!$product && $barcode !== '') {
        $product = posFindProductByBarcode($db, $barcode);
    }

    if (!$product) {
        echo json_encode(['success' => false, 'status' => 'not_found', 'barcode' => $barcode,
            'message' => 'No product has barcode ' . $barcode . '.']);
        exit;
    }

    $active = (int)$product['is_active'] === 1;
    $response = [
        'success' => $active || $manage,
        'status' => $active ? 'active' : 'archived',
        'barcode' => $barcode,
        // Fields the invoice cart uses.
        'product' => [
            'id' => (int)$product['id'],
            'product_name' => $product['product_name'],
            'price' => $product['price'],
            'stock_quantity' => (int)$product['stock_quantity'],
        ],
    ];
    if (!$active && !$manage) {
        $response['message'] = '"' . $product['product_name'] . '" is archived. An administrator can restore it on the Database page to sell it again.';
    }
    if ($manage) {
        // Same shape as the rows on the Database page, so the edit and stock forms can open directly.
        $response['product'] += [
            'description' => (string)$product['description'],
            'category_id' => $product['category_id'] === null ? '' : (string)$product['category_id'],
            'supplier_id' => $product['supplier_id'] === null ? '' : (string)$product['supplier_id'],
            'price' => number_format((float)$product['price'], 2, '.', ''),
            'cost_price' => number_format((float)$product['cost_price'], 2, '.', ''),
            'reorder_level' => (int)$product['reorder_level'],
            'barcode' => (string)$product['barcode'],
            'image' => (string)$product['image'],
            'is_active' => $active,
        ];
        $response['product']['price'] = number_format((float)$product['price'], 2, '.', '');
    }
    echo json_encode($response, JSON_UNESCAPED_UNICODE);
} catch (Exception $e) {
    http_response_code(500);
    error_log('get_product_by_barcode: ' . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'The product could not be looked up. Try again.']);
}
