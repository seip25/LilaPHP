<?php

declare(strict_types=1);

namespace Cli;

use Core\Config;

/**
 * `php cli.php dev [port] [--port=8000] [--host=0.0.0.0]`
 *
 * PHP built-in server with hot reload. On first run it creates `.env`, generates APP_KEY
 * and runs the migrations for SQLite, so a fresh clone works with a single command.
 *
 * @link https://seip25.github.io/LilaPHP/cli.html#desarrollo
 */
class Dev extends Command
{
    /**
     * Runs `php cli.php dev`.
     *
     * @param array $args Arguments after the command name.
     * @return int 0 when everything went well.
     *
     * @example
     * ```php
     * // php cli.php dev
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/cli.html#desarrollo
     */
    public function run(array $args): int
    {
        $port = (int) (($args[0] ?? '') !== '' && ctype_digit((string) $args[0]) ? $args[0] : ($this->option($args, 'port') ?: Config::$PORT));
        $host = (string) ($this->option($args, 'host') ?: '127.0.0.1');

        $this->banner('LilaPHP dev server');
        if (($min = Doctor::systemPhpVulnerable()) !== null) {
            $this->warning($this->t("PHP " . PHP_VERSION . " es vulnerable a PHP2Shell: actualizá a {$min}+ (no lo uses en producción).", "PHP " . PHP_VERSION . " is vulnerable to PHP2Shell: upgrade to {$min}+ (do not use it in production)."));
        }
        $this->prepareProject();

        if (Doctor::isPortOccupied($port, $host === '0.0.0.0' ? '127.0.0.1' : $host)) {
            $this->error($this->t("El puerto {$port} está ocupado. Probá: php cli.php dev " . ($port + 1), "Port {$port} is busy. Try: php cli.php dev " . ($port + 1)));
            return 1;
        }

        $url = 'http://' . ($host === '0.0.0.0' ? 'localhost' : $host) . ":{$port}";
        $this->line("  \033[1m{$url}\033[0m");
        $this->line("  \033[2mHot reload: app/pages, app/layouts, app/components, app/routes, public/css, public/js\033[0m");
        $this->line("  \033[2mCtrl+C " . $this->t('para detener', 'to stop') . "\033[0m" . PHP_EOL);

        $public = Config::$DIR_PUBLIC;
        if (PHP_OS_FAMILY !== 'Windows') {
            putenv('PHP_CLI_SERVER_WORKERS=' . max(2, (int) ($this->option($args, 'workers') ?: 4)));
        }
        // revalidate_freq=0: OPcache sees every edit immediately (hot reload never serves stale code)
        $cmd = escapeshellarg(PHP_BINARY) . ' -d opcache.revalidate_freq=0 -S ' . escapeshellarg("{$host}:{$port}")
            . ' -t ' . escapeshellarg($public) . ' ' . escapeshellarg($public . '/index.php');
        passthru($cmd, $code);
        return (int) $code;
    }

    /** Zero-config first run: .env, APP_KEY, SQLite database and tables. */
    private function prepareProject(): void
    {
        $env = Config::envFile();
        if (!is_file($env) && is_file(Config::$DIR_PROJECT . '/.env_example')) {
            copy(Config::$DIR_PROJECT . '/.env_example', $env);
            Config::reload();
            $this->success($this->t('.env creado desde .env_example', '.env created from .env_example'));
        }

        if (strlen(Config::$APP_KEY) < 32 && is_file($env)) {
            $this->writeEnv(['APP_KEY' => KeyGen::newKey()]);
            $this->success($this->t('APP_KEY generada', 'APP_KEY generated'));
        }

        foreach (['cache/data', 'logs', 'sessions', 'database', 'uploads'] as $dir) {
            $path = Config::storage($dir);
            if (!is_dir($path)) {
                @mkdir($path, 0775, true);
            }
        }

        if (Config::$DB_TYPE === 'sqlite' && !is_file(Config::$DB_FILE)) {
            $this->info($this->t('Creando base SQLite y tablas...', 'Creating SQLite database and tables...'));
            (new Migrate())->run(['--quiet']);
        }
    }
}
