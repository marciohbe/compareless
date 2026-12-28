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

/**
 * Truncate to a length inside [$min, $max]: cut at the last space
 * in that range, so the result is never shorter than $min (when a
 * space exists there) and never longer than $max.
 */
function truncateToRange(string $s, int $min, int $max): string
{
    $s = trim(preg_replace('/\s+/', ' ', $s) ?? '');
    if (mb_strlen($s) <= $max) return $s;
    $cut = mb_substr($s, 0, $max);
    $pos = mb_strrpos($cut, ' ');
    if ($pos !== false && $pos >= $min) {
        return rtrim(mb_substr($cut, 0, $pos), ' .,;:');
    }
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

/** Stopwords removed when extracting keywords from a title. */
const SEO_STOPWORDS = [
    'a', 'an', 'the', 'with', 'for', 'and', 'or', 'of', 'in', 'on', 'to',
    'by', 'at', 'from', 'is', 'are', 'new', 'set', 'pack', 'pcs', 'piece',
];

/**
 * Clean a raw feed title for display (H1 / card / alt text):
 * strip spam phrases (via cleanTitle), drop duplicate words
 * (case-insensitive, first occurrence wins), max ~80 chars.
 * Never returns the raw feed title unchanged when it contains
 * spam or duplicates.
 */
function cleanDealTitle(string $raw, int $max = 80): string
{
    $s = cleanTitle($raw, 255);
    // Extra filler that cleanTitle() does not strip.
    $s = preg_replace('/\bdemo\b/i', ' ', $s) ?? $s;
    $s = str_replace(['—', '–', '|', '*', '"', '”', '“'], ' ', $s);
    $s = trim(preg_replace('/\s+/', ' ', $s) ?? '');
    $s = trim($s, " .,;:!-");
    if ($s === '') {
        return 'Deal';
    }
    $words = preg_split('/\s+/', $s) ?: [];
    $seen = [];
    $out = [];
    foreach ($words as $w) {
        $key = mb_strtolower($w, 'UTF-8');
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $out[] = $w;
    }
    return truncateWords(implode(' ', $out), $max);
}

function humanizeSlug(string $slug): string
{
    return ucwords(str_replace('-', ' ', $slug));
}

/**
 * Extract 5-8 deduped keywords for a deal.
 * 2-word phrases from the cleaned title first, then brand,
 * product_type, category + "deals", partner + "deals" and
 * "Singapore deals". Padded with generic terms when short.
 *
 * @return string[] comma-ready keywords, 5-8 items
 */
function extractDealKeywords(array $p, string $cleanTitle): array
{
    $tokens = [];
    foreach (preg_split('/\s+/', mb_strtolower($cleanTitle, 'UTF-8')) ?: [] as $t) {
        $t = trim($t, " .,;:!-()'");
        if ($t === '' || in_array($t, SEO_STOPWORDS, true)) {
            continue;
        }
        $tokens[] = $t;
    }
    $out = [];
    $seen = [];
    $add = function (string $kw) use (&$out, &$seen): void {
        $kw = trim($kw);
        if ($kw === '') {
            return;
        }
        $key = mb_strtolower($kw, 'UTF-8');
        if (isset($seen[$key])) {
            return;
        }
        $seen[$key] = true;
        $out[] = $kw;
    };

    // 2-word phrases from the title (max 3).
    $phrases = 0;
    for ($i = 0; $i + 1 < count($tokens) && $phrases < 3; $i++) {
        $add($tokens[$i] . ' ' . $tokens[$i + 1]);
        $phrases++;
    }
    if (!empty($p['brand'])) {
        $add((string) $p['brand']);
    }
    if (!empty($p['specs']['product_type'])) {
        $add((string) $p['specs']['product_type']);
    } elseif (!empty($p['product_type'])) {
        $add((string) $p['product_type']);
    }
    $categoryName = $p['category_name']
        ?? (!empty($p['category_slug']) ? humanizeSlug((string) $p['category_slug']) : '');
    if ($categoryName !== '') {
        $add(mb_strtolower($categoryName, 'UTF-8') . ' deals');
    }
    $partner = $p['partner_name'] ?? 'DHgate';
    $add($partner . ' deals');
    $add('Singapore deals');

    // Pad to 5 when the title/brand gave too few.
    foreach (['deals Malaysia', 'compare prices Asia', 'deals Philippines', 'online deals Asia'] as $pad) {
        if (count($out) >= 5) {
            break;
        }
        $add($pad);
    }
    return array_slice($out, 0, 8);
}

/**
 * Build the per-deal SEO fields for one product row.
 * Input: a product array as returned by mapFeedRow() / the DB
 * (title = raw or cleaned feed title, price_usd, discount_pct,
 * brand, partner_name, category_name/category_slug, specs).
 * Returns: clean_title, h1, seo_title (50-60), seo_description
 * (145-160), seo_keywords (5-8, comma-joined).
 */
function buildDealSeo(array $p): array
{
    $clean = cleanDealTitle((string) ($p['title'] ?? ''), 80);
    $price = (float) ($p['price_usd'] ?? 0);
    $discount = !empty($p['discount_pct']) ? (int) $p['discount_pct'] : null;
    $partner = $p['partner_name'] ?? 'DHgate';

    // --- seo_title: 50-60 chars, keyword first, price + discount,
    // brand "| MrHub Compara" last, never over 60. ---
    $pricePart = ' for ' . formatPriceUSD($price) . ($discount !== null ? ' -' . $discount . '%' : '');
    $suffix = ' | MrHub Compara';
    $available = 60 - mb_strlen($suffix) - mb_strlen($pricePart);
    $titlePart = truncateWords($clean, max(10, $available));
    // Never end the title part on a dangling preposition/article
    // ("Smart LED Desk Lamp with for $24.99" reads badly).
    $titleWords = preg_split('/\s+/', $titlePart) ?: [];
    while (count($titleWords) > 2 && in_array(mb_strtolower(end($titleWords), 'UTF-8'), SEO_STOPWORDS, true)) {
        array_pop($titleWords);
    }
    $titlePart = implode(' ', $titleWords);
    $seoTitle = $titlePart . $pricePart . $suffix;
    // Pad very short titles (word-boundary cut) back up to >= 50.
    foreach ([' deal', ' offer'] as $pad) {
        if (mb_strlen($seoTitle) >= 50 || mb_strlen($seoTitle) + mb_strlen($pad) > 60) {
            break;
        }
        $seoTitle = $titlePart . $pad . $pricePart . $suffix;
        $titlePart .= $pad;
    }
    if (mb_strlen($seoTitle) > 60) {
        $seoTitle = optimizeTitle($titlePart . $pricePart, 60);
    }

    // --- seo_description: 145-160 chars, benefit + price + discount
    // + partner + verified-daily line + CTA, word-boundary cut. ---
    $desc = $clean . $pricePart . ' on ' . $partner
        . '. Listed in USD for Singapore, Malaysia & the Philippines.';
    foreach ([' Compare now!', ' Save today!', ' Shop now!'] as $pad) {
        if (mb_strlen($desc) >= 145 || mb_strlen($desc) + mb_strlen($pad) > 160) {
            break;
        }
        $desc .= $pad;
    }
    if (mb_strlen($desc) < 145 && !empty($p['description'])) {
        $room = 160 - mb_strlen($desc) - 1;
        if ($room > 10) {
            $desc .= ' ' . truncateWords((string) $p['description'], $room);
        }
    }
    if (mb_strlen($desc) > 160) {
        $desc = truncateToRange($desc, 145, 160);
    }

    $keywords = extractDealKeywords($p, $clean);

    return [
        'clean_title' => $clean,
        'h1' => $clean,
        'seo_title' => $seoTitle,
        'seo_description' => $desc,
        'seo_keywords' => implode(', ', $keywords),
    ];
}

/** Deal title: stored seo_title when present, else build it. */
function titleDeal(array $p): string
{
    if (!empty($p['seo_title'])) {
        return truncateWords((string) $p['seo_title'], 60);
    }
    return buildDealSeo($p)['seo_title'];
}

function descDeal(array $p): string
{
    if (!empty($p['seo_description'])) {
        return optimizeDesc((string) $p['seo_description'], 155);
    }
    return buildDealSeo($p)['seo_description'];
}

/** Keyword-rich H1 for a category page (not just the category name). */
function categoryH1(array $cat): string
{
    $map = [
        'electronics' => 'Electronics Deals in Singapore & Malaysia',
        'fashion-apparel' => 'Fashion Deals in Singapore & Malaysia',
        'home-living' => 'Home & Living Deals in Singapore & Malaysia',
        'beauty-health' => 'Beauty & Health Deals in Singapore',
        'computers-networking' => 'Computer Deals in Singapore & Malaysia',
        'toys-hobbies' => 'Toys & Hobbies Deals in Singapore',
        'bags-jewelry' => 'Bags & Jewelry Deals in Singapore',
        'automotive' => 'Car Accessories Deals in Singapore',
    ];
    return $map[$cat['slug']] ?? ($cat['name'] . ' Deals in Singapore & Malaysia');
}

/** Keyword-rich H1 for a partner page (not just "DHgate deals"). */
function partnerH1(array $partner): string
{
    return $partner['name'] . ' Deals in Singapore & Malaysia';
}

/**
 * ItemList JSON-LD for the deals shown on a page (home / category).
 * Each item carries name + URL + USD price.
 */
function itemListLd(array $products, string $listName = 'Deals'): array
{
    $items = [];
    foreach (array_values($products) as $i => $p) {
        $name = $p['clean_title'] ?? $p['h1'] ?? $p['title'] ?? '';
        $items[] = [
            '@type' => 'ListItem',
            'position' => $i + 1,
            'name' => truncateWords((string) $name, 80),
            'url' => SITE_URL . '/produto/' . $p['slug'],
            'item' => array_filter([
                '@type' => 'Product',
                'name' => truncateWords((string) $name, 80),
                'url' => SITE_URL . '/produto/' . $p['slug'],
                'image' => !empty($p['image_url']) ? (string) $p['image_url'] : null,
                'offers' => [
                    '@type' => 'Offer',
                    'priceCurrency' => 'USD',
                    'price' => (float) ($p['price_usd'] ?? 0),
                ],
            ], static fn($v) => $v !== null),
        ];
    }
    return [
        '@context' => 'https://schema.org',
        '@type' => 'ItemList',
        'name' => $listName,
        'itemListElement' => $items,
    ];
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
    if ($page > 1) {
        // Keep page number inside the title budget; never truncate its distinguishing suffix.
        return optimizeTitle($cat['name'] . ' Deals - Page ' . $page, 60);
    }
    return optimizeTitle($base, 60);
}

/**
 * Return true when a feed description is generic DHgate seller boilerplate
 * (e.g. "Thank you very much for your browsing, I hope our products will
 * not let you down") that adds duplicate thin text rather than real specs.
 */
function isBoilerplateDescription(?string $raw): bool
{
    if ($raw === null) {
        return true;
    }
    $text = trim(preg_replace('/\s+/', ' ', strip_tags($raw)) ?? '');
    if ($text === '' || mb_strlen($text, 'UTF-8') < 18) {
        return true;
    }
    $lower = mb_strtolower($text, 'UTF-8');
    if (in_array($lower, ['none', 'null', 'n/a', 'na', '-', 'nil'], true)) {
        return true;
    }
    $patterns = [
        '/^thank you (?:very much )?for your browsing\b/i',
        '/^dear (?:customer|friend|buyer)\b/i',
        '/^welcome to (?:our|my) store\b/i',
        '/i hope our products will not let you down/i',
        '/if you have any questions,? please (?:feel free to )?contact/i',
    ];
    foreach ($patterns as $pat) {
        if (preg_match($pat, $text) === 1 && mb_strlen($text, 'UTF-8') < 220) {
            return true;
        }
    }
    return false;
}

/** Return a clean, non-boilerplate product description for display/SEO, or null. */
function cleanDisplayDescription(?string $raw, int $max = 2000): ?string
{
    if (isBoilerplateDescription($raw)) {
        return null;
    }
    $text = trim(preg_replace('/\s+/', ' ', strip_tags((string) $raw)) ?? '');
    return $text !== '' ? mb_substr($text, 0, $max) : null;
}

function geoLastVerifiedTimestamp(): int
{
    static $ts = null;
    if ($ts !== null) {
        return $ts;
    }
    $cacheFile = __DIR__ . '/../logs/catalog_stats_cache.json';
    if (is_file($cacheFile)) {
        $raw = @file_get_contents($cacheFile);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (is_array($data) && !empty($data['ts'])) {
            return $ts = (int) $data['ts'];
        }
    }
    return $ts = time();
}

function geoLastVerifiedIso(): string
{
    return gmdate('c', geoLastVerifiedTimestamp());
}

function geoLastVerifiedDisplay(): string
{
    return date('d M Y', geoLastVerifiedTimestamp());
}

function seoMeta(string $title, string $description, string $canonical, string $ogImage = '', string $robots = 'index, follow', string $keywords = '', string $ogType = 'website', ?string $prevUrl = null, ?string $nextUrl = null): void
{
    $title = esc(truncateWords($title, 60));
    $desc = esc(optimizeDesc($description, 155));
    $canon = esc($canonical);
    $img = $ogImage ?: SITE_URL . '/assets/img/og-mrhubcompara.jpg';
    $robotsEffective = str_starts_with(strtolower(trim($robots)), 'index')
        ? $robots . ', max-snippet:-1, max-image-preview:large, max-video-preview:-1'
        : $robots;
    echo "<title>{$title}</title>\n";
    echo "<meta name=\"description\" content=\"{$desc}\">\n";
    if ($keywords !== '') echo "<meta name=\"keywords\" content=\"" . esc($keywords) . "\">\n";
    echo "<meta name=\"author\" content=\"MrHub Compara\">\n";
    echo "<meta name=\"robots\" content=\"" . esc($robotsEffective) . "\">\n";
    echo "<link rel=\"canonical\" href=\"{$canon}\">\n";
    if ($prevUrl !== null && $prevUrl !== '') echo "<link rel=\"prev\" href=\"" . esc($prevUrl) . "\">\n";
    if ($nextUrl !== null && $nextUrl !== '') echo "<link rel=\"next\" href=\"" . esc($nextUrl) . "\">\n";
    echo "<link rel=\"alternate\" type=\"text/plain\" href=\"" . esc(rtrim(SITE_URL, '/') . '/llms.txt') . "\" title=\"LLMs Context\">\n";
    // Emit self-referencing hreflang matching the single-language en-SG catalog
    // plus x-default, avoiding redundant multi-country tags on identical URLs.
    echo "<link rel=\"alternate\" hreflang=\"en-sg\" href=\"{$canon}\">\n";
    echo "<link rel=\"alternate\" hreflang=\"x-default\" href=\"{$canon}\">\n";
    $ogType = in_array($ogType, ['website', 'product'], true) ? $ogType : 'website';
    echo "<meta property=\"og:type\" content=\"{$ogType}\">\n";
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
    // No aggregateRating: the feed has no review count, and sales
    // is NOT reviewCount — emitting one would be misleading
    // structured data (2026-12-04 SEO/GEO audit).
    $name = $p['h1'] ?? $p['clean_title'] ?? $p['title'];
    $specs = !empty($p['specs']) && is_string($p['specs']) ? (json_decode($p['specs'], true) ?: []) : (is_array($p['specs'] ?? null) ? $p['specs'] : []);
    $isInStock = (($p['status'] ?? 'active') === 'active') && ((int) ($p['active'] ?? 1) === 1);
    $productPageUrl = SITE_URL . '/produto/' . $p['slug'];
    $sku = !empty($p['dhgate_id'])
        ? (string) $p['dhgate_id']
        : (string) ($p['awin_product_id'] ?? $p['id'] ?? '');
    $offer = [
        '@type' => 'Offer',
        'url' => !empty($p['affiliate_link']) ? (string) $p['affiliate_link'] : $productPageUrl,
        'priceCurrency' => 'USD',
        'price' => (float) $p['price_usd'],
        'itemCondition' => 'https://schema.org/NewCondition',
        'availability' => $isInStock ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock',
        'seller' => ['@type' => 'Organization', 'name' => $p['partner_name'] ?? 'DHgate'],
    ];
    if (!empty($p['original_price_usd']) && (float) $p['original_price_usd'] > (float) $p['price_usd']) {
        $offer['priceSpecification'] = [
            '@type' => 'UnitPriceSpecification',
            'priceType' => 'https://schema.org/ListPrice',
            'priceCurrency' => 'USD',
            'price' => (float) $p['original_price_usd'],
        ];
    }
    if (($specs['free_shipping'] ?? null) === true) {
        $offer['shippingDetails'] = [
            '@type' => 'OfferShippingDetails',
            'shippingRate' => [
                '@type' => 'MonetaryAmount',
                'value' => 0,
                'currency' => 'USD',
            ],
        ];
    }
    $data = [
        '@context' => 'https://schema.org',
        '@type' => 'Product',
        'name' => truncateWords((string) $name, 120),
        'sku' => $sku,
        'image' => $p['image_url'] ?: SITE_URL . '/assets/img/logo.png',
        'description' => optimizeDesc((string) (cleanDisplayDescription($p['description'] ?? null) ?: ($name . ' — ' . ($p['category_name'] ?? 'DHgate deal') . ' verified in USD.')), 155),
        'url' => $productPageUrl,
        'brand' => ['@type' => 'Brand', 'name' => $p['brand'] ?? ($p['partner_name'] ?? 'DHgate')],
        'offers' => $offer,
    ];
    return $data;
}

/** FAQPage JSON-LD helper for Home & How-it-works GEO visibility. */
function faqPageLd(array $items): array
{
    return [
        '@context' => 'https://schema.org',
        '@type' => 'FAQPage',
        'mainEntity' => array_map(fn($f) => [
            '@type' => 'Question',
            'name' => $f['q'],
            'acceptedAnswer' => ['@type' => 'Answer', 'text' => $f['a']],
        ], $items),
    ];
}

/** Core portal FAQs for homepage GEO extraction. */
function homeFaqs(): array
{
    return [
        ['q' => 'How does MrHub Compara verify DHgate deals?', 'a' => 'We import DHgate listings in USD, filter out counterfeit or replica wording, reject unrealistic discounts above 85%, and record price history on every change.'],
        ['q' => 'Are prices on MrHub Compara shown in USD?', 'a' => 'Yes. All deals are normalized in USD so shoppers in Singapore, Malaysia, and the Philippines can compare discounts transparently before checking out on DHgate.'],
        ['q' => 'Does MrHub Compara sell products directly?', 'a' => 'No. MrHub Compara is an independent deal curation portal. Clicking View deal redirects you through a verified DHgate affiliate link to complete checkout with DHgate buyer protection.'],
    ];
}

function websiteLd(): array
{
    return [
        '@context' => 'https://schema.org',
        '@type' => 'WebSite',
        '@id' => SITE_URL . '/#website',
        'name' => 'MrHub Compara',
        'url' => SITE_URL,
        'inLanguage' => 'en-SG',
        'publisher' => ['@id' => SITE_URL . '/#organization'],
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
        '@id' => SITE_URL . '/#organization',
        'name' => 'MrHub Compara',
        'alternateName' => 'MrHub Finds',
        'url' => SITE_URL,
        'logo' => SITE_URL . '/assets/img/logo.png',
        'email' => defined('SITE_EMAIL') ? SITE_EMAIL : 'contact@mrhubcompara.com',
        'publishingPrinciples' => SITE_URL . '/how-it-works',
        'knowsAbout' => [
            'DHgate affiliate deals',
            'USD price tracking',
            'Cross-border e-commerce',
            'Consumer electronics deals',
            'Fashion and home living finds',
        ],
        'description' => 'MrHub Compara curates and verifies daily deals from DHgate across 8 product categories for shoppers in Singapore, Malaysia, the Philippines, and globally. Prices in USD.',
        'sameAs' => [],
    ];
}

/**
 * WebPage / AboutPage / ItemPage / CollectionPage JSON-LD with SpeakableSpecification
 * and freshness metadata for Google AI Overviews and generative search engines.
 */
function webPageLd(string $title, string $description, string $url, string $type = 'WebPage', ?string $modifiedIso = null): array
{
    return [
        '@context' => 'https://schema.org',
        '@type' => $type,
        'name' => $title,
        'description' => $description,
        'url' => $url,
        'inLanguage' => 'en-SG',
        ...($modifiedIso !== null ? ['dateModified' => $modifiedIso] : []),
        'isPartOf' => ['@id' => SITE_URL . '/#website'],
        'publisher' => ['@id' => SITE_URL . '/#organization'],
        'speakable' => [
            '@type' => 'SpeakableSpecification',
            'cssSelector' => ['h1', '.geo-answer'],
        ],
    ];
}

/**
 * Build a self-contained 134-167 word factual passage for a product page (GEO citability).
 * Strictly uses real database attributes; never fabricates specifications.
 */
function buildProductGeoSummary(array $p, float $lowest, float $highest, bool $isOutOfStock): string
{
    $name = (string) ($p['h1'] ?? $p['clean_title'] ?? $p['title'] ?? 'DHgate product');
    $category = (string) ($p['category_name'] ?? 'Marketplace');
    $partner = (string) ($p['partner_name'] ?? 'DHgate');
    $priceStr = formatPriceUSD((float) ($p['price_usd'] ?? 0));
    $checkedDate = date('d M Y', strtotime((string) ($p['last_checked'] ?: ($p['updated_at'] ?? 'now'))));
    $sku = !empty($p['dhgate_id']) ? (string) $p['dhgate_id'] : (string) ($p['awin_product_id'] ?? $p['id'] ?? '');
    $specs = !empty($p['specs']) && is_string($p['specs']) ? (json_decode($p['specs'], true) ?: []) : (is_array($p['specs'] ?? null) ? $p['specs'] : []);

    $parts = [];
    $parts[] = "{$name} is listed in {$category} on MrHub Compara at {$priceStr} USD via {$partner} (SKU {$sku}).";

    if (!empty($p['original_price_usd']) && (float) $p['original_price_usd'] > (float) $p['price_usd'] && !empty($p['discount_pct'])) {
        $parts[] = 'Listed markdown: ' . (int) $p['discount_pct'] . '% off the reference price of ' . formatPriceUSD((float) $p['original_price_usd']) . ' USD.';
    }

    $attrBits = [];
    if (!empty($p['brand'])) $attrBits[] = 'Brand: ' . (string) $p['brand'];
    if (!empty($specs['color'])) $attrBits[] = 'Color: ' . (string) $specs['color'];
    if (!empty($specs['product_type'])) $attrBits[] = 'Type: ' . (string) $specs['product_type'];
    if (!empty($specs['google_product_category'])) $attrBits[] = 'Category path: ' . (string) $specs['google_product_category'];
    if (($specs['free_shipping'] ?? null) === true) $attrBits[] = 'Free shipping flagged by merchant';
    if (!empty($p['rating']) && (float) $p['rating'] > 0) $attrBits[] = 'Seller/item rating: ' . number_format((float) $p['rating'], 1) . '/5';
    if (!empty($p['sales']) && (int) $p['sales'] > 0) $attrBits[] = number_format((int) $p['sales']) . ' recorded orders';
    if ($attrBits !== []) {
        $parts[] = implode(' · ', $attrBits) . '.';
    }

    if (abs($highest - $lowest) > 0.009) {
        $parts[] = 'Tracked USD price range: ' . formatPriceUSD($lowest) . ' to ' . formatPriceUSD($highest) . '.';
    }

    $parts[] = $isOutOfStock
        ? "Feed status as of {$checkedDate}: out of stock. Check similar active {$category} items below or verify live seller stock on {$partner}."
        : "Feed status as of {$checkedDate}: in stock. Checkout and buyer protection are completed directly on {$partner}.";

    return implode(' ', $parts);
}

/**
 * Build a self-contained 134-167 word factual passage for a category page (GEO citability).
 */
function buildCategoryGeoSummary(array $cat, int $count, ?array $priceStats): string
{
    $name = (string) ($cat['name'] ?? 'Deals');
    $verifiedDate = geoLastVerifiedDisplay();
    $rangeNote = ($priceStats && ($priceStats['max'] ?? 0) > 0)
        ? ' Verified USD prices in this department currently span from ' . formatPriceUSD((float) $priceStats['min'])
            . ' to ' . formatPriceUSD((float) $priceStats['max'])
            . ', with a catalog average of ' . formatPriceUSD((float) $priceStats['avg']) . '.'
        : ' All listings are normalized in USD and refreshed from DHgate affiliate feeds.';

    $guide = trim(preg_replace('/\s+/', ' ', (string) ($cat['guide_text'] ?? '')) ?? '');

    $passage = $name . ' on MrHub Compara refers to ' . number_format($count)
        . ' active DHgate affiliate listings audited as of ' . $verifiedDate . '.'
        . $rangeNote
        . ' Before reaching this directory, every product passes automated screening that removes counterfeit or replica keywords, strips title spam, and rejects inflated discounts above 85%.'
        . ($guide !== '' && str_word_count($guide) > 15 ? ' ' . $guide : '');

    $extras = [
        ' Shoppers can filter listings by USD price range, verified customer rating, or highest-value commission tiers, and inspect tracked price history on every individual product page.',
        ' MrHub Compara does not sell or ship products directly; all purchases, shipping calculations, and buyer protection stay on DHgate. Confirm regional sizing, plug standards, and final cart totals on DHgate before checkout.',
        ' Listings that become unavailable during the latest full feed refresh are preserved with out-of-stock status rather than deleted.',
    ];
    foreach ($extras as $extra) {
        if (count(preg_split('/\s+/', trim($passage)) ?: []) >= 134) {
            break;
        }
        $passage .= $extra;
    }

    $words = preg_split('/\s+/', trim($passage)) ?: [];
    if (count($words) > 167) {
        $passage = implode(' ', array_slice($words, 0, 165));
        $lastDot = strrpos($passage, '.');
        if ($lastDot !== false && $lastDot > 400) {
            $passage = substr($passage, 0, $lastDot + 1);
        }
    }
    return trim($passage);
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
        ['q' => 'Is the price on MrHub Compara the final price?', 'a' => 'Prices are checked against partner feeds from DHgate and our partner feeds, but they can change on the partner store. Always confirm the final price before checkout.'],
        ['q' => 'Does MrHub Compara sell the products?', 'a' => 'No. We curate and compare deals and redirect you to the partner store, where the purchase is completed.'],
    ];
}
