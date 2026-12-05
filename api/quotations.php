<?php
/**
 * Quotations API (signed-in staff only).
 *   POST {action:"create", customer_name, customer_phone, items:[{product_id, quantity}]} → saves the quotation
 *   POST {action:"set_status", id, status:"accepted"|"declined"} → records the customer's answer
 *   GET  ?id=N → the quotation with its items, message and WhatsApp link
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/session.php';
require_once __DIR__ . '/../config/inventory.php';
require_once __DIR__ . '/../config/quotations.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function quoteRespond(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if (!isLoggedIn()) {
    quoteRespond(401, ['success' => false, 'message' => 'Please sign in to use quotations.']);
}
requireRole(['admin', 'manager', 'cashier']);

$db = (new Database())->getConnection();

function loadQuotation(PDO $db, int $id): ?array
{
    $stmt = $db->prepare('SELECT * FROM quotations WHERE id = ?');
    $stmt->execute([$id]);
    $quote = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$quote) {
        return null;
    }
    $items = $db->prepare('SELECT product_id, product_name, quantity, unit_price, line_total FROM quotation_items WHERE quotation_id = ? ORDER BY id');
    $items->execute([$id]);
    $quote['items'] = $items->fetchAll(PDO::FETCH_ASSOC);
    return $quote;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $quote = $id ? loadQuotation($db, (int)$id) : null;
    if (!$quote) {
        quoteRespond(404, ['success' => false, 'message' => 'Quotation not found.']);
    }
    $quote['expired'] = $quote['valid_until'] < date('Y-m-d');
    $message = quotationMessage($quote);
    quoteRespond(200, ['success' => true, 'quotation' => $quote, 'message' => $message,
        'whatsapp_link' => quotationWhatsAppLink($quote['customer_phone'], $message)]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    quoteRespond(405, ['success' => false, 'message' => 'Use GET or POST.']);
}
if (!verifyCSRFToken($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) {
    quoteRespond(403, ['success' => false, 'message' => 'Your session expired. Refresh the page and try again.']);
}

$raw = file_get_contents('php://input');
$input = is_string($raw) && strlen($raw) <= 20000 ? json_decode($raw, true) : null;
if (!is_array($input)) {
    quoteRespond(400, ['success' => false, 'message' => 'The request is not valid.']);
}
$action = $input['action'] ?? '';
$userId = (int)$_SESSION['user_id'];

try {
    if ($action === 'create') {
        $name = is_string($input['customer_name'] ?? null) ? mb_substr(trim($input['customer_name']), 0, 255) : '';
        $phone = is_string($input['customer_phone'] ?? null) ? mb_substr(trim($input['customer_phone']), 0, 30) : '';
        $items = [];
        $seen = [];
        foreach ((array)($input['items'] ?? []) as $item) {
            $pid = filter_var($item['product_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $qty = filter_var($item['quantity'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000000]]);
            if ($pid === false || $qty === false || in_array($pid, $seen, true)) {
                quoteRespond(422, ['success' => false, 'message' => 'Each product must appear once with a whole-number quantity.']);
            }
            $seen[] = $pid;
            $items[] = ['product_id' => $pid, 'quantity' => $qty];
        }
        $db->beginTransaction();
        $quote = createQuotation($db, $items, $name, $phone, $userId);
        $db->commit();
        logUserActivity('quotation_created', 'Quotation ' . $quote['quote_number'] . ' for ' . ($name !== '' ? $name : 'a customer'));
        $message = quotationMessage($quote);
        quoteRespond(200, ['success' => true, 'id' => $quote['id'], 'quote_number' => $quote['quote_number'],
            'message' => $message, 'whatsapp_link' => quotationWhatsAppLink($phone, $message)]);
    }

    if ($action === 'set_status') {
        $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $status = $input['status'] ?? '';
        if (!$id || !in_array($status, ['accepted', 'declined'], true)) {
            quoteRespond(422, ['success' => false, 'message' => 'Choose accepted or declined.']);
        }
        $stmt = $db->prepare("UPDATE quotations SET status = ? WHERE id = ? AND status IN ('sent', 'accepted', 'declined')");
        $stmt->execute([$status, (int)$id]);
        if ($stmt->rowCount() === 0) {
            quoteRespond(409, ['success' => false, 'message' => 'This quotation has already been converted or cannot change.']);
        }
        quoteRespond(200, ['success' => true]);
    }

    quoteRespond(422, ['success' => false, 'message' => 'Choose a valid quotation action.']);
} catch (InvalidArgumentException | RuntimeException $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    quoteRespond(422, ['success' => false, 'message' => $e->getMessage()]);
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    error_log('Quotation error: ' . $e->getMessage());
    quoteRespond(500, ['success' => false, 'message' => 'The quotation could not be saved. Please try again.']);
}
