<?php
/**
 * Meta webhook endpoint for Facebook Page (Messenger + feed) and WhatsApp Cloud API.
 *
 * Callback URL to enter in the Meta App Dashboard:  {APP_BASE_URL}/webhooks/meta.php
 * Verify token:                                      value of META_WEBHOOK_VERIFY_TOKEN
 *
 * GET  — subscription verification (hub.challenge handshake)
 * POST — event delivery; rejected unless X-Hub-Signature-256 matches the app secret.
 */

// Some shared config files emit stray whitespace; Meta requires the challenge to be echoed exactly.
ob_start();
require_once __DIR__ . '/../includes/communication/webhook_processor.php';
ob_end_clean();

header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'GET') {
    $expected = commConfig('META_WEBHOOK_VERIFY_TOKEN');
    $mode = $_GET['hub_mode'] ?? '';
    $token = (string)($_GET['hub_verify_token'] ?? '');
    $challenge = (string)($_GET['hub_challenge'] ?? '');
    if ($expected && $mode === 'subscribe' && hash_equals($expected, $token) && preg_match('/^[A-Za-z0-9_\-]{1,128}$/', $challenge)) {
        header('Content-Type: text/plain; charset=utf-8');
        echo $challenge;
        exit;
    }
    http_response_code(403);
    exit('Verification failed.');
}

if ($method !== 'POST') {
    http_response_code(405);
    exit;
}

$raw = file_get_contents('php://input', false, null, 0, 2097153);
if ($raw === false || $raw === '' || strlen($raw) > 2097152) {
    http_response_code(413);
    exit;
}

// ---- Signature verification (mandatory) ----
$secrets = array_filter([commConfig('META_APP_SECRET'), commConfig('WHATSAPP_APP_SECRET')]);
if (!$secrets) {
    error_log('Meta webhook rejected: META_APP_SECRET is not configured.');
    http_response_code(503);
    exit('Webhook secret not configured.');
}
$header = (string)($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '');
$valid = false;
foreach ($secrets as $secret) {
    if ($header !== '' && hash_equals('sha256=' . hash_hmac('sha256', $raw, $secret), $header)) {
        $valid = true;
        break;
    }
}
if (!$valid) {
    error_log('Meta webhook rejected: invalid or missing X-Hub-Signature-256 from ' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
    http_response_code(403);
    exit('Invalid signature.');
}

$payload = json_decode($raw, true);
if (!is_array($payload)) {
    http_response_code(400);
    exit('Invalid JSON.');
}

// ---- Store & de-duplicate the delivery ----
try {
    $db = commDb();
    $stmt = $db->prepare('INSERT IGNORE INTO comm_webhook_events (object_type, event_hash, payload) VALUES (?, ?, ?)');
    $stmt->execute([substr((string)($payload['object'] ?? ''), 0, 60), hash('sha256', $raw), $raw]);
    $isDuplicate = $stmt->rowCount() === 0;
    $eventId = $isDuplicate ? null : (int)$db->lastInsertId();
} catch (Throwable $e) {
    error_log('Meta webhook could not be stored: ' . $e->getMessage());
    http_response_code(500); // Meta will retry later.
    exit;
}

// ---- Acknowledge quickly so Meta does not time out or retry ----
http_response_code(200);
header('Content-Type: text/plain');
$ack = $isDuplicate ? 'DUPLICATE' : 'EVENT_RECEIVED';
header('Content-Length: ' . strlen($ack));
header('Connection: close');
echo $ack;
ignore_user_abort(true);
if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
} else {
    while (ob_get_level() > 0) {
        ob_end_flush();
    }
    flush();
}

if ($isDuplicate) {
    exit;
}

set_time_limit(120);
commProcessStoredWebhook($eventId, $payload);
