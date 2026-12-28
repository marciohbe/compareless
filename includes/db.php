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

    // Query per category using the covering index idx_products_category_active_price
    // (category_id, active, price_usd) so 1.67M+ rows never hit MySQL's query timeout.
    $cats = [];
    $priceStats = [];
    $total = 0;
    $stAll = $pdo->prepare("SELECT COUNT(*) FROM products WHERE category_id = ? AND active = 1 AND status = 'active'");
    $stRange = $pdo->prepare("
        SELECT COUNT(*) AS n, MIN(price_usd) AS min_p, ROUND(AVG(price_usd), 2) AS avg_p, MAX(price_usd) AS max_p
        FROM products
        WHERE category_id = ? AND active = 1 AND status = 'active' AND price_usd >= 0.50 AND price_usd <= 10000
    ");
    foreach (getCategories($pdo) as $catRow) {
        $cid = (int) $catRow['id'];
        $stAll->execute([$cid]);
        $cnt = (int) $stAll->fetchColumn();
        $stRange->execute([$cid]);
        $r = $stRange->fetch() ?: [];
        $cats[$cid] = $cnt;
        $priceStats[$cid] = [
            'count' => $cnt,
            'min'   => round((float) ($r['min_p'] ?? 0), 2),
            'avg'   => round((float) ($r['avg_p'] ?? 0), 2),
            'max'   => round((float) ($r['max_p'] ?? 0), 2),
        ];
        $total += $cnt;
    }

    $stats = [
        'total'       => $total,
        'categories'  => $cats,
        'price_stats' => $priceStats,
        'ts'          => time(),
    ];

    $dir = dirname($cacheFile);
    if (is_dir($dir) && is_writable($dir)) {
        $tmp = tempnam($dir, 'catalog-stats-');
        if ($tmp !== false && file_put_contents($tmp, json_encode($stats), LOCK_EX) !== false) { rename($tmp, $cacheFile); }
    }

    return $stats;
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
               pt.commission_note AS partner_commission
        FROM products p
        JOIN categories c ON c.id = p.category_id
        JOIN partners pt ON pt.id = p.partner_id
        WHERE p.slug = ? LIMIT 1
    ");
    $st->execute([$slug]);
    $r = $st->fetch();
    return $r ?: null;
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
    if (!empty($filters['search'])) {
        // Bound candidate count on broad FULLTEXT terms (e.g. "watch") to prevent >10s scans.
        $st = $pdo->prepare("SELECT COUNT(*) FROM (SELECT p.id FROM products p $where LIMIT 1000) capped");
        $st->execute($params);
        return (int) $st->fetchColumn();
    }
    $st = $pdo->prepare("SELECT COUNT(*) FROM products p $where");
    $st->execute($params);
    return (int) $st->fetchColumn();
}

function listProducts(PDO $pdo, array $filters = [], int $limit = 24, int $offset = 0, string $order = 'priority'): array
{
    [$where, $params] = buildProductWhere($filters);
    $orderSql = match ($order) {
        'price-asc'  => 'p.price_usd ASC, p.id ASC',
        'price-desc' => 'p.price_usd DESC, p.id DESC',
        'rating'     => 'p.rating DESC, p.priority_weight DESC, p.discount_pct DESC, p.id DESC',
        'sales'      => 'p.sales DESC, p.id DESC',
        'newest'     => 'p.id DESC',
        'discount'   => 'p.discount_pct DESC, p.id DESC',
        default      => 'p.priority_weight DESC, p.discount_pct DESC, p.id DESC',
    };

    // Fast path 1: global price-asc / price-desc without category_id or search.
    // Merges top N rows per category via idx_products_category_active_price (avoids
    // 1.67M-row filesort timeout: 15,000ms+ -> ~190-340ms with zero DDL).
    $onlyGlobalPrice = in_array($order, ['price-asc', 'price-desc'], true)
        && empty($filters['category_id'])
        && empty($filters['search'])
        && empty($filters['partner_id'])
        && empty($filters['rating_min'])
        && empty($filters['price_min'])
        && empty($filters['price_max'])
        && ($offset + $limit) <= 480;
    if ($onlyGlobalPrice) {
        $dir = $order === 'price-asc' ? 'ASC' : 'DESC';
        $take = $offset + $limit;
        $minCond = $order === 'price-asc' ? ' AND p.price_usd >= 0.50' : '';
        $parts = [];
        foreach (getCategories($pdo) as $catRow) {
            $cid = (int) $catRow['id'];
            $parts[] = "(SELECT p.id, p.price_usd FROM products p USE INDEX (idx_products_category_active_price) WHERE p.category_id = {$cid} AND p.active = 1 AND p.status = 'active'{$minCond} ORDER BY p.price_usd {$dir} LIMIT {$take})";
        }
        if ($parts !== []) {
            $sqlIds = "SELECT /*+ MAX_EXECUTION_TIME(4000) */ u.id FROM (" . implode(' UNION ALL ', $parts) . ") u ORDER BY u.price_usd {$dir} LIMIT :limit OFFSET :offset";
            $stIds = $pdo->prepare($sqlIds);
            $stIds->bindValue(':limit', $limit, PDO::PARAM_INT);
            $stIds->bindValue(':offset', $offset, PDO::PARAM_INT);
            $stIds->execute();
            $ids = $stIds->fetchAll(PDO::FETCH_COLUMN);
            if ($ids === []) {
                return [];
            }
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $stRows = $pdo->prepare("SELECT p.* FROM products p WHERE p.id IN ({$ph})");
            $stRows->execute(array_map('intval', $ids));
            $byId = [];
            foreach ($stRows->fetchAll() as $r) {
                $byId[(int) $r['id']] = $r;
            }
            $ordered = [];
            foreach ($ids as $id) {
                if (isset($byId[(int) $id])) {
                    $ordered[] = $byId[(int) $id];
                }
            }
            return enrichProductRows($pdo, $ordered);
        }
    }

    // Fast path 2: category priority sort using covering index (57.8ms -> 0.4ms on Electronics).
    if ($order === 'priority' && !empty($filters['category_id']) && empty($filters['search']) && empty($filters['rating_min']) && empty($filters['price_min']) && empty($filters['price_max']) && empty($filters['partner_id'])) {
        $sql = "
            SELECT /*+ MAX_EXECUTION_TIME(4000) */ p.*
            FROM products p USE INDEX (idx_products_cat_status_priority)
            $where
            ORDER BY p.priority_weight DESC, p.discount_pct DESC, p.id DESC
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

    if (!empty($filters['search'])) {
        // Fetch a bounded candidate pool from FULLTEXT index first so sorting never
        // triggers a massive filesort across 100k+ matching rows on broad queries.
        $candidateLimit = max(500, $offset + $limit);
        $sql = "
            SELECT /*+ MAX_EXECUTION_TIME(4000) */ p.*
            FROM (
                SELECT p.* FROM products p $where LIMIT :cand_limit
            ) p
            ORDER BY $orderSql
            LIMIT :limit OFFSET :offset
        ";
        $st = $pdo->prepare($sql);
        foreach ($params as $k => $v) {
            $st->bindValue($k, $v);
        }
        $st->bindValue(':cand_limit', min(2000, $candidateLimit), PDO::PARAM_INT);
        $st->bindValue(':limit', $limit, PDO::PARAM_INT);
        $st->bindValue(':offset', $offset, PDO::PARAM_INT);
        $st->execute();
        return enrichProductRows($pdo, $st->fetchAll());
    }
    $sql = "
        SELECT /*+ MAX_EXECUTION_TIME(4000) */ p.*
        FROM products p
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
 * Single-pass FULLTEXT search: fetches up to 1,000 matching lightweight rows
 * ONCE (instead of separate COUNT(*) + listProducts queries), sorts in PHP,
 * and hydrates only the requested page via PRIMARY KEY lookup.
 *
 * @return array{total: int, products: array<int, array>}
 */
function searchProductsWithCount(PDO $pdo, array $filters, int $limit = 24, int $offset = 0, string $order = 'rating'): array
{
    [$where, $params] = buildProductWhere($filters);
    $sql = "
        SELECT /*+ MAX_EXECUTION_TIME(4000) */ p.id, p.rating, p.priority_weight, p.discount_pct, p.price_usd
        FROM products p
        $where
        LIMIT 1000
    ";
    $st = $pdo->prepare($sql);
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
            'newest'     => ((int) $b[0]) <=> ((int) $a[0]),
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
    $stRows = $pdo->prepare("SELECT p.* FROM products p WHERE p.id IN ({$ph})");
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
        $where[] = "p.category_id = :cat";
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
        $where[] = "p.partner_id = :partner";
        $params[':partner'] = (int) $f['partner_id'];
    }
    if (!empty($f['price_max'])) {
        $where[] = "p.price_usd <= :pmax";
        $params[':pmax'] = (float) $f['price_max'];
    }
    if (!empty($f['price_min'])) {
        $where[] = "p.price_usd >= :pmin";
        $params[':pmin'] = (float) $f['price_min'];
    }
    if (!empty($f['rating_min'])) {
        $where[] = "p.rating >= :rating";
        $params[':rating'] = (float) $f['rating_min'];
    }
    if (!empty($f['search'])) {
        $ftBool = buildFulltextBooleanQuery((string) $f['search']);
        if ($ftBool !== null) {
            // Pure FULLTEXT index scan (~15-30ms on 1.17M rows vs 26s for OR LIKE '%...%')
            $where[] = "MATCH(p.title) AGAINST(:qft IN BOOLEAN MODE)";
            $params[':qft'] = $ftBool;
        } else {
            $where[] = "p.title LIKE :q";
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
        SELECT /*+ MAX_EXECUTION_TIME(2000) */ p.*
        FROM products p USE INDEX (idx_products_cat_status_priority)
        WHERE p.category_id = ? AND p.status = 'active' AND p.active = 1 AND p.id != ?
        ORDER BY p.priority_weight DESC, p.discount_pct DESC, p.id DESC
        LIMIT ?
    ");
    $st->bindValue(1, $categoryId, PDO::PARAM_INT);
    $st->bindValue(2, $ignoreId, PDO::PARAM_INT);
    $st->bindValue(3, $limit, PDO::PARAM_INT);
    $st->execute();
    return enrichProductRows($pdo, $st->fetchAll());
}
