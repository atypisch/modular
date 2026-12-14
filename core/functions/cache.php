<?php
/**
 * Simple file-based cache. Use for settings, query results, or rendered output.
 * Cache dir: MODULAR_PATH . '/core/storage/cache' or sys_get_temp_dir() . '/modular_cache'
 *
 * A value of 2 KB or more is stored compressed ("Z<expires>\n" followed by the deflated payload), which
 * makes a kept web page about a fifth of its size. An entry past its time is removed when it is read and
 * by cache_sweep(), for a scheduled task to call: without it a key that is never asked for again would
 * stay on disk for good.
 */

if (!function_exists('cache_get')) {
    function cache_get(string $key) {
        $path = cache_path($key);
        if (!is_file($path)) {
            return null;
        }
        $data = @file_get_contents($path);
        if ($data === false) {
            return null;
        }
        if (strncmp($data, 'Z', 1) === 0 && ($nl = strpos($data, "\n")) !== false) {
            $data = (string) @gzinflate(substr($data, $nl + 1));
        }
        $payload = @unserialize($data);
        if (!is_array($payload) || !isset($payload['expires']) || !isset($payload['value'])) {
            return null;
        }
        if ($payload['expires'] > 0 && $payload['expires'] < time()) {
            @unlink($path);
            return null;
        }
        return $payload['value'];
    }
}

if (!function_exists('cache_set')) {
    function cache_set(string $key, $value, int $ttlSeconds = 3600): bool {
        $dir = cache_dir();
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
            return false;
        }
        $path = cache_path($key);
        $expires = $ttlSeconds > 0 ? time() + $ttlSeconds : 0;
        $payload = serialize(['expires' => $expires, 'value' => $value]);
        if (strlen($payload) >= 2048 && function_exists('gzdeflate')) {
            $payload = 'Z' . $expires . "\n" . gzdeflate($payload, 6);
        }
        return @file_put_contents($path, $payload, LOCK_EX) !== false;
    }
}

if (!function_exists('cache_delete')) {
    function cache_delete(string $key): bool {
        $path = cache_path($key);
        return is_file($path) && @unlink($path);
    }
}

if (!function_exists('cache_delete_prefix')) {
    /**
     * Delete every cache entry whose key starts with $prefix. Used to invalidate a whole
     * group at once (e.g. all cached post-list queries) after a write. Returns the count removed.
     */
    function cache_delete_prefix(string $prefix): int {
        $safe = preg_replace('/[^a-zA-Z0-9_\-]/', '_', $prefix);
        $files = @glob(cache_dir() . '/' . $safe . '*') ?: [];
        $removed = 0;
        foreach ($files as $f) {
            if (is_file($f) && @unlink($f)) { $removed++; }
        }
        return $removed;
    }
}

if (!function_exists('cache_sweep')) {
    /**
     * Remove every entry that is past its time, reading only the first bytes of each file. Entries that never
     * expire stay, and so do subfolders and files this cache did not write. Stops after $seconds and goes on
     * the next time. Returns the count removed.
     */
    function cache_sweep(int $seconds = 15): int {
        $dir = cache_dir();
        $handle = @opendir($dir);
        if ($handle === false) {
            return 0;
        }
        $removed = 0;
        $now = time();
        $stop = microtime(true) + max(1, $seconds);
        while (($name = readdir($handle)) !== false && microtime(true) < $stop) {
            $file = $dir . '/' . $name;
            if ($name[0] === '.' || !is_file($file)) {
                continue;
            }
            $head = (string) @file_get_contents($file, false, null, 0, 48);
            if (preg_match('/^(?:Z(\d+)\n|a:2:\{s:7:"expires";i:(\d+);)/', $head, $m)) {
                $expires = (int) ($m[1] !== '' ? $m[1] : $m[2]);
                if ($expires > 0 && $expires < $now && @unlink($file)) {
                    $removed++;
                }
            }
        }
        closedir($handle);
        return $removed;
    }
}

if (!function_exists('cache_remember')) {
    /** Return the cached value for $key, or run $producer, cache its result and return it. */
    function cache_remember(string $key, int $ttlSeconds, callable $producer) {
        $hit = cache_get($key);
        if ($hit !== null) {
            return $hit;
        }
        $value = $producer();
        cache_set($key, $value, $ttlSeconds);
        return $value;
    }
}

if (!function_exists('cache_path')) {
    function cache_path(string $key): string {
        $safe = preg_replace('/[^a-zA-Z0-9_\-]/', '_', $key);
        return cache_dir() . '/' . $safe;
    }
}

if (!function_exists('cache_dir')) {
    /**
     * The cache folder: core/storage/cache when the web server may write there, otherwise a folder of
     * its own in the system temp dir. A deploy that ships core/storage/cache read-only (or without the
     * folder) used to switch every cache off silently, and with it every page got slow; now it keeps
     * working from /tmp and the System tab says so.
     */
    function cache_dir(): string {
        static $dir = null;
        if ($dir !== null) return $dir;
        if (defined('MODULAR_PATH') && is_dir(MODULAR_PATH . '/core/storage')) {
            $d = MODULAR_PATH . '/core/storage/cache';
            if (!is_dir($d)) @mkdir($d, 0775, true);
            if (is_dir($d) && is_writable($d)) return $dir = $d;
        }
        $d = sys_get_temp_dir() . '/modular_cache' . (defined('MODULAR_PATH') ? '_' . substr(sha1(MODULAR_PATH), 0, 8) : '');
        if (!is_dir($d)) @mkdir($d, 0700, true);
        return $dir = $d;
    }
}

if (!function_exists('cache_dir_is_fallback')) {
    /** True when the cache lives in the temp dir because core/storage/cache cannot be written. */
    function cache_dir_is_fallback(): bool {
        return defined('MODULAR_PATH') && strpos(cache_dir(), MODULAR_PATH . '/') !== 0;
    }
}
