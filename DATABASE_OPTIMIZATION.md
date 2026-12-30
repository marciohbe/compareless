# DATABASE_OPTIMIZATION.md — Otimizações MySQL (Percona 5.7.44-48)

## 1. Alterações Aplicadas (Zero-Downtime em `products`)

### A. Tabela Sidecar `product_url_lookup`
- **Migration:** `sql/perf-sidecar-url-lookup-2026-12-30.sql`
- **Rollback:** `sql/rollback-perf-sidecar-url-lookup-2026-12-30.sql`
- **Backfill:** `scripts/backfill_product_url_lookup.php --batch=10000 --sleep-ms=10` (`1.711.183` linhas em **`73,64s`**, zero lock na tabela `products` de `4,0 GB`).
- **Motivo:** A consulta de ingestão `WHERE product_url IN (...)` fazia **Full Table Scan de `1.505.154` linhas (`2,8 GB`)** 4 vezes por arquivo de 1.000 links (`108–253s`/lote).
- **`EXPLAIN` Antes vs Depois:**
  - **Antes:** `type=ALL`, `key=NULL`, `rows=1505154`, `Extra="Using where"`
  - **Depois:** `lut: type=ref, key=PRIMARY, key_len=16, rows=1, Extra="Using where; Using index"` → `p: type=eq_ref, key=PRIMARY, rows=1` (`1,03 ms`).
- **Resultado real em lotes de 1.000 links (`dhgate_batch_0013`–`0018`):**
  - `0014`: `6,24s` · `0015`: `4,57s` · `0016`: `2,76s` · `0017`: `2,30s` · `0018`: `2,07s` · `0013` (recuperado): `2,07s`.
  - Redução de **`~150s` → `2,07s`** (**~72× mais rápido**).
- **Manutenção contínua:** `upsertDhgateBatch()` sincroniza `product_url_lookup` automaticamente para cada produto inserido/atualizado.

### B. Enriquecimento da Tabela Pequena `affiliate_verified_products` (`12,4 MB` → `18.000` linhas)
- **Migration:** `sql/perf-avp-optimization-2026-12-30.sql` (executada em **`1,71s`**).
- **Rollback:** `sql/rollback-perf-avp-optimization-2026-12-30.sql`.
- **Adicionado:**
  - Colunas: `dhgate_id VARCHAR(64)`, `brand VARCHAR(150)`, `is_active TINYINT(1) NOT NULL DEFAULT 1`.
  - Índices: `idx_avp_dhgate_id`, `idx_avp_active_prio`, `idx_avp_active_cat_prio`, `idx_avp_active_price`, `idx_avp_active_rating`.
- **`EXPLAIN` `is_active=1` ordering:** `type=ref`, `key=idx_avp_active_prio`, `Extra="Using where; Using index"` (sem filesort).

### C. Projeção Enxuta (`PRODUCT_CARD_COLUMNS`)
- Removido `SELECT p.*` em `listProducts()`, `listCategoryArchive()`, `getRelatedProducts()` e `searchProductsWithCount()`. Evita tráfego/memória de `TEXT description`, `seo_title`, `seo_description`, `seo_keywords` nas listagens de 24 cards.
- Resultado SQL micro-bench:
  - `listProducts` (24 cards): `23,92 ms` → **`0,85 ms`**.
  - `listCategoryArchive` (24 cards): `15,30 ms` → **`0,66 ms`**.

### D. Motor de Pesquisa Híbrido (`includes/search_engine.php`)
- Interface plugável `CatalogSearchDriver` (pronta para Meilisearch/Typesense opcional no futuro).
- **SKU / DHgate ID numérico** (`>= 6` dígitos ou `DHG-...`) → lookup direto em `idx_avp_dhgate_id` (`12,5 ms` com cache de metadados).
- **Multi-termo `>= 3` chars** → `MATCH(avp.title) AGAINST(... IN BOOLEAN MODE)` com score de relevância + normalização de acentos.
- **Termos curtos `< 3` chars** → fallback `LIKE` com `LIMIT 300` e `MAX_EXECUTION_TIME(1500)`.
- **Cache de buscas populares:** `300s` (derrubou `/search?q=watch` de `286,0 ms` → **`139,0 ms`**).
- **Autocomplete:** `/api/search-suggest?q=...` (máx 8 itens compactos, zero exposição/mutação de token de afiliado).

## 2. Índices Redundantes em `products` (Somente Revisão — NÃO Removidos)
Documentados em `sql/perf-products-redundant-indexes-review-2026-12-30.sql` para avaliação manual posterior (`ALGORITHM=INPLACE, LOCK=NONE`):
- `idx_products_partner_active` (`partner_id, active`): cardinalidade `1, 1`.
- `idx_products_status_id` (`status, id`): `status` cardinalidade `1`; `id` já é `PRIMARY KEY`.
- `idx_products_commission_tier` (`commission_tier`): cardinalidade `7`.
- `idx_products_priority_weight` (`priority_weight`): cardinalidade `7`.
- `idx_products_active_discount` (`active, discount_pct`): `active` cardinalidade `1`.

## 3. Recomendações Futuras (VPS / Escala)
- `OPcache` no HostGator está ativo (`opcache.enable=1`, `128 MB`). Em VPS futura, recomenda-se `opcache.memory_consumption=256`, `opcache.max_accelerated_files=20000`, `opcache.validate_timestamps=0` (com reload no deploy) e ativação de Redis local (`REDIS_HOST=127.0.0.1` no `.env`).
