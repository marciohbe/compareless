<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/seo.php';
require_once __DIR__ . '/../includes/sitemap.php';
require_once __DIR__ . '/../includes/catalog_navigation.php';
require_once __DIR__ . '/../includes/MrHubSeoAdapter.php';
$checks = 0;
function verify(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) { throw new RuntimeException($message); } echo "PASS {$message}\n"; }
$root = sys_get_temp_dir() . '/finds-seo-test-' . bin2hex(random_bytes(6));
mkdir($root); mkdir($root . '/logs');
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("CREATE TABLE products(id INTEGER PRIMARY KEY,slug TEXT UNIQUE,category_id INTEGER,price_usd REAL,active INTEGER,status TEXT); CREATE TABLE categories(slug TEXT,sort_order INTEGER,name TEXT,active INTEGER); CREATE TABLE partners(slug TEXT,name TEXT,active INTEGER); CREATE TABLE seo_content_updates(product_id INTEGER PRIMARY KEY,content_updated_at TEXT); INSERT INTO categories VALUES('electronics',1,'Electronics',1); INSERT INTO partners VALUES('dhgate','DHgate',1)");
$pdo->beginTransaction(); $st = $pdo->prepare("INSERT INTO products VALUES (?, ?, 1, 12.50, 1, 'active')");
for ($i = 1; $i <= 50001; $i++) { $st->execute([$i, 'offer-' . $i]); } $pdo->commit();
try {
    writeSitemapFiles($pdo, $root); $first = sitemapReleaseManifest($root);
    verify($first['counts']['sitemap-deals-1.xml'] === 50000 && $first['counts']['sitemap-deals-2.xml'] === 1, '50,001st product belongs to a second shard');
    $firstXml = file_get_contents($root . '/storage/sitemaps/' . $first['release'] . '/sitemap-deals-1.xml');
    verify(!str_contains($firstXml, '<lastmod>'), 'Unknown historical content dates are omitted');
    writeSitemapFiles($pdo, $root); verify(sitemapReleaseManifest($root) === $first, 'Repeated unchanged cron preserves release, bytes and modification dates');
    $pdo->exec("INSERT INTO products VALUES(100002,'new-offer',1,15,1,'active')");
    writeSitemapFiles($pdo, $root); $added = sitemapReleaseManifest($root);
    verify($added['hashes']['sitemap-deals-1.xml'] === $first['hashes']['sitemap-deals-1.xml'], 'Insertion does not move existing products between shards');
    verify($added['counts']['sitemap-deals-3.xml'] === 1, 'New ID gets its persistent ID-range partition');
    $pdo->exec("UPDATE products SET active=0,status='out_of_stock' WHERE id=50001");
    writeSitemapFiles($pdo, $root); $removed = sitemapReleaseManifest($root);
    verify(!isset($removed['counts']['sitemap-deals-2.xml']) && $removed['hashes']['sitemap-deals-1.xml'] === $first['hashes']['sitemap-deals-1.xml'], 'Removal changes coverage without shifting neighboring partitions');
    verify(is_file($root . '/storage/sitemaps/' . $first['release'] . '/sitemap-deals-2.xml'), 'Previously published children remain readable for cached indexes and rollback');
    $pdo->exec("UPDATE products SET price_usd=11 WHERE id=1; INSERT INTO seo_content_updates VALUES(1,'2026-12-01 12:00:00')");
    writeSitemapFiles($pdo, $root); $priced = sitemapReleaseManifest($root);
    $xml = file_get_contents($root . '/storage/sitemaps/' . $priced['release'] . '/sitemap-deals-1.xml');
    verify(str_contains($xml, '<lastmod>2026-12-01T12:00:00+00:00</lastmod>') && str_contains($xml, '/produto/offer-1</loc>'), 'Confirmed content update changes lastmod and preserves product URL');
    $pdo->exec("INSERT INTO products VALUES(100003,'invalid/slug',1,15,1,'active')");
    $failed = false; try { writeSitemapFiles($pdo, $root); } catch (RuntimeException $e) { $failed = true; }
    verify($failed && sitemapReleaseManifest($root) === $priced, 'Interrupted/invalid generation leaves previous complete release published');
    verify(catalogPageUrl('/category/electronics', 1) === '/category/electronics', 'First page links to clean category URL');
    verify(catalogPageUrl('', 2, ['rota'=>'home','ordem'=>'priority']) === '/page/2', 'Default home pagination uses a clean route without router parameters');
    verify(catalogPageUrl('/category/electronics', 2, ['price_min'=>'20','ordem'=>'price-asc']) === '/category/electronics/page/2?price_min=20&ordem=price-asc', 'Filtered pagination retains selected filters');
    verify(str_contains(titleCategory(['slug'=>'electronics','name'=>'Electronics'], 200), 'Page 200'), 'Deep category page title retains its page number');
    $depth = [1=>0]; $queue = [1]; $maxPages = 11247;
    for ($head = 0; $head < count($queue); $head++) {
        $at = $queue[$head];
        $links = array_merge([1,$maxPages], range(max(1,$at-3), min($maxPages,$at+3)), catalogJumpPages($at,$maxPages));
        foreach ($links as $to) { if (!isset($depth[$to])) { $depth[$to]=$depth[$at]+1; $queue[]=$to; } }
    }
    verify(count($depth) === $maxPages && max($depth) <= 14, 'All 11,247 archive pages are reachable within 14 pagination clicks');
    $ld = productLd(['id'=>1,'slug'=>'offer-1','title'=>'Offer','price_usd'=>11,'image_url'=>'https://example.com/offer.jpg']);
    verify(!isset($ld['offers']['priceValidUntil']), 'Product schema does not invent future price validity');
    $faq = ['publication_status'=>'approved','faq'=>[['question'=>'Does this include shipping?','answer'=>'Confirm shipping with the seller.']]];
    verify(MrHubSeoAdapter::buildFaqSchema($faq) !== null && str_contains(MrHubSeoAdapter::renderFaqDetailsHtml($faq), 'Confirm shipping with the seller.'), 'Approved FAQ structured data has matching visible answers');
    // Validate robots groups with Google-style longest matching rule, including any parameter position.
    $groups=[]; $agents=[]; $rules=[];
    foreach (explode("\n", file_get_contents(__DIR__.'/../robots.txt')) as $line) {
        $line=trim(explode('#',$line,2)[0]);
        if ($line==='') { if ($agents && $rules) { $groups[] = [$agents,$rules]; $agents=[]; $rules=[]; } continue; }
        if (!str_contains($line,':')) { continue; } [$key,$value]=array_map('trim',explode(':',$line,2));
        if (strtolower($key)==='user-agent') { $agents[]=strtolower($value); }
        if (in_array(strtolower($key),['allow','disallow'],true)) { $rules[]=[strtolower($key),$value]; }
    }
    if ($agents && $rules) { $groups[]=[$agents,$rules]; }
    foreach (['Googlebot','Bingbot','UnlistedCrawler','GPTBot','OAI-SearchBot','ClaudeBot'] as $agent) {
        $chosen=[]; $best=-1;
        foreach ($groups as [$names,$rs]) { foreach ($names as $name) { $specific=$name==='*'?0:(str_contains(strtolower($agent),$name)?strlen($name):-1); if ($specific>$best) { $chosen=$rs; $best=$specific; } } }
        foreach (['/category/electronics/page/200'=>true,'/sitemap.xml'=>true,'/assets/css/style.css'=>true,'/?pagina=2&ordem=priority'=>true,'/?price_min=20'=>false,'/?x=1&price_min=20'=>false,'/storage/private'=>false] as $url=>$allowed) {
            $decision=true; $length=-1;
            foreach ($chosen as [$kind,$pattern]) {
                $regex='~^'.str_replace(['\\*','\\$'],['.*','$'],preg_quote($pattern,'~')).'~';
                if ($pattern!=='' && preg_match($regex,$url) && (strlen($pattern)>$length || (strlen($pattern)===$length && $kind==='allow'))) { $decision=$kind==='allow'; $length=strlen($pattern); }
            }
            verify($decision===$allowed, 'robots '.$agent.' '.$url);
        }
    }
    echo "{$checks} checks, 0 failures\n";
} finally {
    // Only remove the randomly named, explicit temporary fixture directory.
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $path) { $path->isDir() ? @rmdir($path->getPathname()) : @unlink($path->getPathname()); } @rmdir($root);
}
