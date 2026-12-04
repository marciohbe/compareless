<?php
/**
 * MrHub Compara — sitemap.php
 * Served via .htaccess as /sitemap.xml.
 * Also written as a physical file by cron/sync_awin.php.
 * If it passes 10,000 URLs, split into sitemap-1.xml, sitemap-2.xml
 * and create a sitemap index.
 */
declare(strict_types=1);
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/helpers.php';

header('Content-Type: application/xml; charset=UTF-8');

try {
    $pdo = getPDO();
    $base = rtrim(SITE_URL, '/');
    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
    echo "  <url><loc>{$base}/</loc><changefreq>daily</changefreq><priority>1.0</priority></url>\n";
    echo "  <url><loc>{$base}/about</loc><changefreq>monthly</changefreq><priority>0.5</priority></url>\n";
    echo "  <url><loc>{$base}/how-it-works</loc><changefreq>monthly</changefreq><priority>0.5</priority></url>\n";
    echo "  <url><loc>{$base}/privacy-policy</loc><changefreq>monthly</changefreq><priority>0.5</priority></url>\n";

    foreach ($pdo->query("SELECT slug FROM categories WHERE active=1 ORDER BY sort_order") as $c) {
        echo "  <url><loc>{$base}/category/" . esc($c['slug']) . "</loc><changefreq>daily</changefreq><priority>0.8</priority></url>\n";
    }
    foreach ($pdo->query("SELECT slug FROM partners WHERE active=1") as $pt) {
        echo "  <url><loc>{$base}/partner/" . esc($pt['slug']) . "</loc><changefreq>daily</changefreq><priority>0.7</priority></url>\n";
    }
    $st = $pdo->query("SELECT slug, updated_at FROM products WHERE active=1 ORDER BY updated_at DESC LIMIT " . (int) SITEMAP_MAX_URLS);
    foreach ($st as $p) {
        $lm = date('Y-m-d', strtotime((string) $p['updated_at']));
        echo "  <url><loc>{$base}/deal/" . esc($p['slug']) . "</loc><lastmod>{$lm}</lastmod><changefreq>daily</changefreq><priority>0.7</priority></url>\n";
    }
    echo '</urlset>';
} catch (Throwable $e) {
    http_response_code(500);
    echo '<!-- sitemap unavailable -->';
}
