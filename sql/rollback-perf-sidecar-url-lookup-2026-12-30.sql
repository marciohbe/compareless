-- ============================================================
-- Rollback for sql/perf-sidecar-url-lookup-2026-12-30.sql
-- Safe: drops only the auxiliary lookup table (zero impact on products).
-- ============================================================
DROP TABLE IF EXISTS `product_url_lookup`;
