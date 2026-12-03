<?php
/**
 * Public website chat for the customer catalogue (no login).
 * POST JSON {session_id: 32 hex chars, message: string}
 * Only available while the catalogue AND the web chat assistant are switched on.
 * Limits: 20 messages per visitor per 10 minutes, 60 per chat session per day.
 */

ob_start();
require_once __DIR__ . '/../includes/communication/webchat.php';
ob_end_clean();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

function chatRespond(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    chatRespond(405, ['error' => 'POST required.']);
}
// Only accept requests from this site's own pages (prevents other websites using the assistant). The site may be
// reached directly or through the public address (a tunnel/proxy forwards the original host in X-Forwarded-Host).
$origin = $_SERVER['HTTP_ORIGIN'] ?? ($_SERVER['HTTP_REFERER'] ?? '');
if ($origin !== '' && !in_array(strtolower((string)parse_url($origin, PHP_URL_HOST)), commRequestHosts(), true)) {
    chatRespond(403, ['error' => 'Not allowed.']);
}

try {
    if (!CommWebChat::available()) {
        chatRespond(503, ['error' => 'The chat assistant is not available right now.']);
    }
    $raw = file_get_contents('php://input', false, null, 0, 4097);
    $input = json_decode((string)$raw, true);
    $session = (string)($input['session_id'] ?? '');
    $message = trim((string)($input['message'] ?? ''));
    if (!preg_match('/^[a-f0-9]{32}$/', $session)) {
        chatRespond(400, ['error' => 'Invalid chat session.']);
    }
    if ($message === '' || mb_strlen($message) > 500) {
        chatRespond(422, ['error' => 'Please type a message of up to 500 characters.']);
    }

    $db = commDb();
    $ipHash = hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . '|' . (commConfig('COMM_ENCRYPTION_KEY') ?? 'classic-pos'));
    $perIp = $db->prepare("SELECT COUNT(*) FROM comm_webchat_messages WHERE ip_hash = ? AND role = 'customer' AND created_at > NOW() - INTERVAL 10 MINUTE");
    $perIp->execute([$ipHash]);
    $perSession = $db->prepare("SELECT COUNT(*) FROM comm_webchat_messages WHERE session_id = ? AND role = 'customer' AND created_at > NOW() - INTERVAL 1 DAY");
    $perSession->execute([$session]);
    if ((int)$perIp->fetchColumn() >= 20 || (int)$perSession->fetchColumn() >= 60) {
        chatRespond(429, ['error' => 'You are sending messages very quickly. Please wait a few minutes, or contact us on WhatsApp.']);
    }

    chatRespond(200, (new CommWebChat($db))->reply($session, $message, $ipHash));
} catch (Throwable $e) {
    error_log('Catalogue chat error: ' . $e->getMessage());
    chatRespond(500, ['error' => 'Sorry, something went wrong. Please try again.']);
}
