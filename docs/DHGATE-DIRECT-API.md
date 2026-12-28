# DHgate Direct Affiliate API — MrHub Compara

Guide for the DHgate **direct (in-house) affiliate programme**
integration added on 2026-12-07, after Awin rejected the DHgate
programme (AID 90689) for our publisher account and the direct
DHgate affiliate account was activated (3%–60% commission,
API/S2S available, payout after 45-day review).

The Awin integration (`cron/sync_awin.php`) is **untouched** and
stays available for future Awin partners. DHgate products now
sync through `cron/sync_dhgate.php` into the same `products`
table, under the same DHgate partner row, with the same rules:
per-deal SEO via `buildDealSeo()`, 85% unrealistic-discount cap,
counterfeit blacklist, price history, 15-day deactivation,
sitemap regeneration. Product IDs are stored as `DHG-{itemCode}`
in the `awin_product_id` column so they can never collide with
Awin feed IDs.

## How authentication works (DHgate Open Platform)

1. **App Key / App Secret** — created in the DHgate developer
   console at <https://open.dhgate.com/console>. The
   Dropshipping/buyer APIs must be granted to the app
   (API authorization level A).
2. **OAuth 2.0** — authorize the app against the DHgate account:
   `https://secure.dhgate.com/dop/oauth2/authorize?response_type=code&client_id={APP_KEY}&scope=basic`
   then exchange the code at
   `https://secure.dhgate.com/dop/oauth2/access_token`.
   The **access token lasts ~1 day**; the **refresh token lasts
   ~30 days and rotates** — every refresh returns a new refresh
   token. `sync_dhgate.php` caches both in
   `DHGATE_TOKEN_CACHE_FILE` (default `logs/dhgate_token.json`,
   mode 0600). If that file is lost or the refresh token expires,
   re-run the authorization flow and update
   `DHGATE_REFRESH_TOKEN` in `config/config.php`.
3. **API router** — `GET https://api.dhgate.com/dop/router` with
   `method`, `v`, `timestamp` (epoch ms), `access_token` and the
   app key. Success envelope: `{status:{code:"00000000"}}`;
   router errors return HTTP 200 with `{code, message}`
   (23 = invalid App Key, 40 = expired access token).
4. **Product list** — `dh.dropshipping.item.list` v1.0 with
   `pages` (1-based), `pageSize` (max 60), `itemNameKeyWords`
   and/or `dispCategoryId` (IDs come from
   `dh.dropshipping.dispcategory.list`). Rows (`itemList`) carry
   `itemCode`, `itemName`, `supplierid`, original price range
   (`minBuyerPrice`/`maxBuyerPrice`, USD), sale price range
   (`dealMinBuyerPrice`/`dealMaxBuyerPrice`), `imgUrl`,
   `cateDispId`, `isFreeShip` (0 = free shipping) and
   `confirmQty`. We display the lowest sale price against the
   lowest original price.

## How the affiliate link is built

Per the official DHgate Affiliate Guide, tracking links are
generated in the affiliate dashboard via **[Link Customizer]**
(any dhgate.com landing page) or **[Products] → [Get Link]**;
a product feed can also be downloaded from [Products]. The
exact tracking-link format is **not in the public docs**, so
`buildDhgateAffiliateLink()` works in this order:

1. If the API row already carries a tracking URL
   (`trackingUrl`/`affiliateUrl`/`promotionUrl`/`deepLink`/
   `clickUrl`), it is stored verbatim — always preferred.
2. Else `DHGATE_LINK_TEMPLATE` from config, with `{url}`,
   `{affiliate_id}` and `{item_code}` placeholders.
3. Else the product URL plus
   `?{DHGATE_TRACKING_PARAM}={DHGATE_AFFILIATE_ID}`.

**Before the first real sync**, generate one link in the
dashboard and compare it with what the dry-run prints. If it is
a template around the product URL, set `DHGATE_LINK_TEMPLATE`;
if it is the product URL plus one parameter, set that parameter
name in `DHGATE_TRACKING_PARAM`. Until one of these matches,
sales may not be attributed. The "View deal" button already
uses the stored `affiliate_link` with
`rel="sponsored noopener noreferrer"` — no template change.

## Setup on the server (step by step)

1. In the DHgate affiliate dashboard, note your **affiliate ID**.
2. In the developer console (<https://open.dhgate.com/console>),
   create an app, confirm the Dropshipping/buyer APIs are
   granted, and copy the **App Key** and **App Secret**.
3. Run the OAuth authorization flow (above) to obtain the
   **refresh token**.
4. Fill the `DHGATE_*` variables in `.env` (or in `config/config.php` on the server — never commit real values to Git):
   `DHGATE_APP_KEY`, `DHGATE_APP_SECRET`, `DHGATE_REFRESH_TOKEN`,
   `DHGATE_AFFILIATE_ID`, and what to import:
   `DHGATE_SEARCH_KEYWORDS` and/or `DHGATE_DISP_CATEGORY_ID`.
5. Make sure `logs/` exists, is writable by PHP, and is **not**
   web-accessible (it will hold live OAuth tokens). On HostGator,
   add `logs/` to the blocked folders in `.htaccess` if needed.
6. Confirm the tracking-link format against one dashboard link
   (previous section) and set `DHGATE_LINK_TEMPLATE` or
   `DHGATE_TRACKING_PARAM` accordingly.

## Test before publishing

Live connectivity + config diagnostic (checks DOP router, OAuth endpoint, and storefront reachability):

```bash
php tools/test_dhgate_api.php
php tools/test_dhgate_api.php --live   # also runs a 3-row item.list check if credentials are set
```

Offline mapping test (no credentials, no database):

```bash
php tools/test_dhgate_map.php
# Expected: 3 imported, 2 rejected (92% discount + replica), 0 failures
```

Dry-run against a local JSON / JSONL / CSV export (no API call, writes nothing):

```bash
php cron/sync_dhgate.php --token=YOUR_TOKEN --dry-run --file=tools/sample_dhgate.json
```

Dry-run against the real API (needs credentials; writes nothing,
prints sample affiliate links to compare with the dashboard):

```bash
php cron/sync_dhgate.php --token=YOUR_TOKEN --dry-run --limit=10
# web equivalent: /cron/sync_dhgate.php?token=YOUR_TOKEN&dry=1&limit=10
```

## First real sync + daily cron

```bash
php cron/sync_dhgate.php --token=YOUR_TOKEN --limit=500
```

cPanel > Cron Jobs (e.g. 03:30 SGT daily):

```
php /home/YOUR_USER/public_html/cron/sync_dhgate.php --token=YOUR_TOKEN
```

Also set `'active' => false` on the DHgate entry in
`AWIN_PARTNERS` (config) so `sync_awin.php` stops trying to
download the rejected programme's feed.

## Still to confirm in the DHgate panel

The public documentation is incomplete (the endpoint reference
sits behind the developer-console login). These points are
isolated in `config/config.php` so each fix is one line:

1. **Tracking-link format / parameter name** —
   `DHGATE_LINK_TEMPLATE` / `DHGATE_TRACKING_PARAM` (see above).
   This is the one that decides whether sales are attributed.
2. **Router app-key parameter** — assumed `app_key`
   (`DHGATE_APP_KEY_PARAM`); also whether a request signature is
   required in addition to the access token.
3. **Granted API methods** — assumed `dh.dropshipping.item.list`
   v1.0 (`DHGATE_ITEM_LIST_METHOD` / `DHGATE_ITEM_LIST_VERSION`).
   If the affiliate account is granted an affiliate-specific
   method or a product-feed URL instead, point these constants
   (and, for a feed, the row mapping in `mapDhgateItem()`) at it.
4. **`imgUrl` form** — absolute URL or relative path
   (`DHGATE_IMAGE_BASE_URL` prefixes relative paths).
5. **Price tier shown** — lowest sale vs. lowest original price;
   confirm this matches what the dashboard/feed presents.
6. **OAuth scope and token lifetimes** — `scope=basic`, ~1-day
   access / ~30-day rotating refresh tokens, per public docs.

## Troubleshooting

| Symptom | Fix |
|---|---|
| "credentials are placeholders" | Fill the `DHGATE_*` values in `config/config.php` |
| API error 23 | Invalid App Key — re-copy from the developer console |
| API error 40 / OAuth refresh failed | Refresh token expired (30 days) or cache lost — re-authorize and update `DHGATE_REFRESH_TOKEN` |
| 0 rows returned | Check `DHGATE_SEARCH_KEYWORDS` / `DHGATE_DISP_CATEGORY_ID`, and that the item-list API is granted to the app |
| Clicks but no attributed sales | Tracking-link format mismatch — compare with a dashboard [Get Link] URL and fix `DHGATE_LINK_TEMPLATE` / `DHGATE_TRACKING_PARAM` |
| Everything rejected | Check the skip reasons in the cron output / `cron_logs` (85% cap and blacklist are intentional) |
