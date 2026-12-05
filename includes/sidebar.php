<nav class="sidebar" id="mainSidebar">
    <div class="position-sticky">

        <!-- Main Navigation -->
        <div class="sidebar-section" style="padding-top:1rem;">
            <ul class="nav flex-column">
                <?php if (($_SESSION['role'] ?? '') === 'cashier'): ?>
                <li class="nav-item">
                    <a class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'checkout.php' ? 'active' : ''; ?>" href="checkout.php">
                        <i class="bi bi-cart-plus"></i>
                        <span>Checkout</span>
                    </a>
                </li>
                <?php else: ?>
                <li class="nav-item">
                    <a class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'dashboard.php' ? 'active' : ''; ?>" href="dashboard.php">
                        <i class="bi bi-speedometer2"></i>
                        <span>Dashboard</span>
                    </a>
                </li>
                <?php if (isAdmin() || (isset($_SESSION['role']) && $_SESSION['role'] === 'manager')): ?>
                <li class="nav-item">
                    <a class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'business_adviser.php' ? 'active' : ''; ?>" href="business_adviser.php">
                        <i class="bi bi-lightbulb"></i>
                        <span>Business Adviser</span>
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'facebook_marketing.php' ? 'active' : ''; ?>" href="facebook_marketing.php">
                        <i class="bi bi-facebook"></i>
                        <span>Facebook Marketplace</span>
                    </a>
                </li>
                <?php endif; ?>
                <?php if (($_SESSION['role'] ?? '') !== 'viewer'): /* viewers cannot open Products */ ?>
                <li class="nav-item">
                    <a class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'products.php' ? 'active' : ''; ?>" href="products.php">
                        <i class="bi bi-box-seam"></i>
                        <span>Products</span>
                    </a>
                </li>
                <?php endif; ?>
                <?php if (isAdmin()): ?>
                <li class="nav-item">
                    <a class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'database.php' ? 'active' : ''; ?>" href="database.php">
                        <i class="bi bi-database"></i>
                        <span>Database</span>
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'sales_manager.php' ? 'active' : ''; ?>" href="sales_manager.php">
                        <i class="bi bi-receipt-cutoff"></i>
                        <span>Manage Sales</span>
                    </a>
                </li>
                <?php endif; ?>
                <?php if (isAdmin() || (($_SESSION['role'] ?? '') === 'manager')): ?>
                <li class="nav-item">
                    <a class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'product_photos.php' ? 'active' : ''; ?>" href="product_photos.php">
                        <i class="bi bi-images"></i>
                        <span>Product Photos</span>
                    </a>
                </li>
                <?php endif; ?>
                <?php endif; ?>
                <?php if (isAdmin()): ?>
                <li class="nav-item">
                    <a class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'categories.php' && ($_GET['tab'] ?? '') !== 'suppliers' ? 'active' : ''; ?>" href="categories.php">
                        <i class="bi bi-tags"></i>
                        <span>Categories</span>
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'categories.php' && ($_GET['tab'] ?? '') === 'suppliers' ? 'active' : ''; ?>" href="categories.php?tab=suppliers">
                        <i class="bi bi-truck"></i>
                        <span>Suppliers</span>
                    </a>
                </li>
                <?php endif; ?>
                <?php if (isAdmin() || (isset($_SESSION['role']) && $_SESSION['role'] === 'manager')): ?>
                <li class="nav-item">
                    <a class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'inventory.php' ? 'active' : ''; ?>" href="inventory.php">
                        <i class="bi bi-clipboard-data"></i>
                        <span>Inventory</span>
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'stock_adjustment_history.php' ? 'active' : ''; ?>" href="stock_adjustment_history.php">
                        <i class="bi bi-clock-history"></i>
                        <span>Stock History</span>
                    </a>
                </li>
                <?php endif; ?>
                <?php
                require_once __DIR__ . '/communication/permissions.php';
                if (commCan('view')):
                    $cc_unread = 0;
                    try {
                        $cc_unread = (int)(new Database())->getConnection()
                            ->query('SELECT COUNT(*) FROM comm_conversations WHERE unread_count > 0')->fetchColumn();
                    } catch (Throwable $sidebarErr) {
                        // Communication tables not created yet.
                    }
                ?>
                <li class="nav-item">
                    <a class="nav-link <?php echo in_array(basename($_SERVER['PHP_SELF']), ['communication_centre.php', 'communication_settings.php'], true) ? 'active' : ''; ?>" href="communication_centre.php">
                        <i class="bi bi-chat-dots"></i>
                        <span>Communication Centre</span>
                        <span class="badge rounded-pill bg-danger ms-auto" id="ccSidebarBadge" <?php echo $cc_unread ? '' : 'hidden'; ?>><?php echo $cc_unread > 99 ? '99+' : $cc_unread; ?></span>
                    </a>
                </li>
                <?php endif; ?>
                <li class="nav-item">
                    <a class="nav-link" href="https://web.whatsapp.com/" target="_blank" rel="noopener noreferrer" data-whatsapp-link>
                        <i class="bi bi-whatsapp"></i>
                        <span>WhatsApp</span>
                    </a>
                </li>
                <?php if (($_SESSION['role'] ?? '') !== 'viewer'): /* viewers cannot open Invoices, Reservations or QR Codes */ ?>
                <li class="nav-item">
                    <a class="nav-link <?php echo (basename($_SERVER['PHP_SELF']) == 'invoices.php' || basename($_SERVER['PHP_SELF']) == 'create_invoice.php') ? 'active' : ''; ?>" href="invoices.php">
                        <i class="bi bi-receipt"></i>
                        <span><?php echo ($_SESSION['role'] ?? '') === 'cashier' ? 'My Sales' : 'Invoices'; ?></span>
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?php echo in_array(basename($_SERVER['PHP_SELF']), ['quotations.php', 'quotation.php'], true) ? 'active' : ''; ?>" href="quotations.php">
                        <i class="bi bi-file-earmark-text"></i>
                        <span>Quotations</span>
                    </a>
                </li>
                <?php if (($_SESSION['role'] ?? '') !== 'cashier'): ?>
                <li class="nav-item">
                    <a class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'reservations.php' ? 'active' : ''; ?>" href="reservations.php">
                        <i class="bi bi-calendar-check"></i>
                        <span>Reservations</span>
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'qr_codes.php' ? 'active' : ''; ?>" href="qr_codes.php">
                        <i class="bi bi-qr-code"></i>
                        <span>QR Codes</span>
                    </a>
                </li>
                <?php endif; ?>
                <?php endif; ?>
            </ul>
        </div>

        <!-- Analytics Section -->
        <?php if (($_SESSION['role'] ?? '') !== 'cashier'): ?>
        <div class="sidebar-section">
            <h6 class="sidebar-heading">Analytics</h6>
            <ul class="nav flex-column">
                <li class="nav-item">
                    <a class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'forecast.php' ? 'active' : ''; ?>" href="forecast.php">
                        <i class="bi bi-graph-up-arrow"></i>
                        <span>AI Forecast</span>
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'reports.php' ? 'active' : ''; ?>" href="reports.php">
                        <i class="bi bi-bar-chart-line"></i>
                        <span>Reports</span>
                    </a>
                </li>
            </ul>
        </div>
        <?php endif; ?>

        <!-- System Section -->
        <div class="sidebar-section">
            <h6 class="sidebar-heading">System</h6>
            <ul class="nav flex-column">
                <?php if (($_SESSION['role'] ?? '') !== 'cashier'): ?>
                <li class="nav-item">
                    <a class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'notifications.php' ? 'active' : ''; ?>" href="notifications.php">
                        <i class="bi bi-bell"></i>
                        <span>Notifications</span>
                    </a>
                </li>
                <?php endif; ?>
                <?php if (isAdmin() || (($_SESSION['role'] ?? '') === 'manager')): ?>
                <li class="nav-item">
                    <a class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'user_management.php' ? 'active' : ''; ?>" href="user_management.php">
                        <i class="bi bi-people"></i>
                        <span>User Management</span>
                    </a>
                </li>
                <?php endif; ?>
            </ul>
        </div>

        <!-- User Info -->
        <div class="sidebar-footer">
            <div class="user-info" title="Logged in as <?php echo htmlspecialchars($_SESSION['username'] ?? 'User'); ?>">
                <div class="user-avatar">
                    <?php echo strtoupper(substr($_SESSION['username'] ?? 'U', 0, 1)); ?>
                </div>
                <div class="user-details">
                    <div class="user-name"><?php echo htmlspecialchars($_SESSION['username'] ?? 'User'); ?></div>
                    <div class="user-role"><?php echo ucfirst($_SESSION['role'] ?? 'staff'); ?></div>
                </div>
                <a href="logout.php" class="ms-auto" title="Logout" style="color:var(--text-muted);font-size:1.1rem;transition:color 0.2s;" onmouseover="this.style.color='var(--accent-rose)'" onmouseout="this.style.color='var(--text-muted)'">
                    <i class="bi bi-box-arrow-right"></i>
                </a>
            </div>
        </div>

    </div>
</nav>

<script>
    (() => {
        const whatsappLink = document.querySelector('[data-whatsapp-link]');
        const isMobile = /Android|iPhone|iPad|iPod/i.test(navigator.userAgent)
            || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);

        if (whatsappLink && isMobile) {
            whatsappLink.href = 'whatsapp://';
            whatsappLink.removeAttribute('target');
            whatsappLink.removeAttribute('rel');
        }
    })();
</script>

<!-- Mobile overlay -->
<div class="sidebar-overlay" id="sidebarOverlay" onclick="closeSidebar()"></div>
