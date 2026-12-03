<?php
/**
 * Communication Centre automated tests (CLI only).
 *
 * Runs ONLY against a disposable database whose name ends in "_commtest" — it refuses
 * to touch the live POS database. Meta's API is replaced by a recording mock transport;
 * webhook payloads follow Meta's documented formats.
 *
 *   tests/run_communication_tests.sh   (creates the test DB, runs this, drops it)
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$dbName = getenv('DB_NAME') ?: '';
if (!preg_match('/_commtest$/', $dbName)) {
    fwrite(STDERR, "Refusing to run: DB_NAME must be a disposable *_commtest database.\n");
    exit(2);
}
putenv('META_APP_ID=111111');
putenv('META_APP_SECRET=test_app_secret');
putenv('COMM_ENCRYPTION_KEY=' . base64_encode(str_repeat('k', 32)));
putenv('OPENAI_API_KEY='); // force deterministic paths unless a mock LLM is injected

$_SESSION = [];
require_once __DIR__ . '/../config/session.php';
require_once __DIR__ . '/../includes/communication/webhook_processor.php';
require_once __DIR__ . '/../includes/communication/sender.php';
require_once __DIR__ . '/../includes/communication/ai_assistant.php';

$pass = 0;
$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? "  PASS " : "  FAIL ") . $name . ($ok || $detail === '' ? '' : " — $detail") . PHP_EOL;
}
function section(string $title): void
{
    echo PHP_EOL . "== $title ==" . PHP_EOL;
}

/** Mock Graph transport: queue of responses, records requests. */
class MockTransport
{
    public array $queue = [];
    public array $requests = [];
    public function push(int $status, array $body): void { $this->queue[] = ['status' => $status, 'body' => json_encode($body)]; }
    public function pushNetworkError(): void { $this->queue[] = ['status' => 0, 'body' => '', 'error' => 'Could not resolve host']; }
    public function __invoke($method, $url, $headers, $body): array
    {
        $this->requests[] = compact('method', 'url', 'headers', 'body');
        return array_shift($this->queue) ?? ['status' => 500, 'body' => '{"error":{"message":"no mock queued","code":1}}'];
    }
}

$db = commDb();
$repo = new CommRepository($db);

// ---------------------------------------------------------------- fixtures
$db->exec("INSERT INTO users (id, username, password, role) VALUES (1,'admin1','x','admin'),(2,'manager1','x','manager'),(3,'cashier1','x','cashier'),(4,'cashier2','x','cashier')");
$db->exec("INSERT INTO categories (id, name) VALUES (1,'Flooring')");
$db->exec("INSERT INTO products (id, product_name, category_id, price, cost_price, stock_quantity, reorder_level, is_active) VALUES
    (1,'Black Interlocking Rubber Tile',1,12.50,8.00,140,20,1),
    (2,'Green Interlocking Rubber Tile',1,13.00,8.00,0,20,1),
    (3,'Wood Glue 500ml',NULL,4.25,2.00,30,5,1)");
$db->exec("INSERT INTO customers (id, name, phone) VALUES (1,'Tendai Moyo','077 312 3456')");
$fbId = $repo->saveAccount('facebook', 'PAGE1', ['name' => 'Test Page', 'settings' => []], 'PAGE_TOKEN_ABC', 1);
$waId = $repo->saveAccount('whatsapp', 'PHONE1', ['name' => 'Test WA', 'business_account_id' => 'WABA1'], 'WA_TOKEN_XYZ', 1);

// ---------------------------------------------------------------- 1. secrets
section('Secret storage');
$enc = commEncrypt('secret-token');
check('token round-trips through encryption', commDecrypt($enc) === 'secret-token');
check('ciphertext does not contain the token', strpos($enc, 'secret-token') === false);
check('tampered ciphertext is rejected', commDecrypt(substr($enc, 0, -4) . 'AAAA') === null);
$raw = $db->query("SELECT access_token_enc FROM comm_accounts WHERE id = $fbId")->fetchColumn();
check('stored page token is encrypted at rest', strpos($raw, 'PAGE_TOKEN_ABC') === false && $repo->token($repo->account($fbId)) === 'PAGE_TOKEN_ABC');

// ---------------------------------------------------------------- 2. Messenger webhooks
section('Facebook Messenger webhooks');
$noRemote = new CommWebhookProcessor($repo, new MetaGraphClient('v24.0', new MockTransport()), false);
$t = time() - 120;
$messengerPayload = ['object' => 'page', 'entry' => [[
    'id' => 'PAGE1', 'time' => $t * 1000,
    'messaging' => [[
        'sender' => ['id' => 'PSID9'], 'recipient' => ['id' => 'PAGE1'], 'timestamp' => $t * 1000,
        'message' => ['mid' => 'm_abc1', 'text' => 'Good morning. Do you have black interlocking rubber tiles available and how much do they cost?',
            'referral' => ['source' => 'ADS', 'type' => 'OPEN_THREAD', 'ad_id' => 'AD42', 'ads_context_data' => ['ad_title' => 'Rubber gym tiles sale', 'post_id' => 'POST7']]],
    ]],
]]];
$r = $noRemote->process($messengerPayload);
check('inbound Messenger text is stored', $r['handled'] === 1, json_encode($r));
$conv = $repo->findConversation($fbId, 'message', 'PSID9');
check('conversation created as pending with 1 unread', $conv && $conv['status'] === 'pending' && (int)$conv['unread_count'] === 1);
$ref = json_decode((string)$conv['referral'], true);
check('ad referral (ad id + title) recorded on the conversation', ($ref['ad_id'] ?? '') === 'AD42' && ($ref['ad_title'] ?? '') === 'Rubber gym tiles sale');
$r = $noRemote->process($messengerPayload);
check('duplicate delivery of the same message is ignored', $r['handled'] === 0 && (int)$db->query('SELECT COUNT(*) FROM comm_messages')->fetchColumn() === 1);
check('unread count not incremented by the duplicate', (int)$repo->conversation((int)$conv['id'])['unread_count'] === 1);
$notif = (int)$db->query("SELECT COUNT(*) FROM notifications WHERE title LIKE 'New Facebook Messenger%'")->fetchColumn();
check('staff notified (admins+managers only, no message body)', $notif === 2 && (int)$db->query("SELECT COUNT(*) FROM notifications WHERE message LIKE '%rubber%'")->fetchColumn() === 0);

$noRemote->process(['object' => 'page', 'entry' => [['id' => 'PAGE1', 'messaging' => [[
    'sender' => ['id' => 'PSID9'], 'recipient' => ['id' => 'PAGE1'], 'timestamp' => ($t + 5) * 1000,
    'message' => ['mid' => 'm_abc2', 'attachments' => [['type' => 'image', 'payload' => ['url' => 'https://scontent.example/img.jpg']]]],
]]]]]);
$att = $db->query("SELECT a.* FROM comm_attachments a JOIN comm_messages m ON m.id = a.message_id WHERE m.external_message_id = 'm_abc2'")->fetch();
check('image attachment recorded', $att && $att['attachment_type'] === 'image' && $att['remote_url'] === 'https://scontent.example/img.jpg');

$noRemote->process(['object' => 'page', 'entry' => [['id' => 'PAGE1', 'messaging' => [[
    'sender' => ['id' => 'PAGE1'], 'recipient' => ['id' => 'PSID9'], 'timestamp' => ($t + 10) * 1000,
    'message' => ['mid' => 'm_echo1', 'is_echo' => true, 'app_id' => 263902037430900, 'text' => 'Replied from Business Suite'],
]]]]]);
$echo = $repo->messageByExternal('facebook', 'm_echo1');
check('reply sent outside the POS (Business Suite echo) is recorded as external outbound', $echo && $echo['direction'] === 'outbound' && $echo['source'] === 'external');
check('conversation marked replied after outbound', $repo->conversation((int)$conv['id'])['status'] === 'replied');

$noRemote->process(['object' => 'page', 'entry' => [['id' => 'PAGE1', 'messaging' => [
    ['sender' => ['id' => 'PSID9'], 'recipient' => ['id' => 'PAGE1'], 'timestamp' => ($t + 20) * 1000, 'delivery' => ['mids' => ['m_echo1'], 'watermark' => ($t + 15) * 1000]],
]]]]);
check('delivery receipt updates status', $repo->messageByExternal('facebook', 'm_echo1')['status'] === 'delivered');
$noRemote->process(['object' => 'page', 'entry' => [['id' => 'PAGE1', 'messaging' => [
    ['sender' => ['id' => 'PSID9'], 'recipient' => ['id' => 'PAGE1'], 'timestamp' => ($t + 30) * 1000, 'read' => ['watermark' => ($t + 25) * 1000]],
]]]]);
check('read watermark updates status to read', $repo->messageByExternal('facebook', 'm_echo1')['status'] === 'read');

$r = $noRemote->process(['object' => 'page', 'entry' => [['id' => 'OTHER_PAGE', 'messaging' => [['sender' => ['id' => 'X'], 'recipient' => ['id' => 'OTHER_PAGE'], 'message' => ['mid' => 'm_zzz', 'text' => 'hi']]]]]]);
check('events for a Page that is not connected are ignored', $r['handled'] === 0 && !$repo->messageByExternal('facebook', 'm_zzz'));

// ---------------------------------------------------------------- 3. comments
section('Facebook Page comments');
$r = $noRemote->process(['object' => 'page', 'entry' => [['id' => 'PAGE1', 'changes' => [['field' => 'feed', 'value' => [
    'item' => 'comment', 'verb' => 'add', 'comment_id' => 'POST7_C1', 'post_id' => 'PAGE1_POST7', 'parent_id' => 'PAGE1_POST7',
    'from' => ['id' => 'U55', 'name' => 'Rudo Banda'], 'message' => 'Price for the green tiles?', 'created_time' => $t,
    'post' => ['permalink_url' => 'https://www.facebook.com/PAGE1/posts/7'],
]]]]]]);
$cc = $repo->findConversation($fbId, 'comment', 'PAGE1_POST7:U55');
check('post comment creates a comment conversation with the commenter name', $cc && $r['handled'] === 1
    && $db->query("SELECT name FROM comm_contacts WHERE id = {$cc['contact_id']}")->fetchColumn() === 'Rudo Banda');
check('originating post link recorded', $cc && $repo->conversation((int)$cc['id'])['post_permalink'] === 'https://www.facebook.com/PAGE1/posts/7');

// ---------------------------------------------------------------- 4. WhatsApp webhooks
section('WhatsApp webhooks');
$waPayload = fn(array $messages, array $statuses = []) => ['object' => 'whatsapp_business_account', 'entry' => [['id' => 'WABA1', 'changes' => [[
    'field' => 'messages',
    'value' => ['messaging_product' => 'whatsapp', 'metadata' => ['display_phone_number' => '263770000000', 'phone_number_id' => 'PHONE1'],
        'contacts' => [['profile' => ['name' => 'Tendai'], 'wa_id' => '263773123456']], 'messages' => $messages, 'statuses' => $statuses],
]]]]];
$r = $noRemote->process($waPayload([['from' => '263773123456', 'id' => 'wamid.IN1', 'timestamp' => (string)($t), 'type' => 'text', 'text' => ['body' => 'How much do you charge for rubber tiles?']]]));
$wc = $repo->findConversation($waId, 'message', '263773123456');
check('inbound WhatsApp text stored', $r['handled'] === 1 && $wc !== null);
$contact = $db->query("SELECT * FROM comm_contacts WHERE id = {$wc['contact_id']}")->fetch();
check('WhatsApp contact has name and phone', $contact['name'] === 'Tendai' && $contact['phone'] === '+263773123456');
check('contact auto-linked to the existing customer by phone (no duplicate created)', (int)$contact['customer_id'] === 1 && (int)$db->query('SELECT COUNT(*) FROM customers')->fetchColumn() === 1);
$noRemote->process($waPayload([['from' => '263773123456', 'id' => 'wamid.IN2', 'timestamp' => (string)($t + 1), 'type' => 'image', 'image' => ['id' => 'MEDIA1', 'mime_type' => 'image/jpeg', 'caption' => 'Like this one']]]));
$wa = $db->query("SELECT a.* FROM comm_attachments a JOIN comm_messages m ON m.id = a.message_id WHERE m.external_message_id = 'wamid.IN2'")->fetch();
check('WhatsApp media message stores caption + media id', $wa && $wa['external_media_id'] === 'MEDIA1' && $repo->messageByExternal('whatsapp', 'wamid.IN2')['body'] === 'Like this one');

// media download path through the mock (GET media → URL → bytes)
$mt = new MockTransport();
$mt->push(200, ['url' => 'https://lookaside.fbsbx.com/whatsapp_business/attachments/?mid=1', 'mime_type' => 'image/png']);
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
$mt->queue[] = ['status' => 200, 'body' => $png];
$withRemote = new CommWebhookProcessor($repo, new MetaGraphClient('v24.0', $mt), true);
$ok = $withRemote->downloadWhatsAppMedia($repo->account($waId), (int)$wa['id'], 'MEDIA1');
$stored = $db->query("SELECT * FROM comm_attachments WHERE id = {$wa['id']}")->fetch();
check('WhatsApp media downloaded with bearer token into private storage', $ok && $stored['download_status'] === 'stored' && commMediaAbsolutePath($stored['storage_path']) !== null
    && in_array('Authorization: Bearer WA_TOKEN_XYZ', $mt->requests[1]['headers'], true));
check('stored media is outside the web-served uploads folder', strpos(realpath(commMediaAbsolutePath($stored['storage_path'])), DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR) !== false);
@unlink(commMediaAbsolutePath($stored['storage_path'])); // remove the test file

// ---------------------------------------------------------------- 5. messaging windows
section('Messaging policy windows');
$base = ['platform' => 'whatsapp', 'thread_type' => 'message'];
check('WhatsApp: 23 h after last message → free-form allowed', commMessagingWindow($base + ['last_inbound_at' => date('Y-m-d H:i:s', time() - 23 * 3600)])['can_free_text'] === true);
$w = commMessagingWindow($base + ['last_inbound_at' => date('Y-m-d H:i:s', time() - 25 * 3600)]);
check('WhatsApp: 25 h → template required', $w['can_free_text'] === false && $w['requires_template'] === true);
$fb = ['platform' => 'facebook', 'thread_type' => 'message', 'last_inbound_at' => date('Y-m-d H:i:s', time() - 30 * 3600)];
check('Messenger: 30 h without Human Agent → closed', commMessagingWindow($fb, ['settings' => '{}'])['mode'] === 'closed');
$w = commMessagingWindow($fb, ['settings' => '{"human_agent_enabled":true}']);
check('Messenger: 30 h with Human Agent → HUMAN_AGENT tag', $w['can_free_text'] && $w['tag'] === 'HUMAN_AGENT');
check('Messenger: 8 days with Human Agent → closed', commMessagingWindow(['last_inbound_at' => date('Y-m-d H:i:s', time() - 8 * 86400)] + $fb, ['settings' => '{"human_agent_enabled":true}'])['mode'] === 'closed');

// ---------------------------------------------------------------- 6. sending
section('Sending replies (mock Meta API)');
$mt = new MockTransport();
$sender = new CommSender($repo, new MetaGraphClient('v24.0', $mt));
$mt->push(200, ['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.OUT1']]]);
$res = $sender->sendText((int)$wc['id'], 'Thank you for your enquiry.', 2);
$sent = $repo->messageByExternal('whatsapp', 'wamid.OUT1');
$req = json_decode($mt->requests[0]['body'], true);
check('WhatsApp reply sent to the Cloud API messages endpoint', $res['ok'] && str_ends_with($mt->requests[0]['url'], '/v24.0/PHONE1/messages') && $req['to'] === '263773123456' && $req['text']['body'] === 'Thank you for your enquiry.');
check('outbound message saved with wamid, sender and status', $sent && (int)$sent['sent_by_user_id'] === 2 && $sent['status'] === 'sent');
check('conversation marked replied and read', ($cv = $repo->conversation((int)$wc['id']))['status'] === 'replied' && (int)$cv['unread_count'] === 0);
check('access token sent only in the Authorization header', in_array('Authorization: Bearer WA_TOKEN_XYZ', $mt->requests[0]['headers'], true) && strpos($mt->requests[0]['url'], 'WA_TOKEN') === false);

$statusFlow = fn($s, $ts) => $noRemote->process($waPayload([], [['id' => 'wamid.OUT1', 'status' => $s, 'timestamp' => (string)$ts, 'recipient_id' => '263773123456']]));
$statusFlow('delivered', time());
$statusFlow('read', time() + 1);
$statusFlow('delivered', time() + 2); // late/out-of-order
check('WhatsApp statuses: read is not downgraded by a late "delivered"', $repo->messageByExternal('whatsapp', 'wamid.OUT1')['status'] === 'read');
check('status history kept', (int)$db->query("SELECT COUNT(*) FROM comm_message_status_events WHERE external_message_id = 'wamid.OUT1'")->fetchColumn() === 3);

// Messenger reply inside the window
$db->prepare('UPDATE comm_conversations SET last_inbound_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', time() - 60), $conv['id']]);
$mt->push(200, ['recipient_id' => 'PSID9', 'message_id' => 'm_out1']);
$res = $sender->sendText((int)$conv['id'], 'Yes, they are available.', 2);
$req = json_decode(end($mt->requests)['body'], true);
check('Messenger reply uses Send API with RESPONSE type to the PSID', $res['ok'] && $req['recipient']['id'] === 'PSID9' && $req['messaging_type'] === 'RESPONSE' && str_ends_with(end($mt->requests)['url'], '/PAGE1/messages'));
// Echo of our own send must not duplicate it
$noRemote->process(['object' => 'page', 'entry' => [['id' => 'PAGE1', 'messaging' => [[
    'sender' => ['id' => 'PAGE1'], 'recipient' => ['id' => 'PSID9'], 'timestamp' => time() * 1000,
    'message' => ['mid' => 'm_out1', 'is_echo' => true, 'app_id' => 111111, 'text' => 'Yes, they are available.'],
]]]]]);
check('echo of a POS-sent message does not create a duplicate', (int)$db->query("SELECT COUNT(*) FROM comm_messages WHERE external_message_id = 'm_out1'")->fetchColumn() === 1);

// Messenger outside the window
$db->prepare('UPDATE comm_conversations SET last_inbound_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', time() - 30 * 3600), $conv['id']]);
$before = count($mt->requests);
try { $sender->sendText((int)$conv['id'], 'Late reply', 2); $blocked = false; } catch (CommSendException $e) { $blocked = $e->kind === 'window'; }
check('reply outside the Messenger window is blocked before calling Meta', $blocked && count($mt->requests) === $before);

// Comment public reply
$mt->push(200, ['id' => 'POST7_C1_R1']);
$res = $sender->sendText((int)$cc['id'], 'Hi Rudo, please check your inbox for pricing.', 2);
check('public comment reply posted to /{comment-id}/comments', $res['ok'] && str_ends_with(end($mt->requests)['url'], '/POST7_C1/comments'));
$mt->push(200, ['recipient_id' => 'PSIDX', 'message_id' => 'm_priv1']);
$res = $sender->sendText((int)$cc['id'], 'The green tiles are currently out of stock.', 2, ['private_reply' => true]);
$req = json_decode(end($mt->requests)['body'], true);
check('private reply uses recipient.comment_id', $res['ok'] && ($req['recipient']['comment_id'] ?? '') === 'POST7_C1');
try { $sender->sendText((int)$cc['id'], 'Second private reply', 2, ['private_reply' => true]); $once = false; } catch (CommSendException $e) { $once = true; }
check('only one private reply per comment', $once);

// Network failure
$db->prepare('UPDATE comm_conversations SET last_inbound_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', time() - 60), $wc['id']]);
$mt->pushNetworkError();
$res = $sender->sendText((int)$wc['id'], 'Network test', 2);
$failedMsg = $db->query("SELECT * FROM comm_messages WHERE body = 'Network test'")->fetch();
check('connection failure → message saved as failed with a clear reason', !$res['ok'] && $res['kind'] === 'network' && $failedMsg['status'] === 'failed' && stripos($failedMsg['error_message'], 'could not reach Meta') !== false);
check('connection failure does not mark the account as expired', $repo->account($waId)['status'] === 'connected');

// Permission error
$mt->push(403, ['error' => ['message' => '(#200) Requires pages_messaging permission', 'type' => 'OAuthException', 'code' => 200]]);
$res = $sender->sendText((int)$wc['id'], 'Permission test', 2);
check('missing permission → clear message and account flagged permission_error', !$res['ok'] && $res['kind'] === 'permission' && $repo->account($waId)['status'] === 'permission_error');
$repo->updateAccountStatus($waId, 'connected');

// Expired token
$mt->push(401, ['error' => ['message' => 'Error validating access token: Session has expired', 'type' => 'OAuthException', 'code' => 190, 'error_subcode' => 463]]);
$res = $sender->sendText((int)$wc['id'], 'Expired token test', 2);
check('expired token → account marked token_expired', !$res['ok'] && $res['kind'] === 'token_expired' && $repo->account($waId)['status'] === 'token_expired');
check('administrators (only) alerted about the expired token', (int)$db->query("SELECT COUNT(*) FROM notifications WHERE title = 'WhatsApp connection needs attention' AND message LIKE '%expired%' AND user_id = 1")->fetchColumn() === 1
    && (int)$db->query("SELECT COUNT(*) FROM notifications WHERE title = 'WhatsApp connection needs attention' AND user_id = 2")->fetchColumn() === 0);
$before = count($mt->requests);
try { $sender->sendText((int)$wc['id'], 'After expiry', 2); $blocked = false; } catch (CommSendException $e) { $blocked = $e->kind === 'token_expired'; }
check('further sends blocked until reconnected', $blocked && count($mt->requests) === $before);
$repo->updateAccountStatus($waId, 'connected');

// Templates
$db->prepare("INSERT INTO comm_wa_templates (account_id, name, language, category, status, components, synced_at) VALUES (?, 'order_followup', 'en', 'UTILITY', 'APPROVED', ?, NOW())")
    ->execute([$waId, json_encode([['type' => 'BODY', 'text' => 'Hello {{1}}, your quotation for {{2}} is ready.']])]);
$tplId = (int)$db->lastInsertId();
$db->prepare('UPDATE comm_conversations SET last_inbound_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', time() - 30 * 3600), $wc['id']]);
try { $sender->sendText((int)$wc['id'], 'Free text after 24h', 2); $blocked = false; } catch (CommSendException $e) { $blocked = true; }
check('WhatsApp free text blocked after 24 h', $blocked);
try { $sender->sendTemplate((int)$wc['id'], $tplId, ['Tendai'], 2); $missing = false; } catch (CommSendException $e) { $missing = true; }
check('template with missing placeholder values is rejected', $missing);
$mt->push(200, ['messages' => [['id' => 'wamid.TPL1']]]);
$res = $sender->sendTemplate((int)$wc['id'], $tplId, ['Tendai', 'rubber tiles'], 2);
$req = json_decode(end($mt->requests)['body'], true);
check('approved template sent with body parameters', $res['ok'] && $req['type'] === 'template' && $req['template']['components'][0]['parameters'][1]['text'] === 'rubber tiles'
    && $repo->messageByExternal('whatsapp', 'wamid.TPL1')['body'] === 'Hello Tendai, your quotation for rubber tiles is ready.');

// ---------------------------------------------------------------- 7. inventory + AI
section('Inventory lookup and AI assistant');
$found = commFindProducts($db, 'Good morning. Do you have black interlocking rubber tiles available and how much do they cost?');
check('enquiry text finds the black rubber tile first', ($found[0]['id'] ?? null) == 1, json_encode(array_column($found, 'product_name')));
$db->prepare('UPDATE comm_conversations SET last_inbound_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', time() - 60), $conv['id']]);
$ai = new CommAiAssistant($repo);
$s = $ai->suggest((int)$conv['id'], 2);
check('draft uses the real POS price (12.50) and stock (140)', strpos($s['reply'], '12.50') !== false && strpos($s['reply'], '140') !== false, $s['reply']);
check('draft has no figure warnings', !array_filter($s['warnings'], fn($w) => strpos($w, 'figure') !== false), json_encode($s['warnings']));
check('AI draft saved for audit and not sent', (int)$db->query("SELECT COUNT(*) FROM comm_ai_suggestions WHERE status = 'generated'")->fetchColumn() === 1
    && (int)$db->query("SELECT COUNT(*) FROM comm_messages WHERE source = 'pos_ai_approved'")->fetchColumn() === 0);

$fakeLlm = fn(array $messages) => ['ok' => true, 'content' => json_encode([
    'reply' => 'Our black tiles cost USD 9.99 each and we have 500 in stock. Product 999 is also great.',
    'intent' => 'price', 'product_ids_used' => [1, 999], 'verified_facts' => [], 'needs_confirmation' => [], 'follow_up_questions' => [],
])];
$s2 = (new CommAiAssistant($repo, $fakeLlm))->suggest((int)$conv['id'], 2);
check('invented price 9.99 is flagged', (bool)array_filter($s2['warnings'], fn($w) => strpos($w, '9.99') !== false));
check('invented stock 500 is flagged', (bool)array_filter($s2['warnings'], fn($w) => strpos($w, '"500"') !== false));
check('unknown product id from the model is discarded', $s2['product_ids_used'] === [1]);
$captured = null;
$spyLlm = function (array $messages) use (&$captured) { $captured = $messages; return ['ok' => true, 'content' => '{"reply":"ok","intent":"other","product_ids_used":[]}']; };
(new CommAiAssistant($repo, $spyLlm))->suggest((int)$conv['id'], 2);
$sent = json_decode($captured[1]['content'], true);
check('model receives POS facts, no cost price, and conversation history', isset($sent['verified_pos_products'][0]['unit_price']) && strpos($captured[1]['content'], 'cost_price') === false && count($sent['conversation']) >= 2);

// Sending an AI draft requires approval
$sid = $s['suggestion_id'];
try { $sender->sendText((int)$conv['id'], $s['reply'], 2, ['ai_suggestion_id' => $sid]); $needApproval = false; } catch (CommSendException $e) { $needApproval = true; }
check('AI draft cannot be sent without explicit approval', $needApproval);
$mt->push(200, ['recipient_id' => 'PSID9', 'message_id' => 'm_ai1']);
$res = $sender->sendText((int)$conv['id'], $s['reply'], 2, ['ai_suggestion_id' => $sid, 'ai_approved' => true]);
$aiRow = $db->query("SELECT * FROM comm_ai_suggestions WHERE id = $sid")->fetch();
check('approved AI draft sent and recorded with approver', $res['ok'] && $aiRow['status'] === 'sent' && (int)$aiRow['approved_by'] === 2
    && $repo->messageByExternal('facebook', 'm_ai1')['source'] === 'pos_ai_approved');

$quote = commBuildQuote($db, [['product_id' => 1, 'quantity' => 200], ['product_id' => 3, 'quantity' => 2]]);
check('quotation totals come from POS prices', abs($quote['total'] - (200 * 12.50 + 2 * 4.25)) < 0.001, (string)$quote['total']);
check('quotation warns when quantity exceeds stock', (bool)array_filter($quote['warnings'], fn($w) => strpos($w, 'only 140 in stock') !== false));

// ---------------------------------------------------------------- 8. permissions
section('Permissions');
$as = function (int $id, string $role) { $_SESSION = ['user_id' => $id, 'role' => $role]; };
$as(1, 'admin');   check('admin can manage', commCan('manage') && commCan('reply'));
$as(2, 'manager'); check('manager can reply but not manage accounts', commCan('reply') && !commCan('manage'));
$as(3, 'cashier'); check('cashier has no access by default', !commCan('view') && !commCan('reply'));
$db->exec("INSERT INTO user_permissions (user_id, permission, granted_by) VALUES (4, 'comm_view', 1)");
$as(4, 'cashier'); check('cashier granted read-only can view but not reply', commCan('view') && !commCan('reply') && !commCan('manage'));
$_SESSION = [];    check('signed-out user has no access', !commCan('view'));

// ---------------------------------------------------------------- 9. error classification
section('Graph error classification');
check('code 190 → token_expired', MetaGraphClient::classify(190, 460) === 'token_expired');
check('code 10 / 2018278 → window', MetaGraphClient::classify(10, 2018278) === 'window');
check('WhatsApp 131047 → window', MetaGraphClient::classify(131047, null) === 'window');
check('code 200 → permission', MetaGraphClient::classify(200, null) === 'permission');
check('code 4 → rate_limit', MetaGraphClient::classify(4, null) === 'rate_limit');

section('Audit trail');
$actions = $db->query('SELECT DISTINCT action FROM comm_audit_log')->fetchAll(PDO::FETCH_COLUMN);
foreach (['message_sent', 'message_sent_ai_approved', 'message_send_failed', 'ai_suggestion_generated', 'account_token_expired', 'customer_auto_linked'] as $a) {
    check("audit log contains $a", in_array($a, $actions, true));
}

echo PHP_EOL . "Result: $pass passed, $fail failed" . PHP_EOL;
exit($fail ? 1 : 0);
