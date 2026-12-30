<?php
/**
 * MrHub Compara — includes/cache.php
 * Modular, atomic, stampede-safe cache layer.
 *
 * Drivers:
 *   - Primary: FileCache (`storage/cache/`, sharded 2-hex subdirs, atomic rename,
 *     flock stampede guard, stale-while-revalidate fallback, hard disk cap).
 *   - Optional: Redis (only when REDIS_HOST is set in .env AND daemon responds).
 *
 * Never stores personalized data, cookies, tokens, or tracking redirects.
 */
declare(strict_types=1);

final class CatalogCache
{
    public const DEFAULT_MAX_BYTES = 157286400; // 150 MB hard cap (safe for 90%-used shared disk)
    public const VERSION = 'v1';

    private string $dir;
    private int $maxBytes;
    private ?object $redis = null;
    private string $scopePrefix;
    private static ?self $instance = null;

    public function __construct(?string $cacheDir = null, int $maxBytes = self::DEFAULT_MAX_BYTES)
    {
        $root = dirname(__DIR__);
        $this->dir = rtrim($cacheDir ?? ($root . '/storage/cache'), '/\\');
        $this->maxBytes = max(1048576, $maxBytes);

        $host = defined('SITE_DOMAIN') ? (string) SITE_DOMAIN : (string) ($_SERVER['HTTP_HOST'] ?? 'default');
        $locale = defined('SITE_LOCALE') ? (string) SITE_LOCALE : 'en_SG';
        $currency = defined('SITE_CURRENCY') ? (string) SITE_CURRENCY : 'USD';
        $this->scopePrefix = self::VERSION . '|' . strtolower($host) . '|' . $locale . '|' . $currency;

        $this->initOptionalRedis();
    }

    public static function instance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public function driverName(): string
    {
        return $this->redis !== null ? 'redis' : 'file';
    }

    private function initOptionalRedis(): void
    {
        if (!class_exists('Redis')) {
            return;
        }
        $redisHost = function_exists('envVal') ? (string) envVal('REDIS_HOST', '') : (string) (getenv('REDIS_HOST') ?: '');
        if ($redisHost === '') {
            return;
        }
        $redisPort = function_exists('envVal') ? (int) envVal('REDIS_PORT', 6379) : 6379;
        $redisPass = function_exists('envVal') ? (string) envVal('REDIS_PASSWORD', '') : '';
        try {
            $r = new Redis();
            if (@$r->connect($redisHost, $redisPort, 0.5)) {
                if ($redisPass !== '') {
                    @$r->auth($redisPass);
                }
                $this->redis = $r;
            }
        } catch (Throwable) {
            $this->redis = null;
        }
    }

    /** Deterministic, isolated cache key incorporating host, locale, currency, namespace, and params. */
    public function buildKey(string $namespace, array|string $params = []): string
    {
        if (is_array($params)) {
            $this->ksortRecursive($params);
            $norm = json_encode($params, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '';
        } else {
            $norm = $params;
        }
        $hash = hash('sha256', $this->scopePrefix . '|' . $namespace . '|' . $norm);
        return $namespace . ':' . $hash;
    }

    private function ksortRecursive(array &$arr): void
    {
        ksort($arr);
        foreach ($arr as &$v) {
            if (is_array($v)) {
                $this->ksortRecursive($v);
            }
        }
    }

    private function safeNsDir(string $namespace): string
    {
        $clean = preg_replace('/[^a-z0-9_-]+/i', '_', $namespace) ?: 'misc';
        return $this->dir . '/' . $clean;
    }

    private function pathForKey(string $key): array
    {
        [$ns, $hash] = array_pad(explode(':', $key, 2), 2, hash('sha256', $key));
        $sub = substr($hash, 0, 2);
        $base = $this->safeNsDir($ns) . '/' . $sub;
        return [
            'dir'  => $base,
            'file' => $base . '/' . $hash . '.cache',
            'lock' => $base . '/' . $hash . '.lock',
        ];
    }

    /**
     * Read cached entry.
     *
     * @return array{hit: bool, stale: bool, value: mixed, created_at: int, expires_at: int}
     */
    public function getMeta(string $key, bool $allowStale = false, int $staleGraceSec = 300): array
    {
        $miss = ['hit' => false, 'stale' => false, 'value' => null, 'created_at' => 0, 'expires_at' => 0];
        $now = time();

        if ($this->redis !== null) {
            try {
                $raw = $this->redis->get('mrhub:' . $key);
                if (!is_string($raw) || $raw === '') {
                    return $miss;
                }
                $env = @unserialize($raw, ['allowed_classes' => false]);
                if (!is_array($env) || !array_key_exists('v', $env) || !isset($env['e'], $env['c'])) {
                    return $miss;
                }
                $exp = (int) $env['e'];
                if ($exp >= $now) {
                    return ['hit' => true, 'stale' => false, 'value' => $env['v'], 'created_at' => (int) $env['c'], 'expires_at' => $exp];
                }
                if ($allowStale && ($exp + $staleGraceSec) >= $now) {
                    return ['hit' => true, 'stale' => true, 'value' => $env['v'], 'created_at' => (int) $env['c'], 'expires_at' => $exp];
                }
                return $miss;
            } catch (Throwable) {
                return $miss;
            }
        }

        $p = $this->pathForKey($key);
        if (!is_file($p['file'])) {
            return $miss;
        }
        $raw = @file_get_contents($p['file']);
        if (!is_string($raw) || $raw === '') {
            return $miss;
        }
        $env = @json_decode($raw, true);
        if (!is_array($env) || !array_key_exists('v', $env) || !isset($env['e'], $env['c'])) {
            return $miss;
        }
        $exp = (int) $env['e'];
        if ($exp >= $now) {
            return ['hit' => true, 'stale' => false, 'value' => $env['v'], 'created_at' => (int) $env['c'], 'expires_at' => $exp];
        }
        if ($allowStale && ($exp + $staleGraceSec) >= $now) {
            return ['hit' => true, 'stale' => true, 'value' => $env['v'], 'created_at' => (int) $env['c'], 'expires_at' => $exp];
        }
        return $miss;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $meta = $this->getMeta($key, false);
        return $meta['hit'] ? $meta['value'] : $default;
    }

    public function set(string $key, mixed $value, int $ttl): bool
    {
        $ttl = max(1, $ttl);
        $now = time();
        $env = ['c' => $now, 'e' => $now + $ttl, 'v' => $value];

        if ($this->redis !== null) {
            try {
                // Keep slightly longer for stale-while-revalidate grace
                $raw = serialize($env);
                return (bool) $this->redis->setex('mrhub:' . $key, $ttl + 300, $raw);
            } catch (Throwable) {
                // Fall through to file cache fallback on Redis error
            }
        }

        $p = $this->pathForKey($key);
        if (!is_dir($p['dir']) && !@mkdir($p['dir'], 0755, true) && !is_dir($p['dir'])) {
            return false;
        }

        $payload = json_encode($env, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($payload)) {
            return false;
        }

        $tmp = $p['file'] . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $ok = false;
        try {
            if (@file_put_contents($tmp, $payload, LOCK_EX) === strlen($payload)) {
                $ok = @rename($tmp, $p['file']);
            }
        } finally {
            if (!$ok && is_file($tmp)) {
                @unlink($tmp);
            }
        }

        // Occasional lightweight housekeeping (1 in 250 writes)
        if ($ok && random_int(1, 250) === 1) {
            $this->pruneExpired(200);
        }

        return $ok;
    }

    /**
     * Stampede-safe read-through cache:
     *   - Fresh HIT returns immediately.
     *   - Stale HIT tries non-blocking lock; if another worker is rebuilding, serves stale.
     *   - Complete MISS acquires blocking lock briefly, re-checks cache, then computes & stores.
     */
    public function remember(string $namespace, array|string $params, int $ttl, callable $producer, int $staleGraceSec = 300): mixed
    {
        $key = $this->buildKey($namespace, $params);
        $meta = $this->getMeta($key, true, $staleGraceSec);

        if ($meta['hit'] && !$meta['stale']) {
            return $meta['value'];
        }

        if ($this->redis !== null) {
            $value = $producer();
            $this->set($key, $value, $ttl);
            return $value;
        }

        $p = $this->pathForKey($key);
        if (!is_dir($p['dir'])) {
            @mkdir($p['dir'], 0755, true);
        }
        $lh = @fopen($p['lock'], 'c');
        if ($lh === false) {
            // Filesystem unavailable — graceful fallback without failing request
            return $meta['hit'] ? $meta['value'] : $producer();
        }

        $locked = @flock($lh, LOCK_EX | LOCK_NB);
        if (!$locked) {
            if ($meta['hit']) {
                // Serve stale while winner rebuilds (prevents thundering herd)
                @fclose($lh);
                return $meta['value'];
            }
            // Wait briefly for lock holder to populate cache
            $locked = @flock($lh, LOCK_EX);
        }

        try {
            // Double-check after acquiring lock
            $recheck = $this->getMeta($key, false);
            if ($recheck['hit']) {
                return $recheck['value'];
            }
            $value = $producer();
            $this->set($key, $value, $ttl);
            return $value;
        } finally {
            if ($locked) {
                @flock($lh, LOCK_UN);
            }
            @fclose($lh);
            // Keep lock file small/clean — don't unlink under contention
        }
    }

    public function delete(string $key): bool
    {
        if ($this->redis !== null) {
            try {
                $this->redis->del('mrhub:' . $key);
            } catch (Throwable) {
            }
        }
        $p = $this->pathForKey($key);
        return is_file($p['file']) ? @unlink($p['file']) : true;
    }

    /** Invalidate all cached items in one namespace (e.g., 'home', 'html', 'search'). */
    public function flushNamespace(string $namespace): int
    {
        $removed = 0;
        if ($this->redis !== null) {
            try {
                $it = null;
                while (($keys = $this->redis->scan($it, 'mrhub:' . $namespace . ':*', 200)) !== false) {
                    if ($keys !== []) {
                        $removed += (int) $this->redis->del($keys);
                    }
                    if ($it === 0) {
                        break;
                    }
                }
            } catch (Throwable) {
            }
        }

        $nsDir = $this->safeNsDir($namespace);
        if (!is_dir($nsDir)) {
            return $removed;
        }
        $iter = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($nsDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iter as $fi) {
            if ($fi->isFile() && str_ends_with($fi->getFilename(), '.cache')) {
                if (@unlink($fi->getPathname())) {
                    $removed++;
                }
            }
        }
        return $removed;
    }

    /** Invalidate multiple namespaces safely. */
    public function flushNamespaces(array $namespaces): int
    {
        $total = 0;
        foreach (array_unique($namespaces) as $ns) {
            $total += $this->flushNamespace((string) $ns);
        }
        return $total;
    }

    /** Delete expired cache entries and enforce hard disk budget (oldest-first). */
    public function pruneExpired(int $maxFilesToInspect = 5000): array
    {
        $stats = ['inspected' => 0, 'expired_removed' => 0, 'evicted_size' => 0, 'total_bytes' => 0];
        if (!is_dir($this->dir)) {
            return $stats;
        }

        $now = time();
        $liveFiles = [];
        $iter = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->dir, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iter as $fi) {
            if (!$fi->isFile()) {
                continue;
            }
            $name = $fi->getFilename();
            $path = $fi->getPathname();
            if (str_ends_with($name, '.tmp') && ($now - $fi->getMTime()) > 300) {
                @unlink($path);
                continue;
            }
            if (!str_ends_with($name, '.cache')) {
                continue;
            }
            $stats['inspected']++;
            if ($stats['inspected'] > $maxFilesToInspect) {
                break;
            }

            $size = (int) $fi->getSize();
            $mtime = (int) $fi->getMTime();
            $raw = @file_get_contents($path, false, null, 0, 128);
            $exp = 0;
            if (is_string($raw) && preg_match('/"e"\s*:\s*(\d+)/', $raw, $m)) {
                $exp = (int) $m[1];
            }
            if ($exp > 0 && $exp < ($now - 300)) {
                if (@unlink($path)) {
                    $stats['expired_removed']++;
                }
                continue;
            }
            $stats['total_bytes'] += $size;
            $liveFiles[] = ['path' => $path, 'size' => $size, 'mtime' => $mtime];
        }

        // Enforce strict disk budget when full scan ran
        if ($stats['total_bytes'] > $this->maxBytes && $liveFiles !== []) {
            usort($liveFiles, static fn(array $a, array $b): int => $a['mtime'] <=> $b['mtime']);
            foreach ($liveFiles as $f) {
                if ($stats['total_bytes'] <= (int) ($this->maxBytes * 0.8)) {
                    break;
                }
                if (@unlink($f['path'])) {
                    $stats['total_bytes'] -= $f['size'];
                    $stats['evicted_size']++;
                }
            }
        }

        return $stats;
    }

    /** Report storage usage (bytes & file count) for benchmarking and monitoring. */
    public function stats(): array
    {
        $bytes = 0;
        $files = 0;
        if (is_dir($this->dir)) {
            $iter = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->dir, FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iter as $fi) {
                if ($fi->isFile() && str_ends_with($fi->getFilename(), '.cache')) {
                    $files++;
                    $bytes += (int) $fi->getSize();
                }
            }
        }
        return [
            'driver'    => $this->driverName(),
            'dir'       => $this->dir,
            'files'     => $files,
            'bytes'     => $bytes,
            'mb'        => round($bytes / 1048576, 2),
            'max_mb'    => round($this->maxBytes / 1048576, 2),
        ];
    }
}
