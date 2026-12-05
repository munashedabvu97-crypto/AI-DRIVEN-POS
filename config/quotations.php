<?php
/**
 * Quotations: price offers sent to customers. They do not change stock. Stock is only reduced when a
 * quotation is accepted and converted into a sale at Checkout.
 */

const QUOTE_VALID_DAYS = 30;

/** Creates a quotation from validated cart lines [{product_id, quantity}]. Returns the saved quotation. */
function createQuotation(PDO $db, array $lines, string $customerName, ?string $phone, int $userId, string $notes = ''): array
{
    if (!$db->inTransaction()) {
        throw new LogicException('A quotation must be saved inside a transaction.');
    }
    if (!$lines || count($lines) > 100) {
        throw new InvalidArgumentException('Add between 1 and 100 products to the quotation.');
    }
    $customerName = trim($customerName);

    $productStmt = $db->prepare('SELECT id, product_name, price, stock_quantity, is_active FROM products WHERE id = ? FOR UPDATE');
    $items = [];
    $total = 0.0;
    foreach ($lines as $line) {
        $productStmt->execute([(int)$line['product_id']]);
        $product = $productStmt->fetch(PDO::FETCH_ASSOC);
        if (!$product || (int)$product['is_active'] !== 1) {
            throw new RuntimeException('A product on this quotation is not available for sale. Remove it and try again.');
        }
        $qty = (int)$line['quantity'];
        if ($qty < 1) {
            throw new InvalidArgumentException('Quantities must be at least 1.');
        }
        // The quotation shows the price today; it does not hold stock.
        $unit = round((float)$product['price'], 2);
        $lineTotal = round($unit * $qty, 2);
        $total += $lineTotal;
        $items[] = [
            'product_id' => (int)$product['id'],
            'product_name' => (string)$product['product_name'],
            'quantity' => $qty,
            'unit_price' => $unit,
            'line_total' => $lineTotal,
            'stock_now' => (int)$product['stock_quantity'],
        ];
    }
    $total = round($total, 2);

    $number = '';
    for ($attempt = 0; $attempt < 10 && $number === ''; $attempt++) {
        $candidate = 'Q-' . date('Ymd') . '-' . str_pad((string)random_int(1, 9999), 4, '0', STR_PAD_LEFT);
        $check = $db->prepare('SELECT COUNT(*) FROM quotations WHERE quote_number = ?');
        $check->execute([$candidate]);
        if ((int)$check->fetchColumn() === 0) {
            $number = $candidate;
        }
    }
    if ($number === '') {
        throw new RuntimeException('A quotation number could not be created. Try again.');
    }

    $validUntil = date('Y-m-d', strtotime('+' . QUOTE_VALID_DAYS . ' days'));
    $db->prepare('INSERT INTO quotations (quote_number, customer_name, customer_phone, subtotal, total_amount, status, valid_until, notes, created_by)
                  VALUES (?, ?, ?, ?, ?, \'sent\', ?, ?, ?)')
       ->execute([$number, $customerName, $phone ?: null, $total, $total, $validUntil, $notes !== '' ? $notes : null, $userId]);
    $quoteId = (int)$db->lastInsertId();

    $itemStmt = $db->prepare('INSERT INTO quotation_items (quotation_id, product_id, product_name, quantity, unit_price, line_total)
                              VALUES (?, ?, ?, ?, ?, ?)');
    foreach ($items as $item) {
        $itemStmt->execute([$quoteId, $item['product_id'], $item['product_name'], $item['quantity'], $item['unit_price'], $item['line_total']]);
    }

    return [
        'id' => $quoteId,
        'quote_number' => $number,
        'customer_name' => $customerName,
        'customer_phone' => $phone ?: '',
        'total_amount' => $total,
        'valid_until' => $validUntil,
        'items' => $items,
    ];
}

/** The quotation as one WhatsApp message, written by the seller to the customer. */
function quotationMessage(array $quote): string
{
    $money = static fn(float $n): string => '$' . number_format($n, 2, '.', '');
    $validUntil = date('j M Y', strtotime($quote['valid_until']));
    $lines = [
        ($quote['customer_name'] !== '' ? 'Hello ' . $quote['customer_name'] . ',' : 'Hello,') . ' here is your quotation from Classic POS (' . $quote['quote_number'] . ', ' . date('j M Y') . '):',
        '',
    ];
    foreach ($quote['items'] as $item) {
        $lines[] = '- ' . $item['product_name'] . ' × ' . $item['quantity'] . ' @ ' . $money((float)$item['unit_price']) . ' = ' . $money((float)$item['line_total']);
    }
    $lines[] = '';
    $lines[] = 'Total: ' . $money((float)$quote['total_amount']);
    $lines[] = '';
    $lines[] = 'This quotation is valid until ' . $validUntil . '. Reply to accept, and tell us your payment method and delivery details.';
    $lines[] = 'Stock is confirmed when you accept.';
    return implode("\n", $lines);
}

/** wa.me link that opens WhatsApp with the message ready to send. Without a valid phone, WhatsApp asks for the contact. */
function quotationWhatsAppLink(?string $phone, string $message): string
{
    $digits = preg_replace('/\D/', '', (string)$phone);
    $to = strlen($digits) >= 8 && strlen($digits) <= 15 ? $digits : '';
    return 'https://wa.me/' . $to . '?text=' . rawurlencode($message);
}
