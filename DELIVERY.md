# MrHub Compara — Delivery notes

**Domain:** mrhubcompara.com · **Stack:** PHP 8.1+ / MySQL, PDO, vanilla CSS/JS (no frameworks)
**Audience:** Singapore, Malaysia, Philippines — English UI, USD prices, Asia/Singapore timezone
**Design:** modern & elegant — ivory background, charcoal-navy header, gold accent (#C5A880),
Playfair Display headings + Inter body. Deliberately NOT the MaxPet green/orange.

## Files delivered

- `database.sql` — 5 tables (`partners`, `categories`, `products`, `price_history`, `cron_logs`),
  seeds: DHgate (90689) only + 8 categories with SEO descriptions, guide text and feed keywords.
- `config/config.php` — placeholders only; `AWIN_PARTNERS` allowlist (DHgate 90689),
  `getPDO()` singleton, curation rules, `PRODUCTS_PER_PAGE = 24`.
- `includes/helpers.php` — slugify, `formatPriceUSD()`, counterfeit blacklist, `mapFeedCategory()`.
- `includes/db.php` — categories, partners, products, price history, related deals.
- `includes/seo.php` — titles 50–60 / descriptions 145–160, hreflang en-SG/en-MY/en-PH/en-GB,
  JSON-LD Product (USD, no aggregateRating), WebSite, Organization, FAQ per category,
  ItemList on home/category, `buildDealSeo()` per-deal SEO fields, `categoryH1()`/`partnerH1()`.
- `includes/sitemap.php` — shared sitemap logic: index + shards, 5,000 URLs per
  `sitemap-deals-N.xml` file, chunked by product id ASC; physical-file writer.
- `includes/awin_api.php` — verified feed endpoint + `cread.php` deep link, streaming JSONL
  parser (memory-safe), `mapFeedRow()` with allowlist + quality validation + SEO fields.
- `cron/sync_awin.php` — CLI + `?token=` protection, `--dry-run`, `--partner=90689`,
  `--limit=`, `--file=` (local JSONL), 12s sleep between partners, max 500/partner/run,
  discount > 85% rejected, stale products deactivated after 15 days, sitemap regeneration
  (index + shards), SEO fields stored on insert and recomputed on update/backfill.
- `tools/test_awin.php` + `tools/sample_feed.jsonl` — DEMO feed (5 DHgate-style products,
  en_SG); tests the parser with **no Awin credentials and no database**.
- `tools/test_seo.php` — SEO/GEO test, no DB, no credentials (58 checks, 0 failures).
- `sql/seo-geo-2026-12-04.sql` — migration adding the five per-deal SEO columns.
- `docs/SEO-GEO-AUDIT-2026-12-04.md` — full before/after audit for the 2026-12-04 fixes.
- `index.php` — router: `/`, `/category/{slug}`, `/deal/{slug}`, `/partner/{slug}`,
  `/search?q=`, `/about`, `/how-it-works`, `/privacy-policy`, 404/410.
- `templates/` — header, footer, card, home, category, deal, partner, search, about,
  how-it-works, privacy-policy, 404, 410.
- `assets/css/style.css`, `assets/js/main.js` — vanilla, responsive.
- `.htaccess`, `robots.txt`, `sitemap.php`, `llms.txt`, `README.md` (full install guide).

## Verification performed

- `php -l` on every PHP file — all pass (see test output).
- `php tools/test_awin.php` — **4 products would be imported, 1 rejected**
  (demo smartwatch with a fake 92% discount, correctly refused by the >85% rule).
- `php tools/test_seo.php` — **58 checks, 0 failures** (SEO/GEO audit
  2026-12-04): demo `seo_title` 51–58 chars, `seo_description` 146–155 chars,
  H1 ≤ 80 and cleaned from spam, keywords 7–8, sitemap chunking
  0→0, 1→1, 5,000→1, 5,001→2, 12,345→3, 25,000→5 files.
- No real credentials anywhere; `grep` for the placeholder constants confirms it.
- **Not verified against live MySQL** (no server in this environment):
  the sitemap serving/writing and the cron upsert were lint-checked
  and unit-tested, not run against a real database.

## SEO/GEO audit 2026-12-04 — applying it on an existing install

1. Upload the changed files.
2. phpMyAdmin → Import → `sql/seo-geo-2026-12-04.sql` (run once).
3. Re-run the cron to backfill `seo_*` on existing products:
   `php cron/sync_awin.php --token=... --partner=90689`
4. Check `https://mrhubcompara.com/sitemap.xml` — it must now be an index
   listing `sitemap-pages.xml`, `sitemap-categories.xml`,
   `sitemap-partners.xml` and `sitemap-deals-1.xml`.
   Full before/after: `docs/SEO-GEO-AUDIT-2026-12-04.md`.

## What still needs the user (placeholders only — do NOT send them in chat)

1. **`AWIN_PUBLISHER_ID`** — Awin UI > Settings > API Credentials (ui.awin.com)
2. **`AWIN_API_TOKEN`** — same place (Bearer token; never share it in chat)
3. **`DB_NAME` / `DB_USER` / `DB_PASS`** — created in cPanel > MySQL Databases
4. **`CRON_TOKEN`** — generate with `openssl rand -hex 32` (also used for the dry-run test)

## Suggested order after upload

1. `php tools/test_awin.php` (no credentials needed) → expect 4 import / 1 reject.
2. Fill the 3 config values above.
3. `php cron/sync_awin.php --token=... --partner=90689 --dry-run --limit=10`
4. `php cron/sync_awin.php --token=... --partner=90689 --limit=500`
5. Schedule the daily cPanel cron (03:00 SGT) — command is in README.md.

## Notes / differences from MaxPet

- Same proven structure (config / includes / cron / templates / sitemap), adapted:
  Shopee GraphQL → Awin JSONL feed; BRL → USD; pt-BR → en_SG; pet niche → 8 Asian categories.
- No admin panel in this delivery (MaxPet has one); the `cron_logs` table + dry-run
  cover monitoring. Add one later if needed.
- The sample feed's first product carries a demo `aw_deep_link` with `awinaffid=DEMO`
  — it is DEMO data only; real links are built from the real Publisher ID.
