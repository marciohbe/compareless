#!/usr/bin/env php
<?php
/**
 * MrHub Compara — scripts/backfill_product_url_lookup.php
 * Resumable, zero-lock batched backfill for `product_url_lookup`.
 *
 * USAGE:
 *   php scripts/backfill_product_url_lookup.php
 *   php scripts/backfill_product_url_lookup.php --batch=5000 --sleep-ms=20
 *   php scripts/backfill_product_url_lookup.php --reset
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI execution only.');
}

set_time_limit(0);
ini_set('memory_limit', '256M');

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/affiliate_links.php';

$root = dirname(__DIR__);
$stateFile = $root . '/logs/product_url_lookup_cursor.json';
$lockFile = $root . '/logs/product_url_lookup.lock';

$lh = @fopen($lockFile, 'c');
if (!$lh || !flock($lh, LOCK_EX | LOCK_NB)) {
    echo "Backfill already running; exiting.\n";
    exit(0);
}

$opts = getopt('', ['batch::', 'sleep-ms::', 'max-rows::', 'reset']);
$batchSize = isset($opts['batch']) ? max(500, min(20000, (int) $opts['batch'])) : 5000;
$sleepMs = isset($opts['sleep-ms']) ? max(0, min(500, (int) $opts['sleep-ms'])) : 15;
$maxRows = isset($opts['max-rows']) ? max(1, (int) $opts['max-rows']) : 0;
$reset = array_key_exists('reset', $opts);

$lastId = 0;
if (!$reset && is_file($stateFile)) {
    $st = json_decode((string) file_get_contents($stateFile), true);
    if (is_array($st) && isset($st['last_id'])) {
        $lastId = (int) $st['last_id'];
    }
}

$t0 = microtime(true);
$processed = 0;
$inserted = 0;

try {
    $pdo = getPDO();
    $maxId = (int) $pdo->query("SELECT COALESCE(MAX(id), 0) FROM products")->fetchColumn();
    echo "Starting product_url_lookup backfill: cursor={$lastId}, max_id={$maxId}, batch={$batchSize}\n";

    $stSelect = $pdo->prepare("
        SELECT id, product_url, active, status, priority_weight, commission_tier
        FROM products
        WHERE id > :last_id AND product_url IS NOT NULL AND product_url <> ''
        ORDER BY id ASC
        LIMIT :lim
    ");

    while (true) {
        $stSelect->bindValue(':last_id', $lastId, PDO::PARAM_INT);
        $stSelect->bindValue(':lim', $batchSize, PDO::PARAM_INT);
        $stSelect->execute();
        $rows = $stSelect->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            break;
        }

        $tuples = [];
        $params = [];
        foreach ($rows as $r) {
            $id = (int) $r['id'];
            $lastId = $id;
            $processed++;
            $norm = normalizeDhgateProductUrl((string) $r['product_url']);
            if ($norm === '') {
                continue;
            }
            $isAct = ((int) $r['active'] === 1 && ($r['status'] ?? '') === 'active') ? 1 : 0;
            $pw = (int) ($r['priority_weight'] ?? 0);
            $hasTier = !empty($r['commission_tier']) ? 1 : 0;

            $tuples[] = '(UNHEX(MD5(?)), ?, ?, ?, ?)';
            $params[] = $norm;
            $params[] = $id;
            $params[] = $isAct;
            $params[] = $pw;
            $params[] = $hasTier;
        }

        if ($tuples !== []) {
            $sql = "
                INSERT INTO product_url_lookup (url_hash, product_id, is_active, priority_weight, has_tier)
                VALUES " . implode(',', $tuples) . "
                ON DUPLICATE KEY UPDATE
                    is_active = VALUES(is_active),
                    priority_weight = VALUES(priority_weight),
                    has_tier = VALUES(has_tier)
            ";
            $pdo->prepare($sql)->execute($params);
            $inserted += count($tuples);
        }

        $tmp = $stateFile . '.tmp';
        file_put_contents($tmp, json_encode(['last_id' => $lastId, 'processed' => $processed, 'updated_at' => gmdate('c')]), LOCK_EX);
        @rename($tmp, $stateFile);

        if ($processed % 50000 === 0 || $lastId >= $maxId) {
            $elapsed = round(microtime(true) - $t0, 1);
            $pct = $maxId > 0 ? round(($lastId / $maxId) * 100, 1) : 100;
            echo "[{$elapsed}s] last_id={$lastId}/{$maxId} ({$pct}%) processed={$processed} upserted={$inserted}\n";
        }

        if ($maxRows > 0 && $processed >= $maxRows) {
            break;
        }
        if ($sleepMs > 0) {
            usleep($sleepMs * 1000);
        }
    }

    $elapsed = round(microtime(true) - $t0, 2);
    echo "Done in {$elapsed}s: last_id={$lastId} processed={$processed} upserted={$inserted}\n";
} catch (Throwable $e) {
    fwrite(STDERR, "Backfill error: {$e->getMessage()}\n");
    exit(1);
} finally {
    flock($lh, LOCK_UN);
    fclose($lh);
}
