<?php
/** CLI-only, streaming XML/catalog reconciliation. Disk SQLite keeps memory bounded. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/sitemap.php';
$opts = getopt('', ['dir:', 'output:', 'no-db']);
$dir = rtrim($opts['dir'] ?? dirname(__DIR__), '/\\');
$output = $opts['output'] ?? $dir . '/logs/sitemap-audit.json';
$tmp = tempnam(sys_get_temp_dir(), 'finds-audit-');
$disk = new PDO('sqlite:' . $tmp, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$disk->exec('PRAGMA journal_mode=OFF; PRAGMA synchronous=OFF; CREATE TABLE urls(url TEXT PRIMARY KEY, file TEXT, expected INTEGER DEFAULT 0, id INTEGER, category_id INTEGER)');
$insert = $disk->prepare('INSERT OR IGNORE INTO urls(url,file) VALUES (?,?)');
$expected = $disk->prepare("INSERT OR IGNORE INTO urls(url,file,expected,id,category_id) VALUES (?,'',1,?,?)");
$mark = $disk->prepare('UPDATE urls SET expected=1,id=?,category_id=? WHERE url=?');
$report = ['observed_at' => gmdate('c'), 'host' => SITE_URL, 'files' => [], 'errors' => []];
try {
    $index = new XMLReader();
    if (!$index->open($dir . '/sitemap.xml', null, LIBXML_NONET)) { throw new RuntimeException('Cannot open sitemap index'); }
    $files = [];
    while ($index->read()) {
        if ($index->nodeType === XMLReader::ELEMENT && $index->localName === 'loc') {
            $url = $index->readString();
            if (!str_starts_with($url, rtrim(SITE_URL, '/') . '/') || !preg_match('~^sitemap-[a-z0-9-]+\.xml$~', basename($url))) { throw new RuntimeException('Unsafe sitemap index URL'); }
            $files[] = basename($url);
        }
    }
    $index->close();
    foreach ($files as $file) {
        $reader = new XMLReader();
        libxml_use_internal_errors(true); libxml_clear_errors();
        if (!$reader->open($dir . '/' . $file, null, LIBXML_NONET)) { throw new RuntimeException('Missing sitemap ' . $file); }
        $stats = ['file' => $file, 'bytes' => filesize($dir . '/' . $file), 'urls' => 0, 'duplicates_internal' => 0, 'duplicates_cross_file' => 0, 'invalid' => 0, 'lastmod_min' => null, 'lastmod_max' => null, 'samples' => []];
        $disk->beginTransaction();
        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::ELEMENT && $reader->depth === 0 && ($reader->localName !== 'urlset' || $reader->namespaceURI !== 'http://www.sitemaps.org/schemas/sitemap/0.9')) { $stats['invalid']++; }
            if ($reader->nodeType !== XMLReader::ELEMENT || $reader->localName !== 'url') { continue; }
            $node = simplexml_load_string($reader->readOuterXml());
            $url = (string) $node->loc; $stats['urls']++;
            if (!mb_check_encoding($url, 'UTF-8') || !str_starts_with($url, rtrim(SITE_URL, '/') . '/') || strpbrk($url, "?#\r\n") !== false || strlen($url) > 2048) { $stats['invalid']++; }
            $insert->execute([$url, $file]);
            if ($insert->rowCount() === 0) {
                $check = $disk->prepare('SELECT file FROM urls WHERE url=?'); $check->execute([$url]);
                $key = $check->fetchColumn() === $file ? 'duplicates_internal' : 'duplicates_cross_file'; $stats[$key]++;
            }
            $lm = (string) $node->lastmod;
            if ($lm !== '') {
                $t = strtotime($lm);
                if ($t === false || $t > time() + 86400 || !preg_match('/^\d{4}-\d{2}-\d{2}(T.*)?$/D', $lm)) { $stats['invalid']++; }
                $stats['lastmod_min'] = $stats['lastmod_min'] === null ? $lm : min($stats['lastmod_min'], $lm);
                $stats['lastmod_max'] = max($stats['lastmod_max'] ?? '', $lm);
            }
            // Preserve start, midpoint candidate, and final URL without storing each XML in memory.
            if ($stats['urls'] === 1) { $stats['samples'][] = $url; }
            $last = $url;
        }
        $disk->commit(); $reader->close();
        if (isset($last)) {
            $middle = new XMLReader(); $middle->open($dir . '/' . $file, null, LIBXML_NONET);
            $target = max(1, (int) ceil($stats['urls'] / 2)); $at = 0;
            while ($middle->read()) {
                if ($middle->nodeType === XMLReader::ELEMENT && $middle->localName === 'loc' && ++$at === $target) { $stats['samples'][] = $middle->readString(); break; }
            }
            $middle->close(); $stats['samples'][] = $last; unset($last);
        }
        $stats['parse_errors'] = count(libxml_get_errors());
        if ($stats['urls'] > 50000 || $stats['bytes'] > 52428800 || $stats['invalid'] || $stats['parse_errors'] || $stats['duplicates_internal'] || $stats['duplicates_cross_file']) { $report['errors'][] = $file; }
        $report['files'][] = $stats;
    }
    if (!isset($opts['no-db'])) {
        $pdo = getPDO(); $lastId = 0;
        $st = $pdo->prepare("SELECT id,slug,category_id FROM products WHERE active=1 AND status='active' AND id > ? ORDER BY id LIMIT 5000");
        do {
            $st->execute([$lastId]); $rows = $st->fetchAll(); $disk->beginTransaction();
            foreach ($rows as $row) {
                $lastId = (int) $row['id']; $url = rtrim(SITE_URL, '/') . '/produto/' . $row['slug'];
                $expected->execute([$url, $lastId, $row['category_id']]); $mark->execute([$lastId, $row['category_id'], $url]);
            }
            $disk->commit();
        } while (count($rows) === 5000);
        $report['catalog'] = $disk->query("SELECT category_id, COUNT(*) eligible, SUM(file!='') in_sitemap, SUM(file='') missing FROM urls WHERE expected=1 GROUP BY category_id")->fetchAll(PDO::FETCH_ASSOC);
        $report['unexpected_product_urls'] = (int) $disk->query("SELECT COUNT(*) FROM urls WHERE expected=0 AND url LIKE '%/produto/%'")->fetchColumn();
    }
    $report['unique_urls'] = (int) $disk->query("SELECT COUNT(*) FROM urls WHERE file!=''")->fetchColumn();
    file_put_contents($output, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    echo json_encode(['report' => $output, 'files' => count($report['files']), 'unique_urls' => $report['unique_urls'], 'catalog' => $report['catalog'] ?? null, 'errors' => $report['errors'], 'unexpected_product_urls' => $report['unexpected_product_urls'] ?? null], JSON_UNESCAPED_SLASHES) . "\n";
} finally { $disk = null; @unlink($tmp); }
