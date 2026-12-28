<?php
/** Additive, idempotent migration. No product URL or existing record is rewritten. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/job_lock.php';
catalogMaintenanceLock(dirname(__DIR__));
$pdo = getPDO();
$pdo->exec('CREATE TABLE IF NOT EXISTS seo_content_updates (product_id BIGINT UNSIGNED NOT NULL PRIMARY KEY, content_updated_at DATETIME NOT NULL) ENGINE=InnoDB');
$indexes = $pdo->query('SHOW INDEX FROM products')->fetchAll();
if (!in_array('idx_products_category_archive', array_column($indexes, 'Key_name'), true)) {
    $pdo->exec('SET SESSION lock_wait_timeout=10');
    $pdo->exec('ALTER TABLE products ADD INDEX idx_products_category_archive (category_id,status,active,priority_weight,discount_pct,id), ALGORITHM=INPLACE, LOCK=NONE');
}
$triggers = array_column($pdo->query('SHOW TRIGGERS')->fetchAll(), 'Trigger');
if (!in_array('finds_content_insert', $triggers, true)) {
    $pdo->exec('CREATE TRIGGER finds_content_insert AFTER INSERT ON products FOR EACH ROW INSERT INTO seo_content_updates (product_id,content_updated_at) VALUES (NEW.id,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE content_updated_at=UTC_TIMESTAMP()');
}
if (!in_array('finds_content_update', $triggers, true)) {
    $fields = ['slug','category_id','title','clean_title','h1','seo_title','seo_description','price_usd','original_price_usd','discount_pct','brand','image_url','affiliate_link','product_url','availability','rating','sales','description','specs','active','status'];
    $changed = implode(' OR ', array_map(static fn(string $f): string => "NOT (OLD.`{$f}` <=> NEW.`{$f}`)", $fields));
    $pdo->exec('CREATE TRIGGER finds_content_update AFTER UPDATE ON products FOR EACH ROW BEGIN IF ' . $changed . ' THEN INSERT INTO seo_content_updates (product_id,content_updated_at) VALUES (NEW.id,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE content_updated_at=UTC_TIMESTAMP(); END IF; END');
}
if ($pdo->query("SHOW TABLES LIKE 'product_seo'")->fetchColumn()) {
    if (!in_array('finds_editorial_insert', $triggers, true)) {
        $pdo->exec("CREATE TRIGGER finds_editorial_insert AFTER INSERT ON product_seo FOR EACH ROW BEGIN IF NEW.product_id REGEXP '^[0-9]+$' AND NEW.publication_status IN ('approved','published') THEN INSERT INTO seo_content_updates (product_id,content_updated_at) VALUES (CAST(NEW.product_id AS UNSIGNED),UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE content_updated_at=UTC_TIMESTAMP(); END IF; END");
    }
    if (!in_array('finds_editorial_update', $triggers, true)) {
        $pdo->exec("CREATE TRIGGER finds_editorial_update AFTER UPDATE ON product_seo FOR EACH ROW BEGIN IF NEW.product_id REGEXP '^[0-9]+$' AND (NEW.publication_status IN ('approved','published') OR OLD.publication_status IN ('approved','published')) AND (NOT (NEW.seo_title <=> OLD.seo_title) OR NOT (NEW.meta_description <=> OLD.meta_description) OR NOT (NEW.faq <=> OLD.faq) OR NOT (NEW.long_tail_keywords <=> OLD.long_tail_keywords) OR NOT (NEW.publication_status <=> OLD.publication_status)) THEN INSERT INTO seo_content_updates (product_id,content_updated_at) VALUES (CAST(NEW.product_id AS UNSIGNED),UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE content_updated_at=UTC_TIMESTAMP(); END IF; END");
    }
}
echo "SEO migration ready: archive covering index + content-change timestamps (UTC). Existing unknown dates remain omitted.\n";
