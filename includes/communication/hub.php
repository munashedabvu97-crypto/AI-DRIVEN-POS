<?php
/**
 * Communication Centre hub: real integration status, product adverts and the activity timeline.
 *
 * Honesty rules this file follows:
 *  - Status comes only from stored account rows, Meta webhook records and configuration checks.
 *  - Nothing is shown as "synced" that is not: messages arrive through Meta webhooks after an account
 *    is connected; older chat history is never imported.
 *  - An advert is recorded only after Meta answers. Failures are recorded as failures.
 *  - WhatsApp has no broadcast or Status API for businesses, so adverts go to one customer at a time
 *    (inside the 24-hour customer service window) or are shared manually by the user.
 */

require_once __DIR__ . '/sender.php';
require_once __DIR__ . '/accounts.php';
require_once __DIR__ . '/ai_assistant.php';
require_once __DIR__ . '/../catalogue.php';

const COMM_FB_POST_SCOPE = 'pages_manage_posts';

// ===================================================================== integration status

/** Real status for each platform plus website chat and AI auto-reply. Never returns token values. */
function commIntegrationStatus(PDO $db): array
{
    $repo = new CommRepository($db);
    $config = commConfigStatus();
    $missingSetup = [];
    if (!$config['meta_app_id'] || !$config['meta_app_secret']) {
        $missingSetup[] = 'Meta app ID and secret';
    }
    if (!$config['app_base_url_https']) {
        $missingSetup[] = 'public HTTPS address';
    }
    if (!$config['encryption_key']) {
        $missingSetup[] = 'encryption key';
    }

    $webhookObject = COMM_WEBHOOK_OBJECTS;
    $allAccounts = $repo->accounts();
    $platforms = [];
    foreach (['facebook', 'whatsapp'] as $platform) {
        $connection = commConnectionState($platform, $allAccounts);
        $account = $repo->activeAccount($platform);
        $settings = $account ? $repo->accountSettings($account) : [];
        $scopes = ($account && !empty($account['token_scopes'])) ? array_map('trim', explode(',', $account['token_scopes'])) : null;

        $lastWebhook = $db->prepare('SELECT MAX(received_at) FROM comm_webhook_events WHERE object_type = ?');
        $lastWebhook->execute([$webhookObject[$platform]]);
        $counts = $db->prepare(
            "SELECT COUNT(*) AS conversations, COALESCE(SUM(unread_count), 0) AS unread,
                    MAX(last_inbound_at) AS last_inbound
             FROM comm_conversations WHERE platform = ?"
        );
        $counts->execute([$platform]);
        $c = $counts->fetch(PDO::FETCH_ASSOC);

        // Same vocabulary as Communication Settings: connected, attention, disconnected, not_connected.
        $state = $connection['key'];
        $label = $connection['label'];
        $shown = $connection['account']; // the active account, or the last disconnected one

        $capabilities = [];
        if ($platform === 'facebook') {
            $live = $state === 'connected';
            $capabilities[] = ['label' => 'Receive and reply to Messenger chats', 'ok' => $live];
            $capabilities[] = ['label' => 'Page comments', 'ok' => $live && !empty($settings['comments_enabled'])];
            $canPost = $live && ($scopes === null || in_array(COMM_FB_POST_SCOPE, $scopes, true));
            $capabilities[] = ['label' => 'Publish product posts to the Page', 'ok' => $canPost,
                'note' => $live && !$canPost ? 'Reconnect the Page and approve "' . COMM_FB_POST_SCOPE . '".' : null];
        } else {
            $live = $state === 'connected';
            $templates = 0;
            if ($account) {
                $t = $db->prepare("SELECT COUNT(*) FROM comm_wa_templates WHERE account_id = ? AND status = 'APPROVED'");
                $t->execute([$account['id']]);
                $templates = (int)$t->fetchColumn();
            }
            $capabilities[] = ['label' => 'Receive messages and reply within 24 hours', 'ok' => $live];
            $capabilities[] = ['label' => 'Approved message templates (' . $templates . ')', 'ok' => $live && $templates > 0];
            $capabilities[] = ['label' => 'Send product photos to a customer', 'ok' => $live];
            $capabilities[] = ['label' => 'Broadcasts and WhatsApp Status', 'ok' => false,
                'note' => 'Not available through the WhatsApp Cloud API. Share manually from your phone.'];
        }

        $platforms[$platform] = [
            'platform' => $platform,
            'title' => $platform === 'whatsapp' ? 'WhatsApp' : 'Facebook',
            'state' => $state,
            'label' => $label,
            'name' => $shown ? ($platform === 'whatsapp' ? trim(($shown['name'] ?? '') . ' ' . ($shown['display_phone'] ?? '')) : ($shown['name'] ?? '')) : null,
            'error' => $state === 'attention' ? $connection['reason'] : null,
            'last_checked_at' => $account['last_checked_at'] ?? null,
            'token_expires_at' => $account['token_expires_at'] ?? null,
            'last_webhook_at' => $lastWebhook->fetchColumn() ?: null,
            'last_inbound_at' => $c['last_inbound'] ?: null,
            'conversations' => (int)$c['conversations'],
            'unread' => (int)$c['unread'],
            'capabilities' => $capabilities,
            'can_post' => $platform === 'facebook' ? ($capabilities[2]['ok'] ?? false) : false,
        ];
    }

    $openAi = $config['openai_key'];
    return [
        'platforms' => $platforms,
        'setup_missing' => $missingSetup,
        'webchat' => commSetting('ai_webchat_enabled', '0') === '1' && commSetting('catalogue_enabled', '0') === '1',
        'catalogue' => commSetting('catalogue_enabled', '0') === '1',
        'ai_autoreply' => commSetting('ai_autoreply_enabled', '0') === '1',
        'ai_engine' => $openAi ? 'OpenAI (falls back to rule-based answers if the key fails)' : 'Rule-based answers (no OpenAI key)',
    ];
}

// ===================================================================== adverts

/** Active product with its category, or null. Archived products cannot be advertised. */
function commAdvertProduct(PDO $db, int $productId): ?array
{
    $stmt = $db->prepare(
        'SELECT p.id, p.product_name, p.description, p.price, p.stock_quantity, p.reorder_level, p.is_active, p.image, c.name AS category_name
         FROM products p LEFT JOIN categories c ON c.id = p.category_id WHERE p.id = ? AND p.is_active = 1'
    );
    $stmt->execute([$productId]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** Products that can be advertised (active), photo first. */
function commAdvertProducts(PDO $db, string $q = ''): array
{
    $sql = 'SELECT p.id, p.product_name, p.price, p.stock_quantity, p.reorder_level, p.is_active, p.image, c.name AS category_name
            FROM products p LEFT JOIN categories c ON c.id = p.category_id WHERE p.is_active = 1';
    $params = [];
    if ($q !== '') {
        $sql .= ' AND (p.product_name LIKE ? OR c.name LIKE ? OR p.barcode LIKE ?)';
        $like = '%' . $q . '%';
        $params = [$like, $like, $like];
    }
    $stmt = $db->prepare($sql . ' ORDER BY p.product_name LIMIT 200');
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) {
        $r['has_photo'] = catalogueImagePath($r['image']) !== null;
    }
    unset($r);
    usort($rows, static fn($a, $b) => [$b['has_photo'], $a['product_name']] <=> [$a['has_photo'], $b['product_name']]);
    return $rows;
}

/** Default advert text from live POS data only (name, description, price, availability). */
function commAdvertCaption(array $product): string
{
    $fact = commProductFact($product, commCurrency());
    $lines = [$fact['name']];
    $description = trim(preg_replace('/\s+/u', ' ', (string)($product['description'] ?? '')));
    if ($description !== '') {
        $lines[] = mb_strlen($description) > 300 ? mb_substr($description, 0, 299) . '…' : $description;
    }
    $lines[] = 'Price: ' . $fact['currency'] . ' ' . $fact['unit_price'];
    $lines[] = $fact['availability'] === 'out of stock' ? 'Currently out of stock: ask us about availability.' : 'Available now.';
    $business = trim((string)commSetting('business_name'));
    $location = trim((string)commSetting('business_location'));
    if ($business !== '' || $location !== '') {
        $lines[] = trim($business . ($location !== '' ? ', ' . $location : ''));
    }
    $lines[] = 'Message us to order.';
    return implode("\n", $lines);
}

/**
 * A JPG/PNG copy of the product photo that Meta accepts.
 * @return array{path:string,mime:string,tmp:?string}
 */
function commProductImageForSend(array $product): array
{
    $path = catalogueImagePath($product['image'] ?? null);
    if (!$path) {
        throw new RuntimeException('This product has no photo yet. Add one on the Product Photos page or in the Database section.');
    }
    $mime = mime_content_type($path) ?: '';
    if (in_array($mime, ['image/jpeg', 'image/png'], true)) {
        return ['path' => $path, 'mime' => $mime, 'tmp' => null];
    }
    $img = function_exists('imagecreatefromstring') ? @imagecreatefromstring((string)file_get_contents($path)) : false;
    if (!$img) {
        throw new RuntimeException('This photo format cannot be sent. Replace it with a JPG or PNG.');
    }
    $tmp = tempnam(sys_get_temp_dir(), 'pp') . '.jpg';
    imagejpeg($img, $tmp, 85);
    imagedestroy($img);
    return ['path' => $tmp, 'mime' => 'image/jpeg', 'tmp' => $tmp];
}

/** True when the comm_adverts migration has been run. */
function commAdvertsReady(PDO $db): bool
{
    try {
        $db->query('SELECT 1 FROM comm_adverts LIMIT 1');
        return true;
    } catch (PDOException $e) {
        return false;
    }
}

/** Record an advert outcome. Never throws: a message that really went out must not be reported as failed. */
function commRecordAdvert(PDO $db, array $product, string $channel, array $fields, ?int $userId): int
{
    try {
        return commInsertAdvert($db, $product, $channel, $fields, $userId);
    } catch (PDOException $e) {
        error_log('Advert history could not be recorded (run database/migrations/20261122_comm_adverts.php): ' . $e->getMessage());
        return 0;
    }
}

function commInsertAdvert(PDO $db, array $product, string $channel, array $fields, ?int $userId): int
{
    $db->prepare(
        'INSERT INTO comm_adverts (product_id, product_name, price, channel, account_id, conversation_id, message_id, caption, status, external_id, permalink, error_message, created_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        (int)$product['id'], mb_substr((string)$product['product_name'], 0, 255), $product['price'] ?? null, $channel,
        $fields['account_id'] ?? null, $fields['conversation_id'] ?? null, $fields['message_id'] ?? null,
        $fields['caption'] ?? null, $fields['status'], $fields['external_id'] ?? null, $fields['permalink'] ?? null,
        $fields['error'] ?? null, $userId,
    ]);
    return (int)$db->lastInsertId();
}

/**
 * Send one product's photo + caption to one customer conversation (WhatsApp or Messenger).
 * Used by the inbox ("Send photo") and the Product adverts section. Records the outcome.
 */
function commSendProductPhoto(CommRepository $repo, int $conversationId, array $product, ?string $caption, int $userId, ?CommSender $sender = null): array
{
    $db = $repo->db();
    $conversation = $repo->conversation($conversationId);
    if (!$conversation) {
        return ['ok' => false, 'error' => 'Conversation not found.'];
    }
    $fact = commProductFact($product, commCurrency());
    $caption = trim((string)$caption) !== ''
        ? mb_substr(trim((string)$caption), 0, 1000)
        : $fact['name'] . ' — ' . $fact['currency'] . ' ' . $fact['unit_price'] . ' each, '
          . (in_array($fact['availability'], ['in stock', 'low stock'], true) ? 'available (' . $fact['stock_quantity'] . ' in stock)' : $fact['availability']) . '.';
    try {
        $image = commProductImageForSend($product);
    } catch (RuntimeException $e) {
        return ['ok' => false, 'error' => $e->getMessage()];
    }
    try {
        $result = ($sender ?? new CommSender($repo))->sendText($conversationId, $caption, $userId, [
            'attachment' => ['path' => $image['path'], 'mime' => $image['mime'],
                'name' => preg_replace('/[^\w.\- ]+/u', '_', $fact['name']) . ($image['mime'] === 'image/png' ? '.png' : '.jpg')],
        ]);
    } catch (CommSendException $e) {
        $result = ['ok' => false, 'error' => $e->getMessage(), 'kind' => $e->kind];
    } finally {
        if ($image['tmp']) {
            @unlink($image['tmp']);
        }
    }
    $channel = $conversation['platform'] === 'whatsapp' ? 'whatsapp_message' : 'messenger_message';
    commRecordAdvert($db, $product, $channel, [
        'account_id' => (int)$conversation['account_id'], 'conversation_id' => $conversationId,
        'message_id' => $result['message_id'] ?? null, 'caption' => $caption,
        'status' => $result['ok'] ? 'sent' : 'failed', 'external_id' => $result['external_id'] ?? null,
        'error' => $result['ok'] ? null : ($result['error'] ?? 'Sending failed.'),
    ], $userId);
    if ($result['ok']) {
        $db->prepare("INSERT IGNORE INTO comm_conversation_products (conversation_id, product_id, source, added_by) VALUES (?, ?, 'manual', ?)")
            ->execute([$conversationId, $product['id'], $userId]);
        commAudit('product_photo_sent', ['product_id' => (int)$product['id']], $conversationId, $result['message_id'] ?? null, (int)$conversation['account_id'], $userId);
    }
    return $result;
}

/** Publish a product photo post on the connected Facebook Page (Pages API, needs pages_manage_posts). */
function commPublishPagePost(CommRepository $repo, array $product, string $caption, int $userId, ?MetaGraphClient $graph = null): array
{
    $db = $repo->db();
    $caption = mb_substr(trim($caption), 0, 2000);
    if ($caption === '') {
        return ['ok' => false, 'error' => 'Write the advert text first.'];
    }
    $account = $repo->activeAccount('facebook');
    if (!$account || $account['status'] !== 'connected') {
        return ['ok' => false, 'error' => 'No working Facebook Page is connected. Connect it in Communication Settings.'];
    }
    $token = $repo->token($account);
    if (!$token) {
        return ['ok' => false, 'error' => 'The stored Page token cannot be read. Reconnect the Page in Communication Settings.'];
    }
    try {
        $image = commProductImageForSend($product);
    } catch (RuntimeException $e) {
        return ['ok' => false, 'error' => $e->getMessage()];
    }
    $graph = $graph ?? new MetaGraphClient();
    try {
        $r = $graph->request('POST', $account['external_id'] . '/photos', ['message' => $caption, 'published' => 'true'], $token,
            ['source' => new CURLFile($image['path'], $image['mime'], 'product.' . ($image['mime'] === 'image/png' ? 'png' : 'jpg'))]);
    } finally {
        if ($image['tmp']) {
            @unlink($image['tmp']);
        }
    }
    if (!$r['ok']) {
        $error = commExplainError($r['error'], 'facebook');
        if (in_array($r['error']['kind'] ?? '', ['token_expired', 'permission'], true)) {
            $repo->noteApiFailure($account, $r['error']);
        }
        commRecordAdvert($db, $product, 'facebook_page', ['account_id' => (int)$account['id'], 'caption' => $caption, 'status' => 'failed', 'error' => $error], $userId);
        commAudit('advert_post_failed', ['product_id' => (int)$product['id'], 'error' => $r['error']], null, null, (int)$account['id'], $userId);
        return ['ok' => false, 'error' => $error];
    }
    $postId = (string)($r['data']['post_id'] ?? $r['data']['id'] ?? '');
    $permalink = null;
    if ($postId !== '') {
        $p = $graph->request('GET', $postId, ['fields' => 'permalink_url'], $token);
        $permalink = $p['ok'] ? ($p['data']['permalink_url'] ?? null) : null;
        $permalink = $permalink ?: 'https://www.facebook.com/' . rawurlencode($postId);
    }
    $advertId = commRecordAdvert($db, $product, 'facebook_page', [
        'account_id' => (int)$account['id'], 'caption' => $caption, 'status' => 'published',
        'external_id' => $postId ?: null, 'permalink' => $permalink,
    ], $userId);
    commAudit('advert_published', ['product_id' => (int)$product['id'], 'advert_id' => $advertId, 'post_id' => $postId], null, null, (int)$account['id'], $userId);
    return ['ok' => true, 'post_id' => $postId, 'permalink' => $permalink];
}

/** Conversations that can receive a product photo right now (24-hour window open, account working). */
function commAdvertTargets(PDO $db): array
{
    $rows = $db->query(
        "SELECT c.*, ct.name AS contact_name, ct.phone AS contact_phone, a.status AS account_status, a.settings
         FROM comm_conversations c
         JOIN comm_contacts ct ON ct.id = c.contact_id
         JOIN comm_accounts a ON a.id = c.account_id
         WHERE c.thread_type = 'message' AND a.status = 'connected' AND c.last_inbound_at IS NOT NULL
         ORDER BY c.last_inbound_at DESC LIMIT 100"
    )->fetchAll(PDO::FETCH_ASSOC);
    $targets = [];
    foreach ($rows as $r) {
        $window = commMessagingWindow($r, ['settings' => $r['settings']]);
        if ($window['can_free_text']) {
            $targets[] = [
                'id' => (int)$r['id'],
                'platform' => $r['platform'],
                'name' => $r['contact_name'] ?: ($r['contact_phone'] ?: ($r['platform'] === 'whatsapp' ? 'WhatsApp customer' : 'Facebook user')),
                'expires_at' => $window['expires_at'],
            ];
        }
    }
    return $targets;
}

function commAdvertHistory(PDO $db, int $limit = 50): array
{
    $stmt = $db->prepare(
        'SELECT ad.*, u.username, ct.name AS contact_name, ct.phone AS contact_phone
         FROM comm_adverts ad
         LEFT JOIN users u ON u.id = ad.created_by
         LEFT JOIN comm_conversations c ON c.id = ad.conversation_id
         LEFT JOIN comm_contacts ct ON ct.id = c.contact_id
         ORDER BY ad.created_at DESC, ad.id DESC LIMIT ?'
    );
    $stmt->bindValue(1, $limit, PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// ===================================================================== activity

/** Activity groups shown as filters. 'admin' entries are visible only to users who can manage settings. */
const COMM_ACTIVITY_GROUPS = [
    'messages' => 'Messages',
    'adverts' => 'Adverts',
    'connections' => 'Connections',
    'customers' => 'Customers & conversations',
    'ai' => 'AI assistant',
    'admin' => 'Settings & staff access',
];

/** @return array{label:string,icon:string,group:string,tone:string} */
function commActivityLabel(string $action): array
{
    static $map = [
        'message_sent' => ['Reply sent by staff', 'send', 'messages', 'ok'],
        'message_sent_ai_approved' => ['AI-drafted reply approved and sent', 'send-check', 'messages', 'ok'],
        'message_sent_ai_auto' => ['Automatic AI reply sent', 'robot', 'messages', 'ok'],
        'message_send_failed' => ['Message could not be sent', 'exclamation-triangle', 'messages', 'bad'],
        'product_photo_sent' => ['Product photo sent to a customer', 'image', 'adverts', 'ok'],
        'advert_published' => ['Product advert published on Facebook Page', 'megaphone', 'adverts', 'ok'],
        'advert_post_failed' => ['Facebook Page advert failed', 'megaphone', 'adverts', 'bad'],
        'quote_prepared' => ['Quote prepared', 'receipt', 'messages', 'info'],
        'facebook_login_completed' => ['Facebook login completed', 'facebook', 'connections', 'info'],
        'facebook_login_cancelled' => ['Facebook login cancelled', 'facebook', 'connections', 'warn'],
        'facebook_page_connected' => ['Facebook Page connected', 'facebook', 'connections', 'ok'],
        'facebook_disconnected' => ['Facebook Page disconnected', 'facebook', 'connections', 'warn'],
        'whatsapp_connected' => ['WhatsApp number connected', 'whatsapp', 'connections', 'ok'],
        'whatsapp_disconnected' => ['WhatsApp number disconnected', 'whatsapp', 'connections', 'warn'],
        'whatsapp_templates_synced' => ['WhatsApp templates refreshed', 'arrow-repeat', 'connections', 'info'],
        'account_checked' => ['Connection checked: working', 'plug', 'connections', 'ok'],
        'account_check_failed' => ['Connection check failed', 'plug', 'connections', 'bad'],
        'account_token_expired' => ['Access token expired', 'key', 'connections', 'bad'],
        'account_permission_error' => ['Permission error from Meta', 'shield-exclamation', 'connections', 'bad'],
        'account_error' => ['Meta API error', 'exclamation-octagon', 'connections', 'bad'],
        'account_connected' => ['Connection restored', 'plug', 'connections', 'ok'],
        'webhook_retry' => ['Failed webhooks retried', 'arrow-clockwise', 'connections', 'info'],
        'conversation_read' => ['Conversation opened', 'envelope-open', 'customers', 'info'],
        'conversation_marked_unread' => ['Conversation marked unread', 'envelope', 'customers', 'info'],
        'conversation_assigned' => ['Conversation assigned', 'person-check', 'customers', 'info'],
        'conversation_updated' => ['Conversation updated', 'pencil', 'customers', 'info'],
        'customer_linked' => ['Linked to a POS customer', 'link-45deg', 'customers', 'info'],
        'customer_unlinked' => ['Unlinked from POS customer', 'link', 'customers', 'info'],
        'customer_created' => ['POS customer created from chat', 'person-plus', 'customers', 'ok'],
        'customer_auto_linked' => ['Matched to a POS customer by phone', 'link-45deg', 'customers', 'info'],
        'product_interest_added' => ['Product added to conversation', 'bag-plus', 'customers', 'info'],
        'product_interest_removed' => ['Product removed from conversation', 'bag-dash', 'customers', 'info'],
        'ai_suggestion_generated' => ['AI reply drafted', 'stars', 'ai', 'info'],
        'ai_suggestion_discarded' => ['AI draft discarded', 'x-circle', 'ai', 'info'],
        'ai_handover' => ['AI handed the chat to staff', 'person-raised-hand', 'ai', 'warn'],
        'ai_paused_for_conversation' => ['AI paused for a conversation', 'pause-circle', 'ai', 'info'],
        'ai_resumed_for_conversation' => ['AI resumed for a conversation', 'play-circle', 'ai', 'info'],
        'ai_assistant_settings_updated' => ['AI assistant settings changed', 'sliders', 'admin', 'info'],
        'meta_app_credentials_saved' => ['Meta app credentials saved', 'key', 'admin', 'info'],
        'public_address_saved' => ['Public address saved', 'globe', 'admin', 'info'],
        'openai_key_saved' => ['OpenAI key saved', 'key', 'admin', 'info'],
        'business_reply_info_updated' => ['Business reply information updated', 'info-circle', 'admin', 'info'],
        'staff_access_changed' => ['Staff access changed', 'people', 'admin', 'info'],
        'human_agent_tag_enabled' => ['Messenger Human Agent tag enabled', 'toggle-on', 'admin', 'info'],
        'human_agent_tag_disabled' => ['Messenger Human Agent tag disabled', 'toggle-off', 'admin', 'info'],
    ];
    $m = $map[$action] ?? [ucfirst(str_replace('_', ' ', $action)), 'dot', 'admin', 'info'];
    return ['label' => $m[0], 'icon' => $m[1], 'group' => $m[2], 'tone' => $m[3]];
}

/** Actions belonging to a group (for SQL filtering). */
function commActivityActions(string $group): array
{
    $actions = [];
    foreach ([
        'message_sent', 'message_sent_ai_approved', 'message_sent_ai_auto', 'message_send_failed', 'product_photo_sent', 'advert_published',
        'advert_post_failed', 'quote_prepared', 'facebook_login_completed', 'facebook_login_cancelled', 'facebook_page_connected',
        'facebook_disconnected', 'whatsapp_connected', 'whatsapp_disconnected', 'whatsapp_templates_synced', 'account_checked',
        'account_check_failed', 'account_token_expired', 'account_permission_error', 'account_error', 'account_connected', 'webhook_retry',
        'conversation_read', 'conversation_marked_unread', 'conversation_assigned', 'conversation_updated', 'customer_linked',
        'customer_unlinked', 'customer_created', 'customer_auto_linked', 'product_interest_added', 'product_interest_removed',
        'ai_suggestion_generated', 'ai_suggestion_discarded', 'ai_handover', 'ai_paused_for_conversation', 'ai_resumed_for_conversation',
        'ai_assistant_settings_updated', 'meta_app_credentials_saved', 'public_address_saved', 'openai_key_saved',
        'business_reply_info_updated', 'staff_access_changed', 'human_agent_tag_enabled', 'human_agent_tag_disabled',
    ] as $a) {
        if (commActivityLabel($a)['group'] === $group) {
            $actions[] = $a;
        }
    }
    return $actions;
}

/** Short, safe summary of an audit entry (whitelisted fields only; never tokens, keys or message bodies). */
function commActivityDetail(string $action, ?string $detailsJson, array $row): string
{
    $d = json_decode((string)$detailsJson, true) ?: [];
    $parts = [];
    if (!empty($row['contact_name']) || !empty($row['contact_phone'])) {
        $parts[] = 'Customer: ' . ($row['contact_name'] ?: $row['contact_phone']);
    }
    if (isset($d['product_id']) && !empty($row['product_name'])) {
        $parts[] = 'Product: ' . $row['product_name'];
    }
    if (isset($d['error']['message']) && is_string($d['error']['message'])) {
        $parts[] = 'Meta said: ' . commPreview($d['error']['message'], 140);
    } elseif (isset($d['error']) && is_string($d['error'])) {
        $parts[] = commPreview($d['error'], 140);
    }
    if (isset($d['reason']) && is_string($d['reason'])) {
        $parts[] = 'Reason: ' . commPreview($d['reason'], 100);
    }
    if (isset($d['count'])) {
        $parts[] = (int)$d['count'] . ' template(s)';
    }
    if (isset($d['processed'])) {
        $parts[] = (int)$d['processed'] . ' processed, ' . (int)($d['failed'] ?? 0) . ' failed';
    }
    if (isset($d['total'], $d['currency'])) {
        $parts[] = 'Total: ' . $d['currency'] . ' ' . number_format((float)$d['total'], 2);
    }
    if (!empty($d['warnings']) && is_array($d['warnings'])) {
        $parts[] = commPreview(implode(' ', array_filter($d['warnings'], 'is_string')), 140);
    }
    if ($action === 'facebook_page_connected' && !empty($d['name'])) {
        $parts[] = 'Page: ' . $d['name'];
    }
    return implode(' · ', $parts);
}

/**
 * Activity timeline from comm_audit_log (real recorded events only).
 * @return array{rows:array,total:int}
 */
function commActivity(PDO $db, string $group, bool $canManage, int $limit, int $offset): array
{
    $where = [];
    $params = [];
    if (!$canManage) {
        $hidden = commActivityActions('admin');
        $where[] = 'l.action NOT IN (' . implode(',', array_fill(0, count($hidden), '?')) . ')';
        $params = array_merge($params, $hidden);
        $where[] = "l.action NOT LIKE 'human_agent_tag_%'";
    }
    if (isset(COMM_ACTIVITY_GROUPS[$group]) && ($group !== 'admin' || $canManage)) {
        $actions = commActivityActions($group);
        $where[] = 'l.action IN (' . implode(',', array_fill(0, count($actions), '?')) . ')';
        $params = array_merge($params, $actions);
    }
    $sqlWhere = $where ? ' WHERE ' . implode(' AND ', $where) : '';
    $count = $db->prepare('SELECT COUNT(*) FROM comm_audit_log l' . $sqlWhere);
    $count->execute($params);
    $stmt = $db->prepare(
        "SELECT l.id, l.action, l.details, l.created_at, l.conversation_id, u.username, a.platform,
                ct.name AS contact_name, ct.phone AS contact_phone, p.product_name
         FROM comm_audit_log l
         LEFT JOIN users u ON u.id = l.user_id
         LEFT JOIN comm_accounts a ON a.id = l.account_id
         LEFT JOIN comm_conversations c ON c.id = l.conversation_id
         LEFT JOIN comm_contacts ct ON ct.id = c.contact_id
         LEFT JOIN products p ON p.id = CAST(JSON_UNQUOTE(JSON_EXTRACT(l.details, '$.product_id')) AS UNSIGNED)
         $sqlWhere
         ORDER BY l.created_at DESC, l.id DESC LIMIT " . (int)$limit . ' OFFSET ' . (int)$offset
    );
    $stmt->execute($params);
    return ['rows' => $stmt->fetchAll(PDO::FETCH_ASSOC), 'total' => (int)$count->fetchColumn()];
}

/** Message and webhook counts for the last 7 days (real records only). */
function commActivityStats(PDO $db): array
{
    $m = $db->query(
        "SELECT COALESCE(SUM(direction = 'inbound'), 0) AS received,
                COALESCE(SUM(direction = 'outbound' AND status IN ('sent','delivered','read')), 0) AS sent,
                COALESCE(SUM(direction = 'outbound' AND source = 'ai_auto' AND status IN ('sent','delivered','read')), 0) AS ai_sent,
                COALESCE(SUM(direction = 'outbound' AND status = 'failed'), 0) AS failed
         FROM comm_messages WHERE created_at >= NOW() - INTERVAL 7 DAY"
    )->fetch(PDO::FETCH_ASSOC);
    $w = $db->query(
        "SELECT COUNT(*) AS total, COALESCE(SUM(status = 'failed'), 0) AS failed
         FROM comm_webhook_events WHERE received_at >= NOW() - INTERVAL 7 DAY"
    )->fetch(PDO::FETCH_ASSOC);
    $a = $db->query("SELECT COUNT(*) FROM comm_adverts WHERE created_at >= NOW() - INTERVAL 7 DAY AND status <> 'failed'")->fetchColumn();
    return [
        'received' => (int)$m['received'], 'sent' => (int)$m['sent'], 'ai_sent' => (int)$m['ai_sent'],
        'failed' => (int)$m['failed'], 'webhooks' => (int)$w['total'], 'webhooks_failed' => (int)$w['failed'], 'adverts' => (int)$a,
    ];
}
