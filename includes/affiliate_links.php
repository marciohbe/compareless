<?php
/**
 * MrHub Compara — includes/affiliate_links.php
 * Service layer for DHgate verified affiliate link ingestion,
 * matching against `products`, deduplication, and cache refresh.
 */
declare(strict_types=1);

require_once __DIR__ . '/dhgate_link_parser.php';
require_once __DIR__ . '/job_lock.php';

/** Normalize a DHgate product URL for deterministic exact matching and hashing. */
function normalizeDhgateProductUrl(string $url): string
{
    $url = trim($url);
    if ($url === '') {
        return '';
    }
    $noQuery = explode('?', $url, 2)[0];
    $noFrag = explode('#', $noQuery, 2)[0];
    $noFrag = rtrim($noFrag, '/');
    if (str_starts_with(strtolower($noFrag), 'http://')) {
        $noFrag = 'https://' . substr($noFrag, 7);
    }
    return $noFrag;
}

/** Validate that a URL belongs to an allowed DHgate host and uses http/https. */
function isAllowedDhgateUrl(string $url): bool
{
    $url = trim($url);
    if ($url === '' || strlen($url) > 1000) {
        return false;
    }
    $parts = parse_url($url);
    if (!is_array($parts)) {
        return false;
    }
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    $host = strtolower((string) ($parts['host'] ?? ''));
    if ($scheme !== 'https' && $scheme !== 'http') {
        return false;
    }
    return $host === 'dhgate.com' || str_ends_with($host, '.dhgate.com');
}

/** Generate a RFC 4122 v4 UUID. */
function affiliateUuidV4(): string
{
    $data = random_bytes(16);
    $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
    $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
}

/** Case-insensitive field lookup across flexible DHgate column headers. */
function pickAffiliateRowField(array $row, array $candidates): mixed
{
    static $mapCache = [];
    $keys = array_keys($row);
    $cacheKey = implode('|', $keys);
    if (!isset($mapCache[$cacheKey])) {
        $m = [];
        foreach ($keys as $k) {
            $norm = strtolower(preg_replace('/[\s_-]+/', ' ', trim((string) $k)) ?? '');
            $m[$norm] = $k;
        }
        $mapCache[$cacheKey] = $m;
    }
    $map = $mapCache[$cacheKey];
    foreach ($candidates as $cand) {
        $cNorm = strtolower(preg_replace('/[\s_-]+/', ' ', trim($cand)) ?? '');
        if (isset($map[$cNorm])) {
            return $row[$map[$cNorm]];
        }
    }
    return null;
}

/** Parse a positive USD price from numeric or formatted string (e.g. "$21.56"). */
function parseAffiliatePriceUsd(mixed $raw): ?float
{
    if (is_int($raw) || is_float($raw)) {
        $v = (float) $raw;
        return ($v > 0 && $v < 1000000 && is_finite($v)) ? round($v, 2) : null;
    }
    $s = trim((string) $raw);
    if ($s === '') {
        return null;
    }
    $s = preg_replace('/[^0-9.,-]/', '', $s) ?? '';
    if ($s === '') {
        return null;
    }
    if (str_contains($s, ',') && str_contains($s, '.')) {
        $s = str_replace(',', '', $s);
    } elseif (str_contains($s, ',')) {
        $s = str_replace(',', '.', $s);
    }
    $v = (float) $s;
    return ($v > 0 && $v < 1000000 && is_finite($v)) ? round($v, 2) : null;
}

/**
 * Rebuild logs/catalog_stats_cache.json from `affiliate_verified_products` joined with active `products`.
 * Ultra-fast because it only scans verified rows instead of all 1.69M products.
 */
function refreshVerifiedCatalogStatsCache(PDO $pdo, string $root): array
{
    $cats = [];
    $priceStats = [];
    $total = 0;

    $stmt = $pdo->query("
        SELECT avp.category_id,
               COUNT(*) AS n,
               MIN(CASE WHEN avp.price_usd >= 0.50 AND avp.price_usd <= 10000 THEN avp.price_usd END) AS min_p,
               ROUND(AVG(CASE WHEN avp.price_usd >= 0.50 AND avp.price_usd <= 10000 THEN avp.price_usd END), 2) AS avg_p,
               MAX(CASE WHEN avp.price_usd >= 0.50 AND avp.price_usd <= 10000 THEN avp.price_usd END) AS max_p
        FROM affiliate_verified_products avp
        JOIN products p ON p.id = avp.product_id
        WHERE p.active = 1 AND p.status = 'active'
        GROUP BY avp.category_id
    ");

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $cid = (int) $r['category_id'];
        $cnt = (int) $r['n'];
        $cats[$cid] = $cnt;
        $priceStats[$cid] = [
            'count' => $cnt,
            'min'   => round((float) ($r['min_p'] ?? 0), 2),
            'avg'   => round((float) ($r['avg_p'] ?? 0), 2),
            'max'   => round((float) ($r['max_p'] ?? 0), 2),
        ];
        $total += $cnt;
    }

    $stats = [
        'total'       => $total,
        'categories'  => $cats,
        'price_stats' => $priceStats,
        'ts'          => time(),
        'verified_only' => true,
    ];

    $cacheFile = rtrim($root, '/\\') . '/logs/catalog_stats_cache.json';
    $dir = dirname($cacheFile);
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    if (is_dir($dir) && is_writable($dir)) {
        $tmp = $cacheFile . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (file_put_contents($tmp, json_encode($stats, JSON_UNESCAPED_SLASHES), LOCK_EX) !== false) {
            rename($tmp, $cacheFile);
        } elseif (is_file($tmp)) {
            @unlink($tmp);
        }
    }

    return $stats;
}

/** Ensure storage directories for inbox/processed/failed exist. */
function ensureAffiliateStorageDirs(string $root): array
{
    $base = rtrim($root, '/\\') . '/storage';
    $dirs = [
        'inbox'     => $base . '/affiliate_inbox',
        'processed' => $base . '/affiliate_processed',
        'failed'    => $base . '/affiliate_failed',
    ];
    foreach ($dirs as $d) {
        if (!is_dir($d) && !mkdir($d, 0755, true) && !is_dir($d)) {
            throw new RuntimeException('Cannot create storage directory: ' . basename($d));
        }
    }
    return $dirs;
}

/**
 * Enqueue an existing file on disk into `affiliate_link_jobs`.
 */
function enqueueAffiliateLinkJob(
    PDO $pdo,
    string $storedPath,
    string $storedFilename,
    ?string $originalFilename,
    bool $rebuildSitemap = false,
    ?string $detectedFormat = null
): string {
    $jobId = affiliateUuidV4();
    $size = is_file($storedPath) ? (int) filesize($storedPath) : 0;
    $st = $pdo->prepare("
        INSERT INTO affiliate_link_jobs
            (job_id, status, filename, original_filename, storage_path, detected_format, file_size, rebuild_sitemap)
        VALUES
            (:job_id, 'queued', :filename, :original_filename, :storage_path, :detected_format, :file_size, :rebuild_sitemap)
    ");
    $st->execute([
        ':job_id'            => $jobId,
        ':filename'          => $storedFilename,
        ':original_filename' => $originalFilename !== null ? mb_substr($originalFilename, 0, 255) : null,
        ':storage_path'      => $storedPath,
        ':detected_format'   => $detectedFormat,
        ':file_size'         => $size,
        ':rebuild_sitemap'   => $rebuildSitemap ? 1 : 0,
    ]);
    return $jobId;
}

/**
 * Process a single queued affiliate link job end-to-end.
 *
 * @return array<string, mixed> Final job summary.
 */
function processAffiliateLinkJob(PDO $pdo, array $job, string $root, bool $forceRebuildSitemap = false): array
{
    $jobId = (string) $job['job_id'];
    $filePath = (string) $job['storage_path'];
    $dirs = ensureAffiliateStorageDirs($root);

    $pdo->prepare("UPDATE affiliate_link_jobs SET status = 'processing', started_at = NOW(), error_message = NULL WHERE job_id = ?")
        ->execute([$jobId]);

    $counters = [
        'total_rows'         => 0,
        'valid_rows'         => 0,
        'matched_urls'       => 0,
        'new_verified'       => 0,
        'updated_products'   => 0,
        'duplicates_skipped' => 0,
        'missing_urls'       => 0,
        'price_updated'      => 0,
        'image_updated'      => 0,
        'error_count'        => 0,
    ];
    $unmatchedSample = [];

    try {
        $parsed = parseDhgateAffiliateFile($filePath);
        $detectedFormat = $parsed['format'];
        $rows = $parsed['rows'];
        $counters['total_rows'] = count($rows);

        // Deduplicate input rows by normalized Original Link (last valid occurrence wins)
        $entriesByUrl = [];
        foreach ($rows as $row) {
            $origRaw = trim((string) (pickAffiliateRowField($row, ['Original Link', 'original_url', 'original link', 'url']) ?? ''));
            $longRaw = trim((string) (pickAffiliateRowField($row, ['Promotion Long Link', 'promo_long_link', 'affiliate_link', 'long link']) ?? ''));
            $shortRaw = trim((string) (pickAffiliateRowField($row, ['Promotion Short Link', 'promo_short_link', 'short_link', 'short link']) ?? ''));
            $imgRaw = trim((string) (pickAffiliateRowField($row, ['Main Image', 'image_url', 'image']) ?? ''));
            $priceRaw = pickAffiliateRowField($row, ['price', 'price_usd', 'Price']);

            $origNorm = normalizeDhgateProductUrl($origRaw);
            if (!isAllowedDhgateUrl($origNorm) || !isAllowedDhgateUrl($longRaw)) {
                $counters['error_count']++;
                continue;
            }
            if ($shortRaw !== '' && !isAllowedDhgateUrl($shortRaw)) {
                $shortRaw = '';
            }
            if ($imgRaw !== '' && !isAllowedDhgateUrl($imgRaw)) {
                $imgRaw = '';
            }
            $priceUsd = parseAffiliatePriceUsd($priceRaw);

            $entriesByUrl[$origNorm] = [
                'orig'  => $origNorm,
                'long'  => $longRaw,
                'short' => $shortRaw !== '' ? $shortRaw : null,
                'image' => $imgRaw !== '' ? $imgRaw : null,
                'price' => $priceUsd,
            ];
        }

        $counters['valid_rows'] = count($entriesByUrl);
        if ($entriesByUrl === []) {
            throw new RuntimeException('No valid DHgate affiliate rows found in uploaded file.');
        }

        // Update format & row counts early for visibility in GET status
        $pdo->prepare("UPDATE affiliate_link_jobs SET detected_format = ?, total_rows = ?, valid_rows = ?, error_count = ? WHERE job_id = ?")
            ->execute([$detectedFormat, $counters['total_rows'], $counters['valid_rows'], $counters['error_count'], $jobId]);

        // Feature-detect sidecar URL hash lookup table and extra AVP columns
        $useUrlLookup = false;
        try {
            $hasLutRow = $pdo->query("SELECT 1 FROM product_url_lookup LIMIT 1")->fetchColumn();
            $useUrlLookup = ($hasLutRow !== false);
        } catch (Throwable) {
            $useUrlLookup = false;
        }
        $hasAvpExtra = false;
        try {
            $extraCnt = (int) $pdo->query("
                SELECT COUNT(*) FROM information_schema.columns
                WHERE table_schema = DATABASE()
                  AND table_name = 'affiliate_verified_products'
                  AND column_name IN ('dhgate_id', 'brand', 'is_active')
            ")->fetchColumn();
            $hasAvpExtra = ($extraCnt === 3);
        } catch (Throwable) {
            $hasAvpExtra = false;
        }

        // Match against `products` in chunks of 250 (O(log n) via product_url_lookup when available)
        $allUrls = array_keys($entriesByUrl);
        $urlChunks = array_chunk($allUrls, 250);
        $touchedCatIds = [];
        $touchedProductSlugs = [];

        $stCheckExisting = $pdo->prepare("SELECT product_id FROM affiliate_verified_products WHERE url_hash = UNHEX(MD5(?)) LIMIT 1");
        if ($hasAvpExtra) {
            $stUpsertAvp = $pdo->prepare("
                INSERT INTO affiliate_verified_products
                    (product_id, url_hash, original_url, affiliate_link, affiliate_short_link,
                     price_usd, discount_pct, priority_weight, rating, sales,
                     category_id, partner_id, title, dhgate_id, brand, is_active, source_job_id, verified_at)
                VALUES
                    (:product_id, UNHEX(MD5(:original_url)), :orig_store, :affiliate_link, :affiliate_short_link,
                     :price_usd, :discount_pct, :priority_weight, :rating, :sales,
                     :category_id, :partner_id, :title, :dhgate_id, :brand, :is_active, :source_job_id, NOW())
                ON DUPLICATE KEY UPDATE
                    product_id = VALUES(product_id),
                    original_url = VALUES(original_url),
                    affiliate_link = VALUES(affiliate_link),
                    affiliate_short_link = VALUES(affiliate_short_link),
                    price_usd = VALUES(price_usd),
                    discount_pct = VALUES(discount_pct),
                    priority_weight = VALUES(priority_weight),
                    rating = VALUES(rating),
                    sales = VALUES(sales),
                    category_id = VALUES(category_id),
                    partner_id = VALUES(partner_id),
                    title = VALUES(title),
                    dhgate_id = VALUES(dhgate_id),
                    brand = VALUES(brand),
                    is_active = VALUES(is_active),
                    source_job_id = VALUES(source_job_id),
                    verified_at = NOW()
            ");
        } else {
            $stUpsertAvp = $pdo->prepare("
                INSERT INTO affiliate_verified_products
                    (product_id, url_hash, original_url, affiliate_link, affiliate_short_link,
                     price_usd, discount_pct, priority_weight, rating, sales,
                     category_id, partner_id, title, source_job_id, verified_at)
                VALUES
                    (:product_id, UNHEX(MD5(:original_url)), :orig_store, :affiliate_link, :affiliate_short_link,
                     :price_usd, :discount_pct, :priority_weight, :rating, :sales,
                     :category_id, :partner_id, :title, :source_job_id, NOW())
                ON DUPLICATE KEY UPDATE
                    product_id = VALUES(product_id),
                    original_url = VALUES(original_url),
                    affiliate_link = VALUES(affiliate_link),
                    affiliate_short_link = VALUES(affiliate_short_link),
                    price_usd = VALUES(price_usd),
                    discount_pct = VALUES(discount_pct),
                    priority_weight = VALUES(priority_weight),
                    rating = VALUES(rating),
                    sales = VALUES(sales),
                    category_id = VALUES(category_id),
                    partner_id = VALUES(partner_id),
                    title = VALUES(title),
                    source_job_id = VALUES(source_job_id),
                    verified_at = NOW()
            ");
        }
        $stUpdateProduct = $pdo->prepare("
            UPDATE products
            SET affiliate_link = :affiliate_link,
                price_usd = :price_usd,
                image_url = CASE WHEN (image_url IS NULL OR image_url = '') AND :img_new <> '' THEN :img_val ELSE image_url END,
                last_checked = NOW()
            WHERE id = :id
        ");

        foreach ($urlChunks as $chunk) {
            if ($useUrlLookup) {
                $hashPlaceholders = implode(',', array_fill(0, count($chunk), 'UNHEX(MD5(?))'));
                $sql = "
                    SELECT p.id, p.slug, p.product_url, p.category_id, p.partner_id, p.title, p.dhgate_id, p.brand,
                           p.price_usd, p.discount_pct, p.priority_weight, p.commission_tier, p.rating, p.sales,
                           p.image_url, p.active, p.status
                    FROM product_url_lookup lut
                    JOIN products p ON p.id = lut.product_id
                    WHERE lut.url_hash IN ({$hashPlaceholders})
                ";
                $st = $pdo->prepare($sql);
                $st->execute($chunk);
                $foundRows = $st->fetchAll(PDO::FETCH_ASSOC);
            } else {
                // Legacy fallback before backfill completes
                $lookupUrls = $chunk;
                foreach ($chunk as $u) {
                    if (str_starts_with($u, 'https://')) {
                        $lookupUrls[] = 'http://' . substr($u, 8);
                    }
                }
                $lookupUrls = array_values(array_unique($lookupUrls));
                $ph = implode(',', array_fill(0, count($lookupUrls), '?'));

                $sql = "
                    SELECT id, slug, product_url, category_id, partner_id, title, dhgate_id, brand,
                           price_usd, discount_pct, priority_weight, commission_tier, rating, sales,
                           image_url, active, status
                    FROM products
                    WHERE product_url IN ({$ph})
                ";
                $st = $pdo->prepare($sql);
                $st->execute($lookupUrls);
                $foundRows = $st->fetchAll(PDO::FETCH_ASSOC);
            }

            // Group matched DB rows by normalized URL
            $grouped = [];
            foreach ($foundRows as $pr) {
                $norm = normalizeDhgateProductUrl((string) ($pr['product_url'] ?? ''));
                if ($norm !== '') {
                    $grouped[$norm][] = $pr;
                }
            }

            $pdo->beginTransaction();
            try {
                foreach ($chunk as $origNorm) {
                    if (!isset($grouped[$origNorm])) {
                        $counters['missing_urls']++;
                        if (count($unmatchedSample) < 50) {
                            $unmatchedSample[] = $origNorm;
                        }
                        continue;
                    }

                    $candidates = $grouped[$origNorm];
                    $counters['matched_urls']++;
                    if (count($candidates) > 1) {
                        $counters['duplicates_skipped'] += (count($candidates) - 1);
                    }

                    // Pick 1 winner per URL:
                    // active first -> highest priority_weight -> has commission_tier -> highest id
                    usort($candidates, static function (array $a, array $b): int {
                        $aAct = ((int) $a['active'] === 1 && ($a['status'] ?? '') === 'active') ? 1 : 0;
                        $bAct = ((int) $b['active'] === 1 && ($b['status'] ?? '') === 'active') ? 1 : 0;
                        if ($aAct !== $bAct) { return $bAct <=> $aAct; }
                        $pw = ((int) $b['priority_weight']) <=> ((int) $a['priority_weight']);
                        if ($pw !== 0) { return $pw; }
                        $aTier = !empty($a['commission_tier']) ? 1 : 0;
                        $bTier = !empty($b['commission_tier']) ? 1 : 0;
                        if ($aTier !== $bTier) { return $bTier <=> $aTier; }
                        return ((int) $b['id']) <=> ((int) $a['id']);
                    });

                    $winner = $candidates[0];
                    $entry = $entriesByUrl[$origNorm];
                    $productId = (int) $winner['id'];

                    $oldPrice = (float) $winner['price_usd'];
                    $newPrice = ($entry['price'] !== null && $entry['price'] > 0) ? (float) $entry['price'] : $oldPrice;
                    if ($entry['price'] !== null && abs($newPrice - $oldPrice) > 0.01) {
                        $counters['price_updated']++;
                    }

                    $oldImg = trim((string) ($winner['image_url'] ?? ''));
                    $fillImg = ($oldImg === '' && $entry['image'] !== null) ? $entry['image'] : '';
                    if ($fillImg !== '') {
                        $counters['image_updated']++;
                    }

                    $stCheckExisting->execute([$origNorm]);
                    $alreadyExists = $stCheckExisting->fetchColumn() !== false;

                    $avpParams = [
                        ':product_id'           => $productId,
                        ':original_url'         => $origNorm,
                        ':orig_store'           => $origNorm,
                        ':affiliate_link'       => $entry['long'],
                        ':affiliate_short_link' => $entry['short'],
                        ':price_usd'            => $newPrice,
                        ':discount_pct'         => $winner['discount_pct'] !== null ? (int) $winner['discount_pct'] : null,
                        ':priority_weight'      => (int) $winner['priority_weight'],
                        ':rating'               => $winner['rating'] !== null ? (float) $winner['rating'] : null,
                        ':sales'                => $winner['sales'] !== null ? (int) $winner['sales'] : null,
                        ':category_id'          => (int) $winner['category_id'],
                        ':partner_id'           => (int) $winner['partner_id'],
                        ':title'                => mb_substr((string) ($winner['title'] ?? ''), 0, 255),
                        ':source_job_id'        => $jobId,
                    ];
                    if ($hasAvpExtra) {
                        $avpParams[':dhgate_id'] = !empty($winner['dhgate_id']) ? (string) $winner['dhgate_id'] : null;
                        $avpParams[':brand'] = !empty($winner['brand']) ? mb_substr((string) $winner['brand'], 0, 150) : null;
                        $avpParams[':is_active'] = ((int) $winner['active'] === 1 && ($winner['status'] ?? '') === 'active') ? 1 : 0;
                    }
                    $stUpsertAvp->execute($avpParams);

                    $touchedCatIds[(int) $winner['category_id']] = true;
                    if (!empty($winner['slug']) && count($touchedProductSlugs) < 100) {
                        $touchedProductSlugs[(string) $winner['slug']] = true;
                    }

                    $stUpdateProduct->execute([
                        ':affiliate_link' => $entry['long'],
                        ':price_usd'      => $newPrice,
                        ':img_new'        => $fillImg,
                        ':img_val'        => $fillImg,
                        ':id'             => $productId,
                    ]);

                    if ($alreadyExists) {
                        $counters['updated_products']++;
                    } else {
                        $counters['new_verified']++;
                    }
                }
                $pdo->commit();
            } catch (Throwable $txErr) {
                $pdo->rollBack();
                throw $txErr;
            }
        }

        // Move file to processed folder
        $destPath = $dirs['processed'] . '/' . basename($filePath);
        if (is_file($filePath) && @rename($filePath, $destPath)) {
            $filePath = $destPath;
        }

        // Refresh fast verified-only catalog stats cache
        refreshVerifiedCatalogStatsCache($pdo, $root);

        // Invalidate local CatalogCache for affected namespaces (preserves unrelated entries)
        if ($counters['new_verified'] > 0 || $counters['updated_products'] > 0) {
            require_once __DIR__ . '/cache.php';
            $namespaces = ['home', 'counts', 'search', 'suggest', 'related', 'product', 'html'];
            foreach (array_keys($touchedCatIds) as $cid) {
                $namespaces[] = 'cat_' . (int) $cid;
            }
            CatalogCache::instance()->flushNamespaces($namespaces);

            // Selective Cloudflare edge purge (files list, max 30/batch, never purge_everything)
            require_once __DIR__ . '/cloudflare_cache.php';
            $baseUrl = rtrim(defined('SITE_URL') ? SITE_URL : 'https://finds.mrhubcompara.com', '/');
            $purgeUrls = [$baseUrl . '/'];
            try {
                $catSlugs = $pdo->query("SELECT id, slug FROM categories WHERE active = 1")->fetchAll(PDO::FETCH_KEY_PAIR);
                foreach (array_keys($touchedCatIds) as $cid) {
                    if (isset($catSlugs[$cid])) {
                        $purgeUrls[] = $baseUrl . '/category/' . $catSlugs[$cid];
                    }
                }
            } catch (Throwable) {
            }
            foreach (array_keys($touchedProductSlugs) as $pSlug) {
                $purgeUrls[] = $baseUrl . '/produto/' . $pSlug;
            }
            $purgeUrls[] = $baseUrl . '/sitemap.xml';
            cfPurgeUrls($purgeUrls);
        }

        // Optionally rebuild sitemap immediately if requested
        $sitemapRebuilt = false;
        if ($forceRebuildSitemap || !empty($job['rebuild_sitemap'])) {
            require_once __DIR__ . '/sitemap.php';
            writeSitemapFiles($pdo, $root);
            $sitemapRebuilt = true;
        }

        $pdo->prepare("
            UPDATE affiliate_link_jobs
            SET status = 'completed',
                storage_path = :storage_path,
                detected_format = :detected_format,
                total_rows = :total_rows,
                valid_rows = :valid_rows,
                matched_urls = :matched_urls,
                new_verified = :new_verified,
                updated_products = :updated_products,
                duplicates_skipped = :duplicates_skipped,
                missing_urls = :missing_urls,
                price_updated = :price_updated,
                image_updated = :image_updated,
                error_count = :error_count,
                unmatched_sample = :unmatched_sample,
                finished_at = NOW()
            WHERE job_id = :job_id
        ")->execute([
            ':storage_path'       => $filePath,
            ':detected_format'    => $detectedFormat,
            ':total_rows'         => $counters['total_rows'],
            ':valid_rows'         => $counters['valid_rows'],
            ':matched_urls'       => $counters['matched_urls'],
            ':new_verified'       => $counters['new_verified'],
            ':updated_products'   => $counters['updated_products'],
            ':duplicates_skipped' => $counters['duplicates_skipped'],
            ':missing_urls'       => $counters['missing_urls'],
            ':price_updated'      => $counters['price_updated'],
            ':image_updated'      => $counters['image_updated'],
            ':error_count'        => $counters['error_count'],
            ':unmatched_sample'   => json_encode($unmatchedSample, JSON_UNESCAPED_SLASHES),
            ':job_id'             => $jobId,
        ]);

        return array_merge($counters, [
            'job_id'          => $jobId,
            'status'          => 'completed',
            'detected_format' => $detectedFormat,
            'sitemap_rebuilt' => $sitemapRebuilt,
        ]);
    } catch (Throwable $e) {
        $destPath = $dirs['failed'] . '/' . basename($filePath);
        if (is_file($filePath) && @rename($filePath, $destPath)) {
            $filePath = $destPath;
        }
        $pdo->prepare("
            UPDATE affiliate_link_jobs
            SET status = 'failed',
                storage_path = :storage_path,
                error_message = :error_message,
                finished_at = NOW()
            WHERE job_id = :job_id
        ")->execute([
            ':storage_path'  => $filePath,
            ':error_message' => mb_substr($e->getMessage(), 0, 2000),
            ':job_id'        => $jobId,
        ]);

        return array_merge($counters, [
            'job_id'        => $jobId,
            'status'        => 'failed',
            'error_message' => $e->getMessage(),
        ]);
    }
}
