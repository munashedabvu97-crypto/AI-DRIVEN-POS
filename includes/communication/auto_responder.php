<?php
/**
 * AI customer assistant — automatic replies on WhatsApp and Facebook Messenger.
 *
 * Guardrails (all enforced here, before anything is sent):
 *  - Off until an administrator switches it on; optional "outside business hours only" mode.
 *  - Only private message threads (never public Page comments).
 *  - Stays quiet when staff replied in the last 30 minutes, after a handover (12 h),
 *    when the conversation is closed or AI is paused for it, and above an hourly limit.
 *  - Complaints, refunds, payments/orders, quotations, requests for a person, media-only
 *    messages, and anything the AI is unsure about are handed to staff with a polite
 *    holding message and a high-priority staff notification.
 *  - Drafts whose figures do not match POS prices/stock are never sent (handover instead).
 *  - Every AI message is stored as source "ai_auto", labelled, and audited.
 */

require_once __DIR__ . '/sender.php';
require_once __DIR__ . '/ai_assistant.php';

class CommAutoResponder
{
    private CommRepository $repo;
    private CommSender $sender;
    private CommAiAssistant $ai;
    /** @var callable fn(): int  — current time (injectable for tests) */
    private $clock;

    public function __construct(?CommRepository $repo = null, ?CommSender $sender = null, ?CommAiAssistant $ai = null, ?callable $clock = null)
    {
        $this->repo = $repo ?? new CommRepository();
        $this->sender = $sender ?? new CommSender($this->repo);
        $this->ai = $ai ?? new CommAiAssistant($this->repo);
        $this->clock = $clock ?? static fn() => time();
    }

    public static function settings(): array
    {
        $days = array_values(array_filter(array_map('intval', explode(',', (string)commSetting('ai_hours_days', '1,2,3,4,5,6'))), static fn($d) => $d >= 1 && $d <= 7));
        $tz = commSetting('ai_timezone', 'Africa/Harare');
        try {
            new DateTimeZone($tz);
        } catch (Throwable $e) {
            $tz = 'Africa/Harare';
        }
        return [
            'enabled' => commSetting('ai_autoreply_enabled', '0') === '1',
            'mode' => commSetting('ai_autoreply_mode', 'always') === 'after_hours' ? 'after_hours' : 'always',
            'hours_start' => preg_match('/^\d{2}:\d{2}$/', (string)commSetting('ai_hours_start')) ? commSetting('ai_hours_start') : '08:00',
            'hours_end' => preg_match('/^\d{2}:\d{2}$/', (string)commSetting('ai_hours_end')) ? commSetting('ai_hours_end') : '17:00',
            'days' => $days ?: [1, 2, 3, 4, 5, 6],
            'timezone' => $tz,
            'name' => commSetting('ai_assistant_name') ?: 'Virtual Assistant',
            'max_per_hour' => max(1, min(30, (int)commSetting('ai_max_per_hour', '6'))),
            'webchat_enabled' => commSetting('ai_webchat_enabled', '0') === '1',
        ];
    }

    /** Are we inside staffed business hours right now? */
    public static function withinBusinessHours(array $settings, int $now): bool
    {
        $dt = (new DateTimeImmutable('@' . $now))->setTimezone(new DateTimeZone($settings['timezone']));
        if (!in_array((int)$dt->format('N'), $settings['days'], true)) {
            return false;
        }
        $hm = $dt->format('H:i');
        return $hm >= $settings['hours_start'] && $hm < $settings['hours_end'];
    }

    public static function hoursText(array $settings): string
    {
        $names = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
        $d = $settings['days'];
        sort($d);
        $range = count($d) > 2 && $d === range($d[0], end($d)) ? $names[$d[0]] . '–' . $names[end($d)] : implode(', ', array_map(static fn($x) => $names[$x], $d));
        return $range . ' ' . $settings['hours_start'] . '–' . $settings['hours_end'];
    }

    /** Requests that must go to a person, checked before any AI call. */
    public static function detectHandover(string $text): ?string
    {
        $t = mb_strtolower($text);
        $rules = [
            'asked for a person' => '/\b(human|real person|agent|staff|manager|owner|speak to|talk to|call me|phone me|someone)\b/u',
            'complaint' => '/(complain|broken|damaged|faulty|defect|not working|refund|return it|money back|wrong item|disappoint|terrible|scam|poor service|cheat)/u',
            'payment or order' => '/(\bpay\b|payment|ecocash|innbucks|transfer|deposit|bank details|account number|place an order|i want to order|i will take|reserve|book it|lay ?by)/u',
            'quotation request' => '/(quotation|\bquote\b|bulk|wholesale|tender|proforma)/u',
        ];
        foreach ($rules as $reason => $re) {
            if (preg_match($re, $t)) {
                return $reason;
            }
        }
        return null;
    }

    /**
     * Handle one conversation after new customer message(s) arrived.
     * @return array{action:string, reason:string}
     */
    public function handle(int $conversationId): array
    {
        $settings = self::settings();
        $now = ($this->clock)();
        $db = $this->repo->db();

        if (!$settings['enabled']) {
            return ['action' => 'skipped', 'reason' => 'AI auto-reply is switched off'];
        }
        if ($settings['mode'] === 'after_hours' && self::withinBusinessHours($settings, $now)) {
            return ['action' => 'skipped', 'reason' => 'Within staffed business hours'];
        }
        $conversation = $this->repo->conversation($conversationId);
        if (!$conversation || $conversation['thread_type'] !== 'message') {
            return ['action' => 'skipped', 'reason' => 'Not a private message thread'];
        }
        if ($conversation['status'] === 'closed' || ($conversation['ai_mode'] ?? 'auto') === 'paused') {
            return ['action' => 'skipped', 'reason' => 'AI paused or conversation closed'];
        }
        if (!empty($conversation['ai_handover_at']) && strtotime($conversation['ai_handover_at']) > $now - 12 * 3600) {
            return ['action' => 'skipped', 'reason' => 'Already handed over to staff'];
        }
        $account = $this->repo->account((int)$conversation['account_id']);
        if (!$account || $account['status'] !== 'connected') {
            return ['action' => 'skipped', 'reason' => 'Account not connected'];
        }

        $staff = $db->prepare("SELECT MAX(platform_timestamp) FROM comm_messages WHERE conversation_id = ? AND direction = 'outbound' AND source IN ('pos','pos_ai_approved','external') AND status <> 'failed'");
        $staff->execute([$conversationId]);
        $lastStaff = $staff->fetchColumn();
        if ($lastStaff && strtotime($lastStaff) > $now - 1800) {
            return ['action' => 'skipped', 'reason' => 'Staff are handling this conversation'];
        }
        $recent = $db->prepare("SELECT COUNT(*) FROM comm_messages WHERE conversation_id = ? AND source = 'ai_auto' AND platform_timestamp > ?");
        $recent->execute([$conversationId, date('Y-m-d H:i:s', $now - 3600)]);
        if ((int)$recent->fetchColumn() >= $settings['max_per_hour']) {
            return $this->handover($conversation, $settings, 'Hourly AI reply limit reached', $now, false);
        }

        // Latest customer message (only reply if it is newer than our last reply).
        $last = $db->prepare("SELECT * FROM comm_messages WHERE conversation_id = ? AND direction = 'inbound' AND message_type NOT IN ('reaction','system') ORDER BY platform_timestamp DESC, id DESC LIMIT 1");
        $last->execute([$conversationId]);
        $inbound = $last->fetch();
        if (!$inbound) {
            return ['action' => 'skipped', 'reason' => 'No customer message'];
        }
        $lastOut = $db->prepare("SELECT MAX(platform_timestamp) FROM comm_messages WHERE conversation_id = ? AND direction = 'outbound' AND status <> 'failed'");
        $lastOut->execute([$conversationId]);
        $lastOutAt = $lastOut->fetchColumn();
        if ($lastOutAt && strtotime($lastOutAt) >= strtotime($inbound['platform_timestamp'])) {
            return ['action' => 'skipped', 'reason' => 'Already replied'];
        }

        $text = trim((string)$inbound['body']);
        $hasMedia = (int)$db->query('SELECT COUNT(*) FROM comm_attachments WHERE message_id = ' . (int)$inbound['id'])->fetchColumn() > 0;
        if (in_array($inbound['message_type'], ['image', 'video', 'audio', 'document', 'sticker', 'location', 'contacts', 'order', 'unsupported'], true) || ($hasMedia && mb_strlen($text) < 3)) {
            return $this->handover($conversation, $settings, 'Customer sent ' . $inbound['message_type'], $now);
        }
        if ($reason = self::detectHandover($text)) {
            return $this->handover($conversation, $settings, ucfirst($reason), $now);
        }

        $draft = $this->ai->suggest($conversationId, null, '', true);
        $figureWarnings = array_filter($draft['warnings'] ?? [], static fn($w) => strpos($w, 'figure') !== false);
        if (!empty($draft['needs_human']) || $figureWarnings) {
            $db->prepare("UPDATE comm_ai_suggestions SET status = 'discarded' WHERE id = ?")->execute([$draft['suggestion_id']]);
            return $this->handover($conversation, $settings, $figureWarnings ? 'AI draft contained an unverified figure' : ($draft['handover_reason'] ?: 'AI was not confident'), $now);
        }

        $message = $draft['reply'] . $this->label($conversationId, $settings);
        $result = $this->sender->sendText($conversationId, $message, null, ['ai_suggestion_id' => $draft['suggestion_id'], 'auto' => true]);
        if (!$result['ok']) {
            return ['action' => 'failed', 'reason' => $result['error'] ?? 'Send failed'];
        }
        return ['action' => 'replied', 'reason' => 'AI answered (' . ($draft['intent'] ?? 'other') . ')'];
    }

    /** First AI message in a conversation introduces the assistant and how to reach a person. */
    private function label(int $conversationId, array $settings): string
    {
        $stmt = $this->repo->db()->prepare("SELECT COUNT(*) FROM comm_messages WHERE conversation_id = ? AND source = 'ai_auto' AND status <> 'failed'");
        $stmt->execute([$conversationId]);
        return (int)$stmt->fetchColumn() === 0
            ? "\n\n— " . $settings['name'] . " (automated assistant). Reply STAFF at any time to talk to a person."
            : '';
    }

    private function handover(array $conversation, array $settings, string $reason, int $now, bool $notifyCustomer = true): array
    {
        $db = $this->repo->db();
        $sent = false;
        if ($notifyCustomer) {
            $open = self::withinBusinessHours($settings, $now);
            $holding = 'Thank you for your message. I have passed it to our team'
                . ($open ? ' and someone will reply to you shortly.' : ' and they will reply as soon as we are open (' . self::hoursText($settings) . ').')
                . $this->label((int)$conversation['id'], $settings);
            $db->prepare('INSERT INTO comm_ai_suggestions (conversation_id, requested_by, suggestion, analysis, model) VALUES (?, NULL, ?, ?, ?)')
                ->execute([$conversation['id'], $holding, commJson(['auto' => true, 'handover' => true, 'reason' => $reason]), 'handover-message']);
            $suggestionId = (int)$db->lastInsertId();
            try {
                $result = $this->sender->sendText((int)$conversation['id'], $holding, null, ['ai_suggestion_id' => $suggestionId, 'auto' => true]);
                $sent = $result['ok'];
            } catch (CommSendException $e) {
                $sent = false;
            }
        }
        $db->prepare("UPDATE comm_conversations SET ai_handover_at = ?, ai_handover_reason = ?, status = IF(status = 'closed', 'closed', 'pending') WHERE id = ?")
            ->execute([date('Y-m-d H:i:s', $now), mb_substr($reason, 0, 255), $conversation['id']]);
        commAudit('ai_handover', ['reason' => $reason, 'holding_message_sent' => $sent], (int)$conversation['id'], null, (int)$conversation['account_id'], null);

        $name = $db->prepare('SELECT name FROM comm_contacts WHERE id = ?');
        $name->execute([$conversation['contact_id']]);
        commNotifyStaff(
            'Customer needs a person — ' . ($conversation['platform'] === 'whatsapp' ? 'WhatsApp' : 'Messenger'),
            ($name->fetchColumn() ?: 'A customer') . ': ' . $reason . '. The AI assistant has handed this conversation to staff.',
            'high',
            'communication_centre.php?conversation=' . (int)$conversation['id']
        );
        return ['action' => 'handover', 'reason' => $reason];
    }
}
