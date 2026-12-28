<?php
declare(strict_types=1);
require_once __DIR__ . '/job_lock.php';

function sitemapReleaseManifest(string $root): ?array
{
    $path = rtrim($root, '/\\') . '/logs/sitemap-current.json';
    $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
    return is_array($data) && preg_match('/^[a-z0-9-]+$/D', $data['release'] ?? '') ? $data : null;
}

/** Reject a malformed, truncated, noncanonical or oversized shard before publication. */
function validateSitemapShard(string $path): int
{
    if (filesize($path) > 52428800) { throw new RuntimeException('Sitemap exceeds 50 MB'); }
    $r = new XMLReader(); libxml_use_internal_errors(true); libxml_clear_errors();
    if (!$r->open($path, null, LIBXML_NONET)) { throw new RuntimeException('Cannot validate sitemap'); }
    $n = 0; $root = false;
    while ($r->read()) {
        if ($r->nodeType !== XMLReader::ELEMENT) { continue; }
        if ($r->depth === 0) { $root = $r->localName === 'urlset' && $r->namespaceURI === 'http://www.sitemaps.org/schemas/sitemap/0.9'; }
        if ($r->localName === 'loc') {
            $url = $r->readString(); $n++;
            if (!str_starts_with($url, sitemapBase() . '/') || strpbrk($url, "?#\r\n") !== false || strlen($url) > 2048 || !mb_check_encoding($url, 'UTF-8')) { throw new RuntimeException('Invalid sitemap URL'); }
        }
    }
    $r->close();
    if (!$root || $n > 50000 || libxml_get_errors()) { throw new RuntimeException('Invalid sitemap XML or URL count'); }
    return $n;
}

/** Safe writes are also used for the single atomic publication pointer. */
function sitemapAtomicWrite(string $path, string $content): void
{
    $tmp = $path . '.' . bin2hex(random_bytes(5)) . '.tmp';
    try {
        if (file_put_contents($tmp, $content, LOCK_EX) !== strlen($content) || !rename($tmp, $path)) { throw new RuntimeException('Could not publish ' . basename($path)); }
    } finally { if (is_file($tmp)) { unlink($tmp); } }
}

/**
 * Immutable releases + a single pointer prevent readers from seeing mixed generations.
 * Numeric ID ranges keep existing products in the same partition after insert/delete.
 * Missing historical content-change dates are deliberately omitted.
 */
function writeSitemapFiles(PDO $pdo, string $dir): array
{
    $root = rtrim($dir, '/\\'); catalogMaintenanceLock($root);
    $old = sitemapReleaseManifest($root);
    $release = gmdate('YmdHis') . '-' . bin2hex(random_bytes(4));
    $stage = $root . '/storage/sitemaps/' . $release;
    if (!mkdir($stage, 0755, true)) { throw new RuntimeException('Cannot stage sitemap release'); }
    $files = []; $counts = []; $hashes = []; $fp = null; $buffer = ''; $current = null; $lastId = 0;
    $stats = ['total' => 0, 'categories' => [], 'price_stats' => [], 'ts' => time()]; $price = [];
    $started = false;
    try {
        if (!$pdo->inTransaction()) { $pdo->beginTransaction(); $started = true; }
        $static = ['sitemap-pages.xml' => sitemapPagesXml(), 'sitemap-categories.xml' => sitemapCategoriesXml($pdo), 'sitemap-partners.xml' => sitemapPartnersXml($pdo)];
        foreach ($static as $name => $xml) { sitemapAtomicWrite($stage . '/' . $name, $xml); $files[] = $name; }
        $hasDates = false;
        try { $hasDates = $pdo->query('SELECT product_id FROM seo_content_updates LIMIT 1')->fetchColumn() !== false; } catch (PDOException $e) { /* migration may not yet be installed */ }
        // Keep the primary-key stream independent of the small date table. MySQL 5.7
        // otherwise chooses a block-nested-loop LEFT JOIN and a catalog-wide filesort.
        $primary = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FORCE INDEX (PRIMARY)' : '';
        $st = $pdo->prepare("SELECT p.id,p.slug,p.category_id,p.price_usd FROM products p{$primary} WHERE p.active=1 AND p.status='active' AND p.id>:id ORDER BY p.id LIMIT 5000");
        $close = static function () use (&$fp, &$buffer): void { if (is_resource($fp)) { if ($buffer !== '') { if (fwrite($fp, $buffer) !== strlen($buffer)) { throw new RuntimeException('Incomplete sitemap write'); } $buffer = ''; } if (fwrite($fp, '</urlset>') === false || !fflush($fp)) { throw new RuntimeException('Sitemap write failed'); } fclose($fp); $fp = null; } };
        do {
            $st->bindValue(':id', $lastId, PDO::PARAM_INT); $st->execute(); $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            $dates = [];
            if ($hasDates && $rows !== []) {
                $ids = array_column($rows, 'id');
                $dateQuery = $pdo->prepare('SELECT product_id,content_updated_at FROM seo_content_updates WHERE product_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
                $dateQuery->execute($ids);
                $dates = $dateQuery->fetchAll(PDO::FETCH_KEY_PAIR);
            }
            foreach ($rows as $row) {
                $lastId = (int) $row['id'];
                if (!preg_match('/^[a-z0-9-]+$/D', (string) $row['slug'])) { throw new RuntimeException('Non-routable product slug; publication stopped without dropping the product'); }
                $name = 'sitemap-deals-' . (intdiv($lastId - 1, sitemapUrlsPerFile()) + 1) . '.xml';
                if ($name !== $current) {
                    $close(); $current = $name; $fp = fopen($stage . '/' . $name, 'xb');
                    if (!$fp) { throw new RuntimeException('Cannot create sitemap shard'); }
                    fwrite($fp, '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n");
                    $files[] = $name;
                }
                $date = $dates[$lastId] ?? null;
                $lastmod = $date && strtotime($date . ' UTC') !== false ? gmdate('c', strtotime($date . ' UTC')) : null;
                $entry = sitemapUrlEntry(sitemapBase() . '/produto/' . $row['slug'], $lastmod);
                $buffer .= $entry;
                if (strlen($buffer) >= 1048576) { if (fwrite($fp, $buffer) !== strlen($buffer)) { throw new RuntimeException('Incomplete sitemap write'); } $buffer = ''; }
                $cid = (int) $row['category_id']; $p = (float) $row['price_usd'];
                $stats['total']++; $stats['categories'][$cid] = ($stats['categories'][$cid] ?? 0) + 1;
                if ($p >= .50 && $p <= 10000) {
                    $price[$cid] ??= ['min' => $p, 'max' => $p, 'sum' => 0, 'n' => 0];
                    $price[$cid]['min'] = min($p, $price[$cid]['min']); $price[$cid]['max'] = max($p, $price[$cid]['max']); $price[$cid]['sum'] += $p; $price[$cid]['n']++;
                }
            }
        } while (count($rows) === 5000);
        $close();
        if ($started) { $pdo->commit(); $started = false; }
        if (count($files) > 50000 || ($old && $stats['total'] === 0 && ($old['total'] ?? 0) > 0)) { throw new RuntimeException('Unsafe empty or oversized sitemap release'); }
        foreach ($files as $name) {
            $path = $stage . '/' . $name; $counts[$name] = validateSitemapShard($path); $hashes[$name] = hash_file('sha256', $path);
            if (isset($old['hashes'][$name]) && hash_equals($old['hashes'][$name], $hashes[$name])) {
                $oldPath = $root . '/storage/sitemaps/' . $old['release'] . '/' . $name;
                if (is_file($oldPath)) { touch($path, filemtime($oldPath)); }
            }
        }
        foreach ($stats['categories'] as $cid => $count) {
            $p = $price[$cid] ?? ['min' => 0, 'max' => 0, 'sum' => 0, 'n' => 0];
            $stats['price_stats'][$cid] = ['count' => $count, 'min' => $p['min'], 'max' => $p['max'], 'avg' => $p['n'] ? round($p['sum'] / $p['n'], 2) : 0];
        }
        // Exact URL coverage is checked against the same consistent DB snapshot.
        $dealCount = 0; foreach ($counts as $name => $count) { if (str_starts_with($name, 'sitemap-deals-')) { $dealCount += $count; } }
        if ($dealCount !== $stats['total']) { throw new RuntimeException('Sitemap/catalog coverage mismatch'); }
        if ($old && $old['hashes'] === $hashes) {
            foreach ($files as $name) { unlink($stage . '/' . $name); } rmdir($stage);
            sitemapAtomicWrite($root . '/logs/catalog_stats_cache.json', json_encode($stats, JSON_THROW_ON_ERROR));
            return array_merge(['sitemap.xml'], $files);
        }
        $index = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        foreach ($files as $name) {
            $index .= '  <sitemap><loc>' . esc(sitemapBase() . '/sitemaps/' . $release . '/' . $name) . '</loc><lastmod>' . gmdate('c', filemtime($stage . '/' . $name)) . "</lastmod></sitemap>\n";
        }
        $index .= '</sitemapindex>';
        sitemapAtomicWrite($stage . '/sitemap.xml', $index);
        $manifest = ['release' => $release, 'total' => $stats['total'], 'files' => $files, 'hashes' => $hashes, 'counts' => $counts, 'published_at' => gmdate('c')];
        sitemapAtomicWrite($stage . '/manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        // Publish only after every child is complete and validated. Old releases stay readable.
        if ($old) { sitemapAtomicWrite($root . '/logs/sitemap-previous.json', json_encode($old, JSON_THROW_ON_ERROR)); }
        sitemapAtomicWrite($root . '/logs/sitemap-current.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        sitemapAtomicWrite($root . '/logs/catalog_stats_cache.json', json_encode($stats, JSON_THROW_ON_ERROR));
        return array_merge(['sitemap.xml'], $files);
    } catch (Throwable $e) {
        if (is_resource($fp)) { fclose($fp); }
        if ($started && $pdo->inTransaction()) { $pdo->rollBack(); }
        // Incomplete staging directories are never referenced by the public pointer.
        throw $e;
    }
}
