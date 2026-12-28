<?php
/**
 * MrHub Compara — includes/helpers.php
 * Pure helpers: slug, USD price, blacklist, sanitisation.
 * No database dependency.
 */
declare(strict_types=1);

// Words that reject a product — counterfeit / replica / fake goods.
// DHgate is a marketplace; this filter protects the portal's trust.
const BLACKLIST_WORDS = [
    'replica', 'fake', 'counterfeit', 'knockoff', 'knock-off',
    '1:1 copy', 'aaa quality', 'super clone', 'mirror quality',
    'replica watch', 'fake brand', 'copy brand',
    'gucci replica', 'louis vuitton replica', 'rolex replica',
    'nike replica', 'adidas replica',
];

// Spam / filler phrases stripped from titles and slugs.
const SPAM_WORDS = [
    'free shipping', 'fast shipping', 'ready stock', 'in stock',
    'hot sale', 'hot selling', 'best seller', 'best selling',
    'new arrival', 'newest', 'original', '100% original',
    'wholesale', 'retail', 'promotion', 'cheap', 'lowest price',
    'top quality', 'high quality', 'buy now', 'limited time',
    '2024', '2025', '2026',
];

function removeAccents(string $s): string
{
    static $map = [
        'À'=>'A','Á'=>'A','Â'=>'A','Ã'=>'A','Ä'=>'A','Å'=>'A','Æ'=>'AE','Ç'=>'C',
        'È'=>'E','É'=>'E','Ê'=>'E','Ë'=>'E','Ì'=>'I','Í'=>'I','Î'=>'I','Ï'=>'I',
        'Ð'=>'D','Ñ'=>'N','Ò'=>'O','Ó'=>'O','Ô'=>'O','Õ'=>'O','Ö'=>'O','Ø'=>'O',
        'Ù'=>'U','Ú'=>'U','Û'=>'U','Ü'=>'U','Ý'=>'Y','Þ'=>'TH','ß'=>'ss',
        'à'=>'a','á'=>'a','â'=>'a','ã'=>'a','ä'=>'a','å'=>'a','æ'=>'ae','ç'=>'c',
        'è'=>'e','é'=>'e','ê'=>'e','ë'=>'e','ì'=>'i','í'=>'i','î'=>'i','ï'=>'i',
        'ð'=>'d','ñ'=>'n','ò'=>'o','ó'=>'o','ô'=>'o','õ'=>'o','ö'=>'o','ø'=>'o',
        'ù'=>'u','ú'=>'u','û'=>'u','ü'=>'u','ý'=>'y','þ'=>'th','ÿ'=>'y',
        'Œ'=>'OE','œ'=>'oe','Š'=>'S','š'=>'s','Ž'=>'Z','ž'=>'z','Ÿ'=>'Y',
    ];
    $s = strtr($s, $map);
    $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
    if ($t !== false) {
        // Strip transliteration artifact quotes/tildes before slugifying
        $t = str_replace(["'", '`', '^', '~', '"'], '', $t);
        return $t;
    }
    return $s;
}

/**
 * Clean slug, short (max 65), ASCII only.
 */
function slugify(string $title, int $max = 65): string
{
    $s = html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $s = mb_strtolower($s, 'UTF-8');
    foreach (SPAM_WORDS as $spam) {
        $s = str_replace($spam, ' ', $s);
    }
    $s = removeAccents($s);
    $s = preg_replace('/[^a-z0-9]+/', '-', $s) ?? '';
    $s = trim($s, '-');
    $s = preg_replace('/-+/', '-', $s) ?? '';
    if (mb_strlen($s) > $max) {
        $s = mb_substr($s, 0, $max);
        $s = rtrim($s, '-');
        $pos = mb_strrpos($s, '-');
        if ($pos !== false && $pos > $max - 15) {
            $s = mb_substr($s, 0, $pos);
        }
    }
    return $s !== '' ? $s : 'deal';
}

function slugUnique(PDO $pdo, string $base, string $table = 'products', ?int $ignoreId = null): string
{
    $slug = $base;
    $i = 2;
    while (true) {
        $sql = "SELECT id FROM {$table} WHERE slug = ?";
        $params = [$slug];
        if ($ignoreId) {
            $sql .= " AND id != ?";
            $params[] = $ignoreId;
        }
        $st = $pdo->prepare($sql);
        $st->execute($params);
        if (!$st->fetch()) {
            return $slug;
        }
        $suffix = '-' . $i++;
        $slug = mb_substr($base, 0, MAX_SLUG_LENGTH - mb_strlen($suffix)) . $suffix;
    }
}

/** Blacklist check on a title. True = discard. */
function isBlacklisted(string $title): bool
{
    $t = ' ' . mb_strtolower(removeAccents($title), 'UTF-8') . ' ';
    foreach (BLACKLIST_WORDS as $w) {
        if (str_contains($t, ' ' . mb_strtolower($w, 'UTF-8') . ' ')
            || str_contains($t, mb_strtolower($w, 'UTF-8'))) {
            return true;
        }
    }
    return false;
}

/** Clean a raw feed title: decode entities, trim, strip spam phrases, cap length. */
function cleanTitle(string $title, int $max = 255): string
{
    $s = html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $s = trim(preg_replace('/\s+/', ' ', $s) ?? '');
    foreach (SPAM_WORDS as $spam) {
        $s = preg_replace('/\b' . preg_quote($spam, '/') . '\b/i', ' ', $s) ?? $s;
    }
    $s = trim(preg_replace('/\s+/', ' ', $s) ?? '');
    return mb_substr($s, 0, $max);
}

/** Format a USD price, e.g. $29.99 */
function formatPriceUSD(float $v): string
{
    return '$' . number_format($v, 2, '.', ',');
}

/** Discount %, or null when there is no real discount. */
function calculateDiscount(?float $current, ?float $original): ?int
{
    if (!$original || !$current || $original <= $current) {
        return null;
    }
    return (int) round((1 - $current / $original) * 100);
}

function esc(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Build a deterministic, unique SEO slug from product title + unique ID:
 * e.g. "portable-game-console-1573031446314459151".
 * Handles accents, special characters, and guarantees uniqueness without
 * needing per-row DB collision checks during batch imports.
 */
function buildProductSlug(string $title, string $productId, int $maxLength = 150): string
{
    $cleanId = preg_replace('/[^a-z0-9]+/i', '', strtolower(trim($productId))) ?? '';
    $suffix = $cleanId !== '' ? '-' . $cleanId : '';
    $baseMax = max(16, $maxLength - strlen($suffix));
    $base = slugify($title, $baseMax);
    $slug = $base . $suffix;
    return strlen($slug) <= $maxLength ? $slug : substr($slug, 0, $maxLength);
}

/**
 * Validate and normalize an image URL.
 * Upgrades DHgate/dhresource HTTP URLs to HTTPS to prevent mixed content.
 */
function validateImageUrl(string $url): ?string
{
    $url = trim($url);
    if ($url === '') {
        return null;
    }
    if (str_starts_with($url, '//')) {
        $url = 'https:' . $url;
    }
    if (preg_match('#^http://([a-z0-9.-]*\.(?:dhresource|dhgate)\.com)(/.*)$#i', $url, $m)) {
        $url = 'https://' . strtolower($m[1]) . $m[2];
    }
    if (filter_var($url, FILTER_VALIDATE_URL) === false) {
        return null;
    }
    $parts = parse_url($url);
    if (!is_array($parts)) {
        return null;
    }
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    if (!in_array($scheme, ['http', 'https'], true) || empty($parts['host'])) {
        return null;
    }
    return mb_substr($url, 0, 500);
}

/**
 * Map a feed row to one of our 8 local categories.
 * Checks google_product_category first, then product_type, then title.
 * Returns a category slug, defaulting to 'electronics'.
 */
function mapFeedCategory(string $googleCategory, string $productType, string $title): string
{
    $hay = ' ' . mb_strtolower($googleCategory . ' ' . $productType . ' ' . $title, 'UTF-8') . ' ';

    // Order matters: specific categories first (computers before
    // electronics, bags before fashion, toys before electronics for drones).
    $rules = [
        'computers-networking' => ['laptop', 'computer', 'keyboard', 'mouse', 'monitor', 'router', 'networking', 'ssd', 'hard drive', 'motherboard', 'printer', 'webcam', 'graphics card'],
        'bags-jewelry'         => ['handbag', 'backpack', 'jewelry', 'jewellery', 'necklace', 'earring', 'bracelet', 'purse', 'tote', 'clutch', 'wallet'],
        'toys-hobbies'         => ['toy', 'toys', 'puzzle', 'doll', 'lego', 'building blocks', 'board game', 'collectible', 'model kit', 'hobby'],
        'beauty-health'        => ['beauty', 'skincare', 'makeup', 'cosmetic', 'perfume', 'fragrance', 'shampoo', 'supplement', 'vitamin', 'serum', 'cream'],
        'automotive'           => ['automotive', 'motorcycle', 'dash cam', 'car accessory', 'car charger', 'seat cover', 'car mat', 'tyre', 'tire'],
        'home-living'          => ['furniture', 'lamp', 'lighting', 'kitchen', 'bedding', 'curtain', 'decor', 'garden', 'storage', 'sofa', 'pillow', 'blanket'],
        'fashion-apparel'      => ['dress', 'shirt', 't-shirt', 'jacket', 'coat', 'pants', 'jeans', 'skirt', 'shoes', 'sneaker', 'clothing', 'apparel', 'fashion', 'hoodie', 'sweater', 'blouse', 'outfit'],
        'electronics'          => ['phone', 'smartphone', 'tablet', 'earbuds', 'earphone', 'headphone', 'speaker', 'camera', 'smartwatch', 'watch', 'tv', 'television', 'drone', 'gadget', 'electronics', 'audio', 'charger', 'cable', 'power bank'],
    ];

    foreach ($rules as $slug => $keywords) {
        foreach ($keywords as $kw) {
            if (str_contains($hay, $kw)) {
                return $slug;
            }
        }
    }
    return 'electronics';
}
