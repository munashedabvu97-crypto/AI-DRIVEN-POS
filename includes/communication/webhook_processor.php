<?php
/**
 * Processes verified Meta webhook payloads:
 *   object=page                       → Messenger messages, echoes, deliveries, reads, postbacks,
 *                                        referrals (ads / links), reactions, Page feed comments
 *   object=whatsapp_business_account  → WhatsApp messages, statuses, template status updates
 *
 * Duplicate deliveries are harmless: the raw body is de-duplicated by hash in the
 * endpoint, and each message is de-duplicated by its Meta message id here.
 */

require_once __DIR__ . '/repository.php';
require_once __DIR__ . '/auto_responder.php';

class CommWebhookProcessor
{
    private CommRepository $repo;
    private MetaGraphClient $graph;
    private bool $fetchRemote;
    /** @var array<int,bool> conversations that received new unread messages in this payload */
    private array $notify = [];
    /** @var array<int,bool> conversations with new customer messages the AI assistant may answer */
    private array $autoQueue = [];
    private ?CommAutoResponder $responder;
    private bool $autoEnabled;

    public function __construct(?CommRepository $repo = null, ?MetaGraphClient $graph = null, bool $fetchRemote = true, ?CommAutoResponder $responder = null)
    {
        $this->repo = $repo ?? new CommRepository();
        $this->graph = $graph ?? new MetaGraphClient();
        $this->fetchRemote = $fetchRemote;
        // Live webhooks use the real responder; tests can inject one (or none).
        $this->responder = $responder;
        $this->autoEnabled = $responder !== null || $fetchRemote;
    }

    /** @return array{handled:int, ignored:int, notes:string[]} */
    public function process(array $payload): array
    {
        $result = ['handled' => 0, 'ignored' => 0, 'notes' => []];
        $object = $payload['object'] ?? '';
        foreach (($payload['entry'] ?? []) as $entry) {
            if ($object === 'page') {
                $this->processPageEntry($entry, $result);
            } elseif ($object === 'whatsapp_business_account') {
                $this->processWhatsAppEntry($entry, $result);
            } else {
                $result['ignored']++;
                $result['notes'][] = 'Unsupported object: ' . $object;
            }
        }
        $this->sendNotifications();
        $this->runAutoResponder($result);
        return $result;
    }

    // =================================================================== Facebook Page

    private function processPageEntry(array $entry, array &$result): void
    {
        $pageId = (string)($entry['id'] ?? '');
        $account = $this->repo->accountByExternal('facebook', $pageId);
        if (!$account || $account['status'] === 'disconnected') {
            $result['ignored']++;
            $result['notes'][] = "Page $pageId is not connected";
            return;
        }
        foreach (array_merge($entry['messaging'] ?? [], $entry['standby'] ?? []) as $event) {
            $this->processMessagingEvent($account, $event, $result);
        }
        foreach (($entry['changes'] ?? []) as $change) {
            if (($change['field'] ?? '') === 'feed') {
                $this->processFeedChange($account, $change['value'] ?? [], $result);
            } else {
                $result['ignored']++;
            }
        }
    }

    private function processMessagingEvent(array $account, array $event, array &$result): void
    {
        $pageId = $account['external_id'];
        $senderId = (string)($event['sender']['id'] ?? '');
        $recipientId = (string)($event['recipient']['id'] ?? '');
        $at = isset($event['timestamp']) ? date('Y-m-d H:i:s', (int)floor($event['timestamp'] / 1000)) : commNow();

        // Echo of a message the Page sent (from this POS or from Meta Business Suite / Page inbox).
        if (isset($event['message']) && !empty($event['message']['is_echo'])) {
            $this->processEcho($account, $recipientId, $event['message'], $at, $result);
            return;
        }
        $customerId = $senderId === $pageId ? $recipientId : $senderId;
        if ($customerId === '' || $customerId === $pageId) {
            $result['ignored']++;
            return;
        }

        if (isset($event['delivery']) || isset($event['read'])) {
            $conversation = $this->repo->findConversation((int)$account['id'], 'message', $customerId);
            if (!$conversation) {
                $result['ignored']++;
                return;
            }
            if (isset($event['delivery'])) {
                foreach (($event['delivery']['mids'] ?? []) as $mid) {
                    $this->repo->applyStatus('facebook', (string)$mid, 'delivered', $at);
                }
                if (!empty($event['delivery']['watermark'])) {
                    $this->repo->applyWatermark((int)$conversation['id'], 'delivered', date('Y-m-d H:i:s', (int)floor($event['delivery']['watermark'] / 1000)));
                }
            } else {
                $this->repo->applyWatermark((int)$conversation['id'], 'read', date('Y-m-d H:i:s', (int)floor(($event['read']['watermark'] ?? $event['timestamp']) / 1000)));
            }
            $result['handled']++;
            return;
        }

        $contact = $this->ensureMessengerContact($account, $customerId);
        $conversation = $this->repo->upsertConversation($account, $contact, 'message', $customerId);

        // Ad / link referral (standalone event, or attached to a message or postback).
        $referral = $event['referral'] ?? $event['message']['referral'] ?? $event['postback']['referral'] ?? null;
        if (is_array($referral)) {
            $this->repo->setReferral((int)$conversation['id'], $this->normaliseMessengerReferral($referral));
        }

        if (isset($event['message'])) {
            $this->storeMessengerMessage($conversation, $event['message'], $at, $result);
        } elseif (isset($event['postback'])) {
            $pb = $event['postback'];
            $mid = $pb['mid'] ?? ('postback:' . $customerId . ':' . ($event['timestamp'] ?? microtime(true)));
            $body = trim((string)($pb['title'] ?? '')) ?: (string)($pb['payload'] ?? 'Button pressed');
            $this->storeInbound($conversation, [
                'external_message_id' => $mid,
                'message_type' => 'postback',
                'body' => $body,
                'payload' => ['postback' => $pb],
            ], $at, $result);
        } elseif (isset($event['reaction'])) {
            $r = $event['reaction'];
            $this->storeInbound($conversation, [
                'external_message_id' => 'reaction:' . ($r['mid'] ?? '') . ':' . ($event['timestamp'] ?? ''),
                'message_type' => 'reaction',
                'body' => ($r['action'] ?? 'react') === 'unreact' ? 'Removed a reaction' : ('Reacted ' . ($r['emoji'] ?? '') . ' to a message'),
                'reply_to_external_id' => $r['mid'] ?? null,
                'payload' => ['reaction' => $r],
            ], $at, $result, false);
        } elseif (is_array($referral)) {
            $result['handled']++;
        } else {
            $result['ignored']++;
        }
    }

    private function storeMessengerMessage(array $conversation, array $message, string $at, array &$result): void
    {
        $attachments = [];
        $type = 'text';
        foreach (($message['attachments'] ?? []) as $att) {
            $attType = (string)($att['type'] ?? 'file');
            $payload = $att['payload'] ?? [];
            if ($attType === 'location' || isset($payload['coordinates'])) {
                $type = 'location';
            } elseif ($attType === 'fallback' || $attType === 'template') {
                $type = $attType === 'template' ? 'template' : 'link';
            } else {
                $type = isset($payload['sticker_id']) ? 'sticker' : $attType;
                if (!empty($payload['url'])) {
                    $attachments[] = ['type' => $type, 'remote_url' => $payload['url']];
                }
            }
        }
        $body = $message['text'] ?? null;
        if ($body === null && $type === 'location') {
            $coords = $message['attachments'][0]['payload']['coordinates'] ?? null;
            $body = $coords ? sprintf('Shared a location (%s, %s)', $coords['lat'] ?? '?', $coords['long'] ?? '?') : 'Shared a location';
        } elseif ($body === null && $type === 'link') {
            $body = trim(($message['attachments'][0]['title'] ?? '') . ' ' . ($message['attachments'][0]['url'] ?? '')) ?: 'Shared a link';
        }
        $payload = array_filter([
            'quick_reply' => $message['quick_reply'] ?? null,
            'referral' => $message['referral'] ?? null,
            'attachments' => $message['attachments'] ?? null,
            'reply_to' => $message['reply_to'] ?? null,
        ]);
        $messageId = $this->storeInbound($conversation, [
            'external_message_id' => (string)($message['mid'] ?? ''),
            'message_type' => $type,
            'body' => $body,
            'reply_to_external_id' => $message['reply_to']['mid'] ?? null,
            'payload' => $payload ?: null,
        ], $at, $result);

        if ($messageId) {
            foreach ($attachments as $a) {
                $this->storeRemoteAttachment($messageId, $a['type'], $a['remote_url']);
            }
        }
    }

    private function processEcho(array $account, string $customerId, array $message, string $at, array &$result): void
    {
        $mid = (string)($message['mid'] ?? '');
        if ($mid === '' || $customerId === '' || $this->repo->messageByExternal('facebook', $mid)) {
            $result['ignored']++; // Already recorded (normally because this POS sent it).
            return;
        }
        $fromThisApp = isset($message['app_id']) && (string)$message['app_id'] === (string)commConfig('META_APP_ID');
        $contact = $this->ensureMessengerContact($account, $customerId);
        $conversation = $this->repo->upsertConversation($account, $contact, 'message', $customerId);
        $body = $message['text'] ?? (isset($message['attachments']) ? 'Sent an attachment' : '');

        if ($fromThisApp) {
            // The POS send may still be finishing; attach the id to the matching pending row instead of duplicating.
            $stmt = $this->repo->db()->prepare(
                "SELECT id FROM comm_messages WHERE conversation_id = ? AND direction = 'outbound'
                 AND external_message_id IS NULL AND status IN ('sending','failed') AND body <=> ? AND created_at >= ? ORDER BY id DESC LIMIT 1"
            );
            $stmt->execute([$conversation['id'], $message['text'] ?? null, date('Y-m-d H:i:s', time() - 600)]);
            if ($pendingId = $stmt->fetchColumn()) {
                $this->repo->db()->prepare("UPDATE comm_messages SET external_message_id = ?, status = 'sent' WHERE id = ? AND external_message_id IS NULL")
                    ->execute([$mid, $pendingId]);
                $result['handled']++;
                return;
            }
        }
        $id = $this->repo->insertMessage($conversation, [
            'direction' => 'outbound',
            'external_message_id' => $mid,
            'message_type' => isset($message['attachments']) ? ($message['attachments'][0]['type'] ?? 'file') : 'text',
            'body' => $body,
            'status' => 'sent',
            'source' => $fromThisApp ? 'pos' : 'external',
            'platform_timestamp' => $at,
            'payload' => ['app_id' => $message['app_id'] ?? null],
        ]);
        if ($id) {
            foreach (($message['attachments'] ?? []) as $att) {
                if (!empty($att['payload']['url'])) {
                    $this->storeRemoteAttachment($id, (string)($att['type'] ?? 'file'), $att['payload']['url']);
                }
            }
            $this->repo->touchOutbound((int)$conversation['id'], $body ?: 'Attachment', $at);
            $result['handled']++;
        } else {
            $result['ignored']++;
        }
    }

    private function ensureMessengerContact(array $account, string $psid): array
    {
        $contact = $this->repo->upsertContact($account, $psid);
        $stale = $contact['profile_fetched_at'] === null || strtotime($contact['profile_fetched_at']) < time() - 7 * 86400;
        if ($this->fetchRemote && $stale && ($token = $this->repo->token($account))) {
            // User Profile API — name & picture are only returned when Meta permits it.
            $response = $this->graph->request('GET', $psid, ['fields' => 'first_name,last_name,name,profile_pic'], $token);
            $name = null;
            $pic = null;
            if ($response['ok']) {
                $d = $response['data'];
                $name = trim((string)($d['name'] ?? trim(($d['first_name'] ?? '') . ' ' . ($d['last_name'] ?? '')))) ?: null;
                $pic = $d['profile_pic'] ?? null;
            } else {
                $this->repo->noteApiFailure($account, $response['error']);
            }
            $this->repo->db()->prepare('UPDATE comm_contacts SET name = COALESCE(?, name), profile_pic_url = COALESCE(?, profile_pic_url), profile_fetched_at = ? WHERE id = ?')
                ->execute([$name, $pic, commNow(), $contact['id']]);
            $contact = $this->repo->upsertContact($account, $psid);
        }
        return $contact;
    }

    private function normaliseMessengerReferral(array $r): array
    {
        $ads = $r['ads_context_data'] ?? [];
        return array_filter([
            'platform' => 'facebook',
            'source' => $r['source'] ?? null,            // ADS, SHORTLINK, CUSTOMER_CHAT_PLUGIN, ...
            'type' => $r['type'] ?? null,
            'ref' => $r['ref'] ?? null,
            'ad_id' => $r['ad_id'] ?? null,
            'ad_title' => $ads['ad_title'] ?? null,
            'photo_url' => $ads['photo_url'] ?? null,
            'video_url' => $ads['video_url'] ?? null,
            'post_id' => $ads['post_id'] ?? null,
            'product_id' => $ads['product_id'] ?? null,
            'referer_uri' => $r['referer_uri'] ?? null,
        ], static fn($v) => $v !== null && $v !== '');
    }

    /** Page feed webhook: comments on Page posts (requires the feed subscription and approved permissions). */
    private function processFeedChange(array $account, array $v, array &$result): void
    {
        if (($v['item'] ?? '') !== 'comment' || !in_array($v['verb'] ?? '', ['add', 'edited'], true)) {
            $result['ignored']++;
            return;
        }
        $commentId = (string)($v['comment_id'] ?? '');
        $postId = (string)($v['post_id'] ?? '');
        $fromId = (string)($v['from']['id'] ?? '');
        $at = isset($v['created_time']) ? date('Y-m-d H:i:s', is_numeric($v['created_time']) ? (int)$v['created_time'] : (strtotime($v['created_time']) ?: time())) : commNow();
        if ($commentId === '' || $fromId === '') {
            $result['ignored']++;
            return;
        }

        if (($v['verb'] ?? '') === 'edited') {
            $existing = $this->repo->messageByExternal('facebook', $commentId);
            if ($existing) {
                $this->repo->db()->prepare('UPDATE comm_messages SET body = ?, payload = JSON_SET(COALESCE(payload, JSON_OBJECT()), \'$.edited_at\', ?) WHERE id = ?')
                    ->execute([$v['message'] ?? $existing['body'], date('c'), $existing['id']]);
                $result['handled']++;
            } else {
                $result['ignored']++;
            }
            return;
        }

        // The Page's own comment: record only if it replies inside a known thread and was not sent by this POS.
        if ($fromId === $account['external_id']) {
            $parent = !empty($v['parent_id']) ? $this->repo->messageByExternal('facebook', (string)$v['parent_id']) : null;
            if ($parent && !$this->repo->messageByExternal('facebook', $commentId)) {
                $conversation = $this->repo->conversation((int)$parent['conversation_id']);
                $id = $this->repo->insertMessage($conversation, [
                    'direction' => 'outbound', 'external_message_id' => $commentId, 'message_type' => 'comment',
                    'body' => $v['message'] ?? '', 'status' => 'sent', 'source' => 'external', 'platform_timestamp' => $at,
                    'reply_to_external_id' => $v['parent_id'],
                ]);
                if ($id) {
                    $this->repo->touchOutbound((int)$conversation['id'], (string)($v['message'] ?? ''), $at);
                }
                $result['handled']++;
            } else {
                $result['ignored']++;
            }
            return;
        }

        $contact = $this->repo->upsertContact($account, $fromId, $v['from']['name'] ?? null);
        $threadKey = $postId . ':' . $fromId;
        $isNew = !$this->repo->findConversation((int)$account['id'], 'comment', $threadKey);
        $conversation = $this->repo->upsertConversation($account, $contact, 'comment', $threadKey, ['post_id' => $postId]);
        if ($isNew) {
            $this->enrichPost($account, $conversation, $postId, $v);
        }
        $media = [];
        if (!empty($v['photo'])) {
            $media[] = ['type' => 'image', 'remote_url' => $v['photo']];
        }
        if (!empty($v['video'])) {
            $media[] = ['type' => 'video', 'remote_url' => $v['video']];
        }
        $messageId = $this->storeInbound($conversation, [
            'external_message_id' => $commentId,
            'message_type' => 'comment',
            'body' => $v['message'] ?? ($media ? 'Commented with media' : ''),
            'reply_to_external_id' => (!empty($v['parent_id']) && $v['parent_id'] !== $postId) ? $v['parent_id'] : null,
            'payload' => ['post_id' => $postId, 'parent_id' => $v['parent_id'] ?? null, 'permalink_url' => $v['post']['permalink_url'] ?? null],
        ], $at, $result);
        if ($messageId) {
            foreach ($media as $m) {
                $this->storeRemoteAttachment($messageId, $m['type'], $m['remote_url']);
            }
        }
    }

    private function enrichPost(array $account, array $conversation, string $postId, array $v): void
    {
        $permalink = $v['post']['permalink_url'] ?? null;
        $excerpt = null;
        if ($this->fetchRemote && ($token = $this->repo->token($account))) {
            $r = $this->graph->request('GET', $postId, ['fields' => 'message,permalink_url,created_time'], $token);
            if ($r['ok']) {
                $permalink = $r['data']['permalink_url'] ?? $permalink;
                $excerpt = isset($r['data']['message']) ? commPreview($r['data']['message'], 500) : null;
            }
        }
        $this->repo->db()->prepare('UPDATE comm_conversations SET post_permalink = ?, post_excerpt = ? WHERE id = ?')
            ->execute([$permalink, $excerpt, $conversation['id']]);
        $this->repo->setReferral((int)$conversation['id'], array_filter([
            'platform' => 'facebook', 'source' => 'PAGE_POST_COMMENT', 'post_id' => $postId, 'permalink_url' => $permalink, 'post_excerpt' => $excerpt,
        ]));
    }

    // =================================================================== WhatsApp

    private function processWhatsAppEntry(array $entry, array &$result): void
    {
        foreach (($entry['changes'] ?? []) as $change) {
            $field = $change['field'] ?? '';
            $v = $change['value'] ?? [];
            if ($field === 'message_template_status_update') {
                $this->repo->db()->prepare('UPDATE comm_wa_templates SET status = ? WHERE template_id = ? OR (name = ? AND language = ?)')
                    ->execute([$v['event'] ?? 'UNKNOWN', (string)($v['message_template_id'] ?? ''), $v['message_template_name'] ?? '', $v['message_template_language'] ?? '']);
                $result['handled']++;
                continue;
            }
            if ($field !== 'messages') {
                $result['ignored']++;
                continue;
            }
            $phoneNumberId = (string)($v['metadata']['phone_number_id'] ?? '');
            $account = $this->repo->accountByExternal('whatsapp', $phoneNumberId);
            if (!$account || $account['status'] === 'disconnected') {
                $result['ignored']++;
                $result['notes'][] = "WhatsApp number $phoneNumberId is not connected";
                continue;
            }
            $names = [];
            foreach (($v['contacts'] ?? []) as $c) {
                $names[(string)($c['wa_id'] ?? '')] = $c['profile']['name'] ?? null;
            }
            foreach (($v['messages'] ?? []) as $message) {
                $this->storeWhatsAppMessage($account, $message, $names, $result);
            }
            foreach (($v['statuses'] ?? []) as $status) {
                $at = isset($status['timestamp']) ? date('Y-m-d H:i:s', (int)$status['timestamp']) : commNow();
                $state = (string)($status['status'] ?? '');
                if (in_array($state, ['sent', 'delivered', 'read', 'failed'], true)) {
                    $this->repo->applyStatus('whatsapp', (string)$status['id'], $state, $at, array_filter([
                        'errors' => $status['errors'] ?? null,
                        'conversation' => $status['conversation'] ?? null,
                        'pricing' => $status['pricing'] ?? null,
                    ]));
                    $result['handled']++;
                } else {
                    $result['ignored']++;
                }
            }
        }
    }

    private function storeWhatsAppMessage(array $account, array $m, array $names, array &$result): void
    {
        $waId = (string)($m['from'] ?? '');
        if ($waId === '') {
            $result['ignored']++;
            return;
        }
        $at = isset($m['timestamp']) ? date('Y-m-d H:i:s', (int)$m['timestamp']) : commNow();
        $contact = $this->repo->upsertContact($account, $waId, $names[$waId] ?? null, '+' . ltrim($waId, '+'));
        $conversation = $this->repo->upsertConversation($account, $contact, 'message', $waId);

        if (!empty($m['referral'])) {
            $r = $m['referral'];
            $this->repo->setReferral((int)$conversation['id'], array_filter([
                'platform' => 'whatsapp',
                'source' => 'CLICK_TO_WHATSAPP_' . strtoupper((string)($r['source_type'] ?? 'AD')),
                'source_id' => $r['source_id'] ?? null,
                'source_url' => $r['source_url'] ?? null,
                'ad_title' => $r['headline'] ?? null,
                'ad_body' => $r['body'] ?? null,
                'photo_url' => $r['image_url'] ?? ($r['thumbnail_url'] ?? null),
                'video_url' => $r['video_url'] ?? null,
                'ctwa_clid' => $r['ctwa_clid'] ?? null,
            ]));
        }

        $type = (string)($m['type'] ?? 'unsupported');
        $body = null;
        $media = null;
        $countUnread = true;
        switch ($type) {
            case 'text':
                $body = $m['text']['body'] ?? '';
                break;
            case 'image': case 'video': case 'audio': case 'document': case 'sticker':
                $media = $m[$type] ?? [];
                $body = $media['caption'] ?? ($type === 'document' ? ($media['filename'] ?? 'Document') : null);
                break;
            case 'location':
                $l = $m['location'] ?? [];
                $body = trim('Shared a location: ' . ($l['name'] ?? '') . ' ' . ($l['address'] ?? '') . sprintf(' (%s, %s)', $l['latitude'] ?? '?', $l['longitude'] ?? '?'));
                break;
            case 'contacts':
                $body = 'Shared contact: ' . implode(', ', array_map(static fn($c) => ($c['name']['formatted_name'] ?? '') . ' ' . ($c['phones'][0]['phone'] ?? ''), $m['contacts'] ?? []));
                break;
            case 'button':
                $body = $m['button']['text'] ?? ($m['button']['payload'] ?? 'Button pressed');
                break;
            case 'interactive':
                $i = $m['interactive'] ?? [];
                $body = $i['button_reply']['title'] ?? $i['list_reply']['title'] ?? 'Interactive reply';
                break;
            case 'reaction':
                $body = empty($m['reaction']['emoji']) ? 'Removed a reaction' : ('Reacted ' . $m['reaction']['emoji'] . ' to a message');
                $countUnread = false;
                break;
            case 'order':
                $items = $m['order']['product_items'] ?? [];
                $body = 'Sent an order for ' . count($items) . ' catalogue item(s)' . (!empty($m['order']['text']) ? ': ' . $m['order']['text'] : '');
                break;
            case 'system':
                $body = $m['system']['body'] ?? 'System update';
                $countUnread = false;
                break;
            default:
                $err = $m['errors'][0] ?? [];
                $body = 'Unsupported message type' . (!empty($err['title']) ? ' (' . $err['title'] . ')' : '');
        }

        $messageId = $this->storeInbound($conversation, [
            'external_message_id' => (string)($m['id'] ?? ''),
            'message_type' => $type,
            'body' => $body,
            'reply_to_external_id' => $m['context']['id'] ?? ($m['reaction']['message_id'] ?? null),
            'payload' => array_filter([
                'context' => $m['context'] ?? null,
                'referral' => $m['referral'] ?? null,
                'interactive' => $m['interactive'] ?? null,
                'order' => $m['order'] ?? null,
                'errors' => $m['errors'] ?? null,
            ]) ?: null,
        ], $at, $result, $countUnread);

        if ($messageId && $media && !empty($media['id'])) {
            $attachmentId = $this->repo->addAttachment($messageId, [
                'type' => $type,
                'mime_type' => $media['mime_type'] ?? null,
                'file_name' => $media['filename'] ?? null,
                'external_media_id' => (string)$media['id'],
                'sha256' => null,
                'download_status' => 'pending',
            ]);
            $this->downloadWhatsAppMedia($account, $attachmentId, (string)$media['id']);
        }
    }

    /** WhatsApp media URLs require the access token and expire after ~5 minutes, so download immediately. */
    public function downloadWhatsAppMedia(array $account, int $attachmentId, string $mediaId): bool
    {
        if (!$this->fetchRemote || !($token = $this->repo->token($account))) {
            return false;
        }
        $meta = $this->graph->request('GET', $mediaId, [], $token);
        if (!$meta['ok'] || empty($meta['data']['url'])) {
            if (!$meta['ok']) {
                $this->repo->noteApiFailure($account, $meta['error']);
            }
            $this->repo->updateAttachment($attachmentId, ['download_status' => 'failed']);
            return false;
        }
        $file = $this->graph->download($meta['data']['url'], $token);
        $stored = $file['ok'] ? commStoreMedia($file['body'], $meta['data']['mime_type'] ?? $file['content_type']) : null;
        $this->repo->updateAttachment($attachmentId, $stored ? $stored + ['download_status' => 'stored'] : ['download_status' => 'failed']);
        return (bool)$stored;
    }

    // =================================================================== shared

    private function storeInbound(array $conversation, array $m, string $at, array &$result, bool $countUnread = true): ?int
    {
        if (($m['external_message_id'] ?? '') === '') {
            $result['ignored']++;
            return null;
        }
        $id = $this->repo->insertMessage($conversation, $m + ['direction' => 'inbound', 'platform_timestamp' => $at]);
        if ($id === null) {
            $result['ignored']++; // duplicate delivery
            return null;
        }
        $preview = $m['body'] ?? '';
        if ($preview === '' || $preview === null) {
            $preview = ucfirst((string)($m['message_type'] ?? 'message'));
        }
        $this->repo->touchInbound((int)$conversation['id'], $preview, $at, $countUnread);
        if ($countUnread && (int)$conversation['unread_count'] === 0) {
            $this->notify[(int)$conversation['id']] = true;
        }
        if ($countUnread && $conversation['thread_type'] === 'message') {
            $this->autoQueue[(int)$conversation['id']] = true;
        }
        $result['handled']++;
        return $id;
    }

    private function storeRemoteAttachment(int $messageId, string $type, string $url): void
    {
        $attachmentId = $this->repo->addAttachment($messageId, ['type' => $type, 'remote_url' => $url, 'download_status' => 'pending']);
        if (!$this->fetchRemote) {
            $this->repo->updateAttachment($attachmentId, ['download_status' => 'remote_only']);
            return;
        }
        $file = $this->graph->download($url);
        $stored = $file['ok'] ? commStoreMedia($file['body'], $file['content_type'] ?? null) : null;
        $this->repo->updateAttachment($attachmentId, $stored ? $stored + ['download_status' => 'stored'] : ['download_status' => 'remote_only']);
    }

    /** Let the AI assistant answer (once per conversation per webhook delivery). Never breaks message intake. */
    private function runAutoResponder(array &$result): void
    {
        $queue = array_keys($this->autoQueue);
        $this->autoQueue = [];
        if (!$queue || !$this->autoEnabled) {
            return;
        }
        try {
            $responder = $this->responder ?? new CommAutoResponder($this->repo);
            foreach ($queue as $conversationId) {
                try {
                    $outcome = $responder->handle($conversationId);
                    $result['ai'][$conversationId] = $outcome;
                } catch (Throwable $e) {
                    error_log('AI auto-reply failed for conversation ' . $conversationId . ': ' . $e->getMessage());
                    $result['ai'][$conversationId] = ['action' => 'error', 'reason' => $e->getMessage()];
                }
            }
        } catch (Throwable $e) {
            error_log('AI auto-responder unavailable: ' . $e->getMessage());
        }
    }

    private function sendNotifications(): void
    {
        foreach (array_keys($this->notify) as $conversationId) {
            $stmt = $this->repo->db()->prepare(
                'SELECT c.platform, c.thread_type, ct.name FROM comm_conversations c JOIN comm_contacts ct ON ct.id = c.contact_id WHERE c.id = ?'
            );
            $stmt->execute([$conversationId]);
            $row = $stmt->fetch();
            if (!$row) {
                continue;
            }
            $platform = $row['platform'] === 'whatsapp' ? 'WhatsApp' : ($row['thread_type'] === 'comment' ? 'Facebook comment' : 'Facebook Messenger');
            commNotifyStaff(
                'New ' . $platform . ' enquiry',
                'New message from ' . ($row['name'] ?: 'a customer') . '. Open the Communication Centre to reply.',
                'medium',
                'communication_centre.php?conversation=' . $conversationId
            );
        }
        $this->notify = [];
    }
}

/** Process (or re-process) a stored webhook delivery and record the outcome. */
function commProcessStoredWebhook(int $eventId, array $payload, ?CommWebhookProcessor $processor = null): string
{
    $db = commDb();
    try {
        $result = ($processor ?? new CommWebhookProcessor())->process($payload);
        $status = $result['handled'] > 0 ? 'processed' : 'ignored';
        $db->prepare('UPDATE comm_webhook_events SET status = ?, attempts = attempts + 1, error = ?, processed_at = ? WHERE id = ?')
            ->execute([$status, $result['notes'] ? implode('; ', array_slice($result['notes'], 0, 5)) : null, commNow(), $eventId]);
        return $status;
    } catch (Throwable $e) {
        error_log('Meta webhook processing failed (event ' . $eventId . '): ' . $e->getMessage());
        $db->prepare("UPDATE comm_webhook_events SET status = 'failed', attempts = attempts + 1, error = ?, processed_at = ? WHERE id = ?")
            ->execute([substr($e->getMessage(), 0, 1000), commNow(), $eventId]);
        return 'failed';
    }
}
