<?php
/**
 * Connecting, checking and disconnecting the Facebook Page and WhatsApp number.
 */

require_once __DIR__ . '/repository.php';

const COMM_FB_LOGIN_SCOPES = [
    'pages_show_list', 'pages_messaging', 'pages_manage_metadata', 'pages_read_engagement',
    'pages_read_user_content', 'pages_manage_engagement', 'business_management',
    'pages_manage_posts', // optional: lets the Product adverts section publish posts to the Page
];
// pages_read_engagement is needed even to read the Page's own id/name with its token (connect + connection check).
const COMM_FB_REQUIRED_SCOPES = ['pages_messaging', 'pages_manage_metadata', 'pages_read_engagement'];
const COMM_FB_COMMENT_SCOPES = ['pages_read_engagement', 'pages_read_user_content', 'pages_manage_engagement'];
const COMM_WA_REQUIRED_SCOPES = ['whatsapp_business_messaging', 'whatsapp_business_management'];
const COMM_FB_MESSAGING_FIELDS = ['messages', 'messaging_postbacks', 'message_deliveries', 'message_reads', 'message_echoes', 'messaging_referrals', 'message_reactions'];
/** Meta webhook object per platform (app-level subscription that tells Meta where to deliver events). */
const COMM_WEBHOOK_OBJECTS = ['facebook' => 'page', 'whatsapp' => 'whatsapp_business_account'];

/** Webhook event fields the POS needs for a platform. */
function commWebhookFields(string $platform): array
{
    return $platform === 'facebook' ? array_merge(COMM_FB_MESSAGING_FIELDS, ['feed']) : ['messages'];
}

/** The address Meta must deliver events to. */
function commWebhookCallbackUrl(): string
{
    return commBaseUrl() . '/webhooks/meta.php';
}

/** Last known message-delivery state for a platform (recorded whenever the POS checks or configures it). */
function commDeliveryState(string $platform): ?array
{
    $saved = json_decode((string)commSetting('delivery_state_' . $platform, ''), true);
    return is_array($saved) ? $saved : null;
}

/**
 * One status vocabulary for every page: Connected, Needs attention, Disconnected (was connected before)
 * or Not connected (never connected). $accounts is CommRepository::accounts() (active rows first).
 * @return array{key:string,label:string,account:?array,reason:?string}
 */
function commConnectionState(string $platform, array $accounts): array
{
    $active = null;
    $previous = null;
    foreach ($accounts as $a) {
        if (($a['platform'] ?? '') !== $platform) {
            continue;
        }
        if ($a['status'] !== 'disconnected') {
            $active = $active ?? $a;
        } else {
            $previous = $previous ?? $a;
        }
    }
    if ($active) {
        return $active['status'] === 'connected'
            ? ['key' => 'connected', 'label' => 'Connected', 'account' => $active, 'reason' => null]
            : ['key' => 'attention', 'label' => 'Needs attention', 'account' => $active, 'reason' => commAttentionReason($active)];
    }
    if ($previous) {
        return ['key' => 'disconnected', 'label' => 'Disconnected', 'account' => $previous, 'reason' => null];
    }
    return ['key' => 'not_connected', 'label' => 'Not connected', 'account' => null, 'reason' => null];
}

/**
 * What is still missing before "Connect Facebook" can work, in plain words (empty array = ready).
 * Business-type Meta apps refuse the classic Facebook Login and show their own "Feature unavailable" page,
 * so the Login configuration ID is required: the POS never sends anyone to Facebook without it.
 * @return string[]
 */
function commFacebookSetupMissing(): array
{
    $config = commConfigStatus();
    $missing = [];
    if (!$config['meta_app_id'] || !$config['meta_app_secret']) {
        $missing[] = 'App ID and App Secret';
    }
    if (!$config['app_base_url_https']) {
        $missing[] = 'public https:// address';
    }
    if (!$config['encryption_key']) {
        $missing[] = 'encryption key';
    }
    if (trim((string)commConfig('META_LOGIN_CONFIG_ID')) === '') {
        $missing[] = 'Login configuration ID';
    }
    return $missing;
}

/** Plain-language fix for a Facebook login that did not grant every permission the POS needs. */
function commFacebookMissingScopesMessage(array $missing): string
{
    return 'Facebook did not give the POS these permissions: ' . implode(', ', $missing) . '. '
        . 'In your Meta app open Use cases → "Manage everything on your Page" (and the Messenger use case) → Customise and click Add next to each one, '
        . 'tick them in Facebook Login for Business → Configurations (your POS configuration), then click Connect Facebook again and keep every permission ticked.';
}

/** Status pill for a connection state (same look on every page). */
function commStatusPill(array $state): string
{
    $icons = ['connected' => 'check-circle-fill', 'attention' => 'exclamation-triangle-fill', 'disconnected' => 'dash-circle-fill', 'not_connected' => 'circle'];
    $key = isset($icons[$state['key']]) ? $state['key'] : 'not_connected';
    return '<span class="ci-status ci-status-' . $key . '"><i class="bi bi-' . $icons[$key] . '" aria-hidden="true"></i> '
        . htmlspecialchars((string)$state['label'], ENT_QUOTES, 'UTF-8') . '</span>';
}

/** Plain-language reason a connection needs attention. */
function commAttentionReason(array $account): string
{
    $whatsapp = ($account['platform'] ?? '') === 'whatsapp';
    switch ($account['status']) {
        case 'token_expired':
            return ($whatsapp ? 'Meta' : 'Facebook') . ' signed this connection out (the access token expired or was revoked). '
                . ($whatsapp ? 'Update the connection with a new access token.' : 'Click Reconnect and log in again.');
        case 'permission_error':
            return 'A required permission is missing or was removed. '
                . ($whatsapp ? 'Update the connection with a token that has the WhatsApp messaging and management permissions.' : 'Click Reconnect and approve every permission Facebook asks for.');
        default:
            return trim((string)($account['last_error'] ?? '')) !== ''
                ? (string)$account['last_error']
                : 'The last connection check failed. Click Check connection to try again.';
    }
}

class CommAccountManager
{
    private CommRepository $repo;
    private MetaGraphClient $graph;

    public function __construct(?CommRepository $repo = null, ?MetaGraphClient $graph = null)
    {
        $this->repo = $repo ?? new CommRepository();
        $this->graph = $graph ?? new MetaGraphClient();
    }

    public static function oauthRedirectUri(): string
    {
        return commBaseUrl() . '/communication_facebook_connect.php';
    }

    public static function loginDialogUrl(string $state): string
    {
        $params = [
            'client_id' => commConfig('META_APP_ID'),
            'redirect_uri' => self::oauthRedirectUri(),
            'state' => $state,
            'response_type' => 'code',
        ];
        $configId = trim((string)commConfig('META_LOGIN_CONFIG_ID'));
        if ($configId !== '') {
            // Facebook Login for Business (Business-type apps): the permissions come from the login configuration,
            // which replaces "scope"; ask for an authorization code instead of the configuration's default grant.
            $params['config_id'] = $configId;
            $params['override_default_response_type'] = 'true';
        } else {
            $params['scope'] = implode(',', COMM_FB_LOGIN_SCOPES);
        }
        return 'https://www.facebook.com/' . commGraphVersion() . '/dialog/oauth?' . http_build_query($params);
    }

    private function appToken(): ?string
    {
        $id = commConfig('META_APP_ID');
        $secret = commConfig('META_APP_SECRET');
        return ($id && $secret) ? $id . '|' . $secret : null;
    }

    private function fail(array $response, string $context): void
    {
        throw new RuntimeException($context . ': ' . commExplainError($response['error'] ?? ['kind' => 'other'], 'facebook'));
    }

    /** Inspect a token with /debug_token (needs app id + secret). */
    public function debugToken(string $token): ?array
    {
        $appToken = $this->appToken();
        if (!$appToken) {
            return null;
        }
        $r = $this->graph->request('GET', 'debug_token', ['input_token' => $token, 'access_token' => $appToken]);
        return $r['ok'] ? ($r['data']['data'] ?? null) : null;
    }

    // ================================================================ Facebook

    /** Exchange the OAuth code for a long-lived user token and list manageable Pages. */
    public function completeOauth(string $code): array
    {
        $appId = commConfig('META_APP_ID');
        $secret = commConfig('META_APP_SECRET');
        if (!$appId || !$secret) {
            throw new RuntimeException('META_APP_ID and META_APP_SECRET must be configured on the server.');
        }
        $short = $this->graph->request('GET', 'oauth/access_token', [
            'client_id' => $appId, 'client_secret' => $secret, 'redirect_uri' => self::oauthRedirectUri(), 'code' => $code,
        ]);
        if (!$short['ok'] || empty($short['data']['access_token'])) {
            $this->fail($short, 'Facebook login could not be completed');
        }
        $long = $this->graph->request('GET', 'oauth/access_token', [
            'grant_type' => 'fb_exchange_token', 'client_id' => $appId, 'client_secret' => $secret, 'fb_exchange_token' => $short['data']['access_token'],
        ]);
        $userToken = ($long['ok'] && !empty($long['data']['access_token'])) ? $long['data']['access_token'] : $short['data']['access_token'];
        return ['user_token' => $userToken, 'pages' => $this->listPages($userToken)];
    }

    public function listPages(string $userToken): array
    {
        $r = $this->graph->request('GET', 'me/accounts', ['fields' => 'id,name,category,tasks,access_token', 'limit' => 100], $userToken);
        if (!$r['ok']) {
            $this->fail($r, 'Your Facebook Pages could not be listed');
        }
        return $r['data']['data'] ?? [];
    }

    /** Connect a Page using a Page access token (from Facebook Login or pasted by an administrator). */
    public function connectPage(string $pageToken, int $userId, ?string $expectedPageId = null): array
    {
        // Check the granted permissions first: without them Meta answers the Page lookup with a cryptic "#100" error.
        $debug = $this->debugToken($pageToken);
        if ($debug && ($debug['type'] ?? '') !== 'PAGE') {
            throw new RuntimeException('This is not a Facebook Page access token. Use the Page token (not a user token).');
        }
        $scopes = $debug['scopes'] ?? [];
        $missing = $debug ? array_values(array_diff(COMM_FB_REQUIRED_SCOPES, $scopes)) : [];
        if ($missing) {
            throw new RuntimeException(commFacebookMissingScopesMessage($missing));
        }
        $me = $this->graph->request('GET', 'me', ['fields' => 'id,name,category'], $pageToken);
        if (!$me['ok']) {
            $this->fail($me, 'The Page token was rejected');
        }
        if (!$debug && empty($me['data']['category'])) {
            throw new RuntimeException('This is not a Facebook Page access token. Use the Page token (not a user token).');
        }
        $pageId = (string)$me['data']['id'];
        if ($expectedPageId !== null && $pageId !== $expectedPageId) {
            throw new RuntimeException('The token belongs to a different Page.');
        }

        // Subscribe this app to the Page's webhooks (messaging + feed comments when permitted).
        $warnings = [];
        $fields = COMM_FB_MESSAGING_FIELDS;
        $sub = $this->graph->request('POST', $pageId . '/subscribed_apps', ['subscribed_fields' => implode(',', array_merge($fields, ['feed']))], $pageToken);
        $commentsEnabled = $sub['ok'];
        if (!$sub['ok']) {
            $sub = $this->graph->request('POST', $pageId . '/subscribed_apps', ['subscribed_fields' => implode(',', $fields)], $pageToken);
            if (!$sub['ok']) {
                $this->fail($sub, 'The Page could not be subscribed to Messenger webhooks');
            }
            $warnings[] = 'Page comments are off: Facebook refused the comment (feed) subscription. Reconnect and approve all Page permissions (feed needs pages_manage_metadata and pages_show_list; replying to comments also needs pages_read_user_content and pages_manage_engagement).';
        }
        if ($debug && array_diff(COMM_FB_COMMENT_SCOPES, $scopes)) {
            $warnings[] = 'Missing comment permissions: ' . implode(', ', array_diff(COMM_FB_COMMENT_SCOPES, $scopes)) . '. Comment replies may fail.';
        }

        $expires = $debug && !empty($debug['expires_at']) ? date('Y-m-d H:i:s', (int)$debug['expires_at']) : null;
        $accountId = $this->repo->saveAccount('facebook', $pageId, [
            'name' => $me['data']['name'] ?? null,
            'token_type' => 'PAGE',
            'token_expires_at' => $expires,
            'token_scopes' => $scopes ? implode(',', $scopes) : null,
            'settings' => ['comments_enabled' => $commentsEnabled, 'subscribed_fields' => $commentsEnabled ? array_merge($fields, ['feed']) : $fields],
        ], $pageToken, $userId);
        commAudit('facebook_page_connected', ['page_id' => $pageId, 'name' => $me['data']['name'] ?? null, 'warnings' => $warnings], null, null, $accountId, $userId);
        $delivery = $this->applyDeliveryResult($accountId, $this->ensureMessageDelivery('facebook'), $warnings);
        return ['account_id' => $accountId, 'name' => $me['data']['name'] ?? $pageId, 'warnings' => $warnings, 'delivery' => $delivery];
    }

    // ================================================================ WhatsApp

    public function connectWhatsApp(string $phoneNumberId, string $wabaId, string $token, int $userId): array
    {
        if (!preg_match('/^\d{5,30}$/', $phoneNumberId) || !preg_match('/^\d{5,30}$/', $wabaId)) {
            throw new RuntimeException('Phone number ID and WhatsApp Business Account ID must be the numeric IDs shown in the Meta App Dashboard (not the phone number itself).');
        }
        $phone = $this->graph->request('GET', $phoneNumberId, ['fields' => 'display_phone_number,verified_name,quality_rating,code_verification_status,name_status'], $token);
        if (!$phone['ok']) {
            throw new RuntimeException('WhatsApp number check failed: ' . commExplainError($phone['error'], 'whatsapp'));
        }
        $debug = $this->debugToken($token);
        $scopes = $debug['scopes'] ?? [];
        if ($debug && ($missing = array_diff(COMM_WA_REQUIRED_SCOPES, $scopes))) {
            throw new RuntimeException('The token is missing: ' . implode(', ', $missing) . '.');
        }
        $sub = $this->graph->request('POST', $wabaId . '/subscribed_apps', [], $token);
        if (!$sub['ok']) {
            throw new RuntimeException('Could not subscribe the app to this WhatsApp Business Account: ' . commExplainError($sub['error'], 'whatsapp'));
        }
        $expires = $debug && !empty($debug['expires_at']) ? date('Y-m-d H:i:s', (int)$debug['expires_at']) : null;
        $accountId = $this->repo->saveAccount('whatsapp', $phoneNumberId, [
            'business_account_id' => $wabaId,
            'name' => $phone['data']['verified_name'] ?? null,
            'display_phone' => $phone['data']['display_phone_number'] ?? null,
            'token_type' => $debug['type'] ?? null,
            'token_expires_at' => $expires,
            'token_scopes' => $scopes ? implode(',', $scopes) : null,
            'settings' => ['quality_rating' => $phone['data']['quality_rating'] ?? null],
        ], $token, $userId);
        commAudit('whatsapp_connected', ['phone_number_id' => $phoneNumberId, 'display' => $phone['data']['display_phone_number'] ?? null], null, null, $accountId, $userId);
        $warnings = [];
        if ($expires) {
            $warnings[] = 'This token expires on ' . $expires . '. Use a System User token for a permanent connection.';
        }
        try {
            $count = $this->syncTemplates($accountId);
        } catch (Throwable $e) {
            $count = 0;
            $warnings[] = 'Templates could not be synced: ' . $e->getMessage();
        }
        $delivery = $this->applyDeliveryResult($accountId, $this->ensureMessageDelivery('whatsapp', false, $this->repo->account($accountId)), $warnings);
        return ['account_id' => $accountId, 'name' => ($phone['data']['verified_name'] ?? '') . ' ' . ($phone['data']['display_phone_number'] ?? ''), 'templates' => $count, 'warnings' => $warnings, 'delivery' => $delivery];
    }

    // ================================================================ message delivery (webhooks)

    /**
     * Make sure Meta delivers this platform's events to this POS. The Facebook app's webhook subscription
     * (/{app-id}/subscriptions) must point at {APP_BASE_URL}/webhooks/meta.php with the fields the POS uses;
     * Meta calls that address to verify it before accepting. A subscription that points somewhere else is
     * replaced only when $replaceOther is true — unless it is this POS at an older address (same path).
     * 'ok' is true (on), false (definitely off) or null (could not be checked right now, e.g. Meta unreachable).
     * @return array{ok:?bool, changed:bool, message:string, conflict_url:?string}
     */
    public function ensureMessageDelivery(string $platform, bool $replaceOther = false, ?array $account = null): array
    {
        $object = COMM_WEBHOOK_OBJECTS[$platform] ?? null;
        if ($object === null) {
            return ['ok' => false, 'changed' => false, 'message' => 'Unknown platform.', 'conflict_url' => null];
        }
        if ($platform === 'whatsapp') {
            return $this->ensureWhatsAppDelivery($account ?? $this->repo->activeAccount('whatsapp'));
        }
        $appId = (string)commConfig('META_APP_ID');
        $appToken = $this->appToken();
        if ($appId === '' || !$appToken) {
            return $this->deliveryResult($platform, null, false, 'Message delivery could not be checked: finish the Meta app setup (App ID and App Secret) first.');
        }
        $callback = commWebhookCallbackUrl();
        if (strpos($callback, 'https://') !== 0) {
            return $this->deliveryResult($platform, false, false, 'Meta can only deliver messages to a public https address. Add it in the Meta app setup (step 2).');
        }

        $current = $this->graph->request('GET', $appId . '/subscriptions', ['access_token' => $appToken]);
        if (!$current['ok']) {
            $definite = ($current['error']['kind'] ?? '') !== 'network';
            return $this->deliveryResult($platform, $definite ? false : null, false,
                'The message delivery settings of your Facebook app could not be read: ' . commExplainError($current['error'] ?? [], $platform));
        }
        $entry = null;
        foreach ($current['data']['data'] ?? [] as $row) {
            if (($row['object'] ?? '') === $object) {
                $entry = $row;
                break;
            }
        }
        $needed = commWebhookFields($platform);
        if ($entry) {
            $existingUrl = (string)($entry['callback_url'] ?? '');
            $existingFields = array_values(array_filter(array_map(
                static fn($f) => is_array($f) ? (string)($f['name'] ?? '') : (string)$f,
                (array)($entry['fields'] ?? [])
            )));
            $isOurs = $existingUrl === $callback;
            $path = (string)(parse_url($existingUrl, PHP_URL_PATH) ?: '');
            $isOurOldAddress = !$isOurs && substr($path, -18) === '/webhooks/meta.php';
            if ($isOurs && !empty($entry['active']) && !array_diff($needed, $existingFields)) {
                return $this->deliveryResult($platform, true, false, 'Message delivery is on.', $callback);
            }
            if (!$isOurs && !$isOurOldAddress && !$replaceOther) {
                return $this->deliveryResult($platform, false, false,
                    'Your Facebook app already sends these messages to another address (' . $existingUrl . '). Choose "Send messages to this POS" to switch them here.',
                    null, $existingUrl);
            }
            if ($isOurs) {
                $needed = array_values(array_unique(array_merge($needed, $existingFields)));
            }
        }

        $post = $this->graph->request('POST', $appId . '/subscriptions', [
            'object' => $object,
            'callback_url' => $callback,
            'verify_token' => (string)commConfig('META_WEBHOOK_VERIFY_TOKEN'),
            'fields' => implode(',', $needed),
            'include_values' => 'true',
            'access_token' => $appToken,
        ]);
        if (!$post['ok'] || empty($post['data']['success'])) {
            if (!$post['ok'] && ($post['error']['kind'] ?? '') === 'network') {
                return $this->deliveryResult($platform, null, false, 'Meta could not be reached to switch on message delivery. Check the internet connection and try again.');
            }
            $detail = trim((string)($post['error']['message'] ?? ''));
            $hint = $platform === 'facebook'
                ? 'Make sure the Messenger and Webhooks products are added to your Facebook app and that the POS public address is online.'
                : 'Make sure the WhatsApp product is added to your Facebook app and that the POS public address is online.';
            return $this->deliveryResult($platform, false, false,
                'Meta did not switch on message delivery' . ($detail !== '' ? ' (' . $detail . ')' : '') . '. ' . $hint);
        }
        commAudit('message_delivery_configured', ['object' => $object, 'callback_url' => $callback]);
        return $this->deliveryResult($platform, true, true,
            'Message delivery switched on: Meta will send ' . ($platform === 'facebook' ? 'Facebook' : 'WhatsApp') . ' messages to this POS.', $callback);
    }

    /**
     * WhatsApp: Meta documents the app-level WhatsApp webhook as configurable only in the App Dashboard
     * (WhatsApp → Configuration), so the POS never changes it through the API. It makes sure the app is subscribed
     * to the WhatsApp Business Account (documented API) and reports delivery as on only once a WhatsApp event has
     * actually reached this POS. Without that evidence the state is "not confirmed yet" — never a false error.
     */
    private function ensureWhatsAppDelivery(?array $account): array
    {
        if (!$account || $account['status'] === 'disconnected') {
            return $this->deliveryResult('whatsapp', null, false, 'WhatsApp is not connected.');
        }
        $token = $this->repo->token($account);
        $waba = (string)($account['business_account_id'] ?? '');
        if (!$token || $waba === '') {
            return $this->deliveryResult('whatsapp', null, false, 'The WhatsApp connection details are incomplete. Update the connection.');
        }
        $subs = $this->graph->request('GET', $waba . '/subscribed_apps', [], $token);
        if (!$subs['ok']) {
            $definite = ($subs['error']['kind'] ?? '') !== 'network';
            return $this->deliveryResult('whatsapp', $definite ? false : null, false,
                'Could not confirm that the POS app is linked to your WhatsApp Business Account: ' . commExplainError($subs['error'] ?? [], 'whatsapp'));
        }
        $appId = (string)commConfig('META_APP_ID');
        $rows = (array)($subs['data']['data'] ?? []);
        $linked = $appId === '' ? count($rows) > 0 : false;
        foreach ($rows as $row) {
            if ((string)($row['whatsapp_business_api_data']['id'] ?? $row['id'] ?? '') === $appId) {
                $linked = true;
            }
        }
        $changed = false;
        if (!$linked) {
            $post = $this->graph->request('POST', $waba . '/subscribed_apps', [], $token);
            if (!$post['ok']) {
                return $this->deliveryResult('whatsapp', ($post['error']['kind'] ?? '') === 'network' ? null : false, false,
                    'The POS app could not be linked to your WhatsApp Business Account: ' . commExplainError($post['error'] ?? [], 'whatsapp'));
            }
            $changed = true;
            commAudit('whatsapp_waba_subscribed', ['waba_id' => $waba], null, null, (int)$account['id']);
        }
        $last = $this->repo->db()->query("SELECT MAX(received_at) FROM comm_webhook_events WHERE object_type = 'whatsapp_business_account'")->fetchColumn();
        if ($last) {
            return $this->deliveryResult('whatsapp', true, $changed, 'Meta is delivering WhatsApp messages to this POS.', commWebhookCallbackUrl());
        }
        return $this->deliveryResult('whatsapp', null, $changed,
            'Linked to your WhatsApp Business Account. To receive messages, open your Facebook app → WhatsApp → Configuration, enter the callback URL and verify token shown in Manage WhatsApp, and subscribe to "messages". Delivery shows as On after the first message arrives.');
    }

    /**
     * Facebook: the Page itself must keep this app installed with the messages field (Meta unsubscribes an app from
     * a Page after an hour of failed deliveries). Re-subscribes when needed.
     * @return array{ok:?bool, changed:bool, message:string}
     */
    private function ensurePageSubscribed(array $account, string $token): array
    {
        $pageId = (string)$account['external_id'];
        $r = $this->graph->request('GET', $pageId . '/subscribed_apps', [], $token);
        if (!$r['ok']) {
            return ['ok' => ($r['error']['kind'] ?? '') === 'network' ? null : false, 'changed' => false,
                'message' => 'The Page subscription could not be checked: ' . commExplainError($r['error'] ?? [], 'facebook')];
        }
        $appId = (string)commConfig('META_APP_ID');
        foreach ((array)($r['data']['data'] ?? []) as $app) {
            if ($appId === '' || (string)($app['id'] ?? '') === $appId) {
                if (in_array('messages', (array)($app['subscribed_fields'] ?? []), true)) {
                    return ['ok' => true, 'changed' => false, 'message' => 'The Page is subscribed.'];
                }
            }
        }
        $settings = $this->repo->accountSettings($account);
        $fields = !empty($settings['subscribed_fields']) && is_array($settings['subscribed_fields']) ? $settings['subscribed_fields'] : COMM_FB_MESSAGING_FIELDS;
        $sub = $this->graph->request('POST', $pageId . '/subscribed_apps', ['subscribed_fields' => implode(',', $fields)], $token);
        if (!$sub['ok']) {
            return ['ok' => false, 'changed' => false,
                'message' => 'The Page stopped sending messages to the POS and could not be subscribed again: ' . commExplainError($sub['error'] ?? [], 'facebook')];
        }
        commAudit('page_resubscribed', ['page_id' => $pageId], null, null, (int)$account['id']);
        return ['ok' => true, 'changed' => true, 'message' => 'The Page had stopped sending messages to the POS; it has been subscribed again.'];
    }

    private function deliveryResult(string $platform, ?bool $ok, bool $changed, string $message, ?string $callback = null, ?string $conflict = null): array
    {
        try {
            commSaveSetting('delivery_state_' . $platform, commJson([
                'active' => $ok, 'message' => $message, 'callback_url' => $callback, 'conflict_url' => $conflict, 'checked_at' => gmdate('c'),
            ]), null);
        } catch (Throwable $e) {
            error_log('Message delivery state could not be saved: ' . $e->getMessage());
        }
        return ['ok' => $ok, 'changed' => $changed, 'message' => $message, 'conflict_url' => $conflict];
    }

    /** After connecting: a definite delivery problem marks the account "Needs attention"; adds a warning either way. */
    private function applyDeliveryResult(int $accountId, array $delivery, array &$warnings): array
    {
        if ($delivery['ok'] === false) {
            $warnings[] = 'Messages will not arrive yet: ' . $delivery['message'];
            $this->repo->updateAccountStatus($accountId, 'error', 'Message delivery is off. ' . $delivery['message']);
        } elseif ($delivery['ok'] === null) {
            $warnings[] = $delivery['message'];
        }
        return $delivery;
    }

    public function syncTemplates(int $accountId): int
    {
        $account = $this->repo->account($accountId);
        $token = $account ? $this->repo->token($account) : null;
        if (!$account || $account['platform'] !== 'whatsapp' || !$token) {
            throw new RuntimeException('WhatsApp is not connected.');
        }
        $db = $this->repo->db();
        $seen = [];
        $after = null;
        $now = commNow();
        for ($page = 0; $page < 10; $page++) {
            $params = ['fields' => 'id,name,language,status,category,components', 'limit' => 100];
            if ($after) {
                $params['after'] = $after;
            }
            $r = $this->graph->request('GET', $account['business_account_id'] . '/message_templates', $params, $token);
            if (!$r['ok']) {
                $this->repo->noteApiFailure($account, $r['error']);
                throw new RuntimeException(commExplainError($r['error'], 'whatsapp'));
            }
            $upsert = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql'
                ? 'ON CONFLICT (account_id, name, language) DO UPDATE SET template_id = EXCLUDED.template_id, category = EXCLUDED.category, status = EXCLUDED.status, components = EXCLUDED.components, synced_at = EXCLUDED.synced_at'
                : 'ON DUPLICATE KEY UPDATE template_id = VALUES(template_id), category = VALUES(category), status = VALUES(status), components = VALUES(components), synced_at = VALUES(synced_at)';
            foreach ($r['data']['data'] ?? [] as $t) {
                $db->prepare(
                    'INSERT INTO comm_wa_templates (account_id, template_id, name, language, category, status, components, synced_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?) ' . $upsert
                )->execute([$accountId, $t['id'] ?? null, $t['name'], $t['language'], $t['category'] ?? null, $t['status'] ?? 'UNKNOWN', commJson($t['components'] ?? []), $now]);
                $seen[] = $t['name'] . '|' . $t['language'];
            }
            $after = $r['data']['paging']['cursors']['after'] ?? null;
            if (empty($r['data']['paging']['next'])) {
                break;
            }
        }
        $db->prepare("UPDATE comm_wa_templates SET status = 'DELETED' WHERE account_id = ? AND synced_at < ?")->execute([$accountId, $now]);
        commAudit('whatsapp_templates_synced', ['count' => count($seen)], null, null, $accountId);
        return count($seen);
    }

    // ================================================================ both

    /** Verify a connection is still working; updates status, expiry and scopes. */
    public function check(int $accountId): array
    {
        $account = $this->repo->account($accountId);
        if (!$account || $account['status'] === 'disconnected') {
            throw new RuntimeException('Account is not connected.');
        }
        $token = $this->repo->token($account);
        if (!$token) {
            $this->repo->updateAccountStatus($accountId, 'error', 'Stored token cannot be decrypted. Check COMM_ENCRYPTION_KEY and reconnect.');
            return ['ok' => false, 'message' => 'Stored token cannot be decrypted. Reconnect the account.'];
        }
        $path = $account['platform'] === 'whatsapp' ? $account['external_id'] : $account['external_id'];
        $fields = $account['platform'] === 'whatsapp' ? 'display_phone_number,verified_name,quality_rating' : 'id,name';
        $r = $this->graph->request('GET', $path, ['fields' => $fields], $token);
        if (!$r['ok']) {
            $kind = $r['error']['kind'];
            $status = $kind === 'token_expired' ? 'token_expired' : ($kind === 'permission' ? 'permission_error' : 'error');
            $message = commExplainError($r['error'], $account['platform']);
            $this->repo->updateAccountStatus($accountId, $status, $message);
            commAudit('account_check_failed', ['error' => $r['error']], null, null, $accountId);
            return ['ok' => false, 'message' => $message];
        }
        $warnings = [];
        $debug = $this->debugToken($token);
        $scopes = $debug['scopes'] ?? null;
        if ($debug) {
            $required = $account['platform'] === 'whatsapp' ? COMM_WA_REQUIRED_SCOPES : COMM_FB_REQUIRED_SCOPES;
            if ($missing = array_diff($required, $debug['scopes'] ?? [])) {
                $message = 'Missing permissions: ' . implode(', ', $missing);
                $this->repo->updateAccountStatus($accountId, 'permission_error', $message);
                return ['ok' => false, 'message' => $message];
            }
            if (!empty($debug['expires_at']) && (int)$debug['expires_at'] < time() + 7 * 86400) {
                $warnings[] = 'The access token expires on ' . date('Y-m-d H:i', (int)$debug['expires_at']) . '. Reconnect before then.';
            }
            if ($account['platform'] === 'facebook' && ($missingComments = array_diff(COMM_FB_COMMENT_SCOPES, $debug['scopes'] ?? []))) {
                $warnings[] = 'Comment features need: ' . implode(', ', $missingComments) . '.';
            }
        }
        $this->repo->db()->prepare('UPDATE comm_accounts SET last_checked_at = ?, token_scopes = COALESCE(?, token_scopes), token_expires_at = ?, name = COALESCE(?, name) WHERE id = ?')
            ->execute([
                commNow(),
                $scopes ? implode(',', $scopes) : null,
                $debug && !empty($debug['expires_at']) ? date('Y-m-d H:i:s', (int)$debug['expires_at']) : ($debug ? null : $account['token_expires_at']),
                $r['data']['name'] ?? $r['data']['verified_name'] ?? null,
                $accountId,
            ]);

        // The token works; the Page must still have the app installed (Meta removes it after failed deliveries).
        if ($account['platform'] === 'facebook') {
            $pageSub = $this->ensurePageSubscribed($account, $token);
            if ($pageSub['ok'] === false) {
                $this->repo->updateAccountStatus($accountId, 'error', $pageSub['message']);
                commAudit('account_check_failed', ['page_subscription' => $pageSub['message']], null, null, $accountId);
                return ['ok' => false, 'message' => $pageSub['message'], 'warnings' => $warnings];
            }
            if ($pageSub['ok'] === null || $pageSub['changed']) {
                $warnings[] = $pageSub['message'];
            }
        }

        // Make sure Meta actually delivers messages here (repairs it when it can).
        $delivery = $this->ensureMessageDelivery($account['platform'], false, $account);
        if ($delivery['ok'] === false) {
            $message = 'The connection works, but message delivery is off. ' . $delivery['message'];
            $this->repo->updateAccountStatus($accountId, 'error', $message);
            commAudit('account_check_failed', ['delivery' => $delivery['message']], null, null, $accountId);
            return ['ok' => false, 'message' => $message, 'warnings' => $warnings, 'conflict_url' => $delivery['conflict_url']];
        }
        if ($delivery['ok'] === null) {
            $warnings[] = $delivery['message'];
        } elseif ($delivery['changed']) {
            $warnings[] = $delivery['message'];
        }
        $this->repo->db()->prepare('UPDATE comm_accounts SET status = \'connected\', last_error = NULL WHERE id = ?')->execute([$accountId]);
        commAudit('account_checked', ['warnings' => $warnings], null, null, $accountId);
        return ['ok' => true, 'message' => 'Connection is working.', 'warnings' => $warnings];
    }

    /** Stop receiving/sending; conversation history is kept. */
    public function disconnect(int $accountId, int $userId): void
    {
        $account = $this->repo->account($accountId);
        if (!$account) {
            throw new RuntimeException('Account not found.');
        }
        $token = $this->repo->token($account);
        // Best effort: stop Meta sending this account's events to the app (documented unsubscribe calls).
        if ($account['platform'] === 'facebook') {
            $appToken = $this->appToken();
            if ($appToken) {
                $this->graph->request('DELETE', $account['external_id'] . '/subscribed_apps', ['access_token' => $appToken]);
            } elseif ($token) {
                $this->graph->request('DELETE', $account['external_id'] . '/subscribed_apps', [], $token);
            }
        } elseif ($token && !empty($account['business_account_id'])) {
            $this->graph->request('DELETE', $account['business_account_id'] . '/subscribed_apps', [], $token);
        }
        $this->repo->db()->prepare("UPDATE comm_accounts SET status = 'disconnected', access_token_enc = NULL, disconnected_at = ?, last_error = NULL WHERE id = ?")
            ->execute([commNow(), $accountId]);
        commAudit($account['platform'] . '_disconnected', ['external_id' => $account['external_id']], null, null, $accountId, $userId);
    }
}
