<?php
declare(strict_types=1);

/** One reentrant lock shared by all catalog writers and sitemap generation. */
function catalogMaintenanceLock(string $root): void
{
    static $handles = [];
    $path = rtrim($root, '/\\') . '/logs/catalog-maintenance.lock';
    if (isset($handles[$path])) { return; }
    if (!is_dir(dirname($path)) && !mkdir(dirname($path), 0755, true) && !is_dir(dirname($path))) { throw new RuntimeException('Cannot create job lock directory'); }
    $handle = fopen($path, 'c');
    if (!$handle || !flock($handle, LOCK_EX | LOCK_NB)) { throw new RuntimeException('Another catalog maintenance job is running; retry on the next schedule.'); }
    $handles[$path] = $handle;
}
