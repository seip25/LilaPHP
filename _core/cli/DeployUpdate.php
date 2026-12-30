<?php

declare(strict_types=1);

namespace Cli;

use Core\Config;

/**
 * `sudo php cli.php deploy:update [--no-pull]`
 *
 * git pull → backup → migrate → css:build (if the binary exists) → sitemap → optimize → reload this app's
 * PHP-FPM pool or restart ONLY its systemd service (and its worker). Other apps on the server are not touched.
 *
 * @link https://seip25.github.io/LilaPHP/deploy.html#actualizar
 */
class DeployUpdate extends Command
{
    use ServerApp;

    /**
     * Runs `php cli.php deploy:update`.
     *
     * @param array $args Arguments after the command name.
     * @return int 0 when everything went well.
     *
     * @example
     * ```php
     * // php cli.php deploy:update
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/deploy.html#actualizar
     */
    public function run(array $args): int
    {
        $this->assumeYes = true;
        $project = Config::$DIR_PROJECT;
        $php = $this->phpCommand();
        $cli = escapeshellarg($project . '/cli.php');
        $service = (string) Config::get('SERVICE_NAME', '');

        $this->banner('Deploy update');

        $root = function_exists('posix_geteuid') && posix_geteuid() === 0;
        $sudo = $root ? '' : 'sudo ';
        $pool = $service !== '' && !is_file("/etc/systemd/system/{$service}.service") ? $this->fpmPool($service) : null;
        $git = 'git -C ' . escapeshellarg($project);
        if ($pool !== null) {
            // storage/ belongs to the pool user and the code to whoever deploys it: root for the steps, the owner for git.
            $php = $sudo . $php;
            $owner = posix_getpwuid((int) fileowner($project))['name'] ?? 'root';
            $git = ($root && $owner !== 'root' ? 'sudo -H -u ' . escapeshellarg($owner) . ' ' : '') . $git;
        }
        $previous = is_dir($project . '/.git') ? trim((string) @shell_exec($git . ' rev-parse --short HEAD 2>/dev/null')) : '';

        if (!$this->hasFlag($args, 'no-pull') && is_dir($project . '/.git')) {
            if ($this->execShell($git . ' pull --ff-only') !== 0) {
                $this->error('git pull falló.');
                return 1;
            }
        }

        $backup = "{$php} {$cli} db:backup --keep=5 --if-exists --dir=" . escapeshellarg(Config::storage('backups/pre-deploy'));
        if ($this->execShell($backup) !== 0) {
            if (Config::$DB_TYPE === 'sqlite') {
                $this->error($this->t('No se pudo respaldar la base: no se migra.', 'Could not back up the database: not migrating.'));
                return 1;
            }
            $this->warning($this->t('Se sigue sin backup previo a la migración.', 'Continuing without a pre-migration backup.'));
        }

        $steps = ["{$php} {$cli} migrate --yes --quiet"];
        if (is_file($project . '/bin/tailwindcss')) {
            $steps[] = "{$php} {$cli} css:build";
        }
        $steps[] = "{$php} {$cli} sitemap";
        $steps[] = "{$php} {$cli} optimize";
        foreach ($steps as $step) {
            if ($this->execShell($step) !== 0) {
                $this->error($step);
                return 1;
            }
        }

        if ($pool !== null) {
            // The steps above ran as root: give storage/ back to the pool user (its group is kept).
            $this->execShell("{$sudo}chown -R " . escapeshellarg($pool['user']) . ' ' . escapeshellarg(Config::storage()));
            $this->execShell("{$sudo}systemctl reload " . escapeshellarg("php{$pool['version']}-fpm"));
            foreach (["{$service}-worker.service", "{$service}-ws.service"] as $unit) {
                if (is_file("/etc/systemd/system/{$unit}")) {
                    $this->execShell("{$sudo}systemctl restart " . escapeshellarg($unit));
                }
            }
            if ($this->pingNginx($this->domain())) {
                return 0;
            }
            if ($previous !== '') {
                $this->line('  ' . $this->t('Para volver al código anterior (la base no se revierte): ', 'To return to the previous code (the database is not reverted): ')
                    . "git reset --hard {$previous} && php cli.php deploy:update --no-pull");
            }
            return 1;
        }

        if ($service === '' || !is_file("/etc/systemd/system/{$service}.service")) {
            $this->warning($this->t('No hay servicio systemd para esta app (SERVICE_NAME). Reiniciala manualmente.', 'No systemd service for this app (SERVICE_NAME). Restart it manually.'));
            return 0;
        }

        $this->execShell("{$sudo}systemctl restart " . escapeshellarg("{$service}.service"));
        foreach (["{$service}-worker.service", "{$service}-ws.service"] as $unit) {
            if (is_file("/etc/systemd/system/{$unit}")) {
                $this->execShell("{$sudo}systemctl restart " . escapeshellarg($unit));
            }
        }

        $port = Config::$PORT;
        for ($i = 0; $i < 10; $i++) {
            usleep(400000);
            $res = @file_get_contents("http://127.0.0.1:{$port}/_lila/ping");
            if (is_string($res) && str_contains($res, '"ok"')) {
                $this->success($this->t("Actualizado. La app responde en el puerto {$port}.", "Updated. The app answers on port {$port}."));
                return 0;
            }
        }
        $this->error($this->t("La app no responde. journalctl -u {$service} -n 50", "The app is not answering. journalctl -u {$service} -n 50"));
        return 1;
    }
}
