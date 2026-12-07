#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * LilaPHP CLI — `php cli.php help`
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

if (!defined('LILA_ROOT')) {
    define('LILA_ROOT', __DIR__);
}

$bootstrap = is_file(__DIR__ . '/_core/bootstrap.php')
    ? __DIR__ . '/_core/bootstrap.php'
    : __DIR__ . '/vendor/seip25/lila-php/_core/bootstrap.php';

if (!is_file($bootstrap)) {
    fwrite(STDERR, "LilaPHP bootstrap not found. Run `composer install`.\n");
    exit(1);
}

require $bootstrap;

exit(\Cli\Runner::run($argv));
