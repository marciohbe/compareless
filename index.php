<?php
/**
 * MrHub Compara — index.php — Central router + SEO
 * Titles 50-60 chars, descriptions 145-160, brand last, keyword first.
 * Canonical for pagination is its own. Search = noindex, follow.
 * Routes: /, /category/{slug}, /deal/{slug}, /partner/{slug},
 * /search?q=, /about, /how-it-works, /privacy-policy
 */
declare(strict_types=1);
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/seo.php';

$route = $_GET['rota'] ?? 'home';
$slug = $_GET['slug'] ?? '';
$page = max(1, (int) ($_GET['pagina'] ?? 1));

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
$order = in_array($_GET['ordem'] ?? '', ['discount', 'price-asc', 'price-desc', 'rating', 'sales', 'newest'], true)
    ? (string) $_GET['ordem'] : 'discount';

switch ($route) {
    case 'home':
        $filters = readFilters();
        if (!empty($_GET['category_id'])) $filters['category_id'] = (int) $_GET['category_id'];
        $total = countProducts($pdo, $filters);
        $totalPages = max(1, (int) ceil($total / PRODUCTS_PER_PAGE));
        $page = min($page, $totalPages);
        $deals = listProducts($pdo, $filters, PRODUCTS_PER_PAGE, ($page - 1) * PRODUCTS_PER_PAGE, $order);
        $biggest = listProducts($pdo, [], 8, 0, 'discount');
        $newest = listProducts($pdo, [], 8, 0, 'newest');
        $counts = getCategoryCounts($pdo);
        // 58 chars: "Deals in Singapore, Malaysia & Philippines | MrHub Compara"
        $title = 'Deals in Singapore, Malaysia & Philippines | MrHub Compara';
        $desc = 'Compare the best deals in Singapore, Malaysia & the Philippines: electronics, fashion, home & more from DHgate via Awin. Verified USD prices, real discounts, updated daily.';
        $keywords = 'deals Singapore, deals Malaysia, DHgate deals, compare prices Asia, USD deals';
        $canonical = SITE_URL . '/';
        $itemList = itemListLd(!empty($deals) ? $deals : $biggest, 'Deals');
        include __DIR__ . '/templates/home.php';
        break;

    case 'category':
        $cat = getCategoryBySlug($pdo, $slug);
        if (!$cat) { http_response_code(404); include __DIR__ . '/templates/404.php'; break; }
        $filters = readFilters(['category_id' => (int) $cat['id']]);
        $total = countProducts($pdo, $filters);
        $totalPages = max(1, (int) ceil($total / PRODUCTS_PER_PAGE));
        $page = min($page, $totalPages);
        $products = listProducts($pdo, $filters, PRODUCTS_PER_PAGE, ($page - 1) * PRODUCTS_PER_PAGE, $order);
        $title = titleCategory($cat, $page);
        $desc = $cat['description_seo'];
        $keywords = implode(', ', json_decode((string) $cat['keywords_api'], true) ?: []);
        $canonical = SITE_URL . '/category/' . $cat['slug'] . ($page > 1 ? "/page/{$page}" : '');
        $faq = faqForCategory($cat['slug']);
        $categoryH1 = categoryH1($cat);
        $itemList = itemListLd($products, $cat['name'] . ' Deals');
        include __DIR__ . '/templates/category.php';
        break;

    case 'deal':
        $p = getProductBySlug($pdo, $slug);
        if (!$p) { http_response_code(404); include __DIR__ . '/templates/404.php'; break; }
        if ((int) $p['active'] === 0) {
            if (!empty($p['category_slug'])) {
                header('Location: ' . SITE_URL . '/category/' . $p['category_slug'], true, 301);
                exit;
            }
            http_response_code(410);
            include __DIR__ . '/templates/410.php';
            break;
        }
        $history = getPriceHistory($pdo, (int) $p['id'], 30);
        $related = getRelatedProducts($pdo, (int) $p['category_id'], (int) $p['id'], 4);
        // Stored per-deal SEO (computed at import); fall back to the
        // builders when an old row has no seo_* fields yet.
        $title = !empty($p['seo_title']) ? $p['seo_title'] : titleDeal($p);
        $desc = !empty($p['seo_description']) ? $p['seo_description'] : descDeal($p);
        $keywords = !empty($p['seo_keywords']) ? $p['seo_keywords'] : ($p['category_name'] . ', ' . ($p['partner_name'] ?? 'DHgate') . ' deals, Singapore deals, Malaysia deals');
        $ogImage = $p['image_url'] ?? '';
        $ogType = 'product';
        $canonical = SITE_URL . '/deal/' . $p['slug'];
        include __DIR__ . '/templates/deal.php';
        break;

    case 'partner':
        $partner = getPartnerBySlug($pdo, $slug);
        if (!$partner) { http_response_code(404); include __DIR__ . '/templates/404.php'; break; }
        $filters = readFilters(['partner_id' => (int) $partner['id']]);
        $total = countProducts($pdo, $filters);
        $totalPages = max(1, (int) ceil($total / PRODUCTS_PER_PAGE));
        $page = min($page, $totalPages);
        $products = listProducts($pdo, $filters, PRODUCTS_PER_PAGE, ($page - 1) * PRODUCTS_PER_PAGE, $order);
        $title = optimizeTitle($partner['name'] . ' Deals in Singapore & Malaysia');
        $desc = $partner['name'] . ' deals in Singapore, Malaysia & the Philippines with verified USD prices and real discounts. ' . ($partner['commission_note'] ?? '') . ' Prices in USD, checked daily, with real discounts only. Compare now!';
        $keywords = $partner['name'] . ' deals, ' . $partner['name'] . ' Singapore, compare prices Asia';
        $canonical = SITE_URL . '/partner/' . $partner['slug'] . ($page > 1 ? "/page/{$page}" : '');
        $partnerH1 = partnerH1($partner);
        include __DIR__ . '/templates/partner.php';
        break;

    case 'search':
        $q = trim((string) ($_GET['q'] ?? ''));
        $filters = readFilters($q !== '' ? ['search' => $q] : []);
        $total = $q !== '' ? countProducts($pdo, $filters) : 0;
        $totalPages = max(1, (int) ceil($total / PRODUCTS_PER_PAGE));
        $page = min($page, $totalPages);
        $products = $q !== '' ? listProducts($pdo, $filters, PRODUCTS_PER_PAGE, ($page - 1) * PRODUCTS_PER_PAGE, $order) : [];
        $title = $q !== '' ? optimizeTitle('Search results for ' . $q) : 'Search Deals | MrHub Compara';
        $desc = 'Search results for ' . $q . ' — compare deals in Singapore, Malaysia & the Philippines with verified USD prices.';
        $keywords = $q !== '' ? $q . ' deals, ' . $q . ' Singapore, compare prices Asia' : 'search deals Singapore, DHgate deals, compare prices Asia';
        $canonical = SITE_URL . '/search?q=' . urlencode($q);
        $robotsMeta = 'noindex, follow';
        include __DIR__ . '/templates/search.php';
        break;

    case 'about':
        $title = 'About MrHub Compara: Deals Compared Across Asia';
        $desc = 'MrHub Compara curates daily deals from Awin partners like DHgate for Singapore, Malaysia & the Philippines. USD prices, real discounts, transparent affiliate links.';
        $keywords = 'about MrHub Compara, compare deals Asia, DHgate affiliate';
        $canonical = SITE_URL . '/about';
        include __DIR__ . '/templates/about.php';
        break;

    case 'how-it-works':
        $title = 'How MrHub Compara Works: Verified Deals in USD';
        $desc = 'How MrHub Compara checks prices via the Awin feed, filters deals by quality, and tracks price history every day. Free for you, always in USD. Compare deals across Asia with confidence.';
        $keywords = 'how MrHub Compara works, verified deals, Awin affiliate';
        $canonical = SITE_URL . '/how-it-works';
        include __DIR__ . '/templates/how-it-works.php';
        break;

    case 'privacy-policy':
        $title = 'Privacy Policy of MrHub Compara | Deals in Asia';
        $desc = 'Privacy Policy of MrHub Compara: how we collect and use data, cookies and Awin affiliate links. Your data stays yours — read the full policy to see exactly what we store and why we protect your privacy.';
        $keywords = 'privacy policy MrHub Compara';
        $canonical = SITE_URL . '/privacy-policy';
        include __DIR__ . '/templates/privacy-policy.php';
        break;

    case '410':
        http_response_code(410);
        $title = 'Deal No Longer Available | MrHub Compara';
        $desc = 'This deal is no longer available on the partner store.';
        $keywords = 'deals Singapore, DHgate deals, compare prices Asia';
        $canonical = SITE_URL . '/';
        include __DIR__ . '/templates/410.php';
        break;

    default:
        http_response_code(404);
        $title = 'Page Not Found | MrHub Compara';
        $desc = 'The page you looked for does not exist. See today’s top deals on the MrHub Compara home page.';
        $keywords = 'deals Singapore, DHgate deals, compare prices Asia';
        $canonical = SITE_URL . '/';
        include __DIR__ . '/templates/404.php';
        break;
}
