# GEO Analysis & Readiness Report — finds.mrhubcompara.com

**Date:** 2026-12-09
**Target:** `https://finds.mrhubcompara.com/`
**Skill Applied:** `seo-geo` (AI Overviews, ChatGPT Search, Perplexity, Bing Copilot)

---

## 1. GEO Readiness Score

| Category | Weight | Before | After | Key Improvement |
|---|---:|---:|---:|---|
| **Citability Score** | 25% | 45/100 | **90/100** | Added 134–167 word self-contained factual passages & HTML data tables on Home, Category, and Product pages |
| **Structural Readability** | 20% | 68/100 | **94/100** | Question-based `<h2>`/`<h3>` headings, `<time>` freshness tags, clean `H1->H2->H3` hierarchy |
| **Multi-Modal & Rich Media** | 15% | 70/100 | **88/100** | Added `image` to `ItemList` JSON-LD, `SpeakableSpecification`, explicit `width`/`height` + `fetchpriority="high"` |
| **Authority & Brand Signals** | 20% | 55/100 | **85/100** | Enriched `Organization` (`@id`, `publishingPrinciples`, `knowsAbout`, `contactPoint`), visible verification timestamps, transparent affiliate/methodology disclosures |
| **Technical Accessibility** | 20% | 82/100 | **98/100** | 100% PHP SSR, updated `llms.txt` for 1.17M+ catalog & 7 XML tiers, expanded `robots.txt` AI search permissions, `max-snippet:-1` |
| **Overall GEO Score** | **100%** | **63/100** | **91/100** | **+28 points** |

---

## 2. Platform Breakdown

| AI Platform | Score | Primary Citation Drivers Covered |
|---|---:|---|
| **Google AI Overviews** | **92/100** | Fast SSR (`0.12s` TTFB), `max-snippet:-1`, `SpeakableSpecification`, 134–167w answer blocks, `Product` + `BreadcrumbList` + `ItemList` JSON-LD |
| **Perplexity** | **90/100** | Explicit `PerplexityBot` allowance, structured comparative HTML tables, objective USD price/discount facts, live category price ranges |
| **ChatGPT Search** | **88/100** | `GPTBot` + `OAI-SearchBot` + `ChatGPT-User` allowed, updated `/llms.txt`, `Organization` entity schema, clear "What is / What it is NOT" definitions |
| **Bing Copilot** | **91/100** | Bing verification meta (`msvalidate.01`), sharded 50k-URL `sitemap.xml`, `Product` offers + `priceValidUntil` + `availability` |

---

## 3. AI Crawler Access Status (`robots.txt`)

- **Allowed for AI Search & Citations:** `Googlebot`, `Bingbot`, `GPTBot`, `OAI-SearchBot`, `ChatGPT-User`, `ClaudeBot`, `anthropic-ai`, `PerplexityBot`, `Google-Extended`, `Applebot-Extended`, `Meta-ExternalAgent`, `cohere-ai`.
- **Training Crawler (`CCBot`):** Explicitly configurable (`Allow: /` kept by default; can be switched to `Disallow: /` if training-only opt-out is desired without affecting search bots).
- **Blocked Internal/Duplicate Paths:** `/cron/`, `/scripts/`, `/admin/`, `/includes/`, `/config/`, `/tools/`, `/logs/`, `/design-system/`, `/search`, and query-parameter filter permutations.

---

## 4. `llms.txt` Status

- **Before:** Outdated (referenced `5,000` URLs/sitemap, `cron/sync_dhgate.php` API-only sync, `15-day` deactivation, and omitted `/produto/{slug}`).
- **After:** Fully synchronized with production (`1,169,349+` verified USD products, 7 DHgate XML tiers A–G, `/produto/{slug}` canonical URLs, `50,000` URLs per sitemap shard, `out_of_stock` status preservation, and explicit citation rules).

---

## 5. Brand Mention & Entity Analysis (Off-Site Next Steps)

Because off-site brand mentions correlate ~3x more strongly with AI citations than backlinks alone:
1. Create and link verified social/brand profiles in `organizationLd()['sameAs']` (YouTube deal-review channel, X/Twitter, Reddit/community presence).
2. Publish periodic original price-trend roundups (e.g., quarterly DHgate electronics markdown benchmarks from `price_history`) for unique data citability.

---

## 6. Server-Side Rendering (SSR) Check

- **Result:** **100% SSR (PHP 8.3)**. Zero client-side hydration required for titles, prices, product specifications, tables, FAQ answers, or JSON-LD. JavaScript (`assets/js/main.js`) is strictly progressive enhancement (sticky header class, mobile filter drawer, carousel scroll buttons).

---

## 7. Top 5 Highest-Impact Changes Implemented

1. **134–167 Word Self-Contained Answer Blocks:** Added `buildProductGeoSummary()` and `buildCategoryGeoSummary()` in `includes/seo.php`, plus a 145-word entity definition block on Home (`templates/home.php`).
2. **Structured Comparative HTML `<table>` Blocks:** Added live category price/deal summary tables (`min`, `avg`, `max` USD cached 24h in `catalog_stats_cache.json`) and PDP Key Facts tables.
3. **Question-Based `<h2>` / `<h3>` Headings & `<time>` Freshness:** Added natural-query headings and ISO `<time datetime="...">` last-verified markers across Home, Category, Product, About, and How-it-Works.
4. **Updated `llms.txt` & `robots.txt`:** Aligned machine-readable guidance with the 1.17M-product `/produto/{slug}` architecture and added `/scripts/` disallow + `anthropic-ai`/`cohere-ai` directives + `max-snippet:-1`.
5. **Enriched JSON-LD Graph:** Upgraded `Organization` (`@id`, `publishingPrinciples`, `knowsAbout`), `WebPage` + `SpeakableSpecification`, `CollectionPage` (`dateModified`, `numberOfItems`), and `ItemList` (including `image`).
