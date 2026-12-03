<?php
/**
 * Outgoing messages: policy checks (messaging windows), delivery through the
 * official APIs, persistence and audit. Every send is initiated by a signed-in
 * user clicking Send — nothing here is triggered automatically.
 */

require_once __DIR__ . '/repository.php';

class CommSendException extends RuntimeException
{
    public string $kind;

    public function __construct(string $message, string $kind = 'other')
    {
        parent::__construct($message);
        $this->kind = $kind;
    }
}

/**
 * Which replies are allowed right now for a conversation.
 * @return array{mode:string, can_free_text:bool, requires_template:bool, tag:?string, expires_at:?string, explanation:string, private_reply_available?:bool}
 */
function commMessagingWindow(array $conversation, ?array $account = null, ?int $now = null): array
{
    $now = $now ?? time();
    $lastIn = $conversation['last_inbound_at'] ? strtotime($conversation['last_inbound_at']) : null;
    $age = $lastIn ? $now - $lastIn : PHP_INT_MAX;

    if ($conversation['thread_type'] === 'comment') {
        return [
            'mode' => 'comment',
            'can_free_text' => true,
            'requires_template' => false,
            'tag' => null,
            'expires_at' => null,
            'private_reply_available' => $lastIn !== null && $age < 7 * 86400,
            'explanation' => 'Replies are posted publicly under the customer\'s comment. A one-time private Messenger reply is available within 7 days of the comment.',
        ];
    }

    if ($conversation['platform'] === 'whatsapp') {
        $open = $age < 86400;
        return [
            'mode' => $open ? 'open' : 'template_only',
            'can_free_text' => $open,
            'requires_template' => !$open,
            'tag' => null,
            'expires_at' => $lastIn ? date('c', $lastIn + 86400) : null,
            'explanation' => $open
                ? 'Customer service window open: free-form replies are allowed until it closes 24 hours after the customer\'s last message.'
                : 'The 24-hour customer service window is closed. WhatsApp only allows an approved message template until the customer writes again.',
        ];
    }

    // Facebook Messenger
    if ($age < 86400) {
        return [
            'mode' => 'open', 'can_free_text' => true, 'requires_template' => false, 'tag' => null,
            'expires_at' => date('c', $lastIn + 86400),
            'explanation' => 'Standard messaging window open (24 hours after the customer\'s last message).',
        ];
    }
    $settings = $account ? (json_decode((string)($account['settings'] ?? ''), true) ?: []) : [];
    $humanAgent = !empty($settings['human_agent_enabled']);
    if ($humanAgent && $age < 7 * 86400) {
        return [
            'mode' => 'human_agent', 'can_free_text' => true, 'requires_template' => false, 'tag' => 'HUMAN_AGENT',
            'expires_at' => date('c', $lastIn + 7 * 86400),
            'explanation' => 'Outside the 24-hour window. A staff reply is sent with Meta\'s HUMAN_AGENT tag (allowed for 7 days; requires Meta\'s Human Agent permission approval).',
        ];
    }
    return [
        'mode' => 'closed', 'can_free_text' => false, 'requires_template' => false, 'tag' => null,
        'expires_at' => null,
        'explanation' => $humanAgent
            ? 'More than 7 days since the customer\'s last message. Messenger does not allow a reply until the customer writes again.'
            : 'More than 24 hours since the customer\'s last message. Messenger does not allow a standard reply. (An administrator can enable the Human Agent tag after Meta approves it, which allows replies for 7 days.)',
    ];
}

class CommSender
{
    private CommRepository $repo;
    private MetaGraphClient $graph;

    public function __construct(?CommRepository $repo = null, ?MetaGraphClient $graph = null)
    {
        $this->repo = $repo ?? new CommRepository();
        $this->graph = $graph ?? new MetaGraphClient();
    }

    /**
     * Send a free-text reply (optionally with one attachment).
     * @param array $opts ai_suggestion_id, ai_approved(bool), attachment(array{path,mime,name}), private_reply(bool),
     *                    auto(bool) — sent automatically by the AI customer assistant (no staff user)
     */
    public function sendText(int $conversationId, string $text, ?int $userId, array $opts = []): array
    {
        [$conversation, $account, $token] = $this->load($conversationId);
        $text = trim(str_replace("\r\n", "\n", $text));
        $attachment = $opts['attachment'] ?? null;
        if ($text === '' && !$attachment) {
            throw new CommSendException('Type a message or attach a file before sending.', 'validation');
        }
        $limit = $conversation['platform'] === 'whatsapp' ? 4096 : 2000;
        if (mb_strlen($text) > $limit) {
            throw new CommSendException("The message is too long ($limit characters maximum for this platform).", 'validation');
        }

        $window = commMessagingWindow($conversation, $account);
        $privateReply = !empty($opts['private_reply']);
        if ($conversation['thread_type'] === 'comment') {
            if ($attachment) {
                throw new CommSendException('Attachments cannot be sent as comment replies from the POS.', 'validation');
            }
            if ($privateReply && empty($window['private_reply_available'])) {
                throw new CommSendException('Private replies are only allowed within 7 days of the customer\'s comment.', 'window');
            }
        } elseif (!$window['can_free_text']) {
            throw new CommSendException($window['explanation'], 'window');
        }

        $aiId = isset($opts['ai_suggestion_id']) ? (int)$opts['ai_suggestion_id'] : null;
        if ($aiId) {
            $check = $this->repo->db()->prepare("SELECT id FROM comm_ai_suggestions WHERE id = ? AND conversation_id = ? AND status = 'generated'");
            $check->execute([$aiId, $conversationId]);
            if (!$check->fetchColumn()) {
                $aiId = null;
            } elseif (empty($opts['ai_approved']) && empty($opts['auto'])) {
                throw new CommSendException('Confirm that you reviewed and approve the AI-drafted reply before sending.', 'validation');
            }
        }

        $type = $conversation['thread_type'] === 'comment' ? ($privateReply ? 'private_reply' : 'comment') : ($attachment ? $this->attachmentKind($attachment['mime']) : 'text');
        $auto = !empty($opts['auto']) && $aiId;
        $messageId = $this->createPending($conversation, $type, $text, $userId, $aiId, null, $auto ? 'ai_auto' : null);
        if ($attachment) {
            $stored = commStoreMedia((string)file_get_contents($attachment['path']), $attachment['mime']);
            if ($stored) {
                $this->repo->addAttachment($messageId, $stored + ['type' => $this->attachmentKind($attachment['mime']), 'file_name' => $attachment['name'], 'download_status' => 'stored']);
            }
        }

        if ($conversation['platform'] === 'whatsapp') {
            $response = $this->sendWhatsApp($account, $token, $conversation['thread_key'], $text, $attachment, $opts['reply_to'] ?? null);
        } elseif ($conversation['thread_type'] === 'comment') {
            $response = $this->sendComment($account, $token, $conversation, $text, $privateReply);
        } else {
            $response = $this->sendMessenger($account, $token, $conversation['thread_key'], $text, $attachment, $window['tag']);
        }

        return $this->finish($conversation, $account, $messageId, $response, $text ?: 'Attachment', $userId, $aiId, [
            'type' => $type, 'window_mode' => $window['mode'], 'tag' => $window['tag'],
        ], $auto);
    }

    /** Send an approved WhatsApp template (required outside the 24-hour window). */
    public function sendTemplate(int $conversationId, int $templateRowId, array $bodyParams, int $userId): array
    {
        [$conversation, $account, $token] = $this->load($conversationId);
        if ($conversation['platform'] !== 'whatsapp') {
            throw new CommSendException('Templates are only used for WhatsApp.', 'validation');
        }
        $stmt = $this->repo->db()->prepare("SELECT * FROM comm_wa_templates WHERE id = ? AND account_id = ? AND status = 'APPROVED'");
        $stmt->execute([$templateRowId, $account['id']]);
        $template = $stmt->fetch();
        if (!$template) {
            throw new CommSendException('Choose an approved template. Use "Sync templates" in Communication Settings if the list is out of date.', 'validation');
        }
        $components = json_decode((string)$template['components'], true) ?: [];
        $bodyText = '';
        $needed = 0;
        foreach ($components as $component) {
            if (strtoupper($component['type'] ?? '') === 'BODY') {
                $bodyText = (string)($component['text'] ?? '');
                preg_match_all('/\{\{\s*(\d+)\s*\}\}/', $bodyText, $mm);
                $needed = $mm[1] ? max(array_map('intval', $mm[1])) : 0;
            }
            if (strtoupper($component['type'] ?? '') === 'HEADER' && in_array(strtoupper($component['format'] ?? 'TEXT'), ['IMAGE', 'VIDEO', 'DOCUMENT'], true)) {
                throw new CommSendException('Templates with media headers are not supported from the POS yet. Choose a text template.', 'validation');
            }
        }
        $bodyParams = array_values(array_map(static fn($p) => trim((string)$p), $bodyParams));
        if (count($bodyParams) < $needed || in_array('', array_slice($bodyParams, 0, $needed), true)) {
            throw new CommSendException("This template needs $needed value(s). Fill in every placeholder.", 'validation');
        }
        $bodyParams = array_slice($bodyParams, 0, $needed);
        $rendered = preg_replace_callback('/\{\{\s*(\d+)\s*\}\}/', static fn($m) => $bodyParams[(int)$m[1] - 1] ?? $m[0], $bodyText);

        $messageId = $this->createPending($conversation, 'template', $rendered, $userId, null, ['template' => $template['name'], 'language' => $template['language']]);
        $payload = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $conversation['thread_key'],
            'type' => 'template',
            'template' => ['name' => $template['name'], 'language' => ['code' => $template['language']]],
        ];
        if ($needed > 0) {
            $payload['template']['components'] = [[
                'type' => 'body',
                'parameters' => array_map(static fn($p) => ['type' => 'text', 'text' => $p], $bodyParams),
            ]];
        }
        $response = $this->graph->request('POST', $account['external_id'] . '/messages', $payload, $token);
        if ($response['ok']) {
            $response['external_id'] = $response['data']['messages'][0]['id'] ?? null;
        }
        return $this->finish($conversation, $account, $messageId, $response, $rendered, $userId, null, ['type' => 'template', 'template' => $template['name']]);
    }

    // ------------------------------------------------------------------ platform calls

    private function sendMessenger(array $account, string $token, string $psid, string $text, ?array $attachment, ?string $tag): array
    {
        $base = ['recipient' => ['id' => $psid]];
        if ($tag) {
            $base['messaging_type'] = 'MESSAGE_TAG';
            $base['tag'] = $tag;
        } else {
            $base['messaging_type'] = 'RESPONSE';
        }
        $ids = [];
        if ($attachment) {
            $fields = [
                'recipient' => json_encode($base['recipient']),
                'messaging_type' => $base['messaging_type'],
                'message' => json_encode(['attachment' => ['type' => $this->attachmentKind($attachment['mime'], true), 'payload' => ['is_reusable' => false]]]),
                'filedata' => new CURLFile($attachment['path'], $attachment['mime'], $attachment['name']),
            ];
            if ($tag) {
                $fields['tag'] = $tag;
            }
            $r = $this->graph->request('POST', $account['external_id'] . '/messages', [], $token, $fields);
            if (!$r['ok']) {
                return $r;
            }
            $ids[] = $r['data']['message_id'] ?? null;
        }
        if ($text !== '') {
            $r = $this->graph->request('POST', $account['external_id'] . '/messages', $base + ['message' => ['text' => $text]], $token);
            if (!$r['ok']) {
                return $r;
            }
            $ids[] = $r['data']['message_id'] ?? null;
        }
        $r['external_id'] = end($ids) ?: null;
        $r['extra_ids'] = array_values(array_filter(array_slice($ids, 0, -1)));
        return $r;
    }

    private function sendWhatsApp(array $account, string $token, string $waId, string $text, ?array $attachment, ?string $replyTo): array
    {
        $payload = ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => $waId];
        if ($replyTo) {
            $payload['context'] = ['message_id' => $replyTo];
        }
        if ($attachment) {
            $upload = $this->graph->request('POST', $account['external_id'] . '/media', [], $token, [
                'messaging_product' => 'whatsapp',
                'type' => $attachment['mime'],
                'file' => new CURLFile($attachment['path'], $attachment['mime'], $attachment['name']),
            ]);
            if (!$upload['ok']) {
                return $upload;
            }
            $kind = $this->attachmentKind($attachment['mime']) === 'image' ? 'image' : 'document';
            $media = ['id' => $upload['data']['id']];
            if ($text !== '') {
                $media['caption'] = mb_substr($text, 0, 1024);
            }
            if ($kind === 'document') {
                $media['filename'] = $attachment['name'];
            }
            $payload += ['type' => $kind, $kind => $media];
        } else {
            $payload += ['type' => 'text', 'text' => ['body' => $text, 'preview_url' => false]];
        }
        $r = $this->graph->request('POST', $account['external_id'] . '/messages', $payload, $token);
        if ($r['ok']) {
            $r['external_id'] = $r['data']['messages'][0]['id'] ?? null;
        }
        return $r;
    }

    private function sendComment(array $account, string $token, array $conversation, string $text, bool $private): array
    {
        $stmt = $this->repo->db()->prepare(
            "SELECT external_message_id, payload FROM comm_messages WHERE conversation_id = ? AND direction = 'inbound' AND message_type = 'comment' ORDER BY platform_timestamp DESC, id DESC LIMIT 1"
        );
        $stmt->execute([$conversation['id']]);
        $last = $stmt->fetch();
        if (!$last) {
            throw new CommSendException('There is no customer comment to reply to.', 'validation');
        }
        if ($private) {
            $used = $this->repo->db()->prepare("SELECT COUNT(*) FROM comm_messages WHERE conversation_id = ? AND message_type = 'private_reply' AND reply_to_external_id = ? AND status <> 'failed'");
            $used->execute([$conversation['id'], $last['external_message_id']]);
            if ((int)$used->fetchColumn() > 0) {
                throw new CommSendException('A private reply was already sent for this comment. Meta allows only one per comment.', 'window');
            }
            $r = $this->graph->request('POST', $account['external_id'] . '/messages', [
                'recipient' => ['comment_id' => $last['external_message_id']],
                'message' => ['text' => $text],
            ], $token);
            if ($r['ok']) {
                $r['external_id'] = $r['data']['message_id'] ?? null;
            }
        } else {
            // Reply in the comment thread (top-level comment if the customer replied inside a thread).
            $payload = json_decode((string)$last['payload'], true) ?: [];
            $target = (!empty($payload['parent_id']) && $payload['parent_id'] !== $conversation['post_id']) ? $payload['parent_id'] : $last['external_message_id'];
            $r = $this->graph->request('POST', $target . '/comments', ['message' => $text], $token);
            if ($r['ok']) {
                $r['external_id'] = $r['data']['id'] ?? null;
            }
        }
        $r['reply_to'] = $last['external_message_id'];
        return $r;
    }

    // ------------------------------------------------------------------ helpers

    private function load(int $conversationId): array
    {
        $conversation = $this->repo->conversation($conversationId);
        if (!$conversation) {
            throw new CommSendException('Conversation not found.', 'validation');
        }
        $account = $this->repo->account((int)$conversation['account_id']);
        if (!$account || $account['status'] === 'disconnected') {
            throw new CommSendException('This ' . ($conversation['platform'] === 'whatsapp' ? 'WhatsApp number' : 'Facebook Page') . ' is disconnected. An administrator must reconnect it before replies can be sent.', 'disconnected');
        }
        if ($account['status'] === 'token_expired') {
            throw new CommSendException(commExplainError(['kind' => 'token_expired'], $account['platform']), 'token_expired');
        }
        $token = $this->repo->token($account);
        if (!$token) {
            throw new CommSendException('The stored access token cannot be read (check COMM_ENCRYPTION_KEY). An administrator must reconnect the account.', 'token_expired');
        }
        return [$conversation, $account, $token];
    }

    private function createPending(array $conversation, string $type, string $text, ?int $userId, ?int $aiId, ?array $payload = null, ?string $source = null): int
    {
        $stmt = $this->repo->db()->prepare(
            "INSERT INTO comm_messages (conversation_id, platform, direction, message_type, body, payload, status, source, sent_by_user_id, ai_suggestion_id, platform_timestamp)
             VALUES (?, ?, 'outbound', ?, ?, ?, 'sending', ?, ?, ?, ?)"
        );
        $stmt->execute([$conversation['id'], $conversation['platform'], $type, $text, $payload ? commJson($payload) : null, $source ?? ($aiId ? 'pos_ai_approved' : 'pos'), $userId, $aiId, commNow()]);
        return (int)$this->repo->db()->lastInsertId();
    }


    private function finish(array $conversation, array $account, int $messageId, array $response, string $preview, ?int $userId, ?int $aiId, array $auditDetails, bool $auto = false): array
    {
        $db = $this->repo->db();
        if (!$response['ok']) {
            $error = $response['error'];
            $explanation = commExplainError($error, $account['platform']);
            $db->prepare("UPDATE comm_messages SET status = 'failed', error_code = ?, error_message = ? WHERE id = ?")
                ->execute([$error['code'] !== null ? (string)$error['code'] : $error['kind'], $explanation, $messageId]);
            $this->repo->noteApiFailure($account, $error);
            commAudit('message_send_failed', $auditDetails + ['error' => $error], (int)$conversation['id'], $messageId, (int)$account['id'], $userId);
            return ['ok' => false, 'message_id' => $messageId, 'error' => $explanation, 'kind' => $error['kind']];
        }

        $externalId = $response['external_id'] ?? null;
        try {
            $db->prepare("UPDATE comm_messages SET status = 'sent', external_message_id = ?, reply_to_external_id = COALESCE(?, reply_to_external_id) WHERE id = ?")
                ->execute([$externalId, $response['reply_to'] ?? null, $messageId]);
        } catch (PDOException $e) {
            // An echo webhook already stored this id; keep this row (it has the sender) and drop the echo copy.
            if (($e->errorInfo[1] ?? 0) === 1062 && $externalId) {
                $db->prepare("DELETE FROM comm_messages WHERE platform = ? AND external_message_id = ? AND id <> ? AND source = 'pos' AND sent_by_user_id IS NULL")
                    ->execute([$conversation['platform'], $externalId, $messageId]);
                $db->prepare("UPDATE comm_messages SET status = 'sent', external_message_id = ? WHERE id = ?")->execute([$externalId, $messageId]);
            } else {
                throw $e;
            }
        }
        if ($account['status'] !== 'connected') {
            $this->repo->updateAccountStatus((int)$account['id'], 'connected', null);
        }
        $this->repo->touchOutbound((int)$conversation['id'], $preview, commNow());
        if (!$auto) {
            // A staff reply means the conversation has been read; automatic AI replies leave it unread for staff review.
            $db->prepare('UPDATE comm_conversations SET unread_count = 0 WHERE id = ?')->execute([$conversation['id']]);
        }
        if ($aiId) {
            $db->prepare("UPDATE comm_ai_suggestions SET status = 'sent', approved_by = ?, final_message_id = ? WHERE id = ?")
                ->execute([$userId, $messageId, $aiId]);
        }
        commAudit($auto ? 'message_sent_ai_auto' : ($aiId ? 'message_sent_ai_approved' : 'message_sent'), $auditDetails + ['external_id' => $externalId], (int)$conversation['id'], $messageId, (int)$account['id'], $userId);
        return ['ok' => true, 'message_id' => $messageId, 'external_id' => $externalId];
    }

    private function attachmentKind(string $mime, bool $messenger = false): string
    {
        if (strpos($mime, 'image/') === 0) {
            return 'image';
        }
        if (strpos($mime, 'video/') === 0) {
            return 'video';
        }
        if (strpos($mime, 'audio/') === 0) {
            return 'audio';
        }
        return $messenger ? 'file' : 'document';
    }
}
