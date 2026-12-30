<?php

declare(strict_types=1);

namespace Cli;

use Core\Config;

/**
 * Shared CLI entrypoint used by both `bin/lila` (Composer) and `cli.php` (standalone).
 *
 * @link https://seip25.github.io/LilaPHP/cli.html
 */
class Runner
{
    /**
     * Dispatches a CLI command and returns the exit code.
     *
     * @param array<int, string> $argv
     * @return int
     *
     * @example
     * ```php
     * exit(\Cli\Runner::run($argv));
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/cli.html
     */
    public static function run(array $argv): int
    {
        self::reexecWithFrankenPhpIfNeeded($argv);

        $args = array_slice($argv, 1);
        $command = strtolower((string) (array_shift($args) ?? 'help'));

        $commands = [
            // Project setup
            'init' => [Init::class, 'Inicializa un proyecto minimalista [--auth=none|login|full] [--framework=tailwind|bootstrap] [--theme=lila|shadcn|material|bootstrap] [--accent=<paleta>] [--icons=material|none] [--react] [--yes] · --assets: solo actualiza public/js tras composer update', 'Scaffold a minimal project [--auth=none|login|full] [--framework=tailwind|bootstrap] [--theme=lila|shadcn|material|bootstrap] [--accent=<palette>] [--icons=material|none] [--react] [--yes] · --assets: only refresh public/js after composer update'],
            'admin:init' => [AdminInit::class, 'Genera el panel /admin con métricas, caché y 2FA [--force] [--yes]', 'Scaffold the /admin panel with metrics, cache purge and 2FA [--force] [--yes]'],
            'admin:create' => [AdminCreate::class, 'Crea un usuario administrador con 2FA TOTP en CLI', 'Create an admin user with TOTP 2FA in CLI'],
            'react:init' => [ReactInit::class, 'Agrega soporte opcional de React + Vite (islas o /dashboard)', 'Add optional React + Vite support (islands or /dashboard)'],
            // Development
            'dev' => [Dev::class, 'Servidor de desarrollo con hot reload (php -S)', 'Development server with hot reload (php -S)'],
            'serve' => [Serve::class, 'Servidor (FrankenPHP si está instalado, si no php -S)', 'Server (FrankenPHP when installed, php -S otherwise)'],
            'theme' => [Theme::class, 'Cambia el tema visual [lila|shadcn|material|bootstrap] [paleta] [--framework=tailwind|bootstrap]', 'Change the UI theme [lila|shadcn|material|bootstrap] [palette] [--framework=tailwind|bootstrap]'],
            'ide' => [Ide::class, 'Autocompletado de <x-*> en VS Code (los de LilaPHP y los tuyos)', 'VS Code autocomplete for <x-*> (LilaPHP components and yours)'],
            'routes' => [Routes::class, 'Lista páginas y rutas', 'List pages and routes'],
            'make' => [Make::class, 'Generadores: page, route, api, model, component, middleware, job, crud', 'Generators: page, route, api, model, component, middleware, job, crud'],
            // Database
            'migrate' => [Migrate::class, 'Crea/actualiza tablas desde los modelos [--plan] [--fresh]', 'Create/update tables from models [--plan] [--fresh]'],
            'seed' => [Seed::class, 'Ejecuta app/seeders/*.php', 'Run app/seeders/*.php'],
            'db:switch' => [DbSwitch::class, 'Cambia el driver: sqlite | mysql | pgsql', 'Switch driver: sqlite | mysql | pgsql'],
            'db:backup' => [Backup::class, 'Backup en caliente de la base [--keep=14]', 'Online database backup [--keep=14]'],
            // Production
            'server:setup' => [ServerSetup::class, 'Prepara un servidor nuevo: PHP-FPM y extensiones, Nginx, Certbot, MySQL/PostgreSQL y Redis según tu .env [--ssh=] [--check]', 'Prepare a new server: PHP-FPM and extensions, Nginx, Certbot, MySQL/PostgreSQL and Redis from your .env [--ssh=] [--check]'],
            'deploy' => [DeployRemote::class, 'Publica la app: pide dominio y SSH la primera vez, después sube cada release [--ssh=] [--domain=] [--no-ssh] [--upgrade-php] [--yes]', 'Publish the app: asks domain and SSH the first time, then pushes each release [--ssh=] [--domain=] [--no-ssh] [--upgrade-php] [--yes]'],
            'deploy:init' => [DeployRemote::class, 'Genera la configuración del VPS sin publicar [--runtime=php-fpm|frankenphp] [--advanced] [--force]', 'Generate the VPS configuration without publishing [--runtime=php-fpm|frankenphp] [--advanced] [--force]'],
            'deploy:push' => [DeployRemote::class, 'Sube y activa una release; si no responde vuelve a la anterior [--setup] [--dry-run]', 'Upload and activate a release; reverts if it is not healthy [--setup] [--dry-run]'],
            'deploy:rollback' => [DeployRemote::class, 'Vuelve a la release anterior en el VPS [--dry-run]', 'Rollback to previous release on VPS [--dry-run]'],
            'deploy:setup' => [Deploy::class, 'Asistente en el propio servidor Linux: PHP-FPM + Nginx + HTTPS [--runtime=]', 'Wizard on the Linux server itself: PHP-FPM + Nginx + HTTPS [--runtime=]'],
            'deploy:status' => [DeployManage::class, 'Estado del servicio, puerto y logs de esta app', 'Service status, port and logs of this app'],
            'deploy:restart' => [DeployManage::class, 'Reinicia el servicio de esta app (y su worker)', 'Restart this app\'s service (and its worker)'],
            'deploy:stop' => [DeployManage::class, 'Detiene el servicio de esta app', 'Stop this app\'s service'],
            'deploy:start' => [DeployManage::class, 'Inicia el servicio de esta app', 'Start this app\'s service'],
            'deploy:logs' => [DeployManage::class, 'Logs en vivo (journalctl) [--lines=100]', 'Live logs (journalctl) [--lines=100]'],
            'deploy:stats' => [DeployManage::class, 'Picos de CPU, RAM y disco del servidor [--days=7] [--on|--off]', 'CPU, RAM and disk peaks of the server [--days=7] [--on|--off]'],
            'deploy:remove' => [DeployManage::class, 'Quita servicios, sitio Nginx y (opcional) el certificado. No borra archivos', 'Remove services, Nginx site and (optional) certificate. Keeps files'],
            'deploy:update' => [DeployUpdate::class, 'Actualiza: git pull, migrate, optimize, reinicia SOLO esta app', 'Update: git pull, migrate, optimize, restart ONLY this app'],
            'optimize' => [Optimize::class, 'Compila .env y limpia cachés', 'Compile .env and clear caches'],
            'cache:clear' => [Optimize::class, 'Limpia cachés [--expired]', 'Clear caches [--expired]'],
            'key:generate' => [KeyGen::class, 'Genera APP_KEY', 'Generate APP_KEY'],
            'css:build' => [CssBuild::class, 'Compila public/css/app.css para producción (Tailwind sin Node, o el tema Bootstrap) [--watch]', 'Compile public/css/app.css for production (Tailwind without Node, or the Bootstrap theme) [--watch]'],
            'sitemap' => [Sitemap::class, 'Genera public/sitemap.xml desde app/pages', 'Generate public/sitemap.xml from app/pages'],
            'robots' => [Robots::class, 'Genera public/robots.txt', 'Generate public/robots.txt'],
            'doctor' => [Doctor::class, 'Diagnóstico del proyecto y del servidor', 'Project and server diagnostics'],
            'test' => [Test::class, 'Ejecuta tests en tests/*Test.php [filtro]', 'Run tests in tests/*Test.php [filter]'],
            // Builds
            'build:binary' => [BuildBinary::class, 'Empaqueta la app en un binario (FrankenPHP embed)', 'Package the app as a single binary (FrankenPHP embed)'],
            'desktop:init' => [DesktopInit::class, 'Crea desktop/ [--mode=app|tauri] [--auto-login] [--start=/dashboard]', 'Scaffold desktop/ [--mode=app|tauri] [--auto-login] [--start=/dashboard]'],
            'desktop:dev' => [DesktopInit::class, 'Abre la app en modo escritorio (Edge/Chrome --app + PHP local)', 'Launch the app in desktop mode (Edge/Chrome --app + local PHP)'],
            'desktop:build' => [DesktopInit::class, 'Empaqueta la app de escritorio en dist/desktop/ [--store] [--edge] [--no-php]', 'Package the desktop app into dist/desktop/ (or Tauri)'],
            // Background
            'task:work' => [TaskWork::class, 'Procesa la cola de tareas [--max=N]', 'Process the job queue [--max=N]'],
            'task:run' => [TaskWork::class, 'Ejecuta una tarea: task:run <job> [json]', 'Run one job: task:run <job> [json]'],
            'ws:serve' => [WsServe::class, 'Servidor WebSocket (requiere workerman/workerman)', 'WebSocket server (requires workerman/workerman)'],
            'benchmark' => [Benchmark::class, 'Prueba de carga [--url= --concurrency= --duration=]', 'Load test [--url= --concurrency= --duration=]'],
        ];

        $aliases = [
            'health' => 'doctor',
            'setup' => 'server:setup',
            'backup' => 'db:backup',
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
            // `<command> --help` must describe the command, never run it (`init --help` used to scaffold files).
            if (in_array('--help', $args, true) || in_array('-h', $args, true)) {
                [, $es, $enText] = $commands[$command];
                echo "\n\033[1;35m🌸 {$command}\033[0m\n\n  " . (Config::$APP_LANG === 'en' ? $enText : $es) . "\n\n";
                return 0;
            }
            $class = $commands[$command][0];
            return (new $class())->run($args);
        }

        $en = Config::$APP_LANG === 'en';
        if (!in_array($command, ['help', '--help', '-h', 'list'], true)) {
            fwrite(STDERR, "\033[31m" . ($en ? "Unknown command `{$command}`." : "Comando desconocido `{$command}`.") . "\033[0m\n\n");
        }

        $invoked = basename((string) ($argv[0] ?? 'cli.php'));
        $bin = str_contains($invoked, 'lila') ? 'vendor/bin/lila' : 'php cli.php';

        echo "\n\033[1;35m🌸 LilaPHP " . LILAPHP_VERSION . "\033[0m\n\n";
        echo "\033[33m" . ($en ? 'Usage' : 'Uso') . ":\033[0m {$bin} <command> [options]\n\n";
        foreach ($commands as $name => [$class, $es, $enText]) {
            printf("  \033[36m%-16s\033[0m %s\n", $name, $en ? $enText : $es);
        }
        echo "\n" . ($en ? 'Examples' : 'Ejemplos') . ":\n";
        echo "  {$bin} init\n  {$bin} dev\n  {$bin} make:page clientes/[id]\n  {$bin} make:crud Cliente\n  {$bin} react:init\n  {$bin} deploy\n\n";

        return in_array($command, ['help', '--help', '-h', 'list'], true) ? 0 : 1;
    }

    /**
     * Re-runs the command with `frankenphp php-cli` when the system PHP lacks core extensions.
     *
     * @param array<int, string> $argv
     */
    private static function reexecWithFrankenPhpIfNeeded(array $argv): void
    {
        $command = strtolower((string) ($argv[1] ?? ''));
        if (getenv('LILA_PHP_CMD') !== false || in_array($command, ['dev', 'serve', 'help', 'init', ''], true) || in_array('--system-php', $argv, true)) {
            return;
        }
        $driver = ['sqlite' => 'pdo_sqlite', 'mysql' => 'pdo_mysql', 'pgsql' => 'pdo_pgsql'][Config::$DB_TYPE] ?? 'pdo_sqlite';
        $missing = array_values(array_filter(['pdo', $driver, 'mbstring'], static fn (string $e): bool => !extension_loaded($e)));
        if ($missing === []) {
            return;
        }
        $franken = trim((string) @shell_exec('command -v frankenphp 2>/dev/null'));
        if ($franken === '' || Doctor::frankenphpMissingExtensions($franken) !== []) {
            return;
        }
        $prefix = escapeshellarg($franken) . ' php-cli';
        fwrite(STDERR, "\033[2m› PHP del sistema sin " . implode(', ', $missing) . ": usando el PHP de FrankenPHP ({$franken})\033[0m\n");
        putenv('LILA_PHP_CMD=' . $prefix);
        passthru($prefix . ' ' . implode(' ', array_map('escapeshellarg', $argv)), $code);
        exit((int) $code);
    }
}
