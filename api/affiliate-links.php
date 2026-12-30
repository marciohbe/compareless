<?php
/**
 * MrHub Compara — api/affiliate-links.php
 * Authenticated ingestion API for verified DHgate affiliate links.
 *
 * Routes (via .htaccess):
 *   POST /api/affiliate-links/upload   (multipart/form-data, field "file", optional "rebuild_sitemap=1")
 *        -> Saves file to storage/affiliate_inbox/, queues job, returns HTTP 202 JSON.
 *   GET  /api/affiliate-links/status   (optional ?job_id=<uuid>)
 *        -> Returns job status & counters (or latest 20 jobs + verified totals).
 *
 * Auth (fail-closed):
 *   Authorization: Bearer <CRON_SECRET_TOKEN>
 *   or X-API-Key: <CRON_SECRET_TOKEN>
 */
declare(strict_types=1);

header('Content-Type: application/json; charset=UTF-8');
header('X-Content-Type-Options: nosniff');

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/tracking_protection.php';
require_once __DIR__ . '/../includes/affiliate_links.php';

emitPrivateNoCacheHeaders();

function apiJson(int $code, array $payload): void
{
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function readBearerOrApiKey(): string
{
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if ($auth === '' && function_exists('getallheaders')) {
        $headers = getallheaders();
        foreach ($headers as $k => $v) {
            if (strtolower((string) $k) === 'authorization') {
                $auth = (string) $v;
                break;
            }
        }
    }
    if (preg_match('/^Bearer\s+(.+)$/i', trim($auth), $m)) {
        return trim($m[1]);
    }
    $apiKey = trim((string) ($_SERVER['HTTP_X_API_KEY'] ?? ''));
    if ($apiKey !== '') {
        return $apiKey;
    }
    return '';
}

// Fail-closed auth check
$expectedToken = defined('CRON_TOKEN') ? trim((string) CRON_TOKEN) : '';
if ($expectedToken === '' || $expectedToken === 'REPLACE_WITH_A_LONG_RANDOM_TOKEN' || strlen($expectedToken) < 16) {
    apiJson(503, ['ok' => false, 'error' => 'API token is not configured on the server.']);
}
$providedToken = readBearerOrApiKey();
if ($providedToken === '' || !hash_equals($expectedToken, $providedToken)) {
    apiJson(401, ['ok' => false, 'error' => 'Unauthorized. Provide Authorization: Bearer <token> or X-API-Key header.']);
}

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$action = strtolower(trim((string) ($_GET['action'] ?? '')));
if ($action === '') {
    $path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?: '';
    if (str_ends_with($path, '/upload')) {
        $action = 'upload';
    } elseif (str_ends_with($path, '/status')) {
        $action = 'status';
    }
}

$root = dirname(__DIR__);

try {
    $pdo = getPDO();
} catch (Throwable $e) {
    apiJson(500, ['ok' => false, 'error' => 'Database unavailable.']);
}

// ------------------------------------------------------------
// POST /api/affiliate-links/upload
// ------------------------------------------------------------
if ($action === 'upload') {
    if ($method !== 'POST') {
        apiJson(405, ['ok' => false, 'error' => 'Method not allowed. Use POST.']);
    }
    if (!isset($_FILES['file']) || !is_array($_FILES['file'])) {
        apiJson(400, ['ok' => false, 'error' => 'Missing multipart file field "file".']);
    }

    $upload = $_FILES['file'];
    $errCode = (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($errCode !== UPLOAD_ERR_OK) {
        apiJson(400, ['ok' => false, 'error' => 'File upload failed.', 'upload_error_code' => $errCode]);
    }

    $tmpPath = (string) ($upload['tmp_name'] ?? '');
    $origName = (string) ($upload['name'] ?? 'upload.csv');
    $size = (int) ($upload['size'] ?? 0);
    if ($size <= 0 || $size > 32 * 1024 * 1024) {
        apiJson(400, ['ok' => false, 'error' => 'File size must be between 1 byte and 32 MB.']);
    }
    if (!is_uploaded_file($tmpPath)) {
        apiJson(400, ['ok' => false, 'error' => 'Invalid uploaded file.']);
    }

    // Detect format quickly from magic bytes (handles DHgate .xls saved as .csv)
    $head = (string) file_get_contents($tmpPath, false, null, 0, 16);
    if (strlen($head) >= 8 && substr($head, 0, 8) === "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1") {
        $detectedFormat = 'xls_biff8';
        $safeExt = 'xls';
    } elseif (strlen($head) >= 4 && substr($head, 0, 4) === "PK\x03\x04") {
        apiJson(415, ['ok' => false, 'error' => 'XLSX (ZIP) format is not supported yet. Upload the original DHgate .xls file or a UTF-8 CSV.']);
    } else {
        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        if (!in_array($ext, ['csv', 'tsv', 'txt', 'xls'], true)) {
            apiJson(415, ['ok' => false, 'error' => 'Unsupported file extension. Allowed: .csv, .xls, .tsv, .txt.']);
        }
        $detectedFormat = 'csv';
        $safeExt = 'csv';
    }

    $dirs = ensureAffiliateStorageDirs($root);
    $storedFilename = gmdate('Ymd-His') . '-' . bin2hex(random_bytes(6)) . '.' . $safeExt;
    $storedPath = $dirs['inbox'] . '/' . $storedFilename;

    if (!move_uploaded_file($tmpPath, $storedPath)) {
        apiJson(500, ['ok' => false, 'error' => 'Failed to persist uploaded file.']);
    }
    @chmod($storedPath, 0640);

    $rebuildSitemap = in_array(strtolower((string) ($_POST['rebuild_sitemap'] ?? $_GET['rebuild_sitemap'] ?? '0')), ['1', 'true', 'yes'], true);
    $jobId = enqueueAffiliateLinkJob($pdo, $storedPath, $storedFilename, $origName, $rebuildSitemap, $detectedFormat);

    apiJson(202, [
        'ok'              => true,
        'status'          => 'queued',
        'job_id'          => $jobId,
        'detected_format' => $detectedFormat,
        'file_size'       => $size,
        'rebuild_sitemap' => $rebuildSitemap,
        'status_url'      => rtrim(SITE_URL, '/') . '/api/affiliate-links/status?job_id=' . rawurlencode($jobId),
        'message'         => 'File accepted and queued for background processing.',
    ]);
}

// ------------------------------------------------------------
// GET /api/affiliate-links/status
// ------------------------------------------------------------
if ($action === 'status') {
    if ($method !== 'GET') {
        apiJson(405, ['ok' => false, 'error' => 'Method not allowed. Use GET.']);
    }

    $jobId = trim((string) ($_GET['job_id'] ?? ''));
    if ($jobId !== '') {
        if (!preg_match('/^[a-f0-9-]{36}$/i', $jobId)) {
            apiJson(400, ['ok' => false, 'error' => 'Invalid job_id format.']);
        }
        $st = $pdo->prepare("
            SELECT job_id, status, filename, original_filename, detected_format, file_size,
                   rebuild_sitemap, total_rows, valid_rows, matched_urls, new_verified,
                   updated_products, duplicates_skipped, missing_urls, price_updated,
                   image_updated, error_count, unmatched_sample, error_message,
                   created_at, started_at, finished_at
            FROM affiliate_link_jobs
            WHERE job_id = ?
            LIMIT 1
        ");
        $st->execute([$jobId]);
        $job = $st->fetch(PDO::FETCH_ASSOC);
        if (!$job) {
            apiJson(404, ['ok' => false, 'error' => 'Job not found.']);
        }
        if (isset($job['unmatched_sample']) && is_string($job['unmatched_sample'])) {
            $job['unmatched_sample'] = json_decode($job['unmatched_sample'], true) ?: [];
        }
        $totalVerified = (int) $pdo->query("SELECT COUNT(*) FROM affiliate_verified_products")->fetchColumn();
        apiJson(200, ['ok' => true, 'job' => $job, 'total_verified_products' => $totalVerified]);
    }

    $recent = $pdo->query("
        SELECT job_id, status, original_filename, detected_format, file_size,
               total_rows, valid_rows, matched_urls, new_verified, updated_products,
               duplicates_skipped, missing_urls, price_updated, error_count,
               error_message, created_at, started_at, finished_at
        FROM affiliate_link_jobs
        ORDER BY id DESC
        LIMIT 20
    ")->fetchAll(PDO::FETCH_ASSOC);
    $totalVerified = (int) $pdo->query("SELECT COUNT(*) FROM affiliate_verified_products")->fetchColumn();
    $queuedCount = (int) $pdo->query("SELECT COUNT(*) FROM affiliate_link_jobs WHERE status = 'queued'")->fetchColumn();

    apiJson(200, [
        'ok'                      => true,
        'total_verified_products' => $totalVerified,
        'queued_jobs'             => $queuedCount,
        'recent_jobs'             => $recent,
    ]);
}

apiJson(404, ['ok' => false, 'error' => 'Unknown endpoint. Use /api/affiliate-links/upload or /api/affiliate-links/status.']);
