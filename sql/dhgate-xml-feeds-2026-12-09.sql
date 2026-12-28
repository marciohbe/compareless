-- ============================================================
-- MrHub Compara — sql/dhgate-xml-feeds-2026-12-09.sql
-- Migration for DHgate 7-tier XML affiliate feeds
-- Compatible with MySQL 8.0+ / MariaDB 10.4+
--
-- Adds:
--   - dhgate_id (UNIQUE)
--   - commission_tier (A..G) + priority_weight (1..7) + commission_rate
--   - category_slug (indexed)
--   - status ('active' | 'out_of_stock', indexed)
--   - Widens `slug` to VARCHAR(160) for "{clean-slug}-{dhgate_id}"
--   - Composite index for high-commission storefront sorting
--
-- HOW TO APPLY:
--   mysql -u USER -p DB_NAME < sql/dhgate-xml-feeds-2026-12-09.sql
-- ============================================================

SET NAMES utf8mb4;

ALTER TABLE `products`
  MODIFY COLUMN `slug` VARCHAR(160) NOT NULL COMMENT 'Unique SEO slug: {clean-title}-{dhgate_id}',
  ADD COLUMN `dhgate_id` VARCHAR(64) NULL DEFAULT NULL COMMENT 'Unique DHgate SKU/ID from XML feed <g:id>' AFTER `awin_product_id`,
  ADD COLUMN `category_slug` VARCHAR(100) NULL DEFAULT NULL COMMENT 'Denormalized category slug for fast filtering' AFTER `category_id`,
  ADD COLUMN `commission_tier` CHAR(1) NULL DEFAULT NULL COMMENT 'DHgate commission tier: A (<4%) .. G (15-22%)' AFTER `discount_pct`,
  ADD COLUMN `priority_weight` TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Storefront weight: Tier G=7 .. Tier A=1' AFTER `commission_tier`,
  ADD COLUMN `commission_rate` DECIMAL(5,2) NULL DEFAULT NULL COMMENT 'Parsed commission % from <g:custom_label_0>' AFTER `priority_weight`,
  ADD COLUMN `status` ENUM('active', 'out_of_stock') NOT NULL DEFAULT 'active' COMMENT 'active or out_of_stock (avoids mass 404s)' AFTER `active`,
  ADD UNIQUE KEY `uk_products_dhgate_id` (`dhgate_id`),
  ADD KEY `idx_products_commission_tier` (`commission_tier`),
  ADD KEY `idx_products_priority_weight` (`priority_weight`),
  ADD KEY `idx_products_category_slug` (`category_slug`),
  ADD KEY `idx_products_status` (`status`),
  ADD KEY `idx_products_status_priority` (`status`, `priority_weight`, `discount_pct`);

-- Backfill category_slug and status for any existing rows
UPDATE `products` p
JOIN `categories` c ON c.id = p.category_id
SET
  p.category_slug = c.slug,
  p.status = IF(p.active = 1, 'active', 'out_of_stock')
WHERE p.category_slug IS NULL;
