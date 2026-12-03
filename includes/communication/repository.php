<?php
/**
 * Data access for connected accounts, contacts, conversations, messages and media.
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/meta_client.php';

class CommRepository
{
    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? commDb();
    }

    public function db(): PDO
    {
        return $this->db;
    }

    // ------------------------------------------------------------------ accounts

    public function account(int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM comm_accounts WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->fetch() ?: null;
    }

    public function accountByExternal(string $platform, string $externalId): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM comm_accounts WHERE platform = ? AND external_id = ?');
        $stmt->execute([$platform, $externalId]);
        return $stmt->fetch() ?: null;
    }

    /** The active (not disconnected) account for a platform, newest first. */
    public function activeAccount(string $platform): ?array
    {
        $stmt = $this->db->prepare("SELECT * FROM comm_accounts WHERE platform = ? AND status <> 'disconnected' ORDER BY connected_at DESC, id DESC LIMIT 1");
        $stmt->execute([$platform]);
        return $stmt->fetch() ?: null;
    }

    public function accounts(): array
    {
        return $this->db->query('SELECT * FROM comm_accounts ORDER BY platform, status = \'disconnected\', connected_at DESC')->fetchAll();
    }

    public function token(array $account): ?string
    {
        return commDecrypt($account['access_token_enc'] ?? null);
    }

    public function accountSettings(array $account): array
    {
        $settings = json_decode((string)($account['settings'] ?? ''), true);
        return is_array($settings) ? $settings : [];
    }

    /**
     * Insert or reconnect an account. Existing conversations stay linked because
     * the (platform, external_id) row is reused.
     */
    public function saveAccount(string $platform, string $externalId, array $fields, string $token, ?int $userId): int
    {
        $existing = $this->accountByExternal($platform, $externalId);
        $data = [
            'business_account_id' => $fields['business_account_id'] ?? null,
            'name' => $fields['name'] ?? null,
            'display_phone' => $fields['display_phone'] ?? null,
            'access_token_enc' => commEncrypt($token),
            'token_type' => $fields['token_type'] ?? null,
            'token_expires_at' => $fields['token_expires_at'] ?? null,
            'token_scopes' => $fields['token_scopes'] ?? null,
            'status' => 'connected',
            'last_error' => null,
            'last_checked_at' => commNow(),
            'settings' => commJson(($existing ? $this->accountSettings($existing) : []) + ($fields['settings'] ?? [])),
            'connected_by' => $userId,
            'connected_at' => commNow(),
            'disconnected_at' => null,
        ];
        if ($existing) {
            $sets = implode(', ', array_map(static fn($k) => "$k = ?", array_keys($data)));
            $stmt = $this->db->prepare("UPDATE comm_accounts SET $sets WHERE id = ?");
            $stmt->execute([...array_values($data), $existing['id']]);
            return (int)$existing['id'];
        }
        $data = ['platform' => $platform, 'external_id' => $externalId] + $data;
        $cols = implode(', ', array_keys($data));
        $marks = implode(', ', array_fill(0, count($data), '?'));
        $this->db->prepare("INSERT INTO comm_accounts ($cols) VALUES ($marks)")->execute(array_values($data));
        return (int)$this->db->lastInsertId();
    }

    public function updateAccountStatus(int $accountId, string $status, ?string $error = null): void
    {
        $stmt = $this->db->prepare('UPDATE comm_accounts SET status = ?, last_error = ?, last_checked_at = ? WHERE id = ?');
        $stmt->execute([$status, $error, commNow(), $accountId]);
    }

    /**
     * Record an API failure against the account when it indicates a token or
     * permission problem, and alert administrators once per state change.
     */
    public function noteApiFailure(array $account, array $error): void
    {
        $kind = $error['kind'] ?? '';
        $status = $kind === 'token_expired' ? 'token_expired' : ($kind === 'permission' ? 'permission_error' : null);
        if ($status === null) {
            return;
        }
        $message = commExplainError($error, $account['platform']);
        $this->updateAccountStatus((int)$account['id'], $status, $message);
        if ($account['status'] !== $status) {
            commAudit('account_' . $status, ['error' => $error], null, null, (int)$account['id'], null);
            commNotifyStaff(
                ($account['platform'] === 'whatsapp' ? 'WhatsApp' : 'Facebook') . ' connection needs attention',
                $message,
                'high',
                'communication_settings.php',
                true
            );
        }
    }

    // ------------------------------------------------------------------ contacts & conversations

    public function upsertContact(array $account, string $externalId, ?string $name = null, ?string $phone = null): array
    {
        $stmt = $this->db->prepare(
            'INSERT INTO comm_contacts (account_id, platform, external_id, name, phone) VALUES (?, ?, ?, ?, ?)
             ON CONFLICT (account_id, external_id) DO UPDATE SET
                name = COALESCE(EXCLUDED.name, comm_contacts.name),
                phone = COALESCE(EXCLUDED.phone, comm_contacts.phone)'
        );
        $stmt->execute([$account['id'], $account['platform'], $externalId, $name ?: null, $phone ?: null]);
        $find = $this->db->prepare('SELECT * FROM comm_contacts WHERE account_id = ? AND external_id = ?');
        $find->execute([$account['id'], $externalId]);
        $contact = $find->fetch();

        if ($contact && $contact['customer_id'] === null && $contact['phone']) {
            $this->autoLinkCustomerByPhone($contact);
            $find->execute([$account['id'], $externalId]);
            $contact = $find->fetch();
        }
        return $contact;
    }

    /**
     * Link to an existing customer only when exactly one customer has the same
     * phone digits (last 9 digits compared, so +263 77… matches 077…). Never creates customers.
     */
    public function autoLinkCustomerByPhone(array $contact): void
    {
        $digits = commDigits($contact['phone']);
        if (strlen($digits) < 9) {
            return;
        }
        $tail = substr($digits, -9);
        $stmt = $this->db->prepare(
            "SELECT id FROM customers
             WHERE phone IS NOT NULL AND RIGHT(REGEXP_REPLACE(phone, '[^0-9]', ''), 9) = ? LIMIT 2"
        );
        $stmt->execute([$tail]);
        $matches = $stmt->fetchAll(PDO::FETCH_COLUMN);
        if (count($matches) === 1) {
            $this->db->prepare('UPDATE comm_contacts SET customer_id = ? WHERE id = ? AND customer_id IS NULL')
                ->execute([$matches[0], $contact['id']]);
            commAudit('customer_auto_linked', ['customer_id' => (int)$matches[0], 'match' => 'phone'], null, null, (int)$contact['account_id'], null);
        }
    }

    public function findConversation(int $accountId, string $threadType, string $threadKey): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM comm_conversations WHERE account_id = ? AND thread_type = ? AND thread_key = ?');
        $stmt->execute([$accountId, $threadType, $threadKey]);
        return $stmt->fetch() ?: null;
    }

    public function upsertConversation(array $account, array $contact, string $threadType, string $threadKey, array $extra = []): array
    {
        $existing = $this->findConversation((int)$account['id'], $threadType, $threadKey);
        if ($existing) {
            return $existing;
        }
        $stmt = $this->db->prepare(
            'INSERT IGNORE INTO comm_conversations (account_id, contact_id, platform, thread_type, thread_key, post_id, last_message_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$account['id'], $contact['id'], $account['platform'], $threadType, $threadKey, $extra['post_id'] ?? null, commNow()]);
        return $this->findConversation((int)$account['id'], $threadType, $threadKey);
    }

    public function conversation(int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM comm_conversations WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->fetch() ?: null;
    }

    public function setReferral(int $conversationId, array $referral): void
    {
        $referral['recorded_at'] = date('c');
        $this->db->prepare('UPDATE comm_conversations SET referral = ? WHERE id = ?')
            ->execute([commJson($referral), $conversationId]);
    }

    // ------------------------------------------------------------------ messages

    public function messageByExternal(string $platform, string $externalId): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM comm_messages WHERE platform = ? AND external_message_id = ?');
        $stmt->execute([$platform, $externalId]);
        return $stmt->fetch() ?: null;
    }

    /**
     * Insert a message; returns null when it already exists (duplicate webhook delivery).
     */
    public function insertMessage(array $conversation, array $m): ?int
    {
        $stmt = $this->db->prepare(
            'INSERT IGNORE INTO comm_messages
                (conversation_id, platform, direction, external_message_id, message_type, body, payload,
                 reply_to_external_id, status, error_code, error_message, source, sent_by_user_id, ai_suggestion_id, platform_timestamp)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $conversation['id'],
            $conversation['platform'],
            $m['direction'],
            $m['external_message_id'] ?? null,
            $m['message_type'] ?? 'text',
            $m['body'] ?? null,
            isset($m['payload']) ? commJson($m['payload']) : null,
            $m['reply_to_external_id'] ?? null,
            $m['status'] ?? ($m['direction'] === 'inbound' ? 'received' : 'sent'),
            $m['error_code'] ?? null,
            $m['error_message'] ?? null,
            $m['source'] ?? ($m['direction'] === 'inbound' ? 'customer' : 'pos'),
            $m['sent_by_user_id'] ?? null,
            $m['ai_suggestion_id'] ?? null,
            $m['platform_timestamp'] ?? commNow(),
        ]);
        return $stmt->rowCount() === 1 ? (int)$this->db->lastInsertId() : null;
    }

    /** Update conversation counters after a new inbound message. */
    public function touchInbound(int $conversationId, string $preview, string $at, bool $countUnread = true): void
    {
        $stmt = $this->db->prepare(
            "UPDATE comm_conversations SET
                unread_count = unread_count + ?,
                status = 'pending',
                last_message_at = GREATEST(COALESCE(last_message_at, ?), ?),
                last_message_preview = ?,
                last_inbound_at = GREATEST(COALESCE(last_inbound_at, ?), ?)
             WHERE id = ?"
        );
        $stmt->execute([$countUnread ? 1 : 0, $at, $at, commPreview($preview, 250), $at, $at, $conversationId]);
    }

    public function touchOutbound(int $conversationId, string $preview, string $at): void
    {
        $stmt = $this->db->prepare(
            "UPDATE comm_conversations SET
                status = IF(status = 'closed', 'closed', IF(COALESCE(last_inbound_at, '1970-01-01') > ?, 'pending', 'replied')),
                last_message_at = GREATEST(COALESCE(last_message_at, ?), ?),
                last_message_preview = ?,
                last_outbound_at = GREATEST(COALESCE(last_outbound_at, ?), ?)
             WHERE id = ?"
        );
        $stmt->execute([$at, $at, $at, commPreview('You: ' . $preview, 250), $at, $at, $conversationId]);
    }

    private const STATUS_RANK = ['sending' => 0, 'sent' => 1, 'delivered' => 2, 'read' => 3];

    /** Apply a delivery status without ever downgrading (read > delivered > sent). */
    public function applyStatus(string $platform, string $externalId, string $status, ?string $at, array $details = []): ?array
    {
        $message = $this->messageByExternal($platform, $externalId);
        $this->db->prepare(
            'INSERT INTO comm_message_status_events (message_id, platform, external_message_id, status, details, occurred_at) VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([$message['id'] ?? null, $platform, $externalId, $status, $details ? commJson($details) : null, $at]);

        if (!$message || $message['direction'] !== 'outbound') {
            return $message;
        }
        $current = $message['status'];
        if ($status === 'failed') {
            $error = $details['errors'][0] ?? [];
            $this->db->prepare("UPDATE comm_messages SET status = 'failed', error_code = ?, error_message = ? WHERE id = ?")
                ->execute([
                    isset($error['code']) ? (string)$error['code'] : null,
                    trim(($error['title'] ?? '') . ' ' . ($error['error_data']['details'] ?? $error['message'] ?? '')) ?: 'Delivery failed',
                    $message['id'],
                ]);
            return $message;
        }
        if (!isset(self::STATUS_RANK[$status]) || $current === 'failed' || (self::STATUS_RANK[$current] ?? -1) >= self::STATUS_RANK[$status]) {
            return $message;
        }
        $column = $status === 'read' ? ', read_at = ?, delivered_at = COALESCE(delivered_at, ?)' : ($status === 'delivered' ? ', delivered_at = ?' : '');
        $params = [$status];
        if ($status === 'read') {
            $params[] = $at;
            $params[] = $at;
        } elseif ($status === 'delivered') {
            $params[] = $at;
        }
        $params[] = $message['id'];
        $this->db->prepare("UPDATE comm_messages SET status = ? $column WHERE id = ?")->execute($params);
        return $message;
    }

    /** Messenger delivery/read "watermarks": everything sent up to that time. */
    public function applyWatermark(int $conversationId, string $status, string $watermarkAt): void
    {
        $allowed = $status === 'read' ? "('sent','delivered')" : "('sent')";
        $extra = $status === 'read' ? ', read_at = ?, delivered_at = COALESCE(delivered_at, ?)' : ', delivered_at = ?';
        $params = $status === 'read' ? [$status, $watermarkAt, $watermarkAt] : [$status, $watermarkAt];
        $params[] = $conversationId;
        $params[] = $watermarkAt;
        $this->db->prepare(
            "UPDATE comm_messages SET status = ? $extra
             WHERE conversation_id = ? AND direction = 'outbound' AND status IN $allowed AND platform_timestamp <= ?"
        )->execute($params);
    }

    // ------------------------------------------------------------------ attachments

    public function addAttachment(int $messageId, array $a): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO comm_attachments (message_id, attachment_type, mime_type, file_name, storage_path, remote_url, external_media_id, size_bytes, sha256, download_status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $messageId,
            $a['type'],
            $a['mime_type'] ?? null,
            $a['file_name'] ?? null,
            $a['storage_path'] ?? null,
            $a['remote_url'] ?? null,
            $a['external_media_id'] ?? null,
            $a['size_bytes'] ?? null,
            $a['sha256'] ?? null,
            $a['download_status'] ?? 'pending',
        ]);
        return (int)$this->db->lastInsertId();
    }

    public function updateAttachment(int $id, array $fields): void
    {
        $sets = implode(', ', array_map(static fn($k) => "$k = ?", array_keys($fields)));
        $this->db->prepare("UPDATE comm_attachments SET $sets WHERE id = ?")->execute([...array_values($fields), $id]);
    }
}

// ---------------------------------------------------------------------- media storage

const COMM_MEDIA_EXTENSIONS = [
    'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif',
    'video/mp4' => 'mp4', 'video/3gpp' => '3gp', 'video/quicktime' => 'mov',
    'audio/aac' => 'aac', 'audio/mp4' => 'm4a', 'audio/mpeg' => 'mp3', 'audio/amr' => 'amr', 'audio/ogg' => 'ogg', 'audio/opus' => 'opus',
    'application/pdf' => 'pdf', 'text/plain' => 'txt',
    'application/msword' => 'doc', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
    'application/vnd.ms-excel' => 'xls', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
    'application/vnd.ms-powerpoint' => 'ppt', 'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
];

/** Store bytes under storage/communication/YYYY/MM with a random name. Returns relative path or null. */
function commStoreMedia(string $bytes, ?string $mime): ?array
{
    if (!commEnsureStorage()) {
        error_log('Communication media storage is not writable: ' . COMM_STORAGE_DIR);
        return null;
    }
    $mime = strtolower(trim(explode(';', (string)$mime)[0]));
    if (class_exists('finfo')) {
        $detected = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if (is_string($detected) && $detected !== 'application/octet-stream') {
            $mime = $detected;
        }
    }
    $ext = COMM_MEDIA_EXTENSIONS[$mime] ?? 'bin';
    $relativeDir = date('Y') . '/' . date('m');
    $dir = COMM_STORAGE_DIR . '/' . $relativeDir;
    if (!is_dir($dir) && !@mkdir($dir, 0750, true)) {
        return null;
    }
    $name = bin2hex(random_bytes(16)) . '.' . $ext;
    if (file_put_contents($dir . '/' . $name, $bytes, LOCK_EX) === false) {
        return null;
    }
    return [
        'storage_path' => $relativeDir . '/' . $name,
        'mime_type' => $mime ?: 'application/octet-stream',
        'size_bytes' => strlen($bytes),
        'sha256' => hash('sha256', $bytes),
    ];
}

function commMediaAbsolutePath(string $relative): ?string
{
    if (!preg_match('#^\d{4}/\d{2}/[a-f0-9]{32}\.[a-z0-9]{2,5}$#', $relative)) {
        return null;
    }
    $path = COMM_STORAGE_DIR . '/' . $relative;
    return is_file($path) ? $path : null;
}
