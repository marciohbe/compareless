# CACHE_CONFIGURATION.md — Estratégia de Cache (Local + Cloudflare)

## 1. Camada Local (`includes/cache.php`)
- **Driver padrão:** `FileCache` atômico em `storage/cache/` (sharded em subpastas hexadecimais de 2 caracteres).
  - Motivo: no HostGator compartilhado, a extensão PHP `redis` está instalada, porém `127.0.0.1:6379` não está acessível (`redis_reachable=NO`).
- **Driver opcional Redis:** Ativado automaticamente em VPS apenas se `REDIS_HOST` estiver preenchido no `.env` e o servidor responder; fallback automático para `FileCache` em caso de erro.
- **Segurança & resiliência:**
  - Escrita atômica (`tmp` → `rename`).
  - Proteção contra *cache stampede* (`flock` + *stale-while-revalidate*).
  - Limite rígido de disco: **`150 MB`** (adequado ao disco `/home1/mar91464` em `90%`).
  - Limpeza automática probabilística + cron diário `43 5 * * *` (`cron/cleanup_cache.php`).
  - Isolamento por `host|locale|currency|namespace|sorted_params` via `SHA-256`.

## 2. TTLs Configurados (`includes/tracking_protection.php`)
| Conteúdo / Namespace | TTL | Observação |
|---|---:|---|
| Página inicial (`home`) | `600s` (10 min) | HTML + dados de vitrine |
| Categorias (`cat_{id}`) | `900s` (15 min) | Listagens paginadas até offset 240 |
| Parceiros (`partner`) | `900s` (15 min) | Listagem por loja |
| Produtos (`product`, `history`, `product_seo`) | `1800s` (30 min) | Somente produtos verificados |
| Produtos relacionados (`related`) | `900s` (15 min) | Por categoria excluindo ID atual |
| Pesquisas populares (`search`, `suggest`) | `300s` (5 min) | Somente camada de dados/JSON (HTML `/search` sempre `no-store`) |
| Institucionais/artigos (`about`, `how-it-works`, `privacy-policy`) | `86400s` (24 h) | Conteúdo estático |
| Sitemaps (`sitemap.php`) | `300s` índice / `31536000s immutable` shards versionados | Releases atômicas |
| Taxonomia (`categories`, `partners`) | `3600s` (1 h) | Evita `SELECT` repetidos |

## 3. Invalidação & Purge Seletivo
1. Ao concluir atualização em `processAffiliateLinkJob()`, o banco é atualizado primeiro.
2. `CatalogCache::instance()->flushNamespaces()` invalida `home`, `counts`, `search`, `suggest`, `related`, `product`, `html` e `cat_{id}` afetados.
3. `cfPurgeUrls()` (`includes/cloudflare_cache.php`) envia `POST /zones/1fb8c86776d7a483985bb9101dfa765a/purge_cache` com `{"files":[...]}` em lotes de até `30` URLs (máx `120`/execução), **nunca** `purge_everything`, e estritamente limitado ao host `finds.mrhubcompara.com`.

## 4. Cloudflare Ruleset (`http_request_cache_settings`)
- **Zona:** `mrhubcompara.com` (`1fb8c86776d7a483985bb9101dfa765a`, Free Website)
- **Ruleset ID:** `cae3746bb54a4175ab578c6cde61a277`
- **Backup pré-alteração:** `logs/cloudflare_ruleset_backup_20261230.json`
- **Ordem das regras (a última regra correspondente vence no Cloudflare):**
  1. `c6e7a7a39a7d4d2c93bdda2a0960c341` *(preservada, outros subdomínios)*
  2. `1c524bfdb5a348b3a1cafaa2418a1451` *(preservada, outros subdomínios)*
  3. **`finds_cache_public_catalog`** *(escopo `http.host eq "finds.mrhubcompara.com"`)*: `GET` em `/`, `/page/*`, `/produto/*`, `/category/*`, `/partner/*`, `/about`, `/how-it-works`, `/privacy-policy` sem cookies sensíveis → `cache: true`, `edge_ttl: respect_origin`, `browser_ttl: respect_origin`.
  4. **`finds_cache_sitemaps_robots`** *(escopo `finds.mrhubcompara.com`)*: `GET` em `/robots.txt`, `/llms.txt`, `*.xml`, `/sitemaps/*` → `cache: true`, `edge_ttl: respect_origin`, `browser_ttl: respect_origin`.
  5. **`finds_bypass_sensitive`** *(ÚLTIMA regra — prioridade máxima absoluta, escopo `finds.mrhubcompara.com`)*: método ≠ `GET`/`HEAD`, `/api/*`, `/cron/*`, `/search*`, `/go/*`, `/out/*`, `/click/*`, `/track/*`, `/redirect/*`, cookies `PHPSESSID`/`admin`/`aff_`/`mrhub_`, header `Authorization`, query params `utm_`, `gclid=`, `fbclid=`, `msclkid=`, `subid=`, `click_id=`, `token=`, `f=` → **`cache: false` (BYPASS)**.

- Nenhuma alteração foi feita em DNS, SSL, WAF, firewall ou proteção contra bots.
