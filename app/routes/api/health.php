<?php

declare(strict_types=1);

/**
 * GET /api/health — used by `deploy:setup` and uptime monitors.
 */

use Core\Cache;
use Core\Config;
use Core\Database;
use Core\Request;
use Core\Response;

Request::GET(function () {
    $db = ['driver' => Config::$DB_TYPE, 'connected' => false];
    try {
        Database::fetchColumn('SELECT 1');
        $db['connected'] = true;
    } catch (\Throwable $e) {
        $db['error'] = Config::$DEBUG ? $e->getMessage() : 'unavailable';
    }

    $healthy = $db['connected'];

    Response::json([
        'status' => $healthy ? 'healthy' : 'degraded',
        'time' => date('c'),
        'php' => [
            'version' => PHP_VERSION,
            'sapi' => PHP_SAPI,
            'opcache' => function_exists('opcache_get_status') && is_array(@opcache_get_status(false)),
            'memory_mb' => round(memory_get_peak_usage(true) / 1048576, 2),
        ],
        'database' => $db,
        'cache' => Cache::resolve(),
    ], $healthy ? 200 : 503, ['Cache-Control' => 'no-store']);
});
