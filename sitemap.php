<?php
/** Static release reader: no SQL or sitemap generation on public requests. */
declare(strict_types=1);
require_once __DIR__ . '/includes/sitemap_release.php';
$file = (string) ($_GET['file'] ?? 'index');
$file = preg_replace('/\.xml$/', '', preg_replace('/^sitemap-/', '', $file));
if (in_array($file, ['', 'index', 'sitemap'], true)) { $name = 'sitemap.xml'; }
elseif (preg_match('/^(pages|categories|partners|deals-[1-9][0-9]*)$/D', $file)) { $name = 'sitemap-' . $file . '.xml'; }
else { http_response_code(404); exit; }
$explicitRelease = isset($_GET['release']);
$manifest = $explicitRelease ? null : sitemapReleaseManifest(__DIR__);
$release = $explicitRelease ? (string) $_GET['release'] : ($manifest['release'] ?? null);
if ($release !== null) {
    if (!preg_match('/^[a-z0-9-]+$/D', $release)) { http_response_code(404); exit; }
    $dir = __DIR__ . '/storage/sitemaps/' . $release;
    if (!is_file($dir . '/manifest.json')) { http_response_code(404); exit; }
    $path = $dir . '/' . $name;
} else { $path = __DIR__ . '/' . $name; }
if (!is_file($path)) {
    if (!$explicitRelease && is_file(__DIR__ . '/' . $name)) { $path = __DIR__ . '/' . $name; }
    else { http_response_code(404); header('Cache-Control: no-store'); exit; }
}
$mtime = filemtime($path);
$etag = '"' . hash_file('sha256', $path) . '"';
header('Content-Type: application/xml; charset=UTF-8');
header('Cache-Control: public, max-age=' . ($explicitRelease ? '31536000, immutable' : '300'));
header('ETag: ' . $etag);
header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) { http_response_code(304); exit; }
readfile($path);
