<?php
/**
 * Served as /robots.txt (rewrite in .htaccess). Public pages are open to search engines; internal
 * folders are not. Staff pages need a login and also send "noindex", so they never get indexed.
 */
require_once __DIR__ . '/includes/seo.php';

header('Content-Type: text/plain; charset=UTF-8');
header('Cache-Control: public, max-age=86400');

echo "User-agent: *\n";
echo "Allow: /\n";
foreach (['/api/', '/config/', '/includes/', '/webhooks/', '/storage/', '/uploads/', '/tests/',
          '/database/', '/deploy/', '/logs/', '/docs/', '/backups/', '/screenshot/'] as $path) {
    echo "Disallow: {$path}\n";
}
echo "\nSitemap: " . seoUrl('sitemap.xml') . "\n";
