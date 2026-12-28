<?php
/**
 * MrHub Compara — tools/test_seo.php
 * SEO/GEO test — NO database, NO credentials.
 *
 * Loads tools/sample_feed.jsonl through the same mapFeedRow() used
 * by cron/sync_awin.php, builds the per-deal SEO fields with
 * buildDealSeo(), and asserts:
 *   - seo_title length 50-60
 *   - seo_description length 145-160
 *   - h1 <= 80 chars and different from a raw spammy title
 *   - seo_keywords count 5-8
 *   - sitemap chunking: 0, 1, 5000, 5001, 12345 products ->
 *     correct number of sitemap-deals-N.xml files
 *   - categoryH1 / partnerH1 are keyword-rich (not just the name)
 *   - productLd() has NO aggregateRating (feed has no review count)
 *
 * USAGE: php tools/test_seo.php
 * Exit code 0 = all assertions pass, 1 = any failure.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/seo.php';
require_once __DIR__ . '/../includes/awin_api.php';
require_once __DIR__ . '/../includes/sitemap.php';

$failures = 0;
$checks = 0;

function check(bool $ok, string $label, string $detail = ''): void
{
    global $failures, $checks;
    $checks++;
    if ($ok) {
        echo "  PASS  {$label}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    } else {
        $failures++;
        echo "  FAIL  {$label}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

echo "MrHub Compara — SEO/GEO test (no DB, no credentials)\n\n";

// -----------------------------------------------------------------
// 1. Demo products from the sample feed
// -----------------------------------------------------------------
$categoryIds = [
    'electronics' => 1, 'fashion-apparel' => 2, 'home-living' => 3,
    'beauty-health' => 4, 'computers-networking' => 5, 'toys-hobbies' => 6,
    'bags-jewelry' => 7, 'automotive' => 8,
];
$partner = AWIN_PARTNERS[0]; // DHgate 90689

$products = [];
$fh = fopen(__DIR__ . '/sample_feed.jsonl', 'rb');
if ($fh === false) {
    echo "Could not open sample feed.\n";
    exit(1);
}
while (($line = fgets($fh)) !== false) {
    $row = parseAwinFeedLine($line);
    if ($row === null) {
        continue;
    }
    $mapped = mapFeedRow($row, $partner, $categoryIds);
    if ($mapped['ok']) {
        $products[] = $mapped['product'];
    }
}
fclose($fh);
echo "Demo products: " . count($products) . " (expected 4)\n";
check(count($products) === 4, 'sample feed imports 4 products');

foreach ($products as $p) {
    echo "\n[{$p['awin_product_id']}] {$p['title']}\n";
    $seo = buildDealSeo(array_merge($p, [
        'partner_name' => $partner['name'],
        'category_name' => humanizeSlug($p['category_slug']),
    ]));
    // Stored fields from mapFeedRow must match a fresh build.
    check($p['seo_title'] === $seo['seo_title'], 'stored seo_title matches buildDealSeo()', $p['seo_title']);
    check($p['clean_title'] === $seo['clean_title'], 'stored clean_title matches buildDealSeo()');

    $titleLen = mb_strlen($seo['seo_title']);
    check($titleLen >= 50 && $titleLen <= 60, "seo_title length 50-60 (got {$titleLen})", $seo['seo_title']);
    check(mb_strlen($seo['seo_title']) <= 60, 'seo_title never over 60');
    check(str_ends_with($seo['seo_title'], ' | MrHub Compara'), 'seo_title ends with brand');

    $descLen = mb_strlen($seo['seo_description']);
    check($descLen >= 145 && $descLen <= 160, "seo_description length 145-160 (got {$descLen})", $seo['seo_description']);
    check(str_contains($seo['seo_description'], 'Singapore'), 'seo_description mentions Singapore');

    check(mb_strlen($seo['h1']) <= 80, 'h1 <= 80 chars (got ' . mb_strlen($seo['h1']) . ')', $seo['h1']);
    check(!str_contains($seo['h1'], '$'), 'h1 has no price in it');

    $kwCount = count(array_filter(array_map('trim', explode(',', $seo['seo_keywords']))));
    check($kwCount >= 5 && $kwCount <= 8, "seo_keywords count 5-8 (got {$kwCount})", $seo['seo_keywords']);
}

// -----------------------------------------------------------------
// 2. Spammy raw title — H1 must be cleaned, never the raw title
// -----------------------------------------------------------------
echo "\nSpammy raw title test:\n";
$rawSpam = 'Hot Sale Wireless Bluetooth Earbuds Pro Free Shipping Best Seller 2025 Wireless Bluetooth Earbuds';
$seoSpam = buildDealSeo([
    'title' => $rawSpam,
    'price_usd' => 29.99,
    'discount_pct' => 50,
    'brand' => 'SoundCore',
    'partner_name' => 'DHgate',
    'category_name' => 'Electronics',
    'category_slug' => 'electronics',
    'specs' => ['product_type' => 'Wireless Earbuds'],
]);
echo "  raw: {$rawSpam}\n  h1:  {$seoSpam['h1']}\n";
check($seoSpam['h1'] !== $rawSpam, 'h1 differs from the raw spammy title');
check(mb_strlen($seoSpam['h1']) <= 80, 'spammy h1 <= 80 chars');
check(!preg_match('/hot sale|free shipping|best seller/i', $seoSpam['h1']), 'h1 has no spam phrases');
check(!preg_match('/wireless bluetooth earbuds.*wireless bluetooth earbuds/i', $seoSpam['h1']), 'h1 has no duplicate phrase');
$titleLen = mb_strlen($seoSpam['seo_title']);
check($titleLen >= 50 && $titleLen <= 60, "spammy seo_title length 50-60 (got {$titleLen})");
$descLen = mb_strlen($seoSpam['seo_description']);
check($descLen >= 145 && $descLen <= 160, "spammy seo_description length 145-160 (got {$descLen})");

// -----------------------------------------------------------------
// 3. H1s for category / partner pages
// -----------------------------------------------------------------
echo "\nCategory / partner H1s:\n";
$catH1 = categoryH1(['slug' => 'electronics', 'name' => 'Electronics']);
check($catH1 !== 'Electronics' && str_contains($catH1, 'Electronics') && str_contains($catH1, 'Singapore'), 'categoryH1 is keyword-rich', $catH1);
$ptH1 = partnerH1(['name' => 'DHgate']);
check($ptH1 !== 'DHgate deals' && str_contains($ptH1, 'DHgate') && str_contains($ptH1, 'Singapore'), 'partnerH1 is keyword-rich', $ptH1);

// -----------------------------------------------------------------
// 4. productLd(): no aggregateRating without a review count
// -----------------------------------------------------------------
echo "\nStructured data:\n";
$ld = productLd(array_merge($products[0], ['active' => 1, 'partner_name' => 'DHgate']));
check(!isset($ld['aggregateRating']), 'productLd() has no aggregateRating (sales is not reviewCount)');
check(($ld['offers']['priceCurrency'] ?? '') === 'USD', 'productLd() priceCurrency is USD');

// -----------------------------------------------------------------
// 5. Sitemap chunking (pure, no DB)
// -----------------------------------------------------------------
echo "\nSitemap chunking (50,000 URLs per file):\n";
$cases = [
    0 => 0,
    1 => 1,
    50000 => 1,
    50001 => 2,
    120000 => 3,
    250000 => 5,
    1675370 => 34,
];
foreach ($cases as $total => $expectedFiles) {
    $got = sitemapChunkCount($total);
    $names = sitemapDealFileNames($total);
    check(
        $got === $expectedFiles && count($names) === $expectedFiles,
        "{$total} products -> {$expectedFiles} deal file(s) (got {$got})",
        $names === [] ? '(none)' : implode(', ', $names)
    );
}
check(sitemapUrlsPerFile() === 50000, 'SITEMAP_URLS_PER_FILE is 50000');

// -----------------------------------------------------------------
// Summary
// -----------------------------------------------------------------
echo "\n{$checks} checks, {$failures} failure(s).\n";
exit($failures === 0 ? 0 : 1);
