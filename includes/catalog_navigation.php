<?php
declare(strict_types=1);

/** Build pagination links from a clean base, retaining only supported user filters. */
function catalogPageUrl(string $base, int $page, array $query = []): string
{
    $base = rtrim($base, '/');
    $url = $page > 1 ? $base . '/page/' . $page : ($base === '' ? '/' : $base);
    $allowed = array_flip(['category_id', 'partner_id', 'price_min', 'price_max', 'rating_min', 'ordem']);
    $query = array_intersect_key($query, $allowed);
    if (($query['ordem'] ?? '') === 'priority') { unset($query['ordem']); }
    $query = array_filter($query, static fn($value): bool => is_scalar($value) && (string) $value !== '');
    return $url . ($query ? '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : '');
}

/** Binary-tree jump links keep every archive page within logarithmic link depth. */
function catalogJumpPages(int $page, int $totalPages): array
{
    return array_values(array_filter([$page * 2, $page * 2 + 1], static fn(int $target): bool => $target < $totalPages && $target > $page + 3));
}

/** Hydrate only the requested rows after traversing the existing covering category index. */
function listCategoryArchive(PDO $pdo, int $categoryId, int $limit, int $offset): array
{
    $st = $pdo->prepare("SELECT /*+ MAX_EXECUTION_TIME(4000) */ p.* FROM
        (SELECT id FROM products USE INDEX (idx_products_category_archive)
         WHERE category_id=:category AND status='active' AND active=1
         ORDER BY priority_weight DESC, discount_pct DESC, id DESC LIMIT :take OFFSET :skip) page_ids
        JOIN products p ON p.id=page_ids.id
        WHERE p.active=1
        ORDER BY p.priority_weight DESC, p.discount_pct DESC, p.id DESC");
    $st->bindValue(':category', $categoryId, PDO::PARAM_INT);
    $st->bindValue(':take', $limit, PDO::PARAM_INT);
    $st->bindValue(':skip', $offset, PDO::PARAM_INT);
    $st->execute();
    return enrichProductRows($pdo, $st->fetchAll());
}
