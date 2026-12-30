# PERFORMANCE_AUDIT.md — MrHub Compara (`finds.mrhubcompara.com`)

**Data da auditoria:** 2026-12-30
**Git HEAD base:** `b9450df` (`feat(affiliate): add verified DHgate link ingestion API, worker, and visibility gate`)
**Modo:** Auditoria inicial 100% read-only em produção (HTTP, Cloudflare Rulesets API, PHP, Percona MySQL, `EXPLAIN`, logs de CRON).

## 1. Ambiente & Restrições
- **PHP (HostGator):** `8.3.38` (`/usr/local/bin/ea-php83`), `memory_limit=512M`, `opcache.enable=1`, `opcache.memory_consumption=128` MB.
- **Extensões:** `Zend OPcache=YES`, `redis=YES` (daemon indisponível: `redis_reachable=NO`), `apcu=YES`, `zip=YES`, `mbstring=YES`, `memcached=NO`.
- **MySQL:** Percona Server `5.7.44-48` (`innodb_buffer_pool_size=4 GiB`, `max_connections=150`, `max_user_connections=25` compartilhado entre todos os sites, `query_cache_type=OFF`, `innodb_ft_min_token_size=3`, `sort_buffer_size=256 KB`, `tmp_table_size=256 MB`).
- **Disco `/home1/mar91464`:** `1.4T / 1.5T` (**90% utilizado**, `154G` livres) — exige limite rígido de cache em disco (`150 MB`).
- **Cloudflare:** Zona `mrhubcompara.com` (`1fb8c86776d7a483985bb9101dfa765a`), plano `Free Website`, `brotli=on`, `cache_level=aggressive`, `browser_cache_ttl=14400`.
- **Local (XAMPP):** PHP `8.2.12`, MySQL local desligado.

## 2. Estrutura do Banco (Pré-otimização)
| Tabela | Linhas (est./exato) | Dados | Índices | Total |
|---|---:|---:|---:|---:|
| `products` | ~1.505.154 est. | `2.818 MB` | `1.185,09 MB` | `4.003,09 MB` |
| `price_history` | ~1.784.786 est. | `80,63 MB` | `92,72 MB` | `173,35 MB` |
| `product_seo` | ~6.272 est. | `32,58 MB` | `1,02 MB` | `33,60 MB` |
| `affiliate_verified_products` | `12.000` exato | `6,52 MB` | `5,92 MB` | `12,44 MB` |
| `seo_content_updates` | ~50.758 est. | `2,52 MB` | `0 MB` | `2,52 MB` |
| `affiliate_link_jobs` | `19` (`13 completed`, `1 processing`, `5 queued`) | `0,02 MB` | `0,03 MB` | `0,05 MB` |

## 3. Mapa de Monetização (Preservação Obrigatória)
- **Links oficiais verificados:** `affiliate_verified_products.affiliate_link` (`Promotion Long Link` com token único `L{ObjectId}`) e `affiliate_short_link` (`sale.dhgate.com/...`).
- **Gate de visibilidade:** `index.php` e `sitemap_release.php` exibem apenas produtos presentes em `affiliate_verified_products`; não verificados redirecionam `302` para a categoria.
- **Endpoints/CRONs sensíveis:** `api/affiliate-links.php` (`upload`/`status`, auth fail-closed Bearer/X-API-Key), `cron/process_affiliate_links.php`, `scripts/import_dhgate.php`, `cron/sync_dhgate.php`, `cron/sync_awin.php`, `cron/seo_send_products.php`, `cron/seo_sync_results.php`.
- **Analytics/Tags preservados:** Google Tag Manager `GTM-KBX2LM8Z`, Microsoft Clarity `zvrzac71mf`, verificação Bing `msvalidate.01`.
- **Cookies:** Nenhuma rota pública emite `Set-Cookie`. Links externos mantêm `target="_blank" rel="sponsored noopener noreferrer"`.

## 4. Gargalos Identificados (`EXPLAIN` + Logs + Cloudflare)
1. **P0 — Full Table Scan na ingestão de links (`products.product_url IN (...)`):** `type=ALL`, `key=NULL`, `rows=1.505.154` (`2,8 GB`). Cada lote de 1.000 URLs levava `108–253s`; o job `d7ed3e42-f07f-44a6-8640-2441bc5a9878` (`dhgate_batch_0013.csv`) travou em `processing` às `2026-12-29 20:27:50` (limite de 30 min do HostGator).
2. **P0 — Sobrescrita de `products.affiliate_link` no CRON `04:17 BRT`:** `upsertDhgateBatch()` atualizava `affiliate_link` mesmo para produtos já verificados.
3. **P0 — Cloudflare Ruleset incompleto:** As regras antigas da zona não cobriam `/produto/`, `/partner/`, `/`, `/about`, `/how-it-works`, `/privacy-policy` (`CF-Cache-Status: DYNAMIC`), usavam `override_origin` e não tinham regra `BYPASS` para `/api/`, `/cron/`, `/search`, cookies ou parâmetros de rastreamento.
4. **P1 — Sem cache de aplicação/HTML:** Todas as requisições abriam conexão PDO (`max_user_connections=25`) e repetiam `getCategories()`, `getPartners()`, `listProducts()`, `topRated`, `MrHubSeoAdapter::findForProduct()`.
5. **P1 — Busca:** `MATCH(avp.title) AGAINST('+watch*' IN BOOLEAN MODE)` levou `168,11 ms` para 12k linhas (`Ft_hints: no_ranking`); termos curtos (`<3 chars`, ex.: `tv`) faziam `type=ALL`, `rows=11.101`; faltava busca por SKU/`dhgate_id`, cache popular e autocomplete.
6. **P1 — `SELECT p.*` excessivo e índices redundantes em `products` (`1,18 GB`).**
7. **P2 — Frontend & Higiene:** Thumbnails do spotlight acima da dobra usavam `loading="lazy"`; `style.css` não minificado (`66 KB` raw); `catalog_stats_cache.json` com ruído de ponto flutuante.

## 5. Observação Fora do Escopo
O primeiro `slug` verificado retornado na amostra do Tier G contém produto adulto (`sex-doll-...`). Não foi alterado neste trabalho de performance; recomenda-se revisão opcional de blacklist caso deseje filtrar esse segmento.
