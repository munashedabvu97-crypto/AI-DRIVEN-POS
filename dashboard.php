<?php
require_once 'config/database.php';
require_once 'config/session.php';
require_once 'includes/communication/permissions.php';
require_once 'includes/dashboard_data.php';
requireLogin();
if (($_SESSION['role'] ?? '') === 'cashier') {
    header('Location: create_invoice.php');
    exit();
}

$db = new Database();
$conn = $db->getConnection();
$e = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$money = static fn($v) => '$' . number_format((float)$v, 2);

// Shortcuts only point at pages this role may open.
$role = $_SESSION['role'] ?? '';
$is_admin = $role === 'admin';
$can_operate = in_array($role, ['admin', 'manager'], true); // sales, invoices, stock, products, adviser, reservations

// ── Figures (all from database records; see includes/dashboard_data.php) ──
dashEnsureInvoiceTables($conn);
$clock = dashClock($conn);
$today = $clock['today'];
$inv = dashInventory($conn);
$total_products = $inv['active'];
$archived_products = $inv['archived'];
$low_stock = $inv['low_stock'];
$out_of_stock = $inv['out_of_stock'];
$healthy_stock = $inv['healthy'];

$sales = ['today' => 0, 'yesterday' => 0, 'change' => null, 'today_count' => 0, 'today_invoices' => 0, 'today_till' => 0, 'today_unpaid' => 0, 'week' => [], 'week_total' => 0];
$monthly_data = [];
$recent_sales = [];
try {
    $sales = dashSales($conn, $today);
    $monthly_data = dashMonthly($conn, $today);
    $recent_sales = dashRecentSales($conn, 6);
} catch (Exception $ex) {
    error_log('Dashboard sales query failed: ' . $ex->getMessage());
}
$salesData = $sales['week'];
$week_total = $sales['week_total'];

$low_stock_products = dashLowStock($conn, 6);
$categories = dashCategories($conn);
$categorised = (int)array_sum(array_column($categories, 'count'));

$recent_activity = [];
try {
    $recent_activity = dashRecentActivity($conn, 8);
} catch (Exception $ex) {
    error_log('Dashboard activity query failed: ' . $ex->getMessage());
}

$can_messages = commCan('view');
$messages = ['available' => false, 'unread' => 0, 'connected' => 0, 'recent' => []];
if ($can_messages) {
    try {
        $messages = dashMessages($conn);
    } catch (Exception $ex) {
        error_log('Dashboard messages query failed: ' . $ex->getMessage());
    }
}
$unread_conversations = $messages['unread'];

// Facebook / WhatsApp connection status on the home screen; managers also see what is left to set up.
$comm_status = [];
if ($can_messages && $messages['available']) {
    try {
        require_once 'includes/communication/accounts.php';
        $comm_manage = commCan('manage');
        $comm_accounts = (new CommRepository($conn))->accounts();
        $comm_cfg = commConfigStatus();
        $wa_missing = [];
        if (!$comm_cfg['meta_app_id'] || !$comm_cfg['meta_app_secret']) $wa_missing[] = 'App ID and App Secret';
        if (!$comm_cfg['app_base_url_https']) $wa_missing[] = 'public https:// address';
        if (!$comm_cfg['encryption_key']) $wa_missing[] = 'encryption key';
        foreach (['facebook' => commFacebookSetupMissing(), 'whatsapp' => $wa_missing] as $platform => $missing) {
            $state = commConnectionState($platform, $comm_accounts);
            $acc = $state['account'];
            $settingsUrl = 'communication_settings.php#' . $platform;
            if ($state['key'] === 'connected') {
                $name = $acc ? trim(($acc['name'] ?? '') . ($platform === 'whatsapp' ? ' ' . ($acc['display_phone'] ?? '') : '')) : '';
                $row = ['tone' => 'ok', 'text' => 'Connected' . ($name !== '' ? ' · ' . $name : ''), 'link' => null];
            } elseif ($state['key'] === 'attention') {
                $row = ['tone' => 'bad', 'text' => 'Needs attention', 'link' => $comm_manage ? [$settingsUrl, 'Fix'] : null];
            } elseif ($missing && $comm_manage) {
                $n = count($missing);
                $row = ['tone' => 'warn', 'text' => ($n === 1 ? '1 step left' : $n . ' steps left') . ': add the ' . implode(', ', $missing),
                    'link' => [$platform === 'facebook' ? 'communication_settings.php?setup=facebook#facebook' : $settingsUrl, 'Finish setup']];
            } else {
                $row = ['tone' => 'idle', 'text' => ($state['key'] === 'disconnected' ? 'Disconnected' : 'Not connected') . ($comm_manage ? ' · ready to connect' : ''),
                    'link' => $comm_manage ? [$settingsUrl, 'Connect'] : null];
            }
            $comm_status[$platform] = $row + ['title' => $platform === 'whatsapp' ? 'WhatsApp' : 'Facebook'];
        }
    } catch (Throwable $ex) {
        error_log('Dashboard connection status failed: ' . $ex->getMessage());
    }
}
$signature = dashSignature($conn);

/** Tiny inline SVG sparkline (no JavaScript needed). */
function dbSparkline(array $values, string $color): string
{
    $n = count($values);
    if ($n === 0) {
        return '';
    }
    $max = max($values) ?: 1;
    $w = 96; $h = 28; $pad = 3;
    $pts = [];
    foreach ($values as $i => $v) {
        $x = $n > 1 ? $i * ($w / ($n - 1)) : $w / 2;
        $y = $h - $pad - ($v / $max) * ($h - 2 * $pad);
        $pts[] = round($x, 1) . ',' . round($y, 1);
    }
    $line = implode(' ', $pts);
    return '<svg class="db-spark" viewBox="0 0 ' . $w . ' ' . $h . '" preserveAspectRatio="none" aria-hidden="true">'
        . '<polyline points="0,' . $h . ' ' . $line . ' ' . $w . ',' . $h . '" fill="' . $color . '" fill-opacity=".14" stroke="none"/>'
        . '<polyline points="' . $line . '" fill="none" stroke="' . $color . '" stroke-width="2" stroke-linejoin="round" stroke-linecap="round"/></svg>';
}

// Greeting and date use the shop's local clock (the database clock), not PHP's UTC clock.
$localNow = strtotime($clock['now']);
$hour = (int)date('H', $localNow);
[$greeting, $greetIcon] = $hour < 12 ? ['Good morning', 'bi-sunrise'] : ($hour < 18 ? ['Good afternoon', 'bi-sun'] : ['Good evening', 'bi-moon-stars']);
$displayName = $_SESSION['username'] ?? 'there';

$summaryParts = [];
$summaryParts[] = $sales['today_count'] > 0
    ? $sales['today_count'] . ' sale' . ($sales['today_count'] === 1 ? '' : 's') . ' recorded today'
    : 'No sales recorded yet today';
if ($low_stock + $out_of_stock > 0) {
    $summaryParts[] = ($low_stock + $out_of_stock) . ' product' . ($low_stock + $out_of_stock === 1 ? ' needs' : 's need') . ' restocking';
}
if ($unread_conversations > 0) {
    $summaryParts[] = $unread_conversations . ' customer conversation' . ($unread_conversations === 1 ? '' : 's') . ' waiting';
}
$summary = implode(' · ', $summaryParts) . '.';

$todayNote = [];
if ($sales['today_invoices']) $todayNote[] = $sales['today_invoices'] . ' invoice' . ($sales['today_invoices'] === 1 ? '' : 's');
if ($sales['today_till']) $todayNote[] = $sales['today_till'] . ' till sale' . ($sales['today_till'] === 1 ? '' : 's');
$todayNote = $todayNote ? implode(' · ', $todayNote) : 'no sales yet';

$restockUrl = 'products.php?status_filter=active&stock_filter=restock';
$archivedUrl = $is_admin ? 'database.php?status=archived' : 'products.php?status_filter=archived';
$reportDay = static fn(string $at) => 'reports.php?type=sales&date_from=' . substr($at, 0, 10) . '&date_to=' . substr($at, 0, 10);

$quick = [];
if ($can_operate) {
    $quick[] = ['create_invoice.php', '#10b981', 'linear-gradient(135deg,#059669,#34d399)', 'receipt', 'New Invoice', 'Record a sale'];
    $quick[] = $is_admin
        ? ['database.php?new=1', '#8b5cf6', 'linear-gradient(135deg,#7c3aed,#a855f7)', 'plus-lg', 'Add Product', 'In the Database section']
        : ['products.php', '#8b5cf6', 'linear-gradient(135deg,#7c3aed,#a855f7)', 'box-seam', 'Products', 'Browse the catalogue'];
    $quick[] = ['inventory.php', '#06b6d4', 'linear-gradient(135deg,#0284c7,#22d3ee)', 'clipboard-data', 'Manage Stock', 'Receive stock & till sales'];
}
if ($can_messages) {
    $quick[] = ['communication_centre.php', '#22c55e', 'linear-gradient(135deg,#1877f2,#25d366)', 'chat-dots', 'Messages', 'Facebook &amp; WhatsApp', $unread_conversations];
} elseif ($can_operate) {
    $quick[] = ['reservations.php', '#3b82f6', 'linear-gradient(135deg,#2563eb,#60a5fa)', 'calendar-check', 'Reservations', 'Held stock'];
}
if ($can_operate) {
    $quick[] = ['business_adviser.php', '#14b8a6', 'linear-gradient(135deg,#0d9488,#2dd4bf)', 'lightbulb', 'Business Adviser', 'AI insights'];
}
$quick[] = ['reports.php', '#ec4899', 'linear-gradient(135deg,#db2777,#f472b6)', 'bar-chart-line', 'Reports', 'Sales &amp; stock'];

$page_title = 'Dashboard — Classic POS';
$extra_css = ['css/dashboard.css?v=' . filemtime(__DIR__ . '/css/dashboard.css')];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php include 'includes/head.php'; ?>
</head>
<body>
    <?php include 'includes/navbar.php'; ?>

    <div class="container-fluid">
        <?php include 'includes/sidebar.php'; ?>

        <main id="mainContent">
          <div class="db" id="dbRoot" data-signature="<?php echo $e($signature); ?>">

            <!-- ── Hero ─────────────────────────────────────────────────── -->
            <section class="db-hero" aria-labelledby="dbGreeting">
                <div>
                    <div class="db-date">
                        <i class="bi bi-calendar3" aria-hidden="true"></i>
                        <?php echo date('l, F j, Y', $localNow); ?>
                        <span class="db-clock" id="dbClock"></span>
                    </div>
                    <h1 class="db-greeting" id="dbGreeting">
                        <i class="bi <?php echo $greetIcon; ?>" aria-hidden="true"></i><?php echo $greeting; ?>, <span><?php echo $e($displayName); ?></span>
                    </h1>
                    <p class="db-summary"><?php echo $e($summary); ?></p>
                    <div class="db-actions">
                        <?php if ($can_operate): ?><a href="create_invoice.php" class="btn btn-primary"><i class="bi bi-cart-plus"></i> New Sale</a><?php endif; ?>
                        <a href="reports.php" class="btn btn-outline-primary"><i class="bi bi-graph-up"></i> Reports</a>
                        <button type="button" onclick="refreshDashboard(this)" class="btn btn-outline-secondary" id="refreshDashboardBtn"><i class="bi bi-arrow-clockwise"></i> Refresh</button>
                        <button type="button" onclick="window.print()" class="btn btn-outline-secondary"><i class="bi bi-printer"></i> Print</button>
                        <button type="button" onclick="exportDashboard()" class="btn btn-outline-secondary"><i class="bi bi-download"></i> Export</button>
                    </div>
                    <div class="db-live" id="dbLive" aria-live="polite"><i class="bi bi-broadcast" aria-hidden="true"></i> Updates automatically when sales, stock or messages change · as of <?php echo date('H:i', $localNow); ?></div>
                </div>
                <div class="db-today" aria-label="Today at a glance">
                    <div class="db-today-item">
                        <div class="db-today-label">Today</div>
                        <div class="db-today-value"><?php echo $money($sales['today']); ?></div>
                        <div class="db-today-note"><?php echo $e($todayNote); ?></div>
                    </div>
                    <div class="db-today-item">
                        <div class="db-today-label">Last 7 days</div>
                        <div class="db-today-value"><?php echo $money($week_total); ?></div>
                        <div class="db-today-note">invoices + till sales</div>
                    </div>
                    <?php if ($can_messages): ?>
                    <a class="db-today-item" href="communication_centre.php">
                        <div class="db-today-label">Messages</div>
                        <div class="db-today-value"><?php echo $unread_conversations; ?></div>
                        <div class="db-today-note"><?php echo $unread_conversations ? 'unread conversations' : ($messages['connected'] ? 'all caught up' : 'no account connected'); ?></div>
                    </a>
                    <?php else: ?>
                    <a class="db-today-item" href="<?php echo $can_operate ? $e($restockUrl) : 'reports.php?type=stock'; ?>">
                        <div class="db-today-label">Alerts</div>
                        <div class="db-today-value"><?php echo $low_stock + $out_of_stock; ?></div>
                        <div class="db-today-note">stock alerts</div>
                    </a>
                    <?php endif; ?>
                </div>
            </section>

            <?php if ($total_products === 0 && $archived_products > 0): ?>
            <div class="db-notice" role="status">
                <i class="bi bi-archive" aria-hidden="true"></i>
                <div>
                    <strong>All <?php echo $archived_products; ?> products are archived.</strong>
                    Archived products are hidden from sales and from these figures. Restore the products you still sell to see them here.
                </div>
                <?php if ($can_operate): ?><a href="<?php echo $e($archivedUrl); ?>" class="btn btn-sm btn-outline-warning">Review archived products</a><?php endif; ?>
            </div>
            <?php endif; ?>

            <!-- ── KPI cards ─────────────────────────────────────────────── -->
            <section class="db-kpis" aria-label="Key figures">
                <article class="db-panel db-kpi k-emerald">
                    <div class="db-kpi-top">
                        <span class="db-kpi-label">Today's Sales</span>
                        <span class="db-kpi-icon"><i class="bi bi-cart-check" aria-hidden="true"></i></span>
                    </div>
                    <div class="db-kpi-value"><?php echo $money($sales['today']); ?></div>
                    <div class="db-kpi-foot">
                        <?php if ($sales['change'] === null): ?>
                            <span class="db-pill flat"><?php echo $sales['today'] > 0 ? 'No sales yesterday' : 'No sales yet today'; ?></span>
                        <?php else: ?>
                            <span class="db-pill <?php echo $sales['change'] >= 0 ? 'up' : 'down'; ?>">
                                <i class="bi bi-arrow-<?php echo $sales['change'] >= 0 ? 'up' : 'down'; ?>-right" aria-hidden="true"></i>
                                <?php echo number_format(abs($sales['change']), 1); ?>% vs yesterday
                            </span>
                        <?php endif; ?>
                        <?php echo dbSparkline(array_column($salesData, 'total'), '#ffffff'); ?>
                    </div>
                    <?php if ($sales['today_unpaid'] > 0): ?>
                        <div class="db-kpi-note mt-1"><?php echo $money($sales['today_unpaid']); ?> on unpaid invoices</div>
                    <?php endif; ?>
                </article>

                <article class="db-panel db-kpi k-primary">
                    <div class="db-kpi-top">
                        <span class="db-kpi-label">Active Products</span>
                        <span class="db-kpi-icon"><i class="bi bi-box-seam" aria-hidden="true"></i></span>
                    </div>
                    <div class="db-kpi-value"><?php echo number_format($total_products); ?></div>
                    <div class="db-kpi-foot">
                        <span class="db-kpi-note"><?php echo number_format($inv['units']); ?> units in stock</span>
                        <?php if ($archived_products > 0): ?>
                            <span class="db-pill flat"><?php echo $archived_products; ?> archived</span>
                        <?php endif; ?>
                    </div>
                </article>

                <article class="db-panel db-kpi k-cyan">
                    <div class="db-kpi-top">
                        <span class="db-kpi-label">Inventory Value</span>
                        <span class="db-kpi-icon"><i class="bi bi-wallet2" aria-hidden="true"></i></span>
                    </div>
                    <div class="db-kpi-value"><?php echo $money($inv['value_price']); ?></div>
                    <div class="db-kpi-foot">
                        <span class="db-kpi-note">At selling price · <?php echo $money($inv['value_cost']); ?> at cost</span>
                    </div>
                </article>

                <article class="db-panel db-kpi k-amber">
                    <div class="db-kpi-top">
                        <span class="db-kpi-label">Stock Health</span>
                        <span class="db-kpi-icon"><i class="bi bi-heart-pulse" aria-hidden="true"></i></span>
                    </div>
                    <div class="db-kpi-value"><?php echo $low_stock + $out_of_stock; ?> <small style="font-size:.85rem;font-weight:600;color:var(--text-muted);">alerts</small></div>
                    <?php if ($total_products > 0): ?>
                        <div class="db-health-bar" role="img" aria-label="<?php echo "$healthy_stock healthy, $low_stock low, $out_of_stock out of stock"; ?>">
                            <span style="width:<?php echo $healthy_stock / $total_products * 100; ?>%;" class="h-good"></span>
                            <span style="width:<?php echo $low_stock / $total_products * 100; ?>%;" class="h-low"></span>
                            <span style="width:<?php echo $out_of_stock / $total_products * 100; ?>%;" class="h-out"></span>
                        </div>
                        <div class="db-legend">
                            <span><i class="db-dot h-good"></i><b><?php echo $healthy_stock; ?></b> healthy</span>
                            <span><i class="db-dot h-low"></i><b><?php echo $low_stock; ?></b> low</span>
                            <span><i class="db-dot h-out"></i><b><?php echo $out_of_stock; ?></b> out</span>
                        </div>
                    <?php else: ?>
                        <div class="db-kpi-foot"><span class="db-kpi-note">No active products to check</span></div>
                    <?php endif; ?>
                </article>
            </section>

            <!-- ── Quick actions (only pages this role can open) ─────────── -->
            <nav class="db-quick" aria-label="Quick actions">
                <?php foreach ($quick as $q): ?>
                <a href="<?php echo $e($q[0]); ?>" class="db-qa" style="--qa:<?php echo $q[1]; ?>">
                    <span class="db-qa-icon" style="background:<?php echo $q[2]; ?>"><i class="bi bi-<?php echo $q[3]; ?>" aria-hidden="true"></i></span>
                    <span class="db-qa-text"><span class="db-qa-title d-block"><?php echo $q[4]; ?></span><span class="db-qa-desc d-block"><?php echo $q[5]; ?></span></span>
                    <?php if (!empty($q[6])): ?><span class="db-badge"><?php echo (int)$q[6]; ?></span><?php endif; ?>
                </a>
                <?php endforeach; ?>
            </nav>

            <!-- ── Sales trend + categories ──────────────────────────────── -->
            <div class="db-row db-row-8-4">
                <section class="db-panel">
                    <div class="db-panel-head">
                        <div>
                            <h2 class="db-panel-title c-violet"><i class="bi bi-graph-up-arrow" aria-hidden="true"></i> Sales — last 7 days</h2>
                            <div class="db-panel-sub">Invoices (not cancelled) and till sales · <?php echo $money($week_total); ?> total</div>
                        </div>
                        <a href="reports.php?type=sales" class="db-link">Details <i class="bi bi-arrow-right" aria-hidden="true"></i></a>
                    </div>
                    <div class="db-panel-body"><div class="db-chart"><canvas id="salesChart" aria-label="Sales over the last 7 days"></canvas></div></div>
                </section>

                <section class="db-panel">
                    <div class="db-panel-head">
                        <div>
                            <h2 class="db-panel-title c-pink"><i class="bi bi-pie-chart" aria-hidden="true"></i> Categories</h2>
                            <div class="db-panel-sub">Active products by category<?php if ($total_products > $categorised): ?> · <?php echo $total_products - $categorised; ?> uncategorised<?php endif; ?></div>
                        </div>
                    </div>
                    <div class="db-panel-body">
                        <?php if ($categories): ?>
                            <div class="db-chart-sm">
                                <canvas id="categoryChart" aria-label="Products per category"></canvas>
                                <div class="db-donut-center"><div><b><?php echo $categorised; ?></b><small>categorised</small></div></div>
                            </div>
                            <ul class="db-cat-list" id="categoryLegend"></ul>
                        <?php else: ?>
                            <div class="db-empty muted"><i class="bi bi-tags" aria-hidden="true"></i>No active products in any category yet.</div>
                        <?php endif; ?>
                    </div>
                </section>
            </div>

            <!-- ── Monthly + low stock ───────────────────────────────────── -->
            <div class="db-row db-row-6-6">
                <section class="db-panel">
                    <div class="db-panel-head">
                        <div>
                            <h2 class="db-panel-title c-cyan"><i class="bi bi-bar-chart-line" aria-hidden="true"></i> Monthly performance</h2>
                            <div class="db-panel-sub">Revenue and estimated gross profit (current cost prices) · last 6 months</div>
                        </div>
                    </div>
                    <div class="db-panel-body"><div class="db-chart"><canvas id="monthlyChart" aria-label="Monthly revenue and profit"></canvas></div></div>
                </section>

                <section class="db-panel">
                    <div class="db-panel-head">
                        <div>
                            <h2 class="db-panel-title c-rose"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> Needs restocking</h2>
                            <div class="db-panel-sub">Active products with <?php echo STOCK_LOW_THRESHOLD; ?> or fewer units (shown in red)</div>
                        </div>
                        <?php if ($low_stock_products && $can_operate): ?><a href="<?php echo $e($restockUrl); ?>" class="db-link">View all (<?php echo $low_stock + $out_of_stock; ?>) <i class="bi bi-arrow-right" aria-hidden="true"></i></a><?php endif; ?>
                    </div>
                    <div class="db-panel-body">
                        <?php if (!$low_stock_products): ?>
                            <div class="db-empty"><i class="bi bi-check2-circle" aria-hidden="true"></i><?php echo $total_products ? 'Everything is well stocked.' : 'No active products to monitor.'; ?></div>
                        <?php else: ?>
                            <div class="db-stock">
                                <?php foreach ($low_stock_products as $p):
                                    $qty = (int)$p['stock_quantity'];
                                    $pct = min(100, max(0, round($qty / STOCK_LOW_THRESHOLD * 100)));
                                    $barClass = $qty <= 0 ? 's-out' : 's-low';
                                ?>
                                <div class="db-stock-row">
                                    <span class="db-stock-name"><?php if ($can_operate): ?><a href="product_detail.php?id=<?php echo (int)$p['id']; ?>"><?php echo $e($p['product_name']); ?></a><?php else: ?><?php echo $e($p['product_name']); ?><?php endif; ?></span>
                                    <span class="db-stock-qty">
                                        <?php if ($qty <= 0): ?><span class="db-pill down">Out of stock</span>
                                        <?php else: ?><span class="db-pill down"><?php echo $qty; ?> left · Low stock</span><?php endif; ?>
                                    </span>
                                    <span class="db-stock-track"><span class="<?php echo $barClass; ?>" style="width:<?php echo max(3, $pct); ?>%"></span></span>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </section>
            </div>

            <!-- ── Recent sales + recent activity ────────────────────────── -->
            <div class="db-row db-row-8-4">
                <section class="db-panel">
                    <div class="db-panel-head">
                        <div>
                            <h2 class="db-panel-title c-green"><i class="bi bi-receipt-cutoff" aria-hidden="true"></i> Recent sales</h2>
                            <div class="db-panel-sub">Latest invoices and till sales</div>
                        </div>
                        <div class="d-flex gap-2 flex-wrap">
                        <?php if (isAdmin()): ?><a href="sales_manager.php" class="db-link" style="background:#fee2e2;color:#b91c1c;"><i class="bi bi-trash" aria-hidden="true"></i> Manage / delete</a><?php endif; ?>
                        <?php if ($can_operate): ?><a href="invoices.php" class="db-link">All invoices <i class="bi bi-arrow-right" aria-hidden="true"></i></a><?php endif; ?>
                        </div>
                    </div>
                    <div class="db-panel-body">
                        <?php if (!$recent_sales): ?>
                            <div class="db-empty muted"><i class="bi bi-receipt" aria-hidden="true"></i>No sales yet.<?php if ($can_operate): ?> <a href="create_invoice.php">Record your first sale</a>.<?php endif; ?></div>
                        <?php else: ?>
                            <div class="db-scroll">
                                <table class="db-table">
                                    <thead><tr><th>Sale</th><th>Customer</th><th>Items</th><th>Status</th><th>Date</th><th style="text-align:right">Total</th></tr></thead>
                                    <tbody>
                                    <?php foreach ($recent_sales as $sale):
                                        $isInvoice = $sale['source'] === 'invoice';
                                        $url = $isInvoice ? ($can_operate ? 'view_invoice.php?id=' . (int)$sale['id'] : null) : $reportDay($sale['created_at']);
                                    ?>
                                        <tr>
                                            <td>
                                                <?php if ($url): ?><a class="db-strong" href="<?php echo $e($url); ?>"><?php echo $e($sale['reference'] ?: '#' . $sale['id']); ?></a>
                                                <?php else: ?><span class="db-strong"><?php echo $e($sale['reference']); ?></span><?php endif; ?>
                                                <div class="db-src"><?php echo $isInvoice ? 'Invoice' : 'Till sale'; ?></div>
                                            </td>
                                            <td><?php echo $e($sale['customer_name'] ?: 'Walk-in'); ?></td>
                                            <td><?php echo (int)$sale['items']; ?></td>
                                            <td><span class="db-status <?php echo $e($sale['status']); ?>"><?php echo $e($sale['status'] ?: 'pending'); ?></span></td>
                                            <td style="white-space:nowrap"><?php echo date('M j, H:i', strtotime($sale['created_at'])); ?></td>
                                            <td class="db-amount"><?php echo $money($sale['amount']); ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </div>
                </section>

                <section class="db-panel">
                    <div class="db-panel-head">
                        <div>
                            <h2 class="db-panel-title c-blue"><i class="bi bi-clock-history" aria-hidden="true"></i> Recent activity</h2>
                            <div class="db-panel-sub">Sales, stock and product changes</div>
                        </div>
                        <?php if ($can_operate): ?><a href="stock_adjustment_history.php" class="db-link">Stock history <i class="bi bi-arrow-right" aria-hidden="true"></i></a><?php endif; ?>
                    </div>
                    <div class="db-panel-body">
                        <?php if (!$recent_activity): ?>
                            <div class="db-empty muted"><i class="bi bi-clock-history" aria-hidden="true"></i>No activity recorded yet.</div>
                        <?php else: ?>
                            <ul class="db-activity">
                                <?php foreach ($recent_activity as $a):
                                    [$label, $icon, $tone] = dashActivityLabel($a['kind']);
                                    $href = $can_operate ? $a['url'] : null;
                                    if ($a['kind'] === 'sale') $href = $reportDay($a['at']);
                                ?>
                                <li class="db-act-<?php echo $e($tone); ?>">
                                    <span class="db-act-icon"><i class="bi bi-<?php echo $e($icon); ?>" aria-hidden="true"></i></span>
                                    <span class="db-act-body">
                                        <span class="db-act-title"><?php echo $e($label); ?><?php if ($a['amount'] !== null): ?> · <?php echo $money($a['amount']); ?><?php endif; ?></span>
                                        <span class="db-act-text"><?php if ($href): ?><a href="<?php echo $e($href); ?>"><?php echo $e($a['text']); ?></a><?php else: ?><?php echo $e($a['text']); ?><?php endif; ?></span>
                                        <span class="db-act-meta"><?php echo date('M j, H:i', strtotime($a['at'])); ?><?php if ($a['username']): ?> · <?php echo $e($a['username']); ?><?php endif; ?></span>
                                    </span>
                                </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </div>
                </section>
            </div>

            <?php if ($can_messages): ?>
            <!-- ── Customer messages ─────────────────────────────────────── -->
            <section class="db-panel">
                <div class="db-panel-head">
                    <div>
                        <h2 class="db-panel-title c-blue"><i class="bi bi-chat-heart" aria-hidden="true"></i> Customer messages</h2>
                        <div class="db-panel-sub">Facebook &amp; WhatsApp enquiries<?php echo $messages['connected'] ? '' : ' · no account connected'; ?></div>
                    </div>
                    <a href="communication_centre.php" class="db-link">Open inbox <i class="bi bi-arrow-right" aria-hidden="true"></i></a>
                </div>
                <?php if ($comm_status): ?>
                <div class="db-conn" role="list" aria-label="Facebook and WhatsApp connection status">
                    <?php foreach ($comm_status as $platform => $st): ?>
                    <div class="db-conn-row tone-<?php echo $e($st['tone']); ?>" role="listitem">
                        <span class="db-conn-logo" style="background:<?php echo $platform === 'whatsapp' ? '#25d366' : '#1877f2'; ?>"><i class="bi bi-<?php echo $platform; ?>" aria-hidden="true"></i></span>
                        <span class="db-conn-text">
                            <strong><?php echo $e($st['title']); ?></strong>
                            <span><i class="bi bi-<?php echo ['ok' => 'check-circle-fill', 'bad' => 'exclamation-triangle-fill', 'warn' => 'hourglass-split', 'idle' => 'circle'][$st['tone']]; ?>" aria-hidden="true"></i> <?php echo $e($st['text']); ?></span>
                        </span>
                        <?php if ($st['link']): ?>
                            <a class="db-conn-link" href="<?php echo $e($st['link'][0]); ?>"><?php echo $e($st['link'][1]); ?><span class="visually-hidden"> <?php echo $e($st['title']); ?></span> <i class="bi bi-arrow-right" aria-hidden="true"></i></a>
                        <?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
                <div class="db-panel-body">
                    <?php if (!$messages['recent']): ?>
                        <div class="db-empty muted"><i class="bi bi-chat-dots" aria-hidden="true"></i><?php echo $messages['connected']
                            ? 'No customer messages yet.'
                            : 'No customer messages yet. They will appear here once a Facebook Page or WhatsApp number is connected in the Communication Centre.'; ?></div>
                    <?php else: ?>
                        <?php foreach ($messages['recent'] as $c):
                            $name = $c['name'] ?: ($c['phone'] ?: 'Customer');
                            $initials = strtoupper(implode('', array_map(static fn($w) => mb_substr($w, 0, 1), array_slice(preg_split('/\s+/', trim($name)), 0, 2))));
                            $isWa = $c['platform'] === 'whatsapp';
                        ?>
                        <a class="db-msg" href="communication_centre.php?conversation=<?php echo (int)$c['id']; ?>">
                            <span class="db-msg-avatar" style="background:<?php echo $isWa ? '#25d366' : '#1877f2'; ?>"><?php echo $e($initials); ?></span>
                            <span class="db-msg-body">
                                <span class="db-msg-name d-block"><?php echo $e($name); ?></span>
                                <span class="db-msg-preview d-block"><i class="bi bi-<?php echo $isWa ? 'whatsapp' : ($c['thread_type'] === 'comment' ? 'chat-left-text' : 'messenger'); ?>" aria-hidden="true"></i> <?php echo $e($c['last_message_preview'] ?: ''); ?></span>
                            </span>
                            <span class="db-msg-meta">
                                <?php if ($c['last_message_at']): ?><time class="db-local" datetime="<?php echo $e(date('c', strtotime($c['last_message_at']))); ?>"><?php echo date('M j', strtotime($c['last_message_at'])); ?></time><?php endif; ?>
                                <?php if ((int)$c['unread_count'] > 0): ?><span class="db-badge"><?php echo (int)$c['unread_count']; ?></span><?php endif; ?>
                            </span>
                        </a>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </section>
            <?php endif; ?>

          </div>
        </main>
    </div>

    <?php include 'includes/chatbot.php'; ?>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
    <script src="js/chatbot.js"></script>

    <script>
    (function () {
        // Live clock in the hero
        const clock = document.getElementById('dbClock');
        const tick = () => { clock.textContent = '· ' + new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }); };
        tick(); setInterval(tick, 30000);

        // Communication Centre times are stored on the server clock; show them in local time.
        document.querySelectorAll('time.db-local').forEach((t) => {
            const d = new Date(t.getAttribute('datetime'));
            if (!isNaN(d)) t.textContent = d.toLocaleDateString(undefined, { month: 'short', day: 'numeric' });
        });

        // Keep the figures current: check for new sales, stock changes or messages every 30 s while visible.
        const root = document.getElementById('dbRoot');
        const live = document.getElementById('dbLive');
        let checking = false;
        async function checkForChanges() {
            if (document.hidden || checking) return;
            checking = true;
            try {
                const res = await fetch('api/dashboard_pulse.php', { credentials: 'same-origin', headers: { 'Accept': 'application/json' }, cache: 'no-store' });
                if (res.status === 401) { live.textContent = 'Signed out: sign in again to keep figures updating.'; return; }
                const data = await res.json();
                if (data.signature && data.signature !== root.dataset.signature) {
                    live.innerHTML = '<span class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span> New activity: updating figures…';
                    try { sessionStorage.setItem('dbScroll', String(window.scrollY)); } catch (e) { /* storage unavailable */ }
                    window.location.reload();
                }
            } catch (e) { /* offline: try again next time */ } finally { checking = false; }
        }
        setInterval(checkForChanges, 30000);
        document.addEventListener('visibilitychange', () => { if (!document.hidden) checkForChanges(); });
        try {
            const y = sessionStorage.getItem('dbScroll');
            if (y !== null) { sessionStorage.removeItem('dbScroll'); window.scrollTo(0, Number(y)); }
        } catch (e) { /* storage unavailable */ }

        if (typeof Chart === 'undefined') return;
        const cardBg = getComputedStyle(document.documentElement).getPropertyValue('--bg-card').trim() || '#ffffff';
        Chart.defaults.font.family = "'Inter', system-ui, sans-serif";
        Chart.defaults.color = '#64748b';
        Chart.defaults.borderColor = 'rgba(99,102,241,0.08)';
        const money = (v) => '$' + Number(v).toLocaleString(undefined, { minimumFractionDigits: 0, maximumFractionDigits: 2 });
        const tooltip = { backgroundColor: '#131b2e', borderColor: 'rgba(99,102,241,0.35)', borderWidth: 1, padding: 10, cornerRadius: 10, titleColor: '#f1f5f9', bodyColor: '#cbd5e1' };

        // Sales — last 7 days
        const salesCtx = document.getElementById('salesChart').getContext('2d');
        const g = salesCtx.createLinearGradient(0, 0, 0, 250);
        g.addColorStop(0, 'rgba(236,72,153,0.45)');
        g.addColorStop(0.6, 'rgba(168,85,247,0.15)');
        g.addColorStop(1, 'rgba(168,85,247,0)');
        const stroke = salesCtx.createLinearGradient(0, 0, salesCtx.canvas.width || 800, 0);
        stroke.addColorStop(0, '#a855f7');
        stroke.addColorStop(1, '#ec4899');
        new Chart(salesCtx, {
            type: 'line',
            data: {
                labels: <?php echo json_encode(array_column($salesData, 'label')); ?>,
                datasets: [{
                    label: 'Sales',
                    data: <?php echo json_encode(array_column($salesData, 'total')); ?>,
                    borderColor: stroke, backgroundColor: g, borderWidth: 3, tension: 0.4, fill: true,
                    pointBackgroundColor: '#f472b6', pointBorderColor: cardBg, pointBorderWidth: 2, pointRadius: 4, pointHoverRadius: 7,
                }]
            },
            options: {
                responsive: true, maintainAspectRatio: false,
                interaction: { intersect: false, mode: 'index' },
                plugins: { legend: { display: false }, tooltip: { ...tooltip, callbacks: { label: (c) => ' ' + money(c.parsed.y) } } },
                scales: {
                    x: { grid: { display: false } },
                    y: { beginAtZero: true, grid: { color: 'rgba(99,102,241,0.07)' }, border: { display: false }, ticks: { callback: (v) => money(v), maxTicksLimit: 5 } }
                }
            }
        });

        // Categories doughnut
        const catEl = document.getElementById('categoryChart');
        if (catEl) {
            const labels = <?php echo json_encode(array_column($categories, 'name')); ?>;
            const data = <?php echo json_encode(array_map('intval', array_column($categories, 'count'))); ?>;
            const colors = ['#a855f7', '#22d3ee', '#34d399', '#f472b6', '#60a5fa', '#818cf8', '#2dd4bf', '#e879f9'];
            new Chart(catEl, {
                type: 'doughnut',
                data: { labels, datasets: [{ data, backgroundColor: labels.map((_, i) => colors[i % colors.length]), borderColor: cardBg, borderWidth: 3, hoverOffset: 6 }] },
                options: { responsive: true, maintainAspectRatio: false, cutout: '72%', plugins: { legend: { display: false }, tooltip } }
            });
            const legend = document.getElementById('categoryLegend');
            labels.slice(0, 6).forEach((name, i) => {
                const li = document.createElement('li');
                const dot = document.createElement('span'); dot.className = 'db-dot'; dot.style.background = colors[i % colors.length];
                const label = document.createElement('span'); label.textContent = name;
                const count = document.createElement('b'); count.textContent = data[i];
                li.append(dot, label, count);
                legend.appendChild(li);
            });
        }

        // Monthly revenue + profit
        const monCtx = document.getElementById('monthlyChart').getContext('2d');
        const mg = monCtx.createLinearGradient(0, 0, 0, 250);
        mg.addColorStop(0, '#a855f7');
        mg.addColorStop(1, 'rgba(99,102,241,0.35)');
        new Chart(monCtx, {
            data: {
                labels: <?php echo json_encode(array_map(static fn($m) => substr($m, 0, 3), array_column($monthly_data, 'month'))); ?>,
                datasets: [
                    { type: 'line', label: 'Est. gross profit', data: <?php echo json_encode(array_column($monthly_data, 'profit')); ?>,
                      borderColor: '#22d3ee', backgroundColor: '#22d3ee', borderWidth: 3, tension: 0.4, pointRadius: 3, order: 0 },
                    { type: 'bar', label: 'Revenue', data: <?php echo json_encode(array_column($monthly_data, 'total')); ?>,
                      backgroundColor: mg, borderRadius: 8, borderSkipped: false, maxBarThickness: 38, order: 1 }
                ]
            },
            options: {
                responsive: true, maintainAspectRatio: false,
                interaction: { intersect: false, mode: 'index' },
                plugins: {
                    legend: { position: 'top', align: 'end', labels: {
                        boxWidth: 10, usePointStyle: true, color: '#94a3b8',
                        // gradient fills don't render in legend swatches — use a solid colour instead
                        generateLabels: (chart) => Chart.defaults.plugins.legend.labels.generateLabels(chart).map((item) =>
                            typeof item.fillStyle === 'string' ? item : { ...item, fillStyle: '#a855f7', strokeStyle: '#a855f7' })
                    } },
                    tooltip: { ...tooltip, callbacks: { label: (c) => ' ' + c.dataset.label + ': ' + money(c.parsed.y) } }
                },
                scales: {
                    x: { grid: { display: false } },
                    y: { beginAtZero: true, grid: { color: 'rgba(99,102,241,0.07)' }, border: { display: false }, ticks: { callback: (v) => money(v), maxTicksLimit: 5 } }
                }
            }
        });
    })();

    function refreshDashboard(button) {
        button.disabled = true;
        button.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span> Refreshing…';
        window.location.reload();
    }

    function exportDashboard() {
        const rows = [
            'Classic POS Dashboard Export — <?php echo date('Y-m-d H:i', $localNow); ?>',
            '',
            'Metric,Value',
            'Active Products,<?php echo $total_products; ?>',
            'Archived Products,<?php echo $archived_products; ?>',
            'Units In Stock,<?php echo $inv['units']; ?>',
            'Inventory Value (selling price),<?php echo number_format($inv['value_price'], 2, '.', ''); ?>',
            'Inventory Value (cost),<?php echo number_format($inv['value_cost'], 2, '.', ''); ?>',
            'Healthy Stock Items,<?php echo $healthy_stock; ?>',
            'Low Stock Items,<?php echo $low_stock; ?>',
            'Out of Stock Items,<?php echo $out_of_stock; ?>',
            "Today's Sales,<?php echo number_format($sales['today'], 2, '.', ''); ?>",
            "Today's Invoices,<?php echo $sales['today_invoices']; ?>",
            "Today's Till Sales,<?php echo $sales['today_till']; ?>",
            'Sales Last 7 Days,<?php echo number_format($week_total, 2, '.', ''); ?>',
            'Unread Conversations,<?php echo (int)$unread_conversations; ?>',
        ];
        const blob = new Blob([rows.join('\n')], { type: 'text/csv' });
        const a = Object.assign(document.createElement('a'), {
            href: URL.createObjectURL(blob),
            download: 'ClassicPOS_dashboard_<?php echo date('Y-m-d', $localNow); ?>.csv'
        });
        a.click();
        URL.revokeObjectURL(a.href);
        if (window.POS && typeof window.POS.toast === 'function') {
            window.POS.toast('Dashboard exported successfully!', 'success');
        }
    }
    </script>
</body>
</html>
