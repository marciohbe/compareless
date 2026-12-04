<?php
/**
 * MrHub Compara — includes/db.php
 * Data-access layer. Requires config/config.php.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/helpers.php';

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

/** Product count per category (active products only). */
function getCategoryCounts(PDO $pdo): array
{
    $rows = $pdo->query("SELECT category_id, COUNT(*) AS n FROM products WHERE active = 1 GROUP BY category_id")->fetchAll();
    $out = [];
    foreach ($rows as $r) {
        $out[(int) $r['category_id']] = (int) $r['n'];
    }
    return $out;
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
    [$where, $params] = buildProductWhere($filters);
    $st = $pdo->prepare("SELECT COUNT(*) FROM products p $where");
    $st->execute($params);
    return (int) $st->fetchColumn();
}

function listProducts(PDO $pdo, array $filters = [], int $limit = 24, int $offset = 0, string $order = 'discount'): array
{
    [$where, $params] = buildProductWhere($filters);
    $orderSql = match ($order) {
        'price-asc'  => 'p.price_usd ASC',
        'price-desc' => 'p.price_usd DESC',
        'rating'     => 'p.rating DESC, p.sales DESC',
        'sales'      => 'p.sales DESC',
        'newest'     => 'p.updated_at DESC',
        default      => 'p.discount_pct DESC, p.rating DESC',
    };
    $sql = "
        SELECT p.*, c.name AS category_name, c.slug AS category_slug,
               pt.name AS partner_name, pt.slug AS partner_slug
        FROM products p
        JOIN categories c ON c.id = p.category_id
        JOIN partners pt ON pt.id = p.partner_id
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
    return $st->fetchAll();
}

function buildProductWhere(array $f): array
{
    $where = ["p.active = 1"];
    $params = [];
    if (!empty($f['category_id'])) {
        $where[] = "p.category_id = :cat";
        $params[':cat'] = (int) $f['category_id'];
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
        $where[] = "(p.title LIKE :q OR MATCH(p.title) AGAINST(:q2 IN NATURAL LANGUAGE MODE))";
        $params[':q'] = '%' . $f['search'] . '%';
        $params[':q2'] = $f['search'];
    }
    return ['WHERE ' . implode(' AND ', $where), $params];
}

function getPriceHistory(PDO $pdo, int $productId, int $limit = 30): array
{
    $st = $pdo->prepare("SELECT price, collected_at FROM price_history WHERE product_id = ? ORDER BY collected_at ASC LIMIT ?");
    $st->bindValue(1, $productId, PDO::PARAM_INT);
    $st->bindValue(2, $limit, PDO::PARAM_INT);
    $st->execute();
    return $st->fetchAll();
}

function getRelatedProducts(PDO $pdo, int $categoryId, int $ignoreId, int $limit = 4): array
{
    $st = $pdo->prepare("
        SELECT p.*, c.slug AS category_slug, pt.name AS partner_name, pt.slug AS partner_slug
        FROM products p
        JOIN categories c ON c.id = p.category_id
        JOIN partners pt ON pt.id = p.partner_id
        WHERE p.category_id = ? AND p.active = 1 AND p.id != ?
        ORDER BY p.discount_pct DESC LIMIT ?
    ");
    $st->bindValue(1, $categoryId, PDO::PARAM_INT);
    $st->bindValue(2, $ignoreId, PDO::PARAM_INT);
    $st->bindValue(3, $limit, PDO::PARAM_INT);
    $st->execute();
    return $st->fetchAll();
}
