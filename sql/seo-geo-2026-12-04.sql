-- ============================================================
-- MrHub Compara — sql/seo-geo-2026-12-04.sql
-- SEO/GEO audit migration — 2026-12-04
--
-- Adds per-deal SEO fields to `products` (clean_title, h1,
-- seo_title, seo_description, seo_keywords).
--
-- HOW TO APPLY (run ONCE):
--   cPanel > phpMyAdmin > select the database > Import >
--   choose this file > Go.
--   Or: mysql -u USER -p DB_NAME < sql/seo-geo-2026-12-04.sql
--
-- AFTER APPLYING:
--   Re-run the cron so existing products get their seo_* fields
--   backfilled (the sync recomputes them when the title, price
--   or discount changed, or when seo_title is still empty):
--     php cron/sync_awin.php --token=YOUR_TOKEN --partner=90689
--
-- If this file is imported a second time it will fail with
-- "Duplicate column name" — that is expected and harmless;
-- it means the columns already exist. Do NOT re-run it to
-- "fix" anything; the columns are already there.
-- ============================================================

SET NAMES utf8mb4;

ALTER TABLE `products`
  ADD COLUMN `clean_title` VARCHAR(255) NULL DEFAULT NULL
    COMMENT 'Spam stripped, duplicate words removed — used for H1 / card / alt (SEO/GEO audit 2026-12-04)' AFTER `slug`,
  ADD COLUMN `h1` VARCHAR(120) NULL DEFAULT NULL
    COMMENT 'Keyword-rich H1, no price, max 80 chars — never the raw feed title' AFTER `clean_title`,
  ADD COLUMN `seo_title` VARCHAR(70) NULL DEFAULT NULL
    COMMENT '50-60 chars, keyword first, price + discount, brand last' AFTER `h1`,
  ADD COLUMN `seo_description` VARCHAR(170) NULL DEFAULT NULL
    COMMENT '145-160 chars' AFTER `seo_title`,
  ADD COLUMN `seo_keywords` VARCHAR(255) NULL DEFAULT NULL
    COMMENT '5-8 deduped keywords, comma-separated' AFTER `seo_description`;
