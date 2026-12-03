<?php
/**
 * Customer product catalogue: settings, product queries and safe image lookup.
 * Only customer-safe fields are ever returned (never cost price, supplier or archived items).
 */

require_once __DIR__ . '/communication/bootstrap.php';

const CATALOGUE_UPLOAD_DIR = __DIR__ . '/../uploads';

function catalogueSettings(): array
{
    $waDefault = '';
    try {
        $phone = commDb()->query("SELECT display_phone FROM comm_accounts WHERE platform = 'whatsapp' AND status <> 'disconnected' ORDER BY connected_at DESC LIMIT 1")->fetchColumn();
        $waDefault = commDigits((string)$phone);
    } catch (Throwable $e) {
        // Communication tables may not exist yet.
    }
    return [
        'enabled' => commSetting('catalogue_enabled', '0') === '1',
        'title' => commSetting('catalogue_title') ?: (commSetting('business_name') ?: 'Our Products'),
        'intro' => commSetting('catalogue_intro') ?: 'Browse what we currently have in stock.',
        'show_prices' => commSetting('catalogue_show_prices', '1') === '1',
        'stock_display' => in_array(commSetting('catalogue_stock_display', 'status'), ['status', 'exact'], true) ? commSetting('catalogue_stock_display', 'status') : 'status',
        'require_photo' => commSetting('catalogue_require_photo', '0') === '1',
        'whatsapp' => commDigits(commSetting('catalogue_whatsapp') ?: $waDefault),
        'currency' => commCurrency(),
        'location' => commSetting('business_location') ?: '',
        'hours' => commSetting('business_hours') ?: '',
    ];
}

/** Absolute path of a product's photo, only if it is a real image file inside uploads/. */
function catalogueImagePath(?string $image): ?string
{
    if ($image === null || $image === '') {
        return null;
    }
    $name = basename(str_replace('\\', '/', $image));
    if ($name !== $image || !preg_match('/\.(jpe?g|png|gif|webp)$/i', $name)) {
        return null;
    }
    $path = CATALOGUE_UPLOAD_DIR . '/' . $name;
    return is_file($path) ? $path : null;
}

/** Products shown to customers: active, in stock, optionally with a photo. */
function catalogueProducts(PDO $db, array $settings): array
{
    $rows = $db->query(
        "SELECT p.id, p.product_name, p.price, p.stock_quantity, p.reorder_level, p.image, p.date_added, c.id AS category_id, c.name AS category_name
         FROM products p LEFT JOIN categories c ON c.id = p.category_id
         WHERE p.is_active = 1 AND p.stock_quantity > 0
         ORDER BY c.name IS NULL, c.name, p.product_name"
    )->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($rows as $r) {
        $hasPhoto = catalogueImagePath($r['image']) !== null;
        if ($settings['require_photo'] && !$hasPhoto) {
            continue;
        }
        $stock = (int)$r['stock_quantity'];
        $low = $stock <= max(1, (int)$r['reorder_level']);
        $out[] = [
            'id' => (int)$r['id'],
            'name' => $r['product_name'],
            'category' => $r['category_name'] ?: 'Other',
            'category_id' => $r['category_id'] !== null ? (int)$r['category_id'] : 0,
            'price' => $settings['show_prices'] ? number_format((float)$r['price'], 2, '.', '') : null,
            'availability' => $settings['stock_display'] === 'exact'
                ? $stock . ' in stock'
                : ($low ? 'Only a few left' : 'In stock'),
            'low' => $low,
            'photo' => $hasPhoto,
            'is_new' => strtotime((string)$r['date_added']) > time() - 14 * 86400,
        ];
    }
    return $out;
}

/** Public catalogue URL (uses APP_BASE_URL when configured so the link works for customers). */
function catalogueUrl(): string
{
    return commBaseUrl() . '/catalogue.php';
}

/**
 * Downscale a stored product photo to at most $max px on the longest side (keeps format).
 * Large phone photos load slowly for customers; originals above the limit are replaced.
 */
function catalogueResizeImage(string $path, int $max = 1600): void
{
    if (!function_exists('imagecreatefromstring')) {
        return;
    }
    $info = @getimagesize($path);
    if (!$info || max($info[0], $info[1]) <= $max) {
        return;
    }
    $src = @imagecreatefromstring((string)file_get_contents($path));
    if (!$src) {
        return;
    }
    $ratio = $max / max($info[0], $info[1]);
    $w = (int)round($info[0] * $ratio);
    $h = (int)round($info[1] * $ratio);
    $dst = imagecreatetruecolor($w, $h);
    if (in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_GIF], true)) {
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
    }
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $w, $h, $info[0], $info[1]);
    switch ($info[2]) {
        case IMAGETYPE_PNG: imagepng($dst, $path, 6); break;
        case IMAGETYPE_WEBP: imagewebp($dst, $path, 85); break;
        case IMAGETYPE_GIF: imagegif($dst, $path); break;
        default: imagejpeg($dst, $path, 85);
    }
    imagedestroy($src);
    imagedestroy($dst);
}
