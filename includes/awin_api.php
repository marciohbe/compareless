<?php
/**
 * MrHub Compara — includes/awin_api.php
 * Awin Publisher Product Feed (Google Format / JSONL) + deep links.
 *
 * VERIFIED endpoints (Awin docs — do not invent others):
 * - Feed download:
 *   GET https://api.awin.com/publishers/{PUBLISHER_ID}/awinfeeds/download/{ADVERTISER_ID}-retail-{LOCALE}.jsonl
 *   Header: Authorization: Bearer <AWIN_API_TOKEN>
 *   Rate limit: max 5 requests/minute, no concurrent requests
 *   to the same feed.
 * - Deep link:
 *   https://www.awin1.com/cread.php?awinmid={ADVERTISER_ID}&awinaffid={PUBLISHER_ID}&ued={urlencoded destination URL}
 *   If the feed already provides aw_deep_link, prefer it.
 *
 * The API token is NEVER exposed in the frontend, logs or URLs.
 * This file is server-side only (.htaccess blocks /includes/).
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/seo.php';

/** Build the Awin feed download URL for one allowlisted partner. */
function awinFeedUrl(array $partner): string
{
    $locale = $partner['locale'] ?? AWIN_DEFAULT_LOCALE;
    return sprintf(
        '%s/%s/awinfeeds/download/%d-retail-%s.jsonl',
        rtrim(AWIN_FEED_BASE_URL, '/'),
        rawurlencode((string) AWIN_PUBLISHER_ID),
        (int) $partner['advertiser_id'],
        rawurlencode((string) $locale)
    );
}

/**
 * Build an Awin tracking deep link (cread.php).
 * Prefer the feed's aw_deep_link when present — see mapFeedRow().
 */
function buildAwinDeepLink(int $advertiserId, string $destinationUrl): string
{
    return 'https://www.awin1.com/cread.php?awinmid=' . $advertiserId
        . '&awinaffid=' . rawurlencode((string) AWIN_PUBLISHER_ID)
        . '&ued=' . rawurlencode($destinationUrl);
}

/**
 * Parse a price from a Google feed price string.
 * Accepts "USD 25.99", "25.99 USD", "$25.99", "25.99".
 * Returns null when no number can be read.
 */
function parseFeedPrice(mixed $raw): ?float
{
    if ($raw === null || $raw === '') {
        return null;
    }
    if (is_numeric($raw)) {
        return (float) $raw;
    }
    if (!is_string($raw)) {
        return null;
    }
    if (preg_match('/([0-9]+(?:\.[0-9]+)?)/', str_replace(',', '', $raw), $m)) {
        return round((float) $m[1], 2);
    }
    return null;
}

/**
 * Parse one JSONL line from the Awin Google-format feed.
 * Returns a normalised row array, or null for blank/invalid lines.
 *
 * Google feed fields used: id, title, description, link, image_link,
 * price, sale_price, brand, google_product_category, product_type,
 * availability, aw_deep_link.
 */
function parseAwinFeedLine(string $line): ?array
{
    $line = trim($line);
    if ($line === '') {
        return null;
    }
    $row = json_decode($line, true);
    if (!is_array($row)) {
        return null;
    }
    return $row;
}

/**
 * Map a raw feed row to a normalised product array.
 * Returns ['ok' => true, 'product' => [...]] or
 * ['ok' => false, 'reason' => '...'] when the row fails quality rules.
 * No database access here — pure mapping + validation, so
 * tools/test_awin.php can reuse it without credentials or a DB.
 *
 * @param array $row        Raw feed row (decoded JSON)
 * @param array $partner    Allowlist partner entry (advertiser_id, name, slug)
 * @param array $categoryIds Map of category slug => category id
 */
function mapFeedRow(array $row, array $partner, array $categoryIds): array
{
    $advertiserId = (int) ($row['advertiser_id'] ?? $row['awin_advertiser_id'] ?? $partner['advertiser_id']);

    // --- Allowlist enforcement: never import another advertiser ---
    if ($advertiserId !== (int) $partner['advertiser_id']) {
        return ['ok' => false, 'reason' => 'advertiser ' . $advertiserId . ' not in allowlist for this feed'];
    }

    $id = trim((string) ($row['id'] ?? ''));
    $title = cleanTitle((string) ($row['title'] ?? ''));
    $link = trim((string) ($row['link'] ?? ''));
    $image = trim((string) ($row['image_link'] ?? ''));
    if ($id === '' || $title === '' || $link === '' || $image === '') {
        return ['ok' => false, 'reason' => 'missing id/title/link/image'];
    }
    if (isBlacklisted($title)) {
        return ['ok' => false, 'reason' => 'blacklisted (counterfeit/replica keywords)'];
    }

    $availability = strtolower(trim((string) ($row['availability'] ?? 'in_stock')));
    if (!in_array($availability, ['in_stock', 'in stock'], true)) {
        return ['ok' => false, 'reason' => 'availability is "' . $availability . '", not in stock'];
    }

    // sale_price is the current price; price is the original price.
    $salePrice = parseFeedPrice($row['sale_price'] ?? null);
    $listPrice = parseFeedPrice($row['price'] ?? null);
    $price = $salePrice ?? $listPrice;
    $original = ($salePrice !== null && $listPrice !== null && $listPrice > $salePrice) ? $listPrice : null;
    if ($price === null || $price <= 0) {
        return ['ok' => false, 'reason' => 'invalid price'];
    }
    if ($original !== null && $original <= $price) {
        $original = null;
    }

    $discount = calculateDiscount($price, $original);
    // Reject unrealistic discounts (MaxPet audit finding: -90%/-96%
    // "discounts" destroy trust). Log + skip, never display them.
    if ($discount !== null && $discount > MAX_DISCOUNT_PCT) {
        return ['ok' => false, 'reason' => 'discount ' . $discount . '% exceeds max ' . MAX_DISCOUNT_PCT . '% (unrealistic)'];
    }

    $categorySlug = mapFeedCategory(
        (string) ($row['google_product_category'] ?? ''),
        (string) ($row['product_type'] ?? ''),
        $title
    );
    $categoryId = $categoryIds[$categorySlug] ?? $categoryIds['electronics'] ?? null;
    if ($categoryId === null) {
        return ['ok' => false, 'reason' => 'unknown category "' . $categorySlug . '"'];
    }

    // Deep link: prefer the feed's aw_deep_link, else build cread.php.
    $deepLink = trim((string) ($row['aw_deep_link'] ?? ''));
    if ($deepLink === '') {
        $deepLink = buildAwinDeepLink((int) $partner['advertiser_id'], $link);
    }

    $rating = null;
    if (isset($row['rating']) && is_numeric($row['rating'])) {
        $rating = max(0.0, min(5.0, (float) $row['rating']));
    }
    $sales = null;
    if (isset($row['sales']) && is_numeric($row['sales'])) {
        $sales = max(0, (int) $row['sales']);
    }

    // Per-deal SEO (2026-12-04 audit): computed here so the cron
    // stores clean_title / h1 / seo_title / seo_description /
    // seo_keywords on INSERT and on every UPDATE.
    $seoInput = [
        'title' => $title,
        'price_usd' => $price,
        'discount_pct' => $discount,
        'brand' => mb_substr(trim((string) ($row['brand'] ?? '')), 0, 150) ?: null,
        'partner_name' => $partner['name'],
        'category_name' => humanizeSlug($categorySlug),
        'category_slug' => $categorySlug,
        'description' => mb_substr(trim((string) ($row['description'] ?? '')), 0, 2000) ?: null,
        'specs' => [
            'google_product_category' => (string) ($row['google_product_category'] ?? ''),
            'product_type' => (string) ($row['product_type'] ?? ''),
        ],
    ];
    $seo = buildDealSeo($seoInput);

    return ['ok' => true, 'product' => [
        'awin_product_id'    => mb_substr($id, 0, 100),
        'title'              => $title,
        'slug'               => slugify($title),
        'category_id'        => (int) $categoryId,
        'category_slug'      => $categorySlug,
        'price_usd'          => $price,
        'original_price_usd' => $original,
        'discount_pct'       => $discount,
        'brand'              => $seoInput['brand'],
        'image_url'          => mb_substr($image, 0, 500),
        'affiliate_link'     => mb_substr($deepLink, 0, 1000),
        'product_url'        => mb_substr($link, 0, 1000),
        'availability'       => $availability,
        'rating'             => $rating,
        'sales'              => $sales,
        'description'        => $seoInput['description'],
        'specs'              => $seoInput['specs'],
        'clean_title'        => $seo['clean_title'],
        'h1'                 => $seo['h1'],
        'seo_title'          => $seo['seo_title'],
        'seo_description'    => $seo['seo_description'],
        'seo_keywords'       => $seo['seo_keywords'],
    ]];
}

/**
 * Download one partner feed to a temp file, then stream it line by
 * line, calling $onRow(array $row, int $lineNo) for each parsed row.
 * Memory-safe for shared hosting (128M): the whole feed is never
 * held in memory. Returns ['lines' => int, 'bytes' => int].
 *
 * @throws RuntimeException on HTTP / cURL errors or missing credentials
 */
function fetchAwinFeed(array $partner, callable $onRow): array
{
    if (AWIN_PUBLISHER_ID === 'YOUR_AWIN_PUBLISHER_ID_HERE' || AWIN_API_TOKEN === 'YOUR_AWIN_API_TOKEN_HERE') {
        throw new RuntimeException('Awin credentials are placeholders. Fill AWIN_PUBLISHER_ID and AWIN_API_TOKEN in config/config.php (Awin UI > Settings > API Credentials).');
    }

    $url = awinFeedUrl($partner);
    $tmp = tempnam(sys_get_temp_dir(), 'awin_feed_');
    if ($tmp === false) {
        throw new RuntimeException('Could not create a temp file for the Awin feed.');
    }
    $fp = fopen($tmp, 'wb');
    if ($fp === false) {
        throw new RuntimeException('Could not open temp file for the Awin feed.');
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_FILE           => $fp,
        CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . AWIN_API_TOKEN, 'Accept: application/json'],
        CURLOPT_TIMEOUT        => CURL_TIMEOUT,
        CURLOPT_CONNECTTIMEOUT => CURL_CONNECT_TIMEOUT,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 3,
        CURLOPT_USERAGENT      => 'MrHubCompara/1.0 (+https://mrhubcompara.com)',
    ]);
    curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);
    fclose($fp);

    if ($curlErr !== '') {
        unlink($tmp);
        throw new RuntimeException('Awin feed download failed (cURL): ' . $curlErr);
    }
    if ($httpCode === 401 || $httpCode === 403) {
        unlink($tmp);
        throw new RuntimeException('Awin feed download failed (HTTP ' . $httpCode . '). Check AWIN_PUBLISHER_ID / AWIN_API_TOKEN and that the advertiser programme is joined.');
    }
    if ($httpCode === 429) {
        unlink($tmp);
        throw new RuntimeException('Awin rate limit hit (HTTP 429, max 5 requests/minute). Wait and retry — the sync sleeps 12s between partners.');
    }
    if ($httpCode < 200 || $httpCode >= 300) {
        unlink($tmp);
        throw new RuntimeException('Awin feed download failed (HTTP ' . $httpCode . ').');
    }

    $lines = 0;
    $fh = fopen($tmp, 'rb');
    if ($fh !== false) {
        while (($line = fgets($fh)) !== false) {
            $lines++;
            $row = parseAwinFeedLine($line);
            if ($row !== null) {
                $onRow($row, $lines);
            }
        }
        fclose($fh);
    }
    $bytes = filesize($tmp) ?: 0;
    unlink($tmp);
    return ['lines' => $lines, 'bytes' => $bytes];
}
