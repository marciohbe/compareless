<?php
/**
 * Automated verification suite for performance engineering & affiliate protection.
 * Run: php tools/test_performance_and_tracking.php
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/tracking_protection.php';
require_once __DIR__ . '/../includes/cache.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/search_engine.php';

$passed = 0;
$failed = 0;

function assertTrue(bool $cond, string $label): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        echo "[FAIL] {$label}\n";
    }
}

// 1. Tracking protection classification tests
$d1 = classifyRequestCacheability('home', [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/'], []);
assertTrue($d1['cacheable'] === true && $d1['ttl'] === 600, 'Public GET / is cacheable (600s)');

$d2 = classifyRequestCacheability('category', [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/category/electronics'], []);
assertTrue($d2['cacheable'] === true && $d2['ttl'] === 900, 'Public GET /category is cacheable (900s)');

$d3 = classifyRequestCacheability('produto', [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/produto/test-123'], []);
assertTrue($d3['cacheable'] === true && $d3['ttl'] === 1800, 'Public GET /produto is cacheable (1800s)');

$d4 = classifyRequestCacheability('about', [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/about'], []);
assertTrue($d4['cacheable'] === true && $d4['ttl'] === 86400, 'Public GET /about is cacheable (86400s)');

$d5 = classifyRequestCacheability('search', ['q' => 'watch'], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/search?q=watch'], []);
assertTrue($d5['cacheable'] === false, 'Search route bypasses HTML cache');

$d6 = classifyRequestCacheability('home', ['utm_source' => 'google'], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/?utm_source=google'], []);
assertTrue($d6['cacheable'] === false && $d6['reason'] === 'tracking_query_param', 'UTM query bypasses HTML cache');

$d7 = classifyRequestCacheability('produto', ['f' => 'bm|aff|yfaff'], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/produto/x?f=bm'], []);
assertTrue($d7['cacheable'] === false && $d7['reason'] === 'tracking_query_param', 'DHgate affiliate param f= bypasses HTML cache');

$d8 = classifyRequestCacheability('home', [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/'], ['PHPSESSID' => 'abc123']);
assertTrue($d8['cacheable'] === false && $d8['reason'] === 'sensitive_cookie', 'PHPSESSID cookie bypasses HTML cache');

$d9 = classifyRequestCacheability('home', [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/'], ['aff_click' => 'xyz']);
assertTrue($d9['cacheable'] === false && $d9['reason'] === 'sensitive_cookie', 'aff_ cookie bypasses HTML cache');

$d10 = classifyRequestCacheability('home', [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/api/affiliate-links/status'], []);
assertTrue($d10['cacheable'] === false && $d10['reason'] === 'sensitive_path', '/api/ path bypasses HTML cache');

$d11 = classifyRequestCacheability('home', [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/', 'HTTP_AUTHORIZATION' => 'Bearer secret'], []);
assertTrue($d11['cacheable'] === false && $d11['reason'] === 'authorization_header', 'Authorization header bypasses HTML cache');

$d12 = classifyRequestCacheability('home', [], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/'], []);
assertTrue($d12['cacheable'] === false && $d12['reason'] === 'non_get_method', 'POST method bypasses HTML cache');

// 2. Cache engine atomic write, isolation, byte-for-byte affiliate link preservation, invalidation
$tmpCacheDir = sys_get_temp_dir() . '/mrhub_cache_test_' . bin2hex(random_bytes(4));
$cache = new CatalogCache($tmpCacheDir, 5 * 1024 * 1024);

$officialLink = 'https://www.dhgate.com/product/designer-phone-holder-and-foldable-double/1109966291.html?f=bm%7Caff%7Cyfaf%7C3807556%7C3807556_3808929_396482%7CL6b319d6de4b07471a5df017b%7C';
$sampleProduct = [
    'id' => 1109966291,
    'affiliate_link' => $officialLink,
    'affiliate_short_link' => 'https://sale.dhgate.com/abCdEf12',
    'price_usd' => 19.99,
];
$k1 = $cache->buildKey('product', ['slug' => 'phone-holder', 'page' => 1]);
$k2 = $cache->buildKey('product', ['slug' => 'phone-holder', 'page' => 2]);
assertTrue($k1 !== $k2, 'Cache keys isolate distinct pagination/filter params');

assertTrue($cache->set($k1, $sampleProduct, 60) === true, 'Atomic cache write succeeded');
$retrieved = $cache->get($k1);
assertTrue(is_array($retrieved) && hash_equals($officialLink, (string) $retrieved['affiliate_link']), 'Official affiliate_link preserved byte-for-byte through cache');
assertTrue(hash_equals('https://sale.dhgate.com/abCdEf12', (string) $retrieved['affiliate_short_link']), 'Official short link preserved byte-for-byte through cache');

// Verify stampede-safe remember() avoids duplicate producer call
$calls = 0;
$v1 = $cache->remember('testns', ['id' => 1], 60, static function () use (&$calls) { $calls++; return 'computed'; });
$v2 = $cache->remember('testns', ['id' => 1], 60, static function () use (&$calls) { $calls++; return 'should_not_run'; });
assertTrue($v1 === 'computed' && $v2 === 'computed' && $calls === 1, 'remember() serves HIT without invoking producer twice');

// Verify namespace flush
$flushed = $cache->flushNamespace('product');
assertTrue($flushed === 1 && $cache->get($k1) === null, 'flushNamespace invalidates target namespace cleanly');

// Clean up temp cache dir
$iter = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmpCacheDir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($iter as $fi) {
    $fi->isDir() ? @rmdir($fi->getPathname()) : @unlink($fi->getPathname());
}
@rmdir($tmpCacheDir);

// 3. Search engine normalization & SKU detection tests
assertTrue(MySqlVerifiedSearchDriver::extractSkuCandidate('1130815811') === '1130815811', 'Numeric SKU detected correctly');
assertTrue(MySqlVerifiedSearchDriver::extractSkuCandidate('DHG-1573031446314459151') === '1573031446314459151', 'DHG- prefixed SKU detected correctly');
assertTrue(MySqlVerifiedSearchDriver::extractSkuCandidate('wireless earbuds') === null, 'Normal text not misclassified as SKU');
assertTrue(MySqlVerifiedSearchDriver::buildBooleanExpression('wireless earbuds') === '+wireless* +earbuds*', 'FULLTEXT boolean expression built cleanly');
assertTrue(MySqlVerifiedSearchDriver::buildBooleanExpression('relógio café') === '+relogio* +cafe*', 'Accent normalization works for FULLTEXT');
assertTrue(MySqlVerifiedSearchDriver::buildBooleanExpression('tv') === null, 'Short term (<3 chars) triggers bounded LIKE fallback');

echo "\nSUMMARY: passed={$passed} failed={$failed}\n";
exit($failed > 0 ? 1 : 0);
