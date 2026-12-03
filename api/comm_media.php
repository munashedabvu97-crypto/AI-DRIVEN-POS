<?php
/**
 * Serves stored customer media (storage/communication is not web-accessible)
 * only to signed-in users with Communication Centre access.
 */

ob_start(); // discard stray whitespace from included config files so binary output is not corrupted
require_once __DIR__ . '/../config/session.php';
require_once __DIR__ . '/../includes/communication/repository.php';
ob_end_clean();

if (!isLoggedIn() || !commCan('view')) {
    http_response_code(403);
    exit;
}

$stmt = commDb()->prepare('SELECT storage_path, mime_type, file_name FROM comm_attachments WHERE id = ? AND download_status = \'stored\'');
$stmt->execute([(int)($_GET['id'] ?? 0)]);
$attachment = $stmt->fetch();
$path = $attachment ? commMediaAbsolutePath((string)$attachment['storage_path']) : null;
if (!$path) {
    http_response_code(404);
    exit;
}

$mime = (string)($attachment['mime_type'] ?: 'application/octet-stream');
$inline = (bool)preg_match('#^(image/(jpeg|png|gif|webp)|video/mp4|audio/(mpeg|mp4|aac|ogg))$#', $mime);
$name = $attachment['file_name'] ?: ('attachment.' . pathinfo($path, PATHINFO_EXTENSION));
$name = preg_replace('/[^\w.\- ]+/u', '_', $name);

header('Content-Type: ' . ($inline ? $mime : 'application/octet-stream'));
header('Content-Length: ' . filesize($path));
header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $name . '"');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; img-src 'self'; media-src 'self'; style-src 'unsafe-inline'");
header('Cache-Control: private, max-age=3600');
readfile($path);
