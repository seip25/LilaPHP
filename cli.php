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
