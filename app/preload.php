<?php

declare(strict_types=1);

/**
 * OPcache Preload Script for LilaPHP Production Mode.
 *
 * Pre-compiles framework core, models, and view templates directly into OPcache
 * shared memory across all PHP-FPM workers, eliminating disk I/O and parse
 * overhead on every request.
 */

$coreDir   = dirname(__DIR__) . '/_core';
$appDir    = __DIR__;
$modelsDir = $appDir . '/models';
$viewsDir  = $appDir . '/views';

$coreFiles = [
    "{$coreDir}/Config.php",
    "{$coreDir}/helpers.php",
    "{$coreDir}/Database.php",
    "{$coreDir}/Request.php",
    "{$coreDir}/Response.php",
    "{$coreDir}/View.php",
    "{$coreDir}/Cache.php",
    "{$coreDir}/Validate.php",
    "{$coreDir}/Security.php",
    "{$coreDir}/Logger.php",
    "{$coreDir}/Dispatcher.php",
    "{$coreDir}/Upload.php",
    "{$coreDir}/Task.php",
    "{$coreDir}/Http.php",
    "{$coreDir}/AI.php",
    "{$coreDir}/Event.php",
    "{$coreDir}/Jwt.php",
    "{$coreDir}/bootstrap.php",
];

foreach ($coreFiles as $file) {
    if (file_exists($file)) {
        opcache_compile_file($file);
    }
}

if (is_dir($modelsDir)) {
    $models = glob("{$modelsDir}/*.php");
    if (is_array($models)) {
        foreach ($models as $modelFile) {
            if (file_exists($modelFile)) {
                opcache_compile_file($modelFile);
            }
        }
    }
}

$locales = glob("{$coreDir}/locales/*.php");
if (is_array($locales)) {
    foreach ($locales as $localeFile) {
        if (file_exists($localeFile)) {
            opcache_compile_file($localeFile);
        }
    }
}

if (is_dir($viewsDir)) {
    $viewFiles = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($viewsDir, RecursiveDirectoryIterator::SKIP_DOTS)
    );
    foreach ($viewFiles as $viewFile) {
        if ($viewFile->isFile() && $viewFile->getExtension() === 'php') {
            opcache_compile_file($viewFile->getRealPath());
        }
    }
}
