<?php

declare(strict_types=1);

namespace Core;

/**
 * Lightweight built-in Admin panel registry, 2FA guard, and system telemetry.
 *
 * Configure in `app/admin.php`:
 *   \Core\Admin::register([
 *       'require2fa' => true,
 *       'models' => [Models\User::class => ['label' => 'Usuarios']],
 *       'links' => [['label' => 'Panel', 'url' => '/panel']],
 *       'actions' => ['backup' => ['label' => 'Backup', 'handler' => fn () => Desktop::backupDatabase('admin')]],
 *   ]);
 *
 * @link https://seip25.github.io/LilaPHP/security.html#admin-panel
 */
class Admin
{
    /** @var array<string, mixed> */
    private static array $config = [];
    private static bool $loaded = false;

    /**
     * Clears the registry (called by App on every request).
     *
     * @link https://seip25.github.io/LilaPHP/security.html#admin-panel
     */
    public static function reset(): void
    {
        self::$config = [];
        self::$loaded = false;
    }

    /**
     * @param array<string, mixed> $config
     *
     * @example
     * ```php
     * Admin::register(['require2fa' => true, 'models' => [Models\User::class => ['label' => 'Usuarios']]]);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/security.html#admin-panel
     */
    public static function register(array $config): void
    {
        self::$config = array_merge(self::$config, $config);
        self::$loaded = true;
    }

    /**
     * Active configuration: what register() received merged with the defaults.
     *
     * @return array<string, mixed>
     *
     * @link https://seip25.github.io/LilaPHP/security.html#admin-panel
     */
    public static function config(): array
    {
        if (!self::$loaded) {
            self::$loaded = true;
            $file = Config::$DIR_APP . '/admin.php';
            if (is_file($file)) {
                $ret = require $file;
                if (is_array($ret)) {
                    self::$config = array_merge(self::$config, $ret);
                }
            }
        }
        return self::$config;
    }

    /**
     * Requires authenticated admin user with active 2FA (unless `require2fa => false` or desktop loopback).
     *
     * @example
     * ```php
     * page(['middleware' => [fn () => Admin::guard()]]);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/security.html#admin-panel
     */
    public static function guard(): void
    {
        Auth::requireRole('admin', '/login');

        $cfg = self::config();
        $require2fa = (bool) ($cfg['require2fa'] ?? true);
        if (!$require2fa || Desktop::isLoopback()) {
            return;
        }

        $user = Auth::user() ?? [];
        $enabled = !empty($user['totp_enabled']);
        if (!$enabled && !empty($user['id'])) {
            try {
                $row = Database::fetch('SELECT totp_enabled FROM users WHERE id = ? LIMIT 1', [$user['id']]);
                $enabled = !empty($row['totp_enabled']);
                if ($enabled) {
                    Auth::refresh(['totp_enabled' => 1]);
                }
            } catch (\Throwable) {
            }
        }

        if (!$enabled) {
            $msg = Config::$APP_LANG === 'en'
                ? 'Enable two-factor authentication (2FA) in your profile before accessing Admin.'
                : 'Activá la autenticación en 2 pasos (2FA) en tu perfil para acceder al panel administrador.';
            Response::redirect('/profile?setup_2fa=1', 302, $msg, 'warning');
        }
    }

    /**
     * Returns CPU, RAM, Disk, PHP/OPcache/APCu, SQLite and Queue telemetry.
     *
     * @return array<string, mixed>
     *
     * @example
     * ```php
     * $cpu = Admin::metrics();
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/security.html#admin-panel
     */
    public static function metrics(): array
    {
        $load = function_exists('sys_getloadavg') ? @sys_getloadavg() : false;
        $cpu = is_array($load) ? sprintf('%.2f / %.2f / %.2f', $load[0] ?? 0, $load[1] ?? 0, $load[2] ?? 0) : (PHP_OS_FAMILY . ' · ' . (getenv('NUMBER_OF_PROCESSORS') ?: 'N/A') . ' cores');

        $ramPhp = round(memory_get_usage(true) / 1048576, 2);
        $ramPeak = round(memory_get_peak_usage(true) / 1048576, 2);
        $ramSystem = null;
        if (is_readable('/proc/meminfo')) {
            $meminfo = (string) @file_get_contents('/proc/meminfo');
            if (preg_match('/MemTotal:\s+(\d+)\s+kB/', $meminfo, $mt) && preg_match('/MemAvailable:\s+(\d+)\s+kB/', $meminfo, $ma)) {
                $totalMb = round(((int) $mt[1]) / 1024);
                $usedMb = $totalMb - round(((int) $ma[1]) / 1024);
                $ramSystem = "{$usedMb} / {$totalMb} MB";
            }
        }

        $storageDir = Config::storage();
        $diskPath = is_dir($storageDir) ? $storageDir : Config::$DIR_PROJECT;
        $free = @disk_free_space($diskPath);
        $total = @disk_total_space($diskPath);
        $disk = ($free !== false && $total !== false && $total > 0)
            ? round($free / 1073741824, 1) . ' GB libres / ' . round($total / 1073741824, 1) . ' GB'
            : 'N/A';

        $dbSizeKb = Config::$DB_TYPE === 'sqlite' && is_file(Config::$DB_FILE)
            ? round((@filesize(Config::$DB_FILE) ?: 0) / 1024, 1)
            : null;

        $opcache = false;
        if (function_exists('opcache_get_status')) {
            $st = @opcache_get_status(false);
            $opcache = is_array($st) && !empty($st['opcache_enabled']);
        }

        $pendingJobs = 0;
        $failedJobs = 0;
        try {
            $pendingJobs = Task::pending();
            $failedJobs = count(Task::failed(100));
        } catch (\Throwable) {
        }

        return [
            'cpu' => $cpu,
            'ram_php_mb' => $ramPhp,
            'ram_peak_mb' => $ramPeak,
            'ram_system' => $ramSystem,
            'disk' => $disk,
            'php_version' => PHP_VERSION,
            'sapi' => PHP_SAPI,
            'opcache' => $opcache,
            'apcu' => Cache::apcuEnabled(),
            'cache_driver' => Cache::resolve(),
            'db_type' => Config::$DB_TYPE,
            'db_size_kb' => $dbSizeKb,
            'jobs_pending' => $pendingJobs,
            'jobs_failed' => $failedJobs,
        ];
    }

    /**
     * Purges application cache, compiled `<x-*>` views, compiled `.env`, and OPcache.
     *
     * @return array<string, int|bool>
     *
     * @example
     * ```php
     * Admin::purgeCache();
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/security.html#admin-panel
     */
    public static function purgeCache(): array
    {
        $views = Template::clearCache();
        $envCleared = Config::clearCache();
        $dataCleared = Cache::flush();
        $opcacheReset = function_exists('opcache_reset') ? @opcache_reset() : false;

        return [
            'views_removed' => $views,
            'env_cleared' => $envCleared,
            'cache_cleared' => $dataCleared,
            'opcache_reset' => $opcacheReset,
        ];
    }

    /**
     * Models shown in the panel, by class name.
     *
     * @return array<string, array<string, mixed>>
     *
     * @link https://seip25.github.io/LilaPHP/security.html#admin-panel
     */
    public static function registeredModels(): array
    {
        $models = self::config()['models'] ?? [];
        return is_array($models) ? $models : [];
    }

    /**
     * Extra menu links of the panel.
     *
     * @return array<int, array<string, mixed>>
     *
     * @link https://seip25.github.io/LilaPHP/security.html#admin-panel
     */
    public static function registeredLinks(): array
    {
        $links = self::config()['links'] ?? [];
        return is_array($links) ? $links : [];
    }

    /**
     * Buttons of the panel, by action name.
     *
     * @return array<string, array<string, mixed>>
     *
     * @link https://seip25.github.io/LilaPHP/security.html#admin-panel
     */
    public static function registeredActions(): array
    {
        $actions = self::config()['actions'] ?? [];
        return is_array($actions) ? $actions : [];
    }

    /**
     * Safely reads rows for a registered Model class, hiding sensitive fields.
     *
     * @param string $modelClass Class registered in `models`.
     * @param int $limit Maximum number of rows.
     * @return array<int, array<string, mixed>>
     *
     * @example
     * ```php
     * $users = Admin::modelRows(Models\User::class, 50);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/security.html#admin-panel
     */
    public static function modelRows(string $modelClass, int $limit = 100): array
    {
        if (!class_exists($modelClass) || !is_subclass_of($modelClass, Model::class)) {
            return [];
        }
        $items = $modelClass::all('1=1 ORDER BY id DESC LIMIT ' . max(1, $limit));
        $hidden = array_flip(Auth::SENSITIVE);
        return array_map(static fn (Model $m): array => array_diff_key($m->toArray(), $hidden), $items);
    }
}
