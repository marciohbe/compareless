<?php
/**
 * MrHub Compara — api/search-suggest.php
 * Lightweight read-only JSON autocomplete endpoint for catalog search.
 * Never exposes or mutates affiliate tokens/links.
 */
declare(strict_types=1);

header('Content-Type: application/json; charset=UTF-8');
header('X-Content-Type-Options: nosniff');

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/tracking_protection.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/search_engine.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    emitPrivateNoCacheHeaders();
    http_response_code(405);
    echo json_encode(['ok' => false, 'items' => []]);
    exit;
}

$q = trim((string) ($_GET['q'] ?? ''));
if (mb_strlen($q, 'UTF-8') < 2 || mb_strlen($q, 'UTF-8') > 80) {
    emitPublicCacheHeaders(300, 300);
    echo json_encode(['ok' => true, 'q' => $q, 'items' => []], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

if (hasSensitiveCookie($_COOKIE)) {
    emitPrivateNoCacheHeaders();
} else {
    emitPublicCacheHeaders(CACHE_TTL_SEARCH, 120);
}

// Fast-path: check suggestion cache before opening MySQL connection
$cache = CatalogCache::instance();
$normQ = mb_strtolower(MySqlVerifiedSearchDriver::normalizeQuery($q), 'UTF-8');
$cacheKey = $cache->buildKey('suggest', ['q' => $normQ, 'limit' => 8]);
$cachedMeta = $cache->getMeta($cacheKey, true, 120);
if ($cachedMeta['hit']) {
    echo json_encode([
        'ok'    => true,
        'q'     => $q,
        'items' => $cachedMeta['value'],
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $pdo = getPDO();
    $items = getCatalogSearchDriver($pdo)->suggest($q, 8);
    echo json_encode([
        'ok'    => true,
        'q'     => $q,
        'items' => $items,
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
} catch (Throwable) {
    emitPrivateNoCacheHeaders();
    http_response_code(503);
    echo json_encode(['ok' => false, 'items' => []]);
}
