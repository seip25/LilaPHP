<?php

declare(strict_types=1);

/**
 * LilaPHP bootstrap: autoloader, helpers, configuration and error handling.
 * Safe to include more than once.
 */

if (defined('LILAPHP_BOOTSTRAPPED')) {
    return;
}
define('LILAPHP_BOOTSTRAPPED', true);
define('LILAPHP_VERSION', '2.4.0');

if (PHP_VERSION_ID < 80300) {
    error_log('LilaPHP requires PHP 8.3 or newer.');
    echo 'LilaPHP requires PHP 8.3 or newer.';
    exit(1);
}

$__lilaPackage = dirname(__DIR__);
if (defined('LILA_ROOT') && is_string(LILA_ROOT) && LILA_ROOT !== '') {
    $__lilaProject = rtrim(LILA_ROOT, '/\\');
} elseif (str_ends_with(str_replace('\\', '/', $__lilaPackage), '/vendor/seip25/lila-php')) {
    $__lilaProject = dirname($__lilaPackage, 3);
} else {
    $__lilaProject = $__lilaPackage;
}

if (is_file($__lilaProject . '/vendor/autoload.php')) {
    require_once $__lilaProject . '/vendor/autoload.php';
} elseif (is_file($__lilaPackage . '/vendor/autoload.php')) {
    require_once $__lilaPackage . '/vendor/autoload.php';
}

/**
 * Namespace → directory map (PSR-4 style, no Composer required).
 */
spl_autoload_register(static function (string $class) use ($__lilaProject): void {
    static $map = null;
    $map ??= [
        'Core\\' => __DIR__ . '/',
        'Cli\\' => __DIR__ . '/cli/',
        'Models\\' => $__lilaProject . '/app/models/',
        'Services\\' => $__lilaProject . '/app/services/',
        'Middleware\\' => $__lilaProject . '/app/middleware/',
        'Sockets\\' => $__lilaProject . '/app/sockets/',
        'App\\' => $__lilaProject . '/app/',
    ];

    foreach ($map as $prefix => $dir) {
        if (str_starts_with($class, $prefix)) {
            $file = $dir . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($file)) {
                require $file;
            }
            return;
        }
    }
});

require_once __DIR__ . '/helpers.php';

if (!class_exists('DB', false)) {
    class_alias(\Core\Database::class, 'DB');
}
if (!class_exists('AI', false)) {
    class_alias(\Core\AI::class, 'AI');
}
if (!is_file($__lilaProject . '/app/models/BaseModel.php') && !class_exists('Models\\BaseModel', false)) {
    class_alias(\Core\Model::class, 'Models\\BaseModel');
}

\Core\Config::load();

date_default_timezone_set((string) \Core\Config::get('APP_TIMEZONE', date_default_timezone_get() ?: 'UTC'));

error_reporting(E_ALL);
ini_set('display_errors', PHP_SAPI === 'cli' ? '1' : '0');
ini_set('log_errors', '1');

/**
 * Warnings and notices become exceptions (caught by App and rendered as 500 pages).
 * Deprecations are ignored so a PHP upgrade never breaks a running site.
 */
set_error_handler(static function (int $level, string $message, string $file = '', int $line = 0): bool {
    if (!(error_reporting() & $level) || in_array($level, [E_DEPRECATED, E_USER_DEPRECATED], true)) {
        return false;
    }
    throw new \ErrorException($message, 0, $level, $file, $line);
});

set_exception_handler(static function (\Throwable $e): void {
    if ($e instanceof \Core\HaltResponse) {
        return;
    }
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, "\033[31m[" . get_class($e) . '] ' . $e->getMessage() . "\033[0m\n  at " . $e->getFile() . ':' . $e->getLine() . "\n");
        if (\Core\Config::$DEBUG) {
            fwrite(STDERR, $e->getTraceAsString() . "\n");
        }
        exit(1);
    }
    \Core\App::renderException($e);
});

register_shutdown_function(static function (): void {
    $error = error_get_last();
    if ($error !== null && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        \Core\Logger::error('Fatal: ' . $error['message'], ['file' => $error['file'] . ':' . $error['line']]);
    }
});

unset($__lilaPackage, $__lilaProject);
