<?php
/**
 * MrHub Compara — includes/dhgate_xml_feed.php
 * Memory-efficient streaming importer for DHgate's 7 XML affiliate feeds
 * (Tiers A..G) using cURL -> temp file -> XMLReader + per-node
 * SimpleXMLElement -> batched PDO INSERT ... ON DUPLICATE KEY UPDATE.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/seo.php';
require_once __DIR__ . '/awin_api.php';
require_once __DIR__ . '/dhgate_api.php';

/**
 * Ensure the PDO connection is alive after long cURL downloads (prevents
 * "2006 MySQL server has gone away" on shared-hosting wait_timeout).
 */
function ensurePdoAlive(PDO &$pdo): PDO
{
    try {
        $pdo->query('SELECT 1');
        return $pdo;
    } catch (Throwable $e) {
        $pdo = getPDO(true);
        return $pdo;
    }
}

/**
 * Download an XML feed URL directly to a temporary file via cURL.
 * Streams to disk (zero RAM buffering), follows redirects, and
 * enforces connection/transfer timeouts.
 *
 * @throws RuntimeException on cURL, HTTP, or filesystem failure
 */
function downloadDhgateXmlFeed(string $url, ?string $tempDir = null, ?int $timeout = null, ?callable $onProgress = null): string
{
    $dir = $tempDir ?: sys_get_temp_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
        throw new RuntimeException("Temp directory not writable: {$dir}");
    }

    $tmpPath = tempnam($dir, 'dhg_xml_');
    if ($tmpPath === false) {
        throw new RuntimeException("Could not create temp file in {$dir}");
    }

    $xmlPath = $tmpPath . '.xml';
    if (!@rename($tmpPath, $xmlPath)) {
        $xmlPath = $tmpPath;
    }

    $fp = fopen($xmlPath, 'wb');
    if ($fp === false) {
        @unlink($xmlPath);
        throw new RuntimeException("Could not open temp file for writing: {$xmlPath}");
    }
    fclose($fp);

    $transferTimeout = $timeout ?? (defined('XML_FEED_TIMEOUT') ? (int) XML_FEED_TIMEOUT : 3600);
    $connectTimeout = defined('CURL_CONNECT_TIMEOUT') ? (int) CURL_CONNECT_TIMEOUT : 20;
    $maxAttempts = 3;
    $lastErr = '';

    for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
        $existingBytes = is_file($xmlPath) ? (int) filesize($xmlPath) : 0;
        $fp = fopen($xmlPath, $existingBytes > 0 ? 'ab' : 'wb');
        if ($fp === false) {
            @unlink($xmlPath);
            throw new RuntimeException("Could not open temp file for writing: {$xmlPath}");
        }

        $ch = curl_init($url);
        $curlOpts = [
            CURLOPT_FILE            => $fp,
            CURLOPT_FOLLOWLOCATION  => true,
            CURLOPT_MAXREDIRS       => 5,
            CURLOPT_CONNECTTIMEOUT  => max(20, $connectTimeout),
            CURLOPT_TIMEOUT         => $transferTimeout,
            CURLOPT_LOW_SPEED_LIMIT => 1024,
            CURLOPT_LOW_SPEED_TIME  => 180,
            CURLOPT_FAILONERROR     => false,
            CURLOPT_ENCODING        => '', // accept gzip/deflate if server supports it
            CURLOPT_USERAGENT       => 'MrHubCompara/2.1 (+https://' . (defined('SITE_DOMAIN') ? SITE_DOMAIN : 'mrhubcompara.com') . ')',
        ];
        if ($existingBytes > 0) {
            $curlOpts[CURLOPT_RESUME_FROM] = $existingBytes;
        }
        if ($onProgress !== null) {
            $curlOpts[CURLOPT_NOPROGRESS] = false;
            $curlOpts[CURLOPT_PROGRESSFUNCTION] = static function ($resource, int $dlTotal, int $dlNow) use ($onProgress, $existingBytes): int {
                $onProgress($existingBytes + $dlNow, $dlTotal > 0 ? $existingBytes + $dlTotal : 0);
                return 0;
            };
        }
        curl_setopt_array($ch, $curlOpts);

        $ok = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        $bytes = (int) curl_getinfo($ch, CURLINFO_SIZE_DOWNLOAD);
        curl_close($ch);
        fclose($fp);

        // If server ignored Range (200 instead of 206) when resuming, restart clean next time.
        if ($existingBytes > 0 && $httpCode === 200) {
            @unlink($xmlPath);
            $lastErr = 'Server ignored the resume range; restarting from byte zero';
            continue;
        }

        if ($ok !== false && $curlErr === '' && $httpCode >= 200 && $httpCode < 300 && is_file($xmlPath) && filesize($xmlPath) > 0) {
            return $xmlPath;
        }

        $lastErr = $curlErr !== '' ? "cURL: {$curlErr}" : "HTTP {$httpCode} (bytes={$bytes})";
        if ($attempt < $maxAttempts) {
            sleep($attempt * 5);
        }
    }

    @unlink($xmlPath);
    throw new RuntimeException("cURL download failed after {$maxAttempts} attempts for {$url}: {$lastErr}");
}

/**
 * Extract fields from a single <entry> (Atom + Google g: namespace) or <item> node.
 */
function parseXmlEntryToRow(SimpleXMLElement $entry): array
{
    $g = $entry->children('http://base.google.com/ns/1.0');

    $pick = static function (string $name) use ($g, $entry): string {
        if (isset($g->{$name})) {
            return trim((string) $g->{$name});
        }
        if (isset($entry->{$name})) {
            return trim((string) $entry->{$name});
        }
        return '';
    };

    return [
        'id'                      => $pick('id'),
        'title'                   => $pick('title'),
        'description'             => $pick('description'),
        'link'                    => $pick('link'),
        'product_type'            => $pick('product_type'),
        'google_product_category' => $pick('google_product_category'),
        'sale_price'              => $pick('sale_price'),
        'price'                   => $pick('price'),
        'image_link'              => $pick('image_link'),
        'availability'            => $pick('availability'),
        'item_group_id'           => $pick('item_group_id'),
        'custom_label_0'          => $pick('custom_label_0'),
        'brand'                   => $pick('brand'),
        'color'                   => $pick('color'),
        'shipping'                => $pick('shipping'),
    ];
}

/**
 * Stream an XML feed file using XMLReader, converting only one <entry>
 * node at a time to SimpleXMLElement to keep RAM usage minimal.
 *
 * @param callable(array $row): bool $onEntry Return false to stop streaming early
 * @return int Number of entry nodes visited
 *
 * @throws RuntimeException if the XML file cannot be opened or has fatal XML errors
 */
function streamDhgateXmlFeed(string $xmlPath, callable $onEntry, ?int $maxEntries = null): int
{
    if (!is_file($xmlPath)) {
        throw new RuntimeException("XML file not found: {$xmlPath}");
    }

    $prevErrors = libxml_use_internal_errors(true);
    libxml_clear_errors();

    $reader = new XMLReader();
    if (!$reader->open($xmlPath, 'UTF-8', LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE)) {
        libxml_use_internal_errors($prevErrors);
        throw new RuntimeException("XMLReader could not open {$xmlPath}");
    }

    $visited = 0;
    try {
        while ($reader->read()) {
            if ($reader->nodeType !== XMLReader::ELEMENT) {
                continue;
            }
            if ($reader->localName !== 'entry' && $reader->localName !== 'item') {
                continue;
            }

            $outerXml = $reader->readOuterXml();
            if ($outerXml === '' || $outerXml === false) {
                throw new RuntimeException('Incomplete XML entry; full feed not confirmed');
            }

            $node = simplexml_load_string($outerXml, SimpleXMLElement::class, LIBXML_NOCDATA | LIBXML_NONET);
            unset($outerXml);

            if ($node === false) {
                throw new RuntimeException('Invalid XML entry; full feed not confirmed');
            }

            $row = parseXmlEntryToRow($node);
            unset($node);

            $visited++;
            $shouldContinue = $onEntry($row);
            unset($row);

            if ($visited % 1000 === 0) {
                gc_collect_cycles();
            }

            if ($shouldContinue === false || ($maxEntries !== null && $visited >= $maxEntries)) {
                break;
            }
        }
        foreach (libxml_get_errors() as $error) {
            if ($error->level >= LIBXML_ERR_ERROR) { throw new RuntimeException('Malformed or truncated XML; missing offers will be preserved'); }
        }
    } finally {
        $reader->close();
        libxml_clear_errors();
        libxml_use_internal_errors($prevErrors);
    }

    return $visited;
}

/**
 * Normalize a raw description string from the XML feed.
 * Discards DHgate placeholders like "none" or "null".
 */
function normalizeXmlDescription(string $raw): ?string
{
    $text = trim(preg_replace('/\s+/', ' ', strip_tags(html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8'))) ?? '');
    if ($text === '') {
        return null;
    }
    if (function_exists('isBoilerplateDescription') && isBoilerplateDescription($text)) {
        return null;
    }
    if (in_array(mb_strtolower($text, 'UTF-8'), ['none', 'null', 'n/a', 'na', '-', 'nil'], true)) {
        return null;
    }
    return mb_substr($text, 0, 2000);
}

/**
 * Parse commission percentage from <g:custom_label_0> (e.g., "3%", "15.5%").
 */
function parseCommissionRate(string $raw): ?float
{
    $raw = trim($raw);
    if ($raw === '') {
        return null;
    }
    if (preg_match('/([0-9]+(?:\.[0-9]+)?)/', $raw, $m)) {
        $val = round((float) $m[1], 2);
        return ($val >= 0 && $val <= 100) ? $val : null;
    }
    return null;
}

/**
 * Normalize and validate a single parsed XML row against portal quality & SEO rules.
 *
 * @return array{ok: bool, reason?: string, out_of_stock_id?: string, product?: array}
 */
function mapDhgateXmlEntry(array $row, array $tierConfig, array $categoryIds, array $overrides = []): array
{
    $dhgateId = trim((string) ($row['id'] ?? ''));
    if ($dhgateId === '') {
        return ['ok' => false, 'reason' => 'missing g:id'];
    }
    $dhgateId = mb_substr($dhgateId, 0, 64);

    $availabilityRaw = strtolower(trim((string) ($row['availability'] ?? 'in stock')));
    if (in_array($availabilityRaw, ['out of stock', 'out_of_stock', 'discontinued', 'unavailable'], true)) {
        return ['ok' => false, 'out_of_stock_id' => $dhgateId, 'reason' => 'out of stock in feed'];
    }

    $rawTitle = (string) ($row['title'] ?? '');
    $title = cleanTitle($rawTitle);
    if ($title === '') {
        return ['ok' => false, 'reason' => 'missing g:title'];
    }
    if (isBlacklisted($rawTitle) || isBlacklisted($title)) {
        return ['ok' => false, 'reason' => 'blacklisted (counterfeit/replica keywords)'];
    }

    $imageUrl = validateImageUrl((string) ($row['image_link'] ?? ''));
    if ($imageUrl === null) {
        return ['ok' => false, 'reason' => 'invalid or missing g:image_link'];
    }

    $rawLink = trim((string) ($row['link'] ?? ''));
    if ($rawLink === '' || filter_var($rawLink, FILTER_VALIDATE_URL) === false) {
        return ['ok' => false, 'reason' => 'invalid or missing g:link'];
    }
    $productUrl = dhgateCanonicalProductUrl($rawLink);

    $salePrice = parseFeedPrice($row['sale_price'] ?? null);
    $listPrice = parseFeedPrice($row['price'] ?? null);
    $price = $salePrice ?? $listPrice;
    $original = ($salePrice !== null && $listPrice !== null && $listPrice > $salePrice) ? $listPrice : null;

    if ($price === null || $price < 0.50 || $price > 50000) {
        return ['ok' => false, 'reason' => 'invalid or outlier price'];
    }
    $price = round($price, 2);
    if ($original !== null) {
        $original = round($original, 2);
        if ($original <= $price) {
            $original = null;
        }
    }

    $discount = calculateDiscount($price, $original);
    if ($discount !== null && $discount > MAX_DISCOUNT_PCT) {
        return ['ok' => false, 'reason' => "discount {$discount}% exceeds max " . MAX_DISCOUNT_PCT . '%'];
    }

    $categorySlug = mapFeedCategory(
        (string) ($row['google_product_category'] ?? ''),
        (string) ($row['product_type'] ?? ''),
        $title
    );
    $categoryId = $categoryIds[$categorySlug] ?? $categoryIds['electronics'] ?? null;
    if ($categoryId === null) {
        return ['ok' => false, 'reason' => "unknown category '{$categorySlug}'"];
    }

    $itemCode = trim((string) ($row['item_group_id'] ?? '')) ?: $dhgateId;
    $affiliateLink = buildDhgateAffiliateLink(['itemCode' => $itemCode, 'id' => $dhgateId], $productUrl, $overrides);

    $brand = mb_substr(trim((string) ($row['brand'] ?? '')), 0, 150) ?: null;
    $description = normalizeXmlDescription((string) ($row['description'] ?? ''));
    $specs = array_filter([
        'item_code'               => $itemCode,
        'product_type'            => trim((string) ($row['product_type'] ?? '')),
        'google_product_category' => trim((string) ($row['google_product_category'] ?? '')),
        'color'                   => trim((string) ($row['color'] ?? '')),
        'commission_tier'         => (string) ($tierConfig['tier'] ?? ''),
    ], static fn($v) => $v !== '');

    $seoInput = [
        'title'         => $title,
        'price_usd'     => $price,
        'discount_pct'  => $discount,
        'brand'         => $brand,
        'partner_name'  => 'DHgate',
        'category_name' => humanizeSlug($categorySlug),
        'category_slug' => $categorySlug,
        'description'   => $description,
        'specs'         => $specs,
    ];
    $seo = buildDealSeo($seoInput);
    $slug = buildProductSlug($seo['clean_title'], $dhgateId);
    $commissionRate = parseCommissionRate((string) ($row['custom_label_0'] ?? ''));

    return [
        'ok'      => true,
        'product' => [
            'dhgate_id'          => $dhgateId,
            'awin_product_id'    => mb_substr('DHG-' . $dhgateId, 0, 100),
            'category_id'        => (int) $categoryId,
            'category_slug'      => $categorySlug,
            'title'              => $title,
            'slug'               => $slug,
            'clean_title'        => $seo['clean_title'],
            'h1'                 => $seo['h1'],
            'seo_title'          => $seo['seo_title'],
            'seo_description'    => $seo['seo_description'],
            'seo_keywords'       => $seo['seo_keywords'],
            'price_usd'          => $price,
            'original_price_usd' => $original,
            'discount_pct'       => $discount,
            'commission_tier'    => (string) ($tierConfig['tier'] ?? 'A'),
            'priority_weight'    => (int) ($tierConfig['weight'] ?? 1),
            'commission_rate'    => $commissionRate,
            'brand'              => $brand,
            'image_url'          => $imageUrl,
            'affiliate_link'     => mb_substr($affiliateLink, 0, 1000),
            'product_url'        => mb_substr($productUrl, 0, 1000),
            'availability'       => 'in_stock',
            'description'        => $description,
            'specs'              => $specs,
            'status'             => 'active',
        ],
    ];
}

/**
 * Batch upsert up to 500 normalized products inside a single PDO transaction
 * using INSERT ... ON DUPLICATE KEY UPDATE on `dhgate_id`, and append
 * price_history entries for newly inserted or price-changed products.
 *
 * @param array<int, array> $batch
 * @return array{new: int, updated: int}
 */
function upsertDhgateBatch(PDO $pdo, array $batch, int $partnerDbId, string $syncTimestamp): array
{
    if ($batch === []) {
        return ['new' => 0, 'updated' => 0];
    }

    // Deduplicate within the batch by dhgate_id (last wins)
    $deduped = [];
    foreach ($batch as $item) {
        $deduped[$item['dhgate_id']] = $item;
    }
    $items = array_values($deduped);
    $dhgateIds = array_column($items, 'dhgate_id');

    $pdo->beginTransaction();
    try {
        // 1. Fetch existing rows for accurate new/updated counts & price_history diffing
        $placeholders = implode(',', array_fill(0, count($dhgateIds), '?'));
        $stExisting = $pdo->prepare("SELECT id, dhgate_id, price_usd FROM products WHERE dhgate_id IN ({$placeholders})");
        $stExisting->execute($dhgateIds);
        $existingMap = [];
        while ($ex = $stExisting->fetch()) {
            $existingMap[(string) $ex['dhgate_id']] = [
                'id'        => (int) $ex['id'],
                'price_usd' => (float) $ex['price_usd'],
            ];
        }

        // 2. Multi-row INSERT ... ON DUPLICATE KEY UPDATE
        // Note: `slug` is intentionally NOT overwritten on update to preserve SEO URL stability.
        // Note: `affiliate_link` is NEVER overwritten for products that already have a verified
        // official DHgate link in `affiliate_verified_products` (protects monetization attribution).
        $rowTemplate = '(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,1,\'active\',?)';
        $valuesSql = implode(',', array_fill(0, count($items), $rowTemplate));

        $sql = "
            INSERT INTO products (
                awin_product_id, dhgate_id, partner_id, category_id, category_slug,
                title, slug, clean_title, h1, seo_title, seo_description, seo_keywords,
                price_usd, original_price_usd, discount_pct,
                commission_tier, priority_weight, commission_rate,
                brand, image_url, affiliate_link, product_url, availability,
                description, specs, active, status, last_checked
            ) VALUES {$valuesSql}
            ON DUPLICATE KEY UPDATE
                category_id        = VALUES(category_id),
                category_slug      = VALUES(category_slug),
                title              = VALUES(title),
                clean_title        = VALUES(clean_title),
                h1                 = VALUES(h1),
                seo_title          = VALUES(seo_title),
                seo_description    = VALUES(seo_description),
                seo_keywords       = VALUES(seo_keywords),
                price_usd          = VALUES(price_usd),
                original_price_usd = VALUES(original_price_usd),
                discount_pct       = VALUES(discount_pct),
                commission_tier    = VALUES(commission_tier),
                priority_weight    = VALUES(priority_weight),
                commission_rate    = VALUES(commission_rate),
                brand              = VALUES(brand),
                image_url          = VALUES(image_url),
                affiliate_link     = IF(EXISTS(SELECT 1 FROM affiliate_verified_products avp WHERE avp.product_id = products.id), products.affiliate_link, VALUES(affiliate_link)),
                product_url        = VALUES(product_url),
                availability       = VALUES(availability),
                description        = VALUES(description),
                specs              = VALUES(specs),
                active             = 1,
                status             = 'active',
                last_checked       = VALUES(last_checked)
        ";

        $params = [];
        $newCount = 0;
        $updatedCount = 0;
        $newIdsToRecord = [];
        $changedHistoryRows = [];

        foreach ($items as $p) {
            $dhgateId = $p['dhgate_id'];
            if (isset($existingMap[$dhgateId])) {
                $updatedCount++;
                if (abs($existingMap[$dhgateId]['price_usd'] - (float) $p['price_usd']) > 0.009) {
                    $changedHistoryRows[] = [$existingMap[$dhgateId]['id'], $p['price_usd']];
                }
            } else {
                $newCount++;
                $newIdsToRecord[$dhgateId] = $p['price_usd'];
            }

            $params[] = $p['awin_product_id'];
            $params[] = $dhgateId;
            $params[] = $partnerDbId;
            $params[] = $p['category_id'];
            $params[] = $p['category_slug'];
            $params[] = $p['title'];
            $params[] = $p['slug'];
            $params[] = $p['clean_title'];
            $params[] = $p['h1'];
            $params[] = $p['seo_title'];
            $params[] = $p['seo_description'];
            $params[] = $p['seo_keywords'];
            $params[] = $p['price_usd'];
            $params[] = $p['original_price_usd'];
            $params[] = $p['discount_pct'];
            $params[] = $p['commission_tier'];
            $params[] = $p['priority_weight'];
            $params[] = $p['commission_rate'];
            $params[] = $p['brand'];
            $params[] = $p['image_url'];
            $params[] = $p['affiliate_link'];
            $params[] = $p['product_url'];
            $params[] = $p['availability'];
            $params[] = $p['description'];
            $params[] = json_encode($p['specs'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $params[] = $syncTimestamp;
        }

        $stUpsert = $pdo->prepare($sql);
        $stUpsert->execute($params);

        // 3. Look up inserted IDs for brand-new products so we seed price_history
        if ($newIdsToRecord !== []) {
            $newKeys = array_keys($newIdsToRecord);
            $newPlaceholders = implode(',', array_fill(0, count($newKeys), '?'));
            $stNew = $pdo->prepare("SELECT id, dhgate_id FROM products WHERE dhgate_id IN ({$newPlaceholders})");
            $stNew->execute($newKeys);
            while ($nr = $stNew->fetch()) {
                $did = (string) $nr['dhgate_id'];
                if (isset($newIdsToRecord[$did])) {
                    $changedHistoryRows[] = [(int) $nr['id'], $newIdsToRecord[$did]];
                }
            }
        }

        // 4. Batch-insert price_history entries
        if ($changedHistoryRows !== []) {
            $histValues = implode(',', array_fill(0, count($changedHistoryRows), '(?,?)'));
            $histParams = [];
            foreach ($changedHistoryRows as $hr) {
                $histParams[] = $hr[0];
                $histParams[] = $hr[1];
            }
            $pdo->prepare("INSERT INTO price_history (product_id, price) VALUES {$histValues}")->execute($histParams);
        }

        // 5. Keep sidecar `product_url_lookup` synchronized when installed (zero error if missing)
        try {
            $allDhIds = array_keys($deduped);
            $phAll = implode(',', array_fill(0, count($allDhIds), '?'));
            $stLut = $pdo->prepare("
                INSERT INTO product_url_lookup (url_hash, product_id, is_active, priority_weight, has_tier)
                SELECT UNHEX(MD5(TRIM(TRAILING '/' FROM SUBSTRING_INDEX(SUBSTRING_INDEX(REPLACE(product_url, 'http://', 'https://'), '?', 1), '#', 1)))),
                       id,
                       IF(active = 1 AND status = 'active', 1, 0),
                       priority_weight,
                       IF(commission_tier IS NOT NULL AND commission_tier <> '', 1, 0)
                FROM products
                WHERE dhgate_id IN ({$phAll}) AND product_url IS NOT NULL AND product_url <> ''
                ON DUPLICATE KEY UPDATE
                    is_active = VALUES(is_active),
                    priority_weight = VALUES(priority_weight),
                    has_tier = VALUES(has_tier)
            ");
            $stLut->execute($allDhIds);
        } catch (Throwable) {
            // Sidecar table not yet installed — safe no-op
        }

        $pdo->commit();
        return ['new' => $newCount, 'updated' => $updatedCount];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Mark products explicitly flagged as out_of_stock in the feed.
 *
 * @param string[] $dhgateIds
 */
function markFeedOutOfStockBatch(PDO $pdo, array $dhgateIds): int
{
    if ($dhgateIds === []) {
        return 0;
    }
    $dhgateIds = array_values(array_unique($dhgateIds));
    $placeholders = implode(',', array_fill(0, count($dhgateIds), '?'));
    $st = $pdo->prepare("
        UPDATE products
        SET status = 'out_of_stock', active = 0, availability = 'out_of_stock'
        WHERE dhgate_id IN ({$placeholders}) AND status != 'out_of_stock'
    ");
    $st->execute($dhgateIds);
    $affected = $st->rowCount();
    if ($affected > 0) {
        try {
            $pdo->prepare("UPDATE affiliate_verified_products avp JOIN products p ON p.id = avp.product_id SET avp.is_active = 0 WHERE p.dhgate_id IN ({$placeholders})")
                ->execute($dhgateIds);
        } catch (Throwable) {
        }
    }
    return $affected;
}

/**
 * Mark products from completed XML tiers that were NOT seen in the latest
 * full synchronization as out_of_stock (avoids mass 404 errors).
 *
 * @param string[] $completedTiers Tiers that finished 100% without --limit or download errors
 */
function markUnseenDhgateOutOfStock(PDO $pdo, string $syncTimestamp, array $completedTiers): int
{
    if ($completedTiers === []) {
        return 0;
    }
    $placeholders = implode(',', array_fill(0, count($completedTiers), '?'));
    $params = array_merge($completedTiers, [$syncTimestamp]);
    // A valid but unexpectedly shortened upstream feed is not proof of mass unavailability.
    $check = $pdo->prepare("SELECT COUNT(*) total, SUM(last_checked IS NULL OR last_checked < ?) missing FROM products WHERE dhgate_id IS NOT NULL AND commission_tier IN ({$placeholders}) AND status='active'");
    $check->execute(array_merge([$syncTimestamp], $completedTiers));
    $coverage = $check->fetch();
    if ((int) ($coverage['missing'] ?? 0) > max(100, (int) floor((int) $coverage['total'] * .05))) {
        throw new RuntimeException('Unseen-product reconciliation stopped: removal exceeds 5% of the completed tiers; explicit stock signals remain authoritative.');
    }
    $st = $pdo->prepare("
        UPDATE products
        SET status = 'out_of_stock', active = 0, availability = 'out_of_stock'
        WHERE dhgate_id IS NOT NULL
          AND commission_tier IN ({$placeholders})
          AND status = 'active'
          AND (last_checked IS NULL OR last_checked < ?)
    ");
    $st->execute($params);
    return $st->rowCount();
}
