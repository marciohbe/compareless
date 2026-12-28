#!/usr/bin/env php
<?php
/**
 * MrHub Compara — scripts/import_dhgate.php
 * CLI importer for DHgate's 7 XML affiliate feeds (Tiers A..G).
 *
 * Uses cURL streaming download -> XMLReader + per-node SimpleXMLElement ->
 * batched PDO INSERT ... ON DUPLICATE KEY UPDATE (500 rows/transaction).
 *
 * USAGE:
 *   php scripts/import_dhgate.php                  # Full sync (all 7 tiers)
 *   php scripts/import_dhgate.php --limit=20       # Test run (20 products)
 *   php scripts/import_dhgate.php --limit=20 --dry-run
 *   php scripts/import_dhgate.php --tiers=G,F      # Specific tiers only
 *   php scripts/import_dhgate.php --file=sample.xml --tier=G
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
require_once __DIR__ . '/../includes/dhgate_xml_feed.php';
require_once __DIR__ . '/../includes/sitemap.php';

function xmlImportLog(string $msg): void
{
    $ts = date('Y-m-d H:i:s');
    $memMb = round(memory_get_usage(true) / 1048576, 1);
    fwrite(STDOUT, "[{$ts}] [{$memMb}MB] {$msg}\n");
}

$opts = getopt('', [
    'limit::',
    'daily-quota::',
    'per-category::',
    'rotate-tiers',
    'tier::',
    'tiers::',
    'batch-size::',
    'file::',
    'dry-run',
    'keep-temp',
    'skip-sitemap',
    'help',
]);

if (isset($opts['help'])) {
    echo "Usage: php scripts/import_dhgate.php [options]\n"
        . "  --limit=N          Stop after importing N valid products (e.g. --limit=20)\n"
        . "  --daily-quota=N    Distribute N products evenly across all active categories (e.g. --daily-quota=10000)\n"
        . "  --per-category=N   Cap imported products per category (overrides --daily-quota division)\n"
        . "  --rotate-tiers     Rotate starting XML tier daily so successive runs refresh different tiers\n"
        . "  --tiers=G,F        Comma-separated commission tiers to import (default: G,F,E,D,C,B,A)\n"
        . "  --tier=G           Alias for --tiers=G\n"
        . "  --batch-size=500   PDO transaction batch size (default: 500)\n"
        . "  --file=path.xml    Import a local XML file instead of downloading via cURL\n"
        . "  --dry-run          Download/parse/validate without writing to DB\n"
        . "  --keep-temp        Keep downloaded temporary XML files\n"
        . "  --skip-sitemap     Do not regenerate sitemap.xml after import\n";
    exit(0);
}

$limit = isset($opts['limit']) && $opts['limit'] !== false && (int) $opts['limit'] > 0
    ? (int) $opts['limit']
    : null;
$dailyQuota = isset($opts['daily-quota']) && $opts['daily-quota'] !== false && (int) $opts['daily-quota'] > 0
    ? (int) $opts['daily-quota']
    : null;
$perCategoryOpt = isset($opts['per-category']) && $opts['per-category'] !== false && (int) $opts['per-category'] > 0
    ? (int) $opts['per-category']
    : null;
$rotateTiers = array_key_exists('rotate-tiers', $opts);
if ($dailyQuota !== null && $limit === null) {
    $limit = $dailyQuota;
}
$batchSize = isset($opts['batch-size']) && (int) $opts['batch-size'] > 0
    ? min(2000, (int) $opts['batch-size'])
    : (defined('XML_BATCH_SIZE') ? (int) XML_BATCH_SIZE : 500);
$dryRun = array_key_exists('dry-run', $opts);
$keepTemp = array_key_exists('keep-temp', $opts);
$skipSitemap = array_key_exists('skip-sitemap', $opts);
$localFile = isset($opts['file']) && $opts['file'] !== false && $opts['file'] !== ''
    ? (string) $opts['file']
    : null;

$tiersOpt = $opts['tiers'] ?? $opts['tier'] ?? null;
$selectedFeeds = DHGATE_XML_FEEDS;
if (is_string($tiersOpt) && trim($tiersOpt) !== '') {
    $wanted = array_unique(array_filter(array_map(
        static fn($t) => strtoupper(trim($t)),
        explode(',', $tiersOpt)
    )));
    $selectedFeeds = [];
    foreach ($wanted as $t) {
        if (!isset(DHGATE_XML_FEEDS[$t])) {
            fwrite(STDERR, "Unknown tier '{$t}'. Valid tiers: " . implode(', ', array_keys(DHGATE_XML_FEEDS)) . "\n");
            exit(1);
        }
        $selectedFeeds[$t] = DHGATE_XML_FEEDS[$t];
    }
}
if ($localFile !== null && count($selectedFeeds) > 1) {
    // Default local file to Tier G unless --tier was explicitly passed
    $selectedFeeds = ['G' => DHGATE_XML_FEEDS['G']];
} elseif ($rotateTiers && count($selectedFeeds) > 1) {
    $keys = array_keys($selectedFeeds);
    $shift = ((int) date('z')) % count($keys);
    $rotatedKeys = array_merge(array_slice($keys, $shift), array_slice($keys, 0, $shift));
    $rotated = [];
    foreach ($rotatedKeys as $rk) {
        $rotated[$rk] = $selectedFeeds[$rk];
    }
    $selectedFeeds = $rotated;
}

require_once __DIR__ . '/../includes/job_lock.php';
catalogMaintenanceLock(dirname(__DIR__));

// --- Database connection ---
$pdo = null;
try {
    $pdo = getPDO();
} catch (Throwable $e) {
    if (!$dryRun) {
        fwrite(STDERR, "[ERROR] Database connection failed: {$e->getMessage()}\n");
        exit(1);
    }
    xmlImportLog("DB unavailable ({$e->getMessage()}) — continuing in --dry-run mode with default category map.");
}

$startTime = microtime(true);
$syncTimestamp = date('Y-m-d H:i:s');
$totalImported = 0;
$totalNew = 0;
$totalUpdated = 0;
$totalSkipped = 0;
$totalOutOfStock = 0;
$errors = [];
$completedTiers = [];
$samples = [];

try {
    if ($pdo !== null) {
        $categoryIds = [];
        foreach ($pdo->query("SELECT id, slug FROM categories WHERE active = 1")->fetchAll() as $c) {
            $categoryIds[$c['slug']] = (int) $c['id'];
        }

        // Ensure DHgate partner exists
        $stPt = $pdo->prepare("SELECT id FROM partners WHERE slug = 'dhgate' LIMIT 1");
        $stPt->execute();
        $ptRow = $stPt->fetch();
        if ($ptRow) {
            $partnerDbId = (int) $ptRow['id'];
        } elseif (!$dryRun) {
            $pdo->prepare("INSERT INTO partners (awin_advertiser_id, name, slug, locale, commission_note, active) VALUES (90689,'DHgate','dhgate','en_SG','3%-22% commission (DHgate XML feeds)',1)")
                ->execute();
            $partnerDbId = (int) $pdo->lastInsertId();
        } else {
            $partnerDbId = 1;
        }
    } else {
        $categoryIds = [
            'electronics'          => 1,
            'fashion-apparel'      => 2,
            'home-living'          => 3,
            'beauty-health'        => 4,
            'computers-networking' => 5,
            'toys-hobbies'         => 6,
            'bags-jewelry'         => 7,
            'automotive'           => 8,
        ];
        $partnerDbId = 1;
    }

    $perCategoryQuota = $perCategoryOpt;
    if ($perCategoryQuota === null && $dailyQuota !== null && count($categoryIds) > 0) {
        $perCategoryQuota = (int) ceil($dailyQuota / count($categoryIds));
    }
    $categoryImported = [];
    foreach (array_keys($categoryIds) as $cSlug) {
        $categoryImported[$cSlug] = 0;
    }

    xmlImportLog('Starting DHgate XML import (' . count($selectedFeeds) . ' tier(s): '
        . implode(',', array_keys($selectedFeeds))
        . ', batchSize=' . $batchSize
        . ($limit !== null ? ", limit={$limit}" : '')
        . ($perCategoryQuota !== null ? ", perCategory={$perCategoryQuota}" : '')
        . ($rotateTiers ? ', rotateTiers=1' : '')
        . ($dryRun ? ', DRY-RUN' : '') . ')');

    foreach ($selectedFeeds as $tier => $tierConfig) {
        if ($limit !== null && $totalImported >= $limit) {
            break;
        }

        $xmlPath = null;
        $isTemp = false;
        $tierNew = 0;
        $tierUpdated = 0;
        $tierSkipped = 0;
        $tierOutOfStock = 0;
        $tierVisited = 0;
        $tierHitLimit = false;
        $tierFailed = false;

        try {
            if ($localFile !== null) {
                $xmlPath = $localFile;
                xmlImportLog("Tier {$tier} ({$tierConfig['commission_range']}): reading local file {$xmlPath}");
            } else {
                xmlImportLog("Tier {$tier} ({$tierConfig['commission_range']}): downloading {$tierConfig['url']} ...");
                $lastLoggedMb = 0;
                $xmlPath = downloadDhgateXmlFeed($tierConfig['url'], null, null, static function (int $dlNow, int $dlTotal) use ($tier, &$lastLoggedMb): void {
                    $mb = (int) floor($dlNow / 5242880); // every 5 MB
                    if ($mb > $lastLoggedMb) {
                        $lastLoggedMb = $mb;
                        $nowMb = round($dlNow / 1048576, 1);
                        $totMb = $dlTotal > 0 ? round($dlTotal / 1048576, 1) . ' MB' : '?';
                        xmlImportLog("  Tier {$tier} download: {$nowMb} MB / {$totMb}");
                    }
                });
                $isTemp = true;
                $sizeMb = round((filesize($xmlPath) ?: 0) / 1048576, 2);
                xmlImportLog("Tier {$tier}: downloaded {$sizeMb} MB to {$xmlPath}");
            }

            if (!$dryRun && $pdo !== null) {
                $pdo = ensurePdoAlive($pdo);
            }

            $batch = [];
            $outOfStockBatch = [];

            $flushBatch = static function () use (
                &$batch,
                &$outOfStockBatch,
                &$pdo,
                $partnerDbId,
                $syncTimestamp,
                $dryRun,
                &$totalNew,
                &$totalUpdated,
                &$tierNew,
                &$tierUpdated,
                &$tierOutOfStock,
                &$totalOutOfStock
            ): void {
                if (!$dryRun && $pdo !== null) {
                    $pdo = ensurePdoAlive($pdo);
                    if ($batch !== []) {
                        $res = upsertDhgateBatch($pdo, $batch, $partnerDbId, $syncTimestamp);
                        $tierNew += $res['new'];
                        $tierUpdated += $res['updated'];
                        $totalNew += $res['new'];
                        $totalUpdated += $res['updated'];
                    }
                    if ($outOfStockBatch !== []) {
                        $oos = markFeedOutOfStockBatch($pdo, $outOfStockBatch);
                        $tierOutOfStock += $oos;
                        $totalOutOfStock += $oos;
                    }
                } else {
                    $tierNew += count($batch);
                    $totalNew += count($batch);
                }
                $batch = [];
                $outOfStockBatch = [];
            };

            streamDhgateXmlFeed($xmlPath, static function (array $row) use (
                &$tierVisited,
                &$totalImported,
                &$totalSkipped,
                &$tierSkipped,
                &$tierHitLimit,
                &$batch,
                &$outOfStockBatch,
                &$samples,
                &$errors,
                &$categoryImported,
                $tier,
                $tierConfig,
                $categoryIds,
                $limit,
                $perCategoryQuota,
                $batchSize,
                $flushBatch
            ): bool {
                $tierVisited++;

                if ($limit !== null && $totalImported >= $limit) {
                    $tierHitLimit = true;
                    return false;
                }

                $mapped = mapDhgateXmlEntry($row, $tierConfig, $categoryIds);
                if (!$mapped['ok']) {
                    $tierSkipped++;
                    $totalSkipped++;
                    if (!empty($mapped['out_of_stock_id'])) {
                        $outOfStockBatch[] = $mapped['out_of_stock_id'];
                    } elseif (count($errors) < 50) {
                        $errors[] = "[Tier {$tier}] skipped " . ($row['id'] ?? '?') . ': ' . ($mapped['reason'] ?? 'invalid');
                    }
                    return true;
                }

                $product = $mapped['product'];
                $catSlug = (string) ($product['category_slug'] ?? 'electronics');
                if ($perCategoryQuota !== null && ($categoryImported[$catSlug] ?? 0) >= $perCategoryQuota) {
                    // Skip items for already-filled categories so all 8 categories share the daily quota.
                    $allFilled = true;
                    foreach ($categoryImported as $cnt) {
                        if ($cnt < $perCategoryQuota) {
                            $allFilled = false;
                            break;
                        }
                    }
                    if ($allFilled) {
                        $tierHitLimit = true;
                        return false;
                    }
                    return true;
                }
                $categoryImported[$catSlug] = ($categoryImported[$catSlug] ?? 0) + 1;
                $batch[] = $product;
                $totalImported++;

                if (count($samples) < 5) {
                    $samples[] = $product;
                }

                if (count($batch) >= $batchSize || count($outOfStockBatch) >= $batchSize) {
                    $flushBatch();
                    if ($tierVisited % 5000 === 0) {
                        xmlImportLog("  Tier {$tier} progress: visited={$tierVisited} new={$tierNew} updated={$tierUpdated} skipped={$tierSkipped}");
                    }
                }

                if ($limit !== null && $totalImported >= $limit) {
                    $tierHitLimit = true;
                    return false;
                }

                return true;
            });

            // Flush remaining items in batch
            $flushBatch();

            if ($tierVisited > 0 && !$tierHitLimit && $limit === null && $localFile === null) {
                $completedTiers[] = $tier;
            }

            xmlImportLog("Tier {$tier} done: visited={$tierVisited} new={$tierNew} updated={$tierUpdated} skipped={$tierSkipped} oos={$tierOutOfStock}");
        } catch (Throwable $e) {
            $tierFailed = true;
            $msg = "[Tier {$tier}] " . $e->getMessage();
            $errors[] = $msg;
            xmlImportLog("ERROR {$msg}");
        } finally {
            if ($isTemp && !$keepTemp && $xmlPath !== null && is_file($xmlPath)) {
                @unlink($xmlPath);
            }
        }
    }

    // Mark unseen products from completed full-tier runs as out_of_stock (avoids mass 404s)
    if (!$dryRun && $pdo !== null && $limit === null && $completedTiers !== []) {
        $pdo = ensurePdoAlive($pdo);
        $deactivated = markUnseenDhgateOutOfStock($pdo, $syncTimestamp, $completedTiers);
        $totalOutOfStock += $deactivated;
        xmlImportLog("Marked {$deactivated} unseen product(s) from completed tier(s) [" . implode(',', $completedTiers) . "] as out_of_stock.");
    }

    if ($perCategoryQuota !== null) {
        xmlImportLog('Balanced per-category counts: ' . json_encode($categoryImported));
    }
    foreach ($samples as $sp) {
        xmlImportLog(sprintf(
            '  sample [Tier %s | w=%d | %s] %s — %s — /produto/%s',
            $sp['commission_tier'],
            $sp['priority_weight'],
            $sp['category_slug'],
            $sp['clean_title'],
            formatPriceUSD((float) $sp['price_usd']),
            $sp['slug']
        ));
    }

    if (!$dryRun && $pdo !== null && !$skipSitemap) {
        $pdo = ensurePdoAlive($pdo);
        $written = writeSitemapFiles($pdo, __DIR__ . '/../');
        xmlImportLog('Sitemap & stats cache regenerated: ' . implode(', ', $written));
    }
} catch (Throwable $e) {
    $errors[] = 'Fatal: ' . $e->getMessage();
    xmlImportLog('FATAL ERROR: ' . $e->getMessage());
}

$elapsed = round(microtime(true) - $startTime, 2);
$status = empty($errors) ? 'success' : (($totalNew + $totalUpdated) > 0 ? 'partial' : 'error');

if (!$dryRun && $pdo !== null) {
    try {
        $pdo = ensurePdoAlive($pdo);
        $pdo->prepare("
            INSERT INTO cron_logs (partner_advertiser_id, products_new, products_updated, products_deactivated, products_skipped, errors, execution_time, status)
            VALUES (90689, ?, ?, ?, ?, ?, ?, ?)
        ")->execute([
            $totalNew,
            $totalUpdated,
            $totalOutOfStock,
            $totalSkipped,
            $errors ? implode("\n", array_slice($errors, 0, 20)) : null,
            $elapsed,
            $status,
        ]);
    } catch (Throwable $e) {
        xmlImportLog('Warning: failed to write cron_logs: ' . $e->getMessage());
    }
}

xmlImportLog("Finished in {$elapsed}s: imported={$totalImported} new={$totalNew} updated={$totalUpdated} out_of_stock={$totalOutOfStock} skipped={$totalSkipped} errors=" . count($errors) . ($dryRun ? ' [DRY-RUN]' : ''));
exit($status === 'error' ? 1 : 0);
