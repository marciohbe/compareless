<?php
/**
 * MrHub Compara — includes/dhgate_api.php
 * DHgate DIRECT affiliate programme (in-house, 3%-60% commission)
 * via the DHgate Open Platform API.
 *
 * Context: Awin rejected the DHgate programme (AID 90689) on
 * 2026-12-07 ("O anunciante não funciona com esse tipo de
 * afiliado") and Marcio's direct DHgate affiliate account was
 * activated the same day. This file is the direct-API counterpart
 * of includes/awin_api.php. The Awin code is untouched and stays
 * available for future Awin partners.
 *
 * WHAT IS PUBLICLY DOCUMENTED (DHgate Open Platform,
 * open.dhgate.com — endpoint reference sits behind the developer
 * console login, so details below come from the public docs
 * index + the official DHgate Affiliate Guide):
 * - App Key / App Secret are created in the developer console
 *   (open.dhgate.com/console). The Dropshipping/buyer APIs must
 *   be granted to the app (API authorization level A).
 * - OAuth 2.0: authorize at
 *   https://secure.dhgate.com/dop/oauth2/authorize
 *     ?response_type=code&client_id={APP_KEY}&scope=basic
 *   then exchange / refresh at
 *   https://secure.dhgate.com/dop/oauth2/access_token
 *   Access token lasts ~1 day; refresh token ~30 days and ROTATES
 *   (each refresh response returns a new refresh token).
 * - API router: GET https://api.dhgate.com/dop/router
 *     ?method={method}&v={version}&timestamp={epoch_ms}
 *     &access_token={token}&app_key={APP_KEY}
 *   Success envelope: {status: {code: "00000000", message: ...}}
 *   Router errors come back as HTTP 200 with {code, message}
 *   (e.g. 23 = Invalid App Key, 40 = expired Access Token).
 * - Product list method: dh.dropshipping.item.list v1.0
 *   Params: pages (1-based), pageSize (max 60),
 *   itemNameKeyWords, dispCategoryId (from
 *   dh.dropshipping.dispcategory.list).
 *   Rows (itemList): itemCode, itemName, supplierid,
 *   minBuyerPrice / maxBuyerPrice (original price range, USD),
 *   dealMinBuyerPrice / dealMaxBuyerPrice (actual sale price),
 *   imgUrl (DHgate image path), cateDispId,
 *   isFreeShip (0 = free shipping, 1 = not), confirmQty.
 * - Product detail method: dh.dropshipping.item.get v1.0
 *   (itemCode) — returns dhgateProductUrl, itemImgList, SKUs...
 * - Affiliate tracking links (official Affiliate Guide): generated
 *   in the affiliate dashboard via [Link Customizer] (any
 *   dhgate.com landing page) or [Products] > [Get Link]; a
 *   product feed can also be downloaded from [Products].
 *
 * TO CONFIRM IN THE DHGATE PANEL (not public — isolated in
 * config/config.php so adjusting is a one-line change):
 * 1. Exact affiliate tracking-link format / parameter name
 *    (DHGATE_LINK_TEMPLATE / DHGATE_TRACKING_PARAM). Until
 *    confirmed, compare one [Get Link] URL from the dashboard
 *    against buildDhgateAffiliateLink() output. If the API row
 *    itself carries a tracking URL, it is always preferred.
 * 2. Whether the router expects the app key as "app_key"
 *    (DHGATE_APP_KEY_PARAM) and whether a signature is required.
 * 3. Whether imgUrl is absolute or a relative path
 *    (DHGATE_IMAGE_BASE_URL prefixes relative paths).
 * 4. Which API methods the affiliate account is granted
 *    (dropshipping item list vs. an affiliate-specific method —
 *    DHGATE_ITEM_LIST_METHOD / DHGATE_ITEM_LIST_VERSION).
 *
 * Secrets are NEVER exposed in the frontend, logs or URLs.
 * This file is server-side only (.htaccess blocks /includes/).
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/seo.php';
require_once __DIR__ . '/awin_api.php'; // parseFeedPrice() — shared price parser

/** True when the DHgate placeholders in config.php were replaced. */
function dhgateCredentialsConfigured(): bool
{
    return DHGATE_APP_KEY !== 'YOUR_DHGATE_APP_KEY_HERE'
        && DHGATE_APP_SECRET !== 'YOUR_DHGATE_APP_SECRET_HERE'
        && (DHGATE_REFRESH_TOKEN !== 'YOUR_DHGATE_REFRESH_TOKEN_HERE'
            || DHGATE_ACCESS_TOKEN !== '');
}

/**
 * Read the cached OAuth tokens (access + rotated refresh token).
 * The cache lives outside the web root logic: /cron/ and
 * /includes/ are blocked by .htaccess, and the default path is
 * in logs/ — make sure that folder is not web-accessible on the
 * server (see docs/DHGATE-DIRECT-API.md).
 */
function dhgateTokenCacheRead(): array
{
    $file = (string) DHGATE_TOKEN_CACHE_FILE;
    if ($file === '' || !is_readable($file)) {
        return [];
    }
    $data = json_decode((string) file_get_contents($file), true);
    return is_array($data) ? $data : [];
}

function dhgateTokenCacheWrite(array $tokens): void
{
    $file = (string) DHGATE_TOKEN_CACHE_FILE;
    if ($file === '') {
        return;
    }
    $dir = dirname($file);
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    // 0600: the file holds live tokens.
    if (@file_put_contents($file, json_encode($tokens), LOCK_EX) !== false) {
        @chmod($file, 0600);
    }
}

/**
 * Build the OAuth 2.0 authorization URL so the operator can authorize
 * the app in a browser and obtain the initial authorization code.
 */
function dhgateOAuthAuthorizeUrl(string $redirectUri = '', string $state = ''): string
{
    $params = [
        'response_type' => 'code',
        'client_id'     => DHGATE_APP_KEY,
        'scope'         => 'basic',
    ];
    if ($redirectUri !== '') {
        $params['redirect_uri'] = $redirectUri;
    }
    if ($state !== '') {
        $params['state'] = $state;
    }
    return DHGATE_AUTHORIZE_URL . '?' . http_build_query($params);
}

/**
 * Return a valid access token, refreshing via OAuth when needed.
 * Preference order: cached token (not expired) > DHGATE_ACCESS_TOKEN
 * from config > refresh-token grant (result is cached, including
 * the ROTATED refresh token — losing it means re-authorizing).
 *
 * @throws RuntimeException on missing credentials / OAuth errors
 */
function dhgateAccessToken(bool $forceRefresh = false): string
{
    $cache = dhgateTokenCacheRead();
    if (!$forceRefresh
        && !empty($cache['access_token'])
        && (int) ($cache['expires_at'] ?? 0) > time() + 60) {
        return (string) $cache['access_token'];
    }
    if (!$forceRefresh && (string) DHGATE_ACCESS_TOKEN !== '' && empty($cache['access_token'])) {
        return (string) DHGATE_ACCESS_TOKEN;
    }

    $refresh = (string) ($cache['refresh_token'] ?? DHGATE_REFRESH_TOKEN);
    if (DHGATE_APP_KEY === 'YOUR_DHGATE_APP_KEY_HERE'
        || DHGATE_APP_SECRET === 'YOUR_DHGATE_APP_SECRET_HERE'
        || $refresh === '' || $refresh === 'YOUR_DHGATE_REFRESH_TOKEN_HERE') {
        throw new RuntimeException(
            'DHgate credentials are placeholders. Fill DHGATE_APP_KEY, '
            . 'DHGATE_APP_SECRET and DHGATE_REFRESH_TOKEN in config/config.php '
            . '(see docs/DHGATE-DIRECT-API.md).'
        );
    }

    $ch = curl_init((string) DHGATE_TOKEN_URL);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query([
            'grant_type'    => 'refresh_token',
            'client_id'     => DHGATE_APP_KEY,
            'client_secret' => DHGATE_APP_SECRET,
            'refresh_token' => $refresh,
        ]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => CURL_TIMEOUT,
        CURLOPT_CONNECTTIMEOUT => CURL_CONNECT_TIMEOUT,
        CURLOPT_USERAGENT      => 'MrHubCompara/1.0 (+https://mrhubcompara.com)',
    ]);
    $body = curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);

    if ($curlErr !== '' || $body === false) {
        throw new RuntimeException('DHgate OAuth refresh failed (cURL): ' . $curlErr);
    }
    $data = json_decode((string) $body, true);
    if (!is_array($data) || empty($data['access_token'])) {
        // Never log the response body verbatim if it could echo
        // credentials back; surface only the error fields.
        $err = (string) ($data['error'] ?? $data['message'] ?? 'unknown error');
        throw new RuntimeException(
            'DHgate OAuth refresh failed (HTTP ' . $httpCode . '): ' . $err
            . '. The refresh token may have expired (30 days) — re-authorize '
            . 'the app and update DHGATE_REFRESH_TOKEN (docs/DHGATE-DIRECT-API.md).'
        );
    }

    $tokens = [
        'access_token'  => (string) $data['access_token'],
        // Refresh tokens rotate: persist the new one when returned.
        'refresh_token' => (string) ($data['refresh_token'] ?? $refresh),
        'expires_at'    => time() + max(60, (int) ($data['expires_in'] ?? 86400)),
    ];
    dhgateTokenCacheWrite($tokens);
    return $tokens['access_token'];
}

/**
 * Call one DHgate Open Platform method through the router.
 * Automatically refreshes and retries once on error 40 (expired token)
 * when a refresh token is configured.
 * Returns the decoded response array.
 *
 * @throws RuntimeException on HTTP / router errors (code+message)
 */
function dhgateApiCall(string $method, string $version, array $params, bool $allowRetry = true): array
{
    $query = array_merge($params, [
        'method'       => $method,
        'v'            => $version,
        'timestamp'    => (string) (int) round(microtime(true) * 1000),
        'access_token' => dhgateAccessToken(),
        (string) DHGATE_APP_KEY_PARAM => DHGATE_APP_KEY,
    ]);
    $url = rtrim((string) DHGATE_API_BASE_URL, '/') . '/dop/router?'
        . http_build_query($query);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => CURL_TIMEOUT,
        CURLOPT_CONNECTTIMEOUT => CURL_CONNECT_TIMEOUT,
        CURLOPT_USERAGENT      => 'MrHubCompara/1.0 (+https://mrhubcompara.com)',
        CURLOPT_HTTPHEADER     => ['Accept: application/json'],
    ]);
    $body = curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);

    if ($curlErr !== '' || $body === false) {
        throw new RuntimeException('DHgate API call failed (cURL): ' . $curlErr);
    }
    $data = json_decode((string) $body, true);
    if (!is_array($data)) {
        throw new RuntimeException('DHgate API returned non-JSON (HTTP ' . $httpCode . ').');
    }
    // Router errors: HTTP 200 with {code, message}; success
    // envelope: {status: {code: "00000000", message: ...}}.
    $statusCode = (string) ($data['status']['code'] ?? '');
    if ($statusCode !== '' && $statusCode !== '00000000') {
        throw new RuntimeException(
            'DHgate API error ' . $statusCode . ': '
            . (string) ($data['status']['message'] ?? 'unknown')
        );
    }
    if ($statusCode === '' && isset($data['code']) && (string) $data['code'] !== '0'
        && (string) $data['code'] !== '00000000') {
        $errCode = (string) $data['code'];
        if ($allowRetry && $errCode === '40'
            && DHGATE_REFRESH_TOKEN !== '' && DHGATE_REFRESH_TOKEN !== 'YOUR_DHGATE_REFRESH_TOKEN_HERE') {
            dhgateAccessToken(true);
            return dhgateApiCall($method, $version, $params, false);
        }
        throw new RuntimeException(
            'DHgate API error ' . $errCode . ': '
            . (string) ($data['message'] ?? 'unknown')
            . ' (23 = invalid App Key, 40 = expired access token).'
        );
    }
    if ($httpCode < 200 || $httpCode >= 300) {
        throw new RuntimeException('DHgate API HTTP ' . $httpCode . '.');
    }
    return $data;
}

/**
 * Probe live connectivity to DHgate endpoints (DOP router, OAuth token
 * endpoint, and public storefront) without requiring real credentials.
 *
 * @return array<string, array{url:string, http_code:int, reachable:bool, detail:string}>
 */
function dhgateProbeConnectivity(): array
{
    $results = [];

    // 1. Open Platform router
    $routerUrl = rtrim((string) DHGATE_API_BASE_URL, '/') . '/dop/router?' . http_build_query([
        'method'    => (string) DHGATE_ITEM_LIST_METHOD,
        'v'         => (string) DHGATE_ITEM_LIST_VERSION,
        'timestamp' => (string) (int) round(microtime(true) * 1000),
        'pages'     => 1,
        'pageSize'  => 1,
    ]);
    $ch = curl_init($routerUrl);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_USERAGENT      => 'MrHubCompara/1.0 (+https://mrhubcompara.com)',
    ]);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    $json = is_string($body) ? json_decode($body, true) : null;
    $results['dop_router'] = [
        'url'       => rtrim((string) DHGATE_API_BASE_URL, '/') . '/dop/router',
        'http_code' => $code,
        'reachable' => $err === '' && $code === 200 && is_array($json),
        'detail'    => $err !== '' ? $err : (is_array($json) ? ('JSON code=' . ($json['code'] ?? $json['status']['code'] ?? '?')) : 'non-JSON HTTP ' . $code),
    ];

    // 2. OAuth token endpoint
    $ch = curl_init((string) DHGATE_TOKEN_URL);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query(['grant_type' => 'refresh_token', 'client_id' => 'probe', 'client_secret' => 'probe', 'refresh_token' => 'probe']),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_USERAGENT      => 'MrHubCompara/1.0 (+https://mrhubcompara.com)',
    ]);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    $json = is_string($body) ? json_decode($body, true) : null;
    $results['oauth_token'] = [
        'url'       => (string) DHGATE_TOKEN_URL,
        'http_code' => $code,
        'reachable' => $err === '' && is_array($json),
        'detail'    => $err !== '' ? $err : (is_array($json) ? ('JSON error=' . ($json['error'] ?? 'none')) : 'non-JSON HTTP ' . $code),
    ];

    // 3. Public storefront (shows whether direct HTML scraping is WAF-blocked)
    $ch = curl_init('https://www.dhgate.com/');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_NOBODY         => true,
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/120.0.0.0 Safari/537.36',
    ]);
    curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    $results['storefront_scrape'] = [
        'url'       => 'https://www.dhgate.com/',
        'http_code' => $code,
        'reachable' => $err === '' && $code >= 200 && $code < 400,
        'detail'    => $err !== '' ? $err : ($code === 403 ? 'HTTP 403 (Akamai EdgeSuite blocks plain cURL scraping; use DOP API or exported feed)' : 'HTTP ' . $code),
    ];

    return $results;
}

/**
 * Find the itemList rows inside a router response, wherever the
 * envelope nests them (data.itemList, result.itemList, ...).
 * Returns a list of row arrays (possibly empty).
 */
function extractDhgateItems(array $response): array
{
    if (isset($response['itemList']) && is_array($response['itemList'])) {
        return array_values(array_filter($response['itemList'], 'is_array'));
    }
    foreach ($response as $value) {
        if (is_array($value)) {
            $found = extractDhgateItems($value);
            if ($found !== []) {
                return $found;
            }
        }
    }
    return [];
}

/**
 * Page through dh.dropshipping.item.list, calling $onRow(array $row)
 * for each product row, until $maxRows rows were delivered or a
 * page comes back empty/short. Returns the number of rows seen.
 *
 * @throws RuntimeException on API errors
 */
function fetchDhgateItems(string $keywords, string $dispCategoryId, int $maxRows, callable $onRow): int
{
    $pageSize = max(1, min(60, (int) DHGATE_PAGE_SIZE));
    $seen = 0;
    $page = 1;
    while ($seen < $maxRows) {
        $params = ['pages' => $page, 'pageSize' => $pageSize];
        if ($keywords !== '') {
            $params['itemNameKeyWords'] = $keywords;
        }
        if ($dispCategoryId !== '') {
            $params['dispCategoryId'] = $dispCategoryId;
        }
        $response = dhgateApiCall(
            (string) DHGATE_ITEM_LIST_METHOD,
            (string) DHGATE_ITEM_LIST_VERSION,
            $params
        );
        $rows = extractDhgateItems($response);
        if ($rows === []) {
            break;
        }
        foreach ($rows as $row) {
            $onRow($row);
            $seen++;
            if ($seen >= $maxRows) {
                break;
            }
        }
        if (count($rows) < $pageSize) {
            break; // last page
        }
        $page++;
    }
    return $seen;
}

/** Absolute image URL from a row's imgUrl (path, protocol-relative, or full URL). */
function dhgateImageUrl(string $imgUrl): string
{
    $imgUrl = trim($imgUrl);
    if ($imgUrl === '') {
        return '';
    }
    if (str_starts_with($imgUrl, '//')) {
        return 'https:' . $imgUrl;
    }
    if (preg_match('#^https?://#i', $imgUrl)) {
        return $imgUrl;
    }
    // Relative DHgate image path — prefix is configurable.
    return rtrim((string) DHGATE_IMAGE_BASE_URL, '/') . '/' . ltrim($imgUrl, '/');
}

/**
 * Normalize any DHgate product URL (pt.dhgate.com, m.dhgate.com, www.dhgate.com,
 * with tracking/session query params) to its canonical www.dhgate.com URL:
 *   https://www.dhgate.com/product/{slug}/{itemCode}.html
 */
function dhgateCanonicalProductUrl(string $url): string
{
    $url = trim($url);
    if ($url === '') {
        return '';
    }
    $parts = parse_url($url);
    if (!is_array($parts)) {
        return $url;
    }
    $host = strtolower((string) ($parts['host'] ?? ''));
    $path = (string) ($parts['path'] ?? '');
    if (str_ends_with($host, 'dhgate.com') && preg_match('#^(/product/[^?\#]+\.html)#i', $path, $m)) {
        return 'https://www.dhgate.com' . $m[1];
    }
    return $url;
}

/**
 * Canonical product URL. Prefers a URL supplied by the API/scraper
 * (normalised to https://www.dhgate.com/product/{slug}/{itemCode}.html);
 * otherwise builds https://www.dhgate.com/product/{slug}/{itemCode}.html.
 */
function dhgateProductUrl(array $row): string
{
    foreach (['dhgateProductUrl', 'productUrl', 'url', 'link'] as $field) {
        $url = trim((string) ($row[$field] ?? ''));
        if (preg_match('#^https?://#i', $url)) {
            return dhgateCanonicalProductUrl($url);
        }
    }
    $itemCode = trim((string) ($row['itemCode'] ?? ''));
    $slug = slugify((string) ($row['itemName'] ?? 'product'));
    return 'https://www.dhgate.com/product/' . $slug . '/' . rawurlencode($itemCode) . '.html';
}

/**
 * Build the affiliate tracking link stored in products.affiliate_link
 * (the "View deal" button uses it verbatim).
 *
 * Preference order:
 * 1. A tracking URL already present in the API/feed row — always wins.
 * 2. DHGATE_LINK_TEMPLATE from config, supporting {url} (urlencoded),
 *    {clean_url} (canonical URL), {affiliate_id}, {affiliate_source},
 *    {link_token}, {item_code} and {subid}.
 * 3. DHgate native yfaf tracking format when DHGATE_AFFILIATE_ID and
 *    DHGATE_AFFILIATE_SOURCE / DHGATE_AFFILIATE_LINK_TOKEN are set:
 *    {clean_url}?f=bm%7Caff%7Cyfaf%7C{affiliate_id}%7C{affiliate_source}%7C{link_token}%7C
 * 4. Fallback: clean URL + ?{DHGATE_TRACKING_PARAM}={affiliate_id}.
 *
 * $overrides exists for tools/test_dhgate_map.php (no credentials).
 */
function buildDhgateAffiliateLink(array $row, string $productUrl, array $overrides = []): string
{
    foreach (['trackingUrl', 'affiliateUrl', 'affiliate_url', 'affiliate_link', 'promotionUrl', 'deepLink', 'clickUrl'] as $field) {
        $url = trim((string) ($row[$field] ?? ''));
        if (preg_match('#^https?://#i', $url)) {
            return $url;
        }
    }

    $cleanUrl = dhgateCanonicalProductUrl($productUrl);
    $affiliateId = (string) ($overrides['affiliate_id'] ?? DHGATE_AFFILIATE_ID);
    $affiliateSource = (string) ($overrides['affiliate_source'] ?? (defined('DHGATE_AFFILIATE_SOURCE') ? DHGATE_AFFILIATE_SOURCE : ''));
    $linkToken = (string) ($overrides['link_token'] ?? (defined('DHGATE_AFFILIATE_LINK_TOKEN') ? DHGATE_AFFILIATE_LINK_TOKEN : ''));
    $template = (string) ($overrides['link_template'] ?? DHGATE_LINK_TEMPLATE);
    $subId = (string) ($overrides['subid'] ?? 'mrhub');
    $itemCode = (string) ($row['itemCode'] ?? $row['item_code'] ?? $row['id'] ?? '');

    if ($template !== '') {
        return str_replace(
            ['{url}', '{clean_url}', '{affiliate_id}', '{affiliate_source}', '{link_token}', '{item_code}', '{subid}'],
            [
                rawurlencode($cleanUrl),
                $cleanUrl,
                rawurlencode($affiliateId),
                rawurlencode($affiliateSource),
                rawurlencode($linkToken),
                rawurlencode($itemCode),
                rawurlencode($subId),
            ],
            $template
        );
    }

    if ($affiliateId === '' || $affiliateId === 'YOUR_DHGATE_AFFILIATE_ID_HERE') {
        return $cleanUrl;
    }

    if ($affiliateSource !== '' || $linkToken !== '') {
        $fValue = 'bm|aff|yfaf|' . $affiliateId . '|' . $affiliateSource . '|' . $linkToken . '|';
        $sep = str_contains($cleanUrl, '?') ? '&' : '?';
        return $cleanUrl . $sep . 'f=' . rawurlencode($fValue);
    }

    $param = (string) ($overrides['tracking_param'] ?? DHGATE_TRACKING_PARAM);
    if ($param === '') {
        return $cleanUrl;
    }
    $sep = str_contains($cleanUrl, '?') ? '&' : '?';
    return $cleanUrl . $sep . rawurlencode($param) . '=' . rawurlencode($affiliateId);
}

/**
 * Map one DHgate item.list row to the same normalised product
 * array mapFeedRow() returns for Awin, so cron/sync_dhgate.php
 * can reuse the products table, buildDealSeo() and the upsert
 * pattern unchanged. awin_product_id is stored as "DHG-{itemCode}"
 * (same column, namespaced so it can never collide with an Awin
 * feed id for the same partner row).
 *
 * Quality rules mirror mapFeedRow(): required title/image/code,
 * counterfeit blacklist, price > 0, discount computed (never
 * trusted) and rejected above MAX_DISCOUNT_PCT (85%).
 *
 * Price semantics (item.list): minBuyerPrice/maxBuyerPrice is the
 * ORIGINAL price range across SKUs/tiers; dealMinBuyerPrice /
 * dealMaxBuyerPrice is the actual sale range. We display the
 * lowest sale price against the lowest original price — the same
 * "from" price a shopper sees first. Confirm in the panel if a
 * different tier should be shown.
 */
function mapDhgateItem(array $row, array $categoryIds, array $overrides = []): array
{
    $itemCode = trim((string) ($row['itemCode'] ?? $row['item_code'] ?? $row['product_id'] ?? $row['id'] ?? ''));
    $title = cleanTitle((string) ($row['itemName'] ?? $row['item_name'] ?? $row['title'] ?? $row['name'] ?? ''));
    $image = dhgateImageUrl((string) ($row['imgUrl'] ?? $row['img_url'] ?? $row['image_link'] ?? $row['image_url'] ?? $row['image'] ?? ''));
    if ($itemCode === '' || $title === '' || $image === '') {
        return ['ok' => false, 'reason' => 'missing itemCode/itemName/imgUrl'];
    }
    if (isBlacklisted($title)) {
        return ['ok' => false, 'reason' => 'blacklisted (counterfeit/replica keywords)'];
    }

    $dealPrice = parseFeedPrice($row['dealMinBuyerPrice'] ?? $row['sale_price'] ?? $row['salePrice'] ?? null);
    $listPrice = parseFeedPrice($row['minBuyerPrice'] ?? $row['original_price'] ?? $row['originalPrice'] ?? $row['price'] ?? null);
    $price = $dealPrice ?? $listPrice;
    $original = ($dealPrice !== null && $listPrice !== null && $listPrice > $dealPrice)
        ? $listPrice : null;
    if ($price === null || $price <= 0) {
        return ['ok' => false, 'reason' => 'invalid price'];
    }

    $discount = calculateDiscount($price, $original);
    if ($discount !== null && $discount > MAX_DISCOUNT_PCT) {
        return ['ok' => false, 'reason' => 'discount ' . $discount . '% exceeds max ' . MAX_DISCOUNT_PCT . '% (unrealistic)'];
    }

    $categorySlug = mapFeedCategory(
        (string) ($row['category'] ?? $row['google_product_category'] ?? ''),
        (string) ($row['product_type'] ?? ''),
        $title
    );
    $categoryId = $categoryIds[$categorySlug] ?? $categoryIds['electronics'] ?? null;
    if ($categoryId === null) {
        return ['ok' => false, 'reason' => 'unknown category "' . $categorySlug . '"'];
    }

    // Ensure dhgateProductUrl() can find itemCode even for feed/CSV rows.
    if (!isset($row['itemCode']) && $itemCode !== '') {
        $row['itemCode'] = $itemCode;
    }
    if (!isset($row['itemName']) && $title !== '') {
        $row['itemName'] = $title;
    }
    $productUrl = dhgateProductUrl($row);
    $affiliateLink = buildDhgateAffiliateLink($row, $productUrl, $overrides);

    $rating = null;
    if (isset($row['rating']) && is_numeric($row['rating'])) {
        $rating = max(0.0, min(5.0, (float) $row['rating']));
    }
    $sales = null;
    foreach (['confirmQty', 'sales', 'orders'] as $salesField) {
        if (isset($row[$salesField]) && is_numeric($row[$salesField])) {
            $sales = max(0, (int) $row[$salesField]);
            break;
        }
    }

    $specs = [
        'source' => 'dhgate_direct',
        'item_code' => $itemCode,
        'supplier_id' => isset($row['supplierid']) ? (string) $row['supplierid'] : null,
        'cate_disp_id' => isset($row['cateDispId']) ? (string) $row['cateDispId'] : null,
        // isFreeShip: 0 = free shipping, 1 = not (documented).
        'free_shipping' => isset($row['isFreeShip']) ? ((int) $row['isFreeShip'] === 0) : null,
        'price_range_usd' => [
            'deal_min' => $dealPrice,
            'deal_max' => parseFeedPrice($row['dealMaxBuyerPrice'] ?? null),
            'list_min' => $listPrice,
            'list_max' => parseFeedPrice($row['maxBuyerPrice'] ?? null),
        ],
    ];

    $brand = mb_substr(trim((string) ($row['brand'] ?? '')), 0, 150) ?: null;
    $description = mb_substr(trim((string) ($row['description'] ?? '')), 0, 2000) ?: null;

    $seoInput = [
        'title' => $title,
        'price_usd' => $price,
        'discount_pct' => $discount,
        'brand' => $brand,
        'partner_name' => 'DHgate',
        'category_name' => humanizeSlug($categorySlug),
        'category_slug' => $categorySlug,
        'description' => $description,
        'specs' => $specs,
    ];
    $seo = buildDealSeo($seoInput);

    return ['ok' => true, 'product' => [
        'awin_product_id'    => mb_substr('DHG-' . $itemCode, 0, 100),
        'title'              => $title,
        'slug'               => slugify($title),
        'category_id'        => (int) $categoryId,
        'category_slug'      => $categorySlug,
        'price_usd'          => $price,
        'original_price_usd' => $original,
        'discount_pct'       => $discount,
        'brand'              => $brand,
        'image_url'          => mb_substr($image, 0, 500),
        'affiliate_link'     => mb_substr($affiliateLink, 0, 1000),
        'product_url'        => mb_substr($productUrl, 0, 1000),
        'availability'       => 'in_stock',
        'rating'             => $rating,
        'sales'              => $sales,
        'description'        => $description,
        'specs'              => $specs,
        'clean_title'        => $seo['clean_title'],
        'h1'                 => $seo['h1'],
        'seo_title'          => $seo['seo_title'],
        'seo_description'    => $seo['seo_description'],
        'seo_keywords'       => $seo['seo_keywords'],
    ]];
}
