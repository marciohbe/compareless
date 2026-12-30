<?php
/**
 * MrHub Compara — includes/db.php
 * Data-access layer with explicit lean column projection and CatalogCache.
 * Requires config/config.php.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/cache.php';
require_once __DIR__ . '/tracking_protection.php';
require_once __DIR__ . '/catalog_navigation.php';
require_once __DIR__ . '/search_engine.php';

/**
 * Lean column list for product cards, carousels, search results, and ItemList JSON-LD.
 * Avoids pulling large TEXT `description` and unused `seo_*` columns on listings.
 */
const PRODUCT_CARD_COLUMNS = 'p.id, p.category_id, p.partner_id, p.slug, p.title, p.clean_title, p.h1, p.original_price_usd, p.discount_pct, p.priority_weight, p.rating, p.sales, p.image_url, p.specs, p.status, p.active';

function getCategoryBySlug(PDO $pdo, string $slug): ?array
{
    foreach (getCategories($pdo) as $cat) {
        if (($cat['slug'] ?? '') === $slug) {
            return $cat;
        }
    }
    return null;
}

function getCategories(PDO $pdo): array
{
    return CatalogCache::instance()->remember('taxonomy', 'categories_v1', CACHE_TTL_TAXONOMY, static function () use ($pdo): array {
        return $pdo->query("SELECT id, name, slug, description_seo, guide_text, keywords_api, sort_order, active FROM categories WHERE active = 1 ORDER BY sort_order ASC, name ASC")->fetchAll(PDO::FETCH_ASSOC);
    }, 3600);
}

/**
 * Read or refresh cached catalog totals (total active + per-category counts)
 * so 1M+ row COUNT(*) / GROUP BY scans don't block homepage requests.
 */
function getCachedCatalogStats(PDO $pdo, bool $forceRefresh = false): array
{
    $cacheFile = __DIR__ . '/../logs/catalog_stats_cache.json';

    if (!$forceRefresh && is_readable($cacheFile)) {
        $raw = @file_get_contents($cacheFile);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (is_array($data) && isset($data['total'], $data['categories'], $data['price_stats'], $data['ts'])) {
            return $data;
        }
    }

    require_once __DIR__ . '/affiliate_links.php';
    return refreshVerifiedCatalogStatsCache($pdo, dirname(__DIR__));
}

/** Per-category USD price stats (min, avg, max, count) from stats cache. */
function getCategoryPriceStats(PDO $pdo): array
{
    $stats = getCachedCatalogStats($pdo);
    return is_array($stats['price_stats'] ?? null) ? $stats['price_stats'] : [];
}

/** Product count per category (active verified products only). */
function getCategoryCounts(PDO $pdo): array
{
    $stats = getCachedCatalogStats($pdo);
    $out = [];
    foreach ($stats['categories'] as $cid => $cnt) {
        $out[(int) $cid] = (int) $cnt;
    }
    return $out;
}

/** Fast lookup maps for attaching category & partner metadata without forcing MySQL JOIN filesorts. */
function enrichProductRows(PDO $pdo, array $rows): array
{
    if ($rows === []) {
        return [];
    }
    static $catMap = null;
    static $ptMap = null;
    if ($catMap === null) {
        $catMap = [];
        foreach (getCategories($pdo) as $c) {
            $catMap[(int) $c['id']] = $c;
        }
    }
    if ($ptMap === null) {
        $ptMap = [];
        foreach (getPartners($pdo) as $pt) {
            $ptMap[(int) $pt['id']] = $pt;
        }
    }

    foreach ($rows as &$r) {
        $cid = (int) ($r['category_id'] ?? 0);
        $pid = (int) ($r['partner_id'] ?? 0);
        $r['category_name'] = $catMap[$cid]['name'] ?? ($r['category_name'] ?? 'Deals');
        $r['category_slug'] = $r['category_slug'] ?? ($catMap[$cid]['slug'] ?? 'electronics');
        $r['partner_name'] = $ptMap[$pid]['name'] ?? ($r['partner_name'] ?? 'DHgate');
        $r['partner_slug'] = $r['partner_slug'] ?? ($ptMap[$pid]['slug'] ?? 'dhgate');
    }
    unset($r);
    return $rows;
}

function getPartnerBySlug(PDO $pdo, string $slug): ?array
{
    foreach (getPartners($pdo) as $pt) {
        if (($pt['slug'] ?? '') === $slug) {
            return $pt;
        }
    }
    return null;
}

function getPartners(PDO $pdo): array
{
    return CatalogCache::instance()->remember('taxonomy', 'partners_v1', CACHE_TTL_TAXONOMY, static function () use ($pdo): array {
        return $pdo->query("SELECT id, awin_advertiser_id, name, slug, locale, commission_note, active FROM partners WHERE active = 1 ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
    }, 3600);
}

/**
 * Fetch product detail row with verified affiliate link (cached only when verified!).
 * Unverified products are never cached as public product entries.
 */
function getProductBySlug(PDO $pdo, string $slug): ?array
{
    $cache = CatalogCache::instance();
    $cacheKey = $cache->buildKey('product', ['slug' => $slug]);
    $cached = $cache->getMeta($cacheKey, false);
    if ($cached['hit'] && is_array($cached['value'])) {
        return $cached['value'];
    }

    $st = $pdo->prepare("
        SELECT p.*, c.name AS category_name, c.slug AS category_slug,
               pt.name AS partner_name, pt.slug AS partner_slug,
               pt.commission_note AS partner_commission,
               avp.product_id AS verified_product_id,
               avp.affiliate_link AS verified_affiliate_link,
               avp.affiliate_short_link AS verified_short_link,
               avp.price_usd AS verified_price_usd,
               avp.verified_at AS affiliate_verified_at
        FROM products p
        JOIN categories c ON c.id = p.category_id
        JOIN partners pt ON pt.id = p.partner_id
        LEFT JOIN affiliate_verified_products avp ON avp.product_id = p.id
        WHERE p.slug = ? LIMIT 1
    ");
    $st->execute([$slug]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) {
        return null;
    }
    if (!empty($r['verified_product_id'])) {
        // Preserve official DHgate affiliate link byte-for-byte
        $r['affiliate_link'] = (string) $r['verified_affiliate_link'];
        $r['affiliate_short_link'] = $r['verified_short_link'] ?? null;
        if ((float) ($r['verified_price_usd'] ?? 0) > 0) {
            $r['price_usd'] = $r['verified_price_usd'];
        }
        $cache->set($cacheKey, $r, CACHE_TTL_PRODUCT);
    }
    return $r;
}

function countProducts(PDO $pdo, array $filters = []): int
{
    if ($filters === []) {
        return (int) getCachedCatalogStats($pdo)['total'];
    }
    if (count($filters) === 1 && !empty($filters['category_id'])) {
        $counts = getCategoryCounts($pdo);
        $cid = (int) $filters['category_id'];
        if (isset($counts[$cid])) {
            return (int) $counts[$cid];
        }
    }
    if (count($filters) === 1 && !empty($filters['partner_id'])) {
        $activePartners = getPartners($pdo);
        if (count($activePartners) === 1 && (int) $activePartners[0]['id'] === (int) $filters['partner_id']) {
            return (int) getCachedCatalogStats($pdo)['total'];
        }
    }
    return (int) CatalogCache::instance()->remember('counts', $filters, CACHE_TTL_CATEGORY, static function () use ($pdo, $filters): int {
        [$where, $params] = buildProductWhere($filters);
        $st = $pdo->prepare("SELECT COUNT(*) FROM affiliate_verified_products avp JOIN products p ON p.id = avp.product_id {$where}");
        $st->execute($params);
        return (int) $st->fetchColumn();
    }, 300);
}

function listProducts(PDO $pdo, array $filters = [], int $limit = 24, int $offset = 0, string $order = 'priority'): array
{
    $useCache = $offset <= 240 && empty($filters['search']);
    $producer = static function () use ($pdo, $filters, $limit, $offset, $order): array {
        [$where, $params] = buildProductWhere($filters);
        $orderSql = match ($order) {
            'price-asc'  => 'avp.price_usd ASC, avp.product_id ASC',
            'price-desc' => 'avp.price_usd DESC, avp.product_id DESC',
            'rating'     => 'avp.rating DESC, avp.priority_weight DESC, avp.discount_pct DESC, avp.product_id DESC',
            'sales'      => 'avp.sales DESC, avp.product_id DESC',
            'newest'     => 'avp.verified_at DESC, avp.product_id DESC',
            'discount'   => 'avp.discount_pct DESC, avp.product_id DESC',
            default      => 'avp.priority_weight DESC, avp.discount_pct DESC, avp.product_id DESC',
        };
        $cardCols = PRODUCT_CARD_COLUMNS;
        $sql = "
            SELECT /*+ MAX_EXECUTION_TIME(4000) */ {$cardCols},
                   avp.affiliate_link AS affiliate_link,
                   avp.affiliate_short_link AS affiliate_short_link,
                   avp.price_usd AS price_usd,
                   avp.verified_at AS affiliate_verified_at
            FROM affiliate_verified_products avp
            JOIN products p ON p.id = avp.product_id
            {$where}
            ORDER BY {$orderSql}
            LIMIT :limit OFFSET :offset
        ";
        $st = $pdo->prepare($sql);
        foreach ($params as $k => $v) {
            $st->bindValue($k, $v);
        }
        $st->bindValue(':limit', $limit, PDO::PARAM_INT);
        $st->bindValue(':offset', $offset, PDO::PARAM_INT);
        $st->execute();
        return enrichProductRows($pdo, $st->fetchAll(PDO::FETCH_ASSOC));
    };

    if (!$useCache) {
        return $producer();
    }
    $ns = !empty($filters['category_id']) ? 'cat_' . (int) $filters['category_id'] : 'home';
    $ttl = !empty($filters['category_id']) ? CACHE_TTL_CATEGORY : CACHE_TTL_HOME;
    return CatalogCache::instance()->remember($ns, [
        'f' => $filters, 'l' => $limit, 'o' => $offset, 'ord' => $order,
    ], $ttl, $producer, 300);
}

/**
 * Verified-only hybrid search delegating to CatalogSearchDriver.
 *
 * @return array{total: int, products: array<int, array>}
 */
function searchProductsWithCount(PDO $pdo, array $filters, int $limit = 24, int $offset = 0, string $order = 'rating'): array
{
    $res = getCatalogSearchDriver($pdo)->search($filters, $limit, $offset, $order);
    return ['total' => $res['total'], 'products' => $res['products']];
}

/**
 * Build a safe FULLTEXT BOOLEAN MODE expression (+word1* +word2*) from a user query.
 * Kept for backwards compatibility with existing callers/tests.
 */
function buildFulltextBooleanQuery(string $search): ?string
{
    return MySqlVerifiedSearchDriver::buildBooleanExpression($search);
}

function buildProductWhere(array $f): array
{
    $where = ["p.status = 'active'", "p.active = 1"];
    $params = [];
    if (!empty($f['category_id'])) {
        $where[] = "avp.category_id = :cat";
        $params[':cat'] = (int) $f['category_id'];
    }
    if (!empty($f['category_slug'])) {
        $where[] = "p.category_slug = :catslug";
        $params[':catslug'] = (string) $f['category_slug'];
    }
    if (!empty($f['commission_tier'])) {
        $where[] = "p.commission_tier = :tier";
        $params[':tier'] = strtoupper((string) $f['commission_tier']);
    }
    if (!empty($f['partner_id'])) {
        $where[] = "avp.partner_id = :partner";
        $params[':partner'] = (int) $f['partner_id'];
    }
    if (!empty($f['price_max'])) {
        $where[] = "avp.price_usd <= :pmax";
        $params[':pmax'] = (float) $f['price_max'];
    }
    if (!empty($f['price_min'])) {
        $where[] = "avp.price_usd >= :pmin";
        $params[':pmin'] = (float) $f['price_min'];
    }
    if (!empty($f['rating_min'])) {
        $where[] = "avp.rating >= :rating";
        $params[':rating'] = (float) $f['rating_min'];
    }
    if (!empty($f['search'])) {
        $ftBool = buildFulltextBooleanQuery((string) $f['search']);
        if ($ftBool !== null) {
            $where[] = "MATCH(avp.title) AGAINST(:qft IN BOOLEAN MODE)";
            $params[':qft'] = $ftBool;
        } else {
            $where[] = "avp.title LIKE :q";
            $params[':q'] = '%' . $f['search'] . '%';
        }
    }
    return ['WHERE ' . implode(' AND ', $where), $params];
}

function getPriceHistory(PDO $pdo, int $productId, int $limit = 30): array
{
    return CatalogCache::instance()->remember('history', ['pid' => $productId, 'l' => $limit], CACHE_TTL_PRODUCT, static function () use ($pdo, $productId, $limit): array {
        $st = $pdo->prepare("SELECT price, collected_at FROM (SELECT id, price, collected_at FROM price_history WHERE product_id = ? ORDER BY collected_at DESC, id DESC LIMIT ?) recent ORDER BY collected_at ASC, id ASC");
        $st->bindValue(1, $productId, PDO::PARAM_INT);
        $st->bindValue(2, $limit, PDO::PARAM_INT);
        $st->execute();
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }, 300);
}

function getRelatedProducts(PDO $pdo, int $categoryId, int $ignoreId, int $limit = 4): array
{
    return CatalogCache::instance()->remember('related', ['cid' => $categoryId, 'ign' => $ignoreId, 'l' => $limit], CACHE_TTL_RELATED, static function () use ($pdo, $categoryId, $ignoreId, $limit): array {
        $cardCols = PRODUCT_CARD_COLUMNS;
        $st = $pdo->prepare("
            SELECT /*+ MAX_EXECUTION_TIME(2000) */ {$cardCols},
                   avp.affiliate_link AS affiliate_link,
                   avp.affiliate_short_link AS affiliate_short_link,
                   avp.price_usd AS price_usd,
                   avp.verified_at AS affiliate_verified_at
            FROM affiliate_verified_products avp
            JOIN products p ON p.id = avp.product_id
            WHERE avp.category_id = ? AND p.status = 'active' AND p.active = 1 AND avp.product_id != ?
            ORDER BY avp.priority_weight DESC, avp.discount_pct DESC, avp.product_id DESC
            LIMIT ?
        ");
        $st->bindValue(1, $categoryId, PDO::PARAM_INT);
        $st->bindValue(2, $ignoreId, PDO::PARAM_INT);
        $st->bindValue(3, $limit, PDO::PARAM_INT);
        $st->execute();
        return enrichProductRows($pdo, $st->fetchAll(PDO::FETCH_ASSOC));
    }, 300);
}
