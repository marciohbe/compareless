<?php
/**
 * MrHub Compara — tools/test_xml_import.php
 * Offline verification of XMLReader streaming, normalization, slugs,
 * commission tiers, and Product/BreadcrumbList JSON-LD (no DB required).
 *
 * USAGE: php tools/test_xml_import.php
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/seo.php';
require_once __DIR__ . '/../includes/dhgate_xml_feed.php';

$checks = 0;
$failures = 0;

function xmlCheck(bool $ok, string $label, string $detail = ''): void
{
    global $checks, $failures;
    $checks++;
    if ($ok) {
        echo "  PASS  {$label}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    } else {
        $failures++;
        echo "  FAIL  {$label}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

$sampleXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<feed xmlns="http://www.w3.org/2005/Atom" xmlns:g="http://base.google.com/ns/1.0">
  <title>DHgate</title>
  <entry>
    <g:id>1387701115290533905</g:id>
    <g:title><![CDATA[AMPCOM Ultra-Flexible Network Cable CAT 6A 10Gbps Ethernet LAN Cable Hot Sale Free Shipping]]></g:title>
    <g:description><![CDATA[none]]></g:description>
    <g:link><![CDATA[https://www.dhgate.com/product/ampcom-ultra-flexible-network-cable-cat-6a/1059171118.html]]></g:link>
    <g:product_type><![CDATA[Computers & Networking > Computer Accessories]]></g:product_type>
    <g:sale_price>59.7 USD</g:sale_price>
    <g:price>62.84 USD</g:price>
    <g:image_link><![CDATA[http://www.dhresource.com/600x600/f3/albu/jc/y/23/a55580b4-7e99-40b9-b894-0cd6ca7aa181.jpg]]></g:image_link>
    <g:availability>in stock</g:availability>
    <g:item_group_id>1059171118</g:item_group_id>
    <g:custom_label_0>18%</g:custom_label_0>
  </entry>
  <entry>
    <g:id>999000111</g:id>
    <g:title><![CDATA[Luxury Replica Watch 1:1 Copy]]></g:title>
    <g:description><![CDATA[Test replica]]></g:description>
    <g:link><![CDATA[https://www.dhgate.com/product/test/999000111.html]]></g:link>
    <g:sale_price>19.99 USD</g:sale_price>
    <g:price>39.99 USD</g:price>
    <g:image_link><![CDATA[http://www.dhresource.com/600x600/test.jpg]]></g:image_link>
    <g:availability>in stock</g:availability>
    <g:custom_label_0>15%</g:custom_label_0>
  </entry>
  <entry>
    <g:id>999000222</g:id>
    <g:title><![CDATA[Café Bluetooth Earbuds Pro — Noise Cancelling]]></g:title>
    <g:description><![CDATA[Wireless audio with charging case.]]></g:description>
    <g:link><![CDATA[https://www.dhgate.com/product/cafe-earbuds/999000222.html]]></g:link>
    <g:sale_price>25.00 USD</g:sale_price>
    <g:price>50.00 USD</g:price>
    <g:image_link><![CDATA[http://www.dhresource.com/600x600/earbuds.jpg]]></g:image_link>
    <g:availability>out of stock</g:availability>
    <g:custom_label_0>12%</g:custom_label_0>
  </entry>
</feed>
XML;

$tmpFile = __DIR__ . '/.tmp_test_xml_import.xml';
if (file_put_contents($tmpFile, $sampleXml) === false) {
    fwrite(STDERR, "Failed to write temp XML file: {$tmpFile}\n");
    exit(1);
}

$categoryIds = [
    'electronics'          => 1,
    'fashion-apparel'      => 2,
    'home-living'          => 3,
    'beauty-health'        => 4,
    'computers-networking' => 5,
    'toys-hobbies'         => 6,
    'bags-jewelry'         => 7,
    'automotive'           => 8,
];

$parsed = [];
$rejected = [];
try {
    $visited = streamDhgateXmlFeed($tmpFile, function (array $row) use (&$parsed, &$rejected, $categoryIds): bool {
        $mapped = mapDhgateXmlEntry($row, DHGATE_XML_FEEDS['G'], $categoryIds);
        if ($mapped['ok']) {
            $parsed[] = $mapped['product'];
        } else {
            $rejected[] = $mapped;
        }
        return true;
    });
} finally {
    @unlink($tmpFile);
}

xmlCheck($visited === 3, 'XMLReader visited 3 <entry> nodes');
xmlCheck(count($parsed) === 1, '1 valid product imported');
xmlCheck(count($rejected) === 2, '2 entries rejected (blacklist + out of stock)');
xmlCheck(($rejected[0]['reason'] ?? '') === 'blacklisted (counterfeit/replica keywords)', 'Replica entry blacklisted');
xmlCheck(($rejected[1]['out_of_stock_id'] ?? '') === '999000222', 'Out-of-stock entry detected with ID 999000222');

$p = $parsed[0] ?? [];
xmlCheck(abs(($p['price_usd'] ?? 0) - 59.70) < 0.001, '1-decimal price "59.7 USD" parsed as 59.70', (string) ($p['price_usd'] ?? ''));
xmlCheck(array_key_exists('description', $p) && $p['description'] === null, 'Placeholder description "none" normalized to null');
xmlCheck(str_starts_with($p['image_url'] ?? '', 'https://www.dhresource.com/'), 'Image URL upgraded to HTTPS', $p['image_url'] ?? '');
xmlCheck(($p['commission_tier'] ?? '') === 'G' && ($p['priority_weight'] ?? 0) === 7, 'Tier G & priority_weight 7 assigned');
xmlCheck(abs(($p['commission_rate'] ?? 0) - 18.0) < 0.001, 'Commission rate 18% parsed from custom_label_0');
xmlCheck(($p['category_slug'] ?? '') === 'computers-networking', 'Mapped to computers-networking');
xmlCheck(str_ends_with($p['slug'] ?? '', '-1387701115290533905'), 'Slug contains unique dhgate_id suffix', $p['slug'] ?? '');
xmlCheck(!str_contains(strtolower($p['h1'] ?? ''), 'hot sale'), 'Spam removed from H1', $p['h1'] ?? '');
xmlCheck(str_contains($p['affiliate_link'] ?? '', '3807556') || str_contains($p['affiliate_link'] ?? '', 'dhgate.com'), 'Affiliate link built', $p['affiliate_link'] ?? '');

$accentSlug = buildProductSlug('Café Ótimo Promoção Men&#039;s Ação!', '12345');
xmlCheck($accentSlug === 'cafe-otimo-promocao-mens-acao-12345', 'Accents, HTML entities & special chars cleaned in slug', $accentSlug);

$ld = productLd(array_merge($p, ['active' => 1, 'partner_name' => 'DHgate']));
xmlCheck(($ld['sku'] ?? '') === '1387701115290533905', 'Product JSON-LD sku matches dhgate_id');
xmlCheck(str_contains($ld['url'] ?? '', '/produto/'), 'Product JSON-LD url uses /produto/');
xmlCheck(($ld['offers']['availability'] ?? '') === 'https://schema.org/InStock', 'Product JSON-LD InStock');

$oosLd = productLd(array_merge($p, ['active' => 0, 'status' => 'out_of_stock', 'partner_name' => 'DHgate']));
xmlCheck(($oosLd['offers']['availability'] ?? '') === 'https://schema.org/OutOfStock', 'Out-of-stock JSON-LD OutOfStock');

$badFile = tempnam(sys_get_temp_dir(), 'dhg-truncated-');
try {
    file_put_contents($badFile, '<feed><entry><id>123</id></entry>');
    $rejectedTruncation = false;
    try { streamDhgateXmlFeed($badFile, static fn(array $row): bool => true); }
    catch (RuntimeException $e) { $rejectedTruncation = true; }
    xmlCheck($rejectedTruncation, 'Truncated XML cannot be classified as a completed feed');
    file_put_contents($badFile, $sampleXml);
    $limited = streamDhgateXmlFeed($badFile, static fn(array $row): bool => false);
    xmlCheck($limited === 1, 'Intentional capped import can stop after one valid entry');
} finally { @unlink($badFile); }
echo "\n{$checks} checks, {$failures} failure(s).\n";
exit($failures === 0 ? 0 : 1);
