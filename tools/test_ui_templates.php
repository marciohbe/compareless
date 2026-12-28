<?php
/**
 * MrHub Compara — tools/test_ui_templates.php
 * Renders home, deal (/produto/{slug}), category, and search templates
 * with mock data and verifies SEO/UX invariants (single H1, sponsored links,
 * fetchpriority/lazy images, sticky CTA, filter drawer, JSON-LD).
 *
 * USAGE: php tools/test_ui_templates.php
 */
declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '1');

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/seo.php';
require_once __DIR__ . '/../includes/ui_icons.php';
require_once __DIR__ . '/../includes/catalog_navigation.php';

$categorias = [
    ['id' => 1, 'name' => 'Electronics', 'slug' => 'electronics', 'description_seo' => 'Electronics deals.', 'guide_text' => 'Guide text'],
    ['id' => 2, 'name' => 'Fashion & Apparel', 'slug' => 'fashion-apparel', 'description_seo' => 'Fashion deals.', 'guide_text' => 'Guide text'],
];
$partners = [['id' => 1, 'name' => 'DHgate', 'slug' => 'dhgate', 'commission_note' => '3%-22%']];
$sampleProd = [
    'id' => 101,
    'dhgate_id' => '1573031446314459151',
    'awin_product_id' => 'DHG-1573031446314459151',
    'category_id' => 1,
    'category_name' => 'Electronics',
    'category_slug' => 'electronics',
    'partner_id' => 1,
    'partner_name' => 'DHgate',
    'partner_slug' => 'dhgate',
    'partner_commission' => '3%-22%',
    'title' => 'Wireless Earbuds Pro',
    'clean_title' => 'Wireless Earbuds Pro',
    'h1' => 'Wireless Earbuds Pro',
    'slug' => 'wireless-earbuds-pro-1573031446314459151',
    'price_usd' => 29.99,
    'original_price_usd' => 59.99,
    'discount_pct' => 50,
    'commission_tier' => 'G',
    'priority_weight' => 7,
    'brand' => 'SoundCore',
    'image_url' => 'https://www.dhresource.com/600x600/test.jpg',
    'affiliate_link' => 'https://www.dhgate.com/product/test/123.html?f=bm%7Caff',
    'rating' => 4.8,
    'sales' => 250,
    'description' => 'Clean wireless earbuds description.',
    'specs' => json_encode(['item_code' => '123', 'free_shipping' => true]),
    'active' => 1,
    'status' => 'active',
    'last_checked' => '2026-12-09 10:00:00',
    'updated_at' => '2026-12-09 10:00:00',
];

function renderTemplateForTest(string $file, array $vars): string
{
    extract($vars, EXTR_SKIP);
    ob_start();
    include $file;
    return (string) ob_get_clean();
}

$pages = [
    'home' => renderTemplateForTest(__DIR__ . '/../templates/home.php', [
        'categorias' => $categorias,
        'partners' => $partners,
        'counts' => [1 => 50000, 2 => 40000],
        'total' => 1169349,
        'totalPages' => 10,
        'page' => 1,
        'order' => 'priority',
        'biggest' => [$sampleProd],
        'topRated' => [$sampleProd],
        'newest' => [$sampleProd],
        'deals' => [$sampleProd],
        'title' => 'Home | MrHub Compara',
        'desc' => 'Desc',
        'canonical' => SITE_URL . '/',
        'itemList' => itemListLd([$sampleProd]),
    ]),
    'deal' => renderTemplateForTest(__DIR__ . '/../templates/deal.php', [
        'categorias' => $categorias,
        'partners' => $partners,
        'p' => $sampleProd,
        'history' => [
            ['price' => 34.99, 'collected_at' => '2026-12-01'],
            ['price' => 29.99, 'collected_at' => '2026-12-09'],
        ],
        'related' => [$sampleProd],
        'isOutOfStock' => false,
        'title' => 'Wireless Earbuds Pro for $29.99 | MrHub Compara',
        'desc' => 'Desc',
        'canonical' => SITE_URL . '/produto/' . $sampleProd['slug'],
        'ogType' => 'product',
        'ogImage' => $sampleProd['image_url'],
    ]),
    'category' => renderTemplateForTest(__DIR__ . '/../templates/category.php', [
        'categorias' => $categorias,
        'partners' => $partners,
        'cat' => $categorias[0],
        'products' => [$sampleProd],
        'total' => 50000,
        'totalPages' => 5,
        'page' => 1,
        'order' => 'priority',
        'title' => 'Electronics | MrHub Compara',
        'desc' => 'Desc',
        'canonical' => SITE_URL . '/category/electronics',
    ]),
    'search' => renderTemplateForTest(__DIR__ . '/../templates/search.php', [
        'categorias' => $categorias,
        'partners' => $partners,
        'q' => 'earbuds',
        'products' => [$sampleProd],
        'total' => 1045,
        'totalPages' => 5,
        'page' => 1,
        'order' => 'rating',
        'searchOrder' => 'rating',
        'title' => 'Search | MrHub Compara',
        'desc' => 'Desc',
        'canonical' => SITE_URL . '/search?q=earbuds',
        'robotsMeta' => 'noindex, follow',
    ]),
];

$checks = 0;
$fail = 0;
$assert = static function (bool $ok, string $label) use (&$checks, &$fail): void {
    $checks++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $label . "\n";
    if (!$ok) {
        $fail++;
    }
};

foreach ($pages as $name => $html) {
    preg_match_all('/<h1\b[^>]*>.*?<\/h1>/is', $html, $h1s);
    $h1Count = count($h1s[0]);
    preg_match('/<header\b.*?<\/header>/is', $html, $hdr);
    $hdrHasH1 = preg_match('/<h1\b/i', $hdr[0] ?? '') === 1;
    $assert($h1Count === 1 && !$hdrHasH1, "[{$name}] exactly 1 <h1> and none in <header>");

    preg_match_all('/<a\b[^>]*href="https?:\/\/[^"]*dhgate\.com[^"]*"[^>]*>/is', $html, $links);
    $allSponsored = true;
    foreach ($links[0] as $aTag) {
        if (!str_contains($aTag, 'rel="sponsored noopener noreferrer"') || !str_contains($aTag, 'target="_blank"')) {
            $allSponsored = false;
        }
    }
    $assert($allSponsored, "[{$name}] all outbound DHgate links have rel=\"sponsored noopener noreferrer\" + target=\"_blank\" (" . count($links[0]) . ' link(s))');
}

$dealHtml = $pages['deal'];
$assert(str_contains($dealHtml, 'class="has-sticky-cta"'), 'PDP sets body.has-sticky-cta');
$assert(str_contains($dealHtml, 'class="sticky-mobile-cta"'), 'PDP renders mobile sticky bottom CTA bar');
$assert(str_contains($dealHtml, 'fetchpriority="high"'), 'PDP main image has fetchpriority="high"');
$assert(str_contains($dealHtml, 'loading="lazy"'), 'PDP related cards have loading="lazy"');
$assert(str_contains($dealHtml, '"@type": "Product"'), 'PDP emits Schema.org Product JSON-LD');
$assert(str_contains($dealHtml, '"@type": "BreadcrumbList"'), 'PDP emits Schema.org BreadcrumbList JSON-LD');
$assert(str_contains($dealHtml, '<h2 id="title-description">'), 'PDP renders semantic <h2> for description');
$assert(str_contains($dealHtml, '<h2 id="title-specs">'), 'PDP renders semantic <h2> for specifications');
$assert(str_contains($dealHtml, '<h2 id="title-related">'), 'PDP renders semantic <h2> for related deals');
$assert(str_contains($pages['home'], 'data-carousel'), 'Home renders horizontal discovery strips');
$assert(str_contains($pages['home'], 'hero-cat-rail'), 'Home renders desktop category sidebar rail');
$assert(str_contains($pages['home'], 'grid grid-5'), 'Home renders responsive 5-col desktop / 2-col mobile grid');
$assert(str_contains($pages['category'], 'id="filter-drawer"'), 'Category renders responsive filter sidebar/drawer');
$assert(str_contains($pages['search'], 'id="filter-drawer"'), 'Search renders responsive filter sidebar/drawer');

// GEO checks (seo-geo skill)
$assert(str_contains($dealHtml, 'max-snippet:-1'), 'Header emits max-snippet:-1 for AI Overviews');
$assert(!str_contains($dealHtml, 'article:modified_time'), 'Header omits an unverifiable article modification time');
$assert(str_contains($dealHtml, 'SpeakableSpecification'), 'WebPage JSON-LD includes SpeakableSpecification');
$assert(str_contains($dealHtml, 'class="geo-answer"'), 'PDP renders .geo-answer citability block');
$assert(str_contains($dealHtml, 'class="geo-table"'), 'PDP renders comparative .geo-table');
$assert(str_contains($pages['home'], 'class="geo-answer"'), 'Home renders .geo-answer citability block');
$assert(str_contains($pages['home'], 'class="geo-table"'), 'Home renders category summary .geo-table');
$assert(str_contains($pages['category'], 'class="geo-answer"'), 'Category renders .geo-answer citability block');

$pdpGeo = buildProductGeoSummary($sampleProd, 24.99, 59.99, false);
$pdpWords = count(preg_split('/\s+/', trim($pdpGeo)) ?: []);
$assert($pdpWords >= 35 && $pdpWords <= 167, "buildProductGeoSummary() concise factual range (got {$pdpWords} words)");
$assert(isBoilerplateDescription('Thank you very much for your browsing, I hope our products will not let you down.'), 'isBoilerplateDescription() flags DHgate thank-you filler');
$assert(cleanDisplayDescription('Compact aluminum USB-C hub with 4K HDMI output and 100W power delivery.') !== null, 'cleanDisplayDescription() preserves real product specs');
$assert(substr_count($dealHtml, 'rel="alternate" hreflang=') === 2, 'Header emits clean en-sg + x-default hreflang (no multi-country duplicates)');

$catGeo = buildCategoryGeoSummary($categorias[0], 50000, ['min' => 1.50, 'avg' => 24.90, 'max' => 499.00]);
$catWords = count(preg_split('/\s+/', trim($catGeo)) ?: []);
$assert($catWords >= 134 && $catWords <= 167, "buildCategoryGeoSummary() optimal 134-167w citation range (got {$catWords} words)");

echo "\n{$checks} UI/SEO template checks, {$fail} failure(s).\n";
exit($fail === 0 ? 0 : 1);
