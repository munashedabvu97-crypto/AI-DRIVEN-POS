<?php
/**
 * Facebook Login for connecting the business Page (administrators only).
 *   ?start=1            → redirect to Facebook's OAuth dialog
 *   ?code=…&state=…     → OAuth callback (this URL is the "Valid OAuth Redirect URI")
 * The long-lived user token is kept encrypted in the server-side session only until a Page is chosen.
 */

require_once __DIR__ . '/config/session.php';
require_once __DIR__ . '/includes/communication/accounts.php';

commRequirePage('manage');

function commSettingsRedirect(string $type, string $message, string $query = ''): void
{
    $_SESSION['comm_flash'] = ['type' => $type, 'message' => $message];
    header('Location: communication_settings.php' . $query . '#facebook');
    exit;
}

if (isset($_GET['start'])) {
    if (!verifyCSRFToken($_GET['csrf'] ?? '')) {
        commSettingsRedirect('danger', 'Your session expired. Refresh the page and try again.');
    }
    if (!commConfig('META_APP_ID') || !commConfig('META_APP_SECRET')) {
        commSettingsRedirect('danger', 'META_APP_ID and META_APP_SECRET must be configured on the server before connecting Facebook.');
    }
    if (!commEncryptionKey()) {
        commSettingsRedirect('danger', 'COMM_ENCRYPTION_KEY must be configured so that access tokens can be stored securely.');
    }
    if (trim((string)commConfig('META_LOGIN_CONFIG_ID')) === '') {
        // Without it Facebook shows "Feature unavailable" for Business-type apps; stay in the POS and say what to do.
        commSettingsRedirect('warning', 'One step left before Facebook will let you log in: add your Login configuration ID '
            . '(step 3 of Meta app setup), then click Connect Facebook again.', '?setup=facebook');
    }
    $state = bin2hex(random_bytes(24));
    $_SESSION['comm_oauth_state'] = ['value' => $state, 'expires' => time() + 600];
    header('Location: ' . CommAccountManager::loginDialogUrl($state));
    exit;
}

$saved = $_SESSION['comm_oauth_state'] ?? null;
unset($_SESSION['comm_oauth_state']);

if (isset($_GET['error'])) {
    $error = substr((string)$_GET['error'], 0, 100);
    $reason = substr((string)($_GET['error_reason'] ?? ''), 0, 100);
    commAudit('facebook_login_cancelled', ['error' => $error, 'reason' => $reason]);
    if ($error === 'access_denied' || $reason === 'user_denied') {
        commSettingsRedirect('warning', 'Facebook connection was cancelled or permissions were declined. Click Connect Facebook to try again.');
    }
    // Anything else is a setup problem worth showing (Facebook's own description, as plain text).
    $description = trim(preg_replace('/\s+/', ' ', strip_tags(substr((string)($_GET['error_description'] ?? $error), 0, 300))));
    commSettingsRedirect('danger', 'Facebook could not complete the login: ' . $description
        . (commConfig('META_LOGIN_CONFIG_ID') ? '' : ' If your Facebook app is a Business app, add a Login configuration ID in Meta app setup and try again.'));
}
$state = (string)($_GET['state'] ?? '');
$code = (string)($_GET['code'] ?? '');
if (!$saved || $saved['expires'] < time() || $state === '' || !hash_equals($saved['value'], $state) || $code === '') {
    commSettingsRedirect('danger', 'The Facebook login response could not be verified. Please start again.');
}

try {
    $result = (new CommAccountManager())->completeOauth($code);
    $pages = array_values(array_filter($result['pages'], static fn($p) => !empty($p['access_token'])));
    if (!$pages) {
        commSettingsRedirect('warning', 'No Facebook Pages were returned. Make sure you manage the business Page and selected it when Facebook asked which Pages to allow.');
    }
    $_SESSION['comm_fb_user_token'] = commEncrypt($result['user_token']);
    $_SESSION['comm_fb_pages'] = array_map(static fn($p) => [
        'id' => (string)$p['id'],
        'name' => (string)($p['name'] ?? $p['id']),
        'category' => (string)($p['category'] ?? ''),
        'can_message' => in_array('MESSAGING', $p['tasks'] ?? [], true) || in_array('MANAGE', $p['tasks'] ?? [], true),
    ], $pages);
    commAudit('facebook_login_completed', ['pages' => count($pages)]);
    commSettingsRedirect('info', 'Facebook login succeeded. Choose the business Page to connect.');
} catch (Throwable $e) {
    error_log('Facebook OAuth failed: ' . $e->getMessage());
    commSettingsRedirect('danger', $e->getMessage());
}
