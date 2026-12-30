# PERFORMANCE_REPORT.md — MrHub Compara (`finds.mrhubcompara.com`)

**Data:** 2026-12-30
**Medições:** Reais, executadas contra produção (`https://finds.mrhubcompara.com`) e Percona MySQL `5.7.44-48` antes e depois das otimizações.

## 1. Tabela Comparativa Principal

| Indicador | Antes | Depois | Melhoria |
|---|---|---|---|
| Tempo de abertura (`/`, CF edge) | `306,7 ms` (`DYNAMIC`) | **`94,8 ms`** (`HIT`) | **-69,1%** |
| Tempo de categoria (`/category/electronics`) | `136,0 ms` (`EXPIRED`) | **`78,8 ms`** (`HIT`) | **-42,1%** |
| Tempo de produto (`/produto/{verified}`) | `385,6 ms` (`DYNAMIC`) | **`79,3 ms`** (`HIT`) | **-79,4%** |
| Tempo de parceiro (`/partner/dhgate`) | `241,8 ms` (`DYNAMIC`) | **`74,1 ms`** (`HIT`) | **-69,4%** |
| Tempo de institucional (`/about`) | `103,0 ms` (`DYNAMIC`) | **`88,3 ms`** (`HIT`) | **-14,3%** |
| Tempo de pesquisa (`/search?q=watch`) | `286,0 ms` (`no-store`) | **`139,0 ms`** (data cache HIT, HTML `private, no-store`) | **-51,4%** |
| TTFB sitemap (`/sitemap.xml`) | `113,2 ms` (`REVALIDATED`) | **`88,3 ms`** (`HIT`) | **-22,0%** |
| Ingestão de 1.000 links (`dhgate_batch_*.csv`) | `108,3s – 253,0s` (~`150s` avg) | **`2,07s – 6,24s`** (`2,07s` warm) | **~72× mais rápido** |
| SQL Home (`listProducts` default 24) | `23,92 ms` | **`0,85 ms`** | **-96,4%** |
| SQL Categoria 1 (`listCategoryArchive` 24) | `15,30 ms` | **`0,66 ms`** | **-95,7%** |
| SQL Match URL ingestão (`product_url_lookup`) | `Full scan 1.505.154 rows` | **`1,03 ms` (`type=ref`, `rows=1`)** | **> 1.000× menos I/O** |
| CSS transferido (`style.css` → `style.min.css`) | `68.744 B` raw / `22.864 B` gzip | **`53.709 B` raw / `18.565 B` gzip** | **-21,9% raw / -18,8% gzip** |
| Consultas SQL em CF/HTML cache HIT | `6+` queries/request | **`0` queries / `0` conexões MySQL** | **-100% em HIT** |
| Memória PHP (pico, CLI probe) | N/D (antes) | **`6 MB`** (limite `512M`) | Baixíssimo |
| Integridade dos links de afiliados | 100% (`L...` token) | **100% (`MISMATCH=0` em `18.000` produtos)** | **Preservado** |
| Integridade dos cookies controlados pelo site | Sem `Set-Cookie` público | **Sem `Set-Cookie` público; cookies sensíveis forçam `BYPASS`** | **Preservado** |
| Rastreamento de cliques / GTM / Clarity | Ativo | **100% preservado (`GTM-KBX2LM8Z`, `zvrzac71mf`, `rel="sponsored noopener noreferrer"`)** | **Preservado** |

## 2. Core Web Vitals & Frontend
- **LCP:** Preload explícito da imagem principal no PDP (`<link rel="preload" as="image" fetchpriority="high">`) e `loading="eager" fetchpriority="high"` nas thumbnails acima da dobra do spotlight na Home.
- **CLS:** Dimensões explícitas (`width`/`height`) mantidas em todos os `<img>` de cards, spotlight e PDP.
- **INP / JS:** Autocomplete de busca com debounce `250 ms` + `AbortController` para cancelar requisições obsoletas. `main.js` segue com `defer` (`2.585 B` gzip).
- **Nota sobre métricas de campo (RUM):** Valores de LCP/INP/CLS de usuários reais não são inventados aqui; acompanhe no Google Search Console / CrUX após acúmulo de tráfego.

## 3. Recuperação Operacional
- Backfill zero-lock concluído em **`73,64s`** (`1.711.183` registros em `product_url_lookup`).
- Todos os **6 lotes represados** (`dhgate_batch_0013` a `0018`, incluindo recuperação do `0013` que havia travado em `2026-12-29 20:27:50`) foram concluídos com **`0` erros**, elevando o catálogo verificado ativo para **`18.000` produtos** (`19/19` jobs `completed`).
- Sitemap reconstruído automaticamente em **`0,27s–0,56s`** (`10` arquivos).
- Worker agendado a cada `15 min` (`*/15 * * * *`) com `flock` e auto-recovery de jobs travados (`> 45 min`).

## 4. Nota Importante sobre Comissões
Os testes técnicos confirmam **integridade técnica** do rastreamento (links oficiais `L...` intactos, `rel="sponsored noopener noreferrer"`, headers `Cache-Control` seguros, isolamento entre visitantes). **A confirmação efetiva de atribuição e comissões depende exclusivamente do painel oficial do DHgate (`Data Report` / `Media and Tracking`).**
