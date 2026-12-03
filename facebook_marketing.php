<?php
require_once __DIR__ . '/config/session.php';
require_once __DIR__ . '/config/database.php';
requireRole(['admin', 'manager']);

$page_title = 'Facebook Marketplace — Classic POS';
$database = new Database();
$db = $database->getConnection();

$stmt = $db->query(
    "SELECT p.id, p.product_name, p.price, p.stock_quantity, p.image, p.is_active,
            c.name AS category_name
     FROM products p
     LEFT JOIN categories c ON c.id = p.category_id
     WHERE p.stock_quantity > 0
     ORDER BY p.is_active DESC, p.product_name"
);
$products = $stmt->fetchAll(PDO::FETCH_ASSOC);
$activeProducts = count(array_filter($products, static function (array $product): bool {
    return (int)$product['is_active'] === 1;
}));
$archivedProducts = count($products) - $activeProducts;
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
            <div class="welcome-banner">
                <div>
                    <div class="welcome-time"><?php echo date('l, F j, Y'); ?></div>
                    <div class="welcome-title">Facebook Marketplace</div>
                    <div class="welcome-sub">Prepare an in-stock product listing, then finish and publish it on Facebook.</div>
                </div>
                <a class="btn btn-outline-primary btn-sm" href="products.php">
                    <i class="bi bi-box-seam"></i> Manage products
                </a>
            </div>

            <div class="alert alert-info" role="note">
                Choose an item below, copy its listing details, download its photo if available, then open Marketplace.
                Facebook requires you to sign in, review the listing, choose its Marketplace category and location, and publish it there.
                The POS cannot automatically submit a Marketplace listing or attach your local POS address.
            </div>

            <?php if ($archivedProducts > 0): ?>
                <div class="alert alert-warning" role="status">
                    <?php echo $archivedProducts; ?> in-stock product(s) are archived in the POS.
                    They are shown because they have recorded stock, but archived products are inactive for POS sales.
                    Verify their real availability and confirm below before preparing an archived product listing.
                </div>
            <?php endif; ?>

            <?php if (!$products): ?>
                <div class="alert alert-warning" role="status">
                    No products currently have stock above zero. Add stock on the Inventory page before preparing a listing.
                    <a href="inventory.php">Open Inventory</a>.
                </div>
            <?php else: ?>
                <section class="card">
                    <div class="card-header">
                        <h2 class="h5 mb-0">Prepare a Marketplace listing</h2>
                    </div>
                    <div class="card-body">
                        <div class="mb-3">
                            <label class="form-label" for="marketplaceProduct">In-stock product</label>
                            <select class="form-select" id="marketplaceProduct">
                                <?php foreach ($products as $product): ?>
                                    <?php
                                    $imageName = !empty($product['image']) ? basename((string)$product['image']) : '';
                                    $status = (int)$product['is_active'] === 1 ? 'Active' : 'Archived';
                                    ?>
                                    <option
                                        value="<?php echo (int)$product['id']; ?>"
                                        data-name="<?php echo htmlspecialchars((string)$product['product_name'], ENT_QUOTES, 'UTF-8'); ?>"
                                        data-price="<?php echo htmlspecialchars(number_format((float)$product['price'], 2, '.', ''), ENT_QUOTES, 'UTF-8'); ?>"
                                        data-stock="<?php echo (int)$product['stock_quantity']; ?>"
                                        data-category="<?php echo htmlspecialchars((string)($product['category_name'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"
                                        data-image="<?php echo htmlspecialchars($imageName, ENT_QUOTES, 'UTF-8'); ?>"
                                        data-status="<?php echo $status; ?>"
                                    ><?php echo htmlspecialchars((string)$product['product_name'], ENT_QUOTES, 'UTF-8'); ?> — <?php echo $status; ?> — stock <?php echo (int)$product['stock_quantity']; ?></option>
                                <?php endforeach; ?>
                            </select>
                            <div class="form-text"><?php echo $activeProducts; ?> active and <?php echo $archivedProducts; ?> archived in-stock products.</div>
                        </div>

                        <div class="card mb-3" aria-live="polite">
                            <div class="card-body d-flex align-items-center gap-3 flex-wrap">
                                <img id="marketplaceImage" class="img-thumbnail" alt="" width="120" height="120" hidden>
                                <div id="marketplaceNoImage" class="text-muted" hidden>No product photo saved.</div>
                                <div>
                                    <div class="fw-semibold" id="previewName"></div>
                                    <div class="text-muted" id="previewCategory"></div>
                                    <div id="previewStock"></div>
                                    <div>POS price: <span id="previewPrice"></span></div>
                                    <a id="downloadImage" class="btn btn-sm btn-outline-secondary mt-2" href="#" download hidden>
                                        <i class="bi bi-download"></i> Download product photo
                                    </a>
                                </div>
                            </div>
                        </div>

                        <div id="archivedConfirmation" class="alert alert-danger" hidden>
                            <div class="fw-semibold">This product is archived in the POS.</div>
                            <div class="form-check mt-2">
                                <input class="form-check-input" type="checkbox" id="confirmArchived">
                                <label class="form-check-label" for="confirmArchived">
                                    I checked that this archived product is still available to sell and its stock is correct.
                                </label>
                            </div>
                        </div>

                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label" for="listingTitle">Marketplace title</label>
                                <input class="form-control" id="listingTitle" maxlength="100">
                                <button class="btn btn-sm btn-outline-secondary mt-2" type="button" data-copy="listingTitle">Copy title</button>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" for="listingPrice">Marketplace price</label>
                                <div class="input-group">
                                    <input class="form-control" id="listingPrice" inputmode="decimal" aria-label="Price amount">
                                    <input class="form-control" id="listingCurrency" maxlength="12" placeholder="Currency (e.g. USD, ZiG)" aria-label="Price currency">
                                </div>
                                <button class="btn btn-sm btn-outline-secondary mt-2" type="button" data-copy="listingPrice">Copy price</button>
                                <div class="form-text">The POS does not save a currency with product prices. Confirm the currency before listing.</div>
                            </div>
                            <div class="col-12">
                                <label class="form-label" for="listingDescription">Marketplace description</label>
                                <textarea class="form-control" id="listingDescription" rows="6" maxlength="2000"></textarea>
                                <div class="d-flex align-items-center gap-2 mt-2">
                                    <button class="btn btn-sm btn-outline-secondary" type="button" data-copy="listingDescription">Copy description</button>
                                    <span id="copyStatus" class="small text-muted" role="status" aria-live="polite"></span>
                                </div>
                            </div>
                        </div>

                        <div class="d-flex flex-wrap gap-2 mt-4">
                            <button class="btn btn-primary" type="button" id="openMarketplace">
                                <i class="bi bi-facebook"></i> Open Facebook Marketplace
                            </button>
                            <a class="btn btn-outline-secondary" href="products.php">Back to Products</a>
                        </div>
                        <p class="form-text mt-3 mb-0">
                            Marketplace opens in a new tab. Paste the copied details into the listing, upload the downloaded photo,
                            review everything, and publish using Facebook. Availability of Marketplace features depends on your Facebook account and region.
                        </p>
                    </div>
                </section>
            <?php endif; ?>
        </main>
    </div>

    <?php if ($products): ?>
    <script>
        (() => {
            const select = document.getElementById('marketplaceProduct');
            const image = document.getElementById('marketplaceImage');
            const download = document.getElementById('downloadImage');
            const description = document.getElementById('listingDescription');
            const currency = document.getElementById('listingCurrency');
            const confirmation = document.getElementById('archivedConfirmation');
            const archivedCheck = document.getElementById('confirmArchived');
            let descriptionWasEdited = false;

            const makeDescription = (option) => {
                const lines = ['Product: ' + option.dataset.name];
                if (option.dataset.category) lines.push('Category: ' + option.dataset.category);
                lines.push('Price: ' + option.dataset.price + (currency.value.trim() ? ' ' + currency.value.trim() : ' (confirm currency)'));
                lines.push('Available now.');
                return lines.join('\n');
            };

            const updateProduct = () => {
                const option = select.selectedOptions[0];
                document.getElementById('previewName').textContent = option.dataset.name || '';
                document.getElementById('previewCategory').textContent = option.dataset.category || 'No category';
                document.getElementById('previewStock').textContent = 'Recorded stock: ' + (option.dataset.stock || '0');
                document.getElementById('previewPrice').textContent = option.dataset.price || '';
                document.getElementById('listingTitle').value = (option.dataset.name || '').slice(0, 100);
                document.getElementById('listingPrice').value = option.dataset.price || '';
                description.value = makeDescription(option);
                descriptionWasEdited = false;

                const imageName = option.dataset.image || '';
                image.hidden = imageName === '';
                document.getElementById('marketplaceNoImage').hidden = imageName !== '';
                image.alt = imageName === '' ? '' : option.dataset.name;
                image.src = imageName === '' ? '' : 'uploads/' + encodeURIComponent(imageName);
                download.hidden = imageName === '';
                download.href = imageName === '' ? '#' : 'uploads/' + encodeURIComponent(imageName);
                download.download = imageName === '' ? '' : imageName;

                const isArchived = option.dataset.status === 'Archived';
                confirmation.hidden = !isArchived;
                archivedCheck.checked = false;
            };

            select.addEventListener('change', updateProduct);
            currency.addEventListener('input', () => {
                if (!descriptionWasEdited) description.value = makeDescription(select.selectedOptions[0]);
            });
            description.addEventListener('input', () => { descriptionWasEdited = true; });

            document.querySelectorAll('[data-copy]').forEach((button) => {
                button.addEventListener('click', async () => {
                    const field = document.getElementById(button.dataset.copy);
                    let value = field.value.trim();
                    if (button.dataset.copy === 'listingPrice') {
                        value = field.value.trim() + (currency.value.trim() ? ' ' + currency.value.trim() : '');
                    }
                    try {
                        await navigator.clipboard.writeText(value);
                        document.getElementById('copyStatus').textContent = 'Copied.';
                    } catch (error) {
                        field.focus();
                        field.select();
                        document.getElementById('copyStatus').textContent = 'Copy was blocked. Press Ctrl+C to copy the selected text.';
                    }
                });
            });

            document.getElementById('openMarketplace').addEventListener('click', () => {
                const option = select.selectedOptions[0];
                if (option.dataset.status === 'Archived' && !archivedCheck.checked) {
                    confirmation.hidden = false;
                    archivedCheck.focus();
                    return;
                }
                window.open('https://www.facebook.com/marketplace/create/item/', '_blank', 'noopener');
            });

            updateProduct();
        })();
    </script>
    <?php endif; ?>
</body>
</html>
