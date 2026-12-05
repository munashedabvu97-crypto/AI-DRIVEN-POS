<?php
header('Content-Type: application/json');

// Connect to database
require_once __DIR__ . '/../config/session.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/inventory.php';
require_once __DIR__ . '/brave_search.php';
require_once __DIR__ . '/business_intelligence.php';
require_once __DIR__ . '/openai_synthesis.php';
require_once __DIR__ . '/research_assistant.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Use POST to send a chatbot message.']);
    exit;
}

if (!isLoggedIn()) {
    http_response_code(401);
    echo json_encode(['error' => 'Please sign in to use the assistant.']);
    exit;
}

if (!verifyCSRFToken($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) {
    http_response_code(403);
    echo json_encode(['error' => 'Your session token has expired. Refresh the page and try again.']);
    exit;
}

if (!hasRole(['admin', 'manager'])) {
    http_response_code(403);
    echo json_encode(['error' => 'The inventory assistant is available to administrators and managers only.']);
    exit;
}

$rawInput = file_get_contents('php://input');
if (strlen($rawInput) > 8192) {
    http_response_code(413);
    echo json_encode(['error' => 'The chatbot request is too large.']);
    exit;
}

$input = json_decode($rawInput, true);
if (!is_array($input)) {
    http_response_code(400);
    echo json_encode(['error' => 'The chatbot request must contain valid JSON.']);
    exit;
}

$original_question = trim((string)($input['query'] ?? ''));

// Connection check from the chat widget: answer at once (no database, AI or web search).
if ($original_question === 'ping') {
    session_write_close();
    echo json_encode(['ok' => true, 'pong' => true]);
    exit;
}

// The assistant only reads the session. Release the session lock now so that slow work below
// (web search, AI) never makes the user's other clicks and pages wait in a queue.
session_write_close();

if ($original_question === '' || strlen($original_question) > 500) {
    http_response_code(422);
    echo json_encode(['error' => 'Enter a question up to 500 characters long.']);
    exit;
}

$database = new Database();
$db = $database->getConnection();

// Get the user's question and chat history
$user_question = strtolower($original_question);
$chat_history = [];
$provided_history = $input['history'] ?? [];
if (is_array($provided_history)) {
    foreach (array_slice($provided_history, -8) as $message) {
        if (!is_array($message)
            || !in_array($message['type'] ?? '', ['user', 'bot'], true)
            || !isset($message['message'])
            || !is_string($message['message'])) {
            continue;
        }
        $chat_history[] = [
            'type' => $message['type'],
            'message' => substr(trim($message['message']), 0, 500)
        ];
    }
}

$bot_response = '';
$research_result = null;
$research_mode = isBusinessResearchQuestion($original_question, $chat_history)
    ? getBusinessResearchMode($original_question)
    : null;

// Context-aware responses based on chat history
$context = '';
if (!empty($chat_history)) {
    $recent_messages = array_slice($chat_history, -3);
    foreach ($recent_messages as $msg) {
        if ($msg['type'] === 'user') {
            $context .= $msg['message'] . ' ';
        }
    }
}

// Enhanced pattern matching with context awareness
/** Remove question words around a product name: "nike air max 90 do we have?" -> "nike air max 90". */
function cleanProductSearchTerm(string $term): string
{
    $term = strtolower($term);
    $term = preg_replace('/[?!.,]+/', ' ', $term);
    $term = preg_replace('/\b(do we have|do you have|have we got|have you got|are there|is there|are|is|we|in stock|instock|available|left|remaining|still|units? of|pairs? of|pieces? of|boxes? of|the|any|some|please|currently|right now|now)\b/', ' ', $term);
    // Trailing extra questions: "crocs and what is the price" -> "crocs"
    $term = preg_replace('/\b(and|also|plus|with)\b\s+(what|how|whats|what\'s|the|its|their|price|cost|stock).*$/', ' ', $term);
    $term = preg_replace('/\b(how many|how much|what|whats|what\'s|price|prices|cost|costs|selling|sell|for|of|do|does|did|have|has|got|they|it|its|and|our|my|much|many|units?|pieces?|pairs?|how|check|show|me|tell|about)\b/', ' ', $term);
    return trim(preg_replace('/\s+/', ' ', $term));
}

/**
 * Products whose name contains every meaningful word of the question ("price of nike air max" -> Nike Air Max 90, 270).
 * Used for price questions so POS prices are answered from the database before searching the web.
 */
function findProductsByAllWords(PDO $db, string $question, int $limit = 5): array
{
    $words = array_values(array_filter(explode(' ', cleanProductSearchTerm($question)), static fn($w) => strlen($w) >= 2));
    if (!$words || count($words) > 6) {
        return [];
    }
    $where = implode(' AND ', array_fill(0, count($words), 'product_name LIKE ?'));
    $stmt = $db->prepare("SELECT id, product_name, stock_quantity, price, is_active FROM products WHERE $where
                          ORDER BY is_active DESC, LENGTH(product_name) LIMIT " . (int)$limit);
    $stmt->execute(array_map(static fn($w) => '%' . $w . '%', $words));
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/** "what is in stock", "what do we have", "show available products", "list stock" — no specific product named. */
function isStockSummaryRequest(string $question): bool
{
    if (!preg_match('/\b(in stock|available|stock|do we have|we have|inventory)\b/i', $question)) {
        return false;
    }
    $rest = strtolower(preg_replace('/[?!.,]+/', ' ', $question));
    $rest = preg_replace('/\b(what|whats|what\'s|which|show|list|tell|me|us|all|the|our|my|is|are|do|does|we|have|got|in|stock|available|currently|right|now|products?|items?|things|goods|inventory|everything|there|of|please|can|you|see|view|level|levels)\b/', ' ', $rest);
    return trim($rest) === '';
}

function buildStockSummary(PDO $db): string
{
    $rows = $db->query('SELECT product_name, stock_quantity, reorder_level FROM products WHERE is_active = 1 AND stock_quantity > 0 ORDER BY stock_quantity DESC, product_name LIMIT 10')->fetchAll(PDO::FETCH_ASSOC);
    $totals = $db->query('SELECT SUM(is_active = 1 AND stock_quantity > 0) AS in_stock, SUM(is_active = 1 AND stock_quantity > 0) AS n, COALESCE(SUM(CASE WHEN is_active = 1 THEN stock_quantity END), 0) AS units, SUM(is_active = 0) AS archived, SUM(is_active = 1) AS active FROM products')->fetch(PDO::FETCH_ASSOC);
    if (!$rows) {
        if ((int)$totals['active'] === 0 && (int)$totals['archived'] > 0) {
            return "🗄️ All " . (int)$totals['archived'] . " products are **archived**, so nothing is currently on sale.\n\n"
                . "Restore the products you still sell on the **Products** page and I'll show their stock here.";
        }
        return "📦 No active products have stock right now. Use **Inventory → Stock In** to add stock.";
    }
    $out = "📦 **In stock now** — " . (int)$totals['in_stock'] . " products, " . number_format((int)$totals['units']) . " units in total\n\n";
    foreach ($rows as $r) {
        $flag = (int)$r['stock_quantity'] <= (int)$r['reorder_level'] ? ' ⚠️ low' : '';
        $out .= "• " . $r['product_name'] . " — " . (int)$r['stock_quantity'] . " units" . $flag . "\n";
    }
    if ((int)$totals['in_stock'] > count($rows)) {
        $out .= "\n…and " . ((int)$totals['in_stock'] - count($rows)) . " more. Ask about a product by name, e.g. **how many Nike Air Max 90 do we have**.";
    }
    if ((int)$totals['archived'] > 0) {
        $out .= "\n\n(" . (int)$totals['archived'] . " archived products are not included.)";
    }
    return $out;
}

function matchesPattern($query, $patterns) {
    foreach ($patterns as $pattern) {
        if (preg_match($pattern, $query)) {
            return true;
        }
    }
    return false;
}

// Product lookup patterns
$stock_patterns = [
    '/check\s+(stock|inventory|quantity)\s+(.+)/i',
    '/how\s+many\s+(.+)/i',
    '/stock\s+(for|of)\s+(.+)/i',
    '/do\s+we\s+have\s+(.+)/i',
    '/(.+)\s+(available|in\s+stock)/i'
];

// Reservation patterns  
$reserve_patterns = [
    '/reserve\s+(\d+)(?:\s+(\d+))?/i',
    '/book\s+(\d+)(?:\s+(\d+))?/i',
    '/hold\s+(\d+)(?:\s+(\d+))?/i'
];

// Check if user wants to look up a product
if ($research_mode !== null) {
    $research_result = runBusinessResearchAssistant($db, $original_question, $chat_history);
    $bot_response = $research_result['response'];
}
elseif (($analytics_response = answerPosBusinessQuestion($db, $original_question)) !== null) {
    $bot_response = $analytics_response;
}
elseif (isStockSummaryRequest($user_question)) {
    // "what is in stock", "what do we have", "show available products"
    $bot_response = buildStockSummary($db);
}
elseif (matchesPattern($user_question, $stock_patterns)) {
    // Extract product identifier, then strip the question words around it
    // ("how many Nike Air Max 90 do we have?" -> "nike air max 90").
    $search_for = '';
    foreach ($stock_patterns as $pattern) {
        if (preg_match($pattern, $user_question, $matches)) {
            $search_for = trim($matches[count($matches) - 1]);
            break;
        }
    }
    $search_for = cleanProductSearchTerm($search_for);
    if ($search_for === '') {
        $search_for = '__none__';
    }
    
    // Look for the product in database
    $stmt = $db->prepare("SELECT id, product_name, stock_quantity, price, barcode, category_id, reorder_level
                          FROM products 
                          WHERE id = :search 
                          OR barcode LIKE :search_like 
                          OR product_name LIKE :search_like 
                          ORDER BY 
                            CASE 
                                WHEN id = :search THEN 1
                                WHEN barcode = :search_exact THEN 2
                                WHEN product_name LIKE :search_exact_name THEN 3
                                ELSE 4
                            END
                          LIMIT 1");
    $stmt->execute([
        ':search' => $search_for,
        ':search_like' => "%$search_for%",
        ':search_exact' => $search_for,
        ':search_exact_name' => $search_for
    ]);
    $found_product = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$found_product && $search_for !== '__none__') {
        // Word-by-word match: "air max 90 nike" or "nike 90" still finds "Nike Air Max 90".
        $words = array_values(array_filter(preg_split('/\s+/', $search_for), static fn($w) => strlen($w) >= 2));
        if ($words) {
            $where = implode(' AND ', array_fill(0, count($words), 'product_name LIKE ?'));
            $wordStmt = $db->prepare("SELECT id, product_name, stock_quantity, price, barcode, category_id, reorder_level FROM products WHERE $where ORDER BY is_active DESC, LENGTH(product_name) LIMIT 1");
            $wordStmt->execute(array_map(static fn($w) => '%' . $w . '%', $words));
            $found_product = $wordStmt->fetch(PDO::FETCH_ASSOC);
            if (!$found_product) {
                // Still nothing: pick the product that matches the most of the words (each word of 3+ letters).
                $long = array_values(array_filter($words, static fn($w) => strlen($w) >= 3));
                if ($long) {
                    $score = implode(' + ', array_fill(0, count($long), '(product_name LIKE ?)'));
                    $anyStmt = $db->prepare("SELECT id, product_name, stock_quantity, price, barcode, category_id, reorder_level, ($score) AS hits
                                             FROM products WHERE ($score) > 0 ORDER BY hits DESC, is_active DESC, LENGTH(product_name) LIMIT 1");
                    $likes = array_map(static fn($w) => '%' . $w . '%', $long);
                    $anyStmt->execute(array_merge($likes, $likes));
                    $found_product = $anyStmt->fetch(PDO::FETCH_ASSOC) ?: false;
                }
            }
        }
    }
    if ($found_product) {
        $activeStmt = $db->prepare('SELECT is_active FROM products WHERE id = ?');
        $activeStmt->execute([$found_product['id']]);
        $found_product['is_active'] = (int)$activeStmt->fetchColumn();
    }

    if ($found_product) {
        // Get category name
        $cat_stmt = $db->prepare("SELECT name FROM categories WHERE id = :cat_id");
        $cat_stmt->execute([':cat_id' => $found_product['category_id']]);
        $category = $cat_stmt->fetchColumn() ?: 'Uncategorized';
        
        $bot_response = "📦 **Found it!**\n\n";
        $bot_response .= "**" . $found_product['product_name'] . "**\n";
        $bot_response .= "• ID: " . $found_product['id'] . "\n";
        $bot_response .= "• Category: " . $category . "\n";
        $bot_response .= "• Barcode: " . $found_product['barcode'] . "\n";
        $bot_response .= "• Stock: **" . $found_product['stock_quantity'] . " units**\n";
        $bot_response .= "• Price: $" . number_format($found_product['price'], 2) . "\n";
        $bot_response .= "• Reorder Level: " . $found_product['reorder_level'] . " units\n\n";
        if (empty($found_product['is_active'])) {
            $bot_response .= "🗄️ **Archived** — this product is not currently on sale. Restore it on the Products page to sell it again.\n\n";
        }

        // Stock status with recommendations (archived products are not for sale, so skip sale/reserve hints)
        if (empty($found_product['is_active'])) {
            // archived note already shown above
        } elseif ($found_product['stock_quantity'] > $found_product['reorder_level']) {
            $bot_response .= "✅ **Well stocked** - Ready for orders!\n";
        } elseif ($found_product['stock_quantity'] > 0) {
            $bot_response .= "⚠️ **Low stock** - Consider reordering soon\n";
        } else {
            $bot_response .= "❌ **Out of stock** - Needs immediate restocking\n";
        }
        
        if ($found_product['stock_quantity'] > 0 && !empty($found_product['is_active'])) {
            $bot_response .= "\n💡 Type: **reserve " . $found_product['id'] . "** to reserve 1 unit";
        }
    } else {
        $bot_response = $search_for === '__none__' ? "Which product would you like me to check? For example: **how many Nike Air Max 90 do we have**, or type **what is in stock** for a summary." : "❌ Couldn't find '$search_for'. Try searching by:\n• Product ID number\n• Product name\n• Barcode\n\n💡 Type: **search products** to browse all items";
    }
}
// Handle making reservations with enhanced validation
elseif (matchesPattern($user_question, $reserve_patterns)) {
    preg_match('/(?:reserve|book|hold)\s+(\d+)(?:\s+(\d+))?/i', $user_question, $matches);
    $product_id = $matches[1];
    $how_many = isset($matches[2]) ? (int)$matches[2] : 1;
    
    // Validate quantity
    if ($how_many <= 0) {
        $bot_response = "❌ Invalid quantity. Please specify a positive number.";
    } elseif ($how_many > 100) {
        $bot_response = "❌ Maximum 100 units per reservation. Please contact admin for bulk orders.";
    } else {
        // Look up the product with additional details
        $stmt = $db->prepare("SELECT p.*, c.name as category_name FROM products p 
                              LEFT JOIN categories c ON p.category_id = c.id 
                              WHERE p.id = :id AND p.is_active = 1");
        $stmt->execute([':id' => $product_id]);
        $product = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$product) {
            $bot_response = "❌ Can't find product ID $product_id. Type: **search products** to browse available items.";
        } elseif ($product['stock_quantity'] < $how_many) {
            $bot_response = "❌ **Insufficient Stock**\n\n";
            $bot_response .= "**" . $product['product_name'] . "**\n";
            $bot_response .= "• Requested: $how_many units\n";
            $bot_response .= "• Available: " . $product['stock_quantity'] . " units\n";
            if ($product['stock_quantity'] > 0) {
                $bot_response .= "• Max you can reserve: " . $product['stock_quantity'] . "\n\n";
                $bot_response .= "💡 Type: **reserve $product_id " . $product['stock_quantity'] . "** to reserve all available";
            }
        } else {
            $reservationSucceeded = false;
            try {
                $db->beginTransaction();
                $adjustment = adjustProductStock(
                    $db,
                    (int)$product_id,
                    'stock_out',
                    $how_many,
                    (int)$_SESSION['user_id'],
                    'Reserved via AI chatbot'
                );
                $remaining_stock = $adjustment['stock_after'];
                $reservation_code = 'RES-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
                $stmt = $db->prepare("INSERT INTO reservations (reservation_id, product_id, quantity, status, created_at) 
                                      VALUES (:res_id, :pid, :qty, 'active', NOW())");
                $stmt->execute([':res_id' => $reservation_code, ':pid' => $product_id, ':qty' => $how_many]);
                $db->commit();
                $reservationSucceeded = true;
            } catch (Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                error_log('Chatbot reservation error: ' . $e->getMessage());
                $bot_response = '❌ The reservation could not be completed. Please refresh and try again.';
            }

            if ($reservationSucceeded) {
                $total_cost = $product['price'] * $how_many;

                $bot_response = "✅ **Reservation Confirmed!**\n\n";
                $bot_response .= "**" . $product['product_name'] . "**\n";
                $bot_response .= "• Reservation ID: **$reservation_code**\n";
                $bot_response .= "• Category: " . ($product['category_name'] ?: 'Uncategorized') . "\n";
                $bot_response .= "• Reserved: $how_many units\n";
                $bot_response .= "• Unit Price: " . number_format($product['price'], 2) . "\n";
                $bot_response .= "• Total Value: " . number_format($total_cost, 2) . "\n";
                $bot_response .= "• Remaining Stock: $remaining_stock units\n\n";
                $bot_response .= "📝 **Important:** Save your reservation code for pickup!\n";
                $bot_response .= "💡 Type: **my reservations** to view all your bookings";
            }
        }
    }
}
// Check reservations
elseif (preg_match('/my\s+reservations?|check\s+reservation|reservation\s+status/i', $user_question)) {
    try {
        $stmt = $db->query("SELECT r.reservation_id, r.quantity, r.status, r.created_at, p.product_name, p.price 
                            FROM reservations r 
                            JOIN products p ON r.product_id = p.id 
                            WHERE r.status = 'active' 
                            ORDER BY r.created_at DESC 
                            LIMIT 10");
        $reservations = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        if (count($reservations) > 0) {
            $bot_response = "📋 **Active Reservations:**\n\n";
            foreach ($reservations as $res) {
                $total = $res['price'] * $res['quantity'];
                $date = date('M d, Y H:i', strtotime($res['created_at']));
                $bot_response .= "**" . $res['reservation_id'] . "**\n";
                $bot_response .= "• " . $res['product_name'] . "\n";
                $bot_response .= "• Quantity: " . $res['quantity'] . " units\n";
                $bot_response .= "• Value: " . number_format($total, 2) . "\n";
                $bot_response .= "• Reserved: $date\n\n";
            }
            $bot_response .= "Type: **cancel RES-ID** to cancel a reservation";
        } else {
            $bot_response = "📋 No active reservations found.";
        }
    } catch (Exception $e) {
        // Table doesn't exist, create it
        $db->exec("CREATE TABLE IF NOT EXISTS reservations (
            id INT AUTO_INCREMENT PRIMARY KEY,
            reservation_id VARCHAR(50) UNIQUE,
            product_id INT,
            quantity INT,
            status ENUM('active', 'completed', 'cancelled') DEFAULT 'active',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (product_id) REFERENCES products(id)
        )");
        $bot_response = "📋 No active reservations found.";
    }
}
// Cancel reservation
elseif (preg_match('/cancel\s+(RES-[\w\-]+)/i', $user_question, $matches)) {
    $reservation_id = $matches[1];
    
    $stmt = $db->prepare("SELECT r.*, p.product_name FROM reservations r 
                          JOIN products p ON r.product_id = p.id 
                          WHERE r.reservation_id = :res_id AND r.status = 'active'");
    $stmt->execute([':res_id' => $reservation_id]);
    $reservation = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if ($reservation) {
        $cancellationSucceeded = false;
        try {
            $db->beginTransaction();
            $lock = $db->prepare("SELECT id, product_id, quantity FROM reservations WHERE reservation_id = ? AND status = 'active' FOR UPDATE");
            $lock->execute([$reservation_id]);
            $lockedReservation = $lock->fetch(PDO::FETCH_ASSOC);
            if (!$lockedReservation) {
                throw new RuntimeException('Reservation was already processed.');
            }

            adjustProductStock(
                $db,
                (int)$lockedReservation['product_id'],
                'stock_in',
                (int)$lockedReservation['quantity'],
                (int)$_SESSION['user_id'],
                'Reservation cancelled: ' . $reservation_id
            );
            $stmt = $db->prepare("UPDATE reservations SET status = 'cancelled' WHERE id = ?");
            $stmt->execute([(int)$lockedReservation['id']]);
            $db->commit();
            $cancellationSucceeded = true;
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            error_log('Chatbot reservation cancellation error: ' . $e->getMessage());
            $bot_response = '❌ The reservation could not be cancelled. Please refresh and try again.';
        }

        if ($cancellationSucceeded) {
            $bot_response = "✅ **Reservation Cancelled**\n\n";
            $bot_response .= "**$reservation_id**\n";
            $bot_response .= "• " . $reservation['product_name'] . "\n";
            $bot_response .= "• " . $reservation['quantity'] . " units returned to stock\n";
            $bot_response .= "• Status: Cancelled";
        }
    } else {
        $bot_response = "❌ Reservation $reservation_id not found or already processed.";
    }
}
// Search products
elseif (preg_match('/search\s+(.+)|find\s+(.+)/i', $user_question, $matches)) {
    $search_term = trim($matches[1] ?: $matches[2]);
    
    $stmt = $db->prepare("SELECT id, product_name, stock_quantity, price, barcode 
                          FROM products 
                          WHERE is_active = 1
                          AND (product_name LIKE :search 
                          OR barcode LIKE :search)
                          ORDER BY product_name 
                          LIMIT 5");
    $stmt->execute([':search' => "%$search_term%"]);
    $products = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    if (count($products) > 0) {
        $bot_response = "🔍 **Search Results for '$search_term':**\n\n";
        foreach ($products as $p) {
            $status = $p['stock_quantity'] > 0 ? "✅ In Stock" : "❌ Out of Stock";
            $bot_response .= "**" . $p['product_name'] . "**\n";
            $bot_response .= "• ID: " . $p['id'] . " | Stock: " . $p['stock_quantity'] . "\n";
            $bot_response .= "• Price: $" . number_format($p['price'], 2) . " | $status\n\n";
        }
        $bot_response .= "Type: **check stock [ID]** for details\nType: **reserve [ID]** to reserve";
    } else {
        $bot_response = "🔍 No products found matching '$search_term'";
    }
}

if ($bot_response === '') {
if (strpos($user_question, 'low stock') !== false || strpos($user_question, 'need restock') !== false) {
    $stmt = $db->query("SELECT product_name, stock_quantity, reorder_level FROM products WHERE is_active = 1 AND stock_quantity <= reorder_level ORDER BY stock_quantity ASC LIMIT 5");
    $products = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    if (count($products) > 0) {
        $bot_response = "⚠️ **Low Stock Alert!**\n\nThese products need restocking:\n";
        foreach ($products as $p) {
            $shortage = $p['reorder_level'] - $p['stock_quantity'];
            $bot_response .= "• " . $p['product_name'] . " – Only " . $p['stock_quantity'] . " left (Need " . $shortage . " more)\n";
        }
    } else {
        $activeCount = (int)$db->query('SELECT COUNT(*) FROM products WHERE is_active = 1')->fetchColumn();
        $archivedCount = (int)$db->query('SELECT COUNT(*) FROM products WHERE is_active = 0')->fetchColumn();
        $bot_response = $activeCount === 0 && $archivedCount > 0
            ? "🗄️ All $archivedCount products are **archived**, so there is no active stock to check. Restore the products you sell on the **Products** page to track their stock levels."
            : ($activeCount === 1 ? "✅ Great news! Your 1 active product is well stocked." : "✅ Great news! All $activeCount active products are well stocked.");
    }
}
elseif (strpos($user_question, 'top selling') !== false || strpos($user_question, 'best seller') !== false) {
    $stmt = $db->query("SELECT p.product_name, SUM(ii.quantity) as total, SUM(ii.subtotal) as revenue FROM invoice_items ii JOIN invoices i ON ii.invoice_id = i.id JOIN products p ON ii.product_id = p.id WHERE i.payment_status = 'paid' GROUP BY ii.product_id ORDER BY total DESC LIMIT 3");
    $products = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    if (count($products) > 0) {
        $bot_response = "🏆 **Top Selling Products:**\n\n";
        $rank = 1;
        foreach ($products as $p) {
            $medal = $rank == 1 ? '🥇' : ($rank == 2 ? '🥈' : '🥉');
            $bot_response .= $medal . " " . $p['product_name'] . " – " . $p['total'] . " units (" . number_format($p['revenue'], 2) . ")\n";
            $rank++;
        }
    } else {
        $bot_response = "No sales data available yet.";
    }
}
elseif (strpos($user_question, 'how many') !== false || strpos($user_question, 'total products') !== false) {
    $count = $db->query("SELECT COUNT(*) FROM products")->fetchColumn();
    $bot_response = "There are currently " . $count . " products in the inventory.";
}
elseif (strpos($user_question, 'forecast') !== false || strpos($user_question, 'predict') !== false) {
    $stmt = $db->query("SELECT p.product_name, f.predicted_depletion_days, f.reorder_suggestion FROM forecast_data f JOIN products p ON f.product_id = p.id WHERE f.predicted_depletion_days <= 7 ORDER BY f.predicted_depletion_days ASC LIMIT 3");
    $forecasts = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    if (count($forecasts) > 0) {
        $bot_response = "Products predicted to run out soon:\n";
        foreach ($forecasts as $f) {
            $bot_response .= "• " . $f['product_name'] . " – " . $f['predicted_depletion_days'] . " days left. Reorder " . $f['reorder_suggestion'] . " units.\n";
        }
    } else {
        $bot_response = "No urgent restocking needed based on forecasts.";
    }
}
elseif (strpos($user_question, 'out of stock') !== false) {
    $stmt = $db->query("SELECT product_name FROM products WHERE stock_quantity = 0");
    $products = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    if (count($products) > 0) {
        $bot_response = "❌ **Out of Stock Products:**\n\n";
        foreach ($products as $p) {
            $bot_response .= "• " . $p['product_name'] . "\n";
        }
    } else {
        $bot_response = "✅ No products are out of stock.";
    }
}
elseif (strpos($user_question, 'recent sales') !== false || strpos($user_question, 'latest sales') !== false) {
    $stmt = $db->query("SELECT p.product_name, ii.quantity, ii.subtotal as total_price, i.created_at FROM invoice_items ii JOIN invoices i ON ii.invoice_id = i.id JOIN products p ON ii.product_id = p.id WHERE i.payment_status = 'paid' ORDER BY i.created_at DESC LIMIT 5");
    $sales = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    if (count($sales) > 0) {
        $bot_response = "💰 **Recent Sales:**\n\n";
        foreach ($sales as $s) {
            $date = date('M d, H:i', strtotime($s['created_at']));
            $bot_response .= "• " . $s['product_name'] . " – " . $s['quantity'] . " units (" . number_format($s['total_price'], 2) . ") on " . $date . "\n";
        }
    } else {
        $bot_response = "No recent sales found.";
    }
}
elseif (strpos($user_question, 'categories') !== false || strpos($user_question, 'category') !== false) {
    $stmt = $db->query("SELECT c.name, COUNT(p.id) as product_count FROM categories c LEFT JOIN products p ON c.id = p.category_id GROUP BY c.id ORDER BY product_count DESC");
    $categories = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    if (count($categories) > 0) {
        $bot_response = "🏷️ **Product Categories:**\n\n";
        foreach ($categories as $c) {
            $bot_response .= "• " . $c['name'] . " – " . $c['product_count'] . " products\n";
        }
    } else {
        $bot_response = "No categories found.";
    }
}
elseif (strpos($user_question, 'suppliers') !== false || strpos($user_question, 'supplier') !== false) {
    $stmt = $db->query("SELECT s.name, COUNT(p.id) as product_count FROM suppliers s LEFT JOIN products p ON s.id = p.supplier_id GROUP BY s.id ORDER BY product_count DESC");
    $suppliers = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    if (count($suppliers) > 0) {
        $bot_response = "🏭 **Suppliers:**\n\n";
        foreach ($suppliers as $s) {
            $bot_response .= "• " . $s['name'] . " – " . $s['product_count'] . " products\n";
        }
    } else {
        $bot_response = "No suppliers found.";
    }
}
elseif (strpos($user_question, 'today sales') !== false || strpos($user_question, 'daily sales') !== false) {
    $stmt = $db->query("SELECT SUM(total_amount) as total, COUNT(DISTINCT id) as transactions FROM invoices WHERE payment_status = 'paid' AND DATE(created_at) = CURDATE()");
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    
    $total = $result['total'] ?? 0;
    $transactions = $result['transactions'] ?? 0;
    
    $bot_response = "📈 **Today's Sales:**\n\n";
    $bot_response .= "• Total Revenue: " . number_format($total, 2) . "\n";
    $bot_response .= "• Transactions: " . $transactions . "\n";
    
    if ($transactions > 0) {
        $avg = $total / $transactions;
        $bot_response .= "• Average per transaction: " . number_format($avg, 2);
    }
}
elseif (strpos($user_question, 'inventory value') !== false || strpos($user_question, 'stock value') !== false) {
    $stmt = $db->query("SELECT SUM(price * stock_quantity) as total_value, COUNT(*) as total_products FROM products");
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    
    $value = $result['total_value'] ?? 0;
    $count = $result['total_products'] ?? 0;
    
    $bot_response = "💎 **Inventory Value:**\n\n";
    $bot_response .= "• Total Stock Value: " . number_format($value, 2) . "\n";
    $bot_response .= "• Total Products: " . $count . " items\n";
    
    if ($count > 0) {
        $avg = $value / $count;
        $bot_response .= "• Average value per product: " . number_format($avg, 2);
    }
}
else {
    // Intelligent help system with context awareness
    $help_context = '';
    
    // Check for common misspellings and variations
    $query_clean = preg_replace('/[^a-zA-Z0-9\s]/', '', $user_question);
    
    if (strpos($query_clean, 'help') !== false || strpos($query_clean, 'what can you do') !== false) {
        $bot_response = "🤖 **I'm your AI Inventory Assistant!** Here's what I can help you with:\n\n";
        $bot_response .= "**📦 Product Management:**\n";
        $bot_response .= "• \"check stock laptop\" - Check product availability\n";
        $bot_response .= "• \"search Nike shoes\" - Find products by name\n";
        $bot_response .= "• \"reserve 123 2\" - Reserve 2 units of product ID 123\n\n";
        
        $bot_response .= "**📊 Analytics & Reports:**\n";
        $bot_response .= "• \"show low stock products\" - Items needing restock\n";
        $bot_response .= "• \"top selling products\" - Best performers\n";
        $bot_response .= "• \"today's sales report\" - Daily performance\n";
        $bot_response .= "• \"inventory value\" - Total stock worth\n\n";

        $bot_response .= "**🌍 Zimbabwe Business Research:**\n";
        $bot_response .= "• \"Would a bakery be a good business to start?\"\n";
        $bot_response .= "• \"Find suppliers for footwear\"\n";
        $bot_response .= "• \"Check regulations for importing shoes\"\n";
        $bot_response .= "Brave web results include sources; verify important facts with the original publishers.\n\n";
        
        $bot_response .= "**🏷️ Categories & Organization:**\n";
        $bot_response .= "• \"show categories\" - All product categories\n";
        $bot_response .= "• \"suppliers list\" - All suppliers\n";
        $bot_response .= "• \"out of stock items\" - Products needing attention\n\n";
        
        $bot_response .= "**📋 Reservations:**\n";
        $bot_response .= "• \"my reservations\" - View active bookings\n";
        $bot_response .= "• \"cancel RES-20241210-1234\" - Cancel reservation\n\n";
        
        $bot_response .= "💡 **Pro Tips:**\n";
        $bot_response .= "• Use natural language: \"How many laptops do we have?\"\n";
        $bot_response .= "• I understand context from our conversation\n";
        $bot_response .= "• Try the quick action buttons above for common tasks!";
    }
    elseif (strpos($query_clean, 'thank') !== false || strpos($query_clean, 'thanks') !== false) {
        $responses = [
            "You're welcome! Happy to help with your inventory needs! 😊",
            "Glad I could assist! Let me know if you need anything else! 👍",
            "No problem! I'm here whenever you need inventory support! 🤖",
            "My pleasure! Feel free to ask me anything about your stock! 📦"
        ];
        $bot_response = $responses[array_rand($responses)];
    }
    elseif (strpos($query_clean, 'hello') !== false || strpos($query_clean, 'hi') !== false || strpos($query_clean, 'hey') !== false) {
        $greetings = [
            "Hello! 👋 Ready to help you manage your inventory efficiently!",
            "Hi there! 😊 What can I help you with today?",
            "Hey! 🤖 I'm here to assist with all your inventory needs!",
            "Greetings! 📦 How can I help optimize your stock management?"
        ];
        $bot_response = $greetings[array_rand($greetings)];
        $bot_response .= "\n\n💡 Try asking: \"show low stock\" or \"what's selling well?\"";
    }
    elseif (preg_match('/\b(good|great|awesome|excellent|perfect)\b/', $query_clean)) {
        $positive_responses = [
            "Glad you're happy with the service! 😊 Anything else I can help with?",
            "Thank you! I'm here to make inventory management easier! 🎯",
            "Awesome! Let me know if you need more inventory insights! 📊",
            "Great to hear! I'm always ready to help with your stock needs! 📦"
        ];
        $bot_response = $positive_responses[array_rand($positive_responses)];
    }
    elseif (preg_match('/\b(price|prices|cost|costs|how much)\b/i', $user_question)
            && ($price_matches = findProductsByAllWords($db, $user_question))) {
        // Price of a product we sell: answer from the POS, not the web.
        $bot_response = "💲 **Price" . (count($price_matches) > 1 ? 's' : '') . " in the POS**\n\n";
        foreach ($price_matches as $pm) {
            $bot_response .= "• **" . $pm['product_name'] . "** — $" . number_format((float)$pm['price'], 2)
                . " (" . (int)$pm['stock_quantity'] . " in stock" . ((int)$pm['is_active'] === 1 ? '' : ', archived – not on sale') . ")\n";
        }
    }
    else {
        $general_answer = answerGeneralAssistantQuestion($original_question, $chat_history);
        if ($general_answer['ok']) {
            $bot_response = $general_answer['content']
                . "\n\n**Note:** This is general guidance. I did not search the web or query POS records for this answer.";
        } elseif (($web = braveWebSearchAnswer($original_question)) !== null) {
            // AI not configured or unavailable, but web search works: show what the web says (with links).
            $bot_response = $web['response'];
            if ($general_answer['error'] === 'no_credit') {
                $bot_response .= "\n\n_(AI answers are paused because the OpenAI account has no credit, so these are web search results.)_";
            }
            $research_result = ['sources' => $web['sources'], 'report' => false, 'query_type' => 'web_search', 'research_performed' => true];
        } elseif ($general_answer['error'] === 'no_credit') {
            $bot_response = "AI answers are paused: the OpenAI account linked to this POS has no credit left. "
                . "An administrator can add credit at platform.openai.com (Settings → Billing). Stock, sales and product questions still work.";
        } elseif ($general_answer['error'] !== 'not_configured') {
            $bot_response = "The general AI answer is currently unavailable (" . $general_answer['error']
                . "). Check OPENAI_API_KEY and the PHP server's internet connection, then try again.";
        } else {
        // Smart suggestions based on partial matches
        $suggestions = [];
        
        if (strpos($query_clean, 'stock') !== false) {
            $suggestions[] = "show low stock products";
            $suggestions[] = "check stock [product name]";
            $suggestions[] = "out of stock items";
        }
        
        if (strpos($query_clean, 'sell') !== false || strpos($query_clean, 'sale') !== false) {
            $suggestions[] = "top selling products";
            $suggestions[] = "today's sales report";
            $suggestions[] = "recent sales";
        }
        
        if (strpos($query_clean, 'product') !== false) {
            $suggestions[] = "search products";
            $suggestions[] = "total products count";
            $suggestions[] = "show categories";
        }
        
        $bot_response = "🤖 **I'm your Inventory Assistant!** I can help you with:\n\n";
        $bot_response .= "**🔍 Quick Actions:**\n";
        $bot_response .= "• \"show low stock products\"\n";
        $bot_response .= "• \"what's the top selling product?\"\n";
        $bot_response .= "• \"how many products do we have?\"\n";
        $bot_response .= "• \"what's out of stock?\"\n";
        $bot_response .= "• \"today's sales report\"\n";
        $bot_response .= "• \"inventory value\"\n\n";
        
        $bot_response .= "**📦 Product Operations:**\n";
        $bot_response .= "• \"check stock [product name]\" - Find specific items\n";
        $bot_response .= "• \"search [term]\" - Browse products\n";
        $bot_response .= "• \"reserve [ID] [quantity]\" - Book items\n\n";
        
        $bot_response .= "**📋 Reservations:**\n";
        $bot_response .= "• \"my reservations\" - View bookings\n";
        $bot_response .= "• \"cancel RES-XXXXXXXX\" - Cancel booking\n\n";

        $bot_response .= "**🌍 Zimbabwe Business Research:**\n";
        $bot_response .= "• \"Research market demand for solar services\"\n";
        $bot_response .= "• \"Compare competitors for a bakery\"\n";
        $bot_response .= "• \"Find suppliers for footwear\"\n\n";
        
        if (!empty($suggestions)) {
            $bot_response .= "**💡 Based on your query, try:**\n";
            foreach (array_slice($suggestions, 0, 3) as $suggestion) {
                $bot_response .= "• \"$suggestion\"\n";
            }
            $bot_response .= "\n";
        }
        
        $bot_response .= "Just ask me anything about your inventory! 😊";
        }
    }
}
}

// Add response metadata for better client handling
$response_data = [
    'response' => $bot_response,
    'timestamp' => date('Y-m-d H:i:s'),
    'query_type' => 'general',
    'suggestions' => []
];

// Add contextual suggestions based on response type
if (strpos($bot_response, 'reservation code') !== false) {
    $response_data['query_type'] = 'reservation_success';
    $response_data['suggestions'] = ['my reservations', 'check stock levels'];
} elseif (strpos($bot_response, 'Low Stock Alert') !== false) {
    $response_data['query_type'] = 'low_stock';
    $response_data['suggestions'] = ['show suppliers', 'reorder recommendations'];
} elseif (strpos($bot_response, 'Search Results') !== false) {
    $response_data['query_type'] = 'search_results';
    $response_data['suggestions'] = ['check stock details', 'reserve items'];
} elseif (strpos($bot_response, 'Top Selling') !== false) {
    $response_data['query_type'] = 'analytics';
    $response_data['suggestions'] = ['recent sales', 'inventory trends'];
} elseif (strpos($bot_response, 'Zimbabwe business research brief') !== false) {
    $response_data['query_type'] = 'business_research';
    $response_data['suggestions'] = ['Compare competitors in Zimbabwe', 'Research suppliers in Zimbabwe', 'Check regulations in Zimbabwe'];
}

if ($research_result !== null) {
    $response_data['query_type'] = $research_result['query_type'];
    $response_data['sources'] = $research_result['sources'];
    $response_data['report'] = $research_result['report'];
    $response_data['research_performed'] = $research_result['research_performed'];
    $response_data['suggestions'] = [
        'Compare these findings with my POS sales',
        'Research risks and alternatives',
        'Find suppliers for this market'
    ];
}

echo json_encode($response_data);
?>
