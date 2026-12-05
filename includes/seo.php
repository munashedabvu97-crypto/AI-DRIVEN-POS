<?php
/**
 * Search engine helpers for the public pages (customer catalogue and sign-in).
 * Staff pages stay "noindex" through config/session.php; only pages that define POS_PUBLIC_PAGE
 * use these helpers.
 *
 * Set APP_BASE_URL (e.g. https://ai-driven-pos.onrender.com or a custom domain) so canonical links,
 * the sitemap and social previews always use the address you want search engines to show.
 */

if (!function_exists('seoBaseUrl')) {

    /** Public base URL, https behind Render's proxy, without a trailing slash. */
    function seoBaseUrl(): string
    {
        $configured = getenv('APP_BASE_URL');
        if (is_string($configured) && trim($configured) !== '') {
            return rtrim(trim($configured), '/');
        }
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || strtolower(trim(explode(',', (string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0])) === 'https';
        $host = preg_replace('/[^A-Za-z0-9.\-:\[\]]/', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
        $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
        $dir = preg_replace('#/(api|webhooks)$#', '', $dir);
        return ($https ? 'https' : 'http') . '://' . $host . $dir;
    }

    function seoUrl(string $path = ''): string
    {
        return seoBaseUrl() . '/' . ltrim($path, '/');
    }

    /** Send the robots header; call before any output. */
    function seoRobotsHeader(bool $index): void
    {
        if (!headers_sent()) {
            header('X-Robots-Tag: ' . ($index ? 'index, follow, max-image-preview:large' : 'noindex, nofollow'));
        }
    }

    /**
     * Print the <head> tags for a public page.
     *   title, description, path (canonical, e.g. 'catalogue.php'), index (bool), image (absolute URL),
     *   type ('website'), site_name, json_ld (array of schema.org objects)
     */
    function seoHeadTags(array $o): void
    {
        $e = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        $title = (string)($o['title'] ?? 'Classic POS');
        $description = trim(preg_replace('/\s+/', ' ', (string)($o['description'] ?? '')));
        if (mb_strlen($description) > 160) {
            $description = rtrim(mb_substr($description, 0, 157)) . '…';
        }
        $url = seoUrl($o['path'] ?? '');
        $index = !empty($o['index']);
        $site = (string)($o['site_name'] ?? 'Classic POS');

        echo '<meta name="description" content="' . $e($description) . "\">\n";
        echo '<meta name="robots" content="' . ($index ? 'index, follow, max-image-preview:large' : 'noindex, nofollow') . "\">\n";
        echo '<link rel="canonical" href="' . $e($url) . "\">\n";
        echo '<link rel="icon" href="' . $e(seoUrl('favicon.svg')) . "\" type=\"image/svg+xml\">\n";
        echo '<meta property="og:type" content="' . $e($o['type'] ?? 'website') . "\">\n";
        echo '<meta property="og:site_name" content="' . $e($site) . "\">\n";
        echo '<meta property="og:title" content="' . $e($title) . "\">\n";
        echo '<meta property="og:description" content="' . $e($description) . "\">\n";
        echo '<meta property="og:url" content="' . $e($url) . "\">\n";
        echo '<meta property="og:locale" content="en_US">' . "\n";
        $image = (string)($o['image'] ?? '');
        echo '<meta name="twitter:card" content="' . ($image !== '' ? 'summary_large_image' : 'summary') . "\">\n";
        echo '<meta name="twitter:title" content="' . $e($title) . "\">\n";
        echo '<meta name="twitter:description" content="' . $e($description) . "\">\n";
        if ($image !== '') {
            echo '<meta property="og:image" content="' . $e($image) . "\">\n";
            echo '<meta name="twitter:image" content="' . $e($image) . "\">\n";
        }
        foreach ($o['json_ld'] ?? [] as $schema) {
            // JSON_HEX_TAG keeps "</script>" in product names from closing the tag early.
            echo '<script type="application/ld+json">'
                . json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP)
                . "</script>\n";
        }
    }
}
