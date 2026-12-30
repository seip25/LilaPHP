<?php

declare(strict_types=1);

namespace Cli;

use Core\Config;

/**
 * `php cli.php serve [--port=8000] [--host=127.0.0.1] [--worker] [--php]`
 *
 * Runs the app with FrankenPHP when the `frankenphp` binary is available (recommended for
 * production and desktop), otherwise with the PHP built-in server.
 *
 * @link https://seip25.github.io/LilaPHP/cli.html#desarrollo
 */
class Serve extends Command
{
    /**
     * Runs `php cli.php serve`.
     *
     * @param array $args Arguments after the command name.
     * @return int 0 when everything went well.
     *
     * @example
     * ```php
     * // php cli.php serve
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/cli.html#desarrollo
     */
    public function run(array $args): int
    {
        $port = (int) ($this->option($args, 'port') ?: Config::$PORT);
        $host = (string) ($this->option($args, 'host') ?: Config::$HOST);
        $public = Config::$DIR_PUBLIC;
        $franken = $this->hasFlag($args, 'php') ? null : $this->which('frankenphp');

        if ($franken !== null) {
            $this->banner("FrankenPHP · http://{$host}:{$port}");
            $missing = Doctor::frankenphpMissingExtensions($franken);
            if ($missing !== []) {
                $this->warning($this->t(
                    'Al PHP de FrankenPHP le faltan: ' . implode(', ', $missing) . ' (el PHP del sistema no cuenta: FrankenPHP trae el suyo).',
                    'FrankenPHP\'s PHP is missing: ' . implode(', ', $missing) . ' (system PHP does not count: FrankenPHP ships its own).'
                ));
                $this->line('  sudo apt install ' . implode(' ', array_map(static fn ($e) => 'php-zts-' . str_replace('_', '-', $e), $missing)) . '   ' . $this->t('o', 'or') . '   php cli.php serve --php');
            }
            $cmd = escapeshellarg($franken) . ' php-server --listen ' . escapeshellarg("{$host}:{$port}") . ' --root ' . escapeshellarg($public);
            if ($this->hasFlag($args, 'worker')) {
                $cmd .= ' --worker ' . escapeshellarg(Config::$DIR_PROJECT . '/worker.php');
            }
            passthru($cmd, $code);
            return (int) $code;
        }

        $this->banner("PHP built-in server · http://{$host}:{$port}");
        $this->warning($this->t(
            'FrankenPHP no encontrado: usando php -S (válido para tráfico bajo). Instalalo: curl https://frankenphp.dev/install.sh | sh',
            'FrankenPHP not found: using php -S (fine for low traffic). Install: curl https://frankenphp.dev/install.sh | sh'
        ));
        if (PHP_OS_FAMILY !== 'Windows') {
            putenv('PHP_CLI_SERVER_WORKERS=' . max(1, (int) ($this->option($args, 'workers') ?: 4)));
        }
        passthru(escapeshellarg(PHP_BINARY) . ' -S ' . escapeshellarg("{$host}:{$port}") . ' -t ' . escapeshellarg($public) . ' ' . escapeshellarg($public . '/index.php'), $code);
        return (int) $code;
    }
}
