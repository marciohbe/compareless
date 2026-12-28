<?php
/**
 * MrHub Compara — tools/test_dhgate_scraper.php
 * Tests DHgate HTML scraping (offline parser + live m.dhgate.com scrape)
 * and exact yfaf affiliate link construction.
 *
 * USAGE:
 *   php tools/test_dhgate_scraper.php
 *   php tools/test_dhgate_scraper.php --offline   (skip live network calls)
 */
declare(strict_types=1);

$isCli = PHP_SAPI === 'cli';
$opts = $isCli ? getopt('', ['token::', 'offline']) : [];
$token = $isCli ? ($opts['token'] ?? '') : ($_GET['token'] ?? '');
$offline = $isCli ? array_key_exists('offline', $opts) : isset($_GET['offline']);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/dhgate_api.php';
require_once __DIR__ . '/../includes/dhgate_scraper.php';

if (!$isCli && !hash_equals((string) CRON_TOKEN, (string) $token)) {
    http_response_code(403);
    echo "Invalid token. Use ?token=YOUR_TOKEN\n";
    exit(1);
}

$checks = 0;
$failures = [];
function scraperCheck(bool $cond, string $label): void
{
    global $checks, $failures;
    $checks++;
    if ($cond) {
        echo "  ok    {$label}\n";
    } else {
        $failures[] = $label;
        echo "  FAIL  {$label}\n";
    }
}

$categoryIds = [
    'electronics' => 1, 'fashion-apparel' => 2, 'home-living' => 3,
    'beauty-health' => 4, 'computers-networking' => 5, 'toys-hobbies' => 6,
    'bags-jewelry' => 7, 'automotive' => 8,
];

echo "MrHub Compara — DHgate Scraper & Affiliate Link Test\n\n";

// 1. Offline HTML parser test
$sampleWholesaleHtml = <<<'HTML'
<!doctype html><html><head>
<script type="application/ld+json">
{"@context":"https://schema.org","@graph":[{"@type":"ItemList","itemListElement":[{"@type":"ListItem","position":1,"url":"https://www.dhgate.com/product/sample-wireless-earbuds/555666777.html","item":{"@type":"Product","name":"Sample Wireless Earbuds ANC Bluetooth","image":["https://img4.dhresource.com/300x300/sample.jpg"],"offers":{"@type":"Offer","price":"18.50","priceCurrency":"USD"},"aggregateRating":{"@type":"AggregateRating","ratingValue":"4.9","reviewCount":"42"}}}]}]}
</script>
</head><body>
<section id="J_list"><ul><li>
  <a href="https://www.dhgate.com/product/sample-wireless-earbuds/555666777.html" itemcode="555666777">
    <div class="list-name">Sample Wireless Earbuds ANC Bluetooth</div>
    <p class="pro-new"><strong>US $18.50 - 22.00</strong></p>
    <span class="pro-orders">88 Orders</span>
    <span class="freeshipping">Free Shipping</span>
    <div class="list-tocart" data-supplierid="sup999"></div>
  </a>
</li></ul></section>
</body></html>
HTML;

$parsed = dhgateParseWholesaleHtml($sampleWholesaleHtml);
scraperCheck(count($parsed) === 1, 'offline wholesale HTML parses 1 product');
scraperCheck(($parsed[0]['itemCode'] ?? '') === '555666777', 'extracts itemCode 555666777');
scraperCheck(($parsed[0]['confirmQty'] ?? 0) === 88, 'extracts orders count 88');
scraperCheck(($parsed[0]['isFreeShip'] ?? null) === 0, 'extracts free shipping flag');
$mappedOffline = mapDhgateItem($parsed[0], $categoryIds);
scraperCheck($mappedOffline['ok'] === true && ($mappedOffline['product']['category_slug'] ?? '') === 'electronics', 'offline scraped row maps via mapDhgateItem()');

if (!$offline) {
    echo "\nLive scraping tests (m.dhgate.com):\n";

    // 2. Live single-product scrape using user's exact pt.dhgate.com URL
    $ptUrl = 'https://pt.dhgate.com/product/2026-new-jc-collection-cherry-blossom-ear/1130815811.html?dspm=pcpt.drt-4119.rec_fd-floor_1726626171672.tab1-1.SNAm0X7gVEgZQ90o6DME&resource_id=1130815811&d1_click_type=item&scm_id=undefined&skuId=1572135125819449344&stockCountry=CN';
    $expectedAff = 'https://www.dhgate.com/product/2026-new-jc-collection-cherry-blossom-ear/1130815811.html?f=bm%7Caff%7Cyfaf%7C3807556%7C3807556_3808929_396482%7CL6b1771dae4b07471e1afa64a%7C';

    $row = dhgateScrapeProductUrl($ptUrl);
    scraperCheck(is_array($row) && ($row['itemCode'] ?? '') === '1130815811', 'live product scrape returned itemCode 1130815811');
    if (is_array($row)) {
        $mapped = mapDhgateItem($row, $categoryIds);
        scraperCheck($mapped['ok'] === true, 'live scraped product passes quality filters & maps cleanly');
        if ($mapped['ok']) {
            $p = $mapped['product'];
            echo "        Title: {$p['title']}\n";
            echo "        Price: " . formatPriceUSD($p['price_usd']) . "\n";
            echo "        Link:  {$p['affiliate_link']}\n";
            scraperCheck($p['affiliate_link'] === $expectedAff, 'affiliate_link matches exact expected yfaf URL');
        }
    }

    // 3. Live keyword listing scrape
    $kwRows = dhgateScrapeKeyword('wireless earbuds', 5);
    scraperCheck(count($kwRows) >= 3, 'live keyword scrape ("wireless earbuds") returned >= 3 products (got ' . count($kwRows) . ')');
    if ($kwRows !== []) {
        $m2 = mapDhgateItem($kwRows[0], $categoryIds);
        scraperCheck($m2['ok'] === true && str_contains($m2['product']['affiliate_link'] ?? '', 'f=bm%7Caff%7Cyfaf%7C3807556%7C'),
            'keyword scraped product builds valid yfaf affiliate link');
    }
}

echo "\n{$checks} checks, " . count($failures) . " failures\n";
if ($failures !== []) {
    echo "FAILED: " . implode('; ', $failures) . "\n";
    exit(1);
}
echo "All DHgate scraper checks passed.\n";
