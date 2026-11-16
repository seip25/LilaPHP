<?php

declare(strict_types=1);

/**
 * LilaPHP front controller.
 *
 * Document root = public/. Works with:
 *   php -S 127.0.0.1:8000 -t public public/index.php   (php cli.php dev)
 *   frankenphp php-server --root public                 (php cli.php serve)
 *   Nginx + php-fpm / Apache                            (root → public/)
 */

// Built-in server: let it serve real static files (css, js, images...) directly.
if (PHP_SAPI === 'cli-server') {
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    $file = __DIR__ . (is_string($path) ? rawurldecode($path) : '/');
    if ($path !== '/' && is_file($file) && !str_ends_with(strtolower($file), '.php')) {
        return false;
    }
}

require dirname(__DIR__) . '/_core/bootstrap.php';

Core\App::run();
