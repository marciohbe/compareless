-- ============================================================
-- MrHub Compara — mrhubcompara.com
-- database.sql
-- MySQL 8.0+ / MariaDB 10.4+ | InnoDB | utf8mb4
-- Hosting: HostGator / cPanel (phpMyAdmin)
-- Audience: Asia (Singapore / Malaysia / Philippines)
-- Prices: USD | Language: English (en_SG)
--
-- HOW TO USE:
-- 1. In cPanel, create the database and MySQL user.
-- 2. In phpMyAdmin, import this file.
-- 3. Set the database name in config/config.php
--    to the name created in cPanel (e.g. user_mrhubcompara).
-- 4. Partners are an ALLOWLIST: only DHgate (90689) is seeded.
--    Adding a partner = one entry in config/config.php
--    (AWIN_PARTNERS) + one row here; the sync script loops
--    only the allowlist and skips any other advertiser.
-- ============================================================

SET NAMES utf8mb4;
SET time_zone = '+00:00';
SET sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION';

CREATE DATABASE IF NOT EXISTS `mrhubcompara_db`
  DEFAULT CHARACTER SET utf8mb4
  DEFAULT COLLATE utf8mb4_unicode_ci;

USE `mrhubcompara_db`;

-- ============================================================
-- 1. partners — Awin advertisers (ALLOWLIST)
-- ============================================================
CREATE TABLE IF NOT EXISTS `partners` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `awin_advertiser_id` INT UNSIGNED NOT NULL COMMENT 'Awin advertiser ID, e.g. 90689 = DHgate',
  `name` VARCHAR(150) NOT NULL,
  `slug` VARCHAR(150) NOT NULL,
  `locale` VARCHAR(10) NOT NULL DEFAULT 'en_SG' COMMENT 'Feed locale, e.g. en_SG',
  `commission_note` VARCHAR(255) NULL DEFAULT NULL COMMENT 'e.g. 2%-51%, 30-day cookie',
  `active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_partners_awin_id` (`awin_advertiser_id`),
  UNIQUE KEY `uk_partners_slug` (`slug`),
  KEY `idx_partners_active` (`active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- 2. categories — 8 seed categories for Asian shoppers
-- ============================================================
CREATE TABLE IF NOT EXISTS `categories` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(100) NOT NULL,
  `slug` VARCHAR(100) NOT NULL,
  `description_seo` VARCHAR(255) NOT NULL,
  `guide_text` TEXT NOT NULL COMMENT 'Rich guide text for SEO/GEO, answering real shopper questions',
  `keywords_api` JSON NOT NULL COMMENT 'Keywords used to map Awin feed rows to this category',
  `sort_order` INT UNSIGNED NOT NULL DEFAULT 0,
  `active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_categories_slug` (`slug`),
  KEY `idx_categories_active_order` (`active`, `sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- 3. products — Awin feed products (USD)
-- ============================================================
CREATE TABLE IF NOT EXISTS `products` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `awin_product_id` VARCHAR(100) NOT NULL COMMENT 'Feed field "id" (Google format)',
  `dhgate_id` VARCHAR(64) NULL DEFAULT NULL COMMENT 'Unique DHgate SKU/ID from XML feed <g:id>',
  `partner_id` INT UNSIGNED NOT NULL,
  `category_id` INT UNSIGNED NOT NULL,
  `category_slug` VARCHAR(100) NULL DEFAULT NULL COMMENT 'Denormalized category slug for fast queries',
  `title` VARCHAR(255) NOT NULL,
  `slug` VARCHAR(160) NOT NULL COMMENT 'Unique SEO slug: {clean-title}-{dhgate_id}',
  `clean_title` VARCHAR(255) NULL DEFAULT NULL COMMENT 'Spam stripped, duplicate words removed — used for H1 / card / alt (SEO/GEO audit 2026-12-04)',
  `h1` VARCHAR(120) NULL DEFAULT NULL COMMENT 'Keyword-rich H1, no price, max 80 chars — never the raw feed title',
  `seo_title` VARCHAR(70) NULL DEFAULT NULL COMMENT '50-60 chars, keyword first, price + discount, brand last',
  `seo_description` VARCHAR(170) NULL DEFAULT NULL COMMENT '145-160 chars',
  `seo_keywords` VARCHAR(255) NULL DEFAULT NULL COMMENT '5-8 deduped keywords, comma-separated',
  `price_usd` DECIMAL(10,2) NOT NULL,
  `original_price_usd` DECIMAL(10,2) NULL DEFAULT NULL,
  `discount_pct` TINYINT UNSIGNED NULL DEFAULT NULL COMMENT '0-85. Discounts >85% are rejected as unrealistic.',
  `commission_tier` CHAR(1) NULL DEFAULT NULL COMMENT 'DHgate commission tier: A (<4%) .. G (15-22%)',
  `priority_weight` TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Storefront priority weight: Tier G=7 .. Tier A=1',
  `commission_rate` DECIMAL(5,2) NULL DEFAULT NULL COMMENT 'Parsed commission % from <g:custom_label_0>',
  `brand` VARCHAR(150) NULL DEFAULT NULL,
  `image_url` VARCHAR(500) NULL DEFAULT NULL,
  `affiliate_link` VARCHAR(1000) NOT NULL COMMENT 'Awin deep link (aw_deep_link or cread.php)',
  `product_url` VARCHAR(1000) NULL DEFAULT NULL COMMENT 'Original advertiser product URL',
  `availability` VARCHAR(50) NULL DEFAULT NULL COMMENT 'e.g. in_stock',
  `rating` DECIMAL(3,2) NULL DEFAULT NULL COMMENT '0.00-5.00, only when the feed provides it',
  `sales` INT UNSIGNED NULL DEFAULT NULL COMMENT 'Only when the feed provides it',
  `description` TEXT NULL DEFAULT NULL,
  `specs` JSON NULL DEFAULT NULL,
  `active` TINYINT(1) NOT NULL DEFAULT 1,
  `status` ENUM('active', 'out_of_stock') NOT NULL DEFAULT 'active' COMMENT 'active or out_of_stock (avoids mass 404s)',
  `last_checked` DATETIME NULL DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_products_awin_partner` (`awin_product_id`, `partner_id`),
  UNIQUE KEY `uk_products_dhgate_id` (`dhgate_id`),
  UNIQUE KEY `uk_products_slug` (`slug`),
  KEY `idx_products_commission_tier` (`commission_tier`),
  KEY `idx_products_priority_weight` (`priority_weight`),
  KEY `idx_products_category_slug` (`category_slug`),
  KEY `idx_products_status` (`status`),
  KEY `idx_products_status_priority` (`status`, `priority_weight`, `discount_pct`),
  KEY `idx_products_status_priority_id` (`status`, `priority_weight`, `discount_pct`, `id`),
  KEY `idx_products_status_rating_prio` (`status`, `rating`, `priority_weight`, `discount_pct`),
  KEY `idx_products_status_prio_rating` (`status`, `priority_weight`, `rating`, `discount_pct`),
  KEY `idx_products_cat_status_priority` (`category_id`, `status`, `priority_weight`, `discount_pct`),
  KEY `idx_products_category_archive` (`category_id`, `status`, `active`, `priority_weight`, `discount_pct`, `id`),
  KEY `idx_products_cat_status_rating` (`category_id`, `status`, `rating`, `priority_weight`, `discount_pct`),
  KEY `idx_products_status_id` (`status`, `id`),
  KEY `idx_products_category_active_price` (`category_id`, `active`, `price_usd`),
  KEY `idx_products_partner_active` (`partner_id`, `active`),
  KEY `idx_products_active_discount` (`active`, `discount_pct`),
  KEY `idx_products_last_checked` (`last_checked`),
  KEY `idx_products_updated` (`updated_at`),
  FULLTEXT KEY `ft_products_title` (`title`),
  CONSTRAINT `fk_products_partner`
    FOREIGN KEY (`partner_id`) REFERENCES `partners` (`id`)
    ON UPDATE CASCADE ON DELETE RESTRICT,
  CONSTRAINT `fk_products_category`
    FOREIGN KEY (`category_id`) REFERENCES `categories` (`id`)
    ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- 4. price_history
-- ============================================================
CREATE TABLE IF NOT EXISTS `price_history` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `product_id` BIGINT UNSIGNED NOT NULL,
  `price` DECIMAL(10,2) NOT NULL,
  `collected_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_history_product_date` (`product_id`, `collected_at`),
  CONSTRAINT `fk_history_product`
    FOREIGN KEY (`product_id`) REFERENCES `products` (`id`)
    ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- 5. cron_logs
-- ============================================================
CREATE TABLE IF NOT EXISTS `cron_logs` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `run_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `partner_advertiser_id` INT UNSIGNED NULL DEFAULT NULL COMMENT 'NULL = whole run (all partners)',
  `products_new` INT UNSIGNED NOT NULL DEFAULT 0,
  `products_updated` INT UNSIGNED NOT NULL DEFAULT 0,
  `products_deactivated` INT UNSIGNED NOT NULL DEFAULT 0,
  `products_skipped` INT UNSIGNED NOT NULL DEFAULT 0,
  `errors` TEXT NULL DEFAULT NULL,
  `execution_time` DECIMAL(8,2) NULL DEFAULT NULL COMMENT 'Seconds',
  `status` ENUM('success','partial','error') NOT NULL DEFAULT 'success',
  PRIMARY KEY (`id`),
  KEY `idx_cron_run_at` (`run_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- SEED: partner allowlist — DHgate (90689) ONLY
-- ============================================================
INSERT INTO `partners` (`id`, `awin_advertiser_id`, `name`, `slug`, `locale`, `commission_note`, `active`) VALUES
(1, 90689, 'DHgate', 'dhgate', 'en_SG', '3%-60% commission (DHgate direct programme)', 1)
ON DUPLICATE KEY UPDATE
  `name` = VALUES(`name`),
  `locale` = VALUES(`locale`),
  `commission_note` = VALUES(`commission_note`),
  `active` = VALUES(`active`);

-- ============================================================
-- SEED: 8 categories
-- ============================================================
INSERT INTO `categories` (`id`, `name`, `slug`, `description_seo`, `guide_text`, `keywords_api`, `sort_order`, `active`) VALUES
(1, 'Electronics', 'electronics',
 'Electronics deals in Singapore, Malaysia & the Philippines: earbuds, smartwatches, speakers & gadgets at verified prices in USD. Compare now!',
 'Guide — Electronics: check battery life, warranty and seller ratings before you buy. Wireless earbuds should hold at least 4 hours per charge; smartwatches need to match your phone system (iOS or Android); and speakers sound best when the wattage fits the room. Compare USD prices across DHgate and our verified partners, look at the discount against the original price, and confirm shipping and import fees on the partner store before checkout.',
 '["phone", "smartphone", "tablet", "earbuds", "earphone", "headphone", "speaker", "camera", "smartwatch", "watch", "tv", "television", "drone", "gadget", "electronics", "audio", "charger", "cable", "power bank"]',
 1, 1),

(2, 'Fashion & Apparel', 'fashion-apparel',
 'Fashion deals in Singapore, Malaysia & the Philippines: dresses, jackets, shoes & outfits at verified prices in USD. Compare now!',
 'Guide — Fashion & Apparel: always check the size chart, not just S/M/L — Asian sizing often runs smaller than US or EU sizes. Read the fabric mix (cotton and linen breathe best in tropical heat), check return terms, and compare the same item across sellers. Dresses, jackets and shoes in this category are curated from DHgate and our verified partners with the discount shown against the original price.',
 '["dress", "shirt", "t-shirt", "jacket", "coat", "pants", "jeans", "skirt", "shoes", "sneaker", "clothing", "apparel", "fashion", "hoodie", "sweater", "blouse", "outfit"]',
 2, 1),

(3, 'Home & Living', 'home-living',
 'Home & living deals in Singapore, Malaysia & the Philippines: lighting, kitchen, bedding & decor at verified prices in USD. Compare now!',
 'Guide — Home & Living: measure your space before ordering furniture or lighting, and check the voltage (Singapore and Malaysia use 230V, Type G plugs; the Philippines uses 220V, Type A/B). Kitchen tools should be food-safe stainless steel or BPA-free plastic, and bedding sizes differ by country — confirm single, queen and king dimensions on the partner store before you buy.',
 '["furniture", "lamp", "lighting", "kitchen", "bedding", "curtain", "decor", "home", "garden", "storage", "chair", "table", "sofa", "pillow", "blanket"]',
 3, 1),

(4, 'Beauty & Health', 'beauty-health',
 'Beauty & health deals in Singapore, Malaysia & the Philippines: skincare, makeup, perfume & wellness at verified prices in USD. Compare now!',
 'Guide — Beauty & Health: check the ingredient list and expiry date, and patch-test new skincare before full use. Perfume and cosmetics should come sealed, with batch codes you can verify. Supplements are not a substitute for medical advice — check local regulations in Singapore, Malaysia and the Philippines before ordering, and confirm the price and shipping on the partner store.',
 '["beauty", "skincare", "makeup", "cosmetic", "perfume", "fragrance", "hair", "shampoo", "health", "wellness", "supplement", "vitamin", "cream", "serum"]',
 4, 1),

(5, 'Computers & Networking', 'computers-networking',
 'Computer deals in Singapore, Malaysia & the Philippines: laptops, keyboards, monitors & networking gear at verified prices in USD. Compare now!',
 'Guide — Computers & Networking: match the specs to the job — 8 GB of RAM is fine for browsing and office work, 16 GB is better for editing and gaming. Check the keyboard layout (US layout is most common in Asia), the warranty coverage for your country, and whether the charger plug fits your socket. Compare USD prices and discounts across DHgate and our verified partners before checkout.',
 '["laptop", "computer", "pc", "keyboard", "mouse", "monitor", "router", "networking", "ssd", "hard drive", "motherboard", "printer", "webcam", "graphics card"]',
 5, 1),

(6, 'Toys & Hobbies', 'toys-hobbies',
 'Toys & hobbies deals in Singapore, Malaysia & the Philippines: games, puzzles, RC toys & collectibles at verified prices in USD. Compare now!',
 'Guide — Toys & Hobbies: check the recommended age and safety marks before buying toys for children, and confirm batteries are included or not. RC toys and drones may be subject to local rules in Singapore, Malaysia and the Philippines — check weight limits and no-fly zones. Board games and puzzles make great gifts; compare prices and discounts across DHgate and our verified partners.',
 '["toy", "toys", "hobby", "game", "gaming", "puzzle", "doll", "lego", "building blocks", "rc", "board game", "collectible", "model kit"]',
 6, 1),

(7, 'Bags & Jewelry', 'bags-jewelry',
 'Bags & jewelry deals in Singapore, Malaysia & the Philippines: handbags, backpacks, rings & necklaces at verified prices in USD. Compare now!',
 'Guide — Bags & Jewelry: check the material (genuine leather vs. PU leather), the lining, and the strap length before you buy a bag. For jewelry, confirm whether it is gold-plated, sterling silver or stainless steel, and whether it is hypoallergenic. Compare USD prices and discounts, and confirm the return policy on the partner store before checkout.',
 '["bag", "handbag", "backpack", "wallet", "jewelry", "jewellery", "ring", "necklace", "earring", "bracelet", "purse", "tote", "clutch"]',
 7, 1),

(8, 'Automotive', 'automotive',
 'Automotive deals in Singapore, Malaysia & the Philippines: car accessories, tools & parts at verified prices in USD. Compare now!',
 'Guide — Automotive: confirm the part fits your exact car make, model and year before ordering — a wrong fitment is the most common reason for returns. Car accessories such as dash cams need a compatible power source and memory card, and tyres must match your rim size and load rating. Compare USD prices and discounts across DHgate and our verified partners.',
 '["car", "automotive", "auto", "vehicle", "motorcycle", "tyre", "tire", "dash cam", "car accessory", "car charger", "seat cover", "car mat"]',
 8, 1)
ON DUPLICATE KEY UPDATE
  `name` = VALUES(`name`),
  `description_seo` = VALUES(`description_seo`),
  `guide_text` = VALUES(`guide_text`),
  `keywords_api` = VALUES(`keywords_api`);

-- End of database.sql
