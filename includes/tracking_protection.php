<?php
/**
 * MrHub Compara — includes/tracking_protection.php
 * Centralized Affiliate Tracking Protection Layer (fail-closed).
 *
 * Guarantees:
 *   - Sensitive routes (clicks, redirects, API, cron, search, webhooks,
 *     postbacks, auth, personalized responses) are NEVER publicly cached.
 *   - Query strings needed for affiliate attribution/UTMs are NEVER stripped.
 *   - Responses carrying Set-Cookie or session/auth cookies NEVER enter
 *     shared HTML cache.
 *   - Tokens and cookies are NEVER written to logs.
 */
declare(strict_types=1);

/** Routes that are never safe for shared public HTML caching. */
const TRACKING_PRIVATE_ROUTES = [
    'search', '404', '410', 'api', 'cron', 'go', 'out',
    'click', 'track', 'redirect', 'webhook', 'postback', 'admin',
];

/** Default public TTLs (seconds) aligned with catalog update frequency. */
const CACHE_TTL_HOME       = 600;   // 10 min
const CACHE_TTL_CATEGORY   = 900;   // 15 min
const CACHE_TTL_PRODUCT    = 1800;  // 30 min
const CACHE_TTL_PARTNER    = 900;   // 15 min
const CACHE_TTL_SEARCH     = 300;   // 5 min (data-level popular searches only)
const CACHE_TTL_RELATED    = 900;   // 15 min
const CACHE_TTL_ARTICLE    = 86400; // 24 h (about, how-it-works, privacy-policy)
const CACHE_TTL_SITEMAP    = 86400; // 24 h (immutable release shards)
const CACHE_TTL_TAXONOMY   = 3600;  // 1 h (categories & partners)

/** Query parameter names or prefixes associated with tracking, attribution, or auth. */
function isTrackingOrAuthQueryParam(string $name): bool
{
    $n = strtolower($name);
    if (str_starts_with($n, 'utm_')) {
        return true;
    }
    static $exact = [
        'gclid' => true, 'fbclid' => true, 'msclkid' => true, 'ttclid' => true,
        'dclid' => true, 'yclid' => true, 'twclid' => true, 'wbraid' => true, 'gbraid' => true,
        'subid' => true, 'sub_id' => true, 'clickid' => true, 'click_id' => true,
        'aff_id' => true, 'affiliate_id' => true, 'ref' => true, 'referrer' => true,
        'f' => true, 'pid' => true, 'dspm' => true, 'scm_id' => true,
        'resource_id' => true, 'skuid' => true, 'token' => true, 'code' => true,
        'auth' => true, 'session' => true, 'sid' => true, 'awc' => true,
    ];
    return isset($exact[$n]);
}

/** Cookie prefixes/names indicating session, auth, or personalized tracking state. */
function hasSensitiveCookie(array $cookies): bool
{
    if ($cookies === []) {
        return false;
    }
    foreach (array_keys($cookies) as $name) {
        $n = strtolower((string) $name);
        if (
            $n === 'phpsessid'
            || str_contains($n, 'sess')
            || str_contains($n, 'admin')
            || str_contains($n, 'auth')
            || str_contains($n, 'token')
            || str_contains($n, 'aff_')
            || str_contains($n, 'mrhub_')
            || str_starts_with($n, 'wordpress_')
            || str_starts_with($n, 'wp-')
        ) {
            return true;
        }
    }
    return false;
}

/** Check if response headers already contain Set-Cookie. */
function responseHasSetCookie(): bool
{
    if (PHP_SAPI === 'cli') {
        return false;
    }
    foreach (headers_list() as $h) {
        if (stripos($h, 'Set-Cookie:') === 0) {
            return true;
        }
    }
    return false;
}

/** Check if the HTTP request path matches any sensitive prefix. */
function isSensitiveRequestPath(string $path): bool
{
    $p = '/' . ltrim(strtolower($path), '/');
    static $prefixes = [
        '/api/', '/cron/', '/go/', '/out/', '/click/',
        '/track/', '/redirect/', '/webhook/', '/postback/', '/admin/',
    ];
    foreach ($prefixes as $prefix) {
        if (str_starts_with($p, $prefix) || $p === rtrim($prefix, '/')) {
            return true;
        }
    }
    return false;
}

/**
 * Determine TTL for a public catalog route, or 0 if not publicly cacheable.
 */
function publicRouteTtl(string $route): int
{
    return match ($route) {
        'home'                              => CACHE_TTL_HOME,
        'categoria', 'category'             => CACHE_TTL_CATEGORY,
        'produto'                           => CACHE_TTL_PRODUCT,
        'partner'                           => CACHE_TTL_PARTNER,
        'about', 'how-it-works', 'privacy-policy' => CACHE_TTL_ARTICLE,
        default                             => 0,
    };
}

/**
 * Fail-closed classification of an incoming HTTP request.
 *
 * @return array{cacheable: bool, reason: string, ttl: int}
 */
function classifyRequestCacheability(string $route, array $get, array $server, array $cookies): array
{
    $method = strtoupper((string) ($server['REQUEST_METHOD'] ?? 'GET'));
    if ($method !== 'GET' && $method !== 'HEAD') {
        return ['cacheable' => false, 'reason' => 'non_get_method', 'ttl' => 0];
    }

    if (in_array($route, TRACKING_PRIVATE_ROUTES, true)) {
        return ['cacheable' => false, 'reason' => 'private_route', 'ttl' => 0];
    }

    $uriPath = (string) (parse_url((string) ($server['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
    if (isSensitiveRequestPath($uriPath)) {
        return ['cacheable' => false, 'reason' => 'sensitive_path', 'ttl' => 0];
    }

    $auth = (string) ($server['HTTP_AUTHORIZATION'] ?? $server['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if ($auth !== '' || !empty($server['HTTP_X_API_KEY'])) {
        return ['cacheable' => false, 'reason' => 'authorization_header', 'ttl' => 0];
    }

    if (hasSensitiveCookie($cookies)) {
        return ['cacheable' => false, 'reason' => 'sensitive_cookie', 'ttl' => 0];
    }

    if (responseHasSetCookie()) {
        return ['cacheable' => false, 'reason' => 'set_cookie_header', 'ttl' => 0];
    }

    foreach (array_keys($get) as $k) {
        if (isTrackingOrAuthQueryParam((string) $k)) {
            return ['cacheable' => false, 'reason' => 'tracking_query_param', 'ttl' => 0];
        }
    }

    $ttl = publicRouteTtl($route);
    if ($ttl <= 0) {
        return ['cacheable' => false, 'reason' => 'unknown_route', 'ttl' => 0];
    }

    return ['cacheable' => true, 'reason' => 'public_catalog', 'ttl' => $ttl];
}

/** Emit strict private no-cache headers for dynamic/sensitive/tracking responses. */
function emitPrivateNoCacheHeaders(): void
{
    if (headers_sent()) {
        return;
    }
    header('Cache-Control: private, no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');
    header('Expires: 0');
}

/** Emit safe public cache headers (never overriding Set-Cookie). */
function emitPublicCacheHeaders(int $ttl, int $swr = 600): void
{
    if (headers_sent() || responseHasSetCookie()) {
        return;
    }
    $ttl = max(60, min(86400, $ttl));
    $swr = max(0, min(3600, $swr));
    header("Cache-Control: public, max-age={$ttl}, stale-while-revalidate={$swr}");
    header_remove('Pragma');
}
