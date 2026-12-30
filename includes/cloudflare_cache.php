<?php
/**
 * MrHub Compara — includes/cloudflare_cache.php
 * Selective Cloudflare Cache Purge client (NEVER uses purge_everything).
 * Reads credentials strictly from .env; never logs or exposes tokens.
 */
declare(strict_types=1);

/**
 * Purge specific public URLs from Cloudflare edge cache in chunks of 30
 * (Cloudflare Free plan API limit per request).
 *
 * @param string[] $urls Absolute URLs under the configured zone.
 * @return array{ok: bool, attempted: int, purged_batches: int, failed_batches: int, skipped?: string}
 */
function cfPurgeUrls(array $urls): array
{
    $token = function_exists('envVal') ? trim((string) envVal('TOKEN_API_CLOUDFLARE', '')) : trim((string) (getenv('TOKEN_API_CLOUDFLARE') ?: ''));
    $zoneId = function_exists('envVal') ? trim((string) envVal('CF_ZONE_ID', '')) : trim((string) (getenv('CF_ZONE_ID') ?: ''));
    if ($zoneId === '') {
        // Default zone for mrhubcompara.com (public zone identifier, not a secret)
        $zoneId = '1fb8c86776d7a483985bb9101dfa765a';
    }
    if ($token === '') {
        return ['ok' => false, 'attempted' => 0, 'purged_batches' => 0, 'failed_batches' => 0, 'skipped' => 'missing_token'];
    }

    $allowedHost = strtolower((string) (parse_url(defined('SITE_URL') ? SITE_URL : 'https://finds.mrhubcompara.com', PHP_URL_HOST) ?: 'finds.mrhubcompara.com'));
    $clean = [];
    foreach ($urls as $u) {
        $u = trim((string) $u);
        if ($u === '' || filter_var($u, FILTER_VALIDATE_URL) === false) {
            continue;
        }
        $h = strtolower((string) parse_url($u, PHP_URL_HOST));
        // Scope strictly to this subdomain — never touch other subdomains!
        if ($h !== $allowedHost) {
            continue;
        }
        $clean[$u] = $u;
    }

    if ($clean === []) {
        return ['ok' => true, 'attempted' => 0, 'purged_batches' => 0, 'failed_batches' => 0];
    }

    // Cap single invocation to 120 URLs (4 batches) to respect API rate limits on bulk imports.
    $targets = array_slice(array_values($clean), 0, 120);
    $chunks = array_chunk($targets, 30);
    $endpoint = "https://api.cloudflare.com/client/v4/zones/{$zoneId}/purge_cache";
    $okBatches = 0;
    $failBatches = 0;

    foreach ($chunks as $chunk) {
        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_TIMEOUT        => 5,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $token,
                'Content-Type: application/json',
            ],
            CURLOPT_POSTFIELDS     => json_encode(['files' => $chunk], JSON_UNESCAPED_SLASHES),
        ]);
        $raw = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if ($code >= 200 && $code < 300 && is_array($decoded) && !empty($decoded['success'])) {
            $okBatches++;
        } else {
            $failBatches++;
        }
    }

    return [
        'ok'             => $failBatches === 0,
        'attempted'      => count($targets),
        'purged_batches' => $okBatches,
        'failed_batches' => $failBatches,
    ];
}
