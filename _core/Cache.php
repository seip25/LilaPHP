<?php

declare(strict_types=1);

namespace Core;

/**
 * Multi-driver cache: `apcu` (shared RAM), `redis`, `file` (storage/cache/data) and `memory` (per process).
 *
 * The default driver is CACHE_DRIVER from .env (`file` if unset). A driver that is not available
 * falls back to `file`, so cached data is always shared between requests and processes.
 * Redis is only contacted when it is explicitly configured (CACHE_DRIVER=redis or driver: 'redis').
 */
class Cache
{
    private static ?\Redis $redisInstance = null;
    private static bool $redisAttempted = false;
    /** @var array<string, array{data: mixed, expire: int}> */
    private static array $memory = [];

    /**
     * Returns the cached value or computes, stores and returns it.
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

    /** @deprecated Use remember(). APCu/RAM tier. */
    public static function api(string $key, callable $callback, int $ttl = 300): mixed
    {
        return self::remember($key, $ttl, $callback, 'apcu');
    }

    /** @deprecated Use remember(). Redis tier with fallback. */
    public static function db(string $key, callable $callback, int $ttl = 300): mixed
    {
        return self::remember($key, $ttl, $callback, 'redis');
    }

    public static function get(string $key, mixed $default = null, ?string $driver = null): mixed
    {
        switch (self::resolve($driver)) {
            case 'apcu':
                $value = apcu_fetch(self::apcuKey($key), $ok);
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
     */
    public static function set(string $key, mixed $value, int $ttl = 300, ?string $driver = null): bool
    {
        switch (self::resolve($driver)) {
            case 'apcu':
                return apcu_store(self::apcuKey($key), $value, max(0, $ttl));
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
     */
    public static function increment(string $key, int $ttl = 60, ?string $driver = null): int
    {
        $resolved = self::resolve($driver);

        if ($resolved === 'apcu') {
            $apcuKey = self::apcuKey($key);
            apcu_add($apcuKey, 0, $ttl);
            $value = apcu_inc($apcuKey, 1, $ok);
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

    public static function delete(string $key, ?string $driver = null): void
    {
        $resolved = self::resolve($driver);
        if ($resolved === 'apcu') {
            apcu_delete(self::apcuKey($key));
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
     */
    public static function clear(): void
    {
        if (self::apcuEnabled()) {
            // Only this app's keys: every PHP-FPM pool of the server shares one APCu memory.
            apcu_delete(new \APCUIterator('/^' . preg_quote(self::apcuKey(''), '/') . '/', APC_ITER_KEY));
        }
        self::$memory = [];

        if (Config::$CACHE_DRIVER === 'redis' && ($redis = self::getRedis()) !== null) {
            try {
                // Only delete this app's keys (several apps may share one Redis).
                $prefix = (string) $redis->getOption(\Redis::OPT_PREFIX);
                $redis->setOption(\Redis::OPT_PREFIX, '');
                $keys = array_filter(
                    (array) $redis->keys($prefix . '*'),
                    static fn (string $k): bool => !in_array(substr($k, strlen($prefix)), Task::REDIS_KEYS, true) // queued jobs are not cache
                );
                if ($keys) {
                    $redis->del(array_values($keys));
                }
                $redis->setOption(\Redis::OPT_PREFIX, $prefix);
            } catch (\Throwable) {
            }
        }

        foreach (glob(Config::storage('cache/data') . '/*.cache') ?: [] as $file) {
            @unlink($file);
        }
    }

    public static function flush(): bool
    {
        self::clear();
        return true;
    }

    /**
     * Removes expired file cache entries (run from cron or `php cli.php cache:clear --expired`).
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
     * APCu is shared by every PHP-FPM pool under the same master process: without a prefix, an app would read
     * (and overwrite) what another one cached.
     */
    private static function apcuKey(string $key): string
    {
        static $prefix = null;
        $prefix ??= 'lila:' . md5(Config::appPath()) . ':';
        return $prefix . $key;
    }

    public static function apcuEnabled(): bool
    {
        static $enabled = null;
        return $enabled ??= function_exists('apcu_enabled') && apcu_enabled();
    }

    /**
     * Lazily connects to Redis (once per process). Returns null when unavailable.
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
            $prefix = (string) Config::get('REDIS_PREFIX', 'lila:' . substr(md5(Config::appPath()), 0, 6) . ':');
            $redis->setOption(\Redis::OPT_PREFIX, $prefix);
            return self::$redisInstance = $redis;
        } catch (\Throwable $e) {
            Logger::warning('Redis connection failed: ' . $e->getMessage());
            return null;
        }
    }
}
