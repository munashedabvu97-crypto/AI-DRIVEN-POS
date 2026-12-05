<?php
/**
 * Product photo for the customer catalogue.
 *   catalogue_image.php?id=12&size=thumb|full
 * Public only for products the catalogue is showing (catalogue enabled, active, in stock).
 * Signed-in admins/managers can view any product photo (used by staff pages).
 * Thumbnails are resized once and cached in storage/catalogue_cache (not web-accessible).
 */

define('POS_PUBLIC_PAGE', true); // robots rule set below (config/session.php)
ob_start();
require_once __DIR__ . '/config/session.php';
require_once __DIR__ . '/includes/catalogue.php';
ob_end_clean();

$id = (int)($_GET['id'] ?? 0);
$size = ($_GET['size'] ?? 'thumb') === 'full' ? 'full' : 'thumb';
$staff = isLoggedIn() && hasRole(['admin', 'manager']);

$stmt = commDb()->prepare('SELECT image, is_active, stock_quantity FROM products WHERE id = ?');
$stmt->execute([$id]);
$product = $stmt->fetch();
$path = $product ? catalogueImagePath($product['image']) : null;

$public = $product && $path && catalogueSettings()['enabled']
    && (int)$product['is_active'] === 1 && (int)$product['stock_quantity'] > 0;
$visible = $public || ($product && $path && $staff);
if (!$visible) {
    header('X-Robots-Tag: noindex');
    http_response_code(404);
    exit;
}

$serve = $path;
$mime = mime_content_type($path) ?: 'image/jpeg';
if ($size === 'thumb' && function_exists('imagecreatefromstring')) {
    $cacheDir = __DIR__ . '/storage/catalogue_cache';
    if (!is_dir($cacheDir)) {
        @mkdir($cacheDir, 0750, true);
    }
    $cache = $cacheDir . '/' . $id . '_' . md5($path . filemtime($path)) . '.jpg';
    if (!is_file($cache)) {
        $info = @getimagesize($path);
        $src = $info ? @imagecreatefromstring((string)file_get_contents($path)) : false;
        if ($src) {
            $max = 640;
            $ratio = min(1, $max / max($info[0], $info[1]));
            $w = (int)round($info[0] * $ratio);
            $h = (int)round($info[1] * $ratio);
            $dst = imagecreatetruecolor($w, $h);
            imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255)); // flatten transparency onto white
            imagecopyresampled($dst, $src, 0, 0, 0, 0, $w, $h, $info[0], $info[1]);
            imagejpeg($dst, $cache, 82);
            imagedestroy($src);
            imagedestroy($dst);
        }
    }
    if (is_file($cache)) {
        $serve = $cache;
        $mime = 'image/jpeg';
    }
}

header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($serve));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: ' . ($public ? 'public' : 'private') . ', max-age=3600');
// Photos of products on the public catalogue may appear in image search; anything else stays private.
header('X-Robots-Tag: ' . ($public ? 'index' : 'noindex'));
readfile($serve);
