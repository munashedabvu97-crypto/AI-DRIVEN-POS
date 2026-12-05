<?php
/**
 * Checkout: the single selling screen. Scan or tap products, take payment, and complete the sale.
 * Completing a sale posts to create_invoice.php, which records the invoice, reduces stock with history,
 * updates the customer record and opens the printable receipt (view_invoice.php).
 */
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/session.php';
requireRole(['admin', 'manager', 'cashier']);

$db = (new Database())->getConnection();
$products = $db->query(
    "SELECT p.id, p.product_name, p.barcode, p.price, p.stock_quantity, p.image, c.name AS category_name
     FROM products p
     LEFT JOIN categories c ON c.id = p.category_id
     WHERE p.is_active = 1
     ORDER BY p.product_name"
)->fetchAll(PDO::FETCH_ASSOC);

$csrf = generateCSRFToken();
$canDiscount = !hasRole(['cashier']);
$page_title = 'Checkout — Classic POS';
$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$productData = array_map(static fn(array $p): array => [
    'id' => (int)$p['id'],
    'name' => (string)$p['product_name'],
    'category' => (string)($p['category_name'] ?? ''),
    'price' => (float)$p['price'],
    'stock' => (int)$p['stock_quantity'],
    'barcode' => (string)($p['barcode'] ?? ''),
    'image' => $p['image'] ? basename((string)$p['image']) : '',
], $products);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php include __DIR__ . '/includes/head.php'; ?>
    <style>
        .co-wrap { display: grid; grid-template-columns: minmax(0, 1fr) 340px; gap: 1rem; align-items: start; }
        .co-card { background: var(--surface-2, #fff); border: 1px solid var(--bs-border-color, #dee2e6); border-radius: 12px; padding: 1rem; }
        .co-scan { display: flex; gap: .5rem; align-items: center; }
        .co-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: .5rem; margin-top: .75rem; max-height: 60vh; overflow-y: auto; }
        .co-tile { text-align: left; border: 1px solid var(--bs-border-color, #dee2e6); border-radius: .5rem; padding: .6rem; background: transparent; color: inherit; }
        .co-tile:hover:not(:disabled) { border-color: var(--bs-primary, #0d6efd); }
        .co-tile:disabled { opacity: .45; cursor: not-allowed; }
        .co-tile .n { font-weight: 500; font-size: .9rem; }
        .co-tile .m { color: var(--bs-secondary-color, #6c757d); font-size: .78rem; }
        .co-line { display: grid; grid-template-columns: 1fr auto auto; gap: .5rem; align-items: center; padding: .5rem 0; border-bottom: 1px solid var(--bs-border-color, #dee2e6); }
        .co-qty { display: inline-flex; align-items: center; gap: .35rem; }
        .co-qty button { width: 28px; height: 28px; border: 1px solid var(--bs-border-color, #dee2e6); background: transparent; border-radius: .375rem; }
        .co-total { display: flex; justify-content: space-between; font-size: 1.4rem; font-weight: 500; padding-top: .5rem; border-top: 1px solid var(--bs-border-color, #dee2e6); margin-top: .5rem; }
        .co-pay .btn { flex: 1; }
        @media (max-width: 900px) { .co-wrap { grid-template-columns: 1fr; } .co-grid { max-height: none; } }
    </style>
</head>
<body>
    <?php include __DIR__ . '/includes/navbar.php'; ?>
    <div class="container-fluid">
        <?php include __DIR__ . '/includes/sidebar.php'; ?>
        <main id="mainContent">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
                <h1 class="h3 mb-0"><i class="bi bi-cart3"></i> Checkout</h1>
                <div class="d-flex gap-2">
                    <button type="button" class="btn btn-outline-secondary btn-sm" id="heldBtn" hidden></button>
                    <a class="btn btn-outline-secondary btn-sm" href="invoices.php">Past invoices</a>
                </div>
            </div>

            <div id="formError" class="alert alert-danger" role="alert" hidden></div>

            <div class="co-wrap">
                <section class="co-card" aria-label="Products">
                    <div class="co-scan">
                        <input type="search" class="form-control" id="search" placeholder="Scan a barcode, or type a name" autocomplete="off" aria-label="Search products">
                        <button type="button" class="btn btn-info" id="scanBtn"><i class="bi bi-upc-scan"></i> Scan</button>
                    </div>
                    <div class="co-grid" id="grid">
                        <?php foreach ($productData as $p): ?>
                            <button type="button" class="co-tile" data-id="<?php echo $p['id']; ?>" data-search="<?php echo $h(mb_strtolower($p['name'] . ' ' . $p['barcode'] . ' ' . $p['category'])); ?>" <?php echo $p['stock'] <= 0 ? 'disabled' : ''; ?>>
                                <div class="n"><?php echo $h($p['name']); ?></div>
                                <div class="m">$<?php echo number_format($p['price'], 2); ?> · <span class="<?php echo stockStatus($p['stock']) === 'in' ? 'text-success' : 'text-danger'; ?> fw-semibold"><?php echo $p['stock'] > 0 ? $p['stock'] . ' left · ' . stockLabel($p['stock']) : 'Out of stock'; ?></span></div>
                            </button>
                        <?php endforeach; ?>
                    </div>
                    <?php if (!$productData): ?>
                        <p class="text-muted mt-3 mb-0">No active products yet. Add products on the Database page.</p>
                    <?php endif; ?>
                </section>

                <section class="co-card" aria-label="Current sale">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <strong>Current sale</strong>
                        <button type="button" class="btn btn-link btn-sm p-0" id="clearBtn">Clear</button>
                    </div>
                    <div class="mb-2">
                        <input type="text" class="form-control form-control-sm" id="customerName" maxlength="255" placeholder="Customer name (optional)">
                    </div>
                    <div id="lines"></div>
                    <div id="emptyCart" class="text-muted small py-3 text-center">Scan or tap a product to add it.</div>

                    <div class="mt-2 small">
                        <div class="d-flex justify-content-between text-secondary"><span>Subtotal</span><span id="subtotal">$0.00</span></div>
                        <?php if ($canDiscount): ?>
                        <div class="d-flex justify-content-between align-items-center text-secondary mt-1">
                            <span>Discount</span>
                            <input type="number" class="form-control form-control-sm text-end" id="discount" value="0" min="0" step="0.01" style="max-width:110px" aria-label="Discount amount">
                        </div>
                        <?php endif; ?>
                    </div>
                    <div class="co-total"><span>Total</span><span id="total">$0.00</span></div>

                    <div class="co-pay btn-group w-100 mt-3" role="group" aria-label="Payment method">
                        <button type="button" class="btn btn-outline-primary active" data-pay="cash">Cash</button>
                        <button type="button" class="btn btn-outline-primary" data-pay="card">Card</button>
                        <button type="button" class="btn btn-outline-primary" data-pay="ecocash">EcoCash</button>
                    </div>
                    <div id="cashBox" class="mt-2">
                        <label class="form-label small mb-1" for="cashReceived">Cash received</label>
                        <input type="number" class="form-control" id="cashReceived" min="0" step="0.01" placeholder="0.00">
                        <div class="small mt-1">Change due: <strong id="change">$0.00</strong></div>
                    </div>

                    <button type="button" class="btn btn-primary w-100 mt-3" id="completeBtn" disabled>
                        <i class="bi bi-check-circle"></i> Complete sale
                    </button>
                    <div class="d-flex gap-2 mt-2">
                        <button type="button" class="btn btn-outline-secondary btn-sm flex-fill" id="holdBtn">Hold sale</button>
                    </div>
                </section>
            </div>

            <form method="POST" action="create_invoice.php" id="saleForm" hidden>
                <input type="hidden" name="csrf_token" value="<?php echo $h($csrf); ?>">
                <input type="hidden" name="action" value="create_invoice">
                <input type="hidden" name="items" id="fItems">
                <input type="hidden" name="customer_name" id="fCustomer">
                <input type="hidden" name="tax_rate" value="0">
                <input type="hidden" name="discount" id="fDiscount" value="0">
                <input type="hidden" name="payment_status" value="paid">
                <input type="hidden" name="quotation_id" id="fQuote" value="">
                <input type="hidden" name="payment_method" id="fPayment" value="cash">
            </form>
        </main>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="js/scanner.js?v=<?php echo filemtime(__DIR__ . '/js/scanner.js'); ?>"></script>
    <script>
    (() => {
        const PRODUCTS = <?php echo json_encode($productData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;
        const byId = new Map(PRODUCTS.map((p) => [p.id, p]));
        const CAN_DISCOUNT = <?php echo $canDiscount ? 'true' : 'false'; ?>;
        const HELD_KEY = 'pos_held_sales_v1';
        const PENDING_KEY = 'pos_pending_sale_v1';
        const $ = (id) => document.getElementById(id);
        const money = (n) => '$' + (Math.round(n * 100) / 100).toFixed(2);

        let cart = [];          // {id, qty}
        let payment = 'cash';

        const subtotal = () => cart.reduce((s, l) => s + byId.get(l.id).price * l.qty, 0);
        const discount = () => CAN_DISCOUNT ? Math.max(0, parseFloat($('discount').value) || 0) : 0;
        const total = () => Math.max(0, subtotal() - discount());

        function showError(msg) {
            const box = $('formError');
            box.textContent = msg;
            box.hidden = !msg;
            if (msg) window.scrollTo({ top: 0, behavior: 'smooth' });
        }

        function addItem(id, qty = 1) {
            const p = byId.get(id);
            if (!p) return showError('That product is not available for sale.');
            const line = cart.find((l) => l.id === id);
            const have = line ? line.qty : 0;
            if (have + qty > p.stock) return showError('Only ' + p.stock + ' × ' + p.name + ' in stock.');
            if (line) line.qty += qty; else cart.push({ id, qty });
            showError('');
            render();
        }

        function setQty(id, qty) {
            const p = byId.get(id);
            const line = cart.find((l) => l.id === id);
            if (!line) return;
            if (qty <= 0) cart = cart.filter((l) => l.id !== id);
            else if (qty > p.stock) return showError('Only ' + p.stock + ' × ' + p.name + ' in stock.');
            else line.qty = qty;
            showError('');
            render();
        }

        function render() {
            const lines = $('lines');
            lines.replaceChildren();
            cart.forEach((l) => {
                const p = byId.get(l.id);
                const row = document.createElement('div');
                row.className = 'co-line';
                const info = document.createElement('div');
                const name = document.createElement('div');
                name.textContent = p.name;
                const unit = document.createElement('div');
                unit.className = 'small text-muted';
                unit.textContent = money(p.price) + ' each';
                info.append(name, unit);
                const qty = document.createElement('div');
                qty.className = 'co-qty';
                const minus = document.createElement('button'); minus.type = 'button'; minus.textContent = '−'; minus.setAttribute('aria-label', 'Less ' + p.name);
                const count = document.createElement('span'); count.textContent = l.qty;
                const plus = document.createElement('button'); plus.type = 'button'; plus.textContent = '+'; plus.setAttribute('aria-label', 'More ' + p.name);
                minus.addEventListener('click', () => setQty(l.id, l.qty - 1));
                plus.addEventListener('click', () => setQty(l.id, l.qty + 1));
                qty.append(minus, count, plus);
                const amount = document.createElement('div');
                amount.textContent = money(p.price * l.qty);
                row.append(info, qty, amount);
                lines.append(row);
            });
            $('emptyCart').hidden = cart.length > 0;
            $('subtotal').textContent = money(subtotal());
            $('total').textContent = money(total());
            updateChange();
            $('completeBtn').disabled = cart.length === 0;
        }

        function updateChange() {
            const received = parseFloat($('cashReceived').value) || 0;
            $('change').textContent = payment === 'cash' ? money(Math.max(0, received - total())) : '—';
        }

        // Tiles and search
        $('grid').addEventListener('click', (e) => {
            const tile = e.target.closest('.co-tile');
            if (tile && !tile.disabled) addItem(parseInt(tile.dataset.id, 10));
        });
        $('search').addEventListener('input', () => {
            const q = $('search').value.trim().toLowerCase();
            document.querySelectorAll('#grid .co-tile').forEach((t) => { t.hidden = q !== '' && !t.dataset.search.includes(q); });
        });
        $('search').addEventListener('keydown', (e) => {
            if (e.key !== 'Enter') return;
            e.preventDefault();
            const q = $('search').value.trim().toLowerCase();
            if (!q) return;
            const exact = PRODUCTS.find((p) => p.barcode && p.barcode.toLowerCase() === q);
            const first = exact || PRODUCTS.find((p) => p.stock > 0 && p.name.toLowerCase().includes(q));
            if (first) { addItem(first.id); $('search').value = ''; document.querySelectorAll('#grid .co-tile').forEach((t) => { t.hidden = false; }); }
            else showError('No product matches "' + $('search').value.trim() + '".');
        });

        // Camera scanning: the scanner stays open so several items can be scanned in a row
        $('scanBtn').addEventListener('click', () => {
            POSScanner.open({
                title: 'Scan items to sell',
                hint: 'Scan each item. Scanning it again adds another.',
                manualLabel: 'Add',
                onScan(code, ctrl) {
                    ctrl.busy(true);
                    fetch('api/get_product_by_barcode.php?barcode=' + encodeURIComponent(code), { credentials: 'same-origin', cache: 'no-store' })
                        .then((r) => r.json().catch(() => ({ success: false })))
                        .then((data) => {
                            ctrl.busy(false);
                            if (data.success && data.product) {
                                const id = parseInt(data.product.id, 10);
                                const p = byId.get(id);
                                const have = (cart.find((l) => l.id === id) || { qty: 0 }).qty;
                                if (!p) ctrl.status('That product is not available for sale.', 'warning');
                                else if (have + 1 > p.stock) ctrl.status('Only ' + p.stock + ' × ' + p.name + ' in stock.', 'warning');
                                else { addItem(id); ctrl.status('✓ ' + p.name + ' added.', 'success'); }
                            } else {
                                ctrl.status(data.message || 'Product not found.', 'danger');
                            }
                            setTimeout(() => ctrl.resume(), 1000);
                        })
                        .catch(() => { ctrl.busy(false); ctrl.status('Network error. Scan again.', 'danger'); setTimeout(() => ctrl.resume(), 1000); });
                },
            });
        });

        // Payment
        document.querySelectorAll('[data-pay]').forEach((b) => b.addEventListener('click', () => {
            payment = b.dataset.pay;
            document.querySelectorAll('[data-pay]').forEach((x) => x.classList.toggle('active', x === b));
            $('cashBox').hidden = payment !== 'cash';
            updateChange();
        }));
        $('cashReceived').addEventListener('input', updateChange);
        if (CAN_DISCOUNT) $('discount').addEventListener('input', render);

        // Complete the sale through the existing invoice handler (stock, history, customer, receipt)
        $('completeBtn').addEventListener('click', () => {
            if (!cart.length) return;
            if (payment === 'cash') {
                const received = parseFloat($('cashReceived').value) || 0;
                if (received < total()) return showError('Cash received is less than the total.');
            }
            // Keep the sale in this browser so it can be restored if the save is refused.
            try {
                sessionStorage.setItem(PENDING_KEY, JSON.stringify({ cart, customer: $("customerName").value, discount: discount(), payment, cash: $("cashReceived").value, quote: $("fQuote").value }));
            } catch (e) { /* storage blocked: a refused save will need the sale re-entered */ }
            const btn = $('completeBtn');
            btn.disabled = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Completing…';
            $('fItems').value = JSON.stringify(cart.map((l) => ({ product_id: l.id, quantity: l.qty })));
            $('fCustomer').value = $('customerName').value.trim() || 'Walk-in customer';
            $('fDiscount').value = discount().toFixed(2);
            $('fPayment').value = payment;
            $('saleForm').submit();
        });

        // Hold and resume sales (kept in this browser)
        function heldSales() {
            try { return JSON.parse(localStorage.getItem(HELD_KEY) || '[]'); } catch (e) { return []; }
        }
        function saveHeld(list) {
            try { localStorage.setItem(HELD_KEY, JSON.stringify(list)); } catch (e) { showError('Held sales cannot be saved in this browser.'); }
            updateHeldButton();
        }
        function updateHeldButton() {
            const n = heldSales().length;
            $('heldBtn').hidden = n === 0;
            $('heldBtn').textContent = 'Held sales (' + n + ')';
        }
        $('holdBtn').addEventListener('click', () => {
            if (!cart.length) return showError('Nothing to hold. Add products first.');
            const list = heldSales();
            list.push({ at: new Date().toISOString(), customer: $('customerName').value.trim(), cart });
            saveHeld(list);
            cart = []; $('customerName').value = ''; $('cashReceived').value = '';
            render();
        });
        $('heldBtn').addEventListener('click', () => {
            const list = heldSales();
            if (!list.length) return;
            if (cart.length && !confirm('Replace the current sale with the last held sale? The current sale will be lost.')) return;
            const last = list.pop();
            cart = last.cart.filter((l) => byId.has(l.id));
            $('customerName').value = last.customer || '';
            saveHeld(list);
            render();
        });
        $('clearBtn').addEventListener('click', () => {
            if (cart.length && !confirm('Clear this sale?')) return;
            cart = []; $('customerName').value = ''; $('cashReceived').value = '';
            showError('');
            render();
        });

        // A refused save comes back here with ?error=… and the sale is restored
        const params = new URLSearchParams(location.search);
        const refused = params.get('error');
        let pending = null;
        try { pending = JSON.parse(sessionStorage.getItem(PENDING_KEY) || 'null'); sessionStorage.removeItem(PENDING_KEY); } catch (e) { pending = null; }
        if (refused) {
            showError(refused);
            history.replaceState(null, '', location.pathname);
            if (pending) {
                cart = (pending.cart || []).filter((l) => byId.has(l.id) && l.qty > 0 && l.qty <= byId.get(l.id).stock);
                $('customerName').value = pending.customer || '';
                if (CAN_DISCOUNT) $('discount').value = pending.discount || 0;
                $('cashReceived').value = pending.cash || '';
                $("fQuote").value = pending.quote || "";
                const chosen = document.querySelector('[data-pay="' + (pending.payment || 'cash') + '"]');
                if (chosen) chosen.click();
            }
        }

        // Converting an accepted quotation: its items and customer fill the sale
        const quoteParam = params.get('quote');
        if (quoteParam && /^\d+$/.test(quoteParam)) {
            fetch('api/quotations.php?id=' + encodeURIComponent(quoteParam), { credentials: 'same-origin', cache: 'no-store' })
                .then((r) => r.json())
                .then((d) => {
                    if (!d.success) return showError(d.message || 'The quotation could not be opened.');
                    const q = d.quotation;
                    if (q.status === 'converted') return showError(q.quote_number + ' has already been converted into a sale.');
                    if (q.status === 'declined') return showError(q.quote_number + ' was declined and cannot be converted.');
                    if (q.expired) return showError(q.quote_number + ' expired on ' + q.valid_until + '. Make a new quotation.');
                    const lines = q.items.map((i) => ({ id: parseInt(i.product_id, 10), qty: parseInt(i.quantity, 10) }));
                    const usable = lines.filter((l) => byId.has(l.id) && l.qty <= byId.get(l.id).stock);
                    cart = usable;
                    $('customerName').value = q.customer_name || '';
                    $('fQuote').value = q.id;
                    render();
                    if (usable.length < lines.length) {
                        showError('Some quoted products are no longer available or do not have enough stock. Check the sale before completing it.');
                    } else {
                        showError('');
                    }
                })
                .catch(() => showError('The quotation could not be opened. Check the connection and try again.'));
            history.replaceState(null, '', location.pathname);
        }

        updateHeldButton();
        render();
    })();
    </script>
</body>
</html>
