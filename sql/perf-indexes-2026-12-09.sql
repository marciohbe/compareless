-- ============================================================
-- MrHub Compara — sql/perf-indexes-2026-12-09.sql
-- High-scale composite indexes for 1M+ product catalog
-- ============================================================
SET NAMES utf8mb4;

ALTER TABLE `products`
  ADD KEY `idx_products_status_priority_id` (`status`, `priority_weight`, `discount_pct`, `id`),
  ADD KEY `idx_products_cat_status_priority` (`category_id`, `status`, `priority_weight`, `discount_pct`),
  ADD KEY `idx_products_status_id` (`status`, `id`);
