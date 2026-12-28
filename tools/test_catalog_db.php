<?php
/** Read-only production-schema checks; use the real covering index and catalog. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/catalog_navigation.php';
$pdo = getPDO(); $results = [];
foreach (getCategories($pdo) as $cat) {
    $total = countProducts($pdo, ['category_id'=>(int)$cat['id']]);
    $last = max(1, (int)ceil($total/PRODUCTS_PER_PAGE));
    $firstIds = [];
    foreach (array_unique([1,2,200,(int)ceil($last/2),$last]) as $page) {
        if ($page > $last) { continue; }
        $t = microtime(true);
        $rows = listCategoryArchive($pdo,(int)$cat['id'],PRODUCTS_PER_PAGE,($page-1)*PRODUCTS_PER_PAGE);
        $ms = round((microtime(true)-$t)*1000,2);
        $expected = min(PRODUCTS_PER_PAGE, $total-($page-1)*PRODUCTS_PER_PAGE);
        if (count($rows) !== $expected || count(array_unique(array_column($rows,'id'))) !== count($rows)) { throw new RuntimeException('Archive count/duplicates: '.$cat['slug'].' page '.$page); }
        if ($page === 1) { $firstIds = array_column($rows,'id'); }
        if ($page === 2 && array_intersect($firstIds,array_column($rows,'id'))) { throw new RuntimeException('Overlapping consecutive archive pages'); }
        $results[] = ['category'=>$cat['slug'],'page'=>$page,'last_page'=>$last,'products'=>count($rows),'query_ms'=>$ms];
    }
}
echo json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
