<?php
/**
 * MrHub Compara — sitemap.php
 * Dynamic sitemap serving (physical files written by the cron win
 * when present — see .htaccess RewriteCond !-f).
 *
 * /sitemap.xml            -> sitemap index
 * /sitemap-pages.xml      -> static pages
 * /sitemap-categories.xml -> categories
 * /sitemap-partners.xml   -> partners
 * /sitemap-deals-N.xml    -> deals chunk N (max 5,000 URLs, by id ASC)
 *
 * All chunking/index logic lives in includes/sitemap.php, shared
 * with cron/sync_awin.php — do not duplicate it here.
 */
declare(strict_types=1);
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/helpers.php';
require_once __DIR__ . '/includes/sitemap.php';

$file = $_GET['file'] ?? 'index';
// Normalise: "sitemap-deals-2.xml" / "deals-2" / "sitemap.xml" all work.
$file = (string) $file;
$file = preg_replace('/^sitemap-/', '', $file) ?? $file;
$file = preg_replace('/\.xml$/', '', $file) ?? $file;
$file = trim($file, '/');
if ($file === '' || $file === 'sitemap') {
    $file = 'index';
}

header('Content-Type: application/xml; charset=UTF-8');

try {
    $pdo = getPDO();
    $xml = sitemapRender($pdo, $file);
    if ($xml === null) {
        http_response_code(404);
        echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<!-- unknown sitemap file -->';
        exit;
    }
    echo $xml;
} catch (Throwable $e) {
    http_response_code(500);
    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<!-- sitemap unavailable -->';
}
