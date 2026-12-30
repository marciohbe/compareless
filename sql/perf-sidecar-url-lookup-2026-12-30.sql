-- ============================================================
-- MrHub Compara (finds.mrhubcompara.com)
-- sql/perf-sidecar-url-lookup-2026-12-30.sql
-- Zero-downtime sidecar hash lookup table for products.product_url
--
-- Purpose:
--   Eliminates the 1.5M-row (2.8 GB) FULL TABLE SCAN in
--   processAffiliateLinkJob() when matching DHgate batch URLs.
--   NO ALTER TABLE is executed on `products`.
-- MySQL 5.7+ / MariaDB 10.4+ | InnoDB | utf8mb4
-- ============================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `product_url_lookup` (
  `url_hash` BINARY(16) NOT NULL COMMENT 'UNHEX(MD5(normalized Original Link))',
  `product_id` BIGINT UNSIGNED NOT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `priority_weight` TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `has_tier` TINYINT(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`url_hash`, `product_id`),
  KEY `idx_pul_product` (`product_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
