<?php
/**
 * Product photos & catalogue settings (JSON).
 *   POST action=upload          product_id, image (file)      — admin/manager
 *   POST action=remove          product_id                    — admin/manager
 *   POST action=save_settings   catalogue_* fields            — admin only
 */

ob_start();
require_once __DIR__ . '/../config/session.php';
require_once __DIR__ . '/../config/file_handler.php';
require_once __DIR__ . '/../includes/catalogue.php';
ob_end_clean();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');

function photoRespond(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

if (!isLoggedIn()) {
    photoRespond(401, ['error' => 'Please sign in again.']);
}
if (!hasRole(['admin', 'manager'])) {
    photoRespond(403, ['error' => 'Only administrators and managers can manage product photos.']);
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    photoRespond(405, ['error' => 'POST required.']);
}
if (!verifyCSRFToken($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? ''))) {
    photoRespond(403, ['error' => 'Your session has expired. Refresh the page and try again.']);
}

$db = commDb();
$userId = (int)$_SESSION['user_id'];
$action = (string)($_POST['action'] ?? '');
$uploadDir = realpath(__DIR__ . '/../uploads') . DIRECTORY_SEPARATOR;

try {
    switch ($action) {
        case 'upload': {
            $productId = (int)($_POST['product_id'] ?? 0);
            $stmt = $db->prepare('SELECT id, product_name, image FROM products WHERE id = ?');
            $stmt->execute([$productId]);
            $product = $stmt->fetch();
            if (!$product) {
                photoRespond(404, ['error' => 'Product not found.']);
            }
            if (empty($_FILES['image']) || ($_FILES['image']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                photoRespond(422, ['error' => 'Choose a photo to upload.']);
            }
            $handler = new FileHandler(null, $uploadDir);
            try {
                $filename = $handler->uploadImage($_FILES['image'], 'product_');
            } catch (Exception $e) {
                photoRespond(422, ['error' => $e->getMessage()]);
            }
            catalogueResizeImage($uploadDir . $filename);
            $db->prepare('UPDATE products SET image = ? WHERE id = ?')->execute([$filename, $productId]);
            if (!empty($product['image']) && $product['image'] !== $filename && catalogueImagePath($product['image'])) {
                $handler->deleteFile($product['image']);
            }
            logUserActivity('product_photo_updated', 'Photo updated for ' . $product['product_name'] . ' (ID ' . $productId . ')');
            photoRespond(200, ['ok' => true, 'message' => 'Photo saved for ' . $product['product_name'] . '.', 'url' => 'catalogue_image.php?id=' . $productId . '&size=thumb&v=' . time()]);
        }

        case 'remove': {
            $productId = (int)($_POST['product_id'] ?? 0);
            $stmt = $db->prepare('SELECT id, product_name, image FROM products WHERE id = ?');
            $stmt->execute([$productId]);
            $product = $stmt->fetch();
            if (!$product) {
                photoRespond(404, ['error' => 'Product not found.']);
            }
            $db->prepare('UPDATE products SET image = NULL WHERE id = ?')->execute([$productId]);
            if (!empty($product['image']) && catalogueImagePath($product['image'])) {
                (new FileHandler(null, $uploadDir))->deleteFile($product['image']);
            }
            logUserActivity('product_photo_removed', 'Photo removed for ' . $product['product_name'] . ' (ID ' . $productId . ')');
            photoRespond(200, ['ok' => true, 'message' => 'Photo removed.']);
        }

        case 'save_settings': {
            if (!isAdmin()) {
                photoRespond(403, ['error' => 'Only administrators can change catalogue settings.']);
            }
            $whatsapp = commDigits((string)($_POST['catalogue_whatsapp'] ?? ''));
            if ($whatsapp !== '' && (strlen($whatsapp) < 8 || strlen($whatsapp) > 15)) {
                photoRespond(422, ['error' => 'Enter the WhatsApp number in international format, e.g. 263771234567.']);
            }
            $values = [
                'catalogue_enabled' => !empty($_POST['catalogue_enabled']) ? '1' : '0',
                'catalogue_show_prices' => !empty($_POST['catalogue_show_prices']) ? '1' : '0',
                'catalogue_require_photo' => !empty($_POST['catalogue_require_photo']) ? '1' : '0',
                'catalogue_stock_display' => ($_POST['catalogue_stock_display'] ?? '') === 'exact' ? 'exact' : 'status',
                'catalogue_title' => mb_substr(trim((string)($_POST['catalogue_title'] ?? '')), 0, 80) ?: null,
                'catalogue_intro' => mb_substr(trim((string)($_POST['catalogue_intro'] ?? '')), 0, 200) ?: null,
                'catalogue_whatsapp' => $whatsapp ?: null,
            ];
            foreach ($values as $key => $value) {
                commSaveSetting($key, $value, $userId);
            }
            logUserActivity('catalogue_settings_updated', 'Customer catalogue ' . ($values['catalogue_enabled'] === '1' ? 'enabled' : 'disabled'));
            photoRespond(200, ['ok' => true, 'message' => $values['catalogue_enabled'] === '1'
                ? 'Saved. The customer catalogue is now live.'
                : 'Saved. The customer catalogue is switched off.']);
        }

        default:
            photoRespond(400, ['error' => 'Unknown action.']);
    }
} catch (Throwable $e) {
    error_log('Product photo API error: ' . $e->getMessage());
    photoRespond(500, ['error' => 'Something went wrong. The error was logged.']);
}
