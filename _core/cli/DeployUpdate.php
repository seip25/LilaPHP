<?php

declare(strict_types=1);

namespace Cli;

use Core\Config;

/**
 * `sudo php cli.php deploy:update [--no-pull]`
 *
 * git pull → migrate → css:build (if the binary exists) → sitemap → optimize → restart ONLY this
 * app's systemd service (and its worker). Other apps on the server are not touched.
 */
class DeployUpdate extends Command
{
    public function run(array $args): int
    {
        $this->assumeYes = true;
        $project = Config::$DIR_PROJECT;
        $php = escapeshellarg(PHP_BINARY);
        $cli = escapeshellarg($project . '/cli.php');
        $service = (string) Config::get('SERVICE_NAME', '');

        $this->banner('Deploy update');

        if (!$this->hasFlag($args, 'no-pull') && is_dir($project . '/.git')) {
            if ($this->execShell('git -C ' . escapeshellarg($project) . ' pull --ff-only') !== 0) {
                $this->error('git pull falló.');
                return 1;
            }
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

        if ($service === '' || !is_file("/etc/systemd/system/{$service}.service")) {
            $this->warning($this->t('No hay servicio systemd para esta app (SERVICE_NAME). Reiniciala manualmente.', 'No systemd service for this app (SERVICE_NAME). Restart it manually.'));
            return 0;
        }

        $sudo = (function_exists('posix_geteuid') && posix_geteuid() === 0) ? '' : 'sudo ';
        $this->execShell("{$sudo}systemctl restart " . escapeshellarg("{$service}.service"));
        if (is_file("/etc/systemd/system/{$service}-worker.service")) {
            $this->execShell("{$sudo}systemctl restart " . escapeshellarg("{$service}-worker.service"));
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
