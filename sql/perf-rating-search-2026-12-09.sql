-- ============================================================
-- MrHub Compara — sql/perf-rating-search-2026-12-09.sql
-- Composite indexes for rating-prioritized storefront & search
-- ============================================================
SET NAMES utf8mb4;

ALTER TABLE `products`
  ADD KEY `idx_products_status_rating_prio` (`status`, `rating`, `priority_weight`, `discount_pct`),
  ADD KEY `idx_products_status_prio_rating` (`status`, `priority_weight`, `rating`, `discount_pct`),
  ADD KEY `idx_products_cat_status_rating` (`category_id`, `status`, `rating`, `priority_weight`, `discount_pct`);
