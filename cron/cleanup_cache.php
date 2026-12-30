#!/usr/bin/env php
<?php
/**
 * MrHub Compara — cron/cleanup_cache.php
 * Prunes expired file cache entries and enforces the 150 MB storage cap.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI execution only.');
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/cache.php';

$cache = CatalogCache::instance();
$res = $cache->pruneExpired(20000);
$stats = $cache->stats();

echo json_encode([
    'ok'     => true,
    'pruned' => $res,
    'stats'  => $stats,
], JSON_UNESCAPED_SLASHES) . "\n";
