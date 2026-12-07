<?php
/**
 * MrHub Compara — config/config.php
 * Central configuration for mrhubcompara.com
 *
 * HOW TO FILL IN ON HOSTGATOR / cPanel:
 * 1. Copy this file to the server.
 * 2. Replace the placeholders below with the data from
 *    cPanel (MySQL) and from Awin (Publisher ID + API token).
 * 3. NEVER commit real credentials to Git.
 * 4. .htaccess already blocks web access to /config/.
 *
 * WHERE TO FIND YOUR AWIN CREDENTIALS:
 * - Publisher ID + API token: Awin UI > Settings > API Credentials
 *   (ui.awin.com). The token is a Bearer token — keep it secret.
 * - Adding a partner: Awin UI > Publishers > Advertiser directory,
 *   join the programme, then add ONE entry to AWIN_PARTNERS below
 *   (advertiser_id, name, slug, locale). No code change needed.
 *   The sync script loops ONLY this allowlist.
 *
 * PHP 8.1+ | PDO MySQL | utf8mb4
 */

declare(strict_types=1);

// ============================================================
// Environment
// ============================================================
define('APP_ENV', 'production'); // 'production' | 'development'
define('APP_DEBUG', false);      // true only on local development

date_default_timezone_set('Asia/Singapore');

// ============================================================
// Site — Asian audience, English UI, USD prices
// ============================================================
define('SITE_NAME', 'MrHub Compara');
define('SITE_TAGLINE', 'Compare the best deals across Asia');
define('SITE_DOMAIN', 'mrhubcompara.com');
define('SITE_URL', 'https://mrhubcompara.com');
define('SITE_EMAIL', 'contact@mrhubcompara.com');
define('SITE_LOCALE', 'en_SG');          // primary locale
define('SITE_CURRENCY', 'USD');
define('SITE_TIMEZONE', 'Asia/Singapore');

// hreflang locales served (en_GB is the fallback)
const SITE_LOCALES = ['en-SG', 'en-MY', 'en-PH', 'en-GB'];

// ============================================================
// Database — MySQL (cPanel / HostGator)
// ============================================================
// Fill in with the data created in cPanel > MySQL Databases.
// HostGator example: DB_NAME = 'user_mrhubcompara'.
define('DB_HOST', 'localhost');
define('DB_NAME', 'YOUR_DATABASE_HERE'); // e.g. user_mrhubcompara
define('DB_USER', 'YOUR_DB_USER_HERE');  // e.g. user_mrhubcompara
define('DB_PASS', 'YOUR_DB_PASSWORD_HERE');
define('DB_CHARSET', 'utf8mb4');
define('DB_PORT', 3306);

// ============================================================
// Awin — Publisher Product Feed (Google Format / JSONL)
// ============================================================
// Publisher ID and API token: Awin UI > Settings > API Credentials.
// NEVER expose the token in the frontend, in logs, or in URLs.
// Feed endpoint (verified, Awin docs):
//   GET https://api.awin.com/publishers/{PUBLISHER_ID}/awinfeeds/download/{ADVERTISER_ID}-retail-{LOCALE}.jsonl
//   Header: Authorization: Bearer <AWIN_API_TOKEN>
// Rate limit: max 5 requests/minute, no concurrent requests
// to the same feed. The sync script sleeps 12s between partners.
define('AWIN_PUBLISHER_ID', 'YOUR_AWIN_PUBLISHER_ID_HERE');
define('AWIN_API_TOKEN', 'YOUR_AWIN_API_TOKEN_HERE');
define('AWIN_DEFAULT_LOCALE', 'en_SG');
define('AWIN_FEED_BASE_URL', 'https://api.awin.com/publishers');

// ============================================================
// Awin partners — ALLOWLIST (the only advertisers ever imported)
// ============================================================
// Seed partner: DHgate (90689), Awin commission 2%-51%,
// 30-day cookie, 30M+ products.
// NOTE 2026-12-07: Awin REJECTED this programme for our publisher
// account, so DHgate now syncs via the direct API
// (cron/sync_dhgate.php). This entry stays for reference/future
// re-application; set 'active' => false to stop sync_awin.php
// from trying (and failing) to download its feed.
// To add a partner: join its Awin programme, then add ONE entry
// here (and one row in the `partners` table — the sync script
// inserts it automatically from this list). No code change.
const AWIN_PARTNERS = [
    [
        'advertiser_id'   => 90689,
        'name'            => 'DHgate',
        'slug'            => 'dhgate',
        'locale'          => 'en_SG',
        'commission_note' => '2%-51% commission, 30-day cookie',
        'active'          => true,
    ],
];

// ============================================================
// DHgate DIRECT affiliate programme (in-house, 3%-60%)
// ============================================================
// Chosen 2026-12-07 after Awin rejected the DHgate programme
// (AID 90689). The Awin config above stays intact for future
// Awin partners; DHgate products now come from
// cron/sync_dhgate.php via the DHgate Open Platform API.
// Full guide: docs/DHGATE-DIRECT-API.md
//
// WHERE TO GET THESE (never commit real values to Git):
// - DHGATE_APP_KEY / DHGATE_APP_SECRET: create an app in the
//   DHgate developer console (open.dhgate.com/console) and make
//   sure the Dropshipping/buyer APIs are granted to it.
// - DHGATE_REFRESH_TOKEN: from the OAuth authorization flow
//   (secure.dhgate.com/dop/oauth2/authorize?response_type=code
//   &client_id=APP_KEY&scope=basic, then exchange the code at
//   /dop/oauth2/access_token). Valid ~30 days and ROTATES on
//   every refresh — the sync caches the rotated token in
//   DHGATE_TOKEN_CACHE_FILE, so that file must stay writable
//   and NOT web-accessible.
// - DHGATE_ACCESS_TOKEN: optional short-lived (~1 day) token;
//   leave '' to always go through the refresh flow.
// - DHGATE_AFFILIATE_ID: your affiliate ID from the DHgate
//   affiliate dashboard (used to build tracking links).
define('DHGATE_APP_KEY', 'YOUR_DHGATE_APP_KEY_HERE');
define('DHGATE_APP_SECRET', 'YOUR_DHGATE_APP_SECRET_HERE');
define('DHGATE_REFRESH_TOKEN', 'YOUR_DHGATE_REFRESH_TOKEN_HERE');
define('DHGATE_ACCESS_TOKEN', '');
define('DHGATE_AFFILIATE_ID', 'YOUR_DHGATE_AFFILIATE_ID_HERE');

// Endpoints (public DHgate Open Platform docs).
define('DHGATE_API_BASE_URL', 'https://api.dhgate.com');
define('DHGATE_TOKEN_URL', 'https://secure.dhgate.com/dop/oauth2/access_token');
define('DHGATE_AUTHORIZE_URL', 'https://secure.dhgate.com/dop/oauth2/authorize');
define('DHGATE_ITEM_LIST_METHOD', 'dh.dropshipping.item.list');
define('DHGATE_ITEM_LIST_VERSION', '1.0');

// What to import: keyword search and/or display category
// (dispCategoryId from dh.dropshipping.dispcategory.list).
// Leave both '' only if the granted API lists without filters.
define('DHGATE_SEARCH_KEYWORDS', '');   // e.g. 'wireless earbuds'
define('DHGATE_DISP_CATEGORY_ID', '');  // e.g. '105005002'
define('DHGATE_MAX_PRODUCTS_PER_RUN', 500);
define('DHGATE_PAGE_SIZE', 60);         // API maximum is 60

// --- TO CONFIRM IN THE DHGATE PANEL (not in the public docs) ---
// Affiliate tracking-link format. Generate one link in the
// dashboard ([Products] > [Get Link] or [Link Customizer]) and
// compare: if it is a template around the product URL, put it in
// DHGATE_LINK_TEMPLATE using {url}, {affiliate_id}, {item_code}
// (e.g. 'https://www.dhgate.com/...?f={affiliate_id}&u={url}').
// If it is just the product URL plus one parameter, set that
// parameter name in DHGATE_TRACKING_PARAM instead. Until one of
// these matches the dashboard, links may not attribute sales.
define('DHGATE_LINK_TEMPLATE', '');
define('DHGATE_TRACKING_PARAM', 'affiliate_id');
// Router parameter carrying the App Key (confirm in console docs).
define('DHGATE_APP_KEY_PARAM', 'app_key');
// Prefix for relative imgUrl paths returned by the API.
define('DHGATE_IMAGE_BASE_URL', 'https://www.dhgate.com');
// OAuth token cache (rotated refresh token lives here).
// Keep the folder writable by PHP and blocked from the web.
define('DHGATE_TOKEN_CACHE_FILE', __DIR__ . '/../logs/dhgate_token.json');

// ============================================================
// Cron token — protect cron/sync_awin.php + cron/sync_dhgate.php
// ============================================================
// Generate a long random string, e.g.: openssl rand -hex 32
// cPanel cron: php /home/USER/public_html/cron/sync_awin.php --token=YOUR_TOKEN
// Or via URL (not recommended): /cron/sync_awin.php?token=YOUR_TOKEN
define('CRON_TOKEN', 'REPLACE_WITH_A_LONG_RANDOM_TOKEN');

// ============================================================
// Admin — simple panel /admin/ (optional, see README.md)
// ============================================================
// Generate the hash with:
//   php -r "echo password_hash('YOUR_STRONG_PASSWORD', PASSWORD_DEFAULT), PHP_EOL;"
// Replace the placeholder below with the generated hash.
// Never leave a plain-text password here.
define('ADMIN_USER', 'admin');
define('ADMIN_PASS_HASH', 'REPLACE_WITH_HASH_FROM_password_hash');

// ============================================================
// Curation rules (same as cron/sync_awin.php)
// ============================================================
define('MAX_DISCOUNT_PCT', 85);     // discounts above this are unrealistic — skip + log
define('MAX_SLUG_LENGTH', 65);      // max slug characters
define('INACTIVE_DAYS', 15);        // days unseen = inactive
define('AWIN_MAX_PRODUCTS_PER_RUN', 500); // products imported per partner per run
define('AWIN_SLEEP_BETWEEN_PARTNERS', 12); // seconds — respects 5 req/min
define('CURL_TIMEOUT', 30);         // seconds — feed download timeout
define('CURL_CONNECT_TIMEOUT', 10); // seconds — connection timeout

// ============================================================
// SEO / Sitemap
// ============================================================
// Sitemap is sharded: 5,000 URLs per file (see includes/sitemap.php).
// sitemap.xml is an INDEX pointing at sitemap-pages.xml,
// sitemap-categories.xml, sitemap-partners.xml and
// sitemap-deals-1.xml, sitemap-deals-2.xml, ...
define('SITEMAP_URLS_PER_FILE', 5000);
define('PRODUCTS_PER_PAGE', 24);

// ============================================================
// Errors — production never shows errors to visitors
// ============================================================
if (APP_DEBUG) {
    ini_set('display_errors', '1');
    ini_set('display_startup_errors', '1');
    error_reporting(E_ALL);
} else {
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
    error_reporting(E_ALL & ~E_DEPRECATED & ~E_STRICT);
    // PHP error log (adjust the path if needed):
    // ini_set('error_log', __DIR__ . '/../logs/php-error.log');
}

// ============================================================
// PDO connection — singleton (same pattern as MaxPet)
// ============================================================
/**
 * Returns the shared PDO connection.
 *
 * @throws PDOException if the connection fails
 */
function getPDO(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=%s',
        DB_HOST,
        DB_PORT,
        DB_NAME,
        DB_CHARSET
    );

    $options = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
        PDO::ATTR_TIMEOUT            => 5,
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES " . DB_CHARSET,
    ];

    $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);

    return $pdo;
}
