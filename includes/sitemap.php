<?php
/**
 * MrHub Compara — includes/sitemap.php
 * Shared sitemap logic — used by BOTH sitemap.php (dynamic serving)
 * and cron/sync_awin.php (physical file generation). Do NOT duplicate
 * the chunking/index logic in two places.
 *
 * Structure (per the 2026-12-04 SEO/GEO audit):
 * - sitemap.xml            — SITEMAP INDEX
 * - sitemap-pages.xml      — /, /about, /how-it-works, /privacy-policy
 * - sitemap-categories.xml — one URL per active category
 * - sitemap-partners.xml   — one URL per active partner
 * - sitemap-deals-N.xml    — max SITEMAP_URLS_PER_FILE (50,000) deal URLs
 *   each, chunked deterministically by product id ASC, so a price
 *   update never moves a product to another file and no URL is
 *   missed or duplicated.
 *
 * No database access in the pure helpers (sitemapChunkCount /
 * sitemapDealFileNames) so tools/test_seo.php can test chunking
 * without a DB or credentials.
 */
declare(strict_types=1);

/** Number of deal URLs per sitemap-deals-N.xml file (hard-capped at GSC limit 50,000). */
function sitemapUrlsPerFile(): int
{
    $n = defined('SITEMAP_URLS_PER_FILE') ? (int) SITEMAP_URLS_PER_FILE : 50000;
    return max(1, min(50000, $n));
}

/** Pure chunking: how many sitemap-deals-N.xml files for $total deals? */
function sitemapChunkCount(int $total): int
{
    if ($total <= 0) {
        return 0;
    }
    return (int) ceil($total / sitemapUrlsPerFile());
}

/** Pure chunking: the deal-file names for $total deals. */
function sitemapDealFileNames(int $total): array
{
    $out = [];
    for ($i = 1; $i <= sitemapChunkCount($total); $i++) {
        $out[] = 'sitemap-deals-' . $i . '.xml';
    }
    return $out;
}

function sitemapBase(): string
{
    return rtrim(SITE_URL, '/');
}

function sitemapUrlEntry(string $loc, ?string $lastmod = null, string $changefreq = 'daily', string $priority = '0.7'): string
{
    $xml = '  <url><loc>' . esc($loc) . '</loc>';
    if ($lastmod !== null && $lastmod !== '') {
        $xml .= '<lastmod>' . esc($lastmod) . '</lastmod>';
    }
    $xml .= '</url>' . "\n";
    return $xml;
}

function sitemapWrapUrlset(string $body): string
{
    return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
        . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n"
        . $body
        . '</urlset>';
}

function sitemapPagesXml(): string
{
    $base = sitemapBase();
    $body = sitemapUrlEntry($base . '/', null, 'daily', '1.0')
        . sitemapUrlEntry($base . '/about', null, 'monthly', '0.5')
        . sitemapUrlEntry($base . '/how-it-works', null, 'monthly', '0.5')
        . sitemapUrlEntry($base . '/privacy-policy', null, 'monthly', '0.5');
    return sitemapWrapUrlset($body);
}

function sitemapCategoriesXml(PDO $pdo): string
{
    $base = sitemapBase();
    $body = '';
    foreach ($pdo->query("SELECT slug FROM categories WHERE active = 1 ORDER BY sort_order ASC, name ASC") as $c) {
        $body .= sitemapUrlEntry($base . '/category/' . $c['slug'], null, 'daily', '0.8');
    }
    return sitemapWrapUrlset($body);
}

function sitemapPartnersXml(PDO $pdo): string
{
    $base = sitemapBase();
    $body = '';
    foreach ($pdo->query("SELECT slug FROM partners WHERE active = 1 ORDER BY name ASC") as $pt) {
        $body .= sitemapUrlEntry($base . '/partner/' . $pt['slug'], null, 'daily', '0.7');
    }
    return sitemapWrapUrlset($body);
}

require_once __DIR__ . '/sitemap_release.php';
