<?php

declare(strict_types=1);

namespace Cli;

use Core\Config;

/**
 * Day-to-day management of THIS app's deployment (uses SERVICE_NAME and APP_URL from .env):
 *
 *   php cli.php deploy:status          service state, memory, port check, log paths
 *   sudo php cli.php deploy:restart    restart the app (and its worker)
 *   sudo php cli.php deploy:stop|start
 *   php cli.php deploy:logs [--lines=100]
 *   sudo php cli.php deploy:remove [--yes] [--delete-cert]  remove services, Nginx site and (optionally) the certificate.
 *                                      Project files, database and backups are kept.
 */
class DeployManage extends Command
{
    private bool $deleteCert = false;

    public function run(array $args): int
    {
        $command = (string) ($_SERVER['argv'][1] ?? 'deploy:status');
        $this->assumeYes = $this->hasFlag($args, 'yes', 'y');
        $this->deleteCert = $this->hasFlag($args, 'delete-cert');
        $service = (string) Config::get('SERVICE_NAME', '');

        if ($service === '' || $service === 'lilaphp' && !is_file('/etc/systemd/system/lilaphp.service')) {
            $this->error($this->t('SERVICE_NAME no está en .env. ¿Corriste deploy:setup?', 'SERVICE_NAME is not in .env. Did you run deploy:setup?'));
            return 1;
        }

        $units = $this->units($service);
        if ($units === [] && $command !== 'deploy:remove') {
            $this->error($this->t("No existe /etc/systemd/system/{$service}.service", "/etc/systemd/system/{$service}.service does not exist"));
            return 1;
        }

        return match ($command) {
            'deploy:restart' => $this->systemctl('restart', $units),
            'deploy:stop' => $this->systemctl('stop', $units),
            'deploy:start' => $this->systemctl('start', $units),
            'deploy:logs' => $this->execShell('journalctl -u ' . escapeshellarg("{$service}.service") . ' -n ' . (int) ($this->option($args, 'lines') ?: 100) . ' -f'),
            'deploy:remove' => $this->remove($service, $units),
            default => $this->status($service, $units),
        };
    }

    /**
     * Units installed for this app (service, worker, backup timer).
     *
     * @return array<int, string>
     */
    private function units(string $service): array
    {
        $found = [];
        foreach (["{$service}.service", "{$service}-worker.service", "{$service}-backup.timer", "{$service}-backup.service"] as $unit) {
            if (is_file("/etc/systemd/system/{$unit}")) {
                $found[] = $unit;
            }
        }
        return $found;
    }

    /**
     * @param array<int, string> $units
     */
    private function systemctl(string $action, array $units): int
    {
        if (!$this->isRoot()) {
            $this->error($this->t('Necesita root: sudo php cli.php deploy:' . $action, 'Needs root: sudo php cli.php deploy:' . $action));
            return 1;
        }
        // Timers and oneshot backup services are not restarted/stopped with the app.
        $targets = array_values(array_filter($units, static fn (string $u): bool => !str_contains($u, '-backup.')));
        $code = $this->execShell('systemctl ' . $action . ' ' . implode(' ', array_map('escapeshellarg', $targets)));
        if ($code === 0 && $action !== 'stop') {
            return $this->ping() ? 0 : 1;
        }
        return $code;
    }

    /**
     * @param array<int, string> $units
     */
    private function status(string $service, array $units): int
    {
        $this->banner("{$service} · " . Config::$APP_URL);
        foreach ($units as $unit) {
            $active = trim((string) @shell_exec('systemctl is-active ' . escapeshellarg($unit) . ' 2>/dev/null'));
            $mem = trim((string) @shell_exec('systemctl show -p MemoryCurrent --value ' . escapeshellarg($unit) . ' 2>/dev/null'));
            $memText = ctype_digit($mem) ? ' · ' . round(((int) $mem) / 1048576, 1) . ' MB' : '';
            ($active === 'active' || ($active === 'inactive' && str_contains($unit, '-backup.service')))
                ? $this->success("{$unit}: {$active}{$memText}")
                : $this->warning("{$unit}: {$active}");
        }
        $this->ping();
        $site = $this->nginxFiles($this->domain());
        $this->info('Nginx: ' . ($site !== [] ? implode(', ', $site) : $this->t('sin sitio', 'no site')));
        $this->info('Logs: journalctl -u ' . $service . ' -f   ·   ' . Config::storage('logs/' . date('Y-m-d')) . '/error.log');
        return 0;
    }

    /**
     * @param array<int, string> $units
     */
    private function remove(string $service, array $units): int
    {
        if (!$this->isRoot()) {
            $this->error($this->t('Necesita root: sudo php cli.php deploy:remove', 'Needs root: sudo php cli.php deploy:remove'));
            return 1;
        }

        $domain = $this->domain();
        $sites = $this->nginxFiles($domain);

        $this->banner($this->t("Quitar el deploy de {$service}", "Remove the {$service} deployment"));
        $this->line('  systemd: ' . ($units !== [] ? implode(', ', $units) : '-'));
        $this->line('  Nginx:   ' . ($sites !== [] ? implode(', ', $sites) : '-'));
        $this->line('  ' . $this->t('Se conservan: archivos del proyecto, .env, base de datos y backups.', 'Kept: project files, .env, database and backups.'));
        $this->line();

        if (!$this->assumeYes && !$this->confirm($this->t('¿Quitar el servicio y el sitio? (los demás sitios no se tocan)', 'Remove the service and the site? (other sites are not touched)'), false)) {
            return 1;
        }

        if ($units !== []) {
            $this->execShell('systemctl disable --now ' . implode(' ', array_map('escapeshellarg', $units)) . ' 2>/dev/null || true');
            foreach ($units as $unit) {
                $this->execShell('rm -f ' . escapeshellarg("/etc/systemd/system/{$unit}"));
            }
            $this->execShell('systemctl daemon-reload');
        }

        if ($sites !== []) {
            foreach ($sites as $file) {
                $this->execShell('rm -f ' . escapeshellarg($file));
            }
            if ($this->execShell('nginx -t') === 0) {
                $this->execShell('systemctl reload nginx');
            } else {
                $this->error($this->t('nginx -t falló después de quitar el sitio: revisá la configuración.', 'nginx -t failed after removing the site: check the configuration.'));
            }
        }

        if ($domain !== '' && is_dir("/etc/letsencrypt/live/{$domain}") && $this->which('certbot') !== null
            && ($this->deleteCert || $this->confirm($this->t("¿Borrar también el certificado HTTPS de {$domain}?", "Also delete the HTTPS certificate for {$domain}?"), false))) {
            $this->execShell('certbot delete --non-interactive --cert-name ' . escapeshellarg($domain));
        }

        $this->success($this->t('Deploy quitado. Para volver a publicarla: sudo php cli.php deploy:setup', 'Deployment removed. To publish it again: sudo php cli.php deploy:setup'));
        $this->line('  ' . $this->t('Para borrar todo el proyecto: ', 'To delete the whole project: ') . 'rm -rf ' . Config::$DIR_PROJECT);
        return 0;
    }

    private function domain(): string
    {
        return strtolower((string) parse_url(Config::$APP_URL, PHP_URL_HOST));
    }

    /**
     * Nginx files for this app's domain (sites-enabled, sites-available, conf.d).
     *
     * @return array<int, string>
     */
    private function nginxFiles(string $domain): array
    {
        if ($domain === '' || in_array($domain, ['localhost', '127.0.0.1'], true)) {
            return [];
        }
        $files = [];
        foreach (["/etc/nginx/sites-enabled/{$domain}.conf", "/etc/nginx/sites-available/{$domain}.conf", "/etc/nginx/conf.d/{$domain}.conf"] as $file) {
            if (is_file($file) || is_link($file)) {
                $files[] = $file;
            }
        }
        return $files;
    }

    private function ping(): bool
    {
        $port = Config::$PORT;
        for ($i = 0; $i < 10; $i++) {
            usleep(400000);
            $res = @file_get_contents("http://127.0.0.1:{$port}/_lila/ping", false, stream_context_create(['http' => ['timeout' => 2]]));
            if (is_string($res) && str_contains($res, '"ok"')) {
                $this->success($this->t("La app responde en 127.0.0.1:{$port}", "The app answers on 127.0.0.1:{$port}"));
                return true;
            }
        }
        $this->error($this->t("La app no responde en 127.0.0.1:{$port}", "The app is not answering on 127.0.0.1:{$port}"));
        return false;
    }

    private function isRoot(): bool
    {
        return function_exists('posix_geteuid') && posix_geteuid() === 0;
    }
}
