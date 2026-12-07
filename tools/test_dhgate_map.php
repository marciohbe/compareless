<?php
/**
 * MrHub Compara — tools/test_dhgate_map.php
 * Unit test for the DHgate direct-API mapping WITHOUT credentials
 * and WITHOUT a database. Feeds tools/sample_dhgate.json (DEMO
 * payload in the documented dh.dropshipping.item.list shape)
 * through mapDhgateItem() / buildDhgateAffiliateLink() /
 * buildDealSeo() and asserts the quality rules.
 *
 * USAGE (CLI, recommended):
 *   php tools/test_dhgate_map.php
 *
 * USAGE (web, test only — token required):
 *   https://mrhubcompara.com/tools/test_dhgate_map.php?token=YOUR_TOKEN
 *
 * Expected: 3 products would be imported, 2 rejected
 * (92% unrealistic discount + replica blacklist).
 * Exit code 0 = all checks passed, 1 = failures.
 * Writes NOTHING to the database.
 */
declare(strict_types=1);

$isCli = PHP_SAPI === 'cli';
$token = $isCli ? (getopt('', ['token:'])['token'] ?? '') : ($_GET['token'] ?? '');

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/dhgate_api.php';

if (!$isCli && !hash_equals((string) CRON_TOKEN, (string) $token)) {
    http_response_code(403);
    echo "Invalid token. Use ?token=YOUR_TOKEN\n";
    exit(1);
}

$checks = 0;
$failures = [];
function check(bool $cond, string $label): void
{
    global $checks, $failures;
    $checks++;
    if (!$cond) {
        $failures[] = $label;
        echo "  FAIL  {$label}\n";
    } else {
        echo "  ok    {$label}\n";
    }
}

// Fake category map (slugs only) — no DB needed for this test.
$categoryIds = [
    'electronics' => 1, 'fashion-apparel' => 2, 'home-living' => 3,
    'beauty-health' => 4, 'computers-networking' => 5, 'toys-hobbies' => 6,
    'bags-jewelry' => 7, 'automotive' => 8,
];

$raw = json_decode((string) file_get_contents(__DIR__ . '/sample_dhgate.json'), true);
$rows = is_array($raw) ? extractDhgateItems($raw) : [];

echo "MrHub Compara — DHgate direct mapping test (DEMO data, no DB, no credentials)\n";
check(count($rows) === 5, 'extractDhgateItems finds 5 rows nested in data.itemList');

// Test affiliate-link building with a fake ID (never a real one).
$overrides = ['affiliate_id' => 'TEST-AFF-123'];

$mapped = [];
$rejected = [];
foreach ($rows as $row) {
    $m = mapDhgateItem($row, $categoryIds, $overrides);
    if ($m['ok']) {
        $mapped[$row['itemCode']] = $m['product'];
    } else {
        $rejected[$row['itemCode']] = $m['reason'];
    }
}

check(count($mapped) === 3, '3 products would be imported');
check(count($rejected) === 2, '2 products rejected');
check(str_contains($rejected['100000004'] ?? '', 'exceeds max 85%'),
    '92% discount rejected by the 85% cap');
check(str_contains($rejected['100000005'] ?? '', 'blacklisted'),
    'replica handbag rejected by the blacklist');

$p = $mapped['100000001'] ?? [];
check(($p['awin_product_id'] ?? '') === 'DHG-100000001',
    'product id namespaced as DHG-{itemCode}');
check(abs(($p['price_usd'] ?? 0) - 29.99) < 0.001,
    'sale price = dealMinBuyerPrice');
check(abs(($p['original_price_usd'] ?? 0) - 59.99) < 0.001,
    'original price = minBuyerPrice');
check(($p['discount_pct'] ?? null) === 50, 'discount computed as 50%');
check(($p['category_slug'] ?? '') === 'electronics', 'earbuds mapped to electronics');
check(($p['sales'] ?? null) === 1280, 'confirmQty mapped to sales');
check(($p['specs']['free_shipping'] ?? null) === true,
    'isFreeShip=0 mapped to free_shipping=true');
check(str_contains($p['product_url'] ?? '', '/product/')
    && str_contains($p['product_url'] ?? '', '100000001.html'),
    'product URL built as /product/{slug}/{itemCode}.html');
check(str_contains($p['affiliate_link'] ?? '', DHGATE_TRACKING_PARAM . '=TEST-AFF-123'),
    'affiliate link carries the tracking parameter + affiliate ID');
check(mb_strlen($p['slug'] ?? '') <= 65, 'slug within 65 chars');

// Relative imgUrl gets the configured base prefix; string prices parse.
$dress = $mapped['100000002'] ?? [];
check(str_starts_with($dress['image_url'] ?? '', rtrim(DHGATE_IMAGE_BASE_URL, '/') . '/'),
    'relative imgUrl prefixed with DHGATE_IMAGE_BASE_URL');
check(abs(($dress['price_usd'] ?? 0) - 31.50) < 0.001,
    'string prices ("31.50") parse correctly');
check(($dress['specs']['free_shipping'] ?? null) === false,
    'isFreeShip=1 mapped to free_shipping=false');

// SEO fields from buildDealSeo() respect the project rules.
foreach ($mapped as $code => $prod) {
    $titleLen = mb_strlen($prod['seo_title']);
    $descLen = mb_strlen($prod['seo_description']);
    $kwCount = count(array_filter(array_map('trim', explode(',', $prod['seo_keywords']))));
    check($titleLen >= 50 && $titleLen <= 60, "[{$code}] seo_title 50-60 chars ({$titleLen})");
    check($descLen >= 145 && $descLen <= 160, "[{$code}] seo_description 145-160 chars ({$descLen})");
    check($kwCount >= 5 && $kwCount <= 8, "[{$code}] seo_keywords 5-8 terms ({$kwCount})");
    check(mb_strlen($prod['h1']) <= 80, "[{$code}] h1 within 80 chars");
}

// Link-template mode (once the dashboard format is confirmed).
$tpl = buildDhgateAffiliateLink(
    ['itemCode' => '999'],
    'https://www.dhgate.com/product/x/999.html',
    ['affiliate_id' => 'AFF9', 'link_template' => 'https://example.com/go?u={url}&a={affiliate_id}&i={item_code}']
);
check($tpl === 'https://example.com/go?u=https%3A%2F%2Fwww.dhgate.com%2Fproduct%2Fx%2F999.html&a=AFF9&i=999',
    'DHGATE_LINK_TEMPLATE placeholders substituted + URL-encoded');

// A tracking URL supplied by the API always wins over templates.
$tracked = buildDhgateAffiliateLink(
    ['itemCode' => '999', 'trackingUrl' => 'https://www.dhgate.com/tracked/abc'],
    'https://www.dhgate.com/product/x/999.html',
    $overrides
);
check($tracked === 'https://www.dhgate.com/tracked/abc',
    'API-provided trackingUrl preferred verbatim');

// Missing required fields are rejected, never imported half-broken.
$bad = mapDhgateItem(['itemCode' => '1', 'itemName' => 'No Image Product',
    'dealMinBuyerPrice' => 9.99, 'minBuyerPrice' => 19.99], $categoryIds, $overrides);
check($bad['ok'] === false, 'row without imgUrl rejected');

echo "\n{$checks} checks, " . count($failures) . " failures\n";
if ($failures !== []) {
    echo "FAILED: " . implode('; ', $failures) . "\n";
    exit(1);
}
echo "All DHgate mapping checks passed.\n";
