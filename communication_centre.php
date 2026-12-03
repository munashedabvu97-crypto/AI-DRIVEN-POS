<?php
require_once __DIR__ . '/config/session.php';
require_once __DIR__ . '/includes/communication/repository.php';
commRequirePage('view');

$page_title = 'Communication Centre — Classic POS';
$extra_css = ['css/communication.css?v=' . filemtime(__DIR__ . '/css/communication.css')];

$canReply = commCan('reply');
$canManage = commCan('manage');
$userId = (int)$_SESSION['user_id'];
$sections = ['messages' => 'Messages', 'adverts' => 'Product adverts', 'activity' => 'Activity'];
$section = isset($sections[$_GET['section'] ?? '']) ? $_GET['section'] : 'messages';

$setupProblem = null;
$status = null;
try {
    require_once __DIR__ . '/includes/communication/hub.php';
    $repo = new CommRepository();
    $db = $repo->db();
    $status = commIntegrationStatus($db);
} catch (PDOException $e) {
    $setupProblem = 'The Communication Centre database tables are missing. An administrator must run: php database/migrations/20261113_communication_centre.php';
}
$advertsMissing = 'The advert history table is missing. An administrator must run: php database/migrations/20261122_comm_adverts.php';
$sectionProblem = (!$setupProblem && $section !== 'messages' && !commAdvertsReady($db)) ? $advertsMissing : null;

// ------------------------------------------------------------------ advert actions (POST → redirect)
if (!$setupProblem && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $productId = (int)($_POST['product_id'] ?? 0);
    $back = 'communication_centre.php?section=adverts' . ($productId ? '&product=' . $productId : '');
    $flash = static function (string $type, string $message) use ($back): void {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        $_SESSION['comm_hub_flash'] = ['type' => $type, 'message' => $message];
        header('Location: ' . $back);
        exit;
    };
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        $flash('danger', 'Your security token has expired. Refresh the page and try again.');
    }
    if (!commAdvertsReady($db)) {
        $flash('danger', $advertsMissing); // refuse before anything is sent, so every advert is recorded
    }
    $action = (string)($_POST['action'] ?? '');
    $product = $productId ? commAdvertProduct($db, $productId) : null;
    if (!$product) {
        $flash('danger', 'Choose an active product first. Archived products cannot be advertised.');
    }
    $caption = trim((string)($_POST['caption'] ?? ''));
    // Meta can be slow: release the session lock so other tabs keep working ($flash reopens it).
    session_write_close();
    if ($action === 'publish_page') {
        if (!$canManage) {
            logUserActivity('access_denied', 'Facebook Page advert blocked for role ' . ($_SESSION['role'] ?? 'unknown'));
            $flash('danger', 'Only an administrator can publish posts on the Facebook Page.');
        }
        if (empty($_POST['confirm_public'])) {
            $flash('warning', 'Tick the confirmation box to publish the post publicly.');
        }
        $result = commPublishPagePost($repo, $product, $caption, $userId);
        if ($result['ok']) {
            logUserActivity('comm_advert_published', 'Facebook Page post for product #' . $product['id']);
            $flash('success', 'Published on your Facebook Page.' . ($result['permalink'] ? ' Open it from the advert history below.' : ''));
        }
        $flash('danger', 'Facebook did not publish the post: ' . $result['error']);
    }
    if ($action === 'send_customer') {
        if (!$canReply) {
            $flash('danger', 'Your account can view the Communication Centre but cannot send messages.');
        }
        $targetId = (int)($_POST['conversation_id'] ?? 0);
        $allowed = array_column(commAdvertTargets($db), null, 'id');
        if (!isset($allowed[$targetId])) {
            $flash('warning', 'Choose a customer whose 24-hour messaging window is still open.');
        }
        $result = commSendProductPhoto($repo, $targetId, $product, $caption, $userId);
        if ($result['ok']) {
            $flash('success', 'Sent to ' . $allowed[$targetId]['name'] . ' on ' . ($allowed[$targetId]['platform'] === 'whatsapp' ? 'WhatsApp' : 'Messenger') . '.');
        }
        $flash('danger', 'The advert was not sent: ' . ($result['error'] ?? 'unknown error'));
    }
    $flash('danger', 'Unknown action.');
}

$flashMessage = $_SESSION['comm_hub_flash'] ?? null;
unset($_SESSION['comm_hub_flash']);

// ------------------------------------------------------------------ section data
$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
// Stored times use the server time zone; the browser converts <time class="cc-local"> to the viewer's local time.
$localTime = static fn(?string $dt): string => $dt
    ? '<time class="cc-local" datetime="' . htmlspecialchars(date('c', strtotime($dt)), ENT_QUOTES) . '">' . htmlspecialchars(date('j M Y, H:i', strtotime($dt))) . '</time>'
    : 'never';
$when = static function (?string $dt) use ($localTime): string {
    if (!$dt) {
        return 'never';
    }
    $t = strtotime($dt);
    $diff = time() - $t;
    if ($diff < 60) return 'just now';
    if ($diff < 3600) return floor($diff / 60) . ' min ago';
    if ($diff < 86400) return floor($diff / 3600) . ' h ago';
    return $localTime($dt);
};

if (!$setupProblem) {
    $accounts = $repo->accounts();
    $connected = array_filter($accounts, static fn($a) => $a['status'] !== 'disconnected');
    $problems = array_filter($connected, static fn($a) => $a['status'] !== 'connected');
    $unreadTotal = $status['platforms']['facebook']['unread'] + $status['platforms']['whatsapp']['unread'];

    if ($section === 'adverts' && !$sectionProblem) {
        $q =mb_substr(trim((string)($_GET['q'] ?? '')), 0, 100);
        $advertProducts = commAdvertProducts($db, $q);
        $selected = isset($_GET['product']) ? commAdvertProduct($db, (int)$_GET['product']) : null;
        if (!$selected && $advertProducts && $q === '' && !isset($_GET['product'])) {
            $selected = commAdvertProduct($db, (int)$advertProducts[0]['id']);
        }
        $selectedPhoto = $selected ? catalogueImagePath($selected['image']) : null;
        $defaultCaption = $selected ? commAdvertCaption($selected) : '';
        $targets = commAdvertTargets($db);
        $history = commAdvertHistory($db, 50);
        $fbCanPost = $status['platforms']['facebook']['can_post'];
        $catalogue = catalogueSettings();
        $catalogueUrl = ($catalogue['enabled'] && strpos((string)commConfig('APP_BASE_URL'), 'https://') === 0)
            ? rtrim((string)commConfig('APP_BASE_URL'), '/') . '/catalogue.php' : null;
    }
    if ($section === 'activity' && !$sectionProblem) {
        $group =(string)($_GET['group'] ?? 'all');
        if (!isset(COMM_ACTIVITY_GROUPS[$group]) || ($group === 'admin' && !$canManage)) {
            $group = 'all';
        }
        $perPage = 30;
        $page = max(1, (int)($_GET['page'] ?? 1));
        $activity = commActivity($db, $group, $canManage, $perPage, ($page - 1) * $perPage);
        $pages = max(1, (int)ceil($activity['total'] / $perPage));
        $stats = commActivityStats($db);
    }
}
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
        <main id="mainContent" class="cc-hub cc-hub-<?php echo $h($section); ?>">
            <?php if ($setupProblem): ?>
                <div class="alert alert-danger"><?php echo $h($setupProblem); ?></div>
            <?php else: ?>
                <div class="cc-hub-head">
                    <h1><i class="bi bi-chat-dots"></i> Communication Centre</h1>
                    <?php if ($canManage): ?>
                        <a href="communication_settings.php" class="btn btn-sm btn-outline-secondary ms-auto"><i class="bi bi-gear me-1"></i> Communication Settings</a>
                    <?php endif; ?>
                </div>

                <?php if ($flashMessage): ?>
                    <div class="alert alert-<?php echo $h($flashMessage['type']); ?> alert-dismissible fade show" role="alert">
                        <?php echo $h($flashMessage['message']); ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                    </div>
                <?php endif; ?>

                <!-- Connections: real status from the stored accounts; connecting and managing happens in Communication Settings -->
                <section class="cc-connections" aria-label="Connections">
                    <?php
                    $anyConnected = false;
                    foreach ($status['platforms'] as $p):
                        $isWa = $p['platform'] === 'whatsapp';
                        $anyConnected = $anyConnected || in_array($p['state'], ['connected', 'attention'], true);
                        $action = ['connected' => ['Manage', 'btn-outline-secondary', 'sliders'], 'attention' => ['Fix', 'btn-primary', 'wrench-adjustable'],
                            'disconnected' => ['Reconnect', 'btn-primary', 'arrow-clockwise'], 'not_connected' => ['Connect', 'btn-primary', 'plug']][$p['state']];
                    ?>
                        <div class="cc-conn cc-conn-<?php echo $h($p['state']); ?>">
                            <span class="ci-logo <?php echo $isWa ? 'ci-logo-wa' : 'ci-logo-fb'; ?>"><i class="bi bi-<?php echo $isWa ? 'whatsapp' : 'facebook'; ?>" aria-hidden="true"></i></span>
                            <div class="cc-conn-text">
                                <strong><?php echo $isWa ? 'WhatsApp Business' : 'Facebook'; ?></strong>
                                <span><?php echo $p['name'] ? $h($p['name']) : ($isWa ? 'No number connected' : 'No Page connected'); ?><?php if ($p['last_inbound_at']): ?> · last message <?php echo $when($p['last_inbound_at']); ?><?php endif; ?></span>
                                <?php if ($p['error']): ?><span class="cc-conn-error"><?php echo $h($p['error']); ?></span><?php endif; ?>
                            </div>
                            <?php echo commStatusPill(['key' => $p['state'], 'label' => $p['label']]); ?>
                            <?php if ($canManage): ?>
                                <a class="btn btn-sm <?php echo $action[1]; ?> ci-btn" href="communication_settings.php#<?php echo $isWa ? 'whatsapp' : 'facebook'; ?>"><i class="bi bi-<?php echo $action[2]; ?>" aria-hidden="true"></i> <?php echo $action[0]; ?><span class="visually-hidden"> <?php echo $isWa ? 'WhatsApp' : 'Facebook'; ?></span></a>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </section>
                <p class="cc-status-note">
                    <i class="bi bi-stars" aria-hidden="true"></i>
                    Automatic replies: <strong><?php echo $status['ai_autoreply'] ? 'on' : 'off'; ?></strong> · Website chat: <strong><?php echo $status['webchat'] ? 'on' : 'off'; ?></strong>
                    <?php if ($canManage): ?> · <a href="communication_settings.php#replies">Change</a><?php endif; ?>
                    <?php if (!$anyConnected): ?><br><i class="bi bi-info-circle" aria-hidden="true"></i> Connect Facebook or WhatsApp to start receiving messages here. Messages sent before connecting are not imported.<?php endif; ?>
                </p>

                <nav class="cc-sections" aria-label="Communication Centre sections">
                    <?php foreach ($sections as $key => $label): ?>
                        <a href="communication_centre.php?section=<?php echo $key; ?>" class="cc-section-link<?php echo $section === $key ? ' active' : ''; ?>"<?php echo $section === $key ? ' aria-current="page"' : ''; ?>>
                            <i class="bi bi-<?php echo ['messages' => 'chat-left-text', 'adverts' => 'megaphone', 'activity' => 'clock-history'][$key]; ?>" aria-hidden="true"></i>
                            <?php echo $h($label); ?>
                            <?php if ($key === 'messages' && $unreadTotal): ?><span class="badge rounded-pill bg-danger"><?php echo (int)$unreadTotal; ?></span><?php endif; ?>
                        </a>
                    <?php endforeach; ?>
                </nav>

                <?php if ($section === 'messages'): ?>
                    <?php /* Connection status and problems are shown once, in the connection tiles above. */ ?>
                    <div class="cc-shell" id="ccShell" data-can-reply="<?php echo $canReply ? '1' : '0'; ?>">
                        <!-- Conversation list -->
                        <aside class="cc-list" aria-label="Conversations">
                            <div class="cc-list-head">
                                <div class="cc-search">
                                    <i class="bi bi-search" aria-hidden="true"></i>
                                    <input type="search" class="form-control form-control-sm" id="ccSearch" placeholder="Search name, phone or message" aria-label="Search conversations">
                                </div>
                                <div class="cc-tabs" role="tablist" aria-label="Platform">
                                    <button type="button" class="cc-tab active" data-platform="all">All <span class="cc-count" data-count="total"></span></button>
                                    <button type="button" class="cc-tab" data-platform="facebook"><i class="bi bi-facebook"></i> Facebook <span class="cc-count" data-count="facebook_unread"></span></button>
                                    <button type="button" class="cc-tab" data-platform="whatsapp"><i class="bi bi-whatsapp"></i> WhatsApp <span class="cc-count" data-count="whatsapp_unread"></span></button>
                                </div>
                                <div class="cc-chips" aria-label="Filter">
                                    <button type="button" class="cc-chip active" data-filter="all">All</button>
                                    <button type="button" class="cc-chip" data-filter="unread">Unread</button>
                                    <button type="button" class="cc-chip" data-filter="read">Read</button>
                                    <button type="button" class="cc-chip" data-filter="pending">Pending</button>
                                    <button type="button" class="cc-chip" data-filter="replied">Replied</button>
                                    <button type="button" class="cc-chip" data-filter="closed">Closed</button>
                                    <button type="button" class="cc-chip" data-filter="mine">Mine</button>
                                    <button type="button" class="cc-chip" data-filter="follow_up">Follow-up</button>
                                    <button type="button" class="cc-chip" data-filter="comments">Comments</button>
                                    <button type="button" class="cc-chip" data-filter="handover">Needs staff</button>
                                </div>
                            </div>
                            <div class="cc-items" id="ccItems" aria-live="polite">
                                <div class="cc-empty">Loading conversations…</div>
                            </div>
                        </aside>

                        <!-- Selected conversation -->
                        <section class="cc-thread" id="ccThread" aria-label="Conversation">
                            <div class="cc-placeholder" id="ccPlaceholder">
                                <div><i class="bi bi-chat-square-text"></i>Select a conversation to read and reply.</div>
                            </div>
                        </section>

                        <!-- Customer & products -->
                        <aside class="cc-side" id="ccSide" aria-label="Customer details" hidden></aside>
                    </div>

                <?php elseif ($sectionProblem): ?>
                    <div class="alert alert-warning"><?php echo $h($sectionProblem); ?></div>

                <?php elseif ($section === 'adverts'): ?>
                    <div class="cc-adverts">
                        <!-- Product picker -->
                        <aside class="card cc-ad-products">
                            <div class="card-header">
                                <form method="get" class="cc-search" role="search">
                                    <input type="hidden" name="section" value="adverts">
                                    <i class="bi bi-search" aria-hidden="true"></i>
                                    <input type="search" name="q" value="<?php echo $h($q); ?>" class="form-control form-control-sm" placeholder="Search active products" aria-label="Search products">
                                </form>
                            </div>
                            <div class="cc-ad-list">
                                <?php if (!$advertProducts): ?>
                                    <div class="cc-empty">
                                        <?php echo $q !== '' ? 'No active product matches your search.' : 'There are no active products to advertise. Restore or add products in the Database section.'; ?>
                                        <?php if (function_exists('isAdmin') && isAdmin()): ?><div class="mt-2"><a href="database.php" class="btn btn-sm btn-outline-primary">Open Database</a></div><?php endif; ?>
                                    </div>
                                <?php endif; ?>
                                <?php foreach ($advertProducts as $ap): ?>
                                    <a class="cc-ad-item<?php echo $selected && (int)$selected['id'] === (int)$ap['id'] ? ' active' : ''; ?>"
                                       href="communication_centre.php?section=adverts&amp;product=<?php echo (int)$ap['id']; ?><?php echo $q !== '' ? '&amp;q=' . rawurlencode($q) : ''; ?>">
                                        <?php if ($ap['has_photo']): ?>
                                            <img src="uploads/<?php echo $h(rawurlencode($ap['image'])); ?>" alt="" loading="lazy">
                                        <?php else: ?>
                                            <span class="cc-ad-noimg" title="No photo"><i class="bi bi-image"></i></span>
                                        <?php endif; ?>
                                        <span class="cc-ad-meta">
                                            <strong><?php echo $h($ap['product_name']); ?></strong>
                                            <small><?php echo $h(commCurrency() . ' ' . number_format((float)$ap['price'], 2)); ?> · <?php echo (int)$ap['stock_quantity']; ?> in stock<?php echo $ap['has_photo'] ? '' : ' · no photo'; ?></small>
                                        </span>
                                    </a>
                                <?php endforeach; ?>
                            </div>
                        </aside>

                        <!-- Composer -->
                        <section class="card cc-ad-compose">
                            <?php if (!$selected): ?>
                                <div class="card-body cc-empty">Choose a product on the left to create an advert.</div>
                            <?php else: ?>
                                <div class="card-header d-flex align-items-center gap-2">
                                    <h2 class="h6 mb-0"><i class="bi bi-megaphone"></i> Advert for <?php echo $h($selected['product_name']); ?></h2>
                                </div>
                                <div class="card-body">
                                    <div class="cc-ad-grid">
                                        <div class="cc-ad-preview" aria-label="Preview">
                                            <?php if ($selectedPhoto): ?>
                                                <img src="uploads/<?php echo $h(rawurlencode($selected['image'])); ?>" alt="<?php echo $h($selected['product_name']); ?>">
                                            <?php else: ?>
                                                <div class="cc-ad-nophoto"><i class="bi bi-image"></i><span>No photo. Facebook posts and photo messages need one.</span>
                                                    <?php if (function_exists('isAdmin') && isAdmin()): ?><a href="database.php?edit=<?php echo (int)$selected['id']; ?>">Add a photo in Database</a><?php endif; ?>
                                                </div>
                                            <?php endif; ?>
                                            <p class="cc-ad-preview-text" id="ccAdPreview"><?php echo nl2br($h($defaultCaption)); ?></p>
                                        </div>
                                        <div>
                                            <label for="ccAdCaption" class="form-label fw-semibold">Advert text</label>
                                            <textarea id="ccAdCaption" class="form-control" rows="8" maxlength="2000"><?php echo $h($defaultCaption); ?></textarea>
                                            <div class="form-text">Built from the product's live price, description and stock. Edit it as you like before sending.</div>
                                            <?php if ($catalogueUrl): ?>
                                                <button type="button" class="btn btn-link btn-sm px-0" id="ccAdAddLink" data-url="<?php echo $h($catalogueUrl); ?>"><i class="bi bi-link-45deg"></i> Add the catalogue link</button>
                                            <?php endif; ?>
                                        </div>
                                    </div>

                                    <div class="cc-ad-channels">
                                        <!-- Facebook Page post -->
                                        <div class="cc-ad-channel">
                                            <h3><i class="bi bi-facebook"></i> Post on your Facebook Page</h3>
                                            <?php if (!$canManage): ?>
                                                <p class="text-muted small mb-0">Only an administrator can publish posts on the Page.</p>
                                            <?php elseif (!$fbCanPost): ?>
                                                <p class="text-muted small mb-2">
                                                    <?php echo $status['platforms']['facebook']['state'] === 'not_connected'
                                                        ? 'Not available: no Facebook Page is connected.'
                                                        : ($status['platforms']['facebook']['state'] !== 'connected'
                                                            ? 'Not available: the Page connection needs attention.'
                                                            : 'Not available: the Page was connected without the "pages_manage_posts" permission. Reconnect it and approve posting.'); ?>
                                                </p>
                                                <a href="communication_settings.php" class="btn btn-sm btn-outline-secondary">Open Communication Settings</a>
                                            <?php elseif (!$selectedPhoto): ?>
                                                <p class="text-muted small mb-0">Add a product photo first.</p>
                                            <?php else: ?>
                                                <p class="text-muted small mb-2">Publishes a public photo post on <?php echo $h($status['platforms']['facebook']['name'] ?: 'your Page'); ?> through Meta's Pages API.</p>
                                                <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#ccPublishModal"><i class="bi bi-send me-1"></i> Publish to Page…</button>
                                            <?php endif; ?>
                                        </div>

                                        <!-- Direct to a customer -->
                                        <div class="cc-ad-channel">
                                            <h3><i class="bi bi-person-lines-fill"></i> Send to a customer</h3>
                                            <?php if (!$canReply): ?>
                                                <p class="text-muted small mb-0">Your account cannot send messages.</p>
                                            <?php elseif (!$targets): ?>
                                                <p class="text-muted small mb-0">No customer can receive it right now. WhatsApp and Messenger only allow this within 24 hours of the customer's last message, and no conversation is inside that window.</p>
                                            <?php elseif (!$selectedPhoto): ?>
                                                <p class="text-muted small mb-0">Add a product photo first.</p>
                                            <?php else: ?>
                                                <form method="post" class="cc-ad-form" data-busy="Sending…">
                                                    <input type="hidden" name="csrf_token" value="<?php echo $h(generateCSRFToken()); ?>">
                                                    <input type="hidden" name="action" value="send_customer">
                                                    <input type="hidden" name="product_id" value="<?php echo (int)$selected['id']; ?>">
                                                    <input type="hidden" name="caption" class="cc-ad-caption-field">
                                                    <label for="ccAdTarget" class="form-label small">Customers who wrote in the last 24 hours</label>
                                                    <div class="d-flex gap-2 flex-wrap">
                                                        <select id="ccAdTarget" name="conversation_id" class="form-select form-select-sm" required style="max-width:20rem">
                                                            <?php foreach ($targets as $t): ?>
                                                                <option value="<?php echo (int)$t['id']; ?>"><?php echo $h($t['name']); ?> (<?php echo $t['platform'] === 'whatsapp' ? 'WhatsApp' : 'Messenger'; ?>)</option>
                                                            <?php endforeach; ?>
                                                        </select>
                                                        <button type="submit" class="btn btn-sm btn-success"><i class="bi bi-send me-1"></i> Send</button>
                                                    </div>
                                                </form>
                                            <?php endif; ?>
                                        </div>

                                        <!-- Manual sharing -->
                                        <div class="cc-ad-channel">
                                            <h3><i class="bi bi-share"></i> Share it yourself</h3>
                                            <p class="text-muted small mb-2">For WhatsApp Status, groups or anything else Meta's API does not allow. These open on your device, and Classic POS cannot see whether the advert was shared.</p>
                                            <div class="d-flex gap-2 flex-wrap">
                                                <button type="button" class="btn btn-sm btn-outline-secondary" id="ccAdCopy"><i class="bi bi-clipboard me-1"></i> Copy text</button>
                                                <a class="btn btn-sm btn-outline-success" id="ccAdWhatsApp" href="https://wa.me/?text=<?php echo rawurlencode($defaultCaption); ?>" target="_blank" rel="noopener"><i class="bi bi-whatsapp me-1"></i> Open in WhatsApp</a>
                                                <?php if ($selectedPhoto): ?>
                                                    <a class="btn btn-sm btn-outline-secondary" href="uploads/<?php echo $h(rawurlencode($selected['image'])); ?>" download><i class="bi bi-download me-1"></i> Save photo</a>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            <?php endif; ?>
                        </section>
                    </div>

                    <!-- Advert history -->
                    <section class="card mt-3">
                        <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-clock-history"></i> Advert history</h2></div>
                        <div class="card-body p-0">
                            <?php if (!$history): ?>
                                <div class="cc-empty">No adverts have been sent yet. Each Facebook post and each product photo sent to a customer will be listed here with Meta's result.</div>
                            <?php else: ?>
                                <div class="table-responsive">
                                    <table class="table table-hover mb-0 align-middle">
                                        <thead><tr><th>When</th><th>Product</th><th>Where</th><th>Result</th><th>By</th></tr></thead>
                                        <tbody>
                                            <?php foreach ($history as $ad): ?>
                                                <tr>
                                                    <td class="text-nowrap small"><?php echo $localTime($ad['created_at']); ?></td>
                                                    <td><?php echo $h($ad['product_name']); ?><?php if ($ad['price'] !== null): ?><div class="small text-muted"><?php echo $h(commCurrency() . ' ' . number_format((float)$ad['price'], 2)); ?></div><?php endif; ?></td>
                                                    <td class="small">
                                                        <?php if ($ad['channel'] === 'facebook_page'): ?><i class="bi bi-facebook"></i> Facebook Page post
                                                        <?php else: ?><i class="bi bi-<?php echo $ad['channel'] === 'whatsapp_message' ? 'whatsapp' : 'messenger'; ?>"></i>
                                                            <?php echo $h($ad['contact_name'] ?: ($ad['contact_phone'] ?: 'Customer')); ?>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td class="small">
                                                        <?php if ($ad['status'] === 'failed'): ?>
                                                            <span class="badge bg-danger">Failed</span> <span class="text-muted"><?php echo $h(commPreview($ad['error_message'], 140)); ?></span>
                                                        <?php else: ?>
                                                            <span class="badge bg-success"><?php echo $ad['status'] === 'published' ? 'Published' : 'Sent'; ?></span>
                                                            <?php if ($ad['permalink'] && preg_match('#^https://(www\.)?facebook\.com/#', $ad['permalink'])): ?>
                                                                <a href="<?php echo $h($ad['permalink']); ?>" target="_blank" rel="noopener">View post</a>
                                                            <?php elseif ($ad['conversation_id']): ?>
                                                                <a href="communication_centre.php?section=messages&amp;conversation=<?php echo (int)$ad['conversation_id']; ?>">Open chat</a>
                                                            <?php endif; ?>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td class="small"><?php echo $h($ad['username'] ?: '—'); ?></td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            <?php endif; ?>
                        </div>
                    </section>

                <?php else: /* activity */ ?>
                    <div class="cc-stats">
                        <div class="cc-stat"><span><?php echo $stats['received']; ?></span>messages received</div>
                        <div class="cc-stat"><span><?php echo $stats['sent']; ?></span>replies sent<?php echo $stats['ai_sent'] ? ' (' . $stats['ai_sent'] . ' by AI)' : ''; ?></div>
                        <div class="cc-stat<?php echo $stats['failed'] ? ' bad' : ''; ?>"><span><?php echo $stats['failed']; ?></span>failed to send</div>
                        <div class="cc-stat"><span><?php echo $stats['adverts']; ?></span>adverts sent</div>
                        <div class="cc-stat<?php echo $stats['webhooks_failed'] ? ' bad' : ''; ?>"><span><?php echo $stats['webhooks']; ?></span>webhooks from Meta<?php echo $stats['webhooks_failed'] ? ' (' . $stats['webhooks_failed'] . ' failed)' : ''; ?></div>
                    </div>
                    <p class="small text-muted">Counts cover the last 7 days. The list below is the Communication Centre's audit log: every connection change, message sent, advert and setting change is recorded with who did it.</p>

                    <div class="cc-chips mb-2" aria-label="Filter activity">
                        <a class="cc-chip<?php echo $group === 'all' ? ' active' : ''; ?>" href="communication_centre.php?section=activity">All</a>
                        <?php foreach (COMM_ACTIVITY_GROUPS as $key => $label): if ($key === 'admin' && !$canManage) continue; ?>
                            <a class="cc-chip<?php echo $group === $key ? ' active' : ''; ?>" href="communication_centre.php?section=activity&amp;group=<?php echo $key; ?>"><?php echo $h($label); ?></a>
                        <?php endforeach; ?>
                    </div>

                    <section class="card">
                        <div class="card-body p-0">
                            <?php if (!$activity['rows']): ?>
                                <div class="cc-empty">No activity has been recorded<?php echo $group !== 'all' ? ' in this group' : ''; ?> yet.</div>
                            <?php else: ?>
                                <ul class="cc-timeline">
                                    <?php foreach ($activity['rows'] as $row): $label = commActivityLabel($row['action']); $detail = commActivityDetail($row['action'], $row['details'], $row); ?>
                                        <li class="cc-tl-<?php echo $h($label['tone']); ?>">
                                            <i class="bi bi-<?php echo $h($label['icon']); ?> cc-tl-icon" aria-hidden="true"></i>
                                            <div class="cc-tl-body">
                                                <div class="cc-tl-title">
                                                    <?php echo $h($label['label']); ?>
                                                    <?php if ($row['platform']): ?><span class="cc-tl-platform"><i class="bi bi-<?php echo $row['platform'] === 'whatsapp' ? 'whatsapp' : 'facebook'; ?>"></i> <?php echo $row['platform'] === 'whatsapp' ? 'WhatsApp' : 'Facebook'; ?></span><?php endif; ?>
                                                </div>
                                                <?php if ($detail !== ''): ?><div class="cc-tl-detail"><?php echo $h($detail); ?></div><?php endif; ?>
                                            </div>
                                            <div class="cc-tl-meta">
                                                <span><?php echo $h($row['username'] ?: ($row['action'] === 'message_sent_ai_auto' ? 'AI assistant' : 'System')); ?></span>
                                                <?php echo $localTime($row['created_at']); ?>
                                            </div>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                        </div>
                    </section>
                    <?php if ($pages > 1): ?>
                        <nav class="mt-2" aria-label="Activity pages">
                            <ul class="pagination pagination-sm flex-wrap">
                                <?php for ($i = 1; $i <= $pages; $i++): ?>
                                    <li class="page-item<?php echo $i === $page ? ' active' : ''; ?>"><a class="page-link" href="communication_centre.php?section=activity&amp;group=<?php echo $h($group); ?>&amp;page=<?php echo $i; ?>"><?php echo $i; ?></a></li>
                                <?php endfor; ?>
                            </ul>
                        </nav>
                    <?php endif; ?>
                <?php endif; ?>
            <?php endif; ?>
        </main>
    </div>

    <?php /* Outside <main> so the window is not covered by the backdrop (see communication_settings.php). */ ?>
    <?php if ($section === 'adverts' && !empty($selected) && $canManage && !empty($fbCanPost) && !empty($selectedPhoto)): ?>
        <div class="modal fade" id="ccPublishModal" tabindex="-1" aria-labelledby="ccPublishTitle" aria-hidden="true">
            <div class="modal-dialog">
                <form method="post" class="modal-content cc-ad-form" data-busy="Publishing…">
                    <div class="modal-header">
                        <h5 class="modal-title" id="ccPublishTitle"><i class="bi bi-facebook"></i> Publish on your Facebook Page?</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="csrf_token" value="<?php echo $h(generateCSRFToken()); ?>">
                        <input type="hidden" name="action" value="publish_page">
                        <input type="hidden" name="product_id" value="<?php echo (int)$selected['id']; ?>">
                        <input type="hidden" name="caption" class="cc-ad-caption-field">
                        <p>The photo of <strong><?php echo $h($selected['product_name']); ?></strong> and the advert text will be posted publicly on
                            <strong><?php echo $h($status['platforms']['facebook']['name'] ?: 'your Page'); ?></strong>. Anyone can see it. To remove it later, delete it on Facebook.</p>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="confirm_public" value="1" id="ccConfirmPublic" required>
                            <label class="form-check-label" for="ccConfirmPublic">I checked the price and text, publish it.</label>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary"><i class="bi bi-send me-1"></i> Publish</button>
                    </div>
                </form>
            </div>
        </div>
    <?php endif; ?>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
    document.querySelectorAll('time.cc-local').forEach(function (t) {
        var d = new Date(t.getAttribute('datetime'));
        if (!isNaN(d)) t.textContent = d.toLocaleString(undefined, { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });
    });
    </script>
    <?php if (!$setupProblem && $section === 'messages'): ?>
        <script src="js/communication_centre.js?v=<?php echo filemtime(__DIR__ . '/js/communication_centre.js'); ?>"></script>
    <?php elseif (!$setupProblem && $section === 'adverts'): ?>
        <script>
        (function () {
            'use strict';
            var caption = document.getElementById('ccAdCaption');
            if (!caption) return;
            var preview = document.getElementById('ccAdPreview');
            var wa = document.getElementById('ccAdWhatsApp');
            function sync() {
                preview.textContent = caption.value;
                if (wa) wa.href = 'https://wa.me/?text=' + encodeURIComponent(caption.value);
                document.querySelectorAll('.cc-ad-caption-field').forEach(function (f) { f.value = caption.value; });
            }
            caption.addEventListener('input', sync);
            sync();
            var add = document.getElementById('ccAdAddLink');
            if (add) add.addEventListener('click', function () {
                if (caption.value.indexOf(add.dataset.url) === -1) { caption.value = caption.value.replace(/\s*$/, '') + '\n' + add.dataset.url; sync(); }
            });
            var copy = document.getElementById('ccAdCopy');
            if (copy) copy.addEventListener('click', function () {
                var done = function () { copy.innerHTML = '<i class="bi bi-check2 me-1"></i> Copied'; setTimeout(function () { copy.innerHTML = '<i class="bi bi-clipboard me-1"></i> Copy text'; }, 2000); };
                if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(caption.value).then(done, function () { caption.select(); }); }
                else { caption.select(); try { document.execCommand('copy'); done(); } catch (e) { /* text stays selected for manual copy */ } }
            });
            document.querySelectorAll('.cc-ad-form').forEach(function (form) {
                form.addEventListener('submit', function () {
                    sync();
                    var btn = form.querySelector('button[type="submit"]');
                    if (btn) { btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>' + (form.dataset.busy || 'Working…'); }
                });
            });
        })();
        </script>
    <?php endif; ?>
</body>
</html>
