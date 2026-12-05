<?php
/**
 * Public customer catalogue — in-stock products with photos.
 * No login needed once an administrator switches it on (Product Photos page).
 * Shows only customer-safe information: name, category, photo, selling price (optional), availability.
 */

define('POS_PUBLIC_PAGE', true); // robots rules are set below (config/session.php)
ob_start();
require_once __DIR__ . '/config/session.php';
require_once __DIR__ . '/includes/catalogue.php';
require_once __DIR__ . '/includes/communication/auto_responder.php';
require_once __DIR__ . '/includes/seo.php';
ob_end_clean();

$settings = catalogueSettings();
$staff = isLoggedIn() && hasRole(['admin', 'manager']);
$available = $settings['enabled'] || $staff;
$products = $available ? catalogueProducts(commDb(), $settings) : [];
$categories = [];
foreach ($products as $p) {
    $categories[$p['category']] = ($categories[$p['category']] ?? 0) + 1;
}
ksort($categories);
$e = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$aiSettings = CommAutoResponder::settings();
$chatOn = $settings['enabled'] && $aiSettings['webchat_enabled']; // the chat API only answers while the catalogue is live
if (!$available) {
    http_response_code(404);
}

// Search engines: index the catalogue only while it is switched on for customers.
$indexable = $settings['enabled'];
seoRobotsHeader($indexable);
$seoTitle = $settings['title'] . ' — Shop In-Stock Products'
    . ($settings['location'] ? ' in ' . $settings['location'] : '');
$seoCategories = array_slice(array_keys($categories), 0, 6);
$seoDescription = $settings['intro'] . ' ' . count($products) . (count($products) === 1 ? ' product' : ' products') . ' in stock'
    . ($seoCategories ? ': ' . implode(', ', $seoCategories) : '') . '.'
    . ($settings['location'] ? ' Visit us in ' . $settings['location'] . '.' : '');
$seoImage = '';
$seoItems = [];
$priceCurrency = preg_match('/^[A-Z]{3}$/', (string)$settings['currency']) ? $settings['currency'] : null;
foreach (array_slice($products, 0, 100) as $i => $p) {
    $item = [
        '@type' => 'Product',
        'name' => $p['name'],
        'category' => $p['category'],
        'url' => seoUrl('catalogue.php') . '#product-' . $p['id'],
    ];
    if ($p['photo']) {
        $item['image'] = seoUrl('catalogue_image.php?id=' . $p['id'] . '&size=full');
        $seoImage = $seoImage ?: $item['image'];
    }
    if ($p['price'] !== null && $priceCurrency) {
        $item['offers'] = [
            '@type' => 'Offer',
            'price' => $p['price'],
            'priceCurrency' => $priceCurrency,
            'availability' => $p['low'] ? 'https://schema.org/LimitedAvailability' : 'https://schema.org/InStock',
            'url' => seoUrl('catalogue.php'),
        ];
    }
    $seoItems[] = ['@type' => 'ListItem', 'position' => $i + 1, 'item' => $item];
}
$seoStore = array_filter([
    '@context' => 'https://schema.org',
    '@type' => 'Store',
    'name' => $settings['title'],
    'url' => seoUrl('catalogue.php'),
    'description' => $settings['intro'],
    'address' => $settings['location'] ?: null,
    'telephone' => $settings['whatsapp'] ? '+' . $settings['whatsapp'] : null,
    'image' => $seoImage ?: null,
]);
$seoJsonLd = $available ? [$seoStore, [
    '@context' => 'https://schema.org',
    '@type' => 'ItemList',
    'name' => $settings['title'] . ' products',
    'numberOfItems' => count($products),
    'itemListElement' => $seoItems,
]] : [];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<meta name="theme-color" content="#4f46e5">
<title><?php echo $e($seoTitle); ?></title>
<?php seoHeadTags([
    'title' => $seoTitle,
    'description' => $seoDescription,
    'path' => 'catalogue.php',
    'index' => $indexable,
    'image' => $seoImage,
    'site_name' => $settings['title'],
    'json_ld' => $seoJsonLd,
]); ?>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
<style>
  :root {
    --ink: #0f172a; --ink-2: #475569; --ink-3: #94a3b8;
    --bg: #f5f6fb; --card: #ffffff; --line: #e7e9f3;
    --brand: #6d28d9; --brand-2: #db2777; --ok: #059669; --low: #7c3aed;
    --radius: 18px;
  }
  * { box-sizing: border-box; }
  body { margin: 0; font-family: 'Inter', system-ui, -apple-system, sans-serif; background: var(--bg); color: var(--ink); -webkit-font-smoothing: antialiased; }
  a { color: inherit; }
  .wrap { max-width: 1240px; margin: 0 auto; padding: 0 20px; }

  /* header */
  .hero {
    background: linear-gradient(115deg, #312e81 0%, #4f46e5 30%, #7c3aed 60%, #a21caf 85%, #db2777 100%);
    color: #fff; position: relative; overflow: hidden; padding: calc(28px + env(safe-area-inset-top, 0px)) 0 74px;
  }
  .hero::before, .hero::after { content: ''; position: absolute; border-radius: 50%; background: rgba(255,255,255,.1); pointer-events: none; }
  .hero::before { width: 380px; height: 380px; right: -110px; top: -170px; }
  .hero::after { width: 220px; height: 220px; left: 38%; bottom: -150px; background: rgba(255,255,255,.07); }
  .brand { display: flex; align-items: center; gap: 10px; font-weight: 800; font-size: 1rem; opacity: .95; }
  .brand i { width: 34px; height: 34px; border-radius: 11px; display: grid; place-items: center; background: rgba(255,255,255,.18); }
  .hero h1 { font-size: clamp(1.7rem, 4vw, 2.6rem); letter-spacing: -.03em; margin: 22px 0 8px; font-weight: 800; }
  .hero p { margin: 0; max-width: 60ch; color: rgba(255,255,255,.88); font-size: 1rem; }
  .meta { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 16px; }
  .meta span { display: inline-flex; align-items: center; gap: 6px; font-size: .8rem; font-weight: 600; padding: 6px 12px; border-radius: 999px; background: rgba(255,255,255,.16); }

  /* toolbar */
  .toolbar {
    position: relative; z-index: 2; margin-top: -46px; background: var(--card); border-radius: var(--radius);
    box-shadow: 0 18px 40px -22px rgba(49,46,129,.45); padding: 14px; display: grid; gap: 12px;
  }
  .search-row { display: flex; gap: 10px; flex-wrap: wrap; }
  .search { flex: 1 1 260px; position: relative; }
  .search i { position: absolute; left: 14px; top: 50%; transform: translateY(-50%); color: var(--ink-3); }
  .search input, .sort {
    width: 100%; height: 46px; border-radius: 12px; border: 1px solid var(--line); background: #fafbff; font: inherit; color: var(--ink); padding: 0 14px;
  }
  .search input { padding-left: 40px; }
  .search input:focus, .sort:focus { outline: 2px solid #c4b5fd; border-color: #8b5cf6; }
  .sort { flex: 0 0 auto; width: auto; min-width: 170px; }
  .chips { display: flex; gap: 8px; overflow-x: auto; padding-bottom: 2px; scrollbar-width: thin; }
  .chip {
    flex: 0 0 auto; border: 1px solid var(--line); background: #fff; color: var(--ink-2); border-radius: 999px;
    padding: 8px 14px; font: 600 .85rem 'Inter', sans-serif; cursor: pointer; transition: all .15s;
  }
  .chip b { color: var(--ink-3); font-weight: 700; margin-left: 4px; }
  .chip:hover { border-color: #c4b5fd; color: var(--brand); }
  .chip.active { background: linear-gradient(135deg, #6d28d9, #db2777); border-color: transparent; color: #fff; box-shadow: 0 8px 18px -10px rgba(109,40,217,.9); }
  .chip.active b { color: rgba(255,255,255,.8); }

  .count { margin: 22px 0 12px; color: var(--ink-2); font-size: .9rem; font-weight: 500; }

  /* grid */
  .grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 18px; padding-bottom: 48px; }
  .card {
    background: var(--card); border-radius: var(--radius); overflow: hidden; border: 1px solid var(--line);
    display: flex; flex-direction: column; cursor: pointer; text-align: left; padding: 0; font: inherit; color: inherit;
    transition: transform .2s ease, box-shadow .2s ease;
  }
  .card:hover, .card:focus-visible { transform: translateY(-4px); box-shadow: 0 22px 40px -24px rgba(49,46,129,.55); outline: none; }
  .ph { position: relative; aspect-ratio: 1 / 1; background: linear-gradient(180deg, #fafbff, #f1f2fa); display: grid; place-items: center; overflow: hidden; }
  .ph img { width: 100%; height: 100%; object-fit: contain; padding: 14px; transition: transform .35s ease; }
  .card:hover .ph img { transform: scale(1.05); }
  .noimg { width: 100%; height: 100%; display: grid; place-items: center; text-align: center; color: #fff; font-weight: 800; font-size: 2rem; }
  .noimg small { display: block; font-size: .72rem; font-weight: 600; opacity: .85; margin-top: 4px; }
  .badges { position: absolute; top: 10px; left: 10px; display: flex; gap: 6px; }
  .badge { font-size: .7rem; font-weight: 800; padding: 4px 9px; border-radius: 999px; letter-spacing: .02em; }
  .b-new { background: #ede9fe; color: #5b21b6; }
  .b-low { background: #fce7f3; color: #9d174d; }
  .body { padding: 14px 16px 16px; display: grid; gap: 4px; flex: 1; }
  .cat { font-size: .72rem; font-weight: 700; text-transform: uppercase; letter-spacing: .06em; color: var(--brand); }
  .name { font-weight: 700; font-size: .98rem; line-height: 1.3; color: var(--ink); }
  .foot { display: flex; align-items: center; justify-content: space-between; gap: 8px; margin-top: auto; padding-top: 10px; }
  .price { font-weight: 800; font-size: 1.08rem; color: var(--ink); }
  .avail { font-size: .76rem; font-weight: 700; color: var(--ok); display: inline-flex; align-items: center; gap: 5px; white-space: nowrap; }
  .avail::before { content: ''; width: 7px; height: 7px; border-radius: 50%; background: currentColor; }
  .avail.low { color: var(--low); }

  .empty { text-align: center; padding: 70px 20px; color: var(--ink-2); }
  .empty i { font-size: 2.4rem; display: grid; place-items: center; width: 74px; height: 74px; margin: 0 auto 14px; border-radius: 22px; color: #fff; background: linear-gradient(135deg, #6d28d9, #db2777); }
  .empty h2 { color: var(--ink); margin: 0 0 6px; font-size: 1.2rem; }

  .staff-bar { background: #1e1b4b; color: #e0e7ff; font-size: .85rem; padding: 10px 0; }
  .staff-bar a { color: #f0abfc; font-weight: 700; }

  /* modal */
  .modal { position: fixed; inset: 0; background: rgba(15,23,42,.6); backdrop-filter: blur(4px); display: grid; place-items: center; padding: 18px; z-index: 50; }
  .modal[hidden] { display: none; }
  .sheet { background: #fff; border-radius: 22px; width: min(860px, 100%); max-height: calc(100vh - 36px); overflow: auto; display: grid; grid-template-columns: 1.1fr 1fr; position: relative; }
  .sheet .ph { aspect-ratio: auto; min-height: 340px; }
  .sheet .ph img { padding: 26px; }
  .detail { padding: 28px 26px; display: grid; gap: 10px; align-content: start; }
  .detail h2 { margin: 0; font-size: 1.45rem; letter-spacing: -.02em; }
  .detail .price { font-size: 1.6rem; }
  .close { position: absolute; top: 12px; right: 12px; width: 38px; height: 38px; border-radius: 50%; border: 0; background: #f1f5f9; cursor: pointer; font-size: 1.1rem; z-index: 2; }
  .wa {
    display: inline-flex; align-items: center; justify-content: center; gap: 8px; margin-top: 8px; height: 50px; border-radius: 14px;
    background: #22c55e; color: #fff; font-weight: 800; text-decoration: none; box-shadow: 0 12px 24px -14px rgba(34,197,94,.9);
  }
  .wa:hover { background: #16a34a; }
  .note { font-size: .8rem; color: var(--ink-3); }
  footer { text-align: center; color: var(--ink-3); font-size: .8rem; padding: 0 0 calc(30px + env(safe-area-inset-bottom, 0px)); }

  /* chat assistant */
  .chat-fab {
    position: fixed; right: 20px; bottom: calc(20px + env(safe-area-inset-bottom, 0px)); z-index: 40; border: 0; cursor: pointer;
    display: inline-flex; align-items: center; gap: 10px; height: 56px; padding: 0 20px 0 16px; border-radius: 999px; color: #fff; font: 700 .95rem 'Inter', sans-serif;
    background: linear-gradient(135deg, #4f46e5, #7c3aed 55%, #db2777); box-shadow: 0 16px 34px -14px rgba(109,40,217,.9);
  }
  .chat-fab i { font-size: 1.3rem; }
  .chat-fab[hidden] { display: none; }
  .chat {
    position: fixed; right: 20px; bottom: calc(20px + env(safe-area-inset-bottom, 0px)); z-index: 45; width: min(390px, calc(100vw - 24px));
    height: min(600px, calc(100vh - 40px)); background: #fff; border-radius: 22px; box-shadow: 0 30px 60px -20px rgba(15,23,42,.45);
    display: flex; flex-direction: column; overflow: hidden;
  }
  .chat[hidden] { display: none; }
  .chat-head { padding: 14px 16px; color: #fff; display: flex; align-items: center; gap: 10px; background: linear-gradient(115deg, #312e81, #4f46e5 40%, #7c3aed 75%, #db2777); }
  .chat-av { width: 38px; height: 38px; border-radius: 12px; display: grid; place-items: center; background: rgba(255,255,255,.2); font-size: 1.15rem; }
  .chat-head b { display: block; font-size: .95rem; }
  .chat-head small { opacity: .85; font-size: .75rem; }
  .chat-x { margin-left: auto; border: 0; background: rgba(255,255,255,.18); color: #fff; width: 34px; height: 34px; border-radius: 50%; cursor: pointer; }
  .chat-log { flex: 1; overflow-y: auto; padding: 16px; display: flex; flex-direction: column; gap: 10px; background: #f8f9fd; }
  .bubble { max-width: 85%; padding: 10px 13px; border-radius: 16px; font-size: .9rem; line-height: 1.45; white-space: pre-wrap; word-wrap: break-word; }
  .bubble.bot { background: #fff; border: 1px solid var(--line); color: var(--ink); align-self: flex-start; border-bottom-left-radius: 5px; }
  .bubble.me { background: linear-gradient(135deg, #6d28d9, #a855f7); color: #fff; align-self: flex-end; border-bottom-right-radius: 5px; }
  .bubble.typing { color: var(--ink-3); font-style: italic; }
  .chat-cards { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; align-self: stretch; }
  .chat-card { border: 1px solid var(--line); background: #fff; border-radius: 12px; padding: 6px; cursor: pointer; text-align: left; font: inherit; color: inherit; }
  .chat-card .ph { aspect-ratio: 1/1; border-radius: 8px; }
  .chat-card .ph img { padding: 6px; }
  .chat-card .noimg { font-size: 1.2rem; }
  .chat-card .noimg small { display: none; }
  .chat-card b { display: block; font-size: .76rem; line-height: 1.25; margin-top: 5px; }
  .chat-card span { font-size: .72rem; color: var(--ink-2); }
  .chat-wa { align-self: flex-start; display: inline-flex; align-items: center; gap: 6px; background: #22c55e; color: #fff; text-decoration: none; font-weight: 700; font-size: .85rem; padding: 8px 14px; border-radius: 999px; }
  .chat-quick { display: flex; flex-wrap: wrap; gap: 6px; }
  .chat-quick button { border: 1px solid #ddd6fe; background: #f5f3ff; color: #5b21b6; border-radius: 999px; padding: 6px 11px; font: 600 .78rem 'Inter', sans-serif; cursor: pointer; }
  .chat-form { display: flex; gap: 8px; padding: 12px; border-top: 1px solid var(--line); background: #fff; }
  .chat-form input { flex: 1; height: 44px; border-radius: 12px; border: 1px solid var(--line); padding: 0 12px; font: inherit; }
  .chat-form input:focus { outline: 2px solid #c4b5fd; border-color: #8b5cf6; }
  .chat-form button { width: 44px; height: 44px; border-radius: 12px; border: 0; color: #fff; background: linear-gradient(135deg, #6d28d9, #db2777); cursor: pointer; font-size: 1.05rem; }
  .chat-note { font-size: .68rem; color: var(--ink-3); text-align: center; padding: 0 12px 8px; background: #fff; }
  @media (max-width: 700px) { .chat { right: 12px; bottom: 12px; } .chat-fab span { display: none; } .chat-fab { padding: 0 16px; } }

  @media (max-width: 700px) {
    .sheet { grid-template-columns: 1fr; }
    .sheet .ph { min-height: 260px; }
    .grid { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
    .body { padding: 10px 12px 12px; }
    .name { font-size: .88rem; }
    .price { font-size: .95rem; }
    .foot { flex-direction: column; align-items: flex-start; gap: 4px; }
    .sort { width: 100%; }
  }
</style>
</head>
<body>
<?php if ($staff && !$settings['enabled']): ?>
  <div class="staff-bar"><div class="wrap">
    <i class="bi bi-eye"></i> Staff preview — the catalogue is switched <strong>off</strong>, so customers cannot see this page yet.
    <a href="product_photos.php">Turn it on in Product Photos</a>
  </div></div>
<?php endif; ?>

<header class="hero">
  <div class="wrap">
    <div class="brand"><i class="bi bi-bag-heart"></i> <?php echo $e($settings['title']); ?></div>
    <h1>Shop what's in stock<?php echo $settings['location'] ? ' in ' . $e($settings['location']) : ''; ?></h1>
    <p><?php echo $e($settings['intro']); ?></p>
    <div class="meta">
      <?php if ($available): ?><span><i class="bi bi-box-seam"></i> <?php echo count($products); ?> products available</span><?php endif; ?>
      <?php if ($settings['location']): ?><span><i class="bi bi-geo-alt"></i> <?php echo $e($settings['location']); ?></span><?php endif; ?>
      <?php if ($settings['hours']): ?><span><i class="bi bi-clock"></i> <?php echo $e($settings['hours']); ?></span><?php endif; ?>
    </div>
  </div>
</header>

<main class="wrap">
<?php if (!$available): ?>
  <div class="toolbar"><div class="empty">
    <i class="bi bi-shop"></i>
    <h2>Catalogue not available</h2>
    <p>Our online catalogue isn't open right now. Please contact us directly for product information.</p>
  </div></div>
<?php else: ?>
  <div class="toolbar">
    <div class="search-row">
      <label class="search">
        <i class="bi bi-search" aria-hidden="true"></i>
        <input type="search" id="q" placeholder="Search products…" aria-label="Search products" autocomplete="off">
      </label>
      <select class="sort" id="sort" aria-label="Sort products">
        <option value="name">Sort: Name A–Z</option>
        <?php if ($settings['show_prices']): ?>
        <option value="price-asc">Price: low to high</option>
        <option value="price-desc">Price: high to low</option>
        <?php endif; ?>
        <option value="new">Newest first</option>
      </select>
    </div>
    <div class="chips" role="tablist" aria-label="Categories">
      <button class="chip active" data-cat="" type="button">All <b><?php echo count($products); ?></b></button>
      <?php foreach ($categories as $name => $n): ?>
        <button class="chip" data-cat="<?php echo $e($name); ?>" type="button"><?php echo $e($name); ?> <b><?php echo $n; ?></b></button>
      <?php endforeach; ?>
    </div>
  </div>
  <div class="count" id="count" aria-live="polite"></div>
  <div class="grid" id="grid"></div>
  <noscript>
    <ul class="noscript-list">
      <?php foreach ($products as $p): ?>
        <li id="product-<?php echo (int)$p['id']; ?>"><?php echo $e($p['name']); ?> — <?php echo $e($p['category']); ?><?php
          echo $p['price'] !== null ? ' — ' . $e($settings['currency']) . ' ' . $e($p['price']) : ''; ?></li>
      <?php endforeach; ?>
    </ul>
  </noscript>
<?php endif; ?>
</main>

<div class="modal" id="modal" hidden role="dialog" aria-modal="true" aria-labelledby="mName">
  <div class="sheet">
    <button class="close" type="button" id="mClose" aria-label="Close"><i class="bi bi-x-lg"></i></button>
    <div class="ph" id="mPh"></div>
    <div class="detail">
      <div class="cat" id="mCat"></div>
      <h2 id="mName"></h2>
      <div class="price" id="mPrice"></div>
      <div class="avail" id="mAvail"></div>
      <a class="wa" id="mWa" target="_blank" rel="noopener" hidden><i class="bi bi-whatsapp"></i> Ask about this on WhatsApp</a>
      <div class="note">Prices and availability are taken from our live stock records and may change. Please confirm before visiting.</div>
    </div>
  </div>
</div>

<footer>© <?php echo date('Y'); ?> <?php echo $e($settings['title']); ?></footer>

<?php if ($chatOn): ?>
<button class="chat-fab" id="chatFab" type="button" aria-label="Chat with our assistant"><i class="bi bi-chat-heart-fill"></i><span>Ask us anything</span></button>
<section class="chat" id="chat" hidden role="dialog" aria-label="Chat with <?php echo $e($aiSettings['name']); ?>">
  <div class="chat-head">
    <div class="chat-av"><i class="bi bi-stars"></i></div>
    <div><b><?php echo $e($aiSettings['name']); ?></b><small>Automated assistant · answers from our live stock</small></div>
    <button class="chat-x" id="chatClose" type="button" aria-label="Close chat"><i class="bi bi-x-lg"></i></button>
  </div>
  <div class="chat-log" id="chatLog" aria-live="polite"></div>
  <form class="chat-form" id="chatForm">
    <input id="chatInput" maxlength="500" autocomplete="off" placeholder="Type your question…" aria-label="Your message">
    <button type="submit" aria-label="Send"><i class="bi bi-send-fill"></i></button>
  </form>
  <div class="chat-note">Automated replies from our stock records. For orders, payments or anything else, our team is available on WhatsApp.</div>
</section>
<?php endif; ?>

<script>
(function () {
  const products = <?php echo json_encode($products, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;
  const currency = <?php echo json_encode($settings['currency']); ?>;
  const whatsapp = <?php echo json_encode($settings['whatsapp']); ?>;
  const grid = document.getElementById('grid');
  if (!grid) return;
  const state = { q: '', cat: '', sort: 'name' };
  const palette = [['#6d28d9', '#a855f7'], ['#0284c7', '#22d3ee'], ['#059669', '#34d399'], ['#be185d', '#f472b6'], ['#4338ca', '#818cf8'], ['#0f766e', '#2dd4bf']];
  const fmt = (p) => p === null ? '' : currency + ' ' + Number(p).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });

  function el(tag, cls, text) { const n = document.createElement(tag); if (cls) n.className = cls; if (text !== undefined) n.textContent = text; return n; }

  function photo(p, size) {
    const ph = el('div', 'ph');
    if (p.photo) {
      const img = el('img');
      img.src = 'catalogue_image.php?id=' + p.id + '&size=' + size;
      img.alt = p.name;
      img.loading = 'lazy';
      img.onerror = () => { img.replaceWith(placeholder(p)); };
      ph.appendChild(img);
    } else {
      ph.appendChild(placeholder(p));
    }
    return ph;
  }
  function placeholder(p) {
    const [a, b] = palette[p.category_id % palette.length];
    const box = el('div', 'noimg');
    box.style.background = 'linear-gradient(135deg,' + a + ',' + b + ')';
    const initials = p.name.split(/\s+/).slice(0, 2).map((w) => w[0] || '').join('').toUpperCase();
    box.appendChild(el('div', '', initials));
    box.firstChild.appendChild(el('small', '', 'Photo coming soon'));
    return box;
  }

  function card(p) {
    const c = el('button', 'card');
    c.type = 'button';
    c.setAttribute('aria-label', p.name + (p.price !== null ? ', ' + fmt(p.price) : '') + ', ' + p.availability);
    const ph = photo(p, 'thumb');
    const badges = el('div', 'badges');
    if (p.is_new) badges.appendChild(el('span', 'badge b-new', 'New'));
    if (p.low) badges.appendChild(el('span', 'badge b-low', 'Few left'));
    ph.appendChild(badges);
    const body = el('div', 'body');
    body.append(el('div', 'cat', p.category), el('div', 'name', p.name));
    const foot = el('div', 'foot');
    if (p.price !== null) foot.appendChild(el('span', 'price', fmt(p.price)));
    foot.appendChild(el('span', 'avail' + (p.low ? ' low' : ''), p.availability));
    body.appendChild(foot);
    c.append(ph, body);
    c.addEventListener('click', () => open(p));
    return c;
  }

  function render() {
    const q = state.q.toLowerCase();
    let list = products.filter((p) => (!state.cat || p.category === state.cat) && (!q || (p.name + ' ' + p.category).toLowerCase().includes(q)));
    const by = { 'name': (a, b) => a.name.localeCompare(b.name), 'price-asc': (a, b) => a.price - b.price, 'price-desc': (a, b) => b.price - a.price, 'new': (a, b) => b.id - a.id };
    list.sort(by[state.sort] || by.name);
    document.getElementById('count').textContent = list.length + ' product' + (list.length === 1 ? '' : 's') + (state.cat ? ' in ' + state.cat : '') + (q ? ' matching "' + state.q + '"' : '');
    if (!list.length) {
      const empty = el('div', 'empty');
      empty.style.gridColumn = '1 / -1';
      empty.append(el('i', 'bi bi-search'), el('h2', '', products.length ? 'No matching products' : 'No products to show yet'),
        el('p', '', products.length ? 'Try another search or category.' : 'Please check back soon or contact us for availability.'));
      grid.replaceChildren(empty);
      return;
    }
    grid.replaceChildren(...list.map(card));
  }

  const modal = document.getElementById('modal');
  function open(p) {
    document.getElementById('mPh').replaceWith(Object.assign(photo(p, 'full'), { id: 'mPh' }));
    document.getElementById('mCat').textContent = p.category;
    document.getElementById('mName').textContent = p.name;
    document.getElementById('mPrice').textContent = p.price !== null ? fmt(p.price) : 'Ask for price';
    const av = document.getElementById('mAvail');
    av.textContent = p.availability;
    av.className = 'avail' + (p.low ? ' low' : '');
    const wa = document.getElementById('mWa');
    if (whatsapp) {
      const msg = 'Hello, I saw "' + p.name + '"' + (p.price !== null ? ' (' + fmt(p.price) + ')' : '') + ' in your catalogue. Is it available?';
      wa.href = 'https://wa.me/' + whatsapp + '?text=' + encodeURIComponent(msg);
      wa.hidden = false;
    } else {
      wa.hidden = true;
    }
    modal.hidden = false;
    document.getElementById('mClose').focus();
  }
  function close() { modal.hidden = true; }
  document.getElementById('mClose').addEventListener('click', close);
  modal.addEventListener('click', (e) => { if (e.target === modal) close(); });
  document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && !modal.hidden) close(); });

  let t;
  document.getElementById('q').addEventListener('input', (e) => { clearTimeout(t); t = setTimeout(() => { state.q = e.target.value.trim(); render(); }, 150); });
  document.getElementById('sort').addEventListener('change', (e) => { state.sort = e.target.value; render(); });
  document.querySelectorAll('.chip').forEach((b) => b.addEventListener('click', () => {
    document.querySelectorAll('.chip').forEach((x) => x.classList.toggle('active', x === b));
    state.cat = b.dataset.cat;
    render();
  }));
  render();

  // ---------------- chat assistant ----------------
  const chat = document.getElementById('chat');
  if (chat) {
    const fab = document.getElementById('chatFab');
    const log = document.getElementById('chatLog');
    const input = document.getElementById('chatInput');
    let session = '';
    try { session = sessionStorage.getItem('cp_chat') || ''; } catch (e) { /* storage unavailable */ }
    if (!/^[a-f0-9]{32}$/.test(session)) {
      session = Array.from(crypto.getRandomValues(new Uint8Array(16)), (b) => b.toString(16).padStart(2, '0')).join('');
      try { sessionStorage.setItem('cp_chat', session); } catch (e) { /* ignore */ }
    }
    const byId = new Map(products.map((p) => [p.id, p]));
    const scroll = () => { log.scrollTop = log.scrollHeight; };
    const bubble = (text, who) => { const b = el('div', 'bubble ' + who, text); log.appendChild(b); scroll(); return b; };

    function greet() {
      bubble('Hi! 👋 I can tell you what we have in stock' + (<?php echo $settings['show_prices'] ? 'true' : 'false'; ?> ? ', prices' : '') + ' and show you photos. What are you looking for?', 'bot');
      const quick = el('div', 'chat-quick');
      ['What do you have in stock?', 'Opening hours', 'Where are you located?'].forEach((q) => {
        const b = el('button', '', q); b.type = 'button';
        b.addEventListener('click', () => { quick.remove(); send(q); });
        quick.appendChild(b);
      });
      log.appendChild(quick);
    }

    async function send(text) {
      bubble(text, 'me');
      const typing = bubble('Typing…', 'bot typing');
      let data;
      try {
        const res = await fetch('api/catalogue_chat.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ session_id: session, message: text }) });
        data = await res.json();
        if (!res.ok) throw new Error(data.error || 'error');
      } catch (err) {
        typing.remove();
        bubble((data && data.error) || 'Sorry, I could not answer right now. Please try again.', 'bot');
        return;
      }
      typing.remove();
      bubble(data.reply, 'bot');
      if (data.products && data.products.length) {
        const cards = el('div', 'chat-cards');
        data.products.forEach((cp) => {
          const p = byId.get(cp.id) || cp;
          const c = el('button', 'chat-card'); c.type = 'button';
          c.append(photo(Object.assign({ category_id: 0 }, p), 'thumb'), el('b', '', p.name), el('span', '', (p.price !== null && p.price !== undefined ? fmt(p.price) + ' · ' : '') + p.availability));
          c.addEventListener('click', () => { if (byId.has(cp.id)) open(byId.get(cp.id)); });
          cards.appendChild(c);
        });
        log.appendChild(cards);
      }
      if (data.whatsapp_url) {
        const a = el('a', 'chat-wa');
        a.href = data.whatsapp_url; a.target = '_blank'; a.rel = 'noopener';
        a.append(el('i', 'bi bi-whatsapp'), document.createTextNode(' Chat with our team'));
        log.appendChild(a);
      }
      scroll();
    }

    fab.addEventListener('click', () => { chat.hidden = false; fab.hidden = true; if (!log.children.length) greet(); input.focus(); });
    document.getElementById('chatClose').addEventListener('click', () => { chat.hidden = true; fab.hidden = false; });
    document.getElementById('chatForm').addEventListener('submit', (e) => {
      e.preventDefault();
      const text = input.value.trim();
      if (!text) return;
      input.value = '';
      send(text.slice(0, 500));
    });
  }
})();
</script>
</body>
</html>
