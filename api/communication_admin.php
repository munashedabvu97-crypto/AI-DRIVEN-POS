<?php
/**
 * Communication Settings actions (administrators only). JSON in / JSON out, CSRF required.
 * Tokens submitted here are verified with Meta, encrypted, and never returned to the browser.
 */

ob_start(); // discard stray whitespace from included config files
require_once __DIR__ . '/../config/session.php';
require_once __DIR__ . '/../includes/communication/accounts.php';
require_once __DIR__ . '/../includes/communication/webhook_processor.php';

ob_end_clean();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');

function adminRespond(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
    exit;
}

if (!isLoggedIn()) {
    adminRespond(401, ['error' => 'Please sign in again.']);
}
if (!commCan('manage')) {
    adminRespond(403, ['error' => 'Only administrators can change Communication Settings.']);
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    adminRespond(405, ['error' => 'POST required.']);
}
if (!verifyCSRFToken($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) {
    adminRespond(403, ['error' => 'Your session token has expired. Refresh the page and try again.']);
}
$raw = file_get_contents('php://input', false, null, 0, 32769);
$input = json_decode((string)$raw, true);
if (!is_array($input) || strlen((string)$raw) > 32768) {
    adminRespond(400, ['error' => 'Invalid request.']);
}

$userId = (int)$_SESSION['user_id'];
$repo = new CommRepository();
$manager = new CommAccountManager($repo);
$action = (string)($input['action'] ?? '');

function requireEncryption(): void
{
    if (!commEncryptionKey()) {
        adminRespond(422, ['error' => 'COMM_ENCRYPTION_KEY is not configured on the server, so tokens cannot be stored securely. See the setup checklist.']);
    }
}

try {
    switch ($action) {
        case 'fb_select_page': {
            requireEncryption();
            $userToken = commDecrypt($_SESSION['comm_fb_user_token'] ?? null);
            if (!$userToken) {
                adminRespond(422, ['error' => 'The Facebook login has expired. Click "Connect with Facebook" again.']);
            }
            // A login without every required permission can never connect a Page: drop it, so the card offers
            // Connect Facebook (a fresh login) instead of the same Page list again.
            $loginDebug = $manager->debugToken($userToken);
            if ($loginDebug && ($missing = array_values(array_diff(COMM_FB_REQUIRED_SCOPES, $loginDebug['scopes'] ?? [])))) {
                unset($_SESSION['comm_fb_user_token'], $_SESSION['comm_fb_pages']);
                $message = commFacebookMissingScopesMessage($missing);
                $_SESSION['comm_flash'] = ['type' => 'danger', 'message' => $message];
                commAudit('facebook_login_missing_permissions', ['missing' => $missing]);
                adminRespond(422, ['error' => $message, 'reload' => true]);
            }
            $pageId = (string)($input['page_id'] ?? '');
            $page = null;
            foreach ($manager->listPages($userToken) as $p) {
                if ((string)$p['id'] === $pageId) {
                    $page = $p;
                }
            }
            if (!$page || empty($page['access_token'])) {
                adminRespond(404, ['error' => 'That Page is not available to your Facebook account.']);
            }
            $result = $manager->connectPage($page['access_token'], $userId, $pageId);
            unset($_SESSION['comm_fb_user_token'], $_SESSION['comm_fb_pages']);
            logUserActivity('comm_facebook_connected', 'Connected Facebook Page ' . $result['name']);
            adminRespond(200, ['ok' => true, 'message' => 'Connected ' . $result['name'] . '.', 'warnings' => $result['warnings']]);
        }

        case 'fb_cancel_select':
            unset($_SESSION['comm_fb_user_token'], $_SESSION['comm_fb_pages']);
            adminRespond(200, ['ok' => true]);

        case 'fb_manual_token': {
            requireEncryption();
            $token = trim((string)($input['token'] ?? ''));
            if (strlen($token) < 20 || strlen($token) > 1000 || preg_match('/\s/', $token)) {
                adminRespond(422, ['error' => 'Paste a valid Page access token.']);
            }
            $result = $manager->connectPage($token, $userId);
            logUserActivity('comm_facebook_connected', 'Connected Facebook Page ' . $result['name'] . ' (manual token)');
            adminRespond(200, ['ok' => true, 'message' => 'Connected ' . $result['name'] . '.', 'warnings' => $result['warnings']]);
        }

        case 'wa_save': {
            requireEncryption();
            $token = trim((string)($input['token'] ?? ''));
            if (strlen($token) < 20 || strlen($token) > 1000 || preg_match('/\s/', $token)) {
                adminRespond(422, ['error' => 'Paste a valid WhatsApp access token (System User token recommended).']);
            }
            $result = $manager->connectWhatsApp(trim((string)($input['phone_number_id'] ?? '')), trim((string)($input['waba_id'] ?? '')), $token, $userId);
            logUserActivity('comm_whatsapp_connected', 'Connected WhatsApp ' . trim($result['name']));
            adminRespond(200, ['ok' => true, 'message' => 'Connected WhatsApp ' . trim($result['name']) . '. ' . $result['templates'] . ' template(s) synced.', 'warnings' => $result['warnings']]);
        }

        case 'check': {
            $result = $manager->check((int)($input['account_id'] ?? 0));
            adminRespond(200, $result);
        }

        case 'disconnect': {
            $account = $repo->account((int)($input['account_id'] ?? 0));
            if (!$account) {
                adminRespond(404, ['error' => 'Account not found.']);
            }
            $manager->disconnect((int)$account['id'], $userId);
            logUserActivity('comm_' . $account['platform'] . '_disconnected', 'Disconnected ' . ($account['name'] ?: $account['external_id']));
            adminRespond(200, ['ok' => true, 'message' => 'Disconnected. Conversation history has been kept.']);
        }

        case 'sync_templates': {
            $count = $manager->syncTemplates((int)($input['account_id'] ?? 0));
            adminRespond(200, ['ok' => true, 'message' => "$count template(s) synced from Meta."]);
        }

        case 'fix_delivery': {
            // Switch on (or repair) message delivery: the Facebook app's webhook subscription for this platform.
            $platform = (string)($input['platform'] ?? '');
            if (!isset(COMM_WEBHOOK_OBJECTS[$platform])) {
                adminRespond(422, ['error' => 'Choose Facebook or WhatsApp.']);
            }
            $delivery = $manager->ensureMessageDelivery($platform, !empty($input['replace_other']));
            if ($delivery['ok'] !== true) {
                adminRespond(422, ['ok' => false, 'error' => $delivery['message'], 'conflict_url' => $delivery['conflict_url']]);
            }
            // A connection that only needed delivery fixed becomes "Connected" again after a fresh check.
            $active = $repo->activeAccount($platform);
            $warnings = [];
            if ($active && $active['status'] !== 'connected') {
                $check = $manager->check((int)$active['id']);
                if (!$check['ok']) {
                    $warnings[] = $check['message'];
                }
            }
            logUserActivity('comm_delivery_configured', ucfirst($platform) . ' message delivery checked or switched on');
            adminRespond(200, ['ok' => true, 'message' => $delivery['message'], 'warnings' => $warnings]);
        }

        case 'set_human_agent': {
            $account = $repo->account((int)($input['account_id'] ?? 0));
            if (!$account || $account['platform'] !== 'facebook') {
                adminRespond(404, ['error' => 'Facebook account not found.']);
            }
            $settings = $repo->accountSettings($account);
            $settings['human_agent_enabled'] = !empty($input['enabled']);
            $repo->db()->prepare('UPDATE comm_accounts SET settings = ? WHERE id = ?')->execute([commJson($settings), $account['id']]);
            commAudit('human_agent_tag_' . ($settings['human_agent_enabled'] ? 'enabled' : 'disabled'), [], null, null, (int)$account['id'], $userId);
            adminRespond(200, ['ok' => true]);
        }

        case 'save_business_info': {
            $limits = ['business_name' => 150, 'business_location' => 300, 'business_hours' => 300, 'delivery_info' => 800, 'installation_info' => 800, 'payment_info' => 500, 'other_info' => 800, 'currency' => 10];
            foreach ($limits as $key => $max) {
                if (array_key_exists($key, $input)) {
                    $value = trim((string)$input[$key]);
                    if ($key === 'currency' && $value !== '' && !preg_match('/^[A-Za-z]{2,10}$/', $value)) {
                        adminRespond(422, ['error' => 'Currency must be a short code such as USD or ZiG.']);
                    }
                    commSaveSetting($key, $value === '' ? null : mb_substr($value, 0, $max), $userId);
                }
            }
            commAudit('business_reply_info_updated', array_keys(array_intersect_key($input, $limits)));
            adminRespond(200, ['ok' => true, 'message' => 'Business reply information saved.']);
        }

        case 'save_meta_app': {
            // Facebook app ID / secret and the public web address, entered on the settings page.
            requireEncryption();
            $warnings = [];
            $messages = [];
            $graph = new MetaGraphClient();

            $appId = trim((string)($input['app_id'] ?? ''));
            $secret = trim((string)($input['app_secret'] ?? ''));
            if ($appId !== '' || $secret !== '') {
                if (commConfigSource('META_APP_ID') === 'env' || commConfigSource('META_APP_ID') === 'file') {
                    adminRespond(422, ['error' => 'The app ID is set in the server configuration file; change it there.']);
                }
                if (!preg_match('/^\d{5,25}$/', $appId)) {
                    adminRespond(422, ['error' => 'The App ID is a number (usually 15–16 digits) shown at the top of your app in developers.facebook.com.']);
                }
                if ($secret === '') {
                    $secret = (string)commConfig('META_APP_SECRET'); // keep the saved secret
                }
                if (!preg_match('/^[A-Za-z0-9]{20,64}$/', $secret)) {
                    adminRespond(422, ['error' => 'Paste the App Secret from App settings → Basic (click "Show"). It is a 32-character code.']);
                }
                $check = $graph->request('GET', $appId, ['fields' => 'id,name', 'access_token' => $appId . '|' . $secret]);
                if (!$check['ok'] && ($check['error']['kind'] ?? '') !== 'network') {
                    adminRespond(422, ['error' => 'Facebook did not accept this App ID and App Secret. Check that you copied both from the same app (App settings → Basic).']);
                }
                if (!$check['ok']) {
                    $warnings[] = 'Could not reach Facebook to verify the app right now; the details were saved and will be checked when you connect.';
                }
                commSaveSetting('cfg_meta_app_id', $appId, $userId);
                commSaveSetting('cfg_meta_app_secret', commEncrypt($secret), $userId);
                $messages[] = $check['ok'] ? 'Facebook app "' . ($check['data']['name'] ?? $appId) . '" verified and saved.' : 'Facebook app details saved.';
                commAudit('meta_app_credentials_saved', ['app_id' => $appId, 'verified' => $check['ok']]);
            }

            $url = rtrim(trim((string)($input['base_url'] ?? '')), '/');
            if ($url !== '') {
                if (in_array(commConfigSource('APP_BASE_URL'), ['env', 'file'], true)) {
                    adminRespond(422, ['error' => 'The public address is set in the server configuration file; change it there.']);
                }
                $host = (string)parse_url($url, PHP_URL_HOST);
                if (strpos($url, 'https://') !== 0 || !filter_var($url, FILTER_VALIDATE_URL) || $host === '' || preg_match('/(^localhost$|\.test$|\.local$|^127\.|^10\.|^192\.168\.)/i', $host)) {
                    adminRespond(422, ['error' => 'Enter a public address that starts with https:// (for example https://pos.yourshop.co.zw). Local addresses such as .test or 192.168… cannot be reached by Facebook.']);
                }
                // Make the same request Facebook makes when you add the webhook, to prove the address reaches this POS.
                $challenge = (string)random_int(100000, 999999);
                $probe = (new MetaGraphClient())->download($url . '/webhooks/meta.php?' . http_build_query([
                    'hub_mode' => 'subscribe', 'hub_verify_token' => (string)commConfig('META_WEBHOOK_VERIFY_TOKEN'), 'hub_challenge' => $challenge,
                ]), null, 4096);
                $reachable = $probe['ok'] && trim((string)$probe['body']) === $challenge;
                if (!$reachable) {
                    $warnings[] = 'Saved, but this address did not reach this POS (' . ($probe['error'] ?? 'unexpected response') . '). Make sure the site or tunnel is running and points to this computer.';
                }
                commSaveSetting('cfg_app_base_url', $url, $userId);
                $messages[] = $reachable ? 'Public address saved and confirmed — Facebook will be able to reach the POS.' : 'Public address saved.';
                commAudit('public_address_saved', ['url' => $url, 'reachable' => $reachable]);
                // Connected accounts keep receiving messages: point Meta's delivery at the new address.
                if ($reachable) {
                    foreach (array_keys(COMM_WEBHOOK_OBJECTS) as $platform) {
                        if ($repo->activeAccount($platform)) {
                            $delivery = $manager->ensureMessageDelivery($platform);
                            if ($delivery['ok'] !== true) {
                                $warnings[] = ($platform === 'facebook' ? 'Facebook' : 'WhatsApp') . ': ' . $delivery['message'];
                            } elseif ($delivery['changed']) {
                                $messages[] = $delivery['message'];
                            }
                        }
                    }
                }
            }

            // Facebook Login for Business configuration ID (Business-type apps). Empty string clears it.
            if (array_key_exists('login_config_id', $input)) {
                if (in_array(commConfigSource('META_LOGIN_CONFIG_ID'), ['env', 'file'], true)) {
                    // Set in the server configuration file; leave it alone.
                } else {
                    $configId = trim((string)$input['login_config_id']);
                    $current = (string)commConfig('META_LOGIN_CONFIG_ID');
                    if ($configId !== '' && !preg_match('/^\d{5,25}$/', $configId)) {
                        adminRespond(422, ['error' => 'The Login configuration ID is a number. Copy it from Facebook Login for Business → Configurations in your app.']);
                    }
                    if ($configId !== $current) {
                        commSaveSetting('cfg_meta_login_config_id', $configId === '' ? null : $configId, $userId);
                        $messages[] = $configId === '' ? 'Login configuration ID removed.' : 'Login configuration ID saved.';
                        commAudit('login_config_saved', ['set' => $configId !== '']);
                    }
                }
            }

            $openai = trim((string)($input['openai_key'] ?? ''));
            if ($openai !== '') {
                if (!preg_match('/^sk-[A-Za-z0-9_\-]{20,200}$/', $openai)) {
                    adminRespond(422, ['error' => 'An OpenAI key starts with "sk-". Copy it from platform.openai.com → API keys.']);
                }
                commSaveSetting('cfg_openai_api_key', commEncrypt($openai), $userId);
                $messages[] = 'OpenAI key saved — the AI assistant will now use natural conversational replies.';
                commAudit('openai_key_saved', []);
            }
            if (!empty($input['clear_openai_key'])) {
                commSaveSetting('cfg_openai_api_key', null, $userId);
                $messages[] = 'OpenAI key removed.';
            }

            if (!$messages) {
                adminRespond(422, ['error' => 'Nothing to save — fill in at least one field.']);
            }
            logUserActivity('comm_setup_saved', implode(' ', $messages));
            adminRespond(200, ['ok' => true, 'message' => implode(' ', $messages), 'warnings' => $warnings]);
        }

        case 'save_ai_settings': {
            $mode = ($input['ai_autoreply_mode'] ?? '') === 'after_hours' ? 'after_hours' : 'always';
            $start = (string)($input['ai_hours_start'] ?? '08:00');
            $end = (string)($input['ai_hours_end'] ?? '17:00');
            if (!preg_match('/^\d{2}:\d{2}$/', $start) || !preg_match('/^\d{2}:\d{2}$/', $end) || $start >= $end) {
                adminRespond(422, ['error' => 'Enter valid business hours (opening time before closing time).']);
            }
            $days = array_values(array_unique(array_filter(array_map('intval', (array)($input['ai_hours_days'] ?? [])), static fn($d) => $d >= 1 && $d <= 7)));
            if (!$days) {
                adminRespond(422, ['error' => 'Choose at least one business day.']);
            }
            $tz = (string)($input['ai_timezone'] ?? 'Africa/Harare');
            if (!in_array($tz, DateTimeZone::listIdentifiers(), true)) {
                adminRespond(422, ['error' => 'Choose a valid time zone.']);
            }
            $values = [
                'ai_autoreply_enabled' => !empty($input['ai_autoreply_enabled']) ? '1' : '0',
                'ai_webchat_enabled' => !empty($input['ai_webchat_enabled']) ? '1' : '0',
                'ai_autoreply_mode' => $mode,
                'ai_hours_start' => $start,
                'ai_hours_end' => $end,
                'ai_hours_days' => implode(',', $days),
                'ai_timezone' => $tz,
                'ai_assistant_name' => mb_substr(trim((string)($input['ai_assistant_name'] ?? '')), 0, 60) ?: null,
                'ai_max_per_hour' => (string)max(1, min(30, (int)($input['ai_max_per_hour'] ?? 6))),
            ];
            foreach ($values as $key => $value) {
                commSaveSetting($key, $value, $userId);
            }
            commAudit('ai_assistant_settings_updated', $values);
            logUserActivity('comm_ai_settings', 'AI auto-reply ' . ($values['ai_autoreply_enabled'] === '1' ? 'ON' : 'OFF') . ', web chat ' . ($values['ai_webchat_enabled'] === '1' ? 'ON' : 'OFF'));
            adminRespond(200, ['ok' => true, 'message' => 'AI assistant settings saved.']);
        }

        case 'set_staff_access': {
            $targetId = (int)($input['user_id'] ?? 0);
            $level = (string)($input['level'] ?? 'none');
            if (!in_array($level, ['none', 'view', 'reply'], true)) {
                adminRespond(422, ['error' => 'Invalid access level.']);
            }
            $stmt = $repo->db()->prepare('SELECT id, username, role FROM users WHERE id = ?');
            $stmt->execute([$targetId]);
            $target = $stmt->fetch();
            if (!$target || in_array($target['role'], ['admin', 'manager'], true)) {
                adminRespond(422, ['error' => 'Administrators and managers already have access by role.']);
            }
            $db = $repo->db();
            $db->prepare("DELETE FROM user_permissions WHERE user_id = ? AND permission IN ('comm_view','comm_reply')")->execute([$targetId]);
            if ($level !== 'none') {
                $db->prepare('INSERT INTO user_permissions (user_id, permission, granted_by) VALUES (?, ?, ?)')
                    ->execute([$targetId, $level === 'reply' ? 'comm_reply' : 'comm_view', $userId]);
            }
            commAudit('staff_access_changed', ['user_id' => $targetId, 'level' => $level]);
            logUserActivity('comm_access_changed', "Communication access for {$target['username']} set to $level");
            adminRespond(200, ['ok' => true, 'message' => "Access for {$target['username']} set to $level."]);
        }

        case 'retry_failed': {
            $events = $repo->db()->query("SELECT id, payload FROM comm_webhook_events WHERE status = 'failed' ORDER BY id LIMIT 50")->fetchAll();
            $done = 0;
            $failed = 0;
            foreach ($events as $event) {
                $payload = json_decode($event['payload'], true);
                $status = is_array($payload) ? commProcessStoredWebhook((int)$event['id'], $payload) : 'failed';
                $status === 'failed' ? $failed++ : $done++;
            }
            commAudit('webhook_retry', ['processed' => $done, 'failed' => $failed]);
            adminRespond(200, ['ok' => true, 'message' => "$done event(s) processed, $failed still failing."]);
        }

        default:
            adminRespond(400, ['error' => 'Unknown action.']);
    }
} catch (PDOException $e) {
    error_log('Communication admin database error (' . $action . '): ' . $e->getMessage());
    adminRespond(500, ['error' => 'A database error occurred. Check that the Communication Centre migration has been run.']);
} catch (RuntimeException $e) {
    adminRespond(422, ['error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('Communication admin error (' . $action . '): ' . $e->getMessage());
    adminRespond(500, ['error' => 'Something went wrong. The error was logged.']);
}
