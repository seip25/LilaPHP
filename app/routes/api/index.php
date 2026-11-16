<?php

declare(strict_types=1);

/**
 * GET /api — API overview.
 *
 * Files in app/routes map 1:1 to URLs: routes/api/users.php → /api/users,
 * routes/v2/api/products.php → /v2/api/products. Return an array to answer JSON.
 */

use Core\Config;
use Core\Request;

Request::GET(fn () => [
    'status' => 'ok',
    'app' => Config::$APP_NAME,
    'version' => LILAPHP_VERSION,
    'endpoints' => [
        'GET /api' => 'This overview',
        'GET /api/health' => 'Health check (database, cache, PHP)',
        'GET /api/users' => 'Demo resource (list)',
        'GET /api/users/{id}' => 'Demo resource (one)',
        'POST /api/users' => 'Demo resource (validate + create)',
    ],
]);
