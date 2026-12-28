<?php
/**
 * MrHub Compara — includes/db.php
 * Data-access layer. Requires config/config.php.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/catalog_navigation.php';

function getCategoryBySlug(PDO $pdo, string $slug): ?array
{
    $st = $pdo->prepare("SELECT * FROM categories WHERE slug = ? AND active = 1 LIMIT 1");
    $st->execute([$slug]);
    $r = $st->fetch();
    return $r ?: null;
}

function getCategories(PDO $pdo): array
{
    return $pdo->query("SELECT * FROM categories WHERE active = 1 ORDER BY sort_order ASC, name ASC")->fetchAll();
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
            // Cron refreshes this exact snapshot. Serve stale data during a delayed job
            // rather than starting a million-row scan on every concurrent request.
            return $data;
        }
    }

    // Query verified-only catalog stats directly from affiliate_verified_products (fast!).
    require_once __DIR__ . '/affiliate_links.php';
    return refreshVerifiedCatalogStatsCache($pdo, dirname(__DIR__));
}

/** Per-category USD price stats (min, avg, max, count) from 24h stats cache. */
function getCategoryPriceStats(PDO $pdo): array
{
    $stats = getCachedCatalogStats($pdo);
    return is_array($stats['price_stats'] ?? null) ? $stats['price_stats'] : [];
}

/** Product count per category (active products only). */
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
        $r['partner_slug'] = $ptMap[$pid]['slug'] ?? ($r['partner_slug'] ?? 'dhgate');
    }
    unset($r);
    return $rows;
}

function getPartnerBySlug(PDO $pdo, string $slug): ?array
{
    $st = $pdo->prepare("SELECT * FROM partners WHERE slug = ? AND active = 1 LIMIT 1");
    $st->execute([$slug]);
    $r = $st->fetch();
    return $r ?: null;
}

function getPartners(PDO $pdo): array
{
    return $pdo->query("SELECT * FROM partners WHERE active = 1 ORDER BY name ASC")->fetchAll();
}

function getProductBySlug(PDO $pdo, string $slug): ?array
{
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
    $r = $st->fetch();
    if (!$r) {
        return null;
    }
    if (!empty($r['verified_product_id'])) {
        $r['affiliate_link'] = (string) $r['verified_affiliate_link'];
        $r['affiliate_short_link'] = $r['verified_short_link'] ?? null;
        if ((float) ($r['verified_price_usd'] ?? 0) > 0) {
            $r['price_usd'] = $r['verified_price_usd'];
        }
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
        // Fast path: when only one active partner exists (DHgate), total equals cached catalog total.
        $activePartners = getPartners($pdo);
        if (count($activePartners) === 1 && (int) $activePartners[0]['id'] === (int) $filters['partner_id']) {
            return (int) getCachedCatalogStats($pdo)['total'];
        }
    }
    [$where, $params] = buildProductWhere($filters);
    $st = $pdo->prepare("SELECT COUNT(*) FROM affiliate_verified_products avp JOIN products p ON p.id = avp.product_id $where");
    $st->execute($params);
    return (int) $st->fetchColumn();
}

function listProducts(PDO $pdo, array $filters = [], int $limit = 24, int $offset = 0, string $order = 'priority'): array
{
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

    $sql = "
        SELECT /*+ MAX_EXECUTION_TIME(4000) */ p.*,
               avp.affiliate_link AS affiliate_link,
               avp.affiliate_short_link AS affiliate_short_link,
               avp.price_usd AS price_usd,
               avp.verified_at AS affiliate_verified_at
        FROM affiliate_verified_products avp
        JOIN products p ON p.id = avp.product_id
        $where
        ORDER BY $orderSql
        LIMIT :limit OFFSET :offset
    ";
    $st = $pdo->prepare($sql);
    foreach ($params as $k => $v) {
        $st->bindValue($k, $v);
    }
    $st->bindValue(':limit', $limit, PDO::PARAM_INT);
    $st->bindValue(':offset', $offset, PDO::PARAM_INT);
    $st->execute();
    return enrichProductRows($pdo, $st->fetchAll());
}

/**
 * Verified-only search: queries affiliate_verified_products joined with products
 * so only products with verified affiliate links can appear in search results.
 *
 * @return array{total: int, products: array<int, array>}
 */
function searchProductsWithCount(PDO $pdo, array $filters, int $limit = 24, int $offset = 0, string $order = 'rating'): array
{
    [$where, $params] = buildProductWhere($filters);
    $orderSql = match ($order) {
        'price-asc'  => 'avp.price_usd ASC, avp.product_id ASC',
        'price-desc' => 'avp.price_usd DESC, avp.product_id DESC',
        'discount'   => 'avp.discount_pct DESC, avp.priority_weight DESC, avp.product_id DESC',
        'newest'     => 'avp.verified_at DESC, avp.product_id DESC',
        'priority'   => 'avp.priority_weight DESC, avp.rating DESC, avp.discount_pct DESC, avp.product_id DESC',
        default      => 'avp.rating DESC, avp.priority_weight DESC, avp.discount_pct DESC, avp.product_id DESC',
    };

    // Bounded candidate scan via FULLTEXT (if search present) or verified table directly
    $st = $pdo->prepare("
        SELECT /*+ MAX_EXECUTION_TIME(4000) */ avp.product_id, avp.rating, avp.priority_weight, avp.discount_pct, avp.price_usd, avp.verified_at
        FROM affiliate_verified_products avp
        STRAIGHT_JOIN products p ON p.id = avp.product_id
        $where
        LIMIT 1000
    ");
    foreach ($params as $k => $v) {
        $st->bindValue($k, $v);
    }
    $st->execute();
    $cands = $st->fetchAll(PDO::FETCH_NUM);
    $total = count($cands);
    if ($total === 0) {
        return ['total' => 0, 'products' => []];
    }

    usort($cands, static function (array $a, array $b) use ($order): int {
        return match ($order) {
            'price-asc'  => ((float) $a[4]) <=> ((float) $b[4]),
            'price-desc' => ((float) $b[4]) <=> ((float) $a[4]),
            'discount'   => ((int) $b[3]) <=> ((int) $a[3]) ?: ((int) $b[2]) <=> ((int) $a[2]),
            'newest'     => strcmp((string) $b[5], (string) $a[5]) ?: ((int) $b[0]) <=> ((int) $a[0]),
            'priority'   => ((int) $b[2]) <=> ((int) $a[2]) ?: ((float) $b[1]) <=> ((float) $a[1]) ?: ((int) $b[3]) <=> ((int) $a[3]),
            default      => ((float) $b[1]) <=> ((float) $a[1]) ?: ((int) $b[2]) <=> ((int) $a[2]) ?: ((int) $b[3]) <=> ((int) $a[3]),
        };
    });

    $slice = array_slice($cands, $offset, $limit);
    if ($slice === []) {
        return ['total' => $total, 'products' => []];
    }
    $ids = array_map(static fn(array $r): int => (int) $r[0], $slice);
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $stRows = $pdo->prepare("
        SELECT p.*,
               avp.affiliate_link AS affiliate_link,
               avp.affiliate_short_link AS affiliate_short_link,
               avp.price_usd AS price_usd,
               avp.verified_at AS affiliate_verified_at
        FROM affiliate_verified_products avp
        JOIN products p ON p.id = avp.product_id
        WHERE avp.product_id IN ({$ph})
    ");
    $stRows->execute($ids);
    $byId = [];
    foreach ($stRows->fetchAll() as $r) {
        $byId[(int) $r['id']] = $r;
    }
    $ordered = [];
    foreach ($ids as $id) {
        if (isset($byId[$id])) {
            $ordered[] = $byId[$id];
        }
    }
    return ['total' => $total, 'products' => enrichProductRows($pdo, $ordered)];
}

/**
 * Build a safe FULLTEXT BOOLEAN MODE expression (+word1* +word2*) from a user query.
 * Returns null when no token has >= 3 characters (InnoDB ft_min_word_len = 3).
 */
function buildFulltextBooleanQuery(string $search): ?string
{
    $clean = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $search) ?? '';
    $tokens = array_values(array_filter(
        preg_split('/\s+/', trim($clean)) ?: [],
        static fn(string $t): bool => mb_strlen($t, 'UTF-8') >= 3
    ));
    if ($tokens === []) {
        return null;
    }
    $parts = [];
    foreach (array_slice($tokens, 0, 8) as $t) {
        $parts[] = '+' . $t . '*';
    }
    return implode(' ', $parts);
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
    $st = $pdo->prepare("SELECT price, collected_at FROM (SELECT id, price, collected_at FROM price_history WHERE product_id = ? ORDER BY collected_at DESC, id DESC LIMIT ?) recent ORDER BY collected_at ASC, id ASC");
    $st->bindValue(1, $productId, PDO::PARAM_INT);
    $st->bindValue(2, $limit, PDO::PARAM_INT);
    $st->execute();
    return $st->fetchAll();
}

function getRelatedProducts(PDO $pdo, int $categoryId, int $ignoreId, int $limit = 4): array
{
    $st = $pdo->prepare("
        SELECT /*+ MAX_EXECUTION_TIME(2000) */ p.*,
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
    return enrichProductRows($pdo, $st->fetchAll());
}
