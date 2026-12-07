# MrHub Compara — mrhubcompara.com

Deal comparison portal for Asia (Singapore, Malaysia, Philippines).
English UI, USD prices, timezone Asia/Singapore.
Stack: PHP 8.1+ / MySQL, PDO, vanilla CSS/JS — **no frameworks, no Tailwind**.
Affiliate source: **DHgate direct programme (Open Platform API)**
since 2026-12-07 (Awin rejected DHgate AID 90689; the Awin feed
integration remains for future partners) — allowlist only.
DHgate guide: `docs/DHGATE-DIRECT-API.md`.

> **No real credentials anywhere in this project.** Every secret is a
> placeholder in `config/config.php`. Never commit real credentials.

## What is inside

```
mrhubcompara/
├── config/config.php        # ALL settings + AWIN_PARTNERS allowlist (placeholders only)
├── database.sql             # MySQL 8 / MariaDB — partners, categories, products,
│                            #   price_history, cron_logs + seeds (DHgate 90689 only)
├── sql/seo-geo-2026-12-04.sql  # migration: per-deal SEO columns (run once, phpMyAdmin)
├── includes/
│   ├── helpers.php          # slugify, formatPriceUSD, blacklist, mapFeedCategory
│   ├── db.php               # queries: categories, partners, products, history
│   ├── seo.php              # titles 50-60, descriptions 145-160, hreflang,
│   │                        #   JSON-LD Product/WebSite/Organization/FAQ/ItemList,
│   │                        #   buildDealSeo() — per-deal seo_title/description/keywords/h1
│   ├── sitemap.php          # shared sitemap logic: index + 5,000-URL shards
│   ├── awin_api.php         # feed URL, cread.php deep link, JSONL streaming parser
│   └── dhgate_api.php       # DHgate direct API: OAuth refresh, router calls,
│                            #   item mapping, affiliate-link builder
├── cron/sync_awin.php       # daily sync — allowlist only, 12s between partners,
│                            #   max 500/partner/run, --dry-run, --partner=, --file=
│                            #   stores seo_* fields, regenerates the sharded sitemap
├── cron/sync_dhgate.php     # DHgate direct sync — same table/rules as Awin sync,
│                            #   --dry-run (?dry=1 on web), --limit=, --keywords=,
│                            #   --category=, --file= for offline testing
├── tools/
│   ├── test_awin.php        # parser test — NO credentials, NO database needed
│   ├── test_dhgate_map.php  # DHgate mapping test — NO credentials, NO database
│   ├── test_seo.php         # SEO/GEO test — NO credentials, NO database needed
│   ├── sample_feed.jsonl    # DEMO feed: 5 DHgate-style products (en_SG)
│   └── sample_dhgate.json   # DEMO item.list payload: 5 products (3 ok, 2 rejected)
├── index.php                # router: /, /category/{slug}, /deal/{slug},
│                            #   /partner/{slug}, /search, /about, /how-it-works,
│                            #   /privacy-policy
├── templates/               # header, footer, card, home, category, deal,
│                            #   partner, search, about, how-it-works,
│                            #   privacy-policy, 404, 410
├── assets/css/style.css     # elegant: ivory, charcoal-navy, gold (#C5A880),
│                            #   Playfair Display + Inter
├── assets/js/main.js        # vanilla JS: mobile menu, sort auto-submit
├── .htaccess                # pretty URLs, blocks /config/ + /includes/,
│                            #   cron protected by token in PHP
├── robots.txt  sitemap.php  llms.txt
├── README.md  DELIVERY.md
```

## Install on HostGator / cPanel (step by step)

### 1. Create the database
cPanel > **MySQL Databases** — create a database and a user, e.g.
`user_mrhubcompara`. Note the exact names.

### 2. Import the schema
cPanel > **phpMyAdmin** > select the database > **Import** >
choose `database.sql` > Go. It creates 5 tables and seeds:
- 1 partner: **DHgate (90689)** — the only allowlist entry
- 8 categories: Electronics, Fashion & Apparel, Home & Living,
  Beauty & Health, Computers & Networking, Toys & Hobbies,
  Bags & Jewelry, Automotive

### 3. Fill in `config/config.php` (the 3 values you must provide)
| Constant | Where to find it |
|---|---|
| `DB_NAME`, `DB_USER`, `DB_PASS` | cPanel > MySQL Databases (step 1) |
| `AWIN_PUBLISHER_ID` + `AWIN_API_TOKEN` | **Awin UI > Settings > API Credentials** (ui.awin.com) |
| `CRON_TOKEN` | Generate one: `openssl rand -hex 32` |
| `ADMIN_PASS_HASH` (optional) | `php -r "echo password_hash('YOUR_PASSWORD', PASSWORD_DEFAULT), PHP_EOL;"` |

### 4. Upload the files
Upload the project to `public_html/` on the domain
`mrhubcompara.com` (point the domain to this folder first, with SSL on).
Make sure `.htaccess` was uploaded (hidden file — enable
"Show Hidden Files" in the cPanel File Manager).

### 5. Test the parser FIRST (no credentials, no DB needed)
```bash
php tools/test_awin.php
```
Expected: **4 products would be imported, 1 rejected**
(the 5th demo row is a fake 92% discount — the filter must reject it).
If this fails, fix it before touching Awin.

### 6. Test the real sync in dry-run mode (needs DB + Awin credentials)
```bash
php cron/sync_awin.php --token=YOUR_TOKEN --partner=90689 --dry-run --limit=10
```
Dry-run parses the real DHgate feed and reports, but writes nothing.

### 7. First real sync
```bash
php cron/sync_awin.php --token=YOUR_TOKEN --partner=90689 --limit=500
```
Then open https://mrhubcompara.com/ — deals should appear.

### 8. Schedule the daily cron (cPanel > Cron Jobs, e.g. 03:00 SGT)
```
php /home/YOUR_USER/public_html/cron/sync_awin.php --token=YOUR_TOKEN
```
Or with the full PHP path:
```
/usr/bin/php /home/YOUR_USER/public_html/cron/sync_awin.php --token=YOUR_TOKEN
```

## DHgate direct programme (since 2026-12-07)

Awin rejected the DHgate programme (AID 90689) for our publisher
account, so DHgate syncs through its **direct in-house programme**
(3%–60% commission) via the DHgate Open Platform API:
`cron/sync_dhgate.php` + `includes/dhgate_api.php`, same
`products` table and quality rules as the Awin sync.

Quick start: fill the `DHGATE_*` placeholders in
`config/config.php` (App Key/Secret from the developer console,
OAuth refresh token, affiliate ID), confirm the tracking-link
format against one dashboard-generated link, then:

```bash
php tools/test_dhgate_map.php                                  # offline mapping test
php cron/sync_dhgate.php --token=YOUR_TOKEN --dry-run --limit=10
php cron/sync_dhgate.php --token=YOUR_TOKEN --limit=500
```

Full guide, auth flow and the list of points still to confirm in
the DHgate panel: **`docs/DHGATE-DIRECT-API.md`**.

## How to add a new Awin partner (no code change)

1. In Awin, join the advertiser's programme and note its
   **advertiser ID** and the feed **locale** (e.g. `en_SG`).
2. Add ONE entry to `AWIN_PARTNERS` in `config/config.php`:
   ```php
   ['advertiser_id' => 12345, 'name' => 'NewPartner', 'slug' => 'newpartner',
    'locale' => 'en_SG', 'commission_note' => '5%-10%, 30-day cookie', 'active' => true],
   ```
3. Run the sync — the partner row is inserted automatically and
   only that advertiser's feed rows are imported. Any other
   advertiser ID in a feed is skipped and logged.

To **pause** a partner, set `'active' => false` (or `active = 0`
in the `partners` table) — its products stop syncing and go
inactive after 15 days without a check.

## How to switch locale

- One locale per partner, set in its `AWIN_PARTNERS` entry
  (`'locale' => 'en_SG'`). The feed URL becomes
  `.../download/{ADVERTISER_ID}-retail-{LOCALE}.jsonl`.
- Site-wide default: `AWIN_DEFAULT_LOCALE` in `config/config.php`.
- The UI stays English; `en_MY` / `en_PH` feeds differ only in
  the products/prices the advertiser serves for that market.
- hreflang in the HTML head covers en-SG, en-MY, en-PH and en-GB.

## Quality rules (enforced in `mapFeedRow()` + the sync)

- Price must be > 0; title, image and link are required.
- Only `in_stock` products.
- `sale_price <= price`; discount is computed, never trusted blindly.
- **Discounts above 85% are rejected** (MaxPet audit finding:
  -90%/-96% "discounts" destroy trust) — skipped + logged.
- Counterfeit / replica / fake-brand keywords are blacklisted.
- Price history is recorded only when the price changes.
- Products unseen for 15 days are deactivated (never 404 — the
  deal page 301-redirects to its category, or returns 410).

## Awin endpoints used (verified — no invented endpoints)

- Feed: `GET https://api.awin.com/publishers/{PUBLISHER_ID}/awinfeeds/download/{ADVERTISER_ID}-retail-{LOCALE}.jsonl`
  Header: `Authorization: Bearer <AWIN_API_TOKEN>`. Max 5 req/min.
- Deep link: `https://www.awin1.com/cread.php?awinmid={ADVERTISER_ID}&awinaffid={PUBLISHER_ID}&ued={urlencoded URL}`
  (used only when the feed has no `aw_deep_link`).

## SEO / GEO

- Titles 50–60 chars, keyword first, brand last; descriptions 145–160.
- Per-deal SEO stored in the DB (`clean_title`, `h1`, `seo_title`,
  `seo_description`, `seo_keywords`) — computed at import by
  `buildDealSeo()` in `includes/seo.php`, recomputed when the title,
  price or discount changes. H1 is the cleaned title, never the raw
  feed title; `og:type` is `product` on deal pages. No `aggregateRating`
  in Product JSON-LD (the feed has no review count).
- Canonical per page (pagination has its own); search is noindex, follow.
- hreflang en-SG / en-MY / en-PH / en-GB + x-default.
- JSON-LD: Product (USD, priceValidUntil +7 days), WebSite + SearchAction,
  Organization, BreadcrumbList, FAQPage per category, CollectionPage,
  ItemList on home and category pages.
- `sitemap.xml` is a **sitemap index** (`sitemap-pages.xml`,
  `sitemap-categories.xml`, `sitemap-partners.xml`,
  `sitemap-deals-1.xml`, `-2.xml`, … — max **5,000 URLs per file**,
  chunked by product id). Served dynamically by `sitemap.php` and
  written as physical files by the cron; shared logic in
  `includes/sitemap.php`. `robots.txt` blocks the real filter params
  (`price_max`, `price_min`, `rating_min`, `partner_id`, `category_id`,
  `ordem`, `pagina`, `q`) and `/search`, `/cron/`, `/tools/`, `/admin/`,
  `/config/`, `/includes/`; AI crawlers allowed. `llms.txt` included.
- Full audit: `docs/SEO-GEO-AUDIT-2026-12-04.md`.

### Applying the 2026-12-04 SEO/GEO migration (existing installs only)

If the database was created **before** 2026-12-04, apply the migration
before the next sync:

1. phpMyAdmin > select the database > **Import** >
   choose `sql/seo-geo-2026-12-04.sql` > Go. It adds `clean_title`,
   `h1`, `seo_title`, `seo_description` and `seo_keywords` to `products`.
   Run it once — a second import fails with "Duplicate column name",
   which just means the columns already exist.
2. Re-run the cron so existing products get their `seo_*` fields
   backfilled:
   ```bash
   php cron/sync_awin.php --token=YOUR_TOKEN --partner=90689
   ```
   The sync recomputes the SEO fields when the title, price or discount
   changed, or when `seo_title` is still empty.
3. Verify with `php tools/test_seo.php` (58 checks, 0 failures) and open
   `https://mrhubcompara.com/sitemap.xml` — it must be an index.

## Troubleshooting

| Symptom | Fix |
|---|---|
| `test_awin.php` rejects everything | Check the JSONL is one JSON object per line |
| Sync: "credentials are placeholders" | Fill `AWIN_PUBLISHER_ID` / `AWIN_API_TOKEN` |
| Sync: HTTP 401/403 | Wrong token/ID, or the DHgate programme is not joined in Awin |
| Sync: HTTP 429 | Awin rate limit (5/min) — wait; the sync already sleeps 12s between partners |
| Empty home page | Run the sync (step 7) and check `cron_logs` in phpMyAdmin |
| 404 on pretty URLs | `.htaccess` missing, or Apache `mod_rewrite` off — check step 4 |
