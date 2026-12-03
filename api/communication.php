<?php
/**
 * Communication Centre inbox API (JSON). Requires a signed-in user with Communication permissions.
 * Writes require the CSRF token (X-CSRF-Token header) and the "reply" permission.
 */

ob_start(); // discard stray whitespace from included config files
require_once __DIR__ . '/../config/session.php';
require_once __DIR__ . '/../includes/communication/sender.php';
require_once __DIR__ . '/../includes/communication/ai_assistant.php';
require_once __DIR__ . '/../includes/catalogue.php';
require_once __DIR__ . '/../includes/communication/auto_responder.php';
require_once __DIR__ . '/../includes/communication/hub.php';

ob_end_clean();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');

function commRespond(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
    exit;
}

if (!isLoggedIn()) {
    commRespond(401, ['error' => 'Please sign in again.']);
}
if (!commCan('view')) {
    commRespond(403, ['error' => 'Your account does not have access to the Communication Centre.']);
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$userId = (int)$_SESSION['user_id'];
$repo = new CommRepository();
$db = $repo->db();

if ($method === 'POST') {
    if (!verifyCSRFToken($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? ''))) {
        commRespond(403, ['error' => 'Your session token has expired. Refresh the page and try again.']);
    }
    $isMultipart = stripos($_SERVER['CONTENT_TYPE'] ?? '', 'multipart/form-data') !== false;
    if ($isMultipart) {
        $input = $_POST;
    } else {
        $raw = file_get_contents('php://input', false, null, 0, 65537);
        if ($raw === false || strlen($raw) > 65536) {
            commRespond(413, ['error' => 'Request too large.']);
        }
        $input = json_decode($raw, true);
        if (!is_array($input)) {
            commRespond(400, ['error' => 'Invalid request body.']);
        }
    }
    $action = (string)($input['action'] ?? '');
    $readOnlyPosts = ['mark_read'];
    if (!in_array($action, $readOnlyPosts, true) && !commCan('reply')) {
        commRespond(403, ['error' => 'Your account can view conversations but cannot reply or change them.']);
    }
} else {
    $input = $_GET;
    $action = (string)($input['action'] ?? 'list');
}

// Release the session lock early (only 'ai_suggest' still writes its rate-limit counter, and it
// releases the lock itself) so slow Facebook/WhatsApp/AI calls never make other pages wait.
if ($action !== 'ai_suggest') {
    session_write_close();
}

function commConversationOr404(CommRepository $repo, $id): array
{
    $conversation = $repo->conversation((int)$id);
    if (!$conversation) {
        commRespond(404, ['error' => 'Conversation not found.']);
    }
    return $conversation;
}

function commUserCanBeAssigned(PDO $db, int $userId): bool
{
    $stmt = $db->prepare(
        "SELECT u.role, (SELECT COUNT(*) FROM user_permissions p WHERE p.user_id = u.id AND p.permission IN ('comm_view','comm_reply')) AS grants
         FROM users u WHERE u.id = ? AND (u.status IS NULL OR u.status = 'active')"
    );
    $stmt->execute([$userId]);
    $u = $stmt->fetch();
    return $u && (in_array($u['role'], ['admin', 'manager'], true) || (int)$u['grants'] > 0);
}

function commStaffList(PDO $db): array
{
    return $db->query(
        "SELECT u.id, u.username, TRIM(CONCAT(COALESCE(u.first_name,''), ' ', COALESCE(u.last_name,''))) AS full_name, u.role
         FROM users u
         WHERE (u.status IS NULL OR u.status = 'active')
           AND (u.role IN ('admin','manager') OR EXISTS (SELECT 1 FROM user_permissions p WHERE p.user_id = u.id AND p.permission IN ('comm_view','comm_reply')))
         ORDER BY u.username"
    )->fetchAll();
}

function commSummaryRow(array $r): array
{
    return [
        'id' => (int)$r['id'],
        'platform' => $r['platform'],
        'thread_type' => $r['thread_type'],
        'name' => $r['contact_name'] ?: ($r['platform'] === 'whatsapp' ? ($r['contact_phone'] ?: 'WhatsApp customer') : 'Facebook user'),
        'phone' => $r['contact_phone'],
        'customer_id' => $r['customer_id'] !== null ? (int)$r['customer_id'] : null,
        'status' => $r['status'],
        'unread' => (int)$r['unread_count'],
        'preview' => $r['last_message_preview'],
        'last_message_at' => commIso($r['last_message_at']),
        'assigned_user_id' => $r['assigned_user_id'] !== null ? (int)$r['assigned_user_id'] : null,
        'assigned_name' => $r['assigned_name'],
        'sales_status' => $r['sales_status'],
        'follow_up_status' => $r['follow_up_status'],
        'follow_up_at' => commIso($r['follow_up_at']),
        'account_status' => $r['account_status'],
        'from_ad' => $r['referral'] !== null && strpos((string)$r['referral'], 'ad_') !== false,
        'ai_mode' => $r['ai_mode'] ?? 'auto',
        'ai_handover' => !empty($r['ai_handover_at']) && strtotime($r['ai_handover_at']) > time() - 12 * 3600,
        'ai_handover_reason' => $r['ai_handover_reason'] ?? null,
    ];
}

const COMM_SUMMARY_SELECT = "SELECT c.*, ct.name AS contact_name, ct.phone AS contact_phone, ct.customer_id,
        u.username AS assigned_name, a.status AS account_status
    FROM comm_conversations c
    JOIN comm_contacts ct ON ct.id = c.contact_id
    JOIN comm_accounts a ON a.id = c.account_id
    LEFT JOIN users u ON u.id = c.assigned_user_id";

try {
    switch ($action) {
        // ================================================================= reads
        case 'list': {
            $where = [];
            $params = [];
            $platform = $input['platform'] ?? 'all';
            if (in_array($platform, ['facebook', 'whatsapp'], true)) {
                $where[] = 'c.platform = ?';
                $params[] = $platform;
            }
            switch ($input['filter'] ?? 'all') {
                case 'unread': $where[] = 'c.unread_count > 0'; break;
                case 'read': $where[] = 'c.unread_count = 0'; break;
                case 'pending': $where[] = "c.status = 'pending'"; break;
                case 'replied': $where[] = "c.status = 'replied'"; break;
                case 'closed': $where[] = "c.status = 'closed'"; break;
                case 'mine': $where[] = 'c.assigned_user_id = ?'; $params[] = $userId; break;
                case 'follow_up': $where[] = "c.follow_up_status IN ('required','scheduled')"; break;
                case 'comments': $where[] = "c.thread_type = 'comment'"; break;
                case 'handover': $where[] = 'c.ai_handover_at > NOW() - INTERVAL 12 HOUR'; break;
            }
            $q = trim((string)($input['q'] ?? ''));
            if ($q !== '') {
                $like = '%' . mb_substr($q, 0, 100) . '%';
                $digits = commDigits($q);
                $where[] = '(ct.name LIKE ? OR ct.phone LIKE ? OR c.last_message_preview LIKE ? OR c.notes LIKE ?'
                    . ' OR EXISTS (SELECT 1 FROM comm_messages m WHERE m.conversation_id = c.id AND m.body LIKE ?)'
                    . ($digits !== '' && strlen($digits) >= 4 ? ' OR ct.external_id LIKE ?' : '') . ')';
                array_push($params, $like, $like, $like, $like, $like);
                if ($digits !== '' && strlen($digits) >= 4) {
                    $params[] = '%' . $digits . '%';
                }
            }
            $limit = 40;
            $offset = max(0, (int)($input['offset'] ?? 0));
            $sql = COMM_SUMMARY_SELECT . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
                . " ORDER BY c.last_message_at DESC, c.id DESC LIMIT $limit OFFSET $offset";
            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            $rows = array_map('commSummaryRow', $stmt->fetchAll());
            $counts = $db->query(
                "SELECT
                    COUNT(*) AS total,
                    SUM(unread_count > 0) AS unread,
                    SUM(status = 'pending') AS pending,
                    SUM(platform = 'facebook' AND unread_count > 0) AS facebook_unread,
                    SUM(platform = 'whatsapp' AND unread_count > 0) AS whatsapp_unread
                 FROM comm_conversations"
            )->fetch();
            commRespond(200, [
                'conversations' => $rows,
                'has_more' => count($rows) === $limit,
                'counts' => array_map('intval', $counts),
                'server_time' => date('c'),
            ]);
        }

        case 'get': {
            $conversation = commConversationOr404($repo, $input['id'] ?? 0);
            $id = (int)$conversation['id'];
            $stmt = $db->prepare(COMM_SUMMARY_SELECT . ' WHERE c.id = ?');
            $stmt->execute([$id]);
            $row = $stmt->fetch();
            $account = $repo->account((int)$conversation['account_id']);

            $contactStmt = $db->prepare('SELECT * FROM comm_contacts WHERE id = ?');
            $contactStmt->execute([$conversation['contact_id']]);
            $contact = $contactStmt->fetch();

            $beforeId = (int)($input['before_id'] ?? 0);
            $msgStmt = $db->prepare(
                'SELECT m.*, u.username AS sent_by FROM comm_messages m LEFT JOIN users u ON u.id = m.sent_by_user_id
                 WHERE m.conversation_id = ?' . ($beforeId ? ' AND m.id < ?' : '') . ' ORDER BY m.platform_timestamp DESC, m.id DESC LIMIT 150'
            );
            $msgStmt->execute($beforeId ? [$id, $beforeId] : [$id]);
            $messages = array_reverse($msgStmt->fetchAll());
            $attachments = [];
            if ($messages) {
                $ids = implode(',', array_map(static fn($m) => (int)$m['id'], $messages));
                foreach ($db->query("SELECT id, message_id, attachment_type, mime_type, file_name, download_status, remote_url FROM comm_attachments WHERE message_id IN ($ids)") as $a) {
                    $attachments[(int)$a['message_id']][] = [
                        'id' => (int)$a['id'],
                        'type' => $a['attachment_type'],
                        'mime' => $a['mime_type'],
                        'name' => $a['file_name'],
                        'available' => $a['download_status'] === 'stored',
                        'url' => $a['download_status'] === 'stored' ? 'api/comm_media.php?id=' . (int)$a['id'] : null,
                        'status' => $a['download_status'],
                    ];
                }
            }
            $messagesOut = array_map(static function ($m) use ($attachments) {
                $payload = json_decode((string)$m['payload'], true) ?: [];
                return [
                    'id' => (int)$m['id'],
                    'direction' => $m['direction'],
                    'type' => $m['message_type'],
                    'body' => $m['body'],
                    'status' => $m['status'],
                    'error' => $m['status'] === 'failed' ? $m['error_message'] : null,
                    'source' => $m['source'],
                    'sent_by' => $m['sent_by'],
                    'at' => commIso($m['platform_timestamp'] ?: $m['created_at']),
                    'reply_to' => $m['reply_to_external_id'],
                    'external_id' => $m['external_message_id'],
                    'edited' => isset($payload['edited_at']),
                    'referred_product' => $payload['context']['referred_product'] ?? null,
                    'attachments' => $attachments[(int)$m['id']] ?? [],
                ];
            }, $messages);

            $customer = null;
            $invoices = [];
            if ($contact['customer_id']) {
                $cs = $db->prepare('SELECT id, name, email, phone, address, total_invoices, total_spent, created_at FROM customers WHERE id = ?');
                $cs->execute([$contact['customer_id']]);
                $customer = $cs->fetch() ?: null;
                if ($customer) {
                    $tail = substr(commDigits($customer['phone']), -9);
                    $inv = $db->prepare(
                        "SELECT id, invoice_number, total_amount, payment_status, created_at FROM invoices
                         WHERE customer_name = ? OR (? <> '' AND RIGHT(REGEXP_REPLACE(COALESCE(customer_phone,''), '[^0-9]', ''), 9) = ?)
                         ORDER BY created_at DESC LIMIT 5"
                    );
                    $inv->execute([$customer['name'], $tail, $tail]);
                    $invoices = $inv->fetchAll();
                }
            }

            $prodStmt = $db->prepare(
                'SELECT p.id, p.product_name, p.price, p.stock_quantity, p.reorder_level, p.is_active, p.image, c.name AS category_name, cp.source
                 FROM comm_conversation_products cp JOIN products p ON p.id = cp.product_id LEFT JOIN categories c ON c.id = p.category_id
                 WHERE cp.conversation_id = ? ORDER BY cp.created_at'
            );
            $prodStmt->execute([$id]);

            $templates = [];
            if ($conversation['platform'] === 'whatsapp') {
                $tpl = $db->prepare("SELECT id, name, language, category, components FROM comm_wa_templates WHERE account_id = ? AND status = 'APPROVED' ORDER BY name");
                $tpl->execute([$conversation['account_id']]);
                foreach ($tpl->fetchAll() as $t) {
                    $body = '';
                    $supported = true;
                    foreach (json_decode((string)$t['components'], true) ?: [] as $component) {
                        if (strtoupper($component['type'] ?? '') === 'BODY') {
                            $body = (string)($component['text'] ?? '');
                        }
                        if (strtoupper($component['type'] ?? '') === 'HEADER' && in_array(strtoupper($component['format'] ?? 'TEXT'), ['IMAGE', 'VIDEO', 'DOCUMENT'], true)) {
                            $supported = false;
                        }
                    }
                    preg_match_all('/\{\{\s*(\d+)\s*\}\}/', $body, $mm);
                    if ($supported) {
                        $templates[] = ['id' => (int)$t['id'], 'name' => $t['name'], 'language' => $t['language'], 'category' => $t['category'], 'body' => $body, 'params' => $mm[1] ? max(array_map('intval', $mm[1])) : 0];
                    }
                }
            }

            if ((int)$conversation['unread_count'] > 0) {
                $db->prepare('UPDATE comm_conversations SET unread_count = 0 WHERE id = ?')->execute([$id]);
                commAudit('conversation_read', [], $id, null, (int)$conversation['account_id'], $userId);
                $row['unread_count'] = 0;
            }

            commRespond(200, [
                'conversation' => commSummaryRow($row) + [
                    'notes' => $conversation['notes'],
                    'post_id' => $conversation['post_id'],
                    'post_permalink' => $conversation['post_permalink'],
                    'post_excerpt' => $conversation['post_excerpt'],
                    'referral' => json_decode((string)$conversation['referral'], true),
                    'created_at' => commIso($conversation['created_at']),
                    'account_name' => $account['name'],
                    'account_status' => $account['status'],
                    'account_error' => $account['status'] !== 'connected' ? $account['last_error'] : null,
                ],
                'contact' => [
                    'id' => (int)$contact['id'],
                    'name' => $contact['name'],
                    'phone' => $contact['phone'],
                    'platform_id' => $contact['external_id'],
                    'first_seen' => commIso($contact['created_at']),
                ],
                'customer' => $customer,
                'invoices' => $invoices,
                'messages' => $messagesOut,
                'has_older' => count($messages) === 150,
                'window' => commMessagingWindow($conversation, $account),
                'products' => array_map(static fn($p) => commProductFact($p, commCurrency()) + ['source' => $p['source'], 'has_photo' => catalogueImagePath($p['image']) !== null], $prodStmt->fetchAll()),
                'catalogue_url' => catalogueSettings()['enabled'] ? catalogueUrl() : null,
                'templates' => $templates,
                'staff' => commStaffList($db),
                'can_reply' => commCan('reply'),
                'ai_autoreply_on' => CommAutoResponder::settings()['enabled'],
                'signature' => commConversationSignature($db, $id),
            ]);
        }

        case 'poll': {
            $since = (string)($input['since'] ?? '');
            $sinceTs = strtotime($since) ?: (time() - 60);
            $stmt = $db->prepare(COMM_SUMMARY_SELECT . ' WHERE c.updated_at >= ? ORDER BY c.last_message_at DESC LIMIT 50');
            $stmt->execute([date('Y-m-d H:i:s', $sinceTs - 2)]);
            $openId = (int)($input['open_id'] ?? 0);
            $totals = $db->query("SELECT SUM(unread_count > 0) AS unread_conversations FROM comm_conversations")->fetch();
            commRespond(200, [
                'changed' => array_map('commSummaryRow', $stmt->fetchAll()),
                'open_signature' => $openId ? commConversationSignature($db, $openId) : null,
                'unread_conversations' => (int)$totals['unread_conversations'],
                'server_time' => date('c'),
            ]);
        }

        case 'search_products': {
            $q = trim((string)($input['q'] ?? ''));
            if (mb_strlen($q) < 2) {
                commRespond(200, ['products' => []]);
            }
            $like = '%' . mb_substr($q, 0, 100) . '%';
            $stmt = $db->prepare(
                'SELECT p.id, p.product_name, p.price, p.stock_quantity, p.reorder_level, p.is_active, p.image, c.name AS category_name
                 FROM products p LEFT JOIN categories c ON c.id = p.category_id
                 WHERE p.product_name LIKE ? OR p.barcode LIKE ? OR c.name LIKE ?
                 ORDER BY p.is_active DESC, p.product_name LIMIT 15'
            );
            $stmt->execute([$like, $like, $like]);
            $results = $stmt->fetchAll();
            if (!$results) {
                $results = commFindProducts($db, $q, 10); // fall back to keyword matching ("black rubber tiles")
            }
            $currency = commCurrency();
            commRespond(200, ['products' => array_map(static fn($p) => commProductFact($p, $currency) + ['has_photo' => catalogueImagePath($p['image'] ?? null) !== null], $results)]);
        }

        case 'search_customers': {
            $q = trim((string)($input['q'] ?? ''));
            if (mb_strlen($q) < 2) {
                commRespond(200, ['customers' => []]);
            }
            $like = '%' . mb_substr($q, 0, 100) . '%';
            $stmt = $db->prepare('SELECT id, name, email, phone FROM customers WHERE name LIKE ? OR email LIKE ? OR phone LIKE ? ORDER BY name LIMIT 15');
            $stmt->execute([$like, $like, $like]);
            commRespond(200, ['customers' => $stmt->fetchAll()]);
        }

        // ================================================================= writes
        case 'set_ai': {
            // Pause / resume the AI assistant for one conversation, or clear a handover so the AI may answer again.
            $c = commConversationOr404($repo, $input['id'] ?? 0);
            $mode = ($input['mode'] ?? '') === 'paused' ? 'paused' : 'auto';
            if ($mode === 'auto') {
                $db->prepare("UPDATE comm_conversations SET ai_mode = 'auto', ai_handover_at = NULL, ai_handover_reason = NULL WHERE id = ?")->execute([$c['id']]);
            } else {
                $db->prepare("UPDATE comm_conversations SET ai_mode = 'paused' WHERE id = ?")->execute([$c['id']]);
            }
            commAudit($mode === 'paused' ? 'ai_paused_for_conversation' : 'ai_resumed_for_conversation', [], (int)$c['id'], null, (int)$c['account_id'], $userId);
            commRespond(200, ['ok' => true]);
        }

        case 'mark_read': {
            $c = commConversationOr404($repo, $input['id'] ?? 0);
            $unread = !empty($input['unread']);
            $db->prepare('UPDATE comm_conversations SET unread_count = ? WHERE id = ?')->execute([$unread ? 1 : 0, $c['id']]);
            commAudit($unread ? 'conversation_marked_unread' : 'conversation_read', [], (int)$c['id'], null, (int)$c['account_id'], $userId);
            commRespond(200, ['ok' => true]);
        }

        case 'update': {
            $c = commConversationOr404($repo, $input['id'] ?? 0);
            $changes = [];
            $enums = [
                'status' => ['pending', 'replied', 'closed'],
                'sales_status' => ['new', 'interested', 'quoted', 'won', 'lost'],
                'follow_up_status' => ['none', 'required', 'scheduled', 'done'],
            ];
            foreach ($enums as $field => $allowed) {
                if (array_key_exists($field, $input)) {
                    if (!in_array($input[$field], $allowed, true)) {
                        commRespond(422, ['error' => "Invalid value for $field."]);
                    }
                    $changes[$field] = $input[$field];
                }
            }
            if (array_key_exists('follow_up_at', $input)) {
                $value = trim((string)$input['follow_up_at']);
                $ts = $value === '' ? null : strtotime($value);
                if ($value !== '' && $ts === false) {
                    commRespond(422, ['error' => 'Invalid follow-up date.']);
                }
                $changes['follow_up_at'] = $ts ? date('Y-m-d H:i:s', $ts) : null;
            }
            if (array_key_exists('notes', $input)) {
                $changes['notes'] = mb_substr(trim((string)$input['notes']), 0, 5000) ?: null;
            }
            if (array_key_exists('assigned_user_id', $input)) {
                $assignee = $input['assigned_user_id'] === null || $input['assigned_user_id'] === '' ? null : (int)$input['assigned_user_id'];
                if ($assignee !== null && !commUserCanBeAssigned($db, $assignee)) {
                    commRespond(422, ['error' => 'That staff member does not have Communication Centre access.']);
                }
                $changes['assigned_user_id'] = $assignee;
            }
            if (!$changes) {
                commRespond(422, ['error' => 'Nothing to update.']);
            }
            $sets = implode(', ', array_map(static fn($k) => "$k = ?", array_keys($changes)));
            $db->prepare("UPDATE comm_conversations SET $sets WHERE id = ?")->execute([...array_values($changes), $c['id']]);
            $before = array_intersect_key($c, $changes);
            commAudit(isset($changes['assigned_user_id']) ? 'conversation_assigned' : 'conversation_updated', ['before' => $before, 'after' => $changes], (int)$c['id'], null, (int)$c['account_id'], $userId);
            if (isset($changes['assigned_user_id']) && $changes['assigned_user_id'] && $changes['assigned_user_id'] !== $userId) {
                $db->prepare("INSERT INTO notifications (type, title, message, user_id, priority, action_url) VALUES ('system', ?, ?, ?, 'medium', ?)")
                    ->execute(['Conversation assigned to you', ($_SESSION['username'] ?? 'A colleague') . ' assigned you a customer conversation.', $changes['assigned_user_id'], 'communication_centre.php?conversation=' . (int)$c['id']]);
            }
            commRespond(200, ['ok' => true]);
        }

        case 'link_customer': {
            $c = commConversationOr404($repo, $input['id'] ?? 0);
            $customerId = (int)($input['customer_id'] ?? 0);
            $exists = $db->prepare('SELECT id FROM customers WHERE id = ?');
            $exists->execute([$customerId]);
            if (!$exists->fetchColumn()) {
                commRespond(404, ['error' => 'Customer not found.']);
            }
            $db->prepare('UPDATE comm_contacts SET customer_id = ? WHERE id = ?')->execute([$customerId, $c['contact_id']]);
            commAudit('customer_linked', ['customer_id' => $customerId], (int)$c['id'], null, (int)$c['account_id'], $userId);
            commRespond(200, ['ok' => true]);
        }

        case 'unlink_customer': {
            $c = commConversationOr404($repo, $input['id'] ?? 0);
            $db->prepare('UPDATE comm_contacts SET customer_id = NULL WHERE id = ?')->execute([$c['contact_id']]);
            commAudit('customer_unlinked', [], (int)$c['id'], null, (int)$c['account_id'], $userId);
            commRespond(200, ['ok' => true]);
        }

        case 'create_customer': {
            $c = commConversationOr404($repo, $input['id'] ?? 0);
            $name = mb_substr(trim((string)($input['name'] ?? '')), 0, 255);
            $phone = mb_substr(trim((string)($input['phone'] ?? '')), 0, 30);
            $email = mb_substr(trim((string)($input['email'] ?? '')), 0, 255);
            $address = mb_substr(trim((string)($input['address'] ?? '')), 0, 1000);
            if ($name === '') {
                commRespond(422, ['error' => 'Customer name is required.']);
            }
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                commRespond(422, ['error' => 'Enter a valid email address or leave it blank.']);
            }
            // Duplicate check: same phone (last 9 digits), same email, or same name.
            if (empty($input['confirm_new'])) {
                $tail = substr(commDigits($phone), -9);
                $dup = $db->prepare(
                    "SELECT id, name, email, phone FROM customers
                     WHERE (? <> '' AND RIGHT(REGEXP_REPLACE(COALESCE(phone,''), '[^0-9]', ''), 9) = ?)
                        OR (? <> '' AND email = ?) OR name = ? LIMIT 5"
                );
                $dup->execute([$tail, $tail, $email, $email, $name]);
                $matches = $dup->fetchAll();
                if ($matches) {
                    commRespond(409, ['error' => 'Possible existing customer found. Link the existing record or confirm a new one.', 'matches' => $matches]);
                }
            }
            $db->prepare('INSERT INTO customers (name, email, phone, address) VALUES (?, ?, ?, ?)')
                ->execute([$name, $email ?: null, $phone ?: null, $address ?: null]);
            $customerId = (int)$db->lastInsertId();
            $db->prepare('UPDATE comm_contacts SET customer_id = ? WHERE id = ?')->execute([$customerId, $c['contact_id']]);
            commAudit('customer_created', ['customer_id' => $customerId], (int)$c['id'], null, (int)$c['account_id'], $userId);
            commRespond(200, ['ok' => true, 'customer_id' => $customerId]);
        }

        case 'add_product':
        case 'remove_product': {
            $c = commConversationOr404($repo, $input['id'] ?? 0);
            $productId = (int)($input['product_id'] ?? 0);
            if ($action === 'add_product') {
                $exists = $db->prepare('SELECT id FROM products WHERE id = ?');
                $exists->execute([$productId]);
                if (!$exists->fetchColumn()) {
                    commRespond(404, ['error' => 'Product not found.']);
                }
                $db->prepare("INSERT IGNORE INTO comm_conversation_products (conversation_id, product_id, source, added_by) VALUES (?, ?, 'manual', ?)")
                    ->execute([$c['id'], $productId, $userId]);
                if ($c['sales_status'] === 'new') {
                    $db->prepare("UPDATE comm_conversations SET sales_status = 'interested' WHERE id = ?")->execute([$c['id']]);
                }
            } else {
                $db->prepare('DELETE FROM comm_conversation_products WHERE conversation_id = ? AND product_id = ?')->execute([$c['id'], $productId]);
            }
            commAudit($action === 'add_product' ? 'product_interest_added' : 'product_interest_removed', ['product_id' => $productId], (int)$c['id'], null, (int)$c['account_id'], $userId);
            commRespond(200, ['ok' => true]);
        }

        case 'ai_suggest': {
            $c = commConversationOr404($repo, $input['id'] ?? 0);
            $recent = $_SESSION['comm_ai_requests'] ?? [];
            $recent = array_values(array_filter($recent, static fn($t) => $t > time() - 600));
            if (count($recent) >= 30) {
                commRespond(429, ['error' => 'Too many AI drafts requested. Wait a few minutes.']);
            }
            $recent[] = time();
            $_SESSION['comm_ai_requests'] = $recent;
            session_write_close();
            $result = (new CommAiAssistant($repo))->suggest((int)$c['id'], $userId, mb_substr(trim((string)($input['instruction'] ?? '')), 0, 500));
            commRespond(200, ['suggestion' => $result]);
        }

        case 'ai_discard': {
            $stmt = $db->prepare("UPDATE comm_ai_suggestions SET status = 'discarded' WHERE id = ? AND status = 'generated'");
            $stmt->execute([(int)($input['suggestion_id'] ?? 0)]);
            commAudit('ai_suggestion_discarded', ['suggestion_id' => (int)($input['suggestion_id'] ?? 0)], null, null, null, $userId);
            commRespond(200, ['ok' => true]);
        }

        case 'build_quote': {
            $c = commConversationOr404($repo, $input['id'] ?? 0);
            $items = is_array($input['items'] ?? null) ? $input['items'] : [];
            try {
                $quote = commBuildQuote($db, $items);
            } catch (InvalidArgumentException $e) {
                commRespond(422, ['error' => $e->getMessage()]);
            }
            foreach ($quote['product_ids'] as $pid) {
                $db->prepare("INSERT IGNORE INTO comm_conversation_products (conversation_id, product_id, source, added_by) VALUES (?, ?, 'quote', ?)")
                    ->execute([$c['id'], $pid, $userId]);
            }
            commAudit('quote_prepared', ['total' => $quote['total'], 'currency' => $quote['currency'], 'items' => $items], (int)$c['id'], null, (int)$c['account_id'], $userId);
            commRespond(200, ['quote' => $quote]);
        }

        case 'send': {
            $c = commConversationOr404($repo, $input['id'] ?? 0);
            $attachment = null;
            if (!empty($_FILES['file']) && ($_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                $f = $_FILES['file'];
                if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
                    commRespond(422, ['error' => 'The file upload failed. Try again.']);
                }
                $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
                $allowed = ['image/jpeg' => 5, 'image/png' => 5, 'application/pdf' => 10];
                if (!isset($allowed[$mime])) {
                    commRespond(422, ['error' => 'Only JPG, PNG and PDF files can be sent.']);
                }
                if ($f['size'] > $allowed[$mime] * 1048576) {
                    commRespond(422, ['error' => 'The file is too large (' . $allowed[$mime] . ' MB maximum for this type).']);
                }
                $name = preg_replace('/[^\w.\- ]+/u', '_', basename((string)$f['name'])) ?: 'attachment';
                $attachment = ['path' => $f['tmp_name'], 'mime' => $mime, 'name' => mb_substr($name, 0, 120)];
            }
            $result = (new CommSender($repo))->sendText((int)$c['id'], (string)($input['text'] ?? ''), $userId, [
                'ai_suggestion_id' => !empty($input['ai_suggestion_id']) ? (int)$input['ai_suggestion_id'] : null,
                'ai_approved' => filter_var($input['ai_approved'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'private_reply' => filter_var($input['private_reply'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'attachment' => $attachment,
            ]);
            commRespond($result['ok'] ? 200 : 502, $result);
        }

        case 'send_product_photo': {
            // Staff click "Send photo" on a product: the product's picture goes to the customer with a caption
            // built from live POS data (name, price, availability). Nothing is sent without that click.
            // commSendProductPhoto() also records the outcome in the Product adverts history.
            $c = commConversationOr404($repo, $input['id'] ?? 0);
            $stmt = $db->prepare(
                'SELECT p.id, p.product_name, p.price, p.stock_quantity, p.reorder_level, p.is_active, p.image, c.name AS category_name
                 FROM products p LEFT JOIN categories c ON c.id = p.category_id WHERE p.id = ?'
            );
            $stmt->execute([(int)($input['product_id'] ?? 0)]);
            $product = $stmt->fetch();
            if (!$product || !catalogueImagePath($product['image'])) {
                commRespond(422, ['ok' => false, 'error' => 'This product has no photo yet. Add one on the Product Photos page.']);
            }
            $result = commSendProductPhoto($repo, (int)$c['id'], $product, (string)($input['caption'] ?? ''), $userId);
            commRespond($result['ok'] ? 200 : (isset($result['kind']) ? 422 : 502), $result);
        }

        case 'send_template': {
            $c = commConversationOr404($repo, $input['id'] ?? 0);
            $params = is_array($input['params'] ?? null) ? array_slice($input['params'], 0, 20) : [];
            $result = (new CommSender($repo))->sendTemplate((int)$c['id'], (int)($input['template_id'] ?? 0), $params, $userId);
            commRespond($result['ok'] ? 200 : 502, $result);
        }

        default:
            commRespond(400, ['error' => 'Unknown action.']);
    }
} catch (CommSendException $e) {
    commRespond(422, ['ok' => false, 'error' => $e->getMessage(), 'kind' => $e->kind]);
} catch (Throwable $e) {
    error_log('Communication API error (' . $action . '): ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    $missing = $e instanceof PDOException && ($e->errorInfo[0] ?? '') === '42S02';
    commRespond($missing ? 503 : 500, ['error' => $missing
        ? 'Communication Centre tables are missing. Run: php database/migrations/20261113_communication_centre.php'
        : 'Something went wrong. The error was logged for the administrator.']);
}

function commConversationSignature(PDO $db, int $conversationId): string
{
    $stmt = $db->prepare('SELECT COUNT(*) AS n, MAX(updated_at) AS u FROM comm_messages WHERE conversation_id = ?');
    $stmt->execute([$conversationId]);
    $r = $stmt->fetch();
    $c = $db->prepare('SELECT updated_at FROM comm_conversations WHERE id = ?');
    $c->execute([$conversationId]);
    return md5($r['n'] . '|' . $r['u'] . '|' . $c->fetchColumn());
}
