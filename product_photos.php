<?php
require_once __DIR__ . '/config/session.php';
require_once __DIR__ . '/includes/catalogue.php';
requireRole(['admin', 'manager']);

$db = commDb();
$settings = catalogueSettings();
$isAdmin = isAdmin();
$e = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

$rows = $db->query(
    "SELECT p.id, p.product_name, p.price, p.stock_quantity, p.is_active, p.image, c.name AS category_name
     FROM products p LEFT JOIN categories c ON c.id = p.category_id
     ORDER BY p.is_active DESC, (p.stock_quantity > 0) DESC, p.product_name"
)->fetchAll();
$products = [];
$stats = ['total' => 0, 'with' => 0, 'missing' => 0, 'visible' => 0, 'archived' => 0, 'broken' => 0];
foreach ($rows as $r) {
    $has = catalogueImagePath($r['image']) !== null;
    $broken = !$has && !empty($r['image']);
    $inCatalogue = (int)$r['is_active'] === 1 && (int)$r['stock_quantity'] > 0 && ($has || !$settings['require_photo']);
    $products[] = [
        'id' => (int)$r['id'],
        'name' => $r['product_name'],
        'category' => $r['category_name'] ?: 'Uncategorised',
        'stock' => (int)$r['stock_quantity'],
        'active' => (int)$r['is_active'] === 1,
        'photo' => $has,
        'broken' => $broken,
        'visible' => $inCatalogue,
    ];
    $stats['total']++;
    $has ? $stats['with']++ : $stats['missing']++;
    $stats['broken'] += $broken ? 1 : 0;
    $stats['visible'] += $inCatalogue ? 1 : 0;
    $stats['archived'] += (int)$r['is_active'] === 1 ? 0 : 1;
}
$coverage = $stats['total'] ? round($stats['with'] / $stats['total'] * 100) : 0;
$catalogueUrl = catalogueUrl();
$publicReady = strpos((string)commConfig('APP_BASE_URL'), 'https://') === 0;

$page_title = 'Product Photos & Catalogue — Classic POS';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<?php include __DIR__ . '/includes/head.php'; ?>
<style>
  .pp { display: grid; gap: 1.25rem; }
  .pp-hero {
    border-radius: var(--border-radius-xl); padding: 1.6rem 1.9rem; color: #fff; position: relative; overflow: hidden;
    background: linear-gradient(115deg, #312e81 0%, #4f46e5 28%, #7c3aed 55%, #a21caf 80%, #db2777 100%);
    display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 1rem;
    box-shadow: 0 24px 50px -24px rgba(124,58,237,.75);
  }
  .pp-hero::after { content: ''; position: absolute; width: 300px; height: 300px; right: -80px; top: -140px; border-radius: 50%; background: rgba(255,255,255,.12); }
  .pp-hero > * { position: relative; z-index: 1; }
  .pp-hero h1 { font-size: clamp(1.35rem, 2.4vw, 1.9rem); font-weight: 800; margin: 0 0 .25rem; color: #fff; }
  .pp-hero p { margin: 0; color: rgba(255,255,255,.9); max-width: 60ch; }
  .pp-hero .btn { border-radius: 999px; font-weight: 700; }
  .pp-hero .btn-light { color: #6d28d9; }
  .pp-hero .btn-ghost { color: #fff; border: 1px solid rgba(255,255,255,.5); background: rgba(255,255,255,.14); }
  .pp-hero .btn-ghost:hover { background: rgba(255,255,255,.26); color: #fff; }

  .pp-stats { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 1rem; }
  .pp-stat { border-radius: var(--border-radius-lg); padding: 1.1rem 1.2rem; color: #fff; position: relative; overflow: hidden; }
  .pp-stat::after { content: ''; position: absolute; width: 130px; height: 130px; border-radius: 50%; right: -40px; bottom: -60px; background: rgba(255,255,255,.14); }
  .pp-stat .lbl { font-size: .8rem; font-weight: 700; opacity: .92; }
  .pp-stat .val { font-size: 1.8rem; font-weight: 800; line-height: 1.1; margin-top: .35rem; }
  .pp-stat .sub { font-size: .76rem; opacity: .88; margin-top: .25rem; }
  .pp-bar { height: 8px; border-radius: 999px; background: rgba(255,255,255,.25); margin-top: .6rem; overflow: hidden; position: relative; z-index: 1; }
  .pp-bar span { display: block; height: 100%; background: #a7f3d0; border-radius: 999px; }

  .pp-panel { background: var(--bg-card); border: 1px solid var(--border-subtle); border-radius: var(--border-radius-lg); padding: 1.2rem 1.25rem; min-width: 0; }
  .pp-panel h2 { font-size: 1rem; font-weight: 800; margin: 0 0 .2rem; display: flex; align-items: center; gap: .55rem; color: var(--text-primary); }
  .pp-panel h2 i { width: 30px; height: 30px; border-radius: 9px; display: grid; place-items: center; color: #fff; font-size: .9rem; background: linear-gradient(135deg, #7c3aed, #a855f7); }
  .pp-sub { font-size: .8rem; color: var(--text-muted); margin-bottom: .9rem; }
  .pp-row { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1.4fr); gap: 1.25rem; }
  .pp-share { display: grid; grid-template-columns: auto 1fr; gap: 1.1rem; align-items: center; }
  .pp-qr { background: #fff; padding: 10px; border-radius: 14px; width: 152px; height: 152px; display: grid; place-items: center; }
  .pp-url { display: flex; gap: .4rem; }
  .pp-url input { font-family: ui-monospace, monospace; font-size: .8rem; }
  .pp-live { display: inline-flex; align-items: center; gap: .4rem; font-size: .75rem; font-weight: 800; padding: .2rem .65rem; border-radius: 999px; }
  .pp-live.on { background: #d1fae5; color: #047857; }
  .pp-live.off { background: #e2e8f0; color: #475569; }
  .pp-form label { font-size: .8rem; color: var(--text-secondary); font-weight: 600; }
  .pp-form .form-check-label { font-weight: 500; color: var(--text-primary); }

  .pp-tools { display: flex; flex-wrap: wrap; gap: .6rem; align-items: center; margin-bottom: 1rem; }
  .pp-tools .search { flex: 1 1 240px; }
  .pp-tab { border: 1px solid var(--border-default); background: transparent; color: var(--text-secondary); border-radius: 999px; padding: .3rem .85rem; font-size: .8rem; font-weight: 700; }
  .pp-tab.active { background: linear-gradient(135deg, #6d28d9, #db2777); border-color: transparent; color: #fff; }
  .pp-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(180px, 1fr)); gap: 1rem; }
  .pp-tile { background: var(--bg-surface); border: 1px solid var(--border-subtle); border-radius: 16px; overflow: hidden; display: flex; flex-direction: column; transition: transform .2s, border-color .2s; }
  .pp-tile:hover { transform: translateY(-3px); border-color: var(--border-strong); }
  .pp-tile.drag { border-color: #a855f7; box-shadow: 0 0 0 3px rgba(168,85,247,.35); }
  .pp-img { aspect-ratio: 1/1; background: #f8fafc; display: grid; place-items: center; position: relative; }
  .pp-img img { width: 100%; height: 100%; object-fit: contain; padding: 10px; }
  .pp-none { width: 100%; height: 100%; display: grid; place-items: center; text-align: center; color: #64748b; font-size: .78rem; font-weight: 600; background: repeating-linear-gradient(45deg, #f1f5f9, #f1f5f9 10px, #f8fafc 10px, #f8fafc 20px); }
  .pp-none i { display: block; font-size: 1.8rem; color: #a855f7; margin-bottom: .2rem; }
  .pp-tag { position: absolute; top: 8px; left: 8px; font-size: .66rem; font-weight: 800; padding: .15rem .5rem; border-radius: 999px; }
  .t-live { background: #d1fae5; color: #047857; }
  .t-arch { background: #e2e8f0; color: #475569; }
  .t-out { background: #fce7f3; color: #9d174d; }
  .t-broken { background: #fee2e2; color: #b91c1c; top: auto; bottom: 8px; }
  .pp-body { padding: .7rem .8rem .8rem; display: grid; gap: .15rem; flex: 1; }
  .pp-name { font-size: .85rem; font-weight: 700; color: var(--text-primary); line-height: 1.25; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
  .pp-meta { font-size: .72rem; color: var(--text-muted); }
  .pp-actions { display: flex; gap: .4rem; margin-top: .5rem; }
  .pp-actions .btn { flex: 1; font-size: .75rem; font-weight: 700; border-radius: 10px; padding: .3rem .4rem; }
  .pp-upload { background: linear-gradient(135deg, #6d28d9, #a855f7); color: #fff; border: 0; }
  .pp-upload:hover { color: #fff; filter: brightness(1.1); }
  .pp-empty { grid-column: 1/-1; text-align: center; padding: 2rem; color: var(--text-muted); }

  @media (max-width: 1199px) { .pp-row { grid-template-columns: 1fr; } .pp-stats { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
  @media (max-width: 576px) { .pp-stats { grid-template-columns: 1fr 1fr; } .pp-share { grid-template-columns: 1fr; justify-items: start; } .pp-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } .pp-hero { padding: 1.2rem; } }
</style>
</head>
<body>
<?php include __DIR__ . '/includes/navbar.php'; ?>
<div class="container-fluid">
<?php include __DIR__ . '/includes/sidebar.php'; ?>
<main id="mainContent">
<div class="pp">
  <section class="pp-hero">
    <div>
      <h1><i class="bi bi-images"></i> Product Photos &amp; Catalogue</h1>
      <p>Add pictures to your products so customers can see exactly what you have in stock — in your online catalogue and in WhatsApp or Messenger replies.</p>
    </div>
    <div class="d-flex flex-wrap gap-2">
      <a class="btn btn-light btn-sm" href="catalogue.php" target="_blank" rel="noopener"><i class="bi bi-shop"></i> <?php echo $settings['enabled'] ? 'Open catalogue' : 'Preview catalogue'; ?></a>
      <a class="btn btn-ghost btn-sm" href="products.php"><i class="bi bi-box-seam"></i> Products</a>
    </div>
  </section>

  <div id="ppStatus" class="alert" role="status" hidden></div>

  <?php if ($stats['archived'] === $stats['total'] && $stats['total'] > 0): ?>
  <div class="alert alert-info mb-0">
    <strong>All <?php echo $stats['total']; ?> products are archived,</strong> so the catalogue currently shows no products.
    You can still add photos now — restore the products you sell on the <a href="products.php">Products</a> page and they will appear in the catalogue with their pictures.
  </div>
  <?php endif; ?>

  <section class="pp-stats" aria-label="Photo coverage">
    <div class="pp-stat" style="background:linear-gradient(135deg,#047857,#10b981)">
      <div class="lbl">Photo coverage</div><div class="val"><?php echo $coverage; ?>%</div>
      <div class="pp-bar"><span style="width:<?php echo $coverage; ?>%"></span></div>
    </div>
    <div class="pp-stat" style="background:linear-gradient(135deg,#4338ca,#8b5cf6)">
      <div class="lbl">With photos</div><div class="val"><?php echo $stats['with']; ?></div><div class="sub">of <?php echo $stats['total']; ?> products</div>
    </div>
    <div class="pp-stat" style="background:linear-gradient(135deg,#86198f,#db2777)">
      <div class="lbl">Missing photos</div><div class="val"><?php echo $stats['missing']; ?></div>
      <div class="sub"><?php echo $stats['broken'] ? $stats['broken'] . ' with a lost photo file' : 'Add them below'; ?></div>
    </div>
    <div class="pp-stat" style="background:linear-gradient(135deg,#0369a1,#06b6d4)">
      <div class="lbl">In customer catalogue</div><div class="val"><?php echo $stats['visible']; ?></div>
      <div class="sub"><?php echo $settings['enabled'] ? 'Catalogue is live' : 'Catalogue is switched off'; ?></div>
    </div>
  </section>

  <div class="pp-row">
    <section class="pp-panel">
      <h2><i class="bi bi-qr-code"></i> Share with customers
        <span class="pp-live <?php echo $settings['enabled'] ? 'on' : 'off'; ?> ms-auto"><span style="width:7px;height:7px;border-radius:50%;background:currentColor;display:inline-block"></span> <?php echo $settings['enabled'] ? 'Live' : 'Off'; ?></span>
      </h2>
      <div class="pp-sub">Post the link on Facebook, put it in your WhatsApp status, or print the QR code for your counter.</div>
      <div class="pp-share">
        <div class="pp-qr"><canvas id="ppQr" aria-label="QR code for the catalogue link"></canvas></div>
        <div class="d-grid gap-2" style="min-width:0">
          <div class="pp-url"><input class="form-control form-control-sm" id="ppUrl" readonly value="<?php echo $e($catalogueUrl); ?>"><button class="btn btn-sm btn-outline-secondary" type="button" id="ppCopy">Copy</button></div>
          <div class="d-flex gap-2 flex-wrap">
            <button class="btn btn-sm btn-outline-primary" type="button" id="ppQrDownload"><i class="bi bi-download"></i> Save QR</button>
            <button class="btn btn-sm btn-outline-secondary" type="button" onclick="window.print()"><i class="bi bi-printer"></i> Print</button>
          </div>
          <?php if (!$publicReady): ?>
          <div class="small text-muted">This link works for devices on your shop's network. For customers anywhere, host the POS on a public HTTPS address and set <code>APP_BASE_URL</code> (see Communication Settings).</div>
          <?php endif; ?>
        </div>
      </div>
    </section>

    <section class="pp-panel">
      <h2><i class="bi bi-sliders"></i> Catalogue settings</h2>
      <div class="pp-sub"><?php echo $isAdmin ? 'Choose what customers can see.' : 'Only administrators can change these settings.'; ?></div>
      <form id="ppSettings" class="pp-form row g-2">
        <fieldset class="contents" <?php echo $isAdmin ? '' : 'disabled'; ?> style="display:contents">
        <div class="col-12">
          <div class="form-check form-switch">
            <input class="form-check-input" type="checkbox" role="switch" id="catalogue_enabled" name="catalogue_enabled" value="1" <?php echo $settings['enabled'] ? 'checked' : ''; ?>>
            <label class="form-check-label fw-bold" for="catalogue_enabled">Customer catalogue is live (anyone with the link can view it)</label>
          </div>
        </div>
        <div class="col-md-6"><label for="catalogue_title">Shop name</label><input class="form-control form-control-sm" id="catalogue_title" name="catalogue_title" maxlength="80" value="<?php echo $e(commSetting('catalogue_title', '')); ?>" placeholder="<?php echo $e($settings['title']); ?>"></div>
        <div class="col-md-6"><label for="catalogue_whatsapp">WhatsApp number for "Ask" button</label><input class="form-control form-control-sm" id="catalogue_whatsapp" name="catalogue_whatsapp" inputmode="tel" maxlength="20" value="<?php echo $e(commSetting('catalogue_whatsapp', '')); ?>" placeholder="<?php echo $e($settings['whatsapp'] ?: 'e.g. 263771234567'); ?>"></div>
        <div class="col-12"><label for="catalogue_intro">Welcome message</label><input class="form-control form-control-sm" id="catalogue_intro" name="catalogue_intro" maxlength="200" value="<?php echo $e(commSetting('catalogue_intro', '')); ?>" placeholder="Browse what we currently have in stock."></div>
        <div class="col-md-6"><label for="catalogue_stock_display">Stock shown to customers</label>
          <select class="form-select form-select-sm" id="catalogue_stock_display" name="catalogue_stock_display">
            <option value="status" <?php echo $settings['stock_display'] === 'status' ? 'selected' : ''; ?>>"In stock" / "Only a few left"</option>
            <option value="exact" <?php echo $settings['stock_display'] === 'exact' ? 'selected' : ''; ?>>Exact quantity (e.g. "48 in stock")</option>
          </select>
        </div>
        <div class="col-md-6 d-grid align-content-end gap-1">
          <div class="form-check"><input class="form-check-input" type="checkbox" id="catalogue_show_prices" name="catalogue_show_prices" value="1" <?php echo $settings['show_prices'] ? 'checked' : ''; ?>><label class="form-check-label" for="catalogue_show_prices">Show prices</label></div>
          <div class="form-check"><input class="form-check-input" type="checkbox" id="catalogue_require_photo" name="catalogue_require_photo" value="1" <?php echo $settings['require_photo'] ? 'checked' : ''; ?>><label class="form-check-label" for="catalogue_require_photo">Only show products that have a photo</label></div>
        </div>
        <?php if ($isAdmin): ?><div class="col-12"><button class="btn btn-primary btn-sm" type="submit"><i class="bi bi-check2"></i> Save settings</button></div><?php endif; ?>
        </fieldset>
      </form>
      <div class="small text-muted mt-2">The catalogue only ever shows active, in-stock products with their selling price — never cost prices, suppliers or archived items.</div>
    </section>
  </div>

  <section class="pp-panel">
    <h2><i class="bi bi-camera"></i> Product photos</h2>
    <div class="pp-sub">Click <strong>Add photo</strong> (or drag a picture onto a product). JPG, PNG, GIF or WEBP up to 5 MB — large photos are resized automatically.</div>
    <div class="pp-tools">
      <input type="search" class="form-control form-control-sm search" id="ppSearch" placeholder="Search products…" aria-label="Search products">
      <button class="pp-tab <?php echo $stats['missing'] ? 'active' : ''; ?>" data-filter="missing" type="button">Missing photo (<?php echo $stats['missing']; ?>)</button>
      <button class="pp-tab" data-filter="with" type="button">Has photo (<?php echo $stats['with']; ?>)</button>
      <button class="pp-tab <?php echo $stats['missing'] ? '' : 'active'; ?>" data-filter="all" type="button">All (<?php echo $stats['total']; ?>)</button>
    </div>
    <div class="pp-grid" id="ppGrid"></div>
  </section>
</div>
</main>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/qrcode@1.5.1/build/qrcode.min.js"></script>
<script>
(function () {
  const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
  const products = <?php echo json_encode($products, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;
  const grid = document.getElementById('ppGrid');
  const statusBox = document.getElementById('ppStatus');
  let filter = document.querySelector('.pp-tab.active')?.dataset.filter || 'all';
  let q = '';

  function show(msg, type) {
    statusBox.className = 'alert alert-' + (type || 'success');
    statusBox.textContent = msg;
    statusBox.hidden = false;
    clearTimeout(show.t);
    show.t = setTimeout(() => { statusBox.hidden = true; }, 5000);
  }
  function el(tag, cls, text) { const n = document.createElement(tag); if (cls) n.className = cls; if (text !== undefined) n.textContent = text; return n; }

  async function post(data) {
    data.append('csrf_token', csrf);
    const res = await fetch('api/product_photo.php', { method: 'POST', body: data, credentials: 'same-origin', headers: { 'X-CSRF-Token': csrf } });
    let json = {};
    try { json = await res.json(); } catch (e) { json = { error: 'Unexpected server response.' }; }
    if (res.status === 401) location.href = 'login.php';
    return { ok: res.ok && json.ok, json };
  }

  async function upload(p, file, tile) {
    if (!file) return;
    if (!/^image\/(jpeg|png|gif|webp)$/.test(file.type)) { show('Please choose a JPG, PNG, GIF or WEBP picture.', 'warning'); return; }
    if (file.size > 5 * 1024 * 1024) { show('That photo is larger than 5 MB. Please choose a smaller one.', 'warning'); return; }
    tile.style.opacity = '.55';
    const fd = new FormData();
    fd.append('action', 'upload');
    fd.append('product_id', p.id);
    fd.append('image', file);
    const r = await post(fd);
    tile.style.opacity = '';
    if (!r.ok) { show(r.json.error || 'The photo could not be saved.', 'danger'); return; }
    p.photo = true; p.broken = false; p.v = Date.now();
    show(r.json.message);
    render();
  }

  async function remove(p, btn) {
    if (btn.dataset.confirm !== '1') {
      btn.dataset.confirm = '1';
      btn.textContent = 'Confirm';
      setTimeout(() => { btn.dataset.confirm = ''; btn.textContent = 'Remove'; }, 4000);
      return;
    }
    const fd = new FormData();
    fd.append('action', 'remove');
    fd.append('product_id', p.id);
    const r = await post(fd);
    if (!r.ok) { show(r.json.error || 'The photo could not be removed.', 'danger'); return; }
    p.photo = false; p.broken = false;
    show(r.json.message);
    render();
  }

  function tile(p) {
    const t = el('div', 'pp-tile');
    const img = el('div', 'pp-img');
    if (p.photo) {
      const im = el('img');
      im.src = 'catalogue_image.php?id=' + p.id + '&size=thumb' + (p.v ? '&v=' + p.v : '');
      im.alt = p.name;
      im.loading = 'lazy';
      img.appendChild(im);
    } else {
      const none = el('div', 'pp-none');
      none.append(el('i', 'bi bi-camera'), document.createTextNode('No photo yet'));
      img.appendChild(none);
    }
    const tag = !p.active ? ['t-arch', 'Archived'] : (p.stock <= 0 ? ['t-out', 'Out of stock'] : ['t-live', 'In catalogue']);
    img.appendChild(el('span', 'pp-tag ' + tag[0], tag[1]));
    if (p.broken) img.appendChild(el('span', 'pp-tag t-broken', 'Photo file missing'));

    const body = el('div', 'pp-body');
    body.append(el('div', 'pp-name', p.name), el('div', 'pp-meta', p.category + ' · ' + p.stock + ' in stock'));
    const actions = el('div', 'pp-actions');
    const input = el('input');
    input.type = 'file'; input.accept = 'image/jpeg,image/png,image/gif,image/webp'; input.hidden = true;
    input.addEventListener('change', () => upload(p, input.files[0], t));
    const up = el('button', 'btn pp-upload', p.photo ? 'Replace' : 'Add photo');
    up.type = 'button';
    up.setAttribute('aria-label', (p.photo ? 'Replace photo for ' : 'Add photo for ') + p.name);
    up.addEventListener('click', () => input.click());
    actions.append(input, up);
    if (p.photo) {
      const rm = el('button', 'btn btn-outline-danger', 'Remove');
      rm.type = 'button';
      rm.setAttribute('aria-label', 'Remove photo for ' + p.name);
      rm.addEventListener('click', () => remove(p, rm));
      actions.appendChild(rm);
    }
    body.appendChild(actions);
    t.append(img, body);

    t.addEventListener('dragover', (e) => { e.preventDefault(); t.classList.add('drag'); });
    t.addEventListener('dragleave', () => t.classList.remove('drag'));
    t.addEventListener('drop', (e) => { e.preventDefault(); t.classList.remove('drag'); upload(p, e.dataTransfer.files[0], t); });
    return t;
  }

  function render() {
    const list = products.filter((p) =>
      (filter === 'all' || (filter === 'missing' ? !p.photo : p.photo)) &&
      (!q || (p.name + ' ' + p.category).toLowerCase().includes(q)));
    if (!list.length) {
      grid.replaceChildren(el('div', 'pp-empty', filter === 'missing' && !q ? 'Every product has a photo. 🎉' : 'No products match.'));
      return;
    }
    grid.replaceChildren(...list.map(tile));
  }

  document.querySelectorAll('.pp-tab').forEach((b) => b.addEventListener('click', () => {
    document.querySelectorAll('.pp-tab').forEach((x) => x.classList.toggle('active', x === b));
    filter = b.dataset.filter;
    render();
  }));
  let st;
  document.getElementById('ppSearch').addEventListener('input', (e) => { clearTimeout(st); st = setTimeout(() => { q = e.target.value.trim().toLowerCase(); render(); }, 150); });
  render();

  // Share link + QR
  const url = document.getElementById('ppUrl').value;
  const canvas = document.getElementById('ppQr');
  if (window.QRCode) QRCode.toCanvas(canvas, url, { width: 132, margin: 0, color: { dark: '#312e81', light: '#ffffff' } });
  document.getElementById('ppCopy').addEventListener('click', async (e) => {
    try { await navigator.clipboard.writeText(url); e.target.textContent = 'Copied'; } catch (err) { document.getElementById('ppUrl').select(); e.target.textContent = 'Ctrl+C'; }
    setTimeout(() => { e.target.textContent = 'Copy'; }, 2000);
  });
  document.getElementById('ppQrDownload').addEventListener('click', () => {
    if (!window.QRCode) return;
    QRCode.toDataURL(url, { width: 800, margin: 2, color: { dark: '#312e81', light: '#ffffff' } }, (err, data) => {
      if (err) return;
      const a = document.createElement('a');
      a.href = data; a.download = 'catalogue-qr.png'; a.click();
    });
  });

  // Settings
  const form = document.getElementById('ppSettings');
  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const fd = new FormData(form);
    fd.append('action', 'save_settings');
    const r = await post(fd);
    if (!r.ok) { show(r.json.error || 'Settings could not be saved.', 'danger'); return; }
    show(r.json.message);
    setTimeout(() => location.reload(), 1200);
  });
})();
</script>
</body>
</html>
