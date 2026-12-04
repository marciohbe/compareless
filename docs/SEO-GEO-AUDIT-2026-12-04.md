# MrHub Compara — SEO/GEO Audit — 2026-12-04

**Scope:** `~/workspace/mrhubcompara/` (PHP 8.1+/MySQL, vanilla CSS/JS).
**What changed:** sitemap sharding, robots.txt params, per-deal SEO fields,
home title, keyword-rich H1s, `og:type`, GEO/ItemList JSON-LD.
**What did NOT change:** Awin allowlist (DHgate 90689 only), domain
(mrhubcompara.com), design, credentials (placeholders only).
**Verification:** `php -l` on every changed file, `php tools/test_awin.php`
(4 import / 1 reject), `php tools/test_seo.php` (58 checks, 0 failures).
Live MySQL was **not** available in this environment — the sitemap
serving/writing and the cron upsert were verified by lint + unit-style
tests only, not against a live database.

## Before / after

| # | Finding | Before | After |
|---|---|---|---|
| 1 | **Sitemap broken at scale** | `SITEMAP_MAX_URLS=10000`; `sitemap.php` and `cron generateSitemap()` did `LIMIT 10000` and silently truncated everything beyond it. The comment claimed splitting, but no split existed. | `SITEMAP_URLS_PER_FILE=5000` in `config/config.php`. `sitemap.xml` is now a **sitemap index** listing `sitemap-pages.xml`, `sitemap-categories.xml`, `sitemap-partners.xml` and `sitemap-deals-1.xml`, `-2.xml`, … — max 5,000 URLs per deals file, chunked deterministically by product `id ASC` (a price update never moves a product to another file; no URL missed or duplicated). Implemented in **both** places from one shared file: (a) `sitemap.php` serves the index / chunks dynamically from the live DB; (b) `cron/sync_awin.php` writes the physical files via `writeSitemapFiles()`. Shared logic lives in `includes/sitemap.php` (`sitemapChunkCount()`, `sitemapDealFileNames()`, `sitemapIndexXml()`, `sitemapDealsXml()`, `writeSitemapFiles()` — which also deletes stale `sitemap-deals-N.xml` files). `.htaccess` routes `^sitemap\.xml$` and `^sitemap-(pages\|categories\|partners\|deals-[0-9]+)\.xml$` to `sitemap.php`, with physical files winning when present (`RewriteCond !-f`). |
| 2 | **robots.txt param mismatch** | Blocked `/*?price=`, `/*?rating=`, `/*?ordem=`, `/*?pagina=`, `/*?q=` — but the real query params are `price_max`, `price_min`, `rating_min`, `partner_id`, `category_id`, `ordem`, `pagina`, `q`. Filter URLs could be crawled/indexed. | `robots.txt` now blocks all real filter/query variants: `price_max`, `price_min`, `rating_min`, `partner_id`, `category_id`, `ordem`, `pagina`, `q`, plus `/search`, `/cron/`, `/tools/`, `/admin/`, `/config/`, `/includes/`. `Allow: /` kept for Googlebot/Bingbot and all AI/GEO crawlers already listed (GPTBot, ChatGPT-User, OAI-SearchBot, PerplexityBot, ClaudeBot, Google-Extended, CCBot, Applebot-Extended, Meta-ExternalAgent). `Sitemap:` still points at `https://mrhubcompara.com/sitemap.xml` — now the index. |
| 3 | **Per-deal SEO weak / generic** | Deal title = `titleDeal()` truncating the raw feed title to 28 chars + price (keywords lost). H1 in `templates/deal.php` = raw feed title (long, spammy — the same flaw found in the MaxPet live audit). Keywords = category + partner + 40 chars of raw title. `productLd()` emitted `aggregateRating` with `sales` as `reviewCount` — misleading structured data (the feed has no review count). | New DB columns on `products` (`database.sql` + migration `sql/seo-geo-2026-12-04.sql`): `clean_title VARCHAR(255)`, `h1 VARCHAR(120)`, `seo_title VARCHAR(70)`, `seo_description VARCHAR(170)`, `seo_keywords VARCHAR(255)`. New `buildDealSeo()` in `includes/seo.php`: `clean_title` = `cleanTitle()` + spam stripped + duplicate words removed, max ~80 chars; `h1` = `clean_title` (keyword-rich, **no price**, max 80, never the raw feed title); `seo_title` = 50–60 chars, keyword first, price + discount, brand `\| MrHub Compara` last, never over 60; `seo_description` = 145–160 chars (benefit + price + discount + partner + “verified daily in USD for Singapore, Malaysia & the Philippines” + CTA, cut on a word boundary inside 145–160); `seo_keywords` = 5–8 deduped keywords (title 2-word phrases, brand, product_type, category + “deals”, partner + “deals”, “Singapore deals”). Computed in `mapFeedRow()` (`includes/awin_api.php`) and stored by `upsertProduct()` (`cron/sync_awin.php`) on INSERT, and recomputed on UPDATE when title/price/discount changed **or** when `seo_title` is still empty (backfill after the migration). `index.php` deal route uses the stored fields with fallback to `titleDeal()`/`descDeal()`. `templates/deal.php` H1, breadcrumb and image `alt` now use `h1`/`clean_title`; `templates/card.php` displays `clean_title` and uses it as image `alt`. `productLd()` no longer emits `aggregateRating` at all. |
| 4 | **Home title too long** | `Best Deals in Singapore, Malaysia & Philippines \| MrHub Compara` = 63 chars; `seoMeta()` truncated it to 60 and could cut the brand. | Home title is now `Deals in Singapore, Malaysia & Philippines \| MrHub Compara` = **58 chars**. Every hardcoded title in `index.php` was length-checked: all are ≤ 60 (home 58, category e.g. 57, partner 52, about 47, how-it-works 46, privacy 47, search 28, 404 30, 410 40). Indexable descriptions were checked too and lengthened where they landed under 145 after truncation (how-it-works 149, privacy 147, partner 154, home 146, about 147). Search (noindex), 404 and 410 descriptions stay short by design — those pages are not indexable. |
| 5 | **Weak H1s** | Category H1 = just the category name (“Electronics”). Partner H1 = just “DHgate deals”. | New `categoryH1()` / `partnerH1()` in `includes/seo.php` (e.g. “Electronics Deals in Singapore & Malaysia”, “DHgate Deals in Singapore & Malaysia”), used in `templates/category.php` and `templates/partner.php`. Home H1 was already good and is unchanged. |
| 6 | **OG type always “website”** | `seoMeta()` hardcoded `og:type` = `website`, even on deal pages. | `seoMeta()` gained an `$ogType` parameter (`website` default, validated to `website`/`product`). Deal pages pass `product` (`$ogType = 'product'` in the `index.php` deal route, plumbed through `templates/header.php`); every other page stays `website`. |
| 7 | **GEO** | `llms.txt`, FAQPage per category, BreadcrumbList, CollectionPage and WebSite SearchAction already existed; no ItemList on listing pages; search route passed empty keywords. | Kept `llms.txt` (last-updated date + sitemap-index/5,000-per-file note), FAQPage, BreadcrumbList, CollectionPage, WebSite SearchAction. Added `itemListLd()` in `includes/seo.php` and ItemList JSON-LD on the **home** page (deals shown) and **category** pages (products shown), each item with name + URL + USD price. Every route in `index.php` now passes non-empty keywords to `seoMeta()` (search included), and `templates/header.php` falls back to a default keyword set when none is supplied. |

## Files changed / added

**Changed**
- `config/config.php` — `SITEMAP_MAX_URLS` (10,000) replaced by `SITEMAP_URLS_PER_FILE` (5,000).
- `includes/seo.php` — `truncateToRange()`, `cleanDealTitle()`, `extractDealKeywords()`, `buildDealSeo()`, `titleDeal()`/`descDeal()` now use stored fields, `categoryH1()`, `partnerH1()`, `itemListLd()`, `seoMeta()` `$ogType` param, `productLd()` without `aggregateRating`.
- `includes/awin_api.php` — requires `seo.php`; `mapFeedRow()` computes and returns the five SEO fields.
- `cron/sync_awin.php` — requires `includes/sitemap.php`; `upsertProduct()` stores the SEO fields (insert + conditional recompute on update/backfill); `generateSitemap()` delegates to `writeSitemapFiles()`.
- `sitemap.php` — rewritten as a dynamic server for the index and all shards (shared logic in `includes/sitemap.php`).
- `.htaccess` — sitemap routes for the index and all shards.
- `robots.txt` — real filter/query params blocked.
- `llms.txt` — last-updated date + sitemap-index note.
- `index.php` — home title (58 chars), deal route (stored SEO + `og:type` product), category/partner H1 vars + ItemList, non-empty keywords on every route, longer how-it-works / privacy / partner descriptions.
- `templates/header.php` — `$ogType` plumbed through, 58-char default title, default keywords fallback.
- `templates/deal.php` — H1 / breadcrumb / image `alt` from `h1`/`clean_title`.
- `templates/card.php` — displays `clean_title`, image `alt` = `clean_title`.
- `templates/category.php` — keyword-rich H1 + ItemList JSON-LD.
- `templates/partner.php` — keyword-rich H1.
- `templates/home.php` — ItemList JSON-LD.
- `database.sql` — five SEO columns on `products`.
- `README.md`, `DELIVERY.md` — new sitemap structure, migration, backfill steps.

**Added**
- `includes/sitemap.php` — shared sitemap logic (index, shards, chunking, physical-file writer, stale-chunk cleanup).
- `sql/seo-geo-2026-12-04.sql` — migration adding the five columns (run once in phpMyAdmin).
- `tools/test_seo.php` — SEO/GEO test, no DB, no credentials (58 checks).
- `docs/SEO-GEO-AUDIT-2026-12-04.md` — this file.

## How to apply on the live site

1. Upload the changed files (or pull the branch once the parent pushes it).
2. phpMyAdmin → select the database → **Import** → `sql/seo-geo-2026-12-04.sql` → Go. (Run once; a second import fails with “Duplicate column name”, which just means the columns already exist.)
3. Re-run the cron so existing products get their `seo_*` fields backfilled:
   `php cron/sync_awin.php --token=YOUR_TOKEN --partner=90689`
4. Verify: `php tools/test_seo.php` (58 checks, 0 failures) and open
   `https://mrhubcompara.com/sitemap.xml` — it must be an index listing
   `sitemap-pages.xml`, `sitemap-categories.xml`, `sitemap-partners.xml`
   and `sitemap-deals-1.xml` (more `sitemap-deals-N.xml` files appear
   automatically once deals pass 5,000).

## Test results (2026-12-04, this environment)

- `php -l` on every changed PHP file — **no syntax errors**.
- `php tools/test_awin.php` — **4 import / 1 reject** (unchanged).
- `php tools/test_seo.php` — **58 checks, 0 failures**, including:
  demo products' `seo_title` 51–58 chars, `seo_description` 146–155 chars,
  H1 ≤ 80 chars, keywords 7–8, spammy-title H1 cleaned
  (“Hot Sale … Free Shipping Best Seller 2025 …” → “Wireless Bluetooth Earbuds Pro”),
  chunking 0→0, 1→1, 5,000→1, 5,001→2, 12,345→3, 25,000→5 files.
- **Not verified:** live MySQL (no server in this environment) — the
  sitemap serving/writing and the cron upsert SQL were lint-checked
  and unit-tested, but not run against a real database. The INSERT
  placeholder count in `upsertProduct()` was counted by hand and
  verified (22 placeholders / 22 params).
