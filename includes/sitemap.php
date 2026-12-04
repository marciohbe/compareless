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
 * - sitemap-deals-N.xml    — max SITEMAP_URLS_PER_FILE (5,000) deal URLs
 *   each, chunked deterministically by product id ASC, so a price
 *   update never moves a product to another file and no URL is
 *   missed or duplicated.
 *
 * No database access in the pure helpers (sitemapChunkCount /
 * sitemapDealFileNames) so tools/test_seo.php can test chunking
 * without a DB or credentials.
 */
declare(strict_types=1);

/** Number of deal URLs per sitemap-deals-N.xml file. */
function sitemapUrlsPerFile(): int
{
    return defined('SITEMAP_URLS_PER_FILE') ? (int) SITEMAP_URLS_PER_FILE : 5000;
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

/** All sitemap file names for the current DB state (index excluded). */
function sitemapFileNames(PDO $pdo): array
{
    $total = sitemapDealTotal($pdo);
    return array_merge(
        ['sitemap-pages.xml', 'sitemap-categories.xml', 'sitemap-partners.xml'],
        sitemapDealFileNames($total)
    );
}

/** Total active deals (the only number the chunking depends on). */
function sitemapDealTotal(PDO $pdo): int
{
    return (int) $pdo->query("SELECT COUNT(*) FROM products WHERE active = 1")->fetchColumn();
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
    $xml .= '<changefreq>' . esc($changefreq) . '</changefreq><priority>' . esc($priority) . '</priority></url>' . "\n";
    return $xml;
}

function sitemapWrapUrlset(string $body): string
{
    return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
        . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n"
        . $body
        . '</urlset>';
}

/** The sitemap index (served / written as sitemap.xml). */
function sitemapIndexXml(PDO $pdo): string
{
    $base = sitemapBase();
    $today = date('Y-m-d');
    $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
        . '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
    foreach (sitemapFileNames($pdo) as $file) {
        $xml .= '  <sitemap><loc>' . esc($base . '/' . $file) . '</loc><lastmod>' . $today . '</lastmod></sitemap>' . "\n";
    }
    $xml .= '</sitemapindex>';
    return $xml;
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

/**
 * One deals chunk, deterministic by product id ASC.
 * $chunk is 1-based. Returns '' (empty urlset) for an out-of-range chunk.
 */
function sitemapDealsXml(PDO $pdo, int $chunk): string
{
    $perFile = sitemapUrlsPerFile();
    $total = sitemapDealTotal($pdo);
    if ($chunk < 1 || $chunk > sitemapChunkCount($total)) {
        return sitemapWrapUrlset('');
    }
    $offset = ($chunk - 1) * $perFile;
    $base = sitemapBase();
    $st = $pdo->prepare("
        SELECT slug, updated_at FROM products
        WHERE active = 1 ORDER BY id ASC LIMIT :limit OFFSET :offset
    ");
    $st->bindValue(':limit', $perFile, PDO::PARAM_INT);
    $st->bindValue(':offset', $offset, PDO::PARAM_INT);
    $st->execute();
    $body = '';
    foreach ($st as $p) {
        $lastmod = date('Y-m-d', strtotime((string) $p['updated_at']));
        $body .= sitemapUrlEntry($base . '/deal/' . $p['slug'], $lastmod, 'daily', '0.7');
    }
    return sitemapWrapUrlset($body);
}

/**
 * Render one sitemap file by name. Returns the XML string, or null
 * when $file is not a known sitemap name (caller should send 404).
 * $file is e.g. 'index', 'pages', 'categories', 'partners', 'deals-2'.
 */
function sitemapRender(PDO $pdo, string $file): ?string
{
    if ($file === 'index' || $file === 'sitemap') {
        return sitemapIndexXml($pdo);
    }
    if ($file === 'pages') {
        return sitemapPagesXml();
    }
    if ($file === 'categories') {
        return sitemapCategoriesXml($pdo);
    }
    if ($file === 'partners') {
        return sitemapPartnersXml($pdo);
    }
    if (preg_match('/^deals-([0-9]+)$/', $file, $m)) {
        return sitemapDealsXml($pdo, (int) $m[1]);
    }
    return null;
}

/**
 * Write the physical sitemap files into $dir (project root):
 * sitemap.xml (index) + pages/categories/partners + deals chunks.
 * Deletes stale sitemap-deals-N.xml files beyond the current chunk
 * count, so an old chunk is never served after deals are removed.
 * Returns the list of files written.
 */
function writeSitemapFiles(PDO $pdo, string $dir): array
{
    $dir = rtrim($dir, '/') . '/';
    $written = [];

    $files = [
        'sitemap.xml' => sitemapIndexXml($pdo),
        'sitemap-pages.xml' => sitemapPagesXml(),
        'sitemap-categories.xml' => sitemapCategoriesXml($pdo),
        'sitemap-partners.xml' => sitemapPartnersXml($pdo),
    ];
    $total = sitemapDealTotal($pdo);
    for ($i = 1; $i <= sitemapChunkCount($total); $i++) {
        $files['sitemap-deals-' . $i . '.xml'] = sitemapDealsXml($pdo, $i);
    }
    foreach ($files as $name => $xml) {
        file_put_contents($dir . $name, $xml);
        $written[] = $name;
    }

    // Remove stale deal chunks (e.g. deals-4.xml after the total
    // dropped below 15,001) — they would otherwise list dead URLs.
    $i = sitemapChunkCount($total) + 1;
    while (is_file($dir . 'sitemap-deals-' . $i . '.xml')) {
        unlink($dir . 'sitemap-deals-' . $i . '.xml');
        $i++;
    }

    return $written;
}
