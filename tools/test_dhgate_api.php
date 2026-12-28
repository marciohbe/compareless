<?php
/**
 * MrHub Compara — tools/test_dhgate_api.php
 * Live verification & diagnostics for the DHgate Open Platform API
 * (S2S / OAuth 2.0 / DOP router) and storefront scraping reachability.
 *
 * USAGE (CLI):
 *   php tools/test_dhgate_api.php
 *   php tools/test_dhgate_api.php --live   (also calls dh.dropshipping.item.list if credentials are set)
 *
 * USAGE (web — token required):
 *   https://mrhubcompara.com/tools/test_dhgate_api.php?token=YOUR_TOKEN
 */
declare(strict_types=1);

$isCli = PHP_SAPI === 'cli';
$opts = $isCli ? getopt('', ['token::', 'live', 'keywords::']) : [];
$token = $isCli ? ($opts['token'] ?? '') : ($_GET['token'] ?? '');
$runLive = $isCli ? isset($opts['live']) : isset($_GET['live']);
$keywords = $isCli ? (string) ($opts['keywords'] ?? '') : (string) ($_GET['keywords'] ?? '');

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/dhgate_api.php';

if (!$isCli && !hash_equals((string) CRON_TOKEN, (string) $token)) {
    http_response_code(403);
    echo "Invalid token. Use ?token=YOUR_TOKEN\n";
    exit(1);
}

echo "MrHub Compara — DHgate API & Connectivity Check\n\n";

echo "1. Configuration (.env / config/config.php):\n";
echo "   - DHGATE_API_BASE_URL: " . DHGATE_API_BASE_URL . "\n";
echo "   - DHGATE_TOKEN_URL:    " . DHGATE_TOKEN_URL . "\n";
echo "   - DHGATE_METHOD:       " . DHGATE_ITEM_LIST_METHOD . " (v" . DHGATE_ITEM_LIST_VERSION . ")\n";
echo "   - Credentials ready:   " . (dhgateCredentialsConfigured() ? 'YES' : 'NO (placeholders — fill .env or config/config.php)') . "\n";
echo "   - Affiliate ID set:    " . (DHGATE_AFFILIATE_ID !== '' && DHGATE_AFFILIATE_ID !== 'YOUR_DHGATE_AFFILIATE_ID_HERE' ? 'YES' : 'NO') . "\n";
echo "   - Link template set:   " . (DHGATE_LINK_TEMPLATE !== '' ? 'YES' : 'NO (using ?' . DHGATE_TRACKING_PARAM . '=...)') . "\n\n";

echo "2. Live Endpoint Probes:\n";
$probes = dhgateProbeConnectivity();
foreach ($probes as $key => $info) {
    $status = $info['reachable'] ? 'OK     ' : 'BLOCKED';
    echo "   [{$status}] {$key} ({$info['url']}) -> {$info['detail']}\n";
}
echo "\n";

if (!$probes['dop_router']['reachable'] || !$probes['oauth_token']['reachable']) {
    echo "ERROR: DHgate API endpoints are not reachable from this host.\n";
    exit(1);
}

echo "3. Sample S2S / Affiliate Link Output:\n";
$sampleUrl = 'https://www.dhgate.com/product/wireless-earbuds/100000001.html';
$sampleLink = buildDhgateAffiliateLink(['itemCode' => '100000001'], $sampleUrl);
echo "   Product URL:    {$sampleUrl}\n";
echo "   Affiliate Link: {$sampleLink}\n\n";

if ($runLive) {
    echo "4. Live Authenticated API Test:\n";
    if (!dhgateCredentialsConfigured()) {
        echo "   SKIPPED — DHGATE_APP_KEY / DHGATE_APP_SECRET / DHGATE_REFRESH_TOKEN not configured.\n";
        echo "   Authorize URL (open in browser after setting App Key):\n   " . dhgateOAuthAuthorizeUrl() . "\n";
        exit(0);
    }
    try {
        $kw = $keywords !== '' ? $keywords : (string) DHGATE_SEARCH_KEYWORDS;
        $rows = [];
        $seen = fetchDhgateItems($kw, (string) DHGATE_DISP_CATEGORY_ID, 3, function (array $r) use (&$rows): void {
            $rows[] = $r;
        });
        echo "   SUCCESS — fetched {$seen} live row(s) from " . DHGATE_ITEM_LIST_METHOD . ".\n";
        if ($rows !== []) {
            $first = $rows[0];
            echo "   First itemCode: " . ($first['itemCode'] ?? '?') . " | " . ($first['itemName'] ?? '?') . "\n";
        }
    } catch (Throwable $e) {
        echo "   FAILED — " . $e->getMessage() . "\n";
        exit(1);
    }
} else {
    echo "4. Authenticated API test skipped (pass --live to test OAuth + item list when credentials are filled).\n";
}

echo "\nConnectivity & configuration verification complete.\n";
