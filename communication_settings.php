<?php
require_once __DIR__ . '/config/session.php';
require_once __DIR__ . '/includes/communication/accounts.php';
require_once __DIR__ . '/includes/communication/auto_responder.php';
require_once __DIR__ . '/ai/openai_synthesis.php';
commRequirePage('manage');

$page_title = 'Communication Settings — Classic POS';
$extra_css = ['css/communication.css?v=' . filemtime(__DIR__ . '/css/communication.css')];

$flash = $_SESSION['comm_flash'] ?? null;
unset($_SESSION['comm_flash']);
$pendingPages = $_SESSION['comm_fb_pages'] ?? [];

$tablesReady = true;
$repo = null;
$accounts = [];
$failedEvents = 0;
$recentFailures = [];
$staff = [];
$templates = [];
$lastInbound = ['facebook' => null, 'whatsapp' => null];
$aiStats = ['replies' => 0, 'handovers' => 0, 'webchats' => 0];
try {
    $repo = new CommRepository();
    $db = $repo->db();
    $accounts = $repo->accounts();
    $failedEvents = (int)$db->query("SELECT COUNT(*) FROM comm_webhook_events WHERE status = 'failed'")->fetchColumn();
    $recentFailures = $db->query("SELECT id, error, received_at FROM comm_webhook_events WHERE status = 'failed' ORDER BY id DESC LIMIT 3")->fetchAll();
    foreach ($db->query('SELECT platform, MAX(last_inbound_at) AS last_in FROM comm_conversations GROUP BY platform') as $row) {
        $lastInbound[$row['platform']] = $row['last_in'];
    }
    $staff = $db->query("SELECT u.id, u.username, u.role, u.status,
            MAX(p.permission = 'comm_reply') AS can_reply, MAX(p.permission = 'comm_view') AS can_view
        FROM users u LEFT JOIN user_permissions p ON p.user_id = u.id AND p.permission IN ('comm_view','comm_reply')
        WHERE u.role IN ('cashier','viewer') AND (u.status IS NULL OR u.status = 'active') GROUP BY u.id, u.username, u.role, u.status ORDER BY u.username")->fetchAll();
    $aiStats['replies'] = (int)$db->query("SELECT COUNT(*) FROM comm_messages WHERE source = 'ai_auto' AND created_at > NOW() - INTERVAL 7 DAY")->fetchColumn();
    $aiStats['handovers'] = (int)$db->query("SELECT COUNT(*) FROM comm_audit_log WHERE action = 'ai_handover' AND created_at > NOW() - INTERVAL 7 DAY")->fetchColumn();
    try {
        $aiStats['webchats'] = (int)$db->query('SELECT COUNT(DISTINCT session_id) FROM comm_webchat_messages WHERE created_at > NOW() - INTERVAL 7 DAY')->fetchColumn();
    } catch (Throwable $ex) {
        // AI assistant migration not run yet.
    }
} catch (PDOException $e) {
    $tablesReady = false;
}

$e = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

// ── Setup prerequisites (Meta app + public address) ────────────────────────
$config = commConfigStatus();
$appIdSource = commConfigSource('META_APP_ID');
$urlSource = commConfigSource('APP_BASE_URL');
$openaiSource = commConfigSource('OPENAI_API_KEY');
$setupApp = $config['meta_app_id'] && $config['meta_app_secret'];
$setupUrl = $config['app_base_url'] && $config['app_base_url_https'];
$technical = [
    'Webhook verify token' => $config['webhook_verify_token'],
    'Token encryption key' => $config['encryption_key'],
    'PHP cURL and sodium extensions' => $config['curl'] && $config['sodium'],
    'Private media folder is writable' => $config['storage_writable'],
];
$technicalFailing = array_keys(array_filter($technical, static fn($ok) => !$ok));
$setupReady = $setupApp && $setupUrl && !$technicalFailing;
$appFormEditable = !in_array($appIdSource, ['env', 'file'], true);
$urlFormEditable = !in_array($urlSource, ['env', 'file'], true);
$publicUrl = $setupUrl ? rtrim((string)commConfig('APP_BASE_URL'), '/') : '';
$publicHost = $publicUrl !== '' ? (string)parse_url($publicUrl, PHP_URL_HOST) : '';
// Behind the tunnel the Host header is rewritten to the local site name, so also look at X-Forwarded-Host.
$onPublicHost = $publicHost !== '' && in_array(strtolower($publicHost), commRequestHosts(), true);
$continueFacebook = ($_GET['connect'] ?? '') === 'facebook';
$redirectUri = CommAccountManager::oauthRedirectUri();
$webhookUrl = commWebhookCallbackUrl();
$verifyToken = (string)commConfig('META_WEBHOOK_VERIFY_TOKEN');
$appId = (string)commConfig('META_APP_ID');
$loginConfigId = (string)commConfig('META_LOGIN_CONFIG_ID');
$loginConfigEditable = !in_array(commConfigSource('META_LOGIN_CONFIG_ID'), ['env', 'file'], true);
// Facebook also needs the Login configuration ID (step 3); WhatsApp only needs steps 1–2.
$fbLoginReady = $loginConfigId !== '';
$setupComplete = $setupReady && $fbLoginReady;
$setupStepsDone = (int)$setupApp + (int)$setupUrl + (int)$fbLoginReady;
$fbLoginNote = 'Facebook needs your Login configuration ID (step 3) before it will let you log in. Without it, Facebook shows a “Feature unavailable” page instead.';
$openSetupOnLoad = ($_GET['setup'] ?? '') === 'facebook' && !$fbLoginReady;

// ── Connection states (one vocabulary everywhere) ──────────────────────────
$fb = commConnectionState('facebook', $accounts);
$wa = commConnectionState('whatsapp', $accounts);
$fbAcc = in_array($fb['key'], ['connected', 'attention'], true) ? $fb['account'] : null;
$waAcc = in_array($wa['key'], ['connected', 'attention'], true) ? $wa['account'] : null;
$fbSettings = $fbAcc ? (json_decode((string)$fbAcc['settings'], true) ?: []) : [];
$fbScopes = ($fbAcc && $fbAcc['token_scopes']) ? array_map('trim', explode(',', $fbAcc['token_scopes'])) : null;
$fbDelivery = commDeliveryState('facebook');
$waDelivery = commDeliveryState('whatsapp');
if ($waAcc && $tablesReady) {
    $stmt = $repo->db()->prepare("SELECT name, language, category, status FROM comm_wa_templates WHERE account_id = ? AND status <> 'DELETED' ORDER BY status = 'APPROVED' DESC, name");
    $stmt->execute([$waAcc['id']]);
    $templates = $stmt->fetchAll();
}
$approvedTemplates = count(array_filter($templates, static fn($t) => $t['status'] === 'APPROVED'));

$ai = CommAutoResponder::settings();
$aiStatus = openAiStatus();
$csrf = generateCSRFToken();
$fbConnectHref = 'communication_facebook_connect.php?start=1&csrf=' . rawurlencode($csrf);
$fbPublicHref = $publicUrl . '/communication_settings.php?connect=facebook#facebook';

/** A stored server time, shown in the viewer's local time by the page script. */
function csTime(?string $value, string $fallback = '—'): string
{
    if (!$value) {
        return htmlspecialchars($fallback);
    }
    $ts = strtotime($value);
    return '<time class="cs-local" datetime="' . htmlspecialchars(date('c', $ts)) . '">' . htmlspecialchars(date('j M Y, H:i', $ts)) . '</time>';
}

/** Message delivery summary for a platform: [label, css class, explanation]. */
function csDelivery(?array $state, string $platform = 'facebook'): array
{
    if (!$state) {
        return ['Not checked yet', 'muted', 'Use Check connection to check it.'];
    }
    if ($state['active'] === true) {
        return ['On', 'ok', 'Meta sends new messages to this POS.'];
    }
    if ($state['active'] === false) {
        return ['Off', 'bad', (string)$state['message']];
    }
    return [$platform === 'whatsapp' ? 'Not confirmed yet' : 'Could not check', 'muted', (string)$state['message']];
}

/** Connect / Reconnect button for Facebook: always leads to the real next step. */
$fbConnectButton = static function (string $label, string $style) use ($setupReady, $fbLoginReady, $fbLoginNote, $onPublicHost, $fbConnectHref, $fbPublicHref, $e): string {
    if (!$setupReady) {
        return '<button type="button" class="btn ' . $style . ' ci-btn" data-bs-toggle="modal" data-bs-target="#setupModal" data-setup-note="facebook"><i class="bi bi-facebook" aria-hidden="true"></i> ' . $e($label) . '</button>';
    }
    if (!$fbLoginReady) {
        // Never send anyone to Facebook's "Feature unavailable" page: open step 3 here instead.
        return '<button type="button" class="btn ' . $style . ' ci-btn" data-bs-toggle="modal" data-bs-target="#setupModal" data-setup-note="facebook"'
            . ' data-setup-note-text="' . $e($fbLoginNote) . '" data-setup-focus="login_config_id"><i class="bi bi-facebook" aria-hidden="true"></i> ' . $e($label) . '</button>';
    }
    if (!$onPublicHost) {
        return '<a class="btn ' . $style . ' ci-btn" href="' . $e($fbPublicHref) . '"><i class="bi bi-box-arrow-up-right" aria-hidden="true"></i> ' . $e($label) . '</a>';
    }
    return '<a class="btn ' . $style . ' ci-btn" href="' . $e($fbConnectHref) . '"><i class="bi bi-facebook" aria-hidden="true"></i> ' . $e($label) . '</a>';
};
[$fbDeliveryLabel, $fbDeliveryClass, $fbDeliveryText] = csDelivery($fbDelivery);
[$waDeliveryLabel, $waDeliveryClass, $waDeliveryText] = csDelivery($waDelivery, 'whatsapp');
/** Callback URL + verify token copy boxes for setting a webhook by hand (WhatsApp is configured in Meta's dashboard). */
$csWebhookBoxes = static function (string $prefix) use ($webhookUrl, $verifyToken, $e): string {
    return '<label class="form-label small mt-2" for="' . $prefix . 'Callback">Callback URL</label>'
        . '<div class="cs-copy"><input class="form-control form-control-sm" id="' . $prefix . 'Callback" readonly value="' . $e($webhookUrl) . '"><button class="btn btn-outline-secondary btn-sm" type="button" data-copy="' . $prefix . 'Callback">Copy</button></div>'
        . '<label class="form-label small mt-2" for="' . $prefix . 'Verify">Verify token</label>'
        . '<div class="cs-copy"><input class="form-control form-control-sm" id="' . $prefix . 'Verify" readonly value="' . $e($verifyToken) . '"><button class="btn btn-outline-secondary btn-sm" type="button" data-copy="' . $prefix . 'Verify">Copy</button></div>';
};
$fbDeliveryProblem = $fbAcc && $fbDelivery && $fbDelivery['active'] === false;
$waDeliveryProblem = $waAcc && $waDelivery && $waDelivery['active'] === false;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php include __DIR__ . '/includes/head.php'; ?>
</head>
<body>
    <?php include __DIR__ . '/includes/navbar.php'; ?>
    <div class="container-fluid">
        <div class="sidebar-overlay"></div>
        <?php include __DIR__ . '/includes/sidebar.php'; ?>
        <main id="mainContent" class="cs-page">
            <header class="cs-head">
                <div>
                    <h1><i class="bi bi-plug" aria-hidden="true"></i> Communication Settings</h1>
                    <p>Connect Facebook and WhatsApp, and choose how customers get replies.</p>
                </div>
                <div class="cs-head-actions">
                    <a class="btn btn-outline-secondary btn-sm" href="communication_centre.php"><i class="bi bi-chat-dots" aria-hidden="true"></i> Communication Centre</a>
                    <a class="btn btn-outline-secondary btn-sm" href="communication_centre.php?section=activity"><i class="bi bi-clock-history" aria-hidden="true"></i> Activity</a>
                </div>
            </header>

            <div id="csStatus" class="alert" role="status" hidden></div>
            <?php if ($flash): ?>
                <div class="alert alert-<?php echo $e($flash['type']); ?> alert-dismissible fade show" role="status">
                    <?php echo $e($flash['message']); ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                </div>
            <?php endif; ?>
            <?php if (!$tablesReady): ?>
                <div class="alert alert-danger">Database tables are missing. Back up the database, then run <code>php database/migrations/20261113_communication_centre.php</code> from the project folder.</div>
            <?php endif; ?>

            <nav class="cs-tabs" role="tablist" aria-label="Settings sections">
                <button class="cs-tab active" id="tab-connections" data-bs-toggle="tab" data-bs-target="#pane-connections" data-hash="connections" type="button" role="tab" aria-controls="pane-connections" aria-selected="true"><i class="bi bi-plug" aria-hidden="true"></i> Connections</button>
                <button class="cs-tab" id="tab-replies" data-bs-toggle="tab" data-bs-target="#pane-replies" data-hash="replies" type="button" role="tab" aria-controls="pane-replies" aria-selected="false"><i class="bi bi-stars" aria-hidden="true"></i> Automatic replies</button>
                <button class="cs-tab" id="tab-business" data-bs-toggle="tab" data-bs-target="#pane-business" data-hash="business" type="button" role="tab" aria-controls="pane-business" aria-selected="false"><i class="bi bi-shop" aria-hidden="true"></i> Business details</button>
                <button class="cs-tab" id="tab-staff" data-bs-toggle="tab" data-bs-target="#pane-staff" data-hash="staff" type="button" role="tab" aria-controls="pane-staff" aria-selected="false"><i class="bi bi-people" aria-hidden="true"></i> Staff access</button>
            </nav>

            <div class="tab-content">
                <!-- ═════════════════════════════ CONNECTIONS ═════════════════════════════ -->
                <section class="tab-pane fade show active" id="pane-connections" role="tabpanel" aria-labelledby="tab-connections" tabindex="0">

                    <!-- Meta app setup: needed once, before connecting -->
                    <div class="cs-setup <?php echo $setupComplete ? 'is-ready' : 'is-pending'; ?>" id="setup">
                        <span class="cs-setup-icon"><i class="bi <?php echo $setupComplete ? 'bi-check-circle-fill' : 'bi-gear'; ?>" aria-hidden="true"></i></span>
                        <div class="cs-setup-text">
                            <strong>Meta app setup</strong>
                            <?php if ($setupComplete): ?>
                                <span>Ready · App ID <?php echo $e($appId); ?> · Public address <?php echo $e($publicHost); ?></span>
                            <?php elseif ($setupReady): ?>
                                <span><?php echo $setupStepsDone; ?> of 3 steps done · WhatsApp can connect now · Facebook still needs the <strong>Login configuration ID</strong> (step 3).</span>
                            <?php else: ?>
                                <span><?php echo $setupStepsDone; ?> of 3 steps done. Finish it before connecting Facebook or WhatsApp.</span>
                            <?php endif; ?>
                        </div>
                        <button type="button" class="btn btn-sm <?php echo $setupComplete ? 'btn-outline-secondary' : 'btn-primary'; ?> ci-btn" data-bs-toggle="modal" data-bs-target="#setupModal"<?php if ($setupReady && !$fbLoginReady): ?> data-setup-note="facebook" data-setup-note-text="<?php echo $e($fbLoginNote); ?>" data-setup-focus="login_config_id"<?php endif; ?>>
                            <i class="bi bi-<?php echo $setupComplete ? 'pencil' : 'arrow-right-circle'; ?>" aria-hidden="true"></i> <?php echo $setupComplete ? 'Edit setup' : 'Finish setup'; ?>
                        </button>
                    </div>
                    <?php if ($technicalFailing): ?>
                        <div class="alert alert-danger small"><strong>Technical problem:</strong> <?php echo $e(implode(', ', $technicalFailing)); ?>. Please contact your technical support.</div>
                    <?php endif; ?>

                    <?php if ($failedEvents > 0): ?>
                        <div class="alert alert-warning d-flex flex-wrap align-items-center gap-2" role="alert">
                            <i class="bi bi-exclamation-triangle" aria-hidden="true"></i>
                            <span><?php echo $failedEvents; ?> incoming message<?php echo $failedEvents === 1 ? '' : 's'; ?> could not be processed<?php echo $recentFailures ? ' (latest: ' . $e(mb_substr((string)$recentFailures[0]['error'], 0, 120)) . ')' : ''; ?>.</span>
                            <button class="btn btn-sm btn-outline-dark ms-auto ci-btn" type="button" data-action="retry_failed"><i class="bi bi-arrow-repeat" aria-hidden="true"></i> Retry</button>
                        </div>
                    <?php endif; ?>

                    <div class="cs-integrations">
                        <!-- ─────────────── Facebook ─────────────── -->
                        <article class="ci-card ci-<?php echo $fb['key']; ?>" id="facebook" aria-labelledby="fbTitle">
                            <div class="ci-head">
                                <span class="ci-logo ci-logo-fb"><i class="bi bi-facebook" aria-hidden="true"></i></span>
                                <div class="ci-title">
                                    <h2 id="fbTitle">Facebook</h2>
                                    <p>Page messages and comments</p>
                                </div>
                                <?php echo commStatusPill($fb); ?>
                            </div>

                            <?php if ($pendingPages): ?>
                                <div class="ci-choose" role="group" aria-label="Choose a Page">
                                    <div class="fw-semibold mb-2"><i class="bi bi-hand-index" aria-hidden="true"></i> Choose the Page to connect</div>
                                    <?php foreach ($pendingPages as $p): ?>
                                        <div class="ci-choose-row">
                                            <span><strong><?php echo $e($p['name']); ?></strong> <span class="text-muted small"><?php echo $e($p['category']); ?></span></span>
                                            <?php if (!$p['can_message']): ?><span class="badge text-bg-warning">You can't send messages for this Page</span><?php endif; ?>
                                            <button class="btn btn-sm btn-primary ci-btn ms-auto" type="button" data-action="fb_select_page" data-page-id="<?php echo $e($p['id']); ?>"><i class="bi bi-link-45deg" aria-hidden="true"></i> Connect this Page</button>
                                        </div>
                                    <?php endforeach; ?>
                                    <button class="btn btn-sm btn-link px-0" type="button" data-action="fb_cancel_select">Cancel</button>
                                </div>
                            <?php endif; ?>

                            <div class="ci-body">
                                <?php if ($fbAcc): ?>
                                    <dl class="ci-facts">
                                        <div><dt>Page</dt><dd><?php echo $e($fbAcc['name'] ?: 'Facebook Page'); ?> <a class="ci-ext" href="https://www.facebook.com/<?php echo rawurlencode((string)$fbAcc['external_id']); ?>" target="_blank" rel="noopener noreferrer">View<span class="visually-hidden"> the Page on Facebook</span> <i class="bi bi-box-arrow-up-right" aria-hidden="true"></i></a></dd></div>
                                        <div><dt>Connected since</dt><dd><?php echo csTime($fbAcc['connected_at']); ?></dd></div>
                                        <div><dt>Last message</dt><dd><?php echo csTime($lastInbound['facebook'], 'None yet'); ?></dd></div>
                                        <div><dt>Message delivery</dt><dd><span class="ci-dot ci-dot-<?php echo $fbDeliveryClass; ?>"></span><?php echo $e($fbDeliveryLabel); ?></dd></div>
                                    </dl>
                                    <?php if ($fb['key'] === 'attention'): ?>
                                        <div class="ci-alert" role="alert"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> <span><?php echo $e($fb['reason']); ?></span></div>
                                    <?php endif; ?>
                                <?php elseif ($fb['key'] === 'disconnected'): ?>
                                    <p class="ci-text">Disconnected <?php echo csTime($fb['account']['disconnected_at'], ''); ?> from <strong><?php echo $e($fb['account']['name'] ?: 'your Page'); ?></strong>. Conversation history is kept. Reconnect to receive messages again.</p>
                                <?php else: ?>
                                    <?php if ($setupReady && !$fbLoginReady): ?>
                                        <div class="ci-callout ci-callout-step" role="status"><i class="bi bi-1-circle-fill" aria-hidden="true"></i> <span><strong>One step left:</strong> Facebook needs your <strong>Login configuration ID</strong> before it will let you log in. Click <strong>Connect Facebook</strong> below to add it.</span></div>
                                    <?php elseif ($continueFacebook && $onPublicHost && $setupReady): ?>
                                        <div class="ci-callout" role="status"><i class="bi bi-arrow-down-circle-fill" aria-hidden="true"></i> <span>You're on the POS public address now. Click <strong>Connect Facebook</strong> below to log in with Facebook.</span></div>
                                    <?php endif; ?>
                                    <ul class="ci-points">
                                        <li><i class="bi bi-chat-dots" aria-hidden="true"></i> Reply to Messenger chats from the POS</li>
                                        <li><i class="bi bi-chat-left-text" aria-hidden="true"></i> Answer comments on your Page posts</li>
                                        <li><i class="bi bi-megaphone" aria-hidden="true"></i> Post product adverts to your Page</li>
                                    </ul>
                                <?php endif; ?>
                            </div>

                            <div class="ci-actions">
                                <?php if ($fb['key'] === 'connected'): ?>
                                    <button type="button" class="btn btn-sm btn-outline-primary ci-btn" data-bs-toggle="modal" data-bs-target="#fbManageModal"><i class="bi bi-sliders" aria-hidden="true"></i> Manage</button>
                                    <button type="button" class="btn btn-sm btn-outline-secondary ci-btn" data-action="check" data-account="<?php echo (int)$fbAcc['id']; ?>"><i class="bi bi-arrow-repeat" aria-hidden="true"></i> Check connection</button>
                                    <?php echo $fbConnectButton('Reconnect', 'btn-sm btn-outline-secondary'); ?>
                                    <button type="button" class="btn btn-sm btn-outline-danger ci-btn" data-action="disconnect" data-account="<?php echo (int)$fbAcc['id']; ?>" data-confirm-title="Disconnect Facebook?" data-confirm="Messages from your Page will stop arriving and replies can't be sent. Conversation history is kept, and you can reconnect at any time."><i class="bi bi-x-circle" aria-hidden="true"></i> Disconnect</button>
                                <?php elseif ($fb['key'] === 'attention'): ?>
                                    <?php if ($fbDeliveryProblem && !empty($fbDelivery['conflict_url'])): ?>
                                        <button type="button" class="btn btn-sm btn-primary ci-btn" data-action="fix_delivery" data-platform="facebook" data-replace="1" data-confirm-title="Send Facebook messages to this POS?" data-confirm="Your Facebook app currently sends Page messages to <?php echo $e($fbDelivery['conflict_url']); ?>. This changes it to this POS. Anything relying on the old address will stop receiving them."><i class="bi bi-arrow-left-right" aria-hidden="true"></i> Send messages to this POS</button>
                                    <?php elseif ($fbDeliveryProblem): ?>
                                        <button type="button" class="btn btn-sm btn-primary ci-btn" data-action="fix_delivery" data-platform="facebook"><i class="bi bi-wrench-adjustable" aria-hidden="true"></i> Fix message delivery</button>
                                    <?php else: ?>
                                        <?php echo $fbConnectButton('Reconnect', 'btn-sm btn-primary'); ?>
                                    <?php endif; ?>
                                    <button type="button" class="btn btn-sm btn-outline-secondary ci-btn" data-action="check" data-account="<?php echo (int)$fbAcc['id']; ?>"><i class="bi bi-arrow-repeat" aria-hidden="true"></i> Check again</button>
                                    <button type="button" class="btn btn-sm btn-outline-primary ci-btn" data-bs-toggle="modal" data-bs-target="#fbManageModal"><i class="bi bi-sliders" aria-hidden="true"></i> Manage</button>
                                    <button type="button" class="btn btn-sm btn-outline-danger ci-btn" data-action="disconnect" data-account="<?php echo (int)$fbAcc['id']; ?>" data-confirm-title="Disconnect Facebook?" data-confirm="Messages from your Page will stop arriving and replies can't be sent. Conversation history is kept, and you can reconnect at any time."><i class="bi bi-x-circle" aria-hidden="true"></i> Disconnect</button>
                                <?php else: ?>
                                    <?php echo $fbConnectButton($fb['key'] === 'disconnected' ? 'Reconnect Facebook' : 'Connect Facebook', 'btn-sm btn-primary'); ?>
                                    <button type="button" class="btn btn-sm btn-outline-secondary ci-btn" data-bs-toggle="modal" data-bs-target="#fbManageModal"><i class="bi bi-sliders" aria-hidden="true"></i> Other ways to connect</button>
                                <?php endif; ?>
                            </div>
                            <?php if ($setupReady && $fbLoginReady && !$onPublicHost && $fb['key'] !== 'connected' && $fb['key'] !== 'attention'): ?>
                                <p class="ci-note"><i class="bi bi-info-circle" aria-hidden="true"></i> Facebook sends you back to the POS public address (<?php echo $e($publicHost); ?>) after you log in, so the button opens the POS there first. Sign in, then click Connect Facebook again.</p>
                            <?php elseif ($setupReady && $fb['key'] === 'not_connected'): ?>
                                <details class="ci-note">
                                    <summary>First time? Check your Facebook app settings</summary>
                                    <p class="mb-1">In your app at developers.facebook.com open <strong>Facebook Login → Settings</strong> and add this under <strong>Valid OAuth Redirect URIs</strong>:</p>
                                    <div class="cs-copy"><input class="form-control form-control-sm" id="redirectUriCard" readonly value="<?php echo $e($redirectUri); ?>" aria-label="Valid OAuth Redirect URI"><button class="btn btn-outline-secondary btn-sm" type="button" data-copy="redirectUriCard">Copy</button></div>
                                    <?php if ($loginConfigId === ''): ?>
                                        <p class="mt-2 mb-0">If your app type is <strong>Business</strong>, Facebook also needs a <strong>Login configuration ID</strong>. <button type="button" class="btn btn-link btn-sm p-0 align-baseline" data-bs-toggle="modal" data-bs-target="#setupModal">Add it in Meta app setup</button>.</p>
                                    <?php endif; ?>
                                </details>
                            <?php endif; ?>
                        </article>

                        <!-- ─────────────── WhatsApp ─────────────── -->
                        <article class="ci-card ci-<?php echo $wa['key']; ?>" id="whatsapp" aria-labelledby="waTitle">
                            <div class="ci-head">
                                <span class="ci-logo ci-logo-wa"><i class="bi bi-whatsapp" aria-hidden="true"></i></span>
                                <div class="ci-title">
                                    <h2 id="waTitle">WhatsApp Business</h2>
                                    <p>Customer chats on your business number</p>
                                </div>
                                <?php echo commStatusPill($wa); ?>
                            </div>

                            <div class="ci-body">
                                <?php if ($waAcc): ?>
                                    <dl class="ci-facts">
                                        <div><dt>Number</dt><dd><?php echo $e(trim(($waAcc['display_phone'] ?? '') . ($waAcc['name'] ? ' · ' . $waAcc['name'] : '')) ?: 'WhatsApp number'); ?></dd></div>
                                        <div><dt>Connected since</dt><dd><?php echo csTime($waAcc['connected_at']); ?></dd></div>
                                        <div><dt>Last message</dt><dd><?php echo csTime($lastInbound['whatsapp'], 'None yet'); ?></dd></div>
                                        <div><dt>Message delivery</dt><dd><span class="ci-dot ci-dot-<?php echo $waDeliveryClass; ?>"></span><?php echo $e($waDeliveryLabel); ?></dd></div>
                                        <div><dt>Approved templates</dt><dd><?php echo $approvedTemplates; ?></dd></div>
                                    </dl>
                                    <?php if ($wa['key'] === 'attention'): ?>
                                        <div class="ci-alert" role="alert"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> <span><?php echo $e($wa['reason']); ?></span></div>
                                    <?php endif; ?>
                                <?php elseif ($wa['key'] === 'disconnected'): ?>
                                    <p class="ci-text">Disconnected <?php echo csTime($wa['account']['disconnected_at'], ''); ?> from <strong><?php echo $e(trim(($wa['account']['display_phone'] ?? '') . ' ' . ($wa['account']['name'] ?? '')) ?: 'your number'); ?></strong>. Conversation history is kept. Reconnect to receive messages again.</p>
                                <?php else: ?>
                                    <ul class="ci-points">
                                        <li><i class="bi bi-chat-dots" aria-hidden="true"></i> Reply to WhatsApp chats from the POS</li>
                                        <li><i class="bi bi-image" aria-hidden="true"></i> Send product photos and prices</li>
                                        <li><i class="bi bi-card-text" aria-hidden="true"></i> Use approved templates after 24 hours</li>
                                    </ul>
                                <?php endif; ?>
                            </div>

                            <div class="ci-actions">
                                <?php if ($wa['key'] === 'connected'): ?>
                                    <button type="button" class="btn btn-sm btn-outline-primary ci-btn" data-bs-toggle="modal" data-bs-target="#waManageModal"><i class="bi bi-sliders" aria-hidden="true"></i> Manage</button>
                                    <button type="button" class="btn btn-sm btn-outline-secondary ci-btn" data-action="check" data-account="<?php echo (int)$waAcc['id']; ?>"><i class="bi bi-arrow-repeat" aria-hidden="true"></i> Check connection</button>
                                    <button type="button" class="btn btn-sm btn-outline-secondary ci-btn" data-bs-toggle="modal" data-bs-target="#waConnectModal"><i class="bi bi-arrow-clockwise" aria-hidden="true"></i> Reconnect</button>
                                    <button type="button" class="btn btn-sm btn-outline-danger ci-btn" data-action="disconnect" data-account="<?php echo (int)$waAcc['id']; ?>" data-confirm-title="Disconnect WhatsApp?" data-confirm="WhatsApp messages will stop arriving and replies can't be sent. Conversation history is kept, and you can reconnect at any time."><i class="bi bi-x-circle" aria-hidden="true"></i> Disconnect</button>
                                <?php elseif ($wa['key'] === 'attention'): ?>
                                    <?php if ($waDeliveryProblem && !empty($waDelivery['conflict_url'])): ?>
                                        <button type="button" class="btn btn-sm btn-primary ci-btn" data-action="fix_delivery" data-platform="whatsapp" data-replace="1" data-confirm-title="Send WhatsApp messages to this POS?" data-confirm="Your Facebook app currently sends WhatsApp messages to <?php echo $e($waDelivery['conflict_url']); ?>. This changes it to this POS. Anything relying on the old address will stop receiving them."><i class="bi bi-arrow-left-right" aria-hidden="true"></i> Send messages to this POS</button>
                                    <?php elseif ($waDeliveryProblem): ?>
                                        <button type="button" class="btn btn-sm btn-primary ci-btn" data-action="fix_delivery" data-platform="whatsapp"><i class="bi bi-wrench-adjustable" aria-hidden="true"></i> Fix message delivery</button>
                                    <?php else: ?>
                                        <button type="button" class="btn btn-sm btn-primary ci-btn" data-bs-toggle="modal" data-bs-target="#waConnectModal"><i class="bi bi-arrow-clockwise" aria-hidden="true"></i> Update connection</button>
                                    <?php endif; ?>
                                    <button type="button" class="btn btn-sm btn-outline-secondary ci-btn" data-action="check" data-account="<?php echo (int)$waAcc['id']; ?>"><i class="bi bi-arrow-repeat" aria-hidden="true"></i> Check again</button>
                                    <button type="button" class="btn btn-sm btn-outline-primary ci-btn" data-bs-toggle="modal" data-bs-target="#waManageModal"><i class="bi bi-sliders" aria-hidden="true"></i> Manage</button>
                                    <button type="button" class="btn btn-sm btn-outline-danger ci-btn" data-action="disconnect" data-account="<?php echo (int)$waAcc['id']; ?>" data-confirm-title="Disconnect WhatsApp?" data-confirm="WhatsApp messages will stop arriving and replies can't be sent. Conversation history is kept, and you can reconnect at any time."><i class="bi bi-x-circle" aria-hidden="true"></i> Disconnect</button>
                                <?php elseif (!$setupApp): ?>
                                    <button type="button" class="btn btn-sm btn-primary ci-btn" data-bs-toggle="modal" data-bs-target="#setupModal" data-setup-note="whatsapp"><i class="bi bi-whatsapp" aria-hidden="true"></i> <?php echo $wa['key'] === 'disconnected' ? 'Reconnect WhatsApp' : 'Connect WhatsApp'; ?></button>
                                <?php else: ?>
                                    <button type="button" class="btn btn-sm btn-primary ci-btn" data-bs-toggle="modal" data-bs-target="#waConnectModal"><i class="bi bi-whatsapp" aria-hidden="true"></i> <?php echo $wa['key'] === 'disconnected' ? 'Reconnect WhatsApp' : 'Connect WhatsApp'; ?></button>
                                <?php endif; ?>
                            </div>
                        </article>
                    </div>
                </section>

                <!-- ═════════════════════════════ AUTOMATIC REPLIES ═════════════════════════════ -->
                <section class="tab-pane fade" id="pane-replies" role="tabpanel" aria-labelledby="tab-replies" tabindex="0">
                    <div class="cs-card">
                        <div class="cs-card-head">
                            <h2><i class="bi bi-stars" aria-hidden="true"></i> AI customer assistant</h2>
                            <span class="ci-status ci-status-<?php echo $ai['enabled'] ? 'connected' : 'not_connected'; ?>">Auto-reply <?php echo $ai['enabled'] ? 'on' : 'off'; ?></span>
                            <span class="ci-status ci-status-<?php echo $ai['webchat_enabled'] ? 'connected' : 'not_connected'; ?>">Website chat <?php echo $ai['webchat_enabled'] ? 'on' : 'off'; ?></span>
                        </div>
                        <p class="cs-muted">Answers WhatsApp and Messenger enquiries using only your live prices, stock and business details. Complaints, payments, orders, quotations and anything uncertain go to staff with a holding message. It stays quiet while staff are replying and never answers public comments.</p>

                        <div class="cs-ai-engine">
                            <strong>Reply engine:</strong>
                            <?php if (!$aiStatus['configured']): ?>
                                Simple automatic replies (prices, stock, greetings, hours). Add an OpenAI key for natural conversation.
                            <?php elseif (!$aiStatus['available']): ?>
                                Simple automatic replies, because OpenAI can't be used right now: <?php echo $e($aiStatus['message']); ?>
                            <?php else: ?>
                                OpenAI (<?php echo $e($aiStatus['model']); ?>)<?php echo $aiStatus['state'] === 'ok' ? ', working' : ''; ?>. Falls back to simple replies if OpenAI is unavailable.
                            <?php endif; ?>
                        </div>

                        <?php if ($openaiSource === 'env' || $openaiSource === 'file'): ?>
                            <p class="cs-muted small mb-3">The OpenAI key is set in the server configuration file.</p>
                        <?php else: ?>
                            <form id="openaiForm" class="row g-2 align-items-end mb-3" autocomplete="off">
                                <div class="col-md-7"><label class="form-label small" for="openai_key">OpenAI API key (optional)</label>
                                    <input class="form-control form-control-sm" id="openai_key" name="openai_key" type="password" placeholder="<?php echo $openaiSource === 'settings' ? 'Saved — paste a new key to replace it' : 'sk-…'; ?>"></div>
                                <div class="col-md-5 d-flex gap-2">
                                    <button class="btn btn-sm btn-primary ci-btn" type="submit"><i class="bi bi-key" aria-hidden="true"></i> Save key</button>
                                    <?php if ($openaiSource === 'settings'): ?><button class="btn btn-sm btn-outline-danger ci-btn" type="button" id="openaiClear" data-confirm-title="Remove the OpenAI key?" data-confirm="The assistant will go back to simple automatic replies.">Remove key</button><?php endif; ?>
                                </div>
                                <div class="col-12 small text-muted">From <a href="https://platform.openai.com/api-keys" target="_blank" rel="noopener noreferrer">platform.openai.com → API keys</a> (needs a payment method). Stored encrypted and never shown again.</div>
                            </form>
                        <?php endif; ?>

                        <div class="cs-stats"><span><b><?php echo $aiStats['replies']; ?></b> automatic replies</span><span><b><?php echo $aiStats['handovers']; ?></b> handovers to staff</span><span><b><?php echo $aiStats['webchats']; ?></b> website chats</span><span class="text-muted">last 7 days</span></div>

                        <form id="aiForm" class="row g-3">
                            <div class="col-md-6">
                                <div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="ai_autoreply_enabled" name="ai_autoreply_enabled" value="1" <?php echo $ai['enabled'] ? 'checked' : ''; ?>>
                                    <label class="form-check-label fw-semibold" for="ai_autoreply_enabled">Answer WhatsApp &amp; Messenger enquiries automatically</label></div>
                            </div>
                            <div class="col-md-6">
                                <div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="ai_webchat_enabled" name="ai_webchat_enabled" value="1" <?php echo $ai['webchat_enabled'] ? 'checked' : ''; ?>>
                                    <label class="form-check-label fw-semibold" for="ai_webchat_enabled">Show the chat assistant on the customer catalogue</label></div>
                            </div>
                            <div class="col-md-4"><label class="form-label small" for="ai_autoreply_mode">When to auto-reply</label>
                                <select class="form-select form-select-sm" id="ai_autoreply_mode" name="ai_autoreply_mode">
                                    <option value="always" <?php echo $ai['mode'] === 'always' ? 'selected' : ''; ?>>Always (24/7)</option>
                                    <option value="after_hours" <?php echo $ai['mode'] === 'after_hours' ? 'selected' : ''; ?>>Only outside business hours</option>
                                </select></div>
                            <div class="col-6 col-md-2"><label class="form-label small" for="ai_hours_start">Opens</label><input class="form-control form-control-sm" type="time" id="ai_hours_start" name="ai_hours_start" value="<?php echo $e($ai['hours_start']); ?>"></div>
                            <div class="col-6 col-md-2"><label class="form-label small" for="ai_hours_end">Closes</label><input class="form-control form-control-sm" type="time" id="ai_hours_end" name="ai_hours_end" value="<?php echo $e($ai['hours_end']); ?>"></div>
                            <div class="col-md-4"><label class="form-label small" for="ai_timezone">Time zone</label>
                                <select class="form-select form-select-sm" id="ai_timezone" name="ai_timezone">
                                    <?php foreach (['Africa/Harare', 'Africa/Johannesburg', 'Africa/Lusaka', 'Africa/Gaborone', 'Africa/Maputo', 'Africa/Nairobi', 'Africa/Lagos', 'Europe/London', 'UTC'] as $tz): ?>
                                        <option <?php echo $ai['timezone'] === $tz ? 'selected' : ''; ?>><?php echo $tz; ?></option>
                                    <?php endforeach; ?>
                                </select></div>
                            <div class="col-12"><span class="form-label small d-block">Business days</span>
                                <?php foreach ([1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'] as $n => $label): ?>
                                    <div class="form-check form-check-inline"><input class="form-check-input" type="checkbox" name="ai_hours_days[]" id="ai_day_<?php echo $n; ?>" value="<?php echo $n; ?>" <?php echo in_array($n, $ai['days'], true) ? 'checked' : ''; ?>><label class="form-check-label small" for="ai_day_<?php echo $n; ?>"><?php echo $label; ?></label></div>
                                <?php endforeach; ?>
                            </div>
                            <div class="col-md-6"><label class="form-label small" for="ai_assistant_name">Assistant name</label><input class="form-control form-control-sm" id="ai_assistant_name" name="ai_assistant_name" maxlength="60" value="<?php echo $e(commSetting('ai_assistant_name', '')); ?>" placeholder="Virtual Assistant"></div>
                            <div class="col-md-3"><label class="form-label small" for="ai_max_per_hour">Max AI replies per customer per hour</label><input class="form-control form-control-sm" type="number" min="1" max="30" id="ai_max_per_hour" name="ai_max_per_hour" value="<?php echo (int)$ai['max_per_hour']; ?>"></div>
                            <div class="col-12"><button class="btn btn-sm btn-primary ci-btn" type="submit"><i class="bi bi-check2" aria-hidden="true"></i> Save automatic reply settings</button></div>
                        </form>
                    </div>
                </section>

                <!-- ═════════════════════════════ BUSINESS DETAILS ═════════════════════════════ -->
                <section class="tab-pane fade" id="pane-business" role="tabpanel" aria-labelledby="tab-business" tabindex="0">
                    <div class="cs-card">
                        <div class="cs-card-head"><h2><i class="bi bi-shop" aria-hidden="true"></i> Business details for replies</h2></div>
                        <p class="cs-muted">Automatic replies only mention delivery, installation, hours, payment and location details entered here. Leave a field empty and customers are told staff will confirm.</p>
                        <form id="bizForm" class="row g-3">
                            <?php
                            $fields = [
                                'business_name' => ['Business name', 150], 'currency' => ['Price currency (e.g. USD, ZiG)', 10],
                                'business_location' => ['Location / address', 300], 'business_hours' => ['Opening hours', 300],
                                'delivery_info' => ['Delivery terms', 800], 'installation_info' => ['Installation services', 800],
                                'payment_info' => ['Payment methods', 500], 'other_info' => ['Other verified information', 800],
                            ];
                            foreach ($fields as $key => [$label, $max]):
                                $value = $tablesReady ? commSetting($key, '') : '';
                                $long = $max > 300;
                            ?>
                                <div class="<?php echo $long ? 'col-md-6' : 'col-md-6 col-xl-3'; ?>">
                                    <label class="form-label small" for="biz_<?php echo $key; ?>"><?php echo $e($label); ?></label>
                                    <?php if ($long): ?>
                                        <textarea class="form-control form-control-sm" id="biz_<?php echo $key; ?>" name="<?php echo $key; ?>" rows="2" maxlength="<?php echo $max; ?>"><?php echo $e($value); ?></textarea>
                                    <?php else: ?>
                                        <input class="form-control form-control-sm" id="biz_<?php echo $key; ?>" name="<?php echo $key; ?>" maxlength="<?php echo $max; ?>" value="<?php echo $e($value); ?>">
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                            <div class="col-12"><button class="btn btn-sm btn-primary ci-btn" type="submit"><i class="bi bi-check2" aria-hidden="true"></i> Save business details</button></div>
                        </form>
                    </div>
                </section>

                <!-- ═════════════════════════════ STAFF ACCESS ═════════════════════════════ -->
                <section class="tab-pane fade" id="pane-staff" role="tabpanel" aria-labelledby="tab-staff" tabindex="0">
                    <div class="cs-card">
                        <div class="cs-card-head"><h2><i class="bi bi-people" aria-hidden="true"></i> Staff access</h2></div>
                        <p class="cs-muted">Administrators have full access and managers can read and reply. Give cashiers or viewers access here if they help with customer messages.</p>
                        <div class="cs-scroll">
                            <table class="cs-table">
                                <thead><tr><th>Staff member</th><th>Communication Centre access</th></tr></thead>
                                <tbody>
                                <?php foreach ($staff as $s): ?>
                                    <tr>
                                        <td><?php echo $e($s['username']); ?> <span class="text-muted small"><?php echo $e($s['role']); ?></span></td>
                                        <td style="width:200px">
                                            <select class="form-select form-select-sm" data-staff="<?php echo (int)$s['id']; ?>" aria-label="Communication access for <?php echo $e($s['username']); ?>">
                                                <option value="none" <?php echo !$s['can_reply'] && !$s['can_view'] ? 'selected' : ''; ?>>No access</option>
                                                <option value="view" <?php echo $s['can_view'] && !$s['can_reply'] ? 'selected' : ''; ?>>Read only</option>
                                                <option value="reply" <?php echo $s['can_reply'] ? 'selected' : ''; ?>>Read &amp; reply</option>
                                            </select>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                <?php if (!$staff): ?><tr><td colspan="2" class="text-muted">No cashier or viewer accounts.</td></tr><?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </section>
            </div>

        </main>
    </div>

    <!-- ═════════════════════════════ MODALS ═════════════════════════════
         Kept outside <main>: <main> fades in with an animation that keeps its end state, which would put these
         windows underneath the page-dimming backdrop (they could not be clicked or typed in). -->

    <!-- Meta app setup -->
    <div class="modal fade" id="setupModal" tabindex="-1" aria-labelledby="setupModalTitle" aria-hidden="true"<?php if ($openSetupOnLoad): ?> data-auto-open="1" data-setup-note-text="<?php echo $e($fbLoginNote); ?>" data-setup-focus="login_config_id"<?php endif; ?>>
        <div class="modal-dialog modal-lg modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="setupModalTitle"><i class="bi bi-gear" aria-hidden="true"></i> Meta app setup</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="alert alert-info small" id="setupNote" hidden>Finish these steps first, then connect again.</div>
                    <form id="setupForm" autocomplete="off" class="d-grid gap-3">
                        <div class="cs-step">
                            <div class="cs-step-title"><i class="bi <?php echo $setupApp ? 'bi-check-circle-fill text-success' : 'bi-1-circle'; ?>" aria-hidden="true"></i> Your Facebook app (App ID and App Secret)</div>
                            <?php if (!$appFormEditable): ?>
                                <p class="small text-muted mb-0">Set in the server configuration file.</p>
                            <?php else: ?>
                                <div class="row g-2">
                                    <div class="col-md-5"><label class="form-label small" for="app_id">App ID</label>
                                        <input class="form-control form-control-sm" id="app_id" name="app_id" inputmode="numeric" placeholder="e.g. 1234567890123456" value="<?php echo $e($appId); ?>"></div>
                                    <div class="col-md-7"><label class="form-label small" for="app_secret">App Secret</label>
                                        <input class="form-control form-control-sm" id="app_secret" name="app_secret" type="password" placeholder="<?php echo $setupApp ? 'Saved — leave blank to keep it' : '32-character code'; ?>"></div>
                                </div>
                                <details class="cs-guide mt-2">
                                    <summary>Where do I find these?</summary>
                                    <ol>
                                        <li>Go to <a href="https://developers.facebook.com/apps" target="_blank" rel="noopener noreferrer">developers.facebook.com/apps</a> and log in with the Facebook account that manages your business Page.</li>
                                        <li>Open your app (or <strong>Create app</strong> → type <strong>Business</strong>).</li>
                                        <li>In <strong>App settings → Basic</strong>, copy the <strong>App ID</strong>, then click <strong>Show</strong> next to <strong>App secret</strong> and copy it.</li>
                                    </ol>
                                    <div class="small text-muted">The App Secret is stored encrypted and never shown again.</div>
                                </details>
                            <?php endif; ?>
                        </div>

                        <div class="cs-step">
                            <div class="cs-step-title"><i class="bi <?php echo $setupUrl ? 'bi-check-circle-fill text-success' : 'bi-2-circle'; ?>" aria-hidden="true"></i> Public web address for the POS (https://)</div>
                            <?php if (!$urlFormEditable): ?>
                                <p class="small text-muted mb-0">Set in the server configuration file: <?php echo $e(commConfig('APP_BASE_URL')); ?></p>
                            <?php else: ?>
                                <label class="form-label small" for="base_url">Public address</label>
                                <input class="form-control form-control-sm" id="base_url" name="base_url" inputmode="url" placeholder="https://pos.yourshop.co.zw" value="<?php echo $e($publicUrl); ?>">
                                <details class="cs-guide mt-2">
                                    <summary>Why is this needed?</summary>
                                    <p class="small mb-1">Facebook and WhatsApp deliver customer messages over the internet, so the POS needs an https:// address they can reach: web hosting with your own domain, or a secure tunnel such as ngrok while testing on this computer. Saving tests the address the same way Meta will.</p>
                                </details>
                            <?php endif; ?>
                        </div>

                        <div class="cs-step">
                            <div class="cs-step-title"><i class="bi <?php echo $loginConfigId !== '' ? 'bi-check-circle-fill text-success' : 'bi-3-circle'; ?>" aria-hidden="true"></i> Login configuration ID <span class="fw-normal text-muted small">(needed to connect Facebook)</span></div>
                            <?php if (!$loginConfigEditable): ?>
                                <p class="small text-muted mb-0">Set in the server configuration file.</p>
                            <?php else: ?>
                                <label class="form-label small" for="login_config_id">Configuration ID</label>
                                <input class="form-control form-control-sm" id="login_config_id" name="login_config_id" inputmode="numeric" placeholder="e.g. 1234567890123456" value="<?php echo $e($loginConfigId); ?>">
                                <details class="cs-guide mt-2" <?php echo $loginConfigId === '' ? 'open' : ''; ?>>
                                    <summary>Where do I find it?</summary>
                                    <p class="small mb-1">Facebook only lets <strong>Business</strong>-type apps log in through <em>Facebook Login for Business</em>, which needs a login configuration:</p>
                                    <ol>
                                        <li>Go to <a href="https://developers.facebook.com/apps" target="_blank" rel="noopener noreferrer">developers.facebook.com/apps</a> and open your app.</li>
                                        <li>Open <strong>Facebook Login for Business → Configurations</strong>. If you can't see it, click <strong>Add product</strong> and add <strong>Facebook Login for Business</strong> first.</li>
                                        <li>First open <strong>Use cases → Manage everything on your Page → Customise</strong> and click <strong>Add</strong> next to pages_read_engagement, pages_read_user_content, pages_manage_engagement and pages_manage_posts. A configuration can only offer permissions your use cases include.</li>
                                        <li>Click <strong>Create configuration</strong>, give it a name (for example <em>POS</em>) and choose <strong>User access token</strong>.</li>
                                        <li>Tick these permissions: pages_show_list, pages_messaging, pages_manage_metadata, pages_read_engagement, pages_read_user_content, pages_manage_engagement, pages_manage_posts and business_management.</li>
                                        <li>Click <strong>Create</strong>, copy the <strong>Configuration ID</strong> into the box above and click <strong>Save &amp; check</strong>.</li>
                                    </ol>
                                </details>
                            <?php endif; ?>
                        </div>

                        <?php if ($appFormEditable || $urlFormEditable || $loginConfigEditable): ?>
                            <div><button class="btn btn-sm btn-primary ci-btn" type="submit" <?php echo $config['encryption_key'] ? '' : 'disabled'; ?>><i class="bi bi-shield-check" aria-hidden="true"></i> Save &amp; check</button></div>
                        <?php endif; ?>
                    </form>

                    <?php if ($setupUrl): ?>
                        <hr>
                        <h6 class="mb-2">Settings inside your Facebook app</h6>
                        <ol class="small cs-checklist">
                            <li>Add the <strong>Facebook Login for Business</strong>, <strong>Messenger</strong> and <strong>WhatsApp</strong> products (whichever you use).</li>
                            <li><strong>Facebook Login → Settings → Valid OAuth Redirect URIs:</strong>
                                <div class="cs-copy mt-1"><input class="form-control form-control-sm" id="redirectUri" readonly value="<?php echo $e($redirectUri); ?>" aria-label="Valid OAuth Redirect URI"><button class="btn btn-outline-secondary btn-sm" type="button" data-copy="redirectUri">Copy</button></div>
                            </li>
                            <li>Facebook message delivery (webhooks) is switched on automatically when you connect. WhatsApp's webhook is set in <strong>WhatsApp → Configuration</strong> (shown in Manage WhatsApp). To set Facebook's by hand in <strong>Webhooks</strong>, use:
                                <details class="cs-guide mt-1">
                                    <summary>Show callback URL and verify token</summary>
                                    <?php echo $csWebhookBoxes('setupHook'); ?>
                                </details>
                            </li>
                            <li>Until Meta approves your app (App Review and business verification), only people with a role on the app (admins, developers, testers) can message it. That is enough for testing.</li>
                        </ol>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <!-- Facebook: manage / other ways to connect -->
    <div class="modal fade" id="fbManageModal" tabindex="-1" aria-labelledby="fbManageTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="fbManageTitle"><i class="bi bi-facebook" aria-hidden="true" style="color:#1877f2"></i> <?php echo $fbAcc ? 'Manage Facebook' : 'Other ways to connect Facebook'; ?></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <?php if ($fbAcc): ?>
                        <dl class="ci-facts ci-facts-modal">
                            <div><dt>Page</dt><dd><?php echo $e($fbAcc['name'] ?: '—'); ?> <span class="text-muted small">ID <?php echo $e($fbAcc['external_id']); ?></span></dd></div>
                            <div><dt>Status</dt><dd><?php echo commStatusPill($fb); ?></dd></div>
                            <div><dt>Last checked</dt><dd><?php echo csTime($fbAcc['last_checked_at']); ?></dd></div>
                            <div><dt>Access expires</dt><dd><?php echo $fbAcc['token_expires_at'] ? csTime($fbAcc['token_expires_at']) : 'Does not expire'; ?></dd></div>
                            <div><dt>Page comments</dt><dd><?php echo !empty($fbSettings['comments_enabled']) ? 'On' : 'Off'; ?></dd></div>
                            <div><dt>Product posts</dt><dd><?php echo $fbScopes === null ? 'Unknown' : (in_array('pages_manage_posts', $fbScopes, true) ? 'Allowed' : 'Not allowed (reconnect and approve posting)'); ?></dd></div>
                            <div><dt>Message delivery</dt><dd><span class="ci-dot ci-dot-<?php echo $fbDeliveryClass; ?>"></span><?php echo $e($fbDeliveryLabel); ?> <span class="d-block small text-muted"><?php echo $e($fbDeliveryText); ?></span></dd></div>
                        </dl>
                        <?php if ($fbScopes): ?>
                            <details class="cs-guide mb-3"><summary>Permissions granted</summary><p class="small mb-0"><?php echo $e(implode(', ', $fbScopes)); ?></p></details>
                        <?php endif; ?>
                        <div class="d-flex flex-wrap gap-2 mb-3">
                            <button type="button" class="btn btn-sm btn-outline-primary ci-btn" data-action="fix_delivery" data-platform="facebook"><i class="bi bi-broadcast" aria-hidden="true"></i> Check message delivery</button>
                        </div>
                        <div class="form-check form-switch mb-3">
                            <input class="form-check-input" type="checkbox" id="humanAgent" data-account="<?php echo (int)$fbAcc['id']; ?>" <?php echo !empty($fbSettings['human_agent_enabled']) ? 'checked' : ''; ?>>
                            <label class="form-check-label small" for="humanAgent">Allow staff replies up to 7 days after a customer's last message (Meta's <em>Human Agent</em> tag). Turn on only after Meta approves this permission for your app.</label>
                        </div>
                        <hr>
                    <?php endif; ?>
                    <h6>Connect with a Page access token</h6>
                    <p class="small text-muted">For a permanent connection that doesn't use Facebook Login: create a token for a Business Manager system user with the <em>pages_messaging</em> and <em>pages_manage_metadata</em> permissions. It is checked with Meta, stored encrypted and never shown again.</p>
                    <form id="fbManualForm" class="d-flex gap-2" autocomplete="off">
                        <input class="form-control form-control-sm" type="password" name="token" placeholder="Page access token" aria-label="Page access token" required>
                        <button class="btn btn-sm btn-primary ci-btn" type="submit"><i class="bi bi-shield-check" aria-hidden="true"></i> Verify &amp; connect</button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <!-- WhatsApp: connect / update -->
    <div class="modal fade" id="waConnectModal" tabindex="-1" aria-labelledby="waConnectTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="waConnectTitle"><i class="bi bi-whatsapp" aria-hidden="true" style="color:#25d366"></i> <?php echo $waAcc ? 'Update WhatsApp connection' : 'Connect WhatsApp Business'; ?></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p class="small">WhatsApp needs three values from your Facebook app. They are checked with Meta before anything is saved, and the token is stored encrypted.</p>
                    <form id="waForm" class="d-grid gap-2" autocomplete="off">
                        <div><label class="form-label small" for="wa_phone_number_id">Phone number ID</label>
                            <input class="form-control form-control-sm" id="wa_phone_number_id" name="phone_number_id" inputmode="numeric" placeholder="A long number — not your phone number" value="<?php echo $e(($waAcc ?? $wa['account'])['external_id'] ?? ''); ?>" required></div>
                        <div><label class="form-label small" for="wa_waba_id">WhatsApp Business Account ID</label>
                            <input class="form-control form-control-sm" id="wa_waba_id" name="waba_id" inputmode="numeric" placeholder="A long number" value="<?php echo $e(($waAcc ?? $wa['account'])['business_account_id'] ?? ''); ?>" required></div>
                        <div><label class="form-label small" for="wa_token">Access token</label>
                            <input class="form-control form-control-sm" id="wa_token" name="token" type="password" placeholder="Starts with EAA…" required></div>
                        <button class="btn btn-sm btn-primary ci-btn" type="submit" <?php echo $config['encryption_key'] ? '' : 'disabled'; ?>><i class="bi bi-shield-check" aria-hidden="true"></i> Verify &amp; connect WhatsApp</button>
                    </form>
                    <details class="cs-guide mt-3">
                        <summary>Where do I find these three values?</summary>
                        <ol>
                            <li>At <a href="https://developers.facebook.com/apps" target="_blank" rel="noopener noreferrer">developers.facebook.com/apps</a> open your app → <strong>WhatsApp → API Setup</strong> (add the WhatsApp product first if needed) and add and verify your business number. <em>That number must not be in use on the WhatsApp phone app.</em></li>
                            <li>Choose your number in the <strong>From</strong> list, then copy the <strong>Phone number ID</strong> and <strong>WhatsApp Business Account ID</strong>.</li>
                            <li>For a permanent token, go to <a href="https://business.facebook.com/settings/system-users" target="_blank" rel="noopener noreferrer">Business settings → System users</a>, add an Admin system user, assign your app and WhatsApp account, then <strong>Generate new token</strong> (expiry <strong>Never</strong>, permissions <em>whatsapp_business_messaging</em> and <em>whatsapp_business_management</em>).</li>
                        </ol>
                        <div class="small text-muted">The temporary token on API Setup also works for testing, but stops after 24 hours.</div>
                    </details>
                    <details class="cs-guide mt-2">
                        <summary>Tell Meta where to send WhatsApp messages (one time)</summary>
                        <p class="small mb-1">Meta only allows this in your app's dashboard: open <strong>WhatsApp → Configuration → Webhook → Edit</strong>, paste these two values, click <strong>Verify and save</strong>, then <strong>Manage</strong> and subscribe to <strong>messages</strong>.</p>
                        <?php echo $csWebhookBoxes('waConnectHook'); ?>
                    </details>
                </div>
            </div>
        </div>
    </div>

    <!-- WhatsApp: manage -->
    <?php if ($waAcc): ?>
    <div class="modal fade" id="waManageModal" tabindex="-1" aria-labelledby="waManageTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="waManageTitle"><i class="bi bi-whatsapp" aria-hidden="true" style="color:#25d366"></i> Manage WhatsApp</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <dl class="ci-facts ci-facts-modal">
                        <div><dt>Number</dt><dd><?php echo $e(trim(($waAcc['display_phone'] ?? '') . ' ' . ($waAcc['name'] ? '(' . $waAcc['name'] . ')' : '')) ?: '—'); ?></dd></div>
                        <div><dt>Status</dt><dd><?php echo commStatusPill($wa); ?></dd></div>
                        <div><dt>Phone number ID</dt><dd><?php echo $e($waAcc['external_id']); ?></dd></div>
                        <div><dt>Business Account ID</dt><dd><?php echo $e($waAcc['business_account_id']); ?></dd></div>
                        <div><dt>Last checked</dt><dd><?php echo csTime($waAcc['last_checked_at']); ?></dd></div>
                        <div><dt>Access expires</dt><dd><?php echo $waAcc['token_expires_at'] ? csTime($waAcc['token_expires_at']) : 'Does not expire'; ?></dd></div>
                        <div><dt>Message delivery</dt><dd><span class="ci-dot ci-dot-<?php echo $waDeliveryClass; ?>"></span><?php echo $e($waDeliveryLabel); ?> <span class="d-block small text-muted"><?php echo $e($waDeliveryText); ?></span></dd></div>
                    </dl>
                    <div class="d-flex flex-wrap gap-2 mb-3">
                        <button type="button" class="btn btn-sm btn-outline-primary ci-btn" data-action="fix_delivery" data-platform="whatsapp"><i class="bi bi-broadcast" aria-hidden="true"></i> Check message delivery</button>
                        <button type="button" class="btn btn-sm btn-outline-secondary ci-btn" data-action="sync_templates" data-account="<?php echo (int)$waAcc['id']; ?>"><i class="bi bi-card-text" aria-hidden="true"></i> Sync templates</button>
                    </div>
                    <details class="cs-guide mb-3" <?php echo $waDelivery && $waDelivery['active'] === true ? '' : 'open'; ?>>
                        <summary>Webhook settings in your Facebook app</summary>
                        <p class="small mb-1">In <strong>WhatsApp → Configuration → Webhook → Edit</strong>, paste these values, click <strong>Verify and save</strong>, then subscribe to <strong>messages</strong>. Meta only allows this in its dashboard.</p>
                        <?php echo $csWebhookBoxes('waManageHook'); ?>
                    </details>
                    <h6>Message templates (<?php echo count($templates); ?>)</h6>
                    <div class="cs-scroll">
                        <table class="cs-table">
                            <?php if ($templates): ?><thead><tr><th>Name</th><th>Language</th><th>Category</th><th>Status</th></tr></thead><?php endif; ?>
                            <tbody>
                            <?php foreach (array_slice($templates, 0, 20) as $t): ?>
                                <tr><td><?php echo $e($t['name']); ?></td><td><?php echo $e($t['language']); ?></td><td><?php echo $e($t['category']); ?></td><td><?php echo $e($t['status']); ?></td></tr>
                            <?php endforeach; ?>
                            <?php if (!$templates): ?><tr><td class="text-muted">No templates yet. Create them in WhatsApp Manager, then click Sync templates.</td></tr><?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- Confirmation (no browser dialogs) -->
    <div class="modal fade" id="csConfirmModal" tabindex="-1" aria-labelledby="csConfirmTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="csConfirmTitle">Are you sure?</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body"><p id="csConfirmText" class="mb-0"></p></div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary ci-btn" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-danger ci-btn" id="csConfirmOk">Continue</button>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="js/communication_settings.js?v=<?php echo filemtime(__DIR__ . '/js/communication_settings.js'); ?>"></script>
</body>
</html>
