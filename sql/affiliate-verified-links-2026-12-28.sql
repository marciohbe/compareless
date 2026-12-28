-- ============================================================
-- MrHub Compara (finds.mrhubcompara.com)
-- Verified DHgate Affiliate Links Queue & Visibility Gate
-- MySQL 5.7+ / MariaDB 10.4+ | InnoDB | utf8mb4
--
-- Purpose:
--   1. Zero-downtime gate: NO ALTER TABLE on the 1.69M-row products table.
--   2. Only products present in `affiliate_verified_products` are visible
--      on the storefront, search, category stats cache, and sitemap.
--   3. Deduplicates by normalized Original Link hash (1 visible ad per URL).
-- ============================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `affiliate_link_jobs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `job_id` CHAR(36) NOT NULL,
  `status` ENUM('queued', 'processing', 'completed', 'failed') NOT NULL DEFAULT 'queued',
  `filename` VARCHAR(255) NOT NULL,
  `original_filename` VARCHAR(255) NULL DEFAULT NULL,
  `storage_path` VARCHAR(500) NOT NULL,
  `detected_format` VARCHAR(16) NULL DEFAULT NULL,
  `file_size` INT UNSIGNED NOT NULL DEFAULT 0,
  `rebuild_sitemap` TINYINT(1) NOT NULL DEFAULT 0,
  `total_rows` INT UNSIGNED NOT NULL DEFAULT 0,
  `valid_rows` INT UNSIGNED NOT NULL DEFAULT 0,
  `matched_urls` INT UNSIGNED NOT NULL DEFAULT 0,
  `new_verified` INT UNSIGNED NOT NULL DEFAULT 0,
  `updated_products` INT UNSIGNED NOT NULL DEFAULT 0,
  `duplicates_skipped` INT UNSIGNED NOT NULL DEFAULT 0,
  `missing_urls` INT UNSIGNED NOT NULL DEFAULT 0,
  `price_updated` INT UNSIGNED NOT NULL DEFAULT 0,
  `image_updated` INT UNSIGNED NOT NULL DEFAULT 0,
  `error_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `unmatched_sample` JSON NULL,
  `error_message` TEXT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `started_at` DATETIME NULL DEFAULT NULL,
  `finished_at` DATETIME NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_alj_job_id` (`job_id`),
  KEY `idx_alj_status_created` (`status`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `affiliate_verified_products` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `product_id` BIGINT UNSIGNED NOT NULL,
  `url_hash` BINARY(16) NOT NULL COMMENT 'UNHEX(MD5(normalized Original Link))',
  `original_url` VARCHAR(1000) NOT NULL,
  `affiliate_link` VARCHAR(1000) NOT NULL COMMENT 'Promotion Long Link (unique L... token)',
  `affiliate_short_link` VARCHAR(255) NULL DEFAULT NULL COMMENT 'Promotion Short Link (sale.dhgate.com)',
  `price_usd` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `discount_pct` TINYINT UNSIGNED NULL DEFAULT NULL,
  `priority_weight` TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `rating` DECIMAL(3,2) NULL DEFAULT NULL,
  `sales` INT UNSIGNED NULL DEFAULT NULL,
  `category_id` INT UNSIGNED NOT NULL,
  `partner_id` INT UNSIGNED NOT NULL,
  `title` VARCHAR(255) NOT NULL DEFAULT '',
  `source_job_id` CHAR(36) NULL DEFAULT NULL,
  `verified_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_avp_product_id` (`product_id`),
  UNIQUE KEY `uk_avp_url_hash` (`url_hash`),
  KEY `idx_avp_prio` (`priority_weight`, `discount_pct`, `product_id`),
  KEY `idx_avp_cat_prio` (`category_id`, `priority_weight`, `discount_pct`, `product_id`),
  KEY `idx_avp_cat_price` (`category_id`, `price_usd`, `product_id`),
  KEY `idx_avp_price` (`price_usd`, `product_id`),
  KEY `idx_avp_partner_prio` (`partner_id`, `priority_weight`, `discount_pct`, `product_id`),
  KEY `idx_avp_rating` (`rating`, `priority_weight`, `discount_pct`, `product_id`),
  KEY `idx_avp_discount` (`discount_pct`, `product_id`),
  KEY `idx_avp_verified_at` (`verified_at`),
  KEY `idx_avp_source_job` (`source_job_id`),
  FULLTEXT KEY `ft_avp_title` (`title`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
