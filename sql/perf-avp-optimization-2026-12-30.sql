-- ============================================================
-- MrHub Compara (finds.mrhubcompara.com)
-- sql/perf-avp-optimization-2026-12-30.sql
-- Small-table (~12 MB) enhancement for affiliate_verified_products
--
-- Purpose:
--   1. Add `dhgate_id` for O(log n) SKU / ID search lookup.
--   2. Add `brand` for brand-aware search & card metadata.
--   3. Add `is_active` flag synced with products.active/status so
--      high-traffic storefront queries avoid discarding inactive rows
--      after scanning `affiliate_verified_products`.
-- NOTE: Executed ONLY on the small `affiliate_verified_products` table.
-- ============================================================

SET NAMES utf8mb4;

ALTER TABLE `affiliate_verified_products`
  ADD COLUMN `dhgate_id` VARCHAR(64) NULL DEFAULT NULL AFTER `title`,
  ADD COLUMN `brand` VARCHAR(150) NULL DEFAULT NULL AFTER `dhgate_id`,
  ADD COLUMN `is_active` TINYINT(1) NOT NULL DEFAULT 1 AFTER `brand`,
  ADD KEY `idx_avp_dhgate_id` (`dhgate_id`),
  ADD KEY `idx_avp_active_prio` (`is_active`, `priority_weight`, `discount_pct`, `product_id`),
  ADD KEY `idx_avp_active_cat_prio` (`is_active`, `category_id`, `priority_weight`, `discount_pct`, `product_id`),
  ADD KEY `idx_avp_active_price` (`is_active`, `price_usd`, `product_id`),
  ADD KEY `idx_avp_active_rating` (`is_active`, `rating`, `priority_weight`, `discount_pct`, `product_id`);

-- Backfill existing verified rows quickly from products by PK
UPDATE `affiliate_verified_products` avp
JOIN `products` p ON p.id = avp.product_id
SET avp.dhgate_id = p.dhgate_id,
    avp.brand = p.brand,
    avp.is_active = IF(p.active = 1 AND p.status = 'active', 1, 0);
