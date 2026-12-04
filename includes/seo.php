<?php
/**
 * MrHub Compara — includes/seo.php
 * SEO / GEO rules (same discipline as MaxPet, English version):
 * - Title: 50-60 chars, main keyword first, brand last.
 * - Description: 145-160 chars, benefit + proof + CTA.
 * - Canonical: pagination has its own canonical. Search = noindex, follow.
 * - hreflang: en-SG, en-MY, en-PH, en-GB (+ x-default = en-SG).
 * - JSON-LD Product: USD, priceValidUntil +7 days, real availability.
 */
declare(strict_types=1);

function truncateWords(string $s, int $max): string
{
    $s = trim(preg_replace('/\s+/', ' ', $s) ?? '');
    if (mb_strlen($s) <= $max) return $s;
    $cut = mb_substr($s, 0, $max);
    $pos = mb_strrpos($cut, ' ');
    if ($pos !== false && $pos > $max - 20) $cut = mb_substr($cut, 0, $pos);
    return rtrim($cut, ' .,;:');
}

function optimizeTitle(string $base, int $max = 60): string
{
    // Guarantees " | MrHub Compara" at the end, never over 60 chars.
    $suffix = ' | MrHub Compara';
    $base = trim($base);
    if (str_ends_with($base, $suffix)) return truncateWords($base, $max);
    $limit = $max - mb_strlen($suffix);
    return truncateWords($base, $limit) . $suffix;
}

function optimizeDesc(string $desc, int $max = 155): string
{
    return truncateWords(strip_tags($desc), $max);
}

/** Deal title: short title + price + discount, max 60 chars. */
function titleDeal(array $p): string
{
    $short = truncateWords((string) $p['title'], 28);
    $price = formatPriceUSD((float) $p['price_usd']);
    $extra = !empty($p['discount_pct']) ? " -{$p['discount_pct']}%" : '';
    return optimizeTitle("{$short} for {$price}{$extra}", 60);
}

function descDeal(array $p): string
{
    $price = formatPriceUSD((float) $p['price_usd']);
    $disc = !empty($p['discount_pct']) ? " (-{$p['discount_pct']}%)" : '';
    $rating = !empty($p['rating']) ? ', rated ' . number_format((float) $p['rating'], 1) . ' of 5' : '';
    $txt = truncateWords((string) $p['title'], 45)
        . " for {$price}{$disc} on " . ($p['partner_name'] ?? 'DHgate')
        . $rating . '. Price checked daily in USD. Confirm the final price before you buy!';
    return optimizeDesc($txt, 155);
}

/** Category titles — real search terms, not just the internal name. */
function titleCategory(array $cat, int $page = 1): string
{
    $map = [
        'electronics'           => 'Electronics Deals in Singapore & Malaysia',
        'fashion-apparel'       => 'Fashion Deals in Singapore & Malaysia',
        'home-living'           => 'Home & Living Deals in Singapore & Malaysia',
        'beauty-health'         => 'Beauty & Health Deals in Singapore',
        'computers-networking'  => 'Computer Deals in Singapore & Malaysia',
        'toys-hobbies'          => 'Toys & Hobbies Deals in Singapore',
        'bags-jewelry'          => 'Bags & Jewelry Deals in Singapore',
        'automotive'            => 'Car Accessories Deals in Singapore',
    ];
    $base = $map[$cat['slug']] ?? ($cat['name'] . ' Deals in Singapore');
    if ($page > 1) $base .= " — Page {$page}";
    return optimizeTitle($base, 60);
}

function seoMeta(string $title, string $description, string $canonical, string $ogImage = '', string $robots = 'index, follow', string $keywords = ''): void
{
    $title = esc(truncateWords($title, 60));
    $desc = esc(optimizeDesc($description, 155));
    $canon = esc($canonical);
    $img = $ogImage ?: SITE_URL . '/assets/img/og-mrhubcompara.jpg';
    echo "<title>{$title}</title>\n";
    echo "<meta name=\"description\" content=\"{$desc}\">\n";
    if ($keywords !== '') echo "<meta name=\"keywords\" content=\"" . esc($keywords) . "\">\n";
    echo "<meta name=\"robots\" content=\"" . esc($robots) . "\">\n";
    echo "<link rel=\"canonical\" href=\"{$canon}\">\n";
    foreach (SITE_LOCALES as $loc) {
        $href = $canon;
        echo "<link rel=\"alternate\" hreflang=\"" . strtolower($loc) . "\" href=\"" . esc($href) . "\">\n";
    }
    echo "<link rel=\"alternate\" hreflang=\"x-default\" href=\"" . esc($canon) . "\">\n";
    echo "<meta property=\"og:type\" content=\"website\">\n";
    echo "<meta property=\"og:locale\" content=\"en_SG\">\n";
    echo "<meta property=\"og:locale:alternate\" content=\"en_MY\">\n";
    echo "<meta property=\"og:locale:alternate\" content=\"en_PH\">\n";
    echo "<meta property=\"og:title\" content=\"{$title}\">\n";
    echo "<meta property=\"og:description\" content=\"{$desc}\">\n";
    echo "<meta property=\"og:url\" content=\"{$canon}\">\n";
    echo "<meta property=\"og:site_name\" content=\"MrHub Compara\">\n";
    echo "<meta property=\"og:image\" content=\"" . esc($img) . "\">\n";
    echo "<meta name=\"twitter:card\" content=\"summary_large_image\">\n";
    echo "<meta name=\"twitter:title\" content=\"{$title}\">\n";
    echo "<meta name=\"twitter:description\" content=\"{$desc}\">\n";
    echo "<meta name=\"twitter:image\" content=\"" . esc($img) . "\">\n";
}

function jsonLd(array $data): void
{
    echo '<script type="application/ld+json">' . "\n";
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    echo "\n</script>\n";
}

function breadcrumbLd(array $items): array
{
    $list = [];
    foreach ($items as $i => $it) {
        $list[] = ['@type' => 'ListItem', 'position' => $i + 1, 'name' => $it['name'], 'item' => $it['url']];
    }
    return ['@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => $list];
}

function productLd(array $p): array
{
    $data = [
        '@context' => 'https://schema.org',
        '@type' => 'Product',
        'name' => truncateWords((string) $p['title'], 120),
        'sku' => (string) $p['awin_product_id'],
        'image' => $p['image_url'] ?: SITE_URL . '/assets/img/logo.png',
        'description' => optimizeDesc((string) ($p['description'] ?: $p['title']), 155),
        'url' => SITE_URL . '/deal/' . $p['slug'],
        'brand' => ['@type' => 'Brand', 'name' => $p['brand'] ?? ($p['partner_name'] ?? 'DHgate')],
        'offers' => [
            '@type' => 'Offer',
            'url' => $p['affiliate_link'],
            'priceCurrency' => 'USD',
            'price' => (float) $p['price_usd'],
            'priceValidUntil' => date('Y-m-d', strtotime('+7 days')),
            'availability' => ((int) $p['active'] === 1) ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock',
            'seller' => ['@type' => 'Organization', 'name' => $p['partner_name'] ?? 'DHgate'],
        ],
    ];
    if (!empty($p['rating']) && (float) $p['rating'] > 0) {
        $data['aggregateRating'] = [
            '@type' => 'AggregateRating',
            'ratingValue' => (float) $p['rating'],
            'bestRating' => 5,
            'reviewCount' => max(1, (int) ($p['sales'] ?? 1)),
        ];
    }
    return $data;
}

function websiteLd(): array
{
    return [
        '@context' => 'https://schema.org',
        '@type' => 'WebSite',
        'name' => 'MrHub Compara',
        'url' => SITE_URL,
        'inLanguage' => 'en-SG',
        'potentialAction' => [
            '@type' => 'SearchAction',
            'target' => SITE_URL . '/search?q={search_term_string}',
            'query-input' => 'required name=search_term_string',
        ],
    ];
}

function organizationLd(): array
{
    return [
        '@context' => 'https://schema.org',
        '@type' => 'Organization',
        'name' => 'MrHub Compara',
        'url' => SITE_URL,
        'logo' => SITE_URL . '/assets/img/logo.png',
        'description' => 'MrHub Compara curates and compares daily deals from Awin affiliate partners — starting with DHgate — for shoppers in Singapore, Malaysia and the Philippines. Prices in USD.',
        'sameAs' => [],
    ];
}

/** FAQ per category — real questions, different per category (GEO). */
function faqForCategory(string $slug): array
{
    $map = [
        'electronics' => [
            ['q' => 'Are electronics from DHgate reliable?', 'a' => 'Check the seller rating, the warranty terms and the reviews before you buy. Compare the USD price here first, then confirm shipping, voltage and plug type on the partner store.'],
            ['q' => 'Will a gadget bought online work in Singapore?', 'a' => 'Singapore and Malaysia use 230V with Type G plugs; the Philippines uses 220V with Type A/B plugs. Check the charger and voltage in the product specs before checkout.'],
            ['q' => 'How do I know the discount is real?', 'a' => 'We show the current price against the original price and track price history. Discounts above 85% are rejected as unrealistic and never shown.'],
        ],
        'fashion-apparel' => [
            ['q' => 'Do Asian sizes run smaller?', 'a' => 'Yes, Asian sizing often runs smaller than US or EU sizes. Always check the size chart in centimetres on the partner store before ordering.'],
            ['q' => 'Can I return fashion items?', 'a' => 'Return terms depend on the partner store. Check the return window and who pays return shipping before you buy.'],
            ['q' => 'How do I find the best fashion deal?', 'a' => 'Compare the same style across partners here, sort by biggest discount, and check the fabric mix — cotton and linen breathe best in tropical heat.'],
        ],
        'home-living' => [
            ['q' => 'What plug type do I need in Singapore and Malaysia?', 'a' => 'Singapore and Malaysia use Type G plugs at 230V. The Philippines uses Type A/B at 220V. Check the product specs before ordering lamps or appliances.'],
            ['q' => 'How do I choose the right bedding size?', 'a' => 'Bedding sizes differ by country. Measure your mattress and confirm single, queen and king dimensions on the partner store.'],
            ['q' => 'Are home products shipped from China?', 'a' => 'Most DHgate sellers ship from China. Delivery times vary — check the estimated delivery date on the partner store before checkout.'],
        ],
        'beauty-health' => [
            ['q' => 'Are beauty products on DHgate genuine?', 'a' => 'Buy from highly rated sellers, check batch codes and seals, and avoid listings with replica or fake-brand wording — we filter those out.'],
            ['q' => 'Do I need to check expiry dates?', 'a' => 'Yes. Skincare and cosmetics have expiry dates — confirm them on the partner store and patch-test new products before full use.'],
            ['q' => 'Can I import supplements to Singapore?', 'a' => 'Supplements are regulated. Check local rules in Singapore, Malaysia and the Philippines before ordering, and consult a professional if unsure.'],
        ],
        'computers-networking' => [
            ['q' => 'How much RAM do I need?', 'a' => '8 GB is fine for browsing and office work; 16 GB is better for photo editing and gaming. Check the specs against what you actually do.'],
            ['q' => 'Will the keyboard layout match mine?', 'a' => 'Most listings in Asia use the US keyboard layout. Confirm the layout in the specs before you buy.'],
            ['q' => 'Is the warranty valid in my country?', 'a' => 'Warranty coverage varies by seller and brand. Check the warranty terms on the partner store before checkout.'],
        ],
        'toys-hobbies' => [
            ['q' => 'Are toys safe for children?', 'a' => 'Check the recommended age and safety marks, and confirm batteries are included or not. Supervise small children with small parts.'],
            ['q' => 'Can I fly a drone in Singapore?', 'a' => 'Drones are regulated in Singapore, Malaysia and the Philippines. Check weight limits, registration rules and no-fly zones before you buy.'],
            ['q' => 'What is a good gift for a hobbyist?', 'a' => 'Model kits, puzzles and board games are safe picks. Compare prices and discounts here and check the difficulty level in the description.'],
        ],
        'bags-jewelry' => [
            ['q' => 'How can I tell genuine leather from PU leather?', 'a' => 'Check the material in the specs: genuine leather costs more and ages differently from PU leather. If the price looks too low for real leather, it probably is not.'],
            ['q' => 'Is the jewelry hypoallergenic?', 'a' => 'Confirm the metal — sterling silver and stainless steel are usually safe for sensitive skin. Check the specs on the partner store.'],
            ['q' => 'Can I return a bag if it does not fit?', 'a' => 'Return terms depend on the partner store. Check the return window and the strap measurements before you buy.'],
        ],
        'automotive' => [
            ['q' => 'How do I know a part fits my car?', 'a' => 'Confirm the exact make, model and year in the listing. Wrong fitment is the most common reason for returns.'],
            ['q' => 'What do I need for a dash cam?', 'a' => 'A dash cam needs a compatible power source and a memory card, which is often sold separately. Check both in the specs.'],
            ['q' => 'How do I choose the right tyre size?', 'a' => 'Match the tyre size, load rating and speed rating to your current tyres and your car manual.'],
        ],
    ];
    return $map[$slug] ?? [
        ['q' => 'Is the price on MrHub Compara the final price?', 'a' => 'Prices are checked daily via the Awin feed, but they can change on the partner store. Always confirm the final price before checkout.'],
        ['q' => 'Does MrHub Compara sell the products?', 'a' => 'No. We curate and compare deals and redirect you to the partner store, where the purchase is completed.'],
    ];
}
