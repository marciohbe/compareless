# AFFILIATE_TRACKING_VALIDATION.md — Validação de Rastreamento e Isolamento

**Data:** 2026-12-30
**Prioridade:** Preservação absoluta da monetização acima de qualquer otimização.

## 1. Política Implementada (`includes/tracking_protection.php`)
Classificação centralizada *fail-closed* executada no início de `index.php` e `api/affiliate-links.php`:
- Qualquer método ≠ `GET`/`HEAD` → `BYPASS`.
- Rotas sensíveis (`search`, `404`, `410`, `api`, `cron`, `go`, `out`, `click`, `track`, `redirect`, `webhook`, `postback`, `admin`) → `BYPASS`.
- Prefixos de URL sensíveis (`/api/`, `/cron/`, `/go/`, `/out/`, `/click/`, `/track/`, `/redirect/`, `/webhook/`, `/postback/`, `/admin/`) → `BYPASS`.
- Header `Authorization` ou `X-API-Key` → `BYPASS`.
- Cookies sensíveis (`PHPSESSID`, `sess`, `admin`, `auth`, `token`, `aff_`, `mrhub_`, `wordpress_`, `wp-`) ou resposta com `Set-Cookie` → `BYPASS`.
- Parâmetros de atribuição/rastreamento (`utm_*`, `gclid`, `fbclid`, `msclkid`, `ttclid`, `dclid`, `yclid`, `twclid`, `wbraid`, `gbraid`, `subid`, `sub_id`, `clickid`, `click_id`, `aff_id`, `affiliate_id`, `ref`, `referrer`, `f`, `pid`, `dspm`, `scm_id`, `resource_id`, `skuid`, `token`, `code`, `auth`, `session`, `sid`, `awc`) → `BYPASS`.
- Headers emitidos em `BYPASS`:
  - `Cache-Control: private, no-store, no-cache, must-revalidate`
  - `Pragma: no-cache`
  - `Expires: 0`

## 2. Blindagem no Banco e CRONs
- `includes/dhgate_xml_feed.php` → `upsertDhgateBatch()` atualizado com:
  ```sql
  affiliate_link = IF(EXISTS(SELECT 1 FROM affiliate_verified_products avp WHERE avp.product_id = products.id), products.affiliate_link, VALUES(affiliate_link))
  ```
- Verificação ao vivo no MySQL pós-migração e pós-processamento dos lotes `0013`–`0018`:
  - **`AFFILIATE_LINK_SYNC_MISMATCH = 0`** entre `products.affiliate_link` e `affiliate_verified_products.affiliate_link` nos **`18.000`** produtos verificados.

## 3. Testes Automatizados (`tools/test_performance_and_tracking.php`)
Executados com **PHP 8.2.12 local** e **PHP 8.3.38 (HostGator)**: **`24/24 PASS`** (`0` falhas), incluindo:
- Classificação `PUBLIC_CACHEABLE` (`/`, `/category`, `/produto`, `/about`).
- Classificação `BYPASS` (`search`, `utm_source`, `f=`, `PHPSESSID`, `aff_`, `/api/`, `Authorization`, `POST`).
- Isolamento de chaves de cache por parâmetros.
- Preservação byte-a-byte de `affiliate_link` oficial e `affiliate_short_link` através do cache atômico.
- Stampede guard (`remember()` executa produtor 1 vez em HIT).
- Invalidação seletiva por namespace.

Regressão zero nas suítes existentes:
- `tools/test_seo.php`: `59/59 PASS`
- `tools/test_xml_import.php`: `21/21 PASS`
- `tools/test_ui_templates.php`: `35/35 PASS`

## 4. Testes HTTP ao Vivo & Isolamento entre Visitantes
| Cenário | Status | `CF-Cache-Status` | `X-MrHub-Cache` | `Cache-Control` | `Pragma` | `Set-Cookie` |
|---|---:|---|---|---|---|---|
| `/` (limpo, pass 2) | 200 | `HIT` | `MISS` | `public, max-age=600, stale-while-revalidate=600` | — | nenhum |
| `/produto/{verified}` (Visitante A, sem cookie) | 200 | `HIT` | `MISS` | `public, max-age=1800, stale-while-revalidate=600` | — | nenhum |
| `/produto/{verified}` (Visitante B, `PHPSESSID=visitor_iso_test`) | 200 | `DYNAMIC` | `BYPASS-SENSITIVE_COOKIE` | `private, no-store, no-cache, must-revalidate` | `no-cache` | nenhum |
| `/` (`Cookie: PHPSESSID=visitorA_test_999`) | 200 | `DYNAMIC` | `BYPASS-SENSITIVE_COOKIE` | `private, no-store, no-cache, must-revalidate` | `no-cache` | nenhum |
| `/` (`?utm_source=perf_test`) | 200 | `DYNAMIC` | `BYPASS-TRACKING_QUERY_PARAM` | `private, no-store, no-cache, must-revalidate` | `no-cache` | nenhum |
| `/` (`?gclid=test123`) | 200 | `DYNAMIC` | `BYPASS-TRACKING_QUERY_PARAM` | `private, no-store, no-cache, must-revalidate` | `no-cache` | nenhum |
| `/` (`Authorization: Bearer fake_test_token`) | 200 | `DYNAMIC` | `BYPASS-AUTHORIZATION_HEADER` | `private, no-store, no-cache, must-revalidate` | `no-cache` | nenhum |
| `/search?q=watch` | 200 | `DYNAMIC` | `BYPASS-PRIVATE_ROUTE` | `private, no-store, no-cache, must-revalidate` | `no-cache` | nenhum |
| `/produto/{unverified}` (302) | 302 | `BYPASS` | `MISS` | `private, no-store, no-cache, must-revalidate` | `no-cache` | nenhum |
| `/api/affiliate-links/status` | 401 | `DYNAMIC` | — | `private, no-store, no-cache, must-revalidate` | `no-cache` | nenhum |

Comparação de HTML descomprimido entre Visitante A e Visitante B no PDP:
- Links DHgate encontrados: `3` (A) vs `3` (B) — **`links_identical = true`**.
- Exemplo preservado: `https://www.dhgate.com/product/factory-oral-sex-doll-sex-toys-for-men-japanese/196728977.html?f=bm|aff|yfaf|3807556|3807556_3808929_396482|L6b31a681e4b07471a5df16fc|`.
- `rel="sponsored noopener noreferrer"`: `true`.
- `GTM-KBX2LM8Z`: `true`.
- Microsoft Clarity (`zvrzac71mf`): `true`.

## 5. Aviso sobre Atribuição Real
Este relatório comprova a integridade técnica do rastreamento no site e na borda Cloudflare. A contabilização financeira final de cliques e comissões depende da confirmação do sistema oficial de atribuição da DHgate.
