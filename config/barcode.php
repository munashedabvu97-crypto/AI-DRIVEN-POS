<?php
/**
 * Barcode matching shared by scanning (Database page and invoices) and product saving.
 *
 * The same product barcode is printed and read in several lengths: a UPC-A label scans as 12 digits,
 * the same code as EAN-13 has one leading 0, and supplier lists often store it as a 14-digit GTIN
 * with two leading zeros (e.g. 191206334308 = 0191206334308 = 00191206334308). Numeric barcodes are
 * therefore compared without their leading zeros; any other barcode must match exactly.
 */

/** Text a camera scan or a typed barcode is compared by: digits without leading zeros, otherwise the trimmed text. */
function posBarcodeKey(string $barcode): string
{
    $barcode = trim($barcode);
    if (preg_match('/^\d+$/', $barcode)) {
        $trimmed = ltrim($barcode, '0');
        return $trimmed === '' ? '0' : $trimmed;
    }
    return $barcode;
}

/**
 * The POS's own product QR codes hold JSON such as {"type":"product","id":106,"barcode":"123456789"}.
 * Returns [productId|null, barcode] for any scanned text.
 */
function posParseScannedCode(string $scanned): array
{
    $scanned = trim($scanned);
    if ($scanned !== '' && $scanned[0] === '{') {
        $qr = json_decode($scanned, true);
        if (is_array($qr) && ($qr['type'] ?? '') === 'product') {
            $id = (isset($qr['id']) && ctype_digit((string)$qr['id'])) ? (int)$qr['id'] : null;
            return [$id, trim((string)($qr['barcode'] ?? ''))];
        }
    }
    return [null, $scanned];
}

/**
 * Product whose barcode matches, active or archived (active and exact matches first), or null.
 * $excludeId skips one product (the one being edited) when checking for duplicates.
 */
function posFindProductByBarcode(PDO $db, string $barcode, ?int $excludeId = null): ?array
{
    $barcode = trim($barcode);
    if ($barcode === '') {
        return null;
    }
    $key = posBarcodeKey($barcode);
    $sql = "SELECT * FROM products
            WHERE (barcode = ? OR (? REGEXP '^[0-9]+$' AND barcode REGEXP '^[0-9]+$'
                                   AND IF(TRIM(LEADING '0' FROM barcode) = '', '0', TRIM(LEADING '0' FROM barcode)) = ?))";
    $params = [$barcode, $barcode, $key];
    if ($excludeId !== null) {
        $sql .= ' AND id <> ?';
        $params[] = $excludeId;
    }
    $sql .= ' ORDER BY is_active DESC, (barcode = ?) DESC, id LIMIT 1';
    $params[] = $barcode;
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}
