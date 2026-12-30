-- ============================================================
-- Rollback for sql/perf-avp-optimization-2026-12-30.sql
-- Safe: removes only the added columns/indexes on affiliate_verified_products.
-- ============================================================

ALTER TABLE `affiliate_verified_products`
  DROP INDEX `idx_avp_dhgate_id`,
  DROP INDEX `idx_avp_active_prio`,
  DROP INDEX `idx_avp_active_cat_prio`,
  DROP INDEX `idx_avp_active_price`,
  DROP INDEX `idx_avp_active_rating`,
  DROP COLUMN `is_active`,
  DROP COLUMN `brand`,
  DROP COLUMN `dhgate_id`;
