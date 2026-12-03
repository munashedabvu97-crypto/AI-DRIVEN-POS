<?php
/**
 * AI customer assistant tests (auto-replies + website chat). CLI only, disposable *_commtest DB only.
 * Meta's API and the OpenAI model are replaced by mocks.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if (!preg_match('/_commtest$/', getenv('DB_NAME') ?: '')) {
    fwrite(STDERR, "Refusing to run: DB_NAME must be a disposable *_commtest database.\n");
    exit(2);
}
putenv('META_APP_ID=111111');
putenv('META_APP_SECRET=test_app_secret');
putenv('COMM_ENCRYPTION_KEY=' . base64_encode(str_repeat('k', 32)));
putenv('OPENAI_API_KEY=');

$_SESSION = [];
require_once __DIR__ . '/../config/session.php';
require_once __DIR__ . '/../includes/communication/webhook_processor.php';
require_once __DIR__ . '/../includes/communication/webchat.php';

$pass = 0;
$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? '  PASS ' : '  FAIL ') . $name . ($ok || $detail === '' ? '' : " — $detail") . PHP_EOL;
}
function section(string $t): void { echo PHP_EOL . "== $t ==" . PHP_EOL; }

class Mock
{
    public array $requests = [];
    private int $n = 0;
    public function __invoke($method, $url, $headers, $body): array
    {
        $this->requests[] = ['url' => $url, 'body' => $body];
        return ['status' => 200, 'body' => json_encode(['messages' => [['id' => 'wamid.AI' . (++$this->n)]], 'message_id' => 'm_ai' . $this->n])];
    }
    public function lastText(): ?string
    {
        $b = json_decode((string)end($this->requests)['body'], true);
        return $b['text']['body'] ?? $b['message']['text'] ?? null;
    }
}

$db = commDb();
$repo = new CommRepository($db);
$db->exec("INSERT INTO users (id, username, password, role) VALUES (1,'admin1','x','admin'),(2,'manager1','x','manager')");
$db->exec("INSERT INTO categories (id, name) VALUES (1,'Footwear')");
$db->exec("INSERT INTO products (id, product_name, category_id, price, cost_price, stock_quantity, reorder_level, is_active) VALUES
    (1,'Nike Air Max 90',1,75.00,40.00,30,5,1),
    (2,'Nike Dunk Low',1,62.00,30.00,0,5,1),
    (3,'Secret Archived Boot',1,99.00,10.00,8,2,0)");
commSaveSetting('business_hours', 'Mon–Sat 08:00–17:00', 1);
$waId = $repo->saveAccount('whatsapp', 'PHONE1', ['name' => 'Shop', 'display_phone' => '+263 77 111 2222', 'business_account_id' => 'W1'], 'WA_TOKEN', 1);
$fbId = $repo->saveAccount('facebook', 'PAGE1', ['name' => 'Page'], 'PAGE_TOKEN', 1);

$mock = new Mock();
$graph = new MetaGraphClient('v24.0', $mock);
$sender = new CommSender($repo, $graph);
$now = time();
$clock = function () use (&$now) { return $now; };
$responder = new CommAutoResponder($repo, $sender, new CommAiAssistant($repo), $clock);
$processor = new CommWebhookProcessor($repo, $graph, false, $responder);

$seq = 0;
function wa(string $from, string $text, string $type = 'text', ?array $extra = null): array
{
    global $processor, $seq, $now;
    $m = ['from' => $from, 'id' => 'wamid.IN' . (++$seq), 'timestamp' => (string)$now, 'type' => $type];
    if ($type === 'text') {
        $m['text'] = ['body' => $text];
    } else {
        $m[$type] = $extra ?? [];
    }
    return $processor->process(['object' => 'whatsapp_business_account', 'entry' => [['changes' => [['field' => 'messages', 'value' => [
        'metadata' => ['phone_number_id' => 'PHONE1'],
        'contacts' => [['profile' => ['name' => 'Rudo'], 'wa_id' => $from]],
        'messages' => [$m],
    ]]]]]]);
}
$conv = fn(string $waId) => $repo->findConversation(1, 'message', $waId);
$lastOut = function (int $cid) use ($db) {
    $s = $db->prepare("SELECT * FROM comm_messages WHERE conversation_id = ? AND direction = 'outbound' ORDER BY id DESC LIMIT 1");
    $s->execute([$cid]);
    return $s->fetch();
};

// --------------------------------------------------------------------------
section('Switched off by default');
$r = wa('263770000001', 'How much is the Nike Air Max 90?');
$c1 = $conv('263770000001');
check('no automatic reply while the assistant is off', count($mock->requests) === 0 && ($r['ai'][$c1['id']]['action'] ?? '') === 'skipped');

section('Automatic replies (rules-based, no OpenAI key)');
commSaveSetting('ai_autoreply_enabled', '1', 1);
commSaveSetting('ai_assistant_name', 'Kicks Bot', 1);
$now += 60;
$r = wa('263770000001', 'How much is the Nike Air Max 90?');
$out = $lastOut((int)$c1['id']);
check('price enquiry answered automatically', ($r['ai'][$c1['id']]['action'] ?? '') === 'replied', json_encode($r['ai'] ?? null));
check('reply uses the real POS price and stock', strpos($mock->lastText() ?? '', '75.00') !== false && strpos($mock->lastText() ?? '', '30 in stock') !== false, (string)$mock->lastText());
check('cost price never mentioned', strpos($mock->lastText() ?? '', '40.00') === false);
check('first AI message introduces the assistant and how to reach staff', strpos($mock->lastText() ?? '', 'Kicks Bot (automated assistant)') !== false && strpos($mock->lastText() ?? '', 'Reply STAFF') !== false);
check('stored as an AI auto-reply with no staff sender', $out['source'] === 'ai_auto' && $out['sent_by_user_id'] === null && $out['status'] === 'sent');
check('conversation stays unread for staff review', (int)$repo->conversation((int)$c1['id'])['unread_count'] > 0);
$now += 60;
wa('263770000001', 'Do you have Nike Air Max 90 available?');
check('later AI replies are not re-labelled', strpos($mock->lastText() ?? '', 'automated assistant') === false);
$now += 60;
$before = count($mock->requests);
wa('263770000001', 'thanks');
check('a "thanks" gets a short polite reply', count($mock->requests) === $before + 1 && stripos((string)$mock->lastText(), 'welcome') !== false);

section('Handover to staff');
$now += 60;
$r = wa('263770000002', 'The shoes I bought are damaged, I want a refund');
$c2 = $conv('263770000002');
$c2r = $repo->conversation((int)$c2['id']);
check('complaint is handed over, not answered by AI', ($r['ai'][$c2['id']]['action'] ?? '') === 'handover');
check('customer receives a polite holding message', stripos((string)$mock->lastText(), 'passed it to our team') !== false);
check('conversation marked pending with a handover reason', $c2r['status'] === 'pending' && $c2r['ai_handover_at'] !== null && stripos((string)$c2r['ai_handover_reason'], 'complaint') !== false);
check('staff get a high-priority notification', (int)$db->query("SELECT COUNT(*) FROM notifications WHERE title LIKE 'Customer needs a person%' AND priority = 'high'")->fetchColumn() >= 1);
$now += 60;
$before = count($mock->requests);
$r = wa('263770000002', 'hello??');
check('AI stays quiet after a handover', count($mock->requests) === $before && ($r['ai'][$c2['id']]['action'] ?? '') === 'skipped');

foreach ([
    ['263770000003', 'STAFF', 'asked for a person'],
    ['263770000004', 'I want to pay via EcoCash, send me your account number', 'payment'],
    ['263770000005', 'Please send a quotation for 40 pairs', 'quotation'],
] as [$from, $text, $label]) {
    $now += 60;
    $r = wa($from, $text);
    check("\"$text\" → handover ($label)", ($r['ai'][$conv($from)['id']]['action'] ?? '') === 'handover');
}
$now += 60;
$r = wa('263770000006', '', 'image', ['id' => 'MEDIA9', 'mime_type' => 'image/jpeg']);
check('photo with no text → handover', ($r['ai'][$conv('263770000006')['id']]['action'] ?? '') === 'handover');
$now += 60;
$r = wa('263770000007', 'Do you sell lawnmowers?');
check('product not in stock records → handover (never guesses)', ($r['ai'][$conv('263770000007')['id']]['action'] ?? '') === 'handover');

section('Staying out of the way');
$c1id = (int)$c1['id'];
$db->prepare("INSERT INTO comm_messages (conversation_id, platform, direction, external_message_id, body, status, source, sent_by_user_id, platform_timestamp) VALUES (?, 'whatsapp', 'outbound', 'wamid.STAFF1', 'Staff here', 'sent', 'pos', 2, ?)")
    ->execute([$c1id, date('Y-m-d H:i:s', $now)]);
$now += 300;
$before = count($mock->requests);
$r = wa('263770000001', 'How much is the Nike Air Max 90?');
check('AI quiet while staff replied in the last 30 minutes', count($mock->requests) === $before && strpos($r['ai'][$c1id]['reason'] ?? '', 'Staff') !== false);
$now += 3600;
$db->prepare("UPDATE comm_conversations SET ai_mode = 'paused' WHERE id = ?")->execute([$c1id]);
$r = wa('263770000001', 'How much is the Nike Air Max 90?');
check('AI quiet when paused for the conversation', count($mock->requests) === $before && ($r['ai'][$c1id]['action'] ?? '') === 'skipped');
$db->prepare("UPDATE comm_conversations SET ai_mode = 'auto' WHERE id = ?")->execute([$c1id]);
// Hourly limit: re-align the test clock with real time (sent messages are stamped with the real clock).
commSaveSetting('ai_max_per_hour', '1', 1);
$now = time() + 5;
$r = wa('263770000011', 'How much is the Nike Air Max 90?');
check('first AI reply within the hour is sent', ($r['ai'][$conv('263770000011')['id']]['action'] ?? '') === 'replied', json_encode($r['ai'] ?? null));
$c1id = (int)$conv('263770000011')['id'];
$now += 10;
$r = wa('263770000011', 'And the Nike Dunk Low?');
check('hourly limit stops further AI replies and alerts staff', ($r['ai'][$c1id]['action'] ?? '') === 'handover', json_encode($r['ai'] ?? null));
commSaveSetting('ai_max_per_hour', '6', 1);

section('Business-hours mode');
commSaveSetting('ai_autoreply_mode', 'after_hours', 1);
commSaveSetting('ai_timezone', 'Africa/Harare', 1);
commSaveSetting('ai_hours_days', '1,2,3,4,5,6,7', 1);
commSaveSetting('ai_hours_start', '08:00', 1);
commSaveSetting('ai_hours_end', '17:00', 1);
// Most recent past moment at the given Harare time. Kept within the last 24 hours so the WhatsApp
// customer-service window (24 h after the customer's message, checked against the real clock) is open.
$recentHarare = static function (string $hm): int {
    $t = new DateTimeImmutable('today ' . $hm, new DateTimeZone('Africa/Harare'));
    if ($t->getTimestamp() > time()) {
        $t = $t->modify('-1 day');
    }
    return $t->getTimestamp();
};
$now = $recentHarare('10:00:00');
$r = wa('263770000008', 'How much is the Nike Air Max 90?');
check('during business hours → AI leaves it to staff', ($r['ai'][$conv('263770000008')['id']]['action'] ?? '') === 'skipped');
$now = $recentHarare('21:00:00');
$r = wa('263770000009', 'How much is the Nike Air Max 90?');
check('after hours → AI answers', ($r['ai'][$conv('263770000009')['id']]['action'] ?? '') === 'replied');
$now += 60;
wa('263770000010', 'STAFF');
check('after-hours holding message tells the customer when you open', strpos((string)$mock->lastText(), 'as soon as we are open') !== false);
commSaveSetting('ai_autoreply_mode', 'always', 1);

section('Never on public comments');
$processor->process(['object' => 'page', 'entry' => [['id' => 'PAGE1', 'changes' => [['field' => 'feed', 'value' => [
    'item' => 'comment', 'verb' => 'add', 'comment_id' => 'C1', 'post_id' => 'P1', 'from' => ['id' => 'U1', 'name' => 'Tino'], 'message' => 'Price of Nike Air Max 90?', 'created_time' => $now,
]]]]]]);
check('Page comments are never auto-answered', !$db->query("SELECT COUNT(*) FROM comm_messages m JOIN comm_conversations c ON c.id = m.conversation_id WHERE c.thread_type = 'comment' AND m.direction = 'outbound'")->fetchColumn());

section('With an AI model (mocked)');
$llmReply = null;
$llm = function () use (&$llmReply) { return ['ok' => true, 'content' => json_encode($llmReply)]; };
$aiResponder = new CommAutoResponder($repo, $sender, new CommAiAssistant($repo, $llm), $clock);
$aiProcessor = new CommWebhookProcessor($repo, $graph, false, $aiResponder);
$send = function (string $from, string $text) use ($aiProcessor, &$now, &$seq) {
    $now += 60;
    return $aiProcessor->process(['object' => 'whatsapp_business_account', 'entry' => [['changes' => [['field' => 'messages', 'value' => [
        'metadata' => ['phone_number_id' => 'PHONE1'], 'contacts' => [['profile' => ['name' => 'Ana'], 'wa_id' => $from]],
        'messages' => [['from' => $from, 'id' => 'wamid.L' . (++$seq), 'timestamp' => (string)$now, 'type' => 'text', 'text' => ['body' => $text]]],
    ]]]]]]);
};
$llmReply = ['reply' => 'Yes! The Nike Air Max 90 is USD 75.00 and we have it in stock.', 'intent' => 'price', 'product_ids_used' => [1], 'needs_human' => false];
$r = $send('263770000020', 'Is the Air Max 90 available?');
check('confident, verified AI answer is sent', ($r['ai'][$conv('263770000020')['id']]['action'] ?? '') === 'replied' && strpos((string)$mock->lastText(), 'USD 75.00') !== false);
$llmReply = ['reply' => 'Sure, it is only USD 49.99 today!', 'intent' => 'price', 'product_ids_used' => [1], 'needs_human' => false];
$before = count($mock->requests);
$r = $send('263770000021', 'Price of Air Max 90?');
check('AI answer with an invented price is NOT sent — handover instead', ($r['ai'][$conv('263770000021')['id']]['action'] ?? '') === 'handover' && strpos((string)$mock->lastText(), '49.99') === false);
$llmReply = ['reply' => 'Let me check that for you.', 'intent' => 'other', 'product_ids_used' => [], 'needs_human' => true, 'handover_reason' => 'Asked about warranty terms'];
$r = $send('263770000022', 'What warranty do you give?');
check('AI marks needs_human → handover with its reason', ($r['ai'][$conv('263770000022')['id']]['action'] ?? '') === 'handover'
    && $repo->conversation((int)$conv('263770000022')['id'])['ai_handover_reason'] === 'Asked about warranty terms');

// --------------------------------------------------------------------------
section('Website chat assistant');
check('web chat unavailable until catalogue + chat are switched on', !CommWebChat::available());
commSaveSetting('catalogue_enabled', '1', 1);
commSaveSetting('ai_webchat_enabled', '1', 1);
check('available once both are on', CommWebChat::available());
$chat = new CommWebChat($db);
$sid = str_repeat('a', 32);
$res = $chat->reply($sid, 'Do you have Nike shoes?', 'iphash');
check('lists in-stock catalogue products with prices', strpos($res['reply'], 'Nike Air Max 90') !== false && strpos($res['reply'], '75.00') !== false, $res['reply']);
check('out-of-stock and archived products are never offered', strpos($res['reply'], 'Dunk') === false && strpos($res['reply'], 'Secret') === false);
check('stock shown as status, not exact numbers', strpos($res['reply'], '30') === false);
check('product cards returned for photos', ($res['products'][0]['id'] ?? 0) === 1);
$res = $chat->reply($sid, 'Secret Archived Boot', 'iphash');
check('archived product cannot be discovered by name', strpos($res['reply'], '99') === false && empty($res['products']));
commSaveSetting('catalogue_show_prices', '0', 1);
$res = $chat->reply($sid, 'Nike Air Max 90 price?', 'iphash');
check('prices hidden when the catalogue hides prices', strpos($res['reply'], '75') === false);
commSaveSetting('catalogue_show_prices', '1', 1);
commSaveSetting('catalogue_whatsapp', '263771112222', 1);
$res = $chat->reply($sid, 'I want to pay now', 'iphash');
check('payment request → handover with WhatsApp link', $res['handover'] && strpos((string)$res['whatsapp_url'], 'https://wa.me/263771112222') === 0);
$res = $chat->reply($sid, 'What time do you open?', 'iphash');
check('answers opening hours from business information', strpos($res['reply'], '08:00') !== false);
$liar = new CommWebChat($db, fn() => ['ok' => true, 'content' => json_encode(['reply' => 'The Air Max 90 is just USD 20.00!', 'product_ids' => [1], 'needs_human' => false])]);
$res = $liar->reply($sid, 'Air Max 90 price', 'iphash');
check('AI web reply with an invented price is replaced by verified data', strpos($res['reply'], '20.00') === false && strpos($res['reply'], '75.00') !== false, $res['reply']);
check('web chat conversation logged', (int)$db->query("SELECT COUNT(*) FROM comm_webchat_messages WHERE session_id = '$sid'")->fetchColumn() === 12);

section('Audit');
$actions = $db->query('SELECT DISTINCT action FROM comm_audit_log')->fetchAll(PDO::FETCH_COLUMN);
check('audit log records automatic replies and handovers', in_array('message_sent_ai_auto', $actions, true) && in_array('ai_handover', $actions, true));

echo PHP_EOL . "Result: $pass passed, $fail failed" . PHP_EOL;
exit($fail ? 1 : 0);
