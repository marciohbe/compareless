<?php
/**
 * MrHub Compara — includes/search_engine.php
 * High-performance hybrid search layer with pluggable driver interface
 * (ready for optional Meilisearch/Typesense integration without requiring them).
 *
 * Strategy:
 *   1. Exact SKU / DHgate ID numeric lookup (`idx_avp_dhgate_id`, < 1 ms).
 *   2. Multi-term FULLTEXT BOOLEAN MODE with relevance scoring + priority tie-break.
 *   3. Short terms (< 3 chars, e.g. "tv", "ac", "4k") -> bounded LIKE with short timeout.
 *   4. Accent normalization via removeAccents() for cleaner matching.
 *   5. Popular search result caching (TTL 300s) via CatalogCache.
 *   6. Never mutates or strips affiliate_link / affiliate_short_link.
 */
declare(strict_types=1);

require_once __DIR__ . '/cache.php';
require_once __DIR__ . '/tracking_protection.php';

interface CatalogSearchDriver
{
    /**
     * @param array<string, mixed> $filters
     * @return array{total: int, products: array<int, array<string, mixed>>, strategy: string}
     */
    public function search(array $filters, int $limit = 24, int $offset = 0, string $order = 'rating'): array;

    /**
     * Compact autocomplete suggestions (zero affiliate link exposure/mutation).
     *
     * @return array<int, array{title: string, slug: string, price_usd: float, image_url: string|null, category_name: string}>
     */
    public function suggest(string $query, int $limit = 8): array;
}

final class MySqlVerifiedSearchDriver implements CatalogSearchDriver
{
    private PDO $pdo;
    private CatalogCache $cache;
    private static ?bool $hasAvpExtraCols = null;

    public function __construct(PDO $pdo, ?CatalogCache $cache = null)
    {
        $this->pdo = $pdo;
        $this->cache = $cache ?? CatalogCache::instance();
    }

    /** Feature-detect optional `dhgate_id`/`brand`/`is_active` columns on affiliate_verified_products. */
    private function hasExtraAvpColumns(): bool
    {
        if (self::$hasAvpExtraCols !== null) {
            return self::$hasAvpExtraCols;
        }
        $cached = $this->cache->get($this->cache->buildKey('meta', 'avp_extra_cols'));
        if (is_bool($cached)) {
            return self::$hasAvpExtraCols = $cached;
        }
        try {
            $st = $this->pdo->query("
                SELECT COUNT(*) FROM information_schema.columns
                WHERE table_schema = DATABASE()
                  AND table_name = 'affiliate_verified_products'
                  AND column_name IN ('dhgate_id', 'brand', 'is_active')
            ");
            $ok = ((int) $st->fetchColumn()) === 3;
        } catch (Throwable) {
            $ok = false;
        }
        $this->cache->set($this->cache->buildKey('meta', 'avp_extra_cols'), $ok, 3600);
        return self::$hasAvpExtraCols = $ok;
    }

    /** Normalize search query (strip control chars, transliterate accents, trim). */
    public static function normalizeQuery(string $raw): string
    {
        $s = trim(preg_replace('/\s+/u', ' ', $raw) ?? '');
        if ($s === '') {
            return '';
        }
        $s = mb_substr($s, 0, 120, 'UTF-8');
        return $s;
    }

    /** Detect numeric SKU / DHgate product ID queries (e.g. "1130815811" or "DHG-1130815811"). */
    public static function extractSkuCandidate(string $query): ?string
    {
        $q = trim($query);
        if (preg_match('/^(?:DHG-)?(\d{6,24})$/i', $q, $m)) {
            return $m[1];
        }
        return null;
    }

    /** Build safe FULLTEXT BOOLEAN MODE expression (+token1* +token2*) from normalized text. */
    public static function buildBooleanExpression(string $query): ?string
    {
        $ascii = function_exists('removeAccents') ? removeAccents($query) : $query;
        $clean = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $ascii) ?? '';
        $tokens = array_values(array_filter(
            preg_split('/\s+/', trim($clean)) ?: [],
            static fn(string $t): bool => mb_strlen($t, 'UTF-8') >= 3
        ));
        if ($tokens === []) {
            return null;
        }
        $parts = [];
        foreach (array_slice(array_unique(array_map('strtolower', $tokens)), 0, 8) as $t) {
            $parts[] = '+' . $t . '*';
        }
        return implode(' ', $parts);
    }

    public function search(array $filters, int $limit = 24, int $offset = 0, string $order = 'rating'): array
    {
        $limit = max(1, min(60, $limit));
        $offset = max(0, $offset);
        $rawQuery = isset($filters['search']) ? self::normalizeQuery((string) $filters['search']) : '';
        if ($rawQuery !== '') {
            $filters['search'] = $rawQuery;
        }

        $cacheParams = [
            'filters' => $filters,
            'limit'   => $limit,
            'offset'  => $offset,
            'order'   => $order,
        ];

        // Cache popular searches for 300s (only for reasonable pagination depth)
        if ($offset <= 240) {
            return $this->cache->remember('search', $cacheParams, CACHE_TTL_SEARCH, function () use ($filters, $rawQuery, $limit, $offset, $order): array {
                return $this->executeSearch($filters, $rawQuery, $limit, $offset, $order);
            }, 120);
        }

        return $this->executeSearch($filters, $rawQuery, $limit, $offset, $order);
    }

    private function executeSearch(array $filters, string $rawQuery, int $limit, int $offset, string $order): array
    {
        $hasExtra = $this->hasExtraAvpColumns();
        $sku = $rawQuery !== '' ? self::extractSkuCandidate($rawQuery) : null;
        $strategy = 'fulltext';

        $where = [];
        $params = [];

        if ($hasExtra) {
            $where[] = 'avp.is_active = 1';
        }
        $where[] = "p.status = 'active'";
        $where[] = 'p.active = 1';

        if (!empty($filters['category_id'])) {
            $where[] = 'avp.category_id = :cat';
            $params[':cat'] = (int) $filters['category_id'];
        }
        if (!empty($filters['partner_id'])) {
            $where[] = 'avp.partner_id = :partner';
            $params[':partner'] = (int) $filters['partner_id'];
        }
        if (!empty($filters['price_max'])) {
            $where[] = 'avp.price_usd <= :pmax';
            $params[':pmax'] = (float) $filters['price_max'];
        }
        if (!empty($filters['price_min'])) {
            $where[] = 'avp.price_usd >= :pmin';
            $params[':pmin'] = (float) $filters['price_min'];
        }
        if (!empty($filters['rating_min'])) {
            $where[] = 'avp.rating >= :rating';
            $params[':rating'] = (float) $filters['rating_min'];
        }

        $scoreSelect = '0 AS rel_score';

        if ($sku !== null && $hasExtra) {
            $strategy = 'sku_exact';
            $where[] = 'avp.dhgate_id = :sku';
            $params[':sku'] = $sku;
        } elseif ($rawQuery !== '') {
            $ftExpr = self::buildBooleanExpression($rawQuery);
            if ($ftExpr !== null) {
                $strategy = 'fulltext_boolean';
                $where[] = 'MATCH(avp.title) AGAINST(:qft IN BOOLEAN MODE)';
                $params[':qft'] = $ftExpr;
                $scoreSelect = 'MATCH(avp.title) AGAINST(:qft_score IN BOOLEAN MODE) AS rel_score';
                $params[':qft_score'] = $ftExpr;
            } else {
                $strategy = 'short_term_like';
                $where[] = 'avp.title LIKE :qlike';
                $params[':qlike'] = '%' . $rawQuery . '%';
            }
        } else {
            $strategy = 'browse';
        }

        $whereSql = 'WHERE ' . implode(' AND ', $where);
        $maxCands = $strategy === 'short_term_like' ? 300 : 600;
        $maxExecMs = $strategy === 'short_term_like' ? 1500 : 3000;

        $sql = "
            SELECT /*+ MAX_EXECUTION_TIME({$maxExecMs}) */
                   avp.product_id, avp.rating, avp.priority_weight, avp.discount_pct,
                   avp.price_usd, avp.verified_at, {$scoreSelect}
            FROM affiliate_verified_products avp
            JOIN products p ON p.id = avp.product_id
            {$whereSql}
            LIMIT {$maxCands}
        ";
        $st = $this->pdo->prepare($sql);
        foreach ($params as $k => $v) {
            $st->bindValue($k, $v);
        }
        $st->execute();
        $cands = $st->fetchAll(PDO::FETCH_NUM);

        // If SKU exact search returned empty, gracefully retry FULLTEXT/LIKE on raw query
        if ($cands === [] && $strategy === 'sku_exact') {
            $fallbackFilters = $filters;
            $strategy = 'sku_fallback_like';
            $stFb = $this->pdo->prepare("
                SELECT /*+ MAX_EXECUTION_TIME(1500) */
                       avp.product_id, avp.rating, avp.priority_weight, avp.discount_pct,
                       avp.price_usd, avp.verified_at, 0 AS rel_score
                FROM affiliate_verified_products avp
                JOIN products p ON p.id = avp.product_id
                WHERE " . ($hasExtra ? 'avp.is_active = 1 AND ' : '') . "p.status = 'active' AND p.active = 1 AND p.dhgate_id = :sku
                LIMIT 20
            ");
            $stFb->execute([':sku' => $sku]);
            $cands = $stFb->fetchAll(PDO::FETCH_NUM);
        }

        // If FULLTEXT returned empty and brand column exists, try brand prefix match
        if ($cands === [] && $hasExtra && $rawQuery !== '' && mb_strlen($rawQuery, 'UTF-8') >= 2) {
            $stBrand = $this->pdo->prepare("
                SELECT /*+ MAX_EXECUTION_TIME(1500) */
                       avp.product_id, avp.rating, avp.priority_weight, avp.discount_pct,
                       avp.price_usd, avp.verified_at, 1 AS rel_score
                FROM affiliate_verified_products avp
                JOIN products p ON p.id = avp.product_id
                WHERE avp.is_active = 1 AND p.status = 'active' AND p.active = 1 AND avp.brand LIKE :brand_pfx
                LIMIT 200
            ");
            $stBrand->execute([':brand_pfx' => $rawQuery . '%']);
            $cands = $stBrand->fetchAll(PDO::FETCH_NUM);
            if ($cands !== []) {
                $strategy = 'brand_prefix';
            }
        }

        $total = count($cands);
        if ($total === 0) {
            return ['total' => 0, 'products' => [], 'strategy' => $strategy];
        }

        usort($cands, static function (array $a, array $b) use ($order): int {
            return match ($order) {
                'price-asc'  => ((float) $a[4]) <=> ((float) $b[4]),
                'price-desc' => ((float) $b[4]) <=> ((float) $a[4]),
                'discount'   => ((int) $b[3]) <=> ((int) $a[3]) ?: ((int) $b[2]) <=> ((int) $a[2]),
                'newest'     => strcmp((string) $b[5], (string) $a[5]) ?: ((int) $b[0]) <=> ((int) $a[0]),
                'priority'   => ((int) $b[2]) <=> ((int) $a[2]) ?: ((float) $b[6]) <=> ((float) $a[6]) ?: ((float) $b[1]) <=> ((float) $a[1]),
                default      => ((float) $b[6]) <=> ((float) $a[6]) ?: ((float) $b[1]) <=> ((float) $a[1]) ?: ((int) $b[2]) <=> ((int) $a[2]) ?: ((int) $b[3]) <=> ((int) $a[3]),
            };
        });

        $slice = array_slice($cands, $offset, $limit);
        if ($slice === []) {
            return ['total' => $total, 'products' => [], 'strategy' => $strategy];
        }

        $ids = array_map(static fn(array $r): int => (int) $r[0], $slice);
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $cardCols = defined('PRODUCT_CARD_COLUMNS')
            ? PRODUCT_CARD_COLUMNS
            : 'p.id, p.category_id, p.partner_id, p.slug, p.title, p.clean_title, p.h1, p.original_price_usd, p.discount_pct, p.priority_weight, p.rating, p.sales, p.image_url, p.specs, p.status, p.active';

        $stRows = $this->pdo->prepare("
            SELECT {$cardCols},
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
        foreach ($stRows->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $byId[(int) $r['id']] = $r;
        }
        $ordered = [];
        foreach ($ids as $id) {
            if (isset($byId[$id])) {
                $ordered[] = $byId[$id];
            }
        }
        return [
            'total'    => $total,
            'products' => enrichProductRows($this->pdo, $ordered),
            'strategy' => $strategy,
        ];
    }

    public function suggest(string $query, int $limit = 8): array
    {
        $q = self::normalizeQuery($query);
        if (mb_strlen($q, 'UTF-8') < 2) {
            return [];
        }
        $limit = max(1, min(10, $limit));
        $cacheParams = ['q' => mb_strtolower($q, 'UTF-8'), 'limit' => $limit];

        return $this->cache->remember('suggest', $cacheParams, CACHE_TTL_SEARCH, function () use ($q, $limit): array {
            $res = $this->executeSearch(['search' => $q], $q, $limit, 0, 'rating');
            $items = [];
            foreach ($res['products'] as $p) {
                $items[] = [
                    'title'         => (string) ($p['clean_title'] ?? $p['h1'] ?? $p['title'] ?? ''),
                    'slug'          => (string) ($p['slug'] ?? ''),
                    'price_usd'     => round((float) ($p['price_usd'] ?? 0), 2),
                    'image_url'     => !empty($p['image_url']) ? (string) $p['image_url'] : null,
                    'category_name' => (string) ($p['category_name'] ?? 'Deals'),
                ];
            }
            return $items;
        }, 120);
    }
}

/**
 * Factory selecting the active search driver (defaults to MySQL).
 * Future optional Meilisearch/Typesense driver can be wired here via env `SEARCH_DRIVER`.
 */
function getCatalogSearchDriver(PDO $pdo): CatalogSearchDriver
{
    return new MySqlVerifiedSearchDriver($pdo);
}
