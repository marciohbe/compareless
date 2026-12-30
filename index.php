<?php
/**
 * MrHub Compara — index.php — Central router + SEO
 * Titles 50-60 chars, descriptions 145-160, brand last, keyword first.
 * Canonical for clean pagination is self-referencing; filtered/sorted
 * views & search emit noindex, follow. Preserves MrHubSeoAdapter.
 * Routes: /, /category/{slug}, /produto/{slug}, /partner/{slug},
 * /search?q=, /about, /how-it-works, /privacy-policy
 */
declare(strict_types=1);
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/tracking_protection.php';
require_once __DIR__ . '/includes/cache.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/seo.php';
require_once __DIR__ . '/includes/catalog_navigation.php';
require_once __DIR__ . '/includes/MrHubSeoAdapter.php';

$route = $_GET['rota'] ?? 'home';
$slug = $_GET['slug'] ?? '';
$rawPage = $_GET['pagina'] ?? '1';
$validPage = is_scalar($rawPage) && preg_match('/^[1-9][0-9]*$/D', (string) $rawPage);
$page = $validPage ? (int) $rawPage : 1;
const MAX_LISTING_PAGES = 200; // Prevents huge OFFSET scans (e.g. OFFSET 195840 / 1675344) that cause MySQL 2006 disconnects.

// Centralized Affiliate Tracking Protection Layer (fail-closed)
$cacheDecision = classifyRequestCacheability($route, $_GET, $_SERVER, $_COOKIE);
$isHtmlCacheable = $cacheDecision['cacheable'];
$htmlCache = CatalogCache::instance();
$htmlCacheKey = null;

if ($isHtmlCacheable) {
    // Allowlist only non-tracking query parameters inside the HTML cache key
    $safeQuery = array_intersect_key($_GET, array_flip(['rota', 'slug', 'pagina', 'category_id', 'partner_id', 'price_min', 'price_max', 'rating_min', 'ordem']));
    $htmlCacheKey = $htmlCache->buildKey('html', ['r' => $route, 's' => $slug, 'p' => $page, 'q' => $safeQuery]);
    $hitMeta = $htmlCache->getMeta($htmlCacheKey, false);
    if ($hitMeta['hit'] && is_string($hitMeta['value']) && $hitMeta['value'] !== '') {
        emitPublicCacheHeaders($cacheDecision['ttl'], min(600, $cacheDecision['ttl']));
        header('X-MrHub-Cache: HIT');
        echo $hitMeta['value'];
        exit;
    }
    emitPublicCacheHeaders($cacheDecision['ttl'], min(600, $cacheDecision['ttl']));
    header('X-MrHub-Cache: MISS');
} else {
    emitPrivateNoCacheHeaders();
    header('X-MrHub-Cache: BYPASS-' . strtoupper($cacheDecision['reason']));
}

// Guard against bot/crawler deep-OFFSET attacks on listing routes.
if (in_array($route, ['home', 'partner', 'search'], true) && $page > MAX_LISTING_PAGES) {
    http_response_code(404);
    emitPrivateNoCacheHeaders();
    $isHtmlCacheable = false;
    $robotsMeta = 'noindex, follow';
    $title = 'Page Not Found | MrHub Compara';
    $desc = 'This archive page exceeds the maximum browsing depth. Explore top deals on MrHub Compara.';
    $canonical = SITE_URL . '/';
    try {
        $pdo = getPDO();
        $categorias = getCategories($pdo);
        $partners = getPartners($pdo);
    } catch (Throwable $e) {
        $categorias = [];
        $partners = [];
    }
    include __DIR__ . '/templates/404.php';
    exit;
}

try {
    $pdo = getPDO();
} catch (Throwable $e) {
    http_response_code(500);
    echo 'Site under maintenance. Please try again shortly.';
    exit;
}

$categorias = getCategories($pdo);
$partners = getPartners($pdo);

/** Shared filter parsing for home / category / partner / search. */
function readFilters(array $base = []): array
{
    $f = $base;
    if (!empty($_GET['partner_id'])) $f['partner_id'] = (int) $_GET['partner_id'];
    if (!empty($_GET['price_max'])) $f['price_max'] = (float) $_GET['price_max'];
    if (!empty($_GET['price_min'])) $f['price_min'] = (float) $_GET['price_min'];
    if (!empty($_GET['rating_min'])) $f['rating_min'] = (float) $_GET['rating_min'];
    return $f;
}

/** True when any non-canonical filter or sort query parameter is active. */
function hasCatalogFilterParams(bool $includeCategory = false): bool
{
    $keys = ['partner_id', 'price_max', 'price_min', 'rating_min', 'ordem'];
    if ($includeCategory) {
        $keys[] = 'category_id';
    }
    foreach ($keys as $k) {
        if (isset($_GET[$k]) && trim((string) $_GET[$k]) !== '') {
            if ($k === 'ordem' && $_GET[$k] === 'priority') {
                continue;
            }
            return true;
        }
    }
    return false;
}

$order = in_array($_GET['ordem'] ?? '', ['priority', 'discount', 'price-asc', 'price-desc', 'rating', 'sales', 'newest'], true)
    ? (string) $_GET['ordem'] : 'priority';

function archiveNotFound(): void
{
    global $categorias, $partners, $isHtmlCacheable;
    $isHtmlCacheable = false;
    http_response_code(404);
    emitPrivateNoCacheHeaders();
    $robotsMeta = 'noindex, follow';
    $title = 'Page Not Found | MrHub Compara';
    $desc = 'This catalog page does not exist. Browse the available departments.';
    $canonical = SITE_URL . '/';
    include __DIR__ . '/templates/404.php';
}

if (!$validPage && in_array($route, ['home', 'category', 'categoria', 'partner', 'search'], true)) { archiveNotFound(); exit; }

// Consolidate only equivalent default pagination. Filtered views keep their own behavior.
$publicPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if ($route === 'home' && !hasCatalogFilterParams(true) && isset($_GET['pagina']) && $publicPath === '/') {
    header('Location: ' . SITE_URL . catalogPageUrl('', $page), true, 301); exit;
}
if (preg_match('~/page/0*1/?$~', $publicPath) && in_array($route, ['home', 'category', 'categoria', 'partner'], true)) {
    $basePath = preg_replace('~/page/0*1/?$~', '', $publicPath) ?: '/';
    header('Location: ' . SITE_URL . catalogPageUrl($basePath, 1, $_GET), true, 301); exit;
}

if ($isHtmlCacheable && $htmlCacheKey !== null) {
    ob_start();
}

switch ($route) {
    case 'home':
        $filters = readFilters();
        if (!empty($_GET['category_id'])) $filters['category_id'] = (int) $_GET['category_id'];
        $hasFilters = hasCatalogFilterParams(true);
        $total = countProducts($pdo, $filters);
        $totalPages = max(1, min(MAX_LISTING_PAGES, (int) ceil($total / PRODUCTS_PER_PAGE)));
        if ($page > $totalPages) { archiveNotFound(); break; }
        $deals = listProducts($pdo, $filters, PRODUCTS_PER_PAGE, ($page - 1) * PRODUCTS_PER_PAGE, $order);
        $biggest = ($page === 1 && $order === 'priority' && $filters === [] && count($deals) >= 8)
            ? array_slice($deals, 0, 8)
            : listProducts($pdo, [], 8, 0, 'priority');
        $topRated = listProducts($pdo, ['rating_min' => 4.0], 8, 0, 'rating');
        $counts = getCategoryCounts($pdo);
        $priceStats = getCategoryPriceStats($pdo);
        // 58 chars: "Deals in Singapore, Malaysia & Philippines | MrHub Compara"
        $title = $page > 1
            ? optimizeTitle('Verified DHgate Deals — Page ' . $page)
            : 'Deals in Singapore, Malaysia & Philippines | MrHub Compara';
        $desc = 'Compare DHgate listings in Singapore, Malaysia & the Philippines: electronics, fashion, home & more. Prices in USD; confirm current prices and shipping in store.';
        $keywords = 'deals Singapore, deals Malaysia, DHgate deals, compare prices Asia, USD deals';
        $canonical = ($page > 1 && !$hasFilters)
            ? (SITE_URL . '/page/' . $page)
            : (SITE_URL . '/');
        if ($hasFilters) {
            $robotsMeta = 'noindex, follow';
        }
        $prevUrl = (!$hasFilters && $page > 1) ? SITE_URL . catalogPageUrl('', $page - 1) : null;
        $nextUrl = (!$hasFilters && $page < $totalPages) ? SITE_URL . catalogPageUrl('', $page + 1) : null;
        $itemList = itemListLd(!empty($deals) ? $deals : $biggest, 'Deals');
        include __DIR__ . '/templates/home.php';
        break;

    case 'categoria':
    case 'category':
        $cat = getCategoryBySlug($pdo, $slug);
        if (!$cat) {
            $isHtmlCacheable = false;
            http_response_code(404);
            emitPrivateNoCacheHeaders();
            $robotsMeta = 'noindex, follow';
            $title = 'Page Not Found | MrHub Compara';
            $desc = 'The category you looked for does not exist. See today’s top deals on MrHub Compara.';
            $canonical = SITE_URL . '/';
            include __DIR__ . '/templates/404.php';
            break;
        }
        $hasFilters = hasCatalogFilterParams(false);
        $filters = readFilters(['category_id' => (int) $cat['id']]);
        $total = countProducts($pdo, $filters);
        $totalPages = max(1, (int) ceil($total / PRODUCTS_PER_PAGE));
        if ($hasFilters) { $totalPages = min(MAX_LISTING_PAGES, $totalPages); }
        if ($page > $totalPages) { archiveNotFound(); break; }
        $products = !$hasFilters
            ? listCategoryArchive($pdo, (int) $cat['id'], PRODUCTS_PER_PAGE, ($page - 1) * PRODUCTS_PER_PAGE)
            : listProducts($pdo, $filters, PRODUCTS_PER_PAGE, ($page - 1) * PRODUCTS_PER_PAGE, $order);
        if ($page > 1 && $products === []) { archiveNotFound(); break; }
        $title = titleCategory($cat, $page);
        $desc = $cat['description_seo'];
        $keywords = implode(', ', json_decode((string) $cat['keywords_api'], true) ?: []);
        $canonical = SITE_URL . '/category/' . $cat['slug'] . ($page > 1 && !$hasFilters ? "/page/{$page}" : '');
        if ($hasFilters) {
            $robotsMeta = 'noindex, follow';
        }
        $prevUrl = (!$hasFilters && $page > 1) ? (SITE_URL . '/category/' . $cat['slug'] . ($page > 2 ? '/page/' . ($page - 1) : '')) : null;
        $nextUrl = (!$hasFilters && $page < $totalPages) ? (SITE_URL . '/category/' . $cat['slug'] . '/page/' . ($page + 1)) : null;
        $faq = faqForCategory($cat['slug']);
        $categoryH1 = categoryH1($cat);
        $allPriceStats = getCategoryPriceStats($pdo);
        $catPriceStats = $allPriceStats[(int) $cat['id']] ?? null;
        $itemList = itemListLd($products, $cat['name'] . ' Deals');
        include __DIR__ . '/templates/category.php';
        break;

    case 'deal':
        if ($slug !== '') {
            $dealRow = getProductBySlug($pdo, $slug);
            if ($dealRow !== null) {
                if (empty($dealRow['verified_product_id'])) {
                    header('Cache-Control: no-store');
                    $catTarget = !empty($dealRow['category_slug']) ? (SITE_URL . '/category/' . rawurlencode((string) $dealRow['category_slug'])) : (SITE_URL . '/');
                    header('Location: ' . $catTarget, true, 302);
                    exit;
                }
                header('Location: ' . SITE_URL . '/produto/' . rawurlencode($slug), true, 301);
                exit;
            }
        }
        http_response_code(404);
        $robotsMeta = 'noindex, follow';
        $title = 'Page Not Found | MrHub Compara';
        $desc = 'The deal you looked for does not exist. See today’s top deals on MrHub Compara.';
        $canonical = SITE_URL . '/';
        include __DIR__ . '/templates/404.php';
        break;

    case 'produto':
        $p = getProductBySlug($pdo, $slug);
        if (!$p) {
            $isHtmlCacheable = false;
            http_response_code(404);
            emitPrivateNoCacheHeaders();
            $robotsMeta = 'noindex, follow';
            $title = 'Page Not Found | MrHub Compara';
            $desc = 'The product you looked for does not exist. See today’s top deals on MrHub Compara.';
            $canonical = SITE_URL . '/';
            include __DIR__ . '/templates/404.php';
            break;
        }
        // Only products with a verified affiliate link from the POST ingestion pipeline are shown.
        if (empty($p['verified_product_id'])) {
            $isHtmlCacheable = false;
            if (ob_get_level() > 0) { ob_end_clean(); }
            emitPrivateNoCacheHeaders();
            $catTarget = !empty($p['category_slug']) ? (SITE_URL . '/category/' . rawurlencode((string) $p['category_slug'])) : (SITE_URL . '/');
            header('Location: ' . $catTarget, true, 302);
            exit;
        }
        $isOutOfStock = (($p['status'] ?? 'active') === 'out_of_stock') || ((int) $p['active'] === 0);
        $history = getPriceHistory($pdo, (int) $p['id'], 30);
        $related = getRelatedProducts($pdo, (int) $p['category_id'], (int) $p['id'], 4);
        // Stored per-deal SEO (computed at import); fall back to builders when missing.
        $title = !empty($p['seo_title']) ? optimizeTitle((string) $p['seo_title'], 60) : titleDeal($p);
        $desc = !empty($p['seo_description']) ? optimizeDesc((string) $p['seo_description'], 160) : descDeal($p);
        $ogImage = $p['image_url'] ?? '';
        $ogType = 'product';
        $canonical = SITE_URL . '/produto/' . $p['slug'];
        $mrhubSeo = $htmlCache->remember('product_seo', ['id' => (string) $p['id']], CACHE_TTL_PRODUCT, static function () use ($pdo, $p): ?array {
            return MrHubSeoAdapter::findForProduct(
                $pdo,
                (string) $p['id'],
                !empty($p['dhgate_id']) ? (string) $p['dhgate_id'] : (!empty($p['awin_product_id']) ? (string) $p['awin_product_id'] : null)
            );
        }, 300);
        if ($mrhubSeo !== null && in_array((string) ($mrhubSeo['publication_status'] ?? ''), ['approved', 'published'], true)) {
            $extTitle = trim((string) ($mrhubSeo['seo_title'] ?? ''));
            if ($extTitle !== '' && mb_strlen($extTitle, 'UTF-8') >= 25 && mb_strlen($extTitle, 'UTF-8') <= 60) {
                $title = optimizeTitle($extTitle, 60);
            }
            $extDesc = trim((string) ($mrhubSeo['meta_description'] ?? ''));
            if ($extDesc !== '' && mb_strlen($extDesc, 'UTF-8') >= 120) {
                $desc = optimizeDesc($extDesc, 160);
            }
        }
        // Legacy descriptions in the database still claim every SKU is checked daily.
        // Show the actual observation date without rewriting 1.7M rows or their URLs.
        $checkedAt = !empty($p['last_checked']) ? strtotime((string) $p['last_checked']) : false;
        $checkLabel = $checkedAt !== false ? 'Last checked ' . date('d M Y', $checkedAt) . ' (USD)' : 'Price shown in USD';
        $desc = preg_replace('/Verified daily in USD|checked daily in USD|updated daily/i', $checkLabel, $desc) ?? $desc;
        $keywords = '';
        include __DIR__ . '/templates/deal.php';
        break;

    case 'partner':
        $partner = getPartnerBySlug($pdo, $slug);
        if (!$partner) {
            $isHtmlCacheable = false;
            http_response_code(404);
            emitPrivateNoCacheHeaders();
            $robotsMeta = 'noindex, follow';
            $title = 'Page Not Found | MrHub Compara';
            $desc = 'The store page you looked for does not exist. See today’s top deals on MrHub Compara.';
            $canonical = SITE_URL . '/';
            include __DIR__ . '/templates/404.php';
            break;
        }
        $hasFilters = hasCatalogFilterParams(false);
        $filters = readFilters(['partner_id' => (int) $partner['id']]);
        $total = countProducts($pdo, $filters);
        $totalPages = max(1, min(MAX_LISTING_PAGES, (int) ceil($total / PRODUCTS_PER_PAGE)));
        if ($page > $totalPages) { archiveNotFound(); break; }
        $products = listProducts($pdo, $filters, PRODUCTS_PER_PAGE, ($page - 1) * PRODUCTS_PER_PAGE, $order);
        $title = optimizeTitle($partner['name'] . ' Deals in Singapore & Malaysia' . ($page > 1 ? " — Page {$page}" : ''));
        $desc = $partner['name'] . ' deals in Singapore, Malaysia & the Philippines with verified USD prices and real discounts. ' . ($partner['commission_note'] ?? '') . ' Prices in USD, checked against partner feeds, with real discounts only. Compare now!';
        $keywords = $partner['name'] . ' deals, ' . $partner['name'] . ' Singapore, compare prices Asia';
        $canonical = SITE_URL . '/partner/' . $partner['slug'] . ($page > 1 && !$hasFilters ? "/page/{$page}" : '');
        if ($hasFilters) {
            $robotsMeta = 'noindex, follow';
        }
        $prevUrl = (!$hasFilters && $page > 1) ? (SITE_URL . '/partner/' . $partner['slug'] . ($page > 2 ? '/page/' . ($page - 1) : '')) : null;
        $nextUrl = (!$hasFilters && $page < $totalPages) ? (SITE_URL . '/partner/' . $partner['slug'] . '/page/' . ($page + 1)) : null;
        $partnerH1 = partnerH1($partner);
        $itemList = itemListLd($products, $partner['name'] . ' Deals');
        include __DIR__ . '/templates/partner.php';
        break;

    case 'search':
        $q = trim((string) ($_GET['q'] ?? ''));
        $searchOrder = isset($_GET['ordem']) ? $order : 'rating';
        $filters = readFilters($q !== '' ? ['search' => $q] : []);
        if ($q !== '') {
            $searchRes = searchProductsWithCount($pdo, $filters, PRODUCTS_PER_PAGE, ($page - 1) * PRODUCTS_PER_PAGE, $searchOrder);
            $total = $searchRes['total'];
            $totalPages = max(1, min(MAX_LISTING_PAGES, (int) ceil($total / PRODUCTS_PER_PAGE)));
            if ($page > $totalPages) { archiveNotFound(); break; }
            $products = $searchRes['products'];
        } else {
            $total = 0;
            $totalPages = 1;
            $products = [];
        }
        $title = $q !== '' ? optimizeTitle('Search results for ' . $q) : 'Search Deals | MrHub Compara';
        $desc = 'Search results for ' . $q . ' — compare deals in Singapore, Malaysia & the Philippines with verified USD prices.';
        $keywords = '';
        $canonical = SITE_URL . '/search' . ($q !== '' ? '?q=' . urlencode($q) : '');
        $robotsMeta = 'noindex, follow';
        include __DIR__ . '/templates/search.php';
        break;

    case 'about':
        $title = 'About MrHub Compara: Deals Compared Across Asia';
        $desc = 'MrHub Compara curates daily deals from DHgate and verified partners for Singapore, Malaysia & the Philippines. USD prices, real discounts, transparent affiliate links.';
        $keywords = 'about MrHub Compara, compare deals Asia, DHgate affiliate';
        $canonical = SITE_URL . '/about';
        include __DIR__ . '/templates/about.php';
        break;

    case 'how-it-works':
        $title = 'How MrHub Compara Works: Verified Deals in USD';
        $desc = 'How MrHub Compara checks prices via the DHgate API, filters deals by quality, and records price changes when observed. Free for you, always in USD. Compare deals across Asia with confidence.';
        $keywords = 'how MrHub Compara works, verified deals, DHgate affiliate';
        $canonical = SITE_URL . '/how-it-works';
        include __DIR__ . '/templates/how-it-works.php';
        break;

    case 'privacy-policy':
        $title = 'Privacy Policy of MrHub Compara | Deals in Asia';
        $desc = 'Privacy Policy of MrHub Compara: how we collect and use data, cookies and affiliate tracking links. Your data stays yours — read the full policy to see exactly what we store and why we protect your privacy.';
        $keywords = 'privacy policy MrHub Compara';
        $canonical = SITE_URL . '/privacy-policy';
        include __DIR__ . '/templates/privacy-policy.php';
        break;

    case '410':
        http_response_code(410);
        $robotsMeta = 'noindex, follow';
        $title = 'Deal No Longer Available | MrHub Compara';
        $desc = 'This deal is no longer available on the partner store.';
        $keywords = '';
        $canonical = SITE_URL . '/';
        include __DIR__ . '/templates/410.php';
        break;

    default:
        $isHtmlCacheable = false;
        http_response_code(404);
        emitPrivateNoCacheHeaders();
        $robotsMeta = 'noindex, follow';
        $title = 'Page Not Found | MrHub Compara';
        $desc = 'The page you looked for does not exist. See today’s top deals on the MrHub Compara home page.';
        $keywords = '';
        $canonical = SITE_URL . '/';
        include __DIR__ . '/templates/404.php';
        break;
}

if (ob_get_level() > 0 && $htmlCacheKey !== null) {
    $renderedHtml = (string) ob_get_clean();
    if ($isHtmlCacheable && http_response_code() === 200 && !responseHasSetCookie() && $renderedHtml !== '') {
        $htmlCache->set($htmlCacheKey, $renderedHtml, $cacheDecision['ttl']);
    }
    echo $renderedHtml;
}
