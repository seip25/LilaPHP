<?php

declare(strict_types=1);

/**
 * Optional OPcache preload (php-fpm). Add to php.ini:
 *   opcache.preload=/path/to/project/app/preload.php
 *   opcache.preload_user=www-data
 *
 * Not needed with FrankenPHP worker mode (the app already stays in memory).
 */

$root = dirname(__DIR__);

foreach (glob($root . '/_core/*.php') ?: [] as $file) {
    if (!str_ends_with($file, 'bootstrap.php')) {
        opcache_compile_file($file);
    }
}

foreach (['/app/models', '/app/middleware', '/app/services'] as $dir) {
    foreach (glob($root . $dir . '/*.php') ?: [] as $file) {
        opcache_compile_file($file);
    }
}
