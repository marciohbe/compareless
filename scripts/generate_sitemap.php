#!/usr/bin/env php
<?php
/**
 * MrHub Compara — scripts/generate_sitemap.php
 * Generates static sitemap.xml (index) and sharded URL files
 * (up to 50,000 URLs per file) in the project root.
 *
 * USAGE:
 *   php scripts/generate_sitemap.php
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI execution only.');
}

set_time_limit(0);
ini_set('memory_limit', '128M');

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/sitemap.php';

try {
    $t0 = microtime(true);
    $pdo = getPDO();
    $files = writeSitemapFiles($pdo, __DIR__ . '/../');
    $elapsed = round(microtime(true) - $t0, 2);
    echo "Generated " . count($files) . " sitemap file(s) and refreshed catalog_stats_cache.json in {$elapsed}s: " . implode(', ', $files) . "\n";
} catch (Throwable $e) {
    fwrite(STDERR, "Sitemap generation failed: {$e->getMessage()}\n");
    exit(1);
}
