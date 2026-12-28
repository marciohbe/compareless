<?php
/** Render the actual router for start/middle/end of every product shard, one process at a time. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
$opts = getopt('', ['audit:', 'output:', 'limit:']);
$root = dirname(__DIR__);
$audit = json_decode((string) file_get_contents($opts['audit'] ?? $root . '/logs/sitemap-audit.json'), true, 512, JSON_THROW_ON_ERROR);
$output = $opts['output'] ?? $root . '/logs/sitemap-route-checks.json';
$urls = [];
foreach ($audit['files'] as $file) { if (str_starts_with($file['file'], 'sitemap-deals-')) { foreach ($file['samples'] as $url) { $urls[$url] = true; } } }
$urls = array_keys($urls);
if (isset($opts['limit'])) { $urls = array_slice($urls, 0, max(1, (int) $opts['limit'])); }
$runner = <<<'PHP'
$_GET=['rota'=>'produto','slug'=>basename(parse_url($argv[2],PHP_URL_PATH))];
$_SERVER['REQUEST_METHOD']='GET'; $_SERVER['REQUEST_URI']=parse_url($argv[2],PHP_URL_PATH);
ob_start(); require $argv[1].'/index.php'; $html=ob_get_clean();
$dom=new DOMDocument();libxml_use_internal_errors(true);$dom->loadHTML($html);$xp=new DOMXPath($dom);
$canonical=$xp->evaluate('string(//link[@rel="canonical"]/@href)');
$robots=$xp->evaluate('string(//meta[@name="robots"]/@content)');
$schemasValid=true;$productSchema=false;
foreach($xp->query('//script[@type="application/ld+json"]') as $script){$data=json_decode($script->textContent,true);if(!is_array($data)){$schemasValid=false;}if(($data['@type']??'')==='Product'){$productSchema=true;}}
$affiliatesValid=true;$affiliateCount=0;
foreach($xp->query('//a[@href]') as $a){$host=parse_url($a->getAttribute('href'),PHP_URL_HOST)??'';if($host==='dhgate.com'||str_ends_with($host,'.dhgate.com')){$affiliateCount++;if(!str_contains($a->getAttribute('rel'),'sponsored')){$affiliatesValid=false;}}}
echo json_encode(['url'=>$argv[2],'http'=>http_response_code()?:200,'canonical'=>$canonical,'robots'=>$robots,'h1_count'=>$xp->query('//h1')->length,'structured_data_valid'=>$schemasValid&&$productSchema,'affiliate_links'=>$affiliateCount,'sponsored'=>$affiliatesValid,'test_environment'=>'staging_cli','gsc_classification'=>'unknown'],JSON_UNESCAPED_SLASHES);
PHP;
$results=[]; $failed=0;
foreach ($urls as $url) {
    $pipes=[]; $proc=proc_open([PHP_BINARY,'-r',$runner,$root,$url],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,$root);
    if (!is_resource($proc)) { throw new RuntimeException('Cannot start isolated router test'); }
    fclose($pipes[0]); $raw=stream_get_contents($pipes[1]); $error=stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]); $exit=proc_close($proc);
    $row=json_decode($raw,true);
    $ok=$exit===0 && is_array($row) && $row['http']===200 && $row['canonical']===$url && !str_contains($row['robots'],'noindex') && $row['h1_count']===1 && $row['structured_data_valid'] && $row['sponsored'];
    if (!$ok) { $failed++; $row=['url'=>$url,'failure'=>true,'exit'=>$exit,'diagnostic'=>$error,'response'=>$row]; }
    $results[]=$row;
    file_put_contents($output,json_encode(['checked'=>count($results),'failed'=>$failed,'results'=>$results],JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
    if ($failed) { break; }
    usleep(200000);
}
echo json_encode(['checked'=>count($results),'failed'=>$failed,'report'=>$output])."\n";
exit($failed ? 1 : 0);
