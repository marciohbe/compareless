<?php
/**
 * MrHub Compara — includes/dhgate_scraper.php
 * DHgate product scraper (via m.dhgate.com HTTP/2 endpoints) +
 * canonical product URL normalization + yfaf affiliate link builder.
 *
 * Works standalone without DHgate Open Platform OAuth credentials,
 * outputting rows compatible with mapDhgateItem() and upsertDhgateProduct().
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/dhgate_api.php';

/**
 * Fetch one m.dhgate.com page over HTTP/2.
 *
 * @throws RuntimeException on cURL failure, HTTP >= 400, or WAF/CAPTCHA block
 */
function dhgateScrapeHttpGet(string $url): string
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 4,
        CURLOPT_TIMEOUT        => CURL_TIMEOUT,
        CURLOPT_CONNECTTIMEOUT => CURL_CONNECT_TIMEOUT,
        CURLOPT_HTTP_VERSION   => CURL_HTTP_VERSION_2_0,
        CURLOPT_ENCODING       => '',
        CURLOPT_HTTPHEADER     => [
            'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
            'Accept-Language: en-US,en;q=0.9',
            'Cache-Control: no-cache',
        ],
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1',
    ]);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    if ($err !== '' || $body === false) {
        throw new RuntimeException('DHgate scraper cURL error: ' . $err);
    }
    if ($code === 403 || str_contains($body, 'errors.edgesuite.net')) {
        throw new RuntimeException("DHgate scraper blocked by Akamai/WAF (HTTP {$code}) for {$url}.");
    }
    if ($code < 200 || $code >= 300) {
        throw new RuntimeException("DHgate scraper returned HTTP {$code} for {$url}.");
    }
    if (stripos($body, 'g-recaptcha') !== false || stripos($body, 'cf-turnstile') !== false) {
        throw new RuntimeException("DHgate scraper encountered a CAPTCHA challenge for {$url}.");
    }
    return $body;
}

/**
 * Extract the numeric DHgate itemCode from a product URL.
 */
function dhgateExtractItemCode(string $url): string
{
    if (preg_match('#/product/[^/?\#]+/([0-9]+)\.html#i', $url, $m)) {
        return $m[1];
    }
    return '';
}

/**
 * Parse a price range string such as "US $23.22 - 36.89" or "$12.32".
 * Returns [minPrice, maxPrice].
 *
 * @return array{0: ?float, 1: ?float}
 */
function dhgateParsePriceRangeText(string $text): array
{
    $clean = str_replace(',', '', $text);
    if (!preg_match_all('/([0-9]+(?:\.[0-9]{1,2})?)/', $clean, $m) || empty($m[1])) {
        return [null, null];
    }
    $vals = array_values(array_filter(array_map('floatval', $m[1]), fn(float $v) => $v > 0));
    if ($vals === []) {
        return [null, null];
    }
    return [min($vals), max($vals)];
}

/**
 * Parse a DHgate wholesale/search HTML page (m.dhgate.com/wholesale/{kw}.html)
 * into normalised DHgate item rows ready for mapDhgateItem().
 * Combines Schema.org ItemList JSON-LD and #J_list DOM cards.
 *
 * @return array<int, array>
 */
function dhgateParseWholesaleHtml(string $html): array
{
    $byCode = [];

    // 1. Parse JSON-LD ItemList
    if (preg_match_all('#<script[^>]*type=["\']application/ld\+json["\'][^>]*>(.*?)</script>#is', $html, $lds)) {
        foreach ($lds[1] as $rawJson) {
            $decoded = json_decode(trim($rawJson), true);
            if (!is_array($decoded)) {
                continue;
            }
            $nodes = isset($decoded['@graph']) && is_array($decoded['@graph'])
                ? $decoded['@graph']
                : (isset($decoded[0]) ? $decoded : [$decoded]);
            foreach ($nodes as $node) {
                if (!is_array($node) || ($node['@type'] ?? '') !== 'ItemList' || empty($node['itemListElement']) || !is_array($node['itemListElement'])) {
                    continue;
                }
                foreach ($node['itemListElement'] as $el) {
                    if (!is_array($el)) {
                        continue;
                    }
                    $item = is_array($el['item'] ?? null) ? $el['item'] : $el;
                    $url = dhgateCanonicalProductUrl((string) ($el['url'] ?? $item['url'] ?? ''));
                    $code = dhgateExtractItemCode($url);
                    if ($code === '') {
                        continue;
                    }
                    $offers = is_array($item['offers'] ?? null) ? $item['offers'] : [];
                    $price = parseFeedPrice($offers['lowPrice'] ?? $offers['price'] ?? null);
                    $highPrice = parseFeedPrice($offers['highPrice'] ?? null);
                    $images = $item['image'] ?? [];
                    $imgUrl = '';
                    if (is_string($images)) {
                        $imgUrl = $images;
                    } elseif (is_array($images) && isset($images[0])) {
                        $imgUrl = is_array($images[0]) ? (string) ($images[0]['url'] ?? '') : (string) $images[0];
                    }
                    $rating = null;
                    if (isset($item['aggregateRating']['ratingValue']) && is_numeric($item['aggregateRating']['ratingValue'])) {
                        $rating = (float) $item['aggregateRating']['ratingValue'];
                    }
                    $byCode[$code] = [
                        'itemCode'          => $code,
                        'itemName'          => trim((string) ($item['name'] ?? '')),
                        'imgUrl'            => dhgateImageUrl($imgUrl),
                        'dhgateProductUrl'  => $url,
                        'dealMinBuyerPrice' => $price,
                        'dealMaxBuyerPrice' => $highPrice ?? $price,
                        'minBuyerPrice'     => $price,
                        'maxBuyerPrice'     => $highPrice ?? $price,
                        'rating'            => $rating,
                    ];
                }
            }
        }
    }

    // 2. Enrich / fallback via DOM cards inside #J_list
    if (class_exists('DOMDocument')) {
        $prev = libxml_use_internal_errors(true);
        $dom = new DOMDocument();
        $loaded = @$dom->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        if ($loaded) {
            $xp = new DOMXPath($dom);
            $cards = $xp->query('//section[@id="J_list"]//li[.//a[@itemcode or @href]]');
            if ($cards instanceof DOMNodeList) {
                foreach ($cards as $li) {
                    $linkNode = $xp->query('.//a[@itemcode or contains(@href, "/product/")]', $li)?->item(0);
                    if (!$linkNode instanceof DOMElement) {
                        continue;
                    }
                    $href = dhgateCanonicalProductUrl($linkNode->getAttribute('href'));
                    $code = trim($linkNode->getAttribute('itemcode'));
                    if ($code === '') {
                        $code = dhgateExtractItemCode($href);
                    }
                    if ($code === '') {
                        continue;
                    }

                    $row = $byCode[$code] ?? [
                        'itemCode'         => $code,
                        'dhgateProductUrl' => $href !== '' ? $href : null,
                    ];
                    if (empty($row['dhgateProductUrl']) && $href !== '') {
                        $row['dhgateProductUrl'] = $href;
                    }

                    if (empty($row['itemName'])) {
                        $titleNode = $xp->query('.//*[contains(@class, "list-name")]', $li)?->item(0);
                        if ($titleNode) {
                            $row['itemName'] = trim($titleNode->textContent);
                        }
                    }
                    if (empty($row['imgUrl'])) {
                        $imgNode = $xp->query('.//img[@src]', $li)?->item(0);
                        if ($imgNode instanceof DOMElement) {
                            $row['imgUrl'] = dhgateImageUrl($imgNode->getAttribute('src'));
                        }
                    }

                    $priceNode = $xp->query('.//*[contains(@class, "pro-new")]', $li)?->item(0);
                    if ($priceNode) {
                        [$minP, $maxP] = dhgateParsePriceRangeText($priceNode->textContent);
                        if ($minP !== null) {
                            $row['dealMinBuyerPrice'] = $row['dealMinBuyerPrice'] ?? $minP;
                            $row['dealMaxBuyerPrice'] = $row['dealMaxBuyerPrice'] ?? ($maxP ?? $minP);
                            if (empty($row['minBuyerPrice'])) {
                                $row['minBuyerPrice'] = $row['dealMinBuyerPrice'];
                                $row['maxBuyerPrice'] = $row['dealMaxBuyerPrice'];
                            }
                        }
                    }

                    $oldPriceNode = $xp->query('.//*[contains(@class, "pro-old") or self::del or self::s]', $li)?->item(0);
                    if ($oldPriceNode) {
                        [$oldMin, $oldMax] = dhgateParsePriceRangeText($oldPriceNode->textContent);
                        if ($oldMin !== null && (!isset($row['dealMinBuyerPrice']) || $oldMin > $row['dealMinBuyerPrice'])) {
                            $row['minBuyerPrice'] = $oldMin;
                            $row['maxBuyerPrice'] = $oldMax ?? $oldMin;
                        }
                    }

                    $ordersNode = $xp->query('.//*[contains(@class, "pro-orders")]', $li)?->item(0);
                    if ($ordersNode && preg_match('/([0-9,]+)/', $ordersNode->textContent, $om)) {
                        $row['confirmQty'] = (int) str_replace(',', '', $om[1]);
                    }

                    $scoreNode = $xp->query('.//*[contains(@class, "pro-score")]', $li)?->item(0);
                    if ($scoreNode && !isset($row['rating']) && preg_match('/([0-9](?:\.[0-9]+)?)/', $scoreNode->textContent, $rm)) {
                        $row['rating'] = (float) $rm[1];
                    }

                    $freeNode = $xp->query('.//*[contains(@class, "freeshipping")]', $li)?->item(0);
                    if ($freeNode) {
                        $row['isFreeShip'] = 0;
                    }

                    $cartNode = $xp->query('.//*[@data-supplierid]', $li)?->item(0);
                    if ($cartNode instanceof DOMElement) {
                        $sup = trim($cartNode->getAttribute('data-supplierid'));
                        if ($sup !== '') {
                            $row['supplierid'] = $sup;
                        }
                    }

                    $byCode[$code] = $row;
                }
            }
        }
    }

    return array_values($byCode);
}

/**
 * Parse a single DHgate product page HTML (m.dhgate.com/product/.../{itemCode}.html)
 * into one normalised DHgate item row ready for mapDhgateItem().
 */
function dhgateParseProductHtml(string $html, string $sourceUrl = ''): ?array
{
    $product = null;
    if (preg_match_all('#<script[^>]*type=["\']application/ld\+json["\'][^>]*>(.*?)</script>#is', $html, $lds)) {
        foreach ($lds[1] as $rawJson) {
            $decoded = json_decode(trim($rawJson), true);
            if (!is_array($decoded)) {
                continue;
            }
            $candidates = isset($decoded['@graph']) && is_array($decoded['@graph'])
                ? $decoded['@graph']
                : (isset($decoded[0]) ? $decoded : [$decoded]);
            foreach ($candidates as $node) {
                if (is_array($node) && ($node['@type'] ?? '') === 'Product') {
                    $product = $node;
                    break 2;
                }
            }
        }
    }
    if ($product === null) {
        return null;
    }

    $offers = is_array($product['offers'] ?? null) ? $product['offers'] : [];
    $canonicalUrl = dhgateCanonicalProductUrl((string) ($offers['url'] ?? $sourceUrl));
    $itemCode = dhgateExtractItemCode($canonicalUrl);
    if ($itemCode === '') {
        $itemCode = dhgateExtractItemCode($sourceUrl);
    }
    if ($itemCode === '' && !empty($product['sku'])) {
        $itemCode = trim((string) $product['sku']);
    }
    if ($itemCode === '') {
        return null;
    }

    $title = trim((string) ($product['name'] ?? ''));
    $title = preg_replace('/\s+online$/i', '', $title) ?? $title;

    $imgUrl = '';
    $images = $product['image'] ?? [];
    if (is_string($images)) {
        $imgUrl = $images;
    } elseif (is_array($images) && isset($images[0])) {
        $imgUrl = is_array($images[0]) ? (string) ($images[0]['url'] ?? '') : (string) $images[0];
    }

    $price = parseFeedPrice($offers['lowPrice'] ?? $offers['price'] ?? null);
    $highPrice = parseFeedPrice($offers['highPrice'] ?? null);

    $isFreeShip = null;
    if (!empty($offers['shippingDetails'][0]['shippingRate']['value'])
        || (isset($offers['shippingDetails'][0]['shippingRate']['value']) && (float) $offers['shippingDetails'][0]['shippingRate']['value'] == 0.0)) {
        $rate = $offers['shippingDetails'][0]['shippingRate']['value'] ?? null;
        if ($rate !== null && (float) $rate == 0.0) {
            $isFreeShip = 0;
        }
    }

    $brand = null;
    if (is_array($product['brand'] ?? null) && !empty($product['brand']['name'])) {
        $brand = trim((string) $product['brand']['name']);
    } elseif (is_string($product['brand'] ?? null)) {
        $brand = trim($product['brand']);
    }

    $rating = null;
    if (isset($product['aggregateRating']['ratingValue']) && is_numeric($product['aggregateRating']['ratingValue'])) {
        $rating = (float) $product['aggregateRating']['ratingValue'];
    }

    return [
        'itemCode'          => $itemCode,
        'itemName'          => $title,
        'imgUrl'            => dhgateImageUrl($imgUrl),
        'dhgateProductUrl'  => $canonicalUrl,
        'dealMinBuyerPrice' => $price,
        'dealMaxBuyerPrice' => $highPrice ?? $price,
        'minBuyerPrice'     => $price,
        'maxBuyerPrice'     => $highPrice ?? $price,
        'isFreeShip'        => $isFreeShip,
        'brand'             => $brand,
        'description'       => isset($product['description']) ? trim((string) $product['description']) : null,
        'rating'            => $rating,
    ];
}

/**
 * Scrape DHgate wholesale search results for one keyword.
 *
 * @return array<int, array>
 */
function dhgateScrapeKeyword(string $keyword, int $limit = 48): array
{
    $kw = trim(preg_replace('/\s+/', ' ', $keyword) ?? '');
    if ($kw === '') {
        return [];
    }
    $url = 'https://m.dhgate.com/wholesale/' . urlencode($kw) . '.html';
    $html = dhgateScrapeHttpGet($url);
    $rows = dhgateParseWholesaleHtml($html);
    return array_slice($rows, 0, max(1, $limit));
}

/**
 * Scrape a single DHgate product URL (pt.dhgate.com / www.dhgate.com / m.dhgate.com).
 * Automatically fetches via m.dhgate.com to avoid desktop Akamai blocks and
 * returns a row with canonical https://www.dhgate.com/product/... URL.
 */
function dhgateScrapeProductUrl(string $url): ?array
{
    $canonical = dhgateCanonicalProductUrl($url);
    $parts = parse_url($canonical);
    if (!is_array($parts) || empty($parts['path'])) {
        throw new RuntimeException("Invalid DHgate product URL: {$url}");
    }
    $mobileUrl = 'https://m.dhgate.com' . $parts['path'];
    $html = dhgateScrapeHttpGet($mobileUrl);
    return dhgateParseProductHtml($html, $canonical);
}

/**
 * Scrape across a list of keywords, deduplicating by itemCode, calling
 * $onRow(array $row) up to $maxRows products.
 *
 * @param string[] $keywords
 */
function fetchDhgateScrapedItems(array $keywords, int $maxRows, callable $onRow, int $delayMs = 500): int
{
    $seenCodes = [];
    $seenCount = 0;
    $keywords = array_values(array_filter(array_map('trim', $keywords), fn($k) => $k !== ''));

    foreach ($keywords as $idx => $kw) {
        if ($seenCount >= $maxRows) {
            break;
        }
        $rows = dhgateScrapeKeyword($kw, 48);
        foreach ($rows as $row) {
            $code = (string) ($row['itemCode'] ?? '');
            if ($code === '' || isset($seenCodes[$code])) {
                continue;
            }
            $seenCodes[$code] = true;
            $onRow($row);
            $seenCount++;
            if ($seenCount >= $maxRows) {
                break 2;
            }
        }
        if ($idx < count($keywords) - 1 && $delayMs > 0) {
            usleep($delayMs * 1000);
        }
    }

    return $seenCount;
}

/**
 * Default category seed keywords for balanced multi-category scraping.
 * Each category has a category hint (used when a scraped title lacks an
 * explicit keyword) and high-yield DHgate wholesale slugs.
 *
 * @return array<string, array{hint: string, seeds: string[]}>
 */
function dhgateCategorySeeds(): array
{
    return [
        'electronics' => [
            'hint'  => 'Electronics',
            'seeds' => ['earbuds', 'headphones', 'smartwatch', 'speaker', 'power bank', 'charger', 'camera', 'projector', 'drone', 'microphone', 'tablet', 'bluetooth', 'smart watch', 'earphones', 'watch', 'tv box', 'audio', 'radio', 'flashlight', 'cable'],
        ],
        'fashion-apparel' => [
            'hint'  => 'Fashion Apparel Clothing',
            'seeds' => ['dress', 'jacket', 'hoodie', 'sneakers', 't-shirt', 'jeans', 'shoes', 'sweater', 'coat', 'blouse', 'skirt', 'sportswear', 'shirt', 'pants', 'shorts', 'boots', 'sandals', 'swimsuit', 'leggings', 'suit'],
        ],
        'home-living' => [
            'hint'  => 'Home Decor Lighting Kitchen',
            'seeds' => ['desk lamp', 'led light', 'kitchen', 'bedding', 'curtain', 'pillow', 'blanket', 'storage', 'sofa cover', 'wall clock', 'candle', 'tablecloth', 'lamp', 'rug', 'towel', 'vase', 'mirror', 'chair', 'mug', 'cup'],
        ],
        'beauty-health' => [
            'hint'  => 'Beauty Skincare Makeup Perfume',
            'seeds' => ['skincare', 'makeup', 'perfume', 'hair dryer', 'serum', 'cream', 'lipstick', 'makeup brush', 'nail art', 'massage', 'wig', 'eyelash', 'shampoo', 'cologne', 'cosmetics', 'hair', 'brush', 'razor', 'toothbrush', 'lotion'],
        ],
        'computers-networking' => [
            'hint'  => 'Computers Networking Keyboard Mouse',
            'seeds' => ['keyboard', 'mouse', 'laptop', 'router', 'ssd', 'webcam', 'monitor', 'usb hub', 'mouse pad', 'graphics card', 'printer', 'laptop bag', 'gaming keyboard', 'gaming mouse', 'usb', 'adapter', 'hard drive', 'memory card', 'wifi', 'switch'],
        ],
        'toys-hobbies' => [
            'hint'  => 'Toys Hobbies Games Puzzle',
            'seeds' => ['toys', 'rc car', 'puzzle', 'plush', 'doll', 'action figure', 'board game', 'lego', 'model kit', 'fidget', 'kids toy', 'collectible', 'plush toy', 'rc', 'toy', 'game', 'cards', 'chess', 'balloon', 'robot'],
        ],
        'bags-jewelry' => [
            'hint'  => 'Bags Handbag Backpack Jewelry',
            'seeds' => ['handbag', 'backpack', 'wallet', 'necklace', 'ring', 'bracelet', 'earrings', 'tote bag', 'crossbody bag', 'clutch', 'watch band', 'pendant', 'bag', 'purse', 'jewelry', 'sunglasses', 'brooch', 'chain', 'luggage', 'belt'],
        ],
        'automotive' => [
            'hint'  => 'Automotive Car Accessories',
            'seeds' => ['dash cam', 'car charger', 'seat cover', 'car light', 'motorcycle', 'car mat', 'tire', 'car vacuum', 'car mount', 'obd2', 'car cover', 'helmet', 'car', 'auto', 'headlight', 'keychain', 'bumper', 'spoiler', 'wiper', 'brake'],
        ],
    ];
}

/**
 * Extract related wholesale search keywords from a DHgate wholesale HTML page.
 *
 * @return string[]
 */
function dhgateExtractRelatedKeywords(string $html): array
{
    if (!preg_match_all('#https?://(?:www|m)\.dhgate\.com/wholesale/([a-z0-9+_-]+)\.html#i', $html, $m)) {
        return [];
    }
    $out = [];
    foreach ($m[1] as $slug) {
        $kw = trim(urldecode(str_replace('+', ' ', $slug)));
        if ($kw !== '' && strlen($kw) <= 60 && !str_contains($kw, '/')) {
            $out[$kw] = $kw;
        }
    }
    return array_values($out);
}

/**
 * High-speed concurrent BFS scraper balanced evenly across all 8 categories.
 * Fetches pages in parallel with curl_multi, expands via DHgate's related
 * wholesale links (and product title 2-word bigrams if a queue gets low),
 * deduplicates by itemCode, and persists/rotates cursor state when $rotate=true.
 *
 * @param callable $onRow function(array $row, string $targetCategorySlug): bool (return true if accepted/imported)
 * @return array{fetched: int, pages: int, per_category: array<string, int>}
 */
function fetchDhgateBalancedConcurrent(
    int $totalTarget,
    callable $onRow,
    int $concurrency = 12,
    bool $rotate = false,
    ?array $onlyKeywords = null,
    ?callable $onProgress = null
): array {
    $seedsByCat = dhgateCategorySeeds();
    if ($onlyKeywords !== null && $onlyKeywords !== []) {
        // Distribute explicit keywords across categories or use them as seeds
        $custom = [];
        $catKeys = array_keys($seedsByCat);
        foreach ($onlyKeywords as $i => $kw) {
            $cat = $catKeys[$i % count($catKeys)];
            $custom[$cat]['hint'] = $seedsByCat[$cat]['hint'];
            $custom[$cat]['seeds'][] = $kw;
        }
        $seedsByCat = $custom;
    }

    $stateFile = __DIR__ . '/../logs/dhgate_scrape_state.json';
    $visitedKws = [];
    $seenCodes = [];
    if ($rotate && is_readable($stateFile)) {
        $st = json_decode((string) file_get_contents($stateFile), true);
        if (is_array($st)) {
            $visitedKws = array_flip(array_slice((array) ($st['visited_keywords'] ?? []), -3000));
            $seenCodes = array_flip(array_slice((array) ($st['seen_codes'] ?? []), -60000));
        }
    }

    $queues = [];
    $catTargets = [];
    $catCounts = [];
    $numCats = max(1, count($seedsByCat));
    $basePerCat = intdiv($totalTarget, $numCats);
    $remainder = $totalTarget % $numCats;
    $idx = 0;

    foreach ($seedsByCat as $cat => $cfg) {
        $list = $cfg['seeds'];
        if ($rotate) {
            shuffle($list);
        }
        $queues[$cat] = $list;
        $catCounts[$cat] = 0;
        $catTargets[$cat] = $basePerCat + ($idx < $remainder ? 1 : 0);
        $idx++;
    }

    $totalAccepted = 0;
    $pagesFetched = 0;
    $maxPages = max(50, (int) ceil($totalTarget / 10));
    $concurrency = max(1, min(20, $concurrency));
    $stalledRounds = 0;

    while ($totalAccepted < $totalTarget && $pagesFetched < $maxPages && $stalledRounds < 20) {
        $batch = []; // [cat => string, kw => string, url => string]
        // Pick up to $concurrency pending (cat, kw) pairs in round-robin from categories below target
        $catOrder = array_keys($queues);
        if ($rotate) {
            shuffle($catOrder);
        }
        $madeProgressInPick = true;
        while (count($batch) < $concurrency && $madeProgressInPick) {
            $madeProgressInPick = false;
            foreach ($catOrder as $cat) {
                if (count($batch) >= $concurrency) {
                    break;
                }
                if ($catCounts[$cat] >= $catTargets[$cat]) {
                    continue;
                }
                while (!empty($queues[$cat])) {
                    $kw = array_shift($queues[$cat]);
                    $kwNorm = mb_strtolower(trim($kw), 'UTF-8');
                    if ($kwNorm === '' || isset($visitedKws[$kwNorm])) {
                        continue;
                    }
                    $visitedKws[$kwNorm] = true;
                    $batch[] = [
                        'cat' => $cat,
                        'kw'  => $kw,
                        'url' => 'https://m.dhgate.com/wholesale/' . urlencode($kw) . '.html',
                    ];
                    $madeProgressInPick = true;
                    break;
                }
            }
        }

        if ($batch === []) {
            $stalledRounds++;
            // Reset visited keywords if rotating and exhausted
            if ($rotate && $visitedKws !== []) {
                $visitedKws = [];
                foreach ($seedsByCat as $cat => $cfg) {
                    $queues[$cat] = $cfg['seeds'];
                }
                continue;
            }
            break;
        }

        $mh = curl_multi_init();
        $handles = [];
        foreach ($batch as $i => $job) {
            $ch = curl_init($job['url']);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS      => 4,
                CURLOPT_TIMEOUT        => 12,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_HTTP_VERSION   => CURL_HTTP_VERSION_2_0,
                CURLOPT_ENCODING       => '',
                CURLOPT_HTTPHEADER     => [
                    'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
                    'Accept-Language: en-US,en;q=0.9',
                ],
                CURLOPT_USERAGENT      => 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1',
            ]);
            curl_multi_add_handle($mh, $ch);
            $handles[$i] = $ch;
        }

        do {
            $status = curl_multi_exec($mh, $active);
            if ($active) {
                curl_multi_select($mh, 0.4);
            }
        } while ($active && $status === CURLM_OK);

        $acceptedThisBatch = 0;
        foreach ($handles as $i => $ch) {
            $cat = $batch[$i]['cat'];
            $hint = $seedsByCat[$cat]['hint'];
            $html = (string) curl_multi_getcontent($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
            $pagesFetched++;

            if ($code !== 200 || $html === '' || str_contains($html, 'errors.edgesuite.net')) {
                continue;
            }

            // Enqueue verified DHgate related wholesale keywords at the front/middle
            $related = dhgateExtractRelatedKeywords($html);
            foreach ($related as $relKw) {
                $norm = mb_strtolower($relKw, 'UTF-8');
                if (!isset($visitedKws[$norm]) && count($queues[$cat]) < 3500) {
                    $queues[$cat][] = $relKw;
                }
            }

            $rows = dhgateParseWholesaleHtml($html);
            foreach ($rows as $row) {
                if ($totalAccepted >= $totalTarget || $catCounts[$cat] >= $catTargets[$cat]) {
                    break;
                }
                $itemCode = (string) ($row['itemCode'] ?? '');
                if ($itemCode === '' || isset($seenCodes[$itemCode])) {
                    continue;
                }
                $seenCodes[$itemCode] = true;
                if (empty($row['category'])) {
                    $row['category'] = $hint;
                }
                // Only add title-derived keywords when related queue is very low
                if (count($queues[$cat]) < 15 && !empty($row['itemName'])) {
                    $words = preg_split('/\s+/', preg_replace('/[^a-zA-Z0-9\s]/', ' ', (string) $row['itemName']) ?? '') ?: [];
                    $words = array_values(array_filter($words, fn($w) => strlen($w) >= 4));
                    if (count($words) >= 2) {
                        $bigram = strtolower($words[0] . ' ' . $words[1]);
                        if (!isset($visitedKws[$bigram])) {
                            $queues[$cat][] = $bigram;
                        }
                    }
                }

                $mappedSlug = $onRow($row, $cat);
                if ($mappedSlug === true) {
                    $mappedSlug = $cat;
                }
                if (is_string($mappedSlug) && $mappedSlug !== '') {
                    $catCounts[$mappedSlug] = ($catCounts[$mappedSlug] ?? 0) + 1;
                    $totalAccepted++;
                    $acceptedThisBatch++;
                }
            }
        }
        curl_multi_close($mh);

        if ($acceptedThisBatch === 0) {
            $stalledRounds++;
        } else {
            $stalledRounds = 0;
        }

        if ($onProgress !== null) {
            $onProgress($totalAccepted, $pagesFetched, $catCounts);
        }
    }

    if ($rotate || $totalTarget >= 1000) {
        $dir = dirname($stateFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        @file_put_contents($stateFile, json_encode([
            'updated_at'       => date('c'),
            'visited_keywords' => array_slice(array_keys($visitedKws), -4000),
            'seen_codes'       => array_slice(array_keys($seenCodes), -60000),
        ]), LOCK_EX);
    }

    return [
        'fetched'      => $totalAccepted,
        'pages'        => $pagesFetched,
        'per_category' => $catCounts,
    ];
}
