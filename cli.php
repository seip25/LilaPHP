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

require __DIR__ . '/_core/bootstrap.php';

use Core\Config;

/*
 * The site may run on FrankenPHP's own PHP while the system `php` lacks extensions
 * (pdo_sqlite, mbstring...). In that case re-run this command with `frankenphp php-cli`,
 * so CLI commands (migrate, backups, workers) use the same PHP and extensions as the site.
 */
(static function (array $argv): void {
    $command = strtolower((string) ($argv[1] ?? ''));
    if (getenv('LILA_PHP_CMD') !== false || in_array($command, ['dev', 'serve', 'help', ''], true) || in_array('--system-php', $argv, true)) {
        return;
    }
    $driver = ['sqlite' => 'pdo_sqlite', 'mysql' => 'pdo_mysql', 'pgsql' => 'pdo_pgsql'][Config::$DB_TYPE] ?? 'pdo_sqlite';
    $missing = array_values(array_filter(['pdo', $driver, 'mbstring'], static fn (string $e): bool => !extension_loaded($e)));
    if ($missing === []) {
        return;
    }
    $franken = trim((string) @shell_exec('command -v frankenphp 2>/dev/null'));
    if ($franken === '' || \Cli\Doctor::frankenphpMissingExtensions($franken) !== []) {
        return; // nothing better available: the command reports the real error
    }
    $prefix = escapeshellarg($franken) . ' php-cli';
    fwrite(STDERR, "\033[2m› PHP del sistema sin " . implode(', ', $missing) . ": usando el PHP de FrankenPHP ({$franken})\033[0m\n");
    putenv('LILA_PHP_CMD=' . $prefix);
    passthru($prefix . ' ' . implode(' ', array_map('escapeshellarg', $argv)), $code);
    exit((int) $code);
})($argv);

$args = array_slice($argv, 1);
$command = strtolower((string) (array_shift($args) ?? 'help'));

$commands = [
    // Development
    'dev' => [\Cli\Dev::class, 'Servidor de desarrollo con hot reload (php -S)', 'Development server with hot reload (php -S)'],
    'serve' => [\Cli\Serve::class, 'Servidor (FrankenPHP si está instalado, si no php -S)', 'Server (FrankenPHP when installed, php -S otherwise)'],
    'routes' => [\Cli\Routes::class, 'Lista páginas y rutas', 'List pages and routes'],
    'make' => [\Cli\Make::class, 'Generadores: page, route, api, model, component, middleware, job, crud', 'Generators: page, route, api, model, component, middleware, job, crud'],
    // Database
    'migrate' => [\Cli\Migrate::class, 'Crea/actualiza tablas desde los modelos [--fresh]', 'Create/update tables from models [--fresh]'],
    'seed' => [\Cli\Seed::class, 'Ejecuta app/seeders/*.php', 'Run app/seeders/*.php'],
    'db:switch' => [\Cli\DbSwitch::class, 'Cambia el driver: sqlite | mysql | pgsql', 'Switch driver: sqlite | mysql | pgsql'],
    'db:backup' => [\Cli\Backup::class, 'Backup en caliente de la base [--keep=14]', 'Online database backup [--keep=14]'],
    // Production
    'deploy:setup' => [\Cli\Deploy::class, 'Asistente de deploy: systemd + Nginx + HTTPS (Linux)', 'Guided deploy: systemd + Nginx + HTTPS (Linux)'],
    'deploy:status' => [\Cli\DeployManage::class, 'Estado del servicio, puerto y logs de esta app', 'Service status, port and logs of this app'],
    'deploy:restart' => [\Cli\DeployManage::class, 'Reinicia el servicio de esta app (y su worker)', 'Restart this app\'s service (and its worker)'],
    'deploy:stop' => [\Cli\DeployManage::class, 'Detiene el servicio de esta app', 'Stop this app\'s service'],
    'deploy:start' => [\Cli\DeployManage::class, 'Inicia el servicio de esta app', 'Start this app\'s service'],
    'deploy:logs' => [\Cli\DeployManage::class, 'Logs en vivo (journalctl) [--lines=100]', 'Live logs (journalctl) [--lines=100]'],
    'deploy:remove' => [\Cli\DeployManage::class, 'Quita servicios, sitio Nginx y (opcional) el certificado. No borra archivos', 'Remove services, Nginx site and (optional) certificate. Keeps files'],
    'deploy:update' => [\Cli\DeployUpdate::class, 'Actualiza: git pull, migrate, optimize, reinicia SOLO esta app', 'Update: git pull, migrate, optimize, restart ONLY this app'],
    'optimize' => [\Cli\Optimize::class, 'Compila .env y limpia cachés', 'Compile .env and clear caches'],
    'cache:clear' => [\Cli\Optimize::class, 'Limpia cachés [--expired]', 'Clear caches [--expired]'],
    'key:generate' => [\Cli\KeyGen::class, 'Genera APP_KEY', 'Generate APP_KEY'],
    'css:build' => [\Cli\CssBuild::class, 'Compila Tailwind con el binario standalone (sin Node) [--watch]', 'Compile Tailwind with the standalone binary (no Node) [--watch]'],
    'sitemap' => [\Cli\Sitemap::class, 'Genera public/sitemap.xml desde app/pages', 'Generate public/sitemap.xml from app/pages'],
    'robots' => [\Cli\Robots::class, 'Genera public/robots.txt', 'Generate public/robots.txt'],
    'doctor' => [\Cli\Doctor::class, 'Diagnóstico del proyecto y del servidor', 'Project and server diagnostics'],
    // Builds
    'build:binary' => [\Cli\BuildBinary::class, 'Empaqueta la app en un binario (FrankenPHP embed)', 'Package the app as a single binary (FrankenPHP embed)'],
    'desktop:init' => [\Cli\DesktopInit::class, 'Crea el proyecto de escritorio (Tauri + PHP sidecar + SQLite)', 'Scaffold the desktop app (Tauri + PHP sidecar + SQLite)'],
    'desktop:build' => [\Cli\DesktopInit::class, 'Empaqueta el instalador de escritorio (cargo tauri build)', 'Build the desktop installer (cargo tauri build)'],
    // Background
    'task:work' => [\Cli\TaskWork::class, 'Procesa la cola de tareas [--max=N]', 'Process the job queue [--max=N]'],
    'task:run' => [\Cli\TaskWork::class, 'Ejecuta una tarea: task:run <job> [json]', 'Run one job: task:run <job> [json]'],
    'ws:serve' => [\Cli\WsServe::class, 'Servidor WebSocket (requiere workerman/workerman)', 'WebSocket server (requires workerman/workerman)'],
    'benchmark' => [\Cli\Benchmark::class, 'Prueba de carga [--url= --concurrency= --duration=]', 'Load test [--url= --concurrency= --duration=]'],
];

$aliases = [
    'health' => 'doctor',
    'backup' => 'db:backup',
    'deploy' => 'deploy:setup',
    'build' => 'build:binary',
    'db' => 'db:switch',
    'sqlite' => 'db:switch',
    'mysql' => 'db:switch',
];

if ($command === 'sqlite' || $command === 'mysql') {
    array_unshift($args, $command);
}
if (str_starts_with($command, 'make:')) {
    array_unshift($args, substr($command, 5));
    $command = 'make';
}
$command = $aliases[$command] ?? $command;

if (isset($commands[$command])) {
    $class = $commands[$command][0];
    exit((new $class())->run($args));
}

$en = Config::$APP_LANG === 'en';

if (!in_array($command, ['help', '--help', '-h', 'list'], true)) {
    fwrite(STDERR, "\033[31m" . ($en ? "Unknown command `{$command}`." : "Comando desconocido `{$command}`.") . "\033[0m\n\n");
}

echo "\n\033[1;35m🌸 LilaPHP " . LILAPHP_VERSION . "\033[0m\n\n";
echo "\033[33m" . ($en ? 'Usage' : 'Uso') . ":\033[0m php cli.php <command> [options]\n\n";
foreach ($commands as $name => [$class, $es, $enText]) {
    printf("  \033[36m%-16s\033[0m %s\n", $name, $en ? $enText : $es);
}
echo "\n" . ($en ? 'Examples' : 'Ejemplos') . ":\n";
echo "  php cli.php dev\n  php cli.php make:page clientes/[id]\n  php cli.php make:crud Cliente\n  sudo php cli.php deploy:setup\n\n";
exit(in_array($command, ['help', '--help', '-h', 'list'], true) ? 0 : 1);
