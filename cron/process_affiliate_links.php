#!/usr/bin/env php
<?php
/**
 * MrHub Compara — cron/process_affiliate_links.php
 * CLI worker that drains `affiliate_link_jobs` (status='queued'),
 * matches URLs against `products`, updates `affiliate_verified_products`,
 * refreshes `logs/catalog_stats_cache.json`, and optionally rebuilds sitemap.xml.
 *
 * USAGE:
 *   php cron/process_affiliate_links.php
 *   php cron/process_affiliate_links.php --limit=3
 *   php cron/process_affiliate_links.php --job-id=<uuid> --rebuild-sitemap
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI execution only.');
}

set_time_limit(0);
ini_set('memory_limit', '256M');

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/affiliate_links.php';

$root = dirname(__DIR__);

// Dedicated non-blocking lock so link jobs don't collide with each other
$lockPath = $root . '/logs/affiliate-links-worker.lock';
if (!is_dir(dirname($lockPath))) {
    @mkdir(dirname($lockPath), 0755, true);
}
$lockHandle = fopen($lockPath, 'c');
if (!$lockHandle || !flock($lockHandle, LOCK_EX | LOCK_NB)) {
    echo "Affiliate link worker already running; exiting.\n";
    exit(0);
}

$opts = getopt('', ['limit::', 'job-id::', 'rebuild-sitemap', 'rebuild-sitemap-at-end']);
$limit = isset($opts['limit']) ? max(1, min(20, (int) $opts['limit'])) : 5;
$onlyJobId = isset($opts['job-id']) ? trim((string) $opts['job-id']) : '';
$forceRebuildSitemap = array_key_exists('rebuild-sitemap', $opts);
$rebuildSitemapAtEnd = array_key_exists('rebuild-sitemap-at-end', $opts);

try {
    $pdo = getPDO();

    // Auto-recover any job stuck in 'processing' for > 45 minutes (e.g., killed by hosting wall-clock cap)
    $recovered = $pdo->exec("
        UPDATE affiliate_link_jobs
        SET status = 'queued',
            started_at = NULL,
            error_message = CONCAT(COALESCE(error_message, ''), ' [auto-recovered from stale processing]')
        WHERE status = 'processing' AND started_at < DATE_SUB(NOW(), INTERVAL 45 MINUTE)
    ");
    if ($recovered > 0) {
        echo "Recovered {$recovered} stale processing job(s) back to queued.\n";
    }

    if ($onlyJobId !== '') {
        $st = $pdo->prepare("SELECT * FROM affiliate_link_jobs WHERE job_id = ? LIMIT 1");
        $st->execute([$onlyJobId]);
        $jobs = $st->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $st = $pdo->prepare("SELECT * FROM affiliate_link_jobs WHERE status = 'queued' ORDER BY id ASC LIMIT :lim");
        $st->bindValue(':lim', $limit, PDO::PARAM_INT);
        $st->execute();
        $jobs = $st->fetchAll(PDO::FETCH_ASSOC);
    }

    if ($jobs === []) {
        echo "No queued affiliate link jobs.\n";
        exit(0);
    }

    $dirtySinceRebuild = false;
    foreach ($jobs as $job) {
        $t0 = microtime(true);
        echo "Processing job {$job['job_id']} ({$job['original_filename']})...\n";
        $res = processAffiliateLinkJob($pdo, $job, $root, $forceRebuildSitemap);
        $elapsed = round(microtime(true) - $t0, 2);
        echo json_encode(array_merge($res, ['elapsed_sec' => $elapsed]), JSON_UNESCAPED_SLASHES) . "\n";
        if (!empty($res['sitemap_rebuilt'])) {
            $dirtySinceRebuild = false;
        } elseif (($res['status'] ?? '') === 'completed' && ((int) ($res['new_verified'] ?? 0) > 0 || (int) ($res['updated_products'] ?? 0) > 0)) {
            $dirtySinceRebuild = true;
        }
    }

    if ($rebuildSitemapAtEnd && $dirtySinceRebuild) {
        require_once __DIR__ . '/../includes/sitemap.php';
        $t0 = microtime(true);
        $files = writeSitemapFiles($pdo, $root);
        $elapsed = round(microtime(true) - $t0, 2);
        echo "Rebuilt sitemap at end in {$elapsed}s: " . count($files) . " file(s)\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, "Affiliate link worker error: {$e->getMessage()}\n");
    exit(1);
} finally {
    if (is_resource($lockHandle)) {
        flock($lockHandle, LOCK_UN);
        fclose($lockHandle);
    }
}
