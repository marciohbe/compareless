<?php
/**
 * MrHub Compara — cron/sync_dhgate.php
 * Daily sync from the DHgate DIRECT affiliate programme via the
 * DHgate Open Platform API (dh.dropshipping.item.list).
 *
 * Context: Awin rejected DHgate (AID 90689) on 2026-12-07; the
 * direct in-house programme (3%-60% commission) was activated
 * the same day. cron/sync_awin.php is untouched and remains the
 * path for any future Awin partners.
 *
 * USAGE ON CPANEL (HostGator) — daily cron job, e.g. 03:30 SGT:
 *   php /home/YOUR_USER/public_html/cron/sync_dhgate.php --token=YOUR_TOKEN
 *
 * OPTIONS:
 *   --token=xxx          Required (CLI and web, same CRON_TOKEN).
 *   --limit=500          Max products imported this run.
 *   --keywords="earbuds" Override DHGATE_SEARCH_KEYWORDS.
 *   --category=105005002 Override DHGATE_DISP_CATEGORY_ID.
 *   --dry-run            Fetch + map + report, write NOTHING.
 *                        Works even before the DB is configured
 *                        (falls back to a slug-only category map).
 *   --file=path.json     Map a local JSON file instead of calling
 *                        the API (testing — tools/sample_dhgate.json;
 *                        accepts {"itemList":[...]}, a bare array,
 *                        or JSONL with one item per line).
 * Web equivalents: ?token=...&dry=1&limit=10&keywords=...&category=...
 *
 * Products land in the SAME products table as the Awin sync,
 * under the existing DHgate partner row, with awin_product_id
 * namespaced as "DHG-{itemCode}", per-deal SEO from
 * buildDealSeo(), the 85% unrealistic-discount cap, price
 * history on change, 15-day deactivation and sitemap regen —
 * identical rules to cron/sync_awin.php.
 *
 * Protection: CLI only, or web with ?token=CRON_TOKEN.
 * .htaccess blocks /cron/ from the web; the token check here is
 * the second layer. Never expose this file to Google.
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

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/dhgate_api.php';
require_once __DIR__ . '/../includes/sitemap.php';

function dhgateCronLog(string $msg): void
{
    $ts = date('Y-m-d H:i:s');
    if (PHP_SAPI === 'cli') {
        fwrite(STDOUT, "[{$ts}] {$msg}\n");
    } else {
        echo esc("[{$ts}] {$msg}") . "<br>\n";
    }
}

if (!$isCli) {
    $token = $_GET['token'] ?? '';
    if (!hash_equals((string) CRON_TOKEN, (string) $token) || CRON_TOKEN === 'REPLACE_WITH_A_LONG_RANDOM_TOKEN') {
        http_response_code(403);
        exit('Access denied.');
    }
    $opts = [
        'limit'    => $_GET['limit'] ?? null,
        'keywords' => $_GET['keywords'] ?? null,
        'category' => $_GET['category'] ?? null,
        'dry-run'  => isset($_GET['dry-run']) || isset($_GET['dry']),
        'file'     => $_GET['file'] ?? null,
    ];
} else {
    $opts = getopt('', ['token:', 'limit::', 'keywords::', 'category::', 'dry-run', 'file::']);
    $token = $opts['token'] ?? '';
    if (!hash_equals((string) CRON_TOKEN, (string) $token)) {
        fwrite(STDERR, "Invalid token. Use --token=YOUR_TOKEN\n");
        exit(1);
    }
}

$dryRun = !empty($opts['dry-run']);
$limit = max(1, (int) ($opts['limit'] ?? DHGATE_MAX_PRODUCTS_PER_RUN));
$keywords = isset($opts['keywords']) && $opts['keywords'] !== false
    ? (string) $opts['keywords'] : (string) DHGATE_SEARCH_KEYWORDS;
$dispCategoryId = isset($opts['category']) && $opts['category'] !== false
    ? (string) $opts['category'] : (string) DHGATE_DISP_CATEGORY_ID;
$localFile = !empty($opts['file']) ? (string) $opts['file'] : null;

if (DHGATE_AFFILIATE_ID === 'YOUR_DHGATE_AFFILIATE_ID_HERE' && DHGATE_LINK_TEMPLATE === '') {
    dhgateCronLog('WARNING: DHGATE_AFFILIATE_ID is still a placeholder — affiliate links will be clean product URLs and sales will NOT be attributed. Fill it in config/config.php.');
}

// --- Database (optional in dry-run / --file test mode) ---
$pdo = null;
try {
    $pdo = getPDO();
} catch (Throwable $e) {
    if (!$dryRun && $localFile === null) {
        $errors[] = 'DB: ' . $e->getMessage();
        dhgateCronLog('ERROR — DB connection failed: ' . $e->getMessage());
        exit(1);
    }
    dhgateCronLog('DB not available (' . $e->getMessage() . ') — continuing in dry-run/test mode with a slug-only category map.');
}

try {
    if ($pdo !== null) {
        $categoryIds = [];
        foreach ($pdo->query("SELECT id, slug FROM categories WHERE active = 1")->fetchAll() as $c) {
            $categoryIds[$c['slug']] = (int) $c['id'];
        }
    } else {
        // Same fake map as tools/test_awin.php — mapping only.
        $categoryIds = [
            'electronics' => 1, 'fashion-apparel' => 2, 'home-living' => 3,
            'beauty-health' => 4, 'computers-networking' => 5, 'toys-hobbies' => 6,
            'bags-jewelry' => 7, 'automotive' => 8,
        ];
    }

    $partnerDbId = $pdo !== null ? ensureDhgatePartner($pdo, $dryRun) : 0;
    $imported = 0;
    $samples = [];

    $onRow = function (array $row) use ($pdo, $categoryIds, $partnerDbId, $dryRun, $limit, &$imported, &$new, &$updated, &$skipped, &$errors, &$samples): void {
        if ($imported >= $limit) {
            return;
        }
        $mapped = mapDhgateItem($row, $categoryIds);
        if (!$mapped['ok']) {
            $skipped++;
            if (count($errors) < 50) {
                $errors[] = '[DHgate direct] skipped ' . ($row['itemCode'] ?? '?') . ': ' . $mapped['reason'];
            }
            return;
        }
        $p = $mapped['product'];
        $imported++;
        if (count($samples) < 5) {
            $samples[] = $p;
        }
        if ($dryRun || $pdo === null) {
            $new++; // count as "would import"
            return;
        }
        $r = upsertDhgateProduct($pdo, $p, $partnerDbId);
        if ($r === 'new') $new++;
        elseif ($r === 'updated') $updated++;
    };

    dhgateCronLog('DHgate direct sync starting'
        . ($keywords !== '' ? " keywords=\"{$keywords}\"" : '')
        . ($dispCategoryId !== '' ? " dispCategoryId={$dispCategoryId}" : '')
        . " limit={$limit}" . ($dryRun ? ' [DRY RUN]' : '') . '.');

    if ($localFile !== null) {
        $rows = readDhgateLocalFile($localFile);
        foreach ($rows as $row) {
            $onRow($row);
            if ($imported >= $limit) break;
        }
        dhgateCronLog("Imported {$imported} from local file {$localFile} (" . count($rows) . ' rows read).');
    } else {
        if (!dhgateCredentialsConfigured()) {
            throw new RuntimeException(
                'DHgate credentials are placeholders. Fill DHGATE_APP_KEY, '
                . 'DHGATE_APP_SECRET, DHGATE_REFRESH_TOKEN and DHGATE_AFFILIATE_ID '
                . 'in config/config.php (see docs/DHGATE-DIRECT-API.md), '
                . 'or test offline with --file=tools/sample_dhgate.json --dry-run.'
            );
        }
        $seen = fetchDhgateItems($keywords, $dispCategoryId, $limit, $onRow);
        dhgateCronLog("API returned {$seen} rows, {$imported} imported, {$skipped} skipped.");
    }

    foreach ($samples as $p) {
        dhgateCronLog('  sample [' . $p['category_slug'] . '] ' . $p['title']
            . ' — ' . formatPriceUSD($p['price_usd'])
            . ($p['original_price_usd'] ? ' (was ' . formatPriceUSD($p['original_price_usd']) . ', -' . $p['discount_pct'] . '%)' : '')
            . ' — ' . $p['affiliate_link']);
    }

    if (!$dryRun && $pdo !== null) {
        $deactivated = deactivateStaleDhgate($pdo, $partnerDbId);
        generateDhgateSitemap($pdo);
    }
} catch (Throwable $e) {
    $errors[] = 'General: ' . $e->getMessage();
    dhgateCronLog('ERROR — ' . $e->getMessage());
}

$status = empty($errors) ? 'success' : (($new + $updated) > 0 ? 'partial' : 'error');
if ($pdo !== null && !$dryRun) {
    logDhgateRun($pdo, $new, $updated, $deactivated, $skipped, $errors, $start, $status);
}
dhgateCronLog("Done: new={$new} updated={$updated} deactivated={$deactivated} skipped={$skipped} errors=" . count($errors)
    . ' time=' . round(microtime(true) - $start, 2) . 's'
    . ($dryRun ? ' [DRY RUN — nothing written]' : ''));
if ($errors !== []) {
    foreach (array_slice($errors, 0, 20) as $err) {
        dhgateCronLog('  ' . $err);
    }
}

// ============================================================
// Functions
// ============================================================

/**
 * Read a local test file: {"itemList":[...]}, a bare JSON array,
 * or JSONL (one item object per line).
 *
 * @return array<int, array>
 */
function readDhgateLocalFile(string $path): array
{
    if (!is_readable($path)) {
        throw new RuntimeException("Local file not readable: {$path}");
    }
    $raw = trim((string) file_get_contents($path));
    $decoded = json_decode($raw, true);
    if (is_array($decoded)) {
        $items = extractDhgateItems($decoded);
        if ($items !== []) {
            return $items;
        }
        // Bare array of rows.
        return array_values(array_filter($decoded, 'is_array'));
    }
    $rows = [];
    foreach (preg_split('/\r?\n/', $raw) ?: [] as $line) {
        $line = trim($line);
        if ($line === '') continue;
        $row = json_decode($line, true);
        if (is_array($row)) {
            $rows[] = $row;
        }
    }
    if ($rows === []) {
        throw new RuntimeException("Local file has no readable DHgate rows: {$path}");
    }
    return $rows;
}

/**
 * Ensure the DHgate partner row exists (reuses the seeded row,
 * awin_advertiser_id 90689, so existing deal URLs/partner page
 * keep working) and refresh its commission note to the direct
 * programme terms.
 */
function ensureDhgatePartner(PDO $pdo, bool $dryRun): int
{
    $note = '3%-60% commission (DHgate direct programme)';
    $st = $pdo->prepare("SELECT id FROM partners WHERE slug = 'dhgate' LIMIT 1");
    $st->execute();
    $ex = $st->fetch();
    if ($ex) {
        if (!$dryRun) {
            $pdo->prepare("UPDATE partners SET name = 'DHgate', locale = 'en_SG', commission_note = ?, active = 1 WHERE id = ?")
                ->execute([$note, (int) $ex['id']]);
        }
        return (int) $ex['id'];
    }
    if ($dryRun) {
        return 0;
    }
    $pdo->prepare("INSERT INTO partners (awin_advertiser_id, name, slug, locale, commission_note, active) VALUES (90689,'DHgate','dhgate','en_SG',?,1)")
        ->execute([$note]);
    return (int) $pdo->lastInsertId();
}

/**
 * Upsert one mapped DHgate product. Same table, same SEO rules
 * and price-history behaviour as upsertProduct() in sync_awin.php.
 */
function upsertDhgateProduct(PDO $pdo, array $p, int $partnerDbId): string
{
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
    if (abs((float) $ex['price_usd'] - $p['price_usd']) > 0.009) {
        $pdo->prepare("INSERT INTO price_history (product_id, price) VALUES (?,?)")
            ->execute([$pid, $p['price_usd']]);
    }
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

function deactivateStaleDhgate(PDO $pdo, int $partnerDbId): int
{
    $st = $pdo->prepare("
        UPDATE products SET active = 0
        WHERE active = 1 AND partner_id = ?
          AND (last_checked IS NULL OR last_checked < DATE_SUB(NOW(), INTERVAL ? DAY))
    ");
    $st->execute([$partnerDbId, INACTIVE_DAYS]);
    return $st->rowCount();
}

function generateDhgateSitemap(PDO $pdo): void
{
    writeSitemapFiles($pdo, __DIR__ . '/../');
}

function logDhgateRun(PDO $pdo, int $new, int $updated, int $deactivated, int $skipped, array $errors, float $start, string $status): void
{
    $time = round(microtime(true) - $start, 2);
    // partner_advertiser_id 90689 identifies the DHgate partner
    // row in cron_logs (same ID the Awin sync used for DHgate).
    $pdo->prepare("
        INSERT INTO cron_logs (partner_advertiser_id, products_new, products_updated, products_deactivated, products_skipped, errors, execution_time, status)
        VALUES (90689,?,?,?,?,?,?,?)
    ")->execute([$new, $updated, $deactivated, $skipped, $errors ? implode("\n", array_slice($errors, 0, 20)) : null, $time, $status]);
}
