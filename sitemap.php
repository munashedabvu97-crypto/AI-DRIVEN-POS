<?php
/**
 * Served as /sitemap.xml (rewrite in .htaccess). Lists the public pages only: the sign-in page and,
 * while it is switched on, the customer catalogue.
 */
define('POS_PUBLIC_PAGE', true);
ob_start();
require_once __DIR__ . '/config/session.php';
require_once __DIR__ . '/includes/catalogue.php';
require_once __DIR__ . '/includes/seo.php';
ob_end_clean();

$pages = [['loc' => seoUrl('login.php'), 'lastmod' => date('Y-m-d', filemtime(__DIR__ . '/login.php')), 'priority' => '0.5']];

try {
    if (catalogueSettings()['enabled']) {
        $latest = commDb()->query('SELECT MAX(date_added) FROM products WHERE is_active = 1')->fetchColumn();
        $pages[] = [
            'loc' => seoUrl('catalogue.php'),
            'lastmod' => $latest ? date('Y-m-d', strtotime((string)$latest)) : date('Y-m-d'),
            'priority' => '1.0',
        ];
    }
} catch (Throwable $e) {
    error_log('sitemap: catalogue check failed: ' . $e->getMessage());
}

header('Content-Type: application/xml; charset=UTF-8');
header('Cache-Control: public, max-age=3600');
header('X-Robots-Tag: noindex'); // the sitemap itself is for crawlers, not search results

echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
foreach ($pages as $p) {
    echo '  <url><loc>' . htmlspecialchars($p['loc'], ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</loc>'
        . '<lastmod>' . $p['lastmod'] . '</lastmod>'
        . '<priority>' . $p['priority'] . "</priority></url>\n";
}
echo "</urlset>\n";
