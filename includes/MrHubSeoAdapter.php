<?php
declare(strict_types=1);

/**
 * Adaptador standalone MRHUB SEO & GEO para sites PHP/PDO.
 * - Pageviews públicos: apenas leitura local read-only em `product_seo` (zero HTTP, zero DDL).
 * - CRONs: schema idempotente, fingerprint semântico SHA-256, envio em lotes de 100 e sync incremental.
 * - SEO limpo: zero lista visível de palavras-chave no anúncio e zero <meta name="keywords">.
 */
final class MrHubSeoAdapter
{
    public static function loadEnv(string $envPath): array
    {
        $vars = [];
        if (!is_file($envPath)) {
            return $vars;
        }
        $lines = @file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                continue;
            }
            [$k, $v] = explode('=', $line, 2);
            $k = trim($k);
            $v = trim($v);
            if (strlen($v) >= 2 && (($v[0] === '"' && substr($v, -1) === '"') || ($v[0] === "'" && substr($v, -1) === "'"))) {
                $v = substr($v, 1, -1);
            }
            $vars[$k] = $v;
            if (!array_key_exists($k, $_ENV)) {
                $_ENV[$k] = $v;
            }
        }
        return $vars;
    }

    public static function configFromEnv(string $rootDir): array
    {
        $env = self::loadEnv(rtrim($rootDir, '/\\') . '/.env');
        $enabledRaw = strtolower((string) ($env['MRHUB_SEO_ENABLED'] ?? $_ENV['MRHUB_SEO_ENABLED'] ?? getenv('MRHUB_SEO_ENABLED') ?: 'true'));
        return [
            'enabled' => in_array($enabledRaw, ['1', 'true', 'yes', 'on'], true),
            'api_url' => rtrim((string) ($env['MRHUB_SEO_API_URL'] ?? $_ENV['MRHUB_SEO_API_URL'] ?? getenv('MRHUB_SEO_API_URL') ?: 'https://seo.mrhuboficial.com.br/api/v1'), '/'),
            'api_key' => trim((string) ($env['MRHUB_SEO_API_KEY'] ?? $_ENV['MRHUB_SEO_API_KEY'] ?? getenv('MRHUB_SEO_API_KEY') ?: '')),
            'batch_size' => min(100, max(1, (int) ($env['MRHUB_SEO_BATCH_SIZE'] ?? $_ENV['MRHUB_SEO_BATCH_SIZE'] ?? 100))),
            'app_url' => rtrim((string) ($env['APP_URL'] ?? $env['SITE_URL'] ?? $_ENV['APP_URL'] ?? ''), '/'),
        ];
    }

    public static function ensureSchema(PDO $pdo): void
    {
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS product_seo (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    product_id VARCHAR(191) NOT NULL UNIQUE,
                    external_id VARCHAR(120) NULL,
                    primary_keyword VARCHAR(500) NULL,
                    secondary_keywords TEXT NULL,
                    long_tail_keywords TEXT NULL,
                    editorial_keywords TEXT NULL,
                    seo_title VARCHAR(255) NULL,
                    meta_description VARCHAR(500) NULL,
                    seo_h1 VARCHAR(255) NULL,
                    optimized_description TEXT NULL,
                    content_sections TEXT NULL,
                    faq TEXT NULL,
                    schema_json_ld TEXT NULL,
                    image_alt VARCHAR(255) NULL,
                    internal_links TEXT NULL,
                    keyword_cluster_id VARCHAR(64) NULL,
                    opportunity_score DECIMAL(6,2) NULL,
                    geo_score DECIMAL(6,2) NULL,
                    processing_level INT NOT NULL DEFAULT 1,
                    seo_hash CHAR(64) NULL,
                    seo_status VARCHAR(30) NOT NULL DEFAULT 'pending',
                    seo_job_id CHAR(36) NULL,
                    content_version INT NOT NULL DEFAULT 1,
                    publication_status VARCHAR(30) NOT NULL DEFAULT 'draft',
                    generated_at DATETIME NULL,
                    synced_at DATETIME NULL,
                    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                );
            ");
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS product_seo_versions (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    product_id VARCHAR(191) NOT NULL,
                    content_version INT NOT NULL,
                    seo_title VARCHAR(255) NULL,
                    meta_description VARCHAR(500) NULL,
                    seo_h1 VARCHAR(255) NULL,
                    optimized_description TEXT NULL,
                    faq TEXT NULL,
                    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                );
            ");
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS seo_sync_state (
                    cursor_key VARCHAR(64) NOT NULL PRIMARY KEY,
                    cursor_value VARCHAR(191) NOT NULL DEFAULT '0',
                    last_synced_at DATETIME NULL,
                    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                );
            ");
            return;
        }

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `product_seo` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `product_id` VARCHAR(191) NOT NULL,
                `external_id` VARCHAR(120) NULL,
                `primary_keyword` VARCHAR(500) NULL,
                `secondary_keywords` JSON NULL,
                `long_tail_keywords` JSON NULL,
                `editorial_keywords` JSON NULL,
                `seo_title` VARCHAR(255) NULL,
                `meta_description` VARCHAR(500) NULL,
                `seo_h1` VARCHAR(255) NULL,
                `optimized_description` MEDIUMTEXT NULL,
                `content_sections` JSON NULL,
                `faq` JSON NULL,
                `schema_json_ld` JSON NULL,
                `image_alt` VARCHAR(255) NULL,
                `internal_links` JSON NULL,
                `keyword_cluster_id` VARCHAR(64) NULL,
                `opportunity_score` DECIMAL(6,2) NULL,
                `geo_score` DECIMAL(6,2) NULL,
                `processing_level` TINYINT NOT NULL DEFAULT 1,
                `seo_hash` CHAR(64) NULL,
                `seo_status` VARCHAR(30) NOT NULL DEFAULT 'pending',
                `seo_job_id` CHAR(36) NULL,
                `content_version` INT NOT NULL DEFAULT 1,
                `publication_status` VARCHAR(30) NOT NULL DEFAULT 'draft',
                `generated_at` DATETIME NULL,
                `synced_at` DATETIME NULL,
                `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_product_seo_product` (`product_id`),
                KEY `idx_product_seo_external` (`external_id`),
                KEY `idx_product_seo_status` (`seo_status`, `publication_status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `product_seo_versions` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `product_id` VARCHAR(191) NOT NULL,
                `content_version` INT NOT NULL,
                `seo_title` VARCHAR(255) NULL,
                `meta_description` VARCHAR(500) NULL,
                `seo_h1` VARCHAR(255) NULL,
                `optimized_description` MEDIUMTEXT NULL,
                `faq` JSON NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `idx_psv_prod` (`product_id`, `content_version`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `seo_sync_state` (
                `cursor_key` VARCHAR(64) NOT NULL,
                `cursor_value` VARCHAR(191) NOT NULL DEFAULT '0',
                `last_synced_at` DATETIME NULL,
                `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`cursor_key`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");

        // Garante colunas extras caso a tabela product_seo já existisse em versão anterior
        foreach ([
            'external_id' => 'VARCHAR(120) NULL AFTER `product_id`',
            'editorial_keywords' => 'JSON NULL AFTER `long_tail_keywords`',
            'schema_json_ld' => 'JSON NULL AFTER `faq`',
        ] as $col => $ddl) {
            $st = $pdo->prepare('SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ? LIMIT 1');
            $st->execute(['product_seo', $col]);
            if (!$st->fetchColumn()) {
                $pdo->exec("ALTER TABLE `product_seo` ADD COLUMN `{$col}` {$ddl}");
            }
        }
    }

    public static function request(array $cfg, string $method, string $path, ?array $body = null): array
    {
        if (empty($cfg['enabled']) || empty($cfg['api_key'])) {
            throw new RuntimeException('MRHUB SEO desabilitado ou sem API key.');
        }
        $url = rtrim((string) $cfg['api_url'], '/') . '/' . ltrim($path, '/');
        $ch = curl_init($url);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $cfg['api_key'],
                'Content-Type: application/json',
                'Accept: application/json',
            ],
        ];
        $host = (string) parse_url($url, PHP_URL_HOST);
        $port = (int) (parse_url($url, PHP_URL_PORT) ?: (str_starts_with(strtolower($url), 'https://') ? 443 : 80));
        if ($host !== '' && !filter_var($host, FILTER_VALIDATE_IP)) {
            $ip = @gethostbyname($host);
            if (is_string($ip) && $ip !== $host && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                $opts[CURLOPT_RESOLVE] = ["{$host}:{$port}:{$ip}"];
            }
        }
        curl_setopt_array($ch, $opts);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
        $raw = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($raw === false) {
            throw new RuntimeException('MRHUB HTTP error: ' . $err);
        }
        $decoded = json_decode((string) $raw, true);
        if (!is_array($decoded) || $code >= 400 || empty($decoded['success'])) {
            $msg = is_array($decoded) ? (string) ($decoded['message'] ?? json_encode($decoded['errors'] ?? [])) : substr((string) $raw, 0, 200);
            throw new RuntimeException("MRHUB API HTTP {$code}: {$msg}");
        }
        return $decoded;
    }

    public static function computeSemanticHash(array $payload): string
    {
        return hash('sha256', (string) json_encode([
            'title' => trim((string) ($payload['title'] ?? '')),
            'description' => trim((string) ($payload['description'] ?? '')),
            'brand' => trim((string) ($payload['brand'] ?? '')),
            'category' => trim((string) ($payload['category'] ?? '')),
            'attributes' => $payload['attributes'] ?? [],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Envia produtos em lote (máx 100) ignorando itens onde apenas preço/estoque mudou.
     * $mapRow($row) deve retornar ['local_id' => string, 'payload' => array] (payload compatível com /products/batch).
     */
    public static function sendBatch(PDO $pdo, array $cfg, array $rows, callable $mapRow, bool $enqueueSeo = true): array
    {
        if (empty($cfg['enabled']) || empty($cfg['api_key'])) {
            return ['ok' => true, 'skipped' => true, 'reason' => 'disabled_or_no_key'];
        }
        self::ensureSchema($pdo);
        if ($rows === []) {
            return ['ok' => true, 'sent' => 0, 'touched_price_only' => 0];
        }

        $limit = min(100, max(1, (int) ($cfg['batch_size'] ?? 100)));
        $payloads = [];
        $metaList = [];
        $priceOnlyIds = [];

        $checkStmt = $pdo->prepare('SELECT seo_hash FROM product_seo WHERE product_id = ? LIMIT 1');

        foreach ($rows as $row) {
            $mapped = $mapRow($row);
            $localId = trim((string) ($mapped['local_id'] ?? ''));
            $p = $mapped['payload'] ?? null;
            if ($localId === '' || !is_array($p) || empty($p['external_id']) || empty($p['title']) || empty($p['marketplace'])) {
                continue;
            }
            $hash = self::computeSemanticHash($p);
            $checkStmt->execute([$localId]);
            $existingHash = $checkStmt->fetchColumn();

            if (is_string($existingHash) && $existingHash !== '' && hash_equals($existingHash, $hash)) {
                $priceOnlyIds[] = $localId;
                continue;
            }

            if (count($payloads) < $limit) {
                $payloads[] = $p;
                $metaList[] = [
                    'product_id' => $localId,
                    'external_id' => (string) $p['external_id'],
                    'seo_hash' => $hash,
                ];
            }
        }

        $now = gmdate('Y-m-d H:i:s');
        if ($priceOnlyIds !== []) {
            $uStmt = $pdo->prepare('UPDATE product_seo SET synced_at = ?, updated_at = ? WHERE product_id = ?');
            foreach ($priceOnlyIds as $pid) {
                $uStmt->execute([$now, $now, $pid]);
            }
        }

        if ($payloads === []) {
            return ['ok' => true, 'sent' => 0, 'touched_price_only' => count($priceOnlyIds)];
        }

        $res = self::request($cfg, 'POST', 'products/batch', [
            'products' => $payloads,
            'enqueue_seo' => $enqueueSeo,
        ]);
        $data = is_array($res['data'] ?? null) ? $res['data'] : [];
        $errors = is_array($data['errors'] ?? null) ? $data['errors'] : [];
        $queuedJobs = is_array($data['queued_jobs'] ?? null) ? $data['queued_jobs'] : [];

        $failedIdx = [];
        foreach ($errors as $e) {
            if (isset($e['index'])) {
                $failedIdx[(int) $e['index']] = true;
            }
        }

        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $sql = $driver === 'sqlite'
            ? "INSERT INTO product_seo (product_id, external_id, seo_hash, seo_status, seo_job_id, synced_at, updated_at)
               VALUES (?, ?, ?, 'queued', ?, ?, ?)
               ON CONFLICT(product_id) DO UPDATE SET external_id=excluded.external_id, seo_hash=excluded.seo_hash, seo_status='queued', seo_job_id=excluded.seo_job_id, synced_at=excluded.synced_at, updated_at=excluded.updated_at"
            : "INSERT INTO product_seo (product_id, external_id, seo_hash, seo_status, seo_job_id, synced_at, updated_at)
               VALUES (?, ?, ?, 'queued', ?, ?, ?)
               ON DUPLICATE KEY UPDATE external_id=VALUES(external_id), seo_hash=VALUES(seo_hash), seo_status='queued', seo_job_id=VALUES(seo_job_id), synced_at=VALUES(synced_at), updated_at=VALUES(updated_at)";

        $ins = $pdo->prepare($sql);
        $jobCursor = 0;
        $marked = 0;
        foreach ($metaList as $idx => $m) {
            if (isset($failedIdx[$idx])) {
                continue;
            }
            $jobId = isset($queuedJobs[$jobCursor]) && is_string($queuedJobs[$jobCursor]) ? $queuedJobs[$jobCursor] : null;
            $jobCursor++;
            $ins->execute([$m['product_id'], $m['external_id'], $m['seo_hash'], $jobId, $now, $now]);
            $marked++;
        }

        return [
            'ok' => true,
            'sent' => count($payloads),
            'marked' => $marked,
            'touched_price_only' => count($priceOnlyIds),
            'imported' => (int) ($data['imported'] ?? 0),
            'updated' => (int) ($data['updated'] ?? 0),
            'unchanged' => (int) ($data['unchanged'] ?? 0),
            'errors' => $errors,
        ];
    }

    /**
     * Sincroniza incrementalmente /content/changes e /keywords/changes mantendo histórico e cursores no banco local.
     */
    public static function syncIncremental(PDO $pdo, array $cfg, callable $resolveLocalId, int $limit = 100, int $maxPages = 10, string $cursorPrefix = ''): array
    {
        if (empty($cfg['enabled']) || empty($cfg['api_key'])) {
            return ['ok' => true, 'skipped' => true, 'reason' => 'disabled_or_no_key'];
        }
        self::ensureSchema($pdo);
        $limit = min(500, max(1, $limit));
        $maxPages = min(50, max(1, $maxPages));

        // 1. Sync /content/changes
        $contentCursorKey = $cursorPrefix . 'content_changes';
        $cursor = self::getCursor($pdo, $contentCursorKey);
        $cPages = 0;
        $cApplied = 0;
        $cSkippedVer = 0;
        $cUnresolved = 0;

        for ($p = 0; $p < $maxPages; $p++) {
            $res = self::request($cfg, 'GET', 'content/changes?' . http_build_query(['cursor' => $cursor, 'limit' => $limit]));
            $data = is_array($res['data'] ?? null) ? $res['data'] : [];
            $items = is_array($data['items'] ?? null) ? $data['items'] : [];
            $nextCursor = (string) ($data['next_cursor'] ?? $cursor);
            $hasMore = (bool) ($data['has_more'] ?? false);
            $cPages++;

            if ($items === []) {
                break;
            }

            foreach ($items as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $meta = $item['metadata'] ?? [];
                if (is_string($meta)) {
                    $meta = json_decode($meta, true) ?: [];
                }
                if (!is_array($meta)) {
                    $meta = [];
                }
                $localProductId = $resolveLocalId($meta, $item);
                if ($localProductId === null || $localProductId === '') {
                    $cUnresolved++;
                    continue;
                }
                $outcome = self::upsertContentItem($pdo, $localProductId, $item, $meta);
                if ($outcome === 'applied') {
                    $cApplied++;
                } elseif ($outcome === 'skipped_older_version') {
                    $cSkippedVer++;
                }
            }

            if ($nextCursor !== $cursor) {
                $cursor = $nextCursor;
                self::setCursor($pdo, $contentCursorKey, $cursor);
            }
            if (!$hasMore) {
                break;
            }
            usleep(250000);
        }

        // 2. Sync /keywords/changes (enriquece product_seo se ainda não recebeu content_changes completo)
        $kwCursorKey = $cursorPrefix . 'keywords_changes';
        $kwCursor = self::getCursor($pdo, $kwCursorKey);
        $kwPages = 0;
        $kwReceived = 0;
        $kwUpdated = 0;

        for ($p = 0; $p < $maxPages; $p++) {
            $res = self::request($cfg, 'GET', 'keywords/changes?' . http_build_query(['cursor' => $kwCursor, 'limit' => $limit]));
            $data = is_array($res['data'] ?? null) ? $res['data'] : [];
            $items = is_array($data['items'] ?? null) ? $data['items'] : [];
            $nextCursor = (string) ($data['next_cursor'] ?? $kwCursor);
            $hasMore = (bool) ($data['has_more'] ?? false);
            $kwPages++;

            if ($items === []) {
                break;
            }

            $grouped = [];
            foreach ($items as $kw) {
                $kwReceived++;
                $assoc = $kw['associated_products'] ?? [];
                if (is_string($assoc)) {
                    $assoc = json_decode($assoc, true) ?: [];
                }
                $extId = is_array($assoc) && !empty($assoc[0]) ? (string) $assoc[0] : '';
                if ($extId === '') {
                    continue;
                }
                $grouped[$extId][] = $kw;
            }

            foreach ($grouped as $extId => $kwRows) {
                $extIdStr = (string) $extId;
                $localId = $resolveLocalId(['external_id' => $extIdStr], ['external_id' => $extIdStr]);
                if ($localId !== null && $localId !== '') {
                    if (self::mergeKeywordsIntoLocalSeo($pdo, $localId, (string) $extId, $kwRows)) {
                        $kwUpdated++;
                    }
                }
            }

            if ($nextCursor !== $kwCursor) {
                $kwCursor = $nextCursor;
                self::setCursor($pdo, $kwCursorKey, $kwCursor);
            }
            if (!$hasMore) {
                break;
            }
            usleep(250000);
        }

        return [
            'ok' => true,
            'content' => [
                'pages' => $cPages,
                'applied' => $cApplied,
                'skipped_older_version' => $cSkippedVer,
                'unresolved' => $cUnresolved,
                'cursor' => $cursor,
            ],
            'keywords' => [
                'pages' => $kwPages,
                'received' => $kwReceived,
                'products_enriched' => $kwUpdated,
                'cursor' => $kwCursor,
            ],
        ];
    }

    private static function upsertContentItem(PDO $pdo, string $localProductId, array $item, array $meta): string
    {
        $incomingVer = max(1, (int) ($item['version'] ?? $meta['content_version'] ?? 1));
        $stCur = $pdo->prepare('SELECT * FROM product_seo WHERE product_id = ? LIMIT 1');
        $stCur->execute([$localProductId]);
        $existing = $stCur->fetch(PDO::FETCH_ASSOC) ?: null;

        if ($existing && (int) $existing['content_version'] > $incomingVer) {
            return 'skipped_older_version';
        }

        $now = gmdate('Y-m-d H:i:s');
        $pdo->beginTransaction();
        try {
            $hadPriorContent = $existing && (
                !empty($existing['seo_title'])
                || !empty($existing['meta_description'])
                || !empty($existing['seo_h1'])
                || !empty($existing['optimized_description'])
            );
            if ($hadPriorContent && $incomingVer > (int) ($existing['content_version'] ?? 0)) {
                $stVer = $pdo->prepare('INSERT INTO product_seo_versions (product_id, content_version, seo_title, meta_description, seo_h1, optimized_description, faq) VALUES (?, ?, ?, ?, ?, ?, ?)');
                $stVer->execute([
                    $localProductId,
                    (int) $existing['content_version'],
                    $existing['seo_title'] ?? null,
                    $existing['meta_description'] ?? null,
                    $existing['seo_h1'] ?? null,
                    $existing['optimized_description'] ?? null,
                    is_string($existing['faq'] ?? null) ? $existing['faq'] : json_encode($existing['faq'] ?? [], JSON_UNESCAPED_UNICODE),
                ]);
            }

            $externalId = trim((string) ($meta['external_id'] ?? $item['external_id'] ?? ($existing['external_id'] ?? '')));
            $pubRaw = strtolower(trim((string) ($item['status'] ?? $meta['publication_status'] ?? ($existing['publication_status'] ?? 'draft'))));
            $pubStatus = in_array($pubRaw, ['draft', 'review', 'approved', 'published', 'rejected'], true) ? $pubRaw : 'draft';

            $prodKws = $meta['product_page_keywords'] ?? $meta['long_tail_keywords'] ?? [];
            $editorialKws = $meta['editorial_keywords'] ?? [];
            $secondaryKws = $meta['secondary_keywords'] ?? [];
            $sections = $meta['content_sections'] ?? [];
            $faq = $meta['faq'] ?? [];
            $schemaLd = $meta['schema_json_ld'] ?? null;
            $internalLinks = $meta['internal_link_suggestions'] ?? [];

            $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            $sql = $driver === 'sqlite'
                ? "INSERT INTO product_seo (
                        product_id, external_id, primary_keyword, secondary_keywords, long_tail_keywords, editorial_keywords,
                        seo_title, meta_description, seo_h1, optimized_description, content_sections, faq, schema_json_ld,
                        image_alt, internal_links, opportunity_score, processing_level, seo_status,
                        content_version, publication_status, generated_at, synced_at, updated_at
                   ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,'synced',?,?,?,?,?)
                   ON CONFLICT(product_id) DO UPDATE SET
                        external_id=COALESCE(NULLIF(excluded.external_id,''), product_seo.external_id),
                        primary_keyword=COALESCE(excluded.primary_keyword, product_seo.primary_keyword),
                        secondary_keywords=excluded.secondary_keywords,
                        long_tail_keywords=excluded.long_tail_keywords,
                        editorial_keywords=excluded.editorial_keywords,
                        seo_title=COALESCE(excluded.seo_title, product_seo.seo_title),
                        meta_description=COALESCE(excluded.meta_description, product_seo.meta_description),
                        seo_h1=COALESCE(excluded.seo_h1, product_seo.seo_h1),
                        optimized_description=COALESCE(excluded.optimized_description, product_seo.optimized_description),
                        content_sections=excluded.content_sections,
                        faq=excluded.faq,
                        schema_json_ld=COALESCE(excluded.schema_json_ld, product_seo.schema_json_ld),
                        image_alt=COALESCE(excluded.image_alt, product_seo.image_alt),
                        internal_links=excluded.internal_links,
                        opportunity_score=COALESCE(excluded.opportunity_score, product_seo.opportunity_score),
                        processing_level=excluded.processing_level,
                        seo_status='synced',
                        content_version=excluded.content_version,
                        publication_status=excluded.publication_status,
                        synced_at=excluded.synced_at,
                        updated_at=excluded.updated_at"
                : "INSERT INTO product_seo (
                        product_id, external_id, primary_keyword, secondary_keywords, long_tail_keywords, editorial_keywords,
                        seo_title, meta_description, seo_h1, optimized_description, content_sections, faq, schema_json_ld,
                        image_alt, internal_links, opportunity_score, processing_level, seo_status,
                        content_version, publication_status, generated_at, synced_at, updated_at
                   ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,'synced',?,?,?,?,?)
                   ON DUPLICATE KEY UPDATE
                        external_id=COALESCE(NULLIF(VALUES(external_id),''), external_id),
                        primary_keyword=COALESCE(VALUES(primary_keyword), primary_keyword),
                        secondary_keywords=VALUES(secondary_keywords),
                        long_tail_keywords=VALUES(long_tail_keywords),
                        editorial_keywords=VALUES(editorial_keywords),
                        seo_title=COALESCE(VALUES(seo_title), seo_title),
                        meta_description=COALESCE(VALUES(meta_description), meta_description),
                        seo_h1=COALESCE(VALUES(seo_h1), seo_h1),
                        optimized_description=COALESCE(VALUES(optimized_description), optimized_description),
                        content_sections=VALUES(content_sections),
                        faq=VALUES(faq),
                        schema_json_ld=COALESCE(VALUES(schema_json_ld), schema_json_ld),
                        image_alt=COALESCE(VALUES(image_alt), image_alt),
                        internal_links=VALUES(internal_links),
                        opportunity_score=COALESCE(VALUES(opportunity_score), opportunity_score),
                        processing_level=VALUES(processing_level),
                        seo_status='synced',
                        content_version=VALUES(content_version),
                        publication_status=VALUES(publication_status),
                        synced_at=VALUES(synced_at),
                        updated_at=VALUES(updated_at)";

            $pdo->prepare($sql)->execute([
                $localProductId,
                $externalId !== '' ? $externalId : null,
                $meta['primary_keyword'] ?? null,
                json_encode($secondaryKws, JSON_UNESCAPED_UNICODE),
                json_encode($prodKws, JSON_UNESCAPED_UNICODE),
                json_encode($editorialKws, JSON_UNESCAPED_UNICODE),
                $meta['seo_title'] ?? null,
                $meta['meta_description'] ?? null,
                $meta['seo_h1'] ?? $meta['h1'] ?? null,
                $meta['optimized_description'] ?? null,
                json_encode($sections, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                json_encode($faq, JSON_UNESCAPED_UNICODE),
                $schemaLd ? json_encode($schemaLd, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
                $meta['image_alt'] ?? null,
                json_encode($internalLinks, JSON_UNESCAPED_UNICODE),
                isset($meta['opportunity_score']) ? (float) $meta['opportunity_score'] : null,
                (int) ($item['processing_level'] ?? $meta['processing_level'] ?? 1),
                $incomingVer,
                $pubStatus,
                $item['updated_at'] ?? $now,
                $now,
                $now,
            ]);
            $pdo->commit();
            return 'applied';
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    private static function mergeKeywordsIntoLocalSeo(PDO $pdo, string $localProductId, string $externalId, array $kwRows): bool
    {
        $prodTerms = [];
        $editTerms = [];
        $primary = null;
        $maxScore = 0.0;

        foreach ($kwRows as $r) {
            $term = trim((string) ($r['keyword'] ?? ''));
            if ($term === '') {
                continue;
            }
            if (!empty($r['primary_keyword']) && $primary === null) {
                $primary = $term;
            }
            if (isset($r['opportunity_score']) && (float) $r['opportunity_score'] > $maxScore) {
                $maxScore = (float) $r['opportunity_score'];
            }
            $isCat = (int) ($r['is_category_term'] ?? 0) === 1;
            $intent = (string) ($r['intent'] ?? '');
            if (!$isCat && $intent === 'transactional') {
                $prodTerms[] = $term;
            } elseif ($intent === 'commercial' && !$isCat) {
                $prodTerms[] = $term;
            } else {
                $editTerms[] = ['keyword' => $term, 'intent' => $intent, 'funnel_stage' => $r['funnel_stage'] ?? ''];
            }
        }
        $prodTerms = array_values(array_unique($prodTerms));
        if ($prodTerms === [] && $editTerms === []) {
            return false;
        }

        $now = gmdate('Y-m-d H:i:s');
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $sql = $driver === 'sqlite'
            ? "INSERT INTO product_seo (product_id, external_id, primary_keyword, long_tail_keywords, editorial_keywords, opportunity_score, seo_status, synced_at, updated_at)
               VALUES (?, ?, ?, ?, ?, ?, 'synced', ?, ?)
               ON CONFLICT(product_id) DO UPDATE SET
                    external_id=COALESCE(NULLIF(excluded.external_id,''), product_seo.external_id),
                    primary_keyword=COALESCE(NULLIF(product_seo.primary_keyword,''), excluded.primary_keyword),
                    long_tail_keywords=CASE WHEN product_seo.long_tail_keywords IS NULL OR product_seo.long_tail_keywords='[]' OR product_seo.long_tail_keywords='' THEN excluded.long_tail_keywords ELSE product_seo.long_tail_keywords END,
                    editorial_keywords=CASE WHEN product_seo.editorial_keywords IS NULL OR product_seo.editorial_keywords='[]' OR product_seo.editorial_keywords='' THEN excluded.editorial_keywords ELSE product_seo.editorial_keywords END,
                    opportunity_score=COALESCE(product_seo.opportunity_score, excluded.opportunity_score),
                    synced_at=excluded.synced_at,
                    updated_at=excluded.updated_at"
            : "INSERT INTO product_seo (product_id, external_id, primary_keyword, long_tail_keywords, editorial_keywords, opportunity_score, seo_status, synced_at, updated_at)
               VALUES (?, ?, ?, ?, ?, ?, 'synced', ?, ?)
               ON DUPLICATE KEY UPDATE
                    external_id=COALESCE(NULLIF(VALUES(external_id),''), external_id),
                    primary_keyword=COALESCE(NULLIF(primary_keyword,''), VALUES(primary_keyword)),
                    long_tail_keywords=IF(long_tail_keywords IS NULL OR JSON_LENGTH(long_tail_keywords)=0, VALUES(long_tail_keywords), long_tail_keywords),
                    editorial_keywords=IF(editorial_keywords IS NULL OR JSON_LENGTH(editorial_keywords)=0, VALUES(editorial_keywords), editorial_keywords),
                    opportunity_score=COALESCE(opportunity_score, VALUES(opportunity_score)),
                    synced_at=VALUES(synced_at),
                    updated_at=VALUES(updated_at)";

        $pdo->prepare($sql)->execute([
            $localProductId,
            $externalId,
            $primary ?? ($prodTerms[0] ?? null),
            json_encode($prodTerms, JSON_UNESCAPED_UNICODE),
            json_encode($editTerms, JSON_UNESCAPED_UNICODE),
            $maxScore > 0 ? $maxScore : null,
            $now,
            $now,
        ]);
        return true;
    }

    private static function getCursor(PDO $pdo, string $key): string
    {
        $st = $pdo->prepare('SELECT cursor_value FROM seo_sync_state WHERE cursor_key = ? LIMIT 1');
        $st->execute([$key]);
        $v = $st->fetchColumn();
        return is_string($v) && $v !== '' ? $v : '0';
    }

    private static function setCursor(PDO $pdo, string $key, string $value): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $sql = $driver === 'sqlite'
            ? 'INSERT INTO seo_sync_state (cursor_key, cursor_value, last_synced_at, updated_at) VALUES (?, ?, ?, ?) ON CONFLICT(cursor_key) DO UPDATE SET cursor_value=excluded.cursor_value, last_synced_at=excluded.last_synced_at, updated_at=excluded.updated_at'
            : 'INSERT INTO seo_sync_state (cursor_key, cursor_value, last_synced_at, updated_at) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE cursor_value=VALUES(cursor_value), last_synced_at=VALUES(last_synced_at), updated_at=VALUES(updated_at)';
        $pdo->prepare($sql)->execute([$key, $value, $now, $now]);
    }

    /**
     * Leitura pública ultraleve e segura: nunca executa DDL e nunca chama HTTP.
     */
    public static function findForProduct(PDO $pdo, string $productId, ?string $externalId = null): ?array
    {
        try {
            if ($externalId !== null && $externalId !== '') {
                $st = $pdo->prepare('SELECT * FROM product_seo WHERE product_id = ? OR external_id = ? LIMIT 1');
                $st->execute([$productId, $externalId]);
            } else {
                $st = $pdo->prepare('SELECT * FROM product_seo WHERE product_id = ? LIMIT 1');
                $st->execute([$productId]);
            }
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                return null;
            }
            foreach (['secondary_keywords', 'long_tail_keywords', 'editorial_keywords', 'content_sections', 'faq', 'schema_json_ld', 'internal_links'] as $c) {
                if (isset($row[$c]) && is_string($row[$c]) && $row[$c] !== '') {
                    $dec = json_decode($row[$c], true);
                    $row[$c] = is_array($dec) ? $dec : null;
                }
            }
            return $row;
        } catch (Throwable) {
            return null;
        }
    }

    /** @return string[] */
    public static function extractProductKeywords(?array $seo, int $max = 8): array
    {
        if (!$seo) {
            return [];
        }
        $out = [];
        $list = $seo['long_tail_keywords'] ?? [];
        if (is_array($list)) {
            foreach ($list as $item) {
                $kw = is_array($item) ? trim((string) ($item['keyword'] ?? '')) : trim((string) $item);
                if ($kw !== '' && !in_array($kw, $out, true)) {
                    $out[] = $kw;
                }
                if (count($out) >= $max) {
                    break;
                }
            }
        }
        return $out;
    }

    /**
     * Injeta keywords BOFU em Schema.org Product (invisível na tela, indexável pelo Google)
     * sem fabricar atributos, avaliações ou poluir o anúncio visualmente.
     */
    public static function enrichProductSchema(array $productNode, ?array $seo): array
    {
        if (!$seo || !in_array(strtolower((string) ($seo['publication_status'] ?? 'draft')), ['approved', 'published'], true)) {
            return $productNode;
        }
        $kws = self::extractProductKeywords($seo, 8);
        if ($kws !== []) {
            $existing = trim((string) ($productNode['keywords'] ?? ''));
            $merged = $existing !== '' ? explode(', ', $existing) : [];
            foreach ($kws as $k) {
                if (!in_array($k, $merged, true)) {
                    $merged[] = $k;
                }
                if (count($merged) >= 10) {
                    break;
                }
            }
            $productNode['keywords'] = implode(', ', $merged);
        }
        return $productNode;
    }

    /**
     * Gera Schema FAQPage apenas quando houver perguntas com resposta real preenchida.
     */
    public static function buildFaqSchema(?array $seo): ?array
    {
        if (!$seo || !in_array(strtolower((string) ($seo['publication_status'] ?? 'draft')), ['approved', 'published'], true) || empty($seo['faq']) || !is_array($seo['faq'])) {
            return null;
        }
        $entities = [];
        foreach ($seo['faq'] as $f) {
            if (!is_array($f)) {
                continue;
            }
            $q = trim((string) ($f['question'] ?? $f['q'] ?? ''));
            $a = trim((string) ($f['answer'] ?? $f['a'] ?? ''));
            if ($q !== '' && $a !== '') {
                $entities[] = [
                    '@type' => 'Question',
                    'name' => $q,
                    'acceptedAnswer' => ['@type' => 'Answer', 'text' => $a],
                ];
            }
        }
        if ($entities === []) {
            return null;
        }
        return ['@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => $entities];
    }

    /**
     * Renderiza FAQ recolhido (<details>) apenas se existir resposta real (nunca lista keywords soltas).
     */
    public static function renderFaqDetailsHtml(?array $seo): string
    {
        if (!$seo || !in_array(strtolower((string) ($seo['publication_status'] ?? 'draft')), ['approved', 'published'], true) || empty($seo['faq']) || !is_array($seo['faq'])) {
            return '';
        }
        $html = '';
        foreach ($seo['faq'] as $f) {
            if (!is_array($f)) {
                continue;
            }
            $q = trim((string) ($f['question'] ?? $f['q'] ?? ''));
            $a = trim((string) ($f['answer'] ?? $f['a'] ?? ''));
            if ($q === '' || $a === '') {
                continue;
            }
            $html .= '<details class="mrhub-faq-item"><summary>'
                . htmlspecialchars($q, ENT_QUOTES, 'UTF-8')
                . '</summary><p>'
                . htmlspecialchars($a, ENT_QUOTES, 'UTF-8')
                . "</p></details>\n";
        }
        return $html;
    }
}
