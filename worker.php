<?php

declare(strict_types=1);

/**
 * FrankenPHP worker mode entry point (optional, for maximum throughput).
 *
 * The framework boots once and serves many requests from memory:
 *   frankenphp php-server --root public --worker worker.php
 *
 * App::handle() resets all per-request state. Avoid storing request data in static
 * properties or globals inside your own code when you enable this mode.
 */

ignore_user_abort(true);

require __DIR__ . '/_core/bootstrap.php';

if (!function_exists('frankenphp_handle_request')) {
    // Not running under FrankenPHP: behave like the classic front controller.
    Core\App::run();
    return;
}

$maxRequests = (int) ($_SERVER['MAX_REQUESTS'] ?? getenv('MAX_REQUESTS') ?: 1000);
$handler = static function (): void {
    Core\App::handle();
};

for ($served = 0; $maxRequests <= 0 || $served < $maxRequests; $served++) {
    $keepRunning = frankenphp_handle_request($handler);
    gc_collect_cycles();
    if (!$keepRunning) {
        break;
    }
}
