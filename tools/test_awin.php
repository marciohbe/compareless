<?php
/**
 * MrHub Compara — tools/test_awin.php
 * Test the Awin JSONL parser WITHOUT Awin credentials and WITHOUT
 * a database. Parses tools/sample_feed.jsonl (DEMO data — 5
 * DHgate-style products, en_SG) through the same mapFeedRow()
 * used by cron/sync_awin.php, and prints what would be imported
 * and what would be rejected (and why).
 *
 * USAGE (CLI, recommended):
 *   php tools/test_awin.php
 *   php tools/test_awin.php --file=tools/sample_feed.jsonl
 *   php tools/test_awin.php --file=/path/to/real-feed.jsonl --limit=10
 *
 * USAGE (web, test only — token required):
 *   https://mrhubcompara.com/tools/test_awin.php?token=YOUR_TOKEN
 *
 * Output: human-readable summary + JSON block.
 * Writes NOTHING to the database.
 */
declare(strict_types=1);

$isCli = PHP_SAPI === 'cli';
if ($isCli) {
    $opts = getopt('', ['token:', 'file::', 'limit::']);
    $token = $opts['token'] ?? '';
    $file = $opts['file'] ?? __DIR__ . '/sample_feed.jsonl';
    $limit = max(1, (int) ($opts['limit'] ?? 100));
} else {
    $token = $_GET['token'] ?? '';
    $file = (string) ($_GET['file'] ?? __DIR__ . '/sample_feed.jsonl');
    $limit = max(1, min(100, (int) ($_GET['limit'] ?? 100)));
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/awin_api.php';

// Web access requires the cron token; CLI is trusted (server shell).
if (!$isCli && !hash_equals((string) CRON_TOKEN, (string) $token)) {
    http_response_code(403);
    echo "Invalid token. Use ?token=YOUR_TOKEN\n";
    exit(1);
}
if (!is_readable($file)) {
    echo "Feed file not readable: {$file}\n";
    exit(1);
}

// Fake category map (slugs only) — no DB needed for this test.
$categoryIds = [
    'electronics' => 1, 'fashion-apparel' => 2, 'home-living' => 3,
    'beauty-health' => 4, 'computers-networking' => 5, 'toys-hobbies' => 6,
    'bags-jewelry' => 7, 'automotive' => 8,
];
$partner = AWIN_PARTNERS[0]; // DHgate 90689 — the allowlist seed

$imported = [];
$rejected = [];
$lines = 0;

$fh = fopen($file, 'rb');
if ($fh === false) {
    echo "Could not open feed file: {$file}\n";
    exit(1);
}
while (($line = fgets($fh)) !== false && count($imported) + count($rejected) < $limit) {
    $lines++;
    $row = parseAwinFeedLine($line);
    if ($row === null) {
        continue;
    }
    $mapped = mapFeedRow($row, $partner, $categoryIds);
    if ($mapped['ok']) {
        $imported[] = $mapped['product'];
    } else {
        $rejected[] = ['id' => $row['id'] ?? '?', 'title' => $row['title'] ?? '', 'reason' => $mapped['reason']];
    }
}
fclose($fh);

$out = [
    'ok' => true,
    'file' => basename($file),
    'demo_data' => true,
    'partner' => $partner['name'] . ' (' . $partner['advertiser_id'] . ')',
    'lines_read' => $lines,
    'would_import' => count($imported),
    'rejected' => $rejected,
    'products' => $imported,
    'rules' => [
        'max_discount_pct' => MAX_DISCOUNT_PCT,
        'allowlist' => array_map(fn($p) => (int) $p['advertiser_id'], AWIN_PARTNERS),
        'note' => 'Discounts above ' . MAX_DISCOUNT_PCT . '% are rejected as unrealistic (MaxPet audit finding).',
    ],
];

if ($isCli) {
    echo "MrHub Compara — Awin feed parser test (DEMO data, no DB, no credentials)\n";
    echo "File: {$file}\n";
    echo "Partner: {$partner['name']} ({$partner['advertiser_id']})\n";
    echo "Lines read: {$lines} | Would import: " . count($imported) . " | Rejected: " . count($rejected) . "\n\n";
    foreach ($imported as $p) {
        echo "  OK  [{$p['category_slug']}] {$p['title']}\n";
        echo "      " . formatPriceUSD($p['price_usd'])
            . ($p['original_price_usd'] ? '  (was ' . formatPriceUSD($p['original_price_usd']) . ', -' . $p['discount_pct'] . '%)' : '')
            . "  brand: " . ($p['brand'] ?? '-') . "\n";
        echo "      link: {$p['affiliate_link']}\n";
    }
    foreach ($rejected as $r) {
        echo "  SKIP [{$r['id']}] {$r['title']} — {$r['reason']}\n";
    }
    echo "\nJSON:\n";
} else {
    header('Content-Type: application/json; charset=UTF-8');
}
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";
