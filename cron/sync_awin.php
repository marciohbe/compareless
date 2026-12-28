<?php
/**
 * MrHub Compara — cron/sync_awin.php
 * Daily sync from the Awin Publisher Product Feed (JSONL, Google format).
 *
 * USAGE ON CPANEL (HostGator) — daily cron job, e.g. 03:00 SGT:
 *   php /home/YOUR_USER/public_html/cron/sync_awin.php --token=YOUR_TOKEN
 *   or: /usr/bin/php /home/YOUR_USER/public_html/cron/sync_awin.php --token=YOUR_TOKEN
 *
 * OPTIONS:
 *   --token=xxx        Required (CLI and web).
 *   --partner=90689    Sync only this advertiser ID (must be in the allowlist).
 *   --limit=500        Max products imported per partner this run.
 *   --dry-run          Parse the feed and report, but write NOTHING to the DB.
 *   --file=path.jsonl  Import a local JSONL file instead of the Awin API
 *                       (for testing — see tools/sample_feed.jsonl).
 *
 * Protection: CLI only, or web with ?token=CRON_TOKEN.
 * .htaccess blocks /cron/ from the web; the token check here is the
 * second layer. Never expose this file to Google.
 *
 * ALLOWLIST: the script loops ONLY AWIN_PARTNERS from config.php.
 * Every feed row is validated against the allowlist in mapFeedRow()
 * (includes/awin_api.php) — any other advertiser is skipped + logged.
 *
 * Rate limit: max 5 requests/minute, no concurrent requests to the
 * same feed. One request per partner per run + 12s sleep between
 * partners (AWIN_SLEEP_BETWEEN_PARTNERS).
 *
 * Shared-hosting limits: set_time_limit(180), memory 128M,
 * streaming JSONL parsing (never loads the whole feed in memory).
 */
declare(strict_types=1);

set_time_limit(180);
ini_set('memory_limit', '128M');

$isCli = PHP_SAPI === 'cli';
$start = microtime(true);
$new = 0;
$updated = 0;
$deactivated = 0;
$skipped = 0;
$errors = [];

// --- Auth ---
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/awin_api.php';
require_once __DIR__ . '/../includes/sitemap.php';

function cronLog(string $msg): void
{
    $ts = date('Y-m-d H:i:s');
    fwrite(STDOUT, "[{$ts}] {$msg}\n");
    if (PHP_SAPI !== 'cli') {
        echo esc($msg) . "<br>\n";
    }
}

if (!$isCli) {
    $token = $_GET['token'] ?? '';
    if (!hash_equals((string) CRON_TOKEN, (string) $token) || CRON_TOKEN === 'REPLACE_WITH_A_LONG_RANDOM_TOKEN') {
        http_response_code(403);
        exit('Access denied.');
    }
    $opts = [
        'partner' => $_GET['partner'] ?? null,
        'limit'   => $_GET['limit'] ?? null,
        'dry-run' => isset($_GET['dry-run']),
        'file'    => $_GET['file'] ?? null,
    ];
} else {
    $opts = getopt('', ['token:', 'partner::', 'limit::', 'dry-run', 'file::']);
    $token = $opts['token'] ?? '';
    if (!hash_equals((string) CRON_TOKEN, (string) $token)) {
        fwrite(STDERR, "Invalid token. Use --token=YOUR_TOKEN\n");
        exit(1);
    }
}

require_once __DIR__ . '/../includes/job_lock.php';
catalogMaintenanceLock(dirname(__DIR__));

$dryRun = $isCli ? array_key_exists('dry-run', $opts) : !empty($opts['dry-run']);
$limitPerPartner = max(1, (int) ($opts['limit'] ?? AWIN_MAX_PRODUCTS_PER_RUN));
$onlyPartner = !empty($opts['partner']) ? (int) $opts['partner'] : null;
$localFile = !empty($opts['file']) ? (string) $opts['file'] : null;

try {
    $pdo = getPDO();
} catch (Throwable $e) {
    $errors[] = 'DB: ' . $e->getMessage();
    logRun(null, null, 0, 0, 0, 0, $errors, $start, 'error');
    exit(1);
}

try {
    $categoryIds = [];
    foreach ($pdo->query("SELECT id, slug FROM categories WHERE active = 1")->fetchAll() as $c) {
        $categoryIds[$c['slug']] = (int) $c['id'];
    }

    $partners = array_values(array_filter(AWIN_PARTNERS, fn($p) => !empty($p['active'])));
    if ($onlyPartner !== null) {
        $partners = array_values(array_filter($partners, fn($p) => (int) $p['advertiser_id'] === $onlyPartner));
        if (empty($partners)) {
            $errors[] = "Partner {$onlyPartner} is not in the AWIN_PARTNERS allowlist. Refusing to sync.";
            throw new RuntimeException('Partner not in allowlist.');
        }
    }

    $seenThisRun = []; // partner_db_id => [awin_product_id => true]

    foreach ($partners as $idx => $partner) {
        $advId = (int) $partner['advertiser_id'];
        cronLog("Partner {$partner['name']} ({$advId}, locale {$partner['locale']}): starting." . ($dryRun ? ' [DRY RUN]' : ''));

        // Ensure the partner exists in the DB (insert from the allowlist).
        $partnerDbId = ensurePartner($pdo, $partner, $dryRun);
        $seenThisRun[$partnerDbId] = [];
        $imported = 0;

        $onRow = function (array $row) use ($pdo, $partner, $categoryIds, $partnerDbId, $dryRun, $limitPerPartner, &$imported, &$new, &$updated, &$skipped, &$errors, &$seenThisRun): void {
            if ($imported >= $limitPerPartner) {
                return;
            }
            $mapped = mapFeedRow($row, $partner, $categoryIds);
            if (!$mapped['ok']) {
                $skipped++;
                if (count($errors) < 50) {
                    $errors[] = "[{$partner['name']}] skipped " . ($row['id'] ?? '?') . ': ' . $mapped['reason'];
                }
                return;
            }
            $p = $mapped['product'];
            $seenThisRun[$partnerDbId][$p['awin_product_id']] = true;
            $imported++;
            if ($dryRun) {
                $new++; // count as "would import" in dry-run mode
                return;
            }
            $r = upsertProduct($pdo, $p, $partnerDbId);
            if ($r === 'new') $new++;
            elseif ($r === 'updated') $updated++;
        };

        try {
            if ($localFile !== null) {
                if (!is_readable($localFile)) {
                    throw new RuntimeException("Local feed file not readable: {$localFile}");
                }
                $fh = fopen($localFile, 'rb');
                if ($fh === false) {
                    throw new RuntimeException("Could not open local feed file: {$localFile}");
                }
                while (($line = fgets($fh)) !== false) {
                    $row = parseAwinFeedLine($line);
                    if ($row !== null) {
                        $onRow($row);
                    }
                    if ($imported >= $limitPerPartner) break;
                }
                fclose($fh);
                cronLog("Partner {$partner['name']}: imported {$imported} from local file {$localFile}.");
            } else {
                $res = fetchAwinFeed($partner, $onRow);
                cronLog("Partner {$partner['name']}: {$res['lines']} feed lines, {$imported} imported, {$res['bytes']} bytes.");
            }
        } catch (Throwable $e) {
            $errors[] = "[{$partner['name']}] " . $e->getMessage();
            cronLog("Partner {$partner['name']}: ERROR — " . $e->getMessage());
        }

        // No deactivation from capped feeds; only explicit availability or completed XML tiers are authoritative.

        logRun($pdo, $advId, $new, $updated, 0, $skipped, [], $start, empty($errors) ? 'success' : 'partial');

        // Respect Awin rate limit: 12s between partners (not after the last).
        if ($idx < count($partners) - 1) {
            sleep(AWIN_SLEEP_BETWEEN_PARTNERS);
        }
    }

    // Regenerate the sitemap (physical file).
    if (!$dryRun) {
        generateSitemap($pdo);
    }
} catch (Throwable $e) {
    $errors[] = 'General: ' . $e->getMessage();
}

$status = empty($errors) ? 'success' : (($new + $updated) > 0 ? 'partial' : 'error');
logRun($pdo, null, $new, $updated, $deactivated, $skipped, $errors, $start, $status);
cronLog("Done: new={$new} updated={$updated} deactivated={$deactivated} skipped={$skipped} errors=" . count($errors) . " time=" . round(microtime(true) - $start, 2) . "s" . ($dryRun ? ' [DRY RUN — nothing written]' : ''));

// ============================================================
// Functions
// ============================================================

function ensurePartner(PDO $pdo, array $partner, bool $dryRun): int
{
    $st = $pdo->prepare("SELECT id FROM partners WHERE awin_advertiser_id = ? LIMIT 1");
    $st->execute([(int) $partner['advertiser_id']]);
    $ex = $st->fetch();
    if ($ex) {
        if (!$dryRun) {
            $pdo->prepare("UPDATE partners SET name = ?, slug = ?, locale = ?, commission_note = ?, active = 1 WHERE id = ?")
                ->execute([$partner['name'], $partner['slug'], $partner['locale'], $partner['commission_note'] ?? null, (int) $ex['id']]);
        }
        return (int) $ex['id'];
    }
    if ($dryRun) {
        return 0; // no DB id in dry-run; upserts are skipped anyway
    }
    $pdo->prepare("INSERT INTO partners (awin_advertiser_id, name, slug, locale, commission_note, active) VALUES (?,?,?,?,?,1)")
        ->execute([(int) $partner['advertiser_id'], $partner['name'], $partner['slug'], $partner['locale'], $partner['commission_note'] ?? null]);
    return (int) $pdo->lastInsertId();
}

function upsertProduct(PDO $pdo, array $p, int $partnerDbId): string
{
    // SEO fields: mapFeedRow() already computed them from the fresh
    // feed row; fall back to buildDealSeo() when they are missing
    // (e.g. a caller that did not go through mapFeedRow).
    $seo = [
        'clean_title' => $p['clean_title'] ?? null,
        'h1' => $p['h1'] ?? null,
        'seo_title' => $p['seo_title'] ?? null,
        'seo_description' => $p['seo_description'] ?? null,
        'seo_keywords' => $p['seo_keywords'] ?? null,
    ];
    if ($seo['seo_title'] === null) {
        $built = buildDealSeo($p);
        $seo = [
            'clean_title' => $built['clean_title'],
            'h1' => $built['h1'],
            'seo_title' => $built['seo_title'],
            'seo_description' => $built['seo_description'],
            'seo_keywords' => $built['seo_keywords'],
        ];
    }

    $st = $pdo->prepare("SELECT id, price_usd, title, discount_pct, seo_title FROM products WHERE awin_product_id = ? AND partner_id = ? LIMIT 1");
    $st->execute([$p['awin_product_id'], $partnerDbId]);
    $ex = $st->fetch();

    if (!$ex) {
        $slug = slugUnique($pdo, $p['slug']);
        $pdo->prepare("
            INSERT INTO products
            (awin_product_id, partner_id, category_id, title, slug, clean_title, h1, seo_title, seo_description, seo_keywords,
             price_usd, original_price_usd,
             discount_pct, brand, image_url, affiliate_link, product_url, availability,
             rating, sales, description, specs, active, last_checked)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,1,NOW())
        ")->execute([
            $p['awin_product_id'], $partnerDbId, $p['category_id'], $p['title'], $slug,
            $seo['clean_title'], $seo['h1'], $seo['seo_title'], $seo['seo_description'], $seo['seo_keywords'],
            $p['price_usd'], $p['original_price_usd'], $p['discount_pct'], $p['brand'],
            $p['image_url'], $p['affiliate_link'], $p['product_url'], $p['availability'],
            $p['rating'], $p['sales'], $p['description'],
            json_encode($p['specs'], JSON_UNESCAPED_UNICODE),
        ]);
        $pid = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO price_history (product_id, price) VALUES (?,?)")
            ->execute([$pid, $p['price_usd']]);
        return 'new';
    }

    $pid = (int) $ex['id'];
    // Price history only when the price actually changed.
    if (abs((float) $ex['price_usd'] - $p['price_usd']) > 0.009) {
        $pdo->prepare("INSERT INTO price_history (product_id, price) VALUES (?,?)")
            ->execute([$pid, $p['price_usd']]);
    }
    // Recompute the stored SEO fields when the title, price or
    // discount changed — or when they were never filled in (the
    // backfill case after the 2026-12-04 migration). Otherwise
    // keep the stored values untouched.
    $seoChanged = empty($ex['seo_title'])
        || $ex['title'] !== $p['title']
        || abs((float) $ex['price_usd'] - $p['price_usd']) > 0.009
        || (int) ($ex['discount_pct'] ?? 0) !== (int) ($p['discount_pct'] ?? 0);
    $pdo->prepare("
        UPDATE products SET
          category_id = ?, title = ?, price_usd = ?, original_price_usd = ?,
          discount_pct = ?, brand = ?, image_url = ?, affiliate_link = ?,
          product_url = ?, availability = ?, rating = ?, sales = ?,
          description = ?, specs = ?, active = 1, last_checked = NOW()
          " . ($seoChanged ? ", clean_title = ?, h1 = ?, seo_title = ?, seo_description = ?, seo_keywords = ?" : "") . "
        WHERE id = ?
    ")->execute(array_merge([
        $p['category_id'], $p['title'], $p['price_usd'], $p['original_price_usd'],
        $p['discount_pct'], $p['brand'], $p['image_url'], $p['affiliate_link'],
        $p['product_url'], $p['availability'], $p['rating'], $p['sales'],
        $p['description'], json_encode($p['specs'], JSON_UNESCAPED_UNICODE),
    ], $seoChanged ? [
        $seo['clean_title'], $seo['h1'], $seo['seo_title'], $seo['seo_description'], $seo['seo_keywords'],
    ] : [], [$pid]));
    return 'updated';
}

function deactivateStale(PDO $pdo, int $partnerDbId): int
{
    $st = $pdo->prepare("
        UPDATE products SET active = 0
        WHERE active = 1 AND partner_id = ?
          AND (last_checked IS NULL OR last_checked < DATE_SUB(NOW(), INTERVAL ? DAY))
    ");
    $st->execute([$partnerDbId, INACTIVE_DAYS]);
    return $st->rowCount();
}

/**
 * Regenerate the physical sitemap files (sitemap.xml index +
 * sitemap-pages/categories/partners/deals-N.xml, 5,000 URLs per
 * deals file). Shared logic lives in includes/sitemap.php —
 * this is only a thin wrapper so existing callers keep working.
 */
function generateSitemap(PDO $pdo): void
{
    writeSitemapFiles($pdo, __DIR__ . '/../');
}

function logRun(?PDO $pdo, ?int $advertiserId, int $new, int $updated, int $deactivated, int $skipped, array $errors, float $start, string $status): void
{
    if (!$pdo) return;
    $time = round(microtime(true) - $start, 2);
    $pdo->prepare("
        INSERT INTO cron_logs (partner_advertiser_id, products_new, products_updated, products_deactivated, products_skipped, errors, execution_time, status)
        VALUES (?,?,?,?,?,?,?,?)
    ")->execute([$advertiserId, $new, $updated, $deactivated, $skipped, $errors ? implode("\n", array_slice($errors, 0, 20)) : null, $time, $status]);
}
