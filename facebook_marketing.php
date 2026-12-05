<?php
require_once __DIR__ . '/config/session.php';
require_once __DIR__ . '/config/database.php';
requireRole(['admin', 'manager']);

$page_title = 'Facebook Marketplace — Classic POS';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php include __DIR__ . '/includes/head.php'; ?>
</head>
<body>
    <?php include __DIR__ . '/includes/navbar.php'; ?>
    <div class="container-fluid">
        <?php include __DIR__ . '/includes/sidebar.php'; ?>
        <main id="mainContent">
            <div class="d-flex flex-wrap gap-2 mt-3">
                <a class="btn btn-primary" href="https://www.facebook.com/marketplace/create/item/" target="_blank" rel="noopener">
                    <i class="bi bi-facebook"></i> Open Facebook Marketplace
                </a>
                <a class="btn btn-outline-primary" href="products.php">
                    <i class="bi bi-box-seam"></i> Manage products
                </a>
            </div>
        </main>
    </div>
</body>
</html>
