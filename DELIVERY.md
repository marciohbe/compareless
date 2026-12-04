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
  JSON-LD Product (USD), WebSite, Organization, FAQ per category.
- `includes/awin_api.php` — verified feed endpoint + `cread.php` deep link, streaming JSONL
  parser (memory-safe), `mapFeedRow()` with allowlist + quality validation.
- `cron/sync_awin.php` — CLI + `?token=` protection, `--dry-run`, `--partner=90689`,
  `--limit=`, `--file=` (local JSONL), 12s sleep between partners, max 500/partner/run,
  discount > 85% rejected, stale products deactivated after 15 days, sitemap regeneration.
- `tools/test_awin.php` + `tools/sample_feed.jsonl` — DEMO feed (5 DHgate-style products,
  en_SG); tests the parser with **no Awin credentials and no database**.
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
- No real credentials anywhere; `grep` for the placeholder constants confirms it.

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
