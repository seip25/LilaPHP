<?php

declare(strict_types=1);

namespace Core;

/**
 * Multi-driver cache: `apcu` (shared RAM), `redis`, `file` (storage/cache/data) and `memory` (per process).
 *
 * The default driver is CACHE_DRIVER from .env (`file` if unset). A driver that is not available
 * falls back to `file`, so cached data is always shared between requests and processes.
 * Redis is only contacted when it is explicitly configured (CACHE_DRIVER=redis or driver: 'redis').
 *
 * @link https://seip25.github.io/LilaPHP/reference.html#cache
 */
class Cache
{
    private static ?\Redis $redisInstance = null;
    private static bool $redisAttempted = false;
    /** @var array<string, array{data: mixed, expire: int}> */
    private static array $memory = [];

    /**
     * Returns the cached value or computes, stores and returns it.
     *
     * @param string $key Name of the entry.
     * @param int $ttl Lifetime in seconds (0 = never expires).
     * @param callable $callback Computes the value when it is not cached.
     * @param string|null $driver file, apcu, redis or memory. Default: CACHE_DRIVER.
     * @return mixed
     *
     * @example
     * ```php
     * $rate = Cache::remember('dolar', 600, fn () => Http::get('https://api.ejemplo/dolar')['json']);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#cache
     */
    public static function remember(string $key, int $ttl, callable $callback, ?string $driver = null): mixed
    {
        $hit = self::get($key, $miss = new \stdClass(), $driver);
        if ($hit !== $miss) {
            return $hit;
        }
        $value = $callback();
        self::set($key, $value, $ttl, $driver);
        return $value;
    }

    /**
     * @param string $key Name of the entry.
     * @param callable $callback Computes the value when it is not cached.
     * @param int $ttl Lifetime in seconds (0 = never expires).
     * @return mixed
     * @deprecated Use remember(). APCu/RAM tier.
     *
     * @example
     * ```php
     * $rate = Cache::api('dolar', fn () => Http::get('https://api.ejemplo/dolar')['json'], 600);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#cache
     */
    public static function api(string $key, callable $callback, int $ttl = 300): mixed
    {
        return self::remember($key, $ttl, $callback, 'apcu');
    }

    /**
     * @param string $key Name of the entry.
     * @param callable $callback Computes the value when it is not cached.
     * @param int $ttl Lifetime in seconds (0 = never expires).
     * @return mixed
     * @deprecated Use remember(). Redis tier with fallback.
     *
     * @example
     * ```php
     * $total = Cache::db('total-ventas', fn () => DB::fetchColumn('SELECT SUM(total) FROM sales'));
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#cache
     */
    public static function db(string $key, callable $callback, int $ttl = 300): mixed
    {
        return self::remember($key, $ttl, $callback, 'redis');
    }

    /**
     * Reads a value from the cache.
     *
     * @param string $key Name of the entry.
     * @param mixed $default Returned when the entry does not exist or expired.
     * @param string|null $driver file, apcu, redis or memory. Default: CACHE_DRIVER.
     * @return mixed
     *
     * @example
     * ```php
     * Cache::get('clave', 'default');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#cache
     */
    public static function get(string $key, mixed $default = null, ?string $driver = null): mixed
    {
        switch (self::resolve($driver)) {
            case 'apcu':
                $value = apcu_fetch($key, $ok);
                return $ok ? $value : $default;
            case 'redis':
                try {
                    $raw = self::getRedis()?->get($key);
                    if (is_string($raw)) {
                        $value = @unserialize($raw, ['allowed_classes' => false]);
                        return $value === false && $raw !== serialize(false) ? $default : $value;
                    }
                    return $default;
                } catch (\Throwable $e) {
                    Logger::warning('Redis get failed: ' . $e->getMessage());
                    return self::fileGet($key, $default);
                }
            case 'memory':
                $item = self::$memory[$key] ?? null;
                if ($item !== null && ($item['expire'] === 0 || $item['expire'] > time())) {
                    return $item['data'];
                }
                return $default;
            default:
                return self::fileGet($key, $default);
        }
    }

    /**
     * Stores a value. TTL 0 = no expiration.
     *
     * @param string $key Name of the entry.
     * @param mixed $value Any serializable value.
     * @param int $ttl Lifetime in seconds (0 = never expires).
     * @param string|null $driver file, apcu, redis or memory. Default: CACHE_DRIVER.
     * @return bool
     *
     * @example
     * ```php
     * Cache::set('clave', $valor, 300);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#cache
     */
    public static function set(string $key, mixed $value, int $ttl = 300, ?string $driver = null): bool
    {
        switch (self::resolve($driver)) {
            case 'apcu':
                return apcu_store($key, $value, max(0, $ttl));
            case 'redis':
                try {
                    $redis = self::getRedis();
                    if ($redis !== null) {
                        $payload = serialize($value);
                        return (bool) ($ttl > 0 ? $redis->setex($key, $ttl, $payload) : $redis->set($key, $payload));
                    }
                } catch (\Throwable $e) {
                    Logger::warning('Redis set failed: ' . $e->getMessage());
                }
                return self::fileSet($key, $value, $ttl);
            case 'memory':
                self::$memory[$key] = ['data' => $value, 'expire' => $ttl > 0 ? time() + $ttl : 0];
                return true;
            default:
                return self::fileSet($key, $value, $ttl);
        }
    }

    /**
     * Atomically increments a counter (rate limits, stats) and returns the new value.
     *
     * @param string $key Name of the entry.
     * @param int $ttl Lifetime of the counter, set by the first increment.
     * @param string|null $driver file, apcu, redis or memory. Default: CACHE_DRIVER.
     * @return int
     *
     * @example
     * ```php
     * if (Cache::increment('export:' . Auth::id(), 60) > 5) { abort(429); }
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#cache
     */
    public static function increment(string $key, int $ttl = 60, ?string $driver = null): int
    {
        $resolved = self::resolve($driver);

        if ($resolved === 'apcu') {
            apcu_add($key, 0, $ttl);
            $value = apcu_inc($key, 1, $ok);
            return $ok ? (int) $value : 1;
        }

        if ($resolved === 'redis' && ($redis = self::getRedis()) !== null) {
            try {
                $value = (int) $redis->incr($key);
                if ($value === 1) {
                    $redis->expire($key, $ttl);
                }
                return $value;
            } catch (\Throwable) {
            }
        }

        if ($resolved === 'memory') {
            $current = (int) self::get($key, 0, 'memory');
            self::set($key, $current + 1, $ttl, 'memory');
            return $current + 1;
        }

        // File driver: lock the file during read-modify-write.
        $file = self::filePath($key);
        $fh = @fopen($file, 'c+');
        if ($fh === false) {
            return 1;
        }
        flock($fh, LOCK_EX);
        $data = @unserialize((string) stream_get_contents($fh), ['allowed_classes' => false]);
        $count = (is_array($data) && ($data['expire'] === 0 || $data['expire'] >= time())) ? (int) $data['payload'] + 1 : 1;
        $expire = (is_array($data) && $count > 1) ? (int) $data['expire'] : time() + $ttl;
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, serialize(['expire' => $expire, 'payload' => $count]));
        flock($fh, LOCK_UN);
        fclose($fh);
        return $count;
    }

    /**
     * Removes one entry from every tier.
     *
     * @param string $key Name of the entry.
     * @param string|null $driver file, apcu, redis or memory. Default: CACHE_DRIVER.
     *
     * @example
     * ```php
     * Cache::delete('clave');
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#cache
     */
    public static function delete(string $key, ?string $driver = null): void
    {
        $resolved = self::resolve($driver);
        if ($resolved === 'apcu') {
            apcu_delete($key);
        } elseif ($resolved === 'redis') {
            try {
                self::getRedis()?->del($key);
            } catch (\Throwable) {
            }
        }
        unset(self::$memory[$key]);
        $file = self::filePath($key, false);
        if (is_file($file)) {
            @unlink($file);
        }
    }

    /**
     * Flushes every cache tier owned by this app.
     *
     * @example
     * ```php
     * Cache::clear();
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#cache
     */
    public static function clear(): void
    {
        if (function_exists('apcu_clear_cache') && self::apcuEnabled()) {
            apcu_clear_cache();
        }
        self::$memory = [];

        if (Config::$CACHE_DRIVER === 'redis' && ($redis = self::getRedis()) !== null) {
            try {
                // Only delete this app's keys (several apps may share one Redis).
                $prefix = (string) $redis->getOption(\Redis::OPT_PREFIX);
                $redis->setOption(\Redis::OPT_PREFIX, '');
                $keys = $redis->keys($prefix . '*');
                if ($keys) {
                    $redis->del($keys);
                }
                $redis->setOption(\Redis::OPT_PREFIX, $prefix);
            } catch (\Throwable) {
            }
        }

        foreach (glob(Config::storage('cache/data') . '/*.cache') ?: [] as $file) {
            @unlink($file);
        }
    }

    /**
     * Alias of clear().
     *
     * @return bool Always true.
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#cache
     */
    public static function flush(): bool
    {
        self::clear();
        return true;
    }

    /**
     * Removes expired file cache entries (run from cron or `php cli.php cache:clear --expired`).
     *
     * @return int Number of files removed.
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#cache
     */
    public static function prune(): int
    {
        $removed = 0;
        foreach (glob(Config::storage('cache/data') . '/*.cache') ?: [] as $file) {
            $data = @unserialize((string) @file_get_contents($file), ['allowed_classes' => false]);
            if (!is_array($data) || ($data['expire'] !== 0 && $data['expire'] < time())) {
                @unlink($file) && $removed++;
            }
        }
        return $removed;
    }

    // ------------------------------------------------------------------
    // File driver
    // ------------------------------------------------------------------

    /**
     * Writes to the file driver, whatever CACHE_DRIVER says.
     *
     * @param string $key Name of the entry.
     * @param mixed $value Any serializable value.
     * @param int $ttl Lifetime in seconds (0 = never expires).
     * @return bool
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#cache
     */
    public static function fileSet(string $key, mixed $value, int $ttl = 300): bool
    {
        $file = self::filePath($key);
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $data = serialize(['expire' => $ttl > 0 ? time() + $ttl : 0, 'payload' => $value]);
        if (@file_put_contents($tmp, $data) === false) {
            return false;
        }
        return @rename($tmp, $file);
    }

    /**
     * Reads from the file driver, whatever CACHE_DRIVER says.
     *
     * @param string $key Name of the entry.
     * @param mixed $default Returned when the entry does not exist or expired.
     * @return mixed
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#cache
     */
    public static function fileGet(string $key, mixed $default = null): mixed
    {
        $file = self::filePath($key, false);
        $raw = is_file($file) ? @file_get_contents($file) : false;
        if ($raw === false) {
            return $default;
        }
        $data = @unserialize($raw, ['allowed_classes' => false]);
        if (!is_array($data) || !array_key_exists('payload', $data)) {
            return $default;
        }
        if ($data['expire'] !== 0 && $data['expire'] < time()) {
            @unlink($file);
            return $default;
        }
        return $data['payload'];
    }

    /**
     * File that stores a key. Creates the folder when needed.
     *
     * @param string $key Name of the entry.
     * @param bool $ensureDir
     * @return string
     */
    private static function filePath(string $key, bool $ensureDir = true): string
    {
        $dir = Config::storage('cache/data');
        if ($ensureDir && !is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        return $dir . '/' . md5($key) . '.cache';
    }

    // ------------------------------------------------------------------
    // Drivers
    // ------------------------------------------------------------------

    /**
     * Resolves the effective driver, falling back to `file` when one is unavailable.
     *
     * @param string|null $driver file, apcu, redis or memory. Default: CACHE_DRIVER.
     * @return string Driver that will really be used (falls back to file).
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#cache
     */
    public static function resolve(?string $driver = null): string
    {
        $driver = strtolower($driver ?? Config::$CACHE_DRIVER);

        if ($driver === 'auto') {
            return self::apcuEnabled() ? 'apcu' : 'file';
        }
        if ($driver === 'apcu') {
            return self::apcuEnabled() ? 'apcu' : 'file';
        }
        if ($driver === 'redis') {
            return self::getRedis() !== null ? 'redis' : 'file';
        }
        if ($driver === 'memory') {
            return 'memory';
        }
        return 'file';
    }

    /**
     * True when the APCu extension is loaded and enabled.
     *
     * @return bool
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#cache
     */
    public static function apcuEnabled(): bool
    {
        static $enabled = null;
        return $enabled ??= function_exists('apcu_enabled') && apcu_enabled();
    }

    /**
     * Lazily connects to Redis (once per process). Returns null when unavailable.
     *
     * @return \Redis|null Connection shared by the process, or null when Redis is not available.
     *
     * @link https://seip25.github.io/LilaPHP/reference.html#cache
     */
    public static function getRedis(): ?\Redis
    {
        if (self::$redisInstance !== null) {
            return self::$redisInstance;
        }
        if (self::$redisAttempted || !class_exists(\Redis::class)) {
            return null;
        }
        self::$redisAttempted = true;

        try {
            $redis = new \Redis();
            if (!@$redis->connect(Config::$REDIS_HOST, Config::$REDIS_PORT, 0.5)) {
                return null;
            }
            if (Config::$REDIS_PASSWORD !== '') {
                $redis->auth(Config::$REDIS_PASSWORD);
            }
            $prefix = (string) Config::get('REDIS_PREFIX', 'lila:' . substr(md5(Config::$DIR_PROJECT), 0, 6) . ':');
            $redis->setOption(\Redis::OPT_PREFIX, $prefix);
            return self::$redisInstance = $redis;
        } catch (\Throwable $e) {
            Logger::warning('Redis connection failed: ' . $e->getMessage());
            return null;
        }
    }
}
